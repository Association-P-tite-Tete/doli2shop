<?php
/**
 * @file        class/webhookstateverifier.class.php
 * @brief       Relecture chez Shopify de l'état d'un objet avant toute écriture déclenchée par un webhook
 *
 * Story webhooks-etat-relu-avant-ecriture (2.6.3, audit de sécurité du 16/10/2026, périmètre A). Le corps d'un webhook
 * (et son en-tête `X-Shopify-Topic`) ne sont pas dignes de foi : le HMAC est un secret COMMUN à toutes les installations.
 * Les handlers n'en tirent donc qu'un IDENTIFIANT d'objet ; tout état écrit dans Dolibarr vient de cette classe, qui
 * relit l'objet avec le jeton de la boutique ROUTÉE (jamais celui d'une autre).
 *
 * Contrat commun : chaque lecture rend `array('result' => 'ok'|'not_found'|'error', 'data' => …, 'message' => string)`.
 * - `ok`        : réponse valide, objet présent ;
 * - `not_found` : réponse VALIDE, sans erreur, dont l'objet est `null` ;
 * - `error`     : tout le reste (exception, `errors` GraphQL, limitation, réponse sans `data`, identifiant invalide) :
 *                 jamais lu comme « absent », jamais de décision d'écriture dessus.
 * Les identifiants sont convertis en GID par la classe (valeurs strictement numériques) et passés en VARIABLE
 * GraphQL, jamais concaténés dans le texte de la requête. Le coût de chaque lecture (`extensions.cost`) est journalisé
 * en LOG_DEBUG quand Shopify le renvoie.
 *
 * Story remboursement-shopify-avoir-et-retour-stock (2.6.3) : fetchOrderRefunds() relit en UNE requête l'état de la commande
 * et ses remboursements (lignes, port, ajustements, transactions) ; fetchRefundedOrdersSince() liste LÉGÈREMENT les
 * commandes remboursées modifiées depuis un curseur (passage du cron de rattrapage).
 *
 * Évolution prévue (story webhooks-413-trop-gros-reprise, D6) : la relecture forcée réutilise ces lectures telles
 * quelles, sur un identifiant seul — voir OrderWebhookHandler::needsReadback() (paramètre `$forceReadback`).
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.14
 * @since       2.6.3
 * @link        https://doli2shop.ptitetete.org
 */

// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}

require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/shopifyapi.class.php';
require_once dirname(__FILE__) . '/shopifyfulfillmentfetcher.class.php';
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php'; // doli2shopNeutralizeExternalText() (2.6.3 : remboursements)
dol_include_once('/doli2shop/class/shopifyordermanager.class.php');

class WebhookStateVerifier
{
    use LoggerTrait;

    const RESULT_OK = 'ok';
    const RESULT_NOT_FOUND = 'not_found';
    const RESULT_ERROR = 'error';

    /** Champs lus sur la commande : relecture LÉGÈRE, sans lignes de commande ni événements. */
    const ORDER_FIELDS = 'id name createdAt cancelledAt cancelReason displayFinancialStatus displayFulfillmentStatus note tags paymentGatewayNames';

    /** @var object */
    private $db;

    /** @var object|null Boutique routée (null = chemin historique : constantes DOLI2SHOP_*) */
    private $store;

    /** @var object|null ShopifyApi, construite à la première lecture */
    private $shopifyApi;

    /** @var array<string,bool|null> Scopes accordés, mémorisés pour la durée de la requête PHP (clé : boutique|scope) */
    private static $scopeCache = array();

    /**
     * @param object      $db         Database handler
     * @param object|null $store      Boutique routée (StoreService) ; null = chemin historique
     * @param object|null $shopifyApi API déjà construite (test) ; sinon construite avec le jeton de `$store`
     */
    public function __construct($db, $store = null, $shopifyApi = null)
    {
        $this->db = $db;
        $this->store = $store;
        $this->shopifyApi = $shopifyApi;
    }

    /**
     * Boutique dont le jeton sert aux relectures.
     *
     * @return object|null
     */
    public function getStore()
    {
        return $this->store;
    }

    /**
     * Construit l'API avec le jeton de LA boutique routée (`forStore`), ou avec les constantes quand `store` est null.
     *
     * @param  object      $db    Database handler
     * @param  object|null $store Boutique routée
     * @return ShopifyApi
     */
    protected function createShopifyApi($db, $store)
    {
        if ($store !== null) {
            return ShopifyApi::forStore($db, $store);
        }
        return new ShopifyApi($db);
    }

    /**
     * @return object ShopifyApi
     */
    private function getApi()
    {
        if ($this->shopifyApi === null) {
            $this->shopifyApi = $this->createShopifyApi($this->db, $this->store);
        }
        return $this->shopifyApi;
    }

