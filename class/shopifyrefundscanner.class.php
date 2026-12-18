<?php
/**
 * @file        class/shopifyrefundscanner.class.php
 * @brief       Passage « remboursements » du cron de rattrapage : relit les commandes remboursées modifiées depuis un curseur
 *
 * Story remboursement-shopify-avoir-et-retour-stock (2.6.3, lot L2). Filet des déclencheurs par webhook : un webhook peut
 * être perdu, rejeté, trop gros, ou arriver avant la commande (mesuré : aucun `orders/updated` à la création du
 * remboursement du cas réel). Par boutique, SANS webhook, écran ni texte :
 *  1. reprise des lignes `avoir` dont le paiement négatif est différé (transaction PENDING devenue SUCCESS), 20 par passe ;
 *  2. scan LÉGER (`id updatedAt refunds { legacyResourceId }`, tri `UPDATED_AT` croissant) des commandes remboursées
 *     modifiées depuis le curseur, filtrage LOCAL sur `llx_doli2shop_refunds`, relecture détaillée des seules commandes à
 *     remboursement inconnu (50 par passe), puis ShopifyRefundService::reconcile() (idempotent par id de remboursement).
 *
 * Curseur : `StoreSettings` (clé REFUND_SCAN_CURSOR) pour une boutique ; pour le chemin sans boutique (`StoreSettings::set()`
 * refuse `storeId <= 0`), la constante globale DOLI2SHOP_REFUND_SCAN_CURSOR écrite par `dolibarr_set_const`. Jamais de
 * repli sur la constante globale pour une boutique (la boutique A ne lit jamais le curseur de la boutique B). Nouveau
 * curseur = min(dernier `updatedAt` traité, maintenant - 1 h) : l'index de recherche de Shopify est à cohérence différée,
 * l'idempotence du registre absorbe les relectures. Un échec PERMANENT (commande non liée, introuvable, ligne `manuel`)
 * compte comme TRAITÉ ; un échec transitoire arrête la passe à cette commande (le curseur n'avance pas au-delà) et incrémente
 * un compteur d'échecs par commande : abandon journalisé après 5 passes.
 *
 * Résultats dans le JOURNAL seulement (sortie CRON, tableau retourné et `$globalResult` du cron inchangés).
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.14
 * @since       2.6.3
 * @link        https://doli2shop.ptitetete.org
 */

// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}

require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/storesettings.class.php';
require_once dirname(__FILE__) . '/webhookstateverifier.class.php';
require_once dirname(__FILE__) . '/shopifyrefundservice.class.php';
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';
if (defined('DOL_DOCUMENT_ROOT')) {
    @include_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php'; // dolibarr_set_const() : absent en CRON hors contexte admin
}

class ShopifyRefundScanner
{
    use LoggerTrait;

    const CURSOR_KEY = 'REFUND_SCAN_CURSOR';
    const FAILURES_KEY = 'REFUND_SCAN_FAILURES';
    /** Commandes à reprendre faute de facture exploitable : {idCommandeShopify: horodatage du premier constat}. */
    const DEFERRED_KEY = 'REFUND_SCAN_DEFERRED';
    /** Jour (UTC) du dernier WARNING « scope read_all_orders manquant » (un par jour). */
    const SCOPE_WARNED_KEY = 'REFUND_SCAN_SCOPE_WARNED';
    /** Jour (UTC) du dernier WARNING « panne globale persistante ». */
    const INFRA_WARNED_KEY = 'REFUND_SCAN_INFRA_WARNED';
    /** Durée minimale depuis le PREMIER échec avant d'abandonner une commande (en plus de FAILURE_LIMIT passes). */
    const ABANDON_MIN_SECONDS = 86400;
    /** Échec propre à la COMMANDE (réponse inexploitable, exception) : abandon 7 jours après le premier échec. */
    const ORDER_FAILURE_ABANDON_SECONDS = 604800;

    /** Relectures DÉTAILLÉES (fetchOrderRefunds) par passe. */
    const MAX_DETAIL_READS = 50;
    /** Pages de scan léger par passe (50 commandes par page). */
    const MAX_PAGES = 10;
    const PAGE_SIZE = 50;
    /** Reprises de paiement différé par passe. */
    const MAX_PAYMENT_RESUMES = 20;
    /** Passes en échec transitoire avant abandon journalisé d'une commande. */
    const FAILURE_LIMIT = 5;
    /** Recouvrement du curseur (secondes). */
    const OVERLAP_SECONDS = 3600;
    /** Au-delà, Shopify ne rend plus les commandes sans le scope `read_all_orders`. */
    const SCOPE_WINDOW_DAYS = 60;
    /** Nombre maximal de commandes mémorisées dans le compteur d'échecs. */
    const MAX_TRACKED_FAILURES = 100;

    /** @var object */
    private $db;

    /** @var int */
    private $entity;

    /** @var object|null Boutique (null = chemin historique sans boutique) */
    private $store;

    /** @var WebhookStateVerifier */
    private $verifier;

    /** @var object ShopifyOrderManager de la boutique */
    private $orderManager;

    /** @var StoreSettings */
    private $storeSettings;

    /** @var array{tags: string[], readable: bool}|null Tags d'exclusion des commandes de la boutique, lus une fois par passage (2.6.14) */
    private $excludedTags = null;

    /** @var int Fenêtre du premier passage (heures) */
    private $lookbackHours;

    /** @var array Compteurs de la dernière passe (journal et tests, jamais la sortie CRON) */
    public $stats = array();

