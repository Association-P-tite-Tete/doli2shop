<?php
/**
 * @file        class/orderlinksverifier.class.php
 * @brief       Rapport de détection des liaisons commande Shopify / commande Dolibarr écrites par l'ancienne recherche LIKE
 *
 * Story liaisons-commandes-erronees-ancien-like (2.6.3). De 2.1.7 à 2.6.2, `rebuildSyncEntry()` liait l'identifiant d'une
 * commande Shopify à la commande Dolibarr trouvée par `ref_client LIKE '%#1234%'` (sans filtre de boutique). Ce rapport
 * relit chez Shopify, par lots, le numéro de chaque identifiant lié et classe la liaison. LECTURE SEULE : aucune écriture
 * (ni liaison, ni commande, ni facture) ; la correction est manuelle (docs/ORDER_LINKS_VERIFY.md).
 *
 * Classes : `ok`, `wrong_number`, `wrong_store`, `unverifiable`, `not_accessible`. La classification est une fonction PURE.
 * Aucun texte affiché : messages et journal en anglais.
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

// Protection contre accès direct
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}

require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';

/**
 * Contrôle des liaisons de la table de synchronisation des commandes.
 */
class OrderLinksVerifier
{
    use LoggerTrait;

    public const CLASS_OK = 'ok';
    public const CLASS_WRONG_NUMBER = 'wrong_number';
    public const CLASS_WRONG_STORE = 'wrong_store';
    public const CLASS_UNVERIFIABLE = 'unverifiable';
    public const CLASS_NOT_ACCESSIBLE = 'not_accessible';
    /** Compteur (pas une classe de liaison) : boutique désactivée, non licenciée ou absente, jamais lue chez Shopify. */
    public const COUNT_STORE_UNAVAILABLE = 'store_unavailable';

    /** @var object */
    private $db;
    /** @var int */
    private $entity;

    /**
     * @param object $db     Handler base
     * @param int    $entity Entité courante
     */
    public function __construct($db, int $entity)
    {
        $this->db = $db;
        $this->entity = $entity;
    }

