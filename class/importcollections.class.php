<?php
/**
 * @file        class/importcollections.class.php
 * @brief       Class for importing Shopify collections as Dolibarr categories
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <doli2shop@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.15
 * @since       2.0.26
 * @link        http://www.dolibarr.org
 * @link        https://doli2shop.ptitetete.org
 */


// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}
dol_include_once('/categories/class/categorie.class.php');
require_once dirname(__FILE__) . '/shopifyapi.class.php';
require_once dirname(__FILE__) . '/collectionsutils.class.php';
require_once dirname(__FILE__) . '/configurationMigrator.class.php';
require_once dirname(__FILE__) . '/storeservice.class.php';
require_once dirname(__FILE__) . '/LoggerTrait.php';

/**
 * Class for importing Shopify collections as Dolibarr categories
 */
class ImportCollections
{
    use LoggerTrait;

    /** Nombre de collections au-delà duquel le nettoyage renonce (liste jugée incomplète). */
    const CLEANUP_MAX_COLLECTIONS = 25000;

    /** Causes de refus du nettoyage, voir $cleanupRefusal. */
    const REFUSED_MULTISTORE = 'multistore';
    const REFUSED_INCOMPLETE = 'incomplete';

    /**
     * @var string '' ou cause (REFUSED_*) pour laquelle le dernier cleanupOrphanedMappings() n'a rien fait
     */
    public $cleanupRefusal = '';

    /**
     * @var DoliDB Database handler
     */
    private $db;

    /**
     * @var ShopifyApi Shopify API client
     */
    private $shopifyApi;

    /**
     * @var CollectionsUtils Collections mapping utility
     */
    private $collectionsUtils;

    /**
     * @var object Configuration object
     */
    private $config;

    /**
     * @var int Current entity
     */
    private $entity;

    /**
     * @var array Processed collections to avoid duplicates
     */
    private $processedCollections = [];

    /**
     * Constructor
     *
     * @param DoliDB $db Database handler
     * @param int $entity Entity ID
     */
    public function __construct($db, $entity = 1)
    {
        $this->db = $db;
        $this->entity = $entity;

        // Initialize API and utilities
        $this->shopifyApi = new ShopifyApi($db, $entity);
        $this->collectionsUtils = new CollectionsUtils($db, $entity);
        
        // Load configuration
        $this->loadConfiguration();
    }

    /**
     * Load configuration from constants (v2.0.27)
     */
    private function loadConfiguration()
    {
        $migrator = new ConfigurationMigrator($this->db);
        $configArray = $migrator->getConfiguration($this->entity);
        
        if (empty($configArray)) {
            throw new Exception("Configuration not found for entity " . $this->entity);
        }
        
        $this->config = (object)$configArray;
    }

    /**
     * Import all collections from Shopify as categories in Dolibarr
     *
     * @param int $limit Maximum number of collections to process
     * @return array Results summary
     */
    public function importAllCollections($limit = 100)
    {
        // Check if synchronization is enabled and direction allows import
        if (empty($this->config->sync_product_collections) || 
            !in_array($this->config->sync_collections_direction, ['shop_to_dol', 'bidirectional'])) {
            $this->log("Collections import is disabled or direction not allowed", LOG_DEBUG);
            return [
                'success' => false,
                'message' => 'Collections import is disabled',
                'imported' => 0,
                'errors' => []
            ];
        }

        $results = [
            'success' => true,
            'imported' => 0,
            'updated' => 0,
            'skipped' => 0,
            'errors' => []
        ];

        try {
            $this->log("Starting import of Shopify collections", LOG_INFO);

            // Get all collections from Shopify
            $listComplete = false; // une liste partielle s'importe : rien n'est supprimé à l'import
            $collections = $this->getAllShopifyCollections($limit, $listComplete);
            $this->log("Retrieved " . count($collections) . " collections from Shopify", LOG_INFO);

            foreach ($collections as $collection) {
                $result = $this->importSingleCollection($collection);
                
                if ($result['success']) {
                    if ($result['action'] === 'created') {
                        $results['imported']++;
                    } elseif ($result['action'] === 'updated') {
                        $results['updated']++;
                    } else {
                        $results['skipped']++;
                    }
                } else {
                    $results['errors'][] = $result['message'];
                }
            }

        } catch (Exception $e) {
            $this->log("Error during collections import: " . $e->getMessage(), LOG_ERR);
            $results['success'] = false;
            $results['errors'][] = $e->getMessage();
        }

        $this->log("Collections import completed. Imported: {$results['imported']}, Updated: {$results['updated']}, Skipped: {$results['skipped']}, Errors: " . count($results['errors']), LOG_INFO);
        
        return $results;
    }