    /**
     * @param object               $db            Database handler
     * @param int                  $entity        Entité
     * @param object|null          $store         Boutique (null = chemin historique)
     * @param WebhookStateVerifier $verifier      Relecture (jeton de la boutique)
     * @param object               $orderManager  Gestionnaire de commandes de la boutique
     * @param int                  $lookbackHours Fenêtre du premier passage (DOLI2SHOP_CATCHUP_LOOKBACK_HOURS)
     * @param StoreSettings|null   $storeSettings Réglages par boutique (test)
     */
    public function __construct($db, $entity, $store, $verifier, $orderManager, $lookbackHours = 168, $storeSettings = null)
    {
        $this->db = $db;
        $this->entity = (int) $entity > 0 ? (int) $entity : 1;
        $this->store = $store;
        $this->verifier = $verifier;
        $this->orderManager = $orderManager;
        $this->lookbackHours = max(1, (int) $lookbackHours);
        $this->storeSettings = $storeSettings !== null ? $storeSettings : new StoreSettings($db);
    }

    /**
     * Tags d'exclusion des commandes de la boutique (2.6.14, D12), lus une fois par passage : par le gestionnaire de commandes
     * quand il les expose (même lecteur que la porte d'import), sinon par le lecteur unique de la bibliothèque.
     * Correctifs de review : `readable` = false (réglages illisibles, Edge M1) n'est jamais « liste vide » ; une boutique
     * (storeId > 0) dont l'objet ne dit pas `is_default` vaut `readable` = false (2e passe, Blind L3 / Edge L4) : ni la liste
     * globale d'une autre boutique, ni une liste vide.
     *
     * @return array{tags: string[], readable: bool}
     * @since  2.6.14
     */
    private function getExcludedTags()
    {
        if ($this->excludedTags === null) {
            if (is_object($this->orderManager) && method_exists($this->orderManager, 'readOrderExcludedTags')) {
                $this->excludedTags = $this->orderManager->readOrderExcludedTags();
            } elseif (is_object($this->orderManager) && method_exists($this->orderManager, 'getOrderExcludedTags')) {
                $this->excludedTags = array('tags' => $this->orderManager->getOrderExcludedTags(), 'readable' => true);
            } else {
                $storeId = $this->getStoreId();
                if ($storeId > 0 && (!is_object($this->store) || !property_exists($this->store, 'is_default'))) {
                    // Correctifs de review 2e passe (Blind L3, Edge L4) : boutique dont on ne sait pas si elle est la boutique par
                    // défaut = rien n'est décidé (`readable` = false : l'entrée reste, aucune ligne `manuel`), jamais la liste
                    // GLOBALE appliquée à une secondaire (D6) ni une liste vide (fail-open). Même incertitude que storeFilter().
                    $this->excludedTags = array('tags' => array(), 'readable' => false);
                    // 3e passe (Blind L2, Gap LOW-3) : incertitude STRUCTURELLE (pas une panne passagère) : les entrées différées
                    // échues restent tant qu'elle dure ; dit au journal une fois par passage (tags lus une fois par passage).
                    // Borne d'âge de ces entrées : story 2.7.1 commandes-tag-exclusion-review-low-restants.
                    $this->log("ShopifyRefundScanner::getExcludedTags - store=" . $storeId . " without is_default: exclusion tags not decided,"
                        . " aged deferred refund entries are kept", LOG_WARNING);
                } else {
                    $isDefaultStore = $storeId <= 0 || !empty($this->store->is_default);
                    $this->excludedTags = doli2shopReadOrderExcludedTags($this->storeSettings, $storeId, $isDefaultStore);
                }
            }
        }
        return $this->excludedTags;
    }

    /**
     * Fabrique protégée du service (seam de test).
     *
     * @return ShopifyRefundService
     */
    protected function createRefundService()
    {
        $settings = method_exists($this->orderManager, 'getRefundSettings') ? $this->orderManager->getRefundSettings() : array();
        return new ShopifyRefundService($this->db, $this->entity, $this->getStoreId(), $this->orderManager, $settings);
    }

    /**
     * @return int Rowid de la boutique (0 = chemin historique)
     */
    private function getStoreId()
    {
        return (int) ($this->store->rowid ?? 0);
    }

    /**
     * Heure courante (seam de test).
     *
     * @return int
     */
    protected function now()
    {
        return time();
    }

    // =========================================================================
    // État persistant : curseur et compteur d'échecs
    // =========================================================================

    /**
     * Lit un état. Boutique : valeur PROPRE à la boutique, jamais de repli sur la constante globale. Sans boutique : la
     * constante globale DOLI2SHOP_<clé>.
     *
     * @param  string $key Clé
     * @return string '' si absent
     */
    public function readState($key)
    {
        $storeId = $this->getStoreId();
        if ($storeId > 0) {
            if (!$this->storeSettings->hasOverride($storeId, $key)) {
                return '';
            }
            return (string) $this->storeSettings->get($storeId, $key, '');
        }
        return (string) getDolGlobalString('DOLI2SHOP_' . $key);
    }

    /**
     * Écrit un état (`StoreSettings::set` pour une boutique ; `dolibarr_set_const` sans boutique, `set()` refusant
     * `storeId <= 0`).
     *
     * @param  string $key   Clé
     * @param  string $value Valeur
     * @return bool
     */
    public function writeState($key, $value)
    {
        $storeId = $this->getStoreId();
        if ($storeId > 0) {
            return $this->storeSettings->set($storeId, $key, $value) > 0;
        }
        return dolibarr_set_const($this->db, 'DOLI2SHOP_' . $key, $value, 'chaine', 0, '', $this->entity) > 0;
    }

    // =========================================================================
    // Passage
    // =========================================================================

