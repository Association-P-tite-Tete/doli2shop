<?php
/**
 * @file        webhooks/handlers/ProductWebhookHandler.php
 * @brief       Handler for Shopify product webhooks (products/create, update, delete)
 *
 * @package     ShopifyIntegration
 * @subpackage  Webhooks
 * @category    webhooks
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.15
 * @since       2.1.8
 * @link        https://doli2shop.ptitetete.org
 */

// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}

require_once dirname(__FILE__) . '/../../class/LoggerTrait.php';
require_once dirname(__FILE__) . '/../../class/sqlutils.class.php';
require_once dirname(__FILE__) . '/../../class/syncflowpolicy.class.php';
require_once dirname(__FILE__) . '/../../class/shopifyproductimporter.class.php';
require_once dirname(__FILE__) . '/../../class/productcorewriter.class.php'; // 2.6.15 : Product::update() sans propagation aux déclinaisons
require_once dirname(__FILE__) . '/../../class/webhookstateverifier.class.php'; // 2.6.3 : relecture de l'état chez Shopify avant écriture

// Include compatibility functions for older Dolibarr versions
require_once dirname(__FILE__) . '/../../lib/compatibility.lib.php';
require_once dirname(__FILE__) . '/../../lib/doli2shop.lib.php';

/**
 * Class ProductWebhookHandler
 * Gère les webhooks Shopify liés aux produits (products/create, update, delete)
 */
class ProductWebhookHandler
{
    use LoggerTrait;

    /** @var DoliDb Database handler */
    public $db;

    /** @var array Errors */
    public $errors = array();

    /** @var string|null Dolibarr object type created/modified (Story 3.2) */
    public $lastObjectType = null;

    /** @var int|null Dolibarr object ID created/modified (Story 3.2) */
    public $lastObjectId = null;

    /** @var string|null Action result override: skipped, duplicate (Story 3.2) */
    public $lastActionResult = null;

    /**
     * 68-14a (2.6.3) : vrai si le dernier échec est DÉTERMINISTE (produit introuvable chez Shopify) : rejouer ne
     * changera rien, WebhookManager::processEvent() le met en dead-letter immédiatement. Remis à false par resetContext().
     *
     * @var bool
     */
    public $lastErrorDeterministic = false;

    /**
     * Review 18/10 (LOW) : un `products/delete` dont la relecture dit que le produit EXISTE encore (archivé ou supprimé
     * avec retard côté Shopify) rend -1 avec ce drapeau. WebhookManager::processEvent() le reprend UNE fois, dans la
     * fenêtre de grâce de 30 min ; passé ce délai (ou à la 2e tentative) l'événement devient `skipped`, rien d'écrit.
     * Remis à false par resetContext().
     *
     * @var bool
     */
    public $lastRetryOnceWithinGrace = false;

    /** @var object|null Boutique courante résolue par processEvent (Epic 47-4) */
    private $currentStore = null;

    /**
     * 2.6.3 : relecture FORCÉE. Drapeau EXPLICITE de l'appelant (jamais déduit du corps ni du topic, non signés) : le
     * corps est réduit à `{id}`, le sujet n'a aucune autorité, l'état écrit vient de la seule relecture.
     *
     * @var bool
     */
    private $forceReadback = false;

    /** @var WebhookStateVerifier|null Relecture de l'événement en cours */
    private $stateVerifier = null;

    /**
     * Constructor
     *
     * @param DoliDb $db Database handler
     */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Reset context properties before each webhook processing (Story 3.2)
     *
     * @return void
     */
    private function resetContext()
    {
        $this->lastObjectType = null;
        $this->lastObjectId = null;
        $this->lastActionResult = null;
        $this->lastErrorDeterministic = false;
        $this->lastRetryOnceWithinGrace = false;
        $this->errors = array();
        $this->currentStore = null;
        $this->forceReadback = false;
        $this->stateVerifier = null;
    }

    /**
     * Fabrique protégée de la relecture (seam de test). Reçoit la boutique ROUTÉE : la relecture se fait avec SON
     * jeton, jamais celui d'une autre boutique (`null` = chemin historique, constantes).
     *
     * @param  object|null $store Boutique routée
     * @return WebhookStateVerifier
     */
    protected function createStateVerifier($store)
    {
        return new WebhookStateVerifier($this->db, $store);
    }

