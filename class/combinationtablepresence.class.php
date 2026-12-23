<?php
/**
 * @file        class/combinationtablepresence.class.php
 * @brief       Présence de la table des combinaisons du cœur (déclinaisons) et lecture « ce produit est-il une déclinaison ? », partagées
 *              par ImportProducts (garde G0) et OffSaleProductsService (outil « produits hors vente »)
 *
 * @package     ShopifyIntegration
 * @subpackage  Classes
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.15
 * @since       2.6.7 (portée de 2.7.0 : même classe, même contrat, pour que la fusion 2.6.7 vers 2.7.0 soit triviale)
 * @link        https://doli2shop.ptitetete.org
 */

// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}
require_once dirname(__FILE__) . '/modulelogfile.class.php';

/**
 * Class CombinationTablePresence
 *
 * Story offsale-candidat-enfant-lie-sans-fk-product-parent (2.7.0, D3) : extrait d'ImportProducts (story enfant-lie-synchronise-seul-productset-sur-produit-parent)
 * pour que l'outil « produits hors vente » partage la MÊME mémoire de présence et la MÊME lecture de combinaison.
 *
 * Contrat de présence (inchangé) : la table `product_attribute_combination` est absente quand le module Variantes du cœur n'a jamais été activé ;
 * aucun produit n'est alors une déclinaison (jamais d'erreur SQL, jamais de LOG_ERR). La présence est lue dans information_schema (schéma
 * courant) UNE fois par couple (nom de base, préfixe de tables), résultat mémorisé (présente comme absente). Clé par couple (Validate V-M3) :
 * en production c'est une lecture par processus ; en test, deux bases jetables successives (MySQL puis MariaDB) ne se contaminent pas.
 * information_schema illisible : `false` (« présente », repli fail-closed pour les appelants) ; l'échec est mémorisé UNE minute (V-L6, la sonde n'est pas
 * refaite à chaque appel), jamais comme « absente ».
 *
 * Statique, sans état d'instance ; journal : syslog Dolibarr + journal dédié du module (le LOG_INFO « table absente » est conservé, V-L1).
 */
class CombinationTablePresence
{
    /**
     * Critère UNIQUE « ce produit est une déclinaison » (une combinaison existe, de parent > 0), gabarit SQL : `{alias}` = alias de la table des combinaisons,
     * `{child}` = expression SQL du produit testé. Constante (et non appel de fonction) pour que la requête de sélection de l'outil hors vente la lise sans
     * ajouter un site d'appel au recensement `AdminAjaxCsrfPresenceGuardTest` ; linkedChildCondition() en est le rendu pour les autres appelants.
     */
    const LINKED_CHILD_SQL = '{alias}.fk_product_child = {child} AND {alias}.fk_product_parent > 0';

    /** Durée (secondes) pendant laquelle une sonde illisible n'est pas refaite */
    const UNREADABLE_MEMO_SECONDS = 60;

    /** @var array<string,bool> Présence mémorisée par couple (base, préfixe) : true = ABSENTE, false = présente */
    private static $absentByKey = array();

    /** @var array<string,int> Horodatage de la dernière sonde illisible, par couple (base, préfixe) */
    private static $unreadableAtByKey = array();

    /**
     * Efface TOUTE la mémoire (tests uniquement : elle vit autant que le processus PHP). À appeler dans setUp/tearDown de tout test qui
     * change le schéma ou construit OffSaleProductsService / ImportProducts.
     *
     * @return void
     */
    public static function resetCache()
    {
        self::$absentByKey = array();
        self::$unreadableAtByKey = array();
    }

