<?php
/**
 * @file        class/api_doli2shop.class.php
 * @brief       Socle API REST Dolibarr NATIVE du module Doli2Shop (lecture seule, Story 54-1)
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.11
 * @since       2.5.0
 * @link        https://doli2shop.ptitetete.org
 */

use Luracast\Restler\RestException;

// Protection contre accès direct
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}

// Pré-charger le core date.lib.php avant lib/compatibility.lib.php (tiré par LoggerTrait via
// StoreService). Depuis 2.6.0 compatibility.lib.php charge lui-même date.lib.php du cœur au lieu de
// polyfiller dol_time_plus_duree() ; ce pré-chargement est conservé comme ceinture, sans effet.
if (defined('DOL_DOCUMENT_ROOT') && is_file(DOL_DOCUMENT_ROOT . '/core/lib/date.lib.php')) {
    require_once DOL_DOCUMENT_ROOT . '/core/lib/date.lib.php';
}

require_once dirname(__FILE__) . '/storeservice.class.php';
require_once dirname(__FILE__) . '/../lib/version.lib.php';

// Story 54-2 : endpoints d'action — dépendances des services réutilisés STRICTEMENT
// (aucune logique métier dupliquée, cf. Dev Notes story 54-2).
require_once dirname(__FILE__) . '/syncflowpolicy.class.php';
require_once dirname(__FILE__) . '/shopifystocktrigger.class.php';
require_once dirname(__FILE__) . '/stockrecalageservice.class.php';
require_once dirname(__FILE__) . '/shopifyordermanager.class.php';
require_once dirname(__FILE__) . '/importproducts.class.php';
require_once dirname(__FILE__) . '/actionlogger.class.php';
require_once dirname(__FILE__) . '/orderimportfailure.class.php'; // 2.6.3 : commandes en échec d'import
require_once dirname(__FILE__) . '/orderlinksverifier.class.php'; // 2.6.3 : contrôle des liaisons de commandes
require_once dirname(__FILE__) . '/storesettings.class.php'; // préfixes de commande par boutique
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php'; // doli2shopStoreSyncAllowed() (gate licence)

/**
 * File for API class Doli2Shop
 *
 * Expose des endpoints de LECTURE SEULE pour diagnostiquer/piloter une
 * installation Doli2Shop sans navigateur ni session admin (agent externe
 * autorisé : IA type Claude + skill, script de monitoring, outil support).
 * Auth standard Dolibarr (DOLAPIKEY) + droit dédié `doli2shop->api_read`.
 *
 * Préfixe URL : /api/index.php/doli2shop/...
 *
 * Endpoints exposés (Story 54-1, lecture) :
 *   GET /doli2shop/status             → version, boutiques, directions de sync, dernier recalage, compteurs
 *   GET /doli2shop/stores             → liste des boutiques (projection whitelist, AUCUN secret)
 *   GET /doli2shop/mappings/products  → mappings produits Dolibarr <-> Shopify, paginés/filtrés
 *   GET /doli2shop/actionlog          → journal d'actions module, paginé/filtré
 *
 * Endpoints exposés (Story 54-2, actions — droit `doli2shop->api_operate` requis, INDÉPENDANT
 * de `api_read` : un token operate-only peut agir sans lire) :
 *   POST /doli2shop/stock/push/{productId}    → push stock ciblé d'UN produit vers Shopify
 *   POST /doli2shop/stock/recalage            → traite UN lot de recalage stock (confirm=1 requis)
 *   POST /doli2shop/orders/catchup            → rattrapage commandes Shopify manquantes
 *   POST /doli2shop/orders/contacts/backfill  → rattrapage du contact de livraison des commandes déjà importées (2.6.3)
 *   POST /doli2shop/products/sync/{productId} → resync ciblée Dolibarr → Shopify d'UN produit
 *
 * ⚠ Prérequis droits `POST /orders/catchup` : `ShopifyOrderManager` (réutilisé tel quel, aucune
 * logique dupliquée) exige EN PLUS, pour l'utilisateur propriétaire du token API, les droits
 * Dolibarr STANDARD société (lire/créer), commande (lire/créer), produit (lire), facture
 * (créer/valider) — sans quoi l'appel échoue en 403 explicite (jamais un 500 opaque).
 *
 * @access protected
 * @class  DolibarrApiAccess {@requires user,external}
 */
class Doli2Shop extends DolibarrApi
{
    /**
     * Constructeur
     */
    public function __construct()
    {
        global $db;
        $this->db = $db;
    }

    // =========================================================================
    // HELPERS PRIVÉS (protected pour rester mockables en test — onlyMethods())
    // =========================================================================

    /**
     * Vérifie le droit dédié `doli2shop->api_read`, distinct des droits UI
     * (`read`/`write`/`delete`). Lève une RestException 403 si absent.
     *
     * Le contrôle DOLAPIKEY (401 si absent/invalide) est géré en amont par
     * le framework Restler/Dolibarr (annotation de classe ci-dessus) — cette
     * méthode ne gère QUE l'autorisation applicative (droit métier).
     *
     * @return void
     * @throws RestException 403 Droit doli2shop->api_read manquant
     */
    protected function checkApiReadRight()
    {
        if (!DolibarrApiAccess::$user->hasRight('doli2shop', 'api_read')) {
            throw new RestException(403, "Droit doli2shop->api_read requis");
        }
    }

    /**
     * Résout l'entity Dolibarr à utiliser pour filtrer les requêtes (garde
     * multi-entity systématique — invariant §14 CLAUDE.dolibarr.md).
     *
     * @return int Entity courante de l'utilisateur authentifié (fallback $conf->entity)
     */
    protected function getRequestEntity()
    {
        global $conf;
        if (isset(DolibarrApiAccess::$user) && DolibarrApiAccess::$user !== null && isset(DolibarrApiAccess::$user->entity) && (int) DolibarrApiAccess::$user->entity > 0) {
            return (int) DolibarrApiAccess::$user->entity;
        }
        return isset($conf->entity) ? (int) $conf->entity : 1;
    }

    /**
     * Clamp la pagination : défaut 100 si absent/0/négatif, max 500.
     *
     * @param  int $limit Limite demandée
     * @return int         Limite clampée dans [1, 500]
     */
    protected function clampLimit($limit)
    {
        $limit = (int) $limit;
        if ($limit <= 0) {
            return 100;
        }
        if ($limit > 500) {
            return 500;
        }
        return $limit;
    }

