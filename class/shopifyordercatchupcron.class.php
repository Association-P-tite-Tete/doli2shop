<?php

/**
 * @file        class/shopifyordercatchupcron.class.php
 * @brief       CRON pour rattrapage des commandes Shopify manquees par polling
 *
 * Story 1.4 - Epic 1: Fiabilite des webhooks temps reel
 * Compare les commandes recentes Shopify avec Dolibarr et importe les manquantes.
 * Filet de securite complementaire au CRON normal (index 0) et au health check (index 5).
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    cron
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <doli2shop@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.14
 * @since       2.2.0
 * @link        https://doli2shop.ptitetete.org
 */

// Protection contre acces direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}

// Load dependencies
dol_include_once('/core/lib/functions.lib.php');
require_once dirname(__FILE__) . '/sqlutils.class.php';
require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/CronHelperTrait.php';
require_once dirname(__FILE__) . '/shopifyapi.class.php';
require_once dirname(__FILE__) . '/shopifyordermanager.class.php';
require_once dirname(__FILE__) . '/shopifyrefundscanner.class.php';
require_once dirname(__FILE__) . '/webhookstateverifier.class.php';
require_once dirname(__FILE__) . '/syncflowpolicy.class.php';
require_once dirname(__FILE__) . '/storeservice.class.php';
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';
dol_include_once('/doli2shop/class/shopifyordermanager.class.php');

/**
 * Class ShopifyOrderCatchupCron
 *
 * CRON de rattrapage des commandes manquees.
 * Execute toutes les 60 minutes pour comparer les commandes Shopify recentes
 * avec celles importees dans Dolibarr et importer les manquantes.
 *
 * @since 2.2.0
 */
class ShopifyOrderCatchupCron
{
    use LoggerTrait;
    use CronHelperTrait;

    /** Limite d'exécution (secondes) posée par ce travail */
    const EXECUTION_LIMIT = 300;
    /** Marge (secondes) gardée avant la limite pour la fin du travail (résumé, libération des verrous) */
    const EXECUTION_SAFETY = 30;
    /** Budget maximal (secondes) de la réparation des kits lancée depuis ce travail */
    const KIT_REPAIR_MAX_BUDGET = 120;
    /** Budget minimal (secondes) sans lequel la réparation n'est pas lancée depuis ce travail */
    const KIT_REPAIR_MIN_BUDGET = 20;

    /** @var DoliDB */
    private $db;

    /** @var string CRON output message */
    public $output = '';

    /** @var int Error count */
    public $error = 0;

    /** @var array Error messages */
    public $errors = array();

    /**
     * Constructor
     *
     * @param DoliDB $db Database handler
     */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Le travail planifié « Rattrapage expéditions manquantes » est-il ACTIF pour cette entité ?
     *
     * @param  int $entity Entité
     * @return bool
     */
    protected function isFulfillmentCatchupJobActive($entity)
    {
        // Actif = `status` 1 ET dans sa période : un travail dont la date de fin est dépassée (ou dont la date de début est à venir) ne tourne pas
        $now = "'" . $this->db->idate(dol_now()) . "'";
        $resql = $this->db->query("SELECT status FROM " . MAIN_DB_PREFIX . "cronjob WHERE objectname = 'ShopifyFulfillmentCatchupCron' AND entity = " . ((int) $entity)
            . " AND status = 1 AND (datestart IS NULL OR datestart <= " . $now . ") AND (dateend IS NULL OR dateend >= " . $now . ")");
        $active = false;
        if ($resql) {
            $active = $this->db->fetch_object($resql) ? true : false;
            $this->db->free($resql);
        }
        return $active;
    }

    /**
     * @return object Exécuteur de la réparation (surchargeable par les tests)
     */
    protected function createKitRepairRunner()
    {
        require_once dirname(__FILE__) . '/shopifyfulfillmentcatchupcron.class.php';
        return new ShopifyFulfillmentCatchupCron($this->db);
    }

