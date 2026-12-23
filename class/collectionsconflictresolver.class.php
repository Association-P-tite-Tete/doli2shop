<?php
/**
 * @file        class/collectionsconflictresolver.class.php
 * @brief       Class for resolving conflicts in bidirectional collection synchronization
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
require_once dirname(__FILE__) . '/LoggerTrait.php';

/**
 * Class for resolving conflicts in bidirectional collection synchronization
 */
class CollectionsConflictResolver
{
    use LoggerTrait;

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
     * Conflict resolution constants
     */
    const RESOLUTION_DOLIBARR_PRIORITY = 'dolibarr_priority';
    const RESOLUTION_SHOPIFY_PRIORITY = 'shopify_priority';
    const RESOLUTION_NEWEST_WINS = 'newest_wins';

    /**
     * Constructor
     *
     * @param DoliDB $db Database handler
     * @param int $entity Entity ID
     * @param ShopifyApi|null $shopifyApi Client Shopify (injection pour les tests ; construit si absent)
     */
    public function __construct($db, $entity = 1, $shopifyApi = null)
    {
        $this->db = $db;
        $this->entity = $entity;

        // Initialize API and utilities
        $this->shopifyApi = $shopifyApi !== null ? $shopifyApi : new ShopifyApi($db, $entity);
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
     * Detect conflicts in all mappings.
     *
     * 2.6.3 : méthode PURE (affichage GET de collections_mapping.php) — aucune écriture. Une
     * correspondance dont les DEUX côtés sont absents n'est jamais rendue ici ni modifiée : seul
     * resolveAllConflicts() (POST derrière verifToken()) la marque `deleted`, sur absence CONFIRMÉE.
     *
     * @return array Array of conflicts found
     */
    public function detectAllConflicts()
    {
        $scan = $this->scanMappings();
        $this->log("Detected " . count($scan['conflicts']) . " conflicts in collections", LOG_INFO);
        return $scan['conflicts'];
    }

    /**
     * Parcourt les correspondances actives UNE fois et sépare les deux canaux : les conflits
     * (rendus) et les correspondances dont les deux côtés sont `absent_confirmed` (jamais rendues,
     * persistées seulement par resolveAllConflicts()). Aucune écriture.
     *
     * @return array{conflicts: array, both_absent_ids: array}
     */
    private function scanMappings()
    {
        $conflicts = [];
        $bothAbsentIds = [];

        foreach ($this->collectionsUtils->getAllMappings() as $mapping) {
            $evaluation = $this->evaluateMapping($mapping);
            if ($evaluation['conflict']) {
                $conflicts[] = $evaluation['conflict'];
            }
            if ($evaluation['both_absent']) {
                $bothAbsentIds[] = (int) $mapping['rowid'];
            }
        }

        return ['conflicts' => $conflicts, 'both_absent_ids' => $bothAbsentIds];
    }

    /**
     * Detect conflict for a specific mapping (lecture seule).
     *
     * @param array $mapping Mapping data from database
     * @return array|null Conflict details or null if no conflict
     */
    public function detectConflict($mapping)
    {
        return $this->evaluateMapping($mapping)['conflict'];
    }

    /**
     * Évalue une correspondance sur l'état TRI-ÉTAT des deux côtés, sans rien écrire.
     * Une absence n'est retenue que si elle est CONFIRMÉE : un côté `unknown` (panne réseau,
     * throttle épuisé, erreur GraphQL ou SQL, exception) ne produit ni conflit ni suppression.
     *
     * @param array $mapping Mapping data from database
     * @return array{conflict: array|null, both_absent: bool}
     */
    private function evaluateMapping($mapping)
    {
        $none = ['conflict' => null, 'both_absent' => false];

        if (empty($mapping['dolibarr_category_id']) || empty($mapping['shopify_collection_id'])) {
            return $none; // Incomplete mapping, no conflict possible
        }

        try {
            $dolibarr = $this->getDolibarrCategoryData($mapping['dolibarr_category_id']);
            $shopify = $this->getShopifyCollectionData($mapping['shopify_collection_id']);
            $dolibarrState = $dolibarr['state'];
            $shopifyState = $shopify['state'];

            if ($dolibarrState === ShopifyApi::PRESENCE_UNKNOWN || $shopifyState === ShopifyApi::PRESENCE_UNKNOWN) {
                $this->log("CollectionsConflictResolver::evaluateMapping - État inconnu (Dolibarr: {$dolibarrState}, Shopify: {$shopifyState}) pour la correspondance " . ($mapping['rowid'] ?? '?') . " : aucune décision", LOG_WARNING);
                return $none;
            }

            if ($dolibarrState === ShopifyApi::PRESENCE_ABSENT && $shopifyState === ShopifyApi::PRESENCE_ABSENT) {
                return ['conflict' => null, 'both_absent' => true];
            }

            if ($dolibarrState === ShopifyApi::PRESENCE_ABSENT) {
                return ['conflict' => [
                    'type' => 'deletion',
                    'mapping_id' => $mapping['rowid'],
                    'deleted_side' => 'dolibarr',
                    'remaining_data' => $shopify['data'],
                    'last_sync_date' => $mapping['last_sync_date']
                ], 'both_absent' => false];
            }

            if ($shopifyState === ShopifyApi::PRESENCE_ABSENT) {
                return ['conflict' => [
                    'type' => 'deletion',
                    'mapping_id' => $mapping['rowid'],
                    'deleted_side' => 'shopify',
                    'remaining_data' => $dolibarr['data'],
                    'last_sync_date' => $mapping['last_sync_date']
                ], 'both_absent' => false];
            }

            $dolibarrCategory = $dolibarr['data'];
            $shopifyCollection = $shopify['data'];

            // Comparé au libellé et au titre ENREGISTRÉS dans la correspondance, et non à last_sync_hash : cette empreinte, écrite sur (libellé, titre), était
            // comparée à une empreinte (titre, description) et n'était donc jamais égale. Les lignes déjà en base sont justes sans rattrapage. La
            // description n'est pas mémorisée : seule, elle ne fait pas un conflit.
            $label = trim((string) $dolibarrCategory['label']);
            $title = trim((string) $shopifyCollection['title']);
            $knownTitle = trim((string) ($mapping['shopify_collection_title'] ?? ''));

            // Conflict: both sides renamed since last sync, and differently
            if ($title !== '' && $knownTitle !== '' && $title !== $knownTitle
                && $label !== trim((string) ($mapping['dolibarr_category_label'] ?? '')) && $label !== $title) {
                return ['conflict' => [
                    'type' => 'modification',
                    'mapping_id' => $mapping['rowid'],
                    'dolibarr_category_id' => $mapping['dolibarr_category_id'],
                    'shopify_collection_id' => $mapping['shopify_collection_id'],
                    'sync_direction' => $mapping['sync_direction'] ?? '',
                    'dolibarr_data' => $dolibarrCategory,
                    'shopify_data' => $shopifyCollection,
                    'last_sync_date' => $mapping['last_sync_date']
                ], 'both_absent' => false];
            }

        } catch (\Throwable $e) {
            $this->log("Error detecting conflict for mapping {$mapping['rowid']}: " . $e->getMessage(), LOG_ERR);
        }

        return $none;
    }

    /**
     * Resolve a conflict based on configuration
     *
     * @param array $conflict Conflict details
     * @return array Resolution result
     */
    public function resolveConflict($conflict)
    {
        $resolution = $this->config->sync_collections_conflict_resolution ?? self::RESOLUTION_DOLIBARR_PRIORITY;

        switch ($resolution) {
            case self::RESOLUTION_DOLIBARR_PRIORITY:
                return $this->resolveWithDolibarrPriority($conflict);

            case self::RESOLUTION_SHOPIFY_PRIORITY:
                return $this->resolveWithShopifyPriority($conflict);

            case self::RESOLUTION_NEWEST_WINS:
                return $this->resolveWithNewestWins($conflict);

            default:
                return [
                    'success' => false,
                    'message' => "Unknown conflict resolution strategy: {$resolution}"
                ];
        }
    }

    /**
     * Resolve conflict with Dolibarr priority
     *
     * @param array $conflict Conflict details
     * @return array Resolution result
     */
    private function resolveWithDolibarrPriority($conflict)
    {
        if ($conflict['type'] === 'deletion') {
            // TODO: Implement deletion conflict resolution (deleteShopifyCollection / recreateShopifyCollection)
            return ['status' => 'skipped', 'reason' => 'Deletion conflict resolution not yet implemented'];
        }

        return $this->keepDolibarrName($conflict);
    }

    /**
     * Resolve conflict with Shopify priority
     *
     * @param array $conflict Conflict details
     * @return array Resolution result
     */
    private function resolveWithShopifyPriority($conflict)
    {
        if ($conflict['type'] === 'deletion') {
            // TODO: Implement deletion conflict resolution (deleteDolibarrCategory / recreateDolibarrCategory)
            return ['status' => 'skipped', 'reason' => 'Deletion conflict resolution not yet implemented'];
        }

        // Modification conflict - update Dolibarr with Shopify data
        return $this->updateDolibarrFromShopify($conflict);
    }

    /**
     * Resolve conflict using newest wins strategy
     *
     * @param array $conflict Conflict details
     * @return array Resolution result
     */
    private function resolveWithNewestWins($conflict)
    {
        if ($conflict['type'] === 'deletion') {
            // For deletions, we can't determine which is newer, so use Dolibarr priority
            return $this->resolveWithDolibarrPriority($conflict);
        }

        $shopifyTime = strtotime((string) ($conflict['shopify_data']['updatedAt'] ?? ''));
        $dolibarrTime = $this->getDolibarrModificationTime($conflict['dolibarr_category_id'], $conflict['last_sync_date'] ?? null);
        if (!$dolibarrTime || !$shopifyTime) {
            // Date inconnue : aucun nom n'est « le plus récent », rien n'est écrit d'un côté ni de l'autre
            $message = "Collection \"" . ($conflict['shopify_data']['title'] ?? '') . "\" / category \"" . ($conflict['dolibarr_data']['label'] ?? '')
                . "\": last modification date unknown in " . (!$dolibarrTime ? 'Dolibarr' : 'Shopify')
                . ", nothing changed. Give both the same name, or choose Dolibarr or Shopify priority.";
            $this->log("CollectionsConflictResolver::resolveWithNewestWins - " . $message, LOG_WARNING);
            return ['success' => false, 'message' => $message];
        }

        return $dolibarrTime >= $shopifyTime ? $this->keepDolibarrName($conflict) : $this->updateDolibarrFromShopify($conflict);
    }

    /**
     * Date de dernière modification d'une catégorie, en epoch du moteur SQL : ni le fuseau de PHP ni celui de la session n'y entrent, et tous les cœurs
     * ont la colonne `tms` (Categorie ne la rend pas sous ce nom, sa date était donc toujours vue comme inconnue, soit 1970).
     *
     * @param  int         $categoryId   Catégorie Dolibarr
     * @param  string|null $lastSyncDate Date enregistrée dans la correspondance ; le nom a changé depuis, une date antérieure n'est donc pas tenue
     * @return int|null    null si la date est inconnue
     * @since  2.6.15
     */
    protected function getDolibarrModificationTime($categoryId, $lastSyncDate)
    {
        $sql = "SELECT UNIX_TIMESTAMP(tms) AS modified, " . (!empty($lastSyncDate) ? "(tms < '" . $this->db->escape($lastSyncDate) . "')" : "0") . " AS stale";
        $sql .= " FROM " . MAIN_DB_PREFIX . "categorie WHERE rowid = " . (int) $categoryId;
        $resql = $this->db->query($sql);
        $row = $resql ? $this->db->fetch_object($resql) : null;
        return $row && (int) $row->modified > 0 && empty($row->stale) ? (int) $row->modified : null;
    }

    /**
     * Garde le nom de la catégorie Dolibarr. Rien n'est envoyé à Shopify ici : le vrai titre de la collection est noté tel quel dans la correspondance,
     * et l'import ne renommera la catégorie que si ce titre change encore.
     *
     * @param array $conflict Conflict details
     * @return array Resolution result
     */
    private function keepDolibarrName($conflict)
    {
        try {
            $label = $conflict['dolibarr_data']['label'];
            $title = $conflict['shopify_data']['title'];
            $this->saveMapping($conflict, $label, $title);
            $message = "Dolibarr category name kept: " . $label . " (Shopify collection still named: " . $title . ")";
            $this->log("CollectionsConflictResolver::keepDolibarrName - " . $message, LOG_INFO);

            return ['success' => true, 'action' => 'kept_dolibarr', 'message' => $message];

        } catch (\Throwable $e) {
            $this->log("CollectionsConflictResolver::keepDolibarrName - " . $e->getMessage(), LOG_ERR);
            return ['success' => false, 'message' => "Error keeping the Dolibarr name: " . $e->getMessage()];
        }
    }

    /**
     * Update Dolibarr category from Shopify collection
     *
     * @param array $conflict Conflict details
     * @return array Resolution result
     */
    private function updateDolibarrFromShopify($conflict)
    {
        global $user;

        try {
            $shopifyData = $conflict['shopify_data'];
            
            $category = new Categorie($this->db);
            if ($category->fetch($conflict['dolibarr_category_id']) <= 0) {
                throw new Exception("catégorie " . (int) $conflict['dolibarr_category_id'] . " introuvable ou illisible");
            }
            CollectionsUtils::inTransaction($this->db, function () use ($category, $conflict, $shopifyData, $user) {
                $category->label = $shopifyData['title'];
                if (trim((string) ($shopifyData['description'] ?? '')) !== '') { // vide ou absente chez Shopify : n'efface jamais celle de Dolibarr
                    $category->description = $shopifyData['description'];
                }
                if ($category->update($user) <= 0) {
                    throw new Exception(CollectionsUtils::failureCause($this->db, $category));
                }
                $this->saveMapping($conflict, $shopifyData['title'], $shopifyData['title']);
            });

            return [
                'success' => true,
                'action' => 'updated_dolibarr',
                'message' => "Updated Dolibarr category with Shopify data"
            ];

        } catch (\Throwable $e) {
            $this->log("Error updating Dolibarr from Shopify: " . $e->getMessage(), LOG_ERR);
            return [
                'success' => false,
                'message' => "Error updating Dolibarr: " . $e->getMessage()
            ];
        }
    }

    /**
     * Enregistre les noms que les deux côtés ont maintenant (le conflit ne revient donc pas), ou lève la cause de l'échec.
     *
     * @param array  $conflict Conflict details
     * @param string $label    Nom de la catégorie Dolibarr
     * @param string $title    Titre de la collection Shopify
     * @return void
     * @throws Exception
     */
    private function saveMapping($conflict, $label, $title)
    {
        $saved = $this->collectionsUtils->createOrUpdateMapping(
            $conflict['dolibarr_category_id'],
            $label,
            $conflict['shopify_collection_id'],
            'gid://shopify/Collection/' . $conflict['shopify_collection_id'],
            trim((string) $title),
            !empty($conflict['sync_direction']) ? $conflict['sync_direction'] : 'dol_to_shop' // 'external_managed' compris
        );
        if (!$saved) {
            throw new Exception("correspondance non enregistrée : " . CollectionsUtils::failureCause($this->db));
        }
    }

    /**
     * Charge une catégorie Dolibarr (point d'entrée unique, surchargeable en test).
     *
     * @param int $categoryId Category ID
     * @return array{0:int,1:Categorie} Code retour de Categorie::fetch() et l'objet
     */
    protected function fetchDolibarrCategory($categoryId)
    {
        $category = new Categorie($this->db);
        $result = $category->fetch($categoryId);
        return [$result, $category];
    }

    /**
     * Get Dolibarr category data — TRI-ÉTAT (2.6.3).
     * `present` : fetch() > 0 ; `absent_confirmed` : fetch() == 0 (catégorie introuvable) ;
     * `unknown` : fetch() < 0 (erreur SQL) ou exception — jamais une absence.
     *
     * @param int $categoryId Category ID
     * @return array{state: string, data: array|null}
     */
    private function getDolibarrCategoryData($categoryId)
    {
        try {
            list($result, $category) = $this->fetchDolibarrCategory($categoryId);

            if ($result > 0) {
                return [
                    'state' => ShopifyApi::PRESENCE_PRESENT,
                    'data' => [
                        'id' => $category->id,
                        'label' => $category->label,
                        'description' => $category->description ?? ''
                    ]
                ];
            }
            if ($result == 0) {
                return ['state' => ShopifyApi::PRESENCE_ABSENT, 'data' => null];
            }
            $this->log("Error fetching Dolibarr category {$categoryId}: Categorie::fetch() returned {$result}", LOG_ERR);
        } catch (Throwable $e) {
            $this->log("Error fetching Dolibarr category {$categoryId}: " . $e->getMessage(), LOG_ERR);
        }

        return ['state' => ShopifyApi::PRESENCE_UNKNOWN, 'data' => null];
    }

    /**
     * Get Shopify collection data — TRI-ÉTAT (2.6.3), via ShopifyApi::getCollectionPresence()
     * (jamais la lecture historique, qui rend null sur absence ET sur panne).
     *
     * @param string $collectionId Collection ID
     * @return array{state: string, data: array|null}
     */
    private function getShopifyCollectionData($collectionId)
    {
        try {
            $presence = $this->shopifyApi->getCollectionPresence($collectionId);

            if ($presence['state'] === ShopifyApi::PRESENCE_PRESENT) {
                $collection = $presence['collection'];
                return [
                    'state' => ShopifyApi::PRESENCE_PRESENT,
                    'data' => [
                        'id' => $collection->legacyResourceId ?? null,
                        'title' => $collection->title ?? '',
                        'description' => $collection->description ?? '',
                        'createdAt' => $collection->createdAt ?? null,
                        'updatedAt' => $collection->updatedAt ?? null
                    ]
                ];
            }
            if ($presence['state'] === ShopifyApi::PRESENCE_ABSENT) {
                return ['state' => ShopifyApi::PRESENCE_ABSENT, 'data' => null];
            }
        } catch (Throwable $e) {
            $this->log("Error fetching Shopify collection {$collectionId}: " . $e->getMessage(), LOG_ERR);
        }

        return ['state' => ShopifyApi::PRESENCE_UNKNOWN, 'data' => null];
    }

    // Additional helper methods for deletion handling would be implemented here
    // deleteShopifyCollection(), recreateShopifyCollection(), etc.

    /**
     * Resolve all conflicts automatically (POST `resolve_conflicts`, derrière verifToken()).
     *
     * Seul endroit qui persiste la suppression d'une correspondance détectée par ce service :
     * uniquement quand les DEUX côtés sont `absent_confirmed` (jamais sur un côté `unknown`).
     *
     * @return array Results summary
     */
    public function resolveAllConflicts()
    {
        $scan = $this->scanMappings();
        $conflicts = $scan['conflicts'];
        $results = [
            'total_conflicts' => count($conflicts),
            'resolved' => 0,
            'failed' => 0,
            'marked_deleted' => 0,
            'errors' => []
        ];

        foreach ($conflicts as $conflict) {
            $resolution = $this->resolveConflict($conflict);
            
            if (!empty($resolution['success'])) {
                $results['resolved']++;
            } else {
                $results['failed']++;
                $results['errors'][] = $resolution['message'] ?? ($resolution['reason'] ?? 'Conflict not resolved');
            }
        }

        foreach ($scan['both_absent_ids'] as $mappingId) {
            if ($this->collectionsUtils->markAsDeleted($mappingId)) {
                $results['marked_deleted']++;
            }
        }

        $this->log("Conflict resolution completed. Resolved: {$results['resolved']}, Failed: {$results['failed']}, Marked deleted (absent both sides): {$results['marked_deleted']}", LOG_INFO);
        
        return $results;
    }
}
