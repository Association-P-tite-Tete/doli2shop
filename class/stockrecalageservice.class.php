<?php
/**
 * @file        class/stockrecalageservice.class.php
 * @brief       Recalage initial en masse du stock Dolibarr → Shopify (Story 52-2)
 *
 * @package     ShopifyIntegration
 * @subpackage  Classes
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <doli2shop@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.15
 * @since       2.4.2
 * @link        https://doli2shop.ptitetete.org
 */

// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}
require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/syncflowpolicy.class.php';
require_once dirname(__FILE__) . '/storeservice.class.php';
require_once dirname(__FILE__) . '/shopifystocktrigger.class.php';
require_once dirname(__FILE__) . '/actionlogger.class.php';
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php'; // 2.6.3 : doli2shopBuildLiveStoreSqlFilter()

// Requis pour dolibarr_set_const() : core/lib/admin.lib.php n'est PAS auto-chargé hors
// contexte admin (donc absent en CRON). Sans cette inclusion, l'appel meurt sur « Call to
// undefined function » — et aucune suite de tests ne peut le voir, le stub définissant la
// fonction (dette Story 53-1). Incident réel : 2026-08-13.
if (defined('DOL_DOCUMENT_ROOT')) {
    @include_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
}


/**
 * Class StockRecalageService
 *
 * Recalage initial en masse (action admin EXPLICITE, JAMAIS automatique à l'install/upgrade) :
 * pousse le stock Dolibarr absolu de TOUS les produits mappés vers Shopify, une fois, par lots
 * paginés (taille bornée à ShopifyStockTrigger::MAX_API_RESOLUTIONS_PER_REQUEST, cf. décision
 * story 52-2). Réutilise STRICTEMENT ShopifyStockTrigger::updateShopifyStock() par produit —
 * AUCUNE duplication de la logique de push (multi-boutiques, plancher 0, gate licence,
 * write-through, plafond API : tout est déjà dedans, cf. Story 52-1).
 *
 * Pose SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS en garde de cohérence (try/finally + nesting guard,
 * pattern shopifyordermanager.class.php:5204-5207/5315-5319) pendant le traitement du lot — ce
 * flag NE GATE PAS le push : updateShopifyStock() ne lit AUCUN flag anti-boucle (seul
 * runTrigger() le fait), il neutralise seulement d'éventuels triggers Dolibarr parasites
 * déclenchés en cascade pendant le batch (le recalage DOIT pousser, c'est son unique but).
 */
class StockRecalageService
{
    use LoggerTrait;

    /**
     * Taille de lot alignée sur ShopifyStockTrigger::MAX_API_RESOLUTIONS_PER_REQUEST (20) :
     * chaque lot AJAX est une requête HTTP neuve (compteur statique déjà à 0 en début de lot),
     * on ne bute donc jamais sur le plafond de résolutions API DANS un lot, et on garde le cache
     * gate-licence process-scoped chaud entre produits d'un même lot (pas de resetPushRegistry()
     * intra-lot, qui viderait aussi ce cache).
     */
    const BATCH_SIZE = 20;

    /** @var DoliDB Gestionnaire de base de données */
    private $db;

    /** @var int Entité Dolibarr courante */
    private $entity;

    /**
     * @param DoliDB   $db     Gestionnaire base de données
     * @param int|null $entity Entité Dolibarr (null = entité courante $conf->entity)
     */
    public function __construct($db, $entity = null)
    {
        global $conf;
        $this->db = $db;
        $this->entity = isset($entity) ? (int) $entity : (isset($conf->entity) ? (int) $conf->entity : 1);
    }

