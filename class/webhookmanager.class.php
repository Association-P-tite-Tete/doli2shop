<?php
/**
 * @file        class/webhookmanager.class.php
 * @brief       Webhook manager - réception, validation HMAC, stockage et traitement des webhooks Shopify
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    webhooks
 * @author      P'tite Tête
 * @copyright   2022-2025 Robert Steinbacher<robert.steinbacher@xivtech.de>
 * @copyright   2022-2025 Thomas Meigen<info@meigensmartsolutions.de>
 * @copyright   2024-2026 P'tite Tête <doli2shop@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.14
 * @since       2.0.0
 * @link        https://doli2shop.ptitetete.org
 */


// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}
dol_include_once('/core/db/Database.interface.php');
require_once dirname(__FILE__) . '/sqlutils.class.php';
require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/shopifywebhooks.class.php';
require_once dirname(__FILE__) . '/storeservice.class.php';
require_once dirname(__FILE__) . '/webhookauthenticator.class.php';
require_once dirname(__FILE__) . '/webhookobjectidextractor.class.php';
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';

// Include compatibility functions for older Dolibarr versions
require_once dirname(__FILE__) . '/../lib/compatibility.lib.php';

/**
 * Class WebhookManager
 * Gère la réception, validation et traitement des webhooks Shopify
 */
class WebhookManager
{
    use LoggerTrait;
    /** @var DoliDb Database handler */
    public $db;
    
    /** @var array Errors */
    public $errors = array();

    /**
     * Story webhooks-domaine-inconnu-rejete (2.6.3) : vrai si le DERNIER processEvent() a échoué
     * de façon DÉTERMINISTE (rejouer ne changera rien : domaine inconnu, JSON invalide, topic
     * inconnu). Remis à false en tête de chaque processEvent(). Propriété publique UNIQUE, lue
     * ensuite par la reprise bornée (68-14a, decideRetryOutcome) ; aucun second nom.
     *
     * @var bool
     */
    public $lastFailureDeterministic = false;

    /**
     * Reprise bornée (68-14a, 2.6.3) : décision appliquée par le DERNIER processEvent() qui a échoué
     * (`<0`) : array{status:int, actionResult:?string, delayMinutes:int, reason:string}, ou null
     * (succès, saut, événement déjà pris). Lue par `webhooks/index.php` pour un journal exact.
     *
     * @var array|null
     */
    public $lastRetryDecision = null;

    /** Délais d'attente (minutes) avant la reprise n° 1, 2, 3, puis le dernier pour toutes les suivantes (décision 16/10). */
    const RETRY_DELAYS_MINUTES = array(5, 10, 20, 40);

    /** `DOLI2SHOP_WEBHOOK_MAX_TRIES` quand la constante est absente ou < 1. */
    const DEFAULT_MAX_TRIES = 5;

    /**
     * Topic jamais repris automatiquement : `inventory_levels/update` applique une quantité ABSOLUE du
     * corps d'origine, rejouer un événement ancien ramènerait le stock à une valeur périmée.
     */
    const TOPIC_NEVER_AUTO_RETRIED = 'inventory_levels/update';

    /** Conservation minimale (jours) d'un dead-letter, quelle que soit la durée des autres événements traités. */
    const DEAD_LETTER_KEEP_DAYS = 30;

    /** Fenêtre de grâce (minutes) : un « introuvable » sur un événement reçu depuis moins longtemps n'est PAS déterministe (index de Shopify en retard). */
    const NOT_FOUND_GRACE_MINUTES = 30;

    /** Code d'échec d'un handler : utilisateur de traitement inutilisable (OrderWebhookHandler::ERROR_CODE_TECHNICAL_USER). */
    const ERROR_CODE_TECHNICAL_USER = 'technical_user';

    /** Délai de récupération (minutes) d'un événement `status=3` quand la constante est absente : au-dessus du temps de traitement réaliste. */
    const DEFAULT_STUCK_TIMEOUT_MINUTES = 15;

    /** Âge maximal (jours) d'un événement en attente de reconnexion Shopify : au-delà, dead-letter « reconnexion requise ». */
    const RECONNECT_PENDING_MAX_DAYS = 7;

    /**
     * Statut 4 « trop gros, à relire » (story webhooks-413-trop-gros-reprise, 2.6.3) : ligne MINIMALE (sans corps) d'un
     * événement dont la requête d'enregistrement dépassait `max_allowed_packet`. Seule l'identité de l'objet
     * (`object_gid`) est conservée ; la tâche planifiée relit l'objet chez Shopify (processOversizeEvents()).
     */
    const STATUS_OVERSIZE = 4;

    /** Nombre maximal de relectures par passage de la tâche planifiée (coût API borné). */
    const OVERSIZE_BATCH_LIMIT = 20;

    /** Âge maximal (jours) d'une ligne de statut 4 jamais reprise : au-delà, dead-letter « expiré » (`DOLI2SHOP_WEBHOOK_OVERSIZE_MAX_AGE_DAYS`). */
    const DEFAULT_OVERSIZE_MAX_AGE_DAYS = 7;

    /** Message de `last_error` d'une ligne dont l'objet n'a pas pu être identifié (décision D5). */
    const OVERSIZE_UNIDENTIFIABLE_MESSAGE = WebhookObjectIdExtractor::UNIDENTIFIABLE_MESSAGE;

    /** Refus de la ligne minimale : l'INSERT minimal a échoué (base indisponible), 503 retentable côté `webhooks/index.php`. */
    const ERROR_OVERSIZE_STORE_FAILED = 'Oversize webhook minimal row could not be stored';

    /**
     * Vrai si le DERNIER receive() a conservé une ligne MINIMALE (sans corps) parce que la requête complète dépassait
     * `max_allowed_packet` : `webhooks/index.php` répond alors 200 `accepted_oversize` et ne traite JAMAIS en ligne
     * (la reprise relit chez Shopify : tâche planifiée seulement). Remis à false en tête de receive().
     *
     * @var bool
     */
    public $lastReceiveOversize = false;
    
    /** @var ShopifyWebhooks Instance de la gestion Shopify */
    private $shopifyWebhooks;
    
    /** @var OrderWebhookHandler Handler pour les webhooks de commandes */
    private $orderHandler;
    
    /** @var InventoryWebhookHandler Handler pour les webhooks d'inventaire */
    private $inventoryHandler;
    
    /** @var ProductWebhookHandler Handler pour les webhooks de produits */
    private $productHandler;
    
    /**
     * Constructor
     *
     * @param DoliDb $db Database handler
     */
    public function __construct($db)
    {
        $this->db = $db;
        $this->shopifyWebhooks = new ShopifyWebhooks($db);
        // Handlers are lazy-loaded in loadHandlers() only when processing webhooks
    }

    /**
     * Profondeur de transaction courante de la connexion (DoliDB::$transaction_opened, public en 18/23/24 ; 0 si absente).
     *
     * @return int
     */
    private function currentTransactionDepth()
    {
        return isset($this->db->transaction_opened) ? (int) $this->db->transaction_opened : 0;
    }

    /**
     * Ramène la connexion à la profondeur de transaction qu'elle avait à l'entrée de processEvent() (2.6.3).
     * Utilise rollback() (compteur et indentation de journal du cœur cohérents), ne descend jamais sous la profondeur
     * d'entrée, borné à 20 niveaux. À profondeur d'entrée >= 1 aucun ROLLBACK réel n'est émis : les écritures partielles
     * du handler fautif seront validées par l'appelant, d'où le LOG_ERR. Journalise aussi (LOG_ERR) une sur-fermeture
     * (profondeur sous celle d'entrée : le handler a fermé la transaction de l'appelant) et une reprise incomplète
     * (borne atteinte ou connexion qui ne décrémente pas).
     *
     * @param  int    $depthAtEntry Profondeur à l'entrée
     * @param  string $topic        Topic du webhook (journal)
     * @return int Nombre de niveaux trouvés ouverts au-dessus de la profondeur d'entrée
     */
    private function restoreTransactionDepth($depthAtEntry, $topic)
    {
        $topicForLog = doli2shopNeutralizeForLog($topic);
        $found = $this->currentTransactionDepth();
        if ($found < $depthAtEntry) {
            $this->log("WebhookManager::processEvent - topic=".$topicForLog.": handler closed the caller transaction (depth "
                .$found." < entry depth ".$depthAtEntry."), caller writes may be lost", LOG_ERR);
            return 0;
        }
        $opened = $found - $depthAtEntry;
        if ($opened === 0) {
            return 0;
        }
        $closed = 0;
        while ($this->currentTransactionDepth() > $depthAtEntry && $closed < 20) {
            $before = $this->currentTransactionDepth();
            $this->db->rollback();
            $closed++;
            if ($this->currentTransactionDepth() >= $before) {
                break; // la connexion ne décrémente pas : ne pas boucler
            }
        }
        $this->log("WebhookManager::processEvent - topic=".$topicForLog.": transaction left open by handler, "
            .$closed." rollback(s) issued for ".$opened." level(s) (entry depth ".$depthAtEntry.")"
            .($depthAtEntry > 0 ? ", caller transaction kept: partial writes will be committed by the caller" : ""),
            ($depthAtEntry > 0) ? LOG_ERR : LOG_WARNING);
        if ($this->currentTransactionDepth() > $depthAtEntry) {
            $this->log("WebhookManager::processEvent - topic=".$topicForLog.": transaction depth still "
                .$this->currentTransactionDepth()." above entry depth ".$depthAtEntry." after ".$closed
                ." rollback(s) (bound of 20 reached or connection does not decrement)", LOG_ERR);
        }
        return $opened;
    }

    /**
     * Injection de handlers pour le test (68-14a) : `loadHandlers()` sort dès que le handler de
     * commandes est posé, les trois instances réelles ne sont alors jamais construites.
     *
     * @param  object $orderHandler     Double de OrderWebhookHandler
     * @param  object $inventoryHandler Double de InventoryWebhookHandler
     * @param  object $productHandler   Double de ProductWebhookHandler
     * @return void
     */
    public function setHandlersForTest($orderHandler, $inventoryHandler, $productHandler)
    {
        $this->orderHandler = $orderHandler;
        $this->inventoryHandler = $inventoryHandler;
        $this->productHandler = $productHandler;
    }

    /**
     * Nombre maximal de tentatives effectif : la constante, ramenée à 5 si absente ou < 1
     * (même règle pour la décision de reprise, la récupération des bloqués et la sélection du CRON).
     *
     * @param  int $configured Valeur de DOLI2SHOP_WEBHOOK_MAX_TRIES
     * @return int
     */
    public static function normalizeMaxTries($configured)
    {
        $configured = (int) $configured;
        return ($configured < 1) ? self::DEFAULT_MAX_TRIES : $configured;
    }

    /**
     * Délai (minutes) à attendre, mesuré depuis `date_traitement`, avant de reprendre un événement
     * qui a déjà consommé `$tries` tentatives : 5, 10, 20, puis 40 minutes. 0 pour `$tries <= 0`.
     *
     * @param  int $tries Tentatives déjà consommées
     * @return int
     */
    public static function retryDelayMinutes($tries)
    {
        $tries = (int) $tries;
        if ($tries <= 0) {
            return 0;
        }
        $delays = self::RETRY_DELAYS_MINUTES;
        return $delays[min($tries, count($delays)) - 1];
    }

    /**
     * Décision de reprise après un traitement (fonction PURE, aucune lecture de base ni de constante).
     *
     * - `$result > 0` : traité (`status` 1, `actionResult` null = garder celui du traitement).
     * - `$result == 0` : pas un échec réel, jamais repris (`status` 2, `actionResult` null).
     * - `$result < 0` et (échec déterministe, ou topic d'inventaire, ou tentatives épuisées, c'est-à-dire
     *   `$currentTries + 1 >= $maxTries`) : dead-letter (`status` 2, `actionResult` 'dead_letter').
     * - `$result < 0` sinon : remis en attente (`status` 0, `actionResult` null) avec le délai croissant.
     *
     * @param  int    $result        Retour du traitement
     * @param  int    $currentTries  `tries` AVANT cette tentative
     * @param  int    $maxTries      Maximum de tentatives (DOLI2SHOP_WEBHOOK_MAX_TRIES normalisé)
     * @param  bool   $deterministic Rejouer ne changera rien (JSON invalide, topic inconnu, domaine inconnu, objet introuvable)
     * @param  string $topic         Topic de l'événement
     * @return array{status:int, actionResult:?string, delayMinutes:int, reason:string}
     */
    public static function decideRetryOutcome(int $result, int $currentTries, int $maxTries, bool $deterministic, string $topic): array
    {
        if ($result > 0) {
            return array('status' => 1, 'actionResult' => null, 'delayMinutes' => 0, 'reason' => 'success');
        }
        if ($result == 0) {
            return array('status' => 2, 'actionResult' => null, 'delayMinutes' => 0, 'reason' => 'not_a_failure');
        }
        if ($deterministic) {
            return array('status' => 2, 'actionResult' => 'dead_letter', 'delayMinutes' => 0, 'reason' => 'deterministic');
        }
        if ($topic === self::TOPIC_NEVER_AUTO_RETRIED) {
            return array('status' => 2, 'actionResult' => 'dead_letter', 'delayMinutes' => 0, 'reason' => 'topic_not_retried');
        }
        if (($currentTries + 1) >= $maxTries) {
            return array('status' => 2, 'actionResult' => 'dead_letter', 'delayMinutes' => 0, 'reason' => 'max_tries');
        }
        return array('status' => 0, 'actionResult' => null, 'delayMinutes' => self::retryDelayMinutes($currentTries + 1), 'reason' => 'retry');
    }

    /**
     * L'échec vient-il de l'utilisateur de traitement des webhooks inutilisable (ShopifyOrderManager::checkUserPermissions) ?
     * Détection par CODE posé par le handler (type d'exception `Doli2ShopTechnicalUserUnavailableException`), plus par
     * sous-chaîne du message. Ce n'est PAS un échec de l'événement : il reste en attente, sans consommer de tentative.
     *
     * @param  object|null $handler Handler qui a traité l'événement
     * @return bool
     */
    public static function isTechnicalUserFailure($handler)
    {
        return is_object($handler) && (($handler->lastErrorCode ?? null) === self::ERROR_CODE_TECHNICAL_USER);
    }

