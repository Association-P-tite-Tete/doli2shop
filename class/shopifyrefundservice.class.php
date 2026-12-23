<?php
/**
 * @file        class/shopifyrefundservice.class.php
 * @brief       Remboursements Shopify (total ou d'un article) : avoir lié à la facture d'origine, paiement négatif,
 *              registre `llx_doli2shop_refunds`
 *
 * Story remboursement-shopify-avoir-et-retour-stock (2.6.3, lots L1 et L2). Toute donnée vient de la RELECTURE chez
 * Shopify (WebhookStateVerifier::fetchOrderRefunds()), jamais du corps d'un webhook. Pour chaque remboursement inconnu
 * de la table, sous verrou par commande et sous transaction explicite :
 *  - facture d'origine unique (`fk_statut` 1 ou 2) ; lignes Shopify rattachées aux lignes de FACTURE (mapping produit,
 *    repli SKU) ; référence RECALCULÉE depuis la relecture (formule selon `taxesIncluded`) ;
 *  - avoir `Facture::TYPE_CREDIT_NOTE` créé par `addline()` (jamais createFromCurrent), validé, comparé à la référence ;
 *  - paiement négatif seulement quand une transaction `refund` réussie couvre l'avoir ;
 *  - une ligne de table `avoir`, `paye` ou `manuel` (TERMINAL : jamais réessayé seul).
 * Aucun lien `commande -> facture` n'est créé, la facture d'origine, ses paiements et la commande ne sont jamais modifiés.
 * Retour en stock physique (story remboursement-shopify-retour-stock-physique, 2.6.3) : `validate()` reçoit TOUJOURS l'entrepôt 0
 * (aucun mouvement natif de l'avoir) ; le module est l'unique auteur d'UN mouvement ENTRANT par produit, dans la même
 * transaction que l'avoir et le registre, plafonné par le décrément NET MESURÉ dans `llx_stock_mouvement` (jamais déduit de la
 * configuration), dans l'entrepôt d'où le stock est sorti. Lot/série, kit, avoir brouillon sous `STOCK_CALCULATE_ON_BILL` :
 * aucun mouvement, `stock_status = manual` (état suivi dans le registre).
 *
 * Retour de reconcile() : array('result' => 1|-1, 'wrote' => bool, 'outcomes' => [refundId => code], 'message' => string).
 * `result` -1 = échec TRANSITOIRE (rollback complet, journal écrit après), l'appelant reprend ; tout le reste est un
 * traitement terminé (y compris `manuel`).
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.15
 * @since       2.6.3
 * @link        https://doli2shop.ptitetete.org
 */

// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}

require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/actionlogger.class.php';
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php'; // 2.6.3 : doli2shopUserCanValidateInvoices()
dol_include_once('/compta/facture/class/facture.class.php');
dol_include_once('/commande/class/commande.class.php');

class ShopifyRefundService
{
    use LoggerTrait;

    const STATUS_AVOIR = 'avoir';
    const STATUS_PAYE = 'paye';
    const STATUS_MANUEL = 'manuel';
    /** Avoir validé dont le paiement est IMPOSSIBLE par construction (ou expiré) : terminal, jamais relu (raison dans `manual_reason`). */
    const STATUS_AVOIR_SANS_PAIEMENT = 'avoir_sans_paiement';
    /** Un remboursement sans facture exploitable est repris pendant 7 jours après sa création chez Shopify, puis passe `manuel`. */
    const DEFER_DAYS = 7;
    /** Un paiement PENDING est repris pendant 30 jours après la création du remboursement, puis l'avoir passe `avoir_sans_paiement`. */
    const PENDING_PAYMENT_DAYS = 30;

    /** Résultats par remboursement (`outcomes`). */
    const OUTCOME_AVOIR = 'avoir';
    const OUTCOME_PAYE = 'paye';
    const OUTCOME_MANUEL = 'manuel';
    const OUTCOME_SKIPPED = 'skipped';
    /** Aucune facture exploitable pour le moment : rien d'écrit, repris (borné à 7 jours). */
    const OUTCOME_DEFERRED = 'deferred';
    const OUTCOME_NO_PAYMENT = 'avoir_sans_paiement';

    /** Tolérance d'arrondi : 0,01 par ligne d'avoir. */
    const ROUNDING_TOLERANCE_PER_LINE = 0.01;

    /** Raison d'ajustement Shopify écartée de la référence (par suffixe : couvre aussi `PENDING_REFUND_DISCREPANCY`). */
    const ADJUSTMENT_REASON_DISCREPANCY = 'REFUND_DISCREPANCY';
    /** Motif `manual_reason` : l'argent remboursé (transactions `refund`) ne correspond pas aux lignes et au port. */
    const MANUAL_MONEY_MISMATCH = 'money_mismatch';

    /** Statuts financiers relus qui confirment un paiement de la commande (même ensemble que le paiement tardif). */
    const PAYMENT_CONFIRMING_STATUSES = array('PAID', 'PARTIALLY_REFUNDED', 'REFUNDED');

    /** `stock_status` du registre ('' = non évalué : ligne antérieure, jamais rattrapée). */
    const STOCK_NONE = 'none';
    const STOCK_RESTOCKED = 'restocked';
    const STOCK_MANUAL = 'manual';

    /** Origine des mouvements de stock du module (`llx_stock_mouvement.origintype`) : `fk_origin` = rowid du registre. */
    const STOCK_ORIGIN_TYPE = 'doli2shop_refund';
    /** Préfixe de `inventorycode` : suivi de l'identifiant numérique du remboursement. */
    const STOCK_INVENTORY_PREFIX = 'D2S-RF-';
    /** Libellé du mouvement : chaîne fixe, non traduite (aucune clé de langue), validée par le mainteneur (Q6). */
    const STOCK_MOVEMENT_LABEL = '[Doli2Shop] Restock for Shopify refund ';
    /** Tolérance sur les quantités (`llx_stock_mouvement.value` est un `real`). */
    const STOCK_QTY_EPSILON = 0.0000001;

    /** Note privée de l'avoir : chaîne fixe, non traduite (aucune clé de langue). */
    const CREDIT_NOTE_PRIVATE_NOTE = '[Doli2Shop] Auto-created credit note for Shopify refund ';

    /** @var object Database handler */
    private $db;

    /** @var int Entité courante */
    private $entity;

    /** @var int Boutique (0 = chemin historique) : `fk_store` n'est écrit que si > 0 */
    private $storeId;

    /** @var object|null Gestionnaire de commandes de la boutique (mapping produit, paiement d'origine, mode de paiement) */
    private $orderManager;

    /** @var array Réglages de la boutique : shipping_product_id, bank_account_id, auto_create_payment, auto_validate_invoice */
    private $settings;

    /** @var array<int,array{0:string,1:int}> Journal différé : écrit APRÈS le commit ou le rollback */
    private $deferredLogs = array();

    /** @var array<int,array> Entrées ActionLogger différées */
    private $deferredActions = array();

    /**
     * @param object      $db           Database handler
     * @param int         $entity       Entité
     * @param int         $storeId      Boutique (0 = chemin historique)
     * @param object|null $orderManager ShopifyOrderManager (mapping produit, paiement, mode de paiement)
     * @param array       $settings     shipping_product_id, bank_account_id, auto_create_payment (bool), auto_validate_invoice (bool)
     */
    public function __construct($db, $entity, $storeId, $orderManager = null, array $settings = array())
    {
        $this->db = $db;
        $this->entity = (int) $entity > 0 ? (int) $entity : 1;
        $this->storeId = max(0, (int) $storeId);
        $this->orderManager = $orderManager;
        $this->settings = array_merge(array(
            'shipping_product_id' => 0,
            'bank_account_id' => 0,
            'auto_create_payment' => true,
            'auto_validate_invoice' => true,
        ), $settings);
        // 2.6.3 : identifiants facultatifs NEUTRALISÉS à la lecture (<= 0 = aucun) quel que soit l'appelant
        $this->settings['shipping_product_id'] = doli2shopNormalizeOptionalId($this->settings['shipping_product_id']);
        $this->settings['bank_account_id'] = doli2shopNormalizeOptionalId($this->settings['bank_account_id']);
    }

    // =========================================================================
    // Fabriques et verrou (seams de test)
    // =========================================================================

    /** @return Facture */
    protected function createFacture()
    {
        return new Facture($this->db);
    }

    /** @return Paiement */
    protected function createPaiement()
    {
        require_once DOL_DOCUMENT_ROOT . '/compta/paiement/class/paiement.class.php';
        return new Paiement($this->db);
    }

    /** @return Commande */
    protected function createCommande()
    {
        return new Commande($this->db);
    }