    /**
     * Relit l'état d'une commande : annulation, motif, statut financier et d'expédition, note, tags, passerelle.
     *
     * `data` (si ok) : id, name, created_at, cancelled_at (null si non annulée), cancel_reason (minuscules, comme le
     * webhook REST), financial_status et fulfillment_status (valeurs GraphQL, en majuscules), note (null si absente),
     * tags (tableau), payment_gateway_names (tableau).
     *
     * @param  mixed $shopifyOrderId Identifiant numérique ou GID de commande
     * @return array{result:string, data:?array, message:string}
     */
    public function fetchOrderState($shopifyOrderId)
    {
        $gid = ShopifyOrderManager::buildOrderGid($shopifyOrderId);
        if ($gid === null) {
            return $this->read(self::RESULT_ERROR, null, 'identifiant de commande invalide');
        }

        try {
            $response = $this->getApi()->executeGraphQL(array(
                'query' => ShopifyOrderManager::buildOrderByIdQuery(self::ORDER_FIELDS),
                'variables' => array('id' => $gid),
            ));
        } catch (\Throwable $e) {
            $this->log("fetchOrderState - API exception for " . $gid . ": " . $e->getMessage(), LOG_WARNING);
            return $this->read(self::RESULT_ERROR, null, 'exception API : ' . $e->getMessage());
        }
        $this->logCost('fetchOrderState', $gid, $response);

        $fetch = ShopifyOrderManager::classifyOrderByIdResponse($response);
        if ($fetch['kind'] === 'not_found') {
            return $this->read(self::RESULT_NOT_FOUND, null, 'commande introuvable chez Shopify');
        }
        if ($fetch['kind'] !== 'ok') {
            $this->log("fetchOrderState - unusable response for " . $gid . ": " . $fetch['message'], LOG_WARNING);
            return $this->read(self::RESULT_ERROR, null, $fetch['message']);
        }

        return $this->read(self::RESULT_OK, $this->normalizeOrderNode($fetch['node']), '');
    }

    /**
     * Taille de la liste `Order.refunds` (liste simple, sans pagination) : atteinte = lecture incomplète = erreur. Requête LÉGÈRE :
     * seuls `id legacyResourceId createdAt` sont demandés (coût demandé ~ 2 + 50 x 1).
     */
    const REFUNDS_PAGE_SIZE = 50;

    /** Garde-fou de boucle de pagination d'UN remboursement (pages de lignes / ports / ajustements / transactions). */
    const REFUND_DETAIL_MAX_PAGES = 40;

    /** Valeurs de `RefundLineItemRestockType` reconnues (liste fermée, normalisées en majuscules) ; tout le reste = NO_RESTOCK. */
    const RESTOCK_TYPES = array('NO_RESTOCK', 'CANCEL', 'RETURN', 'LEGACY_RESTOCK');

    /**
     * Requête 1 : état de la commande et LISTE LÉGÈRE de ses remboursements. Coût DEMANDÉ (formule documentée par Shopify,
     * https://shopify.dev/docs/api/usage/limits#cost-calculation : scalaire 0, objet 1, connexion 2 + first x coût des enfants,
     * plafond de 1000 par requête) : voir WebhookStateVerifierRefundTest::testRequestedCostOfEveryQueryStaysUnderTheMargin().
     * Noms de champs à VÉRIFIER sur une boutique de développement avant la release (API `2026-07`).
     */
    const REFUNDS_FIELDS = 'taxesIncluded
        refunds(first: 50) { id legacyResourceId createdAt }';