    /**
     * Indique si le recalage peut s'exécuter (AC #4) : direction de synchronisation des stocks
     * configurée ∈ {dolibarr_to_shopify, both}.
     *
     * Story 53-3 (site 6) : garde SyncFlowPolicy (flux stock, d2s), désormais per-store — signature
     * rétrocompatible ($storeId=0 = portée globale, comportement identique à avant cette story).
     *
     * @param  int $storeId Rowid boutique (0 = portée globale, comportement historique)
     * @return bool
     */
    public function isEnabled(int $storeId = 0)
    {
        $policy = $this->createSyncFlowPolicy();
        if ($storeId > 0) {
            return $policy->isAllowed(SyncFlowPolicy::FLOW_STOCK, 'dolibarr_to_shopify', $storeId);
        }

        // Portée « toutes boutiques » : le recalage est possible dès qu'UNE cible (global ou boutique) reçoit le
        // stock. Sens global ouvert → aucune requête boutique ; chaque boutique est de toute façon re-vérifiée
        // par ShopifyStockTrigger::prepareStockPush().
        $stores = $policy->isAllowed(SyncFlowPolicy::FLOW_STOCK, 'dolibarr_to_shopify', 0)
            ? null
            : $this->readActiveStores();
        if ($stores === null && !$policy->isAllowed(SyncFlowPolicy::FLOW_STOCK, 'dolibarr_to_shopify', 0)) {
            $this->log('StockRecalageService::isEnabled - boutiques illisibles (erreur SQL) : décision globale seule', LOG_WARNING);
        }
        return $policy->isAllowedForAnyStore(SyncFlowPolicy::FLOW_STOCK, 'dolibarr_to_shopify', $stores);
    }

    /**
     * Boutiques actives de l'entité (null si la lecture échoue : la décision globale s'applique alors seule).
     *
     * @return array|null
     */
    protected function readActiveStores()
    {
        return (new StoreService($this->db, $this->entity))->getAllOrNull(true);
    }

    /**
     * Compte le nombre de produits mappés concernés par le recalage (DISTINCT fk_product),
     * filtré entity + fk_store conditionnel (invariant CLAUDE.dolibarr.md §14 : JAMAIS de filtre
     * fk_store si storeId <= 0).
     *
     * @param int $storeId Rowid boutique (0 = toutes les boutiques de l'entité)
     * @return int
     */
    public function countMappedProducts($storeId = 0)
    {
        $sql = "SELECT COUNT(DISTINCT fk_product) as total FROM " . MAIN_DB_PREFIX . "doli2shop_products";
        $sql .= " WHERE entity = " . (int) $this->entity;
        // 2.6.3 : jamais la ligne provisoire d'un refus de rattachement (TEMP_LOCK_*) : pas de produit Shopify, pas de stock à pousser.
        $sql .= " AND shopifyProductId NOT LIKE 'TEMP\\_LOCK\\_%'";
        if ((int) $storeId > 0) {
            $sql .= " AND fk_store = " . (int) $storeId;
        } else {
            // 2.6.3 : `storeId = 0` ignore les lignes de boutiques supprimées (fantômes).
            $sql .= doli2shopBuildLiveStoreSqlFilter(MAIN_DB_PREFIX, (int) $this->entity, 'fk_store');
        }
        // 2.6.3 : mêmes enfants déliés écartés que le lot (fetchProductIdsBatch()), sinon le total
        // surestimé laisse la progression sous 100 % et hasMore vrai une fois de trop.
        $sql .= $this->buildLinkedOrSimpleProductCondition();

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log('countMappedProducts() - Erreur requête: ' . $this->db->lasterror(), LOG_ERR);
            return 0;
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return (int) (isset($obj->total) ? $obj->total : 0);
    }

