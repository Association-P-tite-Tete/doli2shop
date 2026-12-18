<?php
/**
 * @file        class/kitexpeditionrepair.class.php
 * @brief       Réparation AUTOMATIQUE, une fois par entité, des expéditions de kits faussées avant la 2.6.11 (cœurs 23/24)
 *
 * Story expedition-kits-faussees-reparation-automatique (HIGH, hotfix 2.6.12). Exécutée par le CRON « Rattrapage expéditions manquantes »
 * (phase par boutique, avant la Phase 1) ou, s'il est désactivé par le client, par « Rattrapage des commandes » (jamais remis en marche par le module) :
 *  1. DÉTECTION en deux étages, sans jamais supprimer sur un simple écart : une expédition du module créée avant la 2.6.11 est « faussée prouvée »
 *     seulement si ses lignes écrites W sont EXACTEMENT la sortie du modèle du défaut ({@see KitGroupingDefectModel}) appliqué au plan P que le
 *     code actuel écrirait ({@see ShopifyOrderManager::previewExpeditionPlan()}, définition unique du plan) ; tout autre écart est « à examiner »
 *     (jamais supprimé, une entrée au journal). Une expédition annulée à la main (lignes disparues) n'est recréée que sous les conditions de B'.
 *  2. RÉPARATION par COMMANDE (unité atomique) : sous le verrou de commande, toutes ses expéditions fausses sont supprimées par le cœur
 *     ({@see doli2shopDeleteExpedition()}) dans UNE transaction qui écrit d'abord le registre, puis recréées dans l'ordre de leur rowid par
 *     createExpeditionFromFulfillment() en mode réparation (sans facture). Le registre (état `to_recreate`) permet de recréer même après un arrêt
 *     du processus ou hors de la fenêtre de 48 h du rattrapage.
 *  3. Bornes : 5 commandes par passage, rien au-delà de 100 candidates prouvées, 5 tentatives de recréation, disjoncteur sur un contrôle en échec.
 *  4. État d'avant : la commande revient dans son statut ET son drapeau « facturée » (le cœur remet `facture` à 0 à la réouverture), succès ou
 *     échec. Une cause d'environnement corrigible (droit, entrepôt, module) laisse la ligne `detected` (« en attente »), jamais « à examiner » pour
 *     toujours ; une erreur Shopify ne fait jamais abandonner une expédition déjà supprimée (reprise espacée, signal à l'écran de santé).
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.13
 * @since       2.6.12
 * @link        https://doli2shop.ptitetete.org
 */

if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}

require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/actionlogger.class.php';
require_once dirname(__FILE__) . '/expeditionadoption.class.php';
require_once dirname(__FILE__) . '/expeditiondraftguard.class.php';
require_once dirname(__FILE__) . '/expeditionrepairledger.class.php';
require_once dirname(__FILE__) . '/kitgroupingdefectmodel.class.php';
require_once dirname(__FILE__) . '/stockreversalpredictor.class.php';
require_once dirname(__FILE__) . '/coresideeffectsuspension.class.php';
require_once dirname(__FILE__) . '/coretransactionguard.class.php';
require_once dirname(__FILE__) . '/shipmentstockshortage.class.php';
require_once dirname(__FILE__) . '/kitrepairstockplanner.class.php';
require_once dirname(__FILE__) . '/shopifyfulfillmentfetcher.class.php';
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';

class KitExpeditionRepair
{
    use LoggerTrait;

    /** Migration dont la date d'application borne « expédition d'avant la 2.6.11 ». */
    const DEFECT_FIX_MIGRATION = '2.6.10_2.6.11';
    /** Commandes réparées au plus par passage. */
    const MAX_ORDERS_PER_PASS = 5;
    /** Au-delà de ce nombre de commandes candidates prouvées, rien n'est fait. */
    const MAX_PROVEN_ORDERS = 100;
    /** Commandes analysées (lecture Shopify) au plus par passage et par boutique. */
    const MAX_ANALYSES_PER_PASS = 40;
    /** Tentatives de recréation avant l'état `failed`. */
    const MAX_ATTEMPTS = 5;
    /** Clé de l'instantané (JSON de la ligne du registre) posée quand l'état d'avant de la commande a été rétabli ET relu. */
    const SNAPSHOT_RESTORED_KEY = 'order_state_restored';
    /** Durée (secondes) d'échecs de lecture Shopify d'une même commande au-delà de laquelle, SI l'API a répondu pour une autre commande entre-temps, elle passe « à examiner ». */
    const READ_ERROR_REVIEW_SECONDS = 86400;
    /** Durée (secondes) d'échecs de lecture au-delà de laquelle une expédition DÉJÀ supprimée en attente de recréation est signalée à l'écran de santé. */
    const STALL_SECONDS = 86400;
    /** Espacement (secondes) des nouvelles lectures d'une commande « bloquée » (jamais abandonnée) une fois le signal posé. */
    const STALL_RETRY_SPACING = 21600;
    /** Lectures consécutives en échec, sans aucune lecture réussie dans le passage, qui arrêtent le passage (panne générale : on ne martèle pas l'API). */
    const OUTAGE_FAILURES = 3;
    /** Délais (secondes) entre deux essais d'armement en échec : 1 h, 6 h, puis 24 h. */
    const ARMING_RETRY_DELAYS = '3600,21600,86400';
    /** Échecs de lecture d'une même commande à partir desquels le balayage la « gare » : il la dépasse (curseur) et la relit à part, espacée. */
    const PARK_AFTER_FAILURES = 3;
    /** Commandes « garées » au plus (au-delà : panne manifeste, le curseur ne les dépasse plus). */
    const MAX_PARKED_ORDERS = 50;
    /** Espacement (secondes) des relectures d'une commande « garée ». */
    const PARK_RETRY_SPACING = 3600;
    /** Commandes « garées » relues au plus par passage. */
    const MAX_PARKED_RETRIES_PER_PASS = 10;
    /** Libellé « en attente » : la date d'application de la migration 2.6.10_2.6.11 (référence « avant la 2.6.11 ») est introuvable. */
    const REFERENCE_LABEL = 'REFERENCE_DATE';
    /** Libellé « en attente » : des lectures Shopify échouent depuis plus de STALL_SECONDS pour une expédition déjà supprimée. */
    const STALLED_LABEL = 'SHOPIFY_STALLED';
    /** Préfixe des libellés « en attente : cause d'environnement corrigible » (module Expédition, droit, entrepôt). */
    const CAUSE_PREFIX = 'CAUSE:';
    /** 2.6.13 (AC6bis) : clé de l'instantané d'une ligne `detected` retenue avant suppression : début STABLE de la retenue (escalade à 7 jours). */
    const HOLD_SINCE_KEY = 'stock_hold_since';
    /** 2.6.13 (AC10) : une ligne `failed` reclassée sans manque prouvé n'est reclassée qu'UNE fois (pas de boucle si le cœur refuse encore pour un autre motif). */
    const RECLASS_DONE_KEY = 'stock_reclass_done';
    /** 2.6.13 (AC6) : message de `verifyRecreated()` pour une expédition validée mais non close sur la règle « à la clôture ». */
    const NOT_CLOSED_PREFIX = 'the recreated shipment is validated but not closed (status ';
    /** Durée maximale (secondes) du travail d'UN passage du CRON : au-delà, la réparation s'arrête proprement et reprend au passage suivant. */
    const DEFAULT_TIME_BUDGET = 120;
    /** Marge (jours) ajoutée à la date d'application de la migration 2.6.10_2.6.11 : fuseaux PHP / base différents ; le modèle du défaut reste décisif. */
    const DATE_MARGIN_DAYS = 1;
    /** Libellé « en attente » quand le réglage PRODUIT_SOUSPRODUITS est inactif alors que des commandes candidates existent. */
    const SETTING_OFF_LABEL = 'PRODUIT_SOUSPRODUITS';
    /** Libellé « en attente » quand la création automatique d'expédition est désactivée (la réparation recrée par le chemin de création normal). */
    const INBOUND_OFF_LABEL = 'AUTO_CREATE_EXPEDITION';
    /** Migration (par entité) qui arme la réparation ; exécutée paresseusement par le CRON si l'activation du module n'a pas eu lieu. */
    const ARMING_MIGRATION = '2.6.11_2.6.12';
    /** 2.6.13 : début du motif du contrôle après réparation quand l'expédition recréée est restée brouillon (le test de classement passe par le MANQUE CALCULÉ, jamais par ce texte) */
    const NOT_VALIDATED_PREFIX = 'the recreated shipment is not validated (status ';
    /** 2.6.13 : jours d'attente de stock au-delà desquels l'écran de santé passe en avertissement */
    const WAITING_STOCK_LONG_DAYS = 7;
    /** 2.6.13 : clé de l'instantané d'une ligne en attente de stock : début de l'attente (timestamp) */
    const WAITING_SINCE_KEY = 'waiting_stock_since';
    /** 2.6.13 : révision de l'analyse ; l'incrémenter relance le balayage de détection de chaque entité au premier passage (`done` redevient `running`, `halted` reste `halted`) */
    const ANALYSIS_REVISION = 1;
    /** 2.6.13 : clé de l'instantané d'une ligne `detected` : décrément du plan corrigé, par `produit|entrepôt` (sert au seul ORDRE de réparation) */
    const PLAN_DECREMENT_KEY = 'plan_decrement';
    /** 2.6.13 (R1) : clé de l'instantané d'une ligne : références en manque de la retenue avant suppression (écran de santé stable d'un passage à l'autre) */
    const HOLD_REFS_KEY = 'stock_hold_refs';
    /** 2.6.13 (R1) : clé de l'instantané d'une ligne : dernier message du cœur à un refus de validation (conservé jusqu'à la raison finale) */
    const CORE_MESSAGE_KEY = 'core_message';
    /** 2.6.13 (R1) : clé de l'instantané d'une ligne en attente d'un produit à lot : horodatage de la prochaine tentative de validation */
    const BATCH_RETRY_KEY = 'batch_retry_at';
    /** 2.6.13 (R1) : espacement des tentatives de validation d'un brouillon dont le manque (produit à lot) ne se calcule pas, en secondes */
    const BATCH_RETRY_SPACING = 21600;
    /** Limite de lecture de la requête Shopify (fulfillments(first: 10), fulfillmentLineItems(first: 50)). */
    const SHOPIFY_FULFILLMENTS_LIMIT = 10;
    const SHOPIFY_LINE_ITEMS_LIMIT = 50;
    /** 2.6.13 (R1) : retour de repairOrder() : la commande est retenue avant toute suppression (cause d'environnement ou stock), elle ne consomme pas le quota du passage */
    const OUTCOME_HELD = 'held';
    /** 2.6.13 (R1) : retour de repairOrder() : la commande a été traitée (réparée, classée, ou lecture en échec) */
    const OUTCOME_WORKED = 'worked';

    /** @var object */
    private $db;
    /** @var int */
    private $entity;
    /** @var object */
    private $user;
    /** @var ExpeditionRepairLedger */
    private $ledger;
    /** @var ShopifyOrderManager|null */
    private $manager = null;
    /** @var object|null */
    private $shopifyApi = null;
    /** @var callable|null Lecteur des fulfillments Shopify (tests : doublure) */
    private $fulfillmentReader = null;
    /** @var int Commandes déjà réparées dans ce passage (toutes boutiques) */
    private $repairedThisPass = 0;
    /** @var int Appels de lecture Shopify de cet objet */
    public $shopifyReads = 0;
    /** @var bool 2.6.13 : la révision d'analyse a été contrôlée pour ce passage */
    private $revisionChecked = false;

    /** @var array<string,int> Compteurs du passage */
    public $counters = array('analyzed' => 0, 'detected' => 0, 'review' => 0, 'repaired' => 0, 'failed' => 0, 'skipped' => 0, 'waiting_stock' => 0);
    /** @var int Boutique de la commande en cours de traitement (0 : chemin historique), transmise au journal d'actions */
    private $currentStoreId = 0;
    /** @var array<int,array> Lectures Shopify de la commande en cours (réutilisées par la recréation) */
    private $readCache = array();
    /** @var string[] Dernières erreurs de recréation (par commande) */
    public $errors = array();
    /** @var float Date limite (microtime) du passage en cours */
    private $deadline = 0.0;
    /** @var int Budget de temps (secondes) d'un passage */
    private $timeBudget = self::DEFAULT_TIME_BUDGET;
    /** @var array<int,int> Boutiques (0 : chemin historique) dont l'API a répondu dans ce passage (état ok ou introuvable, pas une erreur) : timestamp de la dernière réponse */
    private $okReadStores = array();
    /** @var array<string,bool> Causes d'environnement corrigibles rencontrées dans ce passage (module, right, warehouse) */
    private $waitingCauses = array();
    /** @var array<int,bool> R2 : commandes que le planificateur de stock classe bloquées dans le passage (orderedDetectedOrders) */
    private $plannerBlocked = array();
    /** @var callable|null Lecture témoin de la boutique (tests : doublure) : function(): bool */
    private $shopProbe = null;
    /** @var array<int,bool> Résultat de la lecture témoin par boutique, dans ce passage (une seule par boutique et par passage) */
    private $shopProbeResults = array();
    /** @var callable|null Horloge (tests) : rend un timestamp */
    private $clock = null;
    /** @var int Seuil (secondes) d'échecs de lecture avant « à examiner » (tests : valeur courte) */
    private $readErrorWindow = self::READ_ERROR_REVIEW_SECONDS;

    /**
     * @param object                      $db     Connexion
     * @param int                         $entity Entité
     * @param object                      $user   Utilisateur de traitement
     * @param ExpeditionRepairLedger|null $ledger Registre (tests)
     */
    public function __construct($db, $entity, $user, $ledger = null)
    {
        $this->db = $db;
        $this->entity = ((int) $entity) > 0 ? (int) $entity : 1;
        $this->user = $user;
        $this->ledger = $ledger !== null ? $ledger : new ExpeditionRepairLedger($db, $this->entity);
    }

    /**
     * @param  callable $reader function(string $shopifyOrderId): array{state:string,fulfillments:array,message:string,rawFulfillmentCount?:int}
     * @return void
     */
    public function setFulfillmentReader($reader)
    {
        $this->fulfillmentReader = $reader;
    }

    /**
     * @param  callable $probe function(): bool : la boutique répond-elle à une lecture légère (`shop { id }`) ?
     * @return void
     */
    public function setShopProbe($probe)
    {
        $this->shopProbe = $probe;
    }

    /**
     * Lecture témoin, LECTURE SEULE, de la boutique courante (`shop { id }`) : établit que l'API de la boutique répond quand aucune commande n'a
     * été lue avec succès dans ce passage (commande garée relue seule). Une seule lecture par boutique et par passage, résultat mémorisé.
     * Sans lecteur injecté ni API (lecteur de commandes injecté par les tests), aucune lecture : l'API n'est pas jugée joignable.
     *
     * @return bool L'API de la boutique répond avec un identifiant de boutique
     */
    private function shopApiAnswers()
    {
        $storeId = $this->currentStoreId;
        if (isset($this->shopProbeResults[$storeId])) {
            return $this->shopProbeResults[$storeId];
        }
        $answers = false;
        if (is_callable($this->shopProbe)) {
            $answers = (bool) call_user_func($this->shopProbe);
        } elseif (is_object($this->shopifyApi) && !is_callable($this->fulfillmentReader)) {
            $answers = ShopifyFulfillmentFetcher::probeShop($this->shopifyApi);
        }
        $this->shopProbeResults[$storeId] = $answers;
        return $answers;
    }

    /**
     * Contexte de boutique des analyses et recréations faites HORS d'un passage de CRON (tests, reprise ciblée).
     *
     * @param  ShopifyOrderManager $manager    Gestionnaire de commandes de la boutique de la commande
     * @param  object|null         $shopifyApi API de la boutique
     * @return void
     */
    public function setContext($manager, $shopifyApi = null)
    {
        $this->manager = $manager;
        $this->shopifyApi = $shopifyApi;
    }

    /** @return ExpeditionRepairLedger */
    public function getLedger()
    {
        return $this->ledger;
    }

    /**
     * La réparation est-elle à exécuter (armée par la migration et ni terminée ni arrêtée) ?
     *
     * @return bool
     */
    public function isActive()
    {
        $this->applyAnalysisRevision();
        $this->reclassifyStockFailures();
        $state = $this->ledger->getEntityState();
        if ($state === ExpeditionRepairLedger::ENTITY_PENDING || $state === ExpeditionRepairLedger::ENTITY_RUNNING) {
            return true;
        }
        // `halted` (ou `done`) : le disjoncteur n'arrête que la détection et les NOUVELLES suppressions ; la reprise des expéditions DÉJÀ supprimées
        // (lignes `to_recreate` / `recreated`) continue dans tous les états, sinon une expédition supprimée ne serait jamais recréée
        return $state !== null && ($this->hasOpenRecreation() || !empty($this->ordersAwaitingStateRestore(0, true)));
    }

    // =====================================================================================================
    // Mise à jour de l'analyse et reclassement des échecs de stock (2.6.13)
    // =====================================================================================================

    /**
     * AC17 : une analyse corrigée se rejoue. Au premier passage où la révision enregistrée est inférieure à ANALYSIS_REVISION : curseurs et drapeaux
     * « balayé » remis à zéro (jamais le registre ni les compteurs d'erreurs de lecture), entité `done` -> `running` (`halted` reste `halted`).
     * Exécutée AVANT les sorties anticipées de isActive() et runForStore() : sans elle, une entité `done` ne repasserait jamais. Idempotente.
     * Entité jamais armée (état absent) : rien, l'armement enregistrera la révision courante.
     *
     * @return void
     */
    private function applyAnalysisRevision()
    {
        if ($this->revisionChecked) {
            return;
        }
        $state = $this->ledger->getEntityState();
        if ($state === null) {
            return;
        }
        $this->revisionChecked = true;
        $stored = $this->ledger->getAnalysisRevision();
        if ($stored !== null && $stored >= self::ANALYSIS_REVISION) {
            return;
        }
        // R1 : `pending` ne veut pas dire « jamais balayée » (multi-boutiques : une boutique balayée avec l'ANCIENNE analyse, une autre en attente de
        // licence) : seule l'absence de tout groupe balayé dispense du rejeu
        if ($stored === null && $state === ExpeditionRepairLedger::ENTITY_PENDING && !$this->ledger->anySwept()) {
            if (!$this->ledger->setAnalysisRevision(self::ANALYSIS_REVISION)) { // jamais balayée : rien à rejouer
                $this->revisionChecked = false;
                $this->log("KitExpeditionRepair::applyAnalysisRevision - the analysis revision could not be stored, retried at the next pass", LOG_ERR);
            }
            return;
        }
        // R1 : la révision est écrite AVANT la remise à zéro : une écriture impossible ne remet donc JAMAIS le balayage à zéro à chaque passage ;
        // une remise à zéro en échec rend la révision d'avant (rejeu au passage suivant)
        if (!$this->ledger->setAnalysisRevision(self::ANALYSIS_REVISION)) {
            $this->revisionChecked = false;
            $this->log("KitExpeditionRepair::applyAnalysisRevision - the analysis revision could not be stored, sweep NOT restarted, retried at the next pass", LOG_ERR);
            return;
        }
        if (!$this->ledger->resetSweep()) {
            if (!$this->ledger->setAnalysisRevision($stored !== null ? (int) $stored : 0)) {
                // R2 : ni la remise à zéro ni le retour de la révision n'ont abouti (base indisponible) : l'analyse corrigée ne serait jamais rejouée sans trace
                $this->log("KitExpeditionRepair::applyAnalysisRevision - the sweep could not be restarted AND the previous revision could not be restored: the corrected analysis may not be replayed on this installation", LOG_ERR);
            }
            $this->revisionChecked = false;
            return;
        }
        if ($state === ExpeditionRepairLedger::ENTITY_DONE) {
            $this->ledger->setEntityState(ExpeditionRepairLedger::ENTITY_RUNNING);
        }
        $this->log("KitExpeditionRepair::applyAnalysisRevision - analysis revision " . self::ANALYSIS_REVISION . " applied (sweep restarted, ledger untouched)", LOG_INFO);
    }