    /**
     * Fenêtre de grâce d'un « introuvable » : vrai si l'événement a été reçu il y a MOINS de
     * NOT_FOUND_GRACE_MINUTES minutes (fonction pure ; `$ageSeconds` null = âge inconnu = hors grâce).
     *
     * @param  int|null $ageSeconds Secondes écoulées depuis `date_reception`
     * @return bool
     */
    public static function isWithinNotFoundGrace($ageSeconds)
    {
        return $ageSeconds !== null && (int) $ageSeconds < self::NOT_FOUND_GRACE_MINUTES * 60;
    }

    /**
     * Reprise unique d'une suppression non confirmée : seulement à la 1re tentative (`tries` = 0) ET dans la fenêtre
     * de grâce (fonction pure ; âge inconnu = hors grâce).
     *
     * @param  int      $currentTries Tentatives déjà consommées
     * @param  int|null $ageSeconds   Secondes écoulées depuis `date_reception`
     * @return bool
     */
    public static function shouldRetryUnconfirmedDeletion($currentTries, $ageSeconds)
    {
        return (int) $currentTries < 1 && self::isWithinNotFoundGrace($ageSeconds);
    }

    /**
     * Délai de récupération effectif des événements `status=3` (minutes) : la constante, ou 15 minutes si absente ou
     * < 1, jamais en dessous de `max_execution_time` (arrondi à la minute supérieure, +1) quand il est positif : un
     * événement encore en cours de traitement ne doit pas être réclamé par un autre worker.
     *
     * @param  int $configured       Valeur de DOLI2SHOP_WEBHOOK_STUCK_TIMEOUT_MIN (0 si absente)
     * @param  int $maxExecutionSecs `max_execution_time` PHP en secondes (0 = illimité)
     * @return int
     */
    public static function effectiveStuckTimeoutMinutes($configured, $maxExecutionSecs)
    {
        $configured = (int) $configured;
        $timeout = ($configured < 1) ? self::DEFAULT_STUCK_TIMEOUT_MINUTES : $configured;
        $maxExecutionSecs = (int) $maxExecutionSecs;
        if ($maxExecutionSecs > 0) {
            $timeout = max($timeout, (int) ceil($maxExecutionSecs / 60) + 1);
        }
        return $timeout;
    }

    /**
     * Expression SQL qui normalise un domaine de boutique comme doli2shopStripShopDomain() : minuscules, espaces
     * retirés, schéma `http(s)://` et `/` finale retirés. Appliquée aux DEUX côtés de la comparaison
     * événement / boutique (la valeur stockée d'une boutique peut porter la casse ou le schéma saisis).
     *
     * @param  string $column Colonne qualifiée (déjà sûre : constante interne, jamais une saisie)
     * @return string
     */
    protected static function normalizedDomainSql($column)
    {
        return "TRIM(TRAILING '/' FROM REPLACE(REPLACE(LOWER(TRIM(".$column.")), 'https://', ''), 'http://', ''))";
    }

    /**
     * Domaines (normalisés) des boutiques de l'entité en `token_reconnect_required`, lus en base.
     *
     * Requête séparée plutôt que jointure SQL : `llx_doli2shop_stores` et `llx_doli2shop_webhook_events` peuvent
     * porter des collations différentes selon l'installation (utf8mb4_unicode_ci contre la collation par défaut du
     * moteur, 0900_ai_ci sous MySQL 8+/9) et comparer deux colonnes de collations distinctes échoue
     * (« Illegal mix of collations ») : toute la reprise cesserait. Comparer à des littéraux n'a pas ce défaut.
     *
     * @return array<int,string>|null Domaines normalisés (jamais vides), null si la lecture a échoué
     */
    protected function getReconnectRequiredShopDomains()
    {
        global $conf;
        $sql = "SELECT shop_domain FROM ".MAIN_DB_PREFIX."doli2shop_stores";
        $sql .= " WHERE entity = ".((int) $conf->entity)." AND token_reconnect_required = 1";
        $resStores = $this->db->query($sql);
        if (!$resStores) {
            $this->log("WebhookManager::getReconnectRequiredShopDomains - Error reading stores: ".$this->db->lasterror(), LOG_ERR);
            return null;
        }
        $domains = array();
        while ($obj = $this->db->fetch_object($resStores)) {
            $domain = doli2shopStripShopDomain(isset($obj->shop_domain) ? $obj->shop_domain : '');
            if ($domain !== '') {
                $domains[$domain] = $domain;
            }
        }
        $this->db->free($resStores);
        return array_values($domains);
    }

    /**
     * Fragment SQL `<domaine normalisé de l'événement> IN (...)` pour une liste de domaines de boutiques.
     *
     * @param  string            $column  Colonne de l'événement (constante interne)
     * @param  array<int,string> $domains Domaines normalisés, non vide
     * @return string
     */
    protected function eventShopDomainInSql($column, array $domains)
    {
        $quoted = array();
        foreach ($domains as $domain) {
            $quoted[] = "'".$this->db->escape($domain)."'";
        }
        return self::normalizedDomainSql($column)." IN (".implode(', ', $quoted).")";
    }

    /**
     * La boutique du traitement est-elle en `token_reconnect_required` (jeton Shopify refusé durablement) ? Relu en
     * base APRÈS l'échec : le drapeau est posé pendant l'appel API (échec du refresh), pas avant.
     *
     * @param  object|null $routedStore Boutique résolue (null = chemin historique : pas de ligne à lire)
     * @return bool
     */
    protected function isStoreReconnectRequired($routedStore)
    {
        global $conf;
        if (!is_object($routedStore) || empty($routedStore->rowid)) {
            return false;
        }
        try {
            $fresh = $this->createStoreServiceForRouting((int) $conf->entity)->fetch((int) $routedStore->rowid);
        } catch (\Throwable $e) {
            return !empty($routedStore->token_reconnect_required);
        }
        $row = is_object($fresh) ? $fresh : $routedStore;
        return !empty($row->token_reconnect_required);
    }

    /**
     * Instancie StoreService pour l'entité donnée.
     * Méthode protégée pour permettre le mock en test (pattern CRONs 47-3/47-4).
     *
     * @param  int $entity Entité Dolibarr
     * @return StoreService
     */
    protected function createStoreServiceForRouting(int $entity): StoreService
    {
        return new StoreService($this->db, $entity);
    }

    /**
     * Instancie l'authentificateur (protégée : injection de double en test).
     *
     * @return WebhookAuthenticator
     */
    protected function createAuthenticator(): WebhookAuthenticator
    {
        return new WebhookAuthenticator();
    }

    /**
     * Load webhook handlers (lazy loading)
     * Only called when actually processing webhooks, not from admin pages
     *
     * @return void
     */
    private function loadHandlers()
    {
        if ($this->orderHandler !== null) {
            return; // Already loaded
        }

        require_once dirname(__FILE__) . '/../webhooks/handlers/OrderWebhookHandler.php';
        require_once dirname(__FILE__) . '/../webhooks/handlers/InventoryWebhookHandler.php';
        require_once dirname(__FILE__) . '/../webhooks/handlers/ProductWebhookHandler.php';

        $this->orderHandler = new OrderWebhookHandler($this->db);
        $this->inventoryHandler = new InventoryWebhookHandler($this->db);
        $this->productHandler = new ProductWebhookHandler($this->db);
    }
    
    /**
     * Receive and store a webhook event (storage only, no processing)
     *
     * Call processEvent() separately after sending HTTP response for async pattern.
     *
     * @param string $payload      Raw payload from webhook
     * @param string $hmacHeader   HMAC header for verification
     * @param string $topic        Webhook topic (e.g., 'orders/create')
     * @param string $domain       Shop domain
     * @param string $apiVersion   API version
     * @param string $webhookId    Webhook ID from Shopify
     * @return int >0 = eventId (stored, needs processing), 0 = duplicate, <0 = error
     */
    public function receive($payload, $hmacHeader, $topic, $domain, $apiVersion, $webhookId)
    {
        global $conf;

        $this->lastReceiveOversize = false;

        // Générer un ID synthétique si le header X-Shopify-Webhook-Id est absent
        // Evite la collision UNIQUE index pour les webhooks sans ID
        if (empty($webhookId)) {
            $webhookId = 'noid_'.md5($payload.$topic.microtime(true));
            $this->log("WebhookManager::receive - Missing webhook_id, generated synthetic: ".doli2shopNeutralizeForLog($webhookId), LOG_WARNING);
        }

        $this->log("WebhookManager::receive - topic=".doli2shopNeutralizeForLog($topic)." domain=".doli2shopNeutralizeForLog($domain)." webhookId=".doli2shopNeutralizeForLog($webhookId), LOG_DEBUG);

        // Authentification : HMAC puis domaine de boutique configuré (2.6.3). Défense en
        // profondeur : webhooks/index.php a déjà authentifié AVANT d'instancier ce manager.
        // Un domaine inconnu est indiscernable d'une signature invalide (même message d'erreur).
        $authentication = $this->createAuthenticator()->authenticate($this->db, (int) $conf->entity, $payload, $hmacHeader, $domain);
        if ($authentication['code'] === 'store_lookup_failed') {
            $this->errors[] = "Store lookup failed";
            return -1;
        }
        if ($authentication['code'] !== 'ok') {
            $this->errors[] = "Invalid HMAC signature";
            return -1;
        }
        // Le domaine authentifié est stocké NORMALISÉ.
        $domain = $authentication['domain'];

        // Vérifier si le webhook a déjà été reçu (déduplication)
        if ($this->isWebhookAlreadyProcessed($webhookId, $conf->entity)) {
            return 0; // Doublon détecté, pas de traitement
        }

        // 2.6.3 : un caractère sur 4 octets (emoji) fait refuser l'INSERT par une connexion utf8 (errno 1366). Ré-encodé en
        // échappements JSON APRÈS l'authentification (le HMAC porte sur le corps brut) et AVANT le contrôle de taille.
        $reencodedChars = 0;
        $payload = doli2shopEscapeSupplementaryCharsInJson($payload, $reencodedChars);
        if ($reencodedChars > 0) {
            $this->log("WebhookManager::receive - ".$reencodedChars." caractere(s) sur 4 octets re-encode(s) en echappements JSON", LOG_DEBUG);
        }

        // Stocker l'événement webhook avec protection race condition (ON DUPLICATE KEY UPDATE)
        $sql = "INSERT INTO ".MAIN_DB_PREFIX."doli2shop_webhook_events";
        $sql .= " (webhook_id, topic, shop_domain, api_version, payload, hmac_header, verified, status, tries, date_reception, entity)";
        $sql .= " VALUES (";
        $sql .= " '".$this->db->escape($webhookId)."',";
        $sql .= " '".$this->db->escape($topic)."',";
        $sql .= " '".$this->db->escape($domain)."',";
        $sql .= " '".$this->db->escape($apiVersion)."',";
        $sql .= " '".$this->db->escape($payload)."',";
        $sql .= " '".$this->db->escape($hmacHeader)."',";
        $sql .= " 1,"; // verified = 1
        $sql .= " 0,"; // status = 0 (pending)
        $sql .= " 0,"; // tries = 0 (incrémenté par updateEventStatus)
        $sql .= " NOW(),";
        $sql .= " ".((int) $conf->entity);
        $sql .= ")";
        $sql .= " ON DUPLICATE KEY UPDATE";
        $sql .= " tries = tries"; // No-op update pour déclencher affected_rows=2 (détection race condition)

        // 2.6.3 (webhooks-plafond-aligne-max-allowed-packet) : contrôle EXACT de la taille de la requête
        // finale contre `@@max_allowed_packet`, APRES authentification et déduplication, AVANT l'INSERT
        // (un paquet trop gros coupe la connexion : errno 1153 puis 2006). Lecture paresseuse : aucune
        // requête de plus pour une requête de 256 Kio ou moins.
        if ($this->exceedsDatabasePacketLimit($sql)) {
            // Story webhooks-413-trop-gros-reprise : sur un sujet de commande ou de produit, une ligne MINIMALE (sans
            // corps) garde l'événement, relu plus tard chez Shopify ; les autres sujets gardent le refus 413. La
            // connexion est intacte (aucun INSERT n'est parti).
            return $this->storeOversizeOrRefuse($payload, $topic, $domain, $apiVersion, $webhookId, false);
        }

        $resql = $this->db->query($sql);
        if (!$resql) {
            // Filet : INSERT refusé par le serveur pour cause de paquet (errno 1153, ou 2006/2013 après une
            // requête de plus de 256 Kio), cas d'une lecture de la variable impossible ou d'une limite
            // changée à chaud. Même refus (413) : la même requête échouera à chaque reprise de Shopify.
            $failedErrno = method_exists($this->db, 'lasterrno') ? (int) $this->db->lasterrno() : 0;
            if ($failedErrno === 1153 || (($failedErrno === 2006 || $failedErrno === 2013) && strlen($sql) > DOLI2SHOP_WEBHOOK_PACKET_READ_THRESHOLD)) {
                // Le serveur a coupé la connexion (1153 puis 2006) : la connexion NEUVE est ouverte AVANT toute écriture
                // (le journal « une fois par jour » lit et écrit en base), puis la ligne minimale y est stockée.
                return $this->storeOversizeOrRefuse($payload, $topic, $domain, $apiVersion, $webhookId, true, strlen($sql), 'errno ' . $failedErrno);
            }
            // lasterror() peut citer une valeur d'en-tête (doublon, texte tronqué) : assaini à la source,
            // car errors[] part dans le journal de index.php.
            $this->errors[] = doli2shopNeutralizeForLog($this->db->lasterror(), 300);
            $this->log("WebhookManager::receive - Error storing webhook: ".doli2shopNeutralizeForLog($this->db->lasterror(), 300), LOG_ERR);
            return -1;
        }

        // Détecter si ON DUPLICATE KEY UPDATE s'est déclenché (race condition)
        // MySQL affected_rows: 1 = nouvel insert, 2 = update via ON DUPLICATE KEY
        $affectedRows = $this->db->affected_rows($resql);
        if ($affectedRows == 2) {
            $this->log("WebhookManager::receive - Duplicate webhook ".doli2shopNeutralizeForLog($webhookId)." detected via ON DUPLICATE KEY", LOG_INFO);
            return 0; // Doublon détecté via race condition
        }
        if ($affectedRows != 1) {
            $this->log("WebhookManager::receive - Unexpected affected_rows=".$affectedRows." for webhook ".doli2shopNeutralizeForLog($webhookId), LOG_WARNING);
        }

        $eventId = $this->db->last_insert_id(MAIN_DB_PREFIX."doli2shop_webhook_events");
        if (empty($eventId)) {
            // Fallback : retrouver le rowid via SELECT
            $this->log("WebhookManager::receive - last_insert_id returned 0 for webhook ".doli2shopNeutralizeForLog($webhookId).", attempting SELECT fallback", LOG_WARNING);
            $sqlFind = "SELECT rowid FROM ".MAIN_DB_PREFIX."doli2shop_webhook_events";
            $sqlFind .= " WHERE webhook_id = '".$this->db->escape($webhookId)."'";
            $sqlFind .= " AND entity = ".((int) $conf->entity);
            $resFind = $this->db->query($sqlFind);
            if ($resFind && $this->db->num_rows($resFind) > 0) {
                $obj = $this->db->fetch_object($resFind);
                $eventId = $obj->rowid;
            }
            if (empty($eventId)) {
                $this->errors[] = "Cannot determine eventId for webhook ".doli2shopNeutralizeForLog($webhookId);
                $this->log("WebhookManager::receive - Cannot determine eventId for webhook ".doli2shopNeutralizeForLog($webhookId).", aborting", LOG_ERR);
                return -1;
            }
        }
        $this->log("WebhookManager::receive - Webhook ".doli2shopNeutralizeForLog($webhookId)." stored with status pending, eventId=".$eventId, LOG_DEBUG);

        return $eventId;
    }

