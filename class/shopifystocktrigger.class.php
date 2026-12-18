<?php
/**
 * Shopify Stock Trigger Handler
 *
 * @package     ShopifyIntegration
 * @subpackage  Classes
 * @author      P'tite Tête
 * @copyright   2022-2025 Robert Steinbacher<robert.steinbacher@xivtech.de>
 * @copyright   2022-2025 Thomas Meigen<info@meigensmartsolutions.de>
 * @copyright   2024-2026 P'tite Tête <doli2shop@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.10
 * @since       2.1.8
 */


// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}
dol_include_once('/core/db/Database.interface.php');
require_once dirname(__FILE__) . '/syncflowpolicy.class.php';
require_once dirname(__FILE__) . '/shopifyapi.class.php';
require_once dirname(__FILE__) . '/storeservice.class.php';
require_once dirname(__FILE__) . '/inventoryreferenceresolver.class.php';
require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/kitstockresolver.class.php';
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';
dol_include_once('/product/class/product.class.php');
// Story 52-4 : la file d'attente est chargée en LAZY (require dans createStockPushQueueService())
// et non ici — ShopifyStockTrigger étant instancié dans le chemin trigger synchrone
// (Facture::validate() → STOCK_MOVEMENT), tout chargement au niveau fichier reste anodin (aucun
// appel réseau à l'inclusion), mais on garde le require au plus près de l'usage pour la lisibilité
// du flux "enqueue only, no API call in request" (AC1/AC2).

// Include compatibility functions for older Dolibarr versions
require_once dirname(__FILE__) . '/../lib/compatibility.lib.php';

/**
 * Class ShopifyStockTrigger
 * Gère la synchronisation des stocks de Dolibarr vers Shopify (Story 52-1, puis ASYNCHRONE
 * depuis la Story 52-4).
 *
 * Flux ACTUEL (52-4) : STOCK_MOVEMENT Dolibarr → runTrigger() → enqueueStockPush() — enfile un
 * marqueur (StockPushQueueService::enqueue()) et retourne IMMÉDIATEMENT, SANS aucun appel réseau
 * Shopify ni instanciation ShopifyApi/StoreService dans la requête de validation (AC1/AC2, cf.
 * story 52-4 : élimine le risque de lock-wait InnoDB sur llx_doli2shop_stores en cas de refresh
 * de jeton OAuth pendant Facture::validate()).
 *
 * Le push réel vit dans updateShopifyStock() (méthode PUBLIQUE, signature inchangée) = cas n=1 de
 * updateShopifyStockBatch() (Story 66-1, 2.6.1) : pour chaque boutique mappée, LECTURE de la quantité
 * Shopify à la localisation visée (InventoryReferenceResolver) puis écriture du delta
 * `inventoryAdjustQuantities` via ShopifyApi::inventorySetQuantities() (plancher 0). Elle est appelée
 * DEUX façons :
 *   - HORS transaction, par StockPushQueueCron (5 min) via StockPushQueueService::drainQueue() —
 *     chemin ASYNCHRONE normal (STOCK_MOVEMENT).
 *   - Par StockRecalageService::processBatch() — action admin explicite de recalage en masse
 *     (Story 52-2), toujours synchrone et volontaire (hors flux trigger).
 */
class ShopifyStockTrigger
{
    use LoggerTrait;

    /** @var DoliDb Database handler */
    private $db;

    /** @var ShopifyApi API handler (chemin legacy entité/constantes, boutique nulle) */
    private $api;

    /** @var int Entité Dolibarr courante */
    private $entity;

    /** @var array Error messages */
    public $errors = array();

    /**
     * Compteur d'erreurs STRUCTURELLES d'emplacement rencontrées par la lecture de référence
     * (ShopifyLocationErrorException) — exigé par InventoryReferenceResolver::resolve(), même rôle
     * que ImportProducts::$stockSyncLocationErrorCount.
     *
     * @var int
     */
    private $locationErrorCount = 0;

    /** @var array<int,array<int,array{kind:string,message:string}>> Erreurs en attente de consolidation, par produit (lot en cours) */
    private $batchPending = array();

    /** @var array<int,int> Nombre de boutiques confirmées par produit (lot en cours) */
    private $batchConfirmed = array();

    /** @var array<int,bool> Produits dont au moins un lot n'a pas été traité faute de temps (lot en cours) */
    private $batchDeferred = array();

    /**
     * Sauts SANS écriture et SANS erreur, avec leur motif, par produit (lot en cours) : chaque entrée est
     * `{storeId, storeLabel, reason, message, kind}` (`kind` = actionable | expected | structural, cf. SKIP_KINDS).
     *
     * @var array<int,array<int,array{storeId:int,storeLabel:string,reason:string,message:string,kind:string}>>
     * @since 2.6.3
     */
    private $batchSkips = array();

    /** @var array<int,int> Nombre de boutiques « déjà à jour » (push redondant : valeur déjà confirmée dans ce processus) par produit (lot en cours) */
    private $batchRedundant = array();

    /**
     * Motif du dernier `null` rendu par resolveInventoryItemId() (null = aucun motif posé). Remis à zéro en TÊTE de
     * resolveInventoryItemId() : un motif d'un produit précédent ne doit jamais fuir sur le suivant.
     *
     * @var string|null
     * @since 2.6.3
     */
    private $lastInventoryResolutionReason = null;

    /**
     * Résolveur du stock des kits (story 67-11), paresseux : UNE source de valeur pour tous les chemins de poussée.
     *
     * @var KitStockResolver|null
     * @since 2.6.3
     */
    private $kitResolver = null;

    /** @var float Horloge monotone au début du lot en cours */
    private $batchStartedAt = 0.0;

    /** @var float|null Budget de temps du lot en cours (null = illimité) */
    private $batchMaxSeconds = null;

    /**
     * Taille max des registres statiques process-scoped (Story 52-1 review — MEDIUM).
     * Borne défensive pour les contextes CLI/CRON long-vivants (worker persistant traitant
     * un très grand nombre de produits/boutiques distincts) : au-delà, le registre concerné
     * est purgé (perte de l'optimisation de dédup/cache uniquement, jamais de correction
     * fonctionnelle perdue — le prochain push re-résout/re-pousse normalement).
     */
    const MAX_REGISTRY_SIZE = 5000;

    /**
     * Motif de saut par défaut quand la résolution de l'article n'a posé aucun motif (double de test qui court-circuite la
     * résolution, ou chemin futur non classé) : ACTIONNABLE, jamais silencieux.
     */
    const SKIP_DEFAULT_REASON = 'inventory_item_unresolved';

    /**
     * Nature de chaque motif de saut (2.6.3) :
     *  - `actionable` : le client doit agir (SKU sans correspondance, introuvable chez Shopify, aucun emplacement…) ;
     *  - `expected`   : situation voulue ou sans action (boutique non licenciée, flux désactivé, enfant délié, plafond) ;
     *  - `structural` : produit parent de déclinaisons (le stock est porté par les enfants), jamais une anomalie.
     * Un motif inconnu est traité comme actionnable.
     */
    const SKIP_KINDS = array(
        'sku_no_match' => 'actionable',
        'not_mapped' => 'actionable',
        'no_variants' => 'actionable',
        'no_inventory_item' => 'actionable',
        'no_location' => 'actionable',
        'no_active_store' => 'actionable',
        'product_not_found' => 'actionable',
        'no_api' => 'actionable',
        'inventory_item_unresolved' => 'actionable',
        'store_not_licensed' => 'expected',
        'flow_disabled' => 'expected',
        'unlinked_child' => 'expected',
        'api_cap' => 'expected',
        'variable_parent' => 'structural',
    );

    /**
     * Plafond de résolutions API Shopify (fallback `resolveInventoryItemIdViaApi()`) par requête
     * HTTP/process (Story 52-1 review passe 2, HIGH-1). `llx_doli2shop_inventory` étant vide en
     * prod (aucun writer avant cette correction), CHAQUE ligne de mouvement de stock retombait
     * systématiquement sur le fallback API (1 à 6 appels GraphQL synchrones bloquants) DANS la
     * transaction de validation d'expédition Dolibarr : une expédition à N lignes = risque de
     * timeout proportionnel à N. Au-delà de ce plafond, le produit est skippé (jamais d'erreur
     * bloquante) — rattrapage attendu par le CRON de filet (Story 52-2). Le write-through
     * (`persistResolvedInventoryItemId()`) réduit ce risque à terme : un produit résolu une fois
     * via l'API est ensuite lu directement en base (0 appel API) pour tous les mouvements suivants.
     */
    const MAX_API_RESOLUTIONS_PER_REQUEST = 20;

    /**
     * Plafond d'articles par appel d'écriture `inventorySetQuantities` (Story 66-1, décision
     * mainteneur du 05/10/2026 : 100 éléments par mutation, = DOLI2SHOP_STOCK_PUSH_QUEUE_LIMIT par
     * défaut). La limite exacte de `changes` par appel pour l'API 2026-04 est à vérifier dans la
     * documentation Admin API ; 100 est retenu par prudence. Le plafond de 250 de `nodes(ids:)`
     * (lecture) est, lui, déjà géré par ShopifyApi::getInventoryQuantitiesAtLocation() (chunks de 200).
     */
    const MAX_ITEMS_PER_MUTATION = 100;

    /**
     * Compteur statique process-scoped du nombre de résolutions API RÉELLEMENT tentées
     * (`resolveInventoryItemIdViaApi()` invoquée) durant la requête HTTP/process courante
     * (Story 52-1 review passe 2, HIGH-1). Incrémenté uniquement quand la source DB
     * (`getShopifyInventoryId()`) n'a rien retourné ET que le plafond n'est pas encore atteint.
     * Remis à zéro par `resetPushRegistry()`.
     *
     * @var int
     */
    private static $apiResolutionsThisRequest = 0;

    /**
     * Registre statique de consolidation par requête (Story 52-1, Task 4).
     *
     * Clé "fk_product:fk_store" → dernière valeur de stock RÉELLEMENT poussée avec succès.
     * On pousse à chaque mouvement (inventorySetQuantities est absolu/idempotent → la dernière
     * valeur écrase les précédentes, convergence garantie). Un push n'est supprimé QUE s'il est
     * strictement redondant (même couple + même valeur qu'un push précédent réussi). JAMAIS de
     * dédup « premier arrivé » : une valeur différente est toujours poussée (AC #5). Vit le temps
     * du process PHP (une requête HTTP) — pas de faux négatif inter-requêtes. Bornée à
     * MAX_REGISTRY_SIZE (voir confirmEntry()).
     *
     * @var array<string,int>
     */
    private static $lastPushed = array();

    /**
     * Cache statique process-scoped du résultat de la gate licence par boutique (Story 52-1
     * review — HIGH-1). doli2shopStoreSyncAllowed() peut déclencher un curl bloquant (timeout
     * 10s) pour les boutiques secondaires quand le cache DB 5 min a expiré ; ce cache évite de
     * ré-invoquer la gate (et donc un éventuel curl redondant) pour CHAQUE ligne de mouvement
     * de stock d'une même requête (ex. expédition à N lignes). Clé = storeId (0 = legacy/null).
     * Bornée à MAX_REGISTRY_SIZE (voir isStoreSyncAllowed()).
     *
     * @var array<int,array>
     */
    private static $licenseGateCache = array();

    /**
     * Cache process-scoped des boutiques actives lues par la pré-garde de sens de runTrigger()
     * (clé = entité ; valeur = tableau de boutiques, ou null si la lecture a échoué). Rempli
     * UNIQUEMENT quand le sens global est fermé (sinon aucune requête boutique n'est faite).
     * Durée de vie = le PROCESSUS (jusqu'à resetPushRegistry()), comme $licenseGateCache et $lastPushed : une boutique
     * activée ou désactivée pendant un même processus n'est vue qu'au processus suivant. ASSUMÉ (review 03/11, point 1) :
     * la pré-garde ne décide que « enfiler ou non » ; la garde DÉCISIVE par boutique (prepareStockPush()) relit le
     * réglage à chaque push. Seule la LISTE des boutiques actives est en cache, pas le sens de chaque boutique.
     *
     * @var array<int,array|null>
     */
    private static $preGuardStoresCache = array();

    /**
     * Cache process-scoped du gate « au moins une boutique active en stock virtuel » des événements de commande (story 67-11),
     * clé = entité. Jamais rempli quand les boutiques sont illisibles.
     *
     * @var array<int,bool>
     * @since 2.6.3
     */
    private static $anyStoreVirtualCache = array();

    /**
     * Produits chargés (avec stocks) pendant le lot en cours, par ID produit : chargés une seule fois
     * puis réutilisés par la valeur globale (informative) et par la valeur de chaque boutique.
     * Remis à zéro au début de chaque updateShopifyStockBatch(), dès la fin de la Phase 1 (avant l'envoi réseau) et en
     * `finally` du lot (review 03/11, point 2). Le pic pendant la Phase 1 reste proportionnel au lot (≤ 100 produits,
     * DOLI2SHOP_STOCK_PUSH_QUEUE_LIMIT) : assumé.
     *
     * @var array<int,Product|null>
     */
    private $batchProducts = array();

    /**
     * Instance StoreSettings partagée par le déclencheur (créée à la demande) : son cache évite une requête par
     * couple produit x boutique.
     *
     * @var StoreSettings|null
     */
    private $storeSettings = null;

    /**
     * Constructor
     *
     * @param DoliDb   $db     Database handler
     * @param int|null $entity Entité Dolibarr (null = $conf->entity)
     */
    public function __construct($db, $entity = null)
    {
        global $conf;
        $this->db = $db;
        $this->entity = isset($entity) ? (int) $entity : (isset($conf->entity) ? (int) $conf->entity : 1);
        $this->api = new ShopifyApi($db, $this->entity);
        // LoggerTrait::log() utilise get_class($this) automatiquement
    }

    /**
     * Factory protégée SyncFlowPolicy (Story 53-3, site 5 — remplace la propriété $syncUtils,
     * pattern createSyncUtils() de api_doli2shop.class.php:335).
     *
     * @return SyncFlowPolicy
     */
    protected function createSyncFlowPolicy()
    {
        return new SyncFlowPolicy($this->db, $this->entity);
    }

    /**
     * Réinitialise les registres statiques process-scoped (usage tests, et CLI/CRON long-vivants
     * si un appelant veut forcer un reset explicite entre deux lots).
     *
     * @return void
     */
    public static function resetPushRegistry()
    {
        self::$lastPushed = array();
        self::$licenseGateCache = array();
        self::$preGuardStoresCache = array();
        self::$anyStoreVirtualCache = array();
        self::$apiResolutionsThisRequest = 0;
        KitStockResolver::resetProcessMemo();
    }

