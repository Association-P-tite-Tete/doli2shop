<?php
/**
 * @file        class/shopifyfulfillmentfetcher.class.php
 * @brief       Lecture GraphQL des expéditions (fulfillments) d'une commande Shopify, à ÉTAT EXPLICITE
 *
 * Extraite de ShopifyFulfillmentCatchupCron::fetchShopifyFulfillments() (story webhooks-etat-relu-avant-ecriture,
 * 2.6.3) pour être partagée avec la relecture des webhooks (WebhookStateVerifier). Différences voulues avec
 * l'ancienne méthode privée :
 * - l'identifiant de commande passe en VARIABLE GraphQL (`$id: ID!`), jamais concaténé dans le texte de la requête ;
 * - le résultat porte un état explicite `ok` / `not_found` / `error` : un nœud introuvable n'est plus
 *   indiscernable d'une commande sans expédition (l'ancienne méthode renvoyait `array()` dans les deux cas) ;
 * - `$includeEvents` : le CRON lit la timeline (`events(first: 50)`, coûteuse) ; le webhook ne la lit pas.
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
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php'; // 2.6.3 : neutralisation des textes de suivi saisis chez Shopify

class ShopifyFulfillmentFetcher
{
    use LoggerTrait;

    const STATE_OK = 'ok';
    const STATE_NOT_FOUND = 'not_found';
    const STATE_ERROR = 'error';

    /**
     * Lit les expéditions NON annulées d'une commande, au format REST-like attendu par
     * ShopifyOrderManager::createExpeditionFromFulfillment().
     *
     * - `ok`        : nœud de commande lu ; `fulfillments` = liste des expéditions actives (vide si aucune).
     * - `not_found` : réponse sans erreur dont le nœud est `null` ou n'a pas de champ `fulfillments`.
     * - `error`     : exception, réponse vide, `errors` GraphQL, réponse sans `data`, identifiant invalide.
     *
     * @param  object $shopifyApi     Instance ShopifyApi (jeton de la boutique voulue)
     * @param  mixed  $shopifyOrderId Identifiant numérique ou `gid://shopify/Order/<n>`
     * @param  bool   $includeEvents  Lire aussi la timeline de chaque expédition (`events`)
     * Comptes BRUTS (2.6.12) : `rawFulfillmentCount` = nombre de fulfillments rendus par Shopify AVANT retrait des annulés, et, par
     * fulfillment, `rawLineItemCount` = nombre de lignes lues. La requête est tronquée (`fulfillments(first: 10)`,
     * `fulfillmentLineItems(first: 50)`, sans pagination) : seuls les comptes bruts disent si la lecture est COMPLÈTE (9 actifs + 1 annulé = 10).
     *
     * @return array{state:string, fulfillments:array, message:string, response:mixed, rawFulfillmentCount:int}
     */
    public function fetch($shopifyApi, $shopifyOrderId, $includeEvents)
    {
        $orderGid = ShopifyFulfillmentFetcher::buildOrderGid($shopifyOrderId);
        if ($orderGid === null) {
            return $this->result(self::STATE_ERROR, array(), 'identifiant de commande invalide', null);
        }

        try {
            $response = $shopifyApi->executeGraphQL(array(
                'query' => $this->buildQuery((bool) $includeEvents),
                'variables' => array('id' => $orderGid),
            ));
        } catch (\Throwable $e) {
            $this->log("fetch - API exception for order " . $orderGid . ": " . $e->getMessage(), LOG_ERR);
            return $this->result(self::STATE_ERROR, array(), 'exception API : ' . $e->getMessage(), null);
        }

        $cost = self::describeQueryCost($response);
        if ($cost !== null) {
            $this->log("fetch - query cost for order " . $orderGid . " (events=" . ($includeEvents ? 'yes' : 'no') . "): " . $cost, LOG_DEBUG);
        }

        // executeGraphQL() retourne json_decode($body, false) : convertir en tableau associatif.
        $raw = $response;
        if (is_object($response)) {
            $response = json_decode(json_encode($response), true);
        }

        if (!$response || isset($response['errors'])) {
            $errorMsg = isset($response['errors']) ? json_encode($response['errors']) : 'No response';
            $this->log("fetch - GraphQL error for order " . $orderGid . ": " . $errorMsg, LOG_ERR);
            return $this->result(self::STATE_ERROR, array(), $errorMsg, $raw);
        }

        if (!isset($response['data']) || !is_array($response['data']) || !array_key_exists('node', $response['data'])) {
            // Réponse sans `data.node` (ni erreur) : inexploitable, jamais « introuvable ».
            $this->log("fetch - unusable response (no data.node) for order " . $orderGid, LOG_ERR);
            return $this->result(self::STATE_ERROR, array(), 'réponse inexploitable (sans data.node)', $raw);
        }

        $node = $response['data']['node'];
        if (!$node || !isset($node['fulfillments'])) {
            $this->log("fetch - No order data returned for " . $orderGid, LOG_WARNING);
            return $this->result(self::STATE_NOT_FOUND, array(), 'commande introuvable', $raw);
        }

        $fulfillments = $this->transformFulfillments($node['fulfillments']);

        $this->log("fetch - Found " . count($fulfillments) . " active fulfillments for order " . $orderGid, LOG_DEBUG);

        $result = $this->result(self::STATE_OK, $fulfillments, '', $raw);
        $result['rawFulfillmentCount'] = is_array($node['fulfillments']) ? count($node['fulfillments']) : 0;
        return $result;
    }

    /**
     * Lecture témoin, LECTURE SEULE, d'une boutique (`shop { id }`) : l'API de la boutique répond-elle avec un identifiant de boutique ? Aucune
     * exception, aucune écriture ; sert à distinguer l'échec de lecture d'UNE commande d'une panne de la boutique.
     *
     * @param  object $shopifyApi API de la boutique (executeGraphQL())
     * @return bool
     */
    public static function probeShop($shopifyApi)
    {
        if (!is_object($shopifyApi)) {
            return false;
        }
        try {
            $response = $shopifyApi->executeGraphQL(array('query' => '{ shop { id } }'));
        } catch (\Throwable $e) {
            return false;
        }
        $decoded = is_object($response) ? json_decode(json_encode($response), true) : $response;
        return is_array($decoded) && !isset($decoded['errors']) && !empty($decoded['data']['shop']['id']);
    }

    /**
     * GID Shopify d'une commande depuis un identifiant numérique ou déjà un GID commande ; null si invalide.
     *
     * @param  mixed $shopifyOrderId Identifiant
     * @return string|null
     */
    public static function buildOrderGid($shopifyOrderId)
    {
        if (!is_scalar($shopifyOrderId)) {
            return null; // tableau / objet venu d'un corps de webhook : jamais converti en chaîne
        }
        $numeric = preg_replace('#^gid://shopify/Order/#', '', trim((string) $shopifyOrderId));
        if (!preg_match('/^[1-9][0-9]*$/', $numeric)) {
            return null;
        }
        return 'gid://shopify/Order/' . $numeric;
    }

    /**
     * Coût de la requête, tel que Shopify le renvoie (`extensions.cost`), pour le journal DEBUG ; null si absent.
     *
     * @param  mixed $response Réponse d'executeGraphQL() (objet ou tableau)
     * @return string|null
     */
    public static function describeQueryCost($response)
    {
        $cost = null;
        if (is_object($response) && isset($response->extensions->cost)) {
            $cost = $response->extensions->cost;
        } elseif (is_array($response) && isset($response['extensions']['cost'])) {
            $cost = (object) $response['extensions']['cost'];
        }
        if (!is_object($cost)) {
            return null;
        }
        $requested = isset($cost->requestedQueryCost) ? (string) $cost->requestedQueryCost : '?';
        $actual = isset($cost->actualQueryCost) ? (string) $cost->actualQueryCost : '?';
        return "requestedQueryCost=" . $requested . " actualQueryCost=" . $actual;
    }

    /**
     * @param  string $state        STATE_*
     * @param  array  $fulfillments Expéditions actives
     * @param  string $message      Message (vide si ok)
     * @param  mixed  $response     Réponse brute (pour le coût côté appelant)
     * @return array{state:string, fulfillments:array, message:string, response:mixed, rawFulfillmentCount:int}
     */
    private function result($state, array $fulfillments, $message, $response)
    {
        return array('state' => $state, 'fulfillments' => $fulfillments, 'message' => (string) $message, 'response' => $response, 'rawFulfillmentCount' => 0);
    }

    /**
     * Requête `node(id: $id)` : l'identifiant est une VARIABLE, jamais concaténé.
     *
     * @param  bool $includeEvents Inclure `events(first: 50)`
     * @return string
     */
    private function buildQuery($includeEvents)
    {
        $events = '';
        if ($includeEvents) {
            $events = '
                        events(first: 50) {
                            edges {
                                node {
                                    id
                                    status
                                    happenedAt
                                    estimatedDeliveryAt
                                    message
                                    city
                                    province
                                    zip
                                    country
                                    latitude
                                    longitude
                                }
                            }
                        }';
        }

        return 'query($id: ID!) {
            node(id: $id) {
                ... on Order {
                    id
                    name
                    fulfillments(first: 10) {
                        id
                        status
                        displayStatus
                        deliveredAt
                        inTransitAt
                        estimatedDeliveryAt
                        trackingInfo {
                            number
                            url
                            company
                        }' . $events . '
                        fulfillmentLineItems(first: 50) {
                            edges {
                                node {
                                    id
                                    quantity
                                    lineItem {
                                        id
                                        variant {
                                            id
                                        }
                                        product {
                                            id
                                        }
                                        sku
                                    }
                                    originalTotalSet {
                                        shopMoney {
                                            amount
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }';
    }

    /**
     * Transforme les fulfillments GraphQL en format REST-like compatible avec createExpeditionFromFulfillment(),
     * en ignorant les expéditions annulées.
     *
     * @param  array $gqlFulfillments Fulfillments GraphQL (tableaux associatifs)
     * @return array
     */
    private function transformFulfillments($gqlFulfillments)
    {
        $fulfillments = array();
        foreach ($gqlFulfillments as $gqlFulfillment) {
            // Ignorer les fulfillments annulés
            $status = $gqlFulfillment['status'] ?? '';
            if (strtoupper($status) === 'CANCELLED') {
                continue;
            }

            // Extraire le fulfillment ID numérique
            $fulfillmentGid = $gqlFulfillment['id'] ?? '';
            $fulfillmentNumericId = '';
            if (preg_match('/Fulfillment\/(\d+)/', $fulfillmentGid, $matches)) {
                $fulfillmentNumericId = $matches[1];
            }

            $trackingInfo = $gqlFulfillment['trackingInfo'] ?? array();
            $firstTracking = is_array($trackingInfo) && !empty($trackingInfo) ? $trackingInfo[0] : array();

            // Construire les line_items en format REST-like
            $lineItems = array();
            $edges = $gqlFulfillment['fulfillmentLineItems']['edges'] ?? array();
            foreach ($edges as $edge) {
                $lineNode = $edge['node'] ?? array();
                $lineItemData = $lineNode['lineItem'] ?? array();

                // Extraire les IDs numériques des GIDs
                $variantId = '';
                if (isset($lineItemData['variant']['id'])) {
                    if (preg_match('/ProductVariant\/(\d+)/', $lineItemData['variant']['id'], $m)) {
                        $variantId = $m[1];
                    }
                }
                $productId = '';
                if (isset($lineItemData['product']['id'])) {
                    if (preg_match('/Product\/(\d+)/', $lineItemData['product']['id'], $m)) {
                        $productId = $m[1];
                    }
                }

                $lineItems[] = array(
                    'variant_id' => $variantId,
                    'product_id' => $productId,
                    'sku' => $lineItemData['sku'] ?? '',
                    'quantity' => $lineNode['quantity'] ?? 1,
                    'grams' => 0 // Non disponible via GraphQL fulfillmentLineItems
                );
            }

            // 2.6.3 (story donnees-shopify-neutralisees-transporteur-suivi-titre) : numéro, transporteur et URL de suivi
            // sont saisis chez Shopify ; neutralisés DÈS la lecture (cron ET relecture des webhooks), puis de nouveau à
            // chaque point d'écriture (la fonction est idempotente).
            $trackingFields = doli2shopNeutralizeFulfillmentTracking(array(
                'tracking_number'  => $firstTracking['number'] ?? '',
                'tracking_company' => $firstTracking['company'] ?? '',
                'tracking_url'     => $firstTracking['url'] ?? '',
            ));

            $fulfillments[] = array(
                'id' => $fulfillmentNumericId,
                'status' => $status,
                // Champs enrichis Story 40.1 (GraphQL 2026-04)
                'shopify_fulfillment_gid'  => $fulfillmentGid,
                'displayStatus'            => $gqlFulfillment['displayStatus'] ?? '',
                'deliveredAt'              => $gqlFulfillment['deliveredAt'] ?? null,
                'inTransitAt'              => $gqlFulfillment['inTransitAt'] ?? null,
                'estimatedDeliveryAt'      => $gqlFulfillment['estimatedDeliveryAt'] ?? null,
                'events'                   => $gqlFulfillment['events'] ?? array(),
                'tracking_number'          => $trackingFields['tracking_number'],
                'tracking_url'             => $trackingFields['tracking_url'],
                'tracking_company'         => $trackingFields['tracking_company'],
                'line_items'               => $lineItems,
                // 2.6.12 : nombre BRUT de lignes lues (avant toute transformation) : la requête est tronquée à 50
                'rawLineItemCount'         => is_array($edges) ? count($edges) : 0
            );
        }

        return $fulfillments;
    }
}