    /**
     * Exécute le passage (reprises de paiement, reprises des remboursements différés, puis scan). Ne lève jamais d'exception
     * vers l'appelant : tout est journalisé.
     *
     * @param  User|null $user Utilisateur de traitement (celui du CRON) ; absent = rien d'écrit, WARNING (jamais un échec compté)
     * @return array Compteurs (journal et tests)
     */
    public function run($user)
    {
        global $conf;

        $this->stats = array('resumed' => 0, 'scanned' => 0, 'known' => 0, 'detail_reads' => 0, 'processed' => 0,
            'transient' => 0, 'abandoned' => 0, 'deferred_retried' => 0, 'excluded' => 0, 'cursor_before' => '', 'cursor_after' => '', 'stopped' => '');
        $this->excludedTags = null; // 2.6.14 : relu à chaque passage
        $label = isset($this->store->shop_domain) ? $this->store->shop_domain : 'entity-fallback';

        if (!is_object($user)) {
            $this->stats['stopped'] = 'no_user';
            $this->log("ShopifyRefundScanner::run - store=" . doli2shopNeutralizeForLog($label, 80) . ": no processing user in this context, refund pass skipped (nothing written, no failure counted)", LOG_WARNING);
            return $this->stats;
        }

        // Anti-boucle : tout chemin hors webhook pose le même drapeau que handleWebhook()
        $flagWasSet = !empty($conf->global->SHOPIFY_INTEGRATION_PROCESSING_WEBHOOK);
        $conf->global->SHOPIFY_INTEGRATION_PROCESSING_WEBHOOK = 1;
        try {
            $this->warnDailyIfScopeMissing($label);
            $this->resumeDeferredPayments($user);
            $this->retryDeferredOrders($user);
            $this->scan($user);
            $this->log("ShopifyRefundScanner::run - store=" . doli2shopNeutralizeForLog($label, 80)
                . " resumed=" . $this->stats['resumed'] . " deferred_retried=" . $this->stats['deferred_retried'] . " scanned=" . $this->stats['scanned'] . " known=" . $this->stats['known']
                . " detail_reads=" . $this->stats['detail_reads'] . " processed=" . $this->stats['processed']
                . " transient=" . $this->stats['transient'] . " abandoned=" . $this->stats['abandoned']
                . ($this->stats['excluded'] > 0 ? " excluded_by_tag=" . $this->stats['excluded'] : '')
                . ($this->stats['stopped'] !== '' ? " stopped=" . $this->stats['stopped'] : ''), LOG_INFO);
        } catch (\Throwable $e) {
            $this->log("ShopifyRefundScanner::run - " . get_class($e) . " (store=" . doli2shopNeutralizeForLog($label, 80) . "): " . doli2shopNeutralizeForLog($e->getMessage(), 200) . " — the pass is abandoned, the cron goes on", LOG_WARNING);
        } finally {
            if (!$flagWasSet) {
                unset($conf->global->SHOPIFY_INTEGRATION_PROCESSING_WEBHOOK);
            }
        }
        return $this->stats;
    }

    /**
     * Le scope `read_all_orders` manque (ou est indéterminé) : WARNING au plus UNE fois par jour et par boutique. Sans lui,
     * Shopify ne rend plus les commandes de plus de 60 jours : leurs remboursements ne sont ni lus ni traités.
     *
     * @param  string $label Boutique (journal)
     * @return void
     */
    private function warnDailyIfScopeMissing($label)
    {
        $scope = $this->verifier->hasAccessScope('read_all_orders');
        if ($scope === true) {
            return;
        }
        $today = gmdate('Y-m-d', $this->now());
        if ($this->readState(self::SCOPE_WARNED_KEY) === $today) {
            return;
        }
        $this->writeState(self::SCOPE_WARNED_KEY, $today);
        $this->log("ShopifyRefundScanner::warnDailyIfScopeMissing - store=" . doli2shopNeutralizeForLog($label, 80) . ": the read_all_orders scope is "
            . ($scope === null ? 'indeterminate (read failed)' : 'NOT granted') . ": refunds of orders older than " . self::SCOPE_WINDOW_DAYS . " days cannot be read, to handle by hand", LOG_WARNING);
    }

    /**
     * Reprise des paiements négatifs différés (lignes `avoir` sans paiement, remboursement de moins de 30 jours), bornée, avec
     * rotation de `tms` : une transaction PENDING qui ne passe jamais ne monopolise pas la passe.
     *
     * @param  User $user Utilisateur
     * @return void
     */
    private function resumeDeferredPayments($user)
    {
        // Le registre ne reste jamais à `avoir` sans fin : au-delà de 30 jours, terminal (`pending_expired`) avec un WARNING
        $expired = ShopifyRefundService::expireStalePendingPayments($this->db, $this->entity, $this->storeFilter('fk_store'));
        if ($expired > 0) {
            $this->log("ShopifyRefundScanner::resumeDeferredPayments - " . $expired . " credit note(s) without payment older than " . ShopifyRefundService::PENDING_PAYMENT_DAYS . " days set to avoir_sans_paiement [pending_expired] (to check by hand)", LOG_WARNING);
        }
        $sql = "SELECT r.fk_commande, o.shopifyOrderId"
            . " FROM " . MAIN_DB_PREFIX . "doli2shop_refunds r"
            . " INNER JOIN " . MAIN_DB_PREFIX . "doli2shop_orders o ON o.fk_commande = r.fk_commande AND o.entity = r.entity"
            . " WHERE r.entity = " . $this->entity
            . " AND r.status = '" . ShopifyRefundService::STATUS_AVOIR . "'"
            . " AND r.fk_facture_avoir > 0 AND (r.fk_paiement IS NULL OR r.fk_paiement = 0)"
            . " AND r.refund_date > DATE_SUB(NOW(), INTERVAL " . ShopifyRefundService::PENDING_PAYMENT_DAYS . " DAY)"
            . $this->storeFilter('r.fk_store')
            . " GROUP BY r.fk_commande, o.shopifyOrderId"
            . " ORDER BY MIN(r.tms) ASC LIMIT " . self::MAX_PAYMENT_RESUMES;
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("ShopifyRefundScanner::resumeDeferredPayments - SQL error: " . $this->db->lasterror(), LOG_WARNING);
            return;
        }
        $pending = array();
        $num = (int) $this->db->num_rows($resql);
        for ($i = 0; $i < $num; $i++) {
            $obj = $this->db->fetch_object($resql);
            if (!$obj) {
                break;
            }
            $pending[] = array((int) $obj->fk_commande, (string) $obj->shopifyOrderId);
        }
        $this->db->free($resql);

