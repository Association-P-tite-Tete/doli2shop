<?php
/**
 * Class for managing Dolibarr triggers for Shopify integration
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @author      P'tite Tête
 * @copyright   2022-2025 Robert Steinbacher<robert.steinbacher@xivtech.de>
 * @copyright   2022-2025 Thomas Meigen<info@meigensmartsolutions.de>
 * @copyright   2024-2026 P'tite Tête <doli2shop@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.14
 */


// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}
dol_include_once('/core/triggers/dolibarrtriggers.class.php');
require_once dirname(__FILE__) . '/syncutils.class.php';
require_once dirname(__FILE__) . '/syncflowpolicy.class.php';
require_once dirname(__FILE__) . '/ordersynctoshopify.class.php';
require_once dirname(__FILE__) . '/importproducts.class.php';
require_once dirname(__FILE__) . '/shopifystocktrigger.class.php';
require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/failedretrylifter.class.php';
require_once dirname(__FILE__) . '/../lib/compatibility.lib.php';

/**
 * Class ShopifyTriggerManager
 * Gère les triggers Dolibarr pour la synchronisation avec Shopify
 *
 * Anti-boucle flags (Story 1.5) :
 * ---------------------------------------------------------------
 * | Flag                                          | Posé par                    | Vérifié par           |
 * |-----------------------------------------------|-----------------------------|-----------------------|
 * | SHOPIFY_INTEGRATION_PROCESSING_WEBHOOK        | OrderWebhookHandler         | manageTriggers()      |
 * | SHOPIFY_INTEGRATION_PROCESSING_PRODUCT_WEBHOOK| ProductWebhookHandler       | handleProductEvent()  |
 * | SHOPIFY_INTEGRATION_PROCESSING_INVENTORY_WEBHOOK| InventoryWebhookHandler   | ShopifyStockTrigger   |
 * | SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS          | OrderSyncToShopify,         | manageTriggers(),     |
 * |                                               | CRONs (webhooks, catchup,   | tous les handlers     |
 * |                                               | historical import)          |                       |
 * ---------------------------------------------------------------
 * Tous les flags sont des variables $conf->global->* (in-memory, même processus PHP uniquement).
 * Tous les flags DOIVENT être dans un bloc try/finally pour éviter les flags orphelins.
 */
class ShopifyTriggerManager
{
    /**
     * Logger statique pour l'utilisation dans la méthode statique
     *
     * @param string $message Message à logger
     * @param int $level Niveau de log
     * @return void
     */
    private static function logMessage($message, $level = LOG_INFO)
    {
        $prefix = 'ShopifyTriggerManager';
        dol_syslog($prefix . '::' . $message, $level);
    }

    /**
     * Factory statique protégée SyncFlowPolicy (Story 53-3, AC2 — équivalent testable de la
     * factory protégée d'instance des autres classes touchées ; ShopifyTriggerManager est
     * intégralement statique, pas d'instance à mocker).
     *
     * @param  DoliDB $db Gestionnaire de base de données
     * @return SyncFlowPolicy
     */
    protected static function createSyncFlowPolicy($db)
    {
        return new SyncFlowPolicy($db);
    }

    /**
     * Événements de commande client et d'expédition qui changent le stock VIRTUEL d'un kit sans mouvement de stock (story
     * 67-11, décisions 7 et 13 du 11/11/2026) : liste unique, ces sept noms seulement.
     */
    const KIT_ORDER_EVENTS = array(
        'ORDER_VALIDATE',
        'ORDER_CANCEL',
        'ORDER_CLOSE',
        'ORDER_REOPEN',
        'ORDER_UNVALIDATE',
        'SHIPPING_VALIDATE',
        'SHIPPING_CLOSED',
    );