    /**
     * Fait tourner la réparation des expéditions de kits faussées (2.6.12) quand « Rattrapage expéditions manquantes » est désactivé : même
     * verrou, mêmes portes, même budget (voir {@see ShopifyFulfillmentCatchupCron::runKitRepairStandalone()}). Jamais bloquant pour ce travail.
     *
     * @param  int $entity Entité
     * @return string Résumé ('' : rien à faire)
     */
    protected function runKitRepairFallback($entity, $startTime = null)
    {
        global $user;
        try {
            if ($this->isFulfillmentCatchupJobActive($entity)) {
                return ''; // le travail normal fait tourner la réparation
            }
            // Budget PARTAGÉ avec l'import qui précède : la limite d'exécution du travail est de 300 s ; la réparation n'est lancée que s'il
            // reste de la marge (au moins KIT_REPAIR_MIN_BUDGET s), avec un budget qui ne dépasse jamais ce qui reste, et la limite PHP est
            // reposée en conséquence (sans quoi un import long suivi de la réparation provoquerait une erreur fatale et perdrait le résumé)
            $budget = (int) self::KIT_REPAIR_MAX_BUDGET;
            if ($startTime !== null) {
                $remaining = (int) floor(self::EXECUTION_LIMIT - (microtime(true) - (float) $startTime) - self::EXECUTION_SAFETY);
                if ($remaining < self::KIT_REPAIR_MIN_BUDGET) {
                    $this->log("ShopifyOrderCatchupCron::runKitRepairFallback - only " . max(0, $remaining) . " s left in this run, kit repair postponed to the next pass", LOG_INFO);
                    return 'kit repair postponed: not enough time left in this run';
                }
                $budget = min($budget, $remaining);
            }
            @set_time_limit($budget + (int) self::EXECUTION_SAFETY);
            return (string) $this->createKitRepairRunner()->runKitRepairStandalone($entity, $user, $budget);
        } catch (\Throwable $e) {
            $this->log("ShopifyOrderCatchupCron::runKitRepairFallback - kit shipments repair failed: " . $e->getMessage() . " — continuing", LOG_ERR);
            return '';
        }
    }

    /**
     * Instancie StoreService pour l'entité donnée.
     * Méthode protégée pour permettre le mock en test (pattern ImportProductsCron).
     *
     * @param  int $entity Entité Dolibarr
     * @return StoreService
     */
    protected function createStoreService(int $entity): StoreService
    {
        return new StoreService($this->db, $entity);
    }

    /**
     * Factory protégée SyncFlowPolicy (mockable en test — même patron que createStoreService()).
     *
     * @param  int $entity Entité Dolibarr
     * @return SyncFlowPolicy
     * @since 2.6.3
     */
    protected function createSyncFlowPolicy(int $entity): SyncFlowPolicy
    {
        return new SyncFlowPolicy($this->db, $entity);
    }

    /**
     * Factory protégée ShopifyApi (mockable en test).
     *
     * @param  int         $entity Entité Dolibarr
     * @param  object|null $store  Boutique (null = chemin historique)
     * @return ShopifyApi
     * @since 2.6.3
     */
    protected function createShopifyApi(int $entity, $store)
    {
        return new ShopifyApi($this->db, $entity, $store);
    }

    /**
     * Factory protégée ShopifyOrderManager (mockable en test).
     *
     * @param  int         $entity Entité Dolibarr
     * @param  object|null $store  Boutique (null = chemin historique)
     * @return ShopifyOrderManager
     * @since 2.6.3
     */
    protected function createOrderManager(int $entity, $store)
    {
        return new ShopifyOrderManager($this->db, $entity, $store);
    }