        foreach ($pending as $entry) {
            $this->stats['resumed']++;
            $this->reconcileOrder($entry[0], $entry[1], $user, array());
            // Rotation : la ligne reprise passe en queue, qu'elle ait abouti ou non
            $this->db->query("UPDATE " . MAIN_DB_PREFIX . "doli2shop_refunds SET tms = NOW()"
                . " WHERE entity = " . $this->entity . " AND fk_commande = " . ((int) $entry[0])
                . " AND status = '" . ShopifyRefundService::STATUS_AVOIR . "' AND (fk_paiement IS NULL OR fk_paiement = 0)");
        }
    }

    /**
     * Reprise des commandes dont un remboursement n'a PAS pu être traité faute de facture exploitable (absente ou brouillon) ou
     * dont la commande Dolibarr n'est pas encore importée : relues indépendamment du curseur, par ordre du plus ancien dernier
     * essai (aucune famine : le budget de la passe tourne sur toute la liste), jusqu'à 8 jours après le premier constat.
     * AUCUNE entrée ne disparaît sans ligne au registre : au terme, un dernier reconcile (qui passe `manuel` avec sa raison les
     * remboursements restés sans facture), puis `recordAbandoned` pour tout ce qui reste en échec ou non importé.
     *
     * @param  User $user Utilisateur
     * @return void
     */
    private function retryDeferredOrders($user)
    {
        $deferred = $this->loadDeferred();
        if (empty($deferred)) {
            return;
        }
        $now = $this->now();
        $limit = (ShopifyRefundService::DEFER_DAYS + 1) * 86400;
        uasort($deferred, static function ($a, $b) {
            return $a['last'] <=> $b['last'];
        });
        $handled = 0;
        foreach ($deferred as $shopifyOrderId => $entry) {
            if ($handled >= self::MAX_PAYMENT_RESUMES) {
                break; // budget : les non traités passent en tête au prochain passage (tri sur `last`)
            }
            $handled++;
            $this->stats['deferred_retried']++;
            $aged = ($now - $entry['first']) > $limit;
            $deferred[$shopifyOrderId]['last'] = $now;
            $dolibarrOrderId = $this->findDolibarrOrderId((string) $shopifyOrderId);

            if (!$dolibarrOrderId) {
                if ($aged && $this->recordNotImported((string) $shopifyOrderId, $user)) {
                    unset($deferred[$shopifyOrderId]);
                }
                continue; // toujours pas importée : reprise au prochain passage
            }
            $result = $this->reconcileOrder($dolibarrOrderId, (string) $shopifyOrderId, $user, array());
            if ($result['status'] === 'processed') {
                unset($deferred[$shopifyOrderId]);
            } elseif ($result['status'] === 'infra') {
                continue; // panne globale : on garde l'entrée, quel que soit son âge
            } elseif ($aged) {
                $ids = !empty($result['failed_ids']) ? $result['failed_ids'] : $result['deferred_ids'];
                $this->createRefundService()->recordAbandoned($dolibarrOrderId, $ids, $result['message'] !== '' ? $result['message'] : 'still deferred after ' . ShopifyRefundService::DEFER_DAYS . ' days', $result['status'] === 'deferred' ? 'deferred_expired' : 'abandoned');
                unset($deferred[$shopifyOrderId]);
            }
        }
        $this->saveDeferred($deferred);
    }

    /**
     * Commande Shopify jamais importée au terme du délai : une ligne `manuel` (`order_not_imported`, sans commande Dolibarr) par
     * remboursement inconnu, lus chez Shopify. Une lecture en échec laisse l'entrée en place.
     *
     * @param  string $shopifyOrderId Identifiant Shopify
     * @param  User   $user           Utilisateur
     * @return bool   true = les lignes sont écrites (ou rien d'inconnu), l'entrée peut disparaître
     */
    private function recordNotImported($shopifyOrderId, $user)
    {
        // 2.6.14 (commandes-tag-shopify-exclusion-import, D12 c) : commande écartée par un tag d'exclusion de la boutique = non
        // importée PAR CHOIX : l'entrée disparaît sans ligne `manuel` (aucune tâche à traiter). Tags relus chez Shopify ; une
        // lecture en échec ne décide rien (chemin habituel ci-dessous).
        $excluded = $this->getExcludedTags();
        if (!$excluded['readable']) {
            // Correctif de review Edge M1 : réglages illisibles = on ne sait pas si la commande est exclue : l'entrée reste (aucune
            // ligne `manuel` écrite pour une commande peut-être écartée par choix), relue au passage suivant.
            return false;
        }
        $excludedTags = $excluded['tags'];
        if (!empty($excludedTags)) {
            $state = $this->verifier->fetchOrderState($shopifyOrderId);
            if ($state['result'] === WebhookStateVerifier::RESULT_NOT_FOUND) {
                return true; // Correctif de review Blind L2 : la commande n'existe plus chez Shopify (aucune seconde lecture)
            }
            if ($state['result'] !== WebhookStateVerifier::RESULT_OK || !is_array($state['data'])) {
                return false; // lecture en échec : rien n'est décidé, l'entrée reste (fail-closed, D3)
            }
            if (doli2shopOrderTagsMatchExclusion($state['data']['tags'] ?? null, $excludedTags) !== null) {
                $this->stats['excluded']++;
                $this->log("ShopifyRefundScanner::recordNotImported - Shopify order " . doli2shopNeutralizeForLog($shopifyOrderId, 30)
                    . " excluded by tag: not imported by design, no manual refund task recorded", LOG_INFO);
                return true;
            }
        }
        $read = $this->verifier->fetchOrderRefunds($shopifyOrderId, array());
        if ($read['result'] === WebhookStateVerifier::RESULT_NOT_FOUND) {
            return true; // la commande n'existe plus chez Shopify
        }
        if ($read['result'] !== WebhookStateVerifier::RESULT_OK) {
            return false;
        }
        $ids = array();
        foreach ($read['data']['refunds'] as $refund) {
            $ids[] = (string) $refund['id'];
        }
        $known = ShopifyRefundService::lookupKnownRefundIds($this->db, $this->entity, $ids);
        $unknown = $known === null ? $ids : array_values(array_diff($ids, $known));
        if (!empty($unknown)) {
            $this->createRefundService()->recordOrderNotImported($unknown);
        }
        return true;
    }

    /**
     * Scan léger des commandes remboursées modifiées depuis le curseur.
     *
     * Un échec propre à UNE commande (contenu du remboursement, réponse déterministe inexploitable, exception) ne coupe jamais la
     * passe : la commande suivante est traitée ; le curseur ne dépasse pas l'`updatedAt` de la première commande en échec non
     * abandonnée. Seules les pannes GLOBALES (liste en erreur, API, verrou, droit, utilisateur) interrompent la passe.
     *
     * @param  User $user Utilisateur
     * @return void
     */
    private function scan($user)
    {
        $now = $this->now();
        $cursorRaw = $this->readState(self::CURSOR_KEY);
        $cursorTs = ($cursorRaw !== '' && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $cursorRaw)) ? strtotime($cursorRaw) : false;
        $since = $cursorTs !== false ? $cursorTs : ($now - $this->lookbackHours * 3600);
        $this->stats['cursor_before'] = $cursorRaw;

        // Au-delà de 60 jours, Shopify ne rend rien sans le scope read_all_orders : indéterminé ou absent = WARNING, le
        // curseur n'avance jamais en silence
        if (($now - $since) > self::SCOPE_WINDOW_DAYS * 86400) {
            $scope = $this->verifier->hasAccessScope('read_all_orders');
            if ($scope !== true) {
                $this->stats['stopped'] = $scope === null ? 'scope_unknown' : 'scope_missing';
                $this->log("ShopifyRefundScanner::scan - cursor older than " . self::SCOPE_WINDOW_DAYS . " days and the read_all_orders scope is "
                    . ($scope === null ? 'indeterminate' : 'missing') . ": refund pass skipped, cursor NOT advanced", LOG_WARNING);
                return;
            }
        }

        $failures = $this->loadFailures();
        $deferred = $this->loadDeferred();
        $deferredChanged = false;
        $lastProcessedAt = null;
        $blockedTs = null; // updatedAt de la première commande en échec non abandonnée
        $stop = false;
        $detailReads = 0;
        $after = null;

        for ($page = 1; $page <= self::MAX_PAGES && !$stop; $page++) {
            $list = $this->verifier->fetchRefundedOrdersSince(gmdate('Y-m-d\TH:i:s\Z', $since), $after, self::PAGE_SIZE);
            if ($list['result'] !== WebhookStateVerifier::RESULT_OK) {
                $this->stats['stopped'] = 'list_error';
                $this->log("ShopifyRefundScanner::scan - light listing failed: " . doli2shopNeutralizeForLog($list['message'], 200) . ", cursor not advanced", LOG_WARNING);
                $stop = true;
                break;
            }
            foreach ($list['data']['orders'] as $listedOrder) {
                $this->stats['scanned']++;
                $knownIds = ShopifyRefundService::lookupKnownRefundIds($this->db, $this->entity, $listedOrder['refund_ids']);
                if ($knownIds !== null && count(array_diff($listedOrder['refund_ids'], $knownIds)) === 0) {
                    $this->stats['known']++;
                    $lastProcessedAt = $this->maxTimestamp($lastProcessedAt, $listedOrder['updated_at']);
                    continue;
                }
                $listedId = (string) $listedOrder['id'];
                // 2.6.14 (D12 b) : commande inconnue ET exclue par tag (tags de la liste légère) : ni reprise différée ni ligne de
                // registre, curseur avancé comme pour une commande traitée. `tags` absent de la liste = non exclue (inchangé).
                $excludedTags = $this->getExcludedTags()['tags'];
                if (!empty($excludedTags) && isset($listedOrder['tags']) && is_array($listedOrder['tags'])
                    && doli2shopOrderTagsMatchExclusion($listedOrder['tags'], $excludedTags) !== null
                    && !$this->findDolibarrOrderId($listedId)) {
                    if (isset($deferred[$listedId])) {
                        unset($deferred[$listedId]);
                        $deferredChanged = true;
                    }
                    $this->stats['excluded']++;
                    $lastProcessedAt = $this->maxTimestamp($lastProcessedAt, $listedOrder['updated_at']);
                    continue;
                }
                // Ne consomment PAS le budget de relectures : une commande déjà à reprendre (la reprise relit tous ses remboursements
                // inconnus) et une commande non liée (aucune lecture : elle entre dans les reprises)
                if (isset($deferred[$listedId])) {
                    $this->stats['processed']++;
                    $lastProcessedAt = $this->maxTimestamp($lastProcessedAt, $listedOrder['updated_at']);
                    continue;
                }
                if (!$this->findDolibarrOrderId($listedId)) {
                    $deferred[$listedId] = array('first' => $now, 'last' => 0);
                    $deferredChanged = true;
                    $this->stats['processed']++;
                    $lastProcessedAt = $this->maxTimestamp($lastProcessedAt, $listedOrder['updated_at']);
                    continue;
                }
                if ($detailReads >= self::MAX_DETAIL_READS) {
                    $this->stats['stopped'] = 'cap';
                    $stop = true;
                    break;
                }
                $detailReads++;
                $this->stats['detail_reads'] = $detailReads;
                $orderId = $listedOrder['id'];
                $unknownIds = $knownIds === null ? $listedOrder['refund_ids'] : array_values(array_diff($listedOrder['refund_ids'], $knownIds));

                $result = $this->processListedOrder($orderId, $user, $listedOrder['refund_ids']);
                $status = $result['status'];
                if ($status === 'infra') {
                    // Panne GLOBALE (API, throttling, verrou, droit, utilisateur) : jamais comptée, la passe s'arrête là
                    $this->stats['transient']++;
                    $this->stats['stopped'] = 'transient';
                    $this->warnInfraDaily($result['message']);
                    $blockedTs = $this->minTimestamp($blockedTs, $listedOrder['updated_at']);
                    $stop = true;
                    break;
                }
                if ($status === 'content' || $status === 'order') {
                    $this->stats['transient']++;
                    if (!isset($failures[$orderId]) && count($failures) >= self::MAX_TRACKED_FAILURES) {
                        // Le suivi plein ne remet JAMAIS l'horloge d'abandon des commandes déjà suivies à zéro : on refuse d'en suivre une nouvelle
                        $this->log("ShopifyRefundScanner::scan - failure tracking is full (" . self::MAX_TRACKED_FAILURES . " orders): order " . doli2shopNeutralizeForLog($orderId, 30) . " is NOT tracked (no abandonment clock) until a slot frees up", LOG_WARNING);
                        $blockedTs = $this->minTimestamp($blockedTs, $listedOrder['updated_at']);
                        continue;
                    }
                    $entry = isset($failures[$orderId]) ? $failures[$orderId] : array('n' => 0, 'first' => $now, 'kind' => $status);
                    $entry['n']++;
                    $entry['kind'] = $status;
                    $failures[$orderId] = $entry;
                    $elapsed = $now - $entry['first'];
                    // Contenu du remboursement : 5 passes ET 24 h ; échec propre à la commande : 7 jours depuis le premier échec
                    $abandon = ($status === 'content')
                        ? ($entry['n'] >= self::FAILURE_LIMIT && $elapsed >= self::ABANDON_MIN_SECONDS)
                        : ($elapsed >= self::ORDER_FAILURE_ABANDON_SECONDS);
                    if ($abandon) {
                        $this->stats['abandoned']++;
                        // Seuls les remboursements effectivement tentés et en échec passent `manuel` ; les autres restent à traiter
                        $ids = !empty($result['failed_ids']) ? $result['failed_ids'] : $unknownIds;
                        $written = $result['dolibarr_order_id'] > 0
                            ? $this->createRefundService()->recordAbandoned($result['dolibarr_order_id'], $ids, $result['message'], $status === 'order' ? 'order_failure' : 'abandoned') : 0;
                        $this->log("ShopifyRefundScanner::scan - order " . doli2shopNeutralizeForLog($orderId, 30) . " (" . $status . " failure) failed " . $entry['n'] . " passes over " . (int) ($elapsed / 3600)
                            . " h: ABANDONED (" . $written . " refund(s) recorded as manual), last cause: " . doli2shopNeutralizeForLog($result['message'], 200), LOG_ERR);
                        unset($failures[$orderId]);
                        $lastProcessedAt = $this->maxTimestamp($lastProcessedAt, $listedOrder['updated_at']);
                    } else {
                        $blockedTs = $this->minTimestamp($blockedTs, $listedOrder['updated_at']);
                    }
                    continue; // la commande suivante est traitée
                }
                unset($failures[$orderId]);
                if ($status === 'deferred') {
                    $deferred[$orderId] = isset($deferred[$orderId]) ? $deferred[$orderId] : array('first' => $now, 'last' => 0);
                    $deferredChanged = true;
                }
                $this->stats['processed']++;
                $lastProcessedAt = $this->maxTimestamp($lastProcessedAt, $listedOrder['updated_at']);
            }
            if (!$stop) {
                if (empty($list['data']['has_next']) || empty($list['data']['end_cursor'])) {
                    break;
                }
                if ($page >= self::MAX_PAGES) {
                    // Plafond de pages atteint SANS fin de liste : la suite est lue aux passages suivants (curseur avancé ou figé
                    // par une commande en échec : bornes d'abandon 24 h / 7 jours)
                    $this->stats['stopped'] = 'cap';
                    $this->log("ShopifyRefundScanner::scan - page cap (" . self::MAX_PAGES . " pages of " . self::PAGE_SIZE . ") reached before the end of the list: the rest is read at the next passes", LOG_WARNING);
                    break;
                }
                $after = $list['data']['end_cursor'];
            }
        }

        $this->saveFailures($failures);
        if ($deferredChanged) {
            $this->saveDeferred($deferred);
        }

        // Nouveau curseur : min(dernier traité, maintenant - 1 h, première commande en échec), JAMAIS en arrière
        $cap = $now - self::OVERLAP_SECONDS;
        if ($lastProcessedAt !== null) {
            $candidate = min(strtotime($lastProcessedAt), $cap);
        } elseif ($this->stats['stopped'] === '' && $blockedTs === null) {
            $candidate = $cap; // rien à traiter (liste vide) : on peut avancer jusqu'au recouvrement
        } else {
            $candidate = null; // échec avant tout traitement : le curseur ne bouge pas
        }
        if ($candidate !== null && $blockedTs !== null) {
            $candidate = min($candidate, strtotime($blockedTs));
        }
        if ($candidate !== null && $candidate > $since) {
            $newCursor = gmdate('Y-m-d\TH:i:s\Z', $candidate);
            if ($this->writeState(self::CURSOR_KEY, $newCursor)) {
                $this->stats['cursor_after'] = $newCursor;
            } else {
                $this->log("ShopifyRefundScanner::scan - cursor write failed: the same window will be read again next pass", LOG_WARNING);
            }
        }
    }

    /**
     * Panne GLOBALE persistante (API, throttling, verrou, droit, utilisateur) : un seul WARNING par jour et par boutique, jamais un
     * par passe (le détail de chaque passe reste en INFO). Elle ne compte jamais vers l'abandon : une panne qui dure garde la passe
     * interrompue sur la même commande (documenté dans la spec).
     *
     * @param  string $message Dernier message d'échec
     * @return void
     */
    private function warnInfraDaily($message)
    {
        $today = gmdate('Y-m-d', $this->now());
        if ($this->readState(self::INFRA_WARNED_KEY) === $today) {
            return;
        }
        $this->writeState(self::INFRA_WARNED_KEY, $today);
        $this->log("ShopifyRefundScanner::scan - the refund pass is interrupted by a GLOBAL failure (" . doli2shopNeutralizeForLog($message, 200) . "): never counted toward abandonment, retried every pass, this WARNING at most once a day", LOG_WARNING);
    }

    /**
     * @param  string|null $current   Date ISO courante
     * @param  string      $candidate Date ISO candidate
     * @return string La plus ancienne des deux
     */
    private function minTimestamp($current, $candidate)
    {
        if ($current === null || strtotime($candidate) < strtotime($current)) {
            return $candidate;
        }
        return $current;
    }

    /**
     * @param  string|null $current   Plus grand `updatedAt` traité jusqu'ici
     * @param  string      $candidate `updatedAt` de la commande traitée
     * @return string Le plus récent des deux
     */
    private function maxTimestamp($current, $candidate)
    {
        if ($current === null || strtotime($candidate) > strtotime($current)) {
            return $candidate;
        }
        return $current;
    }

    /**
     * Relecture détaillée d'une commande listée, puis réconciliation. Une commande Shopify non liée à une commande Dolibarr n'est
     * PAS « traitée » : elle entre dans les reprises (`deferred`, même mécanisme que les factures absentes, 8 jours) ; passé ce délai,
     * une ligne `manuel` (`order_not_imported`) est écrite. Le curseur peut donc avancer sans perdre son remboursement.
     *
     * @param  string   $shopifyOrderId Identifiant numérique Shopify
     * @param  User     $user           Utilisateur
     * @param  string[] $listedIds      Remboursements annoncés par la liste légère (les réglés ne sont pas relus en détail)
     * @return array{status:string, message:string, dolibarr_order_id:int, failed_ids:array, deferred_ids:array}
     */
    private function processListedOrder($shopifyOrderId, $user, array $listedIds)
    {
        $dolibarrOrderId = $this->findDolibarrOrderId($shopifyOrderId);
        if (!$dolibarrOrderId) {
            $this->log("ShopifyRefundScanner::processListedOrder - Shopify order " . doli2shopNeutralizeForLog($shopifyOrderId, 30) . " is not linked to a Dolibarr order (yet): retried until " . (ShopifyRefundService::DEFER_DAYS + 1) . " days", LOG_INFO);
            return array('status' => 'deferred', 'message' => '', 'dolibarr_order_id' => 0, 'failed_ids' => array(), 'deferred_ids' => array());
        }
        return $this->reconcileOrder($dolibarrOrderId, $shopifyOrderId, $user, $listedIds);
    }

    /**
     * @param  int      $dolibarrOrderId Commande Dolibarr
     * @param  string   $shopifyOrderId  Identifiant Shopify
     * @param  User     $user            Utilisateur
     * @param  string[] $listedIds       Remboursements annoncés par la liste légère
     * @return array{status:string, message:string, dolibarr_order_id:int, failed_ids:array, deferred_ids:array}
     *         `processed` (traité, ou commande introuvable), `deferred` (aucune facture exploitable : reprise bornée), `infra` (panne
     *         GLOBALE : API, throttling, verrou, droit, utilisateur : ne compte jamais, interrompt la passe), `order` (échec propre à
     *         la commande : réponse inexploitable, exception, registre illisible : la passe continue, abandon à 7 jours) ou
     *         `content` (échec propre au contenu du remboursement : la passe continue, abandon à 5 passes ET 24 h)
     */
    private function reconcileOrder($dolibarrOrderId, $shopifyOrderId, $user, array $listedIds)
    {
        $skip = ShopifyRefundService::lookupSettledRefundIds($this->db, $this->entity, $listedIds);
        $read = $this->verifier->fetchOrderRefunds($shopifyOrderId, $skip);
        $base = array('status' => 'processed', 'message' => '', 'dolibarr_order_id' => (int) $dolibarrOrderId, 'failed_ids' => array(), 'deferred_ids' => array());
        if ($read['result'] === WebhookStateVerifier::RESULT_NOT_FOUND) {
            $this->log("ShopifyRefundScanner::reconcileOrder - Shopify order " . doli2shopNeutralizeForLog($shopifyOrderId, 30) . " not found: treated (permanent)", LOG_WARNING);
            return $base;
        }
        if ($read['result'] !== WebhookStateVerifier::RESULT_OK) {
            $kind = (isset($read['kind']) && $read['kind'] === 'order') ? 'order' : 'infra';
            $this->log("ShopifyRefundScanner::reconcileOrder - read-back failed for Shopify order " . doli2shopNeutralizeForLog($shopifyOrderId, 30) . ": " . doli2shopNeutralizeForLog($read['message'], 200) . " (" . $kind . ")", $kind === 'infra' ? LOG_INFO : LOG_WARNING);
            return array_merge($base, array('status' => $kind, 'message' => (string) $read['message']));
        }
        $summary = $this->createRefundService()->reconcile($dolibarrOrderId, $read['data'], $user);
        if ($summary['result'] < 0) {
            $kind = isset($summary['kind']) ? $summary['kind'] : 'content';
            $kind = in_array($kind, array('infra', 'order'), true) ? $kind : 'content';
            $this->log("ShopifyRefundScanner::reconcileOrder - transient failure (" . $kind . ") for order #" . $dolibarrOrderId . ": " . doli2shopNeutralizeForLog($summary['message'], 200), $kind === 'infra' ? LOG_INFO : LOG_WARNING);
            return array_merge($base, array('status' => $kind, 'message' => (string) $summary['message'], 'failed_ids' => isset($summary['failed_ids']) ? $summary['failed_ids'] : array(),
                'deferred_ids' => isset($summary['deferred_ids']) ? $summary['deferred_ids'] : array()));
        }
        if (!empty($summary['deferred'])) {
            return array_merge($base, array('status' => 'deferred', 'deferred_ids' => $summary['deferred_ids']));
        }
        return $base;
    }

    /**
     * @param  string $shopifyOrderId Identifiant numérique Shopify
     * @return int Commande Dolibarr liée (0 si aucune)
     */
    private function findDolibarrOrderId($shopifyOrderId)
    {
        $storeId = $this->getStoreId();
        $sql = "SELECT fk_commande FROM " . MAIN_DB_PREFIX . "doli2shop_orders"
            . " WHERE shopifyOrderId = '" . $this->db->escape((string) $shopifyOrderId) . "'"
            . " AND entity = " . $this->entity
            . $this->storeFilter('fk_store')
            . ($storeId > 0 ? " ORDER BY fk_store DESC" : "")
            . " LIMIT 1";
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log("ShopifyRefundScanner::findDolibarrOrderId - SQL error: " . $this->db->lasterror(), LOG_WARNING);
            return 0;
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return ($obj && (int) $obj->fk_commande > 0) ? (int) $obj->fk_commande : 0;
    }

    /**
     * Filtre `fk_store` conditionnel : aucune condition sans boutique (chemin historique).
     *
     * @param  string $column Colonne (qualifiée)
     * @return string
     */
    private function storeFilter($column)
    {
        $storeId = $this->getStoreId();
        if ($storeId <= 0) {
            return '';
        }
        return doli2shopBuildStoreScopedSqlFilter($storeId, empty($this->store->is_default), $column);
    }

    /**
     * @return array<string,array{n:int,first:int}> Échecs par commande Shopify (compte de passes et horodatage du premier échec)
     */
    private function loadFailures()
    {
        $now = $this->now();
        $failures = array();
        foreach ($this->loadJsonState(self::FAILURES_KEY) as $orderId => $value) {
            if (!preg_match('/^[1-9][0-9]*$/', (string) $orderId)) {
                continue;
            }
            if (is_array($value) && isset($value['n']) && is_numeric($value['n']) && (int) $value['n'] > 0) {
                $failures[(string) $orderId] = array('n' => (int) $value['n'], 'first' => isset($value['first']) && is_numeric($value['first']) ? (int) $value['first'] : $now,
                    'kind' => (isset($value['kind']) && $value['kind'] === 'order') ? 'order' : 'content');
            } elseif (is_numeric($value) && (int) $value > 0) {
                $failures[(string) $orderId] = array('n' => (int) $value, 'first' => $now); // ancien format : compteur seul
            }
        }
        return $failures;
    }

    /**
     * @param  array<string,array{n:int,first:int}> $failures Échecs par commande
     * @return void
     */
    private function saveFailures(array $failures)
    {
        // Les échecs les PLUS ANCIENS sont gardés (leur horloge d'abandon ne repart jamais de zéro)
        uasort($failures, static function ($a, $b) {
            return $a['first'] <=> $b['first'];
        });
        $this->saveJsonState(self::FAILURES_KEY, array_slice($failures, 0, self::MAX_TRACKED_FAILURES, true));
    }

    /**
     * @return array<string,array{first:int,last:int}> Commandes à reprendre (premier constat, dernier essai) ; ancien format : horodatage seul
     */
    private function loadDeferred()
    {
        $out = array();
        foreach ($this->loadJsonState(self::DEFERRED_KEY) as $orderId => $value) {
            if (!preg_match('/^[1-9][0-9]*$/', (string) $orderId)) {
                continue;
            }
            if (is_array($value) && isset($value['first']) && is_numeric($value['first'])) {
                $out[(string) $orderId] = array('first' => (int) $value['first'], 'last' => isset($value['last']) && is_numeric($value['last']) ? (int) $value['last'] : 0);
            } elseif (is_numeric($value)) {
                $out[(string) $orderId] = array('first' => (int) $value, 'last' => 0);
            }
        }
        return $out;
    }

    /**
     * @param  array<string,array{first:int,last:int}> $deferred Commandes à reprendre
     * @return void
     */
    private function saveDeferred(array $deferred)
    {
        $this->saveJsonState(self::DEFERRED_KEY, $deferred);
    }

    /**
     * @param  string $key Clé d'état
     * @return array Tableau décodé (vide si absent ou illisible)
     */
    private function loadJsonState($key)
    {
        $raw = $this->readState($key);
        $decoded = $raw !== '' ? json_decode($raw, true) : array();
        return is_array($decoded) ? $decoded : array();
    }

    /**
     * @param  string $key   Clé d'état
     * @param  array  $value Valeur (vide = état effacé)
     * @return void
     */
    private function saveJsonState($key, array $value)
    {
        $encoded = empty($value) ? '' : (string) json_encode($value);
        if ($encoded === $this->readState($key)) {
            return;
        }
        $this->writeState($key, $encoded);
    }
}
