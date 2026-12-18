<?php
/**
 * @file        class/expeditionrepairledger.class.php
 * @brief       Registre persistant et état par entité de la réparation automatique des expéditions de kits faussées (2.6.12)
 *
 * Table `llx_doli2shop_expedition_repairs` (une ligne par entité, commande et fulfillment) et constantes de l'entité :
 *  - DOLI2SHOP_KIT_REPAIR_STATE : pending (armée par la migration 2.6.11_2.6.12) -> running -> done | halted ;
 *  - DOLI2SHOP_KIT_REPAIR_PROGRESS : avancement du balayage de détection par groupe de commandes (boutique, ou « all » en mode sans boutique),
 *    en JSON (curseur de commande et drapeau « balayé » par groupe).
 * États d'une ligne : detected -> to_recreate (écrit DANS la transaction de suppression) -> recreated -> verified ; review, skipped, failed.
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.13
 * @since       2.6.12
 * @link        https://doli2shop.ptitetete.org
 */

if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}

require_once dirname(__FILE__) . '/LoggerTrait.php';

class ExpeditionRepairLedger
{
    use LoggerTrait;

    const STATE_CONST = 'DOLI2SHOP_KIT_REPAIR_STATE';
    /** Boutiques dont des commandes candidates n'ont pas été balayées (JSON, liste de libellés) : écrite en fin de passage, lue par l'écran de santé. */
    const WAITING_CONST = 'DOLI2SHOP_KIT_REPAIR_WAITING';
    /** Avancement du balayage de détection : UNE constante JSON par entité `{"<groupe>": {"cursor": <commande>, "swept": <0|1>}}` (aucun suffixe de boutique). */
    const PROGRESS_CONST = 'DOLI2SHOP_KIT_REPAIR_PROGRESS';
    /** Clé réservée de l'avancement : échecs de lecture Shopify par commande `{"<commande>": <nombre>}` (jamais un identifiant de groupe). */
    const READ_ERRORS_KEY = '_read_errors';
    /** Clé réservée de l'avancement : date (timestamp) de la dernière lecture Shopify réussie de l'entité (preuve que l'API répond). */
    const LAST_READ_OK_KEY = '_last_read_ok';
    /** Clé de l'avancement : par commande, date du PREMIER « introuvable » constaté (réponse définitive de Shopify à confirmer par un second constat espacé). */
    const NOT_FOUND_KEY = '_not_found';
    /** Échecs d'armement de la réparation (JSON `{"n":<échecs>,"next":<timestamp du prochain essai>,"reason":"..."}`) : disjoncteur + écran de santé. */
    const ARMING_CONST = 'DOLI2SHOP_KIT_REPAIR_ARMING';
    /** 2.6.13 : révision de l'analyse (entier) déjà appliquée à l'entité ; une valeur inférieure à KitExpeditionRepair::ANALYSIS_REVISION relance le balayage. */
    const ANALYSIS_REV_CONST = 'DOLI2SHOP_KIT_REPAIR_ANALYSIS_REV';

    const ENTITY_PENDING = 'pending';
    const ENTITY_RUNNING = 'running';
    const ENTITY_DONE = 'done';
    const ENTITY_HALTED = 'halted';

    const ROW_DETECTED = 'detected';
    const ROW_TO_RECREATE = 'to_recreate';
    const ROW_RECREATED = 'recreated';
    const ROW_VERIFIED = 'verified';
    const ROW_REVIEW = 'review';
    const ROW_FAILED = 'failed';
    const ROW_SKIPPED = 'skipped';
    /** 2.6.13 : expédition recréée en BROUILLON parce que le stock manque (refus du cœur prouvé par calcul) : attente, reprise seule, jamais `failed` ni `halted`. */
    const ROW_WAITING_STOCK = 'waiting_stock';
    /** 2.6.13 : début de la raison d'une ligne en attente de stock (lisible par la machine) ; suivi des références en manque. */
    const WAITING_STOCK_REASON_PREFIX = 'waiting for stock: ';
    /**
     * 2.6.13 (R1) : début de la raison d'une ligne `review` ou `skipped` dont le brouillon d'expédition recréé NE DOIT PAS être validé (lignes modifiées
     * pendant l'attente, commande annulée ou repassée en brouillon). La Phase 2 du rattrapage laisse ce brouillon tel quel (exclusion SQL sur ce début de
     * raison, `ShopifyFulfillmentCatchupCron::kitRepairShipmentsExclusionSql()`).
     */
    const DRAFT_REVIEW_REASON_PREFIX = 'draft not validated: ';