    /**
     * Verrou applicatif par commande (SQL `GET_LOCK`, même patron que la création d'expédition).
     *
     * @param  string $lockName Nom du verrou
     * @return bool
     */
    protected function acquireLock($lockName)
    {
        $result = $this->db->query("SELECT GET_LOCK('" . $this->db->escape($lockName) . "', 5)");
        if ($result) {
            $row = $this->db->fetch_object($result);
            if (isset($row)) {
                $values = (array) $row;
                if (reset($values) == 1) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param  string $lockName Nom du verrou
     * @return void
     */
    protected function releaseLock($lockName)
    {
        $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($lockName) . "')");
    }

    /**
     * Nom du verrou : préfixé par la BASE (le verrou `GET_LOCK` est global au serveur : deux bases sur le même serveur
     * partageraient sinon les mêmes numéros de commande).
     *
     * @param  int $orderId Commande
     * @return string
     */
    protected function buildLockName($orderId)
    {
        $database = isset($this->db->database_name) ? (string) $this->db->database_name : '';
        return 'doli2shop_refund_' . substr(md5($database), 0, 10) . '_order_' . (int) $orderId;
    }

    // =========================================================================
    // Point d'entrée
    // =========================================================================

    /**
     * Traite les remboursements relus d'une commande. Idempotent par identifiant de remboursement.
     *
     * @param  int   $dolibarrOrderId Commande Dolibarr liée
     * @param  array $read            `data` de WebhookStateVerifier::fetchOrderRefunds()
     * @param  User  $user            Utilisateur de traitement
     * @return array{result:int, wrote:bool, outcomes:array<string,string>, message:string}
     */
    public function reconcile($dolibarrOrderId, array $read, $user)
    {
        $summary = array('result' => 1, 'wrote' => false, 'outcomes' => array(), 'message' => '', 'kind' => '', 'deferred' => false, 'failed_ids' => array(), 'deferred_ids' => array());
        $dolibarrOrderId = (int) $dolibarrOrderId;
        $refunds = (isset($read['refunds']) && is_array($read['refunds'])) ? $read['refunds'] : array();
        if ($dolibarrOrderId <= 0 || empty($refunds)) {
            return $summary;
        }
        if (!is_object($user)) {
            // Aucun utilisateur de traitement (CLI sans utilisateur) : ce n'est pas le remboursement qui échoue
            $summary['result'] = -1;
            $summary['kind'] = 'infra';
            $summary['message'] = 'aucun utilisateur de traitement';
            $this->log("ShopifyRefundService::reconcile - no processing user (null) for order #" . $dolibarrOrderId . ": nothing written", LOG_WARNING);
            return $summary;
        }
        if (!isset($read['taxes_included']) || !is_bool($read['taxes_included'])) {
            $summary['result'] = -1;
            $summary['kind'] = 'order';
            $summary['message'] = 'taxesIncluded indéterminé';
            $this->log("ShopifyRefundService::reconcile - taxesIncluded unknown for order #" . $dolibarrOrderId . ": nothing written", LOG_WARNING);
            return $summary;
        }

        $lockName = $this->buildLockName($dolibarrOrderId);
        if (!$this->acquireLock($lockName)) {
            $summary['result'] = -1;
            $summary['kind'] = 'infra';
            $summary['message'] = 'verrou non obtenu';
            $this->log("ShopifyRefundService::reconcile - Could not acquire the lock for order #" . $dolibarrOrderId . " (concurrent processing), retry later", LOG_INFO);
            return $summary;
        }

        try {
            $known = $this->loadKnownRefunds($refunds);
            if ($known === null) {
                $summary['result'] = -1;
                $summary['kind'] = 'order';
                $summary['message'] = 'lecture du registre impossible';
                return $summary;
            }

            $order = $this->createCommande();
            if ($order->fetch($dolibarrOrderId) <= 0) {
                $summary['result'] = -1;
                $summary['kind'] = 'order';
                $summary['message'] = 'commande locale illisible';
                $this->log("ShopifyRefundService::reconcile - Order #" . $dolibarrOrderId . " not loadable", LOG_WARNING);
                return $summary;
            }

            foreach ($refunds as $refund) {
                $refundId = (string) $refund['id'];
                $this->deferredLogs = array();
                $this->deferredActions = array();

                if (isset($known[$refundId])) {
                    $row = $known[$refundId];
                    if ($row['status'] === self::STATUS_AVOIR && (int) $row['fk_paiement'] <= 0) {
                        $step = $this->resumePayment($order, $row, $refund, $read, $user);
                    } else {
                        $step = array('result' => 1, 'outcome' => self::OUTCOME_SKIPPED, 'wrote' => false);
                    }
                } else {
                    $step = $this->createCreditNote($order, $refund, $read, $user);
                }
                $this->flushDeferred($dolibarrOrderId);

                $summary['outcomes'][$refundId] = $step['outcome'];
                $summary['wrote'] = $summary['wrote'] || $step['wrote'];
                if ($step['outcome'] === self::OUTCOME_DEFERRED) {
                    $summary['deferred'] = true;
                    $summary['deferred_ids'][] = $refundId;
                }
                if ($step['result'] < 0) {
                    // Échec transitoire : les remboursements suivants attendent (ordre chronologique, reprise bornée).
                    // `kind` : `infra` (panne, verrou, droit, utilisateur : ne compte JAMAIS vers l'abandon) ou `content`.
                    $summary['result'] = -1;
                    $summary['failed_ids'][] = $refundId;
                    $summary['kind'] = isset($step['kind']) ? (string) $step['kind'] : 'content';
                    $summary['message'] = isset($step['message']) ? (string) $step['message'] : 'échec transitoire';
                    break;
                }
            }
        } catch (\Throwable $e) {
            $summary['result'] = -1;
            $summary['kind'] = 'order';
            $summary['message'] = get_class($e) . ': ' . doli2shopNeutralizeForLog($e->getMessage(), 200);
            $this->log("ShopifyRefundService::reconcile - " . get_class($e) . " for order #" . $dolibarrOrderId . ": " . doli2shopNeutralizeForLog($e->getMessage(), 200), LOG_ERR);
        } finally {
            $this->releaseLock($lockName);
        }

        return $summary;
    }

    /**
     * Identifiants de remboursement CONNUS du registre (entité donnée). Lecture seule, sans instancier le service.
     *
     * @param  object   $db       Database handler
     * @param  int      $entity   Entité
     * @param  string[] $refundIds Identifiants numériques
     * @return string[]|null Identifiants présents au registre ; null si la lecture échoue (l'appelant relit alors, dans le doute)
     */
    public static function lookupKnownRefundIds($db, $entity, array $refundIds)
    {
        $quoted = array();
        foreach ($refundIds as $refundId) {
            if (is_scalar($refundId) && preg_match('/^[1-9][0-9]*$/', (string) $refundId)) {
                $quoted[] = "'" . $db->escape((string) $refundId) . "'";
            }
        }
        if (empty($quoted)) {
            return array();
        }
        $sql = "SELECT shopify_refund_id FROM " . MAIN_DB_PREFIX . "doli2shop_refunds"
            . " WHERE entity = " . ((int) $entity > 0 ? (int) $entity : 1)
            . " AND shopify_refund_id IN (" . implode(',', $quoted) . ")";
        $resql = $db->query($sql);
        if (!$resql) {
            return null;
        }
        $known = array();
        $num = (int) $db->num_rows($resql);
        for ($i = 0; $i < $num; $i++) {
            $obj = $db->fetch_object($resql);
            if (!$obj) {
                break;
            }
            $known[] = (string) $obj->shopify_refund_id;
        }
        $db->free($resql);
        return $known;
    }

    /**
     * Identifiants déjà RÉGLÉS au registre (`paye`, `manuel`, `avoir_sans_paiement`) : inutile de les relire en détail chez Shopify.
     *
     * @param  object   $db        Database handler
     * @param  int      $entity    Entité
     * @param  string[] $refundIds Identifiants numériques
     * @return string[]
     */
    public static function lookupSettledRefundIds($db, $entity, array $refundIds)
    {
        $quoted = array();
        foreach ($refundIds as $refundId) {
            if (is_scalar($refundId) && preg_match('/^[1-9][0-9]*$/', (string) $refundId)) {
                $quoted[] = "'" . $db->escape((string) $refundId) . "'";
            }
        }
        if (empty($quoted)) {
            return array();
        }
        $sql = "SELECT shopify_refund_id FROM " . MAIN_DB_PREFIX . "doli2shop_refunds"
            . " WHERE entity = " . ((int) $entity > 0 ? (int) $entity : 1)
            . " AND shopify_refund_id IN (" . implode(',', $quoted) . ")"
            . " AND status IN ('" . self::STATUS_PAYE . "', '" . self::STATUS_MANUEL . "', '" . self::STATUS_AVOIR_SANS_PAIEMENT . "')";
        $resql = $db->query($sql);
        if (!$resql) {
            return array();
        }
        $settled = array();
        $num = (int) $db->num_rows($resql);
        for ($i = 0; $i < $num; $i++) {
            $obj = $db->fetch_object($resql);
            if (!$obj) {
                break;
            }
            $settled[] = (string) $obj->shopify_refund_id;
        }
        $db->free($resql);
        return $settled;
    }

    /**
     * Passe en `avoir_sans_paiement` / `pending_expired` les lignes `avoir` sans paiement dont le remboursement date de plus de
     * 30 jours (ou sans date) : le registre ne reste jamais à `avoir` sans fin. WARNING avec le nombre de lignes.
     *
     * @param  object $db          Database handler
     * @param  int    $entity      Entité
     * @param  string $storeFilter Filtre `fk_store` conditionnel (chaîne vide sans boutique)
     * @return int Nombre de lignes passées terminales
     */
    public static function expireStalePendingPayments($db, $entity, $storeFilter = '')
    {
        // Un avoir qui porte DÉJÀ un paiement (saisi hors module) n'est pas « expiré » : il passe `paye` (raison `paid_outside_module`)
        $paidSql = "UPDATE " . MAIN_DB_PREFIX . "doli2shop_refunds SET status = '" . self::STATUS_PAYE . "', manual_reason = 'paid_outside_module'"
            . " WHERE entity = " . ((int) $entity > 0 ? (int) $entity : 1)
            . " AND status = '" . self::STATUS_AVOIR . "'"
            . " AND fk_facture_avoir > 0 AND (fk_paiement IS NULL OR fk_paiement = 0)"
            . " AND (refund_date IS NULL OR refund_date <= DATE_SUB(NOW(), INTERVAL " . self::PENDING_PAYMENT_DAYS . " DAY))"
            . " AND EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "paiement_facture pf WHERE pf.fk_facture = fk_facture_avoir)"
            . $storeFilter;
        $db->query($paidSql);
        $sql = "UPDATE " . MAIN_DB_PREFIX . "doli2shop_refunds SET status = '" . self::STATUS_AVOIR_SANS_PAIEMENT . "', manual_reason = 'pending_expired'"
            . " WHERE entity = " . ((int) $entity > 0 ? (int) $entity : 1)
            . " AND status = '" . self::STATUS_AVOIR . "'"
            . " AND fk_facture_avoir > 0 AND (fk_paiement IS NULL OR fk_paiement = 0)"
            . " AND (refund_date IS NULL OR refund_date <= DATE_SUB(NOW(), INTERVAL " . self::PENDING_PAYMENT_DAYS . " DAY))"
            . $storeFilter;
        $result = $db->query($sql);
        if (!$result) {
            return 0;
        }
        return max(0, (int) $db->affected_rows($result));
    }

    /**
     * Une ligne `avoir` sans paiement existe-t-elle pour la commande (paiement différé à reprendre) ?
     *
     * @param  object $db              Database handler
     * @param  int    $entity          Entité
     * @param  int    $dolibarrOrderId Commande Dolibarr
     * @return bool
     */
    public static function hasPendingPayment($db, $entity, $dolibarrOrderId)
    {
        $sql = "SELECT COUNT(*) AS nb FROM " . MAIN_DB_PREFIX . "doli2shop_refunds"
            . " WHERE entity = " . ((int) $entity > 0 ? (int) $entity : 1)
            . " AND fk_commande = " . ((int) $dolibarrOrderId)
            . " AND status = '" . self::STATUS_AVOIR . "'"
            . " AND fk_facture_avoir > 0 AND (fk_paiement IS NULL OR fk_paiement = 0)"
            . " AND refund_date > DATE_SUB(NOW(), INTERVAL " . self::PENDING_PAYMENT_DAYS . " DAY)";
        $resql = $db->query($sql);
        if (!$resql) {
            return false;
        }
        $obj = $db->fetch_object($resql);
        $db->free($resql);
        return $obj && (int) $obj->nb > 0;
    }

    // =========================================================================
    // Registre
    // =========================================================================

    /**
     * @param  array $refunds Remboursements (clé `id`)
     * @return array<string,array>|null Lignes connues par identifiant ; null si la lecture échoue
     */
    private function loadKnownRefunds(array $refunds)
    {
        $ids = array();
        foreach ($refunds as $refund) {
            $ids[] = "'" . $this->db->escape((string) $refund['id']) . "'";
        }
        if (empty($ids)) {
            return array();
        }
        $sql = "SELECT rowid, shopify_refund_id, fk_commande, fk_facture_source, fk_facture_avoir, fk_paiement, total_ttc, status, stock_manuel"
            . " FROM " . MAIN_DB_PREFIX . "doli2shop_refunds"
            . " WHERE entity = " . $this->entity
            . " AND shopify_refund_id IN (" . implode(',', $ids) . ")";
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("ShopifyRefundService::loadKnownRefunds - SQL error: " . $this->db->lasterror(), LOG_ERR);
            return null;
        }
        $known = array();
        $num = (int) $this->db->num_rows($resql);
        for ($i = 0; $i < $num; $i++) {
            $obj = $this->db->fetch_object($resql);
            if (!$obj) {
                break;
            }
            $known[(string) $obj->shopify_refund_id] = array(
                'rowid' => (int) $obj->rowid,
                'fk_commande' => (int) $obj->fk_commande,
                'fk_facture_source' => (int) $obj->fk_facture_source,
                'fk_facture_avoir' => (int) $obj->fk_facture_avoir,
                'fk_paiement' => (int) $obj->fk_paiement,
                'total_ttc' => (float) $obj->total_ttc,
                'status' => (string) $obj->status,
                'stock_manuel' => (int) $obj->stock_manuel,
            );
        }
        $this->db->free($resql);
        return $known;
    }

    /**
     * Insère la ligne du registre (doublon sur la clé unique = pas d'erreur). `fk_store` n'est jamais écrasé par 0.
     *
     * @param  string   $refundId   Identifiant numérique du remboursement
     * @param  int      $orderId    Commande
     * @param  int      $sourceId   Facture d'origine (0 si inconnue)
     * @param  int      $avoirId    Avoir (0 si manuel)
     * @param  int      $paiementId Paiement négatif (0 si aucun)
     * @param  float    $totalTtc   Total TTC de l'avoir (négatif)
     * @param  string   $status     avoir, paye, manuel
     * @param  int      $stockManuel Drapeau stock à régulariser
     * @param  string   $reason      Raison structurée (`manual_reason`, 32 caractères)
     * @param  int      $refundTs    Date de création du remboursement chez Shopify (0 si inconnue)
     * @return bool     false si l'insertion échoue
     */
    private function insertRegistryRow($refundId, $orderId, $sourceId, $avoirId, $paiementId, $totalTtc, $status, $stockManuel, $reason = '', $refundTs = 0)
    {
        $withStock = $this->registryHasStockColumns();
        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "doli2shop_refunds"
            . " (entity, fk_store, shopify_refund_id, fk_commande, fk_facture_source, fk_facture_avoir, fk_paiement, total_ttc, status, stock_manuel, manual_reason, refund_date" . ($withStock ? ", stock_status, stock_reason" : "") . ")"
            . " VALUES ("
            . $this->entity . ", "
            . $this->storeId . ", "
            . "'" . $this->db->escape((string) $refundId) . "', "
            . ((int) $orderId > 0 ? (int) $orderId : "NULL") . ", "
            . ((int) $sourceId > 0 ? (int) $sourceId : "NULL") . ", "
            . ((int) $avoirId > 0 ? (int) $avoirId : "NULL") . ", "
            . ((int) $paiementId > 0 ? (int) $paiementId : "NULL") . ", "
            . price2num($totalTtc, 'MT') . ", "
            . "'" . $this->db->escape($status) . "', "
            . ((int) $stockManuel ? 1 : 0) . ", "
            . ($reason !== '' ? "'" . $this->db->escape(substr($reason, 0, 32)) . "'" : "NULL") . ", "
            . "'" . $this->db->idate((int) $refundTs > 0 ? (int) $refundTs : dol_now()) . "'"
            // Jamais `restocked` avant le mouvement : la ligne naît « non évaluée » ; createCreditNote() pose le statut par UPDATE
            . ($withStock ? ", '', NULL" : "")
            . ")"
            . " ON DUPLICATE KEY UPDATE fk_store = IF(VALUES(fk_store) > 0, VALUES(fk_store), fk_store)";
        return (bool) $this->db->query($sql);
    }

    /** @var bool|null Colonnes `stock_status` / `stock_reason` présentes (cache de l'instance) */
    private $registryStockColumns = null;

