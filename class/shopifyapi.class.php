<?php

/**
 * @file        class/shopifyapi.class.php
 * @brief This file contains the ShopifyApi class
 * @note Shopify API class for handling API calls to Shopify
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @version     2.6.15
 * @since       2.0.0
 * @author      P'tite Tête <doli2shop@ptitetete.com>
 * @copyright   2022-2025 Robert Steinbacher<robert.steinbacher@xivtech.de>
 * @copyright   2022-2025 Thomas Meigen<info@meigensmartsolutions.de>
 * @copyright   2024-2026 P'tite Tête <doli2shop@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @link        https://doli2shop.ptitetete.org
 */

// Load dependencies (only when class is actually used, not during scan)
if (defined('DOL_DOCUMENT_ROOT')) {
    dol_include_once('/core/lib/functions.lib.php');
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    require_once dirname(__FILE__) . '/sqlutils.class.php';
    require_once dirname(__FILE__) . '/LoggerTrait.php';
    require_once dirname(__FILE__) . '/CronHelperTrait.php';
    require_once dirname(__FILE__) . '/networkbudget.class.php';

    // Include compatibility functions for older Dolibarr versions
    require_once dirname(__FILE__) . '/../lib/compatibility.lib.php';
    require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';
}


use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;

/**
 * Hotfix 2.5.7 (re-review 27/09/2026, CRITICAL) : exception dédiée levée par
 * ShopifyApi::getInventoryQuantitiesAtLocation() UNIQUEMENT pour une erreur GraphQL globale qui
 * désigne réellement l'EMPLACEMENT interrogé (invalide, introuvable, accès refusé) — jamais pour
 * un THROTTLED ou toute autre erreur globale transitoire (cf. isLocationRelatedGraphQLError()).
 *
 * Porte les quantités déjà résolues par les chunks PRÉCÉDENTS du même appel
 * (`$partialResults`) : lever cette exception ne doit pas faire perdre un travail déjà fait —
 * seul le chunk en échec est perdu, pas ceux qui ont réussi avant lui.
 *
 * @since 2.5.7
 */
class ShopifyLocationErrorException extends \RuntimeException
{
    /** @var array<string,array<string,int>> */
    public $partialResults = [];

    /**
     * Re-review 27/09/2026 (HIGH) : raison précise de la classification structurelle, pour
     * permettre à l'appelant (ImportProducts::fillInventoryReferenceQuantities()) de journaliser
     * un message ACTIONNABLE distinct selon le cas — un emplacement DÉSACTIVÉ (existe, mais
     * inactif) n'appelle pas la même remédiation qu'un emplacement introuvable/invalide.
     *
     * Valeurs possibles : 'null' (data.location === null), 'disabled' (data.location.isActive
     * === false), 'path' (erreur de champ sur le chemin `location`), 'message' (classifié par
     * isLocationRelatedGraphQLError(), libellé ou extensions.code).
     *
     * @var string
     */
    public $reason = '';
}

class ShopifyApi
{
    use LoggerTrait;
    use CronHelperTrait;

    /** @var bool 2.7.0 : la dernière lecture de getProductImages() était-elle incomplète ? (voir wasLastProductImagesReadPartial()) */
    private $lastProductImagesReadPartial = false;

    /** @var int|null Points de débit GraphQL disponibles (`extensions.cost.throttleStatus.currentlyAvailable`) lus sur la DERNIÈRE réponse ; null = inconnu. */
    private $lastThrottleAvailable = null;

    /** @var bool 2.7.0 (re-review 3) : la dernière lecture de getProductImages() a-t-elle trouvé le produit ABSENT (`data.product` nul) ? */
    private $lastProductImagesProductMissing = false;

    /** @var bool Portage 2.6.11 (review R2, Blind H1 = Edge E2 ; ADAPTE) : la page en échec de la dernière lecture tronquée de getProductImages() l'était À CAUSE de la limitation de débit (erreurs GraphQL toutes THROTTLED) ? Capturé AU MOMENT de la lecture, jamais déduit d'une valeur périmée du seau. */
    private $lastProductImagesReadThrottled = false;

    /** @var bool Portage 2.6.11 (review R1 du lot 4, Edge M2 ; ADAPTE) : la dernière lecture de la réconciliation « variante - média » (getProductImagesChecked(), getProductVariantsMedia() ou getVariantCurrentMedia()) a-t-elle échoué À CAUSE de la limitation de débit (erreurs GraphQL toutes THROTTLED) ? Capturé au moment de la lecture, jamais déduit d'une valeur périmée du seau. */
    private $lastVariantsMediaReadThrottled = false;

    /**
     * États d'une lecture d'existence (2.6.3) : une absence n'est « confirmée » que sur une
     * réponse GraphQL exploitable qui dit explicitement `null` ; tout le reste est « inconnu ».
     */
    const PRESENCE_PRESENT = 'present';
    const PRESENCE_ABSENT = 'absent_confirmed';
    const PRESENCE_UNKNOWN = 'unknown';

    /**
     * Restauration du seau de débit GraphQL (points/s) : estime le débit disponible après une pause proactive. Volontairement PESSIMISTE : la page
     * shopify.dev (rate-limits) documente 100 points/s pour le plan Standard (le 50 de l'exemple de réponse est « illustratif ») ; sous-estimer le débit
     * rend la pause plus longue, jamais plus courte, donc sûre (re-review R2).
     *
     * @since 2.7.0
     */
    const THROTTLE_RESTORE_POINTS_PER_SECOND = 50;

    /**
     * Marge de sécurité (secondes) soustraite à l'échéance persistée après un refresh direct
     * module→Shopify — cohérent avec DOLI2SHOP_TOKEN_EXPIRY_MARGIN_SECONDS côté oauth_receive.php.
     *
     * @var int
     * @since 2.4.1
     */
    const TOKEN_EXPIRY_MARGIN_SECONDS = 120;

    /**
     * Identifiant public (client_id) de l'appli Doli2Shop — source shopify-app/shopify.app.toml,
     * valeur publique. Seules les boutiques connectées avec cette appli sont éligibles à la
     * migration par échange de jeton.
     *
     * @var string
     * @since 2.6.3
     */
    const PUBLIC_APP_CLIENT_ID = '3868ea33cd8647547d54aacffedca6c5';

    /**
     * Durée d'une série d'échecs `failed` de l'échange de jeton au-delà de laquelle l'échec est
     * dit « persistant » (7 jours moins 1 h : insensible aux relances manuelles et à la dérive du
     * CRON quotidien). Ne déclenche qu'un libellé de journal et un booléen d'export : AUCUN drapeau
     * « reconnexion requise » (il suspendrait les webhooks d'une boutique au jeton encore valide).
     *
     * @var int
     * @since 2.6.3
     */
    const TOKEN_EXCHANGE_FAILURE_GRACE_SECONDS = 7 * 86400 - 3600;

    /** Constantes techniques de la série d'échecs d'échange (suffixe `_<rowid>` : boutique secondaire). */
    const TOKEN_EXCHANGE_FAIL_SINCE_CONST = 'DOLI2SHOP_TOKEN_EXCHANGE_FAIL_SINCE';
    const TOKEN_EXCHANGE_FAIL_COUNT_CONST = 'DOLI2SHOP_TOKEN_EXCHANGE_FAIL_COUNT';
    const TOKEN_EXCHANGE_FAIL_LAST_CONST = 'DOLI2SHOP_TOKEN_EXCHANGE_FAIL_LAST';

    /** Plafond du compteur de série : au-delà, plus aucune écriture (un échec par jour, sans fin). */
    const TOKEN_EXCHANGE_FAILURE_COUNT_CAP = 99;

    /**
     * Story 66-7 : valeur du marqueur `skipped` posé sur la réponse factice de
     * collectionAddProducts() quand la collection est automatique (aucun appel Shopify émis).
     */
    const COLLECTION_ADD_SKIPPED_SMART = 'smart_collection';

    /**
     * Re-review 66-7 (MEDIUM-N1) : valeur du marqueur `skipped` quand la collection porte une
     * `CollectionConditionsSource` dont les conditions n'ont pas pu être lues (détail refusé par
     * Shopify) : peut-être à conditions, donc par prudence aucun produit n'y est ajouté.
     */
    const COLLECTION_ADD_SKIPPED_UNREADABLE = 'unreadable_detail';

    /**
     * Seuil (secondes) avant expiration à partir duquel un refresh proactif est déclenché
     * (AC6 : "moins de 5 minutes de l'échéance").
     *
     * @var int
     * @since 2.4.1
     */
    const TOKEN_REFRESH_THRESHOLD_SECONDS = 300;

    /** @var DoliDB Database handler */
    private $db;

    /** @var int Entité Dolibarr courante (mémorisée pour le refresh token — lock name, persistance) */
    private $entity = 1;

    /** @var object Configuration settings */
    private $config;

    /** @var array Static cache for configurations keyed by "{entity}:{store_rowid}" */
    private static $configCache = [];

    /** @var array Guard migration-lourde par entité (évite N exécutions en boucle multi-boutique) */
    private static $migrationDone = [];

    /**
     * Story 51-2 (Code Review MEDIUM) : mémorise, pour le process PHP courant, que le champ
     * `sources` de Collection s'est déjà révélé indisponible (undefinedField — scope
     * read_products non accordé à l'app installée, ou régression future du schéma). Une fois
     * détecté, getCollectionDetails() ne rejoue plus la requête AVEC `sources` (qui échouerait
     * systématiquement de la même façon) et interroge directement sans, évitant la double
     * requête réseau à chaque appel. Se réinitialise naturellement au prochain process
     * (propriété statique, non persistée en base ni en cache partagé).
     *
     * Review post-fix (HIGH, Blind+Edge Hunter) : tableau CLÉ PAR BOUTIQUE (hostname), pas un
     * bool global — les CRONs multi-boutiques bouclent sur plusieurs instances ShopifyApi dans
     * un même process (Epic 47) ; un scope manquant sur la boutique A ne doit PAS priver la
     * boutique B (scope OK) de la lecture `sources` (faux MANUAL → contournement silencieux de
     * la garde adoption-par-titre de getOrCreateShopifyCollection). Même pattern de scoping que
     * $configCache / $migrationDone ci-dessus.
     *
     * @var array<string,bool> hostname boutique => true si `sources` indisponible
     */
    private static $sourcesFieldUnsupported = [];

    /**
     * Story 66-7 : mémorise, par boutique et par process, que le DÉTAIL des sources
     * (`... on CollectionConditionsSource { inclusion { conditions { __typename } } }`) a été
     * refusé par Shopify (champ/type inconnu pour la version d'API ou le scope). Le détail
     * rejoué ensuite est `sources { __typename }` seul, et le classement SMART des
     * `CollectionConditionsSource` devient INDÉTERMINÉ (traité MANUAL, jamais SMART par défaut).
     * Même scoping par hostname que self::$sourcesFieldUnsupported (cron multi-boutiques).
     *
     * @var array<string,bool> hostname boutique => true si le détail des sources est indisponible
     */
    private static $sourcesDetailUnsupported = [];

    /**
     * Re-review 66-7 (LOW-N2) : mémorise, par boutique et par process, que Shopify refuse
     * seulement `exclusion { conditions }` : le niveau intermédiaire `inclusion` (détail sans
     * exclusion) est alors demandé d'emblée, sans perdre la lecture de l'inclusion.
     *
     * @var array<string,bool> hostname boutique => true si `exclusion` est indisponible
     */
    private static $sourcesExclusionUnsupported = [];

    /**
     * Points de débit GraphQL disponibles après la dernière réponse reçue (null : jamais lu). Sert à ne pas DÉTACHER le média d'une variante
     * (2 à 3 mutations enchaînées) quand le seau est presque vide (story variante-image-restauration-echouee-sans-image, V9).
     *
     * @return int|null
     * @since 2.7.0
     */
    public function getLastThrottleAvailable()
    {
        return $this->lastThrottleAvailable;
    }

    /**
     * La dernière lecture de la réconciliation « variante - média » (getProductImagesChecked(), getProductVariantsMedia() ou getVariantCurrentMedia()) a-t-elle échoué parce que Shopify répondait THROTTLED ?
     * Lu par la réconciliation « variante - média » : une lecture limitée en débit arrête les produits suivants du cycle (ils ne relisent pas, et chaque lecture
     * THROTTLED coûte ~7 s de reprises dans executeGraphQL()).
     *
     * @return bool
     * @since 2.6.11
     */
    public function wasLastVariantsMediaReadThrottled()
    {
        return $this->lastVariantsMediaReadThrottled === true;
    }

    /**
     * La dernière relecture ciblée d'une variante (getVariantCurrentMedia()) a-t-elle rendu null parce que la variante n'EXISTE PAS chez Shopify (`node: null`) ? Distinct d'une lecture en échec
     * (erreur, THROTTLED, réseau) : la variante supprimée n'a plus de média à lui trouver (review R2 du lot 4, Blind M4).
     *
     * @return bool
     * @since 2.6.11
     */
    public function wasLastVariantReadAbsent()
    {
        return $this->lastVariantReadAbsent === true;
    }

    /**
     * Clé de scoping boutique pour self::$sourcesFieldUnsupported.
     *
     * @return string Hostname de la boutique courante ('' si config incomplète)
     * @since 2.4.1
     */
    private function sourcesFieldScopeKey()
    {
        return isset($this->config->shopify_store_hostname) ? (string) $this->config->shopify_store_hostname : '';
    }

    /** @var int rowid de la boutique courante (0 = chemin historique entité/constantes) */
    private $fkStore = 0;

    /**
     * true si la boutique courante EST la boutique par défaut, UNIQUEMENT quand elle a été
     * chargée via un objet boutique portant is_default=1 (ex. `ShopifyApi::forStore()`).
     *
     * Review Hotfix 2.5.2 (correction du commentaire, PAS du code) : reste FALSE sur le chemin
     * historique (`$store === null`, `$fkStore = 0`), même quand ce chemin représente en
     * pratique la boutique par défaut d'une install migrée (écrans admin qui utilisent
     * délibérément `new ShopifyApi($db)`, Story 49-9) ou une install jamais migrée (AC5). Ce
     * chemin est traité séparément, sur le seul test `$this->fkStore === 0`, par
     * fetchFreshTokenState()/persistRefreshedToken()/markReconnectRequired() — ce drapeau ne
     * sert qu'à distinguer, quand `$fkStore > 0`, une boutique par défaut (accédée via
     * forStore()) d'une boutique SECONDAIRE, qui a elle aussi `$fkStore > 0`.
     *
     * Hotfix 2.5.2 : la décision entre « écrire uniquement la ligne stores » et « écrire aussi
     * les constantes DOLI2SHOP_* » se prend sur ce drapeau (ou sur `$fkStore === 0`), JAMAIS sur
     * `$fkStore > 0` seul — une boutique par défaut passée à forStore() (ex.
     * ShopifyTokenRefreshCron) a également `$fkStore > 0`, identique à une boutique secondaire.
     * C'était la source du hotfix : deux copies de credentials pour UNE SEULE boutique, tenues
     * pour indépendantes par persistRefreshedToken()/markReconnectRequired().
     *
     * @var bool
     * @since 2.5.2
     */
    private $isDefaultStore = false;

    /**
     * Issue du dernier ensureFreshToken() de cette instance : 'none' (aucune tentative de refresh
     * : inéligible, verrou détenu, adoption, pas de refresh_token), 'transient' (refresh en
     * échec réseau/5xx/429) ou 'failed' (échec non transitoire et NON définitif : le refresh_token
     * n'est pas prouvé mort, aucun drapeau posé). Lue par la branche « 401 persistant »
     * d'executeGraphQL() pour ne pas poser « reconnexion requise » quand le 401 vient d'un jeton
     * expiré rejoué.
     *
     * @var string
     * @since 2.6.3
     */
    private $lastRefreshOutcome = 'none';

    /**
     * Cause du dernier refresh 'failed' (statut HTTP et code filtré, jamais le corps) ; null sinon.
     * Lue par refreshTokenIfWithinWindow() (CRON) pour alimenter la série d'échecs.
     *
     * @var array{http:int,error:string}|null
     * @since 2.6.3
     */
    private $lastRefreshFailure = null;

    /**
     * Issue de la dernière migrateNonExpiringTokenIfEligible() de cette instance :
     * none|migrated|transient|failed|rejected|persist_failed|diverged.
     *
     * @var string
     * @since 2.6.3
     */
    private $lastMigrationOutcome = 'none';

    /**
     * Review Hotfix 2.5.2 (point 6) : résolution MÉMORISÉE, pour CETTE instance, de la ligne
     * `stores` is_default=1 — évite d'appeler `StoreService::getDefault()` plusieurs fois par
     * cycle de refresh (double-check post-lock, persistance, flag reconnexion). Voir
     * resolveDefaultStoreRow().
     *
     * @var bool true = déjà résolue (que le résultat soit une ligne ou null)
     * @since 2.5.2
     */
    private $defaultStoreRowResolved = false;

    /**
     * @var object|null Ligne `stores` is_default=1 mémorisée par resolveDefaultStoreRow() —
     *                   null = aucune (install jamais migrée) ou pas encore résolue (voir
     *                   $defaultStoreRowResolved).
     * @since 2.5.2
     */
    private $defaultStoreRow = null;

    /** @var Client Shopify API client */
    private $client;

    /** @var string API version for Shopify (bumped 2026-07 — Story 51-2, nouvelle API Collections/Collection.sources) */
    private $apiVersion = '2026-07';

    /**
     * Version d'API cible pour la LIVRAISON DES WEBHOOKS (distincte de $apiVersion, endpoint GraphQL).
     *
     * Story 51-2 (CORRECTION VALIDATE P-HIGH) : la version de livraison des webhooks Shopify
     * est dictée par la version d'app déclarée dans `shopify-app/shopify.app.toml`
     * (cf. Story 49-8, class/shopifywebhooks.class.php:548-565), PAS par la version d'endpoint
     * GraphQL utilisée pour les appels API du module ($apiVersion ci-dessus). Sans cette
     * séparation, bumper $apiVersion à '2026-07' ferait croire à ShopifyWebhooks::syncWebhooks()
     * que tous les webhooks existants (enregistrés en '2026-04', version d'app réelle) sont
     * périmés → delete/recreate de TOUS les webhooks à chaque sync, jamais résorbable tant que
     * shopify-app/shopify.app.toml n'est pas déployé en '2026-07' (procédure CLI documentée,
     * Task T6.1 de cette story, volontairement différée).
     *
     * À bumper à '2026-07' UNIQUEMENT lors du déploiement effectif du TOML (T6.1).
     *
     * @var string
     * @since 2.4.0
     */
    const WEBHOOK_TARGET_API_VERSION = '2026-04';

    /** @var string Error message */
    public $error;

    /** @var array Error messages */
    public $errors = array();

    /** Variantes lues par page par getProductVariantsMedia() (coût demandé : 304 points, cf. la méthode). @since 2.7.0 */
    const VARIANTS_MEDIA_PAGE_SIZE = 50;

    /** Médias lus par variante dans la page de variantes : 2 suffisent à voir une anomalie (une variante Shopify ne porte qu'un média) ; au-delà, relecture paginée. @since 2.7.0 */
    const VARIANT_MEDIA_PEEK = 2;

    /** Médias par page de la relecture ciblée des médias d'UNE variante (coût demandé : 54 points). @since 2.7.0 */
    const VARIANT_MEDIA_FOLLOWUP_PAGE_SIZE = 50;

    /** Pages au plus de la relecture ciblée des médias d'une variante (au-delà : lecture abandonnée = null, rien n'est supprimé). @since 2.7.0 */
    const VARIANT_MEDIA_FOLLOWUP_MAX_PAGES = 20;

    /** @var bool Posé par getVariantLinkedMediaIds() quand sa dernière lecture a été limitée en débit (THROTTLED). */
    private $variantLinkedMediaThrottled = false;

    /** @var bool Le dernier getVariantLinkedMediaIds() a reçu `node: null` (variante inexistante chez Shopify). @since 2.6.11 */
    private $variantLinkedMediaAbsent = false;

    /** @var bool La dernière relecture ciblée (getVariantCurrentMedia()) a rendu null parce que la variante n'existe pas chez Shopify. @since 2.6.11 */
    private $lastVariantReadAbsent = false;

    /**
     * Constructor
     *
     * @param DoliDB      $db     Database handler
     * @param int|null    $entity Entity to use for configuration (optional, defaults to current entity)
     * @param object|null $store  Objet boutique retourné par StoreService (null = chemin historique entité/constantes)
     */
    public function __construct($db, $entity = null, $store = null)
    {
        $this->db = $db;
        $this->loadConfiguration($entity, $store);

        if (empty($this->config)) {
            $this->error = "Failed to load Shopify configuration from database";
            $this->errors[] = $this->error;
            $this->log("Error: " . $this->error, LOG_ERR);
            return;
        }

        if (empty($this->config->shopify_store_hostname)) {
            $this->error = "Shopify store hostname is empty in configuration";
            $this->errors[] = $this->error;
            $this->log("Error: " . $this->error . (!empty($this->config) ? " (hostname=" . (isset($this->config->shopify_store_hostname) ? $this->config->shopify_store_hostname : 'N/A') . ")" : ""), LOG_ERR);
            return;
        }

        // Additional logging for debugging
        $this->log("Configuration loaded successfully: " . $this->getSafeConfigString(), LOG_INFO);

        // Story 51-1 (AC6/AC7) : refresh proactif AVANT tout appel si le token est proche de
        // l'expiration. No-op strict si token_expires_at est NULL (AC3 — comportement historique
        // inchangé pour les installs non migrées). Non bloquant : toute erreur inattendue ne doit
        // JAMAIS empêcher l'instanciation (fallback = comportement historique, l'appel API suivant
        // échouera en 401 et sera rattrapé par T5).
        try {
            $this->ensureFreshToken();
        } catch (\Throwable $e) {
            $this->log("ensureFreshToken() a échoué de façon inattendue (non bloquant): " . $e->getMessage(), LOG_ERR);
        }

        $this->initClient();
    }

    /**
     * Table de la surcouche per-store : clé store_settings => propriété de config (JAMAIS de credentials).
     * Extraite de loadConfiguration() pour être testable (story inventory-webhook-entrepot-par-boutique).
     *
     * @return array<string,string>
     */
    protected function perStoreOverlayMap()
    {
        return [
            'ORDER_PREFIX'               => 'order_prefix',
            'PAYMENT_TERMS'              => 'payment_terms',
            'ORDER_BANK_ACCOUNT'         => 'order_bank_account',
            'ORDER_ORIGIN'               => 'order_origin',
            'DEFAULT_WAREHOUSE_ID'       => 'default_warehouse_id',
            'DELIVERY_DELAY'             => 'delivery_delay',
            'DELIVERY_DELAY_TYPE'        => 'delivery_delay_type',
            'DEFAULT_DELIVERY_DAYS'      => 'default_delivery_days',
            'DEFAULT_SHIPPING_METHOD_ID' => 'default_shipping_method_id',
            'AUTO_CREATE_INVOICE'        => 'auto_create_invoice',
            'AUTO_VALIDATE_INVOICE'      => 'auto_validate_invoice',
            'AUTO_CREATE_PAYMENT'        => 'auto_create_payment',
            'AUTO_CREATE_EXPEDITION'     => 'auto_create_expedition',
            'AUTO_CLOSE_ORDER'           => 'auto_close_order',
            'BUYING_PRICE_SOURCE'        => 'buying_price_source',
            'BUNDLE_LINES_BEHAVIOR'      => 'bundle_lines_behavior',
            'SYNC_NON_PAID_ORDERS'       => 'sync_non_paid_orders',
            'AUTO_CLASSIFY_BILLED'       => 'auto_classify_billed',
            'SHIPPING_PRODUCT_ID'        => 'shipping_product_id',
            'TIP_PRODUCT_ID'             => 'tip_product_id',
            'TYPENT_WITH_COMPANY'        => 'typent_with_company',
            'TYPENT_WITHOUT_COMPANY'     => 'typent_without_company',
            'MAX_ORDERS_PER_SYNC'        => 'max_orders_per_sync',
            'PRODUCTS_PER_CRON_UPDATE'   => 'products_per_cron_update',
            'DOLIBARR_PROCATE'           => 'dolibarr_procate',
            'DOLIBARR_CUSTOMER_CATEGORY' => 'dolibarr_customer_category',
            'SYNC_PRODUCTS_DIRECTION'    => 'sync_products_direction',
            'SYNC_PRODUCTS_CONFLICT_RESOLUTION' => 'sync_products_conflict_resolution',
            'SYNC_PRODUCT_PRICES'        => 'sync_product_prices',
            'SYNC_PRICE_LEVEL'           => 'sync_price_level',
            'PRICE_PRIORITY_TTC'         => 'price_priority_ttc',
            'SYNC_PRODUCT_DESCRIPTIONS'  => 'sync_product_descriptions',
            'SYNC_PRODUCT_IMAGES'        => 'sync_product_images',
            'SYNC_PRODUCT_STOCKS'        => 'sync_product_stocks',
            'SYNC_PRODUCT_ATTRIBUTES'    => 'sync_product_attributes',
            'SYNC_PRODUCT_COLLECTIONS'   => 'sync_product_collections',
            'INCLUDE_PARENT_CATEGORIES'  => 'include_parent_categories',
            'SYNC_COLLECTIONS_DIRECTION' => 'sync_collections_direction',
            'SYNC_COLLECTIONS_CONFLICT_RESOLUTION' => 'sync_collections_conflict_resolution',
            'COLLECTIONS_SALES_CHANNELS' => 'collections_sales_channels',
            'VENDOR'                     => 'shopify_vendor',
            'USE_VIRTUAL_STOCK'          => 'use_virtual_stock',
            'INVENTORY_POLICY_CONTINUE_SELLING' => 'inventory_policy_continue_selling',
        ];
    }

    /**
     * Propriétés de config castées en entier par la surcouche per-store.
     *
     * @return string[]
     */
    protected function perStoreOverlayIntFields()
    {
        return [
            'payment_terms', 'order_bank_account', 'order_origin', 'default_warehouse_id',
            'delivery_delay', 'default_delivery_days', 'default_shipping_method_id',
            'auto_create_invoice', 'auto_validate_invoice', 'auto_create_payment',
            'auto_create_expedition', 'auto_close_order', 'bundle_lines_behavior',
            'sync_non_paid_orders', 'auto_classify_billed', 'shipping_product_id',
            'tip_product_id', 'typent_with_company', 'typent_without_company',
            'max_orders_per_sync', 'products_per_cron_update', 'sync_product_prices',
            'sync_price_level', 'price_priority_ttc', 'sync_product_descriptions',
            'sync_product_images', 'sync_product_stocks', 'sync_product_attributes',
            'sync_product_collections', 'include_parent_categories', 'use_virtual_stock',
            'inventory_policy_continue_selling',
        ];
    }

    /**
     * Applique la surcouche per-store (table store_settings) sur l'objet config.
     *
     * Extraite de loadConfiguration() pour être testable (story inventory-webhook-entrepot-par-boutique,
     * 2.6.3). Règle d'entrepôt ALIGNÉE sur doli2shopResolveStockWarehouse() : une surcharge
     * DEFAULT_WAREHOUSE_ID dont la valeur entière est <= 0 (0, -1 = option vide, vide, non numérique) n'est
     * PAS recopiée (pas de réglage propre : config garde le global) ; prédicat UNIQUE
     * doli2shopWarehouseSettingIsUsable(). Les AUTRES clés restent recopiées sans filtre ('0' y est légitime).
     *
     * @param  object $config           Config (modifiée)
     * @param  array  $storeOverrides   Lignes store_settings de la boutique (clé => valeur brute)
     * @param  array  $overlayMap       Clé store_settings => propriété config
     * @param  array  $intConfigFields  Propriétés à caster en entier
     * @return void
     */
    protected function mergeStoreOverridesIntoConfig($config, array $storeOverrides, array $overlayMap, array $intConfigFields)
    {
        foreach ($overlayMap as $storeKey => $configField) {
            if (isset($storeOverrides[$storeKey])) {
                $rawVal = $storeOverrides[$storeKey];
                if ($configField === 'default_warehouse_id' && !doli2shopWarehouseSettingIsUsable($rawVal)) {
                    continue;
                }
                // Cast selon le type du champ config-object
                $config->{$configField} = in_array($configField, $intConfigFields, true) ? (int) $rawVal : $rawVal;
            }
        }
    }

    /**
     * Load Shopify configuration from database for current entity, puis écrase optionnellement
     * les 5 champs de connexion depuis un objet boutique (StoreService).
     *
     * @param int|null    $forceEntity Entity to use (optional, defaults to current entity)
     * @param object|null $store       Objet boutique (StoreService). Null = chemin historique.
     * @return void
     */
    public function loadConfiguration($forceEntity = null, $store = null)
    {
        global $conf;

        // Use forced entity if provided, otherwise determine from global conf
        if ($forceEntity !== null) {
            $entity = (int)$forceEntity;
        } else {
            // In cron context, entity might be 0 or not set properly, default to 1
            $entity = (isset($conf->entity) && $conf->entity > 0) ? (int)$conf->entity : 1;
        }

        // Story loadconfiguration-is-default-sans-verification-entity (AC1, durci en Review 3
        // couches 2026-09-26, finding MEDIUM) : si $store->entity diffère de l'entité de CE
        // chargement, traiter $store EXACTEMENT comme s'il n'avait jamais été fourni — pour TOUT
        // ce qui suit dans cette méthode, pas seulement isDefaultStore. La 1ère version de ce
        // correctif ne gardait la garde que sur isDefaultStore : un $store en désaccord d'entité
        // écrasait quand même hostname/access_token/api_key/api_secret/location_id/refresh_token
        // dans $config (bloc plus bas) et laissait $this->fkStore pointer sur le rowid d'une
        // boutique ÉTRANGÈRE à l'entité chargée — soit exactement le risque que la garde
        // isDefaultStore prétendait écarter, contourné par un autre chemin. En nullant $store ICI,
        // AVANT tout calcul qui en dépend (storeRowid, cacheKey, l'écrasement des 5 champs de
        // connexion, l'overlay P2 conditionné par storeRowid>0), la suite de la méthode retombe
        // intégralement sur le chemin legacy de l'entité de chargement, sans qu'aucune valeur de
        // la boutique étrangère ne soit jamais lue. Un désaccord signale un bug appelant
        // (confusion Multi Company, construction manuelle d'un $store hors StoreService) — jamais
        // observé dans le dépôt à ce jour (tous les appelants passent un $store issu de
        // StoreService, déjà filtré par entité) — journalisé LOG_ERR, jamais silencieux. Si
        // $store->entity est absent (objet minimal ne portant pas cette propriété), on ne peut pas
        // constater de désaccord : comportement inchangé (chemin store normal), pour ne pas casser
        // un appelant qui construirait un $store partiel légitime.
        if ($store !== null && isset($store->entity) && (int) $store->entity !== $entity) {
            $this->log(
                'loadConfiguration() - $store->entity (' . (int) $store->entity . ') diffère de '
                . 'l\'entité de chargement (' . $entity . ') — traité comme si $store n\'avait '
                . 'jamais été fourni (bug appelant probable : boutique hors entité passée à '
                . 'forStore())',
                LOG_ERR
            );
            $store = null;
        }

        // Déterminer le rowid boutique pour la clé de cache composite
        $storeRowid = ($store !== null && !empty($store->rowid)) ? (int)$store->rowid : 0;
        $cacheKey   = $entity . ':' . $storeRowid;

        // Mémorisée pour le refresh token (Story 51-1) : nom de lock, persistance StoreService
        $this->entity = $entity;

        // Hotfix 2.5.2 (AC2) : porter is_default sur l'instance, INDÉPENDAMMENT du cache de
        // config ci-dessous (qui ne mémorise que $this->config, jamais les autres propriétés
        // d'instance) — sinon un hit de cache laisserait $this->isDefaultStore à sa valeur par
        // défaut (false) pour une boutique par défaut passée via forStore(). $store est déjà
        // nullé ci-dessus en cas de désaccord d'entité : cette ligne dérive donc naturellement
        // isDefaultStore=false dans ce cas, sans logique dupliquée.
        $this->isDefaultStore = ($store !== null) && !empty($store->is_default);

        // Check cache first to avoid unnecessary reloads (TRUE OPTIMIZATION)
        // Clé composite {entity}:{store_rowid} — isole les configs entre boutiques
        if (isset(self::$configCache[$cacheKey])) {
            $this->config  = clone self::$configCache[$cacheKey];
            $this->fkStore = $storeRowid;
            $this->log("Configuration loaded from cache for key: " . $cacheKey, LOG_DEBUG);
            return;
        }

        $this->log("Loading configuration for entity: " . $entity . ", store_rowid: " . $storeRowid, LOG_INFO);

        // v2.0.35: Use new constants-based configuration system with complete migration
        require_once dirname(__FILE__) . '/configurationMigrator.class.php';
        $migrator = new ConfigurationMigrator($this->db);

        // Garde migration par ENTITÉ (pas par boutique) : évite de rejouer la migration
        // N fois en boucle multi-boutique (migration = opération lourde par entité, pas par store)
        if (empty(self::$migrationDone[$entity])) {
            // Mode ADDITIF (copie sans écrasement, jamais de DELETE/DROP) sauf CLI (REQUEST_METHOD absent) ou POST :
            // un simple GET d'écran, ou le cron lancé par URL, ne supprime ni ligne ni table legacy.
            $migrationResult = $migrator->ensureCompleteMigration($entity, !ConfigurationMigrator::isDestructiveContextAllowed());
            // Ne marquer "fait" que si la migration a RÉUSSI — sinon un échec transitoire
            // (panne DB) figerait définitivement une migration incomplète pour cette entité.
            self::$migrationDone[$entity] = (bool)$migrationResult;
            if ($migrationResult) {
                $this->log("Configuration migration check completed successfully for entity: " . $entity, LOG_INFO);
            } else {
                $this->log("Configuration migration check failed for entity: " . $entity, LOG_WARNING);
            }
        }

        // Load configuration using new system (constants with table fallback)
        $configArray = $migrator->getConfiguration($entity);

        if (!empty($configArray)) {
            // Convert array to object for backward compatibility
            $config = (object)$configArray;

            // Si une boutique est fournie : écraser les 5 champs de connexion
            // Tout le reste (flags sync, config Dolibarr, procate…) reste global par entité
            if ($store !== null) {
                $this->fkStore = $storeRowid;
                if (!empty($store->shop_domain)) {
                    $config->shopify_store_hostname = $store->shop_domain;
                }
                if (isset($store->access_token)) {
                    $config->shopify_access_token = $store->access_token;
                }
                if (isset($store->api_key)) {
                    $config->shopify_api_key = $store->api_key;
                }
                if (isset($store->api_secret)) {
                    $config->shopify_api_secret_key = $store->api_secret;
                }
                if (!empty($store->location_id)) {
                    $config->shopify_location_id = $store->location_id;
                } elseif (self::isSecondaryStore($store)) {
                    // 2.6.3 : une boutique SECONDAIRE sans emplacement propre n'hérite JAMAIS de la constante globale
                    // (emplacement de la boutique par défaut : un identifiant d'emplacement n'appartient qu'à une
                    // boutique Shopify). Vide = « emplacement non configuré », signalé par les consommateurs.
                    $config->shopify_location_id = '';
                }
                // Story 51-1 : jetons expirables + refresh — property_exists (pas empty/isset)
                // car token_expires_at/refresh_token sont légitimement NULL/vides tant qu'une
                // boutique n'a pas encore de token expirable (AC3, comportement historique).
                if (property_exists($store, 'token_expires_at')) {
                    $config->shopify_token_expires_at = $store->token_expires_at;
                }
                if (property_exists($store, 'refresh_token')) {
                    $config->shopify_refresh_token = $store->refresh_token;
                }
                $this->log(
                    "Store-specific config applied for shop_domain: " . $store->shop_domain . " (store_rowid=" . $storeRowid . ")",
                    LOG_INFO
                );
            }

            // P2 Overlay — appliquer overrides per-store sur champs métier (JAMAIS credentials)
            if ($storeRowid > 0) {
                try {
                    require_once dirname(__FILE__) . '/storesettings.class.php';
                    $overlaySettings = new StoreSettings($this->db);
                    $storeOverrides  = $overlaySettings->getAllForStore($storeRowid);

                    $perStoreConfigOverlayMap = $this->perStoreOverlayMap();
                    // Champs de type entier dans le config-object (LOW — cast DB string → int)
                    // DB retourne toujours une string ; caster pour préserver la sémantique métier.
                    $intConfigFields = $this->perStoreOverlayIntFields();

                    $this->mergeStoreOverridesIntoConfig($config, $storeOverrides, $perStoreConfigOverlayMap, $intConfigFields);
                    $this->log('ShopifyApi::loadConfiguration - P2 overlay applied: ' . count($storeOverrides) . ' overrides for storeRowid=' . $storeRowid, LOG_DEBUG);
                } catch (\Throwable $overlayEx) {
                    // Non bloquant : log warning, continuer avec config globale (LOW — catch Throwable)
                    dol_syslog('ShopifyApi P2 overlay per-store failed for storeRowid=' . $storeRowid . ': ' . $overlayEx->getMessage(), LOG_WARNING);
                }
            }

            $this->config = $config;

            // Cache par clé composite {entity}:{store_rowid}
            // clone : éviter qu'une mutation downstream de $this->config corrompe l'entrée
            // de cache (et donc les instances suivantes partageant la même clé)
            self::$configCache[$cacheKey] = clone $config;

            $this->log("Configuration loaded: stdClass Object", LOG_DEBUG);
        } else {
            $this->log("CRITICAL: No configuration loaded via new system", LOG_ERR);
        }
    }

    /**
     * Retourne le rowid de la boutique courante (0 si chemin historique entité/constantes).
     *
     * @return int rowid boutique (0 = mono-boutique/constantes)
     */
    public function getStoreId(): int
    {
        return $this->fkStore;
    }

    /**
     * La boutique chargée est-elle la boutique PAR DÉFAUT (`is_default = 1`) ? Story 66-21 : la ligne legacy
     * `llx_doli2shop_products.fk_store = 0` appartient à la boutique par défaut.
     *
     * @return bool
     * @since 2.6.3
     */
    public function isDefaultStore(): bool
    {
        return $this->isDefaultStore;
    }

    /**
     * La boutique est-elle une boutique SECONDAIRE (`is_default = 0` explicite, ligne réelle) ? Un objet sans propriété
     * `is_default` n'est jamais considéré secondaire (objet partiel : comportement historique conservé).
     *
     * @param  object|null $store Boutique (StoreService::fetch())
     * @return bool
     * @since  2.6.3
     */
    public static function isSecondaryStore($store): bool
    {
        return is_object($store) && !empty($store->rowid) && isset($store->is_default) && (int) $store->is_default === 0;
    }

    // =========================================================================
    // Story 51-1 — Jetons OAuth Shopify expirables + refresh automatique
    // =========================================================================

    /**
     * Force un refresh si l'échéance du token tombe dans la fenêtre donnée (ou est déjà
     * dépassée) — utilisé par le CRON filet (T6, AC10), avec une fenêtre PLUS LARGE (ex. 1h)
     * que le seuil synchrone (5 min, AC6/T4), pour rattraper les boutiques inactives entre deux
     * exécutions du CRON quotidien.
     *
     * No-op strict si `token_expires_at` est NULL (AC3 — install non migrée / Shopify n'a pas
     * encore basculé ce marchand en régime expirable).
     *
     * Note de conception (cf. Dev Agent Record de la story) : le module ne persiste pas de date
     * d'émission du refresh_token — seul `token_expires_at` (échéance de l'ACCESS token, 1h) est
     * suivi. Une boutique réellement INACTIVE (aucun appel API) a nécessairement un
     * `token_expires_at` qui reste bloqué dans le passé (l'access token dure 60 min). Le check
     * "dans la fenêtre OU déjà dépassé" ci-dessous capture donc AUSSI ce cas sans mécanisme
     * séparé : le CRON quotidien la rafraîchira au plus tard le lendemain, ce qui fait tourner
     * le refresh_token bien avant tout risque d'atteindre les 90 jours.
     *
     * @param  int $windowSeconds Fenêtre d'anticipation (secondes) — ex. 3600 (1h) pour le CRON
     * @return bool true si un refresh a été DÉCLENCHÉ (tenté), false si no-op (rien à faire)
     * @since  2.4.1
     */
    public function refreshTokenIfWithinWindow(int $windowSeconds): bool
    {
        if (empty($this->config) || empty($this->config->shopify_token_expires_at)) {
            return false; // AC3
        }

        $expiresAtTs = strtotime((string) $this->config->shopify_token_expires_at);
        if ($expiresAtTs === false) {
            return false;
        }

        if (($expiresAtTs - time()) > $windowSeconds) {
            return false; // pas encore dans la fenêtre
        }

        // forceRefresh=true : réutilise intégralement la logique T4 (verrou, double-check,
        // persistance avant usage, invalidation configCache) — seul le check de fenêtre diffère.
        // Remise à zéro AVANT l'appel (lock_held est posé PENDANT l'appel) : un `failed` hérité du
        // constructeur ne doit pas compter un échec fantôme si ce run sort sans tenter de refresh
        // (adoption après verrou, refresh_token absent).
        $this->lastRefreshOutcome = 'none';
        $this->lastRefreshFailure = null;
        $this->ensureFreshToken(true);
        if ($this->lastRefreshOutcome === 'failed' && $this->lastRefreshFailure !== null) {
            // Seul site d'écriture de la série pour le refresh : une écriture par run du CRON,
            // jamais par instanciation (le constructeur et la branche 401 n'écrivent rien).
            $this->recordTokenExchangeFailure((int) $this->lastRefreshFailure['http'], (string) $this->lastRefreshFailure['error']);
        }
        return true;
    }

    /**
     * S'assure que l'access_token courant est frais avant utilisation ; rafraîchit
     * directement auprès de Shopify si nécessaire (AC6/AC7).
     *
     * Invariant AC3 (rétrocompat stricte) : si `token_expires_at` est NULL (install non migrée,
     * ou Shopify ne renvoie pas encore de jeton expirable pour ce marchand), AUCUNE tentative de
     * refresh n'est faite — comportement strictement identique à avant cette story.
     *
     * @param  bool $forceRefresh true = bypass le check "proche de l'expiration" (401 confirmé,
     *                             cf. T5) ; ne bypasse PAS l'absence de refresh_token connu.
     * @return void
     * @since  2.4.1
     */
    private function ensureFreshToken(bool $forceRefresh = false): void
    {
        if (empty($this->config)) {
            return;
        }

        $expiresAtRaw = isset($this->config->shopify_token_expires_at) ? trim((string) $this->config->shopify_token_expires_at) : '';

        if (!$forceRefresh) {
            // AC3 : pas de notion d'expiration -> no-op strict (installs non migrées / Shopify
            // n'a pas encore basculé ce marchand en régime expirable)
            if ($expiresAtRaw === '' || $expiresAtRaw === '0000-00-00 00:00:00') {
                return;
            }
            $expiresAtTs = strtotime($expiresAtRaw);
            if ($expiresAtTs === false || ($expiresAtTs - time()) > self::TOKEN_REFRESH_THRESHOLD_SECONDS) {
                return; // pas encore proche de l'expiration
            }
        }

        if (empty($this->config->shopify_refresh_token)) {
            // Rien à rafraîchir sans refresh_token connu — AC3, pas d'erreur, pas de blocage
            // (ex. 401 sur un token non-expirable : rien à tenter, T5 marquera reconnexion requise).
            if ($forceRefresh) {
                $this->log('ensureFreshToken() - refresh forcé (401) mais aucun refresh_token connu, impossible de rafraîchir', LOG_WARNING);
            }
            return;
        }

        $lockName = $this->buildTokenRefreshLockName();
        if (!$this->acquireCronLock($lockName, 5)) {
            // Un autre process détient déjà le verrou pour cette boutique — ne rien tenter ici
            // (AC7 : éviter de consommer 2x le refresh token usage-unique).
            $this->log('ensureFreshToken() - verrou déjà détenu pour ' . $lockName . ', refresh délégué au détenteur', LOG_INFO);
            if ($this->lastRefreshOutcome !== 'transient') {
                $this->lastRefreshOutcome = 'lock_held'; // un 401 suivant relira la base avant de conclure
            }
            return;
        }

        try {
            // (CORRECTION VALIDATE P3) Double-check POST-LOCK : relecture DEPUIS LA DB
            // (StoreService::fetch() ou constantes), JAMAIS via self::$configCache — c'est
            // précisément ce cache potentiellement obsolète que le double-check doit contourner.
            $fresh = $this->fetchFreshTokenState();
            if ($fresh !== null) {
                $freshExpiresAtTs = !empty($fresh['token_expires_at']) ? strtotime($fresh['token_expires_at']) : false;
                $freshIsCloseToExpiry = ($freshExpiresAtTs === false)
                    || (($freshExpiresAtTs - time()) <= self::TOKEN_REFRESH_THRESHOLD_SECONDS);

                // FIX HIGH (review 51-1) : $forceRefresh (appelé après un 401 confirmé) ne doit
                // court-circuiter le double-check que si le token frais lu en DB est le MÊME que
                // celui qui vient d'échouer (personne d'autre n'a encore rafraîchi) ou s'il est
                // lui-même proche de l'expiration/expiré. Si un autre process a DÉJÀ rafraîchi
                // entre-temps (access_token frais différent de celui en mémoire au moment du 401)
                // ET que ce nouveau token n'est pas proche de l'expiration, on adopte ses valeurs
                // SANS appel HTTP — sinon forceRefresh consommait un refresh_token à usage unique
                // déjà consommé par le concurrent, gaspillant un cycle et risquant l'échec Shopify.
                $freshTokenDiffersFromCurrent = isset($this->config->shopify_access_token)
                    && $fresh['access_token'] !== ''
                    && $fresh['access_token'] !== (string) $this->config->shopify_access_token;

                $stillNeedsRefresh = $freshTokenDiffersFromCurrent
                    ? $freshIsCloseToExpiry
                    : ($forceRefresh || $freshIsCloseToExpiry);

                if (!$stillNeedsRefresh) {
                    // Un autre process a déjà rafraîchi entre-temps : adopter ses valeurs fraîches
                    // sans consommer une 2e fois le refresh token (AC7).
                    // FIX HIGH (review 51-1) : reinitClient=true (au lieu de false) — ce point est
                    // désormais atteignable aussi depuis le chemin forceRefresh=true (retry post-401
                    // dans executeGraphQL), qui réutilise ensuite IMMÉDIATEMENT $this->client pour le
                    // retry. Sans reconstruire le client Guzzle avec le nouveau header d'autorisation,
                    // le retry réutiliserait l'ancien token (celui qui vient d'échouer en 401) et
                    // échouerait de nouveau, déclenchant à tort un "reconnexion requise". Sans coût
                    // réseau (juste une nouvelle instance Guzzle) : sûr aussi pour le chemin
                    // constructeur (forceRefresh=false), qui appelle de toute façon initClient() juste après.
                    $this->applyRefreshedToken((string) $fresh['access_token'], (string) $fresh['refresh_token'], (string) $fresh['token_expires_at'], true);
                    $this->log('ensureFreshToken() - double-check post-lock : refresh déjà effectué par un autre process, valeurs adoptées', LOG_INFO);
                    return;
                }
                if (!empty($fresh['refresh_token'])) {
                    $this->config->shopify_refresh_token = $fresh['refresh_token'];
                }
            }

            // Un refresh est réellement tenté : seule cette tentative remet l'issue à zéro (les sorties
            // anticipées — verrou, adoption, refresh_token absent — gardent l'issue précédente).
            $this->lastRefreshOutcome = 'none';
            $this->lastRefreshFailure = null;
            $result = $this->performTokenRefreshHttpCall();

            if ($result === null) {
                // Erreur réseau (timeout, DNS...) : transitoire, PAS un rejet définitif du
                // refresh_token — ne pas marquer "reconnexion requise" sur un simple incident réseau.
                $this->lastRefreshOutcome = 'transient';
                $this->log('ensureFreshToken() - échec réseau ou HTTP transitoire (5xx/429) du refresh, nouvelle tentative au prochain appel', LOG_ERR);
                return;
            }

            if ($result['ok'] !== true) {
                if (empty($result['definitive'])) {
                    // Échec non transitoire mais qui ne dit rien du refresh_token (identifiants
                    // client, boutique gelée, 404, corps mal formé, réponse incomplète, configuration
                    // incomplète) : journalisé avec sa cause, AUCUN drapeau (les webhooks d'un jeton
                    // d'accès encore valide ne doivent pas être suspendus). Série : voir CRON.
                    $this->lastRefreshOutcome = 'failed';
                    $this->lastRefreshFailure = array('http' => (int) ($result['http'] ?? 0), 'error' => (string) ($result['error'] ?? 'inconnu'));
                    $this->log('ensureFreshToken() - refresh en échec, statut HTTP ' . $this->lastRefreshFailure['http'] . ', code ' . $this->lastRefreshFailure['error'] . ' (non définitif), aucune reconnexion requise', LOG_ERR);
                    return;
                }
                // Rejet définitif par Shopify (refresh_token invalide/révoqué/déjà consommé) —
                // AC9 : signaler sans jamais désactiver la boutique.
                $this->log('ensureFreshToken() - refresh_token rejeté par Shopify (définitif)', LOG_ERR);
                $this->markReconnectRequired();
                $this->clearTokenExchangeFailureStreak(true);
                return;
            }

            // (CORRECTION VALIDATE P3) PERSISTER AVANT toute utilisation du nouveau couple : le
            // refresh_token est à usage unique, un échec de persistance après consommation de
            // l'ancien équivaut à une perte du jeton (ni l'ancien ni le nouveau exploitables).
            $persisted = $this->persistRefreshedToken($result['access_token'], $result['refresh_token'], $result['expires_at']);
            if (!$persisted) {
                $this->log('ensureFreshToken() - ÉCHEC persistance du nouveau couple access_token/refresh_token après refresh — jeton potentiellement perdu', LOG_ERR);
                $this->markReconnectRequired();
                return;
            }

            $this->applyRefreshedToken($result['access_token'], $result['refresh_token'], $result['expires_at'], true);
            $this->clearTokenExchangeFailureStreak(true);
            $this->log('ensureFreshToken() - refresh réussi, nouveau couple persisté et appliqué', LOG_INFO);
        } finally {
            $this->releaseCronLock($lockName);
        }
    }

    /**
     * Après un refresh forcé sorti sur « verrou détenu » : relit la base ; si un autre process a
     * posé un jeton différent de celui qui vient d'échouer, l'adopte et le dit. Ne lève jamais.
     *
     * @return bool true = jeton plus récent adopté (pas de drapeau « reconnexion requise »)
     * @since 2.6.3
     */
    private function adoptTokenRefreshedByLockHolder(): bool
    {
        try {
            $fresh = $this->fetchFreshTokenState();
            if ($fresh === null || $fresh['access_token'] === '' || $fresh['access_token'] === (string) ($this->config->shopify_access_token ?? '')) {
                return false;
            }
            $this->applyRefreshedToken((string) $fresh['access_token'], (string) $fresh['refresh_token'], (string) $fresh['token_expires_at'], true);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Construit le nom logique du verrou de refresh (avant préfixage/bornage par
     * CronHelperTrait::buildCronLockName()).
     *
     * Review Hotfix 2.5.2 (point 1, CRITICAL) : la clé doit refléter l'IDENTITÉ réelle de la
     * boutique, jamais `$fkStore` brut — la MÊME boutique par défaut prend `fkStore = N` par le
     * CRON (`forStore()`) et `fkStore = 0` par un écran admin (`new ShopifyApi($db)`), ce qui
     * produisait DEUX verrous `GET_LOCK` distincts pour une seule boutique : aucun blocage
     * mutuel entre les deux chemins, chacun consommait le `refresh_token` Shopify à usage
     * unique de son côté — le défaut d'origine, déplacé de l'écriture vers le verrou.
     *
     * Les deux chemins convergent désormais vers la clé historique « _0 » dès que
     * `$this->isDefaultStore` est vrai. AC5 : une install jamais migrée a `fkStore = 0` ET
     * `isDefaultStore = false` (chemin `$store === null`, cf. loadConfiguration()) —
     * la clé reste EXACTEMENT `token_refresh_{entity}_0`, identique à avant ce correctif.
     *
     * @return string
     * @since 2.5.2
     */
    private function buildTokenRefreshLockName(): string
    {
        $lockStoreKey = $this->isDefaultStore ? 0 : $this->fkStore;
        return 'token_refresh_' . $this->entity . '_' . $lockStoreKey;
    }

    /**
     * Résout, une seule fois par instance (mémorisation), la ligne `stores` is_default=1 de
     * l'entité courante.
     *
     * Review Hotfix 2.5.2 (point 6, MEDIUM) : fetchFreshTokenState(), persistRefreshedToken() et
     * markReconnectRequired() ont chacun besoin de savoir si une ligne « boutique par défaut »
     * existe déjà (chemin constantes) — mutualiser en UN SEUL `SELECT` par instance/par cycle de
     * refresh plutôt que 2 à 3 appels redondants à `StoreService::getDefault()`.
     *
     * @return object|null Ligne boutique par défaut, ou null (aucune — install jamais migrée)
     * @since 2.5.2
     */
    private function resolveDefaultStoreRow(): ?object
    {
        if ($this->defaultStoreRowResolved) {
            return $this->defaultStoreRow;
        }

        require_once dirname(__FILE__) . '/storeservice.class.php';
        $storeService = new StoreService($this->db, $this->entity);
        $defaultStore = $storeService->getDefault();
        $this->defaultStoreRow = ($defaultStore !== null && !empty($defaultStore->rowid)) ? $defaultStore : null;
        $this->defaultStoreRowResolved = true;

        return $this->defaultStoreRow;
    }

    /**
     * Normalise une ligne `stores` en triplet token.
     *
     * @param  object $store
     * @return array{access_token:string,refresh_token:string,token_expires_at:string}
     * @since 2.5.2
     */
    private function tokenStateFromStoreRow(object $store): array
    {
        return [
            'access_token'     => (string) ($store->access_token ?? ''),
            'refresh_token'    => (string) ($store->refresh_token ?? ''),
            'token_expires_at' => (string) ($store->token_expires_at ?? ''),
        ];
    }

    /**
     * Retient, entre deux états token, celui dont l'échéance (`token_expires_at`) est la PLUS
     * RÉCENTE — la copie la plus fraîche est la plus probable d'être issue du DERNIER refresh
     * réussi.
     *
     * @param  array{access_token:string,refresh_token:string,token_expires_at:string} $a
     * @param  array{access_token:string,refresh_token:string,token_expires_at:string} $b
     * @return array{access_token:string,refresh_token:string,token_expires_at:string}
     * @since 2.5.2
     */
    private function freshestTokenState(array $a, array $b): array
    {
        $tsA = !empty($a['token_expires_at']) ? strtotime($a['token_expires_at']) : false;
        $tsB = !empty($b['token_expires_at']) ? strtotime($b['token_expires_at']) : false;

        if ($tsB !== false && ($tsA === false || $tsB > $tsA)) {
            return $b;
        }

        return $a;
    }

    /**
     * Relit l'état courant du token DEPUIS LA BASE (jamais self::$configCache) — utilisé pour le
     * double-check post-lock (CORRECTION VALIDATE P3).
     *
     * Review Hotfix 2.5.2 (point 2, HIGH) : pour une boutique SECONDAIRE, une seule copie
     * (ligne `stores`), comportement inchangé. Pour la boutique PAR DÉFAUT — `isDefaultStore`
     * vrai (accédée via `forStore()`) OU `fkStore === 0` (chemin historique/constantes, qui
     * recouvre aussi bien une install jamais migrée qu'un écran admin sur la boutique par
     * défaut) — DEUX copies sont possibles pour la MÊME boutique : comparer les deux et adopter
     * la plus fraîche (`token_expires_at` le plus récent). Sans cela, le point 1 (même verrou
     * désormais) ne suffisait pas : le process qui arrivait en 2e position relisait sa PROPRE
     * copie (potentiellement périmée) et déclenchait un second appel HTTP au lieu de l'absorber
     * sans appel réseau via le mécanisme d'adoption ci-dessous (:533-547).
     *
     * @return array{access_token:string,refresh_token:string,token_expires_at:string}|null
     * @since 2.4.1
     */
    private function fetchFreshTokenState(): ?array
    {
        if ($this->fkStore > 0 && !$this->isDefaultStore) {
            // Boutique SECONDAIRE (Epic 47) : une seule copie, comportement STRICTEMENT inchangé.
            require_once dirname(__FILE__) . '/storeservice.class.php';
            $storeService = new StoreService($this->db, $this->entity);
            $store = $storeService->fetch($this->fkStore);
            if ($store === null) {
                return null;
            }
            return $this->tokenStateFromStoreRow($store);
        }

        // Boutique PAR DÉFAUT (isDefaultStore===true, quel que soit fkStore) OU chemin
        // fkStore===0 (constantes) : lire les DEUX copies possibles et adopter la plus fraîche.
        $constants = [
            'access_token'     => getDolGlobalString('DOLI2SHOP_ACCESS_TOKEN'),
            'refresh_token'    => getDolGlobalString('DOLI2SHOP_REFRESH_TOKEN'),
            'token_expires_at' => getDolGlobalString('DOLI2SHOP_TOKEN_EXPIRES_AT'),
        ];

        $defaultStoreRow = $this->resolveDefaultStoreRow();
        if ($defaultStoreRow === null) {
            // AC5 : table `stores` vide (install jamais migrée) -> repli strict sur les
            // constantes seules, comportement inchangé.
            return $constants;
        }

        return $this->freshestTokenState($constants, $this->tokenStateFromStoreRow($defaultStoreRow));
    }

    /**
     * Effectue l'appel HTTP direct module→Shopify de refresh du token
     * (POST https://{shop}/admin/oauth/access_token, grant_type=refresh_token).
     *
     * Ne loggue JAMAIS le corps de la réponse ni les tokens (secrets) — uniquement statut HTTP.
     *
     * @return array{ok:bool,definitive?:bool,http?:int,error?:string,access_token?:string,refresh_token?:string,expires_at?:string}|null
     *               null = erreur réseau, 5xx ou 429 (transitoire, rien n'est écrit) ;
     *               ['ok'=>false, 'definitive'=>bool, 'http'=>int, 'error'=>string] = refus de Shopify,
     *               définitif seulement pour (401, invalid_request) et (400|401, invalid_grant) ; tout
     *               autre 4xx, 200 incomplet ou configuration incomplète est NON définitif ;
     *               ['ok'=>true, ...] = nouveau couple obtenu.
     * @since 2.4.1
     */
    private function performTokenRefreshHttpCall(): ?array
    {
        if (
            empty($this->config->shopify_store_hostname)
            || empty($this->config->shopify_api_key)
            || empty($this->config->shopify_api_secret_key)
            || empty($this->config->shopify_refresh_token)
        ) {
            $this->log('performTokenRefreshHttpCall() - configuration incomplète pour le refresh (hostname/api_key/api_secret/refresh_token)', LOG_ERR);
            return ['ok' => false, 'definitive' => false, 'http' => 0, 'error' => 'configuration_incomplete'];
        }

        try {
            $refreshClient = $this->buildTokenRefreshClient([
                'base_uri' => 'https://' . $this->config->shopify_store_hostname . '/',
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
                'http_errors' => false,
                'timeout' => 15,
            ]);

            $response = $refreshClient->request('POST', 'admin/oauth/access_token', [
                RequestOptions::JSON => [
                    'client_id' => $this->config->shopify_api_key,
                    'client_secret' => $this->config->shopify_api_secret_key,
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $this->config->shopify_refresh_token,
                ],
            ]);

            $statusCode = $response->getStatusCode();
            // Jamais le corps (contient access_token/refresh_token) — uniquement le statut
            $this->log('performTokenRefreshHttpCall() - statut HTTP ' . $statusCode, LOG_INFO);

            if (self::isTransientTokenEndpointStatus($statusCode)) {
                // 5xx / 429 : incident passager de Shopify, le refresh_token reste valable — rien
                // à écrire, nouvel essai au prochain appel (même classement que l'échange de jeton).
                $this->log('performTokenRefreshHttpCall() - statut HTTP ' . $statusCode . ' (transitoire)', LOG_ERR);
                return null;
            }

            $body = $response->getBody()->getContents();
            $decoded = json_decode($body, true);

            if ($statusCode !== 200) {
                // Seul le code filtré est lu et journalisé, jamais le corps. Définitif : (401,
                // invalid_request) documenté par Shopify, (400|401, invalid_grant) forme OAuth
                // standard. Un ancien refresh_token reste utilisable jusqu'à l'usage du nouveau,
                // l'acquisition d'un nouveau jeton, 30 jours après son premier usage ou 90 jours :
                // le rejeu après un 5xx est sûr pendant des jours (documentation Shopify).
                $errorCode = self::extractTokenEndpointErrorCode($decoded);
                $this->log('performTokenRefreshHttpCall() - statut HTTP ' . $statusCode . ', code erreur Shopify: ' . $errorCode, LOG_ERR);
                return ['ok' => false, 'definitive' => self::isDefinitiveRefreshRejection($statusCode, $errorCode), 'http' => $statusCode, 'error' => $errorCode];
            }

            if (!is_array($decoded) || empty($decoded['access_token']) || empty($decoded['refresh_token']) || empty($decoded['expires_in'])) {
                $this->log('performTokenRefreshHttpCall() - réponse Shopify incomplète (statut 200 mais champs manquants)', LOG_ERR);
                return ['ok' => false, 'definitive' => false, 'http' => 200, 'error' => 'reponse_incomplete'];
            }

            $expiresAt = date('Y-m-d H:i:s', time() + (int) $decoded['expires_in'] - self::TOKEN_EXPIRY_MARGIN_SECONDS);

            return [
                'ok' => true,
                'access_token' => (string) $decoded['access_token'],
                'refresh_token' => (string) $decoded['refresh_token'],
                'expires_at' => $expiresAt,
            ];
        } catch (\Throwable $e) {
            // Erreur réseau (timeout, DNS...) : transitoire — pas un rejet définitif du refresh_token
            $this->log('performTokenRefreshHttpCall() - erreur réseau lors du refresh: ' . $e->getMessage(), LOG_ERR);
            return null;
        }
    }

    /**
     * Migre UNE FOIS un jeton hors ligne non expirable (OAuth d'avant la 2.4.1) vers un couple
     * expirable par échange de jeton Shopify (token-exchange, expiring=1), sans reconnexion du
     * marchand. Appelée par le CRON quotidien SEULEMENT (jamais depuis le constructeur) ; le
     * rafraîchissement 51-1 prend ensuite le relais comme pour toute boutique expirable.
     *
     * Éligibilité (décision mainteneur 04/11/2026) : marqueur OAuth présent, access_token /
     * api_key / api_secret non vides, jeton non migré (token_expires_at ET refresh_token vides),
     * flag reconnexion à 0 sur toutes les copies, ET api_key = identifiant public de l'appli
     * Doli2Shop. Toute autre boutique (appli personnalisée, jeton manuel) n'est jamais tentée.
     *
     * Aucune écriture d'état sur réseau/5xx/autre 4xx (nouvel essai au run suivant) ; flag
     * reconnexion posé UNIQUEMENT sur le rejet définitif `invalid_subject_token` ; pas de flag sur
     * échec de persistance (Shopify rend la même paire si l'échange est rejoué sous 7 jours).
     *
     * @return bool true si la boutique a été migrée par cet appel, false sinon (no-op ou échec)
     * @since 2.6.3
     */
    public function migrateNonExpiringTokenIfEligible(): bool
    {
        $this->lastMigrationOutcome = 'none';

        if (!$this->isEligibleForTokenExchange()) {
            if (!empty($this->config) && (!empty($this->config->shopify_token_expires_at) || !empty($this->config->shopify_refresh_token))) {
                $this->clearTokenExchangeFailureStreak(true); // déjà migrée (par un autre chemin) : plus de série
            }
            return false;
        }

        $lockName = $this->buildTokenRefreshLockName();
        if (!$this->acquireCronLock($lockName, 5)) {
            $this->log($this->migrationLogPrefix('migrateNonExpiringTokenIfEligible') . 'verrou déjà détenu pour ' . $lockName . ', migration déléguée au détenteur', LOG_INFO);
            return false;
        }

        try {
            // Double-check post-verrou : relecture EN BASE, jamais $configCache.
            $fresh = $this->fetchFreshTokenState();
            if ($fresh === null) {
                return false;
            }
            if (!empty($fresh['token_expires_at']) || !empty($fresh['refresh_token'])) {
                // Un autre process a déjà migré : adopter ses valeurs sans appel réseau.
                if ($fresh['access_token'] !== '' && !empty($fresh['token_expires_at'])) {
                    $this->applyRefreshedToken((string) $fresh['access_token'], (string) $fresh['refresh_token'], (string) $fresh['token_expires_at'], false);
                }
                if (!empty($fresh['token_expires_at'])) {
                    $this->clearTokenExchangeFailureStreak(true);
                } else {
                    // refresh_token posé sans échéance : état résiduel d'une écriture interrompue dont la
                    // compensation a été refusée, PAS une migration réussie : la série est conservée.
                    $this->log($this->migrationLogPrefix('migrateNonExpiringTokenIfEligible') . 'état résiduel (refresh_token sans échéance) : série d\'échecs conservée', LOG_WARNING);
                }
                $this->log($this->migrationLogPrefix('migrateNonExpiringTokenIfEligible') . 'double-check post-lock : déjà migrée par un autre process, valeurs adoptées', LOG_INFO);
                return false;
            }
            if ($fresh['access_token'] === '') {
                return false;
            }
            if ($fresh['access_token'] !== (string) $this->config->shopify_access_token) {
                // Deux copies de jetons non expirables différentes : impossible de savoir laquelle
                // les appels API utilisent — aucun échange, aucun flag, mais un signal de série.
                $this->lastMigrationOutcome = 'diverged';
                $this->log($this->migrationLogPrefix('migrateNonExpiringTokenIfEligible') . 'copies du jeton divergentes entre la base et la configuration, aucun échange', LOG_WARNING);
                $this->recordTokenExchangeFailure(0, 'copies_divergentes');
                return false;
            }
            if ($this->isReconnectRequiredFlagSet()) {
                return false;
            }

            $result = $this->performTokenExchangeHttpCall($fresh['access_token']);

            if ($result === null) {
                // Réseau, 5xx, 429 : la série d'échecs n'est ni incrémentée ni remise à zéro.
                $this->lastMigrationOutcome = 'transient';
                $this->log($this->migrationLogPrefix('migrateNonExpiringTokenIfEligible') . 'échec réseau ou 5xx (transitoire), nouvel essai au prochain run', LOG_ERR);
                return false;
            }
            if ($result['outcome'] === 'rejected') {
                $this->lastMigrationOutcome = 'rejected';
                $this->log($this->migrationLogPrefix('migrateNonExpiringTokenIfEligible') . 'jeton rejeté définitivement par Shopify (invalid_subject_token), reconnexion requise', LOG_ERR);
                $this->markReconnectRequired();
                $this->clearTokenExchangeFailureStreak();
                return false;
            }
            if ($result['outcome'] !== 'ok') {
                // Échec non définitif (401 invalid_client, 403, autre 400, 200 incomplet) : série
                // consécutive tracée avec sa cause, AUCUN drapeau (voir TOKEN_EXCHANGE_FAILURE_GRACE_SECONDS).
                $this->lastMigrationOutcome = 'failed';
                $this->recordTokenExchangeFailure((int) ($result['http'] ?? 0), (string) ($result['error'] ?? 'inconnu'));
                return false;
            }

            // Persister AVANT tout usage ; PAS de markReconnectRequired() sur échec (rejouable < 7 j).
            if (!$this->persistRefreshedToken($result['access_token'], $result['refresh_token'], $result['expires_at'])) {
                $this->lastMigrationOutcome = 'persist_failed';
                $this->recordTokenExchangeFailure(200, 'persist_failed');
                $this->log($this->migrationLogPrefix('migrateNonExpiringTokenIfEligible') . 'ÉCHEC persistance du couple obtenu par échange, aucun flag posé (échange rejouable sous 7 jours)', LOG_ERR);
                return false;
            }

            $this->applyRefreshedToken($result['access_token'], $result['refresh_token'], $result['expires_at'], false);
            $this->lastMigrationOutcome = 'migrated';
            $this->clearTokenExchangeFailureStreak();
            $this->log($this->migrationLogPrefix('migrateNonExpiringTokenIfEligible') . 'jeton non expirable migré par échange, couple expirable persisté', LOG_INFO);
            return true;
        } finally {
            $this->releaseCronLock($lockName);
        }
    }

    /**
     * Nom de la constante technique de série d'échecs d'échange pour une boutique : suffixe
     * `_<rowid>` pour une boutique secondaire, nom nu pour la boutique par défaut / le chemin
     * historique (même règle que le marqueur OAuth DOLI2SHOP_OAUTH_CONNECTED_AT[_<rowid>]).
     *
     * @param  int    $fkStore        Rowid de la boutique (0 = chemin historique)
     * @param  bool   $isDefaultStore La boutique est la boutique par défaut
     * @param  string $base           Nom de base de la constante
     * @return string
     * @since 2.6.3
     */
    public static function tokenExchangeFailureConstantName(int $fkStore, bool $isDefaultStore, string $base): string
    {
        return ($fkStore > 0 && !$isDefaultStore) ? $base . '_' . $fkStore : $base;
    }

    /**
     * Issue de la dernière migration tentée par cette instance.
     *
     * @return string none|migrated|transient|failed|rejected|persist_failed|diverged
     * @since 2.6.3
     */
    public function getLastMigrationOutcome(): string
    {
        return $this->lastMigrationOutcome;
    }

    /**
     * Vrai si une série commencée à `$since` est périmée par la dernière connexion OAuth
     * (`$marker`) : comparaison par instants (jamais de chaînes), égalité exacte comprise.
     *
     * @param  string $since  Début de série (Y-m-d H:i:s)
     * @param  string $marker Valeur de DOLI2SHOP_OAUTH_CONNECTED_AT[_<rowid>] ('' si absente)
     * @return bool
     * @since 2.6.3
     */
    private static function isTokenExchangeStreakStale(string $since, string $marker): bool
    {
        if ($marker === '') {
            return false;
        }
        $sinceTs = strtotime($since);
        $markerTs = strtotime($marker);
        return $sinceTs !== false && $markerTs !== false && $sinceTs <= $markerTs;
    }

    /**
     * Série d'échecs en cours pour cette boutique, ou null. Une série dont le début précède (ou
     * égale) la dernière connexion OAuth est ignorée et effacée : la reconnexion a remplacé le jeton.
     *
     * @return array{since:string,count:int,http:int,error:string}|null
     * @since 2.6.3
     */
    private function readTokenExchangeFailureStreak(): ?array
    {
        $streak = self::readTokenExchangeFailureStreakFor($this->fkStore, $this->isDefaultStore);
        if ($streak === null) {
            return null;
        }
        $marker = getDolGlobalString(self::tokenExchangeFailureConstantName($this->fkStore, $this->isDefaultStore, 'DOLI2SHOP_OAUTH_CONNECTED_AT'));
        if (self::isTokenExchangeStreakStale($streak['since'], $marker)) {
            $this->clearTokenExchangeFailureStreak();
            return null;
        }
        return $streak;
    }

    /**
     * Lecture brute des trois constantes de série (sans effet de bord). Un `since` sans `count`
     * valide est une série invalide (null) ; une cause illisible ou hostile devient `inconnu`.
     *
     * @param  int  $fkStore        Rowid de la boutique
     * @param  bool $isDefaultStore Boutique par défaut
     * @return array{since:string,count:int,http:int,error:string}|null
     * @since 2.6.3
     */
    private static function readTokenExchangeFailureStreakFor(int $fkStore, bool $isDefaultStore): ?array
    {
        $since = getDolGlobalString(self::tokenExchangeFailureConstantName($fkStore, $isDefaultStore, self::TOKEN_EXCHANGE_FAIL_SINCE_CONST));
        if ($since === '' || strtotime($since) === false) {
            return null;
        }
        $count = getDolGlobalInt(self::tokenExchangeFailureConstantName($fkStore, $isDefaultStore, self::TOKEN_EXCHANGE_FAIL_COUNT_CONST));
        if ($count < 1) {
            return null;
        }
        $count = min($count, self::TOKEN_EXCHANGE_FAILURE_COUNT_CAP); // plafond : valeur exportée jamais au-delà
        $last = getDolGlobalString(self::tokenExchangeFailureConstantName($fkStore, $isDefaultStore, self::TOKEN_EXCHANGE_FAIL_LAST_CONST));
        $http = 0;
        $error = 'inconnu';
        if (preg_match('/^(\d{1,3}) ([a-z_]{1,64})$/', $last, $m)) {
            $http = (int) $m[1];
            $error = $m[2];
        }

        return array('since' => $since, 'count' => $count, 'http' => $http, 'error' => $error);
    }

    /**
     * Compte un échec de plus dans la série de cette boutique et le journalise avec sa cause.
     * Écriture non bloquante : un refus ou une exception est journalisé, jamais levé. `since`
     * est écrit EN PREMIER : s'il est refusé, rien d'autre n'est écrit (pas de série bancale).
     *
     * @param  int    $http  Statut HTTP de l'échec
     * @param  string $error Code d'erreur filtré
     * @return void
     * @since 2.6.3
     */
    private function recordTokenExchangeFailure(int $http, string $error): void
    {
        $prefix = $this->migrationLogPrefix('recordTokenExchangeFailure');
        $now = date('Y-m-d H:i:s');
        $since = $now;
        $count = 1;
        try {
            $streak = $this->readTokenExchangeFailureStreak();
            $writes = array(
                self::TOKEN_EXCHANGE_FAIL_SINCE_CONST => $since,
                self::TOKEN_EXCHANGE_FAIL_COUNT_CONST => (string) $count,
                self::TOKEN_EXCHANGE_FAIL_LAST_CONST => $http . ' ' . $error,
            );
            if ($streak !== null) {
                // Série en cours : écritures minimales (SINCE jamais réécrit, LAST seulement s'il
                // change, COUNT seulement sous le plafond) ; à l'infini, zéro écriture par run.
                $since = $streak['since'];
                $count = min(self::TOKEN_EXCHANGE_FAILURE_COUNT_CAP, $streak['count'] + 1);
                $writes = array();
                if ($streak['count'] < self::TOKEN_EXCHANGE_FAILURE_COUNT_CAP) {
                    $writes[self::TOKEN_EXCHANGE_FAIL_COUNT_CONST] = (string) $count;
                }
                if ($streak['http'] !== $http || $streak['error'] !== $error) {
                    $writes[self::TOKEN_EXCHANGE_FAIL_LAST_CONST] = $http . ' ' . $error;
                }
            }

            dol_include_once('/core/lib/admin.lib.php');
            foreach ($writes as $base => $value) {
                $name = self::tokenExchangeFailureConstantName($this->fkStore, $this->isDefaultStore, $base);
                if (dolibarr_set_const($this->db, $name, $value, 'chaine', 0, '', $this->entity) <= 0) {
                    $this->log($prefix . 'écriture de la série d\'échecs refusée (' . $name . '), non bloquant', LOG_WARNING);
                    break; // SINCE refusé : rien d'autre ; COUNT/LAST refusés : lecture suivante = série invalide
                }
            }
        } catch (\Throwable $e) {
            $this->log($prefix . 'écriture de la série d\'échecs impossible (' . get_class($e) . '), non bloquant', LOG_WARNING);
        }

        $sinceTs = strtotime($since);
        $elapsed = ($sinceTs === false) ? 0 : max(0, time() - $sinceTs);
        $message = $prefix . 'échange de jeton en échec (statut HTTP ' . $http . ', code ' . $error . '), ' . $count
            . ' échec(s) consécutif(s) depuis ' . $since . ', aucun jeton écrit, nouvel essai au prochain run';
        if ($elapsed >= self::TOKEN_EXCHANGE_FAILURE_GRACE_SECONDS) {
            $message .= ' — échec persistant depuis ' . intdiv($elapsed, 86400) . ' jours';
        }
        $this->log($message, LOG_ERR);
    }

    /**
     * Efface la série d'échecs de cette boutique (échange réussi, rejet définitif, refresh réussi,
     * boutique déjà migrée, reconnexion OAuth). Non bloquant.
     *
     * @param  bool $onlyIfPresent true = ne rien faire sans série (chemins fréquents : CRON quotidien,
     *                             refresh) pour ne pas émettre trois DELETE par boutique à chaque run
     * @return void
     * @since 2.6.3
     */
    private function clearTokenExchangeFailureStreak(bool $onlyIfPresent = false): void
    {
        try {
            if ($onlyIfPresent && getDolGlobalString(self::tokenExchangeFailureConstantName($this->fkStore, $this->isDefaultStore, self::TOKEN_EXCHANGE_FAIL_SINCE_CONST)) === '') {
                return;
            }
            dol_include_once('/core/lib/admin.lib.php');
            foreach (array(self::TOKEN_EXCHANGE_FAIL_SINCE_CONST, self::TOKEN_EXCHANGE_FAIL_COUNT_CONST, self::TOKEN_EXCHANGE_FAIL_LAST_CONST) as $base) {
                $name = self::tokenExchangeFailureConstantName($this->fkStore, $this->isDefaultStore, $base);
                if (dolibarr_del_const($this->db, $name, $this->entity) <= 0) {
                    $this->log($this->migrationLogPrefix('clearTokenExchangeFailureStreak') . 'effacement refusé (' . $name . '), non bloquant', LOG_WARNING);
                }
            }
        } catch (\Throwable $e) {
            $this->log($this->migrationLogPrefix('clearTokenExchangeFailureStreak') . 'effacement impossible (' . get_class($e) . '), non bloquant', LOG_WARNING);
        }
    }

    /**
     * Résumé exporté (JSON du diagnostic) des séries d'échecs d'échange en cours : valeurs brutes
     * (aucun texte, jeton, secret ni corps). Ne lève jamais. Une lecture SQL des boutiques en échec
     * est signalée par `available = false` (jamais un repli silencieux sur le chemin historique).
     *
     * @param  object $db     Handler de base
     * @param  int    $entity Entité
     * @return array{available:bool,streaks:array<int,array{store:int,since:string,count:int,last_http:int,last_error:string,persistent:bool}>}
     * @since 2.6.3
     */
    public static function tokenExchangeFailureSummary($db, int $entity): array
    {
        $streaks = array();
        try {
            require_once dirname(__FILE__) . '/storeservice.class.php';
            $stores = (new StoreService($db, $entity))->getAllOrNull();
            if ($stores === null) {
                return array('available' => false, 'streaks' => array());
            }
            $targets = array();
            $hasDefault = false;
            foreach ($stores as $store) {
                $isDefault = !empty($store->is_default);
                $hasDefault = $hasDefault || $isDefault;
                $targets[] = array((int) $store->rowid, $isDefault);
            }
            if (!$hasDefault) {
                $targets[] = array(0, false); // constantes nues : installation sans ligne « boutique par défaut »
            }
            foreach ($targets as list($rowid, $isDefault)) {
                $streak = self::readTokenExchangeFailureStreakFor($rowid, $isDefault);
                if ($streak === null) {
                    continue;
                }
                $marker = getDolGlobalString(self::tokenExchangeFailureConstantName($rowid, $isDefault, 'DOLI2SHOP_OAUTH_CONNECTED_AT'));
                if (self::isTokenExchangeStreakStale($streak['since'], $marker)) {
                    continue; // série antérieure à la dernière connexion OAuth : périmée
                }
                $streaks[] = array(
                    'store' => $rowid,
                    'since' => $streak['since'],
                    'count' => $streak['count'],
                    'last_http' => $streak['http'],
                    'last_error' => $streak['error'],
                    'persistent' => (time() - (int) strtotime($streak['since'])) >= self::TOKEN_EXCHANGE_FAILURE_GRACE_SECONDS,
                );
            }
        } catch (\Throwable $e) {
            return array('available' => false, 'streaks' => array());
        }
        return array('available' => true, 'streaks' => $streaks);
    }

    /**
     * Éligibilité statique (sans verrou) à la migration par échange de jeton.
     *
     * @return bool
     * @since 2.6.3
     */
    /**
     * Préfixe de journal identifiant la boutique (valeurs non secrètes).
     *
     * @param  string $method Nom de méthode
     * @return string
     * @since 2.6.3
     */
    private function migrationLogPrefix(string $method): string
    {
        return $method . '() [fkStore=' . (int) $this->fkStore . ' host=' . (string) ($this->config->shopify_store_hostname ?? '') . '] - ';
    }

    private function isEligibleForTokenExchange(): bool
    {
        if (empty($this->config)) {
            return false;
        }
        $config = $this->config;
        if (
            empty($config->shopify_store_hostname)
            || empty($config->shopify_access_token)
            || empty($config->shopify_api_key)
            || empty($config->shopify_api_secret_key)
        ) {
            return false;
        }
        if (!empty($config->shopify_token_expires_at) || !empty($config->shopify_refresh_token)) {
            return false; // déjà migrée
        }
        if ((string) $config->shopify_api_key !== self::PUBLIC_APP_CLIENT_ID) {
            return false; // appli personnalisée / jeton manuel
        }

        $markerName = ($this->fkStore > 0 && !$this->isDefaultStore)
            ? 'DOLI2SHOP_OAUTH_CONNECTED_AT_' . (int) $this->fkStore
            : 'DOLI2SHOP_OAUTH_CONNECTED_AT';
        return getDolGlobalString($markerName) !== '';
    }

    /**
     * Relit en base le flag « reconnexion requise » (absent de $this->config) : une copie à 1
     * suffit. Secondaire = ligne stores ; défaut/legacy = constante OU ligne boutique par défaut.
     *
     * @return bool
     * @since 2.6.3
     */
    private function isReconnectRequiredFlagSet(): bool
    {
        if ($this->fkStore > 0 && !$this->isDefaultStore) {
            require_once dirname(__FILE__) . '/storeservice.class.php';
            $storeService = new StoreService($this->db, $this->entity);
            $store = $storeService->fetch($this->fkStore);
            return $store !== null && !empty($store->token_reconnect_required);
        }
        if (getDolGlobalInt('DOLI2SHOP_TOKEN_RECONNECT_REQUIRED') > 0) {
            return true;
        }
        $defaultStoreRow = $this->resolveDefaultStoreRow();
        return $defaultStoreRow !== null && !empty($defaultStoreRow->token_reconnect_required);
    }

    /**
     * Statut du point d'accès jeton qui signale un incident passager (5xx, 429) : rien n'est
     * écrit et l'appel est rejoué plus tard. Définition unique, partagée par le refresh et
     * l'échange de jeton.
     *
     * @param  int $status Statut HTTP
     * @return bool
     * @since 2.6.3
     */
    private static function isTransientTokenEndpointStatus(int $status): bool
    {
        return $status >= 500 || $status === 429;
    }

    /**
     * Code d'erreur OAuth filtré d'une réponse du point d'accès de jeton (`/^[a-z_]{1,64}$/`),
     * `inconnu` sinon. Jamais d'autre contenu du corps.
     *
     * @param  mixed $decoded Corps JSON décodé
     * @return string
     * @since 2.6.3
     */
    private static function extractTokenEndpointErrorCode($decoded): string
    {
        return (is_array($decoded) && isset($decoded['error']) && is_string($decoded['error'])
            && preg_match('/^[a-z_]{1,64}$/', $decoded['error'])) ? $decoded['error'] : 'inconnu';
    }

    /**
     * Rejet DÉFINITIF d'un refresh : le refresh_token est prouvé mort. (401, invalid_request) est
     * documenté par Shopify ; (400|401, invalid_grant) est la forme OAuth standard. Tout autre
     * échec non transitoire n'est pas définitif.
     *
     * @param  int    $status Statut HTTP
     * @param  string $error  Code d'erreur filtré
     * @return bool
     * @since 2.6.3
     */
    private static function isDefinitiveRefreshRejection(int $status, string $error): bool
    {
        return ($status === 401 && $error === 'invalid_request')
            || (in_array($status, [400, 401], true) && $error === 'invalid_grant');
    }

    /**
     * Fabrique du client HTTP du refresh de jeton (point d'injection des tests : aucun réseau).
     *
     * @param  array $options Options Guzzle
     * @return Client
     * @since 2.6.3
     */
    protected function buildTokenRefreshClient(array $options): Client
    {
        return new Client($options);
    }

    /**
     * Fabrique du client HTTP de l'échange de jeton (point d'injection des tests : aucun réseau).
     *
     * @param  array $options Options Guzzle
     * @return Client
     * @since 2.6.3
     */
    protected function buildTokenExchangeClient(array $options): Client
    {
        return new Client($options);
    }

    /**
     * Appel HTTP d'échange de jeton (POST https://{shop}/admin/oauth/access_token,
     * grant_type=token-exchange, expiring=1). Surchargeable (tests : aucun réseau).
     *
     * Ne journalise JAMAIS ni jeton, ni secret, ni corps de réponse : statut HTTP et code
     * d'erreur Shopify (filtré) seulement.
     *
     * @param  string $subjectToken Jeton non expirable à échanger
     * @return array{outcome:string,http?:int,error?:string,access_token?:string,refresh_token?:string,expires_at?:string}|null
     *         null = réseau, 5xx ou 429 (transitoire) ; outcome 'rejected' = 400 invalid_subject_token ;
     *         'failed' = autre 4xx ou 200 incomplet, avec la cause : `http` (statut) et `error` (code
     *         Shopify filtré par /^[a-z_]{1,64}$/, 'inconnu', ou 'reponse_incomplete' pour un 200
     *         incomplet) ; 'ok' = triplet obtenu.
     * @since 2.6.3
     */
    protected function performTokenExchangeHttpCall(string $subjectToken): ?array
    {
        try {
            $client = $this->buildTokenExchangeClient([
                'base_uri' => 'https://' . $this->config->shopify_store_hostname . '/',
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
                'http_errors' => false,
                'timeout' => 15,
                'allow_redirects' => false,
            ]);

            $response = $client->request('POST', 'admin/oauth/access_token', [
                RequestOptions::JSON => [
                    'client_id' => $this->config->shopify_api_key,
                    'client_secret' => $this->config->shopify_api_secret_key,
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:token-exchange',
                    'subject_token' => $subjectToken,
                    'subject_token_type' => 'urn:shopify:params:oauth:token-type:offline-access-token',
                    'requested_token_type' => 'urn:shopify:params:oauth:token-type:offline-access-token',
                    'expiring' => 1,
                ],
            ]);

            $statusCode = $response->getStatusCode();
            $decoded = json_decode((string) $response->getBody()->getContents(), true);

            if (self::isTransientTokenEndpointStatus($statusCode)) {
                $this->log($this->migrationLogPrefix('performTokenExchangeHttpCall') . 'statut HTTP ' . $statusCode, LOG_ERR);
                return null;
            }

            if ($statusCode !== 200) {
                $errorCode = self::extractTokenEndpointErrorCode($decoded);
                $this->log($this->migrationLogPrefix('performTokenExchangeHttpCall') . 'statut HTTP ' . $statusCode . ', code erreur Shopify: ' . $errorCode, LOG_ERR);
                if ($statusCode === 400 && $errorCode === 'invalid_subject_token') {
                    return ['outcome' => 'rejected'];
                }
                return ['outcome' => 'failed', 'http' => $statusCode, 'error' => $errorCode];
            }

            $this->log($this->migrationLogPrefix('performTokenExchangeHttpCall') . 'statut HTTP 200', LOG_INFO);
            if (!is_array($decoded) || empty($decoded['access_token']) || empty($decoded['refresh_token']) || empty($decoded['expires_in'])) {
                $this->log($this->migrationLogPrefix('performTokenExchangeHttpCall') . 'réponse 200 incomplète (champs manquants)', LOG_ERR);
                return ['outcome' => 'failed', 'http' => 200, 'error' => 'reponse_incomplete'];
            }

            return [
                'outcome' => 'ok',
                'access_token' => (string) $decoded['access_token'],
                'refresh_token' => (string) $decoded['refresh_token'],
                'expires_at' => date('Y-m-d H:i:s', time() + (int) $decoded['expires_in'] - self::TOKEN_EXPIRY_MARGIN_SECONDS),
            ];
        } catch (\Throwable $e) {
            $this->log($this->migrationLogPrefix('performTokenExchangeHttpCall') . 'erreur réseau: ' . get_class($e), LOG_ERR);
            return null;
        }
    }

    /**
     * Écrit le triplet access_token/refresh_token/token_expires_at dans les constantes
     * DOLI2SHOP_* (copie « boutique par défaut / chemin historique »). Chaque écriture est
     * vérifiée individuellement — même pattern que oauth_receive.php — jamais silencieuse.
     *
     * Story write-default-store-constants-flag-reconnect-hors-contrat (AC1, Task 1 — décision
     * assumée) : la 4ᵉ écriture (remise à zéro de DOLI2SHOP_TOKEN_RECONNECT_REQUIRED) reste
     * volontairement HORS du contrat de retour ($ok ne reflète que le triplet de jeton). Une
     * autre option (faire échouer $ok si cette 4ᵉ écriture échoue seule) romprait la distinction
     * que le hotfix 2.5.2 (point 3, cf. persistRefreshedToken()) a précisément établie entre
     * « le jeton est persisté » et « le flag est à jour » : côté chemin fkStore===0 (plus bas,
     * persistRefreshedToken()), le retour de CETTE méthode EST le retour de persistRefreshedToken()
     * lui-même — un échec isolé du flag ferait alors passer par markReconnectRequired(), qui
     * repose « reconnexion requise » sur les deux copies, y compris celle qui vient de recevoir
     * un jeton pourtant valide. Le flag se corrige de lui-même au prochain refresh réussi (nouvel
     * appel à cette méthode) ou via fetchFreshTokenState() (point 2 : adoption de la copie la
     * plus fraîche) — auto-guérison jugée suffisante pour ne pas complexifier le contrat de
     * retour. Journalisé distinctement (AC2) pour ne jamais confondre cet échec isolé avec un
     * échec de persistance du jeton lui-même.
     *
     * Ordre d'écriture (contrat de reprise, 2.6.3) : REFRESH_TOKEN, TOKEN_EXPIRES_AT, puis
     * ACCESS_TOKEN en dernier ; compensation (suppression de REFRESH_TOKEN) en migration seulement.
     *
     * @param  string $accessToken  Nouvel access_token
     * @param  string $refreshToken Nouveau refresh_token
     * @param  string $expiresAt    Échéance calculée
     * @return bool true si les 3 écritures du TRIPLET DE JETON ont réussi — indépendamment du
     *              résultat de la remise à zéro du flag reconnexion (voir docblock ci-dessus)
     * @since 2.5.2
     */
    private function writeDefaultStoreTokenConstants(string $accessToken, string $refreshToken, string $expiresAt, bool $compensateOnFailure = false): bool
    {
        dol_include_once('/core/lib/admin.lib.php');
        // Ordre = contrat de reprise (pas de transaction : begin()/rollback() du cœur sont imbriqués
        // par compteur, le rollback interne de dolibarr_set_const() ne défait rien sous une
        // transaction englobante). refresh_token, échéance, puis jeton d'accès EN DERNIER : une
        // panne avant lui laisse l'ancien jeton d'accès intact.
        // Compensation ($compensateOnFailure, migration sur le chemin où les CONSTANTES sont la
        // copie primaire, c.-à-d. fkStore === 0 ; état « refresh_token vide » lu par l'appelant
        // avant l'échange, jamais relu ici) : une écriture refusée après REFRESH_TOKEN supprime
        // ce qui vient d'être écrit (refresh_token, puis échéance), pour que la boutique redevienne
        // éligible à l'échange avec le jeton d'origine intact. Refus de la suppression : WARNING,
        // état résiduel. Jamais de compensation en refresh (l'ancien refresh_token reste le repli),
        // ni pour la boutique par défaut via forStore() (la ligne stores est la copie primaire,
        // les constantes sont une synchro best-effort).
        // 2.6.3 : le triplet est écrit par l'écrivain PARTAGÉ (lib/doli2shop.lib.php), seul autorisé à
        // en écrire les trois noms (garde-fou de classe) ; ordre, retour contrôlé et compensation y vivent.
        $tripletResult = doli2shopWriteDefaultStoreTokenTriplet(
            $this->db,
            (int) $this->entity,
            $accessToken,
            $refreshToken,
            $expiresAt,
            $compensateOnFailure,
            function (string $message, int $level): void {
                $this->log('writeDefaultStoreTokenConstants() - ' . $message, $level);
            }
        );
        $ok = $tripletResult['ok'];
        if ($ok) {
            $flagReset = (dolibarr_set_const($this->db, 'DOLI2SHOP_TOKEN_RECONNECT_REQUIRED', '0', 'yesno', 0, '', $this->entity) > 0);
            if (!$flagReset) {
                // AC2 : journalisé À PART des 3 écritures ci-dessus — le triplet de jeton, lui,
                // a réussi ($ok est vrai à ce stade). Ne pas confondre avec un échec de
                // persistance du jeton lui-même (message distinct, cf. Dev Notes de la story).
                $this->log(
                    'writeDefaultStoreTokenConstants() - le triplet de jeton a été persisté avec '
                    . 'succès mais la remise à zéro de DOLI2SHOP_TOKEN_RECONNECT_REQUIRED a échoué '
                    . 'seule (entity=' . $this->entity . ') — non bloquant (hors contrat de retour,'
                    . ' cf. docblock), le flag se corrigera au prochain refresh réussi',
                    LOG_ERR
                );
            }
        }
        return $ok;
    }

    /**
     * Persiste le nouveau couple access_token/refresh_token/token_expires_at APRÈS un refresh
     * réussi, AVANT toute utilisation (CORRECTION VALIDATE P3).
     *
     * Hotfix 2.5.2 (AC1/AC2/AC5) : la boutique PAR DÉFAUT a deux copies de ses credentials — la
     * ligne `stores` ET les constantes DOLI2SHOP_*. La décision « écrire aussi les constantes »
     * se prend sur `$this->isDefaultStore`, JAMAIS sur `$this->fkStore > 0` seul (qui vaut aussi
     * vrai pour la boutique par défaut accédée via forStore(), ex. ShopifyTokenRefreshCron —
     * c'était la source du défaut : refresh via forStore() n'écrivait alors QUE la ligne
     * `stores`, jamais les constantes, laissant une copie avec un refresh_token périmé/révoqué
     * par Shopify dès que l'autre copie rafraîchissait). Une boutique SECONDAIRE (Epic 47)
     * continue à n'écrire QUE la ligne `stores`, jamais les constantes — invariant inchangé.
     *
     * Review (point 3, HIGH) — CONTRAT DE RETOUR EXPLICITE en cas d'échec PARTIEL (branche
     * boutique par défaut / fkStore>0) : le retour reflète UNIQUEMENT le succès de la copie
     * PRIMAIRE de CE chemin (la ligne `stores`, écrite par forStore()), jamais un ET avec le
     * résultat de la synchro best-effort vers les constantes. Rationale : si le refresh Shopify
     * a réussi et que la ligne `stores` porte déjà le jeton neuf, mais que SEULE la synchro vers
     * les constantes échoue (panne SQL transitoire), renvoyer false ferait passer
     * ensureFreshToken() par markReconnectRequired() — qui, `isDefaultStore` étant vrai, pose le
     * flag "reconnexion requise" SUR LES DEUX copies, y compris celle qui vient de recevoir le
     * jeton valide. Ce cas (« refresh réussi, synchro seule en échec ») est donc DISTINCT de
     * « Shopify a rejeté le refresh » (qui ne passe jamais par cette méthode : ensureFreshToken()
     * appelle markReconnectRequired() directement sur `$result['ok'] !== true`, avant tout appel
     * à persistRefreshedToken()) et de « la copie primaire elle-même a échoué » (ci-dessous,
     * return false — cas réel, traité comme avant). L'écart entre les deux copies laissé par une
     * synchro en échec s'auto-guérit au prochain double-check post-lock (fetchFreshTokenState(),
     * point 2 : adoption de la copie la plus fraîche) ou au refresh suivant.
     *
     * @param  string $accessToken  Nouvel access_token
     * @param  string $refreshToken Nouveau refresh_token (rotation obligatoire, usage unique)
     * @param  string $expiresAt    Échéance calculée (marge de sécurité déjà déduite)
     * @return bool true si la copie PRIMAIRE de ce chemin a été persistée avec succès —
     *              indépendamment du résultat d'une synchro best-effort vers l'AUTRE copie de
     *              la boutique par défaut ; false si la copie primaire elle-même a échoué.
     * @since 2.4.1
     */
    private function persistRefreshedToken(string $accessToken, string $refreshToken, string $expiresAt): bool
    {
        if (strlen($refreshToken) > 500) {
            $this->log('persistRefreshedToken() - refresh_token > 500 caractères, risque de troncature silencieuse (colonne varchar(512))', LOG_WARNING);
        }

        if ($this->fkStore > 0) {
            require_once dirname(__FILE__) . '/storeservice.class.php';
            $storeService = new StoreService($this->db, $this->entity);
            $result = $storeService->update($this->fkStore, [
                'access_token' => $accessToken,
                'refresh_token' => $refreshToken,
                'token_expires_at' => $expiresAt,
                'token_reconnect_required' => false,
            ]);
            // Contrat de StoreService::update() (revu en 58-3) : 1 = ligne modifiée ;
            // 0 = no-op légitime (valeurs déjà identiques) ; -1 = erreur SQL ;
            // -2 = boutique introuvable/hors entité. Ici, seul 1 vaut succès : un refresh de
            // jeton qui n'écrit rien est suspect, la strictesse est intentionnelle.
            $storeRowWritten = ($result >= 1);

            if (!$this->isDefaultStore) {
                // Boutique secondaire (AC2, invariant Epic 47) : jamais les constantes.
                return $storeRowWritten;
            }

            // Boutique PAR DÉFAUT accédée via forStore() (fkStore > 0 malgré tout) : synchroniser
            // AUSSI les constantes (AC1) — c'est exactement le chemin qui était cassé.
            $constantsWritten = $this->writeDefaultStoreTokenConstants($accessToken, $refreshToken, $expiresAt);
            if (!$constantsWritten) {
                $this->log('persistRefreshedToken() - ÉCHEC synchronisation des constantes DOLI2SHOP_* pour la boutique par défaut (rowid=' . $this->fkStore . ') après refresh via forStore() — NON BLOQUANT : la ligne stores (copie primaire de ce chemin) porte déjà le jeton neuf, auto-guérison au prochain double-check ou refresh (review point 3)', LOG_ERR);
            }

            // Point 3 : le contrat de retour ne dépend QUE de la copie primaire de ce chemin —
            // voir docblock ci-dessus.
            return $storeRowWritten;
        }

        // fkStore === 0 : chemin historique (constantes). Recouvre deux cas distincts :
        //  - install JAMAIS migrée (table `stores` vide) : AC5, comportement strictement
        //    inchangé, une seule copie ;
        //  - boutique par défaut d'une install MIGRÉE, mais accédée sans objet boutique (ex.
        //    écrans admin qui utilisent délibérément `new ShopifyApi($db)` pour la boutique
        //    par défaut — Story 49-9).
        // Compensation seulement en migration (config sans refresh_token avant l'échange) ; ici les
        // constantes sont la copie primaire.
        $constantsWritten = $this->writeDefaultStoreTokenConstants($accessToken, $refreshToken, $expiresAt, empty($this->config->shopify_refresh_token));

        if ($constantsWritten) {
            // AC1 : si une ligne "boutique par défaut" existe déjà (install migrée), la
            // synchroniser aussi. Sans cela, un refresh déclenché depuis CE chemin (écrans
            // admin, CRON import historique) consommerait le refresh_token à usage unique sans
            // jamais le répercuter sur la ligne `stores` — cassant le PROCHAIN refresh tenté via
            // forStore() (ex. le CRON quotidien), exactement le même défaut vu dans l'autre sens.
            // Best-effort et non bloquant : les constantes (seule source lue par CE chemin) sont
            // déjà persistées avec succès ; un échec de cette synchro secondaire ne doit jamais
            // faire échouer le refresh lui-même. AC5/point 6 (review) : table vide ->
            // resolveDefaultStoreRow() renvoie null (mémorisé, UN SEUL SELECT par instance) ->
            // aucune écriture supplémentaire, comportement strictement inchangé.
            $defaultStoreRow = $this->resolveDefaultStoreRow();
            if ($defaultStoreRow !== null) {
                require_once dirname(__FILE__) . '/storeservice.class.php';
                $storeService = new StoreService($this->db, $this->entity);
                $syncResult = $storeService->update((int) $defaultStoreRow->rowid, [
                    'access_token' => $accessToken,
                    'refresh_token' => $refreshToken,
                    'token_expires_at' => $expiresAt,
                    'token_reconnect_required' => false,
                ]);
                if ($syncResult < 0) {
                    $this->log('persistRefreshedToken() - synchro best-effort de la ligne stores (boutique par défaut rowid=' . $defaultStoreRow->rowid . ') échouée après refresh via constantes (non bloquant)', LOG_WARNING);
                }
            }
        }

        return $constantsWritten;
    }

    /**
     * Applique le nouveau couple en mémoire ($this->config) ET invalide/réécrit le cache statique
     * (piège identifié — sinon une 2e instanciation de ShopifyApi dans le même process PHP
     * relirait l'ancien token, potentiellement déjà invalidé côté Shopify après rotation).
     *
     * @param  string $accessToken   Nouvel access_token
     * @param  string $refreshToken  Nouveau refresh_token
     * @param  string $expiresAt     Échéance calculée
     * @param  bool   $reinitClient  true = reconstruire le client Guzzle avec le nouveau header
     * @return void
     * @since 2.4.1
     */
    private function applyRefreshedToken(string $accessToken, string $refreshToken, string $expiresAt, bool $reinitClient): void
    {
        $this->config->shopify_access_token = $accessToken;
        $this->config->shopify_refresh_token = $refreshToken;
        $this->config->shopify_token_expires_at = $expiresAt;

        $cacheKey = $this->entity . ':' . $this->fkStore;
        self::$configCache[$cacheKey] = clone $this->config;

        if ($reinitClient) {
            $this->initClient();
        }
    }

    /**
     * Marque la boutique en statut "reconnexion requise" (AC9) — signal admin non bloquant.
     * N'A JAMAIS pour effet de désactiver la boutique (invariant Epic 47 : la boutique par
     * défaut n'est jamais bloquée automatiquement).
     *
     * Hotfix 2.5.2 (AC3) : même asymétrie que persistRefreshedToken() — posait déjà le flag à
     * deux endroits différents selon `$fkStore`, sans jamais tenir compte de `is_default`. Une
     * boutique par défaut accédée via forStore() ne posait le flag QUE sur la ligne `stores`,
     * jamais sur la constante lue par les écrans admin de la boutique par défaut.
     *
     * @return void
     * @since 2.4.1
     */
    private function markReconnectRequired(): void
    {
        try {
            if ($this->fkStore > 0) {
                require_once dirname(__FILE__) . '/storeservice.class.php';
                $storeService = new StoreService($this->db, $this->entity);
                $storeService->setReconnectRequired($this->fkStore, true);

                if ($this->isDefaultStore) {
                    // AC3 : boutique par défaut accédée via forStore() -> poser aussi le flag
                    // côté constantes (sinon un écran lisant les constantes pour la boutique par
                    // défaut ne voit jamais "reconnexion requise").
                    dol_include_once('/core/lib/admin.lib.php');
                    dolibarr_set_const($this->db, 'DOLI2SHOP_TOKEN_RECONNECT_REQUIRED', '1', 'yesno', 0, '', $this->entity);
                }
            } else {
                dol_include_once('/core/lib/admin.lib.php');
                dolibarr_set_const($this->db, 'DOLI2SHOP_TOKEN_RECONNECT_REQUIRED', '1', 'yesno', 0, '', $this->entity);

                // Symétrique : si une ligne "boutique par défaut" existe (install migrée),
                // poser aussi le flag côté ligne stores (best-effort). AC5/point 6 (review) :
                // table vide -> resolveDefaultStoreRow() renvoie null (mémorisé, UN SEUL SELECT
                // par instance/cycle de refresh — partagé avec fetchFreshTokenState()/
                // persistRefreshedToken() de la MÊME instance), aucune écriture supplémentaire.
                $defaultStoreRow = $this->resolveDefaultStoreRow();
                if ($defaultStoreRow !== null) {
                    require_once dirname(__FILE__) . '/storeservice.class.php';
                    $storeService = new StoreService($this->db, $this->entity);
                    $storeService->setReconnectRequired((int) $defaultStoreRow->rowid, true);
                }
            }
        } catch (\Throwable $e) {
            $this->log('markReconnectRequired() - échec écriture flag (non bloquant): ' . $e->getMessage(), LOG_WARNING);
        }
    }

    /**
     * Version de l'API Shopify utilisée pour les appels GraphQL (endpoint).
     *
     * Story 51-2 (CORRECTION VALIDATE P-HIGH) : NE PLUS utiliser cet accesseur comme source
     * de la « version cible webhooks » — ShopifyWebhooks utilise désormais la constante
     * séparée self::WEBHOOK_TARGET_API_VERSION (cf. commentaire de la constante).
     *
     * @return string ex. '2026-07'
     * @since 2.3.2
     */
    public function getApiVersion(): string
    {
        return $this->apiVersion;
    }

    /**
     * Factory : instancie ShopifyApi avec les credentials d'une boutique spécifique.
     * Raccourci utile pour ImportProducts/ShopifyProductImporter.
     *
     * @param DoliDB   $db     Database handler
     * @param object   $store  Objet boutique (StoreService)
     * @param int|null $entity Entité (null = conf->entity)
     * @return self
     */
    public static function forStore($db, $store, $entity = null): self
    {
        return new self($db, $entity, $store);
    }

    /**
     * Get config object
     *
     * @return object Configuration
     */
    public function getConfig()
    {
        return $this->config;
    }
    
    /**
     * Test Shopify API connection and available scopes
     * 
     * @return array Test results with status and details
     */
    public function testShopifyConnection()
    {
        $results = [
            'connection' => false,
            'scopes' => [],
            'scopes_analysis' => [],
            'shop_info' => null,
            'errors' => []
        ];
        
        // Define required scopes with descriptions
        // v2.0.0 - Liste des scopes optimisés (23 scopes)
        // REQUIRED = 14 scopes obligatoires
        // OPTIONAL = 9 scopes utiles selon fonctionnalités
        $requiredScopes = [
            // Products & Inventory (REQUIRED)
            'read_products' => ['required' => true, 'category' => 'products', 'description' => 'read_products'],
            'write_products' => ['required' => true, 'category' => 'products', 'description' => 'write_products'],
            'read_inventory' => ['required' => true, 'category' => 'inventory', 'description' => 'read_inventory'],
            'write_inventory' => ['required' => true, 'category' => 'inventory', 'description' => 'write_inventory'],
            'read_locations' => ['required' => true, 'category' => 'locations', 'description' => 'read_locations'],

            // Customers (REQUIRED - PII Access)
            'read_customers' => ['required' => true, 'category' => 'customers', 'description' => 'read_customers'],
            'write_customers' => ['required' => true, 'category' => 'customers', 'description' => 'write_customers'],

            // Orders (REQUIRED)
            'read_orders' => ['required' => true, 'category' => 'orders', 'description' => 'read_orders'],
            'write_orders' => ['required' => true, 'category' => 'orders', 'description' => 'write_orders'],

            // Fulfillment (REQUIRED - assigned orders)
            'read_assigned_fulfillment_orders' => ['required' => true, 'category' => 'fulfillment', 'description' => 'read_assigned_fulfillment_orders'],
            'write_assigned_fulfillment_orders' => ['required' => true, 'category' => 'fulfillment', 'description' => 'write_assigned_fulfillment_orders'],

            // Files & Themes (REQUIRED - for fileCreate workflow)
            'read_files' => ['required' => true, 'category' => 'files', 'description' => 'read_files'],
            'write_files' => ['required' => true, 'category' => 'files', 'description' => 'write_files'],
            'write_themes' => ['required' => true, 'category' => 'files', 'description' => 'write_themes'],

            // Publications & Channels (OPTIONAL - for collections)
            'read_channels' => ['required' => false, 'category' => 'channels', 'description' => 'read_channels'],
            'write_publications' => ['required' => false, 'category' => 'channels', 'description' => 'write_publications'],

            // Shipping (OPTIONAL - future use)
            'read_shipping' => ['required' => false, 'category' => 'shipping', 'description' => 'read_shipping'],
            'write_shipping' => ['required' => false, 'category' => 'shipping', 'description' => 'write_shipping'],

            // Historical Orders (OPTIONAL - orders > 60 days)
            'read_all_orders' => ['required' => false, 'category' => 'orders', 'description' => 'read_all_orders'],

            // Extended Fulfillment (OPTIONAL)
            'read_third_party_fulfillment_orders' => ['required' => false, 'category' => 'fulfillment', 'description' => 'read_third_party_fulfillment_orders'],
            'write_third_party_fulfillment_orders' => ['required' => false, 'category' => 'fulfillment', 'description' => 'write_third_party_fulfillment_orders'],
            'read_merchant_managed_fulfillment_orders' => ['required' => false, 'category' => 'fulfillment', 'description' => 'read_merchant_managed_fulfillment_orders'],
            'write_merchant_managed_fulfillment_orders' => ['required' => false, 'category' => 'fulfillment', 'description' => 'write_merchant_managed_fulfillment_orders']
        ];

        // Rendre read_channels et write_publications critiques si les collections sont activées
        if (getDolGlobalBool('DOLI2SHOP_SYNC_PRODUCT_COLLECTIONS')) {
            $requiredScopes['read_channels']['required'] = true;
            $requiredScopes['write_publications']['required'] = true;
            // Scopes obligatoires pour fileCreate workflow collections (write_files OU write_themes)
            $requiredScopes['write_files']['required'] = true;
            $requiredScopes['write_themes']['required'] = true;
        }

        // Rendre scopes fichiers obligatoires si synchronisation images produits activée
        if (getDolGlobalBool('DOLI2SHOP_SYNC_PRODUCT_IMAGES')) {
            // Scopes obligatoires pour fileCreate workflow produits (v3.0.0)
            $requiredScopes['write_files']['required'] = true;
            $requiredScopes['write_themes']['required'] = true;
        }
        
        if (empty($this->config) || empty($this->config->shopify_access_token) || empty($this->config->shopify_store_hostname)) {
            $results['errors'][] = 'Configuration API Shopify incomplete';
            return $results;
        }
        
        try {
            // Test basic connection with shop query
            $query = '
            query {
                shop {
                    name
                    email
                    currencyCode
                    plan {
                        displayName
                    }
                    billingAddress {
                        country
                    }
                }
                app {
                    requestedAccessScopes {
                        handle
                    }
                    installation {
                        accessScopes {
                            handle
                        }
                    }
                }
            }';
            
            $response = $this->executeGraphQL(['query' => $query]);
            
            if (!empty($response->data->shop)) {
                $results['connection'] = true;
                $results['shop_info'] = $response->data->shop;
                
                // Extract available scopes
                $availableScopes = [];
                if (!empty($response->data->app->installation->accessScopes)) {
                    foreach ($response->data->app->installation->accessScopes as $scope) {
                        $results['scopes'][] = $scope->handle;
                        $availableScopes[] = $scope->handle;
                    }
                }
                
                // Analyze scopes
                foreach ($requiredScopes as $scopeName => $scopeInfo) {
                    $isPresent = in_array($scopeName, $availableScopes);
                    $results['scopes_analysis'][] = [
                        'name' => $scopeName,
                        'description' => $scopeInfo['description'],
                        'required' => $scopeInfo['required'],
                        'present' => $isPresent,
                        'category' => $scopeInfo['category'],
                        'status' => $isPresent ? 'success' : ($scopeInfo['required'] ? 'error' : 'warning')
                    ];
                }
                
                $this->log("Shopify connection test successful", LOG_INFO);
            } else {
                $results['errors'][] = 'Réponse API Shopify invalide';
            }
            
        } catch (\Throwable $e) {
            // FIX 8 — \Throwable capture aussi TypeError/Error PHP 8 (ex. type mismatch config)
            $results['errors'][] = 'Erreur connexion API: ' . $e->getMessage();
            $this->log("Shopify connection test failed: " . $e->getMessage(), LOG_ERR);
        }

        return $results;
    }

    /**
     * Check if configuration is complete for a specific context
     * 
     * @param string $context         The context to check: 'general', 'orders', 'products'
     * @param bool   $requireLocation L'emplacement Shopify (`shopify_location_id`) est-il exigé ? Défaut `true` (sûr :
     *                                comportement historique pour tout appelant qui ne dit rien). À passer à `false`
     *                                pour les traitements qui ne POUSSENT PAS de stock vers Shopify (import et
     *                                rattrapage de commandes, rattrapage d'expéditions) : une boutique sans emplacement
     *                                y reste pleinement utilisable. Quand il est exigé et vide sur une boutique
     *                                SECONDAIRE, la détection automatique est tentée une fois (avec le jeton de la
     *                                boutique) avant de conclure à « incomplet ».
     * @return bool True if configuration is complete for the given context
     */
    public function isConfigurationComplete($context = 'general', $requireLocation = true)
    {
        // Check if configuration is loaded
        if (empty($this->config)) {
            dol_syslog("ShopifyApi::isConfigurationComplete - No configuration found", LOG_WARNING);
            return false;
        }
        
        // Check required Shopify fields (always required)
        $requiredShopifyFields = [
            'shopify_store_hostname',
            'shopify_access_token'
        ];
        
        foreach ($requiredShopifyFields as $field) {
            if (empty($this->config->$field)) {
                dol_syslog("ShopifyApi::isConfigurationComplete - Missing required field: " . $field, LOG_WARNING);
                return false;
            }
        }

        // L'emplacement se contrôle APRÈS le nom de domaine et le jeton : la détection appelle Shopify, ce qui n'a aucun
        // sens (ni coût acceptable) sans l'un ou l'autre.
        if ($requireLocation) {
            if (empty($this->config->shopify_location_id)) {
                $this->ensureLocationForSecondaryStore();
            }
            if (empty($this->config->shopify_location_id)) {
                dol_syslog("ShopifyApi::isConfigurationComplete - Missing required field: shopify_location_id", LOG_WARNING);
                return false;
            }
        }
        
        // Check context-specific fields
        $contextFields = [];
        switch ($context) {
            case 'orders':
                $contextFields = [
                    'order_origin',
                    'payment_terms',
                    'default_shipping_method_id',
                    'default_warehouse_id'
                ];
                break;
                
            case 'products':
                $contextFields = ['dolibarr_procate'];
                break;
                
            case 'general':
            default:
                // No additional fields required for general context
                break;
        }
        
        foreach ($contextFields as $field) {
            if (empty($this->config->$field)) {
                dol_syslog("ShopifyApi::isConfigurationComplete - Missing {$context} field: " . $field, LOG_WARNING);
                return false;
            }
        }
        
        return true;
    }

    /**
     * Boutique SECONDAIRE sans emplacement propre : le détecte avec SON jeton, l'enregistre dans SA colonne
     * (`stores.location_id`, jamais la constante globale) et le porte dans la configuration chargée. Échec mémorisé
     * par boutique (pas de nouvel appel Shopify pendant plusieurs heures). Sans effet sur la boutique par défaut et sur
     * le chemin historique.
     *
     * @param  int|null $maxPages Plafond de pages de la lecture des emplacements (traitement borné en temps)
     * @return bool true si la configuration chargée porte un emplacement à l'issue de l'appel
     * @since  2.6.3
     */
    public function ensureLocationForSecondaryStore(?int $maxPages = null): bool
    {
        if (empty($this->config)) {
            return false;
        }
        if (!empty($this->config->shopify_location_id)) {
            return true;
        }
        if ($this->fkStore <= 0 || $this->isDefaultStore) {
            return false;
        }
        // Aucun appel Shopify sans nom de domaine ni jeton.
        if (empty($this->config->shopify_store_hostname) || empty($this->config->shopify_access_token)) {
            return false;
        }
        try {
            require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';
            $outcome = doli2shopAutoDetectSecondaryStoreLocation($this->db, $this->createStoreServiceForLocationDetection(), $this, $this->fkStore, (int) $this->entity, null, $maxPages);
        } catch (\Throwable $e) {
            $this->log(__METHOD__ . " - detection d'emplacement impossible (" . get_class($e) . "): " . $e->getMessage(), LOG_ERR);
            return false;
        }
        if (empty($outcome['locationId'])) {
            return false;
        }
        $this->config->shopify_location_id = $outcome['locationId'];
        // Les instances suivantes de la même exécution (même boutique, éventuellement relue AVANT la détection) lisent
        // le cache de configuration : il porte l'emplacement détecté, pas la valeur vide d'avant.
        $cacheKey = $this->entity . ':' . $this->fkStore;
        if (isset(self::$configCache[$cacheKey])) {
            self::$configCache[$cacheKey]->shopify_location_id = $outcome['locationId'];
        }
        return true;
    }

    /**
     * Détecte l'emplacement de chaque boutique SECONDAIRE à colonne vide de la liste : UN SEUL endroit pour le filtre
     * (secondaire, colonne vide, flux stock dolibarr → Shopify actif pour la boutique, licence valide HORS RÉSEAU, boutique non en attente de détection), partagé par le
     * drainage de la file de stock et le recalage manuel. Jamais bloquant ; une exception n'arrête pas les suivantes.
     *
     * @param  object        $db             Connexion Dolibarr
     * @param  array         $stores         Boutiques (StoreService)
     * @param  int           $entity         Entité
     * @param  callable|null $apiFactory     Fabrique d'API par boutique (défaut `forStore()`)
     * @param  object|null   $policy         `SyncFlowPolicy` (défaut : celle de l'entité)
     * @param  callable|null $licenceChecker `function($store): array{allowed:bool}` (défaut `doli2shopStoreSyncAllowedOffline()`, aucun appel réseau)
     * @param  callable|null $shouldStop     `function(): bool` appelée avant chaque boutique (budget de temps)
     * @param  int|null      $maxPages       Plafond de pages de la lecture des emplacements
     * @return int Nombre de boutiques pour lesquelles la détection a été tentée
     * @since  2.6.3
     */
    public static function ensureLocationForStores($db, array $stores, int $entity, $apiFactory = null, $policy = null, $licenceChecker = null, $shouldStop = null, ?int $maxPages = null): int
    {
        $attempted = 0;
        foreach ($stores as $store) {
            if (!self::isSecondaryStore($store) || !empty($store->location_id)) {
                continue;
            }
            if (is_callable($shouldStop) && $shouldStop()) {
                break;
            }
            try {
                // Ordre : attente de détection d'abord (aucun appel, aucune lecture de licence ni de politique quand la boutique
                // est en attente), puis flux stock, puis licence HORS RÉSEAU.
                require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';
                if (doli2shopLocationDetectionBackoffState($db, (int) $store->rowid, $entity)['active']) {
                    continue;
                }
                if ($policy === null) {
                    require_once dirname(__FILE__) . '/syncflowpolicy.class.php';
                    $policy = new SyncFlowPolicy($db, $entity);
                }
                if (!$policy->isAllowed(SyncFlowPolicy::FLOW_STOCK, 'dolibarr_to_shopify', (int) $store->rowid)) {
                    continue;
                }
                if ($licenceChecker === null) {
                    // Hors réseau : le serveur de licences (10 s) n'est jamais interrogé par la boucle de détection.
                    $licenceChecker = 'doli2shopStoreSyncAllowedOffline';
                }
                $licence = call_user_func($licenceChecker, $store);
                if (empty($licence['allowed'])) {
                    continue;
                }
                $attempted++;
                $api = is_callable($apiFactory) ? $apiFactory($store) : self::forStore($db, $store, $entity);
                $api->ensureLocationForSecondaryStore($maxPages);
            } catch (\Throwable $e) {
                dol_syslog('ShopifyApi::ensureLocationForStores - detection impossible pour la boutique #' . (int) $store->rowid . ' (' . get_class($e) . ')', LOG_WARNING);
            }
        }
        return $attempted;
    }

    /**
     * Fabrique du `StoreService` utilisé par la détection d'emplacement (point d'extension des tests).
     *
     * @return object
     * @since  2.6.3
     */
    protected function createStoreServiceForLocationDetection()
    {
        require_once dirname(__FILE__) . '/storeservice.class.php';
        return new StoreService($this->db, $this->entity);
    }

    /**
     * Get safe config string for logging
     *
     * @return string Configuration details with masked sensitive fields
     */
    private function getSafeConfigString()
    {
        if (empty($this->config)) {
            return "Configuration not loaded";
        }

        // Pour l'affichage dans les logs uniquement
        $logConfig = clone $this->config;
        $logConfig->shopify_access_token = '....' . substr($this->config->shopify_access_token, -4);
        $logConfig->shopify_api_key = '....' . substr($this->config->shopify_api_key, -4);
        $logConfig->shopify_api_secret_key = '....' . substr($this->config->shopify_api_secret_key, -4);
        // Story 57-5 : masquage de dolibarr_api_key retiré — le champ n'existe plus dans la
        // configuration (mapping retiré de ConfigurationMigrator, 57-7 ayant rendu la clé API
        // Dolibarr self sans objet). $this->config->dolibarr_api_key n'est donc plus jamais défini.
        // FIX CRITIQUE (review 51-1) : shopify_refresh_token n'était PAS redacté — fuite du
        // refresh_token complet (secret 90j usage unique) à CHAQUE instanciation loguée en LOG_INFO.
        if (!empty($this->config->shopify_refresh_token)) {
            $logConfig->shopify_refresh_token = '....' . substr((string) $this->config->shopify_refresh_token, -4);
        }
        // Non sensible mais nettoyé par cohérence (pas de valeur à masquer, juste homogénéité du log)
        if (isset($this->config->shopify_token_expires_at)) {
            $logConfig->shopify_token_expires_at = (string) $this->config->shopify_token_expires_at;
        }

        return print_r($logConfig, true);
    }

    /**
     * Initialize GraphQL client with headers
     */
    private function initClient()
    {
        if (empty($this->config)) {
            dol_syslog("ShopifyApi::initClient - No configuration loaded", LOG_WARNING);
            return false;
        }

        // Validate required configuration fields
        if (empty($this->config->shopify_store_hostname)) {
            $this->error = "Shopify store hostname is not configured";
            $this->errors[] = $this->error;
            $this->log("Error: " . $this->error, LOG_ERR);
            return false;
        }

        if (empty($this->config->shopify_access_token)) {
            $this->error = "Shopify access token is not configured";
            $this->errors[] = $this->error;
            $this->log("Error: " . $this->error, LOG_ERR);
            return false;
        }

        $this->client = new Client([
            'base_uri' =>  'https://' . $this->config->shopify_store_hostname . '/admin/api/' . $this->apiVersion . '/',
            'headers' =>  [
                'X-Shopify-Access-Token' =>  $this->config->shopify_access_token,
                'Content-Type' =>  'application/json',
                'Accept' =>  'application/json'
            ],
            'http_errors' =>  false,
            'allow_redirects' =>  true,
            'verify' =>  true,
            'timeout' =>  30
        ]);
    }


    /**
     * Execute a GraphQL query
     *
     * @param array $data Query data with query and variables
     * @return object Response object
     * @throws Exception If there's a network error
     */
    /**
     * Relève les erreurs métier renvoyées par Shopify dans une réponse GraphQL.
     *
     * ## Pourquoi cette méthode existe
     *
     * Shopify signale les refus métier dans `userErrors` (ou `mediaUserErrors`), **pas** dans le
     * code HTTP ni dans `errors` : une mutation refusée répond **200 OK** avec un champ vide et
     * une explication en clair dans `userErrors`. Le module demandait ce champ dans 26 mutations
     * et ne le lisait que dans trois.
     *
     * Conséquence constatée en production le 19/09/2026, chez un client dont les photos ne
     * remontaient plus : `stagedUploadsCreate` refusait le nom de fichier
     * (« B000107161008/B000107161008.jpg: Invalid filename ») et renvoyait une URL VIDE. Le module,
     * qui ne lisait pas `userErrors`, téléversait alors vers cette URL vide et obtenait une erreur
     * cURL incompréhensible — après avoir **déjà supprimé** les images existantes côté Shopify.
     * Le produit restait donc sans aucune image, et le message qui disait exactement pourquoi
     * n'était lu par personne.
     *
     * ⚠️ Cette méthode ne fait pas échouer l'appel : elle **journalise**. Transformer un
     * `userErrors` en exception changerait le comportement de 26 mutations d'un coup, dont
     * certaines où un refus est un cas métier normal. Rendre visible d'abord ; décider ensuite,
     * mutation par mutation.
     *
     * @param  object|null $decoded Réponse Shopify décodée
     * @return array<int,string>    Messages relevés (vide si aucun)
     * @since  2.5.5
     */
    public function collectUserErrors($decoded)
    {
        $messages = [];

        if (!is_object($decoded) || !isset($decoded->data) || !is_object($decoded->data)) {
            return $messages;
        }

        // Shopify emploie les deux noms selon la mutation : `userErrors` partout, et
        // `mediaUserErrors` sur les mutations de médias produit.
        foreach (get_object_vars($decoded->data) as $mutationName => $payload) {
            if (!is_object($payload)) {
                continue;
            }
            foreach (['userErrors', 'mediaUserErrors'] as $errorField) {
                if (empty($payload->$errorField) || !is_array($payload->$errorField)) {
                    continue;
                }
                foreach ($payload->$errorField as $err) {
                    // ⚠️ Casts DÉFENSIFS. Cette méthode tourne désormais sur TOUTE réponse
                    // GraphQL ; un `field` ou un `message` que Shopify renverrait un jour sous
                    // forme d'objet provoquerait une `Error` fatale — que les `catch (Exception)`
                    // du module n'interceptent pas. Un relevé d'erreurs qui fait tomber l'appel
                    // qu'il observe serait pire que pas de relevé.
                    // (MEDIUM relevé par la revue 3 couches du 21/09.)
                    $field = '';
                    if (isset($err->field)) {
                        if (is_array($err->field)) {
                            $field = implode('.', array_map('strval', array_filter($err->field, 'is_scalar')));
                        } elseif (is_scalar($err->field)) {
                            $field = (string) $err->field;
                        }
                    }
                    $message = 'erreur sans message';
                    if (isset($err->message) && is_scalar($err->message)) {
                        $message = (string) $err->message;
                    }
                    $messages[] = $mutationName . ($field !== '' ? ' [' . $field . ']' : '') . ' : ' . $message;
                }
            }
        }

        return $messages;
    }

    /**
     * Journalise les erreurs métier d'une réponse, s'il y en a.
     *
     * @param  object|null $decoded Réponse Shopify décodée
     * @return void
     */
    private function logUserErrors($decoded)
    {
        foreach ($this->collectUserErrors($decoded) as $message) {
            $this->log('Shopify a REFUSE cette operation : ' . $message
                . ' — la reponse est 200 OK, mais le champ attendu est vide.', LOG_ERR);
        }
    }

    /**
     * Journal DEBUG : masque la requête (jeton de signature, paramètres) de `originalSource.url` dans un corps GraphQL rendu par print_r(), en
     * gardant l'hôte (story images-variantes-adoption-lots-anciens-par-contenu : « aucune URL de média loguée en entier »).
     *
     * @param string $dump Sortie de print_r() d'un corps de requête ou de réponse
     * @return string Même texte, `originalSource.url` réduite à schéma + hôte
     * @since 2.6.9
     */
    private static function redactOriginalSourceUrls(string $dump): string
    {
        $redacted = preg_replace(
            '~(\[originalSource\]\s*=>\s*(?:stdClass Object|Array)\s*\(\s*(?:\[[^\]]*\]\s*=>[^\n]*\n\s*)*?\[url\]\s*=>\s*(?:https?://)?[^/\s?#]*)[^\s]*~',
            '$1/[...]',
            $dump
        );
        return is_string($redacted) ? $redacted : $dump;
    }

    /**
     * Relit chez Shopify le numéro (`name`) de commandes données par identifiant, en UNE requête `nodes(ids:)` (lecture seule).
     *
     * Story liaisons-commandes-erronees-ancien-like (2.6.3) : sert à contrôler les liaisons de la table de synchronisation.
     * Une commande introuvable, supprimée ou hors des 60 jours sans le droit `read_all_orders` renvoie `null` (valeur `null`
     * dans `names`). Une erreur de lecture (exception, THROTTLED, erreur GraphQL globale, réponse sans `nodes`) est DISTINGUÉE
     * de ce `null` : `success = false`, aucun nom rendu.
     *
     * @param  string[] $shopifyOrderIds Identifiants numériques Shopify (1 à 50)
     * @return array{success:bool,names:array<string,?string>}
     * @since  2.6.3
     */
    public function fetchOrderNamesByIds(array $shopifyOrderIds): array
    {
        $failure = array('success' => false, 'names' => array());
        $ids = array_values(array_map('strval', $shopifyOrderIds));
        if (empty($ids) || count($ids) > 50) {
            return $failure;
        }
        $gids = array();
        foreach ($ids as $id) {
            if (!preg_match('/^[1-9][0-9]{0,19}$/', $id)) {
                return $failure;
            }
            $gids[] = 'gid://shopify/Order/' . $id;
        }
        $query = 'query orderNames($ids: [ID!]!) { nodes(ids: $ids) { ... on Order { id name } } }';
        try {
            $response = $this->executeGraphQL(array('query' => $query, 'variables' => array('ids' => $gids)));
        } catch (\Throwable $e) {
            $this->log('ShopifyApi::fetchOrderNamesByIds - read error: ' . get_class($e), LOG_WARNING);
            return $failure;
        }
        if (!is_object($response)) {
            return $failure;
        }
        if (!empty($response->errors)) {
            // Seules les erreurs d'accès à UN nœud (chemin `nodes`, code ACCESS_DENIED / NOT_FOUND) valent « inaccessible ».
            if (!is_array($response->errors)) {
                return $failure;
            }
            foreach ($response->errors as $error) {
                $path = (is_object($error) && isset($error->path) && is_array($error->path)) ? $error->path : array();
                $code = (is_object($error) && isset($error->extensions->code)) ? (string) $error->extensions->code : '';
                if (!(isset($path[0]) && $path[0] === 'nodes' && in_array($code, array('ACCESS_DENIED', 'NOT_FOUND'), true))) {
                    $this->log('ShopifyApi::fetchOrderNamesByIds - GraphQL error, batch stopped', LOG_WARNING);
                    return $failure;
                }
            }
        }
        $nodes = (isset($response->data->nodes) && is_array($response->data->nodes)) ? $response->data->nodes : null;
        if ($nodes === null || count($nodes) !== count($ids)) {
            return $failure;
        }
        $names = array();
        foreach ($ids as $position => $id) {
            $node = $nodes[$position];
            $names[$id] = (is_object($node) && isset($node->name) && is_string($node->name) && $node->name !== '') ? $node->name : null;
        }
        return array('success' => true, 'names' => $names);
    }

    public function executeGraphQL($data)
    {
        // Validate configuration before making any API call
        if (empty($this->config) || empty($this->config->shopify_store_hostname)) {
            $error = "Shopify API configuration missing: No store hostname configured";
            $this->log("Error: " . $error, LOG_ERR);
            throw new Exception($error);
        }

        if (empty($this->client)) {
            $error = "Shopify API client is not initialized. Check configuration.";
            $this->log("Error: " . $error, LOG_ERR);
            throw new Exception($error);
        }

        // Story 7.3 AC4 (FR33): Retry with exponential backoff on Shopify GraphQL throttle
        // Note: Shopify GraphQL returns HTTP 200 with errors[].message="Throttled" (NOT HTTP 429)
        // Note: http_errors=false on Guzzle client means GuzzleException only fires on network errors
        $maxRetries = 3;

        // Story 51-1 (T5, AC8) : au plus UNE tentative de refresh+retry sur 401 par appel
        // executeGraphQL(), quel que soit l'état du budget de retry throttle ci-dessus.
        $hasRetriedAfter401 = false;

        for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
            try {
                $options = array();
                $options[RequestOptions::JSON] = $data;

                if ($attempt === 0) {
                    $this->log("GraphQL Query: " . self::redactOriginalSourceUrls(print_r($data, true)), LOG_DEBUG);
                }

                $response = $this->client->request(
                    'POST',
                    'graphql.json',
                    $options
                );

                $statusCode = $response->getStatusCode();
                $this->log("Shopify API response status: " . $statusCode, LOG_DEBUG);
                $body = $response->getBody()->getContents();
                $decoded = json_decode($body, false);
                // 2.6.3 : point unique d'entrée des lectures Shopify. Une base qui ne stocke pas les 4 octets refuserait
                // l'écriture (errno 1366) : on les retire des données décodées (D1/D2).
                if (($decoded !== null) && preg_match('/[\xF0-\xF4]|\\\\u[dD][89abAB]/', $body) && !doli2shopDbStoresSupplementaryChars($this->db ?? null)) {
                    $decoded = doli2shopStripSupplementaryChars($decoded);
                    doli2shopWarnSupplementaryCharsStripped($this->db ?? null);
                }

                $this->log("Shopify API response body: " . self::redactOriginalSourceUrls(print_r($decoded, true)), LOG_DEBUG);

                // Story 51-1 (T5, AC8/AC9) : détection HTTP 401 (token invalide/expiré — race
                // condition, refresh manqué, ou 401 pur car token non expirable révoqué côté Shopify).
                if ($statusCode === 401) {
                    if (!$hasRetriedAfter401) {
                        $hasRetriedAfter401 = true;
                        $this->log("Shopify API 401 détecté — refresh forcé + retry unique", LOG_WARNING);
                        try {
                            // forceRefresh=true : bypass le check "proche de l'expiration", le 401
                            // EST la preuve que le token est mort. No-op silencieux si pas de
                            // refresh_token connu (AC3 — install non migrée).
                            $this->ensureFreshToken(true);
                        } catch (\Throwable $e) {
                            $this->log("ensureFreshToken(force) a échoué pendant la gestion 401: " . $e->getMessage(), LOG_ERR);
                        }
                        // Compenser l'auto-incrément du for : le retry 401 ne doit JAMAIS consommer
                        // le budget de retry throttle (sinon un 401 sur le dernier attempt throttle
                        // sortirait de la boucle sans jamais atteindre la branche "définitif" ci-dessous).
                        $attempt--;
                        continue;
                    }

                    // Retry déjà tenté et échoué de nouveau (401 persistant) : ne PAS boucler
                    // indéfiniment (AC8) — signaler "reconnexion requise" (AC9, jamais de
                    // désactivation automatique de la boutique par défaut) et renvoyer la
                    // réponse telle quelle à l'appelant (comportement historique : pas d'exception).
                    if ($this->lastRefreshOutcome === 'lock_held' && $this->adoptTokenRefreshedByLockHolder()) {
                        // Le détenteur du verrou a rafraîchi entre-temps : le 401 vient de l'ancien jeton.
                        $this->log("ShopifyApi::executeGraphQL - 401 persistant mais jeton rafraîchi par un autre process (verrou détenu), pas de reconnexion requise", LOG_WARNING);
                    } elseif ($this->lastRefreshOutcome === 'transient') {
                        // Le refresh a échoué de façon transitoire (réseau, 5xx, 429) : le 401 vient
                        // du jeton expiré rejoué, pas d'un rejet du refresh_token — pas de drapeau.
                        $this->log("ShopifyApi::executeGraphQL - 401 persistant après un refresh en échec transitoire — pas de reconnexion requise, nouvel essai au prochain appel", LOG_WARNING);
                    } else {
                        $this->log("Shopify API 401 persistant après refresh+retry — reconnexion requise", LOG_ERR);
                        $this->markReconnectRequired();
                    }
                    $this->logUserErrors($decoded);
                    return $decoded;
                }

                // Story 7.3 AC4: Detect Shopify GraphQL throttle (HTTP 200 + errors[].message="Throttled")
                if (isset($decoded->errors) && is_array($decoded->errors)) {
                    foreach ($decoded->errors as $gqlError) {
                        if (isset($gqlError->message) && stripos($gqlError->message, 'Throttled') !== false) {
                            // 2.7.0 (review R1) : un THROTTLED ne laisse jamais une valeur « haute » périmée : débit annoncé par la réponse, sinon 0.
                            $this->lastThrottleAvailable = isset($decoded->extensions->cost->throttleStatus->currentlyAvailable)
                                ? (int) $decoded->extensions->cost->throttleStatus->currentlyAvailable : 0;
                            if ($attempt < $maxRetries) {
                                $waitSeconds = (int) pow(2, $attempt); // 1s, 2s, 4s
                                $this->log("Shopify GraphQL throttled, retry " . ($attempt + 1) . "/" . $maxRetries . " after " . $waitSeconds . "s", LOG_WARNING);
                                sleep($waitSeconds);
                                continue 2; // restart the for loop
                            }
                            $this->log("Shopify GraphQL throttled after " . $maxRetries . " retries, returning last response", LOG_ERR);
                        }
                    }
                } elseif (isset($decoded->errors) && is_string($decoded->errors) && $decoded->errors !== '') {
                    // (CORRECTION VALIDATE P4) Shopify renvoie parfois `errors` en STRING top-level
                    // (pas seulement en tableau) — format également observé empiriquement chez
                    // Shopify. Le check is_array() ci-dessus l'ignorerait silencieusement. On ne
                    // logge que le message (pas de secret dedans), sans changer le comportement
                    // de retour (la détection 401 ci-dessus reste basée sur le statut HTTP, pas
                    // sur ce champ).
                    $this->log("Shopify API returned string-form error: " . $decoded->errors, LOG_WARNING);
                }

                // Story 7.3 AC4: Proactive sleep when bucket is running low (non-throttled responses)
                if (isset($decoded->extensions->cost->throttleStatus->currentlyAvailable)) {
                    $available = (int) $decoded->extensions->cost->throttleStatus->currentlyAvailable;
                    $this->lastThrottleAvailable = $available;
                    if ($available < 100) {
                        $sleepMs = (int) ((100 - $available) * 10);
                        $sleepMs = min($sleepMs, 2000); // Cap at 2 seconds
                        $this->log("GraphQL throttle: " . $available . " points remaining, sleeping " . $sleepMs . "ms", LOG_WARNING);
                        usleep($sleepMs * 1000);
                        // 2.7.0 (review R1) : la valeur mémorisée est rafraîchie APRÈS la pause (restauration du seau au rythme de base de 50 points/s),
                        // sinon la garde de détachement (< 100 points) lirait une valeur antérieure à l'attente.
                        $this->lastThrottleAvailable = $available + (int) floor(($sleepMs / 1000) * self::THROTTLE_RESTORE_POINTS_PER_SECOND);
                    }
                }

                $this->logUserErrors($decoded);
                return $decoded;
            } catch (GuzzleException $e) {
                // Network-level errors only (timeout, DNS failure, connection refused)
                // HTTP errors (4xx, 5xx) do NOT trigger this because http_errors=false on the client
                $this->log("Shopify API network error: " . $e->getMessage(), LOG_ERR);

                if ($attempt < $maxRetries) {
                    $waitSeconds = (int) pow(2, $attempt); // 1s, 2s, 4s
                    $this->log("Network error, retry " . ($attempt + 1) . "/" . $maxRetries . " after " . $waitSeconds . "s", LOG_WARNING);
                    sleep($waitSeconds);
                    continue;
                }

                throw new Exception("GraphQL API error: " . $e->getMessage());
            }
        }

        // Should not reach here, but safety fallback
        throw new Exception("GraphQL API error: Max retries exceeded");
    }

    /**
     * Vérifie qu'une réponse GraphQL Shopify (celle renvoyée par executeGraphQL(), TELLE QUELLE)
     * est exploitable ET qu'elle porte bien la valeur attendue au chemin donné sous `data`.
     *
     * Story 62-6 (AC1/AC2/AC3, F1 — jeton Shopify révoqué => faux succès) : extraction du signal
     * déjà répété 3 fois avant cette fonction — `ShopifyOrderManager::fetchHistoricalOrdersBatch()`
     * (Story 63-18), `ShopifyApi::deleteProduct()` (Story 58-5),
     * `ShopifyProductImporter::getProductsBatch()`/`getProductFromShopify()`. `executeGraphQL()`
     * ne lève JAMAIS d'exception sur un 401 persistant (après refresh+retry) ni sur une erreur
     * GraphQL de premier niveau : elle renvoie la réponse Shopify décodée telle quelle (`errors`
     * présent — tableau OU chaîne, format également observé empiriquement chez Shopify, cf.
     * `:1543-1551` — et/ou `data` absent).
     *
     * Le signal générique seul (`!isset($response->data) || isset($response->errors)`, modèle
     * 63-18) traite un `data` présent mais dont le sous-chemin attendu est absent comme un SUCCÈS
     * à valeur vide — c'est le comportement VOULU par 63-18 (`data->orders` absent = plage de
     * commandes épuisée, pas une erreur) mais l'INVERSE de ce qu'exige un comptage
     * (`data->productsCount` absent = schéma Shopify cassé, jamais un total à 0 déguisé en
     * succès — gap trouvé par le Validate du 2026-09-23). D'où le paramètre `$path`, sur le
     * modèle `deleteProduct()`/58-5, qui vérifie `!isset($response->data->productDelete)` — un
     * chemin SPÉCIFIQUE, pas la seule présence générique de `data`.
     *
     * @param mixed $response Réponse décodée de ShopifyApi::executeGraphQL() — stdClass attendu
     *                         (json_decode($body, false)) ; un tableau associatif est également
     *                         accepté (defensive code historique des deux endpoints get_count).
     * @param array $path Chemin des clés à lire sous `data`, ex. ['productsCount', 'count'].
     *                     Un chemin vide se limite au signal générique (présence de `data`, pas
     *                     d'`errors`) — à ne PAS utiliser pour un comptage (cf. ci-dessus).
     * @return array{success: bool, value: mixed} `success` false si la réponse est inexploitable
     *              (pas de `data`, `errors` présent et non vide — tableau ou chaîne — ou chemin
     *              absent/valeur null à un maillon quelconque du chemin).
     * @since 2.6.0
     */
    public static function extractGraphQLDataPath($response, array $path)
    {
        $failure = ['success' => false, 'value' => null];

        if ($response === null) {
            return $failure;
        }

        $isArrayResponse = is_array($response);

        if (!$isArrayResponse && !is_object($response)) {
            return $failure;
        }

        $data = $isArrayResponse ? ($response['data'] ?? null) : ($response->data ?? null);
        $errors = $isArrayResponse ? ($response['errors'] ?? null) : ($response->errors ?? null);

        // (CORRECTION VALIDATE 2026-09-23 / AC1) : `errors` en chaîne non vide compte aussi
        // comme un échec — ne jamais se limiter à is_array($errors) (cf. :1543-1551 ci-dessus).
        if ($data === null || !empty($errors)) {
            return $failure;
        }

        $cursor = $data;
        foreach ($path as $key) {
            if (is_array($cursor)) {
                if (!isset($cursor[$key])) {
                    return $failure;
                }
                $cursor = $cursor[$key];
            } elseif (is_object($cursor)) {
                if (!isset($cursor->$key)) {
                    return $failure;
                }
                $cursor = $cursor->$key;
            } else {
                return $failure;
            }
        }

        return ['success' => true, 'value' => $cursor];
    }

    /**
     * Exécute le comptage produits Shopify (`get_count`) et retourne un tableau JSON-ready +
     * code HTTP, prêt à `http_response_code()`/`echo json_encode()` par l'appelant.
     *
     * Story 62-6, CRITICAL (review 3 couches 2026-09-23) : avant ce correctif, la logique
     * (appel `executeGraphQL()` + lecture de `extractGraphQLDataPath()` + calcul de `$total` +
     * `throw` sur échec) vivait DUPLIQUÉE dans les 2 fichiers ajax, et le seul test de câblage
     * existant (`AjaxGetCountGraphQLFailureGuardTest`) prouvait par lecture de source que les
     * fichiers APPELAIENT `extractGraphQLDataPath()`, jamais qu'ils UTILISAIENT réellement son
     * retour — une mutation locale à un fichier ajax (`$total = isset(...) ? ... : 0` en
     * ignorant `$countSignal`, ou un `throw` remplacé par `$total = 0;`) survivait donc en
     * silence. En centralisant TOUTE la logique ici, dans une fonction pure testée à
     * l'EXÉCUTION avec un double de `$shopifyApi` (n'importe quel objet exposant
     * `executeGraphQL($data)`), ces mutations ne peuvent plus se nicher que dans CE point
     * unique, couvert par `ShopifyApiGraphQLDataPathTest`/`AjaxGetCountGraphQLFailureGuardTest`.
     * Les 2 fichiers ajax n'ont plus qu'à appeler cette fonction et échoer son retour tel quel.
     *
     * @param object $shopifyApi Objet exposant executeGraphQL($data) — ShopifyApi réel ou double
     *                            de test (voir `AjaxGetCountGraphQLFailureGuardTest`).
     * @param string $logPrefix  Préfixe de contexte pour `dol_syslog()` (nom du fichier ajax
     *                            appelant + action), ex. `'wizard_sync.php (get_count)'`.
     * @return array{httpCode:int, body:array<string,mixed>}
     * @since 2.6.0
     */
    public static function buildProductsCountAjaxResponse($shopifyApi, $logPrefix)
    {
        try {
            $countQuery = array('query' => '{ productsCount { count } }');
            $countResult = $shopifyApi->executeGraphQL($countQuery);

            $countSignal = self::extractGraphQLDataPath($countResult, array('productsCount', 'count'));
            if (!$countSignal['success']) {
                throw new Exception('Shopify GraphQL response unusable while counting products: ' . json_encode($countResult));
            }

            return array(
                'httpCode' => 200,
                'body' => array(
                    'success' => true,
                    'total' => (int) $countSignal['value'],
                ),
            );
        } catch (Exception $e) {
            return self::buildProductsCountAjaxFailure($logPrefix, $e);
        }
    }

    /**
     * Formate une réponse ajax d'échec uniforme pour `get_count` : message générique côté client,
     * détail complet (classe, message, fichier:ligne) en `dol_syslog(..., LOG_ERR)` — jamais perdu,
     * jamais exposé au client. Pattern déjà en place dans `ajax/sync_products_batch.php` depuis la
     * Story 63-19/LOW 10 ; centralisé ici (Story 62-6, MEDIUM review 3 couches) pour que
     * `ajax/wizard_sync.php` cesse de renvoyer `$e->getMessage()` brut au client — lequel, depuis
     * ce correctif, contient le `json_encode()` intégral de la réponse Shopify.
     *
     * Public (pas seulement appelée par `buildProductsCountAjaxResponse()` ci-dessus) : les 2
     * fichiers ajax l'utilisent aussi directement pour uniformiser l'échec de construction de
     * `ShopifyApi`/`ShopifyApi::forStore()` (avant même le premier appel GraphQL).
     *
     * @param string    $logPrefix Préfixe de contexte pour `dol_syslog()`.
     * @param Exception $e         Exception capturée.
     * @return array{httpCode:int, body:array<string,mixed>}
     * @since 2.6.0
     */
    public static function buildProductsCountAjaxFailure($logPrefix, Exception $e)
    {
        dol_syslog(
            $logPrefix . ': ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine(),
            LOG_ERR
        );

        return array(
            'httpCode' => 500,
            'body' => array(
                'success' => false,
                'message' => 'An internal error occurred while counting products. See server logs for details.',
            ),
        );
    }

    /**
     * Execute productSet mutation to create or update a product
     *
     * Hotfix 2.6.10 : la réponse porte les 100 premières variantes (`variants(first: 100)`) AVEC `pageInfo` ; au-delà, l'appelant
     * lit la suite par completeProductSetVariants() (pagination par curseur). Coût GraphQL demandé : 10 (mutation) + variantes
     * 100 x (1 + inventoryItem 1) + 2 + collections 10 x 1 + 2 = 230 points selon le calculateur de test (plafond Shopify : 1 000).
     * 2.6.15 : `price` (scalaire, 0 point) lu APRÈS l'envoi, pour signaler les articles sans prix dans Dolibarr (ImportProducts::reportPricesNotSent()).
     *
     * @param array $productData Product data for mutation
     * @param bool $synchronous Whether to execute synchronously or asynchronously
     * @return object Response from Shopify
     */
    public function productSet($productData, $synchronous = true)
    {
        $query = 'mutation productSet($input: ProductSetInput!, $synchronous: Boolean!) {
            productSet(input: $input, synchronous: $synchronous) {
                product {
                    id
                    title
                    handle
                    options {
                        name
                        values
                    }
                    variants(first: 100) {
                        nodes {
                            id
                            sku
                            price
                            inventoryItem {
                                id
                                tracked
                                requiresShipping
                                harmonizedSystemCode
                                countryCodeOfOrigin
                            }
                            inventoryPolicy
                        }
                        pageInfo {
                            hasNextPage
                            endCursor
                        }
                    }
                    collections(first: 10) {
                        nodes {
                            id
                            title
                            handle
                            legacyResourceId
                        }
                    }
                }
                productSetOperation {
                    id
                    status
                }
                userErrors {
                    field
                    message
                }
            }
        }';

        $variables = [
            'input' =>  $productData,
            'synchronous' =>  $synchronous
        ];

        return $this->executeGraphQL(['query' => $query, 'variables' => $variables]);
    }

    /**
     * Limite Shopify de variantes par produit (« By default, stores have a limit of 2048 product variants for each product »).
     * Au-delà, le module refuse l'envoi avec une erreur claire (jamais de troncature silencieuse). Hotfix 2.6.10.
     */
    const SHOPIFY_MAX_VARIANTS_PER_PRODUCT = 2048;

    /**
     * Taille des lots d'écriture de variantes/stock : Shopify borne les tableaux en entrée à 250 éléments
     * (« Input arguments that accept an array have a maximum size of 250 ») ; 100 = valeur sûre. Hotfix 2.6.10.
     */
    const VARIANT_WRITE_BATCH_SIZE = 100;

    /** Taille d'une page de lecture de variantes (coût d'une page : voir chaque méthode). Hotfix 2.6.10. */
    const VARIANTS_PAGE_SIZE = 100;

    /** Plafond de pages de lecture de variantes : 25 x 100 = 2 500 > 2 048 ; au-delà la lecture est déclarée incomplète. */
    const VARIANTS_READ_MAX_PAGES = 25;

    /**
     * Update inventory and other variant-specific fields using productVariantsBulkUpdate
     *
     * Hotfix 2.6.10 : la liste est découpée en lots de VARIANT_WRITE_BATCH_SIZE (100) ; un produit de 120 variantes partait
     * en UN appel de 120 éléments, refusé en bloc au-delà de 250 (stock et champs de TOUTES les variantes non poussés).
     * La première réponse en erreur (`errors` GraphQL ou `userErrors`) est rendue telle quelle et ARRÊTE la série : l'appelant
     * rejoue la liste entière (mutation idempotente : mêmes valeurs cibles). Succès : la dernière réponse, avec les
     * `productVariants` de tous les lots cumulés.
     *
     * @param string $productId Shopify product ID
     * @param array $variants Variant data for update
     * @return object Response from Shopify
     */
    public function productVariantsBulkUpdate($productId, $variants)
    {
        $variants = array_values((array) $variants);
        if (count($variants) <= self::VARIANT_WRITE_BATCH_SIZE) {
            return $this->productVariantsBulkUpdateBatch($productId, $variants);
        }

        $chunks = array_chunk($variants, self::VARIANT_WRITE_BATCH_SIZE);
        $this->log('ShopifyApi::productVariantsBulkUpdate - ' . count($variants) . ' variante(s) découpée(s) en ' . count($chunks)
            . ' lot(s) de ' . self::VARIANT_WRITE_BATCH_SIZE . ' pour le produit ' . $productId, LOG_INFO);
        $allProductVariants = [];
        $response = null;
        foreach ($chunks as $chunkIndex => $chunk) {
            $response = $this->productVariantsBulkUpdateBatch($productId, $chunk);
            $hasTopLevelError = !is_object($response) || isset($response->errors);
            $hasUserErrors = is_object($response) && isset($response->data->productVariantsBulkUpdate)
                && !empty($response->data->productVariantsBulkUpdate->userErrors);
            if (!$hasTopLevelError && !$hasUserErrors && !isset($response->data->productVariantsBulkUpdate)) {
                // R1-L6 : réponse sans `data.productVariantsBulkUpdate` (ni `errors`, ni `userErrors`) : jamais comptée comme un succès de
                // lot — l'appelant ne lit que `errors` et `userErrors`, on lui rend donc une erreur de premier niveau explicite.
                $this->log('ShopifyApi::productVariantsBulkUpdate - lot ' . ($chunkIndex + 1) . '/' . count($chunks)
                    . ' sans données de mutation pour le produit ' . $productId . ' : traité comme un échec de lot, série arrêtée', LOG_ERR);
                return (object) array('errors' => array((object) array('message' => 'Réponse productVariantsBulkUpdate sans données (lot '
                    . ($chunkIndex + 1) . '/' . count($chunks) . ')')));
            }
            if ($hasTopLevelError || $hasUserErrors) {
                $this->log('ShopifyApi::productVariantsBulkUpdate - lot ' . ($chunkIndex + 1) . '/' . count($chunks)
                    . ' en erreur pour le produit ' . $productId . ' : série arrêtée, la liste entière sera rejouée par l\'appelant', LOG_WARNING);
                return $response;
            }
            if (isset($response->data->productVariantsBulkUpdate->productVariants) && is_array($response->data->productVariantsBulkUpdate->productVariants)) {
                $allProductVariants = array_merge($allProductVariants, $response->data->productVariantsBulkUpdate->productVariants);
            }
        }
        if (is_object($response) && isset($response->data->productVariantsBulkUpdate) && is_object($response->data->productVariantsBulkUpdate)) {
            $response->data->productVariantsBulkUpdate->productVariants = $allProductVariants;
        }

        return $response;
    }

    /**
     * Un lot (au plus VARIANT_WRITE_BATCH_SIZE éléments) de productVariantsBulkUpdate. Coût : 17 points MESURÉS par le calculateur de
     * test (qui ne multiplie pas une liste sans `first`) ; ESTIMATION manuelle, non mesurée, du coût demandé réel (10 de mutation +
     * 100 variantes x 4 de retour : variante, inventoryItem, measurement, weight) : environ 410 points, à confirmer par
     * `extensions.cost.requestedQueryCost` sur la boutique de test. Garantie testée : taille de lot <= 100 et 100 x 4 + 10 <= 1 000.
     *
     * @param string $productId Shopify product ID
     * @param array $variants Lot de variantes
     * @return object Response from Shopify
     */
    private function productVariantsBulkUpdateBatch($productId, $variants)
    {
        $query = 'mutation productVariantsBulkUpdate($productId: ID!, $variants: [ProductVariantsBulkInput!]!) {
            productVariantsBulkUpdate(productId: $productId, variants: $variants) {
                product {
                    id
                }
                productVariants {
                    id
                    sku
                    inventoryItem {
                        id
                        tracked
                        requiresShipping
                        harmonizedSystemCode
                        countryCodeOfOrigin
                        measurement {
                            weight {
                                value
                                unit
                            }
                        }
                    }
                }
                userErrors {
                    field
                    message
                }
            }
        }';

        $variables = [
            'productId' =>  'gid://shopify/Product/' . $productId,
            'variants' =>  $variants
        ];

        return $this->executeGraphQL(['query' => $query, 'variables' => $variables]);
    }

    /**
     * Update inventory quantities for multiple items
     *
     * Uses Shopify @idempotent directive (available since API 2026-01, mandatory in 2026-04)
     * to ensure stock mutations are safe to retry without creating duplicate movements.
     *
     * FIX v2.4.1 (hotfix prod) : AVANT, un seul item du lot sans `current_shopify_quantity`
     * faisait basculer TOUT le lot vers le fallback compare-and-swap
     * (inventorySetOnHandQuantities avec changeFromQuantity=0 pour les items non enrichis)
     * → échecs silencieux (le code appelant vérifiait de toute façon la mauvaise clé de
     * réponse, cf. `aggregateInventoryResults()`) → stocks Shopify jamais corrigés (négatifs).
     * DÉSORMAIS : le lot est scindé AVANT de choisir la mutation — les items AVEC
     * `current_shopify_quantity` partent en delta (inventoryAdjustQuantities, pas de
     * compare-and-swap requis), les items SANS `current_` mais AVEC `on_hand_shopify_quantity`
     * non null (0 compris) partent séparément en SET absolu (inventorySetOnHandQuantities,
     * `changeFromQuantity` = cette quantité on_hand exacte).
     *
     * Hotfix 2.6.2 (push-stock-temps-reel-compare-and-swap-quantite-inconnue) : un item sans AUCUNE
     * des deux références (absente ou null) est REFUSÉ ligne par ligne AVANT tout envoi, par une
     * `userError` synthétique « référence de stock inconnue » (jamais de `changeFromQuantity: 0`
     * inventé, qui affirmerait à Shopify un stock nul). Les autres lignes du lot partent. La référence
     * se résout en amont par `InventoryReferenceResolver::resolve()`.
     *
     * FIX v2.4.1 (review 50-11, CRITICAL) : AVANT, un échec du seul sous-lot fallback faisait
     * retourner une réponse agrégée qui, une fois transmise au retry de
     * ImportProducts::updateInventoryQuantities(), ne permettait pas de distinguer QUEL sous-lot
     * avait échoué → le retry renvoyait la totalité du lot d'origine (delta + fallback) à
     * inventorySetQuantities(), qui rejouait donc le sous-lot delta déjà appliqué avec succès
     * (mutation additive `inventoryAdjustQuantities` → delta compté 2×, stock Shopify faussé).
     * DÉSORMAIS : la réponse agrégée expose `failedFields` (sous-lots en échec, ex.
     * ['inventorySetOnHandQuantities']) et `retryableQuantities` (UNIQUEMENT les items des
     * sous-lots en échec) — le retry n'a plus qu'à consommer `retryableQuantities` au lieu de
     * rejouer l'intégralité de `$quantities`.
     *
     * @param array $quantities Array of inventory quantities
     * @return object Réponse agrégée normalisée (cf. aggregateInventoryResults()) : expose
     *                `errors` (top-level GraphQL, des 2 chemins), `data->inventoryAdjustQuantities`,
     *                `data->inventorySetOnHandQuantities`, `userErrors` (fusion des 2 chemins),
     *                `failedCount` (nombre d'items en échec, toutes causes confondues),
     *                `failedFields` (noms des sous-lots GraphQL en échec) et `retryableQuantities`
     *                (items des SEULS sous-lots en échec, à retourner tels quels à un retry)
     * @see https://shopify.dev/docs/api/usage/idempotent-requests
     */
    public function inventorySetQuantities($quantities)
    {
        // API 2026-04: inventorySetQuantities et inventorySetOnHandQuantities exigent
        // changeFromQuantity (compare-and-swap). On utilise inventoryAdjustQuantities
        // avec delta = target - current pour éviter cette contrainte quand on connaît
        // la quantité courante. Les items sans quantité courante connue partent en
        // fallback isolé (SET absolu) SI on_hand_shopify_quantity est connue ; sinon la ligne est
        // refusée avant envoi (hotfix 2.6.2 : plus de changeFromQuantity=0 inventé).
        $withCurrent = [];
        $withoutCurrent = [];
        $unknownReference = [];
        foreach ($quantities as $qty) {
            if (array_key_exists('current_shopify_quantity', $qty) && $qty['current_shopify_quantity'] !== null) {
                $withCurrent[] = $qty;
            } elseif (array_key_exists('on_hand_shopify_quantity', $qty) && $qty['on_hand_shopify_quantity'] !== null) {
                $withoutCurrent[] = $qty;
            } else {
                $unknownReference[] = $qty;
                $this->log('ShopifyApi::inventorySetQuantities - référence de stock inconnue pour '
                    . ($qty['inventory_item_id'] ?? '?') . ' : ligne refusée avant envoi (aucune mutation).', LOG_WARNING);
            }
        }

        $this->log("ShopifyApi::inventorySetQuantities - lot scindé : " . count($withCurrent)
            . " item(s) en delta (inventoryAdjustQuantities), " . count($withoutCurrent)
            . " item(s) en SET on_hand (inventorySetOnHandQuantities), " . count($unknownReference)
            . " item(s) refusé(s) (référence inconnue)", LOG_DEBUG);

        $deltaResponse = null;
        $fallbackResponse = null;

        if (!empty($withCurrent)) {
            $deltaResponse = $this->inventoryAdjustQuantitiesBatch($withCurrent);
        }
        if (!empty($withoutCurrent)) {
            $fallbackResponse = $this->inventorySetOnHandQuantitiesBatch($withoutCurrent);
        }

        return $this->aggregateInventoryResults($deltaResponse, $fallbackResponse, $withCurrent, $withoutCurrent, $unknownReference);
    }

    /**
     * Exécute la mutation inventoryAdjustQuantities (delta) pour un sous-lot d'items qui ont
     * TOUS une current_shopify_quantity connue. Extrait de inventorySetQuantities() (FIX v2.4.1)
     * pour permettre le scindage delta/fallback par sous-lot au lieu d'un choix global sur
     * l'ensemble du lot.
     *
     * @param array $quantities Sous-lot d'items avec current_shopify_quantity
     * @return object|null Réponse GraphQL brute, ou null si tous les deltas valaient 0
     * @since 2.4.1
     */
    private function inventoryAdjustQuantitiesBatch(array $quantities)
    {
        $idempotencyKey = self::generateUuidV4();
        $this->log("ShopifyApi::inventoryAdjustQuantitiesBatch - idempotencyKey: " . $idempotencyKey, LOG_DEBUG);

        $query = 'mutation inventoryAdjustQuantities($input: InventoryAdjustQuantitiesInput!, $idempotencyKey: String!) {
            inventoryAdjustQuantities(input: $input) @idempotent(key: $idempotencyKey) {
                inventoryAdjustmentGroup {
                    id
                    changes {
                        name
                        delta
                        quantityAfterChange
                    }
                }
                userErrors {
                    field
                    message
                }
            }
        }';

        $convertedQuantities = [];
        foreach ($quantities as $qty) {
            $targetQty = (int)($qty['available_adjustment'] ?? 0);
            $currentQty = (int)($qty['current_shopify_quantity'] ?? 0);
            $delta = $targetQty - $currentQty;

            if ($delta == 0) {
                $this->log("inventoryAdjustQuantitiesBatch - Skip delta=0 for " . ($qty['inventory_item_id'] ?? '?'), LOG_DEBUG);
                continue;
            }

            $convertedQuantities[] = [
                'inventoryItemId' => $qty['inventory_item_id'] ?? '',
                'locationId' => $qty['location_id'] ?? '',
                'delta' => $delta,
                // `changeFromQuantity` du chemin delta est compare a la quantite `available`
                // A LA LOCALISATION VISEE (cf. InventoryAdjustQuantitiesInput). `current_shopify_quantity`
                // vaut desormais cette valeur-la, resolue par
                // ImportProducts::fillInventoryReferenceQuantities() — et non plus
                // `ProductVariant.inventoryQuantity`, qui est un TOTAL toutes localisations et
                // faisait donc echouer toute boutique a plus d'un entrepot.
                'changeFromQuantity' => $currentQty
            ];
        }

        if (empty($convertedQuantities)) {
            $this->log("inventoryAdjustQuantitiesBatch - All deltas are 0, nothing to adjust", LOG_INFO);
            return (object)['data' => (object)['inventoryAdjustQuantities' => (object)['userErrors' => []]]];
        }

        $variables = [
            'input' => [
                'name' => 'available',
                'reason' => 'correction',
                'changes' => $convertedQuantities
            ],
            'idempotencyKey' => $idempotencyKey
        ];

        return $this->executeGraphQL(['query' => $query, 'variables' => $variables]);
    }

    /**
     * Exécute la mutation inventorySetOnHandQuantities (SET absolu, compare-and-swap) pour un
     * sous-lot d'items SANS current_shopify_quantity mais AVEC on_hand_shopify_quantity non null. Extrait de inventorySetQuantities()
     * (FIX v2.4.1) — isolé du sous-lot delta pour qu'un item fantôme ne fasse plus échouer les
     * items qui, eux, avaient une quantité courante fiable.
     *
     * @param array $quantities Sous-lot d'items portant tous on_hand_shopify_quantity (non null)
     * @return object Réponse GraphQL brute
     * @since 2.4.1
     */
    private function inventorySetOnHandQuantitiesBatch(array $quantities)
    {
        $idempotencyKey = self::generateUuidV4();
        $this->log("ShopifyApi::inventorySetOnHandQuantitiesBatch - idempotencyKey: " . $idempotencyKey, LOG_DEBUG);

        $query = 'mutation inventorySetOnHandQuantities($input: InventorySetOnHandQuantitiesInput!, $idempotencyKey: String!) {
            inventorySetOnHandQuantities(input: $input) @idempotent(key: $idempotencyKey) {
                inventoryAdjustmentGroup {
                    id
                    changes {
                        name
                        delta
                        quantityAfterChange
                    }
                }
                userErrors {
                    field
                    message
                }
            }
        }';

        $convertedQuantities = [];
        foreach ($quantities as $qty) {
            // Garde défensive (AC5) : jamais de repli sur 0, qui serait une vraie quantité.
            if (!is_array($qty) || !array_key_exists('on_hand_shopify_quantity', $qty) || $qty['on_hand_shopify_quantity'] === null) {
                throw new \InvalidArgumentException(
                    'ShopifyApi::inventorySetOnHandQuantitiesBatch - on_hand_shopify_quantity manquant pour '
                    . (is_array($qty) ? ($qty['inventory_item_id'] ?? '?') : '?')
                );
            }
            $convertedQuantities[] = [
                'inventoryItemId' => $qty['inventory_item_id'] ?? '',
                'locationId' => $qty['location_id'] ?? '',
                'quantity' => (int)($qty['available_adjustment'] ?? 0),
                // `changeFromQuantity` est compare a la quantite ON_HAND. On emploie donc la
                // valeur lue sur cette grandeur (InventoryReferenceResolver::resolve()), JAMAIS
                // `current_shopify_quantity`, qui porte la quantite `available`.
                //
                // Hotfix 2.6.2 : aucun repli. Une ligne sans on_hand connue n'arrive jamais ici
                // (refusee en amont par inventorySetQuantities()) ; 0 est une vraie valeur.
                'changeFromQuantity' => (int)$qty['on_hand_shopify_quantity']
            ];
        }

        $variables = [
            'input' => [
                'reason' => 'correction',
                'referenceDocumentUri' => 'doli2shop://stock-sync/' . date('Y-m-d'),
                'setQuantities' => $convertedQuantities
            ],
            'idempotencyKey' => $idempotencyKey
        ];

        return $this->executeGraphQL(['query' => $query, 'variables' => $variables]);
    }

    /**
     * Fusionne les réponses des chemins delta (inventoryAdjustQuantities) et fallback
     * (inventorySetOnHandQuantities) en une réponse normalisée exploitable par l'appelant.
     *
     * FIX v2.4.1 : avant ce fix, le code appelant (ImportProducts::updateInventoryQuantities())
     * vérifiait `$response->data->inventorySetQuantities->userErrors` — une clé qui n'a JAMAIS
     * existé (le nom du champ GraphQL retourné est celui de la mutation réellement exécutée,
     * `inventoryAdjustQuantities` OU `inventorySetOnHandQuantities`). Ce check était donc
     * TOUJOURS faux, et les userErrors de Shopify (ex: compare-and-swap mismatch) n'étaient
     * jamais détectées ni loggées : d'où les stocks divergents « corrigés en silence ».
     *
     * FIX v2.4.1 (review 50-11, CRITICAL) : reçoit désormais aussi les items d'origine de chaque
     * sous-lot (`$withCurrentItems` / `$withoutCurrentItems`) pour pouvoir exposer, en plus de
     * `errors`/`userErrors`/`failedCount`, QUEL(S) sous-lot(s) GraphQL ont échoué
     * (`failedFields`) et la liste des items à re-tenter (`retryableQuantities` — UNIQUEMENT
     * les items des sous-lots en échec, jamais ceux d'un sous-lot réussi).
     *
     * @param object|null $deltaResponse Réponse brute du chemin delta (ou null si non exécuté)
     * @param object|null $fallbackResponse Réponse brute du chemin fallback (ou null si non exécuté)
     * @param array $withCurrentItems Items d'origine envoyés au chemin delta (pour retryableQuantities)
     * @param array $withoutCurrentItems Items d'origine envoyés au chemin fallback (pour retryableQuantities)
     * @param array $unknownReferenceItems Items refusés avant envoi (aucune référence de stock) : une
     *                                     userError synthétique chacun, JAMAIS dans retryableQuantities
     * @return object Réponse agrégée : errors[], data->inventoryAdjustQuantities,
     *                data->inventorySetOnHandQuantities, userErrors[], failedCount,
     *                failedFields[], retryableQuantities[]
     * @since 2.4.1
     */
    private function aggregateInventoryResults($deltaResponse, $fallbackResponse, array $withCurrentItems = [], array $withoutCurrentItems = [], array $unknownReferenceItems = [])
    {
        $topErrors = [];
        $userErrors = [];
        $failedCount = 0;
        $failedFields = [];
        $retryableQuantities = [];

        $paths = [
            'inventoryAdjustQuantities' => ['response' => $deltaResponse, 'items' => $withCurrentItems],
            'inventorySetOnHandQuantities' => ['response' => $fallbackResponse, 'items' => $withoutCurrentItems],
        ];

        foreach ($paths as $field => $pathData) {
            $resp = $pathData['response'];
            if ($resp === null) {
                // Story 67-12 / re-review 66-1 (MEDIUM-2) : une réponse null N'EST PAS toujours « sous-lot non
                // exécuté ». Si des articles ont été envoyés (sous-lot non vide) et que la réponse est null,
                // c'est un corps illisible ou vide (passerelle 5xx, HTML) : l'ancien `continue` en faisait un
                // SUCCÈS SILENCIEUX (item marqué traité sans que rien n'ait été poussé). Échec TRANSITOIRE.
                if (!empty($pathData['items'])) {
                    $topErrors[] = (object) [
                        'message' => 'Réponse Shopify illisible ou vide pour ' . $field . ' (passerelle indisponible ?)',
                        'extensions' => (object) ['code' => 'SERVICE_UNAVAILABLE'],
                    ];
                    $failedFields[] = $field;
                    $retryableQuantities = array_merge($retryableQuantities, $pathData['items']);
                }
                continue;
            }
            $pathFailed = false;
            if (!empty($resp->errors)) {
                foreach ((array)$resp->errors as $err) {
                    $topErrors[] = $err;
                }
                $pathFailed = true;
            }
            if (isset($resp->data->$field->userErrors) && !empty($resp->data->$field->userErrors)) {
                foreach ($resp->data->$field->userErrors as $err) {
                    $userErrors[] = $err;
                    $failedCount++;
                }
                $pathFailed = true;
            }
            if ($pathFailed) {
                $failedFields[] = $field;
                $retryableQuantities = array_merge($retryableQuantities, $pathData['items']);
            }
        }

        // Hotfix 2.6.2 : refus ligne par ligne des items sans référence de stock. Message volontairement
        // ni transitoire (cf. isTransientFailureMessage) ni « changeFromQuantity » : persistant.
        if (!empty($unknownReferenceItems)) {
            foreach ($unknownReferenceItems as $unknownItem) {
                $userErrors[] = (object)[
                    'field' => ['setQuantities', 'inventoryItemId'],
                    'message' => 'référence de stock inconnue pour ' . ($unknownItem['inventory_item_id'] ?? '?')
                        . ' : ligne refusée avant envoi',
                    // Drapeau structurel : l'appelant distingue ce refus (définitif, jamais rejoué) des
                    // userErrors Shopify, sans reposer sur un motif textuel.
                    'refused' => true,
                ];
                $failedCount++;
            }
            $failedFields[] = 'referenceStockInconnue';
        }

        return (object)[
            'errors' => $topErrors,
            'data' => (object)[
                'inventoryAdjustQuantities' => $deltaResponse->data->inventoryAdjustQuantities ?? null,
                'inventorySetOnHandQuantities' => $fallbackResponse->data->inventorySetOnHandQuantities ?? null,
            ],
            'userErrors' => $userErrors,
            'failedCount' => $failedCount,
            'failedFields' => $failedFields,
            'retryableQuantities' => $retryableQuantities,
        ];
    }

    /**
     * Generate a RFC 4122 compliant UUID v4
     *
     * Compatible PHP 7.2.5+ (uses native random_bytes, no external dependency).
     * Used for Shopify @idempotent directive keys.
     *
     * @return string UUID v4 format: xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx
     * @since 2.2.0
     */
    private static function generateUuidV4()
    {
        $data = random_bytes(16);
        // Set version to 0100 (UUID v4)
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        // Set variant to 10xx (RFC 4122)
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * Enrich variant search result with matchType for type mismatch detection (Story 23.9)
     *
     * Determines if the Shopify product is 'simple' (1 variant "Default Title") or 'variant' (parent with real variants).
     *
     * @param object $variantNode Variant node from GraphQL response
     * @return object Enriched result with ->product, ->matchType, ->variantCount
     * @since 2.2.0
     */
    private function enrichVariantResultWithMatchType($variantNode)
    {
        // Conserver toutes les propriétés originales du variant node (id, sku, legacyResourceId)
        $result = clone $variantNode;

        $variantEdges = $variantNode->product->variants->edges ?? [];
        $variantCount = count($variantEdges);
        $isShopifySimple = ($variantCount <= 1 &&
            (!isset($variantEdges[0]) || ($variantEdges[0]->node->title ?? '') === 'Default Title'));

        $result->matchType = $isShopifySimple ? 'simple' : 'variant';
        $result->variantCount = $variantCount;

        $this->log("enrichVariantResultWithMatchType - matchType=" . $result->matchType
            . " variantCount=" . $variantCount . " for product " . ($variantNode->product->title ?? ''), LOG_DEBUG);

        return $result;
    }

    /**
     * Enrich a parent/title/handle search result with matchType = 'parent' (Story 23.9)
     *
     * @param object $productNode Node with ->product property
     * @return object Same node with ->matchType = 'parent' added
     * @since 2.2.0
     */
    private function enrichParentResultWithMatchType($productNode)
    {
        $productNode->matchType = 'parent';
        $productNode->variantCount = null; // Unknown for parent searches
        return $productNode;
    }

    /**
     * Delete a product from Shopify (v2.2.0 Story 23.9)
     *
     * Used for type mismatch resolution: when a Dolibarr parent needs to replace
     * a Shopify simple product, the simple is deleted first.
     *
     * @param string $shopifyProductId Shopify product legacy ID (numeric)
     * @return bool True if deletion succeeded, false on any error
     * @since 2.2.0
     */
    public function deleteProduct($shopifyProductId)
    {
        $this->log("deleteProduct - Deleting Shopify product: " . $shopifyProductId, LOG_WARNING);

        $query = 'mutation productDelete($input: ProductDeleteInput!) {
            productDelete(input: $input) {
                deletedProductId
                userErrors {
                    field
                    message
                }
            }
        }';

        $variables = [
            'input' => [
                'id' => 'gid://shopify/Product/' . $shopifyProductId
            ]
        ];

        try {
            $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

            // CRITICAL (Story 58-5, review) : executeGraphQL() ne lève JAMAIS sur une erreur
            // GraphQL de premier niveau ({"errors":[...]}, ex. scope révoqué, ID malformé, ou
            // throttle après épuisement des retries) — elle retourne le corps décodé tel quel.
            // Sans cette vérification explicite, isset($response->data->productDelete->userErrors)
            // vaut FALSE quand $response->data est absent/null, et le code tombait sur
            // "return true" : succès annoncé alors que RIEN n'a été fait côté Shopify.
            if (isset($response->errors) && !empty($response->errors)) {
                $errorsList = is_array($response->errors) ? $response->errors : [$response->errors];
                if ($this->isProductAlreadyGoneError($errorsList)) {
                    $this->log("deleteProduct - Produit déjà absent côté Shopify (traité comme succès idempotent): " . json_encode($response->errors), LOG_INFO);
                    return true;
                }
                $this->log("deleteProduct - GraphQL top-level error: " . json_encode($response->errors), LOG_ERR);
                return false;
            }

            // Réponse sans erreur top-level MAIS sans preuve de succès non plus (data absent/null) :
            // ne jamais conclure au succès par défaut (c'était le bug CRITICAL corrigé ici).
            if (!isset($response->data->productDelete)) {
                $this->log("deleteProduct - Réponse Shopify inexploitable (pas de data.productDelete): " . json_encode($response), LOG_ERR);
                return false;
            }

            if (isset($response->data->productDelete->userErrors)
                && !empty($response->data->productDelete->userErrors)) {
                $errors = $response->data->productDelete->userErrors;
                // MEDIUM (Story 58-5, review) : un produit déjà supprimé à la main côté Shopify est
                // un succès IDEMPOTENT — l'objectif (produit non vendable) est déjà atteint, il ne
                // doit pas échouer indéfiniment.
                if ($this->isProductAlreadyGoneError($errors)) {
                    $this->log("deleteProduct - Produit déjà absent côté Shopify (traité comme succès idempotent): " . json_encode($errors), LOG_INFO);
                    return true;
                }
                $this->log("deleteProduct - Failed: " . json_encode($errors), LOG_ERR);
                return false;
            }

            $this->log("deleteProduct - Success: deleted " . ($response->data->productDelete->deletedProductId ?? ''), LOG_WARNING);
            return true;
        } catch (Exception $e) {
            $this->log("deleteProduct - Exception: " . $e->getMessage(), LOG_ERR);
            return false;
        }
    }

    /**
     * Détecte si une liste d'erreurs GraphQL (userErrors ou erreurs top-level) signale que le
     * produit Shopify ciblé n'existe déjà plus — traité comme un SUCCÈS IDEMPOTENT par
     * archiveProduct()/deleteProduct() (MEDIUM, Story 58-5 review) : l'objectif (produit non
     * vendable/supprimé) est déjà atteint, un produit retiré à la main côté Shopify entre deux
     * cycles ne doit pas échouer indéfiniment et bloquer le pool de candidats.
     *
     * @param array $errors Liste d'erreurs (objets/tableaux avec ->message ou ['message'], ou chaînes)
     * @return bool
     * @since 2.5.0
     */
    private function isProductAlreadyGoneError($errors)
    {
        foreach ((array) $errors as $error) {
            if (is_object($error) && isset($error->message)) {
                $message = (string) $error->message;
            } elseif (is_array($error) && isset($error['message'])) {
                $message = (string) $error['message'];
            } elseif (is_string($error)) {
                $message = $error;
            } else {
                continue;
            }

            if ($message !== '' && stripos($message, 'does not exist') !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Archive a product on Shopify (Story 58-5, AC7) — sets status=ARCHIVED, nothing else.
     *
     * Utilisé par OffSaleProductsService pour traiter les produits déjà poussés qui sont hors
     * vente dans Dolibarr, quand le client choisit explicitement "archiver" plutôt que "laisser
     * en brouillon"/"supprimer".
     *
     * Mutation `productUpdate` MINIMALE (aucune n'existait déjà dans ce fichier, vérifié par
     * grep sur `mutation product`). Volontairement PAS `productSet()`/`prepareProductData()` :
     * ces méthodes recalculent tout le contenu du produit (titre, options, variantes...) et
     * écraseraient potentiellement des données non liées à l'archivage — l'archivage doit être
     * une opération ISOLÉE, statut uniquement.
     *
     * @param string $shopifyProductId Shopify product legacy ID (numeric, sans préfixe gid://)
     * @return bool True si l'archivage a réussi, false sur toute erreur
     * @since 2.5.0
     */
    public function archiveProduct($shopifyProductId)
    {
        $this->log("archiveProduct - Archiving Shopify product: " . $shopifyProductId, LOG_WARNING);

        $query = 'mutation productUpdate($input: ProductInput!) {
            productUpdate(input: $input) {
                product {
                    id
                    status
                }
                userErrors {
                    field
                    message
                }
            }
        }';

        $variables = [
            'input' => [
                'id' => 'gid://shopify/Product/' . $shopifyProductId,
                'status' => 'ARCHIVED'
            ]
        ];

        try {
            $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

            // CRITICAL (Story 58-5, review) : executeGraphQL() ne lève JAMAIS sur une erreur
            // GraphQL de premier niveau ({"errors":[...]}, ex. scope révoqué, ID malformé, ou
            // throttle après épuisement des retries) — elle retourne le corps décodé tel quel.
            // Sans cette vérification explicite, isset($response->data->productUpdate->userErrors)
            // vaut FALSE quand $response->data est absent/null, et le code tombait sur
            // "return true" : succès annoncé alors que le produit restait ACTIF et achetable.
            if (isset($response->errors) && !empty($response->errors)) {
                $errorsList = is_array($response->errors) ? $response->errors : [$response->errors];
                if ($this->isProductAlreadyGoneError($errorsList)) {
                    $this->log("archiveProduct - Produit déjà absent côté Shopify (traité comme succès idempotent): " . json_encode($response->errors), LOG_INFO);
                    return true;
                }
                $this->log("archiveProduct - GraphQL top-level error: " . json_encode($response->errors), LOG_ERR);
                return false;
            }

            // Réponse sans erreur top-level MAIS sans preuve de succès non plus (data absent/null) :
            // ne jamais conclure au succès par défaut (c'était le bug CRITICAL corrigé ici).
            if (!isset($response->data->productUpdate)) {
                $this->log("archiveProduct - Réponse Shopify inexploitable (pas de data.productUpdate): " . json_encode($response), LOG_ERR);
                return false;
            }

            if (isset($response->data->productUpdate->userErrors)
                && !empty($response->data->productUpdate->userErrors)) {
                $errors = $response->data->productUpdate->userErrors;
                // MEDIUM (Story 58-5, review) : un produit déjà supprimé à la main côté Shopify est
                // un succès IDEMPOTENT — l'objectif (produit non vendable) est déjà atteint.
                if ($this->isProductAlreadyGoneError($errors)) {
                    $this->log("archiveProduct - Produit déjà absent côté Shopify (traité comme succès idempotent): " . json_encode($errors), LOG_INFO);
                    return true;
                }
                $this->log("archiveProduct - Failed: " . json_encode($errors), LOG_ERR);
                return false;
            }

            $this->log("archiveProduct - Success: archived " . $shopifyProductId, LOG_WARNING);
            return true;
        } catch (Exception $e) {
            $this->log("archiveProduct - Exception: " . $e->getMessage(), LOG_ERR);
            return false;
        }
    }

    /**
     * Find product by SKU in Shopify
     *
     * @param string $sku Product SKU (parent ref for parent products, variant SKU otherwise)
     * @param bool $isVariantParent Whether this is a parent product with variants
     * @param array $variantSkus (v2.2.2) For parent products, list of exact child variant SKUs (Dolibarr refs)
     *                           to enable Strategy P0: direct search via known variant SKUs.
     *                           Prevents duplicates after mapping purge when parent ref differs from variant SKUs.
     * @return object|null Product data if found
     */
    public function findProductBySku($sku, $isVariantParent = false, $variantSkus = [])
    {
        // FIX: Issue v2.0.23 Session 10 - CRITICAL: Parent products in Shopify don't have SKU, only variants do!
        $this->log("Starting findProductBySku for SKU: " . $sku . ", isVariantParent: " . ($isVariantParent ? 'true' : 'false') . ", variantSkus count: " . count($variantSkus), LOG_INFO);

        if ($isVariantParent) {
            // For parent products: Search via VARIANTS (most reliable) since Shopify parent products don't have SKU
            $this->log("PARENT PRODUCT SEARCH: Shopify parent products don't have SKU, searching via variants (most reliable)", LOG_INFO);

            // v2.2.2 Strategy P0: BEST PRIORITY - Search parent through KNOWN exact variant SKUs (child refs)
            // This strategy uses the actual variant SKUs from Dolibarr (not the parent ref), which is exactly
            // what was sent to Shopify at creation time. Critical after mapping purge where other strategies
            // fail because they try patterns derived from the parent ref.
            if (!empty($variantSkus)) {
                $this->log("Strategy P0: BEST PRIORITY - Searching parent through " . count($variantSkus) . " known exact variant SKU(s)", LOG_DEBUG);
                $result = $this->searchParentByExactVariantSkus($variantSkus);
                if ($result !== null) {
                    $this->log("Strategy P0 SUCCESS: found parent via exact variant SKU match", LOG_INFO);
                    return $result;
                }
                $this->log("Strategy P0: no parent found through " . count($variantSkus) . " known variant SKU(s)", LOG_DEBUG);
            }

            // Strategy P1: PRIORITY - Find parent through its variants (most reliable)
            $this->log("Strategy P1: PRIORITY - Searching parent through variant SKUs (most reliable)", LOG_DEBUG);
            $result = $this->searchParentThroughVariantSku($sku);
            if ($result !== null) {
                $this->log("SUCCESS: Found parent product via Strategy P1 (through variant SKU - RELIABLE)", LOG_INFO);
                return $result;
            }

            // Strategy P2: Enhanced variant-based parent search with database mapping
            $this->log("Strategy P2: Enhanced variant-based parent search using known patterns", LOG_DEBUG);
            $result = $this->searchParentViaVariantPatterns($sku);
            if ($result !== null) {
                $this->log("SUCCESS: Found parent product via Strategy P2 (variant patterns)", LOG_INFO);
                return $result;
            }

            // Strategy P3: FALLBACK - Search parent product by handle (more stable than title)
            $this->log("Strategy P3: FALLBACK - Searching parent products by handle match", LOG_DEBUG);
            $result = $this->searchProductByHandle($sku);
            if ($result !== null) {
                $this->log("SUCCESS: Found parent product via Strategy P3 (handle match)", LOG_INFO);
                return $result;
            }

            // Strategy P4: LAST RESORT - Search parent product by title (least reliable)
            $this->log("Strategy P4: LAST RESORT - Searching parent products by title (WARNING: titles may have changed!)", LOG_WARNING);
            $result = $this->searchProductByTitle($sku);
            if ($result !== null) {
                $this->log("SUCCESS: Found parent product via Strategy P4 (title match - verify manually!)", LOG_WARNING);
                return $result;
            }
        } else {
            // For individual variants: Search by SKU (normal behavior)
            $this->log("VARIANT SEARCH: Searching individual variant by SKU", LOG_INFO);
            
            // Strategy V1: Direct SKU search on productVariants
            $this->log("Strategy V1: Searching productVariants by exact SKU match", LOG_DEBUG);
            $result = $this->searchProductVariantBySku($sku);
            if ($result !== null) {
                $this->log("SUCCESS: Found variant via Strategy V1 (exact SKU match)", LOG_INFO);
                return $result;
            }

            // Strategy V2: Enhanced variant search with wildcard patterns
            $this->log("Strategy V2: Enhanced variant search with wildcard patterns", LOG_DEBUG);
            $result = $this->searchProductVariantWithWildcard($sku);
            if ($result !== null) {
                $this->log("SUCCESS: Found variant via Strategy V2 (wildcard variant search)", LOG_INFO);
                return $result;
            }

            // Strategy V3: Fallback with partial SKU search on variants
            $this->log("Strategy V3: Fallback search with partial SKU matching on variants", LOG_DEBUG);
            $result = $this->searchProductVariantByPartialSku($sku);
            if ($result !== null) {
                $this->log("SUCCESS: Found variant via Strategy V3 (partial SKU match)", LOG_INFO);
                return $result;
            }
        }

        // Strategy DIAG: Diagnostic search for troubleshooting
        $this->log("Strategy DIAG: Diagnostic search for troubleshooting", LOG_DEBUG);
        $result = $this->diagnosticProductSearch($sku);
        if ($result !== null) {
            $this->log("SUCCESS: Found product via Strategy DIAG (diagnostic search)", LOG_INFO);
            return $result;
        }

        $this->log("FAILURE: No product found for SKU " . $sku . " after trying all strategies", LOG_WARNING);
        return null;
    }

    /**
     * Strategy 1: Search productVariants by exact SKU match
     *
     * @param string $sku Product SKU to search for
     * @return object|null Product variant node or null
     */
    private function searchProductVariantBySku($sku)
    {
        // v2.2.0 Story 23.9: Added variants(first:2) to detect simple vs parent product
        $query = '
        query findProductVariantBySku($query: String!) {
            productVariants(first: 5, query: $query) {
                edges {
                    node {
                        id
                        legacyResourceId
                        sku
                        product {
                            id
                            legacyResourceId
                            title
                            handle
                            variants(first: 2) {
                                edges {
                                    node {
                                        title
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }';

        $variables = [
            'query' => 'sku:' . $sku
        ];

        $this->log("Executing exact SKU search with query: " . $variables['query'], LOG_DEBUG);

        try {
            $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

            if (!empty($response->data->productVariants->edges)) {
                $this->log("Found " . count($response->data->productVariants->edges) . " variant(s) matching SKU", LOG_DEBUG);

                $matchedNode = null;

                // Find exact match (in case of partial matches)
                foreach ($response->data->productVariants->edges as $edge) {
                    if ($edge->node->sku === $sku) {
                        $this->log("Exact SKU match found: " . $edge->node->sku, LOG_DEBUG);
                        $matchedNode = $edge->node;
                        break;
                    }
                }

                // If no exact match, return first result
                if ($matchedNode === null) {
                    $this->log("No exact match, returning first result", LOG_DEBUG);
                    $matchedNode = $response->data->productVariants->edges[0]->node;
                }

                // Story 23.9: Enrich with matchType for type mismatch detection
                return $this->enrichVariantResultWithMatchType($matchedNode);
            }
        } catch (Exception $e) {
            $this->log("Error in exact SKU search: " . $e->getMessage(), LOG_WARNING);
        }

        return null;
    }

    /**
     * Strategy 2: Search products by exact title match
     *
     * @param string $title Product title to search for
     * @return object|null Product node or null
     */
    private function searchProductByTitle($title)
    {
        $query = '
        query findProductByTitle($query: String!) {
            products(first: 3, query: $query) {
                edges {
                    node {
                        id
                        legacyResourceId
                        title
                        handle
                    }
                }
            }
        }';

        // FIX: v2.0.23 Session 10 - Return to simple syntax that worked in v2.0.21
        $variables = [
            'query' => $title  // Simple title search without field prefix (like v2.0.21)
        ];

        $this->log("Executing exact title search with query: " . $variables['query'], LOG_DEBUG);

        try {
            $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

            if (!empty($response->data->products->edges)) {
                $this->log("Found " . count($response->data->products->edges) . " product(s) matching title", LOG_DEBUG);

                // Find exact match
                foreach ($response->data->products->edges as $edge) {
                    if ($edge->node->title === $title) {
                        $this->log("Exact title match found: " . $edge->node->title, LOG_DEBUG);

                        // Create a node in the same format as variant search for consistency
                        $productNode = new stdClass();
                        $productNode->product = $edge->node;
                        return $this->enrichParentResultWithMatchType($productNode);
                    }
                }

                // If no exact match, return first result
                $this->log("No exact title match, returning first result", LOG_DEBUG);
                $productNode = new stdClass();
                $productNode->product = $response->data->products->edges[0]->node;
                return $this->enrichParentResultWithMatchType($productNode);
            }
        } catch (Exception $e) {
            $this->log("Error in exact title search: " . $e->getMessage(), LOG_WARNING);
        }

        return null;
    }

    /**
     * Strategy 2: Enhanced variant search with wildcard patterns
     *
     * @param string $sku Product SKU to search for
     * @return object|null Product variant node or null
     */
    private function searchProductVariantWithWildcard($sku)
    {
        // Try different wildcard patterns for variant search
        $searchPatterns = [
            'sku:*' . $sku . '*',  // Contains the SKU
            'sku:' . $sku . '*',   // Starts with SKU
            'sku:*' . $sku,        // Ends with SKU
        ];

        foreach ($searchPatterns as $pattern) {
            $this->log("Trying wildcard pattern: " . $pattern, LOG_DEBUG);
            
            // v2.2.0 Story 23.9: Added variants(first:2) for type mismatch detection
            $query = '
            query findProductVariantWithWildcard($query: String!) {
                productVariants(first: 10, query: $query) {
                    edges {
                        node {
                            id
                            legacyResourceId
                            sku
                            product {
                                id
                                legacyResourceId
                                title
                                handle
                                variants(first: 2) {
                                    edges {
                                        node {
                                            title
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }';

            $variables = ['query' => $pattern];

            try {
                $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

                if (!empty($response->data->productVariants->edges)) {
                    $this->log("Found " . count($response->data->productVariants->edges) . " variant(s) with pattern: " . $pattern, LOG_DEBUG);

                    $matchedNode = null;

                    // Prefer exact matches first
                    foreach ($response->data->productVariants->edges as $edge) {
                        if ($edge->node->sku === $sku) {
                            $this->log("Exact SKU match found with wildcard: " . $edge->node->sku, LOG_DEBUG);
                            $matchedNode = $edge->node;
                            break;
                        }
                    }

                    if ($matchedNode === null) {
                        $matchedNode = $response->data->productVariants->edges[0]->node;
                        $this->log("Returning first wildcard match: " . $matchedNode->sku, LOG_DEBUG);
                    }

                    return $this->enrichVariantResultWithMatchType($matchedNode);
                }
            } catch (Exception $e) {
                $this->log("Error in wildcard search with pattern " . $pattern . ": " . $e->getMessage(), LOG_WARNING);
            }
        }

        return null;
    }

    /**
     * Strategy 4: Search productVariants by partial SKU match (fallback)
     *
     * @param string $sku Product SKU to search for
     * @return object|null Product variant node or null
     */
    private function searchProductVariantByPartialSku($sku)
    {
        // v2.2.0 Story 23.9: Added variants(first:2) for type mismatch detection
        $query = '
        query findProductVariantByPartialSku($query: String!) {
            productVariants(first: 10, query: $query) {
                edges {
                    node {
                        id
                        legacyResourceId
                        sku
                        product {
                            id
                            legacyResourceId
                            title
                            handle
                            variants(first: 2) {
                                edges {
                                    node {
                                        title
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }';

        $variables = [
            'query' => 'sku:' . $sku
        ];

        $this->log("Executing partial SKU search with query: " . $variables['query'], LOG_DEBUG);

        try {
            $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

            if (!empty($response->data->productVariants->edges)) {
                $this->log("Found " . count($response->data->productVariants->edges) . " variant(s) in partial search", LOG_DEBUG);

                $matchedNode = null;

                // Prefer exact matches first
                foreach ($response->data->productVariants->edges as $edge) {
                    if ($edge->node->sku === $sku) {
                        $this->log("Exact SKU match found in partial search: " . $edge->node->sku, LOG_DEBUG);
                        $matchedNode = $edge->node;
                        break;
                    }
                }

                if ($matchedNode === null) {
                    $matchedNode = $response->data->productVariants->edges[0]->node;
                    $this->log("Returning partial match: " . $matchedNode->sku, LOG_DEBUG);
                }

                return $this->enrichVariantResultWithMatchType($matchedNode);
            }
        } catch (Exception $e) {
            $this->log("Error in partial SKU search: " . $e->getMessage(), LOG_WARNING);
        }

        return null;
    }

    /**
     * Strategy 4: Search products by partial title match (last resort)
     *
     * @param string $title Product title to search for
     * @return object|null Product node or null
     */
    private function searchProductByPartialTitle($title)
    {
        $query = '
        query findProductByPartialTitle($query: String!) {
            products(first: 10, query: $query) {
                edges {
                    node {
                        id
                        legacyResourceId
                        title
                        handle
                    }
                }
            }
        }';

        // Last resort: partial title search without quotes
        $variables = [
            'query' => 'title:' . $title
        ];

        $this->log("Executing partial title search with query: " . $variables['query'], LOG_DEBUG);

        try {
            $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

            if (!empty($response->data->products->edges)) {
                $this->log("Found " . count($response->data->products->edges) . " product(s) in partial title search", LOG_DEBUG);

                // Prefer exact matches first
                foreach ($response->data->products->edges as $edge) {
                    if ($edge->node->title === $title) {
                        $this->log("Exact title match found in partial search: " . $edge->node->title, LOG_DEBUG);

                        $productNode = new stdClass();
                        $productNode->product = $edge->node;
                        return $this->enrichParentResultWithMatchType($productNode);
                    }
                }

                // Return first partial match
                $firstMatch = $response->data->products->edges[0]->node;
                $this->log("Returning partial title match: " . $firstMatch->title, LOG_DEBUG);

                $productNode = new stdClass();
                $productNode->product = $firstMatch;
                return $this->enrichParentResultWithMatchType($productNode);
            }
        } catch (Exception $e) {
            $this->log("Error in partial title search: " . $e->getMessage(), LOG_WARNING);
        }

        return null;
    }

    /**
     * Strategy 5: Search variants through parent product lookup
     * This strategy attempts to find the variant by searching for parent products
     * and then checking their variants
     *
     * @param string $sku Product SKU to search for
     * @return object|null Product variant node or null
     */
    private function searchVariantThroughParentProduct($sku)
    {
        // Try to find parent products that might contain this variant
        $parentSearchPatterns = [
            substr($sku, 0, strrpos($sku, '_')), // Remove suffix after last underscore (DEVIDOIR_6 -> DEVIDOIR)
            preg_replace('/[_-]\d+$/', '', $sku), // Remove trailing underscore/dash + numbers
            preg_replace('/[_-][^_-]+$/', '', $sku), // Remove last segment after underscore/dash
        ];

        $parentSearchPatterns = array_unique(array_filter($parentSearchPatterns));

        foreach ($parentSearchPatterns as $parentPattern) {
            if (empty($parentPattern) || $parentPattern === $sku) continue;
            
            $this->log("Searching for parent product with pattern: " . $parentPattern, LOG_DEBUG);
            
            $query = '
            query findProductWithVariants($query: String!) {
                products(first: 5, query: $query) {
                    edges {
                        node {
                            id
                            legacyResourceId
                            title
                            handle
                            variants(first: 50) {
                                edges {
                                    node {
                                        id
                                        legacyResourceId
                                        sku
                                        product {
                                            id
                                            legacyResourceId
                                            title
                                            handle
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }';

            // Try both title and general search
            $searchQueries = [
                'title:"' . $parentPattern . '"',  // Exact title match
                'title:' . $parentPattern,         // Partial title match
                $parentPattern                      // General search
            ];

            foreach ($searchQueries as $searchQuery) {
                try {
                    $variables = ['query' => $searchQuery];
                    $this->log("Executing parent product search with query: " . $searchQuery, LOG_DEBUG);
                    
                    $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

                    if (!empty($response->data->products->edges)) {
                        $this->log("Found " . count($response->data->products->edges) . " parent product(s) with query: " . $searchQuery, LOG_DEBUG);

                        // Check variants in each found product
                        foreach ($response->data->products->edges as $productEdge) {
                            $product = $productEdge->node;
                            
                            if (!empty($product->variants->edges)) {
                                foreach ($product->variants->edges as $variantEdge) {
                                    $variant = $variantEdge->node;
                                    
                                    if ($variant->sku === $sku) {
                                        $this->log("Found exact variant match through parent product: " . $product->title . " -> variant SKU: " . $variant->sku, LOG_INFO);
                                        return $variant;
                                    }
                                }
                            }
                        }
                    }
                } catch (Exception $e) {
                    $this->log("Error in parent product search with query " . $searchQuery . ": " . $e->getMessage(), LOG_WARNING);
                }
            }
        }

        return null;
    }

    /**
     * Cherche une variante par SKU EXACT dans les pages de variantes d'un produit, à partir d'un curseur (hotfix 2.6.10).
     * CODE MORT dans le hotfix (aucun appelant, R1-M1) : les deux recherches de repli par produit parent
     * (searchVariantThroughParentProduct(), elle-même sans appelant, et diagnosticProductSearch()) restent à l'identique de la
     * 2.6.9 — leur continuation de pagination coûtait jusqu'à ~109 000 points pour un SKU absent (cas normal d'une création),
     * et la recherche exacte est déjà couverte par `productVariants(query: "sku:...")`. Le branchement, avec budget global de
     * pages, est prévu par la story declinaisons-au-dela-de-50-tous-les-plafonds (2.7.0). Helper conservé et testé (comparaison
     * stricte de chaînes). Pages de VARIANTS_PAGE_SIZE, plafond VARIANTS_READ_MAX_PAGES. Coût demandé par page : 104 points.
     *
     * @param string $productGid   gid du produit
     * @param string $sku          SKU exact recherché
     * @param string $afterCursor  Curseur de la première page à lire
     * @return object|null Nœud variante (id, legacyResourceId, sku, product{id legacyResourceId title handle}) ou null
     *                     (introuvable OU lecture incomplète : un avertissement est journalisé, jamais de faux positif)
     * @since 2.6.10
     */
    private function findVariantBySkuInProductPages($productGid, $sku, $afterCursor)
    {
        $queryText = 'query findVariantBySkuInProductPages($productId: ID!, $first: Int!, $afterCursor: String) {
            product(id: $productId) {
                id
                legacyResourceId
                title
                handle
                variants(first: $first, after: $afterCursor) {
                    edges {
                        node {
                            id
                            legacyResourceId
                            sku
                        }
                    }
                    pageInfo {
                        hasNextPage
                        endCursor
                    }
                }
            }
        }';

        $cursor = $afterCursor;
        try {
            for ($page = 1; $page <= self::VARIANTS_READ_MAX_PAGES; $page++) {
                $response = $this->executeGraphQL([
                    'query' => $queryText,
                    'variables' => array('productId' => $productGid, 'first' => self::VARIANTS_PAGE_SIZE, 'afterCursor' => $cursor),
                ]);
                if (!is_object($response) || isset($response->errors) || !isset($response->data->product->variants->edges)
                    || !is_array($response->data->product->variants->edges)) {
                    $this->log("findVariantBySkuInProductPages - page " . $page . " illisible pour " . $productGid . " : recherche interrompue", LOG_WARNING);
                    return null;
                }
                $product = $response->data->product;
                foreach ($product->variants->edges as $variantEdge) {
                    $variant = isset($variantEdge->node) ? $variantEdge->node : null;
                    if (is_object($variant) && isset($variant->sku) && $variant->sku === $sku) {
                        $variant->product = (object) array(
                            'id' => $product->id ?? null,
                            'legacyResourceId' => $product->legacyResourceId ?? null,
                            'title' => $product->title ?? '',
                            'handle' => $product->handle ?? '',
                        );
                        return $variant;
                    }
                }
                $pageInfo = isset($product->variants->pageInfo) ? $product->variants->pageInfo : null;
                if (!is_object($pageInfo) || empty($pageInfo->hasNextPage)) {
                    return null;
                }
                $cursor = (isset($pageInfo->endCursor) && is_string($pageInfo->endCursor) && $pageInfo->endCursor !== '') ? $pageInfo->endCursor : null;
                if ($cursor === null) {
                    $this->log("findVariantBySkuInProductPages - pagination sans curseur pour " . $productGid . " : recherche interrompue", LOG_WARNING);
                    return null;
                }
            }
        } catch (\Throwable $e) {
            $this->log("findVariantBySkuInProductPages - exception pour " . $productGid . " : " . $e->getMessage(), LOG_WARNING);
            return null;
        }
        $this->log("findVariantBySkuInProductPages - plafond de " . self::VARIANTS_READ_MAX_PAGES . " pages atteint pour " . $productGid . " : recherche interrompue", LOG_WARNING);
        return null;
    }

    /**
     * Strategy P2: Search products by handle (URL-friendly identifier)
     *
     * @param string $handle Product handle to search for
     * @return object|null Product node or null
     */
    private function searchProductByHandle($handle)
    {
        // Convert SKU to potential handle format (lowercase, replace _ with -)
        $potentialHandles = [
            strtolower(str_replace('_', '-', $handle)),  // DEVIDOIR_6 -> devidoir-6
            strtolower($handle),                         // DEVIDOIR_6 -> devidoir_6
            str_replace('_', '-', $handle),              // DEVIDOIR_6 -> DEVIDOIR-6
        ];

        foreach ($potentialHandles as $handleToTry) {
            $query = '
            query findProductByHandle($query: String!) {
                products(first: 3, query: $query) {
                    edges {
                        node {
                            id
                            legacyResourceId
                            title
                            handle
                        }
                    }
                }
            }';

            $variables = ['query' => 'handle:' . $handleToTry];

            $this->log("Executing handle search with: " . $handleToTry, LOG_DEBUG);

            try {
                $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

                if (!empty($response->data->products->edges)) {
                    $this->log("Found " . count($response->data->products->edges) . " product(s) with handle: " . $handleToTry, LOG_DEBUG);

                    // Return first match for handle search
                    $firstMatch = $response->data->products->edges[0]->node;
                    $this->log("Handle match found: " . $firstMatch->title . " (handle: " . $firstMatch->handle . ")", LOG_DEBUG);

                    $productNode = new stdClass();
                    $productNode->product = $firstMatch;
                    return $this->enrichParentResultWithMatchType($productNode);
                }
            } catch (Exception $e) {
                $this->log("Error in handle search with " . $handleToTry . ": " . $e->getMessage(), LOG_WARNING);
            }
        }

        return null;
    }

    /**
     * Strategy P0 (v2.2.2): Search parent product through KNOWN exact variant SKUs
     *
     * This is the MOST RELIABLE method for parent products after mapping purge.
     * It uses the actual child variant SKUs from Dolibarr (which were sent to Shopify at creation time),
     * avoiding the pattern-based guessing of Strategy P1/P2 that fails when the parent ref
     * does not share a prefix with the variant SKUs (ex: parent "CABIN" with variants "42285", "43466").
     *
     * @param array $variantSkus List of exact variant SKUs (Dolibarr child refs)
     * @return object|null Product node or null
     * @since 2.2.2
     */
    private function searchParentByExactVariantSkus($variantSkus)
    {
        if (empty($variantSkus)) {
            return null;
        }

        // Limit to first 20 SKUs to avoid GraphQL query size limits
        $variantSkus = array_slice(array_values(array_filter($variantSkus, function ($s) {
            return is_string($s) && trim($s) !== '';
        })), 0, 20);

        if (empty($variantSkus)) {
            return null;
        }

        $query = '
        query findParentByExactVariantSkus($query: String!) {
            productVariants(first: 10, query: $query) {
                edges {
                    node {
                        id
                        legacyResourceId
                        sku
                        product {
                            id
                            legacyResourceId
                            title
                            handle
                        }
                    }
                }
            }
        }';

        // Try each variant SKU individually first (most precise match)
        foreach ($variantSkus as $variantSku) {
            $escapedSku = addslashes($variantSku);
            $this->log("Strategy P0: searching Shopify variant with exact SKU: " . $variantSku, LOG_DEBUG);

            try {
                $variables = ['query' => 'sku:"' . $escapedSku . '"'];
                $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

                if (!empty($response->data->productVariants->edges)) {
                    $firstVariant = $response->data->productVariants->edges[0]->node;
                    $parentProduct = $firstVariant->product;

                    $this->log("Strategy P0 SUCCESS: found parent '" . $parentProduct->title
                        . "' via exact variant SKU: " . $firstVariant->sku, LOG_INFO);

                    $productNode = new stdClass();
                    $productNode->product = $parentProduct;
                    return $this->enrichParentResultWithMatchType($productNode);
                }
            } catch (Exception $e) {
                $this->log("Strategy P0: error searching variant SKU '" . $variantSku . "': " . $e->getMessage(), LOG_WARNING);
            }
        }

        return null;
    }

    /**
     * Strategy P1: Search parent product through variant SKU patterns
     * This tries to find the parent by assuming the SKU might be related to a variant
     * This is the MOST RELIABLE method for parent products
     *
     * @param string $sku Parent product SKU/reference
     * @return object|null Product node or null
     */
    private function searchParentThroughVariantSku($sku)
    {
        // Generate potential variant SKU patterns based on parent SKU
        $variantPatterns = [
            $sku . '_*',        // DEVIDOIR_6_* (variants of DEVIDOIR_6)
            $sku . '-*',        // DEVIDOIR_6-* (alternative separator)
            $sku . '*',         // DEVIDOIR_6* (any suffix)
        ];

        foreach ($variantPatterns as $pattern) {
            $this->log("Searching for variants with pattern: " . $pattern, LOG_DEBUG);

            $query = '
            query findParentThroughVariants($query: String!) {
                productVariants(first: 10, query: $query) {
                    edges {
                        node {
                            id
                            legacyResourceId
                            sku
                            product {
                                id
                                legacyResourceId
                                title
                                handle
                            }
                        }
                    }
                }
            }';

            try {
                $variables = ['query' => 'sku:' . $pattern];
                $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

                if (!empty($response->data->productVariants->edges)) {
                    $this->log("Found " . count($response->data->productVariants->edges) . " variant(s) with pattern: " . $pattern, LOG_DEBUG);

                    // Return the parent product of the first variant found
                    $firstVariant = $response->data->productVariants->edges[0]->node;
                    $parentProduct = $firstVariant->product;
                    
                    $this->log("Found parent through variant: " . $parentProduct->title . " (via variant SKU: " . $firstVariant->sku . ")", LOG_INFO);

                    $productNode = new stdClass();
                    $productNode->product = $parentProduct;
                    return $this->enrichParentResultWithMatchType($productNode);
                }
            } catch (Exception $e) {
                $this->log("Error in parent search through variants with pattern " . $pattern . ": " . $e->getMessage(), LOG_WARNING);
            }
        }

        return null;
    }

    /**
     * Strategy P2: Enhanced variant-based parent search with multiple patterns
     * Uses more sophisticated variant SKU detection patterns
     *
     * @param string $sku Parent product SKU/reference
     * @return object|null Product node or null
     */
    private function searchParentViaVariantPatterns($sku)
    {
        // More sophisticated variant patterns
        $enhancedPatterns = [
            // Common variant naming conventions
            $sku . '_V*',       // DEVIDOIR_6_V1, DEVIDOIR_6_V2
            $sku . '_*M',       // DEVIDOIR_6_6M, DEVIDOIR_6_12M (size variants)
            $sku . '_*CM',      // DEVIDOIR_6_50CM, DEVIDOIR_6_100CM (length variants)
            $sku . '_*MM',      // DEVIDOIR_6_10MM, DEVIDOIR_6_20MM (diameter variants)
            $sku . '_R*',       // DEVIDOIR_6_ROUGE, DEVIDOIR_6_BLEU (color variants)
            $sku . '_*',        // Any suffix with underscore
            $sku . '.*',        // Any suffix with dot
        ];

        foreach ($enhancedPatterns as $pattern) {
            $this->log("Enhanced search for variants with pattern: " . $pattern, LOG_DEBUG);

            $query = '
            query findParentViaEnhancedVariants($query: String!) {
                productVariants(first: 15, query: $query) {
                    edges {
                        node {
                            id
                            legacyResourceId
                            sku
                            displayName
                            product {
                                id
                                legacyResourceId
                                title
                                handle
                                status
                            }
                        }
                    }
                }
            }';

            try {
                $variables = ['query' => 'sku:' . $pattern];
                $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

                if (!empty($response->data->productVariants->edges)) {
                    $this->log("Enhanced search found " . count($response->data->productVariants->edges) . " variant(s) with pattern: " . $pattern, LOG_DEBUG);

                    // Check each variant to find one that best matches our parent SKU
                    foreach ($response->data->productVariants->edges as $variantEdge) {
                        $variant = $variantEdge->node;
                        $parentProduct = $variant->product;
                        
                        // Log detailed information for analysis
                        $this->log("Enhanced search - variant SKU: " . $variant->sku . " in product: " . $parentProduct->title, LOG_DEBUG);
                        
                        // Return the parent product of the best match
                        $this->log("Enhanced search found parent: " . $parentProduct->title . " (via variant SKU: " . $variant->sku . ")", LOG_INFO);

                        $productNode = new stdClass();
                        $productNode->product = $parentProduct;
                        return $this->enrichParentResultWithMatchType($productNode);
                    }
                }
            } catch (Exception $e) {
                $this->log("Error in enhanced parent search with pattern " . $pattern . ": " . $e->getMessage(), LOG_WARNING);
            }
        }

        return null;
    }

    /**
     * Strategy 7: Diagnostic search to troubleshoot missing products
     * This method performs broader searches to understand why a product isn't found
     *
     * @param string $sku Product SKU to search for
     * @return object|null Product variant node or null
     */
    private function diagnosticProductSearch($sku)
    {
        $this->log("=== DIAGNOSTIC SEARCH FOR: " . $sku . " ===", LOG_INFO);

        // 1. Search for products containing any part of the SKU (very broad)
        $broadSearchQueries = [
            $sku,                           // Plain search without field specification
            'title:' . $sku,               // Title contains
            'sku:' . $sku,                 // SKU contains
            substr($sku, 0, 5) . '*',      // First 5 chars + wildcard
            '*' . substr($sku, -5),        // Wildcard + last 5 chars
        ];

        foreach ($broadSearchQueries as $searchQuery) {
            $this->log("Diagnostic: trying broad search with query: " . $searchQuery, LOG_DEBUG);
            
            $query = '
            query diagnosticProductSearch($query: String!) {
                products(first: 10, query: $query) {
                    edges {
                        node {
                            id
                            legacyResourceId
                            title
                            handle
                            variants(first: 10) {
                                edges {
                                    node {
                                        id
                                        legacyResourceId
                                        sku
                                    }
                                }
                            }
                        }
                    }
                }
            }';

            try {
                $variables = ['query' => $searchQuery];
                $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

                if (!empty($response->data->products->edges)) {
                    $this->log("Diagnostic found " . count($response->data->products->edges) . " product(s) with query: " . $searchQuery, LOG_INFO);

                    foreach ($response->data->products->edges as $productEdge) {
                        $product = $productEdge->node;
                        $this->log("Diagnostic found product: " . $product->title . " (ID: " . $product->id . ")", LOG_INFO);
                        
                        // Check if product title or handle matches our SKU
                        if ($product->title === $sku || $product->handle === $sku) {
                            $this->log("Diagnostic: Found exact match by title/handle!", LOG_INFO);
                            $productNode = new stdClass();
                            $productNode->product = $product;
                            return $this->enrichParentResultWithMatchType($productNode);
                        }

                        // Check variants in found products
                        if (!empty($product->variants->edges)) {
                            foreach ($product->variants->edges as $variantEdge) {
                                $variant = $variantEdge->node;
                                $this->log("Diagnostic found variant: SKU=" . $variant->sku . " (ID: " . $variant->id . ")", LOG_DEBUG);
                                
                                if ($variant->sku === $sku) {
                                    $this->log("Diagnostic: Found exact variant match!", LOG_INFO);
                                    return $variant;
                                }
                            }
                        }
                    }
                }
            } catch (Exception $e) {
                $this->log("Diagnostic search error with query " . $searchQuery . ": " . $e->getMessage(), LOG_WARNING);
            }
        }

        // 2. Also search variants directly with diagnostic approach
        $this->log("Diagnostic: searching variants directly", LOG_DEBUG);
        
        $variantQuery = '
        query diagnosticVariantSearch($query: String!) {
            productVariants(first: 20, query: $query) {
                edges {
                    node {
                        id
                        legacyResourceId
                        sku
                        product {
                            id
                            legacyResourceId
                            title
                            handle
                        }
                    }
                }
            }
        }';

        $variantQueries = [
            $sku,
            '*' . $sku . '*',
            substr($sku, 0, 5) . '*'
        ];

        foreach ($variantQueries as $variantSearch) {
            try {
                $variables = ['query' => $variantSearch];
                $response = $this->executeGraphQL(['query' => $variantQuery, 'variables' => $variables]);

                if (!empty($response->data->productVariants->edges)) {
                    $this->log("Diagnostic found " . count($response->data->productVariants->edges) . " variant(s) with query: " . $variantSearch, LOG_INFO);
                    
                    foreach ($response->data->productVariants->edges as $variantEdge) {
                        $variant = $variantEdge->node;
                        $this->log("Diagnostic variant: SKU=" . $variant->sku . " in product=" . $variant->product->title, LOG_INFO);
                        
                        if ($variant->sku === $sku) {
                            $this->log("Diagnostic: Found exact variant match in variant search!", LOG_INFO);
                            return $variant;
                        }
                    }
                }
            } catch (Exception $e) {
                $this->log("Diagnostic variant search error: " . $e->getMessage(), LOG_WARNING);
            }
        }

        $this->log("=== DIAGNOSTIC SEARCH COMPLETED - NO MATCHES FOUND ===", LOG_WARNING);
        return null;
    }

    /**
     * 2.7.0 : la dernière lecture de getProductImages() s'est-elle interrompue (page en erreur ou réponse inattendue) ?
     * Quand c'est le cas, la liste rendue est incomplète : un média « absent » n'est peut-être qu'à la page non lue.
     * Faux avant tout appel.
     *
     * @return bool
     * @since 2.7.0
     */
    public function wasLastProductImagesReadPartial()
    {
        return $this->lastProductImagesReadPartial === true;
    }

    /**
     * 2.7.0 (re-review 3) : la dernière lecture de getProductImages() a-t-elle trouvé le produit Shopify ABSENT (réponse valide dont
     * `data.product` vaut `null`, sans erreur GraphQL) ? Distinct d'une lecture PARTIELLE (page en erreur : le produit existe, la liste est
     * incomplète). Dans ce cas wasLastProductImagesReadPartial() vaut aussi true (liste non fiable) : l'appelant qui ne connaît pas ce
     * cas garde donc le comportement prudent. Faux avant tout appel.
     *
     * @return bool
     * @since 2.7.0
     */
    public function wasLastProductImagesProductMissing()
    {
        return $this->lastProductImagesProductMissing === true;
    }

    /**
     * Portage 2.6.11 (review R2, Blind H1 = Edge E2) : la dernière lecture de getProductImages() s'est-elle interrompue À CAUSE de la limitation de débit (la réponse de la page en échec ne
     * porte que des erreurs THROTTLED, après les nouvelles tentatives d'executeGraphQL()) ? Distinct d'une lecture partielle pour une autre cause (erreur GraphQL, HTTP 5xx, réponse
     * inattendue). Signal pris sur CETTE lecture : jamais l'état du seau, qui peut dater d'un appel antérieur. Faux avant tout appel et pour une lecture complète.
     *
     * @return bool
     * @since 2.6.11
     */
    public function wasLastProductImagesReadThrottled()
    {
        return $this->lastProductImagesReadThrottled === true;
    }

    /**
     * Get all product images with pagination
     *
     * @param string $productId Shopify product ID
     * @return array Array of all image objects
     */
    public function getProductImages($productId)
    {
        $allImages = [];
        $hasNextPage = true;
        $cursor = null;
        $this->lastProductImagesReadPartial = false;
        $this->lastProductImagesProductMissing = false;
        $this->lastProductImagesReadThrottled = false;

        $this->log("Récupération de toutes les images pour le produit: " . $productId, LOG_DEBUG);

        while ($hasNextPage) {
            $query = '
            query getProductMedia($productId: ID!, $first: Int!, $afterCursor: String) {
                product(id: $productId) {
                    media(first: $first, after: $afterCursor, query: "media_type:IMAGE", sortKey: POSITION) {
                        nodes {
                            id
                            mediaContentType
                            status
                            alt
                            ...on MediaImage {
                                image {
                                    url
                                }
                            }
                        }
                        pageInfo {
                            hasNextPage
                            endCursor
                        }
                    }
                }
            }';

            $variables = [
                'productId' =>  'gid://shopify/Product/' . $productId,
                'first' =>  50,
                'afterCursor' =>  $cursor
            ];

            $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

            if (
                isset($response->data) &&
                isset($response->data->product) &&
                isset($response->data->product->media) &&
                isset($response->data->product->media->nodes)
            ) {

                $images = $response->data->product->media->nodes;
                $allImages = array_merge($allImages, $images);

                // Check if there are more pages
                if (isset($response->data->product->media->pageInfo)) {
                    $pageInfo = $response->data->product->media->pageInfo;
                    $hasNextPage = $pageInfo->hasNextPage;
                    $cursor = $pageInfo->endCursor;
                    $this->log("Fetching image page: " . count($images) . " images retrieved, hasNextPage: " .
                        ($hasNextPage ? 'true' : 'false'), LOG_DEBUG);
                } else {
                    $hasNextPage = false;
                }
            } else {
                // In case of error or unexpected response, stop the loop
                // 2.7.0 : la liste rendue est INCOMPLÈTE (une page n'a pas pu être lue) : signalé à l'appelant qui en tire une décision
                // destructive (wasLastProductImagesReadPartial()), sans changer la signature ni le retour de cette méthode.
                $this->lastProductImagesReadPartial = true;
                // Portage 2.6.11 (review R2, Blind H1 = Edge E2) : cause de l'interruption, capturée ici (réponse de la page en échec).
                $this->lastProductImagesReadThrottled = isset($response->errors) && self::graphQLErrorsAreThrottle($response->errors);
                // Re-review 3 : produit ABSENT (première page, réponse valide sans erreur GraphQL, `product` nul) ≠ page en erreur.
                if ($cursor === null && !isset($response->errors) && isset($response->data) && is_object($response->data)
                    && property_exists($response->data, 'product') && $response->data->product === null) {
                    $this->lastProductImagesProductMissing = true;
                }
                $this->log("Error or unexpected response while retrieving images, stopping pagination", LOG_WARNING);
                if (isset($response->errors)) {
                    $this->log("GraphQL Errors: " . json_encode($response->errors), LOG_ERR);
                }
                $hasNextPage = false;
            }
        }

        $this->log("Total images retrieved for product " . $productId . ": " . count($allImages), LOG_INFO);
        return $allImages;
    }

    /**
     * Delete product images
     *
     * @param array $mediaIds Array of media IDs to delete
     * @param string $productId Shopify product ID
     * @return object Response from Shopify
     */
    public function deleteProductImages($mediaIds, $productId)
    {
        // Display details for debugging
        $this->log("Calling deleteProductImages with " . count($mediaIds) . " media for product: " . $productId, LOG_DEBUG);
        $this->log("List of media IDs to delete: " . implode(', ', array_map(function ($id) {
            return is_string($id) ? $id : (string)$id;
        }, $mediaIds)), LOG_DEBUG);

        $query = '
        mutation productDeleteMedia($mediaIds: [ID!]!, $productId: ID!) {
            productDeleteMedia(mediaIds: $mediaIds, productId: $productId) {
                deletedMediaIds
                deletedProductImageIds
                mediaUserErrors {
                    field
                    message
                }
                product {
                    id
                }
                userErrors {
                    field
                    message
                }
            }
        }';

        $variables = [
            'mediaIds' =>  array_values(array_map(function ($id) {
                return is_string($id) ? $id : (string)$id;
            }, $mediaIds)),
            'productId' =>  'gid://shopify/Product/' . $productId
        ];

        $this->log("Executing productDeleteMedia mutation for product: " . $productId, LOG_INFO);
        $this->log("GraphQL Variables for deletion: " . json_encode($variables), LOG_DEBUG);

        try {
            $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

            // Log the response for debugging
            $this->log("Response from productDeleteMedia: " . json_encode($response), LOG_DEBUG);

            // Check if the deletion was successful
            if (
                isset($response->data) &&
                isset($response->data->productDeleteMedia) &&
                !empty($response->data->productDeleteMedia->deletedMediaIds)
            ) {

                $deletedCount = count($response->data->productDeleteMedia->deletedMediaIds);
                $this->log("Successfully deleted " . $deletedCount . " media for product: " . $productId, LOG_INFO);
            } elseif (isset($response->errors)) {
                $this->log("GraphQL error during media deletion: " . json_encode($response->errors), LOG_ERR);
            } elseif (
                isset($response->data) &&
                isset($response->data->productDeleteMedia) &&
                !empty($response->data->productDeleteMedia->mediaUserErrors)
            ) {

                $this->log("User errors during media deletion: " .
                    json_encode($response->data->productDeleteMedia->mediaUserErrors), LOG_ERR);
            }

            return $response;
        } catch (Exception $e) {
            $this->log("Exception during execution of productDeleteMedia: " . $e->getMessage(), LOG_ERR);
            throw $e;
        }
    }

    /**
     * Create staged uploads for images
     *
     * @param array $inputs Array of staged upload inputs
     * @return object Response from Shopify
     */
    public function createStagedUploads($inputs)
    {
        $query = '
        mutation stagedUploadsCreate($input: [StagedUploadInput!]!) {
            stagedUploadsCreate(input: $input) {
                stagedTargets {
                    url
                    resourceUrl
                    parameters {
                        name
                        value
                    }
                }
                userErrors {
                    field
                    message
                }
            }
        }';

        $variables = [
            'input' =>  $inputs
        ];

        return $this->executeGraphQL(['query' => $query, 'variables' => $variables]);
    }

    /**
     * Upload to staged target
     *
     * @param object $target Staged target object
     * @param array $imageContent Image content data
     * @return bool Success status
     */
    public function uploadToStagedTarget($target, $imageContent)
    {
        try {
            // Story 61-6 (AC5) : 'verify' passé à true (alignement sur initClient(), qui le
            // fait correctement depuis l'origine) + timeout explicite ajouté. Aucun incident
            // TLS documenté dans l'historique git ne justifiait 'verify' => false — c'était un
            // réglage par défaut jamais revu depuis la création de cette méthode (mars 2025).
            // 'http_errors' reste à false volontairement (comportement inchangé : pas
            // d'exception sur un code HTTP d'erreur, seulement sur timeout/connexion — ce cas
            // est déjà couvert par le catch (Exception $e) englobant plus bas, qui capture
            // aussi GuzzleHttp\Exception\ConnectException via TransferException/RuntimeException).
            $client = new \GuzzleHttp\Client([
                'verify' =>  true,
                'timeout' =>  30,
                'http_errors' =>  false
            ]);

            // Detect upload type based on URL signature and parameters
            // If URL contains Google auth parameters, use PUT (products)
            // If URL is simple but we have Google auth parameters, construct PUT URL (collections with PUT)
            // Otherwise use POST multipart (collections with POST)
            $hasGoogleParams = strpos($target->url, '?X-Goog-') !== false;
            $hasGoogleAuthInParams = false;

            // Check if we have Google auth parameters in the parameters array
            foreach ($target->parameters as $param) {
                if (strpos($param->name, 'x-goog-') === 0) {
                    $hasGoogleAuthInParams = true;
                    break;
                }
            }

            $usePost = !$hasGoogleParams && !$hasGoogleAuthInParams;

            if ($usePost) {
                // POST multipart upload for collections
                $this->log("Using POST multipart upload for collection image", LOG_DEBUG);

                $multipart = [];

                // Add all parameters as form fields first
                foreach ($target->parameters as $param) {
                    $multipart[] = [
                        'name' => $param->name,
                        'contents' => $param->value
                    ];
                }

                // Add the file content last
                $multipart[] = [
                    'name' => 'file',
                    'contents' => $imageContent['content'],
                    'filename' => $imageContent['filename'],
                    'headers' => [
                        'Content-Type' => $imageContent['mime_type']
                    ]
                ];

                $response = $client->request(
                    'POST',
                    $target->url,
                    [
                        'multipart' => $multipart
                    ]
                );
            } else {
                // PUT binary upload for products and collections
                $uploadType = $hasGoogleParams ? "product" : "collection";
                $this->log("Using PUT binary upload for {$uploadType} image", LOG_DEBUG);

                $putUrl = $target->url;
                $headers = [];

                // If URL doesn't have Google params but parameters do, construct the URL
                if (!$hasGoogleParams && $hasGoogleAuthInParams) {
                    $queryParams = [];
                    foreach ($target->parameters as $param) {
                        $queryParams[$param->name] = $param->value;
                    }
                    $putUrl = $target->url . '?' . http_build_query($queryParams);
                    $this->log("Constructed PUT URL with Google auth parameters: " . $putUrl, LOG_DEBUG);
                } else {
                    // Traditional method: parameters go in headers
                    foreach ($target->parameters as $param) {
                        $headers[$param->name] = $param->value;
                    }
                }

                $response = $client->request(
                    'PUT',
                    $putUrl,
                    [
                        'body' =>  $imageContent['content'],
                        'headers' =>  $headers
                    ]
                );
            }

            $finalUploadUrl = isset($putUrl) ? $putUrl : $target->url;
            $this->log("Uploading to URL: " . $finalUploadUrl, LOG_DEBUG);
            $responseBody = $response->getBody()->getContents();
            $this->log("Upload response: " . $response->getStatusCode() . " - " . $responseBody, LOG_DEBUG);

            // Check if upload was successful
            if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                // For POST uploads (collections), construct correct URL from resourceUrl + key parameter
                if ($usePost) {
                    // Find the key parameter from staged target parameters
                    $keyParam = null;
                    foreach ($target->parameters as $param) {
                        if ($param->name === 'key') {
                            $keyParam = $param->value;
                            break;
                        }
                    }

                    if ($keyParam && !empty($target->resourceUrl)) {
                        // Construct the final URL by concatenating resourceUrl with key parameter
                        $finalUrl = rtrim($target->resourceUrl, '/') . '/' . ltrim($keyParam, '/');
                        $this->log("Constructed final URL from resourceUrl + key: " . $finalUrl, LOG_DEBUG);
                        $this->log("resourceUrl: " . $target->resourceUrl . " | key: " . $keyParam, LOG_DEBUG);
                        return $finalUrl;
                    } else {
                        // Story 61-6 (review, MEDIUM-1) : $this->error/$this->errors[] positionnés
                        // (convention déjà utilisée par initClient(), cf. l.1057-1060) pour que
                        // l'appelant (importproducts.class.php) puisse journaliser la cause réelle
                        // plutôt qu'un simple retour falsy.
                        $this->error = "Failed to construct URL - Missing resourceUrl or key parameter";
                        $this->errors[] = $this->error;
                        $this->log($this->error, LOG_ERR);
                        return false;
                    }
                }
                // For PUT uploads (products), return the resourceUrl or success indicator
                return $target->resourceUrl ?? true;
            }

            // Story 61-6 (review, MEDIUM-1) : idem ci-dessus — cause exposée via $this->error.
            $this->error = "uploadToStagedTarget: No valid upload target found in response";
            $this->errors[] = $this->error;
            $this->log($this->error, LOG_WARNING);
            return false;
        } catch (Exception $e) {
            // Story 61-6 (review, MEDIUM-1) : la cause réelle d'un échec (ex. "cURL error 60:
            // SSL certificate problem…", désormais POSSIBLE pour la première fois avec
            // 'verify' => true — cf. Story 61-6 AC5) était journalisée ici mais n'atteignait
            // jamais l'appelant (importproducts.class.php), qui ne voyait qu'un retour falsy et
            // journalisait sa propre ligne générique sans cause. Exposée via $this->error, sur
            // le même modèle que initClient().
            $this->error = $e->getMessage();
            $this->errors[] = $this->error;
            $this->log("Error uploading to staged target: " . $this->error, LOG_ERR);
            return false;
        }
    }

    /**
     * Create product media
     *
     * MEDIUM (re-review 3 couches 27/09/2026, story
     * apparier-les-images-une-a-une-au-lieu-de-tout-detruire) : découpe en lots d'au plus 200 —
     * même prudence et même marge que getMediaStatusByIds() ci-dessous et
     * fillInventoryReferenceQuantities() (~:4071, `nodes(ids:)` borné à 250 par Shopify). Un très
     * gros catalogue d'images pour un seul produit ne doit jamais risquer une mutation rejetée
     * pour dépassement de taille. Chaque lot est exécuté séparément et les résultats (`media`,
     * `mediaUserErrors`) sont fusionnés — transparent pour l'appelant (même forme de réponse)
     * tant que le nombre de médias reste sous la limite d'un lot, ce qui couvre la quasi-totalité
     * des cas réels.
     *
     * @param string $productId Shopify product ID
     * @param array $mediaInputs Media inputs
     * @return object Réponse fusionnée : `$response->data->productCreateMedia->media` et
     *                `->mediaUserErrors` concaténés sur tous les lots
     */
    public function createProductMedia($productId, $mediaInputs)
    {
        $query = '
        mutation productCreateMedia($media: [CreateMediaInput!]!, $productId: ID!) {
            productCreateMedia(media: $media, productId: $productId) {
                media {
                    id
                    alt
                    mediaContentType
                    status
                }
                mediaUserErrors {
                    field
                    message
                }
            }
        }';

        $allMedia = [];
        $allMediaUserErrors = [];

        foreach (array_chunk($mediaInputs, 200) as $chunk) {
            $variables = [
                'media' =>  $chunk,
                'productId' =>  'gid://shopify/Product/' . $productId
            ];

            $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

            if (isset($response->data->productCreateMedia->media) && is_array($response->data->productCreateMedia->media)) {
                $allMedia = array_merge($allMedia, $response->data->productCreateMedia->media);
            }
            if (isset($response->data->productCreateMedia->mediaUserErrors) && is_array($response->data->productCreateMedia->mediaUserErrors)) {
                $allMediaUserErrors = array_merge($allMediaUserErrors, $response->data->productCreateMedia->mediaUserErrors);
            }
        }

        $result = new \stdClass();
        $result->data = new \stdClass();
        $result->data->productCreateMedia = new \stdClass();
        $result->data->productCreateMedia->media = $allMedia;
        $result->data->productCreateMedia->mediaUserErrors = $allMediaUserErrors;

        return $result;
    }


    /**
     * Link an image to a variant
     *
     * 2.6.9 : demande `userErrors { field message code }` — le code (NON_READY_MEDIA, PRODUCT_VARIANT_ALREADY_HAS_MEDIA,
     * TOO_MANY_MEDIA_PER_INPUT_PAIR...) permet à l'appelant de distinguer un report d'un échec. Le RETOUR DOIT ÊTRE LU
     * (extractMediaUserErrors()) : un `userErrors` non lu a laissé des variantes sans image en silence (produits 491/494).
     *
     * @param string $imageId Image ID
     * @param string $productId Product ID
     * @param string $variantId Variant ID
     * @return object Response from Shopify
     */
    public function linkImageToVariant($imageId, $productId, $variantId)
    {
        $query = '
        mutation productVariantAppendMedia($productId: ID!, $variantMedia: [ProductVariantAppendMediaInput!]!) {
            productVariantAppendMedia(productId: $productId, variantMedia: $variantMedia) {
                product {
                    id
                }
                userErrors {
                    field
                    message
                    code
                }
            }
        }';

        $variables = [
            'productId' =>  'gid://shopify/Product/' . $productId,
            'variantMedia' =>  [
                [
                    'mediaIds' =>  ['gid://shopify/MediaImage/' . $imageId],
                    'variantId' =>  'gid://shopify/ProductVariant/' . $variantId
                ]
            ]
        ];

        return $this->executeGraphQL(['query' => $query, 'variables' => $variables]);
    }

    /**
     * Détache un média d'une variante (`productVariantDetachMedia`). Mêmes conventions d'identifiants que
     * linkImageToVariant() (identifiants NUS, sans préfixe gid). Le RETOUR DOIT ÊTRE LU (extractMediaUserErrors()) :
     * MEDIA_IS_NOT_ATTACHED_TO_VARIANT (média déjà détaché) est classé SANS GRAVITÉ.
     *
     * @param string $imageId   Identifiant du média (sans préfixe gid)
     * @param string $productId Identifiant du produit Shopify
     * @param string $variantId Identifiant de la variante Shopify
     * @return object Réponse Shopify
     * @since 2.6.9
     */
    public function detachImageFromVariant($imageId, $productId, $variantId)
    {
        $query = '
        mutation productVariantDetachMedia($productId: ID!, $variantMedia: [ProductVariantDetachMediaInput!]!) {
            productVariantDetachMedia(productId: $productId, variantMedia: $variantMedia) {
                product {
                    id
                }
                userErrors {
                    field
                    message
                    code
                }
            }
        }';

        $variables = [
            'productId' => 'gid://shopify/Product/' . $productId,
            'variantMedia' => [
                [
                    'mediaIds' => ['gid://shopify/MediaImage/' . $imageId],
                    'variantId' => 'gid://shopify/ProductVariant/' . $variantId
                ]
            ]
        ];

        return $this->executeGraphQL(['query' => $query, 'variables' => $variables]);
    }

    /**
     * Lit le média rattaché à chaque variante d'un produit (`ProductVariant.media`, la lecture non dépréciée).
     * Pagination `variants(first:50, after:cursor)` (`pageInfo`/`cursor`). Rend `null` sur TOUTE erreur (erreur GraphQL, produit
     * introuvable, page illisible) — JAMAIS `[]` : un tableau vide signifierait « aucune variante », et l'appelant associerait à l'aveugle.
     *
     * COÛT DEMANDÉ (2.7.0, review R1 : la version `variants(first: 100) { media(first: 10) }` demandait ~1 304 points, au-dessus du plafond
     * de 1 000 points par requête, REFUSÉE AVANT exécution). Règles de la doc Shopify « GraphQL Admin API rate limits », section « Cost
     * calculation » (https://shopify.dev/docs/apps/build/apis/graphql-admin/rate-limits) : champ scalaire/enum 0, objet 1, connexion
     * « dimensionnée par first/last » (lecture prudente : 2 + first × coût du nœud, `pageInfo` = 1), un seul plafond de 1 000 points par requête
     * « appliqué avant l'exécution d'après le coût DEMANDÉ ». Cette requête : product 1 + variants (2 + 50 × (variante 1 + media (2 + 2 × 1 + pageInfo 1)) + pageInfo 1)
     * = 304 points (le test `ShopifyApiMediaMutationReturnReadGuardTest` calcule ce coût sur les requêtes réellement émises ; seuil du module : 500).
     *
     * Une variante Shopify ne porte qu'UN média : `media(first: 2)` suffit à voir l'anomalie (2 médias liés), et `pageInfo.hasNextPage`
     * déclenche, pour CETTE variante seule, une relecture paginée et bornée (54 points par page, 20 pages au plus) qui rend la liste COMPLÈTE.
     * Une relecture impossible rend `null` pour tout le produit (l'appelant ne supprime alors rien).
     *
     * Le retour reste « le PREMIER média » (compatibilité) ; la liste COMPLÈTE des médias liés de chaque variante est rendue dans
     * `$allMediaByVariant` (variantId => string[]). Une variante à plusieurs médias liés n'est ainsi plus vue par son seul premier média
     * (suppression de média, story variante-image-restauration-echouee-sans-image, P7).
     *
     * @param string $productId Identifiant du produit Shopify
     * @param array|null $allMediaByVariant Sortie : variantId (nu) => id des médias (gid complets) liés, dans l'ordre Shopify ([] = aucun)
     * @return array<string,string|null>|null variantId (nu, sans gid) => id du média (gid complet) ou null (aucun média) ;
     *         null si la lecture a échoué
     * @since 2.6.9
     */
    public function getProductVariantsMedia($productId, &$allMediaByVariant = null)
    {
        $allMediaByVariant = [];
        $this->lastVariantsMediaReadThrottled = false;
        $query = '
        query getProductVariantsMedia($productId: ID!, $first: Int!, $afterCursor: String) {
            product(id: $productId) {
                variants(first: $first, after: $afterCursor) {
                    nodes {
                        id
                        media(first: ' . self::VARIANT_MEDIA_PEEK . ') {
                            nodes {
                                id
                            }
                            pageInfo {
                                hasNextPage
                            }
                        }
                    }
                    pageInfo {
                        hasNextPage
                        endCursor
                    }
                }
            }
        }';

        $result = [];
        $cursor = null;
        $guard = 0;
        do {
            $guard++;
            $response = $this->executeGraphQL([
                'query' => $query,
                'variables' => ['productId' => 'gid://shopify/Product/' . $productId, 'first' => self::VARIANTS_MEDIA_PAGE_SIZE, 'afterCursor' => $cursor],
            ]);
            if (
                !is_object($response) || !empty($response->errors) || !isset($response->data->product)
                || !is_object($response->data->product) || !isset($response->data->product->variants->nodes)
                || !is_array($response->data->product->variants->nodes)
            ) {
                $this->lastVariantsMediaReadThrottled = is_object($response) && !empty($response->errors) && self::graphQLErrorsAreThrottle($response->errors);
                $this->log("getProductVariantsMedia - lecture illisible pour le produit " . $productId, LOG_WARNING);
                return null;
            }
            foreach ($response->data->product->variants->nodes as $node) {
                if (!is_object($node) || !isset($node->id) || !is_string($node->id)) {
                    $this->log("getProductVariantsMedia - variante illisible pour le produit " . $productId, LOG_WARNING);
                    return null;
                }
                $variantKey = substr($node->id, (int) strrpos($node->id, '/') + 1);
                $mediaId = null;
                $linkedMediaIds = [];
                if (isset($node->media->nodes) && is_array($node->media->nodes)) {
                    foreach ($node->media->nodes as $mediaNode) {
                        if (is_object($mediaNode) && isset($mediaNode->id) && is_string($mediaNode->id) && $mediaNode->id !== '') {
                            $linkedMediaIds[] = $mediaNode->id;
                        }
                    }
                    if (!empty($node->media->pageInfo->hasNextPage)) {
                        // Plus de médias liés que la fenêtre de lecture : relecture paginée de CETTE variante (liste complète, bornée).
                        $linkedMediaIds = $this->getVariantLinkedMediaIds($node->id);
                        if ($linkedMediaIds === null) {
                            $this->lastVariantsMediaReadThrottled = $this->variantLinkedMediaThrottled;
                            $this->log("getProductVariantsMedia - médias liés de la variante " . $variantKey . " illisibles (produit " . $productId . ")", LOG_WARNING);
                            return null;
                        }
                    }
                    if (!empty($linkedMediaIds)) {
                        $mediaId = $linkedMediaIds[0];
                    }
                } else {
                    // Réponse sans erreur mais SANS `media` : lecture illisible, jamais « aucun média » (une variante lue vide serait réparée par
                    // une association, et ses médias déclarés non liés deviendraient supprimables). Re-review R2 : null pour tout le produit.
                    $this->log("getProductVariantsMedia - médias de la variante " . $variantKey . " absents de la réponse (produit " . $productId . ") : lecture illisible", LOG_WARNING);
                    return null;
                }
                $result[$variantKey] = $mediaId;
                $allMediaByVariant[$variantKey] = $linkedMediaIds;
            }
            $pageInfo = isset($response->data->product->variants->pageInfo) ? $response->data->product->variants->pageInfo : null;
            $hasNext = is_object($pageInfo) && !empty($pageInfo->hasNextPage);
            if ($hasNext) {
                $cursor = isset($pageInfo->endCursor) ? $pageInfo->endCursor : null;
                if ($cursor === null) {
                    $this->log("getProductVariantsMedia - pagination sans curseur pour le produit " . $productId, LOG_WARNING);
                    return null;
                }
            }
        } while ($hasNext && $guard < 50);

        if ($hasNext) {
            $this->log("getProductVariantsMedia - plus de 50 pages pour le produit " . $productId . " : lecture abandonnée", LOG_WARNING);
            return null;
        }
        return $result;
    }

    /**
     * Médias ACTUELLEMENT liés à UNE variante, par une requête CIBLÉE sur cette variante (`node(id:)`, 54 points au plus par page) au lieu de relire
     * toutes les variantes du produit (304 points la page de 50 variantes). Sert à l'échelle de restauration d'image de variante (review R1 du lot 4,
     * Edge M3 : une relecture par erreur ALREADY_HAS_MEDIA coûtait 304 à 608 points).
     *
     * @param string $variantKey Identifiant NU de la variante Shopify (sans préfixe gid)
     * @return string[]|null Identifiants (gid) des médias liés dans l'ordre Shopify ([] = aucun) ; null si la lecture est impossible (erreur, THROTTLED : voir wasLastVariantsMediaReadThrottled() ; variante inexistante : voir wasLastVariantReadAbsent())
     * @since 2.6.11
     */
    public function getVariantCurrentMedia($variantKey)
    {
        $this->lastVariantsMediaReadThrottled = false;
        $this->lastVariantReadAbsent = false;
        // Identifiant NU attendu ; un gid complet n'est jamais préfixé deux fois (review R2 du lot 4, Blind M4).
        $variantGid = (strpos((string) $variantKey, 'gid://') === 0) ? (string) $variantKey : 'gid://shopify/ProductVariant/' . $variantKey;
        $ids = $this->getVariantLinkedMediaIds($variantGid);
        if ($ids === null) {
            $this->lastVariantsMediaReadThrottled = $this->variantLinkedMediaThrottled;
            $this->lastVariantReadAbsent = $this->variantLinkedMediaAbsent;
        }
        return $ids;
    }

    /**
     * Liste COMPLÈTE (paginée, bornée) des médias liés à UNE variante : relecture ciblée déclenchée par `hasNextPage` de getProductVariantsMedia().
     * Coût demandé par page : node 1 + media (2 + 50 × 1 + pageInfo 1) = 54 points.
     *
     * @param string $variantGid Identifiant complet de la variante (gid://shopify/ProductVariant/…)
     * @return string[]|null Identifiants (gid) des médias liés, dans l'ordre Shopify ; null si la lecture est impossible ou dépasse la borne
     * @since 2.7.0
     */
    private function getVariantLinkedMediaIds($variantGid)
    {
        $this->variantLinkedMediaThrottled = false;
        $this->variantLinkedMediaAbsent = false;
        $query = '
        query getVariantLinkedMedia($variantId: ID!, $first: Int!, $afterCursor: String) {
            node(id: $variantId) {
                ... on ProductVariant {
                    media(first: $first, after: $afterCursor) {
                        nodes {
                            id
                        }
                        pageInfo {
                            hasNextPage
                            endCursor
                        }
                    }
                }
            }
        }';
        $ids = [];
        $cursor = null;
        for ($page = 1; $page <= self::VARIANT_MEDIA_FOLLOWUP_MAX_PAGES; $page++) {
            $response = $this->executeGraphQL([
                'query' => $query,
                'variables' => ['variantId' => $variantGid, 'first' => self::VARIANT_MEDIA_FOLLOWUP_PAGE_SIZE, 'afterCursor' => $cursor],
            ]);
            if (is_object($response) && !empty($response->errors) && self::graphQLErrorsAreThrottle($response->errors)) {
                $this->variantLinkedMediaThrottled = true; // lu par readProductVariantsWithMedia() : limitation de débit = REPORT, jamais un refus (R2, Blind 4)
                return null;
            }
            if (is_object($response) && empty($response->errors) && isset($response->data) && is_object($response->data) && property_exists($response->data, 'node') && $response->data->node === null) {
                $this->variantLinkedMediaAbsent = true; // review R2 du lot 4 (Blind M4) : `node: null` = variante inexistante, pas une lecture en échec
                return null;
            }
            if (
                !is_object($response) || !empty($response->errors) || !isset($response->data->node)
                || !is_object($response->data->node) || !isset($response->data->node->media->nodes)
                || !is_array($response->data->node->media->nodes)
            ) {
                return null;
            }
            foreach ($response->data->node->media->nodes as $mediaNode) {
                if (is_object($mediaNode) && isset($mediaNode->id) && is_string($mediaNode->id) && $mediaNode->id !== '') {
                    $ids[] = $mediaNode->id;
                }
            }
            $pageInfo = isset($response->data->node->media->pageInfo) ? $response->data->node->media->pageInfo : null;
            if (!is_object($pageInfo) || empty($pageInfo->hasNextPage)) {
                return $ids;
            }
            $cursor = isset($pageInfo->endCursor) ? $pageInfo->endCursor : null;
            if ($cursor === null) {
                return null;
            }
        }
        return null; // plus de 20 pages de médias liés à une seule variante : illisible, l'appelant ne supprime rien
    }

    /**
     * Une erreur GraphQL de premier niveau est-elle UNIQUEMENT une limite de débit (message « Throttled » ou extensions.code THROTTLED) ?
     * Plus étroit que isTransientGraphQLErrors() (qui accepte aussi les erreurs serveur) : seul le THROTTLED est un REPORT sans échec.
     *
     * @param mixed $errors `errors` d'une réponse GraphQL
     * @return bool
     * @since 2.7.0
     */
    public static function graphQLErrorsAreThrottle($errors)
    {
        if (is_string($errors) || is_object($errors)) {
            $errors = array($errors);
        }
        if (!is_array($errors) || empty($errors)) {
            return false;
        }
        foreach ($errors as $error) {
            if (is_string($error)) {
                $throttle = (bool) preg_match('/throttled/i', $error);
            } elseif (is_object($error)) {
                $message = isset($error->message) ? (string) $error->message : '';
                $code = (isset($error->extensions) && is_object($error->extensions) && isset($error->extensions->code)) ? strtoupper((string) $error->extensions->code) : '';
                $throttle = (bool) preg_match('/throttled/i', $message) || $code === 'THROTTLED';
            } else {
                $throttle = false;
            }
            if (!$throttle) {
                return false;
            }
        }
        return true;
    }

    /**
     * Version FIABLE de getProductImages() pour la réconciliation des variantes : distingue une ERREUR (null) d'un produit
     * sans média ([]). Rend les médias IMAGE DANS L'ORDRE du produit chez Shopify (sortKey POSITION), avec `id` et `status`
     * (la décision 8 de la story s'en sert pour départager des doublons de contenu). getProductImages() ne change pas.
     *
     * @param string $productId            Identifiant du produit Shopify
     * @param bool   $withOriginalSource   Demande aussi `originalSource { url fileSize }` (adoption par empreinte, story b) ; défaut : requête inchangée
     * @return array<int,object>|null Médias (id, status, éventuellement originalSource) dans l'ordre Shopify ; null si la lecture a échoué
     * @since 2.6.9
     */
    public function getProductImagesChecked($productId, $withOriginalSource = false)
    {
        // 2.6.9 (adoption par empreinte) : `originalSource { url fileSize }` est l'ORIGINAL téléversé (octets identiques, T0 M5) ;
        // `image.url` (rendu réencodé) n'est JAMAIS demandé ici.
        $originalSourceFragment = $withOriginalSource ? '
                        ... on MediaImage {
                            originalSource {
                                url
                                fileSize
                            }
                        }' : '';
        $query = '
        query getProductImagesChecked($productId: ID!, $first: Int!, $afterCursor: String) {
            product(id: $productId) {
                media(first: $first, after: $afterCursor, query: "media_type:IMAGE", sortKey: POSITION) {
                    nodes {
                        id
                        status' . $originalSourceFragment . '
                    }
                    pageInfo {
                        hasNextPage
                        endCursor
                    }
                }
            }
        }';

        $all = [];
        $cursor = null;
        $guard = 0;
        $this->lastVariantsMediaReadThrottled = false;
        do {
            $guard++;
            $response = $this->executeGraphQL([
                'query' => $query,
                'variables' => ['productId' => 'gid://shopify/Product/' . $productId, 'first' => 50, 'afterCursor' => $cursor],
            ]);
            if (
                !is_object($response) || !empty($response->errors) || !isset($response->data->product)
                || !is_object($response->data->product) || !isset($response->data->product->media->nodes)
                || !is_array($response->data->product->media->nodes)
            ) {
                $this->lastVariantsMediaReadThrottled = is_object($response) && !empty($response->errors) && self::graphQLErrorsAreThrottle($response->errors);
                $this->log("getProductImagesChecked - lecture illisible pour le produit " . $productId, LOG_WARNING);
                return null;
            }
            foreach ($response->data->product->media->nodes as $node) {
                if (!is_object($node) || !isset($node->id) || !is_string($node->id)) {
                    $this->log("getProductImagesChecked - média illisible pour le produit " . $productId, LOG_WARNING);
                    return null;
                }
                $all[] = $node;
            }
            $pageInfo = isset($response->data->product->media->pageInfo) ? $response->data->product->media->pageInfo : null;
            $hasNext = is_object($pageInfo) && !empty($pageInfo->hasNextPage);
            if ($hasNext) {
                $cursor = isset($pageInfo->endCursor) ? $pageInfo->endCursor : null;
                if ($cursor === null) {
                    return null;
                }
            }
        } while ($hasNext && $guard < 50);

        return $hasNext ? null : $all;
    }

    /**
     * UTILITAIRE GÉNÉRAL de lecture des retours de mutations média (story images-variantes, 2.6.9) : extrait, d'une réponse
     * `executeGraphQL()`, TOUTES les erreurs — `userErrors`, `mediaUserErrors` (de chaque charge utile sous `data`),
     * erreurs de haut niveau (`errors`, tableau ou chaîne), charge utile absente ou nulle, réponse inexploitable, limite de
     * débit — et leur attribue une GRAVITÉ :
     *  - `failure` : échec à compter (PRODUCT_VARIANT_ALREADY_HAS_MEDIA, TOO_MANY_MEDIA_PER_INPUT_PAIR, code inconnu, erreur
     *    GraphQL, charge utile absente, réponse vide) ;
     *  - `deferred` : à reporter sans compter de tentative (NON_READY_MEDIA, limite de débit THROTTLED / message « Throttled ») ;
     *  - `harmless` : sans gravité (MEDIA_IS_NOT_ATTACHED_TO_VARIANT : détachement d'un média déjà détaché).
     * Rend une liste VIDE quand la mutation a réussi sans erreur.
     *
     * @param mixed       $payload      Réponse décodée de executeGraphQL() (stdClass attendu)
     * @param string|null $mutationName Nom de la mutation attendue sous `data` (ex. 'productVariantAppendMedia') : sa charge
     *                                  utile absente ou nulle est un échec
     * @return array<int,array{code:?string,message:string,field:mixed,severity:string,source:string}>
     * @since 2.6.9
     */
    public static function extractMediaUserErrors($payload, $mutationName = null)
    {
        $errors = [];
        if (!is_object($payload)) {
            return [['code' => null, 'message' => 'Réponse Shopify absente ou illisible', 'field' => null, 'severity' => 'failure', 'source' => 'response']];
        }

        if (isset($payload->errors) && !empty($payload->errors)) {
            $top = is_array($payload->errors) ? $payload->errors : [$payload->errors];
            foreach ($top as $topError) {
                $message = is_object($topError) ? (isset($topError->message) ? (string) $topError->message : 'Erreur GraphQL') : (string) $topError;
                $code = (is_object($topError) && isset($topError->extensions->code) && is_string($topError->extensions->code)) ? $topError->extensions->code : null;
                $throttled = ($code === 'THROTTLED') || (stripos($message, 'Throttled') !== false);
                $errors[] = [
                    'code' => $throttled ? 'THROTTLED' : $code,
                    'message' => $message,
                    'field' => null,
                    'severity' => $throttled ? 'deferred' : 'failure',
                    'source' => 'graphql',
                ];
            }
        }

        $data = isset($payload->data) ? $payload->data : null;
        if ($mutationName !== null && (!is_object($data) || !isset($data->$mutationName) || !is_object($data->$mutationName))) {
            if (empty($errors)) {
                $errors[] = ['code' => null, 'message' => 'Charge utile ' . $mutationName . ' absente', 'field' => null, 'severity' => 'failure', 'source' => 'response'];
            }
            return $errors;
        }
        if (!is_object($data)) {
            if (empty($errors)) {
                $errors[] = ['code' => null, 'message' => 'Réponse sans données', 'field' => null, 'severity' => 'failure', 'source' => 'response'];
            }
            return $errors;
        }

        foreach (get_object_vars($data) as $name => $mutationPayload) {
            if (!is_object($mutationPayload)) {
                continue;
            }
            foreach (['userErrors', 'mediaUserErrors'] as $listName) {
                if (!isset($mutationPayload->$listName) || !is_array($mutationPayload->$listName)) {
                    continue;
                }
                foreach ($mutationPayload->$listName as $userError) {
                    $code = (is_object($userError) && isset($userError->code) && is_string($userError->code)) ? $userError->code : null;
                    $severity = 'failure';
                    if ($code === 'MEDIA_IS_NOT_ATTACHED_TO_VARIANT') {
                        $severity = 'harmless';
                    } elseif ($code === 'NON_READY_MEDIA' || $code === 'THROTTLED' || $code === 'MEDIA_CANNOT_BE_MODIFIED') {
                        // MEDIA_CANNOT_BE_MODIFIED (doc MediaUserErrorCode : « currently being modified by another operation ») est
                        // TRANSITOIRE : un report, jamais une tentative comptée (story variante-image-restauration-echouee-sans-image, V2).
                        $severity = 'deferred';
                    }
                    $errors[] = [
                        'code' => $code,
                        'message' => (is_object($userError) && isset($userError->message)) ? (string) $userError->message : '',
                        'field' => (is_object($userError) && isset($userError->field)) ? $userError->field : null,
                        'severity' => $severity,
                        'source' => $listName,
                    ];
                }
            }
        }

        return $errors;
    }

    /**
     * Gravité la PLUS HAUTE d'une liste rendue par extractMediaUserErrors() : 'failure' > 'deferred' > 'harmless' > 'none'.
     *
     * @param array $mediaErrors Liste rendue par extractMediaUserErrors()
     * @return string 'none' | 'harmless' | 'deferred' | 'failure'
     * @since 2.6.9
     */
    public static function worstMediaErrorSeverity(array $mediaErrors)
    {
        $rank = ['none' => 0, 'harmless' => 1, 'deferred' => 2, 'failure' => 3];
        $worst = 'none';
        foreach ($mediaErrors as $mediaError) {
            $severity = isset($mediaError['severity']) && isset($rank[$mediaError['severity']]) ? $mediaError['severity'] : 'failure';
            if ($rank[$severity] > $rank[$worst]) {
                $worst = $severity;
            }
        }
        return $worst;
    }

    /**
     * Les erreurs rendues par extractMediaUserErrors() sont-elles DÉTERMINISTES (réessayer immédiatement ne changera rien) ? Vrai dès
     * qu'un code est INVALID, MEDIA_DOES_NOT_EXIST* ou PRODUCT_VARIANT_DOES_NOT_EXIST_ON_PRODUCT. Sert à l'échelle de restauration
     * d'une variante détachée : un code déterministe n'est pas réessayé (story variante-image-restauration-echouee-sans-image, V9).
     *
     * @param array $mediaErrors Liste rendue par extractMediaUserErrors()
     * @return bool
     * @since 2.7.0
     */
    public static function mediaErrorsAreDeterministic(array $mediaErrors)
    {
        foreach ($mediaErrors as $mediaError) {
            $code = isset($mediaError['code']) ? $mediaError['code'] : null;
            if ($code === 'INVALID' || $code === 'PRODUCT_VARIANT_DOES_NOT_EXIST_ON_PRODUCT'
                || (is_string($code) && strpos($code, 'MEDIA_DOES_NOT_EXIST') === 0)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Get existing product options from Shopify
     *
     * @param string $productId Shopify product ID
     * @return array Array of product options in Shopify format
     */
    public function getProductOptions($productId)
    {
        $this->log("Getting product options for Shopify product: " . $productId, LOG_DEBUG);

        $query = [
            'query' =>  'query getProductOptions($productId: ID!) {
                product(id: $productId) {
                    options {
                        id
                        name
                        values
                    }
                }
            }',
            'variables' =>  [
                'productId' =>  'gid://shopify/Product/' . $productId
            ]
        ];

        $response = $this->executeGraphQL($query);

        if (isset($response->data) && isset($response->data->product) && isset($response->data->product->options)) {
            $options = [];
            foreach ($response->data->product->options as $option) {
                $options[] = [
                    'id' =>  $option->id,
                    'name' =>  $option->name,
                    'values' =>  $option->values
                ];
            }
            return $options;
        }

        return [];
    }

    /**
     * Récupère les métachamps d'un produit sur Shopify
     *
     * @param string $productId Shopify product ID
     * @return array Tableau associatif des métachamps (namespace.key => value)
     */
    public function getProductMetafields($productId)
    {
        $this->log("Getting metafields for Shopify product: " . $productId, LOG_DEBUG);

        $query = [
            'query' =>  'query getProductMetafields($productId: ID!) {
                product(id: $productId) {
                    metafields(first: 50) {
                        edges {
                            node {
                                id
                                namespace
                                key
                                value
                                type
                            }
                        }
                    }
                }
            }',
            'variables' =>  [
                'productId' =>  'gid://shopify/Product/' . $productId
            ]
        ];

        $response = $this->executeGraphQL($query);
        $metafields = [];

        if (
            isset($response->data) &&
            isset($response->data->product) &&
            isset($response->data->product->metafields) &&
            isset($response->data->product->metafields->edges)
        ) {
            foreach ($response->data->product->metafields->edges as $edge) {
                $metafield = $edge->node;
                $metafields[$metafield->namespace . '.' . $metafield->key] = [
                    'id' => $metafield->id,
                    'value' => $metafield->value,
                    'type' => $metafield->type
                ];
            }
        }

        $this->log("Retrieved " . count($metafields) . " metafields for product " . $productId, LOG_DEBUG);
        return $metafields;
    }

    /**
     * Récupère les variants d'un produit sur Shopify
     *
     * @param string $productId Shopify product ID (numeric format)
     * @return array Array of variants or empty array if none found
     * @version 2.0.33
     * @since 2.0.33
     */
    /**
     * Lit la quantité ON_HAND réellement enregistrée par Shopify, pour une localisation donnée.
     *
     * ## Pourquoi cette méthode existe
     *
     * `inventorySetOnHandQuantities` **n'est pas une écriture absolue** : c'est un
     * *compare-and-swap*. Son champ `changeFromQuantity` dit « voici la quantité que je crois
     * enregistrée » ; si Shopify en a une autre, il refuse l'opération entière.
     *
     * Le module y envoyait **0** pour tout article dont il ignorait la quantité courante — le
     * commentaire du code parlait d'un « SET absolu, changeFromQuantity=0 par construction »,
     * ce qui décrit une mutation qui n'existe pas. Chez un client, le 21/09/2026, **25 produits
     * sur 76** ont été refusés d'un coup avec, pour chacun :
     *
     *     input.setQuantities.0.changeFromQuantity:
     *     The changeFromQuantity argument no longer matches the persisted quantity.
     *
     * Leur stock restait donc à l'ancienne valeur — souvent zéro — sans que rien d'autre ne le
     * signale.
     *
     * ## Pourquoi ne pas réutiliser `ProductVariant.inventoryQuantity`
     *
     * Ce champ porte la quantité **available**, et **toutes localisations confondues**. Or la
     * comparaison se fait sur **on_hand**, **à une localisation précise**. Les deux valeurs
     * diffèrent dès qu'il existe du stock engagé par une commande non honorée
     * (`available = on_hand − committed`), ou dès qu'une seconde localisation existe. S'en servir
     * comme référence revient à parier que le client n'a ni commande en cours ni second entrepôt.
     *
     * @param  array<int,string> $inventoryItemGids Identifiants GraphQL d'articles d'inventaire
     * @param  string            $locationGid       Identifiant GraphQL de la localisation
     * @param  array|null        $unresolvedTransient [OUT] id => message, pour les articles non résolus À CAUSE d'une
     *                                                erreur GraphQL TRANSITOIRE de leur chunk (throttle, 5xx) (@since 2.6.1)
     * @param  array|null        $unresolvedPersistent [OUT] id => message, pour ceux dont le chunk est en erreur NON
     *                                                transitoire (401, 403, ACCESS_DENIED, schéma, inconnue) (@since 2.6.1)
     * @return array<string,int> Quantité on_hand par identifiant ; les articles sans niveau de
     *                           stock à cette localisation sont ABSENTS du tableau (et non
     *                           ramenés à zéro, ce qui serait la même erreur qu'avant)
     * @since  2.5.5
     */
    public function getInventoryQuantitiesAtLocation(array $inventoryItemGids, $locationGid, &$unresolvedTransient = null, &$unresolvedPersistent = null)
    {
        $result = [];
        // Re-review 66-1 (HIGH-A) : idem, mais pour une erreur de chunk NON transitoire (401, 403,
        // ACCESS_DENIED, schema, inconnue) : id => message. Jamais rejoue sans fin.
        $unresolvedPersistent = [];
        // Review 66-1 (MEDIUM-d) : articles d'un chunk dont la requête est revenue EN ERREUR (throttle,
        // erreur de champ, 5xx décodé) sans qu'ils aient pu être résolus — INCIDENT PASSAGER, à ne
        // jamais confondre avec « non activé à cet emplacement ». id => message d'erreur.
        $unresolvedTransient = [];

        $inventoryItemGids = array_values(array_unique(array_filter($inventoryItemGids)));
        if (empty($inventoryItemGids) || empty($locationGid)) {
            return $result;
        }

        // Re-review 27/09/2026 (MEDIUM) : un $locationGid mal formé n'était classé structurel que
        // PARCE QUE son message d'erreur GraphQL contenait le mot "location" (nom de la variable
        // rejetée par Shopify) — un hasard de formulation, pas une détection déterministe. Le
        // format attendu ici est TOUJOURS `gid://shopify/Location/<entier>` : les appelants
        // (ImportProducts::syncVariantStocksOnly()/updateVariantInventory()) construisent ce GID
        // eux-mêmes via `'gid://shopify/Location/' . $this->config->shopify_location_id` — la
        // config `shopify_location_id` est stockée comme un ID NUMÉRIQUE (vérifié : formulaire
        // admin/setup.php, aide "ID de localisation... visible dans Paramètres > Emplacements",
        // jamais un GID complet ; même regex déjà utilisée pour valider ce même format dans
        // ImportProducts::updateInventoryQuantities(), `class/importproducts.class.php:3446`).
        // Un format invalide est donc TOUJOURS une erreur de configuration/appel, jamais un
        // incident réseau : on le détecte AVANT tout appel GraphQL, sans dépendre du texte que
        // Shopify choisirait de renvoyer.
        if (!preg_match('/^gid:\/\/shopify\/Location\/\d+$/', (string) $locationGid)) {
            $exception = new ShopifyLocationErrorException(
                'Erreur DETERMINISTE (format d\'identifiant d\'emplacement invalide, attendu '
                . 'gid://shopify/Location/<entier>) pour la localisation ' . $locationGid
            );
            $exception->reason = 'format';
            $exception->partialResults = $result;
            throw $exception;
        }

        // Hotfix 2.5.7 (re-review 27/09/2026, HIGH) : champ racine `location(id:)` ajouté à la
        // MÊME requête, DÉLIBÉRÉMENT — c'est ce qui permet une détection DÉTERMINISTE d'une
        // erreur d'emplacement (cf. isLocationFieldError() ci-dessous), plutôt que de deviner
        // depuis le libellé d'un message d'erreur qui peut prendre des formes non prévues
        // (erreur globale, erreur de champ avec `path`, ou simplement `inventoryLevel: null`
        // silencieux — SANS aucune erreur — quand l'emplacement est invalide/étranger à la
        // boutique). Le scope `read_locations` est déjà acquis par le module (getLocations(),
        // requête `locations(first: 50)` existante), donc ce champ n'exige aucun scope
        // supplémentaire.
        // Re-review 27/09/2026 (HIGH) : `isActive` ajouté au champ `location` — un emplacement
        // DÉSACTIVÉ côté Shopify (existe toujours, `location(id:)` le résout donc NON null) fait
        // malgré tout échouer `inventoryLevel(locationId:)` pour chaque article, indéfiniment,
        // sans que `data.location === null` (seul signal vérifié jusqu'ici) ne le détecte. Champ
        // déjà lu ailleurs dans ce fichier par getLocations() (`isActive`, requête
        // `locations(first: 50)` existante) : aucun scope supplémentaire requis.
        $query = '
        query onHandQuantities($ids: [ID!]!, $locationId: ID!) {
            location(id: $locationId) {
                id
                isActive
            }
            nodes(ids: $ids) {
                ... on InventoryItem {
                    id
                    inventoryLevel(locationId: $locationId) {
                        quantities(names: ["on_hand", "available"]) {
                            name
                            quantity
                        }
                    }
                }
            }
        }';

        // Shopify borne `nodes(ids:)` à 250 identifiants par appel.
        foreach (array_chunk($inventoryItemGids, 200) as $chunk) {
            $response = $this->executeGraphQL([
                'query' => $query,
                'variables' => ['ids' => $chunk, 'locationId' => $locationGid],
            ]);

            // Hotfix 2.5.7 (review 3 couches 26/09/2026, MEDIUM) : une erreur GraphQL GLOBALE
            // (ex. localisation inexistante/invalide) ne fait PAS lever d'exception dans
            // executeGraphQL() — elle revient normalement, avec un tableau `errors` top-level et
            // `data` absent ou vide. AVANT ce correctif, ce cas se confondait silencieusement
            // avec « rien à résoudre » : aucun article n'était jamais résolu, sans qu'aucun log
            // distinct ne le signale — et l'appelant le traitait comme un simple incident réseau
            // transitoire à retenter.
            //
            // ⚠️ Hotfix 2.5.7 (re-review 27/09/2026, CRITICAL) : la première version de ce
            // correctif traitait TOUTE erreur globale comme un défaut de CONFIGURATION
            // (emplacement erroné) — y compris un THROTTLED (rate-limit Shopify), qu'
            // executeGraphQL() renvoie normalement (sans exception) après épuisement de ses
            // propres retries (cf. `errors[].message = "Throttled"`, ~ligne 1530).
            //
            // ⚠️ Hotfix 2.5.7 (re-review 27/09/2026, HIGH) : et la classification par LIBELLÉ de
            // message (isLocationRelatedGraphQLError() ci-dessous) n'est elle-même PAS fiable à
            // 100% : pour un emplacement supprimé/étranger à la boutique, Shopify peut renvoyer
            // (a) une erreur globale, (b) une erreur de CHAMP avec `path` et `data.nodes`
            // partiellement peuplé, ou (c) AUCUNE erreur et `inventoryLevel: null` silencieux —
            // le cas (c) laissait le défaut de configuration se maquiller en « article non
            // activé » répété pour chaque article, sans jamais se signaler comme structurel.
            // D'où le champ racine `location(id:)` ajouté à la requête : `data.location === null`
            // OU `data.location.isActive === false` (re-review 27/09/2026, HIGH, second passage —
            // un emplacement DÉSACTIVÉ existe toujours, donc `location` n'est PAS null, mais fait
            // échouer `inventoryLevel` pour chaque article tout aussi indéfiniment) est un signal
            // DÉTERMINISTE, vérifié par isLocationFieldError() AVANT tout examen de message.
            $locationFieldReason = $this->isLocationFieldError($response);

            $messageText = '';
            if (!empty($response->errors)) {
                if (is_array($response->errors)) {
                    $messages = [];
                    foreach ($response->errors as $err) {
                        $messages[] = (is_object($err) && isset($err->message)) ? $err->message : json_encode($err);
                    }
                    $messageText = implode(' | ', $messages);
                } else {
                    $messageText = (string) $response->errors;
                }
            }

            // LISTE D'AUTORISATION, jamais d'exclusion : une erreur inconnue reste TRANSITOIRE
            // par défaut. Le signal déterministe ($locationFieldReason) prime ; le classifieur
            // par message/extensions.code (isLocationRelatedGraphQLError()) reste un COMPLÉMENT
            // pour les cas où Shopify rejette la requête avant même de l'exécuter (ID mal formé
            // — `data` alors totalement absent, donc `location` n'y figure jamais).
            if ($locationFieldReason !== false || ($messageText !== '' && $this->isLocationRelatedGraphQLError($response->errors ?? null, $messageText))) {
                // Hotfix 2.5.7 (re-review 27/09/2026, CRITICAL) : ne PAS perdre les
                // quantités déjà résolues par les chunks PRÉCÉDENTS de ce même appel — elles
                // voyagent avec l'exception, l'appelant les applique quand même.
                $reason = $locationFieldReason !== false ? $locationFieldReason : 'message';
                $reasonLabels = [
                    'null' => 'DETERMINISTE (data.location est null)',
                    'disabled' => 'DETERMINISTE (data.location.isActive est false — emplacement desactive)',
                    'path' => 'DETERMINISTE (erreur de champ sur le chemin location)',
                    'message' => 'GraphQL globale',
                ];
                $exception = new ShopifyLocationErrorException(
                    'Erreur ' . $reasonLabels[$reason]
                    . ' pour la localisation ' . $locationGid
                    . ($messageText !== '' ? ' : ' . $messageText : '')
                );
                $exception->reason = $reason;
                $exception->partialResults = $result;
                throw $exception;
            }

            if ($messageText !== '') {
                // Hotfix 2.5.7 (re-review 27/09/2026, MEDIUM) : erreur de CHAMP (pas
                // d'emplacement) — TRANSITOIRE. On ne fait PLUS de `continue` immédiat : si
                // `data.nodes` contient malgré tout des nœuds valides (erreur PARTIELLE sur ce
                // chunk, `errors` et `data.nodes` co-présents), ils sont traités normalement
                // ci-dessous au lieu d'être tous écartés avec le chunk entier. Seuls les nœuds en
                // erreur restent non résolus (donc écartés, retentés au prochain cycle).
                $this->log('ShopifyApi::getInventoryQuantitiesAtLocation - erreur GraphQL '
                    . 'TRANSITOIRE (non liee a l\'emplacement, ex. rate-limit) pour ' . $locationGid
                    . ' : ' . $messageText . ' - les noeuds valides de ce lot sont malgre tout traites.', LOG_WARNING);
            }

            if (empty($response->data->nodes) || !is_array($response->data->nodes)) {
                if ($messageText !== '') {
                    foreach ($chunk as $chunkItemGid) {
                        if (self::isTransientGraphQLErrors($response->errors ?? null)) {
                            $unresolvedTransient[$chunkItemGid] = $messageText;
                        } else {
                            $unresolvedPersistent[$chunkItemGid] = $messageText;
                        }
                    }
                }
                continue;
            }

            foreach ($response->data->nodes as $node) {
                if (empty($node->id) || empty($node->inventoryLevel->quantities)) {
                    // Pas de niveau de stock à cette localisation : on ne sait pas, et on le dit
                    // en n'inscrivant rien. Inventer un 0 ici reproduirait le défaut corrigé.
                    //
                    // Hotfix 2.5.7 (review 26/09/2026, MEDIUM) : le node EST résolu (l'article
                    // existe bien côté Shopify, l'id a été retourné) mais n'a AUCUNE donnée de
                    // niveau de stock à CETTE localisation précise — ce qui signifie concrètement
                    // que l'article n'est pas activé/stocké à cet emplacement dans Shopify. C'est
                    // un défaut STRUCTUREL (configuration produit côté Shopify), pas un incident
                    // réseau : message actionnable, distinct du cas générique.
                    if (!empty($node->id) && $messageText === '') {
                        $this->log("ShopifyApi::getInventoryQuantitiesAtLocation - l'article " . $node->id
                            . " n'est pas active a l'emplacement " . $locationGid . " dans Shopify "
                            . '(aucune donnee de niveau de stock retournee pour cette localisation).', LOG_WARNING);
                    }
                    continue;
                }
                foreach ($node->inventoryLevel->quantities as $q) {
                    if (isset($q->name, $q->quantity) && in_array($q->name, ['on_hand', 'available'], true)) {
                        $result[$node->id][$q->name] = (int) $q->quantity;
                    }
                }
            }

            // Chunk en erreur PARTIELLE : les articles qu'il n'a pas pu résoudre sont transitoires SEULEMENT
            // si l'erreur l'est (throttle) ; un 401/403/ACCESS_DENIED/erreur de schéma est PERSISTANT.
            if ($messageText !== '') {
                foreach ($chunk as $chunkItemGid) {
                    if (!array_key_exists($chunkItemGid, $result)) {
                        if (self::isTransientGraphQLErrors($response->errors ?? null)) {
                            $unresolvedTransient[$chunkItemGid] = $messageText;
                        } else {
                            $unresolvedPersistent[$chunkItemGid] = $messageText;
                        }
                    }
                }
            }
        }

        $this->log('ShopifyApi::getInventoryQuantitiesAtLocation - ' . count($result)
            . ' article(s) resolu(s) sur ' . count($inventoryItemGids) . ' demande(s)', LOG_DEBUG);

        return $result;
    }

    /**
     * Re-review 66-1 (HIGH-A) : une erreur GraphQL de premier niveau est-elle TRANSITOIRE ?
     *
     * Transitoire = UNIQUEMENT le throttle (message « Throttled » ou extensions.code THROTTLED) et les
     * erreurs serveur déclarées (INTERNAL_SERVER_ERROR, SERVICE_UNAVAILABLE, TIMEOUT). Tout le reste —
     * 401 (jeton révoqué), 403 (scope manquant), ACCESS_DENIED, erreur de schéma, erreur inconnue — est
     * PERSISTANT : le rejouer sans fin ferait un appel API par cycle sans jamais rien résoudre.
     * TOUTES les erreurs doivent être transitoires : une seule erreur persistante suffit à classer le lot.
     *
     * @param  mixed $errors `errors` d'une réponse GraphQL (tableau d'objets, objet, chaîne, ou null)
     * @return bool
     * @since  2.6.1
     */
    public static function isTransientGraphQLErrors($errors)
    {
        if ($errors === null || $errors === '' || $errors === array()) {
            return false;
        }
        if (is_string($errors) || is_object($errors)) {
            $errors = array($errors);
        }
        if (!is_array($errors)) {
            return false;
        }
        foreach ($errors as $error) {
            $transient = false;
            if (is_string($error)) {
                $transient = (bool) preg_match('/throttled/i', $error);
            } elseif (is_object($error)) {
                $message = isset($error->message) ? (string) $error->message : '';
                $code = (isset($error->extensions) && is_object($error->extensions) && isset($error->extensions->code))
                    ? strtoupper((string) $error->extensions->code) : '';
                $transient = preg_match('/throttled/i', $message)
                    || in_array($code, array('THROTTLED', 'INTERNAL_SERVER_ERROR', 'SERVICE_UNAVAILABLE', 'TIMEOUT'), true);
            }
            if (!$transient) {
                return false;
            }
        }
        return true;
    }

    /**
     * Re-review 66-1 (HIGH-A) : le message d'une EXCEPTION d'appel est-il celui d'un incident
     * réseau/délai (passager) ? `executeGraphQL()` ne lève qu'après épuisement de ses tentatives réseau
     * (« GraphQL API error: … ») ou sur une configuration absente (« Shopify API configuration
     * missing », « client is not initialized » : PERSISTANT). Tout message non reconnu est persistant.
     *
     * @param  string $message Message de l'exception
     * @return bool
     * @since  2.6.1
     */
    public static function isTransientFailureMessage($message)
    {
        return (bool) preg_match('/GraphQL API error|cURL error|timed out|timeout|connection (refused|reset|closed)|could not resolve host|network/i', (string) $message);
    }

    /**
     * Hotfix 2.5.7 (re-review 27/09/2026, HIGH) : détection DÉTERMINISTE d'une erreur
     * d'emplacement — ne dépend d'AUCUN libellé de message, contrairement à
     * isLocationRelatedGraphQLError() ci-dessous. Repose sur le champ racine `location(id:)`
     * ajouté à la requête `onHandQuantities` (cf. getInventoryQuantitiesAtLocation()) : pour un
     * emplacement invalide/introuvable/inaccessible, Shopify renvoie `data.location: null` —
     * QUE ce null soit ou non accompagné d'une erreur de champ formelle sur le chemin
     * `location`. C'est ce signal qui fait foi ; le classifieur par message reste un complément
     * pour le seul cas où `data` est totalement absent (ID mal formé, requête rejetée avant
     * exécution).
     *
     * Re-review 27/09/2026 (HIGH, second passage) : un emplacement DÉSACTIVÉ côté Shopify
     * (existe toujours — `location(id:)` le résout donc NON null) échouait indéfiniment de la
     * même façon qu'un article non activé, sans jamais se signaler comme structurel :
     * `data.location.isActive === false` est désormais vérifié EN PLUS de `data.location === null`.
     * Retourne maintenant la RAISON précise (au lieu d'un simple booléen), pour que l'appelant
     * journalise un message distinct par cas — « désactivé » n'appelle pas la même remédiation
     * (choisir un autre emplacement) que « introuvable/invalide » (corriger la configuration).
     *
     * @param  object|null $response Réponse GraphQL décodée
     * @return string|false 'null'|'disabled'|'path', ou false si aucune erreur d'emplacement détectée
     * @since  2.5.7
     */
    private function isLocationFieldError($response)
    {
        if (isset($response->data) && is_object($response->data) && property_exists($response->data, 'location')) {
            $location = $response->data->location;

            if ($location === null) {
                return 'null';
            }

            if (is_object($location) && isset($location->isActive) && $location->isActive === false) {
                return 'disabled';
            }
        }

        if (!empty($response->errors) && is_array($response->errors)) {
            foreach ($response->errors as $err) {
                if (isset($err->path) && is_array($err->path) && in_array('location', $err->path, true)) {
                    return 'path';
                }
            }
        }

        return false;
    }

    /**
     * Hotfix 2.5.7 (re-review 27/09/2026, CRITICAL) : détermine si un message d'erreur GraphQL
     * GLOBAL désigne réellement un problème d'EMPLACEMENT (location invalide/introuvable/accès
     * refusé) — par opposition à un THROTTLED (rate-limit Shopify) ou toute autre erreur globale
     * transitoire, qu'aucun retry sur l'emplacement lui-même ne résoudra jamais.
     *
     * ⚠️ Volontairement une LISTE D'AUTORISATION, jamais une liste d'exclusion : une erreur
     * inconnue reste TRANSITOIRE par défaut — c'est le sens sûr. Classer à tort une erreur
     * transitoire (ex. THROTTLED) comme structurelle a produit un LOG_ERR « vérifier
     * shopify_location_id » et un compteur dédié pour un simple rate-limit — l'inverse de ce
     * qu'annonçait le ChangeLog 2.5.7.
     *
     * Re-review 27/09/2026 (HIGH, complément) : simple filet pour le cas où `data` est
     * totalement absent (isLocationFieldError() ci-dessus ne peut alors rien constater) — ex.
     * un ID d'emplacement mal formé, requête rejetée avant exécution. Ajoute la vérification de
     * `extensions.code` (ACCESS_DENIED, NOT_FOUND), même motif que isUndefinedFieldError()
     * (~3907 à date) et publishCollectionToChannels() (~5946 à date) : une erreur structurée est
     * préférée au texte libre quand elle est disponible, mais exige la co-présence du mot
     * « location » dans le message de CETTE erreur — un ACCESS_DENIED/NOT_FOUND peut porter sur
     * un tout autre champ (ex. `write_publications` ailleurs dans ce fichier).
     *
     * @param  array|string|null $errors  `$response->errors` brut (tableau d'objets, chaîne, ou absent)
     * @param  string            $message Message d'erreur GraphQL (déjà concaténé si plusieurs erreurs)
     * @return bool
     */
    private function isLocationRelatedGraphQLError($errors, string $message): bool
    {
        if (is_array($errors)) {
            foreach ($errors as $err) {
                $code = isset($err->extensions->code) ? strtoupper((string) $err->extensions->code) : '';
                if (in_array($code, ['ACCESS_DENIED', 'NOT_FOUND'], true)
                    && stripos((string) ($err->message ?? ''), 'location') !== false
                ) {
                    return true;
                }
            }
        }

        $lower = strtolower($message);
        if (strpos($lower, 'location') === false) {
            return false;
        }

        foreach (['not found', 'does not exist', 'invalid', 'access denied', 'no longer exist', 'cannot be found'] as $needle) {
            if (strpos($lower, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lit TOUTES les variantes d'un produit Shopify (stock, rattrapage de stock, trigger de stock temps réel).
     *
     * Hotfix 2.6.10 : paginée par `pageInfo` + curseur, pages de VARIANTS_PAGE_SIZE (100), au plus VARIANTS_READ_MAX_PAGES pages
     * (2 500 > 2 048, limite Shopify). AVANT : `variants(first: 50)` sans pagination, les variantes 51 et suivantes n'avaient
     * jamais leur stock poussé, sans aucun signal. Coût GraphQL demandé par page : 2 + 100 x (1 variante + inventoryItem 1
     * + product 1) + produit = 304 points (plafond 1 000).
     *
     * Contrat inchangé : une liste VIDE signifie « produit disparu OU lecture impossible » (la sonde
     * cleanupGoneShopifyProductMapping() tranche). Une lecture INCOMPLÈTE (page en échec, curseur absent, plafond de pages) rend
     * aussi `[]` avec un avertissement : jamais une liste tronquée présentée comme complète.
     *
     * @param string $productId ID numérique du produit Shopify
     * @return array<int,object> Variantes (id, legacyResourceId, sku, inventoryItemId, tracked, inventoryQuantity, inventoryPolicy, product)
     */
    public function getProductVariants($productId)
    {
        $this->log("Getting variants for Shopify product: " . $productId, LOG_DEBUG);

        $queryText = 'query getProductVariants($productId: ID!, $first: Int!, $afterCursor: String) {
                product(id: $productId) {
                    variants(first: $first, after: $afterCursor) {
                        edges {
                            node {
                                id
                                legacyResourceId
                                sku
                                inventoryItem {
                                    id
                                    tracked
                                }
                                inventoryQuantity
                                inventoryPolicy
                                product {
                                    id
                                    legacyResourceId
                                    title
                                    handle
                                }
                            }
                        }
                        pageInfo {
                            hasNextPage
                            endCursor
                        }
                    }
                }
            }';

        $variants = [];
        $cursor = null;
        $hasNext = false;
        $page = 0;

        try {
            do {
                $page++;
                $response = $this->executeGraphQL([
                    'query' => $queryText,
                    'variables' => [
                        'productId' => 'gid://shopify/Product/' . $productId,
                        'first' => self::VARIANTS_PAGE_SIZE,
                        'afterCursor' => $cursor,
                    ],
                ]);

                if (!isset($response->data) || !isset($response->data->product) || !isset($response->data->product->variants)
                    || !isset($response->data->product->variants->edges) || !is_array($response->data->product->variants->edges)) {
                    if ($page > 1) {
                        $this->log("getProductVariants - page " . $page . " illisible pour le produit " . $productId . " : lecture incomplète abandonnée (liste vide rendue)", LOG_WARNING);
                    }
                    // R1-L3 : lecture abandonnée, PAS « plafond de pages » : `hasNext` (vrai à la page précédente) est remis à faux pour que
                    // le message de plafond ci-dessous ne soit pas journalisé à tort.
                    $hasNext = false;
                    $variants = [];
                    break;
                }

                foreach ($response->data->product->variants->edges as $edge) {
                    $variant = $edge->node;
                    $variants[] = (object)[
                        'id' => $variant->id,
                        'legacyResourceId' => $variant->legacyResourceId,
                        'sku' => $variant->sku ?? '',
                        'inventoryItemId' => $variant->inventoryItem->id ?? null,
                        'tracked' => $variant->inventoryItem->tracked ?? null, // 2.6.8 : null = lecture absente (jamais confondue avec « non suivi »)
                        'inventoryQuantity' => $variant->inventoryQuantity ?? 0,
                        'inventoryPolicy' => $variant->inventoryPolicy ?? 'DENY',
                        'product' => (object)[
                            'id' => $variant->product->id ?? null,
                            'legacyResourceId' => $variant->product->legacyResourceId ?? null,
                            'title' => $variant->product->title ?? '',
                            'handle' => $variant->product->handle ?? ''
                        ]
                    ];
                }

                $pageInfo = $response->data->product->variants->pageInfo ?? null;
                $hasNext = is_object($pageInfo) && !empty($pageInfo->hasNextPage);
                if ($hasNext) {
                    $cursor = (is_object($pageInfo) && isset($pageInfo->endCursor) && is_string($pageInfo->endCursor) && $pageInfo->endCursor !== '') ? $pageInfo->endCursor : null;
                    if ($cursor === null) {
                        $this->log("getProductVariants - pagination sans curseur pour le produit " . $productId . " : lecture incomplète abandonnée (liste vide rendue)", LOG_WARNING);
                        return [];
                    }
                }
            } while ($hasNext && $page < self::VARIANTS_READ_MAX_PAGES);

            if ($hasNext) {
                $this->log("getProductVariants - plus de " . self::VARIANTS_READ_MAX_PAGES . " pages (" . (self::VARIANTS_READ_MAX_PAGES * self::VARIANTS_PAGE_SIZE)
                    . " variantes) pour le produit " . $productId . " : lecture incomplète abandonnée (liste vide rendue)", LOG_ERR);
                return [];
            }

            if (!empty($variants)) {
                $this->log("Retrieved " . count($variants) . " variants for product " . $productId . " (" . $page . " page(s))", LOG_DEBUG);
                return $variants;
            }
        } catch (Exception $e) {
            $this->log("Error retrieving variants for product " . $productId . ": " . $e->getMessage(), LOG_ERR);
            return [];
        }

        $this->log("No variants found for product " . $productId, LOG_DEBUG);
        return [];
    }

    /**
     * Vérifie si un produit a un métachamp lié à une option spécifique
     *
     * @param string $productId Shopify product ID
     * @param string $optionName Nom de l'option (ex: "Color")
     * @return array|null Données du métachamp si trouvé, null sinon
     */
    public function getProductOptionMetafield($productId, $optionName)
    {
        $metafields = $this->getProductMetafields($productId);
        $normalizedOptionName = strtolower($optionName);

        // Liste des associations potentielles entre options et métachamps
        $optionMetafieldMap = [
            'color' => 'shopify.color-pattern',
            'colour' => 'shopify.color-pattern',
            'couleur' => 'shopify.color-pattern',
            'material' => 'shopify.material',
            'matériau' => 'shopify.material',
            'matière' => 'shopify.material',
            'pattern' => 'shopify.pattern',
            'motif' => 'shopify.pattern'
        ];

        // Vérifier si l'option a un métachamp associé connu
        if (isset($optionMetafieldMap[$normalizedOptionName])) {
            $metafieldKey = $optionMetafieldMap[$normalizedOptionName];

            if (isset($metafields[$metafieldKey])) {
                $this->log("Found metafield " . $metafieldKey . " linked to option " . $optionName, LOG_DEBUG);
                return [
                    'key' => $metafieldKey,
                    'data' => $metafields[$metafieldKey]
                ];
            }
        }

        // Recherche plus générique pour d'autres métachamps qui pourraient être liés à l'option
        foreach ($metafields as $key => $data) {
            if (
                stripos($key, $normalizedOptionName) !== false ||
                (isset($data['value']) && stripos($data['value'], $normalizedOptionName) !== false)
            ) {
                $this->log("Found potential metafield " . $key . " that might be linked to option " . $optionName, LOG_INFO);
                return [
                    'key' => $key,
                    'data' => $data
                ];
            }
        }

        return null;
    }

    /**
     * Met à jour ou crée un métachamp pour un produit
     *
     * @param string $productId Shopify product ID
     * @param string $namespace Namespace du métachamp
     * @param string $key Clé du métachamp
     * @param mixed $value Valeur du métachamp
     * @param string $type Type de valeur du métachamp
     * @param string|null $metafieldId ID du métachamp existant (si mise à jour)
     * @return object Réponse de Shopify
     */
    public function updateProductMetafield($productId, $namespace, $key, $value, $type = 'string', $metafieldId = null)
    {
        // Déterminer si c'est une création ou une mise à jour
        $isUpdate = !empty($metafieldId);
        $operationName = $isUpdate ? 'metafieldUpdate' : 'metafieldCreate';

        // Préparer la mutation
        $query = '
        mutation ' . $operationName . '($input: ' . ($isUpdate ? 'MetafieldUpdateInput!' : 'MetafieldInput!') . ') {
            ' . $operationName . '(input: $input) {
                metafield {
                    id
                    namespace
                    key
                    value
                }
                userErrors {
                    field
                    message
                }
            }
        }';

        // Préparer les variables selon le type d'opération
        if ($isUpdate) {
            $variables = [
                'input' => [
                    'id' => $metafieldId,
                    'value' => $value
                ]
            ];
        } else {
            $variables = [
                'input' => [
                    'namespace' => $namespace,
                    'key' => $key,
                    'type' => $type,
                    'value' => $value,
                    'ownerId' => 'gid://shopify/Product/' . $productId
                ]
            ];
        }

        $this->log(($isUpdate ? "Updating" : "Creating") . " metafield " . $namespace . "." . $key . " for product " . $productId, LOG_INFO);

        return $this->executeGraphQL(['query' => $query, 'variables' => $variables]);
    }

    /**
     * Retrieve existing option IDs for a Shopify product
     *
     * @param string $productId Shopify product ID
     * @return array Associative array of option name =>  option ID
     */
    public function getProductOptionsIds($productId)
    {
        $this->log("Getting product option IDs for Shopify product: " . $productId, LOG_DEBUG);

        $query = [
            'query' =>  'query getProductOptions($productId: ID!) {
                product(id: $productId) {
                    options {
                        id
                        name
                    }
                }
            }',
            'variables' =>  [
                'productId' =>  'gid://shopify/Product/' . $productId
            ]
        ];

        $response = $this->executeGraphQL($query);

        $optionsIds = [];

        if (isset($response->data) && isset($response->data->product) && isset($response->data->product->options)) {
            foreach ($response->data->product->options as $option) {
                $optionsIds[$option->name] = $option->id;
            }

            $this->log("Retrieved " . count($optionsIds) . " option IDs for product: " . $productId, LOG_DEBUG);
        }

        return $optionsIds;
    }

    /**
     * Get product title from Shopify
     *
     * @param string $productId Shopify product ID (numeric, without gid prefix)
     * @return string|null Product title or null if error
     */
    public function getProductTitle($productId)
    {
        $this->log("Getting product title for Shopify product: " . $productId, LOG_DEBUG);

        $query = [
            'query' => 'query getProductTitle($productId: ID!) {
                product(id: $productId) {
                    title
                }
            }',
            'variables' => [
                'productId' => 'gid://shopify/Product/' . $productId
            ]
        ];

        try {
            $response = $this->executeGraphQL($query);

            if (isset($response->data) && isset($response->data->product) && isset($response->data->product->title)) {
                $title = $response->data->product->title;
                $this->log("Retrieved title from Shopify: " . $title, LOG_INFO);
                return $title;
            } else {
                $this->log("Could not retrieve title for product " . $productId, LOG_WARNING);
                return null;
            }
        } catch (Exception $e) {
            $this->log("Error getting product title: " . $e->getMessage(), LOG_ERR);
            return null;
        }
    }

    /**
     * Récupère le statut Shopify ACTUEL d'un produit (ACTIVE / DRAFT / ARCHIVED), RELU via
     * l'API — jamais supposé à partir d'un cache local. Utilisé par OffSaleProductsService::
     * scanBatch() (Story 58-5, AC4) pour afficher l'aperçu avant confirmation.
     *
     * @param string $shopifyProductId Shopify product legacy ID (numeric, sans préfixe gid://)
     * @return string|null Statut Shopify, ou null si le produit est introuvable/erreur
     * @since 2.5.0
     */
    public function getProductStatus($shopifyProductId)
    {
        $this->log("getProductStatus - Fetching Shopify product status: " . $shopifyProductId, LOG_DEBUG);

        $query = [
            'query' => 'query getProductStatus($productId: ID!) {
                product(id: $productId) {
                    status
                }
            }',
            'variables' => [
                'productId' => 'gid://shopify/Product/' . $shopifyProductId
            ]
        ];

        try {
            $response = $this->executeGraphQL($query);

            if (isset($response->data->product->status)) {
                return $response->data->product->status;
            }

            $this->log("getProductStatus - Could not retrieve status for product " . $shopifyProductId, LOG_WARNING);
            return null;
        } catch (Exception $e) {
            $this->log("getProductStatus - Exception: " . $e->getMessage(), LOG_ERR);
            return null;
        }
    }

    /**
     * Sonde tri-état : le produit Shopify existe-t-il encore ? Seule méthode du module qui distingue « absent » de
     * « injoignable » (getProductVariants() et getProductTitle() renvoient la même valeur vide dans les deux cas).
     *
     * - 'gone'    : `data.product` vaut explicitement null, SANS erreur GraphQL ;
     * - 'exists'  : `data.product.id` présent ;
     * - 'unknown' : toute autre situation (exception, erreur GraphQL — throttle, accès refusé —, réponse sans
     *               `data`, produit sans identifiant). Jamais d'exception propagée.
     *
     * Un appelant ne supprime quoi que ce soit que sur 'gone'.
     *
     * @param string $shopifyProductId ID du produit Shopify (numérique ou gid://shopify/Product/…)
     * @return string 'exists' | 'gone' | 'unknown'
     * @since 2.6.3
     */
    public function checkProductExistence($shopifyProductId)
    {
        $shopifyProductId = trim((string) $shopifyProductId);
        if ($shopifyProductId === '') {
            return 'unknown';
        }
        $productGid = (strpos($shopifyProductId, 'gid://shopify/Product/') === 0)
            ? $shopifyProductId
            : 'gid://shopify/Product/' . $shopifyProductId;

        $query = [
            'query' => 'query checkProductExistence($productId: ID!) {
                product(id: $productId) {
                    id
                }
            }',
            'variables' => [
                'productId' => $productGid
            ]
        ];

        try {
            $response = $this->executeGraphQL($query);

            if (!is_object($response) || isset($response->errors) || !isset($response->data) || !is_object($response->data)) {
                $this->log("checkProductExistence - Réponse inexploitable pour " . $productGid . ", existence inconnue", LOG_WARNING);
                return 'unknown';
            }
            if (!property_exists($response->data, 'product')) {
                return 'unknown';
            }
            if ($response->data->product === null) {
                return 'gone';
            }
            if (is_object($response->data->product) && !empty($response->data->product->id)) {
                return 'exists';
            }
            return 'unknown';
        } catch (\Throwable $e) {
            $this->log("checkProductExistence - Exception pour " . $productGid . " : " . $e->getMessage(), LOG_WARNING);
            return 'unknown';
        }
    }

    /**
     * Complète la liste des variantes renvoyée par la mutation productSet (hotfix 2.6.10).
     *
     * La réponse de productSet ne porte que les 100 premières variantes (`variants(first: 100)` + `pageInfo`). Si Shopify
     * annonce une page suivante (`hasNextPage`), cette méthode lit la SUITE par pagination à curseur (`pageInfo` + `endCursor`),
     * en lecture FRAÎCHE (jamais un cache : la mutation vient de changer l'état), avec les champs dont les consommateurs ont besoin
     * (id, sku, inventoryItem, inventoryPolicy). Réponse sans `pageInfo` mais pleine (>= 100 nœuds) : jugée tronquée, lecture complète
     * depuis le début. Coût GraphQL demandé par page : 2 + 100 x (1 variante + inventoryItem 1) + produit = 204 points.
     *
     * Résultat TRI-ÉTAT : `['status' => 'ok', 'nodes' => [...]]` (liste COMPLÈTE) ou `['status' => 'unknown', 'nodes' => [...partiel],
     * 'reason' => ...]` (page en échec, curseur absent, plafond de pages) : l'appelant NE DOIT PAS présenter `nodes` comme complet.
     * Aucune exception propagée.
     *
     * @param object $shopifyProduct Nœud `product` de la réponse productSet
     * @return array{status:string,nodes:array,reason?:string}
     * @since 2.6.10
     */
    public function completeProductSetVariants($shopifyProduct)
    {
        $nodes = (is_object($shopifyProduct) && isset($shopifyProduct->variants->nodes) && is_array($shopifyProduct->variants->nodes))
            ? $shopifyProduct->variants->nodes : array();
        $pageInfo = (is_object($shopifyProduct) && isset($shopifyProduct->variants->pageInfo) && is_object($shopifyProduct->variants->pageInfo))
            ? $shopifyProduct->variants->pageInfo : null;
        $productGid = (is_object($shopifyProduct) && isset($shopifyProduct->id) && is_string($shopifyProduct->id)) ? $shopifyProduct->id : '';

        if ($pageInfo !== null) {
            if (empty($pageInfo->hasNextPage)) {
                return array('status' => 'ok', 'nodes' => $nodes);
            }
            $cursor = (isset($pageInfo->endCursor) && is_string($pageInfo->endCursor) && $pageInfo->endCursor !== '') ? $pageInfo->endCursor : null;
            if ($cursor === null) {
                $this->log("completeProductSetVariants - hasNextPage sans curseur pour " . $productGid . " : variantes incomplètes", LOG_ERR);
                return array('status' => 'unknown', 'nodes' => $nodes, 'reason' => 'no_cursor');
            }
        } else {
            if (count($nodes) < self::VARIANTS_PAGE_SIZE) {
                return array('status' => 'ok', 'nodes' => $nodes);
            }
            // Réponse pleine et sans pageInfo : on ne peut pas prouver qu'elle est complète, relecture intégrale.
            $this->log("completeProductSetVariants - réponse de " . count($nodes) . " variante(s) sans pageInfo pour " . $productGid . " : relecture intégrale", LOG_WARNING);
            $nodes = array();
            $cursor = null;
        }

        if ($productGid === '') {
            return array('status' => 'unknown', 'nodes' => $nodes, 'reason' => 'no_product_id');
        }

        $queryText = 'query readProductSetVariantsTail($productId: ID!, $first: Int!, $afterCursor: String) {
            product(id: $productId) {
                id
                variants(first: $first, after: $afterCursor) {
                    nodes {
                        id
                        sku
                        price
                        inventoryItem {
                            id
                            tracked
                            requiresShipping
                            harmonizedSystemCode
                            countryCodeOfOrigin
                        }
                        inventoryPolicy
                    }
                    pageInfo {
                        hasNextPage
                        endCursor
                    }
                }
            }
        }';

        try {
            for ($page = 1; $page <= self::VARIANTS_READ_MAX_PAGES; $page++) {
                $response = $this->executeGraphQL([
                    'query' => $queryText,
                    'variables' => array('productId' => $productGid, 'first' => self::VARIANTS_PAGE_SIZE, 'afterCursor' => $cursor),
                ]);
                if (!is_object($response) || isset($response->errors) || !isset($response->data->product->variants->nodes)
                    || !is_array($response->data->product->variants->nodes) || !isset($response->data->product->variants->pageInfo)
                    || !is_object($response->data->product->variants->pageInfo)) {
                    $this->log("completeProductSetVariants - page " . $page . " illisible pour " . $productGid . " : variantes incomplètes", LOG_ERR);
                    return array('status' => 'unknown', 'nodes' => $nodes, 'reason' => 'page_unreadable');
                }
                $connection = $response->data->product->variants;
                foreach ($connection->nodes as $node) {
                    $nodes[] = $node;
                }
                if (empty($connection->pageInfo->hasNextPage)) {
                    $this->log("completeProductSetVariants - " . count($nodes) . " variante(s) au total pour " . $productGid, LOG_INFO);
                    return array('status' => 'ok', 'nodes' => $nodes);
                }
                $cursor = (isset($connection->pageInfo->endCursor) && is_string($connection->pageInfo->endCursor) && $connection->pageInfo->endCursor !== '')
                    ? $connection->pageInfo->endCursor : null;
                if ($cursor === null) {
                    $this->log("completeProductSetVariants - pagination sans curseur (page " . $page . ") pour " . $productGid, LOG_ERR);
                    return array('status' => 'unknown', 'nodes' => $nodes, 'reason' => 'no_cursor');
                }
            }
        } catch (\Throwable $e) {
            $this->log("completeProductSetVariants - exception pour " . $productGid . " : " . $e->getMessage(), LOG_ERR);
            return array('status' => 'unknown', 'nodes' => $nodes, 'reason' => 'exception');
        }

        $this->log("completeProductSetVariants - plafond de " . self::VARIANTS_READ_MAX_PAGES . " pages atteint pour " . $productGid, LOG_ERR);
        return array('status' => 'unknown', 'nodes' => $nodes, 'reason' => 'page_cap');
    }

    /**
     * Plafond de pages lues par readProductVariantsForAttach() (10 x 250 = 2 500 variantes, au-delà de ce que
     * Shopify accepte par produit) : au-delà, la lecture est déclarée 'unknown', jamais « complète ».
     */
    const ATTACH_READ_MAX_PAGES = 10;

    /**
     * Lecture TRI-ÉTAT et PAGINÉE des variantes et des options d'un produit Shopify, utilisée par la garde du premier
     * rattachement par SKU (ImportProducts::syncProduct(), story rattachement-par-sku-sans-garde-variantes, 2.6.3).
     *
     * Résultat : tableau `['status' => 'ok'|'unknown', 'variants' => [...], 'optionNames' => [...]]`.
     * - 'ok'      : TOUTES les pages ont été lues, sans erreur GraphQL ; `variants` = liste de
     *               `['id' => gid, 'sku' => string, 'options' => [['name' => ..., 'value' => ...], ...]]`,
     *               `optionNames` = noms des options du produit ;
     * - 'unknown' : exception, `errors` présent (même avec `data`), `data` ou `product` absent ou null (le produit vient
     *               d'être trouvé : un null est incohérent, pas « vide »), page suivante en échec ou incomplète,
     *               plafond de pages atteint. Jamais d'exception propagée, et JAMAIS une liste vide présentée comme saine.
     *
     * Ne remplace PAS getProductVariants() (stock, lecture paginée par pages de 100 depuis le hotfix 2.6.10, `[]` si produit absent ou lecture incomplète) : utilisée ailleurs.
     *
     * @param string $shopifyProductId ID du produit Shopify (numérique ou gid://shopify/Product/…)
     * @return array{status:string,variants:array,optionNames:array,reason?:string} `reason` = 'page_cap' si le plafond de pages est atteint
     * @since 2.6.3
     */
    public function readProductVariantsForAttach($shopifyProductId)
    {
        $unknown = array('status' => 'unknown', 'variants' => array(), 'optionNames' => array());
        $shopifyProductId = trim((string) $shopifyProductId);
        if ($shopifyProductId === '') {
            return $unknown;
        }
        $productGid = (strpos($shopifyProductId, 'gid://shopify/Product/') === 0)
            ? $shopifyProductId
            : 'gid://shopify/Product/' . $shopifyProductId;

        $variants = array();
        $optionNames = array();
        $cursor = null;

        try {
            for ($page = 1; $page <= self::ATTACH_READ_MAX_PAGES; $page++) {
                $query = [
                    'query' => 'query readProductVariantsForAttach($productId: ID!, $after: String) {
                        product(id: $productId) {
                            id
                            options {
                                name
                            }
                            variants(first: 250, after: $after) {
                                pageInfo {
                                    hasNextPage
                                    endCursor
                                }
                                nodes {
                                    id
                                    sku
                                    selectedOptions {
                                        name
                                        value
                                    }
                                }
                            }
                        }
                    }',
                    'variables' => [
                        'productId' => $productGid,
                        'after' => $cursor
                    ]
                ];

                $response = $this->executeGraphQL($query);

                if (!is_object($response) || isset($response->errors) || !isset($response->data) || !is_object($response->data)
                    || !isset($response->data->product) || !is_object($response->data->product)
                    || !isset($response->data->product->variants) || !is_object($response->data->product->variants)
                    || !isset($response->data->product->variants->nodes) || !is_array($response->data->product->variants->nodes)
                    || !isset($response->data->product->variants->pageInfo) || !is_object($response->data->product->variants->pageInfo)
                    || !isset($response->data->product->options) || !is_array($response->data->product->options)) {
                    $this->log("readProductVariantsForAttach - Réponse inexploitable (page " . $page . ") pour " . $productGid . ", lecture inconnue", LOG_WARNING);
                    return $unknown;
                }

                $product = $response->data->product;
                if ($page === 1) {
                    foreach ($product->options as $option) {
                        if (!is_object($option) || !isset($option->name) || !is_string($option->name)) {
                            return $unknown;
                        }
                        $optionNames[] = $option->name;
                    }
                }

                foreach ($product->variants->nodes as $node) {
                    if (!is_object($node) || !isset($node->id) || !property_exists($node, 'sku') || !isset($node->selectedOptions) || !is_array($node->selectedOptions)) {
                        return $unknown;
                    }
                    $selected = array();
                    foreach ($node->selectedOptions as $selectedOption) {
                        if (!is_object($selectedOption) || !isset($selectedOption->name) || !isset($selectedOption->value)) {
                            return $unknown;
                        }
                        $selected[] = array('name' => (string) $selectedOption->name, 'value' => (string) $selectedOption->value);
                    }
                    $variants[] = array(
                        'id' => (string) $node->id,
                        'sku' => ($node->sku === null) ? '' : (string) $node->sku,
                        'options' => $selected
                    );
                }

                $hasNextPage = $product->variants->pageInfo->hasNextPage ?? null;
                if ($hasNextPage === false) {
                    return array('status' => 'ok', 'variants' => $variants, 'optionNames' => $optionNames);
                }
                $endCursor = $product->variants->pageInfo->endCursor ?? null;
                if ($hasNextPage !== true || !is_string($endCursor) || $endCursor === '') {
                    return $unknown;
                }
                $cursor = $endCursor;
            }

            $this->log("readProductVariantsForAttach - Plafond de " . self::ATTACH_READ_MAX_PAGES . " pages atteint pour " . $productGid . ", lecture inconnue", LOG_WARNING);
            // `reason` : le plafond ne se résout pas au cycle suivant (même produit, même résultat), à la différence d'une erreur transitoire.
            return array('status' => 'unknown', 'variants' => array(), 'optionNames' => array(), 'reason' => 'page_cap');
        } catch (\Throwable $e) {
            $this->log("readProductVariantsForAttach - Exception pour " . $productGid . " : " . $e->getMessage(), LOG_WARNING);
            return $unknown;
        }
    }

    /**
     * Récupère le nombre RÉEL de médias actuellement attachés à un produit Shopify, RELU via
     * l'API — jamais déduit d'un cache local. Utilisé par ImportProducts::syncProductAllImages()
     * (story hash-images-survit-a-la-purge-et-bloque-le-renvoi, AC2) pour vérifier que le hash
     * composite stocké côté Dolibarr décrit encore un état réellement présent côté Shopify avant
     * de sauter l'envoi : le hash ne prouve que l'état de la SOURCE (Dolibarr), jamais celui de
     * la DESTINATION — une suppression/recréation du produit ou de ses médias côté Shopify laisse
     * le hash intact alors que les images ont disparu.
     *
     * @param string $shopifyProductId Shopify product legacy ID (numeric, sans préfixe gid://)
     * @return int|null Nombre de médias, ou null si le produit est introuvable/erreur (dans ce
     *                   cas l'appelant doit se comporter comme s'il ne pouvait PAS vérifier —
     *                   ne jamais sauter sur une vérification qui a échoué)
     * @since 2.5.5
     */
    public function getProductMediaCount($shopifyProductId)
    {
        $this->log("getProductMediaCount - Fetching Shopify product media count: " . $shopifyProductId, LOG_DEBUG);

        $query = [
            'query' => 'query getProductMediaCount($productId: ID!) {
                product(id: $productId) {
                    mediaCount {
                        count
                    }
                }
            }',
            'variables' => [
                'productId' => 'gid://shopify/Product/' . $shopifyProductId
            ]
        ];

        try {
            $response = $this->executeGraphQL($query);

            if (isset($response->data->product->mediaCount->count)) {
                return (int) $response->data->product->mediaCount->count;
            }

            $this->log("getProductMediaCount - Could not retrieve media count for product " . $shopifyProductId . " (product introuvable ou réponse inattendue)", LOG_WARNING);
            return null;
        } catch (Exception $e) {
            $this->log("getProductMediaCount - Exception: " . $e->getMessage(), LOG_ERR);
            return null;
        }
    }

    /**
     * Check the status of media for a product
     *
     * ⚠️ CONSERVÉE pour compatibilité mais N'EST PLUS APPELÉE par
     * `ImportProducts::waitForMediaToBeReady()` depuis la re-review 3 couches du 27/09/2026 (story
     * apparier-les-images-une-a-une-au-lieu-de-tout-detruire) : elle liste les 50 premiers médias
     * du PRODUIT (`media(first: 50)`, sans pagination), ce qui laissait un identifiant simplement
     * absent de la page sans jamais faire échouer le polling. Remplacée par
     * getMediaStatusByIds() ci-dessous, qui cible exactement les identifiants demandés.
     *
     * @param string $productId Shopify product ID
     * @return object Response from Shopify
     */
    public function checkMediaStatus($productId)
    {
        $query = '
        query CheckMediaStatus($productId: ID!) {
            product(id: $productId) {
                media(first: 50) {
                    nodes {
                        id
                        mediaContentType
                        status
                    }
                }
            }
        }';

        $variables = [
            'productId' =>  'gid://shopify/Product/' . $productId
        ];

        return $this->executeGraphQL(['query' => $query, 'variables' => $variables]);
    }

    /**
     * Récupère le statut FINAL d'un ensemble PRÉCIS d'identifiants de médias, via le champ
     * racine `nodes(ids:)` de l'Admin GraphQL API — remplace checkMediaStatus() dans
     * ImportProducts::waitForMediaToBeReady() (re-review 3 couches 27/09/2026, story
     * apparier-les-images-une-a-une-au-lieu-de-tout-detruire) : checkMediaStatus() listait les 50
     * premiers médias du PRODUIT (`media(first: 50)`, sans pagination) — un produit à plus de 50
     * médias, ou un identifiant simplement absent de cette page (course concurrente, permission),
     * ne remontait AUCUNE erreur, et le polling pouvait croire « tout est prêt » sans jamais avoir
     * vu le statut réel du média concerné.
     *
     * `nodes(ids:)` cible EXACTEMENT les identifiants passés — aucune pagination nécessaire, et un
     * identifiant introuvable revient explicitement à `null` dans le tableau de réponse (jamais
     * silencieusement absent).
     *
     * MEDIUM (re-review 3 couches 27/09/2026) : `nodes(ids:)` est borné à 250 identifiants par
     * appel côté Shopify — découpe en lots d'au plus 200 (même marge que
     * fillInventoryReferenceQuantities(), ~:4071), résultats fusionnés en une seule réponse.
     *
     * @param array $mediaIds IDs Shopify (gid://shopify/MediaImage/...) dont on veut le statut
     * @return object Réponse fusionnée — `$response->data->nodes` (tableau, `null` pour tout ID
     *                introuvable ; chaque entrée non nulle porte `id`, `status`, `mediaContentType`
     *                via le fragment MediaImage)
     * @since 2.6.0
     */
    public function getMediaStatusByIds(array $mediaIds)
    {
        $query = '
        query getMediaStatusByIds($ids: [ID!]!) {
            nodes(ids: $ids) {
                id
                ... on MediaImage {
                    status
                    mediaContentType
                }
            }
        }';

        $allNodes = [];

        foreach (array_chunk(array_values($mediaIds), 200) as $chunk) {
            $variables = [
                'ids' => $chunk,
            ];

            $this->log("getMediaStatusByIds - Fetching status for " . count($chunk) . " media (lot)", LOG_DEBUG);

            $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

            if (isset($response->data->nodes) && is_array($response->data->nodes)) {
                $allNodes = array_merge($allNodes, $response->data->nodes);
            }
        }

        $result = new \stdClass();
        $result->data = new \stdClass();
        $result->data->nodes = $allNodes;

        return $result;
    }

    /**
     * Reorder product media
     *
     * @param string $productId Shopify product ID
     * @param array $mediaIds Array of media IDs in the desired order
     * @return object Response from Shopify
     */
    public function reorderProductMedia($productId, $mediaIds)
    {
        // Define the GraphQL query according to the documentation
        $query = '
        mutation productReorderMedia($id: ID!, $moves: [MoveInput!]!) {
            productReorderMedia(id: $id, moves: $moves) {
                job {
                    id
                }
                mediaUserErrors {
                    field
                    message
                }
            }
        }';

        // Build the moves array with the new positions
        $moves = [];
        foreach ($mediaIds as $index =>  $mediaId) {
            $moves[] = [
                'id' =>  $mediaId,
                'newPosition' =>  (string)($index)
            ];
        }

        $variables = [
            'id' =>  'gid://shopify/Product/' . $productId,
            'moves' =>  $moves
        ];

        $this->log("Reordering " . count($mediaIds) . " media for product " . $productId, LOG_DEBUG);

        return $this->executeGraphQL(['query' => $query, 'variables' => $variables]);
    }

    /**
     * Lit le succès d'une réponse de reorderProductMedia() (productReorderMedia).
     *
     * 2.7.0 (ordre des images propagé à Shopify, D4) : la mutation est asynchrone (elle rend un `job`) et peut échouer de
     * trois façons que l'appelant ne doit pas confondre avec un succès : erreurs GraphQL de niveau racine (`errors`),
     * `mediaUserErrors` non vide, `job` absent (rien n'a été planifié). Statique et sans état : lisible sans client.
     *
     * @param mixed $response Valeur retournée par reorderProductMedia()
     * @return bool true seulement si Shopify a accepté le réordonnancement (job rendu, aucune erreur)
     * @since 2.7.0
     */
    public static function isReorderMediaSuccessful($response)
    {
        if (!is_object($response)) {
            return false;
        }
        if (!empty($response->errors)) {
            return false;
        }
        if (!isset($response->data) || !is_object($response->data)
            || !isset($response->data->productReorderMedia) || !is_object($response->data->productReorderMedia)) {
            return false;
        }
        $payload = $response->data->productReorderMedia;
        if (!empty($payload->mediaUserErrors)) {
            return false;
        }
        return !empty($payload->job) && is_object($payload->job) && !empty($payload->job->id);
    }

    /**
     * Create file from staged upload
     *
     * @param string $resourceUrl The resource URL from staged upload
     * @param string $filename Original filename
     * @param string $altText Alt text for the file (optional)
     * @return object Response from Shopify
     */
    public function fileCreate($resourceUrl, $filename, $altText = null)
    {
        $query = '
        mutation fileCreate($files: [FileCreateInput!]!) {
            fileCreate(files: $files) {
                files {
                    id
                    createdAt
                    fileStatus
                    alt
                    ... on MediaImage {
                        id
                        image {
                            url
                            width
                            height
                        }
                    }
                }
                userErrors {
                    field
                    message
                }
            }
        }';

        $fileInput = [
            'originalSource' => $resourceUrl,
            'filename' => $filename
        ];

        // Add altText if provided
        if ($altText !== null) {
            $fileInput['alt'] = $altText;
        }

        $variables = [
            'files' => [$fileInput]
        ];

        return $this->executeGraphQL(['query' => $query, 'variables' => $variables]);
    }

    /**
     * Get file status for collection image processing
     *
     * @param string $fileId File ID (gid://shopify/MediaImage/XXX)
     * @return object Response from Shopify with file status and image URL
     * @version 2.0.33
     * @since 2.0.33
     */
    public function getFileStatus($fileId)
    {
        $query = '
        query getFileStatus($id: ID!) {
            node(id: $id) {
                ... on MediaImage {
                    id
                    fileStatus
                    alt
                    image {
                        url
                        width
                        height
                    }
                }
            }
        }';

        $variables = [
            'id' => $fileId
        ];

        return $this->executeGraphQL(['query' => $query, 'variables' => $variables]);
    }

    /**
     * Get orders from Shopify
     *
     * @param array $params Parameters for filtering orders
     * @return array Orders data
     */
    /**
     * Get orders from Shopify with optional pagination
     * Unified method for both normal sync and historical import
     *
     * @param array $params Query parameters (created_at_min, created_at_max, financial_status, etc.)
     * @param string|null $cursor Pagination cursor for next page (null for first page)
     * @param int|null $batchSize Number of orders per batch (null uses max_orders_per_sync)
     * @return object Response object with orders array and pageInfo for pagination
     */
    public function getOrdersWithPagination($params = array(), $cursor = null, $batchSize = null)
    {
        $this->log(__METHOD__ . " - Params: " . json_encode($params) . ", Cursor: " . ($cursor ?? 'null') . ", BatchSize: " . ($batchSize ?? 'default'), LOG_DEBUG);
        
        // Build query filters with proper ISO 8601 format
        $queryFilters = [];

        // CORRECTION v2.0.28: Support pour updated_at_min (prioritaire) ou created_at_min
        $dateField = 'created_at';
        $dateValue = null;
        
        if (!empty($params['updated_at_min']) && $params['updated_at_min'] !== '0000-00-00') {
            $dateField = 'updated_at';
            $dateValue = $params['updated_at_min'];
            $this->log("Using updated_at filter (prioritaire pour Bug #80)", LOG_INFO);
        } elseif (!empty($params['created_at_min']) && $params['created_at_min'] !== '0000-00-00') {
            $dateField = 'created_at';
            $dateValue = $params['created_at_min'];
            $this->log("Using created_at filter (legacy)", LOG_INFO);
        }
        
        if ($dateValue) {
            // Handle date formats: "YYYY-MM-DD", "YYYY-MM-DD HH:MM:SS", "YYYY-MM-DDTHH:MM:SS+00:00" (ISO 8601)
            if (strpos($dateValue, 'T') === false && strpos($dateValue, ' ') === false) {
                // Pure date only (YYYY-MM-DD), add time
                $dateValue .= ' 00:00:00';
            }
            $startDateTime = new DateTime($dateValue, new DateTimeZone('UTC'));
            // Enclose the date value in quotes to prevent field parsing issues
            $queryFilters[] = $dateField . ":>='" . $startDateTime->format('Y-m-d\TH:i:s\Z') . "'";
            $this->log("Start date filter: {$dateField}:>='" . $startDateTime->format('Y-m-d\TH:i:s\Z') . "'", LOG_DEBUG);
        }

        if (!empty($params['created_at_max']) && $params['created_at_max'] !== '0000-00-00') {
            // Convert to ISO 8601 format for Shopify GraphQL
            // Handle date formats: "YYYY-MM-DD", "YYYY-MM-DD HH:MM:SS", "YYYY-MM-DDTHH:MM:SS+00:00" (ISO 8601)
            $dateValue = $params['created_at_max'];
            if (strpos($dateValue, 'T') === false && strpos($dateValue, ' ') === false) {
                // Pure date only (YYYY-MM-DD), add end-of-day time
                $dateValue .= ' 23:59:59';
            }
            $endDateTime = new DateTime($dateValue, new DateTimeZone('UTC'));
            // Enclose the date value in quotes to prevent field parsing issues
            $queryFilters[] = "created_at:<='" . $endDateTime->format('Y-m-d\TH:i:s\Z') . "'";
            $this->log("End date filter: created_at:<='" . $endDateTime->format('Y-m-d\TH:i:s\Z') . "'", LOG_DEBUG);
        }

        // Only filter by financial_status if sync_non_paid_orders is not enabled
        // This allows synchronization of orders from marketplaces like Ankorstore with deferred payment
        //
        // Story reglage-commandes-non-payees-ignore-par-les-webhooks (réserve 1 du Validate) :
        // lecture UNIFIÉE avec ShopifyOrderManager::fetchHistoricalOrdersBatch()
        // (shopifyordermanager.class.php ~4880) — StoreSettings::getInt() boutique-aware, avec repli
        // automatique sur la constante globale DOLI2SHOP_SYNC_NON_PAID_ORDERS quand aucun override
        // per-store n'existe (StoreSettings::get(), doc de tête de classe). Avant ce correctif, cette
        // méthode lisait UNIQUEMENT getDolGlobalBool(), jamais boutique-aware même via forStore() :
        // une boutique secondaire activant ce réglage en per-store était ignorée par le rattrapage
        // (getOrdersWithPagination() est le point d'entrée de catchupMissingOrders()).
        require_once dirname(__FILE__) . '/storesettings.class.php';
        $storeSettingsForNonPaidFilter = new StoreSettings($this->db);
        $syncNonPaidOrdersForFilter = (bool) $storeSettingsForNonPaidFilter->getInt($this->getStoreId(), 'SYNC_NON_PAID_ORDERS', 0);
        if (!empty($params['financial_status']) && !$syncNonPaidOrdersForFilter) {
            $queryFilters[] = "financial_status:'" . $params['financial_status'] . "'";
            $this->log("Filtering orders by financial_status: " . $params['financial_status'], LOG_DEBUG);
        } elseif ($syncNonPaidOrdersForFilter) {
            $this->log("Sync non-paid orders enabled - skipping financial_status filter", LOG_INFO);
        }

        $queryString = implode(' AND ', $queryFilters);
        $this->log("GraphQL query filter: " . ($queryString ?: 'none'), LOG_INFO);

        // Determine batch size
        $batchSize = $batchSize ?? (!empty($this->config->max_orders_per_sync) ? (int)$this->config->max_orders_per_sync : 10);

        // CORRECTION v2.0.28: Adapter le sortKey selon le champ de date utilisé
        $sortKey = ($dateField === 'updated_at') ? 'UPDATED_AT' : 'CREATED_AT';
        $this->log("Using sortKey: $sortKey", LOG_DEBUG);

        // Build unified GraphQL query with all necessary fields
        $gqlQuery = <<<GRAPHQL
        query getOrdersUnified(\$first: Int!, \$cursor: String, \$query: String) {
            orders(first: \$first, after: \$cursor, query: \$query, sortKey: $sortKey) {
                edges {
                    node {
                        id
                        name
                        createdAt
                        processedAt
                        cancelledAt
                        currencyCode
                        displayFinancialStatus
                        displayFulfillmentStatus
                        taxesIncluded
                        totalPriceSet {
                            shopMoney {
                                amount
                                currencyCode
                            }
                        }
                        totalTaxSet {
                            shopMoney {
                                amount
                                currencyCode
                            }
                        }
                        subtotalPriceSet {
                            shopMoney {
                                amount
                                currencyCode
                            }
                        }
                        totalDiscountsSet {
                            shopMoney {
                                amount
                                currencyCode
                            }
                        }
                        customer {
                            id
                            firstName
                            lastName
                            email
                            phone
                            defaultAddress {
                                company
                                firstName
                                lastName
                                address1
                                address2
                                city
                                province
                                country
                                countryCodeV2
                                zip
                                phone
                            }
                            emailMarketingConsent {
                                marketingState
                                marketingOptInLevel
                                consentUpdatedAt
                            }
                        }
                        billingAddress {
                            company
                            firstName
                            lastName
                            address1
                            address2
                            city
                            province
                            country
                            countryCodeV2
                            zip
                            phone
                        }
                        shippingAddress {
                            company
                            firstName
                            lastName
                            address1
                            address2
                            city
                            province
                            country
                            countryCodeV2
                            zip
                            phone
                        }
                        discountCodes
                        discountApplications(first: 10) {
                            edges {
                                node {
                                    allocationMethod
                                    targetSelection
                                    targetType
                                    value {
                                        ... on MoneyV2 {
                                            amount
                                            currencyCode
                                        }
                                        ... on PricingPercentageValue {
                                            percentage
                                        }
                                    }
                                }
                            }
                        }
                        lineItems(first: 40) {
                            edges {
                                node {
                                    title
                                    quantity
                                    sku
                                    customAttributes {
                                        key
                                        value
                                    }
                                    product {
                                        id
                                    }
                                    variant {
                                        id
                                    }
                                    originalUnitPriceSet {
                                        shopMoney {
                                            amount
                                            currencyCode
                                        }
                                    }
                                    discountedUnitPriceSet {
                                        shopMoney {
                                            amount
                                            currencyCode
                                        }
                                    }
                                    discountAllocations {
                                        allocatedAmountSet {
                                            shopMoney {
                                                amount
                                                currencyCode
                                            }
                                        }
                                        discountApplication {
                                            allocationMethod
                                            targetSelection
                                            targetType
                                        }
                                    }
                                    taxLines {
                                        rate
                                        priceSet {
                                            shopMoney {
                                                amount
                                                currencyCode
                                            }
                                        }
                                    }
                                }
                            }
                        }
                        shippingLines(first: 5) {
                            edges {
                                node {
                                    title
                                    originalPriceSet {
                                        shopMoney {
                                            amount
                                            currencyCode
                                        }
                                    }
                                    discountedPriceSet {
                                        shopMoney {
                                            amount
                                            currencyCode
                                        }
                                    }
                                    taxLines {
                                        rate
                                        priceSet {
                                            shopMoney {
                                                amount
                                                currencyCode
                                            }
                                        }
                                    }
                                }
                            }
                        }
                        transactions(first: 5) {
                            gateway
                            paymentDetails {
                                ... on CardPaymentDetails {
                                    paymentMethodName
                                }
                                ... on LocalPaymentMethodsPaymentDetails {
                                    paymentMethodName
                                }
                                ... on ShopPayInstallmentsPaymentDetails {
                                    paymentMethodName
                                }
                            }
                        }
                        metafields(first: 250) {
                            pageInfo {
                                hasNextPage
                                endCursor
                            }
                            edges {
                                node {
                                    namespace
                                    key
                                    value
                                    type
                                }
                            }
                        }
                        customAttributes {
                            key
                            value
                        }
                        note
                        tags
                        sourceName
                        email
                    }
                }
                pageInfo {
                    hasNextPage
                    hasPreviousPage
                    startCursor
                    endCursor
                }
            }
        }
        GRAPHQL;

        // Prepare variables for GraphQL execution
        $variables = [
            'first' => $batchSize,
            'query' => $queryString
        ];
        
        if ($cursor) {
            $variables['cursor'] = $cursor;
        }

        $response = $this->executeGraphQL(['query' => $gqlQuery, 'variables' => $variables]);

        // Check for GraphQL errors
        if (isset($response->errors)) {
            $errorMsg = "GraphQL error in getOrdersWithPagination: " . json_encode($response->errors);
            $this->log($errorMsg, LOG_ERR);
            throw new Exception($errorMsg);
        }

        // Return structured response for both simple and paginated usage
        $result = new stdClass();
        
        if (!empty($response->data->orders->edges)) {
            $result->orders = array_map(function ($edge) {
                return $edge->node;
            }, $response->data->orders->edges);
        } else {
            $result->orders = array();
        }

        // Include pagination info for advanced usage with validation
        if (isset($response->data->orders->pageInfo)) {
            $result->pageInfo = $response->data->orders->pageInfo;
            
            // Validate pageInfo has expected boolean values
            if (!isset($result->pageInfo->hasNextPage) || !is_bool($result->pageInfo->hasNextPage)) {
                $this->log("WARNING: pageInfo->hasNextPage is not a valid boolean: " . json_encode($result->pageInfo->hasNextPage), LOG_WARNING);
                $result->pageInfo->hasNextPage = false; // Safe fallback
            }
            
            if (!isset($result->pageInfo->hasPreviousPage) || !is_bool($result->pageInfo->hasPreviousPage)) {
                $this->log("WARNING: pageInfo->hasPreviousPage is not a valid boolean: " . json_encode($result->pageInfo->hasPreviousPage), LOG_WARNING);
                $result->pageInfo->hasPreviousPage = false; // Safe fallback
            }
        } else {
            $this->log("ERROR: Missing pageInfo in GraphQL response", LOG_ERR);
            $result->pageInfo = (object)[
                'hasNextPage' => false,
                'hasPreviousPage' => false,
                'startCursor' => null,
                'endCursor' => null
            ];
        }
        
        $this->log("Retrieved " . count($result->orders) . " orders, hasNextPage: " . json_encode($result->pageInfo->hasNextPage) . ", hasPreviousPage: " . json_encode($result->pageInfo->hasPreviousPage), LOG_INFO);

        return $result;
    }

    /**
     * Récupère TOUS les metafields d'une commande avec pagination automatique
     *
     * CORRECTION v2.1.5: Gestion pagination complète pour éviter perte de données >250 metafields
     *
     * @param string $orderId ID GraphQL de la commande (format: gid://shopify/Order/123456789)
     * @return array Tous les metafields (illimités)
     * @throws Exception En cas d'erreur GraphQL
     * @since 2.1.5
     */
    public function getAllOrderMetafields($orderId)
    {
        $allMetafields = array();
        $hasNextPage = true;
        $cursor = null;
        $pageCount = 0;

        $this->log("Récupération metafields avec pagination pour commande: $orderId", LOG_INFO);

        while ($hasNextPage) {
            $pageCount++;

            $query = <<<GRAPHQL
query getOrderMetafields(\$orderId: ID!, \$cursor: String) {
  order(id: \$orderId) {
    metafields(first: 250, after: \$cursor) {
      pageInfo {
        hasNextPage
        endCursor
      }
      edges {
        node {
          namespace
          key
          value
          type
        }
      }
    }
  }
}
GRAPHQL;

            $variables = ['orderId' => $orderId];
            if ($cursor) {
                $variables['cursor'] = $cursor;
            }

            $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

            // Vérification erreurs GraphQL
            if (isset($response->errors)) {
                $errorMsg = "GraphQL error in getAllOrderMetafields (page $pageCount): " . json_encode($response->errors);
                $this->log($errorMsg, LOG_ERR);
                throw new Exception($errorMsg);
            }

            // Extraction metafields de la page courante
            if (isset($response->data->order->metafields->edges)) {
                $edges = $response->data->order->metafields->edges;
                foreach ($edges as $edge) {
                    $allMetafields[] = $edge->node;
                }

                $this->log("Page $pageCount : " . count($edges) . " metafields récupérés", LOG_DEBUG);

                // Vérification pagination
                $pageInfo = $response->data->order->metafields->pageInfo ?? null;
                if ($pageInfo) {
                    $hasNextPage = $pageInfo->hasNextPage ?? false;
                    $cursor = $pageInfo->endCursor ?? null;
                } else {
                    $this->log("WARNING: pageInfo absent pour getAllOrderMetafields page $pageCount", LOG_WARNING);
                    break;
                }
            } else {
                $this->log("WARNING: Structure GraphQL inattendue pour getAllOrderMetafields page $pageCount", LOG_WARNING);
                break;
            }

            // Sécurité : limite à 100 pages max (25 000 metafields)
            if ($pageCount >= 100) {
                $this->log("ATTENTION: Limite de 100 pages atteinte pour getAllOrderMetafields (orderId: $orderId)", LOG_WARNING);
                break;
            }
        }

        $totalMetafields = count($allMetafields);
        $this->log("Récupération metafields terminée : $totalMetafields metafields sur $pageCount page(s) pour commande $orderId", LOG_INFO);

        return $allMetafields;
    }

    /**
     * Résout l'ID GraphQL d'une commande à partir d'un identifiant libre (#275)
     *
     * Accepte : un gid complet (`gid://shopify/Order/123`), un numéro de commande
     * Shopify (`#1234` ou `1234`) résolu via `orders(query: "name:...")`.
     *
     * @param string $identifier Identifiant saisi par l'admin
     * @return string|null ID GraphQL (gid://shopify/Order/...) ou null si introuvable
     * @since 2.3.0
     */
    public function resolveOrderGid($identifier)
    {
        $identifier = trim((string) $identifier);
        if ($identifier === '') {
            return null;
        }

        // Déjà un gid → tel quel
        if (strpos($identifier, 'gid://shopify/Order/') === 0) {
            return $identifier;
        }

        // Numéro de commande Shopify (name) : normaliser avec le préfixe '#'
        $orderName = ($identifier[0] === '#') ? $identifier : '#' . $identifier;

        $query = <<<GRAPHQL
query resolveOrder(\$query: String!) {
  orders(first: 1, query: \$query) {
    edges {
      node {
        id
        name
      }
    }
  }
}
GRAPHQL;

        $variables = ['query' => 'name:' . $orderName];
        $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

        if (isset($response->errors)) {
            $this->log("resolveOrderGid - GraphQL error: " . json_encode($response->errors), LOG_ERR);
            return null;
        }

        if (!empty($response->data->orders->edges[0]->node->id)) {
            return $response->data->orders->edges[0]->node->id;
        }

        $this->log("resolveOrderGid - Aucune commande trouvée pour '$orderName'", LOG_WARNING);
        return null;
    }

    /**
     * Récupère le JSON brut complet d'une commande Shopify pour le support (#275)
     *
     * Re-fetch en temps réel via GraphQL (jamais REST) : champs commande, adresses,
     * lignes (avec `customAttributes` des apps tierces : bundles, etc.), metafields, note.
     *
     * @param string $identifier Numéro de commande (#1234 / 1234) ou gid GraphQL
     * @return object|null Nœud `order` GraphQL (stdClass) ou null si introuvable/erreur
     * @since 2.3.0
     */
    public function getOrderRawJson($identifier)
    {
        $orderGid = $this->resolveOrderGid($identifier);
        if (empty($orderGid)) {
            $this->error = "Commande introuvable pour l'identifiant fourni";
            return null;
        }

        $query = <<<GRAPHQL
query getOrderForSupport(\$id: ID!) {
  order(id: \$id) {
    id
    name
    createdAt
    updatedAt
    processedAt
    cancelledAt
    closed
    closedAt
    note
    tags
    email
    phone
    currencyCode
    displayFinancialStatus
    displayFulfillmentStatus
    taxesIncluded
    customAttributes { key value }
    totalPriceSet { shopMoney { amount currencyCode } }
    subtotalPriceSet { shopMoney { amount currencyCode } }
    totalShippingPriceSet { shopMoney { amount currencyCode } }
    totalTaxSet { shopMoney { amount currencyCode } }
    totalDiscountsSet { shopMoney { amount currencyCode } }
    customer { id firstName lastName email phone }
    shippingAddress { firstName lastName company address1 address2 city province country countryCodeV2 zip phone }
    billingAddress { firstName lastName company address1 address2 city province country countryCodeV2 zip phone }
    shippingLines(first: 10) {
      edges { node { title originalPriceSet { shopMoney { amount currencyCode } } } }
    }
    lineItems(first: 250) {
      edges {
        node {
          id
          name
          sku
          quantity
          variantTitle
          vendor
          customAttributes { key value }
          originalUnitPriceSet { shopMoney { amount currencyCode } }
          discountedUnitPriceSet { shopMoney { amount currencyCode } }
          product { id }
          variant { id }
          taxLines { title rate priceSet { shopMoney { amount currencyCode } } }
        }
      }
    }
    metafields(first: 100) {
      edges { node { namespace key value type } }
    }
  }
}
GRAPHQL;

        $response = $this->executeGraphQL(['query' => $query, 'variables' => ['id' => $orderGid]]);

        if (isset($response->errors)) {
            $this->error = "Erreur GraphQL lors de la récupération de la commande";
            $this->log("getOrderRawJson - GraphQL error: " . json_encode($response->errors), LOG_ERR);
            return null;
        }

        if (empty($response->data->order)) {
            $this->error = "Commande $orderGid introuvable côté Shopify";
            $this->log("getOrderRawJson - Réponse vide pour $orderGid", LOG_WARNING);
            return null;
        }

        return $response->data->order;
    }

    /**
     * Vrai si la dernière résolution d'identifiant produit s'est arrêtée sur une erreur GraphQL
     * (et non sur une absence de résultat) : permet à getProductRawJson() de ne pas annoncer
     * « cherché par SKU, titre et ID » alors qu'une recherche n'a pas pu avoir lieu.
     *
     * @var bool
     */
    private $productResolveGraphQlFailed = false;

    /**
     * Résout l'identifiant produit fourni par l'admin vers un gid GraphQL Shopify.
     *
     * Accepte : gid (`gid://shopify/Product/123`), ID numérique, SKU de variante, ou titre produit.
     *
     * Ordre pour un identifiant NON numérique : SKU de variante, puis titre.
     * Ordre pour un identifiant ENTIÈREMENT numérique (66-2) : SKU de variante EXACT (comparaison
     * stricte de chaînes, zéros de tête conservés), puis titre, puis — seulement si l'identifiant ne
     * commence pas par « 0 » (un ID Shopify ne commence jamais par 0) — gid produit par ID. Un SKU
     * numérique n'est donc jamais pris pour un identifiant ; en cas de collision SKU/ID, le SKU gagne.
     * La longueur n'est jamais un critère (un SKU peut être un EAN de 13 chiffres).
     * Une erreur GraphQL sur une recherche renvoie null (pas de repli silencieux sur l'ID).
     *
     * @param string $identifier gid / ID numérique / SKU variante / titre produit
     * @return string|null gid produit ou null si introuvable/erreur
     * @since 2.3.0
     */
    public function resolveProductGid($identifier)
    {
        $this->productResolveGraphQlFailed = false;
        $identifier = trim((string) $identifier);
        if ($identifier === '') {
            return null;
        }

        // Déjà un gid → tel quel
        if (strpos($identifier, 'gid://shopify/Product/') === 0) {
            return $identifier;
        }

        $isNumeric = ctype_digit($identifier);

        $query = <<<GRAPHQL
query resolveProduct(\$query: String!) {
  products(first: 1, query: \$query) {
    edges { node { id } }
  }
}
GRAPHQL;

        // Échapper pour la SYNTAXE de recherche Shopify (guillemets / backslash) puis encadrer
        // de guillemets : neutralise les opérateurs (AND/OR, parenthèses, ':') dans l'identifiant.
        $safe = str_replace(array('\\', '"'), array('\\\\', '\\"'), $identifier);

        if ($isNumeric) {
            // 1) SKU de variante EXACT : products(query:) ne renvoie que l'id, donc impossible de
            //    distinguer « 00513 » de « 513 » ; productVariants renvoie le sku à comparer.
            $variantQuery = <<<GRAPHQL
query resolveProductByNumericSku(\$query: String!, \$after: String) {
  productVariants(first: 50, after: \$after, query: \$query) {
    edges { node { id sku product { id } } }
    pageInfo { hasNextPage endCursor }
  }
}
GRAPHQL;
            // Le filtre sku: de Shopify peut être tokenisé (« 42285-XL » contient « 42285 ») : la variante
            // exacte peut se trouver au-delà de la première page. Pagination pageInfo/cursor, arrêt dès
            // la variante exacte, plafond de pages.
            $maxVariantPages = 5;
            $afterCursor = null;
            for ($variantPage = 1; $variantPage <= $maxVariantPages; $variantPage++) {
                $response = $this->executeGraphQL(['query' => $variantQuery, 'variables' => ['query' => 'sku:"' . $safe . '"', 'after' => $afterCursor]]);
                if (!$this->isUsableGraphQlResponse($response)) {
                    return $this->failProductResolve($response);
                }
                $variantConnection = isset($response->data->productVariants) ? $response->data->productVariants : null;
                $variantEdges = isset($variantConnection->edges) && is_array($variantConnection->edges) ? $variantConnection->edges : array();
                foreach ($variantEdges as $variantEdge) {
                    $variantNode = isset($variantEdge->node) ? $variantEdge->node : null;
                    if ($variantNode && isset($variantNode->sku) && (string) $variantNode->sku === $identifier
                        && !empty($variantNode->product->id)) {
                        return $variantNode->product->id;
                    }
                }
                $hasNextPage = !empty($variantConnection->pageInfo->hasNextPage) && !empty($variantConnection->pageInfo->endCursor);
                if (!$hasNextPage) {
                    break;
                }
                if ($variantPage === $maxVariantPages) {
                    $this->log("resolveProductGid - Plafond de $maxVariantPages pages de variantes atteint pour la recherche SKU '$identifier' : recherche interrompue", LOG_WARNING);
                    break;
                }
                $afterCursor = $variantConnection->pageInfo->endCursor;
            }

            // 2) Titre
            $response = $this->executeGraphQL(['query' => $query, 'variables' => ['query' => 'title:"' . $safe . '"']]);
            if (!$this->isUsableGraphQlResponse($response)) {
                return $this->failProductResolve($response);
            }
            if (!empty($response->data->products->edges[0]->node->id)) {
                return $response->data->products->edges[0]->node->id;
            }

            // 3) Dernier recours : ID produit (jamais si zéro initial : ce n'est pas un ID Shopify).
            //    L'existence est vérifiée par le product(id:) de getProductRawJson().
            if ($identifier[0] !== '0') {
                return 'gid://shopify/Product/' . $identifier;
            }

            $this->log("resolveProductGid - Aucun produit trouvé pour '$identifier'", LOG_WARNING);
            return null;
        }

        // 1) Recherche par SKU de variante, puis 2) par titre
        foreach (array('sku:"' . $safe . '"', 'title:"' . $safe . '"') as $searchQuery) {
            $response = $this->executeGraphQL(['query' => $query, 'variables' => ['query' => $searchQuery]]);

            if (!$this->isUsableGraphQlResponse($response)) {
                return $this->failProductResolve($response);
            }

            if (!empty($response->data->products->edges[0]->node->id)) {
                return $response->data->products->edges[0]->node->id;
            }
        }

        $this->log("resolveProductGid - Aucun produit trouvé pour '$identifier'", LOG_WARNING);
        return null;
    }

    /**
     * Réponse GraphQL exploitable : objet, sans `errors`, avec un nœud `data`.
     *
     * @param mixed $response Réponse de executeGraphQL()
     * @return bool
     */
    private function isUsableGraphQlResponse($response)
    {
        return is_object($response) && !isset($response->errors) && isset($response->data) && is_object($response->data);
    }

    /**
     * Échec technique de résolution (erreur GraphQL, réponse nulle ou sans data) : drapeau + log + null.
     *
     * @param mixed $response Réponse reçue
     * @return null
     */
    private function failProductResolve($response)
    {
        $this->productResolveGraphQlFailed = true;
        $detail = is_object($response) && isset($response->errors) ? json_encode($response->errors) : 'réponse vide ou sans data';
        $this->log("resolveProductGid - GraphQL error: " . $detail, LOG_ERR);
        return null;
    }

    /**
     * Message d'échec pour un identifiant entièrement numérique (SKU, titre puis ID cherchés).
     *
     * @param string $identifier Identifiant saisi (chiffres uniquement, donc sans risque d'affichage)
     * @return string
     */
    private function numericProductNotFoundMessage($identifier)
    {
        return $this->translateProductExportMessage(
            'ProductJsonExportNotFoundNumeric',
            "No product matches \"$identifier\" (searched as variant SKU, title, then product ID).",
            $identifier
        );
    }

    /**
     * Message traduit via $langs (clé de langue), repli anglais si $langs est absent.
     *
     * @param string $langKey  Clé de langue
     * @param string $fallback Message anglais de repli
     * @param string $argument Argument %s optionnel
     * @return string
     */
    private function translateProductExportMessage($langKey, $fallback, $argument = '')
    {
        global $langs;
        if (is_object($langs) && method_exists($langs, 'trans')) {
            return $langs->trans($langKey, $argument);
        }
        return $fallback;
    }

    /**
     * Récupère le JSON brut complet d'un produit Shopify pour le support (Story 33.2, #275).
     *
     * Re-fetch en temps réel via GraphQL (jamais REST) : champs produit, options, variantes
     * (avec inventaire, options sélectionnées, metafields), media, tags, metafields produit.
     *
     * @param string $identifier gid / ID numérique / SKU variante / titre produit
     * @return object|null Nœud `product` GraphQL (stdClass) ou null si introuvable/erreur
     * @since 2.3.0
     */
    public function getProductRawJson($identifier)
    {
        $productGid = $this->resolveProductGid($identifier);
        $numericIdentifier = ctype_digit(trim((string) $identifier));
        if (empty($productGid)) {
            $this->error = ($numericIdentifier && !$this->productResolveGraphQlFailed)
                ? $this->numericProductNotFoundMessage(trim((string) $identifier))
                : ($this->productResolveGraphQlFailed
                    ? $this->translateProductExportMessage('ProductJsonExportResolveError', 'GraphQL error while resolving the product identifier.')
                    : $this->translateProductExportMessage('ProductJsonExportIdentifierNotFound', 'No product found for the given identifier.'));
            return null;
        }

        $query = <<<GRAPHQL
query getProductForSupport(\$id: ID!) {
  product(id: \$id) {
    id
    legacyResourceId
    title
    handle
    status
    productType
    vendor
    tags
    createdAt
    updatedAt
    publishedAt
    descriptionHtml
    options { id name position optionValues { id name } }
    media(first: 50) {
      edges { node {
        mediaContentType
        ... on MediaImage { id image { url altText } }
        ... on Video { id sources { url mimeType } }
        ... on ExternalVideo { id host originUrl }
        ... on Model3d { id sources { url mimeType } }
      } }
    }
    metafields(first: 100) {
      edges { node { namespace key value type } }
    }
    variants(first: 250) {
      edges {
        node {
          id
          legacyResourceId
          title
          sku
          barcode
          price
          compareAtPrice
          inventoryQuantity
          inventoryPolicy
          selectedOptions { name value }
          inventoryItem {
            id
            tracked
            harmonizedSystemCode
            countryCodeOfOrigin
            measurement { weight { value unit } }
          }
          metafields(first: 50) { edges { node { namespace key value type } } }
        }
      }
    }
  }
}
GRAPHQL;

        $response = $this->executeGraphQL(['query' => $query, 'variables' => ['id' => $productGid]]);

        if (isset($response->errors)) {
            $this->error = "Erreur GraphQL lors de la récupération du produit";
            $this->log("getProductRawJson - GraphQL error: " . json_encode($response->errors), LOG_ERR);
            return null;
        }

        if (empty($response->data->product)) {
            $this->error = $numericIdentifier
                ? $this->numericProductNotFoundMessage(trim((string) $identifier))
                : "Produit $productGid introuvable côté Shopify";
            $this->log("getProductRawJson - Réponse vide pour $productGid", LOG_WARNING);
            return null;
        }

        return $response->data->product;
    }

    /**
     * Legacy method for backward compatibility
     * Wraps getOrdersWithPagination() to maintain existing behavior
     *
     * @param array $params Parameters for filtering orders
     * @return array Orders data (simple array for compatibility)
     */
    public function getOrders($params = array())
    {
        $this->log(__METHOD__ . " - Legacy wrapper called", LOG_DEBUG);
        
        $result = $this->getOrdersWithPagination($params);
        
        // Return simple array for backward compatibility
        return $result->orders;
    }

    // ==========================================================
    // COLLECTIONS MANAGEMENT - Added in v2.0.26
    // ==========================================================

    /**
     * Create a new collection in Shopify
     *
     * @param array $collectionData Collection data for creation
     * @return object Response from Shopify
     * @since 2.0.26
     */
    public function collectionCreate($collectionData)
    {
        $this->log(__METHOD__ . " - Creating collection: " . ($collectionData['title'] ?? 'Unknown'), LOG_INFO);

        $mutation = 'mutation collectionCreate($input: CollectionInput!) {
            collectionCreate(input: $input) {
                collection {
                    id
                    title
                    handle
                    legacyResourceId
                    updatedAt
                }
                userErrors {
                    field
                    message
                }
            }
        }';

        $variables = ['input' => $collectionData];

        $response = $this->executeGraphQL(['query' => $mutation, 'variables' => $variables]);

        if (!empty($response->data->collectionCreate->userErrors)) {
            $this->log(__METHOD__ . " - Collection creation errors: " . json_encode($response->data->collectionCreate->userErrors), LOG_ERR);
        } else {
            $this->log(__METHOD__ . " - Collection created successfully: ID " . ($response->data->collectionCreate->collection->legacyResourceId ?? 'Unknown'), LOG_INFO);
        }

        return $response;
    }

    /**
     * Update an existing Shopify collection
     *
     * @param string $collectionId Collection ID to update
     * @param array $collectionData Collection data for update
     * @return object Response from Shopify
     * @since 2.0.33
     */
    public function updateCollection($collectionId, $collectionData)
    {
        $this->log(__METHOD__ . " - Updating collection ID: " . $collectionId . " with title: " . ($collectionData['title'] ?? 'Unknown'), LOG_INFO);

        $mutation = 'mutation collectionUpdate($input: CollectionInput!) {
            collectionUpdate(input: $input) {
                collection {
                    id
                    title
                    handle
                    legacyResourceId
                    description
                    image {
                        id
                        url
                    }
                }
                userErrors {
                    field
                    message
                }
            }
        }';

        // Add the collection ID to the input data
        $collectionData['id'] = 'gid://shopify/Collection/' . $collectionId;
        $variables = ['input' => $collectionData];

        $response = $this->executeGraphQL(['query' => $mutation, 'variables' => $variables]);

        if (!empty($response->data->collectionUpdate->userErrors)) {
            $this->log(__METHOD__ . " - Collection update errors: " . json_encode($response->data->collectionUpdate->userErrors), LOG_ERR);
        } else {
            $this->log(__METHOD__ . " - Collection updated successfully: " . ($collectionData['title'] ?? 'Unknown'), LOG_INFO);
        }

        return $response;
    }

    /**
     * Get collection details including type (SMART or MANUAL)
     *
     * Story 51-2 (T2) : lit `ruleSet` ET `sources` (nouveau modèle `Collection.sources`).
     * Story 66-7 : lit en plus le DÉTAIL des sources, `... on CollectionConditionsSource {
     * inclusion { conditions { __typename } } exclusion { conditions { __typename } } }` : une collection MANUELLE à laquelle un produit
     * a été ajouté à la main porte une `CollectionConditionsSource` dont `inclusion.conditions`
     * est VIDE et `ruleSet` null (preuve T0 du 06/10/2026) — la seule présence du type de source
     * ne distingue donc rien.
     *
     * Trois niveaux de requête, du plus riche au plus pauvre, avec repli MÉMORISÉ PAR BOUTIQUE :
     *  - `detail`  : ruleSet + sources + inclusion.conditions + exclusion.conditions ;
     *  - `sources` : ruleSet + sources { __typename } (détail refusé par Shopify) ;
     *  - `none`    : ruleSet seul (champ `sources` indisponible, story 51-2).
     * L'objet retourné porte `detailLevel` (propriété locale, non Shopify) pour que
     * getCollectionKind() sache ce qui a réellement été lu. Aucune exception ne remonte.
     *
     * @param string $collectionId The collection ID (legacy resource ID)
     * @return object|null Collection details or null if not found
     * @since 2.0.31
     * @version     2.6.10 Story 66-7 : détail des sources (inclusion.conditions) + repli par boutique
     */
    public function getCollectionDetails($collectionId)
    {
        $variables = [
            'id' => 'gid://shopify/Collection/' . $collectionId
        ];

        $storeKey = $this->sourcesFieldScopeKey();

        if (!empty(self::$sourcesFieldUnsupported[$storeKey])) {
            $level = 'none';
        } elseif (!empty(self::$sourcesDetailUnsupported[$storeKey])) {
            $level = 'sources';
        } elseif (!empty(self::$sourcesExclusionUnsupported[$storeKey])) {
            $level = 'inclusion';
        } else {
            $level = 'detail';
        }

        $response = null;
        // Au plus 4 requêtes (detail -> inclusion -> sources -> none), chaque niveau n'étant rejoué qu'une fois.
        for ($attempt = 0; $attempt < 4; $attempt++) {
            try {
                $response = $this->executeGraphQL([
                    'query' => $this->buildCollectionDetailsQuery($level),
                    'variables' => $variables
                ]);
            } catch (Exception $e) {
                // Jamais d'exception jusqu'à l'appelant : null = collection traitée MANUAL
                // (repli 51-2), aucun retry sur une exception réseau/config.
                $this->log(__METHOD__ . " - Exception GraphQL (niveau " . $level . "): " . $e->getMessage() . " — abandon, retour null (traité comme collection manuelle)", LOG_WARNING);
                return null;
            }

            if ($level !== 'none' && $this->isUndefinedFieldError($response, 'sources')) {
                // Mémorisation par process ET par boutique (51-2) — jamais globale.
                self::$sourcesFieldUnsupported[$storeKey] = true;
                $this->log(__METHOD__ . " - Champ 'sources' indisponible (scope read_products manquant ou régression schéma) — repli sur ruleSet seul pour le reste du process (boutique " . $storeKey . ")", LOG_WARNING);
                $level = 'none';
                continue;
            }

            if ($level === 'detail' && $this->isSourcesDetailError($response) && $this->isExclusionOnlyDetailError($response)) {
                // Re-review LOW-N2 : seul `exclusion` est refusé, l'inclusion reste lisible.
                self::$sourcesExclusionUnsupported[$storeKey] = true;
                $this->log(__METHOD__ . " - Détail d'exclusion (exclusion.conditions) refusé par Shopify — repli sur inclusion.conditions seule pour le reste du process (boutique " . $storeKey . ") : une inclusion sans condition restera 'unknown' (ni gel certain ni requalification), jamais manuelle certaine", LOG_WARNING);
                $level = 'inclusion';
                continue;
            }

            if (($level === 'detail' || $level === 'inclusion') && $this->isSourcesDetailError($response)) {
                self::$sourcesDetailUnsupported[$storeKey] = true;
                $this->log(__METHOD__ . " - Détail des sources (inclusion.conditions) refusé par Shopify — repli sur sources { __typename } seul pour le reste du process (boutique " . $storeKey . ") : une CollectionConditionsSource sans détail est classée 'unknown' (adoption gelée, aucun produit ajouté par prudence), jamais manuelle certaine ni automatique par défaut", LOG_WARNING);
                $level = 'sources';
                continue;
            }

            break;
        }

        if (!empty($response->data->collection)) {
            $collection = $response->data->collection;
            $collection->detailLevel = $level;
            return $collection;
        }

        return null;
    }

    /**
     * Requête getCollectionDetails() au niveau de détail demandé ('detail'|'sources'|'none').
     *
     * @param string $level Niveau de détail
     * @return string Requête GraphQL
     * @since 2.6.1
     */
    private function buildCollectionDetailsQuery($level)
    {
        $sourcesBlock = '';
        if ($level === 'inclusion') {
            $sourcesBlock = 'sources {
                    __typename
                    ... on CollectionConditionsSource {
                        inclusion {
                            conditions {
                                __typename
                            }
                        }
                    }
                }';
        } elseif ($level === 'detail') {
            $sourcesBlock = 'sources {
                    __typename
                    ... on CollectionConditionsSource {
                        inclusion {
                            conditions {
                                __typename
                            }
                        }
                        exclusion {
                            conditions {
                                __typename
                            }
                        }
                    }
                }';
        } elseif ($level === 'sources') {
            $sourcesBlock = 'sources {
                    __typename
                }';
        }

        return 'query getCollectionDetails($id: ID!) {
            collection(id: $id) {
                id
                title
                handle
                legacyResourceId
                ruleSet {
                    appliedDisjunctively
                    rules {
                        column
                        condition
                        relation
                    }
                }
                ' . $sourcesBlock . '
                sortOrder
            }
        }';
    }

    /**
     * Story 66-7 : la réponse porte-t-elle un refus GraphQL visant le DÉTAIL des sources
     * (`inclusion`, `conditions`, fragment `CollectionConditionsSource`) ? Champ/type inconnu,
     * sélection invalide ou argument refusé, pour la version d'API ou le scope de la boutique.
     * Une erreur sans rapport (throttle, interne) ne déclenche PAS de repli mémorisé.
     *
     * @param object|null $response Réponse GraphQL décodée
     * @return bool True si le détail des sources est refusé
     * @since 2.6.1
     */
    private function isSourcesDetailError($response)
    {
        if (empty($response) || empty($response->errors) || !is_array($response->errors)) {
            return false;
        }

        $detailTokens = ['inclusion', 'exclusion', 'conditions', 'CollectionConditionsSource'];
        $schemaCodes = ['undefinedfield', 'undefinedtype', 'selectionmismatch', 'argumentnotaccepted', 'argumentliteralsincompatible', 'invalidtype'];

        foreach ($response->errors as $gqlError) {
            $code = strtolower((string) ($gqlError->extensions->code ?? ''));
            $message = (string) ($gqlError->message ?? '');
            $fieldName = (string) ($gqlError->extensions->fieldName ?? '');
            $typeName = (string) ($gqlError->extensions->typeName ?? '');

            if (in_array($fieldName, $detailTokens, true) || in_array($typeName, $detailTokens, true)) {
                return true;
            }

            $isSchemaError = in_array($code, $schemaCodes, true)
                || stripos($message, "doesn't exist on type") !== false
                || stripos($message, 'Selections can\'t be made') !== false;

            if ($isSchemaError) {
                foreach ($detailTokens as $token) {
                    if (stripos($message, $token) !== false) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Re-review 66-7 (LOW-N2) : le refus de détail ne vise-t-il QUE `exclusion` ? Chaque erreur
     * de détail doit désigner `exclusion` (fieldName/typeName, ou message citant « exclusion » et
     * pas « inclusion »). Un refus mixte ou portant sur l'inclusion descend au niveau `sources`.
     *
     * @param object|null $response Réponse GraphQL décodée
     * @return bool True si seules des erreurs sur `exclusion` sont présentes
     * @since 2.6.1
     */
    private function isExclusionOnlyDetailError($response)
    {
        if (empty($response) || empty($response->errors) || !is_array($response->errors)) {
            return false;
        }

        $found = false;
        foreach ($response->errors as $gqlError) {
            $single = (object) ['errors' => [$gqlError]];
            if (!$this->isSourcesDetailError($single)) {
                continue;
            }
            $found = true;
            $message = (string) ($gqlError->message ?? '');
            $fieldName = (string) ($gqlError->extensions->fieldName ?? '');
            $typeName = (string) ($gqlError->extensions->typeName ?? '');
            $isExclusion = $fieldName === 'exclusion' || $typeName === 'exclusion'
                || (stripos($message, 'exclusion') !== false && stripos($message, 'inclusion') === false);
            if (!$isExclusion) {
                return false;
            }
        }

        return $found;
    }

    /**
     * Détecte une erreur GraphQL de type "champ inconnu" (undefinedField) portant sur
     * le champ donné, dans une réponse GraphQL décodée (objet contenant ->errors[]).
     *
     * Story 51-2 (T2.2) : garde-fou bon marché pour le fallback `sources` de
     * getCollectionDetails() — reste utile en cas de scope non accordé ou de régression
     * future du schéma, sans que le champ soit strictement en "preview" (déjà tranché).
     *
     * @param object|null $response Réponse GraphQL décodée (ou null si exception réseau)
     * @param string      $fieldName Nom du champ GraphQL à surveiller (ex. 'sources')
     * @return bool True si une erreur undefinedField concernant ce champ est présente
     * @since 2.4.0
     */
    private function isUndefinedFieldError($response, $fieldName)
    {
        if (empty($response) || empty($response->errors) || !is_array($response->errors)) {
            return false;
        }

        foreach ($response->errors as $gqlError) {
            $code = $gqlError->extensions->code ?? '';
            $message = $gqlError->message ?? '';

            if (strcasecmp((string) $code, 'undefinedField') === 0) {
                // Code Review LOW : matcher en priorité extensions.fieldName (donnée structurée
                // et précise fournie par Shopify), avant le repli texte sur le message libre.
                $extFieldName = $gqlError->extensions->fieldName ?? null;
                if ($extFieldName !== null) {
                    if ((string) $extFieldName === $fieldName) {
                        return true;
                    }
                    // extensions.fieldName renseigné mais ne correspond pas au champ surveillé :
                    // donnée fiable, pas la peine de retomber sur le message texte pour CE champ.
                    continue;
                }

                // Repli message : certains messages Shopify ne portent pas extensions.fieldName
                if (stripos($message, $fieldName) !== false) {
                    return true;
                }
            }

            // Fallback texte générique : certains messages Shopify ne portent pas extensions.code
            if (stripos($message, $fieldName) !== false && stripos($message, "doesn't exist on type") !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Classe une collection : 'smart' (automatique), 'manual' (certain) ou 'unknown'
     * (information absente ou insuffisante — collection introuvable, exception, détail refusé).
     *
     * Story 66-7 — critère tranché par la preuve T0 (réponses GraphQL réelles du 06/10/2026) :
     * SMART ssi `ruleSet.rules` non vide OU au moins une entrée dans `inclusion.conditions` OU
     * dans `exclusion.conditions` d'une `CollectionConditionsSource` OU une
     * `CollectionSubCollectionsSource`. Une `CollectionConditionsSource` à conditions VIDES (des
     * deux côtés) est une collection MANUELLE (sélection à la main) — c'était le faux positif qui
     * laissait des collections vides chez un client. Une collection qui n'a QUE des conditions
     * d'exclusion est automatique (review 4 couches, LOW-2) : jamais 'manual' certain.
     *
     * 'manual' n'est retourné que sur preuve (détail lu au niveau `detail`, ou `sources` sans
     * aucune source) : la requalification de mappings (T5) ne doit jamais s'appuyer sur un
     * défaut. Tout le reste est 'unknown'.
     *
     * @param string $collectionId The collection ID (legacy resource ID)
     * @return string 'smart'|'manual'|'unknown'
     * @since 2.6.1
     */
    public function getCollectionKind($collectionId)
    {
        $classification = $this->classifyCollection($collectionId);

        return $classification['kind'];
    }

    /**
     * Classement détaillé d'une collection : `kind` (voir getCollectionKind()) et
     * `undetailedConditionsSource` — true si une `CollectionConditionsSource` figure dans la
     * réponse SANS que ses conditions aient pu être lues (détail des sources refusé par Shopify).
     * Une telle collection est peut-être automatique : l'adoption par titre doit alors rester
     * prudente (review 4 couches, MEDIUM-1), alors que l'ajout de produits garde sa règle
     * (unknown = tentative d'ajout, userErrors rattrapées).
     *
     * @param string $collectionId The collection ID (legacy resource ID)
     * @return array{kind:string,undetailedConditionsSource:bool}
     * @since 2.6.1
     */
    public function classifyCollection($collectionId)
    {
        $collection = $this->getCollectionDetails($collectionId);

        if (!$collection) {
            $this->log(__METHOD__ . " - Collection not found: " . $collectionId, LOG_WARNING);
            return ['kind' => 'unknown', 'undetailedConditionsSource' => false];
        }

        $level = $collection->detailLevel ?? 'none';
        $rulesCount = (!empty($collection->ruleSet) && !empty($collection->ruleSet->rules) && is_array($collection->ruleSet->rules))
            ? count($collection->ruleSet->rules) : 0;

        $sourceTypes = [];
        $conditionsCounts = [];
        $hasSubCollections = false;
        $hasConditions = false;
        $conditionsDetailMissing = false;
        $sourcesList = (!empty($collection->sources) && is_array($collection->sources)) ? $collection->sources : [];

        foreach ($sourcesList as $source) {
            $typename = (string) ($source->__typename ?? '');
            $sourceTypes[] = $typename;
            if ($typename === 'CollectionSubCollectionsSource') {
                $hasSubCollections = true;
            } elseif ($typename === 'CollectionConditionsSource') {
                $inclusion = $source->inclusion->conditions ?? null;
                $exclusion = $source->exclusion->conditions ?? null;
                $inclusionCount = is_array($inclusion) ? count($inclusion) : null;
                $exclusionCount = is_array($exclusion) ? count($exclusion) : null;
                if (($inclusionCount !== null && $inclusionCount > 0) || ($exclusionCount !== null && $exclusionCount > 0)) {
                    $hasConditions = true;
                } elseif ($inclusionCount === null || $exclusionCount === null) {
                    $conditionsDetailMissing = true;
                }
                $conditionsCounts[] = ($inclusionCount === null ? 'n/a' : $inclusionCount) . '/' . ($exclusionCount === null ? 'n/a' : $exclusionCount);
            }
        }

        if ($rulesCount > 0 || $hasConditions || $hasSubCollections) {
            $kind = 'smart';
        } elseif ($level === 'detail' && !$conditionsDetailMissing) {
            $kind = 'manual';
        } elseif (($level === 'sources' || $level === 'inclusion') && empty($sourcesList)) {
            $kind = 'manual';
        } else {
            $kind = 'unknown';
        }

        // Journal DEBUG du détail des sources : types, nombre de conditions (inclusion/exclusion),
        // ruleSet — IDs seulement (ni titre ni valeur de condition).
        $this->log(__METHOD__ . " - Collection " . $collectionId . " sources: [" . implode(',', $sourceTypes) . "] conditions (incl/excl): [" . implode(',', $conditionsCounts) . "] ruleSet.rules: " . $rulesCount . " ruleSet present: " . (!empty($collection->ruleSet) ? 'yes' : 'no') . " detail: " . $level . " => " . $kind, LOG_DEBUG);

        return ['kind' => $kind, 'undetailedConditionsSource' => ($kind === 'unknown' && $conditionsDetailMissing)];
    }

    /**
     * Check if collection is a Smart Collection (automatic)
     *
     * Story 51-2 : repli MANUAL en cas d'incertitude. Story 66-7 : critère affiné, voir
     * getCollectionKind() — seul 'smart' retourne true ; 'manual' ET 'unknown' retournent false
     * (un faux négatif est rattrapé par les userErrors de collectionAddProducts(), un faux
     * positif bloquait silencieusement l'ajout des produits).
     *
     * @param string $collectionId The collection ID (legacy resource ID)
     * @return bool True if Smart Collection, false if Manual Collection
     * @since 2.0.31
     * @version     2.6.10 Story 66-7 : CollectionConditionsSource sans condition = MANUAL
     */
    public function isSmartCollection($collectionId)
    {
        $kind = $this->getCollectionKind($collectionId);
        $isSmartCollection = ($kind === 'smart');

        $this->log(__METHOD__ . " - Collection " . $collectionId . " type: " . ($isSmartCollection ? "SMART (automatic)" : "MANUAL" . ($kind === 'unknown' ? " (default, detail unavailable)" : "")), LOG_INFO);

        return $isSmartCollection;
    }

    /**
     * Story 66-7 : une liste de userErrors de collectionAddProducts() désigne-t-elle une collection
     * automatique ? Le texte exact n'est pas documenté par Shopify : détection limitée aux
     * formulations de refus d'ajout à une collection automatique — le message doit parler d'une
     * « collection » ET la qualifier de smart / automated / automatic / rule-based. Les mots
     * génériques « condition » et « rule » seuls sont exclus (review 4 couches, LOW-1) : un
     * userError sans rapport (« condition not met », « rule violated ») ne doit pas être présenté
     * au client comme « collection automatique ». Indice de journalisation et de message, JAMAIS
     * un classement à persister.
     *
     * @param mixed $userErrors userErrors décodées (array d'objets) ou null
     * @return bool True si un message évoque une collection automatique
     * @since 2.6.1
     */
    public static function userErrorsIndicateSmartCollection($userErrors)
    {
        if (empty($userErrors) || !is_array($userErrors)) {
            return false;
        }

        foreach ($userErrors as $userError) {
            $message = (string) (is_object($userError) ? ($userError->message ?? '') : (is_array($userError) ? ($userError['message'] ?? '') : ''));
            if (preg_match('/\bcollections?\b/i', $message)
                && preg_match('/\b(smart|automated|automatic|automatically|rule[- ]based)\b/i', $message)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Add products to a collection (only works with Manual collections)
     *
     * @param string $collectionId The collection ID (legacy resource ID)
     * @param array $productIds Array of product IDs to add
     * @return object GraphQL response
     * @since 2.0.26
     * @version     2.0.33 Added Smart Collection detection to prevent errors
     */
    public function collectionAddProducts($collectionId, $productIds)
    {
        $this->log(__METHOD__ . " - Adding " . count($productIds) . " products to collection: " . $collectionId, LOG_INFO);

        // Check if this is a Smart Collection first. Re-review 66-7 (MEDIUM-N1) : on classe UNE fois,
        // et une CollectionConditionsSource sans détail lisible bloque aussi l'ajout (prudence :
        // Shopify accepte l'ajout manuel sur une collection à conditions, ce que le module ne veut pas).
        $classification = $this->classifyCollection($collectionId);
        $isSmartCollection = ($classification['kind'] === 'smart');
        $this->log(__METHOD__ . " - Collection " . $collectionId . " type: " . ($isSmartCollection ? "SMART (automatic)" : "MANUAL" . ($classification['kind'] === 'unknown' ? " (default, detail unavailable)" : "")), LOG_INFO);

        if (!$isSmartCollection && !empty($classification['undetailedConditionsSource'])) {
            $this->log(__METHOD__ . " - Collection " . $collectionId . " : source de conditions dont le détail est illisible (Shopify refuse la lecture des conditions) — peut-être gérée par des conditions, par prudence aucun produit n'est ajouté (" . count($productIds) . " product(s) NOT added)", LOG_WARNING);

            return (object) [
                'data' => (object) [
                    'collectionAddProducts' => (object) [
                        'skipped' => self::COLLECTION_ADD_SKIPPED_UNREADABLE,
                        'collection' => (object) [
                            'id' => 'gid://shopify/Collection/' . $collectionId,
                            'title' => 'Conditions unreadable (not fed)',
                            'productsCount' => (object) ['count' => 'unknown']
                        ],
                        'userErrors' => []
                    ]
                ]
            ];
        }

        if ($isSmartCollection) {
            $this->log(__METHOD__ . " - Collection " . $collectionId . " is a Smart Collection - skipping manual product addition (" . count($productIds) . " product(s) NOT added)", LOG_WARNING);

            // Réponse factice SANS userError pour ne pas casser les appelants, mais portant un
            // marqueur explicite `skipped` (story 66-7) : rien n'a été envoyé à Shopify, les
            // appelants ne doivent JAMAIS le compter comme un ajout réussi.
            return (object) [
                'data' => (object) [
                    'collectionAddProducts' => (object) [
                        'skipped' => self::COLLECTION_ADD_SKIPPED_SMART,
                        'collection' => (object) [
                            'id' => 'gid://shopify/Collection/' . $collectionId,
                            'title' => 'Smart Collection (managed automatically)',
                            'productsCount' => (object) ['count' => 'auto-managed']
                        ],
                        'userErrors' => []
                    ]
                ]
            ];
        }

        // Get existing products in collection to avoid duplicates
        $existingProductIds = $this->getCollectionProducts($collectionId);
        $this->log(__METHOD__ . " - Collection " . $collectionId . " currently has " . count($existingProductIds) . " products", LOG_DEBUG);

        // Filter out products that are already in the collection
        $newProductIds = array_diff($productIds, $existingProductIds);

        if (empty($newProductIds)) {
            $this->log(__METHOD__ . " - All " . count($productIds) . " products are already in collection " . $collectionId, LOG_INFO);

            // Return a successful response since all products are already where they should be
            return (object) [
                'data' => (object) [
                    'collectionAddProducts' => (object) [
                        'collection' => (object) [
                            'id' => 'gid://shopify/Collection/' . $collectionId,
                            'title' => 'Already in collection',
                            'productsCount' => (object) ['count' => count($existingProductIds)]
                        ],
                        'userErrors' => []
                    ]
                ]
            ];
        }

        $this->log(__METHOD__ . " - Adding " . count($newProductIds) . " new products to collection (skipping " . (count($productIds) - count($newProductIds)) . " existing products)", LOG_INFO);

        // Convert product IDs to GIDs if they aren't already
        $productGids = [];
        foreach ($newProductIds as $productId) {
            if (strpos($productId, 'gid://shopify/Product/') === 0) {
                $productGids[] = $productId;
            } else {
                $productGids[] = 'gid://shopify/Product/' . $productId;
            }
        }

        $mutation = 'mutation collectionAddProducts($id: ID!, $productIds: [ID!]!) {
            collectionAddProducts(id: $id, productIds: $productIds) {
                collection {
                    id
                    title
                    productsCount {
                        count
                    }
                }
                userErrors {
                    field
                    message
                }
            }
        }';

        $variables = [
            'id' => 'gid://shopify/Collection/' . $collectionId,
            'productIds' => $productGids
        ];

        $response = $this->executeGraphQL(['query' => $mutation, 'variables' => $variables]);

        if (!empty($response->data->collectionAddProducts->userErrors)) {
            $this->log(__METHOD__ . " - Error adding products to collection " . $collectionId . ": " . json_encode($response->data->collectionAddProducts->userErrors), LOG_ERR);
            if (self::userErrorsIndicateSmartCollection($response->data->collectionAddProducts->userErrors)) {
                // Story 66-7 : message explicite, sans retry via collectionUpdate ni persistance
                // d'un classement SMART sur le seul texte d'un message.
                $this->log(__METHOD__ . " - Collection " . $collectionId . " : Shopify refuse l'ajout manuel (collection probablement automatique) — ajoutez une condition ou passez la collection en manuelle", LOG_WARNING);
            }
        } else {
            $this->log(__METHOD__ . " - Products added successfully to collection. Total products: " . ($response->data->collectionAddProducts->collection->productsCount->count ?? 'Unknown'), LOG_INFO);
        }

        return $response;
    }

    /**
     * Get all products currently in a collection
     *
     * @param string $collectionId Collection ID (numeric)
     * @return array Array of product IDs already in the collection
     * @since 2.0.33
     */
    public function getCollectionProducts($collectionId)
    {
        $this->log(__METHOD__ . " - Getting products for collection: " . $collectionId, LOG_DEBUG);

        $query = '
        query getCollectionProducts($id: ID!, $cursor: String) {
            collection(id: $id) {
                products(first: 250, after: $cursor) {
                    nodes {
                        id
                        legacyResourceId
                    }
                    pageInfo {
                        hasNextPage
                        endCursor
                    }
                }
            }
        }';

        $productIds = [];
        $cursor = null;
        $pageCount = 0;
        // Story 51-2 (T4) : garde-fou anti-boucle infinie — une collection Shopify ne dépasse
        // jamais quelques dizaines de milliers de produits en pratique ; 200 pages de 250 = 50000
        // produits est une borne large mais finie, au cas où hasNextPage resterait vrai à tort.
        $maxPages = 200;

        do {
            $variables = [
                'id' => 'gid://shopify/Collection/' . $collectionId,
                'cursor' => $cursor
            ];

            $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

            // Code Review MEDIUM : une erreur GraphQL en cours de pagination (page > 1) ne doit
            // plus interrompre silencieusement la boucle — le résultat partiel est conservé et
            // retourné (comportement inchangé) mais désormais signalé explicitement en WARNING.
            // Review externe 51-2 M2 : GraphQL peut renvoyer errors + data PARTIELLES VALIDES
            // (erreur sur un sous-champ, nodes exploitables) — dans ce cas la page est CONSOMMÉE
            // (log INFO) au lieu d'être jetée ; on ne casse la boucle que si les nodes manquent.
            if (!empty($response->errors)) {
                if (isset($response->data->collection->products->nodes)) {
                    $this->log(
                        __METHOD__ . " - erreurs GraphQL partielles page " . ($pageCount + 1)
                        . " (nodes exploitables, page conservée) pour collection " . $collectionId
                        . " : " . json_encode($response->errors),
                        LOG_INFO
                    );
                } else {
                    $this->log(
                        __METHOD__ . " - pagination interrompue page " . ($pageCount + 1) . " — résultat partiel ("
                        . count($productIds) . " produits) pour collection " . $collectionId . " : " . json_encode($response->errors),
                        LOG_WARNING
                    );
                    break;
                }
            }

            if (!isset($response->data->collection->products->nodes)) {
                if ($pageCount === 0) {
                    $this->log(__METHOD__ . " - No products found in collection " . $collectionId, LOG_DEBUG);
                } else {
                    $this->log(
                        __METHOD__ . " - pagination interrompue page " . ($pageCount + 1) . " — résultat partiel ("
                        . count($productIds) . " produits) pour collection " . $collectionId,
                        LOG_WARNING
                    );
                }
                break;
            }

            foreach ($response->data->collection->products->nodes as $product) {
                // Use legacy resource ID for consistency with our code
                $productIds[] = $product->legacyResourceId;
            }

            $pageCount++;
            $pageInfo = $response->data->collection->products->pageInfo ?? null;
            $hasNextPage = !empty($pageInfo->hasNextPage);
            $cursor = $hasNextPage ? ($pageInfo->endCursor ?? null) : null;

            if ($hasNextPage && empty($cursor)) {
                // endCursor absent malgré hasNextPage=true : anomalie schéma, on arrête proprement
                $this->log(__METHOD__ . " - hasNextPage=true mais endCursor absent pour collection " . $collectionId . " — arrêt pagination", LOG_WARNING);
                break;
            }

            if ($hasNextPage && $pageCount >= $maxPages) {
                $this->log(__METHOD__ . " - Garde-fou anti-boucle infinie atteint (" . $maxPages . " pages) pour collection " . $collectionId . " — pagination arrêtée, résultat potentiellement incomplet", LOG_WARNING);
                break;
            }
        } while ($hasNextPage);

        $this->log(__METHOD__ . " - Found " . count($productIds) . " products in collection " . $collectionId . " (" . $pageCount . " page(s))", LOG_DEBUG);

        return $productIds;
    }

    /**
     * Find collection by title
     *
     * @param string $title Collection title to search for
     * @return object|null Collection object or null if not found
     * @since 2.0.26
     */
    public function findCollectionByTitle($title)
    {
        $this->log(__METHOD__ . " - Searching for collection: " . $title, LOG_DEBUG);

        $query = 'query findCollectionByTitle($query: String!) {
            collections(first: 1, query: $query) {
                edges {
                    node {
                        id
                        title
                        handle
                        legacyResourceId
                        updatedAt
                    }
                }
            }
        }';

        $variables = ['query' => 'title:"' . addslashes($title) . '"'];

        $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

        if (!empty($response->data->collections->edges)) {
            $collection = $response->data->collections->edges[0]->node;
            $this->log(__METHOD__ . " - Found collection: " . $title . " (ID: " . $collection->legacyResourceId . ")", LOG_DEBUG);
            return $collection;
        }

        $this->log(__METHOD__ . " - Collection not found: " . $title, LOG_DEBUG);
        return null;
    }

    /**
     * Get all collections with pagination support
     *
     * @param int $limit Maximum number of collections to retrieve
     * @param string|null $cursor Cursor for pagination
     * @return object Response from Shopify with collections and pagination info
     * @since 2.0.26
     */
    public function getCollections($limit = 50, $cursor = null)
    {
        $this->log(__METHOD__ . " - Getting collections (limit: $limit, cursor: " . ($cursor ?: 'none') . ")", LOG_DEBUG);

        $after = $cursor ? ', after: "' . $cursor . '"' : '';

        $query = 'query getCollections {
            collections(first: ' . $limit . $after . ') {
                pageInfo {
                    hasNextPage
                    endCursor
                }
                edges {
                    node {
                        id
                        title
                        handle
                        legacyResourceId
                        updatedAt
                        productsCount {
                            count
                        }
                    }
                }
            }
        }';

        $response = $this->executeGraphQL(['query' => $query]);

        if (!empty($response->data->collections->edges)) {
            $count = count($response->data->collections->edges);
            $this->log(__METHOD__ . " - Retrieved " . $count . " collections", LOG_DEBUG);
        }

        return $response;
    }

    /**
     * Get collection by ID
     *
     * @param string $collectionId Shopify collection ID (numeric or GID format)
     * @return object|null Collection object or null if not found
     * @since 2.0.26
     */
    public function getCollectionById($collectionId)
    {
        // Normalize ID to GID format if needed
        if (is_numeric($collectionId)) {
            $gid = 'gid://shopify/Collection/' . $collectionId;
        } else {
            $gid = $collectionId;
        }

        $this->log(__METHOD__ . " - Getting collection by ID: " . $gid, LOG_DEBUG);

        $query = 'query getCollectionById($id: ID!) {
            collection(id: $id) {
                id
                title
                handle
                legacyResourceId
                updatedAt
                productsCount {
                    count
                }
                image {
                    id
                }
            }
        }';

        $variables = ['id' => $gid];

        $response = $this->executeGraphQL(['query' => $query, 'variables' => $variables]);

        if (!empty($response->data->collection)) {
            $this->log(__METHOD__ . " - Found collection: " . $response->data->collection->title, LOG_DEBUG);
            return $response->data->collection;
        }

        $this->log(__METHOD__ . " - Collection not found with ID: " . $gid, LOG_DEBUG);
        return null;
    }

    /**
     * Existence d'une collection Shopify, en TRI-ÉTAT (2.6.3).
     *
     * `getCollectionById()` rend null sur absence ET sur panne (executeGraphQL() ne lève ni sur un
     * throttle épuisé ni sur `errors[]`) : impropre à fonder une suppression. Ici :
     * - `absent_confirmed` : réponse avec `data` défini, `data->collection === null`, aucune `errors` ;
     * - `present` : `data->collection` est un objet portant un `id` ;
     * - `unknown` : tout le reste (exception, throttle épuisé, `errors[]`, `data` absent, forme inattendue).
     * Lecture seule (au rafraîchissement de jeton près, inhérent à tout appel d'API).
     *
     * @param string|int $collectionId Identifiant numérique ou GID `gid://shopify/Collection/<id>`
     * @return array{state: string, collection: object|null}
     * @since 2.6.3
     */
    public function getCollectionPresence($collectionId)
    {
        $unknown = ['state' => self::PRESENCE_UNKNOWN, 'collection' => null];

        $gid = is_numeric($collectionId) ? 'gid://shopify/Collection/' . $collectionId : (string) $collectionId;

        $query = 'query getCollectionPresence($id: ID!) {
            collection(id: $id) {
                id
                title
                handle
                legacyResourceId
                description
                updatedAt
            }
        }';

        try {
            $response = $this->executeGraphQL(['query' => $query, 'variables' => ['id' => $gid]]);
        } catch (\Throwable $e) {
            $this->log(__METHOD__ . " - Lecture impossible pour {$gid} : " . $e->getMessage(), LOG_WARNING);
            return $unknown;
        }

        if (!is_object($response) || !empty($response->errors) || !isset($response->data) || !is_object($response->data)) {
            $this->log(__METHOD__ . " - Réponse inexploitable pour {$gid} : état inconnu", LOG_WARNING);
            return $unknown;
        }

        if (!property_exists($response->data, 'collection')) {
            return $unknown;
        }

        if ($response->data->collection === null) {
            return ['state' => self::PRESENCE_ABSENT, 'collection' => null];
        }

        if (is_object($response->data->collection) && !empty($response->data->collection->id)) {
            return ['state' => self::PRESENCE_PRESENT, 'collection' => $response->data->collection];
        }

        return $unknown;
    }

    /**
     * Get all sales channels available in the store
     *
     * @return array List of publications with id, name and app info
     * @since 2.0.33
     */
    public function getPublications()
    {
        $this->log(__METHOD__ . " - Retrieving store publications", LOG_INFO);

        $query = 'query {
            publications(first: 50) {
                edges {
                    node {
                        id
                        name
                        app {
                            id
                            title
                        }
                        supportsFuturePublishing
                    }
                }
            }
        }';

        $response = $this->executeGraphQL(['query' => $query]);

        $publications = [];
        if (!empty($response->data->publications->edges)) {
            foreach ($response->data->publications->edges as $edge) {
                $pub = $edge->node;
                $publications[] = [
                    'id' => $pub->id,
                    'name' => $pub->name,
                    'app_id' => $pub->app->id ?? null,
                    'app_title' => $pub->app->title ?? null,
                    'supports_future_publishing' => $pub->supportsFuturePublishing ?? false
                ];
            }
            $this->log(__METHOD__ . " - Found " . count($publications) . " publications", LOG_INFO);
        } else {
            $this->log(__METHOD__ . " - No publications found", LOG_WARNING);
        }

        return $publications;
    }

    /**
     * Publish a collection to specified publications (sales channels)
     *
     * @param string $collectionGid Collection GID (gid://shopify/Collection/xxxxx)
     * @param array $publicationIds Array of publication IDs to publish to
     * @return object|null Response from Shopify API
     * @since 2.0.33
     */
    public function publishCollectionToChannels($collectionGid, $publicationIds)
    {
        if (empty($publicationIds)) {
            $this->log(__METHOD__ . " - No publication IDs provided", LOG_WARNING);
            return null;
        }

        $this->log(__METHOD__ . " - Publishing collection " . $collectionGid . " to " . count($publicationIds) . " channels", LOG_INFO);

        $publications = [];
        foreach ($publicationIds as $pubId) {
            $publications[] = ['publicationId' => $pubId];
        }

        $mutation = 'mutation publishablePublish($id: ID!, $input: [PublicationInput!]!) {
            publishablePublish(id: $id, input: $input) {
                shop {
                    id
                }
                userErrors {
                    field
                    message
                }
            }
        }';

        $variables = [
            'id' => $collectionGid,
            'input' => $publications
        ];

        $response = $this->executeGraphQL(['query' => $mutation, 'variables' => $variables]);

        // Check for ACCESS_DENIED errors first
        if (!empty($response->errors)) {
            foreach ($response->errors as $error) {
                if (isset($error->extensions->code) && $error->extensions->code === 'ACCESS_DENIED') {
                    $this->log(__METHOD__ . " - Access denied for publications: write_publications scope required", LOG_WARNING);
                    $this->log(__METHOD__ . " - Collections will be synchronized without automatic channel publication", LOG_INFO);
                    return $response; // Return gracefully without throwing error
                }
            }
        }

        if (!empty($response->data->publishablePublish->userErrors)) {
            $this->log(__METHOD__ . " - Publication errors: " . json_encode($response->data->publishablePublish->userErrors), LOG_ERR);
        } else {
            $this->log(__METHOD__ . " - Collection published successfully to " . count($publicationIds) . " channels", LOG_INFO);
        }

        return $response;
    }

    /**
     * Get shop information
     *
     * @return array|null Shop data or null on error
     * @since 2.1.6
     */
    public function getShopInfo()
    {
        $this->log(__METHOD__ . " - Fetching shop info", LOG_DEBUG);

        $query = '{
            shop {
                id
                name
                email
                primaryDomain {
                    url
                    host
                }
                currencyCode
                timezoneAbbreviation
                ianaTimezone
                unitSystem
                plan {
                    displayName
                }
            }
        }';

        try {
            $response = $this->executeGraphQL(['query' => $query]);

            if (!empty($response->data->shop)) {
                $shop = $response->data->shop;
                return [
                    'id' => $shop->id ?? '',
                    'name' => $shop->name ?? '',
                    'email' => $shop->email ?? '',
                    'domain' => $shop->primaryDomain->host ?? '',
                    'url' => $shop->primaryDomain->url ?? '',
                    'currency' => $shop->currencyCode ?? '',
                    'timezone' => $shop->ianaTimezone ?? '',
                    'unit_system' => $shop->unitSystem ?? '',
                    'plan' => $shop->plan->displayName ?? ''
                ];
            }

            $this->log(__METHOD__ . " - No shop data in response", LOG_WARNING);
            return null;

        } catch (Exception $e) {
            $this->log(__METHOD__ . " - Error: " . $e->getMessage(), LOG_ERR);
            return null;
        }
    }

    /** Nombre d'options par produit retenu quand la limite de la boutique est illisible (valeur historique de Shopify). */
    const DEFAULT_MAX_PRODUCT_OPTIONS = 3;

    /** Durée de validité (secondes) de la limite d'options mise en cache, par boutique. */
    const MAX_PRODUCT_OPTIONS_CACHE_TTL = 86400;

    /** @var array<string,int> Limite d'options lue pendant ce processus, par "entité:boutique" (y compris le repli). */
    private static $maxProductOptionsCache = [];

    /**
     * Nombre maximal d'options par produit accepté par la boutique courante
     * (`Shop.resourceLimits.maxProductOptions`, `Int!`, vérifié sur l'API 2026-07). Cache 24 h PAR BOUTIQUE
     * (constante `DOLI2SHOP_MAX_PRODUCT_OPTIONS[_<fk_store>]` = « limite|horodatage », entité courante) +
     * cache de processus ; repli 3 si la lecture échoue (non persisté : retenté au prochain processus).
     * L'écriture de la constante partage la transaction de l'appelant : annulée par un rollback, elle sera
     * simplement relue au cycle suivant (jamais d'erreur, jamais bloquant).
     *
     * @return int Limite (>= 1)
     * @since 2.6.2
     */
    public function getMaxProductOptions()
    {
        $cacheKey = $this->entity . ':' . $this->fkStore;
        if (isset(self::$maxProductOptionsCache[$cacheKey])) {
            return self::$maxProductOptionsCache[$cacheKey];
        }

        // Nom par boutique : nom déclaré dans doli2shopStoreScopedConstantNames() : toute modification de la base se fait aux deux endroits (garde StoreScopedConstantsRegistryGuardTest).
        $constName = 'DOLI2SHOP_MAX_PRODUCT_OPTIONS' . ($this->fkStore > 0 ? '_' . (int) $this->fkStore : '');
        try {
            $sql = "SELECT value FROM " . MAIN_DB_PREFIX . "const WHERE name = '" . $this->db->escape($constName)
                . "' AND entity = " . (int) $this->entity;
            $resql = $this->db->query($sql);
            if ($resql) {
                $row = $this->db->fetch_object($resql);
                $this->db->free($resql);
                if ($row && preg_match('/^(\d{1,4})\|(\d{9,})$/', (string) $row->value, $m)
                    && (int) $m[1] >= 1 && (time() - (int) $m[2]) < self::MAX_PRODUCT_OPTIONS_CACHE_TTL) {
                    self::$maxProductOptionsCache[$cacheKey] = (int) $m[1];
                    return (int) $m[1];
                }
            }
        } catch (\Throwable $e) {
            // Cache illisible : on interroge Shopify.
        }

        $limit = null;
        try {
            $response = $this->executeGraphQL(['query' => '{ shop { resourceLimits { maxProductOptions } } }']);
            $value = isset($response->data->shop->resourceLimits->maxProductOptions)
                ? $response->data->shop->resourceLimits->maxProductOptions : null;
            if (is_int($value) && $value >= 1) {
                $limit = $value;
            } elseif (is_string($value) && ctype_digit($value) && (int) $value >= 1) {
                $limit = (int) $value;
            }
        } catch (\Throwable $e) {
            $this->log(__METHOD__ . " - lecture impossible : " . $e->getMessage(), LOG_WARNING);
        }

        if ($limit === null) {
            $this->log(__METHOD__ . " - maxProductOptions illisible, repli sur " . self::DEFAULT_MAX_PRODUCT_OPTIONS, LOG_WARNING);
            self::$maxProductOptionsCache[$cacheKey] = self::DEFAULT_MAX_PRODUCT_OPTIONS;
            return self::DEFAULT_MAX_PRODUCT_OPTIONS;
        }

        self::$maxProductOptionsCache[$cacheKey] = $limit;
        try {
            if (function_exists('dolibarr_set_const')) {
                dolibarr_set_const($this->db, $constName, $limit . '|' . time(), 'chaine', 0, '', (int) $this->entity);
            }
        } catch (\Throwable $e) {
            // Jamais bloquant.
        }
        return $limit;
    }

    /** @var int Durée (secondes) pendant laquelle un réglage ILLISIBLE (null) est mémorisé avant d'être relu (2.6.6). */
    const SHOP_TAXES_INCLUDED_NULL_TTL = 60;

    /** @var array<string,array{value:bool|null,at:float}> Réglage « taxes incluses » lu pendant ce processus, par "entité:boutique:domaine" (true/false définitifs ; null = illisible, valable 60 s seulement). */
    private static $shopTaxesIncludedCache = [];

    /** @var callable|null Horloge injectée (tests uniquement) ; null = microtime(true). */
    private static $shopTaxesIncludedClock = null;

    /**
     * Réglage de prix de LA boutique courante : `Shop.taxesIncluded` (`Boolean!`, vérifié le 17/11/2026 sur les API 2026-04,
     * 2026-07 et 2026-10, coût 1 point). `true` = les prix publiés incluent les taxes (TTC), `false` = prix hors taxes (HT).
     * Booléen STRICT : toute autre valeur (`'false'`, `0`, `null`, absente) est inconnue, jamais devinée. Cache de PROCESSUS
     * par boutique seulement (aucune constante persistée : un marchand qui bascule le réglage est pris en compte au cycle
     * suivant). Une valeur définitive (true/false) reste en cache tout le processus ; un résultat inconnu (null) n'est mémorisé
     * que 60 s (N produits d'un lot en panne = 1 seule lecture, mais un hoquet réseau n'invalide pas tout le reste du
     * processus), puis relu. Ne lève jamais.
     *
     * @return bool|null true (TTC), false (HT) ou null (illisible : l'appelant refuse le produit)
     * @since 2.6.6
     */
    public function getShopTaxesIncluded()
    {
        $cacheKey = $this->entity . ':' . $this->fkStore . ':' . $this->sourcesFieldScopeKey();
        $now = self::shopTaxesIncludedNow();
        if (array_key_exists($cacheKey, self::$shopTaxesIncludedCache)) {
            $entry = self::$shopTaxesIncludedCache[$cacheKey];
            if ($entry['value'] !== null || ($now - $entry['at']) < self::SHOP_TAXES_INCLUDED_NULL_TTL) {
                return $entry['value'];
            }
        }

        $taxesIncluded = null;
        $cause = 'réponse illisible';
        try {
            $response = $this->executeGraphQL(['query' => '{ shop { taxesIncluded } }']);
            if (!empty($response->errors)) {
                $cause = 'erreur GraphQL';
            } elseif (isset($response->data->shop) && is_object($response->data->shop)
                && property_exists($response->data->shop, 'taxesIncluded') && is_bool($response->data->shop->taxesIncluded)) {
                $taxesIncluded = $response->data->shop->taxesIncluded;
            }
        } catch (\Throwable $e) {
            $cause = 'lecture impossible';
        }

        self::$shopTaxesIncludedCache[$cacheKey] = array('value' => $taxesIncluded, 'at' => self::shopTaxesIncludedNow());
        if ($taxesIncluded === null) {
            $this->log(__METHOD__ . " - boutique " . (int) $this->fkStore . " : réglage des taxes illisible (" . $cause . ")", LOG_WARNING);
        } else {
            $this->log(__METHOD__ . " - boutique " . (int) $this->fkStore . " : " . ($taxesIncluded ? "taxes incluses (prix TTC)" : "prix hors taxes (HT)"), LOG_INFO);
        }
        return $taxesIncluded;
    }

    /**
     * @return float Instant courant pour l'expiration du cache « illisible » (horloge injectée en test)
     */
    private static function shopTaxesIncludedNow()
    {
        return self::$shopTaxesIncludedClock !== null ? (float) call_user_func(self::$shopTaxesIncludedClock) : microtime(true);
    }

    /**
     * Injecte l'horloge de l'expiration du cache « illisible » de getShopTaxesIncluded() (tests uniquement).
     *
     * @param callable|null $clock Horloge (secondes) ; null = horloge réelle
     * @return void
     * @since 2.6.6
     */
    public static function setShopTaxesIncludedClockForTests($clock)
    {
        self::$shopTaxesIncludedClock = $clock;
    }

    /**
     * Vide le cache de processus de getShopTaxesIncluded() et restaure l'horloge réelle (tests uniquement).
     *
     * @return void
     * @since 2.6.6
     */
    public static function resetShopTaxesIncludedCacheForTests()
    {
        self::$shopTaxesIncludedCache = [];
        self::$shopTaxesIncludedClock = null;
    }

    /**
     * Get all locations for the shop (toutes les pages)
     *
     * @return array List of locations (vide aussi en cas d'erreur : voir getLocationsWithStatus())
     * @since 2.1.6
     */
    public function getLocations()
    {
        return $this->getLocationsWithStatus()['locations'];
    }

    /**
     * Emplacements de la boutique, PAGINÉS (`pageInfo` / curseur, 50 par page, au plus 10 pages), avec l'état de la
     * lecture : une liste vide « parce que la lecture a échoué » (réseau, 429/5xx, jeton refusé, erreur GraphQL,
     * exception) n'est pas une boutique « sans emplacement ».
     *
     * @param  int|null $maxPages Plafond de pages (défaut et maximum 10) : un traitement borné en temps le réduit
     * @return array{locations:array,ok:bool,truncated:bool,error:string} `ok` = false si une page n'a pas pu être lue (les
     *         emplacements déjà lus sont rendus : liste PARTIELLE, jamais une base de décision d'écriture) ; `truncated` = true
     *         si le plafond de pages est atteint alors que Shopify en annonce encore (liste incomplète, mais lue sans erreur) ;
     *         `error` = cause, jamais de jeton
     * @since 2.6.3
     */
    public function getLocationsWithStatus(?int $maxPages = null): array
    {
        $this->log(__METHOD__ . " - Fetching locations", LOG_DEBUG);

        // isPrimary : disponible en API 2026-10 mais DEPRECIE chez Shopify. Conserve pour l'instant (premier critere du
        // choix de l'emplacement, doli2shopChooseOAuthLocation()) : remplacement a etudier avant sa suppression
        // (story 2.7.0 location-isprimary-deprecie-remplacement).
        $query = 'query ($cursor: String) {
            locations(first: 50, after: $cursor) {
                edges {
                    node {
                        id
                        name
                        address {
                            address1
                            address2
                            city
                            province
                            zip
                            country
                        }
                        isActive
                        isPrimary
                        fulfillsOnlineOrders
                    }
                }
                pageInfo {
                    hasNextPage
                    endCursor
                }
            }
        }';

        $locations = [];
        $cursor = null;
        $maxPages = ($maxPages === null) ? 10 : max(1, min(10, $maxPages));
        $truncated = false;

        for ($page = 0; $page < $maxPages; $page++) {
            try {
                $response = $this->executeGraphQL(['query' => $query, 'variables' => ['cursor' => $cursor]]);
            } catch (\Throwable $e) {
                $this->log(__METHOD__ . " - Error: " . $e->getMessage(), LOG_ERR);
                return ['locations' => $locations, 'ok' => false, 'truncated' => false, 'error' => get_class($e) . ': ' . $e->getMessage()];
            }

            $extracted = self::extractGraphQLDataPath($response, ['locations', 'edges']);
            if (!$extracted['success'] || !is_array($extracted['value'])) {
                $this->log(__METHOD__ . " - reponse inexploitable (jeton refuse, limitation de debit, erreur GraphQL ou HTTP)", LOG_WARNING);
                return ['locations' => $locations, 'ok' => false, 'truncated' => false, 'error' => 'reponse Shopify inexploitable'];
            }

            foreach ($extracted['value'] as $edge) {
                $node = $edge->node ?? null;
                if (!is_object($node)) {
                    continue;
                }
                $locations[] = [
                    'id' => $node->id ?? '',
                    'name' => $node->name ?? '',
                    'address1' => $node->address->address1 ?? '',
                    'address2' => $node->address->address2 ?? '',
                    'city' => $node->address->city ?? '',
                    'province' => $node->address->province ?? '',
                    'zip' => $node->address->zip ?? '',
                    'country' => $node->address->country ?? '',
                    'is_active' => $node->isActive ?? false,
                    'is_primary' => $node->isPrimary ?? false,
                    'fulfills_online_orders' => $node->fulfillsOnlineOrders ?? false
                ];
            }

            $pageInfo = $response->data->locations->pageInfo ?? null;
            $hasNext = is_object($pageInfo) && !empty($pageInfo->hasNextPage);
            $cursor = is_object($pageInfo) ? ($pageInfo->endCursor ?? null) : null;
            if (!$hasNext) {
                break;
            }
            if ($cursor === null || $cursor === '') {
                // Shopify annonce une page suivante sans curseur : impossible de la lire.
                $truncated = true;
                break;
            }
            if ($page === $maxPages - 1) {
                $truncated = true;
            }
        }

        if (empty($locations)) {
            $this->log(__METHOD__ . " - No locations found", LOG_WARNING);
        } else {
            $this->log(__METHOD__ . " - Found " . count($locations) . " locations", LOG_DEBUG);
        }
        return ['locations' => $locations, 'ok' => true, 'truncated' => $truncated, 'error' => ''];
    }

    /**
     * Get all unique vendors from Shopify products
     *
     * @param int $limit Maximum number of products to scan (default 250)
     * @return array List of unique vendor names sorted alphabetically
     * @since 2.1.6
     */
    public function getVendors($limit = 250)
    {
        $this->log(__METHOD__ . " - Fetching unique vendors", LOG_DEBUG);

        $vendors = [];
        $cursor = null;
        $hasNextPage = true;
        $batchSize = min($limit, 250);
        $totalFetched = 0;

        while ($hasNextPage && $totalFetched < $limit) {
            $afterClause = $cursor ? ', after: "' . $cursor . '"' : '';

            $query = '{
                products(first: ' . $batchSize . $afterClause . ') {
                    edges {
                        node {
                            vendor
                        }
                        cursor
                    }
                    pageInfo {
                        hasNextPage
                    }
                }
            }';

            try {
                $response = $this->executeGraphQL(['query' => $query]);

                if (!empty($response->data->products->edges)) {
                    foreach ($response->data->products->edges as $edge) {
                        $vendor = trim($edge->node->vendor ?? '');
                        if (!empty($vendor) && !in_array($vendor, $vendors)) {
                            $vendors[] = $vendor;
                        }
                        $cursor = $edge->cursor;
                        $totalFetched++;
                    }
                    $hasNextPage = $response->data->products->pageInfo->hasNextPage ?? false;
                } else {
                    $hasNextPage = false;
                }

            } catch (Exception $e) {
                $this->log(__METHOD__ . " - Error: " . $e->getMessage(), LOG_ERR);
                break;
            }
        }

        // Sort alphabetically
        sort($vendors, SORT_STRING | SORT_FLAG_CASE);

        $this->log(__METHOD__ . " - Found " . count($vendors) . " unique vendors", LOG_DEBUG);
        return $vendors;
    }
}
