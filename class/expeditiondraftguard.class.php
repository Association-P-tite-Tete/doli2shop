<?php
/**
 * @file        class/expeditiondraftguard.class.php
 * @brief       Garde de COHÉRENCE des lignes d'une expédition créée par le module (relecture après create(), Phase 2 du CRON de rattrapage)
 *
 * Story expedition-fulfillment-lignes-attribuees-au-mauvais-produit (HIGH, hotfix 2.6.11, corrections de la review R1). Rassemble, pour les deux
 * appelants (ShopifyOrderManager::createExpeditionFromFulfillment() et ShopifyFulfillmentCatchupCron::closeUnclosedExpeditions()) :
 *  - la relecture des quantités écrites par le cœur, par ligne de commande ;
 *  - la comparaison au plan (relecture après create()) et le contrôle d'invariants sans plan (brouillon déjà en base, Phase 2) ;
 *  - la MISE EN QUARANTAINE d'un brouillon que le module n'a pas pu supprimer (marqueur seul, suivi et note conservés) : ni validé ni adopté par le module ;
 *  - le marqueur persistant « refus » par commande et fulfillment (constante du module, sans migration) qui arrête la boucle création / suppression.
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.14
 * @since       2.6.11
 * @link        https://doli2shop.ptitetete.org
 */

// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}

require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/expeditionadoption.class.php';
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';

class ExpeditionDraftGuard
{
    use LoggerTrait;

    /** Marqueur ajouté à la note privée d'un brouillon jugé incohérent : la Phase 2 du CRON ne le valide jamais. */
    const NOTE_MARKER_INCONSISTENT = ExpeditionAdoption::NOTE_MARKER_INCONSISTENT;

    /** Préfixe de la constante du module qui mémorise un refus (par commande et fulfillment). */
    const REFUSAL_CONST_PREFIX = 'DOLI2SHOP_EXPEDITION_REFUSED_';

    /** @var object Connexion Dolibarr */
    private $db;

    /** @var int Entité courante */
    private $entity;

    /**
     * @param object $db     Connexion Dolibarr
     * @param int    $entity Entité courante
     */
    public function __construct($db, $entity)
    {
        $this->db = $db;
        $this->entity = (int) $entity;
    }

    // =========================================================================
    // Fonctions PURES
    // =========================================================================

    /**
     * La ligne sera-t-elle écrite par le cœur ? Règle EXACTE de `Expedition::create()` (18, 23, 24) : `empty(product_type)` OU
     * `STOCK_SUPPORTS_SERVICES` OU `SHIPMENT_SUPPORTS_SERVICES` (cette dernière n'existe que depuis 23 : sans effet sous 18, qui ne la lit pas).
     *
     * @param  object $line      Ligne d'expédition construite par le module
     * @param  bool   $stockSupportsServices    `STOCK_SUPPORTS_SERVICES` actif
     * @param  bool   $shipmentSupportsServices `SHIPMENT_SUPPORTS_SERVICES` actif
     * @return bool
     */
    public static function coreWritesLine($line, $stockSupportsServices, $shipmentSupportsServices)
    {
        $productType = is_object($line) && isset($line->product_type) ? $line->product_type : 0;
        return empty($productType) || $stockSupportsServices || $shipmentSupportsServices;
    }

    /**
     * Comparaison des lignes relues au plan (relecture après create()).
     *
     * @param  array<int,float>      $planned Plan : quantité par ligne de commande
     * @param  array<int,float>|null $written Lignes relues ; null = relecture impossible (REFUS : on ne valide pas ce qu'on ne peut pas vérifier)
     * @return string '' si identiques ; sinon description de l'écart
     */
    public static function describeDivergence(array $planned, $written)
    {
        if ($written === null) {
            return 'the lines written by the core could not be read back';
        }
        $differences = array();
        foreach ($planned as $orderLineId => $qty) {
            $got = isset($written[$orderLineId]) ? $written[$orderLineId] : 0.0;
            if (abs($got - (float) $qty) > ExpeditionAdoption::QTY_EPSILON) {
                $differences[] = 'order line #' . $orderLineId . ' planned ' . $qty . ' written ' . $got;
            }
        }
        foreach ($written as $orderLineId => $qty) {
            if (!isset($planned[$orderLineId])) {
                $differences[] = 'order line #' . $orderLineId . ' not planned, written ' . $qty;
            }
        }
        return implode('; ', $differences);
    }

