<?php
/**
 * @file        class/kitgroupingdefectmodel.class.php
 * @brief       Modèle PUR du défaut de regroupement des kits de `Expedition::create()` (cœurs 23 et 24, module d'avant 2.6.11)
 *
 * Story expedition-kits-faussees-reparation-automatique (HIGH, hotfix 2.6.12). Sans `fk_elementdet` sur les lignes envoyées, le cœur 23/24
 * regroupe les lignes sous une clé nulle dès qu'un kit figure parmi elles (Expedition::create(), `kits_list['']`) :
 *  - premier passage, seulement si `PRODUIT_SOUSPRODUITS` est actif : pour chaque ligne reçue dont le produit est > 0, la PREMIÈRE dont le
 *    produit a des composants ouvre le groupe (quantité = la sienne), toute ligne suivante à produit > 0, kit ou non, ajoute sa quantité ;
 *  - second passage : la PREMIÈRE ligne reçue (quelle qu'elle soit) écrit UNE ligne `expeditiondet`, rattachée à SA ligne de commande,
 *    avec la quantité cumulée ; les suivantes réutilisent cette ligne.
 * Cœur 18 : une ligne écrite par ligne reçue, pas de défaut. Cette classe ne lit rien en base : elle prédit ce que le cœur écrit.
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.15
 * @since       2.6.12
 * @link        https://doli2shop.ptitetete.org
 */

class KitGroupingDefectModel
{
    /**
     * Lignes d'expédition (par ligne de commande) que le cœur écrit pour un plan de lignes SANS `fk_elementdet`.
     *
     * @param  array<int,array{orderLineId:int,productId:int,qty:float}> $plannedLines    Lignes du plan, DANS L'ORDRE de `$expedition->lines`
     * @param  int[]                                                      $kitProductIds   Produits qui ont des composants (`product_association`)
     * @param  bool                                                       $subProductsEnabled `PRODUIT_SOUSPRODUITS` actif
     * @return array<int,float> Quantité écrite par ligne de commande
     */
    public static function predictWrittenLines(array $plannedLines, array $kitProductIds, $subProductsEnabled)
    {
        $kitLookup = array_flip(array_map('intval', $kitProductIds));
        $firstKitRank = null;
        if ($subProductsEnabled) {
            foreach (array_values($plannedLines) as $rank => $line) {
                $productId = (int) $line['productId'];
                if ($productId > 0 && isset($kitLookup[$productId])) {
                    $firstKitRank = $rank;
                    break;
                }
            }
        }
        $written = array();
        if ($firstKitRank === null) {
            // Aucun regroupement : une ligne écrite par ligne reçue (repliées par ligne de commande, comme la relecture)
            foreach ($plannedLines as $line) {
                $key = (int) $line['orderLineId'];
                $written[$key] = (isset($written[$key]) ? $written[$key] : 0.0) + (float) $line['qty'];
            }
            return $written;
        }
        $total = 0.0;
        foreach (array_values($plannedLines) as $rank => $line) {
            if ($rank >= $firstKitRank && (int) $line['productId'] > 0) {
                $total += (float) $line['qty'];
            }
        }
        $first = reset($plannedLines);
        return array((int) $first['orderLineId'] => $total);
    }

    /**
     * Le plan est-il de ceux qui déclenchent le défaut (au moins un kit parmi les lignes à produit, `PRODUIT_SOUSPRODUITS` actif) ?
     *
     * @param  array<int,array{orderLineId:int,productId:int,qty:float}> $plannedLines Lignes du plan
     * @param  int[]                                                      $kitProductIds Produits à composants
     * @param  bool                                                       $subProductsEnabled `PRODUIT_SOUSPRODUITS`
     * @return bool
     */
    public static function triggersDefect(array $plannedLines, array $kitProductIds, $subProductsEnabled)
    {
        if (!$subProductsEnabled) {
            return false;
        }
        $kitLookup = array_flip(array_map('intval', $kitProductIds));
        foreach ($plannedLines as $line) {
            if ((int) $line['productId'] > 0 && isset($kitLookup[(int) $line['productId']])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Compare des quantités par ligne de commande (tolérance réelle).
     *
     * @param  array<int,float> $left  Quantités
     * @param  array<int,float> $right Quantités
     * @return bool
     */
    public static function sameQuantities(array $left, array $right)
    {
        $nonZero = array(array(), array());
        foreach (array($left, $right) as $side => $quantities) {
            foreach ($quantities as $key => $qty) {
                if (abs((float) $qty) > 1e-6) {
                    $nonZero[$side][$key] = $qty;
                }
            }
        }
        list($left, $right) = $nonZero;
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $key => $qty) {
            if (!isset($right[$key]) || abs((float) $right[$key] - (float) $qty) > 1e-6) {
                return false;
            }
        }
        return true;
    }
}
