<?php
/**
 * @file        webhooks/handlers/InventoryWebhookHandler.php
 * @brief       Handler for Shopify inventory webhooks (inventory_levels/update)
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

// Include compatibility functions for older Dolibarr versions
require_once dirname(__FILE__) . '/../../lib/compatibility.lib.php';
require_once dirname(__FILE__) . '/../../lib/doli2shop.lib.php';

/**
 * Class InventoryWebhookHandler
 * Gère les webhooks Shopify liés à l'inventaire (inventory_levels/update)
 */
class InventoryWebhookHandler
{
    use LoggerTrait;

    /** Attente maximale (secondes) du verrou de stock par (produit, entrepôt) : un traitement dure quelques ms, ce n'est qu'un filet. @since 2.6.4 */
    const STOCK_LOCK_WAIT_SECONDS = 5;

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

    /** @var object|null Boutique courante résolue par processEvent (Epic 47-4) */
    private $currentStore = null;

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
        $this->errors = array();
        $this->currentStore = null;
    }

    /**
     * Factory protégée SyncFlowPolicy (mockable en test unitaire — Story 53-3, site 2, pattern
     * createSyncUtils() de api_doli2shop.class.php:335).
     *
     * @return SyncFlowPolicy
     */
    protected function createSyncFlowPolicy()
    {
        return new SyncFlowPolicy($this->db);
    }

    /**
     * Factory protégée du résolveur de stock des kits (mockable en test unitaire).
     *
     * @return KitStockResolver
     * @since 2.6.3
     */
    protected function createKitStockResolver()
    {
        global $conf;
        require_once dirname(__FILE__) . '/../../class/kitstockresolver.class.php';
        return new KitStockResolver($this->db, (int) $conf->entity);
    }

    /**
     * Factory protégée StoreSettings (mockable en test unitaire — patron
     * ShopifyProductImporter::createStoreSettings()). Entité = celle de la requête de mapping.
     *
     * @return StoreSettings
     */
    protected function createStoreSettings()
    {
        global $conf;
        require_once dirname(__FILE__) . '/../../class/storesettings.class.php';
        return new StoreSettings($this->db, (int) $conf->entity);
    }

    /**
     * Handle an inventory webhook event
     *
     * @param string      $topic Webhook topic (inventory_levels/update)
     * @param array       $data  Decoded JSON payload
     * @param object|null $store Boutique résolue par StoreService::resolveStoreForWebhook() (null = chemin historique entité/constantes)
     * @return int >0 if OK, <0 if KO
     */
    public function handleWebhook($topic, $data, $store = null)
    {
        global $conf;

        $this->resetContext();
        // Epic 47-4 : stocker la boutique résolue ; 2.6.3 : elle détermine l'entrepôt de comparaison et de
        // mouvement (doli2shopResolveStockWarehouse), null = chemin historique (constante globale seule)
        $this->currentStore = $store;

        $this->log("handleWebhook - topic=" . doli2shopNeutralizeForLog($topic), LOG_INFO);

        // Story 53-3 (site 2) : garde SyncFlowPolicy (flux stock, s2d, avec la boutique quand
        // elle est connue) au lieu de la garde globale SyncUtils.
        $storeIdForGate = (int) ($this->currentStore->rowid ?? 0);
        if (!$this->createSyncFlowPolicy()->isAllowed(SyncFlowPolicy::FLOW_STOCK, 'shopify_to_dolibarr', $storeIdForGate)) {
            $this->log("handleWebhook - Stock sync from Shopify is disabled, skipping", LOG_INFO);
            $this->lastActionResult = 'skipped';
            return 1;
        }

        // Anti-boucle : éviter de re-traiter un événement déclenché par Dolibarr
        // Flag PROCESSING_INVENTORY_WEBHOOK : posé par ce handler (protection inbound → trigger → outbound)
        // Flag SYNC_IN_PROGRESS : posé par outbound sync (protection outbound → webhook echo)
        if (!empty($conf->global->SHOPIFY_INTEGRATION_PROCESSING_INVENTORY_WEBHOOK)
            || !empty($conf->global->SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS)) {
            $this->log("handleWebhook - Already processing or sync in progress, skipping to prevent loop", LOG_DEBUG);
            $this->lastActionResult = 'skipped';
            return 1;
        }

        // Poser le flag anti-boucle
        $conf->global->SHOPIFY_INTEGRATION_PROCESSING_INVENTORY_WEBHOOK = 1;

        try {
            $result = $this->handleInventoryUpdate($data);
        } catch (\Throwable $e) {
            $this->errors[] = $e->getMessage();
            $this->log("handleWebhook - " . get_class($e) . ": " . $e->getMessage(), LOG_ERR);
            $result = -1;
        } finally {
            // Toujours retirer le flag anti-boucle (jamais orphelin)
            unset($conf->global->SHOPIFY_INTEGRATION_PROCESSING_INVENTORY_WEBHOOK);
        }

        return $result;
    }

    /**
     * Handle inventory_levels/update event
     *
     * @param array $data Webhook payload data
     * @return int >0 if OK, <0 if KO
     */
    private function handleInventoryUpdate($data)
    {
        global $conf, $user;

        $shopifyInventoryItemId = isset($data['inventory_item_id']) ? $data['inventory_item_id'] : '';
        $shopifyLocationId = isset($data['location_id']) ? $data['location_id'] : '';
        $available = isset($data['available']) ? (int) $data['available'] : null;

        $this->log("handleInventoryUpdate - inventory_item_id=" . $shopifyInventoryItemId
            . " location_id=" . $shopifyLocationId
            . " available=" . ($available !== null ? $available : 'null'), LOG_INFO);

        if (empty($shopifyInventoryItemId)) {
            $this->errors[] = "Missing inventory_item_id in webhook data";
            $this->log("handleInventoryUpdate - Missing inventory_item_id", LOG_ERR);
            return -1;
        }

        if ($available === null) {
            $this->errors[] = "Missing available quantity in webhook data";
            $this->log("handleInventoryUpdate - Missing available quantity", LOG_ERR);
            return -1;
        }

        // Chercher le produit Dolibarr via la table de mapping inventaire
        $sql = "SELECT i.fk_product, i.shopify_inventory_item_id,";
        $sql .= " p.label as product_label, p.ref as product_ref";
        $sql .= " FROM " . MAIN_DB_PREFIX . "doli2shop_inventory as i";
        $sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "product as p ON p.rowid = i.fk_product";
        $sql .= " WHERE i.shopify_inventory_item_id = '" . $this->db->escape($shopifyInventoryItemId) . "'";
        $sql .= " AND i.entity = " . ((int) $conf->entity);

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->errors[] = "SQL error: " . $this->db->lasterror();
            $this->log("handleInventoryUpdate - SQL error: " . $this->db->lasterror(), LOG_ERR);
            return -1;
        }

        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);

        if (!$obj) {
            $this->log("handleInventoryUpdate - No Dolibarr product found for inventory_item_id=" . $shopifyInventoryItemId . ", skipping", LOG_WARNING);
            $this->lastActionResult = 'skipped';
            return 1; // Pas une erreur, juste pas de mapping
        }

        $dolibarrProductId = (int) $obj->fk_product;
        $this->lastObjectType = 'product';
        $this->lastObjectId = $dolibarrProductId;

        // 2.6.3 (story 67-11) : Dolibarr est la SEULE source du stock d'un kit CALCULÉ. Toute mise à jour de stock reçue de
        // Shopify pour un noyau de kit (écho de notre propre envoi, ou correction manuelle chez Shopify) est ignorée AVANT la
        // résolution d'entrepôt : sans cette garde, l'écho `available = 6` d'un kit à stock propre 0 donnerait diff = +6, et le
        // cœur 23/24 ferait monter les COMPOSANTS (`_createSubProduct()` s'exécute hors du bloc `$movestock`) : boucle de
        // création de stock. Définition peu coûteuse (prérequis + `hasFatherOrChild(1)`, aucune descente) : kit calculé,
        // sans composant limitant et composition invalide sont ignorés aussi. Un produit ordinaire, un composant ou un kit en
        // repli « legacy » (prérequis manquants) garde son comportement actuel.
        $kitResolver = $this->createKitStockResolver(); // charge aussi la classe Product
        $kitProduct = new Product($this->db);
        $kitProduct->id = $dolibarrProductId;
        $compositeKit = $kitResolver->isCompositeKit($kitProduct);
        if ($compositeKit < 0) {
            $this->errors[] = "SQL error: " . $this->db->lasterror();
            $this->log("handleInventoryUpdate - SQL error while counting the components of product ID=" . $dolibarrProductId, LOG_ERR);
            return -1; // jamais « produit ordinaire » par défaut : cela créerait du stock dans les composants
        }
        if ($compositeKit === 1) {
            $this->log("handleInventoryUpdate - Product ID=" . $dolibarrProductId . " is a kit whose stock is computed from its components by Dolibarr, Shopify update ignored (available=" . $available . ")", LOG_INFO);
            $this->lastActionResult = 'skipped';
            return 1;
        }

        // 2.6.3 : entrepôt de la BOUTIQUE (repli global) par la résolution partagée, calculé UNE fois par
        // événement (jamais mis en cache), APRÈS la recherche du mapping (item non mappé = aucune requête
        // d'entrepôt). Le stock courant ET le mouvement utilisent cette même valeur.
        $storeIdForWarehouse = (int) ($this->currentStore->rowid ?? 0);
        $storeSettingsForWarehouse = ($storeIdForWarehouse > 0) ? $this->createStoreSettings() : null;
        $resolved = doli2shopResolveStockWarehouse($this->db, $storeSettingsForWarehouse, $storeIdForWarehouse, (int) $conf->entity);
        if ($resolved['status'] === 'sql_error') {
            $this->errors[] = "SQL error: " . $this->db->lasterror();
            $this->log("handleInventoryUpdate - SQL error while checking warehouse: " . $this->db->lasterror(), LOG_ERR);
            return -1;
        }
        if ($resolved['status'] !== 'ok') {
            $this->log("handleInventoryUpdate - No usable warehouse (status=" . $resolved['status']
                . " store=" . $storeIdForWarehouse . ") for product ID=" . $dolibarrProductId . ", no stock movement",
                $resolved['status'] === 'stock_module_off' ? LOG_INFO : LOG_WARNING);
            $this->lastActionResult = 'skipped';
            return 1; // Pas une erreur : réglage manquant, rejeu inutile
        }
        $warehouseId = (int) $resolved['id'];

        $this->log("handleInventoryUpdate - Found Dolibarr product ID=" . $dolibarrProductId
            . " ref=" . $obj->product_ref
            . " label=" . $obj->product_label
            . " warehouse=" . $warehouseId, LOG_INFO);

        // 2.6.4 : sérialisation par (base, entité, produit, entrepôt). La lecture de `reel`, le calcul du diff, `_create()` et le commit
        // sont sous UN verrou nommé : deux événements concurrents du même article lisaient le même `reel` et appliquaient chacun leur
        // écart (10 en stock, available 6 puis 4 : 0 au lieu de 4 ; les cœurs 23/24 relisent `reel` sans verrou et écrivent un
        // absolu). Verrou acquis AVANT la lecture, libéré par le `finally` quelle que soit la sortie (return, exception).
        $stockLockName = $this->buildStockLockName($dolibarrProductId, $warehouseId);
        if (!$this->acquireStockLock($stockLockName)) {
            $this->errors[] = "Could not acquire the stock lock for product ID=" . $dolibarrProductId . " warehouse=" . $warehouseId
                . " within " . $this->getStockLockWaitSeconds() . "s: no stock movement, replay not advised (the next inventory event corrects the stock)";
            $this->log("handleInventoryUpdate - Stock lock not acquired within " . $this->getStockLockWaitSeconds() . "s for product ID=" . $dolibarrProductId
                . " warehouse=" . $warehouseId . " inventory_item_id=" . doli2shopNeutralizeForLog($shopifyInventoryItemId) . ", no stock movement", LOG_WARNING);
            return -1;
        }
        try {
            return $this->applyStockLevelUnderLock($obj, $dolibarrProductId, $warehouseId, $available, $shopifyInventoryItemId);
        } finally {
            $this->releaseStockLock($stockLockName);
        }
    }

    /**
     * Nombre de secondes d'attente du verrou de stock (surchargeable en test).
     *
     * @return int
     * @since 2.6.4
     */
    protected function getStockLockWaitSeconds()
    {
        return static::STOCK_LOCK_WAIT_SECONDS;
    }

    /**
     * Nom du verrou `GET_LOCK` de stock : préfixé par la BASE (le verrou est global au SERVEUR : deux bases sur le même serveur
     * partageraient sinon les mêmes ids), puis entité, produit, entrepôt. Jamais `fk_store` : deux boutiques repliées sur le même
     * entrepôt global doivent se sérialiser. Au plus 14 + 10 + 3 + 3 ids int32 <= 57 caractères (< 64).
     *
     * @param int $dolibarrProductId Produit Dolibarr
     * @param int $warehouseId       Entrepôt résolu
     * @return string
     * @since 2.6.4
     */
    protected function buildStockLockName($dolibarrProductId, $warehouseId)
    {
        global $conf;
        $database = isset($this->db->database_name) ? (string) $this->db->database_name : '';
        return 'doli2shop_inv_' . substr(md5($database), 0, 10) . '_' . ((int) $conf->entity) . '_' . ((int) $dolibarrProductId) . '_' . ((int) $warehouseId);
    }

    /**
     * Prend le verrou de stock (attente bornée). Erreur SQL ou NULL = non obtenu.
     *
     * @param string $lockName Nom du verrou
     * @return bool
     * @since 2.6.4
     */
    protected function acquireStockLock($lockName)
    {
        // Contrat (review 2.6.4, Edge MEDIUM-2) : ce handler doit être appelé HORS transaction. Si l'appelant en a déjà ouvert
        // une, le commit() interne n'est qu'un décrément de niveau : le verrou serait relâché avant le vrai commit, et une
        // lecture REPEATABLE READ pourrait voir un instantané antérieur. Aucun appelant actuel ne le fait ; signalé s'il apparaît.
        if (!empty($this->db->transaction_opened)) {
            $this->log("acquireStockLock - Called inside an open transaction (level " . (int) $this->db->transaction_opened . "): serialisation not guaranteed", LOG_WARNING);
        }
        $waitSeconds = (int) $this->getStockLockWaitSeconds();
        $startedAt = microtime(true);
        $resql = $this->db->query("SELECT GET_LOCK('" . $this->db->escape($lockName) . "', " . $waitSeconds . ") AS acquired");
        if (!$resql) {
            $this->log("acquireStockLock - SQL error: " . $this->db->lasterror(), LOG_ERR);
            return false;
        }
        $row = $this->db->fetch_object($resql);
        $values = $row ? (array) $row : array();
        $lockResult = !empty($values) ? reset($values) : null;
        $acquired = ((string) $lockResult === '1');
        if ($lockResult === null) {
            // GET_LOCK rend NULL sur erreur interne du serveur (pas un délai dépassé) : le dire, l'attente n'a pas eu lieu.
            $this->log("acquireStockLock - GET_LOCK returned NULL (server-side error, no wait)", LOG_WARNING);
        }
        if (method_exists($this->db, 'free')) {
            $this->db->free($resql);
        }
        $waited = microtime(true) - $startedAt;
        if ($acquired && $waited > 1.0) {
            $this->log("acquireStockLock - Stock lock obtained after " . round($waited, 2) . "s", LOG_INFO);
        }
        return $acquired;
    }

    /**
     * Libère le verrou de stock. Ne lève JAMAIS (appelée dans un `finally` : lever masquerait l'exception d'origine).
     *
     * @param string $lockName Nom du verrou
     * @return void
     * @since 2.6.4
     */
    protected function releaseStockLock($lockName)
    {
        try {
            $resql = $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($lockName) . "') AS released");
            $released = false;
            if ($resql) {
                $row = $this->db->fetch_object($resql);
                $values = $row ? (array) $row : array();
                $released = (!empty($values) && (string) reset($values) === '1');
                if (method_exists($this->db, 'free')) {
                    $this->db->free($resql);
                }
            }
            if (!$released) {
                $this->log("releaseStockLock - RELEASE_LOCK did not return 1 (lock lost or not owned): " . $lockName, LOG_WARNING);
            }
        } catch (\Throwable $e) {
            $this->log("releaseStockLock - " . get_class($e) . " while releasing the stock lock", LOG_ERR);
        }
    }

    /**
     * Lecture du stock, calcul de l'écart et mouvement : TOUJOURS sous le verrou de stock (handleInventoryUpdate).
     *
     * @param object $obj                     Ligne de mapping (product_ref, product_label)
     * @param int    $dolibarrProductId       Produit Dolibarr
     * @param int    $warehouseId             Entrepôt résolu
     * @param int    $available               Quantité Shopify
     * @param string $shopifyInventoryItemId  Identifiant Shopify de l'item
     * @return int >0 if OK, <0 if KO
     * @since 2.6.4
     */
    private function applyStockLevelUnderLock($obj, $dolibarrProductId, $warehouseId, $available, $shopifyInventoryItemId)
    {
        global $user;

        // Stock actuel dans l'entrepôt résolu (le webhook Shopify envoie le stock par location : on le
        // compare à UN entrepôt Dolibarr, pas au stock global stock_reel)
        $currentStock = 0;
        $sqlStock = "SELECT reel FROM " . MAIN_DB_PREFIX . "product_stock";
        $sqlStock .= " WHERE fk_product = " . ((int) $dolibarrProductId);
        $sqlStock .= " AND fk_entrepot = " . ((int) $warehouseId);
        $resStock = $this->db->query($sqlStock);
        if ($resStock && $this->db->num_rows($resStock) > 0) {
            $stockObj = $this->db->fetch_object($resStock);
            $currentStock = (float) $stockObj->reel;
        }
        if ($resStock) {
            $this->db->free($resStock);
        }
        $this->log("handleInventoryUpdate - Using warehouse-specific stock for warehouse=" . $warehouseId . " stock=" . $currentStock, LOG_DEBUG);

        // Calculer la différence
        $diff = $available - $currentStock;

        if ($diff == 0) {
            $this->log("handleInventoryUpdate - Stock already matches (current=" . $currentStock . " shopify=" . $available . "), no movement needed", LOG_INFO);
            $this->lastActionResult = 'skipped';
            return 1;
        }

        $this->log("handleInventoryUpdate - Stock diff: current=" . $currentStock . " shopify=" . $available . " diff=" . $diff, LOG_INFO);

        // Créer un mouvement de stock
        dol_include_once('/product/stock/class/mouvementstock.class.php');
        $movement = new MouvementStock($this->db);

        // Convention de MouvementStock::_create() (cœurs 18/23/24) : le SIGNE de la quantité porte la direction
        // (reel = reel + qty) ; $type lui est cohérent (0 = entrée, qty > 0 ; 1 = sortie, qty < 0), jamais l'inverse
        // (même couple que Product::correct_stock()). Une quantité toujours positive AJOUTAIT une baisse (10 -> 16).
        $direction = ($diff > 0) ? 0 : 1;
        $qty = $diff;
        $label = 'Shopify webhook inventory_levels/update (item_id=' . $shopifyInventoryItemId . ')';

        // Profondeur AVANT begin() : _create() ouvre sa propre transaction imbriquée (18 :278, 23 :341, 24 :342) AVANT d'appeler
        // le trigger STOCK_MOVEMENT ; une exception du trigger laisse donc 2 niveaux, qu'un seul rollback() ne referme pas.
        $depthBeforeBegin = isset($this->db->transaction_opened) ? (int) $this->db->transaction_opened : 0;
        $this->db->begin();

        // 2.6.3 : une exception ou une \Error (hook, trigger STOCK_MOVEMENT du module ou d'un tiers) ne doit jamais
        // laisser la transaction ouverte (compteur imbriqué de DoliDB 18-24 : les écritures suivantes du processus
        // seraient perdues). L'exception est relancée : handleWebhook() la journalise et rend -1.
        try {
            $result = $movement->_create(
                $user,
                $dolibarrProductId,
                $warehouseId,
                $qty,
                $direction,
                0, // price
                $label
            );
        } catch (\Throwable $e) {
            // Refermer jusqu'à la profondeur d'avant begin() (le niveau de notre begin() est compté), jamais en dessous :
            // si _create() a lui-même ramené la profondeur, aucun rollback n'est émis (transaction de l'appelant intacte).
            // Connexion sans compteur (double de test) : un seul rollback, on ne peut pas mesurer.
            if (!isset($this->db->transaction_opened)) {
                $this->db->rollback();
            } else {
                $guard = 0;
                while ((int) $this->db->transaction_opened > $depthBeforeBegin && $guard < 20) {
                    $before = (int) $this->db->transaction_opened;
                    $this->db->rollback();
                    $guard++;
                    if ((int) $this->db->transaction_opened >= $before) {
                        break; // la connexion ne décrémente pas : ne pas boucler
                    }
                }
            }
            throw $e;
        }

        if ($result < 0) {
            $this->db->rollback();
            $this->errors[] = "Failed to create stock movement: " . $movement->error;
            $this->log("handleInventoryUpdate - Failed to create stock movement: " . $movement->error, LOG_ERR);
            return -1;
        }

        if ($result == 0) {
            // Le cœur n'a rien fait (produit hors stock, service, ...) : ni mouvement, ni « created »
            $this->db->commit();
            $this->log("handleInventoryUpdate - No movement created by core (product ID=" . $dolibarrProductId
                . " warehouse=" . $warehouseId . "), nothing done", LOG_WARNING);
            $this->lastActionResult = 'skipped';
            return 1;
        }

        $this->db->commit();

        $this->log("handleInventoryUpdate - Stock movement created: product=" . $obj->product_ref
            . " direction=" . ($direction == 0 ? 'IN' : 'OUT')
            . " qty=" . abs($qty)
            . " warehouse=" . $warehouseId, LOG_INFO);

        return 1;
    }
}