    /**
     * Les colonnes de suivi du stock existent-elles ? (information_schema, jamais supposé : une mise à jour du module sans réactivation
     * laisse la table de 2.6.3e, et un INSERT avec ces colonnes ferait échouer l'enregistrement ET l'abandon du cron.) En cas de doute
     * (lecture impossible), les colonnes sont supposées présentes.
     *
     * @return bool
     */
    protected function registryHasStockColumns()
    {
        if ($this->registryStockColumns !== null) {
            return $this->registryStockColumns;
        }
        $sql = "SELECT COUNT(*) AS nb FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
            . " AND TABLE_NAME = '" . $this->db->escape(MAIN_DB_PREFIX . 'doli2shop_refunds') . "' AND COLUMN_NAME IN ('stock_status', 'stock_reason')";
        $resql = $this->db->query($sql);
        if (!$resql) {
            return true;
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        $this->registryStockColumns = ($obj && (int) $obj->nb >= 2);
        if (!$this->registryStockColumns) {
            $this->log("ShopifyRefundService::registryHasStockColumns - llx_doli2shop_refunds has no stock_status/stock_reason column (migration 2.6.3e_2.6.3f not played: deactivate then reactivate the module): stock state not recorded", LOG_WARNING);
        }
        return $this->registryStockColumns;
    }

    /**
     * Le remboursement est-il enregistré avec CET avoir (et non par un traitement concurrent) ? Rend le rowid du registre
     * (origine du mouvement de stock), jamais celui d'un autre traitement.
     *
     * @param  string $refundId Identifiant du remboursement
     * @param  int    $avoirId  Avoir que nous venons d'écrire (0 pour une ligne manuelle)
     * @return int    rowid de la ligne si elle est à nous, 0 sinon (ou si la lecture échoue)
     */
    private function registryRowIdIfOurs($refundId, $avoirId)
    {
        $sql = "SELECT rowid, fk_facture_avoir FROM " . MAIN_DB_PREFIX . "doli2shop_refunds"
            . " WHERE entity = " . $this->entity . " AND shopify_refund_id = '" . $this->db->escape((string) $refundId) . "'";
        $resql = $this->db->query($sql);
        if (!$resql) {
            return 0;
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return ($obj && (int) $obj->fk_facture_avoir === (int) $avoirId) ? (int) $obj->rowid : 0;
    }

    /**
     * Pose l'état du retour en stock de la ligne du registre (APRÈS le retour de `reception()`, dans la transaction).
     * `stock_manuel` n'est posé QUE pour `manual`.
     *
     * @param  int    $registryRowId Ligne du registre
     * @param  string $stockStatus   none, restocked, manual
     * @param  string $stockReason   Raison (`manual` seulement)
     * @return bool
     */
    private function updateRegistryStock($registryRowId, $stockStatus, $stockReason)
    {
        // Colonnes de stock absentes (mise à jour sans réactivation du module : migration 2.6.3e_2.6.3f non jouée) : seul le drapeau
        // `stock_manuel` (2.6.3e) est écrit ; le mouvement, lui, a bien eu lieu
        $withStock = $this->registryHasStockColumns();
        $sql = "UPDATE " . MAIN_DB_PREFIX . "doli2shop_refunds SET"
            . ($withStock ? " stock_status = '" . $this->db->escape($stockStatus) . "',"
            . " stock_reason = " . ($stockReason !== '' ? "'" . $this->db->escape(substr($stockReason, 0, 32)) . "'" : "NULL") . "," : "")
            . " stock_manuel = " . ($stockStatus === self::STOCK_MANUAL ? 1 : 0)
            . " WHERE entity = " . $this->entity . " AND rowid = " . ((int) $registryRowId);
        return (bool) $this->db->query($sql);
    }

    // =========================================================================
    // Création de l'avoir
    // =========================================================================

    /**
     * @param  Commande $order  Commande locale
     * @param  array    $refund Remboursement relu
     * @param  array    $read   Relecture complète (order, taxes_included, refunds)
     * @param  User     $user   Utilisateur
     * @return array{result:int, outcome:string, wrote:bool, message?:string, kind?:string}
     */
    private function createCreditNote($order, array $refund, array $read, $user)
    {
        $refundId = (string) $refund['id'];
        $orderId = (int) $order->id;
        $taxesIncluded = $read['taxes_included'];

        $plan = $this->planCreditNote($orderId, $refund, $taxesIncluded, isset($read['order']) && is_array($read['order']) ? $read['order'] : array());
        if (isset($plan['transient'])) {
            $this->defer("ShopifyRefundService::createCreditNote - refund " . $refundId . " order #" . $orderId . ": " . $plan['transient'] . " (transient, retry later)", LOG_WARNING);
            return array('result' => -1, 'outcome' => self::OUTCOME_SKIPPED, 'wrote' => false, 'message' => $plan['transient'], 'kind' => 'order');
        }
        if (isset($plan['defer'])) {
            $this->defer("ShopifyRefundService::createCreditNote - refund " . $refundId . " order #" . $orderId . ": " . $plan['defer'] . " : nothing written, retried until " . self::DEFER_DAYS . " days after the refund, then recorded as manual", LOG_WARNING);
            return array('result' => 1, 'outcome' => self::OUTCOME_DEFERRED, 'wrote' => false);
        }
        if (isset($plan['manual'])) {
            return $this->recordManual($refundId, $orderId, isset($plan['source_id']) ? (int) $plan['source_id'] : 0, $plan['code'], $plan['manual'], $this->refundTimestamp($refund));
        }

        if (!$user->hasRight('facture', 'creer')) {
            $this->defer("ShopifyRefundService::createCreditNote - refund " . $refundId . ": the processing user has no facture->creer right, nothing written (retry later)", LOG_WARNING);
            return array('result' => -1, 'outcome' => self::OUTCOME_SKIPPED, 'wrote' => false, 'message' => 'droit facture->creer manquant', 'kind' => 'infra');
        }

        // Facture validée sans paiement alors que Shopify a encaissé : le paiement d'origine d'abord, puis l'avoir.
        if (!$plan['source_has_payment'] && $this->orderStateConfirmsPayment($read) && $this->orderManager !== null) {
            $paymentContext = array(
                'created_at' => isset($read['order']['created_at']) ? $read['order']['created_at'] : '',
                'name' => isset($read['order']['name']) ? $read['order']['name'] : '',
                'payment_gateway_names' => isset($read['order']['payment_gateway_names']) ? $read['order']['payment_gateway_names'] : array(),
            );
            $originalPayment = $this->orderManager->processPaymentForOrder($orderId, $paymentContext, $user);
            if ($originalPayment < 0) {
                $this->defer("ShopifyRefundService::createCreditNote - refund " . $refundId . ": the original payment of order #" . $orderId . " failed (code " . $originalPayment . "), no credit note written", LOG_WARNING);
                return array('result' => -1, 'outcome' => self::OUTCOME_SKIPPED, 'wrote' => false, 'message' => 'paiement d\'origine en échec',
                    'kind' => $originalPayment === ShopifyOrderManager::PAYMENT_ORDER_LOCKED ? 'infra' : 'content');
            }
        }

        // Date de l'avoir = création du remboursement chez Shopify (période de TVA) ; si le cœur la refuse (période close,
        // verrouillée, numérotation), un seul nouvel essai complet à la date du jour, avec un WARNING.
        $refundTs = $this->refundTimestamp($refund);
        $now = dol_now();
        // Plancher : jamais antérieure à la facture d'origine
        $invoiceDate = (isset($plan['source']->date) && is_numeric($plan['source']->date)) ? (int) $plan['source']->date : 0;
        $creditDate = ($refundTs > 0) ? max($refundTs, $invoiceDate) : 0;
        $dates = ($creditDate > 0 && abs($creditDate - $now) > 60) ? array($creditDate, $now) : array($now);
        $result = null;
        foreach ($dates as $index => $date) {
            $result = $this->writeCreditNote($order, $refund, $read, $user, $plan, $date);
            if (empty($result['date_failure']) || $index === count($dates) - 1 || !self::isDateRelatedError(isset($result['message']) ? $result['message'] : '')) {
                break;
            }
            $this->defer("ShopifyRefundService::createCreditNote - refund " . $refundId . " order #" . $orderId . ": the core refused the credit note dated at the Shopify refund date (" . $result['message'] . "): second and last attempt dated today", LOG_WARNING);
        }
        return $result;
    }

    /**
     * L'échec du cœur concerne-t-il la DATE (période close ou verrouillée, exercice, ordre de numérotation) ? Seul ce cas
     * justifie un second essai daté du jour ; tout autre échec est un échec transitoire normal.
     *
     * @param  string $message Message du cœur
     * @return bool
     */
    public static function isDateRelatedError($message)
    {
        $message = (string) $message;
        return preg_match('/\bdates?\b|period|périod|\bclos|\block|fiscal|accounting|exercice|numbering|numérotation|verrouill/i', $message) === 1
            || preg_match('/Date[A-Z_]/', $message) === 1; // clés d'erreur du cœur (ErrorDate…)
    }

    /**
     * Création complète de l'avoir pour une date donnée, sous UNE transaction externe.
     *
     * @param  Commande $order  Commande locale
     * @param  array    $refund Remboursement relu
     * @param  array    $read   Relecture
     * @param  User     $user   Utilisateur
     * @param  array    $plan   Plan (planCreditNote)
     * @param  int      $date   Date de l'avoir (timestamp)
     * @return array `date_failure` vrai quand create() ou validate() a échoué (le cœur peut refuser la date)
     */
    private function writeCreditNote($order, array $refund, array $read, $user, array $plan, $date)
    {
        $refundId = (string) $refund['id'];
        $orderId = (int) $order->id;
        $dateFailure = array('date_failure' => true, 'kind' => 'content');

        $this->db->begin();
        $avoir = null;
        try {
            $avoir = $this->createFacture();
            $avoir->socid = $plan['source']->socid;
            $avoir->type = Facture::TYPE_CREDIT_NOTE;
            $avoir->fk_facture_source = (int) $plan['source_id'];
            $avoir->date = $date;
            $avoir->entity = $this->entity;
            $avoir->cond_reglement_id = isset($plan['source']->cond_reglement_id) ? $plan['source']->cond_reglement_id : 0;
            $avoir->mode_reglement_id = isset($plan['source']->mode_reglement_id) ? $plan['source']->mode_reglement_id : 0;
            $avoir->fk_account = isset($plan['source']->fk_account) ? $plan['source']->fk_account : 0;
            if (!empty($plan['source']->multicurrency_code)) {
                $avoir->multicurrency_code = $plan['source']->multicurrency_code;
            }
            $avoir->note_private = self::CREDIT_NOTE_PRIVATE_NOTE . $refundId . ' (order ' . (isset($order->ref) ? $order->ref : $orderId) . ')';

            $avoirId = (int) $avoir->create($user);
            if ($avoirId <= 0) {
                return $this->failTransient("create() failed: " . doli2shopNeutralizeForLog($this->factureError($avoir), 200), $refundId, $orderId, $dateFailure);
            }

            foreach ($plan['lines'] as $line) {
                $added = $avoir->addline(
                    $line['desc'],                         // desc
                    $line['pu_ht'],                        // pu_ht (HT : prix unitaire négatif ; TTC : ignoré)
                    $line['qty'],                          // qty (positive)
                    $line['tva_tx'],                       // txtva
                    $line['localtax1_tx'],                 // localtax1
                    $line['localtax2_tx'],                 // localtax2
                    $line['fk_product'],                   // fk_product
                    0,                                     // remise_percent
                    '',                                    // date_start
                    '',                                    // date_end
                    $line['ventil'],                       // ventil (comptes copiés de la ligne d'origine)
                    $line['info_bits'],                    // info_bits
                    0,                                     // fk_remise_except
                    $line['price_base_type'],              // price_base_type
                    $line['pu_ttc'],                       // pu_ttc
                    $line['product_type'],                 // type
                    -1,                                    // rang
                    0,                                     // special_code
                    '',                                    // origin
                    0,                                     // origin_id
                    0,                                     // fk_parent_line
                    null,                                  // fk_fournprice
                    0,                                     // pa_ht
                    $line['label'],                        // label
                    array(),                               // array_options
                    100,                                   // situation_percent
                    0,                                     // fk_prev_id
                    $line['fk_unit']                       // fk_unit
                );
                if ($added <= 0) {
                    return $this->failTransient("addline() failed: " . $this->factureError($avoir), $refundId, $orderId);
                }
            }

            // Totaux relus de la base (jamais ceux d'un objet en mémoire)
            if ($avoir->fetch($avoirId) <= 0) {
                return $this->failTransient("fetch() of the new credit note failed", $refundId, $orderId);
            }
            if (isset($avoir->lines) && is_array($avoir->lines) && empty($avoir->lines) && method_exists($avoir, 'fetch_lines')) {
                $avoir->fetch_lines();
            }

            $mismatch = $this->compareWithReference($avoir, $plan);
            if ($mismatch !== null) {
                $this->db->rollback();
                $this->defer("ShopifyRefundService::createCreditNote - refund " . $refundId . " order #" . $orderId . ": " . $mismatch . ", nothing written, refund recorded as manual", LOG_WARNING);
                return $this->recordManual($refundId, $orderId, (int) $plan['source_id'], 'total_mismatch', $mismatch, $this->refundTimestamp($refund));
            }

            $validated = false;
            if ($this->settings['auto_validate_invoice']) {
                // 2.6.3 : exécuteur unique des appels au cœur soumis à un droit avancé ; l'avoir reçoit la pose en mémoire comme la facture
                // (utilisateur technique configuré explicitement, contexte technique), sinon le comportement livré (échec transitoire).
                $coreRun = doli2shopRunCoreOperation($user, 'invoice_validate', function () use ($avoir, $user) {
                    return $avoir->validate($user, '', 0);
                }, 'ShopifyRefundService::createCreditNote', array($this, 'logCoreOperation'));
                if (!$coreRun['performed']) {
                    $abstention = doli2shopCoreOperationAbstentionReport('invoice_validate', $coreRun['abstainReason']);
                    return $this->failTransient("the processing user is not allowed to validate invoices (" . $abstention['message'] . ")", $refundId, $orderId, array('kind' => 'infra'));
                }
                if ((int) $coreRun['result'] <= 0) {
                    return $this->failTransient("validate() failed: " . doli2shopNeutralizeForLog($this->factureError($avoir), 200), $refundId, $orderId, $dateFailure);
                }
                $validated = true;
            }
            $totalTtc = (float) $avoir->total_ttc;

            $paiementId = 0;
            $status = self::STATUS_AVOIR;
            $reasonCode = '';
            if (!$validated) {
                $status = self::STATUS_AVOIR_SANS_PAIEMENT; // brouillon : aucun paiement possible
                $reasonCode = 'draft_credit_note';
            } else {
                $paymentPlan = $this->planRefundPayment($refund, $totalTtc, count($plan['lines']));
                if ($paymentPlan['pay']) {
                    $paid = $this->createNegativePayment($avoir, $totalTtc, $paymentPlan, $order, $read, $user);
                    if ($paid['error'] !== null) {
                        return $this->failTransient($paid['error'], $refundId, $orderId);
                    }
                    $paiementId = $paid['paiement_id'];
                    $status = self::STATUS_PAYE;
                } else {
                    if ($paymentPlan['impossible'] !== '') {
                        $status = self::STATUS_AVOIR_SANS_PAIEMENT;
                        $reasonCode = $paymentPlan['impossible'];
                    }
                    if ($paymentPlan['reason'] !== '') {
                        $this->defer("ShopifyRefundService::createCreditNote - refund " . $refundId . ": no negative payment (" . $paymentPlan['reason'] . ")", LOG_INFO);
                    }
                }
            }

            // Retour en stock : le plan (lectures seules) est établi AVANT l'insertion au registre (les avoirs précédents s'y lisent sans
            // celui-ci, ajouté à part) ; le mouvement n'est passé qu'APRÈS le contrôle de propriété de la ligne.
            $restockPlan = $this->planRestock($order, $plan, $orderId, $validated);
            if ($restockPlan['error'] !== null) {
                return $this->failTransient("stock plan failed: " . $restockPlan['error'], $refundId, $orderId, array('kind' => 'order'));
            }

            if (!$this->insertRegistryRow($refundId, $orderId, (int) $plan['source_id'], $avoirId, $paiementId, $totalTtc, $status, 0, $reasonCode, $this->refundTimestamp($refund))) {
                return $this->failTransient("registry insert failed: " . $this->db->lasterror(), $refundId, $orderId, array('kind' => 'order'));
            }
            $registryRowId = $this->registryRowIdIfOurs($refundId, $avoirId);
            if ($registryRowId <= 0) {
                // Traitement concurrent : la ligne appartient à un autre avoir. Tout ce que nous avons écrit est annulé.
                $this->db->rollback();
                $this->defer("ShopifyRefundService::createCreditNote - refund " . $refundId . " already recorded by a concurrent process: skipped, nothing written", LOG_INFO);
                return array('result' => 1, 'outcome' => self::OUTCOME_SKIPPED, 'wrote' => false);
            }

            $stockLogs = array();
            $applied = $this->applyRestock($restockPlan, $refundId, $orderId, $registryRowId, isset($avoir->ref) ? (string) $avoir->ref : (string) $avoirId, $user, $stockLogs);
            if ($applied['error'] !== null) {
                return $this->failTransient("stock movement failed: " . doli2shopNeutralizeForLog($applied['error'], 200), $refundId, $orderId);
            }

            $this->db->commit();
            foreach ($stockLogs as $stockLog) {
                // Journal et ActionLogger écrits APRÈS le commit (jamais pour un traitement annulé)
                $this->defer($stockLog[1], $stockLog[2]);
                if ($stockLog[0] !== null) {
                    $this->deferAction($stockLog[0], 'commande', $orderId, $stockLog[3]);
                }
            }
        } catch (\Throwable $e) {
            $this->db->rollback();
            $this->defer("ShopifyRefundService::createCreditNote - " . get_class($e) . " refund " . $refundId . ": " . doli2shopNeutralizeForLog($e->getMessage(), 200) . " (rolled back)", LOG_ERR);
            return array('result' => -1, 'outcome' => self::OUTCOME_SKIPPED, 'wrote' => false, 'message' => doli2shopNeutralizeForLog($e->getMessage(), 200), 'kind' => 'order');
        }

        $this->defer("ShopifyRefundService::createCreditNote - refund " . $refundId . " order #" . $orderId . ": credit note #" . $avoirId
            . " (" . (isset($avoir->ref) ? $avoir->ref : '') . ") total " . $totalTtc . " on invoice #" . $plan['source_id'] . ", status=" . $status, LOG_INFO);
        $this->deferAction(ActionLogger::RESULT_SUCCESS, 'facture', $avoirId, 'Avoir ' . (isset($avoir->ref) ? $avoir->ref : $avoirId) . ' créé pour le remboursement Shopify ' . $refundId . ' (' . $status . ')');

        $outcome = self::OUTCOME_AVOIR;
        if ($status === self::STATUS_PAYE) {
            $outcome = self::OUTCOME_PAYE;
        } elseif ($status === self::STATUS_AVOIR_SANS_PAIEMENT) {
            $outcome = self::OUTCOME_NO_PAYMENT;
        }
        return array('result' => 1, 'outcome' => $outcome, 'wrote' => true);
    }

    /**
     * @param  array $refund Remboursement relu
     * @return int Timestamp de création du remboursement chez Shopify (0 si illisible)
     */
    private function refundTimestamp(array $refund)
    {
        $ts = !empty($refund['created_at']) ? strtotime((string) $refund['created_at']) : false;
        return ($ts === false || $ts <= 0) ? 0 : (int) $ts;
    }

    /**
     * Journal passé à doli2shopRunCoreOperation() (2.6.3) : méthode PUBLIQUE (appelée depuis la bibliothèque) ; le message est REPORTÉ (defer) comme les
     * autres journaux de la transaction de l'avoir, et écrit après son commit ou son rollback.
     *
     * @param  string $message Message
     * @param  int    $level   LOG_*
     * @return void
     */
    public function logCoreOperation($message, $level)
    {
        $this->defer((string) $message, (int) $level);
    }

    /**
     * Le droit de valider une facture, SELON LE CŒUR (Facture::validate(), cœurs 18, 23 et 24) : sans les permissions
     * avancées, `facture->creer` ; avec (`MAIN_USE_ADVANCED_PERMS`), `facture->invoice_advance->validate`. Il n'existe PAS de
     * droit `facture->valider` dans ces cœurs (constaté sur les trois instances de test). Constat de droit NATIF seulement : la
     * validation de l'avoir passe par doli2shopRunCoreOperation(), qui pose ce droit en mémoire pour l'utilisateur technique
     * configuré explicitement (contexte technique) le temps de l'appel (2.6.3).
     *
     * @param  User $user Utilisateur de traitement
     * @return bool
     */
    public static function userCanValidateInvoices($user)
    {
        return doli2shopUserCanValidateInvoices($user);
    }

    /**
     * Rollback + résultat transitoire ; le journal est écrit APRÈS le rollback.
     *
     * @param  string $why      Cause
     * @param  string $refundId Remboursement
     * @param  int    $orderId  Commande
     * @param  array  $extra    Clés ajoutées au résultat (`kind`, `date_failure`)
     * @return array
     */
    private function failTransient($why, $refundId, $orderId, array $extra = array())
    {
        $this->db->rollback();
        $this->defer("ShopifyRefundService::createCreditNote - refund " . $refundId . " order #" . $orderId . ": " . $why . " (rolled back, retry later)", LOG_ERR);
        return array_merge(array('result' => -1, 'outcome' => self::OUTCOME_SKIPPED, 'wrote' => false, 'message' => $why, 'kind' => 'content'), $extra);
    }

    /**
     * Ligne `manuel` du registre : aucun avoir, état TERMINAL, raison structurée (`manual_reason`). Transaction propre
     * (l'appelant n'en a aucune ouverte).
     *
     * @param  string $refundId  Remboursement
     * @param  int    $orderId   Commande
     * @param  int    $sourceId  Facture d'origine (0 si inconnue)
     * @param  string $code      Code de raison (32 caractères au plus)
     * @param  string $reason    Raison (journal)
     * @param  int    $refundTs  Date de création du remboursement (0 si inconnue)
     * @return array
     */
    private function recordManual($refundId, $orderId, $sourceId, $code, $reason, $refundTs = 0)
    {
        $this->db->begin();
        if (!$this->insertRegistryRow($refundId, $orderId, $sourceId, 0, 0, 0, self::STATUS_MANUEL, 0, $code, $refundTs)) {
            $this->db->rollback();
            $this->defer("ShopifyRefundService::recordManual - refund " . $refundId . ": registry insert failed: " . $this->db->lasterror() . " (retry later)", LOG_ERR);
            return array('result' => -1, 'outcome' => self::OUTCOME_SKIPPED, 'wrote' => false, 'message' => 'registre', 'kind' => 'order');
        }
        $this->db->commit();
        $this->defer("ShopifyRefundService::recordManual - refund " . $refundId . " order #" . $orderId . " recorded as MANUAL [" . $code . "] (no credit note): " . $reason, LOG_WARNING);
        $this->deferAction(ActionLogger::RESULT_SKIPPED, 'commande', $orderId, 'Remboursement Shopify ' . $refundId . ' à traiter à la main : ' . $reason);
        return array('result' => 1, 'outcome' => self::OUTCOME_MANUEL, 'wrote' => true);
    }

    /**
     * Abandon par le cron d'une commande dont le traitement échoue durablement : une ligne `manuel` (raison `abandoned`) par
     * remboursement inconnu, avec le motif en journal ERR. Jamais d'écriture partielle : une transaction par ligne.
     *
     * @param  int      $orderId   Commande Dolibarr
     * @param  string[] $refundIds Remboursements inconnus de la commande
     * @param  string   $reason    Dernier motif d'échec (journal)
     * @param  string   $code      Raison structurée de la ligne (`abandoned`, `order_failure`, `order_not_imported`…)
     * @return int Nombre de lignes écrites
     */
    public function recordAbandoned($orderId, array $refundIds, $reason, $code = 'abandoned')
    {
        $written = 0;
        foreach ($refundIds as $refundId) {
            if (!preg_match('/^[1-9][0-9]*$/', (string) $refundId)) {
                continue;
            }
            $this->db->begin();
            if (!$this->insertRegistryRow((string) $refundId, (int) $orderId, 0, 0, 0, 0, self::STATUS_MANUEL, 0, $code, 0)) {
                $this->db->rollback();
                $this->log("ShopifyRefundService::recordAbandoned - refund " . $refundId . ": registry insert failed: " . $this->db->lasterror(), LOG_ERR);
                continue;
            }
            $this->db->commit();
            $written++;
            $this->log("ShopifyRefundService::recordAbandoned - refund " . $refundId . " order #" . (int) $orderId . " ABANDONED after repeated failures, recorded as MANUAL [abandoned]: " . doli2shopNeutralizeForLog($reason, 200), LOG_ERR);
            ActionLogger::log($this->db, $this->entity, 'refund_credit_note', 'commande', (int) $orderId, ActionLogger::RESULT_ERROR, 'Remboursement Shopify ' . $refundId . ' abandonné après échecs répétés : à traiter à la main', $this->storeId > 0 ? $this->storeId : null);
        }
        return $written;
    }

    // =========================================================================
    // Plan de l'avoir (lectures seules)
    // =========================================================================

    /**
     * Rattache les lignes relues aux lignes de la facture d'origine et recalcule la référence.
     *
     * @param  int   $orderId       Commande locale
     * @param  array $refund        Remboursement relu
     * @param  bool  $taxesIncluded Montants Shopify TTC (true) ou HT (false)
     * @param  array $orderState    État de commande relu
     * @return array `transient` (string) | `manual` (string, `source_id`) | plan complet
     */
    private function planCreditNote($orderId, array $refund, $taxesIncluded, array $orderState)
    {
        global $conf;

        // Devise : seule la devise de la société est gérée
        $currencies = array();
        foreach (array('lines', 'shipping', 'transactions') as $part) {
            foreach ($refund[$part] as $item) {
                if (!empty($item['currency'])) {
                    $currencies[$item['currency']] = true;
                }
            }
        }
        $companyCurrency = isset($conf->currency) ? strtoupper(trim((string) $conf->currency)) : '';
        if ($companyCurrency === '') {
            // Sans devise de la société, le garde ne peut pas juger : jamais ignoré en silence
            return array('manual' => 'devise de la société Dolibarr illisible : comparaison avec les montants Shopify impossible', 'code' => 'currency_unknown');
        }
        foreach (array_keys($currencies) as $currency) {
            if ($currency !== $companyCurrency) {
                return array('manual' => 'devise de la boutique (' . $currency . ') différente de celle de Dolibarr (' . $companyCurrency . '), non gérée', 'code' => 'currency_mismatch');
            }
        }

        if (empty($refund['lines']) && empty($refund['shipping'])) {
            return array('manual' => 'remboursement sans ligne ni port (geste commercial ou ajustement seul) : décision comptable à prendre à la main', 'code' => 'no_lines');
        }

        $sources = $this->findSourceInvoices($orderId);
        if ($sources === null) {
            return array('transient' => 'lecture des factures impossible');
        }
        if (count($sources['validated']) === 0) {
            // Facture absente ou brouillon : TRANSITOIRE (la facture peut être validée ou importée après le remboursement),
            // bornée à 7 jours après la création du remboursement chez Shopify, puis `manuel` avec sa raison.
            $code = $sources['draft_or_other'] > 0 ? 'invoice_draft' : 'no_invoice';
            $text = $sources['draft_or_other'] > 0
                ? 'facture d\'origine non validée (brouillon ou abandonnée) : aucun avoir automatique'
                : 'aucune facture liée à la commande : aucun avoir automatique';
            $refundTs = $this->refundTimestamp($refund);
            if ($refundTs > 0 && dol_now() < $refundTs + self::DEFER_DAYS * 86400) {
                return array('defer' => $text);
            }
            return array('manual' => $text . ' (' . self::DEFER_DAYS . ' jours écoulés depuis le remboursement)', 'code' => $code);
        }
        if (count($sources['validated']) > 1) {
            return array('manual' => 'plusieurs factures validées liées à la commande : aucun avoir automatique', 'code' => 'multiple_invoices');
        }
        $sourceId = (int) $sources['validated'][0];

        $source = $this->createFacture();
        if ($source->fetch($sourceId) <= 0) {
            return array('transient' => 'facture d\'origine #' . $sourceId . ' illisible');
        }

        $invoiceLines = $this->loadInvoiceLines($sourceId);
        if ($invoiceLines === null) {
            return array('transient' => 'lecture des lignes de la facture d\'origine impossible');
        }
        $prior = $this->loadPriorRefundedByProduct($orderId);
        if ($prior === null) {
            return array('transient' => 'lecture des avoirs précédents impossible');
        }

        $shippingProductId = doli2shopNormalizeOptionalId($this->settings['shipping_product_id']);
        $planLines = array();
        $matchedProducts = array();
        $restockByProduct = array();
        $reference = 0.0;
        $referenceTax = 0.0;

        // Capacités restantes, par ligne de facture : quantité (produits) ou montant (port)
        $remainingQty = array();
        $remainingAmount = array();
        $consumedPriorQty = $prior['qty'];
        $consumedPriorAmount = $taxesIncluded ? $prior['ttc'] : $prior['ht'];
        foreach ($invoiceLines as $invoiceLine) {
            $productId = (int) $invoiceLine['fk_product'];
            if ($productId <= 0) {
                continue;
            }
            if ($productId === $shippingProductId) {
                $lineAmount = $taxesIncluded ? (float) $invoiceLine['total_ttc'] : (float) $invoiceLine['total_ht'];
                $take = min($lineAmount, isset($consumedPriorAmount[$productId]) ? $consumedPriorAmount[$productId] : 0.0);
                $consumedPriorAmount[$productId] = (isset($consumedPriorAmount[$productId]) ? $consumedPriorAmount[$productId] : 0.0) - $take;
                $remainingAmount[$invoiceLine['rowid']] = $lineAmount - $take;
            } else {
                $lineQty = (float) $invoiceLine['qty'];
                $take = min($lineQty, isset($consumedPriorQty[$productId]) ? $consumedPriorQty[$productId] : 0.0);
                $consumedPriorQty[$productId] = (isset($consumedPriorQty[$productId]) ? $consumedPriorQty[$productId] : 0.0) - $take;
                $remainingQty[$invoiceLine['rowid']] = $lineQty - $take;
            }
        }

        foreach ($refund['lines'] as $refundLine) {
            $candidates = $this->resolveProductCandidates($refundLine);
            $qtyToPlace = (float) $refundLine['quantity'];
            $unit = (float) $refundLine['subtotal'] / $qtyToPlace;
            $placed = false;
            $hasCandidateLine = false;
            foreach ($invoiceLines as $invoiceLine) {
                $productId = (int) $invoiceLine['fk_product'];
                if ($productId > 0 && $productId !== $shippingProductId && in_array($productId, $candidates, true)) {
                    $hasCandidateLine = true;
                }
                if ($qtyToPlace <= 0.0000001) {
                    continue;
                }
                if ($productId <= 0 || $productId === $shippingProductId || !in_array($productId, $candidates, true)
                    || !isset($remainingQty[$invoiceLine['rowid']]) || $remainingQty[$invoiceLine['rowid']] <= 0.0000001) {
                    continue;
                }
                $take = min($qtyToPlace, $remainingQty[$invoiceLine['rowid']]);
                $remainingQty[$invoiceLine['rowid']] -= $take;
                $qtyToPlace -= $take;
                $placed = true;
                $planLines[] = $this->buildPlanLine($invoiceLine, $take, $unit, $taxesIncluded);
                $matchedProducts[$productId] = true;
                // Quantité à remettre en stock, cumulée par PRODUIT (pas par ligne) : `ret` = RETURN / LEGACY_RESTOCK (article parti
                // puis retourné), `can` = CANCEL (ligne non expédiée). Un service n'a pas de stock ; NO_RESTOCK ou inconnu = rien.
                $restockClass = self::restockClassOf($refundLine);
                if ($restockClass !== '' && (int) $invoiceLine['product_type'] === 0) {
                    if (!isset($restockByProduct[$productId])) {
                        $restockByProduct[$productId] = array('ret' => 0.0, 'can' => 0.0);
                    }
                    $restockByProduct[$productId][$restockClass] += $take;
                }
            }
            if (!$hasCandidateLine) {
                return array('manual' => 'ligne remboursée non rattachable à une ligne de la facture d\'origine (variant ' . $refundLine['variant_id'] . ', SKU ' . $refundLine['sku'] . ')', 'code' => 'unmatched_line', 'source_id' => $sourceId);
            }
            // Plusieurs lignes du même produit avec des TVA, codes de TVA ou comptes DIFFÉRENTS : l'attribution est ambiguë
            $signatures = array();
            foreach ($invoiceLines as $invoiceLine) {
                $productId = (int) $invoiceLine['fk_product'];
                if ($productId > 0 && $productId !== $shippingProductId && in_array($productId, $candidates, true)) {
                    $signatures[$invoiceLine['tva_tx'] . '|' . $invoiceLine['vat_src_code'] . '|' . $invoiceLine['fk_code_ventilation']] = true;
                }
            }
            if (count($signatures) > 1) {
                return array('manual' => 'plusieurs lignes de la facture d\'origine pour ce produit avec des TVA ou des comptes différents : attribution ambiguë (variant ' . $refundLine['variant_id'] . ')', 'code' => 'ambiguous_line', 'source_id' => $sourceId);
            }
            if ($qtyToPlace > 0.0000001) {
                return array('manual' => 'quantité remboursée supérieure à la quantité facturée restante (variant ' . $refundLine['variant_id'] . ')', 'code' => 'over_quantity', 'source_id' => $sourceId);
            }
            $reference += (float) $refundLine['subtotal'];
            $referenceTax += (float) $refundLine['tax'];
        }

        foreach ($refund['shipping'] as $shippingRefund) {
            $amount = (float) $shippingRefund['subtotal'];
            if ($shippingProductId <= 0) {
                return array('manual' => 'frais de port remboursés mais produit de port non configuré', 'code' => 'shipping_unconfigured', 'source_id' => $sourceId);
            }
            $placed = false;
            foreach ($invoiceLines as $invoiceLine) {
                if ((int) $invoiceLine['fk_product'] !== $shippingProductId || !isset($remainingAmount[$invoiceLine['rowid']])) {
                    continue;
                }
                if ($remainingAmount[$invoiceLine['rowid']] + self::ROUNDING_TOLERANCE_PER_LINE + 0.000001 >= $amount) {
                    $remainingAmount[$invoiceLine['rowid']] -= $amount;
                    $planLines[] = $this->buildPlanLine($invoiceLine, 1, $amount, $taxesIncluded);
                    $placed = true;
                    break;
                }
            }
            if (!$placed) {
                return array('manual' => 'frais de port remboursés supérieurs à la ligne de port facturée (ou ligne de port introuvable)', 'code' => 'over_shipping', 'source_id' => $sourceId);
            }
            $reference += $amount;
            $referenceTax += (float) $shippingRefund['tax'];
        }

        // Référence = lignes remboursées + port remboursé. Les ajustements `REFUND_DISCREPANCY` (et `PENDING_REFUND_DISCREPANCY`) n'en font
        // PAS partie : Shopify les émet tantôt en paire +x / -x, tantôt en +x seul ; c'est l'écart technique entre le total des lignes
        // et l'argent rendu, pas une grandeur comptable. La garantie est l'ARGENT (contrôle des transactions ci-dessous), pas les
        // ajustements. Les autres raisons restent sommées en valeur signée (aucune preuve sur leur sens ; le contrôle d'argent arbitre).
        $ignoredAdjustmentSum = 0.0;
        $ignoredAdjustmentReasons = array();
        foreach ($refund['adjustments'] as $adjustment) {
            if (self::isDiscrepancyAdjustmentReason(isset($adjustment['reason']) ? $adjustment['reason'] : '')) {
                // Montant ET taxe ignorés
                $ignoredAdjustmentSum += (float) $adjustment['amount'];
                $ignoredAdjustmentReasons[] = (string) $adjustment['reason'];
                continue;
            }
            $reference += (float) $adjustment['amount'];
            $referenceTax += (float) $adjustment['tax'];
        }
        if (!empty($ignoredAdjustmentReasons)) {
            $this->defer("ShopifyRefundService::planCreditNote - refund " . (isset($refund['id']) ? $refund['id'] : '?') . ": " . count($ignoredAdjustmentReasons) . " discrepancy adjustment(s) ignored in the reference (reason " . implode('/', array_unique($ignoredAdjustmentReasons)) . ", sum " . round($ignoredAdjustmentSum, 4) . ")", LOG_INFO);
        }

        foreach ($planLines as $planLine) {
            if ($planLine['missing']) {
                return array('manual' => 'donnée manquante sur la ligne de la facture d\'origine (taux de TVA ou type)', 'code' => 'missing_line_data', 'source_id' => $sourceId);
            }
        }

        // Contrôle par l'argent : les transactions `refund` réussies ou en attente doivent égaler la référence TTC (aucune écriture ici :
        // un `manual` est refusé avant toute création). Sans AUCUNE transaction `refund`, non appliqué (transaction pas encore visible).
        $moneyRefunded = 0.0;
        $moneyCounted = 0;
        $moneyFailed = 0;
        $moneyStatuses = array();
        foreach ($refund['transactions'] as $transaction) {
            if ($transaction['kind'] !== 'refund') {
                continue;
            }
            if ($transaction['status'] === 'failure' || $transaction['status'] === 'error') {
                $moneyFailed++;
            } else {
                // success, pending, awaiting_response, unknown : argent rendu ou en cours de retour (seuls failure / error sont exclus)
                $moneyRefunded += (float) $transaction['amount'];
                $moneyCounted++;
                $moneyStatuses[] = $transaction['status'];
            }
        }
        if ($moneyCounted > 0) {
            $referenceTtc = $taxesIncluded ? $reference : $reference + $referenceTax;
            $moneyTolerance = self::ROUNDING_TOLERANCE_PER_LINE * max(1, count($planLines));
            if (abs($moneyRefunded - $referenceTtc) > $moneyTolerance + 0.000001) {
                return array('manual' => 'écart entre l\'argent remboursé (' . round($moneyRefunded, 4) . ', ' . $moneyCounted . ' transaction(s) refund : ' . implode('/', $moneyStatuses) . ') et le total des lignes et du port (' . round($referenceTtc, 4) . ')', 'code' => self::MANUAL_MONEY_MISMATCH, 'source_id' => $sourceId);
            }
        } elseif ($moneyFailed > 0) {
            return array('manual' => 'aucune transaction refund réussie ou en attente (' . $moneyFailed . ' en échec) : Shopify n\'a pas rendu l\'argent', 'code' => self::MANUAL_MONEY_MISMATCH, 'source_id' => $sourceId);
        }
        if ($reference <= 0) {
            return array('manual' => 'montant de référence nul ou négatif après ajustements', 'code' => 'reference_not_positive', 'source_id' => $sourceId);
        }

        return array(
            'source_id' => $sourceId,
            'source' => $source,
            'source_has_payment' => $this->invoiceHasPayment($sourceId),
            'lines' => $planLines,
            'reference' => round($reference, 4),
            'reference_tax' => round($referenceTax, 4),
            'taxes_included' => $taxesIncluded,
            'matched_products' => array_keys($matchedProducts),
            'restock_by_product' => $restockByProduct,
        );
    }

    /**
     * Famille de `restockType` : `ret` (RETURN, LEGACY_RESTOCK : article réellement parti puis retourné), `can` (CANCEL : ligne non
     * expédiée), '' (NO_RESTOCK, absent ou inconnu : jamais de remise sur une valeur non comprise).
     *
     * @param  array $refundLine Ligne relue (`restock_type`)
     * @return string
     */
    private static function restockClassOf(array $refundLine)
    {
        $type = (isset($refundLine['restock_type']) && is_string($refundLine['restock_type'])) ? strtoupper(trim($refundLine['restock_type'])) : '';
        if ($type === 'RETURN' || $type === 'LEGACY_RESTOCK') {
            return 'ret';
        }
        return $type === 'CANCEL' ? 'can' : '';
    }

    /**
     * @param  array $invoiceLine   Ligne de la facture d'origine
     * @param  float $qty           Quantité de l'avoir (positive)
     * @param  float $unitAmount    Montant Shopify unitaire (TTC si taxes incluses, HT sinon), positif
     * @param  bool  $taxesIncluded Base de calcul
     * @return array Ligne planifiée
     */
    private function buildPlanLine(array $invoiceLine, $qty, $unitAmount, $taxesIncluded)
    {
        $unit = round($unitAmount, 8);
        return array(
            'desc' => (string) $invoiceLine['description'],
            'label' => (string) $invoiceLine['label'],
            'qty' => $qty,
            // Le code de TVA de la ligne d'origine voyage avec le taux, au format du cœur « 20 (CODE) » (Facture::addline)
            'tva_tx' => ($invoiceLine['tva_tx'] !== null && $invoiceLine['vat_src_code'] !== '')
                ? ($invoiceLine['tva_tx'] . ' (' . $invoiceLine['vat_src_code'] . ')') : $invoiceLine['tva_tx'],
            'localtax1_tx' => (float) $invoiceLine['localtax1_tx'],
            'localtax2_tx' => (float) $invoiceLine['localtax2_tx'],
            'fk_product' => (int) $invoiceLine['fk_product'],
            'product_type' => $invoiceLine['product_type'],
            'ventil' => (int) $invoiceLine['fk_code_ventilation'],
            'info_bits' => (int) $invoiceLine['info_bits'],
            'fk_unit' => $invoiceLine['fk_unit'],
            'price_base_type' => $taxesIncluded ? 'TTC' : 'HT',
            'pu_ht' => $taxesIncluded ? 0 : -$unit,
            'pu_ttc' => $taxesIncluded ? -$unit : 0,
            'missing' => ($invoiceLine['tva_tx'] === null || $invoiceLine['product_type'] === null),
        );
    }

    /**
     * Vrai si la raison d'un ajustement est un `REFUND_DISCREPANCY` (suffixe, insensible à la casse et aux espaces de bord).
     *
     * @param  mixed $reason Raison relue
     * @return bool
     */
    public static function isDiscrepancyAdjustmentReason($reason)
    {
        $normalized = strtoupper(trim((string) $reason));
        $suffix = self::ADJUSTMENT_REASON_DISCREPANCY;
        return strlen($normalized) >= strlen($suffix) && substr($normalized, -strlen($suffix)) === $suffix;
    }

    /**
     * Compare l'avoir créé à la référence recalculée. Rend null si cohérent, sinon le motif.
     *
     * @param  Facture $avoir Avoir relu de la base
     * @param  array   $plan  Plan
     * @return string|null
     */
    private function compareWithReference($avoir, array $plan)
    {
        $tolerance = self::ROUNDING_TOLERANCE_PER_LINE * max(1, count($plan['lines']));
        $totalTtc = (float) $avoir->total_ttc;
        $totalHt = (float) $avoir->total_ht;
        if ($totalTtc >= 0 || $totalHt >= 0) {
            return 'avoir non négatif (total HT ' . $totalHt . ', TTC ' . $totalTtc . ')';
        }
        if ($plan['taxes_included']) {
            if (abs(abs($totalTtc) - $plan['reference']) > $tolerance + 0.000001) {
                return 'écart entre le total TTC de l\'avoir (' . abs($totalTtc) . ') et la référence Shopify recalculée (' . $plan['reference'] . ')';
            }
            return null;
        }
        if (abs(abs($totalHt) - $plan['reference']) > $tolerance + 0.000001) {
            return 'écart entre le total HT de l\'avoir (' . abs($totalHt) . ') et la référence Shopify recalculée (' . $plan['reference'] . ')';
        }
        if (abs(abs($totalTtc) - ($plan['reference'] + $plan['reference_tax'])) > $tolerance + 0.000001) {
            return 'écart entre le total TTC de l\'avoir (' . abs($totalTtc) . ') et la référence Shopify recalculée avec taxes (' . ($plan['reference'] + $plan['reference_tax']) . ')';
        }
        return null;
    }

    // =========================================================================
    // Paiement négatif (L2)
    // =========================================================================

    /**
     * Faut-il enregistrer le remboursement bancaire ? Seulement quand une transaction `refund` réussie couvre l'avoir.
     *
     * @param  array $refund    Remboursement relu
     * @param  float $totalTtc  Total TTC de l'avoir (négatif)
     * @param  int   $lineCount Nombre de lignes de l'avoir (tolérance)
     * @return array{pay:bool, reason:string, date:int, gateway:string}
     */
    private function planRefundPayment(array $refund, $totalTtc, $lineCount)
    {
        if (!$this->settings['auto_create_payment']) {
            return array('pay' => false, 'impossible' => 'auto_payment_off', 'reason' => 'création automatique des paiements désactivée', 'date' => 0, 'gateway' => '');
        }
        $sum = 0.0;
        $date = 0;
        $gateway = '';
        $pending = false;
        $refundTransactions = 0;
        $storeCreditTransactions = 0;
        foreach ($refund['transactions'] as $transaction) {
            if ($transaction['kind'] !== 'refund') {
                continue;
            }
            $refundTransactions++;
            if (preg_match('/store_credit|gift_card/i', (string) $transaction['gateway'])) {
                $storeCreditTransactions++;
            }
            if ($transaction['status'] === 'success') {
                $sum += (float) $transaction['amount'];
                $timestamp = !empty($transaction['processed_at']) ? strtotime($transaction['processed_at']) : false;
                if ($timestamp !== false && $timestamp > $date) {
                    $date = $timestamp;
                }
                if ($gateway === '' && $transaction['gateway'] !== '') {
                    $gateway = $transaction['gateway'];
                }
            } elseif ($transaction['status'] === 'pending') {
                $pending = true;
            }
        }
        if ($refundTransactions === 0) {
            // Pas (encore) de transaction : repris pendant 30 jours (elle peut apparaître), puis terminal `pending_expired`
            return array('pay' => false, 'impossible' => '', 'reason' => 'aucune transaction `refund` pour le moment : reprise bornée à ' . self::PENDING_PAYMENT_DAYS . ' jours', 'date' => 0, 'gateway' => '');
        }
        if ($storeCreditTransactions === $refundTransactions) {
            return array('pay' => false, 'impossible' => 'store_credit', 'reason' => 'remboursement en crédit boutique : aucun mouvement bancaire', 'date' => 0, 'gateway' => '');
        }
        if ($sum <= 0) {
            return array('pay' => false, 'impossible' => '', 'reason' => $pending ? 'remboursement en attente (PENDING), paiement différé' : 'aucune transaction `refund` réussie', 'date' => 0, 'gateway' => '');
        }
        $tolerance = self::ROUNDING_TOLERANCE_PER_LINE * max(1, (int) $lineCount);
        if ($sum + $tolerance + 0.000001 < abs($totalTtc)) {
            return array('pay' => false, 'impossible' => '', 'reason' => 'transactions REFUND réussies (' . $sum . ') inférieures à l\'avoir (' . abs($totalTtc) . ')', 'date' => 0, 'gateway' => '');
        }
        if ($sum - $tolerance - 0.000001 > abs($totalTtc)) {
            $this->defer("ShopifyRefundService::planRefundPayment - successful REFUND transactions (" . $sum . ") exceed the credit note (" . abs($totalTtc) . "): paying the credit note amount only, difference to check by hand", LOG_WARNING);
        }
        return array('pay' => true, 'impossible' => '', 'reason' => '', 'date' => $date > 0 ? $date : dol_now(), 'gateway' => $gateway);
    }

    /**
     * Crée le paiement négatif et classe l'avoir payé. Dans la transaction OUVERTE de l'appelant (aucun commit ici).
     *
     * @param  Facture  $avoir       Avoir validé
     * @param  float    $totalTtc    Total TTC négatif
     * @param  array    $paymentPlan Plan (date, gateway)
     * @param  Commande $order       Commande
     * @param  array    $read        Relecture
     * @param  User     $user        Utilisateur
     * @return array{paiement_id:int, error:?string}
     */
    private function createNegativePayment($avoir, $totalTtc, array $paymentPlan, $order, array $read, $user)
    {
        global $conf;

        $paiement = $this->createPaiement();
        $paiement->datepaye = $paymentPlan['date'];
        $paiement->amounts = array($avoir->id => $totalTtc);
        $multicurrencyTotal = (isset($avoir->multicurrency_total_ttc) && (float) $avoir->multicurrency_total_ttc != 0) ? (float) $avoir->multicurrency_total_ttc : $totalTtc;
        $paiement->multicurrency_amounts = array($avoir->id => $multicurrencyTotal);
        // Comme l'écran des paiements : devise et taux PAR facture (sans eux le cœur lit une clé absente)
        $paiement->multicurrency_code = array($avoir->id => !empty($avoir->multicurrency_code) ? $avoir->multicurrency_code : (isset($conf->currency) ? $conf->currency : ''));
        $paiement->multicurrency_tx = array($avoir->id => !empty($avoir->multicurrency_tx) ? $avoir->multicurrency_tx : 1);
        $paiement->paiementid = $this->resolvePaymentModeId($paymentPlan['gateway']);
        $paiement->num_payment = isset($read['order']['name']) ? (string) $read['order']['name'] : '';

        $paymentId = (int) $paiement->create($user, 0);
        if ($paymentId <= 0) {
            return array('paiement_id' => 0, 'error' => 'negative payment create() failed: ' . (!empty($paiement->error) ? $paiement->error : 'unknown error'));
        }

        $bankAccountId = doli2shopNormalizeOptionalId($this->settings['bank_account_id']);
        if (isModEnabled('banque') && $bankAccountId > 0) {
            if ((int) $paiement->addPaymentToBank($user, 'payment', '(CustomerInvoicePayment)', $bankAccountId, '', '') < 0) {
                return array('paiement_id' => 0, 'error' => 'bank entry of the negative payment failed: ' . (!empty($paiement->error) ? $paiement->error : 'unknown error'));
            }
        }

        // `closepaidinvoices` vaut 0 ci-dessus : l'avoir est classé payé explicitement
        if ((int) $avoir->setPaid($user) < 0) {
            return array('paiement_id' => 0, 'error' => 'setPaid() of the credit note failed: ' . $this->factureError($avoir));
        }

        return array('paiement_id' => $paymentId, 'error' => null);
    }

    /**
     * Reprise du paiement différé d'un avoir déjà créé (transaction REFUND passée de PENDING à SUCCESS).
     *
     * @param  Commande $order  Commande
     * @param  array    $row    Ligne du registre
     * @param  array    $refund Remboursement relu
     * @param  array    $read   Relecture
     * @param  User     $user   Utilisateur
     * @return array
     */
    private function resumePayment($order, array $row, array $refund, array $read, $user)
    {
        $refundId = (string) $refund['id'];
        $avoir = $this->createFacture();
        if ($row['fk_facture_avoir'] <= 0 || $avoir->fetch($row['fk_facture_avoir']) <= 0) {
            return $this->markNoPayment($refundId, 'credit_note_missing', 'credit note #' . $row['fk_facture_avoir'] . ' not loadable (deleted ?)');
        }
        if ((int) $avoir->statut < 1) {
            return $this->markNoPayment($refundId, 'draft_credit_note', 'credit note still a draft : no payment possible');
        }
        if ((int) $avoir->paye === 1) {
            return $this->markNoPayment($refundId, 'already_paid', 'credit note already classified paid elsewhere');
        }
        // Un paiement existe déjà sur l'avoir (saisi à la main, `paye` pas encore posé) : jamais un second
        if ($this->invoicePaymentsTotal((int) $row['fk_facture_avoir']) != 0) {
            return $this->markNoPayment($refundId, 'already_paid', 'a payment already exists on the credit note');
        }
        $totalTtc = (float) $avoir->total_ttc;
        // Même tolérance qu'à la création : 0,01 par ligne de l'avoir (recalculée depuis ses lignes)
        $paymentPlan = $this->planRefundPayment($refund, $totalTtc, $this->countInvoiceLines((int) $row['fk_facture_avoir']));
        if (!$paymentPlan['pay']) {
            if ($paymentPlan['impossible'] !== '') {
                return $this->markNoPayment($refundId, $paymentPlan['impossible'], $paymentPlan['reason']);
            }
            $refundTs = $this->refundTimestamp($refund);
            if ($refundTs > 0 && dol_now() > $refundTs + self::PENDING_PAYMENT_DAYS * 86400) {
                return $this->markNoPayment($refundId, 'pending_expired', 'still no successful refund transaction ' . self::PENDING_PAYMENT_DAYS . ' days after the refund');
            }
            return array('result' => 1, 'outcome' => self::OUTCOME_SKIPPED, 'wrote' => false);
        }
        $this->db->begin();
        try {
            $paid = $this->createNegativePayment($avoir, $totalTtc, $paymentPlan, $order, $read, $user);
            if ($paid['error'] !== null) {
                $this->db->rollback();
                $this->defer("ShopifyRefundService::resumePayment - refund " . $refundId . ": " . $paid['error'] . " (rolled back, retry later)", LOG_ERR);
                return array('result' => -1, 'outcome' => self::OUTCOME_SKIPPED, 'wrote' => false, 'message' => $paid['error'], 'kind' => 'content');
            }
            $sql = "UPDATE " . MAIN_DB_PREFIX . "doli2shop_refunds SET fk_paiement = " . ((int) $paid['paiement_id'])
                . ", status = '" . self::STATUS_PAYE . "'"
                . " WHERE entity = " . $this->entity . " AND shopify_refund_id = '" . $this->db->escape($refundId) . "'"
                . " AND status = '" . self::STATUS_AVOIR . "' AND (fk_paiement IS NULL OR fk_paiement = 0)";
            if (!$this->db->query($sql)) {
                $this->db->rollback();
                $this->defer("ShopifyRefundService::resumePayment - refund " . $refundId . ": registry update failed: " . $this->db->lasterror() . " (rolled back)", LOG_ERR);
                return array('result' => -1, 'outcome' => self::OUTCOME_SKIPPED, 'wrote' => false, 'message' => 'registre', 'kind' => 'order');
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            $this->defer("ShopifyRefundService::resumePayment - " . get_class($e) . ": " . doli2shopNeutralizeForLog($e->getMessage(), 200) . " (rolled back)", LOG_ERR);
            return array('result' => -1, 'outcome' => self::OUTCOME_SKIPPED, 'wrote' => false, 'message' => doli2shopNeutralizeForLog($e->getMessage(), 200), 'kind' => 'order');
        }

        $this->defer("ShopifyRefundService::resumePayment - refund " . $refundId . ": negative payment #" . $paid['paiement_id'] . " created for credit note #" . $row['fk_facture_avoir'], LOG_INFO);
        $this->deferAction(ActionLogger::RESULT_SUCCESS, 'facture', $row['fk_facture_avoir'], 'Remboursement Shopify ' . $refundId . ' réglé (paiement négatif)');
        return array('result' => 1, 'outcome' => self::OUTCOME_PAYE, 'wrote' => true);
    }

    /**
     * Statut terminal `avoir_sans_paiement` (raison structurée) : le paiement est impossible par construction ou expiré,
     * la ligne n'est plus relue.
     *
     * @param  string $refundId Remboursement
     * @param  string $code     Raison (32 caractères)
     * @param  string $text     Raison (journal)
     * @return array
     */
    private function markNoPayment($refundId, $code, $text)
    {
        $sql = "UPDATE " . MAIN_DB_PREFIX . "doli2shop_refunds SET status = '" . self::STATUS_AVOIR_SANS_PAIEMENT . "', manual_reason = '" . $this->db->escape(substr($code, 0, 32)) . "'"
            . " WHERE entity = " . $this->entity . " AND shopify_refund_id = '" . $this->db->escape($refundId) . "'"
            . " AND status = '" . self::STATUS_AVOIR . "'";
        if (!$this->db->query($sql)) {
            $this->defer("ShopifyRefundService::markNoPayment - refund " . $refundId . ": registry update failed: " . $this->db->lasterror() . " (retry later)", LOG_ERR);
            return array('result' => -1, 'outcome' => self::OUTCOME_SKIPPED, 'wrote' => false, 'message' => 'registre', 'kind' => 'order');
        }
        $this->defer("ShopifyRefundService::markNoPayment - refund " . $refundId . ": credit note kept WITHOUT payment [" . $code . "] : " . $text, LOG_WARNING);
        return array('result' => 1, 'outcome' => self::OUTCOME_NO_PAYMENT, 'wrote' => true);
    }

    /**
     * @param  int $invoiceId Facture
     * @return float Somme des paiements ventilés sur la facture (0 si aucun ou lecture impossible)
     */
    private function invoicePaymentsTotal($invoiceId)
    {
        $resql = $this->db->query("SELECT SUM(amount) AS total FROM " . MAIN_DB_PREFIX . "paiement_facture WHERE fk_facture = " . ((int) $invoiceId));
        $total = 0.0;
        if ($resql) {
            $obj = $this->db->fetch_object($resql);
            $this->db->free($resql);
            if ($obj && isset($obj->total)) {
                $total = (float) $obj->total;
            }
        }
        return $total;
    }

    /**
     * Commande Shopify que le module n'importe pas PAR CHOIX (filtre de tags, antérieure au module, hors périmètre) ou jamais
     * importée : ligne `manuel` (`order_not_imported`, sans commande Dolibarr), journal WARNING au libellé exact, sans les
     * libellés « abandonné après échecs » ni ActionLogger ERROR d'un abandon.
     *
     * @param  string[] $refundIds Remboursements inconnus de la commande
     * @return int Nombre de lignes écrites
     */
    public function recordOrderNotImported(array $refundIds)
    {
        $written = 0;
        foreach ($refundIds as $refundId) {
            if (!preg_match('/^[1-9][0-9]*$/', (string) $refundId)) {
                continue;
            }
            $this->db->begin();
            if (!$this->insertRegistryRow((string) $refundId, 0, 0, 0, 0, 0, self::STATUS_MANUEL, 0, 'order_not_imported', 0)) {
                $this->db->rollback();
                $this->log("ShopifyRefundService::recordOrderNotImported - refund " . $refundId . ": registry insert failed: " . $this->db->lasterror(), LOG_ERR);
                continue;
            }
            $this->db->commit();
            $written++;
            $this->log("ShopifyRefundService::recordOrderNotImported - refund " . $refundId . ": its order was never imported in Dolibarr (not imported by choice: tag filter, older than the module, out of scope), recorded as MANUAL [order_not_imported]", LOG_WARNING);
            ActionLogger::log($this->db, $this->entity, 'refund_credit_note', 'commande', 0, ActionLogger::RESULT_SKIPPED, 'Remboursement Shopify ' . $refundId . ' : commande non importée dans Dolibarr, à traiter à la main', $this->storeId > 0 ? $this->storeId : null);
        }
        return $written;
    }

    /**
     * @param  int $invoiceId Facture
     * @return int Nombre de lignes (au moins 1)
     */
    private function countInvoiceLines($invoiceId)
    {
        $resql = $this->db->query("SELECT COUNT(*) AS nb FROM " . MAIN_DB_PREFIX . "facturedet WHERE fk_facture = " . ((int) $invoiceId));
        $nb = 1;
        if ($resql) {
            $obj = $this->db->fetch_object($resql);
            $this->db->free($resql);
            if ($obj && isset($obj->nb)) {
                $nb = max(1, (int) $obj->nb);
            }
        }
        return $nb;
    }

    /**
     * @param  string $gatewayName Passerelle de la transaction REFUND
     * @return int Mode de paiement Dolibarr (6 = CB par défaut)
     */
    protected function resolvePaymentModeId($gatewayName)
    {
        if ($this->orderManager !== null && method_exists($this->orderManager, 'resolvePaymentModeIdForGateway')) {
            return (int) $this->orderManager->resolvePaymentModeIdForGateway($gatewayName);
        }
        return 6;
    }

    // =========================================================================
    // Stock : retour en stock physique des articles remboursés
    // =========================================================================

    /** @return bool Le module `stock` est actif (sans lui, aucun mouvement ne peut exister) */
    protected function isStockModuleEnabled()
    {
        return function_exists('isModEnabled') ? (bool) isModEnabled('stock') : false;
    }

    /**
     * Raison pour laquelle un produit ne peut PAS être remis en stock automatiquement : `batch` (lot / série : le choix du lot à
     * réintégrer ne se devine pas), `kit` (NOYAU de kit seulement : `hasFatherOrChild(1)` compte les enfants ; un simple composant
     * est remis normalement) ou `product_missing` (produit supprimé ou illisible alors qu'un décrément est mesuré). Jamais tenté
     * pour échouer.
     *
     * @param  int $productId Produit
     * @return string '' (remise automatique possible), `batch`, `kit`, `product_missing`
     */
    protected function restockGuardReason($productId)
    {
        $product = new Product($this->db);
        if ($product->fetch((int) $productId) <= 0) {
            return 'product_missing';
        }
        if (function_exists('isModEnabled') && isModEnabled('productbatch') && method_exists($product, 'hasbatch') && $product->hasbatch()) {
            return 'batch';
        }
        if (getDolGlobalString('PRODUIT_SOUSPRODUITS') && method_exists($product, 'hasFatherOrChild') && $product->hasFatherOrChild(1) > 0) {
            return 'kit';
        }
        return '';
    }

    /**
     * Instance du mouvement de stock du cœur (seam de test).
     *
     * @return MouvementStock
     */
    protected function createStockMovement()
    {
        if (!class_exists('MouvementStock')) {
            require_once DOL_DOCUMENT_ROOT . '/product/stock/class/mouvementstock.class.php';
        }
        return new MouvementStock($this->db);
    }

    /**
     * Colonne de `llx_expeditiondet` qui désigne la ligne de commande : `fk_origin_line` (Dolibarr 18), `fk_elementdet` (23, 24).
     * Détectée une fois par `information_schema`, jamais supposée.
     *
     * @return string|null '' si aucune des deux n'existe (module expédition absent) ; null si la lecture échoue
     */
    protected function detectExpeditionLineColumn()
    {
        if ($this->expeditionLineColumn !== null) {
            return $this->expeditionLineColumn;
        }
        $sql = "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
            . " AND TABLE_NAME = '" . $this->db->escape(MAIN_DB_PREFIX . 'expeditiondet') . "'"
            . " AND COLUMN_NAME IN ('fk_elementdet', 'fk_origin_line')";
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("ShopifyRefundService::detectExpeditionLineColumn - SQL error: " . $this->db->lasterror(), LOG_ERR);
            return null;
        }
        $found = array();
        $num = (int) $this->db->num_rows($resql);
        for ($i = 0; $i < $num; $i++) {
            $obj = $this->db->fetch_object($resql);
            if (!$obj) {
                break;
            }
            $found[(string) $obj->COLUMN_NAME] = true;
        }
        $this->db->free($resql);
        $this->expeditionLineColumn = isset($found['fk_elementdet']) ? 'fk_elementdet' : (isset($found['fk_origin_line']) ? 'fk_origin_line' : '');
        return $this->expeditionLineColumn;
    }

    /** @var string|null Colonne détectée de `llx_expeditiondet` (cache de l'instance) */
    private $expeditionLineColumn = null;

    /**
     * Mesure dans `llx_stock_mouvement` (qui n'a PAS de colonne `entity` : l'isolation passe par l'entité des documents d'origine ET
     * celle de l'entrepôt) le décrément NET de chaque produit par entrepôt, et ce que le module a déjà remis.
     *
     * Décrément net = -Σ `value` SIGNÉE (sorties ET réincrémentations de même origine : annulation de commande, retour en brouillon
     * de facture, réouverture d'expédition) des mouvements d'origine `commande` (commande), `facture` (facture d'origine) ou
     * `shipping` (expéditions de la commande). Expéditions : sous-requêtes `IN` sur `fk_expedition`, JAMAIS `JOIN` + `SUM` (une
     * expédition à plusieurs lignes ou lots multiplierait le total). L'annulation ou la suppression d'une expédition réincrémente
     * le stock SANS origine (`$mouvS->origin = ''`) mais supprime ses lignes `expeditiondet` : la jointure ne retrouve plus sa sortie,
     * qui sort du calcul avec sa réincrémentation (net cohérent ; PROUVÉ sur les 4 cœurs par le test real-core, scénario
     * `shipment_cancelled`).
     *
     * @param  int   $orderId   Commande
     * @param  int   $sourceId  Facture d'origine
     * @param  int[] $productIds Produits
     * @return array{out:array<int,array<int,array{net:float,last:int}>>, back:array<int,array<int,float>>}|null null si une lecture échoue
     */
    private function measureStockLedger($orderId, $sourceId, array $productIds)
    {
        $expeditionColumn = $this->detectExpeditionLineColumn();
        if ($expeditionColumn === null) {
            return null;
        }
        $products = implode(',', array_map('intval', $productIds));
        $warehouses = "SELECT w.rowid FROM " . MAIN_DB_PREFIX . "entrepot w WHERE w.entity = " . $this->entity;
        $origins = array(
            "(m.origintype = 'commande' AND m.fk_origin IN (SELECT c.rowid FROM " . MAIN_DB_PREFIX . "commande c WHERE c.rowid = " . ((int) $orderId) . " AND c.entity = " . $this->entity . "))",
            "(m.origintype = 'facture' AND m.fk_origin IN (SELECT f.rowid FROM " . MAIN_DB_PREFIX . "facture f WHERE f.rowid = " . ((int) $sourceId) . " AND f.entity = " . $this->entity . "))",
        );
        if ($expeditionColumn !== '') {
            $origins[] = "(m.origintype = 'shipping' AND m.fk_origin IN (SELECT e.rowid FROM " . MAIN_DB_PREFIX . "expedition e WHERE e.entity = " . $this->entity
                . " AND e.rowid IN (SELECT ed.fk_expedition FROM " . MAIN_DB_PREFIX . "expeditiondet ed WHERE ed." . $expeditionColumn
                . " IN (SELECT cd.rowid FROM " . MAIN_DB_PREFIX . "commandedet cd WHERE cd.fk_commande = " . ((int) $orderId) . "))))";
        }
        $ledger = array('out' => array(), 'back' => array());

        // 1. Décrément : somme SIGNÉE par produit et entrepôt (le plus récent des mouvements sert à ordonner les entrepôts)
        $sql = "SELECT m.fk_product, m.fk_entrepot, SUM(m.value) AS qty_sum, MAX(m.rowid) AS last_id FROM " . MAIN_DB_PREFIX . "stock_mouvement m"
            . " WHERE m.fk_product IN (" . $products . ") AND m.fk_entrepot IN (" . $warehouses . ")"
            . " AND (" . implode(' OR ', $origins) . ")"
            . " GROUP BY m.fk_product, m.fk_entrepot";
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("ShopifyRefundService::measureStockLedger - SQL error (out): " . $this->db->lasterror(), LOG_ERR);
            return null;
        }
        foreach ($this->fetchStockLedgerRows($resql) as $row) {
            // Décrément = l'opposé de la somme signée
            $ledger['out'][$row['product']][$row['warehouse']] = array('net' => -$row['sum'], 'last' => $row['last']);
        }

        // 2. Déjà remis par le module pour les remboursements de cette commande
        $sql = "SELECT m.fk_product, m.fk_entrepot, SUM(m.value) AS qty_sum, MAX(m.rowid) AS last_id FROM " . MAIN_DB_PREFIX . "stock_mouvement m"
            . " WHERE m.fk_product IN (" . $products . ") AND m.fk_entrepot IN (" . $warehouses . ")"
            . " AND m.origintype = '" . self::STOCK_ORIGIN_TYPE . "' AND m.value > 0"
            . " AND m.fk_origin IN (SELECT r.rowid FROM " . MAIN_DB_PREFIX . "doli2shop_refunds r WHERE r.entity = " . $this->entity . " AND r.fk_commande = " . ((int) $orderId) . ")"
            . " GROUP BY m.fk_product, m.fk_entrepot";
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("ShopifyRefundService::measureStockLedger - SQL error (back): " . $this->db->lasterror(), LOG_ERR);
            return null;
        }
        foreach ($this->fetchStockLedgerRows($resql) as $row) {
            $ledger['back'][$row['product']][$row['warehouse']] = $row['sum'];
        }
        return $ledger;
    }