    /**
     * Gestionnaire de trigger pour les mouvements de stock Dolibarr
     *
     * Story 52-4 : n'effectue plus AUCUN push Shopify en synchrone. Enfile un marqueur
     * (enqueueStockPush()) et retourne immédiatement — le push réel est délégué au CRON
     * StockPushQueueCron (asynchrone, hors transaction métier).
     *
     * @param string    $action Type d'action (STOCK_MOVEMENT)
     * @param object    $object Objet concerné par l'action (instance MouvementStock)
     * @param User      $user   Utilisateur déclenchant l'action
     * @param Conf      $conf   Configuration Dolibarr (⚠ ordre $conf,$langs — cf. handleStockEvent)
     * @param Translate $langs  Traductions
     * @return int 0=OK (ne jamais bloquer Dolibarr), -1=KO logique interne
     */
    public function runTrigger($action, $object, $user, $conf, $langs)
    {
        // Vérifier si c'est un mouvement de stock
        if ($action != 'STOCK_MOVEMENT') {
            return 0; // Action non concernée
        }

        // Pré-garde SyncFlowPolicy (flux stock, d2s) : voir isStockOutboundOpen() (extraite, story 67-11, sans changement de comportement).
        if (!$this->isStockOutboundOpen()) {
            return 0;
        }

        // Éviter les boucles infinies : prédicat « sous drapeau » UNIQUE (union des quatre conditions : origine `shopify_sync`,
        // PROCESSING_INVENTORY_WEBHOOK, SYNC_IN_PROGRESS, PROCESSING_WEBHOOK). Story 67-11 : sous drapeau, le COMPOSANT n'est
        // jamais enfilé ici, mais SES KITS ANCÊTRES le sont par le bloc nommé du routeur (enqueueKitAncestorsOnly) — jamais
        // deux enfilages d'un même mouvement : sous drapeau seul ce bloc enfile, sans drapeau seul runTrigger() enfile.
        if (self::isUnderAntiLoopFlag($object)) {
            $this->log("Mouvement provenant de Shopify, webhook ou synchronisation en cours : composant non enfilé (anti-boucle) ; ses kits ancêtres sont enfilés par le routeur", LOG_INFO);
            return 0;
        }

        // Récupérer l'ID du produit concerné
        // Sur un STOCK_MOVEMENT, $object est l'instance MouvementStock : product_id est assigné
        // AVANT l'appel au trigger dans MouvementStock::_create() ; fk_product en secours.
        $dolibarrProductId = 0;
        if (!empty($object->product_id)) {
            $dolibarrProductId = (int) $object->product_id;
        } elseif (!empty($object->fk_product)) {
            $dolibarrProductId = (int) $object->fk_product;
        }
        if (empty($dolibarrProductId)) {
            $this->log("ID produit non trouvé dans le mouvement de stock", LOG_WARNING);
            return 0;
        }

        // Story 52-4 : enfiler un marqueur "stock à pousser" (AUCUN appel réseau Shopify ici).
        // Le push réel (updateShopifyStock, inchangée) est délégué au CRON asynchrone
        // StockPushQueueCron, hors de toute transaction métier Dolibarr.
        return $this->enqueueStockPush($dolibarrProductId);
    }

    /**
     * Pré-garde de sens (SyncFlowPolicy, flux stock, d2s) : ne bloque que si AUCUNE cible (global ni boutique) ne peut recevoir
     * le stock — une boutique réglée dolibarr_to_shopify reçoit son push même si le sens global est fermé. Sens global ouvert
     * → aucune requête boutique. prepareStockPush() reste la garde décisive par boutique. Extraite de runTrigger() (story
     * 67-11) pour être partagée avec la remise en file des kits, SANS changement de comportement.
     *
     * @return bool true = au moins une cible : on peut enfiler
     * @since 2.6.3
     */
    protected function isStockOutboundOpen()
    {
        $policy = $this->createSyncFlowPolicy();
        $stores = $policy->isAllowed(SyncFlowPolicy::FLOW_STOCK, 'dolibarr_to_shopify', 0)
            ? null
            : $this->getPreGuardStores();
        if (!$policy->isAllowedForAnyStore(SyncFlowPolicy::FLOW_STOCK, 'dolibarr_to_shopify', $stores)) {
            $this->log("Synchronisation des stocks Dolibarr → Shopify désactivée (aucune cible : ni le global ni aucune boutique active)", LOG_INFO);
            return false;
        }
        return true;
    }

    /**
     * Prédicat « sous drapeau anti-boucle » UNIQUE (seule définition) : union des QUATRE conditions. Les trois premières sont
     * celles que runTrigger() refusait ; la quatrième (PROCESSING_WEBHOOK) est celle que le routeur refuse
     * (ShopifyTriggerManager::manageTriggers()). Appelée par le bloc nommé du routeur ET par runTrigger().
     *
     * @param object $object Mouvement de stock (MouvementStock)
     * @return bool
     * @since 2.6.3
     */
    public static function isUnderAntiLoopFlag($object)
    {
        return (is_object($object) && isset($object->origin_type) && $object->origin_type == 'shopify_sync')
            || (bool) getDolGlobalInt('SHOPIFY_INTEGRATION_PROCESSING_INVENTORY_WEBHOOK')
            || (bool) getDolGlobalInt('SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS')
            || (bool) getDolGlobalInt('SHOPIFY_INTEGRATION_PROCESSING_WEBHOOK');
    }

    /**
     * Factory protégée du résolveur de stock des kits (surchargeable en test).
     *
     * @return KitStockResolver
     * @since 2.6.3
     */
    protected function createKitStockResolver()
    {
        return new KitStockResolver($this->db, $this->entity);
    }

    /**
     * Résolveur du stock des kits de ce déclencheur (paresseux).
     *
     * @return KitStockResolver
     * @since 2.6.3
     */
    protected function getKitStockResolver()
    {
        if ($this->kitResolver === null) {
            $this->kitResolver = $this->createKitStockResolver();
        }
        return $this->kitResolver;
    }

    /**
     * Identifiant du produit d'un mouvement de stock (product_id, sinon fk_product).
     *
     * @param object $object Mouvement
     * @return int 0 si absent
     */
    private function movementProductId($object)
    {
        if (!empty($object->product_id)) {
            return (int) $object->product_id;
        }
        if (!empty($object->fk_product)) {
            return (int) $object->fk_product;
        }
        return 0;
    }

    /**
     * Mouvement d'un COMPOSANT sous drapeau anti-boucle : n'enfile QUE ses kits ancêtres (jamais le composant : aucun écho
     * possible, la valeur du kit est calculée au drainage, l'enfilage n'est qu'un UPSERT sans réseau). Appelée par le bloc
     * nommé du routeur, AVANT son garde d'ouverture. Mêmes prérequis et mêmes plafonds que l'enfilage normal. Jamais bloquant.
     *
     * @param object $object Mouvement de stock
     * @return int 0 (ne jamais bloquer Dolibarr)
     * @since 2.6.3
     */
    public function enqueueKitAncestorsOnly($object)
    {
        try {
            $productId = $this->movementProductId($object);
            if ($productId <= 0) {
                return 0;
            }
            $resolver = $this->getKitStockResolver();
            if (!$resolver->prerequisitesMet() || !$this->isStockOutboundOpen()) {
                return 0;
            }
            $ancestors = $resolver->getAncestorKitIds($productId);
            if ($ancestors === null) {
                $this->errors[] = 'Parents illisibles pour le produit ID ' . $productId . ' : kits non remis en file';
                $this->log("enqueueKitAncestorsOnly - Parents illisibles pour le produit " . $productId . ", aucun kit enfilé", LOG_ERR);
                return 0;
            }
            $kitIds = $resolver->limitKitIdsForEnqueue($ancestors);
            if (!empty($kitIds) && !$this->createStockPushQueueService()->enqueueMany($kitIds)) {
                $this->errors[] = 'Échec enfilage des kits ancêtres du produit ID ' . $productId;
            }
        } catch (\Throwable $e) {
            $this->log("enqueueKitAncestorsOnly - " . $e->getMessage(), LOG_ERR);
        }
        return 0;
    }

    /**
     * Une boutique ACTIVE au moins est-elle en stock virtuel ? Réglage PAR BOUTIQUE (surcharge `StoreSettings`, repli natif
     * sur la constante globale), comme getStockValue(). Aucune boutique (chemin historique) : constante globale ; boutiques
     * illisibles : vrai par prudence + WARNING une fois (un enfilage superflu est sans risque). Mémo par processus et par entité.
     *
     * @return bool
     * @since 2.6.3
     */
    protected function isAnyActiveStoreVirtual()
    {
        $cacheKey = $this->entity;
        if (array_key_exists($cacheKey, self::$anyStoreVirtualCache)) {
            return self::$anyStoreVirtualCache[$cacheKey];
        }
        $stores = $this->getPreGuardStores();
        if ($stores === null) {
            $this->log("isAnyActiveStoreVirtual - Boutiques illisibles : remise en file des kits par prudence", LOG_WARNING);
            return true; // jamais mis en cache : la lecture suivante réessaie
        }
        if (empty($stores)) {
            $virtual = (bool) getDolGlobalInt('DOLI2SHOP_USE_VIRTUAL_STOCK', 0);
        } else {
            $virtual = false;
            foreach ($stores as $store) {
                $storeRowid = (is_object($store) && !empty($store->rowid)) ? (int) $store->rowid : 0;
                $storeVirtual = ($storeRowid > 0)
                    ? $this->getStoreSettings()->getInt($storeRowid, 'USE_VIRTUAL_STOCK', 0)
                    : getDolGlobalInt('DOLI2SHOP_USE_VIRTUAL_STOCK', 0);
                if ($storeVirtual) {
                    $virtual = true;
                    break;
                }
            }
        }
        if (count(self::$anyStoreVirtualCache) >= self::MAX_REGISTRY_SIZE) {
            self::$anyStoreVirtualCache = array();
        }
        self::$anyStoreVirtualCache[$cacheKey] = $virtual;
        return $virtual;
    }

    /**
     * Remise en file des kits sur un événement de commande client ou d'expédition (boutiques en stock virtuel seulement) : la
     * validation, l'annulation, la clôture, la réouverture, le retour en brouillon d'une commande et la validation/clôture
     * d'une expédition changent le virtuel SANS mouvement de stock. Ne fait QU'UN UPSERT de file (aucun réseau, aucune écriture
     * de commande ni de stock) ; traité AVANT le garde d'ouverture du routeur, donc aussi sous PROCESSING_WEBHOOK / SYNC_IN_PROGRESS.
     *
     * Ordre IMPOSÉ, « le moins cher d'abord » (l'événement s'exécute DANS la transaction métier) : (0) constantes, (1) pré-garde
     * de sens, (2) gate « boutique en virtuel », (3) seulement alors les lignes. Jamais bloquant.
     *
     * @param string $action Événement (ORDER_VALIDATE, ORDER_CANCEL, ORDER_CLOSE, ORDER_REOPEN, ORDER_UNVALIDATE, SHIPPING_VALIDATE, SHIPPING_CLOSED)
     * @param object $object Commande ou expédition
     * @return int 0 (ne jamais bloquer Dolibarr)
     * @since 2.6.3
     */
    public function enqueueKitsForOrderEvent($action, $object)
    {
        try {
            $resolver = $this->getKitStockResolver();
            if (!$resolver->prerequisitesMet()) {
                $this->log("enqueueKitsForOrderEvent - " . $action . " : prérequis du calcul des kits non remplis, rien enfilé", LOG_DEBUG);
                return 0;
            }
            if (!$this->isStockOutboundOpen()) {
                return 0;
            }
            if (!$this->isAnyActiveStoreVirtual()) {
                $this->log("enqueueKitsForOrderEvent - " . $action . " : aucune boutique active en stock virtuel, rien enfilé", LOG_DEBUG);
                return 0;
            }

            $productIds = $this->readEventProductIds($object, $resolver);
            if (empty($productIds)) {
                return 0;
            }
            $coreOption = $resolver->isCoreStatsOptionActive();
            $kitIds = array();
            foreach ($resolver->limitOrderProductIds($productIds) as $orderedProductId) {
                $ids = $resolver->getKitIdsForOrderedProduct($orderedProductId, $coreOption);
                if ($ids === null) {
                    $this->errors[] = 'Composition illisible pour le produit ID ' . $orderedProductId . ' (' . $action . ') : kits non remis en file';
                    $this->log("enqueueKitsForOrderEvent - " . $action . " : composition illisible pour le produit " . $orderedProductId . ", aucun kit enfilé", LOG_ERR);
                    return 0;
                }
                $kitIds = array_merge($kitIds, $ids);
            }
            $kitIds = $resolver->limitKitIdsForEnqueue($kitIds);
            if (!empty($kitIds) && !$this->createStockPushQueueService()->enqueueMany($kitIds)) {
                $this->errors[] = 'Échec enfilage des kits (' . $action . ')';
            }
        } catch (\Throwable $e) {
            $this->log("enqueueKitsForOrderEvent - " . $action . " : " . $e->getMessage(), LOG_ERR);
        }
        return 0;
    }

    /**
     * Produits distincts des lignes d'une commande ou d'une expédition (`fk_product > 0`). `fetch_lines()` sur un CLONE, sous
     * tampon de sortie, si `lines` est absent ou vide : jamais sur l'objet d'origine (il est en cours de `valid()`/`cloture()`,
     * dont le code appelant relit `lines` ensuite).
     *
     * @param object           $object   Commande ou expédition
     * @param KitStockResolver $resolver Résolveur (tampon de sortie)
     * @return int[] Ids ; vide = rien à faire (échec de lecture : journalisé)
     */
    private function readEventProductIds($object, KitStockResolver $resolver)
    {
        if (!is_object($object)) {
            return array();
        }
        $source = $object;
        if (empty($object->lines)) {
            if (!method_exists($object, 'fetch_lines')) {
                return array();
            }
            $source = clone $object;
            $fetched = (int) $resolver->callCoreQuietly(function () use ($source) {
                return $source->fetch_lines();
            });
            if ($fetched < 0 || empty($source->lines)) {
                if ($fetched < 0) {
                    $this->log("readEventProductIds - Lignes illisibles (fetch_lines=" . $fetched . "), aucun kit enfilé", LOG_ERR);
                }
                return array();
            }
        }
        $ids = array();
        foreach ($source->lines as $line) {
            $lineProductId = (int) (isset($line->fk_product) ? $line->fk_product : 0);
            if ($lineProductId > 0) {
                $ids[$lineProductId] = $lineProductId;
            }
        }
        return array_values($ids);
    }

    /**
     * Événement de composition (`PRODUCT_SUBPRODUCT_ADD|UPDATE|DELETE`, cœurs 23/24) : le père (`$object->id`, par convention
     * des appelants du cœur) et ses kits ancêtres sont remis en file, sous la pré-garde de sens et SANS exclusion de drapeaux
     * (aucun composant mû). Le mémo des ancêtres du processus est vidé (la composition vient de changer). Jamais bloquant.
     *
     * @param object $object Produit père
     * @return int 0
     * @since 2.6.3
     */
    public function enqueueKitsForCompositionEvent($object)
    {
        try {
            KitStockResolver::resetCompositionMemo();
            $fatherId = (is_object($object) && !empty($object->id)) ? (int) $object->id : 0;
            $resolver = $this->getKitStockResolver();
            if ($fatherId <= 0 || !$resolver->prerequisitesMet() || !$this->isStockOutboundOpen()) {
                return 0;
            }
            $ancestors = $resolver->getAncestorKitIds($fatherId);
            if ($ancestors === null) {
                $this->errors[] = 'Parents illisibles pour le produit ID ' . $fatherId . ' : kits non remis en file';
                $this->log("enqueueKitsForCompositionEvent - Parents illisibles pour le produit " . $fatherId, LOG_ERR);
                $ancestors = array();
            }
            $kitIds = array_merge(array($fatherId), $resolver->limitKitIdsForEnqueue($ancestors));
            if (!$this->createStockPushQueueService()->enqueueMany($kitIds)) {
                $this->errors[] = 'Échec enfilage du kit ID ' . $fatherId . ' (composition modifiée)';
            }
        } catch (\Throwable $e) {
            $this->log("enqueueKitsForCompositionEvent - " . $e->getMessage(), LOG_ERR);
        }
        return 0;
    }