    /**
     * Traite un lot de produits mappés (curseur = offset paginé) : pousse le stock absolu de
     * chaque produit vers Shopify via ShopifyStockTrigger::updateShopifyStockBatch(), journalise
     * chaque résultat (ActionLogger, AC #5), sous garde SYNC_IN_PROGRESS (try/finally + nesting
     * guard, AC #7). JAMAIS d'exception non catchée n'interrompt le lot : un produit en échec ne
     * bloque jamais les suivants.
     *
     * Sémantique des compteurs (2.6.3, renverse la décision de la story 52-2) : chaque produit tombe dans
     * UN SEUL état. Le trigger dit POURQUOI il n'a rien écrit (clés additives `skipped`/`structural`/`skips`
     * de l'outcome, sans que le recalage duplique sa logique de résolution) :
     *  - `pushed` : au moins une boutique confirmée (ou valeur déjà à jour), sans erreur ;
     *  - `skipped` : rien écrit et pas une erreur (SKU sans correspondance ou introuvable chez Shopify, aucun
     *    emplacement, boutique non licenciée, flux désactivé, aucune boutique active…), avec son motif dans
     *    `skippedDetails` ; le no-op MACRO (direction désactivée : lot entier sauté) s'y additionne comme avant ;
     *  - `structuralSkipped` : parent de déclinaisons (le stock est porté par les enfants), compté à part, jamais
     *    une anomalie (ni avertissement, ni `skipped`) ;
     *  - `errors` : tout le reste.
     * `processed` = pushed + skipped + structuralSkipped + errors (hors no-op macro).
     *
     * @param int $offset  Décalage de pagination (curseur)
     * @param int $storeId Rowid boutique (0 = toutes les boutiques de l'entité)
     * @return array{processed:int,pushed:int,errors:int,skipped:int,structuralSkipped:int,hasMore:bool,nextOffset:int,errorDetails:array,skippedDetails:array}
     */
    public function processBatch($offset, $storeId = 0)
    {
        $offset = max(0, (int) $offset);
        $storeId = (int) $storeId;

        $result = array(
            'processed' => 0,
            'pushed' => 0,
            'errors' => 0,
            'skipped' => 0,
            'structuralSkipped' => 0,
            'hasMore' => false,
            'nextOffset' => $offset,
            'errorDetails' => array(),
            'skippedDetails' => array(),
        );

        // AC #4 : ne pousse que si la direction configurée l'autorise. Batch entier = no-op
        // (comptabilisé "skipped", jamais d'appel API, jamais bloquant).
        // Story 53-3 : transmet SON $storeId (auparavant perdu — isEnabled() ignorait le scoping
        // per-store réel du lot).
        if (!$this->isEnabled($storeId)) {
            $this->log('processBatch() - Synchronisation stocks Dolibarr → Shopify désactivée (entity=' . $this->entity . '), no-op', LOG_INFO);
            $totalProducts = $this->countMappedProducts($storeId);
            $result['skipped'] = $totalProducts;
            // LOW-2 (review 52-2) : persister un état cohérent même désactivé (offset 0), pour que
            // l'UI « dernier recalage » ne reste pas trompeusement vide.
            // 2.6.3 : même valeur que la réponse (`skipped` = lot entier sauté) : l'état persisté et l'écran ne se contredisent pas.
            $this->persistBatchProgress($offset, 0, 0, $totalProducts);
            return $result;
        }

        $productIds = $this->fetchProductIdsBatch($offset, $storeId, self::BATCH_SIZE);

        if (empty($productIds)) {
            // LOW-2 : 0 produit à cet offset (catalogue vide à offset 0, ou fin de passe) → état cohérent.
            $this->persistBatchProgress($offset, 0, 0, 0);
            return $result;
        }

        // Garde de cohérence (nesting guard, try/finally) — cf. shopifyordermanager.class.php
        // :5204-5207/:5315-5319. Ce flag NE GATE PAS updateShopifyStock() (qui ne lit aucun
        // flag) : il neutralise seulement d'éventuels triggers Dolibarr parasites déclenchés en
        // cascade pendant le lot (ex. recalcul de stock virtuel déclenchant un STOCK_MOVEMENT).
        global $conf;
        $flagAlreadySet = (bool) getDolGlobalInt('SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS');
        if (!$flagAlreadySet) {
            $conf->global->SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS = 1;
        }

        try {
            // Story 66-1 (2.6.1) : UN appel batch sur le lot (BATCH_SIZE) — le trigger regroupe par
            // (boutique, emplacement) : une lecture et une écriture par boutique. Même chemin de code
            // que la file asynchrone et `POST /stock/push` (cas n=1). Compteurs par produit conservés.
            $outcomes = array();
            try {
                $trigger = $this->createStockTrigger();
                // HIGH-1 (review 52-2) : bypass du plafond de résolutions API. Le recalage est un
                // batch admin délibéré (borné BATCH_SIZE + set_time_limit(0) + rate-limit client API
                // + write-through) qui DOIT résoudre tous les produits × toutes les boutiques ; sans
                // bypass, le plafond partagé par requête (20) provoquerait des skips silencieux
                // comptés "poussés" dès ~10 produits en multi-boutiques → recalage incomplet.
                $outcomes = $trigger->updateShopifyStockBatch($productIds, true);
            } catch (\Throwable $e) {
                // AC #7 : non-blocage — une exception imprévue du lot (ex. panne réseau Shopify) ne
                // doit JAMAIS interrompre le traitement : chaque produit du lot est compté en erreur.
                $this->log('processBatch() - Exception du lot: ' . $e->getMessage(), LOG_ERR);
                foreach ($productIds as $failedProductId) {
                    $outcomes[$failedProductId] = array('code' => -1, 'stock' => null, 'errors' => array('Exception: ' . $e->getMessage()));
                }
            }

            // Références des produits sautés : UNE requête pour tout le lot (jamais un chargement par produit).
            $skippedProductIds = array();
            foreach ($productIds as $candidateProductId) {
                if (isset($outcomes[$candidateProductId]) && is_array($outcomes[$candidateProductId])
                    && $outcomes[$candidateProductId]['code'] === 0 && empty($outcomes[$candidateProductId]['errors'])
                    && (!empty($outcomes[$candidateProductId]['skipped']) || !empty($outcomes[$candidateProductId]['structural']))) {
                    $skippedProductIds[] = (int) $candidateProductId;
                }
            }
            $skippedRefs = empty($skippedProductIds) ? array() : $this->fetchProductRefs($skippedProductIds);

            foreach ($productIds as $dolibarrProductId) {
                $result['processed']++;
                $outcome = isset($outcomes[$dolibarrProductId])
                    ? $outcomes[$dolibarrProductId]
                    : array('code' => -1, 'stock' => null, 'errors' => array('résultat de push absent pour ce produit'));

                if ($outcome['code'] === 0 && empty($outcome['errors']) && (!empty($outcome['skipped']) || !empty($outcome['structural']))) {
                    // Rien écrit, pas une erreur : JAMAIS compté « poussé ». Lire par !empty() : les doubles de test et les
                    // anciens appelants ne fournissent pas ces clés.
                    $isStructural = empty($outcome['skipped']);
                    $productRef = isset($skippedRefs[$dolibarrProductId]) ? $skippedRefs[$dolibarrProductId] : ('ID ' . $dolibarrProductId);
                    $actionableMessages = array();
                    $reasons = array();
                    foreach ((isset($outcome['skips']) && is_array($outcome['skips'])) ? $outcome['skips'] : array() as $skip) {
                        $skipStoreLabel = isset($skip['storeLabel']) ? (string) $skip['storeLabel'] : '';
                        $skipMessage = isset($skip['message']) ? (string) $skip['message'] : '';
                        $detail = array(
                            'productId' => (int) $dolibarrProductId,
                            'reference' => (string) $productRef,
                            'storeId' => isset($skip['storeId']) ? (int) $skip['storeId'] : 0,
                            'storeLabel' => $skipStoreLabel,
                            'reason' => isset($skip['reason']) ? (string) $skip['reason'] : '',
                            'kind' => isset($skip['kind']) ? (string) $skip['kind'] : 'actionable',
                            'message' => 'Produit ' . $productRef . ($skipStoreLabel !== '' ? " (boutique '" . $skipStoreLabel . "')" : '') . ' non poussé : ' . $skipMessage,
                        );
                        $result['skippedDetails'][] = $detail;
                        $reasons[] = $detail['reason'];
                        if ($detail['kind'] === 'actionable') {
                            $actionableMessages[] = $detail['message'];
                        }
                    }
                    if ($isStructural) {
                        $result['structuralSkipped']++;
                    } else {
                        $result['skipped']++;
                    }
                    if (!empty($actionableMessages)) {
                        // Une fois par produit et par passe (jamais depuis le trigger, atteint à chaque essai de la file).
                        $this->log('processBatch() - Recalage stock (produit ID ' . $dolibarrProductId . ') : '
                            . implode(' ; ', $actionableMessages), LOG_WARNING);
                    }
                    $this->logAction(ActionLogger::RESULT_SKIPPED, $dolibarrProductId, 'Recalage stock produit ' . $productRef . ' (ID ' . $dolibarrProductId . ') ignoré'
                        . ($isStructural ? ' (parent de déclinaisons)' : '') . ' : ' . implode(', ', array_unique($reasons)));
                } elseif ($outcome['code'] === 0 && empty($outcome['errors'])) {
                    $result['pushed']++;
                    $message = 'Recalage stock produit ID ' . $dolibarrProductId . ' : valeur poussée='
                        . ($outcome['stock'] !== null ? $outcome['stock'] : 'n/a');
                    $this->logAction(ActionLogger::RESULT_SUCCESS, $dolibarrProductId, $message);
                    if (!empty($outcome['warnings'])) {
                        // Une boutique a réussi, une autre est mal configurée : jamais silencieux.
                        $this->logAction(ActionLogger::RESULT_ERROR, $dolibarrProductId, 'Recalage stock produit ID ' . $dolibarrProductId
                            . ' : configuration à corriger sur une boutique : ' . implode('; ', $outcome['warnings']));
                    }
                } else {
                    $result['errors']++;
                    $errMsg = 'Recalage stock produit ID ' . $dolibarrProductId . ' échoué : '
                        . (!empty($outcome['errors']) ? implode('; ', $outcome['errors']) : 'erreur non détaillée');
                    $result['errorDetails'][] = $errMsg;
                    $this->logAction(ActionLogger::RESULT_ERROR, $dolibarrProductId, $errMsg);
                }
            }
        } finally {
            // Toujours retirer le flag anti-boucle si posé par CET appel (nesting guard) : ne
            // JAMAIS retirer un flag posé par un appelant englobant.
            if (!$flagAlreadySet) {
                unset($conf->global->SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS);
            }
        }

        $totalProducts = $this->countMappedProducts($storeId);
        $nextOffset = $offset + count($productIds);
        $result['hasMore'] = ($nextOffset < $totalProducts);
        $result['nextOffset'] = $nextOffset;

        // MEDIUM-1 (review 52-2) : persister l'état « dernier recalage » côté SERVEUR à la fin de
        // CHAQUE lot (cumul), plutôt que de dépendre d'un unique appel `finish` alimenté par des
        // totaux du navigateur (perdus si l'onglet se ferme en cours de passe). Un onglet fermé
        // laisse donc l'état du dernier lot réellement traité, pas un état obsolète.
        $this->persistBatchProgress($offset, $result['pushed'], $result['errors'], $result['skipped']);

        return $result;
    }