    /**
     * Valide un filtre de date au format AAAA-MM-JJ (chaîne vide = pas de filtre, autorisé).
     * Rejette tout autre format (ex: epoch, DD/MM/YYYY) avec une 400 explicite.
     *
     * @param  mixed  $value     Valeur reçue
     * @param  string $fieldName Nom du champ (pour le message d'erreur)
     * @return void
     * @throws RestException 400 Format de date invalide
     */
    protected function assertValidDateOrEmpty($value, $fieldName)
    {
        if ($value === '' || $value === null) {
            return;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value)) {
            throw new RestException(400, $fieldName . ' : format invalide, attendu AAAA-MM-JJ (reçu "' . $value . '")');
        }
        list($y, $m, $d) = array_map('intval', explode('-', (string) $value));
        if (!checkdate($m, $d, $y)) {
            throw new RestException(400, $fieldName . ' : date invalide (' . $value . ')');
        }
    }

    /**
     * Vérifie le droit dédié `doli2shop->api_operate`, INDÉPENDANT de `api_read` (un token
     * operate-only peut agir sans lire — droits Dolibarr indépendants, documenté Dev Notes
     * story 54-2). Lève une RestException 403 si absent.
     *
     * @return void
     * @throws RestException 403 Droit doli2shop->api_operate manquant
     */
    protected function checkApiOperateRight()
    {
        if (!DolibarrApiAccess::$user->hasRight('doli2shop', 'api_operate')) {
            throw new RestException(403, "Droit doli2shop->api_operate requis");
        }
    }

    /**
     * Résout un `store_id` optionnel (0 = pas de scoping boutique) en objet boutique validé
     * entity, pour les 3 endpoints d'action qui acceptent ce paramètre (recalage, catchup,
     * products/sync). Invariant §14 CLAUDE.dolibarr.md : jamais de filtre si storeId <= 0.
     *
     * @param  int $storeId Rowid boutique demandé (0 = pas de scoping)
     * @param  int $entity  Entity courante de l'utilisateur API
     * @return object|null  Boutique validée (entity OK), ou null si $storeId <= 0
     * @throws RestException 404 store_id inconnu ou hors entity
     */
    protected function resolveOptionalStore($storeId, $entity)
    {
        $storeId = (int) $storeId;
        if ($storeId <= 0) {
            return null;
        }

        $store = $this->createStoreService($entity)->fetch($storeId);
        if ($store === null || (int) $store->entity !== (int) $entity) {
            throw new RestException(404, 'store_id inconnu ou hors entité (store_id=' . $storeId . ')');
        }

        // HIGH-2 (review 54-2) : un store_id valide mais DÉSACTIVÉ ou NON LICENCIÉ ne doit jamais
        // déclencher de vrais appels Shopify pour les endpoints qui n'ont pas la gate interne du
        // ShopifyStockTrigger (ordersCatchup, productsSync). On applique ici la MÊME gate que
        // pushStockForStore : boutique par défaut jamais bloquée (le helper le garantit), secondaire
        // désactivée/non licenciée = 409 explicite (invariant §14).
        if (empty($store->active)) {
            throw new RestException(409, 'Boutique désactivée — synchronisation refusée (store_id=' . $storeId . ')');
        }
        $licence = doli2shopStoreSyncAllowed($store);
        if (empty($licence['allowed'])) {
            throw new RestException(
                409,
                'Boutique non autorisée à synchroniser (licence: ' . ($licence['reason'] ?? 'inconnue') . ', store_id=' . $storeId . ')'
            );
        }
        return $store;
    }

    /**
     * Charge un produit Dolibarr en garantissant qu'il appartient à l'entity de l'utilisateur API
     * (CRITICAL review 54-2) : `Product::fetch($id)` du core NE filtre PAS par entity sur un id
     * numérique — sans ce contrôle, un token entity=2 pourrait pousser/resynchroniser un produit
     * d'entity=1. On renvoie le MÊME 404 que « introuvable » pour ne pas révéler l'existence du
     * produit dans une autre société.
     *
     * @param  int $productId
     * @param  int $entity
     * @return object  Instance de Product (texte libre : aucune classe citée, Restler n'en résout aucune, story 67-9)
     * @throws RestException 404 Produit introuvable OU hors entity
     */
    protected function fetchProductInEntityOrFail($productId, $entity)
    {
        $product = $this->createProduct($entity);
        if ($product->fetch($productId) <= 0 || (int) $product->entity !== (int) $entity) {
            throw new RestException(404, 'Produit Dolibarr introuvable (id=' . $productId . ')');
        }
        return $product;
    }

    /**
     * Projection WHITELIST des produits ignorés d'un lot de recalage (2.6.3). Contrairement aux `errorDetails`, ces
     * entrées ne portent AUCUN message brut d'infrastructure (SQL, exception, réponse Shopify) : le motif est un code
     * fermé et le message est un texte français composé par le module (référence produit, libellé de boutique).
     * Passer par sanitizeErrors() les remplacerait par un message générique et ôterait toute utilité à la liste ; la
     * projection ne laisse passer que les champs connus, typés.
     *
     * @param  mixed $skippedDetails Entrées de StockRecalageService::processBatch()['skippedDetails']
     * @return array Entrées {productId, reference, storeId, storeLabel, reason, kind, message}
     */
    protected function projectSkippedDetails($skippedDetails)
    {
        $out = array();
        if (!is_array($skippedDetails)) {
            return $out;
        }
        foreach ($skippedDetails as $detail) {
            if (!is_array($detail)) {
                continue;
            }
            $out[] = array(
                'productId' => isset($detail['productId']) ? (int) $detail['productId'] : 0,
                'reference' => isset($detail['reference']) ? (string) $detail['reference'] : '',
                'storeId' => isset($detail['storeId']) ? (int) $detail['storeId'] : 0,
                'storeLabel' => isset($detail['storeLabel']) ? (string) $detail['storeLabel'] : '',
                'reason' => isset($detail['reason']) ? (string) $detail['reason'] : '',
                'kind' => isset($detail['kind']) ? (string) $detail['kind'] : '',
                'message' => isset($detail['message']) ? (string) $detail['message'] : '',
            );
        }
        return $out;
    }

    /**
     * Sanitise un tableau d'erreurs remontées par un service avant de le renvoyer dans une réponse
     * API (HIGH-1 review 54-2) : les `$service->errors`/`errorDetails` concatènent des messages
     * bruts (SQL lasterror, exceptions Guzzle réseau, getMessage arbitraires) qui ne doivent JAMAIS
     * fuiter vers un tiers. Le détail complet part en `dol_syslog` ; la réponse ne conserve qu'un
     * message générique par erreur (l'agent connaît ainsi le NOMBRE d'erreurs, pas leur contenu infra).
     *
     * @param  mixed  $errors  Tableau d'erreurs du service (ou vide)
     * @param  string $context Nom de l'action (pour le log serveur)
     * @return array  Messages génériques (même cardinalité que $errors)
     */
    protected function sanitizeErrors($errors, $context)
    {
        if (empty($errors) || !is_array($errors)) {
            return array();
        }
        $out = array();
        foreach ($errors as $i => $err) {
            if (function_exists('dol_syslog')) {
                dol_syslog(
                    'Doli2Shop::' . $context . ' - erreur service #' . $i . ': '
                        . (is_string($err) ? $err : json_encode($err)),
                    LOG_ERR
                );
            }
            $out[] = "Erreur lors de l'action (détail en logs serveur)";
        }
        return $out;
    }

    /**
     * Gabarit commun d'exécution d'une action (Task 1, AC #7/#8) : exécute la closure et
     * normalise TOUTE exception imprévue en `RestException(500, message générique)` — le détail
     * complet part en `dol_syslog`, JAMAIS dans la réponse API (aucune stack trace, aucun détail
     * d'infra/credentials). Les `RestException` intentionnelles levées par l'action elle-même
     * (400/403/404/409, déjà normalisées) traversent SANS transformation.
     *
     * @param  string   $actionName Nom court de l'action (pour le message de log serveur)
     * @param  callable $action     Closure exécutant l'action, retourne le tableau de réponse
     * @return array Résultat de l'action
     * @throws RestException Propagée telle quelle si levée par l'action, sinon 500 générique
     */
    protected function runAction($actionName, callable $action)
    {
        try {
            return $action();
        } catch (RestException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if (function_exists('dol_syslog')) {
                dol_syslog('Doli2Shop::' . $actionName . ' - Exception non gérée: ' . $e->getMessage(), LOG_ERR);
            }
            throw new RestException(500, "Erreur interne lors de l'exécution de l'action « " . $actionName . " » — voir les logs serveur");
        }
    }

    /**
     * Journalise une action API (AC #6) — non-bloquant par construction (ActionLogger::log()
     * avale toute exception). Story 54-2 : transmet le 8ᵉ paramètre `fk_store` (comble la dette
     * v2.3.9 — la colonne existait mais aucun writer ne la renseignait).
     *
     * @param  string   $actionType Type d'action (constante ActionLogger::TYPE_*)
     * @param  string|null $objectType Type d'objet Dolibarr concerné (ou null)
     * @param  int|null $objectId   Rowid de l'objet concerné (ou null)
     * @param  string   $result     Résultat (constante ActionLogger::RESULT_*)
     * @param  string   $message    Message court
     * @param  int|null $fkStore    Rowid boutique concernée (null = non applicable/toutes)
     * @return void
     */
    protected function logApiAction($actionType, $objectType, $objectId, $result, $message, $fkStore = null)
    {
        ActionLogger::log($this->db, $this->getRequestEntity(), $actionType, $objectType, $objectId, $result, $message, $fkStore);
    }

    // =========================================================================
    // COLLABORATEURS MOCKABLES (protected — onlyMethods() en test, pattern
    // createStockTrigger() de StockRecalageService)
    // =========================================================================

    /**
     * @param  int $entity
     * @return object  Instance de Product (texte libre : aucune classe citée, Restler n'en résout aucune, story 67-9)
     */
    protected function createProduct($entity)
    {
        return new Product($this->db);
    }

    /**
     * Factory protégée SyncFlowPolicy (Story 53-3, site 7 — remplace createSyncUtils()).
     *
     * @param  int $entity
     * @return object  Instance de SyncFlowPolicy (texte libre : aucune classe citée, Restler n'en résout aucune, story 67-9)
     */
    protected function createSyncFlowPolicy($entity)
    {
        return new SyncFlowPolicy($this->db, $entity);
    }

    /**
     * @param  int $entity
     * @return object  Instance de ShopifyStockTrigger (texte libre : aucune classe citée, Restler n'en résout aucune, story 67-9)
     */
    protected function createStockTrigger($entity)
    {
        return new ShopifyStockTrigger($this->db, $entity);
    }

    /**
     * @param  int $entity
     * @return object  Instance de StockRecalageService (texte libre : aucune classe citée, Restler n'en résout aucune, story 67-9)
     */
    protected function createStockRecalageService($entity)
    {
        return new StockRecalageService($this->db, $entity);
    }

    /**
     * @param  int $entity
     * @return object  Instance de StoreService (texte libre : aucune classe citée, Restler n'en résout aucune, story 67-9)
     */
    protected function createStoreService($entity)
    {
        return new StoreService($this->db, $entity);
    }

    /**
     * @param  int         $entity
     * @param  object|null $store  Boutique validée (null = chemin historique entité/constantes)
     * @return object  Instance de importProducts (texte libre : aucune classe citée, Restler n'en résout aucune, story 67-9)
     */
    protected function createImportProducts($entity, $store)
    {
        return new importProducts($this->db, (int) $entity, $store);
    }

    /**
     * Factory brute (mockable) de `ShopifyOrderManager` — peut lever la `\Exception` native du
     * constructeur (`checkUserPermissions()`, cf. `instantiateOrderManagerOrFail()` qui la
     * mappe en 403 explicite).
     *
     * @param  int         $entity
     * @param  object|null $store  Boutique validée (null = chemin historique entité/constantes)
     * @return object  Instance de ShopifyOrderManager (texte libre : aucune classe citée, Restler n'en résout aucune, story 67-9)
     */
    protected function createOrderManager($entity, $store)
    {
        return new ShopifyOrderManager($this->db, $entity, $store);
    }

    /**
     * Instancie `ShopifyOrderManager` en mappant explicitement l'`Exception` de
     * `checkUserPermissions()` (droits Dolibarr standard manquants pour l'utilisateur du token
     * API) en `RestException(403)` — JAMAIS un 500 opaque (AC #4, P1 validation 2026-07-18).
     * Toute AUTRE exception du constructeur (ex. échec d'init `ShopifyApi`) est laissée
     * remonter : `runAction()` la normalisera en 500 générique.
     *
     * @param  int         $entity
     * @param  object|null $store
     * @return object  Instance de ShopifyOrderManager (texte libre : aucune classe citée, Restler n'en résout aucune, story 67-9)
     * @throws RestException 403 Droits Dolibarr standard manquants pour l'utilisateur du token API
     */
    protected function instantiateOrderManagerOrFail($entity, $store)
    {
        try {
            return $this->createOrderManager($entity, $store);
        } catch (\Exception $e) {
            if (strpos($e->getMessage(), ShopifyOrderManager::ERR_INSUFFICIENT_RIGHTS_PREFIX) !== false) {
                throw new RestException(
                    403,
                    "L'utilisateur API n'a pas les droits Dolibarr requis pour le rattrapage de commandes "
                        . "(société lire/créer, commande lire/créer, produit lire, facture créer/valider)"
                );
            }
            throw $e;
        }
    }

    // =========================================================================
    // ENDPOINTS D'ACTION (Story 54-2)
    // =========================================================================

    /**
     * Push stock ciblé d'UN produit Dolibarr vers Shopify (toutes boutiques mappées où le
     * produit est éligible — pas de scoping `store_id`, cf. `ShopifyStockTrigger::updateShopifyStock()`
     * qui boucle déjà sur les boutiques actives). Bypass du plafond de résolutions API : contexte
     * admin/agent délibéré, même statut que le recalage (Dev Notes story 54-2).
     *
     * @url POST /stock/push/{productId}
     *
     * @param int $productId ID du produit Dolibarr à pousser
     *
     * @return array {success, action, product_id, pushed_stock, errors[]}
     *
     * @throws RestException 401 Authentification DOLAPIKEY manquante ou invalide
     * @throws RestException 403 Droit doli2shop->api_operate manquant
     * @throws RestException 400 productId invalide
     * @throws RestException 404 Produit Dolibarr introuvable
     * @throws RestException 409 Synchronisation stock Dolibarr→Shopify désactivée en configuration
     * @throws RestException 503 Sens global fermé et liste des boutiques illisible (erreur base de données)
     * @throws RestException 500 Erreur interne (détail en logs serveur)
     */
    public function stockPush($productId)
    {
        $this->checkApiOperateRight();

        $productId = (int) $productId;
        if ($productId <= 0) {
            throw new RestException(400, 'productId invalide (reçu ' . $productId . ')');
        }

        $entity = $this->getRequestEntity();

        return $this->runAction('stock_push', function () use ($productId, $entity) {
            $this->fetchProductInEntityOrFail($productId, $entity); // CRITICAL : garde entity

            // Story 53-3 (site 7) : garde SyncFlowPolicy (flux stock, d2s, storeId=0 par conception —
            // push toutes boutiques mappées, cf. ShopifyStockTrigger::updateShopifyStock() ci-dessous).
            // Refus (409) seulement si AUCUNE cible (global ni boutique) ne peut recevoir le stock : une boutique
            // réglée dolibarr_to_shopify est poussée même si le sens global est fermé (garde décisive par boutique
            // dans ShopifyStockTrigger::prepareStockPush()).
            $stockPolicy = $this->createSyncFlowPolicy($entity);
            $globalStockAllowed = $stockPolicy->isAllowed(SyncFlowPolicy::FLOW_STOCK, 'dolibarr_to_shopify', 0);
            $stockStores = $globalStockAllowed
                ? null
                : $this->createStoreService($entity)->getAllOrNull(true);
            // Review 03/11 (point 5, décision mainteneur Q7) : liste des boutiques illisible (panne SQL) = 503, jamais le
            // 409 de configuration (un agent de monitoring lirait « désactivé » pour une panne transitoire). Précédent : status().
            if (!$globalStockAllowed && $stockStores === null) {
                if (function_exists('dol_syslog')) {
                    dol_syslog('Doli2Shop::stockPush - Liste des boutiques illisible (erreur SQL), sens global fermé : 503, aucun push (produit ID ' . $productId . ')', LOG_ERR);
                }
                throw new RestException(503, 'Erreur base de données en lisant les boutiques');
            }
            if (!$stockPolicy->isAllowedForAnyStore(SyncFlowPolicy::FLOW_STOCK, 'dolibarr_to_shopify', $stockStores)) {
                throw new RestException(
                    409,
                    'Synchronisation stock Dolibarr→Shopify désactivée en configuration — action refusée '
                        . '(jamais de faux succès)'
                );
            }

            // Contexte API = requête fraîche : reset des registres statiques process-scoped
            // (dédup, cache gate-licence, compteur plafond API) avant le push, pattern batch.
            ShopifyStockTrigger::resetPushRegistry();

            $trigger = $this->createStockTrigger($entity);
            $pushedStockOut = null;
            $result = $trigger->updateShopifyStock($productId, $pushedStockOut, true);

            $success = ($result === 0 && empty($trigger->errors));
            $this->logApiAction(
                ActionLogger::TYPE_STOCK_PUSH,
                'product',
                $productId,
                $success ? ActionLogger::RESULT_SUCCESS : ActionLogger::RESULT_ERROR,
                'API stock/push produit ID ' . $productId . ' : valeur poussée=' . ($pushedStockOut !== null ? $pushedStockOut : 'n/a')
            );

            return array(
                'success' => $success,
                'action' => 'stock_push',
                'product_id' => $productId,
                'pushed_stock' => $pushedStockOut,
                'errors' => $this->sanitizeErrors($trigger->errors, 'stock_push'),
            );
        });
    }

    /**
     * Traite UN lot de recalage initial en masse du stock Dolibarr → Shopify. L'agent appelant
     * boucle en ré-appelant avec `offset = nextOffset` tant que `hasMore` est vrai (même contrat
     * que l'UI admin JS). **`confirm=1` obligatoire à CHAQUE appel** (400 pédagogique sinon) :
     * action lourde (écrase le stock Shopify par les valeurs Dolibarr), exiger la confirmation à
     * chaque lot est le choix le plus protecteur (documenté Dev Notes story 54-2, décision dev).
     *
     * @url POST /stock/recalage
     *
     * @param int $confirm  Confirmation explicite de l'action lourde (1 = confirmé, sinon 400)
     * @param int $offset   Décalage de pagination du lot (défaut 0)
     * @param int $store_id Rowid boutique optionnel (0 = toutes les boutiques de l'entité)
     *
     * @return array {success, action, processed, pushed, errors, skipped, structuralSkipped, hasMore, nextOffset, total, errorDetails[], skippedDetails[]}
     *               2.6.3 : `skipped` (nombre) additionne désormais les produits n'ayant RIEN reçu sans erreur (SKU sans
     *               correspondance, aucun emplacement, boutique non licenciée…) ; `skippedDetails` les détaille
     *               (`productId`, `reference`, `storeId`, `storeLabel`, `reason`, `kind`, `message`) ; `structuralSkipped`
     *               compte à part les parents de déclinaisons. `success` reste fondé sur `errors === 0`.
     *
     * @throws RestException 401 Authentification DOLAPIKEY manquante ou invalide
     * @throws RestException 403 Droit doli2shop->api_operate manquant
     * @throws RestException 400 confirm != 1
     * @throws RestException 404 store_id inconnu ou hors entity
     * @throws RestException 500 Erreur interne (détail en logs serveur)
     */
    public function stockRecalage($confirm = 0, $offset = 0, $store_id = 0)
    {
        $this->checkApiOperateRight();

        if (!is_numeric($confirm) || (int) $confirm !== 1) {
            throw new RestException(
                400,
                "confirm=1 requis : action lourde — écrase le stock Shopify par les valeurs Dolibarr. "
                    . "Relancer l'appel avec le paramètre confirm=1 pour exécuter ce lot."
            );
        }

        $entity = $this->getRequestEntity();
        $offset = max(0, (int) $offset);

        return $this->runAction('stock_recalage', function () use ($offset, $store_id, $entity) {
            $store = $this->resolveOptionalStore($store_id, $entity);
            $storeId = $store !== null ? (int) $store->rowid : 0;

            $service = $this->createStockRecalageService($entity);
            $result = $service->processBatch($offset, $storeId);
            $total = $service->countMappedProducts($storeId);

            $success = ((int) $result['errors'] === 0);
            $this->logApiAction(
                ActionLogger::TYPE_STOCK_RECALAGE,
                null,
                null,
                $success ? ActionLogger::RESULT_SUCCESS : ActionLogger::RESULT_ERROR,
                'API stock/recalage lot offset=' . $offset . ' : ' . $result['pushed'] . ' poussés, '
                    . $result['errors'] . ' erreurs, ' . $result['skipped'] . ' ignorés'
                    . ((int) ($result['structuralSkipped'] ?? 0) > 0 ? ', ' . (int) $result['structuralSkipped'] . ' parents de déclinaisons' : ''),
                $storeId > 0 ? $storeId : null
            );

            return array(
                'success' => $success,
                'action' => 'stock_recalage',
                'processed' => $result['processed'],
                'pushed' => $result['pushed'],
                'errors' => $result['errors'],
                'skipped' => $result['skipped'],
                'structuralSkipped' => (int) ($result['structuralSkipped'] ?? 0),
                'hasMore' => $result['hasMore'],
                'nextOffset' => $result['nextOffset'],
                'total' => $total,
                'errorDetails' => $this->sanitizeErrors($result['errorDetails'], 'stock_recalage'),
                'skippedDetails' => $this->projectSkippedDetails($result['skippedDetails'] ?? array()),
            );
        });
    }

    /**
     * Rattrapage des commandes Shopify manquantes (comparaison Shopify vs Dolibarr sur une
     * fenêtre de recherche bornée).
     *
     * ⚠ Prérequis droits Dolibarr STANDARD (non-`doli2shop`) pour l'utilisateur propriétaire
     * du token API : société (lire/créer), commande (lire/créer), produit (lire), facture
     * (créer/valider) — le constructeur de `ShopifyOrderManager` les vérifie et lève une 403
     * explicite si absents (jamais un 500 opaque, AC #4).
     *
     * 2.6.3 : si la réception des commandes est désactivée (« Sens de synchronisation »), rien n'est listé chez Shopify
     * et la réponse est un succès à compteurs nuls avec la clé supplémentaire `reason` = `orders_import_disabled`.
     *
     * @url POST /orders/catchup
     *
     * @param int $lookback_hours Fenêtre de recherche en heures (défaut 168, borné 1..720)
     * @param int $store_id       Rowid boutique optionnel (0 = boutique par défaut/legacy)
     *
     * @return array {success, action, checked, missing, imported, failed, skipped_pending, errors[], reason (seulement si la réception des commandes est désactivée : orders_import_disabled)}
     *
     * @throws RestException 401 Authentification DOLAPIKEY manquante ou invalide
     * @throws RestException 403 Droit doli2shop->api_operate manquant, OU droits Dolibarr standard
     *                           manquants pour l'utilisateur du token API (cf. prérequis ci-dessus)
     * @throws RestException 400 lookback_hours hors bornes [1, 720]
     * @throws RestException 404 store_id inconnu ou hors entity
     * @throws RestException 500 Erreur interne (détail en logs serveur)
     */
    public function ordersCatchup($lookback_hours = 168, $store_id = 0)
    {
        $this->checkApiOperateRight();

        $lookbackHours = (int) $lookback_hours;
        if ($lookbackHours < 1 || $lookbackHours > 720) {
            throw new RestException(400, 'lookback_hours doit être compris entre 1 et 720 (reçu ' . $lookbackHours . ')');
        }

        $entity = $this->getRequestEntity();

        return $this->runAction('orders_catchup', function () use ($lookbackHours, $store_id, $entity) {
            $store = $this->resolveOptionalStore($store_id, $entity);
            $storeId = $store !== null ? (int) $store->rowid : 0;

            $orderManager = $this->instantiateOrderManagerOrFail($entity, $store);

            // 2.6.3 : réception des commandes désactivée → réponse de succès, compteurs à 0, raison explicite ; AUCUN appel
            // de liste chez Shopify (court-circuit explicite ici ET en tête de catchupMissingOrders()). Jamais une 500,
            // jamais un échec compté.
            if (!$orderManager->isOrderImportEnabled()) {
                $this->logApiAction(
                    ActionLogger::TYPE_ORDERS_CATCHUP,
                    null,
                    null,
                    ActionLogger::RESULT_SKIPPED,
                    'API orders/catchup lookback=' . $lookbackHours . 'h : ignoré, réception des commandes désactivée',
                    $storeId > 0 ? $storeId : null
                );

                return array(
                    'success' => true,
                    'action' => 'orders_catchup',
                    'checked' => 0,
                    'missing' => 0,
                    'imported' => 0,
                    'failed' => 0,
                    'skipped_pending' => 0,
                    'reason' => 'orders_import_disabled',
                    'errors' => array(),
                );
            }

            $counters = $orderManager->catchupMissingOrders($lookbackHours);

            $success = ((int) $counters['failed'] === 0);
            $this->logApiAction(
                ActionLogger::TYPE_ORDERS_CATCHUP,
                null,
                null,
                $success ? ActionLogger::RESULT_SUCCESS : ActionLogger::RESULT_ERROR,
                'API orders/catchup lookback=' . $lookbackHours . 'h : ' . $counters['checked'] . ' vérifiées, '
                    . $counters['imported'] . ' importées, ' . $counters['failed'] . ' échecs',
                $storeId > 0 ? $storeId : null
            );

            return array(
                'success' => $success,
                'action' => 'orders_catchup',
                'checked' => $counters['checked'],
                'missing' => $counters['missing'],
                'imported' => $counters['imported'],
                'failed' => $counters['failed'],
                'skipped_pending' => $counters['skipped_pending'],
                'errors' => $this->sanitizeErrors($orderManager->errors, 'orders_catchup'),
            );
        });
    }

    /**
     * Rattrapage du contact de livraison (et de facturation s'il manque) des commandes DÉJÀ importées qui n'en ont
     * pas : l'adresse est relue chez Shopify, commande par commande, puis le contact est créé (ou retrouvé) et lié
     * à la commande Dolibarr. Une commande qui a déjà un contact de livraison n'est ni sélectionnée ni modifiée.
     *
     * Par lots bornés : relancer avec `after_id` = `next_after_id` de la réponse précédente tant que `has_more` est
     * vrai. `confirm=0` (défaut) = simulation : compte les commandes candidates, SANS appel Shopify et SANS écriture.
     * Rejouer la route est sans effet sur les commandes déjà complétées.
     *
     * ⚠ Prérequis droits Dolibarr STANDARD (non-`doli2shop`) pour l'utilisateur propriétaire du token API : les mêmes
     * que `orders/catchup` (société, commande, produit, facture). Boutique : `store_id=0` = boutique par défaut de
     * l'entité ; sa licence est vérifiée comme pour une boutique secondaire (409 si refusée).
     *
     * Réponse de succès sans traitement, avec la clé supplémentaire `reason` : `orders_import_disabled` (réception des
     * commandes désactivée, « Sens de synchronisation »), `address_contacts_disabled` (réglage
     * DOLI2SHOP_ENABLE_ADDRESS_CONTACTS à 0 dans l'entité), `access_denied` (3 refus consécutifs de Shopify : accès
     * aux données client protégées à vérifier, le lot s'arrête). `reason=entity_mismatch` (`success=false`) : l'entité
     * du jeton API diffère de l'entité courante de Dolibarr, qui porte les réglages ; rien n'est lu ni écrit.
     *
     * Commandes de plus de 60 jours : sans l'accès `read_all_orders` (accordé par Shopify aux seules applications
     * approuvées), Shopify rend « commande introuvable » pour ces commandes. Une commande introuvable de 55 jours ou
     * plus est donc comptée à part (`shopify_not_found_old_order`) ; si tout le lot y tombe, `reason` =
     * `read_all_orders_possibly_missing`. Autres signaux : `reason` = `no_shipping_address_streak` (3 commandes de suite
     * sans adresse de livraison : accès aux données client protégées à vérifier ; le lot continue) et
     * `shopify_unavailable` (3 erreurs de suite : arrêt, `success=false`). À l'arrêt (`access_denied` ou
     * `shopify_unavailable`), `next_after_id` reprend juste avant la première commande de la série en échec.
     * `stopped_at_link_id` (arrêt seulement) = identifiant de liaison de la première commande de la série ; chaque entrée de
     * `errors_detail` porte son `link_id` : si la même série bloque à chaque relance (commande en échec persistant),
     * relancer avec `after_id` = `stopped_at_link_id` pour la dépasser. Un identifiant Shopify invalide est une erreur de
     * donnée : comptée dans `errors` (avec son `link_id`) mais jamais dans la série d'arrêt.
     *
     * @url POST /orders/contacts/backfill
     *
     * @param int    $confirm        0 (défaut) = simulation, 1 = exécute
     * @param int    $store_id       Rowid boutique (0 = boutique par défaut de l'entité)
     * @param int    $limit          Commandes traitées par appel (défaut 25, borné 1..50)
     * @param int    $after_id       Curseur : ne traite que les commandes d'identifiant de liaison > after_id (défaut 0)
     * @param string $since          AAAA-MM-JJ : commandes créées à partir de ce jour (optionnel)
     * @param int    $include_closed 1 = inclut les commandes livrées/clôturées (défaut 0)
     *
     * @return array {success, action, simulation, candidates, processed, completed, already_provided, no_shipping_address, shopify_not_found, shopify_not_found_old_order, access_denied, errors, has_more, next_after_id, errors_detail[], reason (selon le cas)}
     *
     * @throws RestException 401 Authentification DOLAPIKEY manquante ou invalide
     * @throws RestException 403 Droit doli2shop->api_operate manquant, OU droits Dolibarr standard manquants
     * @throws RestException 400 limit hors [1, 50], after_id négatif, since invalide, include_closed hors {0, 1}
     * @throws RestException 404 store_id inconnu ou hors entity
     * @throws RestException 409 Boutique désactivée ou non autorisée à synchroniser (licence)
     * @throws RestException 500 Erreur interne (détail en logs serveur)
     */
    public function ordersContactsBackfill($confirm = 0, $store_id = 0, $limit = 25, $after_id = 0, $since = '', $include_closed = 0)
    {
        $this->checkApiOperateRight();

        $limit = (int) $limit;
        if ($limit < 1 || $limit > 50) {
            throw new RestException(400, 'limit doit être compris entre 1 et 50 (reçu ' . $limit . ')');
        }
        $afterId = (int) $after_id;
        if ($afterId < 0) {
            throw new RestException(400, 'after_id doit être positif ou nul (reçu ' . $afterId . ')');
        }
        $includeClosed = (int) $include_closed;
        if ($includeClosed !== 0 && $includeClosed !== 1) {
            throw new RestException(400, 'include_closed doit valoir 0 ou 1 (reçu ' . $includeClosed . ')');
        }
        $since = trim((string) $since);
        $this->assertValidDateOrEmpty($since, 'since');
        $execute = ((int) $confirm === 1);

        $entity = $this->getRequestEntity();

        return $this->runAction('orders_contacts_backfill', function () use ($execute, $store_id, $limit, $afterId, $since, $includeClosed, $entity) {
            global $conf;

            $report = array(
                'success' => true,
                'action' => 'orders_contacts_backfill',
                'simulation' => !$execute,
                'candidates' => 0,
                'processed' => 0,
                'completed' => 0,
                'already_provided' => 0,
                'no_shipping_address' => 0,
                'shopify_not_found' => 0,
                'shopify_not_found_old_order' => 0,
                'access_denied' => 0,
                'errors' => 0,
                'has_more' => false,
                'next_after_id' => $afterId,
                'errors_detail' => array(),
            );

            // 1. Entité : les réglages (contacts d'adresse) sont lus dans l'entité COURANTE de Dolibarr ($conf), pas dans
            //    celle du jeton API : divergence = refus, jamais la lecture du réglage d'une autre entité.
            $currentEntity = isset($conf->entity) ? (int) $conf->entity : 0;
            if ($currentEntity !== (int) $entity) {
                $report['success'] = false;
                $report['reason'] = 'entity_mismatch';
                return $report;
            }

            // 2. Boutique (validée entité + active + licence si store_id > 0) ; store_id = 0 : boutique par défaut de
            //    l'entité, soumise au MÊME gate de licence (contrairement à orders/catchup). Aucune boutique en table
            //    (install historique) : aucun gate, comme le cron de rattrapage.
            $store = $this->resolveOptionalStore($store_id, $entity);
            if ($store === null) {
                $resolution = $this->createStoreService($entity)->resolveHistoricalStore();
                if (($resolution['status'] ?? '') === 'error') {
                    throw new RestException(503, 'Erreur base de données en résolvant la boutique par défaut');
                }
                $store = $resolution['store'] ?? null;
                if ($store !== null) {
                    $licence = doli2shopStoreSyncAllowed($store);
                    if (empty($licence['allowed'])) {
                        throw new RestException(
                            409,
                            'Boutique non autorisée à synchroniser (licence: ' . ($licence['reason'] ?? 'inconnue') . ', store_id=' . (int) $store->rowid . ')'
                        );
                    }
                }
            }

            $orderManager = $this->instantiateOrderManagerOrFail($entity, $store);
            if ((int) $orderManager->getEntityId() !== (int) $entity) {
                $report['success'] = false;
                $report['reason'] = 'entity_mismatch';
                return $report;
            }

            // 3. Sens de synchronisation : réception des commandes désactivée = succès à compteurs nuls.
            if (!$orderManager->isOrderImportEnabled()) {
                $report['reason'] = 'orders_import_disabled';
                return $report;
            }

            // 4. Réglage « contacts d'adresse » : un 0 posé exprès n'est jamais contourné.
            $addressContactsFlag = $orderManager->getAddressContactsFlag();
            if (empty($addressContactsFlag['value'])) {
                $report['reason'] = 'address_contacts_disabled';
                return $report;
            }

            // 5. Sélection (lecture base seule)
            $selection = $orderManager->findOrdersMissingAddressContacts($afterId, $limit, $since, $includeClosed === 1);
            if (!empty($selection['error'])) {
                throw new RestException(500, 'Erreur interne lors de la sélection des commandes — voir les logs serveur');
            }
            $rows = $selection['rows'];
            $report['candidates'] = count($rows);
            $report['has_more'] = !empty($selection['has_more']);
            if (!empty($rows)) {
                $report['next_after_id'] = (int) $rows[count($rows) - 1]['id'];
            }

            // 6. Simulation : ni appel Shopify, ni écriture.
            if (!$execute || empty($rows)) {
                return $report;
            }

            // 7. Exécution. Anti-boucle : les triggers ne renvoient rien vers Shopify pendant la passe (restauré dans
            //    tous les cas).
            $flagAlreadySet = (bool) getDolGlobalInt('SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS');
            if (!$flagAlreadySet) {
                $conf->global->SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS = 1;
            }
            $consecutiveDenied = 0;
            $consecutiveErrors = 0;
            $consecutiveNoAddress = 0;
            $seriesStartLinkId = 0;
            $seriesStartCursor = $afterId; // id juste avant la première commande de la série d'échecs en cours
            $lastProcessedId = $afterId;
            $stoppedEarly = false;
            try {
                foreach ($rows as $position => $row) {
                    if ($position > 0) {
                        $this->pauseBetweenShopifyCalls();
                    }

                    try {
                        $outcome = $orderManager->backfillAddressContactsForOrder((int) $row['fk_commande'], (string) $row['shopifyOrderId']);
                        $code = (string) ($outcome['code'] ?? 'error');
                    } catch (\Throwable $e) {
                        // Seul le nom de la classe est journalisé : le message peut porter une donnée personnelle (SQL, adresse).
                        $code = 'error';
                        $this->sanitizeErrors(array(get_class($e)), 'orders_contacts_backfill');
                    }

                    $report['processed']++;
                    $idBeforeThisOrder = $lastProcessedId;
                    $lastProcessedId = (int) $row['id'];

                    // Identifiant Shopify invalide : erreur déterministe de donnée, comptée en erreur mais hors des séries
                    // d'arrêt (elle ne dit rien de la disponibilité de Shopify).
                    if ($code === 'invalid_shopify_order_id') {
                        $report['errors']++;
                        $report['errors_detail'][] = array(
                            'link_id' => (int) $row['id'],
                            'dolibarr_order_id' => (int) $row['fk_commande'],
                            'message' => $this->sanitizeErrors(array('orders_contacts_backfill : code ' . $code), 'orders_contacts_backfill')[0],
                        );
                        continue;
                    }

                    // Séries d'échecs consécutifs : le curseur d'arrêt est l'id juste avant la première commande de la série.
                    if ($code !== 'access_denied' && $code !== 'error') {
                        $consecutiveDenied = 0;
                        $consecutiveErrors = 0;
                    }
                    if ($code === 'access_denied') {
                        $consecutiveErrors = 0;
                        $consecutiveNoAddress = 0;
                        if ($consecutiveDenied === 0) {
                            $seriesStartCursor = $idBeforeThisOrder;
                            $seriesStartLinkId = (int) $row['id'];
                        }
                        $consecutiveDenied++;
                        $report['access_denied']++;
                        if ($consecutiveDenied >= 3) {
                            // Même cause pour toutes les commandes : inutile d'insister.
                            $report['reason'] = 'access_denied';
                            $report['success'] = false;
                            $report['stopped_at_link_id'] = $seriesStartLinkId;
                            $lastProcessedId = $seriesStartCursor;
                            $stoppedEarly = true;
                            break;
                        }
                        continue;
                    }
                    if ($code === 'error') {
                        $consecutiveDenied = 0;
                        $consecutiveNoAddress = 0;
                        if ($consecutiveErrors === 0) {
                            $seriesStartCursor = $idBeforeThisOrder;
                            $seriesStartLinkId = (int) $row['id'];
                        }
                        $consecutiveErrors++;
                        $report['errors']++;
                        $report['errors_detail'][] = array(
                            'link_id' => (int) $row['id'],
                            'dolibarr_order_id' => (int) $row['fk_commande'],
                            'message' => $this->sanitizeErrors(array('orders_contacts_backfill : code error'), 'orders_contacts_backfill')[0],
                        );
                        if ($consecutiveErrors >= 3) {
                            // Shopify (ou la base) ne répond pas : la relance reprendra ces commandes.
                            $report['reason'] = 'shopify_unavailable';
                            $report['success'] = false;
                            $report['stopped_at_link_id'] = $seriesStartLinkId;
                            $lastProcessedId = $seriesStartCursor;
                            $stoppedEarly = true;
                            break;
                        }
                        continue;
                    }

                    if ($code === 'no_shipping_address') {
                        $consecutiveNoAddress++;
                        if ($consecutiveNoAddress >= 3 && !isset($report['reason'])) {
                            // Signal (le lot continue) : accès aux données client protégées probablement absent.
                            $report['reason'] = 'no_shipping_address_streak';
                        }
                    } else {
                        $consecutiveNoAddress = 0;
                    }

                    switch ($code) {
                        case 'completed':
                            $report['completed']++;
                            break;
                        case 'already_provided':
                            $report['already_provided']++;
                            break;
                        case 'no_shipping_address':
                            $report['no_shipping_address']++;
                            break;
                        case 'shopify_not_found':
                            $report['shopify_not_found']++;
                            break;
                        case 'shopify_not_found_old_order':
                            $report['shopify_not_found_old_order']++;
                            break;
                        case 'address_contacts_disabled':
                            // Réglage coupé en cours de lot : arrêt net, rien d'autre n'est tenté.
                            $report['reason'] = 'address_contacts_disabled';
                            $report['processed']--;
                            $lastProcessedId = max($afterId, (int) $row['id'] - 1);
                            $stoppedEarly = true;
                            break 2;
                        default:
                            // Code inconnu : traité comme une erreur isolée (jamais compté « complété »)
                            $report['errors']++;
                            break;
                    }
                }
            } finally {
                if (!$flagAlreadySet) {
                    unset($conf->global->SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS);
                }
            }

            // Tout le lot est introuvable chez Shopify ET ancien : l'accès read_all_orders manque probablement.
            if ($report['processed'] > 0 && $report['shopify_not_found_old_order'] === $report['processed'] && !isset($report['reason'])) {
                $report['reason'] = 'read_all_orders_possibly_missing';
            }

            // Curseur : dernière commande réellement traitée ; has_more si des candidates restent (arrêt anticipé compris).
            $report['next_after_id'] = $lastProcessedId;
            if ($stoppedEarly || $report['processed'] < $report['candidates']) {
                $report['has_more'] = true;
            }

            return $report;
        });
    }

    /**
     * Pause entre deux lectures Shopify d'un même lot (limitation de débit côté Shopify). Surchargeable en test.
     *
     * @return void
     */
    protected function pauseBetweenShopifyCalls()
    {
        usleep(500000);
    }

    /**
     * Dépôt des commandes en échec d'import (fabrique mockable).
     *
     * @param  int $entity
     * @return object  Instance de OrderImportFailure (texte libre : aucune classe citée, Restler n'en résout aucune, story 67-9)
     */
    protected function createOrderImportFailureStore($entity)
    {
        return new OrderImportFailure($this->db, (int) $entity);
    }

    /**
     * @param  int $entity
     * @return object  Instance de OrderLinksVerifier (texte libre : aucune classe citée, Restler n'en résout aucune, story 67-9)
     */
    protected function createOrderLinksVerifier($entity)
    {
        return new OrderLinksVerifier($this->db, (int) $entity);
    }

    /**
     * Préfixe de commande de chaque boutique (réglage par boutique, repli sur la configuration globale).
     *
     * @param  int      $entity
     * @param  object[] $stores Boutiques de l'entité
     * @return array rowid de boutique => préfixe
     */
    protected function readStoreOrderPrefixes($entity, array $stores)
    {
        $settings = new StoreSettings($this->db, (int) $entity);
        $prefixes = array();
        foreach ($stores as $store) {
            $prefixes[(int) $store->rowid] = (string) $settings->get((int) $store->rowid, 'ORDER_PREFIX', '');
        }
        return $prefixes;
    }

    /**
     * Client Shopify d'une boutique (lecture seule).
     *
     * @param  int    $entity
     * @param  object $store  Boutique de l'entité
     * @return object  Instance de ShopifyApi (texte libre : aucune classe citée, Restler n'en résout aucune, story 67-9)
     */
    protected function createShopifyApiForStore($entity, $store)
    {
        return ShopifyApi::forStore($this->db, $store, (int) $entity);
    }

    /**
     * Valide les paramètres de pagination communs aux deux routes des commandes en échec.
     *
     * @param  mixed $limit
     * @param  mixed $afterId
     * @return array [limit, after_id]
     * @throws RestException 400 limit hors [1, 50] ou after_id négatif
     */
    private function assertValidFailuresPaging($limit, $afterId): array
    {
        $limit = (int) $limit;
        if ($limit < 1 || $limit > 50) {
            throw new RestException(400, 'limit must be between 1 and 50 (got ' . $limit . ')');
        }
        $afterId = (int) $afterId;
        if ($afterId < 0) {
            throw new RestException(400, 'after_id must be zero or positive (got ' . $afterId . ')');
        }
        return array($limit, $afterId);
    }

    /**
     * Liste les commandes dont l'import a échoué (raison, source, tentatives, dates), SANS le message d'erreur.
     * Lecture seule. `store_id=0` = toutes les boutiques de l'entité ; `store_id` > 0 : cette boutique seulement (la boutique
     * par défaut inclut les lignes historiques `fk_store = 0`). Pagination par curseur : relancer avec `after_id` =
     * `next_after_id` tant que `has_more` est vrai.
     *
     * @url GET /orders/failures
     *
     * @param int    $store_id Rowid boutique (0 = toutes)
     * @param string $status   open (défaut), not_found, resolved, skipped ou all
     * @param int    $limit    Lignes par appel (défaut 25, borné 1..50)
     * @param int    $after_id Curseur : ne liste que les lignes d'identifiant > after_id (défaut 0)
     *
     * @return array {success, action, count, has_more, next_after_id, failures[]}
     *
     * @throws RestException 401 Authentification DOLAPIKEY manquante ou invalide
     * @throws RestException 403 Droit doli2shop->api_operate manquant
     * @throws RestException 400 limit hors [1, 50], after_id négatif, status inconnu
     * @throws RestException 404 store_id inconnu ou hors entity
     * @throws RestException 409 Boutique désactivée ou non autorisée à synchroniser (licence)
     * @throws RestException 500 Erreur interne (détail en logs serveur)
     */
    public function ordersFailures($store_id = 0, $status = 'open', $limit = 25, $after_id = 0)
    {
        $this->checkApiOperateRight();

        list($limit, $afterId) = $this->assertValidFailuresPaging($limit, $after_id);
        $status = trim((string) $status);
        $allowedStatuses = array(
            OrderImportFailure::STATE_OPEN,
            OrderImportFailure::STATE_NOT_FOUND,
            OrderImportFailure::STATE_RESOLVED,
            OrderImportFailure::STATE_SKIPPED,
        );
        if ($status === '') {
            $status = OrderImportFailure::STATE_OPEN;
        }
        if ($status !== 'all' && !in_array($status, $allowedStatuses, true)) {
            throw new RestException(400, 'status must be open, not_found, resolved, skipped or all (got ' . doli2shopNeutralizeForLog($status, 30) . ')');
        }

        $entity = $this->getRequestEntity();

        return $this->runAction('orders_failures', function () use ($store_id, $status, $limit, $afterId, $entity) {
            $store = $this->resolveOptionalStore($store_id, $entity);
            $storeId = ($store !== null) ? (int) $store->rowid : 0;
            $isSecondary = ($store !== null) ? empty($store->is_default) : false;

            $failureStore = $this->createOrderImportFailureStore($entity);
            $page = $failureStore->listFailures($storeId, $isSecondary, $status === 'all' ? array() : array($status), $afterId, $limit);
            if (!empty($page['error'])) {
                throw new RestException(500, 'Internal error while reading the failed orders - see the server logs');
            }
            $rows = $page['rows'];

            return array(
                'success' => true,
                'action' => 'orders_failures',
                'count' => count($rows),
                'has_more' => !empty($page['has_more']),
                'next_after_id' => !empty($rows) ? (int) $rows[count($rows) - 1]['id'] : $afterId,
                'failures' => $rows,
            );
        });
    }

    /**
     * Contrôle, en LECTURE SEULE, les liaisons commande Shopify / commande Dolibarr écrites par l'ancienne recherche
     * `ref_client LIKE` (2.1.7 à 2.6.2) : relit chez Shopify, par lot, le numéro de chaque identifiant lié et classe la
     * liaison (`ok`, `wrong_number`, `wrong_store`, `unverifiable`, `not_accessible`). Pour chaque liaison `wrong_*` : boutique,
     * commande Dolibarr, `ref_client`, numéro Shopify relu, nombre de factures et de paiements, présence d'expéditions.
     * Aucune écriture : la correction est manuelle (docs/ORDER_LINKS_VERIFY.md). Pagination par curseur sur l'identifiant de
     * liaison : relancer avec `after_id` = `next_after_id` tant que `has_more` est vrai.
     *
     * @url GET /orders/links/verify
     *
     * @param int $store_id Rowid boutique (0 = toutes)
     * @param int $limit    Liaisons par appel (défaut 25, borné 1..50)
     * @param int $after_id Curseur : ne contrôle que les liaisons d'identifiant > after_id (défaut 0)
     *
     * @return array {success, action, reason, checked, counts, has_more, next_after_id, links[]}
     *
     * @throws RestException 401 Authentification DOLAPIKEY manquante ou invalide
     * @throws RestException 403 Droit doli2shop->api_operate manquant
     * @throws RestException 400 limit hors [1, 50] ou after_id négatif
     * @throws RestException 404 store_id inconnu ou hors entity
     * @throws RestException 409 Boutique désactivée ou non autorisée à synchroniser (licence)
     * @throws RestException 500 Erreur interne (détail en logs serveur)
     */
    public function ordersLinksVerify($store_id = 0, $limit = 25, $after_id = 0)
    {
        $this->checkApiOperateRight();

        list($limit, $afterId) = $this->assertValidFailuresPaging($limit, $after_id);
        $entity = $this->getRequestEntity();

        return $this->runAction('orders_links_verify', function () use ($store_id, $limit, $afterId, $entity) {
            $store = $this->resolveOptionalStore($store_id, $entity);
            $storeId = ($store !== null) ? (int) $store->rowid : 0;
            $isSecondary = ($store !== null) ? empty($store->is_default) : false;

            $stores = $this->createStoreService($entity)->getAllOrNull();
            if ($stores === null) {
                throw new RestException(500, 'Internal error while reading the stores - see the server logs');
            }
            $storesById = array();
            $defaultStoreId = 0;
            foreach ($stores as $candidate) {
                $storesById[(int) $candidate->rowid] = $candidate;
                if (!empty($candidate->is_default)) {
                    $defaultStoreId = (int) $candidate->rowid;
                }
            }
            $prefixes = $this->readStoreOrderPrefixes($entity, $stores);

            // Une boutique secondaire désactivée ou non licenciée n'est jamais lue (même gate que les autres routes).
            $apiFor = function ($fkStore) use ($storesById, $entity) {
                $candidate = $storesById[(int) $fkStore] ?? null;
                if ($candidate === null || empty($candidate->active)) {
                    return null;
                }
                $licence = doli2shopStoreSyncAllowed($candidate);
                if (empty($licence['allowed'])) {
                    return null;
                }
                return $this->createShopifyApiForStore($entity, $candidate);
            };

            $report = $this->createOrderLinksVerifier($entity)->verifyBatch($prefixes, $defaultStoreId, $storeId, $isSecondary, $limit, $afterId, $apiFor);
            if (($report['error'] ?? null) === 'database_error') {
                throw new RestException(500, 'Internal error while reading the order links - see the server logs');
            }
            $response = array(
                'success' => !empty($report['success']),
                'action' => 'orders_links_verify',
                'checked' => (int) $report['checked'],
                'counts' => $report['counts'],
                'has_more' => !empty($report['has_more']),
                'next_after_id' => (int) $report['next_after_id'],
                'links' => $report['links'],
            );
            if (!empty($report['error'])) {
                $response['reason'] = (string) $report['error'];
            }
            return $response;
        });
    }

    /**
     * Relance l'import de commandes dont l'import a échoué (états `open` et `not_found`), commande par commande, par lots
     * bornés : relancer avec `after_id` = `next_after_id` tant que `has_more` est vrai. `confirm=0` (défaut) = simulation :
     * liste les commandes candidates, SANS appel Shopify et SANS écriture. Le plafond de relance automatique (`auto_tries`) du
     * rattrapage est ignoré ici. `shopify_order_id` cible UNE commande (tout état sauf résolu).
     *
     * ⚠ Prérequis droits Dolibarr STANDARD (non-`doli2shop`) pour l'utilisateur propriétaire du token API : les mêmes
     * que `orders/catchup`. Boutique : `store_id=0` = boutique par défaut de l'entité ; sa licence est vérifiée comme pour
     * une boutique secondaire (409 si refusée). Réponse de succès sans traitement avec `reason` : `orders_import_disabled`
     * (réception des commandes désactivée) ; `reason=entity_mismatch` (`success=false`) : entité du jeton différente de
     * l'entité courante de Dolibarr.
     *
     * @url POST /orders/failures/retry
     *
     * @param int    $confirm          0 (défaut) = simulation, 1 = exécute
     * @param int    $store_id         Rowid boutique (0 = boutique par défaut de l'entité)
     * @param int    $limit            Commandes relancées par appel (défaut 10, borné 1..50)
     * @param int    $after_id         Curseur : ne traite que les lignes d'identifiant > after_id (défaut 0)
     * @param string $shopify_order_id Identifiant Shopify d'UNE commande à relancer (optionnel, ^[1-9][0-9]{0,19}$)
     *
     * @return array {success, action, simulation, candidates, processed, resolved, still_failing, skipped, has_more, next_after_id, failures[], reason (selon le cas)}
     *
     * @throws RestException 401 Authentification DOLAPIKEY manquante ou invalide
     * @throws RestException 403 Droit doli2shop->api_operate manquant, OU droits Dolibarr standard manquants
     * @throws RestException 400 limit hors [1, 50], after_id négatif, shopify_order_id invalide
     * @throws RestException 404 store_id inconnu ou hors entity
     * @throws RestException 409 Boutique désactivée ou non autorisée à synchroniser (licence)
     * @throws RestException 500 Erreur interne (détail en logs serveur)
     */
    public function ordersFailuresRetry($confirm = 0, $store_id = 0, $limit = 10, $after_id = 0, $shopify_order_id = '')
    {
        $this->checkApiOperateRight();

        list($limit, $afterId) = $this->assertValidFailuresPaging($limit, $after_id);
        $shopifyOrderId = trim((string) $shopify_order_id);
        if ($shopifyOrderId !== '' && !OrderImportFailure::isValidShopifyOrderId($shopifyOrderId)) {
            throw new RestException(400, 'invalid shopify_order_id (positive integer of 1 to 20 digits expected)');
        }
        $execute = ((int) $confirm === 1);
        $entity = $this->getRequestEntity();

        return $this->runAction('orders_failures_retry', function () use ($execute, $store_id, $limit, $afterId, $shopifyOrderId, $entity) {
            global $conf;

            $report = array(
                'success' => true,
                'action' => 'orders_failures_retry',
                'simulation' => !$execute,
                'candidates' => 0,
                'processed' => 0,
                'resolved' => 0,
                'still_failing' => 0,
                'skipped' => 0,
                'has_more' => false,
                'next_after_id' => $afterId,
                'failures' => array(),
            );

            // 1. Entité : les réglages sont lus dans l'entité COURANTE de Dolibarr, pas dans celle du jeton.
            $currentEntity = isset($conf->entity) ? (int) $conf->entity : 0;
            if ($currentEntity !== (int) $entity) {
                $report['success'] = false;
                $report['reason'] = 'entity_mismatch';
                return $report;
            }

            // 2. Boutique : même résolution et même gate de licence que orders/contacts/backfill.
            $store = $this->resolveOptionalStore($store_id, $entity);
            if ($store === null) {
                $resolution = $this->createStoreService($entity)->resolveHistoricalStore();
                if (($resolution['status'] ?? '') === 'error') {
                    throw new RestException(503, 'Database error while resolving the default store');
                }
                $store = $resolution['store'] ?? null;
                if ($store !== null) {
                    $licence = doli2shopStoreSyncAllowed($store);
                    if (empty($licence['allowed'])) {
                        throw new RestException(
                            409,
                            'Store not allowed to synchronize (license: ' . ($licence['reason'] ?? 'unknown') . ', store_id=' . (int) $store->rowid . ')'
                        );
                    }
                }
            }

            $orderManager = $this->instantiateOrderManagerOrFail($entity, $store);
            if ((int) $orderManager->getEntityId() !== (int) $entity) {
                $report['success'] = false;
                $report['reason'] = 'entity_mismatch';
                return $report;
            }

            // 3. Sens de synchronisation : réception des commandes désactivée = succès à compteurs nuls.
            if (!$orderManager->isOrderImportEnabled()) {
                $report['reason'] = 'orders_import_disabled';
                return $report;
            }

            // 4. Sélection (lecture base seule) : états open et not_found ; une commande ciblée : tout état sauf résolu.
            $storeId = ($store !== null) ? (int) $store->rowid : 0;
            $isSecondary = ($store !== null) ? empty($store->is_default) : false;
            $statuses = ($shopifyOrderId !== '')
                ? array(OrderImportFailure::STATE_OPEN, OrderImportFailure::STATE_NOT_FOUND, OrderImportFailure::STATE_SKIPPED)
                : array(OrderImportFailure::STATE_OPEN, OrderImportFailure::STATE_NOT_FOUND);
            $page = $this->createOrderImportFailureStore($entity)->listFailures($storeId, $isSecondary, $statuses, $shopifyOrderId !== '' ? 0 : $afterId, $limit, $shopifyOrderId);
            if (!empty($page['error'])) {
                throw new RestException(500, 'Internal error while selecting the failed orders - see the server logs');
            }
            $rows = $page['rows'];
            $report['candidates'] = count($rows);
            $report['has_more'] = !empty($page['has_more']);
            if (!empty($rows)) {
                $report['next_after_id'] = (int) $rows[count($rows) - 1]['id'];
            }

            // 5. Simulation : ni appel Shopify, ni écriture.
            if (!$execute || empty($rows)) {
                $report['failures'] = $rows;
                return $report;
            }

            // 6. Exécution. Anti-boucle : les triggers ne renvoient rien vers Shopify pendant la passe (restauré dans tous les cas).
            $flagAlreadySet = (bool) getDolGlobalInt('SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS');
            if (!$flagAlreadySet) {
                $conf->global->SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS = 1;
            }
            $orderManager->importSource = OrderImportFailure::SOURCE_RETRY;
            $lastProcessedId = ($shopifyOrderId !== '') ? 0 : $afterId;
            $stoppedEarly = false;
            try {
                foreach ($rows as $position => $row) {
                    if ($position > 0) {
                        $this->pauseBetweenShopifyCalls();
                    }
                    $orderManager->errors = array();
                    $orderManager->lastFailureReadError = false;
                    try {
                        $result = (int) $orderManager->processSingleOrderFromWebhook((string) $row['shopify_order_id']);
                        $skipReason = $orderManager->lastSkipReason;
                    } catch (\Throwable $e) {
                        // Déjà enregistrée par la façade du gestionnaire. Seul le nom de la classe part en journal serveur.
                        $this->sanitizeErrors(array(get_class($e)), 'orders_failures_retry');
                        $result = -1;
                        $skipReason = null;
                    }

                    if ($result === 0 && $skipReason === ShopifyOrderManager::SKIP_REASON_ORDER_IMPORT_DISABLED) {
                        // Réception coupée en cours de lot : arrêt net, cette commande n'est pas comptée.
                        $report['reason'] = 'orders_import_disabled';
                        $stoppedEarly = true;
                        $row['outcome'] = 'not_run';
                        $report['failures'][] = $row;
                        break;
                    }

                    $report['processed']++;
                    $lastProcessedId = (int) $row['id'];
                    if ($result < 0 && !empty($orderManager->lastFailureReadError)) {
                        // Erreur de lecture Shopify non déterministe : le lot s'arrête, comme celui du rattrapage.
                        $report['still_failing']++;
                        $report['reason'] = 'shopify_unavailable';
                        $report['success'] = false;
                        $stoppedEarly = true;
                        $row['outcome'] = 'still_failing';
                        $report['failures'][] = $row;
                        break;
                    }
                    if ($result < 0) {
                        $report['still_failing']++;
                        $row['outcome'] = 'still_failing';
                    } elseif ($result > 0 || $skipReason === null || $skipReason === '') {
                        $report['resolved']++;
                        $row['outcome'] = 'resolved';
                    } else {
                        $report['skipped']++;
                        $row['outcome'] = 'skipped';
                    }
                    $report['failures'][] = $row;
                }
            } finally {
                if (!$flagAlreadySet) {
                    unset($conf->global->SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS);
                }
            }

            $this->logApiAction(
                ActionLogger::TYPE_ORDERS_CATCHUP,
                null,
                null,
                $report['still_failing'] === 0 ? ActionLogger::RESULT_SUCCESS : ActionLogger::RESULT_ERROR,
                'API orders/failures/retry: ' . $report['processed'] . ' retried, ' . $report['resolved'] . ' resolved, '
                    . $report['still_failing'] . ' still failing',
                $storeId > 0 ? $storeId : null
            );

            // Curseur : dernière ligne réellement traitée ; has_more si des candidates restent (arrêt anticipé compris).
            $report['next_after_id'] = $lastProcessedId;
            if ($stoppedEarly) {
                // Lot arrêté (réception coupée, panne Shopify) : relancer avec le même curseur ne mènerait nulle part.
                $report['has_more'] = false;
            } elseif ($report['processed'] < $report['candidates']) {
                $report['has_more'] = true;
            }

            return $report;
        });
    }

    /**
     * Resync ciblée d'UN produit Dolibarr → Shopify (jamais de tableau exposé côté API : un seul
     * produit par appel, protection durée d'exécution — Dev Notes story 54-2). Multi-boutiques :
     * `store_id` optionnel, cohérent avec le scoping du batch AJAX existant.
     *
     * @url POST /products/sync/{productId}
     *
     * @param int $productId ID du produit Dolibarr à resynchroniser
     * @param int $store_id  Rowid boutique optionnel (0 = toutes/legacy)
     *
     * @return array {success, action, product_id, result, errors[]} ATTENTION : `success` vaut true dès que `result` >= 0 ; il ne
     *               veut PAS dire « le produit est synchronisé ». Un produit REFUSÉ localement (par exemple une déclinaison liée à un
     *               parent, qu'on ne synchronise pas seule) rend `success` true, `result` 0 et un texte dans `errors[]` : `errors[]`
     *               fait foi pour les refus. Contrat inchangé (`success`, `result`) ; seul `errors[]` se remplit désormais
     *               pour un refus local.
     *
     * @throws RestException 401 Authentification DOLAPIKEY manquante ou invalide
     * @throws RestException 403 Droit doli2shop->api_operate manquant
     * @throws RestException 400 productId invalide
     * @throws RestException 404 Produit Dolibarr introuvable, OU store_id inconnu/hors entity
     * @throws RestException 500 Erreur interne (détail en logs serveur)
     */
    public function productsSync($productId, $store_id = 0)
    {
        $this->checkApiOperateRight();

        $productId = (int) $productId;
        if ($productId <= 0) {
            throw new RestException(400, 'productId invalide (reçu ' . $productId . ')');
        }

        $entity = $this->getRequestEntity();

        return $this->runAction('products_sync', function () use ($productId, $store_id, $entity) {
            $this->fetchProductInEntityOrFail($productId, $entity); // CRITICAL : garde entity

            $store = $this->resolveOptionalStore($store_id, $entity);
            $storeId = $store !== null ? (int) $store->rowid : 0;

            $importProducts = $this->createImportProducts($entity, $store);
            // importProductsManual() retourne un INT (pas un tableau) : >0 = nb synchronisé,
            // 0 = no-op (skip), <0 = erreur (Dev Notes story 54-2, précisions validation).
            $result = $importProducts->importProductsManual(array($productId));

            $success = ($result >= 0);
            $status = $result > 0 ? ActionLogger::RESULT_SUCCESS : ($result === 0 ? ActionLogger::RESULT_SKIPPED : ActionLogger::RESULT_ERROR);

            $errors = array();
            if ($result < 0 && !empty($importProducts->error)) {
                $errors = $this->sanitizeErrors(array($importProducts->error), 'products_sync');
            }

            // 2.6.7 : un refus LOCAL consigné par ImportProducts (déclinaison synchronisée seule, garde G0) est rapporté dans errors[]
            // (texte composé par le module, références neutralisées par doli2shopSanitizeLocalRefusalMessagesForApi() ; pas le message générique de sanitizeErrors(),
            // qui ôterait le texte du refus) ; `success` et `result` inchangés
            // (contrat épinglé). Un résultat 0 avec refus est journalisé en erreur, pas comme un simple « ignoré ».
            $refusalMessages = doli2shopSanitizeLocalRefusalMessagesForApi($importProducts->productRefusals);
            if (count($refusalMessages) > 0) {
                $errors = array_merge($errors, $refusalMessages);
                if ($result === 0) {
                    $status = ActionLogger::RESULT_ERROR;
                }
            }

            $this->logApiAction(
                ActionLogger::TYPE_PRODUCTS_SYNC,
                'product',
                $productId,
                $status,
                'API products/sync produit ID ' . $productId . ' : résultat=' . $result . (count($refusalMessages) > 0 ? ', ' . count($refusalMessages) . ' refus' : ''),
                $storeId > 0 ? $storeId : null
            );

            $response = array(
                'success' => $success,
                'action' => 'products_sync',
                'product_id' => $productId,
                'result' => $result,
                'errors' => $errors,
            );
            // 2.6.11 (review R2, Edge R2-E1 / gap G1, R3 Blind M1 / Edge R3-E3, puis R4 Blind L1 / L2) : un passage dont les images n'ont pas été envoyées n'est pas un envoi réussi. Trois familles distinctes :
            // REPORTÉES (reprise automatique au prochain cycle), BLOQUÉES (action requise : rien ne reprend seul) et ÉCRITURE RETENTÉE (plafond d'échecs transitoires d'écriture d'état : aucun renvoi chez
            // Shopify, écriture retentée à chaque cycle). Cette route n'est PAS un renvoi forcé : aucun texte ne parle d'une demande de renvoi forcé. Clés AJOUTÉES seulement dans ces cas
            // (contrat inchangé sinon : `success` et `result` ne bougent pas).
            $imagesDeferred = isset($importProducts->lastManualImagesDeferred) ? (int) $importProducts->lastManualImagesDeferred : 0;
            $imagesBlocked = isset($importProducts->lastManualImagesBlocked) ? (int) $importProducts->lastManualImagesBlocked : 0;
            $imagesStateRetried = isset($importProducts->lastManualImagesStateRetried) ? (int) $importProducts->lastManualImagesStateRetried : 0;
            if ($result >= 0) {
                $warnings = array();
                if ($imagesDeferred > 0) {
                    $response['images_deferred'] = $imagesDeferred;
                    $warnings[] = "Envoi des images reporté : aucune image n'est partie pour " . $imagesDeferred . " produit(s) lors de ce passage ; elles seront reprises automatiquement au prochain cycle de synchronisation.";
                }
                if ($imagesBlocked > 0) {
                    $response['images_blocked'] = $imagesBlocked;
                    // R5 (Blind M6 / Accept LOW-4) : une cause que « relancer » ne règle pas (clé `variant_media_restore` au-delà de la borne) n'est pas présentée comme corrigeable par une relance.
                    $imagesBlockedManual = isset($importProducts->lastManualImagesBlockedManual) ? (int) $importProducts->lastManualImagesBlockedManual : 0;
                    if ($imagesBlockedManual >= $imagesBlocked) {
                        $response['images_blocked_manual'] = $imagesBlockedManual;
                        $warnings[] = "Envoi des images BLOQUÉ : aucune image n'est partie pour " . $imagesBlocked . " produit(s) et la synchronisation ne les reprendra pas d'elle-même ; relancer la synchronisation ne règle pas cette cause (clé `variant_media_restore` de l'état des médias au-delà de la borne de taille) : consulter le journal du module et la rétablir à la main.";
                    } else {
                        $warnings[] = "Envoi des images BLOQUÉ : aucune image n'est partie pour " . $imagesBlocked . " produit(s) et la synchronisation ne les reprendra pas d'elle-même (lecture des médias Shopify durablement tronquée, ou état des médias impossible à écrire pour une cause permanente) : consulter le journal du module, corriger la cause, puis relancer la synchronisation.";
                    }
                }
                if ($imagesStateRetried > 0) {
                    $response['images_state_retried'] = $imagesStateRetried;
                    $warnings[] = "Envoi des images en attente : l'état des médias de " . $imagesStateRetried . " produit(s) n'a pas pu être écrit plusieurs fois de suite ; l'écriture est retentée à chaque cycle, sans renvoi chez Shopify, et la synchronisation reprend d'elle-même dès qu'elle réussit.";
                }
                if (!empty($warnings)) {
                    $response['warnings'] = $warnings;
                }
            }
            return $response;
        });
    }

    // =========================================================================
    // ENDPOINTS DE LECTURE (Story 54-1)
    // =========================================================================

    /**
     * Statut synthétique du module : version, boutiques déclarées/actives,
     * directions de synchronisation, dernier recalage stock, compteurs clés.
     *
     * AUCUN secret n'est jamais retourné par cet endpoint.
     *
     * Le bloc `sync` est en portée GLOBALE (constantes globales) : contrat documenté et épinglé (review 03/11, point 7),
     * pas une garantie sur les réglages par boutique, qui peuvent le surcharger. La valeur par boutique est dans le
     * diagnostic (`sync_flow_directions_per_store`). L'exposer ici changerait le format d'API (reporté en 2.7.0).
     *
     * @url GET /status
     *
     * @return array Statut du module (module_version, stores, sync, last_stock_recalage, mapped_products_count, pending_webhook_events)
     *
     * @throws RestException 401 Authentification DOLAPIKEY manquante ou invalide
     * @throws RestException 403 Droit doli2shop->api_read manquant
     */
    public function status()
    {
        $this->checkApiReadRight();

        $entity = $this->getRequestEntity();

        $storeService = new StoreService($this->db, $entity);
        $storesDeclared = $storeService->countAllOrNull();
        // M1 (review 54-1) : countAllOrNull() distingue erreur SQL (null) de "0 boutique" —
        // un agent de monitoring ne doit JAMAIS recevoir un 200 avec des compteurs à zéro
        // sur un simple hoquet DB (getAll() retourne [] dans les deux cas, ambigu).
        if ($storesDeclared === null) {
            throw new RestException(503, 'Erreur base de données en comptant les boutiques');
        }
        $activeStores = $storeService->getAll(true);

        $mappedProductsCount = 0;
        // 2.6.3 : lignes de boutiques supprimées (fantômes) exclues du compteur. Schéma non migré (table des
        // boutiques absente) : repli sur le comptage non filtré, jamais une erreur là où un nombre était rendu.
        $resql = false;
        foreach (array(true, false) as $liveStoresOnly) {
            $sql = 'SELECT COUNT(DISTINCT fk_product) as nb FROM ' . MAIN_DB_PREFIX . 'doli2shop_products';
            $sql .= ' WHERE entity = ' . (int) $entity;
            // 2.6.3 : la ligne provisoire d'un refus de rattachement (TEMP_LOCK_*) n'est pas un produit mappé.
            $sql .= " AND shopifyProductId NOT LIKE 'TEMP\\_LOCK\\_%'";
            if ($liveStoresOnly) {
                $sql .= doli2shopBuildLiveStoreSqlFilter(MAIN_DB_PREFIX, (int) $entity, 'fk_store');
            }
            $resql = $this->db->query($sql);
            if ($resql) {
                break;
            }
            dol_syslog('Doli2ShopApi status - comptage filtré en échec (' . $this->db->lasterror() . '), repli non filtré', LOG_WARNING);
        }
        if ($resql) {
            $obj = $this->db->fetch_object($resql);
            $mappedProductsCount = (int) ($obj->nb ?? 0);
        }

        // Compteur webhooks en attente : disponible à coût raisonnable (index
        // (status, tries, entity, date_reception) sur llx_doli2shop_webhook_events).
        // null si la requête échoue (jamais interprété comme "0 en attente").
        $pendingWebhookEvents = null;
        $sqlPending = 'SELECT COUNT(*) as nb FROM ' . MAIN_DB_PREFIX . 'doli2shop_webhook_events';
        // 2.6.3 : le statut 4 (événement trop gros pour la base, conservé en ligne minimale et à relire chez Shopify) est
        // aussi « en attente » : il attend la tâche planifiée comme le statut 0.
        $sqlPending .= ' WHERE status IN (0, 4) AND entity = ' . (int) $entity;
        $resqlPending = $this->db->query($sqlPending);
        if ($resqlPending) {
            $objPending = $this->db->fetch_object($resqlPending);
            $pendingWebhookEvents = (int) ($objPending->nb ?? 0);
        }

        return array(
            'module_version' => DOLI2SHOP_MODULE_VERSION,
            'stores' => array(
                'declared' => $storesDeclared,
                'active' => count($activeStores),
            ),
            'sync' => array(
                'orders_direction' => getDolGlobalString('DOLI2SHOP_SYNC_ORDERS_DIRECTION', 'shopify_to_dolibarr'),
                'stocks_direction' => getDolGlobalString('DOLI2SHOP_SYNC_STOCKS_DIRECTION', SyncFlowPolicy::DEFAULT_STOCKS_DIRECTION),
                'products_direction' => getDolGlobalString('DOLI2SHOP_SYNC_PRODUCTS_DIRECTION', 'both'),
                'use_virtual_stock' => (bool) getDolGlobalInt('DOLI2SHOP_USE_VIRTUAL_STOCK', 0),
                'sync_product_stocks' => (bool) getDolGlobalInt('DOLI2SHOP_SYNC_PRODUCT_STOCKS', 0),
            ),
            'last_stock_recalage' => array(
                'date' => getDolGlobalString('DOLI2SHOP_LAST_STOCK_RECALAGE', ''),
                'count' => getDolGlobalInt('DOLI2SHOP_LAST_STOCK_RECALAGE_COUNT', 0),
                'errors' => getDolGlobalInt('DOLI2SHOP_LAST_STOCK_RECALAGE_ERRORS', 0),
                'skipped' => getDolGlobalInt('DOLI2SHOP_LAST_STOCK_RECALAGE_SKIPPED', 0),
            ),
            'mapped_products_count' => $mappedProductsCount,
            'pending_webhook_events' => $pendingWebhookEvents,
        );
    }

    /**
     * Liste des boutiques Shopify configurées.
     *
     * Projection WHITELIST stricte, champ par champ : rowid, label, shop_domain,
     * active, is_default, license_status, token_reconnect_required, dates.
     * JAMAIS l'objet brut (qui porte access_token/refresh_token/api_secret/serial_number).
     *
     * @url GET /stores
     *
     * @return array Liste des boutiques (champs whitelistés uniquement)
     *
     * @throws RestException 401 Authentification DOLAPIKEY manquante ou invalide
     * @throws RestException 403 Droit doli2shop->api_read manquant
     */
    public function stores()
    {
        $this->checkApiReadRight();

        $entity = $this->getRequestEntity();
        $storeService = new StoreService($this->db, $entity);
        // M1 (review 54-1) : getAll() retourne [] aussi bien sur "0 boutique" que sur erreur
        // SQL — lever un 503 explicite sur erreur plutôt que renvoyer une liste vide trompeuse.
        if ($storeService->countAllOrNull() === null) {
            throw new RestException(503, 'Erreur base de données en listant les boutiques');
        }
        $stores = $storeService->getAll(false);

        $result = array();
        foreach ($stores as $store) {
            // Projection whitelist STRICTE — n'ajouter un champ ici qu'après
            // revue explicite (aucun credential ne doit jamais transiter).
            $result[] = array(
                'rowid' => (int) ($store->rowid ?? 0),
                'label' => (string) ($store->label ?? ''),
                'shop_domain' => (string) ($store->shop_domain ?? ''),
                'active' => (bool) ($store->active ?? 0),
                'is_default' => (bool) ($store->is_default ?? 0),
                'license_status' => (string) ($store->license_status ?? 'unknown'),
                'token_reconnect_required' => (bool) ($store->token_reconnect_required ?? 0),
                'date_creation' => $store->datec ?? null,
                'date_modification' => $store->tms ?? null,
            );
        }
        return $result;
    }

    /**
     * Mappings produits Dolibarr <-> Shopify (llx_doli2shop_products), paginés et filtrés.
     *
     * @url GET /mappings/products
     *
     * @param int    $fk_product Filtre exact sur l'id produit Dolibarr (0 = pas de filtre)
     * @param int    $fk_store   Filtre exact sur l'id boutique (0 = pas de filtre — la table n'a pas de fk_store=0 significatif hors legacy)
     * @param string $sku        Filtre exact sur la référence produit Dolibarr (llx_product.ref via JOIN — la table de mapping n'a pas de colonne sku)
     * @param int    $limit      Pagination : nombre de lignes (défaut 100, max 500)
     * @param int    $page       Pagination : numéro de page (0-indexé)
     *
     * @return array Liste des mappings (fk_product, product_ref, shopify_product_id, shopify_variant_id, fk_store, tms, last_stock_sync)
     *
     * @throws RestException 401 Authentification DOLAPIKEY manquante ou invalide
     * @throws RestException 403 Droit doli2shop->api_read manquant
     * @throws RestException 503 Erreur SQL
     */
    public function mappingsProducts($fk_product = 0, $fk_store = 0, $sku = '', $limit = 100, $page = 0)
    {
        $this->checkApiReadRight();

        $entity = $this->getRequestEntity();
        $limit = $this->clampLimit($limit);
        $page = max(0, (int) $page);
        $offset = $limit * $page;

        $sql = 'SELECT dp.id, dp.fk_product, p.ref as product_ref, dp.shopifyProductId, dp.shopifyVariantId,';
        $sql .= ' dp.fk_store, dp.tms, dp.last_stock_sync';
        $sql .= ' FROM ' . MAIN_DB_PREFIX . 'doli2shop_products as dp';
        $sql .= ' LEFT JOIN ' . MAIN_DB_PREFIX . 'product as p ON p.rowid = dp.fk_product';
        $sql .= ' WHERE dp.entity = ' . (int) $entity;
        // 2.6.3 : jamais la ligne provisoire d'un refus de rattachement (TEMP_LOCK_*) : ce n'est pas une correspondance.
        $sql .= " AND dp.shopifyProductId NOT LIKE 'TEMP\\_LOCK\\_%'";

        if ((int) $fk_product > 0) {
            $sql .= ' AND dp.fk_product = ' . (int) $fk_product;
        }
        if ((int) $fk_store > 0) {
            $sql .= ' AND dp.fk_store = ' . (int) $fk_store;
        }
        if ($sku !== '' && $sku !== null) {
            $sql .= " AND p.ref = '" . $this->db->escape($sku) . "'";
        }

        $sql .= ' ORDER BY dp.tms DESC';
        $sql .= $this->db->plimit($limit, $offset);

        $resql = $this->db->query($sql);
        if (!$resql) {
            throw new RestException(503, 'Erreur SQL mappings produits: ' . $this->db->lasterror());
        }

        $rows = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $rows[] = array(
                'id' => (int) $obj->id,
                'fk_product' => (int) $obj->fk_product,
                'product_ref' => $obj->product_ref,
                'shopify_product_id' => $obj->shopifyProductId,
                'shopify_variant_id' => $obj->shopifyVariantId,
                'fk_store' => (int) $obj->fk_store,
                'tms' => $obj->tms,
                'last_stock_sync' => $obj->last_stock_sync,
            );
        }
        return $rows;
    }

    /**
     * Journal d'actions du module (llx_doli2shop_action_log), paginé et filtré,
     * trié par date décroissante.
     *
     * @url GET /actionlog
     *
     * @param string $action_type Filtre exact sur le type d'action (ex: stock_recalage, order_auto_closed)
     * @param string $result      Filtre exact sur le résultat (success, error, skipped)
     * @param string $date_min    Filtre borne basse sur date_action, format AAAA-MM-JJ (400 si invalide)
     * @param string $date_max    Filtre borne haute sur date_action, format AAAA-MM-JJ (400 si invalide)
     * @param int    $fk_store    Filtre exact sur l'id boutique (0 = pas de filtre)
     * @param int    $limit       Pagination : nombre de lignes (défaut 100, max 500)
     * @param int    $page        Pagination : numéro de page (0-indexé)
     *
     * @return array Liste des entrées du journal (rowid, date_action, action_type, object_type, object_id, result, message, fk_store)
     *
     * @throws RestException 400 Format de date_min/date_max invalide
     * @throws RestException 401 Authentification DOLAPIKEY manquante ou invalide
     * @throws RestException 403 Droit doli2shop->api_read manquant
     * @throws RestException 503 Erreur SQL
     */
    public function actionlog($action_type = '', $result = '', $date_min = '', $date_max = '', $fk_store = 0, $limit = 100, $page = 0)
    {
        $this->checkApiReadRight();

        $this->assertValidDateOrEmpty($date_min, 'date_min');
        $this->assertValidDateOrEmpty($date_max, 'date_max');

        $entity = $this->getRequestEntity();
        $limit = $this->clampLimit($limit);
        $page = max(0, (int) $page);
        $offset = $limit * $page;

        $sql = 'SELECT rowid, date_action, action_type, object_type, object_id, result, message, fk_store';
        $sql .= ' FROM ' . MAIN_DB_PREFIX . 'doli2shop_action_log';
        $sql .= ' WHERE entity = ' . (int) $entity;

        if ($action_type !== '' && $action_type !== null) {
            $sql .= " AND action_type = '" . $this->db->escape($action_type) . "'";
        }
        if ($result !== '' && $result !== null) {
            $sql .= " AND result = '" . $this->db->escape($result) . "'";
        }
        if ($date_min !== '' && $date_min !== null) {
            $sql .= " AND date_action >= '" . $this->db->escape($date_min) . " 00:00:00'";
        }
        if ($date_max !== '' && $date_max !== null) {
            $sql .= " AND date_action <= '" . $this->db->escape($date_max) . " 23:59:59'";
        }
        if ((int) $fk_store > 0) {
            $sql .= ' AND fk_store = ' . (int) $fk_store;
        }

        $sql .= ' ORDER BY date_action DESC';
        $sql .= $this->db->plimit($limit, $offset);

        $resql = $this->db->query($sql);
        if (!$resql) {
            throw new RestException(503, 'Erreur SQL actionlog: ' . $this->db->lasterror());
        }

        $rows = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $rows[] = array(
                'rowid' => (int) $obj->rowid,
                'date_action' => $obj->date_action,
                'action_type' => $obj->action_type,
                'object_type' => $obj->object_type,
                'object_id' => $obj->object_id !== null ? (int) $obj->object_id : null,
                'result' => $obj->result,
                'message' => $obj->message,
                'fk_store' => $obj->fk_store !== null ? (int) $obj->fk_store : null,
            );
        }
        return $rows;
    }
}
