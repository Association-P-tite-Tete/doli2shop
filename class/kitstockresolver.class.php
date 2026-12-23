<?php
/**
 * @file        class/kitstockresolver.class.php
 * @brief       Stock d'un KIT Dolibarr (produit composé, `PRODUIT_SOUSPRODUITS`) calculé à partir de ses composants natifs :
 *              source UNIQUE de la valeur poussée vers Shopify (déclencheur, file, recalage, `POST /stock/push` ET cycle
 *              d'export du cron) et des kits ancêtres à remettre en file quand un composant bouge (story 67-11).
 *
 * @package     ShopifyIntegration
 * @subpackage  Classes
 * @category    stock
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.15
 * @since       2.6.3
 * @link        https://doli2shop.ptitetete.org
 *
 * Formule (mode réel ET virtuel) : on aplatit l'arbre du kit K ; `need(A, l)` = produit EXACT des quantités du chemin de A
 * à la feuille l, sommé sur les chemins (composant partagé compté une fois pour la somme), seulement si TOUS les liens du
 * chemin ont `incdec = 1`. `avail(l) = S_m(l) + Σ_{A ∈ 𝒜(K) au-dessus de l} Δ⁻(A) × need(A, l)` ; valeur =
 * `floor(round(min_l avail(l) / need(K, l), 6))`, `floor` appliqué UNE seule fois, à la fin. `Δ⁻(A) = min(stock_theorique -
 * stock_reel, 0)` en mode virtuel (la demande propre du kit et de ses sous-kits), 0 en mode réel, et 0 aussi quand le cœur
 * déduit déjà la demande des kits dans le virtuel des feuilles (`PRODUCT_STATS_WITH_PARENT_PROD_IF_INCDEC`).
 *
 * Aucune lecture SQL de `llx_product_association` : API natives `getChildsArbo(id, 1)`, `getFather()` et
 * `hasFatherOrChild(1)` seulement. Aucun appel réseau.
 */

// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}
require_once dirname(__FILE__) . '/LoggerTrait.php';
dol_include_once('/product/class/product.class.php');

/**
 * Class KitStockResolver
 */
class KitStockResolver
{
    use LoggerTrait;

    /** Profondeur maximale d'une composition (au-delà : `invalid` / `persistent`). */
    const MAX_DEPTH = 30;

    /** Développements de nœud maximaux par résolution (au-delà : `invalid` / `persistent`). */
    const MAX_NODES = 500;

    /** Kits ancêtres enfilés au plus par mouvement ou par événement (les plus petits ids). */
    const MAX_ANCESTORS_PER_MOVEMENT = 200;

    /** Kits DISTINCTS enfilés au plus par processus (au-delà : plus aucun NOUVEAU ancêtre). */
    const MAX_ANCESTORS_PER_PROCESS = 2000;

    /** Produits distincts traités au plus par événement de commande ou d'expédition (les plus petits ids). */
    const MAX_ORDER_PRODUCTS = 100;

    /**
     * Taille max des registres statiques du processus (propre au résolveur, même valeur que ShopifyStockTrigger) :
     * au-delà le registre est purgé (perte de l'optimisation seulement).
     */
    const MAX_REGISTRY_SIZE = 5000;

    /** Longueur maximale du résumé d'une sortie parasite du cœur (jamais journalisée telle quelle). */
    const OUTPUT_SUMMARY_LENGTH = 200;

    /** @var object Gestionnaire de base de données */
    private $db;

    /** @var int Entité courante */
    private $entity;

    /** @var array<string,array> Résultats de résolution du lot, clé `produit|mode` */
    private $batchResults = array();

    /** @var array<string,array|null> Stock des feuilles du lot, clé `produit|mode` (null = illisible) */
    private $batchLeaves = array();

    /** @var array<int,float|null> Δ brut des sous-kits du lot, clé produit (null = illisible) */
    private $batchDeltas = array();

    /** @var array<string,int> Mémo process de isCompositeKit(), clé `entité|produit` (1 ou 0 ; jamais -1) */
    private static $kitMemo = array();

    /** @var array<string,array<int,int>> Mémo process des ancêtres (LECTURE seulement), clé `entité|produit` */
    private static $ancestorMemo = array();

    /** @var array<int,bool> Kits DISTINCTS enfilés dans le processus (la taille est le compteur du plafond) */
    private static $enqueuedKits = array();

    /** @var array<string,bool> Avertissements déjà écrits dans le processus, clé `cause` */
    private static $warned = array();

    /**
     * @param object   $db     Gestionnaire de base de données
     * @param int|null $entity Entité (défaut : entité courante)
     */
    public function __construct($db, $entity = null)
    {
        global $conf;
        $this->db = $db;
        $this->entity = isset($entity) ? (int) $entity : (isset($conf->entity) ? (int) $conf->entity : 1);
    }

    /**
     * Remet à zéro les mémos PAR PROCESSUS (composition modifiée dans ce processus, tests).
     *
     * @return void
     */
    public static function resetProcessMemo()
    {
        self::$kitMemo = array();
        self::$ancestorMemo = array();
        self::$enqueuedKits = array();
        self::$warned = array();
    }

    /**
     * Vide SEULEMENT les mémos de COMPOSITION (`kitMemo`, `ancestorMemo`) : composition modifiée dans ce processus, ou début de
     * chaque lot du cron. Le plafond de kits enfilés (`enqueuedKits`) et les avertissements déjà écrits (`warned`) sont conservés.
     *
     * @return void
     */
    public static function resetCompositionMemo()
    {
        self::$kitMemo = array();
        self::$ancestorMemo = array();
    }

