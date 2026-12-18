<?php
/**
 * @file        class/shipmentstockshortage.class.php
 * @brief       Preuve CALCULÉE d'un refus de stock : fonction pure qui compare ce qu'une expédition doit sortir au stock réel (story reparation-kits-attente-stock-interblocage, AC1, AC3, AC4, AC6bis)
 *
 * Le cœur refuse la validation (ou la clôture) d'une expédition quand le stock d'un produit ne couvre pas la sortie (`MouvementStock::_create()`, code -8,
 * « qtyToTranferIsNotEnough ») : le contrôle se fait mouvement après mouvement sur le stock RESTANT, donc le total sorti par (produit, entrepôt) doit tenir.
 * Cette classe ne lit ni la base ni le texte d'une erreur : elle reçoit les quantités et rend les manques. Le texte du registre n'est jamais une preuve.
 *
 * Polarité du réglage (mesurée sur les cœurs 18, 23 et 24) : à partir de la 22, `STOCK_DISALLOW_NEGATIVE_TRANSFER` à 1 refuse ; avant (18 à 21),
 * `STOCK_ALLOW_NEGATIVE_TRANSFER` à 0 refuse. Les deux valent 1 par défaut : le cœur 18 n'a donc aucun refus par défaut.
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.13
 * @since       2.6.13
 * @link        https://doli2shop.ptitetete.org
 */

class ShipmentStockShortage
{
    /** Tolérance de comparaison des quantités. */
    const EPSILON = 1e-6;
    /**
     * Version du cœur à partir de laquelle le réglage de refus change de polarité. Mesuré dans les sources : 18.0.10 et 21.0.4 lisent
     * `STOCK_ALLOW_NEGATIVE_TRANSFER` (`mouvementstock.class.php` 18:401, 21:452), 22.0.0, 23 et 24 lisent `STOCK_DISALLOW_NEGATIVE_TRANSFER` (22:457,
     * 23:461, 24:462) ; la migration `21.0.0-22.0.0.sql` inverse la constante (lignes 243-247). 19 et 20 (non installés ici) suivent 18 et 21 :
     * la bascule est dans le passage 21 -> 22. La borne `-alpha` fait compter une préversion 22 comme 22.
     */
    const POLARITY_CHANGE_VERSION = '22.0.0-alpha';
    /** Version du cœur à partir de laquelle un kit (produit à composants) ne bouge plus son PROPRE stock (`hasFatherOrChild(1)` dans `MouvementStock::_create()`, 22:324-330 ; 18 et 21 le font toujours bouger). */
    const PARENT_OWN_STOCK_RULE_VERSION = '22.0.0-alpha';
    /** Version du cœur à partir de laquelle `PRODUIT_SOUSPRODUITS_ALWAYS_DISABLE_CHILDREN_STOCK_MOVE` remplace `INDEPENDANT_SUBPRODUCT_STOCK` (22 : ancien, 23 : nouveau). */
    const CHILDREN_SETTING_CHANGE_VERSION = '23.0.0-alpha';

    /**
     * Le cœur refuse-t-il une sortie de stock supérieure au stock réel ?
     *
     * @param  string $doliVersion   `DOL_VERSION`
     * @param  int    $disallowValue Valeur de `STOCK_DISALLOW_NEGATIVE_TRANSFER` (0 si absente)
     * @param  int    $allowValue    Valeur de `STOCK_ALLOW_NEGATIVE_TRANSFER` (0 si absente)
     * @return bool
     */
    public static function refusalActive($doliVersion, $disallowValue, $allowValue)
    {
        if (version_compare((string) $doliVersion, self::POLARITY_CHANGE_VERSION, '>=')) {
            return ((int) $disallowValue) !== 0;
        }
        return ((int) $allowValue) === 0;
    }

    /**
     * Le stock propre d'un kit (produit qui a des composants) est-il écarté du mouvement, sauf `PRODUIT_SOUSPRODUITS_ALSO_ENABLE_PARENT_STOCK_MOVE` ?
     * Règle du cœur depuis la 22 ; en 18 et 21 un kit bouge toujours son propre stock.
     *
     * @param  string $doliVersion `DOL_VERSION`
     * @return bool
     */
    public static function parentOwnStockSkipped($doliVersion)
    {
        return version_compare((string) $doliVersion, self::PARENT_OWN_STOCK_RULE_VERSION, '>=');
    }