    /** Événements de composition émis par le cœur 23/24 (`add_sousproduit()`, `update_sousproduit()`, `del_sousproduit()`). */
    const KIT_COMPOSITION_EVENTS = array(
        'PRODUCT_SUBPRODUCT_ADD',
        'PRODUCT_SUBPRODUCT_UPDATE',
        'PRODUCT_SUBPRODUCT_DELETE',
    );

    /**
     * Factory statique protégée du déclencheur de stock (surchargeable en test : le routeur est intégralement statique).
     *
     * @param  DoliDB $db Gestionnaire de base de données
     * @return ShopifyStockTrigger
     * @since 2.6.3
     */
    protected static function createStockTrigger($db)
    {
        return new ShopifyStockTrigger($db);
    }

    /**
     * Bloc nommé de remise en file des KITS (story 67-11), exécuté AVANT le garde d'ouverture de manageTriggers() : ces
     * événements ne portent aucun composant à écarter, et ce bloc NE FAIT QU'ENFILER (UPSERT de file : aucun réseau, aucune
     * écriture de commande ni de stock), donc aucun écho possible — il peut s'exécuter sous PROCESSING_WEBHOOK et SYNC_IN_PROGRESS
     * (l'import d'une vente Shopify valide la commande sous PROCESSING_WEBHOOK). N'appelle jamais handleOrderEvent() /
     * handleShippingEvent() ; le garde d'ouverture, le `switch` et les handlers restent inchangés.
     *
     *  - `STOCK_MOVEMENT` SOUS drapeau anti-boucle (ShopifyStockTrigger::isUnderAntiLoopFlag()) : kits ancêtres du composant seuls
     *    (sans drapeau : RIEN ici, runTrigger() enfile le composant et ses kits en une requête — jamais deux enfilages) ;
     *  - les sept événements KIT_ORDER_EVENTS : kit commandé, ses ancêtres, et (option du cœur) les ancêtres de ses feuilles ;
     *  - `PRODUCT_SUBPRODUCT_ADD|UPDATE|DELETE` (cœurs 23/24) : le père et ses ancêtres.
     *
     * Jamais bloquant : toute exception ou erreur est journalisée.
     *
     * @param string $action Action du trigger
     * @param object $object Objet concerné
     * @return void
     * @since 2.6.3
     */
    protected static function enqueueKitsBeforeAntiLoopGuard($action, $object)
    {
        try {
            global $db;
            if ($action === 'STOCK_MOVEMENT') {
                if (is_object($object) && ShopifyStockTrigger::isUnderAntiLoopFlag($object)) {
                    static::createStockTrigger($db)->enqueueKitAncestorsOnly($object);
                }
            } elseif (in_array($action, self::KIT_ORDER_EVENTS, true)) {
                static::createStockTrigger($db)->enqueueKitsForOrderEvent($action, $object);
            } elseif (in_array($action, self::KIT_COMPOSITION_EVENTS, true)) {
                static::createStockTrigger($db)->enqueueKitsForCompositionEvent($object);
            }
        } catch (Exception $e) {
            self::logMessage("enqueueKitsBeforeAntiLoopGuard - Exception " . $action . " : " . $e->getMessage(), LOG_ERR);
        } catch (Error $e) {
            self::logMessage("enqueueKitsBeforeAntiLoopGuard - Erreur fatale " . $action . " : " . $e->getMessage(), LOG_ERR);
        }
    }