    /**
     * Persiste l'état « dernier recalage » (Task 2, AC #6) : horodatage + compteurs cumulés,
     * agrégés par l'appelant (AJAX) sur TOUS les lots de la passe complète. Idempotent : chaque
     * appel ÉCRASE l'état précédent (jamais d'incrément cumulatif inter-passes, AC #8).
     *
     * @param int $pushedTotal Nombre total de produits poussés avec succès (toute la passe)
     * @param int $errorsTotal Nombre total d'erreurs (toute la passe)
     * @return void
     */
    public function persistLastRecalageState($pushedTotal, $errorsTotal)
    {
        $now = function_exists('dol_now') ? dol_now() : time();
        $dateSql = method_exists($this->db, 'idate') ? $this->db->idate($now) : date('Y-m-d H:i:s', $now);

        $this->setConst('DOLI2SHOP_LAST_STOCK_RECALAGE', $dateSql);
        $this->setConst('DOLI2SHOP_LAST_STOCK_RECALAGE_COUNT', (int) $pushedTotal);
        $this->setConst('DOLI2SHOP_LAST_STOCK_RECALAGE_ERRORS', (int) $errorsTotal);

        $this->log(
            'persistLastRecalageState() - Recalage terminé (entity=' . $this->entity . '): '
            . (int) $pushedTotal . ' poussés, ' . (int) $errorsTotal . ' erreurs',
            LOG_INFO
        );
    }

