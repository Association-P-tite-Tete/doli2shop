<?php
/**
 * @file        webhooks/handlers/OrderWebhookHandler.php
 * @brief       Handler for Shopify order webhooks (orders/create, updated, cancelled, fulfilled, paid, partially_fulfilled, refunds/create)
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
require_once dirname(__FILE__) . '/../../class/expeditionadoption.class.php'; // 2.6.5 : marqueur de fulfillment délimité, notes de l'expédition reprise
dol_include_once('/doli2shop/class/shopifyordermanager.class.php');
dol_include_once('/doli2shop/class/shopifyfulfillmentmanager.class.php');
require_once dirname(__FILE__) . '/../../class/webhookstateverifier.class.php'; // 2.6.3 : relecture de l'état chez Shopify avant écriture
require_once dirname(__FILE__) . '/../../class/shopifyrefundservice.class.php'; // 2.6.3 : remboursements (avoir, paiement négatif)
dol_include_once('/commande/class/commande.class.php');
dol_include_once('/compta/facture/class/facture.class.php'); // v2.2.0: Story 2.4 — Détection factures liées lors annulation

// Include compatibility functions for older Dolibarr versions
require_once dirname(__FILE__) . '/../../lib/compatibility.lib.php';
require_once dirname(__FILE__) . '/../../lib/doli2shop.lib.php';

/**
 * Class OrderWebhookHandler
 * Gère les webhooks Shopify liés aux commandes
 */