    /**
     * Gestionnaire d'événements pour les triggers Dolibarr
     * 
     * @param string $action Action du trigger
     * @param object $object Objet concerné
     * @param User $user Utilisateur déclencheur
     * @param Translate $langs Traductions
     * @param Conf $conf Configuration
     * @return int 0 pour continuer, 1 pour remplacer, -1 pour annuler
     */
    public static function manageTriggers($action, $object, $user, $langs, $conf)
    {
        // Story 67-11 : remise en file des KITS, AVANT le garde d'ouverture ci-dessous (qui reste inchangé pour tout le reste).
        static::enqueueKitsBeforeAntiLoopGuard($action, $object);

        // Ne pas traiter si déjà en cours de traitement webhook ou synchronisation
        if (getDolGlobalInt('SHOPIFY_INTEGRATION_PROCESSING_WEBHOOK') ||
            getDolGlobalInt('SHOPIFY_INTEGRATION_SYNC_IN_PROGRESS')) {
            self::logMessage("manageTriggers - Anti-boucle: skip trigger " . $action . " (webhook ou sync en cours)", LOG_DEBUG);
            return 0;
        }
        
        self::logMessage("Traitement du trigger: " . $action, LOG_DEBUG);

        // Story 66-26 : une correction MANUELLE du produit, de ses déclinaisons ou de ses attributs lève le délai d'échec
        // (jamais bloquant ; la levée écarte elle-même les échos du module). Le traitement ci-dessous est inchangé.
        if (in_array($action, array('PRODUCT_MODIFY', 'PRODUCT_DELETE', 'PRODUCT_ATTRIBUTE_MODIFY', 'PRODUCT_ATTRIBUTE_VALUE_MODIFY'), true)) {
            global $db;
            FailedRetryLifter::handleTrigger($db, $action, $object, (int) (is_object($conf) && isset($conf->entity) ? $conf->entity : 1));
        }

        // Traiter selon le type d'événement
        switch ($action) {
            // Commandes
            case 'ORDER_CREATE':
            case 'ORDER_VALIDATE':
            case 'ORDER_MODIFY':
            case 'ORDER_CLASSIFY_BILLED':
            case 'ORDER_CLOSE':
            case 'ORDER_CANCEL':
                return self::handleOrderEvent($action, $object, $user, $langs, $conf);
                
            // Produits
            case 'PRODUCT_CREATE':
            case 'PRODUCT_MODIFY':
            case 'PRODUCT_DELETE':
            case 'PRODUCT_VALIDATE':
            case 'PRODUCT_UNVALIDATE':
                return self::handleProductEvent($action, $object, $user, $langs, $conf);
                
            // Expédition
            case 'SHIPPING_VALIDATE':
                return self::handleShippingEvent($action, $object, $user, $langs, $conf);
                
            // Paiement
            case 'PAYMENT_CUSTOMER_CREATE':
                return self::handlePaymentEvent($action, $object, $user, $langs, $conf);

            // Stock (Story 52-1) : push Dolibarr → Shopify sur tout mouvement de stock
            case 'STOCK_MOVEMENT':
                return self::handleStockEvent($action, $object, $user, $langs, $conf);

            default:
                return 0;
        }
    }
    
    /**
     * Gère les événements liés aux commandes
     * 
     * @param string $action Action du trigger
     * @param Commande $object Objet commande
     * @param User $user Utilisateur déclencheur
     * @param Translate $langs Traductions
     * @param Conf $conf Configuration
     * @return int 0 pour continuer
     */
    private static function handleOrderEvent($action, $object, $user, $langs, $conf)
    {
        global $db;
        
        // Vérifier que l'objet est bien une commande
        if (!is_object($object) || !isset($object->table_element) || $object->table_element !== 'commande') {
            self::logMessage("L'objet n'est pas une commande: " . get_class($object), LOG_WARNING);
            return 0;
        }
        
        // Story 53-3 (site 3a) : garde SyncFlowPolicy (flux order_status, d2s ; statique donc
        // storeId=0 — pas de boutique connue à ce point du trigger Dolibarr).
        $policy = static::createSyncFlowPolicy($db);
        if (!$policy->isAllowed(SyncFlowPolicy::FLOW_ORDER_STATUS, 'dolibarr_to_shopify', 0)) {
            self::logMessage("Synchronisation Dolibarr → Shopify désactivée pour les commandes", LOG_INFO);
            return 0;
        }

        self::logMessage("Synchronisation de la commande ID " . $object->id . " suite à l'action " . $action, LOG_INFO);
        
        try {
            // Créer l'objet de synchronisation
            $orderSync = new OrderSyncToShopify($db);
            
            // Pour certaines actions, synchroniser uniquement le statut
            $statusOnlyActions = ['ORDER_VALIDATE', 'ORDER_CLASSIFY_BILLED', 'ORDER_CLOSE', 'ORDER_CANCEL'];
            
            if (in_array($action, $statusOnlyActions)) {
                $result = $orderSync->updateOrderStatus($object->id, $object->statut);
            } else {
                // Pour les autres actions, synchroniser toute la commande
                $result = $orderSync->syncOrderToShopify($object->id);
            }
            
            if ($result < 0) {
                self::logMessage("Erreur lors de la synchronisation: " . implode(', ', $orderSync->errors), LOG_ERR);
            } else {
                self::logMessage("Synchronisation réussie de la commande ID " . $object->id, LOG_INFO);
            }
        } catch (Exception $e) {
            self::logMessage("Exception lors de la synchronisation: " . $e->getMessage(), LOG_ERR);
        }
        
        // Ne jamais interrompre le processus Dolibarr
        return 0;
    }
    