    /**
     * Invariants d'un brouillon SANS plan (Phase 2) : il porte au moins une ligne rattachée à une ligne de la commande, chaque quantité
     * tient dans la quantité commandée, et le cumul des autres expéditions non annulées + celle-ci ne dépasse pas la quantité commandée.
     * Signature du défaut d'avant 2.6.11 : toutes les quantités reportées sur UNE ligne (quantité > commandé), autres lignes absentes.
     *
     * @param  array<int,float>|null $written       Quantités du brouillon par ligne de commande ; null = lecture impossible
     * @param  array<int,float>      $ordered       Quantité commandée par ligne de commande
     * @param  array<int,float>      $shippedElsewhere Quantité des AUTRES expéditions non annulées par ligne de commande
     * @return string '' si cohérent
     */
    public static function describeInvariantViolations($written, array $ordered, array $shippedElsewhere)
    {
        if ($written === null) {
            return 'the lines of the draft could not be read';
        }
        if (empty($written)) {
            return 'no line attached to an order line';
        }
        $problems = array();
        foreach ($written as $orderLineId => $qty) {
            if (!isset($ordered[$orderLineId])) {
                $problems[] = 'order line #' . $orderLineId . ' is not a line of the order';
                continue;
            }
            if ($qty > $ordered[$orderLineId] + ExpeditionAdoption::QTY_EPSILON) {
                $problems[] = 'order line #' . $orderLineId . ' shipped ' . $qty . ' for ' . $ordered[$orderLineId] . ' ordered';
                continue;
            }
            $elsewhere = isset($shippedElsewhere[$orderLineId]) ? $shippedElsewhere[$orderLineId] : 0.0;
            if ($qty + $elsewhere > $ordered[$orderLineId] + ExpeditionAdoption::QTY_EPSILON) {
                $problems[] = 'order line #' . $orderLineId . ' total shipped ' . ($qty + $elsewhere) . ' for ' . $ordered[$orderLineId] . ' ordered';
            }
        }
        return implode('; ', $problems);
    }

    /**
     * La note porte-t-elle le marqueur de quarantaine ?
     *
     * @param  mixed $note Note privée
     * @return bool
     */
    public static function noteIsQuarantined($note)
    {
        return is_scalar($note) && strpos((string) $note, self::NOTE_MARKER_INCONSISTENT) !== false;
    }

    /**
     * Fragment SQL « brouillon NON mis en quarantaine » (note absente ou sans le marqueur), pour la Phase 2.
     *
     * @param  object $db    Connexion
     * @param  string $alias Alias de la table `expedition`
     * @return string Condition entre parenthèses
     */
    public static function notQuarantinedSqlCondition($db, $alias)
    {
        $alias = preg_replace('/[^A-Za-z0-9_]/', '', (string) $alias);
        $marker = $db->escape(doli2shopEscapeForLike($db, self::NOTE_MARKER_INCONSISTENT));
        return "(" . $alias . ".note_private IS NULL OR " . $alias . ".note_private NOT LIKE '%" . $marker . "%')";
    }

    /**
     * Nom de la constante qui mémorise un refus pour (commande, fulfillment). Sans identifiant de fulfillment : empreinte du suivi
     * (le module ne mémorise de toute façon aucun refus sans identifiant de fulfillment).
     *
     * @param  int    $orderId        Commande
     * @param  string $fulfillmentId  Identifiant du fulfillment ('' si illisible)
     * @param  string $trackingNumber Suivi
     * @return string
     */
    public static function refusalConstName($orderId, $fulfillmentId, $trackingNumber)
    {
        $key = preg_replace('/[^A-Za-z0-9_]/', '_', substr((string) $fulfillmentId, 0, 60));
        if ($key === '' || $key === null) {
            $key = 'T' . substr(md5((string) $trackingNumber), 0, 16);
        }
        return self::REFUSAL_CONST_PREFIX . ((int) $orderId) . '_' . $key;
    }

    // =========================================================================
    // SQL
    // =========================================================================