    /**
     * Factory protégée de StoreService (surchargeable en test).
     *
     * @return StoreService
     */
    protected function createStoreService()
    {
        return new StoreService($this->db, $this->entity);
    }

    /**
     * Boutiques actives pour la pré-garde de sens (lues une seule fois par processus, et seulement quand
     * le sens global est fermé). null = lecture impossible (panne SQL) : la pré-garde retombe alors sur la
     * décision globale seule, avec un WARNING.
     *
     * @return array|null
     */
    protected function getPreGuardStores()
    {
        if (!array_key_exists($this->entity, self::$preGuardStoresCache)) {
            $stores = $this->createStoreService()->getAllOrNull(true);
            if ($stores === null) {
                // Panne SQL possiblement transitoire : jamais mise en cache (la lecture suivante réessaie).
                $this->log("Boutiques illisibles (erreur SQL) : pré-garde du sens de synchronisation des stocks limitée à la décision globale", LOG_WARNING);
                return null;
            }
            if (count(self::$preGuardStoresCache) >= self::MAX_REGISTRY_SIZE) {
                self::$preGuardStoresCache = array();
            }
            self::$preGuardStoresCache[$this->entity] = $stores;
        }
        return self::$preGuardStoresCache[$this->entity];
    }

    /**
     * Enfile un marqueur de push stock pour le CRON asynchrone (Story 52-4, AC1/AC2).
     *
     * AUCUN appel réseau Shopify, AUCUNE instanciation ShopifyApi/StoreService : délègue à
     * StockPushQueueService::enqueue() (simple UPSERT SQL, marqueur + timestamp uniquement,
     * JAMAIS la valeur de stock — le worker relit toujours la valeur courante en base au moment
     * du drainage).
     *
     * @param int $dolibarrProductId ID du produit Dolibarr concerné par le mouvement de stock
     * @return int 0=OK (enfilé ou déjà en file), -1=échec d'enfilage (jamais bloquant pour Dolibarr)
     */
    protected function enqueueStockPush($dolibarrProductId)
    {
        $queue = $this->createStockPushQueueService();

        // Story 67-11 : le produit ET tous ses kits ancêtres en UNE requête triée. Sans ancêtre (produit ordinaire,
        // prérequis non remplis) : enfilage du seul produit, comme avant. Jamais bloquant : un échec de lecture des parents ou
        // une erreur d'instruction non fatale retombe sur enqueue(P) seul (l'annulation de la transaction par le cœur,
        // deadlock, ne se rattrape pas ici).
        $kitIds = array();
        $resolver = $this->getKitStockResolver();
        if ($resolver->prerequisitesMet()) {
            try {
                $ancestors = $resolver->getAncestorKitIds($dolibarrProductId);
                if ($ancestors === null) {
                    $this->errors[] = 'Parents illisibles pour le produit ID ' . $dolibarrProductId . ' : seul le produit est enfilé';
                    $this->log("enqueueStockPush - Parents illisibles pour le produit " . $dolibarrProductId . ", enfilage du seul produit", LOG_ERR);
                } else {
                    $kitIds = $resolver->limitKitIdsForEnqueue($ancestors);
                }
            } catch (\Throwable $e) {
                $this->log("enqueueStockPush - " . $e->getMessage(), LOG_ERR);
                $kitIds = array();
            }
        }

        if (!empty($kitIds)) {
            if ($queue->enqueueMany(array_merge(array((int) $dolibarrProductId), $kitIds))) {
                return 0;
            }
            $this->errors[] = 'Échec enfilage groupé du produit ID ' . $dolibarrProductId . ' et de ses kits : repli sur le seul produit';
        }

        $queued = $queue->enqueue($dolibarrProductId);
        if (!$queued) {
            $this->errors[] = 'Échec enfilage push stock asynchrone pour le produit ID ' . $dolibarrProductId;
            return -1;
        }
        return 0;
    }

    /**
     * Factory mockable (isolation des tests unitaires, pattern createStockTrigger() de
     * StockRecalageService) — charge la classe en lazy pour ne jamais peser sur le chemin
     * trigger si elle n'est pas utilisée (ex. direction désactivée, garde anti-boucle en amont).
     *
     * @return StockPushQueueService
     */
    protected function createStockPushQueueService()
    {
        require_once dirname(__FILE__) . '/stockpushqueueservice.class.php';
        return new StockPushQueueService($this->db, $this->entity);
    }

    /**
     * Mettre à jour le stock d'un produit dans Shopify pour toutes les boutiques mappées.
     *
     * Story 66-1 (2.6.1) : cette méthode (signature publique INCHANGÉE, y compris le paramètre OUT
     * `$pushedStockOut`) est désormais le cas n=1 de updateShopifyStockBatch() — UN SEUL chemin de
     * code pour le trigger, la file asynchrone, le recalage et `POST /stock/push`.
     *
     * Résout le stock Dolibarr (réel/virtuel, plancher 0), LIT la quantité Shopify à la localisation
     * visée de chaque boutique, puis écrit le delta `inventoryAdjustQuantities` (compare-and-swap
     * sur `available`). Jamais de `changeFromQuantity` inventé : si la lecture est impossible,
     * l'article n'est pas envoyé et le résultat est -1 (rejouable).
     *
     * @param int      $dolibarrProductId ID du produit Dolibarr
     * @param int|null $pushedStockOut    [OUT] Story 52-2 : reçoit la valeur de stock résolue et
     *                                    planchée (0 si non résolvable) — permet à un appelant
     *                                    batch (recalage) de journaliser la valeur poussée SANS
     *                                    dupliquer la logique de résolution. Inchangé si le produit
     *                                    n'a pas pu être chargé.
     * @param bool     $bypassApiResolutionCap Contourne le plafond de résolutions API par requête
     * @return int 0=OK (au moins pas d'erreur bloquante), -1=au moins une boutique en erreur
     */
    public function updateShopifyStock($dolibarrProductId, &$pushedStockOut = null, $bypassApiResolutionCap = false)
    {
        $dolibarrProductId = (int) $dolibarrProductId;
        $outcomes = $this->updateShopifyStockBatch(array($dolibarrProductId), $bypassApiResolutionCap);
        $outcome = isset($outcomes[$dolibarrProductId])
            ? $outcomes[$dolibarrProductId]
            : array('code' => -1, 'stock' => null, 'errors' => array());

        // Story 52-2 : expose la valeur planchée résolue pour observabilité côté appelant (batch
        // de recalage). Ne participe à AUCUNE décision de push (purement informatif).
        if ($outcome['stock'] !== null) {
            $pushedStockOut = $outcome['stock'];
        }

        return $outcome['code'];
    }

    /**
     * Pousse le stock Dolibarr de PLUSIEURS produits vers Shopify, regroupé par (boutique,
     * emplacement) : UN appel de lecture et UN appel d'écriture (par lots de
     * MAX_ITEMS_PER_MUTATION) par boutique, au lieu de deux appels par produit (Story 66-1, D4).
     *
     * Algorithme : (1) résolution du stock Dolibarr de chaque produit ; (2) par produit et par
     * boutique, les gates (licence, SyncFlowPolicy, API, article, emplacement, dédup) — inchangés ;
     * (3) par groupe (boutique, emplacement) : lecture de la quantité Shopify à l'emplacement visé
     * (InventoryReferenceResolver, la même primitive que l'import), puis écriture ; (4) si une
     * écriture groupée est refusée (compare-and-swap : un seul stock périmé fait refuser le lot
     * ENTIER), les articles du lot sont rejoués UN PAR UN après relecture — un article fautif
     * n'envoie jamais ses voisins en échec (D5).
     *
     * @param int[] $dolibarrProductIds        IDs de produits Dolibarr
     * @param bool  $bypassApiResolutionCap    Contourne le plafond de résolutions API par requête
     *                                         (contexte CRON / admin délibéré, cf. resolveInventoryItemId())
     * @param float|null $maxSeconds           Budget de temps du lot (re-review 66-1, MEDIUM-2) : au-delà, les
     *                                         lots restants ne sont PAS traités (résultat `deferred`, sans
     *                                         erreur ni push) pour que l'appelant les remette en attente
     * @param array $onlyStoresByProduct          [produit => rowids de boutiques] : ne traiter que ces boutiques pour ce produit (reprise après attente d'emplacement)
     * @return array<int,array{code:int,stock:int|null,errors:string[],consumeTry:bool,warnings:string[],deferred:bool,skips:array,skipped:bool,structural:bool}> Par produit : code 0 (OK ou skip
     *               non bloquant) / -1 (au moins une boutique en erreur), stock planché poussé (null si
     *               produit non chargeable), messages d'erreur FINAUX de ce produit.
     *               2.6.3, clés additives : `skips` = sauts sans écriture avec motif (`storeId`, `storeLabel`, `reason`,
     *               `message`, `kind` actionable|expected|structural) ; `skipped` = vrai si le produit n'a RIEN reçu et
     *               n'est pas en erreur (code 0, aucune boutique confirmée ni déjà à jour, au moins un saut non
     *               structurel) ; `structural` = même cas, tous les sauts étant structurels (parent de déclinaisons).
     *               Un produit confirmé sur une boutique reste « poussé » : les sauts actionnables des autres
     *               boutiques passent en `warnings`.
     * @since 2.6.1
     */
    public function updateShopifyStockBatch(array $dolibarrProductIds, $bypassApiResolutionCap = true, $maxSeconds = null, array $onlyStoresByProduct = array())
    {
        // Review 03/11 (point 2) : `batchProducts` est vidé quelle que soit la sortie du lot (normale, anticipée, exception).
        try {
            return $this->runShopifyStockBatch($dolibarrProductIds, $bypassApiResolutionCap, $maxSeconds, $onlyStoresByProduct);
        } finally {
            $this->batchProducts = array();
        }
    }

    /**
     * Corps de updateShopifyStockBatch() (séparé pour que le `finally` du lot couvre toutes les sorties).
     *
     * @param int[]      $dolibarrProductIds      IDs produits Dolibarr
     * @param bool       $bypassApiResolutionCap  Contourne le plafond de résolutions API
     * @param float|null $maxSeconds              Budget de temps du lot
     * @param array      $onlyStoresByProduct     [produit => rowids de boutiques]
     * @return array Voir updateShopifyStockBatch()
     * @since 2.6.3
     */
    private function runShopifyStockBatch(array $dolibarrProductIds, $bypassApiResolutionCap, $maxSeconds, array $onlyStoresByProduct)
    {
        $outcomes = array();
        $targets = array();
        $this->batchPending = array();
        $this->batchConfirmed = array();
        $this->batchDeferred = array();
        $this->batchSkips = array();
        $this->batchRedundant = array();
        $this->batchProducts = array();
        $this->getKitStockResolver()->resetBatchMemo(); // mémo du résolveur : par lot, jamais entre deux lots
        KitStockResolver::resetCompositionMemo(); // mémos de composition (statiques, vivants tout le processus) : relus à chaque lot du cron
        $this->batchStartedAt = $this->monotonicNow();
        $this->batchMaxSeconds = ($maxSeconds === null) ? null : (float) $maxSeconds;

        foreach ($dolibarrProductIds as $rawProductId) {
            $dolibarrProductId = (int) $rawProductId;
            if (isset($outcomes[$dolibarrProductId])) {
                continue;
            }
            $this->log("Mise à jour du stock Shopify pour le produit Dolibarr ID: " . $dolibarrProductId, LOG_INFO);
            $outcomes[$dolibarrProductId] = array('code' => 0, 'stock' => null, 'errors' => array(), 'consumeTry' => true, 'warnings' => array(), 'deferred' => false, 'awaiting' => array(), 'awaitingOnly' => false, 'skips' => array(), 'skipped' => false, 'structural' => false);

            // Résoudre le stock Dolibarr (réel/virtuel selon config) une seule fois par produit
            $errorsBefore = count($this->errors);
            $failure = null;
            $stock = $this->resolveStockValue($dolibarrProductId, $failure);
            if ($stock === null) {
                $outcomes[$dolibarrProductId]['code'] = -1;
                if ($failure !== null) {
                    // Kit à composition invalide (story 67-11) : aucun envoi, jamais 0 ; `transient` ne consomme aucun essai,
                    // `persistent` (cycle, profondeur, nombre de nœuds) mène au dead-letter visible, avec la cause nommée.
                    $outcomes[$dolibarrProductId]['errors'] = array($failure['message']);
                    $outcomes[$dolibarrProductId]['consumeTry'] = ($failure['kind'] === 'persistent');
                    continue;
                }
                // Chargement produit impossible : erreur déjà loggée
                $outcomes[$dolibarrProductId]['errors'] = array_slice($this->errors, $errorsBefore);
                continue;
            }

            // Shopify n'accepte pas les stocks négatifs
            $safeStock = max(0, (int) $stock);
            if ($safeStock != $stock) {
                $this->log("Stock négatif (" . $stock . ") ajusté à 0 pour Shopify", LOG_WARNING);
            }

            $outcomes[$dolibarrProductId]['stock'] = $safeStock;
            $targets[$dolibarrProductId] = $safeStock;
        }

        if (empty($targets)) {
            return $outcomes;
        }

        // Liste des boutiques actives (multi-boutiques Epic 47). getActiveStores() n'existe pas
        // côté StoreService → getAll(true).
        $stores = $this->getActiveStores();

        if (empty($stores)) {
            // CRITICAL-2 (code review) : getActiveStores() vide peut signifier PLUSIEURS choses
            // très différentes qu'il faut distinguer avant de décider du chemin legacy :
            //   1) Aucune boutique n'a JAMAIS été déclarée (install mono-boutique pré-Epic-47) →
            //      chemin legacy entité/constantes légitime (store_id=0, pas de filtre fk_store,
            //      pas de gate licence — invariant rétrocompat).
            //   2) Des boutiques EXISTENT mais sont toutes désactivées → jamais de fallback : ce
            //      serait un bypass de la gate licence + un push non déterministe (credentials
            //      potentiellement d'une autre boutique).
            //   3) MEDIUM-1 (review passe 2) : le COMPTAGE lui-même peut échouer sur une erreur SQL
            //      indéterminée. `countDeclaredStores()` (→ StoreService::countAllOrNull()) retourne
            //      alors `null`, JAMAIS `0` — contrairement à l'ancienne implémentation basée sur
            //      `getAllStores()` (tableau vide = "0 boutique" OU "erreur SQL", ambigu) qui pouvait
            //      à tort emprunter le chemin legacy global sur une simple erreur de requête.
            // On tranche donc explicitement sur les 3 valeurs possibles : null (erreur) → skip,
            // >0 (déclarées mais inactives) → skip, ===0 (jamais déclarées) → legacy.
            $totalDeclaredStores = $this->countDeclaredStores();
            if ($totalDeclaredStores === null) {
                $this->log("Erreur SQL indéterminée en comptant les boutiques déclarées (entity=" . $this->entity
                    . "), skip stock produits ID: " . implode(',', array_keys($targets)) . " — JAMAIS de fallback legacy sur erreur SQL (MEDIUM-1)", LOG_ERR);
                // 2.6.3 : une erreur de comptage n'est PAS un saut : chaque produit du lot est en erreur (rejouable, sans
                // consommer d'essai), jamais compté « poussé » par le recalage.
                $countErrorMessage = "Comptage des boutiques impossible (erreur SQL), stock non envoyé : aucun repli sur le chemin historique";
                foreach (array_keys($targets) as $targetProductId) {
                    $outcomes[$targetProductId]['code'] = -1;
                    $outcomes[$targetProductId]['errors'] = array($countErrorMessage);
                    $outcomes[$targetProductId]['consumeTry'] = false;
                }
                $this->errors[] = $countErrorMessage;
                return $outcomes;
            }
            if ($totalDeclaredStores > 0) {
                $this->log("Boutiques déclarées (" . $totalDeclaredStores . ") mais aucune active/éligible, "
                    . "skip stock produits ID: " . implode(',', array_keys($targets)) . " — jamais de fallback legacy global", LOG_INFO);
                // 2.6.3 : ce retour sort AVANT finalizeOutcomes() : le saut est posé directement sur chaque produit du lot.
                foreach (array_keys($targets) as $targetProductId) {
                    $this->recordSkip($targetProductId, 0, '', 'no_active_store',
                        "Aucune boutique active ou éligible (" . $totalDeclaredStores . " déclarée(s), toutes inactives) : stock non envoyé");
                    $outcomes[$targetProductId]['skips'] = $this->batchSkips[$targetProductId];
                    $outcomes[$targetProductId]['skipped'] = true;
                }
                return $outcomes;
            }
            $this->log("Aucune boutique jamais déclarée (legacy pré-Epic-47), push legacy entité/constantes", LOG_DEBUG);
            $stores = array(null);
        }

        // Phase 1 : gates + préparation, par produit et par boutique, regroupement (boutique, emplacement).
        $groups = array();
        $apiByStore = array();
        foreach ($targets as $dolibarrProductId => $safeStock) {
            foreach ($stores as $store) {
                // Produit déjà confirmé sur d'autres boutiques et en attente d'un emplacement sur celles-ci : la file ne
                // repousse que les boutiques restantes.
                if (isset($onlyStoresByProduct[$dolibarrProductId])
                    && !in_array(($store !== null && !empty($store->rowid)) ? (int) $store->rowid : 0, $onlyStoresByProduct[$dolibarrProductId], true)) {
                    continue;
                }
                // Valeur de stock de CETTE boutique : « stock virtuel » est un réglage par boutique (surcharge, sinon
                // global, sinon réel) ; la valeur globale ($safeStock) ne reste qu'informative (outcome['stock']).
                $storeRowid = ($store !== null && !empty($store->rowid)) ? (int) $store->rowid : 0;
                $storeFailure = null;
                $storeSafeStock = $this->resolveSafeStockForStore($dolibarrProductId, $storeRowid, $storeFailure);
                if ($storeSafeStock === null) {
                    if ($storeFailure !== null) {
                        // Kit invalide : la cause nommée et son `kind` (jamais « Chargement du produit impossible », faux ici).
                        $this->recordProductError($dolibarrProductId, $storeFailure['message'], $storeFailure['kind'], $storeRowid);
                        continue;
                    }
                    $this->recordProductError($dolibarrProductId, 'Chargement du produit impossible pour calculer le stock de la boutique (rowid=' . $storeRowid . ')', 'persistent', $storeRowid);
                    continue;
                }
                $prepared = $this->prepareStockPush($dolibarrProductId, $store, $storeSafeStock, $bypassApiResolutionCap, $apiByStore);
                if ($prepared === null) {
                    continue; // skip non bloquant (déjà loggé)
                }
                if (isset($prepared['error'])) {
                    $this->recordProductError($dolibarrProductId, $prepared['error'], isset($prepared['kind']) ? $prepared['kind'] : 'persistent', isset($prepared['storeId']) ? (int) $prepared['storeId'] : 0);
                    continue;
                }
                // Clé de regroupement : (boutique, emplacement). La boutique en fait PARTIE — deux
                // boutiques aux credentials distincts ne partagent jamais un appel, même si leur
                // identifiant d'emplacement est identique.
                $groupKey = $prepared['storeId'] . '|' . $prepared['locationId'];
                if (!isset($groups[$groupKey])) {
                    $groups[$groupKey] = array('api' => $prepared['api'], 'entries' => array());
                }
                $groups[$groupKey]['entries'][] = $prepared;
            }
        }

        // Review 03/11 (point 2) : plus aucun lecteur de `batchProducts` pendant l'envoi réseau (Phase 2), la phase longue.
        $this->batchProducts = array();

        // Phase 2 : lecture + écriture par groupe.
        foreach ($groups as $group) {
            $this->pushGroup($group['api'], $group['entries'], $outcomes);
        }

        $this->finalizeOutcomes($outcomes);

        return $outcomes;
    }

