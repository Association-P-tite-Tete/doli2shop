<?php
/**
 * @file        class/orderimportfailure.class.php
 * @brief       Commandes Shopify en échec d'import : stockage tolérant et transitions (table llx_doli2shop_order_import_failures)
 *
 * Story import-historique-echec-jamais-retente (2.6.3). Une ligne par (entity, fk_store, shopify_order_id) : source, code de
 * raison, message assaini, tentatives, dates, état. Écrit et résolu en UN SEUL point,
 * ShopifyOrderManager::processSingleOrderFromWebhook(), par lequel passent tous les imports par identifiant.
 *
 * Aucune méthode d'écriture ne lève d'exception ni ne bloque l'import : table absente ou erreur SQL = journal WARNING,
 * valeur de retour false (modèle ActionLogger). Les transitions et la troncature sont des fonctions PURES (testables sans base).
 *
 * Boutique : `fk_store` écrit = boutique courante ; lecture / mise à jour / relance de la boutique par défaut via
 * doli2shopBuildStoreScopedSqlFilter (`IN (0, X)`), comme ShopifyOrderManager::orderExists() ; une ligne existante est
 * mise à jour, jamais doublée. Filtre `entity` partout. Aucun texte affiché : codes et messages en anglais.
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

// Protection contre accès direct
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}

require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';

/**
 * Dépôt des commandes Shopify dont l'import a échoué.
 */
class OrderImportFailure
{
    use LoggerTrait;

    /** États */
    public const STATE_OPEN = 'open';
    public const STATE_NOT_FOUND = 'not_found';
    public const STATE_RESOLVED = 'resolved';
    public const STATE_SKIPPED = 'skipped';

    /** Sources (posées par l'appelant de processSingleOrderFromWebhook()) */
    public const SOURCE_WEBHOOK = 'webhook';
    public const SOURCE_CATCHUP = 'catchup';
    public const SOURCE_HISTORICAL = 'historical';
    public const SOURCE_RETRY = 'retry';

    /** Codes de raison */
    public const REASON_IMPORT_ERROR = 'import_error';
    public const REASON_NOT_FOUND = 'not_found';
    public const REASON_EXCEPTION = 'exception';

    /** Actions décidées par decideTransition() */
    public const ACTION_OPEN = 'open';
    public const ACTION_RESOLVE = 'resolve';
    public const ACTION_SKIP = 'skip';
    public const ACTION_NONE = 'none';

    /** Plafond de relance automatique (`auto_tries`) : constante DOLI2SHOP_ORDER_FAILURE_MAX_AUTO_TRIES */
    public const DEFAULT_MAX_AUTO_TRIES = 10;
    /** Taille du lot de relance du rattrapage, par appel et par boutique : constante DOLI2SHOP_CATCHUP_RETRY_FAILED_MAX */
    public const DEFAULT_RETRY_BATCH_MAX = 20;
    /** Longueur maximale du message stocké, en octets UTF-8 */
    public const MESSAGE_MAX_BYTES = 255;

    /**
     * Raisons de refus métier : retour 0 de createOrder() avec lastSkipReason ; 2.6.14 : `excluded_by_tag` (commande portant un
     * tag d'exclusion de la boutique, refusée par la porte du point unique avant le tiers).
     */
    private const SKIP_REASONS = array('unpaid', 'unpaid_status_unknown', 'taxes_included_unknown', 'excluded_by_tag');

    /** Réception des commandes coupée : aucun changement de ligne */
    private const SKIP_REASON_DISABLED = 'order_import_disabled';

    /** @var DoliDB */
    private $db;

    /** @var int */
    private $entity;

    /** @var string Dernière erreur SQL */
    public $error = '';

    /**
     * @param DoliDB   $db     Connexion base
     * @param int|null $entity Entité (null = entité courante)
     */
    public function __construct($db, $entity = null)
    {
        global $conf;
        $this->db = $db;
        $this->entity = ($entity !== null && (int) $entity > 0) ? (int) $entity : (int) ($conf->entity ?? 1);
    }

    // =========================================================================
    // Fonctions pures
    // =========================================================================