    /**
     * Refus lié à `max_allowed_packet` (2.6.3) : `webhooks/index.php` répond 413 sur cette valeur.
     */
    const ERROR_PACKET_TOO_LARGE = 'Payload exceeds database packet limit';

    /**
     * La requête finale dépasse-t-elle `@@max_allowed_packet - 1024` ? Jamais d'exception ni de blocage :
     * lecture impossible = false (on tente l'INSERT comme avant, avec un avertissement dédoublonné).
     * Valable constante à 0 comprise : la limite du serveur s'applique quoi qu'en dise le module.
     *
     * @param  string $sql Requête INSERT finale
     * @return bool        true = refuser (413) sans exécuter l'INSERT
     */
    private function exceedsDatabasePacketLimit($sql)
    {
        try {
            $length = strlen($sql);
            if ($length <= DOLI2SHOP_WEBHOOK_PACKET_READ_THRESHOLD) {
                return false;
            }
            $serverLimit = doli2shopDbMaxAllowedPacket($this->db);
            if ($serverLimit === false) {
                // Seconde voie avant de refuser : SHOW VARIABLES (un serveur à 64 Mio ne doit pas refuser à tort).
                $serverLimit = doli2shopDbMaxAllowedPacketViaShow($this->db);
            }
            if ($serverLimit === false) {
                // Limite illisible par les deux voies. Un INSERT qui échoue fait journaliser la requête ENTIERE (corps compris,
                // données personnelles) par DoliDBMysqli::query dans dolibarr.log : on ne le tente donc que
                // sous le plus petit défaut de la plage déclarée (MySQL 5.7 : 4 Mio). Au-dessus, refus 413
                // sans INSERT, même préconisation.
                $refuse = ($length > DOLI2SHOP_WEBHOOK_PACKET_SMALLEST_DEFAULT - DOLI2SHOP_WEBHOOK_PACKET_FRAME_MARGIN);
                if (doli2shopWebhookPacketWarnOncePerDay($this->db, 'read')) {
                    $this->log('WebhookManager::receive - max_allowed_packet illisible pour une requête de ' . $length . ' octets : '
                        . ($refuse ? 'au-dessus du plus petit défaut de la plage (4 Mio), refus sans INSERT' : 'contrôle de taille non appliqué, INSERT tenté'), LOG_WARNING);
                }
                if ($refuse) {
                    $this->reportPacketRefusal(null, $length, 'limite illisible, plus petit défaut 4 Mio');
                    return true;
                }
                return false;
            }
            if ($length > $serverLimit - DOLI2SHOP_WEBHOOK_PACKET_FRAME_MARGIN) {
                $this->reportPacketRefusal($serverLimit, $length, 'contrôle avant INSERT');
                return true;
            }
        } catch (\Throwable $e) {
            // jamais bloquant : comportement d'avant
        }
        return false;
    }

    /**
     * Journalise un refus pour cause de paquet : WARNING avec préconisation au plus une fois par jour
     * (cause « refusal », entité 0), INFO court sinon. Aucune valeur d'en-tête ni fragment du corps.
     *
     * @param  int|null $serverLimit `@@max_allowed_packet` lu, ou null
     * @param  int      $length      Taille de la requête refusée
     * @param  string   $origin      Origine du refus (texte interne)
     * @return void
     */
    private function reportPacketRefusal($serverLimit, $length, $origin)
    {
        try {
            if (doli2shopWebhookPacketWarnOncePerDay($this->db, 'refusal')) {
                $this->log(
                    'WebhookManager::receive - webhook trop gros pour la base : requête de ' . (int) $length . ' octets (' . doli2shopNeutralizeForLog($origin, 40) . ') : '
                    . doli2shopWebhookPacketAdvice($serverLimit, (int) $length, doli2shopWebhookMaxBodyBytes()),
                    LOG_WARNING
                );
            } else {
                $this->log('WebhookManager::receive - webhook trop gros pour la base : requête de ' . (int) $length . ' octets > max_allowed_packet (préconisation déjà journalisée aujourd\'hui)', LOG_INFO);
            }
        } catch (\Throwable $e) {
            // jamais bloquant
        }
    }

    /**
     * Requête trop grosse pour la base (story webhooks-413-trop-gros-reprise, décisions D1 et D3) :
     * - sujet de la liste fermée (`orders/*`, `products/*`) : ligne MINIMALE (sans corps) à statut 4, voir
     *   storeOversizeEvent() ; l'événement est conservé, la reprise le relit chez Shopify ;
     * - tout autre sujet (`inventory_levels/update`, `app/uninstalled`, sujets inconnus) : refus inchangé
     *   (ERROR_PACKET_TOO_LARGE, 413), rien d'enregistré.
     * Postérieur à l'authentification (HMAC + domaine) : rien d'un appelant anonyme n'atteint la base.
     *
     * @param  string $payload            Corps authentifié
     * @param  string $topic              Sujet reçu (non signé)
     * @param  string $domain             Domaine authentifié (normalisé)
     * @param  string $apiVersion         Version d'API
     * @param  string $webhookId          Identifiant de livraison
     * @param  bool   $connectionMayBeCut Un INSERT trop gros a déjà été tenté : le serveur a coupé la connexion
     * @param  int|null $refusalLength    Taille de la requête refusée, à journaliser APRÈS l'ouverture de la connexion neuve (null = déjà journalisée)
     * @param  string $refusalOrigin      Origine du refus pour le journal
     * @return int    >0 eventId (ligne minimale), 0 doublon, <0 refus ou erreur (`errors[]`)
     */
    private function storeOversizeOrRefuse($payload, $topic, $domain, $apiVersion, $webhookId, $connectionMayBeCut, $refusalLength = null, $refusalOrigin = '')
    {
        // Connexion neuve d'abord (un INSERT trop gros vient de couper l'ancienne), fermée après usage.
        $originalDb = $connectionMayBeCut ? $this->swapToFreshConnection() : null;
        try {
            if ($refusalLength !== null) {
                $this->reportPacketRefusal(null, (int) $refusalLength, (string) $refusalOrigin);
            }
            if (!WebhookObjectIdExtractor::isOversizeEligibleTopic($topic)) {
                $this->errors[] = self::ERROR_PACKET_TOO_LARGE;
                $this->log("WebhookManager::receive - topic ".doli2shopNeutralizeForLog($topic)." outside the oversize list (closed list of the order and product topics): refused (413), nothing stored", LOG_INFO);
                return -1;
            }
            if ($this->refuseOversizeWithoutColumn()) {
                return -1;
            }
            $objectGid = WebhookObjectIdExtractor::extract($topic, $payload);
            return $this->storeOversizeEvent($webhookId, $topic, $domain, $apiVersion, $objectGid, false);
        } finally {
            $this->restoreConnection($originalDb);
        }
    }

    /**
     * Colonne `object_gid` absente (fichiers 2.6.3 déposés sans réactiver le module, migration `2.6.3b_2.6.3c` jamais
     * jouée) : aucune ligne minimale n'est possible, le comportement redevient celui d'avant la story (refus 413,
     * ERROR_PACKET_TOO_LARGE). Journalisé une fois par jour (WARNING), jamais bloquant.
     *
     * @return bool true : refus posé (la colonne manque) ; false : la colonne existe
     */
    private function refuseOversizeWithoutColumn()
    {
        if (doli2shopWebhookEventsHasObjectGid($this->db)) {
            return false;
        }
        $this->errors[] = self::ERROR_PACKET_TOO_LARGE;
        try {
            if (doli2shopWebhookPacketWarnOncePerDay($this->db, 'oversize_column_missing')) {
                $this->log("WebhookManager::receive - oversize webhook refused (413) : column object_gid missing on ".MAIN_DB_PREFIX."doli2shop_webhook_events, module files updated without re-activating the module (migration 2.6.3b_2.6.3c not run). Action: deactivate then re-activate the module Doli2Shop", LOG_WARNING);
            }
        } catch (\Throwable $e) {
            // jamais bloquant
        }
        return true;
    }

    /**
     * Remplace la connexion du manager par une connexion NEUVE (voir openFreshDatabaseHandle()).
     *
     * @return object|null La connexion d'origine à restaurer avec restoreConnection() ; null si aucune connexion neuve
     *                     n'a pu être ouverte (la connexion d'origine reste en place)
     */
    private function swapToFreshConnection()
    {
        $fresh = $this->openFreshDatabaseHandle();
        if ($fresh === null) {
            return null;
        }
        $original = $this->db;
        $this->db = $fresh;
        return $original;
    }

    /**
     * Ferme la connexion neuve et remet celle d'origine (son propriétaire, `webhooks/index.php`, la ferme à la fin).
     *
     * @param  object|null $original Valeur rendue par swapToFreshConnection()
     * @return void
     */
    private function restoreConnection($original)
    {
        if ($original === null) {
            return;
        }
        $fresh = $this->db;
        $this->db = $original;
        try {
            if (is_object($fresh) && method_exists($fresh, 'close')) {
                $fresh->close();
            }
        } catch (\Throwable $e) {
            // jamais bloquant
        }
    }

    /**
     * Enregistre la ligne MINIMALE d'un événement trop gros : aucun corps, aucun en-tête de signature, seulement
     * l'identité de l'objet (`object_gid`, chiffres seuls). Statut 4 (« trop gros, à relire ») ; sans identifiant
     * extractible, dead-letter visible immédiat (décision D5, aucun filet).
     *
     * Déduplication identique à receive() : clé UNIQUE (webhook_id, entity), `ON DUPLICATE KEY UPDATE` neutre,
     * `affected_rows = 2` = doublon (course). Échec de l'INSERT : `errors[]` reçoit ERROR_OVERSIZE_STORE_FAILED (503
     * retentable), jamais 413 ni 200.
     *
     * @param  string      $webhookId          Identifiant de livraison
     * @param  string      $topic              Sujet reçu
     * @param  string      $domain             Domaine authentifié
     * @param  string      $apiVersion         Version d'API
     * @param  string|null $objectGid          GID extrait (null = non identifiable)
     * @param  bool        $connectionMayBeCut Ouvrir une connexion neuve (un INSERT trop gros vient de couper l'ancienne), fermée après usage
     * @return int         >0 eventId, 0 doublon, <0 échec
     */
    public function storeOversizeEvent($webhookId, $topic, $domain, $apiVersion, $objectGid, $connectionMayBeCut = false)
    {
        global $conf;

        $originalDb = $connectionMayBeCut ? $this->swapToFreshConnection() : null;
        try {
            return $this->insertOversizeRow($webhookId, $topic, $domain, $apiVersion, $objectGid);
        } finally {
            $this->restoreConnection($originalDb);
        }
    }

    /**
     * INSERT de la ligne minimale (voir storeOversizeEvent()), sur la connexion courante du manager.
     *
     * @param  string      $webhookId  Identifiant de livraison
     * @param  string      $topic      Sujet reçu (stocké NORMALISÉ : `strtolower`, `trim`)
     * @param  string      $domain     Domaine authentifié
     * @param  string      $apiVersion Version d'API
     * @param  string|null $objectGid  GID extrait (null = non identifiable)
     * @return int         >0 eventId, 0 doublon, <0 échec
     */
    private function insertOversizeRow($webhookId, $topic, $domain, $apiVersion, $objectGid)
    {
        global $conf;

        if ($this->refuseOversizeWithoutColumn()) {
            return -1;
        }
        // Le type du GID a été déduit du sujet NORMALISÉ : c'est cette forme qui est stockée, pour que le routage de
        // processEvent() (comparaison exacte) retrouve le même sujet. La réception d'un corps à la taille normale
        // stocke le sujet tel que reçu (inchangé).
        $topic = WebhookObjectIdExtractor::normalizeTopic($topic);

        $unidentifiable = ($objectGid === null || WebhookObjectIdExtractor::numericPart($objectGid) === null);
        $eventsTable = MAIN_DB_PREFIX."doli2shop_webhook_events";

        $sql = "INSERT INTO ".$eventsTable;
        $sql .= " (webhook_id, topic, shop_domain, api_version, payload, hmac_header, verified, status, tries, last_error, action_result, date_reception, date_traitement, entity, object_gid)";
        $sql .= " VALUES (";
        $sql .= " '".$this->db->escape(substr((string) $webhookId, 0, 255))."',";
        $sql .= " '".$this->db->escape(substr((string) $topic, 0, 255))."',";
        $sql .= " '".$this->db->escape(substr((string) $domain, 0, 255))."',";
        $sql .= " '".$this->db->escape(substr((string) $apiVersion, 0, 20))."',";
        $sql .= " NULL,"; // payload : jamais conservé
        $sql .= " NULL,"; // hmac_header : inutile (déjà authentifié), inutile de le conserver
        $sql .= " 1,"; // verified
        $sql .= " ".($unidentifiable ? 2 : self::STATUS_OVERSIZE).",";
        $sql .= " 0,";
        $sql .= $unidentifiable ? " '".$this->db->escape(self::OVERSIZE_UNIDENTIFIABLE_MESSAGE)."'," : " NULL,";
        $sql .= $unidentifiable ? " 'dead_letter'," : " NULL,";
        $sql .= " NOW(),";
        $sql .= $unidentifiable ? " NOW()," : " NULL,";
        $sql .= " ".((int) $conf->entity).",";
        $sql .= $unidentifiable ? " NULL" : " '".$this->db->escape((string) $objectGid)."'";
        $sql .= ")";
        $sql .= " ON DUPLICATE KEY UPDATE tries = tries";

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->errors[] = self::ERROR_OVERSIZE_STORE_FAILED;
            $this->log("WebhookManager::storeOversizeEvent - minimal row INSERT failed: ".doli2shopNeutralizeForLog($this->db->lasterror(), 300)." (503, Shopify will retry)", LOG_ERR);
            return -1;
        }
        if ($this->db->affected_rows($resql) == 2) {
            $this->log("WebhookManager::storeOversizeEvent - Duplicate webhook ".doli2shopNeutralizeForLog($webhookId)." detected via ON DUPLICATE KEY", LOG_INFO);
            return 0;
        }