    /**
     * Execute cron job for order catchup
     *
     * Boucle sur les boutiques actives (AC #6) :
     * - 0 boutique → fallback run unique entité (rétrocompat)
     * - Skip + warning si boutique sans credentials
     * - Agrégation des compteurs
     * - Verrou anti double-exécution au niveau CRON (AC #8)
     *
     * @param object $conf Config object (unused, global $conf used instead)
     * @param object $langs Lang object (unused)
     * @return int 0 if OK, <0 if error
     */
    public function executeCron($conf = null, $langs = null)
    {
        // 2.6.3 : point d'entrée TECHNIQUE (tâche planifiée du cœur : CLI ou URL, NOLOGIN défini). Le jeton n'est accepté que sous NOLOGIN :
        // « Exécuter maintenant » depuis l'écran des tâches planifiées est une session écran (aucune pose de droit).
        $technicalContextToken = doli2shopEnterTechnicalContext('cron');
        try {
            return $this->executeCronInTechnicalContext($conf, $langs);
        } finally {
            doli2shopLeaveTechnicalContext($technicalContextToken);
        }
    }

    /**
     * Corps de executeCron(), exécuté sous le contexte technique déclaré par l'appelant (2.6.3).
     *
     * @param object $conf  Config object (unused, global $conf used instead)
     * @param object $langs Lang object (unused)
     * @return int 0 if OK, <0 if error
     */
    protected function executeCronInTechnicalContext($conf = null, $langs = null)
    {
        global $conf;

        try {
            $this->output = '';
            $this->error = 0;
            $this->errors = array();

            $entity = (isset($conf->entity) && $conf->entity > 0) ? (int)$conf->entity : 1;
            $startTime = microtime(true);

            // Recuperer version pour log
            $versionInfo = $this->getModuleVersionInfo();

            $this->log("ShopifyOrderCatchupCron::executeCron - START - Entity: {$entity} | v{$versionInfo['version']}", LOG_INFO);

            // Protection timeout : 5 minutes max
            $oldTimeLimit = (int)ini_get('max_execution_time');
            if ($oldTimeLimit < 300) {
                @set_time_limit(300);
            }

            // Auto-detection et deblocage CRON bloque
            $this->checkAndUnfreezeCron($entity, '/doli2shop/class/shopifyordercatchupcron.class.php');

            // Story 36.4 : verrou anti double-exécution au niveau CRON (AC #8, non par boutique)
            if (!$this->acquireCronLock('orders_catchup')) {
                $this->log("ShopifyOrderCatchupCron::executeCron - Another instance is already running, skipping", LOG_INFO);
                $this->output = 'Order catchup skipped: another instance is already running';
                @set_time_limit($oldTimeLimit);
                return 0;
            }

            // Recuperer le lookback configurable (defaut: 168h = 7 jours)
            $lookbackHours = getDolGlobalInt('DOLI2SHOP_CATCHUP_LOOKBACK_HOURS', 168);

            // Epic 47-4 : boucle sur boutiques actives (AC #6)
            $storeService = $this->createStoreService($entity);
            $stores = $storeService->getAll(true);

            // Compteurs agrégés
            $totalChecked     = 0;
            $totalMissing     = 0;
            $totalImported    = 0;
            $totalFailed      = 0;
            $totalSkipped     = 0;
            $globalResult     = 0;

            if (empty($stores)) {
                // Rétrocompat : 0 boutique en table → run unique entité/constantes
                $this->log("ShopifyOrderCatchupCron::executeCron - No active stores — falling back to single entity run (retrocompat)", LOG_INFO);
                $runResult = $this->runCatchupForStore($entity, null, $lookbackHours);
                $this->noteOrderImportDisabled($runResult, 'entity-fallback');
                $totalChecked  += $runResult['checked'];
                $totalMissing  += $runResult['missing'];
                $totalImported += $runResult['imported'];
                $totalFailed   += $runResult['failed'];
                $totalSkipped  += $runResult['skipped_pending'];
                if ($runResult['failed'] > 0) {
                    $globalResult = -1;
                }
            } else {
                $this->log("ShopifyOrderCatchupCron::executeCron - Found " . count($stores) . " active store(s), iterating", LOG_INFO);
                foreach ($stores as $store) {
                    $storeLabel = $store->shop_domain ?? ('store#' . ($store->rowid ?? '?'));
                    // AC #6 : skip + warning si boutique sans credentials
                    if (empty($store->access_token) || empty($store->shop_domain)) {
                        $this->log("ShopifyOrderCatchupCron::executeCron - Store without credentials (domain=" . $storeLabel . "), skipping", LOG_WARNING);
                        $this->output .= "\n[WARN] Store " . $storeLabel . " skipped (missing credentials)";
                        continue;
                    }
                    // Story 47-6, gate étendue par licence-gate-des-ecritures-sortantes (AC1) : la
                    // boutique par défaut passe désormais aussi par un gate réel (plus une exemption
                    // inconditionnelle) — cf. doli2shopEvaluateDefaultStoreSyncGate().
                    $licenceCheck = doli2shopStoreSyncAllowed($store);
                    if (!$licenceCheck['allowed']) {
                        // Blind Hunter (licence-gate-des-ecritures-sortantes) : la boutique par
                        // défaut ne doit JAMAIS être écrite en DB par ce CRON — invariant 49-8 —
                        // y compris ici. Avant cette story cette branche était morte pour is_default
                        // (toujours allowed=true) ; elle est désormais atteignable
                        // (sync_gate_active / failopen_expired), et écrivait 'invalid' sans garde,
                        // y compris quand le blocage vient d'une panne de NOTRE serveur
                        // (failopen_expired) et non d'une licence réellement invalide.
                        if (empty($store->is_default)) {
                            $storeService->setLicenseStatus((int) $store->rowid, 'invalid');
                        }
                        $this->log("ShopifyOrderCatchupCron::executeCron - Store " . $storeLabel . " skipped (license " . $licenceCheck['reason'] . ")", LOG_WARNING);
                        $this->output .= "\n[WARN] Store " . $storeLabel . " skipped (license invalid: " . $licenceCheck['reason'] . ")";
                        continue;
                    }
                    // Story 49-8 fix A3, adapté par licence-gate-des-ecritures-sortantes : boutique
                    // par défaut → ne PAS écraser le statut licence en DB via ce CRON. ⚠️ Avant
                    // cette story, `reason` valait toujours 'default_store_exempt' pour la boutique
                    // par défaut (exemption inconditionnelle) ; ce n'est plus vrai — le gate réel
                    // renvoie désormais 'no_sync_gate_date'/'within_grace_period'/'sync_gate_active'/
                    // 'failopen_*' selon l'état. Tester `is_default` (plutôt que `reason`) préserve
                    // le comportement voulu par 49-8 quel que soit le vocabulaire de reason retourné :
                    // le statut réel n'est écrit QUE via le bouton « Vérifier maintenant »
                    // (admin/stores.php action=verify_license).
                    if (empty($store->is_default)) {
                        $storeService->setLicenseStatus((int) $store->rowid, $licenceCheck['status']);
                    }
                    try {
                        $runResult = $this->runCatchupForStore($entity, $store, $lookbackHours);
                        $this->noteOrderImportDisabled($runResult, $storeLabel);
                        $totalChecked  += $runResult['checked'];
                        $totalMissing  += $runResult['missing'];
                        $totalImported += $runResult['imported'];
                        $totalFailed   += $runResult['failed'];
                        $totalSkipped  += $runResult['skipped_pending'];
                        if ($runResult['failed'] > 0) {
                            $globalResult = -1;
                        }
                    } catch (\Throwable $e) {
                        $this->log("ShopifyOrderCatchupCron::executeCron - Store " . $storeLabel . " failed: " . $e->getMessage() . " — continuing", LOG_WARNING);
                        $this->output .= "\n[WARN] Store " . $storeLabel . " error: " . $e->getMessage();
                    }
                }
            }

            // 2.6.12 : réparation des expéditions de kits faussées, quand le travail « Rattrapage expéditions manquantes » (qui la porte) est
            // désactivé par le client : le module ne réactive jamais d'office une tâche, il la fait tourner depuis celle-ci
            $kitRepairSummary = $this->runKitRepairFallback($entity, $startTime);
            if ($kitRepairSummary !== '') {
                $this->output .= "\n[KIT REPAIR] " . $kitRepairSummary;
            }

            $elapsedSec = round(microtime(true) - $startTime, 2);

            $this->output = "Order catchup: "
                . $totalChecked . " checked, "
                . $totalMissing . " missing, "
                . $totalImported . " imported, "
                . $totalFailed . " failed, "
                . $totalSkipped . " skipped_pending"
                . " (" . $elapsedSec . "s)"
                . $this->output; // Ajouter les warnings boutiques

            $this->log("ShopifyOrderCatchupCron::executeCron - COMPLETED in {$elapsedSec}s", LOG_INFO);

            // Restaurer limite temps
            @set_time_limit($oldTimeLimit);

            // Retourner erreur si des imports ont echoue
            if ($totalFailed > 0) {
                $this->error = $totalFailed;
                return -1;
            }

            return 0;

        } catch (\Throwable $e) {
            $errorMsg = "ShopifyOrderCatchupCron::executeCron - FATAL: " . $e->getMessage()
                . " | File: " . $e->getFile() . " | Line: " . $e->getLine();
            $this->log($errorMsg, LOG_ERR);

            $this->output = "Order catchup failed: " . $e->getMessage();
            $this->error = 1;
            $this->errors[] = $e->getMessage();

            // Restaurer limite temps meme en cas d'exception
            if (isset($oldTimeLimit)) {
                @set_time_limit($oldTimeLimit);
            }

            return -1;
        } finally {
            // Story 36.4 : toujours libérer le verrou (no-op si non détenu par cette session)
            $this->releaseCronLock('orders_catchup');
        }
    }

