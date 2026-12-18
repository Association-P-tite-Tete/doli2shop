<?php
/**
 * @file        class/coresideeffectsuspension.class.php
 * @brief       Suspension EN MÉMOIRE des effets de bord du cœur levés par la clôture d'une commande (facture du module Workflow, courriels du module Notification)
 *
 * Extrait de KitExpeditionRepair (2.6.12) pour que la Phase 2 du rattrapage et la reprise de la réparation partagent UNE définition (story
 * reparation-kits-attente-stock-interblocage, AC8, AC9). `Expedition::valid()` rabaisse sans garde une commande close à « expédition en cours »
 * et `Expedition::setClosed()` la referme AVEC le trigger `ORDER_CLOSE` : le module Workflow crée alors une facture sans chercher s'il en existe une,
 * le module Notification envoie « commande clôturée » pour une commande déjà close. Valider un brouillon sur une commande DÉJÀ close n'est pas un
 * nouvel événement de clôture : les deux réglages sont suspendus le temps de l'appel, puis restitués (`finally` chez l'appelant).
 * Noms littéraux (aucune écriture à nom dynamique).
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

class CoreSideEffectSuspension
{
    /**
     * Suspend `WORKFLOW_ORDER_AUTOCREATE_INVOICE` et `WORKFLOW_ORDER_CLASSIFY_BILLED_PROPAL` (ce dernier ne réagit, dans les cœurs 18, 23 et 24, qu'à
     * `ORDER_CLASSIFY_BILLED` : suspendu par prudence).
     *
     * @return array<string,array> Valeurs d'avant (tableau d'un élément) ou vide si le réglage était absent, à passer à restoreWorkflow()
     */
    public static function suspendWorkflow()
    {
        global $conf;
        $saved = array('WORKFLOW_ORDER_AUTOCREATE_INVOICE' => array(), 'WORKFLOW_ORDER_CLASSIFY_BILLED_PROPAL' => array());
        if (!isset($conf->global) || !is_object($conf->global)) {
            return array();
        }
        if (property_exists($conf->global, 'WORKFLOW_ORDER_AUTOCREATE_INVOICE')) {
            $saved['WORKFLOW_ORDER_AUTOCREATE_INVOICE'] = array($conf->global->WORKFLOW_ORDER_AUTOCREATE_INVOICE);
        }
        if (property_exists($conf->global, 'WORKFLOW_ORDER_CLASSIFY_BILLED_PROPAL')) {
            $saved['WORKFLOW_ORDER_CLASSIFY_BILLED_PROPAL'] = array($conf->global->WORKFLOW_ORDER_CLASSIFY_BILLED_PROPAL);
        }
        $conf->global->WORKFLOW_ORDER_AUTOCREATE_INVOICE = 0;
        $conf->global->WORKFLOW_ORDER_CLASSIFY_BILLED_PROPAL = 0;
        return $saved;
    }

    /**
     * @param  array<string,array> $saved Retour de suspendWorkflow()
     * @return void
     */
    public static function restoreWorkflow(array $saved)
    {
        global $conf;
        if (empty($saved)) {
            return;
        }
        if (empty($saved['WORKFLOW_ORDER_AUTOCREATE_INVOICE'])) {
            unset($conf->global->WORKFLOW_ORDER_AUTOCREATE_INVOICE);
        } else {
            $conf->global->WORKFLOW_ORDER_AUTOCREATE_INVOICE = $saved['WORKFLOW_ORDER_AUTOCREATE_INVOICE'][0];
        }
        if (empty($saved['WORKFLOW_ORDER_CLASSIFY_BILLED_PROPAL'])) {
            unset($conf->global->WORKFLOW_ORDER_CLASSIFY_BILLED_PROPAL);
        } else {
            $conf->global->WORKFLOW_ORDER_CLASSIFY_BILLED_PROPAL = $saved['WORKFLOW_ORDER_CLASSIFY_BILLED_PROPAL'][0];
        }
    }

    /**
     * Suspend le module Notification du cœur : les cœurs 18, 23 et 24 sortent tous de son trigger sur `empty($conf->notification)`.
     *
     * @return array{had:bool,value:mixed} Valeur d'avant, à passer à restoreNotifications()
     */
    public static function suspendNotifications()
    {
        global $conf;
        $saved = array('had' => property_exists($conf, 'notification'), 'value' => property_exists($conf, 'notification') ? $conf->notification : null);
        $conf->notification = null;
        return $saved;
    }

    /**
     * @param  array{had:bool,value:mixed} $saved Retour de suspendNotifications()
     * @return void
     */
    public static function restoreNotifications(array $saved)
    {
        global $conf;
        if (!empty($saved['had'])) {
            $conf->notification = $saved['value'];
        } else {
            unset($conf->notification);
        }
    }
}