    /**
     * Import a single collection as a category
     *
     * @param object $collection Shopify collection data
     * @return array Result details
     */
    private function importSingleCollection($collection)
    {
        global $user;

        $collectionId = $collection->legacyResourceId;
        $collectionTitle = trim((string) $collection->title); // comme le cœur, qui coupe les espaces du libellé : sinon réécrite à chaque import

        // Skip if already processed
        if (in_array($collectionId, $this->processedCollections)) {
            return [
                'success' => true,
                'action' => 'skipped',
                'message' => "Collection already processed: {$collectionTitle}"
            ];
        }

        try {
            // 2.6.15 : la correspondance active d'abord, puis celles marquées supprimées : si leur catégorie existe toujours, elle est reprise
            // au lieu d'être créée une seconde fois.
            $active = $this->collectionsUtils->getMappingByCollectionId($collectionId);
            $deleted = $this->collectionsUtils->getDeletedMappingsByCollectionId($collectionId);
            if ($deleted === null) {
                throw new Exception("correspondances illisibles en base");
            }
            foreach (array_merge($active ? [$active] : [], $deleted) as $mapping) {
                if (empty($mapping['dolibarr_category_id'])) {
                    continue;
                }
                // Category already exists - check for updates
                $category = new Categorie($this->db);
                $result = $category->fetch($mapping['dolibarr_category_id']);
                $wasDeleted = $mapping['sync_status'] === 'deleted';

                if ($result < 0) {
                    // Erreur de lecture : la catégorie n'est pas supprimée pour autant, rien n'est marqué ni créé.
                    throw new Exception("catégorie " . (int) $mapping['dolibarr_category_id'] . " illisible en base");
                }
                if ($result > 0) {
                    $label = trim((string) $category->label);
                    if ($wasDeleted && $label !== $collectionTitle && $label !== trim((string) ($mapping['dolibarr_category_label'] ?? ''))) {
                        // Détachée puis renommée dans Dolibarr : elle sert à autre chose, ni renommée ni rattachée.
                        $this->log("ImportCollections::importSingleCollection - Catégorie " . (int) $category->id . " renommée depuis son détachement, laissée telle quelle", LOG_INFO);
                        continue;
                    }
                    $direction = !empty($mapping['sync_direction']) ? $mapping['sync_direction'] : 'shop_to_dol';
                    $knownTitle = trim((string) ($mapping['shopify_collection_title'] ?? ''));
                    // 2.6.15 : la catégorie n'est renommée que si le titre a changé dans Shopify depuis la dernière synchronisation : un nom donné
                    // seulement dans Dolibarr, ou gardé par une résolution « priorité à Dolibarr », reste. Titre jamais noté : seule une catégorie dont le
                    // nom n'a pas bougé suit Shopify.
                    $renamedInDolibarr = $label !== trim((string) ($mapping['dolibarr_category_label'] ?? ''));
                    if (!$wasDeleted && ($label === $collectionTitle || $knownTitle === $collectionTitle || ($knownTitle === '' && $renamedInDolibarr))) {
                        if ($knownTitle !== $collectionTitle || ($label === $collectionTitle && $renamedInDolibarr)) {
                            $this->saveMapping($category->id, $collection, $label, $collectionTitle, $direction);
                        }
                        $this->processedCollections[] = $collectionId;
                        return [
                            'success' => true,
                            'action' => 'skipped',
                            'message' => $label === $collectionTitle ? "Category already up to date: {$collectionTitle}"
                                : "Category {$label} keeps its Dolibarr name, collection title unchanged: {$collectionTitle}"
                        ];
                    }
                    CollectionsUtils::inTransaction($this->db, function () use ($category, $label, $collectionTitle, $collection, $direction, $user) {
                        if ($label !== $collectionTitle) {
                            $category->label = $collectionTitle;
                            if ($category->update($user) <= 0) {
                                throw new Exception("Failed to update category: " . CollectionsUtils::failureCause($this->db, $category));
                            }
                        }
                        // Direction gardée : 'external_managed' interdit d'écraser une collection automatique du marchand.
                        $this->saveMapping($category->id, $collection, $collectionTitle, $collectionTitle, $direction);
                    });
                    if ($wasDeleted) {
                        $this->log("ImportCollections::importSingleCollection - Correspondance réactivée (catégorie " . (int) $category->id . ")", LOG_INFO);
                    }

                    $this->processedCollections[] = $collectionId;
                    return [
                        'success' => true,
                        'action' => 'updated',
                        'message' => "Updated category: {$collectionTitle}"
                    ];
                } elseif (!$wasDeleted) {
                    // Mapping exists but category was deleted - mark mapping as deleted
                    $this->collectionsUtils->markAsDeleted($mapping['rowid']);
                    $this->log("Marked mapping as deleted - category no longer exists: {$collectionTitle}", LOG_WARNING);
                }
            }

            // Create new category
            $category = new Categorie($this->db);
            $category->label = $collectionTitle;
            $category->type = Categorie::TYPE_PRODUCT; // Product category
            $category->description = "Imported from Shopify collection";
            $category->entity = $this->entity;
            
            // Set parent to configured root category if exists
            if (!empty($this->config->dolibarr_procate)) {
                $category->fk_parent = (int)$this->config->dolibarr_procate;
            }

            $categoryId = CollectionsUtils::inTransaction($this->db, function () use ($category, $collection, $collectionTitle, $user) {
                $categoryId = $category->create($user);
                if ($categoryId <= 0) {
                    throw new Exception("Failed to create category: " . CollectionsUtils::failureCause($this->db, $category));
                }
                $this->saveMapping($categoryId, $collection, $collectionTitle, $collectionTitle, 'shop_to_dol');
                return $categoryId;
            });
            $this->log("Created category and mapping: {$collectionTitle} (Category ID: {$categoryId})", LOG_INFO);
            $this->processedCollections[] = $collectionId;
            return [
                'success' => true,
                'action' => 'created',
                'message' => "Created category: {$collectionTitle}"
            ];

        } catch (\Throwable $e) {
            $this->log("Error importing collection {$collectionTitle}: " . $e->getMessage(), LOG_ERR);
            return [
                'success' => false,
                'action' => 'error',
                'message' => "Exception importing {$collectionTitle}: " . $e->getMessage()
            ];
        }
    }