    /**
     * Décide la transition d'après le retour de processSingleOrderFromWebhook() (fonction pure).
     *
     * - retour < 0 : `open` (créée ou rouverte depuis tout état) ; raison `not_found` + état `not_found` si Shopify a répondu
     *   « commande inconnue », sinon `import_error` + état `open` ;
     * - retour > 0, ou 0 sans raison de refus (déjà importée, création concurrente) : `resolve` ;
     * - 0 + `unpaid` / `unpaid_status_unknown` / `taxes_included_unknown` / `excluded_by_tag` (2.6.14) : `skip` (raison gardée,
     *   aucune création ; une ligne `open` sort du lot de relance, résolue si le tag est retiré puis la commande importée) ;
     * - 0 + `order_import_disabled` (ou raison inconnue) : `none`.
     *
     * @param  int         $result       Retour de processSingleOrderFromWebhook()
     * @param  string|null $skipReason   lastSkipReason du gestionnaire
     * @param  bool        $notFound     lastFailureNotFound du gestionnaire
     * @return array{action:string,state:string,reason:string}
     */
    public static function decideTransition(int $result, ?string $skipReason, bool $notFound): array
    {
        if ($result < 0) {
            return array(
                'action' => self::ACTION_OPEN,
                'state' => $notFound ? self::STATE_NOT_FOUND : self::STATE_OPEN,
                'reason' => $notFound ? self::REASON_NOT_FOUND : self::REASON_IMPORT_ERROR,
            );
        }
        if ($result > 0) {
            return array('action' => self::ACTION_RESOLVE, 'state' => self::STATE_RESOLVED, 'reason' => '');
        }
        if ($skipReason === null || $skipReason === '') {
            return array('action' => self::ACTION_RESOLVE, 'state' => self::STATE_RESOLVED, 'reason' => '');
        }
        if (in_array($skipReason, self::SKIP_REASONS, true)) {
            return array('action' => self::ACTION_SKIP, 'state' => self::STATE_SKIPPED, 'reason' => $skipReason);
        }
        return array('action' => self::ACTION_NONE, 'state' => '', 'reason' => '');
    }

    /**
     * Tronque une chaîne à $maxBytes octets UTF-8 sans couper un caractère (fonction pure). Une chaîne qui n'est pas de
     * l'UTF-8 valide est d'abord assainie (octets invalides retirés).
     *
     * @param  string $value    Texte
     * @param  int    $maxBytes Taille maximale en octets
     * @return string
     */
    public static function truncateUtf8(string $value, int $maxBytes = self::MESSAGE_MAX_BYTES): string
    {
        if (preg_match('//u', $value) !== 1) {
            $value = function_exists('mb_scrub') ? mb_scrub($value, 'UTF-8') : (string) @iconv('UTF-8', 'UTF-8//IGNORE', $value);
        }
        if (strlen($value) <= $maxBytes) {
            return $value;
        }
        if (function_exists('mb_strcut')) {
            return mb_strcut($value, 0, $maxBytes, 'UTF-8');
        }
        $cut = substr($value, 0, $maxBytes);
        while ($cut !== '' && preg_match('//u', $cut) !== 1) {
            $cut = substr($cut, 0, -1);
        }
        return $cut;
    }

    /**
     * Construit le message stocké depuis les erreurs du gestionnaire (fonction pure) : caractères de contrôle neutralisés,
     * adresses e-mail masquées (une erreur peut citer une donnée personnelle), puis troncature à 255 octets UTF-8.
     *
     * @param  array|string $errors Erreurs (chaînes)
     * @return string
     */
    public static function buildMessage($errors): string
    {
        $parts = array();
        foreach ((array) $errors as $error) {
            if (is_scalar($error) && trim((string) $error) !== '') {
                $parts[] = trim((string) $error);
            }
        }
        $text = implode(', ', $parts);
        if (preg_match('//u', $text) !== 1) {
            $text = function_exists('mb_scrub') ? mb_scrub($text, 'UTF-8') : (string) @iconv('UTF-8', 'UTF-8//IGNORE', $text);
        }
        $text = (string) preg_replace('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', ' ', $text);
        $text = (string) preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[email]', $text);
        return self::truncateUtf8($text, self::MESSAGE_MAX_BYTES);
    }