    /**
     * Pliage de casse et d'espaces finaux : mêmes règles que ShopifyOrderManager::refClientContainsOrderName().
     */
    private static function fold(string $value): string
    {
        $value = rtrim($value, ' ');
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    /**
     * Classe une liaison dont le numéro Shopify a pu être relu (fonction PURE, aucune base).
     *
     * @param  string|null $refClient       ref_client de la commande Dolibarr (null = commande absente)
     * @param  string      $shopifyName     Numéro relu chez Shopify (ex. "#1234")
     * @param  string      $linkPrefix      Préfixe de commande de la boutique de la liaison ('' = inconnu)
     * @param  string[]    $otherPrefixes   Préfixes de commande des AUTRES boutiques de l'entité
     * @return string      Une des constantes CLASS_OK, CLASS_WRONG_NUMBER, CLASS_WRONG_STORE, CLASS_UNVERIFIABLE
     */
    public static function classifyLink(?string $refClient, string $shopifyName, string $linkPrefix, array $otherPrefixes): string
    {
        if ($refClient === null) {
            return self::CLASS_UNVERIFIABLE;
        }
        $ref = self::fold($refClient);
        $name = self::fold($shopifyName);
        if ($ref === '' || $name === '') {
            return self::CLASS_UNVERIFIABLE;
        }
        // Formes écrites par le module : `Y`, `<préfixe>_Y`, `<préfixe>_Y [source]`, Y de forme `#\d+` ou numérique.
        if (preg_match('/^(?:(.*)_)?(#?[0-9]+)(?: \[.*\])?$/s', $ref, $m) !== 1) {
            return self::CLASS_UNVERIFIABLE;
        }
        $refPrefix = isset($m[1]) ? $m[1] : '';
        if (strpos($refPrefix, ' [') !== false) {
            return self::CLASS_UNVERIFIABLE;
        }
        // « Mauvais numéro » seulement si les DEUX numéros ont la forme `#?\d+` : tout autre format (numérotation personnalisée
        // de Shopify, `#1234-A`) n'est pas comparable. Le `#` initial est ignoré des deux côtés.
        if (preg_match('/^#?[0-9]+$/', $name) !== 1) {
            return self::CLASS_UNVERIFIABLE;
        }
        if (ltrim($m[2], '#') !== ltrim($name, '#')) {
            return self::CLASS_WRONG_NUMBER;
        }

        // Numéro concordant : le préfixe désigne-t-il une AUTRE boutique ? Préfixes vides ou identiques = non décidable.
        $linkPrefixFolded = self::fold($linkPrefix);
        if ($linkPrefixFolded !== '' && $refPrefix !== '' && $refPrefix !== $linkPrefixFolded) {
            foreach ($otherPrefixes as $otherPrefix) {
                $otherFolded = self::fold((string) $otherPrefix);
                if ($otherFolded !== '' && $otherFolded !== $linkPrefixFolded && $otherFolded === $refPrefix) {
                    return self::CLASS_WRONG_STORE;
                }
            }
        }
        return self::CLASS_OK;
    }

    /**
     * Vérifie un lot de liaisons (lecture seule, une requête Shopify par boutique présente dans le lot).
     *
     * @param  array<int,string> $storePrefixes  Préfixe de commande par rowid de boutique de l'entité
     * @param  int               $defaultStoreId Rowid de la boutique par défaut (0 si aucune) : `fk_store = 0` lui appartient
     * @param  int               $storeId        Boutique ciblée (0 = toutes)
     * @param  bool              $isSecondary    La boutique ciblée est-elle secondaire
     * @param  int               $limit          Liaisons par lot (1..50)
     * @param  int               $afterId        Curseur : liaisons d'identifiant > afterId
     * @param  callable          $apiFor         fn(int $fkStore): ?object  — objet exposant fetchOrderNamesByIds(), null si la boutique est indisponible (liaisons comptées `store_unavailable`, jamais lues)
     * @return array{success:bool,error:?string,checked:int,counts:array<string,int>,links:array<int,array>,has_more:bool,next_after_id:int}
     */
    public function verifyBatch(array $storePrefixes, int $defaultStoreId, int $storeId, bool $isSecondary, int $limit, int $afterId, callable $apiFor): array
    {
        $limit = max(1, min(50, $limit));
        $report = array(
            'success' => true, 'error' => null, 'checked' => 0, 'has_more' => false, 'next_after_id' => $afterId,
            'counts' => array(
                self::CLASS_OK => 0, self::CLASS_WRONG_NUMBER => 0, self::CLASS_WRONG_STORE => 0,
                self::CLASS_UNVERIFIABLE => 0, self::CLASS_NOT_ACCESSIBLE => 0, self::COUNT_STORE_UNAVAILABLE => 0,
            ),
            'links' => array(),
        );

        $sql = "SELECT o.id, o.fk_commande, o.fk_store, o.shopifyOrderId, c.rowid AS dolibarr_rowid, c.ref_client";
        $sql .= " FROM " . MAIN_DB_PREFIX . "doli2shop_orders AS o";
        $sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "commande AS c ON c.rowid = o.fk_commande";
        $sql .= " WHERE o.entity = " . (int) $this->entity;
        $sql .= " AND o.id > " . max(0, $afterId);
        $sql .= doli2shopBuildStoreScopedSqlFilter($storeId, $isSecondary, 'o.fk_store');
        $sql .= " ORDER BY o.id ASC LIMIT " . ($limit + 1);
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log('OrderLinksVerifier::verifyBatch - SQL error: ' . $this->db->lasterror(), LOG_WARNING);
            $report['success'] = false;
            $report['error'] = 'database_error';
            return $report;
        }
        $rows = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $rows[] = $obj;
        }
        if (count($rows) > $limit) {
            $report['has_more'] = true;
            $rows = array_slice($rows, 0, $limit);
        }