    /**
     * Lit (et libère) un résultat de lecture de `llx_stock_mouvement` groupé par produit et entrepôt.
     *
     * @param  mixed $resql Résultat de la requête
     * @return array<int,array{product:int,warehouse:int,sum:float,last:int}>
     */
    private function fetchStockLedgerRows($resql)
    {
        $rows = array();
        $num = (int) $this->db->num_rows($resql);
        for ($i = 0; $i < $num; $i++) {
            $obj = $this->db->fetch_object($resql);
            if (!$obj) {
                break;
            }
            $rows[] = array('product' => (int) $obj->fk_product, 'warehouse' => (int) $obj->fk_entrepot, 'sum' => (float) $obj->qty_sum, 'last' => (int) $obj->last_id);
        }
        $this->db->free($resql);
        return $rows;
    }

    /**
     * Plan du retour en stock (lectures seules). Quantité remise, par produit p :
     *  - `dispo(p) = max(0, net(p) - déjàRemis(p))` : jamais de remise au-delà du décrément net mesuré ;
     *  - `RETURN` / `LEGACY_RESTOCK` : `min(Q_ret, dispo)` ;
     *  - `CANCEL` (ligne non expédiée chez Shopify, mais qui a pu baisser le stock selon la règle du client) : seul à passer par
     *    l'excédent `excès = max(0, net - (commandé - remboursé, ce remboursement compris))` :
     *    `min(Q_can, max(0, excès - déjàRemis - remisRetour), dispo - remisRetour)`.
     * Entrepôt : celui des mouvements sortants (net de ce qui y a déjà été remis), du plus récent au plus ancien.
     *
     * LIMITES DOCUMENTÉES (non corrigées, story remboursement-shopify-retour-stock-physique) :
     *  - annulation de la commande Dolibarr APRÈS la remise du module : le cœur réincrémente (même origine) ce que le module a déjà remis,
     *    le stock est surévalué (le net repasse à 0 mais le « déjà remis » reste) ; à régulariser à la main ;
     *  - PMP du cœur 18 avec STOCK_UPDATE_AWP_EVEN_WHEN_ENTRY_PRICE_IS_NULL : `reception()` à prix 0 peut alors faire baisser le PMP ;
     *  - entrepôts partagés entre entités (multicompany) : seuls les entrepôts de l'entité courante sont lus (`entrepot.entity`) ;
     *  - l'ancien drapeau « article expédié mais NO_RESTOCK » (stock_manuel de L1) n'existe plus : un NO_RESTOCK ne produit ni mouvement ni alerte.
     *
     * Un seul produit non remettable automatiquement (lot, kit, excédent introuvable, avoir brouillon sous `STOCK_CALCULATE_ON_BILL`)
     * rend TOUT le remboursement `manual` : aucun mouvement du tout (un mouvement partiel avec `stock_manuel` ferait compter deux
     * fois par la régularisation à la main).
     *
     * @param  Commande $order    Commande locale
     * @param  array    $plan     Plan de l'avoir (planCreditNote)
     * @param  int      $orderId  Commande
     * @param  bool     $validated L'avoir est validé
     * @return array{error:?string, status:string, reason:string, moves:array<int,array{product:int,warehouse:int,qty:float}>, logs:array}
     */
    private function planRestock($order, array $plan, $orderId, $validated)
    {
        $result = array('error' => null, 'status' => self::STOCK_NONE, 'reason' => '', 'moves' => array(), 'logs' => array(), 'products' => array());
        $restock = isset($plan['restock_by_product']) && is_array($plan['restock_by_product']) ? $plan['restock_by_product'] : array();
        if (empty($restock) || !$this->isStockModuleEnabled()) {
            return $result;
        }
        $productIds = array_map('intval', array_keys($restock));

        // Quantités remboursées PAR PRODUIT : avoirs précédents du registre + celui-ci (pas encore au registre), tous types confondus
        $prior = $this->loadPriorRefundedByProduct($orderId);
        if ($prior === null) {
            $result['error'] = 'lecture des avoirs précédents impossible';
            return $result;
        }
        $thisRefund = array();
        foreach ($plan['lines'] as $planLine) {
            $productId = (int) $planLine['fk_product'];
            if ($productId > 0 && $productId !== doli2shopNormalizeOptionalId($this->settings['shipping_product_id']) && (int) $planLine['product_type'] === 0) {
                $thisRefund[$productId] = (isset($thisRefund[$productId]) ? $thisRefund[$productId] : 0.0) + (float) $planLine['qty'];
            }
        }
        if (method_exists($order, 'fetch_lines')) {
            $order->fetch_lines();
        }
        $ordered = array();
        foreach ((isset($order->lines) && is_array($order->lines)) ? $order->lines : array() as $line) {
            $productId = (int) (isset($line->fk_product) ? $line->fk_product : 0);
            if ($productId > 0) {
                $ordered[$productId] = (isset($ordered[$productId]) ? $ordered[$productId] : 0.0) + (float) $line->qty;
            }
        }

        $ledger = $this->measureStockLedger($orderId, (int) $plan['source_id'], $productIds);
        if ($ledger === null) {
            $result['error'] = 'lecture des mouvements de stock impossible';
            return $result;
        }

        $eps = self::STOCK_QTY_EPSILON;
        $manualReason = '';
        $manualProducts = array();
        $moves = array();
        $descriptions = array();
        foreach ($productIds as $productId) {
            $outByWarehouse = isset($ledger['out'][$productId]) ? $ledger['out'][$productId] : array();
            $backByWarehouse = isset($ledger['back'][$productId]) ? $ledger['back'][$productId] : array();
            $net = 0.0;
            $positiveNet = 0.0;
            foreach ($outByWarehouse as $entry) {
                $net += $entry['net'];
                $positiveNet += max(0.0, $entry['net']);
            }
            $alreadyRestocked = array_sum($backByWarehouse);
            $available = max(0.0, $net - $alreadyRestocked);
            if ($available <= $eps) {
                continue; // aucun décrément mesuré (règle absente, entrepôt 0 à la validation...) ou déjà tout remis
            }
            $refundedTotal = (isset($prior['qty'][$productId]) ? $prior['qty'][$productId] : 0.0) + (isset($thisRefund[$productId]) ? $thisRefund[$productId] : 0.0);
            $qtyReturn = min((float) $restock[$productId]['ret'], $available);
            $qtyCancel = 0.0;
            if ((float) $restock[$productId]['can'] > $eps && isset($ordered[$productId])) {
                $excess = max(0.0, $net - ($ordered[$productId] - $refundedTotal));
                if ($excess > $positiveNet + $eps) {
                    $manualReason = ($manualReason === '') ? 'ledger_short' : $manualReason; // excédent introuvable dans les mouvements
                    $manualProducts[] = $productId;
                    continue;
                }
                $qtyCancel = min((float) $restock[$productId]['can'], max(0.0, $excess - $alreadyRestocked - $qtyReturn), $available - $qtyReturn);
            }
            $qty = round(max(0.0, $qtyReturn) + max(0.0, $qtyCancel), 8);
            if ($qty <= $eps) {
                continue;
            }

            $guard = $this->restockGuardReason($productId);
            if ($guard !== '') {
                $manualReason = ($manualReason === '' || $manualReason === 'ledger_short') ? $guard : $manualReason;
                $manualProducts[] = $productId;
                continue;
            }

            // Entrepôts d'origine : capacité = décrément net de l'entrepôt moins ce qui y a déjà été remis ; du plus récent au plus ancien
            $capacitiesByLastMovement = array();
            foreach ($outByWarehouse as $warehouseId => $entry) {
                $capacity = max(0.0, $entry['net'] - (isset($backByWarehouse[$warehouseId]) ? $backByWarehouse[$warehouseId] : 0.0));
                if ($capacity > $eps) {
                    $capacitiesByLastMovement[$entry['last']] = array('warehouse' => (int) $warehouseId, 'capacity' => $capacity);
                }
            }
            krsort($capacitiesByLastMovement); // rowid du dernier mouvement sortant, décroissant (unique par mouvement) : du plus récent au plus ancien
            $capacities = array_values($capacitiesByLastMovement);
            $remaining = $qty;
            foreach ($capacities as $capacity) {
                if ($remaining <= $eps) {
                    break;
                }
                $take = min($remaining, $capacity['capacity']);
                $moves[] = array('product' => $productId, 'warehouse' => $capacity['warehouse'], 'qty' => round($take, 8));
                $remaining -= $take;
            }
            if ($remaining > $eps) {
                $manualReason = ($manualReason === '') ? 'ledger_short' : $manualReason; // jamais de reliquat arbitraire
                $manualProducts[] = $productId;
                continue;
            }
            $descriptions[] = 'product #' . $productId . ' x' . $qty;
        }

        if ($manualReason === '' && !empty($moves) && !$validated && getDolGlobalString('STOCK_CALCULATE_ON_BILL')) {
            // La validation MANUELLE ultérieure de l'avoir (l'interface demande un entrepôt) passerait un second mouvement natif
            $manualReason = 'avoir_brouillon_on_bill';
        }
        if ($manualReason !== '') {
            $result['status'] = self::STOCK_MANUAL;
            $result['reason'] = $manualReason;
            $result['products'] = empty($manualProducts) ? array_map('intval', array_unique(array_column($moves, 'product'))) : array_values(array_unique($manualProducts));
            return $result; // aucun mouvement
        }
        if (!empty($moves)) {
            $result['status'] = self::STOCK_RESTOCKED;
            $result['moves'] = $moves;
        }
        return $result;
    }