    /**
     * Gates et préparation d'un push (produit, boutique) : tout ce que faisait pushStockForStore()
     * AVANT la construction du payload (Story 66-1 : scindé en préparation / envoi).
     *
     * @param int         $dolibarrProductId       ID produit Dolibarr
     * @param object|null $store                   Boutique (null = chemin legacy entité/constantes)
     * @param int         $safeStock               Stock cible (déjà planché à 0)
     * @param bool        $bypassApiResolutionCap  Contourne le plafond de résolutions API
     * @param array       $apiByStore              [IN/OUT] cache des API par boutique, le temps du lot
     * @return array|null null = skip non bloquant ; ['error' => string, 'kind' => 'transient'|'config'|'persistent'] = erreur (kind absent = persistent) ; sinon l'entrée prête
     */
    private function prepareStockPush($dolibarrProductId, $store, $safeStock, $bypassApiResolutionCap, array &$apiByStore)
    {
        $storeId = ($store !== null && !empty($store->rowid)) ? (int) $store->rowid : 0;
        $storeLabel = ($store !== null && isset($store->label)) ? $store->label : 'legacy';

        // Gate licence par boutique (helper canonique, résultat mis en cache process-scoped —
        // HIGH-1) : boutique par défaut jamais bloquée, secondaire non licenciée = skip loggé,
        // jamais d'erreur bloquante. $store null = pas de gate (doli2shopStoreSyncAllowed gère ce cas).
        $licence = $this->isStoreSyncAllowed($store);
        if (empty($licence['allowed'])) {
            $this->log("Boutique '" . $storeLabel . "' (rowid=" . $storeId . ") non autorisée à synchroniser (reason="
                . ($licence['reason'] ?? 'unknown') . "), skip stock produit ID: " . $dolibarrProductId, LOG_INFO);
            // Serveur de licences injoignable / exception : panne transitoire, pas une boutique volontairement non licenciée
            // → actionnable (donc LOG_WARNING côté recalage). Même liste que le gate des CRONs.
            $transientGate = function_exists('doli2shopProductCronTransientGateReasons')
                && in_array(($licence['reason'] ?? ''), doli2shopProductCronTransientGateReasons(), true);
            $this->recordSkip($dolibarrProductId, $storeId, $storeLabel, 'store_not_licensed',
                "boutique non autorisée à synchroniser (licence : " . ($licence['reason'] ?? 'inconnue') . ")",
                $transientGate ? 'actionable' : null);
            return null;
        }

        // Story 53-3 : gate per-store SyncFlowPolicy (flux stock, d2s), AJOUTÉ APRÈS le gate
        // licence ci-dessus et AVANT tout appel API — un override per-store désactivant le push
        // pour CETTE boutique est désormais honoré (les autres boutiques mappées continuent de
        // pousser normalement).
        if (!$this->createSyncFlowPolicy()->isAllowed(SyncFlowPolicy::FLOW_STOCK, 'dolibarr_to_shopify', $storeId)) {
            $this->log("Synchronisation stock Dolibarr → Shopify désactivée pour la boutique '" . $storeLabel
                . "' (rowid=" . $storeId . "), skip produit ID: " . $dolibarrProductId, LOG_DEBUG);
            $this->recordSkip($dolibarrProductId, $storeId, $storeLabel, 'flow_disabled',
                "synchronisation du stock Dolibarr → Shopify désactivée pour cette boutique");
            return null;
        }

        // Instancier l'API de la boutique AVANT résolution inventaire : CRITICAL-1 (code review) —
        // le fallback API de résolution de l'inventory item id a besoin de l'API de CETTE boutique
        // (credentials propres, jamais celles d'une autre boutique).
        if (!array_key_exists($storeId, $apiByStore)) {
            $apiByStore[$storeId] = $this->buildApiForStore($store);
        }
        $api = $apiByStore[$storeId];
        if ($api === null || !empty($api->error)) {
            $this->log("API Shopify indisponible pour la boutique '" . $storeLabel . "' (rowid=" . $storeId
                . "): " . ($api !== null ? $api->error : 'null'), LOG_ERR);
            if ($api !== null && !empty($api->error)) {
                return array('error' => (string) $api->error);
            }
            return array('error' => "API Shopify indisponible pour la boutique '" . $storeLabel . "' (rowid=" . $storeId . ")");
        }

        // Résoudre l'ID d'inventaire Shopify filtré par boutique. CRITICAL-1 (code review) :
        // llx_doli2shop_inventory n'a AUCUN writer dans le dépôt → source DB prioritaire mais
        // optionnelle ; fallback OBLIGATOIRE via l'API Shopify (mêmes appels que le flux CRON
        // fonctionnel ImportProducts::syncInventoryOnly()/updateSingleVariantStock()).
        // Absent des deux sources = produit non mappé sur cette boutique → skip (rien à envoyer). ÉCHEC de résolution
        // (exception : recherche par SKU, lecture des variantes ; `false`) ≠ « rien à envoyer » : erreur transitoire, jamais
        // un skip muet — sinon, avec une autre boutique en attente d'emplacement, la file restreindrait la reprise à celle-ci
        // et cette boutique ne serait jamais remise à jour.
        $shopifyInventoryItemId = $this->resolveInventoryItemId($dolibarrProductId, $storeId, $api, $bypassApiResolutionCap);
        if ($shopifyInventoryItemId === false) {
            $this->log("Résolution de l'article Shopify en échec pour le produit ID " . $dolibarrProductId
                . " sur la boutique '" . $storeLabel . "' (rowid=" . $storeId . ")", LOG_WARNING);
            return array('error' => "Boutique '" . $storeLabel . "' (rowid=" . $storeId . ") : résolution de l'article Shopify impossible (erreur transitoire), stock du produit ID "
                . $dolibarrProductId . " non envoyé à cette boutique", 'kind' => 'transient');
        }
        if (empty($shopifyInventoryItemId)) {
            $this->log("Pas d'ID d'inventaire Shopify (DB ni API) pour le produit ID " . $dolibarrProductId
                . " sur la boutique '" . $storeLabel . "' (rowid=" . $storeId . "), skip", LOG_DEBUG);
            $skipReason = ($this->lastInventoryResolutionReason !== null) ? $this->lastInventoryResolutionReason : self::SKIP_DEFAULT_REASON;
            $this->recordSkip($dolibarrProductId, $storeId, $storeLabel, $skipReason, $this->describeSkipReason($skipReason));
            return null;
        }

        // Résoudre la location Shopify de la boutique
        $locationId = $this->resolveLocationId($store);
        if (empty($locationId)) {
            // Ce trigger tourne DANS la transaction du mouvement de stock : il ne lit jamais les emplacements chez Shopify
            // et n'écrit rien (ni colonne, ni constante). L'emplacement d'une boutique secondaire sans valeur propre est
            // détecté par la tâche planifiée (ou saisi à la main) ; le stock part ensuite.
            $this->log("Aucune location Shopify configurée pour la boutique '" . $storeLabel
                . "' (rowid=" . $storeId . "), stock non envoyé pour le produit ID: " . $dolibarrProductId
                . " - emplacement non encore détecté : le prochain passage de la tâche planifiée le détectera (ou à saisir dans Boutique(s) > modifier)", LOG_WARNING);
            if (ShopifyApi::isSecondaryStore($store)) {
                // Nature dédiée `awaiting_location` : la file (StockPushQueueService) garde le produit pour CETTE boutique
                // seulement, sans consommer d'essai, sans repousser les boutiques déjà confirmées. Hors file (recalage,
                // API), l'erreur est simplement rapportée. Message neutre : « en attente » n'est dit que par la file.
                return array('error' => "Boutique '" . $storeLabel . "' (rowid=" . $storeId . ") : emplacement Shopify non détecté, stock du produit ID "
                    . $dolibarrProductId . " non envoyé à cette boutique", 'kind' => 'awaiting_location', 'storeId' => $storeId);
            }
            // Boutique par défaut / legacy seulement (une secondaire sans emplacement est l'erreur `awaiting_location` ci-dessus).
            $this->recordSkip($dolibarrProductId, $storeId, $storeLabel, 'no_location', $this->describeSkipReason('no_location'));
            return null;
        }

        // Consolidation « dernière valeur gagne » : ne supprimer QUE les push strictement redondants
        $registryKey = $dolibarrProductId . ':' . $storeId;
        if (isset(self::$lastPushed[$registryKey]) && self::$lastPushed[$registryKey] === $safeStock) {
            $this->log("Push redondant supprimé (produit ID " . $dolibarrProductId . ", boutique rowid " . $storeId
                . ", valeur " . $safeStock . " déjà poussée)", LOG_DEBUG);
            // Pas un saut : la valeur est DÉJÀ chez Shopify (confirmée plus tôt dans ce processus) ; le produit reste « poussé ».
            $this->batchRedundant[$dolibarrProductId] = (isset($this->batchRedundant[$dolibarrProductId]) ? $this->batchRedundant[$dolibarrProductId] : 0) + 1;
            return null;
        }

        return array(
            'productId' => $dolibarrProductId,
            'storeId' => $storeId,
            'storeLabel' => $storeLabel,
            'locationId' => $locationId,
            'inventoryItemId' => $shopifyInventoryItemId,
            'safeStock' => $safeStock,
            'registryKey' => $registryKey,
            'api' => $api,
        );
    }

    /**
     * Horloge monotone (mockable en test).
     *
     * @return float Secondes
     */
    protected function monotonicNow()
    {
        return microtime(true);
    }

    /**
     * Le budget de temps du lot est-il épuisé ? (re-review 66-1, MEDIUM-2)
     *
     * @return bool
     */
    private function isOverBudget()
    {
        return $this->batchMaxSeconds !== null && ($this->monotonicNow() - $this->batchStartedAt) > $this->batchMaxSeconds;
    }

    /**
     * Marque un article comme NON traité faute de temps : ni erreur ni push, l'appelant le remet en attente.
     *
     * @param array $entry Entrée préparée
     * @return void
     */
    private function deferEntry(array $entry)
    {
        $this->batchDeferred[$entry['productId']] = true;
        $this->log("Budget de temps du lot épuisé : produit ID " . $entry['productId'] . ", boutique rowid "
            . $entry['storeId'] . " reporté au prochain cycle", LOG_WARNING);
    }