        // Une requête Shopify par boutique : on ne lit que les liaisons dont la commande Dolibarr existe et l'identifiant est numérique.
        $idsByStore = array();
        foreach ($rows as $row) {
            if ($row->dolibarr_rowid !== null && self::isNumericId((string) $row->shopifyOrderId)) {
                $idsByStore[$this->effectiveStore((int) $row->fk_store, $defaultStoreId)][] = (string) $row->shopifyOrderId;
            }
        }
        $namesByStore = array();
        $unavailableStores = array();
        $storeIds = array_keys($idsByStore);
        sort($storeIds);
        foreach ($storeIds as $fkStore) {
            $api = $apiFor((int) $fkStore);
            if ($api === null) {
                // Boutique désactivée, non licenciée ou absente : jamais lue ; ses liaisons sont comptées, le lot continue.
                $unavailableStores[(int) $fkStore] = true;
                continue;
            }
            $read = $api->fetchOrderNamesByIds(array_values(array_unique($idsByStore[$fkStore])));
            if (empty($read['success'])) {
                // Panne de lecture : lot arrêté, rien n'est classé, pas de suite.
                $this->log('OrderLinksVerifier::verifyBatch - Shopify read failed, batch stopped (store ' . (int) $fkStore . ')', LOG_WARNING);
                $report['success'] = false;
                $report['error'] = 'shopify_unavailable';
                $report['has_more'] = false;
                $report['counts'] = array_map('intval', array_fill_keys(array_keys($report['counts']), 0));
                return $report;
            }
            $namesByStore[$fkStore] = $read['names'];
        }

