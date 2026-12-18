<?php
/**
 * @file        class/partialmappingcatchup.class.php
 * @brief       Lectures et journal d'activation du rattrapage unique 2.6.10_2.6.11 (mapping partiel a 50 variantes)
 *
 * @package     ShopifyIntegration
 * @subpackage  Classes
 * @category    class
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.11
 * @since       2.6.11
 * @link        https://doli2shop.ptitetete.org
 */

// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}

/**
 * Class PartialMappingCatchup
 *
 * Spec variantes-mapping-partiel-50-non-rattrape-par-le-cycle. Le rattrapage lui-même est du SQL pur
 * (sql/catchup_2.6.10_2.6.11.sql, exécuté par MigrationManager) ; cette classe ne fait que :
 *  - dire si les tables dont il dépend sont présentes (sinon la migration n'est PAS exécutée ni enregistrée : elle sera
 *    retentée à l'activation suivante, au lieu d'être enregistrée en succès après un saut silencieux) ;
 *  - lire le nombre de lignes réellement marquées (ROW_COUNT() de l'UPDATE, publié par le fichier dans
 *    @doli2shop_catchup_rows) : exact, par entité, insensible aux crons concurrents ;
 *  - compter les parents que la migration NE rattrape PAS par limite documentée (parent fk_store > 0 dont les enfants
 *    mappés sont restés à fk_store = 0), pour que cette limite soit visible dans le journal.
 *
 * Statique, sans état. Tout est non bloquant : une lecture en échec rend null, jamais d'exception.
 */
class PartialMappingCatchup
{
    /** Clé de la migration dans la liste de modDoli2Shop::init() et dans l'historique. */
    const MIGRATION_VERSION = '2.6.10_2.6.11';

    /** Nombre minimal de déclinaisons mappées d'un parent (population de l'incident : la troncature de la 2.6.9). */
    const MAPPED_THRESHOLD = 50;

    /**
     * Les trois tables lues par la migration sont-elles présentes (schéma courant, préfixe réel) ?
     *
     * @param  object $db Base Dolibarr
     * @return bool|null  true si les trois sont là, false s'il en manque, null si information_schema est illisible
     */
    public static function prerequisiteTablesPresent($db)
    {
        $names = array();
        foreach (array('doli2shop_products', 'product', 'product_attribute_combination') as $table) {
            $names[] = "'" . $db->escape(MAIN_DB_PREFIX . $table) . "'";
        }
        $sql = "SELECT COUNT(*) AS nb_tables FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()"
            . " AND TABLE_NAME IN (" . implode(', ', $names) . ")";
        $row = self::fetchOne($db, $sql);
        if ($row === null || !isset($row->nb_tables)) {
            return null;
        }
        return ((int) $row->nb_tables) === 3;
    }

    /**
     * Nombre de lignes parent marquées par la DERNIÈRE exécution du fichier SQL sur cette connexion.
     *
     * @param  object $db Base Dolibarr
     * @return int|null   null si la variable n'a pas été posée (garde sautée, lecture impossible)
     */
    public static function readMarkedCount($db)
    {
        $row = self::fetchOne($db, 'SELECT @doli2shop_catchup_rows AS nb');
        if ($row === null || !isset($row->nb)) { // isset() : NULL SQL = variable non posee
            return null;
        }
        return (int) $row->nb;
    }

    /**
     * Parents (fk_product_parent NULL) d'une boutique fk_store > 0 dont au moins MAPPED_THRESHOLD déclinaisons vivantes
     * mappées sont restées à fk_store = 0 : population que la migration ne rattrape pas (limite documentée de la spec).
     *
     * @param  object $db     Base Dolibarr
     * @param  int    $entity Entité courante
     * @return int|null       null si la lecture échoue
     */
    public static function countLegacyStoreMismatchParents($db, $entity)
    {
        $prefix = MAIN_DB_PREFIX;
        // « gap » : seuls comptent les parents ayant réellement au moins une déclinaison EN VENTE sans id (ni en boutique 0, où
        // sont restés leurs enfants mappés) : un parent complet (54/54) n'a rien à rattraper et ne doit pas alerter.
        $sql = "SELECT COUNT(*) AS nb FROM (SELECT par.id FROM " . $prefix . "doli2shop_products par"
            . " INNER JOIN " . $prefix . "doli2shop_products mc ON mc.fk_product_parent = par.fk_product"
            . " AND mc.entity = par.entity AND mc.fk_store = 0"
            . " AND mc.shopifyVariantId IS NOT NULL AND mc.shopifyVariantId <> ''"
            . " INNER JOIN " . $prefix . "product_attribute_combination pac ON pac.fk_product_parent = par.fk_product"
            . " AND pac.fk_product_child = mc.fk_product"
            . " WHERE par.fk_product_parent IS NULL AND par.fk_store > 0 AND par.entity = " . (int) $entity
            . " AND par.last_content_sync IS NOT NULL"
            . " AND par.shopifyProductId NOT IN ('', '0') AND par.shopifyProductId NOT LIKE 'TEMP\\_LOCK\\_%'"
            . " GROUP BY par.id, par.fk_product, par.entity HAVING COUNT(DISTINCT mc.fk_product) >= " . (int) self::MAPPED_THRESHOLD
            . " AND EXISTS (SELECT 1 FROM " . $prefix . "product_attribute_combination gpac"
            . " INNER JOIN " . $prefix . "product gcp ON gcp.rowid = gpac.fk_product_child"
            . " WHERE gpac.fk_product_parent = par.fk_product AND COALESCE(gcp.tosell, 1) <> 0"
            . " AND NOT EXISTS (SELECT 1 FROM " . $prefix . "doli2shop_products gmc WHERE gmc.fk_product = gpac.fk_product_child"
            . " AND gmc.entity = par.entity AND gmc.fk_store = 0 AND gmc.shopifyVariantId IS NOT NULL AND gmc.shopifyVariantId <> ''"
            . " AND gmc.shopifyProductId NOT LIKE 'TEMP\\_LOCK\\_%'))) legacy_mismatch";
        $row = self::fetchOne($db, $sql);
        if ($row === null || !isset($row->nb)) {
            return null;
        }
        return (int) $row->nb;
    }