    /**
     * Requête 2, UNE PAR REMBOURSEMENT : `node(id:)` avec toutes les sous-connexions PAGINÉES (`after`, `pageInfo`), suivies
     * jusqu'au bout par readRefundDetail(). `restockType` (énumération `RefundLineItemRestockType` : NO_RESTOCK, CANCEL, RETURN,
     * LEGACY_RESTOCK ; champ scalaire, coût demandé inchangé) est lu par ligne pour le retour en stock physique (story
     * remboursement-shopify-retour-stock-physique) ; à VÉRIFIER sur une boutique de développement (API `2026-07`).
     */
    const REFUND_DETAIL_QUERY = 'query($id: ID!, $lineAfter: String, $shipAfter: String, $adjAfter: String, $txAfter: String) {
        node(id: $id) { ... on Refund {
            id
            legacyResourceId
            createdAt
            refundLineItems(first: 25, after: $lineAfter) {
                edges { node {
                    quantity
                    restockType
                    lineItem { id sku title variant { id } product { id } }
                    subtotalSet { shopMoney { amount currencyCode } }
                    totalTaxSet { shopMoney { amount currencyCode } }
                } }
                pageInfo { hasNextPage endCursor }
            }
            refundShippingLines(first: 5, after: $shipAfter) {
                edges { node {
                    subtotalAmountSet { shopMoney { amount currencyCode } }
                    taxAmountSet { shopMoney { amount currencyCode } }
                } }
                pageInfo { hasNextPage endCursor }
            }
            orderAdjustments(first: 5, after: $adjAfter) {
                edges { node {
                    amountSet { shopMoney { amount currencyCode } }
                    taxAmountSet { shopMoney { amount currencyCode } }
                    reason
                } }
                pageInfo { hasNextPage endCursor }
            }
            transactions(first: 10, after: $txAfter) {
                edges { node { id kind status processedAt gateway amountSet { shopMoney { amount currencyCode } } } }
                pageInfo { hasNextPage endCursor }
            }
        } }
    }';

    /**
     * Relit l'état de la commande ET ses remboursements : UNE requête légère (liste des remboursements), puis UNE lecture
     * détaillée par remboursement (`node(id:)`, sous-connexions paginées jusqu'au bout). Même classification `ok/not_found/error`
     * que fetchOrderState().
     *
     * `data` (si ok) : array(
     *   'order'          => état normalisé (mêmes clés que fetchOrderState()),
     *   'taxes_included' => bool,
     *   'refunds'        => liste (ordre chronologique) de array(
     *        'id' (numérique, `legacyResourceId`), 'created_at',
     *        'lines'        => [array(quantity, variant_id, product_id, sku, title, subtotal, tax, currency)],
     *        'shipping'     => [array(subtotal, tax, currency)],
     *        'adjustments'  => [array(amount, tax, reason)],
     *        'transactions' => [array(id, kind, status, processed_at, amount, currency, gateway)],
     *        'detail_skipped' => bool),
     * )
     * Un remboursement listé dans `$skipDetailIds` (déjà réglé au registre) n'est PAS relu en détail : entrée minimale
     * (`detail_skipped`). Une pagination qui ne se termine pas (40 pages), une réponse illisible : `error` (transitoire),
     * jamais d'écriture dessus. Textes (SKU, titre, passerelle) neutralisés. `taxesIncluded` non booléen : `error`.
     *
     * @param  mixed    $shopifyOrderId Identifiant numérique ou GID de commande
     * @param  string[] $skipDetailIds  Identifiants numériques de remboursement à ne pas relire en détail
     * @return array{result:string, data:?array, message:string}
     */
    public function fetchOrderRefunds($shopifyOrderId, array $skipDetailIds = array())
    {
        $gid = ShopifyOrderManager::buildOrderGid($shopifyOrderId);
        if ($gid === null) {
            return $this->read(self::RESULT_ERROR, null, 'identifiant de commande invalide');
        }

        try {
            $response = $this->getApi()->executeGraphQL(array(
                'query' => ShopifyOrderManager::buildOrderByIdQuery(self::ORDER_FIELDS . ' ' . self::REFUNDS_FIELDS),
                'variables' => array('id' => $gid),
            ));
        } catch (\Throwable $e) {
            $this->log("fetchOrderRefunds - API exception for " . $gid . ": " . doli2shopNeutralizeForLog($e->getMessage()), LOG_WARNING);
            return $this->read(self::RESULT_ERROR, null, 'exception API : ' . $e->getMessage());
        }
        $this->logCost('fetchOrderRefunds', $gid, $response);

        $fetch = ShopifyOrderManager::classifyOrderByIdResponse($response);
        if ($fetch['kind'] === 'not_found') {
            return $this->read(self::RESULT_NOT_FOUND, null, 'commande introuvable chez Shopify');
        }
        if ($fetch['kind'] !== 'ok') {
            $this->log("fetchOrderRefunds - unusable response for " . $gid . ": " . $fetch['message'], LOG_WARNING);
            return $this->read(self::RESULT_ERROR, null, $fetch['message']);
        }

        $node = $fetch['node'];
        if (!isset($node->taxesIncluded) || !is_bool($node->taxesIncluded)) {
            return $this->readOrderError('taxesIncluded absent ou invalide (montants TTC ou HT indéterminés)');
        }
        if (!isset($node->refunds) || !is_array($node->refunds)) {
            return $this->readOrderError('réponse inexploitable (refunds absent)');
        }
        if (count($node->refunds) >= self::REFUNDS_PAGE_SIZE) {
            return $this->readOrderError('liste de remboursements incomplète (plafond de ' . self::REFUNDS_PAGE_SIZE . ' atteint)');
        }

        $skip = array_map('strval', $skipDetailIds);
        $refunds = array();
        foreach ($node->refunds as $listed) {
            $legacyId = (is_object($listed) && isset($listed->legacyResourceId) && is_scalar($listed->legacyResourceId)) ? (string) $listed->legacyResourceId : '';
            $refundGid = (is_object($listed) && isset($listed->id) && is_string($listed->id)) ? $listed->id : '';
            if (!preg_match('/^[1-9][0-9]*$/', $legacyId) || !preg_match('#^gid://shopify/Refund/[1-9][0-9]*$#', $refundGid)) {
                return $this->readOrderError('identifiant de remboursement illisible');
            }
            if (in_array($legacyId, $skip, true)) {
                $refunds[] = array('id' => $legacyId, 'created_at' => (isset($listed->createdAt) && is_string($listed->createdAt)) ? $listed->createdAt : '',
                    'lines' => array(), 'shipping' => array(), 'adjustments' => array(), 'transactions' => array(), 'detail_skipped' => true);
                continue;
            }
            $detail = $this->readRefundDetail($refundGid);
            if (is_string($detail)) {
                $this->log("fetchOrderRefunds - unusable refund for " . $gid . ": " . doli2shopNeutralizeForLog($detail), LOG_WARNING);
                return (preg_match('/^(pagination|sous-connexion)|illisible/', $detail) === 1) ? $this->readOrderError($detail) : $this->read(self::RESULT_ERROR, null, $detail);
            }
            $normalized = $this->normalizeRefundNode($detail);
            if (is_string($normalized)) {
                $this->log("fetchOrderRefunds - unusable refund for " . $gid . ": " . doli2shopNeutralizeForLog($normalized), LOG_WARNING);
                return $this->readOrderError($normalized);
            }
            $normalized['detail_skipped'] = false;
            $refunds[] = $normalized;
        }
        usort($refunds, function ($a, $b) {
            $cmp = strcmp((string) $a['created_at'], (string) $b['created_at']);
            return $cmp !== 0 ? $cmp : strcmp(str_pad($a['id'], 20, '0', STR_PAD_LEFT), str_pad($b['id'], 20, '0', STR_PAD_LEFT));
        });

        return $this->read(self::RESULT_OK, array(
            'order' => $this->normalizeOrderNode($node),
            'taxes_included' => $node->taxesIncluded,
            'refunds' => $refunds,
        ), '');
    }

    /**
     * Lit UN remboursement par `node(id:)` en suivant les pages de chaque sous-connexion (`after` / `pageInfo`) jusqu'au bout.
     *
     * @param  string $refundGid `gid://shopify/Refund/<n>`
     * @return object|string Nœud fusionné (toutes les arêtes, `hasNextPage` faux) ou message d'erreur
     */
    private function readRefundDetail($refundGid)
    {
        $names = array('refundLineItems' => 'lineAfter', 'refundShippingLines' => 'shipAfter', 'orderAdjustments' => 'adjAfter', 'transactions' => 'txAfter');
        $cursors = array();
        $merged = null;
        $edges = array('refundLineItems' => array(), 'refundShippingLines' => array(), 'orderAdjustments' => array(), 'transactions' => array());
        $open = array_fill_keys(array_keys($names), true);

        for ($page = 1; $page <= self::REFUND_DETAIL_MAX_PAGES; $page++) {
            $variables = array('id' => $refundGid);
            foreach ($names as $connection => $variable) {
                if (isset($cursors[$connection])) {
                    $variables[$variable] = $cursors[$connection];
                }
            }
            try {
                $response = $this->getApi()->executeGraphQL(array('query' => self::REFUND_DETAIL_QUERY, 'variables' => $variables));
            } catch (\Throwable $e) {
                return 'exception API : ' . $e->getMessage();
            }
            $this->logCost('fetchOrderRefunds.detail', $refundGid, $response);
            if (is_object($response) && !empty($response->errors)) {
                return (string) json_encode($response->errors);
            }
            $refundNode = (is_object($response) && isset($response->data->node) && is_object($response->data->node)) ? $response->data->node : null;
            if ($refundNode === null || !isset($refundNode->legacyResourceId)) {
                return 'remboursement ' . $refundGid . ' illisible (node absent)';
            }
            if ($merged === null) {
                $merged = $refundNode;
            }
            $anyOpen = false;
            foreach ($names as $connection => $variable) {
                if (!$open[$connection]) {
                    continue;
                }
                $conn = isset($refundNode->$connection) ? $refundNode->$connection : null;
                if (!is_object($conn) || !isset($conn->edges) || !is_array($conn->edges)) {
                    return 'sous-connexion ' . $connection . ' absente du remboursement ' . $refundGid;
                }
                foreach ($conn->edges as $edge) {
                    $edges[$connection][] = $edge;
                }
                if (!empty($conn->pageInfo->hasNextPage) && isset($conn->pageInfo->endCursor) && is_string($conn->pageInfo->endCursor) && $conn->pageInfo->endCursor !== '') {
                    $cursors[$connection] = $conn->pageInfo->endCursor;
                    $anyOpen = true;
                } else {
                    $open[$connection] = false;
                }
            }
            if (!$anyOpen) {
                foreach ($names as $connection => $variable) {
                    $merged->$connection = (object) array('edges' => $edges[$connection], 'pageInfo' => (object) array('hasNextPage' => false, 'endCursor' => null));
                }
                return $merged;
            }
        }
        return 'pagination du remboursement ' . $refundGid . ' non terminée après ' . self::REFUND_DETAIL_MAX_PAGES . ' pages';
    }

    /**
     * Liste LÉGÈRE d'une page de commandes remboursées modifiées depuis `$sinceIso`, triées par `updatedAt` CROISSANT
     * (passage de remboursements du cron de rattrapage). Ne lit que `id updatedAt refunds { legacyResourceId }` : le
     * filtrage sur les remboursements déjà traités se fait en local, la relecture détaillée (fetchOrderRefunds) ne
     * porte que sur les commandes à remboursement inconnu. La requête de recherche est une VARIABLE GraphQL.
     *
     * `data` (si ok) : array('orders' => [array(id, updated_at, refund_ids[])], 'has_next' => bool, 'end_cursor' => ?string).
     * Une entrée inexploitable rend `error` (jamais une avance de curseur sur une réponse incertaine).
     *
     * @param  string      $sinceIso  Date UTC `YYYY-MM-DDTHH:MM:SSZ` (curseur)
     * @param  string|null $afterCursor Curseur de pagination (`pageInfo.endCursor`)
     * @param  int         $first     Taille de page (1 à 50)
     * @return array{result:string, data:?array, message:string}
     */
    public function fetchRefundedOrdersSince($sinceIso, $afterCursor = null, $first = 50)
    {
        if (!is_string($sinceIso) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $sinceIso)) {
            return $this->read(self::RESULT_ERROR, null, 'date de curseur invalide');
        }
        $first = max(1, min(50, (int) $first));
        $searchQuery = "updated_at:>='" . $sinceIso . "' AND (financial_status:partially_refunded OR financial_status:refunded)";

        $variables = array('query' => $searchQuery, 'first' => $first);
        if (is_string($afterCursor) && $afterCursor !== '') {
            $variables['after'] = $afterCursor;
        }

        try {
            $response = $this->getApi()->executeGraphQL(array(
                'query' => 'query($query: String!, $first: Int!, $after: String) {
                    orders(first: $first, after: $after, query: $query, sortKey: UPDATED_AT, reverse: false) {
                        edges { node { id updatedAt tags refunds { legacyResourceId } } }
                        pageInfo { hasNextPage endCursor }
                    }
                }',
                'variables' => $variables,
            ));
        } catch (\Throwable $e) {
            $this->log("fetchRefundedOrdersSince - API exception: " . $e->getMessage(), LOG_WARNING);
            return $this->read(self::RESULT_ERROR, null, 'exception API : ' . $e->getMessage());
        }
        $this->logCost('fetchRefundedOrdersSince', $sinceIso, $response);

        if (is_object($response) && !empty($response->errors)) {
            return $this->read(self::RESULT_ERROR, null, (string) json_encode($response->errors));
        }
        if (!is_object($response) || !isset($response->data->orders->edges) || !is_array($response->data->orders->edges)
            || !isset($response->data->orders->pageInfo) || !is_object($response->data->orders->pageInfo)) {
            return $this->read(self::RESULT_ERROR, null, 'réponse inexploitable (sans data.orders)');
        }

        $orders = array();
        foreach ($response->data->orders->edges as $edge) {
            $orderNode = (is_object($edge) && isset($edge->node) && is_object($edge->node)) ? $edge->node : null;
            $numeric = ($orderNode !== null && isset($orderNode->id) && is_string($orderNode->id)) ? preg_replace('#^gid://shopify/Order/#', '', $orderNode->id) : '';
            if ($orderNode === null || !preg_match('/^[1-9][0-9]*$/', $numeric)
                || !isset($orderNode->updatedAt) || !is_string($orderNode->updatedAt) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $orderNode->updatedAt)
                || !isset($orderNode->refunds) || !is_array($orderNode->refunds)) {
                return $this->read(self::RESULT_ERROR, null, 'réponse inexploitable (commande de la liste illisible)');
            }
            $refundIds = array();
            foreach ($orderNode->refunds as $refundNode) {
                $refundId = (is_object($refundNode) && isset($refundNode->legacyResourceId) && is_scalar($refundNode->legacyResourceId)) ? (string) $refundNode->legacyResourceId : '';
                if (!preg_match('/^[1-9][0-9]*$/', $refundId)) {
                    return $this->read(self::RESULT_ERROR, null, 'réponse inexploitable (identifiant de remboursement illisible)');
                }
                $refundIds[] = $refundId;
            }
            // 2.6.14 (commandes-tag-shopify-exclusion-import, D12) : tags de la commande (tableau de chaînes) pour écarter une
            // commande exclue par tag ; `tags` absent ou illisible = null (« non exclue »), JAMAIS une erreur de liste.
            $orderTags = null;
            if (isset($orderNode->tags) && is_array($orderNode->tags)) {
                $orderTags = array();
                foreach ($orderNode->tags as $orderTag) {
                    if (is_string($orderTag)) {
                        $orderTags[] = $orderTag;
                    }
                }
            }
            $orders[] = array('id' => $numeric, 'updated_at' => $orderNode->updatedAt, 'refund_ids' => $refundIds, 'tags' => $orderTags);
        }

        $pageInfo = $response->data->orders->pageInfo;
        return $this->read(self::RESULT_OK, array(
            'orders' => $orders,
            'has_next' => !empty($pageInfo->hasNextPage),
            'end_cursor' => (isset($pageInfo->endCursor) && is_string($pageInfo->endCursor)) ? $pageInfo->endCursor : null,
        ), '');
    }

    /**
     * Normalise un remboursement lu. Rend un tableau, ou une CHAÎNE (message d'erreur) si le nœud est inexploitable ou
     * si une sous-connexion n'a pas été lue en entier.
     *
     * @param  mixed $refundNode Nœud `Refund`
     * @return array|string
     */
    private function normalizeRefundNode($refundNode)
    {
        if (!is_object($refundNode)) {
            return 'remboursement illisible';
        }
        $refundId = (isset($refundNode->legacyResourceId) && is_scalar($refundNode->legacyResourceId)) ? (string) $refundNode->legacyResourceId : '';
        if (!preg_match('/^[1-9][0-9]*$/', $refundId)) {
            return 'identifiant de remboursement illisible';
        }

        $connections = array();
        foreach (array('refundLineItems', 'refundShippingLines', 'orderAdjustments', 'transactions') as $name) {
            $connection = isset($refundNode->$name) ? $refundNode->$name : null;
            if (!is_object($connection) || !isset($connection->edges) || !is_array($connection->edges)) {
                return 'sous-connexion ' . $name . ' absente du remboursement ' . $refundId;
            }
            if (!empty($connection->pageInfo->hasNextPage)) {
                return 'sous-connexion ' . $name . ' incomplète (page suivante non lue) pour le remboursement ' . $refundId;
            }
            $connections[$name] = $connection->edges;
        }

        $amount = function ($set) {
            if (is_object($set) && isset($set->shopMoney->amount) && is_numeric($set->shopMoney->amount)) {
                return (float) $set->shopMoney->amount;
            }
            return null;
        };
        $currency = function ($set) {
            return (is_object($set) && isset($set->shopMoney->currencyCode) && is_string($set->shopMoney->currencyCode)) ? strtoupper($set->shopMoney->currencyCode) : '';
        };
        $strip = function ($id, $prefix) {
            return is_string($id) ? preg_replace('#^gid://shopify/' . $prefix . '/#', '', $id) : '';
        };

        $lines = array();
        $restockWarned = false;
        foreach ($connections['refundLineItems'] as $edge) {
            $line = (is_object($edge) && isset($edge->node) && is_object($edge->node)) ? $edge->node : null;
            $subtotal = $line !== null ? $amount($line->subtotalSet ?? null) : null;
            $tax = $line !== null ? $amount($line->totalTaxSet ?? null) : null;
            $quantity = ($line !== null && isset($line->quantity) && is_numeric($line->quantity)) ? (int) $line->quantity : 0;
            if ($line === null || $subtotal === null || $tax === null || $quantity <= 0) {
                return 'ligne de remboursement illisible (remboursement ' . $refundId . ')';
            }
            $lineItem = (isset($line->lineItem) && is_object($line->lineItem)) ? $line->lineItem : null;
            // restockType : comparé à la liste fermée, jamais écrit tel quel ; absent ou inconnu = NO_RESTOCK (aucune remise en stock)
            $restockType = (isset($line->restockType) && is_string($line->restockType)) ? strtoupper(trim($line->restockType)) : '';
            if (!in_array($restockType, self::RESTOCK_TYPES, true)) {
                if (!$restockWarned) { // au plus un WARNING par remboursement
                    $this->log("fetchOrderRefunds - restockType absent or unknown on a line of refund " . $refundId . " (" . doli2shopNeutralizeForLog($restockType, 40) . "): treated as NO_RESTOCK, no stock return", LOG_WARNING);
                    $restockWarned = true;
                }
                $restockType = 'NO_RESTOCK';
            }
            $lines[] = array(
                'quantity' => $quantity,
                'restock_type' => $restockType,
                'variant_id' => ($lineItem !== null && isset($lineItem->variant->id)) ? $strip($lineItem->variant->id, 'ProductVariant') : '',
                'product_id' => ($lineItem !== null && isset($lineItem->product->id)) ? $strip($lineItem->product->id, 'Product') : '',
                'sku' => ($lineItem !== null && isset($lineItem->sku) && is_string($lineItem->sku)) ? doli2shopNeutralizeExternalText($lineItem->sku, 255, true) : '',
                'title' => ($lineItem !== null && isset($lineItem->title) && is_string($lineItem->title)) ? doli2shopNeutralizeExternalText($lineItem->title, 255, true) : '',
                'subtotal' => $subtotal,
                'tax' => $tax,
                'currency' => $currency($line->subtotalSet ?? null),
            );
        }

        $shipping = array();
        foreach ($connections['refundShippingLines'] as $edge) {
            $shippingLine = (is_object($edge) && isset($edge->node) && is_object($edge->node)) ? $edge->node : null;
            $subtotal = $shippingLine !== null ? $amount($shippingLine->subtotalAmountSet ?? null) : null;
            $tax = $shippingLine !== null ? $amount($shippingLine->taxAmountSet ?? null) : null;
            if ($shippingLine === null || $subtotal === null || $tax === null) {
                return 'ligne de port remboursée illisible (remboursement ' . $refundId . ')';
            }
            $shipping[] = array('subtotal' => $subtotal, 'tax' => $tax, 'currency' => $currency($shippingLine->subtotalAmountSet ?? null));
        }

        $adjustments = array();
        foreach ($connections['orderAdjustments'] as $edge) {
            $adjustment = (is_object($edge) && isset($edge->node) && is_object($edge->node)) ? $edge->node : null;
            $adjustmentAmount = $adjustment !== null ? $amount($adjustment->amountSet ?? null) : null;
            if ($adjustment === null || $adjustmentAmount === null) {
                return 'ajustement illisible (remboursement ' . $refundId . ')';
            }
            $adjustmentTax = $amount($adjustment->taxAmountSet ?? null);
            $adjustments[] = array(
                'amount' => $adjustmentAmount,
                'tax' => $adjustmentTax === null ? 0.0 : $adjustmentTax,
                'reason' => (isset($adjustment->reason) && is_string($adjustment->reason)) ? doli2shopNeutralizeExternalText($adjustment->reason, 60, true) : '',
            );
        }

        $transactions = array();
        foreach ($connections['transactions'] as $edge) {
            $transaction = (is_object($edge) && isset($edge->node) && is_object($edge->node)) ? $edge->node : null;
            $transactionAmount = $transaction !== null ? $amount($transaction->amountSet ?? null) : null;
            if ($transaction === null || $transactionAmount === null || !isset($transaction->kind) || !is_string($transaction->kind)
                || !isset($transaction->status) || !is_string($transaction->status)) {
                return 'transaction illisible (remboursement ' . $refundId . ')';
            }
            $transactions[] = array(
                'id' => isset($transaction->id) && is_string($transaction->id) ? $strip($transaction->id, 'OrderTransaction') : '',
                'kind' => strtolower($transaction->kind), // minuscules (refund, success, pending…) : même forme que le webhook REST
                'status' => strtolower($transaction->status),
                'processed_at' => (isset($transaction->processedAt) && is_string($transaction->processedAt)) ? $transaction->processedAt : '',
                'amount' => $transactionAmount,
                'currency' => $currency($transaction->amountSet ?? null),
                'gateway' => (isset($transaction->gateway) && is_string($transaction->gateway)) ? doli2shopNeutralizeExternalText($transaction->gateway, 100, true) : '',
            );
        }

        return array(
            'id' => $refundId,
            'created_at' => (isset($refundNode->createdAt) && is_string($refundNode->createdAt)) ? $refundNode->createdAt : '',
            'lines' => $lines,
            'shipping' => $shipping,
            'adjustments' => $adjustments,
            'transactions' => $transactions,
        );
    }

    /**
     * Relit les expéditions actives d'une commande (sans la timeline `events`) : même lecture que le CRON de rattrapage,
     * extraite dans ShopifyFulfillmentFetcher.
     *
     * `data` (si ok) : liste des expéditions non annulées au format REST-like (vide si la commande n'en a aucune).
     *
     * @param  mixed $shopifyOrderId Identifiant numérique ou GID de commande
     * @return array{result:string, data:?array, message:string}
     */
    public function fetchOrderFulfillments($shopifyOrderId)
    {
        $fetcher = $this->createFulfillmentFetcher();
        $read = $fetcher->fetch($this->getApi(), $shopifyOrderId, false);

        if ($read['state'] === ShopifyFulfillmentFetcher::STATE_OK) {
            return $this->read(self::RESULT_OK, $read['fulfillments'], '');
        }
        if ($read['state'] === ShopifyFulfillmentFetcher::STATE_NOT_FOUND) {
            return $this->read(self::RESULT_NOT_FOUND, null, 'commande introuvable chez Shopify');
        }
        return $this->read(self::RESULT_ERROR, null, $read['message']);
    }

    /**
     * Relit l'existence d'un produit. ⚠️ Ici `not_found` est la CONFIRMATION d'une suppression (réponse valide, sans
     * erreur, `product` = null) ; `ok` signifie que le produit existe encore. N'utilise PAS ShopifyApi::getProductStatus(),
     * dont le `null` confond « inexistant » et « erreur ».
     *
     * @param  mixed $shopifyProductId Identifiant numérique ou GID de produit
     * @return array{result:string, data:?array, message:string} `data` (si ok) : array('id' => GID)
     */
    public function fetchProductExists($shopifyProductId)
    {
        if (!is_scalar($shopifyProductId)) {
            return $this->read(self::RESULT_ERROR, null, 'identifiant de produit invalide');
        }
        $numeric = preg_replace('#^gid://shopify/Product/#', '', trim((string) $shopifyProductId));
        if ($numeric === '' || !ctype_digit($numeric) || (int) $numeric <= 0) {
            return $this->read(self::RESULT_ERROR, null, 'identifiant de produit invalide');
        }
        $gid = 'gid://shopify/Product/' . $numeric;

        try {
            $response = $this->getApi()->executeGraphQL(array(
                'query' => 'query($id: ID!) { product(id: $id) { id } }',
                'variables' => array('id' => $gid),
            ));
        } catch (\Throwable $e) {
            $this->log("fetchProductExists - API exception for " . $gid . ": " . $e->getMessage(), LOG_WARNING);
            return $this->read(self::RESULT_ERROR, null, 'exception API : ' . $e->getMessage());
        }
        $this->logCost('fetchProductExists', $gid, $response);

        if (is_object($response) && !empty($response->errors)) {
            return $this->read(self::RESULT_ERROR, null, (string) json_encode($response->errors));
        }
        if (!is_object($response) || !isset($response->data) || !is_object($response->data) || !property_exists($response->data, 'product')) {
            return $this->read(self::RESULT_ERROR, null, 'réponse inexploitable (sans data.product)');
        }
        if ($response->data->product === null) {
            return $this->read(self::RESULT_NOT_FOUND, null, 'produit introuvable chez Shopify');
        }
        if (!is_object($response->data->product)) {
            return $this->read(self::RESULT_ERROR, null, 'réponse inexploitable (product de type inattendu)');
        }

        return $this->read(self::RESULT_OK, array('id' => (string) ($response->data->product->id ?? $gid)), '');
    }

    /**
     * L'application a-t-elle reçu ce scope d'accès sur la boutique routée ? Lecture mémorisée pour la requête PHP.
     *
     * @param  string $handle Scope (ex. `read_all_orders`)
     * @return bool|null true = accordé ; false = non accordé ; null = INDÉTERMINÉ (erreur de lecture : l'appelant ne
     *                   doit rien en conclure, ni « manquant » ni « accordé »)
     */
    public function hasAccessScope($handle)
    {
        $cacheKey = (isset($this->store->rowid) ? (int) $this->store->rowid : 0) . '|' . (isset($this->store->shop_domain) ? $this->store->shop_domain : '') . '|' . $handle;
        if (array_key_exists($cacheKey, self::$scopeCache)) {
            return self::$scopeCache[$cacheKey];
        }

        try {
            $response = $this->getApi()->executeGraphQL(array(
                'query' => 'query { app { installation { accessScopes { handle } } } }',
            ));
        } catch (\Throwable $e) {
            $this->log("hasAccessScope - API exception: " . $e->getMessage(), LOG_WARNING);
            return null;
        }

        if (is_object($response) && !empty($response->errors)) {
            return null;
        }
        if (!is_object($response) || !isset($response->data->app->installation->accessScopes) || !is_array($response->data->app->installation->accessScopes)) {
            return null;
        }

        $granted = false;
        foreach ($response->data->app->installation->accessScopes as $scope) {
            if (isset($scope->handle) && $scope->handle === $handle) {
                $granted = true;
                break;
            }
        }

        self::$scopeCache[$cacheKey] = $granted;
        return $granted;
    }

    /**
     * Vide la mémoire des scopes (test).
     *
     * @return void
     */
    public static function resetScopeCache()
    {
        self::$scopeCache = array();
    }

    /**
     * Fabrique de la lecture des expéditions (seam de test).
     *
     * @return ShopifyFulfillmentFetcher
     */
    protected function createFulfillmentFetcher()
    {
        return new ShopifyFulfillmentFetcher();
    }

    /**
     * @param  object $node Nœud `order` (stdClass)
     * @return array
     */
    private function normalizeOrderNode($node)
    {
        $tags = array();
        if (isset($node->tags) && is_array($node->tags)) {
            foreach ($node->tags as $tag) {
                if (is_string($tag) && $tag !== '') {
                    $tags[] = $tag;
                }
            }
        }
        $gateways = array();
        if (isset($node->paymentGatewayNames) && is_array($node->paymentGatewayNames)) {
            foreach ($node->paymentGatewayNames as $gateway) {
                if (is_string($gateway) && $gateway !== '') {
                    $gateways[] = $gateway;
                }
            }
        }

        return array(
            'id' => isset($node->id) ? (string) $node->id : '',
            'name' => isset($node->name) ? (string) $node->name : '',
            'created_at' => (isset($node->createdAt) && is_string($node->createdAt)) ? $node->createdAt : '',
            'cancelled_at' => (isset($node->cancelledAt) && is_string($node->cancelledAt) && $node->cancelledAt !== '') ? $node->cancelledAt : null,
            // Même forme que le webhook REST (`cancel_reason` en minuscules : customer, fraud, inventory, declined, other).
            'cancel_reason' => (isset($node->cancelReason) && is_string($node->cancelReason)) ? strtolower($node->cancelReason) : '',
            'financial_status' => (isset($node->displayFinancialStatus) && is_string($node->displayFinancialStatus)) ? $node->displayFinancialStatus : '',
            'fulfillment_status' => (isset($node->displayFulfillmentStatus) && is_string($node->displayFulfillmentStatus)) ? $node->displayFulfillmentStatus : '',
            'note' => (isset($node->note) && is_string($node->note)) ? $node->note : null,
            'tags' => $tags,
            'payment_gateway_names' => $gateways,
        );
    }

    /**
     * Journalise le coût de la requête (`extensions.cost`) quand Shopify le renvoie. Jamais de jeton ni de donnée client.
     *
     * @param  string $method   Méthode appelante
     * @param  string $gid      Identifiant lu
     * @param  mixed  $response Réponse d'executeGraphQL()
     * @return void
     */
    private function logCost($method, $gid, $response)
    {
        $cost = ShopifyFulfillmentFetcher::describeQueryCost($response);
        if ($cost !== null) {
            $this->log($method . " - query cost for " . $gid . ": " . $cost, LOG_DEBUG);
        }
    }

    /**
     * @param  string     $result  RESULT_*
     * @param  array|null $data    Données
     * @param  string     $message Message
     * @return array{result:string, data:?array, message:string}
     */
    /**
     * Erreur PROPRE À LA COMMANDE (réponse déterministe inexploitable : ≥ 50 remboursements, identifiant illisible, pagination
     * qui ne se termine pas, `taxesIncluded` indéterminé…) : `kind` = `order`. Les autres erreurs (exception API, throttling,
     * erreurs GraphQL) sont des pannes GLOBALES, sans `kind`.
     *
     * @param  string $message Message
     * @return array{result:string, data:null, message:string, kind:string}
     */
    private function readOrderError($message)
    {
        return array('result' => self::RESULT_ERROR, 'data' => null, 'message' => (string) $message, 'kind' => 'order');
    }

    private function read($result, $data, $message)
    {
        return array('result' => $result, 'data' => $data, 'message' => (string) $message);
    }
}
