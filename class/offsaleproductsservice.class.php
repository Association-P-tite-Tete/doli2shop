<?php
/**
 * @file        class/offsaleproductsservice.class.php
 * @brief       Traitement de l'existant "produits hors vente déjà poussés sur Shopify" (Story 58-5, AC4)
 *
 * @package     ShopifyIntegration
 * @subpackage  Classes
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <doli2shop@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.15
 * @since       2.5.0
 * @link        https://doli2shop.ptitetete.org
 */

// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}
require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/CronHelperTrait.php';
require_once dirname(__FILE__) . '/actionlogger.class.php';
require_once dirname(__FILE__) . '/shopifyapi.class.php';
require_once dirname(__FILE__) . '/storeservice.class.php';
require_once dirname(__FILE__) . '/combinationtablepresence.class.php';

// Include compatibility functions for older Dolibarr versions (doli2shopStoreSyncAllowed)
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';

/**
 * Class OffSaleProductsService
 *
 * Story 58-5 (AC4) : la remontée d'un client a mis en évidence que
 * TOUS les produits d'une catégorie synchronisée remontent sur Shopify, même ceux non cochés
 * "En Vente" (tosell=0) — corrigé à la CRÉATION par ImportProducts::shouldSkipInactiveProductCreation()
 * (AC2), mais ce filtre ne rattrape PAS les produits déjà poussés AVANT que l'option soit activée.
 * Cette classe traite l'EXISTANT : elle identifie les produits déjà mappés dont le produit
 * Dolibarr est hors vente, et applique le traitement choisi EXPLICITEMENT par l'administrateur
 * (laisser en brouillon / archiver / supprimer) — jamais automatique.
 *
 * Pattern DiscountRepairService (hotfix 2.4.5, AC4) : deux temps obligatoires (scanBatch()
 * dry-run sans écriture, puis repairBatch() confirm=1 explicite), pagination PAR CLÉ sur
 * `dp.id` (JAMAIS d'OFFSET — le pool de candidats rétrécit à chaque lot traité, un OFFSET
 * sauterait des candidats, piège déjà corrigé en 2.4.4/2.4.5), verrou de réentrance MySQL
 * advisory sur repairBatch() UNIQUEMENT (scanBatch() n'écrit rien, aucun verrou).
 *
 * Candidats (AC4) : lignes `llx_doli2shop_products` avec `fk_product_parent IS NULL` (produit
 * parent/simple — l'archivage/suppression Shopify porte sur le produit ENTIER, jamais une
 * déclinaison seule), `shopifyProductId NOT LIKE 'TEMP_LOCK_%'` (mapping valide), jointes au
 * produit Dolibarr `tosell = 0`, filtrées `entity` + `fk_store` CONDITIONNEL (invariant §14
 * CLAUDE.dolibarr.md : storeId=0 = pas de filtre, comportement legacy/toutes boutiques), et pas
 * déjà marquées traitées (`offsale_action_status IS NULL`).
 *
 * 2.7.0 (story offsale-candidat-enfant-lie-sans-fk-product-parent) : trois gardes qui empêchent d'archiver/supprimer le produit Shopify ENTIER
 * d'un PARENT à partir de la ligne héritée d'une déclinaison (`fk_product_parent` NULL au mapping, identifiant Shopify du parent) :
 * - G-S (sélection) : un produit enfant d'une combinaison du cœur n'est jamais candidat, quel que soit `fk_product_parent` (source de vérité = la
 *   combinaison, via `buildCandidateBaseQuery()`, fragment unique partagé par le comptage, l'aperçu et l'application) ;
 * - G-P (sélection ET action) : « produit Shopify partagé » — un candidat dont l'identifiant Shopify normalisé (numérique OU `gid://`) est aussi porté
 *   par un AUTRE produit Dolibarr (même entité, portée de boutique compatible, hors lignes légitimes d'un parent candidat) n'est jamais traité : couvre
 *   l'ex-enfant délié (combinaison supprimée) ;
 * - G-A (action, `processOneCandidate()`) : défense en profondeur fail-closed (lecture illisible = écarté) avant tout appel Shopify, tout marquage, toute
 *   écriture locale, tous modes (brouillon compris) ; l'écart est compté dans `errors` / `errorDetails` (canal des écarts de licence).
 *
 * Trois actions (AC4) :
 * - `leave_draft` : AUCUN appel réseau — marque `offsale_action_status = 'left_draft'` (sort le
 *   candidat du pool, idempotent).
 * - `archive` : `ShopifyApi::archiveProduct()` (AC7, mutation `productUpdate` isolée, statut
 *   uniquement) ; succès → `offsale_action_status = 'archived'`.
 * - `delete` : `ShopifyApi::deleteProduct()` (déjà existante, `class/shopifyapi.class.php:1671`,
 *   PAS dupliquée) ; succès → SUPPRESSION IMMÉDIATE de la ligne de mapping (mirroring du
 *   nettoyage déjà pratiqué ailleurs dans le module, ex. `importproducts.class.php:1044-1049`) —
 *   pas de marqueur nécessaire, la ligne n'existe plus. Irréversible : exige une confirmation
 *   DISTINCTE (`$confirmDelete`, cf. `repairBatch()`) en plus du `confirm=1` général de l'appelant
 *   AJAX — AUCUN outil du module n'avait jusqu'ici d'opération destructive, ce mécanisme est
 *   inventé pour cette story (pas de pattern existant à recopier).
 *
 * Multi-boutiques (Epic 47, AC8) : `archive`/`delete` gate `doli2shopStoreSyncAllowed($store)`
 * AVANT tout appel réseau — ⚠️ cette fonction retourne un ARRAY (`['allowed' => bool, ...]`),
 * jamais un booléen brut ; toujours tester `$licenceCheck['allowed'] !== true` (piège déjà payé
 * sur l'epic 59 : `if (!doli2shopStoreSyncAllowed($store))` ne se déclencherait jamais, un
 * tableau non vide étant toujours vrai en PHP). `leave_draft` n'a besoin d'aucun appel réseau,
 * donc aucune gate licence.
 *
 * CRITICAL (Code Review 3-couches post-58-5) : `buildCandidateBaseQuery()` ne filtre `fk_store`
 * QUE si `$storeId > 0` (invariant §14) — avec `$storeId = 0` (chemin le PLUS fréquent : boutique
 * PAR DÉFAUT dans `admin/offsale_products.php`), un même lot peut mélanger des candidats de
 * PLUSIEURS boutiques réelles. `scanBatch()`/`repairBatch()` groupent donc désormais les
 * candidats par `dp.fk_store` RÉEL (colonne ajoutée au SELECT) et instancient un `ShopifyApi` +
 * une gate licence PAR GROUPE — jamais un seul client partagé entre boutiques différentes.
 * Pattern repris fidèlement de `VariantRepairService::repairBatch()`/`processStoreGroup()`, qui
 * portait déjà ce correctif CRITICAL (cf. son docblock). `fk_store = 0` (chemin historique) =
 * `$store = null`, jamais bloqué (invariant rétrocompat).
 *
 * HIGH (Code Review 3-couches post-58-5) : `archive`/`delete` respectent désormais le verrou
 * applicatif `sync_lock` (`llx_doli2shop_products.sync_lock`, même mécanisme que
 * `ImportProducts::isSyncLocked()`, TTL 5 minutes) AVANT tout appel réseau — sans ce garde-fou,
 * un CRON en cours de traitement du MÊME produit (verrou actif) pouvait re-basculer Shopify en
 * DRAFT juste après que ce service l'ait archivé/supprimé (course gagnée par le CRON). Un
 * candidat verrouillé est simplement REPORTÉ au lot suivant (ni marqué, ni compté en erreur).
 */
class OffSaleProductsService
{
    use LoggerTrait;
    use CronHelperTrait;

    /** Taille de lot par défaut si l'appelant (AJAX) n'en précise pas */
    const DEFAULT_BATCH_SIZE = 20;

