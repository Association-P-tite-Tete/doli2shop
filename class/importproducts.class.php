<?php

/**
 * @file        class/importproducts.class.php
 * @brief       This file contains the ImportProducts class - Handles synchronization between Dolibarr products and Shopify
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @author      P'tite Tête <doli2shop@ptitetete.com>
 * @copyright   2022-2025 Robert Steinbacher<robert.steinbacher@xivtech.de>
 * @copyright   2022-2025 Thomas Meigen<info@meigensmartsolutions.de>
 * @copyright   2024-2026 P'tite Tête <doli2shop@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.9
 * @since       1.0.0
 * @link        https://doli2shop.ptitetete.org
 */


// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}
// Load dependencies
dol_include_once('/core/lib/functions.lib.php');
dol_include_once('/categories/class/categorie.class.php');
dol_include_once('/core/class/commonobject.class.php');
dol_include_once('/product/class/product.class.php');
require_once dirname(__FILE__) . '/shopifyapi.class.php';
require_once dirname(__FILE__) . '/sqlutils.class.php';
require_once dirname(__FILE__) . '/collectionsutils.class.php';
require_once dirname(__FILE__) . '/syncflowpolicy.class.php';
require_once dirname(__FILE__) . '/dolibarrdirectfileresolver.class.php';
require_once dirname(__FILE__) . '/productscopehelper.class.php';
require_once dirname(__FILE__) . '/combinationtablepresence.class.php';
require_once dirname(__FILE__) . '/skuvariantmatcher.class.php';
require_once dirname(__FILE__) . '/kitstockresolver.class.php';
require_once dirname(__FILE__) . '/inventoryreferenceresolver.class.php';
require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/CronHelperTrait.php';
require_once dirname(__FILE__) . '/shopifyproductimporter.class.php';

// Include compatibility functions for older Dolibarr versions
require_once dirname(__FILE__) . '/../lib/compatibility.lib.php';

// Requis pour dolibarr_set_const() — persistance du compteur de rotation des passes du cron (hotfix 2.6.2, S4)
if (defined('DOL_DOCUMENT_ROOT')) {
    @include_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
}


/**
 * Class for handling product import and synchronization with Shopify
 */
class ImportProducts extends CommonObject
{
    use LoggerTrait;
    use CronHelperTrait;

    /** @var string Module name */
    public $element = 'importproducts';

    /** @var string Table name */
    public $table_element = 'doli2shop_products';

    /** @var DoliDB Database handler */
    public $db;

    /** @var object Configuration settings */
    private $config;

    /** @var array Products already processed in current session */
    private static $sessionProcessedProducts = [];

    /** @var array Collections cache to avoid multiple API calls - Added in v2.0.26 */
    private static $collectionsCache = [];

    /** @var array Pending collection assignments for batch processing - Added in v2.0.26 */
    private $pendingCollectionAssignments = [];

    /** @var ShopifyApi Shopify API client */
    private $shopifyApi;

    /** @var CollectionsUtils Collections mapping utility */
    private $collectionsUtils;

    /** @var SyncFlowPolicy|null Politique de synchronisation directionnelle (Story 53-5, lazy) */
    private $syncFlowPolicy;

    /**
     * @var array<string,string> Produits refusés LOCALEMENT avant tout appel productSet (hotfix 2.6.2, options
     *      homonymes / limite d'options / déclinaison active écartée) : ref => message nominatif. Lu par
     *      l'écran de synchronisation manuelle (ajax/sync_products_batch.php) pour le rapport.
     */
    public $productRefusals = [];

    /** @var array<int,bool> Enfants déliés déjà journalisés dans ce cycle (hotfix 2.6.2) : un WARNING nominatif par produit */
    private static $unlinkedChildWarned = [];

    /** @var DolibarrDirectFileResolver|null Accès direct images produit (Story 57-2, lazy — remplace l'API REST self) */
    private $directFileResolver;

    /** @var ProductScopeHelper|null Périmètre catégorie/entité unifié (Story 63-19, lazy) */
    private $productScopeHelper;

    /** @var array Cache des images par productId pour éviter SQL+API répétés (3 appels syncProductAllImages) */
    private $imagesCache = [];

    /** @var int Current entity */
    public $entity;

    /**
     * @var int FIX v2.4.1 (hotfix) : compteur d'items en échec (userErrors Shopify) sur les
     * mises à jour de stock du cycle en cours — incrémenté par updateInventoryQuantities(),
     * lu par le CRON (ImportProductsCron) pour logger un résumé visible en fin de run au lieu
     * d'échouer en silence (cf. inventorySetQuantities() dans ShopifyApi).
     * Hotfix 2.5.7 : également incrémenté par dropUnresolvedInventoryReferences() pour tout
     * article écarté AVANT tout appel Shopify (référence de stock non résolue à la localisation
     * visée) — même convention, même résumé de cycle, cause différente (jamais envoyé, plutôt
     * que refusé par Shopify).
     * Re-review 27/09/2026 (MEDIUM) : également exposé dans la réponse JSON
     * d'ajax/sync_products_batch.php (champ `stockSyncFailed`), même convention que les
     * compteurs d'images (`imagesResyncForced`/`imagesNoSourceFound`).
     * @since 2.4.1
     */
    public $stockSyncFailedCount = 0;

    /**
     * @var int Hotfix 2.5.7 (review 3 couches 26/09/2026, MEDIUM) : compteur d'échecs
     * STRUCTURELS de lecture de quantité de référence par emplacement — distinct de
     * $stockSyncFailedCount (qui compte des ARTICLES non envoyés, quelle qu'en soit la cause).
     * Incrémenté par fillInventoryReferenceQuantities() UNIQUEMENT quand
     * ShopifyApi::isLocationRelatedGraphQLError() confirme qu'une erreur GraphQL globale désigne
     * réellement la localisation interrogée (emplacement inexistant/invalide côté configuration
     * `shopify_location_id`) — JAMAIS pour un THROTTLED ou toute autre erreur globale
     * transitoire (re-review 27/09/2026, CRITICAL : la première version de ce compteur les
     * confondait). Une seule incrémentation par localisation en échec (pas par item concerné).
     * Lu par le CRON (ImportProductsCron, résumé LOG_ERR de fin de cycle) ET exposé dans la
     * réponse JSON d'ajax/sync_products_batch.php (champ `stockSyncLocationErrors`, re-review
     * 27/09/2026 MEDIUM — auparavant invisible sur l'écran de synchronisation manuelle lui-même,
     * seulement dans les logs/la sortie CRON) : contrairement à $stockSyncFailedCount, ce
     * compteur signale un problème de CONFIGURATION qu'aucun retry ne résoudra.
     * @since 2.5.7
     */
    public $stockSyncLocationErrorCount = 0;

    /**
     * @var int Story variante-sans-correspondance-sku-ignoree-en-silence (AC1/AC2/AC3) : compteur
     * de déclinaisons/variantes non appariées par SKU (les deux sens) sur le cycle en cours —
     * incrémenté par reportUnmatchedVariants(), lu par le CRON (ImportProductsCron) pour un
     * résumé visible, même convention que $stockSyncFailedCount ci-dessus.
     * @since 2.5.5
     */
    public $unmatchedVariantsCount = 0;

    /**
     * @var int Story hash-images-survit-a-la-purge-et-bloque-le-renvoi (AC3) : compteur des
     * sauts d'envoi d'images sur le cycle en cours (hash inchangé côté Dolibarr ET Shopify
     * confirmé détenir toujours le nombre attendu de médias) — décision normale et fréquente,
     * mais jusqu'ici invisible ailleurs qu'en LOG_INFO noyé dans un journal de plusieurs
     * centaines de Mo. Même convention que $stockSyncFailedCount ci-dessus.
     * @since 2.5.5
     */
    public $imagesSyncSkippedCount = 0;

    /**
     * @var int Story hash-images-survit-a-la-purge-et-bloque-le-renvoi (AC2/AC3) : compteur des
     * renvois d'images FORCÉS malgré un hash composite identique côté Dolibarr — c'est-à-dire
     * les cas où syncProductAllImages() aurait sauté l'envoi sous l'ancienne logique (Story 8.2)
     * mais où la vérification en direct du nombre de médias Shopify a prouvé que la destination
     * avait divergé (produit/médias supprimés côté Shopify, recréation, restauration de
     * sauvegarde…). C'est EXACTEMENT le symptôme signalé par un client
     * (13/09/2026) : hash resté identique, 0 image côté Shopify, aucune resynchronisation.
     * @since 2.5.5
     */
    public $imagesResyncForcedCount = 0;

    /**
     * Nombre de produits dont la synchronisation d'images a été ABANDONNÉE parce que le module
     * n'a trouvé aucune image côté Dolibarr (ni dans l'index `llx_ecm_files`, ni sur le disque).
     *
     * Le abandon est légitime — il protège contre la suppression des médias Shopify sans
     * remplacement — mais il était jusqu'ici INVISIBLE : une simple ligne LOG_WARNING noyée dans
     * le journal, aucun compteur, rien à l'écran. Un client dont les produits repartent sans
     * photo n'avait donc aucun moyen de distinguer « le module n'a rien trouvé à envoyer » de
     * « le module a envoyé et Shopify a refusé ».
     *
     * @var int
     * @since 2.5.5
     */
    public $imagesNoSourceFoundCount = 0;

    /**
     * Références des produits comptés par $imagesNoSourceFoundCount, pour le rapport.
     *
     * Bornée à 20 entrées : un rapport doit nommer les produits concernés, pas recopier un
     * catalogue.
     *
     * @var string[]
     * @since 2.5.5
     */
    public $imagesNoSourceFoundRefs = [];

    /**
     * Story apparier-les-images-une-a-une-au-lieu-de-tout-detruire (AC1) : compteur des échecs
     * de CRÉATION de médias Shopify sur le cycle en cours — staged upload en échec total,
     * mutation `productCreateMedia` sans média créé ou avec `mediaUserErrors`, ou média créé
     * avec un statut `FAILED`. Dans TOUS ces cas, l'ordre désormais respecté
     * (créer+vérifier PUIS supprimer) fait qu'AUCUNE suppression des anciens médias Shopify n'a
     * lieu : ils restent en place, et l'empreinte composite n'est PAS mise à jour, pour qu'une
     * nouvelle tentative ait lieu au cycle suivant. Même convention que $imagesNoSourceFoundCount
     * ci-dessus.
     *
     * @var int
     * @since 2.6.0
     */
    public $imagesCreationFailedCount = 0;

    /**
     * Références des produits comptés par $imagesCreationFailedCount, pour le rapport (même
     * convention que $imagesNoSourceFoundRefs — bornée à 20 entrées).
     *
     * @var string[]
     * @since 2.6.0
     */
    public $imagesCreationFailedRefs = [];

    /**
     * @var int MEDIUM (review 3 couches 27/09/2026) : compteur des échecs de SUPPRESSION des
     * anciens médias survenus APRÈS une création intégralement réussie ($creationFullySuccessful
     * === true) — distinct de $imagesCreationFailedCount (qui compte les échecs de CRÉATION).
     * Dans ce cas, le produit se retrouve temporairement avec un doublon (ancien + nouveau média)
     * plutôt qu'un remplacement propre — jamais sans photo, mais à surveiller : un échec de
     * suppression répété peut indiquer un problème d'API/permissions. Même convention que
     * $imagesCreationFailedCount (remise à zéro par cycle, résumé LOG_ERR, CRON).
     * @since 2.6.0
     */
    public $imagesDeleteFailedCount = 0;

    /**
     * Références des produits comptés par $imagesDeleteFailedCount (même convention que
     * $imagesCreationFailedRefs — bornée à 20 entrées).
     *
     * @var string[]
     * @since 2.6.0
     */
    public $imagesDeleteFailedRefs = [];

    /**
     * @var int HIGH (re-review 27/09/2026, point 1) : compteur des produits DIFFÉRÉS sur ce
     * cycle — soit parce que le budget de polling du cycle était DÉJÀ épuisé avant même
     * d'attaquer les images de ce produit (point 1a, aucun appel de création n'a eu lieu), soit
     * parce qu'un lot de médias créé lors d'un cycle précédent est encore en cours de traitement
     * chez Shopify (point 1c, ni READY ni FAILED). Dans les deux cas : AUCUNE suppression, AUCUNE
     * création, empreinte non touchée, nouvelle tentative au cycle suivant — ce n'est PAS un échec
     * ($imagesCreationFailedCount reste réservé aux échecs réels), simplement une décharge de
     * charge, d'où un niveau LOG_INFO et un compteur séparé.
     * @since 2.6.0
     */
    public $imagesDeferredForBudgetCount = 0;

    /**
     * Références des produits comptés par $imagesDeferredForBudgetCount (même convention que
     * $imagesCreationFailedRefs — bornée à 20 entrées).
     *
     * @var string[]
     * @since 2.6.0
     */
    public $imagesDeferredForBudgetRefs = [];

    /**
     * Story images-variantes (HOTFIX 2.6.9, story a) : nombre de produits dont la réconciliation « variante - média » a laissé
     * au moins une variante en ÉCHEC sur le cycle (userErrors, média introuvable, première image illisible, détachement refusé).
     * Un REPORT (média non READY, lecture Shopify en erreur, plafond, limite de débit) n'est PAS un échec.
     *
     * @var int
     * @since 2.6.9
     */
    public $imagesVariantLinkFailedCount = 0;

    /**
     * Références des produits comptés par $imagesVariantLinkFailedCount (bornée à 20 entrées).
     *
     * @var string[]
     * @since 2.6.9
     */
    public $imagesVariantLinkFailedRefs = [];

    /**
     * Médias dont l'empreinte (SHA-256 de l'original) a été adoptée sur le cycle courant (lots antérieurs à 2.6.9, story
     * images-variantes-adoption-lots-anciens-par-contenu).
     *
     * @var int
     * @since 2.6.9
     */
    public $imagesFingerprintAdoptedCount = 0;

    /**
     * Médias dont l'adoption a échoué pour de bon (hôte non autorisé, SSRF, taille, délai, média FAILED ou absent) sur le cycle courant.
     *
     * @var int
     * @since 2.6.9
     */
    public $imagesFingerprintFailedCount = 0;

    /**
     * Médias dont l'adoption est reportée (budget de téléchargement du cycle épuisé, média pas READY, panne réseau) : aucune tentative comptée.
     *
     * @var int
     * @since 2.6.9
     */
    public $imagesFingerprintDeferredCount = 0;

    /**
     * Produits renvoyés UNE fois par le repli IMAGE_ADOPTION_STRATEGY = resend sur le cycle courant.
     *
     * @var int
     * @since 2.6.9
     */
    public $imagesResendCount = 0;

    /** Taille maximale (octets) d'un original adopté : `originalSource.fileSize` au-delà = rejet sans téléchargement, et abandon du flux au-delà. @since 2.6.9 */
    const IMAGE_ADOPTION_MAX_BYTES = 20971520;

    /** Échéance TOTALE (secondes, tous sauts de redirection compris) du téléchargement d'UN original. @since 2.6.9 */
    const IMAGE_ADOPTION_FILE_DEADLINE_SECONDS = 20;

    /** Budget de téléchargement (secondes) par cycle d'importation ; épuisé, les médias restants sont reportés (aucune tentative comptée). @since 2.6.9 */
    const IMAGE_ADOPTION_CYCLE_BUDGET_SECONDS = 60;

    /** Nombre maximal de cycles en échec réel pour l'adoption d'un même produit, avant d'arrêter de télécharger. @since 2.6.9 */
    const IMAGE_ADOPTION_MAX_ATTEMPTS = 3;

    /** Cycles CONSÉCUTIFS de report (hors budget) au-delà desquels un produit n'est plus repriorisé (report chronique : média PROCESSING durable, panne de transport permanente). */
    const IMAGE_ADOPTION_MAX_DEFERRALS = 10;

    /** Renvois `resend` TENTÉS au plus par produit (réussis ou non) ; au-delà plus aucun renvoi, un seul WARNING. @since 2.6.9 */
    const IMAGE_RESEND_MAX_ATTEMPTS = 2;

    /** Plafond de produits renvoyés par le repli `resend` sur un cycle. @since 2.6.9 */
    const IMAGE_RESEND_MAX_PRODUCTS_PER_CYCLE = 10;

    /** @var float Secondes de téléchargement d'adoption consommées sur le cycle courant (budget IMAGE_ADOPTION_CYCLE_BUDGET_SECONDS). */
    private $adoptionDownloadSecondsUsed = 0.0;

    /** @var int Produits renvoyés par le repli `resend` sur le cycle courant (plafond IMAGE_RESEND_MAX_PRODUCTS_PER_CYCLE). */
    private $imageResendProductsThisCycle = 0;

    /** Plafond de produits réconciliés (« variante - média ») par cycle ; le reste est repris au cycle suivant. @since 2.6.9 */
    const VARIANT_MEDIA_MAX_PRODUCTS_PER_CYCLE = 10;

    /** Plafond de variantes réconciliées (jusqu'à 2 mutations chacune) par cycle. @since 2.6.9 */
    const VARIANT_MEDIA_MAX_VARIANTS_PER_CYCLE = 50;

    /** Nombre maximal de tentatives en échec pour une MÊME association voulue, avant d'arrêter de réessayer. @since 2.6.9 */
    const VARIANT_MEDIA_MAX_ATTEMPTS = 3;

    /** Taille maximale du JSON de `shopify_media_ids` (colonne TEXT = 65 535 octets : une troncature oublierait tout le lot). @since 2.6.9 */
    const KNOWN_MEDIA_IDS_MAX_JSON_BYTES = 60000;

    /** @var int Produits réconciliés sur le cycle courant (plafond VARIANT_MEDIA_MAX_PRODUCTS_PER_CYCLE). */
    private $variantMediaProductsThisCycle = 0;

    /** @var int Variantes réconciliées sur le cycle courant (plafond VARIANT_MEDIA_MAX_VARIANTS_PER_CYCLE). */
    private $variantMediaVariantsThisCycle = 0;

    /** @var int Avertissements « lot sans media_fp » émis sur le cycle courant (bornés : les lots antérieurs à 2.6.9 en ont tous un). */
    private $variantMediaNoFingerprintWarnings = 0;
    /** @var int Avertissements « médias gardés depuis trop longtemps » déjà émis ce cycle (borné). */
    private $variantMediaPendingWarnings = 0;

    /** Nombre maximal d'avertissements « lot sans media_fp » par cycle. @since 2.6.9 */
    const VARIANT_MEDIA_NO_FP_WARNINGS_PER_CYCLE = 5;
    /** Cycles consécutifs de garde d'un ancien média au-delà desquels le cas devient VISIBLE (LOG_WARNING + compteur de suppression en échec) ; jamais de suppression aveugle. */
    const VARIANT_MEDIA_PENDING_MAX_CYCLES = 20;
    /** Plafond des avertissements « médias gardés depuis trop longtemps » par cycle. */
    const VARIANT_MEDIA_PENDING_WARNINGS_PER_CYCLE = 5;

    /**
     * État de réconciliation EN ATTENTE d'écriture, par ligne porteuse de `shopify_media_ids` :
     * [fk_product porteur => ['shopifyProductId' => string, 'set' => [clé => valeur], 'unset' => [clés]]]. Accumulé pendant la
     * transaction englobante du cycle, écrit par persistVariantMediaState() APRÈS son commit() OU son rollback() (modèle de
     * persistRotationCounter() / drainDeferredGoneCleanups()).
     *
     * @var array<int,array>
     */
    private $variantMediaPendingState = array();

    /**
     * Nombre maximal de tentatives de polling du statut FINAL des médias créés
     * (waitForMediaToBeReady()) — extrait en propriété (au lieu d'un argument par défaut figé)
     * uniquement pour permettre à un test unitaire de réduire le temps d'attente réel d'un
     * scénario de TIMEOUT, sans changer le comportement de production (valeur inchangée : 10).
     *
     * @var int
     * @since 2.6.0
     */
    private $mediaReadyMaxAttempts = 10;

    /**
     * Secondes de pause entre deux tentatives de polling — même raison que
     * $mediaReadyMaxAttempts ci-dessus (valeur de production inchangée : 2).
     *
     * @var int
     * @since 2.6.0
     */
    private $mediaReadySleepSeconds = 2;

    /**
     * Budget de temps CUMULÉ (toutes synchronisations d'images confondues sur CE cycle) alloué au
     * polling du statut final des médias (waitForMediaToBeReady()) — re-review 3 couches
     * 27/09/2026 (point 3). Le cycle CRON lui-même est borné par `set_time_limit(300)`
     * (`ImportProductsCron::runSyncForStore()`, ~:196) : sans ce budget, chaque produit dont le
     * polling atteint le timeout (jusqu'à `mediaReadyMaxAttempts * mediaReadySleepSeconds` ≈ 20s)
     * consomme jusqu'à 20s à lui seul, et un lot de plusieurs produits « à problème » dans le même
     * cycle pourrait épuiser à lui seul tout le temps du script, faisant échouer le reste du cycle
     * (stock, autres produits) sans lien apparent avec les images.
     *
     * @var float Secondes, valeur de production par défaut : 120.
     * @since 2.6.0
     */
    private $pollingBudgetSeconds = 120.0;

    /**
     * Temps de polling déjà consommé sur CE cycle (secondes de l'horloge active, cf. nowForBudget()) — remis à
     * zéro par importProducts() comme les autres compteurs de cycle. Une fois
     * $pollingBudgetUsedSeconds >= $pollingBudgetSeconds, tout produit suivant est traité comme
     * NON PRÊT SANS interroger Shopify (aucune suppression, empreinte non écrite, nouvelle
     * tentative au cycle suivant, compté via $imagesCreationFailedCount — compteur existant).
     *
     * @var float
     * @since 2.6.0
     */
    private $pollingBudgetUsedSeconds = 0.0;

    /**
     * @var int Story stock-article-non-active-emplacement-reselection-perpetuelle (AC3) :
     * compteur d'articles ACTUELLEMENT en situation « référence de stock non résolue depuis
     * DOLI2SHOP_LOCATION_UNRESOLVED_STREAK_CAP cycles consécutifs, plafond atteint » sur le
     * cycle en cours — distinct de $stockSyncFailedCount (qui compte n'importe quel échec, y
     * compris transitoire) et de $stockSyncLocationErrorCount (erreurs GraphQL GLOBALES
     * d'emplacement, pas ce cas — un article simplement jamais activé à l'emplacement ne
     * déclenche AUCUNE erreur GraphQL, juste une absence de niveau de stock, cf.
     * ShopifyApi::getInventoryQuantitiesAtLocation()). Incrémenté par
     * updateLocationUnresolvedStreak(), lu par le CRON (ImportProductsCron) et exposé dans la
     * réponse JSON d'ajax/sync_products_batch.php (champ `stockLocationCapped`), même
     * convention que les compteurs voisins.
     * @since 2.6.0
     */
    public $stockLocationCappedCount = 0;

    /**
     * @var int Story 66-7 : nombre de COLLECTIONS AUTOMATIQUES (conditions) distinctes auxquelles
     * le module n'a pas pu rattacher de produit sur le cycle en cours — soit ignorées avant tout
     * appel (marqueur `skipped` de ShopifyApi::collectionAddProducts()), soit refusées par Shopify
     * (userError évoquant une collection automatique). Jamais compté comme un rattachement réussi.
     * Exposé dans la réponse JSON d'ajax/sync_products_batch.php (champ
     * `collectionsAutomaticSkipped`) et dans la sortie CRON.
     * @since 2.6.1
     */
    public $collectionsAutomaticSkippedCount = 0;

    /**
     * @var int Story 66-7 (review 4 couches, LOW-5) : collections distinctes REFUSÉES par Shopify
     * (userError évoquant une collection automatique) sur le cycle en cours — distinct de
     * `collectionsAutomaticSkippedCount` (collections détectées automatiques AVANT tout appel).
     * Exposé dans `collectionsAutomaticRefused` (ajax/sync_products_batch.php) et la sortie CRON.
     * @since 2.6.1
     */
    public $collectionsAutomaticRefusedCount = 0;

    /**
     * @var int Re-review 66-7 (MEDIUM-N1) : collections distinctes ignorées par prudence parce que
     * le détail de leurs conditions est illisible (refus Shopify) — ni automatiques certaines, ni
     * refusées. Exposé dans `collectionsDetailUnreadable` et la sortie CRON.
     * @since 2.6.1
     */
    public $collectionsDetailUnreadableCount = 0;

    /**
     * @var array<string,bool> IDs de collections à détail illisible déjà comptées ce cycle
     */
    private $collectionsDetailUnreadableIds = [];

    /**
     * @var array<string,bool> Story 66-7 : IDs de collections refusées déjà comptées ce cycle
     */
    private $collectionsAutomaticRefusedIds = [];

    /**
     * @var array<string,bool> Story 66-7 : IDs de collections automatiques déjà comptées ce cycle
     * (déduplication : un même ID ne compte qu'une fois, quel que soit le nombre de lots/produits).
     */
    private $collectionsAutomaticSkippedIds = [];

    /**
     * @var array<string,string> Story 66-7 (T5) : classement 'smart'|'manual'|'unknown' des
     * collections dont le mapping est 'external_managed', par process ET par boutique
     * (clé "{storeId}_{collectionId}") — 1 appel Shopify par collection et par process.
     */
    private static $externalManagedKindCache = [];

    /**
     * Constructor
     *
     * @param DoliDB      $db     Database handler
     * @param int|null    $entity Entity to use for configuration (optional)
     * @param object|null $store  Objet boutique (StoreService). Null = chemin historique entité/constantes.
     */
    public function __construct($db, $entity = null, $store = null)
    {
        global $conf;
        $this->db = $db;

        // Determine entity to use
        if ($entity !== null) {
            $this->entity = (int)$entity;
        } else {
            $this->entity = (isset($conf->entity) && $conf->entity > 0) ? (int)$conf->entity : 1;
        }

        $this->log("Using entity: " . $this->entity, LOG_INFO);

        // Create ShopifyApi with explicit entity (+ store si fourni)
        $this->shopifyApi = new ShopifyApi($db, $this->entity, $store);

        // Create CollectionsUtils for mapping management
        $this->collectionsUtils = new CollectionsUtils($db, $this->entity);

        // Check if Shopify API configuration is valid
        if (!empty($this->shopifyApi->error)) {
            $this->error = "Failed to initialize Shopify API: " . $this->shopifyApi->error;
            $this->errors[] = $this->error;
            $this->log("Error: " . $this->error, LOG_ERR);
            throw new Exception($this->error);
        }

        // Get configuration from ShopifyApi
        $this->config = $this->shopifyApi->getConfig();

        if (empty($this->config)) {
            $this->error = "Failed to load configuration from ShopifyApi";
            $this->errors[] = $this->error;
            $this->log("Error: " . $this->error, LOG_ERR);
            throw new Exception($this->error);
        }
    }

    /**
     * Factory protégée SyncFlowPolicy (mockable en test unitaire — Story 53-5, pattern
     * OrderWebhookHandler::createSyncFlowPolicy() de la Story 53-3).
     *
     * @return SyncFlowPolicy
     */
    protected function createSyncFlowPolicy()
    {
        return new SyncFlowPolicy($this->db, $this->entity);
    }

    /**
     * Instance SyncFlowPolicy paresseuse (une seule par instance — Story 53-5, JAMAIS
     * d'instanciation dans une boucle produits, des milliers d'itérations possibles en CRON export).
     *
     * @return SyncFlowPolicy
     */
    private function getSyncFlowPolicy()
    {
        if ($this->syncFlowPolicy === null) {
            $this->syncFlowPolicy = $this->createSyncFlowPolicy();
        }
        return $this->syncFlowPolicy;
    }

    /**
     * Vérifie qu'un sous-flux d'export (prix, images, collections) est autorisé pour la boutique
     * courante via SyncFlowPolicy — direction dolibarr_to_shopify fixe (ce fichier n'exporte que
     * dans ce sens). Helper factorisé pour les sites 3a/3b/3c (Story 53-5).
     *
     * @param  string $flowId Identifiant SyncFlowPolicy::FLOW_*
     * @return bool
     */
    // Hotfix 2.6.2 : visibilité élargie (private -> protected) pour les tests (sous-classe qui substitue ce point d'appel).
    protected function isExportFlowAllowed($flowId)
    {
        return $this->getSyncFlowPolicy()->isAllowed($flowId, 'dolibarr_to_shopify', (int) $this->shopifyApi->getStoreId());
    }

    /**
     * Instance DolibarrDirectFileResolver paresseuse (une seule par instance — Story 57-2,
     * pattern getSyncFlowPolicy() : lecture directe base+disque des images produit, sans
     * appel HTTP à l'API REST Dolibarr self.
     *
     * @return DolibarrDirectFileResolver
     */
    private function getDirectFileResolver()
    {
        if ($this->directFileResolver === null) {
            $this->directFileResolver = new DolibarrDirectFileResolver($this->db, $this->entity);
        }
        return $this->directFileResolver;
    }

    /**
     * Factory protégée Categorie (mockable en test unitaire — pattern createSyncFlowPolicy()) :
     * `uploadCategoryImageToCollection()` (Story 57-7) charge la catégorie via cette factory
     * plutôt qu'un `new Categorie()` direct, pour permettre l'injection d'un mock en test
     * sans dépendre du cycle SQL complet de `Categorie::fetch()`.
     *
     * @return Categorie
     */
    protected function createCategorieInstance()
    {
        return new Categorie($this->db);
    }

    /**
     * Factory protégée ProductScopeHelper (mockable en test unitaire — pattern
     * createSyncFlowPolicy() / createCategorieInstance()) : périmètre catégorie/entité unique
     * (Story 63-19, AC1), partagé avec `admin/sync_products.php`, `ajax/sync_products_batch.php`
     * et `ajax/search_products.php`.
     *
     * @return ProductScopeHelper
     */
    protected function createProductScopeHelper()
    {
        return new ProductScopeHelper($this->db);
    }

    /**
     * Instance ProductScopeHelper paresseuse (une seule par instance).
     *
     * @return ProductScopeHelper
     */
    private function getProductScopeHelper()
    {
        if ($this->productScopeHelper === null) {
            $this->productScopeHelper = $this->createProductScopeHelper();
        }
        return $this->productScopeHelper;
    }

    /**
     * Initialize the synchronization process
     *
     * @return int 0 if success, >0 if error
     */
    public function importProducts()
    {
        global $conf;

        // Hotfix 2.6.2 (AC3) : horloge de CE cycle — le délai du cron est de 300 s
        // (importproductscron.class.php), les passes de sélection et la boucle images s'arrêtent
        // proprement à CRON_TIME_BUDGET_SECONDS.
        $cronStartedAt = $this->nowForBudget();

        // Task 2.5 : vider le cache d'images en début de cycle CRON batch
        $this->clearImagesCache();
        $this->resetGoneCleanupRunState();
        // FIX v2.4.1 (hotfix) : réinitialiser le compteur d'échecs stock au début de CE cycle
        // (l'instance ImportProducts peut être réutilisée par certains appelants)
        $this->stockSyncFailedCount = 0;
        // Hotfix 2.5.7 : même raison, compteur dédié aux échecs STRUCTURELS d'emplacement sur CE
        // cycle.
        $this->stockSyncLocationErrorCount = 0;
        // Story variante-sans-correspondance-sku-ignoree-en-silence : même raison, compteur de
        // variantes/déclinaisons non appariées par SKU sur CE cycle.
        $this->unmatchedVariantsCount = 0;
        // Story hash-images-survit-a-la-purge-et-bloque-le-renvoi : même raison, compteurs de
        // sauts et de renvois forcés d'images sur CE cycle.
        $this->imagesSyncSkippedCount = 0;
        $this->imagesResyncForcedCount = 0;
        $this->imagesNoSourceFoundCount = 0;
        $this->imagesNoSourceFoundRefs = [];
        $this->imagesCreationFailedCount = 0;
        $this->imagesCreationFailedRefs = [];
        $this->imagesDeleteFailedCount = 0;
        $this->imagesDeleteFailedRefs = [];
        $this->imagesDeferredForBudgetCount = 0;
        $this->imagesDeferredForBudgetRefs = [];
        // 2.6.9 : plafonds, compteurs et état de réconciliation « variante - média » remis à zéro par CYCLE.
        $this->resetVariantMediaCycleState();
        // Re-review 3 couches 27/09/2026 (point 3) : budget de polling remis à zéro par CYCLE.
        $this->pollingBudgetUsedSeconds = 0.0;
        // Story stock-article-non-active-emplacement-reselection-perpetuelle : même raison,
        // compteur d'articles ACTUELLEMENT plafonnés (persistance au-delà de N cycles) sur CE
        // cycle.
        $this->stockLocationCappedCount = 0;
        // Story 66-7 : collections automatiques non alimentées sur CE cycle.
        $this->collectionsAutomaticSkippedCount = 0;
        $this->collectionsAutomaticSkippedIds = [];
        $this->collectionsAutomaticRefusedCount = 0;
        $this->collectionsAutomaticRefusedIds = [];
        $this->collectionsDetailUnreadableCount = 0;
        $this->collectionsDetailUnreadableIds = [];

        // BH-M1 : prochain compteur de rotation à persister (null = la rotation n'a pas servi) — écrit HORS transaction.
        $rotationToPersist = null;
        $rotationConst = $this->getCronPassRotationConstName();

        // Hotfix 2.6.2 (D1) : balayage des enfants déliés AVANT la transaction englobante (UPDATE idempotent,
        // jamais annulé par le rollback d'un cycle en échec). Ne bloque jamais le cycle.
        try {
            $this->markUnlinkedChildren();
        } catch (\Throwable $e) {
            $this->log("importProducts - balayage des enfants déliés impossible : " . $e->getMessage(), LOG_ERR);
        }

        $this->db->begin();

        try {
            // 1. Get the list of categories (main category + subcategories) — Story 63-19 (AC1) :
            // arbre complet (racine + descendants), filtré par entité (AC2), calculé par le
            // helper PARTAGÉ avec admin/sync_products.php, ajax/sync_products_batch.php et
            // ajax/search_products.php — une seule définition du périmètre catégorie/entité.
            // v2.3.0: Intervalles de sync configurés (double cycle contenu/stock)
            $this->log("ImportProducts::importProducts - Intervalles sync: contenu=24h, stock=15min (double cycle v2.3.0)", LOG_INFO);

            $categoryIds = $this->getProductScopeHelper()->getCategoryTreeIds((int)$this->config->dolibarr_procate, $this->entity);
            $categoryInClause = ProductScopeHelper::buildCategoryInClause($categoryIds);

            $this->log("Category scope (entity " . $this->entity . "): " . count($categoryIds) . " category id(s) in tree", LOG_INFO);
            // HIGH 3 / HIGH 5 (code review 63-19) : diagnostic partagé — journalise en LOG_WARNING
            // (jamais LOG_INFO, invisible à toute supervision) dès que le périmètre catégorie
            // nécessite une explication : racine non configurée, catégorie introuvable, ou trouvée
            // sous une AUTRE entité que celle utilisée ici (le mismatch confirmé chez un client
            // entre l'entité de `llx_cronjob` et celle de la configuration/des catégories).
            $this->getProductScopeHelper()->logEmptyScopeDiagnostics((int)$this->config->dolibarr_procate, $this->entity, $categoryIds);

            // 2. Sélection des candidats — QUATRE requêtes (produits simples / produits parents × part principale /
            // part réservée « contenu modifié », S1), construites par des méthodes pures et exécutées TOUTES avant la
            // moindre synchro (hotfix 2.6.2, C4) : leurs num_rows dimensionnent les réserves de budget.
            // Échéance : celle posée par le cron pour CETTE boutique (S7 : début + 240 × (i+1)/n), sinon 240 s.
            $cronDeadline = ($this->cronDeadline !== null) ? $this->cronDeadline : ($cronStartedAt + self::CRON_TIME_BUDGET_SECONDS);

            $sqlSimpleCandidates = $this->buildSimpleProductsCandidatesSql($categoryInClause, $this->entity);
            $sqlParentCandidates = $this->buildParentProductsCandidatesSql($categoryInClause, $this->entity);
            $sqlContentSimpleCandidates = $this->buildContentModifiedSimpleProductsCandidatesSql($categoryInClause, $this->entity);
            $sqlContentParentCandidates = $this->buildContentModifiedParentProductsCandidatesSql($categoryInClause, $this->entity);

            $resultSimple = SqlUtils::executeQuery($this->db, $sqlSimpleCandidates, "getting simple products");
            $resultParents = SqlUtils::executeQuery($this->db, $sqlParentCandidates, "getting parent products");
            $resultContentSimple = SqlUtils::executeQuery($this->db, $sqlContentSimpleCandidates, "getting content-modified simple products");
            $resultContentParents = SqlUtils::executeQuery($this->db, $sqlContentParentCandidates, "getting content-modified parent products");

            $numSimpleCandidates = $resultSimple ? (int) $this->db->num_rows($resultSimple) : 0;
            $numParentCandidates = $resultParents ? (int) $this->db->num_rows($resultParents) : 0;
            $numContentSimpleCandidates = $resultContentSimple ? (int) $this->db->num_rows($resultContentSimple) : 0;
            $numContentParentCandidates = $resultContentParents ? (int) $this->db->num_rows($resultContentParents) : 0;

            $cronBudget = max(0, (int) $this->config->products_per_cron_update);

            $this->log("Candidats cron - simples: " . $numSimpleCandidates . ", parents: " . $numParentCandidates
                . " | contenu modifié hors prix - simples: " . $numContentSimpleCandidates . ", parents: " . $numContentParentCandidates
                . " | budget produits: " . $cronBudget . " | budget temps: " . self::CRON_TIME_BUDGET_SECONDS . " s", LOG_INFO);

            // S4 : compteur de rotation PERSISTANT (par entité et boutique) — jamais l'heure.
            $rotation = self::readRotationCounter($this->db, $rotationConst, $this->entity);
            $laneBudgets = $this->computeLaneBudgets($cronBudget, $numSimpleCandidates, $numParentCandidates, $numContentSimpleCandidates, $numContentParentCandidates, $rotation);

            // BH-M1 (lot 4) : la valeur est MÉMORISÉE ici et écrite APRÈS commit()/rollback() (cf. plus bas), dès que la répartition est calculée : même un cycle qui échoue en cours de passe a servi une famille : un
            // dolibarr_set_const() dans la transaction englobante serait annulé par son rollback (la rotation d'un
            // budget de 1 retomberait alors sur la même famille à chaque cycle en échec).
            if ($laneBudgets['rotationUsed']) {
                $rotationToPersist = $rotation + 1;
            }


            $processedProducts = $this->runCandidateLanes(
                array('MS' => $resultSimple, 'MP' => $resultParents, 'CS' => $resultContentSimple, 'CP' => $resultContentParents),
                array('MS' => $numSimpleCandidates, 'MP' => $numParentCandidates, 'CS' => $numContentSimpleCandidates, 'CP' => $numContentParentCandidates),
                $cronBudget,
                $cronDeadline,
                function ($productData) {
                    return $this->processSimpleCandidate($productData);
                },
                function ($productData) {
                    return $this->processParentCandidate($productData);
                },
                $laneBudgets
            );

            foreach (array($resultSimple, $resultParents, $resultContentSimple, $resultContentParents) as $candidateCursor) {
                if ($candidateCursor) {
                    $this->db->free($candidateCursor);
                }
            }

            $this->log("TOTAL SESSION - " . count($processedProducts) . " produits traités (limite CRON: " . $cronBudget . ")", LOG_INFO);

            // Story 53-5 (site 3b, 1/2) : gate images export via SyncFlowPolicy (remplace la
            // lecture directe de $this->config->sync_product_images) — vérifié UNE fois avant la
            // boucle, pas par produit (policy lazy, jamais d'instanciation en boucle)
            // 4. For each parent product, synchronize its variants then images (if image sync is enabled)
            if ($this->isExportFlowAllowed(SyncFlowPolicy::FLOW_IMAGES)) {
                $imagesDeferredByTime = 0;
                foreach ($processedProducts as $parentProduct) {
                    // Hotfix 2.6.2 (C4) : même budget temps que les passes de sélection. Au-delà, les images
                    // des produits restants ne sont PAS envoyées ce cycle : elles sont marquées
                    // images_priority_requeue (mécanisme existant) et passeront en tête au cycle suivant.
                    if ($this->nowForBudget() >= $cronDeadline) {
                        $this->setImagePriorityRequeue($parentProduct['product']->id, $this->entity, true);
                        $imagesDeferredByTime++;
                        continue;
                    }
                    try {
                        if (!empty($parentProduct['variants'])) {
                            $this->syncProductAllImages($parentProduct['product'], $parentProduct['variants']);
                        } else {
                            $this->syncProductAllImages($parentProduct['product']);
                        }
                    } catch (Exception $e) {
                        $this->log("Error syncing images for product " . $parentProduct['product']->ref . ": " . $e->getMessage(), LOG_ERR);
                        // Continue with next product instead of failing entire image sync
                    }
                }
                if ($imagesDeferredByTime > 0) {
                    $this->log("Fin de la boucle images - budget temps de " . self::CRON_TIME_BUDGET_SECONDS . " s atteint : "
                        . $imagesDeferredByTime . " produit(s) sans envoi d'images ce cycle (marqués en priorité pour le suivant)", LOG_WARNING);
                }
            } else {
                $this->log("Image synchronization is disabled. Skipping all product images.", LOG_INFO);
            }

            // Batch update collections with all pending product assignments (v2.0.26)
            if (!empty($this->pendingCollectionAssignments)) {
                $this->log("Updating collections with batched products...", LOG_INFO);
                $this->batchUpdateCollections();
            }

            // FIX v2.4.1 (hotfix) : résumé visible des échecs de sync stock du cycle (au lieu
            // d'échouer en silence) — lu également par ImportProductsCron::runSyncForStore()
            if ($this->stockSyncFailedCount > 0) {
                $this->log("RÉSUMÉ CYCLE STOCK: " . $this->stockSyncFailedCount
                    . " item(s) en échec de synchronisation stock (voir logs LOG_ERR ci-dessus pour le détail SKU/userErrors)", LOG_ERR);
            }

            // Hotfix 2.5.7 (review 3 couches 26/09/2026) : résumé visible des échecs STRUCTURELS
            // de lecture par emplacement (emplacement Shopify invalide/introuvable) — distinct des
            // simples items en échec ci-dessus : cause probable = configuration boutique erronée,
            // pas un incident réseau transitoire. Lu également par ImportProductsCron::runSyncForStore().
            if ($this->stockSyncLocationErrorCount > 0) {
                $this->log("RÉSUMÉ CYCLE EMPLACEMENT STOCK: " . $this->stockSyncLocationErrorCount
                    . " erreur(s) STRUCTURELLE(S) de lecture de stock par emplacement (verifier shopify_location_id"
                    . " dans la configuration de la boutique — voir logs LOG_ERR ci-dessus)", LOG_ERR);
            }

            // Story stock-article-non-active-emplacement-reselection-perpetuelle (AC3) : résumé
            // visible des articles ACTUELLEMENT plafonnés (référence de stock non résolue depuis
            // N cycles consécutifs) — distinct du compteur ci-dessus (une erreur GraphQL GLOBALE
            // d'emplacement), ce cas ne produit AUCUNE erreur GraphQL, juste une absence de
            // niveau de stock pour l'article. Lu également par ImportProductsCron::runSyncForStore().
            if ($this->stockLocationCappedCount > 0) {
                $this->log("RÉSUMÉ CYCLE EMPLACEMENT PLAFONNÉ: " . $this->stockLocationCappedCount
                    . " article(s) jamais active(s) a l'emplacement Shopify configure, plafond de cycles"
                    . " consecutifs atteint - action manuelle requise cote Shopify (voir logs LOG_WARNING ci-dessus)", LOG_WARNING);
            }

            // Story 66-7 : résumé visible des collections AUTOMATIQUES non alimentées (aucun produit
            // rattaché) — lu par ajax/sync_products_batch.php et le CRON.
            if ($this->collectionsAutomaticSkippedCount > 0) {
                $this->log("RÉSUMÉ CYCLE COLLECTIONS AUTOMATIQUES: " . $this->collectionsAutomaticSkippedCount
                    . " collection(s) gérée(s) par des conditions dans Shopify : le module n'y ajoute pas de produits (passez la collection en manuelle pour qu'il la remplisse, voir logs LOG_WARNING ci-dessus)", LOG_WARNING);
            }

            if ($this->collectionsDetailUnreadableCount > 0) {
                $this->log("RÉSUMÉ CYCLE COLLECTIONS À DÉTAIL ILLISIBLE: " . $this->collectionsDetailUnreadableCount
                    . " collection(s) ignorée(s) par prudence : Shopify refuse la lecture de leurs conditions (voir logs LOG_WARNING ci-dessus)", LOG_WARNING);
            }

            if ($this->collectionsAutomaticRefusedCount > 0) {
                $this->log("RÉSUMÉ CYCLE COLLECTIONS REFUSÉES PAR SHOPIFY: " . $this->collectionsAutomaticRefusedCount
                    . " collection(s) refusée(s) comme automatique(s) — ajoutez une condition ou passez la collection en manuelle (voir logs LOG_WARNING ci-dessus)", LOG_WARNING);
            }

            // Story variante-sans-correspondance-sku-ignoree-en-silence (AC1/AC2/AC3) : résumé
            // visible des variantes/déclinaisons non appariées par SKU du cycle (au lieu de rester
            // invisible dans un diagnostic à "0 erreur") — lu également par
            // ImportProductsCron::runSyncForStore() et persisté en base pour l'écran de diagnostic
            // (admin/diagnostic.php et admin/health.php::checkRecentSyncs()).
            if ($this->unmatchedVariantsCount > 0) {
                $this->log("RÉSUMÉ CYCLE VARIANTES NON APPARIÉES: " . $this->unmatchedVariantsCount
                    . " élément(s) sans correspondance de SKU (voir logs LOG_WARNING ci-dessus pour le détail SKU/produit)", LOG_WARNING);
            }

            // Story hash-images-survit-a-la-purge-et-bloque-le-renvoi (AC3) : résumé visible des
            // sauts d'envoi d'images du cycle (décision normale, mais jusqu'ici invisible ailleurs
            // qu'en LOG_INFO) — lu également par ImportProductsCron::runSyncForStore().
            if ($this->imagesSyncSkippedCount > 0) {
                $this->log("RÉSUMÉ CYCLE IMAGES SAUTÉES: " . $this->imagesSyncSkippedCount
                    . " produit(s) avec images inchangées (hash identique ET nombre de médias Shopify confirmé)", LOG_INFO);
            }
            // (AC2/AC3) : résumé visible des renvois forcés malgré un hash identique — c'est LE
            // signal du symptôme d'un client (produit/médias supprimés côté Shopify, hash resté
            // identique côté Dolibarr) : un compte à 0 ici ne prouve plus rien sur la destination.
            if ($this->imagesResyncForcedCount > 0) {
                $this->log("RÉSUMÉ CYCLE IMAGES RENVOYÉES APRÈS DIVERGENCE SHOPIFY: " . $this->imagesResyncForcedCount
                    . " produit(s) où le hash Dolibarr était identique mais Shopify ne détenait plus le nombre de médias attendu"
                    . " (voir logs LOG_WARNING ci-dessus pour le détail par produit)", LOG_WARNING);
            }

            // Le cas le plus sournois des trois : ni saut volontaire, ni renvoi forcé, mais
            // ABSENCE DE SOURCE. Il se journalise en LOG_WARNING et nomme les produits, parce
            // qu'un compteur sans références oblige à fouiller le journal pour savoir lesquels.
            if ($this->imagesNoSourceFoundCount > 0) {
                $refsList = implode(', ', $this->imagesNoSourceFoundRefs);
                if ($this->imagesNoSourceFoundCount > count($this->imagesNoSourceFoundRefs)) {
                    $refsList .= ' (+' . ($this->imagesNoSourceFoundCount - count($this->imagesNoSourceFoundRefs)) . ' autre(s))';
                }
                $this->log("RÉSUMÉ CYCLE IMAGES SANS SOURCE DOLIBARR: " . $this->imagesNoSourceFoundCount
                    . " produit(s) dont l'envoi d'images a été abandonné faute d'image trouvée côté Dolibarr"
                    . " (ni index llx_ecm_files, ni disque) — ces produits restent SANS PHOTO côté Shopify."
                    . " Produits concernés : " . $refsList, LOG_WARNING);
            }

            // Story apparier-les-images-une-a-une-au-lieu-de-tout-detruire (AC1) : résumé visible
            // des échecs de CRÉATION de médias du cycle — le produit garde ses anciennes photos
            // (rien n'a été supprimé), mais la resynchronisation doit être réessayée au prochain
            // cycle. Même convention que les compteurs d'images ci-dessus.
            if ($this->imagesCreationFailedCount > 0) {
                $refsList = implode(', ', $this->imagesCreationFailedRefs);
                if ($this->imagesCreationFailedCount > count($this->imagesCreationFailedRefs)) {
                    $refsList .= ' (+' . ($this->imagesCreationFailedCount - count($this->imagesCreationFailedRefs)) . ' autre(s))';
                }
                $this->log("RÉSUMÉ CYCLE IMAGES EN ÉCHEC DE CRÉATION: " . $this->imagesCreationFailedCount
                    . " produit(s) dont la création de médias Shopify a échoué (totalement ou partiellement)"
                    . " — anciennes photos PRÉSERVÉES (aucune suppression), nouvelle tentative au prochain cycle."
                    . " Produits concernés : " . $refsList, LOG_ERR);
            }

            // MEDIUM (review 3 couches 27/09/2026) : résumé visible des échecs de SUPPRESSION
            // survenus APRÈS une création réussie — le produit se retrouve avec un doublon
            // (ancien + nouveau média), jamais sans photo, mais mérite d'être surveillé.
            if ($this->imagesDeleteFailedCount > 0) {
                $refsList = implode(', ', $this->imagesDeleteFailedRefs);
                if ($this->imagesDeleteFailedCount > count($this->imagesDeleteFailedRefs)) {
                    $refsList .= ' (+' . ($this->imagesDeleteFailedCount - count($this->imagesDeleteFailedRefs)) . ' autre(s))';
                }
                $this->log("RÉSUMÉ CYCLE IMAGES EN ÉCHEC DE SUPPRESSION: " . $this->imagesDeleteFailedCount
                    . " produit(s) où la suppression des anciens médias a échoué après une création réussie"
                    . " (doublon possible : ancien média non retiré + nouveau média créé)."
                    . " Produits concernés : " . $refsList, LOG_ERR);
            }

            // 2.6.9 (story b) : résumé de l'adoption par contenu des lots antérieurs à 2.6.9 et du repli `resend`.
            if ($this->imagesFingerprintAdoptedCount > 0 || $this->imagesFingerprintFailedCount > 0 || $this->imagesFingerprintDeferredCount > 0 || $this->imagesResendCount > 0) {
                $this->log("RÉSUMÉ CYCLE IMAGES : ADOPTION PAR CONTENU: " . $this->imagesFingerprintAdoptedCount . " empreinte(s) adoptée(s), "
                    . $this->imagesFingerprintFailedCount . " échec(s) réel(s), " . $this->imagesFingerprintDeferredCount . " reportée(s) (budget, média pas READY, réseau), "
                    . $this->imagesResendCount . " produit(s) renvoyé(s) par le repli resend (budget de téléchargement " . round($this->adoptionDownloadSecondsUsed, 1)
                    . " s sur " . self::IMAGE_ADOPTION_CYCLE_BUDGET_SECONDS . ")", $this->imagesFingerprintFailedCount > 0 ? LOG_WARNING : LOG_INFO);
            }

            // 2.6.9 : résumé des produits dont l'association variante - média est restée en échec (un report n'en est pas un).
            if ($this->imagesVariantLinkFailedCount > 0) {
                $refsList = implode(', ', $this->imagesVariantLinkFailedRefs);
                if ($this->imagesVariantLinkFailedCount > count($this->imagesVariantLinkFailedRefs)) {
                    $refsList .= ' (+' . ($this->imagesVariantLinkFailedCount - count($this->imagesVariantLinkFailedRefs)) . ' autre(s))';
                }
                $this->log("RÉSUMÉ CYCLE IMAGES : ASSOCIATION VARIANTE EN ÉCHEC: " . $this->imagesVariantLinkFailedCount
                    . " produit(s) dont au moins une variante n'a pas pu être liée à son image (erreur Shopify, média introuvable, image illisible)."
                    . " Réessayé aux cycles suivants (3 tentatives au plus pour une même association). Produits concernés : " . $refsList, LOG_WARNING);
            }

            // HIGH (re-review 27/09/2026, point 1) : résumé visible des produits DIFFÉRÉS —
            // budget de polling du cycle déjà épuisé, ou lot d'un cycle précédent encore en
            // cours de traitement chez Shopify. Ni un échec ni une réussite : une décharge de
            // charge, nouvelle tentative garantie EN PRIORITÉ au cycle suivant.
            if ($this->imagesDeferredForBudgetCount > 0) {
                $refsList = implode(', ', $this->imagesDeferredForBudgetRefs);
                if ($this->imagesDeferredForBudgetCount > count($this->imagesDeferredForBudgetRefs)) {
                    $refsList .= ' (+' . ($this->imagesDeferredForBudgetCount - count($this->imagesDeferredForBudgetRefs)) . ' autre(s))';
                }
                $this->log("RÉSUMÉ CYCLE IMAGES DIFFÉRÉES: " . $this->imagesDeferredForBudgetCount
                    . " produit(s) reportés (budget de polling du cycle épuisé, ou lot précédent encore en cours) —"
                    . " traités en PRIORITÉ au prochain cycle. Produits concernés : " . $refsList, LOG_INFO);
            }

            $this->db->commit();
            $this->persistRotationCounter($rotationConst, $rotationToPersist);
            // 2.6.3 : nettoyages de mapping « produit Shopify supprimé » empilés pendant la transaction, exécutés maintenant.
            $this->drainDeferredGoneCleanups();
            // 2.6.9 : état de réconciliation « variante - média » écrit après le commit, hors transaction.
            $this->persistVariantMediaState();
            return true;
        } catch (\Throwable $e) {
            // Review lot 4 (LOW-1) : \Throwable (TypeError/Error PHP 8 compris), sinon une Error laissait la transaction ouverte
            // et le compteur de rotation non écrit ; l'exception est re-levée telle quelle (comportement extérieur inchangé).
            $this->db->rollback();
            // BH-M1 : écrit aussi après un rollback — la passe a servi une famille, le cycle suivant doit passer à la suivante.
            $this->persistRotationCounter($rotationConst, $rotationToPersist);
            // 2.6.3 : un produit confirmé « supprimé » le reste même si le cycle a échoué ensuite.
            $this->drainDeferredGoneCleanups();
            // 2.6.9 : écrit aussi après un rollback (le marqueur et le compteur ne dépendent pas de la transaction annulée).
            $this->persistVariantMediaState();
            $this->log("Import Error: " . $e->getMessage(), LOG_ERR);
            throw $e;
        }
    }

    /**
     * Écrit le compteur de rotation des passes (S4) HORS de toute transaction (BH-M1) : à appeler après commit() ou
     * rollback() de importProducts(). Jamais bloquant.
     *
     * @param string   $rotationConst Nom de la constante
     * @param int|null $nextValue     Valeur à écrire (null = rien à persister)
     * @return void
     * @since 2.6.2
     */
    private function persistRotationCounter($rotationConst, $nextValue)
    {
        if ($nextValue === null) {
            return;
        }
        try {
            self::writeRotationCounter($this->db, $rotationConst, (int) $nextValue, $this->entity);
        } catch (\Throwable $e) {
            $this->log("persistRotationCounter - " . $e->getMessage(), LOG_WARNING);
        }
    }

    /**
     * Détermine la stratégie de synchronisation selon les options cochées
     *
     * @param object $dolProduct Dolibarr product object
     * @param string|null $shopifyProductId Shopify product ID if updating
     * @return array Strategy array with method and fields
     * @since 2.0.32
     */
    private function getSyncOptions()
    {
        // Analyse simple des options activées
        $options = [
            'sync_descriptions' => !empty($this->config->sync_product_descriptions) && $this->config->sync_product_descriptions == 1,
            'sync_prices' => !empty($this->config->sync_product_prices) && $this->config->sync_product_prices == 1,
            'sync_stocks' => !empty($this->config->sync_product_stocks) && $this->config->sync_product_stocks == 1,
            'sync_images' => !empty($this->config->sync_product_images) && $this->config->sync_product_images == 1,
            'sync_attributes' => !empty($this->config->sync_product_attributes) && $this->config->sync_product_attributes == 1,
            'sync_collections' => !empty($this->config->sync_product_collections) && $this->config->sync_product_collections == 1
        ];

        $this->log("Options de synchronisation activées:", LOG_DEBUG);
        $this->log("- Descriptions: " . ($options['sync_descriptions'] ? "OUI" : "NON"), LOG_DEBUG);
        $this->log("- Prix: " . ($options['sync_prices'] ? "OUI" : "NON"), LOG_DEBUG);
        $this->log("- Stocks: " . ($options['sync_stocks'] ? "OUI" : "NON"), LOG_DEBUG);
        $this->log("- Images: " . ($options['sync_images'] ? "OUI" : "NON"), LOG_DEBUG);
        $this->log("- Attributs: " . ($options['sync_attributes'] ? "OUI" : "NON"), LOG_DEBUG);
        $this->log("- Collections: " . ($options['sync_collections'] ? "OUI" : "NON"), LOG_DEBUG);

        return $options;
    }

    /**
     * Récupère le stock d'un produit selon la configuration (réel ou virtuel)
     *
     * @param object $dolProduct Le produit Dolibarr
     * @return int Le stock calculé
     * @since 2.0.32
     */
    private function getProductStock($dolProduct)
    {
        // Utiliser le stock virtuel si configuré, sinon le stock réel
        if (!empty($this->config->use_virtual_stock) && $this->config->use_virtual_stock == 1) {
            return isset($dolProduct->stock_theorique) ? (int)$dolProduct->stock_theorique : 0;
        } else {
            return isset($dolProduct->stock_reel) ? (int)$dolProduct->stock_reel : 0;
        }
    }

    /**
     * Factory protégée du résolveur de stock des kits (surchargeable en test).
     *
     * @return KitStockResolver
     * @since 2.6.3
     */
    protected function createKitStockResolver()
    {
        return new KitStockResolver($this->db, (int) $this->entity);
    }

    /**
     * Stock À POUSSER vers Shopify pour un produit (cycle d'export du cron : sites `syncVariantStocksOnly()` et export `productSet`).
     * Story 67-11 : MÊME source que le déclencheur (KitStockResolver) — sans elle, le cron repousserait toutes les 15 minutes le
     * stock propre du kit (0 sur 23/24) par-dessus la valeur calculée. Un produit ordinaire, un kit en repli « legacy » ou sans
     * composant limitant garde getProductStock(), inchangé (aucun plancher ajouté pour un produit ordinaire).
     *
     * @param object     $dolProduct Produit Dolibarr (`load_stock` déjà appelé, sans `novirtual` en mode virtuel)
     * @param array|null $failure    [OUT] `null` ou `['kind' => 'transient'|'persistent', 'message' => string]` : kit à composition invalide
     * @return int|null Stock ; null = kit invalide (l'article n'est PAS envoyé, jamais 0)
     * @since 2.6.3
     */
    protected function resolveProductStockForPush($dolProduct, &$failure = null)
    {
        $failure = null;
        if ($this->kitResolver === null) {
            $this->kitResolver = $this->createKitStockResolver();
        }
        $this->kitResolver->resetBatchMemo(); // lot = un produit ; jamais de valeur mémoïsée d'un produit précédent
        $useVirtualStock = !empty($this->config->use_virtual_stock) && $this->config->use_virtual_stock == 1;

        $kit = $this->kitResolver->resolve($dolProduct, $useVirtualStock);
        if ($kit['status'] === 'invalid') {
            $failure = array('kind' => $kit['kind'], 'message' => $kit['message']);
            return null;
        }
        if ($kit['status'] === 'computed') {
            $value = (int) $kit['value'];
            if ($value < 0) {
                // Shopify refuse les stocks négatifs : plancher 0 APPLIQUÉ AUX SEULS KITS CALCULÉS (un produit ordinaire n'est
                // pas modifié : l'absence de plancher du cron pour lui est un défaut existant, tracé à part).
                $this->log("resolveProductStockForPush - Stock négatif (" . $value . ") ajusté à 0 pour Shopify (kit " . (isset($dolProduct->ref) ? $dolProduct->ref : $dolProduct->id) . ")", LOG_WARNING);
                $value = 0;
            }
            return $value;
        }
        return $this->getProductStock($dolProduct);
    }

    /**
     * Le kit à composition invalide est-il déjà en échec DANS son délai croissant (60, 120, 240 puis 360 min,
     * computeFailedRetryDelayMinutes()) ? Une lecture de `failed_streak`, `last_failed_at` et de l'horloge du moteur, comme
     * buildProductMappingSelectSql(). Ligne absente ou jamais en échec : hors délai.
     *
     * @param int $kitId Kit
     * @return bool
     * @since 2.6.3
     */
    private function isKitFailureInsideDelay($kitId)
    {
        $sql = "SELECT UNIX_TIMESTAMP(last_failed_at) AS last_failed_at_unix, UNIX_TIMESTAMP() AS db_now_unix, failed_streak"
            . " FROM " . MAIN_DB_PREFIX . $this->table_element
            . " WHERE fk_product = " . (int) $kitId . " AND entity = " . (int) $this->entity
            . $this->buildMappingStoreReadScope() . $this->buildMappingStoreReadTail();
        $resql = $this->db->query($sql);
        if (!$resql) {
            return false; // lecture impossible : on écrit (jamais de silence sur un kit invalide)
        }
        $row = $this->db->fetch_object($resql);
        $this->db->free($resql);
        if (!$row || !isset($row->last_failed_at_unix) || $row->last_failed_at_unix === null || $row->last_failed_at_unix === '') {
            return false;
        }
        $now = (isset($row->db_now_unix) && $row->db_now_unix !== null && $row->db_now_unix !== '') ? (int) $row->db_now_unix : time();
        $delaySeconds = self::computeFailedRetryDelayMinutes((int) $row->failed_streak) * 60;
        return ($now - (int) $row->last_failed_at_unix) < $delaySeconds;
    }

    /**
     * Conduite à tenir pour un kit à composition invalide au cycle de stock (story 67-11, décision 12). `transient` : WARNING,
     * JAMAIS marqué (retenté au cycle suivant). `persistent` : marqué en échec avec le délai croissant EXISTANT
     * (`manageProductMapping(..., 'failed', <message traduit>)`) SEULEMENT hors délai — dans le délai : aucune écriture, aucun
     * incrément de `failed_streak`, aucun WARNING (DEBUG nommant la cause), le kit restant relu à la cadence du stock (15 min)
     * pour repartir dès la correction de la composition.
     *
     * @param object $kit     Produit kit
     * @param array  $failure ['kind', 'message']
     * @param bool   $mark    false = site d'export `productSet` : jamais de marque (le cycle de stock la porte)
     * @param int    $parentId Produit PARENT quand le kit est une déclinaison (id différent du kit) : le marqueur
     *                         `kitInvalidMarkedProducts` est posé AUSSI sur lui (syncProduct() le relit sous l'id du parent) et son verrou
     *                         'pending' est relâché par un statut `skipped` SANS estampille `last_stock_sync` ni `last_content_sync`
     *                         (le parent reste dû à la cadence du stock ; le message d'échec et le délai croissant sont portés par la
     *                         ligne de la déclinaison)
     * @return void
     * @since 2.6.3
     */
    private function handleInvalidKitStock($kit, array $failure, $mark = true, $parentId = 0)
    {
        $kitId = (int) $kit->id;
        $parentId = (int) $parentId;
        $this->stockSyncFailedCount++;
        if ($failure['kind'] !== 'persistent' || !$mark) {
            $this->log("Kit " . (isset($kit->ref) ? $kit->ref : $kitId) . " : " . $failure['message'], LOG_WARNING);
            return;
        }
        if ($this->isKitFailureInsideDelay($kitId)) {
            // Dans le délai : ni nouvelle marque, ni incrément de failed_streak, ni WARNING. Seul le verrou 'pending' posé par
            // syncProduct() est relâché et le statut `failed` rétabli ($keepFailureState : last_failed_at, failed_streak et
            // message INTACTS), comme la retentative de contenu bloquée (S5) — sinon la ligne resterait `pending`.
            $this->log("Kit " . (isset($kit->ref) ? $kit->ref : $kitId) . " : composition invalide, déjà en échec dans son délai de retentative (aucune nouvelle marque) : " . $failure['message'], LOG_DEBUG);
            $this->manageProductMapping($kitId, null, null, null, 'failed', null, true, false, false, true);
            $this->markInvalidKitParent($kitId, $parentId);
            $this->kitInvalidMarkedProducts[$kitId] = true;
            return;
        }
        $this->manageProductMapping($kitId, null, null, null, 'failed', $failure['message'], true, false);
        $this->markInvalidKitParent($kitId, $parentId);
        $this->kitInvalidMarkedProducts[$kitId] = true;
        $this->log("Kit " . (isset($kit->ref) ? $kit->ref : $kitId) . " marqué en échec (délai croissant) : " . $failure['message'], LOG_WARNING);
    }

    /**
     * Kit à composition invalide qui est une DÉCLINAISON : pose le marqueur sur le produit parent (celui que syncProduct() relit)
     * et relâche son verrou 'pending'. Statut du parent : `skipped`, sans `last_stock_sync` ni `last_content_sync` ; le message et
     * le délai croissant restent sur la ligne de la déclinaison.
     *
     * @param int $kitId    Déclinaison kit
     * @param int $parentId Parent (0 ou égal au kit : rien à faire)
     * @return void
     * @since 2.6.3
     */
    private function markInvalidKitParent($kitId, $parentId)
    {
        if ($parentId <= 0 || $parentId === (int) $kitId) {
            return;
        }
        $this->manageProductMapping($parentId, null, null, null, 'skipped', null, true, false, false, false, false);
        $this->kitInvalidMarkedProducts[$parentId] = true;
    }

    /**
     * Synchronisation STOCK UNIQUEMENT - Ne touche à aucune autre donnée Shopify
     *
     * @param object $dolProduct Dolibarr product object
     * @param string|null $shopifyProductId Shopify product ID if available
     * @return bool True if sync was successful
     * @since 2.0.32
     */
    private function syncInventoryOnly($dolProduct, $shopifyProductId = null)
    {
        $this->log("=== MODE STOCK UNIQUEMENT ===", LOG_INFO);
        $this->log("Synchronisation UNIQUEMENT du stock - Préservation de toutes les données Shopify", LOG_INFO);

        try {
            // Si on n'a pas l'ID produit Shopify, on cherche par SKU
            if (!$shopifyProductId) {
                $this->log("Recherche du produit Shopify par SKU: " . $dolProduct->ref, LOG_DEBUG);
                $shopifyProduct = $this->shopifyApi->findProductBySku($dolProduct->ref);
                if (!$shopifyProduct) {
                    $this->log("Produit introuvable sur Shopify avec SKU: " . $dolProduct->ref, LOG_WARNING);
                    return false;
                }
                $shopifyProductId = $shopifyProduct->legacyResourceId;
            }

            // Récupérer les variantes du produit Shopify par SKU
            $this->log("Récupération des variantes pour le produit Shopify ID: " . $shopifyProductId, LOG_DEBUG);
            $shopifyVariants = $this->shopifyApi->getProductVariants($shopifyProductId);

            if (empty($shopifyVariants)) {
                $this->log("Aucune variante trouvée pour le produit Shopify ID: " . $shopifyProductId, LOG_WARNING);
                return false;
            }

            $stockUpdated = false;

            // Parcourir toutes les variantes et mettre à jour le stock si le SKU correspond
            foreach ($shopifyVariants as $variant) {
                // AC4 (story variante-sans-correspondance-sku-ignoree-en-silence) : un seul test de
                // SKU, SkuVariantMatcher::normalizeSku() — null et '' toujours "pas de SKU".
                $variantSku = SkuVariantMatcher::normalizeSku(isset($variant->sku) ? $variant->sku : null);
                if ($variantSku === null) {
                    continue;
                }

                // Vérifier si cette variante correspond au produit Dolibarr
                if ($variantSku === SkuVariantMatcher::normalizeSku($dolProduct->ref)) {
                    $this->log("Variante trouvée avec SKU correspondant: " . $variant->sku, LOG_DEBUG);

                    // Calculer le stock Dolibarr
                    $stock = $this->getProductStock($dolProduct);
                    $this->log("Stock Dolibarr calculé: " . $stock, LOG_DEBUG);

                    // Utiliser inventorySetQuantities pour une mise à jour directe du stock
                    $success = $this->updateSingleVariantStock($variant, $stock);

                    if ($success) {
                        $this->log("Stock mis à jour avec succès pour SKU: " . $variant->sku . " → " . $stock, LOG_INFO);
                        $stockUpdated = true;
                    } else {
                        $this->log("Échec de la mise à jour du stock pour SKU: " . $variant->sku, LOG_ERR);
                    }
                }
            }

            if ($stockUpdated) {
                $this->log("=== SUCCÈS MODE STOCK UNIQUEMENT ===", LOG_INFO);
                $this->log("Stock synchronisé SANS modifier aucune autre donnée Shopify", LOG_INFO);
                return true;
            } else {
                $this->log("Aucune variante avec SKU correspondant trouvée", LOG_WARNING);
                return false;
            }

        } catch (Exception $e) {
            $this->log("Erreur lors de la synchronisation stock uniquement: " . $e->getMessage(), LOG_ERR);
            return false;
        }
    }

    /**
     * Met à jour uniquement le stock d'une variante spécifique
     *
     * @param object $variant Variant object from Shopify (must have inventoryItemId)
     * @param int $stock New stock quantity
     * @return bool True if update was successful
     * @since 2.0.33
     *
     * Code mort (via syncInventoryOnly(), sans appelant). Non retiré (hotfix 2.6.2) : la ligne envoyée
     * ne porte ni current_ ni on_hand_shopify_quantity, donc ShopifyApi::inventorySetQuantities() la
     * refuse proprement (« référence de stock inconnue ») au lieu d'envoyer changeFromQuantity: 0.
     */
    private function updateSingleVariantStock($variant, $stock)
    {
        $this->log("Mise à jour stock variant SKU: " . ($variant->sku ?? 'unknown') . " → " . $stock, LOG_DEBUG);

        try {
            // Vérifier que la variante a un inventoryItemId
            if (empty($variant->inventoryItemId)) {
                $this->log("Pas d'inventoryItemId pour la variante SKU: " . ($variant->sku ?? 'unknown'), LOG_WARNING);
                return false;
            }

            // Préparer les quantités pour l'API Shopify
            // FIX v2.4.1 (hotfix) : clés harmonisées en snake_case avec inventorySetQuantities()
            // (AVANT : 'inventoryItemId'/'quantity' en camelCase — jamais lues par l'API, qui
            // n'accède qu'à 'inventory_item_id'/'location_id'/'available_adjustment' — l'appel
            // envoyait donc un inventoryItemId vide à Shopify)
            // 2.6.3 : emplacement vide (déjà consigné en LOG_ERR par getShopifyLocationId()) = AUCUNE mutation envoyée :
            // Shopify rejetterait un identifiant d'emplacement vide, et le rejet serait compté comme une erreur de plus.
            $shopifyLocationGid = $this->getShopifyLocationId();
            if ($shopifyLocationGid === '') {
                return false;
            }

            $quantities = [
                [
                    'inventory_item_id' => $variant->inventoryItemId,
                    'location_id' => $shopifyLocationGid, // Emplacement de CETTE boutique
                    'available_adjustment' => max(0, (int)$stock), // Shopify n'accepte pas les stocks négatifs
                    'sku' => $variant->sku ?? null
                ]
            ];

            // Appeler l'API Shopify pour mettre à jour l'inventaire
            $response = $this->shopifyApi->inventorySetQuantities($quantities);

            // Vérifier la réponse
            // FIX v2.4.1 (hotfix) : l'ancienne clé 'inventorySetQuantities' n'a jamais existé dans
            // la réponse GraphQL (le champ retourné porte le nom de la mutation réellement
            // exécutée) — ce check était donc toujours faux et les userErrors jamais détectées.
            // inventorySetQuantities() retourne désormais une réponse agrégée normalisée
            // exposant directement `userErrors` (fusion des 2 chemins delta/fallback).
            // Re-review 66-1 : tester AUSSI `errors` (erreur de premier niveau : throttle, 401, 403…), la
            // réponse non-objet et l'échec agrégé (`failedCount`) — comme les autres appelants. Sans cela,
            // une réponse en erreur restait un « succès » silencieux.
            $responseFailed = !is_object($response)
                || !empty($response->errors)
                || !empty($response->userErrors)
                || (isset($response->failedCount) && (int) $response->failedCount > 0);
            if ($responseFailed) {
                $errors = [];
                if (is_object($response)) {
                    foreach ((array) ($response->userErrors ?? []) as $error) {
                        $field = (is_object($error) && isset($error->field)) ? (is_array($error->field) ? implode('.', $error->field) : $error->field) : '';
                        $errors[] = trim($field . ': ' . (is_object($error) && isset($error->message) ? $error->message : json_encode($error)), ': ');
                    }
                    foreach ((array) ($response->errors ?? []) as $error) {
                        $errors[] = (is_object($error) && isset($error->message)) ? (string) $error->message : (is_string($error) ? $error : json_encode($error));
                    }
                }
                if (empty($errors)) {
                    $errors[] = is_object($response) ? 'échec agrégé (failedCount)' : 'réponse Shopify illisible ou vide';
                }
                $this->stockSyncFailedCount++;
                $this->log("Erreurs API Shopify pour mise à jour stock (SKU: " . ($variant->sku ?? 'unknown') . "): " . implode(', ', $errors), LOG_ERR);
                return false;
            }

            $this->log("Stock variant mis à jour avec succès: " . ($variant->sku ?? 'unknown') . " → " . $stock, LOG_INFO);
            return true;

        } catch (Exception $e) {
            $this->log("Exception lors de la mise à jour du stock variant: " . $e->getMessage(), LOG_ERR);
            return false;
        }
    }

    /**
     * Récupère l'ID de la location Shopify par défaut
     *
     * @return string Location ID
     * @since 2.0.33
     */
    private function getShopifyLocationId()
    {
        // Utiliser la même config que le reste du module (cohérence avec syncVariantStocksOnly, updateVariantInventory)
        if (!empty($this->config->shopify_location_id)) {
            return 'gid://shopify/Location/' . $this->config->shopify_location_id;
        }

        // 2.6.3 : jamais de repli sur la constante globale (emplacement de la boutique par défaut) pour une boutique
        // SECONDAIRE sans emplacement propre.
        if ($this->isMappingSecondaryStore()) {
            $this->log("ERREUR: Emplacement non configure pour la boutique secondaire #" . $this->getMappingStoreId() . " - stock sync impossible, aucun repli sur l'emplacement de la boutique par defaut", LOG_ERR);
            return '';
        }

        // Fallback sur la constante globale
        $locationId = getDolGlobalString('DOLI2SHOP_LOCATION_ID', '');
        if (!empty($locationId)) {
            return 'gid://shopify/Location/' . $locationId;
        }

        $this->log("ERREUR: Aucun shopify_location_id configuré — stock sync impossible", LOG_ERR);
        return '';
    }

    /**
     * Story stock-article-non-active-emplacement-reselection-perpetuelle (AC1) : plafond de
     * cycles CONSÉCUTIFS où un article peut rester non résolu (référence de stock illisible à
     * l'emplacement configuré) avant que le produit ne soit considéré comme "plafonné" (retenté
     * à intervalle élargi, plus à chaque cycle). Configurable, défaut raisonnable de l'ordre de
     * quelques cycles (proposition story : 4 à 6, soit ~1h à 1h30 à 15 minutes/cycle).
     *
     * @return int
     * @since 2.6.0
     */
    private function getLocationUnresolvedStreakCap()
    {
        return max(1, (int) getDolGlobalInt('DOLI2SHOP_LOCATION_UNRESOLVED_STREAK_CAP', 5));
    }

    /**
     * Story stock-article-non-active-emplacement-reselection-perpetuelle (AC2) : intervalle
     * élargi (en heures) auquel un produit "plafonné" reste malgré tout retenté — jamais une
     * suppression silencieuse de la synchronisation, juste beaucoup moins souvent tant qu'aucune
     * action manuelle n'a été faite côté Shopify.
     *
     * @return int
     * @since 2.6.0
     */
    private function getLocationUnresolvedRetryHours()
    {
        return max(1, (int) getDolGlobalInt('DOLI2SHOP_LOCATION_UNRESOLVED_RETRY_HOURS', 6));
    }

    /**
     * Story stock-article-non-active-emplacement-reselection-perpetuelle (AC2) : fragment SQL
     * d'éligibilité "stock à rattraper", utilisé PAR LES DEUX requêtes de sélection candidates de
     * importProducts() (produits simples ET produits parents — même fragment, jamais dupliqué à
     * la main, pour ne jamais risquer de diverger entre les deux).
     *
     * Sous le plafond (`location_unresolved_streak < cap`) : comportement STRICTEMENT INCHANGÉ,
     * fenêtre de 15 minutes comme avant cette story (non-régression du cas transitoire, AC4).
     * Au-delà du plafond : fenêtre élargie (`getLocationUnresolvedRetryHours()`) — le produit
     * reste sélectionnable (jamais une suppression silencieuse de la synchronisation) mais
     * beaucoup moins souvent, le temps qu'une action manuelle soit faite côté Shopify.
     *
     * Re-review 27/09/2026 (CRITICAL) : quand TOUT le lot d'un produit est écarté (aucune
     * variante résolue à l'emplacement — le cas même de cette story pour un produit SIMPLE, ou un
     * produit parent dont AUCUNE déclinaison ne matche), `syncProduct()` écrit
     * `last_sync_status = 'skipped'` sur la ligne parent à CHAQUE cycle
     * (importproducts.class.php ~1450). Les deux requêtes de sélection portaient jusqu'ici une
     * branche INDÉPENDANTE `OR sync.last_sync_status != 'success'`, qui resélectionnait ce produit
     * à chaque cycle SANS AUCUN égard pour `location_unresolved_streak` : le plafond n'avait alors
     * strictement aucun effet sur le cas qui motive cette story. Ce fragment intègre désormais
     * cette condition, mais UNIQUEMENT gatée par le plafond (`COALESCE(..., 0) < cap`) : tant que
     * le produit n'est PAS plafonné, un statut différent de 'success' (erreur réseau, produit
     * jamais synchronisé avec succès, etc.) continue de déclencher une resélection IMMÉDIATE,
     * exactement comme avant cette story — seul le cas "plafonné" est ralenti. `COALESCE` protège
     * une ligne sans compteur persisté (NULL par LEFT JOIN) — cas déjà couvert par ailleurs par
     * `sync.last_sync_status IS NULL` (branche indépendante, hors de ce fragment), mais gardé ici
     * par défense en profondeur : "NULL < cap" vaudrait NULL (donc faux) sans ce COALESCE.
     *
     * @return string Fragment SQL déjà entre parenthèses, à combiner par OR avec les autres
     *                conditions de re-sync (statut IS NULL, contenu 24h).
     * @since 2.6.0
     */
    private function buildStockCatchupEligibilityClause()
    {
        $cap = $this->getLocationUnresolvedStreakCap();

        return "("
            . "(sync.last_sync_status != 'success' AND COALESCE(sync.location_unresolved_streak, 0) < " . (int) $cap . ")"
            . " OR " . $this->buildStockCadenceTerms()
            . ")";
    }

    /**
     * Les deux branches de CADENCE de la clause ci-dessus (stock plus ancien que 15 min sous le plafond ;
     * intervalle élargi au-delà), SANS la branche « statut non success » : texte brut `(a) OR (b)`, partagé par
     * buildStockCatchupEligibilityClause() et buildStockCadenceClause() (une seule définition de la cadence).
     *
     * @return string
     * @since 2.6.2
     */
    private function buildStockCadenceTerms()
    {
        $cap = $this->getLocationUnresolvedStreakCap();
        $retryHours = $this->getLocationUnresolvedRetryHours();

        return "(COALESCE(sync.location_unresolved_streak, 0) < " . (int) $cap
            . " AND (sync.last_stock_sync IS NULL OR sync.last_stock_sync < DATE_SUB(NOW(), INTERVAL 15 MINUTE)))"
            . " OR (COALESCE(sync.location_unresolved_streak, 0) >= " . (int) $cap
            . " AND sync.last_stock_sync < DATE_SUB(NOW(), INTERVAL " . (int) $retryHours . " HOUR))";
    }

    /**
     * Cadence du STOCK seule, entre parenthèses (hotfix 2.6.2, S5) : ce qui reste éligible pour une ligne dont
     * le CONTENU est en attente après un échec (le délai ne bloque jamais le stock).
     *
     * @return string
     * @since 2.6.2
     */
    private function buildStockCadenceClause()
    {
        return "(" . $this->buildStockCadenceTerms() . ")";
    }

    /**
     * Hotfix 2.6.2 (AC3/C4) : budget TEMPS d'un cycle d'export, en secondes. Le délai du cron est de
     * 300 s (ImportProductsCron) : on s'arrête proprement à 240 s, avec la marge de la boucle images,
     * des collections et des résumés de fin de cycle.
     */
    const CRON_TIME_BUDGET_SECONDS = 240;

    /**
     * Échéance GLOBALE du cron (instant de l'horloge active : `microtime(true)` en production, cf. nowForBudget()), fixée par ImportProductsCron (début + 240 s) et partagée
     * par toutes les boutiques d'un même passage (R5). null = chemin hors cron (appelant direct) : l'échéance
     * est alors celle de CE cycle (début + CRON_TIME_BUDGET_SECONDS).
     *
     * @var float|null
     */
    private $cronDeadline = null;

    /**
     * Horloge injectée des budgets de temps (tests uniquement, cf. setBudgetClock()). null = horloge réelle.
     * Propriété NON typée : PHP interdit de typer une propriété `callable`.
     *
     * @var callable|null
     * @since 2.6.3
     */
    private $budgetClock = null;

    /**
     * Instant de DÉBUT de la synchro de produit en cours (R7), `Y-m-d H:i:s` côté SQL ; null hors synchro.
     *
     * @var string|null
     */
    private $contentSyncInstant = null;

    /**
     * Review lot 4 (MEDIUM-1) : true si le dernier syncVariantStocksOnly() a réellement tenté un appel d'envoi de
     * stock à Shopify (qu'il ait réussi ou non). false = rien n'était à envoyer.
     *
     * @var bool
     */
    protected $lastStockSyncAttempted = false;

    /** Plafond par défaut de nettoyages de mapping sur une fenêtre de 24 h, remise à zéro à son expiration et par (entité, boutique) (constante DOLI2SHOP_AUTO_CLEANUP_MAX_PER_DAY). */
    const AUTO_CLEANUP_MAX_PER_DAY_DEFAULT = 20;

    /** Durée de la fenêtre du plafond (remise à zéro à son expiration), en heures (horloge de la base de données). */
    const GONE_CLEANUP_WINDOW_HOURS = 24;

    /**
     * Sonde témoin : sans produit témoin disponible pour la boutique (tous ses mappings sont suspects, ou aucun mapping valide),
     * le nettoyage n'est autorisé que si le nombre de produits suspects de l'exécution est au plus ce seuil.
     */
    const GONE_NO_WITNESS_MAX_SUSPECTS = 5;

    /**
     * Reprise au premier échec d'un lot collectionAddProducts (2.6.3, collections-appel-avant-nettoyage-id-mort) : plafond de
     * sondes d'existence par lot en échec, par exécution (toutes collections confondues), et nombre de verdicts `unknown`
     * consécutifs après lesquels les sondes de lot sont suspendues jusqu'à la fin de l'exécution. Constantes de classe, non
     * réglables en base. La sonde TÉMOIN (probeGoneWitness()) n'entre dans aucun de ces plafonds.
     */
    const COLLECTION_FAILURE_PROBE_MAX_PER_BATCH = 25;
    const COLLECTION_FAILURE_PROBE_MAX_PER_RUN = 100;
    const COLLECTION_FAILURE_PROBE_MAX_CONSECUTIVE_UNKNOWN = 3;

    /**
     * Budget de temps CUMULÉ des sondes de reprise, par exécution (secondes), indépendant de l'échéance du cron : hors cron
     * (synchro manuelle, `cronDeadline === null`, dans la transaction) il est la seule borne de temps de la reprise.
     */
    const COLLECTION_FAILURE_PROBE_MAX_SECONDS = 20;

    /** Issues de cleanupGoneShopifyProductMapping(). */
    const GONE_CLEANUP_CLEANED = 'cleaned';
    const GONE_CLEANUP_DEFERRED = 'deferred';
    const GONE_CLEANUP_REFUSED = 'refused';
    const GONE_CLEANUP_SKIPPED = 'skipped';

    /**
     * Résultat de la sonde TÉMOIN de l'exécution courante, par boutique (UNE seule sonde par exécution et par boutique) :
     * 'exists' (la boutique est la bonne : nettoyages autorisés), 'gone' (reconnexion probable à une autre boutique), 'unknown'
     * (réseau, limite de débit, erreur SQL) ou 'none' (aucun témoin disponible). Remis à zéro au début de importProducts()
     * et d'importProductsManual().
     *
     * @var array<int,string>
     */
    private $goneWitness = array();

    /**
     * Nombre de produits suspects (confirmés `gone` par leur propre sonde) de l'exécution courante, par boutique.
     *
     * @var array<int,int>
     */
    private $goneSuspectCount = array();

    /**
     * Boutiques pour lesquelles le refus « trop de suspects sans témoin » a déjà été journalisé (une ligne LOG_ERR).
     *
     * @var array<int,bool>
     */
    private $goneTooManyReported = array();

    /**
     * Demandes déjà traitées pendant l'exécution, par "boutique:shopifyProductId" => issue (déduplication : une même
     * demande ne compte ni comme nouvelle sonde ni comme nouveau nettoyage).
     *
     * @var array<string,string>
     */
    private $goneCleanupRequested = array();

    /**
     * Demandes de nettoyage CONFIRMÉES `gone` mais pas encore exécutées : empilées quand une transaction est ouverte
     * (un begin/commit imbriqué ne persiste rien et son rollback est un no-op : suppression partielle possible) ou tant
     * que l'absence de témoin rend la décision dépendante du nombre final de suspects. Vidée par drainDeferredGoneCleanups() hors de toute transaction.
     *
     * @var array<int,array{dolibarrProductId:int,shopifyProductId:string,source:string,storeId:int}>
     */
    private $deferredGoneCleanups = array();

    /**
     * Produits Dolibarr dont le nettoyage a été refusé (ligne marquée `failed`) pendant l'appel courant : l'appelant ne
     * doit pas réécrire un statut par-dessus.
     *
     * @var array<int,bool>
     */
    private $goneCleanupRefusedProducts = array();

    /**
     * Verdicts des sondes d'existence Shopify de l'exécution courante, clé `<boutique>:<id numérique>` -> 'gone' | 'exists' | 'unknown'
     * (2.6.3, collections-appel-avant-nettoyage-id-mort). Écrit à UN seul endroit : cleanupGoneShopifyProductMapping(), juste après
     * la sonde. Seul 'gone' filtre un lot de collections ; 'exists' et 'unknown' évitent seulement de re-sonder dans la reprise.
     *
     * @var array<string,string>
     */
    private $shopifyExistenceVerdicts = array();

    /** Sondes émises par la reprise des lots de collections en échec dans l'exécution courante (plafond COLLECTION_FAILURE_PROBE_MAX_PER_RUN). @var int */
    private $collectionProbesThisRun = 0;

    /** Verdicts `unknown` consécutifs des sondes de reprise (arrêt à COLLECTION_FAILURE_PROBE_MAX_CONSECUTIVE_UNKNOWN). @var int */
    private $collectionProbeConsecutiveUnknown = 0;

    /** Sondes de reprise suspendues jusqu'à la fin de l'exécution (panne réseau / throttling, exception de transport). @var bool */
    private $collectionProbeSuspended = false;

    /** Temps cumulé (secondes) passé dans les sondes de reprise de l'exécution (budget COLLECTION_FAILURE_PROBE_MAX_SECONDS). @var float */
    private $collectionProbeSecondsSpent = 0.0;

    /** Collections déjà reprises SANS aucun produit `gone` dans l'exécution : jamais reprises une seconde fois. @var array<string,bool> */
    private $collectionRecoveredWithoutGone = array();

    /**
     * Kits dont la composition INVALIDE (`persistent` : cycle, profondeur, nombre de nœuds) vient d'être marquée en échec par
     * syncVariantStocksOnly() pendant l'appel courant (story 67-11, décision 12) : syncProduct() ne réécrit aucun statut par-dessus
     * (ni skipped ni success) et rend `skipped`. Même modèle que $goneCleanupRefusedProducts.
     *
     * @var array<int,bool>
     * @since 2.6.3
     */
    private $kitInvalidMarkedProducts = array();

    /**
     * Résolveur du stock des kits (story 67-11), paresseux.
     *
     * @var KitStockResolver|null
     * @since 2.6.3
     */
    private $kitResolver = null;

    /**
     * Message de refus écrit par refuseGoneCleanup() dans `last_sync_error`, par produit Dolibarr (2.6.3) : le `catch` de
     * syncProduct() le reprend pour le rapport de synchro manuelle (refus de titre illisible).
     *
     * @var array<int,string>
     */
    private $goneCleanupRefusalMessages = array();

    /**
     * Nettoyage demandé par updateVariantInventory() (« Product does not exist ») : exécuté par syncProduct() APRÈS
     * le commit ou le rollback de sa transaction, jamais dedans (un commit imbriqué ne persiste rien, et syncProduct()
     * aurait pu réécrire le mapping avec l'ID mort ensuite).
     *
     * @var array{dolibarrProductId:int,shopifyProductId:string,source:string,ref?:string}|null
     */
    private $pendingGoneProductCleanup = null;

    /**
     * Fixe l'échéance globale du cron (R5). Sans elle, chaque boutique repartirait avec ses propres 240 s et
     * N boutiques dépasseraient les 300 s du cron.
     *
     * @param float|null $deadline Instant absolu dans l'unité de l'horloge active (`microtime(true)` en production, horloge injectée en test, cf. setBudgetClock()), null pour revenir au budget propre au cycle
     * @return void
     * @since 2.6.2
     */
    public function setCronDeadline($deadline)
    {
        $this->cronDeadline = ($deadline === null) ? null : (float) $deadline;
    }

    /**
     * Pose (ou retire, avec null) l'horloge qui sert à TOUS les budgets de temps de la classe : instant
     * courant et échéance de setCronDeadline() sont alors exprimés dans l'unité de cet appelable.
     *
     * @internal Réservé aux tests unitaires, jamais appelé en production (garde BudgetClockGuardTest).
     * @param callable|null $clock Appelable sans argument qui rend l'instant courant, null = microtime(true)
     * @return void
     * @since 2.6.3
     */
    public function setBudgetClock(?callable $clock): void
    {
        $this->budgetClock = $clock;
    }

    /**
     * Instant courant des budgets de temps : `microtime(true)` par défaut, ou l'instant de l'horloge
     * injectée. Seul point de lecture de l'horloge de la classe (garde BudgetClockGuardTest). Protégée
     * comme ShopifyWebhooks::nowForBudget() (story 2.4.7-2) ; un appelable qui lève une exception la
     * laisse remonter.
     *
     * @return float
     * @since 2.6.3
     */
    protected function nowForBudget(): float
    {
        if ($this->budgetClock !== null) {
            return (float) call_user_func($this->budgetClock);
        }
        return microtime(true);
    }

    /**
     * Hotfix 2.6.2 (R4, S5) : délai CROISSANT avant de retenter le CONTENU d'un produit en échec. Sans lui,
     * dix échecs PERMANENTS (ex. « max 3 options », story séparée) reprendraient chacun une place à chaque
     * cycle : la famine reviendrait par la porte des `failed`. Délai = min(FAILED_RETRY_MAX_MINUTES,
     * FAILED_RETRY_BASE_MINUTES × 2^(failed_streak − 1)) : 60, 120, 240, puis 360 minutes (plafond 6 h).
     * Il ne bloque QUE le contenu : le stock continue de suivre sa cadence normale (15 min).
     */
    const FAILED_RETRY_BASE_MINUTES = 60;
    const FAILED_RETRY_MAX_MINUTES = 360;
    /** Exposant maximal de la progression (streak ≥ 4 : 60 × 2^3 = 480, ramené au plafond de 360). */
    const FAILED_RETRY_MAX_STREAK_STEP = 4;

    /**
     * Part RÉSERVÉE du budget produits aux modifications de contenu hors prix (S1) : ceil(L / 3) par passage.
     */
    const CONTENT_RESERVE_DIVISOR = 3;

    /**
     * Délai (minutes) au-delà duquel un verrou `pending` est considéré comme abandonné (cron tué) : le
     * même que isSyncLocked() (5 minutes).
     */
    const STALE_LOCK_MINUTES = 5;

    /**
     * Plancher (minutes) avant lequel le délai d'échec n'est JAMAIS levé, même par un prix modifié (ECH-1) : un
     * produit qui échoue toutes les minutes à cause de ce qu'on vient de corriger ne doit pas boucler.
     */
    const FAILED_RETRY_LIFT_FLOOR_MINUTES = 60;

    /**
     * Délai (minutes) avant de retenter le contenu d'un produit en échec, selon son nombre d'échecs
     * consécutifs (S5). Miroir PHP exact de buildFailedBackoffDelayMinutesSql() (un test compare les deux).
     *
     * @param int $failedStreak Échecs consécutifs de contenu (0 traité comme 1)
     * @return int Minutes
     * @since 2.6.2
     */
    public static function computeFailedRetryDelayMinutes($failedStreak)
    {
        $step = min(max((int) $failedStreak, 1), self::FAILED_RETRY_MAX_STREAK_STEP);
        return (int) min(self::FAILED_RETRY_MAX_MINUTES, self::FAILED_RETRY_BASE_MINUTES * (1 << ($step - 1)));
    }

    /**
     * Expression SQL du délai (en minutes) avant de retenter le contenu d'une ligne `sync` en échec (S5) :
     * LEAST(plafond, base × 2^(min(max(streak, 1), 4) − 1)). Colonnes de `sync` seulement.
     *
     * @return string
     * @since 2.6.2
     */
    private function buildFailedBackoffDelayMinutesSql()
    {
        return "LEAST(" . (int) self::FAILED_RETRY_MAX_MINUTES . ", " . (int) self::FAILED_RETRY_BASE_MINUTES
            . " * (1 << (LEAST(GREATEST(COALESCE(sync.failed_streak, 0), 1), " . (int) self::FAILED_RETRY_MAX_STREAK_STEP . ") - 1)))";
    }

    /**
     * Fragment SQL « le CONTENU de cette ligne est en attente avant retentative » (S5) : dernier échec plus
     * récent que le délai croissant ET prix pas corrigé depuis (S5 c, restreint par ECH-1 : seul un PRIX modifié —
     * date_price ET tms postérieurs à l'échec, pour le produit ou, pour un parent, une déclinaison — lève le délai, et
     * jamais avant FAILED_RETRY_LIFT_FLOOR_MINUTES ; une vente, qui bouge `tms`, ne le lève plus). Indépendant du statut : un succès « stock
     * seul » après un échec de contenu laisse last_failed_at en place (seul un succès de contenu le remet à NULL).
     *
     * Toujours NON NULL (COALESCE) : il est utilisé sous NOT, et NOT NULL ne filtrerait jamais.
     *
     * @param bool $withChildren true pour la requête des produits parents (jointure `ch` présente)
     * @return string Fragment déjà entre parenthèses
     * @since 2.6.2
     */
    private function buildInFailureBackoffCondition($withChildren)
    {
        // ECH-1 (lot 4) : SEUL un PRIX modifié après l'échec lève le délai — même signal que le rang prix
        // (buildPriceModifiedSinceContentSyncCondition() : date_price ET tms postérieurs, horloge SQL) — et jamais avant
        // le plancher de FAILED_RETRY_LIFT_FLOOR_MINUTES. Une vente (tms bougé par un mouvement de stock) ne lève plus rien.
        $priceFixed = "(pm.max_price_date > sync.last_failed_at AND p.tms > sync.last_failed_at)";
        if ($withChildren) {
            $priceFixed .= " OR (ch.max_child_price_date > sync.last_failed_at AND ch.max_child_tms > sync.last_failed_at)";
        }
        $lifted = "sync.last_failed_at < DATE_SUB(NOW(), INTERVAL " . (int) self::FAILED_RETRY_LIFT_FLOOR_MINUTES . " MINUTE)"
            . " AND (" . $priceFixed . ")";

        return "COALESCE((sync.last_failed_at IS NOT NULL"
            . " AND sync.last_failed_at > DATE_SUB(NOW(), INTERVAL " . $this->buildFailedBackoffDelayMinutesSql() . " MINUTE)"
            . " AND NOT COALESCE(" . $lifted . ", 0)), 0)";
    }

    /**
     * Fragment SQL « ligne de mapping dont le CONTENU peut être comparé à last_content_sync » (R6) :
     *  - `success` ;
     *  - `skipped` avec un shopifyProductId valide (boutique sans synchro de stock : toute passe finit en
     *    `skipped`, y compris pour un produit déjà exporté), hors produits archivés par
     *    OffSaleProductsService (aucune synchro n'a lieu pour eux) ;
     *  - `pending` dont le verrou a plus de 5 minutes (cron tué en cours de synchro).
     * Jamais `failed` (rang propre, cf. R4) ni un verrou vivant.
     *
     * @return string Fragment déjà entre parenthèses (colonnes de `sync` seulement)
     * @since 2.6.2
     */
    private function buildContentComparableStatusCondition()
    {
        return "(sync.last_sync_status = 'success'"
            . " OR (sync.last_sync_status = 'skipped'"
            . " AND sync.shopifyProductId NOT IN ('', '0') AND LEFT(sync.shopifyProductId, 10) <> 'TEMP_LOCK_'"
            . " AND COALESCE(sync.offsale_action_status, '') <> 'archived')"
            . " OR (sync.last_sync_status = 'pending' AND sync.sync_lock IS NOT NULL"
            . " AND sync.sync_lock < DATE_SUB(NOW(), INTERVAL " . (int) self::STALE_LOCK_MINUTES . " MINUTE)))";
    }

    /**
     * Fragment SQL « produit modifié dans Dolibarr depuis la dernière synchro de CONTENU », au sens LARGE
     * (éligibilité) : `llx_product.tms` OU une ligne de prix plus récente que la référence.
     *
     * Hotfix 2.6.2. Référence : `sync.last_content_sync` — la MÊME colonne que
     * checkProductNeedsUpdate() (jamais `sync.tms`, qui est en ON UPDATE CURRENT_TIMESTAMP et que le
     * verrou 'pending' ramène à NOW()). NULL ne vaut « modifié » que pour une ligne dont le statut est
     * comparable (buildContentComparableStatusCondition()), jamais pour `failed` ni pour un verrou vivant
     * (boucle de la re-review du 27/09). Pour un parent, le MAX(tms) et le MAX(date_price) de ses
     * déclinaisons (table dérivée `ch`, cf. buildCandidatesSql()) comptent aussi. Une ligne dont le contenu est
     * en attente après un échec (buildInFailureBackoffCondition(), S5) n'est jamais « modifiée ».
     *
     * ⚠️ llx_product.tms bouge aussi à chaque MOUVEMENT DE STOCK (MouvementStock::_create() met à jour
     * pmp et stock : mesuré sur 18/23/24) : ce fragment seul ne doit donc PAS donner la priorité (cf.
     * buildPriceModifiedSinceContentSyncCondition()) ; ces produits passent par la part réservée « contenu
     * modifié » (buildContentOnlyModifiedCondition(), S1).
     *
     * ⚠️ Doit rester utilisable DANS un agrégat (MAX/MIN) sous ONLY_FULL_GROUP_BY : n'utilise que
     * des colonnes de `sync`, `p.tms`, `pm.max_price_date` et `ch.*`.
     *
     * @param bool $withChildren true pour la requête des produits parents (jointure `ch` présente)
     * @return string Fragment déjà entre parenthèses
     * @since 2.6.2
     */
    private function buildModifiedSinceContentSyncCondition($withChildren)
    {
        $modified = "sync.last_content_sync IS NULL OR p.tms > sync.last_content_sync"
            . " OR pm.max_price_date > sync.last_content_sync";
        if ($withChildren) {
            $modified .= " OR ch.max_child_tms > sync.last_content_sync OR ch.max_child_price_date > sync.last_content_sync";
        }

        return "(" . $this->buildContentComparableStatusCondition()
            . " AND NOT " . $this->buildInFailureBackoffCondition($withChildren)
            . " AND (" . $modified . "))";
    }

    /**
     * Fragment SQL « PRIX modifié depuis la dernière synchro de contenu » (R1, S2) : le signal FIABLE de
     * l'incident du 10/10 (94 déclinaisons dont le prix avait changé), qui donne seul le rang prioritaire.
     *
     * Source : `llx_product_price.date_price`. Product::updatePrice() insère une ligne via _log_price()
     * (product.class.php 18 :2342, 23 :2918, 24 :3011), y compris pour les prix des déclinaisons
     * (ProductCombination::updateProperties() → $child->updatePrice(), 24 :586/615), sauf en mode
     * multiprix quand le prix du niveau n'a pas changé (alors rien à propager). Un prix écrit en SQL
     * direct (import, script) n'y laisse pas de ligne : il reste vu par `p.tms` (part « contenu modifié »).
     *
     * S2 (fuseaux) : `date_price` est formatée par PHP (`$db->idate`), `last_content_sync` et `tms` par le
     * moteur SQL : un écart de fuseau PHP/SQL peut la faire paraître postérieure (ou antérieure) de plusieurs
     * heures. Le rang prioritaire exige donc AUSSI `p.tms > last_content_sync` (`ch.max_child_tms` pour un prix
     * de déclinaison) : `updatePrice()` bumpe `tms` à la même horloge que `NOW()`. Un prix « futur » sur un
     * produit dont `tms` n'a pas bougé ne prend plus le rang prioritaire ; un prix « passé » sur un produit
     * dont `tms` a bougé est attrapé par la part « contenu modifié ».
     *
     * `last_content_sync IS NULL` compte aussi (ligne backfillée « à renvoyer » par la migration).
     *
     * @param bool $withChildren true pour la requête des produits parents
     * @return string Fragment déjà entre parenthèses
     * @since 2.6.2
     */
    private function buildPriceModifiedSinceContentSyncCondition($withChildren)
    {
        $modified = "sync.last_content_sync IS NULL"
            . " OR (pm.max_price_date > sync.last_content_sync AND p.tms > sync.last_content_sync)";
        if ($withChildren) {
            $modified .= " OR (ch.max_child_price_date > sync.last_content_sync AND ch.max_child_tms > sync.last_content_sync)";
        }

        return "(" . $this->buildContentComparableStatusCondition()
            . " AND NOT " . $this->buildInFailureBackoffCondition($withChildren)
            . " AND (" . $modified . "))";
    }

    /**
     * Fragment SQL « contenu modifié HORS PRIX » (S1) : `llx_product.tms` du produit (ou `MAX(tms)` de ses
     * déclinaisons, pour un parent) postérieur à une dernière synchro de contenu CONNUE (NULL est du ressort du
     * rang prix : ligne backfillée). Libellé, description, photo, mouvement de stock (une vente bouge `tms`) :
     * aucun signal ne les distingue en SQL. Ces produits ne prennent pas le rang prioritaire (une vente ne passe
     * pas devant un prix) mais disposent d'une PART RÉSERVÉE du budget (ceil(L/3)), servie du contenu le plus
     * ancien au plus récent : délai borné de propagation d'une modification de libellé.
     *
     * @param bool $withChildren true pour la requête des produits parents
     * @return string Fragment déjà entre parenthèses
     * @since 2.6.2
     */
    private function buildContentOnlyModifiedCondition($withChildren)
    {
        $modified = "p.tms > sync.last_content_sync";
        if ($withChildren) {
            $modified .= " OR ch.max_child_tms > sync.last_content_sync";
        }

        return "(" . $this->buildContentComparableStatusCondition()
            . " AND NOT " . $this->buildInFailureBackoffCondition($withChildren)
            . " AND sync.last_content_sync IS NOT NULL AND (" . $modified . "))";
    }

    /**
     * Niveau de prix à surveiller pour « prix modifié » (S3) : en multiprix (PRODUIT_MULTIPRICES actif et niveau
     * synchronisé ≥ 1), SEUL le niveau synchronisé compte — un prix modifié sur un autre niveau ne change rien
     * côté Shopify. 0 = pas de filtre (toutes les lignes de prix). Même règle que prepareProductData().
     *
     * @return int 0 ou le niveau de prix synchronisé
     * @since 2.6.2
     */
    private function getSyncedPriceLevelForSelection()
    {
        if (!getDolGlobalInt('PRODUIT_MULTIPRICES')) {
            return 0;
        }
        $level = (isset($this->config) && is_object($this->config) && isset($this->config->sync_price_level))
            ? (int) $this->config->sync_price_level : 1;

        return ($level >= 1) ? $level : 0;
    }

    /**
     * Requête des candidats PRODUITS SIMPLES du cron d'export (ni déclinaison, ni parent).
     * Méthode pure : aucun accès à l'instance hors getters de configuration (plafond du compteur
     * d'emplacement, niveau de prix) — testée contre un vrai moteur SQL par
     * test/integration/CronExportCandidatesSelectionIntegrationTest.php.
     *
     * @param string $categoryInClause Clause `(1,2,3)` du périmètre catégorie (ProductScopeHelper)
     * @param int    $entity           Entité courante
     * @return string
     * @since 2.6.2
     */
    private function buildSimpleProductsCandidatesSql($categoryInClause, $entity)
    {
        return $this->buildCandidatesSql($categoryInClause, $entity, false);
    }

    /**
     * Requête des candidats PRODUITS PARENTS (à déclinaisons) du cron d'export. Cf.
     * buildSimpleProductsCandidatesSql().
     *
     * @param string $categoryInClause Clause `(1,2,3)` du périmètre catégorie (ProductScopeHelper)
     * @param int    $entity           Entité courante
     * @return string
     * @since 2.6.2
     */
    private function buildParentProductsCandidatesSql($categoryInClause, $entity)
    {
        return $this->buildCandidatesSql($categoryInClause, $entity, true);
    }

    /**
     * Part RÉSERVÉE « contenu modifié » (S1), produits simples : mêmes jointures et même éligibilité que la
     * requête principale, restreinte aux produits de rang 4 dont le seul signal est un `tms` postérieur à la
     * dernière synchro de contenu, du contenu synchronisé le plus ancien au plus récent.
     *
     * @param string $categoryInClause Clause `(1,2,3)` du périmètre catégorie
     * @param int    $entity           Entité courante
     * @return string
     * @since 2.6.2
     */
    private function buildContentModifiedSimpleProductsCandidatesSql($categoryInClause, $entity)
    {
        return $this->buildCandidatesSql($categoryInClause, $entity, false, true);
    }

    /**
     * Part RÉSERVÉE « contenu modifié » (S1), produits parents. Cf. buildContentModifiedSimpleProductsCandidatesSql().
     *
     * @param string $categoryInClause Clause `(1,2,3)` du périmètre catégorie
     * @param int    $entity           Entité courante
     * @return string
     * @since 2.6.2
     */
    private function buildContentModifiedParentProductsCandidatesSql($categoryInClause, $entity)
    {
        return $this->buildCandidatesSql($categoryInClause, $entity, true, true);
    }

    /**
     * Expression SQL du RANG d'un produit candidat (agrégats seulement) :
     * 0 images prioritaires · 1 jamais synchronisé · 2 PRIX modifié (R1) et non en échec · 3 `failed` retentable
     * · 4 tout le reste (stock seul, « tms seul », `failed` en attente avant retentative) ·
     * 5 jamais synchronisé ET hors vente alors que l'option « ne créer que les produits en vente » est active
     * (S6 : aucune ligne de mapping ne les fait sortir de la tête de file ; ils passent en DERNIER).
     *
     * @param bool $withChildren true pour la requête des produits parents
     * @return string
     * @since 2.6.2
     */
    private function buildCandidateRankExpression($withChildren)
    {
        $priceModified = $this->buildPriceModifiedSinceContentSyncCondition($withChildren);
        $inBackoff = $this->buildInFailureBackoffCondition($withChildren);
        $onlyActive = (isset($this->config) && is_object($this->config)
            && !empty($this->config->sync_products_only_active) && $this->config->sync_products_only_active == 1);
        $neverSyncedInactive = $onlyActive
            ? "WHEN MAX(sync.last_sync_status) IS NULL AND p.tosell = 0 THEN 5"
            : "";

        return "CASE
                    WHEN MAX(sync.images_priority_requeue) = 1 THEN 0
                    " . $neverSyncedInactive . "
                    WHEN MAX(sync.last_sync_status) IS NULL THEN 1
                    WHEN MAX(CASE WHEN sync.last_sync_status = 'failed' AND NOT " . $inBackoff . " THEN 1 ELSE 0 END) = 1 THEN 3
                    WHEN MAX(CASE WHEN " . $priceModified . " THEN 1 ELSE 0 END) = 1 THEN 2
                    ELSE 4
                END";
    }

    /**
     * Exclusion des enfants DÉLIÉS de la branche « produits simples » (hotfix 2.6.2, story
     * declinaisons-reliees-a-tort-et-enfants-delies, AC2).
     *
     * Un enfant dont la déclinaison a été supprimée dans Dolibarr garde sa ligne de mapping
     * (`fk_product_parent > 0`, `shopifyProductId` = produit Shopify de son ANCIEN parent) mais n'a plus
     * de `product_attribute_combination` : il entrait donc dans la requête des produits simples, et
     * syncProduct() l'aurait traité comme un produit simple mappé sur le produit Shopify du parent
     * (`productSet` à une seule variante, brouillon/archivage du produit entier du parent). Cette
     * clause l'écarte — l'absence de combinaison est déjà garantie par le NOT EXISTS pac3 voisin ;
     * la clause ne regarde donc que le mapping. Les parents ne sont jamais concernés (branche simples
     * seulement). Le constructeur partagé la fait aussi hériter à la part réservée « contenu ».
     * Filtre entité systématique ; pas de filtre fk_store : cette clause reste GLOBALE (décision mainteneur du
     * 12/10/2026, story 66-21 — un enfant délié dans UNE boutique n'est exporté dans aucune), alors que la
     * jointure `sync` de buildCandidatesSql() est, elle, bornée à la boutique courante.
     *
     * @param int $entity Entité courante
     * @return string Clause `AND NOT EXISTS (...)`
     * @since 2.6.2
     */
    private function buildUnlinkedChildExclusionClause($entity)
    {
        return "AND NOT EXISTS (
                    SELECT 1
                    FROM " . MAIN_DB_PREFIX . "doli2shop_products dm
                    WHERE dm.fk_product = p.rowid
                    AND dm.entity = " . (int) $entity . "
                    AND dm.fk_product_parent > 0
                )";
    }

    /**
     * Boutique courante pour borner le mapping (story 66-21). Lecture gardée : la propriété `shopifyApi` peut
     * être non initialisée (tests sans constructeur) → 0 = chemin historique mono-boutique, aucun filtre.
     *
     * @return int ShopifyApi::getStoreId() ou 0
     * @since 2.6.3
     */
    private function getMappingStoreId()
    {
        return (isset($this->shopifyApi) && is_object($this->shopifyApi)) ? (int) $this->shopifyApi->getStoreId() : 0;
    }

    /**
     * La boutique courante est-elle la boutique PAR DÉFAUT (story 66-21) ? Lecture gardée comme
     * getMappingStoreId(). Décision mainteneur 12/10 : la ligne legacy `fk_store = 0` appartient à la boutique
     * par défaut ; une boutique secondaire reste STRICTE sur `fk_store = X`.
     *
     * @return bool true seulement si getStoreId() > 0 ET ShopifyApi::isDefaultStore()
     * @since 2.6.3
     */
    private function isMappingDefaultStore()
    {
        return $this->getMappingStoreId() > 0 && $this->shopifyApi->isDefaultStore();
    }

    /**
     * La boutique courante est-elle une boutique SECONDAIRE (getStoreId() > 0 ET pas la boutique par défaut) ?
     *
     * @return bool
     * @since 2.6.3
     */
    private function isMappingSecondaryStore()
    {
        return $this->getMappingStoreId() > 0 && !$this->isMappingDefaultStore();
    }

    /**
     * Fragment de LECTURE du mapping. Boutique par défaut : « ligne X si elle existe, sinon ligne legacy 0 »
     * (les écrivains du cycle sont stricts sur fk_store = X : une ligne 0 n'est jamais mise à jour), à combiner
     * avec buildMappingStoreReadTail() pour les lectures mono-ligne. Boutique secondaire : STRICT
     * `fk_store = X`, jamais la ligne 0. `''` quand getStoreId() == 0.
     *
     * @return string `AND (fk_store = X OR fk_store = 0)` (défaut), `AND fk_store = X` (secondaire) ou ''
     * @since 2.6.3
     */
    private function buildMappingStoreReadScope()
    {
        $storeId = $this->getMappingStoreId();
        if ($storeId <= 0) {
            return "";
        }
        return $this->isMappingDefaultStore()
            ? " AND (fk_store = " . $storeId . " OR fk_store = 0)"
            : " AND fk_store = " . $storeId;
    }

    /**
     * Fin de requête des lectures mono-ligne : pour la boutique par défaut, la ligne X l'emporte sur la ligne 0.
     * '' pour une boutique secondaire (une seule ligne possible : clé unique incluant fk_store) et à
     * getStoreId() == 0.
     *
     * @return string
     * @since 2.6.3
     */
    private function buildMappingStoreReadTail()
    {
        return $this->isMappingDefaultStore() ? " ORDER BY fk_store DESC LIMIT 1" : "";
    }

    /**
     * Fragment STRICT : `AND fk_store = X`, jamais la ligne 0 ni celle d'une autre boutique. '' quand
     * getStoreId() == 0.
     *
     * @return string
     * @since 2.6.3
     */
    private function buildMappingStoreStrictScope()
    {
        $storeId = $this->getMappingStoreId();
        return $storeId > 0 ? " AND fk_store = " . $storeId : "";
    }

    /**
     * Fragment d'ÉCRITURE (DELETE / UPDATE) : la ligne RÉELLEMENT lue. Boutique secondaire : strict X.
     * Boutique par défaut : X si une ligne X correspond à `$mappingWhereSql`, sinon la ligne legacy 0 (jamais les
     * deux). Résolu en PHP par un SELECT préalable : une sous-requête sur la table modifiée est refusée par MySQL
     * (erreur 1093). '' quand getStoreId() == 0.
     *
     * @param string $mappingWhereSql Conditions (déjà échappées/castées) qui identifient le mapping visé, sans fk_store
     * @return string `AND fk_store = X` | `AND fk_store = 0` | ''
     * @since 2.6.3
     */
    private function resolveMappingStoreWriteScope($mappingWhereSql)
    {
        $storeId = $this->getMappingStoreId();
        if ($storeId <= 0) {
            return "";
        }
        if (!$this->isMappingDefaultStore()) {
            return $this->buildMappingStoreStrictScope();
        }
        $probe = SqlUtils::executeQuery(
            $this->db,
            "SELECT 1 FROM " . MAIN_DB_PREFIX . $this->table_element
            . " WHERE " . $mappingWhereSql . " AND fk_store = " . $storeId . " LIMIT 1",
            "probing store mapping row before write",
            false
        );
        if (!$probe) {
            $this->log("ImportProducts::resolveMappingStoreWriteScope - sonde du mapping en échec, repli sur fk_store = " . $storeId, LOG_WARNING);
            return $this->buildMappingStoreStrictScope();
        }
        $hasStoreRow = $this->db->num_rows($probe) > 0;
        $this->db->free($probe);
        return $hasStoreRow ? $this->buildMappingStoreStrictScope() : " AND fk_store = 0";
    }

    /**
     * SELECT du mapping d'une déclinaison dans mapVariantsToShopify() (paramètre `?` = id de la déclinaison).
     * Extrait en méthode pour être exécuté tel quel par les tests d'intégration (story 66-21).
     *
     * @return string
     * @since 2.6.3
     */
    private function buildVariantMappingSelectSql()
    {
        return "SELECT * FROM " . MAIN_DB_PREFIX . $this->table_element . "
                       WHERE fk_product = ? AND entity = " . (int)$this->entity
            . $this->buildMappingStoreReadScope() . $this->buildMappingStoreReadTail();
    }

    /**
     * SELECT du mapping d'une déclinaison dans prepareProductData() (paramètre `?` = id de la déclinaison).
     *
     * @return string
     * @since 2.6.3
     */
    private function buildPrepareProductVariantMappingSelectSql()
    {
        return $this->buildVariantMappingSelectSql();
    }

    /**
     * SELECT du shopifyVariantId d'un produit simple dans prepareProductData(). `entity` et la borne boutique
     * seulement si getStoreId() > 0 (chemin 0 = SQL historique).
     *
     * @param int $dolibarrProductId ID Dolibarr du produit simple
     * @return string
     * @since 2.6.3
     */
    private function buildSimpleProductVariantIdSelectSql($dolibarrProductId)
    {
        return "SELECT shopifyVariantId FROM " . MAIN_DB_PREFIX . $this->table_element . "
                        WHERE fk_product = " . (int)$dolibarrProductId
            . ($this->getMappingStoreId() > 0 ? " AND entity = " . (int)$this->entity : "")
            . $this->buildMappingStoreReadScope() . $this->buildMappingStoreReadTail();
    }

    /**
     * UPDATE des compteurs `variant_mismatch_*` de reportUnmatchedVariants() (5 `?` : les 3 valeurs — 2 compteurs et la note —
     * puis id produit et entité). Écrit la ligne réellement lue.
     *
     * @param int $parentProductId ID Dolibarr du produit parent/simple
     * @return string
     * @since 2.6.3
     */
    private function buildVariantMismatchUpdateSql($parentProductId)
    {
        return "UPDATE " . MAIN_DB_PREFIX . $this->table_element
            . " SET variant_mismatch_dol_count = ?, variant_mismatch_shopify_count = ?,"
            . " variant_mismatch_note = ?, variant_mismatch_tms = NOW()"
            . " WHERE fk_product = ? AND entity = ? AND fk_product_parent IS NULL"
            . $this->resolveMappingStoreWriteScope(
                "fk_product = " . (int)$parentProductId . " AND entity = " . (int)$this->entity . " AND fk_product_parent IS NULL"
            );
    }

    /**
     * SELECT du mapping produit + médias dans syncProductAllImages() (paramètre `?` = id du produit).
     *
     * @return string
     * @since 2.6.3
     */
    private function buildImagesProductMappingSelectSql()
    {
        // 2.6.3 : jamais la ligne provisoire d'un refus de rattachement (TEMP_LOCK_*) : ce n'est pas un produit Shopify.
        return "SELECT shopifyProductId, shopify_media_ids FROM " . MAIN_DB_PREFIX . $this->table_element . "
                    WHERE fk_product = ? AND entity = " . (int)$this->entity
            . " AND shopifyProductId NOT LIKE 'TEMP\\_LOCK\\_%'"
            . $this->buildMappingStoreReadScope() . $this->buildMappingStoreReadTail();
    }

    /**
     * SELECT en lot des mappings de déclinaisons dans syncProductAllImages(). Boutique par défaut : lignes triées
     * `fk_store DESC` (voir pickVariantIdsByStorePriority()).
     *
     * @param string $inClause Liste d'IDs entiers séparés par des virgules (déjà castés)
     * @return string
     * @since 2.6.3
     */
    private function buildImagesVariantBatchSelectSql($inClause)
    {
        return "SELECT fk_product, shopifyVariantId FROM " . MAIN_DB_PREFIX . $this->table_element . "
                            WHERE fk_product IN (" . $inClause . ") AND entity = " . (int)$this->entity
            . $this->buildMappingStoreReadScope()
            . ($this->isMappingDefaultStore() ? " ORDER BY fk_store DESC" : "");
    }

    /**
     * Réduit les lignes du lot à [fk_product => shopifyVariantId]. Boutique par défaut : lignes triées
     * `fk_store DESC`, la PREMIÈRE par produit (ligne X, sinon 0) l'emporte — `array_key_exists` et non `isset` : un
     * shopifyVariantId NULL sur la ligne X ne laisse pas passer la ligne 0. Autres cas : dernière ligne (historique).
     *
     * @param object[] $rows Lignes (fk_product, shopifyVariantId) dans l'ordre de la requête
     * @return array<int,mixed>
     * @since 2.6.3
     */
    private function pickVariantIdsByStorePriority(array $rows)
    {
        $pickFirst = $this->isMappingDefaultStore();
        $variantIds = array();
        foreach ($rows as $row) {
            if ($pickFirst && array_key_exists((int)$row->fk_product, $variantIds)) {
                continue;
            }
            $variantIds[(int)$row->fk_product] = $row->shopifyVariantId;
        }
        return $variantIds;
    }

    /**
     * DELETE du mapping orphelin par shopifyProductId (chemin TYPE MISMATCH de syncProduct()). Supprime la ligne
     * réellement lue de la boutique courante.
     *
     * @param string $shopifyProductId ID Shopify du produit supprimé
     * @return string
     * @since 2.6.3
     */
    private function buildTypeMismatchDeleteSql($shopifyProductId)
    {
        $cleanWhere = "shopifyProductId = '" . $this->db->escape($shopifyProductId) . "'"
            . " AND entity = " . (int)$this->entity;
        return "DELETE FROM " . MAIN_DB_PREFIX . "doli2shop_products"
            . " WHERE " . $cleanWhere . $this->resolveMappingStoreWriteScope($cleanWhere);
    }

    /**
     * DELETE des identifiants d'inventory item des produits Dolibarr dont le mapping pointe vers le produit Shopify supprimé
     * (chemin TYPE MISMATCH, cas 2). À exécuter AVANT `buildTypeMismatchDeleteSql()` : les produits visés sont lus dans les
     * lignes de mapping encore présentes (sous-requête sur une AUTRE table que celle modifiée : pas d'erreur MySQL 1093).
     *
     * Sélection des produits (sous-requête) : la portée du DELETE de mapping (`resolveMappingStoreWriteScope()`). Portée de
     * l'inventaire supprimé (jamais « toute l'entité », jamais une autre boutique) : `getMappingStoreId() <= 0` =
     * `fk_store = 0` (chemin historique) ; boutique par défaut = `fk_store IN (0, X)` (lignes historiques comprises) ;
     * boutique secondaire = `fk_store = X`.
     *
     * @param string $shopifyProductId ID Shopify du produit supprimé
     * @return string
     * @since 2.6.3
     */
    private function buildTypeMismatchInventoryDeleteSql($shopifyProductId)
    {
        $cleanWhere = "shopifyProductId = '" . $this->db->escape($shopifyProductId) . "'"
            . " AND entity = " . (int)$this->entity;
        $mappingScope = $this->resolveMappingStoreWriteScope($cleanWhere);
        $storeId = $this->getMappingStoreId();
        if ($storeId <= 0) {
            $inventoryScope = " AND fk_store = 0";
        } elseif ($this->isMappingDefaultStore()) {
            $inventoryScope = " AND fk_store IN (0, " . $storeId . ")";
        } else {
            $inventoryScope = " AND fk_store = " . $storeId;
        }
        return "DELETE FROM " . MAIN_DB_PREFIX . "doli2shop_inventory"
            . " WHERE entity = " . (int)$this->entity
            . " AND fk_product IN (SELECT fk_product FROM " . MAIN_DB_PREFIX . "doli2shop_products"
            . " WHERE " . $cleanWhere . $mappingScope . ")"
            . $inventoryScope;
    }

    /**
     * Construit la requête de sélection des candidats du cron (hotfix 2.6.2, C3) — UNE seule
     * construction pour les quatre requêtes (simples / parents × principale / part « contenu modifié »),
     * jamais des copies qui divergeraient.
     *
     * v2.3.0: Double cycle — contenu (24h) et stock (15min) indépendants (remplace le hack v2.2.2 à
     * fenêtre de 1 h). Hotfix 2.6.2 : le cycle « contenu » se lit désormais sur last_content_sync.
     *
     * Éligibilité (OU) : jamais synchronisé · MODIFIÉ depuis la dernière synchro de contenu (tms, prix ;
     * pas soumis au plafond `location_unresolved_streak`) · contenu de plus de 24 h (sur
     * last_content_sync) · stock à rattraper (buildStockCatchupEligibilityClause(), gaté par le plafond) ·
     * images à re-traiter en priorité. S5 : le CONTENU d'une ligne en attente après un échec
     * (buildInFailureBackoffCondition()) n'est plus éligible — ni « modifié », ni la règle des 24 h, ni la
     * branche « statut non success » du stock — mais le STOCK reste éligible à sa cadence normale (15 min) :
     * `(NOT backoff AND stockCatchup) OR cadence seule`. Un échec permanent ne reprend donc pas une place à
     * chaque cycle, sans geler son stock.
     *
     * Ordre — rangs (buildCandidateRankExpression()) : 0 images prioritaires · 1 jamais synchronisé · 2 PRIX
     * modifié (R1, S2) et non failed · 3 `failed` retentable · 4 tout le reste : stock seul ET « tms seul » (une
     * vente fait bouger llx_product.tms : elle ne doit pas passer devant une vraie modification de prix ;
     * checkProductNeedsUpdate() décide ensuite du renvoi) · 5 jamais synchronisé hors vente (S6). Un produit
     * modifié dont la synchro est `failed` retentable reste au rang 3 : sinon dix échecs permanents recréeraient
     * la famine. Dans le rang 2 : dernier contenu synchronisé le plus ancien d'abord (NULL en tête) ; dans le
     * rang 4 : dernier stock synchronisé le plus ancien d'abord (NULL en tête) — rotation équitable ; puis p.rowid.
     *
     * $contentLane (S1) : variante « part réservée » — mêmes WHERE/GROUP BY, restreinte (HAVING) aux produits de
     * rang 4 dont un `tms` est postérieur à la dernière synchro de contenu, triés par `MIN(last_content_sync)`
     * croissant. Ces produits restent AUSSI dans la requête principale (rotation du stock) : le traitement
     * déduplique par identifiant.
     *
     * Multi-boutiques (story 66-21) : quand getStoreId() > 0, la jointure `sync` est bornée à la boutique
     * courante dans le `ON`. Boutique par défaut : ligne X si elle existe, sinon ligne legacy `fk_store = 0`
     * (NOT EXISTS). Boutique secondaire : strict `fk_store = X`. Jamais la ligne d'une autre boutique.
     * getStoreId() == 0 : jointure par entité seulement (historique), qui peut ramener plusieurs lignes `sync`
     * par produit. Les agrégats ne masquent donc jamais la boutique la plus en retard (MAX pour « modifié »/« failed »,
     * MIN pour l'ancienneté). `failed` s'écrit `MAX(sync.last_sync_status = 'failed')` et NON
     * `MAX(sync.last_sync_status) = 'failed'` : le MAX d'une chaîne masquerait un `failed` derrière un
     * `success`.
     *
     * Valide sous ONLY_FULL_GROUP_BY sur MySQL ET MariaDB : le SELECT ne porte que ce que les boucles
     * lisent (rowid, ref, tosell), tous dans le GROUP BY ; toute colonne de `sync`, `pm`, `ch` ou p.tms des
     * ORDER BY est agrégée. (L'ancien `SELECT p.* ... GROUP BY p.rowid` n'était accepté que par MySQL,
     * via la dépendance fonctionnelle sur la clé primaire.)
     *
     * Filtre `p.entity` (Story 63-19) : `entity = 0` (« partagé entre entités ») est exclu, par symétrie
     * avec les écrans/AJAX de sélection de produits ; pas de filtre `p.tosell` (le garde-fou
     * anti-désarchivage de la Story 58-5 doit voir les produits déjà mappés hors vente).
     *
     * @param string $categoryInClause Clause `(1,2,3)` du périmètre catégorie
     * @param int    $entity           Entité courante
     * @param bool   $forParents       true = produits parents ; false = produits simples
     * @param bool   $contentLane      true = part réservée « contenu modifié » (S1)
     * @return string
     * @since 2.6.2
     */
    private function buildCandidatesSql($categoryInClause, $entity, $forParents, $contentLane = false)
    {
        $entity = (int) $entity;
        $prefix = MAIN_DB_PREFIX;

        $modified = $this->buildModifiedSinceContentSyncCondition($forParents);
        $priceModified = $this->buildPriceModifiedSinceContentSyncCondition($forParents);
        $contentOnly = $this->buildContentOnlyModifiedCondition($forParents);
        $inBackoff = $this->buildInFailureBackoffCondition($forParents);
        $stockCatchup = $this->buildStockCatchupEligibilityClause();
        $stockCadenceOnly = $this->buildStockCadenceClause();
        // 2.6.3 : ligne provisoire d'un refus de premier rattachement (ATTACH_REFUSED_PLACEHOLDER_ID, `failed`). Tant que son
        // délai croissant court, elle n'est sélectionnée par AUCUNE branche (la cadence du stock, last_stock_sync NULL, la
        // reprendrait sinon à chaque cycle : recherche + lecture Shopify + refus) ; le délai écoulé (ou un prix corrigé, même
        // signal que isContentRetryBlocked()), elle est de nouveau candidate. Les autres lignes ne sont pas concernées.
        $attachRefusedRow = "sync.shopifyProductId = '" . self::ATTACH_REFUSED_PLACEHOLDER_ID . "' AND sync.last_sync_status = 'failed'";
        $attachRefusedInBackoff = "(" . $attachRefusedRow . " AND " . $inBackoff . ")";
        $attachRefusedRetryable = "(" . $attachRefusedRow . " AND NOT " . $inBackoff . ")";
        $rank = $this->buildCandidateRankExpression($forParents);
        // NULL se range en tête d'un tri croissant : « le plus ancien d'abord, NULL en tête » est donc exprimé
        // par une date plancher explicite (epoch), et un groupe SANS ligne « modifiée » reçoit une date plafond
        // (pour qu'il passe APRÈS ceux qui en ont une, de façon déterministe, dans le rang failed).
        $epoch = "'1000-01-01 00:00:00'";
        $farFuture = "'9999-12-31 23:59:59'";

        // S3 : en multiprix, seul le niveau de prix synchronisé est surveillé.
        $priceLevel = $this->getSyncedPriceLevelForSelection();
        $priceWhere = ($priceLevel > 0) ? "WHERE price_level = " . $priceLevel : "";
        $childPriceOn = ($priceLevel > 0) ? " AND cpr.price_level = " . $priceLevel : "";

        // Dernier prix enregistré par produit, UNE fois (table dérivée), jamais une sous-requête par candidat.
        $priceJoin = "LEFT JOIN (
                    SELECT fk_product AS pid, MAX(date_price) AS max_price_date
                    FROM " . $prefix . "product_price
                    " . $priceWhere . "
                    GROUP BY fk_product
                ) pm ON pm.pid = p.rowid";

        if ($forParents) {
            // Déclinaisons PRÉ-AGRÉGÉES : MAX(tms) et MAX(date_price) par parent, une seule fois.
            $childJoin = "LEFT JOIN (
                    SELECT pac.fk_product_parent AS pid, MAX(c.tms) AS max_child_tms, MAX(cpr.date_price) AS max_child_price_date
                    FROM " . $prefix . "product_attribute_combination pac
                    INNER JOIN " . $prefix . "product c ON c.rowid = pac.fk_product_child
                    LEFT JOIN " . $prefix . "product_price cpr ON cpr.fk_product = c.rowid" . $childPriceOn . "
                    GROUP BY pac.fk_product_parent
                ) ch ON ch.pid = p.rowid";
            $typeFilter = "AND EXISTS (
                    SELECT 1
                    FROM " . $prefix . "product_attribute_combination pac2
                    WHERE pac2.fk_product_parent = p.rowid
                )";
        } else {
            $childJoin = "";
            $typeFilter = "AND NOT EXISTS (
                    SELECT 1
                    FROM " . $prefix . "product_attribute_combination pac2
                    WHERE pac2.fk_product_parent = p.rowid
                )
                AND NOT EXISTS (
                    SELECT 1
                    FROM " . $prefix . "product_attribute_combination pac3
                    WHERE pac3.fk_product_child = p.rowid
                )
                " . $this->buildUnlinkedChildExclusionClause($entity);
        }

        if ($contentLane) {
            $having = "HAVING (" . $rank . ") = 4 AND MAX(CASE WHEN " . $contentOnly . " THEN 1 ELSE 0 END) = 1";
            $orderBy = "ORDER BY
                COALESCE(MIN(CASE WHEN " . $contentOnly . " THEN sync.last_content_sync END), " . $farFuture . "),
                p.rowid";
        } else {
            $having = "";
            $orderBy = "ORDER BY
                " . $rank . ",
                COALESCE(MIN(CASE WHEN " . $priceModified . " THEN COALESCE(sync.last_content_sync, " . $epoch . ") END), " . $farFuture . "),
                MIN(COALESCE(sync.last_stock_sync, " . $epoch . ")),
                p.rowid";
        }

        $syncStoreId = $this->getMappingStoreId();
        // Boutique secondaire : strict. Boutique par défaut : ligne X sinon ligne legacy 0. getStoreId() == 0 : rien.
        $syncStoreScope = "";
        if ($syncStoreId > 0 && !$this->isMappingDefaultStore()) {
            $syncStoreScope = "
                AND sync.fk_store = " . $syncStoreId;
        } elseif ($syncStoreId > 0) {
            $syncStoreScope = "
                AND (sync.fk_store = " . $syncStoreId . "
                    OR (sync.fk_store = 0 AND NOT EXISTS (
                        SELECT 1 FROM " . $prefix . "doli2shop_products s2
                        WHERE s2.fk_product = sync.fk_product
                        AND s2.entity = sync.entity
                        AND s2.fk_store = " . $syncStoreId . "
                    )))";
        }

        return "SELECT p.rowid, p.ref, p.tosell
            FROM " . $prefix . "product p
            INNER JOIN " . $prefix . "categorie_product cp ON p.rowid = cp.fk_product
            LEFT JOIN " . $prefix . "doli2shop_products sync
                ON p.rowid = sync.fk_product
                AND sync.entity = " . $entity . $syncStoreScope . "
            " . $priceJoin . "
            " . $childJoin . "
            WHERE cp.fk_categorie IN " . $categoryInClause . "
            AND p.entity = " . $entity . "
            " . $typeFilter . "
            AND (sync.last_sync_status IS NULL
                OR " . $modified . "
                OR (NOT " . $inBackoff . " AND sync.last_content_sync < DATE_SUB(NOW(), INTERVAL 24 HOUR))
                OR (NOT " . $inBackoff . " AND " . $stockCatchup . ")
                OR " . $stockCadenceOnly . "
                OR sync.images_priority_requeue = 1
                OR " . $attachRefusedRetryable . ")
            AND NOT " . $attachRefusedInBackoff . "
            GROUP BY p.rowid, p.ref, p.tosell
            " . $having . "
            " . $orderBy;
    }

    /**
     * Répartition du budget d'UNE passe entre produits simples et produits parents (hotfix 2.6.2,
     * AC3/C4/R3/S4). Pure.
     *
     * Les parents se voient RÉSERVER jusqu'à la moitié du budget (`floor(L/2)`), plafonnée au nombre de
     * parents réellement candidats : avec peu de parents, les simples gardent le reste. Le reliquat non
     * consommé par les parents est repris par les simples (cf. runCandidatePasses()). Sans cette réserve,
     * la passe simples, exécutée en premier, consommait tout le budget dès qu'il y avait L produits
     * simples éligibles : aucun parent n'était jamais traité.
     *
     * Budget de 1 créneau (R3, S4) : `floor(1/2)` = 0 réserverait toujours les simples, donc affamerait les
     * parents (l'inverse de l'incident). Le créneau unique ALTERNE de façon déterministe selon la PARITÉ du
     * COMPTEUR de rotation persistant ($rotation, S4 : constante par entité/boutique, incrémentée à chaque cycle
     * où l'alternance sert — jamais l'heure, qui figerait l'alternance sur un cron de période paire) :
     * rotation impaire → le parent est servi d'abord (budget initial des simples = 0, repris au reliquat) ;
     * rotation paire → les simples d'abord, les parents n'ayant que le reliquat.
     *
     * @param int $budget     Budget produits de la passe
     * @param int $numParents Nombre de parents candidats (num_rows de la requête parents)
     * @param int $rotation   Compteur de rotation persistant (parité utilisée pour un budget de 1)
     * @return array{reserve:int, simple:int}
     * @since 2.6.2
     */
    private function computeCandidatePassBudgets($budget, $numParents, $rotation = 0)
    {
        $budget = max(0, (int) $budget);
        $numParents = max(0, (int) $numParents);

        if ($budget === 1) {
            $reserve = ($numParents > 0 && (((int) $rotation) % 2) === 1) ? 1 : 0;
        } else {
            $reserve = min((int) floor($budget / 2), $numParents);
        }

        return array('reserve' => $reserve, 'simple' => $budget - $reserve);
    }

    /**
     * Répartition du budget produits du CYCLE entre la part PRINCIPALE (rangs prioritaires puis stock, simples
     * et parents) et la part RÉSERVÉE « contenu modifié hors prix » (S1). Pure. ALGORITHME :
     *
     *  L = budget produits du cycle (products_per_cron_update) ; nMS / nMP = candidats des requêtes principales
     *  (simples / parents) ; nCS / nCP = candidats des requêtes « contenu modifié » (simples / parents) ;
     *  r = compteur de rotation persistant (S4).
     *
     *  1. L = 0 : rien.
     *  2. L = 1 : un seul créneau, trois familles en concurrence. La liste ordonnée des familles qui ONT des
     *     candidats est [S si nMS > 0, P si nMP > 0, CS si nCS > 0, CP si nCP > 0] ; le créneau va à la famille
     *     d'indice `r mod (nombre de familles)` (S : passe principale, simples ; P : principale, parents ;
     *     CS / CP : part « contenu modifié »). Aucune famille ne monopolise le créneau : chacune l'obtient une
     *     fois par tour. La rotation sert dès qu'il y a au moins deux familles.
     *  3. L ≥ 2 : part contenu = min(ceil(L / 3), nCS + nCP) (S1 ; jamais plus que ce qu'il y a à servir, le
     *     reste revient à la part principale) ; part principale = L − part contenu. Chaque part se subdivise
     *     ensuite simples / parents par computeCandidatePassBudgets() (R3 : réserve parents = min(floor(b / 2),
     *     nb parents) ; b = 1 → alternance sur la parité de r). La rotation sert si une part vaut 1 avec des
     *     candidats simples ET parents.
     *  4. Le reliquat non consommé (candidats ignorés, listes épuisées, échéance) est repris sur les curseurs
     *     par runCandidateLanes() (phase C), dans l'ordre principal simples, principal parents, contenu simples,
     *     contenu parents : la réserve est un PLANCHER pour le contenu modifié (ceil(L/3)) et pour les parents
     *     (floor(L/2) de la part principale), jamais un plafond.
     *
     * Cohabitation avec l'échéance (R5/S7) : voir runCandidateLanes() — la part principale n'a que les 2/3 du
     * temps restant tant que la part contenu a des candidats ; l'échéance elle-même est celle de la boutique
     * (début du cron + 240 × (i+1)/n, S7).
     *
     * @param int $budget             L
     * @param int $numMainSimple      nMS
     * @param int $numMainParents     nMP
     * @param int $numContentSimple   nCS
     * @param int $numContentParents  nCP
     * @param int $rotation           r
     * @return array{main:int, content:int, mainRotation:int, contentRotation:int, rotationUsed:bool}
     * @since 2.6.2
     */
    private function computeLaneBudgets($budget, $numMainSimple, $numMainParents, $numContentSimple, $numContentParents, $rotation = 0)
    {
        $budget = max(0, (int) $budget);
        $numMainSimple = max(0, (int) $numMainSimple);
        $numMainParents = max(0, (int) $numMainParents);
        $numContentSimple = max(0, (int) $numContentSimple);
        $numContentParents = max(0, (int) $numContentParents);
        $rotation = max(0, (int) $rotation);

        $lanes = array('main' => 0, 'content' => 0, 'mainRotation' => $rotation, 'contentRotation' => $rotation, 'rotationUsed' => false);
        if ($budget === 0) {
            return $lanes;
        }

        if ($budget === 1) {
            $families = array();
            if ($numMainSimple > 0) {
                $families[] = 'S';
            }
            if ($numMainParents > 0) {
                $families[] = 'P';
            }
            if ($numContentSimple > 0) {
                $families[] = 'CS';
            }
            if ($numContentParents > 0) {
                $families[] = 'CP';
            }
            if (empty($families)) {
                $lanes['main'] = 1;
                return $lanes;
            }
            $owner = $families[$rotation % count($families)];
            $lanes['rotationUsed'] = count($families) > 1;
            if ($owner === 'S' || $owner === 'P') {
                $lanes['main'] = 1;
                $lanes['mainRotation'] = ($owner === 'P') ? 1 : 0;
            } else {
                $lanes['content'] = 1;
                $lanes['contentRotation'] = ($owner === 'CP') ? 1 : 0;
            }
            return $lanes;
        }

        $contentShare = min((int) ceil($budget / self::CONTENT_RESERVE_DIVISOR), $numContentSimple + $numContentParents);
        $lanes['content'] = $contentShare;
        $lanes['main'] = $budget - $contentShare;
        $lanes['rotationUsed'] = ($lanes['main'] === 1 && $numMainSimple > 0 && $numMainParents > 0)
            || ($lanes['content'] === 1 && $numContentSimple > 0 && $numContentParents > 0);

        return $lanes;
    }

    /**
     * Nom de la constante module qui porte le compteur de rotation des passes (S4) : une par entité (la valeur
     * est écrite pour `$this->entity`) ET par boutique (sinon deux boutiques à budget de 1 se partageraient un
     * compteur et chacune retomberait toujours sur la même famille).
     * Le nom suffixé est nom déclaré dans doli2shopStoreScopedConstantNames() : toute modification de la base se fait aux deux endroits (garde StoreScopedConstantsRegistryGuardTest).
     *
     * @return string
     * @since 2.6.2
     */
    private function getCronPassRotationConstName()
    {
        $storeId = (isset($this->shopifyApi) && is_object($this->shopifyApi)) ? (int) $this->shopifyApi->getStoreId() : 0;
        return 'DOLI2SHOP_CRON_PASS_ROTATION' . ($storeId > 0 ? '_' . $storeId : '');
    }

    /**
     * Lit un compteur de rotation persistant (constante module de l'entité). Lecture SQL directe : `$conf->global`
     * ne porte que l'entité de la requête et n'est pas rafraîchi entre deux boutiques d'un même passage. Jamais
     * bloquant : 0 si la lecture échoue.
     *
     * @param object $db       Base
     * @param string $constName Nom de la constante
     * @param int    $entity   Entité
     * @return int
     * @since 2.6.2
     */
    public static function readRotationCounter($db, $constName, $entity)
    {
        try {
            $resql = $db->query("SELECT value FROM " . MAIN_DB_PREFIX . "const WHERE name = '" . $db->escape($constName) . "' AND entity = " . (int) $entity);
            if ($resql) {
                $row = $db->fetch_object($resql);
                if (is_object($row) && isset($row->value) && is_numeric($row->value)) {
                    return max(0, (int) $row->value);
                }
            }
        } catch (\Throwable $e) {
            // Jamais bloquant : la rotation repart de 0.
        }
        return 0;
    }

    /**
     * Écrit un compteur de rotation persistant (dolibarr_set_const, entité donnée). Jamais bloquant.
     *
     * @param object $db        Base
     * @param string $constName Nom de la constante
     * @param int    $value     Valeur (ramenée dans [0, 1 000 000[)
     * @param int    $entity    Entité
     * @return void
     * @since 2.6.2
     */
    public static function writeRotationCounter($db, $constName, $value, $entity)
    {
        try {
            if (function_exists('dolibarr_set_const')) {
                dolibarr_set_const($db, $constName, (string) (((int) $value) % 1000000), 'chaine', 0, '', (int) $entity);
            }
        } catch (\Throwable $e) {
            // Jamais bloquant : au pire la rotation rejoue la même famille un cycle de plus.
        }
    }

    /**
     * Enchaîne les passes de synchronisation d'UNE part (principale ou « contenu modifié ») du cron (hotfix
     * 2.6.2, AC3/C4) :
     *  (1) les deux curseurs sont DÉJÀ ouverts (num_rows connus) ;
     *  (2) réserve des parents = min(floor(b/2), nombre de parents candidats) (b = 1 : alternance, R3/S4) ;
     *  (3) passe produits simples jusqu'à `b - réserve` ;
     *  (4) passe produits parents avec TOUT le budget restant ;
     *  (5) reliquat non consommé par les parents : reprise du MÊME curseur de produits simples.
     * Les deux passes s'arrêtent au budget temps ($deadline). R5 : tant qu'il reste des candidats parents,
     * la passe simples s'arrête à 50 % du temps RESTANT (les parents gardent l'autre moitié) ; la reprise du
     * reliquat, elle, va jusqu'à l'échéance.
     *
     * @param mixed    $resultSimple     Curseur des candidats simples
     * @param int      $numSimple        Nombre de lignes du curseur simples
     * @param mixed    $resultParents    Curseur des candidats parents
     * @param int      $numParents       Nombre de lignes du curseur parents
     * @param int      $cronBudget       Budget produits de la part (b)
     * @param float    $deadline         Échéance absolue (instant de l'horloge active, cf. nowForBudget())
     * @param callable $simpleProcessor  Traitement d'un candidat simple (cf. processCandidates())
     * @param callable $parentProcessor  Traitement d'un candidat parent
     * @param int      $rotation         Compteur de rotation (parité) pour b = 1 (R3/S4)
     * @param string   $laneLabel        Libellé de la part, pour le journal
     * @return array Entrées ['product' => ..., 'variants' => ...] des produits comptés dans le budget
     * @since 2.6.2
     */
    private function runCandidatePasses($resultSimple, $numSimple, $resultParents, $numParents, $cronBudget, $deadline, $simpleProcessor, $parentProcessor, $rotation = 0, $laneLabel = '')
    {
        $cronBudget = max(0, (int) $cronBudget);
        $budgets = $this->computeCandidatePassBudgets($cronBudget, $numParents, $rotation);
        $suffix = ($laneLabel !== '') ? " [" . $laneLabel . "]" : "";
        $this->log("Budgets des passes" . $suffix . " - réserve produits à déclinaisons: " . $budgets['reserve']
            . ", budget initial des simples: " . $budgets['simple'], LOG_INFO);

        $processedProducts = array();

        $simpleDeadline = $deadline;
        if ((int) $numParents > 0) {
            $now = $this->nowForBudget();
            $simpleDeadline = $now + max(0.0, ($deadline - $now) / 2);
        }
        $simplePass = $this->processCandidates($resultSimple, $budgets['simple'], $numSimple, $simpleProcessor, $simpleDeadline);
        foreach ($simplePass['entries'] as $entry) {
            $processedProducts[] = $entry;
        }
        $this->logCandidatePass('simples' . $suffix, $numSimple, $simplePass, $budgets['simple']);

        $parentBudget = $cronBudget - count($processedProducts);
        $parentPass = $this->processCandidates($resultParents, $parentBudget, $numParents, $parentProcessor, $deadline);
        foreach ($parentPass['entries'] as $entry) {
            $processedProducts[] = $entry;
        }
        $this->logCandidatePass('parents' . $suffix, $numParents, $parentPass, $parentBudget);

        if (in_array($simplePass['stopReason'], array('budget', 'time'), true)
            && count($processedProducts) < $cronBudget && $this->nowForBudget() < $deadline) {
            $resumeBudget = $cronBudget - count($processedProducts);
            $resumeRemaining = $numSimple - $simplePass['examined'];
            $simpleResume = $this->processCandidates($resultSimple, $resumeBudget, $resumeRemaining, $simpleProcessor, $deadline);
            foreach ($simpleResume['entries'] as $entry) {
                $processedProducts[] = $entry;
            }
            $this->logCandidatePass('simples (reprise du reliquat)' . $suffix, $resumeRemaining, $simpleResume, $resumeBudget);
        }

        return $processedProducts;
    }

    /**
     * Exécute le cycle complet de sélection (S1) sur QUATRE curseurs — principal simples / parents et part
     * « contenu modifié » simples / parents — avec les budgets de computeLaneBudgets() :
     *  phase A : part principale (budget L − part contenu), avec les 2/3 du temps restant tant que la part
     *            contenu a de quoi consommer sa réserve (la part contenu ne doit pas être affamée par le temps) ;
     *  phase B : part « contenu modifié » (budget = part contenu), jusqu'à l'échéance ;
     *  phase C : reliquat éventuel repris sur les quatre curseurs (cf. computeLaneBudgets(), point 4).
     * Un produit n'est traité qu'UNE fois par cycle : le même identifiant peut figurer dans la requête
     * principale (rotation du stock) ET dans la part contenu ; la seconde apparition est ignorée sans consommer
     * de budget (outcome 'duplicate').
     *
     * @param array    $cursors        Curseurs ['MS' => ..., 'MP' => ..., 'CS' => ..., 'CP' => ...]
     * @param array    $counts         Nombre de lignes de chaque curseur (mêmes clés)
     * @param int      $cronBudget     L
     * @param float    $deadline       Échéance absolue (instant de l'horloge active, cf. nowForBudget()) de CETTE boutique
     * @param callable $simpleProcessor Traitement d'un candidat simple
     * @param callable $parentProcessor Traitement d'un candidat parent
     * @param array    $laneBudgets    Retour de computeLaneBudgets()
     * @return array Entrées ['product' => ..., 'variants' => ...] des produits comptés dans le budget
     * @since 2.6.2
     */
    private function runCandidateLanes(array $cursors, array $counts, $cronBudget, $deadline, $simpleProcessor, $parentProcessor, array $laneBudgets)
    {
        $cronBudget = max(0, (int) $cronBudget);
        $seen = array();
        $examined = array('MS' => 0, 'MP' => 0, 'CS' => 0, 'CP' => 0);
        $wrap = function ($name, $processor) use (&$seen, &$examined) {
            return function ($productData) use ($name, $processor, &$seen, &$examined) {
                $examined[$name]++;
                $key = (($name === 'MS' || $name === 'CS') ? 's' : 'p') . (int) $productData->rowid;
                if (isset($seen[$key])) {
                    return array('outcome' => 'duplicate', 'entry' => null);
                }
                $seen[$key] = true;
                return $processor($productData);
            };
        };

        $this->log("Budgets du cycle - part principale: " . $laneBudgets['main'] . ", part réservée aux modifications de contenu hors prix: "
            . $laneBudgets['content'] . " (rotation " . ($laneBudgets['rotationUsed'] ? 'utilisée' : 'inutilisée') . ")", LOG_INFO);

        $processed = array();

        // Phase A — part principale. Les 2/3 du temps restant seulement si la part contenu doit aussi servir.
        $mainDeadline = $deadline;
        if ($laneBudgets['content'] > 0) {
            $now = $this->nowForBudget();
            $mainDeadline = $now + max(0.0, ($deadline - $now) * (self::CONTENT_RESERVE_DIVISOR - 1) / self::CONTENT_RESERVE_DIVISOR);
        }
        foreach ($this->runCandidatePasses(
            $cursors['MS'], $counts['MS'], $cursors['MP'], $counts['MP'], $laneBudgets['main'], $mainDeadline,
            $wrap('MS', $simpleProcessor), $wrap('MP', $parentProcessor), $laneBudgets['mainRotation'], 'principale'
        ) as $entry) {
            $processed[] = $entry;
        }

        // Phase B — part réservée « contenu modifié ».
        if ($laneBudgets['content'] > 0) {
            foreach ($this->runCandidatePasses(
                $cursors['CS'], $counts['CS'], $cursors['CP'], $counts['CP'], $laneBudgets['content'], $deadline,
                $wrap('CS', $simpleProcessor), $wrap('CP', $parentProcessor), $laneBudgets['contentRotation'], 'contenu modifié'
            ) as $entry) {
                $processed[] = $entry;
            }
        }

        // Phase C — reliquat repris sur les quatre curseurs (ordre : principal simples/parents, contenu simples/parents).
        $order = array('MS' => $simpleProcessor, 'MP' => $parentProcessor, 'CS' => $simpleProcessor, 'CP' => $parentProcessor);
        foreach ($order as $name => $processor) {
            $left = $cronBudget - count($processed);
            if ($left <= 0 || $this->nowForBudget() >= $deadline) {
                break;
            }
            $remaining = $counts[$name] - $examined[$name];
            if ($remaining <= 0) {
                continue;
            }
            $resume = $this->processCandidates($cursors[$name], $left, $remaining, $wrap($name, $processor), $deadline);
            foreach ($resume['entries'] as $entry) {
                $processed[] = $entry;
            }
            $this->logCandidatePass('reprise du reliquat [' . $name . ']', $remaining, $resume, $left);
        }

        return $processed;
    }

    /**
     * Parcourt un curseur de candidats, REPRENABLE (chaque appel continue où le précédent s'est
     * arrêté), jusqu'au budget de produits, au budget temps ou à la fin de la liste (hotfix 2.6.2).
     *
     * Le budget est vérifié AVANT de lire la ligne suivante : un candidat n'est jamais lu puis perdu à
     * l'arrêt, ce qui rend la reprise sans trou. Seuls les produits réellement synchronisés (contenu ou
     * stock seul) comptent dans le budget ; 'skipped' (aucun appel API) et les échecs n'en consomment pas.
     *
     * @param mixed    $result        Curseur SQL de la passe
     * @param int      $budget        Nombre max de produits COMPTÉS pour CET appel
     * @param int      $remainingRows Lignes restantes dans le curseur (distingue « budget » de « fin »)
     * @param callable $processOne    function (object $productData): array{outcome:string, entry:?array}
     *                                outcome ∈ content | stock | skipped | failed | fetch_failed
     * @param float    $deadline      Échéance absolue (instant de l'horloge active, cf. nowForBudget()) du budget temps
     * @return array{entries:array, examined:int, outcomes:array, stopReason:string}
     *         stopReason ∈ budget | time | end
     * @since 2.6.2
     */
    private function processCandidates($result, $budget, $remainingRows, $processOne, $deadline)
    {
        $entries = array();
        $examined = 0;
        $outcomes = array('content' => 0, 'stock' => 0, 'skipped' => 0, 'failed' => 0, 'fetch_failed' => 0);
        $stopReason = 'end';

        while (true) {
            if (count($entries) >= $budget) {
                $stopReason = ($remainingRows - $examined) > 0 ? 'budget' : 'end';
                break;
            }
            if ($this->nowForBudget() >= $deadline) {
                $stopReason = ($remainingRows - $examined) > 0 ? 'time' : 'end';
                break;
            }
            $productData = $this->db->fetch_object($result);
            if (!$productData) {
                $stopReason = 'end';
                break;
            }
            $examined++;

            $processed = $processOne($productData);
            $outcome = isset($processed['outcome']) ? $processed['outcome'] : 'failed';
            if (!isset($outcomes[$outcome])) {
                $outcomes[$outcome] = 0;
            }
            $outcomes[$outcome]++;
            if (!empty($processed['entry'])) {
                $entries[] = $processed['entry'];
            }
        }

        return array('entries' => $entries, 'examined' => $examined, 'outcomes' => $outcomes, 'stopReason' => $stopReason);
    }

    /**
     * Journal exact d'une passe de sélection (hotfix 2.6.2, AC5) : total RÉEL des candidats de la
     * passe, nombre examiné, ventilation du résultat (contenu envoyé / stock seul / ignorés / échecs),
     * et RAISON d'arrêt. Remplace les anciens messages dont le « candidats trouvés » s'arrêtait au
     * premier candidat refusé et dont le total des parents était calculé en négatif.
     *
     * @param string $label           Libellé de la passe
     * @param int    $totalCandidates Lignes du curseur au début de la passe
     * @param array  $pass            Retour de processCandidates()
     * @param int    $budget          Budget produits de la passe
     * @return void
     * @since 2.6.2
     */
    private function logCandidatePass($label, $totalCandidates, array $pass, $budget)
    {
        $reasons = array(
            'budget' => "budget produits atteint (" . (int) $budget . ")",
            'time' => "budget temps atteint (" . self::CRON_TIME_BUDGET_SECONDS . " s)",
            'end' => "fin de liste",
        );
        $reason = isset($reasons[$pass['stopReason']]) ? $reasons[$pass['stopReason']] : $pass['stopReason'];

        $this->log("Fin traitement produits " . $label . " - " . (int) $totalCandidates . " candidats au total, "
            . (int) $pass['examined'] . " examinés, " . count($pass['entries']) . " comptés dans le budget"
            . " (contenu: " . $pass['outcomes']['content'] . ", stock seul: " . $pass['outcomes']['stock'] . ")"
            . ", ignorés: " . $pass['outcomes']['skipped'] . ", échecs: " . ($pass['outcomes']['failed'] + $pass['outcomes']['fetch_failed'])
            . " - arrêt: " . $reason, LOG_INFO);
    }

    /**
     * Traite UN candidat produit simple du cron : charge le produit Dolibarr, le synchronise, nettoie
     * le mapping si Shopify dit que le produit n'existe plus. Corps de l'ancienne boucle de
     * importProducts(), inchangé, extrait pour processCandidates().
     *
     * @param object $productData Ligne de la requête de candidats (rowid, ref, tosell)
     * @return array{outcome:string, entry:?array}
     * @since 2.6.2
     */
    // Hotfix 2.6.2 : visibilité élargie (private -> protected) pour les tests (sous-classe qui substitue ce point d'appel).
    protected function processSimpleCandidate($productData)
    {
        $this->log("Processing simple product: " . $productData->ref . " (ID: " . $productData->rowid . ", tosell: " . $productData->tosell . ")", LOG_DEBUG);

        // Toujours utiliser l'objet Product officiel
        $product = new Product($this->db);
        $fetchResult = $product->fetch($productData->rowid);

        if ($fetchResult <= 0) {
            $this->log("Failed to fetch product ID: " . $productData->rowid, LOG_ERR);
            return array('outcome' => 'fetch_failed', 'entry' => null);
        }

        $this->log("Product fetched successfully - ID: " . $product->id . ", status: " . $product->status, LOG_DEBUG);

        try {
            $syncResult = $this->syncProduct($product);
            return $this->classifyCandidateSyncResult($syncResult, $product, array());
        } catch (Exception $e) {
            // 2.6.3 : l'ancien auto-nettoyage d'ici était MORT (syncProduct() attrape tout et ne lève jamais) ; il vit
            // désormais dans syncProduct() et syncVariantStocksOnly() (cleanupGoneShopifyProductMapping()).
            $this->log("Error syncing simple product " . $product->ref . ": " . $e->getMessage(), LOG_ERR);
            // Continue with next product instead of failing entire import
            return array('outcome' => 'failed', 'entry' => null);
        }
    }

    /**
     * Traite UN candidat produit parent (à déclinaisons) du cron. Cf. processSimpleCandidate().
     *
     * @param object $productData Ligne de la requête de candidats (rowid, ref, tosell)
     * @return array{outcome:string, entry:?array}
     * @since 2.6.2
     */
    // Hotfix 2.6.2 : visibilité élargie (private -> protected) pour les tests (sous-classe qui substitue ce point d'appel).
    protected function processParentCandidate($productData)
    {
        $this->log("Processing parent product: " . $productData->ref . " (ID: " . $productData->rowid . ", tosell: " . $productData->tosell . ")", LOG_DEBUG);

        // Toujours utiliser l'objet Product officiel
        $product = new Product($this->db);
        $fetchResult = $product->fetch($productData->rowid);

        if ($fetchResult <= 0) {
            $this->log("Failed to fetch parent product ID: " . $productData->rowid, LOG_ERR);
            return array('outcome' => 'fetch_failed', 'entry' => null);
        }

        $this->log("Parent product fetched successfully - ID: " . $product->id . ", status: " . $product->status, LOG_DEBUG);

        try {
            // Use factorized method to get variants
            $variants = $this->getProductVariants($product->id);

            $syncResult = $this->syncProduct($product, $variants, '');
            return $this->classifyCandidateSyncResult($syncResult, $product, $variants);
        } catch (Exception $e) {
            // 2.6.3 : auto-nettoyage mort retiré (voir processSimpleCandidate()) — il vit dans syncProduct().
            $this->log("Error syncing parent product " . $product->ref . ": " . $e->getMessage(), LOG_ERR);
            // Continue with next product instead of failing entire import
            return array('outcome' => 'failed', 'entry' => null);
        }
    }

    /**
     * Traduit le retour de syncProduct() pour processCandidates() : `true` (contenu synchronisé) et
     * 'stock_synced' (stock seul) COMPTENT dans le budget CRON ; 'skipped' (aucun appel API) n'y compte
     * pas ; `false` (échec, verrou tenu par un autre, produit déjà traité dans la session) non plus.
     *
     * @param mixed  $syncResult Retour de syncProduct()
     * @param object $product    Produit Dolibarr
     * @param array  $variants   Déclinaisons (vide pour un produit simple)
     * @return array{outcome:string, entry:?array}
     * @since 2.6.2
     */
    private function classifyCandidateSyncResult($syncResult, $product, array $variants)
    {
        if ($syncResult === true || $syncResult === 'stock_synced') {
            return array(
                'outcome' => ($syncResult === true) ? 'content' : 'stock',
                'entry' => array('product' => $product, 'variants' => $variants),
            );
        }
        if ($syncResult === 'skipped') {
            return array('outcome' => 'skipped', 'entry' => null);
        }

        return array('outcome' => 'failed', 'entry' => null);
    }

    /**
     * Story stock-article-non-active-emplacement-reselection-perpetuelle : persiste ou
     * réinitialise le compteur de cycles CONSÉCUTIFS où au moins un article de ce produit a été
     * écarté pour référence de stock non résolue (`dropUnresolvedInventoryReferences()`).
     *
     * ⚠️ Porté EXCLUSIVEMENT par la ligne du produit PARENT/SIMPLE (`fk_product = $parentProductId`,
     * TOUJOURS `$dolProduct->id`, jamais l'id d'une déclinaison individuellement écartée) — c'est
     * cette ligne, et uniquement elle, qui gouverne `sync.last_stock_sync` dans la clause de
     * sélection SQL du cron (cf. buildStockCatchupEligibilityClause(), Validate 27/09/2026,
     * réserve #1). Poser ce compteur sur la ligne d'une déclinaison ne changerait rien à la
     * re-sélection perpétuelle du produit entier.
     *
     * Invariant multi-boutiques (CLAUDE.dolibarr.md §14, même motif que clearOffsaleActionStatus()
     * et les stamps last_stock_sync voisins de syncVariantStocksOnly()) : filtre `fk_store`
     * conditionnel — appliqué seulement si la boutique courante en a un (`> 0`), aucun filtre en
     * mono-boutique/chemin historique (`fk_store == 0`), et jamais d'écrasement d'un `fk_store > 0`
     * par 0.
     *
     * Résolution (Validate 27/09/2026, réserve #3) : dès que ce lot n'a PLUS d'article écarté
     * (incident transitoire réglé, ou activation Shopify faite entre-temps), le compteur est remis
     * à 0 et le produit retrouve la cadence normale — le plafond ne doit JAMAIS devenir un blocage
     * permanent.
     *
     * Re-review 27/09/2026 (LOW) : lecture-modification-écriture (SELECT puis UPDATE), PAS une
     * écriture atomique (`SET location_unresolved_streak = LEAST(location_unresolved_streak + 1,
     * cap)`) — choix délibéré, pas un oubli. Une écriture purement atomique perdrait la valeur
     * `$currentStreak` AVANT incrément, nécessaire pour détecter le franchissement EXACT du
     * plafond (`$currentStreak < $cap` ligne plus bas) qui déclenche l'alerte one-shot : la
     * récupérer nécessiterait soit une variable de session MySQL dans l'UPDATE (fragile, ordre
     * d'évaluation non garanti selon la version du moteur), soit un `SELECT ... FOR UPDATE`
     * verrouillant. Cette lecture-modification-écriture reste SÛRE sans verrou explicite parce que
     * `syncProduct()` (l'appelant, en amont de `syncVariantStocksOnly()`) acquiert déjà un verrou
     * PAR PRODUIT via la colonne `sync_lock` de cette même table AVANT tout appel à cette méthode
     * (`isSyncLocked()` ~ligne 2040, posé par `manageProductMapping(..., 'pending', ...)` juste
     * après, cf. ~ligne 1368-1380) : un second process qui tenterait de synchroniser CE MÊME
     * produit pendant que ce SELECT/UPDATE est en cours serait rejeté par ce verrou AVANT même
     * d'atteindre `syncVariantStocksOnly()`. Aucune autre méthode n'écrit
     * `location_unresolved_streak` (grep vérifié) : pas de concurrence possible sur la même ligne.
     *
     * @param  int  $parentProductId ID Dolibarr du produit PARENT ou SIMPLE (jamais une déclinaison)
     * @param  bool $anyItemDropped  true si au moins un article du lot a été écarté ce cycle
     * @param  int  $fkStore         ShopifyApi::getStoreId() courant (0 = chemin historique mono-boutique)
     * @return void
     * @since  2.6.0
     */
    private function updateLocationUnresolvedStreak($parentProductId, $anyItemDropped, $fkStore)
    {
        $parentProductId = (int) $parentProductId;
        $fkStore = (int) $fkStore;

        $sqlSelect = "SELECT location_unresolved_streak FROM " . MAIN_DB_PREFIX . $this->table_element
            . " WHERE fk_product = ? AND entity = ?";
        $paramsSelect = [$parentProductId, (int) $this->entity];
        if ($fkStore > 0) {
            $sqlSelect .= " AND fk_store = ?";
            $paramsSelect[] = $fkStore;
        }

        $currentStreak = 0;
        $result = SqlUtils::executeQuery($this->db, $sqlSelect, "reading location_unresolved_streak for product " . $parentProductId, false, $paramsSelect);
        if ($result) {
            $obj = $this->db->fetch_object($result);
            if ($obj !== null && isset($obj->location_unresolved_streak)) {
                $currentStreak = (int) $obj->location_unresolved_streak;
            }
            $this->db->free($result);
        }

        if (!$anyItemDropped) {
            // Résolution : retour à la cadence normale, jamais un blocage permanent (réserve #3).
            if ($currentStreak !== 0) {
                $sqlReset = "UPDATE " . MAIN_DB_PREFIX . $this->table_element
                    . " SET location_unresolved_streak = 0 WHERE fk_product = ? AND entity = ?";
                $paramsReset = [$parentProductId, (int) $this->entity];
                if ($fkStore > 0) {
                    $sqlReset .= " AND fk_store = ?";
                    $paramsReset[] = $fkStore;
                }
                $resetResult = SqlUtils::executeQuery($this->db, $sqlReset, "resetting location_unresolved_streak for product " . $parentProductId, false, $paramsReset);
                // Re-review 27/09/2026 (LOW) : la ligne parent peut ne plus exister pour CE
                // fk_store (produit supprimé entre-temps, ou fk_store désaligné) — ce n'est jamais
                // bloquant (comportement inchangé), mais ça restait jusqu'ici totalement
                // silencieux. LOG_DEBUG uniquement : ni WARNING (pas une anomalie en soi), ni
                // bruit en production (niveau DEBUG seulement).
                if ($resetResult && (int) $this->db->affected_rows($resetResult) === 0) {
                    $this->log("updateLocationUnresolvedStreak - reset : 0 ligne affectee pour le produit "
                        . $parentProductId . " (fk_store=" . $fkStore . ") - ligne parent absente pour ce fk_store ?", LOG_DEBUG);
                }
            }
            return;
        }

        $cap = $this->getLocationUnresolvedStreakCap();
        // Fige la valeur affichée au plafond une fois atteint (pas de croissance indéfinie).
        $newStreak = min($currentStreak + 1, $cap);

        $sqlUpdate = "UPDATE " . MAIN_DB_PREFIX . $this->table_element
            . " SET location_unresolved_streak = ? WHERE fk_product = ? AND entity = ?";
        $paramsUpdate = [$newStreak, $parentProductId, (int) $this->entity];
        if ($fkStore > 0) {
            $sqlUpdate .= " AND fk_store = ?";
            $paramsUpdate[] = $fkStore;
        }
        $updateResult = SqlUtils::executeQuery($this->db, $sqlUpdate, "updating location_unresolved_streak for product " . $parentProductId, false, $paramsUpdate);
        // Re-review 27/09/2026 (LOW) : même raison que pour le reset ci-dessus — 0 ligne affectée
        // (ligne parent absente pour ce fk_store) ne doit jamais rester totalement silencieux.
        if ($updateResult && (int) $this->db->affected_rows($updateResult) === 0) {
            $this->log("updateLocationUnresolvedStreak - increment : 0 ligne affectee pour le produit "
                . $parentProductId . " (fk_store=" . $fkStore . ") - ligne parent absente pour ce fk_store ?", LOG_DEBUG);
        }

        if ($newStreak >= $cap) {
            $this->stockLocationCappedCount++;
            if ($currentStreak < $cap) {
                // Franchissement du plafond CE cycle : alerte one-shot, jamais répétée les
                // cycles suivants (story : "LOG_WARNING actionnable une seule fois au passage du
                // plafond, pas à chaque cycle").
                $this->log("Produit ID " . $parentProductId . " : plafond de " . $cap
                    . " cycle(s) consecutif(s) atteint pour une reference de stock non resolue "
                    . "(article probablement jamais active a l'emplacement Shopify configure pour "
                    . "cette boutique) - action manuelle requise cote Shopify (Locations de la fiche "
                    . "produit) ; ce produit ne sera plus retente qu'a intervalle elargi ("
                    . $this->getLocationUnresolvedRetryHours() . "h) jusqu'a resolution.", LOG_WARNING);
            }
        }
    }

    /**
     * FIX v2.2.0: Synchronise UNIQUEMENT les stocks des variantes quand le produit est skippé
     *
     * Quand checkProductNeedsUpdate() retourne false (contenu produit inchangé),
     * les stocks doivent quand même être envoyés à Shopify car ils changent indépendamment.
     *
     * @param object $dolProduct Dolibarr parent product
     * @param string $shopifyProductId Shopify product ID
     * @param array $variants Dolibarr product variants
     * @return bool True si au moins un stock a été envoyé
     * @since 2.2.0
     */
    // Hotfix 2.6.2 : visibilité élargie (private -> protected) pour les tests (sous-classe qui substitue ce point d'appel).
    protected function syncVariantStocksOnly($dolProduct, $shopifyProductId, $variants = [])
    {
        // Hotfix 2.6.2 (review lot 4, MEDIUM-1) : remis à false à l'entrée, posé à true seulement juste avant l'appel
        // d'envoi à Shopify — « rien à envoyer » (retour false) n'est alors pas confondu avec « envoi tenté puis échoué ».
        $this->lastStockSyncAttempted = false;
        try {
            // Validation shopify_location_id AVANT tout traitement
            if (empty($this->config->shopify_location_id)) {
                $this->log("syncVariantStocksOnly - shopify_location_id not configured, cannot sync stocks for " . $dolProduct->ref, LOG_ERR);
                return false;
            }

            // Récupérer les variantes Shopify pour avoir les inventoryItemId
            $shopifyVariants = $this->shopifyApi->getProductVariants($shopifyProductId);
            if (empty($shopifyVariants)) {
                $this->log("syncVariantStocksOnly - No Shopify variants found for " . $dolProduct->ref . " (shopifyProductId=" . $shopifyProductId . ")", LOG_WARNING);
                // 2.6.3 : liste vide = produit disparu OU Shopify injoignable (getProductVariants() ne distingue pas).
                // La sonde tranche ; nettoyage seulement sur 'gone', sinon WARNING ci-dessus conservé et rien n'est touché.
                $this->cleanupGoneShopifyProductMapping($dolProduct->id, $shopifyProductId, 'syncVariantStocksOnly');
                return false;
            }

            $inventoryQuantities = [];
            $locationId = 'gid://shopify/Location/' . $this->config->shopify_location_id;

            // Construire un index SKU → variante Shopify
            // AC4 (story variante-sans-correspondance-sku-ignoree-en-silence) : un seul test de
            // SKU, SkuVariantMatcher::normalizeSku() — null et '' toujours "pas de SKU".
            $shopifyBySku = [];
            foreach ($shopifyVariants as $sv) {
                $svSku = SkuVariantMatcher::normalizeSku(isset($sv->sku) ? $sv->sku : null);
                if ($svSku !== null) {
                    $shopifyBySku[$svSku] = $sv;
                }
            }

            // Produits à vérifier : parent (si produit simple) + variantes enfants
            $productsToCheck = [];
            if (empty($variants)) {
                $productsToCheck[] = $dolProduct;
            } else {
                foreach ($variants as $v) {
                    $varProduct = new Product($this->db);
                    if ($varProduct->fetch($v->id ?? $v->rowid ?? 0) > 0) {
                        $productsToCheck[] = $varProduct;
                    }
                }
            }

            $matchCount = 0;
            // Story 67-11 : un article de KIT écarté (composition invalide) — drapeau DISTINCT de $anyItemDropped (qui est remis à
            // false puis réécrit plus bas : une valeur posée ici serait écrasée) ; combiné à la seule condition du stamp du parent.
            $kitItemSkipped = false;
            $skippedKitMessages = [];
            $untrackedSkipped = 0; // 2.6.8 : variantes écartées faute de suivi du stock chez Shopify
            foreach ($productsToCheck as $prod) {
                if (!isset($shopifyBySku[$prod->ref])) {
                    $this->log("syncVariantStocksOnly - No Shopify variant match for SKU: " . $prod->ref, LOG_WARNING);
                    continue;
                }
                $sv = $shopifyBySku[$prod->ref];
                // getProductVariants() retourne inventoryItemId (flat), productSet retourne inventoryItem->id (nested)
                $invItemId = !empty($sv->inventoryItemId) ? $sv->inventoryItemId : (!empty($sv->inventoryItem->id) ? $sv->inventoryItem->id : null);
                if (empty($invItemId)) {
                    $this->log("syncVariantStocksOnly - No inventoryItemId for SKU: " . $prod->ref, LOG_WARNING);
                    continue;
                }

                // 2.6.8 : suivi du stock désactivé chez Shopify (tracked === false explicite) : variante écartée AVANT toute lecture ou
                // calcul de stock (un kit non suivi à composition invalide ne doit pas être marqué en échec), sans échec ni marque d'erreur.
                // Valeur absente (null) = comportement inchangé. Forme plate seule : $shopifyVariants vient de getProductVariants(), qui
                // normalise toujours `tracked` à plat (la forme imbriquée n'existe que dans la réponse de productSet).
                if (isset($sv->tracked) && $sv->tracked === false) {
                    $this->log("syncVariantStocksOnly - " . $prod->ref . " : suivi du stock désactivé chez Shopify, quantité non envoyée (ce n'est pas un échec)", LOG_INFO);
                    $untrackedSkipped++;
                    continue;
                }

                // Charger le stock
                if (method_exists($prod, 'load_stock')) {
                    $prod->load_stock('warehouseopen,warehouseinternal');
                }
                // Story 67-11 : même valeur que le déclencheur (KitStockResolver). Kit à composition invalide : l'article n'est PAS
                // envoyé (jamais 0), sans stamp, retenté au cycle suivant ; drapeau DISTINCT de $anyItemDropped.
                $kitFailure = null;
                $stock = $this->resolveProductStockForPush($prod, $kitFailure);
                if ($stock === null) {
                    $kitItemSkipped = true;
                    $skippedKitMessages[] = $kitFailure['message'];
                    $this->handleInvalidKitStock($prod, $kitFailure, true, isset($dolProduct->id) ? (int) $dolProduct->id : 0);
                    continue;
                }

                $inventoryItemId = str_replace('gid://shopify/InventoryItem/', '', $invItemId);
                // Hotfix 2.5.7 (RÈGLE UNIQUE, Validate 26/09/2026) : ne JAMAIS poser
                // `current_shopify_quantity` depuis `ProductVariant.inventoryQuantity` — ce champ
                // est un TOTAL toutes localisations Shopify confondues, alors que le chemin delta
                // (`inventoryAdjustQuantities`) compare `changeFromQuantity` à `available` À LA
                // LOCALISATION VISÉE. Sur une boutique à plusieurs emplacements, les deux
                // divergent : Shopify refuse alors la mutation ("no longer matches the persisted
                // quantity"). La SEULE source de cette clé est désormais la lecture par
                // localisation ci-dessous (fillInventoryReferenceQuantities()).
                //
                // 'dol_product_id' (review 3 couches 26/09/2026, CRITICAL) : permet, après le
                // filtrage ci-dessous, de ne stamper `last_stock_sync` QUE pour les produits dont
                // l'article a réellement été envoyé — jamais pour un article écarté.
                $inventoryQuantities[] = [
                    'inventory_item_id' => 'gid://shopify/InventoryItem/' . $inventoryItemId,
                    'location_id' => $locationId,
                    'available_adjustment' => $stock,
                    'sku' => $prod->ref,
                    'dol_product_id' => (int) $prod->id
                ];
                $matchCount++;
            }

            // Hotfix 2.5.7 (review 3 couches 26/09/2026, CRITICAL) : mémorise si le filtrage a
            // ÉCARTÉ au moins un article de ce lot — condition la mise à jour de la ligne de
            // bookkeeping du PRODUIT PARENT lui-même (fk_product = dolProduct->id) plus bas :
            // cette ligne est celle qui gouverne l'éligibilité de TOUT le produit (parent +
            // variantes) au prochain cycle dans les requêtes SQL de sélection de importProducts()
            // (clause `sync.last_stock_sync`). La rafraîchir alors qu'un article a été écarté
            // repousserait le réexamen du produit ENTIER de 15 minutes, alors que l'article écarté
            // doit être retenté dès le cycle suivant.
            $anyItemDropped = false;
            $locationStreakTrackingApplicable = false;
            if (!empty($inventoryQuantities)) {
                $locationStreakTrackingApplicable = true;
                $countBeforeDrop = count($inventoryQuantities);

                // Hotfix 2.5.7 : résout current_shopify_quantity (available) et
                // on_hand_shopify_quantity (on_hand) EN LES LISANT À LA LOCALISATION VISÉE — même
                // méthode privée déjà utilisée et testée par updateVariantInventory() (2.5.5).
                $this->fillInventoryReferenceQuantities($inventoryQuantities);

                // Hotfix 2.5.7 : tout article dont NI current_shopify_quantity NI
                // on_hand_shopify_quantity n'a pu être lu à cette localisation N'EST PAS envoyé ce
                // cycle-ci (ni en delta avec une référence fausse, ni en repli avec une référence
                // non résolue à 0 fabriqué) — journalisé, compté, retenté au cycle suivant.
                $inventoryQuantities = $this->dropUnresolvedInventoryReferences($inventoryQuantities, 'syncVariantStocksOnly');

                $anyItemDropped = (count($inventoryQuantities) < $countBeforeDrop);
            }

            // Story stock-article-non-active-emplacement-reselection-perpetuelle : persiste ou
            // réinitialise le compteur de persistance sur la ligne PARENT/SIMPLE, AVANT de savoir
            // si ce lot a pu être envoyé (couvre aussi bien le cas "mixte" ci-dessous que le cas
            // "tout écarté", qui retourne plus bas SANS jamais entrer dans le bloc d'envoi).
            // `$locationStreakTrackingApplicable` exclut le cas "aucune correspondance SKU du
            // tout" (matchCount == 0 plus bas) — une classe de défaut différente (déjà couverte
            // par $unmatchedVariantsCount), pas une référence de stock non résolue.
            if ($locationStreakTrackingApplicable) {
                $fkStoreForStreak = (int) $this->shopifyApi->getStoreId();
                $this->updateLocationUnresolvedStreak((int) $dolProduct->id, $anyItemDropped, $fkStoreForStreak);
            }

            if (!empty($inventoryQuantities)) {
                $this->log("syncVariantStocksOnly - Sending " . count($inventoryQuantities) . " stock updates for skipped product " . $dolProduct->ref, LOG_INFO);
                $this->lastStockSyncAttempted = true;
                $stockResult = $this->updateInventoryQuantities($inventoryQuantities);

                if (!$stockResult) {
                    $this->log("syncVariantStocksOnly - updateInventoryQuantities FAILED for " . $dolProduct->ref, LOG_ERR);
                    return false;
                }

                // v2.3.0 (Epic 32) : ce chemin pousse UNIQUEMENT le stock — il ne doit PAS
                // toucher `tms` (réservé au cycle de sync CONTENU). Sinon chaque rattrapage stock
                // repousserait la fenêtre 24h et la re-sync contenu périodique ne se déclencherait
                // jamais pour les produits à fort mouvement. Seul `last_stock_sync` est mis à jour.

                // Hotfix 2.5.7 (review 3 couches 26/09/2026, CRITICAL) : AVANT, ce UPDATE de masse
                // (`WHERE fk_product_parent = ?`) stampait TOUTES les variantes de ce produit dès
                // qu'au moins UN article avait survécu au filtrage — y compris les variantes dont
                // l'article avait été ÉCARTÉ (référence non résolue). Elles n'auraient alors plus
                // jamais été retentées avant l'expiration normale des 15 minutes. Désormais, seuls
                // les produits Dolibarr dont l'article a réellement été envoyé (via `dol_product_id`,
                // collecté à la construction du lot ci-dessus) sont stampés.
                //
                // Hotfix 2.5.7 (re-review 27/09/2026, CRITICAL) : invariant multi-boutiques
                // (CLAUDE.dolibarr.md §14, même motif que clearOffsaleActionStatus()) — filtrer par
                // `fk_store` dès que la boutique courante en a un (> 0), sans AUCUN filtre en
                // mono-boutique (fk_store == 0, chemin historique) pour ne pas faire disparaître les
                // lignes backfillées.
                $fkStore = (int) $this->shopifyApi->getStoreId();

                $syncedProductIds = array_values(array_unique(array_filter(array_map(
                    static function ($iq) {
                        return (int) ($iq['dol_product_id'] ?? 0);
                    },
                    $inventoryQuantities
                ))));

                if (!empty($syncedProductIds)) {
                    $placeholders = implode(',', array_fill(0, count($syncedProductIds), '?'));
                    $sqlUpdateStockVariants = "UPDATE " . MAIN_DB_PREFIX . $this->table_element
                        . " SET last_stock_sync = NOW() WHERE fk_product IN (" . $placeholders . ") AND entity = ?";
                    $paramsStockVariants = array_merge($syncedProductIds, [(int) $this->entity]);
                    if ($fkStore > 0) {
                        $sqlUpdateStockVariants .= " AND fk_store = ?";
                        $paramsStockVariants[] = $fkStore;
                    }
                    SqlUtils::executeQuery(
                        $this->db,
                        $sqlUpdateStockVariants,
                        "updating synced products last_stock_sync after stock sync",
                        true,
                        $paramsStockVariants
                    );
                }

                // Hotfix 2.5.7 (review 3 couches 26/09/2026, CRITICAL) : la ligne de bookkeeping du
                // PARENT lui-même (fk_product = dolProduct->id) — qui gouverne l'éligibilité de
                // TOUT le produit au prochain cycle, cf. commentaire plus haut — n'est rafraîchie
                // QUE si aucun article de ce lot n'a été écarté. Sinon, elle reste stale : le
                // produit entier (parent + variante écartée) sera reconsidéré dès le cycle suivant.
                //
                // Hotfix 2.5.7 (re-review 27/09/2026, LOW) : produit SIMPLE (sans variante) — son
                // propre id est déjà dans $syncedProductIds (déjà stampé par l'UPDATE IN(...)
                // ci-dessus) : ne pas le stamper une seconde fois avec un UPDATE identique.
                if (!$anyItemDropped && !$kitItemSkipped && !in_array((int) $dolProduct->id, $syncedProductIds, true)) {
                    $sqlUpdateStockSelf = "UPDATE " . MAIN_DB_PREFIX . $this->table_element
                        . " SET last_stock_sync = NOW() WHERE fk_product = ? AND entity = ?";
                    $paramsStockSelf = [(int)$dolProduct->id, (int)$this->entity];
                    if ($fkStore > 0) {
                        $sqlUpdateStockSelf .= " AND fk_store = ?";
                        $paramsStockSelf[] = $fkStore;
                    }
                    SqlUtils::executeQuery($this->db, $sqlUpdateStockSelf, "updating product last_stock_sync after stock sync", true, $paramsStockSelf);
                } elseif ($anyItemDropped || $kitItemSkipped) {
                    $this->log("syncVariantStocksOnly - La ligne bookkeeping du produit parent ID " . (int)$dolProduct->id
                        . " n'est PAS rafraichie (au moins un article de ce lot a ete ecarte) - le produit entier sera reconsidere au prochain cycle", LOG_INFO);
                }

                $this->log("ImportProducts::syncVariantStocksOnly - last_stock_sync updated for " . count($syncedProductIds) . " synced product(s) (parent ID " . (int)$dolProduct->id . ")", LOG_DEBUG);

                return true;
            }

            // Hotfix 2.5.7 (review 3 couches 26/09/2026, LOW) : distinguer « rien n'a matché du
            // tout » (aucune correspondance SKU/inventoryItemId) de « des articles ont matché mais
            // ont tous été écartés ce cycle-ci » (référence de stock non résolue) — les deux
            // produisaient auparavant le même message, masquant la cause réelle.
            if ($kitItemSkipped && $matchCount === 0) {
                // Story 67-11 : le kit invalide est le SEUL article : rien n'est envoyé (aucun envoi tenté), la cause est nommée.
                $this->log("syncVariantStocksOnly - Aucun envoi pour " . $dolProduct->ref
                    . " : kit(s) a composition invalide ecarte(s) ce cycle-ci - " . implode(' | ', $skippedKitMessages), LOG_INFO);
            } elseif ($matchCount > 0) {
                $this->log("syncVariantStocksOnly - Aucun envoi pour " . $dolProduct->ref
                    . " : les " . $matchCount . " article(s) apparie(s) ont tous ete ecartes ce cycle-ci"
                    . " (reference de stock non resolue a la localisation visee - voir warnings ci-dessus)"
                    . " (" . count($productsToCheck) . " checked)", LOG_WARNING);
            } elseif ($untrackedSkipped > 0) {
                // 2.6.8 : toutes les variantes appariées sont non suivies chez Shopify : rien à envoyer, ce n'est ni un échec ni une absence de correspondance.
                $this->log("syncVariantStocksOnly - Aucun envoi pour " . $dolProduct->ref
                    . " : " . $untrackedSkipped . " variante(s) non suivie(s) chez Shopify ecartee(s) (" . count($productsToCheck) . " checked)", LOG_INFO);
            } else {
                $this->log("syncVariantStocksOnly - No stock updates to send for " . $dolProduct->ref
                    . " (" . count($productsToCheck) . " checked, 0 matched - aucune correspondance SKU/inventoryItemId)", LOG_WARNING);
            }
            return false;

        } catch (Exception $e) {
            $this->log("syncVariantStocksOnly - Error for " . $dolProduct->ref . ": " . $e->getMessage(), LOG_WARNING);
            // Non-bloquant : ne pas faire échouer le CRON pour une erreur de stock
            return false;
        }
    }

    /**
     * Synchronize product between Dolibarr and Shopify
     *
     * @param object $dolProduct Dolibarr product object
     * @param array $variants Dolibarr product variants (optional)
     * @param string $tags Product tags (optional)
     * @param bool $isManualSync True if manual synchronization, false for automatic
     * @return bool True if sync was successful
     */
    private function syncProduct($dolProduct, $variants = [], $tags = '', $isManualSync = false)
    {
        global $conf;

        // On travaille uniquement avec des objets Product
        $productId = $dolProduct->id;

        // Check if product was already processed in current session
        // Story 66-21 : clé par boutique — un produit traité pour A dans ce process reste à traiter pour B.
        $sessionKey = $this->getMappingStoreId() . ':' . $productId;
        if (isset(self::$sessionProcessedProducts[$sessionKey])) {
            $this->log("Product sync skipped - already processed in current session: " . $dolProduct->ref, LOG_WARNING);
            // Release lock but preserve existing status (don't overwrite successful sync)
            $this->manageProductMapping($productId, null, null, null, null, null, true, false);
            return false;
        }

        // Check if product sync is already locked to prevent duplication
        if ($this->isSyncLocked($productId)) {
            $this->log("Product sync skipped - already locked: " . $dolProduct->ref, LOG_WARNING);
            // No lock to release here as it's held by another process
            return false;
        }

        // Hotfix 2.6.2 (R7) : l'instant de DÉBUT de synchro est capturé ICI, avant le verrou et avant toute
        // lecture/envoi, côté SQL (même horloge et même fuseau que llx_product.tms), et c'est lui — pas le
        // NOW() de fin de synchro — qui sera écrit comme last_content_sync. Une modification Dolibarr
        // survenue PENDANT la synchro (qui dure de quelques secondes à plusieurs minutes avec les images)
        // porte alors un tms postérieur à la référence : elle est revue au cycle suivant au lieu d'être
        // absorbée par un NOW() de fin.
        $syncStartedAt = $this->readDatabaseNow();

        // S5 (d) : un verrou `pending` PÉRIMÉ (cron tué en cours de synchro) est une synchro interrompue = un échec.
        // Enregistré AVANT que le nouveau verrou ne l'écrase, sinon la ligne serait retentée à chaque cycle sans jamais
        // entrer dans le délai croissant (elle ne passe jamais par `failed`).
        $this->recordInterruptedSyncAsFailure($productId);

        // Set sync lock to prevent concurrent synchronizations by setting status to pending
        if (!$this->manageProductMapping($productId, null, null, null, 'pending', null, false)) {
            $this->log("Failed to set sync lock for product: " . $dolProduct->ref, LOG_ERR);
            // Mark as failed since we couldn't even start the sync
            $this->manageProductMapping($productId, null, null, null, 'failed', 'Failed to acquire sync lock', false);
            return false;
        }

        // Mark product as processed in current session
        self::$sessionProcessedProducts[$sessionKey] = time();

        // R7 : instant lu par manageProductMapping() pour tout succès de CONTENU de cette synchro
        // (parent, déclinaisons, cascade). Remis à null dans le `finally` de ce try.
        $this->contentSyncInstant = $syncStartedAt;

        // 2.6.3 : ID Shopify d'un mapping VALIDE que productSet() a refusé avec « Product does not exist » (jamais un
        // ID trouvé par SKU ni TEMP_LOCK) ; confirmé par sonde puis nettoyé dans le catch ci-dessous. Initialisé AVANT le try.
        $mappedShopifyProductIdSuspectedGone = null;
        $this->pendingGoneProductCleanup = null;
        // 2.6.3 : posé par refuseAttachment() (refus de premier rattachement) ; lu dans le catch ci-dessous.
        $this->firstAttachRefused = false;

        $this->db->begin();

        try {

            // Log détaillé pour faciliter le débogage
            $this->log("========== DÉBUT SYNCHRONISATION PRODUIT ==========", LOG_INFO);
            $this->log("Produit: " . $dolProduct->ref . " (ID: " . $productId . ")", LOG_INFO);

            // Log execution context for debugging Issue #39
            if (defined('CRON_MODE') && CRON_MODE === true) {
                $executionMode = 'AUTOMATIC (cron)';
            } elseif (defined('CRON_MODE') && CRON_MODE === false) {
                $executionMode = 'MANUAL (cron executed via web interface)';
            } else {
                $executionMode = 'MANUAL (web interface)';
            }
            $this->log("Mode d'exécution: " . $executionMode, LOG_INFO);

            $this->log("Options de synchronisation:", LOG_INFO);
            $this->log("- Prix: " . ($this->config->sync_product_prices ? "Activé (niveau " . $this->config->sync_price_level . ")" : "Désactivé"), LOG_INFO);
            $this->log("- Descriptions: " . ($this->config->sync_product_descriptions ? "Activé" : "Désactivé"), LOG_INFO);
            $this->log("- Images: " . ($this->config->sync_product_images ? "Activé" : "Désactivé"), LOG_INFO);
            $this->log("- Stocks: " . ($this->config->sync_product_stocks ? "Activé" . ($this->config->use_virtual_stock ? " (Stock virtuel)" : " (Stock réel)") : "Désactivé"), LOG_INFO);
            $this->log("- Attributs: " . ($this->config->sync_product_attributes ? "Activé" : "Désactivé"), LOG_INFO);
            // FIX #149: Correction affichage log - !isset() || == 1 affiche toujours CONTINUE
            $this->log("- Politique d'inventaire: " . ((!empty($this->config->inventory_policy_continue_selling) && $this->config->inventory_policy_continue_selling == 1) ? "CONTINUE (vendre même en rupture)" : "DENY (arrêter si rupture)"), LOG_INFO);
            $this->log("- Shopify Location ID: " . ($this->config->shopify_location_id ?? 'NON CONFIGURÉ'), LOG_INFO);

            // Analyser les options de synchronisation activées
            $syncOptions = $this->getSyncOptions();

            // Check if the product exists in our mapping table
            // Hotfix 2.6.2 (R8) : last_content_sync ET llx_product.tms sont lus en epoch PAR LE MOTEUR, dans la
            // même requête (même session SQL, même fuseau) — plus de strtotime() PHP sur une chaîne datetime,
            // faux dès que le fuseau de PHP diffère de celui de MySQL.
            $sql = $this->buildProductMappingSelectSql();
            $result = SqlUtils::executeQuery($this->db, $sql, "checking product mapping", true, [(int)$productId]);
            $shopifyProductId = null;
            $isUpdate = false;
            // 2.6.3 (rattachement-par-sku-sans-garde-variantes) : vrai SEULEMENT si le produit Shopify vient d'être retrouvé
            // par recherche (SKU / handle / titre) ET sera mis à jour. Jamais pour un mapping valide, ni pour un produit qui va
            // être créé (TYPE MISMATCH : $existingProduct reste non nul dans le cas 2, d'où ce drapeau dédié).
            $attachedBySearch = false;
            $attachedMatchType = null;

            // Check if product exists in our mapping with valid Shopify ID
            $foundValidMapping = false;
            if ($result && $this->db->num_rows($result) > 0) {
                $savedProduct = $this->db->fetch_object($result);
                $shopifyProductId = $savedProduct->shopifyProductId;

                // Hotfix 2.6.2 (AC2) : un enfant DÉLIÉ (mapping avec parent, plus de combinaison) ne doit JAMAIS
                // atteindre prepareProductData()/productSet() : son shopifyProductId est celui de son ANCIEN
                // parent, un productSet « produit simple » y remplacerait toutes les variantes du parent par
                // une seule et le passerait en brouillon. Garde universel (cron, synchro manuelle, AJAX, stock
                // seul) : verrou libéré, ligne conservée (shopifyVariantId utile au rapprochement des commandes
                // passées), aucun appel Shopify.
                if ($this->isUnlinkedChildMapping($productId, $savedProduct)) {
                    $this->db->rollback();
                    $this->handleUnlinkedChild($dolProduct, $savedProduct);
                    $this->manageProductMapping($productId, null, null, null, 'skipped', null, true, false, false);
                    return 'skipped';
                }

                // Check if this is a valid Shopify ID (not a temporary lock)
                if (strpos($shopifyProductId, 'TEMP_LOCK_') !== 0) {
                    $foundValidMapping = true;
                    $isUpdate = true;

                    // AC5 (Story 58-5) : garde-fou anti-désarchivage silencieux. Sans ce garde-fou,
                    // un produit archivé explicitement par OffSaleProductsService (offsale_action_status
                    // = 'archived') serait repoussé en DRAFT par le cycle de contenu automatique (24h,
                    // checkProductNeedsUpdate()) ou un clic "Synchroniser" manuel, dès que
                    // getProductStatus() renvoie toujours false (produit toujours tosell=0) —
                    // prepareProductData() recalculerait $shopifyStatus = 'DRAFT' et productSet()
                    // écraserait silencieusement ARCHIVED par DRAFT. Tant que le produit reste hors
                    // vente, ce chemin sort par 'skipped' SANS jamais appeler prepareProductData()/
                    // productSet(). S'il repasse "En vente", le marqueur est effacé (NULL) pour ne
                    // plus jamais réapparaître "déjà traité" et la resynchronisation normale reprend
                    // (réactivation ACTIVE incluse, comportement déjà existant, inchangé).
                    //
                    // MEDIUM (Code Review 3-couches post-58-5) : la même symétrie doit s'appliquer à
                    // 'left_draft' — SANS ce correctif, le garde ne testait que 'archived' et
                    // 'left_draft' n'était JAMAIS effacé. Un produit marqué 'left_draft', remis En
                    // Vente puis re-retiré, ne réapparaîtrait alors plus jamais comme candidat de
                    // OffSaleProductsService (offsale_action_status IS NULL exclu du pool). Le SKIP
                    // du cycle automatique (chemin ci-dessous) reste réservé à 'archived' uniquement
                    // — 'left_draft' ne pilote aucun statut Shopify particulier, la resynchronisation
                    // normale doit continuer même hors vente (comportement AC2/AC3 inchangé).
                    $offsaleActionStatus = isset($savedProduct->offsale_action_status) ? $savedProduct->offsale_action_status : null;
                    if (!empty($offsaleActionStatus)) {
                        $productBackInSale = $this->getProductStatus($dolProduct);

                        if ($offsaleActionStatus === 'archived' && !$productBackInSale) {
                            $this->log("Skipping resync of archived out-of-sale product (offsale_action_status=archived): " . $dolProduct->ref, LOG_DEBUG);
                            $this->db->rollback();
                            $this->manageProductMapping($productId, null, null, null, 'skipped', null, true, false, false);
                            return 'skipped';
                        }

                        if ($productBackInSale) {
                            $this->clearOffsaleActionStatus($productId);
                        }
                    }

                    // S5 : le CONTENU d'un produit en attente après un échec n'est pas retenté avant la fin de son délai
                    // croissant ; le stock, lui, suit sa cadence normale (même chemin que « produit inchangé »).
                    $contentRetryBlocked = $this->isContentRetryBlocked($dolProduct, $savedProduct, $isManualSync);

                    // Check if we need to update this product (only for real updates)
                    if ($contentRetryBlocked || !$this->checkProductNeedsUpdate($dolProduct, $savedProduct, $isManualSync)) {
                        $this->log($contentRetryBlocked
                            ? "Product content retry delayed after a previous failure, stock only: " . $dolProduct->ref
                            : "Product does not need update: " . $dolProduct->ref, LOG_INFO);
                        $this->db->rollback();

                        // FIX v2.2.0: Assigner les collections même si le produit n'a pas changé
                        if (!empty($shopifyProductId)) {
                            $this->collectProductForCollections($dolProduct, $shopifyProductId);
                        }

                        // FIX v2.2.0: Synchroniser les stocks des variantes même si le contenu produit n'a pas changé
                        // Le stock est indépendant du contenu produit — il doit TOUJOURS être mis à jour
                        $stockSynced = false;
                        if (!empty($this->config->sync_product_stocks) && $this->config->sync_product_stocks == 1 && !empty($shopifyProductId)) {
                            unset($this->goneCleanupRefusedProducts[(int) $productId]);
                            unset($this->kitInvalidMarkedProducts[(int) $productId]);
                            $stockSynced = $this->syncVariantStocksOnly($dolProduct, $shopifyProductId, $variants);
                            // 2.6.3 (story 67-11) : kit à composition invalide marqué en échec (délai croissant existant) : aucun statut
                            // réécrit par-dessus (ni skipped ni success).
                            if (!empty($this->kitInvalidMarkedProducts[(int) $productId])) {
                                unset($this->kitInvalidMarkedProducts[(int) $productId]);
                                return 'skipped';
                            }
                            // 2.6.3 : nettoyage refusé (témoin introuvable, trop de suspects) pour ce produit — la ligne vient d'être marquée `failed`
                            // avec un message explicite ; aucun statut n'est réécrit par-dessus (ni skipped ni success).
                            if (!empty($this->goneCleanupRefusedProducts[(int) $productId])) {
                                unset($this->goneCleanupRefusedProducts[(int) $productId]);
                                return 'skipped';
                            }
                        }

                        // FIX v2.2.0: Marquer 'success' si stock synchro OK (évite re-traitement à chaque CRON)
                        // Marquer 'skipped' seulement si aucun stock n'a été envoyé
                        // $contentSynced=false — ce succès est stock-only : last_content_sync (la vraie
                        // référence « dernier contenu synchronisé », hotfix 2.6.2) ne doit PAS être
                        // rafraîchie, sinon le garde-fou 24h et checkProductNeedsUpdate() ne voient plus
                        // jamais le contenu vieillir. ⚠️ Ce n'est PAS tms qui est protégé ici (erreur du
                        // commentaire FIX v2.4.1 d'origine) : tms est en ON UPDATE CURRENT_TIMESTAMP sur
                        // toute base migrée et bouge à chaque UPDATE de la ligne, verrou 'pending' compris.
                        // BH-M2 / ECH-3 : last_stock_sync n'est estampillé (par manageProductMapping) QUE si aucun envoi de stock
                        // n'a été tenté (stock désactivé, ou pas d'identifiant Shopify) ; un envoi tenté puis échoué reste dû.
                        // Review lot 4 (MEDIUM-1) : « tenté » = un appel d'envoi a réellement eu lieu ET a échoué ; « rien à
                        // envoyer » (aucune variante Shopify, aucune correspondance SKU, tout écarté, localisation vide) est estampillé.
                        $stockAttempted = !empty($this->config->sync_product_stocks) && $this->config->sync_product_stocks == 1 && !empty($shopifyProductId)
                            && $this->lastStockSyncAttempted && !$stockSynced;
                        if ($contentRetryBlocked) {
                            // S5 : le contenu reste en échec — statut `failed` rétabli (le verrou l'avait passé à
                            // 'pending'), état d'échec (last_failed_at, failed_streak, message) INTACT : seul le stock
                            // vient d'être traité.
                            $this->manageProductMapping($productId, null, null, null, 'failed', null, true, false, false, true, !$stockAttempted);
                        } else {
                            $syncStatus = $stockSynced ? 'success' : 'skipped';
                            $this->manageProductMapping($productId, null, null, null, $syncStatus, null, true, false, false, false, !$stockAttempted);
                        }

                        // Si stock envoyé → compter dans la limite CRON (appel API effectué)
                        // Si rien envoyé → ne pas compter (aucun appel API)
                        return $stockSynced ? 'stock_synced' : 'skipped';
                    }

                    $this->log("Updating existing product: " . $dolProduct->ref . " (Shopify ID: " . $shopifyProductId . ")", LOG_INFO);
                } else {
                    // 2.6.3 : ligne provisoire d'un refus de premier rattachement, délai croissant en cours (cron) : ni recherche
                    // par SKU ni lecture Shopify, statut `failed` rétabli sans toucher à l'état d'échec. Une synchro manuelle
                    // ($isManualSync) n'est jamais bloquée (isContentRetryBlocked() la laisse passer) : elle relit et refuse de nouveau.
                    if ($shopifyProductId === self::ATTACH_REFUSED_PLACEHOLDER_ID
                        && $this->isContentRetryBlocked($dolProduct, $savedProduct, $isManualSync)) {
                        $this->log("Product attachment retry delayed after refusal (no search, no Shopify read): " . $dolProduct->ref, LOG_INFO);
                        $this->db->rollback();
                        $this->manageProductMapping($productId, null, null, null, 'failed', null, true, false, false, true, false);
                        return 'skipped';
                    }
                    $this->log("Found temporary lock ID, will search by SKU: " . $dolProduct->ref, LOG_INFO);
                }
            }
            
            // 2.6.7 (G0) : une DÉCLINAISON (enfant d'une combinaison Dolibarr) synchronisée SEULE ($variants vide) ne part jamais comme produit
            // simple : un productSet déclaratif sur le produit Shopify de son parent (son mapping porte le shopifyProductId du parent, ou la
            // recherche par SKU le retrouve) remplacerait ses variantes (stock compris) et ses médias. Table des combinaisons absente = pas une
            // déclinaison ; lecture impossible = refus par prudence. Placé après le chemin « enfant délié » et la branche « produit inchangé »,
            // AVANT G1, la recherche par SKU, prepareProductData() et tout appel Shopify d'écriture. Refus = exception levée SANS rollback()
            // préalable (le catch ci-dessous fait l'unique rollback()) : ligne `failed` à délai croissant, shopifyProductId intact, jamais de
            // ligne provisoire TEMP_LOCK_attach_refused (le cron exclut déjà les enfants).
            if (empty($variants)) {
                $combinationOf = $this->readCombinationChildOf((int) $productId);
                if ($combinationOf === null) {
                    $this->refuseLinkedChildSync($dolProduct, $this->localRefusalText(
                        'ProductEmptyVariantsCountUnreadableRefusal',
                        "Produit %s : le nombre de combinaisons (ou de lignes liées) n'a pas pu être lu dans Dolibarr : mise à jour refusée par prudence, un envoi pourrait supprimer des variantes du produit Shopify."
                        . " Aucune donnée Shopify n'a été modifiée. Nouvel essai automatique après le délai d'attente.",
                        (string) $dolProduct->ref
                    ), "garde G0, lecture des combinaisons impossible, rien envoyé");
                }
                if (is_array($combinationOf)) {
                    $this->refuseLinkedChildSync($dolProduct, $this->linkedChildRefusalMessage($dolProduct->ref, $combinationOf), "garde G0, déclinaison du produit #" . (int) $combinationOf['parentId'] . ", rien envoyé");
                }
            }

            // 2.6.5 (G1) : parent à déclinaisons dont AUCUNE déclinaison n'est en vente et sans mapping valide : Shopify exige
            // au moins une variante (productSet refusé « Variants input is required », 3 essais perdus). Placé AVANT la
            // recherche par SKU (une dizaine d'appels Shopify par passage) : un produit non lié qui existerait déjà chez
            // Shopify ne recevrait de toute façon rien. Indépendant de sync_products_only_active (impossibilité technique,
            // pas une politique). Même sortie que le skip 58-5 : verrou relâché, aucun message stocké, fk_store porté
            // par manageProductMapping().
            if (!$foundValidMapping && $this->hasNoVariantOnSale($variants)) {
                $this->log("Parent " . $dolProduct->ref . " : " . count($variants)
                    . " déclinaison(s), aucune en vente : création Shopify ignorée (Shopify exige au moins une variante) : "
                    . self::formatVariantRefsBounded($variants), LOG_INFO);
                $this->db->rollback();
                $this->manageProductMapping($productId, null, null, null, 'skipped', null, true, false, false);
                return 'skipped';
            }

            // If no valid mapping found (either no record or TEMP_LOCK), search by SKU
            if (!$foundValidMapping) {
                $this->log("Searching by SKU: " . $dolProduct->ref, LOG_INFO);

                // FIX: Issue v2.0.23 Session 10 - Improved parent/variant detection logic
                // Check if this product is itself a variant (has a parent) or a true parent product
                $isVariantChild = $this->isProductVariant($dolProduct->id);
                $hasVariants = !empty($variants);
                $isParentProduct = !$isVariantChild && $hasVariants;
                
                $this->log("Product " . $dolProduct->ref . " analysis: isVariantChild=" . ($isVariantChild ? "Yes" : "No") . ", hasVariants=" . ($hasVariants ? "Yes" : "No") . ", isParentProduct=" . ($isParentProduct ? "Yes" : "No"), LOG_DEBUG);

                // v2.2.2: Extract child variant SKUs for Strategy P0 (direct match by known variant SKUs)
                // Prevents duplicates after mapping purge when parent ref differs from variant SKUs
                $variantSkusForSearch = [];
                if ($isParentProduct && !empty($variants)) {
                    foreach ($variants as $v) {
                        $variantRef = $v->ref ?? (is_object($v) && isset($v->rowid) ? null : null);
                        if (!empty($variantRef)) {
                            $variantSkusForSearch[] = $variantRef;
                        } elseif (isset($v->id) || isset($v->rowid)) {
                            // Fallback: load the variant product to get its ref
                            $varProduct = new Product($this->db);
                            if ($varProduct->fetch($v->id ?? $v->rowid) > 0 && !empty($varProduct->ref)) {
                                $variantSkusForSearch[] = $varProduct->ref;
                            }
                        }
                    }
                    $this->log("Prepared " . count($variantSkusForSearch) . " variant SKU(s) for Strategy P0 search", LOG_DEBUG);
                }

                // Search with appropriate flag: only true parent products should use parent search strategy
                $existingProduct = $this->shopifyApi->findProductBySku($dolProduct->ref, $isParentProduct, $variantSkusForSearch);

                if ($existingProduct !== null) {
                    $this->log("Product found by SKU, will update: " . $dolProduct->ref, LOG_INFO);
                    $shopifyProductId = str_replace('gid://shopify/Product/', '', $existingProduct->product->id);

                    // v2.2.0 Story 23.9: TYPE MISMATCH DETECTION
                    $matchType = $existingProduct->matchType ?? null;

                    if ($matchType !== null) {
                        $dolibarrIsSimple = !$isParentProduct && !$isVariantChild;

                        // Cas 1: Dolibarr simple → Shopify variante d'un parent
                        if ($dolibarrIsSimple && $matchType === 'variant') {
                            $this->log("TYPE MISMATCH: Dolibarr simple '" . $dolProduct->ref
                                . "' matched Shopify variant (parent ID: " . $shopifyProductId
                                . ", variantCount: " . ($existingProduct->variantCount ?? '?')
                                . ") — ignoring match, will create separate simple product", LOG_WARNING);
                            $existingProduct = null;
                            $shopifyProductId = null;
                            $isUpdate = false;
                        }

                        // Cas 2: Dolibarr parent → Shopify simple
                        elseif ($isParentProduct && $matchType === 'simple') {
                            $this->log("TYPE MISMATCH: Dolibarr parent '" . $dolProduct->ref
                                . "' matched Shopify simple (ID: " . $shopifyProductId
                                . ") — deleting simple, will create parent", LOG_WARNING);
                            $deleteResult = $this->shopifyApi->deleteProduct($shopifyProductId);
                            if (!$deleteResult) {
                                $this->log("TYPE MISMATCH: Failed to delete Shopify simple product "
                                    . $shopifyProductId . " — skipping to prevent duplicates", LOG_ERR);
                                // S6 : toute sortie `skipped` libère le verrou et estampille last_stock_sync (sortie de la
                                // tête de la rotation) ; la transaction ouverte plus haut est annulée.
                                $this->db->rollback();
                                $this->manageProductMapping($productId, null, null, null, 'skipped', null, true, false, false);
                                return 'skipped';
                            }
                            // Nettoyer le mapping orphelin vers le produit supprimé
                            // Inventaire d'abord (les produits visés se lisent dans le mapping), même portée que le mapping.
                            if (!$this->db->query($this->buildTypeMismatchInventoryDeleteSql($shopifyProductId))) {
                                // Le mapping n'est PAS supprimé : sans lui, l'inventaire restant ne pourrait plus être retrouvé.
                                // Transaction de syncProduct() annulée, produit sauté (S6) ; le mapping resté sur le produit Shopify
                                // supprimé est repris par le nettoyage « produit disparu », qui supprime aussi l'inventaire.
                                $this->log("TYPE MISMATCH: inventory cleanup failed for deleted product " . $shopifyProductId
                                    . " — mapping kept, product skipped: " . $this->db->lasterror(), LOG_ERR);
                                $this->db->rollback();
                                $this->manageProductMapping($productId, null, null, null, 'skipped', null, true, false, false);
                                return 'skipped';
                            }
                            $sqlCleanMapping = $this->buildTypeMismatchDeleteSql($shopifyProductId);
                            $this->db->query($sqlCleanMapping);
                            $this->log("TYPE MISMATCH: Cleaned orphan mapping for deleted product " . $shopifyProductId, LOG_INFO);
                            $shopifyProductId = null;
                            $isUpdate = false;
                        }
                    }
                    // matchType === null (DIAG strategy) → proceed with normal update (AC6)

                    if ($existingProduct !== null) {
                        $isUpdate = true;
                        // TYPE MISMATCH cas 2 : $existingProduct reste non nul alors que le produit Shopify vient d'être
                        // supprimé ($shopifyProductId remis à null, création à venir) : rien à comparer, donc pas de garde.
                        if ($shopifyProductId !== null && $shopifyProductId !== '') {
                            $attachedBySearch = true;
                            $attachedMatchType = $matchType;
                        }
                    }
                } else {
                    $this->log("Product not found by SKU, will create new: " . $dolProduct->ref, LOG_INFO);
                    $shopifyProductId = null;
                    $isUpdate = false;
                }
            }

            // AC2 (Story 58-5) : filtre "ne pousser vers Shopify que les produits En Vente" —
            // CRÉATION uniquement, JAMAIS en mise à jour. $isUpdate est déjà figé ci-dessus (via
            // mapping table OU retrouvaille par SKU) : c'est le seul endroit où "création" est
            // distinguée de "mise à jour" avec certitude (cf. Dev Notes story 58-5, piège des
            // requêtes de sélection qui ne savent pas qu'un produit sans mapping peut déjà
            // exister sur Shopify). Un produit déjà mappé qui passe tosell=0 continue TOUJOURS
            // d'être synchronisé et basculé en DRAFT — invariant AC3, testé en non-régression.
            if (!$isUpdate && $this->shouldSkipInactiveProductCreation($dolProduct)) {
                $this->log("Skipping Shopify creation of out-of-sale product (DOLI2SHOP_SYNC_PRODUCTS_ONLY_ACTIVE active): " . $dolProduct->ref, LOG_INFO);
                $this->db->rollback();
                $this->manageProductMapping($productId, null, null, null, 'skipped', null, true, false, false);
                return 'skipped';
            }

            // 2.6.5 (G2) : produit lié (mapping valide ou retrouvé par SKU) dont plus aucune déclinaison n'est en vente :
            // productSet est déclaratif (il remplacerait toutes les variantes) et Shopify refuse un envoi sans variante.
            // Rien n'est envoyé (option B : aucun productSet, aucune mutation, aucune lecture Shopify, pas même
            // getProductOptionsIds) ; la reprise est automatique dès qu'une déclinaison repasse en vente. Placé après la
            // branche « produit inchangé » (stock et collections intacts) et avant prepareProductData().
            if ($isUpdate && $this->hasNoVariantOnSale($variants)) {
                $this->log("Parent " . $dolProduct->ref . " : " . count($variants)
                    . " déclinaison(s), aucune en vente : mise à jour ignorée, rien envoyé à Shopify (productSet remplacerait toutes les variantes) : "
                    . self::formatVariantRefsBounded($variants), LOG_INFO);
                $this->db->rollback();
                $this->manageProductMapping($productId, null, null, null, 'skipped', null, true, false, false);
                return 'skipped';
            }

            // STEP 1: Create or update the product with basic information
            // ==========================================================

            // Prepare product data for productSet mutation
            $productData = $this->prepareProductData($dolProduct, $variants, $tags, $shopifyProductId, $syncOptions);

            // Hotfix 2.6.2 (AC5) : productSet est déclaratif — les variantes Shopify absentes du payload sont SUPPRIMÉES
            // (Dolibarr fait foi, comportement inchangé pour un mapping VALIDE : aucune lecture GraphQL supplémentaire).
            // 2.6.3 : au PREMIER rattachement par recherche uniquement, les variantes et options Shopify sont lues et
            // comparées au payload AVANT l'envoi ; refus (exception => `failed` via le catch ci-dessous) si l'envoi en
            // supprimerait. Aucun productSet n'est émis dans ce cas.
            if ($attachedBySearch) {
                $this->guardFirstAttachment($dolProduct, $shopifyProductId, $productData, $attachedMatchType);
            }

            // Execute productSet mutation with improved retry logic
            $maxRetries = 3;
            $retryCount = 0;
            $syncSuccess = false;
            $response = null;
            $permanentError = false;
            $lastErrorMessage = "";
            $extractedShopifyProductId = null; // FIX: Issue #46 - Initialize variable to capture Shopify ID

            // Lists of error patterns that should not be retried (permanent errors)
            $permanentErrorPatterns = [
                // Validation errors
                "is invalid",
                "can't be blank",
                "must be less than",
                "must be greater than",
                "is not included in the list",
                "already exists",
                "must be unique",
                "exceeds maximum allowed",
                // Permission errors
                "access denied",
                "not authorized",
                "permission denied",
                "insufficient permission",
                // Resource errors
                "resource not found",
                "resource does not exist",
                "does not exist",
                "Product does not exist",
                "exceeded plan limit",
                // Hotfix 2.6.2 : limite d'options par produit dépassée — la même charge utile sera toujours refusée
                "Can only specify a maximum",
                // 2.6.5 : options sans variante — la même charge utile sera toujours refusée (défense en profondeur de G1/G2/G3)
                "Variants input is required"
            ];

            // 2.6.5 (invariant à l'émission) : un payload portant des options mais aucune variante ne quitte JAMAIS le module.
            // Défense de dernier recours si un nouveau chemin contournait G1/G2/G3 ; l'exception est rattrapée plus bas (failed).
            if (!empty($productData['productOptions']) && empty($productData['variants'])) {
                throw new Exception("Produit " . $dolProduct->ref . " : envoi à Shopify refusé, des options de produit sans aucune variante seraient transmises");
            }

            while ($retryCount < $maxRetries && !$syncSuccess && !$permanentError) {
                if ($retryCount > 0) {
                    $this->log("Retry attempt " . ($retryCount + 1) . " of " . $maxRetries, LOG_INFO);
                    sleep(3 * $retryCount); // Exponential backoff
                }

                try {
                    $response = $this->shopifyApi->productSet($productData, true);

                    // Check for GraphQL-level errors
                    if (isset($response->errors)) {
                        $errorDetails = json_encode($response->errors);
                        $this->log("GraphQL error on attempt " . ($retryCount + 1) . ": " . $errorDetails, LOG_WARNING);
                        $lastErrorMessage = $errorDetails;

                        // Check if this is a permanent error
                        if ($this->isPermanentError($response->errors, $permanentErrorPatterns)) {
                            $this->log("Detected permanent GraphQL error - stopping retry attempts", LOG_WARNING);
                            $permanentError = true;
                        } else {
                            $this->log("Retryable GraphQL error - will attempt again", LOG_INFO);
                            $retryCount++;
                        }
                        continue;
                    }

                    // Check for user errors in the response
                    if (!empty($response->data->productSet->userErrors)) {
                        $userErrors = $response->data->productSet->userErrors;
                        $errorDetails = json_encode($userErrors);
                        $this->log("Product sync error on attempt " . ($retryCount + 1) . ": " . $errorDetails, LOG_WARNING);
                        $lastErrorMessage = $errorDetails;

                        // Check if this is a permanent user error
                        if ($this->isPermanentError($userErrors, $permanentErrorPatterns)) {
                            $this->log("Detected permanent user error - stopping retry attempts", LOG_WARNING);
                            $permanentError = true;
                        } else {
                            $this->log("Retryable user error - will attempt again", LOG_INFO);
                            $retryCount++;
                        }
                    } else {
                        $syncSuccess = true;

                        // FIX: Issue #46 - Extract Shopify product ID correctly
                        if (!empty($response->data->productSet->product->legacyResourceId)) {
                            $extractedShopifyProductId = $response->data->productSet->product->legacyResourceId;
                            $this->processProductMetafields($productData['variants'], $extractedShopifyProductId);
                            $this->log("Processed metafields for product " . $extractedShopifyProductId, LOG_INFO);
                        } elseif (!empty($response->data->productSet->product->id)) {
                            // Fallback to extract from full GID
                            $extractedShopifyProductId = str_replace('gid://shopify/Product/', '', $response->data->productSet->product->id);
                            $this->log("Extracted Shopify product ID from GID: " . $extractedShopifyProductId, LOG_INFO);
                        }

                        $this->log("Product sync successful: " . $dolProduct->ref, LOG_INFO);
                    }
                } catch (Exception $e) {
                    $errorMessage = $e->getMessage();
                    $this->log("Exception on attempt " . ($retryCount + 1) . ": " . $errorMessage, LOG_WARNING);
                    $lastErrorMessage = $errorMessage;

                    // Check if the exception indicates a temporary error (network, timeout, rate limit)
                    if (
                        stripos($errorMessage, "timeout") !== false ||
                        stripos($errorMessage, "connection") !== false ||
                        stripos($errorMessage, "network") !== false ||
                        stripos($errorMessage, "rate limit") !== false ||
                        stripos($errorMessage, "too many requests") !== false ||
                        stripos($errorMessage, "503") !== false ||
                        stripos($errorMessage, "502") !== false ||
                        stripos($errorMessage, "504") !== false
                    ) {
                        $this->log("Retryable exception - will attempt again", LOG_INFO);
                        $retryCount++;
                    } else {
                        $this->log("Non-retryable exception - stopping retry attempts", LOG_WARNING);
                        $permanentError = true;
                    }
                }
            }

            if (!$syncSuccess) {
                // 2.6.3 : seule la phrase exacte « Product does not exist » (pas « does not exist » : « Location », « Option »,
                // « Collection » … ne concernent pas le produit), et seulement pour une mise à jour issue d'un mapping valide.
                if ($permanentError && $foundValidMapping && $isUpdate && !empty($shopifyProductId)
                    && stripos($lastErrorMessage, "Product does not exist") !== false) {
                    $mappedShopifyProductIdSuspectedGone = $shopifyProductId;
                }
                if ($permanentError) {
                    throw new Exception("Failed to sync product " . $dolProduct->ref . " due to permanent error: " . $lastErrorMessage);
                } else {
                    throw new Exception(
                        "Failed to sync product " . $dolProduct->ref .
                            " after " . $maxRetries . " attempts. Last error: " . $lastErrorMessage
                    );
                }
            }

            // Process response - either immediate product or operation to check later
            if (
                isset($response->data) &&
                isset($response->data->productSet) &&
                (
                    ($response->data->productSet->product) ||
                    ($response->data->productSet->productSetOperation)
                )
            ) {
                if ($response->data->productSet->product) {
                    $shopifyProduct = $response->data->productSet->product;
                    // FIX: Issue #46 - Use the correctly extracted ID
                    $shopifyProductId = $extractedShopifyProductId ?: str_replace('gid://shopify/Product/', '', $shopifyProduct->id);
                    
                    $this->log("Final Shopify product ID for mapping: " . $shopifyProductId, LOG_INFO);
                    
                    // FIX: Issue #46 - Add validation to ensure ID is not empty
                    if (empty($shopifyProductId)) {
                        $this->log("ERROR: Shopify product ID is empty! This will cause mapping corruption.", LOG_ERR);
                        $this->log("Response debug - product: " . json_encode($shopifyProduct), LOG_ERR);
                        throw new Exception("Shopify product ID is empty - cannot save mapping");
                    }

                    // Update product URL in Dolibarr with optimized query
                    if (!empty($shopifyProduct->handle)) {
                        $publicUrl = 'https://' . $this->config->shopify_store_hostname . '/products/' . $shopifyProduct->handle;

                        // Use a more efficient update with less locking
                        // Hotfix 2.6.2 : `tms = tms` — llx_product.tms est en ON UPDATE CURRENT_TIMESTAMP ; sans cette
                        // affectation explicite, l'écriture de l'URL par le module ferait passer le produit pour
                        // « modifié dans Dolibarr » (tms postérieur à last_content_sync, écrite à l'instant de DÉBUT
                        // de synchro, R7) et provoquerait un renvoi de contenu inutile au cycle suivant.
                        $sql = "UPDATE " . MAIN_DB_PREFIX . "product
                                SET url = ?, tms = tms
                                WHERE rowid = ? AND (url IS NULL OR url != ?)";

                        // Only update if URL has changed
                        SqlUtils::executeQuery($this->db, $sql, "updating product URL for product " . $dolProduct->ref, true,
                            [$publicUrl, (int)$productId, $publicUrl], 5); // Increased retries to 5 for better handling
                    }

                    // Save parent product mapping if new
                    if (!$isUpdate) {
                        $this->log("Calling saveProductMapping for new product: " . $dolProduct->ref . " (" . $productId . ") with Shopify ID: " . $shopifyProductId, LOG_INFO);
                        $saveResult = $this->saveProductMapping($productId, $shopifyProductId);
                        $this->log("saveProductMapping result for new product: " . ($saveResult ? "Success" : "Failed"), LOG_INFO);
                    } else {
                        // FIX: Issue #42 - Pass shopifyProductId with original format to maintain consistency
                        $this->log("Calling updateProductTimestamp for existing product: " . $dolProduct->ref . " (" . $productId . ") with Shopify ID: " . $shopifyProductId, LOG_INFO);
                        // $shopifyProductId is already clean (without gid prefix) from line 623
                        $updateResult = $this->updateProductTimestamp($productId, $shopifyProductId);
                        $this->log("updateProductTimestamp result for existing product: " . ($updateResult ? "Success" : "Failed"), LOG_INFO);
                    }

                    // Save variant mappings
                    if (!empty($shopifyProduct->variants->nodes)) {
                        // STEP 2: Update inventory and variant-specific data
                        // ===================================================

                        if (!empty($variants)) {
                            // For products with variants, map each variant
                            $this->mapVariantsToShopify($shopifyProduct->variants->nodes, $variants, $shopifyProductId, $productId);

                            // Update inventory and other variant-specific fields for all variants
                            $this->updateVariantInventory($shopifyProductId, $shopifyProduct->variants->nodes, $variants, $productId);
                        } else {
                            // For simple products, map the single variant
                            $firstVariant = $shopifyProduct->variants->nodes[0];
                            $shopifyVariantId = str_replace('gid://shopify/ProductVariant/', '', $firstVariant->id);

                            // UNIFIED: Use manageProductMapping to update variant ID for simple products
                            $this->log("Updating simple product mapping with variant ID: " . $dolProduct->ref . " (" . $productId . ") with variant ID: " . $shopifyVariantId, LOG_INFO);
                            $updateResult = $this->manageProductMapping($productId, $shopifyProductId, $shopifyVariantId, null, null, null, false);
                            if ($updateResult) {
                                $this->log("Successfully updated variant ID for simple product: " . $dolProduct->ref, LOG_DEBUG);
                            } else {
                                $this->log("Failed to update variant ID for simple product: " . $dolProduct->ref, LOG_ERR);
                            }

                            // Update inventory and other variant-specific fields for the simple product
                            $this->updateVariantInventory($shopifyProductId, $shopifyProduct->variants->nodes, [$dolProduct], $productId);
                        }
                    }

                    // FIX #141 v2.1.1: Publish product to configured sales channels
                    $this->publishProductToConfiguredChannels($shopifyProduct->id, $dolProduct->ref);
                }
                // Handle asynchronous operation
                elseif ($response->data->productSet->productSetOperation) {
                    $operation = $response->data->productSet->productSetOperation;
                    $this->log("Product sync is being processed asynchronously. Operation ID: " . $operation->id, LOG_INFO);

                    // If it's a new product, save a temporary mapping
                    if (!$isUpdate) {
                        // We'll need to update this with the actual product ID later
                        // For now, we just note that a sync operation is in progress
                        $this->log("Asynchronous operation started for product: " . $dolProduct->ref, LOG_INFO);
                        // TODO: Could add a status field to track async operations
                    }
                }
            } else {
                // Détection d'une réponse d'erreur
                $statusCode = 0;
                $responseBody = '';

                // Récupérer le code de statut HTTP et le corps de la réponse si disponibles
                if (property_exists($response, 'status')) {
                    $statusCode = $response->status;
                }

                // Récupérer les détails de l'erreur
                if (property_exists($response, 'errors')) {
                    $responseBody = json_encode($response->errors);
                } else {
                    $responseBody = json_encode($response);
                }

                $errorMessage = "Erreur lors de la synchronisation du produit. ";
                $errorMessage .= "Code de statut HTTP: " . $statusCode . ", ";
                $errorMessage .= "Réponse complète: " . $responseBody;

                $this->log($errorMessage, LOG_ERR);
                throw new Exception($errorMessage);
            }

            $this->db->commit();

            // 2.6.3 : nettoyage demandé par updateVariantInventory(), exécuté ICI, transaction terminée. Nettoyé : la ligne
            // n'existe plus ; on NE passe PAS par la libération `success` (qui réécrirait une ligne) ni par la collecte de
            // collections (ID mort) — le cycle suivant retrouve le produit par SKU ou le recrée (D2).
            // Issue : nettoyé, reporté après la transaction englobante (importProducts()/importProductsManual()) ou REFUSÉ
            // (plafond, témoin : ligne déjà marquée `failed` avec un message explicite). Dans les trois cas on ne
            // relibère SURTOUT PAS la ligne en `success` avec l'ID mort. Sonde non concluante : comportement historique.
            $pendingGoneCleanup = $this->takePendingGoneProductCleanup();
            if ($pendingGoneCleanup !== null
                && $this->cleanupGoneShopifyProductMapping($pendingGoneCleanup['dolibarrProductId'], $pendingGoneCleanup['shopifyProductId'], $pendingGoneCleanup['source']) !== self::GONE_CLEANUP_SKIPPED) {
                $this->log("========== FIN SYNCHRONISATION PRODUIT (mapping périmé nettoyé, reporté ou refusé) ==========", LOG_INFO);
                return false;
            }

            // Collect product for collections batch processing (v2.0.26)
            $this->collectProductForCollections($dolProduct, $shopifyProductId);
            
            // Log final pour indiquer la fin de la synchronisation
            $this->log("========== FIN SYNCHRONISATION PRODUIT ==========", LOG_INFO);

            // Release sync lock with cascade update for variants if needed
            $hasVariants = !empty($variants);
            if ($hasVariants) {
                // For parent products with variants, use optimized cascade update
                $this->manageProductMapping($productId, null, null, null, 'success', null, true, true);
            } else {
                // For simple products, use regular release (no cascade needed)
                $this->manageProductMapping($productId, null, null, null, 'success', null, true, false);
            }
            return true;
        } catch (Exception $e) {
            $this->db->rollback();
            $this->log("ERREUR de synchronisation: " . $e->getMessage(), LOG_ERR);

            // 2.6.3 : mapping vers un produit Shopify disparu → nettoyage (après sonde). Nettoyé : la ligne n'existe plus, on
            // n'écrit PAS `failed` (aucune ligne résiduelle) ; le cycle suivant retrouve le produit par SKU ou le recrée (D2).
            // Non nettoyé (sonde exists/unknown, réglage désactivé, erreur SQL) : comportement historique inchangé.
            // Transaction déjà annulée ci-dessus : le nettoyage demandé par updateVariantInventory() s'exécute ici aussi.
            $goneCleanup = $this->takePendingGoneProductCleanup();
            if ($mappedShopifyProductIdSuspectedGone !== null) {
                $goneCleanup = array('dolibarrProductId' => (int) $productId, 'shopifyProductId' => (string) $mappedShopifyProductIdSuspectedGone, 'source' => 'syncProduct');
            }
            // Nettoyé, reporté ou refusé (ligne déjà marquée `failed`, message explicite) : on n'écrit pas un second statut.
            if ($goneCleanup !== null) {
                $goneVerdict = $this->cleanupGoneShopifyProductMapping($goneCleanup['dolibarrProductId'], $goneCleanup['shopifyProductId'], $goneCleanup['source']);
                // Refus de titre illisible (2.6.3) : le rapport de synchro manuelle n'affiche le refus que si le produit reste en échec.
                if (isset($goneCleanup['ref']) && $goneVerdict !== self::GONE_CLEANUP_SKIPPED) {
                    if ($goneVerdict === self::GONE_CLEANUP_REFUSED) {
                        // Message du helper si mémorisé ; sinon (verdict mémoïsé d'un autre produit) le message local est CONSERVÉ :
                        // le produit reste en échec, le rapport ne doit pas le taire.
                        if (isset($this->goneCleanupRefusalMessages[(int) $goneCleanup['dolibarrProductId']])) {
                            $this->productRefusals[$goneCleanup['ref']] = $this->goneCleanupRefusalMessages[(int) $goneCleanup['dolibarrProductId']];
                        }
                    } else {
                        unset($this->productRefusals[$goneCleanup['ref']]);
                    }
                }
                if ($goneVerdict !== self::GONE_CLEANUP_SKIPPED) {
                    return false;
                }
            }

            // Release sync lock even on error with cascade update for variants if needed
            $hasVariants = !empty($variants);
            // 2.6.3 : refus de titre illisible sur un produit RETROUVÉ PAR RECHERCHE (aucune ligne de mapping valide) :
            // manageProductMapping() sans identifiant n'insérerait rien (ni trace ni délai croissant, le cron reboucle à chaque
            // cycle) : même traitement que le refus de premier rattachement (ligne provisoire TEMP_LOCK_*, last_failed_at, failed_streak).
            if (!empty($attachedBySearch) && is_array($goneCleanup) && isset($goneCleanup['source']) && $goneCleanup['source'] === 'prepareProductData') {
                $this->firstAttachRefused = true;
            }
            if ($this->firstAttachRefused) {
                // 2.6.3 : refus de premier rattachement. Un produit SANS ligne de mapping (jamais synchronisé, ou ligne retirée par
                // le nettoyage) n'a rien à mettre à jour : manageProductMapping() sans identifiant ne créerait aucune ligne, le
                // refus resterait invisible et sans délai croissant (le cron relirait Shopify à chaque cycle). On pose donc une
                // ligne `failed` à identifiant provisoire TEMP_LOCK_* (jamais un mapping valide : syncProduct() la traite comme
                // « à rechercher », les sélections de stock/hors vente l'ignorent), portant last_failed_at, failed_streak et le message.
                $this->firstAttachRefused = false;
                $this->manageProductMapping($productId, self::ATTACH_REFUSED_PLACEHOLDER_ID, null, null, 'failed', $e->getMessage(), true, $hasVariants);
            } elseif ($hasVariants) {
                // For parent products with variants, use optimized cascade update
                $this->manageProductMapping($productId, null, null, null, 'failed', $e->getMessage(), true, true);
            } else {
                // For simple products, use regular release (no cascade needed)
                $this->manageProductMapping($productId, null, null, null, 'failed', $e->getMessage(), true, false);
            }
            return false;
        } finally {
            // R7 : l'instant de début de synchro ne survit jamais à la synchro (un succès de contenu écrit
            // hors syncProduct() reprendrait NOW()).
            $this->contentSyncInstant = null;
            $this->pendingGoneProductCleanup = null;
        }
    }

    /**
     * Expression SQL (0/1) « un PRIX a été modifié APRÈS le dernier échec de contenu de cette ligne » (ECH-1) : miroir de
     * la levée du délai de buildInFailureBackoffCondition() (même signal que le rang prix : `llx_product_price.date_price`
     * ET `llx_product.tms` postérieurs à `last_failed_at`, produit ou déclinaisons ; niveau de prix synchronisé seulement
     * en multiprix, S3), évaluée par le moteur sur la ligne de `llx_doli2shop_products` interrogée. Le plancher d'1 h est
     * appliqué par isContentRetryBlocked().
     *
     * @return string Expression SQL (colonnes qualifiées par la table du mapping)
     * @since 2.6.2
     */
    private function buildPriceModifiedSinceFailureSelect()
    {
        $prefix = MAIN_DB_PREFIX;
        $map = $prefix . $this->table_element;
        $level = $this->getSyncedPriceLevelForSelection();
        $own = ($level > 0) ? " AND pp.price_level = " . $level : "";
        $child = ($level > 0) ? " AND cpp.price_level = " . $level : "";

        return "COALESCE(("
            . "(EXISTS (SELECT 1 FROM " . $prefix . "product_price pp WHERE pp.fk_product = " . $map . ".fk_product AND pp.date_price > " . $map . ".last_failed_at" . $own . ")"
            . " AND EXISTS (SELECT 1 FROM " . $prefix . "product po WHERE po.rowid = " . $map . ".fk_product AND po.tms > " . $map . ".last_failed_at))"
            . " OR (EXISTS (SELECT 1 FROM " . $prefix . "product_attribute_combination pac1"
            . " INNER JOIN " . $prefix . "product_price cpp ON cpp.fk_product = pac1.fk_product_child"
            . " WHERE pac1.fk_product_parent = " . $map . ".fk_product AND cpp.date_price > " . $map . ".last_failed_at" . $child . ")"
            . " AND EXISTS (SELECT 1 FROM " . $prefix . "product_attribute_combination pac2"
            . " INNER JOIN " . $prefix . "product cc ON cc.rowid = pac2.fk_product_child"
            . " WHERE pac2.fk_product_parent = " . $map . ".fk_product AND cc.tms > " . $map . ".last_failed_at))"
            . "), 0)";
    }

    /**
     * Helper de la garde G0 (2.6.7) : le produit est-il une DÉCLINAISON (enfant d'une combinaison) ? Source de vérité : la table des
     * combinaisons du cœur (comme isUnlinkedChildMapping() et isProductVariant() : « Dolibarr fait foi »), SANS dépendre de la colonne
     * de diagnostic `fk_product_parent` du mapping. Lecture seule, ne lève JAMAIS. Aucun filtre `fk_store` (la table n'en a pas) ni `entity` :
     * la table des combinaisons PORTE une colonne `entity` dans les cœurs 18/23/24 (corrigé en 2.7.0, story offsale-candidat-enfant-lie-sans-fk-product-parent,
     * V-M1) mais le produit enfant est identifié par son `rowid`, et une déclinaison reste une déclinaison quelle que soit l'entité de sa combinaison.
     * `ORDER BY pac.rowid ASC LIMIT 1` : déterministe quand le produit est enfant de deux parents.
     * La PRÉSENCE de la table est établie d'abord (information_schema, une seule lecture par couple base/préfixe, mémorisée) : table absente (module
     * Variantes du cœur jamais activé) = aucun produit n'est une déclinaison (`false`), sans aucune erreur SQL ni LOG_ERR. Table présente
     * et lecture en erreur : `null` (refus par prudence) et journal d'erreur. Lecture déléguée à CombinationTablePresence (partagée avec l'outil hors vente).
     *
     * @param int $dolibarrProductId Produit Dolibarr
     * @return array{parentId:int,parentRef:string}|false|null array = déclinaison ; false = pas une déclinaison ; null = lecture impossible
     * @since 2.6.7
     */
    private function readCombinationChildOf($dolibarrProductId)
    {
        return CombinationTablePresence::readChildParent($this->db, $dolibarrProductId, 'ImportProducts::readCombinationChildOf');
    }

    /**
     * Efface la mémoire de présence de la table des combinaisons (tests uniquement : la mémoire vit autant que le processus PHP). Délègue à
     * CombinationTablePresence::resetCache() : c'est le MÊME cache que celui lu par l'outil « produits hors vente ».
     *
     * @return void
     * @since 2.6.7
     */
    public static function resetCombinationTablePresenceCache()
    {
        CombinationTablePresence::resetCache();
    }

    /**
     * Message du refus G0 (déclinaison liée synchronisée seule) : parent connu, ou combinaison orpheline (parent supprimé de Dolibarr).
     *
     * @param string $ref         Référence Dolibarr de la déclinaison
     * @param array  $combinationOf {parentId:int,parentRef:string} lu par readCombinationChildOf()
     * @return string
     * @since 2.6.7
     */
    private function linkedChildRefusalMessage($ref, array $combinationOf)
    {
        $parentRef = (string) $combinationOf['parentRef'];
        if ($parentRef === '') {
            return $this->localRefusalText(
                'ProductLinkedChildOrphanCombinationRefusal',
                "Produit %s : déclinaison d'un produit parent (#%s) qui n'existe plus dans Dolibarr (combinaison orpheline), synchronisation refusée :"
                . " un envoi comme produit simple remplacerait les variantes et les images du produit Shopify. Aucune donnée Shopify n'a été modifiée."
                . " Supprimez la combinaison orpheline (ou le produit) dans Dolibarr, ou restaurez le produit parent.",
                (string) $ref,
                (string) (int) $combinationOf['parentId']
            );
        }
        return $this->localRefusalText(
            'ProductLinkedChildSyncRefusal',
            "Produit %s : déclinaison du produit %s dans Dolibarr, synchronisation individuelle refusée : un envoi comme produit simple remplacerait"
            . " les variantes et les images du produit Shopify du parent. Aucune donnée Shopify n'a été modifiée."
            . " Synchronisez le produit parent %s : ses déclinaisons partent avec lui.",
            (string) $ref,
            $parentRef,
            $parentRef
        );
    }

    /**
     * Refus G0 : consigné pour le rapport de synchro manuelle, WARNING, puis exception levée DANS le try de syncProduct() SANS rollback()
     * préalable (le catch fait l'unique rollback()). Ni ligne provisoire ni nettoyage : shopifyProductId du mapping intact.
     *
     * @param object $dolProduct Produit Dolibarr
     * @param string $message    Message nominatif
     * @param string $logDetail  Détail du journal
     * @return void
     * @throws Exception Toujours
     * @since 2.6.7
     */
    private function refuseLinkedChildSync($dolProduct, $message, $logDetail)
    {
        $this->productRefusals[(string) $dolProduct->ref] = $message;
        $this->log("ImportProducts::syncProduct - Produit " . $dolProduct->ref . " : " . $logDetail . " (boutique " . $this->getMappingStoreId() . ")", LOG_WARNING);
        throw new Exception($message);
    }

    /**
     * Le mapping lu désigne-t-il un enfant DÉLIÉ ? (hotfix 2.6.2, AC2) : `fk_product_parent > 0` ET aucune
     * `product_attribute_combination` n'a ce produit pour enfant. Lecture seule, filtre entité ; la
     * combinaison est cherchée sur le produit (une déclinaison n'a qu'un parent), sans notion de boutique.
     *
     * @param int         $dolibarrProductId Produit Dolibarr
     * @param object|null $savedProduct      Ligne de mapping (SELECT de syncProduct())
     * @return bool
     * @since 2.6.2
     */
    private function isUnlinkedChildMapping($dolibarrProductId, $savedProduct)
    {
        if (!is_object($savedProduct) || empty($savedProduct->fk_product_parent) || (int) $savedProduct->fk_product_parent <= 0) {
            return false;
        }
        $sql = "SELECT 1 FROM " . MAIN_DB_PREFIX . "product_attribute_combination"
            . " WHERE fk_product_child = " . (int) $dolibarrProductId . " LIMIT 1";
        $resql = $this->db->query($sql);
        if (!$resql) {
            // Lecture impossible : ne pas conclure « délié » (un faux positif ferait taire un vrai produit) ;
            // les autres garde-fous (clause de sélection) restent en place.
            $this->log("isUnlinkedChildMapping - lecture des combinaisons impossible pour le produit #" . (int) $dolibarrProductId . " : " . $this->db->lasterror(), LOG_ERR);
            return false;
        }
        $hasCombination = ($this->db->num_rows($resql) > 0);
        $this->db->free($resql);
        return !$hasCombination;
    }

    /**
     * Balayage de cycle (hotfix 2.6.2, D1) : la clause d'exclusion du cron écarte les enfants déliés AVANT
     * syncProduct() — handleUnlinkedChild() n'est donc jamais atteint par le cron. Ce balayage pose le
     * marqueur `variant_repair_status = 2` sur toutes les lignes « parent > 0 sans combinaison » de
     * l'entité (fk_store conditionnel §14) quand Dolibarr fait foi pour les produits (flux produit
     * `dolibarr_to_shopify` exclusif pour la boutique courante), et journalise en LOG_WARNING, UNE fois par
     * cycle, leur nombre et leurs refs (bornées). En `both` / `shopify_to_dolibarr` : journal seul, aucun
     * marqueur (vrai enfant jamais lié, réparable). Anti-jointure (LEFT JOIN) : MySQL refuse une sous-requête
     * sur la table mise à jour (erreur 1093). Aucune suppression, `fk_product_parent` et `shopifyVariantId`
     * conservés.
     *
     * @return int Nombre d'enfants déliés trouvés (0 si aucun ou erreur)
     * @since 2.6.2
     */
    private function markUnlinkedChildren()
    {
        $storeId = (int) $this->shopifyApi->getStoreId();
        $table = MAIN_DB_PREFIX . $this->table_element;
        $where = " WHERE p.entity = " . (int) $this->entity . " AND p.fk_product_parent > 0 AND pac.rowid IS NULL";
        if ($storeId > 0) {
            $where .= " AND p.fk_store = " . $storeId;
        }
        $join = " LEFT JOIN " . MAIN_DB_PREFIX . "product_attribute_combination pac ON pac.fk_product_child = p.fk_product";

        // Re-liaison (L2) : une ligne marquée 2 dont le produit a de nouveau une combinaison n'est plus
        // « déliée » — marqueur remis à 0 (idempotent ; jointure interne, pas de sous-requête sur la table
        // mise à jour : MySQL erreur 1093 ; entity + fk_store conditionnel §14).
        $reset = "UPDATE " . $table . " p INNER JOIN " . MAIN_DB_PREFIX . "product_attribute_combination pac2"
            . " ON pac2.fk_product_child = p.fk_product SET p.variant_repair_status = 0"
            . " WHERE p.entity = " . (int) $this->entity . " AND p.variant_repair_status = 2";
        if ($storeId > 0) {
            $reset .= " AND p.fk_store = " . $storeId;
        }
        if (!$this->db->query($reset)) {
            $this->log("markUnlinkedChildren - remise à 0 des enfants re-liés impossible : " . $this->db->lasterror(), LOG_ERR);
        }

        $sql = "SELECT p.fk_product, pr.ref FROM " . $table . " p" . $join
            . " LEFT JOIN " . MAIN_DB_PREFIX . "product pr ON pr.rowid = p.fk_product" . $where
            . " ORDER BY p.fk_product";
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("markUnlinkedChildren - lecture impossible : " . $this->db->lasterror(), LOG_ERR);
            return 0;
        }
        $count = (int) $this->db->num_rows($resql);
        $refs = array();
        $unlinkedProductIds = array();
        while ($obj = $this->db->fetch_object($resql)) {
            // Toutes les lignes entrent dans l'empreinte ; 10 refs seulement pour le message.
            $unlinkedProductIds[] = (int) $obj->fk_product;
            if (count($refs) < 10) {
                $refs[] = ($obj->ref !== null && $obj->ref !== '') ? $obj->ref : ('#' . (int) $obj->fk_product);
            }
        }
        $this->db->free($resql);
        // Nom par boutique : nom déclaré dans doli2shopStoreScopedConstantNames() : toute modification de la base se fait aux deux endroits (garde StoreScopedConstantsRegistryGuardTest).
        $fingerprintConstName = 'DOLI2SHOP_UNLINKED_CHILDREN_FP_' . $storeId;
        if ($count === 0) {
            // Lecture RÉUSSIE à 0 enfant : l'empreinte est effacée (une réapparition sera signalée).
            // false (lecture en échec) != null (constante absente) : après un échec, on tente quand même
            // l'effacement (idempotent) pour qu'une empreinte périmée ne taise pas une réapparition identique.
            if ($this->readUnlinkedChildrenFingerprint($fingerprintConstName) !== null) {
                $this->deleteUnlinkedChildrenFingerprint($fingerprintConstName);
            }
            return 0;
        }

        try {
            $direction = $this->getSyncFlowPolicy()->getDirection(SyncFlowPolicy::FLOW_PRODUCT_UPDATE, $storeId);
        } catch (\Throwable $e) {
            $direction = '';
        }
        $marked = ($direction === 'dolibarr_to_shopify');
        if ($marked) {
            $update = "UPDATE " . $table . " p" . $join . " SET p.variant_repair_status = 2" . $where
                . " AND (p.variant_repair_status IS NULL OR p.variant_repair_status <> 2)";
            if (!$this->db->query($update)) {
                $this->log("markUnlinkedChildren - marquage variant_repair_status = 2 impossible : " . $this->db->lasterror(), LOG_ERR);
                $marked = false;
            }
        }

        $message = "importProducts - " . $count . " enfant(s) DÉLIÉ(S) de leur ancien parent (plus de déclinaison Dolibarr) écarté(s) de l'export"
            . ($marked ? " et marqué(s) variant_repair_status = 2" : " (aucun marqueur : Dolibarr n'est pas maître des produits)")
            . " : " . implode(', ', $refs) . ($count > count($refs) ? ' …' : '');

        // Empreinte de la situation (liste COMPLÈTE des fk_product + marquage) : le WARNING n'est émis que si
        // elle change OU si 24 h se sont écoulées depuis le dernier avertissement (rappel quotidien). La constante
        // porte « <empreinte>:<instant Unix du dernier avertissement> » ; une valeur sans « : » (empreinte seule)
        // = instant inconnu -> avertir. Empreinte illisible ou écriture en échec = comportement d'avant (WARNING).
        sort($unlinkedProductIds);
        $fingerprint = md5(implode(',', $unlinkedProductIds) . '|' . (int) $marked);
        $now = $this->getUnlinkedChildrenNow();
        $stored = $this->readUnlinkedChildrenFingerprint($fingerprintConstName);
        $storedFingerprint = null;
        $storedAt = null;
        // Seule la forme « <md5>[:<entier>] » est acceptée ; toute autre valeur = absente (on avertit).
        if (is_string($stored) && preg_match('/^([0-9a-f]{32})(?::(\d+))?$/', $stored, $storedParts)) {
            $storedFingerprint = $storedParts[1];
            $storedAt = isset($storedParts[2]) ? (int) $storedParts[2] : null;
        }
        $sameSituation = ($storedFingerprint === $fingerprint);
        // Instant inconnu, ou stocké dans le futur (horloge reculée) : rappel dû, sinon il serait tu indéfiniment.
        $reminderDue = ($storedAt === null || $now < $storedAt || $now - $storedAt >= 86400);
        if ($sameSituation && !$reminderDue) {
            $this->log($message . " (situation inchangée depuis le cycle précédent, avertissement non répété)", LOG_DEBUG);
        } else {
            $this->log($message . ($sameSituation ? " (rappel quotidien : situation inchangée)" : ''), LOG_WARNING);
            $this->writeUnlinkedChildrenFingerprint($fingerprintConstName, $fingerprint . ':' . $now);
        }

        return $count;
    }

    /**
     * Instant courant (secondes Unix) du balayage ; méthode protégée pour pouvoir simuler +24 h en test.
     *
     * @return int
     * @since 2.6.3
     */
    protected function getUnlinkedChildrenNow()
    {
        return time();
    }

    /**
     * Lit l'empreinte des enfants déliés (constante module de l'entité, lecture SQL directe comme
     * readRotationCounter() : `$conf->global` n'est pas rafraîchi entre boutiques). Constante technique non
     * déclarée dans `$this->const` ni purgée à la désinstallation (même précédent que le compteur de rotation).
     * Jamais bloquant.
     *
     * @param string $constName Nom de la constante
     * @return string|null|false Empreinte ; '' si la ligne existe sans valeur ; null si la lecture a réussi sans ligne ; false si la lecture a échoué
     * @since 2.6.3
     */
    private function readUnlinkedChildrenFingerprint($constName)
    {
        try {
            $resql = $this->db->query("SELECT value FROM " . MAIN_DB_PREFIX . "const WHERE name = '" . $this->db->escape($constName) . "' AND entity = " . (int) $this->entity);
            if (!$resql) {
                return false;
            }
            $row = $this->db->fetch_object($resql);
            $this->db->free($resql);
            if (is_object($row)) {
                // Ligne PRÉSENTE (même de valeur vide ou NULL) : distincte de « ligne absente » (null).
                return isset($row->value) ? (string) $row->value : '';
            }
            return null;
        } catch (\Throwable $e) {
            // Jamais bloquant : le WARNING sera émis comme avant.
            return false;
        }
    }

    /**
     * Écrit l'empreinte (constante non visible, entité explicite). Jamais bloquant.
     *
     * @param string $constName   Nom de la constante
     * @param string $fingerprint Valeur « <empreinte>:<instant> »
     * @return void
     * @since 2.6.3
     */
    private function writeUnlinkedChildrenFingerprint($constName, $fingerprint)
    {
        try {
            if (function_exists('dolibarr_set_const')) {
                $result = dolibarr_set_const($this->db, $constName, $fingerprint, 'chaine', 0, '', (int) $this->entity);
                if ($result <= 0) {
                    $this->log('ImportProducts::writeUnlinkedChildrenFingerprint - empreinte non persistée (' . $constName . ')', LOG_DEBUG);
                }
            }
        } catch (\Throwable $e) {
            // Jamais bloquant : au pire l'avertissement est répété.
        }
    }

    /**
     * Efface l'empreinte (retour à zéro enfant délié). Jamais bloquant.
     *
     * @param string $constName Nom de la constante
     * @return void
     * @since 2.6.3
     */
    private function deleteUnlinkedChildrenFingerprint($constName)
    {
        try {
            if (function_exists('dolibarr_del_const')) {
                dolibarr_del_const($this->db, $constName, (int) $this->entity);
            }
        } catch (\Throwable $e) {
            // Jamais bloquant.
        }
    }

    /**
     * Journal nominatif (une fois par cycle) et marqueur durable d'un enfant délié (hotfix 2.6.2, AC2).
     *
     * Le marqueur `variant_repair_status = 2` n'est posé QUE si Dolibarr fait foi pour les produits (flux
     * `dolibarr_to_shopify` exclusif pour cette boutique) : l'absence de combinaison y signifie « délié
     * volontairement ». En `both` / `shopify_to_dolibarr`, c'est aussi la signature d'un vrai enfant jamais
     * encore rattaché (cas d'origine de l'outil de réparation) : pas de marqueur, il reste réparable.
     * La ligne de mapping n'est NI supprimée NI vidée de son parent (la suppression le rendrait « non
     * mappé » : TYPE MISMATCH puis création d'un produit Shopify en doublon). Écriture idempotente.
     *
     * @param object $dolProduct  Produit Dolibarr
     * @param object $savedProduct Ligne de mapping
     * @return void
     * @since 2.6.2
     */
    private function handleUnlinkedChild($dolProduct, $savedProduct)
    {
        $productId = (int) $dolProduct->id;
        $storeId = (int) $this->shopifyApi->getStoreId();

        if (!isset(self::$unlinkedChildWarned[$productId])) {
            self::$unlinkedChildWarned[$productId] = true;
            $this->log("syncProduct - produit #" . $productId . " (" . $dolProduct->ref . ") : enfant DÉLIÉ de l'ancien parent #" . (int) $savedProduct->fk_product_parent
                . " (plus de déclinaison Dolibarr) — aucune synchro vers Shopify, le produit Shopify de l'ancien parent n'est pas touché", LOG_WARNING);
        }

        try {
            $direction = $this->getSyncFlowPolicy()->getDirection(SyncFlowPolicy::FLOW_PRODUCT_UPDATE, $storeId);
        } catch (\Throwable $e) {
            $direction = '';
        }
        if ($direction !== 'dolibarr_to_shopify') {
            return;
        }

        $sql = "UPDATE " . MAIN_DB_PREFIX . $this->table_element
            . " SET variant_repair_status = 2"
            . " WHERE fk_product = " . $productId
            . " AND entity = " . (int) $this->entity
            . " AND fk_product_parent > 0"
            . " AND (variant_repair_status IS NULL OR variant_repair_status <> 2)";
        if ($storeId > 0) {
            $sql .= " AND fk_store = " . $storeId;
        }
        if (!$this->db->query($sql)) {
            $this->log("handleUnlinkedChild - marquage variant_repair_status = 2 impossible pour le produit #" . $productId . " : " . $this->db->lasterror(), LOG_ERR);
        }
    }

    /**
     * SELECT du mapping lu par syncProduct() APRÈS le verrou 'pending' (un paramètre `?` : fk_product).
     * Extrait pour que le test d'intégration (R11) exécute EXACTEMENT cette requête contre un vrai moteur.
     *
     * R8 : `last_content_sync` et `llx_product.tms` sont lus en epoch PAR LE MOTEUR, dans la même requête
     * (même session SQL, même fuseau) — plus de strtotime() PHP sur une chaîne datetime, faux dès que le
     * fuseau de PHP diffère de celui de MySQL. S5 : `last_failed_at_unix` et `db_now_unix` (UNIX_TIMESTAMP(),
     * l'horloge du moteur) permettent de juger le délai de retentative sur la même horloge. (`SELECT *` conservé : les autres colonnes sont lues telles
     * quelles ; la sous-requête porte sur la clé primaire de llx_product.)
     *
     * @return string
     * @since 2.6.2
     */
    private function buildProductMappingSelectSql()
    {
        return "SELECT *, UNIX_TIMESTAMP(last_content_sync) AS last_content_sync_unix,
                      UNIX_TIMESTAMP(last_failed_at) AS last_failed_at_unix,
                      UNIX_TIMESTAMP() AS db_now_unix,
                      " . $this->buildPriceModifiedSinceFailureSelect() . " AS price_modified_since_failure,
                      (SELECT UNIX_TIMESTAMP(prod.tms) FROM " . MAIN_DB_PREFIX . "product prod
                       WHERE prod.rowid = " . MAIN_DB_PREFIX . $this->table_element . ".fk_product) AS product_tms_unix
               FROM " . MAIN_DB_PREFIX . $this->table_element . "
               WHERE fk_product = ? AND entity = " . (int)$this->entity
            . $this->buildMappingStoreReadScope() . $this->buildMappingStoreReadTail();
    }

    /**
     * S5 (d) : enregistre comme ÉCHEC une synchro interrompue — ligne `pending` dont le verrou a plus de
     * STALE_LOCK_MINUTES (cron tué ou plafonné par le délai du cron). last_failed_at = NOW(), failed_streak + 1,
     * message explicite ; le statut sera réécrit par le nouveau verrou, puis restauré en `failed` par
     * syncProduct() (le contenu n'est pas retenté dans le même cycle). N'affecte aucune ligne qui n'est pas dans
     * cet état (une seule requête, filtrée entity + fk_store conditionnel §14). Jamais bloquant.
     *
     * @param int $dolibarrProductId Produit Dolibarr
     * @return void
     * @since 2.6.2
     */
    private function recordInterruptedSyncAsFailure($dolibarrProductId)
    {
        try {
            $fkStore = (int) $this->shopifyApi->getStoreId();
            $sql = "UPDATE " . MAIN_DB_PREFIX . $this->table_element
                . " SET last_failed_at = NOW(), failed_streak = failed_streak + 1,"
                . " last_sync_error = 'Synchronisation precedente interrompue (verrou perime)'"
                . " WHERE fk_product = " . (int) $dolibarrProductId . " AND entity = " . (int) $this->entity
                . ($fkStore > 0 ? " AND fk_store = " . $fkStore : "")
                . " AND last_sync_status = 'pending' AND sync_lock IS NOT NULL"
                . " AND sync_lock < DATE_SUB(NOW(), INTERVAL " . (int) self::STALE_LOCK_MINUTES . " MINUTE)";
            $this->db->query($sql);
        } catch (\Throwable $e) {
            $this->log("recordInterruptedSyncAsFailure - " . $e->getMessage(), LOG_WARNING);
        }
    }

    /**
     * Instant courant du moteur SQL (`SELECT NOW()`), au format `Y-m-d H:i:s`, ou null s'il est illisible
     * (le repli est alors NOW() au moment de l'écriture — comportement antérieur, jamais un échec).
     *
     * @return string|null
     * @since 2.6.2
     */
    private function readDatabaseNow()
    {
        try {
            $resql = $this->db->query("SELECT NOW() AS db_now");
            if ($resql) {
                $row = $this->db->fetch_object($resql);
                if (is_object($row) && isset($row->db_now) && is_string($row->db_now)
                    && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row->db_now)) {
                    return $row->db_now;
                }
            }
        } catch (Exception $e) {
            // Jamais bloquant : repli sur NOW() à l'écriture.
        }
        return null;
    }

    /**
     * Expression SQL de l'instant à écrire dans last_content_sync : l'instant de DÉBUT de la synchro en
     * cours (R7) s'il a été capturé, sinon NOW(). Littéral validé par expression régulière : jamais une
     * valeur externe non contrôlée dans le SQL.
     *
     * @return string
     * @since 2.6.2
     */
    private function contentSyncStampSql()
    {
        if (is_string($this->contentSyncInstant) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $this->contentSyncInstant)) {
            return "'" . $this->contentSyncInstant . "'";
        }
        return "NOW()";
    }

    /**
     * Map variant products from Dolibarr to Shopify
     *
     * @param array $shopifyVariants Shopify variant nodes
     * @param array $dolVariants Dolibarr variant products
     * @param string $shopifyProductId Shopify product ID
     * @param int $parentProductId Dolibarr parent product ID
     * @return void
     */
    private function mapVariantsToShopify($shopifyVariants, $dolVariants, $shopifyProductId, $parentProductId)
    {
        // Note: We don't need a transaction here as this is called from syncProduct
        // which already has a transaction wrapper

        $this->log("Mapping " . count($shopifyVariants) . " Shopify variants to " . count($dolVariants) . " Dolibarr variants", LOG_DEBUG);

        // Create a mapping of Dolibarr variants by their SKU
        // AC4 (story variante-sans-correspondance-sku-ignoree-en-silence) : un seul test de SKU,
        // SkuVariantMatcher::normalizeSku() — null et '' toujours "pas de SKU".
        $dolVariantsBySku = [];
        foreach ($dolVariants as $variant) {
            $variantSku = SkuVariantMatcher::normalizeSku(isset($variant->ref) ? $variant->ref : null);
            if ($variantSku !== null) {
                $dolVariantsBySku[$variantSku] = $variant;
            }
        }

        // Map Shopify variants to Dolibarr variants
        foreach ($shopifyVariants as $shopifyVariant) {
            $shopifyVariantSku = SkuVariantMatcher::normalizeSku(isset($shopifyVariant->sku) ? $shopifyVariant->sku : null);
            if ($shopifyVariantSku !== null && isset($dolVariantsBySku[$shopifyVariantSku])) {
                $dolVariant = $dolVariantsBySku[$shopifyVariantSku];
                $shopifyVariantId = str_replace('gid://shopify/ProductVariant/', '', $shopifyVariant->id);
                
                // FIX: Issue #46 - Add validation for variant ID
                if (empty($shopifyVariantId)) {
                    $this->log("ERROR: Shopify variant ID is empty for variant " . $dolVariant->ref . "! This will cause mapping corruption.", LOG_ERR);
                    $this->log("Shopify variant debug: " . json_encode($shopifyVariant), LOG_ERR);
                    continue; // Skip this variant rather than corrupting the mapping
                }

                // Check if mapping already exists
                $sql = $this->buildVariantMappingSelectSql();
                $result = SqlUtils::executeQuery($this->db, $sql, "checking variant mapping", true, [(int)$dolVariant->id]);

                $variantMappingSuccess = false;
                
                if ($result && $this->db->num_rows($result) > 0) {
                    // UNIFIED: Use manageProductMapping to update existing variant mapping
                    $this->log("Updating existing variant mapping: " . $dolVariant->ref . " (" . $dolVariant->id . ") with Shopify ID: " . $shopifyProductId . " and variant ID: " . $shopifyVariantId, LOG_INFO);
                    $updateResult = $this->manageProductMapping($dolVariant->id, $shopifyProductId, $shopifyVariantId, $parentProductId, 'success', null, false);
                    if ($updateResult) {
                        $this->log("Updated mapping for variant: " . $dolVariant->ref . " (Shopify ID: " . $shopifyVariantId . ")", LOG_DEBUG);
                        $variantMappingSuccess = true;
                    } else {
                        $this->log("Failed to update mapping for variant: " . $dolVariant->ref, LOG_ERR);
                    }
                } else {
                    // Create new mapping
                    $this->log("Calling saveProductMapping for new variant: " . $dolVariant->ref . " (" . $dolVariant->id . ") with Shopify ID: " . $shopifyProductId . " and variant ID: " . $shopifyVariantId . " and parent ID: " . $parentProductId, LOG_INFO);
                    $saveResult = $this->saveProductMapping($dolVariant->id, $shopifyProductId, $shopifyVariantId, $parentProductId);
                    $this->log("saveProductMapping result for new variant: " . ($saveResult ? "Success" : "Failed"), LOG_INFO);
                    if ($saveResult) {
                        $this->log("Created mapping for variant: " . $dolVariant->ref . " (Shopify ID: " . $shopifyVariantId . ")", LOG_DEBUG);
                        $variantMappingSuccess = true;
                    }
                }
                
                // Release sync lock for variant based on mapping result
                if ($variantMappingSuccess) {
                    $this->manageProductMapping($dolVariant->id, null, null, null, 'success', null, true, false);
                    $this->log("Released sync lock for variant: " . $dolVariant->ref . " (success)", LOG_DEBUG);
                } else {
                    $this->manageProductMapping($dolVariant->id, null, null, null, 'failed', 'Failed to create/update variant mapping', true, false);
                    $this->log("Released sync lock for variant: " . $dolVariant->ref . " (failed)", LOG_DEBUG);
                }
            } else {
                $this->log("Could not match Shopify variant SKU: " . $shopifyVariant->sku, LOG_WARNING);
                // Note: No releaseSyncLock here as we don't have the Dolibarr variant ID
                // These unmatched variants will remain "pending" which is appropriate
            }
        }
    }

    /**
     * `MAX(llx_product.tms)` des déclinaisons d'un produit parent, en epoch calculé PAR LE MOTEUR (R8 : même
     * horloge que last_content_sync_unix). 0 s'il n'a aucune déclinaison. Extrait de checkProductNeedsUpdate()
     * (le délai de retentative après échec, S5, lit aussi cette valeur) : la requête reste UNE seule, testée
     * contre un vrai moteur par CronExportCandidatesSelectionIntegrationTest (S10).
     *
     * @param int $dolibarrProductId Produit parent
     * @return int Epoch (0 = aucune déclinaison)
     * @since 2.6.2
     */
    private function readMaxChildTimestamp($dolibarrProductId)
    {
        $sqlMaxChildModif = "SELECT MAX(p.tms) as max_child_tms, UNIX_TIMESTAMP(MAX(p.tms)) as max_child_tms_unix
                FROM " . MAIN_DB_PREFIX . "product p
                INNER JOIN " . MAIN_DB_PREFIX . "product_attribute_combination pac ON p.rowid = pac.fk_product_child
                WHERE pac.fk_product_parent = ?";
        $resultMaxChild = SqlUtils::executeQuery($this->db, $sqlMaxChildModif, "checking max child modification date for product " . $dolibarrProductId, true, [(int)$dolibarrProductId]);
        $maxChildTimestamp = 0;
        if ($resultMaxChild && $this->db->num_rows($resultMaxChild) > 0) {
            $rowMaxChild = $this->db->fetch_object($resultMaxChild);
            if (!empty($rowMaxChild->max_child_tms_unix)) {
                // R8 : epoch calculé par le moteur, même horloge que last_content_sync_unix.
                $maxChildTimestamp = (int) $rowMaxChild->max_child_tms_unix;
            } elseif (!empty($rowMaxChild->max_child_tms)) {
                $maxChildTimestamp = strtotime($rowMaxChild->max_child_tms);
            }
        }
        return $maxChildTimestamp;
    }

    /**
     * Le CONTENU de ce produit est-il en attente avant retentative après un échec (hotfix 2.6.2, S5) ?
     *
     * Délai croissant min(6 h, 1 h × 2^(failed_streak − 1)) depuis `last_failed_at`, levé si un PRIX du produit (ou
     * d'une de ses déclinaisons) a été modifié APRÈS l'échec (ECH-1 : une vente ne lève rien) et pas avant 1 h. Jugé sur
     * l'horloge du moteur (`db_now_unix`, `last_failed_at_unix`, `price_modified_since_failure` lus dans la même requête). Ne s'applique pas à une
     * synchro manuelle, qui force. Objet sans ces propriétés (mapping lu avant migration, stub ancien) : jamais en
     * attente (comportement antérieur). Ne bloque QUE le contenu : syncProduct() envoie quand même le stock.
     *
     * @param object $dolProduct    Produit Dolibarr
     * @param object $savedProduct  Mapping lu par buildProductMappingSelectSql()
     * @param bool   $isManualSync  true = synchronisation manuelle
     * @return bool
     * @since 2.6.2
     */
    private function isContentRetryBlocked($dolProduct, $savedProduct, $isManualSync = false)
    {
        if ($isManualSync || !property_exists($savedProduct, 'last_failed_at_unix')
            || $savedProduct->last_failed_at_unix === null || $savedProduct->last_failed_at_unix === '') {
            return false;
        }

        $lastFailed = (int) $savedProduct->last_failed_at_unix;
        $now = (property_exists($savedProduct, 'db_now_unix') && $savedProduct->db_now_unix !== null && $savedProduct->db_now_unix !== '')
            ? (int) $savedProduct->db_now_unix : time();
        $streak = property_exists($savedProduct, 'failed_streak') ? (int) $savedProduct->failed_streak : 0;
        $delaySeconds = self::computeFailedRetryDelayMinutes($streak) * 60;

        if (($now - $lastFailed) >= $delaySeconds) {
            return false;
        }

        // ECH-1 : levé SEULEMENT par un PRIX modifié après l'échec (signal calculé par le moteur, buildPriceModifiedSinceFailureSelect()),
        // et jamais avant le plancher. Une vente (tms bougé par un mouvement de stock) ne lève rien.
        if (($now - $lastFailed) >= self::FAILED_RETRY_LIFT_FLOOR_MINUTES * 60
            && property_exists($savedProduct, 'price_modified_since_failure') && (int) $savedProduct->price_modified_since_failure === 1) {
            return false;
        }

        $this->log("Product content retry delayed after failure (streak " . $streak . ", delay " . ($delaySeconds / 60) . " min): "
            . (isset($dolProduct->ref) ? $dolProduct->ref : $dolProduct->id), LOG_DEBUG);
        return true;
    }

    /**
     * Check if a product needs to be updated
     *
     * @param object $dolProduct Dolibarr product
     * @param object $savedProduct Saved product mapping
     * @param bool $isManualSync True if manual synchronization, false for automatic
     * @return bool True if update needed
     */
    private function checkProductNeedsUpdate($dolProduct, $savedProduct, $isManualSync = false)
    {
        // CORRECTION CRITIQUE : Utiliser date_modification au lieu de tms inexistant
        // L'objet Product de Dolibarr utilise date_modification (timestamp Unix)
        $dolTimestamp = !empty($dolProduct->date_modification) ? (int)$dolProduct->date_modification : 0;
        // R8 : quand le mapping a été lu avec `product_tms_unix` (UNIX_TIMESTAMP(llx_product.tms), moteur SQL),
        // la modification du produit se lit sur la MÊME horloge que last_content_sync_unix.
        if (property_exists($savedProduct, 'product_tms_unix') && $savedProduct->product_tms_unix !== null && $savedProduct->product_tms_unix !== '') {
            $dolTimestamp = (int) $savedProduct->product_tms_unix;
        }

        // Hotfix 2.6.2 : la référence « dernier contenu synchronisé » est `last_content_sync`, PAS `tms`.
        // Le mapping lu ici l'a été APRÈS le verrou 'pending' de syncProduct() ; or tms est en
        // `ON UPDATE CURRENT_TIMESTAMP` sur toute base migrée : ce verrou l'avait déjà ramené à NOW()
        // (écart de 0 s constaté 70 fois sur 70 dans le journal de production du 10/10/2026), si bien
        // que `date_modification > tms`, `MAX(tms enfants) > tms` et la règle des 24 h étaient
        // toujours fausses. Colonne absente de l'objet (mapping lu avant la migration, ou stub de
        // test ancien) : repli sur tms, comportement historique. Colonne présente mais NULL : aucune
        // synchro de contenu n'a jamais été enregistrée (ligne backfillée « modifiée depuis », ou
        // jamais synchronisée en contenu) → le produit DOIT être resynchronisé ; sans cela, une ligne
        // sélectionnée par le cron comme « modifiée » ne le serait jamais pour de bon (le verrou a déjà
        // effacé son statut 'success') et resterait en tête de file indéfiniment.
        // R8 : epoch lu PAR LE MOTEUR (`last_content_sync_unix`) de préférence à strtotime() PHP, qui
        // interprète la chaîne dans le fuseau de PHP, pas celui de la session SQL qui a écrit la valeur.
        $contentNeverSynced = false;
        if (property_exists($savedProduct, 'last_content_sync_unix')) {
            if ($savedProduct->last_content_sync_unix === null || $savedProduct->last_content_sync_unix === '') {
                $contentNeverSynced = true;
                $shopifyTimestamp = 0;
            } else {
                $shopifyTimestamp = (int) $savedProduct->last_content_sync_unix;
            }
        } elseif (property_exists($savedProduct, 'last_content_sync')) {
            if ($savedProduct->last_content_sync === null || $savedProduct->last_content_sync === '') {
                $contentNeverSynced = true;
                $shopifyTimestamp = 0;
            } else {
                $shopifyTimestamp = strtotime($savedProduct->last_content_sync);
            }
        } else {
            $shopifyTimestamp = strtotime($savedProduct->tms);
        }

        // Get current timestamp
        $currentTimestamp = time();

        // En mode manuel, forcer la synchronisation
        if ($isManualSync) {
            $this->log("Manual sync mode: forcing synchronization. Dolibarr timestamp: $dolTimestamp, Shopify timestamp: $shopifyTimestamp", LOG_DEBUG);
            return true;  // Force la synchronisation en mode manuel
        }

        if ($contentNeverSynced) {
            $this->log("Automatic sync mode: no content sync recorded (last_content_sync NULL) for product " . $dolProduct->id . " — content sync required", LOG_DEBUG);
            return true;
        }

        // FIX v2.4.1 (hotfix prod) : une déclinaison (enfant) modifiée après la dernière synchro de contenu
        // — désactivation tosell=0, renommage, prix — est un changement de CONTENU du produit
        // parent qui doit déclencher une resync complète. Seule une resync de contenu (productSet)
        // retire les variantes tosell=0 côté Shopify (cf. l.1979-1985). Sans ce check, on ne
        // comparait QUE la date de modification du parent : une déclinaison désactivée seule
        // (parent inchangé) n'était donc jamais retirée de Shopify.
        $maxChildTimestamp = $this->readMaxChildTimestamp($dolProduct->id);
        $childNeedsUpdate = $maxChildTimestamp > $shopifyTimestamp;

        // Check if last Shopify update was more than 24 hours ago (automatic mode only)
        $twentyFourHours = 24 * 60 * 60; // 24 hours in seconds
        $isOlderThan24h = ($currentTimestamp - $shopifyTimestamp) > $twentyFourHours;

        $this->log("Automatic sync mode: Dolibarr timestamp: $dolTimestamp, Shopify timestamp: $shopifyTimestamp, Max child timestamp: $maxChildTimestamp, Current timestamp: $currentTimestamp, Older than 24h: $isOlderThan24h, Child needs update: " . ($childNeedsUpdate ? 'Yes' : 'No'), LOG_DEBUG);

        return $dolTimestamp > $shopifyTimestamp || $childNeedsUpdate || $isOlderThan24h;
    }

    /**
     * Check if product sync is locked to prevent concurrent synchronizations
     *
     * @param int $productId Dolibarr product ID
     * @return bool True if product is locked, false otherwise
     */
    private function isSyncLocked($productId)
    {
        // BH-M3 (lot 4) : l'âge du verrou est calculé PAR LE MOTEUR (même horloge et même fuseau que celui qui a écrit
        // `sync_lock = NOW()`), jamais par strtotime()/time() en PHP : un fuseau PHP différent de celui de la session SQL
        // décalerait l'âge de plusieurs heures (verrou vivant jugé expiré -> synchro concurrente ; ou l'inverse).
        $sql = "SELECT sync_lock, (UNIX_TIMESTAMP() - UNIX_TIMESTAMP(sync_lock)) AS sync_lock_age_seconds FROM " . MAIN_DB_PREFIX . $this->table_element . "
                WHERE fk_product = ? AND entity = " . (int)$this->entity;
        $result = SqlUtils::executeQuery($this->db, $sql, "checking sync lock", true, [(int)$productId]);

        if ($result && $this->db->num_rows($result) > 0) {
            $obj = $this->db->fetch_object($result);
            if ($obj->sync_lock) {
                $lockExpireTime = self::STALE_LOCK_MINUTES * 60; // 5 minutes lock
                $lockAgeSeconds = (isset($obj->sync_lock_age_seconds) && $obj->sync_lock_age_seconds !== null && $obj->sync_lock_age_seconds !== '')
                    ? (int) $obj->sync_lock_age_seconds : $lockExpireTime; // âge illisible : traité comme expiré (comportement antérieur : jamais de verrou éternel)

                if ($lockAgeSeconds < $lockExpireTime) {
                    $this->log("Product " . $productId . " is locked for sync (locked at: " . $obj->sync_lock . ")", LOG_WARNING);
                    return true;
                }
                // Lock expired, will be released automatically
                $this->log("Sync lock expired for product " . $productId . ", proceeding with sync", LOG_DEBUG);
            }
        }
        return false;
    }


    /**
     * Unified function to manage llx_doli2shop_products table
     * Handles creation, updates, status management, and timestamp logic
     * Story 47-3: fk_store inclus dans WHERE UPDATE + INSERT + cascade variantes.
     *
     * @param int $dolibarrId Dolibarr product ID
     * @param string $shopifyId Shopify product ID (can be TEMP_LOCK_* for initial sync)
     * @param string|null $shopifyVariantId Shopify variant ID (null for parent products)
     * @param int|null $dolibarrParentId Parent product ID for variants (null for simple/parent products)
     * @param string|null $status Sync status: 'success', 'failed', 'pending', 'skipped'
     * @param string|null $errorMessage Error message (only for 'failed' status)
     * @param bool $releaseLock Whether to release the sync lock
     * @param bool $isParentWithVariants Whether this is a parent product with variants (triggers cascade update)
     * @param bool $contentSynced true = ce succès provient d'une synchro de CONTENU réelle (productSet
     *             exécuté) → `last_content_sync` (référence « dernier contenu synchronisé », lue par
     *             checkProductNeedsUpdate(), la règle des 24 h et les requêtes de sélection du cron) est
     *             rafraîchie, ainsi que tms. false = succès stock-only → ni l'une ni l'autre.
     *             ⚠️ Hotfix 2.6.2 : `tms` N'EST PAS une référence fiable. Sur toute base migrée c'est un
     *             `TIMESTAMP ... ON UPDATE CURRENT_TIMESTAMP` (update_2.1.5_2.1.6.sql) : n'importe quel
     *             UPDATE de la ligne — dont le verrou 'pending' posé par syncProduct() AVANT la décision —
     *             le ramène à NOW(). Le commentaire d'origine (FIX v2.4.1), qui affirmait que `$contentSynced
     *             = false` protégeait tms, était FAUX : seule `last_content_sync` (sans ON UPDATE) est stable.
     * @param bool $keepFailureState true = rétablissement du statut `failed` après une passe « stock seul » d'une
     *             ligne dont le CONTENU est en attente avant retentative (S5) : ni last_failed_at, ni failed_streak,
     *             ni le message d'erreur ne sont touchés (le verrou 'pending' n'a changé que le statut).
     *             Hotfix 2.6.2 (S12) — état d'échec : écrit (last_failed_at = NOW(), failed_streak + 1) à CHAQUE
     *             passage en `failed` hors rétablissement ; remis à NULL / 0 UNIQUEMENT par un succès de CONTENU
     *             (`success` avec $contentSynced = true) : un succès « stock seul » ne répare pas un échec de contenu
     *             et le laisse en place, sinon le délai de retentative serait annulé par le premier envoi de stock.
     *             Statut `skipped` (S6) : last_stock_sync = NOW() est estampillé pour que la ligne quitte la tête
     *             de la rotation du stock (une ligne ignorée mais jamais estampillée y resterait indéfiniment).
     *             BH-M2 : le rétablissement `failed` ($keepFailureState) l'estampille aussi.
     * @param bool $stampStockSync false = un envoi de stock a été TENTÉ (et a échoué) : ni `skipped` ni le
     *             rétablissement `failed` n'estampillent alors last_stock_sync (ECH-3). Défaut true.
     * @return bool Success/failure
     */
    private function manageProductMapping($dolibarrId, $shopifyId = null, $shopifyVariantId = null,
                                        $dolibarrParentId = null, $status = null, $errorMessage = null, $releaseLock = false, $isParentWithVariants = false, $contentSynced = true, $keepFailureState = false, $stampStockSync = true)
    {
        try {
            $updateClauses = [];
            $params = [];

            // Story 47-3 : rowid boutique courante (0 = chemin historique)
            $fkStore = (int)$this->shopifyApi->getStoreId();

            // Handle Shopify IDs if provided
            if ($shopifyId !== null) {
                $cleanShopifyId = str_replace('gid://shopify/Product/', '', $shopifyId);
                if (empty($cleanShopifyId) || $cleanShopifyId === '' || $cleanShopifyId === '0') {
                    $this->log("ERROR: Cannot save mapping with empty or invalid Shopify Product ID for Dolibarr ID: " . $dolibarrId, LOG_ERR);
                    return false;
                }
                $updateClauses[] = "shopifyProductId = ?";
                $params[] = $cleanShopifyId;
            }

            if ($shopifyVariantId !== null) {
                $cleanVariantId = '';
                if (!empty($shopifyVariantId)) {
                    $cleanVariantId = str_replace('gid://shopify/ProductVariant/', '', $shopifyVariantId);
                    if (empty($cleanVariantId) || $cleanVariantId === '0') {
                        $this->log("WARNING: Invalid Shopify Variant ID provided for Dolibarr ID: " . $dolibarrId, LOG_WARNING);
                        $cleanVariantId = '';
                    }
                }
                $updateClauses[] = "shopifyVariantId = ?";
                $params[] = $cleanVariantId;
            }

            // Handle parent ID
            if ($dolibarrParentId !== null) {
                $updateClauses[] = "fk_product_parent = ?";
                $params[] = (int)$dolibarrParentId;
            }

            // Handle status - with special logic for 'success'
            if ($status !== null) {
                $updateClauses[] = "last_sync_status = ?";
                $params[] = $status;

                // CRITICAL: Manage sync lock based on status
                if (in_array($status, ['success', 'failed', 'skipped'])) {
                    // Final statuses: release the lock
                    $updateClauses[] = "sync_lock = NULL";
                } elseif ($status === 'pending') {
                    // Pending status: activate the lock with timestamp
                    $updateClauses[] = "sync_lock = NOW()";
                }

                // CRITICAL: Only update tms on 'success' status AND when it's a real content sync
                // (FIX v2.4.1 hotfix : un succès stock-only ne doit PAS rafraîchir tms)
                // Hotfix 2.6.2 : last_content_sync (SANS ON UPDATE) est la vraie référence « dernier
                // contenu synchronisé » — écrite sous exactement la même condition, et uniquement ici
                // (jamais par le verrou 'pending', le stock seul, skipped, failed).
                if ($status === 'success' && $contentSynced) {
                    $updateClauses[] = "tms = NOW()";
                    // R7 : instant de DÉBUT de synchro (contentSyncStampSql()), pas NOW() de fin.
                    $updateClauses[] = "last_content_sync = " . $this->contentSyncStampSql();
                }

                // R4/S5/S12 : état d'échec du CONTENU. Écrit à chaque passage en `failed` (horodatage + compteur
                // d'échecs consécutifs, qui pilote le délai croissant avant retentative), remis à zéro UNIQUEMENT
                // par un succès de CONTENU. Un succès stock seul le laisse en place ; un rétablissement de statut
                // ($keepFailureState) n'y touche pas.
                if ($status === 'failed' && !$keepFailureState) {
                    $updateClauses[] = "last_failed_at = NOW()";
                    $updateClauses[] = "failed_streak = failed_streak + 1";
                } elseif ($status === 'success' && $contentSynced) {
                    $updateClauses[] = "last_failed_at = NULL";
                    $updateClauses[] = "failed_streak = 0";
                }

                // S6 : une sortie `skipped` estampille last_stock_sync (sortie de la tête de la rotation du stock).
                // BH-M2 : idem pour le rétablissement `failed` ($keepFailureState) d'une retentative de contenu bloquée.
                // ECH-3 : SEULEMENT si aucun envoi de stock n'a été tenté ($stampStockSync = false sinon) : un envoi tenté
                // puis échoué n'est pas « traité », il doit rester dû à la cadence normale.
                if ($stampStockSync && ($status === 'skipped' || ($status === 'failed' && $keepFailureState))) {
                    $updateClauses[] = "last_stock_sync = NOW()";
                }

                // Handle error message
                if ($status === 'failed' && $errorMessage !== null && !$keepFailureState) {
                    $updateClauses[] = "last_sync_error = ?";
                    $params[] = $errorMessage;
                } elseif ($status === 'success') {
                    // Clear error on success
                    $updateClauses[] = "last_sync_error = NULL";
                }
            }

            // Handle explicit sync lock release (for cases where we just want to release without status change)
            if ($releaseLock) {
                $updateClauses[] = "sync_lock = NULL";
            }

            if (empty($updateClauses)) {
                $this->log("No updates to perform for product " . $dolibarrId, LOG_DEBUG);
                return true;
            }

            // Determine WHERE clause based on variant presence
            // Story 47-3 : inclure fk_store dans le WHERE pour n'affecter QUE les mappings
            // de cette boutique (isole boutique A de boutique B).
            // IMPORTANT (rétrocompat) : en chemin historique/fallback (fkStore=0), NE PAS filtrer
            // sur fk_store — sinon les lignes déjà backfillées (fk_store>0) ne seraient pas
            // matchées et provoqueraient un INSERT en doublon. fkStore=0 ⇒ comportement pré-47-3.
            $whereClause = "fk_product = ? AND entity = ?";
            $whereParams = [(int)$dolibarrId, (int)$this->entity];
            if ($fkStore > 0) {
                $whereClause .= " AND fk_store = ?";
                $whereParams[] = $fkStore;
            }

            if ($shopifyVariantId !== null && !empty($cleanVariantId ?? '')) {
                // For variants, target specific variant
                $whereClause .= " AND shopifyVariantId = ?";
                $whereParams[] = $cleanVariantId;
            } elseif ($releaseLock && $shopifyId === null) {
                // Special case: releasing lock without Shopify IDs - update any record for this product
                // This handles the case where we just want to release the lock
                // No additional WHERE clause needed - will update the first matching record
            } else {
                // For parent products, target records with empty variant ID
                $whereClause .= " AND (shopifyVariantId = '' OR shopifyVariantId IS NULL)";
            }

            // Try UPDATE first (for existing records)
            $sql = "UPDATE " . MAIN_DB_PREFIX . $this->table_element . "
                    SET " . implode(", ", $updateClauses) . "
                    WHERE " . $whereClause;

            $allParams = array_merge($params, $whereParams);

            $this->log("Executing UPDATE: " . $sql . " with params: " . json_encode($allParams), LOG_DEBUG);

            $result = SqlUtils::executeQuery($this->db, $sql, "updating product mapping", true, $allParams, 5);
            $affectedRows = $this->db->affected_rows($result);

            // If no rows affected and we have Shopify IDs, create new record
            if ($affectedRows == 0 && $shopifyId !== null) {
                // Verrou advisory MySQL (Story cle-unique-doli2shop-products-null-fk-product-parent,
                // AC1) : la course porte sur l'ABSENCE de ligne (check-then-act UPDATE -> SELECT
                // COUNT -> INSERT ci-dessous, sans transaction ni SELECT ... FOR UPDATE) — même
                // mécanisme et même motivation que
                // ShopifyWebhooks::createWebhookWithDatabase() (class/shopifywebhooks.class.php:1550) :
                // rien à verrouiller par lock de ligne (gap locks InnoDB, subtils, source de
                // deadlocks). Nom scopé par produit ET boutique — jamais un verrou global qui
                // sérialiserait tous les produits entre eux ; l'entité est ajoutée automatiquement
                // par CronHelperTrait::buildCronLockName().
                $lockName = 'product_map_' . (int)$dolibarrId . '_' . $fkStore;
                // Timeout 3s : ni bloquant indéfiniment (timeout=0, défaut de la méthode, ferait
                // échouer la quasi-totalité des courses réelles — elles se jouent en quelques
                // dizaines de ms), ni instantané. Suffisant pour laisser le gagnant de la course
                // terminer son propre INSERT (opération unique, rapide) sans bloquer un
                // webhook/CRON au-delà d'un délai perceptible ; cohérent avec le précédent
                // ShopifyWebhooks (borné à 5s max selon le budget restant).
                $lockTimeout = 3;

                if (!$this->acquireCronLock($lockName, $lockTimeout)) {
                    // AC1 : JAMAIS de skip silencieux — un verrou non obtenu doit remonter comme un
                    // échec explicite, sinon un mapping produit ne serait jamais créé, sans aucune
                    // trace (plus grave que le doublon d'origine que ce correctif ferme).
                    $this->log("manageProductMapping - Verrou non acquis pour fk_product=" . $dolibarrId
                        . " fk_store=" . $fkStore . " (entity=" . $this->entity . ") : abandon"
                        . " (course avec un autre appelant, verrou déjà détenu au-delà du timeout de "
                        . $lockTimeout . "s)", LOG_ERR);
                    return false;
                }

                try {
                    // Re-vérification SOUS verrou (le perdant de la course n'est pas un échec) :
                    // CRITICAL: Check if a record already exists for this product to prevent duplicates
                    // Story 47-3 : filtre sur fk_store (isoler les mappings par boutique) — conditionné
                    // à fkStore>0 (fkStore=0 = legacy/fallback → pas de filtre, comportement pré-47-3)
                    $checkSql = "SELECT COUNT(*) as count FROM " . MAIN_DB_PREFIX . $this->table_element .
                               " WHERE fk_product = ? AND entity = ?";
                    $checkParams = [(int)$dolibarrId, (int)$this->entity];
                    if ($fkStore > 0) {
                        $checkSql .= " AND fk_store = ?";
                        $checkParams[] = $fkStore;
                    }

                    // For variants, also check parent ID to allow multiple variants of same parent
                    if ($dolibarrParentId !== null) {
                        $checkSql .= " AND fk_product_parent = ?";
                        $checkParams[] = (int)$dolibarrParentId;
                    } else {
                        // For simple products, ensure no record exists regardless of parent status
                        $checkSql .= " AND (fk_product_parent IS NULL OR fk_product_parent = 0)";
                    }

                    $checkResult = SqlUtils::executeQuery($this->db, $checkSql, "checking product mapping existence", false, $checkParams);
                    if ($checkResult) {
                        $row = $this->db->fetch_object($checkResult);
                        if ($row && $row->count > 0) {
                            $this->log("Product mapping already exists for Dolibarr ID " . $dolibarrId . " (fk_store=" . $fkStore . ") - skipping INSERT to prevent duplicate", LOG_WARNING);
                            return true; // Don't fail, just skip the duplicate creation
                        }
                    }

                    // For INSERT, always use default tms (CURRENT_TIMESTAMP) unless status is 'success'
                    // Story 47-3 : inclure fk_store dans l'INSERT
                    // FIX v2.4.1 : idem UPDATE, tms=NOW() explicite réservé au succès de contenu
                    // Hotfix 2.6.2 : idem pour last_content_sync (écrite avec tms, sous la même condition).
                    if ($status === 'success' && $contentSynced) {
                        $insertSql = "INSERT INTO " . MAIN_DB_PREFIX . $this->table_element .
                                   " (fk_product, entity, fk_store, shopifyProductId, shopifyVariantId, fk_product_parent, last_sync_status, tms, last_content_sync) " .
                                   "VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), " . $this->contentSyncStampSql() . ")";
                    } elseif ($status === 'failed' && !$keepFailureState) {
                        // S12 : une ligne CRÉÉE directement en échec porte aussi l'état d'échec (premier échec),
                        // sinon le délai de retentative ne s'appliquerait pas à elle.
                        $insertSql = "INSERT INTO " . MAIN_DB_PREFIX . $this->table_element .
                                   " (fk_product, entity, fk_store, shopifyProductId, shopifyVariantId, fk_product_parent, last_sync_status, last_failed_at, failed_streak, last_sync_error) " .
                                   "VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), 1, ?)";
                    } else {
                        // Let tms use the default CURRENT_TIMESTAMP from table definition
                        $insertSql = "INSERT INTO " . MAIN_DB_PREFIX . $this->table_element .
                                   " (fk_product, entity, fk_store, shopifyProductId, shopifyVariantId, fk_product_parent, last_sync_status) " .
                                   "VALUES (?, ?, ?, ?, ?, ?, ?)";
                    }

                    $insertParams = [
                        (int)$dolibarrId,
                        (int)$this->entity,
                        $fkStore,
                        $cleanShopifyId,
                        $cleanVariantId ?? '',
                        $dolibarrParentId ? (int)$dolibarrParentId : null,
                        $status ?? 'pending'
                    ];
                    if ($status === 'failed' && !$keepFailureState) {
                        // 2.6.3 : le message d'échec accompagne la ligne créée directement en échec (comme l'UPDATE).
                        $insertParams[] = $errorMessage;
                    }

                    $this->log("Executing INSERT: " . $insertSql . " with params: " . json_encode($insertParams), LOG_DEBUG);

                    try {
                        $result = SqlUtils::executeQuery($this->db, $insertSql, "inserting product mapping", true, $insertParams, 5);
                        $affectedRows = 1; // INSERT success
                    } catch (Exception $insertException) {
                        // AC3 : lire lasterrno() IMMÉDIATEMENT dans le catch — rien d'autre n'a
                        // requêté $this->db entre l'échec et ici (SqlUtils::executeQuery lève dès que
                        // $db->query() échoue, sans requête intermédiaire). DoliDB normalise l'errno
                        // MySQL/MariaDB 1062 en la chaîne 'DB_ERROR_RECORD_ALREADY_EXISTS'
                        // (core/db/mysqli.class.php, vérifié sur Dolibarr 18/23/24) — jamais l'entier
                        // 1062 brut, que DoliDB ne renvoie jamais.
                        if ($this->db->lasterrno() === 'DB_ERROR_RECORD_ALREADY_EXISTS') {
                            // Absorption : un appelant concurrent a gagné la course entre notre
                            // re-vérification et notre INSERT (fenêtre résiduelle, ex. un tiers non
                            // couvert par ce verrou). Traiter comme "déjà existant" : appliquer nos
                            // propres données sur la ligne survivante plutôt que perdre l'écriture.
                            // LOG_DEBUG seulement : une fois ce correctif en place, ce n'est plus une
                            // anomalie mais la confirmation que le filet de secours a joué.
                            $this->log("manageProductMapping - Collision absorbée (DB_ERROR_RECORD_ALREADY_EXISTS)"
                                . " pour fk_product=" . $dolibarrId . " fk_store=" . $fkStore
                                . " : mapping déjà créé par un appel concurrent, mise à jour de la ligne existante", LOG_DEBUG);

                            $retryResult = SqlUtils::executeQuery($this->db, $sql, "updating product mapping after absorbed duplicate", false, $allParams, 1);
                            $result = true;
                            $affectedRows = $retryResult ? $this->db->affected_rows($retryResult) : 0;
                        } else {
                            // Toute autre erreur remonte comme avant (pas de masquage).
                            throw $insertException;
                        }
                    }
                } finally {
                    // Libération garantie sur TOUS les chemins de sortie (succès, skip, exception).
                    $this->releaseCronLock($lockName);
                }
            }

            if ($result) {
                $operation = $status ? " with status '$status'" : "";
                $this->log("Product mapping updated successfully for Dolibarr ID " . $dolibarrId . $operation . " (affected rows: " . $affectedRows . ")", LOG_INFO);

                // CRITICAL: Update variants in cascade when parent product status changes
                // Story 47-3 : cascade filtrée par fk_store (ne touche que les variantes de CETTE boutique)
                if ($status !== null && $dolibarrParentId === null && $isParentWithVariants) {
                    // This is a parent product with variants - execute cascade update in the same transaction
                    $this->log("Executing cascade update for variants of parent product " . $dolibarrId . " to status: " . $status . " (fk_store=" . $fkStore . ")", LOG_INFO);

                    // Prepare variant status update clauses
                    $variantUpdateClauses = ["last_sync_status = ?"];
                    $variantParams = [$status];

                    // CRITICAL: Manage sync lock based on status
                    if (in_array($status, ['success', 'failed', 'skipped'])) {
                        // Final statuses: release the lock
                        $variantUpdateClauses[] = "sync_lock = NULL";
                    } elseif ($status === 'pending') {
                        // Pending status: activate the lock with timestamp
                        $variantUpdateClauses[] = "sync_lock = NOW()";
                    }

                    // Only update TMS on 'success' status (FIX v2.4.1 : idem parent, pas en stock-only)
                    if ($status === 'success' && $contentSynced) {
                        $variantUpdateClauses[] = "tms = NOW()";
                        $variantUpdateClauses[] = "last_content_sync = " . $this->contentSyncStampSql();
                    }

                    // R4/S5/S12 : idem parent.
                    if ($status === 'failed' && !$keepFailureState) {
                        $variantUpdateClauses[] = "last_failed_at = NOW()";
                        $variantUpdateClauses[] = "failed_streak = failed_streak + 1";
                    } elseif ($status === 'success' && $contentSynced) {
                        $variantUpdateClauses[] = "last_failed_at = NULL";
                        $variantUpdateClauses[] = "failed_streak = 0";
                    }

                    // Handle error message
                    if ($status === 'failed' && $errorMessage !== null && !$keepFailureState) {
                        $variantUpdateClauses[] = "last_sync_error = ?";
                        $variantParams[] = $errorMessage;
                    } elseif ($status === 'success') {
                        // Clear error on success
                        $variantUpdateClauses[] = "last_sync_error = NULL";
                    }

                    // Update all variants of this parent in the same transaction
                    // Story 47-3 : filtre fk_store pour ne pas toucher les variantes d'une autre boutique
                    // (conditionné fkStore>0 ; fkStore=0 = legacy/fallback → pas de filtre, pré-47-3)
                    $variantSql = "UPDATE " . MAIN_DB_PREFIX . $this->table_element . "
                                 SET " . implode(", ", $variantUpdateClauses) . "
                                 WHERE fk_product_parent = ? AND entity = ?";

                    $variantParams[] = (int)$dolibarrId;
                    $variantParams[] = (int)$this->entity;
                    if ($fkStore > 0) {
                        $variantSql .= " AND fk_store = ?";
                        $variantParams[] = $fkStore;
                    }

                    $this->log("Executing variant cascade UPDATE: " . $variantSql . " with params: " . json_encode($variantParams), LOG_DEBUG);

                    $variantResult = SqlUtils::executeQuery($this->db, $variantSql, "updating variants status from parent", true, $variantParams, 5);
                    $variantAffectedRows = $this->db->affected_rows($variantResult);

                    if ($variantResult) {
                        $this->log("Successfully updated " . $variantAffectedRows . " variants to status '" . $status . "' from parent " . $dolibarrId . " (fk_store=" . $fkStore . ")", LOG_INFO);
                    } else {
                        $this->log("Failed to update variants status from parent " . $dolibarrId, LOG_ERR);
                    }
                }

                return true;
            } else {
                $this->log("Failed to update product mapping for Dolibarr ID " . $dolibarrId, LOG_ERR);
                return false;
            }

        } catch (Exception $e) {
            $this->log("Exception in manageProductMapping: " . $e->getMessage(), LOG_ERR);
            return false;
        }
    }



    /**
     * Save product mapping between Dolibarr and Shopify
     * @deprecated Use manageProductMapping() instead
     *
     * @param int $dolibarrId Dolibarr product ID
     * @param string $shopifyId Shopify product ID
     * @param string $shopifyVariantId Shopify variant ID (optional)
     * @param int $dolibarrParentId Parent product ID for variants (optional)
     * @return bool Success status
     */
    private function saveProductMapping($dolibarrId, $shopifyId, $shopifyVariantId = null, $dolibarrParentId = null)
    {
        // Use the unified function with 'pending' status by default (will only update tms on success)
        return $this->manageProductMapping($dolibarrId, $shopifyId, $shopifyVariantId, $dolibarrParentId, 'pending', null, false);
    }

    /**
     * Update timestamp for product mapping
     * @deprecated Use manageProductMapping() with 'success' status instead
     *
     * @param int $dolibarrId Dolibarr product ID
     * @param string $shopifyId Shopify product ID
     * @param string $shopifyVariantId Shopify variant ID (optional)
     * @return bool Success status
     */
    private function updateProductTimestamp($dolibarrId, $shopifyId, $shopifyVariantId = null)
    {
        // Use the unified function with 'success' status to update timestamp
        return $this->manageProductMapping($dolibarrId, $shopifyId, $shopifyVariantId, null, 'success', null, false);
    }

    /**
     * Get product sell status (handle both status and tosell properties)
     *
     * @param object $product Product object
     * @return bool True if product is for sale, false otherwise
     */
    private function getProductStatus($product)
    {
        // Debug logging
        $this->log("DEBUG getProductStatus for product: " . ($product->ref ?? 'unknown'), LOG_DEBUG);
        $this->log("  - status property: " . (isset($product->status) ? var_export($product->status, true) : "NOT SET"), LOG_DEBUG);
        $this->log("  - tosell property: " . (isset($product->tosell) ? var_export($product->tosell, true) : "NOT SET"), LOG_DEBUG);

        // Check if we have the status property (from Product::fetch)
        if (isset($product->status) && $product->status !== null && $product->status !== '') {
            $result = ($product->status == 1 || $product->status == '1');
            $this->log("  - Using status property, result: " . ($result ? "ACTIVE" : "DRAFT") . " (value type: " . gettype($product->status) . ")", LOG_DEBUG);
            return $result;
        }

        // Fallback to tosell property (from SQL query)
        if (isset($product->tosell) && $product->tosell !== null && $product->tosell !== '') {
            $result = ($product->tosell == 1 || $product->tosell == '1');
            $this->log("  - Using tosell property, result: " . ($result ? "ACTIVE" : "DRAFT") . " (value type: " . gettype($product->tosell) . ")", LOG_DEBUG);
            return $result;
        }

        // If both are empty/null, default to true (treat as "En vente")
        $this->log("Warning: No sell status found for product " . ($product->ref ?? 'unknown') . ", defaulting to En vente", LOG_WARNING);
        return true;
    }

    /**
     * AC2 (Story 58-5) : décide si la CRÉATION d'un produit sur Shopify doit être ignorée parce
     * que l'option DOLI2SHOP_SYNC_PRODUCTS_ONLY_ACTIVE est active et que le produit est hors
     * vente côté Dolibarr (tosell=0 / status=0). Réutilise getProductStatus() — ne duplique
     * jamais la logique status/tosell.
     *
     * ⚠️ INVARIANT (AC3) : cette méthode ne doit JAMAIS être appelée quand $isUpdate === true.
     * Le filtre porte sur la création uniquement — un produit déjà mappé qui passe hors vente
     * doit continuer d'être synchronisé et basculé en DRAFT sur Shopify, exactement comme
     * aujourd'hui. Le seul appelant légitime est syncProduct(), gardé par `if (!$isUpdate)`.
     *
     * @param object $dolProduct Dolibarr product object (Product ou stub compatible en test)
     * @return bool true = ne pas créer ce produit sur Shopify (skip)
     */
    private function shouldSkipInactiveProductCreation($dolProduct)
    {
        if (empty($this->config->sync_products_only_active) || $this->config->sync_products_only_active != 1) {
            return false;
        }

        return !$this->getProductStatus($dolProduct);
    }

    /**
     * AC5 (Story 58-5) : efface le marqueur offsale_action_status='archived' quand le produit
     * repasse "En vente" côté Dolibarr, afin qu'il ne réapparaisse plus jamais comme "déjà
     * traité" par OffSaleProductsService s'il repasse un jour hors vente.
     *
     * Décision Dev (58-5, AC5) : UPDATE ciblé plutôt qu'un paramètre supplémentaire sur
     * manageProductMapping() — cette méthode a déjà ~7 appelants existants dans ce fichier ;
     * étendre sa signature pour cette seule colonne, utilisée par UN SEUL appelant (ce
     * garde-fou), aurait un risque d'oubli sur un appelant existant hors de proportion avec le
     * bénéfice. Un UPDATE ciblé, filtré entity + fk_store conditionnel (invariant §14
     * CLAUDE.dolibarr.md), est plus sûr et localisé.
     *
     * @param int $productId Dolibarr product rowid
     * @return void
     */
    private function clearOffsaleActionStatus($productId)
    {
        $fkStore = (int) $this->shopifyApi->getStoreId();

        $sql = "UPDATE " . MAIN_DB_PREFIX . $this->table_element .
               " SET offsale_action_status = NULL" .
               " WHERE fk_product = ? AND entity = ?";
        $params = [(int) $productId, (int) $this->entity];
        if ($fkStore > 0) {
            $sql .= " AND fk_store = ?";
            $params[] = $fkStore;
        }

        SqlUtils::executeQuery($this->db, $sql, "clearing offsale_action_status for product " . $productId, false, $params);
    }

    /**
     * Texte d'un refus local, traduit (5 langues, clés `doli2shop.lang`) avec repli français si la traduction
     * est indisponible (CRON sans $langs, clé absente). Les arguments sont des `%s` positionnels.
     *
     * @param string $key      Clé de langue
     * @param string $fallback Repli (format sprintf)
     * @param mixed  ...$args  Arguments
     * @return string
     * @since 2.6.2
     */
    private function localRefusalText($key, $fallback, ...$args)
    {
        global $langs;
        if (is_object($langs) && method_exists($langs, 'transnoentitiesnoconv')) {
            try {
                if (method_exists($langs, 'load')) {
                    $langs->load('doli2shop');
                }
                $translated = $langs->transnoentitiesnoconv($key, ...$args);
                if (is_string($translated) && $translated !== '' && $translated !== $key && strpos($translated, $key) === false) {
                    return $translated;
                }
            } catch (\Throwable $e) {
                // repli
            }
        }
        return vsprintf($fallback, $args);
    }

    /**
     * Refus LOCAL d'un produit (hotfix 2.6.2) : consigné pour le rapport de synchronisation manuelle, journalisé
     * en LOG_ERR, puis exception — syncProduct() la rattrape et passe par manageProductMapping(..., 'failed', message)
     * (délai d'échec de la story famine : last_failed_at / failed_streak, sans consommer d'appel Shopify).
     *
     * @param object $dolProduct Produit Dolibarr
     * @param string $message    Message nominatif
     * @return void
     * @throws Exception Toujours
     * @since 2.6.2
     */
    private function refuseProductLocally($dolProduct, $message)
    {
        $this->productRefusals[(string) $dolProduct->ref] = $message;
        $this->log("prepareProductData - " . $message, LOG_ERR);
        throw new Exception($message);
    }

    /**
     * Base du prix envoyé à Shopify pour la boutique de cette instance (2.6.6) : lit le réglage `shop.taxesIncluded` de LA
     * boutique (cache de processus dans ShopifyApi). `true` -> 'TTC' (comportement historique, inchangé) ; `false` -> 'HT'.
     * Lecture impossible (réseau, 429/5xx, erreur GraphQL, valeur non booléenne) -> le produit est REFUSÉ pour ce cycle
     * (refuseProductLocally : `failed` + délai d'échec, aucun productSet, retenté automatiquement) : jamais de TTC ni de HT
     * deviné, jamais de prix omis. Point de substitution des tests.
     *
     * @param object $dolProduct Produit Dolibarr (référence pour le message de refus)
     * @return string 'TTC' ou 'HT'
     * @throws Exception Réglage illisible (refus local)
     * @since 2.6.6
     */
    protected function resolvePriceBasis($dolProduct)
    {
        try {
            $taxesIncluded = $this->shopifyApi->getShopTaxesIncluded();
        } catch (\Throwable $e) {
            $taxesIncluded = null;
        }
        if ($taxesIncluded === true) {
            return 'TTC';
        }
        if ($taxesIncluded === false) {
            $this->log("prepareProductData - price basis: HT (shop prices exclude taxes) for " . $dolProduct->ref, LOG_DEBUG);
            return 'HT';
        }
        $this->refuseProductLocally($dolProduct, $this->localRefusalText(
            'ProductPriceBasisUnreadableRefusal',
            "Produit %s refusé avant envoi : le réglage de prix de la boutique Shopify (prix TTC ou hors taxes) n'a pas pu être lu, le module ne peut donc pas savoir s'il doit envoyer le prix TTC ou HT. Le produit sera retenté automatiquement lors d'un prochain passage.",
            $dolProduct->ref
        ));
        // Inatteignable : refuseProductLocally() lève toujours. Si elle cessait de lever, jamais de prix deviné.
        throw new \LogicException('resolvePriceBasis - refuseProductLocally() must throw');
    }

    /**
     * Prix HT à envoyer pour une source (produit ou déclinaison) : appelle la fonction pure et journalise ses constats
     * (niveau absent, TVA invalide, option « prioriser les prix TTC » sans effet en HT).
     *
     * @param object $source     Produit ou déclinaison Dolibarr
     * @param int    $priceLevel Niveau de prix configuré
     * @param bool   $isService  Service (prix 0 autorisé)
     * @return float Prix HT (non arrondi)
     * @since 2.6.6
     */
    private function computeHtPriceForSource($source, $priceLevel, $isService)
    {
        $notes = array();
        $multiPrices = (bool) getDolGlobalInt('PRODUIT_MULTIPRICES');
        $price = self::computeShopifyPriceHt($source, (int) $priceLevel, $multiPrices, (bool) $isService, $notes);
        if (!empty($this->config->price_priority_ttc)) {
            $this->log("Price priority ignored in HT mode for " . $source->ref, LOG_DEBUG);
        }
        if (in_array('level_not_found', $notes, true)) {
            $this->log($source->ref . " price level " . (int) $priceLevel . " not found, using standard price", LOG_WARNING);
        }
        if (in_array('invalid_vat', $notes, true)) {
            $this->log($source->ref . " invalid VAT rate (missing or not finite), TTC-to-HT conversion done with a 0% rate", LOG_WARNING);
        }
        $this->log($source->ref . " HT price (price basis HT): " . $price, LOG_DEBUG);
        return $price;
    }

    /**
     * Prix HT à envoyer à une boutique Shopify réglée « prix hors taxes » (2.6.6). Fonction PURE : aucune E/S, aucun journal
     * (les constats sont rendus dans `$notes`). Prix unique ou niveau 0 : `price` (HT Dolibarr) > 0, sinon `price_ht`, sinon
     * `price_ttc / (1 + TVA)`. Multiprix (niveau >= 1) : `multiprices[niveau]` (HT), sinon `multiprices_ttc[niveau] / (1 + TVA du
     * niveau)` (`multiprices_tva_tx[niveau]`, sinon `tva_tx`), sinon prix standard (note `level_not_found`). `price_level_N`
     * (base inconnue) et l'option « prioriser les prix TTC » ne sont PAS utilisés en HT. Service : prix 0 autorisé. TVA non
     * numérique ou <= -100 : traitée comme 0 (note `invalid_vat`). Toute entrée est forcée en float (aucun TypeError).
     * Compatible PHP 7.4.
     *
     * @param object $source     Objet Product (ou déclinaison) : price, price_ht, price_ttc, tva_tx, multiprices, multiprices_ttc, multiprices_tva_tx
     * @param int    $priceLevel Niveau de prix configuré
     * @param bool   $multiPrices Mode multiprix Dolibarr actif
     * @param bool   $isService  Service : prix 0 autorisé
     * @param array<int,string> $notes Constats (rempli par référence) : 'level_not_found', 'invalid_vat'
     * @return float Prix HT, non arrondi
     * @since 2.6.6
     */
    public static function computeShopifyPriceHt($source, $priceLevel, $multiPrices, $isService, &$notes = array())
    {
        $allowZeroPrice = (bool) $isService;
        $priceLevel = (int) $priceLevel;
        $productVat = self::sanitizeVatRateForHt(isset($source->tva_tx) ? $source->tva_tx : 0, $notes);

        if ($multiPrices && $priceLevel > 0) {
            if (isset($source->multiprices) && is_array($source->multiprices) && isset($source->multiprices[$priceLevel])
                && ((float) $source->multiprices[$priceLevel] > 0 || $allowZeroPrice)) {
                return (float) $source->multiprices[$priceLevel];
            }
            if (isset($source->multiprices_ttc) && is_array($source->multiprices_ttc) && isset($source->multiprices_ttc[$priceLevel])
                && ((float) $source->multiprices_ttc[$priceLevel] > 0 || $allowZeroPrice)) {
                $levelVat = $productVat;
                $rawLevelVat = isset($source->tva_tx) ? $source->tva_tx : null;
                if (isset($source->multiprices_tva_tx) && is_array($source->multiprices_tva_tx) && isset($source->multiprices_tva_tx[$priceLevel])) {
                    $rawLevelVat = $source->multiprices_tva_tx[$priceLevel];
                    $levelVat = self::sanitizeVatRateForHt($rawLevelVat, $notes);
                }
                self::noteMissingVatForTtcSource($rawLevelVat, $notes);
                return (float) $source->multiprices_ttc[$priceLevel] / (1 + $levelVat / 100);
            }
            $notes[] = 'level_not_found';
        }

        // Prix standard (prix unique, niveau 0, ou repli quand le niveau est absent)
        if (isset($source->price) && (float) $source->price > 0) {
            return (float) $source->price;
        }
        if (isset($source->price_ht) && (float) $source->price_ht > 0) {
            return (float) $source->price_ht;
        }
        if (isset($source->price_ttc) && (float) $source->price_ttc > 0) {
            self::noteMissingVatForTtcSource(isset($source->tva_tx) ? $source->tva_tx : null, $notes);
            return (float) $source->price_ttc / (1 + $productVat / 100);
        }
        return 0.0; // service (ou produit sans prix) : 0 autorisé comme avant
    }

    /**
     * Le HT est dérivé d'un TTC : une TVA ABSENTE (null, '', false, propriété absente) est signalée (note `invalid_vat`,
     * donc LOG_WARNING) alors que la valeur reste 0 % (repli inchangé) : sans TVA le « HT » n'est qu'un TTC.
     *
     * @param mixed $rawVat Taux brut utilisé pour la conversion
     * @param array<int,string> $notes Constats (par référence)
     * @return void
     * @since 2.6.6
     */
    private static function noteMissingVatForTtcSource($rawVat, &$notes)
    {
        if ($rawVat === null || $rawVat === '' || $rawVat === false) {
            $notes[] = 'invalid_vat';
        }
    }

    /**
     * Taux de TVA exploitable pour une conversion TTC -> HT : numérique et > -100, sinon 0 (note `invalid_vat`).
     *
     * @param mixed $rawVat   Taux brut
     * @param array<int,string> $notes Constats (par référence)
     * @return float Taux en %
     * @since 2.6.6
     */
    private static function sanitizeVatRateForHt($rawVat, &$notes)
    {
        if ($rawVat === null || $rawVat === '' || $rawVat === false) {
            return 0.0;
        }
        if (!is_numeric($rawVat) || !is_finite((float) $rawVat) || (float) $rawVat <= -100) {
            $notes[] = 'invalid_vat';
            return 0.0;
        }
        return (float) $rawVat;
    }

    /**
     * Refus du cycle de contenu quand le titre Shopify ne peut pas être lu (« Synchroniser les descriptions » désactivé) :
     * le titre Dolibarr n'est JAMAIS envoyé à sa place. Journalise en LOG_WARNING (référence, ID Shopify, boutique : jamais le
     * libellé Dolibarr), consigne le message pour le rapport de synchro manuelle, DEMANDE le nettoyage du mapping (produit
     * absent de Shopify : le helper sonde lui-même, aucune sonde ici) puis lève une exception que syncProduct() rattrape.
     * Le `catch` de syncProduct() corrige `productRefusals[ref]` selon le verdict du helper.
     *
     * @param object $dolProduct       Produit Dolibarr
     * @param string $shopifyProductId ID Shopify du produit mappé
     * @return void
     * @throws Exception Toujours
     * @since 2.6.3
     */
    private function refuseTitleUnreadable($dolProduct, $shopifyProductId)
    {
        $message = $this->localRefusalText(
            'ProductTitleUnreadableRefusal',
            "Produit %s : mise à jour du contenu refusée, le titre du produit Shopify %s n'a pas pu être lu "
            . "(l'option « Synchroniser les descriptions » est désactivée, le module ne doit donc pas le renommer). "
            . "Nouvel essai automatique après le délai d'attente. Aucune donnée Shopify n'a été modifiée.",
            (string) $dolProduct->ref,
            (string) $shopifyProductId
        );
        $this->pendingGoneProductCleanup = array(
            'dolibarrProductId' => (int) $dolProduct->id,
            'shopifyProductId' => (string) $shopifyProductId,
            'source' => 'prepareProductData',
            'ref' => (string) $dolProduct->ref,
        );
        $this->productRefusals[(string) $dolProduct->ref] = $message;
        $this->log('ImportProducts::prepareProductData - titre Shopify illisible, mise à jour du contenu refusée (produit '
            . $dolProduct->ref . ', produit Shopify ' . $shopifyProductId . ', boutique ' . $this->getMappingStoreId() . ')', LOG_WARNING);
        throw new Exception($message);
    }

    /**
     * Rattachement par recherche : `productSet` supprime-t-il des variantes Shopify ? Hypothèse H11 (procédure T0 des
     * webhooks, `webhooks-relais-T0-procedure-boutique-test.md`) : tant qu'elle n'est pas confirmée sur une boutique de
     * test, une variante Shopify n'est CONSERVÉE que si son SKU ET son n-uplet d'options correspondent à ceux d'une
     * variante du payload (règle prudente). Passer à true (rapprochement par n-uplet d'options seul) n'est permis
     * qu'avec un résultat H11 consigné.
     */
    const ATTACH_MATCH_BY_OPTION_TUPLE = false;

    /** Identifiant provisoire de la ligne `failed` posée par un refus de premier rattachement (traité comme TEMP_LOCK_*). */
    const ATTACH_REFUSED_PLACEHOLDER_ID = 'TEMP_LOCK_attach_refused';

    /** @var bool Refus de premier rattachement en cours de propagation vers le catch de syncProduct() (2.6.3) */
    private $firstAttachRefused = false;

    /** Nombre maximal de SKU nommés dans le message stocké (la liste complète va au journal). */
    const ATTACH_MESSAGE_MAX_SKUS = 10;

    /**
     * Normalise une chaîne de comparaison de rattachement : trim + casse ignorée.
     *
     * @param mixed $value Valeur
     * @return string
     * @since 2.6.3
     */
    private static function normalizeAttachToken($value)
    {
        $value = trim((string) $value);
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    /**
     * Normalise un SKU pour la comparaison de rattachement : EXACTEMENT SkuVariantMatcher::normalizeSku() (trim seul,
     * casse respectée, vide = « pas de SKU »), la règle que le module applique partout ailleurs (rapprochement du stock,
     * rapport des variantes non appariées). Choix assumé, plus strict que les noms et valeurs d'options (comparés sans
     * casse) : un SKU qui ne diffère que par la casse n'est PAS le même pour le module, donc la variante est comptée
     * « retirée » (refus) plutôt que conservée sur une égalité que le reste du module refuse.
     *
     * @param mixed $sku SKU brut
     * @return string SKU normalisé, '' si absent
     * @since 2.6.3
     */
    private static function normalizeAttachSku($sku)
    {
        $normalized = SkuVariantMatcher::normalizeSku($sku);
        return $normalized === null ? '' : $normalized;
    }

    /**
     * Clé canonique d'un n-uplet d'options (paires nom/valeur normalisées, triées par nom).
     *
     * @param array $pairs Liste de [nom, valeur]
     * @return string
     * @since 2.6.3
     */
    private static function buildAttachTupleKey(array $pairs)
    {
        $keys = array();
        foreach ($pairs as $pair) {
            $keys[] = self::normalizeAttachToken($pair[0]) . "\x1f" . self::normalizeAttachToken($pair[1]);
        }
        sort($keys, SORT_STRING);
        return implode("\x1e", $keys);
    }

    /**
     * Comparateur PUR (sans accès base ni API) du premier rattachement : que supprimerait un `productSet` portant
     * `$payloadVariants` / `$payloadOptionNames` sur un produit Shopify décrit par `$shopifyVariants` / `$shopifyOptionNames` ?
     *
     * Règle (clé = SKU ET n-uplet d'options, décision du 19/10/2026) : une variante Shopify est conservée si son SKU
     * non vide (trim, casse RESPECTÉE comme SkuVariantMatcher::normalizeSku()) ET son n-uplet d'options (trim, casse ignorée) sont ceux d'une MÊME variante du
     * payload. Avec $matchByOptionTuple (H11 confirmée), le n-uplet seul suffit. Une option Shopify dont le nom
     * (trim, casse ignorée) n'est pas dans le payload est retirée.
     *
     * @param array $shopifyVariants   [['id','sku','options' => [['name','value'],…]],…]
     * @param array $shopifyOptionNames Noms des options Shopify
     * @param array $payloadVariants    Variantes du payload productSet (`sku`, `optionValues` => [['optionName','name'],…])
     * @param array $payloadOptionNames Noms des options du payload (`productOptions`)
     * @param bool  $matchByOptionTuple Rapprochement par n-uplet seul (H11 confirmée)
     * @return array{removedVariants:array,removedOptions:array,matched:int}
     * @since 2.6.3
     */
    public static function compareVariantsForAttach(array $shopifyVariants, array $shopifyOptionNames, array $payloadVariants, array $payloadOptionNames, $matchByOptionTuple = false)
    {
        $payloadTuples = array();
        $payloadSkuTuples = array();
        foreach ($payloadVariants as $payloadVariant) {
            $pairs = array();
            foreach ((array) ($payloadVariant['optionValues'] ?? array()) as $optionValue) {
                $pairs[] = array($optionValue['optionName'] ?? '', $optionValue['name'] ?? '');
            }
            $tupleKey = self::buildAttachTupleKey($pairs);
            $payloadTuples[$tupleKey] = true;
            $sku = self::normalizeAttachSku($payloadVariant['sku'] ?? '');
            if ($sku !== '') {
                $payloadSkuTuples[$sku][$tupleKey] = true;
            }
        }

        $removedVariants = array();
        $matched = 0;
        foreach ($shopifyVariants as $shopifyVariant) {
            $pairs = array();
            $labels = array();
            foreach ((array) ($shopifyVariant['options'] ?? array()) as $option) {
                $pairs[] = array($option['name'] ?? '', $option['value'] ?? '');
                $labels[] = trim((string) ($option['name'] ?? '')) . '=' . trim((string) ($option['value'] ?? ''));
            }
            $tupleKey = self::buildAttachTupleKey($pairs);
            $sku = self::normalizeAttachSku($shopifyVariant['sku'] ?? '');
            if ($matchByOptionTuple) {
                $kept = isset($payloadTuples[$tupleKey]);
            } else {
                $kept = ($sku !== '' && isset($payloadSkuTuples[$sku][$tupleKey]));
            }
            if ($kept) {
                $matched++;
            } else {
                $removedVariants[] = array(
                    'sku' => trim((string) ($shopifyVariant['sku'] ?? '')),
                    'options' => implode(', ', $labels),
                    'id' => (string) ($shopifyVariant['id'] ?? ''),
                );
            }
        }

        $payloadNames = array();
        foreach ($payloadOptionNames as $payloadOptionName) {
            $payloadNames[self::normalizeAttachToken($payloadOptionName)] = true;
        }
        $removedOptions = array();
        foreach ($shopifyOptionNames as $shopifyOptionName) {
            if (!isset($payloadNames[self::normalizeAttachToken($shopifyOptionName)])) {
                $removedOptions[] = trim((string) $shopifyOptionName);
            }
        }

        return array('removedVariants' => $removedVariants, 'removedOptions' => $removedOptions, 'matched' => $matched);
    }

    /**
     * SKU « retirés » qui ne diffèrent d'un SKU de l'envoi que par la casse (F4, message de refus).
     *
     * @param array $removedVariants Variantes Shopify retirées (`sku`)
     * @param array $payloadVariants Variantes du payload (`sku`)
     * @return string[] Phrases « SKU Shopify « x » / SKU Dolibarr « X » »
     * @since 2.6.3
     */
    private static function findCaseOnlySkuDifferences(array $removedVariants, array $payloadVariants)
    {
        $pairs = array();
        foreach ($removedVariants as $removedVariant) {
            $shopifySku = self::normalizeAttachSku($removedVariant['sku'] ?? '');
            if ($shopifySku === '') {
                continue;
            }
            foreach ($payloadVariants as $payloadVariant) {
                $dolibarrSku = self::normalizeAttachSku($payloadVariant['sku'] ?? '');
                if ($dolibarrSku !== '' && $dolibarrSku !== $shopifySku && self::normalizeAttachToken($dolibarrSku) === self::normalizeAttachToken($shopifySku)) {
                    $pairs[] = "SKU Shopify « " . $shopifySku . " » / SKU Dolibarr « " . $dolibarrSku . " »";
                    break;
                }
            }
        }
        return $pairs;
    }

    /**
     * Garde du PREMIER rattachement par recherche (2.6.3) : lit les variantes et options du produit Shopify retrouvé, les
     * compare au payload et REFUSE (exception => `failed`, aucun `productSet`) si l'envoi en supprimerait. Lecture en
     * échec = « inconnu » = refus. Dérogation sans écran : constante DOLI2SHOP_ALLOW_DESTRUCTIVE_SKU_ATTACH = 1 (portée :
     * toute l'entité) — la lecture est alors faite quand même (pour journaliser) et son échec ne bloque pas.
     *
     * Messages en français littéral (aucun changement d'écran en 2.6.3 : clé 5 langues reportée en 2.7.0).
     *
     * @param object      $dolProduct       Produit Dolibarr
     * @param string      $shopifyProductId ID du produit Shopify retrouvé
     * @param array       $productData      Payload prépareProductData() (`variants`, `productOptions`)
     * @param string|null $matchType        Type de correspondance de la recherche (journal)
     * @return void
     * @throws Exception Refus du rattachement
     * @since 2.6.3
     */
    private function guardFirstAttachment($dolProduct, $shopifyProductId, array $productData, $matchType)
    {
        // Lue comme le reste de la classe (DISABLE_AUTO_CLEANUP, AUTO_CLEANUP_MAX_PER_DAY : getDolGlobalInt() sur l'entité
        // courante du contexte, jamais d'entité passée à la main) ; portée = l'entité (limite assumée 2.6.3).
        $allowOverride = (getDolGlobalInt('DOLI2SHOP_ALLOW_DESTRUCTIVE_SKU_ATTACH') == 1);
        $storeId = (int) $this->shopifyApi->getStoreId();
        $context = "produit " . $dolProduct->ref . ", produit Shopify " . $shopifyProductId
            . ", stratégie " . ($matchType ?? 'inconnue') . ", boutique " . $storeId;
        $overrideName = 'DOLI2SHOP_ALLOW_DESTRUCTIVE_SKU_ATTACH';

        $read = $this->shopifyApi->readProductVariantsForAttach($shopifyProductId);
        if (!is_array($read) || ($read['status'] ?? 'unknown') !== 'ok'
            || !isset($read['variants']) || !is_array($read['variants']) || !isset($read['optionNames']) || !is_array($read['optionNames'])) {
            if ($allowOverride) {
                $this->log("ImportProducts::syncProduct - Rattachement : lecture des variantes Shopify impossible, suppression autorisée par réglage "
                    . $overrideName . " (" . $context . ")", LOG_WARNING);
                return;
            }
            if (is_array($read) && ($read['reason'] ?? '') === 'page_cap') {
                // Plafond de pages atteint : le même produit donnera le même résultat à chaque cycle.
                $message = "Rattachement refusé : le produit Shopify " . $shopifyProductId . " a plus de "
                    . (ShopifyApi::ATTACH_READ_MAX_PAGES * 250) . " variantes, elles ne peuvent pas toutes être lues. Ce refus ne se résoudra pas seul :"
                    . " corrigez le produit côté Shopify, ou posez DOLI2SHOP_ALLOW_DESTRUCTIVE_SKU_ATTACH = 1 pour que Dolibarr écrase quand même."
                    . " Aucune variante Shopify n'a été modifiée.";
            } else {
                $message = "Rattachement refusé : lecture des variantes du produit Shopify " . $shopifyProductId
                    . " impossible, nouvel essai au prochain cycle. Aucune variante Shopify n'a été modifiée.";
            }
            $this->refuseAttachment($dolProduct, $message, "Rattachement refusé, lecture des variantes impossible (" . $context . ")");
        }

        $payloadOptionNames = array();
        foreach ((array) ($productData['productOptions'] ?? array()) as $payloadOption) {
            $payloadOptionNames[] = $payloadOption['name'] ?? '';
        }
        $diff = self::compareVariantsForAttach(
            $read['variants'],
            $read['optionNames'],
            (array) ($productData['variants'] ?? array()),
            $payloadOptionNames,
            self::ATTACH_MATCH_BY_OPTION_TUPLE
        );

        $removedVariants = $diff['removedVariants'];
        $removedOptions = $diff['removedOptions'];
        if (empty($removedVariants) && empty($removedOptions)) {
            $this->log("ImportProducts::syncProduct - Rattaché par " . ($matchType ?? 'recherche') . " : " . $diff['matched']
                . " variante(s) rapprochée(s) (" . $context . ")", LOG_INFO);
            return;
        }

        $describe = function ($removedVariant) {
            return ($removedVariant['sku'] !== '' ? $removedVariant['sku'] : '(sans SKU)')
                . ($removedVariant['options'] !== '' ? ' [' . $removedVariant['options'] . ']' : '');
        };
        $allDescriptions = array_map($describe, $removedVariants);
        $listedDescriptions = array_slice($allDescriptions, 0, self::ATTACH_MESSAGE_MAX_SKUS);
        $listed = implode(', ', $listedDescriptions);
        if (count($allDescriptions) > count($listedDescriptions)) {
            $listed .= ' … ' . (count($allDescriptions) - count($listedDescriptions)) . ' autres';
        }
        $optionsPart = empty($removedOptions) ? '' : " Option(s) Shopify retirée(s) : " . implode(', ', $removedOptions) . '.';
        // F4 : un SKU Shopify qui ne diffère d'un SKU de l'envoi que par la casse est « retiré » (la casse compte pour le module,
        // SkuVariantMatcher::normalizeSku()) : le dire, sinon le refus ressemble à une erreur de comparaison.
        $casePairs = self::findCaseOnlySkuDifferences($removedVariants, (array) ($productData['variants'] ?? array()));
        if (!empty($casePairs)) {
            $optionsPart .= " La casse des SKU compte : " . implode(' ; ', array_slice($casePairs, 0, self::ATTACH_MESSAGE_MAX_SKUS)) . '.';
        }

        if ($allowOverride) {
            $this->log("ImportProducts::syncProduct - Rattachement : suppression autorisée par réglage " . $overrideName . " — "
                . count($removedVariants) . " variante(s) Shopify supprimée(s) : " . implode(', ', $allDescriptions)
                . (empty($removedOptions) ? '' : " ; option(s) retirée(s) : " . implode(', ', $removedOptions)) . " (" . $context . ")", LOG_WARNING);
            return;
        }

        $message = "Rattachement refusé : " . count($removedVariants) . " variante(s) Shopify seraient supprimées (produit Shopify "
            . $shopifyProductId . ") : " . $listed . "." . $optionsPart
            . " Ces variantes sont absentes de l'envoi (hors vente ou non envoyées dans Dolibarr, SKU ou options différents)."
            . " Corrigez Shopify ou Dolibarr, ou posez " . $overrideName . " = 1 pour que Dolibarr écrase quand même.";
        $this->refuseAttachment($dolProduct, $message, "Rattachement refusé : " . count($removedVariants) . " variante(s) Shopify seraient supprimées : "
            . implode(', ', $allDescriptions) . (empty($removedOptions) ? '' : " ; option(s) retirée(s) : " . implode(', ', $removedOptions)) . " (" . $context . ")");
    }

    /**
     * Refus du rattachement : consigné pour le rapport de synchronisation manuelle, WARNING détaillé au journal, puis
     * exception (syncProduct() passe par son catch : rollback + `failed` + délai croissant, aucun productSet).
     *
     * @param object $dolProduct   Produit Dolibarr
     * @param string $message      Message stocké (borné)
     * @param string $logDetail    Détail complet journalisé
     * @return void
     * @throws Exception Toujours
     * @since 2.6.3
     */
    private function refuseAttachment($dolProduct, $message, $logDetail)
    {
        $this->productRefusals[(string) $dolProduct->ref] = $message;
        $this->firstAttachRefused = true;
        $this->log("ImportProducts::syncProduct - " . $logDetail, LOG_WARNING);
        throw new Exception($message);
    }

    /**
    * Prepare product data for productSet mutation
    *
    * @param Product $dolProduct Dolibarr product object
    * @param array $variants Dolibarr product variants
    * @param string $tags Product tags
    * @param string $shopifyProductId Shopify product ID (optional for update)
    * @param array $strategy Synchronization strategy (optional)
    * @return array Product data for GraphQL mutation
    */
    protected function prepareProductData($dolProduct, $variants = [], $tags = '', $shopifyProductId = null, $syncOptions = null)
    {
        global $conf;

        // On travaille toujours avec des objets Product maintenant
        $productId = $dolProduct->id;

        // 2.6.6 : base du prix envoyé ('TTC' ou 'HT'), résolue UNE fois, EN TÊTE (avant toute lecture Shopify : titre, options,
        // mapping), seulement si la synchro des prix est active pour la boutique (sinon aucune lecture `shop`).
        $priceBasis = $this->isExportFlowAllowed(SyncFlowPolicy::FLOW_PRICE) ? $this->resolvePriceBasis($dolProduct) : null;

        $this->log("Preparing product data for: " . $dolProduct->ref .
            (($shopifyProductId) ? " (Update - Shopify ID: " . $shopifyProductId . ")" : " (New)"), LOG_DEBUG);

        // Prepare product input with base required properties
        $productStatus = $this->getProductStatus($dolProduct);
        $shopifyStatus = $productStatus ? 'ACTIVE' : 'DRAFT';

        $this->log("Product status determination: " . $dolProduct->ref . " => " . $shopifyStatus . " (getProductStatus returned: " . var_export($productStatus, true) . ")", LOG_INFO);

        // Construire l'input selon la stratégie de synchronisation
        $input = [
            'status' => $shopifyStatus
        ];

        // Gestion intelligente du titre selon le contexte
        if (!$shopifyProductId) {
            // CRÉATION : Le titre est OBLIGATOIRE - toujours utiliser celui de Dolibarr
            $input['title'] = $dolProduct->label;
            $input['tags'] = !empty($tags) ? (is_array($tags) ? $tags : explode(',', $tags)) : [];

            // Ajouter le vendor si configuré
            if (!empty($this->config->shopify_vendor)) {
                $input['vendor'] = $this->config->shopify_vendor;
            }

            // Ajouter la description pour les créations
            $input['descriptionHtml'] = $dolProduct->description;

            $this->log("Création de produit - titre Dolibarr utilisé: " . $dolProduct->label, LOG_INFO);

        } else {
            // MISE À JOUR : Comportement selon sync_descriptions
            // 2.6.8 : productSet est déclaratif, `tags: []` viderait les tags gérés côté Shopify. La clé n'est donc
            // envoyée que si l'appelant fournit des tags ; sinon elle est omise et Shopify conserve les siens.
            if (!empty($tags)) {
                $input['tags'] = is_array($tags) ? $tags : explode(',', $tags);
            }

            if (!$syncOptions || $syncOptions['sync_descriptions']) {
                // Sync activé : utiliser les données Dolibarr
                $input['title'] = $dolProduct->label;
                $input['descriptionHtml'] = $dolProduct->description;

                if (!empty($this->config->shopify_vendor)) {
                    $input['vendor'] = $this->config->shopify_vendor;
                }

                $this->log("Mise à jour avec sync_descriptions ON - titre Dolibarr: " . $dolProduct->label, LOG_INFO);

            } else {
                // Sync désactivé : récupérer et conserver le titre Shopify
                $this->log("Mise à jour avec sync_descriptions OFF - récupération du titre Shopify", LOG_INFO);

                $shopifyTitle = $this->shopifyApi->getProductTitle($shopifyProductId);
                // 2.6.3 : lecture inexploitable (null, ou titre vide : un titre Shopify n'est jamais vide) => JAMAIS de repli sur
                // le titre Dolibarr (il renommerait définitivement le produit Shopify) : refus du cycle de contenu.
                if ($shopifyTitle === null || trim((string) $shopifyTitle) === '') {
                    $this->refuseTitleUnreadable($dolProduct, $shopifyProductId);
                }
                $input['title'] = $shopifyTitle;
                $this->log("Titre Shopify conservé: " . $shopifyTitle, LOG_INFO);

                // NE PAS inclure descriptionHtml pour préserver celle de Shopify
            }
        }

        // Gestion des collections (v2.0.26) - Les collections seront ajoutées après création du produit
        // Le champ collectionsToJoin n'est pas supporté dans ProductSetInput

        // For an update, include the product ID
        if ($shopifyProductId) {
            $input['id'] = 'gid://shopify/Product/' . $shopifyProductId;
        }

        // Prepare product options - Dolibarr is the single source of truth
        if (!empty($variants)) {
            // For products with variants, retrieve options from Dolibarr
            $productOptions = [];
            $dolibarrOptions = $this->getProductOptions($dolProduct);

            // Hotfix 2.6.2 (AC2) : contrôle LOCAL de la limite d'options AVANT tout appel productSet. La limite de
            // la boutique (Shop.resourceLimits.maxProductOptions, cache 24 h par boutique, repli 3) n'est lue que
            // si le produit dépasse déjà le plancher historique de 3 (aucun appel supplémentaire sinon). Refus =
            // exception => statut `failed` + message nominatif via le chemin d'échec de syncProduct() (délai
            // croissant de la story famine), jamais 3 tentatives sur une erreur non transitoire.
            if (count($dolibarrOptions) > ShopifyApi::DEFAULT_MAX_PRODUCT_OPTIONS) {
                $maxProductOptions = (int) $this->shopifyApi->getMaxProductOptions();
                if (count($dolibarrOptions) > $maxProductOptions) {
                    $optionDescriptions = [];
                    foreach ($dolibarrOptions as $dolibarrOption) {
                        $optionDescriptions[] = '« ' . $dolibarrOption['name'] . ' » (attribut' . (count($dolibarrOption['attributeIds']) > 1 ? 's' : '')
                            . ' Dolibarr #' . implode(', #', $dolibarrOption['attributeIds']) . ')';
                    }
                    $this->refuseProductLocally($dolProduct, $this->localRefusalText(
                        'ProductOptionsLimitRefusal',
                        "Produit %s refusé avant envoi : %s options après fusion des attributs de même libellé, Shopify en accepte %s au maximum. Options : %s. Retirez ou regroupez un attribut dans Dolibarr.",
                        $dolProduct->ref, count($dolibarrOptions), $maxProductOptions, implode(' ; ', $optionDescriptions)
                    ));
                }
            }

            // If it's an update, retrieve existing option IDs
            $optionsIds = [];
            if ($shopifyProductId) {
                try {
                    $optionsIds = $this->shopifyApi->getProductOptionsIds($shopifyProductId);
                } catch (Exception $e) {
                    $this->log("Error retrieving existing option IDs: " . $e->getMessage(), LOG_WARNING);
                }
            }

            if (!empty($dolibarrOptions)) {
                foreach ($dolibarrOptions as $option) {
                    $optionValues = [];
                    if (isset($option['values']) && is_array($option['values'])) {
                        foreach ($option['values'] as $value) {
                            // Ensure values are in the correct format (object with key "name")
                            if (is_array($value) && isset($value['name'])) {
                                $optionValues[] = ['name' =>  $value['name']];
                            } else {
                                $optionValues[] = ['name' =>  $value];
                            }
                        }
                    }

                    $productOption = [
                        'name' =>  $option['name'],
                        'values' =>  $optionValues
                    ];

                    // If this option already exists in Shopify, keep its ID
                    if (isset($optionsIds[$option['name']])) {
                        $productOption['id'] = $optionsIds[$option['name']];
                    }

                    $productOptions[] = $productOption;
                    $this->log("Added option: " . $option['name'] . " with " . count($optionValues) . " values", LOG_DEBUG);
                }

                if (!empty($productOptions)) {
                    $input['productOptions'] = $productOptions;
                    $this->log("Generated " . count($productOptions) . " product options:", LOG_DEBUG);
                    foreach ($productOptions as $productOption) {
                        $this->log("Product Option: " . $productOption['name'] . " with values: " .
                            implode(', ', array_column($productOption['values'], 'name')), LOG_DEBUG);
                    }
                } else {
                    $this->log("WARNING: No valid product options generated for a product with variants!", LOG_WARNING);
                    // Fallback to avoid errors
                    $input['productOptions'] = [
                        [
                            'name' =>  'Variant',
                            'values' =>  [['name' =>  'Default']]
                        ]
                    ];
                }
            } else {
                $this->log("WARNING: No options returned from getProductOptions for a product with variants!", LOG_WARNING);
                // Fallback to avoid errors
                $input['productOptions'] = [
                    [
                        'name' =>  'Variant',
                        'values' =>  [['name' =>  'Default']]
                    ]
                ];
            }
        } else {
            // For a simple product, add the default option
            $input['productOptions'] = [
                [
                    'name' =>  'Title',
                    'values' =>  [['name' =>  'Default Title']]
                ]
            ];
        }

        // Prepare variant data
        $variantsData = [];

        if (!empty($variants)) {
            $this->log("Preparing data for " . count($variants) . " variants", LOG_DEBUG);

            // Hotfix 2.6.2 (AC1) : les valeurs de chaque déclinaison sont résolues contre les options FUSIONNÉES par
            // libellé (resolveVariantOptions()) — l'ancienne table `$optionNameMap[nom]`, écrasée par le dernier
            // homonyme, faisait écarter les valeurs du premier (11 déclinaisons sur 13 perdues sur BASE_SLIM_E27_12).
            $optionDefs = !empty($dolibarrOptions) ? $dolibarrOptions : $input['productOptions'];
            $refusedVariants = [];
            $combinationOwners = [];

            // 2.6.5 : une seule définition du « hors vente » (partitionVariantsBySaleStatus()), partagée avec les gardes G1/G2.
            $variantPartition = self::partitionVariantsBySaleStatus($variants);
            $offSaleVariantIds = [];
            foreach ($variantPartition['offSale'] as $offSaleVariant) {
                $offSaleVariantIds[spl_object_hash($offSaleVariant)] = true;
            }

            foreach ($variants as $variant) {
                // Get the sell status from the appropriate property (status or tosell)
                $sellStatus = isset($variant->status) ? $variant->status : ($variant->tosell ?? null);

                // Log the variant status for debugging
                $this->log("Processing variant: " . $variant->ref . " - sell status: " . $sellStatus, LOG_DEBUG);

                // Skip variants marked as "Hors Ventes" - they will be removed from Shopify
                if (isset($offSaleVariantIds[spl_object_hash($variant)])) {
                    $this->log("Skipping variant marked as Hors Ventes: " . $variant->ref . " (sell status: '" . var_export($sellStatus, true) . "')", LOG_DEBUG);
                    continue;
                }

                // If tosell/status is empty/null, treat as "En vente" (1) by default
                if ($sellStatus === null || $sellStatus === '') {
                    $this->log("Warning: sell status is empty for variant " . $variant->ref . ", treating as En vente", LOG_WARNING);
                }

                $shopifyVariantId = null;

                // Check if the variant exists in our mapping
                $sql = $this->buildPrepareProductVariantMappingSelectSql();
                $result = SqlUtils::executeQuery($this->db, $sql, "checking variant mapping", true, [(int)$variant->id]);

                if ($result && $this->db->num_rows($result) > 0) {
                    $savedVariant = $this->db->fetch_object($result);
                    $shopifyVariantId = $savedVariant->shopifyVariantId;
                }

                // Get variant options
                $variantOptions = [];
                $options = $this->getVariantOptions($variant);

                // Log the variant options found
                $this->log("Variant " . $variant->ref . " has " . count($options) . " options", LOG_DEBUG);
                foreach ($options as $option) {
                    $this->log("Option: " . ($option['optionName'] ?? 'N/A') . " = " . ($option['name'] ?? 'N/A'), LOG_DEBUG);
                }

                // Rattache chaque valeur à l'option fusionnée de même libellé (règle partagée avec l'import)
                $resolved = self::resolveVariantOptions($options, $optionDefs);
                $variantOptionsByName = [];
                foreach ($resolved['byName'] as $optionName => $resolvedOption) {
                    $variantOptionsByName[$optionName] = ['optionName' => $optionName, 'name' => $resolvedOption['name']];
                }
                foreach ($resolved['unmatched'] as $unmatchedOption) {
                    $this->log("Warning: Option " . $unmatchedOption['optionName'] . " with value " . $unmatchedOption['name'] .
                        " does not match defined product options for variant " . $variant->ref, LOG_WARNING);
                }
                foreach ($resolved['conflicts'] as $conflictOption => $conflict) {
                    $this->log("Warning: variant " . $variant->ref . " porte une valeur pour plusieurs attributs homonymes « " . $conflictOption
                        . " » : « " . $conflict['kept'] . " » retenue (attribut au plus petit rowid), « " . $conflict['ignored'] . " » ignorée", LOG_WARNING);
                }

                // Vérifier que la variante a une valeur pour chaque option du produit
                $missingOptions = [];
                foreach ($input['productOptions'] as $productOption) {
                    $optionName = $productOption['name'];
                    if (!isset($variantOptionsByName[$optionName])) {
                        $missingOptions[] = $optionName;
                    }
                }

                // Hotfix 2.6.2 (AC3/AC5) : une déclinaison ACTIVE sans valeur pour toutes les options n'est plus écartée
                // en silence — productSet étant déclaratif, une variante absente du payload est SUPPRIMÉE côté Shopify.
                // Elle est consignée (ref + options manquantes) et le produit entier sera refusé après la boucle.
                if (!empty($missingOptions)) {
                    $this->log("Warning: Variant " . $variant->ref . " is missing values for options: " .
                        implode(', ', $missingOptions) . ". Le produit sera refusé (aucun envoi partiel).", LOG_WARNING);
                    $refusedVariants[] = $variant->ref . ' (options manquantes : ' . implode(', ', $missingOptions) . ')';
                    continue;
                }

                // Deux déclinaisons de même combinaison de valeurs (après fusion) : Shopify refuse les doublons.
                $combinationKey = [];
                foreach ($input['productOptions'] as $productOption) {
                    $combinationKey[] = mb_strtolower((string) $variantOptionsByName[$productOption['name']]['name'], 'UTF-8');
                }
                $combinationKey = implode("\x1f", $combinationKey);
                if (isset($combinationOwners[$combinationKey])) {
                    $this->log("Warning: variants " . $combinationOwners[$combinationKey] . " et " . $variant->ref . " ont la même combinaison d'options après fusion", LOG_WARNING);
                    $refusedVariants[] = $variant->ref . ' (même combinaison d\'options que ' . $combinationOwners[$combinationKey] . ')';
                    continue;
                }
                $combinationOwners[$combinationKey] = $variant->ref;

                // Si toutes les options sont présentes, ajouter les à variantOptions
                foreach ($variantOptionsByName as $option) {
                    $variantOptions[] = $option;
                }

                // Skip to the next if no options found
                if (empty($variantOptions)) {
                    $this->log("Warning: No valid options found for variant " . $variant->ref, LOG_WARNING);
                    $refusedVariants[] = $variant->ref . ' (aucune option valide)';
                    continue;
                }

                // Create variant data - Variants with status_tosell = 0 are already skipped
                // Préparer les données de base du variant
                // FIX #149: Correction logique inventoryPolicy - !isset() || == 1 est TOUJOURS TRUE
                $inventoryPolicy = (!empty($this->config->inventory_policy_continue_selling) && $this->config->inventory_policy_continue_selling == 1) ? 'CONTINUE' : 'DENY';
                $this->log("InventoryPolicy pour variant " . $variant->ref . " : " . $inventoryPolicy . " (config: " . ($this->config->inventory_policy_continue_selling ?? 'undefined') . ")", LOG_DEBUG);
                
                // Determine if it's a service based on product type
                $isService = (isset($variant->type) && $variant->type == 1);
                $this->log("Variant " . $variant->ref . " - Product type: " . ($variant->type ?? 'undefined') . ", Is service: " . ($isService ? 'true' : 'false'), LOG_DEBUG);
                
                $variantData = [
                    'sku' =>  $variant->ref,
                    'inventoryPolicy' =>  $inventoryPolicy,
                    'optionValues' =>  $variantOptions
                ];

                // Story 53-5 (site 3a, 1/2) : gate prix export via SyncFlowPolicy (remplace la
                // lecture directe de $this->config->sync_product_prices)
                if ($this->isExportFlowAllowed(SyncFlowPolicy::FLOW_PRICE)) {
                    // Déterminer le niveau de prix à utiliser
                    $price = 0;
                    $priceLevel = isset($this->config->sync_price_level) ? intval($this->config->sync_price_level) : 1;

                    // Récupérer le prix selon le niveau configuré
                    if ($priceBasis === 'HT') {
                        // 2.6.6 : boutique en prix hors taxes : prix HT (jamais le TTC, Shopify ajouterait la TVA une 2e fois)
                        $price = $this->computeHtPriceForSource($variant, $priceLevel, $isService);
                    } elseif (!getDolGlobalInt('PRODUIT_MULTIPRICES') || $priceLevel === 0) {
                        // Mode prix unique ou prix de base
                        // Allow zero prices for services (fk_product_type = 1)
                        $allowZeroPrice = $isService;
                        
                        if (!empty($variant->price_ttc) && ($variant->price_ttc > 0 || $allowZeroPrice)) {
                            $price = $variant->price_ttc;
                        } elseif (!empty($variant->price) && ($variant->price > 0 || $allowZeroPrice)) {
                            $price = $variant->price;
                        } elseif (isset($variant->price_ht) && ($variant->price_ht > 0 || $allowZeroPrice)) {
                            $price = $variant->price_ht;
                            // If we only have HT price, we might want to add VAT
                            if (!empty($variant->tva_tx)) {
                                $price = $price * (1 + ($variant->tva_tx / 100));
                            }
                        }
                    } else {
                        // Niveaux de prix (1-9)
                        // Journaliser tous les prix disponibles avec leurs labels
                        $this->log("=== Checking prices for variant " . $variant->ref . " ===", LOG_DEBUG);
                        $this->logMultiplePrices($variant);

                        // Essayer plusieurs formats possibles pour les niveaux de prix
                        // FIX: Option "Prioriser les prix TTC stockés" - Inverser ordre selon configuration
                        $price_found = false;

                        if (!empty($this->config->price_priority_ttc)) {
                            // PRIORITÉ AUX PRIX TTC STOCKÉS (corrige problèmes d'arrondi)
                            $this->log("Price priority mode: TTC stored prices FIRST", LOG_DEBUG);

                            // Format 1: multiprices_ttc[X] (PRIORITAIRE)
                            if (property_exists($variant, 'multiprices_ttc') &&
                               is_array($variant->multiprices_ttc) &&
                               isset($variant->multiprices_ttc[$priceLevel]) &&
                               ($variant->multiprices_ttc[$priceLevel] > 0 || $allowZeroPrice)) {
                                $price = $variant->multiprices_ttc[$priceLevel];
                                $price_found = true;
                                $this->log("Using stored TTC price (PRIORITY) from multiprices_ttc[" . $priceLevel . "] for " . $variant->ref . ": " . $price, LOG_DEBUG);
                            }
                            // Format 2: multiprices[X] (FALLBACK - prix HT à convertir)
                            elseif (property_exists($variant, 'multiprices') &&
                                    is_array($variant->multiprices) &&
                                    isset($variant->multiprices[$priceLevel]) &&
                                    ($variant->multiprices[$priceLevel] > 0 || $allowZeroPrice)) {
                                $price = $variant->multiprices[$priceLevel];
                                $price_found = true;
                                $this->log("Fallback to HT price from multiprices[" . $priceLevel . "] for " . $variant->ref . ", will convert to TTC", LOG_DEBUG);
                            }
                        } else {
                            // PRIORITÉ AU CALCUL HT+TVA (calcul dynamique)
                            $this->log("Price priority mode: HT+VAT calculation FIRST", LOG_DEBUG);

                            // Format 1: multiprices[X] (PRIORITAIRE - prix HT à convertir)
                            if (property_exists($variant, 'multiprices') &&
                               is_array($variant->multiprices) &&
                               isset($variant->multiprices[$priceLevel]) &&
                               ($variant->multiprices[$priceLevel] > 0 || $allowZeroPrice)) {
                                $price = $variant->multiprices[$priceLevel];
                                $price_found = true;
                                $this->log("Using HT price (PRIORITY) from multiprices[" . $priceLevel . "] for " . $variant->ref . ", will convert to TTC", LOG_DEBUG);
                            }
                            // Format 2: multiprices_ttc[X] (FALLBACK - prix TTC stocké)
                            elseif (property_exists($variant, 'multiprices_ttc') &&
                                    is_array($variant->multiprices_ttc) &&
                                    isset($variant->multiprices_ttc[$priceLevel]) &&
                                    ($variant->multiprices_ttc[$priceLevel] > 0 || $allowZeroPrice)) {
                                $price = $variant->multiprices_ttc[$priceLevel];
                                $price_found = true;
                                $this->log("Fallback to stored TTC price from multiprices_ttc[" . $priceLevel . "] for " . $variant->ref . ": " . $price, LOG_DEBUG);
                            }
                        }

                        // Format 3: price_level_X (dernier fallback)
                        if (!$price_found && property_exists($variant, 'price_level_' . $priceLevel)) {
                            $price = $variant->{'price_level_' . $priceLevel};
                            $price_found = true;
                            $this->log("Found price in price_level_" . $priceLevel . " for " . $variant->ref, LOG_DEBUG);
                        }

                        if ($price_found) {
                            // Si c'est un prix HT (de multiprices), convertir vers TTC
                            if (property_exists($variant, 'multiprices') &&
                                is_array($variant->multiprices) &&
                                isset($variant->multiprices[$priceLevel]) &&
                                $price == $variant->multiprices[$priceLevel]) {
                                // Prix HT: convertir vers TTC
                                if (!empty($variant->tva_tx)) {
                                    $price = $price * (1 + ($variant->tva_tx / 100));
                                    $this->log("Converted HT to TTC price for " . $variant->ref . ": " . $price, LOG_DEBUG);
                                } else {
                                    $this->log("Using HT price as-is (no VAT) for " . $variant->ref . ": " . $price, LOG_DEBUG);
                                }
                            }
                            // Si c'est déjà un prix TTC (de multiprices_ttc), pas de conversion
                            elseif (property_exists($variant, 'multiprices_ttc') &&
                                    is_array($variant->multiprices_ttc) &&
                                    isset($variant->multiprices_ttc[$priceLevel]) &&
                                    $price == $variant->multiprices_ttc[$priceLevel]) {
                                $this->log("Using stored TTC price for " . $variant->ref . ": " . $price, LOG_DEBUG);
                            }

                            $this->log("Variant " . $variant->ref . " using price level " . $priceLevel . ": " . $price, LOG_DEBUG);
                        } else {
                            // Fallback au prix standard si le niveau de prix n'est pas défini
                            $this->log("Variant " . $variant->ref . " price level " . $priceLevel . " not found, using standard price", LOG_WARNING);

                            if (!empty($variant->price_ttc) && ($variant->price_ttc > 0 || $allowZeroPrice)) {
                                $price = $variant->price_ttc;
                            } elseif (!empty($variant->price) && ($variant->price > 0 || $allowZeroPrice)) {
                                $price = $variant->price;
                            } elseif (isset($variant->price_ht) && ($variant->price_ht > 0 || $allowZeroPrice)) {
                                $price = $variant->price_ht;
                                // If we only have HT price, we might want to add VAT
                                if (!empty($variant->tva_tx)) {
                                    $price = $price * (1 + ($variant->tva_tx / 100));
                                }
                            }
                        }
                    }

                    if ($priceBasis !== 'TTC' && !is_finite((float) $price)) {
                        // Branche HT seulement (boutiques TTC strictement inchangées) : jamais de nan / inf envoyé, refus local explicite du produit entier.
                        $this->refuseProductLocally($dolProduct, $this->localRefusalText(
                            'ProductPriceNotFiniteRefusal',
                            "Produit %s refusé avant envoi : le prix hors taxes calculé n'est pas un nombre valide. Aucune donnée Shopify n'a été modifiée.",
                            $dolProduct->ref
                        ));
                    }
                    $this->log("Variant " . $variant->ref . " price sent: " . number_format((float) $price, 2, '.', '') . " (price basis " . $priceBasis . ")", LOG_INFO);
                    $variantData['price'] = number_format($price, 2, '.', '');
                }

                // Ajouter le code-barres uniquement si l'option de synchronisation des attributs est activée (==1)
                if (!empty($this->config->sync_product_attributes) && $this->config->sync_product_attributes == 1) {
                    $variantData['barcode'] = $variant->barcode ?: '';
                }

                // Add the ID if it's an existing variant
                if ($shopifyVariantId) {
                    $variantData['id'] = 'gid://shopify/ProductVariant/' . $shopifyVariantId;
                    $this->log("Added existing variant: " . $variant->ref . " (Shopify ID: " . $shopifyVariantId . ")", LOG_DEBUG);
                } else {
                    $this->log("Added new variant: " . $variant->ref, LOG_DEBUG);
                }

                // 2.6.8 (D2) : livraison et suivi du stock décidés PAR VARIANTE, après la résolution de l'id Shopify
                $inventoryItemFlags = self::buildShippingTrackingFlags($isService, !empty($shopifyVariantId));
                if (!empty($inventoryItemFlags)) {
                    $variantData['inventoryItem'] = $inventoryItemFlags;
                }

                $variantsData[] = $variantData;
            }

            // 2.6.5 : un résumé unique en INFO des déclinaisons écartées car hors vente (références uniquement, 10 au plus).
            if (!empty($variantPartition['offSale'])) {
                $this->log(count($variantPartition['offSale']) . " déclinaison(s) hors vente écartée(s) sur "
                    . count($variants) . " pour " . $dolProduct->ref . " : " . self::formatVariantRefsBounded($variantPartition['offSale']), LOG_INFO);
            }

            // Hotfix 2.6.2 (AC5) : aucune déclinaison active écartée = refus LOCAL du produit entier, jamais d'envoi partiel.
            if (!empty($refusedVariants)) {
                $this->refuseProductLocally($dolProduct, $this->localRefusalText(
                    'ProductVariantsDroppedRefusal',
                    "Produit %s refusé avant envoi : %s déclinaison(s) active(s) ne peuvent pas être envoyées (%s). Shopify supprimerait les déclinaisons absentes de l'envoi ; complétez ou corrigez ces déclinaisons dans Dolibarr.",
                    $dolProduct->ref, count($refusedVariants), implode(' ; ', $refusedVariants)
                ));
            }
        } else {
            // For a simple product, add a default option value
            $defaultOption = [
                'optionName' =>  'Title',
                'name' =>  'Default Title'
            ];

            // Préparer les données de base du variant pour un produit simple
            // FIX #149: Correction logique inventoryPolicy - !isset() || == 1 est TOUJOURS TRUE
            $inventoryPolicy = (!empty($this->config->inventory_policy_continue_selling) && $this->config->inventory_policy_continue_selling == 1) ? 'CONTINUE' : 'DENY';
            $this->log("InventoryPolicy pour produit simple " . $dolProduct->ref . " : " . $inventoryPolicy . " (config: " . ($this->config->inventory_policy_continue_selling ?? 'undefined') . ")", LOG_DEBUG);
            
            // Determine if it's a service based on product type
            $isService = (isset($dolProduct->type) && $dolProduct->type == 1);
            $this->log("Simple product " . $dolProduct->ref . " - Product type: " . ($dolProduct->type ?? 'undefined') . ", Is service: " . ($isService ? 'true' : 'false'), LOG_DEBUG);
            
            $variantData = [
                'sku' =>  $dolProduct->ref,
                'inventoryPolicy' =>  $inventoryPolicy,
                'optionValues' =>  [$defaultOption]
            ];

            // Story 53-5 (site 3a, 2/2) : gate prix export via SyncFlowPolicy (remplace la
            // lecture directe de $this->config->sync_product_prices)
            if ($this->isExportFlowAllowed(SyncFlowPolicy::FLOW_PRICE)) {
                // Déterminer le niveau de prix à utiliser
                $price = 0;
                $priceLevel = isset($this->config->sync_price_level) ? intval($this->config->sync_price_level) : 1;

                // Journaliser les informations sur le mode de prix
                $this->log("DEBUG: PRODUIT_MULTIPRICES value = " . getDolGlobalString('PRODUIT_MULTIPRICES', 'NOT SET'), LOG_INFO);
                $this->log("DEBUG: PRODUIT_MULTIPRICES_LIMIT value = " . getDolGlobalString('PRODUIT_MULTIPRICES_LIMIT', 'NOT SET'), LOG_INFO);

                if (getDolGlobalInt('PRODUIT_MULTIPRICES') == 1) {
                    $this->log("=== Starting product synchronization with multi-price mode ===", LOG_INFO);
                    $this->log("Multi-price configuration:", LOG_INFO);
                    $this->log("  - Number of price levels: " . getDolGlobalInt('PRODUIT_MULTIPRICES_LIMIT'), LOG_INFO);
                    $this->log("  - Sync price level: " . $priceLevel, LOG_INFO);

                    // Journaliser tous les prix disponibles avec leurs labels
                    $this->logMultiplePrices($dolProduct);
                } else {
                    $this->log("=== Starting product synchronization with single price mode ===", LOG_INFO);
                }

                // Récupérer le prix selon le niveau configuré
                if ($priceBasis === 'HT') {
                    // 2.6.6 : boutique en prix hors taxes : prix HT (jamais le TTC, Shopify ajouterait la TVA une 2e fois)
                    $price = $this->computeHtPriceForSource($dolProduct, $priceLevel, $isService);
                } elseif (!getDolGlobalInt('PRODUIT_MULTIPRICES') || $priceLevel === 0) {
                    // Mode prix unique ou prix de base
                    // Allow zero prices for services (fk_product_type = 1)
                    $allowZeroPrice = $isService;
                    
                    if (!empty($dolProduct->price_ttc) && ($dolProduct->price_ttc > 0 || $allowZeroPrice)) {
                        $price = $dolProduct->price_ttc;
                    } elseif (!empty($dolProduct->price) && ($dolProduct->price > 0 || $allowZeroPrice)) {
                        $price = $dolProduct->price;
                    } elseif (isset($dolProduct->price_ht) && ($dolProduct->price_ht > 0 || $allowZeroPrice)) {
                        $price = $dolProduct->price_ht;
                        // If we only have HT price, we might want to add VAT
                        if (!empty($dolProduct->tva_tx)) {
                            $price = $dolProduct->price_ht * (1 + ($dolProduct->tva_tx / 100));
                        }
                    }
                } else {
                    // Niveaux de prix (1-9)
                    // Essayer plusieurs formats possibles pour les niveaux de prix
                    // FIX: Option "Prioriser les prix TTC stockés" - Inverser ordre selon configuration
                    $price_found = false;

                    if (!empty($this->config->price_priority_ttc)) {
                        // PRIORITÉ AUX PRIX TTC STOCKÉS (corrige problèmes d'arrondi)
                        $this->log("Price priority mode: TTC stored prices FIRST", LOG_DEBUG);

                        // Format 1: multiprices_ttc[X] (PRIORITAIRE)
                        if (property_exists($dolProduct, 'multiprices_ttc') &&
                           is_array($dolProduct->multiprices_ttc) &&
                           isset($dolProduct->multiprices_ttc[$priceLevel]) &&
                           ($dolProduct->multiprices_ttc[$priceLevel] > 0 || $allowZeroPrice)) {
                            $price = $dolProduct->multiprices_ttc[$priceLevel];
                            $price_found = true;
                            $this->log("Using stored TTC price (PRIORITY) from multiprices_ttc[" . $priceLevel . "] for " . $dolProduct->ref . ": " . $price, LOG_DEBUG);
                        }
                        // Format 2: multiprices[X] (FALLBACK - prix HT à convertir)
                        elseif (property_exists($dolProduct, 'multiprices') &&
                                is_array($dolProduct->multiprices) &&
                                isset($dolProduct->multiprices[$priceLevel]) &&
                                ($dolProduct->multiprices[$priceLevel] > 0 || $allowZeroPrice)) {
                            $price = $dolProduct->multiprices[$priceLevel];
                            $price_found = true;
                            $this->log("Fallback to HT price from multiprices[" . $priceLevel . "] for " . $dolProduct->ref . ", will convert to TTC", LOG_DEBUG);
                        }
                    } else {
                        // PRIORITÉ AU CALCUL HT+TVA (calcul dynamique)
                        $this->log("Price priority mode: HT+VAT calculation FIRST", LOG_DEBUG);

                        // Format 1: multiprices[X] (PRIORITAIRE - prix HT à convertir)
                        if (property_exists($dolProduct, 'multiprices') &&
                           is_array($dolProduct->multiprices) &&
                           isset($dolProduct->multiprices[$priceLevel]) &&
                           ($dolProduct->multiprices[$priceLevel] > 0 || $allowZeroPrice)) {
                            $price = $dolProduct->multiprices[$priceLevel];
                            $price_found = true;
                            $this->log("Using HT price (PRIORITY) from multiprices[" . $priceLevel . "] for " . $dolProduct->ref . ", will convert to TTC", LOG_DEBUG);
                        }
                        // Format 2: multiprices_ttc[X] (FALLBACK - prix TTC stocké)
                        elseif (property_exists($dolProduct, 'multiprices_ttc') &&
                                is_array($dolProduct->multiprices_ttc) &&
                                isset($dolProduct->multiprices_ttc[$priceLevel]) &&
                                ($dolProduct->multiprices_ttc[$priceLevel] > 0 || $allowZeroPrice)) {
                            $price = $dolProduct->multiprices_ttc[$priceLevel];
                            $price_found = true;
                            $this->log("Fallback to stored TTC price from multiprices_ttc[" . $priceLevel . "] for " . $dolProduct->ref . ": " . $price, LOG_DEBUG);
                        }
                    }

                    // Format 3: price_level_X (dernier fallback)
                    if (!$price_found && property_exists($dolProduct, 'price_level_' . $priceLevel)) {
                        $price = $dolProduct->{'price_level_' . $priceLevel};
                        $price_found = true;
                        $this->log("Found price in price_level_" . $priceLevel . " for " . $dolProduct->ref, LOG_DEBUG);
                    }

                    if ($price_found) {
                        // Si c'est un prix HT (de multiprices), convertir vers TTC
                        if (property_exists($dolProduct, 'multiprices') &&
                            is_array($dolProduct->multiprices) &&
                            isset($dolProduct->multiprices[$priceLevel]) &&
                            $price == $dolProduct->multiprices[$priceLevel]) {
                            // Prix HT: convertir vers TTC
                            if (!empty($dolProduct->tva_tx)) {
                                $price = $price * (1 + ($dolProduct->tva_tx / 100));
                                $this->log("Converted HT to TTC price for " . $dolProduct->ref . ": " . $price, LOG_DEBUG);
                            } else {
                                $this->log("Using HT price as-is (no VAT) for " . $dolProduct->ref . ": " . $price, LOG_DEBUG);
                            }
                        }
                        // Si c'est déjà un prix TTC (de multiprices_ttc), pas de conversion
                        elseif (property_exists($dolProduct, 'multiprices_ttc') &&
                                is_array($dolProduct->multiprices_ttc) &&
                                isset($dolProduct->multiprices_ttc[$priceLevel]) &&
                                $price == $dolProduct->multiprices_ttc[$priceLevel]) {
                            $this->log("Using stored TTC price for " . $dolProduct->ref . ": " . $price, LOG_DEBUG);
                        }

                        $this->log("Product " . $dolProduct->ref . " using price level " . $priceLevel . ": " . $price, LOG_DEBUG);
                    } else {
                        // Fallback au prix standard si le niveau de prix n'est pas défini
                        $this->log("Product " . $dolProduct->ref . " price level " . $priceLevel . " not found, using standard price", LOG_WARNING);

                        if (!empty($dolProduct->price_ttc) && ($dolProduct->price_ttc > 0 || $allowZeroPrice)) {
                            $price = $dolProduct->price_ttc;
                        } elseif (!empty($dolProduct->price) && ($dolProduct->price > 0 || $allowZeroPrice)) {
                            $price = $dolProduct->price;
                        } elseif (isset($dolProduct->price_ht) && ($dolProduct->price_ht > 0 || $allowZeroPrice)) {
                            $price = $dolProduct->price_ht;
                            // If we only have HT price, we might want to add VAT
                            if (!empty($dolProduct->tva_tx)) {
                                $price = $dolProduct->price_ht * (1 + ($dolProduct->tva_tx / 100));
                            }
                        }
                    }
                }

                if ($priceBasis !== 'TTC' && !is_finite((float) $price)) {
                    // Branche HT seulement (boutiques TTC strictement inchangées) : jamais de nan / inf envoyé, refus local explicite du produit entier.
                    $this->refuseProductLocally($dolProduct, $this->localRefusalText(
                        'ProductPriceNotFiniteRefusal',
                        "Produit %s refusé avant envoi : le prix hors taxes calculé n'est pas un nombre valide. Aucune donnée Shopify n'a été modifiée.",
                        $dolProduct->ref
                    ));
                }
                $this->log("Product " . $dolProduct->ref . " price sent: " . number_format((float) $price, 2, '.', '') . " (price basis " . $priceBasis . ")", LOG_INFO);
                $variantData['price'] = number_format($price, 2, '.', '');
            }

            // Ajouter le code-barres uniquement si l'option de synchronisation des attributs est activée (==1)
            if (!empty($this->config->sync_product_attributes) && $this->config->sync_product_attributes == 1) {
                $variantData['barcode'] = $dolProduct->barcode ?: '';
            }

            // If it's an update of an existing simple product, retrieve the variant ID
            if ($shopifyProductId) {
                $sql = $this->buildSimpleProductVariantIdSelectSql($productId);
                $result = SqlUtils::executeQuery($this->db, $sql, "find variantID", false);
                if ($result && ($obj = $this->db->fetch_object($result)) && !empty($obj->shopifyVariantId)) {
                    $variantData['id'] = 'gid://shopify/ProductVariant/' . $obj->shopifyVariantId;
                    $this->log("Added existing simple product variant: " . $dolProduct->ref .
                        " (Shopify Variant ID: " . $obj->shopifyVariantId . ")", LOG_DEBUG);
                }
            }

            // 2.6.8 (D2) : livraison et suivi du stock décidés PAR VARIANTE (id Shopify connu et produit : non envoyés)
            $inventoryItemFlags = self::buildShippingTrackingFlags($isService, !empty($variantData['id']));
            if (!empty($inventoryItemFlags)) {
                $variantData['inventoryItem'] = $inventoryItemFlags;
            }

            // Add variant data to the input
            $variantsData[] = $variantData;
        }

        // Add variants to the input if they are not empty
        if (!empty($variantsData)) {
            // Vérifier une dernière fois la validité des données avant de les envoyer à Shopify
            // Si le produit existe déjà, passer son ID pour vérifier les métachamps
            $shopifyProductId = !empty($shopifyFindResult->product) ? $shopifyFindResult->product->legacyResourceId : null;
            $validatedVariants = $this->validateVariantsBeforeSync($variantsData, $input['productOptions'], $shopifyProductId);
            $input['variants'] = $validatedVariants;

            $this->log("Added " . count($validatedVariants) . " validated variants to product data", LOG_DEBUG);

            // Journaliser les variantes qui ont été filtrées (si applicable)
            $filteredCount = count($variantsData) - count($validatedVariants);
            if ($filteredCount > 0) {
                $this->log("WARNING: " . $filteredCount . " variants were filtered out due to validation errors", LOG_WARNING);
                // Hotfix 2.6.2 (AC5) : même règle que ci-dessus — une variante filtrée serait supprimée côté Shopify.
                $keptSkus = array_column($validatedVariants, 'sku');
                $droppedSkus = [];
                foreach ($variantsData as $candidateVariant) {
                    if (!in_array($candidateVariant['sku'], $keptSkus, true)) {
                        $droppedSkus[] = $candidateVariant['sku'];
                    }
                }
                $this->refuseProductLocally($dolProduct, $this->localRefusalText(
                    'ProductVariantsDroppedRefusal',
                    "Produit %s refusé avant envoi : %s déclinaison(s) active(s) ne peuvent pas être envoyées (%s). Shopify supprimerait les déclinaisons absentes de l'envoi ; complétez ou corrigez ces déclinaisons dans Dolibarr.",
                    $dolProduct->ref, $filteredCount, implode(', ', $droppedSkus) . ' : valeurs d\'option invalides'
                ));
            }
        } elseif (!empty($variants)) {
            // 2.6.5 (G3) : invariant — un produit à déclinaisons ne ressort JAMAIS avec des options sans variantes.
            // Inatteignable après G1/G2 de syncProduct() (tous hors vente) ni après les refus locaux (autres écarts) ;
            // erreur technique, pas un refus utilisateur (aucune clé de langue, pas de productRefusals).
            throw new Exception("Produit " . $dolProduct->ref . " : aucune variante exploitable pour " . count($variants)
                . " déclinaison(s) (toutes hors vente ou écartées) ; envoi à Shopify annulé");
        }

        return $input;
    }

    /**
     * Journalise (AC1/AC2) et persiste (AC3) les non-appariés SKU issus de
     * SkuVariantMatcher::matchVariants() — appelée depuis updateVariantInventory().
     *
     * Les déclinaisons Dolibarr "Hors Ventes" (tosell=0) sont exclues du signalement : leur
     * absence de traitement est volontaire (cf. boucle principale d'updateVariantInventory()),
     * pas un défaut à faire remonter.
     *
     * @param  string      $shopifyProductId Shopify product ID (pour le message de log)
     * @param  array       $shopifyVariants  Toutes les variantes Shopify du produit (pour le compte total dans le log)
     * @param  array       $matchResult      Résultat de SkuVariantMatcher::matchVariants()
     * @param  int|null    $parentProductId  ID Dolibarr du produit parent/simple visé par la persistance (AC3)
     * @return void
     */
    private function reportUnmatchedVariants($shopifyProductId, array $shopifyVariants, array $matchResult, $parentProductId)
    {
        $totalShopifyVariants = count($shopifyVariants);

        // AC1 : déclinaisons Dolibarr sans variante Shopify correspondante.
        $reportableDolMismatches = [];
        foreach ($matchResult['unmatchedDolProducts'] as $dolProduct) {
            $isHorsVentes = ($dolProduct->tosell !== null && $dolProduct->tosell !== ''
                && ($dolProduct->tosell == 0 || $dolProduct->tosell === '0'));
            if ($isHorsVentes) {
                continue;
            }

            $reportableDolMismatches[] = $dolProduct;
            $this->log(
                "Déclinaison Dolibarr SANS variante Shopify correspondante : ref='" . $dolProduct->ref . "'"
                . " (produit ID " . (isset($dolProduct->id) ? $dolProduct->id : '?') . "), aucun SKU Shopify"
                . " ne correspond parmi les " . $totalShopifyVariants . " variante(s) du produit Shopify "
                . $shopifyProductId . " — le stock de cette déclinaison N'A PAS été synchronisé.",
                LOG_WARNING
            );
        }

        // AC2 : variantes Shopify sans déclinaison Dolibarr correspondante (SKU absent ou
        // inconnu) — c'est elle qui reste bloquée à 0 côté Shopify (symptôme signalé par
        // une cliente).
        foreach ($matchResult['unmatchedShopifyVariants'] as $shopifyVariant) {
            $rawSku = isset($shopifyVariant->sku) ? $shopifyVariant->sku : null;
            $normalizedSku = SkuVariantMatcher::normalizeSku($rawSku);
            $skuLabel = ($normalizedSku !== null) ? "'" . $normalizedSku . "'" : '(aucun SKU)';
            $variantId = isset($shopifyVariant->id) ? $shopifyVariant->id : '?';
            $this->log(
                "Variante Shopify SANS déclinaison Dolibarr correspondante : SKU=" . $skuLabel
                . " (variant ID " . $variantId . ") sur le produit Shopify " . $shopifyProductId
                . " — aucune référence Dolibarr ne porte ce SKU.",
                LOG_WARNING
            );
        }

        $dolMismatchCount = count($reportableDolMismatches);
        $shopifyMismatchCount = count($matchResult['unmatchedShopifyVariants']);

        $this->unmatchedVariantsCount += ($dolMismatchCount + $shopifyMismatchCount);

        // AC3 : persistance pour l'écran de diagnostic (admin/diagnostic.php et admin/health.php,
        // checkRecentSyncs()) — sur la ligne du produit PARENT (ou du produit simple), jamais sur
        // celle d'une déclinaison isolée : c'est cette ligne que le diagnostic interroge (colonnes
        // ajoutées par sql/update_2.5.4_2.5.5.sql). Écrit aussi le cas 0/0 pour EFFACER un
        // signalement devenu obsolète (produit réparé depuis le dernier cycle).
        if ($parentProductId !== null && (int) $parentProductId > 0) {
            $note = null;
            if ($dolMismatchCount > 0 || $shopifyMismatchCount > 0) {
                $noteParts = [];
                if ($dolMismatchCount > 0) {
                    $sampleRefs = array_slice(array_map(function ($p) {
                        return $p->ref;
                    }, $reportableDolMismatches), 0, 5);
                    $noteParts[] = $dolMismatchCount . " déclinaison(s) Dolibarr sans variante Shopify ("
                        . implode(', ', $sampleRefs) . ($dolMismatchCount > count($sampleRefs) ? ', ...' : '') . ")";
                }
                if ($shopifyMismatchCount > 0) {
                    $sampleSkus = array_slice(array_map(function ($v) {
                        $sku = SkuVariantMatcher::normalizeSku(isset($v->sku) ? $v->sku : null);
                        return $sku !== null ? $sku : '(sans SKU)';
                    }, $matchResult['unmatchedShopifyVariants']), 0, 5);
                    $noteParts[] = $shopifyMismatchCount . " variante(s) Shopify sans déclinaison Dolibarr ("
                        . implode(', ', $sampleSkus) . ($shopifyMismatchCount > count($sampleSkus) ? ', ...' : '') . ")";
                }
                $note = implode(' | ', $noteParts);
                // Défense en profondeur : variant_mismatch_note est un varchar(500). En mode SQL
                // strict (celui des installations clientes, cf. CLAUDE.dolibarr.md §4), une valeur
                // trop longue est une ERREUR ("Data too long for column"), pas une troncature
                // silencieuse — tronquer nous-mêmes ici évite de déclencher cette erreur pour la
                // seule raison que 5+5 échantillons de références longues dépassent 500 caractères.
                if (strlen($note) > 500) {
                    $note = substr($note, 0, 497) . '...';
                }
            }

            // AC3 : cette persistance est un CONFORT d'écran, jamais une condition de succès de la
            // synchronisation stock elle-même (qui a lieu APRÈS ce point, plus bas dans cette même
            // méthode). $throwException = false : si la migration sql/update_2.5.4_2.5.5.sql n'a
            // pas encore tourné (colonnes absentes) — ou toute autre erreur SQL imprévue — l'échec
            // de CETTE requête ne doit JAMAIS remonter comme Exception. Une Exception ici serait
            // interceptée par le catch(Exception) de syncProduct() (try englobant, plus haut dans
            // la pile), qui fait un ROLLBACK et arrête la synchronisation du produit AVANT que le
            // stock réel ne soit poussé vers Shopify : on retomberait alors dans un défaut BIEN PIRE
            // que celui de la story (silence sur UNE déclinaison) — plus aucun stock synchronisé du
            // tout, sur CHAQUE produit, à CHAQUE cycle, tant que la migration ne serait pas rejouée.
            $sql = $this->buildVariantMismatchUpdateSql($parentProductId);
            $persistResult = SqlUtils::executeQuery(
                $this->db,
                $sql,
                "updating variant_mismatch stats after updateVariantInventory",
                false,
                [(int) $dolMismatchCount, (int) $shopifyMismatchCount, $note, (int) $parentProductId, (int) $this->entity]
            );
            if ($persistResult === false) {
                $this->log(
                    "Impossible de persister le compte de non-appariés SKU pour le produit ID "
                    . $parentProductId . " (migration sql/update_2.5.4_2.5.5.sql pas encore jouée ?)"
                    . " — le résumé de l'écran de diagnostic sera incomplet, mais la synchronisation"
                    . " stock du produit continue normalement (voir logs LOG_WARNING ci-dessus pour"
                    . " le détail SKU).",
                    LOG_WARNING
                );
            }
        }
    }

    /**
     * 2.6.8 (D2) : champs `requiresShipping` / `tracked` de `inventoryItem`, décidés par variante.
     * - service : false/false toujours (FIX #141) ;
     * - produit dont la variante existe déjà chez Shopify : rien (les réglages sont ceux du marchand) ;
     * - produit dont la variante n'a pas d'id Shopify (création, nouvelle déclinaison) : true/true, pour naître suivie.
     *
     * @param bool $isService     Type service (1)
     * @param bool $variantExists Id Shopify de la variante connu
     * @return array Tableau vide si la clé `inventoryItem` doit être omise
     */
    private static function buildShippingTrackingFlags($isService, $variantExists)
    {
        if (!$isService && $variantExists) {
            return [];
        }
        return ['requiresShipping' => !$isService, 'tracked' => !$isService];
    }

    /**
     * Update inventory and other variant-specific fields using productVariantsBulkUpdate
     *
     * @param string $shopifyProductId Shopify product ID (format: numeric ID without gid:// prefix)
     * @param array $shopifyVariants Shopify variant nodes
     * @param array $dolProducts Dolibarr products
     * @param int|null $parentProductId Story variante-sans-correspondance-sku-ignoree-en-silence
     *        (AC3) : ID du produit Dolibarr parent (ou du produit simple lui-même) sur la ligne
     *        duquel persister le compte de non-appariés — null = pas de persistance (compat
     *        arrière, comportement inchangé si l'appelant ne le fournit pas).
     * @return bool Success status
     */
    private function updateVariantInventory($shopifyProductId, $shopifyVariants, $dolProducts, $parentProductId = null)
    {
        // Story variante-sans-correspondance-sku-ignoree-en-silence : appariement extrait dans
        // SkuVariantMatcher::matchVariants() (fonction PURE, testée en isolation — AC5). Remplace
        // les deux tables associatives ad hoc ci-dessus + le `if` SANS `else` qui avalait
        // silencieusement toute déclinaison/variante non appariée (AC1/AC2 : plus jamais en silence).
        $matchResult = SkuVariantMatcher::matchVariants($shopifyVariants, $dolProducts);

        // AC1/AC2/AC3 : journalise ET persiste les non-appariés (hors "Hors Ventes", volontaire —
        // filtré à l'intérieur), avant de traiter les paires ci-dessous.
        $this->reportUnmatchedVariants($shopifyProductId, $shopifyVariants, $matchResult, $parentProductId);

        // Index des paires par identité d'objet Dolibarr (spl_object_id) : préserve exactement
        // l'ordre et le contenu de la boucle d'origine sur $dolProducts (Hors Ventes, traitement
        // stock, etc.) — seule la SOURCE de la correspondance SKU change.
        $shopifyVariantByDolProductKey = [];
        foreach ($matchResult['pairs'] as $pair) {
            $shopifyVariantByDolProductKey[spl_object_id($pair['dolProduct'])] = $pair['shopifyVariant'];
        }

        // 1. Prepare variants data for bulk update
        $variantsData = [];

        // 2. Prepare inventory quantities for separate update
        $inventoryQuantities = [];

        foreach ($dolProducts as $dolProduct) {
            // Skip images for variants that are "Hors Ventes"
            // Check if tosell is explicitly set to 0 (not just empty)
            if ($dolProduct->tosell !== null && $dolProduct->tosell !== '' && ($dolProduct->tosell == 0 || $dolProduct->tosell === '0')) {
                $this->log("Skipping inventory for Hors Ventes variant: " . $dolProduct->ref . " (tosell value: '" . var_export($dolProduct->tosell, true) . "')", LOG_DEBUG);
                continue;
            }

            if (isset($shopifyVariantByDolProductKey[spl_object_id($dolProduct)])) {
                $shopifyVariant = $shopifyVariantByDolProductKey[spl_object_id($dolProduct)];

                // Prepare base variant data structure
                // FIX #141 v2.1.1: Services ne doivent PAS avoir tracked=true
                $isService = (isset($dolProduct->type) && $dolProduct->type == 1);
                // 2.6.8 (D2) : la variante existe chez Shopify (appariée) : un produit n'envoie ni livraison ni suivi
                // (réglages du marchand, ex. produit numérique) ; un service envoie false/false.
                $variantData = ['id' => $shopifyVariant->id];
                $inventoryItemFlags = self::buildShippingTrackingFlags($isService, true);
                if (!empty($inventoryItemFlags)) {
                    $variantData['inventoryItem'] = $inventoryItemFlags;
                }

                // Ajouter les attributs uniquement si l'option de synchronisation est activée (==1)
                if (!empty($this->config->sync_product_attributes) && $this->config->sync_product_attributes == 1) {

                    // Get country code of origin
                    $countryCode = $this->getProductCountryCode($dolProduct->fk_country);

                    // Prepare weight data
                    $weightData = $this->convertWeightUnit($dolProduct);

                    // Complete inventory item data with attributes
                    $variantData['inventoryItem'] = isset($variantData['inventoryItem']) ? $variantData['inventoryItem'] : [];
                    $variantData['inventoryItem']['harmonizedSystemCode'] = $dolProduct->customcode ?: null;
                    $variantData['inventoryItem']['countryCodeOfOrigin'] = $countryCode ?: 'FR';
                    $variantData['inventoryItem']['measurement'] = [
                        'weight' => [
                            'value' => (float)$weightData['weight'],
                            'unit' => strtoupper($weightData['unit'])
                        ]
                    ];
                }

                // 2.6.8 (M2) : une variante réduite à {id} ne porte aucun champ à mettre à jour : non envoyée
                if (count($variantData) > 1) {
                    $variantsData[] = $variantData;
                }

                // FIX #128 v2.0.36: Correction logique inversée - Synchroniser SEULEMENT si activé
                // [ERROR] AVANT (FAUX): empty() || == 1  →  Condition TOUJOURS vraie
                // [OK] APRÈS (CORRECT): !empty() && == 1  →  Synchronise SI configuré ET activé
                if (!empty($this->config->sync_product_stocks) && $this->config->sync_product_stocks == 1) {
                    // FIX #149: Logs diagnostiques pour debugging problème sync stocks d'un client
                    $this->log("Synchronisation stocks ACTIVÉE pour produit " . $dolProduct->ref, LOG_DEBUG);

                    // 2.6.8 : variante dont le suivi du stock est désactivé chez Shopify (tracked === false explicite) : aucune quantité
                    // envoyée (Shopify la refuserait, ce qui compterait un échec à chaque cycle). Valeur absente (null) = comme avant.
                    $variantUntracked = isset($shopifyVariant->inventoryItem->tracked) && $shopifyVariant->inventoryItem->tracked === false;

                    // Store inventory quantities for separate update
                    if ($variantUntracked && !$isService) {
                        $this->log("updateVariantInventory - " . $dolProduct->ref . " : suivi du stock désactivé chez Shopify, quantité non envoyée (ce n'est pas un échec)", LOG_INFO);
                    } elseif ($shopifyVariant->inventoryItem && !$isService) {
                        $this->log("Produit " . $dolProduct->ref . " éligible sync stocks (inventoryItem présent, pas un service)", LOG_DEBUG);
                        // FIX #142 v2.1.2: Simplification massive - Remplacement de 150+ lignes complexes
                        // par l'utilisation de la méthode getProductStock() qui gère déjà toute la logique
                        // Cette méthode respecte automatiquement use_virtual_stock et gère tous les cas

                        // Forcer le chargement complet du stock avant de l'utiliser
                        if (method_exists($dolProduct, 'load_stock')) {
                            $this->log("Chargement préventif du stock pour " . $dolProduct->ref, LOG_DEBUG);
                            $dolProduct->load_stock('warehouseopen,warehouseinternal');
                        }

                        // Story 67-11 : resolveProductStockForPush() = même valeur que le déclencheur (un kit reçoit son stock CALCULÉ) ;
                        // getProductStock() (stock virtuel vs réel) reste la valeur d'un produit ordinaire.
                        $kitFailure = null;
                        $stockFinal = $this->resolveProductStockForPush($dolProduct, $kitFailure);

                        // Log informatif pour debug
                        if ($stockFinal !== null) {
                            $stockType = ($this->config->use_virtual_stock) ? "virtuel (stock_theorique)" : "réel (stock_reel)";
                            $this->log("Stock " . $stockType . " pour " . $dolProduct->ref . ": " . $stockFinal, LOG_INFO);
                        }

                        // FIX #149: Validation shopify_location_id AVANT usage (prévention GID invalide)
                        if ($stockFinal === null) {
                            // Kit à composition invalide : le produit est exporté SANS ligne de stock, jamais 0 ; aucune marque d'échec
                            // ici (le cycle de stock la porte), retenté au cycle suivant.
                            $this->handleInvalidKitStock($dolProduct, $kitFailure, false);
                        } elseif (empty($this->config->shopify_location_id)) {
                            $this->log("ERREUR CRITIQUE: shopify_location_id NON CONFIGURÉ - impossible synchroniser stocks pour " . $dolProduct->ref, LOG_ERR);
                            $this->log("Veuillez configurer shopify_location_id dans l'administration du module", LOG_ERR);
                        } else {
                            $inventoryItemId = str_replace('gid://shopify/InventoryItem/', '', $shopifyVariant->inventoryItem->id);
                            // FIX: Harmoniser les clés avec updateInventoryQuantities() (snake_case)
                            // FIX v2.4.1 (hotfix) : 'sku' ajouté pour permettre le log LOG_ERR/WARNING
                            // avec SKU concerné plus loin (aggregation userErrors + variant fantôme,
                            // cf. boucle d'enrichissement current_shopify_quantity ci-dessous)
                            // 'dol_product_id' (review 3 couches 26/09/2026, CRITICAL) : permet, après
                            // le filtrage des références non résolues, de ne stamper `last_stock_sync`
                            // QUE pour les produits dont l'article a réellement été envoyé.
                            $inventoryQuantities[] = [
                                'inventory_item_id' =>  'gid://shopify/InventoryItem/' . $inventoryItemId,
                                'location_id' =>  'gid://shopify/Location/' . $this->config->shopify_location_id,
                                'available_adjustment' =>  $stockFinal,
                                'sku' => $dolProduct->ref,
                                'dol_product_id' => (int) $dolProduct->id
                            ];
                            $this->log("Produit " . $dolProduct->ref . " ajouté pour sync stock avec location_id: " . $this->config->shopify_location_id, LOG_DEBUG);
                        }
                    } else {
                        // FIX #149: Log diagnostic quand produit non éligible
                        $reason = $isService ? "produit est un service (type=1)" : "pas d'inventoryItem Shopify";
                        $this->log("Produit " . $dolProduct->ref . " NON éligible sync stocks: " . $reason, LOG_DEBUG);
                    }
                } else {
                    // FIX #149: Log diagnostic quand sync stocks désactivée
                    $this->log("Synchronisation stocks DÉSACTIVÉE (config: " . ($this->config->sync_product_stocks ?? 'undefined') . ")", LOG_DEBUG);
                }
            }
        }

        // First, update variants data
        if (!empty($variantsData)) {
            // Setup retry logic for variant updates
            $maxRetries = 3;
            $retryCount = 0;
            $successStatus = false;
            $permanentError = false;
            $lastErrorMessage = "";

            // Lists of error patterns that should not be retried (permanent errors)
            $permanentErrorPatterns = [
                "is invalid",
                "can't be blank",
                "not found",
                "does not exist",
                "access denied",
                "not authorized"
            ];

            while ($retryCount < $maxRetries && !$successStatus && !$permanentError) {
                if ($retryCount > 0) {
                    $this->log("Variant update retry attempt " . ($retryCount + 1) . " of " . $maxRetries, LOG_INFO);
                    sleep(2 * $retryCount); // Exponential backoff
                }

                try {
                    // Update variants
                    $response = $this->shopifyApi->productVariantsBulkUpdate($shopifyProductId, $variantsData);

                    // Check for GraphQL errors
                    if (isset($response->errors)) {
                        $errorDetails = json_encode($response->errors);
                        $this->log("GraphQL error on variant update attempt " . ($retryCount + 1) . ": " . $errorDetails, LOG_WARNING);
                        $lastErrorMessage = $errorDetails;

                        // Check if this is a permanent error
                        if ($this->isPermanentError($response->errors, $permanentErrorPatterns)) {
                            $this->log("Detected permanent GraphQL error - stopping variant retry attempts", LOG_WARNING);
                            $permanentError = true;
                        } else {
                            $this->log("Retryable GraphQL error - will attempt variant update again", LOG_INFO);
                            $retryCount++;
                        }
                        continue;
                    }

                    // Check for user errors in the response
                    if (
                        isset($response->data) &&
                        isset($response->data->productVariantsBulkUpdate) &&
                        !empty($response->data->productVariantsBulkUpdate->userErrors)
                    ) {

                        $userErrors = $response->data->productVariantsBulkUpdate->userErrors;
                        $errorDetails = json_encode($userErrors);
                        $this->log("Variant update error on attempt " . ($retryCount + 1) . ": " . $errorDetails, LOG_WARNING);
                        $lastErrorMessage = $errorDetails;

                        // Check if this is a permanent user error
                        if ($this->isPermanentError($userErrors, $permanentErrorPatterns)) {
                            $this->log("Detected permanent user error - stopping variant retry attempts", LOG_WARNING);
                            $permanentError = true;
                        } else {
                            $this->log("Retryable user error - will attempt variant update again", LOG_INFO);
                            $retryCount++;
                        }
                    } else {
                        // Success
                        $successStatus = true;
                        $this->log("Successfully updated variant data for product ID: " . $shopifyProductId, LOG_INFO);
                    }
                } catch (Exception $e) {
                    $errorMessage = $e->getMessage();
                    $this->log("Exception on variant update attempt " . ($retryCount + 1) . ": " . $errorMessage, LOG_WARNING);
                    $lastErrorMessage = $errorMessage;

                    // Check if the exception indicates a temporary error
                    if (
                        stripos($errorMessage, "timeout") !== false ||
                        stripos($errorMessage, "connection") !== false ||
                        stripos($errorMessage, "network") !== false ||
                        stripos($errorMessage, "rate limit") !== false ||
                        stripos($errorMessage, "too many requests") !== false ||
                        stripos($errorMessage, "503") !== false ||
                        stripos($errorMessage, "502") !== false ||
                        stripos($errorMessage, "504") !== false
                    ) {
                        $this->log("Retryable exception - will attempt variant update again", LOG_INFO);
                        $retryCount++;
                    } else {
                        $this->log("Non-retryable exception - stopping variant retry attempts", LOG_WARNING);
                        $permanentError = true;
                    }
                }
            }

            if (!$successStatus) {
                if ($permanentError) {
                    $this->log("Failed to update variants due to permanent error: " . $lastErrorMessage, LOG_ERR);

                    // Auto-nettoyage (2.6.3) : si le produit n'existe pas dans Shopify, le mapping périmé doit être supprimé —
                    // mais PAS ICI : nous sommes dans la transaction de syncProduct() (un commit imbriqué ne persiste rien) et
                    // syncProduct() peut encore réécrire le mapping avec l'ID mort. On MÉMORISE la demande ; syncProduct() l'exécute
                    // après son commit/rollback (sonde, interrupteur et plafond sont dans le helper).
                    if (stripos($lastErrorMessage, "Product does not exist") !== false) {
                        $this->pendingGoneProductCleanup = array(
                            'dolibarrProductId' => (int) $parentProductId,
                            'shopifyProductId' => (string) $shopifyProductId,
                            'source' => 'updateVariantInventory',
                        );
                    }
                } else {
                    $this->log("Failed to update variants after " . $maxRetries . " attempts . Last error: " . $lastErrorMessage, LOG_ERR);
                }
                // Continue with other updates even if this one failed
            }
        }

        // Then, update inventory quantities
        // FIX #149: Log diagnostic du nombre de variants prêts pour mise à jour stocks
        $nbVariantsStocks = count($inventoryQuantities);
        $this->log("Nombre de variants prêts pour mise à jour stocks: " . $nbVariantsStocks, LOG_INFO);

        if (!empty($inventoryQuantities)) {
            // Hotfix 2.5.7 (RÈGLE UNIQUE, Validate 26/09/2026) : AVANT, `current_shopify_quantity`
            // était d'abord posée ICI (seed) depuis `ProductVariant.inventoryQuantity` — un TOTAL
            // toutes localisations, retourné par un appel getProductVariants() dédié — puis
            // écrasée par fillInventoryReferenceQuantities() ci-dessous QUAND la lecture par
            // localisation réussissait. Le trou : si cette lecture échouait (réseau), le seed
            // fautif n'était JAMAIS effacé et l'article repartait quand même en DELTA avec un
            // changeFromQuantity FAUX — reproduction exacte du défaut corrigé par ce hotfix (trou
            // résiduel signalé par le Validate). La SEULE source de current_shopify_quantity /
            // on_hand_shopify_quantity est désormais cette lecture À LA LOCALISATION VISÉE :
            // aucun seed, aucun appel getProductVariants() supplémentaire (devenu inutile, il ne
            // servait qu'à produire ce seed).
            //
            // Les articles restés sans quantité de référence partiraient sinon en repli
            // `inventorySetOnHandQuantities` avec `changeFromQuantity = 0` — c'est-à-dire en
            // affirmant à Shopify que leur stock enregistré vaut zéro. Cette mutation étant un
            // COMPARE-AND-SWAP et non une écriture absolue, Shopify refuse dès que la quantité
            // réelle diffère : 25 produits sur 76 rejetés d'un coup chez un client le 21/09/2026,
            // leur stock restant à l'ancienne valeur.
            //
            // On lit donc les DEUX quantités de référence À LA LOCALISATION VISÉE : `available`
            // pour le chemin delta, `on_hand` pour le chemin de repli — chacun compare la sienne.
            $this->fillInventoryReferenceQuantities($inventoryQuantities);

            // Hotfix 2.5.7 : tout article dont NI current_shopify_quantity NI
            // on_hand_shopify_quantity n'a pu être lu à cette localisation N'EST PAS envoyé ce
            // cycle-ci (ni en delta avec une référence fausse, ni en repli avec une référence non
            // résolue à 0 fabriqué) — journalisé, compté, retenté au cycle suivant.
            $inventoryQuantities = $this->dropUnresolvedInventoryReferences($inventoryQuantities, 'updateVariantInventory');

            if (!empty($inventoryQuantities)) {
                $inventoryStockResult = $this->updateInventoryQuantities($inventoryQuantities);
            } else {
                // Hotfix 2.5.7 : tous les articles de ce lot ont été écartés (référence non
                // résolue à la localisation visée) — rien n'a été envoyé à Shopify, et ce n'est
                // surtout PAS un succès : `updateInventoryQuantities([])` renverrait `true` de
                // façon triviale (tableau vide), ce qui aurait mis à jour `last_stock_sync`
                // ci-dessous comme si le stock avait été synchronisé. Ces produits ne seraient
                // alors plus jamais retentés au cycle suivant.
                $inventoryStockResult = false;
                $this->log("updateVariantInventory - Aucune quantite envoyee (toutes les references de ce lot etaient non resolues) - last_stock_sync non mis a jour, retente au prochain cycle", LOG_WARNING);
            }

            // v2.3.0: Mettre à jour last_stock_sync pour tous les produits dont les stocks ont été poussés
            //
            // Hotfix 2.5.7 (review 3 couches 26/09/2026, CRITICAL) : AVANT, cette boucle stampait
            // INCONDITIONNELLEMENT tous les $dolProducts passés à la méthode dès que
            // $inventoryStockResult était vrai — y compris les produits dont l'article avait été
            // ÉCARTÉ par dropUnresolvedInventoryReferences() (référence non résolue à la
            // localisation visée). Ces produits n'auraient alors plus jamais été retentés avant
            // l'expiration normale de la fenêtre de 15 minutes. Désormais, seuls les produits dont
            // l'article a réellement survécu au filtrage (présent dans $inventoryQuantities via
            // `dol_product_id`, collecté à la construction du lot plus haut) sont stampés.
            //
            // ⚠️ Effet de bord accepté : un produit "Hors Ventes" ou sans variante Shopify
            // appariée (jamais ajouté à $inventoryQuantities, indépendamment de ce hotfix) ne voit
            // plus non plus sa propre ligne stampée par cette méthode — sans conséquence sur
            // l'éligibilité du produit PARENT (gouvernée par SA PROPRE ligne, non celle de ses
            // variantes, cf. les requêtes SQL de sélection de importProducts()), seulement sur une
            // ligne de bookkeeping qui n'était de toute façon jamais resynchronisée pour lui.
            if ($inventoryStockResult) {
                // Hotfix 2.5.7 (re-review 27/09/2026, CRITICAL) : invariant multi-boutiques
                // (CLAUDE.dolibarr.md §14, même motif que clearOffsaleActionStatus()) — filtrer par
                // `fk_store` dès que la boutique courante en a un, sans AUCUN filtre en
                // mono-boutique (fk_store == 0).
                $fkStore = (int) $this->shopifyApi->getStoreId();

                $syncedProductIds = array_flip(array_map(
                    static function ($iq) {
                        return (int) ($iq['dol_product_id'] ?? 0);
                    },
                    $inventoryQuantities
                ));

                foreach ($dolProducts as $dolProduct) {
                    if (!isset($dolProduct->id) || !$dolProduct->id) {
                        continue;
                    }

                    if (!isset($syncedProductIds[(int) $dolProduct->id])) {
                        $this->log("updateVariantInventory - last_stock_sync NON mis a jour pour le produit ID "
                            . (int)$dolProduct->id . " (article ecarte ce cycle-ci, cf. warnings ci-dessus) - retente au prochain cycle", LOG_INFO);
                        continue;
                    }

                    // Mettre à jour last_stock_sync du produit lui-même
                    $sqlUpdateStockSelf = "UPDATE " . MAIN_DB_PREFIX . $this->table_element
                        . " SET last_stock_sync = NOW() WHERE fk_product = ? AND entity = ?";
                    $paramsStockSelf = [(int)$dolProduct->id, (int)$this->entity];
                    if ($fkStore > 0) {
                        $sqlUpdateStockSelf .= " AND fk_store = ?";
                        $paramsStockSelf[] = $fkStore;
                    }
                    SqlUtils::executeQuery($this->db, $sqlUpdateStockSelf, "updating product last_stock_sync after updateVariantInventory", true, $paramsStockSelf);

                    // Mettre à jour last_stock_sync des variantes (si produit parent)
                    $sqlUpdateStockVariants = "UPDATE " . MAIN_DB_PREFIX . $this->table_element
                        . " SET last_stock_sync = NOW() WHERE fk_product_parent = ? AND entity = ?";
                    $paramsStockVariants = [(int)$dolProduct->id, (int)$this->entity];
                    if ($fkStore > 0) {
                        $sqlUpdateStockVariants .= " AND fk_store = ?";
                        $paramsStockVariants[] = $fkStore;
                    }
                    SqlUtils::executeQuery($this->db, $sqlUpdateStockVariants, "updating variants last_stock_sync after updateVariantInventory", true, $paramsStockVariants);

                    $this->log("ImportProducts::updateVariantInventory - last_stock_sync updated for product ID " . (int)$dolProduct->id, LOG_DEBUG);
                }
            }
        } else {
            $this->log("Aucun variant à mettre à jour pour les stocks (tableau vide)", LOG_INFO);
        }

        return true;
    }

    /**
     * Update inventory quantities using inventorySetQuantities mutation
     *
     * FIX v2.4.1 (review 50-11, CRITICAL) : le retry de cette boucle ne renvoie plus
     * systématiquement TOUT `$quantities` à ShopifyApi::inventorySetQuantities() — depuis le
     * scindage delta/fallback (cf. ShopifyApi::inventorySetQuantities()), un échec retryable
     * sur un SEUL sous-lot (ex. fallback compare-and-swap) faisait rejouer aussi le sous-lot
     * delta déjà appliqué avec succès (mutation additive `inventoryAdjustQuantities` -> delta
     * compté 2x, stock Shopify faussé). Désormais, quand la réponse agrégée expose
     * `retryableQuantities` (items des SEULS sous-lots en échec, cf.
     * ShopifyApi::aggregateInventoryResults()), `$quantities` est réduit à cette liste avant la
     * tentative suivante — un sous-lot réussi n'est jamais rejoué.
     *
     * @param array $quantities Array of inventory quantities
     * @return bool Success status
     */
    private function updateInventoryQuantities($quantities)
    {
        if (empty($quantities)) {
            return true;
        }

        // v2.0.36: Validate inventory IDs format before processing
        $validatedQuantities = [];
        foreach ($quantities as $qty) {
            $inventoryItemId = $qty['inventory_item_id'] ?? '';
            $locationId = $qty['location_id'] ?? '';
            $availableAdjustment = $qty['available_adjustment'] ?? 0;

            // Validate inventory item ID format (should be a GID like gid://shopify/InventoryItem/12345)
            if (empty($inventoryItemId)) {
                $this->log("Skipping inventory update - empty inventory_item_id", LOG_WARNING);
                continue;
            }

            if (!preg_match('/^gid:\/\/shopify\/InventoryItem\/\d+$/', $inventoryItemId)) {
                $this->log("Invalid inventory_item_id format: {$inventoryItemId} (expected: gid://shopify/InventoryItem/NUMBER)", LOG_WARNING);
                continue;
            }

            // Validate location ID format (should be a GID like gid://shopify/Location/12345)
            if (empty($locationId)) {
                $this->log("Skipping inventory update - empty location_id for item {$inventoryItemId}", LOG_WARNING);
                continue;
            }

            if (!preg_match('/^gid:\/\/shopify\/Location\/\d+$/', $locationId)) {
                $this->log("Invalid location_id format: {$locationId} (expected: gid://shopify/Location/NUMBER)", LOG_WARNING);
                continue;
            }

            // Validate adjustment is numeric
            if (!is_numeric($availableAdjustment)) {
                $this->log("Invalid available_adjustment: {$availableAdjustment} (expected numeric value) for item {$inventoryItemId}", LOG_WARNING);
                continue;
            }

            $validatedQuantities[] = $qty;
            $this->log("Validated inventory data - item: {$inventoryItemId}, location: {$locationId}, adjustment: {$availableAdjustment}", LOG_DEBUG);
        }

        if (empty($validatedQuantities)) {
            $this->log("No valid inventory quantities to update after validation", LOG_WARNING);
            return false;
        }

        $quantities = $validatedQuantities;

        // FIX v2.4.1 (hotfix) : SKU des items du lot, pour orienter le support dans les logs
        // d'erreur (Shopify n'attribue pas toujours ses userErrors à un item précis du lot).
        $skusInBatch = array_values(array_filter(array_map(static function ($qty) {
            return $qty['sku'] ?? null;
        }, $quantities)));

        // Setup retry logic
        $maxRetries = 3;
        $retryCount = 0;
        $successStatus = false;
        $permanentError = false;
        $lastErrorMessage = "";
        // FIX v2.4.1 : compte les items en échec de la DERNIÈRE tentative uniquement (évite de
        // compter plusieurs fois les mêmes items à chaque retry avant abandon)
        $lastFailedCount = 0;

        // Lists of error patterns that should not be retried (permanent errors)
        $permanentErrorPatterns = [
            "is invalid",
            "can't be blank",
            "not found",
            "does not exist",
            "access denied",
            "not authorized",
            "must include",
            "is not defined",
            "Field is not defined",
            "INVALID_FIELD",
            "INVALID_ARGUMENT",
            "provided invalid value"
        ];
        // Hotfix 2.6.2 : refus synthétiques (drapeau `refused`) cumulés sur toutes les tentatives
        $refusedTotal = 0;
        $lastAttemptRefused = 0;

        while ($retryCount < $maxRetries && !$successStatus && !$permanentError) {
            if ($retryCount > 0) {
                $this->log("Inventory update retry attempt " . ($retryCount + 1) . " of " . $maxRetries, LOG_INFO);
                sleep(2 * $retryCount); // Exponential backoff
            }

            try {
                // v2.0.36: Log detailed request information for debugging
                $quantitiesCount = count($quantities);
                $this->log("Sending inventorySetQuantities mutation with {$quantitiesCount} items (attempt " . ($retryCount + 1) . ")", LOG_INFO);

                // Log sample of quantities for debugging (first 3 items)
                $sampleQuantities = array_slice($quantities, 0, 3);
                foreach ($sampleQuantities as $qty) {
                    $this->log("Sample quantity data - inventory_item_id: {$qty['inventory_item_id']}, location_id: {$qty['location_id']}, available_adjustment: {$qty['available_adjustment']}", LOG_DEBUG);
                }

                $response = $this->shopifyApi->inventorySetQuantities($quantities);

                // v2.0.36: Log complete response for debugging (critical for a client issue)
                $responseJson = json_encode($response);
                $this->log("Full GraphQL response for inventorySetQuantities: " . $responseJson, LOG_DEBUG);

                // Check for top-level GraphQL errors
                // FIX v2.4.1 : !empty() au lieu de isset() — la réponse agrégée expose désormais
                // toujours la clé 'errors' (tableau vide si aucune erreur des 2 chemins delta/fallback)
                if (!empty($response->errors)) {
                    $errorDetails = json_encode($response->errors);
                    $this->log("GraphQL error on inventory update attempt " . ($retryCount + 1) . ": " . $errorDetails, LOG_WARNING);
                    $lastErrorMessage = $errorDetails;
                    // FIX v2.4.1 (review 50-11, MEDIUM) : cette branche (erreur GraphQL top-level)
                    // ne mettait pas à jour $lastFailedCount -> valeur périmée d'une tentative
                    // précédente remontée dans le résumé CRON. Erreur top-level = échec TOTAL du
                    // lot en cours (aucun item n'a pu être traité côté Shopify sur ce chemin).
                    $lastFailedCount = count($quantities);

                    // Check if this is a permanent error
                    if ($this->isPermanentError($response->errors, $permanentErrorPatterns)) {
                        $this->log("Detected permanent GraphQL error - stopping inventory retry attempts", LOG_WARNING);
                        $permanentError = true;
                    } else {
                        $this->log("Retryable GraphQL error - will attempt inventory update again", LOG_INFO);
                        // FIX v2.4.1 (review 50-11, CRITICAL) : ne rejouer QUE les sous-lots en
                        // échec (cf. ShopifyApi::aggregateInventoryResults()) — un sous-lot delta
                        // déjà appliqué avec succès ne doit JAMAIS être rejoué (mutation additive
                        // -> delta compté 2x, stock Shopify faussé).
                        if (!empty($response->retryableQuantities)) {
                            $quantities = $response->retryableQuantities;
                            $lastFailedCount = count($quantities);
                            $lastAttemptRefused = 0;
                            $skusInBatch = array_values(array_filter(array_map(static function ($qty) {
                                return $qty['sku'] ?? null;
                            }, $quantities)));
                            $this->log("Inventory update retry - lot réduit aux sous-lots en échec ("
                                . implode(', ', $response->failedFields ?? []) . "): " . count($quantities)
                                . " item(s)", LOG_INFO);
                        }
                        $retryCount++;
                    }
                    continue;
                }

                // Check for user errors in the response
                // FIX v2.4.1 (hotfix) : AVANT, cette condition testait la clé morte
                // `$response->data->inventorySetQuantities` (jamais présente — le champ GraphQL
                // retourné porte le nom de la mutation réellement exécutée, inventoryAdjustQuantities
                // OU inventorySetOnHandQuantities) → TOUJOURS fausse → les userErrors Shopify
                // (ex: compare-and-swap mismatch) n'étaient JAMAIS détectées ni loggées, d'où les
                // stocks divergents "corrigés" en silence. `inventorySetQuantities()` retourne
                // désormais `userErrors` déjà fusionné des 2 chemins (delta ET fallback).
                if (!empty($response->userErrors)) {
                    $userErrors = $response->userErrors;
                    $errorDetails = json_encode($userErrors);
                    $lastFailedCount = $response->failedCount ?? count($userErrors);
                    // FIX v2.4.1 : LOG_ERR (pas WARNING) + SKUs du lot pour orienter le support
                    $this->log("Inventory update error on attempt " . ($retryCount + 1)
                        . " (" . $lastFailedCount . " item(s), SKUs concernés: "
                        . (!empty($skusInBatch) ? implode(', ', $skusInBatch) : 'inconnus')
                        . "): " . $errorDetails, LOG_ERR);
                    $lastErrorMessage = $errorDetails;

                    // Hotfix 2.6.2 : les refus synthétiques (ligne sans référence de stock) sont définitifs
                    // pour LEUR ligne seulement ; ils ne rendent pas le lot permanent s'il reste des
                    // erreurs Shopify d'un autre sous-lot (potentiellement transitoires).
                    $refusedErrors = array_filter($userErrors, static function ($err) {
                        return is_object($err) && !empty($err->refused);
                    });
                    $otherErrors = array_values(array_filter($userErrors, static function ($err) {
                        return !(is_object($err) && !empty($err->refused));
                    }));
                    $lastAttemptRefused = count($refusedErrors);
                    $refusedTotal += $lastAttemptRefused;

                    // Check if this is a permanent user error
                    if (empty($otherErrors) || $this->isPermanentError($otherErrors, $permanentErrorPatterns)) {
                        $this->log("Detected permanent user error - stopping inventory retry attempts", LOG_ERR);
                        $permanentError = true;
                    } else {
                        $this->log("Retryable user error - will attempt inventory update again", LOG_INFO);
                        // FIX v2.4.1 (review 50-11, CRITICAL) : ne rejouer QUE les sous-lots en
                        // échec — cf. commentaire équivalent sur la branche errors[] ci-dessus.
                        // Un sous-lot delta réussi (userErrors vide sur inventoryAdjustQuantities)
                        // ne doit JAMAIS être renvoyé à inventorySetQuantities() sur ce retry.
                        if (!empty($response->retryableQuantities)) {
                            $quantities = $response->retryableQuantities;
                            $lastFailedCount = count($quantities);
                            $skusInBatch = array_values(array_filter(array_map(static function ($qty) {
                                return $qty['sku'] ?? null;
                            }, $quantities)));
                            $this->log("Inventory update retry - lot réduit aux sous-lots en échec ("
                                . implode(', ', $response->failedFields ?? []) . "): " . count($quantities)
                                . " item(s)", LOG_INFO);
                        }
                        $retryCount++;
                    }
                } else {
                    // Success - but let's log what exactly was successful
                    $successStatus = true;
                    $lastFailedCount = 0;
                    $lastAttemptRefused = 0;

                    // v2.0.36: Log detailed success information
                    // FIX v2.4.1 : la réponse agrégée peut contenir les 2 chemins (delta ET
                    // fallback) si le lot a été scindé — logger les deux si présents
                    $resultsByField = [
                        'inventoryAdjustQuantities' => $response->data->inventoryAdjustQuantities ?? null,
                        'inventorySetOnHandQuantities' => $response->data->inventorySetOnHandQuantities ?? null,
                    ];
                    $loggedAny = false;
                    foreach ($resultsByField as $field => $result) {
                        if ($result === null) {
                            continue;
                        }
                        $loggedAny = true;
                        if (isset($result->inventoryAdjustmentGroup)) {
                            $adjustmentGroup = $result->inventoryAdjustmentGroup;
                            $this->log("Successfully updated inventory via {$field} - adjustmentGroup ID: " . ($adjustmentGroup->id ?? 'N/A'), LOG_INFO);

                            if (isset($adjustmentGroup->changes)) {
                                $changesCount = count($adjustmentGroup->changes);
                                $this->log("Inventory changes applied via {$field}: {$changesCount} items", LOG_INFO);

                                // Log first few changes for debugging
                                foreach (array_slice($adjustmentGroup->changes, 0, 3) as $change) {
                                    $itemId = $change->inventoryItem->id ?? 'N/A';
                                    $locationId = $change->location->id ?? 'N/A';
                                    $delta = $change->delta ?? 'N/A';
                                    $this->log("Change applied - item: {$itemId}, location: {$locationId}, delta: {$delta}", LOG_DEBUG);
                                }
                            }
                        } else {
                            $this->log("Successfully updated inventory via {$field} - no adjustmentGroup details in response", LOG_INFO);
                        }
                    }
                    if (!$loggedAny) {
                        $this->log("Successfully updated inventory quantities - no data details in response", LOG_INFO);
                    }
                }
            } catch (Exception $e) {
                $errorMessage = $e->getMessage();
                $this->log("Exception on inventory update attempt " . ($retryCount + 1) . ": " . $errorMessage, LOG_WARNING);
                $lastErrorMessage = $errorMessage;

                // Check if the exception indicates a temporary error
                if (
                    stripos($errorMessage, "timeout") !== false ||
                    stripos($errorMessage, "connection") !== false ||
                    stripos($errorMessage, "network") !== false ||
                    stripos($errorMessage, "rate limit") !== false ||
                    stripos($errorMessage, "too many requests") !== false ||
                    stripos($errorMessage, "503") !== false ||
                    stripos($errorMessage, "502") !== false ||
                    stripos($errorMessage, "504") !== false
                ) {
                    $this->log("Retryable exception - will attempt inventory update again", LOG_INFO);
                    $retryCount++;
                } else {
                    $this->log("Non-retryable exception - stopping inventory retry attempts", LOG_WARNING);
                    $permanentError = true;
                }
            }
        }

        if (!$successStatus) {
            // FIX v2.4.1 (hotfix) : compteur d'échecs remonté à l'appelant (résumé CRON visible),
            // incrémenté une seule fois (pas à chaque tentative de retry) avec le compte de la
            // dernière tentative connue
            $failedItemsThisBatch = $lastFailedCount > 0 ? $lastFailedCount : count($quantities);
            // Refus déjà inclus dans le compte de la dernière tentative : on les retire puis on
            // ajoute le cumul de toutes les tentatives (un refus n'est jamais rejoué).
            $failedItemsThisBatch = max($failedItemsThisBatch - $lastAttemptRefused, 0) + $refusedTotal;
            $this->stockSyncFailedCount += $failedItemsThisBatch;

            if ($permanentError) {
                $this->log("Failed to update inventory due to permanent error (" . $failedItemsThisBatch
                    . " item(s), SKUs: " . (!empty($skusInBatch) ? implode(', ', $skusInBatch) : 'inconnus')
                    . "): " . $lastErrorMessage, LOG_ERR);
            } else {
                $this->log("Failed to update inventory after " . $maxRetries . " attempts (" . $failedItemsThisBatch
                    . " item(s), SKUs: " . (!empty($skusInBatch) ? implode(', ', $skusInBatch) : 'inconnus')
                    . "). Last error: " . $lastErrorMessage, LOG_ERR);
            }
            return false;
        }

        if ($refusedTotal > 0) {
            // Le retry des autres sous-lots a réussi, mais des lignes ont été refusées : jamais un succès.
            $this->stockSyncFailedCount += $refusedTotal;
            $this->log("Inventory update partial: " . $refusedTotal . " item(s) refused (référence de stock inconnue)", LOG_ERR);
            return false;
        }

        return true;
    }

    /**
     * Get product options from Dolibarr
     *
     * Hotfix 2.6.2 : les attributs de MÊME libellé (règle partagée avec l'import, cf.
     * ShopifyProductImporter::optionLabelKey()) sont fusionnés en UNE option (valeurs unies) — Shopify
     * refuse les options homonymes et en limite le nombre (3). Chaque option porte `attributeIds`
     * (rowid Dolibarr fusionnés, croissants) et `labels` (libellés d'origine distincts).
     *
     * @param object $dolProduct Dolibarr product
     * @return array Array of product options
     */
    protected function getProductOptions($dolProduct)
    {
        // On travaille uniquement avec des objets Product
        $productId = $dolProduct->id;

        $this->log("Getting product options for product: " . $dolProduct->ref . " (ID: " . $productId . ")", LOG_DEBUG);

        $sql = "SELECT DISTINCT pa.rowid, pa.ref, pa.label
                FROM " . MAIN_DB_PREFIX . "product_attribute pa
                INNER JOIN " . MAIN_DB_PREFIX . "product_attribute_value pav ON pav.fk_product_attribute = pa.rowid
                INNER JOIN " . MAIN_DB_PREFIX . "product_attribute_combination2val pac2v ON pac2v.fk_prod_attr_val = pav.rowid
                INNER JOIN " . MAIN_DB_PREFIX . "product_attribute_combination pac ON pac2v.fk_prod_combination = pac.rowid
                WHERE pac.fk_product_parent = ?
                ORDER BY pa.label, pa.rowid";

        $result = SqlUtils::executeQuery($this->db, $sql, "getting product options", true, [(int)$productId]);

        $attributes = [];
        while ($obj = $this->db->fetch_object($result)) {
            // Get all possible values for this attribute
            $sql_values = "SELECT DISTINCT pav.value
                        FROM " . MAIN_DB_PREFIX . "product_attribute_value pav
                        INNER JOIN " . MAIN_DB_PREFIX . "product_attribute_combination2val pac2v ON pac2v.fk_prod_attr_val = pav.rowid
                        INNER JOIN " . MAIN_DB_PREFIX . "product_attribute_combination pac ON pac2v.fk_prod_combination = pac.rowid
                        WHERE pav.fk_product_attribute = ?
                        AND pac.fk_product_parent = ?";

            $result_values = SqlUtils::executeQuery($this->db,
                $sql_values,
                "getting attribute values",
                true,
                [(int)$obj->rowid, (int)$productId]
            );
            $values = [];
            while ($val = $this->db->fetch_object($result_values)) {
                $values[] = $val->value;
            }

            if ($result_values) {
                $this->db->free($result_values);
            }

            if (!empty($values)) {
                $attributes[] = [
                    'rowid' => (int) $obj->rowid,
                    'label' => $obj->label,
                    'values' => $values,
                ];
            }
        }

        if ($result) {
            $this->db->free($result);
        }

        // Jeux d'attributs portés par chaque déclinaison : deux attributs homonymes portés ENSEMBLE par une même
        // déclinaison ne sont pas fusionnés (le produit sain garde ses deux options distinctes).
        $sqlCombinations = "SELECT pac.rowid AS combination_id, pav.fk_product_attribute AS attribute_id
                FROM " . MAIN_DB_PREFIX . "product_attribute_combination pac
                INNER JOIN " . MAIN_DB_PREFIX . "product_attribute_combination2val pac2v ON pac2v.fk_prod_combination = pac.rowid
                INNER JOIN " . MAIN_DB_PREFIX . "product_attribute_value pav ON pav.rowid = pac2v.fk_prod_attr_val
                WHERE pac.fk_product_parent = ?";
        $resultCombinations = SqlUtils::executeQuery($this->db, $sqlCombinations, "getting variant attribute sets", true, [(int)$productId]);
        $variantAttributeSets = [];
        while ($combination = $this->db->fetch_object($resultCombinations)) {
            $variantAttributeSets[(int) $combination->combination_id][] = (int) $combination->attribute_id;
        }
        if ($resultCombinations) {
            $this->db->free($resultCombinations);
        }

        $options = self::mergeOptionsByLabel($attributes, array_values($variantAttributeSets));
        foreach ($options as $mergedOption) {
            if (count($mergedOption['attributeIds']) > 1) {
                $this->log("getProductOptions - produit " . $dolProduct->ref . " : attributs Dolibarr #" . implode(', #', $mergedOption['attributeIds'])
                    . " de même libellé fusionnés en une seule option Shopify « " . $mergedOption['name'] . " » ("
                    . count($mergedOption['values']) . " valeurs)", LOG_WARNING);
            }
        }

        // If no options found but we have variants, create a default option
        if (empty($options)) {
            $sql = "SELECT COUNT(*) as count FROM " . MAIN_DB_PREFIX . "product_attribute_combination
                    WHERE fk_product_parent = ?";
            $result = SqlUtils::executeQuery($this->db, $sql, "counting product variants", true, [(int)$productId]);
            if ($result && ($obj = $this->db->fetch_object($result)) && $obj->count > 0) {
                $this->log("No options found but product has variants . Creating default option .", LOG_WARNING);
                $options[] = [
                    'name' =>  'Variant',
                    'values' =>  ['Default'],
                    'attributeIds' => [],
                    'labels' => ['Variant'],
                ];
            }
            if ($result) {
                $this->db->free($result);
            }
        }

        $this->log("Product options: " . print_r($options, true), LOG_DEBUG);
        return $options;
    }

    /**
     * Partage PUR des déclinaisons d'un parent entre « en vente » et « hors vente » (hotfix 2.6.5).
     *
     * SEULE définition du hors vente (boucle de prepareProductData() et gardes G1/G2 de syncProduct()) : la valeur
     * est lue dans `status` (renseigné par Product::fetch()) sinon `tosell` ; hors vente ⇔ valeur non nulle, non vide
     * et égale à 0 (`0`, `'0'`). Une valeur nulle ou vide = EN vente (défaut historique). Aucun effet de bord.
     *
     * @param array $variants Déclinaisons (objets Product)
     * @return array{sellable:array,offSale:array} Objets d'origine, ordre conservé
     * @since 2.6.5
     */
    public static function partitionVariantsBySaleStatus(array $variants)
    {
        $partition = ['sellable' => [], 'offSale' => []];
        foreach ($variants as $variant) {
            $sellStatus = isset($variant->status) ? $variant->status : ($variant->tosell ?? null);
            if ($sellStatus !== null && $sellStatus !== '' && ($sellStatus == 0 || $sellStatus === '0')) {
                $partition['offSale'][] = $variant;
            } else {
                $partition['sellable'][] = $variant;
            }
        }
        return $partition;
    }

    /**
     * Références des déclinaisons, séparées par des virgules, bornées à 10 (suffixe « , ... » au-delà) ; jamais de libellé.
     *
     * @param array $variants Déclinaisons (objets Product)
     * @return string
     * @since 2.6.5
     */
    private static function formatVariantRefsBounded(array $variants)
    {
        $refs = [];
        foreach ($variants as $variant) {
            $refs[] = (string) $variant->ref;
        }
        return implode(', ', array_slice($refs, 0, 10)) . (count($refs) > 10 ? ', ...' : '');
    }

    /**
     * Vrai si le parent a des déclinaisons dont AUCUNE n'est en vente (jamais pour un produit simple : liste vide).
     *
     * @param array|null $variants Déclinaisons du parent
     * @return bool
     * @since 2.6.5
     */
    private function hasNoVariantOnSale($variants)
    {
        if (empty($variants) || !is_array($variants)) {
            return false;
        }
        $partition = self::partitionVariantsBySaleStatus($variants);
        return empty($partition['sellable']);
    }

    /**
     * Fusion PURE des attributs Dolibarr de même libellé en options Shopify (hotfix 2.6.2, AC1).
     *
     * Entrée : liste d'attributs `['rowid' => int, 'label' => string, 'values' => string[]]`, DANS L'ORDRE
     * (libellé, rowid) de la requête. Sortie : une option par clé de libellé (ShopifyProductImporter::
     * optionLabelKey()), dans l'ordre de première apparition ; nom = libellé du premier membre ; valeurs unies
     * (ordre de première apparition, dédoublonnées à l'identique) ; `attributeIds` croissants ; `labels` =
     * libellés d'origine distincts. Aucun effet de bord.
     *
     * Deux attributs homonymes ne sont fusionnés que si AUCUNE déclinaison ne porte les deux
     * (`$variantAttributeSets`, une liste de rowid d'attributs par déclinaison) : sinon ils restent deux options
     * distinctes, comme avant le hotfix. Sans `$variantAttributeSets` (null), la fusion est inconditionnelle.
     *
     * @param array      $attributes           Attributs
     * @param array|null $variantAttributeSets Rowid d'attributs portés par chaque déclinaison
     * @return array<int,array{name:string,values:array,attributeIds:array,labels:array}>
     * @since 2.6.2
     */
    public static function mergeOptionsByLabel(array $attributes, ?array $variantAttributeSets = null)
    {
        $groups = [];
        foreach ($attributes as $attribute) {
            $label = (string) $attribute['label'];
            $attributeId = (int) $attribute['rowid'];
            $key = ShopifyProductImporter::optionLabelKey($label);

            // Premier groupe de même clé dont aucun membre n'est porté avec cet attribut par une même déclinaison.
            $target = null;
            foreach ($groups as $index => $group) {
                if ($group['key'] !== $key) {
                    continue;
                }
                $together = false;
                foreach ((array) $variantAttributeSets as $variantAttributes) {
                    $variantAttributes = array_map('intval', (array) $variantAttributes);
                    if (in_array($attributeId, $variantAttributes, true) && array_intersect($group['attributeIds'], $variantAttributes)) {
                        $together = true;
                        break;
                    }
                }
                if (!$together) {
                    $target = $index;
                    break;
                }
            }
            if ($target === null) {
                $groups[] = ['key' => $key, 'name' => $label, 'values' => [], 'attributeIds' => [], 'labels' => []];
                $target = count($groups) - 1;
            }

            foreach ((array) $attribute['values'] as $value) {
                if (!in_array($value, $groups[$target]['values'], true)) {
                    $groups[$target]['values'][] = $value;
                }
            }
            $groups[$target]['attributeIds'][] = $attributeId;
            if (!in_array($label, $groups[$target]['labels'], true)) {
                $groups[$target]['labels'][] = $label;
            }
        }
        foreach ($groups as &$group) {
            sort($group['attributeIds']);
            unset($group['key']);
        }
        unset($group);
        return array_values($groups);
    }

    /**
     * Résolution PURE des valeurs d'une déclinaison contre les options (fusionnées) du produit (hotfix 2.6.2,
     * AC1) : chaque valeur brute (`optionName` = libellé d'attribut, `name` = valeur, `attributeId` facultatif)
     * est rattachée à l'option de même clé de libellé ; une valeur absente des valeurs de l'option est
     * « non appariée ». Si une déclinaison porte une valeur pour DEUX attributs homonymes, celle de
     * l'attribut au plus petit rowid est retenue (`conflicts` en garde la trace).
     *
     * @param array $rawOptions     Options brutes de la déclinaison
     * @param array $productOptions Sortie de getProductOptions()
     * @return array{byName:array,unmatched:array,conflicts:array}
     * @since 2.6.2
     */
    public static function resolveVariantOptions(array $rawOptions, array $productOptions)
    {
        $nameByKey = [];
        $nameByAttributeId = [];
        $valuesByName = [];
        foreach ($productOptions as $productOption) {
            foreach ((array) ($productOption['attributeIds'] ?? []) as $optionAttributeId) {
                $nameByAttributeId[(int) $optionAttributeId] = $productOption['name'];
            }
            $valuesByName[$productOption['name']] = array_map(function ($value) {
                return is_array($value) ? ($value['name'] ?? '') : $value;
            }, (array) $productOption['values']);
            $nameByKey[ShopifyProductImporter::optionLabelKey($productOption['name'])] = $productOption['name'];
            foreach ((array) ($productOption['labels'] ?? []) as $label) {
                $nameByKey[ShopifyProductImporter::optionLabelKey($label)] = $productOption['name'];
            }
        }

        $byName = [];
        $unmatched = [];
        $conflicts = [];
        foreach ($rawOptions as $raw) {
            // « 0 » est une valeur valide : on écarte seulement l'absence (null) et la chaîne vide.
            if (!isset($raw['optionName'], $raw['name']) || (string) $raw['optionName'] === '' || (string) $raw['name'] === '') {
                continue;
            }
            $attributeId = isset($raw['attributeId']) ? (int) $raw['attributeId'] : 0;
            $key = ShopifyProductImporter::optionLabelKey($raw['optionName']);
            // L'identifiant d'attribut prime (deux options homonymes non fusionnées gardent chacune leurs valeurs).
            $canonical = ($attributeId > 0 && isset($nameByAttributeId[$attributeId])) ? $nameByAttributeId[$attributeId] : ($nameByKey[$key] ?? null);
            if ($canonical === null || !in_array((string) $raw['name'], array_map('strval', $valuesByName[$canonical]), true)) {
                $unmatched[] = ['optionName' => $raw['optionName'], 'name' => $raw['name']];
                continue;
            }
            if (isset($byName[$canonical])) {
                $kept = $byName[$canonical];
                if ($attributeId > 0 && ($kept['attributeId'] === 0 || $attributeId < $kept['attributeId'])) {
                    $conflicts[$canonical] = ['kept' => $raw['name'], 'ignored' => $kept['name']];
                    $byName[$canonical] = ['optionName' => $canonical, 'name' => $raw['name'], 'attributeId' => $attributeId];
                } else {
                    $conflicts[$canonical] = ['kept' => $kept['name'], 'ignored' => $raw['name']];
                }
                continue;
            }
            $byName[$canonical] = ['optionName' => $canonical, 'name' => $raw['name'], 'attributeId' => $attributeId];
        }
        return ['byName' => $byName, 'unmatched' => $unmatched, 'conflicts' => $conflicts];
    }

    /**
     * Get variant options from Dolibarr product
     *
     * @param object $dolProductVariant Dolibarr product variant
     * @return array Array of options with name and optionName
     */
    protected function getVariantOptions($dolProductVariant)
    {
        $options = [];

        // Get the variant attributes from the combination table
        $sql = "SELECT pa.rowid as attribute_id, pa.ref as attribute_ref, pa.label as attribute_label,
                pav.ref as value_ref, pav.value
                FROM " . MAIN_DB_PREFIX . "product_attribute_combination pac
                LEFT JOIN " . MAIN_DB_PREFIX . "product_attribute_combination2val pac2v ON pac2v.fk_prod_combination = pac.rowid
                LEFT JOIN " . MAIN_DB_PREFIX . "product_attribute_value pav ON pac2v.fk_prod_attr_val = pav.rowid
                LEFT JOIN " . MAIN_DB_PREFIX . "product_attribute pa ON pav.fk_product_attribute = pa.rowid
                WHERE pac.fk_product_child = ?";

        $result = SqlUtils::executeQuery($this->db, $sql, "getting variant options", true, [(int)$dolProductVariant->id]);

        while ($option = $this->db->fetch_object($result)) {
            // « 0 » est une valeur valide (empty('0') est vrai en PHP) : on écarte seulement NULL et la chaîne vide.
            if ($option->attribute_label !== null && $option->attribute_label !== '' && $option->value !== null && $option->value !== '') {
                $options[] = [
                    'name' =>  $option->value,
                    'optionName' =>  $option->attribute_label,
                    'attributeId' => isset($option->attribute_id) ? (int) $option->attribute_id : 0
                ];
            }
        }

        if ($result) {
            $this->db->free($result);
        }

        if (empty($options)) {
            $this->log("No options found for variant " . $dolProductVariant->ref . " . Using default title .", LOG_WARNING);
            $options[] = [
                'name' =>  'Default Title',
                'optionName' =>  'Title'
            ];
        }

        return $options;
    }

    /**
     * Convert weight unit from Dolibarr to Shopify format
     *
     * @param object $dolproduct Dolibarr product object
     * @return array Array with weight value and unit
     */
    private function convertWeightUnit($dolproduct)
    {
        $weight = $dolproduct->weight;
        $shopifyweightunits = 'POUNDS'; // Default weight unit

        // Convert weight based on Dolibarr weight units
        switch ($dolproduct->weight_units) {
            case 0: // kg
                $shopifyweightunits = 'KILOGRAMS';
                break;
            case 99: // pound
                $shopifyweightunits = 'POUNDS';
                break;
            case -3: // grams
                $shopifyweightunits = 'GRAMS';
                break;
            case 98: // ounce
                $shopifyweightunits = 'OUNCES';
                break;
            case 3: // ton
                $weight = $weight * 1000; // Convert ton to kg
                $shopifyweightunits = 'KILOGRAMS';
                break;
            case -6: // milligram
                $weight = $weight / 1000; // Convert mg to g
                $shopifyweightunits = 'GRAMS';
                break;
        }

        return array(
            'weight' => (float)$weight,
            'unit' => $shopifyweightunits
        );
    }

    /**
     * Get country code for a Dolibarr country ID
     *
     * @param int $countryId Dolibarr country ID
     * @return string ISO country code
     */
    private function getProductCountryCode($countryId)
    {
        try {
            if (empty($countryId) || $countryId <= 0) {
                $this->log("Invalid country ID: " . $countryId . ", using default 'FR'", LOG_WARNING);
                return 'FR';
            }

            $sql = "SELECT code FROM " . MAIN_DB_PREFIX . "c_country WHERE rowid = ?";
            $result = SqlUtils::executeQuery($this->db, $sql, "getting country code", false, [(int)$countryId]);

            if ($result && ($obj = $this->db->fetch_object($result))) {
                $code = $obj->code;
                $this->db->free($result);
                return $code;
            } else {
                $this->log("Country ID not found: " . $countryId . ", using default 'FR'", LOG_WARNING);
                if ($result) {
                    $this->db->free($result);
                }
                return 'FR';
            }
        } catch (Exception $e) {
            $this->log("Error getting country code: " . $e->getMessage() . ", using default 'FR'", LOG_ERR);
            return 'FR';
        }
    }

    /**
     * Determine if an error is permanent (non-retryable) based on error messages
     *
     * @param mixed $errors Error object or array from API response
     * @param array $permanentErrorPatterns List of string patterns that indicate permanent errors
     * @return bool True if the error is permanent and should not be retried
     */
    private function isPermanentError($errors, $permanentErrorPatterns)
    {
        // Handle different error formats
        if (is_array($errors)) {
            // Array of error objects
            foreach ($errors as $error) {
                if (isset($error->message)) {
                    $errorMessage = $error->message;
                } elseif (isset($error->field) && isset($error->message)) {
                    $errorMessage = $error->field . ': ' . $error->message;
                } else {
                    $errorMessage = json_encode($error);
                }

                // Check if this error matches any permanent error pattern
                foreach ($permanentErrorPatterns as $pattern) {
                    if (stripos($errorMessage, $pattern) !== false) {
                        $this->log("Permanent error detected: '" . $pattern . "' in message: " . $errorMessage, LOG_WARNING);
                        return true;
                    }
                }
            }
        } elseif (is_object($errors)) {
            // Single error object or object with nested errors
            if (isset($errors->message)) {
                $errorMessage = $errors->message;

                // Check against patterns
                foreach ($permanentErrorPatterns as $pattern) {
                    if (stripos($errorMessage, $pattern) !== false) {
                        $this->log("Permanent error detected: '" . $pattern . "' in message: " . $errorMessage, LOG_WARNING);
                        return true;
                    }
                }
            } elseif (isset($errors->errors) && is_array($errors->errors)) {
                // Nested errors array
                return $this->isPermanentError($errors->errors, $permanentErrorPatterns);
            } else {
                // Unknown error format, convert to string
                $errorMessage = json_encode($errors);
                foreach ($permanentErrorPatterns as $pattern) {
                    if (stripos($errorMessage, $pattern) !== false) {
                        $this->log("Permanent error detected: '" . $pattern . "' in message: " . $errorMessage, LOG_WARNING);
                        return true;
                    }
                }
            }
        } else {
            // String or other format
            $errorMessage = (string)$errors;
            foreach ($permanentErrorPatterns as $pattern) {
                if (stripos($errorMessage, $pattern) !== false) {
                    $this->log("Permanent error detected: '" . $pattern . "' in message: " . $errorMessage, LOG_WARNING);
                    return true;
                }
            }
        }

        // No permanent error patterns matched
        return false;
    }

    /**
     * Get MIME type from filename
     *
     * @param string $filename Filename
     * @return string MIME type
     */
    /**
     * Valide les variantes avant synchronisation avec Shopify pour éviter les erreurs d'API
     * Vérifie également les métachamps existants pour préserver la compatibilité
     *
     * @param array $variants Tableau des données de variantes à valider
     * @param array $productOptions Options définies au niveau du produit
     * @param string|null $shopifyProductId ID du produit Shopify si existant
     * @return array Tableau des variantes validées
     */
    private function validateVariantsBeforeSync($variants, $productOptions, $shopifyProductId = null)
    {
        $this->log("Validating " . count($variants) . " variants before API sync", LOG_DEBUG);

        if (empty($variants)) {
            return $variants;
        }

        // Extraire les noms des options du produit
        $productOptionNames = array_map(function($option) {
            return $option['name'];
        }, $productOptions);

        $validatedVariants = [];
        $index = 0;

        foreach ($variants as $variant) {
            $valid = true;
            $index++;

            // Vérifier si la variante a des options
            if (empty($variant['optionValues'])) {
                $this->log("Validation failed: Variant at index " . $index . " has no optionValues", LOG_WARNING);
                $valid = false;
                continue;
            }

            // Vérifier que la variante a exactement une valeur pour chaque option du produit
            $optionsInVariant = [];
            foreach ($variant['optionValues'] as $optionValue) {
                if (empty($optionValue['optionName'])) {
                    $this->log("Validation failed: Option value in variant at index " . $index . " has no optionName", LOG_WARNING);
                    $valid = false;
                    continue;
                }

                // Validation spéciale pour tous les types d'options avec prise en compte des métachamps
                if (!empty($optionValue['optionName']) && isset($optionValue['name']) && (string) $optionValue['name'] !== '') {
                    // Récupérer éventuellement l'ID Shopify du produit parent si disponible
                    $shopifyProductId = null;
                    if (!empty($variant['shopifyProductId'])) {
                        $shopifyProductId = $variant['shopifyProductId'];
                    } elseif (!empty($dolProduct->shopify_id)) {
                        $shopifyProductId = $dolProduct->shopify_id;
                    }

                    // Valider et adapter la valeur en fonction des métachamps existants
                    $validationResult = $this->validateOptionValue(
                        $optionValue['optionName'],
                        $optionValue['name'],
                        $shopifyProductId
                    );

                    if (!$validationResult['status']) {
                        $this->log("Validation failed: Variant at index " . $index . " (SKU: " . ($variant['sku'] ?? 'unknown') .
                            ") has invalid value '" . $optionValue['name'] . "' for option '" . $optionValue['optionName'] .
                            "' which might not be compatible with Shopify metafields", LOG_WARNING);
                        $valid = false;
                        continue;
                    }

                    // Si la valeur a été adaptée, mettre à jour la valeur dans le variant
                    if ($validationResult['adaptedValue'] !== $optionValue['name']) {
                        $this->log("Adapted value for option " . $optionValue['optionName'] . ": '" .
                            $optionValue['name'] . "' → '" . $validationResult['adaptedValue'] .
                            "' for variant " . ($variant['sku'] ?? 'unknown'), LOG_INFO);
                        $optionValue['name'] = $validationResult['adaptedValue'];
                    }

                    // Si un métachamp a été trouvé, le stocker pour mise à jour ultérieure
                    if (!empty($validationResult['metafield'])) {
                        if (!isset($variant['metafields'])) {
                            $variant['metafields'] = [];
                        }
                        $variant['metafields'][$optionValue['optionName']] = $validationResult['metafield'];
                    }
                }

                $optionsInVariant[] = $optionValue['optionName'];
            }

            // Vérifier si toutes les options du produit sont présentes dans la variante
            $missingOptions = array_diff($productOptionNames, $optionsInVariant);
            if (!empty($missingOptions)) {
                $this->log("Validation failed: Variant at index " . $index . " (SKU: " . ($variant['sku'] ?? 'unknown') .
                    ") is missing values for options: " . implode(', ', $missingOptions), LOG_WARNING);
                $valid = false;
                continue;
            }

            // Vérifier s'il y a des options en trop dans la variante
            $extraOptions = array_diff($optionsInVariant, $productOptionNames);
            if (!empty($extraOptions)) {
                $this->log("Validation failed: Variant at index " . $index . " (SKU: " . ($variant['sku'] ?? 'unknown') .
                    ") has extra options not defined in product: " . implode(', ', $extraOptions), LOG_WARNING);
                $valid = false;
                continue;
            }

            // Vérifier si la variante a des doublons d'options
            if (count($optionsInVariant) !== count(array_unique($optionsInVariant))) {
                $this->log("Validation failed: Variant at index " . $index . " (SKU: " . ($variant['sku'] ?? 'unknown') .
                    ") has duplicate option values", LOG_WARNING);
                $valid = false;
                continue;
            }

            // Si toutes les validations ont réussi, ajouter la variante au tableau des variantes validées
            if ($valid) {
                $validatedVariants[] = $variant;
            }
        }

        $this->log("Validation completed. " . count($validatedVariants) . " variants passed validation out of " .
            count($variants) . " total variants", LOG_INFO);

        return $validatedVariants;
    }

    /**
     * Valide et adapte les valeurs d'option en fonction du type d'option et des métachamps existants
     * Cette fonction est une passerelle vers des validateurs spécifiques selon le type d'option
     * Si le produit existe déjà sur Shopify, elle tente de conserver les métachamps associés
     *
     * @param string $optionName Nom de l'option (ex: 'Color', 'Size', etc.)
     * @param string $optionValue Valeur de l'option à valider
     * @param string|null $shopifyProductId ID du produit Shopify si existant
     * @return array Tableau associatif avec status (bool) et adaptedValue (string)
     */
    private function validateOptionValue($optionName, $optionValue, $shopifyProductId = null)
    {
        // Normaliser le nom de l'option pour les comparaisons
        $normalizedOptionName = strtolower(trim($optionName));
        $result = [
            'status' => false,
            'adaptedValue' => $optionValue,
            'metafield' => null
        ];

        // Si un produit Shopify existe, vérifier les métachamps associés
        if (!empty($shopifyProductId)) {
            $metafieldInfo = $this->shopifyApi->getProductOptionMetafield($shopifyProductId, $optionName);

            if ($metafieldInfo !== null) {
                $this->log("Found existing metafield for option '{$optionName}' on product {$shopifyProductId}: " .
                    $metafieldInfo['key'], LOG_INFO);
                $result['metafield'] = $metafieldInfo;

                // Vérifier si la valeur actuelle est compatible avec le métachamp
                // Si non, on pourrait ajuster la valeur pour la rendre compatible
                $isCompatible = $this->checkMetafieldCompatibility(
                    $normalizedOptionName,
                    $optionValue,
                    $metafieldInfo['key'],
                    $metafieldInfo['data']['value'] ?? null
                );

                if ($isCompatible) {
                    // La valeur est compatible avec le métachamp existant
                    $this->log("Value '{$optionValue}' is compatible with existing metafield {$metafieldInfo['key']}", LOG_DEBUG);
                    $result['status'] = true;
                    return $result;
                } else {
                    // Tenter d'adapter la valeur pour la rendre compatible
                    $adaptedValue = $this->adaptValueForMetafield(
                        $normalizedOptionName,
                        $optionValue,
                        $metafieldInfo['key']
                    );

                    if ($adaptedValue !== null) {
                        $this->log("Adapted value '{$optionValue}' to '{$adaptedValue}' for metafield compatibility", LOG_INFO);
                        $result['status'] = true;
                        $result['adaptedValue'] = $adaptedValue;
                        return $result;
                    }
                }
            }
        }

        // Si pas de produit Shopify ou pas de métachamp associé, ne pas faire de validation stricte
        // Les options sans metafields peuvent avoir n'importe quelle valeur valide non vide
        if (trim((string) $optionValue) === '') {
            $this->log("Warning: Empty value for option '{$optionName}'", LOG_WARNING);
            $result['status'] = false;
        } else {
            // Si pas de metafield associé, la valeur est acceptable telle quelle
            $this->log("Option '{$optionName}' has no associated metafield, accepting value '{$optionValue}' as-is", LOG_DEBUG);
            $result['status'] = true;
        }

        return $result;
    }

    /**
     * Vérifie si une valeur d'option est compatible avec un métachamp existant
     *
     * @param string $optionType Type d'option normalisé (ex: 'color')
     * @param string $optionValue Valeur d'option
     * @param string $metafieldKey Clé du métachamp
     * @param string|null $metafieldValue Valeur actuelle du métachamp
     * @return bool True si compatible, false sinon
     */
    private function checkMetafieldCompatibility($optionType, $optionValue, $metafieldKey, $metafieldValue = null)
    {
        // Cas spécial pour le métachamp color-pattern
        if ($metafieldKey === 'shopify.color-pattern') {
            // Vérifier si la valeur actuelle est déjà dans le métachamp (format JSON)
            if ($metafieldValue !== null) {
                $patterns = json_decode($metafieldValue, true);
                if (is_array($patterns)) {
                    foreach ($patterns as $pattern) {
                        if (
                            isset($pattern['name']) &&
                            strcasecmp(trim($pattern['name']), trim($optionValue)) === 0
                        ) {
                            return true;
                        }
                    }
                }
            }

            // Sinon, vérifier avec la validation standard
            return $this->validateColorOptionValue($optionValue);
        }

        // Traitement pour d'autres types de métachamps
        // Ajouter des cas spécifiques pour d'autres métachamps au besoin

        // Par défaut, utiliser la validation standard selon le type d'option
        if (in_array($optionType, ['color', 'colour', 'couleur'])) {
            return $this->validateColorOptionValue($optionValue);
        } elseif (in_array($optionType, ['material', 'matériau', 'matière'])) {
            return $this->validateMaterialOptionValue($optionValue);
        } elseif (in_array($optionType, ['pattern', 'motif'])) {
            return $this->validatePatternOptionValue($optionValue);
        }

        // Par défaut, accepter toute valeur non vide
        return !empty(trim($optionValue));
    }

    /**
     * Adapte une valeur d'option pour la rendre compatible avec un métachamp
     *
     * @param string $optionType Type d'option normalisé (ex: 'color')
     * @param string $optionValue Valeur d'option originale
     * @param string $metafieldKey Clé du métachamp
     * @return string|null Valeur adaptée ou null si impossible à adapter
     */
    private function adaptValueForMetafield($optionType, $optionValue, $metafieldKey)
    {
        // Normaliser la valeur
        $normalizedValue = trim($optionValue);

        // Cas spécial pour le métachamp color-pattern
        if ($metafieldKey === 'shopify.color-pattern' && in_array($optionType, ['color', 'colour', 'couleur'])) {
            // Rechercher une couleur standard équivalente
            $validColors = [
                // Liste simplifiée des couleurs standard
                'Black' => ['noir', 'black', 'schwarz', 'negro'],
                'White' => ['blanc', 'white', 'weiss', 'blanco'],
                'Red' => ['rouge', 'red', 'rot', 'rojo'],
                'Blue' => ['bleu', 'blue', 'blau', 'azul'],
                'Green' => ['vert', 'green', 'grün', 'verde'],
                'Yellow' => ['jaune', 'yellow', 'gelb', 'amarillo'],
                'Gray' => ['gris', 'grey', 'gray', 'grau', 'gris'],
                'Brown' => ['marron', 'brun', 'brown', 'braun', 'marrón']
            ];

            foreach ($validColors as $standard => $variations) {
                foreach ($variations as $variation) {
                    if (strcasecmp($normalizedValue, $variation) === 0) {
                        return $standard;
                    }
                }
            }

            // Si c'est un code hexadécimal sans #, ajouter le #
            if (preg_match('/^[0-9A-F]{6}$/i', $normalizedValue)) {
                return '#' . $normalizedValue;
            }
        }

        // Traitement pour d'autres types de métachamps
        // Logique similaire pour d'autres types de métachamps

        // Si aucune adaptation n'est possible, retourner null
        return null;
    }

    /**
     * Valide les valeurs de couleur pour s'assurer qu'elles sont compatibles avec le métachamp shopify.color-pattern
     *
     * @param string $colorValue Valeur de couleur à valider
     * @return bool True si la valeur de couleur est valide, false sinon
     */
    private function validateColorOptionValue($colorValue)
    {
        // Liste des valeurs de couleur standard acceptées par Shopify
        // Ces valeurs fonctionneront correctement avec les métachamps comme 'shopify.color-pattern'
        $validColors = [
            // Couleurs standards
            'Black', 'White', 'Gray', 'Red', 'Blue', 'Green', 'Yellow', 'Purple', 'Pink', 'Orange', 'Brown',
            'Noir', 'Blanc', 'Gris', 'Rouge', 'Bleu', 'Vert', 'Jaune', 'Violet', 'Rose', 'Orange', 'Marron',

            // Nuances de gris
            'Light Gray', 'Dark Gray', 'Charcoal', 'Silver',
            'Gris clair', 'Gris foncé', 'Anthracite', 'Argenté',

            // Nuances de bleu
            'Navy', 'Light Blue', 'Sky Blue', 'Teal', 'Turquoise', 'Azure',
            'Bleu Marine', 'Bleu Clair', 'Bleu Ciel', 'Canard', 'Turquoise', 'Azur',

            // Nuances de vert
            'Olive', 'Lime', 'Mint', 'Forest Green', 'Emerald',
            'Olive', 'Citron Vert', 'Menthe', 'Vert Forêt', 'Émeraude',

            // Nuances de rouge/rose
            'Burgundy', 'Crimson', 'Magenta', 'Coral', 'Salmon', 'Fuchsia',
            'Bordeaux', 'Cramoisi', 'Magenta', 'Corail', 'Saumon', 'Fuchsia',

            // Nuances de jaune/orange
            'Gold', 'Amber', 'Beige', 'Tan', 'Khaki',
            'Or', 'Ambre', 'Beige', 'Brun clair', 'Kaki',

            // Autres couleurs courantes
            'Ivory', 'Cream', 'Peach', 'Lavender', 'Indigo', 'Mustard',
            'Ivoire', 'Crème', 'Pêche', 'Lavande', 'Indigo', 'Moutarde'
        ];

        // Normaliser la valeur de couleur (Trim et correction de casse)
        $normalizedColor = trim($colorValue);

        // Vérifier si la couleur est dans la liste des couleurs valides (insensible à la casse)
        foreach ($validColors as $validColor) {
            if (strcasecmp($normalizedColor, $validColor) === 0) {
                return true;
            }
        }

        // Si la couleur n'est pas dans la liste, vérifier le format
        // Les couleurs personnalisées doivent suivre un format spécifique pour être reconnues par Shopify

        // Vérifier s'il s'agit d'un code couleur hexadécimal valide (avec ou sans #)
        if (preg_match('/^#?[0-9A-F]{6}$/i', $normalizedColor)) {
            return true;
        }

        // Vérifier s'il s'agit d'un format de couleur RGB
        if (preg_match('/^rgb\(\s*\d+\s*,\s*\d+\s*,\s*\d+\s*\)$/i', $normalizedColor)) {
            return true;
        }

        // Si aucune des vérifications ci-dessus n'a réussi, la couleur n'est pas valide
        $this->log("Color validation failed: '{$colorValue}' is not a valid color format for Shopify", LOG_WARNING);
        return false;
    }

    /**
     * Valide les valeurs de matériau pour assurer la compatibilité avec d'éventuels métachamps Shopify
     *
     * @param string $materialValue Valeur de matériau à valider
     * @return bool True si la valeur de matériau est valide, false sinon
     */
    private function validateMaterialOptionValue($materialValue)
    {
        // Liste de matériaux standard
        $validMaterials = [
            // Tissus et textiles
            'Cotton', 'Wool', 'Silk', 'Linen', 'Polyester', 'Nylon', 'Leather', 'Suede', 'Denim',
            'Coton', 'Laine', 'Soie', 'Lin', 'Polyester', 'Nylon', 'Cuir', 'Daim', 'Denim',

            // Métaux
            'Aluminum', 'Stainless Steel', 'Brass', 'Copper', 'Gold', 'Silver', 'Titanium',
            'Aluminium', 'Acier inoxydable', 'Laiton', 'Cuivre', 'Or', 'Argent', 'Titane',

            // Bois
            'Oak', 'Pine', 'Maple', 'Walnut', 'Cherry', 'Mahogany', 'Birch', 'Bamboo',
            'Chêne', 'Pin', 'Érable', 'Noyer', 'Cerisier', 'Acajou', 'Bouleau', 'Bambou',

            // Plastiques et composites
            'Plastic', 'PVC', 'Acrylic', 'Fiberglass', 'Carbon Fiber', 'Composite',
            'Plastique', 'PVC', 'Acrylique', 'Fibre de verre', 'Fibre de carbone', 'Composite',

            // Verre et céramique
            'Glass', 'Crystal', 'Ceramic', 'Porcelain', 'Terracotta',
            'Verre', 'Cristal', 'Céramique', 'Porcelaine', 'Terre cuite',

            // Pierres
            'Marble', 'Granite', 'Quartz', 'Slate', 'Limestone', 'Concrete',
            'Marbre', 'Granit', 'Quartz', 'Ardoise', 'Calcaire', 'Béton'
        ];

        // Normaliser la valeur
        $normalizedMaterial = trim($materialValue);

        // Vérifier dans la liste (insensible à la casse)
        foreach ($validMaterials as $validMaterial) {
            if (strcasecmp($normalizedMaterial, $validMaterial) === 0) {
                return true;
            }
        }

        // Vérifier s'il s'agit d'une valeur non vide
        if (!empty($normalizedMaterial)) {
            // Nous pourrions être plus stricts, mais pour l'instant
            // acceptons tout matériau non vide qui ne figure pas dans notre liste
            $this->log("Material validation: '{$materialValue}' is not in standard list but accepted", LOG_INFO);
            return true;
        }

        $this->log("Material validation failed: '{$materialValue}' is empty or invalid", LOG_WARNING);
        return false;
    }

    /**
     * Journalise tous les prix multi-niveaux disponibles avec leurs labels
     *
     * @param object $product Objet produit ou variant Dolibarr
     * @return void
     */
    private function logMultiplePrices($product)
    {
        global $conf;

        $this->log("=== Logging multiple prices for product/variant " . $product->ref . " ===", LOG_INFO);

        // Vérifier si on est en mode multiprix dans la configuration Dolibarr
        if (getDolGlobalInt('PRODUIT_MULTIPRICES') == 1) {
            $priceLimit = getDolGlobalInt('PRODUIT_MULTIPRICES_LIMIT');
            $this->log("Multi-price mode enabled with " . $priceLimit . " price levels", LOG_INFO);

            // Récupérer les labels de prix depuis la configuration
            $priceLevelLabels = [];
            for ($i = 1; $i <= $priceLimit; $i++) {
                $labelKey = 'PRODUIT_MULTIPRICES_LABEL' . $i;
                $labelValue = getDolGlobalString($labelKey);
                if ($labelValue !== '') {
                    $priceLevelLabels[$i] = $labelValue;
                }
            }

            // Journaliser les prix multi-niveaux TTC
            if (property_exists($product, 'multiprices_ttc') && is_array($product->multiprices_ttc)) {
                $this->log("Available TTC prices:", LOG_INFO);
                foreach ($product->multiprices_ttc as $level => $price) {
                    $label = "";

                    // Récupérer le label si disponible (d'abord depuis le produit, puis depuis la config)
                    if (property_exists($product, 'multiprices_label') &&
                        is_array($product->multiprices_label) &&
                        isset($product->multiprices_label[$level])) {
                        $label = " (label: " . $product->multiprices_label[$level] . ")";
                    } elseif (isset($priceLevelLabels[$level])) {
                        $label = " (config label: " . $priceLevelLabels[$level] . ")";
                    }

                    $this->log("  Level " . $level . $label . ": " . $price . " TTC", LOG_INFO);
                }
            }

            // Journaliser les prix multi-niveaux HT
            if (property_exists($product, 'multiprices') && is_array($product->multiprices)) {
                $this->log("Available HT prices:", LOG_INFO);
                foreach ($product->multiprices as $level => $price) {
                    $label = "";

                    // Récupérer le label si disponible (d'abord depuis le produit, puis depuis la config)
                    if (property_exists($product, 'multiprices_label') &&
                        is_array($product->multiprices_label) &&
                        isset($product->multiprices_label[$level])) {
                        $label = " (label: " . $product->multiprices_label[$level] . ")";
                    } elseif (isset($priceLevelLabels[$level])) {
                        $label = " (config label: " . $priceLevelLabels[$level] . ")";
                    }

                    $this->log("  Level " . $level . $label . ": " . $price . " HT", LOG_INFO);
                }
            }

            // Journaliser le niveau de prix configuré pour la synchronisation
            $priceLevel = isset($this->config->sync_price_level) ? intval($this->config->sync_price_level) : 1;
            $this->log("Configured price level for synchronization: " . $priceLevel, LOG_INFO);

            // Journaliser les propriétés de prix disponibles
            $this->log("Available price properties for " . $product->ref . ":", LOG_DEBUG);
            $priceProperties = ['price', 'price_ttc', 'price_ht', 'multiprices', 'multiprices_ttc'];
            foreach ($priceProperties as $prop) {
                if (property_exists($product, $prop)) {
                    if (is_array($product->$prop)) {
                        $this->log("  - " . $prop . ": array with keys " . implode(', ', array_keys($product->$prop)), LOG_DEBUG);
                    } else {
                        $this->log("  - " . $prop . ": " . $product->$prop, LOG_DEBUG);
                    }
                }
            }

            // Afficher le prix qui sera utilisé pour la synchronisation
            if ($priceLevel > 0) {
                $syncPrice = null;
                if (isset($product->multiprices_ttc[$priceLevel])) {
                    $syncPrice = $product->multiprices_ttc[$priceLevel];
                    $this->log("Stored price at the configured level: " . $syncPrice . " TTC from level " . $priceLevel . " (the price sent depends on the shop price basis, see 'price basis' log)", LOG_INFO);
                } elseif (isset($product->multiprices[$priceLevel])) {
                    $syncPrice = $product->multiprices[$priceLevel];
                    $this->log("Stored price at the configured level: " . $syncPrice . " HT from level " . $priceLevel . " (the price sent depends on the shop price basis, see 'price basis' log)", LOG_INFO);
                } else {
                    $this->log("WARNING: No price found for configured level " . $priceLevel, LOG_WARNING);
                }
            }
        } else {
            $this->log("Multi-price mode disabled - using single price", LOG_INFO);
        }

        $this->log("=== End of multiple prices logging ===", LOG_INFO);
    }

    /**
     * Traite les métachamps collectés pendant la validation des variantes
     * Met à jour ou crée les métachamps nécessaires après la synchronisation du produit
     *
     * @param array $variants Tableau des variantes validées
     * @param string $shopifyProductId ID du produit Shopify
     * @return void
     */
    private function processProductMetafields($variants, $shopifyProductId)
    {
        // Variables pour suivre les métachamps uniques à traiter
        $productMetafields = [];

        // Collecter tous les métachamps trouvés dans les variantes
        foreach ($variants as $variant) {
            if (!empty($variant['metafields'])) {
                foreach ($variant['metafields'] as $optionName => $metafieldInfo) {
                    $metafieldKey = $metafieldInfo['key'];

                    // Stocker les informations de métachamp par clé
                    if (!isset($productMetafields[$metafieldKey])) {
                        $productMetafields[$metafieldKey] = [
                            'metafieldId' => $metafieldInfo['data']['id'] ?? null,
                            'values' => [],
                            'optionName' => $optionName,
                        ];
                    }

                    // Stocker les valeurs d'option (unique)
                    if (!empty($variant['optionValues'])) {
                        foreach ($variant['optionValues'] as $optionValue) {
                            if (
                                !empty($optionValue['optionName']) &&
                                !empty($optionValue['name']) &&
                                strtolower($optionValue['optionName']) === strtolower($optionName)
                            ) {
                                $productMetafields[$metafieldKey]['values'][$optionValue['name']] = $optionValue['name'];
                            }
                        }
                    }
                }
            }
        }

        // Traiter et mettre à jour chaque métachamp unique
        foreach ($productMetafields as $metafieldKey => $metafieldData) {
            $parts = explode('.', $metafieldKey);
            if (count($parts) !== 2) continue;

            $namespace = $parts[0];
            $key = $parts[1];
            $metafieldId = $metafieldData['metafieldId'];
            $values = array_values($metafieldData['values']);

            // Cas spécial pour le métachamp color-pattern qui a un format JSON spécifique
            if ($metafieldKey === 'shopify.color-pattern') {
                // Préparer la valeur au format attendu par Shopify
                $colorPatterns = [];
                foreach ($values as $colorName) {
                    $colorPatterns[] = [
                        'name' => $colorName
                    ];
                }

                if (!empty($colorPatterns)) {
                    $jsonValue = json_encode($colorPatterns);
                    $this->log("Updating shopify.color-pattern metafield with " . count($colorPatterns) . " colors for product " .
                        $shopifyProductId, LOG_INFO);

                    // Mise à jour du métachamp
                    $this->shopifyApi->updateProductMetafield(
                        $shopifyProductId,
                        $namespace,
                        $key,
                        $jsonValue,
                        'json_string',
                        $metafieldId
                    );
                }
            }
            // Ajouter d'autres cas spéciaux ici pour d'autres types de métachamps
            else {
                // Par défaut, pour les métachamps simples, utiliser la première valeur
                if (!empty($values)) {
                    $value = $values[0];
                    $this->log("Updating metafield " . $metafieldKey . " with value " . $value . " for product " .
                        $shopifyProductId, LOG_INFO);

                    $this->shopifyApi->updateProductMetafield(
                        $shopifyProductId,
                        $namespace,
                        $key,
                        $value,
                        'string',
                        $metafieldId
                    );
                }
            }
        }
    }

    /**
     * Valide les valeurs de motif pour assurer la compatibilité avec d'éventuels métachamps Shopify
     *
     * @param string $patternValue Valeur de motif à valider
     * @return bool True si la valeur de motif est valide, false sinon
     */
    private function validatePatternOptionValue($patternValue)
    {
        // Liste de motifs standard
        $validPatterns = [
            // Motifs basiques
            'Solid', 'Striped', 'Checkered', 'Plaid', 'Dotted', 'Floral', 'Geometric',
            'Uni', 'Rayé', 'À carreaux', 'Écossais', 'À pois', 'Fleuri', 'Géométrique',

            // Motifs animaux
            'Animal Print', 'Leopard', 'Zebra', 'Snake', 'Crocodile',
            'Imprimé animal', 'Léopard', 'Zèbre', 'Serpent', 'Crocodile',

            // Motifs textiles
            'Herringbone', 'Houndstooth', 'Pinstripe', 'Argyle', 'Paisley', 'Damask',
            'Chevron', 'Pied-de-poule', 'Fine rayure', 'Écossais', 'Cachemire', 'Damas',

            // Motifs abstraits
            'Abstract', 'Tie-dye', 'Marble', 'Camouflage', 'Ombre', 'Gradient',
            'Abstrait', 'Tie-dye', 'Marbré', 'Camouflage', 'Dégradé', 'Gradient'
        ];

        // Normaliser la valeur
        $normalizedPattern = trim($patternValue);

        // Vérifier dans la liste (insensible à la casse)
        foreach ($validPatterns as $validPattern) {
            if (strcasecmp($normalizedPattern, $validPattern) === 0) {
                return true;
            }
        }

        // Vérifier s'il s'agit d'une valeur non vide
        if (!empty($normalizedPattern)) {
            // Pour les motifs, soyons moins stricts
            $this->log("Pattern validation: '{$patternValue}' is not in standard list but accepted", LOG_INFO);
            return true;
        }

        $this->log("Pattern validation failed: '{$patternValue}' is empty or invalid", LOG_WARNING);
        return false;
    }

    private function getMimeType($filename)
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $mimeTypes = [
            'jpg' =>  'image/jpeg',
            'jpeg' =>  'image/jpeg',
            'png' =>  'image/png',
            'gif' =>  'image/gif',
            'webp' =>  'image/webp'
        ];

        return $mimeTypes[$extension] ?? 'image/jpeg';
    }

    /**
     * Vérifie si une chaîne est au format JSON valide
     *
     * @param string $string La chaîne à vérifier
     * @return bool True si c'est du JSON valide, false sinon
     */
    private function isJson($string)
    {
        // Si ce n'est pas une chaîne, ce n'est pas du JSON
        if (!is_string($string)) {
            return false;
        }

        // Suppression des espaces au début et à la fin
        $string = trim($string);

        // Un JSON valide commence par { ou [
        if (empty($string) || ($string[0] !== '{' && $string[0] !== '[')) {
            return false;
        }

        // Tenter de décoder la chaîne
        json_decode($string);

        // Si json_last_error() retourne JSON_ERROR_NONE, la chaîne est du JSON valide
        return json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * Get product images from Dolibarr
     *
     * Story 57-2 : délègue à DolibarrDirectFileResolver::listProductImages() — lecture
     * directe base+disque (llx_ecm_files + multidir_output), sans appel HTTP à l'API REST
     * Dolibarr self. Remplace l'ancien flux SQL (bug jumeau : colonne filesize absente de
     * llx_ecm_files, corrigée au niveau resolver 57-1) + HTTP + fallback SQL. Format de
     * retour et cache d'instance INCHANGÉS pour les appelants (syncProductAllImages).
     *
     * @param object $product Dolibarr product
     * @return array Array of image objects
     */
    private function getDolibarrImages($product)
    {
        // Patch 4 — Fix collision cache id=null/0 : skip cache si id pas entier strictement positif.
        // $product->id peut être string en PHP/Dolibarr → cast int avant comparaison.
        $productIdInt = (int)$product->id;
        $useCache = $productIdInt > 0;

        // Task 2.5 — Cache d'instance : évite des appels resolver répétés quand getDolibarrImages
        // est appelé plusieurs fois par produit dans syncProductAllImages
        if ($useCache && isset($this->imagesCache[$productIdInt])) {
            $this->log("getDolibarrImages - Cache hit for product " . $product->ref . " (ID: " . $productIdInt . ")", LOG_DEBUG);
            return $this->imagesCache[$productIdInt];
        }

        $this->log("getDolibarrImages - Getting Dolibarr images for product: " . $product->ref, LOG_DEBUG);
        $images = $this->getDirectFileResolver()->listProductImages($product);

        if ($useCache) {
            $this->imagesCache[$productIdInt] = $images;
        }

        $this->log("getDolibarrImages - Returning " . count($images) . " image(s) for product: " . $product->ref, LOG_DEBUG);

        return $images;
    }

    /**
     * Vide le cache d'images d'instance.
     *
     * À appeler en début de cycle batch (importProductsManual, importProducts)
     * pour éviter que le cache d'un produit précédent contamine le produit suivant.
     *
     * @return void
     */
    public function clearImagesCache(): void
    {
        $this->imagesCache = [];
        $this->log("getDolibarrImages - imagesCache cleared", LOG_DEBUG);
    }

    /**
     * Get unified image content for products
     *
     * Story 57-2 : la branche 'product' délègue à DolibarrDirectFileResolver::getImageBinary()
     * — lecture directe disque, sans appel HTTP à l'API REST Dolibarr self.
     * Story 57-7 : la branche 'category' (HTTP via un client Guzzle self) est SUPPRIMÉE — les
     * images de catégorie sont désormais lues directement par
     * `uploadCategoryImageToCollection()` via `DolibarrDirectFileResolver::listCategoryImages()`/
     * `getCategoryImageBinary()`, SANS transiter par cette méthode. Seul 'product' reste
     * accepté ici ; tout autre `$modulepart` -> log LOG_ERR + null (déjà le comportement pour
     * les modulepart inconnus, conservé tel quel).
     *
     * @param array $image Image data (product format — array with name/filename/relativename/level1name)
     * @param string $modulepart Module part — seul 'product' est accepté depuis la Story 57-7
     * @param string|null $originalFile Non utilisé depuis la suppression de la branche 'category'
     *                                   (Story 57-7) — conservé pour rétro-compatibilité de signature
     * @param object|null $product Dolibarr product — requis pour la branche 'product' (Story 57-2)
     * @return array|null Image data with content, mime_type, size, filename
     * @version     2.6.9
     * @since 2.0.33
     */
    protected function getImageContent($image, $modulepart = 'product', $originalFile = null, $product = null)
    {
        try {
            if ($modulepart !== 'product') {
                $this->log("Error: Unsupported modulepart: " . $modulepart, LOG_ERR);
                return null;
            }

            // Traditional product image format
            // FIX #145: L'API Dolibarr peut retourner 2 formats différents:
            // - Format simple: 'name' rempli, pas de 'filename'
            // - Format enrichi ECM: 'name' null, mais 'filename' et 'relativename' présents
            // On essaie dans l'ordre: name → filename → relativename

            $filename = null;
            $sourceField = null;

            // 1. Essayer 'name' en premier (format simple)
            if (!empty($image['name'])) {
                $filename = trim($image['name']);
                $sourceField = 'name';
            }
            // 2. Sinon essayer 'filename' (format enrichi ECM avec métadonnées complètes)
            elseif (!empty($image['filename'])) {
                $filename = trim($image['filename']);
                $sourceField = 'filename';
            }
            // 3. Sinon fallback sur 'relativename' (toujours présent)
            elseif (!empty($image['relativename'])) {
                $filename = trim($image['relativename']);
                $sourceField = 'relativename';
            }

            // Vérifier qu'on a bien un nom de fichier
            if (empty($filename)) {
                $this->log("Error: Product image missing name, filename and relativename: " . print_r($image, true), LOG_ERR);
                return null;
            }

            // Vérifier level1name
            if (empty($image['level1name'])) {
                $this->log("Error: Product image missing level1name: " . print_r($image, true), LOG_ERR);
                return null;
            }

            $this->log("FIX #145: Using filename from field '" . $sourceField . "': " . $filename, LOG_INFO);

            // Story 57-2 : accès direct base+disque via DolibarrDirectFileResolver, plus
            // aucun appel HTTP sur ce chemin.
            // ⚠️ basename() OBLIGATOIRE : $filename vaut ici level1name/filename CONCATÉNÉ
            // (format producteur du resolver, cf. $relativeKey côté DolibarrDirectFileResolver)
            // alors que getImageBinary() attend le NOM DE FICHIER SEUL (il reconstruit le
            // chemin depuis $product). Sans basename(), le chemin est doublé
            // (.../produit/{ref}/{ref}/{fichier}) et getImageBinary() renvoie null pour
            // TOUTE image.
            if ($product === null) {
                // Fallback de sécurité (limitation connue, cf. Dev Notes 57-2) : ce fallback
                // refait la même cascade name/filename/relativename ; correct uniquement si
                // atteint avec un dict image legacy (cas non nominal — $product doit toujours
                // être propagé par deduplicateImages()).
                $this->log("getImageContent - product parameter is null for 'product' branch, falling back to disk read (known limitation)", LOG_WARNING);
                return $this->getImageContentFromDisk($image, $modulepart, null, null);
            }

            return $this->getDirectFileResolver()->getImageBinary($product, basename($filename));
        } catch (Exception $e) {
            $this->log("Error getting image content: " . $e->getMessage(), LOG_ERR);

            // FIX v2.1.6: Fallback - Try reading directly from disk for intranet installations
            // AC2bis (story multicompany-ecm-files-prefixe-entite-jamais-reconnu) : $product est
            // déjà disponible dans cette portée (4e paramètre de getImageContent()) — le
            // propager pour que getImageContentFromDisk() résolve son répertoire par l'entité DU
            // PRODUIT, pas par l'entité contextuelle.
            $this->log("Exception caught - trying disk fallback for intranet installations", LOG_WARNING);
            return $this->getImageContentFromDisk($image, $modulepart, $originalFile, $product);
        }
    }

    /**
     * Résout `current_shopify_quantity` (available) et `on_hand_shopify_quantity` (on_hand) EN
     * LES LISANT À LA LOCALISATION VISÉE, pour chaque article du lot dont l'inventory_item_id et
     * le location_id sont renseignés.
     *
     * ⚠️ Docblock corrigé (hotfix 2.5.7, Validate 26/09/2026) : une précédente rédaction disait
     * « pour les articles où elle manque encore », ce qui est trompeur — la méthode n'inspecte
     * JAMAIS si la clé est déjà posée avant d'écrire. Elle ÉCRASE INCONDITIONNELLEMENT
     * `current_shopify_quantity`/`on_hand_shopify_quantity` dès que la lecture réseau résout une
     * valeur pour l'article visé, qu'une valeur y était déjà ou non. Ne jamais lui passer un lot
     * en pariant qu'une valeur préexistante serait respectée.
     *
     * ⚠️ N'inscrit RIEN pour un article dont la quantité ne peut pas être résolue. Mettre zéro
     * « par défaut » est précisément le défaut que cette méthode corrige : le repli enverrait
     * alors un compare-and-swap contre une valeur inventée, que Shopify refuse. (Voir
     * dropUnresolvedInventoryReferences() ci-dessous, qui va plus loin depuis le hotfix 2.5.7 : un
     * article resté sans AUCUNE valeur n'est plus envoyé du tout ce cycle-ci.)
     *
     * @param  array<int,array<string,mixed>> $inventoryQuantities Lot d'articles, modifié en place
     * @return int Nombre de quantités résolues
     * @since  2.5.5
     */
    private function fillInventoryReferenceQuantities(array &$inventoryQuantities)
    {
        // Story 66-1 (2.6.1) : le corps de cette méthode (hotfix 2.5.7) a été DÉPLACÉ À
        // L'IDENTIQUE dans InventoryReferenceResolver::resolve(), pour que le push stock du trigger
        // (ShopifyStockTrigger) réutilise la même lecture au lieu d'une seconde implémentation.
        // Signature privée, valeur de retour, compteur structurel et messages de log inchangés.
        // Le résolveur ne rappelle QUE $this->shopifyApi->getInventoryQuantitiesAtLocation().
        $resolver = new InventoryReferenceResolver();
        $logger = function ($message, $level) {
            $this->log($message, $level);
        };
        return $resolver->resolve($inventoryQuantities, $this->shopifyApi, $this->stockSyncLocationErrorCount, $logger);
    }

    /**
     * Hotfix 2.5.7 (RÈGLE UNIQUE, Validate 26/09/2026) : retire du lot tout article dont NI
     * `current_shopify_quantity` (available) NI `on_hand_shopify_quantity` (on_hand) n'a pu être
     * résolu par fillInventoryReferenceQuantities() — c'est-à-dire tout article pour lequel la
     * lecture À LA LOCALISATION VISÉE a échoué (réseau, ou article absent du niveau de stock
     * retourné par Shopify pour cette localisation).
     *
     * ⚠️ Ce n'est PAS un filtre de présence au sens large : un article gardant SEULEMENT
     * `on_hand_shopify_quantity` (chemin de repli `inventorySetOnHandQuantities`) reste envoyé —
     * sa quantité de référence a bien été lue à la localisation visée, elle sert juste une autre
     * grandeur que le chemin delta. Ce qu'on écarte ici est l'absence TOTALE de lecture, pas une
     * valeur jugée insuffisante.
     *
     * L'article écarté n'est PAS envoyé à Shopify ce cycle-ci : ni en delta avec une référence
     * fausse (rendu impossible par ce même hotfix, qui a supprimé tout seed depuis
     * `ProductVariant.inventoryQuantity`), ni en repli avec une référence non résolue (= 0
     * fabriqué, exactement le défaut du 21/09/2026 documenté sur `fillInventoryReferenceQuantities()`
     * ci-dessus). Il est journalisé (LOG_WARNING, SKU + raison), compté dans
     * `$stockSyncFailedCount` — même convention que le reste des échecs de sync stock du cycle,
     * déjà lu par ImportProductsCron::runSyncForStore() pour le résumé visible à l'écran de
     * synchronisation — et retenté au prochain cycle : rien n'est persisté comme "traité" pour cet
     * article (les appelants ne doivent pas marquer `last_stock_sync` si le lot filtré est vide).
     *
     * @param  array<int,array<string,mixed>> $inventoryQuantities Lot déjà passé par
     *         fillInventoryReferenceQuantities()
     * @param  string $context Nom du site d'appel, pour le message de log uniquement
     * @return array<int,array<string,mixed>> Lot filtré (ré-indexé)
     * @since  2.5.7
     */
    private function dropUnresolvedInventoryReferences(array $inventoryQuantities, $context = '')
    {
        $kept = [];
        $droppedCount = 0;

        foreach ($inventoryQuantities as $iq) {
            $hasCurrent = array_key_exists('current_shopify_quantity', $iq) && $iq['current_shopify_quantity'] !== null;
            $hasOnHand = array_key_exists('on_hand_shopify_quantity', $iq) && $iq['on_hand_shopify_quantity'] !== null;

            if (!$hasCurrent && !$hasOnHand) {
                $droppedCount++;
                $this->stockSyncFailedCount++;
                $this->log($context . ' - Article NON synchronise ce cycle : quantite de reference '
                    . 'illisible a la localisation visee (SKU: ' . ($iq['sku'] ?? 'unknown')
                    . ', inventoryItemId: ' . ($iq['inventory_item_id'] ?? '?')
                    . ') - sera retente au prochain cycle.', LOG_WARNING);
                continue;
            }

            $kept[] = $iq;
        }

        if ($droppedCount > 0) {
            $this->log($context . ' - ' . $droppedCount . ' article(s) ecarte(s) ce cycle '
                . '(reference de stock non resolue a la localisation visee, voir warnings ci-dessus)',
                LOG_WARNING);
        }

        return $kept;
    }

    /**
     * Construit le texte alternatif d'une image produit.
     *
     * ## Pourquoi ce n'est pas un détail
     *
     * Le texte alternatif est ce qu'un **lecteur d'écran prononce** à la place de l'image, et ce
     * qu'un moteur de recherche indexe. Jusqu'ici le module y écrivait le nom du fichier tel quel :
     * une personne malvoyante entendait « B000107161008 barre oblique B000107161008 point jpé gé ».
     * C'est inutilisable, et c'est aussi ce qui s'affiche quand l'image ne charge pas.
     *
     * Ce qu'on met à la place : le **libellé du produit**, qui est l'information que l'image porte
     * réellement, suivi du rang quand il y en a plusieurs — sans quoi cinq photos d'un même produit
     * se prononcent toutes à l'identique et le choix devient impossible.
     *
     * ⚠️ **Ne JAMAIS y remettre une valeur technique.** L'idée d'y ranger une empreinte pour
     * apparier les images côté Shopify a été écartée pour cette raison : `alt` appartient au
     * visiteur, pas au module. La clé d'appariement doit venir du nom de fichier porté par l'URL
     * du CDN.
     *
     * @param  object $dolParentProduct Produit Dolibarr
     * @param  int    $index            Rang de l'image (base 0)
     * @param  int    $total            Nombre total d'images du produit
     * @return string Texte alternatif
     * @since  2.5.5
     */
    private function buildImageAltText($dolParentProduct, $index, $total)
    {
        $label = '';
        if (!empty($dolParentProduct->label)) {
            $label = trim((string) $dolParentProduct->label);
        }
        if ($label === '' && !empty($dolParentProduct->ref)) {
            // Un produit sans libellé est rare mais possible : la référence vaut mieux qu'un vide,
            // qui laisserait le lecteur d'écran annoncer « image » sans rien d'autre.
            $label = trim((string) $dolParentProduct->ref);
        }
        if ($label === '') {
            $label = 'Produit';
        }

        // Shopify borne le texte alternatif à 512 caractères ; on coupe bien avant pour laisser
        // la place au suffixe de rang, et parce qu'un alt interminable dessert celui qui l'écoute.
        if (function_exists('mb_substr')) {
            if (mb_strlen($label, 'UTF-8') > 120) {
                $label = mb_substr($label, 0, 117, 'UTF-8') . '...';
            }
        } elseif (strlen($label) > 120) {
            $label = substr($label, 0, 117) . '...';
        }

        $total = (int) $total;
        if ($total <= 1) {
            return $label;
        }

        return $label . ' - photo ' . ((int) $index + 1) . ' sur ' . $total;
    }

    /**
     * Get image content directly from disk (fallback for intranet installations)
     *
     * This method is used as a fallback when the Dolibarr API is not accessible
     * (e.g., when Dolibarr is hosted on an intranet and the API cannot be reached
     * from the module). It reads the image file directly from the local filesystem.
     *
     * @param array       $image        Image metadata from Dolibarr
     * @param string      $modulepart   Module part (product, category, etc.)
     * @param string|null $originalFile Override for original file path
     * @param object|null $product      Produit Dolibarr (entity optionnel) — AC2bis (story
     *                                  multicompany-ecm-files-prefixe-entite-jamais-reconnu) :
     *                                  fournit l'entité à utiliser pour résoudre
     *                                  `multidir_output`, à la place de l'entité contextuelle
     * @return array|null Image data with content, mime_type, size, filename or null on failure
     * @version     2.6.9
     * @since 2.1.6
     */
    private function getImageContentFromDisk($image, $modulepart = 'product', $originalFile = null, $product = null)
    {
        global $conf;

        try {
            $this->log("FALLBACK: Attempting to read image directly from disk", LOG_WARNING);

            // Determine the filename
            $filename = null;
            if ($modulepart === 'product') {
                // Try different fields for filename
                if (!empty($image['name'])) {
                    $filename = trim($image['name']);
                } elseif (!empty($image['filename'])) {
                    $filename = trim($image['filename']);
                } elseif (!empty($image['relativename'])) {
                    $filename = trim($image['relativename']);
                }

                if (empty($filename)) {
                    $this->log("FALLBACK: Cannot determine filename from image metadata", LOG_ERR);
                    return null;
                }

                // Get the product reference (level1name)
                if (empty($image['level1name'])) {
                    $this->log("FALLBACK: Missing level1name (product ref) in image metadata", LOG_ERR);
                    return null;
                }

                $productRef = trim($image['level1name'], '/');

                // FIX-MEDIUM-1 (code review 57-2) : $filename vaut ici level1name/filename
                // CONCATÉNÉ (format producteur du resolver, cf. $relativeKey côté
                // DolibarrDirectFileResolver::fetchOrderedImagesFromDb()) — sans basename(),
                // le chemin est doublé (.../produit/{ref}/{ref}/{fichier}), introuvable sur
                // disque. basename() appliqué UNIQUEMENT sur cette branche produit — c'est la
                // SEULE branche restante de cette méthode depuis la Story 57-7 (la branche
                // 'category' qui existait ici a été supprimée, cf. bloc else ci-dessous).
                $filename = basename($filename);

                // Build the local file path
                // Dolibarr stores product images in: DOL_DATA_ROOT/produit/{product_ref}/{filename}
                // AC2bis (story multicompany-ecm-files-prefixe-entite-jamais-reconnu) : entité
                // DU PRODUIT en priorité, $this->entity (entité du module) en repli — JAMAIS
                // $conf->entity contextuel, comme partout ailleurs dans le module (FIX-MEDIUM-2
                // de 57-2, cf. DolibarrDirectFileResolver::fetchOrderedImagesFromDb()). L'impact
                // réel est faible (l'entité contextuelle est correcte en CRON), mais c'est la
                // même classe de défaut que celle corrigée sur le chemin de LISTING.
                $entityForImageDir = (!empty($product) && !empty($product->entity))
                    ? (int) $product->entity
                    : (int) $this->entity;
                $baseDir = $conf->product->multidir_output[$entityForImageDir] ?? DOL_DATA_ROOT . '/produit';
                $filepath = $baseDir . '/' . $productRef . '/' . $filename;
            } else {
                // Story 57-7 : la branche 'category' (self-served via ecm_files/originalFile,
                // héritée de l'ère HTTP) est SUPPRIMÉE — les images de catégorie passent
                // désormais exclusivement par DolibarrDirectFileResolver (scan disque dédié,
                // cf. uploadCategoryImageToCollection()), jamais par ce fallback générique.
                $this->log("FALLBACK: Unsupported modulepart: " . $modulepart, LOG_ERR);
                return null;
            }

            $this->log("FALLBACK: Attempting to read file: " . $filepath, LOG_INFO);

            // Check if file exists
            if (!file_exists($filepath)) {
                $this->log("FALLBACK: File not found on disk: " . $filepath, LOG_ERR);

                // Try alternative paths (some installations may have different structures)
                $altPaths = [];
                if ($modulepart === 'product') {
                    $altPaths[] = DOL_DATA_ROOT . '/produit/' . $productRef . '/' . $filename;
                    $altPaths[] = DOL_DATA_ROOT . '/product/' . $productRef . '/' . $filename;
                }

                foreach ($altPaths as $altPath) {
                    if (file_exists($altPath)) {
                        $filepath = $altPath;
                        $this->log("FALLBACK: Found file at alternative path: " . $filepath, LOG_INFO);
                        break;
                    }
                }

                if (!file_exists($filepath)) {
                    $this->log("FALLBACK: File not found at any location", LOG_ERR);
                    return null;
                }
            }

            // Check file is readable
            if (!is_readable($filepath)) {
                $this->log("FALLBACK: File exists but is not readable: " . $filepath, LOG_ERR);
                return null;
            }

            // Read the file content
            $content = file_get_contents($filepath);
            if ($content === false) {
                $this->log("FALLBACK: Failed to read file content: " . $filepath, LOG_ERR);
                return null;
            }

            // Get file info
            $filesize = strlen($content);
            $mimeType = $this->getMimeType($filename);

            $this->log("FALLBACK: Successfully read image from disk - File: " . $filename . ", Size: " . $filesize . " bytes, MIME: " . $mimeType, LOG_INFO);

            return [
                'content' => $content,
                'mime_type' => $mimeType,
                'size' => $filesize,
                'filename' => $filename
            ];

        } catch (Exception $e) {
            $this->log("FALLBACK: Exception reading image from disk: " . $e->getMessage(), LOG_ERR);
            return null;
        }
    }

    /**
     * Detect the "visual" attribute of a product (typically Color/Colour) for image propagation
     *
     * For products with 2+ attributes (e.g., Color + Size), identifies which attribute
     * is "visual" (determines the product appearance) using keyword heuristics.
     * Used by Story 8.1 to propagate images across sibling variants sharing the same color.
     *
     * @param object $dolProductParent Dolibarr parent product
     * @return string|null Label of the visual attribute, or null if none detected
     * @since 2.2.0
     */
    private function detectVisualAttribute($dolProductParent)
    {
        // Get all distinct attributes for this parent product's variants
        $sql = "SELECT DISTINCT pa.rowid, pa.label
                FROM " . MAIN_DB_PREFIX . "product_attribute_combination pac
                INNER JOIN " . MAIN_DB_PREFIX . "product_attribute_combination2val pac2v ON pac2v.fk_prod_combination = pac.rowid
                INNER JOIN " . MAIN_DB_PREFIX . "product_attribute_value pav ON pac2v.fk_prod_attr_val = pav.rowid
                INNER JOIN " . MAIN_DB_PREFIX . "product_attribute pa ON pav.fk_product_attribute = pa.rowid
                WHERE pac.fk_product_parent = ?
                ORDER BY pa.rowid";

        $result = SqlUtils::executeQuery($this->db, $sql, "detecting visual attributes for product " . $dolProductParent->ref, false, [(int)$dolProductParent->id]);

        if (!$result) {
            $this->log("ImportProducts::detectVisualAttribute - SQL query failed for product " . $dolProductParent->ref . ", skipping visual detection", LOG_WARNING);
            return null;
        }

        $attributes = [];
        while ($obj = $this->db->fetch_object($result)) {
            $attributes[] = array('id' => $obj->rowid, 'label' => $obj->label);
        }
        $this->db->free($result);

        // Need at least 2 attributes for propagation to be relevant
        if (count($attributes) < 2) {
            $this->log("ImportProducts::detectVisualAttribute - Product " . $dolProductParent->ref . " has " . count($attributes) . " attribute(s), skipping visual detection", LOG_DEBUG);
            return null;
        }

        // Visual keywords (case-insensitive)
        $visualKeywords = array('color', 'colour', 'couleur', 'farbe', 'colore', 'pattern', 'motif', 'muster', 'design');

        // Size keywords to exclude
        $sizeKeywords = array('size', 'taille', 'grosse', 'talla', 'dimension', 'weight', 'poids', 'length', 'longueur');

        // Step 1: Find attribute matching a visual keyword
        foreach ($attributes as $attr) {
            $labelLower = strtolower($attr['label']);
            foreach ($visualKeywords as $keyword) {
                if (strpos($labelLower, $keyword) !== false) {
                    $this->log("ImportProducts::detectVisualAttribute - Found visual attribute '" . $attr['label'] . "' (matched keyword: " . $keyword . ")", LOG_INFO);
                    return $attr['label'];
                }
            }
        }

        // Step 2: Fallback — first attribute that is NOT size-like
        foreach ($attributes as $attr) {
            $labelLower = strtolower($attr['label']);
            $isSize = false;
            foreach ($sizeKeywords as $keyword) {
                if (strpos($labelLower, $keyword) !== false) {
                    $isSize = true;
                    break;
                }
            }
            if (!$isSize) {
                $this->log("ImportProducts::detectVisualAttribute - Fallback: using attribute '" . $attr['label'] . "' as visual (not a size keyword)", LOG_INFO);
                return $attr['label'];
            }
        }

        // All attributes are size-like, no propagation
        $this->log("ImportProducts::detectVisualAttribute - No visual attribute found for product " . $dolProductParent->ref . " (all attributes are size-like)", LOG_DEBUG);
        return null;
    }

    /**
     * Group variant products by their visual attribute value (e.g., group by color)
     *
     * Used by Story 8.1 to identify which variants share the same visual attribute
     * (e.g., all "Red" variants: Red-S, Red-M, Red-L) for image propagation.
     *
     * @param array $dolVariants Array of Dolibarr variant product objects
     * @param string $visualAttributeLabel Label of the visual attribute to group by
     * @return array Associative array: [attributeValue => [variant objects]]
     * @since 2.2.0
     */
    private function groupVariantsByVisualAttribute($dolVariants, $visualAttributeLabel)
    {
        $groups = array();

        // Review fix: Batch-load all variant options in 1 query (instead of N individual getVariantOptions calls)
        $optionsCache = array();
        $variantIds = array();
        foreach ($dolVariants as $dv) {
            $variantIds[] = (int)$dv->id;
        }
        if (!empty($variantIds)) {
            $inClause = implode(',', $variantIds);
            $sql = "SELECT pac.fk_product_child, pa.label as attribute_label, pav.value
                    FROM " . MAIN_DB_PREFIX . "product_attribute_combination pac
                    LEFT JOIN " . MAIN_DB_PREFIX . "product_attribute_combination2val pac2v ON pac2v.fk_prod_combination = pac.rowid
                    LEFT JOIN " . MAIN_DB_PREFIX . "product_attribute_value pav ON pac2v.fk_prod_attr_val = pav.rowid
                    LEFT JOIN " . MAIN_DB_PREFIX . "product_attribute pa ON pav.fk_product_attribute = pa.rowid
                    WHERE pac.fk_product_child IN (" . $inClause . ")";
            $result = SqlUtils::executeQuery($this->db, $sql, "batch loading variant options for grouping", false);
            if ($result) {
                while ($row = $this->db->fetch_object($result)) {
                    $childId = (int)$row->fk_product_child;
                    if (!isset($optionsCache[$childId])) {
                        $optionsCache[$childId] = array();
                    }
                    if (!empty($row->attribute_label) && !empty($row->value)) {
                        $optionsCache[$childId][] = array(
                            'name' => $row->value,
                            'optionName' => $row->attribute_label
                        );
                    }
                }
                $this->db->free($result);
            }
        }

        foreach ($dolVariants as $dolVariant) {
            $variantId = (int)$dolVariant->id;
            // Use batch-loaded cache if available, otherwise fallback to individual query
            $options = isset($optionsCache[$variantId]) ? $optionsCache[$variantId] : $this->getVariantOptions($dolVariant);
            $visualValue = null;

            foreach ($options as $option) {
                if (strcasecmp($option['optionName'], $visualAttributeLabel) === 0) {
                    $visualValue = $option['name'];
                    break;
                }
            }

            if ($visualValue !== null) {
                if (!isset($groups[$visualValue])) {
                    $groups[$visualValue] = array();
                }
                $groups[$visualValue][] = $dolVariant;
            } else {
                $this->log("ImportProducts::groupVariantsByVisualAttribute - Variant " . $dolVariant->ref . " has no value for attribute '" . $visualAttributeLabel . "'", LOG_WARNING);
            }
        }

        $this->log("ImportProducts::groupVariantsByVisualAttribute - Grouped " . count($dolVariants) . " variants into " . count($groups) . " groups by '" . $visualAttributeLabel . "'", LOG_DEBUG);

        return $groups;
    }

    /**
     * Download all image contents and deduplicate by SHA256 hash
     *
     * Downloads binary content for all images, computes SHA256 hash, and identifies
     * duplicates (same binary content regardless of filename). Returns only unique
     * images for upload, with mapping back to all original entries.
     *
     * @param array $allImages Array of image entries [{image, type, product, variantId}]
     * @return array|null Deduplication result or null on complete failure
     * @since 2.2.0
     */
    private function deduplicateImages($allImages)
    {
        $imageContents = array();        // hash => content array {content, mime_type, size, filename}
        $hashList = array();             // ordered list of all hashes (for composite)
        $hashToOriginalIndexes = array(); // hash => [indexes in $allImages]
        $uniqueImages = array();         // deduplicated $allImages entries
        $individualHashes = array();     // unique index => hash
        $seenHashes = array();           // hash => unique index in $uniqueImages
        $indexHashes = array();          // 2.6.9 : index dans $allImages => empreinte (images LUES seulement)
        $failedCount = 0;

        foreach ($allImages as $index => $imageInfo) {
            $image = $imageInfo['image'];
            // Story 57-2 (site 6) : propager le produit — requis par getImageBinary() du resolver
            // pour reconstruire le chemin disque. Posé par syncProductAllImages() dans $allImages[].
            $content = $this->getImageContent($image, 'product', null, $imageInfo['product']);
            if (!$content || empty($content['content'])) {
                $this->log("ImportProducts::deduplicateImages - Failed to get content for " . $image['name'] . ", skipping", LOG_WARNING);
                $failedCount++;
                continue;
            }

            $hash = hash('sha256', $content['content']);
            $hashList[] = $hash;
            $indexHashes[$index] = $hash;

            if (!isset($hashToOriginalIndexes[$hash])) {
                $hashToOriginalIndexes[$hash] = array();
            }
            $hashToOriginalIndexes[$hash][] = $index;

            if (!isset($seenHashes[$hash])) {
                // First occurrence: add to unique images
                $uniqueIndex = count($uniqueImages);
                $seenHashes[$hash] = $uniqueIndex;
                $uniqueImages[] = $imageInfo;
                $imageContents[$hash] = $content;
                $individualHashes[$uniqueIndex] = $hash;
            } else {
                // Duplicate detected
                $this->log("ImportProducts::deduplicateImages - Image " . $image['name'] . " deduplicated (hash: " . substr($hash, 0, 12) . "), reusing upload", LOG_INFO);
            }
        }

        if (empty($uniqueImages)) {
            $this->log("ImportProducts::deduplicateImages - No valid images after deduplication (failed: " . $failedCount . ")", LOG_WARNING);
            return null;
        }

        // Compute composite hash = SHA256 of sorted individual hashes
        sort($hashList);
        $compositeHash = hash('sha256', implode('', $hashList));

        return array(
            'uniqueImages' => $uniqueImages,
            'imageContents' => $imageContents,
            'hashToOriginalIndexes' => $hashToOriginalIndexes,
            'compositeHash' => $compositeHash,
            'individualHashes' => $individualHashes,
            'indexHashes' => $indexHashes,
            'originalCount' => count($allImages),
            'uniqueCount' => count($uniqueImages),
            'failedCount' => $failedCount
        );
    }

    /**
     * Get stored composite hash for a product's images
     *
     * @param int $productId Dolibarr parent product ID
     * @param int $entity Entity ID
     * @return string|null Stored composite hash or null if not found
     * @since 2.2.0
     */
    private function getStoredCompositeHash($productId, $entity)
    {
        $sql = "SELECT images_composite_hash FROM " . MAIN_DB_PREFIX . "doli2shop_image_hashes
                WHERE fk_product = ? AND entity = ?";
        $result = SqlUtils::executeQuery($this->db, $sql, "getting stored image hash", false, [(int)$productId, (int)$entity]);
        if ($result) {
            $obj = $this->db->fetch_object($result);
            $this->db->free($result);
            if ($obj) {
                return $obj->images_composite_hash;
            }
        }
        return null;
    }

    /**
     * Update stored composite hash for a product's images
     *
     * Uses INSERT ON DUPLICATE KEY UPDATE for atomic upsert.
     *
     * @param int $productId Dolibarr parent product ID
     * @param int $entity Entity ID
     * @param string $compositeHash SHA256 composite hash
     * @param int $imageCount Number of images in the composite
     * @return bool Success
     * @since 2.2.0
     */
    private function updateStoredCompositeHash($productId, $entity, $compositeHash, $imageCount)
    {
        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "doli2shop_image_hashes
                (entity, fk_product, images_composite_hash, image_count, last_sync)
                VALUES (?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE
                    images_composite_hash = VALUES(images_composite_hash),
                    image_count = VALUES(image_count),
                    last_sync = NOW()";
        $result = SqlUtils::executeQuery($this->db, $sql, "updating stored image hash", false, [
            (int)$entity,
            (int)$productId,
            $compositeHash,
            (int)$imageCount
        ]);
        return ($result !== false);
    }

    /**
     * Décode la provenance des médias Shopify connus comme CRÉÉS PAR LE MODULE pour un produit
     * (colonne `shopify_media_ids`, JSON — migration 2.6.0d_2.6.0e). Les identifiants servent de
     * preuve de provenance (a) à isExistingMediaCreatedByModule() — HIGH, review 3 couches
     * 27/09/2026 : ne jamais supprimer un média que le module n'a pas lui-même posé.
     *
     * ⚠️ Forme `{"hash": string|null, "ids": string[]}` (re-review 28/09/2026, point 1c) — PAS un
     * simple tableau plat. Le hash composite associé est INDISPENSABLE pour décider si ce lot de
     * médias peut être RÉUTILISÉ sans recréation (syncProductAllImages()) : un lot dont le compte
     * d'identifiants coïncide par hasard avec le nombre d'images Dolibarr courant, mais qui a été
     * créé pour un état ANTÉRIEUR et différent des images (contenu changé, même total), serait
     * servi à tort comme "à jour" sans ce hash pour trancher — la réutilisation n'est tentée QUE si
     * ce hash correspond EXACTEMENT au hash composite courant.
     *
     * @param string|null $rawJson Valeur brute de la colonne (NULL/vide sur une ligne pas encore
     *                             alimentée par cette story, ou avant la migration)
     * @return array{hash: ?string, ids: string[], media_fp: array<string,string>, linked_hash: ?string, attempts: ?array, pending_delete: string[], pending_cycles: int, adopt_attempts: int, resend_done: bool, adopt_deferrals: int, absent: string[], absent_pending: string[], resend_attempts: int, resend_partial: bool, fail: array<string,int>}
     */
    private function decodeKnownModuleMediaIds($rawJson)
    {
        $empty = ['hash' => null, 'ids' => [], 'media_fp' => [], 'linked_hash' => null, 'attempts' => null, 'pending_delete' => [], 'pending_cycles' => 0, 'adopt_attempts' => 0, 'resend_done' => false, 'adopt_deferrals' => 0, 'absent' => [], 'absent_pending' => [], 'resend_attempts' => 0, 'resend_partial' => false, 'fail' => []];
        if (empty($rawJson)) {
            return $empty;
        }
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded) || !isset($decoded['ids']) || !is_array($decoded['ids'])) {
            return $empty;
        }
        $ids = array_values(array_filter($decoded['ids'], function ($v) {
            return is_string($v) && $v !== '';
        }));
        $hash = (isset($decoded['hash']) && is_string($decoded['hash']) && $decoded['hash'] !== '') ? $decoded['hash'] : null;

        // 2.6.9 : clés OPTIONNELLES de la réconciliation « variante - média » ; absentes = comportement antérieur, clés inconnues ignorées.
        // `media_fp` : [id média (nu dans le JSON, rendu en gid complet) => empreinte SHA-256 du contenu de l'image] ;
        // `variants_linked_hash` : marqueur (association voulue déjà réalisée) ; `variants_link_attempts` : {"h": association voulue, "n": tentatives en échec}.
        $mediaFp = array();
        if (isset($decoded['media_fp']) && is_array($decoded['media_fp'])) {
            foreach ($decoded['media_fp'] as $mediaKey => $fingerprint) {
                if ((is_string($mediaKey) || is_int($mediaKey)) && is_string($fingerprint) && preg_match('/^[0-9a-f]{64}$/', $fingerprint) === 1) {
                    $mediaFp[$this->toMediaGid($mediaKey)] = $fingerprint;
                }
            }
        }
        $linkedHash = (isset($decoded['variants_linked_hash']) && is_string($decoded['variants_linked_hash']) && $decoded['variants_linked_hash'] !== '') ? $decoded['variants_linked_hash'] : null;
        $attempts = null;
        if (isset($decoded['variants_link_attempts']) && is_array($decoded['variants_link_attempts'])
            && isset($decoded['variants_link_attempts']['h']) && is_string($decoded['variants_link_attempts']['h'])
            && isset($decoded['variants_link_attempts']['n']) && is_numeric($decoded['variants_link_attempts']['n'])) {
            $attempts = array('h' => $decoded['variants_link_attempts']['h'], 'n' => (int) $decoded['variants_link_attempts']['n']);
        }
        // `media_pending_delete` : anciens médias du module GARDÉS parce qu'une variante y était encore liée alors que l'association vers
        // le nouveau média n'était pas confirmée (une variante qui avait une image n'en est jamais privée par la synchro) ; supprimés
        // quand l'association est confirmée.
        $pendingDelete = array();
        if (isset($decoded['media_pending_delete']) && is_array($decoded['media_pending_delete'])) {
            foreach ($decoded['media_pending_delete'] as $pendingKey) {
                if ((is_string($pendingKey) || is_int($pendingKey)) && (string) $pendingKey !== '') {
                    $pendingDelete[] = $this->toMediaGid($pendingKey);
                }
            }
        }
        // `media_pending_cycles` : nombre de cycles consécutifs où ces médias sont restés gardés (borne de visibilité, jamais de suppression aveugle).
        $pendingCycles = (isset($decoded['media_pending_cycles']) && is_numeric($decoded['media_pending_cycles'])) ? max(0, (int) $decoded['media_pending_cycles']) : 0;
        // `fp_adopt_attempts` : cycles en échec RÉEL de l'adoption par empreinte (story b) ; `resend_done` : le repli `resend` a déjà renvoyé ce produit.
        $adoptAttempts = (isset($decoded['fp_adopt_attempts']) && is_numeric($decoded['fp_adopt_attempts'])) ? max(0, (int) $decoded['fp_adopt_attempts']) : 0;
        $resendDone = !empty($decoded['resend_done']);
        // `fp_adopt_deferrals` : cycles CONSÉCUTIFS de report de l'adoption (hors budget : média non READY, panne de transport) ; `fp_absent` :
        // médias connus du module mais ABSENTS chez Shopify (supprimés par le client), écartés de l'adoption (un par changement d'état, aucune relecture).
        $adoptDeferrals = (isset($decoded['fp_adopt_deferrals']) && is_numeric($decoded['fp_adopt_deferrals'])) ? max(0, (int) $decoded['fp_adopt_deferrals']) : 0;
        $absent = array();
        if (isset($decoded['fp_absent']) && is_array($decoded['fp_absent'])) {
            foreach ($decoded['fp_absent'] as $absentKey) {
                if ((is_string($absentKey) || is_int($absentKey)) && (string) $absentKey !== '') {
                    $absent[] = $this->toMediaGid($absentKey);
                }
            }
        }
        // `fp_absent_pending` : ids vus ABSENTS par UNE seule lecture complète (confirmés par une 2e lecture, d'un autre cycle, avant d'entrer dans
        // `fp_absent`) ; `resend_attempts` : renvois `resend` TENTÉS (plafond IMAGE_RESEND_MAX_ATTEMPTS) ; `resend_partial` : un renvoi a créé une partie
        // seulement de ses médias (aucun nouveau renvoi tant qu'ils existent).
        $absentPending = array();
        if (isset($decoded['fp_absent_pending']) && is_array($decoded['fp_absent_pending'])) {
            foreach ($decoded['fp_absent_pending'] as $pendingAbsentKey) {
                if ((is_string($pendingAbsentKey) || is_int($pendingAbsentKey)) && (string) $pendingAbsentKey !== '') {
                    $absentPending[] = $this->toMediaGid($pendingAbsentKey);
                }
            }
        }
        $resendAttempts = (isset($decoded['resend_attempts']) && is_numeric($decoded['resend_attempts'])) ? max(0, (int) $decoded['resend_attempts']) : 0;
        $resendPartial = !empty($decoded['resend_partial']);
        // `fp_fail` : {id média nu => nombre d'échecs RÉELS de son adoption} (3e lot) : ordonne les candidats (jamais-échoués d'abord) et exclut
        // un id à IMAGE_ADOPTION_MAX_ATTEMPTS échecs (lui seul, pas le lot). Effacé par l'adoption de cet id, par la création et par « Forcer ».
        $failures = array();
        if (isset($decoded['fp_fail']) && is_array($decoded['fp_fail'])) {
            foreach ($decoded['fp_fail'] as $failKey => $failCount) {
                if ((is_string($failKey) || is_int($failKey)) && (string) $failKey !== '' && is_numeric($failCount) && (int) $failCount > 0) {
                    $failures[$this->toMediaGid($failKey)] = (int) $failCount;
                }
            }
        }
        return ['hash' => $hash, 'ids' => $ids, 'media_fp' => $mediaFp, 'linked_hash' => $linkedHash, 'attempts' => $attempts, 'pending_delete' => array_values(array_unique($pendingDelete)), 'pending_cycles' => $pendingCycles, 'adopt_attempts' => $adoptAttempts, 'resend_done' => $resendDone, 'adopt_deferrals' => $adoptDeferrals, 'absent' => array_values(array_unique($absent)), 'absent_pending' => array_values(array_unique($absentPending)), 'resend_attempts' => $resendAttempts, 'resend_partial' => $resendPartial, 'fail' => $failures];
    }

    /**
     * UPDATE de `shopify_media_ids` de saveKnownModuleMediaIds() (3 `?` : json, id produit, entité). Écrit la ligne
     * RÉELLEMENT lue par buildImagesProductMappingSelectSql() : la sonde d'écriture exclut, comme la lecture, les
     * lignes provisoires `TEMP_LOCK_*`. getStoreId() == 0 : SQL historique inchangé.
     *
     * @param int $dolibarrProductId ID Dolibarr du produit (1re variante pour un produit à variantes)
     * @param int $entity            Entité
     * @return string
     * @since 2.6.3
     */
    private function buildKnownMediaIdsUpdateSql($dolibarrProductId, $entity)
    {
        return "UPDATE " . MAIN_DB_PREFIX . $this->table_element . "
                SET shopify_media_ids = ?
                WHERE fk_product = ? AND entity = ?"
            . $this->resolveMappingStoreWriteScope(
                "fk_product = " . (int) $dolibarrProductId . " AND entity = " . (int) $entity
                . " AND shopifyProductId NOT LIKE 'TEMP\\_LOCK\\_%'"
            );
    }

    /**
     * Persiste la liste des médias Shopify reconnus comme créés par le module pour ce produit,
     * ainsi que le hash composite (état des images Dolibarr) auquel ce lot correspond.
     *
     * ⚠️ Le hash est ESSENTIEL (re-review 28/09/2026, point 1c) : c'est lui qui permet à un cycle
     * ultérieur de décider si ce lot peut être RÉUTILISÉ tel quel (hash identique au hash composite
     * courant -> même état d'images Dolibarr) ou doit être traité comme potentiellement PÉRIMÉ
     * (hash différent -> les images ont changé depuis, ne jamais servir ce lot comme "à jour" même
     * si son compte d'identifiants coïncide par hasard avec le nouveau compte d'images).
     *
     * 2.6.3 (story medias-connus-ecriture-non-bornee-par-boutique) : l'écriture est BORNÉE à la ligne de la boutique
     * courante, celle que lit buildImagesProductMappingSelectSql() (voir buildKnownMediaIdsUpdateSql()). Un produit
     * mappé sur plusieurs boutiques ne voit plus sa provenance de médias écrasée par le cycle d'une autre boutique.
     *
     * @param int         $dolibarrProductId
     * @param int         $entity
     * @param string[]    $mediaIds
     * @param string|null $compositeHash Hash composite courant (état des images Dolibarr)
     * @return void
     */
    private function saveKnownModuleMediaIds($dolibarrProductId, $entity, array $mediaIds, $compositeHash)
    {
        $mediaIds = array_values(array_unique($mediaIds));
        sort($mediaIds);
        $json = json_encode(['hash' => $compositeHash, 'ids' => $mediaIds]);
        $sql = $this->buildKnownMediaIdsUpdateSql($dolibarrProductId, $entity);
        SqlUtils::executeQuery($this->db, $sql, "updating known module media ids", false, [
            $json,
            (int) $dolibarrProductId,
            (int) $entity
        ]);
    }

    /**
     * Remet à zéro l'état de réconciliation « variante - média » d'un CYCLE (compteurs, plafonds, état en attente). Appelée au
     * début de importProducts() et de importProductsManual(). Un état encore en attente ici signalerait une écriture manquée.
     *
     * @return void
     * @since 2.6.9
     */
    public function resetVariantMediaCycleState()
    {
        if (!empty($this->variantMediaPendingState)) {
            $this->log('ImportProducts::resetVariantMediaCycleState - ' . count($this->variantMediaPendingState)
                . " écriture(s) d'état de réconciliation des variantes en attente ABANDONNÉE(S) (écriture manquée) : reprises au prochain cycle", LOG_WARNING);
        }
        $this->variantMediaPendingState = array();
        $this->variantMediaProductsThisCycle = 0;
        $this->variantMediaVariantsThisCycle = 0;
        $this->variantMediaNoFingerprintWarnings = 0;
        $this->variantMediaPendingWarnings = 0;
        $this->imagesVariantLinkFailedCount = 0;
        $this->imagesVariantLinkFailedRefs = [];
        $this->imagesFingerprintAdoptedCount = 0;
        $this->imagesFingerprintFailedCount = 0;
        $this->imagesFingerprintDeferredCount = 0;
        $this->imagesResendCount = 0;
        $this->adoptionDownloadSecondsUsed = 0.0;
        $this->imageResendProductsThisCycle = 0;
    }

    /**
     * Trie les déclinaisons par id Dolibarr croissant (décision 7 du mainteneur, 22/11) : résultat STABLE d'un cycle à l'autre
     * pour le donneur d'héritage (Story 8.1) et pour la ligne porteuse de `shopify_media_ids` (`$dolVariants[0]`).
     *
     * @param array $dolVariants Déclinaisons Dolibarr
     * @return array Même contenu, réindexé, trié par id
     * @since 2.6.9
     */
    private function sortVariantsByDolibarrId(array $dolVariants)
    {
        $sorted = array_values($dolVariants);
        usort($sorted, function ($left, $right) {
            return ((int) $left->id) <=> ((int) $right->id);
        });
        return $sorted;
    }

    /**
     * Repli de LECTURE de la ligne porteuse (contrôle préalable de la story 2.6.9) : le tri par id Dolibarr peut, dans de rares
     * groupes, changer la ligne porteuse de `shopify_media_ids` (avant 2.6.9, la première déclinaison de la sélection SQL, sans
     * ORDER BY). Quand la ligne porteuse (la plus petite id) n'a AUCUN état, on cherche le premier état non vide sur les autres
     * lignes du MÊME groupe (même produit Shopify), pour que le lot ne paraisse pas absent (recréation à tort).
     *
     * @param array  $dolVariants      Déclinaisons triées
     * @param int    $carrierId        Id Dolibarr de la ligne porteuse
     * @param string $shopifyProductId Produit Shopify du mapping lu
     * @return array{json:string,fk_product:int}|null JSON brut trouvé ET ligne où il se trouve (l'état se lit et s'écrit sur CETTE ligne), ou null
     * @since 2.6.9
     */
    private function readFallbackKnownMediaIdsJson(array $dolVariants, $carrierId, $shopifyProductId)
    {
        $otherIds = array();
        foreach ($dolVariants as $dolVariant) {
            if ((int) $dolVariant->id > 0 && (int) $dolVariant->id !== (int) $carrierId) {
                $otherIds[] = (int) $dolVariant->id;
            }
        }
        if (empty($otherIds)) {
            return null;
        }
        $sql = "SELECT fk_product, shopify_media_ids FROM " . MAIN_DB_PREFIX . $this->table_element
            . " WHERE fk_product IN (" . implode(',', $otherIds) . ") AND entity = " . (int) $this->entity
            . " AND shopifyProductId = ? AND shopify_media_ids IS NOT NULL AND shopify_media_ids <> ''"
            . " AND shopifyProductId NOT LIKE 'TEMP\\_LOCK\\_%'"
            . $this->buildMappingStoreReadScope() . " ORDER BY fk_product ASC LIMIT 1";
        $result = SqlUtils::executeQuery($this->db, $sql, "fallback read of media ids on other variant rows", false, [(string) $shopifyProductId]);
        if (!$result) {
            return null;
        }
        $row = $this->db->fetch_object($result);
        $this->db->free($result);
        if (!$row || empty($row->shopify_media_ids)) {
            return null;
        }
        $this->log("ImportProducts::readFallbackKnownMediaIdsJson - état des médias trouvé sur la ligne #" . (int) $row->fk_product
            . " (ligne porteuse #" . (int) $carrierId . " sans état) : repli de lecture, jamais de recréation du lot", LOG_INFO);
        return array('json' => (string) $row->shopify_media_ids, 'fk_product' => (int) $row->fk_product);
    }

    /**
     * Empreinte (SHA-256) de l'ASSOCIATION VOULUE : liste triée des « variantId:empreinte » (propagations incluses). Sert de
     * marqueur (variants_linked_hash) et de clé du compteur de tentatives. Volontairement PAS le hash composite des images : il
     * est insensible à l'attribution image - variante et à l'ordre, donc muet quand une image change de variante.
     *
     * @param array<string,array{fp:?string,inherited:bool}> $desired Association voulue par variante
     * @return string
     * @since 2.6.9
     */
    private function computeAssociationHash(array $desired)
    {
        $lines = array();
        foreach ($desired as $variantId => $entry) {
            $lines[] = (string) $variantId . ':' . (isset($entry['fp']) && $entry['fp'] !== null ? $entry['fp'] : '-');
        }
        sort($lines);
        return hash('sha256', implode("\n", $lines));
    }

    /**
     * Propagation Story 8.1 (déplacée telle quelle de syncProductAllImages(), avec le tri par id Dolibarr de la décision 7) :
     * pour un produit à attribut visuel (couleur...) dont seule une déclinaison par valeur porte une image, les déclinaisons
     * SANS image héritent de l'entrée de la première déclinaison du groupe qui en a une (donneur = plus petit id Dolibarr).
     *
     * @param object $dolParentProduct       Produit parent Dolibarr
     * @param array  $dolVariants            Déclinaisons Dolibarr
     * @param array  $allVariantShopifyIds   [id Dolibarr => id variante Shopify]
     * @param array  $variantEntries         [id variante Shopify => entrée non vide] : seules les variantes AYANT une entrée sont donneuses
     * @param array  $ownImageVariantIds     Carte [id variante Shopify => true] des variantes qui ont leurs propres images (jamais héritières)
     * @return array{entries:array,inherited:array} entrées enrichies des héritages ; ids Shopify des variantes héritières
     * @since 2.6.9
     */
    private function propagateVariantMediaToSiblings($dolParentProduct, array $dolVariants, array $allVariantShopifyIds, array $variantEntries, array $ownImageVariantIds = array())
    {
        $inheritedIds = array();
        if (empty($dolVariants) || empty($allVariantShopifyIds) || empty($variantEntries)) {
            return array('entries' => $variantEntries, 'inherited' => $inheritedIds);
        }
        $visualAttr = $this->detectVisualAttribute($dolParentProduct);
        if ($visualAttr === null) {
            return array('entries' => $variantEntries, 'inherited' => $inheritedIds);
        }

        // Build list of active variants (those with a Shopify mapping), triées par id Dolibarr (décision 7)
        $activeVariants = array();
        foreach ($this->sortVariantsByDolibarrId($dolVariants) as $dv) {
            if (isset($allVariantShopifyIds[(int) $dv->id])) {
                $activeVariants[] = $dv;
            }
        }

        $groups = $this->groupVariantsByVisualAttribute($activeVariants, $visualAttr);

        $propagatedCount = 0;
        foreach ($groups as $attrValue => $groupVariants) {
            // Find donor: first variant in group that has media
            $donorEntry = array();
            $donorRef = '';
            foreach ($groupVariants as $gv) {
                $shopifyVId = isset($allVariantShopifyIds[(int) $gv->id]) ? $allVariantShopifyIds[(int) $gv->id] : '';
                if (!empty($shopifyVId) && !empty($variantEntries[$shopifyVId])) {
                    $donorEntry = $variantEntries[$shopifyVId];
                    $donorRef = $gv->ref;
                    break;
                }
            }

            // Propagate to siblings without media
            if (!empty($donorEntry)) {
                foreach ($groupVariants as $gv) {
                    $shopifyVId = isset($allVariantShopifyIds[(int) $gv->id]) ? $allVariantShopifyIds[(int) $gv->id] : '';
                    if (!empty($shopifyVId) && empty($variantEntries[$shopifyVId]) && !isset($ownImageVariantIds[$shopifyVId])) {
                        $variantEntries[$shopifyVId] = $donorEntry;
                        $inheritedIds[] = $shopifyVId;
                        $propagatedCount++;
                        $this->log("ImportProducts::syncProductAllImages - Variant " . $gv->ref . " inherits image from sibling " . $donorRef . " (shared attribute: " . $visualAttr . "=" . $attrValue . ")", LOG_INFO);
                    }
                }
            }
        }

        if ($propagatedCount > 0) {
            $this->log("ImportProducts::syncProductAllImages - Story 8.1: Propagated media to " . $propagatedCount . " sibling variants via visual attribute '" . $visualAttr . "'", LOG_INFO);
        }

        return array('entries' => $variantEntries, 'inherited' => $inheritedIds);
    }

    /**
     * Association VOULUE par variante, indépendante de sa source : [id variante Shopify => ['fp' => empreinte SHA-256 de la PREMIÈRE
     * image Dolibarr de la variante (ordre Dolibarr), ou null si illisible ; 'inherited' => hérité d'un frère (Story 8.1)]].
     * Décision 8 : un seul média par variante, celui de l'image d'ordre premier ; AUCUN repli sur la 2e image si la première est
     * illisible (empreinte null). Une variante sans image Dolibarr n'a pas d'entrée (jamais touchée).
     *
     * @param array  $allImages            Images collectées (parent + variantes, ordre Dolibarr), entrées 'type' / 'variantId'
     * @param array  $indexHashes          [index dans $allImages => empreinte] des images LUES (deduplicateImages())
     * @param object $dolParentProduct     Produit parent
     * @param array  $dolVariants          Déclinaisons
     * @param array  $allVariantShopifyIds [id Dolibarr => id variante Shopify]
     * @return array<string,array{fp:?string,inherited:bool}>
     * @since 2.6.9
     */
    private function buildDesiredVariantFingerprints(array $allImages, array $indexHashes, $dolParentProduct, array $dolVariants, array $allVariantShopifyIds)
    {
        $desired = array();
        $donorEntries = array();
        $ownImageVariants = array();
        foreach ($allImages as $index => $imageInfo) {
            if (!isset($imageInfo['type']) || $imageInfo['type'] !== 'variant' || empty($imageInfo['variantId'])) {
                continue;
            }
            $variantKey = (string) $imageInfo['variantId'];
            if (isset($ownImageVariants[$variantKey])) {
                continue; // pas la première image de la variante
            }
            $ownImageVariants[$variantKey] = true;
            $fingerprint = isset($indexHashes[$index]) ? $indexHashes[$index] : null;
            $desired[$variantKey] = array('fp' => $fingerprint, 'inherited' => false);
            if ($fingerprint !== null) {
                $donorEntries[$variantKey] = array('fp' => $fingerprint);
            }
        }
        if (empty($desired)) {
            return array();
        }
        $propagation = $this->propagateVariantMediaToSiblings($dolParentProduct, $dolVariants, $allVariantShopifyIds, $donorEntries, $ownImageVariants);
        foreach ($propagation['inherited'] as $inheritedVariantId) {
            $desired[(string) $inheritedVariantId] = array('fp' => $propagation['entries'][$inheritedVariantId]['fp'], 'inherited' => true);
        }
        return $desired;
    }

    /**
     * Réconciliation « variante - média » (story images-variantes, HOTFIX 2.6.9) : lit l'état RÉEL des variantes chez Shopify,
     * ne corrige que l'écart (AUCUNE création, suppression ni réordonnancement de média), lit le résultat de chaque mutation
     * (ShopifyApi::extractMediaUserErrors()) et ne lie que du READY.
     *
     * Règles (Dolibarr fait foi) : variante sans entrée voulue, jamais touchée ; déjà liée au média voulu, aucune mutation ; liée à
     * un média INCONNU du module (posé à la main), conservée ; liée à un AUTRE média du module (dont un doublon de même contenu
     * non premier), détachée puis liée (si $allowDetach) ; variante héritière (Story 8.1) jamais écrasée, sauf si son média est
     * REMPLAÇABLE ($replaceableIds : médias que l'étape 9 de la création va supprimer). Média voulu = celui de l'empreinte
     * `fp`, le PREMIER dans l'ordre des médias du produit chez Shopify en cas de doublons (jamais l'id). Un média non READY n'est
     * jamais soumis (report). Plafonds par cycle : 10 produits, 50 variantes. Toute exception est capturée : le reste est reporté.
     *
     * @param string $shopifyProductId   Produit Shopify
     * @param object $dolParentProduct   Produit parent Dolibarr (journaux)
     * @param array  $desiredFingerprints [id variante Shopify => ['fp' => ?sha256, 'inherited' => bool]]
     * @param array  $mediaFp            [id média (gid complet ou nu) => empreinte] des médias du module connus
     * @param array  $mediaStatuses      [gid => statut] connus de l'appelant (prime sur ceux de la liste lue), éventuellement vide
     * @param array  $knownIds           Identifiants (gid) des médias connus comme créés par le module
     * @param bool   $allowDetach        Autorise le détachement d'un média du module différent du voulu
     * @param array  $replaceableIds     Identifiants (gid) remplaçables même sur une variante héritière
     * @param bool   $missingMediaIsDeferred Un média absent pour une empreinte est un REPORT (création partielle) et non un échec
     * Règle du mainteneur (22/11) : UNE VARIANTE QUI AVAIT UNE IMAGE N'EN EST JAMAIS PRIVÉE PAR LA SYNCHRO. Le résultat porte donc
     * `hold` (médias encore liés à une variante dont l'association voulue n'est PAS confirmée : l'appelant ne doit pas les supprimer)
     * et `holdAll` (la lecture de l'état des variantes n'a pas eu lieu : l'appelant ne doit supprimer AUCUN média remplaçable). Un
     * détachement réussi suivi d'une association en échec ou reportée est défait aussitôt (ré-association de l'ancien média).
     *
     * @return array{failed:int,deferred:int,done:bool,linked:int,detached:int,hold:string[],holdAll:bool}
     * @since 2.6.9
     */
    protected function reconcileVariantMedia($shopifyProductId, $dolParentProduct, array $desiredFingerprints, array $mediaFp, array $mediaStatuses, array $knownIds, $allowDetach, array $replaceableIds = array(), $missingMediaIsDeferred = false)
    {
        $result = array('failed' => 0, 'deferred' => 0, 'done' => false, 'linked' => 0, 'detached' => 0, 'hold' => array(), 'holdAll' => false, 'variantsRead' => false);
        $logPrefix = "ImportProducts::reconcileVariantMedia - produit " . (isset($dolParentProduct->ref) ? $dolParentProduct->ref : '?') . " (Shopify " . $shopifyProductId . ") : ";
        $total = count($desiredFingerprints);
        if ($total === 0) {
            $result['done'] = true;
            return $result;
        }
        if ($this->variantMediaProductsThisCycle >= self::VARIANT_MEDIA_MAX_PRODUCTS_PER_CYCLE) {
            $this->log($logPrefix . "plafond de " . self::VARIANT_MEDIA_MAX_PRODUCTS_PER_CYCLE . " produits réconciliés par cycle atteint, reporté au cycle suivant", LOG_INFO);
            $result['deferred'] = $total;
            $result['holdAll'] = true;
            return $result;
        }
        $this->variantMediaProductsThisCycle++;

        $variantKeys = array_map('strval', array_keys($desiredFingerprints));
        sort($variantKeys, SORT_NUMERIC);
        $position = 0;
        $holdByVariant = array();
        $result['holdAll'] = true; // levé dès que l'état réel des variantes est lu
        try {
            $mediaList = $this->shopifyApi->getProductImagesChecked($shopifyProductId);
            if ($mediaList === null) {
                $this->log($logPrefix . "liste des médias illisible, aucune mutation (reporté, aucune tentative comptée)", LOG_WARNING);
                $result['deferred'] = $total;
                return $result;
            }
            $variantMedia = $this->shopifyApi->getProductVariantsMedia($shopifyProductId);
            if ($variantMedia === null) {
                $this->log($logPrefix . "médias des variantes illisibles, aucune mutation (reporté, aucune tentative comptée)", LOG_WARNING);
                $result['deferred'] = $total;
                return $result;
            }
            $result['holdAll'] = false;
            // Médias actuellement liés aux variantes voulues : gardés (jamais supprimés par l'appelant) tant que la variante n'est pas
            // confirmée sur son média voulu.
            foreach ($variantKeys as $heldVariantKey) {
                if (isset($variantMedia[$heldVariantKey]) && $variantMedia[$heldVariantKey] !== null) {
                    $holdByVariant[$heldVariantKey] = (string) $variantMedia[$heldVariantKey];
                }
            }
            // Variantes SANS entrée voulue (sans image Dolibarr, ou héritière dont l'héritage a disparu) : la réconciliation n'y touche
            // jamais, le média auquel elles sont liées reste donc lié et DOIT être gardé (règle du mainteneur : une variante qui avait
            // une image n'en est jamais privée). Aucune lecture de plus : l'état des variantes vient d'être lu.
            $result['variantsRead'] = true;
            foreach ($variantMedia as $otherVariantKey => $otherLinkedMedia) {
                if (!in_array((string) $otherVariantKey, $variantKeys, true) && $otherLinkedMedia !== null && $otherLinkedMedia !== '') {
                    $holdByVariant['other:' . $otherVariantKey] = $this->toMediaGid($otherLinkedMedia);
                }
            }

            $fpByGid = array();
            foreach ($mediaFp as $mediaKey => $fingerprint) {
                $fpByGid[$this->toMediaGid($mediaKey)] = $fingerprint;
            }
            $statusByGid = array();
            $fpToMedia = array(); // empreinte => PREMIER média (ordre Shopify) non FAILED
            foreach ($mediaList as $mediaNode) {
                $mediaGid = (string) $mediaNode->id;
                $status = isset($mediaStatuses[$mediaGid]) ? $mediaStatuses[$mediaGid] : (isset($mediaNode->status) ? (string) $mediaNode->status : null);
                $statusByGid[$mediaGid] = $status;
                if ($status === 'FAILED' || !isset($fpByGid[$mediaGid])) {
                    continue;
                }
                if (!isset($fpToMedia[$fpByGid[$mediaGid]])) {
                    $fpToMedia[$fpByGid[$mediaGid]] = $mediaGid;
                }
            }

            foreach ($variantKeys as $position => $variantKey) {
                $entry = $desiredFingerprints[$variantKey];
                $fingerprint = isset($entry['fp']) ? $entry['fp'] : null;
                $inherited = !empty($entry['inherited']);

                if ($fingerprint === null) {
                    $this->log($logPrefix . "variante " . $variantKey . " : première image Dolibarr illisible, variante non réconciliée (aucun repli sur la 2e image)", LOG_WARNING);
                    $result['failed']++;
                    continue;
                }
                if (!array_key_exists($variantKey, $variantMedia)) {
                    $this->log($logPrefix . "variante " . $variantKey . " absente du produit chez Shopify, non réconciliée", LOG_WARNING);
                    $result['failed']++;
                    continue;
                }
                $wantedMedia = isset($fpToMedia[$fingerprint]) ? $fpToMedia[$fingerprint] : null;
                if ($wantedMedia === null) {
                    if ($missingMediaIsDeferred) {
                        $result['deferred']++;
                    } else {
                        $this->log($logPrefix . "variante " . $variantKey . " : aucun média Shopify d'empreinte " . substr($fingerprint, 0, 12) . " (aucune création par la réconciliation), non réconciliée", LOG_WARNING);
                        $result['failed']++;
                    }
                    continue;
                }
                if (!isset($statusByGid[$wantedMedia]) || $statusByGid[$wantedMedia] !== 'READY') {
                    $this->log($logPrefix . "variante " . $variantKey . " : média " . $wantedMedia . " pas encore READY (" . (isset($statusByGid[$wantedMedia]) ? $statusByGid[$wantedMedia] : 'inconnu') . "), reporté", LOG_INFO);
                    $result['deferred']++;
                    continue;
                }

                $currentMedia = $variantMedia[$variantKey];
                if ($currentMedia === $wantedMedia) {
                    unset($holdByVariant[$variantKey]);
                    continue; // déjà bien liée
                }
                // Doublon de contenu : la variante est déjà liée à un AUTRE média de MÊME empreinte que le voulu (même contenu, ordre Shopify
                // différent). Rien à corriger : la détacher puis la relier au premier doublon ne ferait que du churn et ouvrirait une fenêtre
                // sans image. Le média courant reste GARDÉ (hold maintenu) : il n'est jamais supprimé sous la variante. Pas applicable à un
                // média que l'appelant va supprimer (remplaçable) : la variante doit alors passer au média voulu.
                if ($currentMedia !== null && !in_array($currentMedia, $replaceableIds, true)
                    && isset($fpByGid[$currentMedia]) && $fpByGid[$currentMedia] === $fingerprint
                    && isset($statusByGid[$currentMedia]) && $statusByGid[$currentMedia] === 'READY') {
                    $this->log($logPrefix . "variante " . $variantKey . " déjà liée au média " . $currentMedia . ", de même contenu que le média voulu " . $wantedMedia . " (doublon) : conservée", LOG_DEBUG);
                    continue;
                }
                $needsDetach = false;
                if ($currentMedia !== null) {
                    $isReplaceable = in_array($currentMedia, $replaceableIds, true);
                    $isModuleMedia = $isReplaceable || in_array($currentMedia, $knownIds, true) || isset($fpByGid[$currentMedia]);
                    if (!$isModuleMedia) {
                        $this->log($logPrefix . "variante " . $variantKey . " liée au média " . $currentMedia . ", inconnu du module : conservée", LOG_INFO);
                        continue;
                    }
                    if ($inherited && !$isReplaceable) {
                        $this->log($logPrefix . "variante " . $variantKey . " (image héritée d'un frère) déjà liée au média " . $currentMedia . " : conservée", LOG_INFO);
                        continue;
                    }
                    if (!$allowDetach) {
                        $this->log($logPrefix . "variante " . $variantKey . " liée à un autre média du module (" . $currentMedia . ") et détachement non autorisé : conservée", LOG_INFO);
                        continue;
                    }
                    $needsDetach = true;
                }

                if ($this->variantMediaVariantsThisCycle >= self::VARIANT_MEDIA_MAX_VARIANTS_PER_CYCLE) {
                    $this->log($logPrefix . "plafond de " . self::VARIANT_MEDIA_MAX_VARIANTS_PER_CYCLE . " variantes réconciliées par cycle atteint, le reste est reporté au cycle suivant", LOG_INFO);
                    $result['deferred'] += count($variantKeys) - $position;
                    break;
                }
                $this->variantMediaVariantsThisCycle++;

                if ($needsDetach) {
                    $detachResponse = $this->shopifyApi->detachImageFromVariant($this->toMediaIdBare($currentMedia), $shopifyProductId, $variantKey);
                    $detachErrors = ShopifyApi::extractMediaUserErrors($detachResponse, 'productVariantDetachMedia');
                    $detachSeverity = ShopifyApi::worstMediaErrorSeverity($detachErrors);
                    if ($detachSeverity === 'failure') {
                        $this->log($logPrefix . "variante " . $variantKey . " : détachement du média " . $currentMedia . " en échec : " . json_encode($detachErrors), LOG_WARNING);
                        $result['failed']++;
                        continue;
                    }
                    if ($detachSeverity === 'deferred') {
                        // Un détachement reporté ne consomme AUCUNE tentative et n'est jamais suivi d'une association (la variante garde son média).
                        $this->log($logPrefix . "variante " . $variantKey . " : détachement reporté : " . json_encode($detachErrors), LOG_INFO);
                        $result['deferred']++;
                        if ($this->mediaErrorsContainThrottle($detachErrors)) {
                            $this->log($logPrefix . "débit Shopify épuisé (THROTTLED) : arrêt de la réconciliation de ce produit, le reste est reporté", LOG_INFO);
                            $result['deferred'] += count($variantKeys) - $position - 1;
                            break;
                        }
                        continue;
                    }
                    $result['detached']++;
                }

                try {
                    $linkResponse = $this->shopifyApi->linkImageToVariant($this->toMediaIdBare($wantedMedia), $shopifyProductId, $variantKey);
                } catch (\Throwable $linkException) {
                    // Exception (réseau, GraphQL) après un détachement RÉUSSI : la variante serait vide ; on la remet sur son ancien média
                    // avant de laisser l'exception remonter (le reste du produit est reporté).
                    if ($needsDetach) {
                        $this->restoreDetachedVariantMedia($logPrefix, $shopifyProductId, $variantKey, $currentMedia, $statusByGid);
                    }
                    throw $linkException;
                }
                $linkErrors = ShopifyApi::extractMediaUserErrors($linkResponse, 'productVariantAppendMedia');
                $linkSeverity = ShopifyApi::worstMediaErrorSeverity($linkErrors);
                if ($linkSeverity === 'failure') {
                    $this->log($logPrefix . "variante " . $variantKey . " : association du média " . $wantedMedia . " en échec : " . json_encode($linkErrors), LOG_WARNING);
                    $result['failed']++;
                } elseif ($linkSeverity === 'deferred') {
                    $this->log($logPrefix . "variante " . $variantKey . " : association reportée : " . json_encode($linkErrors), LOG_INFO);
                    $result['deferred']++;
                } else {
                    $result['linked']++;
                    unset($holdByVariant[$variantKey]);
                    $this->log($logPrefix . "variante " . $variantKey . " liée au média " . $wantedMedia, LOG_DEBUG);
                }

                if (($linkSeverity === 'failure' || $linkSeverity === 'deferred') && $needsDetach) {
                    // Détachement réussi mais association non faite : la variante serait VIDE. On la remet aussitôt sur son ancien média
                    // (toujours présent et READY), qui reste gardé (hold) tant que l'association voulue n'est pas confirmée.
                    $this->restoreDetachedVariantMedia($logPrefix, $shopifyProductId, $variantKey, $currentMedia, $statusByGid);
                }
                if ($linkSeverity === 'deferred' && $this->mediaErrorsContainThrottle($linkErrors)) {
                    $this->log($logPrefix . "débit Shopify épuisé (THROTTLED) : arrêt de la réconciliation de ce produit, le reste est reporté", LOG_INFO);
                    $result['deferred'] += count($variantKeys) - $position - 1;
                    break;
                }
            }
        } catch (\Throwable $e) {
            $this->log($logPrefix . "erreur pendant la réconciliation (" . $e->getMessage() . ") : reste reporté au cycle suivant", LOG_WARNING);
            $result['deferred'] += max(1, count($variantKeys) - $position);
        }
        $result['hold'] = array_values(array_unique($holdByVariant));

        $result['done'] = ($result['failed'] === 0 && $result['deferred'] === 0);
        return $result;
    }

    /**
     * Identifiant de média complet (`gid://shopify/MediaImage/…`) depuis une forme nue ou complète.
     *
     * @param string|int $mediaId Identifiant
     * @return string
     * @since 2.6.9
     */
    private function toMediaGid($mediaId)
    {
        $mediaId = (string) $mediaId;
        return strpos($mediaId, 'gid://') === 0 ? $mediaId : 'gid://shopify/MediaImage/' . $mediaId;
    }

    /**
     * Identifiant de média NU (sans préfixe gid), la forme attendue par linkImageToVariant() / detachImageFromVariant().
     *
     * @param string|int $mediaId Identifiant
     * @return string
     * @since 2.6.9
     */
    private function toMediaIdBare($mediaId)
    {
        return str_replace('gid://shopify/MediaImage/', '', (string) $mediaId);
    }

    /**
     * Une des erreurs de média rendues par ShopifyApi::extractMediaUserErrors() est-elle un THROTTLED (débit épuisé) ?
     *
     * @param array $mediaErrors Liste rendue par extractMediaUserErrors()
     * @return bool
     * @since 2.6.9
     */
    private function mediaErrorsContainThrottle(array $mediaErrors)
    {
        foreach ($mediaErrors as $mediaError) {
            if (isset($mediaError['code']) && $mediaError['code'] === 'THROTTLED') {
                return true;
            }
        }
        return false;
    }

    /**
     * Ré-associe l'ancien média d'une variante que la réconciliation vient de DÉTACHER mais dont la nouvelle association a échoué ou
     * été reportée (règle du mainteneur : une variante qui avait une image n'en est jamais privée par la synchro). Possible seulement si
     * l'ancien média est encore présent et READY ; sinon, ou si l'association échoue, LOG_WARNING (la variante est alors vide).
     *
     * @param string $logPrefix        Préfixe de journal
     * @param string $shopifyProductId Produit Shopify
     * @param string $variantKey       Variante Shopify
     * @param string $oldMedia         Ancien média (gid) détaché
     * @param array  $statusByGid      [gid => statut] des médias du produit
     * @return bool true si la variante a retrouvé son ancien média
     * @since 2.6.9
     */
    private function restoreDetachedVariantMedia($logPrefix, $shopifyProductId, $variantKey, $oldMedia, array $statusByGid)
    {
        if (!isset($statusByGid[$oldMedia]) || $statusByGid[$oldMedia] !== 'READY') {
            $this->log($logPrefix . "variante " . $variantKey . " : ancien média " . $oldMedia . " absent ou non READY, impossible de le ré-associer : la variante est SANS image jusqu'au cycle suivant", LOG_WARNING);
            return false;
        }
        try {
            $restoreResponse = $this->shopifyApi->linkImageToVariant($this->toMediaIdBare($oldMedia), $shopifyProductId, $variantKey);
            $restoreErrors = ShopifyApi::extractMediaUserErrors($restoreResponse, 'productVariantAppendMedia');
            if (ShopifyApi::worstMediaErrorSeverity($restoreErrors) === 'none') {
                $this->log($logPrefix . "variante " . $variantKey . " : association non faite, ancien média " . $oldMedia . " ré-associé (jamais de variante vidée)", LOG_INFO);
                return true;
            }
            $this->log($logPrefix . "variante " . $variantKey . " : ré-association de l'ancien média " . $oldMedia . " en échec (" . json_encode($restoreErrors) . ") : la variante est SANS image jusqu'au cycle suivant", LOG_WARNING);
        } catch (\Throwable $e) {
            $this->log($logPrefix . "variante " . $variantKey . " : ré-association de l'ancien média " . $oldMedia . " impossible (" . $e->getMessage() . ") : la variante est SANS image jusqu'au cycle suivant", LOG_WARNING);
        }
        return false;
    }

    /**
     * Parmi les médias que l'appelant s'apprête à supprimer, ceux qu'il doit GARDER : encore liés à une variante dont l'association
     * voulue n'est pas confirmée (`hold` du résultat), ou TOUS si l'état des variantes n'a pas pu être lu (`holdAll`).
     *
     * Règle du mainteneur : une variante qui avait une image n'en est jamais privée. Un résultat `null` (aucune réconciliation : marqueur
     * égal à l'association voulue, plafond de tentatives, lot sans `media_fp`, rien de voulu) ne veut PAS dire « rien à garder » :
     * les médias des variantes sont RELUS chez Shopify, et tout candidat encore lié à une variante est gardé ; lecture impossible =
     * tout est gardé.
     *
     * @param array      $candidateIds     Médias candidats à la suppression (gid)
     * @param array|null $result           Résultat de reconcileVariantMedia() (null : aucune réconciliation n'a eu lieu)
     * @param string     $shopifyProductId Produit Shopify (relecture des variantes quand le résultat est null)
     * @return string[]
     * @since 2.6.9
     */
    private function selectHeldMediaIds(array $candidateIds, $result, $shopifyProductId)
    {
        if (empty($candidateIds)) {
            return array();
        }
        if (!empty($result['holdAll'])) {
            return array_values($candidateIds);
        }
        // Résultat null, ou réconciliation qui n'a pas lu les variantes (rien de voulu) : relecture. Sinon `hold` couvre TOUTES les
        // variantes lues (voulues ou non) : aucune lecture de plus.
        if ($result === null || (isset($result['variantsRead']) && $result['variantsRead'] === false)) {
            return $this->selectCandidatesLinkedToVariants($candidateIds, $shopifyProductId);
        }
        return array_values(array_intersect($candidateIds, isset($result['hold']) ? $result['hold'] : array()));
    }

    /**
     * Nombre de cycles de garde à écrire : 1 pour une garde nouvelle, sinon le compteur déjà lu + 1 quand un des médias gardés l'était
     * déjà (le compteur ne retombe plus à 1 à chaque passage par la création ou le lot réutilisé).
     *
     * @param array $heldIds    Médias gardés ce cycle (gid)
     * @param array $provenance Résultat de decodeKnownModuleMediaIds() lu AVANT le cycle
     * @return int
     * @since 2.6.9
     */
    private function nextPendingCycles(array $heldIds, array $provenance)
    {
        if (!empty($provenance['pending_delete']) && count(array_intersect($heldIds, $provenance['pending_delete'])) > 0) {
            return max(0, (int) $provenance['pending_cycles']) + 1;
        }
        return 1;
    }

    /**
     * Candidats à la suppression encore liés à UNE variante du produit chez Shopify (lecture fraîche). Lecture impossible ou exception :
     * tous les candidats (on ne sait pas, donc on ne supprime rien).
     *
     * @param array  $candidateIds     Médias candidats (gid)
     * @param string $shopifyProductId Produit Shopify
     * @return string[]
     * @since 2.6.9
     */
    private function selectCandidatesLinkedToVariants(array $candidateIds, $shopifyProductId)
    {
        try {
            $variantMedia = $this->shopifyApi->getProductVariantsMedia($shopifyProductId);
        } catch (\Throwable $e) {
            $this->log("ImportProducts::selectCandidatesLinkedToVariants - produit Shopify " . $shopifyProductId . " : lecture des variantes en exception (" . $e->getMessage() . "), aucun média supprimé", LOG_WARNING);
            return array_values($candidateIds);
        }
        if ($variantMedia === null) {
            $this->log("ImportProducts::selectCandidatesLinkedToVariants - produit Shopify " . $shopifyProductId . " : état des variantes illisible, aucun média supprimé", LOG_WARNING);
            return array_values($candidateIds);
        }
        $linked = array();
        foreach ($variantMedia as $linkedMediaId) {
            if ($linkedMediaId !== null && $linkedMediaId !== '') {
                $linked[] = $this->toMediaGid($linkedMediaId);
            }
        }
        return array_values(array_intersect($candidateIds, $linked));
    }

    /**
     * Empile une modification de l'état de réconciliation (clés `media_fp`, `variants_linked_hash`, `variants_link_attempts` du JSON
     * de `shopify_media_ids`) de la ligne porteuse, écrite par persistVariantMediaState() APRÈS le commit/rollback du cycle. Des
     * demandes successives pour la même ligne se fusionnent (la dernière gagne).
     *
     * @param int    $carrierId        Id Dolibarr de la ligne porteuse
     * @param string $shopifyProductId Produit Shopify du lot (une ligne dont le mapping a changé entre-temps n'est pas écrite)
     * @param array  $set              [clé => valeur] à poser
     * @param array  $unset            Clés à retirer
     * @return void
     * @since 2.6.9
     */
    private function queueVariantMediaStatePatch($carrierId, $shopifyProductId, array $set, array $unset = array())
    {
        $carrierId = (int) $carrierId;
        if (!isset($this->variantMediaPendingState[$carrierId]) || $this->variantMediaPendingState[$carrierId]['shopifyProductId'] !== (string) $shopifyProductId) {
            $this->variantMediaPendingState[$carrierId] = array('shopifyProductId' => (string) $shopifyProductId, 'set' => array(), 'unset' => array());
        }
        $pending = &$this->variantMediaPendingState[$carrierId];
        foreach ($set as $key => $value) {
            $pending['set'][$key] = $value;
            $pending['unset'] = array_values(array_diff($pending['unset'], array($key)));
        }
        foreach ($unset as $key) {
            unset($pending['set'][$key]);
            if (!in_array($key, $pending['unset'], true)) {
                $pending['unset'][] = $key;
            }
        }
        unset($pending);
    }

    /**
     * Écrit l'état de réconciliation en attente, HORS de toute transaction (à appeler après commit() ou rollback() du cycle, dans
     * importProducts() ET importProductsManual()). Refuse de tourner si une transaction est encore ouverte. Jamais d'exception.
     *
     * @return void
     * @since 2.6.9
     */
    private function persistVariantMediaState()
    {
        if (empty($this->variantMediaPendingState)) {
            return;
        }
        if ($this->getDbTransactionDepth() > 0) {
            $this->log('ImportProducts::persistVariantMediaState - transaction encore ouverte (profondeur ' . $this->getDbTransactionDepth()
                . "), " . count($this->variantMediaPendingState) . " écriture(s) d'état des variantes non exécutée(s) (reprises au prochain cycle)", LOG_WARNING);
            return;
        }
        $queue = $this->variantMediaPendingState;
        $this->variantMediaPendingState = array();
        foreach ($queue as $carrierId => $patch) {
            try {
                $this->writeVariantMediaStatePatch((int) $carrierId, $patch);
            } catch (\Throwable $e) {
                $this->log('ImportProducts::persistVariantMediaState - erreur inattendue : ' . $e->getMessage(), LOG_WARNING);
            }
        }
    }

    /**
     * Écrit UNE modification d'état par FUSION : relit la valeur de la ligne juste avant l'écriture (le cron et l'API manuelle
     * peuvent tourner en parallèle), ne remplace que les clés concernées (les clés inconnues sont conservées), refuse d'écrire un
     * JSON de plus de KNOWN_MEDIA_IDS_MAX_JSON_BYTES octets, et ne touche pas une ligne dont le mapping Shopify a changé.
     *
     * @param int   $carrierId Id Dolibarr de la ligne porteuse
     * @param array $patch     ['shopifyProductId' => string, 'set' => array, 'unset' => array]
     * @return void
     * @since 2.6.9
     */
    private function writeVariantMediaStatePatch($carrierId, array $patch)
    {
        $result = SqlUtils::executeQuery($this->db, $this->buildImagesProductMappingSelectSql(), "reading media state before merge", false, [(int) $carrierId]);
        if (!$result) {
            return;
        }
        $row = $this->db->fetch_object($result);
        $this->db->free($result);
        if (!$row) {
            return;
        }
        if ((string) $row->shopifyProductId !== (string) $patch['shopifyProductId']) {
            $this->log("ImportProducts::writeVariantMediaStatePatch - mapping de la ligne #" . (int) $carrierId . " changé depuis le calcul (produit Shopify différent) : état non écrit", LOG_INFO);
            return;
        }
        $raw = !empty($row->shopify_media_ids) ? json_decode((string) $row->shopify_media_ids, true) : array();
        if (!is_array($raw)) {
            $raw = array();
        }
        if (!isset($raw['ids']) || !is_array($raw['ids'])) {
            $raw['ids'] = array();
        }
        if (!array_key_exists('hash', $raw)) {
            $raw['hash'] = null;
        }
        foreach ($patch['set'] as $key => $value) {
            $raw[$key] = $value;
        }
        foreach ($patch['unset'] as $key) {
            unset($raw[$key]);
        }
        if (isset($raw['media_fp']) && empty($raw['media_fp'])) {
            unset($raw['media_fp']);
        }
        $json = json_encode($raw);
        if ($json === false || strlen($json) > self::KNOWN_MEDIA_IDS_MAX_JSON_BYTES) {
            $this->log("ImportProducts::writeVariantMediaStatePatch - état de la ligne #" . (int) $carrierId . " trop volumineux (> "
                . self::KNOWN_MEDIA_IDS_MAX_JSON_BYTES . " octets) : écriture refusée (une troncature ferait oublier tout le lot)", LOG_WARNING);
            return;
        }
        SqlUtils::executeQuery($this->db, $this->buildKnownMediaIdsUpdateSql($carrierId, (int) $this->entity), "updating media state (merge)", false, [
            $json,
            (int) $carrierId,
            (int) $this->entity
        ]);
    }

    /**
     * Interrupteur INTERNE de la stratégie d'adoption des lots antérieurs à 2.6.9 (constante `DOLI2SHOP_IMAGE_ADOPTION_STRATEGY`, sans écran ni
     * clé de langue) : `adopt` (défaut, T0 M5 réussie par `originalSource`) ou `resend` (repli d'urgence : renvoi UNIQUE du produit). Toute autre
     * valeur retombe sur `adopt`. Surchargeable par un test.
     *
     * @return string 'adopt' ou 'resend'
     * @since 2.6.9
     */
    protected function getImageAdoptionStrategy()
    {
        return getDolGlobalString('DOLI2SHOP_IMAGE_ADOPTION_STRATEGY', 'adopt') === 'resend' ? 'resend' : 'adopt';
    }

    /**
     * Horloge (secondes) du budget de téléchargement d'adoption ; surchargeable par un test.
     *
     * @return float
     * @since 2.6.9
     */
    protected function adoptionClockNow()
    {
        return $this->nowForBudget();
    }

    /**
     * Classe qui télécharge ET hache un original (méthodes statiques fetchRemoteImageSha256Detailed()) ; surchargeable par un test pour
     * remplacer la couche réseau tout en gardant les gardes de ShopifyProductImporter. `ImportProducts` n'instancie PAS un importeur complet
     * (son constructeur crée ShopifyApi et lève si la configuration est vide) : les gardes sont statiques.
     *
     * @return string Nom de classe
     * @since 2.6.9
     */
    protected function adoptionFetcherClass()
    {
        return 'ShopifyProductImporter';
    }

    /**
     * Médias du lot à adopter : connus du module, hors anciens médias gardés pour suppression, sans empreinte, tant que l'adoption de ce
     * produit n'a pas échoué IMAGE_ADOPTION_MAX_ATTEMPTS cycles de suite, et hors ids à IMAGE_ADOPTION_MAX_ATTEMPTS échecs réels (`fp_fail`). Calcul LOCAL (aucune requête).
     *
     * @param array $provenance Résultat de decodeKnownModuleMediaIds()
     * @param array $knownIds   Médias connus du module (gid)
     * @return string[] gid à adopter
     * @since 2.6.9
     */
    private function adoptionCandidates(array $provenance, array $knownIds)
    {
        if (isset($provenance['adopt_attempts']) && (int) $provenance['adopt_attempts'] >= self::IMAGE_ADOPTION_MAX_ATTEMPTS) {
            return array();
        }
        $pending = isset($provenance['pending_delete']) ? $provenance['pending_delete'] : array();
        $fingerprinted = isset($provenance['media_fp']) ? array_keys($provenance['media_fp']) : array();
        $absent = isset($provenance['absent']) ? $provenance['absent'] : array();
        $failures = isset($provenance['fail']) ? $provenance['fail'] : array();
        $candidates = array();
        foreach ($knownIds as $knownId) {
            $gid = $this->toMediaGid($knownId);
            if (isset($failures[$gid]) && (int) $failures[$gid] >= self::IMAGE_ADOPTION_MAX_ATTEMPTS) {
                // Id à IMAGE_ADOPTION_MAX_ATTEMPTS échecs RÉELS : exclu, LUI SEUL (les autres médias du lot restent adoptables).
                continue;
            }
            if (!in_array($gid, $pending, true) && !in_array($gid, $fingerprinted, true) && !in_array($gid, $absent, true) && !in_array($gid, $candidates, true)) {
                $candidates[] = $gid;
            }
        }
        return $candidates;
    }

    /**
     * Hôte (SEUL) d'une URL, pour les journaux : jamais l'URL complète ni ses paramètres de requête (jeton de signature).
     *
     * @param string $url URL
     * @return string Hôte, ou '?'
     * @since 2.6.9
     */
    private function hostForLog($url)
    {
        $host = parse_url((string) $url, PHP_URL_HOST);
        return (is_string($host) && $host !== '') ? $host : '?';
    }

    /**
     * ADOPTION par contenu (story images-variantes-adoption-lots-anciens-par-contenu) : pour chaque média READY du lot sans empreinte, télécharge
     * l'ORIGINAL (`MediaImage.originalSource.url`, jamais `image.url` ni l'alt ni le nom de fichier), en calcule le SHA-256 EN FLUX et l'inscrit
     * dans `media_fp` (écriture différée après chaque adoption). Tous les médias READY sont empreintés, doublons compris (c'est ce qui permet à la
     * réconciliation de les départager par l'ordre Shopify). N'écrit rien chez Shopify : ni création, ni suppression, ni réordonnancement.
     * Bornes : fileSize > 20 Mio = rejet sans téléchargement, 20 Mio en cours de lecture, 20 s au total par fichier, budget 60 s par cycle
     * (reporté au-delà, sans tentative comptée), 3 cycles en échec réel au plus par produit. Journaux : hôte seul.
     *
     * @param object $dolParentProduct Produit parent (journaux)
     * @param string $shopifyProductId Produit Shopify
     * @param int    $carrierId        Ligne porteuse où l'état est LU, donc écrit
     * @param array  $provenance       Résultat de decodeKnownModuleMediaIds() ; `media_fp` et `adopt_attempts` y sont mis à jour
     * @param array  $knownIds         Médias connus du module (gid)
     * @return array{adopted:int,failed:int,deferred:int,chronic:bool,recheck:int,priority:int} deferred > 0 : adoption à poursuivre au cycle suivant ; recheck > 0 : ids à confirmer absents (2e lecture) ; priority : parmi les reportés, ids JAMAIS échoués (seuls ceux-là justifient une repriorisation du produit)
     * @since 2.6.9
     */
    private function adoptLotFingerprints($dolParentProduct, $shopifyProductId, $carrierId, array &$provenance, array $knownIds)
    {
        $out = array('adopted' => 0, 'failed' => 0, 'deferred' => 0, 'chronic' => false, 'recheck' => 0, 'priority' => 0);
        // Reports imputables au PRODUIT (média pas READY, panne de transport, lecture illisible) : seuls ceux-là font avancer le compteur de
        // reports chroniques ; un report pour budget épuisé est un tour de file, pas un défaut du produit.
        $productDeferral = false;
        $deferralsBefore = isset($provenance['adopt_deferrals']) ? (int) $provenance['adopt_deferrals'] : 0;
        $provenance['adopt_deferrals'] = $deferralsBefore;
        if (!isset($provenance['absent'])) {
            $provenance['absent'] = array();
        }
        if (!isset($provenance['absent_pending'])) {
            $provenance['absent_pending'] = array();
        }
        $out['chronic'] = $deferralsBefore > self::IMAGE_ADOPTION_MAX_DEFERRALS;
        $ref = isset($dolParentProduct->ref) ? $dolParentProduct->ref : '?';
        $logPrefix = "ImportProducts::adoptLotFingerprints - produit " . $ref . " (Shopify " . $shopifyProductId . ") : ";
        $candidates = $this->adoptionCandidates($provenance, $knownIds);
        if (empty($candidates)) {
            // Inatteignable par l'appelant (qui ne l'appelle qu'avec des candidats) ; le reset des reports vit dans les appelants.
            return $out;
        }
        $failures = isset($provenance['fail']) ? $provenance['fail'] : array();
        $failuresChanged = false;
        if ($this->adoptionBudgetRemainingSeconds() < 1) {
            $out['deferred'] = count($candidates);
            $out['priority'] = $this->countNeverFailed($candidates, $failures);
            $this->imagesFingerprintDeferredCount += $out['deferred'];
            $this->log($logPrefix . "budget de téléchargement du cycle épuisé (" . round($this->adoptionDownloadSecondsUsed, 1) . " s), "
                . $out['deferred'] . " média(s) reporté(s) au cycle suivant (aucune tentative comptée)", LOG_INFO);
            return $out;
        }
        try {
            $mediaList = $this->shopifyApi->getProductImagesChecked($shopifyProductId, true);
            if ($mediaList === null) {
                $out['deferred'] = count($candidates);
                $out['priority'] = $this->countNeverFailed($candidates, $failures);
                $this->imagesFingerprintDeferredCount += $out['deferred'];
                $this->log($logPrefix . "liste des médias illisible, aucune adoption (reporté, aucune tentative comptée)", LOG_WARNING);
                $this->noteAdoptionDeferrals($carrierId, $shopifyProductId, $provenance, $out, $logPrefix);
                return $out;
            }
            $fingerprints = $provenance['media_fp'];
            $seen = array();
            $stopDownloads = false;
            $absentChanged = false;
            // Ordre de traitement : ids JAMAIS échoués d'abord, puis par nombre d'échecs réels croissant (ordre Shopify à égalité) : des
            // médias qui échouent en boucle ne mangent plus le budget d'un média sain du même lot.
            $orderedMedia = array();
            foreach ($mediaList as $mediaIndex => $mediaNode) {
                $orderedMedia[] = array(isset($failures[(string) $mediaNode->id]) ? (int) $failures[(string) $mediaNode->id] : 0, $mediaIndex, $mediaNode);
            }
            usort($orderedMedia, function ($left, $right) {
                return $left[0] === $right[0] ? $left[1] - $right[1] : $left[0] - $right[0];
            });
            foreach ($orderedMedia as $orderedEntry) {
                $mediaNode = $orderedEntry[2];
                $mediaGid = (string) $mediaNode->id;
                $wasAbsent = in_array($mediaGid, $provenance['absent'], true);
                if (!in_array($mediaGid, $candidates, true) && !$wasAbsent) {
                    continue;
                }
                $seen[$mediaGid] = true;
                if ($wasAbsent || in_array($mediaGid, $provenance['absent_pending'], true)) {
                    // Réapparu dans une lecture COMPLÈTE : plus absent (ni suspect), redevient candidat à l'adoption.
                    $provenance['absent'] = array_values(array_diff($provenance['absent'], array($mediaGid)));
                    $provenance['absent_pending'] = array_values(array_diff($provenance['absent_pending'], array($mediaGid)));
                    $absentChanged = true;
                }
                if ($stopDownloads) {
                    $out['deferred']++;
                    $out['priority'] += $this->countNeverFailed(array($mediaGid), $failures);
                    continue;
                }
                $status = isset($mediaNode->status) ? (string) $mediaNode->status : '';
                if ($status === 'FAILED') {
                    $out['failed']++;
                    $this->noteMediaFailure($failures, $failuresChanged, $mediaGid);
                    $this->log($logPrefix . "média " . $mediaGid . " en échec chez Shopify (FAILED), non adopté", LOG_WARNING);
                    continue;
                }
                if ($status !== 'READY') {
                    $out['deferred']++;
                    $out['priority'] += $this->countNeverFailed(array($mediaGid), $failures);
                    $productDeferral = true;
                    continue;
                }
                $source = (isset($mediaNode->originalSource) && is_object($mediaNode->originalSource)) ? $mediaNode->originalSource : null;
                $sourceUrl = ($source !== null && isset($source->url) && is_string($source->url)) ? $source->url : '';
                if ($sourceUrl === '') {
                    // Jamais de repli sur `image.url` : c'est un rendu réencodé, son empreinte ne correspondrait jamais.
                    $out['failed']++;
                    $this->noteMediaFailure($failures, $failuresChanged, $mediaGid);
                    $this->log($logPrefix . "média " . $mediaGid . " sans originalSource.url, non adopté (image.url n'est jamais utilisée)", LOG_WARNING);
                    continue;
                }
                // `fileSize` <= 0 ou absent : taille annoncée inexploitable (Shopify ne la connaît pas) : AUCUN contrôle de taille (ni rejet,
                // ni comparaison aux octets lus) ; seule la borne de 20 Mio en cours de lecture protège alors.
                $fileSize = ($source !== null && isset($source->fileSize) && is_numeric($source->fileSize) && (float) $source->fileSize > 0) ? (float) $source->fileSize : null;
                if ($fileSize !== null && $fileSize > self::IMAGE_ADOPTION_MAX_BYTES) {
                    $out['failed']++;
                    $this->noteMediaFailure($failures, $failuresChanged, $mediaGid);
                    $this->log($logPrefix . "média " . $mediaGid . " : " . (int) $fileSize . " octets > " . self::IMAGE_ADOPTION_MAX_BYTES . ", rejeté sans téléchargement", LOG_WARNING);
                    continue;
                }
                // Échéance de CE fichier = min(20 s, budget restant) : aucun téléchargement ne peut faire dépasser le budget du cycle ;
                // en dessous d'une seconde de budget, on ne lance rien (reporté, tour de file).
                $budgetRemaining = $this->adoptionBudgetRemainingSeconds();
                if ($budgetRemaining < 1) {
                    $out['deferred']++;
                    $out['priority'] += $this->countNeverFailed(array($mediaGid), $failures);
                    $stopDownloads = true;
                    continue;
                }
                $fileDeadline = (int) min((float) self::IMAGE_ADOPTION_FILE_DEADLINE_SECONDS, floor($budgetRemaining));
                $startedAt = $this->adoptionClockNow();
                $outcome = $this->fetchOriginalMediaFingerprint($sourceUrl, $fileSize === null ? null : (int) $fileSize, $fileDeadline);
                $this->adoptionDownloadSecondsUsed += max(0.0, $this->adoptionClockNow() - $startedAt);
                if (!empty($outcome['hash'])) {
                    $fingerprints[$mediaGid] = (string) $outcome['hash'];
                    $out['adopted']++;
                    if (isset($failures[$mediaGid])) {
                        // Adopté : son compteur d'échecs réels disparaît (écrit avec les autres changements, après la boucle).
                        unset($failures[$mediaGid]);
                        $failuresChanged = true;
                    }
                    // Écrit APRÈS le commit/rollback du cycle (écriture différée) : l'empreinte survit à un rollback, jamais de re-téléchargement.
                    $this->queueVariantMediaStatePatch($carrierId, $shopifyProductId, array('media_fp' => $this->bareFingerprintMap($fingerprints)));
                    continue;
                }
                $reason = isset($outcome['reason']) ? (string) $outcome['reason'] : 'inconnue';
                if ($reason === 'timeout' && $fileDeadline < self::IMAGE_ADOPTION_FILE_DEADLINE_SECONDS) {
                    // L'échéance de ce fichier avait été RACCOURCIE par le budget du cycle : le fichier n'a pas eu ses 20 s entières, son
                    // timeout n'est donc pas un échec réel du fichier. Report (tour de file, aucune tentative comptée) ; un fichier sain
                    // de 6 s traité en fin de cycle ne doit jamais être abandonné faute de budget.
                    $out['deferred']++;
                    $out['priority'] += $this->countNeverFailed(array($mediaGid), $failures);
                    $stopDownloads = true;
                    $this->log($logPrefix . "média " . $mediaGid . " : échéance raccourcie à " . $fileDeadline . " s par le budget du cycle, reporté (aucune tentative comptée)", LOG_INFO);
                    continue;
                }
                if ($reason === 'transport') {
                    // Panne de transport : reportée sans tentative comptée, et on cesse d'insister ce cycle.
                    $out['deferred']++;
                    $out['priority'] += $this->countNeverFailed(array($mediaGid), $failures);
                    $productDeferral = true;
                    $stopDownloads = true;
                    $this->log($logPrefix . "média " . $mediaGid . " : panne de transport vers l'hôte " . $this->hostForLog($sourceUrl) . ", reporté (aucune tentative comptée)", LOG_WARNING);
                    continue;
                }
                $out['failed']++;
                // Échec RÉEL (ni transport ni échéance raccourcie) : mémorisé PAR ID, survit à un rollback (écriture différée plus bas).
                $this->noteMediaFailure($failures, $failuresChanged, $mediaGid);
                $this->log($logPrefix . "média " . $mediaGid . " non adopté (" . $reason . ", hôte " . (isset($outcome['host']) && $outcome['host'] !== null ? $outcome['host'] : $this->hostForLog($sourceUrl)) . ")", LOG_WARNING);
            }
            // Un id connu du module mais ABSENT chez Shopify (média supprimé par le client) n'est pas un échec d'adoption, mais il n'est écarté
            // (`fp_absent`) qu'après DEUX lectures complètes concordantes, de cycles distincts : la première le met en `fp_absent_pending`
            // (report, aucune tentative comptée, reprise au cycle suivant), la seconde le confirme. Une lecture qui le revoit l'efface des
            // deux listes. Un seul WARNING, à la confirmation.
            $confirmedAbsent = array();
            $suspectAbsent = array();
            foreach ($candidates as $candidateGid) {
                if (isset($seen[$candidateGid])) {
                    continue;
                }
                if (in_array($candidateGid, $provenance['absent_pending'], true)) {
                    $confirmedAbsent[] = $candidateGid;
                } else {
                    $suspectAbsent[] = $candidateGid;
                }
            }
            if (!empty($confirmedAbsent)) {
                $provenance['absent'] = array_values(array_unique(array_merge($provenance['absent'], $confirmedAbsent)));
                $provenance['absent_pending'] = array_values(array_diff($provenance['absent_pending'], $confirmedAbsent));
                $absentChanged = true;
                $this->log($logPrefix . count($confirmedAbsent) . " média(s) connu(s) du module mais absent(s) chez Shopify sur deux lectures complètes (" . implode(', ', $confirmedAbsent) . "), écarté(s) de l'adoption (aucun échec compté)", LOG_WARNING);
            }
            if (!empty($suspectAbsent)) {
                $provenance['absent_pending'] = array_values(array_unique(array_merge($provenance['absent_pending'], $suspectAbsent)));
                $absentChanged = true;
                // Revérifié au prochain cycle par une reprise prioritaire (`recheck`) : ni report ni tentative comptés, et la réconciliation
                // n'est pas bloquée (un média absent chez Shopify ne peut pas être le média voulu).
                $out['recheck'] = count($suspectAbsent);
                $this->log($logPrefix . count($suspectAbsent) . " média(s) absent(s) chez Shopify à la 1re lecture (" . implode(', ', $suspectAbsent) . "), à confirmer par une 2e lecture au cycle suivant", LOG_INFO);
            }
            if ($absentChanged) {
                $this->queueAbsentState($carrierId, $shopifyProductId, $provenance);
            }
            $provenance['media_fp'] = $fingerprints;
        } catch (\Throwable $e) {
            // Exception réseau / GraphQL : le reste est reporté, aucune tentative comptée.
            $remaining = max(1, count($candidates) - $out['adopted'] - $out['failed'] - $out['deferred']);
            $out['deferred'] += $remaining;
            $out['priority'] += $remaining; // inconnu : prudence, le produit reste prioritaire
            $productDeferral = true;
            $this->log($logPrefix . "erreur pendant l'adoption (" . $e->getMessage() . ") : reste reporté au cycle suivant (aucune tentative comptée)", LOG_WARNING);
        }

        if ($failuresChanged) {
            $provenance['fail'] = $failures;
            $failureState = array();
            foreach ($failures as $failedGid => $failedCount) {
                $failureState[$this->toMediaIdBare($failedGid)] = (int) $failedCount;
            }
            if (empty($failureState)) {
                $this->queueVariantMediaStatePatch($carrierId, $shopifyProductId, array(), array('fp_fail'));
            } else {
                $this->queueVariantMediaStatePatch($carrierId, $shopifyProductId, array('fp_fail' => $failureState));
            }
        }
        $this->imagesFingerprintAdoptedCount += $out['adopted'];
        $this->imagesFingerprintFailedCount += $out['failed'];
        $this->imagesFingerprintDeferredCount += $out['deferred'];
        // Une tentative n'est comptée que si le cycle n'a AUCUN report et au moins un échec RÉEL : un cycle qui reporte (budget, média pas
        // READY, panne passagère) ne dit pas que les échecs réels se répéteraient ; il est rejoué tel quel.
        if ($out['deferred'] === 0 && $out['failed'] > 0) {
            $provenance['adopt_attempts'] = (int) $provenance['adopt_attempts'] + 1;
            $this->queueVariantMediaStatePatch($carrierId, $shopifyProductId, array('fp_adopt_attempts' => $provenance['adopt_attempts']));
        } elseif ($out['deferred'] === 0 && (int) $provenance['adopt_attempts'] > 0) {
            $provenance['adopt_attempts'] = 0;
            $this->queueVariantMediaStatePatch($carrierId, $shopifyProductId, array(), array('fp_adopt_attempts'));
        }
        if ($productDeferral) {
            $this->noteAdoptionDeferrals($carrierId, $shopifyProductId, $provenance, $out, $logPrefix);
        } elseif (($out['adopted'] > 0 || $out['deferred'] === 0) && $deferralsBefore > 0) {
            $provenance['adopt_deferrals'] = 0;
            $out['chronic'] = false;
            $this->queueVariantMediaStatePatch($carrierId, $shopifyProductId, array(), array('fp_adopt_deferrals'));
        }
        $this->log($logPrefix . "adoption : " . $out['adopted'] . " empreinte(s) adoptée(s), " . $out['failed'] . " échec(s), " . $out['deferred'] . " reporté(s)", LOG_INFO);
        return $out;
    }

    /**
     * Parmi des médias, ceux qui n'ont JAMAIS échoué (aucune entrée `fp_fail`).
     *
     * @param string[] $gids     Médias
     * @param array    $failures [gid => échecs réels]
     * @return int
     * @since 2.6.9
     */
    private function countNeverFailed(array $gids, array $failures)
    {
        $count = 0;
        foreach ($gids as $gid) {
            if (empty($failures[$gid])) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Compte un échec RÉEL d'adoption pour un média (jamais appelé pour un report : transport, budget, pas READY).
     *
     * @param array  $failures        [gid => échecs réels] (modifié)
     * @param bool   $failuresChanged Mis à true
     * @param string $mediaGid        Média
     * @return void
     * @since 2.6.9
     */
    private function noteMediaFailure(array &$failures, &$failuresChanged, $mediaGid)
    {
        $failures[$mediaGid] = (isset($failures[$mediaGid]) ? (int) $failures[$mediaGid] : 0) + 1;
        $failuresChanged = true;
        if ($failures[$mediaGid] === self::IMAGE_ADOPTION_MAX_ATTEMPTS) {
            // Un seul WARNING, au moment précis de l'exclusion (le compteur ne dépasse jamais le plafond : l'id n'est plus candidat). Id seul,
            // jamais d'URL. Réévaluation après rétablissement : story 2.7.0 images-adoption-id-exclu-reevaluation.
            $this->log("ImportProducts::noteMediaFailure - média " . $mediaGid . " : " . self::IMAGE_ADOPTION_MAX_ATTEMPTS
                . " échecs réels d'adoption, exclu de l'adoption (reste lié, jamais détaché ; « Forcer le renvoi complet » le réévalue)", LOG_WARNING);
        }
    }

    /**
     * Écrit (écriture différée) les listes `fp_absent` et `fp_absent_pending` ; une liste vide retire sa clé.
     *
     * @param int    $carrierId        Ligne porteuse
     * @param string $shopifyProductId Produit Shopify
     * @param array  $provenance       État décodé
     * @return void
     * @since 2.6.9
     */
    private function queueAbsentState($carrierId, $shopifyProductId, array $provenance)
    {
        $set = array();
        $unset = array();
        foreach (array('fp_absent' => 'absent', 'fp_absent_pending' => 'absent_pending') as $stateKey => $provenanceKey) {
            $bare = array();
            foreach ((isset($provenance[$provenanceKey]) ? $provenance[$provenanceKey] : array()) as $gid) {
                $bare[] = $this->toMediaIdBare($gid);
            }
            if (empty($bare)) {
                $unset[] = $stateKey;
            } else {
                $set[$stateKey] = $bare;
            }
        }
        $this->queueVariantMediaStatePatch($carrierId, $shopifyProductId, $set, $unset);
    }

    /**
     * Remet à zéro `fp_adopt_deferrals` quand plus aucun média n'est à adopter (adoption complète) : un report purement budgétaire ultérieur
     * ne doit pas trouver un produit déjà marqué chronique. Sans effet (aucune écriture) si le compteur est déjà à zéro.
     *
     * @param int    $carrierId        Ligne porteuse
     * @param string $shopifyProductId Produit Shopify
     * @param array  $provenance       État décodé (`adopt_deferrals` mis à jour)
     * @return void
     * @since 2.6.9
     */
    private function resetAdoptionDeferrals($carrierId, $shopifyProductId, array &$provenance)
    {
        if (isset($provenance['adopt_deferrals']) && (int) $provenance['adopt_deferrals'] > 0) {
            $provenance['adopt_deferrals'] = 0;
            $this->queueVariantMediaStatePatch($carrierId, $shopifyProductId, array(), array('fp_adopt_deferrals'));
        }
    }

    /**
     * Secondes de téléchargement restantes sur le budget du cycle (IMAGE_ADOPTION_CYCLE_BUDGET_SECONDS).
     *
     * @return float
     * @since 2.6.9
     */
    private function adoptionBudgetRemainingSeconds()
    {
        return max(0.0, (float) self::IMAGE_ADOPTION_CYCLE_BUDGET_SECONDS - $this->adoptionDownloadSecondsUsed);
    }

    /**
     * Compteur de reports CONSÉCUTIFS de l'adoption (`fp_adopt_deferrals`), pour qu'un produit en report chronique (média PROCESSING durable,
     * panne de transport permanente) ne soit pas repriorisé indéfiniment au détriment des autres lots : au-delà de IMAGE_ADOPTION_MAX_DEFERRALS
     * cycles, `$out['chronic']` passe à true (l'appelant ne repose plus la priorité), UN SEUL WARNING est journalisé, et l'adoption reste tentée
     * au rythme normal (jamais abandonnée pour cause de report). Une adoption réussie remet le compteur à zéro. Le compteur plafonne à
     * MAX + 1 : plus aucune écriture une fois chronique.
     *
     * @param int    $carrierId        Ligne porteuse
     * @param string $shopifyProductId Produit Shopify
     * @param array  $provenance       État décodé (`adopt_deferrals` mis à jour)
     * @param array  $out              Résultat de l'adoption (`chronic` mis à jour)
     * @param string $logPrefix        Préfixe de journal
     * @return void
     * @since 2.6.9
     */
    private function noteAdoptionDeferrals($carrierId, $shopifyProductId, array &$provenance, array &$out, $logPrefix)
    {
        $before = isset($provenance['adopt_deferrals']) ? (int) $provenance['adopt_deferrals'] : 0;
        if (!empty($out['adopted'])) {
            if ($before > 0) {
                $provenance['adopt_deferrals'] = 0;
                $this->queueVariantMediaStatePatch($carrierId, $shopifyProductId, array(), array('fp_adopt_deferrals'));
            }
            $out['chronic'] = false;
            return;
        }
        $after = min($before + 1, self::IMAGE_ADOPTION_MAX_DEFERRALS + 1);
        if ($after !== $before) {
            $provenance['adopt_deferrals'] = $after;
            $this->queueVariantMediaStatePatch($carrierId, $shopifyProductId, array('fp_adopt_deferrals' => $after));
            if ($after === self::IMAGE_ADOPTION_MAX_DEFERRALS + 1) {
                $this->log($logPrefix . "adoption reportée depuis plus de " . self::IMAGE_ADOPTION_MAX_DEFERRALS . " cycles consécutifs (média non READY ou panne de transport durable) : "
                    . "plus de priorité au cycle suivant, l'adoption reste tentée à son tour normal", LOG_WARNING);
            }
        }
        $out['chronic'] = $after > self::IMAGE_ADOPTION_MAX_DEFERRALS;
    }

    /**
     * Carte d'empreintes au format écrit dans le JSON : identifiants NUS (sans préfixe gid).
     *
     * @param array $fingerprints [gid => empreinte]
     * @return array<string,string> [id nu => empreinte]
     * @since 2.6.9
     */
    private function bareFingerprintMap(array $fingerprints)
    {
        $bare = array();
        foreach ($fingerprints as $mediaKey => $fingerprint) {
            $bare[$this->toMediaIdBare($mediaKey)] = $fingerprint;
        }
        return $bare;
    }

    /**
     * Télécharge l'original d'un média et en rend l'empreinte (couche réseau : classe statique d'adoptionFetcherClass()).
     *
     * @param string   $url             `originalSource.url`
     * @param int|null $expectedBytes   `originalSource.fileSize` quand il est connu (écart avec les octets lus = rejet)
     * @param int|null $deadlineSeconds Échéance TOTALE de ce fichier (défaut IMAGE_ADOPTION_FILE_DEADLINE_SECONDS)
     * @return array{hash:?string,reason:?string,host:?string}
     * @since 2.6.9
     */
    protected function fetchOriginalMediaFingerprint($url, $expectedBytes = null, $deadlineSeconds = null)
    {
        $fetcher = $this->adoptionFetcherClass();
        $deadline = ($deadlineSeconds === null) ? self::IMAGE_ADOPTION_FILE_DEADLINE_SECONDS : max(1, (int) $deadlineSeconds);
        return $fetcher::fetchRemoteImageSha256Detailed((string) $url, self::IMAGE_ADOPTION_MAX_BYTES, $deadline, $expectedBytes === null ? null : (int) $expectedBytes);
    }

    /**
     * Repli `resend` (IMAGE_ADOPTION_STRATEGY) : ce produit doit-il être renvoyé UNE fois (création avant suppression par le flux existant) ?
     * Oui si le lot est connu (identifiants), si une empreinte voulue (première image Dolibarr d'une variante) n'est portée par AUCUN média
     * mémorisé, si le produit n'a pas déjà été renvoyé (`resend_done`) et dans la limite de IMAGE_RESEND_MAX_PRODUCTS_PER_CYCLE par cycle
     * (au-delà : report avec priorité au cycle suivant). Ne consomme PAS de créneau : l'appelant le fait quand le renvoi est réellement tenté.
     *
     * @param object $dolParentProduct          Produit parent
     * @param array  $provenance                Résultat de decodeKnownModuleMediaIds()
     * @param array  $desired                   Association voulue (buildDesiredVariantFingerprints())
     * @param int    $priorityRequeueProductId  Ligne PARENT pour la priorité du cycle suivant
     * @return bool
     * @since 2.6.9
     */
    private function shouldResendLot($dolParentProduct, array $provenance, array $desired, $priorityRequeueProductId)
    {
        if ($this->getImageAdoptionStrategy() !== 'resend') {
            return false;
        }
        if (!empty($provenance['resend_done']) || empty($provenance['ids']) || empty($desired)) {
            return false;
        }
        // Plafond de renvois TENTÉS (échec total ou partiel compris) et jamais de renvoi tant que les médias d'un renvoi PARTIEL existent :
        // sinon une image refusée durablement ferait empiler N-1 médias à chaque cycle. Le WARNING unique est émis au moment où le plafond
        // est atteint ou la création partielle constatée (syncProductAllImages()), pas ici (appelé à chaque cycle).
        if ((isset($provenance['resend_attempts']) && (int) $provenance['resend_attempts'] >= self::IMAGE_RESEND_MAX_ATTEMPTS) || !empty($provenance['resend_partial'])) {
            return false;
        }
        $knownFingerprints = array_values($provenance['media_fp']);
        $incomplete = false;
        foreach ($desired as $desiredEntry) {
            $fingerprint = isset($desiredEntry['fp']) ? $desiredEntry['fp'] : null;
            if ($fingerprint !== null && !in_array($fingerprint, $knownFingerprints, true)) {
                $incomplete = true;
                break;
            }
        }
        if (!$incomplete) {
            return false;
        }
        if ($this->imageResendProductsThisCycle >= self::IMAGE_RESEND_MAX_PRODUCTS_PER_CYCLE) {
            $this->setImagePriorityRequeue($priorityRequeueProductId, (int) $this->entity, true);
            $this->log("ImportProducts::shouldResendLot - produit " . $dolParentProduct->ref . " : plafond de " . self::IMAGE_RESEND_MAX_PRODUCTS_PER_CYCLE
                . " renvois par cycle atteint, reporté au cycle suivant", LOG_INFO);
            return false;
        }
        // Le créneau (IMAGE_RESEND_MAX_PRODUCTS_PER_CYCLE) n'est PAS consommé ici : seulement quand le renvoi est réellement tenté
        // (syncProductAllImages(), après le garde du budget de polling).
        return true;
    }

    /**
     * Réconciliation des variantes d'un lot EXISTANT, pour les chemins « images inchangées » (a) et « lot réutilisé » (b) de
     * syncProductAllImages() : calcule l'association voulue puis délègue à runVariantMediaReconciliation(). Sans `media_fp`
     * (lot antérieur à 2.6.9) : RIEN (ni requête ni marqueur) — l'adoption par contenu relève de la story (b). Jamais d'exception.
     *
     * @param object $dolParentProduct          Produit parent
     * @param array  $dolVariants               Déclinaisons (triées)
     * @param string $shopifyProductId          Produit Shopify
     * @param int    $carrierId                 Ligne porteuse de `shopify_media_ids`
     * @param int    $priorityRequeueProductId  Ligne PARENT pour la priorité du cycle suivant
     * @param array  $provenance                Résultat de decodeKnownModuleMediaIds()
     * @param array  $knownIds                  Médias connus du module (gid)
     * @param array  $allImages                 Images collectées
     * @param array  $indexHashes               Empreintes par index d'image lue
     * @param array  $allVariantShopifyIds      [id Dolibarr => id variante Shopify]
     * @param array  $replaceableIds            Médias que l'appelant va supprimer (chemin « lot réutilisé ») : remplaçables même sur une héritière
     * @return array|null Résultat de la réconciliation, null si rien n'a été fait (aucun média ne doit alors être supprimé sans relire les variantes) ; en cas d'exception, un résultat `holdAll`
     * @since 2.6.9
     */
    private function reconcileExistingLotVariantMedia($dolParentProduct, array $dolVariants, $shopifyProductId, $carrierId, $priorityRequeueProductId, array $provenance, array $knownIds, array $allImages, array $indexHashes, array $allVariantShopifyIds, array $replaceableIds = array())
    {
        try {
            $desired = $this->buildDesiredVariantFingerprints($allImages, $indexHashes, $dolParentProduct, $dolVariants, $allVariantShopifyIds);
            // 2.6.9 (story b) : lot antérieur à 2.6.9 (ou état perdu) : ADOPTION par contenu AVANT la réconciliation. Rien à adopter sans
            // association voulue ; interrupteur `resend` : aucun téléchargement (le renvoi est décidé par shouldResendLot()).
            $adoptionIncomplete = false;
            if (!empty($desired) && $this->getImageAdoptionStrategy() !== 'resend' && empty($this->adoptionCandidates($provenance, $knownIds))) {
                // Adoption complète : un éventuel compteur de reports périmé est remis à zéro (jamais de produit « chronique » sans report en cours).
                $this->resetAdoptionDeferrals($carrierId, $shopifyProductId, $provenance);
            }
            if (!empty($desired) && $this->getImageAdoptionStrategy() !== 'resend' && !empty($this->adoptionCandidates($provenance, $knownIds))) {
                $adoption = $this->adoptLotFingerprints($dolParentProduct, $shopifyProductId, $carrierId, $provenance, $knownIds);
                if ($adoption['deferred'] > 0) {
                    // Adoption partielle (budget, média pas READY, panne réseau) : suite au cycle suivant, sans réconcilier sur une empreinte partielle.
                    $adoptionIncomplete = true;
                    // Repriorisé seulement si un id JAMAIS échoué attend encore : un produit dont les seuls candidats restants sont déjà en
                    // échec ne doit pas affamer les autres lots.
                    if (empty($adoption['chronic']) && $adoption['priority'] > 0) {
                        $this->setImagePriorityRequeue($priorityRequeueProductId, (int) $this->entity, true);
                    }
                } elseif (!empty($adoption['recheck'])) {
                    // Id absent à la 1re lecture : 2e lecture (confirmation) au cycle suivant, sans bloquer la réconciliation de ce cycle.
                    $this->setImagePriorityRequeue($priorityRequeueProductId, (int) $this->entity, true);
                }
            }
            if (empty($provenance['media_fp']) || $adoptionIncomplete) {
                if (empty($provenance['media_fp'])) {
                    $this->warnLotWithoutFingerprints($dolParentProduct, $provenance, $allImages);
                }
                // Aucune réconciliation possible, mais les anciens médias gardés ne sont supprimés que s'ils ne sont liés à aucune variante.
                if (!empty($provenance['pending_delete'])) {
                    $pendingCandidates = array_values(array_intersect($provenance['pending_delete'], $knownIds));
                    $this->deletePendingStaleMedia($dolParentProduct, $shopifyProductId, $carrierId, $provenance, $knownIds, $this->selectHeldMediaIds($pendingCandidates, null, $shopifyProductId));
                }
                return null;
            }
            // Les anciens médias gardés par une création précédente sont REMPLAÇABLES (même pour une variante héritière qui y est encore liée) :
            // sinon l'héritière « conservée » sur un média gardé le verrait supprimé sous elle.
            $replaceableWithPending = array_values(array_unique(array_merge($replaceableIds, $provenance['pending_delete'])));
            $result = $this->runVariantMediaReconciliation(
                $dolParentProduct,
                $shopifyProductId,
                $carrierId,
                $provenance['media_fp'],
                $desired,
                $provenance['linked_hash'],
                $provenance['attempts'],
                $knownIds,
                $replaceableWithPending,
                false,
                false
            );
            if ($result !== null && $result['deferred'] > 0) {
                $this->setImagePriorityRequeue($priorityRequeueProductId, (int) $this->entity, true);
            }
            // Anciens médias gardés par une création précédente : supprimés seulement s'ils ne sont liés à AUCUNE variante après la
            // réconciliation (hors `hold`) ; résultat null (marqueur égal, plafond de tentatives, rien de voulu) : variantes relues.
            if (!empty($provenance['pending_delete'])) {
                $pendingCandidates = array_values(array_intersect($provenance['pending_delete'], $knownIds));
                $heldPending = $this->selectHeldMediaIds($pendingCandidates, $result, $shopifyProductId);
                $this->deletePendingStaleMedia($dolParentProduct, $shopifyProductId, $carrierId, $provenance, $knownIds, $heldPending);
            }
            return $result;
        } catch (\Throwable $e) {
            $this->log("ImportProducts::reconcileExistingLotVariantMedia - produit " . $dolParentProduct->ref . " : " . $e->getMessage() . " (aucun média supprimé)", LOG_WARNING);
            // Une exception n'est pas « rien à garder » : l'appelant ne supprime AUCUN média remplaçable.
            return array('failed' => 0, 'deferred' => 1, 'done' => false, 'linked' => 0, 'detached' => 0, 'hold' => array(), 'holdAll' => true);
        }
    }

    /**
     * Lot connu (identifiants) mais sans `media_fp` : aucune réconciliation possible par la story (a). Silencieux jusqu'ici ; journalise
     * désormais un LOG_WARNING « lot sans media_fp » (borné à VARIANT_MEDIA_NO_FP_WARNINGS_PER_CYCLE par cycle : tous les lots antérieurs
     * à 2.6.9 sont dans ce cas, l'adoption par contenu relève de la story (b)). Couvre aussi un lot tout juste créé dont l'état a été perdu
     * par un cycle interrompu (timeout, erreur fatale) avant son écriture de fin de cycle.
     *
     * @param object $dolParentProduct Produit parent
     * @param array  $provenance       Résultat de decodeKnownModuleMediaIds()
     * @param array  $allImages        Images collectées
     * @return void
     * @since 2.6.9
     */
    private function warnLotWithoutFingerprints($dolParentProduct, array $provenance, array $allImages)
    {
        if (empty($provenance['ids']) || $this->variantMediaNoFingerprintWarnings >= self::VARIANT_MEDIA_NO_FP_WARNINGS_PER_CYCLE) {
            return;
        }
        $hasVariantImage = false;
        foreach ($allImages as $imageInfo) {
            if (isset($imageInfo['type']) && $imageInfo['type'] === 'variant' && !empty($imageInfo['variantId'])) {
                $hasVariantImage = true;
                break;
            }
        }
        if (!$hasVariantImage) {
            return;
        }
        $this->variantMediaNoFingerprintWarnings++;
        $this->log("ImportProducts::reconcileExistingLotVariantMedia - produit " . $dolParentProduct->ref . " : lot sans media_fp (" . count($provenance['ids'])
            . " média(s) connu(s), aucune empreinte) : association variante - média non vérifiée (lot antérieur à 2.6.9, ou état d'un cycle interrompu perdu avant son écriture) ;"
            . " reprise par l'adoption par contenu (story images-variantes-adoption-lots-anciens-par-contenu)", LOG_WARNING);
    }

    /**
     * Supprime les anciens médias gardés (`media_pending_delete`) qui ne sont plus liés à AUCUNE variante ($heldIds = ceux qui le sont
     * encore, ils restent gardés), puis met à jour l'état (identifiants connus, médias gardés, nombre de cycles de garde) par l'écriture
     * différée. Seuls les identifiants aussi présents dans les identifiants connus du module (`ids`) sont supprimés : jamais un média
     * qui n'est pas au module. Un média gardé ABSENT chez Shopify (supprimé à la main) est retiré de l'état sans appel de suppression.
     * Au-delà de VARIANT_MEDIA_PENDING_MAX_CYCLES cycles de garde, le cas devient visible (LOG_WARNING borné, compteur de suppression
     * en échec du cycle) sans jamais supprimer un média lié à une variante.
     *
     * @param object $dolParentProduct Produit parent
     * @param string $shopifyProductId Produit Shopify
     * @param int    $carrierId        Ligne où l'état est lu et écrit
     * @param array  $provenance       Résultat de decodeKnownModuleMediaIds()
     * @param array  $knownIds         Identifiants connus du module (gid)
     * @param array  $heldIds          Médias à garder (encore liés à une variante, ou `holdAll`)
     * @return void
     * @since 2.6.9
     */
    private function deletePendingStaleMedia($dolParentProduct, $shopifyProductId, $carrierId, array $provenance, array $knownIds, array $heldIds = array())
    {
        $pendingOwned = array_values(array_intersect($provenance['pending_delete'], $knownIds)); // jamais un média hors module
        $toDelete = array_values(array_diff($pendingOwned, $heldIds));
        $absentIds = array();
        if (!empty($toDelete)) {
            try {
                $presentList = $this->shopifyApi->getProductImagesChecked($shopifyProductId);
            } catch (\Throwable $e) {
                $presentList = null;
            }
            if ($presentList !== null) {
                $presentIds = array();
                foreach ($presentList as $presentNode) {
                    $presentIds[] = (string) $presentNode->id;
                }
                // « Inexistant » = suppression réussie (productDeleteMedia ne rend alors aucun id supprimé : MEDIA_DOES_NOT_EXIST) :
                // sans cela, un média supprimé à la main serait re-supprimé, en échec, à CHAQUE cycle.
                $absentIds = array_values(array_diff($toDelete, $presentIds));
                $toDelete = array_values(array_intersect($toDelete, $presentIds));
            }
        }
        $deletion = $this->deleteSpecificProductMedia($toDelete, $shopifyProductId);
        $deletedIds = array_values(array_merge($deletion['deletedIds'], $absentIds));
        if (!$deletion['success']) {
            $this->imagesDeleteFailedCount++;
            if (count($this->imagesDeleteFailedRefs) < 20) {
                $this->imagesDeleteFailedRefs[] = (string) $dolParentProduct->ref;
            }
            $this->log("ImportProducts::deletePendingStaleMedia - produit " . $dolParentProduct->ref . " : suppression incomplète des anciens médias gardés, reprise au prochain cycle", LOG_WARNING);
        }
        $remainingPending = array_values(array_diff($pendingOwned, $deletedIds));
        $remainingKnown = array_values(array_diff($knownIds, $deletedIds));
        sort($remainingKnown);
        $pendingCycles = empty($remainingPending) ? 0 : ((int) $provenance['pending_cycles'] + 1);
        if (!empty($remainingPending) && $pendingCycles >= self::VARIANT_MEDIA_PENDING_MAX_CYCLES && $pendingCycles % self::VARIANT_MEDIA_PENDING_MAX_CYCLES === 0) {
            // Gardés depuis trop longtemps : jamais de suppression aveugle (une variante y est liée, durablement ou non, ou son état est illisible),
            // mais plus de silence. LOG_WARNING seul, tous les 20 cycles et borné par cycle : une garde légitime (lien durable voulu par le
            // marchand, plafond, THROTTLED) n'est pas un échec de suppression ; `imagesDeleteFailedCount` (alerte [ERROR] du cron) n'est pas touché.
            if ($this->variantMediaPendingWarnings < self::VARIANT_MEDIA_PENDING_WARNINGS_PER_CYCLE) {
                $this->variantMediaPendingWarnings++;
                $this->log("ImportProducts::deletePendingStaleMedia - produit " . $dolParentProduct->ref . " : " . count($remainingPending) . " ancien(s) média(s) gardé(s) depuis "
                    . $pendingCycles . " cycles (encore liés à une variante, ou état des variantes illisible) : aucune suppression aveugle ; si ce lien est voulu, rien à faire, sinon « Forcer le renvoi complet »", LOG_WARNING);
            }
        }
        $this->queueVariantMediaStatePatch(
            $carrierId,
            $shopifyProductId,
            array('ids' => $remainingKnown) + (empty($remainingPending) ? array() : array(
                'media_pending_delete' => array_map(array($this, 'toMediaIdBare'), $remainingPending),
                'media_pending_cycles' => $pendingCycles,
            )),
            empty($remainingPending) ? array('media_pending_delete', 'media_pending_cycles') : array()
        );
        $this->log("ImportProducts::deletePendingStaleMedia - produit " . $dolParentProduct->ref . " : " . count($deletedIds)
            . " ancien(s) média(s) gardé(s) supprimé(s) ou déjà absent(s), " . count($remainingPending) . " encore gardé(s)", LOG_INFO);
    }

    /**
     * Réconcilie les variantes d'un lot EXISTANT (chemins « images inchangées » et « lot réutilisé », et création) : décide s'il
     * faut agir (marqueur, plafond de tentatives), appelle reconcileVariantMedia(), compte, journalise et EMPILE l'état résultant
     * (marqueur si tout est fait, compteur de tentatives si échec). Aucune écriture ici.
     *
     * @param object $dolParentProduct   Produit parent
     * @param string $shopifyProductId   Produit Shopify
     * @param int    $carrierId          Ligne porteuse de `shopify_media_ids`
     * @param array  $mediaFp            [gid => empreinte] du lot (vide : rien à faire, relève de la story b)
     * @param array  $desired            Association voulue (buildDesiredVariantFingerprints())
     * @param string|null $linkedHash    Marqueur lu (null : absent ou volontairement ignoré)
     * @param array|null  $attempts      Compteur lu ['h' => hash voulu, 'n' => tentatives] (null : absent)
     * @param array  $knownIds           Médias connus du module (gid)
     * @param array  $replaceableIds     Médias remplaçables (création, avant l'étape 9)
     * @param bool   $isCreation         Appel de la création : jamais court-circuité par le marqueur ni le compteur
     * @param bool   $missingMediaIsDeferred Voir reconcileVariantMedia()
     * @return array|null Résultat de reconcileVariantMedia() ; null si rien n'a été fait (aucune requête)
     * @since 2.6.9
     */
    private function runVariantMediaReconciliation($dolParentProduct, $shopifyProductId, $carrierId, array $mediaFp, array $desired, $linkedHash, $attempts, array $knownIds, array $replaceableIds, $isCreation, $missingMediaIsDeferred)
    {
        if (empty($mediaFp) || empty($desired)) {
            return null;
        }
        $associationHash = $this->computeAssociationHash($desired);
        $previousAttempts = 0;
        if (is_array($attempts) && isset($attempts['h']) && $attempts['h'] === $associationHash && isset($attempts['n'])) {
            $previousAttempts = (int) $attempts['n'];
        }
        if (!$isCreation) {
            if ($linkedHash !== null && $linkedHash === $associationHash) {
                return null; // marqueur = association voulue : 0 requête, 0 mutation
            }
            if ($previousAttempts >= self::VARIANT_MEDIA_MAX_ATTEMPTS) {
                $this->log("ImportProducts::runVariantMediaReconciliation - produit " . $dolParentProduct->ref . " : " . $previousAttempts
                    . " tentatives en échec pour cette association, plus de requête jusqu'au changement de l'association voulue (ou « Forcer le renvoi complet »)", LOG_INFO);
                return null;
            }
        } else {
            $previousAttempts = 0;
        }

        $result = $this->reconcileVariantMedia($shopifyProductId, $dolParentProduct, $desired, $mediaFp, array(), $knownIds, true, $replaceableIds, $missingMediaIsDeferred);

        if ($result['done']) {
            $this->queueVariantMediaStatePatch($carrierId, $shopifyProductId, array('variants_linked_hash' => $associationHash), array('variants_link_attempts'));
        } elseif ($result['failed'] > 0) {
            $newAttempts = $previousAttempts + 1;
            $this->queueVariantMediaStatePatch(
                $carrierId,
                $shopifyProductId,
                array('variants_link_attempts' => array('h' => $associationHash, 'n' => $newAttempts)),
                array('variants_linked_hash')
            );
            $this->imagesVariantLinkFailedCount++;
            if (count($this->imagesVariantLinkFailedRefs) < 20) {
                $this->imagesVariantLinkFailedRefs[] = (string) $dolParentProduct->ref;
            }
            if ($newAttempts >= self::VARIANT_MEDIA_MAX_ATTEMPTS) {
                $this->log("ImportProducts::runVariantMediaReconciliation - produit " . $dolParentProduct->ref . " : association variante - média en échec pour la "
                    . $newAttempts . "e fois : abandon des tentatives jusqu'au changement de l'association voulue (ou « Forcer le renvoi complet »)", LOG_ERR);
            }
        }
        return $result;
    }

    /**
     * Marque (ou démarque) un produit comme prioritaire pour le PROCHAIN cycle de synchronisation
     * de contenu/stock (`importProducts()`, requêtes SQL de sélection ~488-521 et ~582-610) — HIGH
     * (re-review 27/09/2026, point 1b). Posée à `true` quand la synchronisation d'images de ce
     * produit vient d'être DIFFÉRÉE (budget de polling du cycle épuisé, ou lot précédent encore en
     * cours de traitement) : sans cette priorité, un produit chroniquement en fin de file (ordre
     * déterministe) ne serait JAMAIS rattrapé, et recréerait un lot complet à chaque cycle sans
     * jamais rien supprimer (accumulation illimitée de doublons).
     *
     * ⚠️ Colonne `images_priority_requeue` (migration 2.6.0e_2.6.0f) — délibérément DISTINCTE de
     * `last_sync_status`/`last_sync_error` : ces deux colonnes portent le statut/l'erreur du
     * contenu produit dans son ensemble (lues par admin/diagnostic.php et d'autres consommateurs
     * existants) ; les réutiliser pour un signal spécifique aux images aurait soit écrasé une
     * vraie erreur de synchronisation de contenu, soit inversement caché ce signal derrière une
     * information sans rapport. Une colonne dédiée coûte une migration triviale et garde les deux
     * préoccupations séparées.
     *
     * @param int  $dolibarrProductId
     * @param int  $entity
     * @param bool $flag
     * @return void
     */
    // Hotfix 2.6.2 : visibilité élargie (private -> protected) pour les tests (sous-classe qui substitue ce point d'appel).
    protected function setImagePriorityRequeue($dolibarrProductId, $entity, bool $flag)
    {
        // Re-review 28/09/2026 (Round 5) : filtre fk_store CONDITIONNEL (invariant §14
        // CLAUDE.dolibarr.md, même idiome que clearOffsaleActionStatus() ci-dessus) — jamais de
        // filtre en mono-boutique (getStoreId() == 0, chemin historique), pour ne pas rendre ce
        // garde-fou anti-famine muet sur les installations qui n'ont pas encore de fk_store
        // renseigné.
        //
        // Re-review 28/09/2026 (Round 6, HIGH) : le prédicat `fk_store = ?` STRICT ratait la ligne
        // pas encore backfillée (fk_store = 0) quand la boutique courante en a un — la remise à 0
        // touchait alors 0 ligne et le flag restait à 1 pour toujours sur cette ligne. Assoupli en
        // `(fk_store = ? OR fk_store = 0)`, EXACTEMENT le même prédicat que la lecture
        // (getImagePriorityRequeueFlag() ci-dessous) : lecture et écriture doivent voir la MÊME
        // ligne, sans quoi l'une peut lire un flag que l'autre ne parvient jamais à démarquer.
        $fkStore = (int) $this->shopifyApi->getStoreId();

        $sql = "UPDATE " . MAIN_DB_PREFIX . $this->table_element . "
                SET images_priority_requeue = ?
                WHERE fk_product = ? AND entity = ?";
        $params = [
            $flag ? 1 : 0,
            (int) $dolibarrProductId,
            (int) $entity
        ];
        if ($fkStore > 0) {
            // Story 66-21 : la ligne legacy `fk_store = 0` appartient à la boutique PAR DÉFAUT ; une boutique
            // secondaire reste stricte sur sa propre ligne.
            $sql .= $this->isMappingDefaultStore() ? " AND (fk_store = ? OR fk_store = 0)" : " AND fk_store = ?";
            $params[] = $fkStore;
        }

        $result = SqlUtils::executeQuery($this->db, $sql, "updating image priority requeue flag", false, $params);
        // Re-review 28/09/2026 (Round 6, HIGH) : même discipline que updateLocationUnresolvedStreak()
        // / clearOffsaleActionStatus() — 0 ligne affectée (ligne absente pour ce fk_product/entity/
        // fk_store) ne doit jamais rester totalement silencieux, sans pour autant être bloquant.
        if ($result && (int) $this->db->affected_rows($result) === 0) {
            $this->log("setImagePriorityRequeue - 0 ligne affectee pour le produit " . $dolibarrProductId
                . " (fk_store=" . $fkStore . ", flag=" . ($flag ? 1 : 0) . ") - ligne absente pour ce fk_store ?", LOG_DEBUG);
        }
    }

    /**
     * Lit la valeur COURANTE de `images_priority_requeue` pour un produit (PARENT/SIMPLE — jamais
     * une déclinaison, cf. l'appelant `syncProductAllImages()`), sur EXACTEMENT le même prédicat
     * `fk_store` que `setImagePriorityRequeue()` ci-dessus — condition nécessaire (Round 6, HIGH)
     * pour que la remise à 0 par l'appelant sache si une écriture est réellement nécessaire, sans
     * jamais lire une ligne que l'écriture ne pourrait pas atteindre ensuite.
     *
     * En présence de DEUX lignes pour ce fk_product/entity (l'une pas encore backfillée à
     * fk_store = 0, l'autre déjà backfillée pour la boutique courante) — fenêtre de migration
     * transitoire, jamais l'état stable — préfère la ligne DÉJÀ backfillée (`ORDER BY fk_store
     * DESC LIMIT 1`), cohérent avec l'invariant §14 CLAUDE.dolibarr.md : ne jamais laisser un
     * fk_store > 0 se faire éclipser par une ligne fk_store = 0 obsolète.
     *
     * @param int $productId ID Dolibarr du produit PARENT ou SIMPLE
     * @param int $entity
     * @return int 0 ou 1 (0 si aucune ligne trouvée)
     */
    private function getImagePriorityRequeueFlag($productId, $entity): int
    {
        $fkStore = (int) $this->shopifyApi->getStoreId();

        $sql = "SELECT images_priority_requeue FROM " . MAIN_DB_PREFIX . $this->table_element . "
                WHERE fk_product = ? AND entity = ?";
        $params = [(int) $productId, (int) $entity];
        if ($fkStore > 0) {
            // Story 66-21 : même ligne que l'écriture — boutique par défaut « X sinon 0 », secondaire strict X.
            $sql .= $this->isMappingDefaultStore()
                ? " AND (fk_store = ? OR fk_store = 0) ORDER BY fk_store DESC LIMIT 1"
                : " AND fk_store = ?";
            $params[] = $fkStore;
        }

        $result = SqlUtils::executeQuery($this->db, $sql, "reading image priority requeue flag for product " . $productId, false, $params);
        if ($result) {
            $obj = $this->db->fetch_object($result);
            $this->db->free($result);
            if ($obj !== null && isset($obj->images_priority_requeue)) {
                return (int) $obj->images_priority_requeue;
            }
        }
        return 0;
    }

    /**
     * Indexe par identifiant la réponse de `ShopifyApi::getMediaStatusByIds()` (`nodes(ids:)`) —
     * factorisé entre `waitForMediaToBeReady()` et la vérification des médias en attente d'un
     * cycle précédent (point 1c, re-review 27/09/2026) : un identifiant demandé mais ABSENT de la
     * réponse (page tronquée, suppression concurrente...) est simplement absent de ce tableau,
     * jamais présent avec un statut inventé.
     *
     * @param object $response Réponse brute de getMediaStatusByIds()
     * @return array<string,string> id (gid complet) => statut
     */
    private function indexMediaStatusResponseById($response): array
    {
        $byId = [];
        if (empty($response) || empty($response->data) || !isset($response->data->nodes) || !is_array($response->data->nodes)) {
            return $byId;
        }
        foreach ($response->data->nodes as $node) {
            if ($node !== null && isset($node->id) && isset($node->status)) {
                $byId[$node->id] = $node->status;
            }
        }
        return $byId;
    }

    /**
     * Détermine si un média Shopify EXISTANT (snapshot pris AVANT le cycle en cours) a été posé
     * par le module, et est donc un candidat légitime à la suppression lors d'un remplacement.
     *
     * HIGH (review 3 couches 27/09/2026) : la sélection ne doit JAMAIS reposer sur la POSITION —
     * un array_slice sur l'ordre de POSITION pouvait supprimer une photo ajoutée à la main et
     * promue en tête par le client. Trois preuves de PROVENANCE, dans l'ordre :
     *
     *  (a) l'identifiant du média est enregistré comme créé par le module (colonne
     *      `shopify_media_ids`, alimentée UNIQUEMENT par les créations réelles du module — voir
     *      syncProductAllImages(), jamais par (b)/(c) ci-dessous) ;
     *  (b) le texte alternatif est EXACTEMENT égal à l'une des chaînes que buildImageAltText()
     *      construirait pour le libellé COURANT du produit et le nombre d'images COURANT (N et M
     *      cohérents — re-review 27/09/2026 : ancien critère bien trop large, un simple suffixe
     *      « - photo N sur M » matchait n'importe quel libellé, y compris celui d'un AUTRE
     *      produit) ;
     *  (c) comportement PRÉ-2.5.5 : le texte alternatif est ÉGAL (pas seulement contenu) au nom de
     *      fichier d'une image Dolibarr COURANTE du produit.
     *
     * Un média à alt VIDE, ou qui ne correspond à AUCUNE de ces preuves, est CONSERVÉ — même s'il
     * en reste plus que d'images Dolibarr après un cycle. Mieux vaut un doublon visible qu'une
     * photo client effacée par erreur (AC5).
     *
     * ⚠️ (b)/(c) ne sont JAMAIS promus en provenance explicite (a) — voir syncProductAllImages(),
     * suppression de l'auto-guérison (re-review 27/09/2026, HIGH) : un média reconnu SEULEMENT par
     * heuristique reste reconnu par heuristique à chaque cycle, il n'est jamais écrit dans
     * `shopify_media_ids`. Seuls les identifiants que le module vient RÉELLEMENT de créer y sont
     * écrits.
     *
     * Limites résiduelles assumées, DANS LES DEUX SENS :
     *  - faux négatif (sûr) : un média (a)/(b)/(c) renommé manuellement par le client avec un alt
     *    ne correspondant plus à aucun motif échappe à la détection et reste conservé comme un
     *    surplus — aucune perte, juste un doublon ;
     *  - faux positif (risque nommé, jugé acceptable) : un client qui écrirait à la main,
     *    EXACTEMENT, l'alt que le module aurait posé (même libellé, même « photo N sur M ») ferait
     *    reconnaître son média comme provenant du module. La reproduction EXACTE d'un texte généré
     *    est jugée improbable en pratique, et le premier passage sans provenance explicite (a)
     *    conserve désormais TOUT média non reconnu — ce faux positif ne peut donc se produire que
     *    sur un média déjà reconnu par (b)/(c) lors d'un cycle où la création réussit, jamais sur
     *    un média totalement inconnu.
     *
     * @param object   $media                    Média Shopify (id, alt, ...) du snapshot AVANT le cycle
     * @param string[] $knownModuleMediaIds      Provenance explicite (a)
     * @param object   $dolParentProduct         Produit parent Dolibarr (pour le libellé courant)
     * @param string[] $currentDolibarrFilenames Noms de fichiers des images Dolibarr actuelles du produit (c)
     * @param int      $currentImageCount        Nombre d'images Dolibarr uniques COURANT (M, pour (b))
     * @return bool
     */
    private function isExistingMediaCreatedByModule($media, array $knownModuleMediaIds, $dolParentProduct, array $currentDolibarrFilenames, int $currentImageCount)
    {
        if (isset($media->id) && in_array($media->id, $knownModuleMediaIds, true)) {
            return true;
        }

        $alt = isset($media->alt) ? trim((string) $media->alt) : '';
        if ($alt === '') {
            return false;
        }

        // (b) égalité EXACTE avec la forme construite par buildImageAltText() pour le libellé
        // COURANT et CHAQUE position possible 1..M du compte d'images COURANT M — jamais un
        // simple test de suffixe. Réutilise buildImageAltText() elle-même (au lieu de
        // recalculer la résolution de libellé/troncature) pour garantir une comparaison
        // BYTE POUR BYTE avec ce que le module aurait réellement posé.
        $positionsToCheck = max(1, $currentImageCount);
        for ($n = 0; $n < $positionsToCheck; $n++) {
            if ($alt === $this->buildImageAltText($dolParentProduct, $n, $currentImageCount)) {
                return true;
            }
        }

        // (c) comportement PRÉ-2.5.5 : alt == nom de fichier d'une image Dolibarr courante.
        if (in_array($alt, $currentDolibarrFilenames, true)) {
            return true;
        }

        return false;
    }

    /**
    * Sync all images for a product with proper ordering
    *
    * @param object $dolParentProduct Dolibarr parent product
    * @param array $dolVariants Dolibarr variants (optional)
    * @return bool Success status
    */
    // Hotfix 2.6.2 : visibilité élargie (private -> protected) pour les tests (sous-classe qui substitue ce point d'appel).
    protected function syncProductAllImages($dolParentProduct, $dolVariants = [])
    {
        // FIX #127 v2.0.36: Protection critique contre suppression accidentelle des images
        // Vérifier que la synchronisation des images est activée AVANT toute opération
        // Story 53-5 (site 3b, garde protectrice) : gate via SyncFlowPolicy — sémantique
        // protectrice PRÉSERVÉE À L'IDENTIQUE (refus policy → return true, jamais suppression)
        if (!$this->isExportFlowAllowed(SyncFlowPolicy::FLOW_IMAGES)) {
            $this->log("Image synchronization is disabled in configuration. Aborting to prevent image deletion.", LOG_INFO);
            return true; // Retourner succès pour ne pas bloquer le workflow
        }

        // 2.6.7 (G0, site 2, défense en profondeur) : un produit SANS déclinaisons lues qui est lui-même une déclinaison (enfant d'une combinaison)
        // ne remplace jamais les médias du produit Shopify de son parent (son mapping porte le shopifyProductId du parent). Lecture illisible :
        // même verdict. Avant toute transaction, lecture de mapping et appel Shopify.
        if (empty($dolVariants)) {
            $combinationOf = $this->readCombinationChildOf((int) $dolParentProduct->id);
            if ($combinationOf === null || is_array($combinationOf)) {
                $this->log("ImportProducts::syncProductAllImages - Produit " . $dolParentProduct->ref . " : garde G0, "
                    . ($combinationOf === null ? "lecture des combinaisons impossible" : "déclinaison du produit #" . (int) $combinationOf['parentId'])
                    . ", images non envoyées (boutique " . $this->getMappingStoreId() . ")", LOG_WARNING);
                return false;
            }
        }

        $this->db->begin();

        // Story apparier-les-images-une-a-une-au-lieu-de-tout-detruire (AC1) : déclaré AVANT le
        // try pour rester visible du catch — permet de compter une Exception survenant APRÈS le
        // snapshot (ex. staged uploads en échec total) comme un échec de création d'images,
        // jamais une Exception plus précoce (mapping absent, pré-check images, dédoublonnage).
        $reachedImageUploadPhase = false;
        // LOW (review 3 couches 27/09/2026) : évite un double comptage d'imagesCreationFailedCount
        // si $this->db->commit() (ou toute instruction après l'incrémentation dans le bloc
        // "if (!$creationFullySuccessful)") lève une Exception — auquel cas le catch ci-dessous
        // recompterait le MÊME échec pour le MÊME produit sur le MÊME cycle.
        $creationFailureAlreadyCounted = false;

        try {
            $this->log("🖼️ Starting sync all images for parent product: " . $dolParentProduct->ref, LOG_INFO);

            // 2.6.9 (décision 7 du mainteneur, 22/11) : déclinaisons triées par id Dolibarr — donneur d'héritage (Story 8.1) et ligne
            // porteuse de `shopify_media_ids` ($dolVariants[0]) STABLES d'un cycle à l'autre, quel que soit l'ordre de la sélection SQL.
            if (!empty($dolVariants)) {
                $dolVariants = $this->sortVariantsByDolibarrId($dolVariants);
            }

            // FIX #139 v2.1.1: Identifier le type de produit pour diagnostic
            $isSimpleProduct = empty($dolVariants);
            $productType = $isSimpleProduct ? "SIMPLE (no variants)" : "WITH VARIANTS (" . count($dolVariants) . " variants)";
            $this->log("📋 Product type: " . $productType, LOG_INFO);

            // Get Shopify product ID - différent selon type de produit
            $shopifyProductId = null;
            $dolibarrProductId = $isSimpleProduct ? (int)$dolParentProduct->id : (int)$dolVariants[0]->id;

            // Re-review 28/09/2026 (Round 6, CRITICAL) : images_priority_requeue est LU et ÉCRIT
            // par les requêtes SQL de sélection du cron (importProducts(), ~566-578 et ~663-675)
            // via `sync.fk_product = p.rowid` — la ligne du PRODUIT PARENT, jamais celle d'une
            // déclinaison. $dolibarrProductId ci-dessus vaut pourtant l'ID de la PREMIÈRE
            // déclinaison pour un produit à variantes (nécessaire pour lire shopifyProductId/
            // shopify_media_ids, qui restent inchangés). Sans cette distinction, la priorité
            // était lue/écrite sur la ligne d'une déclinaison que la sélection du cron ne lit
            // JAMAIS : le mécanisme de rattrapage restait inopérant pour tout produit à
            // variantes — soit l'inverse de la majorité d'un catalogue. Même ID PARENT que celui
            // déjà utilisé pour location_unresolved_streak (updateLocationUnresolvedStreak(),
            // appelé avec (int) $dolProduct->id, le produit PARENT/SIMPLE — jamais une
            // déclinaison).
            $priorityRequeueProductId = $isSimpleProduct ? $dolibarrProductId : (int) $dolParentProduct->id;

            $this->log("🔑 Dolibarr Product ID used for mapping: " . $dolibarrProductId .
                      " (from " . ($isSimpleProduct ? "parent product" : "first variant") . ")", LOG_INFO);

            // FIX #139 v2.1.1: Vérification mapping AVANT toute opération destructive
            // Get Shopify data from the mapping table
            // HIGH (review 3 couches 27/09/2026) : shopify_media_ids (colonne migration
            // 2.6.0d_2.6.0e) lue ici — provenance EXPLICITE des médias créés par le module,
            // condition (a) de isExistingMediaCreatedByModule(). Peut être NULL sur une ligne
            // pas encore alimentée par cette story ; decodeKnownModuleMediaIds() gère ce cas.
            $sql = $this->buildImagesProductMappingSelectSql();

            $result = SqlUtils::executeQuery($this->db, $sql, "fetching product mapping for images", true, [$dolibarrProductId]);
            if (!($parentMapping = $this->db->fetch_object($result))) {
                // FIX #139: Ne PAS lever Exception qui pourrait causer rollback après suppression
                // À la place, logger et retourner false proprement
                $this->log("[WARNING] WARNING: No Shopify mapping found for product " . $dolParentProduct->ref .
                          " (ID: $dolibarrProductId, Type: $productType). Images will NOT be synchronized to prevent deletion.",
                          LOG_WARNING);
                $this->db->rollback();
                return false;
            }

            $shopifyProductId = $parentMapping->shopifyProductId;
            $knownModuleMediaProvenance = $this->decodeKnownModuleMediaIds(isset($parentMapping->shopify_media_ids) ? $parentMapping->shopify_media_ids : null);
            // 2.6.9 : ligne où l'état de réconciliation (media_fp, marqueur, compteur) est LU, donc ÉCRITE par les chemins qui ne
            // réécrivent pas `ids`/`hash` (« images inchangées ») : la même que celle des identifiants. Par défaut la ligne porteuse.
            $stateRowId = $dolibarrProductId;
            if (!$isSimpleProduct && empty($knownModuleMediaProvenance['ids']) && $knownModuleMediaProvenance['hash'] === null) {
                // 2.6.9 : repli de lecture si le tri par id a déplacé la ligne porteuse (voir readFallbackKnownMediaIdsJson()).
                $fallbackMediaState = $this->readFallbackKnownMediaIdsJson($dolVariants, $dolibarrProductId, $parentMapping->shopifyProductId);
                if ($fallbackMediaState !== null) {
                    $knownModuleMediaProvenance = $this->decodeKnownModuleMediaIds($fallbackMediaState['json']);
                    $stateRowId = (int) $fallbackMediaState['fk_product'];
                }
            }
            $knownModuleMediaIds = $knownModuleMediaProvenance['ids'];
            $knownModuleMediaHash = $knownModuleMediaProvenance['hash'];
            $this->log("[OK] Shopify product ID found: " . $shopifyProductId, LOG_INFO);

            // Re-review 28/09/2026 (Round 5, HIGH) : la priorité est levée dès l'ENTRÉE de la
            // fonction, AVANT tout retour anticipé (pré-check images absentes, échec de
            // dédoublonnage, skip-if-unchanged) — plus seulement après le snapshot des médias
            // (ancien point d'appel, atteint APRÈS ces trois retours). Sans ce déplacement, un
            // produit DIFFÉRÉ un cycle (point 1a, budget épuisé) puis rattrapé au cycle suivant
            // par un chemin de retour anticipé (ex. skip-if-unchanged, hash inchangé) restait
            // prioritaire À CHAQUE cycle, indéfiniment : aucun des quatre retours anticipés
            // (mapping absent, pré-check images, dédoublonnage, skip-if-unchanged) ne repassait
            // par l'ancien appel de remise à 0, situé plus bas dans le flux.
            //
            // Re-review 28/09/2026 (Round 6, CRITICAL + HIGH) : lu désormais sur
            // $priorityRequeueProductId (ligne PARENT pour un produit à variantes, cf. plus haut)
            // via getImagePriorityRequeueFlag() — plus depuis $parentMapping (qui reste keyé sur
            // la première déclinaison, jamais la bonne ligne pour ce flag). Ce garde-fou aligne
            // AUSSI le prédicat fk_store de cette lecture sur celui de l'écriture
            // (setImagePriorityRequeue()) : sans cet alignement, une ligne pas encore backfillée
            // (fk_store = 0) alors que la boutique courante en a un pouvait faire lire un flag à
            // 1 que l'écriture, filtrée strictement sur fk_store = ?, ne parvenait jamais à
            // remettre à 0 (0 ligne affectée, flag bloqué à 1 indéfiniment).
            //
            // N'écrit en base QUE si le flag valait 1 : la très large majorité des produits n'ont
            // jamais été différés, un UPDATE inconditionnel à CHAQUE produit de CHAQUE cycle
            // serait un coût sans aucune valeur.
            if ($this->getImagePriorityRequeueFlag($priorityRequeueProductId, (int) $this->entity) === 1) {
                $this->setImagePriorityRequeue($priorityRequeueProductId, (int) $this->entity, false);
            }

            // FIX #139 v2.1.1: Vérifier qu'il y aura des images à uploader AVANT de supprimer
            // Cela évite de supprimer des images si le processus échoue ensuite
            $this->log("🔍 Pre-checking available images before deletion...", LOG_DEBUG);
            $preCheckImages = $this->getDolibarrImages($dolParentProduct);
            if (empty($preCheckImages) && $isSimpleProduct) {
                $this->log("[WARNING] WARNING: No images found in Dolibarr for simple product " . $dolParentProduct->ref .
                          ". Aborting to prevent deletion without replacement.", LOG_WARNING);

                // L'abandon reste inchangé (il protège les médias Shopify d'une suppression sans
                // remplacement) — ce qui change, c'est qu'il CESSE D'ÊTRE MUET. Sans ce compteur,
                // un catalogue entier peut repartir sans photo en affichant une synchronisation
                // « réussie », et le client n'a aucun moyen de distinguer « rien à envoyer » de
                // « envoi refusé ». Constaté sur un dossier client de septembre 2026.
                $this->imagesNoSourceFoundCount++;
                if (count($this->imagesNoSourceFoundRefs) < 20) {
                    $this->imagesNoSourceFoundRefs[] = (string) $dolParentProduct->ref;
                }

                $this->db->rollback();
                return false;
            }
            $this->log("[OK] Found " . count($preCheckImages) . " parent images, proceeding with synchronization", LOG_DEBUG);

            // 1. Collect all images to upload (deletion moved AFTER skip-if-unchanged check — Story 8.2)
            $allImages = [];
            $mediaOrder = []; // Array to track desired media order

            // 2.1 First collect parent images
            $parentImages = $this->getDolibarrImages($dolParentProduct);
            $this->log("Found " . count($parentImages) . " parent images for product: " . $dolParentProduct->ref, LOG_DEBUG);

            foreach ($parentImages as $image) {
                $allImages[] = [
                    'image' =>  $image,
                    'type' =>  'parent',
                    'product' =>  $dolParentProduct,
                    'variantId' =>  null
                ];
            }

            // 2.2 Then collect variant images, but only for variants that are "En Ventes" (tosell = 1)
            // Story 8.1: Build mapping for ALL active variants (needed for visual attribute image propagation)
            $allVariantShopifyIds = array(); // [dolVariantId => shopifyVariantId]
            $activeVariantIds = array(); // Active variant Dolibarr IDs (tosell != 0)
            if (!empty($dolVariants)) {
                // Filter active variants first
                foreach ($dolVariants as $dolVariant) {
                    if ($dolVariant->tosell !== null && $dolVariant->tosell !== '' && ($dolVariant->tosell == 0 || $dolVariant->tosell === '0')) {
                        $this->log("ImportProducts::syncProductAllImages - Skipping images for Hors Ventes variant: " . $dolVariant->ref . " (tosell value: '" . var_export($dolVariant->tosell, true) . "')", LOG_DEBUG);
                        continue;
                    }
                    $activeVariantIds[] = (int)$dolVariant->id;
                }

                // Story 8.1 review fix: Batch query for ALL active variant mappings (1 query instead of N)
                if (!empty($activeVariantIds)) {
                    $inClause = implode(',', $activeVariantIds);
                    $sql = $this->buildImagesVariantBatchSelectSql($inClause);
                    $result = SqlUtils::executeQuery($this->db, $sql, "fetching variant mappings for images (batch)", true);
                    $batchRows = array();
                    while ($row = $this->db->fetch_object($result)) {
                        $batchRows[] = $row;
                    }
                    $allVariantShopifyIds = $this->pickVariantIdsByStorePriority($batchRows);
                    $this->db->free($result);
                }

                foreach ($dolVariants as $dolVariant) {
                    if (!in_array((int)$dolVariant->id, $activeVariantIds)) {
                        continue;
                    }

                    $shopifyVarId = isset($allVariantShopifyIds[(int)$dolVariant->id]) ? $allVariantShopifyIds[(int)$dolVariant->id] : null;

                    $variantImages = $this->getDolibarrImages($dolVariant);
                    if (!empty($variantImages) && $shopifyVarId) {
                        foreach ($variantImages as $image) {
                            $allImages[] = [
                                'image' =>  $image,
                                'type' =>  'variant',
                                'product' =>  $dolVariant,
                                'variantId' =>  $shopifyVarId
                            ];
                        }
                    }
                }
            }

            if (empty($allImages)) {
                $this->log("ImportProducts::syncProductAllImages - No images to upload for product: " . $dolParentProduct->ref, LOG_INFO);
                $this->db->commit();
                return true;
            }

            $this->log("ImportProducts::syncProductAllImages - Total images collected: " . count($allImages), LOG_INFO);

            // HIGH (review 3 couches 27/09/2026) : noms de fichiers Dolibarr COURANTS — condition
            // (c) de isExistingMediaCreatedByModule() (comportement pré-2.5.5 : alt == nom de
            // fichier). Calculé sur $allImages (parent + variantes), avant dédoublonnage.
            $currentDolibarrFilenames = [];
            foreach ($allImages as $imageEntry) {
                if (!empty($imageEntry['image']['name'])) {
                    $currentDolibarrFilenames[] = basename((string) $imageEntry['image']['name']);
                }
            }

            // 2.3 Story 8.2: Download all image contents and deduplicate by SHA256 hash
            $dedup = $this->deduplicateImages($allImages);
            if ($dedup === null) {
                $this->log("ImportProducts::syncProductAllImages - Story 8.2: Failed to download/deduplicate images for " . $dolParentProduct->ref, LOG_ERR);
                $this->db->rollback();
                return false;
            }

            $uniqueImages = $dedup['uniqueImages'];
            $imageContents = $dedup['imageContents'];
            $hashToOriginalIndexes = $dedup['hashToOriginalIndexes'];
            $compositeHash = $dedup['compositeHash'];
            $individualHashes = $dedup['individualHashes'];
            $indexHashes = $dedup['indexHashes'];
            $dedupFailedCount = $dedup['failedCount'];

            if ($dedup['uniqueCount'] < $dedup['originalCount']) {
                $this->log("ImportProducts::syncProductAllImages - Story 8.2: Deduplicated " . $dedup['originalCount'] . " images to " . $dedup['uniqueCount'] . " unique (saving " . ($dedup['originalCount'] - $dedup['uniqueCount']) . " uploads)", LOG_INFO);
            }

            // Story 8.2: Free dedup structure to release duplicate imageContents references (memory optimization)
            unset($dedup);

            // 2.6.9 (story b) : repli `resend` (interrupteur interne IMAGE_ADOPTION_STRATEGY, `adopt` par défaut = jamais de renvoi) : un produit
            // dont une empreinte voulue n'est portée par aucun média mémorisé est renvoyé UNE fois. Le hash stocké ET le hash du lot connu sont
            // INVALIDÉS ici (sinon « images inchangées » saute l'envoi et « lot réutilisé » réutilise le lot : la création n'aurait jamais lieu) ;
            // la création réécrit les deux. `resend_done` est noté plus bas, une fois le budget de création franchi.
            $resendThisProduct = false;
            if ($this->getImageAdoptionStrategy() === 'resend') {
                $resendDesired = $this->buildDesiredVariantFingerprints($allImages, $indexHashes, $dolParentProduct, $dolVariants, $allVariantShopifyIds);
                $resendThisProduct = $this->shouldResendLot($dolParentProduct, $knownModuleMediaProvenance, $resendDesired, $priorityRequeueProductId);
                if ($resendThisProduct) {
                    $knownModuleMediaHash = null;
                    $this->log("ImportProducts::syncProductAllImages - IMAGE_ADOPTION_STRATEGY=resend : renvoi UNIQUE du produit " . $dolParentProduct->ref
                        . " (empreinte voulue absente du lot mémorisé), hashs invalidés, création avant suppression", LOG_WARNING);
                }
            }

            // 2.4 Story 8.2 / hash-images-survit-a-la-purge-et-bloque-le-renvoi (AC2) :
            // skip-if-unchanged — compare composite hash to stored hash, PUIS vérifie en DIRECT
            // que Shopify détient toujours le nombre de médias attendu avant de faire confiance
            // à ce hash pour sauter l'envoi.
            //
            // POURQUOI cette vérification live, et pas simplement lier le hash au
            // shopifyProductId (l'autre piste envisagée par la story) : le hash est calculé et
            // stocké UNIQUEMENT à partir de l'état des images côté DOLIBARR (fk_product, entity)
            // — il ne dit RIEN sur l'état de la DESTINATION. Lier le hash au shopifyProductId
            // aurait seulement couvert le cas "produit Shopify recréé" (nouvel ID) ; il serait
            // resté aveugle au cas "médias supprimés sur le MÊME produit Shopify" (id inchangé,
            // ce que confirme l'export d'un client : "media": {"edges": []}) — pourtant
            // explicitement cité par la story comme un des chemins de divergence (suppression des
            // médias, restauration de sauvegarde...). Vérifier le nombre RÉEL de médias côté
            // Shopify couvre TOUS ces cas d'un seul coup, quelle que soit la manière dont la
            // destination a divergé, pour le coût d'un seul appel API léger (mediaCount), sans
            // jamais retélécharger ni renvoyer une image tant que la vérification est concluante.
            //
            // Sur erreur/produit introuvable (getProductMediaCount() retourne null) : on NE
            // SAUTE PAS — on ne peut pas prouver que la destination a ce qu'il faut, et un envoi
            // superflu coûte infiniment moins qu'un silence permanent (c'est exactement l'erreur
            // de raisonnement qui a bloqué un client trois fois : une preuve sur la source utilisée
            // comme preuve sur la destination).
            $storedHash = $this->getStoredCompositeHash((int)$dolParentProduct->id, (int)$this->entity);
            $hashMatchesStored = ($storedHash !== null && $storedHash === $compositeHash && !$resendThisProduct);
            if ($hashMatchesStored) {
                $expectedMediaCount = count($uniqueImages);
                $actualMediaCount = $this->shopifyApi->getProductMediaCount($shopifyProductId);

                // Code review 3 couches (Blind Hunter/Edge Case Hunter, 2026-09-18) — CRITICAL :
                // Product.mediaCount côté Shopify compte TOUS les types de médias (vidéos,
                // modèles 3D, ET toute image ajoutée à la main par le client dans l'admin
                // Shopify), alors que $expectedMediaCount ne compte que les images Dolibarr
                // dédupliquées. Un client qui ajoute UNE vidéo produit, ou UNE photo directement
                // dans Shopify, fait diverger actualMediaCount > expectedMediaCount de façon
                // PERMANENTE — rien dans ce cycle ni les suivants ne réduit cet écart. Sous une
                // égalité stricte (===), cela aurait forcé un renvoi complet à CHAQUE cycle,
                // indéfiniment (le coût que Story 8.2 existe pour éviter), ET
                // deleteExistingProductImages() aurait supprimé cet ajout manuel à chaque
                // passage puisqu'il ne fait aucune distinction d'origine.
                // On ne force le renvoi que si Shopify détient MOINS de médias que prévu : c'est
                // la seule situation qui prouve une PERTE côté destination (suppression du
                // produit/des médias, recréation, restauration — le symptôme d'un client). Un
                // excédent (ajout manuel, vidéo, modèle 3D) n'est jamais un signal de divergence
                // à corriger ici et reste intact — cf.
                // ShopifyApiProductMediaCountTest/ImportProductsImageHashCallSiteTest (aucun des
                // deux ne couvre le cas actual > expected ; c'est le trou comblé ici).
                if ($actualMediaCount !== null && $actualMediaCount >= $expectedMediaCount) {
                    $this->imagesSyncSkippedCount++;
                    $this->log("ImportProducts::syncProductAllImages - Story 8.2 / hash-images-survit-a-la-purge-et-bloque-le-renvoi: Images unchanged for product " . $dolParentProduct->ref . " (hash: " . substr($compositeHash, 0, 12) . ") AND Shopify confirms " . $actualMediaCount . " media present, skipping sync", LOG_INFO);
                    // 2.6.9 : images inchangées ne veut PAS dire variantes liées (une association tentée sur des médias non READY
                    // est perdue pour de bon). Réconciliation si le lot est connu (`media_fp`), sinon rien (story b).
                    // $stateRowId : ligne où l'état a été LU (E1) ; l'écrire ailleurs ferait relire un état vide au cycle suivant.
                    // Octets Dolibarr libérés AVANT l'adoption (story b) : la fonction retourne juste après, ils ne servent plus.
                    unset($imageContents);
                    $this->reconcileExistingLotVariantMedia($dolParentProduct, $dolVariants, $shopifyProductId, $stateRowId, $priorityRequeueProductId,
                        $knownModuleMediaProvenance, $knownModuleMediaIds, $allImages, $indexHashes, $allVariantShopifyIds);
                    $this->db->commit();
                    return true;
                }

                // Hash identique côté Dolibarr, mais Shopify ne détient PAS le nombre de médias
                // attendu : la destination a divergé (produit/médias supprimés, recréation,
                // restauration...). On force un renvoi complet, comme si le hash était absent.
                $this->imagesResyncForcedCount++;
                $this->log("ImportProducts::syncProductAllImages - hash-images-survit-a-la-purge-et-bloque-le-renvoi: hash identique pour le produit " . $dolParentProduct->ref . " (hash: " . substr($compositeHash, 0, 12) . ") MAIS Shopify détient " . var_export($actualMediaCount, true) . " média(s) au lieu des " . $expectedMediaCount . " attendus — la destination a divergé, renvoi complet forcé.", LOG_WARNING);
            }

            $this->log("ImportProducts::syncProductAllImages - Total unique images to upload: " . count($uniqueImages), LOG_INFO);

            // HIGH (re-review 27/09/2026, point 1a) : si le budget de polling du CYCLE est DÉJÀ
            // épuisé AVANT même d'attaquer les images de CE produit, ne rien créer — ni staged
            // upload, ni createProductMedia. Sans ce garde-fou, le budget ne protégeait QUE
            // l'attente (waitForMediaToBeReady()), pas la création elle-même : un produit
            // chroniquement en fin de file (ordre déterministe de la sélection SQL de
            // importProducts()) recréait un lot complet à CHAQUE cycle, sans jamais rien
            // supprimer (creationFullySuccessful restait toujours false faute de confirmation) —
            // accumulation illimitée de médias en double.
            if ($this->pollingBudgetUsedSeconds >= $this->pollingBudgetSeconds) {
                $this->imagesDeferredForBudgetCount++;
                if (count($this->imagesDeferredForBudgetRefs) < 20) {
                    $this->imagesDeferredForBudgetRefs[] = (string) $dolParentProduct->ref;
                }
                // Point 1b : priorité au cycle suivant, pour ne jamais affamer ce produit.
                // Round 6 (CRITICAL) : $priorityRequeueProductId (ligne PARENT), jamais
                // $dolibarrProductId (première déclinaison pour un produit à variantes).
                $this->setImagePriorityRequeue($priorityRequeueProductId, (int) $this->entity, true);
                $this->log("ImportProducts::syncProductAllImages - Budget de polling du cycle déjà épuisé ("
                    . round($this->pollingBudgetUsedSeconds, 1) . "s/" . $this->pollingBudgetSeconds
                    . "s) : produit " . $dolParentProduct->ref . " REPORTÉ sans aucun appel de création"
                    . " (ni staged upload, ni createProductMedia), priorité au prochain cycle.", LOG_INFO);
                $this->db->commit();
                return true;
            }

            if ($resendThisProduct) {
                // Renvoi réellement TENTÉ (le garde du budget de polling est franchi) : il consomme un créneau du cycle. `resend_done` n'est posé
                // qu'APRÈS une création réussie (plus bas, avec `media_fp`) : un échec de création laisse le produit renvoyable.
                $this->imagesResendCount++;
                $this->imageResendProductsThisCycle++;
                // Chaque renvoi TENTÉ est compté (écriture différée, survit à un rollback) : plafond IMAGE_RESEND_MAX_ATTEMPTS, un seul WARNING.
                $resendAttemptNumber = (int) $knownModuleMediaProvenance['resend_attempts'] + 1;
                // Écrit sur la ligne où l'état est LU ($stateRowId : porteuse, ou ligne de repli) : un échec total de création ne réécrit ni `ids` ni `hash`
                // sur la porteuse, qui resterait « sans état » et ferait relire le repli (donc un compteur à 0, plafond contourné).
                $this->queueVariantMediaStatePatch($stateRowId, $shopifyProductId, array('resend_attempts' => $resendAttemptNumber));
                if ($resendAttemptNumber >= self::IMAGE_RESEND_MAX_ATTEMPTS) {
                    $this->log("ImportProducts::syncProductAllImages - IMAGE_ADOPTION_STRATEGY=resend : renvoi " . $resendAttemptNumber . "/" . self::IMAGE_RESEND_MAX_ATTEMPTS
                        . " du produit " . $dolParentProduct->ref . " (dernier autorisé : plus aucun renvoi ensuite, même en cas d'échec ; « Forcer le renvoi complet » remet le compteur à zéro)", LOG_WARNING);
                }
            }

            // 2. Story apparier-les-images-une-a-une-au-lieu-de-tout-detruire (AC1) : la
            // suppression n'a plus le droit d'intervenir ICI. On se contente de PHOTOGRAPHIER
            // l'état Shopify actuel — cette liste sert plus bas à ne supprimer QUE ce que la
            // création aura effectivement remplacé, jamais avant, jamais plus. Snapshot pris
            // AVANT tout envoi : après création, getProductImages() renverrait aussi les
            // nouveaux médias et rendrait la distinction impossible.
            $this->log("📸 Snapshot des médias existants avant envoi (produit " . $shopifyProductId . ")", LOG_DEBUG);
            // 2.6.9 (review 4 couches, LOW) : getProductImages() est CONSERVÉE ici et non remplacée par getProductImagesChecked() : le
            // snapshot a besoin de champs que la lecture fiable ne rend pas (alt, nom de fichier, URL : isExistingMediaCreatedByModule()).
            // Une erreur Shopify rend `[]` : aucun candidat à la suppression, donc rien n'est supprimé (échec sûr, jamais destructif) ;
            // les médias créés ce cycle sont de toute façon recensés par `ids` et supprimés plus tard par la provenance.
            $existingMediaBeforeSync = $this->shopifyApi->getProductImages($shopifyProductId);
            if (!is_array($existingMediaBeforeSync)) {
                $existingMediaBeforeSync = array();
            }
            $existingMediaBeforeIds = array_map(function ($m) {
                return $m->id;
            }, $existingMediaBeforeSync);
            // Marque le point à partir duquel une Exception (ex. createStagedUploads() en échec
            // total ci-dessous) doit être comptée comme un échec de création — jamais avant
            // (les abandons précoces, ex. mapping/pré-check absents, sont déjà gérés par leurs
            // propres `return false` et ne passent jamais par le catch englobant).
            $reachedImageUploadPhase = true;

            // Re-review 28/09/2026 (Round 5) : l'ancienne remise à 0 vivait ICI — trop tard,
            // après les retours anticipés de pré-check/dédoublonnage/skip-if-unchanged. Déplacée
            // à l'entrée de la fonction (juste après confirmation du mapping, voir plus haut).
            // Ré-posée à true plus bas si ce cycle DIFFÈRE quand même (point 1c, lot précédent
            // encore en cours).

            // HIGH (re-review 27/09/2026, point 1c ; re-review 28/09/2026 : garde-fou par hash) :
            // des médias CRÉÉS PAR LE MODULE lors d'un cycle précédent, mais jamais confirmés
            // (cycle interrompu par le budget), restent dans $knownModuleMediaIds sans qu'on
            // sache s'ils sont utilisables. AVANT d'en recréer un nouveau lot, on vérifie leur
            // statut RÉEL — jamais une seconde création sur un lot déjà en vol.
            //
            // ⚠️ Le hash composite ($knownModuleMediaHash === $compositeHash) est la condition
            // DÉTERMINANTE, pas un simple bonus : sans elle, un lot ANCIEN mais déjà pleinement
            // CONFIRMÉ (persisté après un cycle réussi, donc légitimement recensé comme
            // provenance (a)) serait à tort traité comme "en attente de confirmation" dès que son
            // compte d'identifiants coïncide avec le nombre d'images Dolibarr courant — y compris
            // quand les images ont changé depuis (contenu différent, même total). Le hash composite
            // ne peut être identique que si RIEN n'a changé côté Dolibarr depuis que ce lot précis
            // a été créé : c'est la seule preuve fiable qu'il s'agit bien du MÊME cycle interrompu,
            // pas d'un lot antérieur et désormais périmé.
            $pendingKnownMediaIds = array_values(array_intersect($knownModuleMediaIds, $existingMediaBeforeIds));
            if (
                $knownModuleMediaHash !== null
                && $knownModuleMediaHash === $compositeHash
                && !empty($pendingKnownMediaIds)
                && count($pendingKnownMediaIds) === count($uniqueImages)
            ) {
                $pendingStatusResponse = $this->shopifyApi->getMediaStatusByIds($pendingKnownMediaIds);
                $pendingStatusesById = $this->indexMediaStatusResponseById($pendingStatusResponse);

                $allPendingReady = true;
                $anyPendingFailed = false;
                $failedPendingIds = [];
                foreach ($pendingKnownMediaIds as $pendingId) {
                    $pendingStatus = isset($pendingStatusesById[$pendingId]) ? $pendingStatusesById[$pendingId] : null;
                    if ($pendingStatus === 'FAILED') {
                        $anyPendingFailed = true;
                        $failedPendingIds[] = $pendingId;
                        $allPendingReady = false;
                    } elseif ($pendingStatus !== 'READY') {
                        $allPendingReady = false;
                    }
                }

                if ($allPendingReady) {
                    // Convergence : le lot d'un cycle précédent est maintenant CONFIRMÉ READY —
                    // réutilisé tel quel, AUCUNE recréation. 2.6.9 : l'association variantes - médias n'a PAS forcément eu lieu
                    // (tentée à la création sur des médias pas encore READY, elle est perdue : NON_READY_MEDIA) ; elle est
                    // réconciliée ci-dessous, puis on nettoie les anciens médias effectivement remplacés et on fige l'empreinte.
                    $this->log("ImportProducts::syncProductAllImages - " . count($pendingKnownMediaIds)
                        . " média(s) créé(s) lors d'un cycle précédent sont maintenant CONFIRMÉS READY pour le produit "
                        . $dolParentProduct->ref . " : réutilisés comme lot courant, aucune recréation.", LOG_INFO);

                    $mediaIdsToDeleteNow = [];
                    $keptMediaIdsNow = [];
                    foreach ($existingMediaBeforeSync as $existingMedia) {
                        if (in_array($existingMedia->id, $pendingKnownMediaIds, true)) {
                            continue; // fait partie du lot réutilisé — jamais candidat à la suppression
                        }
                        if ($this->isExistingMediaCreatedByModule($existingMedia, $knownModuleMediaIds, $dolParentProduct, $currentDolibarrFilenames, count($uniqueImages))) {
                            $mediaIdsToDeleteNow[] = $existingMedia->id;
                        } else {
                            $keptMediaIdsNow[] = $existingMedia->id;
                        }
                    }

                    // 2.6.9 : `media_fp` du lot réutilisé (restreint aux médias conservés, c'est-à-dire ceux du lot : les médias à supprimer n'en
                    // font jamais partie) rétabli par l'écriture différée (saveKnownModuleMediaIds() réécrit le JSON sans les clés de
                    // réconciliation) ; marqueur et compteur sont remis à zéro PUIS recalculés par la réconciliation ci-dessous.
                    $reusedMediaFp = array();
                    foreach ($knownModuleMediaProvenance['media_fp'] as $fpMediaId => $fpValue) {
                        if (in_array($fpMediaId, $pendingKnownMediaIds, true)) {
                            $reusedMediaFp[$this->toMediaIdBare($fpMediaId)] = $fpValue;
                        }
                    }
                    $this->queueVariantMediaStatePatch(
                        $dolibarrProductId,
                        $shopifyProductId,
                        empty($reusedMediaFp) ? array() : array('media_fp' => $reusedMediaFp),
                        empty($reusedMediaFp) ? array('media_fp', 'variants_linked_hash', 'variants_link_attempts') : array('variants_linked_hash', 'variants_link_attempts')
                    );
                    $reusedProvenance = $knownModuleMediaProvenance;
                    $reusedProvenance['media_fp'] = array();
                    foreach ($reusedMediaFp as $fpMediaId => $fpValue) {
                        $reusedProvenance['media_fp'][$this->toMediaGid($fpMediaId)] = $fpValue;
                    }
                    $reusedProvenance['linked_hash'] = null;
                    $reusedProvenance['attempts'] = null;
                    $reusedProvenance['pending_delete'] = array(); // la suppression des anciens médias est décidée ci-dessous

                    // 2.6.9 : l'association est réconciliée AVANT de supprimer les anciens médias (ils sont REMPLAÇABLES, y compris pour une
                    // variante héritière) : une variante qui avait une image n'en est jamais privée par la synchro. Un ancien média encore lié
                    // à une variante dont l'association n'est pas confirmée est GARDÉ (supprimé quand elle l'est).
                    // Octets Dolibarr libérés AVANT l'adoption (story b) : cette branche retourne plus bas, ils ne servent plus.
                    unset($imageContents);
                    $reuseReconcile = $this->reconcileExistingLotVariantMedia($dolParentProduct, $dolVariants, $shopifyProductId, $dolibarrProductId, $priorityRequeueProductId,
                        $reusedProvenance, $pendingKnownMediaIds, $allImages, $indexHashes, $allVariantShopifyIds, $mediaIdsToDeleteNow);
                    $heldNowIds = $this->selectHeldMediaIds($mediaIdsToDeleteNow, $reuseReconcile, $shopifyProductId);
                    if (!empty($heldNowIds)) {
                        $mediaIdsToDeleteNow = array_values(array_diff($mediaIdsToDeleteNow, $heldNowIds));
                        $this->log("ImportProducts::syncProductAllImages - " . count($heldNowIds) . " ancien(s) média(s) GARDÉ(s) (encore liés à une variante dont l'association n'est pas confirmée) pour le produit "
                            . $dolParentProduct->ref . " : supprimés quand elle le sera", LOG_INFO);
                    }

                    $deletedNowIds = [];
                    if (!empty($mediaIdsToDeleteNow)) {
                        $deletionResultNow = $this->deleteSpecificProductMedia($mediaIdsToDeleteNow, $shopifyProductId);
                        $deletedNowIds = $deletionResultNow['deletedIds'];
                        if (!$deletionResultNow['success']) {
                            $this->imagesDeleteFailedCount++;
                            if (count($this->imagesDeleteFailedRefs) < 20) {
                                $this->imagesDeleteFailedRefs[] = (string) $dolParentProduct->ref;
                            }
                            $this->log("[WARNING] Failed to delete some replaced media for product: " . $shopifyProductId
                                . ". Old media may remain alongside the reused batch — no data was lost.", LOG_WARNING);
                        }
                        if (!empty($keptMediaIdsNow)) {
                            $this->log("ImportProducts::syncProductAllImages - " . count($keptMediaIdsNow)
                                . " média(s) Shopify surplus préservé(s) (non appariés, jamais supprimés par défaut) pour le produit "
                                . $dolParentProduct->ref, LOG_INFO);
                        }
                    }

                    $finalKnownIds = array_values(array_diff(array_unique(array_merge($pendingKnownMediaIds, $heldNowIds)), $deletedNowIds));
                    $this->saveKnownModuleMediaIds($dolibarrProductId, (int) $this->entity, $finalKnownIds, $compositeHash);
                    $this->queueVariantMediaStatePatch(
                        $dolibarrProductId,
                        $shopifyProductId,
                        empty($heldNowIds) ? array() : array('media_pending_delete' => array_map(array($this, 'toMediaIdBare'), $heldNowIds), 'media_pending_cycles' => $this->nextPendingCycles($heldNowIds, $knownModuleMediaProvenance)),
                        empty($heldNowIds) ? array('media_pending_delete', 'media_pending_cycles') : array()
                    );

                    $hashImageCount = count($allImages) - $dedupFailedCount;
                    $this->updateStoredCompositeHash((int) $dolParentProduct->id, (int) $this->entity, $compositeHash, $hashImageCount);

                    $this->db->commit();
                    $this->log("ImportProducts::syncProductAllImages - Image synchronization completed (lot réutilisé) for product: " . $dolParentProduct->ref, LOG_INFO);
                    return true;
                }

                if ($anyPendingFailed) {
                    // "S'ils sont FAILED, supprime-les (ils sont bien au module) et recrée" :
                    // nettoyage puis poursuite normale du flux (staged upload/création fraîche
                    // ci-dessous), comme si ce lot n'avait jamais existé.
                    $this->log("ImportProducts::syncProductAllImages - " . count($failedPendingIds)
                        . " média(s) d'un cycle précédent ont échoué (FAILED) pour le produit "
                        . $dolParentProduct->ref . " : suppression puis recréation.", LOG_WARNING);
                    $failedDeletionResult = $this->deleteSpecificProductMedia($failedPendingIds, $shopifyProductId);
                    $knownModuleMediaIds = array_values(array_diff($knownModuleMediaIds, $failedDeletionResult['deletedIds']));
                    // Le snapshot pré-cycle contenait ces médias FAILED : les retirer aussi de
                    // $existingMediaBeforeSync/$existingMediaBeforeIds pour que la sélection de
                    // suppression provenance-based, plus bas, ne tente pas de les supprimer une
                    // seconde fois.
                    $existingMediaBeforeSync = array_values(array_filter($existingMediaBeforeSync, function ($m) use ($failedPendingIds) {
                        return !in_array($m->id, $failedPendingIds, true);
                    }));
                    $existingMediaBeforeIds = array_values(array_diff($existingMediaBeforeIds, $failedPendingIds));
                    // Poursuite du flux normal (staged upload + création fraîche) ci-dessous.
                } else {
                    // Ni READY ni FAILED : encore en cours de traitement chez Shopify. Ne PAS
                    // créer un second lot par-dessus — différer proprement, comme le budget.
                    $this->imagesDeferredForBudgetCount++;
                    if (count($this->imagesDeferredForBudgetRefs) < 20) {
                        $this->imagesDeferredForBudgetRefs[] = (string) $dolParentProduct->ref;
                    }
                    // Round 6 (CRITICAL) : ligne PARENT, même raison que le point 1a ci-dessus.
                    $this->setImagePriorityRequeue($priorityRequeueProductId, (int) $this->entity, true);
                    $this->log("ImportProducts::syncProductAllImages - Le lot de médias d'un cycle précédent pour le produit "
                        . $dolParentProduct->ref . " est encore en cours de traitement chez Shopify (ni READY ni FAILED) :"
                        . " REPORTÉ sans créer de second lot, priorité au prochain cycle.", LOG_INFO);
                    $this->db->commit();
                    return true;
                }
            }

            // 3. Prepare staged uploads for unique images only (Story 8.2: deduplicated)
            $stagedUploadInputs = [];
            $imageInfoMap = []; // Map of index -> image info

            foreach ($uniqueImages as $index => $imageInfo) {
                $image = $imageInfo['image'];

                // 🔴 basename() OBLIGATOIRE. `$image['name']` est un CHEMIN RELATIF
                // `{ref}/{fichier}` — c'est la forme produite par DolibarrDirectFileResolver
                // (`:319` et `:896`, `$relativeKey`). Shopify, lui, refuse tout nom de fichier
                // contenant une barre oblique :
                //
                //   userErrors[0] : « B000107161008/B000107161008.jpg: Invalid filename »
                //
                // et renvoie alors une URL de televersement VIDE, dans une reponse 200 OK. Le
                // module televersait vers cette URL vide et obtenait un « cURL error 3: URL
                // rejected » incomprehensible — APRES avoir deja supprime les images existantes
                // (etape 2 ci-dessus). Le produit restait donc SANS AUCUNE IMAGE, et chaque
                // nouvelle tentative repetait la suppression. Constate en production le
                // 19/09/2026 (un client, produit B000107161008).
                //
                // ⚠️ L'inversion a retenir : seules les installations dont les photos sont
                // CORRECTEMENT INDEXEES dans llx_ecm_files sont touchees. Celles dont les photos
                // ne sont trouvees que sur le disque passent par le repli, qui produit un nom nu.
                // L'installation la mieux configuree etait la seule a perdre ses images.
                $uploadFilename = basename((string) $image['name']);

                $input = [
                    'filename' =>  $uploadFilename,
                    'mimeType' =>  $this->getMimeType($uploadFilename),
                    'httpMethod' =>  'PUT',
                    'resource' =>  'IMAGE',
                    'fileSize' =>  (string)$image['size']
                ];

                $stagedUploadInputs[] = $input;
                $imageInfoMap[$index] = $imageInfo;
            }

            // 4. Create staged uploads
            $stagedUploads = $this->shopifyApi->createStagedUploads($stagedUploadInputs);
            if (
                empty($stagedUploads) ||
                empty($stagedUploads->data) ||
                empty($stagedUploads->data->stagedUploadsCreate) ||
                empty($stagedUploads->data->stagedUploadsCreate->stagedTargets)
            ) {
                throw new Exception("Failed to create staged uploads");
            }

            // 5. Upload all images
            $uploadedImages = [];
            $stagedTargets = $stagedUploads->data->stagedUploadsCreate->stagedTargets;

            foreach ($stagedTargets as $index => $target) {
                $imageInfo = $imageInfoMap[$index];
                $image = $imageInfo['image'];

                // Story 8.2: Use pre-downloaded content from deduplication (no re-download)
                $hash = $individualHashes[$index];
                $imageContent = isset($imageContents[$hash]) ? $imageContents[$hash] : null;
                if (!$imageContent) {
                    $this->log("ImportProducts::syncProductAllImages - No pre-downloaded content for image " . $image['name'] . " (hash: " . substr($hash, 0, 12) . ")", LOG_WARNING);
                    continue;
                }

                // Upload the image
                $uploadSuccess = $this->shopifyApi->uploadToStagedTarget($target, $imageContent);
                if ($uploadSuccess) {
                    $uploadedImages[] = [
                        'resourceUrl' =>  $target->resourceUrl,
                        'alt' =>  $this->buildImageAltText($dolParentProduct, $index, count($uniqueImages)),
                        'mediaContentType' =>  'IMAGE',
                        'originalSource' =>  $target->resourceUrl,
                        'imageInfo' =>  $imageInfo,
                        'hash' =>  $hash
                    ];
                    $this->log("ImportProducts::syncProductAllImages - Successfully uploaded image: " . $image['name'], LOG_DEBUG);
                    // Story 8.2: Free binary content after upload to save memory
                    unset($imageContents[$hash]);
                } else {
                    // Story 61-6 (review, MEDIUM-1) : uploadToStagedTarget() expose désormais la
                    // cause réelle de l'échec via $this->shopifyApi->error (ex. "cURL error 60:
                    // SSL certificate problem…") — avant, seul un booléen falsy remontait ici et
                    // ce log générique masquait la cause.
                    $this->log("ImportProducts::syncProductAllImages - Failed to upload image: " . $image['name'] . " - Cause: " . $this->shopifyApi->error, LOG_WARNING);
                }
            }

            $this->log("ImportProducts::syncProductAllImages - Successfully uploaded " . count($uploadedImages) . " of " . count($uniqueImages) . " unique images (from " . count($allImages) . " total)", LOG_INFO);

            // 6. Create media in Shopify
            //
            // Story apparier-les-images-une-a-une-au-lieu-de-tout-detruire (AC1) : $creationFullySuccessful
            // devient la SEULE porte pour deux décisions — mettre à jour l'empreinte composite (comme
            // avant, Story 8.2) ET, désormais, supprimer les anciens médias. Tant qu'elle n'est pas
            // levée à true, AUCUNE suppression n'a lieu et les anciens médias restent en place.
            $creationFullySuccessful = false;
            $mediaIdsToDelete = [];
            $keptMediaIds = $existingMediaBeforeIds; // par défaut : rien supprimé, tout conservé
            if (!empty($uploadedImages)) {
                $mediaInputs = [];

                foreach ($uploadedImages as $uploadedImage) {
                    $mediaInputs[] = [
                        'alt' =>  $uploadedImage['alt'],
                        'mediaContentType' =>  $uploadedImage['mediaContentType'],
                        'originalSource' =>  $uploadedImage['originalSource']
                    ];
                }

                // Create media
                $this->log("Creating " . count($mediaInputs) . " media in Shopify", LOG_INFO);
                $response = $this->shopifyApi->createProductMedia($shopifyProductId, $mediaInputs);

                $mediaUserErrors = (!empty($response->data->productCreateMedia->mediaUserErrors))
                    ? $response->data->productCreateMedia->mediaUserErrors
                    : [];

                if (!empty($response->data->productCreateMedia->media)) {
                    $createdMedia = $response->data->productCreateMedia->media;
                    $this->log("Successfully created " . count($createdMedia) . " media", LOG_INFO);

                    // Signal IMMÉDIAT (réponse de création) — utilisé seulement comme filtre
                    // précoce. Il ne suffit PAS à prouver le succès : voir le statut FINAL
                    // (polling) ci-dessous, seul habilité à faire foi (CRITICAL, review 3 couches
                    // 27/09/2026).
                    $immediateFailedStatusCount = 0;
                    foreach ($createdMedia as $media) {
                        if (isset($media->status) && $media->status === 'FAILED') {
                            $immediateFailedStatusCount++;
                        }
                    }

                    // Track media IDs for parent images (to maintain order) and variants (for associations)
                    $parentMediaIds = [];
                    $variantMediaMap = []; // variantId => [mediaIds]

                    // Wait for all media to be ready before proceeding
                    $allMediaIds = [];
                    foreach ($createdMedia as $media) {
                        $allMediaIds[] = $media->id;
                    }

                    // Re-review 3 couches 27/09/2026 (point 3) : budget de polling CUMULÉ sur le
                    // cycle. Épuisé -> ce produit est traité comme NON PRÊT SANS interroger
                    // Shopify (aucune suppression, empreinte non écrite, nouvelle tentative au
                    // cycle suivant) — jamais de suppression par défaut de vérification.
                    if ($this->pollingBudgetUsedSeconds >= $this->pollingBudgetSeconds) {
                        $this->log("ImportProducts::syncProductAllImages - Budget de polling du cycle épuisé ("
                            . round($this->pollingBudgetUsedSeconds, 1) . "s/" . $this->pollingBudgetSeconds
                            . "s) : produit " . $dolParentProduct->ref . " traité comme NON PRÊT sans interroger Shopify,"
                            . " aucune suppression, nouvelle tentative au prochain cycle.", LOG_WARNING);
                        $readyResult = array('allReady' => false, 'anyFailed' => false, 'timedOut' => true, 'statuses' => array());
                        // LOW (re-review 28/09/2026, Round 6, point 3) : un lot vient d'être CRÉÉ
                        // mais jamais interrogé (budget épuisé PENDANT le polling, pas seulement
                        // avant — cf. point 1a ci-dessus) — ce produit doit être repris en
                        // PRIORITÉ au prochain cycle pour confirmer ce lot en attente (point 1c),
                        // exactement comme les deux autres chemins de report.
                        $this->setImagePriorityRequeue($priorityRequeueProductId, (int) $this->entity, true);
                    } else {
                        $this->log("Waiting for " . count($allMediaIds) . " media to be ready...", LOG_INFO);
                        $pollingStartedAt = $this->nowForBudget();
                        $readyResult = $this->waitForMediaToBeReady($shopifyProductId, $allMediaIds, $this->mediaReadyMaxAttempts, $this->mediaReadySleepSeconds);
                        $this->pollingBudgetUsedSeconds += ($this->nowForBudget() - $pollingStartedAt);
                    }

                    if (!$readyResult['allReady']) {
                        if ($readyResult['anyFailed']) {
                            $this->log("ImportProducts::syncProductAllImages - Au moins un média a basculé FAILED de façon asynchrone après création (statut final, pas immédiat) pour le produit " . $dolParentProduct->ref, LOG_ERR);
                        } else {
                            $this->log("Not all media became ready (timeout), but continuing with available media", LOG_WARNING);
                        }
                    }

                    // CRITICAL (review 3 couches 27/09/2026) : la décision de suppression ET
                    // l'écriture de l'empreinte composite ne peuvent PLUS se fier au statut
                    // IMMÉDIAT de la réponse productCreateMedia (souvent PROCESSING/UPLOADED,
                    // jamais garanti). Seul le statut FINAL observé par waitForMediaToBeReady()
                    // (polling) fait foi : $readyResult['allReady'] exige que TOUS les médias
                    // créés aient atteint READY — un FAILED asynchrone ou un timeout bloquent
                    // désormais la suppression exactement comme un échec immédiat.
                    $creationFullySuccessful = empty($mediaUserErrors)
                        && $immediateFailedStatusCount === 0
                        && count($createdMedia) === count($uploadedImages)
                        && count($uploadedImages) === count($uniqueImages)
                        && $readyResult['allReady'];

                    // Story 8.2: Process created media and map to ALL original entries via hash-based deduplication
                    // Each unique image upload maps to one or more original entries sharing the same hash
                    foreach ($createdMedia as $index => $media) {
                        if (isset($uploadedImages[$index])) {
                            $uploadedImage = $uploadedImages[$index];
                            $hash = isset($uploadedImage['hash']) ? $uploadedImage['hash'] : null;

                            // Map this media ID to ALL original images sharing the same hash
                            if ($hash !== null && isset($hashToOriginalIndexes[$hash])) {
                                foreach ($hashToOriginalIndexes[$hash] as $originalIndex) {
                                    $originalImageInfo = $allImages[$originalIndex];

                                    // For media ordering, add parent media (once)
                                    if ($originalImageInfo['type'] === 'parent') {
                                        if (!in_array($media->id, $parentMediaIds)) {
                                            $parentMediaIds[] = $media->id;
                                        }
                                    }

                                    // For variant associations
                                    if ($originalImageInfo['type'] === 'variant' && !empty($originalImageInfo['variantId'])) {
                                        if (!isset($variantMediaMap[$originalImageInfo['variantId']])) {
                                            $variantMediaMap[$originalImageInfo['variantId']] = [];
                                        }
                                        if (!in_array($media->id, $variantMediaMap[$originalImageInfo['variantId']])) {
                                            $variantMediaMap[$originalImageInfo['variantId']][] = $media->id;
                                        }
                                    }
                                }
                            } else {
                                // Fallback: direct mapping (no hash available, shouldn't happen)
                                $imageInfo = $uploadedImage['imageInfo'];
                                if ($imageInfo['type'] === 'parent') {
                                    $parentMediaIds[] = $media->id;
                                }
                                if ($imageInfo['type'] === 'variant' && !empty($imageInfo['variantId'])) {
                                    if (!isset($variantMediaMap[$imageInfo['variantId']])) {
                                        $variantMediaMap[$imageInfo['variantId']] = [];
                                    }
                                    $variantMediaMap[$imageInfo['variantId']][] = $media->id;
                                }
                            }
                        }
                    }

                    // 2.6.9 : correspondance image Dolibarr - média Shopify EXACTE, connue à la création et mémorisée (`media_fp` :
                    // id du média créé => empreinte SHA-256 de son contenu, écrite après le commit/rollback du cycle). La carte voulue
                    // (première image Dolibarr de chaque variante + propagation Story 8.1 : variante sans image qui hérite de l'image
                    // d'un frère partageant l'attribut visuel, donneur = plus petit id Dolibarr) est calculée par
                    // buildDesiredVariantFingerprints() ; l'association elle-même est faite à l'étape 8 par la réconciliation.
                    // Le marqueur et le compteur de tentatives sont remis à zéro (une création repart d'un état vierge).
                    $createdMediaFp = array();
                    foreach ($createdMedia as $createdIndex => $createdMediaItem) {
                        if (isset($uploadedImages[$createdIndex]['hash']) && isset($createdMediaItem->id)) {
                            $createdMediaFp[$this->toMediaIdBare($createdMediaItem->id)] = $uploadedImages[$createdIndex]['hash'];
                        }
                    }
                    $desiredVariantFingerprints = $this->buildDesiredVariantFingerprints($allImages, $indexHashes, $dolParentProduct, $dolVariants, $allVariantShopifyIds);
                    $createdStatePatch = array('media_fp' => $createdMediaFp);
                    $createdStateUnset = array('variants_linked_hash', 'variants_link_attempts', 'fp_adopt_attempts', 'fp_adopt_deferrals', 'fp_absent', 'fp_absent_pending', 'fp_fail');
                    if ($creationFullySuccessful) {
                        // Création intégralement réussie (renvoi OU création normale) : le lot est NEUF, les résidus de renvoi sont levés.
                        $createdStateUnset[] = 'resend_attempts';
                        $createdStateUnset[] = 'resend_partial';
                        if ((int) $stateRowId !== (int) $dolibarrProductId) {
                            // Le compteur a pu être écrit sur la ligne de repli : levé aussi là (la porteuse porte désormais ids + hash).
                            $this->queueVariantMediaStatePatch($stateRowId, $shopifyProductId, array(), array('resend_attempts', 'resend_partial'));
                        }
                    }
                    if ($resendThisProduct && $creationFullySuccessful) {
                        // Renvoi UNIQUE accompli : noté seulement maintenant (écriture différée, survit à un rollback), jamais avant la création.
                        $createdStatePatch['resend_done'] = true;
                    } elseif ($resendThisProduct && count($createdMedia) > 0) {
                        // Création PARTIELLE : ses médias existent (anciens gardés) ; aucun nouveau renvoi tant qu'ils sont là (pas d'empilement),
                        // resend_done reste faux. Un seul WARNING, ici.
                        $createdStatePatch['resend_partial'] = true;
                        // La porteuse porte désormais ids + hash (création partielle) : le compteur la suit, pour rester relu.
                        $createdStatePatch['resend_attempts'] = $resendAttemptNumber;
                        $this->log("ImportProducts::syncProductAllImages - IMAGE_ADOPTION_STRATEGY=resend : renvoi PARTIEL du produit " . $dolParentProduct->ref . " ("
                            . count($createdMedia) . " média(s) créé(s) sur " . count($uniqueImages) . "), anciens médias gardés, aucun nouveau renvoi tant que ce lot existe", LOG_WARNING);
                    }
                    $this->queueVariantMediaStatePatch($dolibarrProductId, $shopifyProductId, $createdStatePatch, $createdStateUnset);

                    // AC1 (item 2 du périmètre tranché) : les anciens médias ne sont supprimés QUE
                    // si la création a intégralement réussi.
                    //
                    // HIGH (review 3 couches 27/09/2026) : la sélection ne repose PLUS sur la
                    // POSITION/le COMPTE (un array_slice sur l'ordre de POSITION pouvait supprimer
                    // une photo ajoutée à la main et promue en tête) mais sur la PROVENANCE — voir
                    // isExistingMediaCreatedByModule(). Un média Shopify non reconnu comme posé par
                    // le module est un SURPLUS : il n'est JAMAIS supprimé par défaut ici (AC5),
                    // quel qu'en soit le nombre. Seule l'action explicite « forcer le renvoi
                    // complet » (2.5.5) invalide le hash et redéclenche ce même chemin.
                    if ($creationFullySuccessful) {
                        $mediaIdsToDelete = [];
                        $keptMediaIds = [];
                        foreach ($existingMediaBeforeSync as $existingMedia) {
                            if ($this->isExistingMediaCreatedByModule($existingMedia, $knownModuleMediaIds, $dolParentProduct, $currentDolibarrFilenames, count($uniqueImages))) {
                                $mediaIdsToDelete[] = $existingMedia->id;
                            } else {
                                $keptMediaIds[] = $existingMedia->id;
                            }
                        }
                    } else {
                        $mediaIdsToDelete = [];
                        $keptMediaIds = $existingMediaBeforeIds;
                    }

                    // Create full media order: parent images first, then variant images, puis les
                    // médias CONSERVÉS (surplus non supprimé, ou totalité des anciens médias si la
                    // création n'a pas intégralement réussi) — réserve 3 du Validate : le
                    // réordonnancement doit porter sur l'ensemble conservés + nouveaux.
                    $orderedMediaIds = $parentMediaIds;
                    foreach ($variantMediaMap as $shopifyVariantId =>  $mediaIds) {
                        foreach ($mediaIds as $mediaId) {
                            if (!in_array($mediaId, $orderedMediaIds)) {
                                $orderedMediaIds[] = $mediaId;
                            }
                        }
                    }
                    foreach ($keptMediaIds as $keptMediaId) {
                        if (!in_array($keptMediaId, $orderedMediaIds)) {
                            $orderedMediaIds[] = $keptMediaId;
                        }
                    }

                    // 7. Reorder media to ensure parent images come first
                    if (count($orderedMediaIds) > 1) {
                        $this->log("Reordering " . count($orderedMediaIds) . " media for product: " . $shopifyProductId, LOG_INFO);
                        $reorderResponse = $this->shopifyApi->reorderProductMedia($shopifyProductId, $orderedMediaIds);
                        $reorderErrors = ShopifyApi::extractMediaUserErrors($reorderResponse, 'productReorderMedia');
                        if (ShopifyApi::worstMediaErrorSeverity($reorderErrors) === 'failure') {
                            $this->log("ImportProducts::syncProductAllImages - réordonnancement des médias refusé pour le produit " . $dolParentProduct->ref
                                . " (ordre non garanti, sans conséquence sur l'association) : " . json_encode($reorderErrors), LOG_WARNING);
                        }
                    }

                    // 8. Associate media with variants — 2.6.9 : réconciliation (UN média par variante, la première image Dolibarr ;
                    // retour des mutations LU ; jamais de média non READY ; plafonds 10 produits / 50 variantes par cycle). L'étape 8
                    // reste AVANT l'étape 9 : les médias que l'étape 9 va supprimer ($mediaIdsToDelete, connus OU reconnus par
                    // heuristique) sont REMPLAÇABLES, y compris pour une variante héritière (détachée puis liée au nouveau média,
                    // jamais « conservée » puis laissée vide). Un échec d'association ne touche NI au hash d'images NI à la suppression.
                    $creationReconcile = $this->runVariantMediaReconciliation(
                        $dolParentProduct,
                        $shopifyProductId,
                        $dolibarrProductId,
                        $createdMediaFp,
                        $desiredVariantFingerprints,
                        null,
                        null,
                        $knownModuleMediaIds,
                        $creationFullySuccessful ? $mediaIdsToDelete : array(),
                        true,
                        !$creationFullySuccessful
                    );
                    if ($creationReconcile !== null && $creationReconcile['deferred'] > 0) {
                        $this->setImagePriorityRequeue($priorityRequeueProductId, (int) $this->entity, true);
                    }

                    // 2.6.9 (règle du mainteneur : une variante qui avait une image n'en est jamais privée par la synchro) : un ancien média
                    // encore lié à une variante dont la nouvelle association n'est PAS confirmée (échec, report, plafond 10 produits / 50
                    // variantes, lecture impossible) n'est pas supprimé. Il est gardé comme média connu du module (`ids`) et listé dans
                    // `media_pending_delete` ; sa suppression est retentée au cycle où l'association est confirmée.
                    $heldMediaIds = $creationFullySuccessful ? $this->selectHeldMediaIds($mediaIdsToDelete, $creationReconcile, $shopifyProductId) : array();
                    if (!empty($heldMediaIds)) {
                        $mediaIdsToDelete = array_values(array_diff($mediaIdsToDelete, $heldMediaIds));
                        $this->log("ImportProducts::syncProductAllImages - " . count($heldMediaIds) . " ancien(s) média(s) GARDÉ(s) (encore liés à une variante dont l'association n'est pas confirmée) pour le produit "
                            . $dolParentProduct->ref . " : supprimés au cycle où elle le sera", LOG_INFO);
                    }
                    $this->queueVariantMediaStatePatch(
                        $dolibarrProductId,
                        $shopifyProductId,
                        empty($heldMediaIds) ? array() : array('media_pending_delete' => array_map(array($this, 'toMediaIdBare'), $heldMediaIds), 'media_pending_cycles' => $this->nextPendingCycles($heldMediaIds, $knownModuleMediaProvenance)),
                        empty($heldMediaIds) ? array('media_pending_delete', 'media_pending_cycles') : array()
                    );

                    // 9. Story apparier-les-images-une-a-une-au-lieu-de-tout-detruire (AC1) :
                    // suppression des anciens médias — MAINTENANT SEULEMENT, après vérification
                    // complète de la création. AUCUNE suppression sur échec (géré par le bloc
                    // $creationFullySuccessful === false ci-dessous, après la sortie de ce bloc).
                    //
                    // HIGH (re-review 27/09/2026) : $newKnownModuleMediaIds ne contient QUE ce que
                    // le module vient RÉELLEMENT de créer ce cycle ($allMediaIds, même en succès
                    // partiel) plus ce qui était déjà connu explicitement — JAMAIS un média reconnu
                    // seulement par heuristique (b)/(c). L'auto-guérison de la première version de
                    // ce correctif est SUPPRIMÉE : elle promouvait en provenance explicite tout
                    // média reconnu par heuristique et survivant à un échec partiel de suppression,
                    // ce qui aurait fini par figer un faux positif d'alt en vérité définitive.
                    $newKnownModuleMediaIds = array_merge($knownModuleMediaIds, $allMediaIds, $heldMediaIds);

                    if ($creationFullySuccessful && !empty($mediaIdsToDelete)) {
                        $this->log("🗑️ Deleting " . count($mediaIdsToDelete) . " module-owned media (of "
                            . count($existingMediaBeforeIds) . " existing before sync, provenance-based selection) for product " . $shopifyProductId, LOG_DEBUG);
                        $deletionResult = $this->deleteSpecificProductMedia($mediaIdsToDelete, $shopifyProductId);
                        if (!$deletionResult['success']) {
                            // MEDIUM (review 3 couches 27/09/2026) : un échec de suppression APRÈS
                            // création réussie n'est plus seulement un WARNING silencieux — il est
                            // compté pour le résumé de cycle. Jamais de perte de photo dans ce cas
                            // (le remplaçant existe déjà), au pire un doublon temporaire.
                            $this->imagesDeleteFailedCount++;
                            if (count($this->imagesDeleteFailedRefs) < 20) {
                                $this->imagesDeleteFailedRefs[] = (string) $dolParentProduct->ref;
                            }
                            $this->log("[WARNING] Failed to delete some replaced media for product: " . $shopifyProductId
                                . ". Old media may remain alongside the new ones — no data was lost.", LOG_WARNING);
                        }

                        // HIGH (re-review 27/09/2026) : retire des identifiants connus tout ce qui
                        // a été EFFECTIVEMENT supprimé — hygiène simple, PAS une promotion. Les
                        // médias reconnus par (b)/(c) qui survivent (échec partiel de suppression)
                        // NE SONT PLUS ajoutés à $newKnownModuleMediaIds : ils resteront reconnus
                        // par heuristique au prochain cycle, jamais par provenance explicite.
                        $newKnownModuleMediaIds = array_diff($newKnownModuleMediaIds, $deletionResult['deletedIds']);

                        if (!empty($keptMediaIds)) {
                            $this->log("ImportProducts::syncProductAllImages - " . count($keptMediaIds)
                                . " média(s) Shopify surplus préservé(s) (non appariés, jamais supprimés par défaut) pour le produit "
                                . $dolParentProduct->ref, LOG_INFO);
                        }
                    }

                    // HIGH : persistance INCONDITIONNELLE (succès complet, partiel, ou échec de
                    // création) — tout média que le module vient de créer doit être reconnu comme
                    // « à nous » dès ce cycle, y compris quand la création n'est que partielle.
                    $this->saveKnownModuleMediaIds($dolibarrProductId, (int) $this->entity, $newKnownModuleMediaIds, $compositeHash);
                } else {
                    $this->log("No media created in Shopify response", LOG_WARNING);
                    if (!empty($mediaUserErrors)) {
                        $this->log("Media creation errors: " . json_encode($mediaUserErrors), LOG_ERR);
                    }
                }
            }

            if (!$creationFullySuccessful) {
                // AC1 : échec partiel ou total de la création — AUCUNE suppression (déjà garanti
                // ci-dessus, les anciens médias n'ont jamais été touchés), échec journalisé de
                // façon ACTIONNABLE et compté pour le résumé de cycle, empreinte NON mise à jour
                // (bloc ci-dessous) pour permettre une nouvelle tentative au cycle suivant.
                $this->imagesCreationFailedCount++;
                $creationFailureAlreadyCounted = true;
                if (count($this->imagesCreationFailedRefs) < 20) {
                    $this->imagesCreationFailedRefs[] = (string) $dolParentProduct->ref;
                }
                $this->log("ImportProducts::syncProductAllImages - ÉCHEC de création des médias pour le produit "
                    . $dolParentProduct->ref . " (" . count($uploadedImages) . "/" . count($uniqueImages)
                    . " téléversées) : anciens médias Shopify PRÉSERVÉS (aucune suppression), nouvelle tentative"
                    . " au prochain cycle. Voir logs ci-dessus pour le détail (userErrors/statut FAILED/échec de téléversement).", LOG_ERR);
            }

            // Story 8.2: Update composite hash only if ALL unique images were successfully uploaded
            // This ensures partial failures trigger a full re-sync on next run
            // Story apparier-les-images-une-a-une-au-lieu-de-tout-detruire (AC1) : la condition
            // se réduit désormais à $creationFullySuccessful, qui couvre STRICTEMENT le même cas
            // (count($uploadedImages) === count($uniqueImages)) ET, en plus, l'absence de
            // userErrors/statut FAILED sur les médias créés — condition plus stricte, jamais plus
            // permissive.
            if ($creationFullySuccessful) {
                $hashImageCount = count($allImages) - $dedupFailedCount;
                $this->updateStoredCompositeHash((int)$dolParentProduct->id, (int)$this->entity, $compositeHash, $hashImageCount);
            }
            // else : empreinte volontairement NON mise à jour — voir le LOG_ERR actionnable et
            // l'incrémentation de $imagesCreationFailedCount ci-dessus (échec de création).

            $this->db->commit();
            $this->log("ImportProducts::syncProductAllImages - Image synchronization completed for product: " . $dolParentProduct->ref, LOG_INFO);
            return true;
        } catch (Exception $e) {
            $this->db->rollback();
            $this->log("ImportProducts::syncProductAllImages - Error syncing product images: " . $e->getMessage(), LOG_ERR);
            if ($reachedImageUploadPhase) {
                $this->log("ImportProducts::syncProductAllImages - ÉCHEC de création des médias pour le produit "
                    . $dolParentProduct->ref . " (Exception après le snapshot) : anciens médias Shopify PRÉSERVÉS"
                    . " (aucune suppression n'a pu avoir lieu), nouvelle tentative au prochain cycle.", LOG_ERR);
            }
            // Story apparier-les-images-une-a-une-au-lieu-de-tout-detruire (AC1) : une Exception
            // survenue APRÈS le snapshot (ex. createStagedUploads() en échec total, throw ligne
            // plus haut) est un échec de création comme un autre — aucune suppression n'a pu
            // avoir lieu (le snapshot ne fait que lire), les anciens médias restent intacts, et
            // ce cycle doit être compté/retenté comme les échecs partiels ci-dessus. Les
            // abandons PRÉCOCES (mapping absent, pré-check images) ont leurs propres `return
            // false` avant que $reachedImageUploadPhase ne passe à true et ne sont jamais comptés
            // ici, pour ne pas les confondre avec un vrai échec de création.
            if ($reachedImageUploadPhase && !$creationFailureAlreadyCounted) {
                $this->imagesCreationFailedCount++;
                if (count($this->imagesCreationFailedRefs) < 20) {
                    $this->imagesCreationFailedRefs[] = (string) $dolParentProduct->ref;
                }
            }
            return false;
        }
    }

    /**
     * Delete ALL existing images of a Shopify product.
     *
     * ⚠️ CONSERVÉE pour compatibilité mais N'EST PLUS APPELÉE par syncProductAllImages() depuis
     * la Story apparier-les-images-une-a-une-au-lieu-de-tout-detruire (AC1) : elle listait ET
     * supprimait la TOTALITÉ des médias, y compris un surplus non apparié (ajout manuel, vidéo),
     * et le faisait AVANT toute création de remplaçant — exactement la fenêtre destructive visée
     * par cette story. syncProductAllImages() calcule désormais lui-même la liste EXACTE à
     * supprimer (les anciens médias effectivement remplacés, jamais plus) via
     * deleteSpecificProductMedia() ci-dessous, uniquement APRÈS vérification de la création.
     *
     * @param string $shopifyProductId Shopify product ID
     * @return bool Success status
     */
    private function deleteExistingProductImages($shopifyProductId)
    {
        $this->log("Starting deletion of existing images for product: " . $shopifyProductId, LOG_DEBUG);

        // 1. Retrieve all existing images (with pagination)
        // 2.6.9 : lecture FIABLE (null sur erreur), pour ne pas confondre une erreur Shopify avec « aucune image ».
        $shopifyImages = $this->shopifyApi->getProductImagesChecked($shopifyProductId);
        if ($shopifyImages === null) {
            $this->log("Existing images of product " . $shopifyProductId . " unreadable: nothing deleted", LOG_WARNING);
            return false;
        }

        if (empty($shopifyImages)) {
            $this->log("No existing images found for product: " . $shopifyProductId, LOG_INFO);
            return true;
        }

        $this->log("Found " . count($shopifyImages) . " existing images for product: " . $shopifyProductId, LOG_INFO);

        $imagesIds = [];
        foreach ($shopifyImages as $image) {
            $imagesIds[] = $image->id;
        }

        return $this->deleteSpecificProductMedia($imagesIds, $shopifyProductId)['success'];
    }

    /**
     * Delete an EXPLICIT, pre-computed set of media IDs for a Shopify product, in batches.
     *
     * Story apparier-les-images-une-a-une-au-lieu-de-tout-detruire (AC1) : extrait de l'ancien
     * deleteExistingProductImages() qui listait ET supprimait TOUT à chaque appel. Cette méthode
     * ne prend plus AUCUNE décision — l'appelant (syncProductAllImages()) a déjà déterminé quels
     * médias ont été effectivement remplacés et lesquels doivent rester (surplus non apparié,
     * échec de création). Elle se contente d'exécuter la suppression, par lots de 50, avec le
     * même relevé successCount/errorCount que l'implémentation d'origine.
     *
     * @param array  $mediaIds         IDs Shopify (gid://shopify/MediaImage/...) à supprimer
     * @param string $shopifyProductId Shopify product ID
     * @return array{success: bool, deletedIds: string[], errorCount: int} `success` : true si
     *         aucun lot n'a échoué (ou si $mediaIds était vide). `deletedIds` : les IDs
     *         EFFECTIVEMENT confirmés supprimés par Shopify (peut être un sous-ensemble de
     *         $mediaIds en cas d'échec partiel) — utilisé par l'appelant pour mettre à jour la
     *         provenance persistée (HIGH, review 3 couches 27/09/2026).
     */
    private function deleteSpecificProductMedia(array $mediaIds, $shopifyProductId)
    {
        if (empty($mediaIds)) {
            return array('success' => true, 'deletedIds' => [], 'errorCount' => 0);
        }

        $this->db->begin();

        try {
            // Delete images in batches to avoid API limitations
            $batchSize = 50; // Reasonable batch size
            $batches = array_chunk($mediaIds, $batchSize);

            $successCount = 0;
            $errorCount = 0;
            $deletedIds = [];

            foreach ($batches as $index => $batch) {
                $this->log("Processing batch " . ($index + 1) . "/" . count($batches) .
                    " (" . count($batch) . " images)", LOG_DEBUG);

                try {
                    $deleteResponse = $this->shopifyApi->deleteProductImages($batch, $shopifyProductId);

                    // Check the response to ensure the deletion was successful
                    if (
                        isset($deleteResponse->data) &&
                        isset($deleteResponse->data->productDeleteMedia) &&
                        !empty($deleteResponse->data->productDeleteMedia->deletedMediaIds)
                    ) {

                        $batchDeletedIds = $deleteResponse->data->productDeleteMedia->deletedMediaIds;
                        $deletedIds = array_merge($deletedIds, $batchDeletedIds);
                        $deletedCount = count($batchDeletedIds);
                        $successCount += $deletedCount;
                        $this->log("Successfully deleted " . $deletedCount . " images in batch " .
                            ($index + 1), LOG_INFO);
                    } elseif (isset($deleteResponse->errors)) {
                        $this->log("Error deleting batch " . ($index + 1) . ": " .
                            json_encode($deleteResponse->errors), LOG_ERR);
                        $errorCount++;
                    } elseif (
                        isset($deleteResponse->data) &&
                        isset($deleteResponse->data->productDeleteMedia) &&
                        !empty($deleteResponse->data->productDeleteMedia->userErrors)
                    ) {

                        $this->log("User errors during deletion of batch " . ($index + 1) . ": " .
                            json_encode($deleteResponse->data->productDeleteMedia->userErrors), LOG_ERR);
                        $errorCount++;
                    } else {
                        $this->log("Unexpected result during deletion of batch " . ($index + 1) . ": " .
                            json_encode($deleteResponse), LOG_WARNING);
                        $errorCount++;
                    }

                    // Small pause between batches to avoid overloading the API
                    if ($index < count($batches) - 1) {
                        usleep(500000); // 500ms
                    }
                } catch (Exception $e) {
                    $this->log("Exception during deletion of batch " . ($index + 1) . ": " .
                        $e->getMessage(), LOG_ERR);
                    $errorCount++;
                }
            }

            $this->log("Deletion completed: " . $successCount . " images deleted, " .
                $errorCount . " lots avec erreurs", LOG_INFO);

            $this->db->commit();
            // If all deletions succeeded or no images were found
            return array('success' => ($errorCount == 0), 'deletedIds' => $deletedIds, 'errorCount' => $errorCount);
        } catch (Exception $e) {
            $this->db->rollback();
            $this->log("Exception during deletion of images: " . $e->getMessage(), LOG_ERR);
            return array('success' => false, 'deletedIds' => [], 'errorCount' => count($mediaIds));
        }
    }

    /**
     * Wait for media to be ready — attend le statut FINAL (asynchrone) des médias créés.
     *
     * ⚠️ CRITICAL (review 3 couches 27/09/2026, story
     * apparier-les-images-une-a-une-au-lieu-de-tout-detruire) : le statut IMMÉDIAT renvoyé par
     * `productCreateMedia` (souvent `PROCESSING`/`UPLOADED`) ne prouve RIEN sur l'issue réelle du
     * traitement Shopify. Un média peut basculer `FAILED` de façon purement asynchrone, APRÈS la
     * réponse de création — c'est CE polling, et lui seul, qui observe le statut qui fait foi.
     * L'appelant (`syncProductAllImages()`) DOIT désormais conditionner la suppression des
     * anciens médias ET l'écriture de l'empreinte composite sur `allReady === true` ici, jamais
     * sur le statut immédiat de la réponse de création.
     *
     * @param string $shopifyProductId Shopify product ID
     * @param array  $mediaIds         Array of media IDs to check
     * @param int    $maxAttempts      Maximum number of attempts (default: 10)
     * @param int    $sleepSeconds     Seconds to sleep between attempts (default: 2)
     * @return array{allReady: bool, anyFailed: bool, timedOut: bool, statuses: array<string,string>}
     *         `allReady` : true seulement si TOUS les médias demandés ont atteint READY.
     *         `anyFailed` : true si au moins un média a atteint le statut terminal FAILED (dans ce
     *         cas `allReady` est toujours false, et on n'attend pas les tentatives restantes — un
     *         média FAILED ne redeviendra jamais READY).
     *         `timedOut` : true si `maxAttempts` a été épuisé sans qu'aucun média n'ait basculé
     *         FAILED, mais sans que tous n'aient atteint READY non plus (encore PROCESSING/UPLOADED).
     *         `statuses` : dernier statut observé par média demandé (id, gid complet).
     *
     * ⚠️ Re-review 27/09/2026 : interroge désormais `ShopifyApi::getMediaStatusByIds()` (champ
     * racine `nodes(ids:)`, fragment MediaImage) au lieu de `checkMediaStatus()`
     * (`product.media(first:50)`, sans pagination). Deux défauts corrigés d'un coup :
     *  - un produit à plus de 50 médias pouvait laisser un média demandé HORS de la première page,
     *    jamais vu par le polling ;
     *  - PLUS GRAVE : un média demandé mais ABSENT de la réponse (page tronquée, suppression
     *    concurrente...) ne faisait basculer AUCUN indicateur à false — `$allReady` restait à
     *    `true` par défaut puisque la boucle ne trouvait simplement rien à contredire pour cet
     *    identifiant. `nodes(ids:)` cible EXACTEMENT les identifiants demandés ; un identifiant
     *    absent de la réponse (`null`) est maintenant traité comme NON PRÊT, jamais comme prêt par
     *    défaut.
     */
    private function waitForMediaToBeReady($shopifyProductId, $mediaIds, $maxAttempts = 10, $sleepSeconds = 2)
    {
        $this->log("Waiting for media to be ready for product ID: " . $shopifyProductId, LOG_DEBUG);

        $lastKnownStatuses = [];

        // Try up to maxAttempts times
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $response = $this->shopifyApi->getMediaStatusByIds($mediaIds);

            if (empty($response) || empty($response->data) || !isset($response->data->nodes) || !is_array($response->data->nodes)) {
                $this->log("Media status check failed on attempt " . $attempt, LOG_WARNING);
                sleep($sleepSeconds);
                continue;
            }

            // Index par identifiant retourné — ne suppose PAS que l'ordre de la réponse suit
            // l'ordre des IDs demandés (documenté ainsi par Shopify, mais une correspondance par
            // id est plus robuste et rend le "absent" trivial à détecter : simplement pas de clé).
            // Factorisé (re-review 27/09/2026, point 1c) : réutilisé aussi par la vérification des
            // médias en attente d'un cycle précédent, cf. indexMediaStatusResponseById().
            $byId = $this->indexMediaStatusResponseById($response);

            $allReady = true;
            $anyFailed = false;
            $readyCount = 0;

            foreach ($mediaIds as $mediaId) {
                $status = isset($byId[$mediaId]) ? $byId[$mediaId] : null;

                if ($status === null) {
                    // CRITIQUE (re-review 27/09/2026) : un identifiant demandé mais ABSENT de la
                    // réponse ne doit JAMAIS être traité comme prêt par défaut.
                    $allReady = false;
                    $lastKnownStatuses[$mediaId] = 'MISSING_FROM_RESPONSE';
                    $this->log("Media " . $mediaId . " absent de la réponse nodes() sur la tentative " . $attempt, LOG_WARNING);
                    continue;
                }

                $lastKnownStatuses[$mediaId] = $status;

                if ($status === 'FAILED') {
                    $anyFailed = true;
                    $allReady = false;
                    $this->log("Media " . $mediaId . " status: FAILED (terminal, asynchrone)", LOG_ERR);
                } elseif ($status !== 'READY') {
                    $allReady = false;
                    $this->log("Media " . $mediaId . " status: " . $status . " (not ready)", LOG_DEBUG);
                } else {
                    $readyCount++;
                    $this->log("Media " . $mediaId . " is ready", LOG_DEBUG);
                }
            }

            $this->log("Media ready: " . $readyCount . "/" . count($mediaIds) . " on attempt " . $attempt, LOG_DEBUG);

            if ($anyFailed) {
                // Terminal : un média FAILED ne redeviendra jamais READY, inutile d'attendre les
                // tentatives restantes.
                $this->log("Aborting poll after " . $attempt . " attempt(s): at least one media reached FAILED", LOG_ERR);
                return array('allReady' => false, 'anyFailed' => true, 'timedOut' => false, 'statuses' => $lastKnownStatuses);
            }

            if ($allReady) {
                $this->log("All media are ready after " . $attempt . " attempts", LOG_INFO);
                return array('allReady' => true, 'anyFailed' => false, 'timedOut' => false, 'statuses' => $lastKnownStatuses);
            }

            // Sleep before next attempt
            sleep($sleepSeconds);
        }

        $this->log("Not all media became ready after " . $maxAttempts . " attempts", LOG_WARNING);
        return array('allReady' => false, 'anyFailed' => false, 'timedOut' => true, 'statuses' => $lastKnownStatuses);
    }

    /**
     * Wait for a collection file to be ready and return its image URL
     *
     * @param string $fileId File ID (gid://shopify/MediaImage/XXX)
     * @param int $maxAttempts Maximum number of attempts
     * @param int $sleepSeconds Seconds to wait between attempts
     * @return string|false Image URL if ready, false if timeout
     * @version 2.0.33
     * @since 2.0.33
     */
    private function waitForFileReady($fileId, $maxAttempts = 10, $sleepSeconds = 2)
    {
        $this->log("Waiting for file to be ready: " . $fileId, LOG_DEBUG);

        // Try up to maxAttempts times
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            // Check file status
            $fileStatus = $this->shopifyApi->getFileStatus($fileId);

            if (empty($fileStatus) || empty($fileStatus->data) || empty($fileStatus->data->node)) {
                $this->log("File status check failed on attempt " . $attempt . " for " . $fileId, LOG_WARNING);
                $this->pauseBeforeFileRetry($sleepSeconds);
                continue;
            }

            $fileData = $fileStatus->data->node;

            // Log current status for debugging
            $currentStatus = $fileData->fileStatus ?? 'UNKNOWN';
            $this->log("File " . $fileId . " status: " . $currentStatus . " on attempt " . $attempt, LOG_DEBUG);

            // Check if file is ready
            if ($currentStatus === 'READY' && !empty($fileData->image) && !empty($fileData->image->url)) {
                $imageUrl = $fileData->image->url;
                $this->log("File became ready after " . $attempt . " attempts: " . $imageUrl, LOG_INFO);
                return $imageUrl;
            }

            // If not ready yet, sleep and retry
            if ($attempt < $maxAttempts) {
                $this->log("File not ready yet, waiting " . $sleepSeconds . " seconds before retry...", LOG_DEBUG);
                $this->pauseBeforeFileRetry($sleepSeconds);
            }
        }

        $this->log("File did not become ready after " . $maxAttempts . " attempts: " . $fileId, LOG_WARNING);
        return false;
    }

    /**
     * Review 66-4 (HIGH) : un collectionUpdate n'est un succes que si Shopify l'a REELLEMENT applique :
     * ni `errors` (executeGraphQL peut rendre errors[] sans data apres les retries Throttled), ni
     * userErrors, ET une collection renvoyee. Sinon la memoire d'image serait ecrite sans image en place.
     *
     * @param mixed $response Reponse de executeGraphQL()
     * @return bool
     */
    private function isCollectionImageUpdateApplied($response)
    {
        return is_object($response)
            && empty($response->errors)
            && empty($response->data->collectionUpdate->userErrors)
            && !empty($response->data->collectionUpdate->collection->id);
    }

    /**
     * Pause entre deux sondages du statut d'un fichier Shopify (couture de test, Story 66-4 : permet
     * de simuler l'echec de waitForFileReady() sans attendre 18 s reelles).
     *
     * @param int $seconds Duree de la pause
     * @return void
     */
    protected function pauseBeforeFileRetry($seconds)
    {
        sleep($seconds);
    }

    /**
     * Plafond de nettoyages de mapping sur une fenêtre de 24 h, remise à zéro à son expiration, par (entité, boutique) (constante
     * DOLI2SHOP_AUTO_CLEANUP_MAX_PER_DAY, défaut 20, plancher 1).
     *
     * @return int
     * @since 2.6.3
     */
    private function getGoneCleanupCeiling()
    {
        return max(1, (int) getDolGlobalInt('DOLI2SHOP_AUTO_CLEANUP_MAX_PER_DAY', self::AUTO_CLEANUP_MAX_PER_DAY_DEFAULT));
    }

    /**
     * Profondeur de transaction courante de la connexion (DoliDB::$transaction_opened ; 0 = aucune).
     *
     * @return int
     * @since 2.6.3
     */
    private function getDbTransactionDepth()
    {
        return isset($this->db->transaction_opened) ? (int) $this->db->transaction_opened : 0;
    }

    /**
     * Remet à zéro l'état d'exécution du nettoyage (témoin, suspects, demandes, pile, demande en attente).
     * Une pile non vide ici signalerait un drainage manqué : journalisé, jamais silencieux.
     *
     * @return void
     * @since 2.6.3
     */
    private function resetGoneCleanupRunState()
    {
        if (!empty($this->deferredGoneCleanups)) {
            $this->log('ImportProducts::resetGoneCleanupRunState - ' . count($this->deferredGoneCleanups)
                . " demande(s) de nettoyage de mapping en attente ABANDONNÉE(S) (drainage manqué) : elles seront redemandées au prochain cycle", LOG_WARNING);
        }
        $this->goneWitness = array();
        $this->goneSuspectCount = array();
        $this->goneTooManyReported = array();
        $this->goneCleanupRequested = array();
        $this->deferredGoneCleanups = array();
        $this->goneCleanupRefusedProducts = array();
        $this->shopifyExistenceVerdicts = array();
        $this->collectionProbesThisRun = 0;
        $this->collectionProbeConsecutiveUnknown = 0;
        $this->collectionProbeSuspended = false;
        $this->collectionProbeSecondsSpent = 0.0;
        $this->collectionRecoveredWithoutGone = array();
        $this->goneCleanupRefusalMessages = array();
        $this->pendingGoneProductCleanup = null;
    }

    /**
     * Retire et renvoie la demande de nettoyage mémorisée par updateVariantInventory().
     *
     * @return array{dolibarrProductId:int,shopifyProductId:string,source:string}|null
     * @since 2.6.3
     */
    private function takePendingGoneProductCleanup()
    {
        $pending = $this->pendingGoneProductCleanup;
        $this->pendingGoneProductCleanup = null;
        return $pending;
    }

    /**
     * Sonde le produit TÉMOIN de la boutique, UNE fois par exécution : un produit de la même entité et de la même boutique, au
     * mapping valide (`last_sync_status = 'success'`, le plus récent), qui n'est PAS l'un des produits suspects de l'exécution.
     * Il distingue « quelques produits supprimés » (le témoin existe : la boutique est la bonne) de « boutique reconnectée à une
     * autre boutique Shopify » (le témoin n'existe pas non plus).
     *
     * @param int    $storeId        Boutique
     * @param string $excludeShopify ID Shopify du suspect en cours (exclu en plus des suspects déjà demandés)
     * @return string 'exists', 'gone', 'unknown' ou 'none'
     * @since 2.6.3
     */
    private function probeGoneWitness($storeId, $excludeShopify)
    {
        $logPrefix = 'ImportProducts::probeGoneWitness - ';
        $storeScopeSql = '';
        if ($storeId > 0) {
            $storeScopeSql = $this->isMappingDefaultStore()
                ? " AND fk_store IN (" . (int) $storeId . ", 0)"
                : " AND fk_store = " . (int) $storeId;
        }
        $excluded = array($excludeShopify => true);
        foreach (array_keys($this->goneCleanupRequested) as $requestKey) {
            $parts = explode(':', (string) $requestKey, 2);
            if ((int) $parts[0] === (int) $storeId && isset($parts[1])) {
                $excluded[$parts[1]] = true;
            }
        }
        $resql = $this->db->query("SELECT shopifyProductId FROM " . MAIN_DB_PREFIX . "doli2shop_products /* gone-witness */"
            . " WHERE entity = " . (int) $this->entity . " AND last_sync_status = 'success'"
            . " AND shopifyProductId <> '' AND shopifyProductId NOT LIKE 'TEMP%'"
            . " AND (variant_repair_status IS NULL OR variant_repair_status <> 2)" . $storeScopeSql
            . " ORDER BY tms DESC LIMIT 50");
        if (!$resql) {
            $this->log($logPrefix . "recherche du témoin en échec : " . $this->db->lasterror(), LOG_ERR);
            return 'unknown';
        }
        $witnessId = null;
        for ($i = 0; $i < 50; $i++) {
            $row = $this->db->fetch_object($resql);
            if (!$row || !isset($row->shopifyProductId)) {
                break;
            }
            $candidate = str_replace('gid://shopify/Product/', '', trim((string) $row->shopifyProductId));
            if ($candidate !== '' && ctype_digit($candidate) && !isset($excluded[$candidate])) {
                $witnessId = $candidate;
                break;
            }
        }
        $this->db->free($resql);
        if ($witnessId === null) {
            $this->log($logPrefix . "aucun produit témoin disponible pour la boutique " . $storeId
                . " : nettoyage autorisé seulement si au plus " . self::GONE_NO_WITNESS_MAX_SUSPECTS . " produits suspects dans l'exécution", LOG_INFO);
            return 'none';
        }
        $existence = $this->shopifyApi->checkProductExistence($witnessId);
        if ($existence === 'exists') {
            $this->log($logPrefix . "témoin " . $witnessId . " existe (boutique " . $storeId . ") : boutique confirmée, nettoyages autorisés dans la limite du plafond", LOG_INFO);
            return 'exists';
        }
        if ($existence === 'gone') {
            $this->log($logPrefix . "TÉMOIN INTROUVABLE - le produit témoin " . $witnessId . " (mapping valide) de la boutique " . $storeId
                . " n'existe pas non plus côté Shopify : la boutique Dolibarr a probablement été reconnectée à une autre boutique Shopify."
                . " Aucun nettoyage de mapping pour cette boutique pendant cette exécution ; les produits concernés sont marqués en échec."
                . " Vérifier la connexion Shopify de la boutique.", LOG_ERR);
            return 'gone';
        }
        $this->log($logPrefix . "témoin " . $witnessId . " : existence indéterminée (réseau, limite de débit) pour la boutique " . $storeId
            . " : aucun nettoyage pendant cette exécution, retenté au prochain cycle", LOG_WARNING);
        return 'unknown';
    }

    /**
     * Auto-nettoyage d'un mapping périmé : le produit Shopify mappé n'existe plus (supprimé côté Shopify).
     *
     * Story produit-shopify-supprime-mapping-jamais-nettoye (2.6.3). Remplace l'ancien helper de remise à
     * zéro de l'ID (écriture d'un NULL dans une colonne NOT NULL, parent seul, sans filtre boutique) : on SUPPRIME les lignes.
     *
     * Garde-fous, dans l'ordre :
     *  - constante `DOLI2SHOP_DISABLE_AUTO_CLEANUP = 1` (aucun écran en 2.6.3) : aucune suppression, WARNING « cleanup skipped » ;
     *  - CONFIRMATION par lecture (ShopifyApi::checkProductExistence()) : on ne supprime que sur 'gone'. 'exists'
     *    ou 'unknown' (réseau, throttle) → rien n'est touché, l'appelant garde son statut `failed` et retentera ;
     *  - SONDE TÉMOIN (une par exécution et par boutique, avant le premier nettoyage) : un produit sain de la boutique doit exister ;
     *    s'il est `gone`/`unknown` → aucun nettoyage pour la boutique pendant l'exécution (ligne marquée `failed`). Sans témoin
     *    disponible : nettoyage autorisé seulement si les suspects de l'exécution sont au plus GONE_NO_WITNESS_MAX_SUSPECTS ;
     *  - TRANSACTION : si une transaction est ouverte (importProducts(), importProductsManual()), la demande est EMPILÉE sans
     *    toucher la base ; drainDeferredGoneCleanups() l'exécute après le commit/rollback englobant, en profondeur 1 ;
     *  - DISJONCTEUR PERSISTÉ (exécution, hors transaction) : au plus `DOLI2SHOP_AUTO_CLEANUP_MAX_PER_DAY` (défaut 20) nettoyages
     *    sur une fenêtre de 24 h, remise à zéro à son expiration par (entité, boutique), réservés atomiquement (reserveGoneCleanupSlot()). Au refus, la ligne de
     *    mapping est marquée `failed` avec un message explicite : jamais relibérée en `success` avec l'ID mort ;
     *  - suppression CIBLÉE par `shopifyProductId` (formes numérique ET gid) pour la boutique courante : boutique par
     *    défaut = `fk_store IN (X, 0)` (lignes mélangées, règle 66-21), boutique secondaire = `fk_store = X` strict,
     *    getStoreId() == 0 = aucun filtre ; enfants DÉLIÉS exclus (`variant_repair_status = 2` : ils gardent
     *    volontairement le shopifyProductId de leur ancien parent) ;
     *  - les `fk_product` visés sont relevés AVANT le DELETE pour purger aussi llx_doli2shop_inventory (l'ID
     *    d'inventaire d'un produit supprimé y survit sinon et fait partir un push vers un article mort), avec la MÊME
     *    portée de boutique que le mapping (aucun filtre à getStoreId() == 0, invariant §14).
     *
     * Jamais d'exception propagée. La synchro suivante retrouve le produit par SKU ou le recrée (D2).
     *
     * @param int    $dolibarrProductId ID Dolibarr du produit en cours (0 si inconnu), pour le journal
     * @param string $shopifyProductId  ID Shopify mappé (numérique ou gid://shopify/Product/…)
     * @param string $sourceLabel       Point d'appel (journal)
     * @return string GONE_CLEANUP_CLEANED (mapping retiré), GONE_CLEANUP_DEFERRED (confirmé `gone`, exécution reportée après la
     *                transaction), GONE_CLEANUP_REFUSED (confirmé `gone` mais refusé : ligne marquée `failed`),
     *                GONE_CLEANUP_SKIPPED (rien fait : non confirmé, réglage coupé, ID invalide)
     * @since 2.6.3
     */
    private function cleanupGoneShopifyProductMapping($dolibarrProductId, $shopifyProductId, $sourceLabel)
    {
        $logPrefix = 'ImportProducts::cleanupGoneShopifyProductMapping - ';
        $dolibarrProductId = (int) $dolibarrProductId;

        try {
            $shopifyProductIdNumeric = str_replace('gid://shopify/Product/', '', trim((string) $shopifyProductId));
            // Verrou TEMP_LOCK_*, vide ou non numérique : jamais un ID Shopify réel, rien à nettoyer.
            if ($shopifyProductIdNumeric === '' || !ctype_digit($shopifyProductIdNumeric)) {
                return self::GONE_CLEANUP_SKIPPED;
            }
            $storeId = $this->getMappingStoreId();

            if (getDolGlobalInt('DOLI2SHOP_DISABLE_AUTO_CLEANUP') == 1) {
                $this->log($logPrefix . "cleanup skipped (DOLI2SHOP_DISABLE_AUTO_CLEANUP = 1) - source=" . $sourceLabel
                    . ", produit Dolibarr=" . $dolibarrProductId . ", shopifyProductId=" . $shopifyProductIdNumeric
                    . ", boutique=" . $storeId, LOG_WARNING);
                return self::GONE_CLEANUP_SKIPPED;
            }

            // Déjà demandé pendant cette exécution (même produit Shopify) : ni nouvelle sonde ni nouveau nettoyage.
            $requestKey = $storeId . ':' . $shopifyProductIdNumeric;
            if (isset($this->goneCleanupRequested[$requestKey])) {
                return $this->goneCleanupRequested[$requestKey];
            }

            // D3 : confirmation indépendante par lecture, sur l'API de la boutique COURANTE.
            $existence = $this->shopifyApi->checkProductExistence($shopifyProductIdNumeric);
            // Verdict mémorisé pour l'exécution (collections-appel-avant-nettoyage-id-mort) : ICI et nulle part ailleurs, après la sonde,
            // avant les branches cleaned / deferred / refused (un `gone` est mort quelle que soit l'issue du nettoyage).
            $this->shopifyExistenceVerdicts[$requestKey] = in_array($existence, array('gone', 'exists'), true) ? $existence : 'unknown';
            if ($existence !== 'gone') {
                $this->log($logPrefix . "cleanup skipped (existence Shopify '" . $existence . "', suppression refusée) - source="
                    . $sourceLabel . ", produit Dolibarr=" . $dolibarrProductId . ", shopifyProductId=" . $shopifyProductIdNumeric
                    . ", boutique=" . $storeId, $existence === 'unknown' ? LOG_WARNING : LOG_INFO);
                return self::GONE_CLEANUP_SKIPPED;
            }

            $request = array(
                'dolibarrProductId' => $dolibarrProductId,
                'shopifyProductId' => $shopifyProductIdNumeric,
                'source' => (string) $sourceLabel,
                'storeId' => $storeId,
            );

            $this->goneSuspectCount[$storeId] = (isset($this->goneSuspectCount[$storeId]) ? $this->goneSuspectCount[$storeId] : 0) + 1;
            if (!isset($this->goneWitness[$storeId])) {
                $this->goneWitness[$storeId] = $this->probeGoneWitness($storeId, $shopifyProductIdNumeric);
            }
            $witness = $this->goneWitness[$storeId];
            if ($witness === 'gone' || $witness === 'unknown') {
                $outcome = $this->refuseGoneCleanup($request, 'witness_' . $witness);
            } elseif ($witness === 'none' && $this->goneSuspectCount[$storeId] > self::GONE_NO_WITNESS_MAX_SUSPECTS) {
                $outcome = $this->refuseGoneCleanup($request, 'too_many');
            } elseif ($this->getDbTransactionDepth() > 0 || $witness === 'none') {
                // Transaction ouverte, ou sans témoin (la décision dépend du nombre FINAL de suspects) : on n'écrit rien maintenant.
                $this->deferredGoneCleanups[] = $request;
                $this->log($logPrefix . "produit Shopify introuvable (confirmé par lecture), nettoyage du mapping reporté après la transaction - source="
                    . $sourceLabel . ", produit Dolibarr=" . $dolibarrProductId . ", shopifyProductId=" . $shopifyProductIdNumeric
                    . ", boutique=" . $storeId, LOG_INFO);
                $outcome = self::GONE_CLEANUP_DEFERRED;
            } else {
                $outcome = $this->runGoneCleanupRequest($request);
            }
            $this->goneCleanupRequested[$requestKey] = $outcome;
            return $outcome;
        } catch (\Throwable $e) {
            $this->log($logPrefix . "erreur inattendue (aucune suppression conservée) : " . $e->getMessage(), LOG_ERR);
            return self::GONE_CLEANUP_SKIPPED;
        }
    }

    /**
     * Exécute les demandes de nettoyage empilées. À appeler APRÈS le commit (ou le rollback) de la transaction englobante :
     * refuse de tourner si une transaction est encore ouverte (la demande resterait non persistée). Jamais d'exception.
     *
     * @return void
     * @since 2.6.3
     */
    private function drainDeferredGoneCleanups()
    {
        if (empty($this->deferredGoneCleanups)) {
            return;
        }
        if ($this->getDbTransactionDepth() > 0) {
            $this->log('ImportProducts::drainDeferredGoneCleanups - transaction encore ouverte (profondeur ' . $this->getDbTransactionDepth()
                . "), " . count($this->deferredGoneCleanups) . " nettoyage(s) de mapping non exécuté(s) (redemandés au prochain cycle)", LOG_WARNING);
            return;
        }
        $queue = $this->deferredGoneCleanups;
        $this->deferredGoneCleanups = array();
        foreach ($queue as $request) {
            try {
                $this->runGoneCleanupRequest($request);
            } catch (\Throwable $e) {
                $this->log('ImportProducts::drainDeferredGoneCleanups - erreur inattendue : ' . $e->getMessage(), LOG_ERR);
            }
        }
    }

    /**
     * Exécute UNE demande confirmée `gone`, hors transaction : décision témoin, réservation atomique du plafond, suppression.
     *
     * @param array{dolibarrProductId:int,shopifyProductId:string,source:string,storeId:int} $request Demande
     * @return string GONE_CLEANUP_CLEANED ou GONE_CLEANUP_REFUSED
     * @since 2.6.3
     */
    private function runGoneCleanupRequest(array $request)
    {
        $storeId = $request['storeId'];
        if (isset($this->goneWitness[$storeId]) && ($this->goneWitness[$storeId] === 'gone' || $this->goneWitness[$storeId] === 'unknown')) {
            return $this->refuseGoneCleanup($request, 'witness_' . $this->goneWitness[$storeId]);
        }
        if (isset($this->goneWitness[$storeId]) && $this->goneWitness[$storeId] === 'none'
            && (isset($this->goneSuspectCount[$storeId]) ? $this->goneSuspectCount[$storeId] : 0) > self::GONE_NO_WITNESS_MAX_SUSPECTS) {
            return $this->refuseGoneCleanup($request, 'too_many');
        }
        $slot = $this->reserveGoneCleanupSlot($request['storeId']);
        if ($slot !== 'reserved') {
            return $this->refuseGoneCleanup($request, $slot);
        }
        return $this->deleteGoneShopifyProductMapping($request);
    }

    /**
     * Refuse un nettoyage dont la sonde a dit `gone` : la ligne de mapping est marquée `failed` avec un message explicite
     * (jamais relibérée en `success` avec l'ID mort) et l'appelant en est informé.
     *
     * @param array{dolibarrProductId:int,shopifyProductId:string,source:string,storeId:int} $request Demande
     * @param string $reason witness_gone | witness_unknown | too_many | ceiling | error | delete
     * @return string GONE_CLEANUP_REFUSED
     * @since 2.6.3
     */
    private function refuseGoneCleanup(array $request, $reason)
    {
        $logPrefix = 'ImportProducts::cleanupGoneShopifyProductMapping - ';
        $causes = array(
            'witness_gone' => "produit témoin de la boutique lui aussi introuvable (boutique probablement reconnectée à une autre boutique Shopify)",
            'witness_unknown' => 'existence du produit témoin indéterminée (réseau ou limite de débit) : boutique non confirmée, nouvel essai au prochain cycle',
            'too_many' => 'aucun produit témoin disponible et plus de ' . self::GONE_NO_WITNESS_MAX_SUSPECTS . ' produits suspects dans cette exécution',
            'ceiling' => 'plafond de nettoyages sur 24 h atteint (constante DOLI2SHOP_AUTO_CLEANUP_MAX_PER_DAY)',
            'error' => 'compteur du plafond indisponible (erreur SQL)',
            'delete' => 'suppression du mapping en échec (erreur SQL)',
        );
        $cause = isset($causes[$reason]) ? $causes[$reason] : $reason;
        if ($reason === 'too_many' && empty($this->goneTooManyReported[$request['storeId']])) {
            $this->goneTooManyReported[$request['storeId']] = true;
            $this->log($logPrefix . "AUCUN TÉMOIN et plus de " . self::GONE_NO_WITNESS_MAX_SUSPECTS . " produits suspects pour la boutique " . $request['storeId']
                . " : aucun nettoyage pendant cette exécution (reconnexion à une autre boutique Shopify possible : vérifier la connexion). Les produits"
                . " concernés sont marqués en échec.", LOG_ERR);
        }
        $message = 'Produit Shopify ' . $request['shopifyProductId'] . " introuvable (confirmé par lecture) mais lien NON nettoyé : " . $cause
            . ". Ce produit reste en échec tant que le lien n'est pas nettoyé.";
        $this->log($logPrefix . "cleanup refusé (" . $reason . ") - source=" . $request['source'] . ", produit Dolibarr=" . $request['dolibarrProductId']
            . ", shopifyProductId=" . $request['shopifyProductId'] . ", boutique=" . $request['storeId'], LOG_INFO);
        if ($request['dolibarrProductId'] > 0) {
            $this->manageProductMapping($request['dolibarrProductId'], null, null, null, 'failed', $message, true, false);
            $this->goneCleanupRefusedProducts[$request['dolibarrProductId']] = true;
            $this->goneCleanupRefusalMessages[$request['dolibarrProductId']] = $message;
        }
        return self::GONE_CLEANUP_REFUSED;
    }

    /**
     * Réserve ATOMIQUEMENT un nettoyage dans le plafond persisté de la boutique (table llx_doli2shop_cleanup_guard).
     *
     * Trois instructions, chacune atomique à elle seule (aucune lecture suivie d'une écriture) :
     *  1. création de la ligne (entity, fk_store) si absente (`ON DUPLICATE KEY UPDATE` sans effet) ;
     *  2. remise à zéro de la fenêtre SI elle a plus de 24 h : `UPDATE … WHERE window_start <= NOW() - INTERVAL 24 HOUR` — deux
     *     exécutions qui expirent la fenêtre en même temps ne la remettent à zéro qu'une fois (la seconde ne la trouve plus expirée) ;
     *  3. `UPDATE … SET cleanup_count = cleanup_count + 1 WHERE … AND cleanup_count < plafond` : le nombre de lignes affectées décide.
     * Toute erreur SQL = refus (sens sûr), journalisée. Doit être appelée hors transaction : la réservation survit alors à un
     * rollback englobant et ne verrouille pas la ligne pendant un cycle entier.
     *
     * Au refus pour plafond : une seule ligne LOG_ERR par fenêtre et par boutique (`refusal_logged`, posé par un UPDATE conditionnel
     * dont le nombre de lignes affectées désigne l'unique rédacteur).
     *
     * @param int $storeId Boutique (getMappingStoreId())
     * @return string 'reserved', 'ceiling' (plafond atteint) ou 'error' (panne SQL)
     * @since 2.6.3
     */
    private function reserveGoneCleanupSlot($storeId)
    {
        $logPrefix = 'ImportProducts::reserveGoneCleanupSlot - ';
        $table = MAIN_DB_PREFIX . 'doli2shop_cleanup_guard';
        $entity = (int) $this->entity;
        $storeId = (int) $storeId;
        $ceiling = $this->getGoneCleanupCeiling();
        $key = 'entity = ' . $entity . ' AND fk_store = ' . $storeId;

        try {
            $statements = array(
                'création' => "INSERT INTO " . $table . " (entity, fk_store, window_start, cleanup_count, refused_count, refusal_logged)"
                    . " VALUES (" . $entity . ", " . $storeId . ", NOW(), 0, 0, 0) ON DUPLICATE KEY UPDATE entity = entity",
                'remise à zéro de la fenêtre' => "UPDATE " . $table
                    . " SET window_start = NOW(), cleanup_count = 0, refused_count = 0, refusal_logged = 0"
                    . " WHERE " . $key . " AND window_start <= (NOW() - INTERVAL " . (int) self::GONE_CLEANUP_WINDOW_HOURS . " HOUR)",
            );
            foreach ($statements as $label => $sql) {
                if (!$this->db->query($sql)) {
                    $this->log($logPrefix . "compteur du plafond indisponible (" . $label . ") - nettoyage refusé : " . $this->db->lasterror(), LOG_ERR);
                    return 'error';
                }
            }

            $resqlReserve = $this->db->query("UPDATE " . $table . " SET cleanup_count = cleanup_count + 1"
                . " WHERE " . $key . " AND cleanup_count < " . $ceiling);
            if (!$resqlReserve) {
                $this->log($logPrefix . "compteur du plafond indisponible (réservation) - nettoyage refusé : " . $this->db->lasterror(), LOG_ERR);
                return 'error';
            }
            if ((int) $this->db->affected_rows($resqlReserve) === 1) {
                return 'reserved';
            }

            // Plafond atteint : on compte le refus, et UN SEUL appelant par fenêtre écrit la ligne d'erreur.
            $this->db->query("UPDATE " . $table . " SET refused_count = refused_count + 1 WHERE " . $key);
            $resqlFirst = $this->db->query("UPDATE " . $table . " SET refusal_logged = 1 WHERE " . $key . " AND refusal_logged = 0");
            if ($resqlFirst && (int) $this->db->affected_rows($resqlFirst) === 1) {
                $done = 0;
                $refused = 1;
                $windowStart = '';
                $resqlInfo = $this->db->query("SELECT cleanup_count, refused_count, window_start FROM " . $table . " WHERE " . $key);
                if ($resqlInfo) {
                    $info = $this->db->fetch_object($resqlInfo);
                    if ($info) {
                        $done = (int) $info->cleanup_count;
                        $refused = (int) $info->refused_count;
                        $windowStart = (string) $info->window_start;
                    }
                    $this->db->free($resqlInfo);
                }
                $this->log($logPrefix . "PLAFOND DE NETTOYAGE ATTEINT - boutique " . $storeId . " : " . $done . " nettoyage(s) de mapping déjà effectué(s) depuis "
                    . $windowStart . " (plafond " . $ceiling . " sur " . (int) self::GONE_CLEANUP_WINDOW_HOURS . " h), " . $refused . " nettoyage(s) bloqué(s) à ce jour"
                    . " (les suivants ne sont plus journalisés individuellement avant la prochaine fenêtre). Les produits concernés sont marqués en échec."
                    . " Cause probable : la boutique Dolibarr a été reconnectée à une autre boutique Shopify (tous ses produits y paraissent supprimés) :"
                    . " vérifier la connexion Shopify de la boutique. Si ces suppressions sont réelles, relever la constante DOLI2SHOP_AUTO_CLEANUP_MAX_PER_DAY"
                    . " (Accueil > Configuration > Autre configuration).", LOG_ERR);
            }
            return 'ceiling';
        } catch (\Throwable $e) {
            $this->log($logPrefix . "compteur du plafond indisponible (exception) - nettoyage refusé : " . $e->getMessage(), LOG_ERR);
            return 'error';
        }
    }

    /**
     * Supprime les lignes de mapping et d'inventaire d'un produit Shopify disparu, dans SA PROPRE transaction (profondeur 1 :
     * l'appelant garantit qu'aucune transaction n'est ouverte).
     *
     * @param array{dolibarrProductId:int,shopifyProductId:string,source:string,storeId:int} $request Demande
     * @return string GONE_CLEANUP_CLEANED, ou GONE_CLEANUP_REFUSED (suppression en échec, ligne marquée `failed`)
     * @since 2.6.3
     */
    private function deleteGoneShopifyProductMapping(array $request)
    {
        $logPrefix = 'ImportProducts::cleanupGoneShopifyProductMapping - ';
        $dolibarrProductId = (int) $request['dolibarrProductId'];
        $shopifyProductIdNumeric = $request['shopifyProductId'];
        $sourceLabel = $request['source'];
        $storeId = (int) $request['storeId'];
        $shopifyProductGid = 'gid://shopify/Product/' . $shopifyProductIdNumeric;
        $transactionOpened = false;

        try {
            $this->db->begin();
            $transactionOpened = true;

            $mappingWhere = "(shopifyProductId = '" . $this->db->escape($shopifyProductIdNumeric) . "'"
                . " OR shopifyProductId = '" . $this->db->escape($shopifyProductGid) . "')"
                . " AND entity = " . (int) $this->entity
                . " AND (variant_repair_status IS NULL OR variant_repair_status <> 2)";
            // Portée de boutique : défaut = lignes X ET legacy 0 (un parent en X peut avoir des enfants en 0) ;
            // secondaire = strict X ; getStoreId() == 0 = aucun filtre.
            $storeScopeSql = '';
            if ($storeId > 0) {
                $storeScopeSql = $this->isMappingDefaultStore()
                    ? " AND fk_store IN (" . $storeId . ", 0)"
                    : " AND fk_store = " . $storeId;
            }
            $mappingScope = $storeScopeSql;

            $resqlSelect = $this->db->query("SELECT DISTINCT fk_product FROM " . MAIN_DB_PREFIX . "doli2shop_products"
                . " WHERE " . $mappingWhere . $mappingScope);
            if (!$resqlSelect) {
                $this->db->rollback();
                $transactionOpened = false;
                $this->log($logPrefix . "lecture des mappings en échec : " . $this->db->lasterror(), LOG_ERR);
                return $this->refuseGoneCleanup($request, 'delete');
            }
            $affectedDolibarrProductIds = array();
            while ($row = $this->db->fetch_object($resqlSelect)) {
                $affectedDolibarrProductIds[] = (int) $row->fk_product;
            }
            $this->db->free($resqlSelect);

            $resqlMapping = $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "doli2shop_products"
                . " WHERE " . $mappingWhere . $mappingScope);
            if (!$resqlMapping) {
                $this->db->rollback();
                $transactionOpened = false;
                $this->log($logPrefix . "suppression du mapping en échec : " . $this->db->lasterror(), LOG_ERR);
                return $this->refuseGoneCleanup($request, 'delete');
            }
            $mappingRowsDeleted = (int) $this->db->affected_rows($resqlMapping);

            $inventoryRowsDeleted = 0;
            if (!empty($affectedDolibarrProductIds)) {
                $sqlInventory = "DELETE FROM " . MAIN_DB_PREFIX . "doli2shop_inventory"
                    . " WHERE entity = " . (int) $this->entity
                    . " AND fk_product IN (" . implode(',', array_map('intval', $affectedDolibarrProductIds)) . ")";
                // Invariant §14 : même portée que le mapping, aucun filtre à getStoreId() == 0.
                $sqlInventory .= $storeScopeSql;
                $resqlInventory = $this->db->query($sqlInventory);
                if (!$resqlInventory) {
                    $this->db->rollback();
                    $transactionOpened = false;
                    $this->log($logPrefix . "suppression des inventory items en échec : " . $this->db->lasterror(), LOG_ERR);
                    return $this->refuseGoneCleanup($request, 'delete');
                }
                $inventoryRowsDeleted = (int) $this->db->affected_rows($resqlInventory);
            }

            $this->db->commit();
            $transactionOpened = false;

            $this->log($logPrefix . "produit Shopify introuvable (confirmé par lecture), mapping supprimé - source=" . $sourceLabel
                . ", produit Dolibarr=" . $dolibarrProductId . ", shopifyProductId=" . $shopifyProductIdNumeric
                . ", boutique=" . $storeId . ", lignes de mapping=" . $mappingRowsDeleted
                . ", lignes d'inventaire=" . $inventoryRowsDeleted
                . " - le produit sera retrouvé par SKU ou recréé à la prochaine synchronisation", LOG_WARNING);
            return self::GONE_CLEANUP_CLEANED;
        } catch (\Throwable $e) {
            if ($transactionOpened) {
                $this->db->rollback();
            }
            $this->log($logPrefix . "erreur inattendue (aucune suppression conservée) : " . $e->getMessage(), LOG_ERR);
            return $this->refuseGoneCleanup($request, 'delete');
        }
    }

    /**
     * Factorized method to get product variants for a given parent product
     * Used by both importProducts() and importProductsManual()
     *
     * @param int $parentProductId Parent product ID
     * @return array Array of Product objects (variants)
     */
    private function getProductVariants($parentProductId)
    {
        $variants = [];
        
        // Use same SQL query as in importProducts() to ensure consistency
        $sql_variants = "SELECT DISTINCT p.*
                FROM " . MAIN_DB_PREFIX . "product p
                INNER JOIN " . MAIN_DB_PREFIX . "product_attribute_combination pac ON p.rowid = pac.fk_product_child
                WHERE pac.fk_product_parent = ?
                ORDER BY p.rowid";

        $variantResult = SqlUtils::executeQuery($this->db, $sql_variants, "getting variant products", true, [(int)$parentProductId]);
        
        if ($variantResult) {
            while ($variantData = $this->db->fetch_object($variantResult)) {
                if (!empty($variantData->rowid)) {
                    $this->log("Processing variant: " . $variantData->ref . " (ID: " . $variantData->rowid . ", tosell: " . $variantData->tosell . ")", LOG_DEBUG);

                    // Always use official Product object for variants
                    $variantProduct = new Product($this->db);
                    $fetchResult = $variantProduct->fetch($variantData->rowid);

                    if ($fetchResult > 0) {
                        $this->log("Variant fetched successfully - ID: " . $variantProduct->id . ", status: " . $variantProduct->status . ", ref: " . $variantProduct->ref, LOG_DEBUG);
                        $variants[] = $variantProduct;
                    } else {
                        $this->log("Failed to fetch variant ID: " . $variantData->rowid, LOG_ERR);
                    }
                } else {
                    $this->log("Variant has no rowid set: " . $variantData->ref, LOG_WARNING);
                }
            }
            $this->db->free($variantResult);
        }
        
        return $variants;
    }

    /**
     * Manual product synchronization with transaction handling and factorized logic
     *
     * @param array $productIds Array of product IDs to synchronize
     * @return int Number of products synchronized, -1 on error
     */
    public function importProductsManual($productIds = [])
    {
        $this->log("Starting manual product import using unified logic with transactions", LOG_INFO);
        $this->productRefusals = [];
        $this->resetGoneCleanupRunState();
        // 2.6.9 : plafonds et état de réconciliation « variante - média » remis à zéro par passage.
        $this->resetVariantMediaCycleState();
        // Task 2.5 : vider le cache d'images en début de cycle batch
        // (évite contamination inter-produits si la même instance est réutilisée)
        $this->clearImagesCache();

        if (empty($productIds)) {
            $this->log("No product IDs provided for manual synchronization", LOG_WARNING);
            return 0;
        }
        
        $this->log("Manual sync for " . count($productIds) . " product(s): " . implode(', ', $productIds), LOG_INFO);
        
        $numSynced = 0;
        $processedProducts = [];
        
        // Begin database transaction
        $this->db->begin();
        
        try {
            // Step 1: Process each parent product and its variants
            foreach ($productIds as $productId) {
                // Load parent product
                $parentProduct = new Product($this->db);
                $result = $parentProduct->fetch($productId);
                
                if ($result <= 0) {
                    $this->log("Failed to load product ID: " . $productId, LOG_ERR);
                    continue;
                }
                
                $this->log("Processing parent product: " . $parentProduct->ref . " (ID: " . $productId . ")", LOG_INFO);
                $this->log("DEBUG - Parent product type: " . ($parentProduct->type ?? 'undefined') . " (0=product, 1=service)", LOG_DEBUG);
                
                // Get variants using factorized method
                $variants = $this->getProductVariants($productId);
                $this->log("Found " . count($variants) . " variants for product " . $parentProduct->ref, LOG_DEBUG);
                
                // Synchronize the product (parent + variants)
                $syncResult = $this->syncProduct($parentProduct, $variants, '', true);
                if ($syncResult) {
                    $numSynced++;
                    $this->log("Successfully synchronized product: " . $parentProduct->ref, LOG_INFO);
                } else {
                    $this->log("Failed to synchronize product: " . $parentProduct->ref, LOG_WARNING);
                }

                // CRITICAL FIX v2.0.33: Always add product to processedProducts for image synchronization
                // Even if syncProduct returns true without changes (skipped products)
                // This ensures images are synchronized independently of product data changes
                $processedProducts[] = [
                    'product' => $parentProduct,
                    'variants' => $variants,
                    // 2.6.7 (H1) : un produit REFUSÉ par syncProduct() (refus consigné : G0, G1-G3, refus local de prepareProductData())
                    // ne reçoit PAS l'étape images (sinon un refus « rien envoyé » remplacerait quand même les médias du produit Shopify mappé).
                    'refused' => isset($this->productRefusals[(string) $parentProduct->ref]),
                ];
            }
            
            // Story 53-5 (site 3b, 2/2) : gate images export via SyncFlowPolicy (remplace la
            // lecture directe de $this->config->sync_product_images)
            // Step 2: Synchronize images for all successfully processed products (if enabled)
            if ($this->isExportFlowAllowed(SyncFlowPolicy::FLOW_IMAGES)) {
                $this->log("Starting image synchronization for " . count($processedProducts) . " products", LOG_INFO);
                
                foreach ($processedProducts as $parentProductData) {
                    try {
                        if (!empty($parentProductData['refused'])) {
                            $this->log("ImportProducts::importProductsManual - images non envoyées pour " . $parentProductData['product']->ref . " : produit refusé par syncProduct()", LOG_INFO);
                            continue;
                        }
                        if (!empty($parentProductData['variants'])) {
                            $this->syncProductAllImages($parentProductData['product'], $parentProductData['variants']);
                        } else {
                            $this->syncProductAllImages($parentProductData['product']);
                        }
                        $this->log("Images synchronized for product: " . $parentProductData['product']->ref, LOG_DEBUG);
                    } catch (Exception $e) {
                        $this->log("Error syncing images for product " . $parentProductData['product']->ref . ": " . $e->getMessage(), LOG_ERR);
                        // Continue with next product instead of failing entire image sync
                    }
                }
            } else {
                $this->log("Image synchronization is disabled. Skipping all product images.", LOG_INFO);
            }

            // Batch update collections with all pending product assignments (v2.0.33)
            // This was missing in manual sync but present in CRON sync (line 356-360)
            if (!empty($this->pendingCollectionAssignments)) {
                $this->log("Updating collections with batched products...", LOG_INFO);
                $this->batchUpdateCollections();
            }

            // Commit transaction if we reach here
            $this->db->commit();
            $this->log("Manual import transaction committed successfully", LOG_INFO);
            // 2.6.3 : nettoyages de mapping « produit Shopify supprimé » empilés pendant la transaction, exécutés maintenant
            // (profondeur 0 : le DELETE a sa propre transaction, jamais imbriquée dans celle-ci).
            $this->drainDeferredGoneCleanups();
            // 2.6.9 : etat de reconciliation ecrit apres le commit, hors transaction.
            $this->persistVariantMediaState();
            
        } catch (\Throwable $e) {
            // Rollback transaction on any error
            $this->db->rollback();
            $this->log("Exception during manual import, transaction rolled back: " . $e->getMessage(), LOG_ERR);
            $this->error = "Exception during manual synchronization: " . $e->getMessage();
            // 2.6.3 : demandes empilées avant l'échec exécutées quand même (le produit est confirmé supprimé côté Shopify).
            $this->drainDeferredGoneCleanups();
            // 2.6.9 : écrit aussi après un rollback.
            $this->persistVariantMediaState();
            return -1;
        }
        
        $this->log("Manual import completed: " . $numSynced . "/" . count($productIds) . " products synchronized", LOG_INFO);
        return $numSynced;
    }


    /**
     * Get Shopify variant ID from mapping table
     *
     * @param int $dolibarrProductId Dolibarr product ID
     * @return string|null Shopify variant ID or null if not found
     */
    private function getShopifyVariantId($dolibarrProductId)
    {
        $sql = "SELECT shopifyVariantId FROM " . MAIN_DB_PREFIX . $this->table_element;
        $sql .= " WHERE fk_product = " . (int)$dolibarrProductId;
        $sql .= " AND entity = " . (int)$this->entity;
        $sql .= " AND shopifyVariantId IS NOT NULL AND shopifyVariantId != ''";

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("Error querying Shopify variant ID for Dolibarr product " . $dolibarrProductId . ": " . $this->db->lasterror(), LOG_ERR);
            return null;
        }

        if ($this->db->num_rows($resql) > 0) {
            $obj = $this->db->fetch_object($resql);
            $this->db->free($resql);
            return $obj->shopifyVariantId;
        }

        $this->db->free($resql);
        return null;
    }

    /**
     * Check if a product is a variant (child product) of another product
     *
     * @param int $productId Dolibarr product ID
     * @return bool True if the product is a variant (has a parent), false if it's a parent or standalone product
     */
    private function isProductVariant($productId)
    {
        // Check if this product is referenced as a child in product_attribute_combination
        $sql = "SELECT COUNT(*) as count 
                FROM " . MAIN_DB_PREFIX . "product_attribute_combination 
                WHERE fk_product_child = ?";
        
        $result = SqlUtils::executeQuery($this->db, $sql, "checking if product is variant", true, [(int)$productId]);
        
        if ($result) {
            $row = $this->db->fetch_object($result);
            $this->db->free($result);
            
            $isVariant = ($row->count > 0);
            $this->log("Product ID " . $productId . " variant check: " . ($isVariant ? "IS a variant" : "NOT a variant"), LOG_DEBUG);
            
            return $isVariant;
        }
        
        $this->log("Failed to check variant status for product ID " . $productId, LOG_WARNING);
        return false;
    }

    // ==========================================================
    // COLLECTIONS MANAGEMENT - Added in v2.0.26
    // ==========================================================

    /**
     * Get product categories from Dolibarr
     *
     * @param Product $dolProduct Dolibarr product object
     * @return array Array of categories with id, label, and parent_id
     * @since 2.0.26
     */
    // 2.6.3 : visibilité élargie (private -> protected) pour les tests de la chaîne réelle collecte -> lot (sous-classe / mock qui
    // substitue ces deux lectures de catégories et de collections ; précédent : collectProductForCollections(), hotfix 2.6.2).
    protected function getProductCategories($dolProduct)
    {
        $categories = [];

        // Story 57-7 (Task 3) : LEFT JOIN ecm_files SUPPRIMÉ. Ses colonnes (image_filename/
        // image_filepath) étaient mortes en aval (0 usage, cf. getOrCreateShopifyCollection())
        // — Categorie::add_photo() n'indexe JAMAIS dans ecm_files (vérifié : 0 résultat sur
        // `grep addFileIntoDatabaseIndex categories/`), donc ce JOIN ne ramenait déjà rien en
        // pratique. Le retrait supprime aussi un risque de LIGNES DUPLIQUÉES : ce JOIN n'avait
        // ni LIMIT ni agrégat, donc une catégorie à N images sur ecm_files (backfill manuel via
        // ecm/index_auto.php par exemple) aurait fait sortir la même catégorie N fois.
        $sql = "SELECT c.rowid, c.label, c.description, c.fk_parent
                FROM " . MAIN_DB_PREFIX . "categorie c
                INNER JOIN " . MAIN_DB_PREFIX . "categorie_product cp ON c.rowid = cp.fk_categorie
                WHERE cp.fk_product = " . (int)$dolProduct->id . "
                AND c.entity = " . (int)$this->entity . "
                AND c.type = 0";  // Type 0 = product categories

        // Exclude the parent category (dolibarr_procate) from sync - it's only a container
        if (!empty($this->config->dolibarr_procate)) {
            $sql .= " AND c.rowid != " . (int)$this->config->dolibarr_procate;
        }

        try {
            $result = SqlUtils::executeQuery($this->db, $sql, "getting product categories for " . $dolProduct->ref);

            $allCategories = [];
            while ($row = $this->db->fetch_array($result)) {
                $allCategories[] = [
                    'id' => $row['rowid'],
                    'label' => $row['label'],
                    'description' => $row['description'],
                    'parent_id' => $row['fk_parent']
                ];
            }

            $this->db->free($result);

            // FIX Bug #2 v2.1.1: Filter categories to only include those within dolibarr_procate tree
            // This prevents creating collections for categories outside the configured Shopify category
            if (!empty($this->config->dolibarr_procate)) {
                $filteredCategories = [];
                foreach ($allCategories as $category) {
                    if ($this->isCategoryInTree($category['id'], $this->config->dolibarr_procate)) {
                        $filteredCategories[] = $category;
                    } else {
                        $this->log("Excluding category " . $category['label'] . " (ID: " . $category['id'] . ") - not in dolibarr_procate tree (ID: " . $this->config->dolibarr_procate . ")", LOG_DEBUG);
                    }
                }
                $categories = $filteredCategories;
            } else {
                $categories = $allCategories;
            }

            $logMessage = "Found " . count($categories) . " categories for product " . $dolProduct->ref;
            if (!empty($this->config->dolibarr_procate)) {
                $logMessage .= " (filtered from " . count($allCategories) . " total categories - only those in tree ID " . $this->config->dolibarr_procate . ")";
            }
            $this->log($logMessage, LOG_DEBUG);

            // If parent categories option is enabled, add parent categories
            if (!empty($this->config->include_parent_categories) && $this->config->include_parent_categories == 1) {
                $categories = $this->addParentCategories($categories, $dolProduct->ref);
            }

        } catch (Exception $e) {
            $this->log("Error getting product categories for " . $dolProduct->ref . ": " . $e->getMessage(), LOG_ERR);
        }

        return $categories;
    }

    /**
     * Add parent categories to the categories list recursively
     *
     * @param array $categories Current categories array
     * @param string $productRef Product reference for logging
     * @return array Extended categories array with parents
     * @since 2.0.34
     */
    private function addParentCategories($categories, $productRef)
    {
        $this->log("Adding parent categories for product " . $productRef, LOG_DEBUG);

        $allCategories = $categories;
        $processedIds = [];

        // Create a map of existing categories to avoid duplicates
        foreach ($categories as $category) {
            $processedIds[$category['id']] = true;
        }

        // Collect all parent IDs that need to be processed
        $parentIds = [];
        foreach ($categories as $category) {
            if (!empty($category['parent_id']) && !isset($processedIds[$category['parent_id']])) {
                $parentIds[] = (int)$category['parent_id'];
            }
        }

        // Process parent categories level by level
        while (!empty($parentIds)) {
            $currentParentIds = array_unique($parentIds);
            $parentIds = []; // Reset for next level

            if (!empty($currentParentIds)) {
                // Story 57-7 (Task 3) : LEFT JOIN ecm_files supprimé — même raison que
                // getProductCategories() (colonnes mortes + risque de lignes dupliquées).
                $sql = "SELECT c.rowid, c.label, c.description, c.fk_parent
                        FROM " . MAIN_DB_PREFIX . "categorie c
                        WHERE c.rowid IN (" . implode(',', $currentParentIds) . ")
                        AND c.entity = " . (int)$this->entity . "
                        AND c.type = 0";  // Type 0 = product categories

                // Exclude the parent category (dolibarr_procate) from sync
                if (!empty($this->config->dolibarr_procate)) {
                    $sql .= " AND c.rowid != " . (int)$this->config->dolibarr_procate;
                }

                try {
                    $result = SqlUtils::executeQuery($this->db, $sql, "getting parent categories for " . $productRef);

                    while ($row = $this->db->fetch_array($result)) {
                        if (!isset($processedIds[$row['rowid']])) {
                            $parentCategory = [
                                'id' => $row['rowid'],
                                'label' => $row['label'],
                                'description' => $row['description'],
                                'parent_id' => $row['fk_parent']
                            ];

                            $allCategories[] = $parentCategory;
                            $processedIds[$row['rowid']] = true;

                            $this->log("Added parent category: " . $row['label'] . " (ID: " . $row['rowid'] . ")", LOG_DEBUG);

                            // Add the parent's parent to next level if it exists and hasn't been processed
                            if (!empty($row['fk_parent']) && !isset($processedIds[$row['fk_parent']])) {
                                $parentIds[] = (int)$row['fk_parent'];
                            }
                        }
                    }

                    $this->db->free($result);

                } catch (Exception $e) {
                    $this->log("Error getting parent categories for " . $productRef . ": " . $e->getMessage(), LOG_ERR);
                    break; // Stop processing on error
                }
            }
        }

        $addedCount = count($allCategories) - count($categories);
        if ($addedCount > 0) {
            $this->log("Added " . $addedCount . " parent categories for product " . $productRef . " (total: " . count($allCategories) . ")", LOG_INFO);
        }

        return $allCategories;
    }

    /**
     * Get or create Shopify collection from Dolibarr category with mapping support
     *
     * @param int $categoryId Dolibarr category ID
     * @param string $categoryLabel Category name from Dolibarr
     * @return string|null Shopify collection ID (numeric) or null on error
     * @since 2.0.26
     */
    // 2.6.3 : visibilité élargie (private -> protected), même raison que getProductCategories().
    protected function getOrCreateShopifyCollection($categoryData)
    {
        // Extract category information
        // Story 57-7 (Task 3) : $categoryImageFilename/$categoryImageFilepath (image_filename/
        // image_filepath) retirés — 0 usage en aval (l'image de collection est désormais
        // résolue par DolibarrDirectFileResolver dans uploadCategoryImageToCollection(), pas
        // depuis les colonnes ecm_files de ce tableau).
        $categoryId = $categoryData['id'];
        $categoryLabel = $categoryData['label'];
        $categoryDescription = $categoryData['description'] ?? '';

        // Check local cache first
        // Story 66-4 : le cache est statique (partage entre boutiques dans un meme process) -> la boutique
        // fait partie de la cle (sinon la boutique n°2 recevrait l'ID de collection de la n°1).
        $cacheKey = (int) $this->shopifyApi->getStoreId() . '_' . $categoryId . '_' . $categoryLabel;
        if (isset(self::$collectionsCache[$cacheKey])) {
            $this->log("Using cached collection ID for: " . $categoryLabel, LOG_DEBUG);
            return self::$collectionsCache[$cacheKey];
        }

        try {
            // Check if mapping already exists
            $mapping = $this->collectionsUtils->getMappingByCategoryId($categoryId);
            
            if ($mapping && !empty($mapping['shopify_collection_id'])) {
                // Mapping exists - verify collection still exists in Shopify
                $existing = $this->shopifyApi->getCollectionById($mapping['shopify_collection_id']);
                
                if ($existing && !empty($existing->title)) {
                    $collectionId = $mapping['shopify_collection_id'];
                    $this->log("Using mapped collection: " . $categoryLabel . " (ID: " . $collectionId . ")", LOG_DEBUG);
                    
                    // Update mapping if label changed
                    if ($mapping['dolibarr_category_label'] !== $categoryLabel || 
                        $mapping['shopify_collection_title'] !== $categoryLabel) {
                        $this->collectionsUtils->createOrUpdateMapping(
                            $categoryId, 
                            $categoryLabel, 
                            $collectionId,
                            'gid://shopify/Collection/' . $collectionId,
                            $categoryLabel,
                            // Review externe 51-2 H1 : préserver la direction persistée (une collection
                            // adoptée 'external_managed' ne doit pas redevenir 'dol_to_shop' au premier
                            // changement de label — createOrUpdateMapping force sinon la valeur par défaut)
                            !empty($mapping['sync_direction']) ? $mapping['sync_direction'] : 'dol_to_shop'
                        );
                        $this->log("Updated mapping for changed category label: " . $categoryLabel, LOG_INFO);
                    }

                    // Review externe 51-2 H1 : la garde "collection adoptée pilotée par règles/sources"
                    // doit tenir au-delà du premier run. Le caractère smart est PERSISTÉ dans le mapping
                    // (sync_direction='external_managed', posé au moment de l'adoption par titre) : on
                    // adopte le mapping (tagging produits gardé par ailleurs via isSmartCollection dans
                    // collectionAddProducts) mais on n'écrase JAMAIS description/image ni ne force la
                    // publication d'une collection gérée par le marchand — à CHAQUE run, sans appel API.
                    // Story 66-7 (T5) : avant 2.6.1, une collection MANUELLE portant une
                    // CollectionConditionsSource sans condition était classée SMART à tort, et le
                    // mapping persisté 'external_managed' — la garde ci-dessous la gelait alors à
                    // jamais. On requalifie donc, sur PREUVE seulement ('manual' certain, jamais
                    // sur un détail indisponible) : 1 appel par collection, par process et par
                    // boutique. Une collection réellement automatique reste 'external_managed'.
                    if (($mapping['sync_direction'] ?? '') === 'external_managed'
                        && $this->requalifyExternalManagedMapping($collectionId) === 'manual') {
                        $this->collectionsUtils->createOrUpdateMapping(
                            $categoryId,
                            $categoryLabel,
                            $collectionId,
                            'gid://shopify/Collection/' . $collectionId,
                            $categoryLabel,
                            'dol_to_shop'
                        );
                        $mapping['sync_direction'] = 'dol_to_shop';
                        $this->log("Mapped collection " . $categoryLabel . " (ID: " . $collectionId . ") n'est plus classée automatique (aucune condition) — mapping requalifié external_managed -> dol_to_shop", LOG_INFO);
                    }

                    if (($mapping['sync_direction'] ?? '') === 'external_managed') {
                        $this->log("Mapped collection " . $categoryLabel . " (ID: " . $collectionId . ") is externally managed (rules/sources) — skipping description/image/publish", LOG_DEBUG);
                        self::$collectionsCache[$cacheKey] = $collectionId;
                        return $collectionId;
                    }

                    // Update existing mapped collection with description and image if they have changed
                    $updateData = [];

                    // Add description if available
                    if (!empty($categoryDescription)) {
                        $updateData['descriptionHtml'] = htmlspecialchars($categoryDescription, ENT_QUOTES, 'UTF-8');
                    }

                    // Update collection only if there's description to update
                    if (!empty($updateData)) {
                        $updateData['title'] = $categoryLabel; // Keep the same title
                        $updateResponse = $this->shopifyApi->updateCollection($collectionId, $updateData);

                        if (!empty($updateResponse->data->collectionUpdate->userErrors)) {
                            $this->log("Failed to update mapped collection " . $categoryLabel . ": " . json_encode($updateResponse->data->collectionUpdate->userErrors), LOG_WARNING);
                        } else {
                            $this->log("Updated mapped collection " . $categoryLabel . " with description", LOG_INFO);
                        }
                    }

                    // Handle image upload separately using staged upload process
                    // Story 66-4 : image === null (propriete presente) = collection sans image cote Shopify.
                    $shopifyCollectionHasImage = property_exists($existing, 'image') ? ($existing->image !== null) : null;
                    $this->uploadCategoryImageToCollection($collectionId, $categoryId, $categoryLabel, $shopifyCollectionHasImage);

                    // Publish mapped collection to configured sales channels
                    $collectionGid = 'gid://shopify/Collection/' . $collectionId;
                    $this->publishCollectionToConfiguredChannels($collectionGid, $categoryLabel);

                    // Cache the result
                    self::$collectionsCache[$cacheKey] = $collectionId;
                    return $collectionId;
                } else {
                    // Collection no longer exists in Shopify - mark mapping as deleted
                    $this->collectionsUtils->markAsDeleted($mapping['rowid']);
                    $this->log("Marked mapping as deleted - collection no longer exists: " . $categoryLabel, LOG_WARNING);
                }
            }

            // Search for existing collection by title (fallback)
            $existing = $this->shopifyApi->findCollectionByTitle($categoryLabel);

            if ($existing && !empty($existing->legacyResourceId)) {
                $collectionId = $existing->legacyResourceId;
                $collectionGid = 'gid://shopify/Collection/' . $collectionId;
                
                $this->log("Found existing collection by title: " . $categoryLabel . " (ID: " . $collectionId . ")", LOG_DEBUG);
                
                // Create or update mapping
                $mappingId = $this->collectionsUtils->createOrUpdateMapping(
                    $categoryId, 
                    $categoryLabel, 
                    $collectionId,
                    $collectionGid,
                    $categoryLabel
                );
                
                if ($mappingId) {
                    $this->log("Created/updated mapping for existing collection: " . $categoryLabel, LOG_INFO);
                }

                // Story 51-2 (Code Review MEDIUM) : une collection ADOPTÉE via findCollectionByTitle()
                // (pas créée par le module) peut être pilotée par des règles (ruleSet) ou le nouveau
                // modèle Collection.sources (SMART). Écraser sa descriptionHtml ou forcer sa
                // republication sur les canaux configurés serait une modification métier non voulue
                // d'une collection dont le module ne fait qu'adopter le mapping. Une collection
                // réellement CRÉÉE par le module (branche else ci-dessous, ID venant de
                // collectionCreate()) reste modifiable normalement — pas de garde sur ce chemin.
                // 1 appel API (isSmartCollection) volontairement limité à ce chemin d'adoption par
                // titre, pas ajouté au chemin "déjà mappée" ci-dessus (perf du cas majoritaire).
                // Review 4 couches 66-7 (MEDIUM-1) : à l'ADOPTION, une CollectionConditionsSource dont
                // les conditions n'ont pas pu être lues (détail des sources refusé par Shopify) est
                // peut-être automatique : on gèle comme avant 66-7 (external_managed), SANS en faire
                // un classement SMART — isSmartCollection() et la règle d'ajout de produits restent
                // inchangées, et la requalification T5 ne touche jamais un `unknown`.
                $adoptedClassification = $this->shopifyApi->classifyCollection($collectionId);
                $isAdoptedSmartCollection = ($adoptedClassification['kind'] === 'smart')
                    || !empty($adoptedClassification['undetailedConditionsSource']);

                if ($isAdoptedSmartCollection) {
                    // Review post-fix (Edge Case Hunter MEDIUM) : l'upload d'image est AUSSI
                    // gardé — uploadCategoryImageToCollection() exécute une mutation
                    // collectionUpdate qui écraserait l'image de la collection adoptée, en
                    // contradiction avec « adoption sans modification ».
                    // Review externe 51-2 H1 : PERSISTER le caractère smart dans le mapping
                    // (sync_direction='external_managed') pour que la garde tienne aux runs
                    // suivants (chemin "déjà mappée"), sans appel API supplémentaire.
                    $this->collectionsUtils->createOrUpdateMapping(
                        $categoryId,
                        $categoryLabel,
                        $collectionId,
                        $collectionGid,
                        $categoryLabel,
                        'external_managed'
                    );
                    $this->log("Collection " . $categoryLabel . " (ID: " . $collectionId . ") pilotée par règles/sources — adoption sans modification (descriptionHtml, image et publication non forcées)", LOG_INFO);
                } else {
                    // Update existing collection with description and image if they have changed
                    $updateData = [];

                    // Add description if available and different
                    if (!empty($categoryDescription)) {
                        $updateData['descriptionHtml'] = htmlspecialchars($categoryDescription, ENT_QUOTES, 'UTF-8');
                    }

                    // Update collection only if there's description to update
                    if (!empty($updateData)) {
                        $updateData['title'] = $categoryLabel; // Keep the same title
                        $updateResponse = $this->shopifyApi->updateCollection($collectionId, $updateData);

                        if (!empty($updateResponse->data->collectionUpdate->userErrors)) {
                            $this->log("Failed to update existing collection " . $categoryLabel . ": " . json_encode($updateResponse->data->collectionUpdate->userErrors), LOG_WARNING);
                        } else {
                            $this->log("Updated existing collection " . $categoryLabel . " with description", LOG_INFO);
                        }
                    }

                    // Handle image upload separately using staged upload process
                    $this->uploadCategoryImageToCollection($collectionId, $categoryId, $categoryLabel);

                    // Publish existing collection to configured sales channels
                    $this->publishCollectionToConfiguredChannels($collectionGid, $categoryLabel);
                }

            } else {
                // Create new collection with enhanced data
                $collectionData = [
                    'title' => $categoryLabel,
                    'sortOrder' => 'BEST_SELLING'
                ];

                // Add description if available
                if (!empty($categoryDescription)) {
                    $collectionData['descriptionHtml'] = htmlspecialchars($categoryDescription, ENT_QUOTES, 'UTF-8');
                }

                $response = $this->shopifyApi->collectionCreate($collectionData);

                if (!empty($response->data->collectionCreate->userErrors)) {
                    $errors = $response->data->collectionCreate->userErrors;
                    $this->log("Error creating collection " . $categoryLabel . ": " . json_encode($errors), LOG_ERR);
                    return null;
                }

                $collection = $response->data->collectionCreate->collection;
                $collectionId = $collection->legacyResourceId;
                $collectionGid = $collection->id;
                
                $this->log("Created new collection: " . $categoryLabel . " (ID: " . $collectionId . ")", LOG_INFO);

                // Create mapping for new collection
                $mappingId = $this->collectionsUtils->createOrUpdateMapping(
                    $categoryId,
                    $categoryLabel,
                    $collectionId,
                    $collectionGid,
                    $categoryLabel
                );

                if ($mappingId) {
                    $this->log("Created mapping for new collection: " . $categoryLabel, LOG_INFO);
                } else {
                    $this->log("Warning: Failed to create mapping for new collection: " . $categoryLabel, LOG_WARNING);
                }

                // Handle image upload separately using staged upload process
                $this->uploadCategoryImageToCollection($collectionId, $categoryId, $categoryLabel);

                // Publish collection to configured sales channels
                $this->publishCollectionToConfiguredChannels($collectionGid, $categoryLabel);
            }

            // Cache the result
            self::$collectionsCache[$cacheKey] = $collectionId;
            return $collectionId;

        } catch (Exception $e) {
            $this->log("Exception in getOrCreateShopifyCollection for " . $categoryLabel . ": " . $e->getMessage(), LOG_ERR);
            return null;
        }
    }

    /**
     * Prepare collections for product based on Dolibarr categories
     *
     * @param Product $dolProduct Dolibarr product object
     * @return array Array of collection GIDs for productSet mutation
     * @since 2.0.26
     */
    private function prepareProductCollections($dolProduct)
    {
        // Story 53-5 (site 3c, 1/3) : gate collections export via SyncFlowPolicy (la dérivation
        // encapsule DÉJÀ le gate SYNC_PRODUCT_COLLECTIONS + le mapping direction)
        if (!$this->isExportFlowAllowed(SyncFlowPolicy::FLOW_COLLECTIONS)) {
            $this->log("Collections synchronization is disabled", LOG_DEBUG);
            return [];
        }

        $categories = $this->getProductCategories($dolProduct);
        $collectionsToJoin = [];

        foreach ($categories as $category) {
            $collectionId = $this->getOrCreateShopifyCollection($category);

            if ($collectionId) {
                $collectionsToJoin[] = 'gid://shopify/Collection/' . $collectionId;
                $this->log("Will add product " . $dolProduct->ref . " to collection: " . $category['label'] . " (ID: " . $collectionId . ")", LOG_DEBUG);
            }
        }

        if (!empty($collectionsToJoin)) {
            $this->log("Product " . $dolProduct->ref . " will be added to " . count($collectionsToJoin) . " collections", LOG_INFO);
        } else {
            $this->log("No collections found or created for product " . $dolProduct->ref, LOG_DEBUG);
        }

        return $collectionsToJoin;
    }


    /**
     * Collect product for collections batch processing (v2.0.26)
     *
     * @param Product $dolProduct Dolibarr product object
     * @param string $shopifyProductId Shopify product ID
     * @return bool Success status
     * @since 2.0.26
     */
    // Hotfix 2.6.2 : visibilité élargie (private -> protected) pour les tests (sous-classe qui substitue ce point d'appel).
    protected function collectProductForCollections($dolProduct, $shopifyProductId)
    {
        // Story 53-5 (site 3c, 2/3) : gate collections export via SyncFlowPolicy (la dérivation
        // encapsule DÉJÀ le gate SYNC_PRODUCT_COLLECTIONS + le mapping direction)
        if (!$this->isExportFlowAllowed(SyncFlowPolicy::FLOW_COLLECTIONS)) {
            $this->log("Collections sync is disabled or direction not allowed for export", LOG_DEBUG);
            return true; // Not an error, just not configured
        }

        // IMPORTANT: Only add parent products to collections, not variants
        // In Shopify, collections work at the product level, and all variants inherit collection membership
        if ($this->isProductVariant($dolProduct->id)) {
            $this->log("Skipping variant " . $dolProduct->ref . " for collections (only parent products are added to collections)", LOG_DEBUG);
            return true; // Skip variants - this is normal behavior
        }

        $this->log("Collecting PARENT product for batch collection assignment: " . $dolProduct->ref . " (Shopify ID: " . $shopifyProductId . ")", LOG_DEBUG);

        $categories = $this->getProductCategories($dolProduct);
        
        if (empty($categories)) {
            $this->log("No categories found for product " . $dolProduct->ref, LOG_DEBUG);
            return true;
        }

        // Collect associations for batch processing
        foreach ($categories as $category) {
            $collectionId = $this->getOrCreateShopifyCollection($category);
            
            if ($collectionId) {
                // Add to pending assignments
                if (!isset($this->pendingCollectionAssignments[$collectionId])) {
                    $this->pendingCollectionAssignments[$collectionId] = [];
                }
                $this->pendingCollectionAssignments[$collectionId][] = $shopifyProductId;
                
                $this->log("Collected product " . $dolProduct->ref . " for collection: " . $category['label'] . " (ID: " . $collectionId . ")", LOG_DEBUG);
            }
        }

        return true;
    }

    /**
     * Story 66-7 (T5) : classement d'une collection dont le mapping est 'external_managed',
     * mémorisé par process et par boutique (le cache statique est partagé entre boutiques dans un
     * même process : la boutique fait partie de la clé).
     *
     * @param string $collectionId Collection ID (legacy resource ID)
     * @return string 'smart'|'manual'|'unknown'
     */
    private function requalifyExternalManagedMapping($collectionId)
    {
        $cacheKey = (int) $this->shopifyApi->getStoreId() . '_' . $collectionId;
        if (!isset(self::$externalManagedKindCache[$cacheKey])) {
            try {
                self::$externalManagedKindCache[$cacheKey] = $this->shopifyApi->getCollectionKind($collectionId);
            } catch (\Throwable $e) {
                $this->log("Requalification external_managed impossible pour la collection " . $collectionId . ": " . $e->getMessage(), LOG_WARNING);
                self::$externalManagedKindCache[$cacheKey] = 'unknown';
            }
        }

        return self::$externalManagedKindCache[$cacheKey];
    }

    /**
     * Story 66-7 (T3/T4) : interprète la réponse de ShopifyApi::collectionAddProducts() sans
     * jamais prendre « aucune userError » pour un succès.
     *
     * - 'skipped' : marqueur `skipped` posé par collectionAddProducts() (collection automatique,
     *   AUCUN appel émis) — WARNING, compté à part ;
     * - 'automatic_refused' : userErrors évoquant une collection automatique — WARNING
     *   field+message + message explicite, compté à part, pas de retry via collectionUpdate ;
     * - 'error' : toute autre userError — WARNING field+message ;
     * - 'added' : seul cas qui compte comme rattachement réussi.
     *
     * @param object $response       Réponse GraphQL (ou factice)
     * @param string $collectionId   Collection ID
     * @param string $collectionLabel Libellé pour le journal (nom de catégorie ou ID)
     * @param int    $productsCount  Nombre de produits visés
     * @return string 'added'|'skipped'|'unreadable'|'automatic_refused'|'error'
     */
    private function classifyCollectionAddResponse($response, $collectionId, $collectionLabel, $productsCount)
    {
        $payload = is_object($response) ? ($response->data->collectionAddProducts ?? null) : null;

        // 2.6.3 (collections-appel-avant-nettoyage-id-mort, HIGH-1) : des `errors` de premier niveau (throttle final, identifiant rejeté
        // à la racine) ou l'absence de payload `collectionAddProducts` ne sont JAMAIS un succès. Les réponses factices de
        // collectionAddProducts() (skipped, « déjà dans la collection ») portent toujours ce payload : leur classement ne change pas.
        $rootErrors = is_object($response) && !empty($response->errors);
        if ($rootErrors || !is_object($payload)) {
            $this->log("ImportProducts::classifyCollectionAddResponse - Collection " . $collectionLabel . " (ID: " . $collectionId . ") : réponse sans résultat exploitable"
                . ($rootErrors ? " (errors: " . substr((string) json_encode($response->errors), 0, 300) . ")" : " (payload collectionAddProducts absent)")
                . ", lot compté en erreur (" . $productsCount . " produit(s) NON ajouté(s))", LOG_WARNING);
            return 'error';
        }

        if (!empty($payload->skipped) && $payload->skipped === ShopifyApi::COLLECTION_ADD_SKIPPED_UNREADABLE) {
            $this->collectionsDetailUnreadableIds[(string) $collectionId] = true;
            $this->collectionsDetailUnreadableCount = count($this->collectionsDetailUnreadableIds);
            $this->log("Collection " . $collectionLabel . " (ID: " . $collectionId . ") ignorée : détail des conditions illisible, le module n'y ajoute pas de produits par prudence (" . $productsCount . " produit(s) NON ajouté(s))", LOG_WARNING);
            return 'unreadable';
        }

        if (!empty($payload->skipped)) {
            $this->registerAutomaticCollectionSkipped($collectionId);
            $this->log("Collection " . $collectionLabel . " (ID: " . $collectionId . ") ignorée : collection gérée par des conditions dans Shopify, le module n'y ajoute pas de produits (" . $productsCount . " produit(s) NON ajouté(s)) — passez la collection en manuelle pour qu'il la remplisse", LOG_WARNING);
            return 'skipped';
        }

        if (!empty($payload->userErrors)) {
            $this->log("Error adding products to collection " . $collectionLabel . " (ID: " . $collectionId . "): " . json_encode($payload->userErrors), LOG_WARNING);
            if (ShopifyApi::userErrorsIndicateSmartCollection($payload->userErrors)) {
                $this->registerAutomaticCollectionRefused($collectionId);
                $this->log("Collection " . $collectionLabel . " (ID: " . $collectionId . ") refusée par Shopify comme collection automatique (" . $productsCount . " produit(s) NON ajouté(s)) — ajoutez une condition ou passez la collection en manuelle", LOG_WARNING);
                return 'automatic_refused';
            }
            return 'error';
        }

        return 'added';
    }

    /**
     * Re-review finale 66-7 : bilan des collections non alimentées, pour les DEUX sorties (réponse
     * ajax de l'écran, sortie du CRON) — une seule source, pour qu'aucune catégorie ne puisse
     * disparaître d'une sortie sans que ça se voie. Les identifiants de collection (jamais de
     * titre) permettent à l'écran de dédupliquer d'un lot ajax à l'autre : les ids sont remis à
     * zéro à chaque lot, une même collection serait sinon recomptée.
     *
     * @return array<string,mixed>
     * @since 2.6.1
     */
    public function getCollectionsReport()
    {
        return [
            'collectionsAutomaticSkipped' => (int) $this->collectionsAutomaticSkippedCount,
            'collectionsAutomaticRefused' => (int) $this->collectionsAutomaticRefusedCount,
            'collectionsDetailUnreadable' => (int) $this->collectionsDetailUnreadableCount,
            'collectionsAutomaticSkippedIds' => array_map('strval', array_keys($this->collectionsAutomaticSkippedIds)),
            'collectionsAutomaticRefusedIds' => array_map('strval', array_keys($this->collectionsAutomaticRefusedIds)),
            'collectionsDetailUnreadableIds' => array_map('strval', array_keys($this->collectionsDetailUnreadableIds)),
        ];
    }

    /**
     * Story 66-7 : compte une collection automatique distincte non alimentée ce cycle.
     *
     * @param string $collectionId Collection ID
     * @return void
     */
    private function registerAutomaticCollectionSkipped($collectionId)
    {
        $this->collectionsAutomaticSkippedIds[(string) $collectionId] = true;
        $this->collectionsAutomaticSkippedCount = count($this->collectionsAutomaticSkippedIds);
    }

    /**
     * Story 66-7 (LOW-5) : compte une collection distincte refusée par Shopify ce cycle.
     *
     * @param string $collectionId Collection ID
     * @return void
     */
    private function registerAutomaticCollectionRefused($collectionId)
    {
        $this->collectionsAutomaticRefusedIds[(string) $collectionId] = true;
        $this->collectionsAutomaticRefusedCount = count($this->collectionsAutomaticRefusedIds);
    }

    /**
     * Retire d'un lot de collection les produits Shopify dont une sonde de l'exécution a confirmé la disparition (verdict `gone`).
     * Normalise comme cleanupGoneShopifyProductMapping() (préfixe `gid://shopify/Product/` retiré, trim) et clé par boutique.
     * Ne lit que des verdicts déjà connus : aucun appel d'API, jamais soumis à l'échéance du cron.
     *
     * @param string|int $collectionId Collection (journal)
     * @param array      $productIds   Identifiants du lot (numériques ou gid)
     * @return array Identifiants conservés (réindexés)
     * @since 2.6.3
     */
    private function filterGoneProductsFromCollectionBatch($collectionId, array $productIds)
    {
        if (empty($this->shopifyExistenceVerdicts)) {
            return array_values($productIds);
        }
        $storeId = $this->getMappingStoreId();
        $kept = array();
        foreach ($productIds as $productId) {
            $shopifyProductIdNumeric = str_replace('gid://shopify/Product/', '', trim((string) $productId));
            $verdictKey = $storeId . ':' . $shopifyProductIdNumeric;
            if ($shopifyProductIdNumeric !== '' && isset($this->shopifyExistenceVerdicts[$verdictKey]) && $this->shopifyExistenceVerdicts[$verdictKey] === 'gone') {
                $this->log("ImportProducts::batchUpdateCollections - produit Shopify " . $shopifyProductIdNumeric
                    . " confirmé disparu, retiré du lot de la collection " . $collectionId, LOG_INFO);
                continue;
            }
            $kept[] = $productId;
        }
        return $kept;
    }

    /**
     * Produit Dolibarr rattaché à un produit Shopify, en lecture seule, avec les mêmes filtres que
     * runGoneCleanupRequest() (formes numérique ET gid, entité, enfants déliés exclus, portée de boutique §14). Plusieurs lignes
     * (enfants / ancien parent) : le PARENT d'abord (`fk_product_parent IS NULL`), puis le plus petit `fk_product`, le DELETE du helper retirant de toute façon toutes les lignes par ID Shopify.
     *
     * @param string $shopifyProductIdNumeric ID Shopify numérique
     * @return int fk_product, 0 si aucune ligne (le helper nettoie par ID Shopify et ne marque `failed` que si > 0)
     * @since 2.6.3
     */
    private function lookupDolibarrProductIdForShopifyProduct($shopifyProductIdNumeric)
    {
        $storeId = $this->getMappingStoreId();
        $storeScopeSql = '';
        if ($storeId > 0) {
            $storeScopeSql = $this->isMappingDefaultStore()
                ? " AND fk_store IN (" . $storeId . ", 0)"
                : " AND fk_store = " . $storeId;
        }
        // Sans DISTINCT : un ORDER BY sur une expression hors SELECT est refusé avec DISTINCT en mode strict (MySQL 5.7+).
        $resql = $this->db->query("SELECT fk_product FROM " . MAIN_DB_PREFIX . "doli2shop_products"
            . " WHERE (shopifyProductId = '" . $this->db->escape($shopifyProductIdNumeric) . "'"
            . " OR shopifyProductId = '" . $this->db->escape('gid://shopify/Product/' . $shopifyProductIdNumeric) . "')"
            . " AND entity = " . (int) $this->entity
            . " AND (variant_repair_status IS NULL OR variant_repair_status <> 2)" . $storeScopeSql
            . " ORDER BY (fk_product_parent IS NULL) DESC, fk_product ASC LIMIT 1");
        if (!$resql) {
            return 0;
        }
        $row = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return ($row && isset($row->fk_product)) ? (int) $row->fk_product : 0;
    }

    /**
     * Motif pour lequel une sonde de reprise n'est pas permise maintenant ('' = permise) : suspension, échéance du cron, plafond par
     * exécution, plafond par lot. L'échéance est relue à CHAQUE appel ; `cronDeadline === null` (hors cron) = pas de borne de temps.
     *
     * @param int $probesThisBatch Sondes déjà émises pour le lot en cours
     * @param int $probeQuota      Quota de sondes de la collection (au plus COLLECTION_FAILURE_PROBE_MAX_PER_BATCH)
     * @return string '' | 'suspendues' | 'échéance du cron' | 'plafond par exécution' | 'plafond par lot'
     * @since 2.6.3
     */
    private function collectionProbeBlockReason($probesThisBatch, $probeQuota = self::COLLECTION_FAILURE_PROBE_MAX_PER_BATCH)
    {
        if ($this->collectionProbeSuspended) {
            return 'sondes suspendues (panne réseau ou limite de débit)';
        }
        if ($this->collectionProbeSecondsSpent >= self::COLLECTION_FAILURE_PROBE_MAX_SECONDS) {
            return 'budget de temps des sondes (' . self::COLLECTION_FAILURE_PROBE_MAX_SECONDS . ' s)';
        }
        if ($this->cronDeadline !== null && $this->nowForBudget() >= $this->cronDeadline) {
            return 'échéance du cron atteinte';
        }
        if ($this->collectionProbesThisRun >= self::COLLECTION_FAILURE_PROBE_MAX_PER_RUN) {
            return 'plafond par exécution (' . self::COLLECTION_FAILURE_PROBE_MAX_PER_RUN . ')';
        }
        if ($probesThisBatch >= $probeQuota) {
            return 'plafond par lot (' . $probeQuota . ')';
        }
        return '';
    }

    /**
     * Reprise au PREMIER échec d'un lot collectionAddProducts (décision du mainteneur du 11/11/2026) : sonde les produits du lot
     * (exclusivement par cleanupGoneShopifyProductMapping(), qui sonde ET nettoie / reporte / refuse et écrit le verdict), puis renvoie
     * UNE seule fois le reste du lot (sans les `gone`). Indépendante du format d'erreur de Shopify : le déclencheur est « le lot a échoué ».
     *
     * Bornes : COLLECTION_FAILURE_PROBE_MAX_PER_BATCH / _PER_RUN, arrêt après _MAX_CONSECUTIVE_UNKNOWN verdicts `unknown`, échéance du cron
     * (relue avant chaque sonde ET avant le renvoi). Un produit `exists`, `unknown` ou non sondé RESTE dans le lot. Aucun produit `gone` :
     * pas de renvoi (le même lot échouerait de la même façon). Un verdict déjà mémorisé n'est jamais re-sondé (ni compté dans une borne).
     * `DOLI2SHOP_DISABLE_AUTO_CLEANUP = 1` : le helper rend `skipped` avant la sonde, sans verdict : aucune sonde, aucun renvoi.
     * S'exécute dans la transaction du cycle : tout `gone` non refusé sort `deferred` (drainé après le commit), le verdict filtre quand même.
     * Jamais d'exception : tout le corps est sous try/catch \Throwable.
     *
     * @param string|int $collectionId      Collection
     * @param array      $uniqueProductIds  Identifiants du premier appel (déjà filtrés des `gone` connus)
     * @param int        $probeQuota        Quota de sondes de cette collection (équité entre collections en échec)
     * @return string|null 'added' si le renvoi a réussi, null sinon (l'appelant compte une erreur)
     * @since 2.6.3
     */
    private function recoverCollectionBatchAfterFailure($collectionId, array $uniqueProductIds, $probeQuota = self::COLLECTION_FAILURE_PROBE_MAX_PER_BATCH)
    {
        $logPrefix = 'ImportProducts::recoverCollectionBatchAfterFailure - ';
        try {
            // Réglage lu UNE fois, en tête : coupé = aucune sonde, aucun renvoi, un seul journal.
            if (getDolGlobalInt('DOLI2SHOP_DISABLE_AUTO_CLEANUP') == 1) {
                $this->log($logPrefix . "collection " . $collectionId . " : reprise coupée (DOLI2SHOP_DISABLE_AUTO_CLEANUP = 1), aucune sonde ni renvoi", LOG_WARNING);
                return null;
            }
            // Collection déjà reprise sans produit disparu dans cette exécution : la cause n'est pas un produit mort, inutile de re-sonder.
            if (isset($this->collectionRecoveredWithoutGone[(string) $collectionId])) {
                $this->log($logPrefix . "collection " . $collectionId . " : déjà reprise sans produit disparu dans cette exécution, aucune nouvelle sonde", LOG_INFO);
                return null;
            }
            $storeId = $this->getMappingStoreId();
            $goneNumericIds = array();
            $unprobed = 0;
            $unprobedReasons = array();
            $probesThisBatch = 0;

            foreach ($uniqueProductIds as $productId) {
                $shopifyProductIdNumeric = str_replace('gid://shopify/Product/', '', trim((string) $productId));
                if ($shopifyProductIdNumeric === '' || !ctype_digit($shopifyProductIdNumeric)) {
                    continue;
                }
                $verdictKey = $storeId . ':' . $shopifyProductIdNumeric;

                // Verdict déjà connu : utilisé tel quel, sans helper, sans compter dans aucune borne.
                if (isset($this->shopifyExistenceVerdicts[$verdictKey])) {
                    if ($this->shopifyExistenceVerdicts[$verdictKey] === 'gone') {
                        $goneNumericIds[$shopifyProductIdNumeric] = true;
                    }
                    continue;
                }

                $blockReason = $this->collectionProbeBlockReason($probesThisBatch, (int) $probeQuota);
                if ($blockReason !== '') {
                    $unprobed++;
                    $unprobedReasons[$blockReason] = true;
                    continue;
                }

                $dolibarrProductId = $this->lookupDolibarrProductIdForShopifyProduct($shopifyProductIdNumeric);
                $probeStartedAt = $this->nowForBudget();
                $this->cleanupGoneShopifyProductMapping($dolibarrProductId, $shopifyProductIdNumeric, 'collectionAddProducts');
                $this->collectionProbeSecondsSpent += max(0.0, $this->nowForBudget() - $probeStartedAt);
                if (!isset($this->shopifyExistenceVerdicts[$verdictKey])) {
                    // Aucune sonde n'a eu lieu (réglage DISABLE_AUTO_CLEANUP, exception interne du helper) : rien à compter.
                    continue;
                }
                $probesThisBatch++;
                $this->collectionProbesThisRun++;
                $verdict = $this->shopifyExistenceVerdicts[$verdictKey];
                if ($verdict === 'unknown') {
                    $this->collectionProbeConsecutiveUnknown++;
                    if ($this->collectionProbeConsecutiveUnknown >= self::COLLECTION_FAILURE_PROBE_MAX_CONSECUTIVE_UNKNOWN) {
                        $this->collectionProbeSuspended = true;
                    }
                } else {
                    $this->collectionProbeConsecutiveUnknown = 0;
                }
                if ($verdict === 'gone') {
                    $goneNumericIds[$shopifyProductIdNumeric] = true;
                }
            }

            if ($unprobed > 0) {
                $this->log($logPrefix . "collection " . $collectionId . " : " . $unprobed . " produit(s) non sondé(s) (" . implode(', ', array_keys($unprobedReasons))
                    . "), ils restent dans le lot", LOG_WARNING);
            }

            if (empty($goneNumericIds)) {
                $this->collectionRecoveredWithoutGone[(string) $collectionId] = true;
                $this->log($logPrefix . "collection " . $collectionId . " : lot en échec sans produit Shopify disparu, aucun renvoi (la cause n'est pas un produit supprimé)", LOG_INFO);
                return null;
            }

            $remainingProductIds = array();
            foreach ($uniqueProductIds as $productId) {
                $shopifyProductIdNumeric = str_replace('gid://shopify/Product/', '', trim((string) $productId));
                if (!isset($goneNumericIds[$shopifyProductIdNumeric])) {
                    $remainingProductIds[] = $productId;
                }
            }
            if (empty($remainingProductIds)) {
                $this->log($logPrefix . "collection " . $collectionId . " : tous les produits du lot sont disparus, aucun renvoi", LOG_INFO);
                return null;
            }
            if ($this->cronDeadline !== null && $this->nowForBudget() >= $this->cronDeadline) {
                $this->log($logPrefix . "collection " . $collectionId . " : échéance du cron atteinte, renvoi du lot (" . count($remainingProductIds)
                    . " produit(s)) abandonné, redemandé au prochain cycle", LOG_WARNING);
                return null;
            }

            $this->log($logPrefix . "collection " . $collectionId . " : " . count($goneNumericIds) . " produit(s) Shopify disparu(s) retiré(s), renvoi unique de "
                . count($remainingProductIds) . " produit(s)", LOG_INFO);
            try {
                $response = $this->shopifyApi->collectionAddProducts($collectionId, $remainingProductIds);
            } catch (\Throwable $e) {
                // Le renvoi a levé : la sonde échouerait pour la même cause, plus aucune sonde de lot dans cette exécution.
                $this->collectionProbeSuspended = true;
                throw $e;
            }
            $outcome = $this->classifyCollectionAddResponse($response, $collectionId, (string) $collectionId, count($remainingProductIds));
            if ($outcome === 'added') {
                $this->log($logPrefix . "collection " . $collectionId . " : " . count($remainingProductIds) . " produit(s) ajouté(s) au renvoi", LOG_INFO);
                return 'added';
            }
            return null;
        } catch (\Throwable $e) {
            $this->log($logPrefix . "erreur inattendue (collection " . $collectionId . ", lot compté en erreur) : " . $e->getMessage(), LOG_ERR);
            return null;
        }
    }

    /**
     * Batch update collections with all pending product assignments (v2.0.26)
     *
     * @return bool Success status
     * @since 2.0.26
     */
    private function batchUpdateCollections()
    {
        if (empty($this->pendingCollectionAssignments)) {
            $this->log("No pending collection assignments to process", LOG_DEBUG);
            return true;
        }

        $this->log("Processing batch collection updates for " . count($this->pendingCollectionAssignments) . " collections", LOG_INFO);

        // Quota de sondes de reprise PAR collection (équité : une collection en échec ne doit pas épuiser le plafond de l'exécution).
        $probeQuota = min(self::COLLECTION_FAILURE_PROBE_MAX_PER_BATCH, max(1, intdiv(self::COLLECTION_FAILURE_PROBE_MAX_PER_RUN, max(1, count($this->pendingCollectionAssignments)))));

        $successCount = 0;
        $skippedCount = 0;
        $unreadableCount = 0;
        $errorCount = 0;
        $totalAssignments = 0;

        foreach ($this->pendingCollectionAssignments as $collectionId => $productIds) {
            // Remove duplicates if any
            $uniqueProductIds = array_unique($productIds);
            // 2.6.3 : un produit Shopify confirmé disparu par une sonde de l'exécution ne part JAMAIS dans un lot (filtre à l'envoi,
            // indépendant de l'ordre des appels et de l'issue du nettoyage ; coût d'API nul : seuls les verdicts déjà connus servent).
            $uniqueProductIds = $this->filterGoneProductsFromCollectionBatch($collectionId, $uniqueProductIds);
            if (empty($uniqueProductIds)) {
                $this->log("ImportProducts::batchUpdateCollections - collection " . $collectionId . " : tous les produits du lot sont confirmés disparus, aucun appel émis", LOG_INFO);
                continue;
            }
            $totalAssignments += count($uniqueProductIds);

            try {
                $this->log("Adding " . count($uniqueProductIds) . " products to collection: " . $collectionId, LOG_INFO);
                
                $response = $this->shopifyApi->collectionAddProducts($collectionId, $uniqueProductIds);

                // Story 66-7 : le « succès » n'est affirmé que si rien n'a été ignoré ni refusé.
                $outcome = $this->classifyCollectionAddResponse($response, $collectionId, (string) $collectionId, count($uniqueProductIds));
                if ($outcome === 'added') {
                    $successCount++;
                    $this->log("Successfully added " . count($uniqueProductIds) . " products to collection " . $collectionId . " in one API call", LOG_INFO);
                } elseif ($outcome === 'error') {
                    // 2.6.3 : au PREMIER échec du lot, sondes bornées des produits du lot, nettoyage des disparus, renvoi unique du reste.
                    if ($this->recoverCollectionBatchAfterFailure($collectionId, $uniqueProductIds, $probeQuota) === 'added') {
                        $successCount++;
                    } else {
                        $errorCount++;
                    }
                } elseif ($outcome === 'unreadable') {
                    $unreadableCount++;
                } else {
                    $skippedCount++;
                }
            } catch (\Throwable $e) {
                // Exception de transport (réseau coupé après retries) : ni reprise ni sonde (elle échouerait pour la même cause),
                // et plus aucune sonde de lot pour le reste de l'exécution.
                $errorCount++;
                $this->collectionProbeSuspended = true;
                $this->log("Exception in batch update for collection " . $collectionId . ": " . $e->getMessage(), LOG_WARNING);
            }
        }

        $this->log("Batch collection updates completed: " . $successCount . " added, " . $skippedCount . " skipped (automatic collection), " . $unreadableCount . " skipped (unreadable conditions detail), " . $errorCount . " in error / " . count($this->pendingCollectionAssignments) . " collections, " . $totalAssignments . " total product assignments", LOG_INFO);
        
        // Clear pending assignments for next execution
        $this->pendingCollectionAssignments = [];
        
        return $successCount > 0;
    }

    /**
     * Publish collection to configured sales channels
     *
     * @param string $collectionGid Collection GID (gid://shopify/Collection/xxxxx)
     * @param string $categoryLabel Category label for logging
     * @return bool Success status
     * @since 2.0.33
     */
    private function publishCollectionToConfiguredChannels($collectionGid, $categoryLabel)
    {
        // Get configured sales channels
        $configuredChannels = getDolGlobalString('DOLI2SHOP_COLLECTIONS_SALES_CHANNELS', '');
        if (empty($configuredChannels)) {
            $this->log("No sales channels configured for collections", LOG_DEBUG);
            return true; // Not an error if no channels configured
        }

        $channelIds = array_filter(explode(',', $configuredChannels));
        if (empty($channelIds)) {
            $this->log("No valid sales channels found in configuration", LOG_DEBUG);
            return true;
        }

        $this->log("Publishing collection " . $categoryLabel . " to " . count($channelIds) . " configured sales channels", LOG_INFO);

        try {
            $response = $this->shopifyApi->publishCollectionToChannels($collectionGid, $channelIds);

            // Check for ACCESS_DENIED errors (write_publications scope missing)
            if (!empty($response->errors)) {
                foreach ($response->errors as $error) {
                    if (isset($error->extensions->code) && $error->extensions->code === 'ACCESS_DENIED') {
                        $this->log("Collection " . $categoryLabel . " synchronized successfully but not published (write_publications scope required)", LOG_INFO);
                        return true; // Consider this as success - collection is updated, just not published
                    }
                }
            }

            if ($response && empty($response->data->publishablePublish->userErrors)) {
                $this->log("Successfully published collection " . $categoryLabel . " to sales channels", LOG_INFO);
                return true;
            } else {
                $errors = $response->data->publishablePublish->userErrors ?? [];
                $this->log("Failed to publish collection " . $categoryLabel . " to sales channels: " . json_encode($errors), LOG_WARNING);
                return false;
            }
        } catch (Exception $e) {
            $this->log("Exception publishing collection " . $categoryLabel . " to sales channels: " . $e->getMessage(), LOG_ERR);
            return false;
        }
    }

    /**
     * Publish product to configured sales channels
     *
     * @param string $productGid Product GID (gid://shopify/Product/xxxxx)
     * @param string $productRef Product reference for logging
     * @return bool Success status
     * @since 2.1.1
     */
    private function publishProductToConfiguredChannels($productGid, $productRef)
    {
        // Get configured sales channels (réutilise la config des collections)
        $configuredChannels = getDolGlobalString('DOLI2SHOP_COLLECTIONS_SALES_CHANNELS', '');
        if (empty($configuredChannels)) {
            $this->log("No sales channels configured for products", LOG_DEBUG);
            return true; // Not an error if no channels configured
        }

        $channelIds = array_filter(explode(',', $configuredChannels));
        if (empty($channelIds)) {
            $this->log("No valid sales channels found in configuration", LOG_DEBUG);
            return true;
        }

        $this->log("Publishing product " . $productRef . " to " . count($channelIds) . " configured sales channels", LOG_INFO);

        try {
            // Utilise la même méthode API que pour les collections (publishablePublish est universel)
            $response = $this->shopifyApi->publishCollectionToChannels($productGid, $channelIds);

            // Check for ACCESS_DENIED errors (write_publications scope missing)
            if (!empty($response->errors)) {
                foreach ($response->errors as $error) {
                    if (isset($error->extensions->code) && $error->extensions->code === 'ACCESS_DENIED') {
                        $this->log("Product " . $productRef . " synchronized successfully but not published (write_publications scope required)", LOG_INFO);
                        return true; // Consider this as success - product is updated, just not published
                    }
                }
            }

            if ($response && empty($response->data->publishablePublish->userErrors)) {
                $this->log("Successfully published product " . $productRef . " to sales channels", LOG_INFO);
                return true;
            } else {
                $errors = $response->data->publishablePublish->userErrors ?? [];
                $this->log("Failed to publish product " . $productRef . " to sales channels: " . json_encode($errors), LOG_WARNING);
                return false;
            }
        } catch (Exception $e) {
            $this->log("Exception publishing product " . $productRef . " to sales channels: " . $e->getMessage(), LOG_ERR);
            return false;
        }
    }

    /**
     * Check if a category is within the tree of a parent category
     *
     * @param int $categoryId Category ID to check
     * @param int $parentTreeId Root parent category ID
     * @return bool True if category is in the tree, false otherwise
     * @since 2.1.1
     */
    private function isCategoryInTree($categoryId, $parentTreeId)
    {
        // Category is the parent itself - return false (parent is excluded)
        if ($categoryId == $parentTreeId) {
            return false;
        }

        // Traverse up the parent chain to see if we reach parentTreeId
        $currentId = $categoryId;
        $maxDepth = 20; // Safety limit to prevent infinite loops
        $depth = 0;

        while ($currentId > 0 && $depth < $maxDepth) {
            // Get parent of current category
            $sql = "SELECT fk_parent FROM " . MAIN_DB_PREFIX . "categorie
                    WHERE rowid = " . (int)$currentId . "
                    AND entity = " . (int)$this->entity;

            try {
                $result = SqlUtils::executeQuery($this->db, $sql, "checking category parent chain", false);
                if ($result) {
                    $row = $this->db->fetch_array($result);
                    $this->db->free($result);

                    if ($row) {
                        $parentId = $row['fk_parent'];

                        // Found the parent we're looking for
                        if ($parentId == $parentTreeId) {
                            return true;
                        }

                        // Continue up the chain
                        $currentId = $parentId;
                    } else {
                        // No more parents
                        break;
                    }
                } else {
                    break;
                }
            } catch (Exception $e) {
                $this->log("Error checking category tree for category " . $categoryId . ": " . $e->getMessage(), LOG_WARNING);
                return false;
            }

            $depth++;
        }

        // Didn't find parentTreeId in the parent chain
        return false;
    }



    /**
     * Upload category image to collection using unified image processing
     *
     * Story 57-7 : la résolution de l'image (chemin + binaire) passe désormais exclusivement
     * par DolibarrDirectFileResolver::listCategoryImages()/getCategoryImageBinary() — accès
     * disque direct, plus aucun appel HTTP à l'API REST Dolibarr self (remplace
     * getCategoryImagePath() + getImageContent(..., 'category', ...), supprimées).
     * Comportement fonctionnel préservé (AC2) : première image trouvée ; absence d'image ou
     * catégorie introuvable -> false + log DEBUG/WARNING (pas d'exception bloquante) ; la
     * suite de la chaîne d'upload Shopify (createStagedUploads -> uploadToStagedTarget ->
     * fileCreate -> waitForFileReady -> collectionUpdate) reste STRICTEMENT inchangée.
     *
     * @param string $collectionId Shopify collection ID
     * @param int $categoryId Category ID (rowid)
     * @param string $categoryLabel Category label for logging
     * @param bool|null $shopifyCollectionHasImage Story 66-4 : false = la collection n'a PAS d'image cote
     *                  Shopify (renvoi force) ; true/null = inconnu ou presente (on se fie a la memoire)
     * @return bool Success status
     * @since 2.0.33
     * @version     2.6.9
     */
    private function uploadCategoryImageToCollection($collectionId, $categoryId, $categoryLabel, $shopifyCollectionHasImage = null)
    {
        try {
            $this->log("Starting image upload for collection " . $categoryLabel . " (ID: " . $collectionId . ")", LOG_INFO);

            // AC3 : échec de fetch() traité explicitement — jamais de Categorie non chargée
            // passée au resolver (produirait un chemin construit sur id=0).
            $category = $this->createCategorieInstance();
            $fetchResult = $category->fetch((int) $categoryId);
            if ($fetchResult <= 0) {
                $this->log(
                    "uploadCategoryImageToCollection - failed to fetch category id " . (int) $categoryId
                    . " (entity " . (int) $this->entity . ") for collection " . $categoryLabel
                    . " — Categorie::fetch() returned " . $fetchResult,
                    LOG_WARNING
                );
                return false;
            }

            // AC1/AC2 : liste les images via le resolver (accès disque direct), prend la
            // première (ordre alphabétique — cf. DolibarrDirectFileResolver::listCategoryImages()).
            $images = $this->getDirectFileResolver()->listCategoryImages($category);
            if (empty($images)) {
                $this->log("No image path found for category " . $categoryLabel, LOG_DEBUG);
                return false;
            }

            $imageContent = $this->getDirectFileResolver()->getCategoryImageBinary($category, $images[0]['filename']);
            if (!$imageContent) {
                $this->log("No image content found for category " . $categoryLabel, LOG_DEBUG);
                return false;
            }

            // Story 66-4 : empreinte = contenu de l'image + libelle (altText). La garde est ICI, pas aux
            // 3 sites d'appel. Memoire liee a la collection Shopify visee ; ne jamais bloquer (AC12).
            $imageFingerprint = hash('sha256', hash('sha256', (string) $imageContent['content']) . '|' . $categoryLabel);
            $imageState = $this->collectionsUtils->getImageSyncState($categoryId);
            if (
                is_array($imageState)
                && !empty($imageState['image_sha256'])
                && hash_equals((string) $imageState['image_sha256'], $imageFingerprint)
                && (string) ($imageState['image_collection_id'] ?? '') === (string) $collectionId
                && $shopifyCollectionHasImage !== false
            ) {
                $this->log("uploadCategoryImageToCollection - image inchangee pour la collection " . $categoryLabel . " (ID: " . $collectionId . "), aucun envoi", LOG_DEBUG);
                return true;
            }

            // 1. Prepare staged upload input using the same structure as product images
            // Simplify filename to avoid Shopify issues (keep only extension)
            $originalFilename = $imageContent['filename'];
            $extension = pathinfo($originalFilename, PATHINFO_EXTENSION);
            $simpleFilename = 'collection_' . $collectionId . '.' . $extension;

            $stagedUploadInput = [
                'filename' => $simpleFilename,
                'mimeType' => $imageContent['mime_type'],
                'httpMethod' => 'PUT',
                'resource' => 'IMAGE',
                'fileSize' => (string)$imageContent['size']
            ];

            $this->log("Simplified filename from '" . $originalFilename . "' to '" . $simpleFilename . "'", LOG_DEBUG);
            $this->log("Using IMAGE resource with PUT method for collection images (same as products)", LOG_DEBUG);

            // 2. Create staged upload (reuse existing method)
            $stagedUploads = $this->shopifyApi->createStagedUploads([$stagedUploadInput]);
            if (
                empty($stagedUploads) ||
                empty($stagedUploads->data) ||
                empty($stagedUploads->data->stagedUploadsCreate) ||
                empty($stagedUploads->data->stagedUploadsCreate->stagedTargets)
            ) {
                $this->log("Failed to create staged upload for collection image", LOG_ERR);
                return false;
            }

            $stagedTarget = $stagedUploads->data->stagedUploadsCreate->stagedTargets[0];

            // 3. Upload image to staged target (reuse existing method)
            $uploadResult = $this->shopifyApi->uploadToStagedTarget($stagedTarget, $imageContent);
            if (!$uploadResult) {
                // Story 61-6 (review, MEDIUM-1) : cause réelle exposée via
                // $this->shopifyApi->error — cf. commentaire équivalent l.~5011.
                $this->log("Failed to upload image to staged target - Cause: " . $this->shopifyApi->error, LOG_ERR);
                return false;
            }

            $this->log("Successfully uploaded collection image to staged target", LOG_INFO);

            // For collections, uploadToStagedTarget returns the final URL, for products it returns resourceUrl or true
            $stagedImageUrl = is_string($uploadResult) ? $uploadResult : $stagedTarget->resourceUrl;
            $this->log("Using staged image URL for fileCreate: " . $stagedImageUrl, LOG_DEBUG);

            // 4. Create file from staged upload (required workflow for 2024-2025)
            $fileCreateResponse = $this->shopifyApi->fileCreate($stagedImageUrl, $simpleFilename, $categoryLabel);

            if (!empty($fileCreateResponse->data->fileCreate->userErrors)) {
                $this->log("Failed to create file from staged upload: " . json_encode($fileCreateResponse->data->fileCreate->userErrors), LOG_ERR);
                return false;
            }

            if (empty($fileCreateResponse->data->fileCreate->files) || empty($fileCreateResponse->data->fileCreate->files[0])) {
                $this->log("No file returned from fileCreate", LOG_ERR);
                return false;
            }

            $createdFile = $fileCreateResponse->data->fileCreate->files[0];
            $fileId = $createdFile->id;

            $this->log("File created with ID: " . $fileId . " (status: " . ($createdFile->fileStatus ?? 'unknown') . ")", LOG_INFO);

            // Wait for file to be ready and get the final image URL
            $finalImageUrl = $this->waitForFileReady($fileId);

            if (!$finalImageUrl) {
                $this->log("File did not become ready or no image URL available for file: " . $fileId, LOG_ERR);
                return false;
            }

            $this->log("File ready with URL: " . $finalImageUrl, LOG_INFO);

            // 5. Update collection with the final image URL
            $collectionUpdateQuery = '
            mutation collectionUpdate($input: CollectionInput!) {
                collectionUpdate(input: $input) {
                    collection {
                        id
                        image {
                            url
                        }
                    }
                    userErrors {
                        field
                        message
                    }
                }
            }';

            $collectionUpdateVariables = [
                'input' => [
                    'id' => 'gid://shopify/Collection/' . $collectionId,
                    'image' => [
                        'src' => $finalImageUrl,
                        'altText' => $categoryLabel
                    ]
                ]
            ];

            $collectionUpdateResponse = $this->shopifyApi->executeGraphQL([
                'query' => $collectionUpdateQuery,
                'variables' => $collectionUpdateVariables
            ]);

            if (!$this->isCollectionImageUpdateApplied($collectionUpdateResponse)) {
                $this->log("First attempt failed with altText, trying without altText: " . json_encode($collectionUpdateResponse->data->collectionUpdate->userErrors ?? ($collectionUpdateResponse->errors ?? 'no data')), LOG_WARNING);

                // Fallback: Try without altText
                $fallbackVariables = [
                    'input' => [
                        'id' => 'gid://shopify/Collection/' . $collectionId,
                        'image' => [
                            'src' => $finalImageUrl
                        ]
                    ]
                ];

                $fallbackResponse = $this->shopifyApi->executeGraphQL([
                    'query' => $collectionUpdateQuery,
                    'variables' => $fallbackVariables
                ]);

                if (!$this->isCollectionImageUpdateApplied($fallbackResponse)) {
                    $this->log("Fallback also failed to update collection with image: " . json_encode($fallbackResponse->data->collectionUpdate->userErrors ?? ($fallbackResponse->errors ?? 'no data')), LOG_ERR);
                    return false;
                } else {
                    $this->log("Successfully updated collection " . $collectionId . " with image (fallback method)", LOG_INFO);
                    $this->collectionsUtils->setImageSyncState($categoryId, $collectionId, $imageFingerprint);
                    return true;
                }
            }

            $this->log("Successfully updated collection " . $collectionId . " with new image", LOG_INFO);
            $this->collectionsUtils->setImageSyncState($categoryId, $collectionId, $imageFingerprint);
            return true;

        } catch (Exception $e) {
            $this->log("Exception during collection image upload: " . $e->getMessage(), LOG_ERR);
            return false;
        }
    }
}