    /**
     * Pousse un groupe (boutique, emplacement) : dédoublonne, puis traite par LOTS de
     * MAX_ITEMS_PER_MUTATION, chacun avec SA propre lecture de référence juste avant SON écriture
     * (review 66-1, MEDIUM-a : une référence lue pour 120 articles serait périmée pour le second lot).
     *
     * @param ShopifyApi $api      API de LA boutique du groupe
     * @param array      $entries  Entrées préparées par prepareStockPush()
     * @param array      $outcomes [IN/OUT] résultats par produit
     * @return void
     */
    private function pushGroup($api, array $entries, array &$outcomes)
    {
        // Défensif (review 66-1, LOW) : deux produits visant le MÊME (article, emplacement) dans un
        // lot enverraient deux deltas calculés sur la même référence — le second serait refusé. La
        // DERNIÈRE valeur gagne (même principe que le registre de dédup) ; l'entrée écartée n'est pas
        // enregistrée comme poussée.
        $byTarget = array();
        foreach ($entries as $position => $entry) {
            $targetKey = $entry['inventoryItemId'] . '|' . $entry['locationId'];
            if (isset($byTarget[$targetKey])) {
                $this->log("Deux produits visent le même article/emplacement (" . $targetKey . ") : la valeur du produit ID "
                    . $entry['productId'] . " remplace celle du produit ID " . $entries[$byTarget[$targetKey]]['productId'], LOG_WARNING);
                // L'entrée écartée n'est PAS un succès silencieux (re-review 66-1, LOW-1) : erreur de nature
                // `config` (valeur non poussée), avertissement si le produit a réussi ailleurs.
                $discarded = $entries[$byTarget[$targetKey]];
                $this->recordProductError($discarded['productId'], "Produit ID " . $discarded['productId'] . ", boutique '"
                    . $discarded['storeLabel'] . "' (rowid=" . $discarded['storeId'] . ") : même variante que le produit "
                    . $entry['productId'] . " (dernier dans l'ordre du lot, article " . $entry['inventoryItemId'] . ") — valeur non poussée, la dernière du lot l'emporte", 'config');
                unset($entries[$byTarget[$targetKey]]);
            }
            $byTarget[$targetKey] = $position;
        }

        foreach (array_chunk(array_values($entries), self::MAX_ITEMS_PER_MUTATION) as $chunkEntries) {
            if ($this->isOverBudget()) {
                foreach ($chunkEntries as $deferredEntry) {
                    $this->deferEntry($deferredEntry);
                }
                continue;
            }
            $this->pushChunk($api, $chunkEntries, $outcomes);
        }
    }

    /**
     * Lit la référence Shopify d'un lot (≤ MAX_ITEMS_PER_MUTATION articles), écrit le delta, isole les
     * échecs (Story 66-1, D1/D3/D5).
     *
     * @param ShopifyApi $api      API de LA boutique du lot
     * @param array      $entries  Entrées préparées (≤ MAX_ITEMS_PER_MUTATION)
     * @param array      $outcomes [IN/OUT] résultats par produit
     * @return void
     */
    private function pushChunk($api, array $entries, array &$outcomes)
    {
        // Payload en snake_case (cf. ImportProducts::updateInventoryQuantities()). AUCUNE référence
        // n'est posée ici : elle est LUE à la localisation visée par le résolveur ci-dessous.
        $rows = array();
        foreach ($entries as $position => $entry) {
            $rows[$position] = $this->buildQuantityRow($entry);
        }

        $failures = array();
        $this->resolveReferences($rows, $api, $failures);

        $readyPositions = array();
        foreach ($entries as $position => $entry) {
            $unreadable = $this->describeUnreadableReference($entry, $rows[$position], isset($failures[$position]) ? $failures[$position] : null);
            if ($unreadable !== null) {
                $this->failEntry($entry, array($unreadable['message']), $unreadable['kind']);
                continue;
            }
            $readyPositions[] = $position;
        }

        if (empty($readyPositions)) {
            return;
        }

        $chunkRows = array();
        foreach ($readyPositions as $position) {
            $chunkRows[] = $rows[$position];
            $entry = $entries[$position];
            $this->log("Push stock Shopify: boutique '" . $entry['storeLabel'] . "' (rowid=" . $entry['storeId']
                . "), inventory_item_id=" . $entry['inventoryItemId'] . ", location=" . $entry['locationId']
                . ", quantité=" . $entry['safeStock'], LOG_INFO);
        }

        // MEDIUM-2 (review passe 2, cosmétique — NON bloquant) : ce push sortant ne pose PAS le
        // flag SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS. Ce n'est PAS un oubli : l'écho webhook
        // Shopify (inventory_levels/update déclenché par notre propre mutation) arrive dans une
        // requête HTTP SÉPARÉE et ULTÉRIEURE, donc un flag in-memory posé ICI serait de toute
        // façon retombé avant l'arrivée de cet écho. L'anti-boucle réellement efficace est déjà
        // en place ailleurs : InventoryWebhookHandler pose PROCESSING_INVENTORY_WEBHOOK avant de
        // créer le mouvement de stock inbound, et runTrigger() rejette tout mouvement dont
        // origin_type == 'shopify_sync'. Aucune boucle infinie possible ; seul effet résiduel
        // accepté : un mouvement de stock Dolibarr redondant (mais non-bouclant).
        $sent = $this->sendQuantities($api, $chunkRows);
        if ($sent === null) {
            foreach ($readyPositions as $position) {
                $this->confirmEntry($entries[$position]);
            }
            return;
        }

        $kind = $sent['transient'] ? 'transient' : 'persistent';

        // D5 : une mutation Shopify est ATOMIQUE — un seul changeFromQuantity périmé (mouvement
        // concurrent entre la lecture et l'écriture) fait refuser le lot ENTIER, et l'index de
        // l'article fautif n'est pas fiable. On rejoue donc chaque article SEUL, après relecture —
        // MAIS UNIQUEMENT sur une userError (refus portant sur les articles — compare-and-swap OU autre :
        // article non stocké à l'emplacement, quantité hors bornes… sinon un seul article fautif ferait
        // échouer les 99 autres, re-review 66-1 HIGH-B). Un throttle, un 5xx, une exception réseau, un
        // 401/403 ou toute erreur de premier niveau n'a rien à voir avec un article : rejouer n articles un
        // par un multiplierait les appels sur une API déjà saturée ou refusée. Échec du lot entier.
        // Un article déjà appliqué relit delta = 0 et est sauté (jamais de double application).
        if (!$sent['replay'] || count($readyPositions) === 1) {
            foreach ($readyPositions as $position) {
                $this->failEntry($entries[$position], $sent['errors'], $kind);
            }
            return;
        }

        $this->log("Écriture groupée refusée (userErrors" . ($sent['cas'] ? ', compare-and-swap' : '') . ") pour " . count($readyPositions) . " article(s) ("
            . implode(', ', $sent['errors']) . ") — rejeu article par article après relecture", LOG_WARNING);
        foreach ($readyPositions as $position) {
            if ($this->isOverBudget()) {
                $this->deferEntry($entries[$position]);
                continue;
            }
            $this->replayEntry($api, $entries[$position]);
        }
    }

    /**
     * Rejoue UN article après relecture de sa référence (isolation D5).
     *
     * @param ShopifyApi $api   API de la boutique
     * @param array      $entry Entrée préparée
     * @return void
     */
    private function replayEntry($api, array $entry)
    {
        // Ligne NEUVE : aucune référence du premier passage ne survit (elle est périmée par hypothèse).
        $rows = array($this->buildQuantityRow($entry));
        $failures = array();
        $this->resolveReferences($rows, $api, $failures);

        $unreadable = $this->describeUnreadableReference($entry, $rows[0], isset($failures[0]) ? $failures[0] : null);
        if ($unreadable !== null) {
            $this->failEntry($entry, array($unreadable['message']), $unreadable['kind']);
            return;
        }

        $sent = $this->sendQuantities($api, $rows);
        if ($sent === null) {
            $this->confirmEntry($entry);
            return;
        }
        $this->failEntry($entry, $sent['errors'], $sent['transient'] ? 'transient' : 'persistent');
    }

    /**
     * Ligne de quantité sans aucune référence (format snake_case de ShopifyApi::inventorySetQuantities()).
     *
     * @param array $entry Entrée préparée
     * @return array
     */
    private function buildQuantityRow(array $entry)
    {
        return array(
            'inventory_item_id'    => $entry['inventoryItemId'],
            'location_id'          => $entry['locationId'],
            'available_adjustment' => $entry['safeStock'],
        );
    }

    /**
     * Lit la référence Shopify (available/on_hand) à l'emplacement visé via la primitive commune
     * InventoryReferenceResolver (la même que l'import, hotfix 2.5.7) — jamais une seconde implémentation.
     *
     * @param array      $rows     [IN/OUT] lignes de quantité
     * @param ShopifyApi $api      API de la boutique
     * @param array      $failures [OUT] échecs de lecture par index de ligne
     * @return void
     */
    private function resolveReferences(array &$rows, $api, array &$failures)
    {
        $resolver = new InventoryReferenceResolver();
        $logger = function ($message, $level) {
            $this->log($message, $level);
        };
        $resolver->resolve($rows, $api, $this->locationErrorCount, $logger, $failures);
    }

    /**
     * D3 : si la référence n'a pas pu être lue, l'article n'est PAS envoyé. Retourne le message
     * d'erreur explicite et sa nature (jamais de valeur inventée), ou null si la référence est lue.
     *
     * Natures : 'config' (emplacement absent/désactivé : défaut de configuration de CETTE boutique,
     * retenter ne sert à rien tant qu'il n'est pas corrigé), 'transient' (réseau, throttle, erreur
     * partielle : incident passager), 'persistent' (article non activé à l'emplacement).
     *
     * @param array      $entry   Entrée préparée
     * @param array      $row     Ligne après lecture
     * @param array|null $failure Échec de lecture signalé par le résolveur (null = aucun)
     * @return array{message:string,kind:string}|null
     */
    private function describeUnreadableReference(array $entry, array $row, $failure)
    {
        $prefix = "Produit ID " . $entry['productId'] . ", boutique '" . $entry['storeLabel'] . "' (rowid=" . $entry['storeId'] . ") : ";

        if ($failure !== null) {
            if ($failure['kind'] === 'location') {
                return array('kind' => 'config', 'message' => $prefix . "lecture du stock Shopify impossible, emplacement " . $entry['locationId']
                    . " invalide ou désactivé (" . $failure['reason'] . ") — configuration de la boutique à corriger : "
                    . $failure['message']);
            }
            if ($failure['kind'] === 'persistent') {
                return array('kind' => 'persistent', 'message' => $prefix . "lecture du stock Shopify refusée, erreur non transitoire ("
                    . $failure['message'] . ") — vérifier la connexion Shopify (jeton, droits de l'application)");
            }
            return array('kind' => 'transient', 'message' => $prefix . "lecture du stock Shopify impossible (" . $failure['message'] . ") — sera retenté");
        }

        if (!array_key_exists('current_shopify_quantity', $row) && !array_key_exists('on_hand_shopify_quantity', $row)) {
            return array('kind' => 'persistent', 'message' => $prefix . "article Shopify " . $entry['inventoryItemId'] . " absent de l'emplacement "
                . $entry['locationId'] . " (non activé ou non suivi à cet emplacement) — stock non poussé. Activer l'article à cet "
                . "emplacement dans Shopify ; la tentative sera renouvelée.");
        }

        return null;
    }

    /**
     * Envoie un lot de lignes déjà munies de leur référence.
     *
     * @param ShopifyApi $api  API de la boutique
     * @param array      $rows Lignes de quantité
     * @return array{errors:string[],cas:bool,replay:bool,transient:bool}|null null = succès confirmé. `replay` =
     *         au moins une userError (refus portant sur les articles) : seul cas qui justifie un rejeu
     *         article par article ; `cas` = compare-and-swap (journal) ; `transient` = throttle/5xx/réseau
     *         UNIQUEMENT (tout le reste est persistant).
     */
    private function sendQuantities($api, array $rows)
    {
        try {
            $response = $api->inventorySetQuantities($rows);
        } catch (\Throwable $e) {
            $this->log("Exception lors du push stock Shopify (" . count($rows) . " article(s)): " . $e->getMessage(), LOG_ERR);
            // Re-review 66-1 (HIGH-A) : transitoire = réseau/délai SEULEMENT ; toute autre exception
            // (configuration absente, 401…) est persistante.
            return array('errors' => array($e->getMessage()), 'cas' => false, 'replay' => false,
                'transient' => ShopifyApi::isTransientFailureMessage($e->getMessage()));
        }

        // Détecter les erreurs de la réponse agrégée normalisée (userErrors / failedCount / errors)
        if (!$this->responseHasError($response)) {
            return null;
        }

        $userErrors = (is_object($response) && !empty($response->userErrors)) ? (array) $response->userErrors : array();
        // Détection du compare-and-swap par le TEXTE : la mutation ne demande pas `userErrors.code`
        // (champ à vérifier dans la doc Admin API 2026-04 avant de l'ajouter ; non inventé ici). Le
        // drapeau `cas` ne sert plus qu'au journal : le rejeu vaut pour TOUTE userError.
        $cas = false;
        foreach ($userErrors as $userError) {
            $text = (is_object($userError) && isset($userError->message))
                ? (string) $userError->message
                : (is_string($userError) ? $userError : (string) json_encode($userError));
            if (preg_match('/changeFromQuantity|persisted quantity/i', $text)) {
                $cas = true;
            }
        }

        // Re-review 66-1 (HIGH-A) : sans userError, l'erreur est de premier niveau. Transitoire
        // UNIQUEMENT si c'est un throttle ou une erreur serveur déclarée ; 401, 403, ACCESS_DENIED,
        // schéma, inconnue = persistant. Réponse non-objet : corps illisible (passerelle 5xx).
        if (!is_object($response)) {
            $transient = true;
        } elseif (!empty($userErrors)) {
            $transient = false;
        } else {
            $transient = ShopifyApi::isTransientGraphQLErrors($response->errors ?? null);
        }

        return array('errors' => $this->extractResponseErrors($response), 'cas' => $cas, 'replay' => !empty($userErrors), 'transient' => $transient);
    }

    /**
     * Enregistre un succès CONFIRMÉ dans le registre de dédup (jamais avant : un push refusé ne
     * doit pas figer la valeur, Story 66-1 AC6) et le journalise.
     *
     * @param array $entry Entrée préparée
     * @return void
     */
    private function confirmEntry(array $entry)
    {
        // Registre borné (MEDIUM, review) : purge défensive avant écriture pour les contextes
        // CLI/CRON long-vivants (worker persistant traitant un très grand nombre de produits
        // distincts). Perte de l'optimisation de dédup uniquement, jamais de valeur périmée.
        if (count(self::$lastPushed) >= self::MAX_REGISTRY_SIZE) {
            self::$lastPushed = array();
            $this->log("Registre de consolidation stock réinitialisé (taille max " . self::MAX_REGISTRY_SIZE . " atteinte)", LOG_DEBUG);
        }

        // Succès : enregistrer la dernière valeur poussée pour ce couple
        self::$lastPushed[$entry['registryKey']] = $entry['safeStock'];
        $this->batchConfirmed[$entry['productId']] = (isset($this->batchConfirmed[$entry['productId']]) ? $this->batchConfirmed[$entry['productId']] : 0) + 1;
        $this->log("Stock Shopify mis à jour avec succès (produit ID " . $entry['productId'] . ", boutique rowid "
            . $entry['storeId'] . ", quantité " . $entry['safeStock'] . ")", LOG_INFO);
    }

    /**
     * Échec FINAL d'un article : journalise, mémorise l'erreur du produit (consolidée en fin de lot
     * par finalizeOutcomes()). Ne PAS enregistrer dans le registre : la valeur n'est pas confirmée
     * poussée → un prochain mouvement re-tentera.
     *
     * @param array    $entry  Entrée préparée
     * @param string[] $errors Messages d'erreur
     * @param string   $kind   'transient' | 'config' | 'persistent'
     * @return void
     */
    private function failEntry(array $entry, array $errors, $kind)
    {
        $this->log("Push stock Shopify en échec (" . $kind . ", produit ID " . $entry['productId'] . ", boutique rowid "
            . $entry['storeId'] . "): " . implode(', ', $errors), LOG_ERR);
        foreach ($errors as $message) {
            $this->recordProductError($entry['productId'], $message, $kind);
        }
    }