    /**
     * MEDIUM-1 (review 52-2) : persiste l'état « dernier recalage » côté SERVEUR à la fin de chaque
     * lot, en cumulant sur la passe en cours — au lot offset 0 on (ré)initialise, aux lots suivants
     * on ajoute les compteurs du lot courant à ceux déjà persistés. Ainsi l'observabilité (AC #6) ne
     * dépend plus d'un unique appel `finish` alimenté par le navigateur (perdu si l'onglet se ferme).
     * L'horodatage est rafraîchi à chaque lot (= dernière activité de recalage).
     *
     * @param int $offset       Offset du lot courant (0 = début de passe → réinitialise le cumul)
     * @param int $batchPushed  Produits poussés dans CE lot
     * @param int $batchErrors  Erreurs dans CE lot
     * @param int $batchSkipped Produits ignorés (sans écriture ni erreur) dans CE lot (2.6.3, hors parents de déclinaisons)
     * @return void
     */
    private function persistBatchProgress($offset, $batchPushed, $batchErrors, $batchSkipped = 0)
    {
        $now = function_exists('dol_now') ? dol_now() : time();
        $dateSql = method_exists($this->db, 'idate') ? $this->db->idate($now) : date('Y-m-d H:i:s', $now);

        if ((int) $offset === 0) {
            $count = (int) $batchPushed;
            $errors = (int) $batchErrors;
            $skipped = (int) $batchSkipped;
        } else {
            $count = (function_exists('getDolGlobalInt') ? getDolGlobalInt('DOLI2SHOP_LAST_STOCK_RECALAGE_COUNT') : 0) + (int) $batchPushed;
            $errors = (function_exists('getDolGlobalInt') ? getDolGlobalInt('DOLI2SHOP_LAST_STOCK_RECALAGE_ERRORS') : 0) + (int) $batchErrors;
            $skipped = (function_exists('getDolGlobalInt') ? getDolGlobalInt('DOLI2SHOP_LAST_STOCK_RECALAGE_SKIPPED') : 0) + (int) $batchSkipped;
        }

        $this->setConst('DOLI2SHOP_LAST_STOCK_RECALAGE', $dateSql);
        $this->setConst('DOLI2SHOP_LAST_STOCK_RECALAGE_COUNT', $count);
        $this->setConst('DOLI2SHOP_LAST_STOCK_RECALAGE_ERRORS', $errors);
        $this->setConst('DOLI2SHOP_LAST_STOCK_RECALAGE_SKIPPED', $skipped);
    }

