<?php
/**
 * @file        class/stockreversalpredictor.class.php
 * @brief       Prédicteur PUR de la remise en stock de `Expedition::delete()` (cœurs 18, 23, 24), comparée aux mouvements d'origine
 *
 * Story expedition-kits-faussees-reparation-automatique (HIGH, hotfix 2.6.12, AC4). Avant toute suppression, le module vérifie que ce que
 * `delete($user, 0, true)` va remettre en stock annule EXACTEMENT les mouvements écrits à la validation / clôture : un réglage Stock changé
 * depuis l'expédition (règle `SHIPMENT` remplacée par `SHIPMENT_CLOSE`, par exemple) ferait remettre trop ou trop peu. Même règle que le cœur :
 *  - remise seulement si `(STOCK_CALCULATE_ON_SHIPMENT && statut > brouillon) || (STOCK_CALCULATE_ON_SHIPMENT_CLOSE && statut = clôturée && $also_update_stock)` ;
 *  - un mouvement par ligne `expeditiondet`, dont le produit n'est pas un kit (sauf `PRODUIT_SOUSPRODUITS_ALSO_ENABLE_PARENT_STOCK_MOVE`) et
 *    dont `incdec` (association parent -> produit de la ligne parente, 1 sans parent) n'est pas nul ;
 *  - quantité et entrepôt de la ligne.
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.14
 * @since       2.6.12
 * @link        https://doli2shop.ptitetete.org
 */

class StockReversalPredictor
{
    /** Statut brouillon / validée / clôturée d'une expédition (cœur). */
    const STATUS_DRAFT = 0;
    const STATUS_VALIDATED = 1;
    const STATUS_CLOSED = 2;

    /**
     * Mouvements de remise que `Expedition::delete($user, 0, true)` écrira.
     *
     * @param  array<int,array{productId:int,qty:float,warehouseId:int,isKit:bool,incdec:int}> $lines Lignes `expeditiondet` de l'expédition
     * @param  int                  $status           Statut de l'expédition (0, 1, 2)
     * @param  bool                 $stockModuleEnabled Module Stock actif
     * @param  bool                 $ruleOnShipment   `STOCK_CALCULATE_ON_SHIPMENT`
     * @param  bool                 $ruleOnClose      `STOCK_CALCULATE_ON_SHIPMENT_CLOSE`
     * @param  bool                 $parentStockMove  `PRODUIT_SOUSPRODUITS_ALSO_ENABLE_PARENT_STOCK_MOVE`
     * @return array<string,float> Quantité remise par `produit|entrepôt`
     */
    public static function predictReversal(array $lines, $status, $stockModuleEnabled, $ruleOnShipment, $ruleOnClose, $parentStockMove)
    {
        $status = (int) $status;
        $canUpdateStock = $stockModuleEnabled
            && (($ruleOnShipment && $status > self::STATUS_DRAFT) || ($ruleOnClose && $status === self::STATUS_CLOSED));
        $reversed = array();
        if (!$canUpdateStock) {
            return $reversed;
        }
        foreach ($lines as $line) {
            if ((int) $line['warehouseId'] <= 0 || (int) $line['productId'] <= 0) {
                continue; // MouvementStock::reception() ne fait rien (rend 0, sans mouvement) pour un entrepôt ou un produit <= 0 : ligne sans entrepôt (défaut des kits), ligne libre
            }
            if (!empty($line['isKit']) && !$parentStockMove) {
                continue;
            }
            if (empty($line['incdec'])) {
                continue;
            }
            $key = ((int) $line['productId']) . '|' . ((int) $line['warehouseId']);
            $reversed[$key] = (isset($reversed[$key]) ? $reversed[$key] : 0.0) + (float) $line['qty'];
        }
        return $reversed;
    }

    /**
     * Compare la remise prédite aux mouvements d'origine : pour chaque (produit, entrepôt), mouvements d'origine + remise = 0.
     *
     * @param  array<string,float> $reversal  Retour de {@see predictReversal()}
     * @param  array<string,float> $originals Somme des mouvements d'origine (`stock_mouvement.value`) par `produit|entrepôt`
     * @return string '' si la remise annule exactement l'origine ; sinon description de l'écart
     */
    public static function describeMismatch(array $reversal, array $originals)
    {
        $problems = array();
        foreach (array_unique(array_merge(array_keys($reversal), array_keys($originals))) as $key) {
            $net = (isset($originals[$key]) ? (float) $originals[$key] : 0.0) + (isset($reversal[$key]) ? (float) $reversal[$key] : 0.0);
            if (abs($net) > 1e-6) {
                $problems[] = 'product|warehouse ' . $key . ' : original movements ' . (isset($originals[$key]) ? $originals[$key] : 0)
                    . ' and predicted reversal ' . (isset($reversal[$key]) ? $reversal[$key] : 0) . ' leave ' . $net;
            }
        }
        return implode('; ', $problems);
    }
}