        foreach ($rows as $row) {
            $fkStore = (int) $row->fk_store;
            $effective = $this->effectiveStore($fkStore, $defaultStoreId);
            $orderId = (string) $row->shopifyOrderId;
            $class = self::CLASS_UNVERIFIABLE;
            $shopifyName = null;
            if ($row->dolibarr_rowid !== null && self::isNumericId($orderId) && isset($unavailableStores[$effective])) {
                $report['counts'][self::COUNT_STORE_UNAVAILABLE]++;
                $report['checked']++;
                $report['next_after_id'] = (int) $row->id;
                continue;
            }
            if ($row->dolibarr_rowid !== null && self::isNumericId($orderId)) {
                $shopifyName = $namesByStore[$effective][$orderId] ?? null;
                if ($shopifyName === null) {
                    $class = self::CLASS_NOT_ACCESSIBLE;
                } else {
                    $others = array();
                    foreach ($storePrefixes as $otherStoreId => $prefix) {
                        if ((int) $otherStoreId !== $effective) {
                            $others[] = (string) $prefix;
                        }
                    }
                    $class = self::classifyLink($row->ref_client === null ? '' : (string) $row->ref_client, $shopifyName, (string) ($storePrefixes[$effective] ?? ''), $others);
                }
            }
            $report['counts'][$class]++;
            $report['checked']++;
            $report['next_after_id'] = (int) $row->id;
            if ($class === self::CLASS_WRONG_NUMBER || $class === self::CLASS_WRONG_STORE) {
                $report['links'][] = $this->describeLink($row, $class, $shopifyName);
            }
        }
        return $report;
    }

    /**
     * Identifiant Shopify de commande : entier strictement positif de 1 à 20 chiffres.
     */
    private static function isNumericId(string $value): bool
    {
        return preg_match('/^[1-9][0-9]{0,19}$/', $value) === 1;
    }

    /**
     * Boutique réelle d'une liaison (`fk_store = 0` = boutique par défaut).
     */
    private function effectiveStore(int $fkStore, int $defaultStoreId): int
    {
        return $fkStore > 0 ? $fkStore : $defaultStoreId;
    }

    /**
     * Compte une requête `COUNT(*) AS nb` ; null (inconnu) et WARNING si la requête échoue : jamais un 0 trompeur.
     */
    private function countOrNull(string $sql): ?int
    {
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->log('OrderLinksVerifier::describeLink - count query failed: ' . $this->db->lasterror(), LOG_WARNING);
            return null;
        }
        $obj = $this->db->fetch_object($resql);
        return $obj ? (int) $obj->nb : null;
    }

    /**
     * Fiche d'une liaison suspecte : de quoi corriger à la main. Aucune donnée client.
     *
     * @param  object      $row
     * @param  string      $class
     * @param  string|null $shopifyName
     * @return array
     */
    private function describeLink($row, string $class, ?string $shopifyName): array
    {
        $dolibarrOrderId = (int) $row->fk_commande;
        $invoices = $this->countOrNull("SELECT COUNT(*) AS nb FROM " . MAIN_DB_PREFIX . "element_element WHERE sourcetype = 'commande' AND fk_source = " . $dolibarrOrderId . " AND targettype = 'facture'");
        $payments = $this->countOrNull(
            "SELECT COUNT(*) AS nb FROM " . MAIN_DB_PREFIX . "paiement_facture AS pf INNER JOIN " . MAIN_DB_PREFIX . "element_element AS ee"
            . " ON ee.fk_target = pf.fk_facture AND ee.targettype = 'facture' AND ee.sourcetype = 'commande' AND ee.fk_source = " . $dolibarrOrderId
        );
        $shipments = $this->countOrNull("SELECT COUNT(*) AS nb FROM " . MAIN_DB_PREFIX . "element_element WHERE sourcetype = 'commande' AND fk_source = " . $dolibarrOrderId . " AND targettype = 'shipping'");

        return array(
            'link_id' => (int) $row->id,
            'class' => $class,
            'fk_store' => (int) $row->fk_store,
            'dolibarr_order_id' => $dolibarrOrderId,
            'ref_client' => (string) $row->ref_client,
            'shopify_order_id' => (string) $row->shopifyOrderId,
            'shopify_order_name' => $shopifyName,
            'invoice_count' => $invoices,
            'payment_count' => $payments,
            'has_shipments' => $shipments === null ? null : $shipments > 0,
        );
    }

    /**
     * Point d'entrée des exports JSON : ne lève jamais (repli `available = false`).
     *
     * @param  object $db
     * @param  int    $entity
     * @return array{available:bool,count:int,dolibarr_order_ids:int[]}
     */
    public static function exportSummary($db, int $entity): array
    {
        try {
            return (new self($db, $entity))->diagnosticMultiStoreLinks();
        } catch (\Throwable $e) {
            return array('available' => false, 'count' => 0, 'dolibarr_order_ids' => array());
        }
    }

    /**
     * Diagnostic exporté : commandes Dolibarr liées dans PLUSIEURS boutiques (présomption forte, pas certitude).
     * Boutiques normalisées : `fk_store = 0` compte pour la boutique par défaut (une paire `(c, 0)` + `(c, défaut)` n'est
     * qu'UNE boutique).
     *
     * @return array{available:bool,count:int,dolibarr_order_ids:int[]}
     */
    public function diagnosticMultiStoreLinks(): array
    {
        $summary = array('available' => false, 'count' => 0, 'dolibarr_order_ids' => array());
        try {
            $defaultStoreId = 0;
            $resql = $this->db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "doli2shop_stores WHERE entity = " . (int) $this->entity . " AND is_default = 1 ORDER BY rowid ASC LIMIT 1");
            if ($resql && ($obj = $this->db->fetch_object($resql))) {
                $defaultStoreId = (int) $obj->rowid;
            }
            $base = " FROM " . MAIN_DB_PREFIX . "doli2shop_orders WHERE entity = " . (int) $this->entity
                . " GROUP BY fk_commande HAVING COUNT(DISTINCT CASE WHEN fk_store = 0 THEN " . $defaultStoreId . " ELSE fk_store END) > 1";
            $resql = $this->db->query("SELECT COUNT(*) AS nb FROM (SELECT fk_commande" . $base . ") AS multi_store_links");
            if (!$resql) {
                return $summary;
            }
            $summary['available'] = true;
            if ($obj = $this->db->fetch_object($resql)) {
                $summary['count'] = (int) $obj->nb;
            }
            $resql = $this->db->query("SELECT fk_commande" . $base . " ORDER BY fk_commande ASC LIMIT 50");
            if ($resql) {
                while ($obj = $this->db->fetch_object($resql)) {
                    $summary['dolibarr_order_ids'][] = (int) $obj->fk_commande;
                }
            }
        } catch (\Throwable $e) {
            $this->log('OrderLinksVerifier::diagnosticMultiStoreLinks - non-blocking error: ' . get_class($e), LOG_WARNING);
        }
        return $summary;
    }
}