    /**
     * Faut-il relire l'existence du produit chez Shopify avant de le désactiver ? (2.6.3, fonction PURE)
     * Oui pour un produit mappé (désactiver = écrire) ; non pour un produit non mappé (rien à écrire). Le corps du
     * webhook ne décide de rien : `$forceReadback` (relecture forcée) ne change pas la réponse, la relecture est déjà
     * systématique pour un produit mappé.
     *
     * @param  object|array|null $mappedProductRow Ligne de mapping `doli2shop_products` (null si non mappé)
     * @param  bool              $forceReadback    Relecture forcée
     * @return bool
     */
    public static function needsReadback($mappedProductRow, $forceReadback = false)
    {
        if (is_array($mappedProductRow)) {
            $mappedProductRow = (object) $mappedProductRow;
        }
        return is_object($mappedProductRow) && (int) ($mappedProductRow->fk_product ?? 0) > 0;
    }

    /**
     * Factory protégée SyncFlowPolicy (mockable en test unitaire — Story 53-5, pattern
     * OrderWebhookHandler::createSyncFlowPolicy() de la Story 53-3).
     *
     * @return SyncFlowPolicy
     */
    protected function createSyncFlowPolicy()
    {
        return new SyncFlowPolicy($this->db);
    }

    /**
     * Détermine si le gate d'entrée grossier (site 1) doit laisser passer ce topic webhook produit,
     * pour la boutique donnée.
     *
     * Correctif code review (MEDIUM-1) : products/create et products/update partagent désormais la
     * MÊME formule OU que les gates 2a (`ShopifyProductImporter::isImportEnabled()`) et 4a
     * (`ajax/sync_products_batch.php`) — autorisé dès que `product_create` OU `product_update` est
     * permis pour la boutique. Avant ce correctif, ce gate dérivait un flux UNIQUE depuis le seul
     * TOPIC (products/create -> product_create strict), alors que le gate fin (site 2b,
     * `ShopifyProductImporter::processProduct()`) classe create/update selon le MAPPING existant
     * (produit déjà mappé -> product_update, sinon product_create). Shopify livrant les webhooks
     * "at-least-once", une redélivrance de `products/create` pour un produit DÉJÀ mappé (créé lors
     * d'une première tentative, ou mappé via CRON entre-temps) était bloquée ICI si
     * `SYNC_FLOW_PRODUCT_CREATE=none` alors que le site 2b l'aurait autorisée en update — perte
     * silencieuse de sync avec un override différencié CREATE/UPDATE. La granularité fine reste
     * l'unique responsabilité du site 2b : ce gate ne coupe le lot QUE si NI l'une NI l'autre action
     * n'est permise.
     *
     * `products/delete` garde son propre gate dédié `product_delete` (aucun équivalent site 2b :
     * la suppression n'a pas de distinction création/mise à jour).
     *
     * @param  string        $topic   Topic webhook Shopify reçu
     * @param  SyncFlowPolicy $policy  Instance policy à consulter (factory createSyncFlowPolicy())
     * @param  int           $storeId Identifiant boutique (0 = portée globale)
     * @return bool
     */
    private function isProductWebhookEntryAllowed($topic, SyncFlowPolicy $policy, $storeId)
    {
        switch ($topic) {
            case 'products/create':
            case 'products/update':
                return $policy->isAllowed(SyncFlowPolicy::FLOW_PRODUCT_CREATE, 'shopify_to_dolibarr', $storeId)
                    || $policy->isAllowed(SyncFlowPolicy::FLOW_PRODUCT_UPDATE, 'shopify_to_dolibarr', $storeId);

            case 'products/delete':
                return $policy->isAllowed(SyncFlowPolicy::FLOW_PRODUCT_DELETE, 'shopify_to_dolibarr', $storeId);

            default:
                // Jamais atteint par le switch de handleWebhook() en pratique — le switch l.124-138
                // renverra ensuite son WARNING/-1 actuel pour ce topic inconnu. Repli sur
                // product_update seul, comportement identique à l'ancien resolveProductFlowForTopic().
                $this->log("isProductWebhookEntryAllowed - Topic produit non reconnu: " . doli2shopNeutralizeForLog($topic)
                    . ", repli sur le flux product_update", LOG_WARNING);
                return $policy->isAllowed(SyncFlowPolicy::FLOW_PRODUCT_UPDATE, 'shopify_to_dolibarr', $storeId);
        }
    }