    /**
     * Remet à zéro le mémo PAR LOT (même moment que `$batchProducts` du déclencheur) : jamais entre deux lots ni deux processus.
     *
     * @return void
     */
    public function resetBatchMemo()
    {
        $this->batchResults = array();
        $this->batchLeaves = array();
        $this->batchDeltas = array();
    }

    // ------------------------------------------------------------------------------------------------------------------
    // Prérequis (constantes seulement : ZÉRO requête)
    // ------------------------------------------------------------------------------------------------------------------

    /**
     * Version majeure du cœur Dolibarr (redéfinie par les tests).
     *
     * @return int
     */
    protected function coreMajorVersion()
    {
        return defined('DOL_VERSION') ? (int) DOL_VERSION : 0;
    }

    /**
     * Lecture `!empty` d'une constante globale (sémantique du cœur 18 et de plusieurs options des cœurs 23/24).
     *
     * @param string $name Nom de la constante
     * @return bool
     */
    private function constantNotEmpty($name)
    {
        global $conf;
        return isset($conf->global) && is_object($conf->global) && !empty($conf->global->$name);
    }

    /**
     * `PRODUIT_SOUSPRODUITS` actif, avec la sémantique de lecture DU CŒUR utilisé : 18 `!empty` seul (mouvementstock
     * :607) ; 23/24 `getDolGlobalInt` ET `getDolGlobalString` vrais (`:333` lit l'entier, `:672` la chaîne) — le plus
     * restrictif au-delà de 18, donc le repli « legacy » dans le doute.
     *
     * @return bool
     */
    private function isSubProductsActive()
    {
        if ($this->coreMajorVersion() <= 18) {
            return $this->constantNotEmpty('PRODUIT_SOUSPRODUITS');
        }
        return getDolGlobalInt('PRODUIT_SOUSPRODUITS') && (bool) getDolGlobalString('PRODUIT_SOUSPRODUITS');
    }

    /**
     * Option du cœur qui déduit la demande des kits dans le `stock_theorique` des FEUILLES (commutateur du double comptage ;
     * `!empty` en 18, `getDolGlobalString` en 23/24 : `'oui'` active, `'0'` inactive dans les deux cas).
     *
     * @return bool
     */
    public function isCoreStatsOptionActive()
    {
        return $this->constantNotEmpty('PRODUCT_STATS_WITH_PARENT_PROD_IF_INCDEC');
    }

    /**
     * Prérequis du calcul, lus sur les constantes SEULES (aucune requête). Un prérequis manquant = valeur historique du
     * kit + un message par processus et par cause (DEBUG pour `subproducts_inactive`, WARNING pour les autres).
     *
     * @return array{met:bool,cause:string}
     */
    public function checkPrerequisites()
    {
        if (!$this->isSubProductsActive()) {
            // Défaut de Dolibarr (option « Kits / produits virtuels » inactive) : DEBUG, décision du mainteneur du 11/11/2026.
            $this->warnOnce('subproducts_inactive', "Calcul du stock des kits inactif : l'option « Kits / produits virtuels » du module Produits (PRODUIT_SOUSPRODUITS) n'est pas active ; stock propre du kit conservé", LOG_DEBUG);
            return array('met' => false, 'cause' => 'subproducts_inactive');
        }
        // Les DEUX noms sont testés quel que soit le cœur (constante absente = inactive).
        if ((bool) getDolGlobalString('PRODUIT_SOUSPRODUITS_ALWAYS_DISABLE_CHILDREN_STOCK_MOVE')) {
            $this->warnOnce('children_stock_move_disabled_2324', "Calcul du stock des kits inactif : PRODUIT_SOUSPRODUITS_ALWAYS_DISABLE_CHILDREN_STOCK_MOVE est posée (la vente d'un kit ne décrémente pas ses composants) ; stock propre du kit conservé");
            return array('met' => false, 'cause' => 'children_stock_move_disabled_2324');
        }
        if ($this->constantNotEmpty('INDEPENDANT_SUBPRODUCT_STOCK')) {
            $this->warnOnce('children_stock_move_disabled_18', "Calcul du stock des kits inactif : INDEPENDANT_SUBPRODUCT_STOCK est posée (la vente d'un kit ne décrémente pas ses composants) ; stock propre du kit conservé");
            return array('met' => false, 'cause' => 'children_stock_move_disabled_18');
        }
        if (getDolGlobalInt('PRODUIT_SOUSPRODUITS_ALSO_ENABLE_PARENT_STOCK_MOVE')) {
            $this->warnOnce('parent_stock_move_enabled', "Calcul du stock des kits inactif : PRODUIT_SOUSPRODUITS_ALSO_ENABLE_PARENT_STOCK_MOVE est posée (le kit a un stock propre mû) ; stock propre du kit conservé");
            return array('met' => false, 'cause' => 'parent_stock_move_enabled');
        }
        return array('met' => true, 'cause' => '');
    }

    /**
     * Prérequis remplis ? (constantes seulement, ZÉRO requête.)
     *
     * @return bool
     */
    public function prerequisitesMet()
    {
        $check = $this->checkPrerequisites();
        return $check['met'];
    }