    /** Borne haute de sécurité sur $limit (paramètre utilisateur via AJAX) */
    const MAX_BATCH_SIZE = 100;

    /** Actions applicables par repairBatch() */
    const ACTION_LEAVE_DRAFT = 'leave_draft';
    const ACTION_ARCHIVE = 'archive';
    const ACTION_DELETE = 'delete';

    /** Préfixe des identifiants Shopify de produit au format GID (comparaison normalisée de la garde G-P) */
    const SHOPIFY_PRODUCT_GID_PREFIX = 'gid://shopify/Product/';

    /** Valeurs persistées dans llx_doli2shop_products.offsale_action_status (AC6) */
    const STATUS_LEFT_DRAFT = 'left_draft';
    const STATUS_ARCHIVED = 'archived';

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
     * Compte le nombre de produits candidats (hors vente, déjà mappés, non traités), filtré
     * entity + fk_store conditionnel (invariant §14).
     *
     * @param int $storeId Rowid boutique (0 = toutes les boutiques de l'entité)
     * @return int
     */
    public function countCandidates($storeId = 0)
    {
        $sql = $this->buildCandidateBaseQuery('SELECT COUNT(*) as total', $storeId, 0);

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log('countCandidates() - Erreur requête: ' . $this->db->lasterror(), LOG_ERR);
            return 0;
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return (int) (isset($obj->total) ? $obj->total : 0);
    }

    /**
     * Passe DRY-RUN : scanne un lot de candidats SANS RIEN ÉCRIRE. Retourne le détail par
     * produit (référence, libellé, statut Shopify ACTUEL — RELU via l'API, jamais supposé à
     * partir d'un cache local — date de dernière synchronisation) pour affichage d'un aperçu
     * avant confirmation.
     *
     * @param int $afterId Curseur (dernier `dp.id` vu, 0 au premier lot)
     * @param int $storeId Rowid boutique (0 = toutes les boutiques de l'entité)
     * @param int $limit   Taille du lot (bornée [1, MAX_BATCH_SIZE])
     * @return array{rows:array,hasMore:bool,nextCursor:int}
     */
    public function scanBatch($afterId, $storeId = 0, $limit = self::DEFAULT_BATCH_SIZE)
    {
        $afterId = max(0, (int) $afterId);
        $limit = max(1, min((int) $limit, self::MAX_BATCH_SIZE));
        $storeId = (int) $storeId;

        $candidates = $this->fetchCandidatesBatch($afterId, $storeId, $limit);

        $rows = array();
        $maxIdSeen = $afterId;

        // CRITICAL multi-boutiques : groupe par fk_store RÉEL (jamais un seul client partagé
        // entre boutiques différentes, cf. docblock de classe) + gate licence PAR GROUPE avant
        // toute lecture réseau (LOW, cohérence avec repairBatch() — scanBatch() n'écrit rien mais
        // reste une lecture réseau qui ne doit pas viser une boutique non autorisée).
        $byStore = array();
        foreach ($candidates as $candidate) {
            $byStore[(int) $candidate->fk_store][] = $candidate;
            $maxIdSeen = max($maxIdSeen, (int) $candidate->id);
        }

        foreach ($byStore as $groupStoreId => $groupCandidates) {
            $groupStore = ((int) $groupStoreId > 0) ? $this->resolveStore((int) $groupStoreId) : null;

            $licenceCheck = $this->checkStoreLicence($groupStore);
            if ($licenceCheck['allowed'] !== true) {
                // Boutique non autorisée : PAS de lecture réseau pour ce groupe — statut inconnu
                // dans l'aperçu (jamais un appel Shopify avec les credentials d'une boutique non
                // licenciée, même en dry-run).
                foreach ($groupCandidates as $candidate) {
                    $rows[] = $this->buildPreviewRow($candidate, null);
                }
                continue;
            }

            // Construit l'API SEULEMENT si au moins un candidat existe pour CE groupe (évite un
            // client Shopify inutile).
            $groupShopifyApi = $this->createShopifyApi($groupStore);
            foreach ($groupCandidates as $candidate) {
                $rows[] = $this->buildPreviewRow($candidate, $groupShopifyApi);
            }
        }

        if (!empty($candidates)) {
            $this->logAction(
                ActionLogger::RESULT_SKIPPED,
                0,
                'Aperçu (dry-run) : ' . count($candidates) . ' produit(s) hors vente analysé(s)',
                $storeId
            );
        }

        return array(
            'rows' => $rows,
            'hasMore' => (count($candidates) === $limit),
            'nextCursor' => $maxIdSeen,
        );
    }

    /**
     * Passe d'APPLICATION (confirm=1 côté appelant) : applique l'action CHOISIE EXPLICITEMENT
     * par l'administrateur à tout un lot de candidats.
     *
     * Verrou de réentrance MySQL advisory PAR ENTITÉ, acquis en tout début de méthode, libéré
     * via `finally` — garanti même si une exception s'échappe du lot. Acquisition NON bloquante :
     * si le verrou est déjà détenu, retourne IMMÉDIATEMENT `lockBusy => true` sans même
     * interroger les candidats.
     *
     * `archive`/`delete` : gate licence par boutique (AC8) AVANT tout appel réseau au client de
     * CE groupe — appliquée PAR GROUPE `fk_store` (cf. `processStoreGroup()`), APRÈS acquisition
     * du verrou et récupération des candidats (storeId=0 peut mélanger plusieurs boutiques
     * réelles, cf. docblock de classe — impossible de gater avant de savoir lesquelles). Un
     * groupe bloqué ne fait échouer QUE ce groupe (`licenseBlocked => true` + candidats du groupe
     * comptés en erreur) ; les autres groupes du même lot continuent d'être traités normalement.
     *

     * `delete` exige `$confirmDelete === true` (double confirmation, AC4) — distinct du
     * `confirm=1` général déjà vérifié par l'appelant AJAX. Sans cela, retourne IMMÉDIATEMENT
     * `confirmRequired => true`, aucun candidat traité.
     *
     * @param int    $afterId       Curseur (dernier `dp.id` vu, 0 au premier lot)
     * @param int    $storeId       Rowid boutique (0 = toutes les boutiques de l'entité)
     * @param int    $limit         Taille du lot (bornée [1, MAX_BATCH_SIZE])
     * @param string $action        self::ACTION_LEAVE_DRAFT / ACTION_ARCHIVE / ACTION_DELETE
     * @param bool   $confirmDelete Confirmation DISTINCTE obligatoire pour ACTION_DELETE uniquement
     * @return array{processed:int,leftDraft:int,archived:int,deleted:int,errors:int,errorDetails:array,hasMore:bool,nextCursor:int,lockBusy:bool,licenseBlocked:bool,confirmRequired:bool}
     */
    public function repairBatch($afterId, $storeId = 0, $limit = self::DEFAULT_BATCH_SIZE, $action = self::ACTION_LEAVE_DRAFT, $confirmDelete = false)
    {
        $afterId = max(0, (int) $afterId);
        $limit = max(1, min((int) $limit, self::MAX_BATCH_SIZE));
        $storeId = (int) $storeId;

        $result = array(
            'processed' => 0,
            'leftDraft' => 0,
            'archived' => 0,
            'deleted' => 0,
            'errors' => 0,
            'errorDetails' => array(),
            'hasMore' => false,
            'nextCursor' => $afterId,
            'lockBusy' => false,
            'licenseBlocked' => false,
            'confirmRequired' => false,
        );

        if (!in_array($action, array(self::ACTION_LEAVE_DRAFT, self::ACTION_ARCHIVE, self::ACTION_DELETE), true)) {
            $result['errorDetails'][] = 'Action inconnue: ' . $action;
            $result['errors']++;
            return $result;
        }

        // AC4 : double confirmation obligatoire pour l'action irréversible. Vérifiée AVANT toute
        // gate licence / verrou / requête candidats — aucun effet de bord possible sans elle.
        if ($action === self::ACTION_DELETE && $confirmDelete !== true) {
            $result['confirmRequired'] = true;
            return $result;
        }

        $needsNetwork = in_array($action, array(self::ACTION_ARCHIVE, self::ACTION_DELETE), true);

        // CRITICAL multi-boutiques : la gate licence NE PEUT PLUS se faire ici, avant même de
        // savoir quelles boutiques sont réellement présentes dans le lot — buildCandidateBaseQuery()
        // ne filtre fk_store QUE si $storeId > 0 (invariant §14), donc storeId=0 (boutique par
        // défaut, chemin le PLUS fréquent) peut mélanger plusieurs boutiques réelles. La gate est
        // désormais appliquée PAR GROUPE, après récupération des candidats (cf. processStoreGroup()),
        // pattern VariantRepairService::repairBatch()/processStoreGroup().
        $lockName = 'offsale_products_' . $this->entity;
        if (!$this->acquireCronLock($lockName)) {
            $result['lockBusy'] = true;
            $this->log('repairBatch() - verrou déjà détenu pour entity=' . $this->entity . ', lot ignoré', LOG_INFO);
            return $result;
        }

        try {
            $candidates = $this->fetchCandidatesBatch($afterId, $storeId, $limit);

            if (empty($candidates)) {
                return $result;
            }

            // Groupe par fk_store RÉEL — CRITICAL multi-boutiques : un ShopifyApi + une gate
            // licence PAR GROUPE, jamais un seul client partagé entre boutiques différentes.
            $byStore = array();
            $maxIdSeen = $afterId;
            foreach ($candidates as $candidate) {
                $byStore[(int) $candidate->fk_store][] = $candidate;
                $maxIdSeen = max($maxIdSeen, (int) $candidate->id);
            }

            foreach ($byStore as $groupStoreId => $groupCandidates) {
                $this->processStoreGroup((int) $groupStoreId, $groupCandidates, $action, $needsNetwork, $result);
            }

            $result['hasMore'] = (count($candidates) === $limit);
            $result['nextCursor'] = $maxIdSeen;
        } finally {
            $this->releaseCronLock($lockName);
        }

        return $result;
    }

    /**
     * Traite tous les candidats d'UNE boutique (ou du groupe fallback fk_store=0) : résout la
     * boutique, applique la gate licence (`archive`/`delete` uniquement), instancie le client
     * Shopify DÉDIÉ, puis traite chaque candidat. Toute résolution impossible (boutique non
     * autorisée) fait skip TOUT le groupe (jamais de repli vers une autre boutique) — pattern
     * `VariantRepairService::processStoreGroup()`.
     *
     * @param int    $groupStoreId   Rowid boutique de ce groupe (0 = fallback historique)
     * @param array  $groupCandidates Candidats de ce groupe
     * @param string $action
     * @param bool   $needsNetwork   true pour ACTION_ARCHIVE/ACTION_DELETE
     * @param array  $result         Rapport cumulé (modifié par référence)
     * @return void
     */
    private function processStoreGroup($groupStoreId, array $groupCandidates, $action, $needsNetwork, array &$result)
    {
        $groupStoreId = (int) $groupStoreId;
        $groupStore = ($groupStoreId > 0) ? $this->resolveStore($groupStoreId) : null;

        if (!$needsNetwork) {
            // ACTION_LEAVE_DRAFT : aucun appel réseau, aucune gate licence nécessaire.
            foreach ($groupCandidates as $candidate) {
                $this->processOneCandidate($candidate, $action, null, $result);
            }
            return;
        }

        // AC8 : ⚠️ doli2shopStoreSyncAllowed() retourne un ARRAY — tester explicitement
        // ['allowed'] !== true, jamais le retour brut (un tableau non vide est toujours "vrai"
        // en PHP, le garde-fou ne se déclencherait jamais).
        $licenceCheck = $this->checkStoreLicence($groupStore);
        if ($licenceCheck['allowed'] !== true) {
            $this->skipGroupDueToLicense($groupCandidates, $groupStoreId, $licenceCheck, $result);
            return;
        }

        $groupShopifyApi = $this->createShopifyApi($groupStore);
        foreach ($groupCandidates as $candidate) {
            $this->processOneCandidate($candidate, $action, $groupShopifyApi, $result, $groupStore);
        }
    }

    /**
     * Marque tous les candidats d'un groupe boutique comme ignorés (licence refusée) — AUCUN
     * appel réseau tenté pour ce groupe. Pattern `VariantRepairService::skipGroup()`.
     *
     * `licenseBlocked` reste exposé au niveau du résultat global pour signaler à l'appelant
     * qu'AU MOINS un groupe a été bloqué par la licence (peut coexister avec des candidats
     * traités avec succès dans d'autres groupes du même lot, cf. AJAX qui ne coupe désormais le
     * lot que si RIEN n'a été traité).
     *
     * @param array $groupCandidates
     * @param int   $groupStoreId
     * @param array $licenceCheck
     * @param array $result
     * @return void
     */
    private function skipGroupDueToLicense(array $groupCandidates, $groupStoreId, array $licenceCheck, array &$result)
    {
        $reason = isset($licenceCheck['reason']) ? $licenceCheck['reason'] : 'unknown';
        $result['licenseBlocked'] = true;

        foreach ($groupCandidates as $candidate) {
            $result['processed']++;
            $result['errors']++;
            $fkProduct = (int) $candidate->fk_product;
            $message = "Produit #$fkProduct : traitement ignoré — boutique #$groupStoreId non autorisée (licence: $reason)";
            $result['errorDetails'][] = $message;
            $this->logAction(ActionLogger::RESULT_SKIPPED, $fkProduct, $message, $groupStoreId);
        }

        $this->log('repairBatch() - boutique #' . $groupStoreId . ' non autorisée (reason=' . $reason . '), ' . count($groupCandidates) . ' candidat(s) ignoré(s)', LOG_WARNING);
    }

    // =========================================================================
    // Implémentation interne
    // =========================================================================

    /**
     * Traite UN candidat selon l'action choisie. Toute exception est catchée (non-blocage du
     * lot) — pattern DiscountRepairService::processOneCandidate().
     *
     * @param object      $candidate  {id, fk_product, shopifyProductId, fk_store, sync_lock, sync_lock_age_seconds, ref, label, tms}
     * @param string      $action
     * @param ShopifyApi|null $shopifyApi Null si $action === ACTION_LEAVE_DRAFT (aucun appel réseau)
     * @param array       $result     Rapport cumulé (par référence)
     * @param object|null $groupStore Boutique déjà résolue par `processStoreGroup()` (null = groupe fallback fk_store = 0 ou non résolue)
     * @return void
     */
    private function processOneCandidate($candidate, $action, $shopifyApi, array &$result, $groupStore = null)
    {
        $fkProduct = (int) $candidate->fk_product;

        // G-A (2.7.0) : défense en profondeur de G-S, AVANT le contrôle `sync_lock`, AVANT tout appel réseau et AVANT tout marquage (y compris
        // ACTION_LEAVE_DRAFT : ne jamais marquer une déclinaison « laissée en brouillon »). Fenêtre scan -> application, futur appelant, ligne devenue enfant
        // lié entre-temps. Lecture illisible (null) : écarté (fail-closed).
        $linkedChild = $this->isLinkedChildProduct($fkProduct);
        if ($linkedChild !== false) {
            $this->skipGuardedCandidate($candidate, $result, $linkedChild === null
                ? "Produit #$fkProduct : lecture des déclinaisons impossible, ignoré par prudence (ni archivage, ni suppression, ni marquage)"
                : "Produit #$fkProduct : déclinaison d'un produit parent, ignoré (ni archivage, ni suppression, ni marquage)", 'G-A', $linkedChild === null);
            return;
        }
        // G-P (2.7.0) : produit Shopify PARTAGÉ avec un autre produit Dolibarr (ex-enfant délié, ligne héritée) : même traitement, mêmes modes.
        $sharedProduct = $this->isShopifyProductShared($candidate);
        if ($sharedProduct !== false) {
            $this->skipGuardedCandidate($candidate, $result, $sharedProduct === null
                ? "Produit #$fkProduct : lecture des produits Shopify partagés impossible, ignoré par prudence (ni archivage, ni suppression, ni marquage)"
                : "Produit #$fkProduct : produit Shopify partagé avec un autre produit Dolibarr, ignoré (ni archivage, ni suppression, ni marquage)", 'G-P', $sharedProduct === null);
            return;
        }

        // HIGH (Code Review 3-couches post-58-5) : respecte le verrou applicatif sync_lock posé
        // par ImportProducts::syncProduct() (même TTL 5 minutes que isSyncLocked()) AVANT tout
        // appel réseau — sans ce garde-fou, un CRON en train de traiter CE produit au même
        // instant pourrait re-basculer Shopify en DRAFT juste après que ce service l'ait
        // archivé/supprimé (course gagnée par le CRON, symptôme même que l'AC5 devait empêcher,
        // via une fenêtre de course au lieu du cycle des 24h). Candidat simplement REPORTÉ au lot
        // suivant (ni marqué, ni compté en erreur/traité) — le CRON libère son verrou en <5 min.
        // ACTION_LEAVE_DRAFT n'appelle jamais Shopify : aucun risque de course, pas de garde ici.
        if ($action !== self::ACTION_LEAVE_DRAFT && $this->isCandidateSyncLocked($candidate)) {
            $this->log("processOneCandidate() - Produit #$fkProduct : synchronisation CRON en cours (sync_lock actif), report au lot suivant", LOG_INFO);
            return;
        }

        $result['processed']++;
        $mappingRowId = (int) $candidate->id;
        $shopifyProductId = (string) $candidate->shopifyProductId;

        try {
            switch ($action) {
                case self::ACTION_LEAVE_DRAFT:
                    $this->markOffsaleStatus($mappingRowId, self::STATUS_LEFT_DRAFT);
                    $result['leftDraft']++;
                    $this->logAction(ActionLogger::RESULT_SUCCESS, $fkProduct, "Produit #$fkProduct : laissé en brouillon (aucun appel réseau)", $candidate->fk_store ?? 0);
                    break;

                case self::ACTION_ARCHIVE:
                    if ($shopifyApi->archiveProduct($shopifyProductId)) {
                        $this->markOffsaleStatus($mappingRowId, self::STATUS_ARCHIVED);
                        $result['archived']++;
                        $this->logAction(ActionLogger::RESULT_SUCCESS, $fkProduct, "Produit #$fkProduct : archivé sur Shopify (ID $shopifyProductId)", $candidate->fk_store ?? 0);
                    } else {
                        $result['errors']++;
                        $message = "Produit #$fkProduct : échec archivage Shopify (ID $shopifyProductId)";
                        $result['errorDetails'][] = $message;
                        $this->logAction(ActionLogger::RESULT_ERROR, $fkProduct, $message, $candidate->fk_store ?? 0);
                    }
                    break;

                case self::ACTION_DELETE:
                    if ($shopifyApi->deleteProduct($shopifyProductId)) {
                        // `deleteProduct()` traite « produit déjà absent chez Shopify » comme un SUCCÈS (idempotent, isProductAlreadyGoneError()) :
                        // un produit supprimé à la main ne reboucle donc pas ; seul un échec SQL local arrive ici.
                        $mappingOutcome = $this->deleteMappingRow($mappingRowId, $fkProduct, (int) ($candidate->fk_store ?? 0), $groupStore, $shopifyProductId);
                        if ($mappingOutcome !== false) {
                            $result['deleted']++;
                            $this->logAction(ActionLogger::RESULT_SUCCESS, $fkProduct, $mappingOutcome === 'absent'
                                ? "Produit #$fkProduct : supprimé sur Shopify, mapping déjà absent (ID $shopifyProductId)"
                                : "Produit #$fkProduct : supprimé sur Shopify et mapping retiré (ID $shopifyProductId)", $candidate->fk_store ?? 0);
                        } else {
                            $result['errors']++;
                            $message = "Produit #$fkProduct : supprimé sur Shopify (ID $shopifyProductId) mais mapping/inventaire NON retirés (erreur SQL, annulé), nouvelle tentative au prochain passage";
                            $result['errorDetails'][] = $message;
                            $this->logAction(ActionLogger::RESULT_ERROR, $fkProduct, $message, $candidate->fk_store ?? 0);
                        }
                    } else {
                        $result['errors']++;
                        $message = "Produit #$fkProduct : échec suppression Shopify (ID $shopifyProductId)";
                        $result['errorDetails'][] = $message;
                        $this->logAction(ActionLogger::RESULT_ERROR, $fkProduct, $message, $candidate->fk_store ?? 0);
                    }
                    break;
            }
        } catch (\Throwable $e) {
            $result['errors']++;
            $message = "Exception traitement produit #$fkProduct: " . $e->getMessage();
            $result['errorDetails'][] = $message;
            $this->logAction(ActionLogger::RESULT_ERROR, $fkProduct, $message, $candidate->fk_store ?? 0);
            $this->log('processOneCandidate() - ' . $message, LOG_ERR);
        }
    }

    /**
     * Construit une ligne d'aperçu (dry-run) pour UN candidat, sans rien écrire. Le statut
     * Shopify est RELU via l'API (jamais supposé) — AC4.
     *
     * @param object          $candidate  {id, fk_product, shopifyProductId, fk_store, sync_lock, sync_lock_age_seconds, ref, label, tms}
     * @param ShopifyApi|null $shopifyApi Null = boutique non autorisée (licence) pour ce groupe,
     *                                    AUCUNE lecture réseau tentée — shopifyStatus reste null.
     * @return array
     */
    private function buildPreviewRow($candidate, $shopifyApi)
    {
        $shopifyStatus = null;
        if ($shopifyApi !== null) {
            try {
                $shopifyStatus = $shopifyApi->getProductStatus((string) $candidate->shopifyProductId);
            } catch (\Throwable $e) {
                $this->log('buildPreviewRow() - Erreur lecture statut Shopify (ID ' . $candidate->shopifyProductId . '): ' . $e->getMessage(), LOG_WARNING);
            }
        }

        return array(
            'mappingRowId' => (int) $candidate->id,
            'fkProduct' => (int) $candidate->fk_product,
            'ref' => isset($candidate->ref) ? (string) $candidate->ref : '',
            'label' => isset($candidate->label) ? (string) $candidate->label : '',
            'shopifyProductId' => (string) $candidate->shopifyProductId,
            'shopifyStatus' => $shopifyStatus,
            'lastSync' => isset($candidate->tms) ? $candidate->tms : null,
        );
    }

    /**
     * Vérifie le verrou applicatif `sync_lock` (`llx_doli2shop_products.sync_lock`) AVANT toute
     * action réseau sur ce candidat — HIGH (Code Review 3-couches post-58-5). Reproduit le MÊME
     * TTL 5 minutes qu'`ImportProducts::isSyncLocked()` (cf. cette méthode par nom)
     * — logique dupliquée plutôt que réutilisée : méthode PRIVÉE de l'autre classe, aucune
     * dépendance croisée introduite entre les deux services.
     *
     * L'âge est calculé PAR LE MOTEUR SQL (`sync_lock_age_seconds`, même horloge et même fuseau que
     * `sync_lock = NOW()`), jamais par strtotime()/time() en PHP (décalage de fuseau PHP/SQL).
     * Âge illisible (NULL, vide, absent) = verrou traité comme expiré, comme ImportProducts.
     *
     * @param object $candidate Doit porter ->sync_lock et ->sync_lock_age_seconds (SELECT de fetchCandidatesBatch())
     * @return bool
     */
    private function isCandidateSyncLocked($candidate)
    {
        $syncLock = isset($candidate->sync_lock) ? $candidate->sync_lock : null;
        if (empty($syncLock)) {
            return false;
        }

        $lockExpireSeconds = 5 * 60; // 5 minutes, même TTL qu'ImportProducts::isSyncLocked()
        if (!isset($candidate->sync_lock_age_seconds) || $candidate->sync_lock_age_seconds === '') {
            return false; // âge illisible : traité comme expiré (jamais de verrou éternel)
        }

        return (int) $candidate->sync_lock_age_seconds < $lockExpireSeconds;
    }

    /**
     * Marque la ligne de mapping comme traitée (idempotence — exclue des lots suivants).
     *
     * @param int    $mappingRowId Rowid `llx_doli2shop_products.id`
     * @param string $status       self::STATUS_LEFT_DRAFT / STATUS_ARCHIVED
     * @return void
     */
    private function markOffsaleStatus($mappingRowId, $status)
    {
        $sql = "UPDATE " . MAIN_DB_PREFIX . "doli2shop_products";
        $sql .= " SET offsale_action_status = '" . $this->db->escape($status) . "'";
        $sql .= " WHERE id = " . (int) $mappingRowId;
        $sql .= " AND entity = " . (int) $this->entity;

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("markOffsaleStatus() - Erreur marquage mapping (id=#$mappingRowId): " . $this->db->lasterror(), LOG_ERR);
        }
    }