    /**
     * Plafond de relance automatique (constante DOLI2SHOP_ORDER_FAILURE_MAX_AUTO_TRIES, défaut 10).
     *
     * @return int
     */
    public static function maxAutoTries(): int
    {
        $value = function_exists('getDolGlobalInt') ? getDolGlobalInt('DOLI2SHOP_ORDER_FAILURE_MAX_AUTO_TRIES', self::DEFAULT_MAX_AUTO_TRIES) : self::DEFAULT_MAX_AUTO_TRIES;
        return $value > 0 ? $value : self::DEFAULT_MAX_AUTO_TRIES;
    }

    /**
     * Taille du lot de relance du rattrapage (constante DOLI2SHOP_CATCHUP_RETRY_FAILED_MAX, défaut 20).
     *
     * @return int
     */
    public static function retryBatchMax(): int
    {
        $value = function_exists('getDolGlobalInt') ? getDolGlobalInt('DOLI2SHOP_CATCHUP_RETRY_FAILED_MAX', self::DEFAULT_RETRY_BATCH_MAX) : self::DEFAULT_RETRY_BATCH_MAX;
        return $value > 0 ? $value : self::DEFAULT_RETRY_BATCH_MAX;
    }

    // =========================================================================
    // Écriture (jamais bloquante)
    // =========================================================================

    /**
     * Applique au stockage la transition décidée d'après le retour de processSingleOrderFromWebhook().
     *
     * @param  int         $storeId        Boutique courante (0 = chemin historique)
     * @param  bool        $isSecondary    Boutique secondaire (filtre strict) ou par défaut (`IN (0, X)`)
     * @param  string      $shopifyOrderId Identifiant Shopify
     * @param  string      $orderName      Numéro de commande (peut être vide)
     * @param  string      $source         Source de l'import
     * @param  int         $result         Retour de processSingleOrderFromWebhook()
     * @param  string|null $skipReason     lastSkipReason
     * @param  bool        $notFound       lastFailureNotFound
     * @param  array       $errors         Erreurs du gestionnaire
     * @return bool        true si une écriture a eu lieu sans erreur (ou rien à faire), false sur erreur SQL
     */
    public function recordOutcome(int $storeId, bool $isSecondary, string $shopifyOrderId, string $orderName, string $source, int $result, ?string $skipReason, bool $notFound, array $errors): bool
    {
        try {
            $transition = self::decideTransition($result, $skipReason, $notFound);
            switch ($transition['action']) {
                case self::ACTION_OPEN:
                    return $this->recordFailure($storeId, $isSecondary, $shopifyOrderId, $orderName, $source, $transition['reason'], $transition['state'], self::buildMessage($errors));
                case self::ACTION_RESOLVE:
                    return $this->markResolved($storeId, $isSecondary, $shopifyOrderId);
                case self::ACTION_SKIP:
                    return $this->markSkipped($storeId, $isSecondary, $shopifyOrderId, $transition['reason']);
                default:
                    return true;
            }
        } catch (\Throwable $e) {
            $this->log('OrderImportFailure::recordOutcome - non-blocking error: ' . get_class($e), LOG_WARNING);
            return false;
        }
    }