    /**
     * Gère les événements liés aux produits
     * 
     * @param string $action Action du trigger
     * @param Product $object Objet produit
     * @param User $user Utilisateur déclencheur
     * @param Translate $langs Traductions
     * @param Conf $conf Configuration
     * @return int 0 pour continuer
     */
    private static function handleProductEvent($action, $object, $user, $langs, $conf)
    {
        global $db;
        
        // Vérifier que l'objet est bien un produit
        if (!is_object($object) || !isset($object->table_element) || $object->table_element !== 'product') {
            self::logMessage("L'objet n'est pas un produit: " . get_class($object), LOG_WARNING);
            return 0;
        }
        
        // Ne pas traiter si en cours de traitement webhook
        if (getDolGlobalInt('SHOPIFY_INTEGRATION_PROCESSING_PRODUCT_WEBHOOK')) {
            self::logMessage("Traitement webhook en cours, ignorant trigger produit", LOG_DEBUG);
            return 0;
        }
        
        // Vérifier direction de synchronisation
        $syncUtils = new SyncUtils($db);
        if (!$syncUtils->isProductSyncToShopifyEnabled()) {
            self::logMessage("Synchronisation Dolibarr → Shopify désactivée pour les produits", LOG_INFO);
            return 0;
        }
        
        // v2.2.0: La synchronisation produit temps réel via trigger est désactivée.
        // Les produits sont synchronisés via le CRON export (ImportProductsCron).
        // Le trigger PRODUCT_CREATE/MODIFY dans le contexte web causerait un timeout
        // car ImportProducts fait des appels API Shopify bloquants.
        // TODO v3.0.0: Implémenter une file d'attente async pour la sync produit temps réel.
        self::logMessage("Trigger produit " . $action . " pour ID " . $object->id
            . " — sync déléguée au CRON export (pas de sync temps réel pour les produits)", LOG_DEBUG);
        
        // Ne jamais interrompre le processus Dolibarr
        return 0;
    }
    