    /**
     * Ajoute au statut du cron (sortie visible dans la liste des tâches planifiées) que la réception des commandes
     * est désactivée pour une boutique. Sans effet si le passage s'est déroulé normalement.
     *
     * @param  array  $runResult   Retour de runCatchupForStore()
     * @param  string $storeLabel  Libellé de la boutique
     * @return void
     * @since  2.6.3
     */
    private function noteOrderImportDisabled(array $runResult, string $storeLabel): void
    {
        if (($runResult['skipped_reason'] ?? '') !== ShopifyOrderManager::SKIP_REASON_ORDER_IMPORT_DISABLED) {
            return;
        }
        $this->output .= "\n[INFO] " . $storeLabel . ' : ' . doli2shopOrderImportDisabledMessage($GLOBALS['langs'] ?? null);
    }

    /**
     * Exécute le rattrapage des commandes manquantes pour une boutique (ou entité).
     *
     * Pattern extrait de executeCron pour permettre l'itération multi-boutique.
     * Vérifie la configuration API avant de lancer catchupMissingOrders().
     *
     * @param  int         $entity       Entité Dolibarr
     * @param  object|null $store        Objet boutique (null = chemin historique entité/constantes)
     * @param  int         $lookbackHours Fenêtre de rattrapage en heures
     * @return array       Compteurs ['checked','missing','imported','failed','skipped_pending']
     */
    protected function runCatchupForStore(int $entity, $store, int $lookbackHours): array
    {
        // 2.6.3 : le cron ne liste RIEN chez Shopify quand la réception des commandes est désactivée (même
        // interrupteur que le webhook, même override boutique). Test AVANT toute instanciation (API, gestionnaire).
        // Jamais « failed » : un refus n'est pas un échec.
        $policyStoreId = ($store !== null) ? (int) ($store->rowid ?? 0) : 0;
        if (!$this->createSyncFlowPolicy($entity)->isOrderImportEnabled($policyStoreId)) {
            $disabledLabel = ($store !== null) ? ($store->shop_domain ?? 'store#' . ($store->rowid ?? '?')) : 'entity-fallback';
            $this->log("ShopifyOrderCatchupCron::runCatchupForStore - Order reception disabled for store=" . $disabledLabel . ", catchup skipped (no Shopify call)", LOG_INFO);
            return array(
                'checked'         => 0,
                'missing'         => 0,
                'imported'        => 0,
                'failed'          => 0,
                'skipped_pending' => 0,
                'skipped_reason'  => ShopifyOrderManager::SKIP_REASON_ORDER_IMPORT_DISABLED,
            );
        }

        $emptyCounters = array(
            'checked'         => 0,
            'missing'         => 0,
            'imported'        => 0,
            'failed'          => 0,
            'skipped_pending' => 0,
        );

        $storeLabel = ($store !== null) ? ($store->shop_domain ?? 'store#' . ($store->rowid ?? '?')) : 'entity-fallback';

        // Verifier que la configuration est complete pour cette boutique/entité
        $shopifyApi = $this->createShopifyApi($entity, $store);
        // Import de commandes : aucune poussee de stock vers Shopify, l'emplacement n'est pas exige (2.6.3). Un rattrapage
        // ignore en silence = commandes manquantes sans trace : LOG_WARNING, pas DEBUG.
        if (!$shopifyApi->isConfigurationComplete('orders', false)) {
            $this->log("ShopifyOrderCatchupCron::runCatchupForStore - Configuration incomplete for store=" . $storeLabel . ", skipping", LOG_WARNING);
            return $emptyCounters;
        }

        $this->log("ShopifyOrderCatchupCron::runCatchupForStore - Running catchup for store=" . $storeLabel . " lookback=" . $lookbackHours . "h", LOG_INFO);

        $manager = $this->createOrderManager($entity, $store);
        $counters = $manager->catchupMissingOrders($lookbackHours);
        if ($manager->lastSkipReason === ShopifyOrderManager::SKIP_REASON_ORDER_IMPORT_DISABLED) {
            // Défense en profondeur : le gestionnaire a lui-même court-circuité (réglage lu à nouveau côté gestionnaire).
            $counters['skipped_reason'] = ShopifyOrderManager::SKIP_REASON_ORDER_IMPORT_DISABLED;
        }

        // 2.6.3 : lot de relance des commandes en échec d'import (compteurs hors du tableau retourné, dont les clés sont figées).
        $retry = (isset($manager->lastRetryCounters) && is_array($manager->lastRetryCounters)) ? $manager->lastRetryCounters : array();
        if (!empty($retry['attempted'])) {
            $this->output .= "\n[INFO] " . $storeLabel . ' : failed-order retry batch: attempted=' . (int) $retry['attempted']
                . ' resolved=' . (int) ($retry['resolved'] ?? 0)
                . ' still_failing=' . (int) ($retry['still_failing'] ?? 0)
                . ' skipped=' . (int) ($retry['skipped'] ?? 0)
                . (!empty($retry['stopped']) ? ' (batch stopped early)' : '');
            $this->log(
                "ShopifyOrderCatchupCron::runCatchupForStore - store=" . $storeLabel . " failed-order retry attempted=" . (int) $retry['attempted']
                . " resolved=" . (int) ($retry['resolved'] ?? 0) . " still_failing=" . (int) ($retry['still_failing'] ?? 0),
                LOG_INFO
            );
        }

        // 2.6.14 (commandes-tag-shopify-exclusion-import, AC7) : commandes écartées par tag d'exclusion, dites en sortie du cron
        // (compteur hors du tableau retourné, dont les clés sont figées ; jamais un échec).
        $excludedByTag = isset($manager->lastExcludedByTagCount) ? (int) $manager->lastExcludedByTagCount : 0;
        if ($excludedByTag > 0) {
            $excludedNames = (isset($manager->lastExcludedByTagOrders) && is_array($manager->lastExcludedByTagOrders)) ? $manager->lastExcludedByTagOrders : array();
            // Numéros de commande venus de Shopify : déjà neutralisés (doli2shopNeutralizeForLog(), 50 caractères) par le gestionnaire.
            // Portage 2.6.14 : la 2.7.0 enveloppe ici la ligne dans doli2shopRedactSecretsInLogLine() (masque central des journaux, absent de la 2.6.x).
            $this->output .= "\n[INFO] " . $storeLabel . ' : ' . $excludedByTag . ' excluded by tag'
                . (!empty($excludedNames) ? ' (' . implode(', ', $excludedNames) . ($excludedByTag > count($excludedNames) ? ', ...' : '') . ')' : '');
        }

        // 2.6.14 (correctifs de review 3e passe, Blind M1) : borne dure de lecture atteinte (beaucoup de commandes exclues par tag) =
        // les commandes au-delà attendent une passe suivante : dit en sortie du cron, pas seulement au journal. Jamais un échec.
        $hardReadLimit = isset($manager->lastHardReadLimitReached) ? (int) $manager->lastHardReadLimitReached : 0;
        if ($hardReadLimit > 0) {
            $this->output .= "\n[WARNING] " . $storeLabel . ' : catch-up read limit reached (' . $hardReadLimit
                . ' orders read, ' . $excludedByTag . ' excluded by tag): later orders of the window wait for a next pass';
        }

        $this->log(
            "ShopifyOrderCatchupCron::runCatchupForStore - store=" . $storeLabel
            . " checked=" . $counters['checked']
            . " imported=" . $counters['imported']
            . " failed=" . $counters['failed'],
            LOG_INFO
        );

        // 2.6.3 (remboursement Shopify) : passage « remboursements » APRÈS le rattrapage des commandes manquantes (une commande
        // importée par cette passe est relue dans la foulée). Résultats dans le JOURNAL seulement : ni `$this->output`, ni
        // les clés du tableau retourné, ni `$globalResult`.
        if ($manager->lastSkipReason !== ShopifyOrderManager::SKIP_REASON_ORDER_IMPORT_DISABLED) {
            $this->runRefundPass($entity, $store, $manager, $lookbackHours);
        }

        return $counters;
    }