    /**
     * L'utilisateur d'exécution est-il restreint sur les clients, au sens du cœur utilisé ? Test COPIÉ SUR LE CŒUR, PAR FAMILLE :
     * 18 (et 19-22, non mesurées : le plus restrictif) `empty($user->rights->societe->client->voir)` SANS exemption `fk_soc` ;
     * 23/24 `empty($user->fk_soc) && !$user->hasRight('societe','client','voir')` (un externe est exempté).
     *
     * @return bool
     */
    public function isClientViewRestricted()
    {
        global $user;
        if (!is_object($user)) {
            return true;
        }
        if ($this->coreMajorVersion() >= 23) {
            if (!empty($user->fk_soc)) {
                return false;
            }
            if (method_exists($user, 'hasRight')) {
                return !$user->hasRight('societe', 'client', 'voir');
            }
        }
        return empty($user->rights->societe->client->voir);
    }

    /**
     * Écrit un message (WARNING par défaut) une seule fois par processus et par cause.
     *
     * @param string $cause   Clé de la cause
     * @param string $message Message
     * @param int    $level   Niveau (défaut LOG_WARNING)
     * @return void
     */
    private function warnOnce($cause, $message, $level = LOG_WARNING)
    {
        if (isset(self::$warned[$cause])) {
            return;
        }
        if (count(self::$warned) >= self::MAX_REGISTRY_SIZE) {
            self::$warned = array();
        }
        self::$warned[$cause] = true;
        $this->log($message, $level);
    }

    // ------------------------------------------------------------------------------------------------------------------
    // Lecture du stock d'un produit (cascade extraite de ShopifyStockTrigger::getStockValue())
    // ------------------------------------------------------------------------------------------------------------------

    /**
     * Valeur de stock d'un produit selon le mode : cascade du stock virtuel (`stock_theorique` si défini, sinon les
     * accesseurs, sinon `stock_reel`) ou stock réel. Refactoring SANS changement de comportement de getStockValue().
     *
     * @param object $product          Produit Dolibarr chargé (`load_stock`)
     * @param bool   $useVirtualStock  true = stock virtuel
     * @return mixed Valeur brute
     */
    public function readProductStock($product, $useVirtualStock)
    {
        if ($useVirtualStock) {
            $this->log("Utilisation du stock virtuel configurée", LOG_DEBUG);

            // Cascade de détection du stock virtuel
            if (isset($product->stock_theorique)) {
                $stock = $product->stock_theorique;
                $this->log("Stock virtuel trouvé via stock_theorique: " . $stock, LOG_DEBUG);
            } elseif (method_exists($product, 'getStockTheoretic')) {
                $stock = $product->getStockTheoretic();
                $this->log("Stock virtuel trouvé via getStockTheoretic(): " . $stock, LOG_DEBUG);
            } elseif (method_exists($product, 'getStockTheorique')) {
                $stock = $product->getStockTheorique();
                $this->log("Stock virtuel trouvé via getStockTheorique(): " . $stock, LOG_DEBUG);
            } else {
                // Fallback au stock réel
                $stock = $product->stock_reel;
                $this->log("Stock virtuel non trouvé, utilisation du stock réel: " . $stock, LOG_DEBUG);
            }
        } else {
            // Utiliser le stock réel directement
            $stock = $product->stock_reel;
            $this->log("Utilisation du stock réel: " . $stock, LOG_DEBUG);
        }

        return $stock;
    }

    // ------------------------------------------------------------------------------------------------------------------
    // Détection d'un noyau de kit et ancêtres
    // ------------------------------------------------------------------------------------------------------------------

    /**
     * Appelle une lecture du cœur sous TAMPON DE SORTIE : `dol_print_error()` (échec SQL de `getChildsArbo()`, `getFather()`,
     * `hasFatherOrChild()`, `load_stock()`, `fetch_lines()`…) écrit du HTML dans la réponse web ou la sortie du cron. La sortie
     * est jetée ; un résumé borné, sans balise, est journalisé en DEBUG.
     *
     * @param callable $reader Lecture du cœur
     * @return mixed Retour de la lecture
     */
    public function callCoreQuietly($reader)
    {
        ob_start();
        try {
            return $reader();
        } finally {
            $output = (string) ob_get_clean();
            if ($output !== '') {
                $this->log("Sortie parasite du cœur Dolibarr ignorée : " . substr(trim(strip_tags($output)), 0, self::OUTPUT_SUMMARY_LENGTH), LOG_DEBUG);
            }
        }
    }

    /**
     * Le produit est-il un NOYAU de kit calculé ? Prérequis vrais (constantes) ET au moins un enfant (`hasFatherOrChild(1)`).
     * AUCUNE descente, AUCUN chargement de feuille ; résultat mémoïsé par processus (jamais `-1`).
     *
     * @param object $product Produit (id renseigné)
     * @return int 1 = noyau de kit, 0 = non, -1 = échec SQL du comptage
     */
    public function isCompositeKit($product)
    {
        if (!$this->prerequisitesMet()) {
            return 0;
        }
        return $this->countChildrenMemoized((int) $product->id, $product);
    }