    /**
     * Supprime les lignes de mapping du produit Shopify supprimé (ACTION_DELETE) ET l'inventaire des produits Dolibarr
     * correspondants, dans la MÊME transaction (story purge-produit-inventaire-shopify-non-vide, lot B) : l'inventaire se lit
     * en priorité pour les envois de stock, une ligne laissée ferait viser un article mort si le produit repasse « en vente ».
     *
     * Produits visés (décision D1 du 11/11) : le produit du candidat ET, pour un parent à déclinaisons, toutes ses
     * déclinaisons (lignes de la MÊME boutique portant le même `shopifyProductId` ou `fk_product_parent` = le produit) : le
     * produit Shopify entier est supprimé, rien ne doit plus y pointer. Les `fk_product` sont lus AVANT la suppression.
     *
     * Portée de l'inventaire (décision D2) : boutique par défaut = `fk_store IN (0, défaut)` MÊME quand la ligne lue est
     * historique (`fk_store = 0`, résolue par `resolveDefaultStore()`) ; boutique secondaire = `= S` ; boutique de la ligne
     * introuvable : repli STRICT sur `fk_store = <boutique de la ligne>`. Jamais une autre boutique.
     *
     * L'inventaire n'est supprimé que si le mapping a affecté au moins une ligne. Erreur SQL : rollback des deux, `LOG_ERR`,
     * retour false (l'appelant compte une erreur et n'écrit pas « mapping retiré »).
     *
     * @param int         $mappingRowId      Rowid `llx_doli2shop_products.id` du candidat
     * @param int         $dolibarrProductId Produit Dolibarr du candidat
     * @param int         $mappingStoreId    `fk_store` de la ligne (0 = historique)
     * @param object|null $groupStore        Boutique déjà résolue du groupe (null : résolue ici)
     * @param string      $shopifyProductId  Produit Shopify supprimé ('' : seule la ligne du candidat)
     * @return bool|string                    true = mapping retiré, 'absent' = ligne déjà absente (rien supprimé), false = erreur (rien changé)
     */
    private function deleteMappingRow($mappingRowId, $dolibarrProductId = 0, $mappingStoreId = 0, $groupStore = null, $shopifyProductId = '')
    {
        $dolibarrProductId = (int) $dolibarrProductId;
        $mappingStoreId = (int) $mappingStoreId;
        $entity = (int) $this->entity;
        $prefix = MAIN_DB_PREFIX;

        // Portée de l'inventaire (D2), décidée AVANT d'ouvrir la transaction.
        $inventoryStoreId = $mappingStoreId;
        $inventoryIsDefault = false;
        if ($mappingStoreId > 0) {
            $store = ($groupStore !== null && (int) ($groupStore->rowid ?? 0) === $mappingStoreId)
                ? $groupStore
                : $this->resolveStore($mappingStoreId);
            if ($store === null || $store === false) {
                $this->log("deleteMappingRow() - boutique #$mappingStoreId introuvable : inventaire borné STRICTEMENT à fk_store = $mappingStoreId (mapping id=#$mappingRowId)", LOG_WARNING);
            } else {
                $inventoryIsDefault = !empty($store->is_default);
            }
        } else {
            $defaultStore = $this->resolveDefaultStore();
            if ($defaultStore !== null && (int) ($defaultStore->rowid ?? 0) > 0) {
                $inventoryStoreId = (int) $defaultStore->rowid;
                $inventoryIsDefault = true;
            }
        }

        // Lignes visées : le candidat (`id`), plus ses déclinaisons : lignes ENFANTS (`fk_product_parent` > 0) du même produit
        // Shopify (identifiant numérique ou GID), ou enfants du produit ET du même produit Shopify, ou enfants LIÉS par combinaison au produit dont la ligne héritée
        // (`fk_product_parent` NULL) porte le même produit Shopify. Un produit simple qui
        // partage l'identifiant n'est jamais visé ; un enfant DÉLIÉ (`variant_repair_status = 2`) garde volontairement
        // l'ancien identifiant : exclu des bras « frères » (même règle que le nettoyage « produit disparu »). Portée de
        // boutique des frères (règle 66-21) : boutique par défaut = `IN (0, défaut)` (un parent en X peut avoir des enfants
        // en 0), sinon STRICTEMENT la boutique de la ligne.
        // La transaction s'ouvre AVANT la construction du filtre : la sonde de présence de la table des combinaisons (lecture) y est aussi comprise.
        $this->db->begin();

        $rowWhere = 'entity = ' . $entity . ' AND (id = ' . (int) $mappingRowId;
        $shopifyNumericId = $this->normalizeShopifyProductId(trim((string) $shopifyProductId));
        if ($shopifyNumericId !== '') {
            $sameShopifyProduct = "(shopifyProductId = '" . $this->db->escape($shopifyNumericId) . "'"
                . " OR shopifyProductId = '" . $this->db->escape('gid://shopify/Product/' . $shopifyNumericId) . "')";
            $siblingArms = array('(' . $sameShopifyProduct . ' AND fk_product_parent > 0)');
            if ($dolibarrProductId > 0) {
                // (Le bras « fk_product_parent = produit supprimé ET même produit Shopify » est déjà couvert par le premier bras : `$dolibarrProductId` > 0.)
                // Exception (b) de G-P : enfant encore LIÉ par combinaison au produit supprimé dont la ligne héritée (`fk_product_parent` NULL) porte le même
                // produit Shopify : rien ne doit plus y pointer non plus (ni la ligne, ni son inventaire). Table des combinaisons absente : aucun enfant lié.
                if (!CombinationTablePresence::isAbsent($this->db)) {
                    $siblingArms[] = '(' . $sameShopifyProduct . ' AND fk_product_parent IS NULL AND fk_product IN (SELECT pacdel.fk_product_child FROM '
                        . MAIN_DB_PREFIX . 'product_attribute_combination pacdel WHERE pacdel.fk_product_parent = ' . $dolibarrProductId . '))';
                }
            }
            if ($inventoryIsDefault && $inventoryStoreId > 0) {
                $siblingStoreScope = 'fk_store IN (0, ' . $inventoryStoreId . ')';
            } else {
                $siblingStoreScope = 'fk_store = ' . $mappingStoreId;
            }
            $rowWhere .= ' OR ((' . implode(' OR ', $siblingArms) . ') AND ' . $siblingStoreScope
                . ' AND (variant_repair_status IS NULL OR variant_repair_status <> 2))';
        }
        $rowWhere .= ')';

        $resql = $this->db->query('SELECT DISTINCT fk_product FROM ' . MAIN_DB_PREFIX . 'doli2shop_products WHERE ' . $rowWhere);
        if (!$resql) {
            $this->db->rollback();
            $this->log("deleteMappingRow() - Erreur lecture des produits du mapping (id=#$mappingRowId): " . $this->db->lasterror(), LOG_ERR);
            return false;
        }
        $productIds = array();
        while ($row = $this->db->fetch_object($resql)) {
            $productIds[] = (int) $row->fk_product;
        }
        $this->db->free($resql);

        $resql = $this->db->query('DELETE FROM ' . MAIN_DB_PREFIX . 'doli2shop_products WHERE ' . $rowWhere);
        if (!$resql) {
            $this->db->rollback();
            $this->log("deleteMappingRow() - Erreur suppression mapping (id=#$mappingRowId): " . $this->db->lasterror(), LOG_ERR);
            return false;
        }

        $mappingRowsDeleted = (int) $this->db->affected_rows($resql);
        if ($mappingRowsDeleted >= 1 && !empty($productIds)) {
            $inventorySql = doli2shopBuildInventoryDeleteSql($prefix, $entity, $productIds, $inventoryStoreId, $inventoryIsDefault);
            if ($inventorySql !== '') {
                if ($inventoryStoreId <= 0) {
                    $inventorySql .= ' AND fk_store = 0';   // ligne historique sans boutique par défaut connue : strict sur 0
                }
                $resqlInventory = $this->db->query($inventorySql);
                if (!$resqlInventory) {
                    $this->db->rollback();
                    $this->log("deleteMappingRow() - Erreur suppression inventaire (produit #$dolibarrProductId, mapping id=#$mappingRowId, mapping conservé): " . $this->db->lasterror(), LOG_ERR);
                    return false;
                }
            }
        }

        if (!($this->db->commit() > 0)) {
            // DoliDB::commit() rend 0 en échec, jamais false. Le cœur ne remet pas le compteur à 0 sur un COMMIT en échec :
            // rollback obligatoire, APRÈS la lecture de la cause (le rollback est une requête et écrase lasterror()).
            $commitError = $this->db->lasterror();
            $this->db->rollback();
            $this->log("deleteMappingRow() - Échec du commit (mapping id=#$mappingRowId): " . $commitError, LOG_ERR);
            return false;
        }
        if ($mappingRowsDeleted < 1) {
            $this->log("deleteMappingRow() - mapping id=#$mappingRowId déjà absent (rien supprimé, inventaire intact)", LOG_INFO);
            return 'absent';
        }
        return true;
    }