    /**
     * Handle a product webhook event
     *
     * @param string      $topic Webhook topic (products/create, products/update, products/delete)
     * @param array       $data  Decoded JSON payload
     * @param object|null $store Boutique résolue par StoreService::resolveStoreForWebhook() (null = chemin historique entité/constantes)
     * @param bool        $forceReadback Relecture FORCÉE (2.6.3) : drapeau explicite de l'appelant, jamais déduit du corps
     * @return int >0 if OK, <0 if KO
     */
    public function handleWebhook($topic, $data, $store = null, $forceReadback = false)
    {
        global $conf;

        $this->resetContext();
        // Epic 47-4 : stocker la boutique résolue pour propagation aux sous-méthodes
        $this->currentStore = $store;
        $this->forceReadback = ($forceReadback === true);

        $shopifyProductId = isset($data['id']) ? $data['id'] : '';
        $title = isset($data['title']) ? $data['title'] : '';

        $this->log("handleWebhook - topic=" . doli2shopNeutralizeForLog($topic) . " shopifyProductId=" . $shopifyProductId . " title=" . $title, LOG_INFO);

        // Story 53-5 : la garde consulte désormais SyncFlowPolicy (avec la boutique quand elle est
        // connue) au lieu de l'ancienne garde globale unique. Sans override SYNC_FLOW_* ni
        // per-store, la dérivation legacy reproduit exactement l'ancien comportement.
        // Correctif MEDIUM-1 : create/update utilisent la formule OU (cf. isProductWebhookEntryAllowed()),
        // symétrique des gates 2a/4a — la granularité fine reste au site 2b (processProduct).
        $storeIdForGate = (int) ($this->currentStore->rowid ?? 0);
        if (!$this->isProductWebhookEntryAllowed($topic, $this->createSyncFlowPolicy(), $storeIdForGate)) {
            $this->log("handleWebhook - Product sync from Shopify is disabled for topic=" . doli2shopNeutralizeForLog($topic)
                . " (storeId=" . $storeIdForGate . "), skipping", LOG_INFO);
            $this->lastActionResult = 'skipped';
            return 1;
        }

        // Anti-boucle : éviter de re-traiter un événement déclenché par Dolibarr
        // Flag PROCESSING_PRODUCT_WEBHOOK : posé par ce handler (protection inbound → trigger → outbound)
        // Flag SYNC_IN_PROGRESS : posé par outbound sync (protection outbound → webhook echo)
        if (!empty($conf->global->SHOPIFY_INTEGRATION_PROCESSING_PRODUCT_WEBHOOK)
            || !empty($conf->global->SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS)) {
            $this->log("handleWebhook - Already processing or sync in progress, skipping to prevent loop", LOG_DEBUG);
            $this->lastActionResult = 'skipped';
            return 1;
        }

        // Poser le flag anti-boucle (vérifié par ShopifyTriggerManager::handleProductEvent ligne 174)
        $conf->global->SHOPIFY_INTEGRATION_PROCESSING_PRODUCT_WEBHOOK = 1;

        try {
            switch ($topic) {
                case 'products/create':
                case 'products/update':
                    $result = $this->handleProductCreateOrUpdate($data, $topic);
                    break;

                case 'products/delete':
                    $result = $this->handleProductDelete($data);
                    break;

                default:
                    $this->log("handleWebhook - Unknown product topic: " . doli2shopNeutralizeForLog($topic), LOG_WARNING);
                    $result = -1;
                    break;
            }
        } catch (\Throwable $e) {
            $this->errors[] = $e->getMessage();
            $this->log("handleWebhook - " . get_class($e) . ": " . $e->getMessage(), LOG_ERR);
            $result = -1;
        } finally {
            // Toujours retirer le flag anti-boucle (jamais orphelin)
            unset($conf->global->SHOPIFY_INTEGRATION_PROCESSING_PRODUCT_WEBHOOK);
        }

        return $result;
    }

    /**
     * Fabrique de l'importeur (seam de test, 68-14a : permet d'exécuter la chaîne handler réelle sans réseau).
     *
     * @param  object|null $user Utilisateur Dolibarr courant
     * @return ShopifyProductImporter
     */
    protected function createProductImporter($user)
    {
        // Epic 47-4 : instancier avec la boutique résolue ($this->currentStore = null en rétrocompat)
        return new ShopifyProductImporter($this->db, $user, null, $this->currentStore);
    }