    /**
     * AC10 : installation DÉJÀ arrêtée par un échec de stock de la 2.6.12 (ligne `failed` dont le motif commence par « post-repair check failed: the recreated
     * shipment is not validated (status 0) »). Sans action du client, sans migration : chaque ligne est reclassée selon l'expédition `new_expedition_id` :
     * (i) absente : `to_recreate` ; (ii) statut >= 1 : `recreated` (le contrôle RÉEL se rejoue) ; (iii) brouillon et manque PROUVÉ : `waiting_stock` ;
     * (iv) brouillon sans manque prouvé : reste `failed` avec un motif qui ne correspond plus (reclassée une seule fois). L'entité `halted` repasse
     * `running` seulement s'il ne reste AUCUNE ligne `failed`. Aucune lecture Shopify. Idempotente : second passage, zéro écriture.
     *
     * @return void
     */
    private function reclassifyStockFailures()
    {
        $prefix = 'post-repair check failed: ' . self::NOT_VALIDATED_PREFIX . '0)';
        $changed = false;
        $rows = $this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_FAILED));
        foreach ($rows as $row) {
            if (strpos((string) $row['reason'], $prefix) !== 0) {
                continue;
            }
            if (strpos((string) $row['reason'], ' (core: ') !== false) {
                continue; // R2 : échec écrit par la 2.6.13 (message du cœur joint) : un vrai refus, jamais rejoué comme une attente de stock
            }
            $orderId = (int) $row['fk_commande'];
            $fulfillmentId = (string) $row['fulfillment_id'];
            $newId = (int) $row['new_expedition_id'];
            if ($newId <= 0 || !$this->expeditionExists($newId)) {
                $this->ledger->upsertRow($orderId, $fulfillmentId, array('state' => ExpeditionRepairLedger::ROW_TO_RECREATE, 'reason' => 'reclassified: the draft no longer exists, shipment to recreate'));
                $changed = true;
                continue;
            }
            $status = $this->expeditionStatusInDb($newId);
            if ($status >= 1) {
                $this->ledger->upsertRow($orderId, $fulfillmentId, array('state' => ExpeditionRepairLedger::ROW_RECREATED, 'reason' => 'reclassified: shipment validated since, check replayed'));
                $changed = true;
                continue;
            }
            // R1 : commande annulée ou repassée en brouillon depuis l'arrêt : le brouillon n'est JAMAIS validé (ni mis en attente de validation)
            $orderStatus = $this->orderStatusInDb($orderId);
            if ($orderStatus === -9) {
                continue; // commande illisible : on ne conclut pas, reprise au passage suivant
            }
            if ($this->orderForbidsValidation($orderStatus)) {
                $this->skipDraftOfDeadOrder($orderId, $fulfillmentId, $orderStatus);
                $changed = true;
                continue;
            }
            $shortage = $this->stockShortageOf($newId);
            if ($shortage['proven']) {
                $context = $this->orderContext($orderId);
                $this->currentStoreId = $context !== null ? (int) $context['storeId'] : 0;
                $this->setWaitingStock($orderId, $fulfillmentId, $newId, $shortage['text']);
                $changed = true;
                continue;
            }
            // Aucun manque prouvé AUJOURD'HUI (le stock est revenu, ou le refus de stock a été levé depuis l'arrêt) : le brouillon est validé par la
            // reprise (même chemin gardé que l'attente). UNE seule fois par ligne (`stock_reclass_done`) : si le cœur refuse encore pour un autre motif,
            // le contrôle classe la ligne `failed` avec le message du cœur et elle n'est plus reclassée (jamais de boucle).
            $snapshot = self::snapshotOf($row);
            $snapshot = is_array($snapshot) ? $snapshot : array();
            if (!empty($snapshot[self::RECLASS_DONE_KEY])) {
                continue;
            }
            $snapshot[self::RECLASS_DONE_KEY] = $this->now();
            $snapshot[self::WAITING_SINCE_KEY] = $this->now();
            $this->ledger->upsertRow($orderId, $fulfillmentId, array('state' => ExpeditionRepairLedger::ROW_WAITING_STOCK, 'old_snapshot' => json_encode($snapshot),
                'reason' => ExpeditionRepairLedger::WAITING_STOCK_REASON_PREFIX . 'validation to retry (no stock shortage proven any more)'));
            $changed = true;
        }
        if ($changed && $this->ledger->getEntityState() === ExpeditionRepairLedger::ENTITY_HALTED
            && empty($this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_FAILED)))
            && $this->knownOpenOrders() <= self::MAX_PROVEN_ORDERS) {
            $this->ledger->setEntityState(ExpeditionRepairLedger::ENTITY_RUNNING);
            $this->log("KitExpeditionRepair::reclassifyStockFailures - stock failures reclassified, repair resumed for entity " . $this->entity, LOG_INFO);
        }
    }

    /** @return bool Des expéditions déjà supprimées attendent leur recréation ou leur vérification */
    private function hasOpenRecreation()
    {
        $rows = $this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_TO_RECREATE, ExpeditionRepairLedger::ROW_RECREATED, ExpeditionRepairLedger::ROW_WAITING_STOCK));
        return !empty($rows);
    }

    /**
     * Arme la réparation de l'entité si la migration `2.6.11_2.6.12` n'a pas tourné (fichiers remplacés sans réactivation du module) : MÊME
     * résultat qu'une activation (table du registre, constante d'état `pending`, historique par entité), une seule fois par entité (l'historique
     * de migration interdit tout second armement, même si la constante d'état a été supprimée à la main).
     *
     * La date de référence « avant la 2.6.11 » est l'application de la migration `2.6.10_2.6.11` : si elle n'est pas enregistrée dans l'entité
     * (montée depuis une version antérieure sans réactivation), elle est exécutée ICI d'abord (même fichier, même historique par entité) ; sans
     * elle la réparation n'est JAMAIS armée (aucun candidat ne serait trouvé et la réparation conclurait « terminée » à tort).
     *
     * Disjoncteur : un armement en échec n'est retenté qu'après 1 h, 6 h puis 24 h (journal ERR à chaque essai, pas à chaque passage) ; l'échec
     * est signalé à l'écran de santé.
     *
     * @return bool true si cet appel a armé la réparation
     */
    public function ensureArmed()
    {
        $referenceOk = $this->ensureReferenceDate();
        $exists = $this->ledger->stateExists();
        if ($exists !== false) {
            return false; // déjà armée, ou lecture impossible : on ne devine rien
        }
        if (!$referenceOk) {
            return false; // jamais armée sans date de référence
        }
        require_once dirname(__FILE__) . '/MigrationManager.class.php';
        $migrations = new MigrationManager($this->db, $this->entity);
        if ($migrations->isMigrationApplied(self::ARMING_MIGRATION)) {
            return false; // la migration a déjà armé (puis fait avancer) la réparation de cette entité
        }
        if ($this->armingBreakerOpen()) {
            return false;
        }
        if (!$this->ledger->tableExists()) {
            $migrations->executeMigration('2.6.12_repairs_table', $this->sqlFile('llx_doli2shop_expedition_repairs.sql'), 0);
            if ($migrations->lastRunSkippedByLock) {
                return false; // création de la table en cours dans un autre processus : reprise au passage suivant
            }
            if (!$this->ledger->tableExists()) {
                $this->recordArmingFailure('registry table missing and could not be created');
                return false;
            }
        }
        $armed = $migrations->executeMigration(self::ARMING_MIGRATION, $this->sqlFile('catchup_2.6.11_2.6.12.sql'), 0);
        if ($migrations->lastRunSkippedByLock) {
            return false; // armement en cours dans un autre processus (activation du module) : reprise au passage suivant
        }
        $this->log("KitExpeditionRepair::ensureArmed - migration " . self::ARMING_MIGRATION . " run by the scheduled task for entity " . $this->entity . " : " . ($armed ? 'armed' : 'FAILED'), $armed ? LOG_INFO : LOG_ERR);
        if ($armed && $this->ledger->stateExists() === true) {
            $this->ledger->clearArmingFailure();
            return true;
        }
        $this->recordArmingFailure('arming migration ' . self::ARMING_MIGRATION . ' did not arm the repair');
        return false;
    }

    /**
     * La date de référence « avant la 2.6.11 » (migration `2.6.10_2.6.11` enregistrée dans l'entité) existe-t-elle ?
     *
     * @return bool
     */
    private function hasReferenceDate()
    {
        $resql = $this->db->query("SELECT 1 AS one FROM " . MAIN_DB_PREFIX . "doli2shop_migrations WHERE migration_version = '" . self::DEFECT_FIX_MIGRATION . "'"
            . " AND entity = " . $this->entity . " AND success = 1 AND applied_date IS NOT NULL LIMIT 1");
        if (!$resql) {
            return false;
        }
        $has = $this->db->fetch_object($resql) ? true : false;
        $this->db->free($resql);
        return $has;
    }

    /**
     * Garantit la date de référence : exécute la migration `2.6.10_2.6.11` de l'entité si elle manque (mêmes prérequis que l'activation).
     *
     * @return bool true si la date de référence existe
     */
    private function ensureReferenceDate()
    {
        if ($this->hasReferenceDate()) {
            return true;
        }
        if ($this->armingBreakerOpen()) {
            return false;
        }
        require_once dirname(__FILE__) . '/MigrationManager.class.php';
        require_once dirname(__FILE__) . '/partialmappingcatchup.class.php';
        $ok = false;
        $prerequisites = PartialMappingCatchup::prerequisiteTablesPresent($this->db);
        if ($prerequisites === true) {
            $migrations = new MigrationManager($this->db, $this->entity);
            // verrou de la migration (par entité, partagé avec l'activation du module) : n'attend pas, un travail planifié ne se bloque pas
            $ok = (bool) $migrations->executeMigration(self::DEFECT_FIX_MIGRATION, $this->sqlFile('catchup_2.6.10_2.6.11.sql'), 0);
            if ($migrations->lastRunSkippedByLock) {
                return false; // exécutée par un autre processus en ce moment : ni échec ni disjoncteur, reprise au passage suivant
            }
            if ($ok && $this->hasReferenceDate()) {
                PartialMappingCatchup::reportAfterSuccessfulRun($this->db, $this->entity);
            }
        }
        if (!$ok || !$this->hasReferenceDate()) {
            $this->recordArmingFailure('reference migration ' . self::DEFECT_FIX_MIGRATION . ' missing and could not be run (core tables ' . ($prerequisites === true ? 'present' : 'missing or unreadable') . ')');
            return false;
        }
        $this->log("KitExpeditionRepair::ensureReferenceDate - migration " . self::DEFECT_FIX_MIGRATION . " run by the scheduled task for entity " . $this->entity, LOG_INFO);
        return true;
    }

    /**
     * @param  string $basename Nom d'un fichier de `sql/`
     * @return string Chemin (point d'appui des tests : fichier de migration introuvable)
     */
    protected function sqlFile($basename)
    {
        return dirname(__FILE__) . '/../sql/' . $basename;
    }

    /** @return bool Le disjoncteur d'armement est ouvert : un essai a échoué trop récemment, aucun nouvel essai pour l'instant */
    private function armingBreakerOpen()
    {
        $failure = $this->ledger->getArmingFailure();
        return $failure !== null && $this->now() < $failure['next'];
    }

    /**
     * @param  string $reason Motif
     * @return void
     */
    private function recordArmingFailure($reason)
    {
        $failure = $this->ledger->getArmingFailure();
        $count = ($failure !== null ? $failure['n'] : 0) + 1;
        $delays = array_map('intval', explode(',', self::ARMING_RETRY_DELAYS));
        $delay = $delays[min($count, count($delays)) - 1];
        $this->ledger->setArmingFailure($count, $this->now() + $delay, $reason);
        $this->log("KitExpeditionRepair::ensureArmed - repair NOT armed (failure " . $count . ") : " . $reason . " ; next attempt in " . $delay . " s, shown on the health screen", LOG_ERR);
    }

    /**
     * @param  callable|null $clock Horloge (tests) : rend un timestamp
     * @return void
     */
    public function setClock($clock)
    {
        $this->clock = $clock;
    }

    /** @return int Timestamp courant */
    private function now()
    {
        $clock = $this->clock;
        return is_callable($clock) ? (int) $clock() : time();
    }

    /**
     * @param  int $seconds Durée d'échecs de lecture avant « à examiner » (tests : valeur courte)
     * @return void
     */
    public function setReadErrorWindow($seconds)
    {
        $this->readErrorWindow = max(0, (int) $seconds);
    }

    /**
     * La création automatique d'expédition est désactivée partout : la réparation (qui recrée par le chemin de création) ne tourne pas ; le
     * signaler à l'écran de santé.
     *
     * @return void
     */
    public function noteInboundDisabled()
    {
        if ($this->ledger->getEntityState() !== null) {
            $this->ledger->setWaitingStores(array(self::INBOUND_OFF_LABEL));
        }
    }

    /**
     * @param  int $seconds Budget de temps d'un passage (tests : valeur courte)
     * @return void
     */
    public function setTimeBudget($seconds)
    {
        $this->timeBudget = max(0, (int) $seconds);
    }

    /** @return bool Le budget de temps du passage est épuisé */
    private function outOfTime()
    {
        return $this->deadline > 0 && microtime(true) >= $this->deadline;
    }

    /**
     * Début d'un passage du CRON : remet à zéro la limite de commandes réparées.
     *
     * @return void
     */
    public function beginPass()
    {
        $this->deadline = microtime(true) + $this->timeBudget;
        $this->repairedThisPass = 0;
        $this->okReadStores = array();
        $this->shopProbeResults = array();
        $this->waitingCauses = array();
        $this->purgeStaleBackups();
        $this->counters = array('analyzed' => 0, 'detected' => 0, 'review' => 0, 'repaired' => 0, 'failed' => 0, 'skipped' => 0, 'waiting_stock' => 0);
    }

    // =====================================================================================================
    // Passage par boutique
    // =====================================================================================================

    /**
     * Exécute la réparation pour les commandes d'une boutique : reprise des commandes à recréer, balayage de détection, puis réparation
     * (état `running` seulement).
     *
     * @param  ShopifyOrderManager $manager     Gestionnaire de commandes de CETTE boutique
     * @param  object|null         $shopifyApi  API de CETTE boutique (null si un lecteur est injecté)
     * @param  int                 $storeId     Boutique (0 : mode sans boutique, toutes les commandes de l'entité)
     * @param  bool                $includeNoStore true : les commandes `fk_store` 0 (chemin historique) sont aussi traitées par cette boutique
     * @param  string[]            $groupKeys   Groupes marqués balayés une fois le balayage terminé ('all', ou id de boutique et '0')
     * @return array<string,int> Compteurs du passage
     */
    public function runForStore($manager, $shopifyApi, $storeId, $includeNoStore, array $groupKeys)
    {
        $this->manager = $manager;
        $this->applyAnalysisRevision();
        $this->reclassifyStockFailures();
        $state = $this->ledger->getEntityState();
        $scanning = ($state === ExpeditionRepairLedger::ENTITY_PENDING || $state === ExpeditionRepairLedger::ENTITY_RUNNING);
        if (!$scanning && ($state === null || (!$this->hasOpenRecreation() && empty($this->ordersAwaitingStateRestore(0, true))))) {
            return $this->counters; // done / halted sans rien à reprendre, ou jamais armée : zéro écriture, zéro appel Shopify
        }
        $this->manager = $manager;
        $this->shopifyApi = $shopifyApi;
        $storeId = (int) $storeId;
        $cursorGroup = $storeId > 0 ? (string) $storeId : 'all';

        // A0. 2.6.13 : reprise des expéditions recréées en BROUILLON faute de stock (lignes `waiting_stock`) : sans lecture Shopify tant que le manque
        // est prouvé ; sinon la ligne repasse `recreated` (ou `to_recreate` si le brouillon a disparu) et l'étape A la contrôle
        // R1 : une reprise qui TENTE la validation compte dans les 5 commandes du passage (une lecture Shopify et des mouvements de stock chacune)
        // R2 : un emplacement reste réservé à une expédition SUPPRIMÉE et pas encore recréée (ligne `to_recreate`) : les reprises d'attente ne le dépensent jamais
        $reserved = !empty($this->ordersOfRows(array(ExpeditionRepairLedger::ROW_TO_RECREATE), $storeId, $includeNoStore)) ? 1 : 0;
        foreach ($this->ordersOfRows(array(ExpeditionRepairLedger::ROW_WAITING_STOCK), $storeId, $includeNoStore) as $orderId) {
            if ($this->repairedThisPass >= self::MAX_ORDERS_PER_PASS - $reserved || $this->outOfTime()) {
                break;
            }
            $this->repairedThisPass += $this->resumeWaitingStockOrder($orderId);
        }
        // A. Reprise : commandes dont les expéditions sont supprimées et pas encore recréées / vérifiées (même hors de la fenêtre du rattrapage,
        // et dans TOUS les états : `halted` n'arrête que les nouvelles suppressions)
        // R2 : les expéditions supprimées (`to_recreate`) d'abord, puis les contrôles (`recreated`)
        $toRecreate = array_values(array_unique(array_merge(
            $this->ordersOfRows(array(ExpeditionRepairLedger::ROW_TO_RECREATE), $storeId, $includeNoStore),
            $this->ordersOfRows(array(ExpeditionRepairLedger::ROW_RECREATED), $storeId, $includeNoStore)
        )));
        foreach ($toRecreate as $orderId) {
            if ($this->repairedThisPass >= self::MAX_ORDERS_PER_PASS || $this->outOfTime()) {
                break;
            }
            $this->repairedThisPass++;
            $this->recreateOrder($orderId);
        }
        // A bis. Commandes dont TOUTES les lignes sont terminales mais dont l'état d'avant n'a pas été rétabli et relu (processus arrêté après la
        // dernière vérification, relecture ou mise à jour en échec) : reprise de la seule restauration, sans lecture Shopify
        foreach ($this->ordersAwaitingStateRestore($storeId, $includeNoStore) as $orderId) {
            if ($this->outOfTime()) {
                break;
            }
            $this->restoreOrderStateWhenDone($orderId);
        }
        $state = $this->ledger->getEntityState();
        if ($state !== ExpeditionRepairLedger::ENTITY_PENDING && $state !== ExpeditionRepairLedger::ENTITY_RUNNING) {
            return $this->counters; // arrêtée (disjoncteur) : plus ni détection ni suppression
        }
        if (!getDolGlobalInt('PRODUIT_SOUSPRODUITS')) {
            return $this->counters; // réglage « produits virtuels » coupé : aucune lecture Shopify, rien supprimé ; signalé par finishPass()
        }

        // B. Balayage de détection (jamais d'écriture autre que le registre)
        if (!$this->ledger->isSwept($cursorGroup) && !$this->outOfTime()) {
            $this->sweep($storeId, $includeNoStore, $cursorGroup, $groupKeys);
        }

        // C. Réparation : seulement pour un groupe dont le balayage est terminé (les boutiques en anomalie ne bloquent pas les autres) et dans
        // l'état running (sous les 100 commandes candidates)
        if ($this->ledger->getEntityState() === ExpeditionRepairLedger::ENTITY_RUNNING && $this->ledger->isSwept($cursorGroup)
            && $this->openProvenOrders() <= self::MAX_PROVEN_ORDERS) {
            // R1 : une commande RETENUE avant suppression (stock, module, droit, entrepôt) ne consomme pas l'un des 5 emplacements de réparation (sinon 5
            // retenues en tête de liste n'ont jamais laissé passer une commande réparable) ; une borne propre limite les analyses, donc les lectures
            // Shopify, du passage
            $examined = 0;
            $orderedIds = $this->orderedDetectedOrders($storeId, $includeNoStore);
            // R2 : une commande dont le plan de décrément est connu et que le planificateur classe bloquée est retenue SANS lecture Shopify (stock et
            // remise lus en base) : elle ne coûte aucune analyse (donc aucune famine au-delà de MAX_ANALYSES_PER_PASS) et elle est toujours comptée
            $heldWithoutRead = array();
            foreach ($orderedIds as $orderId) {
                if ($this->outOfTime()) {
                    break;
                }
                if (isset($this->plannerBlocked[$orderId]) && $this->holdFromRegistry($orderId)) {
                    $heldWithoutRead[$orderId] = true;
                }
            }
            foreach ($orderedIds as $orderId) {
                if ($this->repairedThisPass >= self::MAX_ORDERS_PER_PASS || $examined >= self::MAX_ANALYSES_PER_PASS || $this->outOfTime()) {
                    break;
                }
                if (isset($heldWithoutRead[$orderId])) {
                    continue;
                }
                $examined++;
                if ($this->repairOrder($orderId) !== self::OUTCOME_HELD) {
                    $this->repairedThisPass++;
                }
                if ($this->ledger->getEntityState() === ExpeditionRepairLedger::ENTITY_HALTED) {
                    break;
                }
            }
        }
        return $this->counters;
    }

    /**
     * AC5 : commandes `detected` dans l'ORDRE de réparation par le stock (KitRepairStockPlanner) : une commande à gain non négatif d'abord (sa suppression
     * rend plus de stock que sa recréation n'en prend), les autres dans un ordre faisable (recherche exhaustive jusqu'à 8). Sans lecture Shopify : le
     * décrément corrigé est celui enregistré à la détection, la remise est lue sur l'expédition fausse (encore présente). Une commande sans décrément
     * enregistré, ou un stock illisible : ordre d'origine (numéro). Réglage de refus coupé : planificateur inerte. Les commandes jamais faisables restent
     * dans la liste : repairOrder() les retient AVANT toute suppression (contrôle de stock à jour, cause `stock`).
     *
     * @param  int  $storeId        Boutique
     * @param  bool $includeNoStore Commandes sans boutique incluses
     * @return int[]
     */
    private function orderedDetectedOrders($storeId, $includeNoStore)
    {
        $orderIds = $this->ordersOfRows(array(ExpeditionRepairLedger::ROW_DETECTED), $storeId, $includeNoStore);
        $this->plannerBlocked = array();
        if (count($orderIds) < 2 || !$this->stockRefusalPossible()) {
            return $orderIds;
        }
        $entries = array();
        $keys = array();
        foreach ($orderIds as $orderId) {
            $reversal = array();
            $demand = array();
            $known = true;
            foreach ($this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_DETECTED), $orderId) as $row) {
                $snapshot = self::snapshotOf($row);
                if (!is_array($snapshot) || !isset($snapshot[self::PLAN_DECREMENT_KEY]) || !is_array($snapshot[self::PLAN_DECREMENT_KEY])) {
                    $known = false;
                    break;
                }
                $demand = $this->addMaps($demand, $snapshot[self::PLAN_DECREMENT_KEY]);
                $reversal = $this->addMaps($reversal, $this->reversalOf((int) $row['old_expedition_id'], (int) $row['old_status']));
            }
            $entries[] = array('id' => $orderId, 'reversal' => $known ? $reversal : null, 'demand' => $known ? $demand : null);
            if ($known) {
                $keys = array_merge($keys, array_keys($reversal), array_keys($demand));
            }
        }
        $context = empty($keys) ? null : $this->stockContext($keys);
        if ($context === null) {
            return $orderIds;
        }
        // produits non contrôlés par le cœur (services, non stockables) : hors du calcul
        $exempt = array_flip($context['exempt']);
        foreach ($entries as $index => $entry) {
            foreach (array('reversal', 'demand') as $field) {
                if (is_array($entry[$field])) {
                    foreach (array_keys($entry[$field]) as $key) {
                        $split = ShipmentStockShortage::splitKey($key);
                        if (isset($exempt[$split[0]])) {
                            unset($entries[$index][$field][$key]);
                        }
                    }
                }
            }
        }
        $plan = KitRepairStockPlanner::plan($entries, $context['stock'], true);
        $this->plannerBlocked = array_fill_keys(array_map('intval', array_keys($plan['blocked'])), true);
        return array_values(array_merge($plan['order'], array_keys($plan['blocked'])));
    }

    /**
     * Décrément du plan corrigé d'une expédition à réparer, par `produit|entrepôt` (même fonction que la recréation).
     *
     * @param  object|null $order Commande (lignes chargées)
     * @param  array       $item  Expédition à réparer
     * @return array<string,float>|null null : non calculable (gestionnaire absent, entrepôt non résolu, plan vide)
     */
    private function plannedDecrementOf($order, array $item)
    {
        if (!is_object($order) || $this->manager === null || !method_exists($this->manager, 'stockWarehouseOf') || !$this->stockRefusalPossible()) {
            return null;
        }
        $warehouseId = (int) $this->manager->stockWarehouseOf($order);
        if ($warehouseId <= 0 || empty($item['plan'])) {
            return null;
        }
        return $this->demandOf($this->planDemandLines($order, (array) $item['plan'], $warehouseId));
    }

    /**
     * Fin d'un passage (toutes boutiques traitées) : pending -> running dès qu'un groupe de commandes est entièrement balayé (au plus 100
     * commandes candidates prouvées, sinon halted) ; running -> done seulement quand rien n'est ouvert, qu'aucune boutique n'attend et que le
     * réglage « produits virtuels » est actif. Une boutique en anomalie (licence, flux coupé) n'arrête pas la réparation des autres : elle
     * empêche seulement `done` et est nommée à l'écran de santé.
     *
     * @return string État de l'entité après le passage
     */
    public function finishPass()
    {
        foreach ($this->okReadStores as $okStoreId => $okAt) {
            $this->ledger->noteReadOk((int) $okStoreId, (int) $okAt); // preuve que l'API de CETTE boutique répond : distingue l'échec d'UNE commande d'une panne
        }
        if (!$this->hasReferenceDate()) {
            // jamais « terminée » sans date de référence : aucune commande candidate ne serait trouvée (état armé par un autre chemin que la
            // migration 2.6.10_2.6.11) ; signalé à l'écran de santé, l'état n'avance pas
            $this->ledger->setWaitingStores(array(self::REFERENCE_LABEL));
            return (string) $this->ledger->getEntityState();
        }
        $waiting = $this->unsweptStoreLabels();
        $sweepStarted = $this->ledger->anySwept() || empty($waiting); // au moins un groupe balayé, ou aucune commande candidate nulle part
        $state = $this->ledger->getEntityState();
        $hasOpen = !empty($this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_DETECTED, ExpeditionRepairLedger::ROW_TO_RECREATE, ExpeditionRepairLedger::ROW_RECREATED, ExpeditionRepairLedger::ROW_WAITING_STOCK)))
            || !empty($this->ordersAwaitingStateRestore(0, true)); // jamais `done` tant qu'une commande attend le rétablissement de son état d'avant
        $waiting = $this->withSettingLabel($waiting);
        // R1 : les retenues avant suppression sont lues dans le REGISTRE (pas dans ce qui a été tenté dans ce passage, au plus 5 commandes) : le nombre et
        // l'ancienneté affichés sont les mêmes d'un passage à l'autre, et le libellé ne disparaît pas un passage où aucune commande n'est tentée
        $held = $this->heldStockSummary();
        $causes = array_keys($this->waitingCauses);
        if ($held['orders'] > 0 && !in_array('stock', $causes, true)) {
            $causes[] = 'stock';
        }
        foreach ($causes as $cause) {
            if ($cause === 'stock') {
                if ($held['orders'] <= 0) {
                    continue; // retenue levée dans ce passage (la commande a été réparée) : plus de libellé
                }
                // 2.6.13 : `CAUSE:stock:<commandes retenues>:<jours>:<références>` (nombre de commandes et produits nommés à l'écran de santé)
                $names = $held['names'];
                $shown = array_slice($names, 0, 5);
                $heldDays = $held['since'] > 0 ? max(0, (int) floor(($this->now() - $held['since']) / 86400)) : 0;
                $waiting[] = self::CAUSE_PREFIX . 'stock:' . $held['orders'] . ':' . $heldDays . ':' . implode(', ', $shown) . (count($names) > count($shown) ? ', +' . (count($names) - count($shown)) : '');
                continue;
            }
            $waiting[] = self::CAUSE_PREFIX . $cause; // cause d'environnement corrigible : la réparation attend, elle ne classe rien « à examiner »
        }
        if ($this->hasStalledRecreations()) {
            $waiting[] = self::STALLED_LABEL;
        }
        $this->ledger->setWaitingStores($waiting);
        if (($state === ExpeditionRepairLedger::ENTITY_PENDING || $state === ExpeditionRepairLedger::ENTITY_RUNNING) && $sweepStarted) {
            // Disjoncteur : au plus MAX_PROVEN_ORDERS commandes à réparer dans l'entité (toutes boutiques). Les lignes `verified` ne comptent pas
            // (l'historique réparé ne bloque pas une boutique saine qui revient tard)
            $proven = $this->knownOpenOrders();
            if ($proven > self::MAX_PROVEN_ORDERS) {
                $this->currentStoreId = 0;
                $this->ledger->setEntityState(ExpeditionRepairLedger::ENTITY_HALTED);
                $this->log("KitExpeditionRepair::finishPass - " . $proven . " orders with a proven faulty kit shipment (limit " . self::MAX_PROVEN_ORDERS . "): NO NEW deletion, repair halted, manual review required", LOG_ERR);
                ActionLogger::logOnce($this->db, $this->entity, ActionLogger::TYPE_EXPEDITION_REPAIR_FAILED, null, null, ActionLogger::RESULT_ERROR,
                    'Réparation des expéditions de kits arrêtée : ' . $proven . ' commandes candidates (limite ' . self::MAX_PROVEN_ORDERS . '), aucune nouvelle suppression', $this->storeArgument());
                return ExpeditionRepairLedger::ENTITY_HALTED;
            }
            if ($state === ExpeditionRepairLedger::ENTITY_PENDING && $this->openProvenOrders() <= self::MAX_PROVEN_ORDERS) {
                // les commandes candidates des boutiques pas encore balayées comptent aussi (borne haute) : rien n'est réparé tant que le total
                // possible de l'entité dépasse la limite ; la réparation démarre dès que le balayage de toutes les boutiques le permet
                $this->ledger->setEntityState(ExpeditionRepairLedger::ENTITY_RUNNING);
                $state = ExpeditionRepairLedger::ENTITY_RUNNING;
            }
        }
        if ($state === ExpeditionRepairLedger::ENTITY_RUNNING && empty($waiting) && !$hasOpen && $sweepStarted) {
            $this->ledger->setEntityState(ExpeditionRepairLedger::ENTITY_DONE);
            $this->log("KitExpeditionRepair::finishPass - kit shipments repair DONE for entity " . $this->entity, LOG_INFO);
            $state = ExpeditionRepairLedger::ENTITY_DONE;
        }
        return (string) $state;
    }

    /**
     * Commandes de l'entité dont la réparation reste à faire ou a échoué (hors `verified`, `review`, `skipped`), TOUTES boutiques : lignes du
     * registre des groupes déjà balayés, PLUS (borne haute) les commandes candidates de SQL des groupes pas encore balayés, qui ne sont pas encore
     * dans le registre. C'est ce total, et non celui d'une seule boutique, que le disjoncteur compare à MAX_PROVEN_ORDERS.
     *
     * @return int
     */
    private function openProvenOrders()
    {
        return $this->knownOpenOrders() + $this->unsweptCandidateOrders();
    }

    /**
     * @return int Commandes du registre à réparer ou en échec (hors `verified`) : le total EXACT des groupes balayés. R1 : les commandes dont le brouillon
     *         attend du stock (`waiting_stock`) n'en font PAS partie : leur suppression est faite, leur recréation reprendra seule ; plus de 100 attentes
     *         de stock ne signalent pas un défaut du module et n'arrêtent donc pas l'entité (le disjoncteur compte les défauts à corriger).
     */
    private function knownOpenOrders()
    {
        return $this->ledger->countOrdersInStates(array(
            ExpeditionRepairLedger::ROW_DETECTED, ExpeditionRepairLedger::ROW_TO_RECREATE, ExpeditionRepairLedger::ROW_RECREATED, ExpeditionRepairLedger::ROW_FAILED,
        ));
    }

    /**
     * R1 : retenues avant suppression (faute de stock) lues dans le registre : lignes `detected` dont l'instantané porte le début de la retenue.
     *
     * @return array{orders:int,since:int,names:string[]} commandes retenues, début de la plus ancienne, références en manque (distinctes)
     */
    private function heldStockSummary()
    {
        $orders = array();
        $since = 0;
        $names = array();
        foreach ($this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_DETECTED)) as $row) {
            $snapshot = self::snapshotOf($row);
            if (!is_array($snapshot) || empty($snapshot[self::HOLD_SINCE_KEY])) {
                continue;
            }
            $orders[(int) $row['fk_commande']] = true;
            $rowSince = (int) $snapshot[self::HOLD_SINCE_KEY];
            $since = $since === 0 ? $rowSince : min($since, $rowSince);
            foreach (explode(', ', isset($snapshot[self::HOLD_REFS_KEY]) ? (string) $snapshot[self::HOLD_REFS_KEY] : '') as $ref) {
                if ($ref !== '' && strpos($ref, '+') !== 0) {
                    $names[$ref] = true;
                }
            }
        }
        return array('orders' => count($orders), 'since' => $since, 'names' => array_keys($names));
    }

    /**
     * R2 : retient une commande à réparer SANS lecture Shopify quand le manque de stock est prouvé par les seules données du registre : plan de décrément
     * enregistré à la détection pour CHAQUE ligne, expéditions fausses toujours présentes (remise lue en base), stock réel relu maintenant. Ne supprime jamais
     * rien : une commande non retenue ici passe par repairOrder(), qui relit Shopify avant toute suppression. Rend false (rien d'écrit) dès qu'un élément
     * manque (plan inconnu, expédition disparue, module ou droit absents, commande annulée ou brouillon, verrou pris) : repairOrder() tranche alors.
     *
     * @param  int $orderId Commande
     * @return bool true : retenue (début de la retenue et références écrits, libellé « stock » levé)
     */
    private function holdFromRegistry($orderId)
    {
        $orderId = (int) $orderId;
        if (!$this->stockRefusalPossible() || !getDolGlobalInt('PRODUIT_SOUSPRODUITS') || !$this->isShipmentModuleEnabled()
            || !is_object($this->user) || !$this->user->hasRight('expedition', 'creer') || $this->orderForbidsValidation($this->orderStatusInDb($orderId))) {
            return false;
        }
        $rows = $this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_DETECTED), $orderId);
        if (empty($rows)) {
            return false;
        }
        $demand = array();
        $credit = array();
        $items = array();
        foreach ($rows as $row) {
            $snapshot = self::snapshotOf($row);
            if (!is_array($snapshot) || !isset($snapshot[self::PLAN_DECREMENT_KEY]) || !is_array($snapshot[self::PLAN_DECREMENT_KEY]) || !$this->expeditionExists((int) $row['old_expedition_id'])) {
                return false;
            }
            $demand = $this->addMaps($demand, $snapshot[self::PLAN_DECREMENT_KEY]);
            $credit = $this->addMaps($credit, $this->reversalOf((int) $row['old_expedition_id'], (int) $row['old_status']));
            $items[] = array('fulfillmentId' => (string) $row['fulfillment_id']);
        }
        $shortage = $this->shortageFor($demand, $credit);
        if (!$shortage['proven']) {
            return false;
        }
        $context = $this->orderContext($orderId);
        if ($context === null) {
            return false;
        }
        $this->currentStoreId = (int) $context['storeId'];
        $lockName = 'doli2shop_expedition_order_' . $orderId;
        if (!$this->acquireOrderLock($lockName)) {
            return false;
        }
        try {
            $this->waitingCauses['stock'] = true;
            $order = (object) array('id' => $orderId, 'ref' => $this->orderRefOf($orderId));
            $this->noteStockHold($order, $shortage['text']);
            $this->noteHoldSince($orderId, $items, $shortage['text']);
        } finally {
            $this->releaseOrderLock($lockName);
        }
        return true;
    }

    /**
     * @param  int $orderId Commande
     * @return string Référence (vide si illisible)
     */
    private function orderRefOf($orderId)
    {
        $resql = $this->db->query("SELECT ref FROM " . MAIN_DB_PREFIX . "commande WHERE rowid = " . ((int) $orderId) . " AND entity = " . $this->entity);
        $obj = $resql ? $this->db->fetch_object($resql) : null;
        if ($resql) {
            $this->db->free($resql);
        }
        return $obj ? (string) $obj->ref : '';
    }

    /**
     * Commandes candidates (SQL, sans lecture Shopify) des groupes de boutiques pas encore balayés, hors commandes déjà présentes au registre.
     *
     * @return int
     */
    private function unsweptCandidateOrders()
    {
        if ($this->ledger->isSwept('all')) {
            return 0;
        }
        $resql = $this->db->query("SELECT DISTINCT c.rowid AS order_id, COALESCE(d2s.fk_store, 0) AS store_id FROM " . MAIN_DB_PREFIX . "doli2shop_orders d2s INNER JOIN " . MAIN_DB_PREFIX . "commande c ON c.rowid = d2s.fk_commande"
            . " WHERE d2s.entity = " . $this->entity . " AND " . $this->candidateOrderCondition('c')
            . " AND NOT EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "doli2shop_expedition_repairs kr WHERE kr.entity = " . $this->entity . " AND kr.fk_commande = c.rowid)");
        if (!$resql) {
            return 0;
        }
        $orders = array();
        while ($obj = $this->db->fetch_object($resql)) {
            if (!$this->ledger->isSwept((string) (int) $obj->store_id) && $this->storeCanBeSwept((int) $obj->store_id)) {
                $orders[(int) $obj->order_id] = true;
            }
        }
        $this->db->free($resql);
        return count($orders);
    }

    /**
     * Une boutique supprimée ou désactivée n'est plus balayée par aucun travail planifié : ses commandes ne peuvent pas retenir l'entité
     * indéfiniment (ni dans « en attente de boutique », ni dans le disjoncteur). Le groupe sans boutique (0) et les commandes d'un identifiant
     * inconnu de la table des boutiques sont jugés selon l'existence de la boutique.
     *
     * @param  int $storeId Boutique (0 : chemin historique)
     * @return bool
     */
    private function storeCanBeSwept($storeId)
    {
        if ($storeId <= 0) {
            return true;
        }
        $resql = $this->db->query("SELECT active FROM " . MAIN_DB_PREFIX . "doli2shop_stores WHERE rowid = " . ((int) $storeId) . " AND entity = " . $this->entity);
        if (!$resql) {
            return true; // illisible : on ne conclut pas
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return $obj ? ((int) $obj->active === 1) : false;
    }

    /** @return bool Des expéditions déjà supprimées attendent depuis plus de STALL_SECONDS une lecture Shopify qui échoue */
    private function hasStalledRecreations()
    {
        $stalled = $this->ledger->ordersWithReadErrorsSince($this->now() - self::STALL_SECONDS);
        if (empty($stalled)) {
            return false;
        }
        foreach ($this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_TO_RECREATE, ExpeditionRepairLedger::ROW_RECREATED)) as $row) {
            if (in_array((int) $row['fk_commande'], $stalled, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Ajoute le libellé « réglage Produits virtuels coupé » quand des commandes à kit attendent alors que le réglage est inactif.
     *
     * @param  string[] $labels Libellés des boutiques en attente
     * @return string[]
     */
    private function withSettingLabel(array $labels)
    {
        if (!getDolGlobalInt('PRODUIT_SOUSPRODUITS')) {
            $open = $this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_DETECTED, ExpeditionRepairLedger::ROW_TO_RECREATE, ExpeditionRepairLedger::ROW_RECREATED));
            if (!empty($open) || $this->hasAnyCandidateSql()) {
                $labels[] = self::SETTING_OFF_LABEL;
            }
        }
        return $labels;
    }

    /**
     * Boutiques dont des commandes candidates n'ont pas été balayées (licence, flux entrant désactivé, identifiants) : l'entité ne peut pas conclure.
     *
     * @return string[] Libellés (domaine ou numéro de boutique) ; vide si tout est balayé
     */
    public function unsweptStoreLabels()
    {
        $labels = array();
        if (!$this->hasAnyCandidateSql()) {
            return $labels;
        }
        $sql = "SELECT DISTINCT COALESCE(d2s.fk_store, 0) AS store_id FROM " . MAIN_DB_PREFIX . "doli2shop_orders d2s INNER JOIN " . MAIN_DB_PREFIX . "commande c ON c.rowid = d2s.fk_commande"
            . " WHERE d2s.entity = " . $this->entity . " AND " . $this->candidateOrderCondition('c');
        $resql = $this->db->query($sql);
        if (!$resql) {
            return array('?');
        }
        $groups = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $groups[] = (int) $obj->store_id;
        }
        $this->db->free($resql);
        if ($this->ledger->isSwept('all')) {
            return array();
        }
        foreach ($groups as $storeId) {
            if (!$this->ledger->isSwept((string) $storeId) && $this->storeCanBeSwept($storeId)) {
                $labels[] = $storeId > 0 ? $this->storeLabel($storeId) : 'store#0';
            }
        }
        return $labels;
    }

    /**
     * @param  int $storeId Boutique
     * @return string Domaine de la boutique
     */
    private function storeLabel($storeId)
    {
        $resql = $this->db->query("SELECT shop_domain FROM " . MAIN_DB_PREFIX . "doli2shop_stores WHERE rowid = " . ((int) $storeId));
        $label = 'store#' . ((int) $storeId);
        if ($resql) {
            $obj = $this->db->fetch_object($resql);
            $this->db->free($resql);
            if ($obj && !empty($obj->shop_domain)) {
                $label = (string) $obj->shop_domain;
            }
        }
        return $label;
    }

    /**
     * 2.6.13 : requête UNIQUE du décompte « à examiner » (écran de santé ET diagnostic) : expéditions distinctes ayant une entrée `expedition_repair_review`
     * du journal d'actions SANS entrée `expedition_repair_review_cleared` plus récente (`rowid` supérieur) pour la même expédition. Un « à examiner »
     * levé (l'expédition est reclassée correcte, réparable ou sans défaut) n'est plus compté ; le journal, lui, n'est jamais réécrit.
     *
     * @param  int $entity Entité
     * @return string Fin de requête (` FROM ... WHERE ...`), à faire précéder de `SELECT COUNT(DISTINCT r.object_id) AS nb`
     */
    public static function reviewCountFromWhereSql($entity)
    {
        $table = MAIN_DB_PREFIX . "doli2shop_action_log";
        return " FROM " . $table . " r WHERE r.entity = " . ((int) $entity) . " AND r.action_type = '" . ActionLogger::TYPE_EXPEDITION_REPAIR_REVIEW . "'"
            . " AND NOT EXISTS (SELECT 1 FROM " . $table . " c WHERE c.entity = r.entity AND c.action_type = '" . ActionLogger::TYPE_EXPEDITION_REPAIR_REVIEW_CLEARED . "'"
            . " AND c.object_id <=> r.object_id AND c.object_type <=> r.object_type AND c.rowid > r.rowid)";
    }

    /**
     * Résumé pour l'écran de santé.
     *
     * @return array{state:?string,open:int,review:int,failed:int,unswept:string[],verified:int}
     */
    public function getHealthSummary()
    {
        $counts = $this->ledger->countByState();
        $reviewRows = 0;
        $resql = $this->db->query("SELECT COUNT(DISTINCT r.object_id) AS nb" . self::reviewCountFromWhereSql($this->entity));
        if ($resql) {
            $obj = $this->db->fetch_object($resql);
            $this->db->free($resql);
            $reviewRows = $obj ? (int) $obj->nb : 0;
        }
        return array(
            'state' => $this->ledger->getEntityState(),
            'open' => (int) (($counts['detected'] ?? 0) + ($counts['to_recreate'] ?? 0) + ($counts['recreated'] ?? 0) + ($counts['waiting_stock'] ?? 0)),
            'waiting_stock' => (int) ($counts['waiting_stock'] ?? 0),
            'waiting_stock_days' => 0,
            'waiting_stock_refs' => '',
            'review' => $reviewRows,
            'failed' => (int) ($counts['failed'] ?? 0),
            'verified' => (int) ($counts['verified'] ?? 0),
            'unswept' => $this->withSettingLabel($this->unsweptStoreLabels()),
        );
    }

    /**
     * Résumé de l'écran de santé à partir des LECTURES littérales faites par la page (la page ne passe par aucune méthode d'accès base de cette
     * classe : lecture seule, recensée comme telle par les gardes des écrans). Fonction pure.
     *
     * @param  string|null         $stateValue   Valeur de DOLI2SHOP_KIT_REPAIR_STATE (null : absente)
     * @param  array<string,int>   $countsByState Nombre de lignes du registre par état
     * @param  int                 $reviewCount  Expéditions « à examiner » distinctes du journal d'actions
     * @param  string|null         $waitingValue Valeur de DOLI2SHOP_KIT_REPAIR_WAITING (JSON, null : absente)
     * @param  string|null         $armingValue  Valeur de DOLI2SHOP_KIT_REPAIR_ARMING (JSON, null : absente)
     * @return array{state:?string,open:int,review:int,failed:int,verified:int,unswept:string[],arming:int}
     */
    public static function buildHealthSummary($stateValue, array $countsByState, $reviewCount, $waitingValue, $armingValue = null, $waitingStockDays = 0, $waitingStockRefs = '')
    {
        $arming = json_decode((string) $armingValue, true);
        $waiting = json_decode((string) $waitingValue, true);
        $labels = array();
        if (is_array($waiting)) {
            foreach ($waiting as $label) {
                $labels[] = (string) $label;
            }
        }
        return array(
            'state' => $stateValue === null ? null : (string) $stateValue,
            'open' => (int) (($countsByState['detected'] ?? 0) + ($countsByState['to_recreate'] ?? 0) + ($countsByState['recreated'] ?? 0) + ($countsByState['waiting_stock'] ?? 0)),
            'waiting_stock' => (int) ($countsByState['waiting_stock'] ?? 0),
            'waiting_stock_days' => (int) $waitingStockDays,
            'waiting_stock_refs' => (string) $waitingStockRefs,
            'review' => (int) $reviewCount,
            'failed' => (int) ($countsByState['failed'] ?? 0),
            'verified' => (int) ($countsByState['verified'] ?? 0),
            'unswept' => $labels,
            'arming' => is_array($arming) ? (int) ($arming['n'] ?? 0) : 0,
        );
    }

    /**
     * Collecte (LECTURE SEULE) les lignes de l'écran de santé et du diagnostic pour la réparation : ligne d'état et ligne des refus de la
     * 2.6.11. Partagée par `admin/health.php` et `admin/diagnostic.php`, et exécutée telle quelle par les tests sur une vraie base.
     *
     * @param  object $db     Connexion
     * @param  int    $entity Entité
     * @param  object $langs  Traducteur (`transnoentities`)
     * @return array<int,array{label:string,text:string,status:string}>
     */
    public static function collectHealthChecks($db, $entity, $langs)
    {
        $entity = (int) $entity;
        $checks = array();
        $stateValue = null;
        $waitingValue = null;
        $armingValue = null;
        $result = $db->query("SELECT name, value FROM " . MAIN_DB_PREFIX . "const WHERE entity = " . $entity . " AND name IN ('DOLI2SHOP_KIT_REPAIR_STATE', 'DOLI2SHOP_KIT_REPAIR_WAITING', 'DOLI2SHOP_KIT_REPAIR_ARMING')");
        while ($result && ($constRow = $db->fetch_object($result))) {
            if ($constRow->name === 'DOLI2SHOP_KIT_REPAIR_STATE') {
                $stateValue = (string) $constRow->value;
            } elseif ($constRow->name === 'DOLI2SHOP_KIT_REPAIR_ARMING') {
                $armingValue = (string) $constRow->value;
            } else {
                $waitingValue = (string) $constRow->value;
            }
        }
        $countsByState = array();
        $tableCheck = $db->query("SHOW TABLES LIKE '" . $db->escape(MAIN_DB_PREFIX . 'doli2shop_expedition_repairs') . "'");
        if ($tableCheck && $db->num_rows($tableCheck) > 0) {
            $result = $db->query("SELECT state, COUNT(*) AS nb FROM " . MAIN_DB_PREFIX . "doli2shop_expedition_repairs WHERE entity = " . $entity . " GROUP BY state");
            while ($result && ($stateRow = $db->fetch_object($result))) {
                $countsByState[(string) $stateRow->state] = (int) $stateRow->nb;
            }
        }
        $reviewCount = 0;
        $result = $db->query("SELECT COUNT(DISTINCT r.object_id) AS nb" . self::reviewCountFromWhereSql($entity));
        if ($result && ($reviewRow = $db->fetch_object($result))) {
            $reviewCount = (int) $reviewRow->nb;
        }
        $cronActive = false;
        // la réparation tourne depuis « Rattrapage expéditions manquantes » ou, s'il est désactivé, depuis « Rattrapage des commandes »
        // Actif = `status` 1 ET dans sa période (même règle que ShopifyOrderCatchupCron::isFulfillmentCatchupJobActive()) : un travail dont la date de
        // fin est dépassée, ou dont la date de début est à venir, ne tourne pas
        $nowSql = "'" . $db->idate(dol_now()) . "'";
        $result = $db->query("SELECT status FROM " . MAIN_DB_PREFIX . "cronjob WHERE objectname IN ('ShopifyFulfillmentCatchupCron', 'ShopifyOrderCatchupCron') AND entity = " . $entity
            . " AND status = 1 AND (datestart IS NULL OR datestart <= " . $nowSql . ") AND (dateend IS NULL OR dateend >= " . $nowSql . ")");
        if ($result && $db->fetch_object($result)) {
            $cronActive = true;
        }
        $refusalCount = 0;
        $result = $db->query("SELECT COUNT(*) AS nb FROM " . MAIN_DB_PREFIX . "const WHERE entity = " . $entity . " AND name LIKE 'DOLI2SHOP\\_EXPEDITION\\_REFUSED\\_%'");
        if ($result && ($refusalRow = $db->fetch_object($result))) {
            $refusalCount = (int) $refusalRow->nb;
        }
        $waitingStockDays = 0;
        $waitingStockRefs = '';
        if (!empty($countsByState['waiting_stock'])) {
            // lecture seule : début d'attente le plus ancien (instantané) et références des produits en manque (motifs des lignes)
            $oldest = 0;
            $names = array();
            $result = $db->query("SELECT reason, old_snapshot FROM " . MAIN_DB_PREFIX . "doli2shop_expedition_repairs WHERE entity = " . $entity . " AND state = 'waiting_stock' ORDER BY rowid ASC LIMIT 200");
            while ($result && ($waitRow = $db->fetch_object($result))) {
                $snap = json_decode((string) $waitRow->old_snapshot, true);
                $since = is_array($snap) && !empty($snap[self::WAITING_SINCE_KEY]) ? (int) $snap[self::WAITING_SINCE_KEY] : 0;
                if ($since > 0 && ($oldest === 0 || $since < $oldest)) {
                    $oldest = $since;
                }
                $text = (string) $waitRow->reason;
                if (strpos($text, ExpeditionRepairLedger::WAITING_STOCK_REASON_PREFIX) === 0) {
                    foreach (explode(', ', substr($text, strlen(ExpeditionRepairLedger::WAITING_STOCK_REASON_PREFIX))) as $name) {
                        if ($name !== '' && strpos($name, '+') !== 0) {
                            $names[$name] = true;
                        }
                    }
                }
            }
            $waitingStockDays = $oldest > 0 ? (int) floor((dol_now() - $oldest) / 86400) : 0;
            $shown = array_slice(array_keys($names), 0, 5);
            $waitingStockRefs = implode(', ', $shown) . (count($names) > count($shown) ? ', +' . (count($names) - count($shown)) : '');
        }
        $line = self::describeHealth(self::buildHealthSummary($stateValue, $countsByState, $reviewCount, $waitingValue, $armingValue, $waitingStockDays, $waitingStockRefs), $cronActive);
        if ($line !== null) {
            $checks[] = array('label' => $langs->transnoentities('DiagKitRepairLabel'), 'text' => $langs->transnoentities($line['key'], ...$line['args']), 'status' => $line['status']);
        }
        // Expéditions refusées par la 2.6.11 (lignes écrites incohérentes) : jamais recréées automatiquement, donc listées « à examiner »
        $refusalLine = self::describeRefusals($refusalCount);
        if ($refusalLine !== null) {
            $checks[] = array('label' => $langs->transnoentities('DiagKitRepairRefusalsLabel'), 'text' => $langs->transnoentities($refusalLine['key'], ...$refusalLine['args']), 'status' => $refusalLine['status']);
        }
        return $checks;
    }

    /**
     * Ligne de l'écran de santé : choisit la gravité et la clé de traduction (fonction pure, rendue par admin/health.php).
     *
     * @param  array{state:?string,open:int,review:int,failed:int,verified:int,unswept:string[]} $summary Retour de {@see getHealthSummary()}
     * @param  bool                                                                              $cronJobActive La tâche planifiée « Rattrapage expéditions manquantes » est active
     * @return array{status:string,key:string,args:array}|null null : réparation jamais armée (aucune ligne à afficher)
     */
    public static function describeHealth(array $summary, $cronJobActive)
    {
        $line = self::describeHealthRaw($summary, $cronJobActive);
        if ($line !== null) {
            $neutral = array();
            foreach ($line['args'] as $arg) {
                $neutral[] = doli2shopTransParam($arg); // paramètres destinés à trans() : inertes (libellés de boutique)
            }
            $line['args'] = $neutral;
        }
        return $line;
    }

    /**
     * Ligne de l'écran de santé pour les refus mémorisés de la 2.6.11 (un refus = une expédition que le module a refusé de créer ou de valider
     * parce que les lignes écrites par le cœur divergeaient du plan ; jamais recréée automatiquement).
     *
     * @param  int $refusalCount Refus mémorisés de l'entité
     * @return array{status:string,key:string,args:array}|null null : aucun refus
     */
    public static function describeRefusals($refusalCount)
    {
        if ((int) $refusalCount <= 0) {
            return null;
        }
        return array('status' => 'warning', 'key' => 'DiagKitRepairRefusals', 'args' => array((int) $refusalCount));
    }

    /**
     * @param  array $summary       Résumé
     * @param  bool  $cronJobActive Travail planifié actif
     * @return array{status:string,key:string,args:array}|null Arguments NON neutralisés
     */
    private static function describeHealthRaw(array $summary, $cronJobActive)
    {
        $state = $summary['state'];
        if ($state === null) {
            if (!empty($summary['arming'])) {
                // armement en échec (disjoncteur) : jamais d'ERR sans fin dans le journal, mais un signal ici
                return array('status' => 'warning', 'key' => 'DiagKitRepairArmingFailed', 'args' => array((int) $summary['arming']));
            }
            return null;
        }
        if (!empty($summary['waiting_stock']) && (int) $summary['failed'] === 0 && $state !== ExpeditionRepairLedger::ENTITY_HALTED
            && in_array(self::CAUSE_PREFIX . 'shopify', (array) $summary['unswept'], true)) {
            // R2 : la reprise attend une relecture de Shopify (illisible), pas du stock : la cause est nommée
            return array('status' => 'warning', 'key' => 'DiagKitRepairWaitShopify', 'args' => array((int) $summary['waiting_stock']));
        }
        if (!empty($summary['waiting_stock']) && (int) $summary['failed'] === 0 && $state !== ExpeditionRepairLedger::ENTITY_HALTED) {
            // 2.6.13 : expéditions recréées laissées en brouillon faute de stock : une attente, pas une erreur ; au-delà de WAITING_STOCK_LONG_DAYS
            // jours, l'écran le dit (le stock ne revient pas seul : réception, réglage « stock négatif » ou inventaire)
            if ((int) ($summary['waiting_stock_days'] ?? 0) >= self::WAITING_STOCK_LONG_DAYS) {
                return array('status' => 'error', 'key' => 'DiagKitRepairWaitStockLong', 'args' => array((int) $summary['waiting_stock'], (int) $summary['waiting_stock_days'], (string) ($summary['waiting_stock_refs'] ?? '')));
            }
            return array('status' => 'warning', 'key' => 'DiagKitRepairWaitStock', 'args' => array((int) $summary['waiting_stock'], (string) ($summary['waiting_stock_refs'] ?? '')));
        }
        if ($state === ExpeditionRepairLedger::ENTITY_HALTED) {
            return array('status' => 'error', 'key' => 'DiagKitRepairHalted', 'args' => array((int) $summary['review'], (int) $summary['failed']));
        }
        if ((int) $summary['failed'] > 0) {
            return array('status' => 'error', 'key' => 'DiagKitRepairFailed', 'args' => array((int) $summary['failed']));
        }
        if (($state === ExpeditionRepairLedger::ENTITY_PENDING || $state === ExpeditionRepairLedger::ENTITY_RUNNING) && !$cronJobActive) {
            return array('status' => 'warning', 'key' => 'DiagKitRepairCronInactive', 'args' => array());
        }
        if (in_array(self::INBOUND_OFF_LABEL, (array) $summary['unswept'], true) && $state !== ExpeditionRepairLedger::ENTITY_DONE) {
            return array('status' => 'warning', 'key' => 'DiagKitRepairInboundOff', 'args' => array());
        }
        if (in_array(self::SETTING_OFF_LABEL, (array) $summary['unswept'], true) && $state !== ExpeditionRepairLedger::ENTITY_DONE) {
            // réglage « produits virtuels » coupé alors que des commandes à kit attendent : jamais « terminée, 0 réparée » en silence
            return array('status' => 'warning', 'key' => 'DiagKitRepairSettingOff', 'args' => array());
        }
        foreach ((array) $summary['unswept'] as $label) {
            if (strpos((string) $label, self::CAUSE_PREFIX . 'stock:') === 0 && $state !== ExpeditionRepairLedger::ENTITY_DONE) {
                $parts = explode(':', (string) $label, 5); // CAUSE : stock : <commandes> : <jours de retenue> : <références>
                $heldDays = (int) ($parts[3] ?? 0);
                if ($heldDays >= self::WAITING_STOCK_LONG_DAYS) {
                    return array('status' => 'error', 'key' => 'DiagKitRepairWaitStockBeforeLong', 'args' => array((int) ($parts[2] ?? 0), $heldDays, isset($parts[4]) ? $parts[4] : ''));
                }
                return array('status' => 'warning', 'key' => 'DiagKitRepairWaitStockBefore', 'args' => array((int) ($parts[2] ?? 0), isset($parts[4]) ? $parts[4] : ''));
            }
        }
        if ($state !== ExpeditionRepairLedger::ENTITY_DONE) {
            $unswept = (array) $summary['unswept'];
            foreach (array(self::REFERENCE_LABEL => 'DiagKitRepairReferenceMissing', self::STALLED_LABEL => 'DiagKitRepairShopifyStalled',
                self::CAUSE_PREFIX . 'module' => 'DiagKitRepairWaitModule', self::CAUSE_PREFIX . 'right' => 'DiagKitRepairWaitRight',
                self::CAUSE_PREFIX . 'warehouse' => 'DiagKitRepairWaitWarehouse') as $label => $key) {
                if (in_array($label, $unswept, true)) {
                    return array('status' => 'warning', 'key' => $key, 'args' => array());
                }
            }
        }
        if (!empty($summary['unswept']) && $state !== ExpeditionRepairLedger::ENTITY_DONE) {
            return array('status' => 'warning', 'key' => 'DiagKitRepairWaitingStores', 'args' => array(implode(', ', $summary['unswept'])));
        }
        if ((int) $summary['review'] > 0) {
            return array('status' => 'warning', 'key' => 'DiagKitRepairReview', 'args' => array((int) $summary['review']));
        }
        if ($state === ExpeditionRepairLedger::ENTITY_PENDING) {
            return array('status' => 'info', 'key' => 'DiagKitRepairPending', 'args' => array());
        }
        if ($state === ExpeditionRepairLedger::ENTITY_RUNNING) {
            return array('status' => 'info', 'key' => 'DiagKitRepairRunning', 'args' => array((int) $summary['open']));
        }
        return array('status' => 'success', 'key' => 'DiagKitRepairDone', 'args' => array((int) $summary['verified']));
    }

    // =====================================================================================================
    // Balayage de détection
    // =====================================================================================================

    /**
     * @param  int      $storeId        Boutique (0 : toutes)
     * @param  bool     $includeNoStore Commandes fk_store 0 incluses
     * @param  string   $cursorGroup    Groupe du curseur
     * @param  string[] $groupKeys      Groupes marqués balayés en fin de balayage
     * @return void
     */
    private function sweep($storeId, $includeNoStore, $cursorGroup, array $groupKeys)
    {
        $cursor = $this->ledger->getCursor($cursorGroup);
        $storeSql = $storeId > 0
            ? " AND (d2s.fk_store = " . $storeId . ($includeNoStore ? " OR d2s.fk_store = 0 OR d2s.fk_store IS NULL" : "") . ")"
            : "";
        $sql = "SELECT DISTINCT c.rowid AS order_id, d2s.shopifyOrderId, d2s.dolOrderFulfillment, d2s.fk_store FROM " . MAIN_DB_PREFIX . "doli2shop_orders d2s"
            . " INNER JOIN " . MAIN_DB_PREFIX . "commande c ON c.rowid = d2s.fk_commande"
            . " WHERE d2s.entity = " . $this->entity . $storeSql . " AND c.rowid > " . ((int) $cursor) . " AND " . $this->candidateOrderCondition('c')
            . " ORDER BY c.rowid ASC LIMIT " . (self::MAX_ANALYSES_PER_PASS + 1);
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("KitExpeditionRepair::sweep - SQL error: " . $this->db->lasterror(), LOG_ERR);
            return;
        }
        $orders = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $orders[] = $obj;
        }
        $this->db->free($resql);
        $complete = count($orders) <= self::MAX_ANALYSES_PER_PASS;
        $orders = array_slice($orders, 0, self::MAX_ANALYSES_PER_PASS);
        $lastOk = $cursor;
        $blocked = false; // une commande dont la lecture échoue (récemment) : le curseur ne la dépasse pas (reprise au passage suivant), mais les suivantes sont analysées
        $consecutiveFailures = 0;
        $stopped = false;
        foreach ($orders as $order) {
            if ($this->outOfTime()) {
                $complete = false; // budget de temps épuisé : reprise au passage suivant, curseur sur la dernière commande analysée
                break;
            }
            $outcome = $this->sweepOrder($order, $consecutiveFailures);
            if ($outcome === 'stop') {
                $complete = false;
                $stopped = true;
                break;
            }
            if ($outcome === 'blocked') {
                $blocked = true;
                $complete = false;
                continue;
            }
            if (!$blocked) {
                // `ok`, `review` ou `parked` : le curseur dépasse la commande (une commande « garée » est relue à part, jamais perdue)
                $lastOk = (int) $order->order_id;
            }
        }
        if (!$stopped && !$this->outOfTime()) {
            $this->retryParkedOrders($storeSql, $storeId, $includeNoStore);
        }
        if ($lastOk !== $cursor) {
            $this->ledger->setCursor($cursorGroup, $lastOk);
        }
        // un groupe n'est « balayé » que si plus aucune de ses commandes n'attend une relecture (commande garée)
        if ($complete && !$stopped && empty($this->parkedOrdersOfGroup($storeSql, $storeId, $includeNoStore))) {
            foreach ($groupKeys as $key) {
                $this->ledger->markSwept((string) $key);
            }
        }
    }

    /**
     * Analyse d'UNE commande du balayage (ou de la relecture des commandes garées) : enregistre les expéditions faussées détectées, ou compte
     * l'échec de lecture Shopify.
     *
     * Rend `ok` (analysée), `review` (échec PROPRE à la commande, prouvé : « à examiner », plus relue), `parked` (échecs répétés : le curseur la
     * dépasse, elle est relue à part, espacée), `blocked` (échec récent : le curseur ne la dépasse pas) ou `stop` (panne générale probable ou
     * compteur illisible : le passage s'arrête, rien n'est classé).
     *
     * Panne GÉNÉRALE (aucune lecture réussie dans ce passage POUR CETTE BOUTIQUE) : le passage s'arrête après OUTAGE_FAILURES échecs récents,
     * sans rien classer. Échec propre à UNE commande (l'API de la boutique répond pour les autres) : « à examiner » après READ_ERROR_REVIEW_SECONDS
     * d'échecs prouvés, jamais sur un nombre de passages.
     *
     * @param  object $order                Ligne du balayage (order_id, shopifyOrderId, dolOrderFulfillment, fk_store)
     * @param  int    $consecutiveFailures  Échecs récents consécutifs du passage (modifié)
     * @return string ok|review|parked|blocked|stop
     */
    private function sweepOrder($order, &$consecutiveFailures)
    {
        $orderId = (int) $order->order_id;
        $this->currentStoreId = (int) $order->fk_store;
        $analysis = $this->analyzeOrder($orderId, (string) $order->shopifyOrderId, (string) $order->dolOrderFulfillment);
        $this->counters['analyzed']++;
        if ($analysis['status'] === 'error') {
            $verdict = $this->noteReadFailure($orderId);
            if ($verdict === 'review') {
                $this->logReviewForOrder($orderId, 'not verifiable: Shopify read failing for more than ' . $this->readErrorWindow . ' s while the API answers for other orders (' . implode('; ', $analysis['messages']) . ')');
                $this->ledger->clearReadErrors($orderId); // classée : plus relue, plus de compteur
                return 'review';
            }
            if ($verdict === 'unwritable') {
                return 'stop';
            }
            $info = $this->ledger->getReadErrorInfo($orderId);
            if ($info !== null && $info['n'] >= self::PARK_AFTER_FAILURES && $this->ledger->countReadErrors() <= self::MAX_PARKED_ORDERS) {
                return 'parked'; // échecs répétés sur plusieurs passages : une commande qui ne se lit pas ne bloque pas les suivantes
            }
            $consecutiveFailures++;
            if (!isset($this->okReadStores[$this->currentStoreId]) && $consecutiveFailures >= self::OUTAGE_FAILURES) {
                return 'stop';
            }
            return 'blocked';
        }
        $consecutiveFailures = 0;
        $this->ledger->clearReadErrors($orderId); // lecture réussie : l'échec n'était pas permanent
        if ($analysis['status'] === 'repairable') {
            foreach ($analysis['items'] as $item) {
                $existing = $this->ledger->findRow($orderId, $item['fulfillmentId']);
                if ($existing && !in_array($existing['state'], array(ExpeditionRepairLedger::ROW_DETECTED, ExpeditionRepairLedger::ROW_SKIPPED), true)) {
                    continue; // un état terminal ou en cours (failed, review, verified, to_recreate...) n'est jamais rétrogradé par le balayage
                }
                if ($existing && $existing['state'] === ExpeditionRepairLedger::ROW_SKIPPED && strpos((string) $existing['reason'], ExpeditionRepairLedger::DRAFT_REVIEW_REASON_PREFIX) === 0) {
                    continue; // R2 : une ligne dont le brouillon ne doit pas être validé (commande annulée ou repassée en brouillon) n'est jamais remise `detected` par un balayage rejoué
                }
                $fields = array(
                    'fk_store' => (int) $order->fk_store, 'old_expedition_id' => $item['expeditionId'], 'old_expedition_ref' => $item['ref'],
                    'old_status' => $item['status'], 'state' => ExpeditionRepairLedger::ROW_DETECTED, 'reason' => $item['kind'],
                );
                $decrement = $this->plannedDecrementOf($analysis['order'], $item);
                if ($decrement !== null) {
                    // ordre de réparation (AC5), jamais lu pour supprimer ; R1 : FUSIONNÉ avec l'instantané existant (le début de la retenue, déjà posé,
                    // ne doit pas être perdu par un nouveau balayage : l'escalade des 7 jours repartirait de zéro)
                    $existingSnapshot = ($existing && $existing['state'] === ExpeditionRepairLedger::ROW_DETECTED) ? self::snapshotOf($existing) : null; // une ligne `skipped` repart d'un instantané neuf
                    $merged = is_array($existingSnapshot) ? $existingSnapshot : array();
                    $merged[self::PLAN_DECREMENT_KEY] = $decrement;
                    $fields['old_snapshot'] = json_encode($merged);
                }
                $this->ledger->upsertRow($orderId, $item['fulfillmentId'], $fields);
                $this->counters['detected']++;
            }
        }
        return 'ok';
    }

    /**
     * Commandes « garées » (échecs de lecture répétés) de ce groupe de boutiques qui sont encore des candidates : [ligne du balayage, informations d'échec].
     * Les commandes garées qui ne sont plus candidates (annulées, expédition supprimée à la main) perdent leur compteur.
     *
     * @param  string $storeSql        Filtre de boutique du balayage (` AND (...)`, vide : toutes)
     * @param  int    $storeId         Boutique (0 : toutes)
     * @param  bool   $includeNoStore  Commandes fk_store 0 incluses
     * @return array<int,array{row:object,info:array}> Par commande
     */
    private function parkedOrdersOfGroup($storeSql, $storeId, $includeNoStore)
    {
        $parked = $this->ledger->ordersWithReadErrorCount(self::PARK_AFTER_FAILURES);
        if (empty($parked)) {
            return array();
        }
        $resql = $this->db->query("SELECT DISTINCT c.rowid AS order_id, d2s.shopifyOrderId, d2s.dolOrderFulfillment, d2s.fk_store FROM " . MAIN_DB_PREFIX . "doli2shop_orders d2s"
            . " INNER JOIN " . MAIN_DB_PREFIX . "commande c ON c.rowid = d2s.fk_commande"
            . " WHERE d2s.entity = " . $this->entity . " AND c.rowid IN (" . implode(',', array_map('intval', array_keys($parked))) . ") AND " . $this->candidateOrderCondition('c'));
        if (!$resql) {
            return array();
        }
        $found = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $found[(int) $obj->order_id] = $obj;
        }
        $this->db->free($resql);
        $result = array();
        foreach ($parked as $orderId => $info) {
            if (!isset($found[$orderId])) {
                $this->ledger->clearReadErrors($orderId); // plus candidate : le compteur n'a plus d'objet
                continue;
            }
            $rowStore = (int) $found[$orderId]->fk_store;
            if ($storeId > 0 && $rowStore !== $storeId && !($includeNoStore && $rowStore === 0)) {
                continue; // une autre boutique
            }
            $result[$orderId] = array('row' => $found[$orderId], 'info' => $info);
        }
        return $result;
    }

    /**
     * Relit, à part et espacées (PARK_RETRY_SPACING), les commandes garées du groupe : MAX_PARKED_RETRIES_PER_PASS au plus par passage. Une lecture
     * réussie les analyse normalement ; une preuve d'échec propre à la commande (24 h, l'API de la boutique répond) les classe « à examiner ».
     *
     * @param  string $storeSql       Filtre de boutique du balayage
     * @param  int    $storeId        Boutique (0 : toutes)
     * @param  bool   $includeNoStore Commandes fk_store 0 incluses
     * @return void
     */
    private function retryParkedOrders($storeSql, $storeId, $includeNoStore)
    {
        $due = 0;
        $unused = 0;
        foreach ($this->parkedOrdersOfGroup($storeSql, $storeId, $includeNoStore) as $entry) {
            if ($due >= self::MAX_PARKED_RETRIES_PER_PASS || $this->outOfTime()) {
                return;
            }
            if ($this->now() - $entry['info']['last'] < self::PARK_RETRY_SPACING) {
                continue;
            }
            $due++;
            $this->sweepOrder($entry['row'], $unused);
        }
    }

    /**
     * Entrée « à examiner » pour une commande (sans expédition précise : l'objet du journal est la commande).
     *
     * @param  int    $orderId Commande
     * @param  string $message Motif
     * @return void
     */
    private function logReviewForOrder($orderId, $message)
    {
        $this->counters['review']++;
        ActionLogger::logOnce($this->db, $this->entity, ActionLogger::TYPE_EXPEDITION_REPAIR_REVIEW, 'commande', (int) $orderId, ActionLogger::RESULT_SKIPPED,
            'Commande #' . (int) $orderId . ' : ' . $message, $this->storeArgument());
        $this->log("KitExpeditionRepair - order #" . (int) $orderId . " : " . $message . " : left untouched, to be examined", LOG_WARNING);
    }

    /**
     * Condition SQL (sur l'alias de la commande) : commande non annulée qui porte au moins une ligne dont le produit a des composants, ET au
     * moins une expédition du module (note `[Doli2Shop] Auto-created`) créée avant l'application de la migration 2.6.10_2.6.11.
     *
     * @param  string $alias Alias de `commande`
     * @return string
     */
    private function candidateOrderCondition($alias)
    {
        return $alias . ".fk_statut <> -1"
            . " AND EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "commandedet kcd INNER JOIN " . MAIN_DB_PREFIX . "product_association kpa ON kpa.fk_product_pere = kcd.fk_product"
            . "   WHERE kcd.fk_commande = " . $alias . ".rowid)"
            . " AND EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "element_element kee INNER JOIN " . MAIN_DB_PREFIX . "expedition ke ON ke.rowid = kee.fk_target"
            . "   WHERE kee.sourcetype = 'commande' AND kee.fk_source = " . $alias . ".rowid AND kee.targettype = 'shipping' AND ke.entity = " . $this->entity
            . "   AND ke.note_private LIKE '" . $this->db->escape(doli2shopEscapeForLike($this->db, ExpeditionAdoption::NOTE_PREFIX_CREATED)) . "%'"
            . "   AND ke.date_creation <= " . $this->appliedDateSubquery() . ")";
    }

    /**
     * Sous-requête de la date limite « avant la 2.6.11 » : date d'application de la migration 2.6.10_2.6.11 de l'entité, PLUS une marge d'un jour
     * (`date_creation` est écrite dans le fuseau PHP de Dolibarr, `applied_date` par NOW() du SGBD : les deux peuvent différer de plusieurs
     * heures). La marge ne supprime rien à elle seule : une expédition créée par le code corrigé est classée « correcte » par le modèle du défaut
     * (lignes écrites = plan) et reste intacte. NULL si la migration est absente : aucune comparaison vraie.
     *
     * @return string
     */
    private function appliedDateSubquery()
    {
        return "DATE_ADD((SELECT mg.applied_date FROM " . MAIN_DB_PREFIX . "doli2shop_migrations mg WHERE mg.migration_version = '" . self::DEFECT_FIX_MIGRATION . "'"
            . " AND mg.entity = " . $this->entity . " AND mg.success = 1 LIMIT 1), INTERVAL " . (int) self::DATE_MARGIN_DAYS . " DAY)";
    }

    /** @return bool Au moins une commande candidate dans l'entité */
    private function hasAnyCandidateSql()
    {
        $resql = $this->db->query("SELECT 1 AS one FROM " . MAIN_DB_PREFIX . "doli2shop_orders d2s INNER JOIN " . MAIN_DB_PREFIX . "commande c ON c.rowid = d2s.fk_commande"
            . " WHERE d2s.entity = " . $this->entity . " AND " . $this->candidateOrderCondition('c') . " LIMIT 1");
        if (!$resql) {
            return true; // illisible : on ne conclut pas
        }
        $has = $this->db->fetch_object($resql) ? true : false;
        $this->db->free($resql);
        return $has;
    }

    // =====================================================================================================
    // Détection d'une commande
    // =====================================================================================================

    /**
     * Analyse d'une commande : classe CHAQUE expédition du module créée avant la 2.6.11. Aucune écriture hors journal d'actions (`logOnce`).
     *
     * Statut rendu : `nothing` (rien à réparer, rien d'anormal) ; `repairable` (au moins une expédition faussée prouvée ET aucune expédition
     * « à examiner » : `items` liste toutes les expéditions à réparer de la commande) ; `review` (à examiner : toute la commande est sautée) ;
     * `unverifiable` (lecture Shopify tronquée, fulfillment absent ou annulé, ligne non résolue : commande sautée) ; `error` (lecture Shopify
     * en échec : aucune écriture, reprise au passage suivant).
     *
     * @param  int    $orderId            Commande Dolibarr
     * @param  string $shopifyOrderId     Identifiant Shopify de la commande
     * @param  string $fulfillmentStatus  `dolOrderFulfillment`
     * @return array{status:string,items:array<int,array<string,mixed>>,messages:string[],order:?object,fulfillments:array,isPartial:bool,linesFromFulfillment:bool}
     */
    public function analyzeOrder($orderId, $shopifyOrderId, $fulfillmentStatus)
    {
        $result = array('status' => 'nothing', 'items' => array(), 'messages' => array(), 'order' => null, 'fulfillments' => array(), 'isPartial' => false, 'linesFromFulfillment' => false);
        $orderId = (int) $orderId;
        if (!getDolGlobalInt('PRODUIT_SOUSPRODUITS')) {
            return $result; // condition nécessaire du défaut
        }
        $candidates = $this->loadCandidateExpeditions($orderId);
        if (empty($candidates)) {
            return $result;
        }
        $order = new Commande($this->db);
        if ($order->fetch($orderId) <= 0 || (int) $order->statut === Commande::STATUS_CANCELED) {
            return $result;
        }
        $order->fetch_lines();
        $kitProductIds = $this->kitProductIdsOfOrder($order);
        if (empty($kitProductIds)) {
            return $result;
        }
        $result['order'] = $order;

        $read = $this->readFulfillmentsOf($orderId, $shopifyOrderId);
        if ($read['state'] === ShopifyFulfillmentFetcher::STATE_ERROR) {
            $result['status'] = 'error';
            $result['messages'][] = 'Shopify read failed: ' . $read['message'];
            return $result;
        }
        if ($read['state'] !== ShopifyFulfillmentFetcher::STATE_OK) {
            return $this->unverifiable($result, $order, $candidates, 'order not found at Shopify');
        }
        $rawCount = isset($read['rawFulfillmentCount']) ? (int) $read['rawFulfillmentCount'] : count($read['fulfillments']);
        if ($rawCount >= self::SHOPIFY_FULFILLMENTS_LIMIT) {
            return $this->unverifiable($result, $order, $candidates, 'Shopify read truncated (' . $rawCount . ' fulfillments including cancelled, limit ' . self::SHOPIFY_FULFILLMENTS_LIMIT . ')');
        }
        $byId = array();
        foreach ($read['fulfillments'] as $fulfillment) {
            $byId[(string) $fulfillment['id']] = $fulfillment;
        }
        $result['fulfillments'] = $read['fulfillments'];
        $isPartial = in_array(strtolower(trim((string) $fulfillmentStatus)), array('partial', 'partially_fulfilled'), true);
        $cronMode = $isPartial || count($read['fulfillments']) > 1;
        $result['isPartial'] = $isPartial;
        $result['linesFromFulfillment'] = $cronMode;

        $candidateIds = array();
        foreach ($candidates as $candidate) {
            $candidateIds[] = (int) $candidate['id'];
        }
        $guard = new ExpeditionDraftGuard($this->db, $this->entity);
        $extraCovered = array();
        $items = array();
        $reviews = array();
        $unverifiable = array();
        foreach ($candidates as $candidate) {
            $fulfillmentId = $candidate['fulfillmentId'];
            $fulfillment = isset($byId[$fulfillmentId]) ? $byId[$fulfillmentId] : null;
            $label = 'shipment ' . $candidate['ref'] . ' (fulfillment ' . $fulfillmentId . ')';
            if ($fulfillment === null) {
                if ($candidate['status'] === -1) {
                    // Annulée à la main DONT le fulfillment est aussi annulé chez Shopify : cas normal, rien à recréer ; ignorée sans avertissement
                    // et sans faire sauter la commande (une sœur prouvée fausse reste réparable)
                    continue;
                }
                $unverifiable[] = array($candidate, $label . ' : fulfillment not active at Shopify');
                continue;
            }
            if ((int) $fulfillment['rawLineItemCount'] >= self::SHOPIFY_LINE_ITEMS_LIMIT) {
                $unverifiable[] = array($candidate, $label . ' : fulfillment read truncated (' . (int) $fulfillment['rawLineItemCount'] . ' lines, limit ' . self::SHOPIFY_LINE_ITEMS_LIMIT . ')');
                continue;
            }
            $modes = array($cronMode, !$cronMode);
            $plans = array();
            $failed = false;
            foreach ($modes as $modeIndex => $mode) {
                $plan = $this->manager->previewExpeditionPlan($order, $fulfillment, $isPartial, $mode, $candidateIds, $extraCovered);
                if ($plan === null) {
                    $result['status'] = 'error';
                    $result['messages'][] = 'plan unreadable for ' . $label;
                    return $result;
                }
                if ((int) $plan['unresolved'] > 0) {
                    if ($modeIndex > 0) {
                        // 2.6.13 : mode ALTERNATIF non résolu : écarté des plans comparés, la commande n'est pas classée « non vérifiable » pour autant
                        // (seul le mode PRIMAIRE, celui que la recréation reconstruira, doit être complet : sinon supprimer sous-expédierait)
                        continue;
                    }
                    $unverifiable[] = array($candidate, $label . ' : ' . (int) $plan['unresolved'] . ' Shopify line(s) not resolved to a Dolibarr product');
                    $failed = true;
                    break;
                }
                $plans[] = $plan;
            }
            if ($failed) {
                continue;
            }

            if ($candidate['status'] === -1) {
                // B' : annulée à la main, lignes disparues (le défaut n'est plus prouvable) : recréée seulement si le fulfillment est actif, aucune
                // autre expédition active ne le revendique et le stock est NEUTRE
                if ($this->otherActiveExpeditionClaims($orderId, $fulfillmentId, (int) $candidate['id'])) {
                    continue; // (c) intacte
                }
                $neutral = $this->cancelledExpeditionStockIsNeutral((int) $candidate['id'], $candidate['ref']);
                if ($neutral !== '') {
                    $reviews[] = array($candidate, $label . ' : cancelled shipment, stock not neutral (' . $neutral . ')');
                    continue;
                }
                $planMap = ExpeditionAdoption::foldLineQuantities($plans[0]['lines']);
                if (empty($planMap)) {
                    $reviews[] = array($candidate, $label . ' : cancelled shipment, nothing to ship in the plan');
                    continue;
                }
                $extraCovered = $this->addQuantities($extraCovered, $planMap);
                $items[] = $this->item($candidate, 'cancelled', $planMap);
                continue;
            }

            $written = $guard->readLineQuantities((int) $candidate['id']);
            if ($written === null) {
                $reviews[] = array($candidate, $label . ' : lines unreadable');
                continue;
            }
            $written = $this->withoutServiceLines($written, $order);
            $classification = 'review';
            $usedPlanMap = array();
            foreach ($plans as $plan) {
                $planMap = ExpeditionAdoption::foldLineQuantities($plan['lines']);
                if (KitGroupingDefectModel::sameQuantities($written, $planMap)) {
                    $classification = 'correct';
                    $usedPlanMap = $planMap;
                    break;
                }
            }
            if ($classification === 'review') {
                foreach ($plans as $plan) {
                    $planned = $this->plannedLinesOf($plan['lines']);
                    if (KitGroupingDefectModel::triggersDefect($planned, $kitProductIds, true)
                        && KitGroupingDefectModel::sameQuantities($written, KitGroupingDefectModel::predictWrittenLines($planned, $kitProductIds, true))) {
                        $classification = 'faulty';
                        $usedPlanMap = ExpeditionAdoption::foldLineQuantities($plan['lines']);
                        break;
                    }
                }
            }
            if ($classification === 'review') {
                $reviews[] = array($candidate, $label . ' : lines written by the core differ from the plan and are not explained by the kit grouping defect');
                continue;
            }
            $extraCovered = $this->addQuantities($extraCovered, $usedPlanMap);
            $this->clearReviewOf($order, $candidate); // 2.6.13 : un « à examiner » devenu faux (reclassée correcte ou réparable) se retire du décompte
            if ($classification === 'faulty') {
                $items[] = $this->item($candidate, 'live', $usedPlanMap);
            }
        }

        foreach ($reviews as $entry) {
            $this->logReview($order, $entry[0], $entry[1]);
        }
        foreach ($unverifiable as $entry) {
            $this->logReview($order, $entry[0], 'not verifiable: ' . $entry[1]);
        }
        if (!empty($reviews) || !empty($unverifiable)) {
            $result['status'] = !empty($reviews) ? 'review' : 'unverifiable';
            foreach (array_merge($reviews, $unverifiable) as $entry) {
                $result['messages'][] = $entry[1];
            }
            if (!empty($items)) {
                $result['messages'][] = count($items) . ' proven faulty shipment(s) of this order left untouched (a sibling shipment is not verifiable)';
            }
            return $result;
        }
        if (!empty($items)) {
            $result['status'] = 'repairable';
            $result['items'] = $items;
        }
        return $result;
    }

    /**
     * @param  array $result     Résultat en construction
     * @param  object $order     Commande
     * @param  array $candidates Expéditions candidates
     * @param  string $reason    Motif
     * @return array
     */
    private function unverifiable(array $result, $order, array $candidates, $reason)
    {
        foreach ($candidates as $candidate) {
            $this->logReview($order, $candidate, 'not verifiable: shipment ' . $candidate['ref'] . ' : ' . $reason);
        }
        $result['status'] = 'unverifiable';
        $result['messages'][] = $reason;
        return $result;
    }

    /**
     * @param  array  $candidate Expédition candidate
     * @param  string $kind      live|cancelled
     * @param  array  $planMap   Plan corrigé par ligne de commande
     * @return array<string,mixed>
     */
    private function item(array $candidate, $kind, array $planMap)
    {
        return array('expeditionId' => (int) $candidate['id'], 'ref' => $candidate['ref'], 'status' => (int) $candidate['status'], 'fulfillmentId' => $candidate['fulfillmentId'],
            'kind' => $kind, 'plan' => $planMap);
    }

    /**
     * @param  array<int,float> $left  Quantités
     * @param  array<int,float> $right Quantités
     * @return array<int,float>
     */
    private function addQuantities(array $left, array $right)
    {
        foreach ($right as $lineId => $qty) {
            $left[$lineId] = (isset($left[$lineId]) ? $left[$lineId] : 0.0) + (float) $qty;
        }
        return $left;
    }

    /**
     * @param  array $lines Lignes du plan (ExpeditionLigne)
     * @return array<int,array{orderLineId:int,productId:int,qty:float}>
     */
    private function plannedLinesOf(array $lines)
    {
        $planned = array();
        foreach ($lines as $line) {
            $planned[] = array('orderLineId' => (int) $line->origin_line_id, 'productId' => (int) $line->fk_product, 'qty' => (float) $line->qty);
        }
        return $planned;
    }

    /**
     * @param  object $order     Commande
     * @param  array  $candidate Expédition
     * @param  string $message   Message
     * @return void
     */
    private function logReview($order, array $candidate, $message)
    {
        $this->counters['review']++;
        // 2.6.13 : un « à examiner » levé puis constaté de nouveau avec le MÊME message doit se recompter : logOnce() le jugerait déjà écrit
        $message = 'Commande ' . $order->ref . ' : ' . $message;
        if ($this->reviewIsCleared((int) $candidate['id'])) {
            ActionLogger::log($this->db, $this->entity, ActionLogger::TYPE_EXPEDITION_REPAIR_REVIEW, 'shipping', (int) $candidate['id'], ActionLogger::RESULT_SKIPPED, $message, $this->storeArgument());
        } else {
            ActionLogger::logOnce($this->db, $this->entity, ActionLogger::TYPE_EXPEDITION_REPAIR_REVIEW, 'shipping', (int) $candidate['id'], ActionLogger::RESULT_SKIPPED, $message, $this->storeArgument());
        }
        $this->log("KitExpeditionRepair - " . $message . " : left untouched, to be examined", LOG_WARNING);
    }

    /**
     * 2.6.13 : la DERNIÈRE entrée du journal pour cette expédition est-elle une levée (`expedition_repair_review_cleared` plus récente que tout `review`) ?
     *
     * @param  int $expeditionId Expédition
     * @return bool
     */
    private function reviewIsCleared($expeditionId)
    {
        $table = MAIN_DB_PREFIX . "doli2shop_action_log";
        $resql = $this->db->query("SELECT (SELECT MAX(rowid) FROM " . $table . " WHERE entity = " . $this->entity . " AND action_type = '" . ActionLogger::TYPE_EXPEDITION_REPAIR_REVIEW . "' AND object_type = 'shipping' AND object_id = " . ((int) $expeditionId) . ") AS last_review,"
            . " (SELECT MAX(rowid) FROM " . $table . " WHERE entity = " . $this->entity . " AND action_type = '" . ActionLogger::TYPE_EXPEDITION_REPAIR_REVIEW_CLEARED . "' AND object_type = 'shipping' AND object_id = " . ((int) $expeditionId) . ") AS last_cleared");
        $obj = $resql ? $this->db->fetch_object($resql) : null;
        if ($resql) {
            $this->db->free($resql);
        }
        return $obj && !empty($obj->last_cleared) && (int) $obj->last_cleared > (int) $obj->last_review;
    }

    /**
     * 2.6.13 (AC20) : l'expédition avait un « à examiner » encore compté (entrée `review` sans `cleared` plus récent) et vient d'être reclassée correcte,
     * réparable ou sans défaut : UNE entrée `expedition_repair_review_cleared`. Le journal n'est jamais effacé ; le décompte de l'écran de santé en tient compte.
     *
     * @param  object $order     Commande
     * @param  array  $candidate Expédition
     * @return void
     */
    private function clearReviewOf($order, array $candidate)
    {
        $table = MAIN_DB_PREFIX . "doli2shop_action_log";
        $resql = $this->db->query("SELECT COUNT(*) AS nb FROM " . $table . " r WHERE r.entity = " . $this->entity . " AND r.action_type = '" . ActionLogger::TYPE_EXPEDITION_REPAIR_REVIEW . "'"
            . " AND r.object_type = 'shipping' AND r.object_id = " . ((int) $candidate['id']) . " AND NOT EXISTS (SELECT 1 FROM " . $table . " c WHERE c.entity = r.entity AND c.action_type = '"
            . ActionLogger::TYPE_EXPEDITION_REPAIR_REVIEW_CLEARED . "' AND c.object_type = r.object_type AND c.object_id = r.object_id AND c.rowid > r.rowid)");
        $obj = $resql ? $this->db->fetch_object($resql) : null;
        if ($resql) {
            $this->db->free($resql);
        }
        if ($obj && (int) $obj->nb > 0) {
            ActionLogger::log($this->db, $this->entity, ActionLogger::TYPE_EXPEDITION_REPAIR_REVIEW_CLEARED, 'shipping', (int) $candidate['id'], ActionLogger::RESULT_SUCCESS,
                'Commande ' . $order->ref . ' : expédition ' . $candidate['ref'] . ' reclassée (plus « à examiner »)', $this->storeArgument());
        }
    }

    /**
     * 2.6.13 (AC18) : retire des lignes écrites par le cœur celles qui se rattachent à une ligne de commande de SERVICE (`product_type` différent de 0) : le
     * plan ne les expédie pas (`computeRemainingToShip()` ignore les lignes non physiques) et le cœur n'écrit une ligne d'expédition de service que s'il
     * les prend en charge. Sauf quand `STOCK_SUPPORTS_SERVICES` est actif : le service décrémente alors le stock, la recréation ne le reproduirait pas, le
     * « à examiner » est conservé. Les lignes PHYSIQUES ne sont jamais touchées.
     *
     * @param  array<int,float> $written Quantité écrite par ligne de commande
     * @param  object           $order   Commande (lignes chargées)
     * @return array<int,float>
     */
    private function withoutServiceLines(array $written, $order)
    {
        if (getDolGlobalString('STOCK_SUPPORTS_SERVICES')) {
            return $written;
        }
        foreach ((array) $order->lines as $orderLine) {
            if (isset($orderLine->product_type) && (int) $orderLine->product_type !== 0) {
                unset($written[(int) $orderLine->id]);
            }
        }
        return $written;
    }

    /**
     * Produits des lignes de la commande qui ont des composants (`product_association`).
     *
     * @param  object $order Commande avec lignes
     * @return int[]
     */
    private function kitProductIdsOfOrder($order)
    {
        $productIds = array();
        foreach ($order->lines as $line) {
            if (!empty($line->fk_product) && (int) $line->fk_product > 0) {
                $productIds[(int) $line->fk_product] = true;
            }
        }
        if (empty($productIds)) {
            return array();
        }
        $resql = $this->db->query("SELECT DISTINCT fk_product_pere FROM " . MAIN_DB_PREFIX . "product_association WHERE fk_product_pere IN (" . implode(',', array_keys($productIds)) . ")");
        $kits = array();
        if ($resql) {
            while ($obj = $this->db->fetch_object($resql)) {
                $kits[] = (int) $obj->fk_product_pere;
            }
            $this->db->free($resql);
        }
        return $kits;
    }

    /**
     * Expéditions du module créées avant la 2.6.11 (candidates), de la commande, par ordre de rowid, avec les préconditions de la détection :
     * note commençant par `[Doli2Shop] Auto-created` sans marqueur d'adoption, `fulfillment_id=<id>` présent, statut -1 à 2, aucun bon de
     * livraison lié, aucune ligne de lot, créée avant l'application de la migration 2.6.10_2.6.11.
     *
     * @param  int $orderId Commande
     * @return array<int,array{id:int,ref:string,status:int,note:string,fulfillmentId:string,tracking:string}>
     */
    private function loadCandidateExpeditions($orderId)
    {
        $sql = "SELECT e.rowid, e.ref, e.fk_statut, e.note_private, e.tracking_number FROM " . MAIN_DB_PREFIX . "expedition e"
            . " INNER JOIN " . MAIN_DB_PREFIX . "element_element ee ON ee.fk_target = e.rowid AND ee.targettype = 'shipping' AND ee.sourcetype = 'commande' AND ee.fk_source = " . ((int) $orderId)
            . " WHERE e.entity = " . $this->entity
            . " AND e.note_private LIKE '" . $this->db->escape(doli2shopEscapeForLike($this->db, ExpeditionAdoption::NOTE_PREFIX_CREATED)) . "%'"
            . " AND e.date_creation <= " . $this->appliedDateSubquery()
            . " AND e.fk_statut IN (-1, 0, 1, 2)"
            . " AND NOT EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "element_element dl WHERE (dl.sourcetype = 'shipping' AND dl.fk_source = e.rowid AND dl.targettype = 'delivery')"
            . "   OR (dl.targettype = 'shipping' AND dl.fk_target = e.rowid AND dl.sourcetype = 'delivery'))"
            . " AND NOT EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "expeditiondet_batch eb INNER JOIN " . MAIN_DB_PREFIX . "expeditiondet edb ON edb.rowid = eb.fk_expeditiondet WHERE edb.fk_expedition = e.rowid)"
            . " ORDER BY e.rowid ASC";
        $resql = $this->db->query($sql);
        $candidates = array();
        if (!$resql) {
            $this->log("KitExpeditionRepair::loadCandidateExpeditions - SQL error: " . $this->db->lasterror(), LOG_ERR);
            return $candidates;
        }
        while ($obj = $this->db->fetch_object($resql)) {
            $note = (string) $obj->note_private;
            if (ExpeditionAdoption::noteIsAdopted($note) || !preg_match('/' . preg_quote(ExpeditionAdoption::MARKER, '/') . '([0-9]+)(?![0-9A-Za-z_-])/', $note, $m)) {
                continue;
            }
            $candidates[] = array('id' => (int) $obj->rowid, 'ref' => (string) $obj->ref, 'status' => (int) $obj->fk_statut, 'note' => $note,
                'fulfillmentId' => $m[1], 'tracking' => (string) $obj->tracking_number);
        }
        $this->db->free($resql);
        return $candidates;
    }

    /**
     * Une AUTRE expédition non annulée de la commande revendique-t-elle ce fulfillment (marqueur) ?
     *
     * @param  int    $orderId       Commande
     * @param  string $fulfillmentId Fulfillment
     * @param  int    $exceptId      Expédition écartée
     * @return bool
     */
    private function otherActiveExpeditionClaims($orderId, $fulfillmentId, $exceptId)
    {
        $resql = $this->db->query("SELECT e.rowid, e.note_private FROM " . MAIN_DB_PREFIX . "expedition e INNER JOIN " . MAIN_DB_PREFIX . "element_element ee ON ee.fk_target = e.rowid"
            . " AND ee.targettype = 'shipping' AND ee.sourcetype = 'commande' AND ee.fk_source = " . ((int) $orderId)
            . " WHERE e.entity = " . $this->entity . " AND e.fk_statut >= 0 AND e.rowid <> " . ((int) $exceptId));
        $claims = false;
        if ($resql) {
            while ($obj = $this->db->fetch_object($resql)) {
                if (ExpeditionAdoption::noteHasFulfillmentMarker($obj->note_private, $fulfillmentId)) {
                    $claims = true;
                    break;
                }
            }
            $this->db->free($resql);
        }
        return $claims;
    }

    /**
     * Stock NEUTRE d'une expédition annulée : par (produit, entrepôt), mouvements d'origine (`origintype = 'shipping'`) + mouvements de remise de
     * l'annulation (libellé contenant la référence, sans origine) = 0.
     *
     * @param  int    $expeditionId Expédition annulée
     * @param  string $ref          Référence
     * @return string '' si neutre ; sinon description
     */
    private function cancelledExpeditionStockIsNeutral($expeditionId, $ref)
    {
        // Produits que l'expédition a réellement mouvementés : la remise de l'annulation n'est cherchée QUE sur ces produits (une référence
        // d'expédition supprimée puis reprise par une autre peut se retrouver dans le libellé d'anciens mouvements d'autres produits)
        $resql = $this->db->query("SELECT DISTINCT fk_product FROM " . MAIN_DB_PREFIX . "stock_mouvement WHERE origintype = 'shipping' AND fk_origin = " . ((int) $expeditionId));
        if (!$resql) {
            return 'stock movements unreadable';
        }
        $productIds = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $productIds[] = (int) $obj->fk_product;
        }
        $this->db->free($resql);
        if (empty($productIds)) {
            return ''; // l'expédition n'a jamais touché au stock : rien à remettre
        }
        $like = $this->db->escape(doli2shopEscapeForLike($this->db, $ref));
        $resql = $this->db->query("SELECT fk_product, fk_entrepot, value, label, origintype, fk_origin FROM " . MAIN_DB_PREFIX . "stock_mouvement"
            . " WHERE fk_product IN (" . implode(',', $productIds) . ")"
            . " AND ((origintype = 'shipping' AND fk_origin = " . ((int) $expeditionId) . ")"
            . " OR ((origintype IS NULL OR origintype = '') AND label LIKE '%" . $like . "%'))");
        if (!$resql) {
            return 'stock movements unreadable';
        }
        // Le `LIKE` n'est qu'un pré-filtre : `SH2612-1000` est aussi contenu dans `SH2612-10000`. Le libellé doit porter la référence EXACTE
        // (non précédée ni suivie d'un caractère de référence), jugé ici.
        $boundary = '/(?<![A-Za-z0-9_-])' . preg_quote($ref, '/') . '(?![A-Za-z0-9_-])/';
        $nets = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $fromExpedition = ((string) $obj->origintype === 'shipping' && (int) $obj->fk_origin === (int) $expeditionId);
            if (!$fromExpedition && !preg_match($boundary, (string) $obj->label)) {
                continue;
            }
            $key = ((int) $obj->fk_product) . '|' . ((int) $obj->fk_entrepot);
            $nets[$key] = (isset($nets[$key]) ? $nets[$key] : 0.0) + (float) $obj->value;
        }
        $this->db->free($resql);
        $problems = array();
        foreach ($nets as $key => $net) {
            if (abs($net) > 1e-6) {
                $problems[] = $key . ' net ' . $net;
            }
        }
        return implode('; ', $problems);
    }

    /**
     * Lecture Shopify (doublure injectable) ; mise en cache pour la recréation du même passage.
     *
     * @param  int    $orderId        Commande Dolibarr
     * @param  string $shopifyOrderId Commande Shopify
     * @return array{state:string,fulfillments:array,message:string,rawFulfillmentCount:int}
     */
    private function readFulfillmentsOf($orderId, $shopifyOrderId)
    {
        $this->shopifyReads++;
        if (is_callable($this->fulfillmentReader)) {
            $read = call_user_func($this->fulfillmentReader, $shopifyOrderId);
        } else {
            $fetcher = new ShopifyFulfillmentFetcher();
            $read = $fetcher->fetch($this->shopifyApi, $shopifyOrderId, false);
        }
        if (!isset($read['message'])) {
            $read['message'] = '';
        }
        if (isset($read['state']) && $read['state'] !== ShopifyFulfillmentFetcher::STATE_ERROR) {
            $this->okReadStores[$this->currentStoreId] = $this->now(); // l'API de cette boutique a répondu (commande lue, ou introuvable) : pas de panne générale
        }
        $this->readCache[(int) $orderId] = $read;
        return $read;
    }

    /**
     * Compte un échec de lecture Shopify sur une commande et décide de la suite : `review` (échec propre à CETTE commande : une série d'échecs
     * prouvés, constatés pendant que l'API de SA boutique répondait, dure depuis au moins READ_ERROR_REVIEW_SECONDS), `wait` (panne possible ou
     * durée pas atteinte : reprise au passage suivant), `unwritable` (compteur illisible : on ne conclut pas).
     *
     * Un échec constaté pendant une panne de la boutique (aucune lecture réussie depuis le dernier échec de la commande) ne prouve rien : la
     * série de preuve repart de maintenant. Une longue panne suivie d'UN échec isolé ne classe donc jamais une commande « à examiner ».
     *
     * @param  int $orderId Commande
     * @return string review|wait|unwritable
     */
    private function noteReadFailure($orderId)
    {
        $now = $this->now();
        $storeId = $this->currentStoreId;
        $previous = $this->ledger->getReadErrorInfo((int) $orderId);
        $apiUp = isset($this->okReadStores[$storeId]) || ($previous !== null && $this->ledger->getLastReadOk($storeId) >= $previous['last']); // réponse de l'API au plus tard dans la seconde du dernier échec : preuve que l'API répond
        if (!$apiUp && $this->shopApiAnswers()) {
            // aucune autre lecture réussie (commande garée relue seule) : la lecture témoin de la boutique établit que l'API répond
            $apiUp = true;
            $this->okReadStores[$storeId] = $now;
        }
        $count = $this->ledger->bumpReadError((int) $orderId, $now, $apiUp);
        if ($count <= 0) {
            return 'unwritable';
        }
        $info = $this->ledger->getReadErrorInfo((int) $orderId);
        $since = $info !== null && $info['rsince'] > 0 ? $info['rsince'] : $now;
        if ($now - $since < $this->readErrorWindow || !$apiUp) {
            return 'wait';
        }
        return 'review';
    }

    // =====================================================================================================
    // Réparation d'une commande
    // =====================================================================================================

    /**
     * Commandes qui ont des lignes de registre dans ces états, pour la boutique.
     *
     * @param  string[] $states         États
     * @param  int      $storeId        Boutique (0 : toutes)
     * @param  bool     $includeNoStore Commandes sans boutique incluses
     * @return int[]
     */
    private function ordersOfRows(array $states, $storeId, $includeNoStore)
    {
        $orders = array();
        foreach ($this->ledger->rowsByState($states) as $row) {
            $rowStore = (int) $row['fk_store'];
            if ($storeId > 0 && $rowStore !== $storeId && !($includeNoStore && $rowStore === 0)) {
                continue;
            }
            $orders[(int) $row['fk_commande']] = true;
        }
        return array_keys($orders);
    }

    /**
     * @param  int $orderId Commande
     * @return array{shopifyOrderId:string,fulfillmentStatus:string,storeId:int}|null
     */
    private function orderContext($orderId)
    {
        $resql = $this->db->query("SELECT shopifyOrderId, dolOrderFulfillment, fk_store FROM " . MAIN_DB_PREFIX . "doli2shop_orders WHERE entity = " . $this->entity . " AND fk_commande = " . ((int) $orderId) . " LIMIT 1");
        if (!$resql) {
            return null;
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return $obj ? array('shopifyOrderId' => (string) $obj->shopifyOrderId, 'fulfillmentStatus' => (string) $obj->dolOrderFulfillment, 'storeId' => (int) $obj->fk_store) : null;
    }

    /**
     * Réparation d'UNE commande, sous le verrou de commande : nouvelle analyse, contrôle du réglage Stock (AC4), suppression de TOUTES ses
     * expéditions fausses dans une transaction qui écrit d'abord le registre, puis recréation.
     *
     * @param  int $orderId Commande
     * @return string OUTCOME_HELD (retenue avant toute suppression : ne consomme pas le quota du passage) ou OUTCOME_WORKED
     */
    public function repairOrder($orderId)
    {
        $orderId = (int) $orderId;
        if (!getDolGlobalInt('PRODUIT_SOUSPRODUITS')) {
            return self::OUTCOME_HELD; // réglage coupé : rien supprimé, les lignes `detected` attendent (signalé par finishPass())
        }
        $context = $this->orderContext($orderId);
        if ($context === null) {
            return self::OUTCOME_WORKED;
        }
        $this->currentStoreId = (int) $context['storeId'];
        $lockName = 'doli2shop_expedition_order_' . $orderId;
        if (!$this->acquireOrderLock($lockName)) {
            $this->log("KitExpeditionRepair::repairOrder - order #" . $orderId . " is locked by another process, retried at the next pass", LOG_INFO);
            return self::OUTCOME_HELD;
        }
        try {
            $analysis = $this->analyzeOrder($orderId, $context['shopifyOrderId'], $context['fulfillmentStatus']);
            if ($analysis['status'] === 'error') {
                // Lecture Shopify en échec : rien supprimé, aucune tentative de RECRÉATION comptée ; mais une erreur permanente ne doit pas
                // boucler indéfiniment : après READ_ERROR_REVIEW_SECONDS d'échecs (API répondant pour d'autres commandes) la ligne passe « à examiner »
                $detectedRows = $this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_DETECTED), $orderId);
                if (empty($detectedRows)) {
                    return self::OUTCOME_WORKED; // commande sans ligne détectée : rien à compter
                }
                // R2 : une lecture en échec ne dépense pas l'un des emplacements de réparation (la borne des analyses protège l'API) : cinq commandes
                // illisibles en tête de liste ne privent plus les suivantes
                if ($this->noteReadFailure($orderId) === 'review') {
                    foreach ($detectedRows as $row) {
                        $this->ledger->upsertRow($orderId, $row['fulfillment_id'], array('state' => ExpeditionRepairLedger::ROW_REVIEW,
                            'reason' => ExpeditionRepairLedger::truncateChars('Shopify read failing for more than ' . $this->readErrorWindow . ' s: ' . implode('; ', $analysis['messages']), 250)));
                    }
                    $this->logReviewForOrder($orderId, 'not verifiable: Shopify read failing for more than ' . $this->readErrorWindow . ' s while the API answers for other orders, nothing deleted');
                }
                return self::OUTCOME_HELD;
            }
            if ($analysis['status'] !== 'repairable') {
                foreach ($this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_DETECTED), $orderId) as $row) {
                    $this->ledger->upsertRow($orderId, $row['fulfillment_id'], array('state' => $analysis['status'] === 'nothing' ? ExpeditionRepairLedger::ROW_SKIPPED : ExpeditionRepairLedger::ROW_REVIEW,
                        'reason' => implode('; ', $analysis['messages']) ?: 'no longer faulty'));
                    $this->counters['skipped']++;
                }
                return self::OUTCOME_WORKED;
            }
            $order = $analysis['order'];
            $snapshots = array();
            foreach ($analysis['items'] as $item) {
                $mismatch = $this->checkStockReversal($item);
                if ($mismatch !== '') {
                    // AC4 : réglage Stock modifié depuis l'expédition (ou mouvements d'origine absents) : aucune suppression de la commande
                    $this->markOrderForReview($order, $analysis['items'], 'stock setting changed since the shipment, the reversal would not match the original movements (' . $mismatch . ')');
                    return self::OUTCOME_WORKED;
                }
                $snapshots[$item['expeditionId']] = $this->snapshotExpedition($item);
                // État de la commande AVANT réparation : `Commande::set_reopen()` remet `facture` à 0, et la recréation ne classe jamais « facturée »
                // (mode réparation) : statut ET drapeau sont rétablis à l'identique après la dernière expédition de la commande
                $snapshots[$item['expeditionId']] = array_merge($snapshots[$item['expeditionId']], $this->orderStateSnapshot($orderId));
            }
            // Faisabilité de la RECRÉATION, contrôlée AVANT toute suppression (suppression commitée = stock remis, irréversible) : en cas de doute,
            // rien n'est supprimé et la commande est classée « à examiner »
            $feasible = $this->checkRecreationFeasible($order, $analysis['items']);
            if ($feasible['kind'] === 'wait') {
                // cause d'ENVIRONNEMENT corrigible (module Expédition, droit, entrepôt) : rien n'est supprimé, la ligne reste `detected` (aucune
                // tentative comptée), la réparation réessaie à chaque passage et l'écran de santé nomme la cause ; elle repart seule une fois corrigée
                $this->waitingCauses[$feasible['cause']] = true;
                if ($feasible['cause'] === 'stock') {
                    $heldText = (string) substr($feasible['text'], strlen('stock too low for the recreated shipment(s): '));
                    $this->noteStockHold($order, $heldText);
                    $this->noteHoldSince($orderId, $analysis['items'], $heldText);
                }
                $this->log("KitExpeditionRepair::repairOrder - order #" . $orderId . " waiting, nothing deleted (" . $feasible['text'] . ")", LOG_INFO);
                return self::OUTCOME_HELD;
            }
            if ($feasible['kind'] === 'review') {
                $this->markOrderForReview($order, $analysis['items'], 'recreation not guaranteed, nothing deleted (' . $feasible['text'] . ')');
                return self::OUTCOME_WORKED;
            }
            $this->ledger->clearReadErrors($orderId);
            // R2 : la retenue n'est PAS effacée avant la suppression (une suppression annulée perdrait le début de la retenue, l'escalade des 7 jours
            // repartirait de zéro) : l'écriture du registre de la suppression remplace l'instantané de la ligne, retenue comprise, et elle est annulée avec la transaction
            $this->deleteOrderExpeditions($order, $analysis['items'], $snapshots, (int) $context['storeId']);
            return self::OUTCOME_WORKED;
        } finally {
            $this->releaseOrderLock($lockName);
        }
    }

    /**
     * Toutes les expéditions de la commande classées « à examiner » (registre + journal d'actions) : aucune suppression.
     *
     * @param  object $order  Commande
     * @param  array  $items  Expéditions de la commande à réparer
     * @param  string $reason Motif
     * @return void
     */
    private function markOrderForReview($order, array $items, $reason)
    {
        foreach ($items as $other) {
            $this->logReview($order, array('id' => $other['expeditionId']), 'shipment ' . $other['ref'] . ' : ' . $reason);
            $this->ledger->upsertRow((int) $order->id, $other['fulfillmentId'], array('state' => ExpeditionRepairLedger::ROW_REVIEW, 'reason' => $reason));
        }
    }

    /**
     * Pré-contrôle : la recréation sera-t-elle POSSIBLE ? Vérifie, sans rien écrire, tout ce qui rendrait la création silencieusement impossible
     * (le gestionnaire rend 0, sans erreur, au premier de ces refus) : module Expédition actif, droit de création de l'utilisateur du traitement,
     * plan non vide pour chaque expédition à recréer, entrepôt de stock résolu quand une règle de stock est active. La réouverture d'une
     * commande close, qui dépend de triggers tiers, est faite DANS la transaction de suppression (un refus annule tout).
     *
     * Deux sortes de refus : `wait` (cause d'ENVIRONNEMENT que l'administrateur peut corriger : module, droit, entrepôt : la commande reste
     * `detected` et la réparation réessaie) et `review` (cause propre à la commande : statut annulé ou brouillon, plan vide).
     *
     * @param  object $order Commande
     * @param  array  $items Expéditions à réparer
     * @return array{kind:string,cause:string,text:string} kind : ok | wait | review
     */
    private function checkRecreationFeasible($order, array $items)
    {
        if (!$this->isShipmentModuleEnabled()) {
            return array('kind' => 'wait', 'cause' => 'module', 'text' => 'shipment module disabled');
        }
        if (!is_object($this->user) || !$this->user->hasRight('expedition', 'creer')) {
            return array('kind' => 'wait', 'cause' => 'right', 'text' => 'the technical user has no right to create shipments');
        }
        if ((int) $order->statut === Commande::STATUS_CANCELED || (int) $order->statut === Commande::STATUS_DRAFT) {
            return array('kind' => 'review', 'cause' => 'status', 'text' => 'order status ' . (int) $order->statut . ' does not allow a shipment');
        }
        foreach ($items as $item) {
            if (empty($item['plan'])) {
                return array('kind' => 'review', 'cause' => 'plan', 'text' => 'empty plan for shipment ' . $item['ref']);
            }
        }
        $stockRuleActive = isModEnabled('stock') && (getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT') || getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT_CLOSE'));
        if ($stockRuleActive && $this->manager !== null && method_exists($this->manager, 'canResolveStockWarehouse') && !$this->manager->canResolveStockWarehouse($order)) {
            return array('kind' => 'wait', 'cause' => 'warehouse', 'text' => 'no stock warehouse can be resolved for the recreated shipment');
        }
        $hold = $this->stockHoldFor($order, $items);
        if ($hold !== '') {
            return array('kind' => 'wait', 'cause' => 'stock', 'text' => 'stock too low for the recreated shipment(s): ' . $hold);
        }
        return array('kind' => 'ok', 'cause' => '', 'text' => '');
    }

    /**
     * 2.6.13 (AC6bis) : la remise en stock de la suppression comblera-t-elle le décrément de la recréation ? (`stock + remise >= décrément`, composante
     * par composante, remises et décréments des expéditions de la commande CUMULÉS.) Sinon, la recréation resterait brouillon : rien n'est supprimé.
     * Prédiction APPROCHÉE, jamais bloquante quand elle est illisible (produit à lot, lecture en échec) : le filet est la mise en attente après coup.
     *
     * @param  object $order Commande
     * @param  array  $items Expéditions à réparer
     * @return string '' : pas de retenue ; sinon références en manque (5 au plus, puis « +N »)
     */
    private function stockHoldFor($order, array $items)
    {
        if (!$this->stockRefusalPossible() || $this->manager === null || !method_exists($this->manager, 'stockWarehouseOf')) {
            return '';
        }
        $warehouseId = (int) $this->manager->stockWarehouseOf($order);
        $demand = array();
        $credit = array();
        foreach ($items as $item) {
            $demandLines = $this->planDemandLines($order, (array) $item['plan'], $warehouseId);
            foreach ($this->demandOf($demandLines) as $key => $qty) {
                $demand[$key] = (isset($demand[$key]) ? $demand[$key] : 0.0) + $qty;
            }
            $credit = $this->addMaps($credit, $this->reversalOf($item['expeditionId'], (int) $item['status']));
        }
        $shortage = $this->shortageFor($demand, $credit);
        return $shortage['proven'] ? $shortage['text'] : '';
    }

    /**
     * @param  int $expeditionId Expédition (existante)
     * @param  int $status       Statut
     * @return array<string,float> Remise que sa suppression écrit, par `produit|entrepôt` (vide : annulée, ou lignes illisibles)
     */
    private function reversalOf($expeditionId, $status)
    {
        if ($status < 0) {
            return array();
        }
        $lines = $this->predictorLinesOf((int) $expeditionId);
        if ($lines === null) {
            return array();
        }
        return StockReversalPredictor::predictReversal($lines, (int) $status, isModEnabled('stock'),
            (bool) getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT'), (bool) getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT_CLOSE'),
            (bool) getDolGlobalInt('PRODUIT_SOUSPRODUITS_ALSO_ENABLE_PARENT_STOCK_MOVE'));
    }

    /**
     * @param  array<string,float> $left  Quantités
     * @param  array<string,float> $right Quantités
     * @return array<string,float>
     */
    private function addMaps(array $left, array $right)
    {
        foreach ($right as $key => $qty) {
            $left[$key] = (isset($left[$key]) ? $left[$key] : 0.0) + (float) $qty;
        }
        return $left;
    }

    /**
     * Point d'appui des tests : le module Expédition est-il actif ?
     *
     * @return bool
     */
    protected function isShipmentModuleEnabled()
    {
        return isModEnabled('expedition');
    }

    /**
     * Transaction de suppression : registre d'abord, puis suppression par le cœur de chaque expédition ; un code de retour < 0 annule TOUT.
     *
     * Effets de bord hors base : (1) les fichiers (PDF) d'une expédition sont effacés par `delete()` HORS de la transaction : ils sont donc
     * COPIÉS avant et remis en place si la transaction est annulée, supprimés de la copie seulement après le commit ; (2) les mouvements de
     * stock déclenchent `STOCK_MOVEMENT`, dont le module ne fait qu'un UPSERT dans `llx_doli2shop_stock_queue` (aucun appel réseau, la file ne
     * porte qu'un marqueur de produit et le drainage relit le stock COURANT) : annulé avec la transaction, sinon convergent vers le stock final.
     *
     * @param  object $order     Commande
     * @param  array  $items     Expéditions à supprimer, par rowid
     * @param  array  $snapshots Instantanés
     * @param  int    $storeId   Boutique de la commande (`doli2shop_orders.fk_store`, 0 : chemin historique)
     * @return void
     */
    private function deleteOrderExpeditions($order, array $items, array $snapshots, $storeId = 0)
    {
        $orderId = (int) $order->id;
        $storeId = (int) $storeId;
        $backups = array();
        $failure = '';
        try {
            foreach ($items as $item) {
                $backup = $this->backupExpeditionFiles($item['ref']);
                if ($backup === false) {
                    $failure = 'files of shipment ' . $item['ref'] . ' could not be backed up';
                    break;
                }
                if ($backup !== null) {
                    $backups[] = $backup;
                }
            }
        } catch (\Throwable $e) {
            $failure = get_class($e) . ': ' . $e->getMessage();
        }
        if ($failure !== '') {
            $this->discardBackups($backups);
            $this->noteDeletionFailure($order, $items, $failure);
            return;
        }
        $this->db->begin();
        try {
            if ((int) $order->statut === Commande::STATUS_CLOSED) {
                // Commande close : rouverte ICI, dans la transaction, avant toute suppression (un trigger tiers qui refuserait la réouverture annule
                // tout, rien n'est supprimé) ; la recréation et les chemins existants la referment
                if ($order->set_reopen($this->user) <= 0) {
                    $failure = 'the closed order could not be reopened (' . ($order->error ?: 'refused') . ')';
                }
            }
            foreach ($failure === '' ? $items : array() as $item) {
                $existing = $this->ledger->findRow($orderId, $item['fulfillmentId']);
                $ok = $this->ledger->upsertRow($orderId, $item['fulfillmentId'], array(
                    'fk_store' => $storeId, 'old_expedition_id' => $item['expeditionId'], 'old_expedition_ref' => $item['ref'], 'old_status' => $item['status'],
                    'old_snapshot' => json_encode($snapshots[$item['expeditionId']]), 'state' => ExpeditionRepairLedger::ROW_TO_RECREATE,
                    'reason' => $item['kind'], 'attempts' => $existing ? (int) $existing['attempts'] : 0,
                ));
                if (!$ok) {
                    $failure = 'registry write failed';
                    break;
                }
                $expedition = new Expedition($this->db);
                if ($expedition->fetch($item['expeditionId']) <= 0) {
                    $failure = 'shipment ' . $item['ref'] . ' not readable';
                    break;
                }
                $deleted = $this->deleteWithCore($expedition);
                if ($deleted < 0) {
                    $failure = 'core delete() failed for ' . $item['ref'] . ' : ' . ($expedition->error ?: implode('; ', (array) $expedition->errors));
                    break;
                }
                if ($deleted === 0) {
                    $this->log("KitExpeditionRepair - shipment " . $item['ref'] . " deleted, but the core could not delete its files (success with warning)", LOG_WARNING);
                }
            }
        } catch (\Throwable $e) {
            $failure = get_class($e) . ': ' . $e->getMessage();
        }
        if ($failure !== '') {
            $this->db->rollback();
            $this->restoreBackups($backups);
            $this->noteDeletionFailure($order, $items, $failure);
            return;
        }
        if ($this->db->commit() <= 0) {
            $this->db->rollback();
            $this->restoreBackups($backups);
            $this->noteDeletionFailure($order, $items, 'commit of the deletion failed');
            return;
        }
        $this->discardBackups($backups); // suppression commitée : les copies de sécurité n'ont plus d'objet
        $this->afterDeletionCommit($orderId);
        $this->recreateOrder($orderId);
    }

    /**
     * Copie de sécurité du dossier de documents d'une expédition (le cœur l'efface pendant `delete()`, hors transaction).
     *
     * @param  string $ref Référence de l'expédition
     * @return array{source:string,copy:string}|null|false null : aucun dossier à sauvegarder ; false : sauvegarde impossible (rien ne doit être supprimé)
     */
    private function backupExpeditionFiles($ref)
    {
        global $conf;
        if (!function_exists('dolCopyDir') && defined('DOL_DOCUMENT_ROOT')) {
            require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';
        }
        $sanitized = dol_sanitizeFileName((string) $ref);
        if ($sanitized === '' || empty($conf->expedition->dir_output)) {
            return null;
        }
        $source = $conf->expedition->dir_output . '/sending/' . $sanitized;
        if (!is_dir($source)) {
            return null;
        }
        $base = $this->backupBaseDir();
        if ($base === '') {
            return false;
        }
        $copy = $base . '/repairfiles-' . getmypid() . '-' . md5($source . microtime(true));
        $result = dolCopyDir($source, $copy, '0', 1);
        if ($result < 0 || !is_dir($copy)) {
            return false;
        }
        @chmod($copy, 0700);
        return array('source' => $source, 'copy' => $copy);
    }

    /**
     * Dossier PRIVÉ des copies de sécurité : sous le dossier de données du module (`DOL_DATA_ROOT/doli2shop/repair_tmp`), droits 0700, jamais
     * le dossier temporaire du système (lisible par d'autres utilisateurs, nom prévisible).
     *
     * @return string Chemin ('' : impossible à créer, rien ne doit être supprimé)
     */
    protected function backupBaseDir()
    {
        if (!defined('DOL_DATA_ROOT')) {
            return '';
        }
        $dir = DOL_DATA_ROOT . '/doli2shop/repair_tmp';
        if (!is_dir($dir)) {
            if (!function_exists('dol_mkdir') && defined('DOL_DOCUMENT_ROOT')) {
                require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';
            }
            if (dol_mkdir($dir) < 0 && !is_dir($dir)) {
                return '';
            }
        }
        @chmod($dir, 0700);
        return is_dir($dir) && is_writable($dir) ? $dir : '';
    }

    /**
     * Purge les copies de sécurité orphelines (processus arrêté entre la suppression et la fin de la transaction) de plus de 24 h.
     *
     * @return void
     */
    private function purgeStaleBackups()
    {
        $base = defined('DOL_DATA_ROOT') ? DOL_DATA_ROOT . '/doli2shop/repair_tmp' : '';
        if ($base === '' || !is_dir($base)) {
            return;
        }
        if (!function_exists('dol_delete_dir_recursive') && defined('DOL_DOCUMENT_ROOT')) {
            require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';
        }
        $limit = $this->now() - 86400;
        foreach ((array) glob($base . '/repairfiles-*', GLOB_ONLYDIR) as $dir) {
            if (@filemtime($dir) !== false && filemtime($dir) < $limit) {
                dol_delete_dir_recursive($dir);
            }
        }
    }

    /**
     * Transaction annulée : les dossiers de documents effacés par le cœur sont remis en place.
     *
     * @param  array<int,array{source:string,copy:string}> $backups Copies de sécurité
     * @return void
     */
    private function restoreBackups(array $backups)
    {
        foreach ($backups as $backup) {
            // fichier par fichier, sans condition sur le dossier : un effacement PARTIEL par le cœur est aussi réparé (écrasement des présents)
            dolCopyDir($backup['copy'], $backup['source'], '0', 1);
        }
        $this->discardBackups($backups);
    }

    /**
     * @param  array<int,array{source:string,copy:string}> $backups Copies de sécurité à supprimer
     * @return void
     */
    private function discardBackups(array $backups)
    {
        foreach ($backups as $backup) {
            if (is_dir($backup['copy'])) {
                dol_delete_dir_recursive($backup['copy']);
            }
        }
    }

    /**
     * Suppression par le cœur (point d'appui des tests : injection d'un échec du cœur). Seul appel : {@see doli2shopDeleteExpedition()}.
     *
     * @param  object $expedition Expédition chargée
     * @return int    Retour du cœur (> 0 ok, 0 ok avec avertissement, < 0 échec)
     */
    protected function deleteWithCore($expedition)
    {
        return doli2shopDeleteExpedition($expedition, $this->user);
    }

    /**
     * Boutique à écrire au journal d'actions : NULL pour le chemin historique (`fk_store` 0), jamais 0 en dur (CLAUDE.dolibarr.md §14).
     *
     * @return int|null
     */
    private function storeArgument()
    {
        return $this->currentStoreId > 0 ? $this->currentStoreId : null;
    }

    /**
     * Point d'ancrage des tests : appelé juste APRÈS le commit de la suppression (injection d'un arrêt du processus).
     *
     * @param  int $orderId Commande
     * @return void
     */
    protected function afterDeletionCommit($orderId)
    {
    }

    /**
     * Point d'appui des tests : juste AVANT le rétablissement de l'état d'avant de la commande (arrêt du processus simulé par une exception).
     *
     * @param  int $orderId Commande
     * @return void
     */
    protected function beforeStateRestore($orderId)
    {
    }

    /**
     * Point d'appui des tests : juste APRÈS les mises à jour du rétablissement, AVANT la relecture de contrôle (mises à jour sans effet simulées).
     *
     * @param  int $orderId Commande
     * @return void
     */
    protected function afterOrderStateWrites($orderId)
    {
    }

    /**
     * Suppression en échec : tout est annulé (aucune expédition supprimée, aucun mouvement) ; tentative comptée sur la ligne `detected`.
     *
     * @param  object $order   Commande
     * @param  array  $items   Expéditions
     * @param  string $failure Motif
     * @return void
     */
    private function noteDeletionFailure($order, array $items, $failure)
    {
        $this->counters['failed']++;
        $this->log("KitExpeditionRepair - order " . $order->ref . " : deletion failed and fully rolled back (" . $failure . ")", LOG_ERR);
        foreach ($items as $item) {
            $row = $this->ledger->findRow((int) $order->id, $item['fulfillmentId']);
            $attempts = $row ? (int) $row['attempts'] + 1 : 1;
            $state = $attempts >= self::MAX_ATTEMPTS ? ExpeditionRepairLedger::ROW_FAILED : ExpeditionRepairLedger::ROW_DETECTED;
            $this->ledger->upsertRow((int) $order->id, $item['fulfillmentId'], array('state' => $state, 'attempts' => $attempts, 'reason' => ExpeditionRepairLedger::truncateChars('deletion failed: ' . $failure, 250),
                'old_expedition_id' => $item['expeditionId'], 'old_expedition_ref' => $item['ref']));
            if ($state === ExpeditionRepairLedger::ROW_FAILED) {
                ActionLogger::log($this->db, $this->entity, ActionLogger::TYPE_EXPEDITION_REPAIR_FAILED, 'shipping', $item['expeditionId'], ActionLogger::RESULT_ERROR,
                    'Commande ' . $order->ref . ' : suppression impossible de ' . $item['ref'] . ' après ' . $attempts . ' tentatives : ' . $failure, $this->storeArgument());
            }
        }
    }

    // ------------------------------------------------------------------ contrôle du réglage Stock (AC4)

    /**
     * Compare la remise en stock que `delete()` va écrire aux mouvements d'origine lus en base.
     *
     * @param  array $item Expédition à réparer
     * @return string '' si cohérent
     */
    private function checkStockReversal(array $item)
    {
        if ($item['status'] < 0) {
            return ''; // annulée : stock déjà vérifié neutre, delete() n'écrit aucun mouvement
        }
        $lines = $this->predictorLinesOf((int) $item['expeditionId']);
        if ($lines === null) {
            return 'shipment lines unreadable';
        }
        $reversal = StockReversalPredictor::predictReversal(
            $lines, (int) $item['status'], isModEnabled('stock'),
            (bool) getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT'), (bool) getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT_CLOSE'),
            (bool) getDolGlobalInt('PRODUIT_SOUSPRODUITS_ALSO_ENABLE_PARENT_STOCK_MOVE')
        );
        $originals = array();
        $resql = $this->db->query("SELECT fk_product, fk_entrepot, SUM(value) AS net FROM " . MAIN_DB_PREFIX . "stock_mouvement WHERE origintype = 'shipping' AND fk_origin = " . ((int) $item['expeditionId'])
            . " GROUP BY fk_product, fk_entrepot");
        if (!$resql) {
            return 'original movements unreadable';
        }
        while ($obj = $this->db->fetch_object($resql)) {
            $originals[((int) $obj->fk_product) . '|' . ((int) $obj->fk_entrepot)] = (float) $obj->net;
        }
        $this->db->free($resql);
        return StockReversalPredictor::describeMismatch($reversal, $originals);
    }

    /**
     * Lignes `expeditiondet` au format du prédicteur : cœurs 23/24 (colonnes `fk_product`, `fk_parent`) lues comme `Expedition::delete()` ;
     * cœur 18 : produit de la ligne de commande, composants (association `incdec = 1`) développés récursivement comme `MouvementStock::_create()`.
     *
     * @param  int $expeditionId Expédition
     * @return array<int,array{productId:int,qty:float,warehouseId:int,isKit:bool,incdec:int}>|null
     */
    private function predictorLinesOf($expeditionId)
    {
        $hasProductColumn = false;
        $resql = $this->db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $this->db->escape(MAIN_DB_PREFIX . 'expeditiondet')
            . "' AND COLUMN_NAME IN ('fk_product', 'fk_parent')");
        $found = 0;
        if ($resql) {
            while ($this->db->fetch_object($resql)) {
                $found++;
            }
            $this->db->free($resql);
        }
        $hasProductColumn = $found >= 2;
        $lines = array();
        if ($hasProductColumn) {
            $sql = "SELECT ed.fk_product, ed.qty, ed.fk_entrepot, ed.rowid AS expeditiondet_id, SUM(CASE WHEN pa.rowid IS NOT NULL THEN 1 ELSE 0 END) AS iskit,"
                . " CASE WHEN pai.incdec IS NULL THEN 1 ELSE pai.incdec END AS incdec FROM " . MAIN_DB_PREFIX . "expeditiondet ed"
                . " LEFT JOIN " . MAIN_DB_PREFIX . "product_association pa ON pa.fk_product_pere = ed.fk_product"
                . " LEFT JOIN " . MAIN_DB_PREFIX . "expeditiondet edp ON edp.rowid = ed.fk_parent"
                . " LEFT JOIN " . MAIN_DB_PREFIX . "product_association pai ON pai.fk_product_pere = edp.fk_product AND pai.fk_product_fils = ed.fk_product"
                . " WHERE ed.fk_expedition = " . ((int) $expeditionId) . " GROUP BY ed.fk_product, ed.qty, ed.fk_entrepot, ed.rowid, pai.incdec";
            $resql = $this->db->query($sql);
            if (!$resql) {
                return null;
            }
            $rows = array();
            while ($obj = $this->db->fetch_object($resql)) {
                $rows[] = $obj;
            }
            $this->db->free($resql);
            $parentMove = (bool) getDolGlobalInt('PRODUIT_SOUSPRODUITS_ALSO_ENABLE_PARENT_STOCK_MOVE');
            foreach ($rows as $obj) {
                $lines[] = array('productId' => (int) $obj->fk_product, 'qty' => (float) $obj->qty, 'warehouseId' => (int) $obj->fk_entrepot, 'isKit' => !empty($obj->iskit), 'incdec' => (int) $obj->incdec);
                if (!empty($obj->iskit) && $parentMove && (int) $obj->fk_entrepot > 0 && (int) $obj->incdec !== 0) {
                    // kit remis en stock avec son stock propre (PARENT_STOCK_MOVE) : `reception()` descend sur ses composants (récursion de MouvementStock)
                    $children = array();
                    $this->expandSubProducts($children, (int) $obj->fk_product, (float) $obj->qty, (int) $obj->fk_entrepot, 0);
                    array_shift($children); // le kit lui-même est déjà dans la ligne
                    $lines = array_merge($lines, $children);
                }
            }
            return $lines;
        }
        $adoption = new ExpeditionAdoption($this->db, $this->entity);
        $column = $adoption->detectLineColumn();
        $resql = $this->db->query("SELECT cd.fk_product, ed.qty, ed.fk_entrepot FROM " . MAIN_DB_PREFIX . "expeditiondet ed INNER JOIN " . MAIN_DB_PREFIX . "commandedet cd ON cd.rowid = ed." . $column
            . " WHERE ed.fk_expedition = " . ((int) $expeditionId));
        if (!$resql) {
            return null;
        }
        while ($obj = $this->db->fetch_object($resql)) {
            $this->expandSubProducts($lines, (int) $obj->fk_product, (float) $obj->qty, (int) $obj->fk_entrepot, 0);
        }
        $this->db->free($resql);
        return $lines;
    }

    /**
     * @param  array $lines       Lignes du prédicteur (modifiées)
     * @param  int   $productId   Produit
     * @param  float $qty         Quantité
     * @param  int   $warehouseId Entrepôt
     * @param  int   $depth       Profondeur
     * @return void
     */
    private function expandSubProducts(array &$lines, $productId, $qty, $warehouseId, $depth)
    {
        $isKit = false;
        $children = array();
        if (getDolGlobalInt('PRODUIT_SOUSPRODUITS') && $depth <= 5) {
            $resql = $this->db->query("SELECT fk_product_fils, qty, incdec FROM " . MAIN_DB_PREFIX . "product_association WHERE fk_product_pere = " . ((int) $productId));
            if ($resql) {
                while ($obj = $this->db->fetch_object($resql)) {
                    $isKit = true; // `hasFatherOrChild(1)` du cœur : au moins une association, quel que soit `incdec`
                    if ((int) $obj->incdec === 1) {
                        $children[] = array((int) $obj->fk_product_fils, (float) $obj->qty);
                    }
                }
                $this->db->free($resql);
            }
        }
        // R1 : `isKit` à TOUS les niveaux (un kit intermédiaire ne bouge pas non plus son stock propre, hors PARENT_STOCK_MOVE) ; règle du cœur depuis la 22
        $version = defined('DOL_VERSION') ? DOL_VERSION : '0';
        $lines[] = array('productId' => $productId, 'qty' => $qty, 'warehouseId' => $warehouseId,
            'isKit' => $isKit && ShipmentStockShortage::parentOwnStockSkipped($version), 'incdec' => 1);
        // R1 : le réglage qui coupe la descente sur les composants porte un nom différent avant et depuis la 23
        if (ShipmentStockShortage::childrenStockMoveDisabled($version, getDolGlobalString('INDEPENDANT_SUBPRODUCT_STOCK'), getDolGlobalString('PRODUIT_SOUSPRODUITS_ALWAYS_DISABLE_CHILDREN_STOCK_MOVE'), (bool) getDolGlobalInt('PRODUIT_SOUSPRODUITS_ALSO_ENABLE_PARENT_STOCK_MOVE'))) {
            return;
        }
        foreach ($children as $child) {
            $this->expandSubProducts($lines, $child[0], $qty * $child[1], $warehouseId, $depth + 1);
        }
    }

    // ------------------------------------------------------------------ instantané

    /**
     * Instantané d'une expédition avant suppression : lignes, quantités, statut, référence, suivi, notes, liens autres que commande, `billed`,
     * mouvements d'origine.
     *
     * @param  array $item Expédition
     * @return array<string,mixed>
     */
    private function snapshotExpedition(array $item)
    {
        $id = (int) $item['expeditionId'];
        $snapshot = array('id' => $id, 'ref' => $item['ref'], 'status' => $item['status'], 'kind' => $item['kind'], 'lines' => array(), 'links' => array(), 'movements' => array());
        $resql = $this->db->query("SELECT * FROM " . MAIN_DB_PREFIX . "expedition WHERE rowid = " . $id);
        if ($resql && ($obj = $this->db->fetch_object($resql))) {
            $snapshot['tracking_number'] = (string) $obj->tracking_number;
            $snapshot['note_private'] = (string) $obj->note_private;
            $snapshot['note_public'] = property_exists($obj, 'note_public') ? (string) $obj->note_public : '';
            $snapshot['date_delivery'] = property_exists($obj, 'date_delivery') && $obj->date_delivery !== null ? (string) $obj->date_delivery : null;
            $snapshot['date_creation'] = (string) $obj->date_creation;
            $snapshot['billed'] = property_exists($obj, 'billed') ? (int) $obj->billed : null;
            $this->db->free($resql);
        }
        $snapshot['extrafields'] = array();
        $resql = $this->db->query("SELECT * FROM " . MAIN_DB_PREFIX . "expedition_extrafields WHERE fk_object = " . $id);
        if ($resql) {
            $extraRow = $this->db->fetch_object($resql);
            $this->db->free($resql);
            if ($extraRow) {
                foreach ((array) $extraRow as $column => $value) {
                    if (!in_array($column, array('rowid', 'tms', 'fk_object', 'import_key'), true) && $value !== null) {
                        $snapshot['extrafields'][$column] = (string) $value;
                    }
                }
            }
        }
        $resql = $this->db->query("SELECT * FROM " . MAIN_DB_PREFIX . "expeditiondet WHERE fk_expedition = " . $id . " ORDER BY rowid");
        if ($resql) {
            while ($obj = $this->db->fetch_object($resql)) {
                $snapshot['lines'][] = (array) $obj;
            }
            $this->db->free($resql);
        }
        $resql = $this->db->query("SELECT fk_source, sourcetype, fk_target, targettype FROM " . MAIN_DB_PREFIX . "element_element"
            . " WHERE ((sourcetype IN ('shipping', 'expedition') AND fk_source = " . $id . ") OR (targettype IN ('shipping', 'expedition') AND fk_target = " . $id . "))"
            . " AND NOT (sourcetype = 'commande' AND targettype = 'shipping')");
        if ($resql) {
            while ($obj = $this->db->fetch_object($resql)) {
                $snapshot['links'][] = (array) $obj;
            }
            $this->db->free($resql);
        }
        // Contacts de l'expédition (transporteur, livraison) : `Expedition::delete()` les supprime (`delete_linked_contact()`)
        $snapshot['contacts'] = array();
        $resql = $this->db->query("SELECT ec.statut, ec.fk_c_type_contact, ec.fk_socpeople FROM " . MAIN_DB_PREFIX . "element_contact ec INNER JOIN " . MAIN_DB_PREFIX . "c_type_contact tc ON tc.rowid = ec.fk_c_type_contact"
            . " WHERE ec.element_id = " . $id . " AND tc.element IN ('shipping', 'expedition') ORDER BY ec.rowid");
        if ($resql) {
            while ($obj = $this->db->fetch_object($resql)) {
                $snapshot['contacts'][] = array('statut' => (int) $obj->statut, 'fk_c_type_contact' => (int) $obj->fk_c_type_contact, 'fk_socpeople' => (int) $obj->fk_socpeople);
            }
            $this->db->free($resql);
        }
        $resql = $this->db->query("SELECT fk_product, fk_entrepot, value, type_mouvement FROM " . MAIN_DB_PREFIX . "stock_mouvement WHERE origintype = 'shipping' AND fk_origin = " . $id . " ORDER BY rowid");
        if ($resql) {
            while ($obj = $this->db->fetch_object($resql)) {
                $snapshot['movements'][] = (array) $obj;
            }
            $this->db->free($resql);
        }
        return $snapshot;
    }

    // =====================================================================================================
    // Recréation
    // =====================================================================================================

    /**
     * Recrée, dans l'ordre de l'expédition d'origine, les expéditions supprimées d'une commande (lignes `to_recreate`) et reprend la VÉRIFICATION
     * des lignes `recreated` (interruption entre la recréation et son contrôle) : relecture Shopify, retrait du refus mémorisé de CE couple,
     * création en mode réparation (sauf si une expédition revendiquée par ce fulfillment existe déjà : création par la voie normale, course,
     * création antérieure dont le résultat n'a pas été enregistré), liens, drapeau `billed` et données recopiés, contrôle.
     *
     * @param  int $orderId Commande
     * @return void
     */
    public function recreateOrder($orderId)
    {
        $orderId = (int) $orderId;
        $rows = $this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_TO_RECREATE, ExpeditionRepairLedger::ROW_RECREATED), $orderId);
        if (empty($rows)) {
            return;
        }
        $context = $this->orderContext($orderId);
        if ($context === null) {
            return;
        }
        $this->currentStoreId = (int) $context['storeId'];
        $lockName = 'doli2shop_expedition_order_' . $orderId;
        if (!$this->acquireOrderLock($lockName)) {
            return;
        }
        try {
            // Commande « bloquée » (lectures Shopify en échec depuis plus de STALL_SECONDS) : jamais abandonnée, mais relue seulement tous les
            // STALL_RETRY_SPACING secondes (pas de martèlement de l'API) ; le signal « en attente » est à l'écran de santé
            $now = $this->now();
            $errorInfo = $this->ledger->getReadErrorInfo($orderId);
            if (!isset($this->readCache[$orderId]) && $errorInfo !== null && $errorInfo['since'] > 0
                && $now - $errorInfo['since'] >= self::STALL_SECONDS && $now - $errorInfo['last'] < self::STALL_RETRY_SPACING) {
                return;
            }
            // premier « introuvable » déjà constaté : le second constat est attendu STALL_RETRY_SPACING secondes plus tard (pas de relecture avant)
            $notFoundSince = $this->ledger->getNotFoundSince($orderId);
            if (!isset($this->readCache[$orderId]) && $notFoundSince > 0 && $now - $notFoundSince < self::STALL_RETRY_SPACING) {
                return;
            }
            $read = isset($this->readCache[$orderId]) ? $this->readCache[$orderId] : $this->readFulfillmentsOf($orderId, $context['shopifyOrderId']);
            unset($this->readCache[$orderId]);
            if ($read['state'] === ShopifyFulfillmentFetcher::STATE_NOT_FOUND) {
                // Réponse DÉFINITIVE de Shopify (commande supprimée, boutique désinstallée) : pas une panne, MAIS un seul « introuvable » ne suffit
                // pas (jeton d'une autre boutique, réponse dégradée sans `fulfillments`) : un premier constat est daté, le second, espacé de
                // STALL_RETRY_SPACING secondes, abandonne. Rien à recréer ni à vérifier : les lignes sont terminales (« à examiner »), la commande
                // revient dans son état d'avant (celui d'AUJOURD'HUI si elle a été rétablie pendant une attente et modifiée depuis), l'entité conclut
                $this->ledger->clearReadErrors($orderId);
                if ($notFoundSince <= 0 || $now - $notFoundSince < self::STALL_RETRY_SPACING) {
                    $this->ledger->noteNotFound($orderId, $now);
                    $this->log("KitExpeditionRepair::recreateOrder - order #" . $orderId . " : not found at Shopify (first sighting), confirmed by a second read after " . self::STALL_RETRY_SPACING . " s, deleted shipment(s) NOT abandoned yet", LOG_WARNING);
                    return;
                }
                $rows = $this->refreshStateSnapshotIfRestored($orderId, $rows);
                $this->ledger->clearNotFound($orderId);
                $this->settleRowsForGoneShopifyOrder($orderId, $rows);
                $this->restoreOrderStateWhenDone($orderId);
                return;
            }
            if ($read['state'] !== ShopifyFulfillmentFetcher::STATE_OK) {
                // Lecture en échec : l'expédition est DÉJÀ supprimée, elle n'est JAMAIS abandonnée sur une lecture qui échoue (panne Shopify, jeton
                // expiré) : aucune tentative de recréation comptée, reprise espacée, signal à l'écran de santé et au journal (ERR) dès STALL_SECONDS ;
                // au-delà, la commande ne reste pas rouverte et non facturée pendant la panne : son état d'avant est rétabli, elle sera rouverte
                // au moment de recréer
                $this->ledger->bumpReadError($orderId, $now);
                $info = $this->ledger->getReadErrorInfo($orderId);
                $stalled = $info !== null && $info['since'] > 0 && $now - $info['since'] >= self::STALL_SECONDS;
                $this->log("KitExpeditionRepair::recreateOrder - order #" . $orderId . " : Shopify read state " . $read['state'] . ($read['message'] !== '' ? ' (' . $read['message'] . ')' : '')
                    . ", deleted shipment(s) NOT abandoned, retried" . ($stalled ? " every " . self::STALL_RETRY_SPACING . " s, shown on the health screen" : " at the next pass"), $stalled ? LOG_ERR : LOG_WARNING);
                if ($stalled) {
                    $this->restoreOrderStateWhileSuspended($orderId, $rows);
                }
                return;
            }
            $this->ledger->clearReadErrors($orderId);
            $this->ledger->clearNotFound($orderId);
            $rows = $this->refreshStateSnapshotIfRestored($orderId, $rows);
            $byId = array();
            foreach ($read['fulfillments'] as $fulfillment) {
                $byId[(string) $fulfillment['id']] = $fulfillment;
            }
            $isPartial = in_array(strtolower(trim($context['fulfillmentStatus'])), array('partial', 'partially_fulfilled'), true);
            $linesFromFulfillment = $isPartial || count($read['fulfillments']) > 1;
            $guard = new ExpeditionDraftGuard($this->db, $this->entity);
            $coreMessages = array(); // R1 : message du cœur au refus de validation de la création de CE passage, par fulfillment
            foreach ($rows as $row) {
                $fulfillmentId = (string) $row['fulfillment_id'];
                $snapshot = json_decode((string) $row['old_snapshot'], true);
                if (!is_array($snapshot)) {
                    $snapshot = array();
                }
                $order = new Commande($this->db);
                if ($order->fetch($orderId) <= 0) {
                    continue; // commande illisible un instant : la ligne reste telle quelle, reprise au passage suivant ; la restauration finale est tentée quand même
                }
                $order->fetch_lines();
                $newId = 0;
                if ($row['state'] === ExpeditionRepairLedger::ROW_RECREATED && (int) $row['new_expedition_id'] > 0 && $this->expeditionExists((int) $row['new_expedition_id'])) {
                    $newId = (int) $row['new_expedition_id']; // recréée, contrôle interrompu : on contrôle, on ne recrée pas
                } else {
                    if (!isset($byId[$fulfillmentId])) {
                        // le fulfillment n'existe plus chez Shopify : l'expédition supprimée n'a plus lieu d'être (stock remis par le cœur)
                        $this->ledger->upsertRow($orderId, $fulfillmentId, array('state' => ExpeditionRepairLedger::ROW_SKIPPED, 'reason' => 'fulfillment no longer active at Shopify: shipment not recreated'));
                        $this->logReview($order, array('id' => (int) $row['old_expedition_id']), 'shipment ' . $row['old_expedition_ref'] . ' deleted and NOT recreated: fulfillment ' . $fulfillmentId . ' no longer active at Shopify');
                        continue;
                    }
                    $fulfillment = $byId[$fulfillmentId];
                    $newId = $this->claimedExpeditionId($orderId, $fulfillmentId);
                    if ($newId <= 0 && in_array((int) $order->statut, array(Commande::STATUS_CANCELED, Commande::STATUS_DRAFT), true)) {
                        // un humain a annulé la commande (ou l'a repassée en brouillon) depuis la suppression : le stock est déjà remis, ce qui est le bon
                        // état ; aucune tentative, aucune ERR, JAMAIS de revalidation d'un brouillon : ligne terminale, « à examiner »
                        $this->ledger->upsertRow($orderId, $fulfillmentId, array('state' => ExpeditionRepairLedger::ROW_SKIPPED,
                            'reason' => 'order status ' . (int) $order->statut . ' since the deletion: shipment not recreated'));
                        $this->logReview($order, array('id' => (int) $row['old_expedition_id']), 'shipment ' . $row['old_expedition_ref'] . ' deleted and NOT recreated: the order is now '
                            . ((int) $order->statut === Commande::STATUS_CANCELED ? 'cancelled' : 'a draft'));
                        $this->counters['skipped']++;
                        continue;
                    }
                    if ($newId <= 0 && (int) $order->statut === Commande::STATUS_CLOSED) {
                        // une tentative précédente a échoué et la commande a été refermée (état d'avant) : elle est rouverte pour la nouvelle
                        // tentative (le drapeau « facturée » d'avant est rétabli à la fin)
                        if ($order->set_reopen($this->user) <= 0) {
                            $this->noteRecreationFailure($order, $row, -1, 'the closed order could not be reopened (' . ($order->error ?: 'refused') . ')');
                            continue;
                        }
                        $order->fetch($orderId);
                        $order->fetch_lines();
                    }
                    if ($newId <= 0) {
                        $tracking = doli2shopNeutralizeFulfillmentTracking($fulfillment);
                        $neutralId = isset($fulfillment['id']) ? doli2shopNeutralizeExternalText($fulfillment['id'], 100, true) : '';
                        $guard->clearRefusal(ExpeditionDraftGuard::refusalConstName($orderId, $neutralId, isset($tracking['tracking_number']) ? $tracking['tracking_number'] : ''));
                        $this->manager->errors = array();
                        $savedWorkflow = $this->suspendWorkflowSettings();
                        $savedNotifications = $this->suspendNotifications();
                        try {
                            $created = (int) $this->manager->createExpeditionFromFulfillment($order, $fulfillment, $this->user, $isPartial, $linesFromFulfillment, true);
                        } finally {
                            try {
                                $this->restoreWorkflowSettings($savedWorkflow);
                            } finally {
                                $this->restoreNotifications($savedNotifications);
                            }
                        }
                        $coreMessages[$fulfillmentId] = trim((string) $this->manager->lastValidationError . ' ' . (string) $this->manager->lastCloseError);
                        // 0 = « rien écrit » : y compris « déjà revendiquée » (course, création précédente non enregistrée) : on relit l'état réel
                        $newId = $created > 0 ? $created : $this->claimedExpeditionId($orderId, $fulfillmentId);
                        if ($newId <= 0) {
                            $this->noteRecreationFailure($order, $row, $created, implode('; ', (array) $this->manager->errors));
                            continue;
                        }
                    }
                    $this->restoreLinks($newId, $snapshot);
                    $this->restoreCopiedData($newId, $snapshot);
                    $this->ledger->upsertRow($orderId, $fulfillmentId, array('state' => ExpeditionRepairLedger::ROW_RECREATED, 'new_expedition_id' => $newId, 'reason' => 'recreated'));
                }
                if (!isset($byId[$fulfillmentId])) {
                    // ligne `recreated` reprise alors que le fulfillment a disparu depuis : contrôle impossible, tracé
                    // R2 (règle unique) : un envoi que Shopify ne connaît plus ne se valide JAMAIS seul (même marqueur que la reprise d'une attente : la Phase 2 du rattrapage laisse le brouillon)
                    $this->ledger->upsertRow($orderId, $fulfillmentId, array('state' => ExpeditionRepairLedger::ROW_REVIEW, 'reason' => ExpeditionRepairLedger::DRAFT_REVIEW_REASON_PREFIX . 'recreated shipment not verifiable: fulfillment no longer active at Shopify'));
                    $this->logReview($order, array('id' => (int) $newId), 'recreated shipment of fulfillment ' . $fulfillmentId . ' could not be verified: fulfillment no longer active at Shopify');
                    continue;
                }
                // R2 : commande annulée ou repassée en brouillon depuis la reprise (brouillon encore brouillon) : jamais un échec ni un arrêt de l'entité pour une
                // action humaine légitime ; ligne terminale à marqueur, comme dans la reprise
                if (!$this->shipmentSettled($this->expeditionStatusInDb($newId)) && $this->orderForbidsValidation($this->orderStatusInDb($orderId))) {
                    $this->skipDraftOfDeadOrder($orderId, $fulfillmentId, $this->orderStatusInDb($orderId));
                    continue;
                }
                $fulfillment = $byId[$fulfillmentId];
                $problem = $this->verifyRecreated($newId, $orderId, $fulfillment, $isPartial, $linesFromFulfillment);
                if ($problem !== '' && (strpos($problem, self::NOT_VALIDATED_PREFIX) === 0 || strpos($problem, self::NOT_CLOSED_PREFIX) === 0)) {
                    // 2.6.13 : brouillon resté brouillon : si le MANQUE DE STOCK est prouvé par calcul (jamais par le texte du cœur), c'est une attente,
                    // pas un échec : la ligne passe `waiting_stock`, l'entité n'est PAS arrêtée, la réparation reprend seule dès que le stock revient
                    $shortage = $this->stockShortageOf($newId);
                    $coreMessage = isset($coreMessages[$fulfillmentId]) && $coreMessages[$fulfillmentId] !== '' ? $coreMessages[$fulfillmentId]
                        : (isset($snapshot[self::CORE_MESSAGE_KEY]) ? (string) $snapshot[self::CORE_MESSAGE_KEY] : '');
                    if ($shortage['proven']) {
                        $this->setWaitingStock($orderId, $fulfillmentId, $newId, $shortage['text'], $order);
                        continue;
                    }
                    if (!empty($shortage['batch'])) {
                        // R1 : manque d'un produit à lot non calculable : attente (jamais d'arrêt de l'entité pour une cause que le cœur seul connaît)
                        $this->setWaitingStock($orderId, $fulfillmentId, $newId, 'batch or serial-numbered product, shortage not computable here' . ($coreMessage !== '' ? ' (core: ' . $coreMessage . ')' : ''), $order,
                            array(self::BATCH_RETRY_KEY => $this->now() + self::BATCH_RETRY_SPACING, self::CORE_MESSAGE_KEY => ExpeditionRepairLedger::truncateChars($coreMessage, 250)));
                        continue;
                    }
                    if ($coreMessage !== '') {
                        // R1 : le message du cœur est conservé dans la raison finale (sinon le support ne voit jamais POURQUOI le cœur a refusé)
                        $problem .= ' (core: ' . $coreMessage . ')';
                    }
                }
                if ($problem !== '') {
                    // disjoncteur : un contrôle en échec arrête les NOUVELLES suppressions de l'entité ; les sœurs déjà supprimées sont, elles,
                    // quand même recréées (jamais d'expédition supprimée laissée sans recréation)
                    $this->ledger->upsertRow($orderId, $fulfillmentId, array('state' => ExpeditionRepairLedger::ROW_FAILED, 'new_expedition_id' => $newId,
                        'reason' => ExpeditionRepairLedger::truncateChars('post-repair check failed: ' . $problem, 250)));
                    $this->ledger->setEntityState(ExpeditionRepairLedger::ENTITY_HALTED);
                    $this->counters['failed']++;
                    $this->log("KitExpeditionRepair - order " . $order->ref . " : post-repair check FAILED (" . $problem . "), repair halted for the entity", LOG_ERR);
                    ActionLogger::log($this->db, $this->entity, ActionLogger::TYPE_EXPEDITION_REPAIR_FAILED, 'shipping', $newId, ActionLogger::RESULT_ERROR,
                        'Commande ' . $order->ref . ' : contrôle après réparation en échec (' . $problem . '), réparation arrêtée', $this->storeArgument());
                    continue;
                }
                $this->ledger->upsertRow($orderId, $fulfillmentId, array('state' => ExpeditionRepairLedger::ROW_VERIFIED, 'new_expedition_id' => $newId, 'reason' => 'verified'));
                $this->counters['repaired']++;
                $newRef = $this->expeditionRef($newId);
                ActionLogger::log($this->db, $this->entity, ActionLogger::TYPE_EXPEDITION_REPAIRED, 'shipping', $newId, ActionLogger::RESULT_SUCCESS,
                    'Commande ' . $order->ref . ' : expédition ' . $row['old_expedition_ref'] . ' (#' . (int) $row['old_expedition_id'] . ') remplacée par ' . $newRef . ' (#' . (int) $newId . ', fulfillment ' . $fulfillmentId . ')', $this->storeArgument());
                $this->log("KitExpeditionRepair - order " . $order->ref . " : shipment " . $row['old_expedition_ref'] . " replaced by " . $newRef, LOG_INFO);
            }
            $this->restoreOrderStateWhenDone($orderId, $rows);
        } finally {
            $this->releaseOrderLock($lockName);
        }
    }

    /**
     * Commande introuvable chez Shopify (réponse définitive) : les expéditions supprimées ne sont pas recréées (lignes `skipped`, « à examiner »),
     * les expéditions déjà recréées ne peuvent plus être contrôlées (lignes `review`, « à examiner »).
     *
     * @param  int   $orderId Commande
     * @param  array $rows    Lignes `to_recreate` / `recreated` de la commande
     * @return void
     */
    private function settleRowsForGoneShopifyOrder($orderId, array $rows)
    {
        foreach ($rows as $row) {
            if ($row['state'] === ExpeditionRepairLedger::ROW_RECREATED) {
                // R2 (règle unique) : une commande que Shopify ne connaît plus ne reçoit jamais la validation automatique d'un brouillon recréé
                $this->ledger->upsertRow($orderId, $row['fulfillment_id'], array('state' => ExpeditionRepairLedger::ROW_REVIEW, 'reason' => ExpeditionRepairLedger::DRAFT_REVIEW_REASON_PREFIX . 'recreated shipment not verifiable: order no longer found at Shopify'));
                $this->logReviewForOrder($orderId, 'recreated shipment of fulfillment ' . $row['fulfillment_id'] . ' could not be verified: order no longer found at Shopify');
                continue;
            }
            $this->ledger->upsertRow($orderId, $row['fulfillment_id'], array('state' => ExpeditionRepairLedger::ROW_SKIPPED, 'reason' => 'order no longer found at Shopify: shipment not recreated'));
            $this->logReviewForOrder($orderId, 'shipment ' . $row['old_expedition_ref'] . ' deleted and NOT recreated: order no longer found at Shopify');
            $this->counters['skipped']++;
        }
    }

    /**
     * Suspend, EN MÉMOIRE et le temps de la seule recréation de l'expédition, les deux réglages du module Workflow du cœur qui réagissent à la
     * clôture de la commande (`Expedition::setClosed()` ferme la commande AVEC triggers) : `WORKFLOW_ORDER_AUTOCREATE_INVOICE` crée une facture
     * sur `ORDER_CLOSE` ; `WORKFLOW_ORDER_CLASSIFY_BILLED_PROPAL` ne réagit, dans les cœurs 18, 23 et 24, qu'à `ORDER_CLASSIFY_BILLED` (jamais à
     * `ORDER_CLOSE` seul) : suspendu par prudence, sans effet démontré sur la clôture.
     * Noms littéraux (aucune écriture à nom dynamique).
     *
     * @return array<string,array> Valeurs d'avant (tableau d'un élément) ou tableau vide si le réglage était absent, à passer à restoreWorkflowSettings()
     */
    private function suspendWorkflowSettings()
    {
        return CoreSideEffectSuspension::suspendWorkflow();
    }

    /**
     * @param  array<string,array> $saved Retour de suspendWorkflowSettings()
     * @return void
     */
    private function restoreWorkflowSettings(array $saved)
    {
        CoreSideEffectSuspension::restoreWorkflow($saved);
    }

    /**
     * Suspend, EN MÉMOIRE et le temps de la seule recréation de l'expédition, le module Notification du cœur : `SHIPPING_VALIDATE` et
     * `ORDER_CLOSE` (levés par la validation puis la clôture de l'expédition recréée) font partie de ses événements, il enverrait au client
     * final un SECOND e-mail « expédition validée » pour une expédition déjà livrée. Les triggers d'autres modules (agenda, tiers) ne sont PAS
     * neutralisés ; `ORDER_REOPEN` n'est un événement d'aucune notification des cœurs 18, 23 et 24. Définition partagée : CoreSideEffectSuspension.
     *
     * @return array{had:bool,value:mixed} Valeur d'avant, à passer à restoreNotifications()
     */
    private function suspendNotifications()
    {
        return CoreSideEffectSuspension::suspendNotifications();
    }

    /**
     * @param  array{had:bool,value:mixed} $saved Retour de suspendNotifications()
     * @return void
     */
    private function restoreNotifications(array $saved)
    {
        CoreSideEffectSuspension::restoreNotifications($saved);
    }

    // =====================================================================================================
    // Attente de stock (2.6.13)
    // =====================================================================================================

    /**
     * Le brouillon recréé est-il refusé PAR MANQUE DE STOCK ? Preuve CALCULÉE (jamais par le texte du cœur, qui varie selon la langue et la version) :
     * le cœur refuse-t-il un stock négatif (réglage lu selon sa polarité), quelle sortie le brouillon provoquerait (même prédicteur que la remise en
     * stock), quel est le stock réel par (produit, entrepôt) au moment du contrôle. Preuve refusée (`proven` false) : module Stock coupé, règle de
     * stock absente, lignes illisibles, aucun manque. Un produit à lot ou à numéro de série (contrôle par lot : non calculable ici) ne compte pas dans le
     * manque mais est signalé (`batch`) : il n'invalide plus la preuve des autres produits (R1).
     *
     * @param  int $expeditionId Expédition recréée (brouillon)
     * @return array{proven:bool,text:string,shortage:array,batch:bool} text : références en manque (5 au plus, puis « +N ») ; batch : produit à lot dans la sortie
     */
    private function stockShortageOf($expeditionId)
    {
        $none = array('proven' => false, 'text' => '', 'shortage' => array(), 'batch' => false);
        if (!$this->stockRefusalPossible()) {
            // R2 : le cœur exige les lots et numéros de série même quand le stock négatif est autorisé : un brouillon refusé pour un lot attend, il n'arrête pas l'entité
            if (isModEnabled('stock') && (getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT') || getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT_CLOSE'))) {
                $batchLines = $this->predictorLinesOf((int) $expeditionId);
                $batchDemand = $batchLines === null ? array() : $this->demandOf($batchLines);
                $batchContext = empty($batchDemand) ? null : $this->stockContext(array_keys($batchDemand));
                if ($batchContext !== null) {
                    foreach (array_keys($batchDemand) as $batchKey) {
                        $batchSplit = ShipmentStockShortage::splitKey($batchKey);
                        if (in_array($batchSplit[0], $batchContext['batch'], true)) {
                            $none['batch'] = true;
                            break;
                        }
                    }
                }
            }
            return $none;
        }
        $lines = $this->predictorLinesOf((int) $expeditionId);
        if ($lines === null) {
            return $none;
        }
        return $this->shortageFor($this->demandOf($lines), array());
    }

    /**
     * Le cœur peut-il refuser une sortie faute de stock avec la configuration actuelle ? (module Stock actif, règle de stock active, refus actif
     * selon la polarité du réglage de CE cœur)
     *
     * @return bool
     */
    private function stockRefusalPossible()
    {
        $version = defined('DOL_VERSION') ? DOL_VERSION : '0';
        if (!isModEnabled('stock') || !ShipmentStockShortage::refusalActive($version, getDolGlobalInt('STOCK_DISALLOW_NEGATIVE_TRANSFER'), getDolGlobalInt('STOCK_ALLOW_NEGATIVE_TRANSFER'))) {
            return false;
        }
        return (bool) getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT') || (bool) getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT_CLOSE');
    }

    /**
     * Sortie de stock qu'une expédition (lignes du prédicteur) provoque quand la règle active s'applique : statut 1 (validation) pour la règle
     * « à la validation », statut 2 (clôture) sinon.
     *
     * @param  array $lines Lignes du prédicteur
     * @return array<string,float> Quantité par `produit|entrepôt`
     */
    private function demandOf(array $lines)
    {
        $ruleOnShipment = (bool) getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT');
        return StockReversalPredictor::predictReversal($lines, $ruleOnShipment ? 1 : 2, true, $ruleOnShipment, (bool) getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT_CLOSE'),
            (bool) getDolGlobalInt('PRODUIT_SOUSPRODUITS_ALSO_ENABLE_PARENT_STOCK_MOVE'));
    }

    /**
     * Manque de stock d'une sortie, une fois la remise `$credit` rendue : preuve calculée, jamais le texte du cœur.
     *
     * @param  array<string,float> $demand Sortie par `produit|entrepôt`
     * @param  array<string,float> $credit Remise en stock préalable par `produit|entrepôt` (suppression de l'expédition fausse)
     * @return array{proven:bool,text:string,shortage:array,batch:bool} proven false : pas de preuve (lecture en échec, aucun manque non lié aux lots) ;
     *         batch true : un produit à lot ou à numéro de série fait partie de la sortie (son manque, éventuel, ne se calcule pas ici)
     */
    private function shortageFor(array $demand, array $credit)
    {
        $none = array('proven' => false, 'text' => '', 'shortage' => array(), 'batch' => false);
        if (empty($demand)) {
            return $none;
        }
        $context = $this->stockContext(array_merge(array_keys($demand), array_keys($credit)));
        if ($context === null) {
            return $none;
        }
        $batchInvolved = false;
        foreach (array_keys($demand) as $demandKey) {
            $split = ShipmentStockShortage::splitKey($demandKey);
            if (in_array($split[0], $context['batch'], true)) {
                $batchInvolved = true;
                break;
            }
        }
        $none['batch'] = $batchInvolved;
        $stock = $context['stock'];
        foreach ($credit as $key => $qty) {
            $stock[$key] = (isset($stock[$key]) ? $stock[$key] : 0.0) + (float) $qty;
        }
        $shortage = ShipmentStockShortage::compute($demand, $stock, $context['exempt']);
        if (empty($shortage)) {
            return $none;
        }
        return array('proven' => true, 'text' => ShipmentStockShortage::describe($shortage, $context['refs']), 'shortage' => $shortage, 'batch' => $batchInvolved);
    }

    /**
     * Stock réel et nature des produits d'un ensemble de clés `produit|entrepôt`.
     *
     * @param  string[] $keys Clés
     * @return array{stock:array<string,float>,exempt:int[],refs:array<int,string>,batch:int[]}|null null : lecture en échec. Les produits à lot / numéro de
     *         série sont dans `exempt` ET `batch` (contrôle par lot du cœur, non calculable ici : ils ne comptent pas dans le manque, sans l'invalider pour les autres)
     */
    private function stockContext(array $keys)
    {
        $productIds = array();
        foreach ($keys as $key) {
            $split = ShipmentStockShortage::splitKey($key);
            if ($split[0] > 0) {
                $productIds[$split[0]] = true;
            }
        }
        if (empty($productIds)) {
            return null;
        }
        $ids = implode(',', array_map('intval', array_keys($productIds)));
        $hasStockable = false;
        $columns = $this->db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $this->db->escape(MAIN_DB_PREFIX . 'product')
            . "' AND COLUMN_NAME = 'stockable_product'");
        if ($columns) {
            $hasStockable = $this->db->num_rows($columns) > 0;
            $this->db->free($columns);
        }
        $resql = $this->db->query("SELECT rowid, ref, fk_product_type, tobatch" . ($hasStockable ? ", stockable_product" : "") . " FROM " . MAIN_DB_PREFIX . "product WHERE rowid IN (" . $ids . ")");
        if (!$resql) {
            return null;
        }
        $exempt = array();
        $batch = array();
        $refs = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $refs[(int) $obj->rowid] = (string) $obj->ref;
            if ((int) $obj->tobatch > 0) {
                // R1 : un produit à lot ou à numéro de série (contrôle PAR LOT du cœur, non calculable ici) sort du calcul sans l'invalider pour les autres
                $batch[] = (int) $obj->rowid;
                $exempt[] = (int) $obj->rowid;
                continue;
            }
            if (((int) $obj->fk_product_type !== 0 && !getDolGlobalString('STOCK_SUPPORTS_SERVICES')) || ($hasStockable && (int) $obj->stockable_product === 0)) {
                $exempt[] = (int) $obj->rowid;
            }
        }
        $this->db->free($resql);
        $stock = array();
        $resql = $this->db->query("SELECT fk_product, fk_entrepot, SUM(reel) AS reel FROM " . MAIN_DB_PREFIX . "product_stock WHERE fk_product IN (" . $ids . ") GROUP BY fk_product, fk_entrepot");
        if (!$resql) {
            return null;
        }
        while ($obj = $this->db->fetch_object($resql)) {
            $stock[((int) $obj->fk_product) . '|' . ((int) $obj->fk_entrepot)] = (float) $obj->reel;
        }
        $this->db->free($resql);
        return array('stock' => $stock, 'exempt' => $exempt, 'refs' => $refs, 'batch' => $batch);
    }

    /**
     * Lignes du prédicteur d'un plan corrigé (par ligne de commande) : le produit de la ligne, ses composants développés comme la recréation les
     * écrit (le kit lui-même compte seulement avec PARENT_STOCK_MOVE, comme à la remise en stock).
     *
     * @param  object              $order       Commande (lignes chargées)
     * @param  array<int,float>    $planMap     Quantité par ligne de commande
     * @param  int                 $warehouseId Entrepôt de la recréation
     * @return array
     */
    private function planDemandLines($order, array $planMap, $warehouseId)
    {
        $lines = array();
        foreach ((array) $order->lines as $orderLine) {
            $lineId = (int) $orderLine->id;
            if (!isset($planMap[$lineId]) || (int) $orderLine->fk_product <= 0 || (float) $planMap[$lineId] <= 0) {
                continue;
            }
            $children = array();
            $this->expandSubProducts($children, (int) $orderLine->fk_product, (float) $planMap[$lineId], (int) $warehouseId, 0);
            $lines = array_merge($lines, $children); // `isKit` posé à chaque niveau par expandSubProducts()
        }
        return $lines;
    }

    /**
     * Met la ligne en attente de stock (jamais `failed`, jamais `halted`) et trace une fois par motif.
     *
     * @param  int         $orderId       Commande
     * @param  string      $fulfillmentId Fulfillment
     * @param  int         $newId         Brouillon recréé
     * @param  string      $text          Références en manque
     * @param  object|null $order         Commande (référence du journal)
     * @param  array       $extra         R1 : clés ajoutées à l'instantané de la ligne (message du cœur, prochaine tentative d'un produit à lot)
     * @return void
     */
    private function setWaitingStock($orderId, $fulfillmentId, $newId, $text, $order = null, array $extra = array())
    {
        $reason = ExpeditionRepairLedger::truncateChars(ExpeditionRepairLedger::WAITING_STOCK_REASON_PREFIX . $text, 255);
        $row = $this->ledger->findRow((int) $orderId, (string) $fulfillmentId);
        $snapshot = $row ? self::snapshotOf($row) : null;
        $snapshot = is_array($snapshot) ? $snapshot : array();
        $fields = array();
        // la prochaine tentative d'un produit à lot n'a de sens que pour une attente de produit à lot : une attente de stock PROUVÉ l'efface
        $before = json_encode($snapshot);
        if (!isset($extra[self::BATCH_RETRY_KEY])) {
            unset($snapshot[self::BATCH_RETRY_KEY]);
        }
        foreach ($extra as $extraKey => $extraValue) {
            $snapshot[$extraKey] = $extraValue;
        }
        if (empty($snapshot[self::WAITING_SINCE_KEY])) {
            // horodatage STABLE du début de l'attente (la date de mise à jour de la ligne change avec le motif) : sert aux 7 jours de l'AC12
            $snapshot[self::WAITING_SINCE_KEY] = $this->now();
        }
        if (json_encode($snapshot) !== $before) {
            $fields['old_snapshot'] = json_encode($snapshot);
        }
        if (!$row || $row['state'] !== ExpeditionRepairLedger::ROW_WAITING_STOCK || (int) $row['new_expedition_id'] !== (int) $newId || (string) $row['reason'] !== $reason) {
            $fields['state'] = ExpeditionRepairLedger::ROW_WAITING_STOCK;
            $fields['new_expedition_id'] = (int) $newId;
            $fields['reason'] = $reason;
        }
        if (!empty($fields)) {
            $this->ledger->upsertRow((int) $orderId, (string) $fulfillmentId, $fields);
        }
        if ($this->now() - (int) $snapshot[self::WAITING_SINCE_KEY] >= self::WAITING_STOCK_LONG_DAYS * 86400) {
            // AC12 : après 7 jours d'attente continue, UNE entrée d'échec au journal ; la ligne reste en attente, jamais abandonnée
            ActionLogger::logOnce($this->db, $this->entity, ActionLogger::TYPE_EXPEDITION_REPAIR_FAILED, 'shipping', (int) $newId, ActionLogger::RESULT_ERROR,
                'Expédition recréée en attente de stock depuis plus de ' . self::WAITING_STOCK_LONG_DAYS . ' jours (' . $text . ') : la réparation reprendra seule quand le stock reviendra', $this->storeArgument());
        }
        $this->counters['waiting_stock']++;
        $ref = $order && !empty($order->ref) ? $order->ref : ('#' . (int) $orderId);
        $this->log("KitExpeditionRepair::setWaitingStock - order " . $ref . " : recreated shipment kept as a draft, waiting for stock (" . $text . ")", LOG_INFO);
        ActionLogger::logOnce($this->db, $this->entity, ActionLogger::TYPE_EXPEDITION_REPAIR_WAITING_STOCK, 'shipping', (int) $newId, ActionLogger::RESULT_SUCCESS,
            'Commande ' . $ref . ' : expédition recréée laissée en brouillon, en attente de stock (' . $text . ') ; la réparation reprend seule dès que le stock est là', $this->storeArgument());
    }

    /**
     * Reprise d'une commande dont des expéditions recréées attendent du stock : sous le verrou de commande, lecture Shopify SEULEMENT au moment de
     * valider (comparaison du brouillon au plan), jamais tant que le manque est prouvé.
     *  - brouillon absent : ligne `to_recreate` (recréation par la voie normale) ;
     *  - statut >= 1 : ligne `recreated` (contrôle par recreateOrder) ;
     *  - R1 : commande annulée ou repassée en brouillon depuis l'attente : ligne `skipped`, JAMAIS de validation ;
     *  - brouillon et manque encore prouvé : la ligne reste en attente (aucune écriture si rien ne change) ;
     *  - R1 : brouillon dont les lignes ne sont plus celles du plan (un humain les a modifiées) : ligne `review`, rien n'est validé ; lecture Shopify
     *    impossible : rien n'est validé, reprise au passage suivant ;
     *  - brouillon sans manque : validation (puis clôture) par le gestionnaire, Workflow et Notification suspendus, transaction gardée, statut relu
     *    EN BASE ; la ligne repasse `recreated` (contrôle par recreateOrder) ou reste en attente si le manque réapparaît. Le message du cœur à un
     *    refus est conservé dans l'instantané de la ligne (jusqu'à la raison finale).
     *  - R1 : produit à lot ou à numéro de série (manque non calculable) : la ligne reste en attente, validation retentée toutes les
     *    BATCH_RETRY_SPACING secondes, jamais d'arrêt de l'entité ; l'escalade des 7 jours s'applique.
     *
     * @param  int $orderId Commande
     * @return int Nombre de validations réellement tentées (borne par passage)
     */
    private function resumeWaitingStockOrder($orderId)
    {
        $orderId = (int) $orderId;
        $attempts = 0;
        $readFailed = false;
        $context = $this->orderContext($orderId);
        if ($context === null) {
            return 0;
        }
        $this->currentStoreId = (int) $context['storeId'];
        $lockName = 'doli2shop_expedition_order_' . $orderId;
        if (!$this->acquireOrderLock($lockName)) {
            return 0;
        }
        try {
            foreach ($this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_WAITING_STOCK), $orderId) as $row) {
                $fulfillmentId = (string) $row['fulfillment_id'];
                $newId = (int) $row['new_expedition_id'];
                if ($newId <= 0 || !$this->expeditionExists($newId)) {
                    $this->ledger->upsertRow($orderId, $fulfillmentId, array('state' => ExpeditionRepairLedger::ROW_TO_RECREATE, 'reason' => 'waiting draft no longer exists: shipment to recreate'));
                    continue;
                }
                $status = $this->expeditionStatusInDb($newId);
                if ($this->shipmentSettled($status)) {
                    $this->ledger->upsertRow($orderId, $fulfillmentId, array('state' => ExpeditionRepairLedger::ROW_RECREATED, 'reason' => 'recreated'));
                    continue;
                }
                // R1 (H1) : une commande annulée ou repassée en brouillon pendant l'attente ne reçoit JAMAIS la validation de son brouillon
                $orderStatus = $this->orderStatusInDb($orderId);
                if ($orderStatus === -9) {
                    continue;
                }
                if ($this->orderForbidsValidation($orderStatus)) {
                    $this->skipDraftOfDeadOrder($orderId, $fulfillmentId, $orderStatus);
                    continue;
                }
                $snapshot = self::snapshotOf($row);
                $snapshot = is_array($snapshot) ? $snapshot : array();
                $shortage = $this->stockShortageOf($newId);
                if ($shortage['proven']) {
                    $this->setWaitingStock($orderId, $fulfillmentId, $newId, $shortage['text']);
                    continue;
                }
                if (!empty($shortage['batch']) && !empty($snapshot[self::BATCH_RETRY_KEY]) && $this->now() < (int) $snapshot[self::BATCH_RETRY_KEY]) {
                    continue; // manque non calculable (lot) : prochaine tentative à l'heure prévue, aucune écriture
                }
                if ($this->manager === null || !method_exists($this->manager, 'resumeRecreatedShipment')) {
                    continue;
                }
                // R1 (M1) : le brouillon a pu attendre des jours : ses lignes sont comparées au plan AVANT toute validation (donc tout mouvement de stock)
                if ($readFailed) {
                    continue; // Shopify vient d'échouer pour CETTE commande dans ce passage : pas de seconde lecture pour une autre ligne
                }
                $mismatch = $this->waitingDraftMismatch($orderId, $newId, $context);
                if ($mismatch === null) {
                    // R2 : la lecture en échec est COMPTÉE (une fois par commande : emplacement du passage, jamais plusieurs lectures pour la même commande),
                    // suivie comme les autres échecs de lecture, et la cause (Shopify, pas le stock) est nommée à l'écran de santé
                    $this->log("KitExpeditionRepair::resumeWaitingStockOrder - order #" . $orderId . " : Shopify unreadable, the waiting draft is NOT validated, retried at the next pass", LOG_WARNING);
                    $this->waitingCauses['shopify'] = true;
                    if (!$readFailed) {
                        $readFailed = true;
                        $attempts++;
                        if ($this->noteReadFailure($orderId) === 'review') {
                            $this->ledger->upsertRow($orderId, $fulfillmentId, array('state' => ExpeditionRepairLedger::ROW_REVIEW, 'reason' => ExpeditionRepairLedger::truncateChars(
                                ExpeditionRepairLedger::DRAFT_REVIEW_REASON_PREFIX . 'Shopify read failing for more than ' . $this->readErrorWindow . ' s while the API answers for other orders', 250)));
                            $this->logReviewForOrder($orderId, 'waiting draft shipment #' . $newId . ' NOT validated: Shopify read failing for more than ' . $this->readErrorWindow . ' s while the API answers for other orders');
                        }
                    }
                    continue;
                }
                $this->ledger->clearReadErrors($orderId);
                if ($mismatch !== '') {
                    $this->ledger->upsertRow($orderId, $fulfillmentId, array('state' => ExpeditionRepairLedger::ROW_REVIEW,
                        'reason' => ExpeditionRepairLedger::truncateChars(ExpeditionRepairLedger::DRAFT_REVIEW_REASON_PREFIX . $mismatch, 250)));
                    $this->logReviewForOrder($orderId, 'waiting draft shipment #' . $newId . ' NOT validated: ' . $mismatch);
                    continue;
                }
                $attempts++;
                $result = array('status' => $status, 'message' => '');
                $savedWorkflow = $this->suspendWorkflowSettings();
                $savedNotifications = $this->suspendNotifications();
                try {
                    $result = $this->manager->resumeRecreatedShipment($newId, $this->user);
                } finally {
                    try {
                        $this->restoreWorkflowSettings($savedWorkflow);
                    } finally {
                        $this->restoreNotifications($savedNotifications);
                    }
                }
                $message = trim(isset($result['message']) ? (string) $result['message'] : '');
                $status = $this->expeditionStatusInDb($newId);
                if ($this->shipmentSettled($status)) {
                    $this->ledger->upsertRow($orderId, $fulfillmentId, array('state' => ExpeditionRepairLedger::ROW_RECREATED, 'reason' => 'recreated'));
                    continue;
                }
                $shortage = $this->stockShortageOf($newId);
                if ($shortage['proven']) {
                    $this->setWaitingStock($orderId, $fulfillmentId, $newId, $shortage['text']);
                    continue;
                }
                if (!empty($shortage['batch'])) {
                    // R1 : le cœur a refusé et le manque d'un produit à lot ne se calcule pas ici : attente (jamais `failed` + arrêt de l'entité),
                    // nouvelle tentative plus tard, message du cœur conservé
                    $this->setWaitingStock($orderId, $fulfillmentId, $newId, 'batch or serial-numbered product, shortage not computable here' . ($message !== '' ? ' (core: ' . $message . ')' : ''), null,
                        array(self::BATCH_RETRY_KEY => $this->now() + self::BATCH_RETRY_SPACING, self::CORE_MESSAGE_KEY => ExpeditionRepairLedger::truncateChars($message, 250)));
                    continue;
                }
                // toujours brouillon et aucun manque prouvé : la ligne passe au contrôle, qui la classera avec le message du cœur (R1 : gardé dans l'instantané)
                $snapshot[self::CORE_MESSAGE_KEY] = ExpeditionRepairLedger::truncateChars($message, 250);
                unset($snapshot[self::BATCH_RETRY_KEY]);
                $this->ledger->upsertRow($orderId, $fulfillmentId, array('state' => ExpeditionRepairLedger::ROW_RECREATED, 'old_snapshot' => json_encode($snapshot),
                    'reason' => ExpeditionRepairLedger::truncateChars('recreated (validation refused: ' . $message . ')', 250)));
            }
        } finally {
            $this->releaseOrderLock($lockName);
        }
        return $attempts;
    }

    /**
     * R1 (M1) : les lignes du brouillon qui a attendu sont-elles encore celles du plan ? Relit les fulfillments de Shopify (une lecture, seulement au
     * moment de valider) et compare les lignes du brouillon au plan, comme le contrôle après réparation.
     *
     * @param  int   $orderId Commande
     * @param  int   $newId   Brouillon en attente
     * @param  array $context Contexte de la commande (orderContext)
     * @return string|null '' : conforme ; texte : écart ou fulfillment disparu ; null : lecture Shopify impossible (rien n'est conclu)
     */
    private function waitingDraftMismatch($orderId, $newId, array $context)
    {
        $read = $this->readFulfillmentsOf($orderId, $context['shopifyOrderId']);
        if ($read['state'] === ShopifyFulfillmentFetcher::STATE_NOT_FOUND) {
            return 'order no longer found at Shopify';
        }
        if ($read['state'] !== ShopifyFulfillmentFetcher::STATE_OK) {
            return null;
        }
        $row = null;
        foreach ($this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_WAITING_STOCK), $orderId) as $candidate) {
            if ((int) $candidate['new_expedition_id'] === (int) $newId) {
                $row = $candidate;
                break;
            }
        }
        $fulfillment = null;
        foreach ($read['fulfillments'] as $candidate) {
            if ($row !== null && (string) $candidate['id'] === (string) $row['fulfillment_id']) {
                $fulfillment = $candidate;
                break;
            }
        }
        if ($fulfillment === null) {
            return 'fulfillment no longer active at Shopify';
        }
        $isPartial = in_array(strtolower(trim($context['fulfillmentStatus'])), array('partial', 'partially_fulfilled'), true);
        $linesFromFulfillment = $isPartial || count($read['fulfillments']) > 1;
        return $this->describeDraftPlanDivergence((int) $newId, (int) $orderId, $fulfillment, $isPartial, $linesFromFulfillment);
    }

    /**
     * @param  int $orderId Commande
     * @return int Statut de la commande EN BASE (-9 : absente ou illisible)
     */
    private function orderStatusInDb($orderId)
    {
        $resql = $this->db->query("SELECT fk_statut FROM " . MAIN_DB_PREFIX . "commande WHERE rowid = " . ((int) $orderId) . " AND entity = " . $this->entity);
        $obj = $resql ? $this->db->fetch_object($resql) : null;
        if ($resql) {
            $this->db->free($resql);
        }
        return $obj ? (int) $obj->fk_statut : -9;
    }

    /**
     * R1 (H1) : une commande annulée ou repassée en brouillon ne reçoit jamais la validation d'un brouillon d'expédition (`Expedition::valid()` fait
     * redescendre le statut de la commande sans condition et sort le stock pour une commande que quelqu'un a retirée).
     *
     * @param  int $orderStatus Statut de la commande
     * @return bool
     */
    private function orderForbidsValidation($orderStatus)
    {
        return (int) $orderStatus === Commande::STATUS_CANCELED || (int) $orderStatus === Commande::STATUS_DRAFT;
    }

    /**
     * R1 (H1) : ligne terminale `skipped` (le brouillon est laissé tel quel : la raison commence par DRAFT_REVIEW_REASON_PREFIX, que la Phase 2 du
     * rattrapage exclut), une entrée « à examiner » au journal d'actions.
     *
     * @param  int    $orderId       Commande
     * @param  string $fulfillmentId Fulfillment
     * @param  int    $orderStatus   Statut de la commande
     * @return void
     */
    private function skipDraftOfDeadOrder($orderId, $fulfillmentId, $orderStatus)
    {
        $this->ledger->upsertRow((int) $orderId, (string) $fulfillmentId, array('state' => ExpeditionRepairLedger::ROW_SKIPPED,
            'reason' => ExpeditionRepairLedger::DRAFT_REVIEW_REASON_PREFIX . 'order status ' . (int) $orderStatus . ' while the draft waited'));
        $this->counters['skipped']++;
        $this->logReviewForOrder((int) $orderId, 'the recreated draft shipment was NOT validated: the order is now ' . ((int) $orderStatus === Commande::STATUS_CANCELED ? 'cancelled' : 'a draft'));
    }

    /**
     * 2.6.13 : trace UNE fois par jeu de produits la retenue d'une commande avant suppression (faute de stock).
     *
     * @param  object $order Commande
     * @param  string $text  Références en manque
     * @return void
     */
    private function noteStockHold($order, $text)
    {
        $this->log("KitExpeditionRepair::repairOrder - order " . (!empty($order->ref) ? $order->ref : '#' . (int) $order->id) . " held before any deletion: stock too low for the recreated shipment (" . $text . ")", LOG_WARNING);
        ActionLogger::logOnce($this->db, $this->entity, ActionLogger::TYPE_EXPEDITION_REPAIR_WAITING_STOCK, 'commande', (int) $order->id, ActionLogger::RESULT_SUCCESS,
            'Commande ' . (!empty($order->ref) ? $order->ref : '#' . (int) $order->id) . ' : réparation retenue AVANT toute suppression, le stock ne couvrirait pas la recréation (' . $text . ') ; elle reprend seule dès que le stock est là, rien n\'a été supprimé', $this->storeArgument());
    }

    /**
     * 2.6.13 (AC6bis) : début STABLE de la retenue avant suppression (écrit une fois dans l'instantané de chaque ligne `detected` de la commande) ;
     * après WAITING_STOCK_LONG_DAYS jours, UNE entrée d'échec au journal (`logOnce`) : jamais d'abandon silencieux. La ligne reste `detected`.
     *
     * @param  int    $orderId Commande
     * @param  array  $items   Expéditions à réparer
     * @param  string $text    Références en manque
     * @return int Début de la retenue (horodatage)
     */
    private function noteHoldSince($orderId, array $items, $text)
    {
        $since = 0;
        foreach ($items as $item) {
            $row = $this->ledger->findRow((int) $orderId, (string) $item['fulfillmentId']);
            if (!$row) {
                continue;
            }
            $snapshot = self::snapshotOf($row);
            $snapshot = is_array($snapshot) ? $snapshot : array();
            $written = false;
            if (empty($snapshot[self::HOLD_SINCE_KEY])) {
                $snapshot[self::HOLD_SINCE_KEY] = $this->now();
                $written = true;
            }
            if (!isset($snapshot[self::HOLD_REFS_KEY]) || $snapshot[self::HOLD_REFS_KEY] !== (string) $text) {
                $snapshot[self::HOLD_REFS_KEY] = (string) $text; // R1 : références en manque, lues par l'écran de santé même un passage où la commande n'est pas tentée
                $written = true;
            }
            if ($written) {
                $this->ledger->upsertRow((int) $orderId, (string) $item['fulfillmentId'], array('old_snapshot' => json_encode($snapshot)));
            }
            $rowSince = (int) $snapshot[self::HOLD_SINCE_KEY];
            $since = $since === 0 ? $rowSince : min($since, $rowSince);
        }
        if ($since > 0 && $this->now() - $since >= self::WAITING_STOCK_LONG_DAYS * 86400) {
            ActionLogger::logOnce($this->db, $this->entity, ActionLogger::TYPE_EXPEDITION_REPAIR_FAILED, 'commande', (int) $orderId, ActionLogger::RESULT_ERROR,
                'Commande #' . (int) $orderId . ' : réparation retenue faute de stock depuis plus de ' . self::WAITING_STOCK_LONG_DAYS . ' jours (' . $text . ') : rien n\'a été supprimé, la réparation reprendra seule quand le stock reviendra', $this->storeArgument());
        }
        return $since;
    }

    /**
     * 2.6.13 (AC6) : le stock bouge-t-il à la CLÔTURE de l'expédition (règle « à la clôture » seule) ?
     *
     * @return bool
     */
    private function stockMovesOnClosure()
    {
        return isModEnabled('stock') && (bool) getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT_CLOSE') && !getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT');
    }

    /**
     * 2.6.13 : l'expédition recréée a-t-elle fini son parcours ? Close (2), ou validée (1) quand la règle de stock n'attend pas la clôture.
     *
     * @param  int $status Statut EN BASE
     * @return bool
     */
    private function shipmentSettled($status)
    {
        return (int) $status >= 2 || ((int) $status === 1 && !$this->stockMovesOnClosure());
    }

    /**
     * @param  int $expeditionId Expédition
     * @return int Statut EN BASE (-9 : absente ou illisible)
     */
    private function expeditionStatusInDb($expeditionId)
    {
        $resql = $this->db->query("SELECT fk_statut FROM " . MAIN_DB_PREFIX . "expedition WHERE rowid = " . ((int) $expeditionId));
        $obj = $resql ? $this->db->fetch_object($resql) : null;
        if ($resql) {
            $this->db->free($resql);
        }
        return $obj ? (int) $obj->fk_statut : -9;
    }

    /**
     * @param  int $expeditionId Expédition
     * @return bool L'expédition existe (entité courante)
     */
    private function expeditionExists($expeditionId)
    {
        $resql = $this->db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "expedition WHERE rowid = " . ((int) $expeditionId) . " AND entity = " . $this->entity);
        $exists = $resql && $this->db->fetch_object($resql) ? true : false;
        if ($resql) {
            $this->db->free($resql);
        }
        return $exists;
    }

    /**
     * Expédition NON annulée de la commande qui revendique ce fulfillment (marqueur `fulfillment_id=<id>` délimité).
     *
     * @param  int    $orderId       Commande
     * @param  string $fulfillmentId Fulfillment
     * @return int Rowid de l'expédition (0 : aucune)
     */
    private function claimedExpeditionId($orderId, $fulfillmentId)
    {
        $resql = $this->db->query("SELECT e.rowid, e.note_private FROM " . MAIN_DB_PREFIX . "expedition e INNER JOIN " . MAIN_DB_PREFIX . "element_element ee ON ee.fk_target = e.rowid"
            . " AND ee.targettype = 'shipping' AND ee.sourcetype = 'commande' AND ee.fk_source = " . ((int) $orderId)
            . " WHERE e.entity = " . $this->entity . " AND e.fk_statut >= 0 ORDER BY e.rowid ASC");
        $found = 0;
        if ($resql) {
            while ($obj = $this->db->fetch_object($resql)) {
                if (ExpeditionAdoption::noteHasFulfillmentMarker($obj->note_private, $fulfillmentId)) {
                    $found = (int) $obj->rowid;
                    break;
                }
            }
            $this->db->free($resql);
        }
        return $found;
    }

    /**
     * Recréation en échec (retour <= 0 sans expédition revendiquée) : tentative comptée ; 5 tentatives : `failed` et ERR. Jamais supprimée du registre.
     *
     * @param  object $order  Commande
     * @param  array  $row    Ligne du registre
     * @param  int    $result Retour de la création
     * @param  string $detail Détail
     * @return void
     */
    private function noteRecreationFailure($order, array $row, $result, $detail)
    {
        $attempts = (int) $row['attempts'] + 1;
        $failed = $attempts >= self::MAX_ATTEMPTS;
        $reason = ExpeditionRepairLedger::truncateChars('recreation returned ' . $result . ($detail !== '' ? ' : ' . $detail : ''), 250);
        $this->ledger->upsertRow((int) $order->id, $row['fulfillment_id'], array('attempts' => $attempts, 'reason' => $reason,
            'state' => $failed ? ExpeditionRepairLedger::ROW_FAILED : ExpeditionRepairLedger::ROW_TO_RECREATE));
        $this->counters['failed']++;
        $this->log("KitExpeditionRepair - order " . $order->ref . " : recreation of the shipment of fulfillment " . $row['fulfillment_id'] . " failed (attempt " . $attempts . "/" . self::MAX_ATTEMPTS . ", " . $reason . ")", $failed ? LOG_ERR : LOG_WARNING);
        if ($failed) {
            ActionLogger::log($this->db, $this->entity, ActionLogger::TYPE_EXPEDITION_REPAIR_FAILED, 'shipping', (int) $row['old_expedition_id'], ActionLogger::RESULT_ERROR,
                'Commande ' . $order->ref . ' : recréation impossible de l\'expédition ' . $row['old_expedition_ref'] . ' après ' . $attempts . ' tentatives (' . $reason . ')', $this->storeArgument());
        }
        // pas de restauration ici : tant que la ligne reste `to_recreate` la commande reste rouverte (la prochaine tentative en a besoin, pas de
        // cycle clôture / réouverture) ; l'état d'avant est rétabli à l'état TERMINAL de toutes ses lignes (restoreOrderStateWhenDone)
    }

    /**
     * État de la commande À CONSERVER (statut, drapeau « facturée », date et utilisateur de clôture) : `Commande::set_reopen()` remet `facture`
     * à 0 et la clôture réécrit date et utilisateur de clôture.
     *
     * @param  int $orderId Commande
     * @return array{order_status_before:int,order_billed_before:int,order_date_cloture_before:?string,order_user_cloture_before:?int}
     */
    private function orderStateSnapshot($orderId)
    {
        $state = array('order_status_before' => 0, 'order_billed_before' => 0, 'order_date_cloture_before' => null, 'order_user_cloture_before' => null);
        $resql = $this->db->query("SELECT fk_statut, facture, date_cloture, fk_user_cloture FROM " . MAIN_DB_PREFIX . "commande WHERE rowid = " . ((int) $orderId));
        $obj = $resql ? $this->db->fetch_object($resql) : null;
        if ($resql) {
            $this->db->free($resql);
        }
        if ($obj) {
            $state['order_status_before'] = (int) $obj->fk_statut;
            $state['order_billed_before'] = (int) $obj->facture;
            $state['order_date_cloture_before'] = $obj->date_cloture !== null && $obj->date_cloture !== '' ? (string) $obj->date_cloture : null;
            $state['order_user_cloture_before'] = $obj->fk_user_cloture !== null && $obj->fk_user_cloture !== '' ? (int) $obj->fk_user_cloture : null;
        }
        return $state;
    }

    /**
     * À l'état TERMINAL de TOUTES les lignes de la commande (plus aucune ligne `to_recreate` / `recreated` : recréées et vérifiées, échec
     * définitif, fulfillment disparu, « à examiner »), succès OU échec : la commande revient dans l'état d'avant la réparation (statut,
     * drapeau « facturée », date de clôture). Tant qu'une expédition reste à recréer, la commande reste rouverte (la recréation en a besoin) :
     * jamais de cycle clôture / réouverture entre deux tentatives.
     *
     * Décision (R1, Blind M2) : une ligne `waiting_stock` N'EST PAS ouverte ici. La suppression et la recréation sont faites ; une commande close ne reste
     * pas rouverte pendant des jours d'attente de stock : elle revient dans son état d'avant (statut, drapeau « facturée », date de clôture) dès que plus
     * aucune ligne n'est à recréer ou à contrôler. À la reprise, `valid()` rabaisse la commande et `setClosed()` la referme (Workflow et Notification
     * suspendus, donc ni facture ni courriel) ; le contrôle qui suit rétablit à nouveau statut, drapeau et date de clôture d'avant. Prouvé en
     * real-core (groupe `stock_closed`).
     *
     * @param  int   $orderId Commande
     * @param  array $rows    (inutilisé : les lignes sont relues, leur instantané a pu être renouvelé)
     * @return void
     */
    private function restoreOrderStateWhenDone($orderId, array $rows = array())
    {
        if (!empty($this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_TO_RECREATE, ExpeditionRepairLedger::ROW_RECREATED), $orderId))) {
            return;
        }
        $this->beforeStateRestore((int) $orderId);
        $allRows = $this->allRowsOf($orderId);
        if ($this->restoreOrderStateFromRows($orderId, $allRows)) {
            $this->markOrderStateRestored($orderId, $allRows); // seulement APRÈS la relecture de l'état de la commande
        }
    }

    /**
     * Pose, sur l'instantané de chaque ligne de la commande, la marque « état d'avant rétabli et relu » : sans elle, une commande dont toutes les
     * lignes sont terminales est reprise à chaque passage (processus arrêté avant la restauration, restauration en échec).
     *
     * @param  int   $orderId Commande
     * @param  array $rows    Lignes du registre de la commande
     * @return void
     */
    private function markOrderStateRestored($orderId, array $rows)
    {
        foreach ($rows as $row) {
            $snapshot = self::snapshotOf($row);
            if ($snapshot !== null) {
                $snapshot[self::SNAPSHOT_RESTORED_KEY] = 1;
                $this->ledger->upsertRow((int) $orderId, $row['fulfillment_id'], array('old_snapshot' => json_encode($snapshot)));
            }
        }
    }

    /**
     * Commandes dont l'état d'avant la réparation reste à rétablir : au moins une ligne porte l'instantané de cet état (la commande a été
     * rouverte par la réparation), AUCUNE ligne n'est ouverte (`detected`, `to_recreate`, `recreated`) et aucune ligne ne porte la marque
     * « rétabli et relu ».
     *
     * @param  int  $storeId        Boutique (0 : toutes)
     * @param  bool $includeNoStore Commandes sans boutique incluses
     * @return int[]
     */
    private function ordersAwaitingStateRestore($storeId, $includeNoStore)
    {
        $open = array();
        $withSnapshot = array();
        $restored = array();
        foreach ($this->allRowsOf() as $row) {
            $rowStore = (int) $row['fk_store'];
            if ($storeId > 0 && $rowStore !== (int) $storeId && !($includeNoStore && $rowStore === 0)) {
                continue;
            }
            $orderId = (int) $row['fk_commande'];
            if (in_array($row['state'], array(ExpeditionRepairLedger::ROW_DETECTED, ExpeditionRepairLedger::ROW_TO_RECREATE, ExpeditionRepairLedger::ROW_RECREATED), true)) {
                $open[$orderId] = true;
            }
            $snapshot = self::snapshotOf($row);
            if ($snapshot !== null && isset($snapshot['order_status_before'])) {
                $withSnapshot[$orderId] = true;
                if (!empty($snapshot[self::SNAPSHOT_RESTORED_KEY])) {
                    $restored[$orderId] = true;
                }
            }
        }
        return array_values(array_diff(array_keys($withSnapshot), array_keys($open), array_keys($restored)));
    }

    /**
     * @param  int|null $orderId Commande (null : toutes)
     * @return array<int,array<string,mixed>> Toutes les lignes du registre de la commande, quel que soit leur état
     */
    private function allRowsOf($orderId = null)
    {
        return $this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_DETECTED, ExpeditionRepairLedger::ROW_TO_RECREATE, ExpeditionRepairLedger::ROW_RECREATED,
            ExpeditionRepairLedger::ROW_VERIFIED, ExpeditionRepairLedger::ROW_REVIEW, ExpeditionRepairLedger::ROW_FAILED, ExpeditionRepairLedger::ROW_SKIPPED,
            ExpeditionRepairLedger::ROW_WAITING_STOCK), $orderId);
    }

    /**
     * @param  array $row Ligne du registre
     * @return array|null Instantané de l'ancienne expédition (JSON décodé) ; null si illisible
     */
    private static function snapshotOf(array $row)
    {
        $snapshot = json_decode((string) $row['old_snapshot'], true);
        return is_array($snapshot) ? $snapshot : null;
    }

    /**
     * @param  int   $orderId Commande
     * @param  array $rows    Lignes du registre qui portent l'instantané de l'état d'avant
     * @return bool L'état a été rétabli ET RELU (un instantané existait, l'état relu en base est bien celui d'avant)
     */
    private function restoreOrderStateFromRows($orderId, array $rows)
    {
        foreach ($rows as $row) {
            $snapshot = self::snapshotOf($row);
            if ($snapshot !== null && isset($snapshot['order_status_before'])) {
                return $this->restoreOrderState($orderId, $snapshot);
            }
        }
        return false;
    }

    /**
     * Après une attente de plus de STALL_SECONDS (lectures Shopify en échec, expédition déjà supprimée et à recréer) : la commande ne reste pas
     * rouverte et non facturée pendant la panne. Son état d'avant est rétabli, la ligne reste `to_recreate` ; la commande est rouverte au moment
     * de recréer (`recreateOrder`). L'instantané porte le drapeau `order_restored` : il est RENOUVELÉ avant la réouverture (la commande a pu être
     * modifiée par un humain pendant l'attente, son état d'alors devient l'état à conserver).
     *
     * @param  int   $orderId Commande
     * @param  array $rows    Lignes `to_recreate` / `recreated` de la commande
     * @return void
     */
    private function restoreOrderStateWhileSuspended($orderId, array $rows)
    {
        foreach ($rows as $row) {
            $snapshot = self::snapshotOf($row);
            if ($snapshot !== null && !empty($snapshot['order_restored'])) {
                return; // déjà rétabli pendant cette attente
            }
        }
        if (!$this->restoreOrderStateFromRows($orderId, $rows)) {
            return;
        }
        foreach ($rows as $row) {
            $snapshot = self::snapshotOf($row);
            if ($snapshot !== null) {
                $snapshot['order_restored'] = 1;
                $this->ledger->upsertRow($orderId, $row['fulfillment_id'], array('old_snapshot' => json_encode($snapshot)));
            }
        }
        $this->log("KitExpeditionRepair::recreateOrder - order #" . (int) $orderId . " back in its previous state while the Shopify read keeps failing (more than " . self::STALL_SECONDS . " s), reopened when the shipment is recreated", LOG_WARNING);
    }

    /**
     * Avant la réouverture : si l'état d'avant a été rétabli pendant une attente (`order_restored`), l'état ACTUEL de la commande (éventuellement
     * modifié par un humain) devient l'état à conserver.
     *
     * @param  int   $orderId Commande
     * @param  array $rows    Lignes `to_recreate` / `recreated` de la commande
     * @return array<int,array<string,mixed>> Lignes (relues si l'instantané a été renouvelé)
     */
    private function refreshStateSnapshotIfRestored($orderId, array $rows)
    {
        $restored = false;
        foreach ($rows as $row) {
            $snapshot = self::snapshotOf($row);
            if ($snapshot !== null && !empty($snapshot['order_restored'])) {
                $restored = true;
            }
        }
        if (!$restored) {
            return $rows;
        }
        $current = $this->orderStateSnapshot($orderId);
        foreach ($rows as $row) {
            $snapshot = self::snapshotOf($row);
            if ($snapshot !== null) {
                unset($snapshot['order_restored']);
                $this->ledger->upsertRow($orderId, $row['fulfillment_id'], array('old_snapshot' => json_encode(array_merge($snapshot, $current))));
            }
        }
        return $this->ledger->rowsByState(array(ExpeditionRepairLedger::ROW_TO_RECREATE, ExpeditionRepairLedger::ROW_RECREATED), $orderId);
    }

    /**
     * Rétablit l'état d'avant la réparation SANS aucun trigger : la restauration d'un état n'est pas un événement métier. `cloture($user, 1)`
     * (notrigger) : pas de `ORDER_CLOSE`, donc ni facture créée par le module Workflow du cœur (`WORKFLOW_ORDER_AUTOCREATE_INVOICE`), ni
     * proposition classée facturée, ni autre réaction d'un module tiers. `set_reopen()` (`ORDER_REOPEN`) n'a, lui, aucun effet du module
     * Workflow (relu dans les cœurs 18, 23 et 24).
     *
     * @param  int   $orderId  Commande
     * @param  array $snapshot Instantané de l'état d'avant (`order_status_before`, `order_billed_before`, `order_date_cloture_before`, `order_user_cloture_before`)
     * @return bool L'état en base, RELU après les mises à jour, est bien l'état d'avant (les retours des UPDATE ne prouvent rien) ; false : reprise au passage suivant
     */
    private function restoreOrderState($orderId, array $snapshot)
    {
        $statusBefore = (int) $snapshot['order_status_before'];
        $billedBefore = isset($snapshot['order_billed_before']) ? (int) $snapshot['order_billed_before'] : 0;
        $order = new Commande($this->db);
        if ($order->fetch((int) $orderId) <= 0) {
            $this->log("KitExpeditionRepair::restoreOrderState - order #" . (int) $orderId . " unreadable, state not restored (retried at the next pass)", LOG_ERR);
            return $this->orderStateIsRestored($orderId, $snapshot);
        }
        $current = (int) $order->statut;
        $table = MAIN_DB_PREFIX . "commande";
        if ($statusBefore === Commande::STATUS_CLOSED && $current !== Commande::STATUS_CLOSED && $current >= Commande::STATUS_VALIDATED) {
            // refermée par l'API du cœur SANS trigger (droit décidé par l'exécuteur du module) ; à défaut, par le même UPDATE gardé que le cœur
            $user = $this->user;
            $closed = 0;
            if (is_object($user)) {
                $coreRun = doli2shopRunCoreOperation($user, 'order_close', function () use ($order, $user) {
                    return $order->cloture($user, 1);
                }, 'KitExpeditionRepair::restoreOrderState', function ($message, $level) {
                    $this->log($message, $level);
                });
                $closed = !empty($coreRun['performed']) ? (int) $coreRun['result'] : 0;
            }
            if ($closed <= 0) {
                $this->db->query("UPDATE " . $table . " SET fk_statut = " . Commande::STATUS_CLOSED . " WHERE rowid = " . ((int) $orderId) . " AND fk_statut IN (" . Commande::STATUS_VALIDATED . ", " . Commande::STATUS_SHIPMENTONPROCESS . ")");
                $this->log("KitExpeditionRepair::restoreOrderState - order #" . (int) $orderId . " closed again by a guarded UPDATE (cloture() returned " . $closed . ")", LOG_WARNING);
            }
        } elseif ($statusBefore === Commande::STATUS_SHIPMENTONPROCESS && $current === Commande::STATUS_VALIDATED) {
            $this->db->query("UPDATE " . $table . " SET fk_statut = " . Commande::STATUS_SHIPMENTONPROCESS . " WHERE rowid = " . ((int) $orderId) . " AND fk_statut = " . Commande::STATUS_VALIDATED);
        }
        if ($statusBefore === Commande::STATUS_CLOSED) {
            // la clôture (par la restauration, ou par le chemin normal de la recréation) réécrit date et utilisateur de clôture avec « maintenant » :
            // ceux d'avant sont rétablis, sur une commande close seulement
            $sets = array();
            if (array_key_exists('order_date_cloture_before', $snapshot) && $snapshot['order_date_cloture_before'] !== null) {
                $sets[] = "date_cloture = '" . $this->db->escape((string) $snapshot['order_date_cloture_before']) . "'";
            }
            if (array_key_exists('order_user_cloture_before', $snapshot) && $snapshot['order_user_cloture_before'] !== null) {
                $sets[] = "fk_user_cloture = " . ((int) $snapshot['order_user_cloture_before']);
            }
            if (!empty($sets)) {
                $this->db->query("UPDATE " . $table . " SET " . implode(', ', $sets) . " WHERE rowid = " . ((int) $orderId) . " AND fk_statut = " . Commande::STATUS_CLOSED);
            }
        }
        // Jamais d'abaissement : une commande qui AVANCE pendant la réparation (la recréation ferme la commande entièrement expédiée par le chemin
        // normal du module, réglage du client respecté) n'est pas ramenée en arrière ; seule une RÉGRESSION (réouverture, remise à « validée ») est défaite
        if ($billedBefore > 0) {
            // `set_reopen()` remet `facture` à 0 et la recréation ne classe jamais « facturée » : le drapeau d'avant est rétabli (jamais abaissé), sur une
            // commande encore en cours de vie : une commande annulée ou repassée en brouillon depuis n'est pas reclassée « facturée »
            $this->db->query("UPDATE " . $table . " SET facture = 1 WHERE rowid = " . ((int) $orderId) . " AND facture = 0 AND fk_statut >= " . Commande::STATUS_VALIDATED);
        }
        $this->afterOrderStateWrites((int) $orderId);
        $restored = $this->orderStateIsRestored($orderId, $snapshot);
        if (!$restored) {
            $this->log("KitExpeditionRepair::restoreOrderState - order #" . (int) $orderId . " : the previous state could NOT be confirmed after the restoration, retried at the next pass", LOG_ERR);
        }
        return $restored;
    }

    /**
     * Relit l'état de la commande en base et le compare à l'état d'avant : statut (jamais abaissé : une commande plus avancée est conforme),
     * drapeau « facturée ». Une commande introuvable, annulée ou repassée en brouillon par un humain n'a rien à rétablir.
     *
     * @param  int   $orderId  Commande
     * @param  array $snapshot Instantané de l'état d'avant
     * @return bool
     */
    private function orderStateIsRestored($orderId, array $snapshot)
    {
        $statusBefore = (int) $snapshot['order_status_before'];
        $billedBefore = isset($snapshot['order_billed_before']) ? (int) $snapshot['order_billed_before'] : 0;
        $resql = $this->db->query("SELECT fk_statut, facture FROM " . MAIN_DB_PREFIX . "commande WHERE rowid = " . ((int) $orderId));
        if (!$resql) {
            return false; // illisible : on ne conclut pas
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        if (!$obj || (int) $obj->fk_statut < Commande::STATUS_VALIDATED) {
            return true;
        }
        if ($statusBefore === Commande::STATUS_CLOSED && (int) $obj->fk_statut !== Commande::STATUS_CLOSED) {
            return false;
        }
        if ($statusBefore === Commande::STATUS_SHIPMENTONPROCESS && (int) $obj->fk_statut < Commande::STATUS_SHIPMENTONPROCESS) {
            return false;
        }
        return !($billedBefore > 0 && (int) $obj->facture === 0);
    }

    /**
     * Rétablit sur la nouvelle expédition les liens autres que commande -> expédition (facture, projet…) et le drapeau `billed` (cœur 24).
     *
     * @param  int   $newId    Nouvelle expédition
     * @param  array $snapshot Instantané de l'ancienne
     * @return void
     */
    private function restoreLinks($newId, array $snapshot)
    {
        foreach ((array) ($snapshot['links'] ?? array()) as $link) {
            $source = ((int) $link['fk_source']);
            $target = ((int) $link['fk_target']);
            if (in_array($link['sourcetype'], array('shipping', 'expedition'), true) && $source === (int) $snapshot['id']) {
                $source = (int) $newId;
            }
            if (in_array($link['targettype'], array('shipping', 'expedition'), true) && $target === (int) $snapshot['id']) {
                $target = (int) $newId;
            }
            $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "element_element (fk_source, sourcetype, fk_target, targettype) SELECT " . $source . ", '" . $this->db->escape($link['sourcetype']) . "', "
                . $target . ", '" . $this->db->escape($link['targettype']) . "' FROM (SELECT 1 AS one) AS single_row WHERE NOT EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "element_element"
                . " WHERE fk_source = " . $source . " AND sourcetype = '" . $this->db->escape($link['sourcetype']) . "' AND fk_target = " . $target . " AND targettype = '" . $this->db->escape($link['targettype']) . "')");
        }
        if (isset($snapshot['billed']) && $snapshot['billed'] !== null && (int) $snapshot['billed'] > 0) {
            $this->db->query("UPDATE " . MAIN_DB_PREFIX . "expedition SET billed = " . ((int) $snapshot['billed']) . " WHERE rowid = " . ((int) $newId));
        }
        // contacts de l'ancienne expédition (idempotent : un contact déjà posé sur la nouvelle n'est pas dupliqué)
        foreach ((array) ($snapshot['contacts'] ?? array()) as $contact) {
            $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "element_contact (datecreate, statut, element_id, fk_c_type_contact, fk_socpeople) SELECT '" . $this->db->idate($this->now()) . "', " . ((int) $contact['statut'])
                . ", " . ((int) $newId) . ", " . ((int) $contact['fk_c_type_contact']) . ", " . ((int) $contact['fk_socpeople']) . " FROM (SELECT 1 AS one) AS single_row WHERE NOT EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "element_contact"
                . " WHERE element_id = " . ((int) $newId) . " AND fk_c_type_contact = " . ((int) $contact['fk_c_type_contact']) . " AND fk_socpeople = " . ((int) $contact['fk_socpeople']) . ")");
        }
    }

    /**
     * Recopie sur la nouvelle expédition ce qui est SÛR à reprendre de l'ancienne (la recréation repart du fulfillment Shopify, qui ne porte
     * ni notes ni date de livraison saisies à la main ni champs complémentaires) : note publique (si la nouvelle est vide), lignes de la note
     * privée qui ne sont pas du module (jamais le marqueur `fulfillment_id=` ni les marqueurs d'adoption ou de quarantaine), date de livraison,
     * suivi (si la nouvelle n'en a pas), champs complémentaires. Idempotent (une reprise ne duplique rien).
     *
     * @param  int   $newId    Nouvelle expédition
     * @param  array $snapshot Instantané de l'ancienne
     * @return void
     */
    private function restoreCopiedData($newId, array $snapshot)
    {
        $newId = (int) $newId;
        $resql = $this->db->query("SELECT tracking_number, note_public, note_private FROM " . MAIN_DB_PREFIX . "expedition WHERE rowid = " . $newId . " AND entity = " . $this->entity);
        $current = $resql ? $this->db->fetch_object($resql) : null;
        if ($resql) {
            $this->db->free($resql);
        }
        if (!$current) {
            return;
        }
        $sets = array();
        if (!empty($snapshot['note_public']) && trim((string) $current->note_public) === '') {
            $sets[] = "note_public = '" . $this->db->escape((string) $snapshot['note_public']) . "'";
        }
        $extraNote = self::manualNoteLines(isset($snapshot['note_private']) ? (string) $snapshot['note_private'] : '');
        if ($extraNote !== '' && strpos((string) $current->note_private, $extraNote) === false) {
            $sets[] = "note_private = '" . $this->db->escape(rtrim((string) $current->note_private) . "\n" . $extraNote) . "'";
        }
        if (!empty($snapshot['date_delivery'])) {
            $sets[] = "date_delivery = '" . $this->db->escape((string) $snapshot['date_delivery']) . "'";
        }
        if (!empty($snapshot['tracking_number']) && trim((string) $current->tracking_number) === '') {
            $sets[] = "tracking_number = '" . $this->db->escape((string) $snapshot['tracking_number']) . "'";
        }
        $problem = '';
        // Une seule transaction pour toute la recopie : un échec n'en laisse pas la moitié (le contrôle qui suit juge la nouvelle expédition)
        $this->db->begin();
        if (!empty($sets) && !$this->db->query("UPDATE " . MAIN_DB_PREFIX . "expedition SET " . implode(', ', $sets) . " WHERE rowid = " . $newId . " AND entity = " . $this->entity)) {
            $problem = 'shipment data: ' . $this->db->lasterror();
        }
        if ($problem === '') {
            $problem = $this->copyExtrafields($newId, (array) ($snapshot['extrafields'] ?? array()));
        }
        if ($problem !== '') {
            $this->db->rollback();
            $this->log("KitExpeditionRepair::restoreCopiedData - shipment #" . $newId . " : data of the replaced shipment NOT copied (" . $problem . ")", LOG_ERR);
            ActionLogger::logOnce($this->db, $this->entity, ActionLogger::TYPE_EXPEDITION_REPAIR_REVIEW, 'shipping', $newId, ActionLogger::RESULT_SKIPPED,
                'Expédition #' . $newId . ' recréée : notes, date de livraison ou champs complémentaires de l\'ancienne expédition non recopiés (' . ExpeditionRepairLedger::truncateChars($problem, 150) . ')', $this->storeArgument());
            return;
        }
        if ($this->db->commit() <= 0) {
            $this->log("KitExpeditionRepair::restoreCopiedData - shipment #" . $newId . " : commit of the copied data failed (" . $this->db->lasterror() . "), data NOT copied", LOG_ERR);
            ActionLogger::logOnce($this->db, $this->entity, ActionLogger::TYPE_EXPEDITION_REPAIR_REVIEW, 'shipping', $newId, ActionLogger::RESULT_SKIPPED,
                'Expédition #' . $newId . ' recréée : notes, date de livraison ou champs complémentaires de l\'ancienne expédition non recopiés (validation de la transaction en échec)', $this->storeArgument());
        }
    }

    /**
     * Recopie les champs complémentaires de l'ancienne expédition sur la nouvelle : seulement les colonnes qui EXISTENT dans la table réelle
     * (un champ supprimé ou renommé depuis l'instantané est ignoré), entourées de guillemets inversés, et seulement celles que la nouvelle
     * expédition n'a pas déjà renseignées (les triggers tiers posent des valeurs propres à la nouvelle expédition : jamais écrasées). Pas de
     * DELETE : une ligne existante est mise à jour, sinon créée. Les retours des requêtes sont lus.
     *
     * @param  int                 $newId  Nouvelle expédition
     * @param  array<string,mixed> $extras Champs de l'instantané (colonne => valeur)
     * @return string '' si réussi ; sinon motif
     */
    private function copyExtrafields($newId, array $extras)
    {
        if (empty($extras)) {
            return '';
        }
        $table = MAIN_DB_PREFIX . 'expedition_extrafields';
        $columns = array();
        $resql = $this->db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $this->db->escape($table) . "'");
        if (!$resql) {
            return 'extrafields columns unreadable: ' . $this->db->lasterror();
        }
        while ($obj = $this->db->fetch_object($resql)) {
            $columns[(string) $obj->COLUMN_NAME] = true;
        }
        $this->db->free($resql);
        if (empty($columns)) {
            return 'extrafields table not found';
        }
        $resql = $this->db->query("SELECT * FROM " . $table . " WHERE fk_object = " . ((int) $newId));
        if (!$resql) {
            return 'extrafields unreadable: ' . $this->db->lasterror();
        }
        $currentRow = $this->db->fetch_object($resql);
        $this->db->free($resql);
        $toWrite = array();
        foreach ($extras as $column => $value) {
            $column = (string) $column;
            if (!preg_match('/^[A-Za-z0-9_]+$/', $column) || !isset($columns[$column]) || in_array($column, array('rowid', 'tms', 'fk_object', 'import_key'), true)) {
                continue; // champ supprimé ou renommé depuis l'instantané : rien à recopier
            }
            if ($currentRow && isset($currentRow->$column) && trim((string) $currentRow->$column) !== '') {
                continue; // valeur propre à la nouvelle expédition : jamais écrasée
            }
            $toWrite[$column] = (string) $value;
        }
        if (empty($toWrite)) {
            return '';
        }
        if ($currentRow) {
            $sets = array();
            foreach ($toWrite as $column => $value) {
                $sets[] = '`' . $column . "` = '" . $this->db->escape($value) . "'";
            }
            $ok = $this->db->query("UPDATE " . $table . " SET " . implode(', ', $sets) . " WHERE fk_object = " . ((int) $newId));
        } else {
            $quoted = array();
            $values = array();
            foreach ($toWrite as $column => $value) {
                $quoted[] = '`' . $column . '`';
                $values[] = "'" . $this->db->escape($value) . "'";
            }
            $ok = $this->db->query("INSERT INTO " . $table . " (fk_object, " . implode(', ', $quoted) . ") VALUES (" . ((int) $newId) . ", " . implode(', ', $values) . ")");
        }
        return $ok ? '' : 'extrafields write: ' . $this->db->lasterror();
    }

    /**
     * Lignes d'une note privée saisies par un humain : tout sauf les lignes du module (`[Doli2Shop] ...`) et toute ligne portant le marqueur
     * d'identifiant de fulfillment (recopier ce marqueur ferait revendiquer deux fois le même fulfillment).
     *
     * @param  string $note Note privée de l'ancienne expédition
     * @return string Lignes à reporter ('' si aucune)
     */
    public static function manualNoteLines($note)
    {
        $kept = array();
        foreach (preg_split('/\r\n|\r|\n/', $note) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || strpos($trimmed, '[Doli2Shop]') === 0 || strpos($trimmed, ExpeditionAdoption::MARKER) !== false) {
                continue;
            }
            $kept[] = $trimmed;
        }
        return implode("\n", $kept);
    }

    /**
     * Contrôle de la nouvelle expédition : ses lignes écrites par le cœur sont EXACTEMENT le plan que le code actuel écrit pour ce fulfillment
     * (le plan est recalculé SANS la nouvelle expédition dans la couverture). Le contrôle de cohérence des brouillons de la 2.6.11 n'est pas
     * utilisé ici : son repérage des « composants orphelins » prend à tort un kit imbriqué pour un défaut.
     *
     * @param  int    $newId                Expédition recréée
     * @param  int    $orderId              Commande
     * @param  array  $fulfillment          Fulfillment Shopify
     * @param  bool   $isPartial            Fulfillment partiel
     * @param  bool   $linesFromFulfillment Mode des lignes
     * @return string '' si cohérente
     */
    protected function verifyRecreated($newId, $orderId, array $fulfillment, $isPartial, $linesFromFulfillment)
    {
        $resql = $this->db->query("SELECT fk_statut FROM " . MAIN_DB_PREFIX . "expedition WHERE rowid = " . ((int) $newId) . " AND entity = " . $this->entity);
        $statusRow = $resql ? $this->db->fetch_object($resql) : null;
        if ($resql) {
            $this->db->free($resql);
        }
        if (!$statusRow) {
            return 'the recreated shipment is not readable';
        }
        if ((int) $statusRow->fk_statut < 1) {
            // brouillon resté brouillon (validation refusée : stock, droit, trigger tiers) : la suppression a remis le stock, la nouvelle ne l'a pas repris
            return self::NOT_VALIDATED_PREFIX . (int) $statusRow->fk_statut . ')';
        }
        if ((int) $statusRow->fk_statut === 1 && $this->stockMovesOnClosure()) {
            // 2.6.13 (AC6) : sur la règle « à la clôture », une expédition validée NON close n'a écrit aucun mouvement de stock : jamais « vérifiée »
            return self::NOT_CLOSED_PREFIX . '1)';
        }
        return $this->describeDraftPlanDivergence($newId, $orderId, $fulfillment, $isPartial, $linesFromFulfillment);
    }

    /**
     * Les lignes de l'expédition recréée (brouillon ou non) sont-elles exactement celles du plan du fulfillment ? Fin du contrôle après réparation,
     * partagée avec la comparaison d'un brouillon en attente avant sa validation (R1).
     *
     * @param  int   $newId                Expédition recréée
     * @param  int   $orderId              Commande
     * @param  array $fulfillment          Fulfillment Shopify
     * @param  bool  $isPartial            Commande partiellement expédiée
     * @param  bool  $linesFromFulfillment Lignes du fulfillment (sinon de la commande)
     * @return string '' : conforme ; sinon description de l'écart
     */
    protected function describeDraftPlanDivergence($newId, $orderId, array $fulfillment, $isPartial, $linesFromFulfillment)
    {
        $guard = new ExpeditionDraftGuard($this->db, $this->entity);
        $written = $guard->readLineQuantities($newId);
        if ($written === null || empty($written)) {
            return 'the lines of the recreated shipment could not be read or are empty';
        }
        $order = new Commande($this->db);
        if ($order->fetch($orderId) <= 0) {
            return 'order unreadable';
        }
        $order->fetch_lines();
        $plan = $this->manager->previewExpeditionPlan($order, $fulfillment, $isPartial, $linesFromFulfillment, array((int) $newId));
        if ($plan === null) {
            return 'plan unreadable';
        }
        return ExpeditionDraftGuard::describeDivergence(ExpeditionAdoption::foldLineQuantities($plan['lines']), $written);
    }

    /**
     * @param  int $expeditionId Expédition
     * @return string Référence
     */
    private function expeditionRef($expeditionId)
    {
        $resql = $this->db->query("SELECT ref FROM " . MAIN_DB_PREFIX . "expedition WHERE rowid = " . ((int) $expeditionId));
        $obj = $resql ? $this->db->fetch_object($resql) : null;
        return $obj ? (string) $obj->ref : ('#' . (int) $expeditionId);
    }

    // =====================================================================================================
    // Verrou de commande
    // =====================================================================================================

    /**
     * @param  string $lockName Nom du verrou
     * @return bool
     */
    private function acquireOrderLock($lockName)
    {
        $resql = $this->db->query("SELECT GET_LOCK('" . $this->db->escape($lockName) . "', 5) AS locked");
        if (!$resql) {
            return false;
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return $obj && (int) $obj->locked === 1;
    }

    /**
     * @param  string $lockName Nom du verrou
     * @return void
     */
    private function releaseOrderLock($lockName)
    {
        $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($lockName) . "')");
    }
}