    /**
     * Enregistre un échec : crée la ligne ou met à jour l'existante (rouverte depuis tout état, tries + 1).
     *
     * @param  int    $storeId        Boutique courante
     * @param  bool   $isSecondary    Boutique secondaire ?
     * @param  string $shopifyOrderId Identifiant Shopify
     * @param  string $orderName      Numéro de commande (vide = inconnu, conserve l'éventuel numéro déjà connu)
     * @param  string $source         Source de l'import
     * @param  string $reasonCode     Code de raison
     * @param  string $state          État (`open` ou `not_found`)
     * @param  string $message        Message DÉJÀ assaini (voir buildMessage())
     * @return bool
     */
    public function recordFailure(int $storeId, bool $isSecondary, string $shopifyOrderId, string $orderName, string $source, string $reasonCode, string $state, string $message): bool
    {
        try {
            if (!self::isValidShopifyOrderId($shopifyOrderId)) {
                $this->log('OrderImportFailure::recordFailure - invalid Shopify order id, nothing recorded', LOG_WARNING);
                return false;
            }
            $now = $this->nowSql();
            $message = self::truncateUtf8($message, self::MESSAGE_MAX_BYTES);
            $orderName = self::truncateUtf8($orderName, 64);

            $existing = $this->findRow($storeId, $isSecondary, $shopifyOrderId);
            if ($existing === false) {
                return false;
            }
            if ($existing !== null) {
                $fromResolved = ($existing['status'] === self::STATE_RESOLVED);
                $sql = "UPDATE " . MAIN_DB_PREFIX . "doli2shop_order_import_failures SET";
                $sql .= " tries = tries + 1,";
                $sql .= " status = '" . $this->db->escape($state) . "',";
                $sql .= " reason_code = '" . $this->db->escape($reasonCode) . "',";
                $sql .= " message = '" . $this->db->escape($message) . "',";
                $sql .= " date_last_failure = '" . $this->db->escape($now) . "',";
                $sql .= " date_resolved = NULL";
                if ($fromResolved) {
                    // Nouvel incident après une résolution : source d'origine et plafond de relance repartent de zéro.
                    $sql .= ", source = '" . $this->db->escape($source) . "', auto_tries = 0";
                }
                if ($orderName !== '') {
                    $sql .= ", shopify_order_name = '" . $this->db->escape($orderName) . "'";
                }
                $sql .= " WHERE rowid = " . (int) $existing['rowid'];
                $sql .= " AND entity = " . (int) $this->entity;
                return $this->execute($sql);
            }

            $sql = "INSERT INTO " . MAIN_DB_PREFIX . "doli2shop_order_import_failures";
            $sql .= " (entity, fk_store, shopify_order_id, shopify_order_name, source, reason_code, message, tries, auto_tries, date_first_failure, date_last_failure, date_resolved, status)";
            $sql .= " VALUES (" . (int) $this->entity . ", " . max(0, $storeId) . ", '" . $this->db->escape($shopifyOrderId) . "', ";
            $sql .= ($orderName !== '' ? "'" . $this->db->escape($orderName) . "'" : "NULL") . ", ";
            $sql .= "'" . $this->db->escape($source) . "', '" . $this->db->escape($reasonCode) . "', '" . $this->db->escape($message) . "', ";
            $sql .= "1, 0, '" . $this->db->escape($now) . "', '" . $this->db->escape($now) . "', NULL, '" . $this->db->escape($state) . "')";
            // Création concurrente entre le SELECT et l'INSERT : la clé UNIQUE (entity, fk_store, commande) ramène à une mise à jour.
            // Les affectations sont évaluées de gauche à droite : source / auto_tries (qui lisent l'ancien `status`) PRÉCÈDENT status.
            $sql .= " ON DUPLICATE KEY UPDATE source = IF(status = '" . self::STATE_RESOLVED . "', VALUES(source), source),";
            $sql .= " auto_tries = IF(status = '" . self::STATE_RESOLVED . "', 0, auto_tries),";
            $sql .= " shopify_order_name = COALESCE(VALUES(shopify_order_name), shopify_order_name),";
            $sql .= " tries = tries + 1, status = VALUES(status), reason_code = VALUES(reason_code),";
            $sql .= " message = VALUES(message), date_last_failure = VALUES(date_last_failure), date_resolved = NULL";
            return $this->execute($sql);
        } catch (\Throwable $e) {
            $this->log('OrderImportFailure::recordFailure - non-blocking error: ' . get_class($e), LOG_WARNING);
            return false;
        }
    }