    /**
     * Boutique par défaut de l'entité (StoreService::getDefault()), ou null. Seam mockable en test.
     *
     * @return object|null
     */
    protected function resolveDefaultStore()
    {
        return $this->createStoreService()->getDefault();
    }

    /**
     * Résout l'objet boutique (StoreService::fetch()) à partir d'un rowid, ou null si
     * $storeId <= 0 (chemin fallback/toutes boutiques — jamais bloqué, invariant rétrocompat).
     *
     * @param int $storeId
     * @return object|null
     */
    protected function resolveStore($storeId)
    {
        if ((int) $storeId <= 0) {
            return null;
        }
        return $this->createStoreService()->fetch((int) $storeId);
    }

    /**
     * Factory protégée StoreService — mockable en test unitaire.
     *
     * @return StoreService
     */
    protected function createStoreService()
    {
        return new StoreService($this->db, $this->entity);
    }

    /**
     * Factory protégée ShopifyApi::forStore() — mockable en test unitaire (pattern
     * VariantRepairService::createProductImporter()).
     *
     * @param object|null $store
     * @return ShopifyApi
     */
    protected function createShopifyApi($store)
    {
        return ShopifyApi::forStore($this->db, $store, $this->entity);
    }

    /**
     * Gate licence par boutique — wrapper mockable autour de la fonction globale
     * `doli2shopStoreSyncAllowed()` (pattern `variantrepairservice.class.php:570`).
     *
     * @param object|null $store
     * @return array{allowed:bool,status:string,reason:string}
     */
    protected function checkStoreLicence($store)
    {
        return doli2shopStoreSyncAllowed($store);
    }