    /**
     * Gère les événements liés aux expéditions
     * 
     * @param string $action Action du trigger
     * @param Expedition $object Objet expédition
     * @param User $user Utilisateur déclencheur
     * @param Translate $langs Traductions
     * @param Conf $conf Configuration
     * @return int 0 pour continuer
     */
    private static function handleShippingEvent($action, $object, $user, $langs, $conf)
    {
        global $db;
        
        // Vérifier que l'objet est bien une expédition
        if (!is_object($object) || !isset($object->table_element) || $object->table_element !== 'expedition') {
            return 0;
        }
        
        // Story 53-3 (site 3b) : garde SyncFlowPolicy (flux shipping, d2s ; storeId=0, statique).
        $policy = static::createSyncFlowPolicy($db);
        if (!$policy->isAllowed(SyncFlowPolicy::FLOW_SHIPPING, 'dolibarr_to_shopify', 0)) {
            self::logMessage("Synchronisation Dolibarr → Shopify désactivée pour les expéditions", LOG_INFO);
            return 0;
        }
        
        // Récupérer l'ID de la commande associée
        $orderId = $object->origin_id;
        
        if (empty($orderId)) {
            self::logMessage("Expédition sans commande associée: ID " . $object->id, LOG_WARNING);
            return 0;
        }
        
        self::logMessage("Synchronisation de l'expédition pour la commande ID " . $orderId, LOG_INFO);
        
        try {
            // Récupérer la commande associée
            $order = new Commande($db);
            $result = $order->fetch($orderId);
            
            if ($result <= 0) {
                self::logMessage("Commande introuvable pour l'expédition: ID " . $orderId, LOG_WARNING);
                return 0;
            }
            
            // Déterminer le nouveau statut
            // NOTE: Dans Dolibarr, une expédition validée peut correspondre à
            // un statut "expédié" ou "partiellement expédié" pour la commande
            
            // Vérifier si toutes les lignes sont expédiées
            $allLinesShipped = self::checkAllLinesShipped($order);
            
            // Mettre à jour le statut en conséquence
            $orderSync = new OrderSyncToShopify($db);
            
            // Statut expédié ou partiellement expédié selon les lignes
            $newStatus = $allLinesShipped ? Commande::STATUS_CLOSED : Commande::STATUS_VALIDATED;
            
            $result = $orderSync->updateOrderStatus($orderId, $newStatus);
            
            if ($result < 0) {
                self::logMessage("Erreur lors de la synchronisation de l'expédition: " . implode(', ', $orderSync->errors), LOG_ERR);
            } else {
                self::logMessage("Synchronisation réussie de l'expédition pour la commande ID " . $orderId, LOG_INFO);
            }
        } catch (Exception $e) {
            self::logMessage("Exception lors de la synchronisation de l'expédition: " . $e->getMessage(), LOG_ERR);
        }
        
        return 0;
    }
    
    /**
     * Gère les événements liés aux paiements (court-circuit : le flux sortant des paiements n'est pas disponible)
     * 
     * @param string $action Action du trigger
     * @param Paiement $object Objet paiement
     * @param User $user Utilisateur déclencheur
     * @param Translate $langs Traductions
     * @param Conf $conf Configuration
     * @return int 0 pour continuer
     */
    private static function handlePaymentEvent($action, $object, $user, $langs, $conf)
    {
        global $db;
        
        // Vérifier que l'objet est bien un paiement
        if (!is_object($object) || !isset($object->table_element) || $object->table_element !== 'paiement') {
            return 0;
        }
        
        // Story 53-3 (site 3c) : garde SyncFlowPolicy (flux order_payment, d2s ; storeId=0, statique).
        $policy = static::createSyncFlowPolicy($db);
        if (!$policy->isAllowed(SyncFlowPolicy::FLOW_ORDER_PAYMENT, 'dolibarr_to_shopify', 0)) {
            self::logMessage("Synchronisation Dolibarr → Shopify désactivée pour les paiements", LOG_INFO);
            return 0;
        }
        
        // Story paiement-trigger-fetchamounts-inexistante (décision mainteneur 09/11/2026) : court-circuit.
        // L'aval est un no-op (garde FLOW_ORDER_STATUS puis isOutboundOrderApiAvailable()) et la chaîne
        // d'origine appelait fetchAmounts() / llx_facture.fk_commande, absentes des cœurs 18/23/24.
        // Aucune lecture SQL, aucune construction d'OrderSyncToShopify ni de ShopifyApi (refresh de jeton HTTP
        // possible) dans la transaction de Paiement::create(). Réécriture avec le remplacement du flux sortant.
        self::logMessage("handlePaymentEvent - flux sortant des paiements non disponible", LOG_DEBUG);
        return 0;
    }