    /**
     * Autres entités qui ont des produits Doli2Shop (lignes parent) mais aucun enregistrement RÉUSSI de la migration : le
     * rattrapage ne s'exécute que dans l'entité qui active le module (historique clé par entité), jamais à travers les entités.
     *
     * @param  object $db            Base Dolibarr
     * @param  int    $currentEntity Entité en cours d'activation (exclue)
     * @return int[]|null            Entités concernées (triées), null si la lecture échoue
     */
    public static function entitiesWithoutCatchup($db, $currentEntity)
    {
        $prefix = MAIN_DB_PREFIX;
        $sql = "SELECT DISTINCT sync.entity AS entity_without_catchup FROM " . $prefix . "doli2shop_products sync"
            . " WHERE sync.entity <> " . (int) $currentEntity . " AND sync.fk_product_parent IS NULL"
            . " AND sync.shopifyProductId NOT IN ('', '0') AND sync.shopifyProductId NOT LIKE 'TEMP\\_LOCK\\_%'"
            . " AND NOT EXISTS (SELECT 1 FROM " . $prefix . "doli2shop_migrations hist"
            . " WHERE hist.migration_version = '" . $db->escape(self::MIGRATION_VERSION) . "' AND hist.entity = sync.entity AND hist.success = 1)"
            . " ORDER BY sync.entity";
        try {
            $result = $db->query($sql);
            if (!$result) {
                return null;
            }
            $entities = array();
            while ($row = $db->fetch_object($result)) {
                $entities[] = (int) $row->entity_without_catchup;
            }
            if (method_exists($db, 'free')) {
                $db->free($result);
            }
            return $entities;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Signal d'activation : entités qui n'ont pas (encore) leur rattrapage. À écrire à CHAQUE activation, que la migration
     * soit ou non déjà enregistrée dans l'entité courante. Pas de marquage inter-entités : la consigne est de réactiver le
     * module dans chaque entité.
     *
     * @param object $db     Base Dolibarr
     * @param int    $entity Entité courante
     * @return void
     */
    public static function reportOtherEntitiesWithoutCatchup($db, $entity)
    {
        $entities = self::entitiesWithoutCatchup($db, $entity);
        if (!empty($entities)) {
            dol_syslog("Doli2Shop: migration " . self::MIGRATION_VERSION . " non enregistree pour l'(les) entite(s) " . implode(', ', $entities)
                . " (produits Doli2Shop presents) : reactiver le module dans chacune de ces entites pour y executer le rattrapage du mapping partiel", LOG_WARNING);
        }
    }

    /**
     * Journal d'activation APRÈS une exécution réussie de la migration (jamais appelé si elle a échoué ou a été sautée).
     *
     * @param object $db     Base Dolibarr
     * @param int    $entity Entité courante
     * @return void
     */
    public static function reportAfterSuccessfulRun($db, $entity)
    {
        $marked = self::readMarkedCount($db);
        if ($marked === null) {
            dol_syslog("Doli2Shop: migration " . self::MIGRATION_VERSION . " (entite " . (int) $entity . ") : nombre de produits marques illisible (non bloquant)", LOG_WARNING);
        } else {
            dol_syslog("Doli2Shop: migration " . self::MIGRATION_VERSION . " (entite " . (int) $entity . ") : " . $marked . " produit(s) marque(s) pour renvoi", LOG_INFO);
        }
        $mismatch = self::countLegacyStoreMismatchParents($db, $entity);
        if ($mismatch !== null && $mismatch > 0) {
            dol_syslog("Doli2Shop: migration " . self::MIGRATION_VERSION . " (entite " . (int) $entity . ") : " . $mismatch
                . " produit(s) de boutique > 0 dont >= " . self::MAPPED_THRESHOLD . " declinaisons mappees sont restees a fk_store = 0 : NON rattrape(s) par la migration (limite documentee), resynchroniser ces produits a la main", LOG_WARNING);
        }
    }

    /**
     * @param  object $db  Base Dolibarr
     * @param  string $sql Requête
     * @return object|null Première ligne, null si la requête échoue ou lève
     */
    private static function fetchOne($db, $sql)
    {
        try {
            $result = $db->query($sql);
            if (!$result) {
                return null;
            }
            $row = $db->fetch_object($result);
            if (method_exists($db, 'free')) {
                $db->free($result);
            }
            return $row ? $row : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