    /**
     * Récupère un lot paginé de candidats (pagination PAR CLÉ sur `dp.id`), filtré entity +
     * fk_store conditionnel (invariant §14) + `offsale_action_status IS NULL` (exclut les
     * candidats déjà traités).
     *
     * @param int $afterId Curseur : ne renvoie que les candidats avec `dp.id` STRICTEMENT supérieur
     * @param int $storeId
     * @param int $limit
     * @return object[] Lignes {id, fk_product, shopifyProductId, fk_store, sync_lock, sync_lock_age_seconds, ref, label, tms}, triées par id ASC
     */
    protected function fetchCandidatesBatch($afterId, $storeId, $limit)
    {
        // dp.fk_store (CRITICAL multi-boutiques : groupage par boutique RÉELLE, cf. docblock de
        // classe) + dp.sync_lock (HIGH : garde-fou anti-course avec le CRON, isCandidateSyncLocked())
        // ajoutés au SELECT — Code Review 3-couches post-58-5.
        // sync_lock_age_seconds (story 66-24) : âge du verrou calculé par le moteur SQL (même horloge que
        // `sync_lock = NOW()`), jamais par strtotime()/time() en PHP.
        $sql = $this->buildCandidateBaseQuery('SELECT dp.id, dp.fk_product, dp.shopifyProductId, dp.fk_store, dp.sync_lock, (UNIX_TIMESTAMP() - UNIX_TIMESTAMP(dp.sync_lock)) AS sync_lock_age_seconds, dp.tms, p.ref, p.label', $storeId, $afterId);
        $sql .= " ORDER BY dp.id ASC";
        $sql .= $this->db->plimit((int) $limit, 0);

        $candidates = array();
        $resql = $this->db->query($sql);
        if ($resql) {
            while ($obj = $this->db->fetch_object($resql)) {
                $candidates[] = $obj;
            }
            $this->db->free($resql);
        } else {
            $this->log('fetchCandidatesBatch() - Erreur requête: ' . $this->db->lasterror(), LOG_ERR);
        }
        return $candidates;
    }