    /**
     * @param int         $productId Produit
     * @param object|null $product   Produit déjà instancié (sinon un `Product` neuf)
     * @return int 1 / 0 / -1
     */
    private function countChildrenMemoized($productId, $product = null)
    {
        $key = $this->entity . '|' . $productId;
        if (isset(self::$kitMemo[$key])) {
            return self::$kitMemo[$key];
        }
        if ($product === null) {
            $product = new Product($this->db);
            $product->id = $productId;
        }
        $count = (int) $this->callCoreQuietly(function () use ($product) {
            return $product->hasFatherOrChild(1);
        });
        if ($count < 0) {
            return -1;
        }
        if (count(self::$kitMemo) >= self::MAX_REGISTRY_SIZE) {
            self::$kitMemo = array();
        }
        self::$kitMemo[$key] = ($count > 0) ? 1 : 0;
        return self::$kitMemo[$key];
    }

    /**
     * Kits ANCÊTRES d'un produit, par liens `incdec = 1` et `qty > 0`, de la MÊME entité, triés par id croissant (le produit
     * lui-même est exclu). `getFather()` : un appel par nœud distinct, `new Product` + `->id` sans `fetch`, `visited`,
     * profondeur 30, 500 nœuds. Mémo par processus en LECTURE seulement.
     *
     * @param int $productId Produit
     * @return int[]|null Ids triés ; null = échec de lecture des parents
     */
    public function getAncestorKitIds($productId)
    {
        $productId = (int) $productId;
        $key = $this->entity . '|' . $productId;
        if (isset(self::$ancestorMemo[$key])) {
            return self::$ancestorMemo[$key];
        }

        $visited = array($productId => true);
        $frontier = array($productId);
        $ancestors = array();
        $nodes = 0;
        $capped = false;
        for ($depth = 1; $depth <= self::MAX_DEPTH && !empty($frontier); $depth++) {
            $next = array();
            foreach ($frontier as $nodeId) {
                if (++$nodes > self::MAX_NODES) {
                    $this->warnOnce('ancestors_nodes_cap', "Remontée des kits ancêtres interrompue après " . self::MAX_NODES . " nœuds (produit " . $productId . ") : le reste est rattrapé par la rotation du cron");
                    $capped = true;
                    break 2;
                }
                $node = new Product($this->db);
                $node->id = $nodeId;
                $fathers = $this->callCoreQuietly(function () use ($node) {
                    return $node->getFather();
                });
                if (!is_array($fathers)) {
                    $this->log("getAncestorKitIds - Parents illisibles pour le produit " . $nodeId, LOG_ERR);
                    return null;
                }
                foreach ($fathers as $fatherKey => $father) {
                    $fatherId = (int) (isset($father['id']) ? $father['id'] : $fatherKey);
                    if ($fatherId <= 0 || isset($visited[$fatherId])) {
                        continue;
                    }
                    if ((int) (isset($father['incdec']) ? $father['incdec'] : 0) !== 1 || (float) (isset($father['qty']) ? $father['qty'] : 0) <= 0) {
                        continue; // lien non consommé à la vente : aucun effet sur la valeur du kit
                    }
                    if (isset($father['entity']) && (int) $father['entity'] !== $this->entity) {
                        $this->log("getAncestorKitIds - Kit " . $fatherId . " d'une autre entité (" . (int) $father['entity'] . ") non enfilé", LOG_DEBUG);
                        continue;
                    }
                    $visited[$fatherId] = true;
                    $ancestors[] = $fatherId;
                    $next[] = $fatherId;
                }
            }
            $frontier = $next;
        }
        if (!$capped && !empty($frontier)) {
            $this->warnOnce('ancestors_depth_cap', "Remontée des kits ancêtres interrompue à " . self::MAX_DEPTH . " niveaux (produit " . $productId . ")");
            $capped = true;
        }

        sort($ancestors, SORT_NUMERIC);
        if ($capped) {
            return $ancestors; // liste TRONQUÉE : jamais mise en mémo comme complète (relue, et le message répété une fois par processus)
        }
        if (count(self::$ancestorMemo) >= self::MAX_REGISTRY_SIZE) {
            self::$ancestorMemo = array();
        }
        self::$ancestorMemo[$key] = $ancestors;
        return $ancestors;
    }

