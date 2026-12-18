<?php
/**
 * @file        class/expeditionadoption.class.php
 * @brief       Reprise (adoption) d'une expédition créée à la main dans Dolibarr par le fulfillment Shopify correspondant
 *
 * Story expedition-manuelle-reprise-par-fulfillment (hotfix 2.6.5, Lots A et B). Classe de SERVICE de
 * ShopifyOrderManager::createExpeditionFromFulfillment() : fonctions PURES (marqueur `fulfillment_id=` délimité,
 * notes, repliement et plafonnement des quantités, appariement exact), SQL en LECTURE SEULE (expéditions liées à la
 * commande, quantités par ligne, fragment « revendiquée » de la Phase 1 du CRON) et relecture de `fk_user_valid`.
 *
 * Aucun appel de cœur autre que la lecture : jamais d'INSERT/UPDATE/DELETE sur `llx_expedition` ni `llx_expeditiondet`
 * (l'écriture de l'en-tête passe par `Expedition::update()` du cœur, dans le gestionnaire de commandes).
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.11
 * @since       2.6.5
 * @link        https://doli2shop.ptitetete.org
 */

// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}

require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';

class ExpeditionAdoption
{
    use LoggerTrait;

    /** Préfixe de la note privée d'une expédition créée par le module (existe depuis la 2.2.0). */
    const NOTE_PREFIX_CREATED = '[Doli2Shop] Auto-created';

    /** Début de la ligne de marqueur écrite à l'adoption. */
    const NOTE_PREFIX_ADOPTED = '[Doli2Shop] Adopted manual shipment for Shopify fulfillment';

    /** Marqueur de quarantaine d'un brouillon jugé incohérent (2.6.11) : jamais validé ni adopté par le module. */
    const NOTE_MARKER_INCONSISTENT = '[Doli2Shop] INCOHERENT - ne pas valider';

    /** Marqueur d'appartenance à un fulfillment (suivi de l'identifiant). */
    const MARKER = 'fulfillment_id=';

    /** Tolérance de comparaison des quantités (réels). */
    const QTY_EPSILON = 1e-6;

    /** @var object Connexion Dolibarr */
    private $db;

    /** @var int Entité courante */
    private $entity;