    /** @var object Connexion Dolibarr */
    private $db;

    /** @var int Entité */
    private $entity;

    /**
     * @param object $db     Connexion Dolibarr
     * @param int    $entity Entité
     */
    public function __construct($db, $entity)
    {
        $this->db = $db;
        $this->entity = ((int) $entity) > 0 ? (int) $entity : 1;
    }

    // ------------------------------------------------------------------ état de l'entité

    /**
     * @param  string $name Constante
     * @return string|null Valeur ; null si absente ou illisible
     */
    private function readConst($name)
    {
        $resql = $this->db->query("SELECT value FROM " . MAIN_DB_PREFIX . "const WHERE name = '" . $this->db->escape($name) . "' AND entity = " . $this->entity);
        if (!$resql) {
            return null;
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return $obj ? (string) $obj->value : null;
    }

    /**
     * @param  string $name  Constante
     * @param  string $value Valeur
     * @return bool
     */
    private function writeConst($name, $value)
    {
        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "const (name, value, type, visible, note, entity) VALUES ('" . $this->db->escape($name) . "', '" . $this->db->escape($value)
            . "', 'chaine', 0, 'Doli2Shop 2.6.12 : reparation des expeditions de kits faussees', " . $this->entity . ") ON DUPLICATE KEY UPDATE value = VALUES(value)";
        $ok = (bool) $this->db->query($sql);
        if (!$ok) {
            $this->log("ExpeditionRepairLedger::writeConst - cannot write " . $name . " : " . $this->db->lasterror(), LOG_ERR);
        }
        return $ok;
    }

    /**
     * @return string|null État de l'entité (pending, running, done, halted) ; null si la migration n'a pas armé la réparation
     */
    public function getEntityState()
    {
        return $this->readConst(self::STATE_CONST);
    }

    /**
     * @param  string $state ENTITY_*
     * @return bool
     */
    public function setEntityState($state)
    {
        return $this->writeConst(self::STATE_CONST, $state);
    }

    /**
     * @param  string[] $labels Boutiques non traitées (vide : aucune)
     * @return bool
     */
    public function setWaitingStores(array $labels)
    {
        return $this->writeConst(self::WAITING_CONST, json_encode(array_values($labels)));
    }

    /**
     * @return array<string,array{cursor:int,swept:int}> Avancement par groupe
     */
    private function readProgress()
    {
        $raw = $this->readConst(self::PROGRESS_CONST);
        if ($raw === null) {
            return array(); // constante absente (ou illisible : les écritures passent par readProgressForWrite() qui refuse ce cas)
        }
        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) ? $decoded : array();
    }

