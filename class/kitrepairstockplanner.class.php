<?php
/**
 * @file        class/kitrepairstockplanner.class.php
 * @brief       Ordre de RÉPARATION des commandes de kits faussées selon le stock (fonction pure, story reparation-kits-attente-stock-interblocage, AC5)
 *
 * Réparer une commande remet en stock ce que l'expédition fausse a décompté (R) puis décompte ce que la bonne expédition sort (D) : le gain par
 * (produit, entrepôt) est G = R - D, négatif possible. Le stock après un ensemble de commandes réparées ne dépend PAS de l'ordre (s + somme des G) ;
 * seule la FAISABILITÉ de chaque pas en dépend (état + R >= D, composante par composante). Règle :
 *  (b) une commande à gain non négatif sur toutes les composantes passe d'abord (aucun stock diminué : aucun interblocage possible) ;
 *  (c) parmi les autres, recherche EXHAUSTIVE (programmation dynamique sur les sous-ensembles) tant qu'il en reste 8 au plus, glouton au-delà ;
 *  (d) une commande qui n'entre dans aucun ordre faisable n'est PAS tentée : rendue dans `blocked` avec les manques ;
 *  (e) refus de stock inactif : planificateur inerte, ordre d'origine.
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

class KitRepairStockPlanner
{
    /** Commandes à gain négatif jusqu'auxquelles la recherche est exhaustive. */
    const EXHAUSTIVE_LIMIT = 8;
    const EPSILON = 1e-6;

    /**
     * @param  array<int,array{id:int,reversal:?array<string,float>,demand:?array<string,float>}> $orders Commandes dans leur ordre d'origine ;
     *         `demand` null : décrément inconnu (la commande garde sa place, jamais retenue par le planificateur)
     * @param  array<string,float> $stock          Stock réel par `produit|entrepôt`
     * @param  bool                $refusalActive  Le cœur refuse une sortie supérieure au stock
     * @return array{order:int[],blocked:array<int,array<int,array{key:string,missing:float}>>} `order` : commandes à tenter, dans cet ordre ;
     *         `blocked` : commandes jamais faisables en l'état, avec leurs manques
     */
    public static function plan(array $orders, array $stock, $refusalActive)
    {
        if (!$refusalActive) {
            return array('order' => array_map(function ($entry) {
                return (int) $entry['id'];
            }, $orders), 'blocked' => array());
        }
        $known = array();
        $unknown = array();
        foreach ($orders as $entry) {
            if ($entry['demand'] === null) {
                $unknown[] = (int) $entry['id'];
                continue;
            }
            $reversal = isset($entry['reversal']) && is_array($entry['reversal']) ? $entry['reversal'] : array();
            $known[] = array('id' => (int) $entry['id'], 'reversal' => $reversal, 'demand' => $entry['demand']);
        }
        $state = array_map('floatval', $stock);
        $sequence = array();
        $rest = array();
        foreach ($known as $entry) {
            if (self::nonNegativeGain($entry) && self::feasible($state, $entry)) {
                $sequence[] = $entry['id'];
                $state = self::apply($state, $entry);
            } else {
                $rest[] = $entry;
            }
        }
        $chain = count($rest) <= self::EXHAUSTIVE_LIMIT ? self::exhaustive($state, $rest) : self::greedy($state, $rest);
        $finalState = $state;
        $byId = array();
        foreach ($rest as $entry) {
            $byId[$entry['id']] = $entry;
        }
        foreach ($chain as $id) {
            $sequence[] = $id;
            $finalState = self::apply($finalState, $byId[$id]);
        }
        $blocked = array();
        foreach ($rest as $entry) {
            if (!in_array($entry['id'], $chain, true)) {
                $blocked[$entry['id']] = self::shortage($finalState, $entry);
            }
        }
        return array('order' => array_merge($sequence, $unknown), 'blocked' => $blocked);
    }

    /**
     * @param  array{reversal:array<string,float>,demand:array<string,float>} $entry Commande
     * @return bool Gain non négatif sur toutes les composantes
     */
    private static function nonNegativeGain(array $entry)
    {
        foreach (self::keys($entry) as $key) {
            if (self::gain($entry, $key) < -self::EPSILON) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param  array $entry Commande
     * @param  string $key  produit|entrepôt
     * @return float
     */
    private static function gain(array $entry, $key)
    {
        return (isset($entry['reversal'][$key]) ? (float) $entry['reversal'][$key] : 0.0) - (isset($entry['demand'][$key]) ? (float) $entry['demand'][$key] : 0.0);
    }

    /**
     * @param  array $entry Commande
     * @return string[]
     */
    private static function keys(array $entry)
    {
        return array_unique(array_merge(array_keys($entry['reversal']), array_keys($entry['demand'])));
    }

    /**
     * @param  array<string,float> $state Stock
     * @param  array               $entry Commande
     * @return bool Faisable : stock + remise >= décrément, composante par composante
     */
    private static function feasible(array $state, array $entry)
    {
        foreach (self::keys($entry) as $key) {
            $available = (isset($state[$key]) ? (float) $state[$key] : 0.0) + (isset($entry['reversal'][$key]) ? (float) $entry['reversal'][$key] : 0.0);
            if ($available + self::EPSILON < (isset($entry['demand'][$key]) ? (float) $entry['demand'][$key] : 0.0)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param  array<string,float> $state Stock
     * @param  array               $entry Commande
     * @return array<string,float> Stock après la commande
     */
    private static function apply(array $state, array $entry)
    {
        foreach (self::keys($entry) as $key) {
            $state[$key] = (isset($state[$key]) ? (float) $state[$key] : 0.0) + self::gain($entry, $key);
        }
        return $state;
    }

    /**
     * @param  array<string,float> $state Stock
     * @param  array               $entry Commande
     * @return array<int,array{key:string,missing:float}>
     */
    private static function shortage(array $state, array $entry)
    {
        $missing = array();
        foreach (self::keys($entry) as $key) {
            $available = (isset($state[$key]) ? (float) $state[$key] : 0.0) + (isset($entry['reversal'][$key]) ? (float) $entry['reversal'][$key] : 0.0);
            $demand = isset($entry['demand'][$key]) ? (float) $entry['demand'][$key] : 0.0;
            if ($available + self::EPSILON < $demand) {
                $missing[] = array('key' => (string) $key, 'missing' => round($demand - $available, 6));
            }
        }
        return $missing;
    }

    /**
     * Recherche exhaustive : le stock après un ensemble de commandes ne dépend pas de l'ordre, la faisabilité d'un pas ne dépend que de l'ensemble
     * déjà fait. Programmation dynamique sur les sous-ensembles ; rend le plus grand ensemble faisable (à égalité, le plus tôt dans l'ordre d'origine).
     *
     * @param  array<string,float> $state Stock de départ
     * @param  array[]             $rest  Commandes à gain négatif
     * @return int[] Identifiants dans l'ordre à suivre
     */
    private static function exhaustive(array $state, array $rest)
    {
        $count = count($rest);
        if ($count === 0) {
            return array();
        }
        $states = array(0 => $state);
        $parent = array(0 => array(-1, -1));
        $best = 0;
        $bestSize = 0;
        for ($mask = 0; $mask < (1 << $count); $mask++) {
            if (!isset($states[$mask])) {
                continue;
            }
            $size = self::popcount($mask);
            if ($size > $bestSize) {
                $best = $mask;
                $bestSize = $size;
            }
            for ($index = 0; $index < $count; $index++) {
                $bit = 1 << $index;
                if (($mask & $bit) !== 0 || !self::feasible($states[$mask], $rest[$index])) {
                    continue;
                }
                $next = $mask | $bit;
                if (!isset($states[$next])) {
                    $states[$next] = self::apply($states[$mask], $rest[$index]);
                    $parent[$next] = array($mask, $index);
                }
            }
        }
        $order = array();
        for ($mask = $best; $mask !== 0; $mask = $parent[$mask][0]) {
            array_unshift($order, $rest[$parent[$mask][1]]['id']);
        }
        return $order;
    }

    /**
     * Glouton (au-delà de la limite exhaustive) : la commande faisable la moins négative d'abord.
     *
     * @param  array<string,float> $state Stock de départ
     * @param  array[]             $rest  Commandes à gain négatif
     * @return int[]
     */
    private static function greedy(array $state, array $rest)
    {
        $order = array();
        while (!empty($rest)) {
            $pick = null;
            $pickScore = null;
            foreach ($rest as $index => $entry) {
                if (!self::feasible($state, $entry)) {
                    continue;
                }
                $score = 0.0;
                foreach (self::keys($entry) as $key) {
                    $score += min(0.0, self::gain($entry, $key));
                }
                if ($pick === null || $score > $pickScore + self::EPSILON) {
                    $pick = $index;
                    $pickScore = $score;
                }
            }
            if ($pick === null) {
                break;
            }
            $order[] = $rest[$pick]['id'];
            $state = self::apply($state, $rest[$pick]);
            unset($rest[$pick]);
        }
        return $order;
    }

    /**
     * @param  int $value Masque
     * @return int Nombre de bits à 1
     */
    private static function popcount($value)
    {
        $count = 0;
        while ($value > 0) {
            $count += $value & 1;
            $value >>= 1;
        }
        return $count;
    }
}