    /**
     * Handle products/create and products/update events
     *
     * v2.2.2: Anti-loop — check doli2shop_products sync state before delegating
     * to ShopifyProductImporter. Prevents deadlocks and infinite loops when
     * Shopify echoes back a webhook triggered by our own CRON export.
     *
     * @param array  $data  Webhook payload data
     * @param string $topic Webhook topic for logging
     * @return int >0 if OK, <0 if KO
     */
    private function handleProductCreateOrUpdate($data, $topic)
    {
        global $conf, $user;

        $shopifyProductId = $data['id'];

        // Log détaillé du produit
        $this->log("handleProductCreateOrUpdate - Processing product:", LOG_INFO);
        $this->log("  ID: " . $shopifyProductId, LOG_INFO);
        $this->log("  Title: " . ($data['title'] ?? ''), LOG_INFO);
        $this->log("  Vendor: " . ($data['vendor'] ?? ''), LOG_INFO);
        $this->log("  Product Type: " . ($data['product_type'] ?? ''), LOG_INFO);
        $this->log("  Status: " . ($data['status'] ?? ''), LOG_INFO);
        $this->log("  Tags: " . ($data['tags'] ?? ''), LOG_INFO);
        $this->log("  Variants count: " . (isset($data['variants']) ? count($data['variants']) : 0), LOG_INFO);

        if (isset($data['variants']) && is_array($data['variants'])) {
            foreach ($data['variants'] as $variantIndex => $variant) {
                $this->log("  Variant #" . $variantIndex . ": SKU=" . ($variant['sku'] ?? '')
                    . " price=" . ($variant['price'] ?? '')
                    . " inventory_quantity=" . ($variant['inventory_quantity'] ?? ''), LOG_DEBUG);
            }
        }

        // v2.2.2: Anti-loop — cross-process temporal window check on doli2shop_products
        // Strip GID prefix if present (webhook payload sends numeric ID, but be safe)
        $numericShopifyId = preg_replace('/^gid:\/\/shopify\/Product\//', '', (string) $shopifyProductId);

        // Âges lus PAR LE MOTEUR SQL (horloge de la base, fuseau de session), jamais en PHP : sync_lock et tms
        // sont écrits par NOW() (fuseau de la session SQL), strtotime()/time() utiliseraient le fuseau PHP.
        $sqlCheck = "SELECT sync_lock, last_sync_status, tms";
        $sqlCheck .= ", (UNIX_TIMESTAMP() - UNIX_TIMESTAMP(sync_lock)) AS sync_lock_age_seconds";
        $sqlCheck .= ", (UNIX_TIMESTAMP() - UNIX_TIMESTAMP(tms)) AS tms_age_seconds";
        $sqlCheck .= " FROM " . MAIN_DB_PREFIX . "doli2shop_products";
        $sqlCheck .= " WHERE shopifyProductId = '" . $this->db->escape($numericShopifyId) . "'";
        $sqlCheck .= " AND entity = " . ((int) $conf->entity);
        // 2.6.3 (story doli2shop-products-lectures-sans-fk-store) : l'anti-boucle ne lit que les lignes de la boutique
        // ROUTÉE (même fragment que handleProductDelete()). Sans ce filtre, `LIMIT 1` sans tri pouvait choisir la ligne
        // d'une boutique supprimée (ancienne) à la place de la ligne vivante récente, et le saut anti-écho était perdu.
        // Défaut : `fk_store IN (0, X)` ; secondaire : `= X` ; aucune boutique résolue : chemin historique inchangé.
        $antiLoopRoutedStoreId = (int) ($this->currentStore->rowid ?? 0);
        if ($antiLoopRoutedStoreId > 0) {
            $sqlCheck .= doli2shopBuildStoreScopedSqlFilter($antiLoopRoutedStoreId, empty($this->currentStore->is_default), 'fk_store');
            $sqlCheck .= " ORDER BY fk_store DESC";
        }
        $sqlCheck .= " LIMIT 1";

        $resqlCheck = $this->db->query($sqlCheck);
        if ($resqlCheck) {
            $syncRow = $this->db->fetch_object($resqlCheck);
            $this->db->free($resqlCheck);

            if ($syncRow) {
                // Check 1: sync_lock active and less than 5 minutes old → export in progress, skip to avoid deadlock
                if (!empty($syncRow->sync_lock)) {
                    // Âge illisible (alias absent/NULL/non numérique) = pas de skip ; négatif = pas de skip.
                    $lockAgeRaw = isset($syncRow->sync_lock_age_seconds) ? $syncRow->sync_lock_age_seconds : null;
                    $lockAgeSeconds = is_numeric($lockAgeRaw) ? (int) $lockAgeRaw : null;
                    if ($lockAgeSeconds !== null && $lockAgeSeconds >= 0 && $lockAgeSeconds < 300) {
                        $this->log("handleProductCreateOrUpdate - SKIP: sync_lock active ("
                            . $lockAgeSeconds . "s ago) for shopifyProductId=" . $numericShopifyId
                            . " — export in progress, avoiding deadlock", LOG_INFO);
                        $this->lastActionResult = 'skipped';
                        return 1;
                    }
                }

                // Check 2: last_sync_status = 'success' and tms < 30 seconds → echo of our own export
                if ($syncRow->last_sync_status === 'success' && !empty($syncRow->tms)) {
                    $tmsAgeRaw = isset($syncRow->tms_age_seconds) ? $syncRow->tms_age_seconds : null;
                    $tmsAgeSeconds = is_numeric($tmsAgeRaw) ? (int) $tmsAgeRaw : null;
                    if ($tmsAgeSeconds !== null && $tmsAgeSeconds >= 0 && $tmsAgeSeconds < 30) {
                        $this->log("handleProductCreateOrUpdate - SKIP: recent successful sync ("
                            . $tmsAgeSeconds . "s ago) for shopifyProductId=" . $numericShopifyId
                            . " — webhook is echo of our own export", LOG_INFO);
                        $this->lastActionResult = 'skipped';
                        return 1;
                    }
                }
            }
        } else {
            // Non-blocking: SQL error on anti-loop check should not prevent processing
            $this->log("handleProductCreateOrUpdate - Warning: anti-loop SQL check failed: "
                . $this->db->lasterror() . " — proceeding with import", LOG_WARNING);
        }

        // Utiliser ShopifyProductImporter pour importer/mettre à jour le produit
        // importSingleProduct() re-fetch via GraphQL puis importe
        // Epic 47-4 : instancier avec la boutique résolue ($this->currentStore = null en rétrocompat)
        $importer = $this->createProductImporter($user);
        $importResult = $importer->importSingleProduct($shopifyProductId);

        if (!empty($importResult['success'])) {
            $this->lastObjectType = 'product';
            $this->lastObjectId = isset($importResult['dolibarrProductId'])
                ? (int) $importResult['dolibarrProductId'] : null;
            $this->log("handleProductCreateOrUpdate - " . doli2shopNeutralizeForLog($topic) . " processed successfully: "
                . ($importResult['action'] ?? 'unknown') . " - "
                . ($importResult['message'] ?? ''), LOG_INFO);
            return 1;
        } else {
            $this->lastObjectType = 'product';
            $errorMsg = isset($importResult['message']) ? $importResult['message'] : 'Unknown error';
            $this->errors[] = $errorMsg;
            // 68-14a : produit introuvable chez Shopify (réponse GraphQL valide, product = null) = déterministe.
            if (!empty($importResult['notFound'])) {
                $this->lastErrorDeterministic = true;
            }
            $this->log("handleProductCreateOrUpdate - Failed to process " . doli2shopNeutralizeForLog($topic) . ": " . $errorMsg, LOG_ERR);
            return -1;
        }
    }