    /**
     * Requête de base commune à countCandidates() et fetchCandidatesBatch().
     *
     * @param string $selectClause Ex. "SELECT COUNT(*) as total" ou "SELECT dp.id, ..."
     * @param int    $storeId
     * @param int    $afterId      0 = pas de filtre curseur (utilisé pour le comptage)
     * @return string
     */
    private function buildCandidateBaseQuery($selectClause, $storeId, $afterId)
    {
        $sql = $selectClause . " FROM " . MAIN_DB_PREFIX . "doli2shop_products dp";
        $sql .= " INNER JOIN " . MAIN_DB_PREFIX . "product p ON p.rowid = dp.fk_product";
        // G-P, pré-filtre (2.7.0) : identifiants Shopify NORMALISÉS portés par au moins DEUX produits Dolibarr de l'entité, calculés UNE fois (un parcours de la
        // table) au lieu d'un parcours par candidat (llx_doli2shop_products n'a aucun index sur shopifyProductId). Jointure 1-1 sur la clé de groupe (aucune
        // duplication de ligne). Le contrôle exact de G-P (boutique, exceptions) n'est évalué QUE pour les rares candidats dont l'identifiant est partagé.
        $sql .= " LEFT JOIN (SELECT TRIM(LEADING '" . self::SHOPIFY_PRODUCT_GID_PREFIX . "' FROM dpdup.shopifyProductId) AS shared_shopify_id"
            . " FROM " . MAIN_DB_PREFIX . "doli2shop_products dpdup WHERE dpdup.entity = " . (int) $this->entity
            . " GROUP BY TRIM(LEADING '" . self::SHOPIFY_PRODUCT_GID_PREFIX . "' FROM dpdup.shopifyProductId)"
            . " HAVING COUNT(DISTINCT dpdup.fk_product) > 1) dupe"
            . " ON dupe.shared_shopify_id = TRIM(LEADING '" . self::SHOPIFY_PRODUCT_GID_PREFIX . "' FROM dp.shopifyProductId)";
        $sql .= " WHERE dp.entity = " . (int) $this->entity;
        // Produit parent/simple uniquement — l'archivage/suppression Shopify porte sur le
        // produit ENTIER, jamais sur une déclinaison seule (AC4, hors périmètre 2042-2139).
        $sql .= " AND dp.fk_product_parent IS NULL";
        // Mapping valide uniquement (jamais un TEMP_LOCK_* en cours de pose) — underscores
        // échappés (wildcard LIKE), même si les IDs Shopify sont purement numériques en pratique.
        $sql .= " AND dp.shopifyProductId NOT LIKE 'TEMP\\_LOCK\\_%'";
        $sql .= " AND p.tosell = 0";
        $sql .= " AND dp.offsale_action_status IS NULL";
        // 2.7.0 : la table des combinaisons du cœur est ABSENTE quand le module Variantes n'a jamais été activé : aucun produit n'est alors une
        // déclinaison, et les deux fragments qui la lisent sont omis (jusqu'ici la requête échouait, l'outil entier restait muet sous un LOG_ERR).
        $combinationsAbsent = CombinationTablePresence::isAbsent($this->db);
        // MEDIUM (Code Review 3-couches post-58-5) : un produit PARENT hors vente peut porter des
        // déclinaisons ENCORE en vente (tosell=1) — le candidat n'est sélectionné aujourd'hui que
        // sur le tosell du PARENT. Archiver/supprimer le produit Shopify entier retirerait alors
        // des variantes que Dolibarr considère toujours vendables. Tranché : EXCLURE ces parents
        // des candidats (jamais se contenter de les signaler dans l'aperçu) — l'action de cet
        // outil porte sur le produit ENTIER (AC4), elle ne peut pas être partielle par variante.
        if (!$combinationsAbsent) {
            $sql .= " AND NOT EXISTS (";
            $sql .= "     SELECT 1 FROM " . MAIN_DB_PREFIX . "product_attribute_combination pac";
            $sql .= "     INNER JOIN " . MAIN_DB_PREFIX . "product pchild ON pchild.rowid = pac.fk_product_child";
            $sql .= "     WHERE pac.fk_product_parent = p.rowid AND pchild.tosell = 1";
            $sql .= " )";
            // G-S (2.7.0) : un produit ENFANT d'une combinaison (déclinaison) n'est JAMAIS candidat, même si `fk_product_parent` est NULL au mapping
            // (ligne héritée : produit Shopify du PARENT) — archiver/supprimer viserait le produit Shopify ENTIER du parent. Source de vérité = la
            // combinaison (comme G0), pas la colonne de diagnostic. Sous-requête corrélée NOT EXISTS : aucun agrégat (ONLY_FULL_GROUP_BY sans effet).
            // Aucun filtre `entity` : la table des combinaisons PORTE `entity` (cœurs 18/23/24) mais le produit enfant est identifié par son rowid,
            // et une déclinaison reste exclue quelle que soit l'entité de sa combinaison (fail-closed).
            $sql .= " AND NOT EXISTS (";
            $sql .= "     SELECT 1 FROM " . MAIN_DB_PREFIX . "product_attribute_combination pacchild";
            $sql .= "     WHERE " . str_replace(array('{alias}', '{child}'), array('pacchild', 'p.rowid'), CombinationTablePresence::LINKED_CHILD_SQL);
            $sql .= " )";
        }
        // G-P (2.7.0) : produit Shopify PARTAGÉ avec un autre produit Dolibarr (ex-enfant délié, toute ligne héritée) : jamais candidat.
        $sql .= " AND (dupe.shared_shopify_id IS NULL OR NOT EXISTS (" . $this->buildSharedShopifyProductSql(
            'dp.fk_product',
            "TRIM(LEADING '" . self::SHOPIFY_PRODUCT_GID_PREFIX . "' FROM dp.shopifyProductId)",
            'dp.fk_store',
            !$combinationsAbsent
        ) . "))";
        if ((int) $storeId > 0) {
            $sql .= " AND dp.fk_store = " . (int) $storeId;
        } else {
            // 2.6.3 : `storeId = 0` (toutes les boutiques) ne rend plus que les lignes `fk_store = 0` ou de boutiques
            // VIVANTES. Une ligne de boutique supprimée (fantôme) serait groupée sous une boutique introuvable, puis
            // traitée avec le client de la boutique PAR DÉFAUT : archivage/suppression contre la mauvaise boutique.
            $sql .= doli2shopBuildLiveStoreSqlFilter(MAIN_DB_PREFIX, (int) $this->entity, 'dp.fk_store');
        }
        if ((int) $afterId > 0) {
            $sql .= " AND dp.id > " . (int) $afterId;
        }

        return $sql;
    }