    /**
     * Enregistre un saut SANS écriture et SANS erreur, avec son motif (2.6.3). Le contrat de retour de prepareStockPush()
     * (`null` = skip non bloquant) est conservé : seul le POURQUOI est ajouté, pour que le recalage ne compte plus « poussé »
     * un produit qui n'a rien reçu. Aucun LOG_WARNING ici : cette méthode est aussi atteinte par le drainage de la file, à
     * chaque essai de chaque produit ; l'avertissement est émis une fois par produit et par passe par le service de recalage.
     *
     * @param int    $dolibarrProductId ID produit
     * @param int    $storeId           Boutique (0 = legacy / aucune précisée)
     * @param string $storeLabel        Libellé de la boutique
     * @param string $reason            Code du motif (clé de SKIP_KINDS)
     * @param string $message           Détail en français
     * @param string|null $kindOverride Nature imposée (`actionable`/`expected`/`structural`) ; null = nature déclarée du motif
     * @return void
     * @since 2.6.3
     */
    private function recordSkip($dolibarrProductId, $storeId, $storeLabel, $reason, $message, $kindOverride = null)
    {
        $this->batchSkips[$dolibarrProductId][] = array(
            'storeId' => (int) $storeId,
            'storeLabel' => (string) $storeLabel,
            'reason' => (string) $reason,
            'message' => (string) $message,
            'kind' => $kindOverride !== null ? $kindOverride : (isset(self::SKIP_KINDS[$reason]) ? self::SKIP_KINDS[$reason] : 'actionable'),
        );
    }

    /**
     * Détail en français d'un motif de saut posé par la résolution de l'article Shopify.
     *
     * @param string $reason Code du motif
     * @return string
     * @since 2.6.3
     */
    private function describeSkipReason($reason)
    {
        $messages = array(
            'sku_no_match' => "aucune variante Shopify ne porte la référence du produit (SKU sans correspondance)",
            'not_mapped' => "produit introuvable chez Shopify par sa référence (SKU) et non rattaché",
            'no_variants' => "aucune variante Shopify lue (produit absent ou lecture incomplète)",
            'no_inventory_item' => "la variante Shopify correspondante n'a pas d'article d'inventaire",
            'no_location' => "aucun emplacement Shopify configuré pour cette boutique",
            'product_not_found' => "produit Dolibarr introuvable",
            'no_api' => "API Shopify indisponible",
            'unlinked_child' => "déclinaison déliée de son produit parent : aucun stock poussé",
            'api_cap' => "plafond de résolutions API atteint pour cette requête",
            'variable_parent' => "produit parent de déclinaisons : le stock est porté par les déclinaisons",
        );
        return isset($messages[$reason]) ? $messages[$reason] : "article d'inventaire Shopify non résolu";
    }

    /**
     * Mémorise une erreur d'un produit pour la consolidation de fin de lot.
     *
     * @param int    $dolibarrProductId ID produit
     * @param string $message           Message
     * @param string $kind              'transient' | 'config' | 'persistent' | 'awaiting_location'
     * @param int    $storeId           Boutique concernée (0 = non précisée)
     * @return void
     */
    private function recordProductError($dolibarrProductId, $message, $kind, $storeId = 0)
    {
        $this->batchPending[$dolibarrProductId][] = array('kind' => $kind, 'message' => (string) $message, 'storeId' => (int) $storeId);
    }

    /**
     * Consolide les erreurs de chaque produit en fin de lot (review 66-1, MEDIUM-b/c) :
     *  - une erreur 'persistent' ou 'transient' fait échouer le produit (code -1) ;
     *  - `consumeTry` n'est vrai que si au moins une erreur est 'persistent' : un incident transitoire
     *    ou une erreur de configuration ne consomme PAS les essais de la file (une panne Shopify ne
     *    doit pas envoyer tout le lot en dead-letter ; le backoff complet reste hors périmètre) ;
     *  - une erreur 'config' (emplacement absent/désactivé d'UNE boutique) ne fait pas échouer le
     *    produit si au moins une autre boutique a été confirmée : elle devient un avertissement
     *    (`warnings`), jamais silencieuse (LOG_ERR). Sans aucune boutique réussie, le produit échoue
     *    (code -1) SANS consommer d'essai, avec le message explicite.
     *
     * @param array $outcomes [IN/OUT] résultats par produit
     * @return void
     */
    private function finalizeOutcomes(array &$outcomes)
    {
        foreach ($outcomes as $dolibarrProductId => &$outcome) {
            if (!empty($this->batchDeferred[$dolibarrProductId])) {
                $outcome['deferred'] = true;
            }
            if (empty($this->batchPending[$dolibarrProductId])) {
                $this->classifySkips($dolibarrProductId, $outcome);
                continue;
            }
            $all = array();
            $blocking = array();
            $config = array();
            $awaiting = array(); // [rowid boutique => message] : boutiques secondaires sans emplacement détecté
            foreach ($this->batchPending[$dolibarrProductId] as $pending) {
                $all[] = $pending['message'];
                if ($pending['kind'] === 'config') {
                    $config[] = $pending['message'];
                } elseif ($pending['kind'] === 'awaiting_location' && !empty($pending['storeId'])) {
                    $awaiting[(int) $pending['storeId']] = $pending['message'];
                } else {
                    $blocking[] = $pending;
                }
            }

            if (!empty($blocking)) {
                $outcome['code'] = -1;
                $outcome['errors'] = array_merge($outcome['errors'], $all);
                $consume = false;
                foreach ($blocking as $pending) {
                    if ($pending['kind'] === 'persistent') {
                        $consume = true;
                    }
                }
                $outcome['consumeTry'] = $consume;
            } elseif (!empty($awaiting) && empty($config)) {
                // Seul défaut : une ou plusieurs secondaires sans emplacement. Toute AUTRE boutique du produit est donc soit
                // confirmée, soit écartée sans erreur (aucun envoi à faire) : le produit échoue pour l'appelant (stock non
                // envoyé à ces boutiques), sans consommer d'essai, et la file ne repousse ensuite QUE ces boutiques.
                $outcome['code'] = -1;
                $outcome['errors'] = array_merge($outcome['errors'], array_values($awaiting));
                $outcome['consumeTry'] = false;
                $outcome['awaiting'] = $awaiting;
                $outcome['awaitingOnly'] = true;
            } elseif (!empty($awaiting)) {
                // Une autre boutique a une erreur de configuration NON confirmée (jamais poussée) en plus de l'attente
                // d'emplacement : aucune restriction (le marqueur n'est posé que si chaque boutique exclue a réellement été
                // confirmée). Reprise libre de TOUTES les boutiques, sans consommer d'essai, borne de 24 h de la file.
                $outcome['code'] = -1;
                $outcome['errors'] = array_merge($outcome['errors'], $all);
                $outcome['consumeTry'] = false;
            } elseif (!empty($this->batchConfirmed[$dolibarrProductId])) {
                $outcome['warnings'] = array_merge($outcome['warnings'], $config);
            } else {
                $outcome['code'] = -1;
                $outcome['errors'] = array_merge($outcome['errors'], $config);
                $outcome['consumeTry'] = false;
            }

            if ($outcome['code'] === -1) {
                $this->errors = array_merge($this->errors, $all);
            }
            $this->classifySkips($dolibarrProductId, $outcome);
        }
        unset($outcome);
    }

    /**
     * Expose les sauts d'un produit dans son outcome (2.6.3) — clés ADDITIVES, aucun appelant existant n'en dépend :
     *  - `skips` : tous les sauts du produit (`{storeId, storeLabel, reason, message, kind}`) ;
     *  - `skipped` = true : produit sans erreur, sans écriture confirmée ni valeur déjà à jour, avec au moins un saut
     *    qui n'est pas purement structurel — le recalage ne doit PAS le compter « poussé » ;
     *  - `structural` = true : même cas, mais tous les sauts sont structurels (parent de déclinaisons) ;
     *  - produit confirmé (ou déjà à jour) sur une boutique : il reste « poussé », les sauts ACTIONNABLES des autres
     *    boutiques deviennent des `warnings` (même canal que les erreurs de configuration) ; jamais pour un saut attendu.
     * Un produit en erreur (`code` -1) ou reporté faute de temps garde ses sauts en `skips` mais n'est jamais `skipped`.
     *
     * @param int   $dolibarrProductId ID produit
     * @param array $outcome           [IN/OUT] résultat du produit
     * @return void
     */
    private function classifySkips($dolibarrProductId, array &$outcome)
    {
        if (empty($this->batchSkips[$dolibarrProductId])) {
            return;
        }
        $skips = $this->batchSkips[$dolibarrProductId];
        $outcome['skips'] = $skips;
        if ($outcome['code'] !== 0 || !empty($outcome['deferred'])) {
            return;
        }
        if (!empty($this->batchConfirmed[$dolibarrProductId]) || !empty($this->batchRedundant[$dolibarrProductId])) {
            foreach ($skips as $skip) {
                if ($skip['kind'] === 'actionable') {
                    $outcome['warnings'][] = "Boutique '" . $skip['storeLabel'] . "' (rowid=" . $skip['storeId'] . ") : stock non envoyé, " . $skip['message'];
                }
            }
            return;
        }
        $onlyStructural = true;
        foreach ($skips as $skip) {
            if ($skip['kind'] !== 'structural') {
                $onlyStructural = false;
            }
        }
        if ($onlyStructural) {
            $outcome['structural'] = true;
        } else {
            $outcome['skipped'] = true;
        }
    }

    /**
     * Charge le produit et résout la valeur de stock (réel/virtuel) à pousser.
     *
     * @param int        $dolibarrProductId ID produit Dolibarr
     * @param array|null $failure           [OUT] story 67-11 : `null` ou `['kind' => 'transient'|'persistent', 'message' => string]`
     *                                      quand un KIT à composition invalide n'a aucune valeur à envoyer
     * @return int|null Valeur de stock (peut être négative avant plancher), ou null si erreur de chargement ou kit invalide
     */
    protected function resolveStockValue($dolibarrProductId, &$failure = null)
    {
        $failure = null;
        $product = $this->loadStockProduct($dolibarrProductId);
        if ($product === null) {
            return null;
        }

        return $this->getStockValue($product, 0, $failure);
    }

    /**
     * Valeur de stock (réel/virtuel selon le réglage de CETTE boutique) à pousser pour un produit.
     * storeId 0 = portée globale (chemin historique sans boutique).
     *
     * @param int        $dolibarrProductId ID produit Dolibarr
     * @param int        $storeId           Rowid boutique (0 = portée globale)
     * @param array|null $failure           [OUT] voir resolveStockValue()
     * @return int|null Valeur de stock (peut être négative avant plancher), ou null si le produit n'est pas chargeable ou le kit invalide
     * @since 2.6.3
     */
    protected function resolveStockValueForStore($dolibarrProductId, $storeId, &$failure = null)
    {
        $failure = null;
        $product = $this->loadStockProduct($dolibarrProductId);
        if ($product === null) {
            return null;
        }

        return $this->getStockValue($product, (int) $storeId, $failure);
    }

    /**
     * Valeur de stock d'une boutique, planchée à 0 (Shopify refuse les stocks négatifs), avec un WARNING par boutique.
     *
     * @param int        $dolibarrProductId ID produit Dolibarr
     * @param int        $storeId           Rowid boutique (0 = portée globale)
     * @param array|null $failure           [OUT] voir resolveStockValue()
     * @return int|null Stock planché, ou null si le produit n'est pas chargeable ou le kit invalide
     */
    private function resolveSafeStockForStore($dolibarrProductId, $storeId, &$failure = null)
    {
        $stock = $this->resolveStockValueForStore($dolibarrProductId, $storeId, $failure);
        if ($stock === null) {
            return null;
        }
        $safeStock = max(0, (int) $stock);
        if ($safeStock != $stock) {
            $this->log("Stock négatif (" . $stock . ") ajusté à 0 pour Shopify (boutique rowid=" . (int) $storeId . ")", LOG_WARNING);
        }
        return $safeStock;
    }

    /**
     * Instance StoreSettings du déclencheur (paresseuse, réutilisée : profite du cache de StoreSettings).
     *
     * @return StoreSettings
     */
    protected function getStoreSettings()
    {
        if ($this->storeSettings === null) {
            $this->storeSettings = $this->createStoreSettings();
        }
        return $this->storeSettings;
    }

    /**
     * Factory protégée de StoreSettings (surchargeable en test).
     *
     * @return StoreSettings
     */
    protected function createStoreSettings()
    {
        return new StoreSettings($this->db, $this->entity);
    }

    /**
     * Charge le produit et ses stocks une seule fois par lot.
     *
     * @param int $dolibarrProductId ID produit Dolibarr
     * @return Product|null null (et erreur enregistrée) si le produit n'est pas chargeable
     */
    private function loadStockProduct($dolibarrProductId)
    {
        $dolibarrProductId = (int) $dolibarrProductId;
        if (array_key_exists($dolibarrProductId, $this->batchProducts)) {
            return $this->batchProducts[$dolibarrProductId];
        }

        $product = new Product($this->db);
        $result = $product->fetch($dolibarrProductId);
        if ($result <= 0) {
            $this->log("Erreur lors du chargement du produit ID: " . $dolibarrProductId, LOG_ERR);
            $this->errors[] = isset($product->error) ? $product->error : ('fetch failed for product ' . $dolibarrProductId);
            return null;
        }

        // Charger les stocks du produit
        $product->load_stock('warehouseopen,warehouseinternal');

        $this->batchProducts[$dolibarrProductId] = $product;
        return $product;
    }

    /**
     * Retourne la liste des boutiques actives de l'entité.
     *
     * @return array Tableau d'objets boutique (vide = chemin legacy)
     */
    protected function getActiveStores()
    {
        $storeService = new StoreService($this->db, $this->entity);
        return $storeService->getAll(true);
    }

    /**
     * Compte le nombre TOTAL de boutiques déclarées de l'entité, actives ou non (CRITICAL-2, code
     * review ; MEDIUM-1, review passe 2).
     *
     * Utilisé UNIQUEMENT pour distinguer, quand `getActiveStores()` est vide :
     *   - « aucune boutique jamais déclarée » (retour 0 → legacy pré-Epic-47, chemin global légitime)
     *   - « des boutiques existent mais sont toutes inactives » (retour > 0 → jamais de legacy)
     *   - « erreur SQL indéterminée lors du comptage » (retour null → jamais de legacy, MEDIUM-1 :
     *     contrairement à l'ancien `getAllStores()` basé sur `StoreService::getAll()`, dont le
     *     tableau vide était ambigu entre "aucune boutique" et "erreur SQL").
     *
     * @return int|null Nombre de boutiques déclarées (>= 0), ou null si erreur SQL indéterminée.
     */
    protected function countDeclaredStores()
    {
        $storeService = new StoreService($this->db, $this->entity);
        return $storeService->countAllOrNull();
    }