    /**
     * Passe les mouvements ENTRANTS du plan et pose `stock_status` / `stock_reason` (UPDATE APRÈS le retour de `reception()`), dans la
     * transaction de l'appelant : un retour < 0 est un échec (l'appelant annule tout). Retour 0 = rien fait (produit sans gestion de
     * stock, service, noyau de kit) : ni erreur ni mouvement attendu. Jamais deux fois pour un remboursement (contrôle sur
     * `inventorycode`).
     *
     * @param  array  $restockPlan   Plan (planRestock)
     * @param  string $refundId      Remboursement
     * @param  int    $orderId       Commande
     * @param  int    $registryRowId Ligne du registre (origine du mouvement)
     * @param  string $creditNoteRef Référence de l'avoir (libellé)
     * @param  User   $user          Utilisateur
     * @param  array  $logs          Journal différé (écrit par l'appelant APRÈS le commit) : [résultat ActionLogger|null, message, niveau, message d'action]
     * @return array{error:?string}
     */
    private function applyRestock(array $restockPlan, $refundId, $orderId, $registryRowId, $creditNoteRef, $user, array &$logs)
    {
        $prefix = "ShopifyRefundService::createCreditNote - refund " . $refundId . " order #" . $orderId . ": ";
        $status = $restockPlan['status'];
        $reason = $restockPlan['reason'];
        $inventoryCode = self::STOCK_INVENTORY_PREFIX . $refundId;

        if ($status === self::STOCK_RESTOCKED) {
            // Contrôle défensif : des mouvements de CE remboursement existent déjà (ligne de registre perdue, reprise) = aucun nouveau
            $existing = $this->countRefundStockMovements($inventoryCode);
            if ($existing === null) {
                return array('error' => 'lecture des mouvements existants impossible');
            }
            if ($existing > 0) {
                $logs[] = array(null, $prefix . "stock movements " . $inventoryCode . " already exist (" . $existing . "): no new movement", LOG_WARNING, '');
                $moves = array();
            } else {
                $moves = $restockPlan['moves'];
            }
            $created = 0;
            foreach ($moves as $move) {
                $movement = $this->createStockMovement();
                $movement->setOrigin(self::STOCK_ORIGIN_TYPE, (int) $registryRowId);
                $label = self::STOCK_MOVEMENT_LABEL . $refundId . ' (credit note ' . $creditNoteRef . ')';
                $returned = (int) $movement->reception($user, (int) $move['product'], (int) $move['warehouse'], $move['qty'], 0, $label, '', '', '', '', 0, $inventoryCode);
                if ($returned < 0) {
                    $why = !empty($movement->error) ? (string) $movement->error : (!empty($movement->errors) && is_array($movement->errors) ? implode('; ', $movement->errors) : 'unknown error');
                    return array('error' => 'reception(product #' . $move['product'] . ', warehouse #' . $move['warehouse'] . ') returned ' . $returned . ': ' . $why);
                }
                if ($returned > 0) {
                    $created++;
                } else {
                    // Retour 0 : produit sans gestion de stock, service ou noyau de kit : ni erreur ni mouvement, mais tracé par produit
                    $logs[] = array(null, $prefix . "reception() did nothing for product #" . (int) $move['product'] . " (warehouse #" . (int) $move['warehouse'] . "): not stock-managed, service or kit core", LOG_INFO, '');
                }
            }
            if ($created === 0 && $existing === 0) {
                $status = self::STOCK_NONE; // le cœur n'a rien fait (retour 0) : jamais `restocked`
            }
            if ($created > 0) {
                $logs[] = array(ActionLogger::RESULT_SUCCESS, $prefix . $created . " stock movement(s) IN (" . $inventoryCode . ")", LOG_INFO,
                    'Remboursement Shopify ' . $refundId . ' : ' . $created . ' mouvement(s) de retour en stock');
            }
        } elseif ($status === self::STOCK_MANUAL) {
            $productList = empty($restockPlan['products']) ? '' : ' produit(s) #' . implode(', #', array_map('intval', $restockPlan['products']));
            $logs[] = array(ActionLogger::RESULT_SKIPPED, $prefix . "refunded item(s) not restocked automatically [" . $reason . "]" . $productList . ": stock to regularize by hand", LOG_WARNING,
                'Remboursement Shopify ' . $refundId . ' : retour en stock à régulariser à la main (' . $reason . ')' . $productList);
        }

        if (!$this->updateRegistryStock($registryRowId, $status, $status === self::STOCK_MANUAL ? $reason : '')) {
            return array('error' => 'registry stock update failed: ' . $this->db->lasterror());
        }
        return array('error' => null);
    }