    /**
     * Fragment G-P (2.7.0) : « un AUTRE produit Dolibarr porte-t-il le MÊME produit Shopify ? » Construit une fois, utilisé deux fois (sélection : colonnes
     * corrélées de `dp` ; action : littéraux) pour que les deux ne divergent jamais.
     *
     * Règle : ligne `dpshared` de la même entité, d'un AUTRE produit Dolibarr, dont `shopifyProductId` vaut l'identifiant normalisé du candidat (forme
     * numérique ou `gid://shopify/Product/<n>`) et dont la boutique est compatible : égale OU l'une des deux à 0 (règle 66-21 : parent en boutique X,
     * enfants hérités en `fk_store = 0` ; plus large = plus de refus = fail-closed), les lignes d'une boutique SUPPRIMÉE étant ignorées (même filtre
     * « boutiques vivantes » que la sélection : un fantôme ne bloque pas).
     *
     * Principe : jamais archiver/supprimer un produit Shopify porté aussi par une ligne dont le produit Dolibarr est EN VENTE, sauf déclinaison LIÉE
     * réelle du candidat. Exceptions (lignes qui partagent LÉGITIMEMENT le produit Shopify d'un candidat PARENT) : (b) tout produit encore lié au candidat
     * par une combinaison (ligne héritée ou saine), omise table absente ; (a) ligne enfant saine (`fk_product_parent` = le candidat) SAUF si son produit
     * n'a plus de combinaison avec le candidat ET est en vente (`tosell = 1`) : un ex-enfant délié redevenu produit simple en vente partage ce produit Shopify
     * et le bloque. Un ex-enfant délié HORS vente reste exempté (rien de vendable ne disparaît).
     *
     * @param string $fkProductSql       Expression SQL du produit candidat (`dp.fk_product` ou un entier)
     * @param string $normalizedShopifyIdSql Expression SQL de l'identifiant Shopify NORMALISÉ (sans préfixe `gid://`), numérique en forme chaîne
     * @param string $fkStoreSql         Expression SQL de la boutique du candidat
     * @param bool   $withCombinationException true si la table des combinaisons est présente (exception (b))
     * @return string SELECT 1 ... sans parenthèses (à placer dans EXISTS / NOT EXISTS)
     */
    private function buildSharedShopifyProductSql($fkProductSql, $normalizedShopifyIdSql, $fkStoreSql, $withCombinationException)
    {
        $sql = "SELECT 1 FROM " . MAIN_DB_PREFIX . "doli2shop_products dpshared";
        $sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "product pshared ON pshared.rowid = dpshared.fk_product";
        $sql .= " WHERE dpshared.entity = " . (int) $this->entity;
        $sql .= " AND dpshared.fk_product <> " . $fkProductSql;
        // Jamais une ligne provisoire de refus de rattachement (TEMP_LOCK_*) : elle ne porte pas un identifiant Shopify réel. Défense en profondeur : une ligne
        // TEMP_LOCK_* ne peut déjà pas valoir l'identifiant du candidat (ni numérique ni `gid://`), la clause est donc un mutant ÉQUIVALENT (aucun test ne peut
        // la faire mordre) ; conservée car `AttachRefusalPlaceholderReadersGuardTest` exige que tout lecteur de `shopifyProductId` écarte explicitement ces lignes.
        $sql .= " AND dpshared.shopifyProductId NOT LIKE 'TEMP\\_LOCK\\_%'";
        $sql .= " AND dpshared.shopifyProductId IN (" . $normalizedShopifyIdSql . ", CONCAT('" . self::SHOPIFY_PRODUCT_GID_PREFIX . "', " . $normalizedShopifyIdSql . "))";
        $sql .= " AND (dpshared.fk_store = " . $fkStoreSql . " OR dpshared.fk_store = 0 OR " . $fkStoreSql . " = 0)";
        $sql .= doli2shopBuildLiveStoreSqlFilter(MAIN_DB_PREFIX, (int) $this->entity, 'dpshared.fk_store');
        // Une ligne héritée (`fk_product_parent` NULL) ne compte que si son produit Dolibarr EXISTE et est EN VENTE (`tosell = 1`) : un ex-enfant hors vente
        // ou un produit disparu (LEFT JOIN sans correspondance : `pshared.tosell` NULL) ne bloque pas à vie un parent légitime. Une ligne enfant d'un AUTRE
        // parent (`fk_product_parent` non NULL et différent du candidat) bloque toujours ; une ligne enfant du candidat ne bloque que si son produit est en vente.
        $sql .= " AND ((dpshared.fk_product_parent IS NULL AND pshared.tosell = 1)";
        $sql .= " OR (dpshared.fk_product_parent IS NOT NULL AND (dpshared.fk_product_parent <> " . $fkProductSql . " OR pshared.tosell = 1)))";
        if ($withCombinationException) {
            $sql .= " AND NOT EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "product_attribute_combination pacshared";
            $sql .= " WHERE pacshared.fk_product_parent = " . $fkProductSql . " AND pacshared.fk_product_child = dpshared.fk_product)";
        }
        return $sql;
    }

