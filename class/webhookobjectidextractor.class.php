<?php
/**
 * @file        class/webhookobjectidextractor.class.php
 * @brief       Extraction de l'identifiant d'objet (GID Shopify) d'un corps de webhook trop gros pour être stocké
 *
 * Story webhooks-413-trop-gros-reprise (2.6.3). Quand la requête d'enregistrement d'un webhook dépasse
 * `max_allowed_packet`, le module garde une ligne MINIMALE (sans corps) dont la seule information utile est l'objet
 * visé : la reprise relit ensuite cet objet chez Shopify. Cette classe PURE (aucune base, aucun réseau) en extrait
 * l'identifiant du corps, déjà authentifié (HMAC) mais volumineux (jusqu'à 10 Mio).
 *
 * Règles (décision D4 du mainteneur, 18/10/2026), indépendantes de l'ordre des clés du JSON :
 * 1. Extraction ANCRÉE EN TÊTE du corps : `{"id": <n>` (clé `id` de PREMIER niveau, première du document), puis, de la
 *    même façon, `{"admin_graphql_api_id": "gid://shopify/<Type>/<n>"`. Jamais de recherche libre dans le corps : les
 *    lignes de commande portent aussi un `id`, la première occurrence n'est donc pas la bonne.
 * 2. Sinon, `json_decode` du corps entier, SEULEMENT sous garde mémoire (corps de 2 Mio au plus et mémoire disponible
 *    au moins égale à `RESERVE_FACTOR` fois sa taille) ; seule la clé `id` (ou `admin_graphql_api_id`) de PREMIER
 *    niveau compte.
 * 3. Sinon `null` : la ligne est un dead-letter visible (D5), sans filet.
 *
 * Le sujet (`X-Shopify-Topic`) n'est PAS signé : il ne sert qu'à choisir le type de GID, jamais à autoriser une écriture
 * (la reprise réconcilie l'état relu chez Shopify, quel que soit le sujet).
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    webhooks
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

class WebhookObjectIdExtractor
{
    /**
     * `last_error` d'une ligne trop grosse dont l'objet n'a pas pu être identifié (dead-letter visible, D5). Constante
     * partagée avec `AlertManager::checkWebhookErrors()` : cet événement est PERDU, il déclenche l'alerte sans seuil.
     */
    const UNIDENTIFIABLE_MESSAGE = 'objet non identifiable (corps trop gros)';

    /** Type de GID d'un sujet `orders/*`. */
    const TYPE_ORDER = 'Order';

    /** Type de GID d'un sujet `products/*`. */
    const TYPE_PRODUCT = 'Product';

    /**
     * Taille maximale (octets) d'un corps décodé par le repli `json_decode` : 2 Mio. Au-delà, ligne sans identifiant
     * (dead-letter visible, D5) : un décodage de ce volume est un risque mémoire réel sur un hébergement partagé.
     */
    const MAX_DECODE_BYTES = 2097152;

    /**
     * Un décodage coûte jusqu'à ce multiple de la taille du corps en mémoire (tableaux PHP : un JSON dense de petits
     * champs coûte bien plus que 6 fois son poids ; 12 laisse une marge, sans prétendre la borner).
     */
    const RESERVE_FACTOR = 12;

    /** Sujets de commande gérés par `OrderWebhookHandler` (liste FERMÉE : exactement ceux de `WebhookManager::processEvent()`). */
    const ORDER_TOPICS = array('orders/create', 'orders/updated', 'orders/cancelled', 'orders/fulfilled', 'orders/paid', 'orders/partially_fulfilled');

    /** Sujets de produit gérés par `ProductWebhookHandler` (liste FERMÉE). */
    const PRODUCT_TOPICS = array('products/create', 'products/update', 'products/delete');

    /** Nombre d'octets de tête examinés par l'extraction ancrée (la clé d'identifiant doit y figurer). */
    const HEAD_BYTES = 256;

    /**
     * Type de GID d'un sujet de la liste fermée (décision D3) : les sujets de commande et de produit que les handlers
     * gèrent réellement (ORDER_TOPICS, PRODUCT_TOPICS), après normalisation (`strtolower`, `trim`). Tout autre sujet
     * (y compris `orders/xyz`, que `processEvent()` rejetterait en « Unknown webhook topic ») : null.
     *
     * @param  mixed $topic Sujet reçu (non signé)
     * @return string|null `Order`, `Product` ou null
     */
    public static function typeForTopic($topic)
    {
        if (!is_string($topic)) {
            return null;
        }
        $topic = self::normalizeTopic($topic);
        if (in_array($topic, self::ORDER_TOPICS, true)) {
            return self::TYPE_ORDER;
        }
        if (in_array($topic, self::PRODUCT_TOPICS, true)) {
            return self::TYPE_PRODUCT;
        }
        return null;
    }

    /**
     * Forme normalisée d'un sujet (`strtolower`, `trim`) : celle qui est STOCKÉE pour une ligne minimale, afin que le
     * routage de `processEvent()` (comparaison exacte) retrouve le sujet dont le type a été déduit.
     *
     * @param  mixed $topic Sujet reçu
     * @return string
     */
    public static function normalizeTopic($topic)
    {
        return is_string($topic) ? strtolower(trim($topic)) : '';
    }

    /**
     * Le sujet fait-il partie de la liste fermée des sujets conservés quand le corps est trop gros ?
     *
     * @param  mixed $topic Sujet reçu
     * @return bool
     */
    public static function isOversizeEligibleTopic($topic)
    {
        return self::typeForTopic($topic) !== null;
    }

    /**
     * Extrait le GID de l'objet visé par un corps de webhook.
     *
     * @param  mixed  $topic Sujet reçu (détermine le type de GID)
     * @param  string $body  Corps brut authentifié
     * @param  int|null $memoryLimitBytes Limite mémoire (octets) pour la garde du repli ; null = lue dans `memory_limit` (-1 = illimitée)
     * @param  int|null $memoryUsageBytes Mémoire déjà utilisée (octets) ; null = `memory_get_usage()`
     * @return string|null `gid://shopify/Order/<n>` ou `gid://shopify/Product/<n>` ; null si non identifiable
     */
    public static function extract($topic, $body, $memoryLimitBytes = null, $memoryUsageBytes = null)
    {
        $type = self::typeForTopic($topic);
        if ($type === null || !is_string($body) || $body === '') {
            return null;
        }

        $head = substr($body, 0, self::HEAD_BYTES);

        // 1. Ancré en tête : `{"id": 123` (clé `id` de premier niveau, première du document).
        if (preg_match('/^(?:\xEF\xBB\xBF)?\s*\{\s*"id"\s*:\s*([1-9][0-9]{0,19})\s*[,}]/', $head, $m) === 1) {
            return 'gid://shopify/' . $type . '/' . $m[1];
        }

        // 1bis. Ancré en tête : `{"admin_graphql_api_id": "gid://shopify/<Type>/123"`. Le type DOIT être celui du sujet.
        if (preg_match('/^(?:\xEF\xBB\xBF)?\s*\{\s*"admin_graphql_api_id"\s*:\s*"gid:\/\/shopify\/(Order|Product)\/([1-9][0-9]{0,19})"\s*[,}]/', $head, $m) === 1) {
            return $m[1] === $type ? 'gid://shopify/' . $type . '/' . $m[2] : null;
        }

        // 2. Repli : json_decode sous garde mémoire, clé de premier niveau seulement.
        if (!self::canDecodeSafely(strlen($body), $memoryLimitBytes, $memoryUsageBytes)) {
            return null;
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return null;
        }
        if (array_key_exists('id', $decoded)) {
            $id = $decoded['id'];
            if (is_int($id) && $id > 0) {
                return 'gid://shopify/' . $type . '/' . $id;
            }
            if (is_string($id) && preg_match('/^[1-9][0-9]{0,19}\z/', $id) === 1) {
                return 'gid://shopify/' . $type . '/' . $id;
            }
        }
        if (isset($decoded['admin_graphql_api_id']) && is_string($decoded['admin_graphql_api_id'])
            && preg_match('#^gid://shopify/(Order|Product)/([1-9][0-9]{0,19})\z#', $decoded['admin_graphql_api_id'], $m) === 1
            && $m[1] === $type) {
            return 'gid://shopify/' . $type . '/' . $m[2];
        }
        return null;
    }

    /**
     * Partie numérique d'un GID `gid://shopify/<Type>/<n>`.
     *
     * @param  mixed $gid GID
     * @return string|null Chiffres seuls, ou null si ce n'est pas un GID de commande ou de produit
     */
    public static function numericPart($gid)
    {
        if (is_string($gid) && preg_match('#^gid://shopify/(?:Order|Product)/([1-9][0-9]{0,19})\z#', $gid, $m) === 1) {
            return $m[1];
        }
        return null;
    }

    /**
     * Le décodage complet tient-il en mémoire ? Corps de 2 Mio au plus ET (mémoire utilisée + 12 fois la taille) sous la
     * limite. Limite illimitée (`-1`) : seul le plafond de 2 Mio s'applique.
     *
     * @param  int      $bodyBytes        Taille du corps
     * @param  int|null $memoryLimitBytes Limite mémoire (null = `memory_limit`)
     * @param  int|null $memoryUsageBytes Mémoire utilisée (null = `memory_get_usage()`)
     * @return bool
     */
    public static function canDecodeSafely($bodyBytes, $memoryLimitBytes = null, $memoryUsageBytes = null)
    {
        if ($bodyBytes > self::MAX_DECODE_BYTES) {
            return false;
        }
        if ($memoryLimitBytes === null) {
            $memoryLimitBytes = self::parseMemoryLimit((string) ini_get('memory_limit'));
        }
        if ($memoryLimitBytes < 0) {
            return true;
        }
        if ($memoryUsageBytes === null) {
            $memoryUsageBytes = memory_get_usage();
        }
        return ($memoryUsageBytes + self::RESERVE_FACTOR * $bodyBytes) < $memoryLimitBytes;
    }

    /**
     * Convertit une valeur `memory_limit` (`128M`, `1G`, `-1`, octets) en octets ; -1 = illimitée.
     *
     * @param  string $value Valeur de `memory_limit`
     * @return int
     */
    public static function parseMemoryLimit($value)
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $unit = strtolower(substr($value, -1));
        $number = (int) $value;
        switch ($unit) {
            case 'g':
                return $number * 1073741824;
            case 'm':
                return $number * 1048576;
            case 'k':
                return $number * 1024;
            default:
                return $number < 0 ? -1 : $number;
        }
    }
}