    /** @var string|null Colonne de `llx_expeditiondet` qui désigne la ligne de commande (cache) */
    private $lineColumn = null;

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
     * Marqueur d'un fulfillment dans une note (définition M3, UNIQUE : seul juge du marqueur, le `LIKE` SQL n'est qu'un
     * pré-filtre qui sur-sélectionne). Délimiteur : tout caractère hors `[0-9A-Za-z_-]` ou la fin de chaîne.
     *
     * @param  mixed  $note Note privée
     * @param  mixed  $fulfillmentId   Identifiant du fulfillment
     * @return bool
     */
    public static function noteHasFulfillmentMarker($note, $fulfillmentId)
    {
        $fulfillmentId = is_scalar($fulfillmentId) ? (string) $fulfillmentId : '';
        if ($fulfillmentId === '' || !is_scalar($note) || (string) $note === '') {
            return false;
        }
        return preg_match('/' . self::MARKER . preg_quote($fulfillmentId, '/') . '(?![0-9A-Za-z_-])/', (string) $note) === 1;
    }

    /**
     * Expédition « revendiquée » : porte un marqueur `fulfillment_id=` (n'importe lequel) OU commence par le préfixe du
     * module. Jamais adoptable.
     *
     * @param  mixed $note Note privée
     * @return bool
     */
    public static function noteIsClaimed($note)
    {
        if (!is_scalar($note)) {
            return false;
        }
        $note = (string) $note;
        return strpos($note, self::MARKER) !== false || strpos($note, self::NOTE_PREFIX_CREATED) === 0;
    }

    /**
     * La note porte-t-elle la ligne de marqueur d'une adoption ?
     *
     * @param  mixed $note Note privée
     * @return bool
     */
    public static function noteIsAdopted($note)
    {
        return is_scalar($note) && strpos((string) $note, self::NOTE_PREFIX_ADOPTED) !== false;
    }

    /**
     * Note privée d'une expédition adoptée : (1) texte existant INCHANGÉ, (2) saut de ligne + ligne de marqueur
     * (transporteur entre parenthèses seulement s'il est non vide), (3) ancien suivi remplacé. Jamais de seconde ligne de
     * marqueur si le marqueur de CE fulfillment est déjà là.
     *
     * @param  string $existing         Note existante
     * @param  string $fulfillmentId               Identifiant du fulfillment
     * @param  string $company          Transporteur (déjà neutralisé)
     * @param  string $replacedTracking Ancien suivi non vide remplacé (déjà neutralisé, 50 caractères) ou ''
     * @return string
     */
    public static function buildAdoptionPrivateNote($existing, $fulfillmentId, $company, $replacedTracking)
    {
        $existing = (string) $existing;
        if (self::noteHasFulfillmentMarker($existing, $fulfillmentId)) {
            return $existing;
        }
        $note = $existing;
        $company = self::neutralizeCompanyForNote($company);
        $markerLine = self::NOTE_PREFIX_ADOPTED . ' ' . self::MARKER . $fulfillmentId . ($company !== '' ? ' (' . $company . ')' : '');
        $note .= ($note !== '' ? "\n" : '') . $markerLine;
        if ((string) $replacedTracking !== '') {
            $note .= "\n(manual tracking replaced: " . $replacedTracking . ')';
        }
        return $note;
    }

    /**
     * Ligne de suivi de la note publique (lue par le bon de livraison) : `<transporteur> - <numéro>` ; le numéro seul ou
     * le transporteur seul si l'autre manque ; '' si ni l'un ni l'autre. Neutre en langue (aucune clé de traduction).
     *
     * @param  string $company Transporteur
     * @param  string $number  Numéro de suivi
     * @return string
     */
    public static function buildPublicTrackingLine($company, $number)
    {
        $company = trim((string) $company);
        $number = trim((string) $number);
        if ($company !== '' && $number !== '') {
            return $company . ' - ' . $number;
        }
        return $company !== '' ? $company : $number;
    }

    /**
     * Fusion de la ligne de suivi dans la note publique : texte existant CONSERVÉ ; aucune ligne si la nouvelle est vide ;
     * jamais de doublon (comparaison EXACTE d'une ligne entière) ; l'ancienne ligne exacte est REMPLACÉE si présente,
     * sinon la nouvelle est ajoutée.
     *
     * @param  string $existing Note publique existante
     * @param  string $oldLine  Ancienne ligne de suivi (exacte) ou ''
     * @param  string $newLine  Nouvelle ligne de suivi ou ''
     * @return string
     */
    public static function mergePublicTrackingNote($existing, $oldLine, $newLine)
    {
        $existing = (string) $existing;
        $newLine = (string) $newLine;
        $oldLine = (string) $oldLine;
        if ($newLine === '') {
            return $existing;
        }
        $lines = $existing === '' ? array() : explode("\n", str_replace("\r\n", "\n", $existing));
        if (in_array($newLine, $lines, true)) {
            return $existing;
        }
        if ($oldLine !== '' && $oldLine !== $newLine) {
            $position = array_search($oldLine, $lines, true);
            if ($position !== false) {
                $lines[$position] = $newLine;
                return implode("\n", $lines);
            }
        }
        $lines[] = $newLine;
        return implode("\n", $lines);
    }

    /**
     * Neutralise le caractère `=` d'un transporteur écrit dans une NOTE : un transporteur saisi chez Shopify qui contiendrait
     * `fulfillment_id=<n>` ferait passer l'expédition pour « revendiquée » par un autre fulfillment.
     *
     * @param  mixed $company Transporteur
     * @return string
     */
    public static function neutralizeCompanyForNote($company)
    {
        return str_replace('=', ':', is_scalar($company) ? (string) $company : '');
    }

    /**
     * Ligne de la note publique qui porte l'ANCIEN numéro de suivi : la ligne égale au numéro, ou terminée par ` - <numéro>`
     * (format `<transporteur> - <numéro>` : un changement de transporteur ne change pas le préfixe cherché). '' si absente.
     *
     * @param  string $existing  Note publique
     * @param  string $oldNumber Ancien numéro de suivi (non vide)
     * @return string La ligne entière trouvée ou ''
     */
    public static function findTrackingLineByNumber($existing, $oldNumber)
    {
        $oldNumber = trim((string) $oldNumber);
        if ($oldNumber === '' || (string) $existing === '') {
            return '';
        }
        foreach (explode("\n", str_replace("\r\n", "\n", (string) $existing)) as $line) {
            if ($line === $oldNumber) {
                return $line;
            }
            $suffix = ' - ' . $oldNumber;
            if (strlen($line) > strlen($suffix) && substr($line, -strlen($suffix)) === $suffix) {
                return $line;
            }
        }
        return '';
    }

    /**
     * Identifiants des expéditions liées qui portent un marqueur `fulfillment_id=` (n'importe lequel).
     *
     * @param  array $linked Retour de findLinkedExpeditions()
     * @return int[]
     */
    public static function markedExpeditionIds(array $linked)
    {
        $ids = array();
        foreach ($linked as $row) {
            if (isset($row['note_private']) && strpos((string) $row['note_private'], self::MARKER) !== false) {
                $ids[] = (int) $row['id'];
            }
        }
        sort($ids);
        return $ids;
    }

    /**
     * Replie des lignes (objets ou tableaux portant `origin_line_id`/`line_id` et `qty`) en quantité par ligne de commande.
     *
     * @param  array $lines Lignes
     * @return array<int,float> Quantité par rowid de ligne de commande (> 0 seulement)
     */
    public static function foldLineQuantities(array $lines)
    {
        $folded = array();
        foreach ($lines as $line) {
            $data = is_object($line) ? get_object_vars($line) : (array) $line;
            $lineId = isset($data['origin_line_id']) ? (int) $data['origin_line_id'] : (isset($data['line_id']) ? (int) $data['line_id'] : 0);
            $qty = isset($data['qty']) ? (float) $data['qty'] : 0.0;
            if ($lineId <= 0 || $qty <= self::QTY_EPSILON) {
                continue;
            }
            $folded[$lineId] = (isset($folded[$lineId]) ? $folded[$lineId] : 0.0) + $qty;
        }
        return $folded;
    }

    /**
     * Plafonne chaque quantité visée au reste à expédier de sa ligne : `min(cible, max(0, reste))`. Une ligne absente de
     * `$remaining` (service, ligne libre : hors lignes physiques) est ÉCARTÉE ; les lignes à 0 sont supprimées.
     *
     * @param  array<int,float> $targets   Quantité visée par ligne de commande
     * @param  array<int,float> $remaining Reste à expédier par ligne de commande (lignes physiques seulement)
     * @return array<int,float>
     */
    public static function capToRemaining(array $targets, array $remaining)
    {
        $capped = array();
        foreach ($targets as $lineId => $qty) {
            if (!array_key_exists($lineId, $remaining)) {
                continue;
            }
            $take = min((float) $qty, max(0.0, (float) $remaining[$lineId]));
            if ($take > self::QTY_EPSILON) {
                $capped[(int) $lineId] = $take;
            }
        }
        return $capped;
    }

    /**
     * Appariement EXACT : l'expédition candidate est appariée ssi, pour toute ligne, `|E(l) - T(l)| < 1e-6` et `T` n'est
     * pas vide. Plusieurs candidates exactes : la plus ancienne (rowid croissant). Rien d'autre (ni contenance, ni
     * approximation).
     *
     * @param  array<int,float>              $targets    T(l)
     * @param  array<int,array<int,float>>   $candidates Quantité par ligne, par id d'expédition candidate
     * @return int|null Id de l'expédition appariée ou null
     */
    public static function matchExactly(array $targets, array $candidates)
    {
        $nonEmpty = false;
        foreach ($targets as $qty) {
            if ((float) $qty > self::QTY_EPSILON) {
                $nonEmpty = true;
                break;
            }
        }
        if (!$nonEmpty) {
            return null;
        }
        $ids = array_map('intval', array_keys($candidates));
        sort($ids);
        foreach ($ids as $expeditionId) {
            $quantities = isset($candidates[$expeditionId]) ? $candidates[$expeditionId] : array();
            $lineIds = array_unique(array_merge(array_keys($targets), array_keys($quantities)));
            $same = true;
            foreach ($lineIds as $lineId) {
                $target = isset($targets[$lineId]) ? (float) $targets[$lineId] : 0.0;
                $actual = isset($quantities[$lineId]) ? (float) $quantities[$lineId] : 0.0;
                if (abs($actual - $target) >= self::QTY_EPSILON) {
                    $same = false;
                    break;
                }
            }
            if ($same) {
                return $expeditionId;
            }
        }
        return null;
    }

    // =========================================================================
    // Lecture (SQL en lecture seule)
    // =========================================================================

    /**
     * Relit `fk_user_valid` (que `Expedition::fetch()` ne charge pas, alors que `Expedition::update()` des cœurs 18, 23 et
     * 24 le réécrit depuis l'objet) et le repose sur l'objet : à appeler AVANT tout `update()` d'expédition. SELECT en
     * lecture seule, filtré par entité. Lecture en échec : l'objet est laissé tel quel (retour false).
     *
     * @param  object $db         Connexion
     * @param  object $expedition Expédition relue par fetch()
     * @param  int    $entity     Entité courante
     * @return bool
     */
    public static function restoreValidationAuthor($db, $expedition, $entity)
    {
        $expeditionId = isset($expedition->id) ? (int) $expedition->id : 0;
        if ($expeditionId <= 0) {
            return false;
        }
        $sql = "SELECT fk_user_valid FROM " . MAIN_DB_PREFIX . "expedition"
            . " WHERE rowid = " . $expeditionId . " AND entity = " . ((int) $entity);
        $resql = $db->query($sql);
        if (!$resql) {
            return false;
        }
        $obj = $db->fetch_object($resql);
        $db->free($resql);
        if (!$obj) {
            return false;
        }
        $expedition->fk_user_valid = (isset($obj->fk_user_valid) && $obj->fk_user_valid !== null && (int) $obj->fk_user_valid > 0)
            ? (int) $obj->fk_user_valid : null;
        return true;
    }

    /**
     * Colonne de `llx_expeditiondet` qui désigne la ligne de commande : `fk_origin_line` (Dolibarr 18), `fk_elementdet`
     * (23, 24). Détectée par `information_schema`, jamais supposée (copie locale de
     * ShopifyRefundService::detectExpeditionLineColumn() : la factoriser est une story de suivi).
     *
     * @return string|null '' si aucune des deux n'existe ; null si la lecture échoue
     */
    public function detectLineColumn()
    {
        if ($this->lineColumn !== null) {
            return $this->lineColumn;
        }
        $sql = "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
            . " AND TABLE_NAME = '" . $this->db->escape(MAIN_DB_PREFIX . 'expeditiondet') . "'"
            . " AND COLUMN_NAME IN ('fk_elementdet', 'fk_origin_line')";
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("ExpeditionAdoption::detectLineColumn - SQL error: " . $this->db->lasterror(), LOG_WARNING);
            return null;
        }
        $found = array();
        $num = (int) $this->db->num_rows($resql);
        for ($i = 0; $i < $num; $i++) {
            $obj = $this->db->fetch_object($resql);
            if (!$obj) {
                break;
            }
            if (isset($obj->COLUMN_NAME)) {
                $found[(string) $obj->COLUMN_NAME] = true;
            }
        }
        $this->db->free($resql);
        $this->lineColumn = isset($found['fk_elementdet']) ? 'fk_elementdet' : (isset($found['fk_origin_line']) ? 'fk_origin_line' : '');
        return $this->lineColumn;
    }

    /**
     * Expéditions NON annulées liées à la commande (`element_element`, entité courante), avec leur statut, leur note privée
     * et l'indicateur « porte une ligne d'une AUTRE commande » (expédition groupée). Ordre : rowid croissant.
     *
     * Lecture en échec (ou colonne des lignes illisible) : null (« aucune candidate », jamais d'adoption sur lecture douteuse).
     *
     * @param  int $orderId Commande
     * @return array<int,array{id:int,status:int,note_private:string,foreign:bool}>|null
     */
    public function findLinkedExpeditions($orderId)
    {
        $column = $this->detectLineColumn();
        if ($column === null || $column === '') {
            $this->log("ExpeditionAdoption::findLinkedExpeditions - colonne des lignes d'expédition illisible, aucune candidate", LOG_WARNING);
            return null;
        }
        $orderId = (int) $orderId;
        $sql = "SELECT e.rowid, e.fk_statut, e.note_private,"
            . " (SELECT COUNT(*) FROM " . MAIN_DB_PREFIX . "expeditiondet fed"
            . "   LEFT JOIN " . MAIN_DB_PREFIX . "commandedet fcd ON fcd.rowid = fed." . $column
            . "   WHERE fed.fk_expedition = e.rowid AND fed." . $column . " > 0"
            . "   AND (fcd.rowid IS NULL OR fcd.fk_commande <> " . $orderId . ")) AS foreign_lines"
            . " FROM " . MAIN_DB_PREFIX . "expedition e"
            . " INNER JOIN " . MAIN_DB_PREFIX . "element_element ee ON ee.fk_target = e.rowid AND ee.targettype = 'shipping'"
            . " WHERE ee.sourcetype = 'commande' AND ee.fk_source = " . $orderId
            . " AND e.entity = " . $this->entity
            . " AND e.fk_statut >= 0"
            . " ORDER BY e.rowid ASC";
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("ExpeditionAdoption::findLinkedExpeditions - SQL error: " . $this->db->lasterror(), LOG_WARNING);
            return null;
        }
        $rows = array();
        $seen = array();
        $num = (int) $this->db->num_rows($resql);
        for ($i = 0; $i < $num; $i++) {
            $obj = $this->db->fetch_object($resql);
            if (!$obj) {
                break;
            }
            if (!isset($obj->rowid)) {
                continue;
            }
            $expeditionId = (int) $obj->rowid;
            if (isset($seen[$expeditionId])) {
                continue; // une expédition liée deux fois à la même commande
            }
            $seen[$expeditionId] = true;
            $rows[] = array(
                'id' => $expeditionId,
                'status' => isset($obj->fk_statut) ? (int) $obj->fk_statut : -1,
                'note_private' => isset($obj->note_private) ? (string) $obj->note_private : '',
                'foreign' => isset($obj->foreign_lines) ? ((int) $obj->foreign_lines) > 0 : true,
            );
        }
        $this->db->free($resql);
        return $rows;
    }

    /**
     * Expéditions ADOPTABLES parmi les expéditions liées : statut 0, 1 ou 2 (jamais -1 ni 3), non revendiquée, sans ligne
     * d'une autre commande.
     *
     * @param  array $linked Retour de findLinkedExpeditions()
     * @return int[] Ids, rowid croissant
     */
    public static function filterAdoptable(array $linked)
    {
        $ids = array();
        foreach ($linked as $row) {
            // 2.6.11 : un brouillon mis en quarantaine (marqueur INCOHERENT) n'est jamais adoptable, donc jamais validé par ce chemin
            if (in_array((int) $row['status'], array(0, 1, 2), true) && !self::noteIsClaimed($row['note_private']) && empty($row['foreign'])
                && strpos((string) $row['note_private'], self::NOTE_MARKER_INCONSISTENT) === false) {
                $ids[] = (int) $row['id'];
            }
        }
        sort($ids);
        return $ids;
    }

    /**
     * Quantité par ligne de commande de chaque expédition (somme de ses lignes `expeditiondet`, TOUS ENTREPÔTS confondus ;
     * les sous-lignes de kit des cœurs 23/24, de clé 0, sont ignorées car hors des lignes demandées) et nombre de lignes
     * sans entrepôt.
     *
     * @param  int[] $expeditionIds Expéditions
     * @param  int[] $orderLineIds  Lignes de commande physiques
     * @return array{quantities:array<int,array<int,float>>,withoutWarehouse:array<int,int>}|null null si la lecture échoue
     */
    public function loadExpeditionLineQuantities(array $expeditionIds, array $orderLineIds)
    {
        $result = array('quantities' => array(), 'withoutWarehouse' => array());
        $cleanExpeditionIds = array();
        foreach ($expeditionIds as $candidateId) {
            if ((int) $candidateId > 0) {
                $cleanExpeditionIds[] = (int) $candidateId;
            }
        }
        $cleanLineIds = array();
        foreach ($orderLineIds as $candidateId) {
            if ((int) $candidateId > 0) {
                $cleanLineIds[] = (int) $candidateId;
            }
        }
        $expeditionIds = $cleanExpeditionIds;
        $orderLineIds = $cleanLineIds;
        if (empty($expeditionIds) || empty($orderLineIds)) {
            return $result;
        }
        $column = $this->detectLineColumn();
        if ($column === null || $column === '') {
            return null;
        }
        $sql = "SELECT ed.fk_expedition, ed." . $column . " AS fk_line, SUM(ed.qty) AS qty,"
            . " SUM(CASE WHEN ed.fk_entrepot IS NULL OR ed.fk_entrepot <= 0 THEN 1 ELSE 0 END) AS without_warehouse"
            . " FROM " . MAIN_DB_PREFIX . "expeditiondet ed"
            . " WHERE ed.fk_expedition IN (" . implode(',', $expeditionIds) . ")"
            . " AND ed." . $column . " IN (" . implode(',', $orderLineIds) . ")"
            . " GROUP BY ed.fk_expedition, ed." . $column;
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("ExpeditionAdoption::loadExpeditionLineQuantities - SQL error: " . $this->db->lasterror(), LOG_WARNING);
            return null;
        }
        $num = (int) $this->db->num_rows($resql);
        for ($i = 0; $i < $num; $i++) {
            $obj = $this->db->fetch_object($resql);
            if (!$obj) {
                break;
            }
            if (!isset($obj->fk_expedition, $obj->fk_line)) {
                continue;
            }
            $expeditionId = (int) $obj->fk_expedition;
            $result['quantities'][$expeditionId][(int) $obj->fk_line] = (float) $obj->qty;
            $result['withoutWarehouse'][$expeditionId] = (isset($result['withoutWarehouse'][$expeditionId]) ? $result['withoutWarehouse'][$expeditionId] : 0)
                + (isset($obj->without_warehouse) ? (int) $obj->without_warehouse : 0);
        }
        $this->db->free($resql);
        return $result;
    }

    /**
     * Fragment SQL « expédition revendiquée » (note privée portant `fulfillment_id=` OU commençant par le préfixe du module),
     * partagé avec la Phase 1 du CRON. Jokers échappés par doli2shopEscapeForLike() PUIS $db->escape(), jamais l'inverse.
     *
     * @param  object $db    Connexion
     * @param  string $alias Alias de la table `expedition`
     * @return string Condition entre parenthèses
     */
    public static function claimedExpeditionSqlCondition($db, $alias)
    {
        $alias = preg_replace('/[^A-Za-z0-9_]/', '', (string) $alias);
        $marker = $db->escape(doli2shopEscapeForLike($db, self::MARKER));
        $prefix = $db->escape(doli2shopEscapeForLike($db, self::NOTE_PREFIX_CREATED));
        return "(" . $alias . ".note_private LIKE '%" . $marker . "%' OR " . $alias . ".note_private LIKE '" . $prefix . "%')";
    }
}