    /**
     * Le cœur ne descend-il PAS sur les composants d'un kit lors d'une expédition ? `INDEPENDANT_SUBPRODUCT_STOCK` avant la 23 (18:607, 21:661, 22:667 :
     * la récursion de `_create()` est la seule voie des composants, mesuré en real-core 18). Depuis la 23, les composants d'un kit sont des LIGNES
     * d'expédition (`fk_parent`) que `valid()` sort une à une : `PRODUIT_SOUSPRODUITS_ALWAYS_DISABLE_CHILDREN_STOCK_MOVE` (23:672, 24:673) ne les
     * retient que si le kit bouge son propre stock (`PRODUIT_SOUSPRODUITS_ALSO_ENABLE_PARENT_STOCK_MOVE`) : mesuré en real-core 23 et 24, le cœur refuse quand
     * un composant manque avec le réglage posé SANS déplacement du kit, et valide avec les deux posés.
     *
     * @param  string $doliVersion          `DOL_VERSION`
     * @param  bool   $independantSetting   `INDEPENDANT_SUBPRODUCT_STOCK` posé
     * @param  bool   $alwaysDisableSetting `PRODUIT_SOUSPRODUITS_ALWAYS_DISABLE_CHILDREN_STOCK_MOVE` posé
     * @param  bool   $parentStockMove      `PRODUIT_SOUSPRODUITS_ALSO_ENABLE_PARENT_STOCK_MOVE` posé
     * @return bool
     */
    public static function childrenStockMoveDisabled($doliVersion, $independantSetting, $alwaysDisableSetting, $parentStockMove = false)
    {
        if (version_compare((string) $doliVersion, self::CHILDREN_SETTING_CHANGE_VERSION, '>=')) {
            return (bool) $alwaysDisableSetting && (bool) $parentStockMove;
        }
        return (bool) $independantSetting;
    }

    /**
     * Manques de stock : pour chaque (produit, entrepôt), la sortie cumulée au-delà du stock réel.
     *
     * @param  array<string,float> $demand           Quantité à sortir par `produit|entrepôt` (déjà cumulée : composants, kits imbriqués)
     * @param  array<string,float> $stock            Stock réel par `produit|entrepôt` (absent : 0)
     * @param  int[]               $exemptProductIds Produits que le cœur ne contrôle pas (non stockables)
     * @return array<int,array{productId:int,warehouseId:int,missing:float}> Vide : le stock couvre la sortie
     */
    public static function compute(array $demand, array $stock, array $exemptProductIds = array())
    {
        $missing = array();
        $exempt = array_flip(array_map('intval', $exemptProductIds));
        ksort($demand);
        foreach ($demand as $key => $qty) {
            list($productId, $warehouseId) = self::splitKey($key);
            if ($productId <= 0 || $warehouseId <= 0 || isset($exempt[$productId]) || (float) $qty <= self::EPSILON) {
                continue;
            }
            $available = isset($stock[$key]) ? (float) $stock[$key] : 0.0;
            if ((float) $qty > $available + self::EPSILON) {
                $missing[] = array('productId' => $productId, 'warehouseId' => $warehouseId, 'missing' => round((float) $qty - $available, 6));
            }
        }
        return $missing;
    }

    /**
     * @param  string $key `produit|entrepôt`
     * @return int[] array(produit, entrepôt)
     */
    public static function splitKey($key)
    {
        $parts = explode('|', (string) $key);
        return array((int) $parts[0], isset($parts[1]) ? (int) $parts[1] : 0);
    }

    /**
     * Libellé court des produits en manque (5 références au plus, puis « +N »), sans donnée personnelle.
     *
     * @param  array<int,array{productId:int,warehouseId:int,missing:float}> $shortage Retour de {@see compute()}
     * @param  array<int,string>                                             $refs     Référence par identifiant de produit
     * @param  int                                                           $max      Références nommées
     * @return string
     */
    public static function describe(array $shortage, array $refs, $max = 5)
    {
        $names = array();
        foreach ($shortage as $entry) {
            $name = isset($refs[$entry['productId']]) && $refs[$entry['productId']] !== '' ? $refs[$entry['productId']] : ('#' . $entry['productId']);
            $names[$name] = true;
        }
        $names = array_keys($names);
        $shown = array_slice($names, 0, max(1, (int) $max));
        $more = count($names) - count($shown);
        return implode(', ', $shown) . ($more > 0 ? ', +' . $more : '');
    }
}