        $eventId = $this->db->last_insert_id($eventsTable);
        if (empty($eventId)) {
            $sqlFind = "SELECT rowid FROM ".$eventsTable." WHERE webhook_id = '".$this->db->escape(substr((string) $webhookId, 0, 255))."' AND entity = ".((int) $conf->entity);
            $resFind = $this->db->query($sqlFind);
            if ($resFind && $this->db->num_rows($resFind) > 0) {
                $obj = $this->db->fetch_object($resFind);
                $eventId = $obj->rowid;
            }
            if (empty($eventId)) {
                $this->errors[] = self::ERROR_OVERSIZE_STORE_FAILED;
                $this->log("WebhookManager::storeOversizeEvent - Cannot determine eventId for webhook ".doli2shopNeutralizeForLog($webhookId), LOG_ERR);
                return -1;
            }
        }

        $this->lastReceiveOversize = true;
        if ($unidentifiable) {
            if (doli2shopWebhookPacketWarnOncePerDay($this->db, 'oversize_unidentified')) {
                $this->log("WebhookManager::storeOversizeEvent - oversize webhook, object not identifiable: dead-letter without safety net (eventId=".(int) $eventId.", topic=".doli2shopNeutralizeForLog($topic).")", LOG_WARNING);
            }
        } else {
            $this->log("WebhookManager::storeOversizeEvent - oversize webhook kept as a minimal row (eventId=".(int) $eventId.", topic=".doli2shopNeutralizeForLog($topic).", object=".doli2shopNeutralizeForLog((string) $objectGid, 60)."), the scheduled task re-reads it from Shopify", LOG_INFO);
        }
        return (int) $eventId;
    }

    /**
     * Ouvre une connexion NEUVE à la base (seam de test) : un INSERT dépassant `max_allowed_packet` fait couper la
     * connexion par le serveur (errno 1153 puis 2006), la ligne minimale ne peut donc pas partir sur l'ancienne. Même
     * appel que le cœur (`master.inc.php`) ; null si impossible (la ligne minimale est alors tentée sur l'ancienne
     * connexion et échoue en 503 retentable).
     *
     * @return object|null
     */
    protected function openFreshDatabaseHandle()
    {
        global $conf;
        try {
            if (function_exists('getDoliDBInstance') && isset($conf->db) && is_object($conf->db) && !empty($conf->db->type)) {
                $fresh = getDoliDBInstance($conf->db->type, $conf->db->host, $conf->db->user, $conf->db->pass, $conf->db->name, (int) $conf->db->port);
                if (is_object($fresh) && !empty($fresh->connected) && !empty($fresh->database_selected)) {
                    return $fresh;
                }
            }
        } catch (\Throwable $e) {
            // jamais bloquant : repli sur la connexion existante
        }
        return null;
    }

    /**
     * Check if a webhook has already been received and processed (deduplication)
     *
     * @param string $webhookId  X-Shopify-Webhook-Id header value
     * @param int    $entity     Entity ID for multi-entity support
     * @return bool  true if already processed (duplicate), false otherwise
     */
    public function isWebhookAlreadyProcessed($webhookId, $entity)
    {
        if (empty($webhookId)) {
            return false;
        }

        $sql = "SELECT status FROM ".MAIN_DB_PREFIX."doli2shop_webhook_events";
        $sql .= " WHERE webhook_id = '".$this->db->escape($webhookId)."'";
        $sql .= " AND entity = ".((int) $entity);

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("WebhookManager::isWebhookAlreadyProcessed - DB error checking webhook ".doli2shopNeutralizeForLog($webhookId).": ".$this->db->lasterror(), LOG_WARNING);
            // Fallback : laisser passer, le INSERT ON DUPLICATE KEY protège en aval
            return false;
        }
        if ($this->db->num_rows($resql) > 0) {
            $obj = $this->db->fetch_object($resql);
            $this->db->free($resql);
            // Tout status existant (0=pending, 1=processed, 2=error, 3=processing) -> doublon
            // Les events en erreur seront purgés par purgeOldEvents() ou investigués par l'admin
            $this->log("WebhookManager::isWebhookAlreadyProcessed - Webhook ".doli2shopNeutralizeForLog($webhookId)." already processed (status=".$obj->status."), skipping", LOG_INFO);
            return true;
        }
        $this->db->free($resql);
        return false;
    }
    
    /**
     * Process a stored webhook event
     * Can be called inline (after flush) or by CRON (processPendingEvents)
     *
     * Uses atomic claim (status 0→3) to prevent race condition between
     * inline processing and CRON processing the same event concurrently.
     *
     * @param int         $eventId    Event ID in database
     * @param string      $topic      Webhook topic
     * @param string      $payload    Raw payload
     * @param string|null $shopDomain Shop domain from X-Shopify-Shop-Domain header (null = rétrocompat)
     * @param string|null $oversizeObjectGid GID de l'objet d'une ligne MINIMALE de statut 4 (story webhooks-413-trop-gros-reprise) :
     *                                  `$payload` est alors ignoré (null), le claim part de 4 (et non 0), le handler reçoit
     *                                  `array('id' => <n>)` avec la relecture FORCÉE, et une reprise remet la ligne à 4
     * @return int <0 if KO, >0 if OK
     */
    public function processEvent($eventId, $topic, $payload, $shopDomain = null, $oversizeObjectGid = null)
    {
        global $conf;

        $isOversize = ($oversizeObjectGid !== null);
        // Statut d'une ligne remise en attente : 0 (corps stocké) ou 4 (ligne minimale, à relire).
        $pendingStatus = $isOversize ? self::STATUS_OVERSIZE : 0;

        $startTime = microtime(true);
        $this->lastFailureDeterministic = false;
        $this->lastRetryDecision = null;

        $this->log("WebhookManager::processEvent - Processing event ".$eventId.", topic=".doli2shopNeutralizeForLog($topic), LOG_DEBUG);

        // Atomic claim : transition status 0 (pending) → 3 (processing)
        // Empêche le traitement concurrent par inline ET CRON
        $sqlClaim = "UPDATE ".MAIN_DB_PREFIX."doli2shop_webhook_events";
        $sqlClaim .= " SET status = 3, date_traitement = NOW()"; // 3 = processing, date_traitement = heure de début
        $sqlClaim .= " WHERE rowid = ".((int) $eventId);
        $sqlClaim .= " AND status = ".((int) $pendingStatus); // Seulement si encore pending (0) ou à relire (4)
        if ($isOversize) {
            $sqlClaim .= " AND entity = ".((int) $conf->entity);
        }
        $resClaim = $this->db->query($sqlClaim);
        if (!$resClaim || $this->db->affected_rows($resClaim) == 0) {
            $this->log("WebhookManager::processEvent - Event ".$eventId." already claimed or processed, skipping", LOG_INFO);
            // Story 3.2: Marquer comme 'duplicate' si action_result pas encore set
            $sqlCheck = "SELECT action_result FROM ".MAIN_DB_PREFIX."doli2shop_webhook_events WHERE rowid = ".((int) $eventId);
            $resCheck = $this->db->query($sqlCheck);
            if ($resCheck) {
                $objCheck = $this->db->fetch_object($resCheck);
                if ($objCheck && empty($objCheck->action_result)) {
                    $sqlDup = "UPDATE ".MAIN_DB_PREFIX."doli2shop_webhook_events";
                    $sqlDup .= " SET action_result = 'duplicate'";
                    $sqlDup .= " WHERE rowid = ".((int) $eventId);
                    $sqlDup .= " AND action_result IS NULL";
                    $this->db->query($sqlDup);
                }
                $this->db->free($resCheck);
            }
            return 1; // Pas une erreur, déjà pris en charge
        }

        // Story webhooks-domaine-inconnu-rejete (2.6.3) : contrôle du domaine JUSTE après le claim,
        // AVANT loadHandlers() et json_decode. Une boutique connue est une ligne `stores` de
        // l'entité (ou la constante historique si `stores` est vide). Plus aucun repli sur la
        // boutique par défaut : un événement déjà stocké (en attente à la mise à jour, rejeu
        // manuel, CRON) dont le domaine n'est celui d'aucune boutique est refusé, handler jamais
        // appelé.
        $storeService = $this->createStoreServiceForRouting((int) $conf->entity);
        if ($shopDomain === null || trim((string) $shopDomain) === '') {
            // Décision D-A du mainteneur (16/10/2026) : un événement DÉJÀ STOCKÉ sans domaine (file
            // d'avant 2.6.3 ; depuis, receive() refuse un domaine vide) est traité sur le CHEMIN
            // HISTORIQUE (boutique par défaut, sinon null), comme avant — pas de dead-letter.
            $this->log("WebhookManager::processEvent - Event ".$eventId." has no shop_domain (queue from before 2.6.3), historical path (default store)", LOG_WARNING);
            $resolution = $storeService->resolveHistoricalStore();
        } else {
            $resolution = $storeService->resolveStoreForWebhook($shopDomain);
        }

        if ($resolution['status'] === 'unknown') {
            $processingTimeMs = (int) round((microtime(true) - $startTime) * 1000);
            $loggable = ($shopDomain === null || $shopDomain === '') ? 'empty' : (doli2shopNormalizeShopDomain($shopDomain) ?: 'invalid_format');
            $this->log(
                "WebhookManager::processEvent - Event ".$eventId." refused: domain not configured (".$loggable."), handler not called, dead_letter",
                LOG_WARNING
            );
            // consumeTry = false : refus déterministe, aucune tentative consommée.
            $this->updateEventStatus($eventId, 2, 'Unknown shop domain: event refused', $processingTimeMs, null, null, 'dead_letter', false);
            $this->lastFailureDeterministic = true;
            $this->lastRetryDecision = self::decideRetryOutcome(-1, 0, self::DEFAULT_MAX_TRIES, true, (string) $topic);
            return -1;
        }

        // Panne SQL pendant la résolution : jamais lue comme « inconnu » ni « table vide ».
        // Échec TRANSITOIRE (non déterministe) : repris par la reprise bornée.
        $routingFailed = ($resolution['status'] === 'error');
        $routedStore = $routingFailed ? null : $resolution['store'];

        // Lazy load handlers only when needed for processing
        $this->loadHandlers();

        if ($isOversize) {
            // Ligne minimale : aucun corps, seule l'identité de l'objet. L'identifiant vient de la LIGNE (écrite par
            // receive() après authentification), jamais d'un corps ; le sujet doit être de la liste fermée et du type du GID.
            $numericId = WebhookObjectIdExtractor::numericPart($oversizeObjectGid);
            $topicType = WebhookObjectIdExtractor::typeForTopic($topic);
            if ($numericId === null || $topicType === null || strpos((string) $oversizeObjectGid, 'gid://shopify/'.$topicType.'/') !== 0) {
                $processingTimeMs = (int) round((microtime(true) - $startTime) * 1000);
                $this->updateEventStatus($eventId, 2, "Invalid oversize object identifier", $processingTimeMs, null, null, 'dead_letter', false);
                $this->lastFailureDeterministic = true;
                $this->lastRetryDecision = self::decideRetryOutcome(-1, 0, self::DEFAULT_MAX_TRIES, true, (string) $topic);
                $this->log("WebhookManager::processEvent - Event ".$eventId." oversize row with an unusable object identifier (deterministic), marked dead_letter", LOG_WARNING);
                return -1;
            }
            $data = array('id' => (((string) (int) $numericId === $numericId) ? (int) $numericId : $numericId));
        } else {
            $data = json_decode($payload, true);
        }
        if (!$isOversize && json_last_error() !== JSON_ERROR_NONE) {
            $processingTimeMs = (int) round((microtime(true) - $startTime) * 1000);
            // 68-14a : échec déterministe, jamais rejoué automatiquement : dead-letter visible, rejeu manuel possible.
            $this->updateEventStatus($eventId, 2, "Invalid JSON payload", $processingTimeMs, null, null, 'dead_letter');
            $this->lastFailureDeterministic = true;
            $this->lastRetryDecision = self::decideRetryOutcome(-1, 0, self::DEFAULT_MAX_TRIES, true, (string) $topic);
            $this->log("WebhookManager::processEvent - Event ".$eventId." invalid JSON payload (deterministic), marked dead_letter, no automatic retry", LOG_WARNING);
            return -1;
        }

        // Story 47-6 : gate licence par boutique. $routedStore null → jamais bloqué (chemin
        // rétrocompat entité/constantes, hors périmètre du gate).
        // ⚠️ Story licence-gate-des-ecritures-sortantes (AC1) : avant ce correctif, la boutique
        // PAR DÉFAUT court-circuitait entièrement l'appel (`empty($routedStore->is_default)`),
        // donc `doli2shopStoreSyncAllowed()` n'était même pas invoquée pour elle — soit 100% du
        // parc DoliStore jamais gaté sur ce flux. La boutique par défaut passe désormais par le
        // même appel ; c'est `doli2shopEvaluateDefaultStoreSyncGate()` (interne à la fonction) qui
        // reste lenient tant qu'aucune date d'arrêt signée n'a été reçue du serveur.
        if ($routedStore !== null) {
            $licenceCheck = doli2shopStoreSyncAllowed($routedStore);
            if (!$licenceCheck['allowed']) {
                // Blind Hunter (licence-gate-des-ecritures-sortantes) : invariant 49-8 — la
                // boutique par défaut n'est JAMAIS écrite en DB par un flux automatique, ici le
                // webhook, seulement via le bouton « Vérifier maintenant ». Avant cette story ce
                // chemin ne pouvait pas être atteint pour is_default (court-circuité plus haut) ;
                // il l'est désormais, et écrivait 'invalid' sans garde — y compris quand le
                // blocage vient d'une panne de NOTRE serveur (failopen_expired), pas d'une
                // licence réellement invalide.
                if (empty($routedStore->is_default)) {
                    $storeService->setLicenseStatus((int) $routedStore->rowid, 'invalid');
                }
                $processingTimeMs = (int) round((microtime(true) - $startTime) * 1000);
                $this->log(
                    "WebhookManager::processEvent - Event " . $eventId . " skipped: synchronisation non autorisée"
                    . " shop_domain=" . ($routedStore->shop_domain ?? '?')
                    . " reason=" . $licenceCheck['reason'],
                    LOG_WARNING
                );
                // Marquer traité/skipped (pas retry infini) avec raison licence
                $this->updateEventStatus($eventId, 1, null, $processingTimeMs, null, null, 'skipped_license');
                return 0;
            }
            // Même invariant 49-8 que ci-dessus, pour le cas "autorisé" : ne pas écraser le
            // statut réel de la boutique par défaut en DB depuis un flux automatique.
            if (empty($routedStore->is_default)) {
                $storeService->setLicenseStatus((int) $routedStore->rowid, $licenceCheck['status']);
            }
        }

        $result = 1;
        $error = null;
        $handler = null;
        // 2.6.3 : profondeur de transaction à l'entrée, pour ramener la connexion partagée à cet état quoi qu'ait fait le handler
        $depthAtEntry = $this->currentTransactionDepth();

        // Dispatcher selon le topic avec protection contre les exceptions
        // Sans try-catch, une exception empêcherait updateEventStatus() et
        // laisserait l'event en status=3 avec tries jamais incrémenté
        try {
            if ($routingFailed) {
                // Panne SQL de résolution de boutique : aucun handler, échec transitoire.
                $error = 'Store lookup failed (database error), event will be retried';
                $result = -1;
                $this->log("WebhookManager::processEvent - Event ".$eventId." not processed: store lookup failed (database error)", LOG_ERR);
            } else {
            switch ($topic) {
                case 'products/create':
                case 'products/update':
                case 'products/delete':
                    $handler = $this->productHandler;
                    $result = $handler->handleWebhook($topic, $data, $routedStore, $isOversize);
                    if ($result < 0) {
                        $error = implode(', ', $handler->errors);
                    }
                    break;

                case 'orders/create':
                case 'orders/updated':
                case 'orders/cancelled':
                case 'orders/fulfilled':
                case 'orders/paid':
                case 'orders/partially_fulfilled':
                case 'refunds/create':
                    $handler = $this->orderHandler;
                    // 2.6.3 (remboursements) : sur la DERNIÈRE tentative autorisée, une relecture des remboursements en
                    // erreur ne bloque plus l'expédition (drapeau calculé AVANT l'appel, jamais déduit du corps)
                    $result = $handler->handleWebhook($topic, $data, $routedStore, $isOversize, $this->isLastAttempt($eventId));
                    if ($result < 0) {
                        $error = implode(', ', $handler->errors);
                    }
                    break;

                case 'inventory_levels/update':
                    $handler = $this->inventoryHandler;
                    $result = $handler->handleWebhook($topic, $data, $routedStore);
                    if ($result < 0) {
                        $error = implode(', ', $handler->errors);
                    }
                    break;

                case 'app/uninstalled':
                    // Story 47-7 : désinstallation ciblée par boutique via fk_store.
                    // Le header $shopDomain est passé comme fallback si myshopify_domain
                    // est absent du payload.
                    $result = $this->handleAppUninstalled($data, $shopDomain);
                    break;

                default:
                    $error = "Unknown webhook topic: ".$topic;
                    $result = -1;
                    $this->lastFailureDeterministic = true;
                    break;
            }
            }
        } catch (\Throwable $e) {
            $error = "Exception: ".$e->getMessage();
            $result = -1;
            $this->log("WebhookManager::processEvent - Exception processing event ".$eventId.": ".$e->getMessage(), LOG_ERR);
        }

        // 2.6.3 : AVANT toute écriture de statut, refermer une transaction laissée ouverte par le handler (sinon le statut
        // et tous les événements suivants du processus s'écrivent dans une transaction orpheline, annulée à la fermeture).
        // Un handler qui RETOURNE avec une transaction ouverte n'a rien validé : l'événement doit être rejoué.
        $levelsOpened = $this->restoreTransactionDepth($depthAtEntry, $topic);
        $forcedFailure = false;
        // À profondeur d'entrée >= 1 le rollback n'annule rien (l'appelant valide tout) : un rejeu dupliquerait des écritures
        // déjà validées, le résultat du handler est donc gardé (LOG_ERR de la reprise).
        if ($levelsOpened > 0 && $result > 0 && $depthAtEntry === 0) {
            $result = -1;
            $error = 'Transaction left open by handler';
            $forcedFailure = true;
            if ($handler !== null && isset($handler->lastRetryOnceWithinGrace)) {
                $handler->lastRetryOnceWithinGrace = false; // un échec forcé n'est pas une suppression « non confirmée »
            }
            $this->log("WebhookManager::processEvent - Event ".$eventId." topic=".doli2shopNeutralizeForLog($topic)
                .": handler returned success with a transaction left open, forced to failure so the event is replayed", LOG_ERR);
        }

        // Calculer processing_time_ms
        $processingTimeMs = (int) round((microtime(true) - $startTime) * 1000);

        // Story 3.2: Lire le contexte depuis le handler utilisé
        $dolibarrObjectType = null;
        $dolibarrObjectId = null;
        $actionResult = ($result > 0) ? 'success' : 'error';

        if ($handler !== null) {
            $dolibarrObjectType = $handler->lastObjectType;
            $dolibarrObjectId = $handler->lastObjectId;
            if ($handler->lastActionResult !== null && !$forcedFailure) {
                $actionResult = $handler->lastActionResult;
            }
            // Webhooks relus avant écriture (2.6.3) : un événement ACQUITTÉ mais non appliqué (ex. commande de plus de
            // 60 jours sans le scope read_all_orders) garde sa raison dans `last_error`, sans devenir un échec.
            if ($result > 0 && $error === null && isset($handler->lastSkipMessage) && is_string($handler->lastSkipMessage) && $handler->lastSkipMessage !== '') {
                $error = $handler->lastSkipMessage;
            }
        }

        // 68-14a (2.6.3) : reprise bornée sur l'ÉCHEC RÉEL (`$result < 0` ; skipped/duplicate valent 1 ou 0).
        $status = ($result > 0) ? 1 : 2; // 1=traité, 2=erreur
        if ($result < 0) {
            // L'utilisateur de traitement est inutilisable : ce n'est pas l'événement qui échoue. Il reste en
            // attente (status 0) pour la tâche planifiée, aucune tentative consommée, jamais de dead-letter
            // pour cette raison (story utilisateur-technique-selection-et-validation).
            if (self::isTechnicalUserFailure($handler)) {
                $this->lastRetryDecision = array('status' => 0, 'actionResult' => null, 'delayMinutes' => 0, 'reason' => 'technical_user');
                $this->updateEventStatus($eventId, $pendingStatus, $error, $processingTimeMs, $dolibarrObjectType, $dolibarrObjectId, null, false);
                $this->log("WebhookManager::processEvent - Event ".$eventId." left pending (status=0, no try consumed): webhook processing user unusable", LOG_WARNING);
                return $result;
            }

            $handlerDeterministic = ($handler !== null && !empty($handler->lastErrorDeterministic));

            // Panne de jeton (boutique en `token_reconnect_required`) : comme le compte technique, ce n'est pas
            // l'événement qui échoue. Un 401 persistant ne doit ni consommer les tentatives de TOUS les événements
            // ni les envoyer en dead-letter en masse : ils restent en attente jusqu'à la reconnexion.
            if (!$this->lastFailureDeterministic && !$handlerDeterministic && $this->isStoreReconnectRequired($routedStore)) {
                $this->lastRetryDecision = array('status' => 0, 'actionResult' => null, 'delayMinutes' => 0, 'reason' => 'reconnect_required');
                $this->updateEventStatus($eventId, $pendingStatus, $error, $processingTimeMs, $dolibarrObjectType, $dolibarrObjectId, null, false);
                $this->log("WebhookManager::processEvent - Event ".$eventId." left pending (status=0, no try consumed): Shopify token requires reconnection (token_reconnect_required)", LOG_WARNING);
                return $result;
            }
            $maxTries = self::normalizeMaxTries(getDolGlobalInt('DOLI2SHOP_WEBHOOK_MAX_TRIES', self::DEFAULT_MAX_TRIES));
            $currentTries = 0;
            $eventAgeSeconds = null;
            $resTries = $this->db->query("SELECT tries, TIMESTAMPDIFF(SECOND, date_reception, NOW()) AS age_seconds FROM ".MAIN_DB_PREFIX."doli2shop_webhook_events WHERE rowid = ".((int) $eventId));
            if ($resTries) {
                $objTries = $this->db->fetch_object($resTries);
                if ($objTries) {
                    $currentTries = (int) $objTries->tries;
                    if (isset($objTries->age_seconds) && $objTries->age_seconds !== null) {
                        $eventAgeSeconds = (int) $objTries->age_seconds;
                    }
                }
                $this->db->free($resTries);
            }
            // Review 18/10 : suppression NON confirmée (le produit existe encore chez Shopify) : reprise UNIQUE dans la
            // fenêtre de grâce (le produit peut n'être archivé ou supprimé qu'avec retard) ; sinon `skipped`, jamais d'échec.
            if ($handler !== null && !empty($handler->lastRetryOnceWithinGrace)
                && !self::shouldRetryUnconfirmedDeletion($currentTries, $eventAgeSeconds)) {
                $this->lastRetryDecision = array('status' => 1, 'actionResult' => 'skipped', 'delayMinutes' => 0, 'reason' => 'deletion_not_confirmed');
                $this->updateEventStatus($eventId, 1, $error, $processingTimeMs, $dolibarrObjectType, $dolibarrObjectId, 'skipped', true);
                $this->log("WebhookManager::processEvent - Event ".$eventId." deletion not confirmed after the one retry or the grace window: skipped, nothing written", LOG_WARNING);
                return 1;
            }

            // « Introuvable » signalé par un handler : déterministe, SAUF fenêtre de grâce (événement reçu depuis moins
            // de 30 minutes : l'index de recherche de Shopify peut ne pas connaître l'objet encore) : transitoire, repris.
            if ($handlerDeterministic) {
                if (self::isWithinNotFoundGrace($eventAgeSeconds)) {
                    $this->log("WebhookManager::processEvent - Event ".$eventId." object not found but received ".(int) $eventAgeSeconds."s ago (< ".self::NOT_FOUND_GRACE_MINUTES." min grace): treated as transient", LOG_WARNING);
                } else {
                    $this->lastFailureDeterministic = true;
                }
            }
            $decision = self::decideRetryOutcome($result, $currentTries, $maxTries, $this->lastFailureDeterministic, (string) $topic);
            $this->lastRetryDecision = $decision;
            $status = $decision['status'];
            if ($status === 0) {
                $status = $pendingStatus; // ligne minimale : remise à 4 (à relire), jamais à 0
            }
            if ($decision['actionResult'] !== null) {
                $actionResult = $decision['actionResult'];
            }
            if ($status === $pendingStatus) {
                // Repasse en attente : le CRON la reprendra après le délai (mesuré depuis date_traitement,
                // posée par le claim). action_result reste NULL (l'écran affiche « en attente »).
                $actionResult = null;
                $this->log("WebhookManager::processEvent - Event ".$eventId." failed (attempt ".($currentTries + 1)."/".$maxTries."), retry scheduled after ".$decision['delayMinutes']." min", LOG_WARNING);
            } else {
                $this->log("WebhookManager::processEvent - Event ".$eventId." failed (".$decision['reason']."), marked dead_letter, no automatic retry", LOG_WARNING);
            }
        }

        // Mettre à jour le statut de l'événement (status 3 → 0, 1 ou 2)
        $this->updateEventStatus($eventId, $status, $error, $processingTimeMs, $dolibarrObjectType, $dolibarrObjectId, $actionResult);

        $this->log("WebhookManager::processEvent - Event ".$eventId." processed in ".$processingTimeMs."ms, status=".$status
            ." objectType=".($dolibarrObjectType ? $dolibarrObjectType : 'null')
            ." objectId=".($dolibarrObjectId ? $dolibarrObjectId : 'null')
            ." actionResult=".$actionResult, LOG_INFO);

        return $result;
    }
    
    /**
     * Cette tentative est-elle la DERNIÈRE autorisée pour l'événement ? (`tries + 1 >= DOLI2SHOP_WEBHOOK_MAX_TRIES`, même
     * règle que la mise en dead-letter de decideRetryOutcome()). Lecture seule ; lecture impossible = false (jamais un
     * contournement de la relecture sur une simple panne).
     *
     * @param  int $eventId Événement
     * @return bool
     * @since  2.6.3
     */
    private function isLastAttempt($eventId)
    {
        $maxTries = self::normalizeMaxTries(getDolGlobalInt('DOLI2SHOP_WEBHOOK_MAX_TRIES', self::DEFAULT_MAX_TRIES));
        $resql = $this->db->query("SELECT tries FROM ".MAIN_DB_PREFIX."doli2shop_webhook_events WHERE rowid = ".((int) $eventId));
        if (!$resql) {
            return false;
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        if (!$obj || !isset($obj->tries)) {
            return false;
        }
        return ((int) $obj->tries + 1) >= $maxTries;
    }

    /**
     * Update event status
     *
     * @param int    $eventId            Event ID
     * @param int    $status             Status (0=pending, 1=processed, 2=error, 4=oversize à relire)
     * @param string $error              Error message if any
     * @param int    $processingTimeMs   Processing time in milliseconds (null to skip)
     * @param string $dolibarrObjectType Dolibarr object type: commande, facture, shipping, product (null to skip)
     * @param int    $dolibarrObjectId   Dolibarr object rowid (null to skip)
     * @param string $actionResult       Result: success, error, duplicate, skipped (null to skip)
     * @param bool   $consumeTry         false = ne pas incrémenter `tries` (refus déterministe de domaine, 2.6.3)
     * @return int <0 if KO, >0 if OK
     */
    private function updateEventStatus($eventId, $status, $error = null, $processingTimeMs = null, $dolibarrObjectType = null, $dolibarrObjectId = null, $actionResult = null, $consumeTry = true)
    {
        $sql = "UPDATE ".MAIN_DB_PREFIX."doli2shop_webhook_events SET";
        $sql .= " status = ".((int) $status);
        if ($status == 1) {
            $sql .= ", date_traitement = NOW()";
        }
        if ($error !== null) {
            $sql .= ", last_error = '".$this->db->escape($error)."'";
        }
        if ($processingTimeMs !== null) {
            $sql .= ", processing_time_ms = ".((int) $processingTimeMs);
        }
        if ($dolibarrObjectType !== null) {
            $sql .= ", dolibarr_object_type = '".$this->db->escape($dolibarrObjectType)."'";
        }
        if ($dolibarrObjectId !== null) {
            $sql .= ", dolibarr_object_id = ".((int) $dolibarrObjectId);
        }
        if ($actionResult !== null) {
            $sql .= ", action_result = '".$this->db->escape($actionResult)."'";
        }
        if ($consumeTry) {
            $sql .= ", tries = tries + 1";
        }
        // 68-14a : n'écrire que si la ligne est TOUJOURS dans l'état réclamé par CE worker (status 3, posé par le claim
        // 0 -> 3). Un traitement plus long que le délai de récupération a pu être repris par un autre worker : sans
        // cette garde, le retardataire écraserait le résultat (ex. un `status=1` par-dessus une reprise en cours).
        $sql .= " WHERE rowid = ".((int) $eventId);
        $sql .= " AND status = 3";

        $resql = SqlUtils::executeQuery($this->db, $sql, "WebhookManager::updateEventStatus", true, array(), 3);
        if (!$resql) {
            return -1;
        }
        if ($this->db->affected_rows($resql) < 1) {
            $this->log("WebhookManager::updateEventStatus - Event ".((int) $eventId)." no longer in processing state (status != 3): taken over by another worker, final write skipped (target status=".((int) $status).")", LOG_WARNING);
            return 0;
        }

        return 1;
    }
    
    /**
     * Handle app uninstalled webhook
     *
     * Story 47-7 : filtrage par boutique via fk_store.
     * Story webhooks-domaine-inconnu-rejete (2.6.3) : la boutique visée est celle de l'en-tête
     * X-Shopify-Shop-Domain authentifié (normalisé) ; si le `myshopify_domain` du corps existe et
     * diffère de l'en-tête, no-op journalisé (aucune désactivation). Le `domain` du corps ne sert
     * plus à résoudre.
     *
     * Sécurité : si le shop_domain ne résout aucune boutique → log warning + no-op
     * (mieux vaut laisser des webhooks actifs que de tout désactiver à tort).
     *
     * @param array       $data       Webhook data (payload JSON décodé)
     * @param string|null $shopDomain Shop domain reçu dans X-Shopify-Shop-Domain (header routing)
     * @return int <0 if KO, >0 if OK
     */
    private function handleAppUninstalled($data, $shopDomain = null)
    {
        global $conf;

        // Story webhooks-domaine-inconnu-rejete (2.6.3) : la boutique visée est celle de l'EN-TÊTE
        // authentifié (normalisé), JAMAIS celle désignée par le corps (le corps est signé avec un
        // secret commun à toutes les installations : un tiers y met le domaine d'une autre boutique
        // du même parc). Le `domain` du corps (domaine boutique en ligne) ne sert plus à résoudre.
        $payloadMyshopify = isset($data['myshopify_domain']) ? doli2shopStripShopDomain($data['myshopify_domain']) : '';
        $headerDomain = ($shopDomain !== null) ? doli2shopStripShopDomain($shopDomain) : '';

        $this->log(
            "WebhookManager::handleAppUninstalled - App uninstalled"
            . " headerShopDomain=" . ($headerDomain !== '' ? (doli2shopNormalizeShopDomain($headerDomain) ?: 'invalid_format') : 'empty'),
            LOG_INFO
        );

        // Incohérence corps/en-tête : no-op journalisé, aucune boutique désactivée.
        if ($payloadMyshopify !== '' && $payloadMyshopify !== $headerDomain) {
            $this->log(
                "WebhookManager::handleAppUninstalled - myshopify_domain du corps différent de l'en-tête authentifié"
                . " — désactivation annulée (no-op)",
                LOG_WARNING
            );
            return 1;
        }

        // Résoudre la boutique via StoreService (factory mockable, cohérent avec processEvent)
        $storeService = $this->createStoreServiceForRouting((int) $conf->entity);
        $resolution = $storeService->resolveStoreForWebhook($headerDomain);
        if ($resolution['status'] === 'error') {
            // Panne SQL : échec transitoire, jamais lu comme « boutique non résolue ».
            $this->errors[] = 'Store lookup failed';
            return -1;
        }
        $store = $resolution['store'];

        if ($store === null) {
            // Sécurité : boutique non résolue → ne pas désactiver en masse
            $this->log(
                "WebhookManager::handleAppUninstalled - Boutique non résolue pour l'en-tête authentifié"
                . " — désactivation annulée (sécurité : évite de couper les autres boutiques)",
                LOG_WARNING
            );
            // Retourner 1 (pas d'erreur) : l'event est traité, la sécurité a joué
            return 1;
        }

        // D-B : un domaine « constante » (legacy_constant) est routé vers la boutique PAR DÉFAUT ; si
        // celle-ci porte un AUTRE domaine, désactiver ses webhooks couperait la mauvaise boutique :
        // no-op journalisé. Boutique par défaut portant bien ce domaine (ou status `store`) : inchangé.
        if ($resolution['status'] === 'legacy_constant'
            && doli2shopStripShopDomain(isset($store->shop_domain) ? $store->shop_domain : '') !== $headerDomain) {
            $this->log(
                "WebhookManager::handleAppUninstalled - domaine de la constante routé vers la boutique par défaut d'un autre domaine"
                . " — désactivation annulée (no-op)",
                LOG_WARNING
            );
            return 1;
        }

        $fkStore = (int) $store->rowid;
        $this->log(
            "WebhookManager::handleAppUninstalled - Boutique résolue rowid=" . $fkStore
            . " label=\"" . ($store->label ?? '') . "\""
            . " — désactivation des webhooks fk_store=" . $fkStore,
            LOG_INFO
        );

        // Désactiver uniquement les webhooks de cette boutique.
        // Cas legacy (review MEDIUM) : une install dont la migration 2.3.4_2.3.5 est passée
        // mais le backfill PHP pas encore exécuté a des webhooks à fk_store=0. Ces webhooks
        // « non assignés » appartiennent à la boutique par DÉFAUT → on les inclut UNIQUEMENT
        // quand la boutique résolue est la boutique par défaut (jamais pour une secondaire,
        // sinon on couperait les webhooks non encore assignés d'autres boutiques).
        $isDefault = !empty($store->is_default);
        $sql  = "UPDATE " . MAIN_DB_PREFIX . "doli2shop_webhooks SET";
        $sql .= " status = 0";
        $sql .= " WHERE entity = " . ((int) $conf->entity);
        if ($isDefault) {
            $sql .= " AND fk_store IN (" . $fkStore . ", 0)";
        } else {
            $sql .= " AND fk_store = " . $fkStore;
        }

        $resql = SqlUtils::executeQuery($this->db, $sql, "WebhookManager::handleAppUninstalled", true, array(), 3);

        if ($resql === false) {
            $this->errors[] = $this->db->lasterror();
            return -1;
        }

        return 1;
    }
    
    /**
     * Process pending webhook events
     * This method should be called by a cron task
     *
     * Also recovers stuck events (status=3) that have been in processing
     * state for more than 5 minutes (inline processing crashed or timed out).
     *
     * @param int $limit Max number of events to process
     * @return int Number of events processed, -1 if error
     */
    public function processPendingEvents($limit = 100)
    {
        global $conf;

        $this->log("WebhookManager::processPendingEvents - limit=".$limit, LOG_DEBUG);

        // Récupérer les events stuck en status=3 (processing) depuis plus de 5 minutes
        // Cela signifie que le traitement inline a crashé ou timeout
        // 68-14a : défaut 15 min (et jamais sous max_execution_time) : au-dessus du temps de traitement réaliste d'un
        // événement (commande avec client, lignes, facture, paiement). À 5 min, un traitement lent était repris par un autre worker.
        $stuckTimeout = self::effectiveStuckTimeoutMinutes(
            getDolGlobalInt('DOLI2SHOP_WEBHOOK_STUCK_TIMEOUT_MIN', self::DEFAULT_STUCK_TIMEOUT_MINUTES), // Story 36.3
            (int) ini_get('max_execution_time')
        );
        $maxTries = self::normalizeMaxTries(getDolGlobalInt('DOLI2SHOP_WEBHOOK_MAX_TRIES', self::DEFAULT_MAX_TRIES)); // Story 36.2
        $eventsTable = MAIN_DB_PREFIX."doli2shop_webhook_events";
        $stuckTrace = "last_error = CONCAT(COALESCE(last_error, ''), ' [auto-reset stuck:', NOW(), ']')"; // Story 36.3 : trace détectable dans le Log Viewer
        $stuckWhere = " WHERE status = 3 AND TIMESTAMPDIFF(MINUTE, date_traitement, NOW()) > ".((int) $stuckTimeout)
            ." AND entity = ".((int) $conf->entity);
        $neverRetriedTopic = "'".$this->db->escape(self::TOPIC_NEVER_AUTO_RETRIED)."'";

        // 68-14a : un événement qui tue PHP (mémoire, délai maximal : non rattrapable par \Throwable) est
        // récupéré SANS que le compteur bouge, donc repris à chaque passage. La récupération consomme
        // désormais une tentative. Tentatives épuisées, ou topic d'inventaire (jamais rejoué : quantité
        // absolue) : dead-letter ; sinon remis en attente, avec le délai croissant de la sélection.
        $sqlDead = "UPDATE ".$eventsTable." SET status = 2, action_result = 'dead_letter', tries = tries + 1, ".$stuckTrace;
        $sqlDead .= $stuckWhere." AND (tries + 1 >= ".((int) $maxTries)." OR topic = ".$neverRetriedTopic.")";
        $resDead = $this->db->query($sqlDead);
        if ($resDead) {
            $deadCount = $this->db->affected_rows($resDead);
            if ($deadCount > 0) {
                $this->log("WebhookManager::processPendingEvents - ".$deadCount." stuck processing events marked dead_letter (tries exhausted or topic never retried)", LOG_WARNING);
            }
        } else {
            $this->log("WebhookManager::processPendingEvents - Error recovering stuck events (dead-letter): ".$this->db->lasterror(), LOG_ERR);
        }

        // Story webhooks-413-trop-gros-reprise : une ligne MINIMALE (sans corps, `object_gid` posé) revient à 4 (à relire),
        // jamais à 0 : à 0, sans corps, elle conclurait « Invalid JSON payload ».
        // Colonne `object_gid` absente (fichiers déposés sans réactiver le module) : requête historique, à l'identique.
        $hasObjectGid = doli2shopWebhookEventsHasObjectGid($this->db);
        $resetStatus = $hasObjectGid
            ? "CASE WHEN payload IS NULL AND object_gid IS NOT NULL THEN ".((int) self::STATUS_OVERSIZE)." ELSE 0 END"
            : "0";
        $sqlReset = "UPDATE ".$eventsTable." SET status = ".$resetStatus.", tries = tries + 1, ".$stuckTrace; // Remettre en pending pour retry
        $sqlReset .= $stuckWhere." AND tries + 1 < ".((int) $maxTries)." AND topic <> ".$neverRetriedTopic;
        $resReset = $this->db->query($sqlReset);
        if ($resReset) {
            $resetCount = $this->db->affected_rows($resReset);
            if ($resetCount > 0) {
                $this->log("WebhookManager::processPendingEvents - Reset ".$resetCount." stuck processing events to pending (one try consumed)", LOG_WARNING);
            }
        } else {
            $this->log("WebhookManager::processPendingEvents - Error recovering stuck events (reset): ".$this->db->lasterror(), LOG_ERR);
        }

        // 68-14a : `status=0` avec `tries >= max_tries` (événements d'avant la reprise bornée, ou après une baisse de
        // DOLI2SHOP_WEBHOOK_MAX_TRIES) : jamais sélectionnés (`tries < max`) ni purgés (`status` 1/2 seulement) : ils
        // resteraient invisibles à jamais. Dead-letter, journalisé et compté. date_traitement = maintenant : la
        // conservation de 30 jours des dead-letters court depuis ce passage.
        $sqlExhausted = "UPDATE ".$eventsTable." SET status = 2, action_result = 'dead_letter', date_traitement = NOW(),";
        $sqlExhausted .= " last_error = CONCAT(COALESCE(last_error, ''), ' [dead-letter: tentatives epuisees (tries >= ".((int) $maxTries).") au passage du cron:', NOW(), ']')";
        $sqlExhausted .= " WHERE status = 0 AND tries >= ".((int) $maxTries)." AND entity = ".((int) $conf->entity);
        $resExhausted = $this->db->query($sqlExhausted);
        if ($resExhausted) {
            $exhaustedCount = $this->db->affected_rows($resExhausted);
            if ($exhaustedCount > 0) {
                $this->log("WebhookManager::processPendingEvents - ".$exhaustedCount." pending events with tries >= max_tries (".$maxTries.") marked dead_letter", LOG_WARNING);
            }
        } else {
            $this->log("WebhookManager::processPendingEvents - Error dead-lettering exhausted pending events: ".$this->db->lasterror(), LOG_ERR);
        }

        // 68-14a : un événement en attente de reconnexion depuis plus de RECONNECT_PENDING_MAX_DAYS jours est
        // dead-letter (« reconnexion requise ») : la boutique ne s'est pas reconnectée, il n'attendra pas indéfiniment.
        $reconnectDomains = $this->getReconnectRequiredShopDomains();
        if (!empty($reconnectDomains)) {
            $sqlReconnectAged = "UPDATE ".$eventsTable." SET status = 2, action_result = 'dead_letter', date_traitement = NOW(),";
            $sqlReconnectAged .= " last_error = CONCAT(COALESCE(last_error, ''), ' [dead-letter: reconnexion requise, en attente depuis plus de ".((int) self::RECONNECT_PENDING_MAX_DAYS)." jours:', NOW(), ']')";
            $sqlReconnectAged .= " WHERE status = 0 AND entity = ".((int) $conf->entity);
            $sqlReconnectAged .= " AND date_reception < DATE_SUB(NOW(), INTERVAL ".((int) self::RECONNECT_PENDING_MAX_DAYS)." DAY)";
            $sqlReconnectAged .= " AND ".$this->eventShopDomainInSql('shop_domain', $reconnectDomains);
            $resReconnectAged = $this->db->query($sqlReconnectAged);
            if ($resReconnectAged) {
                $reconnectAgedCount = $this->db->affected_rows($resReconnectAged);
                if ($reconnectAgedCount > 0) {
                    $this->log("WebhookManager::processPendingEvents - ".$reconnectAgedCount." pending events waiting for Shopify reconnection for more than ".self::RECONNECT_PENDING_MAX_DAYS." days marked dead_letter (reconnexion requise)", LOG_WARNING);
                }
            } else {
                $this->log("WebhookManager::processPendingEvents - Error dead-lettering events waiting for reconnection: ".$this->db->lasterror(), LOG_ERR);
            }
        }

        // Story webhooks-413-trop-gros-reprise (AC11) : une ligne MINIMALE (payload NULL, object_gid posé) ne passe JAMAIS
        // par json_decode($payload). Si l'une d'elles se retrouve à status 0 (rejeu par une voie qui ignorerait le
        // statut 4), elle est ramenée à 4 ici : processOversizeEvents() la reprend par le chemin « relecture forcée ».
        if ($hasObjectGid) {
            $sqlOversizeBack = "UPDATE ".$eventsTable." SET status = ".((int) self::STATUS_OVERSIZE);
            $sqlOversizeBack .= " WHERE status = 0 AND payload IS NULL AND object_gid IS NOT NULL AND entity = ".((int) $conf->entity);
            $resOversizeBack = $this->db->query($sqlOversizeBack);
            if ($resOversizeBack && $this->db->affected_rows($resOversizeBack) > 0) {
                $this->log("WebhookManager::processPendingEvents - ".$this->db->affected_rows($resOversizeBack)." minimal oversize rows found at status 0, moved back to status 4 (re-read path)", LOG_WARNING);
            }
        }

        // Délai croissant entre deux tentatives (5, 10, 20, puis 40 min), mesuré depuis date_traitement
        // (posée par le claim 0 -> 3). Jamais tentée (tries = 0) ou sans date : sélectionnée tout de suite.
        $delayCase = "CASE tries";
        foreach (self::RETRY_DELAYS_MINUTES as $index => $delayMinutes) {
            if ($index < count(self::RETRY_DELAYS_MINUTES) - 1) {
                $delayCase .= " WHEN ".($index + 1)." THEN ".((int) $delayMinutes);
            } else {
                $delayCase .= " ELSE ".((int) $delayMinutes);
            }
        }
        $delayCase .= " END";
        // Epic 47-4 : ajouter shop_domain au SELECT pour le routage par boutique
        // 68-14a : les événements des boutiques en `token_reconnect_required` sont EXCLUS de la sélection : sinon,
        // ils occuperaient le LIMIT à chaque passage (plus anciens d'abord) et priveraient les boutiques saines.
        $sql = "SELECT rowid, topic, payload, shop_domain FROM ".MAIN_DB_PREFIX."doli2shop_webhook_events";
        $sql .= " WHERE status = 0"; // En attente
        $sql .= " AND tries < ".((int) $maxTries); // Max tentatives configurable
        $sql .= " AND (tries = 0 OR date_traitement IS NULL OR TIMESTAMPDIFF(MINUTE, date_traitement, NOW()) >= ".$delayCase.")";
        $sql .= " AND entity = ".((int) $conf->entity);
        if (!empty($reconnectDomains)) {
            $sql .= " AND NOT (".$this->eventShopDomainInSql('shop_domain', $reconnectDomains).")";
        }
        $sql .= " ORDER BY date_reception ASC";
        $sql .= " LIMIT ".((int) $limit);

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("WebhookManager::processPendingEvents - Error retrieving pending events: ".$this->db->lasterror(), LOG_ERR);
            return -1;
        }

        $processed = 0;
        $failed = 0;
        // Boutiques (domaine normalisé) passées en reconnexion requise PENDANT cette passe : leurs autres événements
        // sont sautés sans appel API (le premier a déjà prouvé que le jeton est refusé).
        $reconnectShops = array();
        $skippedReconnect = 0;
        while ($obj = $this->db->fetch_object($resql)) {
            // Epic 47-4 : shop_domain passé à processEvent pour le routage par boutique
            $shopDomain = isset($obj->shop_domain) ? (string) $obj->shop_domain : null;
            $shopKey = doli2shopStripShopDomain((string) $shopDomain);
            if ($shopKey !== '' && isset($reconnectShops[$shopKey])) {
                $skippedReconnect++;
                continue;
            }
            try {
                $result = $this->processEvent($obj->rowid, $obj->topic, $obj->payload, $shopDomain);
                if ($shopKey !== '' && is_array($this->lastRetryDecision) && ($this->lastRetryDecision['reason'] ?? '') === 'reconnect_required') {
                    $reconnectShops[$shopKey] = true;
                }
                if ($result > 0) {
                    $processed++;
                } else {
                    $failed++;
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->log("WebhookManager::processPendingEvents - Uncaught exception for event ".$obj->rowid.": ".$e->getMessage(), LOG_ERR);
                // Continuer avec les events suivants (ne pas bloquer la boucle)
            }
        }

        $this->db->free($resql);

        if ($skippedReconnect > 0) {
            $this->log("WebhookManager::processPendingEvents - ".$skippedReconnect." events skipped without API call (shops requiring Shopify reconnection: ".count($reconnectShops).")", LOG_WARNING);
        }

        if ($failed > 0) {
            $this->log("WebhookManager::processPendingEvents - Processed ".$processed.", failed ".$failed, LOG_WARNING);
        } else {
            $this->log("WebhookManager::processPendingEvents - Processed ".$processed." events", LOG_INFO);
        }

        return $processed;
    }
    
    /**
     * Âge maximal (jours) d'une ligne de statut 4 : `DOLI2SHOP_WEBHOOK_OVERSIZE_MAX_AGE_DAYS`, 7 par défaut, plancher 1,
     * borné à `DOLI2SHOP_WEBHOOK_RETENTION_DAYS - 1` (rétention active, plancher 1) : sinon purgeExpiredEvents() supprimerait
     * une ligne de statut 4 AVANT son expiration en dead-letter, c'est-à-dire sans trace de la perte.
     *
     * @return int
     */
    private function getOversizeMaxAgeDays()
    {
        $maxAgeDays = (int) getDolGlobalInt('DOLI2SHOP_WEBHOOK_OVERSIZE_MAX_AGE_DAYS', self::DEFAULT_OVERSIZE_MAX_AGE_DAYS);
        $maxAgeDays = $maxAgeDays < 1 ? self::DEFAULT_OVERSIZE_MAX_AGE_DAYS : $maxAgeDays;
        $retentionDays = (int) getDolGlobalInt('DOLI2SHOP_WEBHOOK_RETENTION_DAYS', 30);
        if ($retentionDays > 0) {
            $maxAgeDays = min($maxAgeDays, max(1, $retentionDays - 1));
        }
        return $maxAgeDays;
    }

    /**
     * Reprise des événements « trop gros » (statut 4, story webhooks-413-trop-gros-reprise), appelée par la tâche
     * planifiée `Doli2ShopWebhookProcess` après processPendingEvents(). JAMAIS dans la requête du webhook : la relecture
     * est un appel réseau, et le point d'entrée a déjà répondu 200.
     *
     * Chaque ligne passe par processEvent() (mêmes routage de boutique, licence, compte technique, boutiques en
     * reconnexion, claim atomique, reprise bornée que les autres événements) avec la relecture FORCÉE : l'état écrit
     * vient du seul état relu chez Shopify, le sujet (non signé) n'a aucune autorité.
     *
     * Ordre d'une passe : (1) expiration des lignes de plus de DOLI2SHOP_WEBHOOK_OVERSIZE_MAX_AGE_DAYS jours (dead-letter
     * « expiré », WARNING une fois par jour) ; (2) dead-letter des lignes dont les tentatives sont épuisées ; (3) sélection
     * `status = 4 AND tries < max AND entity` par `date_reception ASC` (délai croissant, boutiques en reconnexion exclues),
     * au plus OVERSIZE_BATCH_LIMIT lignes ; (4) COMMANDES seulement : UNE relecture par couple (domaine, commande), les
     * lignes sœurs d'une relecture réussie passent à `status = 1`, `action_result = 'duplicate'` (la réconciliation d'une
     * commande est par état, pas par sujet). Les PRODUITS ne sont jamais regroupés : le traitement dépend du sujet
     * (`products/delete` n'est pas une mise à jour), chaque ligne est donc traitée pour elle-même.
     * Colonne `object_gid` absente (migration non jouée) : aucune ligne à reprendre, retour 0 sans requête.
     *
     * @param  int $limit Lignes examinées par passage (plafonné à OVERSIZE_BATCH_LIMIT)
     * @return int Nombre de lignes reprises avec succès, -1 si la sélection échoue
     */
    public function processOversizeEvents($limit = self::OVERSIZE_BATCH_LIMIT)
    {
        global $conf;

        $limit = max(1, min((int) $limit, self::OVERSIZE_BATCH_LIMIT));
        $eventsTable = MAIN_DB_PREFIX."doli2shop_webhook_events";
        $entity = (int) $conf->entity;
        $maxTries = self::normalizeMaxTries(getDolGlobalInt('DOLI2SHOP_WEBHOOK_MAX_TRIES', self::DEFAULT_MAX_TRIES));
        $maxAgeDays = $this->getOversizeMaxAgeDays();

        // Colonne `object_gid` absente : aucune ligne de statut 4 n'a pu être écrite, rien à reprendre (et aucune requête
        // ne doit nommer la colonne).
        if (!doli2shopWebhookEventsHasObjectGid($this->db)) {
            $this->log("WebhookManager::processOversizeEvents - column object_gid missing, nothing to re-read", LOG_DEBUG);
            return 0;
        }

        $this->log("WebhookManager::processOversizeEvents - limit=".$limit, LOG_DEBUG);

        // (1) Expiration : une ligne jamais reprise ne reste pas indéfiniment (boutique jamais reconnectée, panne durable).
        $sqlExpired = "UPDATE ".$eventsTable." SET status = 2, action_result = 'dead_letter', date_traitement = NOW(),";
        $sqlExpired .= " last_error = CONCAT(COALESCE(last_error, ''), ' [dead-letter: expire, ligne trop grosse jamais reprise depuis plus de ".$maxAgeDays." jours:', NOW(), ']')";
        $sqlExpired .= " WHERE status = ".((int) self::STATUS_OVERSIZE)." AND entity = ".$entity;
        $sqlExpired .= " AND date_reception < DATE_SUB(NOW(), INTERVAL ".$maxAgeDays." DAY)";
        $resExpired = $this->db->query($sqlExpired);
        if ($resExpired) {
            $expiredCount = $this->db->affected_rows($resExpired);
            if ($expiredCount > 0 && doli2shopWebhookPacketWarnOncePerDay($this->db, 'oversize_expired')) {
                $this->log("WebhookManager::processOversizeEvents - ".$expiredCount." oversize events never re-read for more than ".$maxAgeDays." days marked dead_letter (expired)", LOG_WARNING);
            }
        } else {
            $this->log("WebhookManager::processOversizeEvents - Error expiring oversize events: ".$this->db->lasterror(), LOG_ERR);
        }

        // (2) Tentatives épuisées (baisse de DOLI2SHOP_WEBHOOK_MAX_TRIES, ou ligne rejouée) : jamais sélectionnée (`tries < max`).
        $sqlExhausted = "UPDATE ".$eventsTable." SET status = 2, action_result = 'dead_letter', date_traitement = NOW(),";
        $sqlExhausted .= " last_error = CONCAT(COALESCE(last_error, ''), ' [dead-letter: tentatives epuisees (tries >= ".((int) $maxTries).") au passage du cron:', NOW(), ']')";
        $sqlExhausted .= " WHERE status = ".((int) self::STATUS_OVERSIZE)." AND tries >= ".((int) $maxTries)." AND entity = ".$entity;
        $resExhausted = $this->db->query($sqlExhausted);
        if ($resExhausted) {
            $exhaustedCount = $this->db->affected_rows($resExhausted);
            if ($exhaustedCount > 0) {
                $this->log("WebhookManager::processOversizeEvents - ".$exhaustedCount." oversize events with tries >= max_tries (".$maxTries.") marked dead_letter", LOG_WARNING);
            }
        } else {
            $this->log("WebhookManager::processOversizeEvents - Error dead-lettering exhausted oversize events: ".$this->db->lasterror(), LOG_ERR);
        }

        // (3) Sélection : même délai croissant que les autres événements, mesuré depuis date_traitement (posée par le claim).
        $delayCase = "CASE tries";
        foreach (self::RETRY_DELAYS_MINUTES as $index => $delayMinutes) {
            if ($index < count(self::RETRY_DELAYS_MINUTES) - 1) {
                $delayCase .= " WHEN ".($index + 1)." THEN ".((int) $delayMinutes);
            } else {
                $delayCase .= " ELSE ".((int) $delayMinutes);
            }
        }
        $delayCase .= " END";
        $reconnectDomains = $this->getReconnectRequiredShopDomains();
        $sql = "SELECT rowid, topic, shop_domain, object_gid FROM ".$eventsTable;
        $sql .= " WHERE status = ".((int) self::STATUS_OVERSIZE);
        $sql .= " AND tries < ".((int) $maxTries);
        $sql .= " AND (tries = 0 OR date_traitement IS NULL OR TIMESTAMPDIFF(MINUTE, date_traitement, NOW()) >= ".$delayCase.")";
        $sql .= " AND entity = ".$entity;
        if (!empty($reconnectDomains)) {
            $sql .= " AND NOT (".$this->eventShopDomainInSql('shop_domain', $reconnectDomains).")";
        }
        $sql .= " ORDER BY date_reception ASC";
        $sql .= " LIMIT ".((int) $limit);

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("WebhookManager::processOversizeEvents - Error retrieving oversize events: ".$this->db->lasterror(), LOG_ERR);
            return -1;
        }
        $rows = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $rows[] = $obj;
        }
        $this->db->free($resql);

        // (4) Une relecture par (domaine, objet) ; les sœurs d'une relecture réussie sont marquées « duplicate ».
        $processed = 0;
        $failed = 0;
        $duplicates = 0;
        $groupResult = array();
        $reconnectShops = array();
        foreach ($rows as $row) {
            $shopDomain = isset($row->shop_domain) ? (string) $row->shop_domain : null;
            $shopKey = doli2shopStripShopDomain((string) $shopDomain);
            if ($shopKey !== '' && isset($reconnectShops[$shopKey])) {
                continue; // jeton refusé pendant cette passe : aucune relecture de plus pour cette boutique
            }
            // Seules les COMMANDES se regroupent (réconciliation par état : une relecture couvre tous les sujets). Un produit
            // dépend de son sujet (`products/delete` n'est pas une mise à jour) : jamais regroupé, clé unique par ligne.
            $isOrderRow = (strpos((string) $row->object_gid, 'gid://shopify/Order/') === 0);
            $groupKey = $isOrderRow ? $shopKey.'|'.(string) $row->object_gid : 'row|'.(int) $row->rowid;
            if (array_key_exists($groupKey, $groupResult)) {
                if ($groupResult[$groupKey] > 0) {
                    $sqlDup = "UPDATE ".$eventsTable." SET status = 1, action_result = 'duplicate', date_traitement = NOW()";
                    $sqlDup .= " WHERE rowid = ".((int) $row->rowid)." AND status = ".((int) self::STATUS_OVERSIZE)." AND entity = ".$entity;
                    $resDup = $this->db->query($sqlDup);
                    if ($resDup && $this->db->affected_rows($resDup) > 0) {
                        $duplicates++;
                    }
                }
                continue; // jamais de seconde relecture du même objet dans la passe
            }
            try {
                $result = $this->processEvent((int) $row->rowid, (string) $row->topic, null, $shopDomain, (string) $row->object_gid);
                $groupResult[$groupKey] = $result;
                if ($shopKey !== '' && is_array($this->lastRetryDecision) && ($this->lastRetryDecision['reason'] ?? '') === 'reconnect_required') {
                    $reconnectShops[$shopKey] = true;
                }
                if ($result > 0) {
                    $processed++;
                } else {
                    $failed++;
                }
            } catch (\Throwable $e) {
                $groupResult[$groupKey] = -1;
                $failed++;
                $this->log("WebhookManager::processOversizeEvents - Uncaught exception for event ".(int) $row->rowid.": ".$e->getMessage(), LOG_ERR);
            }
        }

        $this->log("WebhookManager::processOversizeEvents - re-read ".count($groupResult)." objects or rows, processed ".$processed.", failed ".$failed.", duplicates ".$duplicates, $failed > 0 ? LOG_WARNING : LOG_INFO);

        return $processed;
    }

    /**
     * Purge old webhook events that have been processed (dead-letters : conservés 30 jours minimum, 68-14a)
     *
     * @param int $hoursToKeep Number of hours to keep processed events (default 48)
     * @return int Number of events purged, -1 if error
     */
    public function purgeOldEvents($hoursToKeep = 0)
    {
        global $conf;

        // Use configured value if not specified
        if ($hoursToKeep == 0) {
            // v2.2.8: le paramètre UI "Jours de conservation" (admin/webhooks.php,
            // SHOPIFY_WEBHOOK_KEEP_DAYS) était sauvegardé mais jamais lu — la purge
            // utilisait toujours 48h. Il est désormais prioritaire s'il est défini.
            $keepDays = getDolGlobalInt('SHOPIFY_WEBHOOK_KEEP_DAYS', 0);
            if ($keepDays > 0) {
                $hoursToKeep = $keepDays * 24;
            } else {
                $hoursToKeep = getDolGlobalInt('DOLI2SHOP_WEBHOOK_PURGE_HOURS', 48);
            }
        }

        $this->log("WebhookManager::purgeOldEvents - hoursToKeep=".$hoursToKeep, LOG_INFO);

        $sql = "DELETE FROM ".MAIN_DB_PREFIX."doli2shop_webhook_events";
        $sql .= " WHERE (status = 1 OR status = 2)"; // Traité ou en erreur
        $sql .= " AND COALESCE(date_traitement, date_reception) < DATE_SUB(NOW(), INTERVAL ".((int) $hoursToKeep)." HOUR)";
        // 68-14a (décision 16/10) : un dead-letter reste visible et rejouable à la main au moins
        // DEAD_LETTER_KEEP_DAYS jours (ou la durée configurée si elle est plus longue) ; les autres
        // événements traités ou en erreur gardent la durée ci-dessus.
        $deadLetterHours = max((int) $hoursToKeep, self::DEAD_LETTER_KEEP_DAYS * 24);
        $sql .= " AND (action_result IS NULL OR action_result <> 'dead_letter'";
        $sql .= " OR COALESCE(date_traitement, date_reception) < DATE_SUB(NOW(), INTERVAL ".$deadLetterHours." HOUR))";
        $sql .= " AND entity = ".((int) $conf->entity);

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->errors[] = $this->db->lasterror();
            $this->log("WebhookManager::purgeOldEvents - Error purging old events: ".$this->db->lasterror(), LOG_ERR);
            return -1;
        }

        $affected = $this->db->affected_rows($resql);

        $this->log("WebhookManager::purgeOldEvents - Purged ".$affected." old webhook events", LOG_INFO);

        return $affected;
    }

    /**
     * Purge all webhook events beyond maximum retention, regardless of status.
     * Safety net: nothing survives beyond DOLI2SHOP_WEBHOOK_RETENTION_DAYS (default 30).
     *
     * @return int Number of purged events, or -1 on error
     * @since 2.2.0
     */
    public function purgeExpiredEvents()
    {
        global $conf;

        $retentionDays = getDolGlobalInt('DOLI2SHOP_WEBHOOK_RETENTION_DAYS', 30);
        if ($retentionDays <= 0) {
            return 0; // Disabled
        }

        $sql = "DELETE FROM " . MAIN_DB_PREFIX . "doli2shop_webhook_events";
        $sql .= " WHERE date_reception < DATE_SUB(NOW(), INTERVAL " . ((int) $retentionDays) . " DAY)";
        $sql .= " AND entity = " . ((int) $conf->entity);

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("WebhookManager::purgeExpiredEvents - SQL error: " . $this->db->lasterror(), LOG_ERR);
            return -1;
        }

        $affected = $this->db->affected_rows($resql);
        if ($affected > 0) {
            $this->log("WebhookManager::purgeExpiredEvents - Purged " . $affected
                . " expired events (retention=" . $retentionDays . " days)", LOG_INFO);
        }

        return $affected;
    }

    /**
     * Statistiques de temps de traitement par topic (Story 36.1).
     *
     * Calcule count / P50 / P95 / P99 / moyenne du processing_time_ms par topic
     * sur les N derniers jours, pour l'entité courante. Les percentiles sont
     * calculés EN PHP (MySQL ne fournit pas PERCENTILE_CONT — fonction Oracle/PostgreSQL),
     * ce qui garantit un comportement identique sur MySQL 5.7+ / MariaDB / MySQL 8.
     *
     * @param  int $days Fenêtre d'analyse en jours (défaut 7)
     * @return array Liste de ['topic','count','p50','p95','p99','avg'] triée par avg desc ; [] si vide
     * @since  2.3.0
     */
    public function getProcessingTimeStats($days = 7)
    {
        global $conf;

        $days = (int) $days;
        if ($days <= 0) {
            $days = 7;
        }
        $entity = (int) $conf->entity;

        // 1) Agrégat count + moyenne par topic
        $sql = "SELECT topic, COUNT(*) as nb, AVG(processing_time_ms) as avg_ms";
        $sql .= " FROM ".MAIN_DB_PREFIX."doli2shop_webhook_events";
        $sql .= " WHERE status = 1 AND processing_time_ms IS NOT NULL";
        $sql .= " AND date_reception >= DATE_SUB(NOW(), INTERVAL ".$days." DAY)";
        $sql .= " AND entity = ".$entity;
        $sql .= " GROUP BY topic ORDER BY avg_ms DESC";

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("WebhookManager::getProcessingTimeStats - SQL error: ".$this->db->lasterror(), LOG_ERR);
            return array();
        }

        $topics = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $topics[] = array('topic' => $obj->topic, 'count' => (int) $obj->nb, 'avg' => (int) round($obj->avg_ms));
        }
        $this->db->free($resql);

        if (empty($topics)) {
            return array();
        }

        if (count($topics) > 30) {
            $this->log("WebhookManager::getProcessingTimeStats - ".count($topics)." distinct topics (N+1 percentile queries)", LOG_WARNING);
        }

        // 2) Percentiles PHP par topic (jusqu'à 5000 valeurs/topic)
        $stats = array();
        foreach ($topics as $t) {
            $sqlVals = "SELECT processing_time_ms FROM ".MAIN_DB_PREFIX."doli2shop_webhook_events";
            $sqlVals .= " WHERE status = 1 AND processing_time_ms IS NOT NULL";
            $sqlVals .= " AND topic = '".$this->db->escape($t['topic'])."'";
            $sqlVals .= " AND date_reception >= DATE_SUB(NOW(), INTERVAL ".$days." DAY)";
            $sqlVals .= " AND entity = ".$entity;
            $sqlVals .= " ORDER BY processing_time_ms ASC";
            $sqlVals .= " LIMIT 5000";

            $values = array();
            $resVals = $this->db->query($sqlVals);
            if ($resVals) {
                while ($v = $this->db->fetch_object($resVals)) {
                    $values[] = (int) $v->processing_time_ms;
                }
                $this->db->free($resVals);
            }

            $stats[] = array(
                'topic' => $t['topic'],
                'count' => $t['count'],
                'p50' => $this->percentile($values, 0.50),
                'p95' => $this->percentile($values, 0.95),
                'p99' => $this->percentile($values, 0.99),
                'avg' => $t['avg'],
            );
        }

        return $stats;
    }

    /**
     * Percentile (nearest-rank) sur un tableau de valeurs DÉJÀ trié croissant.
     *
     * @param  array $sortedValues Valeurs entières triées asc
     * @param  float $p            Percentile [0..1]
     * @return int|null  Valeur du percentile, ou null si tableau vide
     * @since  2.3.0
     */
    private function percentile($sortedValues, $p)
    {
        $n = count($sortedValues);
        if ($n === 0) {
            return null;
        }
        if ($n === 1) {
            return (int) $sortedValues[0];
        }
        // Nearest-rank : rang = ceil(p * n), index = rang-1, borné à [0, n-1]
        $rank = (int) ceil($p * $n);
        $idx = $rank - 1;
        if ($idx < 0) {
            $idx = 0;
        }
        if ($idx > $n - 1) {
            $idx = $n - 1;
        }
        return (int) $sortedValues[$idx];
    }

    /**
     * Rejoue un lot d'événements en les remettant en attente (Story 36.2).
     *
     * Réinitialise status=0, tries=0, last_error=NULL, action_result=NULL pour les
     * events sélectionnés (de l'entité courante). Le CRON les reprendra au prochain passage.
     * Couvre aussi le « forçage » des dead_letter (même reset, sans condition de seuil).
     *
     * @param  array $eventIds Liste de rowid (valeurs assainies en interne)
     * @return int  Nombre d'events effectivement réinitialisés, -1 en erreur SQL
     * @since  2.3.0
     */
    public function replayBatch($eventIds)
    {
        global $conf;

        if (!is_array($eventIds) || empty($eventIds)) {
            return 0;
        }

        // Assainir : entiers positifs uniquement
        $safeIds = array_filter(array_map('intval', $eventIds), function ($id) {
            return $id > 0;
        });
        if (empty($safeIds)) {
            return 0;
        }

        $sql = "UPDATE ".MAIN_DB_PREFIX."doli2shop_webhook_events";
        // Story webhooks-413-trop-gros-reprise (AC11) : une ligne MINIMALE (payload NULL, object_gid posé) est remise à 4
        // (à relire chez Shopify), jamais à 0 : à 0, sans corps, elle conclurait « Invalid JSON payload ». Une ligne sans
        // `object_gid` (non identifiable) garde le comportement historique.
        // Colonne `object_gid` absente (fichiers déposés sans réactiver le module) : requête historique, à l'identique.
        $hasObjectGid = doli2shopWebhookEventsHasObjectGid($this->db);
        $sql .= $hasObjectGid
            ? " SET status = CASE WHEN payload IS NULL AND object_gid IS NOT NULL THEN ".((int) self::STATUS_OVERSIZE)." ELSE 0 END,"
            : " SET status = 0,";
        // `date_reception` n'est repoussée QUE pour une ligne minimale DÉJÀ EXPIRÉE (plus de DOLI2SHOP_WEBHOOK_OVERSIZE_MAX_AGE_DAYS
        // jours) : sans cela, ce rejeu serait aussitôt ré-expiré par processOversizeEvents(), sans relecture. Une ligne plus
        // jeune garde sa date : la fenêtre de grâce « introuvable » (30 min après réception) n'est pas offerte de nouveau à
        // chaque rejeu manuel, un objet réellement supprimé chez Shopify retombe en dead-letter dès la première relecture.
        if ($hasObjectGid) {
            $sql .= " date_reception = CASE WHEN payload IS NULL AND object_gid IS NOT NULL AND date_reception < DATE_SUB(NOW(), INTERVAL ".((int) $this->getOversizeMaxAgeDays())." DAY) THEN NOW() ELSE date_reception END,";
        }
        $sql .= " tries = 0, last_error = NULL, action_result = NULL";
        $sql .= " WHERE rowid IN (".implode(',', $safeIds).")";
        $sql .= " AND entity = ".((int) $conf->entity);

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("WebhookManager::replayBatch - SQL error: ".$this->db->lasterror(), LOG_ERR);
            return -1;
        }

        $affected = $this->db->affected_rows($resql);
        $this->log("WebhookManager::replayBatch - Reset ".$affected." events for retry", LOG_INFO);

        return $affected;
    }

    /**
     * Purge webhook events linked to a specific Dolibarr order.
     * Called on ORDER_CLOSE trigger to clean up events for completed orders.
     *
     * @param int $dolibarrOrderId Dolibarr order rowid
     * @return int Number of purged events, or -1 on error
     * @since 2.2.0
     */
    public function purgeEventsByOrderId($dolibarrOrderId)
    {
        global $conf;

        if (empty($dolibarrOrderId) || (int) $dolibarrOrderId <= 0) {
            return 0;
        }

        $sql = "DELETE FROM " . MAIN_DB_PREFIX . "doli2shop_webhook_events";
        $sql .= " WHERE dolibarr_object_type = 'commande'";
        $sql .= " AND dolibarr_object_id = " . ((int) $dolibarrOrderId);
        $sql .= " AND entity = " . ((int) $conf->entity);

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("WebhookManager::purgeEventsByOrderId - SQL error for order #"
                . $dolibarrOrderId . ": " . $this->db->lasterror(), LOG_ERR);
            return -1;
        }

        $affected = $this->db->affected_rows($resql);
        if ($affected > 0) {
            $this->log("WebhookManager::purgeEventsByOrderId - Purged " . $affected
                . " events for order #" . $dolibarrOrderId, LOG_INFO);
        }

        return $affected;
    }
}