class OrderWebhookHandler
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
     * 68-14a (2.6.3) : vrai si le dernier échec est DÉTERMINISTE (objet introuvable chez Shopify) : rejouer ne
     * changera rien, WebhookManager::processEvent() le met en dead-letter immédiatement. Remis à false par resetContext().
     *
     * @var bool
     */
    public $lastErrorDeterministic = false;

    /** Code d'échec : l'utilisateur de traitement des webhooks est inutilisable (aucune tentative consommée). */
    const ERROR_CODE_TECHNICAL_USER = 'technical_user';

    /**
     * Au-delà de ce nombre de jours, une commande « introuvable » n'est PAS classée déterministe : sans le scope
     * `read_all_orders`, Shopify ne rend que les 60 derniers jours (comportement de `order(id:)` au-delà non vérifié
     * hors ligne : dans le doute, transitoire). Marge de 5 jours sous les 60.
     */
    const OLD_ORDER_DAYS_NOT_FOUND_UNCERTAIN = 55;

    /**
     * 68-14a : code d'échec posé par le handler (ERROR_CODE_*), null si aucun. Remis à null par resetContext().
     *
     * @var string|null
     */
    public $lastErrorCode = null;

    /**
     * 2.6.3 (webhooks relus avant écriture) : raison d'un événement acquitté mais NON appliqué qui doit rester visible
     * dans `last_error` de l'événement (aujourd'hui : scope `read_all_orders` manquant pour une commande ancienne).
     * Remis à null par resetContext() ; WebhookManager::processEvent() la recopie.
     *
     * @var string|null
     */
    public $lastSkipMessage = null;

    /** Statuts financiers relus qui confirment un paiement : le MÊME ensemble que ShopifyOrderManager::catchUpInvoiceAndPayment(). */
    const PAYMENT_CONFIRMING_STATUSES = array('PAID', 'PARTIALLY_REFUNDED', 'REFUNDED');

    /** Au-delà, sans le scope `read_all_orders`, Shopify ne rend plus la commande : un « introuvable » n'est alors pas une preuve. */
    const OLD_ORDER_DAYS_SCOPE_REQUIRED = 60;

    /** Raison consignée dans `last_error` quand une commande ancienne ne peut pas être relue faute de scope. */
    const SKIP_MESSAGE_SCOPE_MISSING = 'scope read_all_orders manquant : commande de plus de 60 jours non relisible, événement non appliqué';

    /** @var object|null Boutique courante résolue par processEvent (Epic 47-4) */
    private $currentStore = null;

    /**
     * 2.6.3 : relecture FORCÉE. Drapeau EXPLICITE posé par l'appelant (jamais déduit du corps, ni du topic, qui ne sont
     * pas signés) : le corps réel est inconnu (réduit à `{id}`), le handler réconcilie l'état relu avec l'état local.
     * Utilisé par la reprise des événements trop gros (story webhooks-413-trop-gros-reprise).
     *
     * @var bool
     */
    private $forceReadback = false;

    /** @var WebhookStateVerifier|null Relecture de l'événement en cours (une seule par événement : mémoire des scopes) */
    private $stateVerifier = null;

    /**
     * Remboursements (2.6.3) : DERNIÈRE tentative autorisée de l'événement (drapeau posé par WebhookManager, jamais déduit
     * du corps). Une relecture des remboursements en erreur ne bloque alors plus l'expédition (journal WARNING) : le cron
     * de rattrapage créera l'avoir avec `stock_manuel`. Remis à false par resetContext().
     *
     * @var bool
     */
    private $lastAttempt = false;

    /**
     * Remboursements (2.6.3) : résultat `ok` de readOrderRefunds() pour l'événement en cours (UNE relecture : état de la
     * commande + remboursements). Remis à null par resetContext().
     *
     * @var array{data:?array, outcome:?int}|null
     */
    private $refundReadCache = null;

    /** @var array{data:?array, outcome:?int}|null État de commande issu de la relecture des remboursements (réutilisé par readOrderState) */
    private $orderStateFromRefundRead = null;

    /**
     * Relecture FORCÉE seulement : résultats `ok` de readOrderState() / readOrderFulfillments() déjà obtenus pour
     * l'événement en cours. La réconciliation enchaîne plusieurs étapes (annulation, paiement, expéditions, note/tags)
     * qui lisent le MÊME état : un seul appel API par nature de lecture, jamais de lecture périmée d'une étape à l'autre
     * (l'événement dure quelques secondes). Remis à vide par resetContext().
     *
     * @var array{state:?array,fulfillments:?array}
     */
    private $forcedReadCache = array('state' => null, 'fulfillments' => null);

    /**
     * Vrai dès qu'un point d'écriture a réellement écrit dans Dolibarr pendant l'événement (commande créée, annulation,
     * paiement, expédition, note ou tags mis à jour). Sert UNIQUEMENT à qualifier l'événement réconcilié (`success` ou
     * `skipped`) : jamais une condition d'écriture. Remis à false par resetContext().
     *
     * @var bool
     */
    private $wroteDuringEvent = false;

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
        $this->lastErrorCode = null;
        $this->lastSkipMessage = null;
        $this->errors = array();
        $this->currentStore = null;
        $this->forceReadback = false;
        $this->stateVerifier = null;
        $this->forcedReadCache = array('state' => null, 'fulfillments' => null);
        $this->wroteDuringEvent = false;
        $this->lastAttempt = false;
        $this->refundReadCache = null;
        $this->orderStateFromRefundRead = null;
    }

    /**
     * Factory protégée SyncFlowPolicy (mockable en test unitaire — Story 53-3, pattern
     * createSyncUtils() de api_doli2shop.class.php:335).
     *
     * @return SyncFlowPolicy
     */
    protected function createSyncFlowPolicy()
    {
        return new SyncFlowPolicy($this->db);
    }

    /**
     * Boutique courante pour les réglages par boutique : [rowid, boutique par défaut ?] (rowid 0 = chemin historique).
     *
     * @return array{0:int,1:bool}
     * @since  2.6.14
     */
    private function currentStoreScope(): array
    {
        $storeId = (int) ($this->currentStore->rowid ?? 0);
        $isDefault = ($storeId <= 0) || !empty($this->currentStore->is_default);
        return array($storeId, $isDefault);
    }

    /**
     * Réglages par boutique (fabrique protégée, surchargeable en test).
     *
     * @return StoreSettings
     * @since  2.6.14
     */
    protected function createStoreSettings()
    {
        require_once dirname(__FILE__) . '/../../class/storesettings.class.php';
        return new StoreSettings($this->db);
    }

    /**
     * Tags d'exclusion des commandes de la boutique courante (2.6.14, D6 : secondaire sans repli global).
     *
     * @return string[]
     * @since  2.6.14
     */
    private function getCurrentStoreOrderExcludedTags(): array
    {
        list($storeId, $isDefault) = $this->currentStoreScope();
        return doli2shopGetOrderExcludedTags(($storeId > 0 && !$isDefault) ? $this->createStoreSettings() : null, $storeId, $isDefault);
    }

    /**
     * Recopie des tags Shopify en note privée activée pour la boutique courante (2.6.14, AC24) ?
     *
     * @return bool
     * @since  2.6.14
     */
    private function isOrderTagsToPrivateNoteEnabled(): bool
    {
        list($storeId, $isDefault) = $this->currentStoreScope();
        return doli2shopOrderTagsToPrivateNoteEnabled(($storeId > 0 && !$isDefault) ? $this->createStoreSettings() : null, $storeId, $isDefault);
    }

    /**
     * Factory protégée ShopifyOrderManager (mockable en test unitaire — même motif que
     * createSyncFlowPolicy() ci-dessus, cf. ShopifyTriggerManager::createSyncFlowPolicy() et
     * OrderSyncToShopify::createSyncFlowPolicy()).
     *
     * Story reglage-commandes-non-payees-ignore-par-les-webhooks (HIGH n°1, Code Review) : avant ce
     * seam, `new ShopifyOrderManager(...)` était câblé en dur à chaque site d'appel — un test qui
     * voulait exercer réellement handleOrderCreate() déclenchait un fetch GraphQL réseau. Toutes les
     * instanciations de ce fichier passent désormais par cette factory unique.
     *
     * @return ShopifyOrderManager
     */
    protected function createOrderManager()
    {
        // Epic 47-4 : instancier avec la boutique résolue ($this->currentStore = null en rétrocompat)
        try {
            return $this->instantiateOrderManager();
        } catch (Doli2ShopTechnicalUserUnavailableException $e) {
            // 68-14a : code explicite (plus de détection par sous-chaîne du message côté WebhookManager).
            $this->lastErrorCode = self::ERROR_CODE_TECHNICAL_USER;
            throw $e;
        }
    }

    /**
     * Construction réelle du gestionnaire de commandes (seam de test : un test y fait lever l'exception du compte technique).
     *
     * @return ShopifyOrderManager
     * @throws Exception Doli2ShopTechnicalUserUnavailableException si l'utilisateur de traitement est inutilisable
     */
    protected function instantiateOrderManager()
    {
        return new ShopifyOrderManager($this->db, null, $this->currentStore);
    }

    /**
     * Fabrique protégée de la relecture (seam de test, même motif que createOrderManager()). Reçoit la boutique ROUTÉE :
     * la relecture se fait avec SON jeton, jamais celui d'une autre boutique (`null` = chemin historique, constantes).
     *
     * @param  object|null $store Boutique routée
     * @return WebhookStateVerifier
     */
    protected function createStateVerifier($store)
    {
        return new WebhookStateVerifier($this->db, $store);
    }

    /**
     * Relecture de l'événement en cours (créée à la première demande, avec la boutique routée).
     *
     * @return WebhookStateVerifier
     */
    private function getStateVerifier()
    {
        if ($this->stateVerifier === null) {
            $this->stateVerifier = $this->createStateVerifier($this->currentStore);
        }
        return $this->stateVerifier;
    }

    /**
     * 68-14a : la commande a-t-elle plus de OLD_ORDER_DAYS_NOT_FOUND_UNCERTAIN jours d'après le payload ?
     *
     * @param  array $data Payload du webhook
     * @return bool
     */
    public static function isOrderOlderThanUncertainWindow($data)
    {
        $createdAt = (is_array($data) && isset($data['created_at']) && is_string($data['created_at'])) ? strtotime($data['created_at']) : false;
        if ($createdAt === false) {
            return false;
        }
        return (time() - $createdAt) > (self::OLD_ORDER_DAYS_NOT_FOUND_UNCERTAIN * 86400);
    }

    /**
     * Résout le flux SyncFlowPolicy correspondant à un topic webhook order (Story 53-3, site 1a).
     * Mapping sur les 6 topics réellement routés par le switch de handleWebhook() : orders/create
     * et orders/paid partagent le flux order_create ; orders/updated, orders/cancelled,
     * orders/fulfilled et orders/partially_fulfilled partagent order_status. Un topic non listé
     * (jamais atteint par le switch en pratique) retombe sur order_status par défaut, avec log —
     * comportement conservé de l'ancienne garde unique.
     *
     * @param  string $topic Topic webhook Shopify reçu
     * @return string        Identifiant de flux SyncFlowPolicy::FLOW_*
     */
    private function resolveOrderFlowForTopic($topic)
    {
        switch ($topic) {
            case 'orders/create':
            case 'orders/paid':
                return SyncFlowPolicy::FLOW_ORDER_CREATE;

            case 'orders/updated':
            case 'orders/cancelled':
            case 'orders/fulfilled':
            case 'orders/partially_fulfilled':
            case 'refunds/create':
                return SyncFlowPolicy::FLOW_ORDER_STATUS;

            default:
                $this->log("resolveOrderFlowForTopic - Topic order non reconnu: " . doli2shopNeutralizeForLog($topic)
                    . ", repli sur le flux order_status", LOG_WARNING);
                return SyncFlowPolicy::FLOW_ORDER_STATUS;
        }
    }

    /**
     * Handle an order webhook event
     *
     * @param string      $topic Webhook topic
     * @param array       $data  Decoded JSON payload
     * @param object|null $store Boutique résolue par StoreService::resolveStoreForWebhook() (null = chemin historique entité/constantes)
     * @param bool        $forceReadback Relecture FORCÉE (2.6.3) : drapeau explicite de l'appelant, jamais déduit du corps ;
     *                                   le corps est alors réduit à `{id}` et le sujet n'a aucune autorité (cf. needsReadback())
     * @param bool        $lastAttempt   DERNIÈRE tentative autorisée de l'événement (2.6.3, remboursements) : drapeau explicite de
     *                                   WebhookManager ; une relecture des remboursements en erreur ne bloque plus l'expédition
     * @return int >0 if OK, <0 if KO
     */
    public function handleWebhook($topic, $data, $store = null, $forceReadback = false, $lastAttempt = false)
    {
        global $conf;

        $this->resetContext();
        // Epic 47-4 : stocker la boutique résolue pour propagation aux sous-méthodes
        $this->currentStore = $store;
        $this->forceReadback = ($forceReadback === true);
        $this->lastAttempt = ($lastAttempt === true);

        // `refunds/create` : l'`id` du corps est un identifiant de REMBOURSEMENT, la commande est `order_id`
        if ($topic === 'refunds/create') {
            $shopifyOrderId = (is_array($data) && isset($data['order_id']) && is_scalar($data['order_id'])) ? $data['order_id'] : '';
            $this->log("handleWebhook - topic=" . doli2shopNeutralizeForLog($topic)
                . " shopifyOrderId=" . doli2shopNeutralizeForLog($shopifyOrderId, 30), LOG_INFO);
        } else {
            $shopifyOrderId = isset($data['id']) ? $data['id'] : '';
            $orderName = isset($data['name']) ? $data['name'] : '';

            $this->log("handleWebhook - topic=" . doli2shopNeutralizeForLog($topic)
                . " shopifyOrderId=" . $shopifyOrderId
                . " name=" . $orderName, LOG_INFO);

            // Log détaillé de la commande
            $this->logOrderDetails($data);
        }

        // Story 53-3 : la garde consulte désormais SyncFlowPolicy (flux dérivé du topic, avec la
        // boutique quand elle est connue) au lieu de la garde globale SyncUtils. Sans override
        // SYNC_FLOW_* ni per-store, la dérivation legacy reproduit exactement l'ancien comportement.
        $orderFlowId = $this->resolveOrderFlowForTopic($topic);
        $storeIdForGate = (int) ($this->currentStore->rowid ?? 0);
        if (!$this->createSyncFlowPolicy()->isAllowed($orderFlowId, 'shopify_to_dolibarr', $storeIdForGate)) {
            $this->log("handleWebhook - Order sync from Shopify is disabled for flow=" . $orderFlowId
                . " (topic=" . doli2shopNeutralizeForLog($topic) . ", storeId=" . $storeIdForGate . "), skipping", LOG_INFO);
            $this->lastActionResult = 'skipped';
            return 1;
        }

        // Anti-boucle : éviter de re-traiter un événement déclenché par Dolibarr
        // Flag PROCESSING_WEBHOOK : posé par ce handler (protection inbound → trigger → outbound)
        // Flag SYNC_IN_PROGRESS : posé par OrderSyncToShopify (protection outbound → webhook echo)
        if (!empty($conf->global->SHOPIFY_INTEGRATION_PROCESSING_WEBHOOK)
            || !empty($conf->global->SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS)) {
            $this->log("handleWebhook - Already processing or sync in progress, skipping to prevent loop", LOG_DEBUG);
            $this->lastActionResult = 'skipped';
            return 1;
        }

        // Poser le flag anti-boucle
        $conf->global->SHOPIFY_INTEGRATION_PROCESSING_WEBHOOK = 1;

        try {
            if ($this->forceReadback && self::isKnownOrderTopic($topic)) {
                // Relecture FORCÉE (reprise d'un événement trop gros, corps réduit à `{id}`) : le SUJET n'a aucune
                // autorité, l'état relu chez Shopify est réconcilié avec l'état local, quel que soit le sujet.
                $result = $this->handleForcedReconciliation($data, $topic);
            } else {
            switch ($topic) {
                case 'orders/create':
                    $result = $this->handleOrderCreate($data, $topic);
                    break;

                case 'orders/paid':
                    $result = $this->handleOrderPaid($data, $topic);
                    break;

                case 'orders/updated':
                    $result = $this->handleOrderUpdated($data);
                    break;

                case 'orders/cancelled':
                    $result = $this->handleOrderCancelled($data);
                    break;

                case 'orders/fulfilled':
                case 'orders/partially_fulfilled':
                    $result = $this->handleOrderFulfilled($data, $topic);
                    break;

                case 'refunds/create':
                    $result = $this->handleRefundCreated($data);
                    break;

                default:
                    $this->log("handleWebhook - Unknown order topic: " . doli2shopNeutralizeForLog($topic), LOG_WARNING);
                    $result = -1;
                    break;
            }
            }
        } catch (\Throwable $e) {
            $this->errors[] = $e->getMessage();
            $this->log("handleWebhook - " . get_class($e) . ": " . $e->getMessage(), LOG_ERR);
            $result = -1;
        } finally {
            // Toujours retirer le flag anti-boucle (jamais orphelin)
            unset($conf->global->SHOPIFY_INTEGRATION_PROCESSING_WEBHOOK);
        }

        return $result;
    }

    /**
     * Les six sujets de commande routés par handleWebhook().
     *
     * @param  mixed $topic Sujet reçu
     * @return bool
     */
    private static function isKnownOrderTopic($topic)
    {
        return in_array($topic, array('orders/create', 'orders/paid', 'orders/updated', 'orders/cancelled', 'orders/fulfilled', 'orders/partially_fulfilled'), true);
    }

    /**
     * Réconciliation par ÉTAT, en relecture forcée (story webhooks-413-trop-gros-reprise, décision D6) : le corps est
     * réduit à `{id}`, le sujet n'est pas signé et n'a aucune autorité. Chaque écriture ne vient que de l'état relu :
     * - commande inconnue localement : création (processSingleOrderFromWebhook relit la commande et décide du paiement) ;
     * - commande déjà annulée localement : rien à réconcilier, aucune relecture (`skipped`) ;
     * - sinon, dans l'ordre : annulation (si `cancelledAt` non nul ; la commande annulée arrête la réconciliation),
     *   paiement (si PAID, PARTIALLY_REFUNDED ou REFUNDED), expéditions (non annulées, `isPartial` selon l'état relu), puis
     *   note, tags et suivi.
     * Un `orders/cancelled` rejoué pour une commande non annulée chez Shopify n'annule donc rien. Les mêmes méthodes que
     * le chemin normal sont réutilisées, avec les mêmes points d'écriture neutralisés ; la relecture est mémorisée pour
     * l'événement (un appel par nature de lecture). Tout échec (-1) interrompt l'enchaînement : l'événement est repris
     * en entier (les étapes sont idempotentes).
     *
     * @param  array  $data  Corps réduit à `array('id' => <n>)`
     * @param  string $topic Sujet (non signé : sert seulement à choisir le flux de synchronisation et à la journalisation)
     * @return int >0 si OK, <0 si KO
     */
    private function handleForcedReconciliation($data, $topic)
    {
        $shopifyOrderId = isset($data['id']) ? $data['id'] : '';
        $this->log("handleForcedReconciliation - Oversize event re-read for order " . $shopifyOrderId . " (topic " . doli2shopNeutralizeForLog($topic) . " ignored as an authority)", LOG_INFO);

        $dolibarrOrderId = $this->findDolibarrOrderId($shopifyOrderId);
        if (!$dolibarrOrderId) {
            return $this->handleOrderCreate($data, $topic);
        }

        $this->lastObjectType = 'commande';
        $this->lastObjectId = $dolibarrOrderId;

        $order = new Commande($this->db);
        $orderLoadable = ($order->fetch($dolibarrOrderId) > 0);

        // 2.6.3 (remboursements) : nouvelle étape, AVANT le retour anticipé « déjà annulée » et AVANT `fulfilled`
        if ($orderLoadable) {
            $this->lastActionResult = null;
            $refundOutcome = $this->processRefundsStep('orders/updated', $data, $shopifyOrderId, $dolibarrOrderId);
            if ($refundOutcome !== null) {
                return $refundOutcome;
            }
        }

        if (!$orderLoadable || $order->statut == Commande::STATUS_CANCELED) {
            $this->lastActionResult = $this->wroteDuringEvent ? null : 'skipped';
            $this->log("handleForcedReconciliation - Order ID=" . $dolibarrOrderId . " not loadable or already canceled locally: nothing more to reconcile", LOG_INFO);
            return 1;
        }

        $steps = array('cancelled', 'paid', 'fulfilled', 'updated');
        foreach ($steps as $step) {
            $this->lastActionResult = null;
            switch ($step) {
                case 'cancelled':
                    $stepResult = $this->handleOrderCancelled($data);
                    break;
                case 'paid':
                    $stepResult = $this->handleOrderPaid($data, 'orders/paid');
                    break;
                case 'fulfilled':
                    $stepResult = $this->handleOrderFulfilled($data, 'orders/fulfilled');
                    break;
                default:
                    $stepResult = $this->handleOrderUpdated($data);
                    break;
            }
            if ($stepResult < 0) {
                return $stepResult;
            }

            if ($step === 'cancelled') {
                // Annulée chez Shopify et maintenant localement : plus de paiement, d'expédition ni de note à réconcilier.
                $reloaded = new Commande($this->db);
                if ($reloaded->fetch($dolibarrOrderId) > 0 && $reloaded->statut == Commande::STATUS_CANCELED) {
                    $this->lastActionResult = null;
                    return 1;
                }
            }
        }
        // `success` si au moins une étape a écrit, `skipped` si l'état relu n'a rien demandé d'écrire.
        $this->lastActionResult = $this->wroteDuringEvent ? null : 'skipped';
        return 1;
    }

    /**
     * Log order details for debugging
     *
     * @param array $data Order data
     * @return void
     */
    private function logOrderDetails($data)
    {
        $this->log("  Order name: " . ($data['name'] ?? ''), LOG_INFO);
        $this->log("  Financial status: " . ($data['financial_status'] ?? ''), LOG_INFO);
        $this->log("  Fulfillment status: " . ($data['fulfillment_status'] ?? 'unfulfilled'), LOG_INFO);
        $this->log("  Total price: " . ($data['total_price'] ?? '') . " " . ($data['currency'] ?? ''), LOG_INFO);

        if (isset($data['customer'])) {
            $this->log("  Customer: " . ($data['customer']['email'] ?? 'no email')
                . " (" . ($data['customer']['first_name'] ?? '') . " " . ($data['customer']['last_name'] ?? '') . ")", LOG_INFO);
        }

        $lineItemCount = isset($data['line_items']) ? count($data['line_items']) : 0;
        $this->log("  Line items count: " . $lineItemCount, LOG_INFO);

        if (isset($data['shipping_lines']) && is_array($data['shipping_lines'])) {
            foreach ($data['shipping_lines'] as $shippingLine) {
                $this->log("  Shipping: " . ($shippingLine['title'] ?? '') . " - " . ($shippingLine['price'] ?? ''), LOG_DEBUG);
            }
        }
    }

    /**
     * Handle orders/create event (Story 12.2 — renamed from handleOrderCreateOrPaid)
     *
     * Creates a Dolibarr order + invoice. The payment, if any, is created by
     * processSingleOrderFromWebhook() from the state re-read at Shopify (2.6.3).
     *
     * @param array  $data  Webhook payload data
     * @param string $topic Webhook topic for logging
     * @return int >0 if OK, <0 if KO
     */
    private function handleOrderCreate($data, $topic)
    {
        $shopifyOrderId = $data['id'];

        $this->log("handleOrderCreate - Processing " . doli2shopNeutralizeForLog($topic) . " for order " . $shopifyOrderId
            . " (" . ($data['name'] ?? '') . ")", LOG_INFO);

        try {
            // Epic 47-4 : instancier avec la boutique résolue ($this->currentStore = null en rétrocompat)
            $orderManager = $this->createOrderManager();
            $result = $orderManager->processSingleOrderFromWebhook($shopifyOrderId);

            $this->lastObjectType = 'commande';

            if ($result > 0) {
                $this->wroteDuringEvent = true;
                $this->lastObjectId = $result;
                $this->log("handleOrderCreate - Commande Dolibarr #" . $result
                    . " creee (Shopify #" . $shopifyOrderId . ")", LOG_INFO);

                // 2.6.3 (webhooks relus avant écriture) : le paiement n'est plus décidé ICI sur le `financial_status` du
                // corps (non signé : un corps forgé « paid » créait un paiement sur une commande que Shopify dit non
                // payée). processSingleOrderFromWebhook() relit la commande chez Shopify et crée lui-même le paiement
                // sur la valeur RELUE `displayFinancialStatus` : la branche du handler était redondante pour un webhook
                // légitime, et ne servait qu'au corps forgé. Une commande payée mais dont le paiement a échoué
                // (non bloquant) est reprise par le rattrapage de commandes (catchUpInvoiceAndPayment).
                $this->log("handleOrderCreate - Order #" . $result . " created, payment (if any) decided by the state re-read from Shopify"
                    . " (webhook body not used)", LOG_INFO);

                return 1;
            } elseif ($result === 0) {
                // Story reglage-commandes-non-payees-ignore-par-les-webhooks (AC1/AC3/AC5) :
                // distinguer le refus métier explicite (commande non payée, réglage désactivé) du
                // doublon générique — sans quoi ce refus retombe dans le bucket 'duplicate' et perd
                // sa raison, exactement le refus muet que cette story dénonce.
                if ($orderManager->lastSkipReason === ShopifyOrderManager::SKIP_REASON_ORDER_IMPORT_DISABLED) {
                    // 2.6.3 : gate faisant autorité du gestionnaire (réception des commandes désactivée, p. ex. override
                    // SYNC_FLOW_ORDER_CREATE différent de celui du flux de statut) — refus volontaire, acquitté, ni
                    // doublon ni échec.
                    $this->lastActionResult = 'skipped';
                    $this->log("handleOrderCreate - Order Shopify #" . $shopifyOrderId
                        . " NOT imported: order reception disabled", LOG_INFO);
                } elseif ($orderManager->lastSkipReason === ShopifyOrderManager::SKIP_REASON_EXCLUDED_BY_TAG) {
                    // 2.6.14 (commandes-tag-shopify-exclusion-import, AC6) : tag d'exclusion de la boutique sur la commande
                    // RELUE chez Shopify : acquitté, badge dédié, jamais un échec (16 caractères : tient dans varchar(20)).
                    $this->lastActionResult = 'skipped_excluded';
                    $this->log("handleOrderCreate - Order Shopify #" . $shopifyOrderId
                        . " NOT imported: excluded by tag", LOG_INFO);
                } elseif ($orderManager->lastSkipReason === 'unpaid') {
                    $this->lastActionResult = 'skipped_unpaid';
                    $this->log("handleOrderCreate - Order Shopify #" . $shopifyOrderId
                        . " NOT imported: unpaid and DOLI2SHOP_SYNC_NON_PAID_ORDERS disabled", LOG_INFO);
                } elseif ($orderManager->lastSkipReason === 'unpaid_status_unknown') {
                    // MEDIUM-1 (Code Review) : distinguer, dans la trace ET à l'écran, le refus
                    // franc (commande PENDING/AUTHORIZED/... connue) du cas où displayFinancialStatus
                    // est absent/vide ou d'une valeur Shopify jamais documentée — ce dernier cas
                    // égare le diagnostic support (il ressemble à un refus normal, alors qu'il
                    // signale potentiellement une anomalie côté API Shopify). Le comportement de
                    // refus (fail-closed) est IDENTIQUE dans les deux cas — seule la trace change.
                    $this->lastActionResult = 'skipped_fin_unknown';
                    $this->log("handleOrderCreate - Order Shopify #" . $shopifyOrderId
                        . " NOT imported: displayFinancialStatus indéterminé (absent/vide/valeur inconnue)"
                        . " et DOLI2SHOP_SYNC_NON_PAID_ORDERS désactivé", LOG_WARNING);
                } elseif ($orderManager->lastSkipReason === 'taxes_included_unknown') {
                    // Story prix-de-ligne-toujours-traites-comme-ttc-boutiques-hors-taxes (AC3) :
                    // refus fail-closed distinct — `taxesIncluded` absent/de type invalide dans la
                    // réponse GraphQL Shopify, impossible de déterminer si les montants sont TTC ou
                    // HT. PAS un doublon, PAS un refus financier — badge et libellé dédiés.
                    $this->lastActionResult = 'skipped_taxes_unknown';
                    $this->log("handleOrderCreate - Order Shopify #" . $shopifyOrderId
                        . " NOT imported: taxesIncluded absent ou invalide dans la réponse GraphQL"
                        . " (impossible de déterminer si les prix sont TTC ou HT)", LOG_ERR);
                } else {
                    // Order already exists (duplicate webhook or concurrent processing)
                    $this->lastActionResult = 'duplicate';
                    $this->log("handleOrderCreate - Order already exists for Shopify #" . $shopifyOrderId
                        . " (duplicate webhook)", LOG_INFO);
                }
                // AC5 : acquitté (200) dans les deux cas — un refus volontaire n'est pas un échec,
                // ne doit ni être rejoué en boucle par Shopify, ni finir en file d'échec (dead_letter).
                return 1;
            } else {
                $errorMsg = implode(', ', $orderManager->errors);
                $this->errors[] = !empty($errorMsg) ? $errorMsg : 'Unknown error (no details from order manager)';
                // 68-14a : commande introuvable chez Shopify (réponse GraphQL valide, sans commande) = déterministe.
                // Sauf commande de plus de 55 jours : sans read_all_orders, `null` peut vouloir dire « hors fenêtre » (transitoire).
                if (!empty($orderManager->lastFailureNotFound) && !self::isOrderOlderThanUncertainWindow($data)) {
                    $this->lastErrorDeterministic = true;
                }
                $this->log("handleOrderCreate - Failed: " . ($errorMsg ?: 'Unknown error'), LOG_ERR);
                return -1;
            }
        } catch (\Throwable $e) {
            $this->lastObjectType = 'commande';
            $this->errors[] = $e->getMessage();
            $this->log("handleOrderCreate - " . get_class($e) . ": " . $e->getMessage(), LOG_ERR);
            // 2.6.3 : l'exception levée par processSingleOrderFromWebhook() est déjà enregistrée par sa façade (code `exception`).
            return -1;
        }
    }

    /**
     * Faut-il RELIRE l'état de la commande chez Shopify avant d'écrire ? (2.6.3, fonction PURE)
     *
     * La relecture est PARESSEUSE : jamais pour un événement qui n'écrirait rien. Le corps (et le topic, non signé) ne
     * servent ici qu'à décider si une écriture serait déclenchée ; l'état écrit vient TOUJOURS de la relecture.
     *
     * - `orders/paid` : toujours (le paiement ne repose que sur la relecture).
     * - `orders/cancelled` : commande connue ET pas déjà annulée localement (déjà annulée : rien à écrire).
     * - `orders/updated` : commande connue ET (note du corps présente et différente de `note_public`, OU tags non vides
     *   et marqueur `[Shopify tags:` absent de `note_private`, OU un fulfillment du corps à suivi non vide dont le marqueur
     *   `tracking=<n°>` est absent de `note_private` et flux d'expédition autorisé) — mêmes critères d'idempotence que le
     *   traitement lui-même.
     * - `orders/fulfilled`, `orders/partially_fulfilled` : flux d'expédition autorisé ET au moins un fulfillment dans le corps.
     *
     * `$forceReadback` (relecture FORCÉE, story webhooks-413-trop-gros-reprise) : drapeau EXPLICITE de l'appelant, jamais
     * déduit du corps. Le corps y est réduit à `{id}` : il ne peut plus renseigner la décision, donc seules les gardes
     * d'état local (commande connue, pas déjà annulée) et de flux d'expédition restent. Le sujet n'a aucune autorité.
     *
     * @param  string        $topic               Topic reçu (non signé : ne décide jamais de ce qui est écrit)
     * @param  Commande|null $localOrder          Commande Dolibarr chargée (null si inconnue ou non chargée)
     * @param  array         $data                Corps du webhook (non fiable)
     * @param  bool          $forceReadback       Relecture forcée
     * @param  bool          $shippingFlowAllowed Flux d'expédition Shopify -> Dolibarr autorisé pour la boutique
     * @param  bool          $tagsToPrivateNote   2.6.14 (AC24) : recopie des tags en note privée activée (sinon les tags du corps
     *                                            ne déclenchent plus de relecture : ils ne seraient pas écrits)
     * @return bool
     */
    public static function needsReadback($topic, $localOrder, array $data, $forceReadback = false, $shippingFlowAllowed = true, $tagsToPrivateNote = true)
    {
        switch ($topic) {
            case 'orders/paid':
                return true;

            case 'orders/cancelled':
                return $localOrder !== null && $localOrder->statut != Commande::STATUS_CANCELED;

            case 'orders/updated':
                if ($localOrder === null) {
                    return false;
                }
                if ($forceReadback) {
                    return true;
                }
                return self::bodyNoteDiffersFromLocal($localOrder, $data)
                    || ($tagsToPrivateNote && self::bodyTagsNotYetRecorded($localOrder, $data))
                    || self::needsFulfillmentReadback($localOrder, $data, false, $shippingFlowAllowed);

            case 'orders/fulfilled':
            case 'orders/partially_fulfilled':
                if (!$shippingFlowAllowed) {
                    return false;
                }
                return $forceReadback
                    || (isset($data['fulfillments']) && is_array($data['fulfillments']) && !empty($data['fulfillments']));

            default:
                return false;
        }
    }

    /**
     * `orders/updated` : faut-il relire les EXPÉDITIONS ? Fulfillment du corps à suivi non vide dont le marqueur
     * `tracking=<n°>` est absent de `note_private` (même critère d'idempotence que le traitement), flux autorisé.
     * En relecture forcée : toujours (le corps ne dit rien), flux autorisé.
     *
     * @param  Commande $localOrder          Commande Dolibarr chargée
     * @param  array    $data                Corps du webhook (non fiable)
     * @param  bool     $forceReadback       Relecture forcée
     * @param  bool     $shippingFlowAllowed Flux d'expédition autorisé
     * @return bool
     */
    public static function needsFulfillmentReadback($localOrder, array $data, $forceReadback = false, $shippingFlowAllowed = true)
    {
        if (!$shippingFlowAllowed) {
            return false;
        }
        if ($forceReadback) {
            return true;
        }
        if (!isset($data['fulfillments']) || !is_array($data['fulfillments'])) {
            return false;
        }
        $notePrivate = (string) ($localOrder->note_private ?? '');
        foreach ($data['fulfillments'] as $fulfillment) {
            // 2.6.3 : le marqueur `tracking=<n°>` de la note est écrit à partir du numéro NEUTRALISÉ : comparer le
            // numéro brut du corps rouvrirait une relecture (et une réécriture) à chaque `orders/updated`.
            $trackingNumber = is_array($fulfillment) ? self::neutralizeTrackingNumber($fulfillment['tracking_number'] ?? '') : '';
            if (empty($trackingNumber)) {
                continue;
            }
            if ($notePrivate === '' || strpos($notePrivate, 'tracking=' . $trackingNumber) === false) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param  Commande $localOrder Commande Dolibarr chargée
     * @param  array    $data       Corps du webhook (non fiable)
     * @return bool Le corps porte une note différente de `note_public`
     */
    private static function bodyNoteDiffersFromLocal($localOrder, array $data)
    {
        // 2.6.3 : `note_public` est écrite NEUTRALISÉE ; la comparer à la note brute du corps la réécrirait à chaque
        // `orders/updated` (donc une relecture et une écriture inutiles).
        return isset($data['note']) && $localOrder->note_public !== self::neutralizeOrderNote($data['note']);
    }

    /**
     * 2.6.14 (commandes-tag-shopify-exclusion-import, D11) : tag d'exclusion porté par le CORPS d'un `orders/fulfilled` /
     * `orders/partially_fulfilled` sur une commande INCONNUE (fonction PURE de décision). Le corps ne sert qu'à NE PAS créer
     * d'erreur pour une commande que le module n'importe pas : aucune valeur n'en est écrite ; un corps faux masque au pire
     * l'erreur d'une commande jamais importée.
     *
     * @param  array    $data         Corps du webhook (non fiable ; `tags` : chaîne séparée par des virgules)
     * @param  string[] $excludedTags Tags d'exclusion de la boutique
     * @return string|null            Tag d'exclusion correspondant, null sinon (liste vide : null sans lire le corps)
     * @since  2.6.14
     */
    public static function bodyExclusionTagOfUnknownOrder(array $data, array $excludedTags)
    {
        if (empty($excludedTags)) {
            return null;
        }
        return doli2shopOrderTagsMatchExclusion($data['tags'] ?? null, $excludedTags);
    }

    /**
     * @param  Commande $localOrder Commande Dolibarr chargée
     * @param  array    $data       Corps du webhook (non fiable)
     * @return bool Le corps porte des tags et `note_private` n'en porte pas encore le marqueur
     */
    private static function bodyTagsNotYetRecorded($localOrder, array $data)
    {
        return isset($data['tags']) && !empty(self::neutralizeOrderTags($data['tags']))
            && strpos((string) ($localOrder->note_private ?? ''), '[Shopify tags:') === false;
    }

    /**
     * Note de commande saisie chez Shopify, NEUTRALISÉE (mode balises : `< 50 cm` est conservé, les sauts de ligne
     * aussi ; 20 000 caractères) avant d'être écrite dans `note_public` ET comparée à elle. Fonction pure.
     *
     * @param  mixed $note Note brute (corps ou relecture)
     * @return string
     * @since  2.6.3
     */
    public static function neutralizeOrderNote($note)
    {
        if (is_string($note) && !doli2shopDbStoresSupplementaryChars()) {
            $note = doli2shopStripSupplementaryChars($note);
        }
        return doli2shopNeutralizeExternalText($note, 20000, false, true);
    }

    /**
     * Tags de commande saisis chez Shopify (tableau, ou chaîne séparée par des virgules dans le corps REST) :
     * chaque tag NEUTRALISÉ (mode strict, 255 caractères), les tags vides après neutralisation écartés. Fonction pure.
     *
     * @param  mixed $tags Tags bruts
     * @return string[]
     * @since  2.6.3
     */
    public static function neutralizeOrderTags($tags)
    {
        if (is_string($tags)) {
            $tags = explode(',', $tags);
        }
        if (!is_array($tags)) {
            return array();
        }
        $neutralized = array();
        $stripSupplementary = !doli2shopDbStoresSupplementaryChars();
        foreach ($tags as $tag) {
            if ($stripSupplementary && is_string($tag)) {
                $tag = doli2shopStripSupplementaryChars($tag);
            }
            $clean = doli2shopNeutralizeExternalText($tag, 255, true);
            if ($clean !== '') {
                $neutralized[] = $clean;
            }
        }
        return $neutralized;
    }

    /**
     * Numéro de suivi saisi chez Shopify, NEUTRALISÉ (doli2shopNeutralizeTrackingNumber() : liste blanche, 50 caractères) ;
     * même valeur écrite, recopiée dans `note_private` (`tracking=`) et comparée. Fonction pure.
     *
     * @param  mixed $trackingNumber Numéro brut
     * @return string
     * @since  2.6.3
     */
    public static function neutralizeTrackingNumber($trackingNumber)
    {
        return doli2shopNeutralizeTrackingNumber($trackingNumber);
    }

    /**
     * Statut d'expédition écrit dans `doli2shop_orders.dolOrderFulfillment` depuis le statut RELU, dans le vocabulaire
     * actuel du webhook (`fulfilled` / `partial` / chaîne vide) : aucun changement de donnée. L'import écrit un autre
     * vocabulaire (`complete` / `partial` / `pending`), les lecteurs acceptent les deux.
     *
     * @param  string $displayFulfillmentStatus `displayFulfillmentStatus` relu (FULFILLED, PARTIALLY_FULFILLED, …)
     * @return string
     */
    public static function mapReadFulfillmentStatus($displayFulfillmentStatus)
    {
        if ($displayFulfillmentStatus === 'FULFILLED') {
            return 'fulfilled';
        }
        if ($displayFulfillmentStatus === 'PARTIALLY_FULFILLED') {
            return 'partial';
        }
        return '';
    }

    /**
     * Relit l'état de la commande chez Shopify et interprète le résultat pour le handler.
     *
     * @param  string        $shopifyOrderId  Identifiant Shopify (seule donnée tirée du corps)
     * @param  int           $dolibarrOrderId Commande Dolibarr liée
     * @param  Commande|null $localOrder      Commande locale chargée (null = chargée à la demande, règle des 60 jours)
     * @return array{data:?array, outcome:?int} `outcome` null = poursuivre avec `data` ; entier = valeur à retourner
     */
    private function readOrderState($shopifyOrderId, $dolibarrOrderId, $localOrder)
    {
        if ($this->forceReadback && $this->forcedReadCache['state'] !== null) {
            return $this->forcedReadCache['state'];
        }
        // 2.6.3 : la relecture des remboursements a déjà lu l'état de la commande (UNE seule requête par événement)
        if ($this->orderStateFromRefundRead !== null) {
            return $this->orderStateFromRefundRead;
        }
        $verifier = $this->getStateVerifier();
        $read = $this->interpretOrderRead($verifier->fetchOrderState($shopifyOrderId), $shopifyOrderId, $dolibarrOrderId, $localOrder, 'state');
        if ($this->forceReadback && $read['outcome'] === null) {
            $this->forcedReadCache['state'] = $read;
        }
        return $read;
    }

    /**
     * Neutralise les champs de suivi (numéro, transporteur, URL) des expéditions RELUES chez Shopify, avant tout usage
     * (expédition, note privée, comparaison d'idempotence) — 2.6.3, story donnees-shopify-neutralisees-transporteur-suivi-titre.
     * Chemin normal ET chemin de relecture forcée (`handleForcedReconciliation` appelle les mêmes handlers).
     *
     * @param  mixed $fulfillments Expéditions relues (tableau de tableaux)
     * @return array
     */
    private function neutralizeReadFulfillments($fulfillments)
    {
        if (!is_array($fulfillments)) {
            return array();
        }
        $neutralized = array();
        foreach ($fulfillments as $key => $fulfillment) {
            $neutralized[$key] = is_array($fulfillment) ? doli2shopNeutralizeFulfillmentTracking($fulfillment) : $fulfillment;
        }
        return $neutralized;
    }

    /**
     * Relit les expéditions actives de la commande chez Shopify et interprète le résultat pour le handler.
     *
     * @param  string        $shopifyOrderId  Identifiant Shopify
     * @param  int           $dolibarrOrderId Commande Dolibarr liée
     * @param  Commande|null $localOrder      Commande locale chargée
     * @return array{data:?array, outcome:?int}
     */
    private function readOrderFulfillments($shopifyOrderId, $dolibarrOrderId, $localOrder)
    {
        if ($this->forceReadback && $this->forcedReadCache['fulfillments'] !== null) {
            return $this->forcedReadCache['fulfillments'];
        }
        $verifier = $this->getStateVerifier();
        $read = $this->interpretOrderRead($verifier->fetchOrderFulfillments($shopifyOrderId), $shopifyOrderId, $dolibarrOrderId, $localOrder, 'fulfillments');
        if ($this->forceReadback && $read['outcome'] === null) {
            $this->forcedReadCache['fulfillments'] = $read;
        }
        return $read;
    }

    /**
     * Règles communes aux relectures de commande :
     * - `error` : TRANSITOIRE (-1, drapeau déterministe non posé) — aucune écriture sur une réponse incertaine ;
     * - `not_found` : DÉTERMINISTE (-1, `lastErrorDeterministic`, dead-letter après la fenêtre de grâce du gestionnaire),
     *   SAUF commande locale de plus de 60 jours alors que le scope `read_all_orders` n'est PAS accordé : Shopify ne rend
     *   plus ces commandes, « introuvable » ne prouve rien -> événement `skipped` (rien d'écrit, pas de dead-letter,
     *   raison dans `last_error`). Scope indéterminé (lecture en erreur) : transitoire.
     *
     * @param  array         $read            Résultat de WebhookStateVerifier
     * @param  string        $shopifyOrderId  Identifiant Shopify
     * @param  int           $dolibarrOrderId Commande Dolibarr
     * @param  Commande|null $localOrder      Commande locale chargée
     * @param  string        $what            Nature de la lecture (journal)
     * @return array{data:?array, outcome:?int}
     */
    private function interpretOrderRead(array $read, $shopifyOrderId, $dolibarrOrderId, $localOrder, $what)
    {
        if ($read['result'] === WebhookStateVerifier::RESULT_OK) {
            return array('data' => $read['data'], 'outcome' => null);
        }

        if ($read['result'] === WebhookStateVerifier::RESULT_NOT_FOUND) {
            if ($this->isLocalOrderOlderThanScopeWindow($dolibarrOrderId, $localOrder)) {
                $scopeGranted = $this->getStateVerifier()->hasAccessScope('read_all_orders');
                if ($scopeGranted === false) {
                    $this->lastActionResult = 'skipped';
                    $this->lastSkipMessage = self::SKIP_MESSAGE_SCOPE_MISSING;
                    $this->log("readOrderState - Order Shopify #" . doli2shopNeutralizeForLog($shopifyOrderId, 30) . " not readable (" . $what . "): local order is older than "
                        . self::OLD_ORDER_DAYS_SCOPE_REQUIRED . " days and the read_all_orders scope is not granted, event skipped, nothing written", LOG_WARNING);
                    return array('data' => null, 'outcome' => 1);
                }
                if ($scopeGranted === null) {
                    $this->errors[] = "Order " . doli2shopNeutralizeForLog($shopifyOrderId, 30) . " not found in Shopify and the read_all_orders scope could not be checked (event will be retried)";
                    $this->log("readOrderState - Order Shopify #" . doli2shopNeutralizeForLog($shopifyOrderId, 30) . " not found (" . $what . ") and scope check failed: transient", LOG_WARNING);
                    return array('data' => null, 'outcome' => -1);
                }
            }

            $this->lastErrorDeterministic = true;
            $this->errors[] = "Order " . doli2shopNeutralizeForLog($shopifyOrderId, 30) . " not found in Shopify (read-back before write): nothing written";
            $this->log("readOrderState - Order Shopify #" . doli2shopNeutralizeForLog($shopifyOrderId, 30) . " not found (" . $what . "): deterministic failure, nothing written", LOG_ERR);
            return array('data' => null, 'outcome' => -1);
        }

        // error : transitoire, jamais d'écriture.
        $this->errors[] = "Shopify read-back failed (" . $what . ") for order " . doli2shopNeutralizeForLog($shopifyOrderId, 30) . ": " . doli2shopNeutralizeForLog($read['message'], 200);
        $this->log("readOrderState - Read-back failed (" . $what . ") for Shopify #" . doli2shopNeutralizeForLog($shopifyOrderId, 30) . ": " . doli2shopNeutralizeForLog($read['message'], 200) . " — nothing written, event will be retried", LOG_WARNING);
        return array('data' => null, 'outcome' => -1);
    }

    /**
     * La commande Dolibarr a-t-elle plus de OLD_ORDER_DAYS_SCOPE_REQUIRED jours (date de commande) ?
     *
     * @param  int           $dolibarrOrderId Commande Dolibarr
     * @param  Commande|null $localOrder      Commande locale déjà chargée (sinon chargée ici)
     * @return bool
     */
    private function isLocalOrderOlderThanScopeWindow($dolibarrOrderId, $localOrder)
    {
        if ($localOrder === null) {
            $localOrder = new Commande($this->db);
            if ($localOrder->fetch($dolibarrOrderId) <= 0) {
                return false;
            }
        }
        $orderDate = !empty($localOrder->date) ? $localOrder->date : (!empty($localOrder->date_commande) ? $localOrder->date_commande : 0);
        if (!is_numeric($orderDate) || (int) $orderDate <= 0) {
            return false;
        }
        return (time() - (int) $orderDate) > (self::OLD_ORDER_DAYS_SCOPE_REQUIRED * 86400);
    }

    /**
     * Handle orders/paid webhook — differentiated from orders/create (Story 12.2)
     *
     * If the Dolibarr order already exists, the payment is created ONLY if Shopify confirms it: the order is re-read
     * (2.6.3) and the payment is created when the re-read `displayFinancialStatus` is PAID, PARTIALLY_REFUNDED or
     * REFUNDED (same set as the order catch-up cron). A payment not confirmed is skipped; the catch-up cron
     * (ShopifyOrderCatchupCron, catchUpInvoiceAndPayment) creates it later if Shopify confirms. Date, gateway and name
     * of the payment come from the re-read, never from the webhook body.
     * If the order doesn't exist (race condition), fall back to handleOrderCreate().
     *
     * @param  array  $data   Shopify order data (only `id` is used)
     * @param  string $topic  Webhook topic
     * @return int            >0 success, <0 error
     */
    private function handleOrderPaid($data, $topic)
    {
        $shopifyOrderId = isset($data['id']) ? $data['id'] : '';

        $this->log("handleOrderPaid - Processing " . doli2shopNeutralizeForLog($topic) . " for order " . $shopifyOrderId
            . " (" . (isset($data['name']) ? $data['name'] : '') . ")", LOG_INFO);

        // 1. Chercher la commande Dolibarr existante
        $dolibarrOrderId = $this->findDolibarrOrderId($shopifyOrderId);

        if (!$dolibarrOrderId) {
            // AC4: Race condition — orders/paid arrived before orders/create
            $this->log("handleOrderPaid - No Dolibarr order found for Shopify #" . $shopifyOrderId
                . ", fallback to handleOrderCreate (race condition)", LOG_INFO);
            // handleOrderCreate relit la commande chez Shopify et décide du paiement sur l'état relu
            return $this->handleOrderCreate($data, $topic);
        }

        // 2. Order exists — le paiement n'est créé que si Shopify le confirme
        $this->lastObjectType = 'commande';
        $this->lastObjectId = $dolibarrOrderId;

        try {
            // Epic 47-4 : instancier avec la boutique résolue ($this->currentStore = null en rétrocompat)
            $orderManager = $this->createOrderManager();
            $user = $this->getWebhookUser();

            if (self::needsReadback('orders/paid', null, is_array($data) ? $data : array(), $this->forceReadback)) {
                $readback = $this->readOrderState($shopifyOrderId, $dolibarrOrderId, null);
                if ($readback['outcome'] !== null) {
                    return $readback['outcome'];
                }
                $state = $readback['data'];

                if (!in_array($state['financial_status'], self::PAYMENT_CONFIRMING_STATUSES, true)) {
                    $this->lastActionResult = 'skipped';
                    $this->log("handleOrderPaid - Payment NOT confirmed by Shopify for order #" . $dolibarrOrderId
                        . " (re-read financial status=" . doli2shopNeutralizeForLog($state['financial_status'], 40)
                        . "), no payment created; the order catch-up will create it if Shopify confirms later", LOG_WARNING);
                    return 1;
                }

                // Contexte du paiement reconstruit depuis la RELECTURE (branche tableau de processPaymentForOrder) :
                // date, nom et passerelle viennent de Shopify, jamais du corps du webhook.
                $paymentContext = array(
                    'created_at' => $state['created_at'],
                    'name' => $state['name'],
                    'payment_gateway_names' => $state['payment_gateway_names'],
                );
            } else {
                return 1;
            }

            $paymentResult = $orderManager->processPaymentForOrder($dolibarrOrderId, $paymentContext, $user);

            if ($paymentResult === ShopifyOrderManager::PAYMENT_ORDER_LOCKED) {
                // 2.6.15 : commande tenue par un autre traitement, paiement NON examiné : l'événement est repris, jamais acquitté
                $this->errors[] = 'Order #' . (int) $dolibarrOrderId . ' is being processed by another process, payment to be retried';
                $this->log("handleOrderPaid - Order #" . $dolibarrOrderId . " is being processed by another process, event to be retried", LOG_WARNING);
                return -1;
            }

            if ($paymentResult > 0) {
                $this->wroteDuringEvent = true;
                $this->lastObjectType = 'paiement';
                $this->lastObjectId = $paymentResult;
                $this->log("handleOrderPaid - Payment #" . $paymentResult . " created for order #"
                    . $dolibarrOrderId . " (Shopify #" . $shopifyOrderId . ")", LOG_INFO);
            } elseif ($paymentResult == 0) {
                // AC5: Payment already exists or skipped (idempotence)
                $this->log("handleOrderPaid - Payment skipped for order #" . $dolibarrOrderId
                    . " (already exists or conditions not met)", LOG_INFO);
            } else {
                $this->log("handleOrderPaid - Payment creation failed for order #"
                    . $dolibarrOrderId . ": " . implode(', ', $orderManager->errors), LOG_WARNING);
            }

            // Return 1 (webhook processed) even if payment failed (order lock excepted, see above) — payment failure is
            // non-blocking to avoid Shopify retries. Story 12.3 should revisit if needed.
            return 1;
        } catch (\Throwable $e) {
            $this->errors[] = $e->getMessage();
            $this->log("handleOrderPaid - " . get_class($e) . ": " . $e->getMessage(), LOG_ERR);
            return -1;
        }
    }

    // =========================================================================
    // Remboursements Shopify (story remboursement-shopify-avoir-et-retour-stock, 2.6.3)
    // =========================================================================

    /**
     * Identifiants de remboursement annoncés par le corps (non fiable : ils ne servent qu'à décider s'il faut relire).
     * `refunds/create` : l'`id` du corps ; les autres sujets : `refunds[].id`. Seuls les entiers strictement positifs
     * sont retenus (50 au plus), jamais un tableau, un objet ou une chaîne libre.
     *
     * @param  string $topic Sujet reçu
     * @param  array  $data  Corps du webhook (non fiable)
     * @return string[]
     */
    public static function extractBodyRefundIds($topic, array $data)
    {
        $candidates = array();
        if ($topic === 'refunds/create') {
            $candidates[] = isset($data['id']) ? $data['id'] : null;
        } elseif (isset($data['refunds']) && is_array($data['refunds'])) {
            foreach (array_slice($data['refunds'], 0, 50) as $refund) {
                $candidates[] = is_array($refund) && isset($refund['id']) ? $refund['id'] : null;
            }
        }
        $ids = array();
        foreach ($candidates as $candidate) {
            if (is_int($candidate) && $candidate > 0) {
                $ids[] = (string) $candidate;
            } elseif (is_string($candidate) && preg_match('/^[1-9][0-9]{0,19}$/', $candidate)) {
                $ids[] = $candidate;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Faut-il RELIRE les remboursements chez Shopify ? (2.6.3, fonction PURE) Oui si un identifiant de remboursement du
     * corps est inconnu du registre, OU si une ligne `avoir` sans paiement existe pour la commande (reprise du paiement
     * différé), OU en relecture forcée (le corps est réduit à `{id}`).
     *
     * @param  string[] $bodyRefundIds    Identifiants annoncés par le corps (non fiable)
     * @param  string[] $knownRefundIds   Parmi eux, ceux déjà présents au registre
     * @param  bool     $hasPendingAvoir  Une ligne `avoir` sans paiement existe pour la commande
     * @param  bool     $forceReadback    Relecture forcée
     * @return bool
     */
    public static function needsRefundReadback(array $bodyRefundIds, array $knownRefundIds, $hasPendingAvoir, $forceReadback = false)
    {
        if ($forceReadback || $hasPendingAvoir) {
            return true;
        }
        return count(array_diff($bodyRefundIds, $knownRefundIds)) > 0;
    }

    /**
     * Fabrique protégée du service de remboursement (seam de test, même motif que createOrderManager()).
     *
     * @param  ShopifyOrderManager|object $orderManager Gestionnaire de commandes de la boutique routée
     * @return ShopifyRefundService
     */
    protected function createRefundService($orderManager)
    {
        global $conf;

        $settings = method_exists($orderManager, 'getRefundSettings') ? $orderManager->getRefundSettings() : array();
        return new ShopifyRefundService($this->db, (int) $conf->entity, $this->currentStoreIdForOrderMapping(), $orderManager, $settings);
    }

    /**
     * Relit chez Shopify l'état de la commande ET ses remboursements (UNE requête, mémorisée pour l'événement). L'état lu
     * est aussi mémorisé pour readOrderState().
     *
     * @param  string        $shopifyOrderId  Identifiant Shopify
     * @param  int           $dolibarrOrderId Commande Dolibarr
     * @param  Commande|null $localOrder      Commande locale
     * @param  string[]      $skipDetailIds   Remboursements déjà réglés au registre (non relus en détail)
     * @return array{data:?array, outcome:?int}
     */
    private function readOrderRefunds($shopifyOrderId, $dolibarrOrderId, $localOrder, array $skipDetailIds = array())
    {
        if ($this->refundReadCache !== null) {
            return $this->refundReadCache;
        }
        $verifier = $this->getStateVerifier();
        $read = $this->interpretOrderRead($verifier->fetchOrderRefunds($shopifyOrderId, $skipDetailIds), $shopifyOrderId, $dolibarrOrderId, $localOrder, 'refunds');
        if ($read['outcome'] === null) {
            $this->refundReadCache = $read;
            $this->orderStateFromRefundRead = array('data' => $read['data']['order'], 'outcome' => null);
        }
        return $read;
    }

    /**
     * Étape « remboursements » d'un événement de commande : décide s'il faut relire (needsRefundReadback), relit, puis
     * confie la réconciliation à ShopifyRefundService (avoir, paiement négatif, registre) sous verrou et transaction.
     * S'exécute AVANT toute création d'expédition de l'événement.
     *
     * - aucune relecture nécessaire : null (l'événement continue) ;
     * - relecture en erreur : -1 (transitoire) AVANT l'expédition ; SAUF dernière tentative autorisée : journal WARNING et
     *   null (l'expédition est créée comme avant la story, le cron créera l'avoir avec `stock_manuel`) ;
     * - commande de plus de 60 jours sans le scope `read_all_orders` : `1` (événement `skipped`, raison dans `last_error`) ;
     *   aucune ligne du registre n'est écrite sur la foi du corps (un corps forgé ne doit pas pouvoir condamner un remboursement) ;
     * - service en échec transitoire : -1.
     *
     * @param  string $topic           Sujet reçu (non signé : sert seulement à lire le corps)
     * @param  array  $data            Corps du webhook (non fiable)
     * @param  string $shopifyOrderId  Identifiant Shopify de la commande
     * @param  int    $dolibarrOrderId Commande Dolibarr liée
     * @return int|null null = poursuivre l'événement ; entier = valeur à retourner
     */
    private function processRefundsStep($topic, array $data, $shopifyOrderId, $dolibarrOrderId)
    {
        global $conf;

        if (!$dolibarrOrderId) {
            return null;
        }
        try {
            $bodyRefundIds = self::extractBodyRefundIds($topic, $data);
            $knownIds = ShopifyRefundService::lookupKnownRefundIds($this->db, (int) $conf->entity, $bodyRefundIds);
            if ($knownIds === null) {
                $knownIds = array(); // lecture du registre impossible : dans le doute, relire
            }
            $hasPending = ShopifyRefundService::hasPendingPayment($this->db, (int) $conf->entity, $dolibarrOrderId);
            if (!self::needsRefundReadback($bodyRefundIds, $knownIds, $hasPending, $this->forceReadback)) {
                return null;
            }

            $errorsBefore = count($this->errors);
            $settledIds = ShopifyRefundService::lookupSettledRefundIds($this->db, (int) $conf->entity, $bodyRefundIds);
            $readback = $this->readOrderRefunds($shopifyOrderId, $dolibarrOrderId, null, $settledIds);
            if ($readback['outcome'] !== null) {
                if ($readback['outcome'] < 0 && $this->lastAttempt && !$this->lastErrorDeterministic) {
                    $this->errors = array_slice($this->errors, 0, $errorsBefore);
                    $this->log("processRefundsStep - Refund read-back failed on the LAST allowed attempt for order #" . $dolibarrOrderId
                        . ": the event continues without the credit note (the catch-up will create it, stock to regularize by hand if the item was shipped)", LOG_WARNING);
                    return null;
                }
                if ($readback['outcome'] === 1) {
                    // Commande de plus de 60 jours sans le scope `read_all_orders` : la relecture est impossible, mais ce n'est
                    // PAS une raison d'abandonner le reste de l'événement (expédition, suivi). Aucune ligne du registre n'est écrite.
                    $this->lastActionResult = null;
                    $this->log("processRefundsStep - Refunds of order #" . $dolibarrOrderId . " not readable (read_all_orders scope missing on an old order): refund step skipped, the event goes on", LOG_WARNING);
                    return null;
                }
                return $readback['outcome'];
            }

            if (empty($readback['data']['refunds'])) {
                return null; // aucun remboursement chez Shopify : rien à réconcilier (ni gestionnaire ni service à instancier)
            }

            $orderManager = $this->createOrderManager();
            $service = $this->createRefundService($orderManager);
            $summary = $service->reconcile($dolibarrOrderId, $readback['data'], $this->getWebhookUser());
            if (!empty($summary['wrote'])) {
                $this->wroteDuringEvent = true;
            }
            if ($summary['result'] < 0) {
                if ($this->lastAttempt) {
                    // Dernière tentative autorisée : ne bloque plus l'expédition ni le suivi (comme une relecture en erreur) ; le cron
                    // créera l'avoir, avec `stock_manuel` évalué par ligne si l'article est parti entre-temps.
                    $this->log("processRefundsStep - Refund processing failed on the LAST allowed attempt for order #" . $dolibarrOrderId . " (" . doli2shopNeutralizeForLog($summary['message'], 200)
                        . "): the event goes on without the credit note, the catch-up will create it (stock to regularize by hand if a refunded item is shipped meanwhile)", LOG_WARNING);
                    return null;
                }
                $this->errors[] = 'Refund processing failed for order #' . (int) $dolibarrOrderId . ': ' . doli2shopNeutralizeForLog($summary['message'], 200);
                $this->log("processRefundsStep - Refund processing failed (transient) for order #" . $dolibarrOrderId . ": " . doli2shopNeutralizeForLog($summary['message'], 200), LOG_WARNING);
                return -1;
            }
            return null;
        } catch (\Throwable $e) {
            if ($e instanceof Doli2ShopTechnicalUserUnavailableException) {
                throw $e;
            }
            if ($this->lastAttempt) {
                $this->log("processRefundsStep - " . get_class($e) . " on the LAST allowed attempt: " . doli2shopNeutralizeForLog($e->getMessage(), 200) . ", the event goes on", LOG_WARNING);
                return null;
            }
            $this->errors[] = doli2shopNeutralizeForLog($e->getMessage(), 200);
            $this->log("processRefundsStep - " . get_class($e) . ": " . doli2shopNeutralizeForLog($e->getMessage(), 200), LOG_ERR);
            return -1;
        }
    }

    /**
     * Handle refunds/create (2.6.3, exception décidée par le mainteneur le 08/11/2026). L'`id` du corps est un identifiant
     * de REMBOURSEMENT, `order_id` celui de la commande : seuls ces deux entiers sont tirés du corps (les montants, lignes
     * et transactions du corps ne sont JAMAIS utilisés, tout vient de la relecture GraphQL). Commande inconnue localement
     * ou identifiants invalides : `skipped` ; le passage cron rattrape un `refunds/create` perdu ou arrivé avant la commande.
     *
     * @param  array $data Corps du webhook (non fiable)
     * @return int >0 if OK, <0 if KO
     */
    private function handleRefundCreated($data)
    {
        $data = is_array($data) ? $data : array();
        $orderIdRaw = isset($data['order_id']) ? $data['order_id'] : null;
        $shopifyOrderId = '';
        if (is_int($orderIdRaw) && $orderIdRaw > 0) {
            $shopifyOrderId = (string) $orderIdRaw;
        } elseif (is_string($orderIdRaw) && preg_match('/^[1-9][0-9]{0,19}$/', $orderIdRaw)) {
            $shopifyOrderId = $orderIdRaw;
        }
        if ($shopifyOrderId === '' || count(self::extractBodyRefundIds('refunds/create', $data)) === 0) {
            $this->lastActionResult = 'skipped';
            $this->log("handleRefundCreated - order_id or refund id missing or not a positive integer: event skipped, nothing written", LOG_WARNING);
            return 1;
        }

        $dolibarrOrderId = $this->findDolibarrOrderId($shopifyOrderId);
        if (!$dolibarrOrderId) {
            $this->lastActionResult = 'skipped';
            $this->log("handleRefundCreated - No Dolibarr order for Shopify order " . $shopifyOrderId . ": skipped (the catch-up pass will handle the refund once the order is imported)", LOG_INFO);
            return 1;
        }

        $this->lastObjectType = 'commande';
        $this->lastObjectId = $dolibarrOrderId;

        $outcome = $this->processRefundsStep('refunds/create', $data, $shopifyOrderId, $dolibarrOrderId);
        if ($outcome !== null) {
            return $outcome;
        }
        $this->lastActionResult = $this->wroteDuringEvent ? null : 'skipped';
        return 1;
    }

    /**
     * Get the webhook user for payment operations (Story 12.2)
     *
     * @return User The user object for webhook processing
     */
    private function getWebhookUser()
    {
        global $user;
        return $user;
    }

    /**
     * Handle orders/updated event
     *
     * 2.6.3 : note, tags, expéditions, suivi et statut d'expédition viennent de la RELECTURE chez Shopify, jamais du
     * corps (seul `id` en est tiré). Le corps ne sert qu'à décider si une écriture serait déclenchée (needsReadback()).
     *
     * @param array $data Webhook payload data
     * @return int >0 if OK, <0 if KO
     */
    private function handleOrderUpdated($data)
    {
        global $conf, $user;

        $shopifyOrderId = $data['id'];

        $this->log("handleOrderUpdated - Processing update for order " . $shopifyOrderId
            . " (" . ($data['name'] ?? '') . ")", LOG_INFO);

        // Chercher la commande Dolibarr via la table de mapping
        $dolibarrOrderId = $this->findDolibarrOrderId($shopifyOrderId);

        if (!$dolibarrOrderId) {
            $this->log("handleOrderUpdated - No Dolibarr order found for Shopify order " . $shopifyOrderId . ", trying to create", LOG_INFO);
            // Si la commande n'existe pas encore, traiter comme une création
            // handleOrderCreate set les proprietes de contexte
            return $this->handleOrderCreate($data, 'orders/updated');
        }

        $this->lastObjectType = 'commande';
        $this->lastObjectId = $dolibarrOrderId;

        $order = new Commande($this->db);
        $fetchResult = $order->fetch($dolibarrOrderId);

        if ($fetchResult <= 0) {
            $this->log("handleOrderUpdated - Could not fetch Dolibarr order ID=" . $dolibarrOrderId, LOG_WARNING);
            return 1;
        }

        // Story 53-3 (site 1b) : la garde consulte SyncFlowPolicy (flux shipping, s2d) au lieu de
        // lire directement DOLI2SHOP_AUTO_CREATE_EXPEDITION — un override per-store désormais effectif.
        $storeIdForShipping = (int) ($this->currentStore->rowid ?? 0);
        $shippingAllowed = $this->createSyncFlowPolicy()->isAllowed(SyncFlowPolicy::FLOW_SHIPPING, 'shopify_to_dolibarr', $storeIdForShipping);

        // 2.6.3 (remboursements) : AVANT toute création d'expédition de l'événement (et avant le retour « No changes »)
        $refundOutcome = $this->processRefundsStep('orders/updated', is_array($data) ? $data : array(), $shopifyOrderId, $dolibarrOrderId);
        if ($refundOutcome !== null) {
            return $refundOutcome;
        }

        // 2.6.14 (AC24) : réglage de recopie des tags en note privée, lu une fois (sert aussi à la décision de relecture).
        $tagsToPrivateNote = $this->isOrderTagsToPrivateNoteEnabled();

        // Relecture PARESSEUSE : aucun appel Shopify si rien ne serait écrit (note, tags, suivi déjà identiques).
        if (!self::needsReadback('orders/updated', $order, is_array($data) ? $data : array(), $this->forceReadback, $shippingAllowed, $tagsToPrivateNote)) {
            $this->log("handleOrderUpdated - No changes detected for order ID=" . $dolibarrOrderId . " (no read-back needed)", LOG_INFO);
            return 1;
        }

        $readback = $this->readOrderState($shopifyOrderId, $dolibarrOrderId, $order);
        if ($readback['outcome'] !== null) {
            return $readback['outcome'];
        }
        $state = $readback['data'];

        $updated = false;

        // Mettre à jour la note client si différente (valeur RELUE, NEUTRALISÉE 2.6.3 : la valeur écrite est aussi la
        // valeur comparée, sinon la note serait réécrite à chaque `orders/updated`)
        $neutralizedNote = is_string($state['note']) ? self::neutralizeOrderNote($state['note']) : null;
        if ($neutralizedNote !== null && $order->note_public !== $neutralizedNote) {
            $this->log("handleOrderUpdated - Updating note_public for order ID=" . $dolibarrOrderId, LOG_INFO);
            $order->note_public = $neutralizedNote;
            $updated = true;
        }

        // Mettre à jour les tags dans note_private (valeur RELUE, NEUTRALISÉE 2.6.3) ; 2.6.14 (AC24) : sauf si la recopie des
        // tags en note privée est désactivée pour la boutique (réglage ORDER_TAGS_TO_PRIVATE_NOTE, activé par défaut).
        $neutralizedTags = $tagsToPrivateNote ? self::neutralizeOrderTags($state['tags']) : array();
        if (!empty($neutralizedTags)) {
            $tagLine = '[Shopify tags: ' . implode(', ', $neutralizedTags) . ']';

            if (strpos((string) $order->note_private, '[Shopify tags:') === false) {
                $order->note_private = (!empty($order->note_private) ? $order->note_private . "\n" : '') . $tagLine;
                $updated = true;
            }
        }

        // =====================================================================
        // v2.2.0 : DÉTECTION CHANGEMENTS FULFILLMENT (Story 11.1)
        // Shopify envoie orders/updated (pas orders/fulfilled) quand un tracking
        // est ajouté/modifié sur un fulfillment existant. 2.6.3 : les expéditions viennent de la relecture.
        // =====================================================================
        if (self::needsFulfillmentReadback($order, is_array($data) ? $data : array(), $this->forceReadback, $shippingAllowed)) {
            $readFulfillments = $this->readOrderFulfillments($shopifyOrderId, $dolibarrOrderId, $order);
            if ($readFulfillments['outcome'] !== null) {
                return $readFulfillments['outcome'];
            }
            $fulfillments = $this->neutralizeReadFulfillments($readFulfillments['data']);

            if (!empty($fulfillments)) {
                // Epic 47-4 : instancier avec la boutique résolue ($this->currentStore = null en rétrocompat)
                $orderManager = $this->createOrderManager();

                // 2.6.5 : le statut RELU (PARTIALLY_FULFILLED) vaut « partiel » (avant : `false` en dur, donc TOUTES les lignes de
                // la commande pour un fulfillment partiel) ; avec plusieurs fulfillments actifs, chacun porte SES lignes.
                $isPartialUpdate = (($state['fulfillment_status'] ?? '') === 'PARTIALLY_FULFILLED');
                $linesFromFulfillment = $isPartialUpdate || count($fulfillments) > 1;

                foreach ($fulfillments as $fulfillment) {
                    $trackingNumber = $fulfillment['tracking_number'] ?? '';
                    if (empty($trackingNumber)) {
                        continue; // Fulfillment sans tracking → rien à faire
                    }

                    // 1) Tenter mise à jour tracking sur expédition existante
                    $trackingUpdated = $this->updateExpeditionTracking($order, $fulfillment, $user);

                    if (!$trackingUpdated) {
                        // 2) Pas d'expédition existante ou tracking identique → tenter création
                        $orderManager->errors = array();
                        $expeditionResult = $orderManager->createExpeditionFromFulfillment(
                            $order, $fulfillment, $user, $isPartialUpdate, $linesFromFulfillment
                        );
                        if ($expeditionResult > 0) {
                            $this->log("handleOrderUpdated - Fulfillment detected in orders/updated, expedition #"
                                . $expeditionResult . " created for order ID=" . $dolibarrOrderId, LOG_INFO);
                            $updated = true;
                        } elseif ($expeditionResult == 0) {
                            $this->log("handleOrderUpdated - Fulfillment already processed for order ID="
                                . $dolibarrOrderId, LOG_DEBUG);
                        } else {
                            $this->log("handleOrderUpdated - Expedition creation failed (non-blocking) for order #"
                                . $dolibarrOrderId . ": " . implode(', ', $orderManager->errors), LOG_WARNING);
                        }
                    } else {
                        $updated = true;
                    }
                }

                // Mettre à jour le statut fulfillment dans la table de sync (statut RELU, vocabulaire actuel du webhook)
                $fulfillmentStatus = self::mapReadFulfillmentStatus($state['fulfillment_status']);
                if (!empty($fulfillmentStatus)) {
                    $sqlFulfillment = "UPDATE " . MAIN_DB_PREFIX . "doli2shop_orders SET"
                        . " dolOrderFulfillment = '" . $this->db->escape($fulfillmentStatus) . "'"
                        . " WHERE shopifyOrderId = '" . $this->db->escape($shopifyOrderId) . "'"
                        . " AND entity = " . ((int) $conf->entity);
                    $resFulfillment = $this->db->query($sqlFulfillment);
                    if (!$resFulfillment) {
                        $this->log("handleOrderUpdated - SQL error updating fulfillment status: " . $this->db->lasterror(), LOG_WARNING);
                    }
                }

                // Tracking info saved as note (fallback informatif, même pattern que handleOrderFulfilled)
                $noteLines = array();
                foreach ($fulfillments as $fulfillment) {
                    $trackingInfo = array();
                    if (!empty($fulfillment['tracking_number'])) {
                        $trackingInfo[] = 'tracking=' . $fulfillment['tracking_number'];
                    }
                    if (!empty($fulfillment['tracking_url'])) {
                        $trackingInfo[] = 'url=' . $fulfillment['tracking_url'];
                    }
                    if (!empty($fulfillment['tracking_company'])) {
                        $trackingInfo[] = 'carrier=' . $fulfillment['tracking_company'];
                    }
                    if (!empty($trackingInfo)) {
                        $noteTag = '[Shopify fulfillment: ' . implode(', ', $trackingInfo) . ' - ' . date('Y-m-d H:i:s') . ']';
                        // Éviter doublons dans note_private (idempotence)
                        if (empty($order->note_private) || strpos($order->note_private, 'tracking=' . ($fulfillment['tracking_number'] ?? '')) === false) {
                            $noteLines[] = $noteTag;
                        }
                    }
                }
                if (!empty($noteLines)) {
                    $order->note_private = (!empty($order->note_private) ? $order->note_private . "\n" : '')
                        . implode("\n", $noteLines);
                    $updated = true;
                }
            }
        }

        if ($updated) {
            $result = $order->update($user);
            if ($result < 0) {
                $this->errors[] = "Failed to update order: " . $order->error;
                $this->log("handleOrderUpdated - Failed to update order ID=" . $dolibarrOrderId . ": " . $order->error, LOG_ERR);
                return -1;
            }
            $this->wroteDuringEvent = true;
            $this->log("handleOrderUpdated - Order ID=" . $dolibarrOrderId . " updated successfully", LOG_INFO);
        } else {
            $this->log("handleOrderUpdated - No changes detected for order ID=" . $dolibarrOrderId, LOG_INFO);
        }

        return 1;
    }

    /**
     * Objet commande utilisé par l'annulation (point d'extension : les tests y injectent un double à la signature de cancel() du cœur 18).
     *
     * @return object
     * @since  2.6.3
     */
    protected function createOrderForCancellation()
    {
        return new Commande($this->db);
    }

    /**
     * Handle orders/cancelled event
     *
     * Annule la commande Dolibarr correspondante et détecte les documents liés
     * (factures, expéditions) nécessitant une intervention manuelle.
     *
     * 2.6.3 : l'annulation n'est écrite QUE si Shopify la confirme (`cancelledAt` non nul à la relecture) ; le motif
     * vient de la relecture. Une commande déjà annulée localement n'est pas relue (rien à écrire).
     *
     * @param array $data Webhook payload data (only `id` is used)
     * @return int >0 if OK, <0 if KO
     */
    private function handleOrderCancelled($data)
    {
        global $conf, $user;

        $shopifyOrderId = $data['id'];

        $this->log("handleOrderCancelled - Processing cancellation for order " . $shopifyOrderId
            . " (" . (isset($data['name']) ? $data['name'] : '') . ")", LOG_INFO);

        $dolibarrOrderId = $this->findDolibarrOrderId($shopifyOrderId);

        // AC #3 : commande non importée dans Dolibarr → ignorer (pas une erreur)
        if (!$dolibarrOrderId) {
            $this->log("handleOrderCancelled - Annulation ignoree: commande Shopify #" . $shopifyOrderId . " non importee dans Dolibarr", LOG_INFO);
            $this->lastActionResult = 'skipped';
            return 1;
        }

        $this->lastObjectType = 'commande';
        $this->lastObjectId = $dolibarrOrderId;

        $order = $this->createOrderForCancellation();
        $fetchResult = $order->fetch($dolibarrOrderId);

        if ($fetchResult <= 0) {
            $this->log("handleOrderCancelled - Could not fetch Dolibarr order ID=" . $dolibarrOrderId, LOG_WARNING);
            return 1;
        }

        // Idempotence : commande déjà annulée → skip (aucune écriture, donc AUCUNE relecture)
        if (!self::needsReadback('orders/cancelled', $order, is_array($data) ? $data : array(), $this->forceReadback)) {
            $this->log("handleOrderCancelled - Commande #" . $dolibarrOrderId . " deja annulee", LOG_INFO);
            // 2.6.3 (remboursements) : l'étape remboursement s'exécute AVANT ce retour anticipé
            $refundOutcome = $this->processRefundsStep('orders/cancelled', is_array($data) ? $data : array(), $shopifyOrderId, $dolibarrOrderId);
            return $refundOutcome !== null ? $refundOutcome : 1;
        }

        // 2.6.3 : relecture chez Shopify — le corps (et le topic) ne prouvent rien
        $readback = $this->readOrderState($shopifyOrderId, $dolibarrOrderId, $order);
        if ($readback['outcome'] !== null) {
            return $readback['outcome'];
        }
        $state = $readback['data'];

        if (empty($state['cancelled_at'])) {
            $this->lastActionResult = 'skipped';
            $this->log("handleOrderCancelled - Cancellation NOT confirmed by Shopify for order #" . $dolibarrOrderId
                . " (re-read cancelledAt is null): order and invoices left untouched", LOG_WARNING);
            return 1;
        }
        // Motif relu chez Shopify, NEUTRALISÉ (2.6.3, mode strict, 50 caractères) avant la note privée
        $cancelReason = doli2shopNeutralizeExternalText($state['cancel_reason'], 50, true);

        // Annuler la commande Dolibarr
        // Point d'appel unique : signature de cancel() différente en 18 (entrepôt seul) et 23/24 (User, entrepôt) ; entrepôt -1 = aucune
        // remise en stock à l'annulation (décision du 11/11/2026, le remboursement RETURN rend les articles par le décrément net).
        $result = doli2shopCancelOrder($order, $user, -1);
        if ($result < 0) {
            $this->errors[] = "Failed to cancel order: " . $order->error;
            $this->log("handleOrderCancelled - Failed to cancel order ID=" . $dolibarrOrderId . ": " . $order->error, LOG_ERR);
            return -1;
        }

        $this->wroteDuringEvent = true;

        // Ajouter une note avec la raison d'annulation (valeur RELUE)
        if (!empty($cancelReason)) {
            $order->note_private = (!empty($order->note_private) ? $order->note_private . "\n" : '')
                . '[Shopify cancel reason: ' . $cancelReason . ' - ' . date('Y-m-d H:i:s') . ']';
            $order->update($user);
        }

        // v2.2.0 : Détection factures liées (Story 2.4 — AC #2)
        $sqlInvoices = "SELECT ee.fk_target, f.ref, f.fk_statut"
            . " FROM " . MAIN_DB_PREFIX . "element_element ee"
            . " INNER JOIN " . MAIN_DB_PREFIX . "facture f ON f.rowid = ee.fk_target"
            . " WHERE ee.sourcetype = 'commande' AND ee.fk_source = " . ((int) $order->id)
            . " AND ee.targettype = 'facture'"
            . " AND f.entity = " . ((int) $conf->entity);

        $resInvoices = $this->db->query($sqlInvoices);
        if ($resInvoices) {
            while ($objInv = $this->db->fetch_object($resInvoices)) {
                if ($objInv->fk_statut == 0) {
                    // Facture brouillon → supprimer automatiquement
                    $draftInvoice = new Facture($this->db);
                    $fetchRes = $draftInvoice->fetch($objInv->fk_target);
                    if ($fetchRes > 0) {
                        $deleteRes = $draftInvoice->delete($user);
                        if ($deleteRes > 0) {
                            $this->log("handleOrderCancelled - Facture brouillon " . $objInv->ref . " supprimee pour commande annulee #" . $dolibarrOrderId, LOG_INFO);
                        } else {
                            $this->log("handleOrderCancelled - Echec suppression facture brouillon " . $objInv->ref . " pour commande #" . $dolibarrOrderId . ": " . $draftInvoice->error, LOG_WARNING);
                        }
                    } else {
                        $this->log("handleOrderCancelled - Impossible de charger facture brouillon ID=" . $objInv->fk_target . " pour commande #" . $dolibarrOrderId, LOG_WARNING);
                    }
                } else {
                    // Facture validée ou payée → WARNING intervention manuelle
                    $this->log("handleOrderCancelled - Commande annulee mais facture " . $objInv->ref . " deja validee — intervention manuelle requise", LOG_WARNING);
                }
            }
            $this->db->free($resInvoices);
        } else {
            $this->log("handleOrderCancelled - Erreur SQL detection factures liees pour commande #" . $dolibarrOrderId . ": " . $this->db->lasterror(), LOG_WARNING);
        }

        // v2.2.0 : Détection expéditions liées (Story 2.4)
        $sqlExpeditions = "SELECT ee.fk_target, e.ref"
            . " FROM " . MAIN_DB_PREFIX . "element_element ee"
            . " INNER JOIN " . MAIN_DB_PREFIX . "expedition e ON e.rowid = ee.fk_target"
            . " WHERE ee.sourcetype = 'commande' AND ee.fk_source = " . ((int) $order->id)
            . " AND ee.targettype = 'shipping'"
            . " AND e.entity = " . ((int) $conf->entity);

        $resExpeditions = $this->db->query($sqlExpeditions);
        if ($resExpeditions) {
            while ($objExp = $this->db->fetch_object($resExpeditions)) {
                $this->log("handleOrderCancelled - Expedition " . $objExp->ref . " existe pour commande annulee #" . $dolibarrOrderId . " — verification manuelle recommandee", LOG_WARNING);
            }
            $this->db->free($resExpeditions);
        } else {
            $this->log("handleOrderCancelled - Erreur SQL detection expeditions liees pour commande #" . $dolibarrOrderId . ": " . $this->db->lasterror(), LOG_WARNING);
        }

        // AC #1 : log succès avec IDs Dolibarr et Shopify
        $this->log("handleOrderCancelled - Commande Dolibarr #" . $dolibarrOrderId . " annulee suite a annulation Shopify #" . $shopifyOrderId, LOG_INFO);

        // 2.6.3 (remboursements) : commande annulée (actuel) PUIS avoir pour les remboursements non traités
        $refundOutcome = $this->processRefundsStep('orders/cancelled', is_array($data) ? $data : array(), $shopifyOrderId, $dolibarrOrderId);
        return $refundOutcome !== null ? $refundOutcome : 1;
    }

    /**
     * Handle orders/fulfilled and orders/partially_fulfilled events
     *
     * 2.6.3 : les expéditions, le statut (`isPartial` selon `displayFulfillmentStatus` relu, plus selon le topic non
     * signé), le suivi et les notes viennent de la RELECTURE chez Shopify. Aucune expédition relue (forgé, ou toutes
     * annulées) : rien n'est écrit, événement `skipped`.
     *
     * @param array  $data  Webhook payload data (only `id` is used)
     * @param string $topic Webhook topic
     * @return int >0 if OK, <0 if KO
     */
    private function handleOrderFulfilled($data, $topic)
    {
        global $conf, $user;

        $shopifyOrderId = $data['id'];

        $this->log("handleOrderFulfilled - Processing " . doli2shopNeutralizeForLog($topic) . " for order " . $shopifyOrderId, LOG_INFO);

        $dolibarrOrderId = $this->findDolibarrOrderId($shopifyOrderId);

        if (!$dolibarrOrderId) {
            $this->lastObjectType = 'commande';
            // 2.6.14 (commandes-tag-shopify-exclusion-import, D11/AC16) : commande inconnue dont le CORPS porte un tag d'exclusion
            // de la boutique : jamais importée par le module, l'expédition n'a rien à suivre. Le corps ne sert ici qu'à NE PAS
            // créer d'erreur (aucune écriture, aucune relecture) ; sans tag correspondant, comportement inchangé (-1).
            $excludedTag = self::bodyExclusionTagOfUnknownOrder(is_array($data) ? $data : array(), $this->getCurrentStoreOrderExcludedTags());
            if ($excludedTag !== null) {
                $this->lastActionResult = 'skipped_excluded';
                $this->log("handleOrderFulfilled - Unknown Shopify order " . $shopifyOrderId . " carries exclusion tag \""
                    . doli2shopNeutralizeForLog($excludedTag, 100) . "\": not imported by design, skipped", LOG_INFO);
                return 1;
            }
            $this->log("handleOrderFulfilled - No Dolibarr order found for Shopify order " . $shopifyOrderId . ", marked as error (polling may catch later)", LOG_WARNING);
            return -1;
        }

        $this->lastObjectType = 'commande';
        $this->lastObjectId = $dolibarrOrderId;

        // Fetch the Dolibarr order object (used for both expedition creation and note)
        $order = new Commande($this->db);
        $fetchResult = $order->fetch($dolibarrOrderId);

        // 2.6.3 (remboursements) : AVANT createExpeditionFromFulfillment (l'expédition exclut la quantité remboursée)
        if ($fetchResult > 0) {
            $refundOutcome = $this->processRefundsStep($topic, is_array($data) ? $data : array(), $shopifyOrderId, $dolibarrOrderId);
            if ($refundOutcome !== null) {
                return $refundOutcome;
            }
        }

        // Story 53-3 (site 1c) : idem site 1b — gate SyncFlowPolicy (flux shipping, s2d) per-store.
        $storeIdForShipping = (int) ($this->currentStore->rowid ?? 0);
        $shippingAllowed = $this->createSyncFlowPolicy()->isAllowed(SyncFlowPolicy::FLOW_SHIPPING, 'shopify_to_dolibarr', $storeIdForShipping);

        // Relecture PARESSEUSE : rien à écrire (flux d'expédition désactivé, ou aucun fulfillment annoncé) -> aucun appel Shopify.
        if ($fetchResult <= 0 || !self::needsReadback($topic, $order, is_array($data) ? $data : array(), $this->forceReadback, $shippingAllowed)) {
            $this->lastActionResult = 'skipped';
            $this->log("handleOrderFulfilled - Nothing to write for order ID=" . $dolibarrOrderId
                . " (order not loadable, shipping flow disabled or no fulfillment announced): no read-back, skipped", LOG_INFO);
            return 1;
        }

        $readFulfillments = $this->readOrderFulfillments($shopifyOrderId, $dolibarrOrderId, $order);
        if ($readFulfillments['outcome'] !== null) {
            return $readFulfillments['outcome'];
        }
        $fulfillments = $this->neutralizeReadFulfillments($readFulfillments['data']);

        $readback = $this->readOrderState($shopifyOrderId, $dolibarrOrderId, $order);
        if ($readback['outcome'] !== null) {
            return $readback['outcome'];
        }
        $state = $readback['data'];

        if (empty($fulfillments)) {
            $readStatus = self::mapReadFulfillmentStatus($state['fulfillment_status']);
            if ($readStatus !== '') {
                // Review 18/10 (MEDIUM) : Shopify dit FULFILLED / PARTIALLY_FULFILLED mais la relecture ne rend aucune
                // expédition active (latence entre les deux lectures, pagination). On écrit le statut RELU pour que le
                // rattrapage (findOrdersWithoutExpedition) crée l'expédition, et on rend -1 : reprise bornée du gestionnaire.
                $this->writeReadFulfillmentStatus($shopifyOrderId, $readStatus);
                $this->errors[] = "Order " . doli2shopNeutralizeForLog($shopifyOrderId, 30) . " reported " . doli2shopNeutralizeForLog($state['fulfillment_status'], 30)
                    . " but no active fulfillment was returned at re-read (event will be retried, catch-up will create the shipment)";
                $this->log("handleOrderFulfilled - Order ID=" . $dolibarrOrderId . " read-back status " . doli2shopNeutralizeForLog($state['fulfillment_status'], 30)
                    . " without active fulfillment: status written from the re-read, event retried", LOG_WARNING);
                return -1;
            }
            $this->lastActionResult = 'skipped';
            $this->log("handleOrderFulfilled - Fulfillment NOT confirmed by Shopify for order ID=" . $dolibarrOrderId
                . " (no active fulfillment at re-read, status not fulfilled): nothing written", LOG_WARNING);
            return 1;
        }

        $fulfillmentStatus = self::mapReadFulfillmentStatus($state['fulfillment_status']);
        $isPartial = ($state['fulfillment_status'] === 'PARTIALLY_FULFILLED');

        // Mettre à jour le statut de fulfillment dans la table de sync (statut RELU ; jamais écrasé par une valeur vide)
        $this->writeReadFulfillmentStatus($shopifyOrderId, $fulfillmentStatus);

        // ====================================================================
        // v2.2.0 : CRÉATION AUTOMATIQUE BON D'EXPÉDITION (Story 2.3)
        // Note: Le changement de statut commande → "expédié" est géré par le
        // trigger Dolibarr SHIPPING_VALIDATE (si module Expedition activé).
        // Ce handler ne modifie PAS directement le statut de la commande.
        // ====================================================================
        $expeditionFailed = false;
        // Epic 47-4 : instancier avec la boutique résolue ($this->currentStore = null en rétrocompat)
        $orderManager = $this->createOrderManager();

        // 2.6.5 : avec plusieurs fulfillments actifs, chaque expédition ne porte que SES lignes (jamais la commande entière)
        $linesFromFulfillment = $isPartial || count($fulfillments) > 1;
        foreach ($fulfillments as $fulfillment) {
            $orderManager->errors = array(); // Reset errors before each fulfillment
            $expeditionResult = $orderManager->createExpeditionFromFulfillment($order, $fulfillment, $user, $isPartial, $linesFromFulfillment);
            if ($expeditionResult < 0) {
                // Expedition creation FAILED — propager l'erreur pour retry via WebhookProcessCron
                $expeditionError = implode(', ', $orderManager->errors);
                $this->errors[] = "Expedition creation failed for order #" . $dolibarrOrderId . ": " . $expeditionError;
                $this->log("handleOrderFulfilled - Expedition creation FAILED for order #" . $dolibarrOrderId
                    . ": " . $expeditionError, LOG_ERR);
                $expeditionFailed = true;
            } elseif ($expeditionResult > 0) {
                $this->wroteDuringEvent = true;
                $this->lastObjectType = 'shipping';
                $this->lastObjectId = $expeditionResult;
                $this->log("handleOrderFulfilled - Expedition #" . $expeditionResult . " created for order #" . $dolibarrOrderId, LOG_INFO);
            }
        }

        // ====================================================================
        // Story 40.1 : PERSISTANCE ÉVÉNEMENTS FULFILLMENT (orthogonal Epic 11)
        // Activé par flag DOLI2SHOP_FETCH_FULFILLMENT_EVENTS (défaut=0)
        // Les FulfillmentEvents (timeline) sont persistés par le catchup CRON
        // (ShopifyFulfillmentCatchupCron) dans llx_doli2shop_fulfillment_events,
        // qui est l'unique source pour la timeline affichée dans la fiche commande :
        // la relecture du webhook (2.6.3) n'en lit PAS (`includeEvents = false`, coût).
        // ====================================================================

        // Tracking info saved as note (preserved as fallback and informational)
        $noteLines = array();
        foreach ($fulfillments as $fulfillment) {
            $trackingInfo = array();
            if (!empty($fulfillment['tracking_number'])) {
                $trackingInfo[] = 'tracking=' . $fulfillment['tracking_number'];
            }
            if (!empty($fulfillment['tracking_url'])) {
                $trackingInfo[] = 'url=' . $fulfillment['tracking_url'];
            }
            if (!empty($fulfillment['tracking_company'])) {
                $trackingInfo[] = 'carrier=' . $fulfillment['tracking_company'];
            }
            if (!empty($trackingInfo)) {
                $noteLines[] = '[Shopify fulfillment: ' . implode(', ', $trackingInfo) . ' - ' . date('Y-m-d H:i:s') . ']';
            }
        }

        if (!empty($noteLines)) {
            // FIX v2.2.2: Re-fetch l'objet commande avant update() pour éviter d'écraser
            // le statut mis à jour par expedition->setClosed() → order->cloture()
            // (Bug "stale object" : l'objet en mémoire avait encore fk_statut=1 alors que
            // la BDD avait déjà fk_statut=3 après clôture via l'expédition)
            $order->fetch($dolibarrOrderId);

            $order->note_private = (!empty($order->note_private) ? $order->note_private . "\n" : '')
                . implode("\n", $noteLines);
            $order->update($user);
            $this->wroteDuringEvent = true;
            $this->log("handleOrderFulfilled - Tracking info saved for order ID=" . $dolibarrOrderId, LOG_INFO);
        }

        $this->log("handleOrderFulfilled - Order ID=" . $dolibarrOrderId . " fulfillment updated: " . $fulfillmentStatus, LOG_INFO);

        // Si la création d'expédition a échoué, retourner -1 pour que WebhookProcessCron retente (max 5 tries)
        // La note de tracking et le statut fulfillment sont déjà sauvegardés (non perdus au retry)
        if ($expeditionFailed) {
            return -1;
        }

        return 1;
    }

    /**
     * Update tracking info on an existing expedition if fulfillment is already processed
     * but tracking has changed (Story 11.1)
     *
     * @param  Commande $order       Dolibarr order object
     * @param  array    $fulfillment Shopify fulfillment data
     * @param  User     $user        Dolibarr user object
     * @return bool     true if an expedition was updated, false otherwise
     */
    private function updateExpeditionTracking($order, $fulfillment, $user)
    {
        global $conf;

        // 2.6.3 : numéro et URL saisis chez Shopify, NEUTRALISÉS avant comparaison ET écriture (la valeur comparée
        // est la valeur écrite : pas de réécriture perpétuelle). URL non http(s) : ignorée (journal sans la valeur).
        $rawTrackingUrl = $fulfillment['tracking_url'] ?? '';
        $fulfillment = doli2shopNeutralizeFulfillmentTracking(is_array($fulfillment) ? $fulfillment : array());
        $newTrackingNumber = $fulfillment['tracking_number'] ?? '';
        $newTrackingUrl = $fulfillment['tracking_url'] ?? '';
        $fulfillmentId = doli2shopNeutralizeExternalText($fulfillment['id'] ?? '', 100, true);
        if (is_scalar($rawTrackingUrl) && (string) $rawTrackingUrl !== '' && $newTrackingUrl === '') {
            $this->log("updateExpeditionTracking - Tracking URL ignored (not a valid http(s) link) for order ID=" . (int) $order->id, LOG_WARNING);
        }

        if (empty($newTrackingNumber) && empty($fulfillmentId)) {
            return false;
        }

        dol_include_once('/expedition/class/expedition.class.php');

        // Chercher les expéditions liées à cette commande
        // v2.2.2 — Retrait de e.tracking_url : la colonne n'existe pas dans llx_expedition
        // (Dolibarr stocke tracking_url comme propriété calculée, pas comme colonne SQL).
        // tracking_url est lu plus tard via Expedition::fetch() si besoin.
        $sql = "SELECT e.rowid, e.tracking_number, e.note_private"
            . " FROM " . MAIN_DB_PREFIX . "expedition e"
            . " INNER JOIN " . MAIN_DB_PREFIX . "element_element ee"
            . "   ON ee.fk_target = e.rowid AND ee.targettype = 'shipping'"
            . " WHERE ee.sourcetype = 'commande' AND ee.fk_source = " . ((int) $order->id)
            . " AND e.entity = " . ((int) $conf->entity);
        $resql = $this->db->query($sql);

        if (!$resql) {
            $this->log("updateExpeditionTracking - SQL error: " . $this->db->lasterror(), LOG_WARNING);
            return false;
        }

        while ($obj = $this->db->fetch_object($resql)) {
            // Match par fulfillment_id dans note_private : marqueur DÉLIMITÉ (2.6.5 : `12` ne retrouve plus `123`)
            $matchesFulfillment = (!empty($fulfillmentId)
                && ExpeditionAdoption::noteHasFulfillmentMarker($obj->note_private, $fulfillmentId));

            if ($matchesFulfillment && $obj->tracking_number !== $newTrackingNumber) {
                // Tracking a changé → mettre à jour
                $expedition = new Expedition($this->db);
                $expedition->fetch($obj->rowid);
                $oldTracking = $expedition->tracking_number;
                $expedition->tracking_number = $newTrackingNumber;
                $expedition->tracking_url = $newTrackingUrl;
                // 2.6.5 : expédition ADOPTÉE (créée à la main) : la ligne de suivi de la note publique (lue par le bon de livraison)
                // suit le nouveau numéro (remplacée, jamais dupliquée). Une expédition créée par le module n'a pas de note publique.
                if (ExpeditionAdoption::noteIsAdopted($obj->note_private)) {
                    $trackingCompanyForNote = (string) ($fulfillment['tracking_company'] ?? '');
                    $expedition->note_public = ExpeditionAdoption::mergePublicTrackingNote(
                        (string) $expedition->note_public,
                        // ancienne ligne retrouvée par son NUMÉRO (le transporteur a pu changer en même temps que le suivi)
                        ExpeditionAdoption::findTrackingLineByNumber((string) $expedition->note_public, (string) $oldTracking),
                        ExpeditionAdoption::buildPublicTrackingLine($trackingCompanyForNote, $newTrackingNumber)
                    );
                }
                // 2.6.5 (H1) : fetch() ne charge pas `fk_user_valid`, update() le réécrit (NULL) sur 18, 23 et 24 : restauré avant l'écriture
                ExpeditionAdoption::restoreValidationAuthor($this->db, $expedition, (int) $conf->entity);
                $result = $expedition->update($user);

                if ($result >= 0) {
                    $this->log("updateExpeditionTracking - Tracking updated for expedition #" . $obj->rowid
                        . " (old=" . $oldTracking . " new=" . $newTrackingNumber . ")", LOG_INFO);
                    $this->db->free($resql);
                    return true;
                } else {
                    $this->log("updateExpeditionTracking - Failed to update tracking for expedition #"
                        . $obj->rowid . ": " . $expedition->error, LOG_WARNING);
                    $this->db->free($resql);
                    return false;
                }
            }

            // Match par tracking identique → rien à faire (idempotent)
            if (!empty($obj->tracking_number) && $obj->tracking_number === $newTrackingNumber) {
                $this->db->free($resql);
                return false; // Pas de changement
            }
        }

        $this->db->free($resql);
        return false; // Pas d'expédition trouvée
    }

    /**
     * Rowid de la boutique routée (0 = chemin historique, aucune boutique résolue).
     *
     * @return int
     */
    private function currentStoreIdForOrderMapping()
    {
        return (int) ($this->currentStore->rowid ?? 0);
    }

    /**
     * Filtre `fk_store` du mapping des commandes (`llx_doli2shop_orders.fk_store`, review 18/10, par cohérence avec le
     * mapping produit) : la commande doit appartenir à la boutique ROUTÉE. Boutique par défaut : `IN (0, X)` (lignes
     * legacy) ; secondaire : strict `= X` ; aucune boutique résolue : aucun filtre (règle de CLAUDE.dolibarr.md §14).
     *
     * @return string '' ou ' AND fk_store ...'
     */
    private function buildRoutedOrderStoreFilter()
    {
        $storeId = $this->currentStoreIdForOrderMapping();
        if ($storeId <= 0) {
            return '';
        }
        return doli2shopBuildStoreScopedSqlFilter($storeId, empty($this->currentStore->is_default), 'fk_store');
    }

    /**
     * Écrit `dolOrderFulfillment` depuis le statut RELU. Une valeur vide (statut relu ni FULFILLED ni
     * PARTIALLY_FULFILLED : IN_PROGRESS, ON_HOLD…) n'écrase JAMAIS une valeur existante.
     *
     * @param  string $shopifyOrderId     Identifiant Shopify
     * @param  string $fulfillmentStatus  Valeur mappée ('fulfilled', 'partial' ou '')
     * @return bool                       true si une écriture a été tentée avec succès
     */
    private function writeReadFulfillmentStatus($shopifyOrderId, $fulfillmentStatus)
    {
        global $conf;

        if ($fulfillmentStatus === '') {
            return false;
        }
        $sql = "UPDATE " . MAIN_DB_PREFIX . "doli2shop_orders SET";
        $sql .= " dolOrderFulfillment = '" . $this->db->escape($fulfillmentStatus) . "'";
        $sql .= " WHERE shopifyOrderId = '" . $this->db->escape($shopifyOrderId) . "'";
        $sql .= " AND entity = " . ((int) $conf->entity);
        $sql .= $this->buildRoutedOrderStoreFilter();

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("handleOrderFulfilled - SQL error updating fulfillment status: " . $this->db->lasterror(), LOG_WARNING);
            return false;
        }
        return true;
    }

    /**
     * Find Dolibarr order ID from Shopify order ID
     *
     * @param string $shopifyOrderId Shopify order ID
     * @return int|false Dolibarr order ID or false if not found
     */
    private function findDolibarrOrderId($shopifyOrderId)
    {
        global $conf;

        $sql = "SELECT fk_commande FROM " . MAIN_DB_PREFIX . "doli2shop_orders";
        $sql .= " WHERE shopifyOrderId = '" . $this->db->escape($shopifyOrderId) . "'";
        $sql .= " AND entity = " . ((int) $conf->entity);
        $sql .= $this->buildRoutedOrderStoreFilter();
        $sql .= $this->currentStoreIdForOrderMapping() > 0 ? " ORDER BY fk_store DESC LIMIT 1" : "";

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("findDolibarrOrderId - SQL error: " . $this->db->lasterror(), LOG_ERR);
            return false;
        }

        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);

        if ($obj && $obj->fk_commande > 0) {
            return (int) $obj->fk_commande;
        }

        return false;
    }
}