    /**
     * @param  string $inventoryCode `D2S-RF-<id>`
     * @return int|null Nombre de mouvements portant ce code (entrepôts de l'entité) ; null si la lecture échoue
     */
    private function countRefundStockMovements($inventoryCode)
    {
        $sql = "SELECT COUNT(*) AS nb FROM " . MAIN_DB_PREFIX . "stock_mouvement m"
            . " WHERE m.inventorycode = '" . $this->db->escape($inventoryCode) . "'"
            . " AND m.origintype = '" . self::STOCK_ORIGIN_TYPE . "'"
            . " AND m.fk_entrepot IN (SELECT w.rowid FROM " . MAIN_DB_PREFIX . "entrepot w WHERE w.entity = " . $this->entity . ")";
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("ShopifyRefundService::countRefundStockMovements - SQL error: " . $this->db->lasterror(), LOG_ERR);
            return null;
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return ($obj && isset($obj->nb)) ? (int) $obj->nb : 0;
    }

    // =========================================================================
    // Lectures SQL
    // =========================================================================

    /**
     * Factures liées à la commande par `element_element` : validées (`fk_statut` 1 ou 2) et autres.
     *
     * @param  int $orderId Commande
     * @return array{validated:int[], draft_or_other:int}|null
     */
    private function findSourceInvoices($orderId)
    {
        $sql = "SELECT f.rowid, f.fk_statut FROM " . MAIN_DB_PREFIX . "element_element ee"
            . " INNER JOIN " . MAIN_DB_PREFIX . "facture f ON f.rowid = ee.fk_target"
            . " WHERE ee.sourcetype = 'commande' AND ee.fk_source = " . ((int) $orderId)
            . " AND ee.targettype = 'facture'"
            . " AND f.entity = " . $this->entity
            . " AND f.type <> " . ((int) Facture::TYPE_CREDIT_NOTE);
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("ShopifyRefundService::findSourceInvoices - SQL error: " . $this->db->lasterror(), LOG_ERR);
            return null;
        }
        $result = array('validated' => array(), 'draft_or_other' => 0);
        $num = (int) $this->db->num_rows($resql);
        for ($i = 0; $i < $num; $i++) {
            $obj = $this->db->fetch_object($resql);
            if (!$obj) {
                break;
            }
            if ((int) $obj->fk_statut === 1 || (int) $obj->fk_statut === 2) {
                $result['validated'][] = (int) $obj->rowid;
            } else {
                $result['draft_or_other']++;
            }
        }
        $this->db->free($resql);
        return $result;
    }

    /**
     * @param  int $invoiceId Facture d'origine
     * @return array<int,array>|null Lignes (ordre de rang) ; null si la lecture échoue
     */
    private function loadInvoiceLines($invoiceId)
    {
        $sql = "SELECT rowid, fk_product, product_type, qty, tva_tx, localtax1_tx, localtax2_tx, total_ht, total_ttc,"
            . " description, label, info_bits, fk_code_ventilation, fk_unit, special_code, vat_src_code"
            . " FROM " . MAIN_DB_PREFIX . "facturedet"
            . " WHERE fk_facture = " . ((int) $invoiceId)
            . " ORDER BY rang, rowid";
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("ShopifyRefundService::loadInvoiceLines - SQL error: " . $this->db->lasterror(), LOG_ERR);
            return null;
        }
        $lines = array();
        $num = (int) $this->db->num_rows($resql);
        for ($i = 0; $i < $num; $i++) {
            $obj = $this->db->fetch_object($resql);
            if (!$obj) {
                break;
            }
            if ((int) $obj->special_code === 3) {
                continue; // ligne de commentaire
            }
            $lines[] = array(
                'rowid' => (int) $obj->rowid,
                'fk_product' => $obj->fk_product === null ? 0 : (int) $obj->fk_product,
                'product_type' => $obj->product_type === null ? null : (int) $obj->product_type,
                'qty' => (float) $obj->qty,
                'tva_tx' => $obj->tva_tx === null ? null : (float) $obj->tva_tx,
                'vat_src_code' => isset($obj->vat_src_code) ? (string) $obj->vat_src_code : '',
                'localtax1_tx' => $obj->localtax1_tx === null ? 0 : (float) $obj->localtax1_tx,
                'localtax2_tx' => $obj->localtax2_tx === null ? 0 : (float) $obj->localtax2_tx,
                'total_ht' => (float) $obj->total_ht,
                'total_ttc' => (float) $obj->total_ttc,
                'description' => isset($obj->description) ? (string) $obj->description : '',
                'label' => isset($obj->label) ? (string) $obj->label : '',
                'info_bits' => isset($obj->info_bits) ? (int) $obj->info_bits : 0,
                'fk_code_ventilation' => isset($obj->fk_code_ventilation) ? (int) $obj->fk_code_ventilation : 0,
                'fk_unit' => isset($obj->fk_unit) && $obj->fk_unit !== null ? $obj->fk_unit : null,
            );
        }
        $this->db->free($resql);
        return $lines;
    }

    /**
     * Quantités et montants DÉJÀ remboursés par produit : avoirs listés dans le registre UNIQUEMENT (un avoir manuel ne
     * compte jamais).
     *
     * @param  int $orderId Commande
     * @return array{qty:array<int,float>, ht:array<int,float>, ttc:array<int,float>}|null
     */
    private function loadPriorRefundedByProduct($orderId)
    {
        $sql = "SELECT fd.fk_product, SUM(fd.qty) AS qty, SUM(ABS(fd.total_ht)) AS ht, SUM(ABS(fd.total_ttc)) AS ttc"
            . " FROM " . MAIN_DB_PREFIX . "doli2shop_refunds r"
            . " INNER JOIN " . MAIN_DB_PREFIX . "facturedet fd ON fd.fk_facture = r.fk_facture_avoir"
            . " WHERE r.entity = " . $this->entity . " AND r.fk_commande = " . ((int) $orderId)
            . " AND r.fk_facture_avoir > 0 AND fd.fk_product > 0"
            . " GROUP BY fd.fk_product";
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("ShopifyRefundService::loadPriorRefundedByProduct - SQL error: " . $this->db->lasterror(), LOG_ERR);
            return null;
        }
        $result = array('qty' => array(), 'ht' => array(), 'ttc' => array());
        $num = (int) $this->db->num_rows($resql);
        for ($i = 0; $i < $num; $i++) {
            $obj = $this->db->fetch_object($resql);
            if (!$obj) {
                break;
            }
            $result['qty'][(int) $obj->fk_product] = (float) $obj->qty;
            $result['ht'][(int) $obj->fk_product] = (float) $obj->ht;
            $result['ttc'][(int) $obj->fk_product] = (float) $obj->ttc;
        }
        $this->db->free($resql);
        return $result;
    }

    /**
     * @param  int $invoiceId Facture
     * @return bool La facture porte au moins un paiement
     */
    private function invoiceHasPayment($invoiceId)
    {
        $resql = $this->db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "paiement_facture WHERE fk_facture = " . ((int) $invoiceId) . " LIMIT 1");
        $has = ($resql && $this->db->fetch_object($resql));
        if ($resql) {
            $this->db->free($resql);
        }
        return (bool) $has;
    }

    /**
     * @param  array $read Relecture
     * @return bool Shopify confirme le paiement de la commande (statut financier relu)
     */
    private function orderStateConfirmsPayment(array $read)
    {
        $status = isset($read['order']['financial_status']) ? $read['order']['financial_status'] : '';
        return in_array($status, self::PAYMENT_CONFIRMING_STATUSES, true);
    }

    /**
     * Produits Dolibarr candidats pour une ligne remboursée : mapping variant -> produit -> SKU, puis référence = SKU
     * (même ordre de repli que l'import, qui essaie d'abord la référence).
     *
     * @param  array $refundLine Ligne relue
     * @return int[]
     */
    private function resolveProductCandidates(array $refundLine)
    {
        $candidates = array();
        if ($this->orderManager !== null && method_exists($this->orderManager, 'findDolibarrProductFromShopifyIds')) {
            $mapped = (int) $this->orderManager->findDolibarrProductFromShopifyIds($refundLine['variant_id'], $refundLine['product_id'], $refundLine['sku']);
            if ($mapped > 0) {
                $candidates[] = $mapped;
            }
        }
        if ($refundLine['sku'] !== '') {
            $resql = $this->db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "product WHERE ref = '" . $this->db->escape($refundLine['sku']) . "'"
                . " AND entity IN (" . getEntity('product') . ")");
            if ($resql) {
                $num = (int) $this->db->num_rows($resql);
                for ($i = 0; $i < $num; $i++) {
                    $obj = $this->db->fetch_object($resql);
                    if (!$obj) {
                        break;
                    }
                    $candidates[] = (int) $obj->rowid;
                }
                $this->db->free($resql);
            }
        }
        return array_values(array_unique($candidates));
    }

    // =========================================================================
    // Journal différé
    // =========================================================================

    /**
     * @param  string $message Message
     * @param  int    $level   Niveau
     * @return void
     */
    private function defer($message, $level)
    {
        $this->deferredLogs[] = array($message, $level);
    }

    /**
     * @param  string $result     Résultat ActionLogger
     * @param  string $objectType Type d'objet
     * @param  int    $objectId   Identifiant
     * @param  string $message    Message
     * @return void
     */
    private function deferAction($result, $objectType, $objectId, $message)
    {
        $this->deferredActions[] = array($result, $objectType, (int) $objectId, $message);
    }

    /**
     * Écrit le journal et le journal d'actions, APRÈS le commit ou le rollback de la transaction.
     *
     * @param  int $orderId Commande
     * @return void
     */
    private function flushDeferred($orderId)
    {
        foreach ($this->deferredLogs as $entry) {
            $this->log($entry[0], $entry[1]);
        }
        foreach ($this->deferredActions as $entry) {
            ActionLogger::log($this->db, $this->entity, 'refund_credit_note', $entry[1], $entry[2], $entry[0], $entry[3], $this->storeId > 0 ? $this->storeId : null);
        }
        $this->deferredLogs = array();
        $this->deferredActions = array();
    }

    /**
     * @param  object $facture Facture
     * @return string
     */
    private function factureError($facture)
    {
        $error = !empty($facture->error) ? (string) $facture->error : '';
        if ($error === '' && !empty($facture->errors) && is_array($facture->errors)) {
            $error = implode('; ', $facture->errors);
        }
        return $error !== '' ? $error : 'unknown error';
    }
}