    /**
     * Feuilles d'un kit (descente bornée par `getChildsArbo(., 1)`, liens `incdec = 1` et `qty > 0`, AUCUN chargement de stock).
     *
     * @param int $rootId Kit
     * @return int[]|null Ids des feuilles ; null = composition illisible, cyclique ou trop grande
     */
    private function getLeafIds($rootId)
    {
        $leaves = array();
        $nodes = 0;
        $done = array();
        $stack = array(array((int) $rootId, 0, array()));
        while (!empty($stack)) {
            list($nodeId, $depth, $path) = array_pop($stack);
            if (isset($path[$nodeId])) {
                return null; // cycle
            }
            if (isset($done[$nodeId])) {
                continue; // nœud déjà développé (DAG à forte fan-in) : ni compté, ni testé en profondeur, comme walkComposition()
            }
            if ($depth > self::MAX_DEPTH || ++$nodes > self::MAX_NODES) {
                return null;
            }
            $done[$nodeId] = true;
            $children = $this->readChildren($nodeId);
            if ($children === null) {
                return null;
            }
            if (empty($children)) {
                $leaves[$nodeId] = true;
                continue;
            }
            $path[$nodeId] = true;
            foreach ($children as $child) {
                if ((float) $child[1] <= 0 || (int) $child[4] !== 1) {
                    continue;
                }
                $stack[] = array((int) $child[0], $depth + 1, $path);
            }
        }
        $ids = array_keys($leaves);
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /**
     * Kits à remettre en file pour UN produit commandé : le kit lui-même et ses ancêtres s'il est un noyau de kit ; ses
     * ancêtres seulement s'il est une feuille ; RIEN pour un produit ordinaire sans ancêtre. Option du cœur active : aussi les
     * ancêtres de chacune des feuilles d'un noyau de kit (kits frères).
     *
     * @param int  $productId        Produit commandé
     * @param bool $coreOptionActive `PRODUCT_STATS_WITH_PARENT_PROD_IF_INCDEC` active
     * @return int[]|null Ids ; null = lecture impossible
     */
    public function getKitIdsForOrderedProduct($productId, $coreOptionActive)
    {
        $productId = (int) $productId;
        $kit = $this->countChildrenMemoized($productId);
        if ($kit < 0) {
            return null;
        }
        $ancestors = $this->getAncestorKitIds($productId);
        if ($ancestors === null) {
            return null;
        }
        $ids = $ancestors;
        if ($kit === 1) {
            $ids[] = $productId;
            if ($coreOptionActive) {
                $leafIds = $this->getLeafIds($productId);
                if ($leafIds === null) {
                    return null;
                }
                foreach ($leafIds as $leafId) {
                    $leafAncestors = $this->getAncestorKitIds($leafId);
                    if ($leafAncestors === null) {
                        return null;
                    }
                    $ids = array_merge($ids, $leafAncestors);
                }
            }
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /**
     * Applique les plafonds d'enfilage : les 200 plus petits ids par mouvement/événement, puis 2 000 kits DISTINCTS par
     * processus (un kit déjà compté est réécrit à chaque fois sans augmenter le compteur ; au-delà : plus aucun NOUVEAU).
     *
     * @param int[] $kitIds Kits candidats
     * @return int[] Kits à enfiler, triés par id croissant
     */
    public function limitKitIdsForEnqueue(array $kitIds)
    {
        $kitIds = array_values(array_unique(array_map('intval', $kitIds)));
        sort($kitIds, SORT_NUMERIC);
        if (count($kitIds) > self::MAX_ANCESTORS_PER_MOVEMENT) {
            $this->warnOnce('per_movement_cap', "Plus de " . self::MAX_ANCESTORS_PER_MOVEMENT . " kits à remettre en file pour un même mouvement ou événement : les " . self::MAX_ANCESTORS_PER_MOVEMENT . " plus petits ids sont enfilés, le reste est rattrapé par la rotation du cron");
            $kitIds = array_slice($kitIds, 0, self::MAX_ANCESTORS_PER_MOVEMENT);
        }
        $kept = array();
        $dropped = false;
        foreach ($kitIds as $kitId) {
            if (isset(self::$enqueuedKits[$kitId])) {
                $kept[] = $kitId;
            } elseif (count(self::$enqueuedKits) < self::MAX_ANCESTORS_PER_PROCESS) {
                self::$enqueuedKits[$kitId] = true;
                $kept[] = $kitId;
            } else {
                $dropped = true;
            }
        }
        if ($dropped) {
            $this->warnOnce('per_process_cap', "Plafond de " . self::MAX_ANCESTORS_PER_PROCESS . " kits distincts remis en file par ce processus atteint : plus aucun nouveau kit enfilé, le reste est rattrapé par la rotation du cron");
        }
        return $kept;
    }

    /**
     * Borne les produits distincts d'un événement de commande (les 100 plus petits ids).
     *
     * @param int[] $productIds Produits des lignes
     * @return int[] Triés, bornés
     */
    public function limitOrderProductIds(array $productIds)
    {
        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        sort($productIds, SORT_NUMERIC);
        if (count($productIds) > self::MAX_ORDER_PRODUCTS) {
            $this->warnOnce('per_order_cap', "Plus de " . self::MAX_ORDER_PRODUCTS . " produits distincts sur une commande ou une expédition : les " . self::MAX_ORDER_PRODUCTS . " plus petits ids sont traités, le reste est rattrapé par la rotation du cron");
            $productIds = array_slice($productIds, 0, self::MAX_ORDER_PRODUCTS);
        }
        return $productIds;
    }

    // ------------------------------------------------------------------------------------------------------------------
    // Résolution
    // ------------------------------------------------------------------------------------------------------------------

    /**
     * Stock calculé d'un kit.
     *
     * @param object $product          Produit chargé (`fetch` + `load_stock` COMPLET, sans `novirtual` en mode virtuel)
     * @param bool   $useVirtualStock  Réglage réel/virtuel DE LA BOUTIQUE (jamais une lecture globale propre)
     * @return array{status:string,value:int|null,kind:string|null,message:string}
     *         status : `disabled` (prérequis manquants : valeur historique), `not_kit`, `computed`, `no_limiting_component`
     *         (valeur historique), `invalid` (aucun envoi, jamais 0 : `kind` = `transient` | `persistent`)
     */
    public function resolve($product, $useVirtualStock)
    {
        $useVirtualStock = (bool) $useVirtualStock;
        $productId = (int) $product->id;
        $memoKey = $productId . '|' . ($useVirtualStock ? 'v' : 'r');
        if (isset($this->batchResults[$memoKey])) {
            return $this->batchResults[$memoKey];
        }
        $result = $this->resolveUncached($product, $productId, $useVirtualStock);
        $this->batchResults[$memoKey] = $result;
        return $result;
    }

    /**
     * @param string      $status  Statut
     * @param int|null    $value   Valeur
     * @param string|null $kind    transient | persistent
     * @param string      $message Message
     * @return array{status:string,value:int|null,kind:string|null,message:string}
     */
    private function outcome($status, $value = null, $kind = null, $message = '')
    {
        return array('status' => $status, 'value' => $value, 'kind' => $kind, 'message' => $message);
    }

    /**
     * @param object $product         Produit
     * @param int    $productId       Id
     * @param bool   $useVirtualStock Mode
     * @return array{status:string,value:int|null,kind:string|null,message:string}
     */
    private function resolveUncached($product, $productId, $useVirtualStock)
    {
        if (!$this->prerequisitesMet()) {
            return $this->outcome('disabled');
        }
        $kit = $this->countChildrenMemoized($productId, $product);
        if ($kit < 0) {
            return $this->unreadable($product, $productId);
        }
        if ($kit === 0) {
            return $this->outcome('not_kit');
        }

        $coreOption = $this->isCoreStatsOptionActive();
        if ($useVirtualStock && $coreOption && $this->isClientViewRestricted()) {
            $this->warnOnce('client_view_right_missing', "Stock virtuel des kits non calculé : PRODUCT_STATS_WITH_PARENT_PROD_IF_INCDEC est active et l'utilisateur d'exécution n'a pas le droit « voir tous les clients » (societe->client->voir) ; stock propre du kit conservé. Donnez ce droit à l'utilisateur technique (DOLI2SHOP_WEBHOOK_USER_ID, assistant de configuration).");
            return $this->outcome('disabled');
        }

        // Arbre aplati : besoins exacts par feuille, par nœud (programmation dynamique : un composant partagé n'est jamais
        // développé deux fois, un cycle est détecté par chemin).
        $state = array('needs' => array(), 'nodes' => 0, 'failure' => null, 'rootProduct' => $product);
        $this->walkComposition($productId, array(), 0, $state);
        if ($state['failure'] !== null) {
            return $state['failure'];
        }
        $needs = $state['needs'];
        if (empty($needs[$productId])) {
            $this->log("resolve - Kit " . $this->productRef($product) . " : aucune feuille consommée à la vente (liens incdec = 0 ou quantités nulles), valeur historique conservée", LOG_DEBUG);
            return $this->outcome('no_limiting_component');
        }

        // Feuilles limitantes : gérées en stock, lues dans le mode de la boutique.
        $leafStock = array();
        foreach ($needs[$productId] as $leafId => $need) {
            if ($need <= 0) {
                continue;
            }
            $leaf = $this->readLeaf((int) $leafId, $useVirtualStock);
            if ($leaf === null) {
                return $this->unreadable($product, (int) $leafId);
            }
            if (!$leaf['managed']) {
                continue; // service / produit non géré en stock : ne limite pas
            }
            $leafStock[(int) $leafId] = $leaf['stock'];
        }
        if (empty($leafStock)) {
            $this->log("resolve - Kit " . $this->productRef($product) . " : aucune feuille limitante (composants non gérés en stock), valeur historique conservée", LOG_DEBUG);
            return $this->outcome('no_limiting_component');
        }

        // Demande propre du kit et de ses sous-kits (mode virtuel seulement, jamais quand le cœur la déduit déjà des feuilles).
        $deductions = array(); // leafId => somme des Δ⁻(A) × need(A, l)
        if ($useVirtualStock && !$coreOption) {
            foreach (array_keys($needs) as $nodeId) {
                $nodeId = (int) $nodeId;
                if (empty($needs[$nodeId]) || ($nodeId !== $productId && isset($needs[$nodeId][$nodeId]))) {
                    continue; // une feuille n'est pas un sous-kit
                }
                $delta = $this->readKitDelta($nodeId, $product);
                if ($delta === null) {
                    return $this->unreadable($product, $nodeId);
                }
                $negative = min($delta, 0.0); // seule la part négative (demande client déjà déduite par le cœur)
                if ($negative == 0.0) {
                    continue;
                }
                foreach ($needs[$nodeId] as $leafId => $need) {
                    if (!isset($deductions[$leafId])) {
                        $deductions[$leafId] = 0.0;
                    }
                    $deductions[$leafId] += $negative * $need;
                }
            }
        }

        $minimum = null;
        foreach ($leafStock as $leafId => $stock) {
            $avail = $stock + (isset($deductions[$leafId]) ? $deductions[$leafId] : 0.0);
            $ratio = $avail / $needs[$productId][$leafId];
            if ($minimum === null || $ratio < $minimum) {
                $minimum = $ratio;
            }
        }
        $value = (int) floor(round($minimum, 6)); // floor UNE seule fois, à la fin (jamais round / ceil)
        $this->log("resolve - Kit " . $this->productRef($product) . " : stock calculé " . $value . " (" . ($useVirtualStock ? 'virtuel' : 'réel') . ")", LOG_DEBUG);
        return $this->outcome('computed', $value);
    }

    /**
     * Parcours de la composition : calcule `needs[nœud][feuille]`. Un nœud sans enfant est une feuille ; seuls les liens
     * `incdec = 1` et `qty > 0` comptent. Échecs : cycle, profondeur, nombre de nœuds (`persistent`), lecture (`transient`).
     *
     * @param int   $nodeId Nœud
     * @param array $path   Nœuds du chemin courant (détection de cycle)
     * @param int   $depth  Profondeur
     * @param array $state  [IN/OUT] needs, nodes, failure ; rootProduct (référence des messages)
     * @return void
     */
    private function walkComposition($nodeId, array $path, $depth, array &$state)
    {
        if ($state['failure'] !== null || isset($state['needs'][$nodeId])) {
            return;
        }
        $rootProduct = $state['rootProduct'];
        if (isset($path[$nodeId])) {
            $state['failure'] = $this->outcome('invalid', null, 'persistent', $this->localKitText(
                'KitStockInvalidCycle',
                'Kit %s : stock non envoyé à Shopify, la composition contient un cycle (un produit est, directement ou non, son propre composant). Corrigez la composition dans Dolibarr.',
                $this->productRef($rootProduct)
            ));
            return;
        }
        if ($depth > self::MAX_DEPTH) {
            $state['failure'] = $this->outcome('invalid', null, 'persistent', $this->localKitText(
                'KitStockInvalidDepth',
                'Kit %s : stock non envoyé à Shopify, la composition dépasse %s niveaux de profondeur. Simplifiez la composition dans Dolibarr.',
                $this->productRef($rootProduct),
                self::MAX_DEPTH
            ));
            return;
        }
        if (++$state['nodes'] > self::MAX_NODES) {
            $state['failure'] = $this->outcome('invalid', null, 'persistent', $this->localKitText(
                'KitStockInvalidNodes',
                'Kit %s : stock non envoyé à Shopify, la composition dépasse %s produits à examiner. Simplifiez la composition dans Dolibarr.',
                $this->productRef($rootProduct),
                self::MAX_NODES
            ));
            return;
        }

        $children = $this->readChildren($nodeId);
        if ($children === null) {
            $state['failure'] = $this->unreadable($rootProduct, $nodeId);
            return;
        }
        if (empty($children)) {
            if ($depth === 0) {
                // Racine sans enfant lu par `getChildsArbo()` : on recompte HORS mémo. 0 = plus un kit (composition vidée depuis le
                // mémo) : valeur historique ; > 0 = kit AUTO-RÉFÉRENCÉ (A → A, que getChildsArbo exclut) : jamais sa propre feuille
                // (double décompte en virtuel), cycle.
                $recount = (int) $this->callCoreQuietly(function () use ($rootProduct) {
                    return $rootProduct->hasFatherOrChild(1);
                });
                if ($recount < 0) {
                    $state['failure'] = $this->unreadable($rootProduct, $nodeId);
                    return;
                }
                if ($recount === 0) {
                    $state['failure'] = $this->outcome('not_kit');
                    return;
                }
                $state['failure'] = $this->outcome('invalid', null, 'persistent', $this->localKitText(
                    'KitStockInvalidCycle',
                    'Kit %s : stock non envoyé à Shopify, la composition contient un cycle (un produit est, directement ou non, son propre composant). Corrigez la composition dans Dolibarr.',
                    $this->productRef($rootProduct)
                ));
                return;
            }
            $state['needs'][$nodeId] = array($nodeId => 1.0); // feuille
            return;
        }

        $path[$nodeId] = true;
        $needs = array();
        foreach ($children as $child) {
            $childId = (int) $child[0];
            $qty = (float) $child[1];
            if ($qty <= 0) {
                $this->warnOnce('qty_' . $nodeId . '_' . $childId, "Composition du produit " . $nodeId . " : la ligne du composant " . $childId . " a une quantité nulle ou négative, ignorée");
                continue;
            }
            if ((int) $child[4] !== 1) {
                continue; // lien incdec = 0 : non consommé à la vente, ni son sous-arbre
            }
            $this->walkComposition($childId, $path, $depth + 1, $state);
            if ($state['failure'] !== null) {
                return;
            }
            foreach ($state['needs'][$childId] as $leafId => $leafNeed) {
                $needs[$leafId] = (isset($needs[$leafId]) ? $needs[$leafId] : 0.0) + $qty * $leafNeed;
            }
        }
        $state['needs'][$nodeId] = $needs;
    }

    /**
     * Enfants de premier niveau (`getChildsArbo(id, 1)`, sous tampon de sortie).
     *
     * @param int $nodeId Produit
     * @return array|null Lignes (indice 0 id, 1 qty, 2 type, 3 libellé, 4 incdec, 5 ref) ; null = lecture impossible
     */
    private function readChildren($nodeId)
    {
        $node = new Product($this->db);
        $node->id = (int) $nodeId;
        $children = $this->callCoreQuietly(function () use ($node, $nodeId) {
            return $node->getChildsArbo((int) $nodeId, 1);
        });
        if (!is_array($children)) {
            $this->log("readChildren - Composition illisible pour le produit " . (int) $nodeId, LOG_ERR);
            return null;
        }
        return array_values($children);
    }

    /**
     * Stock d'une feuille : `fetch` + `load_stock('warehouseopen,warehouseinternal')`. Mode réel : `novirtual` ajouté ; mode
     * virtuel : JAMAIS `novirtual` (le cœur pose `stock_theorique = 0` avant de le calculer). Mémo par lot `(produit, mode)`.
     *
     * @param int  $leafId          Feuille
     * @param bool $useVirtualStock Mode
     * @return array{stock:float,managed:bool}|null null = illisible
     */
    private function readLeaf($leafId, $useVirtualStock)
    {
        $memoKey = $leafId . '|' . ($useVirtualStock ? 'v' : 'r');
        if (array_key_exists($memoKey, $this->batchLeaves)) {
            return $this->batchLeaves[$memoKey];
        }
        $leaf = new Product($this->db);
        $fetched = (int) $this->callCoreQuietly(function () use ($leaf, $leafId) {
            return $leaf->fetch($leafId);
        });
        if ($fetched <= 0) {
            $this->log("readLeaf - Composant " . $leafId . " illisible ou introuvable (fetch=" . $fetched . ")", LOG_ERR);
            $this->batchLeaves[$memoKey] = null;
            return null;
        }
        $managed = method_exists($leaf, 'isStockManaged')
            ? (bool) $leaf->isStockManaged()
            : ((int) $leaf->type !== 1 || getDolGlobalInt('STOCK_SUPPORTS_SERVICES') > 0);
        if (!$managed) {
            return $this->batchLeaves[$memoKey] = array('stock' => 0.0, 'managed' => false);
        }
        $option = $useVirtualStock ? 'warehouseopen,warehouseinternal' : 'warehouseopen,warehouseinternal,novirtual';
        $loaded = (int) $this->callCoreQuietly(function () use ($leaf, $option) {
            return $leaf->load_stock($option);
        });
        if ($loaded < 0) {
            $this->log("readLeaf - Stock du composant " . $leafId . " illisible (load_stock=" . $loaded . ")", LOG_ERR);
            $this->batchLeaves[$memoKey] = null;
            return null;
        }
        return $this->batchLeaves[$memoKey] = array('stock' => (float) $this->readProductStock($leaf, $useVirtualStock), 'managed' => true);
    }

    /**
     * Δ brut d'un nœud du kit après un `load_stock` COMPLET : `stock_theorique - stock_reel` (somme de toutes les composantes du
     * virtuel du cœur qui portent sur le nœud lui-même).
     *
     * @param int    $nodeId Nœud
     * @param object $root   Produit racine déjà chargé (Δ lu sur lui sans nouvelle requête)
     * @return float|null null = illisible
     */
    private function readKitDelta($nodeId, $root)
    {
        if ($nodeId === (int) $root->id) {
            return $this->deltaOf($root);
        }
        if (array_key_exists($nodeId, $this->batchDeltas)) {
            return $this->batchDeltas[$nodeId];
        }
        $node = new Product($this->db);
        $fetched = (int) $this->callCoreQuietly(function () use ($node, $nodeId) {
            return $node->fetch($nodeId);
        });
        if ($fetched <= 0 || (int) $this->callCoreQuietly(function () use ($node) {
            return $node->load_stock('warehouseopen,warehouseinternal');
        }) < 0) {
            $this->log("readKitDelta - Sous-kit " . $nodeId . " illisible", LOG_ERR);
            return $this->batchDeltas[$nodeId] = null;
        }
        return $this->batchDeltas[$nodeId] = $this->deltaOf($node);
    }

    /**
     * @param object $node Produit chargé
     * @return float
     */
    private function deltaOf($node)
    {
        if (!isset($node->stock_theorique)) {
            return 0.0;
        }
        return (float) $node->stock_theorique - (float) $node->stock_reel;
    }

    /**
     * Résultat `invalid` / `transient` pour une lecture impossible (produit introuvable ou illisible, erreur SQL).
     *
     * @param object $kit       Kit
     * @param int    $unreadable Produit illisible
     * @return array{status:string,value:null,kind:string,message:string}
     */
    private function unreadable($kit, $unreadable)
    {
        return $this->outcome('invalid', null, 'transient', $this->localKitText(
            'KitStockInvalidUnreadable',
            'Kit %s : stock non envoyé à Shopify, le produit %s de sa composition est illisible (erreur de lecture ou produit introuvable). Nouvel essai au prochain cycle.',
            $this->productRef($kit),
            (int) $unreadable
        ));
    }

    /**
     * @param object|null $product Produit
     * @return string Référence, sinon `#id`
     */
    private function productRef($product)
    {
        if (is_object($product) && isset($product->ref) && $product->ref !== '') {
            return (string) $product->ref;
        }
        return '#' . (is_object($product) && isset($product->id) ? (int) $product->id : 0);
    }

    /**
     * Texte d'un message de kit invalide, traduit (5 langues, clés `doli2shop.lang`) avec repli français si la traduction est
     * indisponible (CRON sans `$langs`, clé absente) — jamais la clé brute. Arguments : référence du kit, ids numériques,
     * constantes de limite (aucune donnée sensible). Même logique que `ImportProducts::localRefusalText()`.
     *
     * @param string $key      Clé de langue
     * @param string $fallback Repli (format sprintf)
     * @param mixed  ...$args  Arguments
     * @return string
     */
    public function localKitText($key, $fallback, ...$args)
    {
        global $langs;
        if (is_object($langs) && method_exists($langs, 'transnoentitiesnoconv')) {
            try {
                if (method_exists($langs, 'load')) {
                    $langs->load('doli2shop');
                }
                $translated = $langs->transnoentitiesnoconv($key, ...$args);
                if (is_string($translated) && $translated !== '' && $translated !== $key && strpos($translated, $key) === false) {
                    return $translated;
                }
            } catch (\Throwable $e) {
                // repli
            }
        }
        return vsprintf($fallback, $args);
    }
}