    /**
     * Quantités d'une expédition par ligne de commande (`expeditiondet`, lignes rattachées à une ligne de commande : les lignes des
     * composants d'un kit n'en portent pas).
     *
     * @param  int $expeditionId Expédition
     * @return array<int,float>|null null si la lecture échoue
     */
    public function readLineQuantities($expeditionId)
    {
        $adoption = new ExpeditionAdoption($this->db, $this->entity);
        $column = $adoption->detectLineColumn();
        if (empty($column)) {
            return null;
        }
        $sql = "SELECT " . $column . " AS order_line_id, SUM(qty) AS shipped_qty FROM " . MAIN_DB_PREFIX . "expeditiondet"
            . " WHERE fk_expedition = " . ((int) $expeditionId) . " AND " . $column . " > 0 GROUP BY " . $column;
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("ExpeditionDraftGuard::readLineQuantities - Cannot read the lines of expedition " . ((int) $expeditionId) . " : " . $this->db->lasterror(), LOG_ERR);
            return null;
        }
        $written = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $written[(int) $obj->order_line_id] = (float) $obj->shipped_qty;
        }
        $this->db->free($resql);
        return $written;
    }

    /**
     * Contrôle d'un brouillon déjà en base (Phase 2 du CRON, chemin d'adoption), SANS plan : {@see describeInvariantViolations()}.
     * Le cumul « expédié ailleurs » ignore les brouillons en quarantaine. Le contrôle des composants orphelins de kit ne s'applique
     * qu'aux brouillons créés par le module (note commençant par `[Doli2Shop] Auto-created`) : jamais à un brouillon manuel ou adopté.
     *
     * @param  int $expeditionId Brouillon
     * @param  int $orderId      Commande liée
     * @return string '' si cohérent ; sinon description (une lecture impossible est AUSSI un refus)
     */
    public function describeDraftInconsistency($expeditionId, $orderId)
    {
        $expeditionId = (int) $expeditionId;
        $orderId = (int) $orderId;
        $written = $this->readLineQuantities($expeditionId);
        $ordered = array();
        $resql = $this->db->query("SELECT rowid, qty FROM " . MAIN_DB_PREFIX . "commandedet WHERE fk_commande = " . $orderId);
        if (!$resql) {
            return 'the lines of the order could not be read';
        }
        while ($obj = $this->db->fetch_object($resql)) {
            $ordered[(int) $obj->rowid] = (float) $obj->qty;
        }
        $this->db->free($resql);

        $elsewhere = array();
        $adoption = new ExpeditionAdoption($this->db, $this->entity);
        $column = $adoption->detectLineColumn();
        if (!empty($column)) {
            $sql = "SELECT ed." . $column . " AS order_line_id, SUM(ed.qty) AS shipped_qty FROM " . MAIN_DB_PREFIX . "expeditiondet ed"
                . " INNER JOIN " . MAIN_DB_PREFIX . "expedition e ON e.rowid = ed.fk_expedition"
                . " INNER JOIN " . MAIN_DB_PREFIX . "element_element ee ON ee.fk_target = e.rowid AND ee.targettype = 'shipping'"
                . " WHERE ee.sourcetype = 'commande' AND ee.fk_source = " . $orderId
                . " AND e.entity = " . $this->entity . " AND e.rowid <> " . $expeditionId . " AND e.fk_statut >= 0 AND e.fk_statut <> 9"
                . " AND " . self::notQuarantinedSqlCondition($this->db, 'e')
                . " AND ed." . $column . " > 0 GROUP BY ed." . $column;
            $resql = $this->db->query($sql);
            if (!$resql) {
                return 'the other shipments of the order could not be read';
            }
            while ($obj = $this->db->fetch_object($resql)) {
                $elsewhere[(int) $obj->order_line_id] = (float) $obj->shipped_qty;
            }
            $this->db->free($resql);
        }
        $problem = self::describeInvariantViolations($written, $ordered, $elsewhere);
        $orphans = $this->isCreatedByModule($expeditionId) ? $this->countOrphanKitComponentLines($expeditionId) : 0;
        if ($orphans > 0) {
            // Signature du défaut d'avant 2.6.11 sur les cœurs 23/24 : les lignes de composants d'un kit sont rattachées à la ligne d'UN AUTRE produit
            $problem = ($problem !== '' ? $problem . '; ' : '') . $orphans . ' kit component line(s) attached to a line that is not their kit';
        }
        return $problem;
    }

    /**
     * Le brouillon a-t-il été créé par le module (note privée commençant par `[Doli2Shop] Auto-created`) ?
     *
     * @param  int $expeditionId Expédition
     * @return bool false si la lecture échoue
     */
    private function isCreatedByModule($expeditionId)
    {
        $resql = $this->db->query("SELECT note_private FROM " . MAIN_DB_PREFIX . "expedition WHERE rowid = " . ((int) $expeditionId) . " AND entity = " . $this->entity);
        if (!$resql) {
            return false;
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return $obj && strpos((string) $obj->note_private, ExpeditionAdoption::NOTE_PREFIX_CREATED) === 0;
    }

    /**
     * Nombre de lignes de composants (`fk_parent` > 0) dont le produit n'est composant (`product_association`) d'AUCUN produit de la
     * chaîne de leurs lignes parentes (kit imbriqué : le cœur chaîne les composants, le brouillon est correct). Cœurs 23/24 seulement (colonnes `fk_parent` et `fk_product` de `expeditiondet`) ; 0 si elles n'existent pas
     * (cœur 18, qui ne regroupe pas les lignes) ou si la lecture échoue (les autres contrôles restent actifs).
     *
     * @param  int $expeditionId Brouillon
     * @return int
     */
    private function countOrphanKitComponentLines($expeditionId)
    {
        $resql = $this->db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
            . " AND TABLE_NAME = '" . $this->db->escape(MAIN_DB_PREFIX . 'expeditiondet') . "' AND COLUMN_NAME IN ('fk_parent', 'fk_product')");
        if (!$resql) {
            return 0;
        }
        $found = 0;
        while ($obj = $this->db->fetch_object($resql)) {
            $found++;
        }
        $this->db->free($resql);
        if ($found < 2) {
            return 0;
        }
        // Chaque ligne de composant doit être un composant (`product_association`) d'UN DES ANCÊTRES de sa chaîne `fk_parent`, pas seulement de son
        // parent direct : pour un kit IMBRIQUÉ, le cœur 23/24 chaîne les composants (le 2e composant du kit est rattaché à la dernière ligne
        // écrite, pas au kit), et ce brouillon est CORRECT. Le défaut d'avant 2.6.11 rattache les composants d'un kit à la ligne d'un AUTRE produit
        // dont ils ne descendent d'aucun ancêtre : toujours signalé.
        $resql = $this->db->query("SELECT rowid, fk_product, fk_parent FROM " . MAIN_DB_PREFIX . "expeditiondet WHERE fk_expedition = " . ((int) $expeditionId));
        if (!$resql) {
            return 0;
        }
        $lines = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $lines[(int) $obj->rowid] = array('product' => (int) $obj->fk_product, 'parent' => (int) $obj->fk_parent);
        }
        $this->db->free($resql);
        $childProducts = array();
        foreach ($lines as $line) {
            if ($line['parent'] > 0 && $line['product'] > 0) {
                $childProducts[$line['product']] = true;
            }
        }
        if (empty($childProducts)) {
            return 0;
        }
        $resql = $this->db->query("SELECT fk_product_pere, fk_product_fils FROM " . MAIN_DB_PREFIX . "product_association WHERE fk_product_fils IN (" . implode(',', array_keys($childProducts)) . ")");
        if (!$resql) {
            return 0;
        }
        $fathersOf = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $fathersOf[(int) $obj->fk_product_fils][(int) $obj->fk_product_pere] = true;
        }
        $this->db->free($resql);
        $orphans = 0;
        foreach ($lines as $line) {
            if ($line['parent'] <= 0) {
                continue;
            }
            $descends = false;
            $cursor = $line['parent'];
            for ($depth = 0; $depth < 20 && $cursor > 0 && isset($lines[$cursor]); $depth++) {
                if (isset($fathersOf[$line['product']][$lines[$cursor]['product']])) {
                    $descends = true;
                    break;
                }
                $cursor = $lines[$cursor]['parent'];
            }
            if (!$descends) {
                $orphans++;
            }
        }
        return $orphans;
    }

    /**
     * Met un BROUILLON en quarantaine : ajoute le marqueur à la note privée (lu par la Phase 2 et par l'adoption). Rien d'autre n'est
     * modifié ni effacé (suivi, note). Brouillon de l'entité courante seulement.
     *
     * @param  int $expeditionId Brouillon
     * @return bool true si la mise à jour a touché le brouillon
     */
    public function quarantineDraft($expeditionId)
    {
        $expeditionId = (int) $expeditionId;
        if ($expeditionId <= 0) {
            return false;
        }
        $sql = "UPDATE " . MAIN_DB_PREFIX . "expedition SET note_private = CONCAT(COALESCE(note_private, ''), '" . $this->db->escape("\n" . self::NOTE_MARKER_INCONSISTENT) . "')"
            . " WHERE rowid = " . $expeditionId . " AND fk_statut = 0 AND entity = " . $this->entity;
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("ExpeditionDraftGuard::quarantineDraft - SQL error: " . $this->db->lasterror(), LOG_ERR);
            return false;
        }
        return (int) $this->db->affected_rows($resql) > 0;
    }

    /**
     * Un refus est-il déjà mémorisé pour cette constante ?
     *
     * @param  string $constName Nom ({@see refusalConstName()})
     * @return bool
     */
    public function hasRefusal($constName)
    {
        $resql = $this->db->query("SELECT value FROM " . MAIN_DB_PREFIX . "const WHERE name = '" . $this->db->escape($constName) . "' AND entity = " . $this->entity);
        if (!$resql) {
            $this->log("ExpeditionDraftGuard::hasRefusal - Cannot read the refusal marker " . $constName . " : " . $this->db->lasterror(), LOG_WARNING);
            return false;
        }
        $found = $this->db->num_rows($resql) > 0;
        $this->db->free($resql);
        return $found;
    }

    /**
     * Mémorise un refus (constante du module, sans migration).
     *
     * @param  string $constName Nom ({@see refusalConstName()})
     * @param  string $reason    Motif (court)
     * @return bool
     */
    public function recordRefusal($constName, $reason)
    {
        if (!function_exists('dolibarr_set_const')) {
            @include_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
        }
        if (!function_exists('dolibarr_set_const')) {
            $this->log("ExpeditionDraftGuard::recordRefusal - dolibarr_set_const unavailable, refusal " . $constName . " not recorded", LOG_ERR);
            return false;
        }
        $recorded = dolibarr_set_const($this->db, $constName, substr(date('Y-m-d H:i') . ' ' . $reason, 0, 250), 'chaine', 0, 'Doli2Shop : expedition refusee, plus de nouvel essai automatique', $this->entity) > 0;
        if (!$recorded) {
            $this->log("ExpeditionDraftGuard::recordRefusal - Cannot record the refusal " . $constName . " : " . $this->db->lasterror(), LOG_ERR);
        }
        return $recorded;
    }

    /**
     * Retire le refus mémorisé de CE couple (commande, fulfillment) : réparation des expéditions de kits faussées (2.6.12), qui doit pouvoir
     * recréer l'expédition d'un fulfillment dont un brouillon d'avant 2.6.11 avait été refusé. Ne touche JAMAIS le refus d'un autre couple ;
     * l'absence de refus n'est pas une erreur (un brouillon d'avant 2.6.11 marqué par la Phase 2 n'a pas de refus mémorisé).
     *
     * @param  string $constName Nom ({@see refusalConstName()})
     * @return bool   true si la constante n'existe plus (supprimée ou déjà absente), false si la suppression a échoué
     * @since  2.6.12
     */
    public function clearRefusal($constName)
    {
        if (strpos((string) $constName, self::REFUSAL_CONST_PREFIX) !== 0) {
            return false; // jamais une autre constante que celles des refus
        }
        $sql = "DELETE FROM " . MAIN_DB_PREFIX . "const WHERE name = '" . $this->db->escape($constName) . "' AND entity = " . $this->entity;
        if (!$this->db->query($sql)) {
            $this->log("ExpeditionDraftGuard::clearRefusal - Cannot delete the refusal marker " . $constName . " : " . $this->db->lasterror(), LOG_ERR);
            return false;
        }
        return true;
    }
}