    /**
     * Handle products/delete event
     * Désactive le produit dans Dolibarr (ne supprime pas)
     *
     * @param array $data Webhook payload data
     * @return int >0 if OK, <0 if KO
     */
    private function handleProductDelete($data)
    {
        global $conf, $user;

        $shopifyProductId = $data['id'];

        $this->log("handleProductDelete - Shopify product deleted: ID=" . $shopifyProductId, LOG_INFO);

        // Chercher le produit dans la table de mapping
        $sql = "SELECT p.fk_product, dp.label as product_label, dp.ref as product_ref";
        $sql .= " FROM " . MAIN_DB_PREFIX . "doli2shop_products as p";
        $sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "product as dp ON dp.rowid = p.fk_product";
        $sql .= " WHERE p.shopifyProductId = '" . $this->db->escape($shopifyProductId) . "'";
        $sql .= " AND p.entity = " . ((int) $conf->entity);
        // 2.6.3 (review 18/10, HIGH multi-boutiques) : le mapping doit appartenir à la boutique ROUTÉE. Sans ce filtre,
        // un corps forgé routé vers la boutique A avec l'id d'un produit de la boutique B trouvait la ligne de B ; la
        // relecture (faite auprès de A) y répondait « introuvable » = « suppression confirmée » et B était désactivé.
        // Boutique par défaut : `fk_store IN (0, X)` (lignes legacy, règle 66-21) ; secondaire : strict `= X` ;
        // pas de boutique résolue (chemin historique) : aucun filtre.
        $routedStoreId = (int) ($this->currentStore->rowid ?? 0);
        if ($routedStoreId > 0) {
            $sql .= doli2shopBuildStoreScopedSqlFilter($routedStoreId, empty($this->currentStore->is_default), 'p.fk_store');
            $sql .= " ORDER BY p.fk_store DESC LIMIT 1";
        }

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->errors[] = "SQL error: " . $this->db->lasterror();
            $this->log("handleProductDelete - SQL error: " . $this->db->lasterror(), LOG_ERR);
            return -1;
        }

        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);

        if (!$obj) {
            $this->log("handleProductDelete - No Dolibarr product found for shopify_product_id=" . $shopifyProductId
                . ($routedStoreId > 0 ? " in routed store " . $routedStoreId : "") . ", nothing to do", LOG_INFO);
            $this->lastActionResult = 'skipped';
            return 1;
        }

        $dolibarrProductId = (int) $obj->fk_product;
        $this->lastObjectType = 'product';
        $this->lastObjectId = $dolibarrProductId;

        // 2.6.3 (webhooks relus avant écriture) : le corps (et le topic, non signés) ne prouvent pas que le produit a
        // été supprimé. On ne désactive que si Shopify répond, SANS erreur, que `product(id)` est null.
        if (self::needsReadback($obj, $this->forceReadback)) {
            if ($this->stateVerifier === null) {
                $this->stateVerifier = $this->createStateVerifier($this->currentStore);
            }
            $read = $this->stateVerifier->fetchProductExists($shopifyProductId);

            if ($read['result'] === WebhookStateVerifier::RESULT_ERROR) {
                // Transitoire : jamais d'écriture sur une réponse incertaine (repris par la reprise bornée).
                $this->errors[] = "Shopify read-back failed for product " . doli2shopNeutralizeForLog($shopifyProductId, 30) . ": " . doli2shopNeutralizeForLog($read['message'], 200);
                $this->log("handleProductDelete - Read-back failed for Shopify product " . doli2shopNeutralizeForLog($shopifyProductId, 30)
                    . ": " . doli2shopNeutralizeForLog($read['message'], 200) . " — product left untouched, event will be retried", LOG_WARNING);
                return -1;
            }
            if ($read['result'] === WebhookStateVerifier::RESULT_OK) {
                // Le produit existe encore chez Shopify : suppression NON confirmée. Reprise unique dans la fenêtre de
                // grâce (le produit peut n'être archivé ou supprimé qu'avec retard), puis `skipped` (voir le drapeau).
                $this->lastRetryOnceWithinGrace = true;
                $this->errors[] = "Deletion of Shopify product " . doli2shopNeutralizeForLog($shopifyProductId, 30) . " not confirmed (it still exists at re-read)";
                $this->log("handleProductDelete - Deletion NOT confirmed by Shopify for product " . doli2shopNeutralizeForLog($shopifyProductId, 30)
                    . " (it still exists): Dolibarr product ID=" . $dolibarrProductId . " left untouched, retried once within the grace window", LOG_WARNING);
                return -1;
            }
            // RESULT_NOT_FOUND : réponse valide, sans erreur, product = null : suppression confirmée.
        }

        $this->log("handleProductDelete - Found Dolibarr product ID=" . $dolibarrProductId
            . " ref=" . $obj->product_ref . " label=" . $obj->product_label, LOG_INFO);

        // Désactiver le produit Dolibarr (status=0) plutôt que le supprimer
        dol_include_once('/product/class/product.class.php');
        $product = new Product($this->db);
        $fetchResult = $product->fetch($dolibarrProductId);

        if ($fetchResult <= 0) {
            $this->log("handleProductDelete - Could not fetch Dolibarr product ID=" . $dolibarrProductId, LOG_WARNING);
            return 1;
        }

        // Mettre le statut à 0 (inactif/brouillon)
        $product->status = 0;
        $product->status_buy = 0;
        // 2.6.15 : la désactivation du parent ne réécrit pas le prix de ses déclinaisons (voir ProductCoreWriter)
        $result = ProductCoreWriter::updateWithoutVariantPropagation($product, $dolibarrProductId, $user);

        if ($result < 0) {
            $this->errors[] = "Failed to deactivate product: " . $product->error;
            $this->log("handleProductDelete - Failed to deactivate product ID=" . $dolibarrProductId . ": " . $product->error, LOG_ERR);
            return -1;
        }

        $this->log("handleProductDelete - Product deactivated in Dolibarr: ID=" . $dolibarrProductId . " ref=" . $obj->product_ref, LOG_INFO);

        return 1;
    }
}
