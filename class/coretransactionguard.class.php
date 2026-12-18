<?php
/**
 * @file        class/coretransactionguard.class.php
 * @brief       Garde de transaction autour de `Expedition::valid()` et `setClosed()` (story reparation-kits-attente-stock-interblocage, AC3bis)
 *
 * Sur les cœurs 18 (`expedition.class.php:764`) et 23 (`:1059`), un `valid()` refusé pour stock fait `return -2;` SANS `rollback()` : la transaction
 * ouverte par le cœur reste ouverte (`$db->transaction_opened` = 1), le statut 1 reste visible dans le MÊME processus (le module concluait « course,
 * validation aboutie » et clôturait), puis tout est annulé à la fin du processus, avec toute écriture faite entre-temps (registre, commande
 * restaurée). Le cœur 24 est équilibré. Ce garde relève le niveau de transaction avant l'appel et, après un retour négatif, rend les `rollback()`
 * manquants jusqu'au niveau d'origine : le premier `rollback()` à niveau 1 annule réellement, la relecture du statut en base dit alors la vérité.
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

class CoreTransactionGuard
{
    /** Garde-fou : jamais plus de rollbacks que de niveaux plausibles. */
    const MAX_ROLLBACKS = 10;

    /**
     * @param  object $db Connexion
     * @return int Niveau de transaction courant (0 : aucune)
     */
    public static function level($db)
    {
        return is_object($db) && isset($db->transaction_opened) ? (int) $db->transaction_opened : 0;
    }

    /**
     * À appeler après un appel du cœur : si celui-ci a échoué (retour négatif) en laissant une transaction ouverte, la referme.
     *
     * Limite (R1, Blind L6 / Edge LOW-4) : `DoliDB::rollback()` n'annule réellement qu'à `transaction_opened <= 1` ; au-dessus il se contente de décrémenter.
     * Si l'APPELANT tenait déjà une transaction ouverte (`$levelBefore` >= 1), les écritures partielles du cœur restent dans la sienne : cette garde suppose
     * donc un appel hors transaction (c'est le cas des six appelants : travail planifié, reprise, validation d'un brouillon), et la relecture du statut
     * EN BASE qui suit chaque appel reste obligatoire.
     *
     * @param  object $db          Connexion
     * @param  int    $levelBefore Niveau relevé AVANT l'appel
     * @param  int    $result      Retour de l'appel du cœur
     * @return int Nombre de rollbacks rendus (0 : rien n'avait fui)
     */
    public static function settleAfterCall($db, $levelBefore, $result)
    {
        if ((int) $result >= 0 || !is_object($db)) {
            return 0;
        }
        $rolledBack = 0;
        while (self::level($db) > (int) $levelBefore && $rolledBack < self::MAX_ROLLBACKS) {
            $db->rollback();
            $rolledBack++;
        }
        return $rolledBack;
    }
}