    /**
     * Garde G-A (2.7.0) : le produit du candidat est-il une DÉCLINAISON (enfant d'une combinaison) ? Source de vérité : la combinaison, même helper que
     * la garde G0 d'ImportProducts. Table absente : false.
     *
     * @param int $dolibarrProductId Produit Dolibarr du candidat
     * @return bool|null true = déclinaison ; false = non ; null = lecture impossible (traité comme `true` : fail-closed)
     */
    private function isLinkedChildProduct($dolibarrProductId)
    {
        return CombinationTablePresence::isLinkedChild($this->db, $dolibarrProductId, 'OffSaleProductsService::isLinkedChildProduct', LOG_WARNING);
    }

    /**
     * Normalise un identifiant de produit Shopify comme la SQL de sélection (`TRIM(LEADING 'gid://shopify/Product/' FROM ...)`) : le préfixe n'est retiré
     * qu'EN TÊTE (jamais au milieu d'une chaîne), autant de fois qu'il se répète ; la sélection et l'action ne peuvent plus diverger.
     *
     * @param string $shopifyProductId Identifiant brut du mapping (numérique ou GID)
     * @return string Identifiant sans préfixe `gid://shopify/Product/`
     */
    private function normalizeShopifyProductId($shopifyProductId)
    {
        $shopifyProductId = (string) $shopifyProductId;
        $prefix = self::SHOPIFY_PRODUCT_GID_PREFIX;
        while ($prefix !== '' && strpos($shopifyProductId, $prefix) === 0) {
            $shopifyProductId = (string) substr($shopifyProductId, strlen($prefix));
        }
        return $shopifyProductId;
    }

    /**
     * Garde G-P à l'action (2.7.0) : le produit Shopify de la ligne est-il porté par un AUTRE produit Dolibarr ? Une lecture bornée (`LIMIT 1`).
     *
     * @param object $candidate Ligne candidate {fk_product, shopifyProductId, fk_store}
     * @return bool|null true = partagé ; false = non ; null = lecture impossible (traité comme `true` : fail-closed)
     */
    private function isShopifyProductShared($candidate)
    {
        $normalizedShopifyId = $this->normalizeShopifyProductId((string) $candidate->shopifyProductId);
        $sql = $this->buildSharedShopifyProductSql(
            (string) (int) $candidate->fk_product,
            "'" . $this->db->escape($normalizedShopifyId) . "'",
            (string) (int) ($candidate->fk_store ?? 0),
            !CombinationTablePresence::isAbsent($this->db)
        ) . " LIMIT 1";
        try {
            $resql = $this->db->query($sql);
            if (!$resql) {
                $this->log('isShopifyProductShared() - lecture impossible pour le produit #' . (int) $candidate->fk_product . ' : ' . $this->db->lasterror(), LOG_WARNING);
                return null;
            }
            $row = $this->db->fetch_object($resql);
            $this->db->free($resql);
        } catch (\Throwable $e) {
            $this->log('isShopifyProductShared() - lecture en exception pour le produit #' . (int) $candidate->fk_product . ' : ' . $e->getMessage(), LOG_WARNING);
            return null;
        }
        return !empty($row);
    }

    /**
     * Écarte un candidat (gardes G-A / G-P) : compté traité ET en erreur, détail nominatif, AUCUN appel Shopify, aucun marquage, aucune écriture locale.
     * Même canal que `skipGroupDueToLicense()` : aucun champ de rapport nouveau, aucun libellé d'écran nouveau (l'AJAX affiche `errorDetails` tel quel).
     * Journal dédié du module : une ligne `LOG_INFO` PAR candidat écarté (garde, ligne de mapping, boutique, raison) ; `LOG_WARNING` quand la lecture de la
     * garde a échoué (écart par prudence).
     *
     * @param object $candidate  Ligne candidate
     * @param array  $result     Rapport cumulé (par référence)
     * @param string $message    Détail nominatif (français en dur, comme les messages voisins du service)
     * @param string $guard      Garde à l'origine de l'écart (`G-A` ou `G-P`)
     * @param bool   $unreadable true si l'écart vient d'une lecture impossible (fail-closed)
     * @return void
     */
    private function skipGuardedCandidate($candidate, array &$result, $message, $guard = '', $unreadable = false)
    {
        $fkProduct = (int) $candidate->fk_product;
        $result['processed']++;
        $result['errors']++;
        $result['errorDetails'][] = $message;
        $this->logAction(ActionLogger::RESULT_SKIPPED, $fkProduct, $message, $candidate->fk_store ?? 0);
        $this->log('processOneCandidate() - candidat écarté par la garde ' . ($guard !== '' ? $guard : '?') . ' (mapping id=#' . (int) ($candidate->id ?? 0)
            . ', boutique #' . (int) ($candidate->fk_store ?? 0) . ') : ' . $message, $unreadable ? LOG_WARNING : LOG_INFO);
    }

    /**
     * Journalise le résultat d'un produit (ActionLogger — non-bloquant par construction).
     *
     * @param string $result
     * @param int    $fkProduct
     * @param string $message
     * @param mixed  $fkStore  Boutique réellement traitée (candidat/groupe/lot ciblé) ; null ou 0
     *                         = inconnue (paramètre OBLIGATOIRE, sans défaut) : NULL écrit (jamais 0) — journal-boutique-6b
     * @return void
     */
    private function logAction($result, $fkProduct, $message, $fkStore)
    {
        $fkStore = (int) $fkStore;
        ActionLogger::log($this->db, $this->entity, ActionLogger::TYPE_OFFSALE_PRODUCTS, 'product', $fkProduct, $result, $message, $fkStore > 0 ? $fkStore : null);
    }
}