    /**
     * Avancement relu AVANT d'être réécrit : une lecture en ÉCHEC ne doit jamais devenir un avancement vide qui remettrait à zéro les curseurs
     * et les drapeaux « balayé » de tous les groupes (la constante est réécrite en entier).
     *
     * @return array<string,mixed>|null null : lecture impossible (rien ne doit être écrit)
     */
    private function readProgressForWrite()
    {
        $resql = $this->db->query("SELECT value FROM " . MAIN_DB_PREFIX . "const WHERE name = '" . $this->db->escape(self::PROGRESS_CONST) . "' AND entity = " . $this->entity);
        if (!$resql) {
            $this->log("ExpeditionRepairLedger::readProgressForWrite - progress unreadable, nothing written : " . $this->db->lasterror(), LOG_ERR);
            return null;
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        if (!$obj) {
            return array();
        }
        $decoded = json_decode((string) $obj->value, true);
        return is_array($decoded) ? $decoded : array();
    }

    /**
     * @param  string $group Groupe de commandes (boutique, `all`)
     * @return int Dernière commande analysée du groupe
     */
    public function getCursor($group)
    {
        $progress = $this->readProgress();
        return isset($progress[$group]['cursor']) ? (int) $progress[$group]['cursor'] : 0;
    }

    /**
     * @param  string $group Groupe
     * @param  int    $value Commande
     * @return bool
     */
    public function setCursor($group, $value)
    {
        $progress = $this->readProgressForWrite();
        if ($progress === null) {
            return false;
        }
        $progress[$group] = array('cursor' => (int) $value, 'swept' => isset($progress[$group]['swept']) ? (int) $progress[$group]['swept'] : 0);
        return $this->writeConst(self::PROGRESS_CONST, json_encode($progress));
    }

    /**
     * @param  string $group Groupe
     * @return bool Le balayage de détection du groupe est terminé
     */
    public function isSwept($group)
    {
        $progress = $this->readProgress();
        return !empty($progress[$group]['swept']);
    }

    /**
     * @param  string $group Groupe
     * @return bool
     */
    public function markSwept($group)
    {
        $progress = $this->readProgressForWrite();
        if ($progress === null) {
            return false;
        }
        $progress[$group] = array('cursor' => isset($progress[$group]['cursor']) ? (int) $progress[$group]['cursor'] : 0, 'swept' => 1);
        return $this->writeConst(self::PROGRESS_CONST, json_encode($progress));
    }

    /**
     * @return int|null Révision de l'analyse enregistrée pour l'entité (null : jamais enregistrée)
     */
    public function getAnalysisRevision()
    {
        $value = $this->readConst(self::ANALYSIS_REV_CONST);
        return $value === null ? null : (int) $value;
    }

    /**
     * @param  int $revision Révision
     * @return bool
     */
    public function setAnalysisRevision($revision)
    {
        return $this->writeConst(self::ANALYSIS_REV_CONST, (string) (int) $revision);
    }

    /**
     * 2.6.13 : remet à zéro les curseurs et les drapeaux « balayé » de TOUS les groupes (une analyse corrigée se rejoue). Jamais les clés réservées
     * (échecs de lecture, dernière lecture réussie, « introuvable »), jamais les lignes du registre.
     *
     * @return bool
     */
    public function resetSweep()
    {
        $progress = $this->readProgressForWrite();
        if ($progress === null) {
            return false;
        }
        foreach (array_keys($progress) as $group) {
            if ($group === self::READ_ERRORS_KEY || $group === self::LAST_READ_OK_KEY || $group === self::NOT_FOUND_KEY) {
                continue;
            }
            $progress[$group] = array('cursor' => 0, 'swept' => 0);
        }
        return $this->writeConst(self::PROGRESS_CONST, json_encode($progress));
    }

    /**
     * @return bool Au moins un groupe de commandes est entièrement balayé
     */
    public function anySwept()
    {
        foreach ($this->readProgress() as $group => $entry) {
            if ($group !== self::READ_ERRORS_KEY && $group !== self::LAST_READ_OK_KEY && $group !== self::NOT_FOUND_KEY && is_array($entry) && !empty($entry['swept'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Compte une lecture Shopify en échec sur une commande (balayage, réparation ou recréation) et date le premier et le dernier échec :
     * les seuils se mesurent en DURÉE, jamais en nombre de passages.
     *
     * Deux dates : `since` (début des échecs ININTERROMPUS de la commande, remis à zéro par `clearReadErrors()` à la première lecture réussie :
     * c'est lui que mesure le signal « bloquée » des expéditions déjà supprimées) et `rsince` (début de la série d'échecs qui PROUVE que l'échec
     * est propre à la commande : seuls comptent les échecs constatés pendant que l'API de LA BOUTIQUE répondait). Un échec constaté pendant une
     * panne (`$apiUp` faux) ne prouve rien : le prochain échec fait repartir `rsince` de maintenant, de sorte qu'une longue panne suivie d'UN
     * échec isolé ne classe jamais une commande « à examiner ».
     *
     * @param  int      $orderId Commande
     * @param  int|null $now     Horloge (timestamp ; tests)
     * @param  bool     $apiUp   L'API de la boutique de la commande répondait au moment de cet échec (lecture réussie dans le passage, ou depuis le dernier échec)
     * @return int Nombre d'échecs consécutifs de cette commande (0 si l'écriture est impossible : rien n'est compté)
     */
    public function bumpReadError($orderId, $now = null, $apiUp = true)
    {
        $now = $now !== null ? (int) $now : time();
        $progress = $this->readProgressForWrite();
        if ($progress === null) {
            return 0;
        }
        $errors = isset($progress[self::READ_ERRORS_KEY]) && is_array($progress[self::READ_ERRORS_KEY]) ? $progress[self::READ_ERRORS_KEY] : array();
        $key = (string) (int) $orderId;
        $previous = isset($errors[$key]) && is_array($errors[$key]) ? $errors[$key] : null;
        $entry = $previous !== null ? $previous : array('n' => (isset($errors[$key]) ? (int) $errors[$key] : 0), 'since' => $now, 'last' => $now);
        $entry['n'] = (int) $entry['n'] + 1;
        $entry['since'] = isset($entry['since']) ? (int) $entry['since'] : $now;
        // série de preuve : repart de maintenant si c'est le premier échec, ou si l'échec PRÉCÉDENT a été constaté pendant une panne (API muette)
        $previousUp = $previous !== null && isset($previous['up']) ? (int) $previous['up'] : 0;
        $entry['rsince'] = ($previous === null || !isset($previous['rsince']) || $previousUp !== 1) ? $now : (int) $previous['rsince'];
        $entry['up'] = $apiUp ? 1 : 0;
        $entry['last'] = $now;
        $errors[$key] = $entry;
        $progress[self::READ_ERRORS_KEY] = $errors;
        return $this->writeConst(self::PROGRESS_CONST, json_encode($progress)) ? (int) $entry['n'] : 0;
    }

    /**
     * @param  int $orderId Commande
     * @return array{n:int,since:int,last:int,rsince:int,up:int}|null Échecs de lecture de la commande ; null si aucun
     */
    public function getReadErrorInfo($orderId)
    {
        $progress = $this->readProgress();
        $key = (string) (int) $orderId;
        if (!isset($progress[self::READ_ERRORS_KEY][$key])) {
            return null;
        }
        return self::normalizeReadError($progress[self::READ_ERRORS_KEY][$key]);
    }

    /**
     * @param  mixed $entry Entrée brute de l'avancement
     * @return array{n:int,since:int,last:int,rsince:int,up:int}
     */
    private static function normalizeReadError($entry)
    {
        if (!is_array($entry)) {
            return array('n' => (int) $entry, 'since' => 0, 'last' => 0, 'rsince' => 0, 'up' => 0);
        }
        $since = (int) ($entry['since'] ?? 0);
        return array('n' => (int) ($entry['n'] ?? 0), 'since' => $since, 'last' => (int) ($entry['last'] ?? 0),
            'rsince' => (int) ($entry['rsince'] ?? $since), 'up' => (int) ($entry['up'] ?? 0));
    }

    /**
     * Commandes dont les lectures Shopify échouent depuis au moins `$minFailures` fois (« garées » : le balayage les a dépassées, elles sont
     * relues à part et espacées).
     *
     * @param  int $minFailures Nombre minimal d'échecs
     * @return array<int,array{n:int,since:int,last:int,rsince:int,up:int}> Par commande
     */
    public function ordersWithReadErrorCount($minFailures)
    {
        $progress = $this->readProgress();
        $orders = array();
        foreach ((isset($progress[self::READ_ERRORS_KEY]) && is_array($progress[self::READ_ERRORS_KEY]) ? $progress[self::READ_ERRORS_KEY] : array()) as $orderId => $entry) {
            $info = self::normalizeReadError($entry);
            if ($info['n'] >= (int) $minFailures) {
                $orders[(int) $orderId] = $info;
            }
        }
        return $orders;
    }

    /** @return int Commandes qui ont des échecs de lecture en cours */
    public function countReadErrors()
    {
        $progress = $this->readProgress();
        return isset($progress[self::READ_ERRORS_KEY]) && is_array($progress[self::READ_ERRORS_KEY]) ? count($progress[self::READ_ERRORS_KEY]) : 0;
    }

    /**
     * Date du premier « introuvable » constaté pour la commande (0 : aucun). L'abandon d'une recréation exige DEUX constats espacés : un jeton
     * d'une autre boutique ou une réponse dégradée ne doit pas suffire.
     *
     * @param  int $orderId Commande
     * @return int Timestamp, 0 si aucun
     */
    public function getNotFoundSince($orderId)
    {
        $progress = $this->readProgress();
        return isset($progress[self::NOT_FOUND_KEY][(string) (int) $orderId]) ? (int) $progress[self::NOT_FOUND_KEY][(string) (int) $orderId] : 0;
    }

    /**
     * Enregistre le premier « introuvable » (sans écraser un constat plus ancien).
     *
     * @param  int      $orderId Commande
     * @param  int|null $now     Horloge (timestamp ; tests)
     * @return bool
     */
    public function noteNotFound($orderId, $now = null)
    {
        $progress = $this->readProgressForWrite();
        if ($progress === null) {
            return false;
        }
        $key = (string) (int) $orderId;
        if (isset($progress[self::NOT_FOUND_KEY][$key])) {
            return true;
        }
        $progress[self::NOT_FOUND_KEY][$key] = $now !== null ? (int) $now : time();
        return $this->writeConst(self::PROGRESS_CONST, json_encode($progress));
    }

    /**
     * @param  int $orderId Commande
     * @return bool
     */
    public function clearNotFound($orderId)
    {
        $progress = $this->readProgressForWrite();
        if ($progress === null || !isset($progress[self::NOT_FOUND_KEY][(string) (int) $orderId])) {
            return $progress !== null;
        }
        unset($progress[self::NOT_FOUND_KEY][(string) (int) $orderId]);
        return $this->writeConst(self::PROGRESS_CONST, json_encode($progress));
    }

    /**
     * @param  int $orderId Commande
     * @return bool
     */
    public function clearReadErrors($orderId)
    {
        $progress = $this->readProgressForWrite();
        if ($progress === null || !isset($progress[self::READ_ERRORS_KEY][(string) (int) $orderId])) {
            return $progress !== null;
        }
        unset($progress[self::READ_ERRORS_KEY][(string) (int) $orderId]);
        return $this->writeConst(self::PROGRESS_CONST, json_encode($progress));
    }

    /**
     * @param  int $orderId Commande
     * @return int Échecs de lecture déjà comptés
     */
    public function getReadErrors($orderId)
    {
        $info = $this->getReadErrorInfo($orderId);
        return $info !== null ? $info['n'] : 0;
    }

    /**
     * @param  int $threshold Timestamp : seuls les échecs commencés AVANT sont rendus
     * @return int[] Commandes dont les lectures échouent sans interruption depuis avant `$threshold`
     */
    public function ordersWithReadErrorsSince($threshold)
    {
        $progress = $this->readProgress();
        $orders = array();
        foreach ((isset($progress[self::READ_ERRORS_KEY]) && is_array($progress[self::READ_ERRORS_KEY]) ? $progress[self::READ_ERRORS_KEY] : array()) as $orderId => $entry) {
            if (is_array($entry) && isset($entry['since']) && (int) $entry['since'] <= (int) $threshold) {
                $orders[] = (int) $orderId;
            }
        }
        return $orders;
    }

    /**
     * Date de la dernière lecture Shopify réussie D'UNE BOUTIQUE (preuve que l'API de CETTE boutique répond : une boutique au jeton révoqué n'est
     * pas « saine » parce qu'une autre répond). 0 : chemin historique sans boutique.
     *
     * @param  int      $storeId Boutique
     * @param  int|null $now     Horloge (timestamp ; tests)
     * @return bool
     */
    public function noteReadOk($storeId = 0, $now = null)
    {
        $progress = $this->readProgressForWrite();
        if ($progress === null) {
            return false;
        }
        $proofs = isset($progress[self::LAST_READ_OK_KEY]) && is_array($progress[self::LAST_READ_OK_KEY]) ? $progress[self::LAST_READ_OK_KEY] : array();
        $proofs[(string) max(0, (int) $storeId)] = $now !== null ? (int) $now : time();
        $progress[self::LAST_READ_OK_KEY] = $proofs;
        return $this->writeConst(self::PROGRESS_CONST, json_encode($progress));
    }

    /**
     * @param  int $storeId Boutique (0 : chemin historique sans boutique)
     * @return int Timestamp de la dernière lecture Shopify réussie de CETTE boutique (0 : aucune)
     */
    public function getLastReadOk($storeId = 0)
    {
        $progress = $this->readProgress();
        if (!isset($progress[self::LAST_READ_OK_KEY])) {
            return 0;
        }
        $proofs = $progress[self::LAST_READ_OK_KEY];
        if (!is_array($proofs)) {
            return (int) $proofs; // forme d'avant (une date pour toute l'entité) : valable pour toute boutique
        }
        return isset($proofs[(string) max(0, (int) $storeId)]) ? (int) $proofs[(string) max(0, (int) $storeId)] : 0;
    }

    // ------------------------------------------------------------------ échecs d'armement (disjoncteur)

    /**
     * @return array{n:int,next:int,reason:string}|null Échecs d'armement en cours ; null si aucun
     */
    public function getArmingFailure()
    {
        $raw = $this->readConst(self::ARMING_CONST);
        $decoded = $raw !== null ? json_decode($raw, true) : null;
        if (!is_array($decoded) || empty($decoded['n'])) {
            return null;
        }
        return array('n' => (int) $decoded['n'], 'next' => (int) ($decoded['next'] ?? 0), 'reason' => (string) ($decoded['reason'] ?? ''));
    }

    /**
     * @param  int    $count  Nombre d'échecs
     * @param  int    $next   Timestamp du prochain essai
     * @param  string $reason Motif
     * @return bool
     */
    public function setArmingFailure($count, $next, $reason)
    {
        return $this->writeConst(self::ARMING_CONST, json_encode(array('n' => (int) $count, 'next' => (int) $next, 'reason' => self::truncateChars((string) $reason, 200))));
    }

    /**
     * @return bool
     */
    public function clearArmingFailure()
    {
        return (bool) $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "const WHERE name = '" . $this->db->escape(self::ARMING_CONST) . "' AND entity = " . $this->entity);
    }

    /**
     * @return bool|null La constante d'état existe pour l'entité (null : lecture impossible)
     */
    public function stateExists()
    {
        $resql = $this->db->query("SELECT 1 AS one FROM " . MAIN_DB_PREFIX . "const WHERE name = '" . $this->db->escape(self::STATE_CONST) . "' AND entity = " . $this->entity);
        if (!$resql) {
            return null;
        }
        $exists = $this->db->fetch_object($resql) ? true : false;
        $this->db->free($resql);
        return $exists;
    }

    /**
     * @return bool La table du registre existe
     */
    public function tableExists()
    {
        $resql = $this->db->query("SHOW TABLES LIKE '" . $this->db->escape(MAIN_DB_PREFIX . 'doli2shop_expedition_repairs') . "'");
        if (!$resql) {
            return false;
        }
        $exists = $this->db->num_rows($resql) > 0;
        $this->db->free($resql);
        return $exists;
    }

    // ------------------------------------------------------------------ lignes du registre

    /**
     * @param  int    $orderId       Commande
     * @param  string $fulfillmentId Fulfillment
     * @return array<string,mixed>|null Ligne du registre
     */
    public function findRow($orderId, $fulfillmentId)
    {
        $rows = $this->readRows("SELECT * FROM " . MAIN_DB_PREFIX . "doli2shop_expedition_repairs WHERE entity = " . $this->entity
            . " AND fk_commande = " . ((int) $orderId) . " AND fulfillment_id = '" . $this->db->escape($fulfillmentId) . "'");
        return !empty($rows) ? $rows[0] : null;
    }

    /**
     * @param  string[]  $states  États recherchés
     * @param  int|null  $orderId Commande (null : toutes)
     * @return array<int,array<string,mixed>> Lignes, par expédition d'origine puis rowid
     */
    public function rowsByState(array $states, $orderId = null)
    {
        $in = array();
        foreach ($states as $state) {
            $in[] = "'" . $this->db->escape($state) . "'";
        }
        if (empty($in)) {
            return array();
        }
        return $this->readRows("SELECT * FROM " . MAIN_DB_PREFIX . "doli2shop_expedition_repairs WHERE entity = " . $this->entity
            . " AND state IN (" . implode(',', $in) . ")" . ($orderId !== null ? " AND fk_commande = " . ((int) $orderId) : "")
            . " ORDER BY fk_commande ASC, old_expedition_id ASC, rowid ASC");
    }

    /**
     * @return array<string,int> Nombre de lignes par état
     */
    public function countByState()
    {
        $counts = array();
        foreach ($this->readRows("SELECT state, COUNT(*) AS nb FROM " . MAIN_DB_PREFIX . "doli2shop_expedition_repairs WHERE entity = " . $this->entity . " GROUP BY state") as $row) {
            $counts[$row['state']] = (int) $row['nb'];
        }
        return $counts;
    }

    /**
     * @param  string[] $states États
     * @return int Nombre de COMMANDES distinctes dans ces états
     */
    public function countOrdersInStates(array $states)
    {
        $in = array();
        foreach ($states as $state) {
            $in[] = "'" . $this->db->escape($state) . "'";
        }
        $rows = $this->readRows("SELECT COUNT(DISTINCT fk_commande) AS nb FROM " . MAIN_DB_PREFIX . "doli2shop_expedition_repairs WHERE entity = " . $this->entity
            . " AND state IN (" . implode(',', $in) . ")");
        return !empty($rows) ? (int) $rows[0]['nb'] : 0;
    }

    /**
     * Écrit (insère ou met à jour) la ligne d'un couple (commande, fulfillment). Clé unique (entity, fk_commande, fulfillment_id).
     *
     * @param  int                 $orderId       Commande
     * @param  string              $fulfillmentId Fulfillment
     * @param  array<string,mixed> $fields        Colonnes à écrire (state, old_expedition_id, old_expedition_ref, old_status, old_snapshot, new_expedition_id, reason, attempts, fk_store)
     * @return bool
     */
    public function upsertRow($orderId, $fulfillmentId, array $fields)
    {
        $allowed = array('fk_store' => 'int', 'old_expedition_id' => 'int', 'old_expedition_ref' => 'str', 'old_status' => 'int', 'old_snapshot' => 'str',
            'state' => 'str', 'attempts' => 'int', 'new_expedition_id' => 'int', 'reason' => 'str');
        $now = $this->db->idate(time());
        $columns = array('entity', 'fk_commande', 'fulfillment_id', 'date_creation', 'date_update');
        $values = array($this->entity, (int) $orderId, "'" . $this->db->escape($fulfillmentId) . "'", "'" . $this->db->escape($now) . "'", "'" . $this->db->escape($now) . "'");
        $updates = array("date_update = VALUES(date_update)");
        foreach ($fields as $column => $value) {
            if (!isset($allowed[$column])) {
                continue;
            }
            $columns[] = $column;
            if ($value === null || ($allowed[$column] === 'int' && $column === 'fk_store' && (int) $value <= 0)) {
                $values[] = 'NULL';
            } elseif ($allowed[$column] === 'int') {
                $values[] = (int) $value;
            } else {
                $values[] = "'" . $this->db->escape(self::truncateChars((string) $value, $column === 'old_snapshot' ? 1000000 : 255)) . "'";
            }
            // §14 : ON DUPLICATE KEY UPDATE n'écrase jamais un fk_store > 0 (0 = chemin historique, stocké NULL)
            $updates[] = $column === 'fk_store'
                ? "fk_store = IF(VALUES(fk_store) > 0, VALUES(fk_store), fk_store)"
                : $column . " = VALUES(" . $column . ")";
        }
        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "doli2shop_expedition_repairs (" . implode(', ', $columns) . ") VALUES (" . implode(', ', $values)
            . ") ON DUPLICATE KEY UPDATE " . implode(', ', $updates);
        $ok = (bool) $this->db->query($sql);
        if (!$ok) {
            $this->log("ExpeditionRepairLedger::upsertRow - SQL error: " . $this->db->lasterror(), LOG_ERR);
        }
        return $ok;
    }

    /**
     * Coupe en CARACTÈRES (jamais en octets : un motif accentué coupé au milieu d'un caractère ferait échouer l'INSERT en mode strict).
     *
     * @param  string $text   Texte
     * @param  int    $length Nombre de caractères conservés
     * @return string
     */
    public static function truncateChars($text, $length)
    {
        return function_exists('mb_substr') ? mb_substr($text, 0, (int) $length, 'UTF-8') : dol_substr($text, 0, (int) $length, 'UTF-8');
    }

    /**
     * @param  string $sql Requête de lecture
     * @return array<int,array<string,mixed>>
     */
    private function readRows($sql)
    {
        $rows = array();
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("ExpeditionRepairLedger::readRows - SQL error: " . $this->db->lasterror(), LOG_ERR);
            return $rows;
        }
        while ($obj = $this->db->fetch_object($resql)) {
            $rows[] = (array) $obj;
        }
        $this->db->free($resql);
        return $rows;
    }
}