    /**
     * Gate licence par boutique, mise en cache process-scoped (HIGH-1, code review).
     *
     * doli2shopStoreSyncAllowed() peut déclencher un curl bloquant (timeout 10s) pour une
     * boutique secondaire dont le cache DB 5 minutes a expiré. Un mouvement de stock étant
     * désormais poussé PAR LIGNE (une expédition de N lignes = N mouvements), sans ce cache
     * process-scoped une même boutique pourrait re-déclencher inutilement la gate N fois dans
     * la même requête. Bornée à MAX_REGISTRY_SIZE.
     *
     * @param object|null $store Boutique (null = chemin legacy, jamais de gate)
     * @return array ['allowed'=>bool, 'status'=>string, 'reason'=>string]
     */
    protected function isStoreSyncAllowed($store)
    {
        $storeId = ($store !== null && !empty($store->rowid)) ? (int) $store->rowid : 0;

        if (isset(self::$licenseGateCache[$storeId])) {
            return self::$licenseGateCache[$storeId];
        }

        $result = doli2shopStoreSyncAllowed($store);

        if (count(self::$licenseGateCache) >= self::MAX_REGISTRY_SIZE) {
            self::$licenseGateCache = array();
            $this->log("Cache gate licence réinitialisé (taille max " . self::MAX_REGISTRY_SIZE . " atteinte)", LOG_DEBUG);
        }
        self::$licenseGateCache[$storeId] = $result;

        return $result;
    }

    /**
     * Instancie l'API Shopify pour une boutique donnée (ou l'API legacy si $store === null).
     *
     * @param object|null $store Boutique (null = legacy entité/constantes)
     * @return ShopifyApi|null
     */
    protected function buildApiForStore($store)
    {
        if ($store === null) {
            return $this->api;
        }
        return ShopifyApi::forStore($this->db, $store, $this->entity);
    }

    /**
     * Résout la location Shopify (GID) à cibler pour une boutique.
     *
     * @param object|null $store Boutique (null = legacy → constante globale)
     * @return string GID location (gid://shopify/Location/N) ou '' si non résolue
     */
    protected function resolveLocationId($store)
    {
        if ($store !== null && !empty($store->location_id)) {
            return $this->toLocationGid($store->location_id);
        }
        if (ShopifyApi::isSecondaryStore($store)) {
            // 2.6.3 : jamais de repli sur l'emplacement de la boutique par défaut pour une boutique secondaire, et AUCUNE
            // détection ici (transaction du mouvement de stock : pas d'appel réseau, pas d'écriture). L'appelant consigne
            // UN avertissement quand rien n'est résolu.
            return '';
        }
        $locationId = getDolGlobalString('DOLI2SHOP_LOCATION_ID', '');
        if (!empty($locationId)) {
            return $this->toLocationGid($locationId);
        }
        return '';
    }

    /**
     * Normalise un identifiant de location en GID Shopify.
     *
     * @param string $raw Identifiant brut (numérique ou déjà GID)
     * @return string GID (gid://shopify/Location/N)
     */
    private function toLocationGid($raw)
    {
        $raw = (string) $raw;
        if (strpos($raw, 'gid://') === 0) {
            return $raw;
        }
        return 'gid://shopify/Location/' . $raw;
    }

    /**
     * Normalise un identifiant d'inventory item en GID Shopify.
     *
     * @param string $raw Identifiant brut (numérique ou déjà GID)
     * @return string GID (gid://shopify/InventoryItem/N)
     */
    private function toInventoryItemGid($raw)
    {
        $raw = (string) $raw;
        if (strpos($raw, 'gid://') === 0) {
            return $raw;
        }
        return 'gid://shopify/InventoryItem/' . $raw;
    }

    /**
     * Détecte si une réponse inventorySetQuantities agrégée contient une erreur.
     *
     * @param object|null $response Réponse agrégée normalisée (cf. ShopifyApi::inventorySetQuantities())
     * @return bool True si erreur détectée
     */
    private function responseHasError($response)
    {
        if (!is_object($response)) {
            return true;
        }
        if (!empty($response->errors)) {
            return true;
        }
        if (!empty($response->userErrors)) {
            return true;
        }
        if (isset($response->failedCount) && (int) $response->failedCount > 0) {
            return true;
        }
        return false;
    }

    /**
     * Extrait les messages d'erreur d'une réponse inventorySetQuantities agrégée.
     *
     * @param object|null $response Réponse agrégée normalisée
     * @return array Messages d'erreur (jamais vide si responseHasError() est vrai)
     */
    private function extractResponseErrors($response)
    {
        $messages = array();
        if (!is_object($response)) {
            return array('Réponse API invalide (non-objet)');
        }
        if (!empty($response->errors)) {
            foreach ((array) $response->errors as $err) {
                if (is_object($err) && isset($err->message)) {
                    $messages[] = (string) $err->message;
                } elseif (is_string($err)) {
                    $messages[] = $err;
                } else {
                    $messages[] = json_encode($err);
                }
            }
        }
        if (!empty($response->userErrors)) {
            foreach ((array) $response->userErrors as $err) {
                $field = (is_object($err) && isset($err->field))
                    ? (is_array($err->field) ? implode('.', $err->field) : $err->field)
                    : '';
                $msg = (is_object($err) && isset($err->message))
                    ? $err->message
                    : (is_string($err) ? $err : json_encode($err));
                $messages[] = trim($field . ': ' . $msg, ': ');
            }
        }
        if (empty($messages) && isset($response->failedCount) && (int) $response->failedCount > 0) {
            $messages[] = 'failedCount=' . (int) $response->failedCount;
        }
        return $messages;
    }

    /**
     * Obtenir l'ID d'inventaire Shopify pour un produit Dolibarr, filtré par boutique.
     *
     * Source DB PRIORITAIRE mais OPTIONNELLE (CRITICAL-1, code review) : llx_doli2shop_inventory
     * n'a aucun writer dans le dépôt à ce jour (table vide en prod) — cette méthode retourne donc
     * systématiquement null en prod actuellement. Elle reste appelée en premier (source la plus
     * fiable et la moins coûteuse SI un jour peuplée), mais son échec n'est PAS bloquant :
     * resolveInventoryItemId() bascule alors sur le fallback API obligatoire
     * (resolveInventoryItemIdViaApi()).
     *
     * Invariant CLAUDE.dolibarr.md §14 : filtre fk_store conditionné à store_id > 0 ;
     * store_id == 0 (legacy) = pas de filtre boutique.
     *
     * @param int $dolibarrProductId ID du produit Dolibarr
     * @param int $storeId           Rowid boutique (0 = legacy, pas de filtre fk_store)
     * @return string|null GID inventory item, ou null si non trouvé
     */
    protected function getShopifyInventoryId($dolibarrProductId, $storeId = 0)
    {
        $sql = "SELECT shopify_inventory_item_id FROM " . MAIN_DB_PREFIX . "doli2shop_inventory";
        $sql .= " WHERE fk_product = " . ((int) $dolibarrProductId);
        $sql .= " AND entity = " . ((int) $this->entity);
        // Filtre fk_store conditionnel (invariant §14) : jamais de filtre si storeId == 0
        if ((int) $storeId > 0) {
            $sql .= " AND fk_store = " . ((int) $storeId);
        }
        $sql .= " LIMIT 1";

        $resql = $this->db->query($sql);
        if ($resql && $this->db->num_rows($resql) > 0) {
            $obj = $this->db->fetch_object($resql);
            $this->db->free($resql);
            if (!empty($obj->shopify_inventory_item_id)) {
                return $this->toInventoryItemGid($obj->shopify_inventory_item_id);
            }
            return null;
        } elseif ($resql) {
            $this->db->free($resql);
        }

        return null;
    }

    /**
     * Résout l'inventory item id Shopify d'un produit pour une boutique donnée (CRITICAL-1, code review).
     *
     * Orchestration à 2 sources : llx_doli2shop_inventory en priorité (rapide, source directe si
     * un jour peuplée), puis fallback OBLIGATOIRE via l'API Shopify (resolveInventoryItemIdViaApi())
     * — sans ce fallback, la table étant vide en prod, AUCUN produit ne serait jamais résolu et le
     * push resterait un no-op silencieux malgré tout le reste de la story branché correctement.
     *
     * @param int         $dolibarrProductId ID du produit Dolibarr
     * @param int         $storeId           Rowid boutique (0 = legacy)
     * @param ShopifyApi  $api               Instance API de LA boutique courante (jamais une autre)
     * @return string|false|null GID inventory item ; null = rien à envoyer (non mappé, enfant délié, plafond) ; false = ÉCHEC de résolution (exception : à rapporter, jamais un skip muet)
     */
    protected function resolveInventoryItemId($dolibarrProductId, $storeId, $api, $bypassApiResolutionCap = false)
    {
        // 2.6.3 : remise à zéro du motif de saut en TÊTE (jamais de fuite d'un produit précédent sur le suivant).
        $this->lastInventoryResolutionReason = null;

        // Hotfix 2.6.2 : un enfant DÉLIÉ (variant_repair_status = 2, plus de déclinaison) ne pousse plus aucun
        // stock — ni via la table d'inventaire (ancienne variante), ni via l'API (cf. resolveInventoryItemIdViaApi()).
        if ($this->isUnlinkedChild($dolibarrProductId, $storeId)) {
            $this->log("resolveInventoryItemId - produit Dolibarr ID " . (int) $dolibarrProductId . " : enfant délié de son ancien parent, aucun stock poussé vers Shopify", LOG_DEBUG);
            $this->lastInventoryResolutionReason = 'unlinked_child';
            return null;
        }

        $viaDb = $this->getShopifyInventoryId($dolibarrProductId, $storeId);
        if (!empty($viaDb)) {
            return $viaDb;
        }

        // HIGH-1 (review passe 2) : plafond de résolutions API par requête. La table
        // llx_doli2shop_inventory étant vide en prod (avant le write-through ci-dessous), CHAQUE
        // ligne de mouvement de stock retombait sur ce fallback API bloquant (1-6 appels GraphQL
        // synchrones) DANS la transaction de validation d'expédition Dolibarr. Au-delà du plafond,
        // on skip explicitement (jamais d'appel API) plutôt que de risquer un timeout proportionnel
        // au nombre de lignes — rattrapage attendu par le CRON de filet (Story 52-2).
        //
        // HIGH-1 (review 52-2) : le plafond protège le chemin SYNCHRONE (trigger → Expedition::valid()).
        // Le recalage batch (StockRecalageService) est un contexte admin DÉLIBÉRÉ, borné par
        // BATCH_SIZE + set_time_limit(0) + rate-limit du client API + write-through (passes suivantes
        // gratuites). Il DOIT résoudre TOUS les produits × TOUTES les boutiques (sinon skips silencieux
        // comptés "poussés" → recalage incomplet en multi-boutiques). Il passe donc $bypassApiResolutionCap=true.
        if (!$bypassApiResolutionCap && self::$apiResolutionsThisRequest >= self::MAX_API_RESOLUTIONS_PER_REQUEST) {
            $this->log("Plafond de résolutions API atteint (" . self::MAX_API_RESOLUTIONS_PER_REQUEST
                . ") pour cette requête, skip résolution API produit ID " . $dolibarrProductId
                . " sur la boutique rowid " . $storeId . " — rattrapage par CRON 52-2", LOG_WARNING);
            $this->lastInventoryResolutionReason = 'api_cap';
            return null;
        }
        self::$apiResolutionsThisRequest++;

        return $this->resolveInventoryItemIdViaApi($dolibarrProductId, $storeId, $api);
    }

    /**
     * Résout l'inventory item id Shopify DEPUIS L'API, en répliquant le flux CRON fonctionnel
     * (ImportProducts::syncInventoryOnly() l.566 + updateSingleVariantStock() l.643) — CRITICAL-1.
     *
     * 1) Récupère le shopifyProductId mappé localement (llx_doli2shop_products, fk_store
     *    conditionnel). Fallback : recherche par SKU via ShopifyApi::findProductBySku($ref).
     * 2) $api->getProductVariants($shopifyProductId) (legacyResourceId numérique, PAS un GID —
     *    la méthode construit elle-même le GID produit en interne).
     * 3) Matche la variante par SKU strict (= $product->ref) ; si aucune correspondance stricte
     *    et une seule variante Shopify existe (produit simple), la retient par défaut.
     * 4) Lit $variant->inventoryItemId (déjà un GID Shopify, exposé à plat par getProductVariants()).
     *
     * Scope STRICTEMENT borné à 1 produit — jamais d'instanciation d'ImportProducts complet ici
     * (risque de timeout catalogue, cf. Dev Notes story 52-1) : seuls les 2 appels API ciblés sont
     * réutilisés.
     *
     * @param int        $dolibarrProductId ID du produit Dolibarr
     * @param int        $storeId           Rowid boutique (0 = legacy, pas de filtre fk_store)
     * @param ShopifyApi $api               Instance API de la boutique courante
     * @return string|false|null GID inventory item ; null = non résolu (rien à envoyer) ; false = échec de résolution (exception)
     */
    protected function resolveInventoryItemIdViaApi($dolibarrProductId, $storeId, $api)
    {
        if ($api === null) {
            $this->lastInventoryResolutionReason = 'no_api';
            return null;
        }

        $productRef = $this->getProductRef($dolibarrProductId);
        if ($productRef === null) {
            $this->log("Résolution API impossible : produit Dolibarr ID " . $dolibarrProductId . " introuvable", LOG_WARNING);
            $this->lastInventoryResolutionReason = 'product_not_found';
            return null;
        }

        // Hotfix 2.6.2 : enfant délié -> ni mapping (getShopifyProductId() l'ignore), ni recherche par SKU,
        // ni repli « une seule variante Shopify » : ce repli aurait retenu la DERNIÈRE variante du produit de
        // l'ancien parent et y aurait écrasé son stock par celui de l'enfant délié.
        if ($this->isUnlinkedChild($dolibarrProductId, $storeId)) {
            $this->lastInventoryResolutionReason = 'unlinked_child';
            return null;
        }

        $shopifyProductId = $this->getShopifyProductId($dolibarrProductId, $storeId);

        if (empty($shopifyProductId)) {
            try {
                $shopifyProduct = $api->findProductBySku($productRef);
            } catch (\Throwable $e) {
                $this->log("Exception findProductBySku (produit ID " . $dolibarrProductId . ", ref " . $productRef
                    . "): " . $e->getMessage(), LOG_ERR);
                return false;
            }
            if (empty($shopifyProduct) || empty($shopifyProduct->legacyResourceId)) {
                $this->log("Produit Shopify introuvable par SKU '" . $productRef . "' (produit ID " . $dolibarrProductId . ")", LOG_DEBUG);
                $this->lastInventoryResolutionReason = 'not_mapped';
                return null;
            }
            $shopifyProductId = $shopifyProduct->legacyResourceId;
        }

        try {
            $variants = $api->getProductVariants($shopifyProductId);
        } catch (\Throwable $e) {
            $this->log("Exception getProductVariants (Shopify product ID " . $shopifyProductId . ", produit Dolibarr ID "
                . $dolibarrProductId . "): " . $e->getMessage(), LOG_ERR);
            return false;
        }

        if (empty($variants)) {
            // R1-L1 : getProductVariants() rend `[]` pour un produit absent ET pour une lecture incomplète (page illisible, plafond de
            // pages) : le libellé ne prétend donc plus que « le produit n'a aucune variante ».
            $this->log("Aucune variante Shopify lue pour le produit Shopify ID " . $shopifyProductId
                . " (produit Dolibarr ID " . $dolibarrProductId . ")", LOG_DEBUG);
            $this->lastInventoryResolutionReason = 'no_variants';
            return null;
        }

        $matchedVariant = null;
        foreach ($variants as $variant) {
            if (!empty($variant->sku) && $variant->sku === $productRef) {
                $matchedVariant = $variant;
                break;
            }
        }
        // Produit simple sans correspondance SKU stricte : une seule variante Shopify → la retenir
        if ($matchedVariant === null && count($variants) === 1) {
            $matchedVariant = $variants[0];
        }

        if ($matchedVariant === null || empty($matchedVariant->inventoryItemId)) {
            $this->log("Aucune variante Shopify correspondante avec inventoryItemId pour le produit ID "
                . $dolibarrProductId . " (ref " . $productRef . ")", LOG_DEBUG);
            if ($matchedVariant !== null) {
                $this->lastInventoryResolutionReason = 'no_inventory_item';
            } elseif ($this->isVariableParent($dolibarrProductId)) {
                // Évalué AU POINT D'ÉCHEC seulement (plusieurs variantes, aucune au SKU) : aucun chemin de réussite touché.
                // Un parent de déclinaisons ne porte pas de stock : les variantes Shopify portent la référence des ENFANTS.
                $this->lastInventoryResolutionReason = 'variable_parent';
            } else {
                $this->lastInventoryResolutionReason = 'sku_no_match';
            }
            return null;
        }

        // inventoryItemId déjà un GID (exposé tel quel par getProductVariants()) ; toInventoryItemGid()
        // est idempotent — défense en profondeur si jamais un id numérique brut était renvoyé.
        $resolvedGid = $this->toInventoryItemGid($matchedVariant->inventoryItemId);

        // HIGH-1 (review passe 2) — write-through : persiste le résultat dans llx_doli2shop_inventory
        // pour que les mouvements SUIVANTS de ce même produit/boutique lisent la table (0 appel API)
        // au lieu de re-tenter systématiquement le fallback API. Best-effort, jamais bloquant.
        $this->persistResolvedInventoryItemId($dolibarrProductId, $storeId, $resolvedGid);

        return $resolvedGid;
    }

