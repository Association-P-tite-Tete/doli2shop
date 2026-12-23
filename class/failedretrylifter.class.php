<?php
/**
 * @file        class/failedretrylifter.class.php
 * @brief       Levée du délai d'échec des correspondances produit quand le client corrige le produit,
 *              ses déclinaisons ou ses attributs dans Dolibarr (story 66-26)
 *
 * Les tables d'attributs du cœur n'ont aucun horodatage et `llx_product.tms` bouge aussi sur les mouvements
 * de stock : on s'appuie donc sur les ÉVÉNEMENTS du cœur (PRODUCT_MODIFY, PRODUCT_DELETE d'une déclinaison,
 * PRODUCT_ATTRIBUTE_MODIFY, PRODUCT_ATTRIBUTE_VALUE_MODIFY). Seule une modification HUMAINE lève le délai :
 * toute écriture du module (webhooks, import Shopify -> Dolibarr, assistant, réparation) est un écho.
 *
 * Effet : `last_failed_at = NULL` sur les lignes `failed` concernées ; `failed_streak` est conservé (un nouvel
 * échec reprend le délai là où il en était) et `tms` ne bouge pas. Jamais bloquant : aucune exception propagée.
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.15
 * @since       2.6.3
 * @link        https://doli2shop.ptitetete.org
 */

// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}

require_once dirname(__FILE__) . '/modulelogfile.class.php';

class FailedRetryLifter
{
    /** Drapeaux anti-boucle dont un seul actif signale un écho du module. */
    const ECHO_FLAGS = array(
        'SHOPIFY_INTEGRATION_PROCESSING_WEBHOOK',
        'SHOPIFY_INTEGRATION_PROCESSING_PRODUCT_WEBHOOK',
        'SHOPIFY_INTEGRATION_PROCESSING_INVENTORY_WEBHOOK',
        'SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS',
    );

    /** @var int Profondeur des écritures Dolibarr faites par le module (import, réparation) en cours. */
    private static $moduleWriteDepth = 0;

    /**
     * Ouvre une section d'écriture du module (à fermer dans un `finally` par endModuleWrite()).
     *
     * @return void
     */
    public static function beginModuleWrite()
    {
        self::$moduleWriteDepth++;
    }

    /**
     * Ferme une section d'écriture du module.
     *
     * @return void
     */
    public static function endModuleWrite()
    {
        if (self::$moduleWriteDepth > 0) {
            self::$moduleWriteDepth--;
        }
    }

    /**
     * @return bool true si une écriture du module est en cours (le trigger reçu est un écho)
     */
    public static function isModuleWriteInProgress()
    {
        return self::$moduleWriteDepth > 0;
    }