    /**
     * Résout la ligne (depuis tout état non résolu) : `resolved` + date. Sans ligne : aucun effet.
     *
     * @param  int    $storeId        Boutique courante
     * @param  bool   $isSecondary    Boutique secondaire ?
     * @param  string $shopifyOrderId Identifiant Shopify
     * @return bool
     */
    public function markResolved(int $storeId, bool $isSecondary, string $shopifyOrderId): bool
    {
        $sql = "UPDATE " . MAIN_DB_PREFIX . "doli2shop_order_import_failures SET";
        $sql .= " status = '" . self::STATE_RESOLVED . "', date_resolved = '" . $this->db->escape($this->nowSql()) . "'";
        $sql .= " WHERE entity = " . (int) $this->entity;
        $sql .= " AND shopify_order_id = '" . $this->db->escape($shopifyOrderId) . "'";
        $sql .= " AND status <> '" . self::STATE_RESOLVED . "'";
        $sql .= $this->storeFilter($storeId, $isSecondary);
        return $this->execute($sql);
    }

    /**
     * Passe la ligne existante à `skipped` (refus métier), raison gardée. Aucune création.
     *
     * @param  int    $storeId        Boutique courante
     * @param  bool   $isSecondary    Boutique secondaire ?
     * @param  string $shopifyOrderId Identifiant Shopify
     * @param  string $reason         unpaid, unpaid_status_unknown, taxes_included_unknown ou excluded_by_tag (2.6.14)
     * @return bool
     */
    public function markSkipped(int $storeId, bool $isSecondary, string $shopifyOrderId, string $reason): bool
    {
        $sql = "UPDATE " . MAIN_DB_PREFIX . "doli2shop_order_import_failures SET";
        $sql .= " status = '" . self::STATE_SKIPPED . "', reason_code = '" . $this->db->escape($reason) . "'";
        $sql .= " WHERE entity = " . (int) $this->entity;
        $sql .= " AND shopify_order_id = '" . $this->db->escape($shopifyOrderId) . "'";
        $sql .= " AND status IN ('" . self::STATE_OPEN . "', '" . self::STATE_NOT_FOUND . "', '" . self::STATE_SKIPPED . "')";
        $sql .= $this->storeFilter($storeId, $isSecondary);
        return $this->execute($sql);
    }

    /**
     * Compte une relance automatique du rattrapage (`auto_tries` + 1), par rowid.
     *
     * @param  int $rowid Rowid de la ligne
     * @return bool
     */
    public function incrementAutoTries(int $rowid): bool
    {
        $sql = "UPDATE " . MAIN_DB_PREFIX . "doli2shop_order_import_failures SET auto_tries = auto_tries + 1";
        $sql .= " WHERE rowid = " . (int) $rowid . " AND entity = " . (int) $this->entity;
        return $this->execute($sql);
    }

    // =========================================================================
    // Lecture
    // =========================================================================