    /**
     * Références des produits Dolibarr donnés, en UNE requête. SANS filtre `entity` : même sémantique que
     * `Product::fetch($id)`, qui ne filtre pas (les identifiants viennent du lot, déjà filtré par entité).
     *
     * @param int[] $dolibarrProductIds IDs de produits
     * @return array<int,string> [id => réf.] (id absent = lecture en échec ou produit supprimé)
     * @since 2.6.3
     */
    protected function fetchProductRefs(array $dolibarrProductIds)
    {
        $refs = array();
        $ids = array_values(array_unique(array_map('intval', $dolibarrProductIds)));
        if (empty($ids)) {
            return $refs;
        }
        $sql = "SELECT rowid, ref FROM " . MAIN_DB_PREFIX . "product WHERE rowid IN (" . implode(',', $ids) . ")";
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log('fetchProductRefs() - Erreur requête: ' . $this->db->lasterror(), LOG_ERR);
            return $refs;
        }
        while ($obj = $this->db->fetch_object($resql)) {
            $refs[(int) $obj->rowid] = (string) $obj->ref;
        }
        $this->db->free($resql);
        return $refs;
    }

    // =========================================================================
    // Collaborateurs mockables (onlyMethods() — isolation des tests unitaires)
    // =========================================================================

    /**
     * Factory protégée SyncFlowPolicy (Story 53-3, site 6 — remplace buildSyncUtils(), pattern
     * createSyncUtils() de api_doli2shop.class.php:335).
     *
     * @return SyncFlowPolicy
     */
    protected function createSyncFlowPolicy()
    {
        return new SyncFlowPolicy($this->db, $this->entity);
    }

    /**
     * @return ShopifyStockTrigger
     */
    protected function createStockTrigger()
    {
        return new ShopifyStockTrigger($this->db, $this->entity);
    }

    /**
     * Condition SQL unique « produit mappé concerné par le recalage » : écarte les enfants DÉLIÉS
     * (marqueur variant_repair_status = 2, ou lien parent sans combinaison), ne garde que les
     * produits simples, parents et vraies déclinaisons. Partagée par countMappedProducts() et
     * fetchProductIdsBatch() pour que total, lot et hasMore ne puissent plus diverger.
     *
     * Ne porte QUE cette condition : entity, filtre TEMP_LOCK et fk_store restent écrits dans chaque
     * requête (garde AttachRefusalPlaceholderReadersGuardTest ; invariant fk_store conditionnel §14).
     * La sous-requête est qualifiée par le nom complet de table (pas d'alias) pour fonctionner à
     * l'identique sous SELECT DISTINCT et COUNT(DISTINCT). Définition aussi copiée (hors périmètre)
     * dans ShopifyStockTrigger::isUnlinkedChild() et ::getShopifyProductId() : penser aux trois.
     *
     * @return string Fragment commençant par " AND (" (aucune mention de fk_store)
     */
    protected function buildLinkedOrSimpleProductCondition()
    {
        $sql = " AND ((COALESCE(fk_product_parent, 0) <= 0 AND (variant_repair_status IS NULL OR variant_repair_status <> 2))";
        $sql .= " OR EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "product_attribute_combination pac WHERE pac.fk_product_child = " . MAIN_DB_PREFIX . "doli2shop_products.fk_product))";
        return $sql;
    }

    /**
     * Récupère un lot paginé de fk_product mappés (DISTINCT), filtré entity + fk_store
     * conditionnel (invariant §14).
     *
     * @param int $offset
     * @param int $storeId
     * @param int $limit
     * @return int[] Liste de fk_product (DISTINCT, paginée, triée)
     */
    protected function fetchProductIdsBatch($offset, $storeId, $limit)
    {
        $sql = "SELECT DISTINCT fk_product FROM " . MAIN_DB_PREFIX . "doli2shop_products";
        $sql .= " WHERE entity = " . (int) $this->entity;
        // 2.6.3 : idem countMappedProducts() (ligne provisoire TEMP_LOCK_* écartée).
        $sql .= " AND shopifyProductId NOT LIKE 'TEMP\\_LOCK\\_%'";
        if ((int) $storeId > 0) {
            $sql .= " AND fk_store = " . (int) $storeId;
        } else {
            // 2.6.3 : `storeId = 0` ignore les lignes de boutiques supprimées (fantômes).
            $sql .= doli2shopBuildLiveStoreSqlFilter(MAIN_DB_PREFIX, (int) $this->entity, 'fk_store');
        }
        // Hotfix 2.6.2 / 2.6.3 : enfants DÉLIÉS écartés (définition unique, partagée avec countMappedProducts()).
        $sql .= $this->buildLinkedOrSimpleProductCondition();
        $sql .= " ORDER BY fk_product";
        $sql .= $this->db->plimit((int) $limit, (int) $offset);

        $productIds = array();
        $resql = $this->db->query($sql);
        if ($resql) {
            while ($obj = $this->db->fetch_object($resql)) {
                $productIds[] = (int) $obj->fk_product;
            }
            $this->db->free($resql);
        } else {
            $this->log('fetchProductIdsBatch() - Erreur requête: ' . $this->db->lasterror(), LOG_ERR);
        }
        return $productIds;
    }

    /**
     * Wrapper mockable autour de dolibarr_set_const() (fonction globale non mockable directement
     * en test unitaire sans espace de noms).
     *
     * @param string     $name  Nom de la constante
     * @param string|int $value Valeur à persister
     * @return int Résultat de dolibarr_set_const() (>0 = OK)
     */
    protected function setConst($name, $value)
    {
        return dolibarr_set_const($this->db, $name, $value, 'chaine', 0, '', $this->entity);
    }

    /**
     * Journalise le résultat d'un produit (ActionLogger — non-bloquant par construction).
     *
     * @param string $result
     * @param int    $dolibarrProductId
     * @param string $message
     * @return void
     */
    private function logAction($result, $dolibarrProductId, $message)
    {
        // Aucune boutique unique : NULL volontaire — journal-boutique-6b (décision mainteneur 09/11/2026).
        // Le lot sélectionne par boutique (processBatch($offset, $storeId)) MAIS le push traverse toutes
        // les boutiques où le produit est mappé (updateShopifyStockBatch() sans $onlyStoresByProduct) :
        // écrire fk_store = $storeId serait une information fausse. Le défaut de portée est tracé en
        // 2.7.0 (recalage-cible-boutique-pousse-toutes-boutiques). Exception nommée dans la garde
        // JournalStoreTransmissionGuardTest.
        ActionLogger::log($this->db, $this->entity, ActionLogger::TYPE_STOCK_RECALAGE, 'product', $dolibarrProductId, $result, $message, null);
    }
}