    /**
     * @return bool true si un drapeau anti-boucle ou une écriture du module signale un écho
     */
    public static function isEchoContext()
    {
        if (self::isModuleWriteInProgress()) {
            return true;
        }
        foreach (self::ECHO_FLAGS as $flag) {
            if (getDolGlobalInt($flag)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Point d'entrée appelé par ShopifyTriggerManager::manageTriggers(). Ne lève jamais d'exception.
     *
     * @param  DoliDB $db     Gestionnaire de base de données
     * @param  string $action Action du trigger Dolibarr
     * @param  object $object Objet du trigger
     * @param  int    $entity Entité courante
     * @return int    Nombre de lignes levées (0 si rien / écho / erreur)
     */
    public static function handleTrigger($db, $action, $object, $entity)
    {
        try {
            if (!in_array($action, array('PRODUCT_MODIFY', 'PRODUCT_DELETE', 'PRODUCT_ATTRIBUTE_MODIFY', 'PRODUCT_ATTRIBUTE_VALUE_MODIFY'), true)) {
                return 0;
            }
            if (!is_object($object) || empty($object->id) || self::isEchoContext()) {
                return 0;
            }
            $objectId = (int) $object->id;

            switch ($action) {
                case 'PRODUCT_MODIFY':
                    if (!isset($object->table_element) || $object->table_element !== 'product') {
                        return 0;
                    }
                    return self::liftForProduct($db, $entity, $objectId);
                case 'PRODUCT_DELETE':
                    if (!isset($object->table_element) || $object->table_element !== 'product') {
                        return 0;
                    }
                    return self::liftForDeletedVariant($db, $entity, $objectId);
                case 'PRODUCT_ATTRIBUTE_MODIFY':
                    return self::liftForAttribute($db, $entity, $objectId);
                default:
                    return self::liftForAttributeValue($db, $entity, $objectId);
            }
        } catch (\Throwable $e) {
            self::log('handleTrigger - ' . $e->getMessage(), LOG_ERR);
            return 0;
        }
    }

    /**
     * Produit modifié : lève le délai du produit, de son PARENT (s'il est déclinaison) et de ses ENFANTS (s'il est parent).
     *
     * @param  DoliDB $db                Gestionnaire de base de données
     * @param  int    $entity            Entité courante
     * @param  int    $dolibarrProductId Identifiant du produit Dolibarr
     * @return int    Nombre de lignes levées
     */
    public static function liftForProduct($db, $entity, $dolibarrProductId)
    {
        $dolibarrProductId = (int) $dolibarrProductId;
        $combination = MAIN_DB_PREFIX . 'product_attribute_combination';
        return self::runLift($db, $entity,
            "(fk_product = " . $dolibarrProductId
            . " OR fk_product_parent = " . $dolibarrProductId
            . " OR fk_product IN (SELECT fk_product_parent FROM " . $combination . " WHERE fk_product_child = " . $dolibarrProductId . ")"
            . " OR fk_product IN (SELECT fk_product_child FROM " . $combination . " WHERE fk_product_parent = " . $dolibarrProductId . "))",
            'product #' . $dolibarrProductId);
    }

    /**
     * Déclinaison supprimée (trigger émis AVANT la suppression du lien) : lève le délai de son parent.
     * Le parent est résolu par la combinaison, ou par la correspondance du module (sélection préalable : la table
     * mise à jour ne peut pas être lue en sous-requête sous MySQL, erreur 1093).
     *
     * @param  DoliDB $db                Gestionnaire de base de données
     * @param  int    $entity            Entité courante
     * @param  int    $dolibarrProductId Identifiant de la déclinaison supprimée
     * @return int    Nombre de lignes levées
     */
    public static function liftForDeletedVariant($db, $entity, $dolibarrProductId)
    {
        $dolibarrProductId = (int) $dolibarrProductId;
        $parentIds = array();
        $resql = $db->query("SELECT DISTINCT fk_product_parent FROM " . MAIN_DB_PREFIX . "doli2shop_products"
            . " WHERE entity = " . (int) $entity . " AND fk_product = " . $dolibarrProductId . " AND fk_product_parent IS NOT NULL");
        if ($resql) {
            while ($row = $db->fetch_object($resql)) {
                $parentIds[] = (int) $row->fk_product_parent;
            }
        }
        $condition = "fk_product IN (SELECT fk_product_parent FROM " . MAIN_DB_PREFIX . "product_attribute_combination"
            . " WHERE fk_product_child = " . $dolibarrProductId . ")";
        if (!empty($parentIds)) {
            $condition = "(" . $condition . " OR fk_product IN (" . implode(',', $parentIds) . "))";
        }
        return self::runLift($db, $entity, $condition, 'deleted variant #' . $dolibarrProductId);
    }

    /**
     * Attribut modifié : lève le délai de tous les parents dont une combinaison utilise l'attribut.
     *
     * @param  DoliDB $db          Gestionnaire de base de données
     * @param  int    $entity      Entité courante
     * @param  int    $attributeId Identifiant de l'attribut
     * @return int    Nombre de lignes levées
     */
    public static function liftForAttribute($db, $entity, $attributeId)
    {
        return self::runLift($db, $entity, self::parentsUsingCondition('fk_prod_attr', (int) $attributeId), 'attribute #' . (int) $attributeId);
    }

    /**
     * Valeur d'attribut modifiée : lève le délai de tous les parents dont une combinaison utilise la valeur.
     *
     * @param  DoliDB $db               Gestionnaire de base de données
     * @param  int    $entity           Entité courante
     * @param  int    $attributeValueId Identifiant de la valeur
     * @return int    Nombre de lignes levées
     */
    public static function liftForAttributeValue($db, $entity, $attributeValueId)
    {
        return self::runLift($db, $entity, self::parentsUsingCondition('fk_prod_attr_val', (int) $attributeValueId), 'attribute value #' . (int) $attributeValueId);
    }

    /**
     * @param  string $column Colonne de combination2val
     * @param  int    $id     Identifiant
     * @return string Condition SQL sur fk_product
     */
    private static function parentsUsingCondition($column, $id)
    {
        return "fk_product IN (SELECT pac.fk_product_parent FROM " . MAIN_DB_PREFIX . "product_attribute_combination pac"
            . " INNER JOIN " . MAIN_DB_PREFIX . "product_attribute_combination2val c2v ON c2v.fk_prod_combination = pac.rowid"
            . " WHERE c2v." . $column . " = " . (int) $id . ")";
    }

    /**
     * Lève le délai : SELECT des identifiants visés (aucun verrou d'écriture), puis UN SEUL UPDATE par clé primaire.
     *
     * Pourquoi deux temps : le trigger tourne dans la transaction de `Product::update()` de l'utilisateur, et la
     * condition de l'événement (plusieurs OR / sous-requêtes sur `fk_product`, colonne non indexée seule) ferait
     * balayer et verrouiller de nombreuses lignes jusqu'au commit — attente de verrou ou deadlock avec le cron, dont
     * la victime serait la transaction de l'utilisateur. Le SELECT ne pose aucun verrou ; l'UPDATE ne touche que les
     * lignes retenues, par `id` (clé primaire). Seules les lignes `failed` horodatées de l'entité courante (toutes
     * boutiques) sont visées ; `failed_streak`, le statut et `tms` sont conservés. Aucun UPDATE si rien n'est visé.
     *
     * @param  DoliDB $db        Gestionnaire de base de données
     * @param  int    $entity    Entité courante
     * @param  string $condition Condition SQL (déjà échappée / castée) sur les lignes visées
     * @param  string $label     Libellé pour le journal
     * @return int    Nombre de lignes levées (0 en cas d'erreur)
     */
    private static function runLift($db, $entity, $condition, $label)
    {
        try {
            $table = MAIN_DB_PREFIX . "doli2shop_products";
            $filter = " entity = " . (int) $entity . " AND last_sync_status = 'failed' AND last_failed_at IS NOT NULL";

            $resql = $db->query("SELECT id FROM " . $table . " WHERE" . $filter . " AND " . $condition);
            if (!$resql) {
                self::log('runLift - ' . $label . ' : ' . $db->lasterror(), LOG_ERR);
                return 0;
            }
            $ids = array();
            while ($row = $db->fetch_object($resql)) {
                $ids[] = (int) $row->id;
            }
            if (empty($ids)) {
                return 0;
            }

            $resql = $db->query("UPDATE " . $table . " SET last_failed_at = NULL, tms = tms"
                . " WHERE id IN (" . implode(',', $ids) . ") AND" . $filter);
            if (!$resql) {
                self::log('runLift - ' . $label . ' : ' . $db->lasterror(), LOG_ERR);
                return 0;
            }
            $lifted = (int) $db->affected_rows($resql);
            if ($lifted > 0) {
                self::log('runLift - délai d\'échec levé (' . $lifted . ' ligne(s)) après modification manuelle : ' . $label, LOG_INFO);
            }
            return $lifted;
        } catch (\Throwable $e) {
            self::log('runLift - ' . $label . ' : ' . $e->getMessage(), LOG_ERR);
            return 0;
        }
    }

    /**
     * Journal : point de passage du module (journal général + fichier dédié), comme LoggerTrait::log().
     * Jamais bloquant.
     *
     * @param  string $message Message déjà préfixé par la méthode appelante (« methode - Message »)
     * @param  int    $level   Niveau syslog
     * @return void
     */
    private static function log($message, $level = LOG_INFO)
    {
        try {
            $prefixed = 'FailedRetryLifter::' . $message;
            dol_syslog($prefixed, $level);
            ModuleLogFile::write($prefixed, $level);
        } catch (\Throwable $e) {
            // Un journal ne doit jamais faire échouer ce qu'il observe.
        }
    }
}