    /**
     * La table des combinaisons du cœur est-elle ABSENTE ? Ne lève jamais, aucune LOG_ERR.
     *
     * @param object $db Connexion Dolibarr
     * @return bool true = absente ; false = présente OU illisible (repli « présente »)
     */
    public static function isAbsent($db)
    {
        $key = self::cacheKey($db);
        if (array_key_exists($key, self::$absentByKey)) {
            return self::$absentByKey[$key];
        }
        if (isset(self::$unreadableAtByKey[$key]) && (time() - self::$unreadableAtByKey[$key]) < self::UNREADABLE_MEMO_SECONDS) {
            return false;
        }
        $sql = "SELECT COUNT(*) AS nb_tables FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
            . $db->escape(MAIN_DB_PREFIX . 'product_attribute_combination') . "'";
        $row = null;
        $readable = false;
        try {
            $result = $db->query($sql);
            if (!$result) {
                self::log("présence de la table des combinaisons illisible : " . $db->lasterror(), LOG_DEBUG, 'isAbsent');
            } else {
                $row = $db->fetch_object($result);
                $db->free($result);
                $readable = ($row && isset($row->nb_tables));
            }
        } catch (\Throwable $e) {
            self::log("présence de la table des combinaisons illisible : " . $e->getMessage(), LOG_DEBUG, 'isAbsent');
        }
        if (!$readable) {
            // Sonde information_schema illisible (droits restreints, base distante) : repli SHOW TABLES avant de conclure. Si le repli répond « absente »,
            // la table l'est réellement (mémorisée comme telle, sinon une déclinaison inexistante resterait traitée comme possible à vie) ; s'il échoue
            // aussi, repli fail-closed « présente », échec mémorisé une minute.
            $fallbackAbsent = self::probeAbsenceWithShowTables($db);
            if ($fallbackAbsent === null) {
                self::$unreadableAtByKey[$key] = time();
                return false;
            }
            unset(self::$unreadableAtByKey[$key]);
            self::$absentByKey[$key] = $fallbackAbsent;
            if ($fallbackAbsent) {
                self::log("table des combinaisons absente (module Variantes jamais activé ; repli SHOW TABLES) : aucun produit n'est une déclinaison", LOG_INFO, 'isAbsent');
            }
            return $fallbackAbsent;
        }
        unset(self::$unreadableAtByKey[$key]);
        self::$absentByKey[$key] = ((int) $row->nb_tables === 0);
        if (self::$absentByKey[$key]) {
            self::log("table des combinaisons absente (module Variantes jamais activé) : aucun produit n'est une déclinaison", LOG_INFO, 'isAbsent');
        }
        return self::$absentByKey[$key];
    }

    /**
     * Repli de la sonde de présence : `SHOW TABLES LIKE '<prefix>product_attribute_combination'` (motif LIKE échappé : `_` et `%` littéraux).
     *
     * @param object $db Connexion Dolibarr
     * @return bool|null true = absente ; false = présente ; null = repli en échec aussi
     */
    private static function probeAbsenceWithShowTables($db)
    {
        $likeEscaped = str_replace(array('\\', '_', '%'), array('\\\\', '\\_', '\\%'), MAIN_DB_PREFIX . 'product_attribute_combination');
        $sql = "SHOW TABLES LIKE '" . $db->escape($likeEscaped) . "'";
        try {
            $result = $db->query($sql);
            if (!$result) {
                self::log("repli SHOW TABLES illisible : " . $db->lasterror(), LOG_DEBUG, 'probeAbsenceWithShowTables');
                return null;
            }
            $row = $db->fetch_object($result);
            $db->free($result);
        } catch (\Throwable $e) {
            self::log("repli SHOW TABLES illisible : " . $e->getMessage(), LOG_DEBUG, 'probeAbsenceWithShowTables');
            return null;
        }
        return !$row;
    }