    /**
     * Lot de relance du rattrapage : états `open` seulement (jamais `not_found`), plafond d'`auto_tries` non atteint, les plus
     * anciens échecs d'abord, hors identifiants exclus (traités dans la passe, webhooks en attente).
     *
     * @param  int      $storeId        Boutique courante
     * @param  bool     $isSecondary    Boutique secondaire ?
     * @param  int      $limit          Taille maximale du lot
     * @param  string[] $excludedIds    Identifiants Shopify à exclure
     * @param  int      $maxAutoTries   Plafond d'auto_tries
     * @return array<int,array{rowid:int,shopify_order_id:string}>|null  null si la lecture a échoué
     */
    public function fetchRetryBatch(int $storeId, bool $isSecondary, int $limit, array $excludedIds, int $maxAutoTries): ?array
    {
        $sql = "SELECT rowid, shopify_order_id FROM " . MAIN_DB_PREFIX . "doli2shop_order_import_failures";
        $sql .= " WHERE entity = " . (int) $this->entity;
        $sql .= " AND status = '" . self::STATE_OPEN . "'";
        $sql .= " AND auto_tries < " . (int) $maxAutoTries;
        $sql .= $this->storeFilter($storeId, $isSecondary);
        $safeIds = array();
        foreach ($excludedIds as $excludedId) {
            if (self::isValidShopifyOrderId((string) $excludedId)) {
                $safeIds[] = "'" . $this->db->escape((string) $excludedId) . "'";
            }
        }
        if (!empty($safeIds)) {
            $sql .= " AND shopify_order_id NOT IN (" . implode(', ', $safeIds) . ")";
        }
        $sql .= " ORDER BY date_last_failure ASC, rowid ASC";
        $sql .= " LIMIT " . max(1, (int) $limit);

        $rows = array();
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log('OrderImportFailure::fetchRetryBatch - SQL error: ' . $this->db->lasterror(), LOG_WARNING);
            return null;
        }
        while ($obj = $this->db->fetch_object($resql)) {
            $rows[] = array('rowid' => (int) $obj->rowid, 'shopify_order_id' => (string) $obj->shopify_order_id);
        }
        return $rows;
    }

    /**
     * Liste paginée (par rowid croissant) des échecs, SANS le message : pour la route REST de lecture et de relance.
     *
     * @param  int         $storeId       Boutique (0 = toutes)
     * @param  bool        $isSecondary   Boutique secondaire ?
     * @param  string[]    $statuses      États retenus (vide = tous)
     * @param  int         $afterId       Curseur : rowid strictement supérieur
     * @param  int         $limit         Taille de page (1-50)
     * @param  string|null $shopifyOrderId Une seule commande (null = toutes)
     * @return array{rows:array<int,array>,has_more:bool,error:bool}
     */
    public function listFailures(int $storeId, bool $isSecondary, array $statuses, int $afterId, int $limit, ?string $shopifyOrderId = null): array
    {
        $limit = max(1, min(50, $limit));
        $sql = "SELECT " . self::publicColumns() . " FROM " . MAIN_DB_PREFIX . "doli2shop_order_import_failures";
        $sql .= " WHERE entity = " . (int) $this->entity;
        $sql .= " AND rowid > " . max(0, $afterId);
        $sql .= $this->storeFilter($storeId, $isSecondary);
        if (!empty($statuses)) {
            $quoted = array();
            foreach ($statuses as $status) {
                $quoted[] = "'" . $this->db->escape((string) $status) . "'";
            }
            $sql .= " AND status IN (" . implode(', ', $quoted) . ")";
        }
        if ($shopifyOrderId !== null && $shopifyOrderId !== '') {
            $sql .= " AND shopify_order_id = '" . $this->db->escape($shopifyOrderId) . "'";
        }
        $sql .= " ORDER BY rowid ASC LIMIT " . ($limit + 1);

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log('OrderImportFailure::listFailures - SQL error: ' . $this->db->lasterror(), LOG_WARNING);
            return array('rows' => array(), 'has_more' => false, 'error' => true);
        }
        $rows = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $rows[] = self::formatRow($obj);
        }
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }
        return array('rows' => $rows, 'has_more' => $hasMore, 'error' => false);
    }

    /**
     * Résumé pour le diagnostic exporté : nombre d'échecs ouverts, plus ancien, 50 premiers (sans message).
     *
     * @return array{available:bool,open_count:int,oldest_open:?string,failures:array<int,array>}
     */
    public function diagnosticSummary(): array
    {
        $summary = array('available' => false, 'open_count' => 0, 'oldest_open' => null, 'failures' => array());
        try {
            $base = " FROM " . MAIN_DB_PREFIX . "doli2shop_order_import_failures WHERE entity = " . (int) $this->entity;

            $resql = $this->db->query("SELECT COUNT(*) AS nb, MIN(date_first_failure) AS oldest" . $base . " AND status = '" . self::STATE_OPEN . "'");
            if (!$resql) {
                return $summary;
            }
            $summary['available'] = true;
            if ($obj = $this->db->fetch_object($resql)) {
                $summary['open_count'] = (int) $obj->nb;
                $summary['oldest_open'] = !empty($obj->oldest) ? (string) $obj->oldest : null;
            }

            $resql = $this->db->query("SELECT " . self::publicColumns() . $base
                . " AND status IN ('" . self::STATE_OPEN . "', '" . self::STATE_NOT_FOUND . "') ORDER BY date_first_failure ASC, rowid ASC LIMIT 50");
            if ($resql) {
                while ($obj = $this->db->fetch_object($resql)) {
                    $summary['failures'][] = self::formatRow($obj);
                }
            }
        } catch (\Throwable $e) {
            $this->log('OrderImportFailure::diagnosticSummary - non-blocking error: ' . get_class($e), LOG_WARNING);
        }
        return $summary;
    }

    // =========================================================================
    // Aides internes
    // =========================================================================

    /**
     * Un identifiant Shopify de commande : entier strictement positif de 1 à 20 chiffres.
     *
     * @param  string $value
     * @return bool
     */
    public static function isValidShopifyOrderId(string $value): bool
    {
        return preg_match('/^[1-9][0-9]{0,19}$/', $value) === 1;
    }

    /**
     * Colonnes exposées (jamais `message`).
     *
     * @return string
     */
    private static function publicColumns(): string
    {
        return 'rowid, fk_store, shopify_order_id, shopify_order_name, source, reason_code, status, tries, auto_tries, date_first_failure, date_last_failure, date_resolved';
    }

    /**
     * @param  object $obj Ligne SQL
     * @return array
     */
    private static function formatRow($obj): array
    {
        return array(
            'id' => (int) $obj->rowid,
            'store_id' => (int) $obj->fk_store,
            'shopify_order_id' => (string) $obj->shopify_order_id,
            'shopify_order_name' => isset($obj->shopify_order_name) && $obj->shopify_order_name !== null ? (string) $obj->shopify_order_name : '',
            'source' => (string) $obj->source,
            'reason_code' => (string) $obj->reason_code,
            'status' => (string) $obj->status,
            'tries' => (int) $obj->tries,
            'auto_tries' => (int) $obj->auto_tries,
            'date_first_failure' => isset($obj->date_first_failure) ? (string) $obj->date_first_failure : '',
            'date_last_failure' => isset($obj->date_last_failure) ? (string) $obj->date_last_failure : '',
            'date_resolved' => isset($obj->date_resolved) && $obj->date_resolved !== null ? (string) $obj->date_resolved : '',
        );
    }

    /**
     * Filtre de boutique : aucune boutique (<= 0) = aucun filtre ; secondaire = `= X` ; par défaut = `IN (0, X)`.
     *
     * @param  int  $storeId
     * @param  bool $isSecondary
     * @return string
     */
    private function storeFilter(int $storeId, bool $isSecondary): string
    {
        return doli2shopBuildStoreScopedSqlFilter($storeId, $isSecondary, 'fk_store');
    }

    /**
     * Ligne existante de la commande dans la portée de la boutique (la plus ancienne si plusieurs).
     *
     * @return array|null|false  null = aucune ligne, false = erreur SQL
     */
    private function findRow(int $storeId, bool $isSecondary, string $shopifyOrderId)
    {
        $sql = "SELECT rowid, status, source FROM " . MAIN_DB_PREFIX . "doli2shop_order_import_failures";
        $sql .= " WHERE entity = " . (int) $this->entity;
        $sql .= " AND shopify_order_id = '" . $this->db->escape($shopifyOrderId) . "'";
        $sql .= $this->storeFilter($storeId, $isSecondary);
        $sql .= " ORDER BY rowid ASC LIMIT 1";
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log('OrderImportFailure::findRow - SQL error (table missing before migration?): ' . $this->db->lasterror(), LOG_WARNING);
            return false;
        }
        $obj = $this->db->fetch_object($resql);
        if (!$obj) {
            return null;
        }
        return array('rowid' => (int) $obj->rowid, 'status' => (string) $obj->status, 'source' => (string) $obj->source);
    }

    /**
     * Exécute une écriture : false + WARNING sur erreur, jamais d'exception.
     *
     * @param  string $sql
     * @return bool
     */
    private function execute(string $sql): bool
    {
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->error = (string) $this->db->lasterror();
            $this->log('OrderImportFailure::execute - SQL error (table missing before migration?): ' . $this->error, LOG_WARNING);
            return false;
        }
        return true;
    }

    /**
     * @return string Date SQL courante
     */
    private function nowSql(): string
    {
        $now = function_exists('dol_now') ? dol_now() : time();
        return method_exists($this->db, 'idate') ? (string) $this->db->idate($now) : date('Y-m-d H:i:s', $now);
    }
}