    /**
     * Enregistre la correspondance d'une collection, ou lève la cause de l'échec : une écriture refusée n'est jamais une réussite.
     *
     * @param int    $categoryId Catégorie Dolibarr
     * @param object $collection Collection Shopify
     * @param string $label      Nom de la catégorie Dolibarr
     * @param string $title      Titre de la collection, sans espace au bord
     * @param string $direction  Direction de synchronisation
     * @return void
     * @throws Exception
     */
    private function saveMapping($categoryId, $collection, $label, $title, $direction)
    {
        if (!$this->collectionsUtils->createOrUpdateMapping($categoryId, $label, $collection->legacyResourceId, $collection->id, $title, $direction)) {
            throw new Exception("correspondance non enregistrée : " . CollectionsUtils::failureCause($this->db));
        }
    }

    /**
     * Lit les collections de la boutique page par page, par `pageInfo.endCursor`.
     *
     * 2.6.15 : le curseur était lu sur le dernier `edge`, champ que la requête de ShopifyApi::getCollections() ne demande pas : la première
     * page était relue indéfiniment et rien n'était vu au-delà de 50 collections.
     *
     * `$complete` ne vaut true que si la fin de la liste a été atteinte avec certitude. Une page en échec ou mal formée, un curseur absent
     * ou qui n'avance pas, une limite atteinte avant la fin donnent une liste PARTIELLE : utilisable pour importer, jamais pour conclure
     * qu'une collection absente de la liste n'existe plus chez Shopify.
     *
     * @param int  $limit    Nombre maximal de collections à lire
     * @param bool $complete (sortie) true si la liste rendue est exhaustive avec certitude
     * @return array Array of collection objects
     */
    private function getAllShopifyCollections($limit, &$complete)
    {
        $complete = false;
        $collections = [];
        $cursor = null;
        $seenCursors = [];
        $limit = max(1, (int) $limit);
        $pageSize = min(50, $limit); // Shopify API limit is typically 250, we use 50 for safety
        $reliable = true; // false dès qu'une page porte une erreur ou une collection illisible

        try {
            while (true) {
                $response = $this->shopifyApi->getCollections($pageSize, $cursor);

                $connection = $response->data->collections ?? null;
                $edges = $connection->edges ?? null;
                if (!is_array($edges)) {
                    break;
                }
                if (!empty($response->errors)) {
                    $reliable = false;
                }

                $limitReached = false;
                foreach ($edges as $edge) {
                    if (count($collections) >= $limit) {
                        $limitReached = true;
                        break;
                    }
                    $node = is_object($edge) ? ($edge->node ?? null) : null;
                    $collectionId = $node->legacyResourceId ?? null;
                    if ((!is_string($collectionId) && !is_int($collectionId)) || !preg_match('/^[0-9]*[1-9][0-9]*\z/', (string) $collectionId)) {
                        $reliable = false; // collection sans identifiant exploitable : ignorée, mais la liste n'est plus sûre
                        continue;
                    }
                    $collections[] = $node;
                }

                // Vrai booléen exigé : absent ou d'un autre type, on ne sait pas s'il existe une page suivante.
                $hasNextPage = $connection->pageInfo->hasNextPage ?? null;
                if ($hasNextPage === false) {
                    $complete = $reliable && !$limitReached;
                    break;
                }
                $endCursor = $connection->pageInfo->endCursor ?? null;
                if ($hasNextPage !== true || count($edges) === 0 || count($collections) >= $limit
                    || !is_string($endCursor) || $endCursor === '' || isset($seenCursors[$endCursor])) {
                    break;
                }
                $seenCursors[$endCursor] = true;
                $cursor = $endCursor;
            }
        } catch (Exception $e) {
            $this->log("Error retrieving collections from Shopify: " . $e->getMessage(), LOG_ERR);
            throw $e;
        }

        if (!$complete) {
            $this->log("ImportCollections::getAllShopifyCollections - Liste partielle : " . count($collections)
                . " collection(s) lue(s) (limite " . $limit . " atteinte ou réponse Shopify incomplète)", LOG_WARNING);
        }

        return $collections;
    }