    /**
     * Gère les événements liés aux mouvements de stock (push Dolibarr → Shopify)
     *
     * Story 52-1 : deuxième point de branchement (le premier est le filtre de préfixe de
     * interface_99_modDoli2Shop_Doli2ShopTriggers::runTrigger()). $object est ici toujours
     * l'instance MouvementStock elle-même (seul appelant de call_trigger('STOCK_MOVEMENT', ...)
     * dans Dolibarr core), avec product_id fiable car assigné avant l'appel du trigger dans
     * MouvementStock::_create().
     *
     * @param string         $action Action du trigger (STOCK_MOVEMENT)
     * @param MouvementStock $object Objet mouvement de stock
     * @param User           $user   Utilisateur déclencheur
     * @param Translate      $langs  Traductions
     * @param Conf           $conf   Configuration
     * @return int 0 pour continuer (ne jamais interrompre le processus Dolibarr)
     */
    private static function handleStockEvent($action, $object, $user, $langs, $conf)
    {
        global $db;

        // Vérifier que l'objet est bien exploitable comme mouvement de stock
        if (!is_object($object) || (!isset($object->product_id) && !isset($object->fk_product))) {
            self::logMessage(
                "L'objet n'est pas un mouvement de stock exploitable: " . (is_object($object) ? get_class($object) : gettype($object)),
                LOG_WARNING
            );
            return 0;
        }

        // Pas de garde de sens ici : ShopifyStockTrigger::runTrigger() décide seul (pré-garde « au moins une cible »
        // puis garde décisive par boutique dans prepareStockPush()) — une garde globale au routeur bloquerait une
        // boutique réglée dolibarr_to_shopify dont le sens global est fermé, et ferait lire les boutiques deux fois.

        try {
            $stockTrigger = static::createStockTrigger($db);

            // Piège ordre des paramètres (Dev Notes story 52-1) : ShopifyStockTrigger::runTrigger()
            // attend ($action, $object, $user, $conf, $langs) — $conf/$langs inversés par rapport
            // aux handlers de manageTriggers() qui reçoivent ($action, $object, $user, $langs, $conf).
            // Transmission explicite dans le bon ordre pour ne pas propager l'inversion.
            $result = $stockTrigger->runTrigger($action, $object, $user, $conf, $langs);

            if ($result < 0) {
                self::logMessage("Erreur lors de la synchronisation du stock: " . implode(', ', $stockTrigger->errors), LOG_ERR);
            }
        } catch (Exception $e) {
            self::logMessage("Exception lors de la synchronisation du stock: " . $e->getMessage(), LOG_ERR);
        } catch (Error $e) {
            self::logMessage("Fatal error lors de la synchronisation du stock: " . $e->getMessage(), LOG_ERR);
        }

        // Ne jamais interrompre le processus Dolibarr
        return 0;
    }

    /**
     * Vérifie si toutes les lignes d'une commande sont expédiées
     *
     * @param Commande $order Commande à vérifier
     * @return bool True si toutes les lignes sont expédiées
     */
    private static function checkAllLinesShipped($order)
    {
        // Récupérer les lignes de la commande
        $order->fetch_lines();
        
        if (empty($order->lines)) {
            return false;
        }
        
        // Vérifier chaque ligne de la commande
        foreach ($order->lines as $line) {
            // Ignorer les lignes de type service (non expédiables)
            if ($line->product_type == 1) {
                continue;
            }
            
            // Récupérer la quantité expédiée
            $qtyShipped = $line->qty_shipped;
            
            // Si au moins une ligne n'est pas complètement expédiée, retourner false
            if ($qtyShipped < $line->qty) {
                return false;
            }
        }
        
        // Toutes les lignes sont expédiées
        return true;
    }
}