    /**
     * Le produit est-il une DÉCLINAISON (enfant d'une combinaison) ? Source de vérité : la table des combinaisons du cœur (« Dolibarr fait foi »),
     * SANS dépendre de la colonne de diagnostic `fk_product_parent` du mapping. Lecture seule, ne lève JAMAIS. Aucun filtre `entity` ni `fk_store` :
     * la table PORTE une colonne `entity` (cœurs 18/23/24, V-M1) mais le produit enfant est identifié par son `rowid`, et une déclinaison reste exclue
     * quelle que soit l'entité de sa combinaison (fail-closed). `ORDER BY pac.rowid ASC LIMIT 1` : déterministe quand le produit est enfant de deux parents.
     * Table absente : `false` (aucun produit n'est une déclinaison). Table présente et lecture en erreur : `null` (refus par prudence) et LOG_ERR.
     *
     * @param object $db               Connexion Dolibarr
     * @param int    $dolibarrProductId Produit Dolibarr
     * @param string $caller           Libellé de l'appelant pour le journal (défaut : ce helper)
     * @param int    $failureLevel     Niveau de journal d'une lecture en échec (LOG_ERR pour la garde G0 ; LOG_WARNING pour l'outil hors vente, qui écarte le candidat)
     * @return array{parentId:int,parentRef:string}|false|null array = déclinaison ; false = pas une déclinaison ; null = lecture impossible
     */
    public static function readChildParent($db, $dolibarrProductId, $caller = 'CombinationTablePresence::readChildParent', $failureLevel = LOG_ERR)
    {
        if (self::isAbsent($db)) {
            return false;
        }
        $sql = "SELECT pac.fk_product_parent, pp.ref AS parent_ref"
            . " FROM " . MAIN_DB_PREFIX . "product_attribute_combination pac"
            . " LEFT JOIN " . MAIN_DB_PREFIX . "product pp ON pp.rowid = pac.fk_product_parent"
            . " WHERE " . self::linkedChildCondition('pac', (string) (int) $dolibarrProductId) . " ORDER BY pac.rowid ASC LIMIT 1";
        try {
            $result = $db->query($sql);
            if (!$result) {
                self::log($caller . " - lecture des combinaisons impossible pour le produit #" . (int) $dolibarrProductId . " : " . $db->lasterror(), $failureLevel, 'readChildParent');
                return null;
            }
            $row = $db->fetch_object($result);
            $db->free($result);
        } catch (\Throwable $e) {
            self::log($caller . " - lecture des combinaisons en exception pour le produit #" . (int) $dolibarrProductId . " : " . $e->getMessage(), $failureLevel, 'readChildParent');
            return null;
        }
        if (!$row || !isset($row->fk_product_parent) || (int) $row->fk_product_parent <= 0) {
            return false;
        }
        return array(
            'parentId' => (int) $row->fk_product_parent,
            'parentRef' => isset($row->parent_ref) ? (string) $row->parent_ref : '',
        );
    }

    /**
     * Critère UNIQUE « ce produit est une déclinaison » (une combinaison existe, de parent > 0), partagé par la garde G0 d'ImportProducts, la garde
     * d'action G-A et la garde de sélection G-S de l'outil hors vente : les trois ne peuvent plus diverger sur une combinaison de parent 0 ou NULL.
     *
     * @param string $combinationAlias Alias de la table des combinaisons dans la requête appelante
     * @param string $childSql         Expression SQL du produit testé (rowid, colonne corrélée ou entier)
     * @return string Condition SQL (sans AND initial)
     * @since 2.6.7
     */
    public static function linkedChildCondition($combinationAlias, $childSql)
    {
        $alias = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $combinationAlias);
        return str_replace(array('{alias}', '{child}'), array($alias, $childSql), self::LINKED_CHILD_SQL);
    }

    /**
     * Version booléenne de readChildParent().
     *
     * @param object $db               Connexion Dolibarr
     * @param int    $dolibarrProductId Produit Dolibarr
     * @param string $caller           Libellé de l'appelant pour le journal
     * @param int    $failureLevel     Niveau de journal d'une lecture en échec
     * @return bool|null true = déclinaison ; false = pas une déclinaison ; null = lecture impossible
     */
    public static function isLinkedChild($db, $dolibarrProductId, $caller = 'CombinationTablePresence::isLinkedChild', $failureLevel = LOG_ERR)
    {
        $parent = self::readChildParent($db, $dolibarrProductId, $caller, $failureLevel);
        if ($parent === null) {
            return null;
        }
        return $parent !== false;
    }

    /**
     * Clé de mémoire : (nom de base, préfixe de tables).
     *
     * @param object $db Connexion Dolibarr
     * @return string
     */
    private static function cacheKey($db)
    {
        $database = (is_object($db) && isset($db->database_name)) ? (string) $db->database_name : '';
        return $database . '|' . (defined('MAIN_DB_PREFIX') ? MAIN_DB_PREFIX : '');
    }

    /**
     * Journal (syslog Dolibarr + journal dédié du module), format `NomClasse::fonction - message`.
     *
     * @param string $message  Message
     * @param int    $level    LOG_*
     * @param string $function Nom de la fonction appelante
     * @return void
     */
    private static function log($message, $level, $function)
    {
        $prefixed = 'CombinationTablePresence::' . $function . ' - ' . $message;
        dol_syslog($prefixed, $level);
        ModuleLogFile::write($prefixed, $level);
    }
}