    /**
     * Persiste (write-through) l'inventory item id résolu via l'API dans llx_doli2shop_inventory
     * (HIGH-1, review passe 2) : chaque produit n'est ainsi résolu via l'API Shopify qu'UNE seule
     * fois — les mouvements suivants de ce couple (produit, boutique) sont lus directement en base
     * par `getShopifyInventoryId()` (0 appel API, rapide), ce qui réduit fortement la pression sur
     * le plafond `MAX_API_RESOLUTIONS_PER_REQUEST`.
     *
     * La clé métier de LOOKUP (utilisée par `getShopifyInventoryId()`) est (fk_product, fk_store,
     * entity), mais la contrainte UNIQUE réelle de la table porte sur
     * (shopify_inventory_item_id, entity, fk_store) (cf. sql/llx_doli2shop_inventory.sql, Epic 47-2).
     * Ces deux clés ne coïncident pas forcément : si l'inventory_item_id Shopify d'un produit change
     * (variante recréée côté Shopify), un simple `INSERT ... ON DUPLICATE KEY UPDATE` sur la seule UK
     * réelle laisserait une ligne OBSOLÈTE en base (ancien item_id, même produit/boutique) en plus de
     * la nouvelle — la lecture suivante de `getShopifyInventoryId()` (LIMIT 1, sans ORDER BY
     * déterministe) pourrait alors renvoyer indifféremment l'ancienne ou la nouvelle valeur. On purge
     * donc explicitement toute ligne obsolète du même (fk_product, fk_store, entity) AVANT l'upsert
     * par UK réelle.
     *
     * `$db->escape()` sur toute valeur dynamique, filtre entity systématique, fk_store toujours
     * renseigné (0 = legacy, colonne NOT NULL DEFAULT 0 — pas de filtre conditionnel nécessaire ici
     * car on écrit la valeur telle quelle, invariant §14 ne concerne que les clauses WHERE de lecture
     * globale). Transaction explicite. Best-effort strict : toute erreur SQL est loggée en
     * LOG_WARNING mais JAMAIS bloquante (non-blocage Dolibarr) — un échec de persistance n'empêche
     * pas le push courant de réussir, seul l'optimisme du cache est perdu pour ce produit.
     *
     * @param int    $dolibarrProductId ID produit Dolibarr
     * @param int    $storeId           Rowid boutique (0 = legacy)
     * @param string $inventoryItemGid  GID inventory item résolu via l'API (gid://shopify/InventoryItem/N)
     * @return void
     */
    protected function persistResolvedInventoryItemId($dolibarrProductId, $storeId, $inventoryItemGid)
    {
        if (empty($inventoryItemGid)) {
            return;
        }

        $dolibarrProductId = (int) $dolibarrProductId;
        $storeId = (int) $storeId;
        $entity = (int) $this->entity;
        $rawItemId = $this->db->escape($this->fromInventoryItemGid($inventoryItemGid));

        $this->db->begin();

        // Purge des lignes obsolètes du même (fk_product, fk_store, entity) portant un item_id
        // DIFFÉRENT (cf. docblock : clé de lookup métier ≠ UK réelle de la table).
        $sqlPurge  = "DELETE FROM " . MAIN_DB_PREFIX . "doli2shop_inventory";
        $sqlPurge .= " WHERE fk_product = " . $dolibarrProductId;
        $sqlPurge .= " AND entity = " . $entity;
        $sqlPurge .= " AND fk_store = " . $storeId;
        $sqlPurge .= " AND shopify_inventory_item_id != '" . $rawItemId . "'";

        $resPurge = $this->db->query($sqlPurge);
        if (!$resPurge) {
            $this->db->rollback();
            $this->log("persistResolvedInventoryItemId() - Erreur purge lignes obsolètes (produit ID " . $dolibarrProductId
                . ", boutique rowid " . $storeId . "): " . $this->db->lasterror(), LOG_WARNING);
            return;
        }

        $now = $this->db->idate(dol_now());
        $sqlUpsert  = "INSERT INTO " . MAIN_DB_PREFIX . "doli2shop_inventory";
        $sqlUpsert .= " (fk_product, shopify_inventory_item_id, entity, fk_store, date_creation)";
        $sqlUpsert .= " VALUES (" . $dolibarrProductId . ", '" . $rawItemId . "', " . $entity . ", " . $storeId . ", '" . $now . "')";
        $sqlUpsert .= " ON DUPLICATE KEY UPDATE";
        $sqlUpsert .= " fk_product = VALUES(fk_product),";
        $sqlUpsert .= " tms = CURRENT_TIMESTAMP";

        $resUpsert = $this->db->query($sqlUpsert);
        if (!$resUpsert) {
            $this->db->rollback();
            $this->log("persistResolvedInventoryItemId() - Erreur upsert (produit ID " . $dolibarrProductId
                . ", boutique rowid " . $storeId . "): " . $this->db->lasterror(), LOG_WARNING);
            return;
        }

        $this->db->commit();
        $this->log("persistResolvedInventoryItemId() - Write-through OK (produit ID " . $dolibarrProductId
            . ", boutique rowid " . $storeId . ", item_id=" . $rawItemId . ")", LOG_DEBUG);
    }

    /**
     * Extrait l'identifiant numérique brut d'un GID inventory item Shopify (inverse de
     * `toInventoryItemGid()`), pour stockage en base sous la forme historiquement utilisée par
     * `getShopifyInventoryId()` (colonne `shopify_inventory_item_id`, valeur brute non-GID).
     *
     * @param string $gid GID Shopify (gid://shopify/InventoryItem/N) ou déjà un id brut
     * @return string Identifiant brut
     */
    private function fromInventoryItemGid($gid)
    {
        $gid = (string) $gid;
        if (strpos($gid, 'gid://shopify/InventoryItem/') === 0) {
            return str_replace('gid://shopify/InventoryItem/', '', $gid);
        }
        return $gid;
    }

    /**
     * Charge la référence (SKU) d'un produit Dolibarr, nécessaire au matching de variante Shopify.
     *
     * @param int $dolibarrProductId ID du produit Dolibarr
     * @return string|null Référence produit, ou null si le produit est introuvable/sans ref
     */
    protected function getProductRef($dolibarrProductId)
    {
        $product = new Product($this->db);
        $result = $product->fetch((int) $dolibarrProductId);
        if ($result <= 0 || empty($product->ref)) {
            return null;
        }
        return $product->ref;
    }

    /**
     * Le produit est-il un PARENT de déclinaisons (il a des enfants dans `product_attribute_combination`) ? 2.6.3 : sert à
     * distinguer un saut STRUCTUREL (le stock est porté par les enfants, jamais par le parent) d'un SKU sans correspondance
     * à corriger. Sans filtre `entity` (sémantique de `Product::fetch()`, comme la table de déclinaisons). Lecture en échec
     * = false (le saut reste alors signalé : on préfère un avertissement en trop à une anomalie masquée).
     *
     * @param int $dolibarrProductId ID du produit Dolibarr
     * @return bool
     * @since 2.6.3
     */
    protected function isVariableParent($dolibarrProductId)
    {
        $sql = "SELECT 1 FROM " . MAIN_DB_PREFIX . "product_attribute_combination";
        $sql .= " WHERE fk_product_parent = " . ((int) $dolibarrProductId);
        $sql .= " LIMIT 1";

        $resql = $this->db->query($sql);
        if (!$resql) {
            return false;
        }
        $found = ($this->db->num_rows($resql) > 0);
        $this->db->free($resql);
        return $found;
    }

    /**
     * Le produit est-il un enfant DÉLIÉ (hotfix 2.6.2) ? Ligne de mapping `fk_product_parent > 0` (condition
     * structurelle, indépendante du marqueur `variant_repair_status = 2`, D1) ET plus aucune
     * `product_attribute_combination` pour ce produit (un enfant relié à la main depuis reprend sa vie
     * de déclinaison : un marqueur périmé ne doit pas le priver de stock). Filtre entité ; fk_store seulement
     * si storeId > 0 (invariant §14). Lecture en échec = false (jamais de blocage sur une erreur SQL).
     *
     * @param int $dolibarrProductId ID du produit Dolibarr
     * @param int $storeId           Rowid boutique (0 = legacy, pas de filtre fk_store)
     * @return bool
     * @since 2.6.2
     */
    protected function isUnlinkedChild($dolibarrProductId, $storeId = 0)
    {
        $sql = "SELECT 1 FROM " . MAIN_DB_PREFIX . "doli2shop_products p";
        $sql .= " WHERE p.fk_product = " . ((int) $dolibarrProductId);
        $sql .= " AND p.entity = " . ((int) $this->entity);
        if ((int) $storeId > 0) {
            $sql .= " AND p.fk_store = " . ((int) $storeId);
        }
        // D1 : condition STRUCTURELLE (parent > 0 sans combinaison), indépendante du marqueur : le cron
        // n'atteint jamais syncProduct() pour un enfant délié (exclusion SQL), le marqueur peut donc manquer.
        $sql .= " AND (p.fk_product_parent > 0 OR p.variant_repair_status = 2)";
        $sql .= " AND NOT EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "product_attribute_combination pac WHERE pac.fk_product_child = p.fk_product)";
        $sql .= " LIMIT 1";

        $resql = $this->db->query($sql);
        if (!$resql) {
            return false;
        }
        $found = ($this->db->num_rows($resql) > 0);
        $this->db->free($resql);
        return $found;
    }

    /**
     * Lit le shopifyProductId (legacyResourceId numérique, PAS un GID) mappé localement pour un
     * produit Dolibarr, filtré par boutique.
     *
     * Invariant CLAUDE.dolibarr.md §14 : filtre fk_store conditionné à store_id > 0.
     *
     * @param int $dolibarrProductId ID du produit Dolibarr
     * @param int $storeId           Rowid boutique (0 = legacy, pas de filtre fk_store)
     * @return string|null Shopify legacyResourceId numérique, ou null si non mappé
     */
    protected function getShopifyProductId($dolibarrProductId, $storeId = 0)
    {
        $sql = "SELECT shopifyProductId FROM " . MAIN_DB_PREFIX . "doli2shop_products";
        $sql .= " WHERE fk_product = " . ((int) $dolibarrProductId);
        $sql .= " AND entity = " . ((int) $this->entity);
        if ((int) $storeId > 0) {
            $sql .= " AND fk_store = " . ((int) $storeId);
        }
        $sql .= " AND shopifyProductId IS NOT NULL AND shopifyProductId != ''";
        // 2.6.3 : la ligne provisoire d'un refus de rattachement (TEMP_LOCK_*) n'est pas un produit Shopify : repli par SKU, comme avant elle.
        $sql .= " AND shopifyProductId NOT LIKE 'TEMP\\_LOCK\\_%'";
        // Hotfix 2.6.2 : le shopifyProductId d'un enfant délié est celui de son ANCIEN parent, jamais le sien.
        $sql .= " AND ((COALESCE(fk_product_parent, 0) <= 0 AND (variant_repair_status IS NULL OR variant_repair_status <> 2))";
        $sql .= " OR EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "product_attribute_combination pac WHERE pac.fk_product_child = " . MAIN_DB_PREFIX . "doli2shop_products.fk_product))";
        $sql .= " LIMIT 1";

        $resql = $this->db->query($sql);
        if ($resql && $this->db->num_rows($resql) > 0) {
            $obj = $this->db->fetch_object($resql);
            $this->db->free($resql);
            if (!empty($obj->shopifyProductId)) {
                $raw = (string) $obj->shopifyProductId;
                // Stocké historiquement en legacyResourceId numérique ; normalise si un GID y était stocké
                if (strpos($raw, 'gid://') === 0) {
                    return str_replace('gid://shopify/Product/', '', $raw);
                }
                return $raw;
            }
            return null;
        } elseif ($resql) {
            $this->db->free($resql);
        }

        return null;
    }

    /**
     * Obtenir la valeur de stock à utiliser (réel ou virtuel selon le réglage de la boutique)
     *
     * Story 67-11 : un KIT (produit composé, prérequis remplis) reçoit le stock CALCULÉ à partir de ses composants natifs
     * (KitStockResolver, source unique : le cron d'export l'appelle aussi). Un produit ordinaire, un kit en repli « legacy »
     * (prérequis manquants) ou sans composant limitant garde la cascade historique, désormais portée par le résolveur.
     *
     * @param Product    $product Objet produit Dolibarr
     * @param int        $storeId Rowid boutique (0 = portée globale : constante globale directe, sans requête)
     * @param array|null $failure [OUT] `null` ou `['kind', 'message']` quand un kit à composition invalide n'a aucune valeur
     * @return int|null Valeur du stock à utiliser ; null = kit invalide (aucun envoi, jamais 0)
     */
    private function getStockValue($product, int $storeId, &$failure = null)
    {
        $failure = null;
        // Réglage « stock virtuel » : surcharge de la boutique, sinon constante globale DOLI2SHOP_USE_VIRTUAL_STOCK
        // (repli natif de StoreSettings), sinon 0 = RÉEL — même défaut que l'écran, la tâche planifiée et l'import.
        // storeId 0 (chemin historique sans boutique) : constante globale directe.
        if ($storeId > 0) {
            $useVirtualStock = $this->getStoreSettings()->getInt($storeId, 'USE_VIRTUAL_STOCK', 0);
        } else {
            $useVirtualStock = getDolGlobalInt('DOLI2SHOP_USE_VIRTUAL_STOCK', 0);
        }

        $resolver = $this->getKitStockResolver();
        $kit = $resolver->resolve($product, (bool) $useVirtualStock);
        if ($kit['status'] === 'computed') {
            return (int) $kit['value'];
        }
        if ($kit['status'] === 'invalid') {
            $failure = array('kind' => $kit['kind'], 'message' => $kit['message']);
            $this->log($kit['message'], $kit['kind'] === 'persistent' ? LOG_ERR : LOG_WARNING);
            return null;
        }

        return $resolver->readProductStock($product, (bool) $useVirtualStock);
    }
}