    /**
     * Sync bidirectional changes between Shopify and Dolibarr
     *
     * @return array Results summary
     */
    public function syncBidirectional()
    {
        if ($this->config->sync_collections_direction !== 'bidirectional') {
            return [
                'success' => false,
                'message' => 'Bidirectional sync is not enabled'
            ];
        }

        // This is a complex feature that would need conflict resolution
        // For now, we'll implement basic bidirectional by running both directions
        
        $results = [
            'success' => true,
            'shopify_to_dolibarr' => $this->importAllCollections(),
            'dolibarr_to_shopify' => [] // This would need integration with ImportProducts
        ];

        return $results;
    }

    /**
     * Boutiques de l'entité, désactivées comprises : leurs correspondances existent toujours (remplaçable en test).
     *
     * @return int|null null si illisible
     */
    protected function countStores()
    {
        $stores = (new StoreService($this->db, (int) $this->entity))->getAllOrNull(false);
        return $stores === null ? null : count($stores);
    }

    /**
     * Clean up orphaned mappings
     *
     * 2.6.15 : la table des correspondances n'est pas ventilée par boutique et seule la boutique par défaut est lue ici. Avec plusieurs
     * boutiques, actives ou non, les collections des autres paraîtraient disparues : rien n'est marqué. Un refus n'est jamais rendu comme un succès.
     *
     * @return int Nombre de correspondances marquées supprimées, -1 si le nettoyage n'a pas eu lieu (cause dans $cleanupRefusal)
     */
    public function cleanupOrphanedMappings()
    {
        $this->cleanupRefusal = self::REFUSED_INCOMPLETE;
        // Get all existing collections from Shopify
        try {
            $stores = $this->countStores();
            if ($stores === null || $stores > 1) {
                if ($stores !== null) {
                    $this->cleanupRefusal = self::REFUSED_MULTISTORE;
                }
                $this->log("ImportCollections::cleanupOrphanedMappings - Boutiques de l'entité : " . ($stores === null ? 'illisible' : $stores) . ", aucune correspondance marquée", LOG_WARNING);
                return -1;
            }
            $listComplete = false;
            $shopifyCollections = $this->getAllShopifyCollections(self::CLEANUP_MAX_COLLECTIONS, $listComplete);
            if (!$listComplete) {
                // 2.6.15 : une correspondance absente d'une liste PARTIELLE n'est pas orpheline.
                $this->log("ImportCollections::cleanupOrphanedMappings - Liste des collections incomplète : aucune correspondance marquée", LOG_WARNING);
                return -1;
            }
            $existingIds = array_map(function($collection) {
                return $collection->legacyResourceId;
            }, $shopifyCollections);

            $cleaned = $this->collectionsUtils->cleanupDeletedCollections($existingIds);
            if ($cleaned >= 0) {
                $this->cleanupRefusal = '';
            }
            return $cleaned;

        } catch (\Throwable $e) {
            $this->log("Error cleaning up orphaned mappings: " . $e->getMessage(), LOG_ERR);
            return -1;
        }
    }
}