    /**
     * Fabrique protégée du passage « remboursements » (seam de test).
     *
     * @param  int         $entity        Entité
     * @param  object|null $store         Boutique (null = chemin historique)
     * @param  object      $manager       ShopifyOrderManager de la boutique
     * @param  int         $lookbackHours Fenêtre du premier passage
     * @return ShopifyRefundScanner
     * @since  2.6.3
     */
    protected function createRefundScanner(int $entity, $store, $manager, int $lookbackHours)
    {
        return new ShopifyRefundScanner($this->db, $entity, $store, new WebhookStateVerifier($this->db, $store), $manager, $lookbackHours);
    }

    /**
     * Passage « remboursements » d'une boutique : reprise des paiements négatifs différés, puis scan par curseur des
     * commandes remboursées. Sous les garde-fous de runCatchupForStore() (réception des commandes activée, licence,
     * configuration complète). Une exception est journalisée sans faire échouer le CRON.
     *
     * @param  int         $entity        Entité
     * @param  object|null $store         Boutique (null = chemin historique)
     * @param  object      $manager       ShopifyOrderManager de la boutique
     * @param  int         $lookbackHours Fenêtre du premier passage
     * @return void
     * @since  2.6.3
     */
    private function runRefundPass(int $entity, $store, $manager, int $lookbackHours): void
    {
        $storeLabel = ($store !== null) ? ($store->shop_domain ?? 'store#' . ($store->rowid ?? '?')) : 'entity-fallback';
        try {
            $processingUser = $GLOBALS['user'] ?? null;
            if (!is_object($processingUser)) {
                // Aucun utilisateur de traitement dans ce contexte : rien n'est écrit, aucun échec n'est compté
                $this->log("ShopifyOrderCatchupCron::runRefundPass - store=" . $storeLabel . ": no processing user, refund pass skipped", LOG_WARNING);
                return;
            }
            $this->createRefundScanner($entity, $store, $manager, $lookbackHours)->run($processingUser);
        } catch (\Throwable $e) {
            $this->log("ShopifyOrderCatchupCron::runRefundPass - store=" . $storeLabel . " failed: " . get_class($e) . ": " . $e->getMessage() . " — the cron goes on", LOG_WARNING);
        }
    }
}
