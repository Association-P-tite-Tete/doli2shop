<?php
/**
 * @file        lib/doli2shop.lib.php
 * @brief       Library files with common functions for Doli2Shop
 *
 * @package     Doli2Shop
 * @subpackage  Lib
 * @category    lib
 * @author      P'tite Tête
 * @copyright   2022-2025 Robert Steinbacher<robert.steinbacher@xivtech.de>
 * @copyright   2022-2025 Thomas Meigen<info@meigensmartsolutions.de>
 * @copyright   2024-2026 P'tite Tête <doli2shop@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.15
 * @since       1.0.0
 * @link        http://www.dolibarr.org
 * @link        https://doli2shop.ptitetete.org
 */

// Version centralisée — source unique
require_once dirname(__FILE__) . '/version.lib.php';

// Story suite-de-tests-appelle-l-api-de-production (AC2) : valeurs par défaut de PRODUCTION,
// lues par getDolGlobalString() partout ci-dessous où une URL d'API est construite — le SEUL
// endroit où ces deux littéraux doivent apparaître en dur dans ce fichier (tout autre site
// fait échouer test/unit/NoHardcodedProductionApiUrlGuardTest.php). test/bootstrap.php définit
// ces deux constantes AVANT de charger ce fichier, avec une valeur inerte : la garde `!defined()`
// ci-dessous cède alors la main à cette valeur de test, quel que soit l'ordre d'exécution des
// tests (contrairement à un override via $conf->global, qu'un `$conf = new \stdClass()` fait
// dans le setUp() d'un AUTRE fichier de test peut effacer avant que ce fichier ne soit sollicité).
if (!defined('DOLI2SHOP_BILLING_API_ENDPOINT_DEFAULT')) {
    define('DOLI2SHOP_BILLING_API_ENDPOINT_DEFAULT', 'https://doli2shop.ptitetete.org/api/billing.php');
}
if (!defined('DOLI2SHOP_VERSION_API_ENDPOINT_DEFAULT')) {
    define('DOLI2SHOP_VERSION_API_ENDPOINT_DEFAULT', 'https://doli2shop.ptitetete.org/api/version.php');
}

/**
 * Point de résolution UNIQUE de l'URL de l'API Billing — Review 3 couches 27/09 (finding MEDIUM
 * n°3) : deux noms de surcharge coexistaient pour le même endpoint, `DOLI2SHOP_BILLING_API_ENDPOINT`
 * ici et `SHOPIFY_BILLING_API_ENDPOINT` dans `SupportManager::getBillingApiEndpoint()`. Unifiés sur
 * UN nom canonique — `DOLI2SHOP_BILLING_API_ENDPOINT` — avec l'ancien nom conservé en repli pour ne
 * casser aucune surcharge déjà déployée chez un client sous l'ancien nom.
 *
 * Partagée par lib/doli2shop.lib.php, class/supportmanager.class.php (via
 * SupportManager::getBillingApiEndpoint()) et tous les écrans admin/ qui appellent billing.php
 * (stores.php, shopify_license.php, diagnostic.php, health.php). Tout appel curl vers billing.php
 * DOIT passer par cette fonction, jamais par un littéral en dur ni par un getDolGlobalString()
 * direct — cf. test/unit/NoHardcodedProductionApiUrlGuardTest.php (garde-fou, périmètre étendu à
 * admin/ le 27/09).
 *
 * @return string URL de base de l'API Billing (sans query string)
 */
function doli2shopGetBillingApiEndpoint()
{
    return getDolGlobalString(
        'DOLI2SHOP_BILLING_API_ENDPOINT',
        getDolGlobalString('SHOPIFY_BILLING_API_ENDPOINT', DOLI2SHOP_BILLING_API_ENDPOINT_DEFAULT)
    );
}

/**
 * Lit le cache de statut de licence d'un domaine, et refuse ce qu'il ne peut pas avoir ecrit.
 *
 * Retourne le tableau mis en cache, ou `null` si rien d'exploitable — l'appelant reinterroge
 * alors le serveur. Ne bloque JAMAIS de lui-meme : le pire cas est un appel reseau de plus.
 *
 * ⚠️ La borne haute sur l'expiration est le coeur de cette fonction. Ce code n'ecrit jamais une
 * expiration au-dela de `time() + DOLI2SHOP_LICENSE_CACHE_TTL` ; en rencontrer une signifie que
 * la constante vient d'ailleurs — typiquement d'un administrateur Dolibarr, qui edite les
 * constantes du module depuis l'ecran natif `const.php?visible=all`, sans SQL.
 *
 * C'est le moyen le moins cher de neutraliser le gate de licence, et il ne casse AUCUNE
 * signature : il suffit de mettre en cache une reponse credible dont le champ signe
 * `sync_stops_at` est simplement ABSENT, et de repousser l'expiration de dix ans. Le module ne
 * recoit alors jamais de date d'arret, le gate reste inactif, et le serveur n'est plus jamais
 * consulte. Signer une valeur ne protege pas de son omission ; borner sa fraicheur, si.
 * (Trouve en review le 13/09/2026, vecteur 1 du cadrage.)
 *
 * @param  string     $shopDomain Domaine de la boutique
 * @return array|null Statut mis en cache, ou null s'il faut reinterroger le serveur
 */
function doli2shopReadCachedLicenseStatus(string $shopDomain): ?array
{
    if ($shopDomain === '') {
        return null;
    }

    $domainHash = md5($shopDomain);
    $cached     = getDolGlobalString('DOLI2SHOP_LICENSE_STATUS_' . $domainHash);
    $expiry     = getDolGlobalInt('DOLI2SHOP_LICENSE_STATUS_EXPIRY_' . $domainHash, 0);

    if ($cached === '' || $expiry <= time()) {
        return null;
    }

    if ($expiry > time() + DOLI2SHOP_LICENSE_CACHE_TTL) {
        return null;
    }

    $decoded = json_decode($cached, true);

    return is_array($decoded) ? $decoded : null;
}

/**
 * Duree de vie du cache de statut de licence, en secondes.
 *
 * Source UNIQUE : elle borne l'ecriture ET la lecture. C'est la lecture qui compte le plus —
 * une expiration trouvee au-dela de `time() + cette valeur` ne peut pas venir de nous, et
 * trahit une constante forgee (cf. le commentaire detaille au point de lecture).
 */
if (!defined('DOLI2SHOP_LICENSE_CACHE_TTL')) {
    define('DOLI2SHOP_LICENSE_CACHE_TTL', 300);
}

/**
 * Format a datetime as relative time ("il y a X min/h/j")
 *
 * @param string|null $datetime SQL datetime string or null
 * @return string Formatted relative time string
 * @since 2.2.0 Story 4.2 — Health dashboard widget
 */
// Requis pour dolibarr_set_const() : core/lib/admin.lib.php n'est PAS auto-chargé hors
// contexte admin (donc absent en CRON). Sans cette inclusion, l'appel meurt sur « Call to
// undefined function » — et aucune suite de tests ne peut le voir, le stub définissant la
// fonction (dette Story 53-1). Incident réel : 2026-08-13.
if (defined('DOL_DOCUMENT_ROOT')) {
    @include_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
}

function doli2shopFormatRelativeTime($datetime)
{
    global $langs;
    if (empty($datetime)) {
        return $langs->trans("HealthNeverSynced");
    }
    $timestamp = strtotime($datetime);
    if ($timestamp === false) {
        return $langs->trans("HealthNeverSynced");
    }
    $diff = time() - $timestamp;
    if ($diff < 0) {
        $diff = 0;
    }
    if ($diff < 60) {
        return $langs->trans("HealthSyncJustNow");
    }
    if ($diff < 3600) {
        return $langs->trans("HealthSyncMinutesAgo", floor($diff / 60));
    }
    if ($diff < 86400) {
        return $langs->trans("HealthSyncHoursAgo", floor($diff / 3600));
    }
    return $langs->trans("HealthSyncDaysAgo", floor($diff / 86400));
}

/**
 * « Forcer le renvoi complet » : état de `shopify_media_ids` (JSON décodé) remis à neuf pour qu'un lot READY ne soit pas réutilisé.
 * Invalide le hash composite (`hash` = null) — sinon le chemin « lot réutilisé » de ImportProducts::syncProductAllImages() réutilise
 * le lot et la création n'a jamais lieu — et efface les clés de réconciliation « variante - média » (`media_fp`, marqueur
 * `variants_linked_hash`, compteur `variants_link_attempts`), le renvoi unique `resend_done`, le compteur d'adoption `fp_adopt_attempts`, le compteur de reports `fp_adopt_deferrals`, les listes `fp_absent` et `fp_absent_pending`, le compteur de renvois `resend_attempts`, le marqueur `resend_partial` et la carte d'échecs d'adoption par id `fp_fail` et (2.6.11, review R3) le compteur de reports pour lecture tronquée `partial_read_deferrals` (2.6.11, review R2 : aussi `partial_read_throttled` et `product_absent_deferrals` ; review R2 du balayage : aussi le refus mémorisé `sweep_refusal`, pour que le balayage se rouvre tout de suite) (jamais `variant_media_restore`, conservée).
 *
 * Report dans 2.7.0 (amendement A6) : POINT UNIQUE de remise à zéro de l'UNION des clés. S'y ajoutent les clés de 2.7.0 (correspondance ordonnée
 * `order`, `order_applied`, `order_candidate`, compteur de renvois pour l'ordre `order_resend_attempts`, horodatages de lot en vol
 * `inflight_since` / `partial_read_since`, compteurs de création `creation_attempts`, `creation_attempt_at`, `creation_attempts_total`) : « hash nul
 * mais ordre conservé » est exactement le défaut que le D6 de 2.7.0 a corrigé. Le jeton d'écriture `write_token` est REMPLACÉ par `$writeToken`
 * (retiré si null). `ids` (preuve de provenance : les anciens médias du module sont supprimés une fois les nouveaux créés) et les clés
 * inconnues d'une version future sont conservés.
 *
 * 2.6.15 : `media_own` (preuve qu'un média a été posé par le module) et `media_doubt` survivent à la remise à zéro.
 *
 * @param array       $mediaState JSON décodé de `shopify_media_ids`
 * @param string|null $writeToken Jeton d'écriture de la remise à zéro (type `r…`, ImportProducts::newWriteToken(true)) ; null = clé retirée
 * @param bool        $forceResend Poser `force_resend` (ligne lue par la synchronisation) ; false : lignes de repli et parent, remises à zéro sans le marqueur
 * @return array État remis à neuf
 * @since 2.6.9
 */
function doli2shopResetMediaStateForForcedResend(array $mediaState, $writeToken = null, $forceResend = true)
{
    // JSON ancien « liste plate » (sans clé `ids`) : json_encode d'une liste augmentée de `hash` donnerait un objet {"0":...} ; l'état
    // est de toute façon lu comme vide par ImportProducts::decodeKnownModuleMediaIds(), on ne le touche pas.
    if ($mediaState !== array() && array_keys($mediaState) === range(0, count($mediaState) - 1)) {
        return $mediaState;
    }
    // 2.6.15 : la preuve qu'un média a été posé par le module vit dans `order` / `order_candidate`, effacés ci-dessous : elle est reportée AVANT dans la marque `media_own`.
    // Un identifiant sans cette preuve (état d'avant la 2.6.11, ou photo du marchand inscrite à tort) ne la reçoit pas.
    $bareMediaId = function ($mediaId) {
        return (is_string($mediaId) || is_int($mediaId)) ? substr((string) strrchr('/' . $mediaId, '/'), 1) : '';
    };
    $ownMedia = isset($mediaState['media_own']) && is_array($mediaState['media_own']) ? $mediaState['media_own'] : array();
    foreach (array(isset($mediaState['order']) ? $mediaState['order'] : null, isset($mediaState['order_candidate']['pairs']) ? $mediaState['order_candidate']['pairs'] : null) as $orderedPairs) {
        foreach (is_array($orderedPairs) ? $orderedPairs : array() as $orderedPair) {
            if (is_array($orderedPair) && isset($orderedPair['m'])) {
                $ownMedia[] = $orderedPair['m'];
            }
        }
    }
    $knownMedia = array_filter(array_map($bareMediaId, isset($mediaState['ids']) && is_array($mediaState['ids']) ? $mediaState['ids'] : array()), 'strlen');
    $doubtMedia = isset($mediaState['media_doubt']) && is_array($mediaState['media_doubt']) ? array_map($bareMediaId, $mediaState['media_doubt']) : array();
    $ownMedia = array_values(array_diff(array_unique(array_intersect(array_map($bareMediaId, $ownMedia), $knownMedia)), $doubtMedia));
    unset($mediaState['media_own']);
    if (!empty($ownMedia)) {
        $mediaState['media_own'] = $ownMedia;
    }
    $mediaState['hash'] = null;
    unset($mediaState['force_resend'], $mediaState['fp_budget_deferrals'], $mediaState['media_fp'], $mediaState['variants_linked_hash'], $mediaState['variants_link_attempts'], $mediaState['media_pending_delete'], $mediaState['media_pending_cycles'], $mediaState['resend_done'], $mediaState['fp_adopt_attempts'], $mediaState['fp_adopt_deferrals'], $mediaState['fp_absent'], $mediaState['fp_absent_pending'], $mediaState['resend_attempts'], $mediaState['resend_partial'], $mediaState['fp_fail'], $mediaState['partial_read_deferrals'], $mediaState['partial_read_throttled'], $mediaState['product_absent_deferrals'], $mediaState['sweep_refusal']);
    // Clés de 2.7.0 (ordre, lots en vol, compteurs de création) : remises à zéro avec le hash.
    unset($mediaState['order'], $mediaState['order_applied'], $mediaState['order_candidate'], $mediaState['order_resend_attempts'], $mediaState['inflight_since'], $mediaState['partial_read_since'], $mediaState['creation_attempts'], $mediaState['creation_attempt_at'], $mediaState['creation_attempts_total'], $mediaState['write_token']);
    if (is_string($writeToken) && $writeToken !== '') {
        $mediaState['write_token'] = $writeToken;
        // A13 : « Forcer le renvoi complet » (appelé avec son jeton) est le SEUL renvoi complet voulu : sans ce marqueur, l'adoption par contenu
        // reconnaîtrait les médias présents et rien ne serait renvoyé. Retiré par la création suivante (état neuf).
        if ($forceResend) {
            $mediaState['force_resend'] = true;
        }
    }
    return $mediaState;
}

/**
 * SQL des lignes de `doli2shop_products` dont « Forcer le renvoi complet » remet l'état des médias à neuf : le produit et ses
 * déclinaisons, de l'entité courante, de la boutique COURANTE (un produit mappé sur plusieurs boutiques ne voit pas l'état des autres
 * boutiques effacé). Filtre `fk_store` CONDITIONNEL (invariant §14) : aucun filtre quand la boutique n'est pas connue (chemin historique,
 * `$storeId` = 0) ; boutique par défaut = sa ligne ou la ligne historique `fk_store = 0`, boutique secondaire = sa seule ligne.
 *
 * @param string $tablePrefix Préfixe des tables (MAIN_DB_PREFIX)
 * @param int    $entity      Entité courante
 * @param int    $productId   Produit Dolibarr (parent ou simple)
 * @param int    $storeId     Boutique courante (0 = chemin historique, sans filtre)
 * @param bool   $isDefaultStore La boutique courante est la boutique par défaut
 * @param int[]  $extraProductIds Identifiants Dolibarr de déclinaisons connues de l'appelant, inclus même si `fk_product_parent` n'est pas renseigné (report 2.6.9 dans 2.7.0)
 * @return string
 * @since 2.6.9
 */
function doli2shopBuildForcedResendMediaRowsSql($tablePrefix, $entity, $productId, $storeId, $isDefaultStore, array $extraProductIds = array())
{
    $extraScope = '';
    $extraIds = array();
    foreach ($extraProductIds as $extraProductId) {
        if ((int) $extraProductId > 0) {
            $extraIds[] = (int) $extraProductId;
        }
    }
    if (!empty($extraIds)) {
        $extraScope = " OR fk_product IN (" . implode(',', $extraIds) . ")";
    }
    $storeScope = '';
    if ((int) $storeId > 0) {
        $storeScope = $isDefaultStore
            ? " AND (fk_store = " . (int) $storeId . " OR fk_store = 0)"
            : " AND fk_store = " . (int) $storeId;
    }
    return "SELECT id, fk_product, shopify_media_ids FROM " . $tablePrefix . "doli2shop_products"
        . " WHERE (fk_product = " . (int) $productId . " OR fk_product_parent = " . (int) $productId . $extraScope . ")"
        . " AND entity = " . (int) $entity . " AND shopify_media_ids IS NOT NULL AND shopify_media_ids <> ''"
        . " AND shopifyProductId NOT LIKE 'TEMP\\_LOCK\\_%'"
        . $storeScope;
}

/**
 * Expression régulière (MySQL/MariaDB) d'un entier décimal >= `$min` (sans zéro de tête, comme un entier JSON). Les seuils de l'alerte de santé viennent des
 * constantes de ImportProducts : aucun seuil n'est écrit en dur dans le SQL.
 *
 * @param int $min Borne inférieure (>= 0)
 * @return string Groupe `( ... )` à insérer dans une expression régulière
 * @since 2.7.0
 */
function doli2shopRegexIntegerAtLeast($min)
{
    $digits = (string) max(0, (int) $min);
    $length = strlen($digits);
    $alternatives = array('[0-9]{' . ($length + 1) . ',}');
    for ($position = 0; $position < $length; $position++) {
        $digit = (int) $digits[$position];
        if ($digit < 9) {
            $rest = $length - $position - 1;
            $alternatives[] = substr($digits, 0, $position) . '[' . ($digit + 1) . '-9]' . ($rest > 0 ? '[0-9]{' . $rest . '}' : '');
        }
    }
    $alternatives[] = $digits;
    return '(' . implode('|', $alternatives) . ')';
}

/**
 * SQL des produits dont l'ADOPTION par contenu des images est reportée de façon chronique ou par le budget de téléchargement (décision D3, report 2.6.9 dans
 * 2.7.0) : `fp_adopt_deferrals` > `$maxDeferrals` (reports imputables au produit : média pas READY, panne de transport durable) ou `fp_budget_deferrals`
 * >= `$budgetWarn` (reports consécutifs dus au budget du cycle). Lecture seule, bornée à l'entité et à la boutique (`$fkStoreSql`, sur la colonne
 * `d.fk_store`). Source UNIQUE de l'écran de santé (doli2shopDeferredAdoptionCheck()) : `count` et `refs` sont les requêtes SANS leur mot initial `SELECT `
 * (l'appelant écrit `"SELECT " . $sql['count']`, ce qui garde le SELECT lisible au recensement des écritures) ; le compte et la liste partagent la même jointure
 * `product` et comptent des PRODUITS (`COUNT(DISTINCT d.fk_product)`), pas des lignes d'état. Préfiltre `LIKE` avant chaque `REGEXP`.
 *
 * @param string $tablePrefix  Préfixe des tables (MAIN_DB_PREFIX)
 * @param int    $entity       Entité courante
 * @param string $fkStoreSql   Condition de boutique sur `d.fk_store` (déjà construite par l'appelant) ; '' = aucun filtre (chemin historique, `getStoreId()` = 0) ; parenthésée ici
 * @param int    $maxDeferrals Plafond de reports chroniques (ImportProducts::IMAGE_ADOPTION_MAX_DEFERRALS) : alerte au-delà
 * @param int    $budgetWarn   Seuil de reports budgétaires consécutifs (ImportProducts::IMAGE_ADOPTION_BUDGET_DEFERRALS_WARN) : alerte à partir de
 * @param int    $limit        Nombre maximal de références rendues
 * @return array{count:string,refs:string} Requêtes SQL sans leur `SELECT ` initial (compte de produits, références)
 * @since 2.7.0
 */
function doli2shopBuildDeferredAdoptionSql($tablePrefix, $entity, $fkStoreSql, $maxDeferrals, $budgetWarn, $limit = 20)
{
    $chronicKey = '"fp_adopt_deferrals":';
    $budgetKey = '"fp_budget_deferrals":';
    $from = " FROM " . $tablePrefix . "doli2shop_products d INNER JOIN " . $tablePrefix . "product p ON p.rowid = d.fk_product";
    // Portage 2.6.11 (review R1, Blind M3 ; ADAPTE) : condition de boutique vide (chemin historique, getStoreId() = 0 : aucun filtre) = aucune clause (jamais
    // `AND  AND`, SQL invalide) ; toute condition fournie est PARENTHÉSÉE (un `OR` nu avalerait `d.entity = X` et compterait les lignes d'une autre entité).
    $fkStoreSql = trim((string) $fkStoreSql);
    $storeClause = $fkStoreSql === '' ? '' : " AND (" . $fkStoreSql . ")";
    $where = " WHERE d.entity = " . (int) $entity . $storeClause
        . " AND d.shopifyProductId NOT LIKE 'TEMP\\_LOCK\\_%'"
        . " AND ((d.shopify_media_ids LIKE '%" . $chronicKey . "%' AND d.shopify_media_ids REGEXP '" . $chronicKey . doli2shopRegexIntegerAtLeast((int) $maxDeferrals + 1) . "[,}]')"
        . " OR (d.shopify_media_ids LIKE '%" . $budgetKey . "%' AND d.shopify_media_ids REGEXP '" . $budgetKey . doli2shopRegexIntegerAtLeast((int) $budgetWarn) . "[,}]'))";
    return array(
        'count' => "COUNT(DISTINCT d.fk_product) as total" . $from . $where,
        'refs' => "DISTINCT p.ref as ref" . $from . $where . " ORDER BY p.ref LIMIT " . (int) $limit,
    );
}

/**
 * Ligne d'alerte de l'écran de santé (décision D3) : produits dont l'adoption par contenu des images reste reportée, pour UNE boutique. Rend null s'il n'y
 * en a aucun (ou si la lecture échoue). Les références (20 au plus) et le total viennent des MÊMES requêtes (doli2shopBuildDeferredAdoptionSql()).
 *
 * @param object $db           Base Dolibarr
 * @param object $langs        Traductions
 * @param string $tablePrefix  Préfixe des tables
 * @param int    $entity       Entité courante
 * @param string $fkStoreCond  Condition de boutique sur la colonne NUE `fk_store` (re-préfixée `d.` ici)
 * @param string $storeLabel   Libellé de la boutique
 * @param int    $maxDeferrals Plafond de reports chroniques
 * @param int    $budgetWarn   Seuil de reports budgétaires consécutifs
 * @param int    $limit        Nombre maximal de références
 * @return array{label:string,value:string,status:string,note:string}|null
 * @since 2.7.0
 */
function doli2shopDeferredAdoptionCheck($db, $langs, $tablePrefix, $entity, $fkStoreCond, $storeLabel, $maxDeferrals, $budgetWarn, $limit = 20)
{
    // Portage 2.6.11 (review R1, Blind M3 ; ADAPTE) : préfixage `d.` par mot entier, jamais doublé (`d.fk_store` déjà préfixé reste tel quel).
    $prefixedStoreCond = preg_replace('/(?<![\w.`])fk_store(?!\w)/', 'd.fk_store', (string) $fkStoreCond);
    $deferredSql = doli2shopBuildDeferredAdoptionSql($tablePrefix, $entity, $prefixedStoreCond, $maxDeferrals, $budgetWarn, $limit);
    $sqlDeferredCount = "SELECT " . $deferredSql['count'];
    $resDeferred = $db->query($sqlDeferredCount);
    if (!$resDeferred) {
        return null;
    }
    $objDeferred = $db->fetch_object($resDeferred);
    $deferredTotal = $objDeferred ? (int) $objDeferred->total : 0;
    if ($deferredTotal <= 0) {
        return null;
    }
    $deferredRefs = array();
    $sqlDeferredRefs = "SELECT " . $deferredSql['refs'];
    $resDeferredRefs = $db->query($sqlDeferredRefs);
    if ($resDeferredRefs) {
        while ($objRef = $db->fetch_object($resDeferredRefs)) {
            $deferredRefs[] = (string) $objRef->ref;
        }
    }
    $refsText = implode(', ', $deferredRefs) . ($deferredTotal > count($deferredRefs) ? ' (+' . ($deferredTotal - count($deferredRefs)) . ')' : '');
    return array(
        'label' => $langs->transnoentities('HealthAdoptionDeferredLabel', doli2shopTransParam($storeLabel)),
        'value' => $langs->transnoentities('HealthAdoptionDeferredValue', (int) $deferredTotal, doli2shopTransParam($refsText)),
        'status' => 'warning',
        'note' => $langs->transnoentities('HealthAdoptionDeferredNote'),
    );
}

/**
 * SQL de « Forcer le renvoi complet » pour la boutique COURANTE de l'écran d'administration (rowid et statut « par défaut » extraits de
 * l'objet boutique rendu par doli2shopGetCurrentAdminStore(), null = chemin historique sans filtre de boutique).
 *
 * @param string      $tablePrefix Préfixe des tables (MAIN_DB_PREFIX)
 * @param int         $entity      Entité courante
 * @param int         $productId   Produit Dolibarr
 * @param object|null $store       Boutique courante (rowid, is_default) ou null
 * @param int[]       $extraProductIds Déclinaisons connues de l'appelant (voir doli2shopBuildForcedResendMediaRowsSql())
 * @return string
 * @since 2.6.9
 */
function doli2shopBuildForcedResendMediaRowsSqlForStore($tablePrefix, $entity, $productId, $store, array $extraProductIds = array())
{
    return doli2shopBuildForcedResendMediaRowsSql(
        $tablePrefix,
        (int) $entity,
        (int) $productId,
        ($store && isset($store->rowid)) ? (int) $store->rowid : 0,
        ($store && !empty($store->is_default)),
        $extraProductIds
    );
}

/**
 * Résout et retourne la boutique active pour les pages d'administration Doli2Shop (Story 49-1).
 *
 * Priorité de résolution :
 *  1. GETPOST('store_id', 'int') — paramètre GET explicite
 *  2. $_SESSION['doli2shop_admin_store'] — contexte session persisté
 *  3. StoreService::getDefault() — boutique par défaut de l'entité
 *
 * Dans tous les chemins valides, le rowid résolu est persisté en session.
 * Retourne null uniquement si aucune boutique n'existe (install vierge).
 *
 * @param  DoliDB $db Connexion base de données
 * @return object|null Objet boutique active, ou null si aucune boutique configurée
 * @since  2.3.5
 */
function doli2shopGetCurrentAdminStore($db)
{
    // Cache par requête (review 49-1 H2) : la fonction est appelée plusieurs fois par page
    // (head + barre de contexte + pages). GETPOST/session sont stables sur la requête →
    // on évite de relancer getAll()/getDefault() à chaque appel.
    static $resolved = false;
    static $cachedStore = null;
    if ($resolved) {
        return $cachedStore;
    }

    require_once dirname(__FILE__) . '/../class/storeservice.class.php';

    $storeService = new StoreService($db);
    $allStores = $storeService->getAll();

    // Construire un map rowid → objet pour validation rapide
    $storeMap = array();
    foreach ($allStores as $s) {
        $storeMap[(int) $s->rowid] = $s;
    }

    $result = null;

    // Priorité 1 : GETPOST store_id (paramètre GET explicite, ex. lien « Configurer → »)
    $requestedId = GETPOST('store_id', 'int');
    if ($requestedId > 0 && isset($storeMap[$requestedId])) {
        $_SESSION['doli2shop_admin_store'] = $requestedId;
        $result = $storeMap[$requestedId];
    } else {
        if ($requestedId > 0) {
            // store_id demandé mais hors entité / inexistant → fallback (review 49-1 MEDIUM)
            dol_syslog("doli2shopGetCurrentAdminStore - store_id=" . $requestedId . " invalide ou hors entité, fallback", LOG_WARNING);
        }

        // Priorité 2 : session persistée lors d'une navigation précédente
        $sessionId = isset($_SESSION['doli2shop_admin_store']) ? (int) $_SESSION['doli2shop_admin_store'] : 0;
        if ($sessionId > 0 && isset($storeMap[$sessionId])) {
            $result = $storeMap[$sessionId];
        } else {
            // Priorité 3 : boutique par défaut de l'entité
            $default = $storeService->getDefault();
            if ($default !== null) {
                $_SESSION['doli2shop_admin_store'] = (int) $default->rowid;
                $result = $default;
            }
            // sinon : aucune boutique configurée (install vierge) → $result reste null
        }
    }

    $resolved = true;
    $cachedStore = $result;
    return $result;
}

/**
 * Retourne les clés per-store d'un onglet donné de l'interface d'administration (Story 49-10).
 *
 * Source unique des listes de clés — les badges héritage ET le handler reset_tab_overrides
 * utilisent cette fonction pour éviter toute divergence de listes.
 *
 * @param  string $tab Identifiant d'onglet : 'settings', 'orders' ou 'products'
 * @return array       Liste des noms de clés (casse originale — le handler normalise en strtoupper)
 * @since  2.3.10
 * @version 2.3.10
 */
function doli2shopGetPerStoreKeysByTab(string $tab): array
{
    switch ($tab) {
        case 'settings':
            return [
                'dolibarr_procate',
                'dolibarr_customer_category',
                'typent_with_company',
                'typent_without_company',
                'max_orders_per_sync',
                'products_per_cron_update',
            ];
        case 'orders':
            return [
                'order_prefix',
                'delivery_delay',
                'delivery_delay_type',
                'order_origin',
                'payment_terms',
                'default_delivery_days',
                'default_shipping_method_id',
                'shipping_product_id',
                'tip_product_id',
                'order_bank_account',
                'default_warehouse_id',
                'auto_create_invoice',
                'auto_validate_invoice',
                'auto_create_payment',
                'auto_create_expedition',
                'auto_close_order',
                'buying_price_source',
                'bundle_lines_behavior',
                'sync_non_paid_orders',
                'auto_classify_billed',
                // 2.6.14 (commandes-tag-shopify-exclusion-import) : listés ici pour que « Réinitialiser l'onglet » supprime aussi
                // ces overrides ; les tags d'exclusion ne sont PAS hérités du global (badge dédié, pas doli2shopPerStoreBadge()).
                'order_excluded_tags',
                'order_tags_to_private_note',
            ];
        case 'products':
            return [
                'sync_products_direction',
                'sync_product_prices',
                'sync_price_level',
                'price_priority_ttc',
                'sync_product_descriptions',
                'sync_product_images',
                'sync_product_stocks',
                'sync_product_attributes',
                'sync_product_import_confirmed', // 2.6.3 : marqueur écrit par l'enregistrement de l'onglet
                'sync_products_only_active',
                'sync_product_collections',
                'include_parent_categories',
                'sync_collections_direction',
                'sync_collections_conflict_resolution',
                'collections_sales_channels',
                'vendor',
                'use_virtual_stock',
                'inventory_policy_continue_selling',
            ];
        default:
            return [];
    }
}

/**
 * Construit le tableau des valeurs écrites par l'enregistrement de l'onglet « Produits » de
 * admin/setup.php (extrait de setup.php en 2.6.3 pour être TESTÉ EN EXÉCUTION — un verrou textuel sur
 * le source laissait survivre un marqueur déplacé hors du tableau, conditionné au POST ou mal routé).
 *
 * Comportement strictement celui de l'ancien tableau en ligne, plus UNE clé : le marqueur
 * `sync_product_import_confirmed` = 1 LITTÉRAL (jamais lu du POST). Il est posé uniquement ici, donc
 * uniquement par un enregistrement explicite de l'onglet — jamais par une migration, init() ou une lecture.
 *
 * @param  string $syncDirection Direction de synchro déjà validée par l'appelant ('' = inchangée : clé omise)
 * @return array<string,mixed>   Valeurs à écrire, clés = champs de ConfigurationMigrator
 * @since  2.6.3
 */
function doli2shopBuildProductsTabValues($syncDirection)
{
    // 2.6.3 : `sync_products_conflict_resolution` n'est PLUS écrite par l'onglet (le select est retiré de
    // l'écran) : la remettre ici réécrirait `dolibarr_wins` par-dessus la stratégie enregistrée à chaque
    // Enregistrer, puisque GETPOST() renvoie '' quand le champ n'est pas posté.
    $values = array(
        'sync_products_direction' => $syncDirection,
        'sync_product_prices' => empty(GETPOST('sync_product_prices', 'int')) ? 0 : 1,
        'price_priority_ttc' => empty(GETPOST('price_priority_ttc', 'int')) ? 0 : 1,
        'sync_product_descriptions' => empty(GETPOST('sync_product_descriptions', 'int')) ? 0 : 1,
        'sync_product_images' => empty(GETPOST('sync_product_images', 'int')) ? 0 : 1,
        'sync_product_stocks' => empty(GETPOST('sync_product_stocks', 'int')) ? 0 : 1,
        'sync_product_attributes' => empty(GETPOST('sync_product_attributes', 'int')) ? 0 : 1,
        'sync_products_only_active' => empty(GETPOST('sync_products_only_active', 'int')) ? 0 : 1,
        'sync_product_collections' => empty(GETPOST('sync_product_collections', 'int')) ? 0 : 1,
        'use_virtual_stock' => empty(GETPOST('use_virtual_stock', 'int')) ? 0 : 1,
        'inventory_policy_continue_selling' => empty(GETPOST('inventory_policy_continue_selling', 'int')) ? 0 : 1,
        'vendor' => GETPOST('shopify_vendor', 'alphanohtml'),
        // 2.6.3 : marqueur « réglage confirmé » — littéral 1, jamais conditionné au POST
        'sync_product_import_confirmed' => 1,
    );
    // 2.6.3 : direction inchangée (resolve = 'unchanged', passée vide) → rien n'est écrit pour elle, sinon une
    // boutique secondaire créerait un override qui recopie la valeur héritée.
    if ($syncDirection === '') {
        unset($values['sync_products_direction']);
    }
    // 2.6.15 : un champ désactivé n'est pas posté. L'écrire remplacerait un réglage que le client n'a pas touché : décocher les
    // collections vidait la liste des canaux de vente, lue aussi pour publier les nouveaux produits.
    if ($values['sync_product_collections'] === 1) {
        // Témoins : « 0 » = champs désactivés ou liste non reçue de Shopify, rien n'est écrit ; absent = page ouverte avant la mise à jour
        if (GETPOST('include_parent_categories_present', 'alphanohtml') !== '0') {
            $values['include_parent_categories'] = empty(GETPOST('include_parent_categories', 'int')) ? 0 : 1;
        }
        foreach (array('sync_collections_direction', 'sync_collections_conflict_resolution') as $listField) {
            if ((string) GETPOST($listField, 'aZ09') !== '') {
                $values[$listField] = GETPOST($listField, 'aZ09');
            }
        }
        if (GETPOST('collections_sales_channels_present', 'alphanohtml') !== '0') {
            $salesChannels = GETPOST('collections_sales_channels', 'array');
            $values['collections_sales_channels'] = is_array($salesChannels) ? implode(',', $salesChannels) : '';
        }
    }
    $priceLevelPosted = GETPOST('sync_price_level', 'int');
    $priceLevel = doli2shopPlanPriceLevelWrite($priceLevelPosted);
    if ($priceLevel !== null) {
        $values['sync_price_level'] = $priceLevel;
    }
    return $values;
}

/**
 * Niveau de prix (multiprix) à écrire, ou null = ne rien écrire.
 *
 * Une liste désactivée (case des prix décochée) n'est pas postée, et le champ caché « 0 » du mode prix unique n'est pas un niveau :
 * le niveau enregistré reste.
 *
 * @param  mixed    $posted Niveau posté
 * @return int|null
 * @since  2.6.15
 */
function doli2shopPlanPriceLevelWrite($posted)
{
    return is_scalar($posted) && preg_match('/^[1-9][0-9]*\z/', (string) $posted) ? (int) $posted : null;
}

/**
 * Valeurs des réglages de tags Shopify de l'onglet « Commandes » de admin/setup.php (2.6.14, story
 * commandes-tag-shopify-exclusion-import, AC1 à AC3 et AC24), lues du POST et VALIDÉES avant toute écriture de l'onglet.
 *
 * Rien n'est rendu sans le marqueur `order_excluded_tags_present` (posté par la page à jour seulement) : un formulaire
 * ouvert avant la mise à jour n'a pas ces champs et ne doit ni vider la liste ni décocher la recopie (AC2).
 * Liste refusée (plus de 50 tags, ou un tag de plus de 255 caractères) : `error` = 'too_many' | 'too_long', `values`
 * vide ; l'appelant lève alors l'erreur AVANT toute écriture (AC3).
 *
 * @return array{values: array<string,mixed>, error: string|null}
 * @since  2.6.14
 */
function doli2shopBuildOrderTagsTabValues(): array
{
    $result = array('values' => array(), 'error' => null);
    if (!GETPOST('order_excluded_tags_present', 'int')) {
        return $result;
    }
    // Correctif de review (Blind M1) : lu 'none', jamais 'alphanohtml' (qui retire `"`, `../`, les balises, décode les entités et
    // change `\1` : un tag légitime serait altéré, et la commande qui le porte importée). Le seul nettoyage est
    // doli2shopCleanOrderTag() ; la valeur n'est jamais interprétée (échappée à l'affichage, neutralisée au journal, liée
    // par $db->escape() à l'écriture). CSRF : verifToken() global de admin/setup.php.
    $parsed = doli2shopParseOrderExcludedTags((string) GETPOST('order_excluded_tags', 'none'));
    if ($parsed['error'] !== null) {
        $result['error'] = $parsed['error'];
        return $result;
    }
    $result['values']['order_excluded_tags'] = doli2shopFormatOrderExcludedTags($parsed['tags']);
    $result['values']['order_tags_to_private_note'] = empty(GETPOST('order_tags_to_private_note', 'int')) ? 0 : 1;
    return $result;
}

/**
 * Texte de confirmation du bouton « Réinitialiser l'onglet » d'une boutique secondaire (admin/setup.php). Correctif de review
 * Edge M3 (2.6.14) : sur l'onglet Commandes, une liste de tags d'exclusion NON vide est vidée par la réinitialisation (elle
 * n'est pas héritée du global) : la confirmation le dit, avec le nombre de tags, pour que l'exclusion ne disparaisse pas
 * sans que l'administrateur le sache.
 *
 * @param  object   $langs        Translate
 * @param  string   $tab          Onglet affiché
 * @param  string[] $excludedTags         Tags d'exclusion de la boutique affichée ([] hors onglet Commandes)
 * @param  bool     $excludedTagsReadable Réglages de la boutique lus (false : avertissement sans nombre, 2e passe Edge L3)
 * @return string                         Texte brut (l'appelant l'échappe pour JavaScript)
 * @since  2.6.14
 */
function doli2shopResetTabConfirmText($langs, string $tab, array $excludedTags, bool $excludedTagsReadable = true): string
{
    $text = (string) $langs->trans('ResetTabOverridesConfirm');
    if ($tab === 'orders' && !$excludedTagsReadable) {
        // 2e passe (Edge L3) : réglages illisibles : on ne sait pas si une liste sera vidée : on le dit, sans nombre.
        $text .= "\n\n" . (string) $langs->trans('ResetTabOverridesConfirmExcludedTagsUnreadable');
    } elseif ($tab === 'orders' && !empty($excludedTags)) {
        $text .= "\n\n" . (string) $langs->trans('ResetTabOverridesConfirmExcludedTags', count($excludedTags));
    }
    return $text;
}

/**
 * Écrit les valeurs d'un onglet de admin/setup.php (extrait de la boucle d'écriture de setup.php en 2.6.3,
 * comportement INCHANGÉ, pour être testé en exécution).
 *
 * Clé per-store : boutique par défaut (ou aucune boutique) → constante globale via
 * ConfigurationMigrator ; boutique secondaire → StoreSettings (clé en MAJUSCULES). Clé non per-store →
 * constante globale ; les credentials globaux ne sont JAMAIS réécrits depuis l'onglet d'une secondaire.
 *
 * @param  array  $values           Valeurs à écrire (champ => valeur)
 * @param  array  $perStoreKeysList Clés per-store de l'onglet (doli2shopGetPerStoreKeysByTab)
 * @param  bool   $isDefaultStore   La boutique affichée est la boutique par défaut
 * @param  int    $storeId          Boutique affichée (0 = aucune)
 * @param  object $migrator         ConfigurationMigrator (saveConfigurationValue)
 * @param  object $storeSettings    StoreSettings (set)
 * @param  int    $entity           Entité courante
 * @return bool                     false si au moins une écriture a échoué
 * @since  2.6.3
 */
function doli2shopSaveTabValues(array $values, array $perStoreKeysList, $isDefaultStore, $storeId, $migrator, $storeSettings, $entity)
{
    $success = true;
    $globalCredentialFields = array('shopify_store_hostname', 'shopify_access_token', 'shopify_api_key', 'shopify_api_secret_key');

    foreach ($values as $fieldName => $value) {
        if (in_array($fieldName, $perStoreKeysList, true)) {
            if ($isDefaultStore || $storeId <= 0) {
                // Boutique par défaut ou aucune boutique → écriture dans les constantes globales
                if (!$migrator->saveConfigurationValue($fieldName, $value, $entity)) {
                    $success = false;
                    error_log("Failed to save per-store (default) field: $fieldName");
                }
            } else {
                // Boutique secondaire → StoreSettings (override per-store), clé en MAJUSCULES
                if ($storeSettings->set($storeId, strtoupper($fieldName), $value) < 0) {
                    $success = false;
                    error_log("Failed to save per-store override field: $fieldName");
                }
            }
        } else {
            // Review 49-9 MEDIUM-3 : depuis une boutique SECONDAIRE, ne JAMAIS réécrire les credentials globaux
            if (!$isDefaultStore && $storeId > 0 && in_array($fieldName, $globalCredentialFields, true)) {
                continue;
            }
            if (!$migrator->saveConfigurationValue($fieldName, $value, $entity)) {
                $success = false;
                error_log("Failed to save global field: $fieldName");
            }
        }
    }

    return $success;
}

/**
 * Le réglage d'import des produits de la boutique est-il « confirmé depuis 2.6.3 » ?
 *
 * Source UNIQUE de la décision, partagée par l'import (ShopifyProductImporter::getSyncOptions()) et par
 * l'écran (case « descriptions »). Marqueur SYNC_PRODUCT_IMPORT_CONFIRMED posé uniquement par
 * l'enregistrement de l'onglet Produits.
 *  - boutique par défaut (y compris storeId > 0 en mono-boutique) ou storeId <= 0 : marqueur GLOBAL ;
 *  - boutique secondaire : SON PROPRE marqueur (override StoreSettings), SANS repli sur le global — une
 *    secondaire qui n'a pas enregistré son onglet depuis 2.6.3 garde le comportement d'import historique.
 *    Conséquence : « Réinitialiser les personnalisations » (supprime l'override) la remet à l'état historique.
 *
 * @param  object|null $storeSettings  StoreSettings ; peut être null quand $storeId <= 0 ou boutique par défaut
 * @param  int         $storeId        Boutique (0 = chemin historique)
 * @param  bool        $isDefaultStore La boutique est la boutique par défaut
 * @return bool
 * @since  2.6.3
 */
function doli2shopIsProductImportConfirmed($storeSettings, $storeId, $isDefaultStore)
{
    $storeId = (int) $storeId;
    if ($storeId <= 0 || $isDefaultStore) {
        return getDolGlobalInt('DOLI2SHOP_SYNC_PRODUCT_IMPORT_CONFIRMED', 0) === 1;
    }
    return $storeSettings->hasOverride($storeId, 'SYNC_PRODUCT_IMPORT_CONFIRMED')
        && $storeSettings->getInt($storeId, 'SYNC_PRODUCT_IMPORT_CONFIRMED', 0) === 1;
}

/**
 * Un réglage d'entrepôt (ligne boutique ou constante) est-il un réglage UTILISABLE (entier strictement positif) ?
 *
 * Prédicat UNIQUE de la règle « une ligne boutique <= 0 (0, -1, vide, non numérique) = pas de réglage propre,
 * repli sur le global » (décision du mainteneur 09/11/2026), partagé par doli2shopResolveStockWarehouse()
 * (webhook d'inventaire, import produits) et par la surcouche des commandes (ShopifyApi::loadConfiguration()) :
 * ne jamais recréer cette règle ailleurs. `-1` est la valeur de l'option vide de la liste d'entrepôts.
 * STRICT (review 10/11) : un entier PHP > 0 ou une chaîne de chiffres seuls ; `'9abc'`, `'1e3'`, `'5.9'`, `' 5'`,
 * `5.9` (flottant), tableaux, objets et null sont refusés (un cast `(int)` les aurait acceptés).
 *
 * @param  mixed $rawValue Valeur BRUTE (chaîne de la table store_settings, entier, null) : ne jamais la caster avant
 * @return bool            true si c'est un entier strictement positif
 * @since  2.6.3
 */
function doli2shopWarehouseSettingIsUsable($rawValue)
{
    if (is_int($rawValue)) {
        return $rawValue > 0;
    }
    return is_string($rawValue) && ctype_digit($rawValue) && (int) $rawValue > 0;
}

/**
 * Normalise un identifiant FACULTATIF (service d'expédition, service de pourboire, compte bancaire) : 0 = « aucun ».
 *
 * L'option vide des sélecteurs Dolibarr (`select_produits`, `select_comptes`) poste `-1` ; `GETPOST(…, 'int') ?: 0`
 * garde la chaîne `'-1'` (vraie). UNE fonction, appliquée à l'ÉCRITURE (setup.php, assistant) ET à la LECTURE
 * (ShopifyOrderManager, ShopifyRefundService) : toute valeur <= 0, vide, non numérique, tableau ou objet rend 0
 * (story config-champ-obligatoire-non-nomme-et-service-expedition, part 2.6.3). Ne s'applique PAS à l'entrepôt
 * par défaut : il a son prédicat strict `doli2shopWarehouseSettingIsUsable()` (règle « <= 0 = repli sur le global »,
 * qui n'est pas « aucun »).
 *
 * @param  mixed $raw Valeur brute (chaîne GETPOST, constante, ligne store_settings, entier, null)
 * @return int        Entier >= 0 (0 = aucun)
 * @since  2.6.3
 */
function doli2shopNormalizeOptionalId($raw)
{
    if (is_array($raw) || is_object($raw)) {
        return 0;
    }
    return max(0, (int) $raw);
}

/**
 * Entrepôt où poser les entrées/corrections de stock venues de Shopify.
 *
 * Source UNIQUE de la résolution de l'entrepôt de stock Shopify, partagée par le webhook d'inventaire et
 * l'import produits. Ordre :
 *  1. module Stock inactif                         : statut `stock_module_off` ;
 *  2. valeur : $storeId > 0 -> ligne boutique si elle est utilisable (la ligne ABSENTE se replie nativement sur
 *     le global dans StoreSettings::get()) ; sinon (ligne 0 / -1 / vide / non numérique = pas de réglage propre)
 *     repli EXPLICITE sur la constante globale ; $storeId <= 0 -> constante globale seule, aucune requête
 *     StoreSettings ; valeur finale inutilisable : statut `not_configured` ;
 *  3. l'entrepôt doit exister dans llx_entrepot dans les entités de getEntity('stock') (règle standard du cœur :
 *     entité courante, plus les entités partageant leurs entrepôts sous Multicompany) : sinon `not_in_entity`
 *     (un réglage > 0 invalide ne se replie PAS : mauvaise configuration à rendre visible, pas absence de
 *     réglage) ; requête en erreur : `sql_error`.
 * Entité visée ($entity) différente de $conf->entity (cron Multicompany) : constante globale lue dans llx_const POUR CETTE
 * entité (jamais celle de $conf), repli de StoreSettings seulement sur une ligne boutique réelle, entrepôt borné à `entity = $entity`
 * (entrepôts partagés entre entités : non pris en charge dans ce cas) ; `isModEnabled('stock')` reste évalué sur l'entité courante.
 * Aucun repli sur MAIN_DEFAULT_WAREHOUSE, sur l'entrepôt d'une commande ni sur la config des commandes.
 * Lecture seule, aucun journal (l'appelant journalise selon le statut).
 *
 * @param  DoliDB        $db            Base
 * @param  object|null   $storeSettings StoreSettings ; peut être null (instancié ici si $storeId > 0)
 * @param  int           $storeId       Boutique (<= 0 = chemin historique, constante globale seule)
 * @param  int           $entity        Entité de l'appelant (repli si getEntity() rend une liste inattendue)
 * @return array                        array('id' => int, 'status' => 'ok'|'stock_module_off'|'not_configured'|'not_in_entity'|'sql_error'), id = 0 sauf `ok`
 * @since  2.6.3
 */
function doli2shopResolveStockWarehouse($db, $storeSettings, $storeId, $entity)
{
    $storeId = (int) $storeId;
    $entity = (int) $entity;

    if (!isModEnabled('stock')) {
        return array('id' => 0, 'status' => 'stock_module_off');
    }

    // Entité VISÉE différente de l'entité COURANTE (cron d'import Multicompany : une boucle sur les entités) : getDolGlobal*()
    // et le repli natif de StoreSettings lisent les constantes de $conf->entity, jamais celles de $entity. Dans ce cas la
    // constante globale est lue par SELECT exact sur llx_const (name ET entity), le repli de StoreSettings n'est utilisé que
    // si une ligne boutique existe réellement, et l'entrepôt est borné à CETTE entité.
    global $conf;
    $currentEntity = (isset($conf) && is_object($conf) && isset($conf->entity)) ? (int) $conf->entity : $entity;
    $crossEntity = ($entity > 0 && $entity !== $currentEntity);

    $rawWarehouse = '';
    if ($storeId > 0) {
        if ($storeSettings === null) {
            require_once dirname(__FILE__) . '/../class/storesettings.class.php';
            $storeSettings = new StoreSettings($db, $entity);
        }
        if (!$crossEntity || $storeSettings->hasOverride($storeId, 'DEFAULT_WAREHOUSE_ID')) {
            $rawWarehouse = $storeSettings->get($storeId, 'DEFAULT_WAREHOUSE_ID', 0);
        }
        if (!doli2shopWarehouseSettingIsUsable($rawWarehouse)) {
            $rawWarehouse = '';
        }
    }
    if (!doli2shopWarehouseSettingIsUsable($rawWarehouse)) {
        if ($crossEntity) {
            $constSql = 'SELECT value FROM ' . MAIN_DB_PREFIX . "const WHERE name = 'DOLI2SHOP_DEFAULT_WAREHOUSE_ID' AND entity = " . ((int) $entity);
            $constResql = $db->query($constSql);
            if (!$constResql) {
                return array('id' => 0, 'status' => 'sql_error');
            }
            $constRow = $db->fetch_object($constResql);
            $db->free($constResql);
            $rawWarehouse = ($constRow && isset($constRow->value)) ? (string) $constRow->value : '';
        } else {
            $rawWarehouse = getDolGlobalString('DOLI2SHOP_DEFAULT_WAREHOUSE_ID', '');
        }
    }
    if (!doli2shopWarehouseSettingIsUsable($rawWarehouse)) {
        return array('id' => 0, 'status' => 'not_configured');
    }
    $warehouseId = (int) $rawWarehouse;

    $allowedEntities = $crossEntity ? (string) $entity : (string) getEntity('stock');
    if (!preg_match('/^[0-9]+(,[0-9]+)*$/', $allowedEntities)) {
        $allowedEntities = (string) $entity;
    }
    $sql = 'SELECT rowid FROM ' . MAIN_DB_PREFIX . 'entrepot';
    $sql .= ' WHERE rowid = ' . ((int) $warehouseId);
    $sql .= ' AND entity IN (' . $allowedEntities . ')';
    $resql = $db->query($sql);
    if (!$resql) {
        return array('id' => 0, 'status' => 'sql_error');
    }
    $row = $db->fetch_object($resql);
    $db->free($resql);
    if (!$row) {
        return array('id' => 0, 'status' => 'not_in_entity');
    }

    return array('id' => $warehouseId, 'status' => 'ok');
}

/**
 * État affiché de la case « descriptions » de l'onglet Produits (admin/setup.php).
 *
 * Décision mainteneur 19/10/2026 : tant que le réglage n'est pas confirmé pour la portée affichée, la case
 * est COCHÉE (reflet de l'import réel : descriptions importées par défaut) ; une fois confirmé, elle reflète
 * la valeur enregistrée (défaut 1, comme l'import). La case « attributs » n'est pas concernée (son défaut
 * affiché 0 correspond déjà à l'import historique).
 *
 * @param  object $storeSettings  StoreSettings
 * @param  int    $storeId        Boutique affichée
 * @param  bool   $isDefaultStore Boutique par défaut
 * @return int                    1 = cochée, 0 = décochée
 * @since  2.6.3
 */
function doli2shopProductDescriptionsCheckboxState($storeSettings, $storeId, $isDefaultStore)
{
    if (!doli2shopIsProductImportConfirmed($storeSettings, $storeId, $isDefaultStore)) {
        return 1;
    }
    return (int) $storeSettings->getInt((int) $storeId, 'SYNC_PRODUCT_DESCRIPTIONS', 1);
}

/**
 * Liste des paramètres de query string retirés de l'URL au moment où le sélecteur de boutique
 * (doli2shopRenderAdminTopBar()) fixe `store_id`.
 *
 * Deux familles, toutes deux devenues caduques dès que la boutique active change :
 * - **action ponctuelle déjà exécutée** (AC3 du hotfix 2.5.2-webhooks-formulaire-imbrique) :
 *   `action`, `token`, `save` — décrivent une action passée, pas un état de vue ;
 * - **contexte de boutique / position de liste**, trouvé en code review 3-couches du même
 *   hotfix (HIGH — régression fonctionnelle) :
 *   - `filter_shop_domain` / `filter_shop_domain_submitted` (`admin/webhook_events.php:76-79`)
 *     et `filter_store` (`admin/action_log.php:71-77`) : ces deux écrans n'auto-sélectionnent
 *     la boutique active QUE si le paramètre est absent. Sans purge, le badge de la barre
 *     change de boutique mais la LISTE reste filtrée sur l'ancienne, silencieusement — c'est
 *     précisément le mécanisme qui vient d'être cassé par la préservation intégrale de la query
 *     string (AC3) : l'ancien `<form method="get">` remplaçait toute la query string par ses
 *     seuls champs et purgeait ces paramètres à chaque changement de boutique.
 *   - `page` (`admin/webhook_events.php`, `admin/action_log.php`) / `events_page`
 *     (`admin/webhooks.php`) : un offset de pagination devenu hors bornes sur la nouvelle
 *     boutique affiche une table vide (pas d'erreur SQL, juste une liste qui semble vide).
 *   - `wizard_store_id` (`admin/setup_wizard.php:124-126`) : **le cas le plus grave des trois**,
 *     et celui que le balayage initial de la review avait manqué. Ce paramètre ne se contente pas
 *     de survivre : il **prime explicitement** sur la barre de contexte (« wizard_store_id
 *     explicite (GET ou POST) prend la priorité sur la session »), et `:138-140` **réécrit**
 *     `$currentAdminStore` **ET** `$_SESSION['doli2shop_admin_store']` sur la boutique qu'il
 *     désigne. Sans purge, changer de boutique via le sélecteur sur cet écran serait donc non
 *     seulement **sans effet**, mais repositionnerait en plus la session sur l'ancienne boutique.
 *     Or c'est l'écran où se saisissent les identifiants de connexion Shopify : configurer la
 *     mauvaise boutique n'y est pas un désagrément d'affichage.
 *
 * Les filtres qui NE dépendent PAS de la boutique (topic, statut, dates, `tab`, `step`...) ne
 * figurent PAS ici : les conserver est le progrès qu'apporte ce hotfix par rapport à l'ancien
 * `<form>` (qui purgeait tout), il ne faut pas le sacrifier.
 *
 * Cette liste alimente À LA FOIS le JS généré par doli2shopRenderAdminTopBar() (onchange du
 * sélecteur) ET test/unit/StoreSwitchDroppedParamsTest.php, qui vérifie le CONTRAT (quels
 * paramètres disparaissent, lesquels survivent) — PHP pur, testable sans navigateur.
 * ⚠️ Ce qui reste non couvert par ce dépôt (aucun runner JS) : l'exécution réelle de
 * `URLSearchParams` dans un navigateur. Le contrat PHP est vérifié ; son exécution côté client
 * ne l'est pas.
 *
 * @return array<int, string>
 * @since 2.5.2
 */
function doli2shopStoreSwitchDroppedParams()
{
    return array(
        // Action ponctuelle déjà exécutée — AC3
        'action',
        'token',
        'save',
        // Contexte boutique caduc — auto-sélection basée sur l'absence du paramètre
        'filter_shop_domain',
        'filter_shop_domain_submitted',
        'filter_store',
        // Position de liste caduque après changement de boutique
        'page',
        'events_page',
        // Contexte boutique PRIORITAIRE sur la barre (réécrit $currentAdminStore ET la session)
        'wizard_store_id',
    );
}

/**
 * Affiche (print) la barre de contexte boutique pour les pages d'administration (Story 49-10).
 *
 * Design amélioré : fond #f0fafa, bordure gauche teal, flexbox. Mono-boutique = display:none.
 * Utilise doli2shopGetCurrentAdminStore() en interne (cache statique — aucun SQL supplémentaire).
 *
 * Convention : PRINT directement (ne pas retourner) pour garantir un usage unique par page.
 * Ne rien faire si aucune boutique n'existe (install vierge).
 *
 * @param  DoliDB $db Connexion base de données
 * @return void
 * @since  2.3.10
 * @version     2.6.15
 */
function doli2shopRenderAdminTopBar($db)
{
    global $langs;

    $currentStore = doli2shopGetCurrentAdminStore($db);

    // Aucune boutique configurée : barre inutile
    if ($currentStore === null) {
        return;
    }

    require_once dirname(__FILE__) . '/../class/storeservice.class.php';
    $storeService = new StoreService($db);
    $storeCount = $storeService->countStores();

    $langs->load("doli2shop@doli2shop");

    // Mono-boutique : barre rendue mais masquée CSS
    $displayStyle = ($storeCount <= 1) ? 'display:none;' : '';

    // Toutes les boutiques pour le sélecteur admin
    $allStores = $storeService->getAll(false);

    // Badge selon type de boutique
    if (!empty($currentStore->is_default)) {
        $badgeHtml = ' <span style="background:#e0f7f6;color:#026B6A;border:1px solid #b2ebeb;border-radius:3px;padding:1px 7px;font-size:0.8em;font-weight:600;">'
            . dol_escape_htmltag($langs->trans('StoreContextBarDefault'))
            . '</span>';
    } else {
        $badgeHtml = ' <span style="background:#f0f0f0;color:#666;border:1px solid #ddd;border-radius:3px;padding:1px 7px;font-size:0.8em;">'
            . dol_escape_htmltag($langs->trans('StoreContextBarSecondary'))
            . '</span>';
    }

    // Domaine affiché uniquement si différent du label (évite duplication)
    $domainHtml = '';
    if (trim((string)$currentStore->label) !== trim((string)$currentStore->shop_domain)) {
        $domainHtml = ' <span class="opacitymedium" style="font-size:0.9em;">'
            . dol_escape_htmltag($currentStore->shop_domain)
            . '</span>';
    }

    // Sélecteur de boutiques — navigation directe par onchange, SANS <form> (Hotfix 2.5.2).
    //
    // Avant : un <form method="get"> entourait ce <select>. Sur les 8 appelants qui invoquent
    // doli2shopRenderAdminTopBar() hors de tout formulaire, c'était sans conséquence. Mais sur
    // admin/webhooks.php, l'appel a lieu À L'INTÉRIEUR du <form method="POST" action="...
    // ?action=update"> qui enregistre les topics (:428-642) : face à un <form> imbriqué, le
    // parseur HTML5 ignore la balise OUVRANTE (form element pointer déjà positionné) mais honore
    // la FERMANTE — le </form> de la barre boutique fermait donc le formulaire d'enregistrement,
    // laissant la table des topics et le bouton "Enregistrer" hors de tout formulaire (submit sans
    // form owner = inerte, POST jamais envoyé). Retirer le <form> interne supprime la CLASSE du
    // défaut pour les 9 appelants, présents et futurs — même motif que le sélecteur déjà en place
    // sur admin/setup_wizard.php:1390/:1439 (navigation par onchange, sans <form>).
    //
    // La query string de la VUE courante (tab, filter_status, filter_topic, step, subtab, selon
    // l'écran) est préservée nativement côté client via URLSearchParams sur
    // window.location.search : on ne reconstruit rien en PHP (PHP_SELF ne porte de toute façon
    // jamais la query string). Les paramètres retirés avant de fixer store_id — action ponctuelle
    // déjà exécutée ET contexte de boutique/position de liste devenu caduc — viennent d'une seule
    // source de vérité, doli2shopStoreSwitchDroppedParams(), testée en PHP (voir son docblock :
    // sans cette purge, deux écrans désynchronisent silencieusement le badge affiché et les
    // données filtrées — HIGH trouvé en code review du hotfix 2.5.2). .set() évite nativement
    // toute duplication de store_id.
    //
    // PHP_SELF reste réinjecté dans ce JS inline (pour l'URL de destination) : échappement JS
    // D'ABORD (apostrophes), HTML ensuite. dol_escape_htmltag() seul ne suffit pas — il s'appuie
    // sur htmlentities(ENT_COMPAT), qui n'encode PAS l'apostrophe, et le navigateur décode
    // l'attribut HTML AVANT de compiler son contenu comme JavaScript. Même motif que
    // admin/webhooks.php:693 et :701 pour cette raison précise.
    $currentPageJsSafe = dol_escape_htmltag(dol_escape_js($_SERVER['PHP_SELF'], 1));
    $storeSelectOnchange = 'var params=new URLSearchParams(window.location.search);';
    foreach (doli2shopStoreSwitchDroppedParams() as $droppedParam) {
        $storeSelectOnchange .= 'params.delete(\'' . $droppedParam . '\');';
    }
    $storeSelectOnchange .= 'params.set(\'store_id\',this.value);'
        . 'window.location.href=\'' . $currentPageJsSafe . '?\'+params.toString();';

    $selectHtml  = '<select name="store_id" onchange="' . $storeSelectOnchange . '" style="border:2px solid #029e9c;border-radius:5px;padding:7px 12px;background:#fff;cursor:pointer;font-size:1.05em;font-weight:600;color:#075e5d;min-width:220px;">';
    foreach ($allStores as $store) {
        $selected = ((int) $store->rowid === (int) $currentStore->rowid) ? ' selected' : '';
        $storeLabel = dol_escape_htmltag($store->label);
        if (empty($store->active)) {
            $storeLabel .= ' (' . dol_escape_htmltag($langs->trans('Inactive')) . ')';
        }
        $selectHtml .= '<option value="' . (int) $store->rowid . '"' . $selected . '>' . $storeLabel . '</option>';
    }
    $selectHtml .= '</select>';

    // Lien Gérer les boutiques
    $storesUrl = htmlspecialchars(dol_buildpath('/doli2shop/admin/stores.php', 1), ENT_QUOTES, 'UTF-8');

    print '<div class="doli2shop-store-context-bar" style="'
        . 'background:#f0fafa;'
        . 'border-left:4px solid #029e9c;'
        . 'border-bottom:1px solid #c8e8e8;'
        . 'padding:10px 16px;'
        . 'margin-bottom:12px;'
        . 'font-size:1.05em;'
        . 'display:flex;'
        . 'align-items:center;'
        . 'gap:10px;'
        . 'flex-wrap:wrap;'
        . $displayStyle
        . '">';
    print '&#x1F3EC; ';
    print '<span class="opacitymedium">' . dol_escape_htmltag($langs->trans('StoreContextActive')) . '</span>';
    print ' <strong>' . dol_escape_htmltag($currentStore->label) . '</strong>';
    print $domainHtml;
    print $badgeHtml;
    print $selectHtml;
    print ' <a href="' . $storesUrl . '">' . dol_escape_htmltag($langs->trans('ManageStores')) . '</a>';
    print '</div>';
}

/**
 * @deprecated 2.3.10 — Utiliser doli2shopRenderAdminTopBar($db) à la place.
 *
 * Alias déprécié de la barre de contexte boutique. Conservé pour éviter les crashes sur les pages
 * non encore migrées. Appelle doli2shopRenderAdminTopBar() si $db est disponible, sinon no-op.
 *
 * @param  DoliDB      $db           Connexion base de données
 * @param  object|null $currentStore Ignoré (la nouvelle fonction résout en interne)
 * @return string                    Chaîne vide (la nouvelle fonction print directement)
 * @since  2.3.5
 * @version 2.3.10
 */
function doli2shopAdminStoreContextBar($db, $currentStore)
{
    doli2shopRenderAdminTopBar($db);
    return '';
}

/**
 * Statut santé HealthChecker, mis en cache statique pour la durée de la requête (Story 37.2).
 *
 * Non bloquant : toute erreur (DB lente/inaccessible) retourne array() sans propager
 * d'exception — la navigation admin ne doit jamais casser à cause de ce check.
 *
 * @param  DoliDB $db
 * @return array  Statut santé (clés status/errors_24h/...) ou array() en cas d'échec
 * @since  2.3.0
 */
function doli2shopGetCachedHealthStatus($db)
{
    static $cached = null;
    if ($cached === null) {
        try {
            require_once dirname(__FILE__) . '/../class/healthchecker.class.php';
            $hc = new HealthChecker($db);
            $cached = $hc->getHealthStatus();
        } catch (\Throwable $e) {
            $cached = array();
        }
    }
    return $cached;
}

function doli2shopAdminPrepareHead()
{
    global $langs, $conf, $db;

    $langs->load("doli2shop@doli2shop");

    // Inclure ConfigurationMigrator pour la migration (v2.0.27)
    dol_include_once('/doli2shop/class/configurationMigrator.class.php');

    // Résoudre la boutique active et construire le suffixe store_id pour les onglets
    // par-boutique (Story 49-1). Si aucune boutique (install vierge), $storeParam = '' :
    // les URLs restent valides (comportement gracieux).
    $currentStore = doli2shopGetCurrentAdminStore($db);
    $currentStoreId = ($currentStore !== null && (int) $currentStore->rowid > 0)
        ? (int) $currentStore->rowid
        : 0;
    $storeParam = ($currentStoreId > 0) ? '&store_id=' . $currentStoreId : '';

    $h = 0;
    $head = array();

    // ── GROUPE COMMUN — toujours visibles, SANS store_id ──────────────────────

    // Wizard Tab — toujours visible, premier onglet (Story 6.1)
    $head[$h][0] = dol_buildpath("/doli2shop/admin/setup_wizard.php", 1);
    $head[$h][1] = $langs->trans("WizardTab");
    $head[$h][2] = 'wizard';
    $h++;

    // Stores Tab — point d'entrée multi-boutiques, placé JUSTE APRÈS le wizard (Story 48-1).
    // Toujours visible, sans store_id (la gestion des boutiques est globale).
    $head[$h][0] = dol_buildpath("/doli2shop/admin/stores.php", 1);
    $head[$h][1] = $langs->trans("StoresTab");
    $head[$h][2] = 'stores';
    $h++;

    // Général Tab — réglages communs (Clé API Dolibarr + URL hôte), sans store_id (Story 49-2)
    $head[$h][0] = dol_buildpath("/doli2shop/admin/general.php", 1);
    $head[$h][1] = $langs->trans("GeneralTab");
    $head[$h][2] = 'general';
    $h++;

    // ── GROUPE PAR-BOUTIQUE — conditionnels $configComplete + portent $storeParam ──

    // Paramètres — premier onglet par-boutique (toujours tenté, même avant $configComplete)
    $head[$h][0] = dol_buildpath("/doli2shop/admin/setup.php", 1) . '?tab=settings' . $storeParam;
    $head[$h][1] = $langs->trans("Settings");
    $head[$h][2] = 'settings';
    $h++;

    // Vérifier si les paramètres de base sont configurés pour l'entité courante (v2.0.27)
    $migrator = new ConfigurationMigrator($db);
    $configArray = $migrator->getConfiguration($conf->entity);

    $configComplete = !empty($configArray) &&
                     !empty($configArray['shopify_store_hostname']) &&
                     !empty($configArray['shopify_access_token']) &&
                     !empty($configArray['shopify_api_key']) &&
                     !empty($configArray['shopify_api_secret_key']) &&
                     !empty($configArray['shopify_location_id']);

    // N'afficher les onglets supplémentaires que si la configuration est complète
    if ($configComplete) {
        // Configuration des commandes
        $head[$h][0] = dol_buildpath("/doli2shop/admin/setup.php", 1) . '?tab=orders' . $storeParam;
        $head[$h][1] = $langs->trans("OrderConfiguration");
        $head[$h][2] = 'orders';
        $h++;

        // Story 22.4: Shipping and Payment tabs removed — content merged into Orders tab

        // Directions de synchronisation (produits/commandes/paiements/expéditions/stocks) — écran
        // existant mais jusqu'ici atteignable par aucun lien (story
        // ecran-directions-de-synchronisation-mort-et-casse, AC2). Placé juste après
        // "Configuration des commandes" : porte notamment le sens du stock, dont le défaut
        // ('both') laisse Shopify écrire dans Dolibarr tant que personne ne l'a réglé ici.
        $head[$h][0] = dol_buildpath("/doli2shop/admin/syncoptions.php", 1) . ($storeParam ? '?' . ltrim($storeParam, '&') : '');
        $head[$h][1] = $langs->trans("SyncOptionsTab");
        $head[$h][2] = 'syncoptions';
        $h++;

        // Synchronisation des produits
        $head[$h][0] = dol_buildpath("/doli2shop/admin/setup.php", 1) . '?tab=products' . $storeParam;
        $head[$h][1] = $langs->trans("ProductSynchronization");
        $head[$h][2] = 'products';
        $h++;

        // Synchronisation manuelle produits bidirectionnelle
        $head[$h][0] = dol_buildpath("/doli2shop/admin/sync_products.php", 1) . ($storeParam ? '?' . ltrim($storeParam, '&') : '');
        $head[$h][1] = $langs->trans("ManualSync");
        $head[$h][2] = 'sync';
        $h++;

        // Mapping collections Shopify ↔ catégories Dolibarr — écran existant, jusqu'ici
        // atteignable par aucun lien (story dix-ecrans-atteignables-par-aucun-lien, AC1/AC3).
        // Placé avec les écrans produits : les collections sont le pendant Shopify des catégories
        // produit Dolibarr.
        $head[$h][0] = dol_buildpath("/doli2shop/admin/collections_mapping.php", 1) . ($storeParam ? '?' . ltrim($storeParam, '&') : '');
        $head[$h][1] = $langs->trans("CollectionsMappingManagement");
        $head[$h][2] = 'collectionsmapping';
        $h++;

        // Webhooks Tab (v2.1.8)
        $head[$h][0] = dol_buildpath("/doli2shop/admin/webhooks.php", 1) . ($storeParam ? '?' . ltrim($storeParam, '&') : '');
        $head[$h][1] = $langs->trans("Webhooks");
        $head[$h][2] = 'webhooks';
        $h++;

        // Événements webhooks (v2.2.0 - Story 3.3)
        $head[$h][0] = dol_buildpath("/doli2shop/admin/webhook_events.php", 1) . ($storeParam ? '?' . ltrim($storeParam, '&') : '');
        $head[$h][1] = $langs->trans("WebhookEventsTab");
        $head[$h][2] = 'events';
        $h++;

        // Journal d'actions (v2.3.0 - Story 38.3)
        $head[$h][0] = dol_buildpath("/doli2shop/admin/action_log.php", 1) . ($storeParam ? '?' . ltrim($storeParam, '&') : '');
        $head[$h][1] = $langs->trans("ActionLogTab");
        $head[$h][2] = 'actionlog';
        $h++;

        // Recorrection des remises importées (Hotfix 2.4.5, AC4)
        $head[$h][0] = dol_buildpath("/doli2shop/admin/discount_repair.php", 1) . ($storeParam ? '?' . ltrim($storeParam, '&') : '');
        $head[$h][1] = $langs->trans("DiscountRepairTab");
        $head[$h][2] = 'discountrepair';
        $h++;

        // Audit des commandes importées en prix hors taxes avant e825f456 (story
        // reprise-des-commandes-importees-en-prix-hors-taxes) — outil d'AUDIT, jamais de
        // correction (Validate du 12/09/2026). Placé juste après l'onglet de recorrection des
        // remises : même famille fonctionnelle (passif d'import à traiter/signaler).
        $head[$h][0] = dol_buildpath("/doli2shop/admin/underprice_audit.php", 1) . ($storeParam ? '?' . ltrim($storeParam, '&') : '');
        $head[$h][1] = $langs->trans("UnderpriceAuditTab");
        $head[$h][2] = 'underpriceaudit';
        $h++;

        // Nettoyage des photos produit dupliquées par l'import (story
        // import-images-duplique-les-photos-a-chaque-synchronisation, AC5). Sans cette entrée,
        // l'écran existe mais n'est atteignable par aucun lien : le dépôt connaît déjà cette
        // classe de défaut (sections de diagnostic vivantes sur une page, mortes sur l'autre).
        $head[$h][0] = dol_buildpath("/doli2shop/admin/image_duplicates_cleanup.php", 1) . ($storeParam ? '?' . ltrim($storeParam, '&') : '');
        $head[$h][1] = $langs->trans("ImageDuplicatesCleanupTab");
        $head[$h][2] = 'imageduplicatescleanup';
        $h++;

        // Traitement des produits hors vente déjà poussés (Story 58-5, AC4)
        $head[$h][0] = dol_buildpath("/doli2shop/admin/offsale_products.php", 1) . ($storeParam ? '?' . ltrim($storeParam, '&') : '');
        $head[$h][1] = $langs->trans("OffSaleProductsTab");
        $head[$h][2] = 'offsaleproducts';
        $h++;

        // Outils de maintenance (diagnostic mapping) — écran existant, jusqu'ici atteignable par
        // aucun lien (story dix-ecrans-atteignables-par-aucun-lien, AC1/AC4). La section "Outils
        // de récupération" morte (boutons sans JavaScript) a été retirée du fichier avant ce
        // rebranchement — inutile de brancher un onglet vers des boutons qui ne font rien.
        $head[$h][0] = dol_buildpath("/doli2shop/admin/maintenance.php", 1) . ($storeParam ? '?' . ltrim($storeParam, '&') : '');
        $head[$h][1] = $langs->trans("MaintenanceTools");
        $head[$h][2] = 'maintenance';
        $h++;
    }

    // Licence — toujours visible (v2.1.7 - Dual-Channel Billing), HORS $configComplete.
    // CORRECTION VALIDATE (49-1) : porte $storeParam mais reste hors du bloc conditionnel.
    $head[$h][0] = dol_buildpath("/doli2shop/admin/shopify_license.php", 1) . ($storeParam ? '?' . ltrim($storeParam, '&') : '');
    $head[$h][1] = $langs->trans("LicenseTab");
    $head[$h][2] = 'license';
    $h++;

    // ── GROUPE COMMUN (suite) — toujours visibles, SANS store_id ──────────────

    // Tickets de support — écran existant, fonctionnel (crée/suit des tickets via l'API du site),
    // jusqu'ici atteignable par aucun lien (story dix-ecrans-atteignables-par-aucun-lien, AC3).
    // Toujours visible, hors $configComplete : utile même sur une install pas encore configurée.
    $head[$h][0] = dol_buildpath("/doli2shop/admin/support_tickets.php", 1);
    $head[$h][1] = $langs->trans("SupportTickets");
    $head[$h][2] = 'supporttickets';
    $h++;

    // Health & Diagnostic Tab — onglet unifié (Story 49-6)
    // Badge coloré si la santé est dégradée (orange/red), via HealthChecker mis en cache.
    $healthLabel = $langs->trans("HealthTab");
    $healthStatus = doli2shopGetCachedHealthStatus($db);
    if (!empty($healthStatus['status']) && $healthStatus['status'] !== 'green') {
        $badgeColor = ($healthStatus['status'] === 'red') ? '#dc3545' : '#f0ad4e';
        $errCount = isset($healthStatus['errors_24h']) ? (int) $healthStatus['errors_24h'] : 0;
        $healthLabel .= ' <span class="badge" title="' . dol_escape_htmltag($langs->trans("VerificationBadgeTooltip")) . '" style="background:' . $badgeColor . ';color:#fff;border-radius:10px;padding:1px 6px;font-size:0.8em;">' . $errCount . '</span>';
    }
    $head[$h][0] = dol_buildpath("/doli2shop/admin/health.php", 1);
    $head[$h][1] = $healthLabel;
    $head[$h][2] = 'health';
    $h++;

    // Guide Tab - toujours visible, commun (sans store_id)
    $head[$h][0] = dol_buildpath("/doli2shop/admin/setup_guide.php", 1);
    $head[$h][1] = $langs->trans("SetupGuide");
    $head[$h][2] = 'guide';
    $h++;

    // About Tab - toujours visible, commun (sans store_id)
    $head[$h][0] = dol_buildpath("/doli2shop/admin/about.php", 1);
    $head[$h][1] = $langs->trans("About");
    $head[$h][2] = 'about';
    $h++;

    complete_head_from_modules($conf, $langs, null, $head, $h, 'doli2shop@doli2shop');
    complete_head_from_modules($conf, $langs, null, $head, $h, 'doli2shop@doli2shop', 'remove');

    return $head;
}

/**
 * Construit le segment de télémétrie commun (domaine Dolibarr, version Dolibarr,
 * version du module, version PHP) envoyé dans les payloads de validation/licence/support.
 *
 * Contrat strict (Story 50-9) : ne renvoie JAMAIS la chaîne littérale 'unknown' ni une
 * valeur null explicite — quand une donnée n'est pas disponible, la clé correspondante
 * est simplement absente du tableau retourné (le tableau est construit incrémentalement,
 * pas via `?? 'unknown'` ni `array_filter()` qui risquerait de retirer des valeurs
 * légitimes comme '0').
 *
 * Résolution de `dolibarr_domain` :
 * - `$_SERVER['HTTP_HOST']` si non vide (contexte HTTP normal, comportement inchangé) ;
 * - sinon host extrait de `global $dolibarr_main_url_root` (défini dans conf/conf.php,
 *   ex. 'http://127.0.0.1:8987') via `parse_url(..., PHP_URL_HOST)` — permet de résoudre
 *   un vrai domaine même en contexte CLI/CRON (pas de $_SERVER['HTTP_HOST']) ;
 * - sinon la clé `dolibarr_domain` est absente du tableau retourné.
 *
 * Résolution de `dolibarr_version` : `DOL_VERSION` si `defined('DOL_VERSION')` et non
 * vide, sinon la clé est absente.
 *
 * `module_version` (DOLI2SHOP_MODULE_VERSION) et `php_version` (PHP_VERSION) sont
 * toujours présents.
 *
 * Pas de dépendance `$db`/`$conf` : uniquement des sources globales PHP et des constantes,
 * ce qui permet d'appeler cette fonction depuis n'importe quel contexte (classe, script
 * admin, CRON) sans setup supplémentaire.
 *
 * @return array Tableau associatif ne contenant que les clés effectivement résolues
 * @since 2.4.1 Story 50-9 — télémétrie domaine/version, jamais de sentinelle générique
 */
function doli2shopBuildTelemetry()
{
    $telemetry = array();

    $dolibarrDomain = '';
    if (!empty($_SERVER['HTTP_HOST'])) {
        $dolibarrDomain = $_SERVER['HTTP_HOST'];
    } else {
        global $dolibarr_main_url_root;
        if (!empty($dolibarr_main_url_root)) {
            $parsedHost = parse_url($dolibarr_main_url_root, PHP_URL_HOST);
            if (!empty($parsedHost)) {
                $dolibarrDomain = $parsedHost;
            }
        }
    }
    if ($dolibarrDomain !== '') {
        $telemetry['dolibarr_domain'] = $dolibarrDomain;
    }

    if (defined('DOL_VERSION') && DOL_VERSION !== '') {
        $telemetry['dolibarr_version'] = DOL_VERSION;
    }

    $telemetry['module_version'] = DOLI2SHOP_MODULE_VERSION;
    $telemetry['php_version'] = PHP_VERSION;

    return $telemetry;
}

/**
 * Récupère le statut de la licence depuis l'API ou le cache.
 *
 * Comportement selon le paramètre $shopDomain :
 * - Sans paramètre (null) : comportement global actuel **strictement préservé** (cache par entity).
 *   Utilisé par les gates download/support existants, validateDualChannel, etc.
 * - Avec $shopDomain non vide : valide la licence de CETTE boutique et la cache par domaine
 *   (clé = 'DOLI2SHOP_LICENSE_STATUS_' + md5($shopDomain)). Les deux espaces de clés
 *   sont distincts (md5 hex ≠ entier numérique entity).
 *
 * Dans les deux cas, le TTL du cache est de 5 minutes.
 *
 * v2.1.8 - Mode dégradé (flux global)
 * v2.3.4 - Cache par domaine pour multi-boutiques (Story 47-6)
 *
 * @param  string|null $shopDomain Domaine Shopify de la boutique à vérifier (null = flux global)
 * @return array Statut de la licence avec mode dégradé
 */
function doli2shopGetLicenseStatus($shopDomain = null)
{
    global $conf, $db;

    // Story 47-6 : si un domaine est fourni, utiliser un cache par domaine (clé md5)
    // pour éviter que la licence d'une boutique en écrase une autre.
    if (!empty($shopDomain)) {
        $domainHash  = md5($shopDomain);
        $cacheKey    = 'DOLI2SHOP_LICENSE_STATUS_' . $domainHash;
        $cacheExpiry = 'DOLI2SHOP_LICENSE_STATUS_EXPIRY_' . $domainHash;

        $fromCache = doli2shopReadCachedLicenseStatus($shopDomain);
        if ($fromCache !== null) {
            return $fromCache;
        }

        // POST billing avec CE domaine (pas la constante globale)
        // Story 50-9 : télémétrie (domaine/version Dolibarr/version module/version PHP)
        // construite via doli2shopBuildTelemetry() — jamais 'unknown', clé omise si non résolue.
        $apiUrl   = doli2shopGetBillingApiEndpoint() . '?action=validate-dolibarr';
        $postData = json_encode(array_merge(
            [
                'action'      => 'validate-dolibarr',
                'shop_domain' => $shopDomain,
            ],
            doli2shopBuildTelemetry()
        ));

        $ch = curl_init($apiUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $postData,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || !$response) {
            // API injoignable — boutique secondaire sera exclue (pas de dégradé pour les secondaires)
            // On NE met PAS en cache cet état d'erreur (pas de $cacheExpiry) : la prochaine tentative
            // réessaiera l'API et pourra récupérer un cache récent si entre-temps il était stocké.
            return [
                'valid'        => false,
                'status'       => 'api_error',
                'mode'         => 'normal',
                'can_sync'     => false,
                'can_download' => false,
                'can_support'  => false,
            ];
        }

        $result = json_decode($response, true);
        if (!$result) {
            return [
                'valid'        => false,
                'status'       => 'parse_error',
                'mode'         => 'normal',
                'can_sync'     => false,
                'can_download' => false,
                'can_support'  => false,
            ];
        }

        // Mettre en cache pour 5 minutes (amortit les erreurs transitoires)
        dolibarr_set_const($db, $cacheKey, json_encode($result), 'chaine', 0, '', $conf->entity);
        dolibarr_set_const($db, $cacheExpiry, time() + DOLI2SHOP_LICENSE_CACHE_TTL, 'int', 0, '', $conf->entity);

        return $result;
    }

    // ── Flux global (sans paramètre) — strictement préservé, aucune modification ──
    // Vérifier le cache (valide 5 minutes)
    $cacheKey = 'DOLI2SHOP_LICENSE_STATUS_' . $conf->entity;
    $cacheExpiry = 'DOLI2SHOP_LICENSE_STATUS_EXPIRY_' . $conf->entity;

    $cachedStatus = getDolGlobalString($cacheKey);
    $cachedExpiry = getDolGlobalInt($cacheExpiry, 0);

    if ($cachedStatus && $cachedExpiry > time()) {
        return json_decode($cachedStatus, true);
    }

    // Récupérer les infos de connexion
    dol_include_once('/doli2shop/class/configurationMigrator.class.php');
    $migrator = new ConfigurationMigrator($db);
    $config = $migrator->getConfiguration($conf->entity);

    $shopDomain = $config['shopify_store_hostname'] ?? '';
    if (empty($shopDomain)) {
        return [
            'valid' => false,
            'status' => 'not_configured',
            'mode' => 'normal',
            'can_sync' => false,
            'can_download' => false,
            'can_support' => false,
        ];
    }

    // Appeler l'API pour valider (action en query param ET dans le body JSON
    // car PHP ne remplit pas $_POST pour Content-Type: application/json)
    // Story 50-9 : télémétrie construite via doli2shopBuildTelemetry() — jamais 'unknown',
    // clé omise si non résolue.
    $apiUrl = doli2shopGetBillingApiEndpoint() . '?action=validate-dolibarr';
    $postData = json_encode(array_merge(
        [
            'action' => 'validate-dolibarr',
            'shop_domain' => $shopDomain,
        ],
        doli2shopBuildTelemetry()
    ));

    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $postData,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200 || !$response) {
        // En cas d'erreur, permettre la sync mais bloquer le reste
        return [
            'valid' => false,
            'status' => 'api_error',
            'mode' => 'degraded',
            'can_sync' => true,
            'can_download' => false,
            'can_support' => false,
        ];
    }

    $result = json_decode($response, true);
    if (!$result) {
        return [
            'valid' => false,
            'status' => 'parse_error',
            'mode' => 'degraded',
            'can_sync' => true,
            'can_download' => false,
            'can_support' => false,
        ];
    }

    // Mettre en cache pour 5 minutes
    dolibarr_set_const($db, $cacheKey, json_encode($result), 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, $cacheExpiry, time() + DOLI2SHOP_LICENSE_CACHE_TTL, 'int', 0, '', $conf->entity);

    return $result;
}

// Story licence-gate-des-ecritures-sortantes (AC3) — fenêtre de fail-open borné du gate RÉEL
// (Mécanisme B). ⚠️ Ne JAMAIS confondre avec DOLI2SHOP_LICENSE_GRACE_PERIOD_DAYS (story 61-9,
// Mécanisme A, affichage/télémétrie SEULEMENT, n'affecte jamais can_sync) ni avec les 60 jours
// post-expiration décidés le 12/09/2026 (ceux-là sont calculés côté serveur dans sync_stops_at).
// Celle-ci mesure une chose différente des deux autres : combien de temps on continue à
// synchroniser quand c'est NOTRE serveur de licences qui ne répond plus.
if (!defined('DOLI2SHOP_SYNC_GATE_FAILOPEN_WINDOW_DAYS_DEFAULT')) {
    define('DOLI2SHOP_SYNC_GATE_FAILOPEN_WINDOW_DAYS_DEFAULT', 14);
}

/**
 * Vérifie la signature RSA-SHA256 d'une date d'arrêt de synchronisation (AC2-ter).
 *
 * Fonction PURE (aucun accès réseau ni base) — volontairement séparée de la récupération de clé
 * pour rester testable avec une paire de clés générée à la volée dans les tests. Fail-closed
 * strict : toute anomalie renvoie false, jamais un doute favorable au client.
 *
 * @param  string $shopDomain     Domaine de la boutique concernée (lie la signature à CE client
 *                                — empêche de rejouer la réponse encore valide d'un autre client)
 * @param  string $rawSyncStopsAt Valeur BRUTE du champ sync_stops_at telle que reçue (chaîne)
 * @param  string $signatureHex   Signature hexadécimale reçue
 * @param  string $publicKeyPem   Clé publique PEM à utiliser pour la vérification
 * @return bool True seulement si openssl_verify() confirme la signature (retour === 1)
 * @since 2.6.0 Story licence-gate-des-ecritures-sortantes — AC2-ter
 */
function doli2shopVerifySyncGateSignature($shopDomain, $rawSyncStopsAt, $signatureHex, $publicKeyPem)
{
    if (!function_exists('openssl_verify') || empty($publicKeyPem) || empty($signatureHex)) {
        return false;
    }

    $rawSig = @hex2bin((string) $signatureHex);
    if ($rawSig === false) {
        return false;
    }

    $dataToVerify = (string) $shopDomain . '|' . (string) $rawSyncStopsAt;
    $verify = openssl_verify($dataToVerify, $rawSig, $publicKeyPem, OPENSSL_ALGO_SHA256);

    return $verify === 1;
}

/**
 * Récupère la clé publique de signature du gate de synchronisation, avec cache local par
 * key_id — MÊME patron que doli2shopFetchOAuthPublicKey() (admin/oauth_receive.php:83-129,
 * Story 34.6), répliqué ici plutôt que réutilisé tel quel pour deux raisons : ce gate doit
 * pouvoir être évalué depuis un CRON/webhook (pas seulement une page admin avec $user/$langs
 * chargés), et ses clés protègent une surface distincte de l'OAuth — jamais de partage des
 * constantes de cache entre les deux.
 *
 * ⚠️ Ne construit AUCUNE infrastructure neuve côté serveur : le patron (génération RSA-2048,
 * endpoint public {alg, key_id, public_key}, cache par key_id, fail-closed) existe déjà et
 * tourne en production pour l'OAuth — seul le endpoint et les constantes de cache sont dédiés.
 *
 * @param  string $keyId Identifiant de clé annoncé dans la réponse licence
 * @param  DoliDB $db    Connexion base
 * @param  object $conf  Conf Dolibarr (entity)
 * @return string|null PEM de la clé publique correspondant à $keyId, ou null si indisponible/invalide
 * @since 2.6.0 Story licence-gate-des-ecritures-sortantes — AC2-ter
 */
function doli2shopFetchSyncGatePublicKey($keyId, $db, $conf)
{
    // Format strict (fingerprint hex) — bloque tout key_id forgé et évite des fetchs parasites.
    if (!preg_match('/^[a-f0-9]{8,64}$/', (string) $keyId)) {
        return null;
    }

    // 1) Cache : si on a déjà la clé pour ce key_id, l'utiliser (TOFU — aucune re-vérification
    // réseau tant que le key_id annoncé ne change pas).
    $cachedId  = getDolGlobalString('DOLI2SHOP_SYNCGATE_PUBKEY_ID', '');
    $cachedPem = getDolGlobalString('DOLI2SHOP_SYNCGATE_PUBKEY_PEM', '');
    if ($cachedId === $keyId && $cachedPem !== '') {
        return $cachedPem;
    }

    if (!function_exists('getURLContent')) {
        dol_include_once('/core/lib/geturl.lib.php');
    }
    if (!function_exists('getURLContent')) {
        return null;
    }

    // Endpoint attendu côté site (lot séparé) : GET, réponse {"alg":"RSA-SHA256","key_id":"...",
    // "public_key":"...PEM..."} — même forme que oauth/pubkey.php.
    $url = 'https://doli2shop.ptitetete.org/api/license-pubkey.php';
    // ssl_verifypeer explicite à 1 (8e argument) : le défaut du cœur désactive la vérification TLS hors production.
    $result = getURLContent($url, 'GET', '', 1, array(), array('https'), 0, 1);
    if (!is_array($result) || (int) ($result['http_code'] ?? 0) !== 200 || empty($result['content'])) {
        dol_syslog("Doli2Shop SyncGate: échec récupération clé publique ($url) code=" . ($result['http_code'] ?? 'n/a'), LOG_WARNING);
        return null;
    }

    $payload = json_decode($result['content'], true);
    if (!is_array($payload) || empty($payload['key_id']) || empty($payload['public_key'])) {
        dol_syslog("Doli2Shop SyncGate: réponse pubkey invalide", LOG_WARNING);
        return null;
    }

    // Le key_id servi doit correspondre à celui annoncé dans la réponse licence (intégrité).
    if (!hash_equals((string) $payload['key_id'], (string) $keyId)) {
        dol_syslog("Doli2Shop SyncGate: key_id pubkey (" . $payload['key_id'] . ") != attendu ($keyId)", LOG_WARNING);
        return null;
    }

    // Sanity : PEM de clé publique valide.
    if (openssl_pkey_get_public($payload['public_key']) === false) {
        dol_syslog("Doli2Shop SyncGate: clé publique reçue invalide (openssl)", LOG_WARNING);
        return null;
    }

    $entity = isset($conf->entity) ? (int) $conf->entity : 1;
    dolibarr_set_const($db, 'DOLI2SHOP_SYNCGATE_PUBKEY_ID', (string) $payload['key_id'], 'chaine', 0, '', $entity);
    dolibarr_set_const($db, 'DOLI2SHOP_SYNCGATE_PUBKEY_PEM', (string) $payload['public_key'], 'chaine', 0, '', $entity);

    return (string) $payload['public_key'];
}

/**
 * Extrait et VÉRIFIE la date d'arrêt de synchronisation d'une réponse licence, pour un usage de
 * GATE (par opposition à `doli2shopGetSyncStopDeadline()`, réutilisée ci-dessous pour le
 * parsing/sanity, mais qui ne vérifie AUCUNE signature — elle n'alimente que l'affichage AC3-bis,
 * jamais une décision de blocage).
 *
 * Fail-closed strict (AC2-ter) : `sync_stops_at` absent, `sync_stops_at_key_id`/
 * `sync_stops_at_signature` absents, clé publique injoignable/invalide, hex invalide, ou
 * `openssl_verify()` != 1 — tous ces cas sont traités EXACTEMENT comme "aucune date reçue"
 * (retour null), JAMAIS comme une date lointaine.
 *
 * Revérifiée INTÉGRALEMENT à chaque appel, y compris quand `$licenseStatus` provient du cache 5
 * minutes de `doli2shopGetLicenseStatus()` : ce cache contient les champs signés BRUTS (jamais un
 * verdict pré-vérifié), donc chaque lecture — fraîche ou en cache — repasse par
 * `openssl_verify()`. C'est ce qui satisfait « vérifiée à chaque lecture, y compris depuis le
 * cache ».
 *
 * @param  array  $licenseStatus Réponse de doli2shopGetLicenseStatus() (fraîche ou en cache)
 * @param  string $shopDomain    Domaine de la boutique concernée
 * @return int|null Timestamp Unix vérifié, ou null si aucune date fiable n'a été reçue
 * @since 2.6.0 Story licence-gate-des-ecritures-sortantes — AC2-bis / AC2-ter
 */
function doli2shopGetVerifiedSyncStopDeadline(array $licenseStatus, $shopDomain)
{
    global $db, $conf;

    $rawValue = $licenseStatus['sync_stops_at'] ?? null;
    if (empty($rawValue) || !is_string($rawValue)) {
        return null;
    }

    $keyId        = (string) ($licenseStatus['sync_stops_at_key_id'] ?? '');
    $signatureHex = (string) ($licenseStatus['sync_stops_at_signature'] ?? '');
    if ($keyId === '' || $signatureHex === '') {
        // Date présente mais non signée (ou signature incomplète) : traitée comme absente.
        return null;
    }

    $publicKeyPem = doli2shopFetchSyncGatePublicKey($keyId, $db, $conf);
    if ($publicKeyPem === null) {
        return null;
    }

    if (!doli2shopVerifySyncGateSignature((string) $shopDomain, $rawValue, $signatureHex, $publicKeyPem)) {
        return null;
    }

    // Signature valide : réutiliser le parsing/sanity déjà éprouvé (fenêtre ±2 ans, strtotime).
    return doli2shopGetSyncStopDeadline($licenseStatus);
}

/**
 * Évalue le gate de synchronisation pour la boutique PAR DÉFAUT (AC1/AC2/AC2-bis/AC2-ter/AC3).
 *
 * Avant cette story, la boutique par défaut était TOUJOURS autorisée, sans même interroger le
 * serveur (invariant Epic 47-6). Cette story y met fin, mais de façon strictement bornée :
 * - Aucune date d'arrêt signée reçue → gate INACTIF, comportement historique préservé (AC2).
 * - Date reçue et signée, mais future → autorisé (période de grâce, AC2-bis).
 * - Date reçue, signée, et dépassée → BLOQUÉ (AC1).
 * - Serveur de licences injoignable → fail-open BORNÉ (AC3) : autorisé tant que la dernière
 *   validation réussie date de moins de DOLI2SHOP_SYNC_GATE_FAILOPEN_WINDOW_DAYS jours, puis
 *   bloqué. Distinct de doli2shopGetLicenseStatus() (flux global, comportement de repli
 *   INCHANGÉ, utilisé par le bandeau/diagnostic) : ici on interroge TOUJOURS la branche par
 *   domaine, qui ne met pas en cache les erreurs réseau (donc jamais de faux "succès" mémorisé).
 *
 * @param  string $shopDomain Domaine Shopify de la boutique par défaut
 * @return array ['allowed'=>bool, 'status'=>'unknown'|'invalid', 'reason'=>string]
 * @since 2.6.0 Story licence-gate-des-ecritures-sortantes
 */
function doli2shopEvaluateDefaultStoreSyncGate($shopDomain)
{
    global $conf, $db;

    if (empty($shopDomain)) {
        // Cas défensif : jamais vu en production (Invariant n°1, la boutique par défaut est
        // toujours seedée avec un domaine) — gate inactif plutôt qu'un blocage sur une absence
        // de donnée qui n'est pas de la responsabilité du client.
        return ['allowed' => true, 'status' => 'unknown', 'reason' => 'no_shop_domain_default'];
    }

    $lastValidConst = 'DOLI2SHOP_SYNC_GATE_LAST_VALID_AT_' . md5((string) $shopDomain);

    try {
        $result = doli2shopGetLicenseStatus($shopDomain);
    } catch (\Throwable $e) {
        $result = ['status' => 'api_exception'];
    }

    // Blind Hunter (licence-gate-des-ecritures-sortantes) : doli2shopGetLicenseStatus() peut
    // renvoyer autre chose qu'un tableau quand le cache llx_const est corrompu ou forgé — ce
    // cache est éditable par tout administrateur Dolibarr depuis admin/const.php?visible=all
    // (cf. story, "Où le client peut forger ce cache"). Un JSON non-tableau y survit à
    // json_decode() (ex. `true`, `5`, ou une chaîne qui échoue et json_decode() renvoie null) et
    // provoquait un TypeError NON INTERCEPTÉ sur doli2shopGetVerifiedSyncStopDeadline() plus bas
    // (type-hinté `array`) — qui plantait tout le CRON en cascade (aucun try/catch aux sites
    // d'appel), pour TOUTES les boutiques du run, pas seulement celle au cache corrompu. Traité
    // exactement comme une erreur réseau : jamais un blocage direct, jamais un crash.
    if (!is_array($result)) {
        $result = ['status' => 'api_exception'];
    }

    $apiStatus = $result['status'] ?? 'unknown';
    $apiUnreachable = in_array($apiStatus, ['api_error', 'parse_error', 'api_exception'], true);

    if ($apiUnreachable) {
        $failopenDays = max(0, getDolGlobalInt(
            'DOLI2SHOP_SYNC_GATE_FAILOPEN_WINDOW_DAYS',
            DOLI2SHOP_SYNC_GATE_FAILOPEN_WINDOW_DAYS_DEFAULT
        ));
        $lastValid = getDolGlobalInt($lastValidConst, 0);

        if ($lastValid === 0) {
            // Jamais eu de succès mesuré (installation neuve, ou jamais interrogé depuis) :
            // comportement historique préservé, jamais bloqué sur cette seule base.
            return ['allowed' => true, 'status' => 'unknown', 'reason' => 'failopen_never_validated'];
        }

        $daysSinceLastValid = (time() - $lastValid) / 86400;
        if ($daysSinceLastValid <= $failopenDays) {
            return ['allowed' => true, 'status' => 'unknown', 'reason' => 'failopen_window'];
        }

        return ['allowed' => false, 'status' => 'invalid', 'reason' => 'failopen_expired'];
    }

    // Serveur joignable : mémoriser CE succès réseau (indépendant de la validité de la licence,
    // c'est un signal de disponibilité, pas un signal métier) pour le fail-open borné futur.
    dolibarr_set_const($db, $lastValidConst, (string) time(), 'entier', 0, '', $conf->entity);

    $syncStopsAt = doli2shopGetVerifiedSyncStopDeadline($result, $shopDomain);

    if ($syncStopsAt === null) {
        return ['allowed' => true, 'status' => 'unknown', 'reason' => 'no_sync_gate_date'];
    }

    if (time() < $syncStopsAt) {
        return ['allowed' => true, 'status' => 'unknown', 'reason' => 'within_grace_period'];
    }

    return ['allowed' => false, 'status' => 'invalid', 'reason' => 'sync_gate_active'];
}

/**
 * Détermine si une boutique est autorisée à synchroniser (Story 47-6 — gate licence par boutique).
 *
 * Règle PO :
 * - Boutique par défaut (is_default = 1) : plus une exemption inconditionnelle depuis la story
 *   licence-gate-des-ecritures-sortantes (AC1) — déléguée à
 *   `doli2shopEvaluateDefaultStoreSyncGate()`, qui reste lenient tant qu'aucune date d'arrêt
 *   SIGNÉE n'a été reçue du serveur (AC2), et fail-open BORNÉ si le serveur est injoignable
 *   (AC3). Ce n'est qu'au terme de la période de grâce pilotée par le serveur que cette boutique
 *   peut désormais être bloquée — invariant historique « toujours autorisée » remplacé par
 *   « autorisée tant que le serveur ne dit pas explicitement et de façon vérifiable le contraire ».
 * - Boutique secondaire (is_default = 0) : gate réel sur `valid === true`, INCHANGÉ par cette
 *   story (déjà fail-closed sur licence invalide ou API injoignable, plus strict que ce que la
 *   story ajoute pour la boutique par défaut). `can_sync` est intentionnellement ignoré (hardcodé
 *   `true` côté backend — inutilisable).
 * - Fallback (store null) : aucun gate (chemin entité/constantes = install historique) — hors
 *   périmètre de cette story, qui ne gate que les boutiques déclarées en table.
 *
 * En cas d'exception API (non-bloquant) : boutique secondaire → exclue (unknown) ; défaut →
 * fail-open borné (cf. doli2shopEvaluateDefaultStoreSyncGate()).
 *
 * @param  object|null $store Objet boutique (issu de StoreService::fetch/getAll) ou null
 * @return array ['allowed'=>bool, 'status'=>'valid'|'invalid'|'unknown', 'reason'=>string]
 */
function doli2shopStoreSyncAllowed($store): array
{
    // Pas de boutique (chemin rétrocompat entité/constantes) : jamais bloqué
    if ($store === null) {
        return ['allowed' => true, 'status' => 'unknown', 'reason' => 'no_store_context'];
    }

    $isDefault  = !empty($store->is_default);
    $shopDomain = $store->shop_domain ?? '';

    // Boutique par défaut : gate réel désormais (AC1), voir doli2shopEvaluateDefaultStoreSyncGate()
    if ($isDefault) {
        return doli2shopEvaluateDefaultStoreSyncGate($shopDomain);
    }

    // Boutique secondaire sans shop_domain : ne peut pas être licenciée (et ne doit PAS
    // retomber sur le flux global = licence de la boutique par défaut). Exclue. (review M1)
    if (empty($shopDomain)) {
        return ['allowed' => false, 'status' => 'invalid', 'reason' => 'no_shop_domain'];
    }

    // Boutique secondaire : gate sur `valid` (jamais sur `can_sync`)
    try {
        $result = doli2shopGetLicenseStatus($shopDomain);
        $valid  = isset($result['valid']) && $result['valid'] === true;
        $apiStatus = $result['status'] ?? 'unknown';

        if ($valid) {
            return ['allowed' => true, 'status' => 'valid', 'reason' => 'license_valid'];
        }

        // Distinguer licence expirée / non trouvée vs API injoignable pour les logs
        $reason = ($apiStatus === 'api_error' || $apiStatus === 'parse_error')
            ? 'api_unreachable'
            : 'license_invalid_or_not_found';

        return ['allowed' => false, 'status' => 'invalid', 'reason' => $reason];
    } catch (\Throwable $e) {
        // Exception non bloquante (capture aussi Error/TypeError) : boutique secondaire
        // exclue par défaut de sécurité (jamais de crash du CRON appelant)
        return ['allowed' => false, 'status' => 'unknown', 'reason' => 'api_exception'];
    }
}

/**
 * Détermine si une boutique doit afficher le badge « migration jeton requise » (Story 51-1/51-4).
 *
 * Un jeton OAuth est considéré non expirable — donc à migrer via re-connexion OAuth avant
 * l'échéance Shopify du 01/01/2027 — quand access_token est renseigné ET token_expires_at
 * est absent. « Absent » normalise TOUTES les représentations possibles de « pas de date » :
 * NULL (retour natif mysqli sur colonne datetime NULL), chaîne vide '', ou la sentinelle
 * MySQL '0000-00-00 00:00:00' (colonne datetime historiquement insérée hors NULL par un
 * dump/import ancien — comparaison stricte à '' uniquement raterait ce cas — Story 51-4).
 *
 * Fonction UNIQUE réutilisée par la fiche boutique et la liste (admin/stores.php) — toute
 * évolution de la règle se fait ici, jamais en dupliquant la condition à chaque site d'affichage.
 *
 * @param  object|null $store Objet boutique (issu de StoreService::fetch/getAll/getDefault) ou null
 * @return bool True si le badge « migration jeton requise » doit être affiché
 * @since  2.4.2
 */
function doli2shopStoreTokenMigrationRequired($store): bool
{
    if ($store === null || empty($store->access_token)) {
        return false;
    }

    $tokenExpiresAt = $store->token_expires_at ?? null;
    if ($tokenExpiresAt === null) {
        return true;
    }

    $normalized = trim((string) $tokenExpiresAt);
    if ($normalized === '' || strpos($normalized, '0000-00-00') === 0) {
        return true;
    }

    return false;
}

/**
 * Récupère la dernière version publiée du module depuis le website (#275 / Story 46.1)
 *
 * GET https://doli2shop.ptitetete.org/api/version.php (format json), avec cache court
 * (1h) et timeout court. Dégradation gracieuse : retourne null en cas d'erreur réseau /
 * réponse invalide (la page appelante ne doit jamais bloquer ni fataliser).
 *
 * @return string|null Numéro de version distante (ex. "2.4.0") ou null si indéterminable
 * @since 2.3.0
 */
function doli2shopGetLatestVersion()
{
    global $conf, $db;

    $cacheKey = 'DOLI2SHOP_LATEST_VERSION_' . $conf->entity;
    $cacheExpiry = 'DOLI2SHOP_LATEST_VERSION_EXPIRY_' . $conf->entity;

    $cached = getDolGlobalString($cacheKey);
    $cachedExpiry = getDolGlobalInt($cacheExpiry, 0);
    if ($cached && $cachedExpiry > time()) {
        return $cached;
    }

    $ch = curl_init(getDolGlobalString('DOLI2SHOP_VERSION_API_ENDPOINT', DOLI2SHOP_VERSION_API_ENDPOINT_DEFAULT) . '?format=json');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['User-Agent: ShopifyIntegration/' . DOLI2SHOP_MODULE_VERSION],
        CURLOPT_TIMEOUT => 5,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if (curl_errno($ch)) {
        dol_syslog('doli2shopGetLatestVersion - curl error: ' . curl_error($ch), LOG_WARNING);
    }
    curl_close($ch);

    if ($httpCode !== 200 || !$response) {
        return null;
    }

    $data = json_decode($response, true);
    if (!is_array($data) || empty($data['version'])) {
        return null;
    }

    $latest = (string) $data['version'];

    // Validation stricte du format avant mise en cache (évite d'empoisonner le cache)
    if (!preg_match('/^\d+\.\d+(\.\d+)?(-[\w.]+)?$/', $latest)) {
        dol_syslog('doli2shopGetLatestVersion - format de version inattendu, ignoré: ' . $latest, LOG_WARNING);
        return null;
    }

    // Cache 1h
    dolibarr_set_const($db, $cacheKey, $latest, 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, $cacheExpiry, time() + 3600, 'int', 0, '', $conf->entity);

    return $latest;
}

/**
 * Indique si une mise à jour du module est disponible (Story 46.1)
 *
 * @return string|false Version distante si supérieure à la version installée, false sinon
 *                      (false aussi si version distante indéterminable)
 * @since 2.3.0
 */
function doli2shopIsUpdateAvailable()
{
    $latest = doli2shopGetLatestVersion();
    if (empty($latest)) {
        return false;
    }
    return version_compare($latest, DOLI2SHOP_MODULE_VERSION, '>') ? $latest : false;
}

/**
 * L'URL de téléchargement renvoyée par le serveur de licences est-elle une URL du domaine officiel Doli2Shop ? Fonction PURE
 * (garde anti open-redirect de l'écran Licence) : préfixe exact `https://doli2shop.ptitetete.org/` (la `/` finale écarte
 * `…ptitetete.org.evil/` ; le préfixe suivi d'un chemin écarte `…ptitetete.org@evil/`), puis refus de toute URL contenant un
 * espace, un caractère de contrôle, une barre oblique inverse ou un `@` (zone « identifiants »). Le préfixe exact suffit à
 * écarter un autre hôte, un port (`…org:8443/`) et un autre schéma.
 *
 * @param  string $url URL candidate
 * @return bool        true seulement pour une URL https du domaine officiel
 * @since  2.6.3
 */
function doli2shopIsTrustedDownloadUrl(string $url): bool
{
    if (strpos($url, 'https://doli2shop.ptitetete.org/') !== 0) {
        return false;
    }
    if (preg_match('/[\x00-\x20\x7F\\\\@]/', $url) === 1) {
        return false;
    }
    return true;
}

/**
 * Demande au website un lien de téléchargement tokenisé du module (Story 46.1)
 *
 * POST generate-download-token avec le shop_domain. Le website vérifie la licence
 * active avant de générer le token (1h, 3 téléchargements). Dégradation gracieuse.
 *
 * @return string|null URL de téléchargement tokenisée, ou null si licence inactive / erreur
 * @since 2.3.0
 */
function doli2shopRequestDownloadUrl()
{
    global $conf, $db;

    dol_include_once('/doli2shop/class/configurationMigrator.class.php');
    $migrator = new ConfigurationMigrator($db);
    $config = $migrator->getConfiguration($conf->entity);
    $shopDomain = $config['shopify_store_hostname'] ?? '';
    if (empty($shopDomain)) {
        return null;
    }

    $postData = json_encode([
        'action' => 'generate-download-token',
        'shop_domain' => $shopDomain,
    ]);

    $ch = curl_init(doli2shopGetBillingApiEndpoint() . '?action=generate-download-token');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $postData,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'User-Agent: ShopifyIntegration/' . DOLI2SHOP_MODULE_VERSION],
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if (curl_errno($ch)) {
        dol_syslog('doli2shopRequestDownloadUrl - curl error: ' . curl_error($ch), LOG_WARNING);
    }
    curl_close($ch);

    if ($httpCode !== 200 || !$response) {
        return null;
    }

    $data = json_decode($response, true);
    if (!is_array($data) || empty($data['download_url'])) {
        return null;
    }

    $downloadUrl = (string) $data['download_url'];

    // Garde-fou anti open-redirect : n'accepter qu'une URL du domaine officiel Doli2Shop.
    if (!doli2shopIsTrustedDownloadUrl($downloadUrl)) {
        dol_syslog('doli2shopRequestDownloadUrl - URL de téléchargement rejetée (domaine inattendu): ' . $downloadUrl, LOG_WARNING);
        return null;
    }

    return $downloadUrl;
}

/**
 * Résout la date d'arrêt de synchronisation (fin de période de grâce, AC3-bis de la story
 * `licence-prevenir-et-permettre-de-renouveler`) à partir du statut de licence.
 *
 * ⚠️ Contrat attendu avec `website/api/billing.php` (lot site, développé EN PARALLÈLE — cf.
 * la décision interne sur le blocage à licence expirée) : ce module lit un champ
 * `sync_stops_at` dans la réponse de `validate-dolibarr` — une date/heure (idéalement ISO 8601,
 * mais tout format accepté par `strtotime()` convient) désignant le moment EXACT où toute la
 * synchronisation (imports compris) s'arrêtera pour cette licence, à l'issue des 60 jours de
 * grâce décidés le 12/09/2026. Ce champ est DISTINCT de `expires_at` (date d'expiration de la
 * licence elle-même, déjà retournée aujourd'hui) : ne jamais les confondre, `sync_stops_at`
 * vaut en principe expiration + 60 jours.
 *
 * Tant que le serveur n'envoie pas ce champ (contrat pas encore livré côté site, ou volontairement
 * omis pour une licence non concernée par le gate), cette fonction retourne null et AUCUNE alerte
 * n'est affichée — c'est précisément ce qui permet de livrer ce lot avant celui du site. Une
 * valeur absente, vide, non parseable ou manifestement incohérente (hors d'une fenêtre de ±2 ans
 * autour d'aujourd'hui) est TOUJOURS traitée comme absente — jamais interprétée comme "une date
 * lointaine", ni comme "aujourd'hui".
 *
 * @param  array $licenseStatus Statut retourné par doli2shopGetLicenseStatus()
 * @return int|null Timestamp Unix de la date d'arrêt, ou null si non exploitable
 */
function doli2shopGetSyncStopDeadline($licenseStatus)
{
    if (empty($licenseStatus['sync_stops_at']) || !is_string($licenseStatus['sync_stops_at'])) {
        return null;
    }

    $raw = trim($licenseStatus['sync_stops_at']);
    if ($raw === '') {
        return null;
    }

    $timestamp = strtotime($raw);
    if ($timestamp === false) {
        return null;
    }

    // Garde-fou de cohérence : rejeter toute date hors d'une fenêtre raisonnable (protège
    // contre un champ mal formé côté API qui parserait "par accident" vers une valeur absurde,
    // par exemple une chaîne numérique interprétée comme un timestamp Unix ou une date epoch).
    $twoYears = 2 * 365 * 86400;
    if ($timestamp < (time() - $twoYears) || $timestamp > (time() + $twoYears)) {
        return null;
    }

    return $timestamp;
}

/**
 * Statuts qui signifient réellement une expiration de licence (par opposition à une simple
 * impossibilité de la vérifier). Contrat serveur (`website/api/billing.php:1077-1079`) :
 * `status === 'not_found'` → aucune licence trouvée (traité séparément, cf. $wantsSerialEntry) ;
 * `status === 'expired' | 'canceled'` → licence trouvée mais non valide, donc réellement expirée.
 * Tout le reste (`api_error`, `parse_error`, ou tout statut futur non listé ici) N'EST PAS une
 * expiration : cf. doli2shopShowLicenseWarningBanner() AC2 — la liste blanche, pas la liste noire.
 *
 * @return string[]
 */
function doli2shopGetGenuinelyExpiredStatuses(): array
{
    return ['expired', 'canceled'];
}

/**
 * Décide de l'état d'affichage d'une licence à partir du payload de `get-license-by-shop`.
 *
 * Story module-libelle-licence-deliee (65-2, v2.6.0) : une boutique dont la licence DoliStore a
 * été déliée est servie par le site avec `subscription_unlinked: true` (champ additif) ET les
 * champs historiques d'une annulation (`subscription_canceled: true`, `valid: false`). Sans cette
 * fonction, les écrans affichaient « Annulé », ce qui est faux : la licence reste réutilisable.
 *
 * Fonction PURE : aucune E/S, aucun global, aucune traduction (les écrans traduisent les clés).
 * - `unlinked` : `subscription_unlinked === true` (booléen strict) ET `valid !== true` ;
 * - `canceled` : pas `unlinked` et `subscription_canceled` non vide (comportement historique) ;
 * - `default` sinon. Un site ancien (clé absente) retombe donc sur le comportement historique.
 *
 * @param array|null $payload Payload (déjà déplié) de get-license-by-shop
 * @return array Clés : state, titleKey, badgeKey, noteKey, badgeClass, cardClass
 * @version     2.6.15
 * @since   2.6.0
 */
function doli2shopResolveLicenseDisplayState($payload)
{
    if (!is_array($payload)) {
        $payload = array();
    }

    $isUnlinked = isset($payload['subscription_unlinked']) && $payload['subscription_unlinked'] === true
        && (!isset($payload['valid']) || $payload['valid'] !== true);

    if ($isUnlinked) {
        return array(
            'state' => 'unlinked',
            'titleKey' => 'LicenseUnlinked',
            'badgeKey' => 'LicenseUnlinked',
            'noteKey' => 'LicenseUnlinkedNote',
            'badgeClass' => 'badge badge-status0',
            'cardClass' => 'warning',
        );
    }

    if (!empty($payload['subscription_canceled'])) {
        return array(
            'state' => 'canceled',
            'titleKey' => 'SubscriptionCanceled',
            'badgeKey' => 'Canceled',
            'noteKey' => 'SubscriptionCanceled',
            'badgeClass' => 'status-badge canceled',
            'cardClass' => 'warning',
        );
    }

    return array(
        'state' => 'default',
        'titleKey' => '',
        'badgeKey' => '',
        'noteKey' => '',
        'badgeClass' => '',
        'cardClass' => '',
    );
}

/**
 * URL de la page de liaison d'un numéro de série DoliStore sur le site OFFICIEL (même forme que
 * l'action `link_serial` servie par get-license-by-shop quand found:false).
 *
 * Dérivée de la constante par défaut DOLI2SHOP_BILLING_API_ENDPOINT_DEFAULT, JAMAIS de l'endpoint
 * configurable (modifiable par un administrateur : `javascript:`, vide, autre hôte) — et la page
 * de liaison du site code de toute façon son redirect_uri sur le site officiel. Garde https://
 * strict (imposé par l'expression régulière, ancrée sur `https://`) : retourne '' (pas de bouton) si le domaine boutique est vide ou si la base n'est pas
 * en https.
 *
 * @param string      $shopDomain       Domaine boutique (xxx.myshopify.com)
 * @param string|null $officialEndpoint Surcharge réservée aux tests ; null = constante par défaut
 * @return string URL absolue https, ou '' si indisponible
 * @version     2.6.15
 * @since   2.6.0
 */
function doli2shopBuildLinkSerialUrl($shopDomain, $officialEndpoint = null)
{
    $shopDomain = trim((string) $shopDomain);
    if ($shopDomain === '') {
        return '';
    }
    $endpoint = ($officialEndpoint === null) ? DOLI2SHOP_BILLING_API_ENDPOINT_DEFAULT : (string) $officialEndpoint;
    if (!preg_match('#^(https://[^/?\#]+(?:/[^?\#]*)?)/api/[^/?\#]*(\?.*)?$#', $endpoint, $m)) {
        return '';
    }
    return rtrim($m[1], '/') . '/shopify-app/link-serial.php?shop=' . urlencode($shopDomain);
}

/**
 * Choix du RENDU de la carte de licence de admin/shopify_license.php (fonction pure, testée par
 * exécution) : titre, badge, note, classe de carte, et ce qui est masqué pour une licence déliée
 * (badge source, plan, détails de licence — il n'y a plus ni licence ni abonnement).
 *
 * @param array $displayState Résultat de doli2shopResolveLicenseDisplayState()
 * @param bool  $isValid      Champ `valid` du payload
 * @return array Clés : cardClass, titleKey, badgeClass, badgeKey, noteKey, showSourceBadge, showPlan, showLicenseDetails, showRelinkAction
 * @version     2.6.15
 * @since   2.6.0
 */
function doli2shopResolveLicenseCardLayout($displayState, $isValid)
{
    $state = isset($displayState['state']) ? $displayState['state'] : 'default';

    if ($state === 'unlinked') {
        return array(
            'cardClass' => $displayState['cardClass'],
            'titleKey' => $displayState['titleKey'],
            'badgeClass' => $displayState['badgeClass'],
            'badgeKey' => $displayState['badgeKey'],
            'noteKey' => $displayState['noteKey'],
            'showSourceBadge' => false,
            'showPlan' => false,
            'showLicenseDetails' => false,
            'showRelinkAction' => true,
        );
    }

    if ($state === 'canceled') {
        $badgeClass = 'status-badge canceled';
        $badgeKey = 'Canceled';
    } else {
        $badgeClass = 'status-badge ' . ($isValid ? 'active' : 'expired');
        $badgeKey = $isValid ? 'Active' : 'Expired';
    }
    if ($isValid) {
        $titleKey = 'LicenseActive';
    } elseif ($state === 'canceled') {
        $titleKey = 'SubscriptionCanceled';
    } else {
        $titleKey = 'LicenseExpired';
    }

    return array(
        'cardClass' => $isValid ? 'success' : 'error',
        'titleKey' => $titleKey,
        'badgeClass' => $badgeClass,
        'badgeKey' => $badgeKey,
        'noteKey' => '',
        'showSourceBadge' => true,
        'showPlan' => true,
        'showLicenseDetails' => true,
        'showRelinkAction' => false,
    );
}

/**
 * Affiche le bandeau d'avertissement si licence expirée / jamais liée / non vérifiable (mode
 * dégradé), et l'alerte de période de grâce quand le serveur transmet une date d'arrêt de
 * synchronisation.
 * v2.1.8 - Mode dégradé
 * v2.6.0 (Story licence-prevenir-et-permettre-de-renouveler) :
 *   - AC3 : appelée sur les 27 écrans d'administration du module (au lieu de 2) ;
 *   - AC3-bis : ajout de l'alerte de période de grâce (cf. doli2shopGetSyncStopDeadline()) ;
 *   - AC4 : distingue "licence jamais liée" (`status === 'not_found'`) de "licence expirée" —
 *     avant ce correctif, les deux cas affichaient le même titre "Votre licence a expiré !".
 * v2.5.4 (Story bandeau-annonce-expiration-quand-le-serveur-est-injoignable) :
 *   - AC1/AC2 : la branche par défaut n'affirme plus "expirée". Seuls les statuts de
 *     doli2shopGetGenuinelyExpiredStatuses() (liste blanche) produisent ce titre ; `api_error`,
 *     `parse_error`, et tout statut inconnu produisent désormais un message neutre — "nous
 *     n'avons pas pu vérifier votre licence, rien n'est bloqué". Corrige la CLASSE de défaut, pas
 *     seulement les deux valeurs connues à ce jour.
 * v2.6.0 (Story licence-gate-des-ecritures-sortantes, AC9) : le message par défaut de la branche
 *   "licence expirée" bascule de `LicenseExpiredDegradedMode` ("la synchronisation continue") à
 *   `SyncStoppedByLicenseDescription` une fois `sync_stops_at` dépassée — pour ne plus promettre
 *   au client une continuité qui n'est plus vraie le jour où le gate réel s'active. Ce n'est
 *   qu'un texte par défaut : le serveur (`warning_message`) reste prioritaire, comme avant.
 *
 * @return void
 */
function doli2shopShowLicenseWarningBanner()
{
    global $langs;

    $licenseStatus = doli2shopGetLicenseStatus();

    // Ne rien afficher si licence valide
    if (!empty($licenseStatus['valid'])) {
        return;
    }

    // Ne rien afficher si pas configuré (Shopify non connecté : rien à évaluer)
    if (($licenseStatus['status'] ?? '') === 'not_configured') {
        return;
    }

    $langs->load("doli2shop@doli2shop");

    $status = $licenseStatus['status'] ?? '';

    // AC4 : "jamais liée" (aucune licence trouvée côté serveur pour ce shop/serial/email) et
    // "expirée" sont deux réalités distinctes, avec deux actions distinctes. Un client DoliStore
    // qui n'a jamais saisi son numéro de série ne doit jamais lire "Votre licence a expiré !".
    //
    // Le serveur envoie `action` pour dire ce qu'il faut proposer ('enter_serial_number' ou
    // 'renew') : c'est LUI qui fait foi, parce que lui seul sait pourquoi la licence est
    // invalide. On ne re-déduit depuis `status` que si le champ est absent — le cas d'un site
    // pas encore à jour. Sans cette lecture, un futur statut qui devrait mener à la saisie du
    // numéro de série (sans s'appeler 'not_found') afficherait "expirée" en silence.
    $serverAction = $licenseStatus['action'] ?? null;
    $hasServerAction = is_string($serverAction) && $serverAction !== '';
    $wantsSerialEntry = $hasServerAction
        ? $serverAction === 'enter_serial_number'
        : $status === 'not_found';

    if ($wantsSerialEntry) {
        $bannerTitle = $langs->trans("LicenseNeverLinkedWarning");
        $bannerMessage = $langs->trans("LicenseNeverLinkedDescription");
        $actionUrl = dol_buildpath('/doli2shop/admin/shopify_license.php', 1);
        $actionLabel = $langs->trans("LinkDoliStoreLicense");
    } elseif ($hasServerAction || in_array($status, doli2shopGetGenuinelyExpiredStatuses(), true)) {
        // Deux façons distinctes d'arriver ici, à ne pas fusionner par erreur :
        // - `$hasServerAction` (donc `action === 'renew'`, seule autre valeur connue en dehors de
        //   'enter_serial_number' déjà traité ci-dessus) : le serveur fait foi explicitement, on
        //   ne re-discute pas sa décision avec `status` — cf. le commentaire au-dessus.
        // - à défaut d'action (site pas à jour) : AC2, liste BLANCHE — seuls les statuts qui
        //   signifient réellement une expiration retombent ici. Un statut absent de cette liste
        //   (connu ou futur) ne peut jamais produire ce titre, quel que soit son nom.
        $bannerTitle = $langs->trans("LicenseExpiredWarning");
        // Story licence-gate-des-ecritures-sortantes (AC9) : ce message par défaut n'est utilisé
        // QUE si le serveur n'envoie pas `warning_message` (site pas encore à jour) — sinon, c'est
        // le serveur qui fait foi, comme pour `action` ci-dessus. Tant que sync_stops_at n'est pas
        // dépassée, "la synchronisation continue" reste vrai (AC2) : ne PAS basculer avant. Utilise
        // le parsing non signé de doli2shopGetSyncStopDeadline() — suffisant ici (affichage
        // seulement, jamais une décision de blocage, qui elle passe par
        // doli2shopGetVerifiedSyncStopDeadline() dans le gate réel).
        $syncStopDeadlineForWording = doli2shopGetSyncStopDeadline($licenseStatus);
        $defaultExpiredMessage = ($syncStopDeadlineForWording !== null && time() >= $syncStopDeadlineForWording)
            ? $langs->trans("SyncStoppedByLicenseDescription")
            : $langs->trans("LicenseExpiredDegradedMode");
        $bannerMessage = $licenseStatus['warning_message'] ?? $defaultExpiredMessage;
        $actionUrl = $licenseStatus['renewal_url'] ?? 'https://doli2shop.ptitetete.org/shopify-app/';
        $actionLabel = $langs->trans("RenewNow");
    } else {
        // AC1 : statut inconnu de la liste blanche — `api_error`, `parse_error` (notre serveur
        // n'a pas répondu, ou a répondu de façon inexploitable), ou tout statut qu'un futur
        // déploiement du site introduirait sans qu'on l'ait prévu ici. On ne sait pas ce que ce
        // statut signifie : le bandeau ne doit donc RIEN affirmer sur l'état de la licence — ni
        // "expirée", ni "valide". Message neutre, qui rassure sur le fond (AC4 : le mode dégradé,
        // lui, n'est pas touché ici).
        $bannerTitle = $langs->trans("LicenseCheckUnavailableWarning");
        $bannerMessage = $langs->trans("LicenseCheckUnavailableDescription");
        $actionUrl = dol_buildpath('/doli2shop/admin/shopify_license.php', 1);
        $actionLabel = $langs->trans("CheckNow");
    }

    print '<div class="warning" style="background: #fff3cd; border: 1px solid #ffc107; border-radius: 4px; padding: 15px; margin-bottom: 15px; display: flex; align-items: center; gap: 15px;">';
    print '<span style="font-size: 24px;">⚠️</span>';
    print '<div style="flex: 1;">';
    print '<strong style="color: #856404;">' . dol_escape_htmltag($bannerTitle) . '</strong><br>';
    print '<span style="color: #856404;">' . dol_escape_htmltag($bannerMessage) . '</span>';
    print '</div>';
    print '<a href="' . htmlspecialchars($actionUrl) . '" target="_blank" class="button" style="background: #ffc107; color: #212529; padding: 8px 16px; border-radius: 4px; text-decoration: none; font-weight: bold;">';
    print dol_escape_htmltag($actionLabel);
    print '</a>';
    print '</div>';

    // AC3-bis : alerte de période de grâce, affichée UNIQUEMENT tant que le serveur transmet
    // une date d'arrêt exploitable (cf. doli2shopGetSyncStopDeadline() pour le contrat exact).
    $syncStopDeadline = doli2shopGetSyncStopDeadline($licenseStatus);
    if ($syncStopDeadline !== null) {
        $formattedDeadline = dol_print_date($syncStopDeadline, 'day');
        $renewalUrl = $licenseStatus['renewal_url'] ?? 'https://doli2shop.ptitetete.org/shopify-app/';

        print '<div class="warning" style="background: #f8d7da; border: 1px solid #dc3545; border-radius: 4px; padding: 15px; margin-bottom: 15px; display: flex; align-items: center; gap: 15px;">';
        print '<span style="font-size: 24px;">⏳</span>';
        print '<div style="flex: 1;">';
        print '<strong style="color: #721c24;">' . dol_escape_htmltag($langs->trans("LicenseGracePeriodWarningTitle")) . '</strong><br>';
        print '<span style="color: #721c24;">' . dol_escape_htmltag($langs->trans("LicenseGracePeriodWarningDescription", $formattedDeadline)) . '</span>';
        print '</div>';
        print '<a href="' . htmlspecialchars($renewalUrl) . '" target="_blank" class="button" style="background: #dc3545; color: #fff; padding: 8px 16px; border-radius: 4px; text-decoration: none; font-weight: bold;">';
        print dol_escape_htmltag($langs->trans("RenewNow"));
        print '</a>';
        print '</div>';
    }
}

/**
 * Vérifie si le support est disponible (licence active)
 * v2.1.8 - Mode dégradé
 *
 * @return bool True si le support est disponible
 */
function doli2shopCanAccessSupport()
{
    $licenseStatus = doli2shopGetLicenseStatus();
    return !empty($licenseStatus['can_support']);
}

/**
 * Mask an email address for GDPR-compliant logging (Story 7.3 AC3, FR32, NFR-S7)
 *
 * Returns "***@domain.com" to preserve domain for debugging while hiding PII.
 *
 * @param  string $email Email address to mask
 * @return string Masked email (e.g., "***@domain.com") or "***@***" if invalid
 */
function doli2shop_mask_email($email)
{
    if (empty($email) || strpos($email, '@') === false) {
        return '***@***';
    }
    // Use strrpos to handle emails with multiple @ (e.g., "user@internal@domain.com")
    $atPos = strrpos($email, '@');
    $domain = substr($email, $atPos + 1);
    if (empty($domain)) {
        return '***@***';
    }
    return '***@' . $domain;
}

/**
 * Mask a person name for GDPR-compliant logging (Story 7.3 AC3, FR32, NFR-S7)
 *
 * Returns first character + "***" to preserve initial for debugging while hiding PII.
 *
 * @param  string $name Name to mask
 * @return string Masked name (e.g., "J***") or "***" if empty
 */
function doli2shop_mask_name($name)
{
    if (empty($name) || mb_strlen($name) <= 1) {
        return '***';
    }
    return mb_substr($name, 0, 1) . '***';
}

/**
 * Mask a phone number for GDPR-compliant logging (Story 66-6, AC12).
 *
 * Garde uniquement les 2 derniers chiffres : "06 12 34 56 78" -> "******78". Un numéro sans
 * chiffre (ou vide) devient "***". Jamais l'indicatif pays ni le début du numéro.
 *
 * @param  string $phone Numéro brut
 * @return string Numéro masqué
 * @since  2.6.1
 */
function doli2shop_mask_phone($phone)
{
    $digits = preg_replace('/\D+/', '', (string) $phone);
    if ($digits === null || strlen($digits) < 3) {
        return '***';
    }
    return str_repeat('*', strlen($digits) - 2) . substr($digits, -2);
}

/**
 * Table bornée des indicatifs téléphoniques gérés par doli2shop_normalize_phone() (Story 66-6).
 * Pas de libphonenumber (paquet DoliStore contraint < 2 Mo) : 19 pays, indicatif et présence d'un
 * zéro de tronc national (ce zéro disparaît en format international : 06... -> +33 6...).
 * L'Italie conserve son zéro (il fait partie du numéro).
 *
 * @return array<string,array{0:string,1:bool}> code pays ISO -> [indicatif, zéro de tronc]
 * @since  2.6.1
 */
function doli2shop_phone_country_table()
{
    return array(
        'FR' => array('33', true),  'BE' => array('32', true),  'CH' => array('41', true),
        'LU' => array('352', false), 'DE' => array('49', true),  'ES' => array('34', false),
        'IT' => array('39', false), 'NL' => array('31', true),  'PT' => array('351', false),
        'GB' => array('44', true),  'IE' => array('353', true), 'AT' => array('43', true),
        'US' => array('1', false),  'CA' => array('1', false),  'PL' => array('48', false),
        'DK' => array('45', false), 'SE' => array('46', true),  'NO' => array('47', false),
        'FI' => array('358', true),
    );
}

/**
 * Normalise un numéro de téléphone en clé de comparaison de type E.164 (Story 66-6, AC6).
 *
 * Retire espaces, points, tirets, parenthèses, barres. "+33 6 12 34 56 78", "0033612345678" et
 * "06 12 34 56 78" (pays FR) donnent la même clé "+33612345678". Un numéro national dont le pays
 * est inconnu (absent de la table), ou trop court pour être fiable, donne '' = NON COMPARABLE :
 * l'appelant ne rapproche alors RIEN (en cas de doute, on crée un tiers, jamais un faux rattachement).
 * Un numéro international d'indicatif hors table est comparé tel quel (chiffres seuls).
 *
 * @param  string $raw           Numéro brut (texte libre)
 * @param  string $countryCodeV2 Code pays ISO 3166-1 alpha-2 du client (sert aux numéros nationaux)
 * @return string Clé "+<indicatif><numéro national>" ou '' si non comparable
 * @since  2.6.1
 */
function doli2shop_normalize_phone($raw, $countryCodeV2 = '')
{
    $raw = trim((string) $raw);
    if ($raw === '') {
        return '';
    }
    $hasPlus = (strpos($raw, '+') === 0);
    $digits = preg_replace('/\D+/', '', $raw);
    if ($digits === null || $digits === '') {
        return '';
    }
    $international = $hasPlus;
    if (!$hasPlus && strpos($digits, '00') === 0) {
        $international = true;
        $digits = substr($digits, 2);
    }

    $table = doli2shop_phone_country_table();

    if ($international) {
        $dial = '';
        foreach (array(3, 2, 1) as $len) {
            $candidate = substr($digits, 0, $len);
            foreach ($table as $entry) {
                if ($entry[0] === $candidate) {
                    $dial = $candidate;
                    break 2;
                }
            }
        }
        if ($dial === '') {
            return (strlen($digits) >= 8) ? '+' . $digits : '';
        }
        $national = substr($digits, strlen($dial));
        $trunk = false;
        foreach ($table as $entry) {
            if ($entry[0] === $dial && $entry[1]) {
                $trunk = true;
            }
        }
        if ($trunk && strpos($national, '0') === 0) {
            $national = substr($national, 1);
        }
    } else {
        $country = strtoupper(trim((string) $countryCodeV2));
        if ($country === '' || !isset($table[$country])) {
            return '';
        }
        $dial = $table[$country][0];
        $national = $digits;
        if ($table[$country][1] && strpos($national, '0') === 0) {
            $national = substr($national, 1);
        }
    }

    if (strlen($national) < 6) {
        return '';
    }
    return '+' . $dial . $national;
}

/**
 * Suffixe de chiffres (9 derniers) d'une clé téléphone, pour le préfiltre SQL `LIKE '%…'` (AC6).
 *
 * @param  string $phoneKey Clé issue de doli2shop_normalize_phone()
 * @return string Chiffres uniquement ('' si la clé est vide)
 * @since  2.6.1
 */
function doli2shop_phone_sql_suffix($phoneKey)
{
    $digits = preg_replace('/\D+/', '', (string) $phoneKey);
    if ($digits === null || $digits === '') {
        return '';
    }
    return substr($digits, -9);
}

/**
 * Normalise un texte (nom, adresse) pour comparaison : minuscules, sans accents, hors lettres et
 * chiffres remplacés par des espaces, espaces unifiés (Story 66-6, R3/R4).
 *
 * @param  string $text Texte brut
 * @return string Texte normalisé
 * @since  2.6.1
 */
function doli2shop_fold_text($text)
{
    $text = (string) $text;
    $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    $text = strtr($text, array(
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae',
        'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i',
        'î' => 'i', 'ï' => 'i', 'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o',
        'ö' => 'o', 'ø' => 'o', 'œ' => 'oe', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
        'ý' => 'y', 'ÿ' => 'y', 'ß' => 'ss',
    ));
    $text = preg_replace('/[^a-z0-9]+/', ' ', $text);
    return trim((string) $text);
}

/**
 * Normalise un nom de personne ou de société : doli2shop_fold_text() sans les civilités
 * (madame, mme, monsieur, mr, mlle, ms, mrs...) — Story 66-6, R3.
 *
 * @param  string $name Nom brut
 * @return string Nom normalisé ('' s'il ne reste que des civilités)
 * @since  2.6.1
 */
function doli2shop_normalize_person_name($name)
{
    $civilities = array('madame', 'mme', 'monsieur', 'mr', 'm', 'mademoiselle', 'mlle', 'ms', 'mrs', 'mister', 'miss');
    $tokens = array();
    foreach (explode(' ', doli2shop_fold_text($name)) as $token) {
        if ($token !== '' && !in_array($token, $civilities, true)) {
            $tokens[] = $token;
        }
    }
    return implode(' ', $tokens);
}

/**
 * Deux noms sont-ils compatibles ? Égalité après normalisation, OU l'un contient l'autre en
 * mots entiers ("martin" dans "alice martin" ; "martinez" n'est PAS dans "martin") — Story 66-6, R3.
 * Un nom normalisé de moins de 2 caractères n'est jamais compatible (en cas de doute, créer).
 *
 * @param  string $nameA Premier nom (brut)
 * @param  string $nameB Second nom (brut)
 * @return bool
 * @since  2.6.1
 */
function doli2shop_person_names_compatible($nameA, $nameB)
{
    $a = doli2shop_normalize_person_name($nameA);
    $b = doli2shop_normalize_person_name($nameB);
    if (strlen($a) < 2 || strlen($b) < 2) {
        return false;
    }
    if ($a === $b) {
        return true;
    }
    return strpos(' ' . $a . ' ', ' ' . $b . ' ') !== false
        || strpos(' ' . $b . ' ', ' ' . $a . ' ') !== false;
}

/**
 * Le nom libre d'un tiers (societe.nom) désigne-t-il cette personne ? (Story 66-6, R3 durci — review 4 couches M1)
 *
 * Le nom de famille ET le prénom doivent TOUS DEUX se trouver dans le nom du tiers comme mots entiers,
 * dans n'importe quel ordre ("Martin Alice" convient à Alice Martin ; "Martin Dupont" NE convient PAS à
 * Alice Martin : le prénom manque). Si le prénom ou le nom de famille n'est pas connu côté Shopify, la
 * réponse est false : en cas de doute, on crée un tiers plutôt que de rattacher.
 *
 * @param  string $firstName     Prénom Shopify
 * @param  string $lastName      Nom de famille Shopify
 * @param  string $candidateName Nom du tiers candidat (texte libre)
 * @return bool
 * @since  2.6.1
 */
function doli2shop_person_matches_thirdparty_name($firstName, $lastName, $candidateName)
{
    $first = doli2shop_normalize_person_name($firstName);
    $last = doli2shop_normalize_person_name($lastName);
    $candidate = ' ' . doli2shop_normalize_person_name($candidateName) . ' ';
    if ($first === '' || $last === '' || trim($candidate) === '') {
        return false;
    }
    foreach (array_merge(explode(' ', $first), explode(' ', $last)) as $word) {
        if (strpos($candidate, ' ' . $word . ' ') === false) {
            return false;
        }
    }
    return true;
}

/**
 * Égalité stricte de deux noms après normalisation, indépendante de l'ordre des mots
 * ("Alice Martin" == "Martin Alice") — Story 66-6, R4 (le nom doit COÏNCIDER, pas seulement contenir).
 *
 * @param  string $nameA Premier nom (brut)
 * @param  string $nameB Second nom (brut)
 * @return bool
 * @since  2.6.1
 */
function doli2shop_person_names_equal($nameA, $nameB)
{
    $a = explode(' ', doli2shop_normalize_person_name($nameA));
    $b = explode(' ', doli2shop_normalize_person_name($nameB));
    sort($a);
    sort($b);
    $a = trim(implode(' ', $a));
    $b = trim(implode(' ', $b));
    return $a !== '' && $a === $b;
}

/**
 * Récupère le statut courant d'un objet Dolibarr lié à un event webhook (Story 38.2).
 *
 * Requête légère sur la PK de la table métier (filtrée par entité), pour afficher
 * dans la liste webhook_events si l'objet créé est toujours présent et dans quel état.
 * N+1 acceptable (25-100 lignes, lookup sur PK indexée). Produits exclus (pas de
 * statut pertinent) → retourne null.
 *
 * @param  DoliDB $db         Connexion base
 * @param  string $objectType Type d'objet : commande|facture|shipping
 * @param  int    $objectId   Rowid de l'objet
 * @return array|null  ['label' => string, 'color' => string] ou null si non pertinent ;
 *                     ['label' => trans('WebhookObjectStatusDeleted'), ...] si introuvable
 */
function doli2shop_get_object_status_label($db, $objectType, $objectId)
{
    global $langs, $conf;

    $objectId = (int) $objectId;
    if ($objectId <= 0) {
        return null;
    }

    $deleted = array('label' => $langs->trans('WebhookObjectStatusDeleted'), 'color' => '#999999');

    if ($objectType === 'commande') {
        $sql = "SELECT fk_statut FROM ".MAIN_DB_PREFIX."commande"
            ." WHERE rowid = ".$objectId." AND entity = ".((int) $conf->entity);
        $res = $db->query($sql);
        if (!$res) {
            return null;
        }
        $obj = $db->fetch_object($res);
        $db->free($res);
        if (!$obj) {
            return $deleted;
        }
        switch ((int) $obj->fk_statut) {
            case -1: return array('label' => $langs->trans('WebhookObjStatusCanceled'), 'color' => '#dc3545');
            case 0:  return array('label' => $langs->trans('WebhookObjStatusDraft'), 'color' => '#999999');
            // Aplat assombri (#02807E) et non le turquoise de charte #029E9C : ce badge pose du
            // texte BLANC (admin/webhook_events.php), et blanc sur #029E9C ne vaut que 3,29:1 —
            // sous le seuil de 4,5:1 exige pour un libelle de 11px. #02807E conserve la teinte et
            // remonte a 4,78:1. Regle de charte du 17/09 : les couleurs de charte sont des
            // couleurs d'APLAT, et un aplat qui porte du texte doit etre choisi pour ce texte.
            case 1:  return array('label' => $langs->trans('WebhookObjStatusValidated'), 'color' => '#02807E');
            case 2:  return array('label' => $langs->trans('WebhookObjStatusShipping'), 'color' => '#f0ad4e');
            case 3:  return array('label' => $langs->trans('WebhookObjStatusClosed'), 'color' => '#28a745');
            default: return array('label' => '#'.(int) $obj->fk_statut, 'color' => '#999999');
        }
    }

    if ($objectType === 'facture') {
        $sql = "SELECT fk_statut, paye FROM ".MAIN_DB_PREFIX."facture"
            ." WHERE rowid = ".$objectId." AND entity = ".((int) $conf->entity);
        $res = $db->query($sql);
        if (!$res) {
            return null;
        }
        $obj = $db->fetch_object($res);
        $db->free($res);
        if (!$obj) {
            return $deleted;
        }
        $statut = (int) $obj->fk_statut;
        if ($statut == 0) {
            return array('label' => $langs->trans('WebhookObjStatusDraft'), 'color' => '#999999');
        }
        if ($statut == 1) {
            return (!empty($obj->paye))
                ? array('label' => $langs->trans('WebhookObjStatusPaid'), 'color' => '#28a745')
                : array('label' => $langs->trans('WebhookObjStatusUnpaid'), 'color' => '#f0ad4e');
        }
        if ($statut == 2 || $statut == 3) {
            return array('label' => $langs->trans('WebhookObjStatusCanceled'), 'color' => '#dc3545');
        }
        return array('label' => '#'.$statut, 'color' => '#999999');
    }

    if ($objectType === 'shipping') {
        $sql = "SELECT fk_statut FROM ".MAIN_DB_PREFIX."expedition"
            ." WHERE rowid = ".$objectId." AND entity = ".((int) $conf->entity);
        $res = $db->query($sql);
        if (!$res) {
            return null;
        }
        $obj = $db->fetch_object($res);
        $db->free($res);
        if (!$obj) {
            return $deleted;
        }
        switch ((int) $obj->fk_statut) {
            case 0:  return array('label' => $langs->trans('WebhookObjStatusDraft'), 'color' => '#999999');
            case 1:  return array('label' => $langs->trans('WebhookObjStatusValidated'), 'color' => '#02807E');
            case 2:  return array('label' => $langs->trans('WebhookObjStatusClosed'), 'color' => '#28a745');
            case -1: return array('label' => $langs->trans('WebhookObjStatusCanceled'), 'color' => '#dc3545');
            default: return array('label' => '#'.(int) $obj->fk_statut, 'color' => '#999999');
        }
    }

    // product ou type inconnu : pas de statut pertinent
    return null;
}

/**
 * Story 68-3 : construit le tableau `$data` de `StoreService::update()` pour UNE section de la fiche
 * boutique (admin/stores.php), à partir du POST. Fonction PURE (aucun accès à $_POST, GETPOST ou
 * la base) pour être testable de bout en bout.
 *
 * Règle de classe : chaque formulaire a SA section, et au sein d'une section un champ n'est écrit
 * que si sa CLÉ est présente dans `$post` (`array_key_exists`, jamais une lecture de valeur qui
 * confond « absent » et « 0 »). Une clé présente à ''/0 = effacement volontaire (NULL). Une section
 * inconnue ou vide ne produit rien (le handler refuse alors l'écriture).
 *
 * Sections : `connection` (label non vide, active — poste toujours 0|1 via un champ caché ; absent = non touché), `shipping`
 * (location_id), `categories_product` (fk_categorie seul), `categories_documents`
 * (fk_categorie_order/invoice/proposal, chacun seulement s'il est posté : le formulaire n'expose pas
 * le devis quand Categorie::TYPE_PROPOSAL n'existe pas, Dolibarr < oct. 2025).
 *
 * Les champs texte (`label`, `location_id`) doivent avoir été assainis par l'appelant (GETPOST).
 *
 * @param  string $section Valeur de `update_section`
 * @param  array  $post    Données postées (clé => valeur)
 * @return array           Données pour StoreService::update() (vide si rien à écrire)
 * @since  2.6.1
 */
function doli2shopBuildStoreUpdateData($section, array $post)
{
    $data = array();

    // Entier de pointeur catégorie : > 0 = valeur, sinon NULL (effacement). Une valeur non scalaire
    // (tableau forgé) est traitée comme ABSENTE : on n'efface pas sur une entrée incohérente.
    $addPointer = function ($column) use (&$data, $post) {
        if (!array_key_exists($column, $post) || !is_scalar($post[$column])) {
            return;
        }
        $value = (int) $post[$column];
        $data[$column] = $value > 0 ? $value : null;
    };

    if ($section === 'connection') {
        // Un libellé vide est ignoré (jamais écrit, donc jamais de renommage des catégories)
        if (array_key_exists('label', $post) && is_scalar($post['label']) && trim((string) $post['label']) !== '') {
            $data['label'] = (string) $post['label'];
        }
        // Le formulaire poste toujours `active` (champ caché 0 avant la case) : clé absente = non touché
        if (array_key_exists('active', $post) && is_scalar($post['active'])) {
            $data['active'] = (int) $post['active'] ? 1 : 0;
        }
    } elseif ($section === 'shipping') {
        if (array_key_exists('location_id', $post) && is_scalar($post['location_id'])) {
            $data['location_id'] = (string) $post['location_id'];
        }
    } elseif ($section === 'categories_product') {
        $addPointer('fk_categorie');
    } elseif ($section === 'categories_documents') {
        $addPointer('fk_categorie_order');
        $addPointer('fk_categorie_invoice');
        $addPointer('fk_categorie_proposal');
    }

    return $data;
}

/**
 * Story 68-3 : traitement COMPLET de l'enregistrement d'une section de la fiche boutique (lecture du
 * POST -> données -> UPDATE via StoreService -> journal). Le handler d'admin/stores.php n'en est
 * qu'un appel mince ; la chaîne entière est testable sur SQL capturé.
 *
 * @param  StoreService $storeService Service boutiques (entity courante)
 * @param  int          $dolibarrStoreId Rowid de la boutique
 * @param  string       $section      Valeur de `update_section`
 * @param  array        $post         Données postées (champs texte déjà assainis par l'appelant)
 * @return array                      ['data' => array, 'oldStore' => object|null, 'result' => int, 'renameCategories' => bool]
 *                                    result = -1 sans appel au service si rien à écrire
 * @since  2.6.1
 */
function doli2shopApplyStoreSectionUpdate($storeService, $dolibarrStoreId, $section, array $post)
{
    $data = doli2shopBuildStoreUpdateData($section, $post);
    if (empty($data)) {
        return array('data' => array(), 'oldStore' => null, 'result' => -1, 'renameCategories' => false);
    }

    // Ancien état capturé AVANT l'update (renommage de catégories, journal)
    $oldStore = $storeService->fetch((int) $dolibarrStoreId);
    $result = $storeService->update((int) $dolibarrStoreId, $data);

    if ($result >= 0 && ($section === 'categories_product' || $section === 'categories_documents')) {
        doli2shopLogStoreCategoryPointerChange($oldStore, $data, (int) $dolibarrStoreId);
    }

    // Renommage des catégories (Story 49-5) : seulement si le libellé a réellement changé
    $renameCategories = $result >= 0 && $section === 'connection' && isset($data['label'])
        && $oldStore !== null && $data['label'] !== (string) $oldStore->label;

    return array('data' => $data, 'oldStore' => $oldStore, 'result' => $result, 'renameCategories' => $renameCategories);
}

/**
 * Story 68-3 : sous-onglet de la fiche boutique où revenir après l'enregistrement d'une section.
 * Les deux sections catégories vivent dans le sous-onglet `categories` ; toute section sans entrée
 * retombe sur `connection`.
 *
 * @param  string $section Valeur de `update_section`
 * @return string          connection|categories|shipping
 * @since  2.6.1
 */
function doli2shopStoreSectionToSubtab($section)
{
    $map = array(
        'connection'           => 'connection',
        'shipping'             => 'shipping',
        'categories_product'   => 'categories',
        'categories_documents' => 'categories',
    );
    return isset($map[$section]) ? $map[$section] : 'connection';
}

/**
 * Story 68-3 : journalise (LOG_INFO) les anciennes et nouvelles valeurs des pointeurs catégorie
 * touchés par une écriture de la section catégories — le passé n'était pas reconstituable faute de
 * trace. Seuls des identifiants de catégorie sont écrits (aucune donnée sensible). Jamais bloquant :
 * toute erreur est avalée.
 *
 * @param  object|null $oldStore  Boutique AVANT l'écriture (null si introuvable)
 * @param  array       $data      Données envoyées à StoreService::update()
 * @param  int         $dolibarrStoreId Rowid de la boutique
 * @return void
 * @since  2.6.1
 */
function doli2shopLogStoreCategoryPointerChange($oldStore, array $data, $dolibarrStoreId)
{
    try {
        $parts = array();
        foreach (array('fk_categorie', 'fk_categorie_order', 'fk_categorie_invoice', 'fk_categorie_proposal') as $column) {
            if (!array_key_exists($column, $data)) {
                continue;
            }
            $old = ($oldStore !== null && isset($oldStore->$column)) ? (int) $oldStore->$column : null;
            $new = $data[$column] !== null ? (int) $data[$column] : null;
            $parts[] = $column . ': ' . ($old === null ? 'NULL' : $old) . ' -> ' . ($new === null ? 'NULL' : $new);
        }
        if (empty($parts)) {
            return;
        }
        dol_syslog('doli2shopLogStoreCategoryPointerChange - store_id=' . (int) $dolibarrStoreId . ' ' . implode(', ', $parts), LOG_INFO);
    } catch (\Throwable $e) {
        // jamais bloquant
    }
}

/**
 * Renomme les catégories Dolibarr liées à une boutique suite à un changement de libellé (Story 49-5).
 *
 * Pour chaque type commande/facture/devis, si la catégorie existe ET commence par 'Doli2Shop - ',
 * le label est reconstruit via StoreCategoryHelper::buildCategoryLabel() et mis à jour.
 * Non bloquant : les erreurs sont loguées en WARNING mais n'interrompent pas le traitement.
 *
 * La catégorie produit (fk_categorie) n'est PAS renommée automatiquement (risque collision).
 *
 * @param  DoliDB $db       Connexion base de données
 * @param  object $store    Objet boutique (avec fk_categorie_order/invoice/proposal)
 * @param  string $newLabel Nouveau libellé de la boutique
 * @return int              Nombre de catégories effectivement renommées
 * @since  2.3.9
 */
function doli2shopRenameStoreCategories($db, $store, $newLabel)
{
    global $user, $conf;

    // Inclure les classes nécessaires
    if (!class_exists('StoreCategoryHelper')) {
        require_once dirname(__FILE__) . '/../class/storecategoryhelper.class.php';
    }
    if (!class_exists('Categorie')) {
        dol_include_once('/categories/class/categorie.class.php');
    }

    $typesMap = array(
        'order'   => 'fk_categorie_order',
        'invoice' => 'fk_categorie_invoice',
        'propal'  => 'fk_categorie_proposal',
    );

    $renamed = 0;

    foreach ($typesMap as $type => $col) {
        $catId = isset($store->{$col}) ? (int) $store->{$col} : 0;
        if ($catId <= 0) {
            continue;
        }

        $cat = new Categorie($db);
        if ($cat->fetch($catId) <= 0) {
            dol_syslog("doli2shopRenameStoreCategories - catégorie id=" . $catId . " type=" . $type . " introuvable, skip", LOG_WARNING);
            continue;
        }

        // Garde anti-renommage : ne renommer QUE les catégories créées par Doli2Shop
        if (strpos($cat->label, 'Doli2Shop - ') !== 0) {
            dol_syslog("doli2shopRenameStoreCategories - catégorie id=" . $catId . " '" . $cat->label . "' ne commence pas par 'Doli2Shop - ', skip (catégorie réassignée manuellement)", LOG_WARNING);
            continue;
        }

        $newCatLabel = StoreCategoryHelper::buildCategoryLabel($newLabel, $type);
        $cat->label  = $newCatLabel;

        if ($cat->update($user) >= 0) {
            $renamed++;
            dol_syslog("doli2shopRenameStoreCategories - catégorie id=" . $catId . " renommée en '" . $newCatLabel . "'", LOG_INFO);
        } else {
            dol_syslog("doli2shopRenameStoreCategories - échec update catégorie id=" . $catId . " : " . $db->lasterror(), LOG_WARNING);
        }
    }

    return $renamed;
}

/**
 * Liste des CRONs attendus du module avec leurs paramètres (Story 46.2 / 37.1).
 *
 * Source unique partagée entre le diagnostic (admin/diagnostic.php) et le wizard
 * de vérification (admin/setup_verification.php). Déplacée ici en v2.3.0 pour
 * réutilisation sans duplication.
 *
 * @return array<string,array> Clé = nom court de la classe CRON, valeur = paramètres
 * @since 2.3.0
 */
if (!function_exists('getAllExpectedCrons')) {
    function getAllExpectedCrons()
    {
        return array(
            'ImportProductsCron' => array(
                'label' => 'Doli2ShopProductsExport',
                'classesname' => '/doli2shop/class/importproductscron.class.php',
                'methodename' => 'executeCron',
                'parameters' => '',
                'comment' => 'Doli2ShopProductsExportDesc',
                'frequency' => 60,
                'unitfrequency' => 60,
                'priority' => 50
            ),
            'ShopifyHistoricalImportCron' => array(
                'label' => 'Doli2ShopOrdersHistoricalImport',
                'classesname' => '/doli2shop/class/shopifyhistoricalimportcron.class.php',
                'methodename' => 'executeCron',
                'parameters' => '',
                'comment' => 'Doli2ShopOrdersHistoricalImportDesc',
                'frequency' => 30,
                'unitfrequency' => 60,
                'priority' => 50
            ),
            'ShopifyHistoricalImportCleanupCron' => array(
                'label' => 'Doli2ShopHistoricalCleanup',
                'classesname' => '/doli2shop/class/shopifyhistoricalimportcleanupcron.class.php',
                'methodename' => 'executeCron',
                'parameters' => '',
                'comment' => 'Doli2ShopHistoricalCleanupDesc',
                'frequency' => 60,
                'unitfrequency' => 60,
                'priority' => 90
            ),
            'ShopifyProductImportCron' => array(
                'label' => 'Doli2ShopProductsImport',
                'classesname' => '/doli2shop/class/shopifyproductimportcron.class.php',
                'methodename' => 'run',
                'parameters' => '50',
                'comment' => 'Doli2ShopProductsImportDesc',
                'frequency' => 30,
                'unitfrequency' => 60,
                'priority' => 50
            ),
            'WebhookProcessCron' => array(
                'label' => 'Doli2ShopWebhookProcess',
                'classesname' => '/doli2shop/class/webhookprocesscron.class.php',
                'methodename' => 'run',
                'parameters' => '',
                'comment' => 'Doli2ShopWebhookProcessDesc',
                'frequency' => 5,
                'unitfrequency' => 60,
                'priority' => 50
            ),
            'Doli2ShopHeartbeatCron' => array(
                'label' => 'Doli2ShopHeartbeat',
                'classesname' => '/doli2shop/class/doli2shopheartbeatcron.class.php',
                'methodename' => 'run_heartbeat',
                'parameters' => '',
                'comment' => 'Doli2ShopHeartbeatDesc',
                'frequency' => 1,
                'unitfrequency' => 86400,
                'priority' => 90
            )
        );
    }
}

/**
 * Vérifie que TOUTES les colonnes attendues de `llx_doli2shop_stores` existent réellement
 * en base (hotfix 2.4.5 — « Échec de l'enregistrement des credentials »).
 *
 * Détecte une migration SQL non rejouée (mise à jour du module par simple COPIE de fichiers,
 * sans désactivation/réactivation — cas courant en clientèle) AVANT qu'elle ne produise un
 * échec incompréhensible (ex. `Unknown column 'token_expires_at'...` lors d'un INSERT/UPDATE
 * sur `StoreService::create()`/`update()`).
 *
 * ⚠️ NE PAS confondre avec `VerificationWizard::checkMigrations()` /
 * `ConfigurationMigrator::isMigrationNeeded()` : ceux-ci détectent une migration de
 * CONFIGURATION (table `llx_doli2shop_storedetails` → constantes Dolibarr), sans rapport
 * avec des colonnes SQL manquantes sur `llx_doli2shop_stores`. Faux amis, à ne pas réutiliser
 * pour ce contrôle.
 *
 * Appelée depuis 3 emplacements (Validate 2026-07-27, correction #3) :
 * - `admin/oauth_receive.php` sur échec de l'enregistrement des credentials ;
 * - `admin/health.php::checkTables()` ;
 * - `admin/diagnostic.php::checkTables()` (parité volontaire des deux copies, Story 49-6).
 * `admin/setup_verification.php` n'est volontairement PAS ciblé : ce n'est plus qu'un
 * `header('Location: health.php')` depuis la Story 49-6 (cibler ce fichier serait un no-op).
 *
 * @param  DoliDB $db Connexion base de données
 * @return array{status:string,missing:string[]} `status` vaut `complete` (rien à signaler),
 *                    `incomplete` (migration partielle : `missing` liste les colonnes absentes),
 *                    `absent` (la table n'existe pas du tout) ou `unknown` (le contrôle lui-même
 *                    n'a pas pu s'exécuter — surtout ne PAS l'assimiler à `complete`).
 * @since  2.4.5
 */
function doli2shopCheckStoresTableSchema($db): array
{
    // Colonnes attendues = miroir exact de sql/llx_doli2shop_stores.sql (création + migrations
    // ADD COLUMN successives : token_expires_at/refresh_token/token_reconnect_required en 2.4.0/2.4.1,
    // fk_categorie_proposal en 48-2, serial_number en 49-12, etc.)
    $expectedColumns = array(
        'rowid', 'entity', 'label', 'shop_domain', 'access_token', 'api_key', 'api_secret',
        'location_id', 'fk_categorie', 'fk_categorie_order', 'fk_categorie_invoice',
        'fk_categorie_proposal', 'is_default', 'default_key', 'active', 'license_status',
        'license_checked', 'serial_number', 'token_expires_at', 'refresh_token',
        'token_reconnect_required', 'datec', 'tms',
    );

    $sql  = 'SELECT COLUMN_NAME FROM information_schema.COLUMNS';
    $sql .= " WHERE TABLE_SCHEMA = DATABASE()";
    $sql .= " AND TABLE_NAME = '" . $db->escape(MAIN_DB_PREFIX . 'doli2shop_stores') . "'";

    $result = $db->query($sql);
    if (!$result) {
        // Erreur SQL sur le contrôle LUI-MÊME (pas sur le schéma) : état INDÉTERMINÉ. Review
        // 3 couches (MEDIUM) : retourner « complet » ici afficherait un faux vert « Complet » sur
        // les pages de diagnostic alors que rien n'a pu être vérifié — précisément le travers
        // (échec muet) que ce hotfix corrige. On distingue donc explicitement cet état.
        dol_syslog('doli2shopCheckStoresTableSchema() - Erreur requête information_schema: ' . $db->lasterror(), LOG_WARNING);
        return array('status' => 'unknown', 'missing' => array());
    }

    // Comparaison insensible à la casse : MySQL/MariaDB traitent les noms de colonnes sans égard
    // à la casse, une colonne recréée à la main en `Token_Expires_At` ne doit pas être signalée
    // manquante (review 3 couches, LOW).
    $existingColumns = array();
    while ($row = $db->fetch_object($result)) {
        $existingColumns[] = strtolower($row->COLUMN_NAME);
    }

    // Aucune colonne remontée = la table n'existe pas du tout (une table réelle a toujours au
    // moins une colonne). Review 3 couches (MEDIUM) : ne pas annoncer « 23 colonnes manquantes »
    // sur une install où la table n'a simplement jamais été créée — le diagnostic serait exact
    // mais illisible, et la cause (table absente) est différente d'une migration partielle.
    if (empty($existingColumns)) {
        return array('status' => 'absent', 'missing' => $expectedColumns);
    }

    $missing = array_values(array_diff($expectedColumns, $existingColumns));

    return array(
        'status'  => empty($missing) ? 'complete' : 'incomplete',
        'missing' => $missing,
    );
}

/**
 * Définitions DDL des colonnes de `llx_doli2shop_stores` qu'une réparation automatique sait
 * ajouter par `ALTER TABLE … ADD COLUMN` (story « migration-ne-comble-jamais-une-table-incomplete »).
 *
 * Miroir des colonnes de `sql/llx_doli2shop_stores.sql`, à l'EXCEPTION volontaire des 4 colonnes
 * d'identité (`rowid`, `entity`, `label`, `shop_domain`) : celles-ci sont présentes
 * dans TOUTE version historique du `CREATE TABLE` (y compris la plus ancienne, 13 colonnes de
 * `sql/update_2.3.0_2.3.1.sql`), et certaines (`label`, `shop_domain`) sont `NOT NULL` SANS
 * défaut — un `ADD COLUMN` à l'aveugle sur une table déjà peuplée serait risqué (AC5, aucune perte
 * de données). Une table où l'une de ces 4 colonnes manquerait réellement est structurellement
 * hors du périmètre de cette réparation (cf. `doli2shopRepairStoresTableSchema()`, branche
 * "non couverte").
 *
 * ⚠️ Test de non-divergence : `test/unit/StoresTableSchemaSingleSourceOfTruthTest.php` compare
 * cette liste (+ les 4 colonnes d'identité) à `sql/llx_doli2shop_stores.sql` ET à
 * `doli2shopCheckStoresTableSchema()` — toute colonne ajoutée à l'un sans l'autre fait échouer ce
 * test (AC3).
 *
 * ⚠️ `default_key` (story doublon-is-default-boutiques-non-empeche) est une colonne GÉNÉRÉE
 * dépendant de `is_default`/`entity` : son `ADD COLUMN` échouerait si `is_default` n'existait pas
 * encore. `doli2shopCheckStoresTableSchema()::$expectedColumns` place `default_key`
 * IMMÉDIATEMENT après `is_default` — `array_diff()` y préserve l'ordre, donc la boucle de
 * `doli2shopRepairStoresTableSchema()` ajoute toujours `is_default` avant `default_key` sur une
 * table amputée des deux. Ne jamais réordonner `$expectedColumns` sans revérifier cette dépendance.
 * Cette réparation n'ajoute JAMAIS l'index unique associé (`uk_doli2shop_stores_default_key`) :
 * comme `idx_doli2shop_stores_entity`/`uk_doli2shop_stores_domain`, les index restent hors du
 * périmètre colonne-par-colonne de cette fonction — portés par leurs propres blocs gardés
 * (`sql/llx_doli2shop_stores.sql`, `sql/update_2.6.0_2.6.0b.sql`).
 *
 * @return array<string,string> Colonne => fragment DDL complet (sans `ALTER TABLE … ADD COLUMN`)
 * @since  2.5.3
 */
function doli2shopStoresTableColumnDefinitions(): array
{
    return array(
        'access_token' => "access_token VARCHAR(255) DEFAULT NULL",
        'api_key' => "api_key VARCHAR(255) DEFAULT NULL",
        'api_secret' => "api_secret VARCHAR(255) DEFAULT NULL",
        'location_id' => "location_id VARCHAR(255) DEFAULT NULL",
        'fk_categorie' => "fk_categorie INT(11) DEFAULT NULL COMMENT 'Catégorie Dolibarr produits (TYPE_PRODUCT) boutique (Story 47-5)'",
        'fk_categorie_order' => "fk_categorie_order INT(11) DEFAULT NULL COMMENT 'Catégorie Dolibarr commandes (TYPE_ORDER) boutique (Story 47-5)'",
        'fk_categorie_invoice' => "fk_categorie_invoice INT(11) DEFAULT NULL COMMENT 'Catégorie Dolibarr factures (TYPE_INVOICE) boutique (Story 47-5)'",
        'fk_categorie_proposal' => "fk_categorie_proposal INT(11) DEFAULT NULL COMMENT 'Catégorie Dolibarr devis (TYPE_PROPOSAL) boutique (Story 48-2)'",
        'is_default' => "is_default TINYINT(1) NOT NULL DEFAULT 0",
        'default_key' => "default_key INT(11) GENERATED ALWAYS AS (IF(is_default = 1, entity, NULL)) VIRTUAL",
        'active' => "active TINYINT(1) NOT NULL DEFAULT 1",
        'license_status' => "license_status VARCHAR(20) NOT NULL DEFAULT 'unknown' COMMENT 'Statut licence boutique : valid|invalid|unknown (Story 47-6)'",
        'license_checked' => "license_checked DATETIME DEFAULT NULL COMMENT 'Dernière vérification licence (Story 47-6)'",
        'serial_number' => "serial_number VARCHAR(50) DEFAULT NULL COMMENT 'Numéro de série DoliStore lié à cette boutique (Story 49-12)'",
        'token_expires_at' => "token_expires_at DATETIME DEFAULT NULL COMMENT 'Échéance access_token OAuth Shopify, marge de sécurité déjà déduite (Story 51-1)'",
        'refresh_token' => "refresh_token VARCHAR(512) DEFAULT NULL COMMENT 'Refresh token OAuth Shopify (usage unique, 90j) — jamais loggué (Story 51-1)'",
        'token_reconnect_required' => "token_reconnect_required TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Reconnexion Shopify requise : refresh token échoué définitivement (Story 51-1)'",
        // 2.6.3 : `datec` et `tms` sont lues par TOUS les StoreService::getAll*() — une table sans `tms` (constatée sur une
        // instance 23) faisait échouer chaque lecture des boutiques (« Unknown column 'tms' »). Les quatre colonnes
        // d'identité (rowid, entity, label, shop_domain) restent hors réparation (structure trop divergente).
        'datec' => "datec DATETIME DEFAULT NULL",
        'tms' => "tms TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP",
    );
}

/**
 * Répare AUTOMATIQUEMENT le schéma de `llx_doli2shop_stores` : ajoute par `ALTER TABLE … ADD
 * COLUMN` les colonnes détectées manquantes par `doli2shopCheckStoresTableSchema()`, quel que soit
 * l'historique de migrations de l'installation (AC1). Appelée depuis `modDoli2Shop::init()`, AVANT
 * `StoreService::ensureDefaultStore()` (décision du mainteneur, Validate 09/09/2026) : c'est le
 * point qui casse en premier sur une install affectée — `StoreService::create()` construit son SQL
 * d'après les clés de `$data`, pas d'après le schéma réel, et échoue avec `Unknown column` dès le
 * seeding de la boutique par défaut.
 *
 * DDL uniquement (AC5 — aucune perte de données) : n'exécute jamais de `DROP`/`CREATE` sur la
 * table. N'ajoute QUE des colonnes couvertes par `doli2shopStoresTableColumnDefinitions()`, toutes
 * `DEFAULT NULL` ou `NOT NULL DEFAULT <valeur>` — un `ADD COLUMN` sûr même sur une table déjà
 * peuplée. Idempotent (AC4) : sur un schéma `complete`, ne fait rien et ne journalise rien
 * d'alarmant (`LOG_DEBUG` seulement).
 *
 * Ne tente JAMAIS d'`ALTER` si le statut est `absent` (la table n'existe pas — hors périmètre,
 * l'installation elle-même doit la créer) ou `unknown` (le contrôle de schéma lui-même a échoué :
 * agir sur une liste `missing` qu'on ne peut pas faire confiance serait risqué).
 *
 * @param  DoliDB $db Connexion base de données
 * @return array{repaired:bool, added:string[], failed:string[], status:string} `status` = statut
 *         du schéma AVANT réparation ; `added` = colonnes effectivement ajoutées ; `failed` =
 *         colonnes manquantes mais non ajoutées (non couvertes par cette réparation, ou `ALTER`
 *         en échec — cause dans le log via `$db->lasterror()`) ; `repaired` = vrai si au moins une
 *         colonne a été ajoutée.
 * @since  2.5.3
 */
function doli2shopRepairStoresTableSchema($db): array
{
    $schemaCheck = doli2shopCheckStoresTableSchema($db);
    $status = $schemaCheck['status'];
    $missing = $schemaCheck['missing'];

    $result = array('repaired' => false, 'added' => array(), 'failed' => array(), 'status' => $status);

    if ($status === 'complete') {
        // AC4 : rien à faire, rien à journaliser d'alarmant sur une installation saine.
        dol_syslog('doli2shopRepairStoresTableSchema() - Schéma ' . MAIN_DB_PREFIX . 'doli2shop_stores complet, aucune réparation nécessaire', LOG_DEBUG);
        return $result;
    }

    if ($status === 'absent') {
        // Table absente : hors périmètre de cette réparation (ADD COLUMN sur une table qui
        // n'existe pas échouerait). L'installation/réinstallation du module doit la créer.
        dol_syslog('doli2shopRepairStoresTableSchema() - Table ' . MAIN_DB_PREFIX . 'doli2shop_stores absente, réparation ignorée (nécessite une (ré)installation complète)', LOG_WARNING);
        return $result;
    }

    if ($status === 'unknown') {
        // Le contrôle de schéma lui-même a échoué : ne JAMAIS agir à l'aveugle sur une liste
        // "missing" dont on ne peut pas garantir l'exactitude (AC5).
        dol_syslog('doli2shopRepairStoresTableSchema() - Contrôle de schéma indéterminé, réparation ignorée par prudence', LOG_WARNING);
        return $result;
    }

    // $status === 'incomplete'
    $columnDefinitions = doli2shopStoresTableColumnDefinitions();

    foreach ($missing as $column) {
        if (!isset($columnDefinitions[$column])) {
            // Colonne manquante non couverte (ex. une des 4 colonnes d'identité — jamais
            // observées manquantes en pratique, cf. doli2shopStoresTableColumnDefinitions()) :
            // pas d'ALTER à l'aveugle, intervention manuelle nécessaire.
            $result['failed'][] = $column;
            dol_syslog(
                "doli2shopRepairStoresTableSchema() - Colonne '$column' manquante mais non couverte par la réparation automatique (structure trop divergente), intervention manuelle nécessaire",
                LOG_ERR
            );
            continue;
        }

        $sql = 'ALTER TABLE ' . MAIN_DB_PREFIX . 'doli2shop_stores ADD COLUMN ' . $columnDefinitions[$column];
        $queryResult = $db->query($sql);
        if ($queryResult) {
            $result['added'][] = $column;
            dol_syslog("doli2shopRepairStoresTableSchema() - Colonne '$column' ajoutée sur " . MAIN_DB_PREFIX . 'doli2shop_stores (réparation automatique)', LOG_WARNING);
        } else {
            $result['failed'][] = $column;
            dol_syslog("doli2shopRepairStoresTableSchema() - Échec ajout colonne '$column': " . $db->lasterror(), LOG_ERR);
        }
    }

    $result['repaired'] = !empty($result['added']);

    return $result;
}

/**
 * Pose l'index unique `uk_doli2shop_stores_default_key` — protection contre deux boutiques
 * `is_default=1` pour la même `entity` (story doublon-is-default-boutiques-non-empeche) — DÈS LA
 * PREMIÈRE ACTIVATION du module sur un parc très ancien (finding 4, review 3 couches 2026-09-26).
 *
 * Sur une installation dont `llx_doli2shop_stores` ne portait pas encore la colonne `is_default`
 * (schéma antérieur à 2.3.x), `update_2.6.0_2.6.0b.sql` échoue purement et simplement — son UPDATE
 * de dédoublonnage référence `is_default`, colonne absente à ce moment-là. `MigrationManager`
 * n'enregistre alors PAS cette migration comme appliquée (`success=0`, cf. `recordMigration()`) :
 * elle sera rejouée au PROCHAIN `init()`, mais ce prochain `init()` n'a lieu que si le module est
 * réactivé une seconde fois. Entre les deux, `doli2shopRepairStoresTableSchema()` (appelée juste
 * avant CETTE fonction) a déjà ajouté `is_default` ET `default_key` par simple `ADD COLUMN` — sans
 * cette fonction, l'index unique resterait absent, potentiellement de façon PERMANENTE si l'admin
 * ne réactive jamais une seconde fois : aucune protection contre le doublon que toute cette story
 * corrige.
 *
 * Idempotente et défensive :
 * - no-op si `is_default` ou `default_key` sont encore absentes (rien à indexer — la migration/
 *   réparation d'un prochain `init()` s'en chargera, cf. ci-dessus) ;
 * - no-op si l'index existe déjà (cas normal : migration appliquée avec succès du premier coup) ;
 * - REFUSE de poser l'index si des doublons `is_default=1` existent déjà pour une même entity —
 *   l'ALTER échouerait de toute façon sur une violation de contrainte à la création de l'index,
 *   et un simple échec SQL journalisé serait moins clair que ce diagnostic explicite. Le
 *   dédoublonnage complet (règle de départage sur DOLI2SHOP_STORE_HOSTNAME, cf.
 *   `update_2.6.0_2.6.0b.sql`) reste porté par la migration, rejouée à la prochaine réactivation.
 *
 * @param  DoliDB $db Connexion base de données
 * @return array{ensured:bool, reason:string} `ensured` = vrai si l'index est posé après cet appel
 *         (déjà présent, ou posé à l'instant) ; `reason` = motif (log) quand `ensured` est faux :
 *         `'absent'`/`'unknown'` (statut schéma), `'columns_missing'` (is_default/default_key pas
 *         encore là), `'duplicates_present'` (doublons existants, ALTER non tenté),
 *         `'index_check_failed'`/`'alter_failed'` (erreur SQL, détail dans le log)
 * @since  2.6.0
 */
function doli2shopEnsureDefaultKeyUniqueIndex($db): array
{
    $schemaCheck = doli2shopCheckStoresTableSchema($db);

    if ($schemaCheck['status'] === 'absent' || $schemaCheck['status'] === 'unknown') {
        return array('ensured' => false, 'reason' => $schemaCheck['status']);
    }

    if (in_array('is_default', $schemaCheck['missing'], true) || in_array('default_key', $schemaCheck['missing'], true)) {
        dol_syslog(
            'doli2shopEnsureDefaultKeyUniqueIndex() - Colonne(s) is_default/default_key pas encore'
            . ' présente(s), pose de l\'index reportée',
            LOG_DEBUG
        );
        return array('ensured' => false, 'reason' => 'columns_missing');
    }

    $sqlIndexExists = 'SELECT COUNT(*) AS n FROM information_schema.STATISTICS';
    $sqlIndexExists .= " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $db->escape(MAIN_DB_PREFIX . 'doli2shop_stores') . "'";
    $sqlIndexExists .= " AND INDEX_NAME = 'uk_doli2shop_stores_default_key'";
    $resultIndex = $db->query($sqlIndexExists);
    if (!$resultIndex) {
        dol_syslog('doli2shopEnsureDefaultKeyUniqueIndex() - Erreur vérification index: ' . $db->lasterror(), LOG_WARNING);
        return array('ensured' => false, 'reason' => 'index_check_failed');
    }
    $indexRow = $db->fetch_object($resultIndex);
    if ((int) ($indexRow->n ?? 0) > 0) {
        // Déjà posé (cas normal : migration appliquée avec succès, ou appel précédent de cette
        // même fonction) — rien à faire, aucun log alarmant.
        return array('ensured' => true, 'reason' => '');
    }

    // fetch_object() plutôt que num_rows() : même surface DoliDB restreinte que
    // doli2shopCheckStoresTableSchema()/doli2shopRepairStoresTableSchema() ci-dessus (portable
    // sur l'adaptateur mysqli minimal des tests d'intégration, qui n'expose pas num_rows()).
    $sqlDuplicateCheck = 'SELECT entity FROM ' . MAIN_DB_PREFIX . 'doli2shop_stores';
    $sqlDuplicateCheck .= ' WHERE is_default = 1 GROUP BY entity HAVING COUNT(*) > 1 LIMIT 1';
    $resultDuplicate = $db->query($sqlDuplicateCheck);
    if ($resultDuplicate && $db->fetch_object($resultDuplicate)) {
        dol_syslog(
            'doli2shopEnsureDefaultKeyUniqueIndex() - Doublons is_default=1 détectés pour au moins'
            . ' une entity : pose de l\'index unique reportée à la prochaine réactivation du module'
            . ' (migration update_2.6.0_2.6.0b.sql rejouée par MigrationManager, dédoublonnage'
            . ' complet avant l\'ALTER)',
            LOG_WARNING
        );
        return array('ensured' => false, 'reason' => 'duplicates_present');
    }

    $sqlAddIndex = 'ALTER TABLE ' . MAIN_DB_PREFIX . 'doli2shop_stores';
    $sqlAddIndex .= ' ADD UNIQUE INDEX uk_doli2shop_stores_default_key (default_key)';
    $resultAdd = $db->query($sqlAddIndex);
    if (!$resultAdd) {
        dol_syslog('doli2shopEnsureDefaultKeyUniqueIndex() - Échec ADD UNIQUE INDEX uk_doli2shop_stores_default_key: ' . $db->lasterror(), LOG_ERR);
        return array('ensured' => false, 'reason' => 'alter_failed');
    }

    dol_syslog(
        'doli2shopEnsureDefaultKeyUniqueIndex() - Index unique uk_doli2shop_stores_default_key posé'
        . ' (réparation automatique, protection dès la première activation — finding 4, review 3'
        . ' couches 2026-09-26)',
        LOG_WARNING
    );
    return array('ensured' => true, 'reason' => '');
}

/**
 * Assemble le message affiché à l'utilisateur quand l'enregistrement des credentials OAuth
 * échoue (hotfix 2.4.5) : libellé traduit + cause SQL réelle + état du schéma.
 *
 * Fonction PURE, extraite de `admin/oauth_receive.php` (review 3 couches, LOW) : ce script est
 * un point d'entrée top-level (session, `header()`, `exit`) donc non exécutable en test unitaire —
 * l'assemblage du message, lui, doit rester vérifiable.
 *
 * ⚠️ Sécurité : `$storeFailureDetail` DOIT provenir de `$db->lasterror()` (texte d'erreur MySQL
 * seul), JAMAIS de `$db->lastqueryerror()` qui contiendrait la requête — donc les credentials.
 * Les valeurs dynamiques sont injectées comme PARAMÈTRES de `$langs->trans()`, qui applique
 * `htmlentities()` sur le résultat d'une clé connue : ne jamais concaténer ici une donnée brute
 * hors d'un `trans()`, ce serait une faille XSS.
 *
 * @param  Translate $langs              Gestionnaire de traductions
 * @param  string    $storeFailureDetail Texte d'erreur SQL capturé au moment de l'échec ('' si aucun)
 * @param  array     $schemaCheck        Retour de `doli2shopCheckStoresTableSchema()`
 * @return string                        Message prêt pour `setEventMessages()`
 * @since  2.4.5
 */
function doli2shopBuildOAuthStoreFailureMessage($langs, $storeFailureDetail, array $schemaCheck): string
{
    $message = $langs->trans('OAuthStoreFailed');

    if ((string) $storeFailureDetail !== '') {
        $message .= ' ' . $langs->trans('OAuthStoreFailedCause', doli2shopTransParam($storeFailureDetail));
    }

    $status = isset($schemaCheck['status']) ? $schemaCheck['status'] : 'unknown';
    $missing = isset($schemaCheck['missing']) && is_array($schemaCheck['missing']) ? $schemaCheck['missing'] : array();

    if ($status === 'incomplete' && !empty($missing)) {
        $message .= ' ' . $langs->trans('OAuthStoreSchemaIncomplete', implode(', ', $missing));
    } elseif ($status === 'absent') {
        $message .= ' ' . $langs->trans('OAuthStoreSchemaTableMissing', MAIN_DB_PREFIX . 'doli2shop_stores');
    }
    // status 'unknown' : le contrôle de schéma n'a pas pu s'exécuter — ne rien ajouter plutôt que
    // d'affirmer à tort une migration manquante ; la cause SQL ci-dessus porte déjà l'information.

    return $message;
}

/**
 * Décide si l'écriture d'une constante OAuth (`DOLI2SHOP_API_KEY`, `DOLI2SHOP_API_SECRET_KEY`,
 * `DOLI2SHOP_OAUTH_SCOPES`) doit être considérée comme un ÉCHEC (Story 58-3, AC1).
 *
 * Fonction PURE, séparée de l'appel `dolibarr_set_const()` lui-même : `test/bootstrap.php` stub
 * `dolibarr_set_const()` en retournant TOUJOURS 1, ce qui rend l'échec impossible à simuler si la
 * décision reste inline dans `admin/oauth_receive.php`. En l'extrayant ici, elle devient testable
 * unitairement sans dépendre du stub Dolibarr.
 *
 * Deux gardes DISTINCTES, à ne jamais fusionner :
 *  - `!empty($value)` / `$value !== ''` reste la garde d'ENTRÉE (comportement historique) : une
 *    valeur absente (le proxy n'a simplement pas renvoyé ce champ) n'est PAS une erreur, on omet
 *    l'écriture.
 *  - Le RETOUR de `dolibarr_set_const()` *après* cette garde distingue l'échec d'écriture : une
 *    valeur présente que `dolibarr_set_const()` n'a pas réussi à persister (retour <= 0) EST une
 *    erreur, au même titre que `DOLI2SHOP_STORE_HOSTNAME`/`DOLI2SHOP_ACCESS_TOKEN` juste au-dessus
 *    dans `oauth_receive.php`.
 *
 * @param  string $value      Valeur à écrire (avant l'appel à `dolibarr_set_const()`)
 * @param  int    $writeResult Retour de `dolibarr_set_const()` pour cette même valeur
 * @return bool                true si l'écriture doit être comptée comme un échec
 * @since  2.5.0
 */
function doli2shopIsOAuthConstantWriteFailure(string $value, int $writeResult): bool
{
    return $value !== '' && $writeResult <= 0;
}

/**
 * Écrivain PARTAGÉ du triplet de constantes du jeton Shopify de la boutique par défaut
 * (`DOLI2SHOP_REFRESH_TOKEN`, `DOLI2SHOP_TOKEN_EXPIRES_AT`, `DOLI2SHOP_ACCESS_TOKEN`) — 2.6.3,
 * `oauth-receive-ordre-ecriture-jeton`. Seul endroit du dépôt autorisé à écrire ces trois noms
 * (garde-fou de classe `OAuthTokenTripletWriterGuardTest`).
 *
 * Contrat : ordre REFRESH, EXPIRES, puis ACCESS EN DERNIER (une panne avant lui laisse l'ancien jeton
 * d'accès intact) ; chaque retour de `dolibarr_set_const()` est lu (<= 0 = refus) ; un `\Throwable` du
 * cœur est traité comme un refus ; arrêt à la première écriture refusée. Une valeur `null` n'est PAS
 * écrite (couple absent : jamais d'écrasement par du vide) ; une chaîne vide EST transmise au cœur
 * (qui supprime alors la constante : historique du migrateur). Le journal ne porte que le nom de la
 * constante et l'entité, jamais une valeur.
 *
 * Compensation (`$compensate`, migration sur le chemin où les constantes sont la copie primaire
 * seulement) : après un refus, supprime ce qui vient d'être écrit (ordre inverse), refus de la
 * suppression = WARNING. Sous une transaction englobante (`oauth_receive.php`), ne PAS compenser :
 * le rollback externe est la compensation.
 *
 * @param  object        $db         Handler base
 * @param  int           $entity     Entité des constantes
 * @param  string|null   $access     Jeton d'accès (null = non écrit)
 * @param  string|null   $refresh    Jeton de renouvellement (null = non écrit)
 * @param  string|null   $expiresAt  Échéance (null = non écrite)
 * @param  bool          $compensate Supprimer les écritures déjà faites après un refus
 * @param  callable|null $logger     fn(string $message, int $level): void
 * @return array{ok: bool, failedName: string|null, written: string[]}
 * @since  2.6.3
 */
function doli2shopWriteDefaultStoreTokenTriplet($db, int $entity, ?string $access, ?string $refresh, ?string $expiresAt, bool $compensate = false, ?callable $logger = null): array
{
    dol_include_once('/core/lib/admin.lib.php');
    $log = function (string $message, int $level) use ($logger): void {
        if ($logger !== null) {
            $logger('doli2shopWriteDefaultStoreTokenTriplet() - ' . $message, $level);
        }
    };
    $steps = array(
        'DOLI2SHOP_REFRESH_TOKEN' => $refresh,
        'DOLI2SHOP_TOKEN_EXPIRES_AT' => $expiresAt,
        'DOLI2SHOP_ACCESS_TOKEN' => $access,
    );
    $written = array();
    $failedName = null;
    foreach ($steps as $name => $value) {
        if ($value === null) {
            continue;
        }
        try {
            $writeResult = (int) dolibarr_set_const($db, $name, $value, 'chaine', 0, '', $entity);
        } catch (\Throwable $e) {
            $writeResult = -1;
            $log('exception ' . get_class($e) . ' pendant l\'écriture de ' . $name . ' (entity=' . $entity . ')', LOG_ERR);
        }
        if ($writeResult <= 0) {
            $failedName = $name;
            $log('écriture de ' . $name . ' refusée (entity=' . $entity . ')', LOG_ERR);
            break;
        }
        $written[] = $name;
    }
    if ($failedName !== null && $compensate) {
        foreach (array_reverse($written) as $name) {
            if (dolibarr_del_const($db, $name, $entity) <= 0) {
                $log('suppression compensatoire de ' . $name . ' refusée (entity=' . $entity . ') : état résiduel, boutique non éligible à l\'échange, jeton d\'origine toujours valable', LOG_WARNING);
            }
        }
    }
    return array('ok' => $failedName === null, 'failedName' => $failedName, 'written' => $written);
}

/**
 * Restaure dans `$conf->global` les valeurs des constantes du triplet du jeton photographiées AVANT une série d'écritures
 * annulée par un rollback : `dolibarr_set_const()` met `$conf->global` à jour à chaque écriture réussie, y compris celles que le
 * rollback défait ensuite — sans cette restauration, le processus lirait un jeton qui n'a jamais été persisté.
 *
 * @param  array<string, array{set: bool, value: mixed}> $snapshot nom de constante => état d'avant
 * @return void
 * @since  2.6.3
 */
function doli2shopRestoreTokenTripletGlobals(array $snapshot): void
{
    global $conf;
    if (!isset($conf->global) || !is_object($conf->global)) {
        return;
    }
    foreach ($snapshot as $name => $before) {
        if (!empty($before['set'])) {
            $conf->global->$name = $before['value'];
        } else {
            unset($conf->global->$name);
        }
    }
}

/**
 * Vérifie la signature ASYMÉTRIQUE du canal OAuth de BASE (`shop|access_token|scope`), en
 * fail-closed strict — Story 34-6b (cutover : retrait du HMAC legacy).
 *
 * Fonction PURE, extraite d'`admin/oauth_receive.php` (non exécutable en PHPUnit — cf. son propre
 * PHPDoc et `test/unit/OauthPickupModuleWiringGuardTest.php`) : reçoit la clé publique DÉJÀ
 * résolue (`doli2shopFetchOAuthPublicKey()`, réseau/cache, reste hors de cette fonction) et rend
 * un verdict + MOTIF explicite, jamais un booléen nu — pour que l'appelant distingue « clé
 * publique injoignable » (message actionnable dédié, décision 1 de la story) de « signature
 * invalide » (message générique existant).
 *
 * AUCUN repli HMAC : signature absente, OpenSSL absent, clé publique introuvable, ou
 * `openssl_verify()` != 1 sont TOUS des motifs de rejet — jamais de branche alternative. Même
 * patron que `doli2shopVerifySyncGateSignature()` ci-dessus, avec un motif de rejet en plus (le
 * gate de synchronisation n'a pas de message d'erreur admin à différencier).
 *
 * @param  string      $shopDomain       Domaine boutique reçu (`shop`)
 * @param  string      $accessToken      Jeton d'accès reçu (`access_token`)
 * @param  string      $scope            Scopes reçus (`scope`)
 * @param  string      $signatureAsymHex Signature hex RSA reçue (`signature_asym`), '' si absente
 * @param  string|null $publicKeyPem     PEM déjà résolu par doli2shopFetchOAuthPublicKey(), ou null
 * @param  bool        $opensslAvailable function_exists('openssl_verify')
 * @return array{valid: bool, reason: string} `reason` ∈ 'ok' | 'missing_signature' |
 *                    'openssl_unavailable' | 'public_key_unreachable' | 'invalid_signature'
 * @since  2.6.0 Story 34-6b — cutover retrait HMAC legacy
 */
function doli2shopVerifyOAuthBaseSignature(
    $shopDomain,
    $accessToken,
    $scope,
    $signatureAsymHex,
    $publicKeyPem,
    $opensslAvailable
): array {
    if (empty($signatureAsymHex)) {
        return array('valid' => false, 'reason' => 'missing_signature');
    }
    if (!$opensslAvailable) {
        return array('valid' => false, 'reason' => 'openssl_unavailable');
    }
    if ($publicKeyPem === null || $publicKeyPem === '') {
        return array('valid' => false, 'reason' => 'public_key_unreachable');
    }

    $dataToVerify = (string) $shopDomain . '|' . (string) $accessToken . '|' . (string) $scope;
    $rawSig = @hex2bin((string) $signatureAsymHex);
    $verify = ($rawSig !== false)
        ? openssl_verify($dataToVerify, $rawSig, $publicKeyPem, OPENSSL_ALGO_SHA256)
        : -1;

    if ($verify !== 1) { // 1 = OK ; 0 = invalide ; -1 = erreur
        return array('valid' => false, 'reason' => 'invalid_signature');
    }

    return array('valid' => true, 'reason' => 'ok');
}

/**
 * Vérifie la signature ASYMÉTRIQUE du canal ÉTENDU (jetons expirables, Story 51-1) —
 * `shop|access_token|scope|expires_in|refresh_token|timestamp` — Story 34-6b (cutover).
 *
 * Fonction PURE, même motif que `doli2shopVerifyOAuthBaseSignature()` ci-dessus, avec un
 * paramètre `$now` INJECTÉ (jamais `time()` interne) pour rendre la fraîcheur du timestamp
 * (anti-replay, >300s = rejet) testable déterministiquement.
 *
 * Un échec ici ne bloque JAMAIS tout le flux OAuth (AC3 de la story) : l'appelant se contente
 * d'ignorer `expires_in`/`refresh_token`, comme si Shopify ne les avait pas renvoyés. AUCUN repli
 * HMAC (`signature_ext`, retiré par cette story) : seul `signature_asym_ext` authentifie ces deux
 * champs.
 *
 * @param  string      $shopDomain
 * @param  string      $accessToken
 * @param  string      $scope
 * @param  int         $expiresIn
 * @param  string      $refreshToken
 * @param  int         $timestamp
 * @param  string      $signatureAsymExtHex Signature hex RSA reçue, '' si absente
 * @param  string|null $publicKeyPem        PEM déjà résolu par doli2shopFetchOAuthPublicKey(), ou null
 * @param  bool        $opensslAvailable    function_exists('openssl_verify')
 * @param  int         $now                 `time()` injecté par l'appelant
 * @return array{valid: bool, reason: string} `reason` ∈ 'ok' | 'missing_signature' |
 *                    'missing_timestamp' | 'stale_timestamp' | 'openssl_unavailable' |
 *                    'public_key_unreachable' | 'invalid_signature'
 * @since  2.6.0 Story 34-6b — cutover retrait HMAC legacy
 */
function doli2shopVerifyOAuthExtendedSignature(
    $shopDomain,
    $accessToken,
    $scope,
    $expiresIn,
    $refreshToken,
    $timestamp,
    $signatureAsymExtHex,
    $publicKeyPem,
    $opensslAvailable,
    $now
): array {
    if (empty($signatureAsymExtHex)) {
        return array('valid' => false, 'reason' => 'missing_signature');
    }
    if (empty($timestamp)) {
        return array('valid' => false, 'reason' => 'missing_timestamp');
    }
    if (($now - (int) $timestamp) > 300) {
        return array('valid' => false, 'reason' => 'stale_timestamp');
    }
    if (!$opensslAvailable) {
        return array('valid' => false, 'reason' => 'openssl_unavailable');
    }
    if ($publicKeyPem === null || $publicKeyPem === '') {
        return array('valid' => false, 'reason' => 'public_key_unreachable');
    }

    $dataToVerify = (string) $shopDomain . '|' . (string) $accessToken . '|' . (string) $scope
        . '|' . (string) $expiresIn . '|' . (string) $refreshToken . '|' . (string) $timestamp;
    $rawSig = @hex2bin((string) $signatureAsymExtHex);
    $verify = ($rawSig !== false)
        ? openssl_verify($dataToVerify, $rawSig, $publicKeyPem, OPENSSL_ALGO_SHA256)
        : -1;

    if ($verify !== 1) {
        return array('valid' => false, 'reason' => 'invalid_signature');
    }

    return array('valid' => true, 'reason' => 'ok');
}

/**
 * Applique l'invariant « un domaine Shopify ne peut appartenir qu'à UNE seule ligne
 * `llx_doli2shop_stores` par entité » au point UNIQUE d'écriture du callback OAuth (hotfix 2.5.0,
 * Un client à 3 boutiques, reconnexion de la boutique secondaire bloquée
 * 10 jours par `Duplicate entry '...' for key 'uk_doli2shop_stores_domain'`).
 *
 * Cause racine du symptôme : le contexte de reconnexion (`store_context`/`store_id`) se perdait
 * entre le lien GET « Reconnecter via OAuth » (admin/setup.php) et le formulaire POST de
 * admin/connect_shopify.php (corrigé séparément — repropagation en champs cachés). Sans second
 * garde-fou AU POINT D'ÉCRITURE, une résolution de contexte incorrecte ferait écrire les
 * credentials d'UNE boutique sur la ligne d'une AUTRE : la contrainte UNIQUE `(shop_domain,
 * entity)` en base n'a fait que rendre l'échec VISIBLE — sans elle (ex. domaine réellement libre
 * mais mauvaise cible), l'écrasement serait SILENCIEUX. Ce garde-fou rend le cas impossible avant
 * toute écriture, avec un traitement différent selon l'origine de la cible :
 *
 * - Cible résolue IMPLICITEMENT par le code (bouton principal) et le domaine
 *   appartient déjà à une AUTRE ligne ACTIVE : reciblage SILENCIEUX sur cette ligne — c'est elle
 *   qui possède légitimement le domaine. `targetsDefaultStore` est recalculé depuis SON
 *   `is_default`, jamais depuis la cible initiale (sinon les constantes globales `DOLI2SHOP_*`
 *   seraient écrites avec les credentials d'une boutique secondaire — régression grave, invariant
 *   Epic 47).
 * - Cible résolue IMPLICITEMENT et le domaine appartient à une AUTRE ligne DÉSACTIVÉE (review
 *   HIGH-2, post-hotfix) : REFUS, sans aucune écriture — jamais de réactivation silencieuse d'une
 *   boutique volontairement désactivée (cela relancerait des synchronisations stock/commandes
 *   coupées exprès). L'admin doit réactiver cette boutique lui-même puis utiliser SON propre
 *   bouton « Reconnecter ».
 * - Cible désignée EXPLICITEMENT par l'utilisateur (`reconnect:<id>`) et le domaine appartient à
 *   une AUTRE ligne (active ou non — non réévalué ici, comportement préexistant au hotfix) :
 *   REFUS, sans aucune écriture. L'utilisateur a désigné une cible précise ; le reciblage
 *   silencieux serait une action dans son dos.
 *
 * Fonction PURE, extraite pour rester testable unitairement — `admin/oauth_receive.php` est un
 * point d'entrée top-level (session, `header()`, `exit`) non exécutable en test, même contrainte
 * que `doli2shopBuildOAuthStoreFailureMessage()` ci-dessus.
 *
 * @param  object|null $targetStore         Boutique résolue par la chaîne if/elseif de contexte
 *                                           d'oauth_receive.php (avant ce garde), ou null (chemin création)
 * @param  bool        $targetsDefaultStore Calculé avant ce garde, en miroir de $targetStore
 * @param  object|null $existingByDomain    Boutique qui possède déjà le domaine reçu de Shopify
 *                                           (`StoreService::getByShopDomain()`), ou null si aucune.
 *                                           Doit porter la propriété `active` (0/1) quand elle est
 *                                           connue ; absente = considérée active (comportement
 *                                           historique, ne casse pas les appelants qui ne la
 *                                           renseignent pas).
 * @param  bool        $explicitTarget      true si la cible a été désignée explicitement par
 *                                           l'utilisateur (`reconnect:<id>`), false si résolue
 *                                           implicitement (bouton principal)
 * @return array{targetStore:object|null,targetsDefaultStore:bool,reject:bool,conflictStore:object|null,conflictReason:string}
 *                    `reject` = true signifie qu'AUCUNE écriture ne doit avoir lieu ; `conflictStore`
 *                    porte alors la boutique propriétaire à nommer à l'écran (label + rowid).
 *                    `conflictReason` vaut '' (pas de refus), 'explicit_target' (cible désignée
 *                    par l'utilisateur) ou 'inactive_owner' (reciblage implicite refusé car la
 *                    boutique propriétaire est désactivée) — pilote le message affiché.
 * @since  2.5.0
 */
function doli2shopResolveOAuthDomainConflict($targetStore, bool $targetsDefaultStore, $existingByDomain, bool $explicitTarget): array
{
    $noConflict = array(
        'targetStore'         => $targetStore,
        'targetsDefaultStore' => $targetsDefaultStore,
        'reject'              => false,
        'conflictStore'       => null,
        'conflictReason'      => '',
    );

    if ($existingByDomain === null) {
        return $noConflict;
    }

    $existingRowid = (int) ($existingByDomain->rowid ?? 0);
    $targetRowid   = ($targetStore !== null) ? (int) ($targetStore->rowid ?? 0) : 0;

    // Pas de conflit : la cible EST déjà la boutique propriétaire du domaine — cas légitime déjà
    // résolu par les branches 'new' / session-perdue plus haut dans oauth_receive.php. Comportement
    // PRÉEXISTANT au hotfix, non réévalué ici : même une boutique désactivée reste reconnectable
    // via SA PROPRE ligne (reconnect:<id> ciblant elle-même) — cf. PHPDoc ci-dessus.
    if ($targetStore !== null && $existingRowid === $targetRowid) {
        return $noConflict;
    }

    if ($explicitTarget) {
        return array(
            'targetStore'         => $targetStore,
            'targetsDefaultStore' => $targetsDefaultStore,
            'reject'              => true,
            'conflictStore'       => $existingByDomain,
            'conflictReason'      => 'explicit_target',
        );
    }

    // HIGH-2 (review post-hotfix) : la boutique propriétaire du domaine est DÉSACTIVÉE — ne PAS la
    // réactiver silencieusement en lui écrivant de nouveaux credentials (cela relancerait stock/
    // commandes). `?? 1` : une valeur absente (appelant qui ne renseigne pas `active`) reste
    // considérée active, comportement historique inchangé pour ces appelants.
    if ((int) ($existingByDomain->active ?? 1) === 0) {
        return array(
            'targetStore'         => $targetStore,
            'targetsDefaultStore' => $targetsDefaultStore,
            'reject'              => true,
            'conflictStore'       => $existingByDomain,
            'conflictReason'      => 'inactive_owner',
        );
    }

    // Reciblage silencieux : la ligne qui possède déjà le domaine est la bonne cible.
    return array(
        'targetStore'         => $existingByDomain,
        'targetsDefaultStore' => ((int) ($existingByDomain->is_default ?? 0) === 1),
        'reject'              => false,
        'conflictStore'       => null,
        'conflictReason'      => '',
    );
}

/**
 * Construit le libellé d'une boutique pour affichage à l'écran, avec repli sur `#<rowid>` quand le
 * label est vide (LOW, review post-hotfix 2.5.0) — évite un message du type « la boutique « »
 * (identifiant N) » quand `label` n'a jamais été renseigné.
 *
 * @param  object $store Boutique (doit porter ->label et ->rowid)
 * @return string
 * @since  2.5.0
 */
function doli2shopStoreDisplayLabel($store): string
{
    $label = (string) ($store->label ?? '');
    if ($label !== '') {
        return $label;
    }

    return '#' . (int) ($store->rowid ?? 0);
}

/**
 * Message de refus affiché quand `doli2shopResolveOAuthDomainConflict()` renvoie `reject = true`
 * (hotfix 2.5.0 + HIGH-2 review). Deux variantes selon `conflictReason` :
 *  - `'explicit_target'` : cible désignée par l'utilisateur (`reconnect:<id>`), domaine détenu par
 *    une autre boutique — clé `OAuthStoreDomainConflict` (comportement d'origine du hotfix).
 *  - `'inactive_owner'` : reciblage implicite refusé parce que la boutique propriétaire du domaine
 *    est désactivée — clé `OAuthStoreDomainConflictInactiveOwner` (HIGH-2), invite à réactiver
 *    cette boutique puis utiliser SON propre bouton « Reconnecter ».
 *
 * Fonction PURE, testable unitairement sans dépendre de `admin/oauth_receive.php` (top-level, non
 * exécutable en test — même contrainte que les fonctions voisines de ce fichier).
 *
 * @param  object $langs          Objet Translate Dolibarr (ou stub de test exposant trans())
 * @param  string $shop            Domaine Shopify reçu de Shopify (ex. "xxx.myshopify.com")
 * @param  object $conflictStore   Boutique propriétaire du domaine (`conflictStore` du résultat)
 * @param  string $conflictReason  'explicit_target' ou 'inactive_owner'
 * @return string
 * @since  2.5.0
 */
function doli2shopBuildOAuthDomainConflictMessage($langs, string $shop, $conflictStore, string $conflictReason): string
{
    $label = doli2shopStoreDisplayLabel($conflictStore);
    $rowid = (int) ($conflictStore->rowid ?? 0);

    $key = ($conflictReason === 'inactive_owner') ? 'OAuthStoreDomainConflictInactiveOwner' : 'OAuthStoreDomainConflict';

    // Story trans-parametres-externes-non-neutralises : domaine et libellé de boutique = paramètres d'origine externe
    return $langs->trans($key, doli2shopTransParam($shop), doli2shopTransParam($label), (int) $rowid);
}

/**
 * Message de reciblage SILENCIEUX affiché après succès (HIGH-1, review post-hotfix 2.5.0) —
 * symétrique de `doli2shopBuildOAuthDomainConflictMessage()` ci-dessus. Nomme la boutique
 * RÉELLEMENT mise à jour quand `doli2shopResolveOAuthDomainConflict()` a reciblé la cible : sans
 * ce message, l'écran affiche un succès générique alors qu'une AUTRE boutique que celle visée par
 * l'admin a été modifiée — exactement le motif identifié par la rétrospective de l'epic 59 comme
 * le plus coûteux du projet (action réussie + message rassurant + effet ailleurs que là où
 * l'utilisateur le croit).
 *
 * Fonction PURE, testable unitairement — même contrainte top-level que les fonctions voisines.
 *
 * @param  object $langs Objet Translate Dolibarr (ou stub de test exposant trans())
 * @param  string $shop  Domaine Shopify reçu de Shopify
 * @param  object $store Boutique réellement mise à jour (`targetStore` APRÈS reciblage)
 * @return string
 * @since  2.5.0
 */
function doli2shopBuildOAuthDomainRetargetedMessage($langs, string $shop, $store): string
{
    $label = doli2shopStoreDisplayLabel($store);
    $rowid = (int) ($store->rowid ?? 0);

    return $langs->trans('OAuthStoreDomainRetargeted', doli2shopTransParam($shop), doli2shopTransParam($label), (int) $rowid);
}

/**
 * Décide si les appels Shopify post-connexion (`getLocations`/`getShopInfo`/`syncWebhooks`/
 * `createWebhookWithDatabase`) d'`admin/oauth_receive.php` doivent s'exécuter après une
 * reconnexion OAuth par ailleurs commitée avec succès.
 *
 * Re-review 2026-09-23 (MEDIUM, finding 3) : si le refetch de la boutique reconnectée échoue
 * (transitoire, juste après le commit de la transaction principale) ET que la cible n'est PAS la
 * boutique par défaut, ces appels ne doivent PAS retomber sur le chemin legacy (`new
 * ShopifyApi($db)` / constantes globales `DOLI2SHOP_*`) : ce chemin viserait alors la boutique PAR
 * DÉFAUT au lieu de la boutique secondaire/nouvelle réellement reconnectée — violation de
 * l'isolation Epic 47, et source potentielle d'un flag `token_reconnect_required` reposé sur la
 * MAUVAISE boutique par un 401 transitoire de ces appels. Le repli legacy reste légitime
 * UNIQUEMENT quand la cible EST la boutique par défaut : les constantes globales qu'il utilise
 * viennent alors d'être écrites, à l'instant, par CETTE même requête, pour CETTE même boutique.
 *
 * Fonction PURE, testable sans DB (même motif que `doli2shopBuildOAuthDomainRetargetedMessage()`
 * ci-dessus).
 *
 * @param  object|null $reconnectedStore    Boutique rechargée après le commit (`StoreService::fetch()`),
 *                                          ou `null` si le refetch a échoué ou n'a pas pu être tenté.
 * @param  bool        $targetsDefaultStore Cible de cette reconnexion = boutique par défaut ?
 * @return bool
 * @since  2.6.0
 */
function doli2shopShouldRunPostConnectionShopifyCalls($reconnectedStore, bool $targetsDefaultStore): bool
{
    return ($reconnectedStore !== null) || $targetsDefaultStore;
}

/**
 * La reconnexion OAuth vise-t-elle une AUTRE boutique Shopify que celle déjà enregistrée pour cette
 * boutique du module ? Calculé sur la boutique CIBLE (`stores.shop_domain`), relevée AVANT
 * `StoreService::update()` (qui réécrit `shop_domain`) : jamais sur la constante globale
 * `DOLI2SHOP_STORE_HOSTNAME`, vide après une déconnexion et sans objet pour une secondaire.
 * Un domaine enregistré vide (boutique jamais connectée) n'est pas un changement : il n'y a aucune
 * ancienne boutique dont la valeur serait périmée.
 *
 * @param  object|null $targetStore Boutique cible AVANT la mise à jour (null = création)
 * @param  string      $shop        Domaine Shopify renvoyé par la connexion
 * @param  bool        $legacyDefaultCreation La boutique visée est la boutique PAR DÉFAUT : repli sur la constante globale quand la
 *                                    cible est absente (création) ou n'a pas de domaine enregistré
 * @return bool
 * @since  2.6.3
 */
function doli2shopOAuthShopChanged($targetStore, string $shop, bool $legacyDefaultCreation = false): bool
{
    if (!is_object($targetStore)) {
        // Création d'une boutique : aucune ancienne boutique... sauf le cas hérité d'une boutique PAR DÉFAUT créée alors
        // que la configuration globale décrit déjà une boutique Shopify (aucune ligne par défaut en base) : la constante
        // globale est alors la seule trace de l'ancienne boutique. Jamais pour une secondaire créée (la constante est celle
        // de la boutique par défaut).
        if (!$legacyDefaultCreation) {
            return false;
        }
        $legacyDomain = doli2shopStripShopDomain(getDolGlobalString('DOLI2SHOP_STORE_HOSTNAME', ''));
        return $legacyDomain !== '' && $legacyDomain !== doli2shopStripShopDomain($shop);
    }
    // Les deux côtés passent par la MÊME normalisation (minuscules, trim, schéma `https?://` et `/` finale retirés) :
    // `https://example-store.myshopify.com/` et `example-store.myshopify.com` désignent la même boutique Shopify.
    $previousDomain = doli2shopStripShopDomain($targetStore->shop_domain ?? '');
    if ($previousDomain === '' && $legacyDefaultCreation) {
        // Boutique PAR DÉFAUT dont le domaine enregistré est absent (ligne seedée sans domaine, emplacement conservé) : la
        // constante globale, si elle existe encore, dit de quelle boutique Shopify vient la valeur conservée. Absente (après une
        // déconnexion), il n'y a aucune trace comparable : valeur conservée (limite documentée).
        $previousDomain = doli2shopStripShopDomain(getDolGlobalString('DOLI2SHOP_STORE_HOSTNAME', ''));
    }
    if ($previousDomain === '') {
        return false;
    }
    return $previousDomain !== doli2shopStripShopDomain($shop);
}

if (!defined('DOLI2SHOP_OAUTH_INITIATION_MAX_AGE_SECONDS')) {
    // Fenêtre de validité d'une connexion Shopify lancée depuis l'administration (10 minutes : durée de vie du `state` côté proxy)
    define('DOLI2SHOP_OAUTH_INITIATION_MAX_AGE_SECONDS', 600);
}
if (!defined('DOLI2SHOP_OAUTH_INITIATION_CLOCK_SKEW_SECONDS')) {
    // Avance d'horloge tolérée entre la requête qui pose le marqueur et celle qui le lit (serveurs web multiples, NTP)
    define('DOLI2SHOP_OAUTH_INITIATION_CLOCK_SKEW_SECONDS', 5);
}

/**
 * Une connexion Shopify a-t-elle été lancée depuis cette session, assez récemment ? Fonction PURE (aucune lecture de session,
 * d'horloge ni de requête) : le marqueur est l'instant posé par `admin/connect_shopify.php` au démarrage du flux.
 *
 * Règles : marqueur absent, non numérique, nul ou négatif = `missing` ; marqueur dans le futur de plus de
 * `DOLI2SHOP_OAUTH_INITIATION_CLOCK_SKEW_SECONDS` (5 s, avance d'horloge tolérée), ou plus ancien que `$maxAgeSeconds` = `expired` ; sinon `ok` (la borne haute est incluse).
 *
 * @param  mixed $initiatedAt   Instant (secondes) posé au démarrage du flux, ou null
 * @param  int   $now           Instant courant (secondes)
 * @param  int   $maxAgeSeconds Âge maximal accepté (secondes)
 * @return string               `ok`, `missing` ou `expired`
 * @since  2.6.3
 */
function doli2shopEvaluateOAuthInitiation($initiatedAt, int $now, int $maxAgeSeconds): string
{
    if (is_string($initiatedAt) && ctype_digit($initiatedAt)) {
        $initiatedAt = (int) $initiatedAt;
    }
    if (!is_int($initiatedAt) || $initiatedAt <= 0) {
        return 'missing';
    }
    $age = $now - $initiatedAt;
    if ($age < -DOLI2SHOP_OAUTH_INITIATION_CLOCK_SKEW_SECONDS || $maxAgeSeconds <= 0 || $age > $maxAgeSeconds) {
        return 'expired';
    }
    return 'ok';
}

/**
 * Décision d'accueil d'un retour de connexion Shopify, d'après la session de l'administrateur (fonction PURE, sans effet de
 * bord : l'appelant applique `consume`). Le retour n'est accepté que si CETTE session a lancé la connexion
 * (marqueur `oauth_initiated` ET contexte `oauth_store_context` valide, posés ensemble par `admin/connect_shopify.php`) dans la fenêtre.
 * Le contexte absent malgré un marqueur frais est refusé : il ne doit jamais retomber sur « boutique par défaut ».
 *
 * `consume` vaut true dès qu'un marqueur existe, quelle que soit la décision : il sert une seule fois (réussite, échec ou
 * rejet), un rejeu est refusé. Limite : le marqueur n'est pas lié à un `state` précis (deux connexions lancées dans la même
 * session s'écrasent ; un seul retour est accepté).
 *
 * @param  array $session        Contenu de `$_SESSION`
 * @param  int   $now            Instant courant (secondes)
 * @param  int   $maxAgeSeconds  Âge maximal accepté (secondes)
 * @return array{decision:string,consume:bool} `decision` : `ok`, `missing` ou `expired`
 * @since  2.6.3
 */
function doli2shopOAuthInitiationGate(array $session, int $now, int $maxAgeSeconds): array
{
    $hasMarker = array_key_exists('oauth_initiated', $session);
    $decision = doli2shopEvaluateOAuthInitiation($hasMarker ? $session['oauth_initiated'] : null, $now, $maxAgeSeconds);
    if ($decision === 'ok') {
        // Contexte posé par connect_shopify.php : '' (bouton principal), 'new' ou 'reconnect:<id>' ; toute autre valeur
        // (absente, null, non scalaire, forgée) est refusée.
        $context = array_key_exists('oauth_store_context', $session) ? $session['oauth_store_context'] : null;
        if (!is_string($context) || ($context !== '' && $context !== 'new' && preg_match('/^reconnect:[0-9]+$/D', $context) !== 1)) {
            $decision = 'missing';
        }
    }
    return array('decision' => $decision, 'consume' => $hasMarker);
}

/**
 * Choisit l'emplacement Shopify à retenir : principal actif livrant en ligne, sinon actif livrant en ligne,
 * sinon premier actif, sinon premier (parmi ceux qui portent un identifiant). Les emplacements sans `id`
 * ne sont jamais retenus ; aucun identifiant exploitable = échec de détection (null).
 *
 * @param  array $locations Résultat de `ShopifyApi::getLocations()` (id, name, is_active, is_primary, fulfills_online_orders)
 * @return array|null       array(id => identifiant numérique, name => string, count => int) ou null
 * @since  2.6.3
 */
function doli2shopChooseOAuthLocation(array $locations): ?array
{
    $candidates = array();
    foreach ($locations as $location) {
        if (!is_array($location) || !isset($location['id']) || !is_scalar($location['id']) || trim((string) $location['id']) === '') {
            continue;
        }
        $candidates[] = $location;
    }
    if (empty($candidates)) {
        return null;
    }

    $tiers = array(
        function ($l) {
            return !empty($l['is_primary']) && !empty($l['is_active']) && !empty($l['fulfills_online_orders']);
        },
        function ($l) {
            return !empty($l['is_active']) && !empty($l['fulfills_online_orders']);
        },
        function ($l) {
            return !empty($l['is_active']);
        },
        function ($l) {
            return true;
        },
    );
    $chosen = null;
    foreach ($tiers as $tier) {
        foreach ($candidates as $candidate) {
            if ($tier($candidate)) {
                $chosen = $candidate;
                break 2;
            }
        }
    }

    $locationId = trim((string) $chosen['id']);
    if (strpos($locationId, 'gid://') !== false) {
        $locationId = preg_replace('/.*\//', '', $locationId);
    }

    return array(
        'id' => (string) $locationId,
        'name' => isset($chosen['name']) && is_scalar($chosen['name']) ? (string) $chosen['name'] : '',
        'count' => count($locations),
    );
}

/**
 * Décide, après une connexion OAuth, où écrire l'emplacement Shopify (fonction PURE).
 *
 * Boutique par défaut : colonne `stores.location_id` ET constante globale `DOLI2SHOP_LOCATION_ID` ;
 * boutique secondaire : colonne UNIQUEMENT (la constante globale n'est jamais touchée). Une valeur déjà
 * renseignée n'est jamais écrasée tant que la boutique Shopify est la même et que Shopify connaît encore cet
 * emplacement (valeur absente de la liste renvoyée = remplacée par la détection) ; si la boutique Shopify a changé,
 * la valeur de l'ancienne boutique est remplacée, ou effacée quand rien n'est détecté.
 *
 * @param  array  $locations           Résultat de `ShopifyApi::getLocations()` (peut être vide)
 * @param  bool   $targetsDefaultStore La boutique connectée est la boutique par défaut
 * @param  string $storeLocationId     `stores.location_id` actuel ('' si vide)
 * @param  string $globalLocationId    Constante globale actuelle ('' si absente ; ignorée pour une secondaire)
 * @param  bool   $shopChanged         `doli2shopOAuthShopChanged()`
 * @param  bool   $listComplete        La liste est COMPLÈTE (lue sans erreur, non tronquée). Faux : une valeur existante ne peut
 *                                     pas être réfutée par la liste (elle y manque peut-être seulement), donc jamais remplacée
 * @return array{outcome:string,locationId:string,writeStore:bool,writeGlobal:bool,clearStore:bool,clearGlobal:bool,count:int,name:string}
 *               outcome : detected | kept | restored | cleared | none
 * @since  2.6.3
 */
function doli2shopPlanOAuthLocationWrite(array $locations, bool $targetsDefaultStore, string $storeLocationId, string $globalLocationId, bool $shopChanged, bool $listComplete = true): array
{
    $storeLocationId = trim($storeLocationId);
    $globalLocationId = $targetsDefaultStore ? trim($globalLocationId) : '';
    $chosen = doli2shopChooseOAuthLocation($locations);

    $plan = array(
        'outcome' => 'none',
        'locationId' => '',
        'writeStore' => false,
        'writeGlobal' => false,
        'clearStore' => false,
        'clearGlobal' => false,
        'count' => count($locations),
        'name' => '',
    );

    if ($shopChanged) {
        if ($chosen !== null) {
            $plan['outcome'] = 'detected';
            $plan['locationId'] = $chosen['id'];
            $plan['name'] = $chosen['name'];
            $plan['writeStore'] = ($storeLocationId !== $chosen['id']);
            $plan['writeGlobal'] = $targetsDefaultStore && ($globalLocationId !== $chosen['id']);
            return $plan;
        }
        $plan['clearStore'] = ($storeLocationId !== '');
        $plan['clearGlobal'] = $targetsDefaultStore && ($globalLocationId !== '');
        $plan['outcome'] = ($plan['clearStore'] || $plan['clearGlobal']) ? 'cleared' : 'none';
        return $plan;
    }

    // Même boutique Shopify : une valeur déjà renseignée n'est jamais écrasée... tant qu'elle désigne un emplacement
    // que Shopify connaît encore. Une valeur absente de la liste renvoyée (saisie erronée, emplacement supprimé) est
    // remplacée par la détection ; quand la liste n'est pas exploitable (échec de lecture), on ne peut rien valider :
    // la valeur est conservée.
    $storeValid = ($storeLocationId !== '') && (!$listComplete || $chosen === null || doli2shopOAuthLocationIdInList($storeLocationId, $locations));
    $globalValid = ($globalLocationId !== '') && (!$listComplete || $chosen === null || doli2shopOAuthLocationIdInList($globalLocationId, $locations));

    if (!$targetsDefaultStore) {
        if ($storeValid) {
            $plan['outcome'] = 'kept';
            $plan['locationId'] = $storeLocationId;
            return $plan;
        }
    } else {
        if ($storeValid && $globalValid) {
            $plan['outcome'] = 'kept';
            $plan['locationId'] = $storeLocationId;
            return $plan;
        }
        if ($storeValid || $globalValid) {
            // Après une déconnexion (constante supprimée, colonne conservée) ou l'inverse : le côté vide (ou périmé)
            // est restauré depuis l'autre.
            $plan['outcome'] = 'restored';
            $plan['locationId'] = $storeValid ? $storeLocationId : $globalLocationId;
            $plan['writeStore'] = !$storeValid;
            $plan['writeGlobal'] = !$globalValid;
            return $plan;
        }
    }

    if ($chosen !== null) {
        $plan['outcome'] = 'detected';
        $plan['locationId'] = $chosen['id'];
        $plan['name'] = $chosen['name'];
        $plan['writeStore'] = true;
        $plan['writeGlobal'] = $targetsDefaultStore;
    }
    return $plan;
}

/**
 * L'identifiant d'emplacement (numérique ou GID) figure-t-il dans la liste `ShopifyApi::getLocations()` ?
 *
 * @param  string $locationId Identifiant à vérifier
 * @param  array  $locations  Résultat de `ShopifyApi::getLocations()`
 * @return bool
 * @since  2.6.3
 */
function doli2shopOAuthLocationIdInList(string $locationId, array $locations): bool
{
    $needle = trim($locationId);
    if (strpos($needle, 'gid://') !== false) {
        $needle = (string) preg_replace('/.*\//', '', $needle);
    }
    if ($needle === '') {
        return false;
    }
    foreach ($locations as $location) {
        if (!is_array($location) || !isset($location['id']) || !is_scalar($location['id'])) {
            continue;
        }
        $candidate = trim((string) $location['id']);
        if (strpos($candidate, 'gid://') !== false) {
            $candidate = (string) preg_replace('/.*\//', '', $candidate);
        }
        if ($candidate === $needle) {
            return true;
        }
    }
    return false;
}

/**
 * Applique le plan de `doli2shopPlanOAuthLocationWrite()` après une connexion OAuth : lit les deux valeurs
 * existantes, écrit `stores.location_id` par `StoreService::update()` (retour contrôlé), la constante globale
 * seulement pour la boutique par défaut, et journalise (`LOG_WARNING` quand rien n'est détecté, jamais de jeton).
 * Jamais bloquant : la connexion reste un succès, aucune exception ne sort.
 *
 * @param  object      $db                  Connexion Dolibarr
 * @param  object      $storeService        `StoreService` (ou double)
 * @param  object|null $store               Boutique connectée, relue après le commit (null = relecture échouée)
 * @param  int         $storeId             Rowid de la boutique connectée
 * @param  bool        $targetsDefaultStore La boutique connectée est la boutique par défaut
 * @param  bool        $shopChanged         `doli2shopOAuthShopChanged()` calculé AVANT la mise à jour de la boutique
 * @param  array       $locations           Résultat de `ShopifyApi::getLocations()`
 * @param  int         $entity              Entité courante
 * @param  bool        $listComplete        La liste est complète (cf. `doli2shopPlanOAuthLocationWrite()`)
 * @return array{outcome:string,locationId:string,storeWritten:bool,globalWritten:bool,failed:bool}
 * @since  2.6.3
 */
function doli2shopApplyOAuthLocationPlan($db, $storeService, $store, int $storeId, bool $targetsDefaultStore, bool $shopChanged, array $locations, int $entity, bool $listComplete = true): array
{
    $result = array('outcome' => 'skipped', 'locationId' => '', 'storeWritten' => false, 'globalWritten' => false, 'failed' => false);
    $kind = $targetsDefaultStore ? 'default' : 'secondary';

    try {
        $globalLocationId = $targetsDefaultStore ? (string) getDolGlobalString('DOLI2SHOP_LOCATION_ID', '') : '';
        $storeReadFailed = ($storeId > 0 && !is_object($store));

        if ($storeReadFailed && !$targetsDefaultStore) {
            // Secondaire : aucune source de repli (la constante globale n'est PAS son emplacement).
            dol_syslog(
                "Doli2Shop OAuth: emplacement non traité pour la boutique #" . $storeId . " (" . $kind
                . ") - relecture de la boutique impossible, aucune valeur écrite ni effacée",
                LOG_WARNING
            );
            $result['failed'] = true;
            return $result;
        }

        if ($storeReadFailed) {
            // Défaut : la constante globale est sa seconde source. La colonne est supposée alignée sur elle (jamais
            // récrite à l'aveugle) ; seul un changement de boutique Shopify réécrit ou efface les deux.
            dol_syslog(
                "Doli2Shop OAuth: relecture de la boutique par défaut #" . $storeId
                . " impossible - emplacement traité à partir de la constante globale",
                LOG_WARNING
            );
            $storeLocationId = $globalLocationId;
        } else {
            $storeLocationId = ($storeId > 0 && isset($store->location_id) && is_scalar($store->location_id)) ? (string) $store->location_id : '';
        }

        $plan = doli2shopPlanOAuthLocationWrite($locations, $targetsDefaultStore, $storeLocationId, $globalLocationId, $shopChanged, $listComplete);
        $result['outcome'] = $plan['outcome'];
        $result['locationId'] = $plan['locationId'];

        if (($plan['writeStore'] || $plan['clearStore']) && $storeId > 0) {
            $newStoreValue = $plan['clearStore'] ? null : $plan['locationId'];
            if ($storeService->update($storeId, array('location_id' => $newStoreValue)) < 0) {
                $result['failed'] = true;
                dol_syslog(
                    "Doli2Shop OAuth: echec ecriture stores.location_id (boutique #" . $storeId . "): " . $db->lasterror(),
                    LOG_ERR
                );
            } else {
                $result['storeWritten'] = true;
            }
        }

        if ($plan['writeGlobal']) {
            if (dolibarr_set_const($db, 'DOLI2SHOP_LOCATION_ID', $plan['locationId'], 'chaine', 0, '', $entity) <= 0) {
                $result['failed'] = true;
                dol_syslog("Doli2Shop OAuth: echec ecriture DOLI2SHOP_LOCATION_ID: " . $db->lasterror(), LOG_ERR);
            } else {
                $result['globalWritten'] = true;
            }
        } elseif ($plan['clearGlobal']) {
            if (dolibarr_del_const($db, 'DOLI2SHOP_LOCATION_ID', $entity) < 0) {
                $result['failed'] = true;
                dol_syslog("Doli2Shop OAuth: echec suppression DOLI2SHOP_LOCATION_ID: " . $db->lasterror(), LOG_ERR);
            } else {
                $result['globalWritten'] = true;
            }
        }

        $where = $targetsDefaultStore
            ? "a saisir dans Parametres (champ Emplacement)"
            : "a saisir dans Boutique(s) > modifier (champ Emplacement)";
        $storeInfo = "boutique #" . $storeId . " (" . $kind . ")";
        switch ($plan['outcome']) {
            case 'detected':
                $name = preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $plan['name']);
                $name = function_exists('mb_substr') ? mb_substr((string) $name, 0, 80) : substr((string) $name, 0, 80);
                dol_syslog(
                    "Doli2Shop OAuth: emplacement detecte pour la " . $storeInfo . " : " . $plan['locationId']
                    . " (" . $name . ", " . (int) $plan['count'] . " emplacement(s))" . ($shopChanged ? " - boutique Shopify changee" : ''),
                    LOG_INFO
                );
                break;
            case 'restored':
                dol_syslog("Doli2Shop OAuth: emplacement " . $plan['locationId'] . " restaure pour la " . $storeInfo . " depuis l'autre source", LOG_INFO);
                break;
            case 'kept':
                dol_syslog("Doli2Shop OAuth: emplacement deja renseigne conserve pour la " . $storeInfo, LOG_DEBUG);
                break;
            case 'cleared':
                dol_syslog(
                    "Doli2Shop OAuth: emplacement non recupere pour la " . $storeInfo . " - boutique Shopify changee, valeur de l'ancienne boutique effacee ; "
                    . $where,
                    LOG_WARNING
                );
                break;
            default:
                dol_syslog("Doli2Shop OAuth: emplacement non recupere pour la " . $storeInfo . " - " . $where, LOG_WARNING);
                break;
        }
    } catch (\Throwable $e) {
        $result['failed'] = true;
        dol_syslog("Doli2Shop OAuth: emplacement - erreur inattendue (" . get_class($e) . "): " . $e->getMessage(), LOG_ERR);
    }

    return $result;
}

/**
 * Délai (secondes) avant une nouvelle détection d'emplacement pour une boutique secondaire : sans lui, chaque passage
 * de tâche planifiée (et chaque lot manuel de produits) rappellerait Shopify. 6 h quand Shopify a répondu correctement
 * mais n'a renvoyé aucun emplacement exploitable ; 15 min quand la lecture elle-même a échoué (réseau, limitation de
 * débit, 5xx, jeton refusé, exception) : la cause est probablement passagère.
 *
 * @param  bool $transient true = la lecture a échoué (délai court)
 * @return int
 * @since  2.6.3
 */
function doli2shopLocationDetectionBackoffSeconds(bool $transient = false): int
{
    return $transient ? 900 : 21600;
}

/**
 * Nom de la constante qui mémorise, par boutique, l'horodatage avant lequel la détection n'est pas retentée.
 *
 * @param  int $storeId Rowid de la boutique
 * @return string
 * @since  2.6.3
 */
function doli2shopLocationDetectionRetryConstName(int $storeId): string
{
    return 'DOLI2SHOP_LOCATION_DETECT_RETRY_AFTER_' . $storeId;
}

/**
 * Mémo PAR REQUÊTE (ou par exécution de tâche planifiée) de l'échéance « pas avant » de la prochaine détection, par
 * boutique : une seule tentative par boutique tant que l'échéance n'est pas atteinte, même si l'écriture de l'attente en
 * base est annulée (rollback d'une transaction englobante, base momentanément indisponible). L'échéance
 * est comparée à l'horloge : un traitement long retente une fois le délai (15 min / 6 h) écoulé.
 *
 * @param  string|null $key       '<entité>:<boutique>' à mémoriser ; null = lecture seule
 * @param  int         $notBefore Horodatage avant lequel on ne retente pas (avec $key)
 * @param  bool        $reset     true = vide le mémo (tests)
 * @return array<string,int>      Échéances par clé
 * @since  2.6.3
 */
function doli2shopLocationDetectionRequestMemo(?string $key = null, int $notBefore = 0, bool $reset = false): array
{
    static $memo = array();
    if ($reset) {
        $memo = array();
    }
    if ($key !== null) {
        $memo[$key] = $notBefore;
    }
    return $memo;
}

/**
 * Supprime l'attente de détection d'emplacement d'une boutique (boutique supprimée, déconnectée ou reconnectée).
 * Jamais bloquant.
 *
 * @param  object $db      Connexion Dolibarr
 * @param  int    $storeId Rowid de la boutique
 * @param  int    $entity  Entité
 * @return void
 * @since  2.6.3
 */
function doli2shopClearLocationDetectionRetry($db, int $storeId, int $entity): void
{
    if ($storeId <= 0) {
        return;
    }
    try {
        dolibarr_del_const($db, doli2shopLocationDetectionRetryConstName($storeId), $entity);
    } catch (\Throwable $e) {
        // Jamais bloquant.
    }
}

/**
 * REGISTRE UNIQUE des constantes `llx_const` suffixées par le rowid d'une boutique (noms exacts, jamais de motif).
 *
 * Les 9 familles, dans l'ordre fixe du groupe `all` :
 *  - groupe `marqueur` : 1. `DOLI2SHOP_OAUTH_CONNECTED_AT_<id>` (marqueur « Connecté le », boutique secondaire) ;
 *  - groupe `echecs`   : 2-4. `DOLI2SHOP_TOKEN_EXCHANGE_FAIL_{SINCE,COUNT,LAST}_<id>` (série d'échecs du jeton ; noms
 *    construits par ShopifyApi::tokenExchangeFailureConstantName(), source unique de la règle de suffixe) ;
 *  - groupe `technique`: 5. `DOLI2SHOP_LOCATION_DETECT_RETRY_AFTER_<id>` (attente de détection d'emplacement),
 *    6. `DOLI2SHOP_PRODUCT_IMPORT_CURSOR_<id>` (curseur d'import produits), 7. `DOLI2SHOP_CRON_PASS_ROTATION_<id>`
 *    (rotation des passes CRON), 8. `DOLI2SHOP_MAX_PRODUCT_OPTIONS_<id>` (cache du plafond d'options),
 *    9. `DOLI2SHOP_UNLINKED_CHILDREN_FP_<id>` (empreinte des enfants déliés).
 * Volontairement ABSENTS : les clés par domaine (md5) `LICENSE_STATUS*`, `SYNC_GATE_LAST_VALID_AT_*`, les clés par entité
 * (`LATEST_VERSION*`) et la liste JSON `DOLI2SHOP_PRODUCT_EXPORT_SKIPPED_STORES` (constante unique : on en RETIRE l'id, cf.
 * doli2shopForgetProductExportSkippedStore(), on ne la supprime pas).
 * Un `$storeId <= 0` ou un groupe inconnu rend array() : les noms nus (boutique par défaut) ne sont JAMAIS produits.
 * Toute modification d'un nom se fait ici ET chez l'écrivain (garde StoreScopedConstantsRegistryGuardTest).
 *
 * @param  int    $storeId Rowid de la boutique
 * @param  string $group   `all` (défaut), `marqueur`, `echecs` ou `technique`
 * @return string[]        Noms exacts, ordre fixe
 * @since  2.6.3
 */
function doli2shopStoreScopedConstantNames(int $storeId, string $group = 'all'): array
{
    if ($storeId <= 0) {
        return array();
    }
    $marqueur = array('DOLI2SHOP_OAUTH_CONNECTED_AT_' . $storeId);
    $echecs = array();
    if ($group === 'all' || $group === 'echecs') {
        if (!class_exists('ShopifyApi', false)) {
            require_once dirname(__FILE__) . '/../class/LoggerTrait.php'; // trait utilisé par ShopifyApi
            require_once dirname(__FILE__) . '/../class/shopifyapi.class.php';
        }
        foreach (array(\ShopifyApi::TOKEN_EXCHANGE_FAIL_SINCE_CONST, \ShopifyApi::TOKEN_EXCHANGE_FAIL_COUNT_CONST, \ShopifyApi::TOKEN_EXCHANGE_FAIL_LAST_CONST) as $failBase) {
            $echecs[] = \ShopifyApi::tokenExchangeFailureConstantName($storeId, false, $failBase);
        }
    }
    $technique = array(
        doli2shopLocationDetectionRetryConstName($storeId),
        'DOLI2SHOP_PRODUCT_IMPORT_CURSOR_' . $storeId,
        'DOLI2SHOP_CRON_PASS_ROTATION_' . $storeId,
        'DOLI2SHOP_MAX_PRODUCT_OPTIONS_' . $storeId,
        'DOLI2SHOP_UNLINKED_CHILDREN_FP_' . $storeId,
    );
    switch ($group) {
        case 'marqueur':
            return $marqueur;
        case 'echecs':
            return $echecs;
        case 'technique':
            return $technique;
        case 'all':
            return array_merge($marqueur, $echecs, $technique);
        default:
            return array();
    }
}

/**
 * Nom de la constante `llx_const` (par entité) qui porte la carte des échecs consécutifs d'écriture d'état des images
 * ({"<boutique>:<ligne porteuse>": échecs}). Valeur identique à ImportProducts::IMAGE_STATE_FAILURE_COUNTERS_CONST (test d'égalité).
 *
 * @return string
 * @since  2.6.11
 */
function doli2shopImageStateFailuresConstName(): string
{
    return 'DOLI2SHOP_IMAGE_STATE_WRITE_FAILURES';
}

/**
 * Décode la valeur brute de la carte des échecs. Fonction pure. Seules les entrées `<boutique>:<ligne>` à compteur strictement positif sont gardées.
 *
 * @param  mixed $raw Valeur brute lue en base (absente : chaîne vide ou null)
 * @return array<string,int>|null Carte, ou null si la valeur existe mais n'est pas un objet JSON lisible (la carte ne doit alors JAMAIS être réécrite)
 * @since  2.6.11
 */
function doli2shopImageStateFailuresDecode($raw): ?array
{
    if ($raw === null || trim((string) $raw) === '') {
        return array();
    }
    $decoded = json_decode((string) $raw, true);
    if (!is_array($decoded)) {
        return null;
    }
    $map = array();
    foreach ($decoded as $key => $count) {
        if (is_string($key) && preg_match('/^\d+:\d+$/', $key) === 1 && is_numeric($count) && (int) $count > 0) {
            $map[$key] = (int) $count;
        }
    }
    return $map;
}

/**
 * Applique des changements RELATIFS à la carte des échecs. Fonction pure. Chaque changement est `array('reset' => bool, 'inc' => int)` : remise à zéro éventuelle, puis ajout de `inc`
 * (borné à `$capValue`). Une entrée touchée passe en FIN de carte (ordre = dernière mise à jour). Au-delà de `$maxEntries`, on évince d'abord les entrées les plus anciennes SOUS le plafond ;
 * une entrée au plafond (`$capValue`), qui est celle qui protège le quota de l'API Shopify, n'est évincée que si toutes les entrées le sont. Une entrée écrite par ce passage n'est jamais évincée par lui.
 *
 * @param  array<string,int>                          $map        Carte relue juste avant l'écriture
 * @param  array<string,array{reset:bool,inc:int}>    $changes    Changements relatifs par clé
 * @param  int                                        $maxEntries Entrées au plus
 * @param  int                                        $capValue   Plafond d'échecs consécutifs
 * @return array<string,int>
 * @since  2.6.11
 */
function doli2shopImageStateFailuresApply(array $map, array $changes, int $maxEntries, int $capValue): array
{
    $touched = array();
    foreach ($changes as $key => $change) {
        $reset = !empty($change['reset']);
        $inc = isset($change['inc']) ? max(0, (int) $change['inc']) : 0;
        if (!$reset && $inc === 0) {
            continue;
        }
        $value = $reset ? 0 : (isset($map[$key]) ? (int) $map[$key] : 0);
        $value = min($capValue, $value + $inc);
        unset($map[$key]);
        if ($value > 0) {
            $map[$key] = $value;
            $touched[$key] = true;
        }
    }
    while (count($map) > $maxEntries) {
        $victim = null;
        $oldestCapped = null;
        foreach ($map as $key => $value) {
            if (isset($touched[$key])) {
                continue;   // jamais une entrée écrite par CE passage (elle s'évincerait elle-même)
            }
            if ((int) $value < $capValue) {
                $victim = $key;
                break;
            }
            if ($oldestCapped === null) {
                $oldestCapped = $key;
            }
        }
        if ($victim === null) {
            $victim = $oldestCapped;
        }
        if ($victim === null) {
            reset($map);   // tout vient d'être écrit par ce passage (plus de changements que d'entrées permises) : la plus ancienne
            $victim = key($map);
        }
        unset($map[$victim]);
    }
    return $map;
}

/**
 * Lit la carte des échecs (SANS verrou, pour les décisions du cycle). Filtrée par entité. Deux situations distinctes (R5, Edge R5-E2) : la LECTURE a échoué (null : rien n'est écrit, on ne sait rien) ;
 * la valeur est LUE mais indécodable (tronquée, scalaire, éditée à la main) : carte vide rendue et `$unreadableValue` posé, la valeur sera REMPLACÉE par le prochain flush (compteur régénérable).
 *
 * @param  object    $db              Connexion Dolibarr
 * @param  int       $entity          Entité
 * @param  bool|null $unreadableValue Posé à vrai (sortie) si la valeur existe mais n'est pas décodable
 * @return array<string,int>|null Carte ({} si la constante est absente ou sa valeur indécodable), null si la lecture a échoué
 * @since  2.6.11
 */
function doli2shopImageStateFailuresRead($db, int $entity, &$unreadableValue = null): ?array
{
    $unreadableValue = false;
    try {
        $result = $db->query("SELECT value FROM " . MAIN_DB_PREFIX . "const WHERE name = '" . $db->escape(doli2shopImageStateFailuresConstName()) . "' AND entity = " . (int) $entity);
        if (!$result) {
            return null;
        }
        $row = $db->fetch_object($result);
        $db->free($result);
        $map = doli2shopImageStateFailuresDecode(is_object($row) && isset($row->value) ? $row->value : null);
        if ($map === null) {
            $unreadableValue = true;
            return array();
        }
        return $map;
    } catch (\Throwable $e) {
        return null;
    }
}

// Attente maximale (secondes) d'un verrou de ligne pendant l'écriture de la carte des échecs (flush d'un cycle CRON) : jamais plus longue que la valeur de session déjà fixée.
if (!defined('DOLI2SHOP_IMAGE_STATE_FLUSH_LOCK_WAIT_SECONDS')) {
    define('DOLI2SHOP_IMAGE_STATE_FLUSH_LOCK_WAIT_SECONDS', 3);
}

/**
 * Lecture-modification-écriture ATOMIQUE de la carte des échecs : une transaction, la ligne de la constante est lue `FOR UPDATE` (un second écrivain attend ou échoue, il n'écrase jamais),
 * la carte est transformée par `$mutator` sur la valeur RELUE, puis écrite par dolibarr_set_const() / dolibarr_del_const() avec l'entité explicite (plus de DELETE + INSERT bruts).
 * Lecture en échec, écriture refusée, exception, ou transaction déjà ouverte sur la connexion (R5 : le COMMIT interne ne serait qu'un décrément, rien ne serait écrit) : AUCUNE écriture, retour false.
 * Valeur LUE mais indécodable (R5, Edge R5-E2) : remplacée par la carte issue de `$mutator(array())` (compteur régénérable), LOG_ERR une fois, nom de la constante seul (jamais la valeur).
 * L'attente d'un verrou de ligne est bornée (DOLI2SHOP_IMAGE_STATE_FLUSH_LOCK_WAIT_SECONDS, jamais relevée au-dessus de la valeur de session), valeur rétablie ensuite.
 *
 * @param  object   $db      Connexion Dolibarr (hors transaction)
 * @param  int      $entity  Entité
 * @param  callable $mutator function(array $map): array — nouvelle carte (fonction pure)
 * @return bool true si la carte est à jour en base (écrite, ou déjà identique) ; false sinon (rien n'a été écrit)
 * @since  2.6.11
 */
function doli2shopImageStateFailuresUpdate($db, int $entity, callable $mutator): bool
{
    $constName = doli2shopImageStateFailuresConstName();
    if (isset($db->transaction_opened) && (int) $db->transaction_opened > 0) {
        return false;   // jamais dans la transaction d'un autre : le commit interne ne serait qu'un décrément, le rollback interne aussi
    }
    $began = false;
    $previousLockWait = doli2shopSetSessionLockWaitTimeout($db, DOLI2SHOP_IMAGE_STATE_FLUSH_LOCK_WAIT_SECONDS);
    if ($previousLockWait !== null && $previousLockWait < DOLI2SHOP_IMAGE_STATE_FLUSH_LOCK_WAIT_SECONDS) {
        doli2shopSetSessionLockWaitTimeout($db, $previousLockWait);   // déjà plus court : jamais relevé
        $previousLockWait = null;
    }
    try {
        dol_include_once('/core/lib/admin.lib.php');
        $db->begin();
        $began = true;
        $result = $db->query("SELECT value FROM " . MAIN_DB_PREFIX . "const WHERE name = '" . $db->escape($constName) . "' AND entity = " . (int) $entity . " FOR UPDATE");
        if (!$result) {
            $db->rollback();
            return false;
        }
        $row = $db->fetch_object($result);
        $db->free($result);
        $map = doli2shopImageStateFailuresDecode(is_object($row) && isset($row->value) ? $row->value : null);
        $replacesUnreadableValue = ($map === null);
        if ($replacesUnreadableValue) {
            $map = array();
        }
        $newMap = $mutator($map);
        if (!$replacesUnreadableValue && $newMap === $map) {
            if ((int) $db->commit() > 0) {
                return true;
            }
            $db->rollback();
            return false;
        }
        // Nom LITTÉRAL aux deux appels (garde OAuthTokenTripletWriterGuardTest : jamais un nom construit) ; égal à doli2shopImageStateFailuresConstName() (test).
        $written = empty($newMap)
            ? dolibarr_del_const($db, 'DOLI2SHOP_IMAGE_STATE_WRITE_FAILURES', $entity)
            : dolibarr_set_const($db, 'DOLI2SHOP_IMAGE_STATE_WRITE_FAILURES', json_encode($newMap), 'chaine', 0, '', $entity);
        if ((int) $written <= 0) {
            $db->rollback();
            return false;
        }
        if ((int) $db->commit() > 0) {
            if ($replacesUnreadableValue) {
                dol_syslog('doli2shopImageStateFailuresUpdate - la constante ' . $constName . ' (entité ' . (int) $entity . ') portait une valeur illisible : remplacée par la carte des échecs du cycle', LOG_ERR);
            }
            return true;
        }
        $db->rollback();
        return false;
    } catch (\Throwable $e) {
        if ($began) {
            try {
                $db->rollback();
            } catch (\Throwable $rollbackError) {
                // jamais bloquant
            }
        }
        return false;
    } finally {
        if ($previousLockWait !== null) {
            doli2shopSetSessionLockWaitTimeout($db, $previousLockWait);
        }
    }
}

/**
 * Retire de la carte des échecs les entrées d'une boutique SUPPRIMÉE (clés `<boutique>:<ligne>`), pour l'entité donnée. Même écriture atomique que le cycle d'images.
 *
 * @param  object $db      Connexion Dolibarr
 * @param  int    $storeId Rowid de la boutique (> 0)
 * @param  int    $entity  Entité
 * @return bool true si la carte ne porte plus aucune entrée de cette boutique (ou n'existe pas), false si la purge n'a pas pu être écrite
 * @since  2.6.11
 */
function doli2shopImageStateFailuresPurgeStore($db, int $storeId, int $entity): bool
{
    if ($storeId <= 0) {
        return true;
    }
    $prefix = $storeId . ':';
    // Lecture simple d'abord : rien à retirer (cas courant) = aucune transaction ; lecture en échec = échec signalé, valeur indécodable = remplacée (R5).
    $unreadableValue = false;
    $current = doli2shopImageStateFailuresRead($db, $entity, $unreadableValue);
    if ($current === null) {
        return false;
    }
    $hasStoreEntry = $unreadableValue;   // valeur indécodable (R5) : remplacée par l'écriture ci-dessous

    foreach (array_keys($current) as $key) {
        if (strpos((string) $key, $prefix) === 0) {
            $hasStoreEntry = true;
            break;
        }
    }
    if (!$hasStoreEntry) {
        return true;
    }
    return doli2shopImageStateFailuresUpdate($db, $entity, function (array $map) use ($prefix) {
        foreach (array_keys($map) as $key) {
            if (strpos((string) $key, $prefix) === 0) {
                unset($map[$key]);
            }
        }
        return $map;
    });
}

/**
 * Supprime les constantes par boutique (registre doli2shopStoreScopedConstantNames(), groupe `all`) d'une boutique
 * SUPPRIMÉE, pour l'entité donnée. Jamais bloquant : un refus ou une exception est journalisé (nom seul, jamais la valeur) et
 * la suppression suivante est tentée.
 *
 * @param  object $db      Connexion Dolibarr
 * @param  int    $storeId Rowid de la boutique
 * @param  int    $entity  Entité
 * @return string[]        Noms dont la suppression a échoué (vide = tout est supprimé)
 * @since  2.6.3
 */
function doli2shopClearStoreScopedConstants($db, int $storeId, int $entity): array
{
    $failed = array();
    if ($storeId <= 0) {
        return $failed;
    }
    dol_include_once('/core/lib/admin.lib.php');
    try {
        $constNames = doli2shopStoreScopedConstantNames($storeId, 'all');
    } catch (\Throwable $e) {
        // Chargement de ShopifyApi impossible (vendor absent, paquet incomplet) : la boutique est déjà supprimée, jamais fatal.
        dol_syslog('doli2shopClearStoreScopedConstants - registre des constantes par boutique indisponible, nettoyage ignoré (' . get_class($e) . ')', LOG_WARNING);
        return $failed;
    }
    // Un cycle CRON d'import en cours tient son verrou de ligne sur `llx_const` jusqu'à son COMMIT (ex. cache du plafond
    // d'options écrit dans la transaction englobante) : sans borne, chaque DELETE bloqué attendrait `innodb_lock_wait_timeout`
    // (50 s par défaut) puis le cœur afficherait une erreur SQL. Attente bornée à quelques secondes, valeur de session rétablie.
    $previousLockWait = doli2shopSetSessionLockWaitTimeout($db, DOLI2SHOP_CLEANUP_LOCK_WAIT_SECONDS);
    try {
        foreach ($constNames as $constName) {
            try {
                if (dolibarr_del_const($db, $constName, $entity) <= 0) {
                    $failed[] = $constName;
                    dol_syslog('doli2shopClearStoreScopedConstants - suppression refusée (' . $constName . '), non bloquant', LOG_WARNING);
                }
            } catch (\Throwable $e) {
                $failed[] = $constName;
                dol_syslog('doli2shopClearStoreScopedConstants - suppression refusée (' . $constName . '), non bloquant', LOG_WARNING);
            }
        }
        // Carte des échecs d'écriture d'état des images (2.6.11) : constante UNIQUE par entité (hors registre : son nom n'est pas suffixé), dont les entrées `<boutique>:<ligne>` de cette boutique sont retirées. DANS la fenêtre d'attente bornée (un verrou tenu par un cycle ne bloque pas la suppression 50 s).
        try {
            if (!doli2shopImageStateFailuresPurgeStore($db, $storeId, $entity)) {
                $failed[] = doli2shopImageStateFailuresConstName();
                dol_syslog('doli2shopClearStoreScopedConstants - purge de la carte des échecs d\'écriture d\'état des images refusée, non bloquant', LOG_WARNING);
            }
        } catch (\Throwable $e) {
            $failed[] = doli2shopImageStateFailuresConstName();
        }
    } finally {
        if ($previousLockWait !== null) {
            doli2shopSetSessionLockWaitTimeout($db, $previousLockWait);
        }
    }
    return $failed;
}

// Attente maximale (secondes) d'un verrou de ligne pendant le nettoyage des constantes d'une boutique supprimée.
if (!defined('DOLI2SHOP_CLEANUP_LOCK_WAIT_SECONDS')) {
    define('DOLI2SHOP_CLEANUP_LOCK_WAIT_SECONDS', 3);
}

/**
 * Fixe `innodb_lock_wait_timeout` de la SESSION (MySQL / MariaDB) et rend l'ancienne valeur, pour la rétablir ensuite.
 * Jamais bloquant : null (rien changé) si la valeur n'est pas lisible ou si la requête est refusée.
 *
 * @param  object $db      Connexion Dolibarr
 * @param  int    $seconds Nouvelle attente (secondes, >= 1)
 * @return int|null        Ancienne valeur, null si inchangée
 * @since  2.6.3
 */
function doli2shopSetSessionLockWaitTimeout($db, int $seconds): ?int
{
    try {
        $resql = $db->query('SELECT @@SESSION.innodb_lock_wait_timeout AS lock_wait');
        if (!is_object($resql)) {
            return null;
        }
        $row = ($db->num_rows($resql) > 0) ? $db->fetch_object($resql) : null;
        $db->free($resql);
        if (!is_object($row) || !isset($row->lock_wait) || !ctype_digit((string) $row->lock_wait)) {
            return null;
        }
        $previous = (int) $row->lock_wait;
        if ($seconds < 1 || !$db->query('SET SESSION innodb_lock_wait_timeout = ' . (int) $seconds)) {
            return null;
        }
        return $previous;
    } catch (\Throwable $e) {
        return null;
    }
}

/**
 * Lit la valeur d'une constante `llx_const` POUR UNE ENTITÉ DONNÉE (les tâches planifiées ne tournent pas toujours
 * dans l'entité de la constante : `$conf->global` n'est pas fiable ici). '' si absente ou en cas d'erreur SQL.
 *
 * @param  object $db     Connexion Dolibarr
 * @param  string $name   Nom de la constante
 * @param  int    $entity Entité
 * @return string
 * @since  2.6.3
 */
function doli2shopReadEntityConstValue($db, string $name, int $entity): string
{
    $sql = "SELECT value FROM " . MAIN_DB_PREFIX . "const WHERE name = '" . $db->escape($name) . "' AND entity = " . (int) $entity;
    $resql = $db->query($sql);
    if (!$resql) {
        return '';
    }
    $row = ($db->num_rows($resql) > 0) ? $db->fetch_object($resql) : null;
    $db->free($resql);
    return (is_object($row) && isset($row->value)) ? (string) $row->value : '';
}

/**
 * Nom (source unique) de la constante globale qui porte la liste JSON des identifiants de boutiques dont le dernier passage
 * d'export de produits a été ignoré (ex. `[2,3]`). Écrivain : ImportProductsCron::markExportSkipped() ; nettoyeur à la
 * suppression d'une boutique : doli2shopForgetProductExportSkippedStore().
 *
 * @return string
 * @since  2.6.3
 */
function doli2shopProductExportSkippedStoresConstName(): string
{
    return 'DOLI2SHOP_PRODUCT_EXPORT_SKIPPED_STORES';
}

/**
 * Retire l'identifiant d'une boutique SUPPRIMÉE de la liste JSON des boutiques à export ignoré (entité donnée), pour qu'un
 * rowid réattribué ne la réhérite pas. Écrit seulement si l'identifiant figure dans la liste (même format que
 * markExportSkipped() : entiers triés, liste vide = `[]`, constante conservée) ; valeur absente ou illisible : rien. Écriture
 * à attente de verrou bornée (DOLI2SHOP_CLEANUP_LOCK_WAIT_SECONDS), valeur de session rétablie. Jamais bloquant : un refus ou
 * une exception est journalisé (nom seul, jamais la valeur).
 *
 * @param  object $db      Connexion Dolibarr
 * @param  int    $storeId Rowid de la boutique supprimée
 * @param  int    $entity  Entité de la boutique
 * @return bool            true = id retiré et écrit ; false = rien à faire ou écriture refusée
 * @since  2.6.3
 */
function doli2shopForgetProductExportSkippedStore($db, int $storeId, int $entity): bool
{
    if ($storeId <= 0) {
        return false;
    }
    $constName = doli2shopProductExportSkippedStoresConstName();
    $previousLockWait = null;
    try {
        $decoded = json_decode(doli2shopReadEntityConstValue($db, $constName, $entity), true);
        // Seule une LISTE JSON est reconnue (un objet `{"a":2}` est illisible : laissé tel quel, comme markExportSkipped() ne l'écrit jamais).
        if (!is_array($decoded) || array_keys($decoded) !== array_keys(array_values($decoded))) {
            return false;
        }
        // Chaque élément doit être un entier ou une chaîne de chiffres (ce que markExportSkipped() écrit) : sinon la liste est
        // illisible et laissée telle quelle (`[[2]]`, `[true]`, `["x",2]`, `[2.7]`... ne sont jamais normalisés en silence).
        foreach ($decoded as $element) {
            if (!is_int($element) && !(is_string($element) && ctype_digit($element))) {
                return false;
            }
        }
        $ids = array_map('intval', $decoded);
        if (!in_array($storeId, $ids, true)) {
            return false;
        }
        // Mêmes normalisations que markExportSkipped() : sans doublon, trié, indices consécutifs.
        $ids = array_values(array_unique(array_diff($ids, array($storeId))));
        sort($ids);
        dol_include_once('/core/lib/admin.lib.php');
        // Même exposition au verrou de `llx_const` que le nettoyeur des constantes par boutique (DELETE puis INSERT).
        $previousLockWait = doli2shopSetSessionLockWaitTimeout($db, DOLI2SHOP_CLEANUP_LOCK_WAIT_SECONDS);
        if (dolibarr_set_const($db, $constName, json_encode($ids), 'chaine', 0, '', $entity) <= 0) {
            dol_syslog('doli2shopForgetProductExportSkippedStore - écriture refusée (' . $constName . '), non bloquant', LOG_WARNING);
            return false;
        }
        return true;
    } catch (\Throwable $e) {
        dol_syslog('doli2shopForgetProductExportSkippedStore - écriture refusée (' . $constName . '), non bloquant', LOG_WARNING);
        return false;
    } finally {
        if ($previousLockWait !== null) {
            doli2shopSetSessionLockWaitTimeout($db, $previousLockWait);
        }
    }
}

/**
 * État de l'attente de détection d'emplacement d'une boutique : mémo par exécution puis constante « pas avant » en base.
 * Aucun appel réseau, aucune écriture.
 *
 * @param  object   $db      Connexion Dolibarr
 * @param  int      $storeId Rowid de la boutique
 * @param  int      $entity  Entité
 * @param  int|null $now     Horodatage courant (tests)
 * @return array{active:bool,retryAfter:int} `active` = pas de nouvelle tentative avant l'échéance ; `retryAfter` = valeur en base (0 = aucune)
 * @since  2.6.3
 */
function doli2shopLocationDetectionBackoffState($db, int $storeId, int $entity, ?int $now = null): array
{
    $now = ($now === null) ? time() : $now;
    $memoNotBefore = doli2shopLocationDetectionRequestMemo()[$entity . ':' . $storeId] ?? 0;
    $retryAfter = (int) doli2shopReadEntityConstValue($db, doli2shopLocationDetectionRetryConstName($storeId), $entity);
    $remaining = $retryAfter - $now;
    // Une échéance absurdement lointaine (horloge déréglée) ne gèle pas la boutique : au-delà du délai long, ignorée.
    $stored = $retryAfter > 0 && $remaining > 0 && $remaining <= doli2shopLocationDetectionBackoffSeconds();
    return array('active' => ($memoNotBefore > 0 && $now < $memoNotBefore) || $stored, 'retryAfter' => $retryAfter);
}

/**
 * Boutique SECONDAIRE dont la colonne `stores.location_id` est vide : détecte son emplacement avec SON PROPRE jeton
 * (`$shopifyApi` est l'API de cette boutique), l'enregistre dans SA colonne et nulle part ailleurs (la constante
 * globale `DOLI2SHOP_LOCATION_ID` est l'emplacement de la boutique par défaut : jamais touchée). Un échec est
 * mémorisé par boutique (`DOLI2SHOP_LOCATION_DETECT_RETRY_AFTER_<rowid>`, horodatage « pas avant » : 15 min si la lecture a échoué,
 * 6 h si Shopify n'a renvoyé aucun emplacement exploitable ; une seule tentative par boutique et par exécution tant que l'échéance n'est pas atteinte) : aucun nouvel
 * appel Shopify avant l'échéance. Jamais bloquant : aucune exception ne sort.
 *
 * @param  object   $db           Connexion Dolibarr
 * @param  object   $storeService `StoreService` (ou double) : `fetch()` et `update()`
 * @param  object   $shopifyApi   API de la boutique secondaire (`getLocationsWithStatus()`)
 * @param  int      $storeId      Rowid de la boutique
 * @param  int      $entity       Entité
 * @param  int|null $now          Horodatage courant (tests)
 * @param  int|null $maxPages     Plafond de pages de la lecture des emplacements (traitement borné en temps)
 * @return array{status:string,locationId:string} status : skipped (pas une secondaire) | present | backoff | detected | failed
 * @since  2.6.3
 */
function doli2shopAutoDetectSecondaryStoreLocation($db, $storeService, $shopifyApi, int $storeId, int $entity, ?int $now = null, ?int $maxPages = null): array
{
    $result = array('status' => 'skipped', 'locationId' => '');
    $retryConst = doli2shopLocationDetectionRetryConstName($storeId);
    $memoKey = $entity . ':' . $storeId;
    $now = ($now === null) ? time() : $now;

    $markRetryAfter = function (bool $transient) use ($db, $retryConst, $entity, $now, $memoKey) {
        $notBefore = $now + doli2shopLocationDetectionBackoffSeconds($transient);
        doli2shopLocationDetectionRequestMemo($memoKey, $notBefore);
        try {
            dolibarr_set_const($db, $retryConst, (string) $notBefore, 'chaine', 0, '', $entity);
        } catch (\Throwable $e) {
            // Jamais bloquant : sans mémorisation, la prochaine requête retentera simplement plus tôt.
        }
    };

    try {
        if ($storeId <= 0) {
            return $result;
        }
        $store = $storeService->fetch($storeId);
        if (!is_object($store) || !isset($store->is_default) || (int) $store->is_default !== 0) {
            return $result;
        }
        $current = trim((string) ($store->location_id ?? ''));
        if ($current !== '') {
            $result['status'] = 'present';
            $result['locationId'] = $current;
            return $result;
        }

        // Une seule tentative par boutique et par exécution (tâche planifiée, lot manuel) tant que l'échéance n'est pas atteinte
        // (la mémorisation en base peut être annulée par un rollback), puis « pas avant » mémorisé en base.
        $backoff = doli2shopLocationDetectionBackoffState($db, $storeId, $entity, $now);
        $retryAfter = $backoff['retryAfter'];
        if ($backoff['active']) {
            $result['status'] = 'backoff';
            return $result;
        }

        if (method_exists($shopifyApi, 'getLocationsWithStatus')) {
            $read = ($maxPages === null) ? $shopifyApi->getLocationsWithStatus() : $shopifyApi->getLocationsWithStatus($maxPages);
            $locations = is_array($read['locations'] ?? null) ? $read['locations'] : array();
            $readOk = !empty($read['ok']);
            $readError = (string) ($read['error'] ?? '');
            $readTruncated = !empty($read['truncated']);
            // Liste TRONQUÉE (plafond de pages) mais lue sans erreur : acceptable ici, car la colonne est VIDE (aucune valeur à
            // remplacer) et tout emplacement actif lu appartient bien à cette boutique ; le choix manuel reste possible.
        } else {
            // Une API qui ne dit pas si sa lecture a réussi ne sert jamais de base à une écriture.
            $locations = array();
            $readOk = false;
            $readTruncated = false;
            $readError = 'API sans etat de lecture';
        }

        if (!$readOk) {
            // La lecture a échoué (réseau, limitation de débit, 5xx, jeton refusé, exception) : attente courte.
            $markRetryAfter(true);
            $result['status'] = 'failed';
            dol_syslog(
                "Doli2Shop: lecture des emplacements Shopify impossible pour la boutique secondaire #" . $storeId
                . " (jeton de la boutique) : " . preg_replace('/[\x00-\x1F\x7F]+/', ' ', $readError)
                . " ; nouvelle tentative dans " . (int) (doli2shopLocationDetectionBackoffSeconds(true) / 60) . " min",
                LOG_WARNING
            );
            return $result;
        }

        $chosen = doli2shopChooseOAuthLocation($locations);
        if ($chosen === null) {
            // Shopify a répondu correctement mais aucun emplacement n'est exploitable : attente longue... sauf si la liste est
            // TRONQUÉE (lecture incomplète ≠ réponse valide vide : un emplacement actif existe peut-être au-delà du plafond) :
            // attente courte.
            $markRetryAfter($readTruncated);
            $result['status'] = 'failed';
            dol_syslog(
                "Doli2Shop: emplacement Shopify non detecte pour la boutique secondaire #" . $storeId
                . " (aucun emplacement exploitable) - a saisir dans Boutique(s) > modifier (champ Emplacement) ; nouvelle tentative dans "
                . (int) (doli2shopLocationDetectionBackoffSeconds() / 3600) . " h",
                LOG_WARNING
            );
            return $result;
        }

        if ($storeService->update($storeId, array('location_id' => $chosen['id'])) < 0) {
            $markRetryAfter(true);
            $result['status'] = 'failed';
            dol_syslog(
                "Doli2Shop: echec ecriture stores.location_id (detection, boutique secondaire #" . $storeId . "): " . $db->lasterror(),
                LOG_ERR
            );
            return $result;
        }

        if ($retryAfter > 0) {
            dolibarr_del_const($db, $retryConst, $entity);
        }
        $result['status'] = 'detected';
        $result['locationId'] = $chosen['id'];
        dol_syslog(
            "Doli2Shop: emplacement Shopify detecte pour la boutique secondaire #" . $storeId . " : " . $chosen['id']
            . " (" . (int) $chosen['count'] . " emplacement(s))",
            LOG_INFO
        );
    } catch (\Throwable $e) {
        $markRetryAfter(true);
        $result['status'] = 'failed';
        $result['locationId'] = '';
        dol_syslog("Doli2Shop: detection de l'emplacement de la boutique secondaire #" . $storeId . " - erreur inattendue (" . get_class($e) . "): " . $e->getMessage(), LOG_ERR);
    }

    return $result;
}

/**
 * Faut-il écrire `DOLI2SHOP_VENDOR` (nom de la boutique Shopify) ? Constante GLOBALE : seulement pour la boutique par
 * défaut, seulement si elle est vide, seulement si Shopify a renvoyé un nom.
 *
 * @param  bool   $targetsDefaultStore La boutique connectée est la boutique par défaut
 * @param  string $currentVendor       Valeur actuelle de la constante
 * @param  mixed  $shopInfo            Résultat de `ShopifyApi::getShopInfo()`
 * @return bool
 * @since  2.6.3
 */
function doli2shopShouldWriteOAuthVendor(bool $targetsDefaultStore, string $currentVendor, $shopInfo): bool
{
    return $targetsDefaultStore
        && $currentVendor === ''
        && is_array($shopInfo)
        && !empty($shopInfo['name']);
}

/**
 * Informations lues chez Shopify juste après une connexion OAuth réussie : emplacement (plan puis écritures, voir
 * `doli2shopApplyOAuthLocationPlan()`) et nom de la boutique (`DOLI2SHOP_VENDOR`, boutique par défaut seulement).
 * Appelé par `admin/oauth_receive.php` APRÈS le commit ; les exceptions remontent à l'appelant (qui les consigne).
 *
 * @param  object      $db                  Connexion Dolibarr
 * @param  object      $storeService        `StoreService` (ou double)
 * @param  object      $shopifyApi          API de la boutique réellement connectée
 * @param  object|null $reconnectedStore    Boutique relue après le commit (null = relecture échouée)
 * @param  int         $effectiveStoreId    Rowid de la boutique connectée (0 = chemin historique)
 * @param  bool        $targetsDefaultStore La boutique connectée est la boutique par défaut
 * @param  bool        $oauthShopChanged    `doli2shopOAuthShopChanged()` calculé AVANT la mise à jour de la boutique
 * @param  int         $entity              Entité courante
 * @return array{location:array|null,vendorWritten:bool}
 * @since  2.6.3
 */
function doli2shopApplyOAuthPostConnectionInfo($db, $storeService, $shopifyApi, $reconnectedStore, int $effectiveStoreId, bool $targetsDefaultStore, bool $oauthShopChanged, int $entity): array
{
    $result = array('location' => null, 'vendorWritten' => false);

    // Connexion réussie (jeton neuf) : l'attente d'une détection ratée avant cette connexion n'a plus lieu d'être.
    doli2shopClearLocationDetectionRetry($db, $effectiveStoreId, $entity);

    if (method_exists($shopifyApi, 'getLocationsWithStatus')) {
        // La décision d'écriture se prend sur une lecture dont on connaît l'ÉTAT : une liste partielle (page suivante en
        // échec) ne doit jamais faire juger « absente » une valeur saisie présente sur une page non lue ; une liste
        // tronquée ne réfute pas non plus une valeur existante (elle reste utilisable pour détecter une colonne vide).
        $read = $shopifyApi->getLocationsWithStatus();
        $locations = is_array($read['locations'] ?? null) ? $read['locations'] : array();
        $readOk = !empty($read['ok']);
        $listComplete = $readOk && empty($read['truncated']);
        $result['location'] = doli2shopApplyOAuthLocationPlan(
            $db,
            $storeService,
            $reconnectedStore,
            $effectiveStoreId,
            $targetsDefaultStore,
            $oauthShopChanged,
            $readOk ? $locations : array(),
            $entity,
            $listComplete
        );
    } else {
        dol_syslog("Doli2Shop OAuth: getLocationsWithStatus method not available, skipping auto-configuration", LOG_INFO);
    }

    if (method_exists($shopifyApi, 'getShopInfo')) {
        $shopInfo = $shopifyApi->getShopInfo();
        if (doli2shopShouldWriteOAuthVendor($targetsDefaultStore, (string) getDolGlobalString('DOLI2SHOP_VENDOR'), $shopInfo)) {
            dolibarr_set_const($db, 'DOLI2SHOP_VENDOR', $shopInfo['name'], 'chaine', 0, '', $entity);
            $result['vendorWritten'] = true;
        }
    }

    return $result;
}

/**
 * Message d'avertissement non bloquant affiché à l'admin quand
 * `doli2shopShouldRunPostConnectionShopifyCalls()` renvoie `false` (finding 3 ci-dessus) : la
 * reconnexion OAuth elle-même a réussi, mais l'auto-configuration de l'emplacement/des webhooks
 * n'a pas pu être tentée pour la boutique concernée.
 *
 * Fonction PURE, testable sans DB.
 *
 * @param  object $langs      Objet Translate Dolibarr (ou stub de test exposant trans())
 * @param  string $storeLabel Libellé d'affichage de la boutique concernée (`doli2shopStoreDisplayLabel()`)
 * @param  int    $storeRowid Identifiant de la boutique concernée
 * @return string
 * @since  2.6.0
 */
function doli2shopBuildOAuthPostConnectionSkippedMessage($langs, string $storeLabel, int $storeRowid): string
{
    return $langs->trans('OAuthPostConnectionSkippedStoreRefetchFailed', doli2shopTransParam($storeLabel), (int) $storeRowid);
}

/**
 * Compte le nombre de boutiques marquées `is_default = 1` dans un tableau de boutiques déjà
 * chargé (`StoreService::getAll()`/résultat de `StoreService::getDefault()` sans `LIMIT`).
 *
 * Fonction PURE partagée — story `doublon-is-default-boutiques-non-empeche` (AC3/AC6, Validate
 * 2026-09-23, point 6) : `StoreService::getDefault()` et `admin/disconnect_oauth.php` avaient
 * chacun leur PROPRE boucle de comptage ad hoc pour la même anomalie (plus d'une ligne
 * `is_default=1` par entity). La migration `update_2.6.0_2.6.0b.sql` ajoute une contrainte unique
 * (`uk_doli2shop_stores_default_key`) qui rend ce cas normalement impossible pour toute écriture
 * postérieure à son application — cette fonction reste une défense en profondeur pour une
 * installation restée en état incohérent AVANT cette migration (ou un état antérieur à toute
 * migration). Les deux appelants gardent leur propre journalisation contextuelle (message et
 * niveau de log différents selon l'écran) ; seule la RÈGLE DE COMPTAGE est mutualisée ici
 * (cf. mémoire projet « corriger la classe pas l'endroit »).
 *
 * @param  object[] $stores Boutiques (au minimum la propriété `is_default`)
 * @return int               Nombre de boutiques `is_default = 1` dans ce tableau
 * @since  2.6.0
 */
function doli2shopCountDefaultStores(array $stores): int
{
    $count = 0;
    foreach ($stores as $store) {
        if (!empty($store->is_default)) {
            $count++;
        }
    }
    return $count;
}

/**
 * Détermine si une boutique VIENT RÉELLEMENT d'être créée comme boutique par défaut, en relisant
 * son état RÉEL après l'INSERT plutôt qu'en faisant confiance à ce qui avait été demandé AVANT
 * (story doublon-is-default-boutiques-non-empeche, Validate 2026-09-23 point 3) :
 * `StoreService::create()` peut avoir SILENCIEUSEMENT démoté la boutique en SECONDAIRE
 * (`is_default=0`) si une AUTRE requête concurrente est devenue défaut entre-temps — race TOCTOU
 * sur l'index unique `uk_doli2shop_stores_default_key` (deux onglets complétant l'OAuth pour deux
 * boutiques DIFFÉRENTES au même instant). Ne jamais faire confiance à une variable calculée AVANT
 * l'INSERT pour décider d'écrire les constantes globales `DOLI2SHOP_*` — sinon une boutique
 * démotée en secondaire ferait quand même pointer les constantes globales vers SON shop,
 * réintroduisant exactement le défaut « deux sources de vérité » du hotfix 2.5.2.
 *
 * Fonction PURE, extraite de `admin/oauth_receive.php` (même motif que les fonctions voisines de
 * ce fichier) : le script top-level n'est pas exécutable en test, cette décision l'est.
 *
 * @param  object|null $createdStoreCheck Relecture de la boutique via `StoreService::fetch()`
 *                                        juste après `create()` (`null` = relecture elle-même
 *                                        échouée, ex. incident transitoire de base)
 * @return bool                           `true` UNIQUEMENT si la boutique relue existe ET porte
 *                                        réellement `is_default = 1`
 * @since  2.6.0
 */
function doli2shopResolveTargetsDefaultStoreAfterCreate($createdStoreCheck): bool
{
    return $createdStoreCheck !== null && (int) ($createdStoreCheck->is_default ?? 0) === 1;
}

/**
 * Décide, après un `create()` ayant demandé `is_default=1`, l'état FINAL de `$targetsDefaultStore`
 * ET quel message (s'il y en a un) doit être affiché à l'admin (findings 1 et 5, review 3 couches
 * 2026-09-26, story doublon-is-default-boutiques-non-empeche).
 *
 * Fonction PURE, extraite de `admin/oauth_receive.php` (même motif que les fonctions voisines de
 * ce fichier : ce script top-level, avec `header()`/`exit`, n'est pas exécutable en test unitaire —
 * cette DÉCISION, elle, doit rester vérifiable indépendamment des accès DB qui l'alimentent).
 *
 * Trois issues possibles :
 * - `'no_race'` : soit `create()` a réussi du premier coup en `is_default=1` (aucune relecture
 *   nécessaire), soit — cas dégénéré non observé en pratique — la relecture après un retry annoncé
 *   montre malgré tout `is_default=1`. Dans les deux cas, `targetsDefaultStore=true`, aucun message.
 * - `'demoted'` : le retry est confirmé par une relecture réussie (`is_default=0`) —
 *   `targetsDefaultStore=false`, message visible (finding 5).
 * - `'unconfirmed'` : le retry a eu lieu mais les DEUX relectures ont échoué (incident transitoire
 *   distinct de la race elle-même, déjà tranchée par `create()`) — `targetsDefaultStore=false` par
 *   prudence (sûr : le retry de `create()` a de toute façon écrit `is_default=0`), message visible
 *   distinct, JAMAIS de bascule silencieuse (finding 1).
 *
 * @param  bool        $wasDemotedByRace `StoreService::lastCreateWasDemotedByDefaultKeyRace()`
 * @param  object|null $firstReread      1er `StoreService::fetch()` — n'a de sens que si
 *                                       `$wasDemotedByRace` est vrai, ignoré sinon
 * @param  object|null $secondReread     2e `StoreService::fetch()`, tenté UNIQUEMENT si
 *                                       `$firstReread === null` — ignoré si `$firstReread` n'est
 *                                       pas `null`
 * @return array{targetsDefaultStore:bool, outcome:'no_race'|'demoted'|'unconfirmed'}
 * @since  2.6.0
 */
function doli2shopResolveDefaultStoreOutcomeAfterCreate(bool $wasDemotedByRace, $firstReread, $secondReread): array
{
    if (!$wasDemotedByRace) {
        return array('targetsDefaultStore' => true, 'outcome' => 'no_race');
    }

    $confirmedReread = ($firstReread !== null) ? $firstReread : $secondReread;

    if ($confirmedReread === null) {
        return array('targetsDefaultStore' => false, 'outcome' => 'unconfirmed');
    }

    $targetsDefaultStore = doli2shopResolveTargetsDefaultStoreAfterCreate($confirmedReread);

    return array(
        'targetsDefaultStore' => $targetsDefaultStore,
        'outcome' => $targetsDefaultStore ? 'no_race' : 'demoted',
    );
}

/**
 * Message d'avertissement VISIBLE À L'ÉCRAN (pas seulement dans dolibarr.log) quand la boutique
 * nouvellement créée avec is_default demandé a été CONFIRMÉE comme démotée en secondaire par une
 * race TOCTOU sur l'index unique uk_doli2shop_stores_default_key (finding 5, review 3 couches
 * 2026-09-26, story doublon-is-default-boutiques-non-empeche) : une autre requête concurrente est
 * devenue boutique par défaut entre-temps. Sans ce message, seul dolibarr.log portait
 * l'information — l'admin croyait avoir connecté SA boutique par défaut.
 *
 * Fonction PURE, testable sans DB (même motif que les fonctions voisines de ce fichier).
 *
 * @param  object $langs      Objet Translate Dolibarr (ou stub de test exposant trans())
 * @param  string $shop       Domaine Shopify de la boutique concernée
 * @param  int    $storeRowid Identifiant de la boutique concernée
 * @return string
 * @since  2.6.0
 */
function doli2shopBuildOAuthDefaultStoreDemotedMessage($langs, string $shop, int $storeRowid): string
{
    return $langs->trans('OAuthDefaultStoreDemotedByRace', doli2shopTransParam($shop), (int) $storeRowid);
}

/**
 * Message d'avertissement VISIBLE À L'ÉCRAN quand l'état réel (par défaut ou secondaire) de la
 * boutique nouvellement créée n'a PAS pu être confirmé après une race TOCTOU sur l'index unique
 * uk_doli2shop_stores_default_key : la relecture post-création (`StoreService::fetch()`) a échoué
 * DEUX fois de suite — incident de base distinct de la race elle-même (finding 1, review 3
 * couches 2026-09-26). La boutique est traitée en SECONDAIRE par prudence (create() a de toute
 * façon écrit is_default=0 pour cette ligne dans son propre retry), mais l'admin doit en être
 * informé explicitement plutôt que de laisser une bascule silencieuse.
 *
 * Fonction PURE, testable sans DB.
 *
 * @param  object $langs      Objet Translate Dolibarr (ou stub de test exposant trans())
 * @param  int    $storeRowid Identifiant de la boutique concernée
 * @return string
 * @since  2.6.0
 */
function doli2shopBuildOAuthDefaultStoreRaceUnconfirmedMessage($langs, int $storeRowid): string
{
    return $langs->trans('OAuthDefaultStoreRaceUnconfirmed', (int) $storeRowid);
}

/**
 * Résout la boutique cible d'une action de déconnexion OAuth (`admin/disconnect_oauth.php`),
 * à partir d'un `store_id` déjà extrait (GETPOST) et de la liste complète des boutiques de
 * l'entité (`StoreService::getAll()`).
 *
 * Fonction PURE — aucun accès `$db`/`$_SESSION`/GETPOST ici (motif `doli2shopResolveOAuthDomainConflict()`),
 * testable par simple tableau d'objets en mémoire.
 *
 * Story `deconnexion-oauth-ignore-le-multi-boutiques.md`, réserve n°5 du Validate du 09/09/2026 :
 * cet écran résout la boutique par un `store_id` porté EXPLICITEMENT par l'URL (lien « Déconnecter »
 * de `admin/setup.php` et lien de confirmation de `admin/disconnect_oauth.php` lui-même), jamais
 * par `$_SESSION['doli2shop_admin_store']` — non fiable entre la page de confirmation et l'exécution
 * (l'admin peut changer de boutique dans un autre onglet entre les deux requêtes). `$requestedStoreId`
 * doit donc être revalidé ICI, à chaque appel, contre la liste réelle des boutiques de l'entité —
 * jamais supposé valide simplement parce qu'il a traversé l'URL.
 *
 * @param  object[] $allStores        Boutiques de l'entité (StoreService::getAll()), avec ->rowid/->is_default
 * @param  int      $requestedStoreId store_id demandé (GETPOST('store_id', 'int')) ; <= 0 = aucune demande explicite
 * @return object|null                Boutique résolue (par id si valide, sinon boutique par défaut),
 *                                    ou null si aucune boutique n'existe encore (install jamais migrée)
 * @since  2.5.3
 */
function doli2shopResolveOAuthDisconnectStore(array $allStores, int $requestedStoreId)
{
    if ($requestedStoreId > 0) {
        foreach ($allStores as $store) {
            if ((int) ($store->rowid ?? 0) === $requestedStoreId) {
                return $store;
            }
        }
        // store_id demandé mais hors entité / inexistant → repli sur la boutique par défaut
        // (même politique que doli2shopGetCurrentAdminStore() — jamais un rowid non vérifié).
    }

    foreach ($allStores as $store) {
        if (!empty($store->is_default)) {
            return $store;
        }
    }

    // Aucune boutique par défaut trouvée (aucune boutique du tout : install jamais migrée, ou
    // toutes secondaires sans défaut — anomalie distincte, cf. doli2shopResolveCounterStoreScope()).
    return null;
}

/**
 * Résout l'identifiant de l'utilisateur sous lequel agissent les webhooks et la création de
 * commandes hors session (Story 68-2, réécrite par 68-22 lot A). Une valeur configurée <= 0
 * (constante absente, ou -1 enregistré par la ligne vide d'un ancien sélecteur) signifie « aucun
 * utilisateur choisi » : repli historique sur l'utilisateur d'ID 1. Il n'existe AUCUN utilisateur
 * « du CRON » configurable dans le cœur de Dolibarr (aucune constante du cœur ne le désigne) :
 * le repli est donc toujours l'ID 1.
 *
 * Ne contrôle PAS l'existence ni l'état du compte retenu : l'appelant le valide par
 * doli2shopValidateTechnicalUser() (ou par doli2shopResolveWebhookUser(), qui enchaîne les deux).
 *
 * @param  int $configuredId DOLI2SHOP_WEBHOOK_USER_ID (lu sans valeur par défaut)
 * @return int               Identifiant strictement positif
 * @since  2.6.1
 * @version     2.6.15
 */
function doli2shopResolveWebhookUserId(int $configuredId): int
{
    return $configuredId > 0 ? $configuredId : 1;
}

/**
 * Règles pures d'éligibilité d'un compte comme utilisateur technique (68-22 lot A). Aucun accès
 * base : testable avec un simple tableau.
 *
 * Un compte est utilisable s'il existe, est actif (`statut` = 1), est interne (`fk_soc` nul ou 0 :
 * un utilisateur externe est rattaché à un tiers) et appartient à l'entité courante ou à l'entité 0
 * (« toutes entités »).
 *
 * @param  array<string,mixed> $userRow Ligne llx_user : rowid, statut, fk_soc, entity (tableau vide = introuvable)
 * @param  int                 $entity  Entité courante
 * @return string                       '' si utilisable, sinon 'not_found' | 'disabled' | 'external' | 'other_entity'
 * @since  2.6.3
 */
function doli2shopTechnicalUserRuleViolation(array $userRow, int $entity): string
{
    if (empty($userRow) || (int) ($userRow['rowid'] ?? 0) <= 0) {
        return 'not_found';
    }
    if ((int) ($userRow['statut'] ?? 0) !== 1) {
        return 'disabled';
    }
    if ((int) ($userRow['fk_soc'] ?? 0) > 0) {
        return 'external';
    }
    $userEntity = (int) ($userRow['entity'] ?? 0);
    if ($userEntity !== 0 && $userEntity !== $entity) {
        return 'other_entity';
    }
    return '';
}

/**
 * Lit un utilisateur en base et lui applique doli2shopTechnicalUserRuleViolation() (68-22 lot A).
 * Une panne SQL ne vaut jamais « utilisable » : raison 'db_error'.
 *
 * @param  object $db     Handler de base Dolibarr
 * @param  int    $userId Identifiant de l'utilisateur à contrôler
 * @param  int    $entity Entité courante
 * @return array{ok:bool, reason:string} reason vaut '' si ok
 * @since  2.6.3
 */
function doli2shopValidateTechnicalUser($db, int $userId, int $entity): array
{
    if ($userId <= 0) {
        return array('ok' => false, 'reason' => 'not_found');
    }
    $sql = 'SELECT rowid, statut, fk_soc, entity FROM ' . MAIN_DB_PREFIX . 'user WHERE rowid = ' . (int) $userId;
    $resql = $db->query($sql);
    if (!$resql) {
        return array('ok' => false, 'reason' => 'db_error');
    }
    $row = $db->fetch_object($resql);
    $userRow = $row ? (array) $row : array();
    $reason = doli2shopTechnicalUserRuleViolation($userRow, $entity);
    return array('ok' => $reason === '', 'reason' => $reason);
}

/**
 * Résout puis valide l'utilisateur de traitement des webhooks (68-22 lot A). Point d'entrée unique
 * partagé par webhooks/index.php et ShopifyOrderManager::checkUserPermissions().
 *
 * Décision du 16/10/2026 : un utilisateur CONFIGURÉ invalide (désactivé, externe, hors entité,
 * inexistant) n'est JAMAIS remplacé par un compte plus privilégié — l'appelant échoue
 * explicitement. Le repli sur l'ID 1 n'a lieu que si rien n'est configuré, et sa cible est
 * validée comme n'importe quel autre compte.
 *
 * @param  object $db           Handler de base Dolibarr
 * @param  int    $configuredId DOLI2SHOP_WEBHOOK_USER_ID (lu sans valeur par défaut)
 * @param  int    $entity       Entité courante
 * @return array{userId:int, fallback:bool, ok:bool, reason:string}
 * @since  2.6.3
 */
function doli2shopResolveWebhookUser($db, int $configuredId, int $entity): array
{
    $userId = doli2shopResolveWebhookUserId($configuredId);
    $validation = doli2shopValidateTechnicalUser($db, $userId, $entity);
    return array(
        'userId' => $userId,
        'fallback' => $configuredId <= 0,
        'ok' => $validation['ok'],
        'reason' => $validation['reason'],
    );
}

/**
 * Liste unique des candidats au rôle d'utilisateur technique (68-22 lot A, fonction livrée en
 * 2.6.3 et consommée par les sélecteurs de la 2.7.0) : utilisateurs actifs, internes, de
 * l'entité courante ou 0. La valeur actuellement configurée reste dans la liste, avec sa raison
 * d'invalidité si elle ne répond plus aux critères.
 *
 * @param  object $db              Handler de base Dolibarr
 * @param  int    $entity          Entité courante
 * @param  int    $currentUserId   Valeur configurée (<= 0 : aucune)
 * @return array<int, array{id:int, login:string, reason:string}> Indexé par identifiant, trié par login
 * @since  2.6.3
 */
function doli2shopListTechnicalUserCandidates($db, int $entity, int $currentUserId = 0): array
{
    $candidates = array();
    $sql = 'SELECT rowid, login, statut, fk_soc, entity FROM ' . MAIN_DB_PREFIX . 'user'
        . ' WHERE statut = 1 AND (fk_soc IS NULL OR fk_soc = 0) AND entity IN (0, ' . (int) $entity . ')'
        . ' ORDER BY login';
    $resql = $db->query($sql);
    if ($resql) {
        while ($row = $db->fetch_object($resql)) {
            $candidates[(int) $row->rowid] = array(
                'id' => (int) $row->rowid,
                'login' => (string) $row->login,
                'reason' => doli2shopTechnicalUserRuleViolation((array) $row, $entity),
            );
        }
    }
    if ($currentUserId > 0 && !isset($candidates[$currentUserId])) {
        $sqlCurrent = 'SELECT rowid, login, statut, fk_soc, entity FROM ' . MAIN_DB_PREFIX . 'user WHERE rowid = ' . (int) $currentUserId;
        $resqlCurrent = $db->query($sqlCurrent);
        $rowCurrent = $resqlCurrent ? $db->fetch_object($resqlCurrent) : null;
        $candidates[$currentUserId] = array(
            'id' => $currentUserId,
            'login' => $rowCurrent ? (string) $rowCurrent->login : '',
            'reason' => doli2shopTechnicalUserRuleViolation($rowCurrent ? (array) $rowCurrent : array(), $entity),
        );
    }
    return $candidates;
}

/**
 * Construit le SQL de purge d'une table de synchronisation OAuth (déconnexion ou changement de
 * domaine de la boutique par défaut), en la bornant à la boutique concernée.
 *
 * Fonction PURE — aucun accès `$db` (le SHOW TABLES d'existence et l'exécution restent dans
 * l'appelant, comme avant ce refactor).
 *
 * Story `deconnexion-oauth-ignore-le-multi-boutiques.md`, réserve n°1 du Validate du 09/09/2026 —
 * PIÈGE À NE PAS REPRODUIRE : l'invariant générique du module (« pas de filtre `fk_store` quand
 * `getStoreId() == 0` ») décrit le code AVEUGLE (cron, webhooks non migrés) qui ne sait PAS quelle
 * boutique est concernée. Les deux appelants de cette fonction (`admin/disconnect_oauth.php`,
 * `admin/oauth_receive.php`) résolvent TOUJOURS une boutique explicite avant d'appeler cette
 * fonction — par défaut ou secondaire, avec un rowid réel. `$storeId > 0` doit donc TOUJOURS
 * produire le filtre `fk_store`, boutique par défaut comprise : appliquer l'invariant générique
 * littéralement (« pas de filtre si c'est la boutique par défaut ») laisserait vivre le défaut
 * (purge `entity`-wide au lieu de `fk_store`) sur le cas mono-boutique, le plus fréquent.
 * `$storeId <= 0` ne doit survenir que dans le cas légitime "aucune boutique n'existe encore"
 * (install jamais migrée) — seul cas où l'absence de filtre reproduit le comportement historique.
 *
 * Review 3 couches du 09/09/2026 (HIGH) — bord n°1 découvert sur le cas mono-boutique : la
 * correctitude de `fk_store = <rowid>` seul repose entièrement sur l'hypothèse que
 * `StoreService::backfillTechnicalTables()` a bien migré TOUTES les lignes historiques
 * `fk_store = 0` vers le rowid de la boutique par défaut — or ce backfill n'est PAS transactionnel
 * (chaque `UPDATE` gère son échec indépendamment, `class/storeservice.class.php:940-1036`) : un
 * backfill partiellement échoué laisse des orphelines à `fk_store = 0` qui ne sont alors JAMAIS
 * purgées en déconnectant la boutique par défaut, alors que l'écran promet leur suppression.
 * `$includeOrphanedRows` couvre ce bord — voir l'appelant pour la condition qui le rend sûr
 * (mono-boutique garanti par construction, seul cas où `fk_store = 0` ne peut appartenir qu'à la
 * boutique par défaut).
 *
 * @param  string $table               Nom de table complet (MAIN_DB_PREFIX inclus) — toujours une
 *                                      constante interne, jamais une entrée utilisateur.
 * @param  int    $entity              Entité Dolibarr (`$conf->entity`)
 * @param  int    $storeId             Rowid de la boutique concernée ; <= 0 = aucun filtre (chemin historique)
 * @param  bool   $includeOrphanedRows Si true ET `$storeId > 0`, inclut aussi les lignes
 *                                      résiduelles `fk_store = 0` dans le filtre (`IN (0, storeId)`).
 *                                      À ne passer à true QUE quand l'appelant a vérifié qu'aucune
 *                                      ambiguïté d'appartenance n'existe (mono-boutique garanti) —
 *                                      voir `doli2shopShouldPurgeOrphanedStoreRows()`. Par défaut
 *                                      false : préserve le comportement strict pré-existant.
 * @return string                      SQL complet, prêt pour `$db->query()`
 * @since  2.5.3
 */
function doli2shopBuildOAuthPurgeSql(string $table, int $entity, int $storeId, bool $includeOrphanedRows = false): string
{
    $sql = 'DELETE FROM ' . $table . ' WHERE entity = ' . $entity;
    if ($storeId > 0) {
        $sql .= $includeOrphanedRows
            ? ' AND fk_store IN (0, ' . $storeId . ')'
            : ' AND fk_store = ' . $storeId;
    }
    return $sql;
}

/**
 * Détermine si la purge OAuth doit aussi inclure les lignes orphelines `fk_store = 0`, en plus du
 * rowid de la boutique cible (review 3 couches du 09/09/2026, HIGH, bord n°1).
 *
 * Sûr UNIQUEMENT quand la boutique cible est la boutique PAR DÉFAUT et qu'aucune AUTRE boutique
 * n'existe pour l'entité : mono-boutique garanti par construction (invariant Epic 47 n°1), donc
 * toute ligne `fk_store = 0` ne peut appartenir qu'à cette unique boutique — aucune ambiguïté.
 * Dès qu'une boutique SECONDAIRE existe, une ligne `fk_store = 0` peut appartenir à N'IMPORTE
 * laquelle des boutiques de l'entité (le backfill ne garantit pas l'attribution par boutique en
 * cas d'échec partiel) : ne jamais l'inclure dans ce cas — la purge resterait alors strictement
 * bornée à `fk_store = <rowid résolu>`.
 *
 * Ne réutilise PAS `doli2shopBuildStoreScopedSqlFilter()` : ce helper applique `IN (0, storeId)`
 * pour TOUTE boutique par défaut, sans condition de mono-boutique — correct pour un COMPTEUR
 * d'affichage (webhooks), mais trop large pour une purge `DELETE` irréversible : en multi-boutiques,
 * il purgerait des lignes orphelines qui pourraient appartenir à une boutique secondaire.
 *
 * @param  object[] $allStores            Boutiques de l'entité (`StoreService::getAll()`)
 * @param  bool     $isTargetDefaultStore True si la boutique cible de la purge est la boutique par défaut
 * @return bool
 * @since  2.5.3
 */
function doli2shopShouldPurgeOrphanedStoreRows(array $allStores, bool $isTargetDefaultStore): bool
{
    return $isTargetDefaultStore && count($allStores) <= 1;
}

/**
 * Message de refus affiché quand AUCUNE boutique ne peut être résolue comme cible de déconnexion
 * OAuth (`doli2shopResolveOAuthDisconnectStore()` renvoie `null`) — review 3 couches du 09/09/2026
 * (HIGH, bord n°2). Sans ce refus explicite, `$targetStoreId` retombe à `0` et
 * `doli2shopBuildOAuthPurgeSql()` ne pose alors AUCUN filtre `fk_store` : la purge s'exécute sur
 * TOUTES les commandes de l'entité, toutes boutiques confondues — exactement le défaut n°2 que la
 * story corrigeait, réapparu dans ce cas d'anomalie (aucune boutique `is_default = 1`, ou install
 * jamais migrée).
 *
 * Fonction PURE, testable unitairement — même contrainte top-level que les fonctions voisines.
 *
 * @param  object $langs Objet Translate Dolibarr (ou stub de test exposant trans())
 * @return string
 * @since  2.5.3
 */
function doli2shopBuildOAuthDisconnectNoStoreMessage($langs): string
{
    return $langs->trans('DisconnectShopifyNoDefaultStore');
}

/**
 * Construit la clause SQL de filtrage par boutique (`fk_store`), partagée entre TOUTES les
 * requêtes de la page webhooks (hotfix 2.4.6).
 *
 * Reproduit EXACTEMENT l'invariant Epic 47 (filtre `fk_store` conditionnel) :
 *  - `$storeId <= 0` (aucune boutique résolue) → chaîne vide, aucun filtre (chemin historique)
 *  - Boutique secondaire → filtre strict `AND <column> = $storeId`
 *  - Boutique par défaut → `AND <column> IN (0, $storeId)` (couvre les lignes historiques
 *    `fk_store = 0` pré-backfill, toujours rattachées à la boutique par défaut)
 *
 * Cause racine du bug hotfix 2.4.6 : cette logique était dupliquée en dur dans
 * `admin/webhooks.php` (requête d'affichage ET boucle de sauvegarde) ; la Story 49-9 n'avait mis
 * à jour qu'une des deux copies, provoquant un décalage entre la boutique affichée et la boutique
 * réellement modifiée en installation multi-boutiques. Centraliser cette logique dans une unique
 * fonction, consommée par les deux requêtes, empêche la récidive.
 *
 * @param  int    $storeId     Rowid de la boutique courante (0 ou négatif = aucun filtre)
 * @param  bool   $isSecondary True si la boutique courante est une boutique secondaire (non défaut)
 * @param  string $column      Nom de la colonne à filtrer (défaut 'fk_store')
 * @return string              Clause SQL prête à concaténer (chaîne vide, ou débutant par ' AND ')
 * @since  2.4.6
 */
function doli2shopBuildStoreScopedSqlFilter(int $storeId, bool $isSecondary, string $column = 'fk_store'): string
{
    if ($storeId <= 0) {
        return '';
    }

    // Défense en profondeur : $column est toujours un littéral côté appelants internes (ex.
    // 'fk_store' ou 'w.fk_store' qualifié par alias de table), mais on n'interpole jamais un nom
    // de colonne non validé dans une requête SQL sans le contraindre à une forme sûre.
    if (!preg_match('/^[a-zA-Z0-9_]+(\.[a-zA-Z0-9_]+)?$/', $column)) {
        $column = 'fk_store';
    }

    if ($isSecondary) {
        return ' AND ' . $column . ' = ' . $storeId;
    }

    return ' AND ' . $column . ' IN (0, ' . $storeId . ')';
}

/**
 * Clause SQL « boutiques VIVANTES » : ne garde que les lignes de `llx_doli2shop_products` (ou d'une
 * autre table à `fk_store`) rattachées à la boutique par défaut historique (`fk_store = 0`) ou à une
 * boutique qui existe encore dans `llx_doli2shop_stores` pour l'entité donnée (story
 * `doli2shop-products-lectures-sans-fk-store`, 2.6.3).
 *
 * Pourquoi : la suppression d'une boutique CONSERVE ses lignes `llx_doli2shop_products` (« fantômes »).
 * Les lecteurs de liste / comptage appelés sans boutique (`storeId = 0`) les prenaient pour actives.
 *
 * Isolé en fonction pure (aucune connexion) : ne dépend que du préfixe, de l'entité et du nom de colonne.
 * Schéma non migré (table `stores` absente, base antérieure à 2.3) : la sous-requête échoue ; les
 * appelants de monitoring (`healthchecker`, `api_doli2shop`) retombent alors sur le comptage non filtré.
 *
 * @param  string $dbPrefix Préfixe des tables (MAIN_DB_PREFIX)
 * @param  int    $entity   Entité Dolibarr (une boutique d'une autre entité n'est JAMAIS vivante ici)
 * @param  string $column   Colonne à filtrer (défaut 'fk_store', éventuellement qualifiée par un alias)
 * @return string           Clause débutant par ' AND '
 * @since  2.6.3
 */
function doli2shopBuildLiveStoreSqlFilter(string $dbPrefix, int $entity, string $column = 'fk_store'): string
{
    if (!preg_match('/^[a-zA-Z0-9_]+(\.[a-zA-Z0-9_]+)?$/', $column)) {
        $column = 'fk_store';
    }
    $dbPrefix = preg_replace('/[^a-zA-Z0-9_]/', '', $dbPrefix);

    return ' AND (' . $column . ' = 0 OR ' . $column . ' IN (SELECT ds_live.rowid FROM '
        . $dbPrefix . 'doli2shop_stores ds_live WHERE ds_live.entity = ' . (int) $entity . '))';
}

/**
 * Clause SQL « boutiques FANTÔMES » : jumeau de doli2shopBuildLiveStoreSqlFilter(). Ne garde que les
 * lignes dont `fk_store > 0` n'a plus de ligne `stores` pour l'entité (boutique supprimée).
 *
 * Sert à la REPRISE du lien fantôme (boutique ré-ajoutée, même domaine, nouveau rowid) : le lien
 * `shopifyProductId` / `shopifyVariantId` -> `fk_product` est une preuve d'identité, sous l'hypothèse
 * (déduite, non mesurée) que les ids Shopify de produit/variante sont uniques toutes boutiques. Les
 * appelants vérifient donc en plus l'existence du produit Dolibarr et la cohérence de son `ref`.
 * Si la suppression de boutique purgeait un jour `products` (ou posait une pierre tombale), la reprise
 * deviendrait inutile : ne pas en faire une dépendance durable.
 *
 * @param  string $dbPrefix Préfixe des tables (MAIN_DB_PREFIX)
 * @param  int    $entity   Entité Dolibarr
 * @param  string $column   Colonne à filtrer
 * @return string           Clause débutant par ' AND '
 * @since  2.6.3
 */
function doli2shopBuildGhostStoreSqlFilter(string $dbPrefix, int $entity, string $column = 'fk_store'): string
{
    if (!preg_match('/^[a-zA-Z0-9_]+(\.[a-zA-Z0-9_]+)?$/', $column)) {
        $column = 'fk_store';
    }
    $dbPrefix = preg_replace('/[^a-zA-Z0-9_]/', '', $dbPrefix);

    return ' AND ' . $column . ' > 0 AND ' . $column . ' NOT IN (SELECT ds_ghost.rowid FROM '
        . $dbPrefix . 'doli2shop_stores ds_ghost WHERE ds_ghost.entity = ' . (int) $entity . ')';
}

/**
 * Résout le contexte boutique à utiliser pour un COMPTEUR d'écran admin (jamais pour le routage
 * webhook ni pour la sélection des produits à synchroniser), en distinguant deux causes bien
 * différentes derrière un retour `null` de `doli2shopGetCurrentAdminStore()` (Story 63-16, HIGH,
 * code review du 24/08) :
 *
 *  - **Aucune boutique n'existe en base** (`StoreService::countStores() === 0`) : install JAMAIS
 *    migrée — invariant Epic 47 n°1. `storeId=0` (aucun filtre) est le comportement historique
 *    correct, à ne jamais changer.
 *  - **Des boutiques existent mais aucune n'a pu être résolue** (ni `is_default = 1`, ni
 *    `store_id` en GET/session) : ce n'est PAS un chemin legacy, c'est une **anomalie de
 *    données** — cf. la story `doublon-is-default-boutiques-non-empeche.md`, qui documente le cas
 *    de cardinalité symétrique (deux lignes `is_default = 1`) pour la même table, sans contrainte
 *    d'unicité en base dans les deux sens. Reproduire "aucun filtre" ici ferait REVIVRE
 *    intégralement le défaut CRITICAL de la Story 63-16 (comptage en double d'un produit sur
 *    plusieurs boutiques réelles) dès que ≥ 2 boutiques actives existent. On se replie donc sur la
 *    1ʳᵉ boutique ACTIVE dans l'ordre déterministe de `StoreService::getAll()`, **toujours traitée
 *    comme boutique NON défaut** (jamais le motif `fk_store IN (0, id)` réservé à un défaut
 *    confirmé — on ne sait pas, dans cet état, à qui les lignes `fk_store = 0` legacy
 *    appartiennent), et on journalise l'anomalie en `LOG_WARNING` pour qu'elle soit corrigée à la
 *    source (aucune ligne `is_default = 1`).
 *
 * @param  DoliDB      $db                Connexion base de données
 * @param  object|null $currentAdminStore Retour de `doli2shopGetCurrentAdminStore($db)`
 * @param  string      $context           Préfixe de log identifiant le fichier appelant
 * @return array{storeId:int, isDefault:bool} `storeId <= 0` = aucun filtre à appliquer
 * @since  2.5.2
 */
function doli2shopResolveCounterStoreScope($db, $currentAdminStore, string $context): array
{
    if ($currentAdminStore !== null) {
        return array(
            'storeId' => (int) $currentAdminStore->rowid,
            'isDefault' => !empty($currentAdminStore->is_default),
        );
    }

    require_once dirname(__FILE__) . '/../class/storeservice.class.php';
    $storeService = new StoreService($db);

    if ($storeService->countStores() === 0) {
        // Install jamais migrée — invariant Epic 47 n°1, comportement historique inchangé.
        return array('storeId' => 0, 'isDefault' => false);
    }

    // Anomalie : des boutiques existent, aucune n'a pu être résolue.
    $activeStores = $storeService->getAll(true);
    if (empty($activeStores)) {
        // Toutes inactives : rien de cohérent à scoper, même issue que "aucune boutique" — mais
        // journalisé, car ce n'est PAS le même état que l'install jamais migrée.
        dol_syslog(
            $context . ': doli2shopResolveCounterStoreScope - des boutiques existent mais aucune '
            . 'active et aucune resolue par defaut/session — comptage sans filtre fk_store (etat a corriger)',
            LOG_WARNING
        );
        return array('storeId' => 0, 'isDefault' => false);
    }

    $fallbackStore = $activeStores[0];
    dol_syslog(
        $context . ': doli2shopResolveCounterStoreScope - aucune boutique par defaut resolue '
        . '(ni is_default=1, ni store_id GET/session) alors que ' . count($activeStores)
        . ' boutique(s) active(s) existent — comptage replie sur la boutique rowid='
        . (int) $fallbackStore->rowid . ' label="' . ($fallbackStore->label ?? '') . '", traitee '
        . 'comme boutique NON par defaut. Corriger l\'absence de ligne is_default=1 en base '
        . '(cf. doublon-is-default-boutiques-non-empeche.md).',
        LOG_WARNING
    );

    return array('storeId' => (int) $fallbackStore->rowid, 'isDefault' => false);
}

/**
 * Écrit le statut local d'un lot de lignes de webhooks, en contrôlant le retour SQL (Hotfix 2.4.7).
 *
 * Revue 3 couches (HIGH) : les écritures `SET status` étaient faites en `$db->query(...)` nu.
 * `$db->query()` renvoie `false` sur échec **sans lever d'exception** — le `try/catch (\Throwable)`
 * de la page ne pouvait donc pas les voir. Un deadlock ou une coupure laissait `$error` à 0, la
 * transaction committait et l'utilisateur lisait « Configuration sauvegardée » alors que rien
 * n'avait changé : exactement le défaut que ce hotfix corrige, réintroduit ailleurs.
 *
 * @param  DoliDB $db      Handler base
 * @param  int[]  $rowIds  Identifiants de lignes à mettre à jour (liste vide = succès, rien à faire)
 * @param  int    $status  0 (inactif) ou 1 (actif)
 * @return bool            true si l'écriture a abouti (ou n'avait pas lieu d'être)
 * @since  2.4.7
 */
function doli2shopSetWebhookRowsStatus($db, array $rowIds, int $status): bool
{
    $ids = array();
    foreach ($rowIds as $rowId) {
        $rowId = (int) $rowId;
        if ($rowId > 0) {
            $ids[] = $rowId;
        }
    }

    if (empty($ids)) {
        return true;
    }

    $sql = "UPDATE " . MAIN_DB_PREFIX . "doli2shop_webhooks";
    $sql .= " SET status = " . ($status === 1 ? 1 : 0);
    $sql .= " WHERE rowid IN (" . implode(',', $ids) . ")";

    $resql = $db->query($sql);
    if (!$resql) {
        dol_syslog("doli2shopSetWebhookRowsStatus - échec UPDATE status : " . $db->lasterror(), LOG_ERR);
        return false;
    }

    return true;
}

/**
 * Un `webhook_id` désigne-t-il un abonnement Shopify réellement enregistré ? (Hotfix 2.4.7)
 *
 * Revue 3 couches (Edge Case Hunter, LOW/MEDIUM « géré par accident ») : les trois points d'appel
 * utilisaient `empty($webhookId)`. Or `empty('0')` vaut `true` en PHP : une ligne portant
 * littéralement `webhook_id = '0'` (la colonne est un `varchar(255)` sans contrainte de format)
 * était classée « pas de webhook » — jamais supprimée, jamais reconnue comme vivante. Le code ne
 * fonctionnait que parce qu'un GID Shopify ne vaut jamais `'0'` : une garantie externe, pas une
 * propriété du code. La comparaison est désormais explicite.
 *
 * @param  mixed $webhookId Valeur brute lue en base (chaîne, null, absente)
 * @return bool             true si la valeur désigne un abonnement (chaîne non vide)
 * @since  2.4.7
 */
function doli2shopWebhookIdIsLive($webhookId): bool
{
    if ($webhookId === null || is_array($webhookId) || is_object($webhookId)) {
        return false;
    }

    return trim((string) $webhookId) !== '';
}

/**
 * Story 59-4 (AC1/AC2) : repère, parmi des lignes locales portant un `webhook_id` non vide, celles
 * dont l'identifiant ne correspond à AUCUN abonnement réellement présent chez Shopify au moment de
 * l'appel — des « abonnements fantômes » (révocation, réinstallation d'app, changement de version
 * d'API supprime l'abonnement côté Shopify sans que la base locale en soit informée).
 *
 * Fonction pure (aucun accès DB ni API) : les deux ensembles sont déjà chargés par l'appelant.
 * Consommée par `ShopifyWebhooks::logPhantomWebhookDivergence()` (AC2, détection/signalement pur,
 * toutes lignes actives d'un coup, appariement par IDENTIFIANT). La décision de RECRÉATION dans
 * `createWebhookWithDatabase()` (AC1) n'utilise volontairement PAS cette fonction : elle vérifie la
 * présence du TOPIC (pas de l'identifiant précis) dans l'instantané Shopify frais, pour ne jamais
 * confondre un abonnement recréé entre-temps par un autre appelant (identifiant forcément différent
 * du nôtre) avec un fantôme — cf. commentaire de cette méthode.
 *
 * @param  object[] $localActiveRows     Lignes locales (au moins `webhook_id`, `topic`, `rowid`)
 * @param  object[] $liveShopifyWebhooks Résultat BRUT de `listWebhooks()` (objets avec `->id`)
 * @return object[]                      Sous-ensemble de $localActiveRows : lignes fantômes
 * @since  2.4.8
 */
function doli2shopFindPhantomWebhookRows(array $localActiveRows, array $liveShopifyWebhooks): array
{
    $liveIds = array();
    foreach ($liveShopifyWebhooks as $liveWebhook) {
        if (isset($liveWebhook->id)) {
            $liveIds[(string) $liveWebhook->id] = true;
        }
    }

    $phantoms = array();
    foreach ($localActiveRows as $row) {
        $webhookId = isset($row->webhook_id) ? $row->webhook_id : null;
        if (!doli2shopWebhookIdIsLive($webhookId)) {
            continue;
        }
        if (!isset($liveIds[(string) $webhookId])) {
            $phantoms[] = $row;
        }
    }

    return $phantoms;
}

/**
 * Story 59-4 (AC1) : nettoie une ligne dont l'abonnement Shopify vient d'être PROUVÉ fantôme —
 * `status = 0` (elle ne décrit plus un abonnement vivant) et `webhook_id = NULL` (l'identifiant
 * fantôme ne doit plus jamais être ré-affiché ni ré-évalué comme « vivant » par
 * `doli2shopWebhookIdIsLive()`). `webhook_id` est nullable (voir `sql/llx_doli2shop_webhooks.sql`)
 * et l'index unique porte sur `(webhook_id, entity)` : plusieurs lignes à `NULL` coexistent sans
 * conflit (MySQL/MariaDB traitent NULL comme distinct dans un index unique).
 *
 * Best-effort volontaire : appelée à l'intérieur de la transaction de création de
 * `createWebhookWithDatabase()` (rollback groupé si la recréation échoue ensuite, AC5) — mais un
 * échec de CETTE UPDATE ne doit jamais, à lui seul, empêcher la tentative de création réelle qui
 * suit (la ligne fantôme resterait alors non nettoyée, ce qui est un défaut d'hygiène mineur, pas
 * une incohérence bloquante : `doli2shopSelectPreferredWebhookRow()` départage déjà par `rowid`
 * décroissant, la ligne fraîchement créée prime).
 *
 * @param  DoliDB $db     Handler base
 * @param  int[]  $rowIds Identifiants de lignes à nettoyer (liste vide = succès, rien à faire)
 * @return bool           true si l'écriture a abouti (ou n'avait pas lieu d'être)
 * @since  2.4.8
 */
function doli2shopMarkWebhookRowsAsPhantom($db, array $rowIds): bool
{
    $ids = array();
    foreach ($rowIds as $rowId) {
        $rowId = (int) $rowId;
        if ($rowId > 0) {
            $ids[] = $rowId;
        }
    }

    if (empty($ids)) {
        return true;
    }

    $sql = "UPDATE " . MAIN_DB_PREFIX . "doli2shop_webhooks";
    $sql .= " SET status = 0, webhook_id = NULL";
    $sql .= " WHERE rowid IN (" . implode(',', $ids) . ")";

    $resql = $db->query($sql);
    if (!$resql) {
        dol_syslog("doli2shopMarkWebhookRowsAsPhantom - échec UPDATE : " . $db->lasterror(), LOG_ERR);
        return false;
    }

    return true;
}

/**
 * Story 59-4 (AC4) : un refus Shopify (`userErrors[].message` sur `webhookSubscriptionCreate`) est-il
 * DURABLE (portée OAuth manquante, topic non éligible à la version d'app configurée dans le Shopify
 * Partner Dashboard) ou TRANSITOIRE (aléa réseau, rate limit, panne momentanée) ?
 *
 * La distinction conditionne le comportement de `cronCheckWebhookHealth()` : après la story 59-4,
 * `createWebhookWithDatabase()` ne court-circuite plus la création sur la seule présence d'un
 * `webhook_id` local (AC1) — un topic durablement refusé par Shopify serait donc retenté à CHAQUE
 * vérification périodique (chaque heure) si rien ne le distinguait d'un échec ordinaire, gonflant le
 * compteur d'échecs et affichant une santé webhooks perpétuellement en panne pour une situation que
 * seule une action humaine (accorder la portée, activer l'option côté Partner Dashboard) peut
 * résoudre — jamais une nouvelle tentative automatique.
 *
 * Classification heuristique par mots-clés, volontairement PRUDENTE : en l'absence de preuve
 * positive de refus durable, le résultat est `false` (transitoire) — un cas ambigu continue donc
 * d'être retenté plutôt que d'être étouffé à tort, ce qui serait pire que le bruit qu'il évite.
 *
 * ⚠️ Liste de mots-clés non exhaustive, établie sans essai réel contre l'API Shopify (la story
 * demandait cette confirmation en amont du code — non réalisable dans cet environnement). À affiner
 * dès qu'un message Shopify réel est observé en log pour un refus durable confirmé.
 *
 * @param  string[] $userErrorMessages Messages bruts de `$data->userErrors[]->message`
 * @return bool                        true si au moins un message signale un refus DURABLE
 * @since  2.4.8
 */
function doli2shopClassifyShopifyUserErrorAsDurable(array $userErrorMessages): bool
{
    $durableKeywords = array(
        'not configured', 'non configur',
        'not approved', 'non approuv',
        'not eligible', 'non éligible', 'non eligible',
        'access scope', 'required access', 'access denied',
        'requires approval', 'protected customer data',
        'not available for this app', "l'application n'est pas",
        'not supported for this topic',
    );

    foreach ($userErrorMessages as $message) {
        $normalized = mb_strtolower((string) $message);
        foreach ($durableKeywords as $keyword) {
            if (strpos($normalized, $keyword) !== false) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Code Review 3 couches (MEDIUM 5, Epic 59) : `doli2shopClassifyShopifyUserErrorAsDurable()` est une
 * heuristique par mots-clés, explicitement établie SANS essai réel contre l'API Shopify. Si le
 * message réel d'un refus durable ne matche AUCUN mot-clé (formulation imprévue), le refus est classé
 * TRANSITOIRE à tort : `cronCheckWebhookHealth()` le retente à CHAQUE passage (chaque heure) et bascule
 * la santé en KO indéfiniment — le symptôme même que le compteur `durableRefusalCount` (Story 59-4)
 * devait éliminer.
 *
 * Cette fonction est un disjoncteur DE SECOURS, orthogonal à la classification par mots-clés : un
 * topic qui échoue sur `$threshold` exécutions CONSÉCUTIVES est traité comme un refus durable DE FACTO,
 * quelle que soit sa classification heuristique — la classification par mots-clés reste la source
 * primaire (elle coupe plus tôt, dès le 1er échec, quand elle est concluante) ; ce disjoncteur est le
 * filet qui rattrape le cas où elle se serait trompée.
 *
 * Fonction pure (aucun accès DB) : l'état (compteur d'échecs consécutifs) est chargé/persisté par
 * l'appelant (cf. `ShopifyWebhooks::loadWebhookFailStreaks()`/`saveWebhookFailStreaks()`), typiquement
 * via une constante Dolibarr (`llx_const`) — aucune migration SQL nécessaire pour ce hotfix.
 *
 * @param  int  $previousConsecutiveFailures Compteur d'échecs consécutifs déjà enregistré (0 si absent/sain)
 * @param  bool $succeededThisRun            true si CETTE tentative a réussi (création réelle OU confirmation vivante)
 * @param  bool $classifiedDurableThisRun    Résultat de `doli2shopClassifyShopifyUserErrorAsDurable()` pour CETTE tentative
 * @param  int  $threshold                   Nombre d'échecs consécutifs au-delà duquel le topic est traité
 *                                           comme durable de facto (par défaut 3 : trois heures consécutives
 *                                           pour un CRON horaire, une marge jugée suffisante pour absorber un
 *                                           aléa réseau ponctuel sans pour autant marteler indéfiniment Shopify)
 * @return array{consecutiveFailures:int, treatAsDurable:bool}
 * @since  2.4.8
 */
function doli2shopComputeWebhookFailStreakState(
    int $previousConsecutiveFailures,
    bool $succeededThisRun,
    bool $classifiedDurableThisRun,
    int $threshold = 3
): array {
    if ($succeededThisRun) {
        // Un succès referme le disjoncteur : le topic est de nouveau sain, on repart de zéro. Sans
        // cette remise à zéro, un aléa transitoire ancien resterait éternellement compté et finirait
        // par déclencher le disjoncteur sur un topic qui fonctionne pourtant de nouveau.
        return array('consecutiveFailures' => 0, 'treatAsDurable' => false);
    }

    $newCount = $previousConsecutiveFailures + 1;

    return array(
        'consecutiveFailures' => $newCount,
        'treatAsDurable' => $classifiedDurableThisRun || ($newCount >= max(1, $threshold)),
    );
}

/**
 * Correctif de review (Epic 59, story 59-9) : `doli2shopComputeWebhookFailStreakState()` ci-dessus
 * est consultée aussi bien par le CRON périodique (`cronCheckWebhookHealth()`) que par une action
 * MANUELLE (bouton « Activer tous les webhooks », reconnexion OAuth) — les deux passent par
 * `ShopifyWebhooks::attemptCreateMissingWebhook()`. Sans distinction, un topic déjà reconnu durable
 * DE FACTO (disjoncteur ouvert après `$threshold` échecs consécutifs) resterait ignoré même après
 * une action humaine qui vient précisément de corriger la cause du refus (ex. portée OAuth accordée
 * dans le Partner Dashboard, app réinstallée) — reproduisant EXACTEMENT le symptôme qui a ouvert ce
 * dossier : « je clique, il ne se passe rien, et pas non plus de message » (cf. section 1.3 de
 * l'epic). Un scénario réel et coûteux : le client corrige la cause, reclique, et le disjoncteur
 * absorbe silencieusement son clic sans jamais retenter la création chez Shopify.
 *
 * Règle : seul le CRON périodique (appel automatique, sans intention humaine explicite) doit
 * s'arrêter sur un disjoncteur déjà ouvert — c'est sa raison d'être (ne pas marteler Shopify pour un
 * topic qui ne peut structurellement pas aboutir sans action humaine). Une action MANUELLE ne saute
 * JAMAIS : c'est précisément son intérêt, elle exprime un contexte que le module n'a pas eu la
 * possibilité d'observer. Si la tentative manuelle échoue de nouveau, le compteur repart normalement
 * depuis son état courant — `doli2shopComputeWebhookFailStreakState()` l'incrémente comme n'importe
 * quel échec, sans traitement spécial — pour qu'aucun contournement permanent ne vide le disjoncteur
 * de son sens : le CRON suivant relira l'état PERSISTÉ et recommencera à ignorer si le seuil est
 * toujours atteint.
 *
 * Fonction pure (aucun accès DB/réseau, aucun effet de bord) : ne décide QUE si la tentative doit
 * être sautée — jamais l'appel Shopify lui-même, laissé tel quel à l'appelant.
 *
 * @param  int  $previousConsecutiveFailures Compteur d'échecs consécutifs déjà enregistré, AVANT cette tentative
 * @param  bool $isManualTrigger             true si l'appel provient d'une action humaine explicite
 *                                           (bouton admin « Activer tous les webhooks », reconnexion
 *                                           OAuth), false si CRON périodique (`cronCheckWebhookHealth()`)
 * @param  int  $threshold                   Même seuil que `doli2shopComputeWebhookFailStreakState()`
 *                                           (par défaut 3) — DOIT rester identique aux deux endroits.
 * @return bool true si la tentative doit être SAUTÉE (aucun appel Shopify), false si elle doit avoir lieu
 * @since  2.4.8
 */
function doli2shopShouldSkipDurableRetry(
    int $previousConsecutiveFailures,
    bool $isManualTrigger,
    int $threshold = 3
): bool {
    if ($isManualTrigger) {
        // Une action manuelle ne saute JAMAIS le disjoncteur — c'est précisément ce qu'elle doit
        // garantir : la tentative a RÉELLEMENT lieu, quel que soit l'état persisté du compteur.
        return false;
    }

    return $previousConsecutiveFailures >= max(1, $threshold);
}

/**
 * Story 59-9 (correctif review, point 4) : détermine le message à afficher après l'action « Activer
 * tous les webhooks » (`admin/webhooks.php`, action `activate_all_webhooks`), à partir de la
 * télémétrie exposée par `ShopifyWebhooks::$lastSyncDurableRefusalCount`/`$lastSyncFailedCount`.
 *
 * Avant ce correctif, l'appelant affichait TOUJOURS le même message de succès dès que
 * `syncWebhooks()` retournait `true` — or ce booléen ne reflète QUE l'échec DUR de `listWebhooks()`
 * (API totalement inaccessible), jamais un refus durable ou un échec ordinaire de recréation d'un
 * topic précis (cf. le corps de `syncWebhooks()`, qui `return true;` inconditionnellement en dehors
 * de ce cas). Un client pouvait donc croire à une activation complète alors qu'un topic restait
 * refusé durablement par Shopify (portée manquante, fonctionnalité non activée), sans jamais savoir
 * qu'une action de sa part était requise avant qu'une nouvelle tentative ait un sens.
 *
 * Priorité : un refus DURABLE prime sur un échec ORDINAIRE si les deux coexistent (un refus durable
 * ne se résoudra JAMAIS tout seul, contrairement à un échec transitoire qu'un simple nouveau clic
 * peut suffire à corriger) — l'utilisateur doit voir en priorité l'information qui requiert une
 * action de sa part.
 *
 * Fonction pure : ne fait QUE choisir la clé de langue/le type de message/le paramètre numérique —
 * jamais l'affichage lui-même, laissé à l'appelant (seul à connaître `$langs`/`setEventMessages()`).
 *
 * @param  int $durableRefusalCount Nombre de topics refusés DURABLEMENT (`ShopifyWebhooks::$lastSyncDurableRefusalCount`)
 * @param  int $failedCount         Nombre de topics en échec ORDINAIRE (`ShopifyWebhooks::$lastSyncFailedCount`)
 * @return array{langKey:string, messageType:string, countParam:int|null} `countParam` est `null` quand
 *                                  la clé de langue n'attend qu'un seul paramètre (le nom de la boutique)
 * @since  2.4.8
 */
function doli2shopBuildActivateAllWebhooksMessage(int $durableRefusalCount, int $failedCount): array
{
    if ($durableRefusalCount > 0) {
        return array(
            'langKey' => 'SomeWebhooksDurablyRefusedForStore',
            'messageType' => 'warnings',
            'countParam' => $durableRefusalCount,
        );
    }

    if ($failedCount > 0) {
        return array(
            'langKey' => 'SomeWebhooksFailedForStore',
            'messageType' => 'warnings',
            'countParam' => $failedCount,
        );
    }

    return array(
        'langKey' => 'AllWebhooksActivatedForStore',
        'messageType' => 'mesgs',
        'countParam' => null,
    );
}

/**
 * Choisit le message final affiché par `admin/webhooks.php` après l'enregistrement du formulaire
 * webhooks (bouton "Enregistrer"), à partir des trois compteurs indépendants renvoyés par
 * `WebhookSettingsSaver::saveTopics()` (Story 60-1, points 2/3).
 *
 * **Pourquoi cette fonction existe** — avant son extraction, cette décision vivait en logique
 * inline dans `admin/webhooks.php` (chaîne `if`/`elseif`), sans aucun test dédié : la mutation
 * consistant à retirer `&& empty($topicsUnverifiable)` de la première branche — c'est-à-dire
 * RÉINTRODUIRE EXACTEMENT le défaut d'origine de cette story, « Configuration sauvegardée » alors
 * que des topics n'ont pas pu être vérifiés — laissait les 1354 tests existants au vert. C'est
 * précisément l'endroit qui a trompé le client pendant dix jours, sur le modèle déjà établi par
 * `doli2shopBuildActivateAllWebhooksMessage()` ci-dessus pour un autre bouton.
 *
 * **Point 3 (MEDIUM)** — la branche « non vérifiable » ne doit JAMAIS être tue par la présence d'un
 * échec d'écriture concurrent : avant ce correctif, `!$error` gardait cette branche dans
 * `admin/webhooks.php`, si bien qu'un échec d'écriture ET un topic non vérifiable dans le MÊME
 * enregistrement retombaient sur le message "X mis à jour, Y en échec" — qui tait le non-vérifiable,
 * alors que l'information existe déjà par topic (le message par topic, lui, l'affiche). La phrase de
 * synthèse — celle qu'on lit en premier — mentait par omission. Cette fonction combine désormais les
 * TROIS compteurs dans TOUTES les combinaisons, jamais seulement deux à la fois.
 *
 * Priorité des branches (aucun succès plein n'est jamais annoncé tant qu'un repli prudent ou un
 * échec d'écriture subsiste) :
 *  1. Aucun échec, aucun non-vérifiable -> succès plein.
 *  2. Aucun échec, au moins un non-vérifiable -> succès partiel explicite (jamais "sauvegardé" plein).
 *  3. Échec + au moins un topic appliqué + aucun non-vérifiable -> partiel (comportement historique).
 *  4. Échec + au moins un topic appliqué + au moins un non-vérifiable -> partiel, mentionnant les
 *     TROIS compteurs (c'est le cas que le point 3 corrige : ne plus jamais taire le non-vérifiable).
 *  5. Échec + aucun topic appliqué + aucun non-vérifiable -> échec total (comportement historique).
 *  6. Échec + aucun topic appliqué + au moins un non-vérifiable -> échec total, mentionnant aussi le
 *     non-vérifiable (même principe que 4, sur la branche échec total).
 *
 * Fonction pure : ne fait QUE choisir la clé de langue/le type de message/les paramètres numériques
 * — jamais l'affichage lui-même, laissé à l'appelant (seul à connaître `$langs`/`setEventMessages()`).
 *
 * @param  bool $hadError           `$topicsReport['hadError'] || $generalSettingsReport['hadError']`
 * @param  int  $topicsApplied      `$topicsReport['topicsApplied']`
 * @param  int  $topicsFailed       `$topicsReport['topicsFailed']`
 * @param  int  $topicsUnverifiable `$topicsReport['topicsUnverifiable']` (Story 60-1, AC2)
 * @return array{langKey:string, messageType:string, params:array<int,int>}
 * @since  2.4.8
 */
function doli2shopBuildWebhookSaveMessage(bool $hadError, int $topicsApplied, int $topicsFailed, int $topicsUnverifiable): array
{
    if (!$hadError && $topicsUnverifiable <= 0) {
        return array('langKey' => 'SetupSaved', 'messageType' => 'mesgs', 'params' => array());
    }

    if (!$hadError) {
        // Story 60-1 (AC1) : aucun échec d'écriture, mais au moins un topic non vérifiable — ne
        // jamais annoncer "Configuration sauvegardée" (succès plein) dans ce cas : c'est exactement
        // le symptôme vécu par le client (bouton "Enregistrer", message de succès, rien ne change).
        return array(
            'langKey' => 'SetupSavedWithUnverifiableTopics',
            'messageType' => 'warnings',
            'params' => array($topicsApplied, $topicsUnverifiable),
        );
    }

    if ($topicsApplied > 0 && $topicsUnverifiable <= 0) {
        return array(
            'langKey' => 'SetupSavedPartially',
            'messageType' => 'warnings',
            'params' => array($topicsApplied, $topicsFailed),
        );
    }

    if ($topicsApplied > 0) {
        // Point 3 (MEDIUM) : les TROIS compteurs coexistent — ne plus jamais taire le non-vérifiable
        // derrière un échec d'écriture concurrent.
        return array(
            'langKey' => 'SetupSavedPartiallyWithUnverifiableTopics',
            'messageType' => 'warnings',
            'params' => array($topicsApplied, $topicsFailed, $topicsUnverifiable),
        );
    }

    if ($topicsUnverifiable > 0) {
        // Round 3 (Edge Case Hunter, MEDIUM, story 2.4.7) : quand AUCUN topic n'a pu être appliqué,
        // annoncer "une partie a été enregistrée" laisserait croire à tort qu'une majorité des cases
        // avaient été prises en compte. Point 3 : ce cas doit aussi dire le non-vérifiable, pas
        // seulement l'échec total.
        return array(
            'langKey' => 'SetupNoWebhookChangeAppliedWithUnverifiableTopics',
            'messageType' => 'errors',
            'params' => array($topicsUnverifiable),
        );
    }

    // Round 3 (Edge Case Hunter, MEDIUM, story 2.4.7) : quand AUCUN topic n'a pu être appliqué,
    // annoncer "une partie a été enregistrée" laissait croire à tort qu'une majorité des cases
    // avaient été prises en compte, alors que seuls des réglages sans rapport l'avaient été.
    return array('langKey' => 'SetupNoWebhookChangeApplied', 'messageType' => 'errors', 'params' => array());
}

/**
 * Détermine l'état d'un topic à partir de TOUTES les lignes de son scope (Hotfix 2.4.7, round 2).
 *
 * **Pourquoi cette fonction existe** — la revue adversariale 3 couches a montré, sur les trois
 * couches indépendamment, que le round 1 corrigeait la désactivation mais laissait l'activation
 * reproduire le symptôme d'origine. Deux causes :
 *  1. l'activation cherchait une « jumelle vivante » par un `foreach` premier-trouvé sur des lignes
 *     NON TRIÉES — soit une troisième copie de logique de sélection, non déterministe, exactement
 *     ce que l'AC6 interdit ;
 *  2. surtout, elle écrivait sur cette jumelle, alors que l'affichage montre la ligne *préférée* :
 *     l'action portait donc sur une ligne, l'affichage sur une autre. Case restée décochée sous un
 *     « Configuration sauvegardée » — le symptôme d'un client, une 3ᵉ fois.
 *
 * **La correction de fond** : l'état d'un topic n'est pas une propriété d'UNE ligne, c'est une
 * propriété du SCOPE. Un topic est actif dès qu'une ligne du scope porte un abonnement vivant. La
 * ligne « préférée » ne sert plus qu'à afficher les détails (identifiant, URL, date). Affichage et
 * enregistrement lisent désormais le même état agrégé, calculé ici et nulle part ailleurs.
 *
 * La ligne vivante est elle-même choisie par `doli2shopSelectPreferredWebhookRow()` appliquée au
 * sous-ensemble des lignes vivantes : aucune nouvelle règle de tri n'est introduite (AC6).
 *
 * @param  object[] $rowsForTopic Lignes du scope (même topic/entity/filtre boutique)
 * @return array{isActive: bool, liveRow: ?object, preferredRow: ?object, displayRow: ?object}
 * @since  2.4.7
 */
function doli2shopComputeWebhookTopicState(array $rowsForTopic): array
{
    $liveRows = array();
    $hasStatusActive = false;

    foreach ($rowsForTopic as $row) {
        if (doli2shopWebhookIdIsLive(isset($row->webhook_id) ? $row->webhook_id : null)) {
            $liveRows[] = $row;
        }
        if (isset($row->status) && (int) $row->status === 1) {
            $hasStatusActive = true;
        }
    }

    $preferredRow = doli2shopSelectPreferredWebhookRow($rowsForTopic);
    $liveRow = doli2shopSelectPreferredWebhookRow($liveRows);

    return array(
        // Un abonnement vivant prime sur tout : c'est la réalité côté Shopify. À défaut, on retient
        // un `status = 1` local (ligne orpheline d'un INSERT partiel) pour ne pas afficher
        // « inactif » sur une ligne que la désactivation devra pourtant nettoyer.
        'isActive' => ($liveRow !== null) || $hasStatusActive,
        'liveRow' => $liveRow,
        'preferredRow' => $preferredRow,
        // Les colonnes de détail (identifiant, URL, version d'API) doivent décrire l'abonnement
        // réellement en place quand il y en a un.
        'displayRow' => $liveRow !== null ? $liveRow : $preferredRow,
    );
}

/**
 * Sélectionne, parmi plusieurs lignes `llx_doli2shop_webhooks` partageant le même topic, LA ligne
 * à retenir — pour l'affichage ET pour la boucle de sauvegarde (hotfix 2.4.7).
 *
 * Cause racine du symptôme résiduel d'un client après le hotfix 2.4.6 : la table
 * `llx_doli2shop_webhooks` n'a aucune contrainte d'unicité sur `(topic, entity, fk_store)`. Une
 * installation antérieure au multi-boutiques (Epic 47) conserve des lignes `fk_store = 0` à côté
 * des lignes par boutique, et le filtre `IN (0, X)` de la boutique par défaut couvre les deux.
 * La requête d'affichage (`admin/webhooks.php`, l. ~494) n'avait AUCUN tri explicite entre ces
 * doublons : `fetch_object()` retournait une ligne arbitraire, dépendante de l'ordre de lecture du
 * moteur SQL (potentiellement différent entre MySQL et MariaDB) — d'où un état affiché qui ne
 * correspondait ni à ce que la sauvegarde venait d'écrire, ni à un ordre stable dans le temps.
 *
 * Règle de sélection (pure, sans I/O, testable sans base) : à topic égal, la ligne rattachée à la
 * boutique courante (fk_store le plus élevé) prime sur une ligne historique `fk_store = 0` ; à
 * `fk_store` égal, la ligne la plus récente (`rowid` le plus élevé) prime. Le résultat ne dépend
 * JAMAIS de l'ordre dans lequel les lignes sont passées en entrée (réduction par maximum) — c'est
 * précisément la propriété qui manquait à l'ancien tri implicite du moteur SQL.
 *
 * Consommée par les DEUX endroits qui doivent choisir « la » ligne représentative d'un topic
 * (`admin/webhooks.php` : requête d'affichage et boucle de sauvegarde) — une seule fonction, pour
 * ne plus jamais laisser deux copies de ce tri diverger (c'est la duplication qui a produit le
 * hotfix 2.4.6, puis ce hotfix 2.4.7, sur le même symptôme).
 *
 * @param  object[] $candidateRows Lignes `stdClass` (ou compatibles) portant au moins `fk_store`
 *                                 et `rowid`, toutes déjà filtrées sur le même topic/entity/scope
 *                                 boutique en amont (cette fonction ne fait AUCUN filtrage).
 * @return object|null             La ligne retenue, ou null si `$candidateRows` est vide.
 * @since  2.4.7
 */
function doli2shopSelectPreferredWebhookRow(array $candidateRows)
{
    $preferred = null;

    foreach ($candidateRows as $row) {
        if ($preferred === null) {
            $preferred = $row;
            continue;
        }

        $rowFkStore = isset($row->fk_store) ? (int) $row->fk_store : 0;
        $preferredFkStore = isset($preferred->fk_store) ? (int) $preferred->fk_store : 0;

        if ($rowFkStore !== $preferredFkStore) {
            if ($rowFkStore > $preferredFkStore) {
                $preferred = $row;
            }
            continue;
        }

        // fk_store identique : départager par la ligne la plus récente. `rowid` AUTO_INCREMENT
        // croissant = ordre d'insertion, cohérent avec l'ancien `ORDER BY rowid DESC` de la
        // sauvegarde (hotfix 2.4.6) que cette fonction remplace.
        $rowRowid = isset($row->rowid) ? (int) $row->rowid : 0;
        $preferredRowid = isset($preferred->rowid) ? (int) $preferred->rowid : 0;
        if ($rowRowid > $preferredRowid) {
            $preferred = $row;
        }
    }

    return $preferred;
}

/**
 * Calcule le plan de désactivation d'un topic à partir de TOUTES les lignes déjà chargées de son
 * scope (Hotfix 2.4.7, périmètre point 2 — AC4).
 *
 * Fonction pure (aucun accès DB ni API) : classe les lignes en deux listes actionnables par
 * l'appelant (`admin/webhooks.php`) :
 *  - `webhookIdsToDelete` : CHAQUE `webhook_id` non vide trouvé dans le scope, pas seulement celui
 *    de la ligne la mieux classée. Avant ce hotfix, la sauvegarde n'agissait que sur UNE ligne
 *    (`ORDER BY ... LIMIT 1`) : une ligne jumelle portant un `webhook_id` distinct et vivant
 *    survivait à une désactivation, et redevenait « la » ligne retenue par
 *    `doli2shopSelectPreferredWebhookRow()` au rechargement — le symptôme résiduel remonté par
 *    un client après le hotfix 2.4.6 (case toujours cochée malgré « Configuration
 *    sauvegardée »).
 *  - `rowIdsToForceInactiveStatus` : rowid des lignes SANS `webhook_id` mais encore à `status = 1`
 *    (incohérence historique, ex. INSERT partiel). `ShopifyWebhooks::deleteWebhook()` boucle par
 *    `webhook_id` : il ne peut structurellement jamais toucher ces lignes. Sans ce correctif
 *    explicite, elles resteraient affichées « Actif » indéfiniment (périmètre point 4 : l'état
 *    local doit refléter l'action réalisée, pas seulement dépendre des effets de bord du DELETE).
 *
 * @param  object[] $rowsForTopic Lignes du scope (même topic/entity/filtre boutique), déjà
 *                                 chargées par l'appelant (cette fonction ne fait AUCUN filtrage).
 * @return array{webhookIdsToDelete: string[], rowIdsToForceInactiveStatus: int[]}
 * @since  2.4.7
 */
function doli2shopComputeWebhookDeactivationPlan(array $rowsForTopic): array
{
    $webhookIdsToDelete = array();
    $rowIdsToForceInactiveStatus = array();

    foreach ($rowsForTopic as $row) {
        $webhookId = isset($row->webhook_id) ? $row->webhook_id : null;

        if (doli2shopWebhookIdIsLive($webhookId)) {
            $webhookIdsToDelete[] = $webhookId;
            continue;
        }

        // Pas de webhook_id : deleteWebhook() ne pourra jamais atteindre cette ligne (il boucle
        // par webhook_id). Si elle porte encore status = 1, c'est une incohérence à corriger
        // explicitement plutôt qu'à laisser survivre indéfiniment.
        if (isset($row->status) && (int) $row->status === 1 && isset($row->rowid)) {
            $rowIdsToForceInactiveStatus[] = (int) $row->rowid;
        }
    }

    return array(
        'webhookIdsToDelete' => $webhookIdsToDelete,
        'rowIdsToForceInactiveStatus' => $rowIdsToForceInactiveStatus,
    );
}

/**
 * Indique si un chemin issu du manifeste sort du dossier du module (Story 2.4.7-4, AC4).
 *
 * Un manifeste légitime (produit par build/generate_manifest.php) ne contient jamais un tel
 * chemin — cette fonction couvre le cas d'un manifeste corrompu ou modifié à la main, pour que
 * `doli2shopVerifyPackageIntegrity()` puisse rejeter la ligne SANS jamais la résoudre sur le
 * disque (donc sans jamais risquer de sortir du dossier du module) ni lever d'exception.
 *
 * @param  string $relativePath Chemin relatif tel que lu dans le manifeste (non normalisé)
 * @return bool True si le chemin doit être rejeté (absolu, ou contenant un segment `..`)
 * @since  2.4.7
 */
function doli2shopManifestPathEscapesRoot($relativePath)
{
    $normalized = str_replace('\\', '/', (string) $relativePath);

    if ($normalized === '') {
        return true;
    }

    // Chemin absolu Unix (commence par '/') ou Windows (ex. "C:/...")
    if ($normalized[0] === '/' || preg_match('/^[A-Za-z]:\//', $normalized)) {
        return true;
    }

    foreach (explode('/', $normalized) as $segment) {
        if ($segment === '..') {
            return true;
        }
    }

    return false;
}

/**
 * Compare le manifeste d'empreintes livré (build/manifest.md5) à l'état réel du disque
 * (Story 2.4.7-4 — dossier d'un client : deux allers-retours passés à chercher un défaut de
 * code qui n'était en réalité pas déployé chez le client).
 *
 * Fonction PURE (décision Validate n°4) : reçoit le contenu brut du manifeste et un résolveur de
 * fichier INJECTABLE — jamais de `DOL_DOCUMENT_ROOT` codé en dur ici, sinon la fonction ne serait
 * pas testable sans un vrai paquet installé. `admin/diagnostic.php` construit le résolveur réel
 * (voir `doli2shopBuildManifestFileStateResolver()`) et se contente d'appeler cette fonction.
 *
 * Aucune exception ne remonte jamais d'ici : chaque cas de faute (manifeste absent/vide/malformé,
 * chemin sortant du dossier du module, fichier illisible) est absorbé et se traduit par un statut
 * lisible dans le rapport retourné — jamais par un throw.
 *
 * Vocabulaire délibéré (AC9) : un fichier dont l'empreinte diffère est répertorié comme
 * « modifié », jamais « corrompu » — un client qui a patché un fichier à la main, ou dont le
 * transfert FTP a converti les fins de ligne (mode ASCII), mérite un constat neutre, pas une
 * accusation. Le libellé et l'orientation vers la bonne cause restent la responsabilité de la
 * couche d'affichage (`admin/diagnostic.php`) ; ce rapport ne fournit que les faits.
 *
 * @param  string|null $manifestContent   Contenu brut de build/manifest.md5, ou null/'' si le
 *                                        fichier n'existe pas (installation antérieure à cette
 *                                        version, ou installation manuelle) — cas MAJORITAIRE
 *                                        pendant des mois (AC3).
 * @param  callable    $fileStateResolver function(string $relativePath): array{exists: bool,
 *                                        readable: bool, md5: string|null} — état réel, sur
 *                                        disque, du fichier désigné par un chemin relatif au
 *                                        dossier du module. Doit retourner exists=false pour tout
 *                                        ce qui n'est pas un fichier régulier (répertoire, etc.).
 * @return array{
 *     status: string,               'unverifiable'|'conform'|'altered'
 *     total: int,                   Nombre de lignes exploitables du manifeste
 *     conform: int,                 Fichiers dont l'empreinte correspond
 *     modified: string[],           Chemins relatifs dont l'empreinte diffère
 *     missing: string[],            Chemins relatifs absents du disque
 *     unreadable: string[],         Chemins relatifs présents mais illisibles (permission refusée)
 *     invalid_lines: int,           Lignes du manifeste ne respectant pas le format attendu
 *     rejected_paths: string[]      Chemins rejetés car sortant du dossier du module (AC4)
 * }
 * @since  2.4.7
 */
function doli2shopVerifyPackageIntegrity($manifestContent, callable $fileStateResolver)
{
    $report = array(
        'status' => 'unverifiable',
        'total' => 0,
        'conform' => 0,
        'modified' => array(),
        'missing' => array(),
        'unreadable' => array(),
        'invalid_lines' => 0,
        'rejected_paths' => array(),
    );

    // AC3 : manifeste absent (ou vide, ce qui revient au même en pratique — aucune ligne à
    // vérifier) => « non vérifiable », JAMAIS présenté comme une corruption.
    if ($manifestContent === null || trim((string) $manifestContent) === '') {
        return $report;
    }

    $lines = preg_split('/\r\n|\r|\n/', (string) $manifestContent);
    $entries = array();
    $seenPaths = array();

    foreach ($lines as $rawLine) {
        $line = trim($rawLine);
        if ($line === '') {
            continue;
        }

        // Format attendu (généré par build/generate_manifest.php) : "<md5 32 hex>  <chemin>"
        if (!preg_match('/^([a-fA-F0-9]{32})\s+(.+)$/', $line, $matches)) {
            $report['invalid_lines']++;
            continue;
        }

        $expectedMd5 = strtolower($matches[1]);
        $relativePath = trim($matches[2]);

        if ($relativePath === '') {
            $report['invalid_lines']++;
            continue;
        }

        // AC4 : chemin sortant du dossier du module — rejeté SANS être résolu sur le disque.
        if (doli2shopManifestPathEscapesRoot($relativePath)) {
            $report['rejected_paths'][] = $relativePath;
            continue;
        }

        // Revue 3 couches (MEDIUM) : un chemin présent DEUX FOIS dans le manifeste (édition à la
        // main, corruption) était compté deux fois — le même fichier pouvait alors apparaître à la
        // fois dans « conformes » et dans « modifiés », rendant le rapport incohérent. Un manifeste
        // sain n'a jamais de doublon (le générateur indexe par chemin) : une répétition est donc
        // une ligne à écarter, pas une entrée à vérifier deux fois.
        if (isset($seenPaths[$relativePath])) {
            $report['invalid_lines']++;
            continue;
        }
        $seenPaths[$relativePath] = true;

        $entries[] = array('path' => $relativePath, 'md5' => $expectedMd5);
    }

    // Manifeste présent mais sans aucune ligne exploitable (uniquement du vide, du malformé ou du
    // rejeté) : on n'a la preuve d'aucune altération, seulement l'absence de données utilisables —
    // reste « non vérifiable », jamais « corrompu ».
    if (empty($entries)) {
        return $report;
    }

    $report['total'] = count($entries);

    foreach ($entries as $entry) {
        try {
            $state = $fileStateResolver($entry['path']);
        } catch (\Throwable $e) {
            // Le résolveur ne doit jamais lever d'exception, mais si un cas imprévu (ex. erreur
            // de filesystem exotique) en produit une malgré tout, on la traite comme un fichier
            // illisible plutôt que de laisser l'exception remonter et casser tout le diagnostic.
            $report['unreadable'][] = $entry['path'];
            continue;
        }

        $exists = !empty($state['exists']);
        $readable = !empty($state['readable']);
        $actualMd5 = isset($state['md5']) ? $state['md5'] : null;

        if (!$exists) {
            $report['missing'][] = $entry['path'];
            continue;
        }

        if (!$readable || $actualMd5 === null || $actualMd5 === false) {
            $report['unreadable'][] = $entry['path'];
            continue;
        }

        if (strtolower((string) $actualMd5) === $entry['md5']) {
            $report['conform']++;
        } else {
            $report['modified'][] = $entry['path'];
        }
    }

    // Revue 3 couches (CRITICAL, trouvé indépendamment par le Blind Hunter ET l'Edge Case Hunter) :
    // le statut ne regardait QUE modified/missing/unreadable. Un manifeste lui-même abîmé — tronqué
    // en transit, BOM ajouté par un éditeur, ligne corrompue, chemin de traversée injecté — rendait
    // donc « conforme » dès lors que les fichiers des lignes ENCORE LISIBLES étaient présents. Or
    // les entrées perdues ne sont jamais vérifiées : l'outil censé détecter un déploiement partiel
    // rassurait à tort, sur son propre fichier de référence. Un manifeste partiellement inutilisable
    // n'est pas une preuve de conformité : c'est une couverture incomplète, et cela doit se voir.
    if (!empty($report['modified']) || !empty($report['missing']) || !empty($report['unreadable'])) {
        $report['status'] = 'altered';
    } elseif (!empty($report['invalid_lines']) || !empty($report['rejected_paths'])) {
        // Rien ne prouve une altération des fichiers : c'est le manifeste qui est inexploitable en
        // partie. Statut distinct, pour ne dire ni « tout va bien » ni « votre installation est
        // altérée » — les deux seraient faux.
        $report['status'] = 'partial';
    } else {
        $report['status'] = 'conform';
    }

    return $report;
}

/**
 * Construit le résolveur de fichier réel (disque) utilisé par `admin/diagnostic.php` pour
 * `doli2shopVerifyPackageIntegrity()` (Story 2.4.7-4).
 *
 * Isolé de toute constante globale (`DOL_DOCUMENT_ROOT`) : la racine est un PARAMÈTRE, jamais lue
 * en dur ici — c'est ce qui rend `doli2shopVerifyPackageIntegrity()` testable sans dépendre d'une
 * installation Dolibarr réelle. Cette fonction-ci, en revanche, n'est pas pure (accès disque) :
 * elle n'est délibérément pas couverte par les tests unitaires de la fonction de comparaison,
 * seulement exercée par la page de diagnostic elle-même.
 *
 * @param  string $moduleRootDir Chemin absolu du dossier du module installé (ex.
 *                               DOL_DOCUMENT_ROOT . '/custom/doli2shop')
 * @return callable function(string $relativePath): array{exists: bool, readable: bool, md5: string|null}
 * @since  2.4.7
 */
function doli2shopBuildManifestFileStateResolver($moduleRootDir)
{
    $root = rtrim((string) $moduleRootDir, '/');

    return function ($relativePath) use ($root) {
        $absolutePath = $root . '/' . $relativePath;

        if (!is_file($absolutePath)) {
            return array('exists' => false, 'readable' => false, 'md5' => null);
        }

        if (!is_readable($absolutePath)) {
            return array('exists' => true, 'readable' => false, 'md5' => null);
        }

        $md5 = @md5_file($absolutePath);
        if ($md5 === false) {
            return array('exists' => true, 'readable' => false, 'md5' => null);
        }

        return array('exists' => true, 'readable' => true, 'md5' => $md5);
    };
}

/**
 * Détecte une seconde copie du module sur le disque (Story 2.4.7-5 — dossier d'un client).
 *
 * Un client bloqué a fait porter trois échanges sur une question à laquelle le module aurait dû
 * répondre seul : « quel dossier sert la page que je regarde ? ». `build_id` (empreinte du fichier
 * réellement exécuté) et `cron_builds` (jusque-là calculé sur un chemin codé en dur) mesuraient deux
 * dossiers DIFFÉRENTS sans jamais le dire — voir docs/troubleshooting/DEPLOIEMENT_PARTIEL_MODULE.md.
 *
 * Fonction PURE (même décision Validate que `doli2shopVerifyPackageIntegrity()`, Story 2.4.7-4) :
 * aucun accès disque direct, aucune constante Dolibarr — `admin/diagnostic.php` et
 * `admin/health.php` construisent le résolveur réel (voir `doli2shopBuildPathRealpathResolver()`)
 * et la liste des candidats, et se contentent d'appeler cette fonction.
 *
 * AC2 : la liste des candidats n'est PAS dédoublonnée par l'appelant — la clé `'main'` de
 * `$conf->file->dol_document_root` et le candidat explicite `DOL_DOCUMENT_ROOT/custom/doli2shop`
 * désignent le même chemin, et se retrouvent donc tous les deux dans `$candidatePaths`. Le
 * dédoublonnage se fait ICI, sur le chemin RÉSOLU par `$pathRealpathResolver` — jamais sur le
 * chemin brut, qui peut différer textuellement (barre oblique finale, casse du lecteur, etc.) pour
 * un seul et même dossier.
 *
 * AC3 : un candidat identique au dossier exécuté (même chemin, ou lien symbolique pointant vers le
 * même dossier réel une fois résolu) n'est jamais une copie secondaire — aucune alerte ne doit
 * naître d'une installation à copie unique, symlink ou non. `$executedDir` est supposé DÉJÀ résolu
 * (`realpath()`) par l'appelant : cette fonction ne fait que comparer des chaînes, elle ne résout
 * jamais elle-même le dossier exécuté.
 *
 * Revue 3 couches (CRITICAL) : le fallback historique, côté appelant, retombait sur le chemin BRUT
 * (non résolu) de `$executedDir` quand son propre `realpath()` échouait — alors que les candidats,
 * eux, sont TOUJOURS résolus. Sur une installation par lien symbolique (le cas exact que l'AC3
 * protège), la comparaison `===` échouait systématiquement et le module signalait sa PROPRE
 * installation comme copie fantôme. Un client suivant le conseil de suppression aurait détruit son
 * installation réelle. Cette fonction refuse maintenant de conclure quoi que ce soit quand
 * `$executedDir` est vide : elle renvoie le statut `undetermined`, jamais une alerte de copie
 * secondaire construite sur une comparaison qu'on sait invalide.
 *
 * MEDIUM (candidat illisible ≠ candidat absent) : `$pathRealpathResolver` peut aussi renvoyer
 * `false` — distinct de `null` — pour signaler « existe mais n'a pas pu être vérifié »
 * (permissions, `open_basedir` en hébergement mutualisé). Une seconde copie réellement présente
 * mais hors du jail PHP ne doit jamais disparaître en silence : elle est répertoriée à part, dans
 * `unverifiable_candidates`, plutôt que d'être confondue avec un emplacement simplement inutilisé.
 *
 * @param  string   $executedDir           Chemin RÉSOLU (realpath) du dossier du module réellement
 *                                         exécuté (déjà canonique — cette fonction ne le résout pas),
 *                                         ou chaîne vide si l'appelant n'a pas pu le résoudre : dans
 *                                         ce cas, aucune comparaison n'est tentée (statut
 *                                         `undetermined`).
 * @param  string[] $candidatePaths        Chemins bruts (non résolus, potentiellement en double) où
 *                                         Dolibarr peut héberger le module.
 * @param  callable $pathRealpathResolver  function(string $path): string|null|false — résout un
 *                                         chemin candidat en chemin canonique (encapsule
 *                                         `realpath()` + `is_dir()`) ; renvoie `null` si le chemin
 *                                         n'existe pas, ou `false` s'il existe mais n'a pas pu être
 *                                         vérifié (permissions, `open_basedir`). Jamais appelée sur
 *                                         `$executedDir`.
 * @return array{
 *     status: string,                    'undetermined'|'single_copy'|'secondary_copy_detected'
 *     secondary_copies: string[],        Chemins résolus des copies secondaires détectées (dédoublonnés)
 *     unverifiable_candidates: string[]  Chemins bruts des candidats existants mais non vérifiables
 * }
 * @since  2.4.7
 */
function doli2shopDetectSecondaryModuleCopy($executedDir, array $candidatePaths, callable $pathRealpathResolver)
{
    // CRITICAL : $executedDir non résolu => aucune conclusion possible. Comparer un chemin brut à
    // des candidats toujours résolus produirait de faux signalements (cas symlink de l'AC3).
    if ($executedDir === null || $executedDir === '') {
        return array(
            'status' => 'undetermined',
            'secondary_copies' => array(),
            'unverifiable_candidates' => array(),
        );
    }

    $secondaryCopies = array();
    $unverifiableCandidates = array();
    $seenResolvedPaths = array();

    foreach ($candidatePaths as $candidatePath) {
        $resolved = $pathRealpathResolver($candidatePath);

        // Candidat inexistant (emplacement alternatif non utilisé, etc.) : rien à signaler.
        if ($resolved === null || $resolved === '') {
            continue;
        }

        // MEDIUM : candidat présent mais non vérifiable (permissions, open_basedir) — distinct
        // d'un candidat inexistant. Jamais traité comme une copie secondaire (on ne sait pas s'il
        // en est une), jamais non plus passé sous silence.
        if ($resolved === false) {
            $unverifiableCandidates[] = $candidatePath;
            continue;
        }

        // AC2 : dédoublonnage sur le chemin résolu (ex. 'main' == DOL_DOCUMENT_ROOT/custom/doli2shop).
        if (isset($seenResolvedPaths[$resolved])) {
            continue;
        }
        $seenResolvedPaths[$resolved] = true;

        // AC3 : identique (ou symlink vers) le dossier exécuté => pas une copie secondaire.
        if ($resolved === $executedDir) {
            continue;
        }

        $secondaryCopies[] = $resolved;
    }

    return array(
        'status' => empty($secondaryCopies) ? 'single_copy' : 'secondary_copy_detected',
        'secondary_copies' => $secondaryCopies,
        'unverifiable_candidates' => $unverifiableCandidates,
    );
}

/**
 * Construit le résolveur réel (disque) utilisé par `admin/diagnostic.php` et `admin/health.php`
 * pour `doli2shopDetectSecondaryModuleCopy()` (Story 2.4.7-5).
 *
 * Isolé de tout accès disque direct dans la fonction pure : celle-ci reçoit ce résolveur en
 * paramètre, jamais `realpath()`/`is_dir()` en dur — c'est ce qui la rend testable sans dossier
 * réel sur disque. Cette fonction-ci, en revanche, n'est pas pure : elle n'est délibérément pas
 * couverte par les tests unitaires de la fonction de détection, seulement exercée par les pages de
 * diagnostic elles-mêmes.
 *
 * MEDIUM (candidat illisible ≠ candidat absent) : `realpath()`/`is_dir()` échouent de la même façon
 * que le chemin n'existe pas DU TOUT ou qu'il existe mais reste hors de portée du process PHP
 * (permissions refusées, `open_basedir` en hébergement mutualisé). Une seconde copie réellement
 * présente mais hors du jail PHP ne serait alors jamais signalée. On distingue donc les deux : si
 * `is_dir()` sur le chemin BRUT (non résolu) échoue aussi, le chemin n'existe vraiment pas (`null`) ;
 * s'il réussit alors que la résolution canonique a échoué, le chemin existe mais n'a pas pu être
 * vérifié (`false`).
 *
 * @return callable function(string $path): string|null|false — chemin canonique résolu ; `null` si
 *                   le chemin n'existe pas ; `false` s'il existe mais n'a pas pu être vérifié
 *                   (permissions, `open_basedir`).
 * @since  2.4.7
 */
function doli2shopBuildPathRealpathResolver()
{
    return function ($path) {
        $path = (string) $path;
        $resolved = @realpath($path);

        if ($resolved !== false && is_dir($resolved)) {
            return $resolved;
        }

        // La résolution canonique a échoué : reste à savoir si le chemin n'existe simplement pas,
        // ou s'il existe mais que PHP ne peut pas le vérifier complètement.
        if (!@is_dir($path)) {
            return null;
        }

        return false;
    };
}

/**
 * Construit la liste (dédoublonnée, filtrée) des emplacements où Dolibarr peut héberger le module,
 * pour `doli2shopDetectSecondaryModuleCopy()` (Story 2.4.7-5).
 *
 * Fonction PURE (aucun accès disque, aucune constante Dolibarr) : `admin/diagnostic.php` et
 * `admin/health.php` construisaient chacune, en copié-collé, la même liste — `DOL_DOCUMENT_ROOT` +
 * boucle sur `$conf->file->dol_document_root` — sans qu'aucun test ne la couvre. Extraite ici, elle
 * devient testable indépendamment des deux pages.
 *
 * Tolérance délibérée : `$documentRootConfig` peut être `null`, un tableau vide ou même une valeur
 * non-tableau — toutes les installations Dolibarr ne déclarent pas de racine alternative
 * (`dolibarr_main_document_root_alt` absent de `conf.php`). Toute entrée vide ou non-chaîne (y
 * compris le segment vide qu'un `dolibarr_main_document_root_alt` mal formé du type `';;'` produit
 * une fois éclaté) est ignorée plutôt que transformée en candidat `/custom/doli2shop` à la racine
 * du filesystem.
 *
 * @param  string      $documentRoot        Racine principale (DOL_DOCUMENT_ROOT).
 * @param  mixed       $documentRootConfig  `$conf->file->dol_document_root` (tableau clé 'main' +
 *                                          clés 'altN'), ou absent/vide/non-tableau.
 * @return string[] Chemins candidats bruts (non résolus), dédoublonnés.
 * @since  2.4.7
 */
function doli2shopBuildModuleLocationCandidates($documentRoot, $documentRootConfig)
{
    $candidates = array();

    $appendCandidate = function ($root) use (&$candidates) {
        if (!is_string($root)) {
            return;
        }

        $trimmedRoot = rtrim($root, '/');
        if ($trimmedRoot === '') {
            // Segment vide (racine manquante, ou séparateur `;;` mal formé) : ne produit PAS un
            // candidat '/custom/doli2shop' à la racine du filesystem.
            return;
        }

        $candidates[] = $trimmedRoot . '/custom/doli2shop';
    };

    $appendCandidate($documentRoot);

    if (is_array($documentRootConfig)) {
        foreach ($documentRootConfig as $altRoot) {
            $appendCandidate($altRoot);
        }
    }

    return array_values(array_unique($candidates));
}

/**
 * Résume l'inventaire des lignes de webhooks (Story 2.4.7-6 — extraction depuis
 * admin/diagnostic.php::checkWebhookRows(), section aussi portée sur admin/health.php).
 *
 * Fonction PURE (AC3) : reçoit les lignes déjà lues et ne fait que compter, détecter les topics
 * réellement ambigus et borner l'affichage — aucun accès disque ni base ici. La requête SQL reste
 * dans chaque page appelante, exactement comme `doli2shopBuildManifestFileStateResolver()` pour
 * `checkFileIntegrity()` : partager le RÉSULTAT, pas la lecture.
 *
 * Contrainte de nommage (AC3) : ne pas confondre avec `doli2shopComputeWebhookTopicState()` ni
 * `doli2shopSelectPreferredWebhookRow()`, qui outillent la DÉSACTIVATION des webhooks — cette
 * fonction sert l'INVENTAIRE affiché dans l'export de diagnostic, un usage différent.
 *
 * Revue 3 couches (HIGH, Story 2.4.7-6) : le regroupement se faisait sur `topic` SEUL, sans
 * `fk_store` — or une ligne par boutique et par topic est le fonctionnement NORMAL du
 * multi-boutiques (`class/shopifywebhooks.class.php` insère volontairement une ligne par
 * boutique). Toute installation à 2+ boutiques voyait donc chacun de ses topics signalé à tort.
 * Seules deux configurations sont réellement ambiguës :
 *  (a) plusieurs lignes portant le MÊME `fk_store` pour un topic (vrai doublon) ; ou
 *  (b) une ligne `fk_store = 0` (héritée d'avant le multi-boutiques, qui s'applique à TOUTE
 *      boutique) cohabitant avec au moins une ligne `fk_store > 0` pour ce même topic — c'est
 *      cette cohabitation qui a produit les défauts 2.4.6 et 2.4.7, pas la pluralité de boutiques.
 * Une ligne par boutique DISTINCTE, sans ligne `fk_store = 0`, n'est PAS un doublon.
 *
 * @param  object[] $rows          Lignes lues depuis llx_doli2shop_webhooks (stdClass avec au
 *                                 moins rowid, topic, fk_store, webhook_id, status), dans l'ordre
 *                                 de la requête (ORDER BY topic, fk_store, rowid).
 * @param  int      $maxRowsListed Plafond d'affichage — les deux pages utilisent 40, même
 *                                 convention que checkModuleLocation()/checkFileIntegrity(). Une
 *                                 valeur négative est ramenée à 0 (revue 3 couches, MEDIUM) : sans
 *                                 cette garde, `array_slice($rows, 0, -5)` renverrait « tout sauf
 *                                 les 5 derniers » au lieu de rien.
 * @return array{
 *     total: int,                                Nombre total de lignes
 *     duplicated_topics: array<string, int>,      Topic => nombre de lignes, UNIQUEMENT les topics
 *                                                  réellement ambigus (voir ci-dessus), borné à
 *                                                  $maxRowsListed comme le reste de l'affichage
 *     duplicated_topics_omitted: int,             Nombre de topics ambigus au-delà du plafond
 *     rows_listed: object[],                      Sous-ensemble borné des lignes reçues, dans
 *                                                  l'ordre reçu
 *     rows_omitted: int                           Nombre de lignes au-delà du plafond
 * }
 * @since  2.4.7
 */
function doli2shopSummarizeWebhookInventoryRows(array $rows, $maxRowsListed = 40)
{
    $maxRowsListed = max(0, (int) $maxRowsListed);

    // Regroupe par topic PUIS par fk_store au sein du topic (voir docblock ci-dessus pour le
    // détail des deux configurations réellement ambiguës).
    $topicFkStoreCounts = array(); // topic => [fk_store => nombre de lignes]
    $topicTotals = array(); // topic => nombre total de lignes (affiché quelle que soit l'ambiguïté)
    foreach ($rows as $row) {
        $topicKey = (string) $row->topic;
        $fkStore = (int) $row->fk_store;

        $topicTotals[$topicKey] = isset($topicTotals[$topicKey]) ? $topicTotals[$topicKey] + 1 : 1;

        if (!isset($topicFkStoreCounts[$topicKey])) {
            $topicFkStoreCounts[$topicKey] = array();
        }
        $topicFkStoreCounts[$topicKey][$fkStore] = isset($topicFkStoreCounts[$topicKey][$fkStore])
            ? $topicFkStoreCounts[$topicKey][$fkStore] + 1
            : 1;
    }

    $duplicatedTopics = array();
    foreach ($topicFkStoreCounts as $topicKey => $fkStoreCounts) {
        $hasRealDuplicate = false;
        foreach ($fkStoreCounts as $countForStore) {
            if ($countForStore > 1) {
                $hasRealDuplicate = true;
                break;
            }
        }

        // fk_store=0 présent ET au moins une autre valeur de fk_store présente pour ce topic.
        $hasLegacyCohabitation = isset($fkStoreCounts[0]) && count($fkStoreCounts) > 1;

        if ($hasRealDuplicate || $hasLegacyCohabitation) {
            $duplicatedTopics[$topicKey] = $topicTotals[$topicKey];
        }
    }

    // Finition (revue 3 couches, LOW) : même convention de troncature que le reste de la page.
    $duplicatedTopicsListed = array_slice($duplicatedTopics, 0, $maxRowsListed, true);
    $duplicatedTopicsOmitted = count($duplicatedTopics) - count($duplicatedTopicsListed);

    $rowsListed = array_slice($rows, 0, $maxRowsListed);
    $rowsOmitted = count($rows) - count($rowsListed);

    return array(
        'total' => count($rows),
        'duplicated_topics' => $duplicatedTopicsListed,
        'duplicated_topics_omitted' => $duplicatedTopicsOmitted,
        'rows_listed' => $rowsListed,
        'rows_omitted' => $rowsOmitted,
    );
}

/**
 * Construit le rapport « écart de totaux Shopify/Dolibarr » affiché par
 * admin/health.php::checkRecentSyncs() et son pendant admin/diagnostic.php (même section,
 * `DiagSectionSyncTitle` — Story ecart-de-totaux-shopify-dolibarr-signale-seulement-en-journal,
 * AC1/AC2/AC3).
 *
 * Fonction PURE (même pattern que doli2shopSummarizeWebhookInventoryRows() /
 * doli2shopResolveOAuthDomainConflict()) : aucun `$langs`, aucun `addCheck()`, aucun accès `$db` —
 * les deux pages admin exécutent la requête SQL (COUNT ... GROUP BY totals_mismatch_severity,
 * puis SELECT ref/severity des N plus récentes) et passent les faits bruts ici. C'est le SEUL
 * moyen d'avoir une preuve par test unitaire de ce diagnostic : le corps des deux pages admin
 * n'est pas testable unitairement (pas de bootstrap Dolibarr complet en test).
 *
 * AC3 : le statut remonté distingue explicitement l'écart d'arrondi (tolérable, quelques
 * centimes) de l'écart PROPORTIONNEL (un facteur constant sur le total, signature d'une erreur de
 * calcul systématique — cf. ShopifyOrderManager::classifyTotalsMismatch()) : la présence de
 * ne serait-ce qu'un seul écart proportionnel fait remonter le statut à 'error' (rouge), même si le
 * nombre d'écarts d'arrondi est nul par ailleurs — un écart proportionnel mérite une
 * investigation prioritaire, pas d'être noyé dans une moyenne.
 *
 * @param  int      $roundingCount      Nombre de commandes en écart 'rounding' (severity)
 * @param  int      $proportionalCount  Nombre de commandes en écart 'proportional' (severity)
 * @param  string[] $recentOrderRefs    Références des commandes concernées, PLUS RÉCENTES
 *                                      D'ABORD (ordre déjà trié par l'appelant, ex. `ORDER BY
 *                                      o.tms DESC`) — sert l'AC1 (« identification des commandes
 *                                      concernées »), pas seulement un compteur.
 * @param  int      $maxOrdersListed    Plafond d'affichage de la liste (même convention que
 *                                      doli2shopSummarizeWebhookInventoryRows(), négatif ramené à 0)
 * @return array{
 *     total: int,
 *     rounding: int,
 *     proportional: int,
 *     status: string,               'success' (aucun écart) | 'warning' (arrondi seul) |
 *                                    'error' (au moins un écart proportionnel)
 *     sample_refs: string[],        Sous-ensemble borné de $recentOrderRefs, dans l'ordre reçu
 *     sample_omitted: int           Nombre de références au-delà du plafond
 * }
 * @since  2.5.3
 */
function doli2shopBuildOrdersTotalsMismatchReport($roundingCount, $proportionalCount, array $recentOrderRefs = array(), $maxOrdersListed = 10)
{
    $roundingCount = max(0, (int) $roundingCount);
    $proportionalCount = max(0, (int) $proportionalCount);
    $maxOrdersListed = max(0, (int) $maxOrdersListed);

    if ($proportionalCount > 0) {
        $status = 'error';
    } elseif ($roundingCount > 0) {
        $status = 'warning';
    } else {
        $status = 'success';
    }

    $sampleRefs = array_slice($recentOrderRefs, 0, $maxOrdersListed);
    $sampleOmitted = count($recentOrderRefs) - count($sampleRefs);

    return array(
        'total' => $roundingCount + $proportionalCount,
        'rounding' => $roundingCount,
        'proportional' => $proportionalCount,
        'status' => $status,
        'sample_refs' => $sampleRefs,
        'sample_omitted' => $sampleOmitted,
    );
}

/**
 * Construit le rapport de non-appariés SKU (variantes/déclinaisons) pour l'écran de diagnostic —
 * fonction PURE (aucun $db, aucun $langs, aucun addCheck()), appelée TELLE QUELLE par
 * admin/health.php ET admin/diagnostic.php (checkRecentSyncs()) : c'est la SEULE partie testable
 * unitairement de ces deux pages (pas de bootstrap Dolibarr complet en test) — même motif que
 * doli2shopBuildOrdersTotalsMismatchReport() ci-dessus.
 *
 * Story variante-sans-correspondance-sku-ignoree-en-silence (AC1/AC2/AC3) :
 * `ImportProducts::updateVariantInventory()` appariait les déclinaisons Dolibarr aux variantes
 * Shopify uniquement par SKU, mais un `if` sans `else` avalait en silence toute
 * déclinaison/variante sans correspondance (0 log, 0 remontée écran) — signalé en production par
 * une cliente dont le stock d'une déclinaison restait figé à 0 malgré un diagnostic à "0 erreur".
 * Le compte de non-appariés (les deux sens) doit désormais remonter à l'écran, pas seulement au
 * journal.
 *
 * @param  int      $dolMismatchCount      Somme des `variant_mismatch_dol_count` en base
 *                                         (déclinaisons Dolibarr sans variante Shopify)
 * @param  int      $shopifyMismatchCount  Somme des `variant_mismatch_shopify_count` en base
 *                                         (variantes Shopify sans déclinaison Dolibarr)
 * @param  string[] $recentProductRefs     Références des produits concernés, PLUS RÉCEMMENT
 *                                         calculés d'abord (déjà triés par l'appelant, ex.
 *                                         `ORDER BY variant_mismatch_tms DESC`) — sert
 *                                         l'identification des produits concernés, pas seulement
 *                                         un compteur.
 * @param  int      $maxProductsListed     Plafond d'affichage de la liste (même convention que
 *                                         doli2shopBuildOrdersTotalsMismatchReport(), négatif
 *                                         ramené à 0)
 * @return array{
 *     total: int,
 *     dol: int,
 *     shopify: int,
 *     status: string,               'success' (aucun non-apparié) | 'error' (au moins un, des
 *                                    deux côtés — un stock figé à tort n'est jamais un simple
 *                                    avertissement, cf. story)
 *     sample_refs: string[],        Sous-ensemble borné de $recentProductRefs, dans l'ordre reçu
 *     sample_omitted: int           Nombre de références au-delà du plafond
 * }
 * @since  2.5.5
 */
function doli2shopBuildVariantMismatchReport($dolMismatchCount, $shopifyMismatchCount, array $recentProductRefs = array(), $maxProductsListed = 10)
{
    $dolMismatchCount = max(0, (int) $dolMismatchCount);
    $shopifyMismatchCount = max(0, (int) $shopifyMismatchCount);
    $maxProductsListed = max(0, (int) $maxProductsListed);

    $total = $dolMismatchCount + $shopifyMismatchCount;
    $status = ($total > 0) ? 'error' : 'success';

    $sampleRefs = array_slice($recentProductRefs, 0, $maxProductsListed);
    $sampleOmitted = count($recentProductRefs) - count($sampleRefs);

    return array(
        'total' => $total,
        'dol' => $dolMismatchCount,
        'shopify' => $shopifyMismatchCount,
        'status' => $status,
        'sample_refs' => $sampleRefs,
        'sample_omitted' => $sampleOmitted,
    );
}

/**
 * Détermine la CAUSE du diagnostic photos produit à partir des faits mesurés — jamais un
 * verdict « échec » générique (Story 57-4, AC1/AC1bis/AC2).
 *
 * Fonction PURE (pattern `doli2shopResolveOAuthDomainConflict()`) : aucun `$langs`, aucun
 * `addCheck()` — `admin/diagnostic.php::checkProductPhotoSync()` et son pendant
 * `admin/health.php` appellent cette fonction avec les faits bruts (sortie de
 * `DolibarrDirectFileResolver::describeProductPhotosDir()` + comptages), puis traduisent
 * `cause` via i18n. C'est le SEUL moyen d'avoir une preuve par test unitaire de ce diagnostic :
 * le corps des deux pages admin, lui, n'est pas testable unitairement (pas de bootstrap Dolibarr
 * complet en test).
 *
 * Ordre de priorité des causes (la première condition vraie l'emporte) :
 * 0. FILET DE SÉCURITÉ (FIX-CRITICAL, code review 57-4) — `listedImagesCount > 0` l'emporte
 *    TOUJOURS sur `dir_not_found`/`dir_not_readable`, quel que soit l'état rapporté par
 *    `$dirDescribe`. Une lecture réelle réussie (au moins une image effectivement listée par
 *    `listProductImages()`) est la preuve la plus forte possible que le chemin fonctionne ;
 *    l'état du répertoire n'est alors qu'une information de contexte, jamais un verdict
 *    contraire. Défense en profondeur : `describeProductPhotosDir()` itère désormais sur tous
 *    les candidats et ne devrait plus produire cette contradiction en pratique, mais cette
 *    fonction reste la SEULE testable unitairement pour le prouver — ne jamais retirer ce garde.
 * 1. `dir_unresolved`     — `describeProductPhotosDir()['path']` est null (multidir_output non
 *                           résolu : vide, non-string, ou préfixé `error-`).
 * 2. `dir_not_found`      — chemin résolu mais répertoire absent du disque.
 * 3. `dir_not_readable`   — répertoire existant mais non lisible (permissions, mutualisé).
 * 4. `file_missing_on_disk` — au moins une ligne `llx_ecm_files` indexée pour ce produit, mais
 *                           AUCUNE image effectivement listée (désynchronisation base/disque).
 * 5. `ok`                 — au moins une image listée : le chemin réellement emprunté par le
 *                           module fonctionne de bout en bout.
 * 6. `no_indexed_images`  — répertoire accessible, mais aucune ligne `llx_ecm_files` pour ce
 *                           produit (cas normalement inatteignable en pratique : l'appelant
 *                           sélectionne un produit connu pour avoir au moins une ligne indexée
 *                           — conservé par sûreté, jamais un crash sur un compte à 0).
 *
 * `entityMismatch` est calculé INDÉPENDAMMENT de la cause ci-dessus (il ne la remplace ni ne la
 * bloque) : `describeProductPhotosDir()`/`listProductImages()` résolvent déjà correctement via
 * `$product->entity` (invariant FIX-HIGH-2 de 57-1) — un produit d'une autre entité que
 * `$conf->entity` (multi-company, entités partagées) n'est donc pas une erreur en soi, mais reste
 * un fait à signaler explicitement à l'écran (transparence sur le produit-témoin sélectionné).
 *
 * @param  array{path:?string,exists:bool,readable:bool,reason:?string} $dirDescribe Sortie de
 *                              `DolibarrDirectFileResolver::describeProductPhotosDir()`
 * @param  int      $ecmFilesRowCount  Sortie de `countIndexedProductImages()` — lignes indexées,
 *                              indépendamment de leur présence disque
 * @param  int      $listedImagesCount Sortie de `count(listProductImages())` — images réellement
 *                              lisibles sur disque
 * @param  int|null $productEntity  `$product->entity`, ou null si non renseignée
 * @param  int      $currentEntity  `$conf->entity` au moment du diagnostic
 * @return array{status:string,cause:string,entityMismatch:bool} `status` ∈ success|warning|error
 *                              (vocabulaire `addCheck()`, cf. admin/diagnostic.php::addCheck()) ;
 *                              `cause` = code stable pour traduction i18n (jamais affiché brut) ;
 *                              `entityMismatch` = true si `$productEntity` diffère de
 *                              `$currentEntity` (null = non renseignée, jamais considéré différent)
 * @since  2.5.0
 */
function doli2shopResolveProductPhotoDiagnosticCause(
    array $dirDescribe,
    int $ecmFilesRowCount,
    int $listedImagesCount,
    ?int $productEntity,
    int $currentEntity
): array {
    $entityMismatch = ($productEntity !== null && $productEntity !== $currentEntity);

    if ($listedImagesCount > 0) {
        // FIX-CRITICAL (code review 57-4) : filet de sécurité — une lecture réelle réussie ne
        // peut jamais être un défaut de répertoire. Ne JAMAIS retirer ce garde, cf. docblock.
        $status = 'success';
        $cause = 'ok';
    } elseif ($dirDescribe['path'] === null) {
        $status = 'error';
        $cause = 'dir_unresolved';
    } elseif (!$dirDescribe['exists']) {
        $status = 'error';
        $cause = 'dir_not_found';
    } elseif (!$dirDescribe['readable']) {
        $status = 'error';
        $cause = 'dir_not_readable';
    } elseif ($ecmFilesRowCount > 0 && $listedImagesCount === 0) {
        $status = 'error';
        $cause = 'file_missing_on_disk';
    } else {
        // $listedImagesCount === 0 ici (déjà traité par le filet de sécurité ci-dessus sinon).
        $status = 'warning';
        $cause = 'no_indexed_images';
    }

    return array('status' => $status, 'cause' => $cause, 'entityMismatch' => $entityMismatch);
}

/**
 * Pendant catégorie de {@see doli2shopResolveProductPhotoDiagnosticCause()} — Story 57-4 (AC3).
 *
 * Différences ASSUMÉES avec le volet produit (asymétrie déjà documentée dans
 * `DolibarrDirectFileResolver` — 57-7) : les photos de catégorie ne sont JAMAIS indexées dans
 * `llx_ecm_files` (`Categorie::add_photo()` n'appelle jamais `addFileIntoDatabaseIndex()`), donc
 * il n'existe PAS de cause `file_missing_on_disk` symétrique — le disque EST la seule source de
 * vérité, il ne peut pas diverger d'un index qui n'existe pas.
 *
 * Ordre de priorité des causes :
 * 0. FILET DE SÉCURITÉ (FIX-CRITICAL, code review 57-4) — `listedImagesCount > 0` l'emporte
 *    TOUJOURS sur `dir_not_found`/`dir_not_readable`, symétrique au filet du volet produit
 *    (@see doli2shopResolveProductPhotoDiagnosticCause()). Ne jamais retirer ce garde.
 * 1. `dir_unresolved`   — `describeCategoryPhotosDir()['path']` est null (catégorie sans id, ou
 *                         multidir_output non résolu).
 * 2. `dir_not_found`    — chemin résolu mais répertoire absent du disque.
 * 3. `dir_not_readable` — répertoire existant mais non lisible.
 * 4. `ok`               — au moins une image listée.
 * 5. `no_images`        — répertoire accessible, aucune image trouvée (catégorie sans photo —
 *                         cas normal, jamais un défaut du module).
 *
 * @param  array{path:?string,exists:bool,readable:bool,reason:?string} $dirDescribe Sortie de
 *                              `DolibarrDirectFileResolver::describeCategoryPhotosDir()`
 * @param  int      $listedImagesCount Sortie de `count(listCategoryImages())`
 * @param  int|null $categoryEntity `$category->entity`, ou null si non renseignée
 * @param  int      $currentEntity  `$conf->entity` au moment du diagnostic
 * @return array{status:string,cause:string,entityMismatch:bool}
 * @since  2.5.0
 */
function doli2shopResolveCategoryPhotoDiagnosticCause(
    array $dirDescribe,
    int $listedImagesCount,
    ?int $categoryEntity,
    int $currentEntity
): array {
    $entityMismatch = ($categoryEntity !== null && $categoryEntity !== $currentEntity);

    if ($listedImagesCount > 0) {
        // FIX-CRITICAL (code review 57-4) : filet de sécurité — une lecture réelle réussie ne
        // peut jamais être un défaut de répertoire. Ne JAMAIS retirer ce garde, cf. docblock.
        $status = 'success';
        $cause = 'ok';
    } elseif ($dirDescribe['path'] === null) {
        $status = 'error';
        $cause = 'dir_unresolved';
    } elseif (!$dirDescribe['exists']) {
        $status = 'error';
        $cause = 'dir_not_found';
    } elseif (!$dirDescribe['readable']) {
        $status = 'error';
        $cause = 'dir_not_readable';
    } else {
        $status = 'warning';
        $cause = 'no_images';
    }

    return array('status' => $status, 'cause' => $cause, 'entityMismatch' => $entityMismatch);
}

/**
 * Calcule le réalignement de DOLI2SHOP_HISTORICAL_IMPORT_RESUME_DATE quand la date de début
 * (`historical_import_start_date`) est modifiée alors que l'import historique est DÉJÀ activé
 * (Story 63-18, AC1/AC2).
 *
 * Avant cette story, la copie START_DATE -> RESUME_DATE n'existait QUE sur la transition
 * désactivé -> activé (`admin/setup.php`) : un utilisateur qui corrigeait la date de début pendant
 * que l'import était déjà en cours ne voyait donc aucun effet, alors que l'aide du champ affirmait
 * l'inverse. Cette fonction est PURE (aucune lecture/écriture de constante, aucune dépendance
 * Dolibarr) pour rester testable directement : `admin/setup.php` se contente d'appliquer la
 * décision qu'elle retourne.
 *
 * @param  string $newStartDate      Nouvelle valeur postée pour historical_import_start_date (peut être vide)
 * @param  string $oldStartDate      Valeur actuellement stockée dans DOLI2SHOP_HISTORICAL_IMPORT_START_DATE
 * @param  string $currentResumeDate Valeur actuelle de DOLI2SHOP_HISTORICAL_IMPORT_RESUME_DATE (peut être vide)
 * @return array{shouldRealign:bool,clearResumeDate:bool,newResumeDate:?string,warnAdvanced:bool}
 *              shouldRealign   true si START_DATE a changé et qu'un réalignement est nécessaire
 *              clearResumeDate true si RESUME_DATE doit être effacée (nouvelle date de début vide)
 *              newResumeDate   nouvelle valeur de RESUME_DATE à écrire (null si clearResumeDate)
 *              warnAdvanced    true si le point de reprise ACTUEL est plus ancien que la nouvelle
 *                              date de début : le réalignement va donc AVANCER le point de reprise
 *                              et sauter des commandes intermédiaires — à signaler explicitement à
 *                              l'utilisateur (AC1), jamais en silence
 * @since  2.5.2
 */
function doli2shopComputeHistoricalResumeRealignment(string $newStartDate, string $oldStartDate, string $currentResumeDate): array
{
    $result = array(
        'shouldRealign' => false,
        'clearResumeDate' => false,
        'newResumeDate' => null,
        'warnAdvanced' => false,
    );

    if ($newStartDate === $oldStartDate) {
        // Aucun changement de START_DATE : rien à réaligner (évite de ré-écrire RESUME_DATE à
        // chaque submit de l'onglet orders alors que la date de début n'a pas bougé).
        return $result;
    }

    $result['shouldRealign'] = true;

    if (empty($newStartDate)) {
        $result['clearResumeDate'] = true;
        return $result;
    }

    $result['newResumeDate'] = $newStartDate;

    // Comparaison lexicographique volontaire : les deux valeurs sont des dates ISO (YYYY-MM-DD
    // ou YYYY-MM-DDTHH:MM:SSZ), pour lesquelles l'ordre lexicographique == l'ordre chronologique.
    // Review 3 couches du 24/08 (LOW) : cette hypothèse n'était pas vérifiée — une valeur non ISO
    // (saisie corrompue, ancien format) produirait une comparaison lexicographique incohérente
    // sans jamais planter, mais avec un `warnAdvanced` potentiellement faux. On valide donc le
    // format des DEUX valeurs avant de comparer ; une valeur qui ne ressemble pas à une date ISO
    // désactive l'avertissement plutôt que de le fonder sur une comparaison qui n'a pas de sens
    // (mieux vaut ne pas avertir que d'avertir à tort sur une donnée illisible).
    $looksLikeIsoDate = static function (string $value): bool {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}:\d{2})?/', $value);
    };

    if (
        !empty($currentResumeDate)
        && $looksLikeIsoDate($currentResumeDate)
        && $looksLikeIsoDate($newStartDate)
        && $currentResumeDate < $newStartDate
    ) {
        $result['warnAdvanced'] = true;
    }

    return $result;
}

/**
 * Détermine si une passe du CRON d'import historique a épuisé la plage de commandes configurée
 * (Story 63-18, AC4/AC5) : complet si le plafond par exécution (`$maxImportsPerRun`) n'a PAS été
 * atteint ET qu'il n'y a plus de page suivante côté Shopify (`pageInfo.hasNextPage`). Fonction
 * PURE (aucune lecture/écriture de constante, aucun appel réseau) pour rester testable sans
 * dépendances Dolibarr/Shopify — `ShopifyHistoricalImportCron::executeCron()` se contente
 * d'appliquer la décision qu'elle retourne (écrit COMPLETED + COMPLETED_DATE si true).
 *
 * Décision retenue (arbitrage Dev, AC4) : `hasNextPage == false` sur une passe qui n'a PAS été
 * interrompue par le plafond. Une passe interrompue par le plafond (`imported >= maxImportsPerRun`)
 * n'est jamais complète, même si `hasNextPage` devient false par ailleurs — le point de reprise a
 * seulement avancé, pas fini. Cas limite assumé : si le plafond est atteint EXACTEMENT sur la
 * dernière commande disponible (plus aucune ensuite), cette passe rapporte "non complet" ; la passe
 * SUIVANTE, qui ne trouvera plus aucune commande, le détectera. Complétion retardée d'une passe,
 * jamais fausse — préférable à un TOTAL_COUNT ou une complétion inventés.
 *
 * Amendement — review 3 couches du 24/08 (HIGH) : `$failedThisPass` entre désormais dans la
 * décision. Avant cet amendement, une passe où 100% des commandes traitées échouaient
 * (`processSingleOrderFromWebhook()` en erreur pour chacune) et dont la pagination s'épuisait
 * (`hasNextPage=false`) était rapportée "complète" — `imported=0 < maxImportsPerRun` et
 * `!hasNextPage` suffisaient, sans regarder si ce zéro venait d'une plage vide ou d'échecs. Une
 * passe qui n'a QUE des échecs n'est pas une passe réussie : `$failedThisPass > 0` bloque
 * désormais la complétion, quel que soit le reste.
 *
 * @param  int  $importedThisPass Nombre de commandes réellement importées durant cette passe
 * @param  int  $maxImportsPerRun Plafond configuré par passe (DOLI2SHOP_HISTORICAL_MAX_PER_RUN)
 * @param  bool $hasNextPage      Dernier pageInfo.hasNextPage retourné par Shopify pour cette passe
 * @param  int  $failedThisPass   Nombre de commandes dont le traitement a échoué durant cette passe
 *                                 (défaut 0, rétrocompatible avec les appels antérieurs à l'amendement)
 * @return bool
 * @since  2.5.2
 */
function doli2shopIsHistoricalImportPassComplete(int $importedThisPass, int $maxImportsPerRun, bool $hasNextPage, int $failedThisPass = 0): bool
{
    return ($importedThisPass < $maxImportsPerRun) && !$hasNextPage && ($failedThisPass === 0);
}

/**
 * Décide de l'action à appliquer aux constantes de complétion de l'import historique
 * (DOLI2SHOP_HISTORICAL_IMPORT_COMPLETED / _COMPLETED_DATE) à la fin d'une passe du CRON.
 *
 * Ajoutée par la review 3 couches du 24/08 (CRITICAL). Chaîne du défaut corrigé ici : sur un 401
 * persistant après refresh+retry, ou sur toute erreur GraphQL autre que "Throttled", ou sur le
 * throttle épuisé après ses relances, `ShopifyApi::executeGraphQL()` ne lève AUCUNE exception —
 * elle renvoie la réponse brute (`$decoded`), en erreur. `ShopifyOrderManager::fetchHistoricalOrdersBatch()`
 * redescendait cette réponse en erreur avec EXACTEMENT la même signature qu'une plage réellement
 * épuisée (`orders => [], hasNextPage => false`) — `doli2shopIsHistoricalImportPassComplete()`
 * concluait donc à tort à la complétion (`imported=0 < plafond`, `!hasNextPage`), et
 * `ShopifyHistoricalImportCleanupCron` désactivait ensuite le CRON d'import sur un import qui
 * n'avait RIEN importé. Le correctif : `fetchHistoricalOrdersBatch()` distingue maintenant les deux
 * cas (clé `'error' => true` du tableau retourné, cf. Completion Notes) — cette distinction devient
 * le premier paramètre ici, `$batchHadError`, qui prime sur tout le reste.
 *
 * Fonction PURE : ne lit ni n'écrit aucune constante, ne fait aucun appel réseau/DB. Le CRON se
 * contente d'appliquer l'action retournée. Trois issues possibles :
 *  - 'complete'   : écrire COMPLETED=1 (COMPLETED_DATE seulement si pas déjà complet avant)
 *  - 'reset'      : écrire COMPLETED=0 + COMPLETED_DATE=0 — du travail est réapparu après une
 *                    complétion antérieure (comportement Task 3 préexistant, conservé à l'identique)
 *  - 'no_change'  : NE RIEN ÉCRIRE — soit la réponse de cette passe est INEXPLOITABLE
 *                    (`$batchHadError === true` : on ne sait ni si la plage est épuisée ni si elle
 *                    contient encore des commandes — écrire 1 serait aussi arbitraire qu'écrire 0),
 *                    soit la passe n'est simplement pas complète et ne l'était pas non plus avant.
 *                    Volontaire : sur erreur, on ne réinitialise PAS non plus un état "complet"
 *                    antérieur — cette passe n'apporte aucune preuve qu'il ait changé, la prochaine
 *                    passe qui réussit tranchera.
 *
 * @param  bool $batchHadError      true si fetchHistoricalOrdersBatch() a signalé une réponse API
 *                                   inexploitable pour cette passe (401 persistant, throttle épuisé,
 *                                   erreur GraphQL, garde "aucun filtre") — jamais une plage vide légitime.
 * @param  int  $importedThisPass   Commandes réellement importées durant cette passe.
 * @param  int  $failedThisPass     Commandes dont le traitement a échoué durant cette passe.
 * @param  int  $maxImportsPerRun   Plafond configuré par passe.
 * @param  bool $hasNextPage        Dernier pageInfo.hasNextPage retourné par Shopify pour cette passe.
 * @param  bool $wasAlreadyCompleted État actuel de DOLI2SHOP_HISTORICAL_IMPORT_COMPLETED avant cette passe.
 * @return string 'complete' | 'reset' | 'no_change'
 * @since  2.5.2
 */
function doli2shopDecideHistoricalImportCompletionAction(
    bool $batchHadError,
    int $importedThisPass,
    int $failedThisPass,
    int $maxImportsPerRun,
    bool $hasNextPage,
    bool $wasAlreadyCompleted
): string {
    if ($batchHadError) {
        return 'no_change';
    }

    if (doli2shopIsHistoricalImportPassComplete($importedThisPass, $maxImportsPerRun, $hasNextPage, $failedThisPass)) {
        return 'complete';
    }

    if ($wasAlreadyCompleted) {
        return 'reset';
    }

    return 'no_change';
}

/**
 * Retire d'une valeur de domaine tout ce qu'une saisie humaine peut y avoir ajouté : espaces,
 * majuscules, schéma `http(s)://` et `/` finale. Aucune validation de forme (voir
 * doli2shopNormalizeShopDomain()). Sert à comparer une valeur STOCKÉE (ligne `stores`,
 * constante) au domaine authentifié.
 *
 * @param  mixed  $raw Valeur brute
 * @return string      Valeur normalisée (peut être vide)
 * @since  2.6.3
 */
function doli2shopStripShopDomain($raw)
{
    $value = strtolower(trim((string) $raw));
    $value = preg_replace('#^https?://#', '', $value);
    $value = preg_replace('#/$#', '', (string) $value);
    return trim((string) $value);
}

/**
 * Normalise ET valide un domaine de boutique Shopify (story webhooks-domaine-inconnu-rejete,
 * 2.6.3) : minuscules, `trim`, retrait d'un éventuel `https?://` et d'une `/` finale, puis
 * validation de forme par doli2shopValidateShopDomainFormat() (seul validateur du module).
 * Fonction pure : aucun accès base.
 *
 * @param  mixed        $raw Valeur brute (en-tête HTTP non fiable ou valeur stockée)
 * @return string|false      Domaine normalisé, ou false si la forme est invalide
 * @since  2.6.3
 */
function doli2shopNormalizeShopDomain($raw)
{
    return doli2shopValidateShopDomainFormat(doli2shopStripShopDomain($raw));
}

/**
 * Échappe une valeur pour un `LIKE` (jokers `%`, `_` et barre oblique inverse), via `$db->escapeforlike()` quand le
 * driver le fournit (tous les pilotes du cœur 18/23/24), sinon repli équivalent.
 *
 * @param  object $db    Connexion base de données
 * @param  string $value Valeur à échapper
 * @return string
 * @since  2.6.3
 */
function doli2shopEscapeForLike($db, $value)
{
    if (is_object($db) && method_exists($db, 'escapeforlike')) {
        return $db->escapeforlike((string) $value);
    }
    // Même jeu de caractères que escapeforlike() du cœur : `\`, `_` et `%` (2.6.3 : la barre oblique inverse
    // manquait au repli). Le résultat doit encore passer par $db->escape() (SQL), jamais l'inverse.
    return addcslashes((string) $value, '\\_%');
}

/**
 * Valide le FORMAT d'un domaine Shopify (`X-Shopify-Shop-Domain`) avant qu'il n'entre dans
 * toute requête SQL (AC6a de la story webhooks-multicompany-sans-resolution-d-entite).
 *
 * Normalise en minuscules et vérifie le motif `xxx.myshopify.com` (hostname nu, jamais de
 * schéma ni de chemin — même forme que celle écrite par `admin/oauth_receive.php:164` dans
 * `DOLI2SHOP_STORE_HOSTNAME`, cf. Validate 05/09 : pas de piège de normalisation entre les
 * deux sources).
 *
 * @param  string $shopDomain Valeur brute de l'en-tête HTTP (non fiable, non signée)
 * @return string|false Domaine normalisé (minuscules) si le format est valide, false sinon
 * @since  2.5.3
 */
function doli2shopValidateShopDomainFormat($shopDomain)
{
    $normalized = strtolower(trim((string) $shopDomain));
    if (!preg_match('/^[a-z0-9][a-z0-9.-]*\.myshopify\.com$/', $normalized)) {
        return false;
    }
    return $normalized;
}

/**
 * Résout l'ENTITÉ Dolibarr qui porte la configuration d'une boutique Shopify donnée, à partir
 * de son `shop_domain` — sans filtrer par l'entité courante (c'est tout son objet).
 *
 * Story webhooks-multicompany-sans-resolution-d-entite (AC1/AC2/AC3/AC4/AC6). Contexte : sous
 * Multicompany, `webhooks/index.php` s'exécute toujours en entité 1 (`NOLOGIN` saute la
 * résolution d'entité du cœur, `main.inc.php:500`) — un webhook pour une boutique configurée
 * sur une autre entité ne trouve donc jamais son secret HMAC ni ses identifiants Shopify.
 *
 * Ordre de résolution (AC2) :
 * 1. `llx_doli2shop_stores` (`shop_domain` → `entity`, toutes les boutiques depuis la 2.3.0) ;
 * 2. repli `llx_const` (`DOLI2SHOP_STORE_HOSTNAME`) pour les installations mono-boutique
 *    antérieures à la 2.3.0, qui n'ont jamais de ligne dans `llx_doli2shop_stores`.
 *
 * Isolation multi-tenant : cette requête est DÉLIBÉRÉMENT la seule du module à ne pas filtrer
 * par `entity` — c'est son objet (retrouver l'entité elle-même). Elle ne casse pas
 * l'isolation : elle sélectionne UNIQUEMENT la colonne `entity` (AC6d), jamais les jetons
 * d'accès, jamais aucune autre donnée de configuration ou métier — elle indique quelle
 * configuration existe pour ce domaine, elle n'en expose aucun contenu.
 *
 * Ambiguïté (AC3) : si le même domaine est déclaré sur plusieurs entités, retour explicite
 * 'ambiguous' — jamais de choix implicite (écrire dans la mauvaise société est pire qu'un
 * refus, Shopify retentera le webhook).
 *
 * Coût (AC5/AC6c) : n'exécute AUCUNE requête si Multicompany n'est pas actif — une install
 * mono-entité n'a par construction qu'une seule entité candidate, la question ne se pose pas.
 *
 * @param  DoliDB $db         Connexion base de données
 * @param  string $shopDomain Valeur brute de l'en-tête X-Shopify-Shop-Domain (non validée)
 * @return array{status: string, entity: int|null, entities: int[], source: string|null}
 *              status = 'disabled' (Multicompany inactif, pas de résolution nécessaire)
 *                     | 'invalid_format' (en-tête ne respecte pas le motif attendu)
 *                     | 'unknown' (aucune correspondance dans stores ni const)
 *                     | 'error' (2.6.3 : requête SQL en échec — jamais lue comme 'unknown')
 *                     | 'resolved' (une seule entité trouvée — `entity` renseigné)
 *                     | 'ambiguous' (plusieurs entités trouvées — `entities` renseigné)
 * @since  2.5.3
 */
function doli2shopResolveEntityForShopDomain($db, $shopDomain)
{
    // AC6(c) : la résolution n'est active que sous Multicompany. Hors Multicompany, il n'existe
    // qu'une seule entité possible : aucune requête supplémentaire, aucun coût (AC5).
    if (!isModEnabled('multicompany')) {
        return array('status' => 'disabled', 'entity' => null, 'entities' => array(), 'source' => null);
    }

    // AC6(a) : l'en-tête attaquant-contrôlé est validé de FORME avant d'entrer dans une requête.
    // Story webhooks-domaine-inconnu-rejete : même normalisation que le point d'entrée et que
    // StoreService::classifyShopDomain() (minuscules, trim, retrait de schéma et de « / » finale).
    $normalizedDomain = doli2shopNormalizeShopDomain($shopDomain);
    if ($normalizedDomain === false) {
        return array('status' => 'invalid_format', 'entity' => null, 'entities' => array(), 'source' => null);
    }

    // Préfiltre SQL large (LIKE échappé) puis comparaison PHP normalisée : une ligne saisie
    // « https://example-store.myshopify.com/ » ou avec un espace reste reconnue.
    $likeValue = doli2shopEscapeForLike($db, $normalizedDomain);

    // 1. Source prioritaire : llx_doli2shop_stores (multi-boutiques depuis 2.3.0).
    // AC6(d) : jamais access_token/api_secret/etc. — uniquement entity et shop_domain.
    $sql = 'SELECT entity, shop_domain FROM ' . MAIN_DB_PREFIX . 'doli2shop_stores';
    $sql .= " WHERE LOWER(shop_domain) LIKE '%" . $db->escape($likeValue) . "%'";
    $sql .= ' AND entity >= 1';
    $sql .= ' ORDER BY entity ASC';

    $storeEntities = array();
    $resql = $db->query($sql);
    if (!$resql) {
        // Panne SQL : JAMAIS lue comme « inconnu » (le point d'entrée répond 503 retentable).
        dol_syslog('doli2shopResolveEntityForShopDomain - erreur requête llx_doli2shop_stores: ' . $db->lasterror(), LOG_ERR);
        return array('status' => 'error', 'entity' => null, 'entities' => array(), 'source' => 'stores');
    }
    while ($obj = $db->fetch_object($resql)) {
        if (doli2shopStripShopDomain(isset($obj->shop_domain) ? $obj->shop_domain : '') === $normalizedDomain) {
            $storeEntities[(int) $obj->entity] = (int) $obj->entity;
        }
    }
    $db->free($resql);
    $storeEntities = array_values($storeEntities);

    if (count($storeEntities) > 1) {
        return array('status' => 'ambiguous', 'entity' => null, 'entities' => $storeEntities, 'source' => 'stores');
    }
    if (count($storeEntities) === 1) {
        return array('status' => 'resolved', 'entity' => $storeEntities[0], 'entities' => $storeEntities, 'source' => 'stores');
    }

    // 2. Repli : llx_const DOLI2SHOP_STORE_HOSTNAME (installations mono-boutique < 2.3.0, jamais
    // migrées vers llx_doli2shop_stores).
    $sqlConst = 'SELECT entity, value FROM ' . MAIN_DB_PREFIX . 'const';
    $sqlConst .= " WHERE name = 'DOLI2SHOP_STORE_HOSTNAME'";
    $sqlConst .= " AND LOWER(value) LIKE '%" . $db->escape($likeValue) . "%'";
    $sqlConst .= ' AND entity >= 1';
    $sqlConst .= ' ORDER BY entity ASC';

    $constEntities = array();
    $resqlConst = $db->query($sqlConst);
    if (!$resqlConst) {
        dol_syslog('doli2shopResolveEntityForShopDomain - erreur requête llx_const: ' . $db->lasterror(), LOG_ERR);
        return array('status' => 'error', 'entity' => null, 'entities' => array(), 'source' => 'const');
    }
    while ($obj = $db->fetch_object($resqlConst)) {
        if (doli2shopStripShopDomain(isset($obj->value) ? $obj->value : '') === $normalizedDomain) {
            $constEntities[(int) $obj->entity] = (int) $obj->entity;
        }
    }
    $db->free($resqlConst);
    $constEntities = array_values($constEntities);

    if (count($constEntities) > 1) {
        return array('status' => 'ambiguous', 'entity' => null, 'entities' => $constEntities, 'source' => 'const');
    }
    if (count($constEntities) === 1) {
        return array('status' => 'resolved', 'entity' => $constEntities[0], 'entities' => $constEntities, 'source' => 'const');
    }

    // Aucune correspondance : depuis la 2.6.3 l'appelant REFUSE le webhook (401) — plus de
    // poursuite en entité courante.
    return array('status' => 'unknown', 'entity' => null, 'entities' => array(), 'source' => null);
}

/**
 * Recense, pour l'écran de diagnostic (à brancher séparément — hors périmètre de cette
 * fonction), tous les `shop_domain` déclarés sur PLUSIEURS entités (ambiguïté au sens de
 * doli2shopResolveEntityForShopDomain(), AC3).
 *
 * Un refus d'ambiguïté qui ne vit qu'en journal applicatif finit par faire supprimer
 * l'abonnement webhook par Shopify après échecs répétés, sans que personne le voie : cette
 * fonction donne à un écran d'administration de quoi afficher l'alerte de façon persistante.
 *
 * Balaie les deux sources (`llx_doli2shop_stores` ET le repli `llx_const`) indépendamment :
 * une ambiguïté dans `llx_doli2shop_stores` pour un domaine donné n'empêche pas d'en détecter
 * une autre, distincte, dans `llx_const` pour un domaine différent. Si `llx_doli2shop_stores`
 * porte déjà (au moins) une ligne pour un domaine, ce domaine prime dans le résultat (même
 * logique de priorité que la résolution elle-même) — la clé `llx_const` correspondante n'est
 * ajoutée que si aucune ligne `stores` n'existe pour ce domaine.
 *
 * @param  DoliDB $db Connexion base de données
 * @return array<string, int[]> Domaine (minuscules) => liste triée des entités concernées
 * @since  2.5.3
 */
function doli2shopFindAmbiguousShopDomains($db)
{
    if (!isModEnabled('multicompany')) {
        return array();
    }

    $ambiguous = array();

    $sqlStores = 'SELECT LOWER(shop_domain) AS shop_domain, GROUP_CONCAT(DISTINCT entity ORDER BY entity ASC) AS entities';
    $sqlStores .= ' FROM ' . MAIN_DB_PREFIX . 'doli2shop_stores';
    $sqlStores .= ' WHERE entity >= 1';
    $sqlStores .= ' GROUP BY LOWER(shop_domain)';
    $sqlStores .= ' HAVING COUNT(DISTINCT entity) > 1';

    $resqlStores = $db->query($sqlStores);
    if ($resqlStores) {
        while ($obj = $db->fetch_object($resqlStores)) {
            $ambiguous[$obj->shop_domain] = array_map('intval', explode(',', (string) $obj->entities));
        }
        $db->free($resqlStores);
    } else {
        dol_syslog('doli2shopFindAmbiguousShopDomains - erreur requête llx_doli2shop_stores: ' . $db->lasterror(), LOG_ERR);
    }

    $sqlConst = "SELECT LOWER(value) AS shop_domain, GROUP_CONCAT(DISTINCT entity ORDER BY entity ASC) AS entities";
    $sqlConst .= ' FROM ' . MAIN_DB_PREFIX . 'const';
    $sqlConst .= " WHERE name = 'DOLI2SHOP_STORE_HOSTNAME'";
    $sqlConst .= ' AND entity >= 1';
    $sqlConst .= ' GROUP BY LOWER(value)';
    $sqlConst .= ' HAVING COUNT(DISTINCT entity) > 1';

    $resqlConst = $db->query($sqlConst);
    if ($resqlConst) {
        while ($obj = $db->fetch_object($resqlConst)) {
            if (!isset($ambiguous[$obj->shop_domain])) {
                $ambiguous[$obj->shop_domain] = array_map('intval', explode(',', (string) $obj->entities));
            }
        }
        $db->free($resqlConst);
    } else {
        dol_syslog('doli2shopFindAmbiguousShopDomains - erreur requête llx_const: ' . $db->lasterror(), LOG_ERR);
    }

    return $ambiguous;
}

/**
 * Remet le flag « reconnexion requise » à zéro après une reconnexion OAuth complète RÉUSSIE
 * (`admin/oauth_receive.php`).
 *
 * Story `reconnect-flag-jamais-remis-a-zero-disconnect-oauth.md` (AC1) : ni
 * `disconnect_oauth.php` ni `oauth_receive.php` ne remettaient jamais `token_reconnect_required`
 * à 0 — un admin qui reconnectait une boutique après un signal « reconnexion requise » continuait
 * à le voir affiché jusqu'au premier refresh automatique réussi qui suivait, alors que la
 * reconnexion venait précisément de réparer la boutique.
 *
 * Régime BEST-EFFORT JOURNALISÉ (AC5, ajout Validate 2026-09-23), symétrique à
 * `DOLI2SHOP_OAUTH_CONNECTED_AT` : un échec isolé de CETTE remise à zéro ne doit JAMAIS faire
 * échouer/rollback une reconnexion OAuth par ailleurs réussie — d'où l'appel de cette fonction
 * APRÈS le commit de la transaction principale d'`oauth_receive.php`, jamais dans le même
 * `$errors`/rollback qui gouverne STORE_HOSTNAME/ACCESS_TOKEN/API_KEY/API_SECRET_KEY/
 * OAUTH_SCOPES (ceux-là restent stricts, inchangés). Chaque échec est journalisé `LOG_ERR`,
 * distinctement de ces échecs stricts.
 *
 * Invariant Epic 47 (inchangé) : la constante `DOLI2SHOP_TOKEN_RECONNECT_REQUIRED` n'est écrite
 * QUE pour la boutique par défaut (`$targetsDefaultStore`) ; une boutique secondaire ne voit sa
 * remise à zéro que sur sa ligne `stores`, jamais sur les constantes globales.
 *
 * Fonction extraite pour rester testable unitairement — `admin/oauth_receive.php` est un point
 * d'entrée top-level (session, `header()`, `exit`) non exécutable en test, même contrainte que
 * `doli2shopResolveOAuthDomainConflict()` ci-dessus. `StoreService::setReconnectRequired()` gère
 * sa propre sous-transaction (begin/commit imbriqués, comme le reste de StoreService) ;
 * `dolibarr_set_const()` la sienne : cette fonction n'a donc pas à ouvrir de transaction propre.
 *
 * @param  DoliDB       $db                  Handler base (requis par `dolibarr_set_const()`)
 * @param  StoreService $storeService        Service déjà instancié par `oauth_receive.php`
 * @param  object|null  $targetStore         Boutique réellement écrite par CETTE reconnexion
 *                                            (après résolution/reciblage éventuel), ou `null` si
 *                                            la ligne vient d'être CRÉÉE — son flag est alors déjà
 *                                            à 0 par défaut de schéma, rien à remettre à zéro.
 * @param  bool         $targetsDefaultStore Calculé par `oauth_receive.php` — pilote l'écriture
 *                                            de la constante (invariant Epic 47 ci-dessus).
 * @param  int          $entity              Entité Dolibarr courante
 * @return array{storeRowOk:bool,constantOk:bool} État des deux écritures best-effort — `true`
 *                    quand l'écriture correspondante n'était pas due (rien à faire) ou a réussi ;
 *                    `false` uniquement sur échec réel (déjà journalisé LOG_ERR à ce point).
 * @since  2.6.0
 */
function doli2shopResetReconnectRequiredAfterOAuth($db, $storeService, $targetStore, bool $targetsDefaultStore, int $entity): array
{
    $storeRowOk = true;
    $constantOk = true;

    // Review 3 couches 2026-09-23 (MEDIUM, finding 4) : AC5 promet qu'un échec isolé de cette
    // remise à zéro ne fait JAMAIS échouer une reconnexion OAuth par ailleurs commitée — avant ce
    // correctif, seul un retour négatif de setReconnectRequired()/dolibarr_set_const() était
    // couvert ; un \Throwable inattendu (panne du driver, TypeError d'une dépendance) se serait
    // propagé hors de cette fonction, appelée APRÈS le commit principal — donc en pleine réponse
    // HTTP de succès, cassant l'écran alors que la reconnexion elle-même a déjà réussi.
    if ($targetStore !== null) {
        try {
            $result = $storeService->setReconnectRequired((int) $targetStore->rowid, false);
            // Contrat StoreService::update() (relayé par setReconnectRequired()) : 1 = ligne
            // modifiée, 0 = no-op légitime (déjà à 0), -1/-2 = échec réel. Seul un résultat négatif
            // est un échec.
            if ($result < 0) {
                $storeRowOk = false;
                dol_syslog(
                    'doli2shopResetReconnectRequiredAfterOAuth - échec remise à zéro token_reconnect_required'
                    . ' (ligne stores) pour la boutique #' . (int) $targetStore->rowid
                    . ' — non bloquant (AC5, best-effort, reconnexion OAuth déjà commitée)',
                    LOG_ERR
                );
            }
        } catch (\Throwable $e) {
            $storeRowOk = false;
            dol_syslog(
                'doli2shopResetReconnectRequiredAfterOAuth - exception lors de la remise à zéro'
                . ' token_reconnect_required (ligne stores) pour la boutique #' . (int) $targetStore->rowid
                . ' — non bloquant (AC5/finding 4, best-effort, reconnexion OAuth déjà commitée) : '
                . $e->getMessage(),
                LOG_ERR
            );
        }
    }

    if ($targetsDefaultStore) {
        try {
            dol_include_once('/core/lib/admin.lib.php');
            $writeResult = dolibarr_set_const($db, 'DOLI2SHOP_TOKEN_RECONNECT_REQUIRED', '0', 'yesno', 0, '', $entity);
            if ($writeResult <= 0) {
                $constantOk = false;
                dol_syslog(
                    'doli2shopResetReconnectRequiredAfterOAuth - échec remise à zéro'
                    . ' DOLI2SHOP_TOKEN_RECONNECT_REQUIRED — non bloquant (AC5, best-effort, reconnexion'
                    . ' OAuth déjà commitée)',
                    LOG_ERR
                );
            }
        } catch (\Throwable $e) {
            $constantOk = false;
            dol_syslog(
                'doli2shopResetReconnectRequiredAfterOAuth - exception lors de la remise à zéro'
                . ' DOLI2SHOP_TOKEN_RECONNECT_REQUIRED — non bloquant (AC5/finding 4, best-effort,'
                . ' reconnexion OAuth déjà commitée) : ' . $e->getMessage(),
                LOG_ERR
            );
        }
    }

    return array('storeRowOk' => $storeRowOk, 'constantOk' => $constantOk);
}

/**
 * Remet le flag « reconnexion requise » à zéro à la DÉCONNEXION OAuth explicite
 * (`admin/disconnect_oauth.php`).
 *
 * Story `reconnect-flag-jamais-remis-a-zero-disconnect-oauth.md` (AC2 — DÉCISION DU MAINTENEUR,
 * review 3 couches 2026-09-23) : le choix initial de la story (Task 1/AC2 — ne jamais toucher le
 * flag au disconnect, cf. Dev Agent Record) est remplacé par une décision explicite du
 * mainteneur : le flag est désormais remis à 0 aussi à la déconnexion, sur la boutique
 * EXPLICITEMENT ciblée par CETTE déconnexion (`admin/disconnect_oauth.php` résout toujours une
 * boutique nommée, jamais un contexte implicite — cf. `doli2shopResolveOAuthDisconnectStore()`).
 *
 * Même régime BEST-EFFORT JOURNALISÉ que `doli2shopResetReconnectRequiredAfterOAuth()` (AC5) : un
 * échec isolé ne doit jamais faire échouer/rollback un disconnect par ailleurs réussi — appelée
 * APRÈS le commit de la transaction principale de `disconnect_oauth.php`, jamais dans le même
 * `$error`/rollback qui gouverne la suppression des constantes et la purge des commandes.
 *
 * Invariant Epic 47 (inchangé) : la constante `DOLI2SHOP_TOKEN_RECONNECT_REQUIRED` n'est effacée
 * QUE pour la boutique par défaut (`$targetIsDefault`) ; une boutique secondaire ne voit sa remise
 * à zéro que sur sa ligne `stores`, jamais sur les constantes globales.
 *
 * Fonction séparée de `doli2shopResetReconnectRequiredAfterOAuth()` (plutôt qu'un simple alias) :
 * un disconnect n'est PAS une reconnexion, et les messages `LOG_ERR` de l'autre fonction
 * annoncent explicitement « reconnexion OAuth déjà commitée » — les réutiliser tels quels pour un
 * disconnect produirait un diagnostic trompeur en cas d'échec.
 *
 * @param  DoliDB       $db            Handler base (requis par `dolibarr_set_const()`)
 * @param  StoreService $storeService  Service déjà instancié par `disconnect_oauth.php`
 * @param  object|null  $targetStore   Boutique EXPLICITEMENT résolue par CE disconnect
 *                                      (`doli2shopResolveOAuthDisconnectStore()` ne renvoie jamais
 *                                      null à ce point de l'appel — `disconnect_oauth.php` refuse
 *                                      l'action avant si c'est le cas — mais la signature reste
 *                                      tolérante par symétrie avec l'autre fonction).
 * @param  bool         $targetIsDefault Boutique ciblée = boutique par défaut ? Pilote l'effacement
 *                                      de la constante (invariant Epic 47 ci-dessus).
 * @param  int          $entity        Entité Dolibarr courante
 * @return array{storeRowOk:bool,constantOk:bool} État des deux écritures best-effort — mêmes
 *                    conventions que `doli2shopResetReconnectRequiredAfterOAuth()`.
 * @since  2.6.0
 */
function doli2shopResetReconnectRequiredAfterDisconnect($db, $storeService, $targetStore, bool $targetIsDefault, int $entity): array
{
    $storeRowOk = true;
    $constantOk = true;

    if ($targetStore !== null) {
        try {
            $result = $storeService->setReconnectRequired((int) $targetStore->rowid, false);
            if ($result < 0) {
                $storeRowOk = false;
                dol_syslog(
                    'doli2shopResetReconnectRequiredAfterDisconnect - échec remise à zéro'
                    . ' token_reconnect_required (ligne stores) pour la boutique #'
                    . (int) $targetStore->rowid . ' — non bloquant (best-effort, déconnexion OAuth'
                    . ' déjà commitée)',
                    LOG_ERR
                );
            }
        } catch (\Throwable $e) {
            $storeRowOk = false;
            dol_syslog(
                'doli2shopResetReconnectRequiredAfterDisconnect - exception lors de la remise à'
                . ' zéro token_reconnect_required (ligne stores) pour la boutique #'
                . (int) $targetStore->rowid . ' — non bloquant (finding 4, best-effort, déconnexion'
                . ' OAuth déjà commitée) : ' . $e->getMessage(),
                LOG_ERR
            );
        }
    }

    if ($targetIsDefault) {
        try {
            dol_include_once('/core/lib/admin.lib.php');
            $writeResult = dolibarr_set_const($db, 'DOLI2SHOP_TOKEN_RECONNECT_REQUIRED', '0', 'yesno', 0, '', $entity);
            if ($writeResult <= 0) {
                $constantOk = false;
                dol_syslog(
                    'doli2shopResetReconnectRequiredAfterDisconnect - échec remise à zéro'
                    . ' DOLI2SHOP_TOKEN_RECONNECT_REQUIRED — non bloquant (best-effort, déconnexion'
                    . ' OAuth déjà commitée)',
                    LOG_ERR
                );
            }
        } catch (\Throwable $e) {
            $constantOk = false;
            dol_syslog(
                'doli2shopResetReconnectRequiredAfterDisconnect - exception lors de la remise à'
                . ' zéro DOLI2SHOP_TOKEN_RECONNECT_REQUIRED — non bloquant (finding 4, best-effort,'
                . ' déconnexion OAuth déjà commitée) : ' . $e->getMessage(),
                LOG_ERR
            );
        }
    }

    return array('storeRowOk' => $storeRowOk, 'constantOk' => $constantOk);
}

// ══════════════════════════════════════════════════════════════════════════════════════════════
// Story fix-export-diagnostic-secrets (CRITICAL) — masquage des exports de diagnostic support
// ══════════════════════════════════════════════════════════════════════════════════════════════
//
// health.php et diagnostic.php exportent toute la configuration du module (fieldsMapping de
// ConfigurationMigrator) dans le JSON « Exporter diagnostic », précisément le fichier qu'on demande
// aux clients d'envoyer au support. Une liste FIGÉE de 4 clés masquait `shopify_access_token`,
// `shopify_api_key`, `shopify_api_secret_key` et `dolibarr_api_key` (cette dernière morte, retirée
// de fieldsMapping) — mais PAS `shopify_refresh_token`, qui sortait EN CLAIR.
//
// Correctif sur la CLASSE du défaut, pas sur l'endroit : masquage par MOTIF de nom de clé (et par
// motif de valeur pour les jetons connus), récursif, appliqué à TOUT le rapport juste avant export
// — pas seulement à `configuration`. Un futur champ sensible ajouté à fieldsMapping (ou à tout
// autre tableau exporté) est ainsi couvert d'office, sans qu'aucune liste ne doive être tenue à
// jour.

/**
 * Motifs de nom de clé considérés sensibles, insensibles à la casse. Volontairement larges et par
 * MOTIF plutôt que par liste de clés figées.
 *
 * @return string[]
 * @since  2.6.0
 */
function doli2shopSensitiveKeyPatterns(): array
{
    return array(
        'token', 'secret', 'password', 'passwd', 'pwd', 'api_key', 'apikey', 'private',
        'credential', 'signature', 'hmac', 'cookie', 'session', 'authorization', 'bearer',
    );
}

/**
 * Préfixes/motifs de VALEUR ressemblant à un jeton connu — détecte une valeur sensible même
 * portée par une clé au nom anodin (ex. rejouée dans un message d'erreur).
 *
 * @return string[]
 * @since  2.6.0
 */
function doli2shopKnownTokenValuePatterns(): array
{
    return array(
        'shpat_', 'shpca_', 'shpss_', 'shppa_', 'ghp_', 'github_pat_', 'sk_', '-----BEGIN',
    );
}

/**
 * Un nom de clé (nom de champ `fieldsMapping`, nom de constante, ou toute autre clé de tableau)
 * est-il sensible au sens de `doli2shopSensitiveKeyPatterns()` ?
 *
 * @param  string $key Nom de clé à tester
 * @return bool
 * @since  2.6.0
 */
function doli2shopKeyNameLooksSensitive(string $key): bool
{
    $keyLower = strtolower($key);
    foreach (doli2shopSensitiveKeyPatterns() as $pattern) {
        if (strpos($keyLower, $pattern) !== false) {
            return true;
        }
    }
    return false;
}

/**
 * Review 3 couches (HIGH) : `shopify_token_expires_at` matchait le motif « token » de
 * `doli2shopSensitiveKeyPatterns()` par accident — ce n'est pas un secret, c'est une date dont le
 * support a besoin pour le badge « reconnexion requise » (health.php:541, diagnostic.php:644).
 *
 * Un nom de clé qui décrit une DATE ou un ÉTAT (jamais un secret par nature) : suffixes
 * `_expires_at`/`_expiry`/`_ttl`/`_date`/`_at`, ou drapeau booléen (`is_…`, `has_…`,
 * `…_enabled`, `…_completed`, `…_active` — cf. les champs `type => 'yesno'` de
 * `ConfigurationMigrator::$fieldsMapping`).
 *
 * ⚠️ Ne PAS utiliser seule, et ne JAMAIS l'interpréter comme « exempter dès que la valeur ne
 * ressemble à rien de sensible » (re-review 3 couches, HIGH — c'est exactement ce qu'une première
 * version de ce correctif faisait, et un jeton hexadécimal BRUT placé dans un tel champ en sortait
 * en clair, faute de motif de valeur SPÉCIFIQUE à lui trouver un air suspect). La règle exacte est
 * en LISTE POSITIVE, portée par `doli2shopValueLooksLikeDateOrState()` juste en dessous : une clé
 * qui matche ce motif ET `doli2shopSensitiveKeyPatterns()` n'est exemptée du masquage QUE si sa
 * VALEUR a VRAIMENT l'allure d'une date/d'un état — toute autre valeur (y compris un jeton brut
 * sans le moindre motif reconnu) est masquée par défaut.
 *
 * @param  string $key Nom de clé à tester
 * @return bool
 * @since  2.6.0
 */
function doli2shopKeyNameLooksLikeDateOrStateField(string $key): bool
{
    $keyLower = strtolower($key);

    $suffixes = array('_expires_at', '_expiry', '_ttl', '_date', '_at', '_enabled', '_completed', '_active');
    foreach ($suffixes as $suffix) {
        if (substr($keyLower, -strlen($suffix)) === $suffix) {
            return true;
        }
    }

    $prefixes = array('is_', 'has_');
    foreach ($prefixes as $prefix) {
        if (strncmp($keyLower, $prefix, strlen($prefix)) === 0) {
            return true;
        }
    }

    return false;
}

/**
 * Re-review 3 couches (HIGH) : liste POSITIVE de ce qu'une date ou un état peut valoir — remplace
 * l'ancienne logique « exemptée si la valeur ne ressemble à rien de CONNU comme sensible », qui
 * laissait passer en clair tout ce qui n'était pas explicitement un jeton préfixé ou (sous une clé
 * anodine) un hexadécimal brut. Un jeton hexadécimal brut placé dans `shopify_token_expires_at`
 * (`['shopify_token_expires_at' => '<32 hex>']`) n'a ni préfixe connu ni clé anodine : il passait
 * intégralement en clair. Désormais, `doli2shopRedactSensitiveValue()` n'exempte QUE les valeurs
 * reconnues ici — toute autre valeur, quelle qu'elle soit, est masquée par défaut.
 *
 * Formes reconnues : vide, horodatage numérique (borné à 11 chiffres — story
 * export-diagnostic-detection-hex-elargie, constat 3 LOW : tous les usages réels identifiés dans
 * ce dépôt, `historical_import_completed_date`/`shopify_token_expires_at`, sont des timestamps
 * Unix en SECONDES, jamais en millisecondes/nanosecondes — 11 chiffres couvre un timestamp Unix
 * jusqu'à l'an 5138. L'ancien seuil de 20 chiffres ne servait qu'à exempter à tort un éventuel
 * secret purement numérique placé sous une clé qui matche à la fois un motif sensible ET un
 * suffixe de date/état — corrigé en resserrant la fenêtre, bien en dessous du seuil de 32+
 * caractères d'un jeton hexadécimal — `doli2shopValueContainsBareHexToken()`), date ISO avec ou
 * sans heure (y compris le sentinel legacy `0000-00-00…`), booléen littéral.
 *
 * @param  string $value Valeur à tester
 * @return bool
 * @since  2.6.0
 */
function doli2shopValueLooksLikeDateOrState(string $value): bool
{
    $trimmed = trim($value);

    if ($trimmed === '') {
        return true;
    }

    if (preg_match('/^\d{1,11}$/', $trimmed) === 1) {
        return true;
    }

    if (preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}:\d{2})?$/', $trimmed) === 1) {
        return true;
    }

    if (preg_match('/^(true|false)$/i', $trimmed) === 1) {
        return true;
    }

    return false;
}

/**
 * La valeur ressemble-t-elle à un jeton connu (préfixe Shopify/GitHub/générique, ou bloc PEM) ?
 *
 * @param  string $value Valeur à tester
 * @return bool
 * @since  2.6.0
 */
function doli2shopValueLooksLikeKnownToken(string $value): bool
{
    if ($value === '') {
        return false;
    }
    foreach (doli2shopKnownTokenValuePatterns() as $pattern) {
        if (stripos($value, $pattern) !== false) {
            return true;
        }
    }
    return false;
}

/**
 * Review 3 couches (LOW, puis re-review HIGH) : un jeton Shopify brut, SANS préfixe connu (32
 * caractères hexadécimaux ou plus), échappait au filet de `doli2shopValueLooksLikeKnownToken()`.
 *
 * Story export-diagnostic-detection-hex-elargie (MEDIUM) : la première version restreignait cette
 * détection aux clés au nom ANODIN (`value`, `message`, `note`, `details`). Un futur champ au nom
 * hors de cette liste (`context`, `debug`, `raw_response`, `payload`, `reason`…) laissait alors
 * passer un jeton hexadécimal brut en clair — la distinction n'était pas la bonne : c'est le
 * FORMAT porté par la valeur qui doit décider, pas le nom de la clé qui la porte. La détection
 * s'applique désormais à TOUTE clé, sauf celles listées en EXEMPTION explicite
 * (`doli2shopKeyNameIsExemptFromBareHexDetection()`) pour les identifiants hexadécimaux LÉGITIMES
 * que le support doit continuer à voir en clair — ex. les MD5 de fichiers de
 * `doli2shopVerifyPackageIntegrity()` (clé `md5`) et les empreintes de build tronquées à 8
 * caractères (`substr(md5_file(...), 0, 8)`, admin/health.php, en dessous du seuil de 32 de toute
 * façon).
 *
 * ⚠️ Re-review 3 couches (HIGH) : la première version était ANCRÉE sur la valeur ENTIÈRE
 * (`^[0-9a-fA-F]{32,}$`), alors que le cas visé est justement un jeton pris dans un message
 * d'erreur plus large (« Erreur API: jeton <32 hex> invalide »). Recherche en SOUS-CHAÎNE.
 *
 * Story export-diagnostic-detection-hex-elargie (constat 2) : la frontière `\b…\b` ne détectait
 * pas un jeton collé par underscore (`token_<hex>`, `id_<hex>_suffix`), puisque `_` est un
 * caractère de mot en PCRE — donc pas de frontière entre `_` et le premier/dernier caractère
 * hexadécimal. Remplacée par des assertions de voisinage explicites (lookaround négatif sur
 * `[0-9a-fA-F]` des deux côtés), qui détectent aussi ce cas. Seule la sous-chaîne détectée est
 * masquée par `doli2shopMaskBareHexTokenSubstrings()`, le reste du message reste lisible — même
 * logique que `doli2shopMaskLicenseSerialSubstrings()` pour un numéro de série.
 *
 * @param  string $value Valeur à tester
 * @return bool
 * @since  2.6.0
 */
function doli2shopValueContainsBareHexToken(string $value): bool
{
    return $value !== '' && preg_match('/(?<![0-9a-fA-F])[0-9a-fA-F]{32,}(?![0-9a-fA-F])/', $value) === 1;
}

/**
 * Masque UNIQUEMENT la ou les sous-chaînes ressemblant à un jeton hexadécimal brut détectées par
 * `doli2shopValueContainsBareHexToken()`, en conservant intact le reste du message — même logique
 * que `doli2shopMaskLicenseSerialSubstrings()` pour un numéro de série.
 *
 * Le motif doit rester STRICTEMENT identique à celui de `doli2shopValueContainsBareHexToken()`
 * (voir constat 2, story export-diagnostic-detection-hex-elargie) : les deux basculent ensemble.
 *
 * @param  string $value Valeur (message libre ou non) à assainir
 * @return string Valeur avec chaque jeton brut détecté masqué ; inchangée si aucun trouvé
 * @since  2.6.0
 */
function doli2shopMaskBareHexTokenSubstrings(string $value): string
{
    $masked = preg_replace_callback(
        '/(?<![0-9a-fA-F])[0-9a-fA-F]{32,}(?![0-9a-fA-F])/',
        static function (array $matches): string {
            return doli2shopMaskSensitiveScalar($matches[0]);
        },
        $value
    );

    // Repli défensif identique à doli2shopMaskLicenseSerialSubstrings() : ne jamais renvoyer la
    // valeur d'origine sur une erreur PCRE improbable.
    return $masked === null ? doli2shopMaskSensitiveScalar($value) : $masked;
}

/**
 * Story export-diagnostic-detection-hex-elargie (constat 1) : liste d'EXEMPTION positive, portée
 * par le NOM de clé, pour les identifiants hexadécimaux légitimes que le support doit continuer à
 * voir en clair — remplace l'ancienne liste POSITIVE d'application (`value`/`message`/`note`/
 * `details`), qui laissait passer en clair tout jeton brut porté par une clé absente de cette
 * liste.
 *
 * Re-review 3 couches (M2) : la correspondance était en SOUS-CHAÎNE (`strpos()`), ce qui exemptait
 * à tort une clé qui contient seulement l'un des motifs sans en porter le SENS — ex.
 * `checksum_note` (un commentaire libre, pas une empreinte) échappait au masquage uniquement parce
 * que la sous-chaîne `checksum` y apparaît. Remplacée par une correspondance EXACTE (`md5` ===
 * `md5`) OU un SUFFIXE explicite (`_md5`, `_sha1`, `_sha256`, `_checksum`, `_build_id` — ex.
 * `file_checksum`, `legacy_md5`), insensible à la casse. `checksum_note`/`file_checksum_value`
 * (le motif en PRÉFIXE ou au milieu, jamais en suffixe) ne sont plus exemptés.
 *
 * ⚠️ Re-review 3 couches (M2, second point) : cette exemption ne doit JAMAIS s'appliquer à une clé
 * dont l'ORIGINE est une donnée externe non maîtrisée (le champ `payload` d'un webhook Shopify,
 * `admin/webhooks.php`/`admin/webhook_events.php`) — un tiers qui contrôle le NOM des clés de son
 * JSON pourrait sinon nommer délibérément un champ `checksum` ou `md5` pour y glisser un secret et
 * le faire ressortir en clair. Ce n'est PAS cette fonction qui porte cette garantie : c'est
 * `doli2shopRedactSensitiveValue()`/`doli2shopRedactSensitiveConfig()`, qui désactivent tout appel
 * à cette fonction (paramètre `$exemptionsAllowed`) dès qu'elles descendent dans la valeur portée
 * par une clé nommée exactement `payload` — voir leur documentation.
 *
 * Pourquoi cette liste et pas une détection par entropie : les seuls cas réels rencontrés dans ce
 * dépôt sont des empreintes de FORMAT connu et de LONGUEUR fixe (MD5 = 32 hex, SHA1 = 40 hex,
 * SHA256 = 64 hex) — toutes ≥ 32, donc toutes seraient interceptées par le motif universel sans
 * cette exemption.
 *
 * ⚠️ Re-review 3 couches (L2) : un GID Shopify (`gid://shopify/Product/1234567890`) n'entre pas en
 * jeu, mais PAS parce qu'il ne contiendrait « jamais de a-f » — les chiffres 0-9 sont eux-mêmes des
 * caractères hexadécimaux valides au sens du motif (`[0-9a-fA-F]`), un identifiant purement
 * numérique de 32+ chiffres serait donc intercepté comme n'importe quelle autre valeur. Ce qui
 * l'exempte réellement, c'est sa LONGUEUR : un identifiant Shopify est un entier 64 bits, donc au
 * plus ~19-20 chiffres — largement sous le seuil de 32. Vérifié, pas de cas réel dans les exports
 * actuels.
 *
 * **À ajouter à cette liste si un futur champ hexadécimal légitime apparaît** (ex. un SHA de
 * commit sous une clé `commit`/`git_sha`) — ne pas oublier de la compléter à ce moment-là plutôt
 * que d'élargir le motif de détection lui-même.
 *
 * @see doli2shopValueContainsBareHexToken()
 *
 * @param  string $key Nom de clé à tester
 * @return bool
 * @since  2.6.0
 */
function doli2shopKeyNameIsExemptFromBareHexDetection(string $key): bool
{
    $keyLower = strtolower($key);
    $exemptKeyNames = array('md5', 'sha1', 'sha256', 'checksum', 'build_id');

    if (in_array($keyLower, $exemptKeyNames, true)) {
        return true;
    }

    foreach ($exemptKeyNames as $exemptKeyName) {
        $suffix = '_' . $exemptKeyName;
        if (substr($keyLower, -strlen($suffix)) === $suffix) {
            return true;
        }
    }

    return false;
}

/**
 * La valeur a-t-elle le format d'un numéro de série de licence (`SI-YYYY-XXXX-XXXX`) ? Même
 * convention que le masquage déjà utilisé côté site (`maskSerialNumber()`, website/api/billing.php) :
 * un numéro de série n'est pas un secret d'authentification, mais reste une donnée à ne pas exposer
 * intégralement dans un fichier destiné au support.
 *
 * @param  string $value Valeur à tester
 * @return bool
 * @since  2.6.0
 */
function doli2shopValueLooksLikeLicenseSerial(string $value): bool
{
    return $value !== '' && preg_match('/^SI-\d{4}-[A-Za-z0-9]{4}-[A-Za-z0-9]{4}$/', trim($value)) === 1;
}

/**
 * Masque partiellement un numéro de série de licence : seul le second groupe est occulté
 * (`SI-2026-****-XXXX`), le préfixe et le dernier groupe restent identifiables par le support.
 * Si la valeur ne correspond finalement pas au format attendu (défense en profondeur), repli sur le
 * masquage intégral.
 *
 * @param  string $serialNumber Numéro de série à masquer
 * @return string
 * @since  2.6.0
 */
function doli2shopMaskLicenseSerialNumber(string $serialNumber): string
{
    if (preg_match('/^(SI-\d{4}-)[A-Za-z0-9]{4}(-[A-Za-z0-9]{4})$/', trim($serialNumber), $matches) === 1) {
        return $matches[1] . '****' . $matches[2];
    }
    return doli2shopMaskSensitiveScalar($serialNumber);
}

/**
 * Review 3 couches (LOW) : `doli2shopValueLooksLikeLicenseSerial()` n'exigeait qu'un numéro de
 * série seul dans toute la valeur — un message qui l'INTERPOLE (ex. « Erreur pour la licence
 * SI-YYYY-XXXX-XXXX : déjà liée à une autre boutique ») en laissait sortir la totalité en clair.
 *
 * Masque chaque occurrence du motif en SOUS-CHAÎNE, avec la même convention partielle
 * (`SI-2026-****-1234`), en conservant intact le reste du message.
 *
 * @param  string $value Valeur (message libre ou non) à assainir
 * @return string Valeur avec chaque numéro de série repéré masqué ; inchangée si aucun trouvé
 * @since  2.6.0
 */
function doli2shopMaskLicenseSerialSubstrings(string $value): string
{
    $masked = preg_replace_callback(
        '/SI-\d{4}-[A-Za-z0-9]{4}-[A-Za-z0-9]{4}/',
        static function (array $matches): string {
            return doli2shopMaskLicenseSerialNumber($matches[0]);
        },
        $value
    );

    // preg_replace_callback() ne renvoie null qu'en cas d'erreur PCRE (motif simple, sans
    // backtracking pathologique — non attendu ici). Repli défensif : ne jamais renvoyer la valeur
    // d'origine dans ce cas, au cas où elle contenait justement un numéro à masquer.
    return $masked === null ? doli2shopMaskSensitiveScalar($value) : $masked;
}

/**
 * Masquage intégral d'une valeur scalaire sensible : jamais un seul caractère d'origine ne survit.
 * `'***' . longueur` si non vide (ex. `***42`), `'vide'` sinon — jamais la chaîne vide telle quelle,
 * pour ne jamais laisser deviner si le masquage a eu lieu ou si le champ est simplement absent.
 *
 * @param  string $value Valeur à masquer
 * @return string
 * @since  2.6.0
 */
function doli2shopMaskSensitiveScalar(string $value): string
{
    return $value === '' ? 'vide' : ('***' . strlen($value));
}

/**
 * Review 3 couches (MEDIUM) : une référence circulaire (tableau auto-référencé par référence, ou
 * objet dont une propriété pointe vers lui-même, directement ou via un cycle plus long) faisait
 * planter la fonction par dépassement de pile — récursion non bornée.
 *
 * Profondeur maximale de récursion. Volontairement large (aucune structure de configuration ou de
 * rapport de diagnostic légitime ne s'imbrique sur plus de quelques niveaux) mais bornée : au-delà,
 * on arrête plutôt que de faire confiance à l'appelant.
 *
 * @return int
 * @since  2.6.0
 */
function doli2shopRedactSensitiveMaxDepth(): int
{
    return 32;
}

/**
 * Valeur de repli quand la profondeur maximale (`doli2shopRedactSensitiveMaxDepth()`) est atteinte
 * avant d'avoir pu assainir un scalaire — jamais un fragment de la structure d'origine.
 *
 * @return string
 * @since  2.6.0
 */
function doli2shopRedactDepthExceededPlaceholder(): string
{
    return '(structure trop profonde — valeur non exportée)';
}

/**
 * Valeur de repli quand un objet déjà présent dans la pile d'appel courante (`SplObjectStorage`) est
 * rencontré à nouveau — référence circulaire détectée avant même d'atteindre la profondeur maximale.
 *
 * @return string
 * @since  2.6.0
 */
function doli2shopRedactCircularReferencePlaceholder(): string
{
    return '(référence circulaire détectée — valeur non exportée)';
}

/**
 * Cellule élémentaire de `doli2shopRedactSensitiveConfig()`, appliquée à une paire clé/valeur.
 * Récursive sur les tableaux et objets imbriqués — fonction séparée pour rester appelable
 * directement sur une valeur isolée (ex. le numéro de série d'un `addCheck()` de health.php/
 * diagnostic.php) sans reconstruire tout un tableau autour.
 *
 * Garde de récursion (Story fix-export-diagnostic-secrets, MEDIUM) : `$depth` est incrémenté à
 * chaque entrée dans un tableau ou un objet et borné par `doli2shopRedactSensitiveMaxDepth()` — pour
 * un tableau auto-référencé PAR RÉFÉRENCE, la profondeur suffit à arrêter la récursion (le même
 * tableau redevient simplement un niveau de plus, jusqu'à la borne). Pour un OBJET, `$seenObjects`
 * détecte le cycle dès qu'il revient sur lui-même dans la pile d'appel COURANTE (attach/detach
 * autour de la récursion : un même objet référencé deux fois dans des branches DIFFÉRENTES,
 * jamais un cycle réel, n'est pas signalé à tort).
 *
 * Re-review 3 couches (M2) : `$exemptionsAllowed` porte la garantie que la liste d'exemption
 * (`doli2shopKeyNameIsExemptFromBareHexDetection()`) ne s'applique JAMAIS à une valeur issue d'une
 * donnée EXTERNE non maîtrisée. Dès que la clé COURANTE vaut exactement `payload` (insensible à la
 * casse — le champ qui porte le JSON webhook Shopify brut dans `admin/webhooks.php`/
 * `admin/webhook_events.php`), l'exemption est désactivée pour TOUTE la valeur qui en dépend,
 * récursivement, quel que soit le nom des clés rencontrées plus bas dans cette branche (un tiers
 * qui contrôle le nom de ses propres clés JSON ne doit jamais pouvoir se nommer `checksum`/`md5`
 * pour faire ressortir un secret en clair). Une fois désactivée dans une branche, elle ne se
 * réactive jamais en redescendant — c'est une propriété de la BRANCHE, pas d'un niveau isolé.
 *
 * @param  string               $key         Nom de la clé porteuse (chaîne vide si aucun nom
 *                                            pertinent, ex. valeur isolée)
 * @param  mixed                $value       Valeur à assainir
 * @param  int                  $depth       Profondeur de récursion courante (usage interne)
 * @param  \SplObjectStorage|null $seenObjects Objets déjà visités dans la branche courante (usage
 *                                            interne — instancié automatiquement si omis)
 * @param  bool                 $exemptionsAllowed Si false, `doli2shopKeyNameIsExemptFromBareHexDetection()`
 *                                            n'est jamais consultée dans cette branche (donnée
 *                                            externe non maîtrisée) — voir ci-dessus.
 * @return mixed Valeur assainie — array/objet préservés (récursion), scalaire éventuellement masqué
 * @since  2.6.0
 */
function doli2shopRedactSensitiveValue(string $key, $value, int $depth = 0, ?\SplObjectStorage $seenObjects = null, bool $exemptionsAllowed = true)
{
    if ($seenObjects === null) {
        $seenObjects = new \SplObjectStorage();
    }

    // M2 : une fois entré dans la valeur portée par une clé 'payload' (donnée externe non
    // maîtrisée), l'exemption reste désactivée pour toute la branche — jamais réactivée en
    // redescendant, même si une sous-clé s'appelle elle aussi 'payload'.
    $childExemptionsAllowed = $exemptionsAllowed && strtolower($key) !== 'payload';

    if (is_array($value)) {
        if ($depth >= doli2shopRedactSensitiveMaxDepth()) {
            return doli2shopRedactDepthExceededPlaceholder();
        }
        return doli2shopRedactSensitiveConfig($value, $depth + 1, $seenObjects, $childExemptionsAllowed);
    }

    if (is_object($value)) {
        if ($depth >= doli2shopRedactSensitiveMaxDepth()) {
            return doli2shopRedactDepthExceededPlaceholder();
        }
        if ($seenObjects->contains($value)) {
            return doli2shopRedactCircularReferencePlaceholder();
        }
        // Re-review 3 couches (MEDIUM) : attach()/detach() dans un try/finally — si la récursion sur
        // une propriété lève une exception, $seenObjects gardait cet objet marqué "vu" pour de bon,
        // faussant la détection de cycle pour tout appel ultérieur qui recevrait le même objet dans
        // une branche pourtant différente et légitime.
        $seenObjects->attach($value);
        try {
            $redacted = clone $value;
            foreach (get_object_vars($value) as $propName => $propValue) {
                $redacted->$propName = doli2shopRedactSensitiveValue((string) $propName, $propValue, $depth + 1, $seenObjects, $childExemptionsAllowed);
            }
        } finally {
            $seenObjects->detach($value);
        }
        return $redacted;
    }

    if (!is_string($value)) {
        return $value;
    }

    if (doli2shopValueLooksLikeLicenseSerial($value)) {
        return doli2shopMaskLicenseSerialNumber($value);
    }

    // Review 3 couches (LOW), puis re-review (HIGH), puis story export-diagnostic-detection-hex-
    // elargie (constat 1, MEDIUM) : un jeton Shopify brut (32+ caractères hexadécimaux, sans
    // préfixe connu) est traité comme un motif de VALEUR — appliqué désormais à TOUTE clé, SAUF la
    // liste d'EXEMPTION explicite (doli2shopKeyNameIsExemptFromBareHexDetection()) des
    // identifiants hexadécimaux légitimes (md5/sha1/sha256/checksum/build_id), et SAUF si
    // $exemptionsAllowed est false (donnée externe non maîtrisée, M2). Détection en SOUS-CHAÎNE
    // (doli2shopValueContainsBareHexToken()), jamais ancrée sur la valeur entière.
    $valueLooksLikeFullSecret = doli2shopValueLooksLikeKnownToken($value);
    $hasBareHexSubstring = (!$exemptionsAllowed || !doli2shopKeyNameIsExemptFromBareHexDetection($key))
        && doli2shopValueContainsBareHexToken($value);

    if (doli2shopKeyNameLooksSensitive($key)) {
        // Re-review 3 couches (HIGH) : une clé dont le nom matche un motif sensible PAR ACCIDENT
        // parce qu'elle décrit en réalité une date ou un état (ex. shopify_token_expires_at, qui
        // contient "token") n'est exemptée du masquage intégral QUE si sa VALEUR a VRAIMENT l'allure
        // d'une date/d'un état (liste POSITIVE, doli2shopValueLooksLikeDateOrState()) — jamais sur la
        // seule absence d'un motif connu. Un jeton hexadécimal brut, qui n'a ni préfixe connu ni date
        // reconnue, échoue ce test et tombe donc dans le masquage intégral par défaut ci-dessous :
        // pas besoin d'y dupliquer la détection hexadécimale, la liste positive s'en charge déjà.
        if (doli2shopKeyNameLooksLikeDateOrStateField($key) && doli2shopValueLooksLikeDateOrState($value)) {
            return doli2shopMaskLicenseSerialSubstrings($value);
        }
        return doli2shopMaskSensitiveScalar($value);
    }

    if ($valueLooksLikeFullSecret) {
        return doli2shopMaskSensitiveScalar($value);
    }

    if ($hasBareHexSubstring) {
        // Ne masquer QUE la sous-chaîne détectée (jeton brut), pas tout le message — puis passer
        // par le masquage de numéro de série en sous-chaîne au cas où les deux motifs coexistent.
        return doli2shopMaskLicenseSerialSubstrings(doli2shopMaskBareHexTokenSubstrings($value));
    }

    // Review 3 couches (LOW) : un numéro de série de licence peut apparaître en SOUS-CHAÎNE d'un
    // message plus large (ex. une erreur qui l'interpole) — masquer aussi ce cas.
    return doli2shopMaskLicenseSerialSubstrings($value);
}

/**
 * Masque récursivement, par MOTIF de nom de clé (et par motif de valeur pour les jetons connus et
 * les numéros de série de licence), toute donnée sensible d'un tableau avant qu'il ne parte dans un
 * export de diagnostic envoyé au support (Story fix-export-diagnostic-secrets, CRITICAL).
 *
 * Contrat :
 *  - Clé dont le nom contient (insensible à la casse) l'un des motifs de
 *    `doli2shopSensitiveKeyPatterns()` → valeur masquée intégralement via
 *    `doli2shopMaskSensitiveScalar()`, aucun caractère d'origine ne survit — SAUF si la clé décrit
 *    une date/un état (`doli2shopKeyNameLooksLikeDateOrStateField()`) ET que sa valeur a VRAIMENT
 *    l'allure d'une date/d'un état, liste POSITIVE (`doli2shopValueLooksLikeDateOrState()` — faux
 *    positif corrigé en review, ex. `shopify_token_expires_at` ; re-review : un jeton hexadécimal
 *    brut placé dans un tel champ échoue cette liste positive et reste masqué par défaut).
 *  - Valeur ressemblant à un jeton connu préfixé (`doli2shopValueLooksLikeKnownToken()`) → masquée
 *    intégralement, quel que soit le nom de la clé porteuse. Valeur contenant un jeton hexadécimal
 *    BRUT (`doli2shopValueContainsBareHexToken()`), sous TOUTE clé SAUF celles listées en
 *    exemption (`doli2shopKeyNameIsExemptFromBareHexDetection()` : `md5`/`sha1`/`sha256`/
 *    `checksum`/`build_id`, correspondance exacte ou en SUFFIXE, jamais en sous-chaîne — M2) → seule
 *    la sous-chaîne détectée est masquée (`doli2shopMaskBareHexTokenSubstrings()`), pas tout le
 *    message. Cette exemption est elle-même désactivée dès que la branche courante descend dans la
 *    valeur d'une clé `payload` (donnée externe non maîtrisée, M2 — voir
 *    `doli2shopRedactSensitiveValue()`).
 *  - Valeur (entière OU en sous-chaîne d'un message) au format d'un numéro de série de licence →
 *    masquage PARTIEL (`doli2shopMaskLicenseSerialNumber()`/`doli2shopMaskLicenseSerialSubstrings()`).
 *  - Récursif sur les tableaux et objets imbriqués, borné en profondeur et protégé contre les
 *    références circulaires (`doli2shopRedactSensitiveMaxDepth()`, `SplObjectStorage`, attach/detach
 *    en try/finally) — jamais un dépassement de pile, jamais la structure d'origine renvoyée telle
 *    quelle dans ce cas, jamais de détection de cycle faussée par une exception.
 *  - N'importe pas en place : renvoie toujours une copie.
 *
 * Appelée sur le rapport COMPLET (pas seulement `$report['configuration']`) par health.php et
 * diagnostic.php juste avant `json_encode()` : couvre aussi bien la configuration
 * (`ConfigurationMigrator::$fieldsMapping`) que le numéro de série de licence porté par les checks
 * `support` (`addCheck()`), où qu'il apparaisse dans l'arborescence.
 *
 * @param  array                  $config      Tableau (configuration ou rapport complet) à assainir
 * @param  int                    $depth       Profondeur de récursion courante (usage interne)
 * @param  \SplObjectStorage|null $seenObjects Objets déjà visités dans la branche courante (usage
 *                                             interne — instancié automatiquement si omis)
 * @param  bool                   $exemptionsAllowed Voir `doli2shopRedactSensitiveValue()` (M2) —
 *                                             propagé tel quel à chaque clé de ce niveau.
 * @return array Copie assainie
 * @since  2.6.0
 */
function doli2shopRedactSensitiveConfig(array $config, int $depth = 0, ?\SplObjectStorage $seenObjects = null, bool $exemptionsAllowed = true): array
{
    if ($seenObjects === null) {
        $seenObjects = new \SplObjectStorage();
    }

    $result = array();
    foreach ($config as $key => $value) {
        $result[$key] = doli2shopRedactSensitiveValue((string) $key, $value, $depth, $seenObjects, $exemptionsAllowed);
    }
    return $result;
}

/**
 * Story export-diagnostic-detection-hex-elargie (constat 3, LOW) : construit l'export JSON assaini
 * d'un rapport de diagnostic — factorise la logique auparavant DUPLIQUÉE entre `admin/health.php`
 * et `admin/diagnostic.php`. Une seule fonction à garder alignée avec le garde-fou statique
 * (`ExportRedactionInventoryGuardTest`) au lieu de deux sites d'appel à surveiller séparément —
 * et la même brique sert désormais aux points d'export découverts par l'inventaire de cette story
 * (`admin/webhooks.php`, `admin/webhook_events.php`).
 *
 * `JSON_THROW_ON_ERROR` fait lever une `\JsonException` sur toute erreur d'encodage (ex. une
 * chaîne UTF-8 invalide dans le rapport) au lieu de renvoyer silencieusement `false` — l'ancien
 * comportement faisait partir un export VIDE plutôt que l'erreur générique documentée, puisque
 * `json_encode()` qui échoue sans cette option ne lève aucune exception (le `try/catch(\Throwable)`
 * déjà en place dans les deux fichiers appelants ne se déclenchait donc jamais dans ce cas).
 *
 * @param  array $report Rapport de diagnostic complet (déjà nettoyé des entités HTML par
 *                        l'appelant si nécessaire) à assainir puis encoder
 * @return string JSON assaini, indenté, UTF-8/slashes non échappés
 * @throws \JsonException Si l'encodage échoue (ex. chaîne UTF-8 invalide dans le rapport)
 * @since  2.6.0
 */
function doli2shopBuildRedactedJsonExport(array $report): string
{
    $cleanReport = doli2shopRedactSensitiveConfig($report);
    return json_encode(
        $cleanReport,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    );
}

/**
 * Story export-diagnostic-detection-hex-elargie (Task 4) : masque, en SOUS-CHAÎNE, tout fragment
 * de texte libre commençant par un des préfixes de `doli2shopKnownTokenValuePatterns()`
 * (`shpat_`, `shpca_`, `ghp_`, `sk_`…) suivi d'une suite de caractères de jeton plausible.
 *
 * Distinct de `doli2shopValueLooksLikeKnownToken()` (qui reste inchangé pour le chemin structuré
 * existant, masquage INTÉGRAL de la valeur porteuse) : celui-ci sert au téléchargement du fichier
 * de journal, où la ligne entière ne doit JAMAIS être masquée intégralement — seul le jeton doit
 * disparaître, le reste de la ligne de log reste lisible par le support. Ce n'est PAS un
 * remplacement du masquage intégral existant, seulement un ajout pour le texte libre — voir la
 * story `export-diagnostic-masquage-integral-vs-sous-chaine` (backlog) pour l'incohérence entre
 * les deux comportements, volontairement non traitée ici.
 *
 * Re-review 3 couches (M3) : le repli défensif précédent, sur une erreur PCRE improbable, gardait
 * silencieusement la valeur du tour de boucle PRÉCÉDENT au lieu de basculer en FAIL-CLOSED — un
 * comportement moins strict que les deux autres maskers de sous-chaîne
 * (`doli2shopMaskBareHexTokenSubstrings()`/`doli2shopMaskLicenseSerialSubstrings()`), qui masquent
 * l'INTÉGRALITÉ de la valeur dans ce cas plutôt que de risquer de renvoyer un fragment
 * partiellement traité pouvant encore porter un secret en clair. Corrigé : sur la moindre erreur
 * PCRE, la fonction retourne désormais le masquage INTÉGRAL de la valeur D'ORIGINE (celle passée en
 * paramètre, pas un état intermédiaire) et arrête la boucle immédiatement.
 *
 * @param  string $value Valeur (ligne de texte libre) à assainir
 * @return string Valeur avec chaque jeton préfixé connu masqué en sous-chaîne ; inchangée si aucun
 *                trouvé ; masquée INTÉGRALEMENT sur erreur PCRE (fail-closed, M3)
 * @since  2.6.0
 */
function doli2shopMaskKnownTokenPrefixSubstrings(string $value): string
{
    if ($value === '') {
        return $value;
    }

    $original = $value;

    foreach (doli2shopKnownTokenValuePatterns() as $prefix) {
        $pattern = '/' . preg_quote($prefix, '/') . '[A-Za-z0-9_]{6,}/i';
        $result = doli2shopMaskPatternSubstringsOrNullOnPcreError($pattern, $value);
        if ($result === null) {
            // Fail-closed (M3) : ne jamais renvoyer un résultat partiellement traité qui pourrait
            // encore porter un secret en clair — masquer l'INTÉGRALITÉ de la valeur D'ORIGINE.
            return doli2shopMaskSensitiveScalar($original);
        }
        $value = $result;
    }

    return $value;
}

/**
 * Re-review 3 couches (M3) : primitive PARTAGÉE « masque un motif PCRE en sous-chaîne, ou renvoie
 * `null` sur échec » — extraite de `doli2shopMaskKnownTokenPrefixSubstrings()` pour que le contrat
 * fail-closed de l'appelant soit testable directement, avec un motif PCRE délibérément invalide
 * (ex. `'/(/'`), sans dépendre de `doli2shopKnownTokenValuePatterns()` (liste de production, non
 * falsifiable depuis un test sans effet de bord sur les autres appelants) et sans avoir à provoquer
 * une erreur PCRE RÉELLE sur le motif `prefix[A-Za-z0-9_]{6,}` — improbable en pratique (pas de
 * récursion, pas de backtracking pathologique, vérifié empiriquement avec
 * `pcre.backtrack_limit`/`pcre.recursion_limit` abaissés). C'est la MÊME fonction qui s'exécute en
 * production : le test qui l'appelle avec un motif invalide exerce le code réel, pas une
 * réplique.
 *
 * @param  string $pattern Motif PCRE complet (délimiteurs inclus)
 * @param  string $value   Valeur sur laquelle appliquer le motif
 * @return string|null La valeur avec chaque occurrence du motif masquée, ou `null` si
 *                      `preg_replace_callback()` a échoué (erreur PCRE) — l'appelant décide alors du
 *                      repli fail-closed
 * @since  2.6.0
 */
function doli2shopMaskPatternSubstringsOrNullOnPcreError(string $pattern, string $value): ?string
{
    return preg_replace_callback(
        $pattern,
        static function (array $matches): string {
            return doli2shopMaskSensitiveScalar($matches[0]);
        },
        $value
    );
}

/**
 * Re-review 3 couches (L3) : masque un bloc PEM complet (`-----BEGIN ... -----` jusqu'à
 * `-----END ... -----` inclus, corps compris) apparaissant dans un texte libre — un tel bloc peut
 * embarquer une clé privée entière si un message d'exception ou un champ libre venait à
 * l'interpoler. Le corps base64 d'un bloc PEM n'est hexadécimal qu'accidentellement et dépasse
 * largement les seuils des autres motifs de cette suite — un bloc ENTIER, pas un simple fragment,
 * doit disparaître.
 *
 * Fail-closed (même convention que les autres maskers de sous-chaîne) : sur une erreur PCRE
 * improbable, l'INTÉGRALITÉ de la valeur d'origine est masquée plutôt qu'un résultat partiel.
 *
 * ⚠️ Limite assumée : ne détecte un bloc que s'il apparaît ENTIER dans la chaîne passée en
 * paramètre (marqueurs BEGIN et END tous deux présents dans le MÊME appel). Un bloc PEM qui
 * s'étendrait, dans le fichier de journal réel, sur une plage plus large que la fenêtre de
 * recouvrement entre deux chunks (voir `doli2shopStreamMaskedLogFileToOutput()`) ne serait pas
 * nécessairement reconstitué avant masquage — limite documentée, cohérente avec les autres limites
 * déjà actées de ce garde-fou (encodage/obfuscation, AC12).
 *
 * @param  string $value Valeur (texte libre) à assainir
 * @return string Valeur avec chaque bloc PEM entier masqué ; inchangée si aucun trouvé
 * @since  2.6.0
 */
function doli2shopMaskPemBlockSubstrings(string $value): string
{
    if ($value === '' || stripos($value, '-----BEGIN') === false) {
        return $value;
    }

    $masked = preg_replace_callback(
        '/-----BEGIN\s+[A-Z0-9 ]+-----.*?-----END\s+[A-Z0-9 ]+-----/s',
        static function (array $matches): string {
            return doli2shopMaskSensitiveScalar($matches[0]);
        },
        $value
    );

    return $masked === null ? doli2shopMaskSensitiveScalar($value) : $masked;
}

/**
 * Story export-diagnostic-detection-hex-elargie (Task 4), étendue par re-review 3 couches (L3) :
 * compose les QUATRE maskers de sous-chaîne (bloc PEM, jeton préfixé connu, jeton hexadécimal
 * brut, numéro de série de licence) sur une ligne de texte libre, sans jamais toucher au reste de
 * la ligne. Utilisée par le téléchargement du fichier de journal dédié (`admin/action_log.php`,
 * action `download_logfile`), par chunks — un `readfile()` ne peut pas passer par une fonction qui
 * attend un tableau PHP.
 *
 * Ordre volontaire : le bloc PEM est masqué EN PREMIER (un bloc entier, potentiellement le plus
 * gros fragment) pour que les passes suivantes n'aient plus à examiner son corps base64 — sans
 * incidence sur la justesse (un fragment déjà masqué produit un remplacement court, jamais
 * re-détecté par une passe suivante).
 *
 * Composition sans risque de collision entre les passes : chaque masque produit un remplacement
 * court (`***N` ou `vide`), bien en dessous des seuils de déclenchement des autres motifs (32+
 * caractères hexadécimaux, format `SI-XXXX-XXXX-XXXX`, bloc `-----BEGIN…-----END…-----`) — un
 * fragment déjà masqué par une passe ne peut donc jamais être re-détecté par une passe suivante.
 *
 * ⚠️ Limite documentée (AC12, point 3 des limites « Hors périmètre » de la story) : un
 * `$e->getMessage()` d'une bibliothèque HTTP tierce qui embarquerait un jeton ENCODÉ (base64,
 * URL-encodé) plutôt que sous une forme hexadécimale brute ou un préfixe connu ne serait PAS
 * détecté par cette fonction — dépend du comportement interne de la bibliothèque HTTP utilisée,
 * non traité par cette story.
 *
 * @param  string $line Ligne (ou fragment de plusieurs lignes, voir `doli2shopMaskPemBlockSubstrings()`)
 *                       de texte libre à assainir
 * @return string Ligne avec chaque secret connu masqué en sous-chaîne ; inchangée si aucun trouvé
 * @since  2.6.0
 */
function doli2shopMaskAllKnownSensitiveSubstringsInFreeText(string $line): string
{
    $masked = doli2shopMaskPemBlockSubstrings($line);
    $masked = doli2shopMaskKnownTokenPrefixSubstrings($masked);
    $masked = doli2shopMaskBareHexTokenSubstrings($masked);
    $masked = doli2shopMaskLicenseSerialSubstrings($masked);
    return $masked;
}

/**
 * Story export-diagnostic-detection-hex-elargie (AC9) : construit la ligne CSV de l'export du
 * journal des actions (`admin/action_log.php`, action `export`) — extrait du site d'appel pour
 * être testable isolément, sans connexion base. La colonne `message` (texte libre écrit par le
 * code du module : résultats d'appel API, erreurs) peut interpoler un jeton hexadécimal brut ou un
 * fragment d'exception ; elle passe désormais par `doli2shopRedactSensitiveValue()` comme le reste
 * des exports du module — clé `'message'` déjà couverte par la détection hex universelle (constat
 * 1), aucune liste supplémentaire à tenir à jour.
 *
 * @param  object $objExport Ligne brute retournée par `$db->fetch_object()` sur
 *                           `llx_doli2shop_action_log` (ou tout objet portant les mêmes propriétés,
 *                           ex. un `stdClass` de test)
 * @return array Ligne prête pour `fputcsv()`, dans l'ordre : date, run_id, provenance, type,
 *               objet_type, objet_id, resultat, message (assaini), duree_ms, boutique
 * @since  2.6.0
 */
function doli2shopBuildActionLogExportRow(object $objExport): array
{
    return array(
        $objExport->date_action,
        $objExport->run_id,
        $objExport->origin,
        $objExport->action_type,
        $objExport->object_type,
        $objExport->object_id,
        $objExport->result,
        doli2shopRedactSensitiveValue('message', (string) $objExport->message),
        $objExport->duration_ms,
        $objExport->fk_store,
    );
}

/**
 * Re-review 3 couches (H1) : ouvre le fichier de journal du module en vue de son téléchargement
 * (`admin/action_log.php`, action `download_logfile`) — extrait dans `lib/` pour être testable
 * isolément (fichier absent, illisible, non ouvrable) et surtout pour que l'appelant puisse
 * vérifier le succès de l'ouverture AVANT d'émettre le moindre en-tête HTTP de succès. L'ancien
 * code envoyait déjà `Content-Type`/`Content-Disposition` (une réponse HTTP 200) avant même de
 * tenter `fopen()` : un fichier devenu illisible entre les deux (permissions changées, disque hors
 * ligne, fichier supprimé par un autre processus) produisait un téléchargement de 0 octet MAIS
 * annoncé comme un succès — aucune trace, aucun message à l'utilisateur.
 *
 * Trois vérifications, dans cet ordre, chacune pouvant échouer indépendamment des deux autres :
 * `is_file()` (absence), `is_readable()` (permissions), puis `fopen()` lui-même (dernier filet —
 * une disparition du fichier entre les deux premiers contrôles et l'ouverture réelle, ou toute
 * autre raison système, y est encore interceptée).
 *
 * @param  string $path Chemin du fichier à ouvrir
 * @return array{0: string, 1: resource|null} Tuple [statut, handle] — statut parmi 'not_found',
 *               'unreadable', 'open_failed' (handle toujours `null` dans ces trois cas) ou 'ok'
 *               (handle non `null`, à `fclose()` par l'appelant après usage)
 * @since  2.6.0
 */
function doli2shopOpenLogFileForDownload(string $path): array
{
    if (!is_file($path)) {
        return array('not_found', null);
    }

    if (!is_readable($path)) {
        return array('unreadable', null);
    }

    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        return array('open_failed', null);
    }

    return array('ok', $handle);
}

/**
 * Taille de chunk (en octets) utilisée par `doli2shopStreamMaskedLogFileToOutput()` — borne HAUTE
 * de ce qu'une seule lecture peut charger en mémoire, quelle que soit la longueur réelle d'une
 * ligne du fichier source.
 *
 * @return int
 * @since  2.6.0
 */
function doli2shopLogStreamChunkSize(): int
{
    return 65536;
}

/**
 * Re-review 3 couches (deuxième passe, HIGH 1/HIGH 2) : borne de SÉCURITÉ (pas une fenêtre de
 * masquage) sur la taille que peut atteindre un fragment « en attente » (`$carry`, voir
 * `doli2shopStreamMaskedLogFileToOutput()`) avant d'être forcé à se vider.
 *
 * ⚠️ Cette fonction NE PORTE PLUS l'hypothèse (invalidée en review) qu'un jeton préfixé connu fait
 * toujours moins de 200 caractères — un jeton de plusieurs milliers de caractères, à cheval sur la
 * frontière de plusieurs chunks, est désormais correctement reconstitué QUELLE QUE SOIT sa
 * longueur (voir `doli2shopFindSafeMaskableCutoff()`), sans dépendre d'une taille de fenêtre fixe.
 * Ce plafond ne sert plus qu'à borner un cas dégénéré/adversarial (une seule « ligne » de plusieurs
 * Mo composée uniquement de caractères de jeton plausibles, sans jamais de caractère de coupure) :
 * au-delà, le fragment en attente est masqué et vidé de force plutôt que de laisser la mémoire
 * croître sans limite — fail-closed (un fragment ainsi vidé prématurément qui s'avérerait être un
 * VRAI secret encore plus long reste masqué intégralement, jamais exposé en clair).
 *
 * @return int
 * @since  2.6.0
 */
function doli2shopLogStreamCarryOverSize(): int
{
    return 1048576; // 1 Mio
}

/**
 * Re-review 3 couches (deuxième passe, HIGH 1/HIGH 2) : marqueur fixe qui remplace CHAQUE ligne
 * d'un bloc PEM détecté en flux (voir `doli2shopStreamMaskedLogFileToOutput()`), corps compris —
 * jamais un fragment du contenu réel, quelle que soit sa forme.
 *
 * @param  bool $withTrailingNewline Ajoute un retour à la ligne après le marqueur (ligne PEM
 *                                   normale, terminée) — omis pour un fragment sans retour à la
 *                                   ligne (dernière ligne du fichier, ou ligne PEM anormalement
 *                                   longue qui dépasse `doli2shopLogStreamChunkSize()`).
 * @return string
 * @since  2.6.0
 */
function doli2shopPemBlockMarker(bool $withTrailingNewline = true): string
{
    return '***PEM***' . ($withTrailingNewline ? "\n" : '');
}

/**
 * Re-review 3 couches (troisième passe) : les DEUX marqueurs de délimitation PEM
 * (`-----BEGIN ` et `-----END `), utilisés à la fois par `doli2shopFindSafeMaskableCutoff()` (pour
 * ne jamais laisser le marqueur BEGIN lui-même se faire couper par une frontière de chunk, HIGH) et
 * par `doli2shopProcessBufferInsidePemBlock()` (pour le marqueur END, MEDIUM 1).
 *
 * @return string[]
 * @since  2.6.0
 */
function doli2shopPemBoundaryMarkers(): array
{
    return array('-----BEGIN ', '-----END ');
}

/**
 * Re-review 3 couches (troisième passe, HIGH + MEDIUM 1) : calcule, pour UN marqueur PEM donné
 * (`-----BEGIN ` ou `-----END `), le point à partir duquel la fin du buffer pourrait encore porter
 * une AMORCE ou une CONTINUATION non confirmée de CE marqueur — même mécanique que les familles
 * (2)/(3) de `doli2shopFindSafeMaskableCutoff()` pour un jeton préfixé connu, mais avec le jeu de
 * caractères d'une étiquette PEM (`[A-Z0-9 ]`, jamais de `-` avant la fermeture `-----`).
 *
 * Deux familles, comme pour un jeton préfixé :
 *  (a) Amorce STRICTE du marqueur lui-même (ex. `-----BEG` avant `IN ...` dans le chunk suivant) —
 *      le plus long suffixe du buffer qui soit un préfixe incomplet du marqueur.
 *  (b) Marqueur COMPLET déjà trouvé, mais son étiquette n'est pas encore refermée par `-----` avant
 *      la fin du buffer (ex. `-----BEGIN RSA PRIVATE KE` sans plus rien derrière) — retenu depuis
 *      le DÉBUT du marqueur, pour que le prochain chunk puisse reconstituer l'étiquette ENTIÈRE et
 *      la reconnaissance du bloc se fasse sur la chaîne complète.
 *
 * @param  string $buffer Fragment à analyser
 * @param  string $marker Marqueur PEM complet à rechercher (avec l'espace de fin), ex.
 *                        `-----BEGIN ` ou `-----END `
 * @return int Offset à partir duquel retenir (== strlen($buffer) si rien n'est en cours)
 * @since  2.6.0
 */
function doli2shopFindPemMarkerCutoff(string $buffer, string $marker): int
{
    $len = strlen($buffer);
    $cutoff = $len;
    $markerLen = strlen($marker);

    // (a) Amorce stricte du marqueur.
    for ($suffixLen = min($markerLen - 1, $len); $suffixLen > 0; $suffixLen--) {
        if (strncmp($marker, substr($buffer, $len - $suffixLen), $suffixLen) === 0) {
            $cutoff = min($cutoff, $len - $suffixLen);
            break;
        }
    }

    // (b) Marqueur complet, étiquette pas encore refermée par "-----".
    $searchFrom = 0;
    while (($pos = strpos($buffer, $marker, $searchFrom)) !== false) {
        $afterMarker = substr($buffer, $pos + $markerLen);
        if (strpos($afterMarker, '-----') === false && preg_match('/^[A-Z0-9 ]*$/', $afterMarker) === 1) {
            $cutoff = min($cutoff, $pos);
        }
        $searchFrom = $pos + 1;
    }

    return $cutoff;
}

/**
 * Re-review 3 couches (troisième passe, MEDIUM 2 ; corrigé en quatrième passe, HIGH) : une ligne
 * reçue en état « bloc PEM » ressemble-t-elle réellement à du contenu PEM (ligne vide, en-tête
 * RFC 1421/OpenSSL — `Proc-Type:`, `DEK-Info:`, `Comment:` — ou une de leurs lignes de
 * continuation, ou un corps encodé en base64) ?
 *
 * Sert à distinguer un VRAI bloc PEM multi-lignes d'un FAUX POSITIF — un message de log qui
 * mentionne littéralement `-----BEGIN CERTIFICATE-----` (ex. une erreur de parsing) sans être
 * réellement suivi d'un corps de clé. Dès qu'une ligne ne ressemble à AUCUNE de ces formes, l'appelant
 * doit sortir de l'état PEM et traiter cette ligne normalement — le fail-closed jusqu'à EOF ne vaut
 * donc que tant que les lignes reçues continuent de ressembler à du PEM.
 *
 * ⚠️ Re-review 3 couches (quatrième passe, HIGH) : la première version de cette fonction limitait
 * le corps base64 à 76 caractères (« une vraie ligne PEM ne dépasse jamais 76 caractères »),
 * affirmation FAUSSE — un outil qui écrit son corps SANS enroulement (une seule ligne de plusieurs
 * Mo) ou avec un enroulement plus large que la convention (80 colonnes, voire davantage) produit un
 * PEM parfaitement valide que RFC 1421/OpenSSL savent relire. Avec cette limite, un tel corps
 * sortait de l'état PEM dès sa première ligne (ou même avant, sur un corps non enroulé) et fuyait
 * INTÉGRALEMENT en clair — reproduit par les scripts `repro_unwrapped_singleline_body.php`
 * (corps sur une seule ligne : 97,7 % du contenu en clair) et `repro_80col_wrap.php` (enroulement à
 * 80 colonnes : 15 lignes sur 15 en clair). Aucune limite de longueur n'est donc plus imposée ici :
 * seul le JEU DE CARACTÈRES fait foi. Ce n'est pas un relâchement du filet — MEDIUM 2 reste
 * pleinement actif sur le jeu de caractères (un message de log ordinaire, avec espaces internes,
 * ponctuation ou lettres minoritaires hors alphabet base64, continue de faire sortir l'état PEM dès
 * la ligne suivante).
 *
 * @param  string $line Ligne UNIQUE (retour à la ligne éventuel en fin de chaîne, ignoré ici)
 * @return bool
 * @since  2.6.0
 */
function doli2shopLineLooksLikePemBodyOrHeader(string $line): bool
{
    $trimmed = rtrim($line, "\n");

    if ($trimmed === '') {
        return true;
    }

    // En-têtes PEM d'une clé chiffrée (RFC 1421 / format historique OpenSSL).
    if (preg_match('/^(Proc-Type|DEK-Info|Comment):/', $trimmed) === 1) {
        return true;
    }
    // Continuation d'un en-tête précédent : indentation, ou barre oblique inverse de poursuite.
    if (preg_match('/^[ \t]/', $trimmed) === 1 || substr($trimmed, -1) === '\\') {
        return true;
    }

    // Corps encodé en base64 : uniquement son alphabet (espaces/tabulations de FIN tolérés, ex. un
    // éditeur qui laisse un espace parasite en bout de ligne) — AUCUNE limite de longueur (voir
    // docblock, quatrième passe HIGH) : un corps non enroulé, ou enroulé plus large que la
    // convention, reste du PEM valide.
    $core = rtrim($trimmed, " \t");
    if ($core === '' || preg_match('/^[A-Za-z0-9+\/=]*$/', $core) === 1) {
        return true;
    }

    return false;
}

/**
 * Re-review 3 couches (deuxième passe HIGH 1, troisième passe MEDIUM 1/MEDIUM 2) : traite un
 * fragment reçu alors que le flux est DÉJÀ à l'intérieur d'un bloc PEM multi-lignes non encore
 * refermé.
 *
 * Trois issues possibles pour la partie CONFIRMÉE du fragment (voir `doli2shopFindPemMarkerCutoff()`
 * pour la partie encore incertaine, retenue en report) :
 *  1. Elle referme le bloc (`-----END ... -----`) : marqueur, puis le texte QUI SUIT ce marqueur
 *     sur la MÊME ligne (rare, mais possible) repasse par le masquage NORMAL.
 *  2. Elle ressemble à du contenu PEM (`doli2shopLineLooksLikePemBodyOrHeader()`) : marqueur, le
 *     flux reste en état PEM.
 *  3. Elle NE ressemble à RIEN de tout ça (MEDIUM 2, faux positif de BEGIN — ex. un message de log
 *     qui mentionne littéralement `-----BEGIN CERTIFICATE-----` sans être suivi d'un vrai corps de
 *     clé) : le flux SORT de l'état PEM, et cette ligne repasse par le masquage NORMAL — le
 *     fail-closed jusqu'à EOF ne s'applique donc que tant que les lignes reçues continuent de
 *     ressembler à du PEM, jamais indéfiniment sur la seule foi d'un BEGIN initial.
 *
 * @param  string                  $buffer       Fragment reçu pendant l'état PEM (report du fragment
 *                                                précédent déjà concaténé par l'appelant)
 * @param  callable(string):string $lineMasker   Masqueur normal, appliqué au texte qui sort de
 *                                                l'état PEM (issues 1 et 3 ci-dessus)
 * @param  callable(string):void   $outputWriter Fonction d'écriture
 * @return array{0: bool, 1: string} [reste en état PEM ?, report pour le fragment suivant — non vide
 *               UNIQUEMENT si le flux reste en état PEM ET qu'une amorce/continuation de END est en
 *               cours (MEDIUM 1) ; toujours vide dans les issues 1 et 3]
 * @since  2.6.0
 */
function doli2shopProcessBufferInsidePemBlock(string $buffer, callable $lineMasker, callable $outputWriter): array
{
    if (preg_match('/-----END\s+[A-Z0-9 ]*-----/', $buffer, $endMatch, PREG_OFFSET_CAPTURE) === 1) {
        $endMatchEnd = $endMatch[0][1] + strlen($endMatch[0][0]);
        $after = substr($buffer, $endMatchEnd);

        // Parité octet à octet (re-review 3 couches, troisième passe) : le marqueur ne doit JAMAIS
        // ajouter son propre retour à la ligne ici — celui d'origine (s'il existe) est déjà porté
        // par `$after` (la portion de la ligne après la fermeture `-----`) et serait sinon dupliqué
        // (une ligne vide parasite entre le marqueur et la suite).
        $outputWriter(doli2shopPemBlockMarker(false));
        if ($after !== '') {
            $outputWriter($lineMasker($after));
        }
        return array(false, '');
    }

    // MEDIUM 1 : le marqueur END (ou son amorce) pourrait lui-même être coupé par la frontière du
    // chunk — retenir cette queue plutôt que la traiter comme un corps de clé ordinaire, sans quoi
    // le END ne serait plus jamais reconnu une fois amputé de son début.
    $cutoff = doli2shopFindPemMarkerCutoff($buffer, '-----END ');
    $confirmedPart = substr($buffer, 0, $cutoff);
    $carry = substr($buffer, $cutoff);

    if ($confirmedPart === '') {
        return array(true, $carry);
    }

    // Un `fgets()` borné ramène au plus UN `\n`, toujours en dernière position s'il est présent :
    // si ce fragment ne se termine PAS par un retour à la ligne réel, ce n'est pas encore une ligne
    // ACHEVÉE — juste une portion d'une ligne en cours, plus longue que ce qu'un seul fragment a pu
    // ramener. Re-review 3 couches (quatrième passe, HIGH) : ce n'est PAS un cas dégénéré/
    // adversarial réservé à un contenu corrompu — un corps PEM RÉEL peut légitimement dépasser
    // `doli2shopLogStreamChunkSize()` (un corps non enroulé sur une seule ligne, ou un outil qui
    // enroule plus large que la convention). MEDIUM 2 ne juge que des lignes TERMINÉES : trop tôt
    // pour statuer ici, fail-closed comme avant ce correctif — marqueur ÉMIS IMMÉDIATEMENT pour la
    // partie confirmée (rien n'est accumulé d'un appel à l'autre : chaque fragment devient son
    // propre marqueur, mémoire bornée par construction même sur un corps de plusieurs Mo), le flux
    // reste en état PEM, en attente de la suite.
    if (substr($confirmedPart, -1) !== "\n") {
        $outputWriter(doli2shopPemBlockMarker(false));
        return array(true, $carry);
    }

    // MEDIUM 2 : la partie confirmée EST une ligne complète — seule une ligne qui RESSEMBLE
    // réellement à du contenu PEM reste en état PEM. Le fail-closed jusqu'à EOF (HIGH 1) ne vaut
    // donc que tant que les lignes reçues continuent d'y ressembler, jamais indéfiniment sur la
    // seule foi du BEGIN initial.
    if (doli2shopLineLooksLikePemBodyOrHeader($confirmedPart)) {
        $outputWriter(doli2shopPemBlockMarker(true));
        return array(true, $carry);
    }

    // Faux positif (MEDIUM 2) : ce n'était pas un vrai bloc PEM — sortie de l'état, et CE fragment
    // (report inclus : il ne peut plus s'agir d'une amorce de END puisqu'on vient de décider que ce
    // contexte n'est pas du PEM) repasse par le masquage normal.
    $outputWriter($lineMasker($confirmedPart . $carry));
    return array(false, '');
}

/**
 * Re-review 3 couches (deuxième passe, HIGH 2) : calcule, pour un fragment de texte libre PAS
 * ENCORE confirmé comme complet (la suite pourrait arriver dans un fragment ultérieur), le point
 * de coupure au-delà duquel AUCUNE classification de motif sensible ne peut plus être remise en
 * cause par les octets qui suivront. Tout ce qui précède ce point peut être masqué et émis
 * immédiatement ; tout ce qui suit doit être retenu (`$carry`) et représenté au prochain appel,
 * concaténé en tête du fragment suivant.
 *
 * Remplace l'ancienne fenêtre de recouvrement à TAILLE FIXE (512 octets), qui supposait qu'aucun
 * jeton préfixé connu ne dépasse ~200 caractères — invalidée en review par un jeton de 3000
 * caractères : au-delà de 512 octets retenus, la partie du jeton restée dans la portion « sûre à
 * masquer » ressortait comme `***N` (N = longueur tronquée), tandis que sa QUEUE, désormais privée
 * de son préfixe reconnu, ressortait en clair au chunk suivant. Cette fonction ne dépend plus
 * d'AUCUNE taille de fenêtre : elle retient EXACTEMENT et SEULEMENT ce qui pourrait encore faire
 * partie d'un motif en cours, quelle que soit sa longueur réelle.
 *
 * Quatre familles de motifs « en cours » recherchées, dont on retient le point de départ le plus à
 * GAUCHE (le plus conservateur) :
 *  1. Un jeton hexadécimal BRUT en cours : la plus longue suite de caractères hexadécimaux qui
 *     touche la toute fin du buffer (même un seul caractère — pourrait atteindre 32+ avec la
 *     suite).
 *  2. Un jeton PRÉFIXÉ connu (`doli2shopKnownTokenValuePatterns()`, hors `-----BEGIN` — ce
 *     marqueur PEM a son jeu de caractères de continuation propre, traité séparément en famille 4)
 *     déjà commencé, dont la suite jusqu'à la fin du buffer est entièrement composée de caractères
 *     de jeton plausibles (`[A-Za-z0-9_]`) : la continuation pourrait encore s'allonger.
 *  3. Une AMORCE de préfixe connu, coupée par la frontière (ex. `...shp` avant `at_…` dans le
 *     chunk suivant) : le plus long SUFFIXE du buffer qui soit un préfixe STRICT (donc incomplet)
 *     d'un des motifs connus.
 *  4. Re-review 3 couches (troisième passe, HIGH) : une amorce ou un début non encore refermé d'un
 *     marqueur de délimitation PEM (`-----BEGIN `/`-----END `, `doli2shopFindPemMarkerCutoff()`) —
 *     sans cette famille, le marqueur `-----BEGIN` LUI-MÊME pouvait se faire couper par une
 *     frontière de chunk (ex. `…-----BEG` | `IN RSA PRIVATE KEY-----`) : ni la détection d'état PEM
 *     du buffer courant (motif incomplet) ni aucune des familles 1-3 (aucun rapport avec un jeton)
 *     ne retenaient alors ce fragment, qui partait tel quel dans la sortie — le flux ne basculait
 *     JAMAIS en état PEM, et tout le corps de la clé fuyait en clair. Cette famille retient la
 *     amorce/continuation du marqueur EXACTEMENT comme la famille 2/3 le fait pour un jeton
 *     préfixé, avec le jeu de caractères d'une étiquette PEM (`[A-Z0-9 ]`).
 *
 * Un buffer qui se termine par un retour à la ligne réel (`\n`) — le cas de très loin le plus
 * fréquent, puisqu'un `fgets()` borné ramène presque toujours une ligne complète — ne déclenche
 * aucune des quatre familles ci-dessus (`\n` n'est ni un caractère hexadécimal, ni un caractère de
 * jeton, ni le début d'aucun motif connu) : le point de coupure retourné est alors la longueur
 * totale du buffer, et rien n'est retenu.
 *
 * @param  string $buffer Fragment de texte libre à analyser
 * @return int Offset de coupure sûr (0 à `strlen($buffer)`)
 * @since  2.6.0
 */
function doli2shopFindSafeMaskableCutoff(string $buffer): int
{
    $len = strlen($buffer);
    if ($len === 0) {
        return 0;
    }

    $cutoff = $len;

    // (1) Run hexadécimal en cours en fin de buffer.
    $i = $len;
    while ($i > 0 && ctype_xdigit($buffer[$i - 1])) {
        $i--;
    }
    if ($i < $len) {
        $cutoff = min($cutoff, $i);
    }

    $knownPrefixes = array();
    foreach (doli2shopKnownTokenValuePatterns() as $prefix) {
        if ($prefix === '-----BEGIN') {
            // Exclu de la liste générique de jetons : son jeu de caractères de continuation n'est
            // PAS `[A-Za-z0-9_]` (une étiquette PEM contient des espaces et se referme par `-----`,
            // jamais par une frontière de mot) — traité séparément par la famille 4 ci-dessous, PAS
            // ignoré (re-review 3 couches, troisième passe : l'ancien commentaire ici affirmait à
            // tort qu'il n'était traité « jamais ici », alors qu'aucun autre mécanisme ne le
            // couvrait non plus avant ce correctif — le marqueur BEGIN lui-même pouvait donc être
            // coupé par une frontière de chunk sans jamais être reconnu).
            continue;
        }
        $knownPrefixes[] = $prefix;
    }

    // (2) Jeton préfixé connu déjà commencé, dont la continuation atteint la fin du buffer.
    foreach ($knownPrefixes as $prefix) {
        $searchFrom = 0;
        while (($pos = stripos($buffer, $prefix, $searchFrom)) !== false) {
            $tail = substr($buffer, $pos + strlen($prefix));
            if ($tail === '' || preg_match('/^[A-Za-z0-9_]*$/', $tail) === 1) {
                $cutoff = min($cutoff, $pos);
            }
            $searchFrom = $pos + 1;
        }
    }

    // (3) Amorce de préfixe connu coupée par la frontière : plus long suffixe du buffer qui soit
    // un préfixe STRICT (incomplet) d'un motif connu.
    $maxPrefixLen = 0;
    foreach ($knownPrefixes as $prefix) {
        $maxPrefixLen = max($maxPrefixLen, strlen($prefix));
    }
    for ($suffixLen = min($maxPrefixLen - 1, $len); $suffixLen > 0; $suffixLen--) {
        $suffix = substr($buffer, $len - $suffixLen);
        $matched = false;
        foreach ($knownPrefixes as $prefix) {
            if ($suffixLen < strlen($prefix) && strncasecmp($prefix, $suffix, $suffixLen) === 0) {
                $matched = true;
                break;
            }
        }
        if ($matched) {
            $cutoff = min($cutoff, $len - $suffixLen);
            break; // Suffixe le plus long trouvé en premier (boucle décroissante) : le plus
                   // conservateur pour cette famille, inutile de chercher plus court.
        }
    }

    // (4) Amorce ou début non encore refermé d'un marqueur de délimitation PEM (HIGH, troisième
    // passe) — voir doli2shopFindPemMarkerCutoff().
    foreach (doli2shopPemBoundaryMarkers() as $pemMarker) {
        $cutoff = min($cutoff, doli2shopFindPemMarkerCutoff($buffer, $pemMarker));
    }

    return $cutoff;
}

/**
 * Re-review 3 couches (M1, puis deuxième passe HIGH 1/HIGH 2) : diffuse le contenu MASQUÉ d'un
 * fichier de journal déjà ouvert (`doli2shopOpenLogFileForDownload()`) vers un flux de sortie, PAR
 * CHUNKS BORNÉS plutôt que par `fgets()` sans longueur — l'ancien code chargeait une ligne entière
 * en mémoire quelle que soit sa taille.
 *
 * **Deux mécanismes À ÉTAT, orthogonaux, qui ne dépendent d'AUCUNE taille de fenêtre fixe** :
 *
 *  1. **Bloc PEM multi-lignes** (`$inPemBlock`) : un bloc PEM (clé privée, certificat…) commencé
 *     sur une ligne (`-----BEGIN ... -----`) sans que la MÊME ligne ne le referme
 *     (`-----END ... -----`) faisait auparavant fuir tout son CORPS en clair — chaque ligne étant
 *     masquée indépendamment, et le motif PEM `doli2shopMaskPemBlockSubstrings()` exigeant BEGIN
 *     et END dans la MÊME chaîne pour matcher. Corrigé : dès qu'un BEGIN sans END correspondant
 *     est détecté, le flux bascule en état « bloc PEM » — CHAQUE ligne suivante (corps inclus) est
 *     remplacée par `doli2shopPemBlockMarker()`, jusqu'à la ligne qui referme le bloc (INCLUSE), ou
 *     jusqu'à la fin du fichier si le END n'arrive jamais (fail-closed). Le texte AVANT le BEGIN
 *     sur la première ligne, et APRÈS le END sur la dernière, repassent par le masquage NORMAL.
 *     Re-review 3 couches (troisième passe) : le marqueur BEGIN lui-même, ou le marqueur END en
 *     état PEM, peuvent être coupés par une frontière de chunk — voir la famille 4 de
 *     `doli2shopFindSafeMaskableCutoff()` (HIGH) et `doli2shopFindPemMarkerCutoff()` dans
 *     `doli2shopProcessBufferInsidePemBlock()` (MEDIUM 1). Le fail-closed jusqu'à EOF ne vaut en
 *     outre que tant que les lignes reçues RESSEMBLENT à du contenu PEM
 *     (`doli2shopLineLooksLikePemBodyOrHeader()`, MEDIUM 2) : un simple message de log qui
 *     mentionne `-----BEGIN CERTIFICATE-----` sans être suivi d'un vrai corps de clé fait sortir le
 *     flux de l'état PEM dès la ligne suivante, au lieu d'engloutir tout le reste du fichier.
 *  2. **Motif sensible en cours** (`$carry`, via `doli2shopFindSafeMaskableCutoff()`) : un jeton
 *     préfixé connu ou un jeton hexadécimal brut qui atteint la fin d'un chunk SANS caractère de
 *     coupure derrière lui n'est PLUS masqué immédiatement pour sa portion déjà lue — la coupure
 *     sûre est calculée dynamiquement (aucune fenêtre de taille fixe), et la portion encore
 *     « ouverte » est reportée telle quelle en tête du chunk suivant, où le masquage se rejoue sur
 *     le motif RECONSTITUÉ dans son ensemble. Se répète autant de fois que nécessaire tant que le
 *     motif continue de toucher la fin du chunk. Une amorce de préfixe coupée par la frontière
 *     (ex. `...shp` avant `at_…`) est retenue de la même façon. `doli2shopLogStreamCarryOverSize()`
 *     reste un garde-fou de MÉMOIRE (pas de masquage) pour le cas dégénéré d'un fragment qui ne
 *     se termine jamais.
 *
 * Un chunk qui se termine par un `\n` réel marque une frontière de ligne certaine : rien ne peut
 * continuer au-delà, tout le buffer accumulé (report précédent inclus) est alors masqué et émis
 * immédiatement, sans passer par le calcul de coupure.
 *
 * **Erreur de lecture en cours de flux** (H1, première passe) : `fgets()` renvoie `false` aussi
 * bien sur une fin de fichier normale que sur une erreur de lecture — la seule façon de les
 * distinguer est d'appeler `feof()` APRÈS la tentative de lecture, jamais avant. Sur une erreur
 * réelle, une ligne explicite de fin anormale est ajoutée à la sortie et le statut `'read_error'`
 * est renvoyé.
 *
 * @param  resource $handle       Handle de fichier déjà ouvert en lecture binaire (voir
 *                                `doli2shopOpenLogFileForDownload()`) — fermé par cette fonction
 *                                dans tous les cas normaux ci-dessous
 * @param  callable(string):string $lineMasker  Fonction de masquage appliquée à chaque fragment
 *                                (typiquement `doli2shopMaskAllKnownSensitiveSubstringsInFreeText`)
 * @param  callable(string):void   $outputWriter Fonction d'écriture (`echo`, ou accumulation dans
 *                                un test)
 * @return string Statut : `'ok'` (tout lu jusqu'à la fin sans incident) ou `'read_error'` (le flux
 *               a été partiellement écrit avant l'erreur — une ligne explicite de fin anormale a
 *               déjà été passée à `$outputWriter`)
 * @since  2.6.0
 */
function doli2shopStreamMaskedLogFileToOutput($handle, callable $lineMasker, callable $outputWriter): string
{
    $chunkSize = doli2shopLogStreamChunkSize();
    $maxCarrySize = doli2shopLogStreamCarryOverSize();
    $carry = '';
    $inPemBlock = false;
    $readError = false;

    while (true) {
        $chunk = fgets($handle, $chunkSize + 1);

        if ($chunk === false) {
            // fgets() renvoie false à la fois sur EOF propre et sur erreur de lecture — feof()
            // les distingue seulement APRÈS la tentative (jamais avant).
            if (!feof($handle)) {
                $readError = true;
            }
            break;
        }

        $buffer = $carry . $chunk;
        $carry = '';

        if ($inPemBlock) {
            list($inPemBlock, $carry) = doli2shopProcessBufferInsidePemBlock($buffer, $lineMasker, $outputWriter);
            continue;
        }

        // Amorce d'un bloc PEM NON refermé sur ce même buffer : bascule en état PEM (HIGH 1).
        if (preg_match('/-----BEGIN\s+[A-Z0-9 ]*-----/', $buffer, $beginMatch, PREG_OFFSET_CAPTURE) === 1) {
            $beginPos = $beginMatch[0][1];
            $beginMarkerEnd = $beginPos + strlen($beginMatch[0][0]);
            $hasEndOnSameBuffer = preg_match('/-----END\s+[A-Z0-9 ]*-----/', substr($buffer, $beginMarkerEnd)) === 1;

            if (!$hasEndOnSameBuffer) {
                $before = substr($buffer, 0, $beginPos);
                if ($before !== '') {
                    $outputWriter($lineMasker($before));
                }
                $outputWriter(doli2shopPemBlockMarker(substr($buffer, -1) === "\n"));
                $inPemBlock = true;
                continue;
            }
            // BEGIN et END dans le MÊME buffer : cas déjà couvert par le masqueur normal
            // (doli2shopMaskPemBlockSubstrings(), composé dans $lineMasker) — traitement normal
            // ci-dessous, pas de bascule d'état.
        }

        if (substr($buffer, -1) === "\n") {
            // Frontière de ligne RÉELLE : tout le buffer (report précédent inclus) peut être
            // masqué et émis sans risque de couper un motif en deux.
            $outputWriter($lineMasker($buffer));
            continue;
        }

        // Le fragment s'arrête SANS retour à la ligne (ligne plus longue que $chunkSize, ou toute
        // dernière ligne du fichier sans retour à la ligne final) : calcule la coupure sûre
        // (HIGH 2) plutôt que de se fier à une fenêtre de taille fixe.
        $cutoff = doli2shopFindSafeMaskableCutoff($buffer);
        if ($cutoff > 0) {
            $outputWriter($lineMasker(substr($buffer, 0, $cutoff)));
        }
        $carry = substr($buffer, $cutoff);

        if (strlen($carry) > $maxCarrySize) {
            // Garde-fou de MÉMOIRE (pas de masquage) : un fragment qui ne se termine jamais ne
            // doit pas faire croître la mémoire indéfiniment — fail-closed, masqué et vidé de
            // force plutôt que de continuer à grossir.
            $outputWriter($lineMasker($carry));
            $carry = '';
        }
    }

    if ($carry !== '') {
        if ($inPemBlock) {
            // Re-review 3 couches (troisième passe, MEDIUM 1) : fin de flux alors qu'une
            // amorce/continuation du marqueur END restait en attente — fail-closed, comme
            // n'importe quelle autre ligne de corps PEM jamais confirmée (le doute profite au
            // secret, jamais à la lisibilité).
            $outputWriter(doli2shopPemBlockMarker(false));
        } else {
            // Fin de flux : plus rien à attendre, ce qui restait en attente est maintenant
            // définitif — masqué normalement (motif réellement complet, ou simple texte anodin).
            $outputWriter($lineMasker($carry));
        }
    }

    if ($readError) {
        $outputWriter(
            "\n[doli2shop] ERREUR : lecture du journal du module interrompue de façon anormale — "
            . "le contenu ci-dessus est TRONQUÉ par rapport au fichier d'origine.\n"
        );
    }

    fclose($handle);

    return $readError ? 'read_error' : 'ok';
}

// ============================================================================
// Story secret-app-affiche-en-clair-setup — masquage des 3 credentials Shopify affichés en clair
// dans admin/setup.php (DOLI2SHOP_ACCESS_TOKEN / DOLI2SHOP_API_KEY / DOLI2SHOP_API_SECRET_KEY),
// pour les 2 modes (OAuth connecté / manuel). Source unique de vérité (nom de champ HTML → nom de
// constante Dolibarr → libellé/aide de traduction), utilisée à la fois par admin/setup.php (rendu)
// et par le garde-fou de CLASSE de test/unit/SetupCredentialFieldsNeverExposedGuardTest.php (AC10)
// — un 4ᵉ champ credential ajouté un jour à cette liste est automatiquement couvert par le rendu
// masqué et par le garde-fou, sans qu'aucun des deux n'ait à être retouché à la main.
// ============================================================================

/**
 * Définition des 3 champs credential Shopify affichés dans l'onglet `settings` de
 * `admin/setup.php` : nom de champ HTML (`name="..."`) => nom de constante Dolibarr, clé de
 * traduction du libellé, clé de traduction de l'aide. Story secret-app-affiche-en-clair-setup.
 *
 * @return array<string,array{const:string,label:string,help:string}>
 * @since  2.6.0
 */
function doli2shopSetupCredentialFieldDefinitions(): array
{
    return array(
        'shopify_access_token' => array(
            'const' => 'DOLI2SHOP_ACCESS_TOKEN',
            'label' => 'ShopifyAccessToken',
            'help'  => 'ShopifyAccessTokenHelp',
        ),
        'shopify_api_key' => array(
            'const' => 'DOLI2SHOP_API_KEY',
            'label' => 'ShopifyApiKey',
            'help'  => 'ShopifyApiKeyHelp',
        ),
        'shopify_api_secret_key' => array(
            'const' => 'DOLI2SHOP_API_SECRET_KEY',
            'label' => 'ShopifyApiSecretKey',
            'help'  => 'ShopifyApiSecretKeyHelp',
        ),
    );
}

/**
 * Un credential Shopify (constante Dolibarr) est-il configuré (valeur non vide) ? **Seul point du
 * module, dans `admin/` et `ajax/`, autorisé à lire la valeur RÉELLE d'une constante sensible via
 * `getDolGlobalString()`** — cf. re-review 3 couches (HIGH AC10) de la story
 * secret-app-affiche-en-clair-setup : `admin/setup.php` ne doit plus JAMAIS appeler
 * `getDolGlobalString()` lui-même sur `DOLI2SHOP_ACCESS_TOKEN`/`DOLI2SHOP_API_KEY`/
 * `DOLI2SHOP_API_SECRET_KEY` (ou tout futur credential) — seulement cette fonction, qui ne
 * renvoie JAMAIS la valeur elle-même, uniquement un booléen. C'est ce qui rend le rendu de
 * `admin/setup.php` structurellement incapable de fuiter une valeur : ELLE NE LA REÇOIT JAMAIS,
 * pas seulement « elle choisit de ne pas l'afficher » (propriété plus forte qu'une discipline de
 * code — cf. `test/unit/SetupCredentialFieldsNeverExposedGuardTest.php`, garde-fou par PROPRIÉTÉ
 * plutôt que par forme syntaxique, qui verrouille cette liste blanche).
 *
 * @param  string $constName Nom de la constante Dolibarr (ex. `DOLI2SHOP_ACCESS_TOKEN`)
 * @return bool true si une valeur non vide est actuellement enregistrée
 * @since  2.6.0
 */
function doli2shopCredentialIsConfigured(string $constName): bool
{
    return getDolGlobalString($constName) !== '';
}

/**
 * `trim()` étendu aux espaces UNICODE que la fonction native PHP `trim()` ne retire PAS (elle ne
 * connaît que l'ASCII : ` \t\n\r\0\x0B`). Re-review 3 couches (MEDIUM, 2ᵉ passe) : un secret
 * copié-collé depuis certaines sources (PDF, page web, certains éditeurs) peut porter un espace
 * INSÉCABLE (U+00A0), un espace tabulaire de chiffre (U+2007), un espace fine insécable (U+202F)
 * ou une marque d'ordre d'octets/BOM résiduelle (U+FEFF) en tête ou en fin de valeur — visuellement
 * indiscernable d'un espace ordinaire, mais qu'un `trim()` classique laisse en place, avec le même
 * risque qu'un espace ASCII non retiré (constante enregistrée avec un caractère parasite,
 * authentification Shopify cassée silencieusement au prochain appel API).
 *
 * @param  string $value Valeur à nettoyer
 * @return string Valeur sans espace (ASCII ou Unicode listé ci-dessus) de bord
 * @since  2.6.0
 */
function doli2shopTrimUnicodeWhitespace(string $value): string
{
    $trimmed = preg_replace('/^[\s\x{00A0}\x{2007}\x{202F}\x{FEFF}]+|[\s\x{00A0}\x{2007}\x{202F}\x{FEFF}]+$/u', '', $value);
    return $trimmed === null ? $value : $trimmed;
}

/**
 * Calcule, à partir des valeurs brutes POSTées pour les 3 champs credential Shopify, le
 * sous-ensemble à fusionner dans `$values` (`admin/setup.php`, action `updateConfig`) — RÈGLE :
 * un champ POST vide (ou ne contenant QUE des espaces, `trim()`é) signifie « ne pas y toucher »,
 * JAMAIS « écraser par une chaîne vide ». `ConfigurationMigrator::saveConfigurationValue()` force
 * l'écriture même pour une valeur vide (`DELETE` puis réinsertion, cf. constat de la story) : c'est
 * l'OMISSION de la clé, pas un test sur sa valeur, qui protège le secret déjà en base (Task 2,
 * décision n°5, AC2/AC3).
 *
 * Re-review 3 couches (MEDIUM) : la valeur retenue est elle-même `trim()`ée avant d'être renvoyée
 * — un secret collé avec un espace ou un retour à la ligne parasite (copier-coller depuis un
 * terminal, un fichier `.env`, ou un champ de formulaire tiers) ne doit pas être enregistré tel
 * quel, ce qui casserait silencieusement l'authentification Shopify au prochain appel API.
 *
 * Fonction PURE, extraite pour rester testable sans démarrer `admin/setup.php` (contexte admin
 * Dolibarr complet non disponible en test unitaire, cf. décision de conception n°8).
 *
 * @param  array<string,string> $postValues Valeurs brutes GETPOST() par nom de champ (les clés de
 *                                           `doli2shopSetupCredentialFieldDefinitions()`)
 * @return array<string,string> Sous-ensemble TRIMMÉ à fusionner dans `$values` — les clés omises
 *                               signifient « ne pas toucher à la constante existante »
 * @since  2.6.0
 */
function doli2shopFilterNonEmptyCredentialPostValues(array $postValues): array
{
    $result = array();
    foreach (doli2shopSetupCredentialFieldDefinitions() as $fieldName => $def) {
        $posted = doli2shopTrimUnicodeWhitespace((string) ($postValues[$fieldName] ?? ''));
        if ($posted !== '') {
            $result[$fieldName] = $posted;
        }
    }
    return $result;
}

/**
 * Valide, PAR CHAMP et INDÉPENDAMMENT pour chacun des 3 credentials Shopify, la règle de
 * remplacement (Task 3, décision n°6 amendée Validate 29/09, AC6/AC6bis) : pour CHAQUE champ,
 * (valeur déjà en base) OU (POST non vide, hors espaces, pour ce champ précis) est requis — sinon
 * ce champ est manquant. **JAMAIS un OR global sur les 3** : une lecture « au moins un des 3
 * existe déjà en base » laisserait tourner indéfiniment une configuration avec 2 des 3 credentials
 * jamais renseignés dès qu'un seul a reçu une valeur un jour (cf. correction Validate 29/09 dans
 * la décision de conception n°6 de la story). Ne s'applique qu'à la boutique par défaut / aucune
 * boutique (l'appelant conditionne l'appel, comme pour `shopify_location_id`) — une boutique
 * secondaire n'écrit de toute façon jamais ces constantes globales (garde-fou existant,
 * `admin/setup.php` ~:1137-1149).
 *
 * Re-review 3 couches (HIGH AC10) : ce paramètre est désormais un tableau de BOOLÉENS
 * (déjà-configuré ou non), jamais la valeur réelle — construit par l'appelant via
 * `doli2shopCredentialIsConfigured()`, seule fonction autorisée à lire la valeur. Re-review
 * (MEDIUM) : le test de vacuité du POST est `trim()`é, symétrique à
 * `doli2shopFilterNonEmptyCredentialPostValues()` (une valeur postée composée uniquement
 * d'espaces doit être traitée comme vide, pas comme une soumission valide).
 *
 * @param  array<string,bool>   $currentDbConfigured Par nom de CONSTANTE, `true` si une valeur non
 *                                                    vide est déjà enregistrée (résultat de
 *                                                    `doli2shopCredentialIsConfigured()`)
 * @param  array<string,string> $postValues          Valeurs brutes GETPOST() par nom de champ
 * @return string[] Noms des champs (clés HTML) encore manquants — vide = validation réussie
 * @since  2.6.0
 */
function doli2shopValidateCredentialReplacement(array $currentDbConfigured, array $postValues): array
{
    $missingFields = array();
    foreach (doli2shopSetupCredentialFieldDefinitions() as $fieldName => $def) {
        $alreadyInDb = !empty($currentDbConfigured[$def['const']]);
        $postedNow = doli2shopTrimUnicodeWhitespace((string) ($postValues[$fieldName] ?? '')) !== '';
        if (!$alreadyInDb && !$postedNow) {
            $missingFields[] = $fieldName;
        }
    }
    return $missingFields;
}

/**
 * Rend UNE ligne `<tr>` de champ credential Shopify (statut Configuré/Non configuré + champ de
 * saisie VIDE + aide), sans jamais recevoir la valeur réelle de la constante. Story
 * secret-app-affiche-en-clair-setup (AC1, AC10).
 *
 * Re-review 3 couches (HIGH AC10) : cette fonction ne prend plus la valeur réelle en paramètre du
 * tout (elle prenait auparavant `string $currentValue`, dont elle prouvait par test ne jamais la
 * réinjecter — mais un test d'ABSENCE de fuite reste contournable par une forme syntaxique non
 * anticipée). Recevoir directement un `bool $isConfigured` rend la fuite structurellement
 * IMPOSSIBLE plutôt que seulement testée absente : cette fonction ne PEUT PAS imprimer une valeur
 * qu'elle n'a jamais reçue. `doli2shopRenderCredentialFieldsBlock()` ci-dessous est l'unique
 * appelant, et lui seul calcule ce booléen via `doli2shopCredentialIsConfigured()`.
 *
 * Motif d'exposition refermé par cette fonction (cf. constat de la story) : les 2 modes de
 * `admin/setup.php` (OAuth connecté et manuel) affichaient chacun la valeur réelle — le premier en
 * `<input type="hidden">` (tout aussi exposé côté HTML source qu'un champ visible), le second en
 * `value="..."` visible. Les 2 branches appellent désormais cette même fonction.
 *
 * Re-review (LOW) : `$rowClass` restaure l'alternance pair/impair (ou `oddeven`) du rendu
 * d'origine, que l'appelant choisit selon le contexte (mode manuel : pair/impair alternés comme
 * avant ; mode OAuth connecté : `oddeven`, comme le reste de cette branche).
 *
 * @param  object $langs       Objet Translate ($langs->trans())
 * @param  string $fieldName   Nom du champ HTML (attribut `name`)
 * @param  bool   $isConfigured Statut déjà calculé par l'appelant (jamais la valeur elle-même)
 * @param  string $labelKey    Clé de traduction du libellé de la ligne
 * @param  string $helpKey     Clé de traduction de l'aide (tooltip du champ)
 * @param  string $rowClass    Classe CSS de la ligne (`pair`/`impair`/`oddeven`)
 * @return string HTML de la ligne `<tr>` complète (2 colonnes : libellé, statut + champ + aide)
 * @since  2.6.0
 */
function doli2shopRenderCredentialFieldRow($langs, string $fieldName, bool $isConfigured, string $labelKey, string $helpKey, string $rowClass = 'oddeven'): string
{
    $statusBadge = $isConfigured
        ? '<span class="badge badge-status4">' . $langs->trans('Configured') . '</span>'
        : '<span class="badge badge-status8">' . $langs->trans('NotConfigured') . '</span>';

    $html = '<tr class="' . dol_escape_htmltag($rowClass) . '">';
    $html .= '<td class="titlefieldcreate">' . $langs->trans($labelKey) . '</td>';
    $html .= '<td>';
    $html .= $statusBadge . '<br>';
    $html .= '<input type="text" name="' . dol_escape_htmltag($fieldName) . '" value="" size="40" autocomplete="off" placeholder="' . dol_escape_htmltag($langs->trans('LeaveEmptyToKeep')) . '">';
    $html .= ' <span class="help-icon" title="' . dol_escape_htmltag($langs->trans($helpKey)) . '">?</span>';
    $html .= '</td>';
    $html .= '</tr>';

    return $html;
}

/**
 * Rend les 3 lignes credential Shopify (`doli2shopSetupCredentialFieldDefinitions()`), en lisant
 * le statut de chaque constante Dolibarr via `doli2shopCredentialIsConfigured()` — jamais sa
 * valeur réelle. Utilisée par les 2 branches (OAuth connecté / manuel) de `admin/setup.php`
 * (Task 1).
 *
 * Re-review (LOW) : `$rowClasses` permet à l'appelant de restaurer l'alternance pair/impair
 * exacte du rendu d'origine (3 classes, une par champ, dans l'ordre de
 * `doli2shopSetupCredentialFieldDefinitions()` ; `oddeven` par défaut si omis ou incomplet).
 *
 * Re-review (LOW) : `$secondaryStoreViewingDefaultCredentials`, quand `true`, ajoute sous le bloc
 * une ligne d'information (5 langues, clé `CredentialsBelongToDefaultStore`) rappelant que ces 3
 * credentials sont GLOBAUX — donc ceux de la boutique PAR DÉFAUT — même quand l'onglet est
 * consulté depuis le contexte d'une boutique secondaire (qui n'a et n'affiche jamais ses propres
 * credentials, cf. garde-fou `admin/setup.php` ~:1137-1149).
 *
 * @param  object   $langs                                  Objet Translate ($langs->trans())
 * @param  string[] $rowClasses                              Classes CSS des 3 lignes, dans l'ordre
 * @param  bool     $secondaryStoreViewingDefaultCredentials Ajoute la mention « boutique par défaut »
 * @return string HTML concaténé des 3 lignes `<tr>` (+ mention éventuelle)
 * @since  2.6.0
 */
function doli2shopRenderCredentialFieldsBlock($langs, array $rowClasses = array(), bool $secondaryStoreViewingDefaultCredentials = false): string
{
    $html = '';
    $i = 0;
    foreach (doli2shopSetupCredentialFieldDefinitions() as $fieldName => $def) {
        $rowClass = isset($rowClasses[$i]) ? (string) $rowClasses[$i] : 'oddeven';
        $html .= doli2shopRenderCredentialFieldRow(
            $langs,
            $fieldName,
            doli2shopCredentialIsConfigured($def['const']),
            $def['label'],
            $def['help'],
            $rowClass
        );
        $i++;
    }

    if ($secondaryStoreViewingDefaultCredentials) {
        $html .= '<tr class="oddeven">';
        $html .= '<td colspan="2" class="opacitymedium" style="font-style: italic;">';
        $html .= dol_escape_htmltag($langs->trans('CredentialsBelongToDefaultStore'));
        $html .= '</td>';
        $html .= '</tr>';
    }

    return $html;
}

/**
 * Contrôle de mise à jour (story webhooks-domaine-inconnu-rejete, 2.6.3) — LECTURE SEULE.
 *
 * Depuis la 2.6.3, un webhook dont le domaine ne correspond à aucune boutique configurée est
 * refusé. Cette fonction rapporte, pour l'entité :
 *  - `events` : les événements EN ATTENTE (status 0/3, et 4 « trop gros, à relire », vérifiés) dont le domaine (normalisé à la lecture) n'est
 *    celui d'aucune boutique connue (ils seront refusés au traitement) ;
 *  - `emptyDomainPending` : le nombre d'événements EN ATTENTE (status 0/3) sans domaine (NULL ou
 *    vide ; file d'avant 2.6.3) — traités sur le chemin historique (décision D-A) ;
 *  - `invalidStores` : les lignes `stores` dont le domaine, normalisé, n'a pas la forme
 *    `*.myshopify.com` ;
 *  - `constantWithoutStore` : la constante DOLI2SHOP_STORE_HOSTNAME est non vide mais aucune ligne
 *    `stores` ne porte ce domaine (décision D-B : elle reste acceptée sur le chemin historique) ;
 *  - `nothingConfigured` : `stores` vide ET constante vide (aucun webhook ne peut être accepté) ;
 *  - `constantInvalid` : constante non vide au format invalide (jamais reconnue) ;
 *  - `error` : une requête du contrôle a échoué (à journaliser, jamais ignoré).
 *
 * Boutiques connues : lignes `stores` de l'entité + constante historique non vide (D-B).
 * La comparaison se fait en PHP, PAS par un `NOT IN (SELECT ... FROM stores)` : `stores` est créée
 * en utf8mb4_unicode_ci, `webhook_events` prend la collation par défaut de la base, et la comparaison
 * croisée lève « Illegal mix of collations » sur MySQL 8+. Limite : `purgeOldEvents()` supprime les
 * événements traités après 48 h, le contrôle ne voit que la fenêtre récente.
 *
 * @param  DoliDB $db     Connexion base de données
 * @param  int    $entity Entité
 * @return array{error: bool, events: array, invalidStores: array, emptyDomainPending: int, constantWithoutStore: bool, nothingConfigured: bool, constantInvalid: bool}
 * @since  2.6.3
 */
function doli2shopFindUnconfiguredWebhookDomains($db, $entity)
{
    $result = array(
        'error' => false, 'events' => array(), 'invalidStores' => array(), 'emptyDomainPending' => 0,
        'constantWithoutStore' => false, 'nothingConfigured' => false, 'constantInvalid' => false,
    );
    $entity = (int) $entity;

    // 1. Boutiques de l'entité (domaines normalisés) et constante historique.
    $knownDomains = array();
    $resStores = $db->query('SELECT shop_domain FROM ' . MAIN_DB_PREFIX . 'doli2shop_stores WHERE entity = ' . $entity);
    if (!$resStores) {
        $result['error'] = true;
        return $result;
    }
    $storeRows = 0;
    while ($obj = $db->fetch_object($resStores)) {
        $storeRows++;
        $stripped = doli2shopStripShopDomain($obj->shop_domain);
        $knownDomains[$stripped] = true;
        if (doli2shopNormalizeShopDomain($obj->shop_domain) === false) {
            $result['invalidStores'][] = $stripped;
        }
    }
    $db->free($resStores);

    $constant = doli2shopStripShopDomain(getDolGlobalString('DOLI2SHOP_STORE_HOSTNAME', ''));
    if ($constant !== '') {
        if (doli2shopNormalizeShopDomain($constant) === false) {
            $result['constantInvalid'] = true;
        }
        if (!isset($knownDomains[$constant])) {
            $result['constantWithoutStore'] = true;
        }
        $knownDomains[$constant] = true;
    } elseif ($storeRows === 0) {
        $result['nothingConfigured'] = true;
    }

    // 2. Événements vérifiés de l'entité, regroupés par domaine, comparés en PHP (normalisés).
    $sql = 'SELECT e.shop_domain, COUNT(*) AS nb, MIN(e.date_reception) AS premier, MAX(e.date_reception) AS dernier';
    $sql .= ' FROM ' . MAIN_DB_PREFIX . 'doli2shop_webhook_events e';
    $sql .= ' WHERE e.entity = ' . $entity . ' AND e.verified = 1 AND e.shop_domain IS NOT NULL';
    // seuls les événements encore à traiter seront refusés ; 4 = « trop gros, à relire » (2.6.3), repris par processEvent()
    // donc refusé de la même façon quand le domaine n'est celui d'aucune boutique
    $sql .= ' AND e.status IN (0, 3, 4)';
    $sql .= ' GROUP BY e.shop_domain ORDER BY nb DESC';

    $resEvents = $db->query($sql);
    if (!$resEvents) {
        $result['error'] = true;
        return $result;
    }
    while ($obj = $db->fetch_object($resEvents)) {
        $strippedEvent = doli2shopStripShopDomain($obj->shop_domain);
        if ($strippedEvent === '' || isset($knownDomains[$strippedEvent])) {
            continue; // vide : compté plus bas ; connu : rien à signaler
        }
        $result['events'][] = array(
            'shop_domain' => (string) $obj->shop_domain,
            'nb' => (int) $obj->nb,
            'premier' => $obj->premier,
            'dernier' => $obj->dernier,
        );
    }
    $db->free($resEvents);

    // 3. Événements en attente SANS domaine (NULL ou vide) : file d'avant 2.6.3, chemin historique.
    $sqlEmpty = 'SELECT COUNT(*) AS nb FROM ' . MAIN_DB_PREFIX . 'doli2shop_webhook_events';
    $sqlEmpty .= ' WHERE entity = ' . $entity . ' AND status IN (0, 3)';
    $sqlEmpty .= " AND (shop_domain IS NULL OR TRIM(shop_domain) = '')";
    $resEmpty = $db->query($sqlEmpty);
    if (!$resEmpty) {
        $result['error'] = true;
        return $result;
    }
    $objEmpty = $db->fetch_object($resEmpty);
    $result['emptyDomainPending'] = $objEmpty ? (int) $objEmpty->nb : 0;
    $db->free($resEmpty);

    return $result;
}

/**
 * Neutralise une valeur non fiable (en-tête HTTP de webhook, méthode HTTP) avant de l'écrire dans
 * un journal (story webhooks-hmac-avant-utilisateur-taille-debit, 2.6.3, MEDIUM-5 : défense en
 * profondeur contre l'injection de lignes). Le cœur n'assainit pas le message (mod_syslog_file::export()
 * écrit `$content['message']` tel quel).
 *
 * - UTF-8 valide : tout caractère de contrôle (`\p{Cc}`, dont C0, DEL et C1), de format (`\p{Cf}`,
 *   ex. U+200B, U+202E) et les séparateurs de ligne U+2028 / U+2029 deviennent `_` ;
 * - chaîne qui n'est PAS de l'UTF-8 valide : tout octet hors `[\x20-\x7E]` devient `_` ;
 * - la longueur est bornée à `$max` octets SANS couper un caractère multioctet (mb_strcut si disponible,
 *   sinon repli), avec la marque `...[truncated]` si la valeur est coupée ;
 * - une valeur non scalaire (tableau, objet) donne une chaîne vide.
 * Fonction pure : aucun accès base, aucune sortie.
 *
 * @param  mixed $value Valeur brute
 * @param  int   $max   Longueur maximale conservée, en octets (défaut 200)
 * @return string       Valeur sûre pour un journal
 * @since  2.6.3
 */
function doli2shopNeutralizeForLog($value, $max = 200)
{
    if (!is_scalar($value) && $value !== null) {
        return '';
    }
    $string = (string) $value;
    $valid = (bool) preg_match('//u', $string);
    $truncated = false;
    $max = (int) $max;
    if ($max > 0 && strlen($string) > $max) {
        if ($valid && function_exists('mb_strcut')) {
            $string = mb_strcut($string, 0, $max, 'UTF-8');
        } else {
            $string = substr($string, 0, $max);
            // Repli : retirer les octets d'un caractère multioctet coupé en son milieu
            while ($valid && $string !== '' && !preg_match('//u', $string)) {
                $string = substr($string, 0, -1);
            }
        }
        $truncated = true;
    }
    if ($valid) {
        $clean = preg_replace('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', '_', $string);
    } else {
        $clean = preg_replace('/[^\x20-\x7E]/', '_', $string);
    }
    return (string) $clean . ($truncated ? '...[truncated]' : '');
}

/**
 * Plafond de taille du corps d'un webhook, en octets (story webhooks-hmac-avant-utilisateur-taille-debit,
 * 2.6.3). Constante DOLI2SHOP_WEBHOOK_MAX_BODY_BYTES (décision du mainteneur du 17/10/2026) :
 * absente = 10 Mio (10485760) ; `0` = désactivé ; une valeur de 1 à 65535, ou non numérique
 * (« 2M », « 2 097 152 », espaces, négative…), retombe sur 10 Mio avec un LOG_WARNING ; au-dessus de
 * 1 Gio elle est ramenée à 1 Gio (évite le TypeError de `stream_get_contents($stream, $cap + 1)` avec
 * PHP_INT_MAX), avec un LOG_WARNING. ⚠️ Lue AVANT la résolution d'entité (le 413 précède la lecture du
 * corps) : c'est donc un réglage d'INSTANCE, lu sur l'entité courante du point d'entrée (à poser sur
 * l'entité 1 ou « toutes entités »), jamais sur l'entité d'une boutique.
 *
 * @return int Plafond en octets (0 = pas de plafond)
 * @since  2.6.3
 */
function doli2shopWebhookMaxBodyBytes()
{
    $default = 10485760;
    $ceiling = 1073741824;
    $raw = getDolGlobalString('DOLI2SHOP_WEBHOOK_MAX_BODY_BYTES', '');
    if ($raw === '') {
        return $default;
    }
    if (!ctype_digit($raw)) {
        dol_syslog('doli2shopWebhookMaxBodyBytes - DOLI2SHOP_WEBHOOK_MAX_BODY_BYTES not a plain integer (' . doli2shopNeutralizeForLog($raw, 40) . '), default ' . $default . ' used', LOG_WARNING);
        return $default;
    }
    $value = strlen($raw) > 12 ? PHP_INT_MAX : (int) $raw;
    if ($value === 0) {
        return 0;
    }
    if ($value < 65536) {
        dol_syslog('doli2shopWebhookMaxBodyBytes - DOLI2SHOP_WEBHOOK_MAX_BODY_BYTES below 65536 (' . $value . '), default ' . $default . ' used', LOG_WARNING);
        return $default;
    }
    if ($value > $ceiling) {
        dol_syslog('doli2shopWebhookMaxBodyBytes - DOLI2SHOP_WEBHOOK_MAX_BODY_BYTES above 1 GiB, capped to ' . $ceiling, LOG_WARNING);
        return $ceiling;
    }
    return $value;
}

/**
 * Marges du contrôle de taille de requête des webhooks face à `max_allowed_packet` (story
 * webhooks-plafond-aligne-max-allowed-packet, 2.6.3). Seuil de lecture : en dessous (256 Kio), `receive()`
 * ne lit jamais la variable serveur (coût courant nul) ; 256 Kio et non 1 Mio pour couvrir aussi une
 * limite serveur de 1 Mio (MariaDB < 10.2.4, hors plage mais encore rencontrée). Marge de trame : un octet
 * de moins que la limite est accepté, ceux de la trame réseau sont réservés. Surcoût de requête : texte
 * fixe de l'INSERT et en-têtes échappés, pris en compte dans la capacité statique. Plus petit défaut de la
 * plage déclarée (MySQL 5.7 : 4 Mio) : au-dessus, une limite illisible ne permet plus de tenter l'INSERT
 * (un échec journaliserait la requête entière, corps compris, dans dolibarr.log).
 */
if (!defined('DOLI2SHOP_WEBHOOK_PACKET_READ_THRESHOLD')) {
    define('DOLI2SHOP_WEBHOOK_PACKET_READ_THRESHOLD', 262144);
}
if (!defined('DOLI2SHOP_WEBHOOK_PACKET_SMALLEST_DEFAULT')) {
    define('DOLI2SHOP_WEBHOOK_PACKET_SMALLEST_DEFAULT', 4194304);
}
if (!defined('DOLI2SHOP_WEBHOOK_PACKET_FRAME_MARGIN')) {
    define('DOLI2SHOP_WEBHOOK_PACKET_FRAME_MARGIN', 1024);
}
if (!defined('DOLI2SHOP_WEBHOOK_PACKET_INSERT_OVERHEAD')) {
    define('DOLI2SHOP_WEBHOOK_PACKET_INSERT_OVERHEAD', 16384);
}

/**
 * Valeur réelle de `@@max_allowed_packet` du serveur, en octets (une requête sans accès table, ~24 µs
 * mesurées). Jamais d'exception : toute anomalie (requête en échec, droits, SGBD inconnu, valeur non
 * numérique ou <= 0) donne `false` et l'appelant se replie sur le comportement d'avant.
 *
 * @param  object $db Handler base
 * @return int|false  Octets, ou false si illisible
 * @since  2.6.3
 */
function doli2shopDbMaxAllowedPacket($db)
{
    try {
        $resql = $db->query('SELECT @@max_allowed_packet AS doli2shop_mapp');
        if (!$resql) {
            return false;
        }
        $row = $db->fetch_object($resql);
        if (method_exists($db, 'free')) {
            $db->free($resql);
        }
        if (!is_object($row) || !isset($row->doli2shop_mapp)) {
            return false;
        }
        $raw = (string) $row->doli2shop_mapp;
        if (!ctype_digit($raw) || strlen($raw) > 15) {
            return false;
        }
        $value = (int) $raw;
        return $value > 0 ? $value : false;
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * Seconde voie de lecture de `max_allowed_packet` (`SHOW VARIABLES LIKE 'max_allowed_packet'`), tentée
 * quand `doli2shopDbMaxAllowedPacket()` échoue : un compte ou un proxy qui refuse `SELECT @@variable`
 * accepte parfois `SHOW VARIABLES`. Même validation stricte, jamais d'exception.
 *
 * @param  object $db Connexion Dolibarr
 * @return int|false  Octets (> 0), ou false si illisible
 * @since  2.6.3
 */
function doli2shopDbMaxAllowedPacketViaShow($db)
{
    try {
        $resql = $db->query("SHOW VARIABLES LIKE 'max_allowed_packet'");
        if (!$resql) {
            return false;
        }
        $row = $db->fetch_object($resql);
        if (method_exists($db, 'free')) {
            $db->free($resql);
        }
        if (!is_object($row) || !isset($row->Value)) {
            return false;
        }
        $raw = (string) $row->Value;
        if (!ctype_digit($raw) || strlen($raw) > 15) {
            return false;
        }
        $value = (int) $raw;
        return $value > 0 ? $value : false;
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * Valeur de `max_allowed_packet` préconisée : la plus petite puissance de 2 de Mio (4, 8, 16, 32…)
 * supérieure ou égale à `$needed`, plancher 4 Mio, plafond 1 Gio (maximum de la variable). Fonction pure.
 *
 * @param  int|float $needed Octets nécessaires
 * @return int               Octets préconisés
 * @since  2.6.3
 */
function doli2shopWebhookRecommendedPacketBytes($needed)
{
    $mib = 1048576;
    $value = 4 * $mib;
    $ceiling = 1024 * $mib;
    while ($value < $needed && $value < $ceiling) {
        $value *= 2;
    }
    return $value;
}

/**
 * Texte de préconisation du journal (valeur actuelle, valeur préconisée, constante, deux remèdes).
 * Fonction pure ; n'embarque ni valeur d'en-tête ni fragment du corps. `$currentPacket` null = illisible
 * (connexion coupée par le serveur après le refus).
 *
 * @param  int|null $currentPacket `@@max_allowed_packet` actuel, octets, ou null
 * @param  int      $needed        Octets de requête à absorber
 * @param  int      $bodyCap       Constante DOLI2SHOP_WEBHOOK_MAX_BODY_BYTES effective (0 = désactivée)
 * @return string
 * @since  2.6.3
 */
function doli2shopWebhookPacketAdvice($currentPacket, $needed, $bodyCap)
{
    $mib = 1048576;
    // La requête est acceptée si elle tient dans `max_allowed_packet - marge de trame` : la marge compte.
    $recommended = doli2shopWebhookRecommendedPacketBytes($needed + DOLI2SHOP_WEBHOOK_PACKET_FRAME_MARGIN);
    $text = 'max_allowed_packet actuel = ';
    if ($currentPacket === null) {
        $text .= 'illisible (lecture impossible ou connexion coupée par le serveur)';
    } else {
        $text .= (int) $currentPacket . ' octets (' . round($currentPacket / $mib, 1) . ' Mio)';
    }
    $text .= ' ; requête à absorber = ' . (int) $needed . ' octets';
    $text .= ' ; valeur préconisée : max_allowed_packet = ' . (int) ($recommended / $mib) . 'M';
    $text .= ' (section [mysqld] du my.cnf, ou SET GLOBAL max_allowed_packet puis persistance ; effet sur les nouvelles connexions)';
    $text .= ' ; plafond du module DOLI2SHOP_WEBHOOK_MAX_BODY_BYTES = ' . (int) $bodyCap;
    if ($currentPacket !== null) {
        // La requête accepte `max_allowed_packet - marge de trame` : la marge se retranche aussi ici (corps de guillemets : x2).
        $safe = (int) floor(($currentPacket - DOLI2SHOP_WEBHOOK_PACKET_INSERT_OVERHEAD - DOLI2SHOP_WEBHOOK_PACKET_FRAME_MARGIN) / 2);
        $text .= ' ; ou abaisser cette constante à ' . max(0, $safe) . ' octets au plus';
    } else {
        $text .= ' ; ou abaisser cette constante';
    }
    return $text;
}

/**
 * Mémoire du PROCESSUS PHP pour l'avertissement périodique : relais quand l'écriture de la constante
 * échoue (connexion coupée après un errno 1153, panne SQL). Ne survit pas à la requête : entre deux
 * requêtes, un échec d'écriture répété donne une ligne par requête (limite assumée, documentée dans la
 * story). `$reset` vide la mémoire (tests).
 *
 * @param  string|null $name  Nom de constante, ou null pour seulement réinitialiser
 * @param  int|null    $value Horodatage à mémoriser, ou null pour lire
 * @param  bool        $reset Vider toute la mémoire
 * @return int                Dernier horodatage mémorisé pour ce nom (0 = aucun)
 * @since  2.6.3
 */
function doli2shopWebhookPacketWarnMemory($name = null, $value = null, $reset = false)
{
    static $memory = array();
    if ($reset) {
        $memory = array();
    }
    if ($name === null) {
        return 0;
    }
    if ($value !== null) {
        $memory[$name] = (int) $value;
    }
    return isset($memory[$name]) ? $memory[$name] : 0;
}

/**
 * Primitive générique « au plus une ligne par période » : horodatage en constante (entité donnée),
 * écrit AVANT la ligne de journal ; `$conf->global` est mis à jour dans le processus. Échec d'écriture
 * (retour <= 0 ou exception) : horodatage mémorisé dans la variable statique du processus
 * (doli2shopWebhookPacketWarnMemory) et on autorise quand même ; jamais d'exception, aucune sortie.
 * Un horodatage dans le futur (horloge reculée) n'étouffe pas l'alerte. Course entre deux requêtes
 * simultanées : au pire deux lignes (seuil souple).
 *
 * @param  object   $db     Handler base
 * @param  string   $name   Nom de la constante d'horodatage
 * @param  int      $period Période en secondes
 * @param  int      $entity Entité de la constante (0 = toutes ; la clé mémoire en tient compte)
 * @param  int|null $now    Horloge injectable (tests) ; null = time()
 * @return bool             true : écrire la ligne maintenant
 * @since  2.6.3
 */
function doli2shopWarnOncePerPeriod($db, $name, $period, $entity = 0, $now = null)
{
    global $conf;
    $now = ($now === null) ? time() : (int) $now;
    $entity = (int) $entity;
    $memoryKey = ($entity === 0) ? $name : $name . '@' . $entity;
    try {
        $last = max(getDolGlobalInt($name, 0), doli2shopWebhookPacketWarnMemory($memoryKey));
        if ($last > 0 && $now >= $last && ($now - $last) < (int) $period) {
            return false;
        }
        $written = 0;
        try {
            $written = dolibarr_set_const($db, $name, (string) $now, 'entier', 0, '', $entity);
        } catch (\Throwable $e) {
            $written = 0;
        }
        if ($written > 0) {
            if (isset($conf->global) && is_object($conf->global)) {
                $conf->global->$name = (string) $now;
            }
        } else {
            doli2shopWebhookPacketWarnMemory($memoryKey, $now);
        }
    } catch (\Throwable $e) {
        // jamais bloquant : la ligne est écrite quand même
    }
    return true;
}

/**
 * Autorise l'émission d'une ligne d'avertissement « au plus une fois par période, par cause, par
 * instance » (un jour ; une semaine pour `static_possible`). Constante en ENTITÉ 0 (le serveur est
 * unique : un avertissement par instance). Délègue à doli2shopWarnOncePerPeriod().
 *
 * @param  object   $db    Handler base
 * @param  string   $cause 'refusal' (refus constaté), 'static' (contrôle cron, échec certain), 'static_possible'
 *                         (contrôle cron, échec possible, hebdomadaire), 'read' (lecture en échec), 'oversize_unidentified'
 *                         (ligne trop grosse sans objet identifiable, dead-letter) ou 'oversize_expired' (ligne trop
 *                         grosse jamais reprise, expirée) ou 'oversize_column_missing' (colonne `object_gid` absente, module non réactivé) —
 *                         story webhooks-413-trop-gros-reprise ; 'supplementary_stripped' (caractères sur 4 octets retirés faute de base utf8mb4)
 * @param  int|null $now   Horloge injectable (tests) ; null = time()
 * @return bool            true : écrire la ligne maintenant
 * @since  2.6.3
 */
function doli2shopWebhookPacketWarnOncePerDay($db, $cause, $now = null)
{
    if (!in_array($cause, array('refusal', 'static', 'static_possible', 'read', 'oversize_unidentified', 'oversize_expired', 'oversize_column_missing', 'supplementary_stripped'), true)) {
        return true;
    }
    $period = ($cause === 'static_possible') ? 604800 : 86400;
    return doli2shopWarnOncePerPeriod($db, 'DOLI2SHOP_WEBHOOK_PACKET_WARNED_' . strtoupper($cause), $period, 0, $now);
}

/**
 * La colonne `object_gid` de `llx_doli2shop_webhook_events` existe-t-elle ? (story webhooks-413-trop-gros-reprise, 2.6.3)
 *
 * Les fichiers du module peuvent être déposés SANS réactiver le module, donc sans la migration `2.6.3b_2.6.3c` : toute
 * requête qui nomme `object_gid` échouerait alors, et avec elle la récupération des événements bloqués, la sélection de
 * la file et le rejeu. Cette sonde (`information_schema`, jamais `SHOW COLUMNS`) isole TOUT accès à la colonne : absente,
 * les requêtes historiques tournent à l'identique de 2.6.2 et le chemin « trop gros » retombe sur le 413 d'avant.
 *
 * Mémorisée pour la durée de la requête PHP (variable statique, par handler) : un seul accès à `information_schema` par requête.
 * Seul un résultat DÉFINITIF est mémorisé ; si la sonde elle-même échoue (panne SQL), la colonne est supposée présente
 * (comportement de la version courante) et la sonde sera retentée au prochain appel.
 *
 * @param  object $db    Handler base
 * @param  bool   $reset true : oublie la valeur mémorisée (tests) et rend true
 * @return bool          true : colonne présente (ou sonde impossible) ; false : colonne absente
 * @since  2.6.3
 */
function doli2shopWebhookEventsHasObjectGid($db, $reset = false)
{
    // Mémorisé PAR HANDLER : une connexion neuve (filet errno de receive()) est sondée à son tour, et un autre handler (autre
    // base, test) ne reçoit jamais la valeur d'un précédent. Le handler est conservé (référence) pour que son identité ne soit
    // jamais réattribuée à un autre objet.
    static $memo = null;
    if ($reset) {
        $memo = null;
        return true;
    }
    if (is_array($memo) && $memo['db'] === $db) {
        return $memo['value'];
    }
    $sql = "SELECT COUNT(*) AS nb FROM information_schema.COLUMNS";
    $sql .= " WHERE TABLE_SCHEMA = DATABASE()";
    $sql .= " AND TABLE_NAME = '" . $db->escape(MAIN_DB_PREFIX . 'doli2shop_webhook_events') . "'";
    $sql .= " AND COLUMN_NAME = 'object_gid'";
    $resql = $db->query($sql);
    if (!$resql) {
        return true;
    }
    $obj = $db->fetch_object($resql);
    if (method_exists($db, 'free')) {
        $db->free($resql);
    }
    if (!is_object($obj) || !isset($obj->nb)) {
        return true;
    }
    $memo = array('db' => $db, 'value' => ((int) $obj->nb) > 0);
    return $memo['value'];
}

/**
 * Autorise le LOG_ERR complet « compte technique des webhooks invalide » : au plus une fois par heure
 * et par ENTITÉ (constante DOLI2SHOP_TECH_USER_ERR_LAST, écrite seulement quand on émet). Les autres
 * occurrences doivent partir en LOG_DEBUG. Story 68-22 lot A.
 *
 * @param  object   $db     Handler base
 * @param  int      $entity Entité courante
 * @param  int|null $now    Horloge injectable (tests) ; null = time()
 * @return bool             true : émettre le LOG_ERR complet
 * @since  2.6.3
 */
function doli2shopTechUserErrOncePerHour($db, $entity, $now = null)
{
    return doli2shopWarnOncePerPeriod($db, 'DOLI2SHOP_TECH_USER_ERR_LAST', 3600, (int) $entity, $now);
}

/**
 * Seuil de limitation de débit par domaine authentifié, en événements par minute (story
 * webhooks-hmac-avant-utilisateur-taille-debit, 2.6.3). Constante
 * DOLI2SHOP_WEBHOOK_RATE_LIMIT_PER_MINUTE : absente ou `0` = DÉSACTIVÉE (défaut, décision du
 * 16/10/2026). Lue APRÈS la résolution d'entité (entité de la boutique émettrice : réglage PAR entité,
 * contrairement au plafond de taille). Le seuil est SOUPLE (comptage puis INSERT non atomiques) : à régler
 * bien au-dessus du pic légitime.
 *
 * @return int Seuil (0 = désactivée)
 * @since  2.6.3
 */
function doli2shopWebhookRateLimitPerMinute()
{
    $configured = getDolGlobalInt('DOLI2SHOP_WEBHOOK_RATE_LIMIT_PER_MINUTE', 0);
    return $configured < 0 ? 0 : $configured;
}

/**
 * Préfixes de sujets EXEMPTÉS de la limitation (décision du 17/10/2026, complétée le 11/11/2026) : jamais
 * refusés, jamais comptés. Commandes, conformité clients, désinstallation, effacement de boutique,
 * abonnements : un 429 retardé ou répété y coûte plus qu'un événement de produit.
 * Ajout du 11/11/2026 (story webhooks-limiteur-429-rejeu-tardif-stock) : `inventory_levels/`, qui REVIENT sur
 * l'exclusion volontaire du 17/10 pour le stock. Motif : le handler applique la valeur ABSOLUE `available` du
 * corps ; un 429 rejoué plus tard par Shopify écraserait un stock plus récent (stock Dolibarr faux, puis
 * renvoyé à Shopify). Contrepartie assumée : une rafale d'inventaire n'est ni comptée ni limitée (stockage et
 * traitement local seulement, aucun appel Shopify aujourd'hui) ; à rouvrir quand la relecture de `available`
 * (2.6.4) ajoutera un appel API par événement. Garde de classe : WebhookRateLimitTopicClassGuardTest.
 *
 * @return string[] Préfixes (terminés par `/`) et sujets exacts
 * @since  2.6.3
 */
function doli2shopWebhookRateLimitExemptTopics()
{
    return array('orders/', 'refunds/', 'customers/', 'app_subscriptions/', 'inventory_levels/', 'app/uninstalled', 'shop/redact');
}

/**
 * Forme NORMALISÉE d'un sujet pour la liste d'exemption : minuscules, espaces de tête et de queue retirés
 * (espace seul, comme le TRIM() de SQL). C'est la MÊME normalisation que le comptage SQL
 * (`LOWER(TRIM(topic))` dans doli2shopWebhookRateLimitExceeded()) : un sujet exempté du refus n'est donc
 * jamais compté, et inversement. Le sujet est stocké BRUT par receive() : seule la comparaison normalise.
 *
 * @param  mixed $topic Sujet (X-Shopify-Topic)
 * @return string
 * @since  2.6.3
 */
function doli2shopWebhookNormalizeTopic($topic)
{
    return strtolower(trim((string) $topic, ' '));
}

/**
 * Ce sujet est-il exempté de la limitation de débit ?
 *
 * ⚠️ L'en-tête X-Shopify-Topic n'est PAS signé (comme X-Shopify-Shop-Domain) : seul le corps l'est. L'exemption
 * repose donc sur une valeur que l'émetteur d'une requête signée choisit librement. Conséquence assumée : le
 * limiteur est un CONFORT d'exploitation contre un emballement, pas une défense contre un adversaire détenant
 * le secret HMAC (il lui suffit de poser un sujet exempté pour n'être ni refusé ni compté).
 *
 *
 * @param  mixed $topic Sujet (X-Shopify-Topic)
 * @return bool
 * @since  2.6.3
 */
function doli2shopWebhookTopicIsRateLimitExempt($topic)
{
    $topic = doli2shopWebhookNormalizeTopic($topic);
    foreach (doli2shopWebhookRateLimitExemptTopics() as $exempt) {
        if (substr($exempt, -1) === '/' ? strpos($topic, $exempt) === 0 : $topic === $exempt) {
            return true;
        }
    }
    return false;
}

/**
 * Cet identifiant de webhook est-il déjà stocké pour l'entité ? (retentative d'un événement déjà en
 * base : elle ne doit jamais être refusée en 429, receive() répond « duplicate ».) Lecture seule ;
 * toute erreur répond false (le comptage décidera).
 *
 * @param  DoliDB $db        Connexion
 * @param  int    $entity    Entité
 * @param  string $webhookId X-Shopify-Webhook-Id
 * @return bool
 * @since  2.6.3
 */
function doli2shopWebhookAlreadyStored($db, $entity, $webhookId)
{
    if ((string) $webhookId === '') {
        return false;
    }
    $sql = 'SELECT 1 AS found FROM ' . MAIN_DB_PREFIX . 'doli2shop_webhook_events';
    $sql .= " WHERE webhook_id = '" . $db->escape((string) $webhookId) . "' AND entity = " . ((int) $entity);
    $resql = $db->query($sql);
    if (!$resql) {
        return false;
    }
    $obj = $db->fetch_object($resql);
    $db->free($resql);
    return (bool) $obj;
}

/**
 * Le couple (entité, domaine normalisé) a-t-il déjà atteint le seuil d'événements STOCKÉS, hors sujets
 * exemptés, sur les 60 dernières secondes ? Lecture seule, fenêtre glissante BORNÉE des deux côtés
 * (`BETWEEN NOW() - INTERVAL 60 SECOND AND NOW()` : écarte le « futur apparent » du passage à l'heure
 * d'hiver), tolérante aux erreurs : une panne SQL du comptage n'est JAMAIS un refus (retourne false +
 * LOG_WARNING). `$limit <= 0` (limiteur désactivé) retourne false SANS aucune requête. Le comptage porte
 * sur l'ensemble des sujets non exemptés du domaine (pas de comptage par famille).
 *
 * Le domaine comparé est celui que receive() stocke (normalisé, minuscules) : index
 * idx_doli2shop_webhook_events_rate (entity, shop_domain(100), date_reception).
 *
 * @param  DoliDB $db               Connexion
 * @param  int    $entity           Entité
 * @param  string $normalizedDomain Domaine authentifié, normalisé
 * @param  int    $limit            Seuil par minute (<= 0 : désactivé)
 * @return bool                     true = le prochain événement dépasserait le seuil (répondre 429)
 * @since  2.6.3
 */
function doli2shopWebhookRateLimitExceeded($db, $entity, $normalizedDomain, $limit)
{
    $limit = (int) $limit;
    if ($limit <= 0 || (string) $normalizedDomain === '') {
        return false;
    }
    // Comptage BORNÉ : on s'arrête dès que le seuil est atteint (LIMIT $limit dans une table dérivée), au lieu
    // de compter toute la fenêtre d'une rafale. Le comportement au seuil est inchangé : refus si COUNT >= $limit.
    $sql = 'SELECT COUNT(*) AS nb FROM (SELECT 1 FROM ' . MAIN_DB_PREFIX . 'doli2shop_webhook_events';
    $sql .= ' WHERE entity = ' . ((int) $entity);
    $sql .= " AND shop_domain = '" . $db->escape((string) $normalizedDomain) . "'";
    $sql .= ' AND date_reception BETWEEN (NOW() - INTERVAL 60 SECOND) AND NOW()';
    // Même normalisation que doli2shopWebhookNormalizeTopic() (minuscules, TRIM des espaces).
    foreach (doli2shopWebhookRateLimitExemptTopics() as $exempt) {
        if (substr($exempt, -1) === '/') {
            $sql .= ' AND LEFT(LOWER(TRIM(topic)), ' . strlen($exempt) . ") <> '" . $db->escape($exempt) . "'";
        } else {
            $sql .= " AND LOWER(TRIM(topic)) <> '" . $db->escape($exempt) . "'";
        }
    }
    $sql .= ' LIMIT ' . $limit . ') AS bounded_count';
    $resql = $db->query($sql);
    if (!$resql) {
        dol_syslog('doli2shopWebhookRateLimitExceeded - count failed, webhook accepted: ' . doli2shopNeutralizeForLog($db->lasterror()), LOG_WARNING);
        return false;
    }
    $obj = $db->fetch_object($resql);
    $db->free($resql);
    return $obj && (int) $obj->nb >= $limit;
}

/**
 * Applique une décision de WebhookEntryGate : code HTTP posé AVANT toute sortie (§17 : un octet
 * imprimé avant http_response_code() fait que le code de statut n'est jamais posé, et Shopify ne
 * le voit jamais), en-têtes, corps, ligne de journal ; `exit` quand la requête ne continue pas.
 * Seule fonction du point d'entrée des webhooks qui pose un code de refus (testée en sous-processus).
 *
 * `$afterResponse` (2.6.3, story webhooks-rejets-hmac-visibles) : rappel optionnel exécuté pour un refus COMPTÉ
 * (causes `hmac_invalid` et `domain_unknown` seulement), APRÈS que la réponse a été envoyée au client
 * (doli2shopFlushWebhookResponse()) et avant `exit`. Il sert au comptage des rejets : jamais avant la réponse, et
 * toute exception y est avalée (le refus a déjà été dit). Les autres refus (405, 400, 413, 429, 503, domaine
 * ambigu) ne passent ni par le flush ni par le rappel : réponse puis `exit`, exactement comme avant.
 *
 * @param  array         $decision      Décision de WebhookEntryGate
 * @param  callable|null $afterResponse Rappel sans argument, appelé après l'envoi d'un refus
 * @return void
 * @since  2.6.3
 */
function doli2shopApplyWebhookEntryDecision(array $decision, $afterResponse = null)
{
    // Revue 4 couches (LOW) : seules les causes COMPTÉES passent par le flush (Connection: close, Content-Length).
    // Les autres refus (405, 400, 413, 429, 503, domaine ambigu) gardent exactement l'ancien comportement :
    // réponse puis `exit`, sans en-tête ajouté.
    $deferredAfterResponse = $afterResponse !== null && !$decision['continue']
        && isset($decision['cause']) && ($decision['cause'] === 'hmac_invalid' || $decision['cause'] === 'domain_unknown');
    if ($decision['http'] !== null) {
        http_response_code((int) $decision['http']);
        foreach ($decision['headers'] as $responseHeader) {
            header($responseHeader);
        }
        if ($deferredAfterResponse && $decision['body'] !== null && ob_get_level() === 0 && !headers_sent() && !doli2shopWebhookOutputIsCompressed()) {
            // Aucun tampon de sortie (output_buffering=0) : le corps part au premier `echo`, et les en-têtes qui
            // permettent au client de lire la réponse sans attendre la fin du script doivent donc être posés AVANT.
            header('Connection: close');
            header('Content-Length: ' . strlen((string) $decision['body']));
        }
        if ($decision['body'] !== null) {
            echo $decision['body'];
        }
    }
    if ($decision['log'] !== '') {
        dol_syslog($decision['log'], (int) $decision['level']);
    }
    if (!$decision['continue']) {
        if ($deferredAfterResponse) {
            doli2shopFlushWebhookResponse();
            try {
                call_user_func($afterResponse);
            } catch (\Throwable $e) {
                dol_syslog('doli2shopApplyWebhookEntryDecision - after-response callback failed (' . get_class($e) . ')', LOG_ERR);
            }
        }
        exit;
    }
}

/**
 * `zlib.output_compression` est-il actif ? (alors une `Content-Length` calculée sur le corps brut serait fausse.)
 *
 * @return bool
 * @since  2.6.3
 */
function doli2shopWebhookOutputIsCompressed()
{
    $compression = ini_get('zlib.output_compression');
    return $compression !== false && $compression !== '' && $compression !== '0' && strtolower((string) $compression) !== 'off';
}

/**
 * Envoie la réponse HTTP au client AVANT la suite du script (même mécanique que la phase 3 de
 * webhooks/index.php) : PHP-FPM `fastcgi_finish_request()`, sinon fermeture de connexion et vidage des
 * tampons. Ne produit aucune sortie et ne lève jamais.
 *
 * Revue 4 couches : la boucle de vidage des tampons est BORNÉE (10 niveaux, sortie dès qu'un niveau ne
 * baisse pas : un tampon non amovible ne doit jamais boucler), et `Content-Length` n'est posé ni quand
 * `zlib.output_compression` est actif (la longueur serait fausse), ni quand les en-têtes sont partis.
 *
 * @return void
 * @since  2.6.3
 */
function doli2shopFlushWebhookResponse()
{
    try {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            return;
        }
        if (!headers_sent()) {
            header('Connection: close');
            $length = ob_get_length();
            if ($length !== false && !doli2shopWebhookOutputIsCompressed()) {
                header('Content-Length: ' . $length);
            }
        }
        for ($i = 0; $i < 10 && ob_get_level() > 0; $i++) {
            $levelBefore = ob_get_level();
            if (!@ob_end_flush() || ob_get_level() >= $levelBefore) {
                break; // tampon non amovible : on ne boucle jamais
            }
        }
        flush();
    } catch (\Throwable $e) {
        // un flush qui échoue ne change rien à la réponse déjà décidée
    }
}

/**
 * Point de comptage des rejets d'un webhook : applique la décision d'authentification au compteur
 * (story webhooks-rejets-hmac-visibles, 68-14b). Branché sur la CAUSE portée par la décision
 * (`hmac_invalid`, `domain_unknown`), jamais sur un message d'erreur. Toute autre cause (en-tête absent,
 * corps vide, 405, 413, 429, domaine ambigu, panne SQL 503 `store_lookup_failed`) n'est pas comptée.
 * À appeler APRÈS l'envoi de la réponse ; ne lève jamais.
 *
 * @param  object   $db       Connexion base de données
 * @param  array    $decision Décision de WebhookEntryGate (clés `continue`, `cause`)
 * @param  array    $server   Tableau de type $_SERVER (valeurs d'en-tête brutes, jamais journalisées)
 * @param  int|null $now      Horloge injectable (tests)
 * @return bool               true : le compteur a été écrit
 * @since  2.6.3
 */
function doli2shopRecordWebhookRejection($db, array $decision, array $server, $now = null)
{
    try {
        if (!empty($decision['continue'])) {
            return false;
        }
        $cause = isset($decision['cause']) ? (string) $decision['cause'] : '';
        if ($cause !== 'hmac_invalid' && $cause !== 'domain_unknown') {
            return false;
        }
        // Entité VÉRIFIÉE seulement (revue 4 couches, HIGH) : jamais l'entité du contexte de requête, que le cœur
        // laisse choisir à l'appelant anonyme (`?loginfunction=1&entity=N`). Absente ou nulle : aucune écriture.
        $countEntity = isset($decision['countEntity']) ? (int) $decision['countEntity'] : 0;
        if ($countEntity <= 0) {
            return false;
        }
        // La réponse est partie : une déconnexion du client ne doit pas interrompre l'écriture.
        ignore_user_abort(true);
        require_once dirname(__FILE__) . '/../class/webhookrejectioncounter.class.php';
        $counter = new WebhookRejectionCounter($db, $countEntity);
        $headersPresent = WebhookRejectionCounter::headersPresentFromServer($server);
        $domain = isset($server['HTTP_X_SHOPIFY_SHOP_DOMAIN']) ? $server['HTTP_X_SHOPIFY_SHOP_DOMAIN'] : '';
        $topic = isset($server['HTTP_X_SHOPIFY_TOPIC']) ? $server['HTTP_X_SHOPIFY_TOPIC'] : '';
        if ($cause === 'domain_unknown') {
            return $counter->recordDomainUnknown($domain, $topic, $headersPresent, $now);
        }
        return $counter->record($domain, $topic, $headersPresent, $now);
    } catch (\Throwable $e) {
        dol_syslog('doli2shopRecordWebhookRejection - failed (' . get_class($e) . ')', LOG_ERR);
        return false;
    }
}

/**
 * Point de comptage du rétablissement : un webhook ACCEPTÉ renseigne `LAST_ACCEPTED_AT` seulement si un
 * compteur de rejets non nul existe (une instance saine n'écrit rien). À appeler APRÈS l'envoi de la réponse ;
 * ne lève jamais.
 *
 * @param  object   $db          Connexion base de données
 * @param  int|null $now         Horloge injectable (tests)
 * @param  int      $countEntity Entité VÉRIFIÉE (celle de la requête authentifiée) ; <= 0 : aucune écriture
 * @return bool                  true : constante écrite
 * @since  2.6.3
 */
function doli2shopRecordWebhookAccepted($db, $now = null, $countEntity = 0)
{
    try {
        if ((int) $countEntity <= 0) {
            return false;
        }
        ignore_user_abort(true);
        require_once dirname(__FILE__) . '/../class/webhookrejectioncounter.class.php';
        $counter = new WebhookRejectionCounter($db, (int) $countEntity);
        return $counter->recordAccepted($now);
    } catch (\Throwable $e) {
        dol_syslog('doli2shopRecordWebhookAccepted - failed (' . get_class($e) . ')', LOG_ERR);
        return false;
    }
}

/**
 * Neutralise un TEXTE SAISI CHEZ UN TIERS (Shopify : transporteur, numéro de suivi, passerelle de paiement,
 * motif d'annulation, note et tags de commande, titre de produit, libellés d'options) avant tout stockage ou
 * recopie dans Dolibarr (story donnees-shopify-neutralisees-transporteur-suivi-titre, 2.6.3, HIGH).
 *
 * C'est la neutralisation de DONNÉES STOCKÉES, distincte de doli2shopNeutralizeForLog() qui assainit une
 * ligne de JOURNAL (remplace par `_`, pas de retrait de balises) : ne jamais les confondre.
 *
 * Comportement fixe, identique sur Dolibarr 18/23/24 (dol_string_nohtmltag() ne le garantit pas : elle décode
 * les entités et conserve `< `). Fonction PURE, IDEMPOTENTE (f(f(x)) === f(x)), AUCUN décodage d'entités :
 * `&lt;b&gt;` reste du texte.
 *
 * - valeur non scalaire : chaîne vide ; cast en chaîne ;
 * - UTF-8 rendu valide : mb_scrub() si disponible, sinon iconv //IGNORE, sinon chaîne vide si invalide
 *   (le module ne présume pas mbstring) ;
 * - caractères de contrôle, marques bidirectionnelles dangereuses (U+202A-202E, U+2066-2069) et séparateurs de
 *   ligne : une espace ; trait d'union conditionnel (U+00AD), espace de largeur nulle (U+200B), mot-liant (U+2060) et
 *   BOM (U+FEFF) retirés (invisibles, ils feraient diverger deux libellés identiques à l'œil) ; les AUTRES
 *   caractères de format sont conservés, dont ZWNJ (U+200C) et ZWJ (U+200D) ;
 * - mode STRICT (`$strict = true`) : toute séquence `<` jusqu'au `>` suivant OU jusqu'à la fin est supprimée,
 *   puis tout `<` / `>` restant : la sortie ne contient jamais ni l'un ni l'autre ;
 * - mode BALISES (`$strict = false`) : seules les balises FERMÉES (`<` suivi d'une lettre, de `/`, `!` ou `?`,
 *   jusqu'au `>`) sont supprimées, jusqu'à ce que plus aucune ne subsiste (`<<b>x` ne laisse pas `<x`) ; le texte
 *   légitime (`< 50 cm`, `x<y`) est conservé ; un `<` amorçant une balise jamais fermée (`Chaise <XL`) devient
 *   U+2039 (`‹`, absent du jeu de caractères ASCII mais présent dans helvetica, donc sans `?` en PDF), inoffensif en HTML non
 *   échappé ; la boucle est plafonnée à 50 passes et l'entrée coupée à `max($maxLength * 4, 4096)` octets avant traitement ;
 * - une regex qui échoue (limite PCRE) ne vide jamais la valeur : repli sans regex, doli2shopNeutralizeWithoutRegex() ;
 * - espaces multiples réduits, trim, troncature à `$maxLength` caractères ENTIERS par doli2shopTruncateUtf8()
 *   (PCRE UTF-8, indépendant de mbstring), nouveau trim. `$maxLength <= 0` : pas de troncature.
 *
 * `$keepNewlines` (texte libre multi-lignes, note de commande uniquement) : les sauts de ligne sont conservés
 * (normalisés en `\n`, espaces autour retirés, au plus une ligne vide) au lieu d'être réduits à une espace ;
 * tout autre caractère de contrôle devient une espace comme ailleurs. Toujours idempotent.
 *
 * @param  mixed $value        Valeur brute
 * @param  int   $maxLength    Longueur maximale en caractères (0 = illimitée)
 * @param  bool  $strict       true = mode strict ; false = mode balises
 * @param  bool  $keepNewlines true = conserver les sauts de ligne (note de commande)
 * @param  bool  $convertAllAngles true = (mode balises) convertir AUSSI tout `<` restant en `‹` (libellés passant par TCPDF)
 * @return string              Texte inerte
 * @since  2.6.3
 */
function doli2shopNeutralizeExternalText($value, $maxLength, $strict = true, $keepNewlines = false, $convertAllAngles = false)
{
    if (!is_scalar($value)) {
        return '';
    }
    $text = (string) $value;
    if ($text === '') {
        return '';
    }

    // UTF-8 valide, sans présumer mbstring
    if (!doli2shopIsValidUtf8($text)) {
        if (function_exists('mb_scrub')) {
            $text = mb_scrub($text, 'UTF-8');
        } elseif (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
            $text = is_string($converted) ? $converted : '';
        } else {
            $text = '';
        }
        if (!doli2shopIsValidUtf8($text)) {
            return '';
        }
    }

    // Borne dure AVANT tout traitement (`<<<…a>a>a>` imbriqué sur des centaines de milliers de niveaux : coût
    // quadratique) : au plus `max($maxLength * 4, 4096)` octets, coupés sur une frontière UTF-8 valide. Idempotent : une
    // sortie de `$maxLength` caractères pèse au plus `$maxLength * 4` octets.
    if ((int) $maxLength > 0) {
        $byteLimit = max(((int) $maxLength) * 4, 4096);
        if (strlen($text) > $byteLimit) {
            $text = substr($text, 0, $byteLimit);
            $guard = 0;
            while ($text !== '' && $guard++ < 4 && !doli2shopIsValidUtf8($text)) {
                $text = substr($text, 0, -1);
            }
        }
    }

    // Une regex qui échoue (limite PCRE : preg_replace() rend null) ne doit JAMAIS vider la valeur (elle
    // écraserait `note_public`) : on garde la valeur courante et on bascule sur un repli SANS regex en fin de course.
    $regexFailed = false;
    $replace = function ($pattern, $replacement, $subject) use (&$regexFailed) {
        $result = preg_replace($pattern, $replacement, $subject);
        if ($result === null) {
            $regexFailed = true;
            return $subject;
        }
        return $result;
    };

    // Contrôle, marques bidirectionnelles dangereuses (U+202A-202E, U+2066-2069) et séparateurs de ligne/paragraphe
    // -> espace ; trait d'union conditionnel (U+00AD), espace de largeur nulle (U+200B), mot-liant (U+2060) et BOM
    // (U+FEFF) -> retirés. Les autres caractères de format sont CONSERVÉS, notamment U+200C (ZWNJ) et U+200D (ZWJ),
    // nécessaires à l'écriture persane, hindi, aux emoji composés…
    $text = $replace('/[\x{00AD}\x{200B}\x{2060}\x{FEFF}]/u', '', $text);
    if ($keepNewlines) {
        $text = str_replace(array("\r\n", "\r"), "\n", $text);
        $text = $replace('/(?!\n)[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}\p{Zl}\p{Zp}]/u', ' ', $text);
    } else {
        $text = $replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}\p{Zl}\p{Zp}]/u', ' ', $text);
    }

    if ($strict) {
        $text = $replace('/<[^>]*(?:>|\z)/u', '', $text);
        $text = str_replace(array('<', '>'), '', $text);
    } else {
        // Seule une balise FERMÉE (`<` + lettre, `/`, `!` ou `?`, jusqu'au `>`) est supprimée, jusqu'à ce que plus
        // aucune ne subsiste (`<<b>x` ne laisse pas `<x`). Un `<` isolé (`< 50 cm`, `x<y`... ) est conservé. En
        // revanche un `<` qui AMORCE une balise jamais fermée (`Chaise <XL`) est remplacé par U+2039 (`‹`, chevron
        // simple), inoffensif : la sortie peut être rendue en HTML sans échappement (note
        // publique), où un `<XL` resté nu pourrait absorber le balisage qui suit jusqu'au prochain `>` de la page.
        // La boucle est PLAFONNÉE (50 passes) : un imbrication profonde ne peut pas la rendre quadratique. Si le
        // plafond est atteint alors qu'il restait des balises, tout `<` restant est converti (jamais de balise résiduelle).
        $passes = 0;
        do {
            $before = $text;
            $text = $replace('/<(?=[A-Za-z\/!?])[^>]*>/u', '', $text);
            $passes++;
        } while ($text !== $before && $passes < 50);
        if ($text !== $before) {
            $text = str_replace('<', "\xE2\x80\xB9", $text);
        }
        $text = $replace('/<(?=[A-Za-z\/!?])/u', "\xE2\x80\xB9", $text);
        if ($convertAllAngles) {
            $text = str_replace('<', "\xE2\x80\xB9", $text);
        }
    }

    if ($keepNewlines) {
        $text = $replace('/[^\S\n]+/u', ' ', $text);
        $text = $replace('/ ?\n ?/', "\n", $text);
        $text = $replace('/\n{3,}/', "\n\n", $text);
        $text = trim($text);
    } else {
        $text = trim($replace('/\s+/u', ' ', $text));
    }

    if ($regexFailed) {
        $text = doli2shopNeutralizeWithoutRegex($text, $strict, $keepNewlines);
    }

    $text = doli2shopTruncateUtf8($text, $maxLength);

    return $text;
}

/**
 * La chaîne est-elle de l'UTF-8 valide ? PCRE d'abord ; une limite PCRE (autre erreur que PREG_BAD_UTF8_ERROR) ne
 * doit pas faire passer une chaîne valide pour invalide : repli mbstring, puis iconv, puis refus prudent.
 *
 * @param  string $text Chaîne
 * @return bool
 * @since  2.6.3
 */
function doli2shopIsValidUtf8($text)
{
    $text = (string) $text;
    if (preg_match('//u', $text) === 1) {
        return true;
    }
    if (preg_last_error() === PREG_BAD_UTF8_ERROR) {
        return false;
    }
    if (function_exists('mb_check_encoding')) {
        return mb_check_encoding($text, 'UTF-8');
    }
    if (function_exists('iconv')) {
        return @iconv('UTF-8', 'UTF-8', $text) === $text;
    }
    // Ni PCRE (limite atteinte), ni mbstring, ni iconv : validation en PHP pur. Refuser « par prudence » viderait une
    // valeur parfaitement valide (constaté sur le runner CI Ubuntu, `php -n` sans mbstring ni iconv).
    return doli2shopIsValidUtf8Pure($text);
}

/**
 * Validation UTF-8 en PHP pur (sans PCRE, mbstring ni iconv) : formes les plus courtes exigées, surrogates
 * (U+D800-DFFF) et points de code > U+10FFFF refusés, comme `preg_match('//u')`. Linéaire.
 *
 * @param  string $text Chaîne
 * @return bool
 * @since  2.6.3
 */
function doli2shopIsValidUtf8Pure($text)
{
    $text = (string) $text;
    $length = strlen($text);
    $index = 0;
    while ($index < $length) {
        $byte = ord($text[$index]);
        if ($byte < 0x80) {
            $index++;
            continue;
        }
        if ($byte >= 0xC2 && $byte <= 0xDF) {
            $tail = 1;
            $min = 0x80;
            $max = 0xBF;
        } elseif ($byte >= 0xE0 && $byte <= 0xEF) {
            $tail = 2;
            $min = ($byte === 0xE0) ? 0xA0 : 0x80;
            $max = ($byte === 0xED) ? 0x9F : 0xBF;
        } elseif ($byte >= 0xF0 && $byte <= 0xF4) {
            $tail = 3;
            $min = ($byte === 0xF0) ? 0x90 : 0x80;
            $max = ($byte === 0xF4) ? 0x8F : 0xBF;
        } else {
            return false;
        }
        if ($index + $tail >= $length) {
            return false;
        }
        $second = ord($text[$index + 1]);
        if ($second < $min || $second > $max) {
            return false;
        }
        for ($offset = 2; $offset <= $tail; $offset++) {
            $next = ord($text[$index + $offset]);
            if ($next < 0x80 || $next > 0xBF) {
                return false;
            }
        }
        $index += $tail + 1;
    }
    return true;
}

/**
 * Repli de doli2shopNeutralizeExternalText() quand une regex échoue (limite PCRE) : SANS regex, donc sans limite.
 * Moins fin (ne reconnaît pas les balises fermées), mais la sortie reste inerte : aucun `<` ni `>` (mode strict) ou
 * `<` remplacé par U+2039 (mode balises), contrôles en espace, espaces réduits. Jamais la chaîne vide par défaut.
 *
 * @param  string $text         Valeur UTF-8 valide, déjà partiellement traitée
 * @param  bool   $strict       Mode strict
 * @param  bool   $keepNewlines Conserver les sauts de ligne
 * @return string
 * @since  2.6.3
 */
function doli2shopNeutralizeWithoutRegex($text, $strict, $keepNewlines)
{
    $controls = array();
    for ($ord = 0; $ord < 32; $ord++) {
        if ($ord === 10 && $keepNewlines) {
            continue;
        }
        $controls[] = chr($ord);
    }
    $controls[] = chr(127);
    foreach (array("\xE2\x80\xA8", "\xE2\x80\xA9", "\xE2\x80\xAA", "\xE2\x80\xAB", "\xE2\x80\xAC", "\xE2\x80\xAD", "\xE2\x80\xAE", "\xE2\x81\xA6", "\xE2\x81\xA7", "\xE2\x81\xA8", "\xE2\x81\xA9") as $separator) {
        $controls[] = $separator;
    }
    $text = str_replace(array("\xC2\xAD", "\xE2\x80\x8B", "\xE2\x81\xA0", "\xEF\xBB\xBF"), '', $text);
    $text = str_replace($controls, ' ', $text);
    if ($strict) {
        $text = str_replace(array('<', '>'), '', $text);
    } else {
        $text = str_replace('<', "\xE2\x80\xB9", $text);
    }
    $lines = $keepNewlines ? explode("\n", $text) : array($text);
    foreach ($lines as $index => $line) {
        $lines[$index] = trim(implode(' ', array_filter(explode(' ', $line), 'strlen')));
    }
    return trim(implode("\n", $lines));
}

/**
 * Tronque à `$maxLength` CARACTÈRES UTF-8 entiers, sans dépendre de mbstring : PCRE en mode UTF-8 d'abord
 * (`dol_substr()` retombe sur `substr()` en OCTETS quand mbstring est absent, et coupe alors un caractère en deux).
 * Repli si PCRE échoue : coupe en octets puis retire les octets de queue jusqu'à retrouver de l'UTF-8 valide.
 * `$maxLength <= 0` : pas de troncature. Le résultat est rogné (trim).
 *
 * @param  string $text      Texte UTF-8 valide
 * @param  int    $maxLength Longueur maximale en caractères
 * @return string
 * @since  2.6.3
 */
function doli2shopTruncateUtf8($text, $maxLength)
{
    $text = (string) $text;
    $maxLength = (int) $maxLength;
    if ($maxLength <= 0) {
        return $text;
    }
    if ($maxLength <= 60000 && preg_match('/^.{0,' . $maxLength . '}/us', $text, $cut)) {
        return trim($cut[0]);
    }
    $cut = substr($text, 0, $maxLength * 4);
    $length = strlen($cut);
    while ($length > 0 && !doli2shopIsValidUtf8($cut)) {
        $length--;
        $cut = substr($cut, 0, $length);
    }
    if (function_exists('mb_substr')) {
        $cut = mb_substr($cut, 0, $maxLength, 'UTF-8');
    } else {
        while ($length > 0 && count(preg_split('//u', $cut, -1, PREG_SPLIT_NO_EMPTY) ?: array()) > $maxLength) {
            $length--;
            $cut = substr($cut, 0, $length);
            while ($length > 0 && !doli2shopIsValidUtf8($cut)) {
                $length--;
                $cut = substr($cut, 0, $length);
            }
        }
    }
    return trim($cut);
}

/**
 * Neutralise un NUMÉRO DE SUIVI venu de Shopify : doli2shopNeutralizeExternalText() (mode strict) PUIS liste blanche
 * de caractères — lettres, chiffres, espace, `. _ - / : + #`. Tout le reste est remplacé par une espace (puis réduit : `A,B` donne `A B`) : le cœur colle le numéro tel
 * quel dans un `href` (`Expedition::getUrlTrackingStatus`, 18 `expedition.class.php:2120`, 24 `:2933-2934`), donc
 * `"`, `'` et `` ` `` y échapperaient l'attribut. Couvre les formats réels (Colissimo `6A12345678901`, UPS
 * `1Z999AA10123456784`, Mondial Relay, DHL, Chronopost, numéros avec espaces). Troncature à 50 caractères (colonne
 * `llx_expedition.tracking_number varchar(50)`) APRÈS retrait. Pure, idempotente.
 *
 * @param  mixed $value Numéro brut
 * @return string
 * @since  2.6.3
 */
function doli2shopNeutralizeTrackingNumber($value)
{
    $text = doli2shopNeutralizeExternalText($value, 0, true);
    if ($text === '') {
        return '';
    }
    $filtered = preg_replace('/[^\p{L}\p{N} ._\-\/:+#]/u', ' ', $text);
    if ($filtered === null) {
        // Limite PCRE : repli ASCII sans regex (liste blanche stricte), jamais la valeur brute
        $kept = '';
        $allowed = ' ._-/:+#';
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            // Pas de ctype_alnum() : ce repli sert précisément les environnements dégradés (ctype peut manquer)
            $isAsciiAlnum = ($char >= '0' && $char <= '9') || ($char >= 'a' && $char <= 'z') || ($char >= 'A' && $char <= 'Z');
            if ($isAsciiAlnum || strpos($allowed, $char) !== false) {
                $kept .= $char;
            } else {
                $kept .= ' ';
            }
        }
        $filtered = $kept;
    }
    $collapsed = preg_replace('/ {2,}/', ' ', $filtered);
    if ($collapsed === null) {
        $collapsed = implode(' ', array_filter(explode(' ', $filtered), 'strlen'));
    }
    return doli2shopTruncateUtf8(trim($collapsed), 50);
}

/**
 * Assainit une URL de suivi de colis venue de Shopify (story donnees-shopify-neutralisees-transporteur-suivi-titre,
 * 2.6.3, F3) : seul `http://` ou `https://` (casse indifférente) avec un hôte non vide est accepté, 2048
 * caractères au plus ; tout caractère de contrôle ou de format, ou une chaîne qui n'est pas de l'UTF-8 valide,
 * rejette l'URL. Les espaces ASCII ne sont JAMAIS un motif de rejet (certains transporteurs en émettent) : ils sont
 * encodés `%20`, comme `<`, `>` et `"` (`%3C`, `%3E`, `%22`) afin que l'URL stockée ne contienne aucun caractère de
 * balisage. Une URL saine est conservée à l'identique. Fonction PURE et idempotente.
 *
 * @param  mixed $url URL brute
 * @return string     URL assainie, ou chaîne vide si rejetée (l'appelant journalise en LOG_WARNING, sans la valeur)
 * @since  2.6.3
 */
function doli2shopSanitizeTrackingUrl($url)
{
    if (!is_scalar($url)) {
        return '';
    }
    $candidate = trim((string) $url, " ");
    if ($candidate === '' || !preg_match('//u', $candidate) || preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $candidate)) {
        return '';
    }
    if (!preg_match('#^https?://([^/?\#]*)#i', $candidate, $m)) {
        return '';
    }
    $authority = $m[1];
    $atPos = strrpos($authority, '@');
    $hostPort = ($atPos === false) ? $authority : substr($authority, $atPos + 1);
    $host = preg_replace('/:\d*$/', '', $hostPort);
    if ($host === '' || $host === null || preg_match('/[\s\\\\]/u', $host)) {
        return '';
    }
    $candidate = str_replace(array(' ', '<', '>', '"'), array('%20', '%3C', '%3E', '%22'), $candidate);
    if (strlen($candidate) > 2048) {
        return '';
    }
    return $candidate;
}

/**
 * Neutralise les champs de suivi d'un fulfillment Shopify (numéro, transporteur, URL) : UN point de passage
 * pour le cron (relecture GraphQL), les webhooks (corps ou relecture) et la persistance des événements. Les autres
 * clés du tableau sont conservées telles quelles. Idempotente.
 *
 * Bornes : numéro de suivi 50 (colonne `llx_expedition.tracking_number varchar(50)`), transporteur 100 (colonne
 * `libelle` à 128). Mode strict. URL : doli2shopSanitizeTrackingUrl().
 *
 * @param  array $fulfillment Fulfillment (tracking_number, tracking_company, tracking_url, …)
 * @return array              Même tableau, champs de suivi neutralisés (clés présentes seulement)
 * @since  2.6.3
 */
function doli2shopNeutralizeFulfillmentTracking(array $fulfillment)
{
    if (array_key_exists('tracking_number', $fulfillment)) {
        $fulfillment['tracking_number'] = doli2shopNeutralizeTrackingNumber($fulfillment['tracking_number']);
    }
    if (array_key_exists('tracking_company', $fulfillment)) {
        $fulfillment['tracking_company'] = doli2shopNeutralizeExternalText($fulfillment['tracking_company'], 100, true);
    }
    if (array_key_exists('tracking_url', $fulfillment)) {
        $fulfillment['tracking_url'] = doli2shopSanitizeTrackingUrl($fulfillment['tracking_url']);
    }
    return $fulfillment;
}

/**
 * Un lien d'action renvoyé par le serveur de licences peut-il être rendu cliquable ? (story
 * donnees-shopify-neutralisees-transporteur-suivi-titre, 2.6.3, F6.) Liste blanche :
 * `https://doli2shop.ptitetete.org/`, `https://admin.shopify.com/` (préfixes extensibles par la constante
 * `DOLI2SHOP_LICENSE_LINK_EXTRA_PREFIXES`, liste séparée par des virgules, `https://` seulement) et
 * `mailto:doli2shop@ptitetete.org` EXACT (fin de chaîne ou `?`) : jamais un simple préfixe, qui accepterait
 * `mailto:` suivi de l'adresse du support prolongée d'un suffixe de domaine étranger. Un `https` seul casserait le contact du support (`mailto:`).
 *
 * @param  mixed $url Lien reçu
 * @return bool
 * @since  2.6.3
 */
function doli2shopIsAllowedLicenseLink($url)
{
    if (!is_string($url) || $url === '' || strlen($url) > 2048) {
        return false;
    }
    if (preg_match('/[\x00-\x20\x7f\\\\"<>]/', $url)) {
        return false;
    }
    if (preg_match('#^mailto:doli2shop@ptitetete\.org(\?.*)?$#i', $url)) {
        return true;
    }
    $prefixes = array('https://doli2shop.ptitetete.org/', 'https://admin.shopify.com/');
    if (function_exists('getDolGlobalString')) {
        foreach (explode(',', (string) getDolGlobalString('DOLI2SHOP_LICENSE_LINK_EXTRA_PREFIXES')) as $extra) {
            $extra = trim($extra);
            if ($extra !== '' && stripos($extra, 'https://') === 0 && substr($extra, -1) === '/') {
                $prefixes[] = $extra;
            }
        }
    }
    foreach ($prefixes as $prefix) {
        if (stripos($url, $prefix) === 0) {
            return true;
        }
    }
    return false;
}

/**
 * Répare une chaîne en UTF-8 valide (`mb_scrub`, sinon `iconv //IGNORE`, sinon ''). Pourquoi : `htmlentities()` du cœur renvoie
 * '' sur de l'UTF-8 invalide, donc `trans()` et `dol_escape_htmltag()` perdraient tout le texte.
 *
 * @param  string $text Texte
 * @return string       UTF-8 valide (ou '' si aucune réparation n'est possible)
 * @since  2.6.3
 */
function doli2shopRepairUtf8($text)
{
    $text = (string) $text;
    if ($text === '' || doli2shopIsValidUtf8($text)) {
        return $text;
    }
    if (function_exists('mb_scrub')) {
        $text = mb_scrub($text, 'UTF-8');
    } else {
        $converted = function_exists('iconv') ? @iconv('UTF-8', 'UTF-8//IGNORE', $text) : false;
        $text = is_string($converted) ? $converted : '';
    }
    return doli2shopIsValidUtf8($text) ? $text : '';
}

/**
 * Neutralise un PARAMÈTRE D'ORIGINE EXTERNE (Shopify, serveur distant, message d'erreur, saisie, base alimentée par un
 * tiers) AVANT de le passer à `$langs->trans()` / `transnoentities()` (story `trans-parametres-externes-non-neutralises`).
 *
 * Pourquoi : `Translate::trans()` n'encode pas sûrement ses paramètres. En 23/24, `sprintf()` précède le remplacement des
 * balises « fiables » (`<span`, `<a `…) : un paramètre `<span onmouseover=…>` ressort vivant. En 18/23/24, un paramètre
 * contenant un JETON `__tagi__…__gt__` n'est pas encodé par `htmlentities()` (aucun caractère spécial) puis est RESTAURÉ en
 * balise. `transnoentities()` n'encode rien. Algorithme, dans cet ordre (ne pas réordonner) :
 *   1. conversion en chaîne (null, tableau ou objet sans `__toString` donnent `''` ; pas de `Stringable`, absent en PHP 7.4) ;
 *      UTF-8 invalide réparé (sinon `htmlentities()` du cœur renverrait '') ;
 *   2. DÉCODAGE des entités en POINT FIXE (borné : un double encodage `&amp;lt;span…` ressort sinon en balise vivante dès
 *      qu'un consommateur décode une fois), puis REMPLACEMENT — jamais suppression — de `<` par U+2039 (‹), `>` par U+203A (›)
 *      et `"` par U+2033 (″) sur TOUT le texte : aucune perte de contenu (`<Sans titre>`, `Tom <tom@example.com>`, `Prix <10 et >5`,
 *      `<S>` s'affichent en entier ; une balise `<b>x</b>` s'affiche `‹b›x‹/b›`, équivalent lisible de l'ancien `&lt;b&gt;`).
 *      Le cœur restaure `"` brut, qui fermerait un attribut ; U+2039 est déjà celui de doli2shopNeutralizeExternalText().
 *      Le remplacement ne produit aucun `&` ni `;` : il ne peut recomposer aucune entité. Sauts de ligne remplacés par une
 *      espace, espaces multiples réduites, texte rogné (le message reste sur une ligne, comme avec l'ancien nettoyage).
 *      Au-delà de la borne du point fixe, repli sûr : `< > & "` retirés.
 *      `dol_string_nohtmltag()` n'est PLUS appelée (décision du 19/10) : sa seule contribution de sécurité était le
 *      décodage, désormais fait ici ; le reste (suppression de tout ce qui ressemble à `<…>`, `< ` → jeton `__ltspace__` puis
 *      restauré, `<br>` → saut de ligne) est de la perte de contenu ou du bruit. Aucune version du cœur (18/23/24) ne la
 *      fait appeler par `Translate::trans()` sur ses paramètres : la retirer ne retire aucun filet côté cœur.
 *   3. neutralisation EN DERNIER (les retraits précédents peuvent créer des `__` adjacents) des seuls JETONS que
 *      `Translate::trans()` et `dol_string_nohtmltag()` restaurent (liste relevée dans les cœurs 18/23/24, cf.
 *      liste ci-dessous) : `__` n'est réécrit en `_ _` qu'au début d'un jeton réel (un SKU `ABC__01` est conservé).
 *      Jetons restaurés (relevés dans `Translate::trans()` — 18 :647-668, 23/24 :696-709 — et `dol_string_nohtmltag()` — 18 :7126,
 *      23 :8938-8939, 24 :9066-9067) : quot, tagb/tagbend, tagu/taguend, tagi/tagiend, tagcenter/tagcenterend, taga/tagaend,
 *      tagbr, tagspan/tagspanend, ltspace, gt, lttwopoints, percent_with_bad_specifier. Le motif désigne le premier `_` du `__`
 *      d'ouverture (lookahead sur le reste) ; insérer une espace y supprime tout jeton, y compris des jetons qui se chevauchent.
 *      Insensible à la casse et légèrement plus large que la liste (marge).
 * Idempotente. À appliquer au PARAMÈTRE, jamais à la sortie de `trans()` (double encodage des accents).
 * LIMITE connue : un gabarit de traduction qui place deux placeholders ADJACENTS (`%s%s`, `%s%d`, `%1$s%2$s`) pourrait
 * recomposer un jeton à la jonction (le 1er paramètre finit par `__tagspan`, le 2nd commence par `__`) : chaque paramètre est
 * neutralisé isolément. Aucune clé actuelle n'en a ; `DoliTransParamHelperTest::testNoLangValueHasAdjacentPlaceholders()`
 * échoue si une clé en introduit — séparer alors les placeholders par un caractère littéral.
 * Distincte de doli2shopNeutralizeExternalText() (stockage : borne de longueur, caractères de contrôle).
 *
 * @param  mixed $value Valeur externe
 * @return string       Texte inerte : aucun `<`, `>`, `"` ni jeton restaurable
 * @since  2.6.3
 */
function doli2shopTransParam($value)
{
    if ($value === null) {
        return '';
    }
    if (is_scalar($value)) {
        $text = (string) $value;
    } elseif (is_object($value) && method_exists($value, '__toString')) {
        $text = (string) $value;
    } else {
        return '';
    }
    if ($text === '') {
        return '';
    }
    $text = doli2shopRepairUtf8($text);
    if ($text === '') {
        return '';
    }

    // Étape 2 : entités décodées en point fixe (borné), puis remplacement de `< > "` sur tout le texte (aucune suppression)
    $converged = false;
    for ($pass = 0; $pass < 10; $pass++) {
        $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decoded === $text) {
            $converged = true;
            break;
        }
        $text = $decoded;
    }
    if ($converged) {
        $text = strtr($text, array('<' => "\u{2039}", '>' => "\u{203A}", '"' => "\u{2033}"));
        $text = trim((string) preg_replace('/ {2,}/', ' ', str_replace(array("\r\n", "\r", "\n"), ' ', $text)));
    } else {
        $text = trim((string) preg_replace('/ {2,}/', ' ', str_replace(array("\r\n", "\r", "\n", '<', '>', '&', '"', "\u{2039}", "\u{203A}", "\u{2033}"), ' ', $text)));
    }

    $neutralized = preg_replace('/_(?=_(?:quot|tag(?:b|u|i|a|br|center|span)(?:end)?|ltspace|lttwopoints|gt|percent_with_bad_specifier)__)/i', '_ ', $text);
    if ($neutralized === null) {
        // Limite PCRE : repli SANS regex, jamais la valeur brute (tout `__` réécrit, plus large mais sûr)
        $neutralized = str_replace('__', '_ _', $text);
        while (stripos($neutralized, '__') !== false) {
            $neutralized = str_replace('__', '_ _', $neutralized);
        }
    }
    return $neutralized;
}

/**
 * Message « texte traduit + partie DISTANTE » pour `setEventMessages()` : la partie traduite reste intacte (balises et
 * entités de la traduction), la partie distante (erreur d'API, `lasterror()`, `error_description`, `getMessage()`) est
 * échappée par `dol_escape_htmltag()` (modèle `admin/shopify_license.php`). Pourquoi : `setEventMessages($texte)` passe le
 * texte par `trans()`, qui renvoie un texte qui n'est pas une clé BRUT, puis l'imprime (page et jnotify).
 * `$keepb = 1` : `<b>x</b>` est affiché littéralement au lieu d'être silencieusement retiré par le cœur.
 * Si `$translated` est vide, seule la partie distante échappée est rendue (sans séparateur).
 *
 * @param  mixed  $translated Texte déjà traduit (de confiance), ou ''
 * @param  mixed  $remote     Partie distante (non scalaire : '')
 * @param  string $separator  Séparateur placé entre les deux parties
 * @return string
 * @since  2.6.3
 */
function doli2shopRemoteMessage($translated, $remote, $separator = ': ')
{
    $translatedText = is_scalar($translated) ? (string) $translated : '';
    if (is_scalar($remote)) {
        $remoteText = (string) $remote;
    } elseif (is_object($remote) && method_exists($remote, '__toString')) {
        $remoteText = (string) $remote;
    } else {
        $remoteText = '';
    }
    // htmlentities() du cœur renvoie '' sur de l'UTF-8 invalide : on le répare avant
    $remoteText = doli2shopRepairUtf8($remoteText);
    // Entités décodées AVANT l'échappement : dol_escape_htmltag() de la 24 protège `&amp;`/`&lt;`… du décodage, donc
    // `REF&amp;1` ressortirait `REF&amp;amp;1` (18 : `REF&amp;1`). Une fois décodé, le texte est échappé UNE fois, partout.
    $remoteText = html_entity_decode($remoteText, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $escaped = dol_escape_htmltag($remoteText, 1, 1);
    if ($translatedText === '') {
        return $escaped;
    }
    return $translatedText . (string) $separator . $escaped;
}

/**
 * Variante tableau de doli2shopRemoteMessage() pour `setEventMessages(null|$traduit, $erreurs, …)` : chaque élément est
 * échappé (les clés sont conservées) ; un élément non scalaire donne ''.
 *
 * @param  mixed $remote Liste de messages distants (scalaire non vide : liste d'un seul message ; autre : liste vide)
 * @return array<int|string,string>
 * @since  2.6.3
 */
function doli2shopRemoteMessages($remote)
{
    $result = array();
    if (!is_array($remote)) {
        // Scalaire non vide : un seul message ; sinon (vide, null, objet sans `__toString`) aucun
        $single = doli2shopRemoteMessage('', $remote);
        return $single === '' ? $result : array($single);
    }
    foreach ($remote as $key => $item) {
        $result[$key] = doli2shopRemoteMessage('', $item);
    }
    return $result;
}

/**
 * Valide la boutique à purger (page Synchronisation des produits › Maintenance) contre la liste
 * réelle des boutiques de l'entité. Fonction PURE : aucune lecture de session, de GETPOST ni de
 * `doli2shopGetCurrentAdminStore()` — celle-ci retombe silencieusement sur la boutique par défaut
 * quand `store_id` est invalide, c'est précisément le repli à éviter pour une action qui supprime.
 *
 * Règles :
 *  - `$stores` non vide : `$postedStoreId` doit désigner l'une d'elles (`is_default` est lu sur la
 *    ligne trouvée) ; absent, 0 ou inconnu (formulaire périmé, boutique supprimée, autre entité)
 *    = refus, sans aucun repli ;
 *  - `$stores` null (lecture impossible, `StoreService::getAllOrNull()`) : refus, jamais assimilé à
 *    une installation sans boutique ;
 *  - `$stores` vide (installation sans boutique) : seul `0` est accepté (comportement historique,
 *    purge de toute l'entité) ; tout autre identifiant est refusé.
 *
 * @param  array|null $stores    Boutiques de l'entité (objets ou tableaux : rowid, label, is_default),
 *                               typiquement `StoreService::getAllOrNull()` ; null = lecture impossible
 * @param  int   $postedStoreId  Identifiant posté par le formulaire (`store_id`)
 * @return array                 ['ok' => bool, 'storeId' => int, 'isDefault' => bool, 'label' => string]
 * @since  2.6.3
 */
function doli2shopResolvePurgeStore(?array $stores, int $postedStoreId): array
{
    $refusal = array('ok' => false, 'storeId' => 0, 'isDefault' => false, 'label' => '');

    // Lecture de la liste impossible (null, ex. panne SQL) : jamais assimilée à « aucune boutique ».
    if ($stores === null) {
        return $refusal;
    }

    if (empty($stores)) {
        if ($postedStoreId === 0) {
            return array('ok' => true, 'storeId' => 0, 'isDefault' => false, 'label' => '');
        }
        return $refusal;
    }

    if ($postedStoreId <= 0) {
        return $refusal;
    }

    foreach ($stores as $store) {
        $store = (array) $store;
        if ((int) ($store['rowid'] ?? 0) === $postedStoreId) {
            return array(
                'ok' => true,
                'storeId' => $postedStoreId,
                'isDefault' => !empty($store['is_default']),
                'label' => (string) ($store['label'] ?? ''),
            );
        }
    }

    return $refusal;
}

/**
 * Classe un retour 0 de processSingleOrderFromWebhook() dans l'import historique d'après `lastSkipReason` :
 * 'duplicate' (aucune raison : commande déjà présente), 'disabled' (réception des commandes désactivée en cours de
 * passe : ni doublon, ni refus financier, et l'import doit s'arrêter sans avancer son point de reprise),
 * 'refused' (refus financier explicite : sous-ensemble diagnostique `skipped_unpaid`), 'excluded' (2.6.14 : commande
 * portant un tag d'exclusion de la boutique : comptée `skipped`, jamais `skipped_unpaid`, point de reprise avancé).
 *
 * @param  string|null $lastSkipReason Valeur de ShopifyOrderManager::$lastSkipReason lue juste après l'appel
 * @return string 'duplicate'|'disabled'|'refused'|'excluded'
 * @since  2.6.3
 * Type 'excluded' ajouté en 2.6.14
 */
function doli2shopHistoricalImportClassifyZeroResult($lastSkipReason): string
{
    if ($lastSkipReason === null) {
        return 'duplicate';
    }
    if ($lastSkipReason === 'excluded_by_tag') {
        return 'excluded';
    }
    return ($lastSkipReason === 'order_import_disabled') ? 'disabled' : 'refused';
}

/**
 * Nombre maximal de tags d'exclusion des commandes par boutique (story commandes-tag-shopify-exclusion-import, D7).
 */
if (!defined('DOLI2SHOP_ORDER_EXCLUDED_TAGS_MAX_COUNT')) {
    define('DOLI2SHOP_ORDER_EXCLUDED_TAGS_MAX_COUNT', 50);
}

/**
 * Longueur maximale d'un tag d'exclusion, en caractères (limite Shopify d'un tag).
 */
if (!defined('DOLI2SHOP_ORDER_EXCLUDED_TAG_MAX_LENGTH')) {
    define('DOLI2SHOP_ORDER_EXCLUDED_TAG_MAX_LENGTH', 255);
}

/**
 * Forme d'AFFICHAGE d'un tag Shopify : rogné, espaces internes répétés réduits à un, casse CONSERVÉE (décision Q3 du
 * mainteneur : le tag est gardé tel que saisi). Fonction pure (2.6.14, story commandes-tag-shopify-exclusion-import).
 * Correctifs de review (2.6.14) : la saisie est lue SANS filtre destructeur (`GETPOST(..., 'none')`) ; ce nettoyage est donc
 * le seul : octets UTF-8 invalides retirés (une valeur invalide serait refusée par la colonne utf8mb4 en mode strict),
 * caractères de contrôle (C0, DEL, C1) et invisibles PARASITES retirés (liste fermée, 3e passe : jamais tout \p{Cf}, cf. corps).
 * Guillemets, `<`, `&`, `../`, `\` sont GARDÉS :
 * la valeur n'est jamais interprétée (comparée en PHP, liée par `$db->escape()`, échappée à l'affichage, neutralisée au journal).
 *
 * @param  mixed  $tag Tag brut
 * @return string      Tag nettoyé ('' si vide ou non scalaire)
 * @since  2.6.14
 */
function doli2shopCleanOrderTag($tag): string
{
    if (!is_scalar($tag)) {
        return '';
    }
    $tag = (string) $tag;
    if (!preg_match('//u', $tag)) {
        // UTF-8 invalide : octets invalides RETIRÉS (correctifs de review 2e passe, Blind L2 / Edge L2 : mb_convert_encoding() les
        // remplaçait par « ? »). Seules les séquences UTF-8 valides (RFC 3629) sont gardées ; aucune extension requise.
        preg_match_all('/[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}'
            . '|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}/s', $tag, $validSequences);
        $tag = implode('', $validSequences[0]);
        if (!preg_match('//u', $tag)) {
            // Défense (correctifs de review 3e passe, Gap MEDIUM-1) : jamais atteint avec l'expression ci-dessus ; si elle laissait
            // passer une séquence invalide, les preg_replace(/u) suivants rendraient null et le tag ENTIER serait vidé en silence
            // (exclusion perdue). Repli : seuls les octets ASCII sont gardés.
            $tag = (string) preg_replace('/[\x80-\xFF]/', '', $tag);
        }
    }
    // Contrôles C0 (hors blancs), DEL, contrôles C1 (U+0080 à U+009F) et invisibles PARASITES d'un copier-coller retirés : espace de
    // largeur nulle U+200B, BOM U+FEFF, trait d'union conditionnel U+00AD, gluon et opérateurs invisibles U+2060 à U+2064, marques
    // de sens U+200E/U+200F, U+202A à U+202E et U+2066 à U+2069. Correctifs de review 3e passe (Blind L3, Edge L1, Gap LOW-5,
    // Acceptance L2) : JAMAIS tout \p{Cf}, qui fusionnait des tags distincts : sont GARDÉS le liant sans chasse U+200D (émojis composés),
    // l'antiliant U+200C (persan, écritures indiennes), les sélecteurs de variante et les caractères d'étiquette U+E0020 à
    // U+E007F (drapeaux de sous-régions) ; les indicateurs régionaux (drapeaux) ne sont pas des Cf.
    $stripped = preg_replace('/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}-\x{009F}\x{00AD}\x{200B}\x{200E}\x{200F}'
        . '\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}]/u', '', $tag);
    if ($stripped !== null) {
        $tag = $stripped;
    }
    $clean = preg_replace('/\s+/u', ' ', $tag);
    return trim($clean !== null ? $clean : $tag);
}

/**
 * Compose un texte en forme NFC (accents décomposés ramenés à leur forme composée) par `Normalizer` (extension intl ou polyfill
 * déjà chargé). Sans `Normalizer`, ou si la composition échoue, le texte est rendu INCHANGÉ, sans erreur. Aucun repli d'accents.
 *
 * @param  string    $text                 Texte UTF-8
 * @param  bool|null $normalizerAvailable  null = détection réelle ; false force le chemin « sans Normalizer » (tests)
 * @return string
 * @since  2.6.14
 */
function doli2shopComposeNfc(string $text, ?bool $normalizerAvailable = null): string
{
    if ($normalizerAvailable === null) {
        $normalizerAvailable = class_exists('Normalizer', true) && method_exists('Normalizer', 'normalize');
    }
    if (!$normalizerAvailable) {
        return $text;
    }
    $composed = \Normalizer::normalize($text, \Normalizer::FORM_C);
    return is_string($composed) ? $composed : $text;
}

/**
 * Clé de COMPARAISON d'un tag Shopify : forme nettoyée (doli2shopCleanOrderTag()), composée en NFC si Normalizer existe, espaces
 * Unicode ramenées à une espace ordinaire, puis mise en minuscules (UTF-8 par mb_strtolower, repli strtolower). La comparaison des tags d'exclusion ignore la casse (D7, décision Q3).
 *
 * @param  mixed  $tag Tag brut
 * @return string      Clé normalisée ('' si vide)
 * @since  2.6.14
 */
function doli2shopNormalizeOrderTag($tag): string
{
    $clean = doli2shopCleanOrderTag($tag);
    // Correctif de review 2.6.14 (Edge MEDIUM-2, Blind F3) : un tag accentué copié depuis un Mac arrive en forme décomposée (NFD,
    // « e » + accent combinant) et ne correspondait pas au même tag composé (NFC) ; les espaces Unicode (U+00A0 insécable, U+2000 à
    // U+200A, U+202F, U+205F, U+3000...) sont ramenées à une espace ordinaire. Composition NFC par Normalizer (extension intl ou
    // polyfill déjà chargé) SEULEMENT s'il existe : sans lui, comportement inchangé, sans erreur. AUCUN repli d'accents :
    // « privée » et « privee » restent deux tags différents. Clé de comparaison seulement : la valeur enregistrée reste celle saisie.
    $clean = doli2shopComposeNfc($clean);
    $spaced = preg_replace('/[\s\p{Z}]+/u', ' ', $clean);
    if ($spaced !== null) {
        $clean = trim($spaced);
    }
    return function_exists('mb_strtolower') ? mb_strtolower($clean, 'UTF-8') : strtolower($clean);
}

/**
 * Analyse la saisie (ou la valeur stockée) des tags d'exclusion : séparateurs virgule et saut de ligne, tags nettoyés
 * (casse conservée), vides retirés, doublons retirés sans tenir compte de la casse (le premier saisi est gardé).
 * Limites D7 : au plus DOLI2SHOP_ORDER_EXCLUDED_TAGS_MAX_COUNT tags, DOLI2SHOP_ORDER_EXCLUDED_TAG_MAX_LENGTH caractères par
 * tag ; au-delà, `error` vaut 'too_many' ou 'too_long' (l'écran refuse alors l'enregistrement de l'onglet ; à la lecture,
 * la liste est appliquée telle quelle).
 *
 * @param  mixed $raw Saisie ou valeur stockée (chaîne ; tout autre type = liste vide)
 * @return array{tags: string[], error: string|null}
 * @since  2.6.14
 */
function doli2shopParseOrderExcludedTags($raw): array
{
    $result = array('tags' => array(), 'error' => null);
    if (!is_string($raw) || $raw === '') {
        return $result;
    }
    $seen = array();
    foreach (preg_split('/[,\r\n]+/', $raw) as $piece) {
        $tag = doli2shopCleanOrderTag($piece);
        if ($tag === '') {
            continue;
        }
        $key = doli2shopNormalizeOrderTag($tag);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $length = function_exists('mb_strlen') ? mb_strlen($tag, 'UTF-8') : strlen($tag);
        if ($length > DOLI2SHOP_ORDER_EXCLUDED_TAG_MAX_LENGTH && $result['error'] === null) {
            $result['error'] = 'too_long';
        }
        $result['tags'][] = $tag;
    }
    if (count($result['tags']) > DOLI2SHOP_ORDER_EXCLUDED_TAGS_MAX_COUNT && $result['error'] === null) {
        $result['error'] = 'too_many';
    }
    return $result;
}

/**
 * Valeur STOCKÉE d'une liste de tags d'exclusion (tags nettoyés, casse conservée, séparés par « , »).
 *
 * @param  string[] $tags Tags issus de doli2shopParseOrderExcludedTags()
 * @return string
 * @since  2.6.14
 */
function doli2shopFormatOrderExcludedTags(array $tags): string
{
    return implode(', ', $tags);
}

/**
 * La commande porte-t-elle un des tags d'exclusion ? Comparaison du tag ENTIER (jamais une sous-chaîne), insensible à
 * la casse et aux espaces de bord. `$orderTags` : tableau de chaînes (nœud GraphQL) ou chaîne séparée par des virgules
 * (corps d'un webhook REST). Liste d'exclusion vide : null sans lire `$orderTags` (D2).
 *
 * @param  mixed    $orderTags    Tags de la commande
 * @param  string[] $excludedTags Tags d'exclusion de la boutique
 * @return string|null            Le tag d'exclusion (tel que configuré) qui correspond, null sinon
 * @since  2.6.14
 */
function doli2shopOrderTagsMatchExclusion($orderTags, array $excludedTags): ?string
{
    if (empty($excludedTags)) {
        return null;
    }
    if (is_string($orderTags)) {
        $orderTags = explode(',', $orderTags);
    }
    if (!is_array($orderTags)) {
        return null;
    }
    $orderKeys = array();
    foreach ($orderTags as $orderTag) {
        $key = doli2shopNormalizeOrderTag($orderTag);
        if ($key !== '') {
            $orderKeys[$key] = true;
        }
    }
    foreach ($excludedTags as $excludedTag) {
        $key = doli2shopNormalizeOrderTag($excludedTag);
        if ($key !== '' && isset($orderKeys[$key])) {
            return (string) $excludedTag;
        }
    }
    return null;
}

/**
 * Tags d'exclusion des commandes d'une boutique (D6), lecteur UNIQUE :
 *  - boutique par défaut ou storeId <= 0 : constante DOLI2SHOP_ORDER_EXCLUDED_TAGS (valeur passée par l'appelant quand il
 *    l'a déjà lue pour la bonne entité, sinon getDolGlobalString() de l'entité courante) ;
 *  - boutique SECONDAIRE : SA ligne StoreSettings ORDER_EXCLUDED_TAGS, SANS repli sur le global (une exclusion héritée en
 *    silence ferait disparaître des commandes d'une autre boutique) ; sans ligne = liste vide.
 *
 * @param  object|null $storeSettings          StoreSettings (hasOverride, get) ; null = liste vide pour une secondaire
 * @param  int         $storeId                Boutique (0 = chemin historique)
 * @param  bool        $isDefaultStore         La boutique est la boutique par défaut
 * @param  string|null $defaultStoreRawValue   Valeur de la constante déjà lue pour l'entité (null = lecture globale)
 * @return string[]                            Tags (casse conservée), [] si aucun OU si les réglages sont illisibles :
 *                                             un appelant qui DÉCIDE d'un import lit doli2shopReadOrderExcludedTags()
 * @since  2.6.14
 */
function doli2shopGetOrderExcludedTags($storeSettings, $storeId, $isDefaultStore, $defaultStoreRawValue = null): array
{
    return doli2shopReadOrderExcludedTags($storeSettings, $storeId, $isDefaultStore, $defaultStoreRawValue)['tags'];
}

/**
 * Comme doli2shopGetOrderExcludedTags(), en distinguant l'ÉCHEC DE LECTURE des réglages d'une boutique secondaire (correctif
 * de review Edge M1, 2.6.14) : une erreur SQL de StoreSettings ne doit jamais valoir « liste vide » (les commandes à exclure
 * seraient importées : fail-open). `readable` = false : l'appelant refuse l'import en échec TRANSITOIRE (D3, fail-closed).
 *
 * @param  object|null $storeSettings        StoreSettings ; null = liste vide (lisible) pour une secondaire
 * @param  int         $storeId              Boutique (0 = chemin historique)
 * @param  bool        $isDefaultStore       La boutique est la boutique par défaut
 * @param  string|null $defaultStoreRawValue Valeur de la constante déjà lue pour l'entité (null = lecture globale)
 * @return array{tags: string[], readable: bool}
 * @since  2.6.14
 */
function doli2shopReadOrderExcludedTags($storeSettings, $storeId, $isDefaultStore, $defaultStoreRawValue = null): array
{
    $storeId = (int) $storeId;
    if ($storeId <= 0 || $isDefaultStore) {
        $raw = ($defaultStoreRawValue !== null) ? (string) $defaultStoreRawValue : getDolGlobalString('DOLI2SHOP_ORDER_EXCLUDED_TAGS');
    } else {
        if (!is_object($storeSettings)) {
            return array('tags' => array(), 'readable' => true);
        }
        // Lecture en lot des réglages de la boutique : false = erreur SQL (jamais confondue avec « aucune ligne »)
        if (method_exists($storeSettings, 'loadFailed') && $storeSettings->loadFailed($storeId)) {
            return array('tags' => array(), 'readable' => false);
        }
        if (!$storeSettings->hasOverride($storeId, 'ORDER_EXCLUDED_TAGS')) {
            return array('tags' => array(), 'readable' => true);
        }
        $raw = (string) $storeSettings->get($storeId, 'ORDER_EXCLUDED_TAGS', '');
    }
    return array('tags' => doli2shopParseOrderExcludedTags($raw)['tags'], 'readable' => true);
}

/**
 * Valeur de la zone de texte des tags d'exclusion (un tag par ligne), échappée FIDÈLEMENT pour le contenu d'un `<textarea>`
 * (correctif de review C1, 2.6.14). JAMAIS `dol_escape_htmltag()` : sans `$keepn` le cœur (18 à 24) écrit `\n` en LITTÉRAL
 * (un seul tag « a\nb » au réenregistrement : exclusion désactivée en silence) et, même avec, il retire `<b>`, décode les
 * entités : la valeur relue diffère de la valeur stockée. `htmlspecialchars` est rendu octet pour octet par le navigateur.
 *
 * @param  string[] $tags Tags (casse conservée)
 * @return string         Contenu HTML de la zone de texte
 * @since  2.6.14
 */
function doli2shopOrderExcludedTagsTextareaContent(array $tags): string
{
    return htmlspecialchars(implode("\n", $tags), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Recopier les tags Shopify dans la note privée de la commande importée (AC24, réglage
 * DOLI2SHOP_ORDER_TAGS_TO_PRIVATE_NOTE) ? Vaut 1 tant qu'aucune ligne n'existe (comportement historique inchangé). Boutique
 * secondaire : son override s'il existe, sinon la valeur de l'entité (héritage, comme les autres réglages de l'onglet).
 *
 * @param  object|null $storeSettings  StoreSettings (hasOverride, getInt)
 * @param  int         $storeId        Boutique (0 = chemin historique)
 * @param  bool        $isDefaultStore La boutique est la boutique par défaut
 * @return bool
 * @since  2.6.14
 */
function doli2shopOrderTagsToPrivateNoteEnabled($storeSettings, $storeId, $isDefaultStore): bool
{
    $storeId = (int) $storeId;
    if ($storeId > 0 && !$isDefaultStore && is_object($storeSettings) && $storeSettings->hasOverride($storeId, 'ORDER_TAGS_TO_PRIVATE_NOTE')) {
        return $storeSettings->getInt($storeId, 'ORDER_TAGS_TO_PRIVATE_NOTE', 1) !== 0;
    }
    return getDolGlobalInt('DOLI2SHOP_ORDER_TAGS_TO_PRIVATE_NOTE', 1) !== 0;
}

/**
 * Texte de statut quand la réception des commandes Shopify est désactivée (réglage « Sens de synchronisation ») :
 * sortie des tâches planifiées (rattrapage, import historique). Traduit dans la langue courante ; repli anglais
 * si aucun objet de langue n'est disponible (contexte cron sans chargement de langue).
 *
 * @param  object|null $langs Objet de langue Dolibarr (load, trans) ou null
 * @return string
 * @since  2.6.3
 */
function doli2shopOrderImportDisabledMessage($langs = null): string
{
    $fallback = 'Shopify order reception is disabled (Synchronization direction setting): no order is imported by this task.';
    if (!is_object($langs) || !method_exists($langs, 'trans')) {
        return $fallback;
    }
    if (method_exists($langs, 'load')) {
        $langs->load('doli2shop@doli2shop');
    }
    $text = (string) $langs->trans('OrdersImportDisabledNotice');
    return ($text === '' || $text === 'OrdersImportDisabledNotice') ? $fallback : $text;
}

/**
 * Champs de l'écran « Sens de synchronisation » (admin/syncoptions.php) : champ posté, constante
 * écrite, libellé du champ pour les messages d'erreur.
 *
 * Source unique de l'écran ET de son plan d'écriture : ajouter un champ ici suffit à le valider,
 * le comparer à ce qui était affiché et l'écrire.
 *
 * @return array<string,array{const:string,label:string,kind:string}>
 * @since  2.6.3
 */
function doli2shopSyncOptionsFields(): array
{
    return array(
        'sync_products_direction' => array('const' => 'DOLI2SHOP_SYNC_PRODUCTS_DIRECTION', 'label' => 'SyncProductsDirection', 'kind' => 'direction_or_empty'),
        'sync_orders_direction' => array('const' => 'DOLI2SHOP_SYNC_ORDERS_DIRECTION', 'label' => 'SyncOrdersDirection', 'kind' => 'direction'),
        'sync_payments_direction' => array('const' => 'DOLI2SHOP_SYNC_PAYMENTS_DIRECTION', 'label' => 'SyncPaymentsDirection', 'kind' => 'direction'),
        'sync_shipping_direction' => array('const' => 'DOLI2SHOP_SYNC_SHIPPING_DIRECTION', 'label' => 'SyncShippingDirection', 'kind' => 'direction'),
        'sync_stocks_direction' => array('const' => 'DOLI2SHOP_SYNC_STOCKS_DIRECTION', 'label' => 'SyncStocksDirection', 'kind' => 'direction'),
        'conflict_resolution_strategy' => array('const' => 'DOLI2SHOP_CONFLICT_RESOLUTION_STRATEGY', 'label' => 'ConflictResolutionStrategy', 'kind' => 'strategy'),
    );
}

/**
 * Vocabulaire des directions de synchronisation reconnu par l'écran.
 *
 * @return string[]
 * @since  2.6.3
 */
function doli2shopSyncOptionsDirections(): array
{
    return array('none', 'shopify_to_dolibarr', 'dolibarr_to_shopify', 'both');
}

/**
 * Direction produits stockée, rendue telle que l'écran la présélectionne : la valeur si elle est du
 * vocabulaire, '' (« Choisir… ») pour une constante absente OU hors vocabulaire. Jamais 'both' par
 * défaut : le défaut du MOTEUR (SyncFlowPolicy, restoreCronStatuses) n'est pas celui de l'écran.
 *
 * @param  string $storedValue Valeur lue en base ('' si absente)
 * @return string
 * @since  2.6.3
 */
function doli2shopSyncOptionsRecognizedProductsDirection($storedValue): string
{
    $storedValue = (string) $storedValue;
    return in_array($storedValue, doli2shopSyncOptionsDirections(), true) ? $storedValue : '';
}

/**
 * Valide ce qui est posté par l'écran « Sens de synchronisation ». Fonction pure.
 *
 * Produits : '' accepté (= « ne pas toucher ») en plus des quatre directions. Les autres directions
 * et la stratégie de conflit globale restent strictes (valeur vide refusée).
 *
 * @param  array $posted champ => valeur postée
 * @return array{values:array<string,string>,invalid:string[]} valeurs normalisées et champs invalides
 * @since  2.6.3
 */
function doli2shopSyncOptionsValidatePosted(array $posted): array
{
    $strategies = array('shopify_wins', 'dolibarr_wins', 'newest_wins', 'oldest_wins', 'manual_resolution');
    $values = array();
    $invalid = array();
    foreach (doli2shopSyncOptionsFields() as $field => $meta) {
        $value = array_key_exists($field, $posted) && is_scalar($posted[$field]) ? (string) $posted[$field] : '';
        $values[$field] = $value;
        if ($meta['kind'] === 'direction_or_empty') {
            $valid = ($value === '' || in_array($value, doli2shopSyncOptionsDirections(), true));
        } elseif ($meta['kind'] === 'direction') {
            $valid = in_array($value, doli2shopSyncOptionsDirections(), true);
        } else {
            $valid = in_array($value, $strategies, true);
        }
        if (!$valid) {
            $invalid[] = $field;
        }
    }
    return array('values' => $values, 'invalid' => $invalid);
}

/**
 * Option « Aucune synchronisation » d'un select de direction (commandes, paiements, expéditions, stock) qui ne la
 * propose pas, ajoutée UNIQUEMENT quand la constante enregistrée vaut `none` (valeur légitime du vocabulaire).
 *
 * Sans elle, une constante `none` s'affiche comme la première option (`shopify_to_dolibarr`), et le premier Enregistrer
 * qui change autre chose POSTE cette valeur affichée, différente de `none` : la constante est écrasée en silence (pour
 * le stock, cela active l'import du stock Shopify vers Dolibarr ; pour les commandes, cela rouvre la réception).
 * Pour toute autre valeur, l'écran est inchangé (aucune option ajoutée).
 *
 * @param  object $langs          Objet de langue (trans)
 * @param  string $displayedValue Valeur affichée du champ
 * @return string                 Balise <option> ou chaîne vide
 * @since  2.6.3
 */
function doli2shopSyncOptionsNoneOptionHtml($langs, $displayedValue): string
{
    if ((string) $displayedValue !== 'none') {
        return '';
    }
    return '<option value="none" selected>' . dol_escape_htmltag($langs->trans('NoSynchronization')) . '</option>';
}

/**
 * Bandeau d'avertissement natif (`warning`) de l'écran « Sens de synchronisation » quand la réception des commandes
 * Shopify est coupée (valeur `none`, `dolibarr_to_shopify`, hors vocabulaire, ou surcharge de flux équivalente) pour
 * l'entité affichée. Chaîne vide quand la réception est active. Texte seul.
 *
 * @param  object $langs  Objet de langue (trans)
 * @param  object $policy SyncFlowPolicy (isOrderImportEnabled)
 * @return string
 * @since  2.6.3
 */
function doli2shopSyncOptionsOrdersDisabledBannerHtml($langs, $policy): string
{
    if ($policy->isOrderImportEnabled(0)) {
        return '';
    }
    return '<div class="warning"><i class="fa fa-exclamation-triangle"></i> ' . dol_escape_htmltag($langs->trans('OrdersImportDisabledWarning')) . '</div><br>';
}

/**
 * Plan d'écriture de l'écran « Sens de synchronisation » : uniquement les constantes que
 * l'utilisateur a CHANGÉES. Fonction pure.
 *
 * La comparaison se fait à la valeur AFFICHÉE (pas à la valeur stockée) : une constante absente
 * affichée avec son défaut puis re-postée à l'identique n'est pas écrite — sinon le défaut
 * d'affichage deviendrait un réglage explicite à la première sauvegarde. Une valeur vide
 * (direction produits « Choisir… ») n'écrit jamais rien.
 *
 * `cronAction` vaut 'apply' seulement si la direction produits a changé : c'est alors à
 * doli2shopApplyProductCrons() de ne toucher que les CRONs dont l'état attendu change.
 *
 * @param  array $posted    Valeurs postées validées (doli2shopSyncOptionsValidatePosted()['values'])
 * @param  array $displayed champ => valeur affichée (direction produits : '' si non configurée)
 * @return array{writes:array<string,string>,cronAction:string,previousProductsDirection:string,newProductsDirection:string}
 * @since  2.6.3
 */
function doli2shopSyncOptionsPlanSave(array $posted, array $displayed): array
{
    $writes = array();
    foreach (doli2shopSyncOptionsFields() as $field => $meta) {
        if (!array_key_exists($field, $posted)) {
            continue;
        }
        $value = (string) $posted[$field];
        if ($value === '') {
            continue;
        }
        $shown = isset($displayed[$field]) ? (string) $displayed[$field] : '';
        if ($value === $shown) {
            continue;
        }
        $writes[$meta['const']] = $value;
    }
    $productsConst = 'DOLI2SHOP_SYNC_PRODUCTS_DIRECTION';
    $changed = array_key_exists($productsConst, $writes);
    return array(
        'writes' => $writes,
        'cronAction' => $changed ? 'apply' : 'none',
        'previousProductsDirection' => isset($displayed['sync_products_direction']) ? (string) $displayed['sync_products_direction'] : '',
        'newProductsDirection' => $changed ? $writes[$productsConst] : '',
    );
}

/**
 * Retrouve les CRONs produits de l'entité : SÉLECTEUR UNIQUE de tous les écrivains (onglet Produits, Options
 * de synchronisation, activation du module). Par `objectname` (ImportProductsCron, ShopifyProductImportCron)
 * + `module_name = 'doli2shop'` + `entity`, sur TOUTES les lignes portant cet objet (doublons compris) : ni le
 * libellé (renommable, traduit) ni un `classesname LIKE` ne servent plus de clé. Un CRON introuvable est
 * journalisé (WARNING).
 *
 * @param  object $db     DoliDB (query, escape, fetch_object, num_rows)
 * @param  int    $entity Entité
 * @return array{export:array<int,array{rowid:int,status:int,label:string}>,import:array<int,array{rowid:int,status:int,label:string}>,error:bool}
 * @since  2.6.3
 */
function doli2shopFindProductCrons($db, int $entity): array
{
    $found = array('export' => array(), 'import' => array(), 'error' => false);
    $objects = array('export' => 'ImportProductsCron', 'import' => 'ShopifyProductImportCron');
    foreach ($objects as $role => $objectName) {
        $sql = 'SELECT rowid, status, label FROM ' . MAIN_DB_PREFIX . 'cronjob'
            . " WHERE module_name = 'doli2shop'"
            . " AND objectname = '" . $db->escape($objectName) . "'"
            . ' AND entity = ' . (int) $entity
            . ' ORDER BY rowid';
        $resql = $db->query($sql);
        if (!$resql) {
            $found['error'] = true;
            dol_syslog('doli2shopFindProductCrons - recherche du CRON ' . $role . ' en erreur : ' . $db->lasterror(), LOG_ERR);
            continue;
        }
        while ($row = $db->fetch_object($resql)) {
            $found[$role][] = array('rowid' => (int) $row->rowid, 'status' => (int) $row->status, 'label' => (string) $row->label);
        }
        if (empty($found[$role])) {
            dol_syslog('doli2shopFindProductCrons - CRON produits ' . $role . ' introuvable (entité ' . (int) $entity . ')', LOG_WARNING);
        }
    }
    return $found;
}

/**
 * Raisons de refus du gate de licence qui NE sont PAS un refus de la boutique mais une panne du serveur de
 * licences (injoignable, exception, fail-open épuisé) : l'état attendu des CRONs ne bascule pas sur une panne
 * passagère. Le CRON, lui, re-vérifie le gate à chaque exécution.
 *
 * ⚠️ `failopen_expired` est un BLOCAGE VOULU du gate (serveur injoignable depuis plus longtemps que la fenêtre tolérée :
 * le CRON stoppe lui-même la boutique), pourtant il est COMPTÉ ici : c'est toujours une indisponibilité du serveur de
 * licences, pas un verdict sur la boutique. Seuls les verdicts du serveur (`license_invalid_or_not_found`,
 * `sync_gate_active`, `no_shop_domain`) sortent la boutique de l'union. Conséquence assumée : les CRONs peuvent rester
 * actifs pour une boutique que le gate bloque ; ils la sautent à chaque passage, sans effet.
 *
 * @return string[]
 * @since  2.6.3
 */
function doli2shopProductCronTransientGateReasons(): array
{
    return array('api_unreachable', 'api_exception', 'failopen_expired');
}

/**
 * Boutiques que le CRON produits TRAITERA : même règle que `ImportProductsCron::executeCron()` — boutiques
 * actives (`getAll(true)`), identifiants complets (domaine ET jeton), licence autorisée (gate réel, sauf panne
 * du serveur de licences). Aucune boutique active = chemin de repli du CRON (un seul passage, sens global),
 * représenté par l'identifiant 0.
 *
 * @param  object        $storeService StoreService (getAllOrNull ou getAll)
 * @param  callable|null $eligibility  Gate de licence par boutique (défaut doli2shopStoreSyncAllowed) ; retour allowed/reason
 * @return int[]|null                  Identifiants (0 = repli global), null si les boutiques n'ont pas pu être lues
 * @since  2.6.3
 */
function doli2shopProductCronStoreIds($storeService, $eligibility = null)
{
    if ($eligibility === null) {
        $eligibility = 'doli2shopStoreSyncAllowed';
    }
    $stores = method_exists($storeService, 'getAllOrNull') ? $storeService->getAllOrNull(true) : $storeService->getAll(true);
    if ($stores === null) {
        return null;
    }
    if (empty($stores)) {
        return array(0);
    }
    $storeIds = array();
    foreach ($stores as $store) {
        if (empty($store->access_token) || empty($store->shop_domain)) {
            continue;
        }
        $gate = $eligibility($store);
        $reason = isset($gate['reason']) ? (string) $gate['reason'] : '';
        if (empty($gate['allowed']) && !in_array($reason, doli2shopProductCronTransientGateReasons(), true)) {
            continue;
        }
        $storeIds[] = (int) $store->rowid;
    }
    return $storeIds;
}

/**
 * État attendu (actif ou non) des deux CRONs produits : UNION des sens effectifs de toutes les boutiques que
 * le CRON traitera, lus par SyncFlowPolicy (la source même du moteur).
 *
 *  - Export actif  ⇔ au moins une boutique dont `isAllowed(FLOW_PRODUCT_UPDATE, 'dolibarr_to_shopify')` ;
 *  - Import actif  ⇔ au moins une boutique dont `isAllowed(FLOW_PRODUCT_CREATE OU FLOW_PRODUCT_UPDATE,
 *    'shopify_to_dolibarr')` (identique à ShopifyProductImporter::isImportEnabled()).
 *
 * Aucune boutique active : sens global (identifiant 0). Boutiques actives mais aucune traitable : les deux CRONs
 * sont attendus à l'arrêt.
 *
 * @param  object $db     DoliDB
 * @param  int    $entity Entité
 * @param  array  $deps   Injection pour les tests : 'storeService', 'policy' (isAllowed), 'eligibility' (callable)
 * @return array{export:bool,import:bool}|null null si les boutiques n'ont pas pu être lues (aucune décision)
 * @since  2.6.3
 */
function doli2shopComputeExpectedProductCrons($db, int $entity, array $deps = array())
{
    if (isset($deps['storeService'])) {
        $storeService = $deps['storeService'];
    } else {
        require_once dirname(__FILE__) . '/../class/storeservice.class.php';
        $storeService = new StoreService($db, $entity);
    }
    if (isset($deps['policy'])) {
        $policy = $deps['policy'];
    } else {
        require_once dirname(__FILE__) . '/../class/syncflowpolicy.class.php';
        $policy = new SyncFlowPolicy($db, $entity);
    }

    $storeIds = doli2shopProductCronStoreIds($storeService, isset($deps['eligibility']) ? $deps['eligibility'] : null);
    if ($storeIds === null) {
        dol_syslog('doli2shopComputeExpectedProductCrons - boutiques illisibles (entité ' . (int) $entity . '), état attendu non calculé', LOG_WARNING);
        return null;
    }

    $expected = array('export' => false, 'import' => false);
    foreach ($storeIds as $storeId) {
        if ($policy->isAllowed(SyncFlowPolicy::FLOW_PRODUCT_UPDATE, 'dolibarr_to_shopify', $storeId)) {
            $expected['export'] = true;
        }
        if ($policy->isAllowed(SyncFlowPolicy::FLOW_PRODUCT_CREATE, 'shopify_to_dolibarr', $storeId)
            || $policy->isAllowed(SyncFlowPolicy::FLOW_PRODUCT_UPDATE, 'shopify_to_dolibarr', $storeId)) {
            $expected['import'] = true;
        }
    }
    return $expected;
}

/**
 * Nom de la constante qui mémorise le DERNIER état attendu des CRONs produits (JSON {"export":bool,"import":bool}),
 * écrit à chaque alignement ou recalcul. Sert d'état « avant » aux événements de vie des boutiques : comparer à un
 * recalcul en direct verrait déjà le verdict frais du serveur de licences (une licence renouvelée après l'expiration du
 * cache ne ferait alors rien bouger).
 *
 * @return string
 * @since  2.6.3
 */
function doli2shopProductCronsExpectedConstName(): string
{
    return 'DOLI2SHOP_PRODUCT_CRONS_EXPECTED_STATE';
}

/**
 * Dernier état attendu mémorisé, ou null (jamais mémorisé, illisible, hors format).
 *
 * @return array{export:bool,import:bool}|null
 * @since  2.6.3
 */
function doli2shopProductCronsStoredExpected()
{
    $raw = getDolGlobalString(doli2shopProductCronsExpectedConstName());
    if ($raw === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || !isset($decoded['export'], $decoded['import']) || !is_bool($decoded['export']) || !is_bool($decoded['import'])) {
        return null;
    }
    return array('export' => $decoded['export'], 'import' => $decoded['import']);
}

/**
 * Mémorise l'état attendu (après alignement ou recalcul). Jamais bloquant.
 *
 * @param  object $db     DoliDB
 * @param  int    $entity Entité
 * @param  array  $state  {export:bool, import:bool}
 * @return void
 * @since  2.6.3
 */
function doli2shopProductCronsStoreExpected($db, int $entity, array $state)
{
    try {
        dolibarr_set_const($db, doli2shopProductCronsExpectedConstName(), json_encode(array('export' => (bool) $state['export'], 'import' => (bool) $state['import'])), 'chaine', 0, '', $entity);
    } catch (\Throwable $e) {
        dol_syslog('doli2shopProductCronsStoreExpected - ' . $e->getMessage(), LOG_WARNING);
    }
}

/**
 * Gate de licence HORS RÉSEAU (cache de licence puis statut persisté) : même verdict que le gate réel quand le cache est
 * frais, sans jamais interroger le serveur. Boutique par défaut : indulgente (comme le gate réel sans date d'arrêt signée).
 * Secondaire : refusée si le cache dit « non valide », sinon selon `license_status` persisté (`invalid` = refusée).
 *
 * @param  object $store Boutique
 * @return array{allowed:bool,status:string,reason:string}
 * @since  2.6.3
 */
function doli2shopStoreSyncAllowedOffline($store): array
{
    if (!empty($store->is_default)) {
        return array('allowed' => true, 'status' => 'unknown', 'reason' => 'offline_default_store');
    }
    $cached = doli2shopReadCachedLicenseStatus((string) ($store->shop_domain ?? ''));
    if (is_array($cached)) {
        $valid = isset($cached['valid']) && $cached['valid'] === true;
        return array('allowed' => $valid, 'status' => $valid ? 'valid' : 'invalid', 'reason' => $valid ? 'offline_cache_valid' : 'license_invalid_or_not_found');
    }
    $persisted = (string) ($store->license_status ?? 'unknown');
    return array('allowed' => $persisted !== 'invalid', 'status' => $persisted, 'reason' => $persisted === 'invalid' ? 'license_invalid_or_not_found' : 'offline_persisted');
}

/**
 * Date d'arrêt de synchronisation vérifiée, lue HORS RÉSEAU et SANS ÉCRITURE : même chaîne que
 * doli2shopGetVerifiedSyncStopDeadline(), mais la clé publique n'est lue que dans son cache local (le gate réel
 * la télécharge et la persiste quand elle manque : impossible ici).
 *
 * @param  array  $licenseStatus Réponse licence (cache frais)
 * @param  string $shopDomain    Domaine de la boutique
 * @return array{state:string,deadline:?int} state : 'none' (aucune date signée exploitable : gate inactif), 'deadline'
 *                                           (date vérifiée), 'unknown' (date présente mais clé publique non disponible hors réseau)
 * @since  2.6.3
 */
function doli2shopGetVerifiedSyncStopDeadlineOffline(array $licenseStatus, $shopDomain): array
{
    $rawValue = $licenseStatus['sync_stops_at'] ?? null;
    if (empty($rawValue) || !is_string($rawValue)) {
        return array('state' => 'none', 'deadline' => null);
    }
    $keyId = (string) ($licenseStatus['sync_stops_at_key_id'] ?? '');
    $signatureHex = (string) ($licenseStatus['sync_stops_at_signature'] ?? '');
    if ($keyId === '' || $signatureHex === '') {
        return array('state' => 'none', 'deadline' => null);
    }
    if (!preg_match('/^[a-f0-9]{8,64}$/', $keyId)) {
        return array('state' => 'none', 'deadline' => null);
    }
    $cachedId = getDolGlobalString('DOLI2SHOP_SYNCGATE_PUBKEY_ID', '');
    $cachedPem = getDolGlobalString('DOLI2SHOP_SYNCGATE_PUBKEY_PEM', '');
    if ($cachedId !== $keyId || $cachedPem === '') {
        return array('state' => 'unknown', 'deadline' => null);
    }
    if (!doli2shopVerifySyncGateSignature((string) $shopDomain, $rawValue, $signatureHex, $cachedPem)) {
        return array('state' => 'none', 'deadline' => null);
    }
    $deadline = doli2shopGetSyncStopDeadline($licenseStatus);
    return $deadline === null ? array('state' => 'none', 'deadline' => null) : array('state' => 'deadline', 'deadline' => $deadline);
}

/**
 * Verdict du gate de licence calculé HORS RÉSEAU et SANS ÉCRITURE, branche par branche comme doli2shopStoreSyncAllowed()
 * quand la branche ne demande pas le réseau, sinon indéterminé. `allowed` est TRI-ÉTAT : true / false / null (non lisible
 * hors réseau : jamais un `true` inventé).
 * - pas de boutique, secondaire sans domaine, défaut sans domaine : verdict du gate réel ;
 * - cache de licence frais (5 min) : secondaire = `valid` ; défaut = date d'arrêt signée (aucune, future ou dépassée) ;
 * - sans cache frais : secondaire = statut persisté (`valid`/`invalid`, sinon null) ; défaut = null (le gate réel
 *   interrogerait le serveur, ou le fail-open borné).
 * Ne remplace PAS doli2shopStoreSyncAllowedOffline() (booléen, inchangé), gate hors réseau de ses appelants (emplacements,
 * file de push, état attendu des tâches planifiées) ; les tâches planifiées elles-mêmes appellent doli2shopStoreSyncAllowed().
 *
 * @param  object|null $store Boutique
 * @return array{allowed:?bool,status:string,reason:string}
 * @since  2.6.3
 */
function doli2shopStoreSyncGateOfflineState($store): array
{
    if ($store === null) {
        return array('allowed' => true, 'status' => 'unknown', 'reason' => 'no_store_context');
    }
    $shopDomain = (string) ($store->shop_domain ?? '');

    if (!empty($store->is_default)) {
        if (empty($shopDomain)) {
            return array('allowed' => true, 'status' => 'unknown', 'reason' => 'no_shop_domain_default');
        }
        $cached = doli2shopReadCachedLicenseStatus($shopDomain);
        if (!is_array($cached)) {
            return array('allowed' => null, 'status' => 'unknown', 'reason' => 'offline_unreadable');
        }
        $stop = doli2shopGetVerifiedSyncStopDeadlineOffline($cached, $shopDomain);
        if ($stop['state'] === 'unknown') {
            return array('allowed' => null, 'status' => 'unknown', 'reason' => 'offline_unreadable');
        }
        if ($stop['state'] === 'none') {
            return array('allowed' => true, 'status' => 'unknown', 'reason' => 'no_sync_gate_date');
        }
        if (time() < (int) $stop['deadline']) {
            return array('allowed' => true, 'status' => 'unknown', 'reason' => 'within_grace_period');
        }
        return array('allowed' => false, 'status' => 'invalid', 'reason' => 'sync_gate_active');
    }

    if (empty($shopDomain)) {
        return array('allowed' => false, 'status' => 'invalid', 'reason' => 'no_shop_domain');
    }
    $cached = doli2shopReadCachedLicenseStatus($shopDomain);
    if (is_array($cached)) {
        $valid = isset($cached['valid']) && $cached['valid'] === true;
        return array('allowed' => $valid, 'status' => $valid ? 'valid' : 'invalid', 'reason' => $valid ? 'license_valid' : 'license_invalid_or_not_found');
    }
    $persisted = (string) ($store->license_status ?? 'unknown');
    if ($persisted === 'valid') {
        return array('allowed' => true, 'status' => 'valid', 'reason' => 'offline_persisted');
    }
    if ($persisted === 'invalid') {
        return array('allowed' => false, 'status' => 'invalid', 'reason' => 'offline_persisted');
    }
    return array('allowed' => null, 'status' => 'unknown', 'reason' => 'offline_unreadable');
}

/**
 * Paramètres de lecture des boutiques pour la section « sens de synchronisation » : boutiques illisibles (requête en
 * échec, que getAll() avale) et nombre de boutiques inactives. Lecture seule.
 *
 * @param  object $storeService  StoreService
 * @param  array  $activeStores  Boutiques actives déjà chargées par la page
 * @return array{storesUnreadable:bool,inactiveStoresCount?:int}
 * @since  2.6.3
 */
function doli2shopSyncFlowReportStoreDeps($storeService, array $activeStores): array
{
    $everyStore = $storeService->getAllOrNull(false);
    $activeOrNull = $storeService->getAllOrNull(true);
    if ($everyStore === null || $activeOrNull === null) {
        return array('storesUnreadable' => true);
    }
    return array('storesUnreadable' => false, 'inactiveStoresCount' => max(0, count($everyStore) - count($activeStores)));
}

/**
 * État attendu « AVANT » un événement de vie des boutiques ou un enregistrement : le dernier état MÉMORISÉ s'il existe ;
 * à défaut (première fois), un calcul HORS RÉSEAU (jamais le serveur de licences). Attrape `\Throwable` : null = inconnu
 * (rien ne sera appliqué), jamais d'exception vers l'écran.
 *
 * @param  object $db     DoliDB
 * @param  int    $entity Entité
 * @param  array  $deps   Injection pour les tests (doli2shopComputeExpectedProductCrons)
 * @return array{export:bool,import:bool}|null
 * @since  2.6.3
 */
function doli2shopProductCronsBeforeState($db, int $entity, array $deps = array())
{
    try {
        $stored = doli2shopProductCronsStoredExpected();
        if ($stored !== null) {
            return $stored;
        }
        if (!isset($deps['eligibility'])) {
            $deps['eligibility'] = 'doli2shopStoreSyncAllowedOffline';
        }
        return doli2shopComputeExpectedProductCrons($db, $entity, $deps);
    } catch (\Throwable $e) {
        dol_syslog('doli2shopProductCronsBeforeState - ' . $e->getMessage(), LOG_WARNING);
        return null;
    }
}

/**
 * Recalcule l'état attendu des CRONs produits APRÈS un événement de vie des boutiques (connexion OAuth, fiche boutique
 * enregistrée, boutique activée / désactivée / supprimée, licence liée ou vérifiée, personnalisations réinitialisées) et
 * l'applique par le point unique : même règle avant/après que les écrans. L'appelant calcule `$expectedBefore`
 * (doli2shopComputeExpectedProductCrons()) AVANT l'événement. Jamais bloquant : une exception est journalisée et rendue
 * comme « rien appliqué » ; l'événement lui-même (déjà validé) n'est jamais annulé.
 *
 * @param  object     $db             DoliDB
 * @param  int        $entity         Entité
 * @param  array|null $expectedBefore État attendu calculé avant l'événement (null = inconnu : rien n'est fait)
 * @param  int        $userId         Utilisateur (fk_user_mod)
 * @param  array      $deps           Injection pour les tests (doli2shopComputeExpectedProductCrons)
 * @return array                      Retour de doli2shopApplyProductCrons() (+ `error` = true si exception)
 * @since  2.6.3
 */
function doli2shopRealignProductCrons($db, int $entity, $expectedBefore, int $userId = 0, array $deps = array()): array
{
    try {
        if (class_exists('StoreSettings')) {
            \StoreSettings::clearCache();
        }
        $expectedAfter = doli2shopComputeExpectedProductCrons($db, $entity, $deps);
        $result = doli2shopApplyProductCrons($db, $entity, $expectedBefore, $expectedAfter, $userId);
        // État « avant » du prochain événement : mémorisé SEULEMENT si l'application est complète (aucun UPDATE en échec,
        // aucun CRON introuvable) et si l'état d'avant était connu ; sinon la constante reste inchangée et l'événement
        // suivant réessaie.
        if (is_array($expectedAfter) && is_array($expectedBefore) && empty($result['failed']) && empty($result['notFound'])) {
            doli2shopProductCronsStoreExpected($db, $entity, $expectedAfter);
        }
        return $result;
    } catch (\Throwable $e) {
        dol_syslog('doli2shopRealignProductCrons - exception : ' . $e->getMessage(), LOG_ERR);
        return array('applied' => false, 'activated' => array(), 'deactivated' => array(), 'notFound' => array(), 'failed' => array(), 'differs' => array(), 'error' => true);
    }
}

/**
 * Applique l'état attendu aux deux CRONs produits — règle : n'agir sur un CRON que si son ÉTAT ATTENDU change
 * (avant → après) ET si son statut courant diffère de l'état voulu. Un CRON mis en pause volontairement dont
 * l'état attendu ne change pas le reste (il est seulement SIGNALÉ dans `differs`). Un CRON archivé (statut 2) n'est
 * jamais touché. Toutes les lignes d'un même `objectname` sont alignées (doublons compris).
 *
 * `$fullAlignment = true` = alignement COMPLET (activation du module : les CRONs viennent d'être recréés) : chaque
 * CRON non archivé est ramené à l'état attendu, `$expectedBefore` est ignoré. Sinon, un `$expectedBefore` nul signifie
 * « état d'avant INCONNU » (boutiques illisibles avant l'enregistrement) : aucune requête, jamais un alignement.
 * `$expectedAfter === null` (boutiques illisibles après) : aucune requête.
 *
 * @param  object     $db             DoliDB
 * @param  int        $entity         Entité
 * @param  array|null $expectedBefore État attendu AVANT l'enregistrement (null = inconnu : rien n'est fait, hors alignement complet)
 * @param  array|null $expectedAfter  État attendu APRÈS l'enregistrement (persisté, transaction validée)
 * @param  int        $userId         Utilisateur à inscrire dans fk_user_mod (0 = colonne laissée telle quelle)
 * @param  bool       $fullAlignment  Alignement complet (activation du module), indépendant de `$expectedBefore`
 * @return array{applied:bool,activated:string[],deactivated:string[],notFound:string[],failed:string[],differs:array}
 *         differs : CRONs non touchés (état attendu inchangé) dont le statut réel diffère de l'état attendu
 * @since  2.6.3
 */
function doli2shopApplyProductCrons($db, int $entity, $expectedBefore, $expectedAfter, int $userId = 0, bool $fullAlignment = false): array
{
    $result = array('applied' => false, 'activated' => array(), 'deactivated' => array(), 'notFound' => array(), 'failed' => array(), 'differs' => array());
    if (!is_array($expectedAfter)) {
        return $result;
    }
    $full = $fullAlignment;
    if (!$full) {
        if (!is_array($expectedBefore)) {
            return $result;
        }
        if ($expectedBefore['export'] === $expectedAfter['export'] && $expectedBefore['import'] === $expectedAfter['import']) {
            return $result;
        }
    }
    $result['applied'] = true;

    $names = array('export' => 'ProductsExport (Dolibarr→Shopify)', 'import' => 'ProductsImport (Shopify→Dolibarr)');
    $crons = doli2shopFindProductCrons($db, $entity);
    foreach ($names as $role => $name) {
        $shouldBeActive = (bool) $expectedAfter[$role];
        $wanted = $shouldBeActive ? 1 : 0;
        if (!$full && $expectedBefore[$role] === $shouldBeActive) {
            // l'état attendu de ce CRON ne change pas : on ne le touche pas — mais si son statut réel diffère
            // de l'état attendu (CRON mis en pause volontairement), on le SIGNALE sans le corriger
            foreach ($crons[$role] as $cron) {
                if (($cron['status'] === 0 || $cron['status'] === 1) && $cron['status'] !== $wanted) {
                    $result['differs'][] = array('name' => $name, 'expectedActive' => $shouldBeActive);
                }
            }
            continue;
        }
        if (empty($crons[$role])) {
            $result['notFound'][] = $name;
            continue;
        }
        foreach ($crons[$role] as $cron) {
            // statut 2 = archivé (Cronjob::STATUS_ARCHIVED, cœurs 18 et 24) : jamais touché
            if (($cron['status'] !== 0 && $cron['status'] !== 1) || $cron['status'] === $wanted) {
                continue;
            }
            // tms : ON UPDATE CURRENT_TIMESTAMP dans llx_cronjob (18 et 24) ; fk_user_mod existe dans les deux
            $sql = 'UPDATE ' . MAIN_DB_PREFIX . 'cronjob SET status = ' . $wanted
                . ($userId > 0 ? ', fk_user_mod = ' . $userId : '')
                . ' WHERE rowid = ' . (int) $cron['rowid'] . ' AND entity = ' . (int) $entity;
            if ($db->query($sql)) {
                $result[$shouldBeActive ? 'activated' : 'deactivated'][] = $name;
                dol_syslog('doli2shopApplyProductCrons - CRON ' . $name . ' status=' . $wanted . ' (union des boutiques)', LOG_INFO);
            } else {
                $result['failed'][] = $name;
                dol_syslog('doli2shopApplyProductCrons - échec CRON ' . $name . ' : ' . $db->lasterror(), LOG_WARNING);
            }
        }
    }
    return $result;
}

/**
 * Messages à afficher pour le résultat de doli2shopApplyProductCrons() : [texte, type]
 * (type 'mesgs' | 'warnings' | 'errors'). Aucun message si la direction n'a pas changé.
 *
 * @param  object $langs  Translate
 * @param  array  $result Retour de doli2shopApplyProductCrons()
 * @return array<int,array{0:string,1:string}>
 * @since  2.6.3
 */
function doli2shopProductCronMessages($langs, array $result): array
{
    $messages = array();
    if (empty($result['applied'])) {
        if (!empty($result['error'])) {
            $messages[] = array($langs->trans('CronUpdateFailed', doli2shopTransParam('ProductsExport / ProductsImport')), 'warnings');
        }
        return $messages;
    }
    if (!empty($result['activated'])) {
        $messages[] = array($langs->trans('CronProductsActivated', doli2shopTransParam(implode(', ', $result['activated']))), 'mesgs');
    }
    if (!empty($result['deactivated'])) {
        $messages[] = array($langs->trans('CronProductsDeactivated', doli2shopTransParam(implode(', ', $result['deactivated']))), 'warnings');
    }
    if (!empty($result['notFound'])) {
        $messages[] = array($langs->trans('CronNotFound', doli2shopTransParam(implode(', ', $result['notFound']))), 'warnings');
    }
    if (!empty($result['failed'])) {
        $messages[] = array($langs->trans('CronUpdateFailed', doli2shopTransParam(implode(', ', $result['failed']))), 'warnings');
    }
    if ($messages === array()) {
        $messages[] = array($langs->trans('CronNoneChanged'), 'mesgs');
    }
    // CRON non touché (état attendu inchangé) dont le statut réel diffère de l'attente de la direction :
    // signalé, jamais corrigé (une pause volontaire est respectée)
    if (!empty($result['differs'])) {
        foreach ($result['differs'] as $differ) {
            if (!empty($differ['expectedActive'])) {
                $messages[] = array($langs->trans('CronPausedButExpectedActive', doli2shopTransParam($differ['name'])), 'warnings');
            } else {
                $messages[] = array($langs->trans('CronActiveButExpectedInactive', doli2shopTransParam($differ['name'])), 'warnings');
            }
        }
    }
    return $messages;
}

/**
 * Affiche les messages de doli2shopProductCronMessages() (setEventMessages par défaut ; `$emit` injectable
 * pour les tests, même signature).
 *
 * @param  object        $langs  Translate
 * @param  array         $result Retour de doli2shopApplyProductCrons()
 * @param  callable|null $emit   Émetteur (texte, erreurs, type) ; défaut setEventMessages
 * @return void
 * @since  2.6.3
 */
function doli2shopEmitProductCronMessages($langs, array $result, $emit = null)
{
    if ($emit === null) {
        $emit = 'setEventMessages';
    }
    foreach (doli2shopProductCronMessages($langs, $result) as $message) {
        $emit($message[0], null, $message[1]);
    }
}

/**
 * Message d'erreur « valeur invalide » nommant le champ de l'écran « Sens de synchronisation ».
 *
 * @param  object $langs Translate
 * @param  string $field Champ (clé de doli2shopSyncOptionsFields())
 * @return string
 * @since  2.6.3
 */
function doli2shopSyncOptionsInvalidMessage($langs, $field): string
{
    $labels = array(
        'sync_products_direction' => $langs->trans('SyncProductsDirection'),
        'sync_orders_direction' => $langs->trans('SyncOrdersDirection'),
        'sync_payments_direction' => $langs->trans('SyncPaymentsDirection'),
        'sync_shipping_direction' => $langs->trans('SyncShippingDirection'),
        'sync_stocks_direction' => $langs->trans('SyncStocksDirection'),
        'conflict_resolution_strategy' => $langs->trans('ConflictResolutionStrategy'),
    );
    return $langs->trans('InvalidValue') . ': ' . (isset($labels[$field]) ? $labels[$field] : '');
}

/**
 * Valeurs de l'écran « Sens de synchronisation » telles qu'elles sont AFFICHÉES — SOURCE UNIQUE du rendu
 * ET du plan d'écriture : constante lue (défaut d'affichage si absente) pour les cinq réglages historiques,
 * '' (« Sélectionner… ») pour la direction produits quand la constante est absente ou hors vocabulaire.
 * Le défaut du sens du stock vient de SyncFlowPolicy::DEFAULT_STOCKS_DIRECTION (classe chargée par l'appelant).
 *
 * @return array<string,string>
 * @since  2.6.3
 */
function doli2shopSyncOptionsReadDisplayedValues(): array
{
    return array(
        'sync_products_direction' => doli2shopSyncOptionsRecognizedProductsDirection(getDolGlobalString('DOLI2SHOP_SYNC_PRODUCTS_DIRECTION')),
        'sync_orders_direction' => getDolGlobalString('DOLI2SHOP_SYNC_ORDERS_DIRECTION', 'shopify_to_dolibarr'),
        'sync_payments_direction' => getDolGlobalString('DOLI2SHOP_SYNC_PAYMENTS_DIRECTION', 'shopify_to_dolibarr'),
        'sync_shipping_direction' => getDolGlobalString('DOLI2SHOP_SYNC_SHIPPING_DIRECTION', 'both'),
        'sync_stocks_direction' => getDolGlobalString('DOLI2SHOP_SYNC_STOCKS_DIRECTION', SyncFlowPolicy::DEFAULT_STOCKS_DIRECTION),
        'conflict_resolution_strategy' => getDolGlobalString('DOLI2SHOP_CONFLICT_RESOLUTION_STRATEGY', 'newest_wins'),
    );
}

/**
 * Direction produits postée par l'onglet « Produits », rapprochée de celle enregistrée pour la boutique
 * affichée : LIT la direction précédente dans StoreSettings (override de la boutique, sinon constante
 * globale) puis délègue à doli2shopProductsTabResolveDirection(). Seul point d'appel de l'écran.
 *
 * @param  object $storeSettings   StoreSettings (get)
 * @param  int    $storeId         Boutique affichée (0 = aucune)
 * @param  string $postedDirection Valeur postée
 * @param  bool   $isDefaultStore  Boutique affichée = boutique par défaut
 * @return array{status:string,direction:string,previous:string}
 * @since  2.6.3
 */
function doli2shopProductsTabPlanDirection($storeSettings, int $storeId, $postedDirection, $isDefaultStore = false): array
{
    // Boutique par défaut (ou aucune boutique) : constante GLOBALE, comme doli2shopSaveTabValues() qui y écrit
    // et doli2shopIsProductImportConfirmed() qui la lit ; secondaire : son override, sinon la constante globale.
    if ($isDefaultStore || $storeId <= 0) {
        $stored = getDolGlobalString('DOLI2SHOP_SYNC_PRODUCTS_DIRECTION');
    } else {
        $stored = $storeSettings->get($storeId, 'SYNC_PRODUCTS_DIRECTION', '');
    }
    return doli2shopProductsTabResolveDirection($postedDirection, $stored);
}

/**
 * Messages de l'écran « Sens de synchronisation » pour le résultat de doli2shopSyncOptionsSave() :
 * [texte, type]. invalid → erreur nommant le champ ; failed → erreur nommant la constante (aucun succès
 * annoncé) ; nothing → information ; saved → messages de CRON puis « configuration sauvegardée ».
 *
 * @param  object $langs   Translate
 * @param  array  $outcome Retour de doli2shopSyncOptionsSave()
 * @return array<int,array{0:string,1:string}>
 * @since  2.6.3
 */
function doli2shopSyncOptionsOutcomeMessages($langs, array $outcome): array
{
    $messages = array();
    switch ($outcome['status']) {
        case 'invalid':
            $messages[] = array(doli2shopSyncOptionsInvalidMessage($langs, isset($outcome['invalid'][0]) ? $outcome['invalid'][0] : ''), 'errors');
            break;
        case 'failed':
            $messages[] = array($langs->trans('SyncOptionsWriteFailed', doli2shopTransParam($outcome['failed'])), 'errors');
            break;
        case 'saved':
            foreach (doli2shopProductCronMessages($langs, $outcome['cron']) as $cronMessage) {
                $messages[] = $cronMessage;
            }
            $messages[] = array($langs->trans('SetupSaved'), 'mesgs');
            break;
        default:
            $messages[] = array($langs->trans('SyncOptionsNothingChanged'), 'mesgs');
    }
    return $messages;
}

/**
 * Affiche les messages de doli2shopSyncOptionsOutcomeMessages() (setEventMessages par défaut).
 *
 * @param  object        $langs   Translate
 * @param  array         $outcome Retour de doli2shopSyncOptionsSave()
 * @param  callable|null $emit    Émetteur (texte, erreurs, type) ; défaut setEventMessages
 * @return bool                   false si le résultat est une erreur (invalid, failed)
 * @since  2.6.3
 */
function doli2shopSyncOptionsEmitOutcome($langs, array $outcome, $emit = null): bool
{
    if ($emit === null) {
        $emit = 'setEventMessages';
    }
    foreach (doli2shopSyncOptionsOutcomeMessages($langs, $outcome) as $message) {
        $emit($message[0], null, $message[1]);
    }
    return !in_array($outcome['status'], array('invalid', 'failed'), true);
}

/**
 * Enregistrement de l'écran « Sens de synchronisation » : validation, plan, écriture constante par
 * constante (transaction), puis CRONs produits seulement si la direction produits a changé.
 *
 * Chaque écriture est contrôlée : au premier échec la transaction est annulée et le résultat nomme la
 * constante — plus de somme de codes de retour où un succès masquait un échec.
 *
 * @param  object        $db        DoliDB (begin, commit, rollback, query, escape…)
 * @param  int           $entity    Entité
 * @param  array         $posted    champ => valeur postée
 * @param  array         $displayed champ => valeur affichée (direction produits : '' si non configurée)
 * @param  callable|null $setConst  Écriture d'une constante (défaut : dolibarr_set_const) ; retour <= 0 = échec
 * @param  int           $userId    Utilisateur (fk_user_mod des CRONs modifiés)
 * @param  array         $cronDeps  Injection pour les tests (doli2shopComputeExpectedProductCrons : storeService, policy, eligibility)
 * @return array{status:string,invalid:string[],written:string[],failed:string,cron:array}
 *         status : 'invalid' | 'nothing' | 'failed' | 'saved'
 * @since  2.6.3
 */
function doli2shopSyncOptionsSave($db, int $entity, array $posted, array $displayed, $setConst = null, int $userId = 0, array $cronDeps = array()): array
{
    $outcome = array('status' => 'nothing', 'invalid' => array(), 'written' => array(), 'failed' => '', 'cron' => array('applied' => false));
    if ($setConst === null) {
        $setConst = 'dolibarr_set_const';
    }

    $validation = doli2shopSyncOptionsValidatePosted($posted);
    if (!empty($validation['invalid'])) {
        $outcome['status'] = 'invalid';
        $outcome['invalid'] = $validation['invalid'];
        return $outcome;
    }

    $plan = doli2shopSyncOptionsPlanSave($validation['values'], $displayed);
    if (empty($plan['writes'])) {
        return $outcome;
    }

    // État attendu des CRONs AVANT toute écriture (union des boutiques) : jamais déduit de la valeur postée.
    $expectedBefore = null;
    if ($plan['cronAction'] === 'apply') {
        $expectedBefore = doli2shopProductCronsBeforeState($db, $entity, $cronDeps);
    }

    $db->begin();
    foreach ($plan['writes'] as $constName => $constValue) {
        $writeResult = $setConst($db, $constName, $constValue, 'chaine', 0, '', $entity);
        if ($writeResult <= 0) {
            $db->rollback();
            $outcome['status'] = 'failed';
            $outcome['failed'] = $constName;
            return $outcome;
        }
        $outcome['written'][] = $constName;
    }
    if (!($db->commit() > 0)) { // DoliDB::commit() : 1 si OK, 0/false sinon — un test « < 0 » ne voyait jamais l'échec
        $db->rollback();
        $outcome['status'] = 'failed';
        $outcome['failed'] = 'commit';
        $outcome['written'] = array();
        return $outcome;
    }
    $outcome['status'] = 'saved';

    // Après persistance ET transaction validée : l'état attendu se lit sur ce qui est réellement enregistré.
    if ($plan['cronAction'] === 'apply') {
        $outcome['cron'] = doli2shopRealignProductCrons($db, $entity, $expectedBefore, $userId, $cronDeps);
    }
    return $outcome;
}

/**
 * Direction produits postée par l'onglet « Produits » de admin/setup.php, rapprochée de celle déjà
 * enregistrée pour la boutique affichée. Fonction pure.
 *
 *  - direction postée du vocabulaire → 'changed' si elle diffère de l'enregistrée, 'same' sinon ;
 *  - postée vide ET une direction reconnue déjà enregistrée → 'unchanged' (rien à écrire) ;
 *  - postée vide sans direction enregistrée → 'required' (ErrorSyncDirectionRequired, comportement conservé) ;
 *  - postée hors vocabulaire → 'invalid' (jamais écrite).
 *
 * @param  string $postedDirection Valeur postée
 * @param  string $storedDirection Valeur enregistrée ('' si absente ; hors vocabulaire = traitée comme absente)
 * @return array{status:string,direction:string,previous:string}
 *         direction : valeur à écrire ('' = ne rien écrire) ; previous : direction enregistrée reconnue
 * @since  2.6.3
 */
function doli2shopProductsTabResolveDirection($postedDirection, $storedDirection): array
{
    $posted = (string) $postedDirection;
    $previous = doli2shopSyncOptionsRecognizedProductsDirection($storedDirection);
    if ($posted === '') {
        return $previous === ''
            ? array('status' => 'required', 'direction' => '', 'previous' => '')
            : array('status' => 'unchanged', 'direction' => '', 'previous' => $previous);
    }
    if (!in_array($posted, doli2shopSyncOptionsDirections(), true)) {
        return array('status' => 'invalid', 'direction' => '', 'previous' => $previous);
    }
    return array('status' => $posted === $previous ? 'same' : 'changed', 'direction' => $posted, 'previous' => $previous);
}

/**
 * Construit le `DELETE` des identifiants d'inventory item Shopify (`llx_doli2shop_inventory`) d'un lot de
 * produits. UN SEUL constructeur pour tous les sites qui retirent une ligne de mapping Dolibarr↔Shopify
 * (purge, « Produits hors vente ») : l'inventaire se lit en PRIORITÉ pour les envois de stock, donc une
 * ligne laissée après la suppression du mapping fait viser un article Shopify mort au prochain envoi.
 *
 * Même portée que le `DELETE` de mapping : `entity` toujours ; `$productIds` non vide = ces produits
 * seulement ; boutique par défaut = `fk_store IN (0, X)`, secondaire = `fk_store = X`, `$storeId <= 0` =
 * AUCUN filtre de boutique (toute l'entité : portée de la purge sans boutique, jamais pour une suppression
 * unitaire, dont l'appelant désigne la boutique de la ligne supprimée).
 *
 * Liste de produits vide : retourne '' (aucun `DELETE` produit-borné n'est émis ; `fk_product IN ()` serait
 * une erreur SQL). Pour viser toute la boutique, l'appelant passe `$allProducts = true`.
 *
 * @param  string $dbPrefix    Préfixe des tables (MAIN_DB_PREFIX)
 * @param  int    $entity      Entité
 * @param  int[]  $productIds  Produits visés
 * @param  int    $storeId     Boutique (<= 0 : aucun filtre de boutique)
 * @param  bool   $isDefault   True si la boutique est la boutique par défaut
 * @param  bool   $allProducts True : tous les produits de la portée (purge globale), `$productIds` ignoré
 * @return string             SQL, ou '' quand rien ne doit être supprimé
 * @since  2.6.3
 */
function doli2shopBuildInventoryDeleteSql(string $dbPrefix, int $entity, array $productIds, int $storeId, bool $isDefault, bool $allProducts = false): string
{
    $productScope = '';
    if (!$allProducts) {
        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        if (empty($productIds)) {
            return '';
        }
        $productScope = ' AND fk_product IN (' . implode(',', $productIds) . ')';
    }

    return 'DELETE FROM ' . $dbPrefix . 'doli2shop_inventory WHERE entity = ' . $entity
        . $productScope
        . doli2shopBuildStoreScopedSqlFilter($storeId, !$isDefault);
}

/**
 * Supprime les correspondances Dolibarr↔Shopify d'UNE boutique (jamais celles des autres), les
 * identifiants d'inventory item Shopify de la même portée et les
 * empreintes d'images devenues sans objet. Ne touche jamais `llx_product` (en particulier pas
 * `tms`). L'appelant ouvre et ferme la transaction (`begin/commit/rollback`) et valide
 * `$storeId` au préalable avec `doli2shopResolvePurgeStore()`.
 *
 * Périmètre du DELETE de mapping : `entity` toujours ; boutique par défaut = `fk_store IN (0, X)`,
 * secondaire = `fk_store = X`, `$storeId <= 0` (aucune boutique) = toute l'entité (historique) ;
 * `$productIds` non vide = ces produits seulement (parent et déclinaisons déjà inclus par l'appelant).
 *
 * Empreinte d'images : clé sur le produit PARENT alors que la ligne de mapping d'un produit à
 * variantes porte l'id de sa 1re déclinaison. Elle n'est donc supprimée que si le produit (parent
 * OU l'une de ses déclinaisons, via `product_attribute_combination` ou `product.fk_parent`) n'a plus
 * aucune ligne de mapping, dans aucune boutique de l'entité. La ligne provisoire d'un refus de
 * rattachement (`shopifyProductId` = `TEMP_LOCK_*`, pas un identifiant Shopify) ne retient pas le hash.
 *
 * @param  DoliDB $db          Connexion (query, escape, affected_rows, lasterror)
 * @param  string $dbPrefix    Préfixe des tables (MAIN_DB_PREFIX)
 * @param  int    $entity      Entité
 * @param  int    $storeId     Boutique validée (0 = aucune boutique, historique)
 * @param  bool   $isDefault   True si la boutique validée est la boutique par défaut
 * @param  int[]  $productIds  Produits visés (vide = tous)
 * Inventaire : `doli2shopBuildInventoryDeleteSql()`, même `entity`, mêmes produits, même fragment de boutique ;
 * exécuté après le mapping et avant les hash, indépendamment de `affected_rows` du mapping (la table peut porter
 * des lignes sans mapping). Le compteur affiché reste `deleted` (mapping) ; `inventoryDeleted` n'est pas affiché.
 *
 * @return array               ['deleted' => int, 'inventoryDeleted' => int, 'hashesDeleted' => int]
 * @throws Exception           Sur erreur SQL (l'appelant fait le rollback)
 * @since  2.6.3
 */
function doli2shopPurgeSyncMapping($db, string $dbPrefix, int $entity, int $storeId, bool $isDefault, array $productIds = array()): array
{
    $productIds = array_values(array_unique(array_map('intval', $productIds)));
    $productScope = '';
    $hashProductScope = '';
    if (!empty($productIds)) {
        $inList = implode(',', $productIds);
        $productScope = ' AND fk_product IN (' . $inList . ')';
        $hashProductScope = ' AND ' . $dbPrefix . 'doli2shop_image_hashes.fk_product IN (' . $inList . ')';
    }

    $sql = 'DELETE FROM ' . $dbPrefix . 'doli2shop_products WHERE entity = ' . $entity
        . $productScope
        . doli2shopBuildStoreScopedSqlFilter($storeId, !$isDefault);
    $resql = $db->query($sql);
    if (!$resql) {
        throw new Exception($db->lasterror());
    }
    $deleted = (int) $db->affected_rows($resql);

    $sql = doli2shopBuildInventoryDeleteSql($dbPrefix, $entity, $productIds, $storeId, $isDefault, empty($productIds));
    $inventoryDeleted = 0;
    if ($sql !== '') {
        $resql = $db->query($sql);
        if (!$resql) {
            throw new Exception($db->lasterror());
        }
        $inventoryDeleted = (int) $db->affected_rows($resql);
    }

    $hashTable = $dbPrefix . 'doli2shop_image_hashes';
    $sql = 'DELETE FROM ' . $hashTable . ' WHERE entity = ' . $entity . $hashProductScope
        . ' AND NOT EXISTS (SELECT 1 FROM ' . $dbPrefix . 'doli2shop_products dsp'
        . ' WHERE dsp.entity = ' . $hashTable . '.entity'
        . " AND dsp.shopifyProductId NOT LIKE 'TEMP\\_LOCK\\_%' AND ("
        . 'dsp.fk_product = ' . $hashTable . '.fk_product'
        . ' OR dsp.fk_product IN (SELECT pac.fk_product_child FROM ' . $dbPrefix . 'product_attribute_combination pac'
        . ' WHERE pac.fk_product_parent = ' . $hashTable . '.fk_product)'
        . ' OR dsp.fk_product IN (SELECT p2.rowid FROM ' . $dbPrefix . 'product p2'
        . ' WHERE p2.fk_parent = ' . $hashTable . '.fk_product)))';
    $resql = $db->query($sql);
    if (!$resql) {
        throw new Exception($db->lasterror());
    }
    $hashesDeleted = (int) $db->affected_rows($resql);

    return array('deleted' => $deleted, 'inventoryDeleted' => $inventoryDeleted, 'hashesDeleted' => $hashesDeleted);
}

/**
 * Action de purge complète, de la validation de la boutique postée au résultat : décision de boutique
 * (`doli2shopResolvePurgeStore()`), puis transaction explicite autour de `doli2shopPurgeSyncMapping()`.
 * Un refus ne ressort qu'avec `error = 'unknown_store'` et n'émet AUCUNE requête (ni `begin()`).
 * Ne lit ni session, ni GETPOST, ni global : tout vient des paramètres.
 *
 * @param  DoliDB     $db            Connexion (begin, commit, rollback, query, escape, affected_rows, lasterror)
 * @param  array|null $stores        Boutiques de l'entité (`StoreService::getAllOrNull()`), null = lecture impossible
 * @param  int        $postedStoreId Identifiant posté par le formulaire
 * @param  int        $entity        Entité
 * @param  int[]      $productIds    Produits visés (vide = toute la boutique)
 * @return array                     ['ok' => bool, 'deleted' => int, 'inventoryDeleted' => int, 'hashesDeleted' => int, 'storeId' => int,
 *                                   'label' => string, 'error' => '' | 'unknown_store' | 'sql']
 * @since  2.6.3
 */
function doli2shopRunSyncPurgeAction($db, ?array $stores, int $postedStoreId, int $entity, array $productIds = array()): array
{
    $outcome = array('ok' => false, 'deleted' => 0, 'inventoryDeleted' => 0, 'hashesDeleted' => 0, 'storeId' => 0, 'label' => '', 'error' => '');

    $resolved = doli2shopResolvePurgeStore($stores, $postedStoreId);
    if (!$resolved['ok']) {
        $outcome['error'] = 'unknown_store';
        return $outcome;
    }
    $outcome['storeId'] = $resolved['storeId'];
    $outcome['label'] = $resolved['label'];

    $db->begin();
    try {
        $purge = doli2shopPurgeSyncMapping($db, MAIN_DB_PREFIX, $entity, $resolved['storeId'], $resolved['isDefault'], $productIds);
        if (!$db->commit()) {
            throw new Exception($db->lasterror());
        }
    } catch (\Throwable $e) {
        $db->rollback();
        dol_syslog('doli2shopRunSyncPurgeAction - ' . $e->getMessage(), LOG_ERR);
        $outcome['error'] = 'sql';
        return $outcome;
    }

    $outcome['ok'] = true;
    dol_syslog('doli2shopRunSyncPurgeAction - purge terminée : lignes de mapping=' . $purge['deleted']
        . ', lignes d\'inventaire=' . $purge['inventoryDeleted'] . ', empreintes d\'images=' . $purge['hashesDeleted']
        . ', boutique=' . $resolved['storeId'] . ', produits visés=' . count($productIds), LOG_INFO);
    $outcome['deleted'] = $purge['deleted'];
    $outcome['inventoryDeleted'] = $purge['inventoryDeleted'];
    $outcome['hashesDeleted'] = $purge['hashesDeleted'];
    return $outcome;
}

/**
 * Produit à purger et ses déclinaisons (lecture seule), pour `doli2shopRunSyncPurgeAction()`.
 * Déclinaisons = enfants de `product_attribute_combination` ET produits dont `fk_parent` est ce produit
 * (une déclinaison peut n'être liée que par `fk_parent`). Un échec de lecture n'est JAMAIS ignoré : un
 * identifiant manquant donnerait une purge partielle, d'où le statut `error` (l'appelant ne purge pas).
 *
 * @param  DoliDB $db                Connexion (query, num_rows, fetch_object)
 * @param  string $dbPrefix          Préfixe des tables
 * @param  int    $entity            Entité
 * @param  int    $dolibarrProductId Produit visé
 * @return array                     ['status' => 'ok' | 'not_found' | 'error', 'ref' => string, 'ids' => int[]]
 * @since  2.6.3
 */
function doli2shopFindProductPurgeIds($db, string $dbPrefix, int $entity, int $dolibarrProductId): array
{
    $outcome = array('status' => 'error', 'ref' => '', 'ids' => array());

    $resql = $db->query('SELECT p.ref FROM ' . $dbPrefix . 'product p WHERE p.rowid = ' . $dolibarrProductId . ' AND p.entity = ' . $entity);
    if (!$resql) {
        return $outcome;
    }
    if ($db->num_rows($resql) == 0) {
        $outcome['status'] = 'not_found';
        return $outcome;
    }
    $row = $db->fetch_object($resql);
    $ref = (string) $row->ref;

    $sql = 'SELECT DISTINCT pac.fk_product_child AS rowid FROM ' . $dbPrefix . 'product_attribute_combination pac'
        . ' WHERE pac.fk_product_parent = ' . $dolibarrProductId
        . ' UNION SELECT rowid FROM ' . $dbPrefix . 'product WHERE fk_parent = ' . $dolibarrProductId . ' AND entity = ' . $entity;
    $resql = $db->query($sql);
    if (!$resql) {
        return $outcome;
    }
    $ids = array($dolibarrProductId);
    while ($row = $db->fetch_object($resql)) {
        $ids[] = (int) $row->rowid;
    }

    return array('status' => 'ok', 'ref' => $ref, 'ids' => array_values(array_unique($ids)));
}

/**
 * Section « sens de synchronisation » du diagnostic : pour la portée globale (store_id = 0) puis pour
 * chaque boutique active, le sens effectivement appliqué à chacun des flux de SyncFlowPolicy::FLOWS et
 * l'origine du réglage (store_override | global_override | legacy_setting | default, plus `ignored_override`
 * quand un réglage de sens est posé mais ignoré), puis ce que CHAQUE moteur de stock applique réellement :
 * - `sync_product_stocks` : `cron_engine` = l'interrupteur lu par la tâche planifiée (ConfigurationMigrator::getConfiguration()
 *   + surcharge boutique de ShopifyApi::loadConfiguration()) ; le déclencheur ne le lit pas (`stock_trigger` = not_read) ;
 * - `use_virtual_stock` : UNE valeur `{value, source}` par portée (surcharge de la boutique, sinon constante globale, sinon
 *   défaut réel) — celle que lisent le déclencheur (file asynchrone, recalage, `POST /stock/push`), la tâche planifiée et
 *   l'import, qui partagent désormais le même défaut ;
 * - `stock_push_by_trigger` : si le déclencheur peut envoyer le stock de la portée, avec les MÊMES appels que lui : pour la
 *   portée globale SyncFlowPolicy::isAllowedForAnyStore() (au moins une cible reçoit le stock), pour une boutique son
 *   propre sens (isAllowed() sur la boutique, jamais bloqué par le sens global), l'état de licence lu HORS RÉSEAU et la
 *   règle d'emplacement de resolveLocationId(). `allowed` est tri-état (true / false / null = licence non lisible hors
 *   réseau) et ne porte que sur `scope` ; `not_evaluated` liste ce qui n'est pas évalué.
 *
 * Lecture de configuration pure : aucun appel réseau, aucune écriture, aucun texte traduit. Partagée par
 * admin/health.php et admin/diagnostic.php. Un échec sur une portée produit `{store_id, error:'unreadable'}`
 * pour cette portée (message journalisé, jamais exporté) sans casser l'export.
 *
 * @param  object        $db       DoliDB
 * @param  array         $stores   Boutiques actives (StoreService::getAll(true)) ; vide = install sans boutique seedée
 * @param  object|null   $policy   SyncFlowPolicy (injection de test)
 * @param  object|null   $settings StoreSettings (injection de test)
 * @param  array         $deps     Injection : 'cronConfiguration' (array, sinon ConfigurationMigrator::getConfiguration()),
 *                                 'licenseGate' (callable boutique => {allowed,status,reason}, sinon
 *                                 doli2shopStoreSyncGateOfflineState), 'inactiveStoresCount' (int, omis si inconnu),
 *                                 'storesUnreadable' (bool : la liste des boutiques n'a pas pu être lue). Omis = boutiques
 *                                 LISIBLES : TOUT appelant doit donc passer doli2shopSyncFlowReportStoreDeps() en
 *                                 cinquième argument (garde test/unit/SyncFlowReportStoreDepsGuardTest.php), sinon une panne
 *                                 de lecture serait rapportée comme « aucune boutique ».
 * @return array<int,array<string,mixed>>
 * @since  2.6.3
 */
function doli2shopBuildSyncFlowDirectionsReport($db, array $stores, $policy = null, $settings = null, array $deps = array()): array
{
    global $conf;
    require_once dirname(__FILE__) . '/../class/syncflowpolicy.class.php';

    $entity = isset($conf->entity) ? (int) $conf->entity : 1;
    if ($policy === null) {
        $policy = new SyncFlowPolicy($db, $entity);
    }
    if ($settings === null) {
        $settings = new StoreSettings($db, $entity);
    }

    // Configuration globale lue par la tâche planifiée (défauts compris).
    $cronConfiguration = null;
    if (isset($deps['cronConfiguration']) && is_array($deps['cronConfiguration'])) {
        $cronConfiguration = $deps['cronConfiguration'];
    } else {
        try {
            require_once dirname(__FILE__) . '/../class/configurationMigrator.class.php';
            $migrator = new ConfigurationMigrator($db);
            $cronConfiguration = $migrator->getConfiguration($entity);
        } catch (\Throwable $e) {
            dol_syslog('doli2shopBuildSyncFlowDirectionsReport - configuration de la tâche planifiée illisible : ' . get_class($e), LOG_WARNING);
        }
    }
    $licenseGate = isset($deps['licenseGate']) && is_callable($deps['licenseGate']) ? $deps['licenseGate'] : null;

    $buildFlows = function (int $dolibarrStoreId) use ($policy): array {
        $flows = array();
        foreach (array_keys(SyncFlowPolicy::FLOWS) as $flowId) {
            $flows[$flowId] = $policy->explainDirection($flowId, $dolibarrStoreId);
        }
        return $flows;
    };

    // Valeur lue par la tâche planifiée pour un interrupteur : global (constantes, défauts de ConfigurationMigrator), puis
    // surcharge de la boutique (`isset` sur ses réglages, cast entier), enfin lecture `!empty && == 1` du moteur.
    $buildCronEngineSwitch = function (string $settingKey, string $configField, int $dolibarrStoreId) use ($settings, $cronConfiguration, $conf): array {
        $globalName = 'DOLI2SHOP_' . $settingKey;
        $hasGlobalConstant = isset($conf->global->$globalName);
        $raw = is_array($cronConfiguration) && array_key_exists($configField, $cronConfiguration) ? $cronConfiguration[$configField] : null;
        $source = $hasGlobalConstant ? 'global' : 'default';
        if ($dolibarrStoreId > 0) {
            $storeOverrides = $settings->getAllForStore($dolibarrStoreId);
            if (isset($storeOverrides[$settingKey])) {
                $raw = (int) $storeOverrides[$settingKey];
                $source = 'store';
            }
        }
        return array('value' => !empty($raw) && $raw == 1, 'source' => $source);
    };

    // Valeur de « stock virtuel » d'une portée, lue comme le déclencheur (ShopifyStockTrigger::getStockValue()) : surcharge de
    // la boutique, sinon constante globale, sinon 0 (réel). Une seule valeur par portée : tâche planifiée et import lisent
    // la même cascade.
    $buildVirtualStock = function (int $dolibarrStoreId) use ($settings, $conf): array {
        if ($dolibarrStoreId > 0 && $settings->hasOverride($dolibarrStoreId, 'USE_VIRTUAL_STOCK')) {
            return array('value' => (bool) $settings->getInt($dolibarrStoreId, 'USE_VIRTUAL_STOCK', 0), 'source' => 'store');
        }
        return array(
            'value'  => (bool) getDolGlobalInt('DOLI2SHOP_USE_VIRTUAL_STOCK', 0),
            'source' => isset($conf->global->DOLI2SHOP_USE_VIRTUAL_STOCK) ? 'global' : 'default',
        );
    };

    $buildStockSettings = function (int $dolibarrStoreId) use ($buildCronEngineSwitch, $buildVirtualStock): array {
        return array(
            'sync_product_stocks' => array(
                'cron_engine'   => $buildCronEngineSwitch('SYNC_PRODUCT_STOCKS', 'sync_product_stocks', $dolibarrStoreId),
                'stock_trigger' => 'not_read',
            ),
            'use_virtual_stock' => $buildVirtualStock($dolibarrStoreId),
        );
    };

    // Règle d'ShopifyStockTrigger::resolveLocationId() : `!empty` sur la boutique, puis (boutique par défaut ou chemin
    // historique) sur la constante globale ; une secondaire sans emplacement propre n'hérite jamais du global.
    $resolveLocationSource = function ($store): string {
        $isSecondary = $store !== null && isset($store->is_default) && (int) $store->is_default === 0;
        if ($store !== null && !empty($store->location_id)) {
            return 'store';
        }
        if (!$isSecondary && !empty(getDolGlobalString('DOLI2SHOP_LOCATION_ID', ''))) {
            return $store === null ? 'global' : 'global_default_store_only';
        }
        return 'none';
    };

    $pushScope = 'direction_license_and_location_gates';
    $pushNotEvaluated = array('product_mapping', 'origin', 'in_progress_flags');

    $report = array();

    // Portée globale : la pré-garde du déclencheur de mouvement de stock demande si AU MOINS une cible (global ou boutique
    // active) reçoit le stock, et le chemin historique (sans boutique) lit DOLI2SHOP_LOCATION_ID.
    try {
        $globalPushAllowed = $policy->isAllowedForAnyStore(
            SyncFlowPolicy::FLOW_STOCK,
            'dolibarr_to_shopify',
            !empty($deps['storesUnreadable']) ? null : $stores
        );
        $globalLocationSource = $resolveLocationSource(null);
        $globalStockSettings = $buildStockSettings(0);
        $globalStockSettings['location_configured'] = $globalLocationSource !== 'none';
        $globalStockSettings['location_source'] = $globalLocationSource;
        if (!$globalPushAllowed) {
            $globalBlockedBy = 'global_direction';
        } elseif ($globalLocationSource === 'none') {
            $globalBlockedBy = 'location';
        } else {
            $globalBlockedBy = null;
        }
        $globalEntry = array(
            'store_id'       => 0,
            'store_label'    => 'global',
            'is_default'     => false,
            'flows'          => $buildFlows(0),
            'stock_settings' => $globalStockSettings,
            'stock_push_by_trigger' => array(
                'allowed'    => $globalBlockedBy === null,
                'blocked_by' => $globalBlockedBy,
                'location_blocks_push' => $globalLocationSource === 'none',
                'scope'      => $pushScope,
                'not_evaluated' => $pushNotEvaluated,
            ),
        );
        if (isset($deps['inactiveStoresCount'])) {
            $globalEntry['inactive_stores_count'] = max(0, (int) $deps['inactiveStoresCount']);
        }
        if (!empty($deps['storesUnreadable'])) {
            $globalEntry['stores_error'] = 'unreadable';
        }
        $report[] = $globalEntry;
    } catch (\Throwable $e) {
        dol_syslog('doli2shopBuildSyncFlowDirectionsReport - portée globale illisible : ' . get_class($e), LOG_WARNING);
        $report[] = array('store_id' => 0, 'error' => 'unreadable');
    }

    foreach ($stores as $store) {
        $dolibarrStoreId = (int) $store->rowid;
        try {
            $locationSource = $resolveLocationSource($store);

            // Mêmes appels, dans le même ordre, que ShopifyStockTrigger::prepareStockPush() (licence de la boutique, sens de la
            // boutique, puis emplacement) : le sens global ne bloque plus une boutique, seul son propre sens compte.
            $license = $licenseGate !== null ? $licenseGate($store) : doli2shopStoreSyncGateOfflineState($store);
            $licenseAllowed = array_key_exists('allowed', $license) ? $license['allowed'] : null;
            $storeDirectionAllowed = $policy->isAllowed(SyncFlowPolicy::FLOW_STOCK, 'dolibarr_to_shopify', $dolibarrStoreId);
            $pushAllowed = null;
            if ($licenseAllowed === false) {
                $blockedBy = 'license';
                $pushAllowed = false;
            } elseif (!$storeDirectionAllowed) {
                $blockedBy = 'store_direction';
                $pushAllowed = false;
            } elseif ($locationSource === 'none') {
                $blockedBy = 'location';
                $pushAllowed = false;
            } else {
                $blockedBy = null;
                // Licence non lisible hors réseau : jamais un `true` inventé.
                $pushAllowed = $licenseAllowed === null ? null : true;
            }

            $stockSettings = $buildStockSettings($dolibarrStoreId);
            $stockSettings['location_configured'] = $locationSource !== 'none';
            $stockSettings['location_source'] = $locationSource;

            $licenseStatus = isset($license['status']) ? $license['status'] : '';
            $report[] = array(
                'store_id'       => $dolibarrStoreId,
                'store_label'    => (string) $store->label,
                'is_default'     => !empty($store->is_default),
                'flows'          => $buildFlows($dolibarrStoreId),
                'stock_settings' => $stockSettings,
                'stock_push_by_trigger' => array(
                    'allowed'    => $pushAllowed,
                    'blocked_by' => $blockedBy,
                    'location_blocks_push' => $locationSource === 'none',
                    'scope'      => $pushScope,
                    'not_evaluated' => $pushNotEvaluated,
                ),
                'license'        => array(
                    'status' => in_array($licenseStatus, array('valid', 'invalid'), true) ? $licenseStatus : 'unknown',
                    'reason' => isset($license['reason']) ? (string) $license['reason'] : 'unknown',
                    'check'  => 'offline',
                ),
                'has_store_flow_overrides' => $policy->hasStoreOverrides($dolibarrStoreId),
            );
        } catch (\Throwable $e) {
            dol_syslog('doli2shopBuildSyncFlowDirectionsReport - boutique ' . $dolibarrStoreId . ' illisible : ' . get_class($e), LOG_WARNING);
            $report[] = array('store_id' => $dolibarrStoreId, 'error' => 'unreadable');
        }
    }

    return $report;
}

/**
 * Noms des trois réglages d'import de commande qui valent 1 tant qu'aucune ligne n'a été posée
 * (contact de livraison / facturation, points relais, métachamps bruts).
 *
 * Liste fermée : c'est la SEULE déclaration de ces noms hors du descripteur de test ; toute lecture
 * passe par doli2shop_get_order_import_flag(). L'ancienne lecture brute (`getDolGlobalInt()` sans
 * défaut) rendait 0 dans toute entité autre que la 1, car la migration 2.1.5 n'écrit la ligne que
 * pour l'entité 1.
 *
 * @return string[]
 * @since  2.6.3
 */
function doli2shop_order_import_flag_names(): array
{
    return array(
        'DOLI2SHOP_ENABLE_ADDRESS_CONTACTS',
        'DOLI2SHOP_ENABLE_PICKUP_POINTS',
        'DOLI2SHOP_SAVE_RAW_METAFIELDS',
    );
}

/**
 * Valeur effective d'un réglage d'import de commande pour l'entité courante : 1 par défaut, une ligne
 * existante (même '0' ou '') est respectée. La lecture porte sur `$conf->global`, donc sur l'entité
 * COURANTE de Dolibarr (celle chargée par `Conf::setValues()` / `setEntityValues()`), pas sur l'entité
 * passée à un `ShopifyOrderManager` : createOrder() journalise un avertissement si les deux divergent.
 * Sémantique d'`isset` identique à getDolGlobalInt() du
 * cœur (18, 23, 24) : le défaut ne s'applique que si la ligne n'existe pas.
 *
 * @param  string $constantName Un des noms de doli2shop_order_import_flag_names()
 * @return array{name:string,value:int,source:string} value 0|1 ; source 'constant' (ligne présente) | 'default'
 * @throws \InvalidArgumentException Nom hors de la liste fermée
 * @since  2.6.3
 */
function doli2shop_get_order_import_flag(string $constantName): array
{
    global $conf;

    if (!in_array($constantName, doli2shop_order_import_flag_names(), true)) {
        throw new \InvalidArgumentException('doli2shop_get_order_import_flag - unknown flag');
    }

    $hasRow = isset($conf->global) && isset($conf->global->$constantName);

    return array(
        'name'   => $constantName,
        'value'  => getDolGlobalInt($constantName, 1) ? 1 : 0,
        'source' => $hasRow ? 'constant' : 'default',
    );
}

/**
 * Section « order_import_flags » de l'export JSON du diagnostic : valeur effective des trois
 * réglages pour l'entité courante, calculée par le même helper que les lectures du gestionnaire de
 * commandes (le diagnostic ne peut donc pas diverger de ce qui est appliqué).
 *
 * @return array<int,array{name:string,value:int,source:string}>
 * @since  2.6.3
 */
function doli2shop_build_order_import_flags_report(): array
{
    $report = array();
    foreach (doli2shop_order_import_flag_names() as $constantName) {
        $report[] = doli2shop_get_order_import_flag($constantName);
    }
    return $report;
}

/**
 * Ré-encode, en échappements JSON (`📍`), les caractères HORS plan de base (4 octets UTF-8 : emoji) d'un
 * corps JSON brut. Sans perte : `json_decode()` rend le même caractère. Pure, testable sans base.
 *
 * Aucun parcours si le texte ne contient aucun octet `\xF0-\xF4` (un corps déjà échappé n'est pas touché). Si la regex
 * échoue, la valeur est rendue telle quelle (jamais d'exception, jamais de valeur vidée).
 *
 * @param  string $json   Corps JSON brut
 * @param  int    $count  (sortie) nombre de caractères ré-encodés
 * @return string
 * @since  2.6.3
 */
function doli2shopEscapeSupplementaryCharsInJson($json, &$count = null)
{
    $count = 0;
    $json = (string) $json;
    if ($json === '' || !preg_match('/[\xF0-\xF4]/', $json)) {
        return $json;
    }
    $converted = 0;
    $result = preg_replace_callback('/[\xF0-\xF4][\x80-\xBF]{3}/', function ($m) use (&$converted) {
        $bytes = $m[0];
        $codePoint = ((ord($bytes[0]) & 0x07) << 18) | ((ord($bytes[1]) & 0x3F) << 12) | ((ord($bytes[2]) & 0x3F) << 6) | (ord($bytes[3]) & 0x3F);
        if ($codePoint < 0x10000 || $codePoint > 0x10FFFF) {
            return $bytes;
        }
        $converted++;
        $offset = $codePoint - 0x10000;
        return sprintf('\u%04x\u%04x', 0xD800 + ($offset >> 10), 0xDC00 + ($offset & 0x3FF));
    }, $json);
    if ($result === null) {
        dol_syslog('doli2shopEscapeSupplementaryCharsInJson - regex en echec (erreur PCRE ' . preg_last_error() . '), corps conserve tel quel', LOG_WARNING);
        return $json;
    }
    $count = $converted;
    return $result;
}

/**
 * Retire les caractères sur 4 octets (emoji) d'une valeur décodée : chaîne, tableau ou objet (récursif, EN PLACE pour les
 * objets, clés et types intacts). Chaque suite de caractères retirée emporte UN espace voisin (le suivant, sinon le précédent en fin de chaîne ou de
 * ligne) : `📍 Livraison` -> `Livraison`, `Merci 🙏` -> `Merci`, `A 📍 B` -> `A B`, `a 📍b` -> `a b` ; aucun autre espace n'est touché. Une chaîne en UTF-8 invalide (regex en échec) est rendue telle quelle.
 *
 * @param  mixed $value Valeur décodée
 * @return mixed
 * @since  2.6.3
 */
function doli2shopStripSupplementaryChars($value)
{
    if (is_string($value)) {
        if ($value === '' || !preg_match('/[\xF0-\xF4]/', $value)) {
            return $value;
        }
        // Chaque suite de 4 octets part avec UN espace voisin : le suivant s'il existe ; sinon, en fin de chaîne ou de ligne
        // seulement, le précédent (`a 📍b` -> `a b`, jamais de mots recollés).
        $stripped = preg_replace('/[\x{10000}-\x{10FFFF}]+ /u', '', $value);
        if ($stripped !== null) {
            $stripped = preg_replace('/ ?[\x{10000}-\x{10FFFF}]+(?=\r?\n|$)/u', '', $stripped);
        }
        if ($stripped !== null) {
            $stripped = preg_replace('/[\x{10000}-\x{10FFFF}]+/u', '', $stripped);
        }
        if ($stripped === null) {
            return $value;
        }
        return $stripped;
    }
    if (is_array($value)) {
        foreach ($value as $key => $item) {
            if (is_string($item) || is_array($item) || is_object($item)) {
                $value[$key] = doli2shopStripSupplementaryChars($item);
            }
        }
        return $value;
    }
    if (is_object($value)) {
        foreach (get_object_vars($value) as $key => $item) {
            if (is_string($item) || is_array($item) || is_object($item)) {
                $value->$key = doli2shopStripSupplementaryChars($item);
            }
        }
        return $value;
    }
    return $value;
}

/**
 * La base sait-elle stocker les caractères sur 4 octets ? Oui seulement si la connexion (`@@character_set_connection`)
 * ET toutes les colonnes texte de TOUTES les tables du préfixe Dolibarr sont en `utf8mb4`. Une lecture par exécution,
 * mémorisée par handler SEULEMENT si elle a réussi ; lecture impossible : false sans cache (retirer). Jamais d'exception.
 *
 * @param  object|null $db    Handler base (null : `$GLOBALS['db']`)
 * @param  bool        $reset true : oublie la valeur mémorisée (tests) et rend false
 * @return bool
 * @since  2.6.3
 */
function doli2shopDbStoresSupplementaryChars($db = null, $reset = false)
{
    static $memo = null;
    if ($reset) {
        $memo = null;
        return false;
    }
    if ($db === null) {
        $db = isset($GLOBALS['db']) ? $GLOBALS['db'] : null;
    }
    if (!is_object($db)) {
        return false;
    }
    if (is_array($memo) && $memo['db'] === $db) {
        return $memo['value'];
    }
    $value = false;
    try {
        $resql = $db->query('SELECT @@character_set_connection AS cs');
        $obj = $resql ? $db->fetch_object($resql) : null;
        if (is_object($obj) && isset($obj->cs) && strtolower((string) $obj->cs) === 'utf8mb4') {
            $likePrefix = str_replace(array('\\', '_', '%'), array('\\\\', '\\_', '\\%'), MAIN_DB_PREFIX);
            $sql = 'SELECT COUNT(*) AS nb FROM information_schema.COLUMNS';
            $sql .= " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '" . $db->escape($likePrefix) . "%'";
            $sql .= " AND CHARACTER_SET_NAME IS NOT NULL AND LOWER(CHARACTER_SET_NAME) <> 'utf8mb4'";
            $resqlColumns = $db->query($sql);
            $objColumns = $resqlColumns ? $db->fetch_object($resqlColumns) : null;
            if (!is_object($objColumns) || !isset($objColumns->nb)) {
                return false; // lecture en échec : pas de cache
            }
            $value = ((int) $objColumns->nb) === 0;
        } elseif (!is_object($obj) || !isset($obj->cs)) {
            return false; // lecture en échec : pas de cache
        }
    } catch (\Throwable $e) {
        return false;
    }
    $memo = array('db' => $db, 'value' => $value);
    return $value;
}

/**
 * Journalise (WARNING, au plus une fois par jour) que des caractères sur 4 octets ont été retirés faute de base utf8mb4.
 *
 * @param  object|null $db  Handler base (null : `$GLOBALS['db']`)
 * @param  int|null    $now Horloge injectable (tests)
 * @return bool             true : ligne écrite
 * @since  2.6.3
 */
function doli2shopWarnSupplementaryCharsStripped($db = null, $now = null)
{
    if ($db === null) {
        $db = isset($GLOBALS['db']) ? $GLOBALS['db'] : null;
    }
    if (!is_object($db) || !doli2shopWebhookPacketWarnOncePerDay($db, 'supplementary_stripped', $now)) {
        return false;
    }
    $message = 'Doli2Shop - des caracteres sur 4 octets (emoji) ont ete retires de donnees Shopify : la base Dolibarr ne les stocke pas '
        . '(connexion ou tables en utf8). Preconisation : passer $dolibarr_main_db_character_set et $dolibarr_main_db_collation en utf8mb4 dans conf.php.';
    dol_syslog($message, LOG_WARNING);
    if (class_exists('ModuleLogFile')) {
        ModuleLogFile::write($message, LOG_WARNING);
    }
    return true;
}

/**
 * Libellé du droit que le cœur exige pour valider une facture (Facture::validate(), cœurs 18, 23 et 24) : sans les
 * permissions avancées, `facture->creer` ; avec (`MAIN_USE_ADVANCED_PERMS`), `facture->invoice_advance->validate`.
 * Il n'existe PAS de droit `facture->valider` dans ces cœurs. Délègue à la règle unique des opérations du cœur.
 *
 * @return string
 * @since  2.6.3
 */
function doli2shopInvoiceValidationRightLabel()
{
    return doli2shopCoreOperationRightLabel('invoice_validate');
}

/**
 * Cet utilisateur peut-il valider une facture, SELON LE CŒUR ? API conservée (story facture) : délègue à la règle unique
 * doli2shopUserCanCoreOperation() (opération `invoice_validate`).
 *
 * @param  object $user Utilisateur de traitement
 * @return bool
 * @since  2.6.3
 */
function doli2shopUserCanValidateInvoices($user)
{
    return doli2shopUserCanCoreOperation($user, 'invoice_validate');
}

/**
 * La méthode `cancel()` de cet objet commande prend-elle le `User` en PREMIER paramètre (cœurs 23 et 24 : `cancel($user, $idwarehouse = -1)`)
 * ou l'entrepôt (cœur 18 : `cancel($idwarehouse = -1)`) ? Détection par RÉFLEXION sur la signature réellement chargée (pas par DOL_VERSION :
 * un rétroportage ou une version intermédiaire change la signature sans changer le numéro). Jamais d'exception : tout échec de la détection
 * rend `false` (forme 18) et écrit un WARNING dans le journal du module.
 *
 * @param  object $order Objet commande du cœur
 * @return bool          true : forme 23/24 (User en premier), false : forme 18 (entrepôt en premier) ou détection impossible
 * @since  2.6.3
 */
function doli2shopOrderCancelTakesUserFirst($order)
{
    try {
        $parameters = (new \ReflectionMethod($order, 'cancel'))->getParameters();
        return !empty($parameters) && $parameters[0]->getName() === 'user';
    } catch (\Throwable $e) {
        $message = 'doli2shopOrderCancelTakesUserFirst - signature de Commande::cancel() illisible (' . get_class($e) . ') : forme du cœur 18 retenue';
        dol_syslog($message, LOG_WARNING);
        if (class_exists('ModuleLogFile')) {
            ModuleLogFile::write($message, LOG_WARNING);
        }
        return false;
    }
}

/**
 * POINT D'APPEL UNIQUE de `Commande::cancel()` : la signature diffère selon le cœur (18 : `cancel($idwarehouse = -1)` ; 23 et 24 :
 * `cancel($user, $idwarehouse = -1)`). Sous 18, passer le `User` en premier argument le ferait lire comme entrepôt (objet interpolé en
 * chaîne par `MouvementStock::_create()` : `Error` après `begin()`, transaction orpheline, dès que `STOCK_CALCULATE_ON_VALIDATE_ORDER=1`).
 *
 * L'entrepôt est un ENTIER explicite, `-1` par défaut : aucune remise en stock à l'annulation (décision du mainteneur du 11/11/2026 ;
 * `MouvementStock::reception()` rend 0 pour un entrepôt <= 0, sans erreur ni mouvement). Le remboursement `RETURN` rend les articles par
 * le décrément NET du service de remboursement. Sous 18, le cœur lit le `User` du GLOBAL `$user`, pas de l'argument : un appel hors
 * webhook doit positionner `global $user` avant. Valeur de retour du cœur rendue telle quelle (`< 0` = échec).
 *
 * @param  object $order       Commande chargée (fetch() et lignes)
 * @param  object $user        Utilisateur de traitement
 * @param  int    $idwarehouse Entrepôt de réincrémentation (`-1` : aucun)
 * @return int                 Retour du cœur (1 = annulée, < 0 = échec)
 * @since  2.6.3
 */
function doli2shopCancelOrder($order, $user, $idwarehouse = -1)
{
    $idwarehouse = (int) $idwarehouse;
    $userFirst = doli2shopOrderCancelTakesUserFirst($order);
    dol_syslog('doli2shopCancelOrder - signature de Commande::cancel() : ' . ($userFirst ? 'forme 23/24 (user, idwarehouse)' : 'forme 18 (idwarehouse)') . ', entrepot ' . $idwarehouse, LOG_DEBUG);
    if ($userFirst) {
        return $order->cancel($user, $idwarehouse);
    }
    return $order->cancel($idwarehouse);
}

/**
 * Le premier paramètre d'`Expedition::delete()` est-il le `User` (cœurs 21 à 24 : `delete($user = null, $notrigger = 0, $also_update_stock = false)`)
 * plutôt que `$notrigger` (cœur 18 : `delete($notrigger = 0, $also_update_stock = false)`) ? Lu par réflexion sur l'objet reçu.
 *
 * @param  object $expedition Expédition (classe du cœur)
 * @return bool   true : forme 21-24 ; false : forme 18 (et défaut en cas de lecture impossible : la forme 18 n'écrit jamais un objet
 *                dans un argument entier, la forme 24 lirait l'entier comme un `User`)
 * @since  2.6.12
 */
function doli2shopExpeditionDeleteTakesUserFirst($expedition)
{
    try {
        $parameters = (new ReflectionMethod($expedition, 'delete'))->getParameters();
        return !empty($parameters) && $parameters[0]->getName() === 'user';
    } catch (\Throwable $e) {
        dol_syslog('doli2shopExpeditionDeleteTakesUserFirst - signature de Expedition::delete() illisible (' . get_class($e) . ') : forme du cœur 18 retenue', LOG_WARNING);
        return false;
    }
}

/**
 * POINT D'APPEL UNIQUE d'`Expedition::delete()` : la signature diffère selon le cœur (18 : `delete($notrigger = 0, $also_update_stock = false)` ;
 * 21 à 24 : `delete($user = null, $notrigger = 0, $also_update_stock = false)`). `$also_update_stock` est TOUJOURS vrai : sans effet hors règle
 * « stock à la clôture » + expédition clôturée, et NÉCESSAIRE dans ce cas (sinon aucune remise en stock). Réparation des expéditions de kits
 * faussées (2.6.12) : seul appelant autorisé (sentinelle de `test/fixtures/core_method_signatures.php`).
 *
 * Codes de retour du cœur : > 0 supprimée ; 0 SUPPRIMÉE mais fichiers non effacés (le `commit()` interne est déjà passé : succès avec
 * avertissement) ; < 0 échec. Rendus tels quels : c'est à l'appelant de lire 0 comme un succès.
 *
 * @param  object $expedition Expédition chargée (fetch())
 * @param  object $user       Utilisateur de traitement
 * @return int                Retour du cœur
 * @since  2.6.12
 */
function doli2shopDeleteExpedition($expedition, $user)
{
    $userFirst = doli2shopExpeditionDeleteTakesUserFirst($expedition);
    dol_syslog('doli2shopDeleteExpedition - signature d\'Expedition::delete() : ' . ($userFirst ? 'forme 21-24 (user, notrigger, also_update_stock)' : 'forme 18 (notrigger, also_update_stock)'), LOG_DEBUG);
    if ($userFirst) {
        return $expedition->delete($user, 0, true);
    }
    return $expedition->delete(0, true);
}

// ============================================================================================================
// Story commande-expedition-droits-permissions-avancees (2.6.3) : droits `*_advance` du cœur, règle unique,
// exécuteur unique, pose en mémoire pour l'utilisateur technique configuré explicitement.
// ============================================================================================================

/**
 * Table des opérations du cœur que le module appelle et que le cœur soumet à un droit : pour chacune, le libellé du droit
 * sans (`simple`) et avec (`advanced`) permissions avancées, la méthode du cœur, l'objet `$user` que le cœur lit
 * (`param` = celui passé à l'appel, `global` = `global $user` du cœur, cas de Expedition::setClosed()) et `callsCoreWithoutRight`
 * (le cœur est appelé même sans le droit : setClosed() ferme AUSSI l'expédition, qui n'exige aucun droit).
 *
 * @return array<string,array{simple:string,advanced:string,coreCall:string,userSource:string,callsCoreWithoutRight:bool,action:string}>
 * @since  2.6.3
 */
function doli2shopCoreOperationDefinitions()
{
    return array(
        'order_validate' => array('simple' => 'commande->creer', 'advanced' => 'commande->order_advance->validate', 'coreCall' => 'Commande::valid',
            'userSource' => 'param', 'callsCoreWithoutRight' => false, 'action' => 'validation de la commande'),
        'order_close' => array('simple' => 'commande->creer', 'advanced' => 'commande->order_advance->close', 'coreCall' => 'Commande::cloture',
            'userSource' => 'param', 'callsCoreWithoutRight' => false, 'action' => 'clôture de la commande'),
        'shipment_validate' => array('simple' => 'expedition->creer', 'advanced' => 'expedition->shipping_advance->validate', 'coreCall' => 'Expedition::valid',
            'userSource' => 'param', 'callsCoreWithoutRight' => false, 'action' => "validation de l'expédition"),
        'shipment_close' => array('simple' => 'commande->creer', 'advanced' => 'commande->order_advance->close', 'coreCall' => 'Expedition::setClosed',
            'userSource' => 'global', 'callsCoreWithoutRight' => true, 'action' => "clôture de la commande par la clôture de l'expédition"),
        'invoice_validate' => array('simple' => 'facture->creer', 'advanced' => 'facture->invoice_advance->validate', 'coreCall' => 'Facture::validate',
            'userSource' => 'param', 'callsCoreWithoutRight' => false, 'action' => 'validation de la facture'),
    );
}

/**
 * Table de pose : pour chaque opération, le chemin du droit AVANCÉ posé en mémoire, en LITTÉRAUX (module, niveau 2, feuille).
 * Examinée par CoreRightsExistenceGuardTest : chaque triplet doit exister dans le catalogue des cœurs 18/23/24.
 *
 * @return array<string,array{0:string,1:string,2:string}>
 * @since  2.6.3
 */
function doli2shopCoreOperationPoseTable()
{
    $coreOperationPoseTable = array(
        'order_validate' => array('commande', 'order_advance', 'validate'),
        'order_close' => array('commande', 'order_advance', 'close'),
        'shipment_validate' => array('expedition', 'shipping_advance', 'validate'),
        'shipment_close' => array('commande', 'order_advance', 'close'),
        'invoice_validate' => array('facture', 'invoice_advance', 'validate'),
    );
    return $coreOperationPoseTable;
}

/**
 * Permissions avancées actives ? (`MAIN_USE_ADVANCED_PERMS`, seul réglage qui bascule `creer` <-> `*_advance` dans le cœur.)
 *
 * @return bool
 * @since  2.6.3
 */
function doli2shopAdvancedPermsEnabled()
{
    return (bool) getDolGlobalString('MAIN_USE_ADVANCED_PERMS');
}

/**
 * Libellé du droit exigé par le cœur pour l'opération, selon le réglage (journal : droit EXACT manquant).
 *
 * @param  string $operation order_validate | order_close | shipment_validate | shipment_close | invoice_validate
 * @return string            '' si l'opération est inconnue
 * @since  2.6.3
 */
function doli2shopCoreOperationRightLabel($operation)
{
    $definitions = doli2shopCoreOperationDefinitions();
    if (!isset($definitions[$operation])) {
        return '';
    }
    return doli2shopAdvancedPermsEnabled() ? $definitions[$operation]['advanced'] : $definitions[$operation]['simple'];
}

/**
 * Cet utilisateur a-t-il le droit que le cœur exige pour l'opération ? Source unique de la règle. Aucun contournement
 * administrateur (comme le cœur). Les clés de droit sont des littéraux (CoreRightsExistenceGuardTest les vérifie).
 *
 * @param  object|null $user      Utilisateur lu par le cœur
 * @param  string      $operation Opération (doli2shopCoreOperationDefinitions())
 * @return bool
 * @since  2.6.3
 */
function doli2shopUserCanCoreOperation($user, $operation)
{
    if (!is_object($user)) {
        return false;
    }
    $advanced = doli2shopAdvancedPermsEnabled();
    switch ($operation) {
        case 'order_validate':
            return (bool) ($advanced ? $user->hasRight('commande', 'order_advance', 'validate') : $user->hasRight('commande', 'creer'));
        case 'order_close':
        case 'shipment_close':
            return (bool) ($advanced ? $user->hasRight('commande', 'order_advance', 'close') : $user->hasRight('commande', 'creer'));
        case 'shipment_validate':
            return (bool) ($advanced ? $user->hasRight('expedition', 'shipping_advance', 'validate') : $user->hasRight('expedition', 'creer'));
        case 'invoice_validate':
            return (bool) ($advanced ? $user->hasRight('facture', 'invoice_advance', 'validate') : $user->hasRight('facture', 'creer'));
    }
    return false;
}

/**
 * Registre statique du processus : jetons du contexte technique, registre des WARNING d'abstention.
 *
 * @return array{tokens:array<int,string>,lastToken:int,warned:array<string,bool>}
 * @since  2.6.3
 */
function &doli2shopCoreOperationState()
{
    static $state = array('tokens' => array(), 'lastToken' => 0, 'warned' => array());
    return $state;
}

/**
 * Remet à zéro les registres statiques (jetons du contexte technique, WARNING d'abstention). Appelée par les tests.
 *
 * @return void
 * @since  2.6.3
 */
function doli2shopResetCoreOperationState()
{
    $state = &doli2shopCoreOperationState();
    $state = array('tokens' => array(), 'lastToken' => 0, 'warned' => array());
}

/**
 * `NOLOGIN` est-il défini ? (cron CLI, cron par URL, webhook, API REST le définissent ; « Exécuter maintenant » de l'écran ne le fait pas.)
 * Surchargeable par les tests : `$GLOBALS['doli2shopTestSeams']['noLogin']`.
 *
 * @return bool
 * @since  2.6.3
 */
function doli2shopNoLoginDefined()
{
    if (defined('DOLI2SHOP_UNIT_TESTS') && isset($GLOBALS['doli2shopTestSeams']) && is_array($GLOBALS['doli2shopTestSeams']) && array_key_exists('noLogin', $GLOBALS['doli2shopTestSeams'])) {
        return (bool) $GLOBALS['doli2shopTestSeams']['noLogin'];
    }
    return defined('NOLOGIN');
}

/**
 * Écrit une ligne du journal de l'exécuteur : par le journal du SITE d'appel quand il en fournit un (journal dédié du module, préfixe de classe,
 * report transactionnel du service d'avoirs), sinon par dol_syslog().
 *
 * @param  callable|null $logger  `function (string $message, int $level)` fourni par le site d'appel, ou null
 * @param  string        $message Message
 * @param  int           $level   LOG_*
 * @return void
 * @since  2.6.3
 */
function doli2shopCoreOperationLog($logger, $message, $level)
{
    if ($logger !== null) {
        $logger((string) $message, (int) $level);
        return;
    }
    dol_syslog((string) $message, (int) $level);
}

/**
 * Un point d'entrée TECHNIQUE (webhook traité en ligne, tâche planifiée du cœur) déclare son contexte. Rend un JETON (> 0 si
 * accepté, 0 si refusé). Le type `cron` n'est accepté que si NOLOGIN est défini (« Exécuter maintenant » depuis l'écran des tâches
 * planifiées est une session écran : aucun contexte technique). Défaut = non technique : l'oubli d'un point d'entrée dégrade vers
 * « s'abstenir », jamais vers une escalade. Seuls cinq fichiers sont autorisés à l'appeler (CoreOperationCallSiteGuardTest).
 *
 * @param  string $kind 'webhook' | 'cron'
 * @return int          Jeton (> 0) ou 0
 * @since  2.6.3
 */
function doli2shopEnterTechnicalContext($kind)
{
    if ($kind !== 'webhook' && $kind !== 'cron') {
        return 0;
    }
    if ($kind === 'cron' && !doli2shopNoLoginDefined()) {
        dol_syslog('doli2shopEnterTechnicalContext - contexte technique refusé : tâche lancée depuis l\'écran (session interactive), aucune pose de droit', LOG_INFO);
        return 0;
    }
    $state = &doli2shopCoreOperationState();
    $state['lastToken']++;
    $state['tokens'][$state['lastToken']] = $kind;
    return $state['lastToken'];
}

/**
 * Referme le contexte technique ouvert par le jeton accepté (un jeton 0 ne fait rien ; deux Enter imbriqués se défont indépendamment).
 *
 * @param  int $token Jeton rendu par doli2shopEnterTechnicalContext()
 * @return void
 * @since  2.6.3
 */
function doli2shopLeaveTechnicalContext($token)
{
    $token = (int) $token;
    if ($token <= 0) {
        return;
    }
    $state = &doli2shopCoreOperationState();
    unset($state['tokens'][$token]);
}

/**
 * Le processus est-il dans un contexte technique déclaré par un point d'entrée ? (faux par défaut)
 *
 * @return bool
 * @since  2.6.3
 */
function doli2shopIsTechnicalContext()
{
    $state = &doli2shopCoreOperationState();
    return !empty($state['tokens']);
}

/**
 * Type du contexte technique courant (le plus récent) : 'webhook', 'cron' ou ''.
 *
 * @return string
 * @since  2.6.3
 */
function doli2shopTechnicalContextKind()
{
    $state = &doli2shopCoreOperationState();
    if (empty($state['tokens'])) {
        return '';
    }
    return (string) end($state['tokens']);
}

/**
 * Cet utilisateur est-il l'utilisateur technique du module, CONFIGURÉ EXPLICITEMENT ? (`DOLI2SHOP_WEBHOOK_USER_ID > 0`, ce compte,
 * actif, interne, d'une entité admise : même règle pure que le webhook, 68-22, SANS accès base : l'objet est déjà chargé.) Le repli
 * sur l'ID 1 de doli2shopResolveWebhookUserId() ne vaut JAMAIS « technique » pour la pose.
 *
 * @param  object|null $user Utilisateur lu par le cœur
 * @return array{ok:bool,reason:string} reason : '' | no_user | technical_user_not_configured | not_technical_user | technical_user_invalid
 * @since  2.6.3
 */
function doli2shopIsTechnicalUser($user)
{
    global $conf;
    if (!is_object($user) || (int) ($user->id ?? 0) <= 0) {
        return array('ok' => false, 'reason' => 'no_user');
    }
    $configuredUserId = getDolGlobalInt('DOLI2SHOP_WEBHOOK_USER_ID', 0);
    if ($configuredUserId <= 0) {
        return array('ok' => false, 'reason' => 'technical_user_not_configured');
    }
    if ((int) $user->id !== (int) $configuredUserId) {
        return array('ok' => false, 'reason' => 'not_technical_user');
    }
    $statut = isset($user->statut) ? $user->statut : (isset($user->status) ? $user->status : 0);
    $violation = doli2shopTechnicalUserRuleViolation(
        array('rowid' => (int) $user->id, 'statut' => $statut, 'fk_soc' => $user->socid ?? 0, 'entity' => $user->entity ?? 0),
        (int) (isset($conf->entity) ? $conf->entity : 1)
    );
    if ($violation !== '') {
        return array('ok' => false, 'reason' => 'technical_user_invalid');
    }
    return array('ok' => true, 'reason' => '');
}

/**
 * Le cœur contrôle-t-il le droit de clôture de commande quand Expedition::setClosed() l'appelle (cœurs < 24) ? Détection par CAPACITÉ
 * (le 3e paramètre `$checkpermission` de Commande::cloture() n'existe qu'en 24, et c'est lui que setClosed() 24 passe à 0), pas par
 * DOL_VERSION (une préversion 24 serait prise pour < 24). Limite : un cœur futur qui changerait la signature sans changer le contrôle serait
 * mal classé. Surchargeable : `$GLOBALS['doli2shopTestSeams']['setClosedChecksClosePermission']`.
 *
 * @param  string $commandeClass Classe de commande du cœur à sonder (paramètre pour les tests : une classe synthétique à 2 ou 3 paramètres)
 * @return bool
 * @since  2.6.3
 */
function doli2shopCoreSetClosedChecksClosePermission($commandeClass = 'Commande')
{
    if (defined('DOLI2SHOP_UNIT_TESTS') && isset($GLOBALS['doli2shopTestSeams']) && is_array($GLOBALS['doli2shopTestSeams']) && array_key_exists('setClosedChecksClosePermission', $GLOBALS['doli2shopTestSeams'])) {
        return (bool) $GLOBALS['doli2shopTestSeams']['setClosedChecksClosePermission'];
    }
    if (!class_exists($commandeClass)) {
        return false; // indéterminable : jamais de pose dans le doute
    }
    try {
        return (new \ReflectionMethod($commandeClass, 'cloture'))->getNumberOfParameters() < 3;
    } catch (\ReflectionException $reflectionException) {
        return false;
    }
}

/**
 * Pose en mémoire un droit sur l'objet `$user` et rend de quoi défaire CE QUE CETTE POSE A CRÉÉ (jamais un instantané complet).
 *
 * @param  object $user Utilisateur lu par le cœur
 * @param  array  $path array(module, niveau 2, feuille)
 * @return array|null   Données de restauration, null si l'arbre des droits n'est pas posable
 * @since  2.6.3
 */
function doli2shopPoseCoreRightInMemory($user, array $path)
{
    list($module, $level, $leaf) = $path;
    $undo = array('path' => $path, 'createdRights' => false, 'originalRights' => null, 'createdModule' => false, 'createdLevel' => false,
        'hadLeaf' => false, 'previousLeaf' => null);
    if (!isset($user->rights) || $user->rights === null) {
        $undo['createdRights'] = true;
        $user->rights = new \stdClass();
    } elseif (!is_object($user->rights)) {
        return null;
    }
    if (!isset($user->rights->$module)) {
        $undo['createdModule'] = true;
        $user->rights->$module = new \stdClass();
    } elseif (!is_object($user->rights->$module)) {
        return null;
    }
    if (!isset($user->rights->$module->$level)) {
        $undo['createdLevel'] = true;
        $user->rights->$module->$level = new \stdClass();
    } elseif (!is_object($user->rights->$module->$level)) {
        return null;
    }
    $levelNode = $user->rights->$module->$level;
    $undo['hadLeaf'] = property_exists($levelNode, $leaf);
    $undo['previousLeaf'] = $undo['hadLeaf'] ? $levelNode->$leaf : null;
    $levelNode->$leaf = 1;
    return $undo;
}

/**
 * Défait une pose, membre par membre, sur l'arbre COURANT (un trigger tiers peut l'avoir rechargé) : idempotent, jamais de getRights().
 *
 * @param  object $user Utilisateur lu par le cœur
 * @param  array  $undo Données rendues par doli2shopPoseCoreRightInMemory()
 * @return void
 * @since  2.6.3
 */
function doli2shopRestoreCoreRightInMemory($user, array $undo)
{
    list($module, $level, $leaf) = $undo['path'];
    if (!isset($user->rights) || !is_object($user->rights) || !isset($user->rights->$module) || !is_object($user->rights->$module)) {
        return;
    }
    $moduleNode = $user->rights->$module;
    if (isset($moduleNode->$level) && is_object($moduleNode->$level)) {
        $levelNode = $moduleNode->$level;
        if ($undo['hadLeaf']) {
            $levelNode->$leaf = $undo['previousLeaf'];
        } else {
            unset($levelNode->$leaf);
        }
        if ($undo['createdLevel'] && count(get_object_vars($levelNode)) === 0) {
            unset($moduleNode->$level);
        }
    }
    if ($undo['createdModule'] && count(get_object_vars($moduleNode)) === 0) {
        unset($user->rights->$module);
    }
    if ($undo['createdRights'] && is_object($user->rights) && count(get_object_vars($user->rights)) === 0) {
        $user->rights = $undo['originalRights'];
    }
}

/**
 * EXÉCUTEUR UNIQUE des appels au cœur soumis à un droit avancé. Table de décision, dans cet ordre :
 *  - réglage MAIN_USE_ADVANCED_PERMS désactivé : appelle `$coreCall` exactement comme avant (ni abstention, ni pose, ni INFO ; le cœur refuse seul) ;
 *  - shipment_close sur un cœur 24 (aucun contrôle de droit) : appelle `$coreCall`, aucune pose ;
 *  - droit déjà présent (natif) : appelle `$coreCall`, ne pose rien ;
 *  - droit absent, contexte technique ET utilisateur technique configuré explicitement : pose en mémoire, appelle `$coreCall` dans un `try`,
 *    restaure dans le `finally`, puis journalise un INFO d'audit (après la restauration) ;
 *  - sinon : opération à `callsCoreWithoutRight` (shipment_close) : appelle `$coreCall` SANS pose (`calledWithoutPose`) ; les autres : n'appelle PAS
 *    `$coreCall` (abstention : `performed = false`, `abstainReason`).
 * Pour shipment_close, le cœur lit `$GLOBALS['user']` : décision et pose portent sur cet objet.
 *
 * @param  object|null $user      Utilisateur passé au cœur
 * @param  string      $operation Opération (doli2shopCoreOperationDefinitions())
 * @param  callable    $coreCall  Fermeture qui ENVELOPPE le bloc d'appel au cœur existant (appel, FIX B, retry notrigger=1)
 * @param  string      $siteLabel Site d'appel pour le journal (Classe::méthode)
 * @param  callable|null $logger  Journal du site d'appel `function (string $message, int $level)` (null : dol_syslog)
 * @return array{performed:bool,result:mixed,posedRight:string|null,abstainReason:string|null,calledWithoutPose:bool}
 * @since  2.6.3
 */
function doli2shopRunCoreOperation($user, $operation, callable $coreCall, $siteLabel = '', $logger = null)
{
    $outcome = array('performed' => false, 'result' => null, 'posedRight' => null, 'abstainReason' => null, 'calledWithoutPose' => false);
    $definitions = doli2shopCoreOperationDefinitions();
    if (!isset($definitions[$operation])) {
        $outcome['abstainReason'] = 'unknown_operation';
        return $outcome;
    }
    $definition = $definitions[$operation];

    // Réglage désactivé : comportement strictement historique. Pour la FACTURE (et l'avoir), l'historique est le pré-contrôle natif `facture->creer`
    // (livré par la story facture) : abstention propre au lieu d'un refus du cœur ; les autres opérations appellent le cœur, qui refuse seul.
    if (!doli2shopAdvancedPermsEnabled()) {
        if ($operation === 'invoice_validate' && !doli2shopUserCanCoreOperation($user, $operation)) {
            $outcome['abstainReason'] = 'right_missing_setting_off';
            return $outcome;
        }
        $outcome['performed'] = true;
        $outcome['result'] = $coreCall();
        return $outcome;
    }

    $coreUser = $user;
    if ($definition['userSource'] === 'global') {
        $coreUser = isset($GLOBALS['user']) ? $GLOBALS['user'] : null;
        if (!doli2shopCoreSetClosedChecksClosePermission()) {
            // Cœur 24 : setClosed() clôt la commande sans contrôle de droit.
            $outcome['performed'] = true;
            $outcome['result'] = $coreCall();
            return $outcome;
        }
    }

    // Droit natif.
    if (doli2shopUserCanCoreOperation($coreUser, $operation)) {
        $outcome['performed'] = true;
        $outcome['result'] = $coreCall();
        return $outcome;
    }

    // Pose éligible : contexte technique ET utilisateur technique configuré explicitement.
    $abstainReason = null;
    $poseUndo = null;
    if (!is_object($coreUser)) {
        $abstainReason = 'no_user';
    } elseif (!doli2shopIsTechnicalContext()) {
        $abstainReason = 'not_technical_context';
    } else {
        $technical = doli2shopIsTechnicalUser($coreUser);
        if (!$technical['ok']) {
            $abstainReason = $technical['reason'];
        } else {
            $poseTable = doli2shopCoreOperationPoseTable();
            $poseUndo = doli2shopPoseCoreRightInMemory($coreUser, $poseTable[$operation]);
            if ($poseUndo === null) {
                $abstainReason = 'rights_tree_not_writable';
            }
        }
    }

    if ($poseUndo !== null) {
        $outcome['performed'] = true;
        $outcome['posedRight'] = $definition['advanced'];
        $contextKind = doli2shopTechnicalContextKind();
        try {
            $outcome['result'] = $coreCall();
        } finally {
            doli2shopRestoreCoreRightInMemory($coreUser, $poseUndo);
            try {
                doli2shopCoreOperationLog(
                    $logger,
                    ($siteLabel !== '' ? $siteLabel : 'doli2shopRunCoreOperation') . ' - droit ' . $definition['advanced']
                    . ' posé en mémoire pour l\'utilisateur technique ID=' . (int) $coreUser->id . ' (contexte ' . $contextKind . ') le temps de '
                    . $definition['coreCall'] . '(), restauré',
                    LOG_INFO
                );
            } catch (\Throwable $logFailure) {
                // Un journal en échec ne doit ni masquer l'exception du cœur ni faire échouer l'appel : le droit est déjà restauré
            }
        }
        return $outcome;
    }

    if ($definition['callsCoreWithoutRight']) {
        $outcome['performed'] = true;
        $outcome['calledWithoutPose'] = true;
        doli2shopCoreOperationLog(
            $logger,
            ($siteLabel !== '' ? $siteLabel : 'doli2shopRunCoreOperation') . ' - clôture de commande par le cœur refusée attendue (droit '
            . $definition['advanced'] . ' absent), rattrapage',
            LOG_DEBUG
        );
        $outcome['result'] = $coreCall();
        return $outcome;
    }

    $outcome['abstainReason'] = $abstainReason;
    return $outcome;
}

/**
 * Message et niveau du journal d'une abstention de l'exécuteur : le droit EXACT manquant et la raison. Un WARNING au plus par processus
 * et par droit (registre statique), DEBUG ensuite. Le site l'écrit avec son propre journal.
 *
 * @param  string      $operation     Opération
 * @param  string|null $abstainReason Raison rendue par doli2shopRunCoreOperation()
 * @param  bool        $once          true = limiter à un WARNING par processus et par droit ; false = toujours WARNING (agrégat de cron)
 * @return array{level:int,message:string}
 * @since  2.6.3
 */
function doli2shopCoreOperationAbstentionReport($operation, $abstainReason, $once = true)
{
    $right = doli2shopCoreOperationRightLabel($operation);
    $definitions = doli2shopCoreOperationDefinitions();
    $action = isset($definitions[$operation]) ? $definitions[$operation]['action'] : $operation;
    switch ($abstainReason) {
        case 'technical_user_not_configured':
            $why = 'aucun utilisateur technique configuré : renseigner DOLI2SHOP_WEBHOOK_USER_ID (utilisateur technique dédié) pour que le module pose ce droit en mémoire';
            break;
        case 'not_technical_user':
            $why = 'l\'utilisateur courant n\'est pas l\'utilisateur technique configuré (DOLI2SHOP_WEBHOOK_USER_ID) : aucune pose';
            break;
        case 'technical_user_invalid':
            $why = 'l\'utilisateur technique configuré (DOLI2SHOP_WEBHOOK_USER_ID) est désactivé, externe ou hors entité : aucune pose';
            break;
        case 'not_technical_context':
            $why = 'contexte interactif (écran, API REST ou tâche lancée à la main) : aucune pose';
            break;
        case 'no_user':
            $why = 'aucun utilisateur chargé : aucune pose';
            break;
        case 'right_missing_setting_off':
            $why = 'permissions avancées désactivées : l\'utilisateur n\'a pas le droit natif, aucune pose';
            break;
        default:
            $why = 'pose impossible (' . (string) $abstainReason . ')';
    }
    $level = LOG_WARNING;
    if ($once) {
        $state = &doli2shopCoreOperationState();
        if (isset($state['warned'][$right])) {
            $level = LOG_DEBUG;
        }
        $state['warned'][$right] = true;
    }
    return array('level' => $level, 'message' => 'droit ' . $right . ' manquant, ' . $action . ' non tentée (' . $why . ')');
}

/**
 * La validation de la commande a-t-elle été refusée par le cœur POUR UN DROIT ? (`NotEnoughPermissions`, cœurs 18/23/24.) Faux sous le réglage
 * désactivé : le marqueur « commande restée brouillon faute de droit » n'existe que sous permissions avancées.
 *
 * @param  object|null $order Commande après l'échec de valid()
 * @return bool
 * @since  2.6.3
 */
function doli2shopOrderValidationRefusedForRight($order)
{
    if (!doli2shopAdvancedPermsEnabled() || !is_object($order)) {
        return false;
    }
    return isset($order->error) && (string) $order->error === 'NotEnoughPermissions';
}

/**
 * Charge l'utilisateur technique du module pour une tâche qui rejoue des webhooks (2.6.3) : même règle que webhooks/index.php (configuré explicitement,
 * actif, interne, de l'entité ; `User::fetch` puis `getRights`). Rien n'est modifié : l'appelant installe l'objet dans `$GLOBALS['user']` et restaure.
 *
 * @param  object $db     Handler de base Dolibarr
 * @param  int    $entity Entité courante
 * @return array{user:object|null,reason:string} reason : '' si chargé, sinon technical_user_not_configured | not_found | disabled | external | other_entity | db_error | fetch_failed
 * @since  2.6.3
 */
function doli2shopLoadTechnicalUserForReplay($db, $entity)
{
    $configuredUserId = getDolGlobalInt('DOLI2SHOP_WEBHOOK_USER_ID', 0);
    if ($configuredUserId <= 0) {
        return array('user' => null, 'reason' => 'technical_user_not_configured');
    }
    $validation = doli2shopValidateTechnicalUser($db, $configuredUserId, (int) $entity);
    if (!$validation['ok']) {
        return array('user' => null, 'reason' => $validation['reason']);
    }
    if (!class_exists('User') && defined('DOL_DOCUMENT_ROOT')) {
        require_once DOL_DOCUMENT_ROOT . '/user/class/user.class.php';
    }
    $technicalUser = new User($db);
    if ($technicalUser->fetch($configuredUserId) <= 0) {
        return array('user' => null, 'reason' => 'fetch_failed');
    }
    if (method_exists($technicalUser, 'getRights')) {
        $technicalUser->getRights();
    } elseif (method_exists($technicalUser, 'loadRights')) {
        $technicalUser->loadRights();
    }
    return array('user' => $technicalUser, 'reason' => '');
}

/**
 * Messages de refus LOCAUX d'une synchronisation manuelle (ImportProducts::$productRefusals : déclinaison synchronisée seule,
 * garde G0) prêts pour l'ÉCRAN d'administration (2.6.7). Le texte est composé par le module mais porte une référence
 * produit saisie par l'utilisateur, et setEventMessages() rend du HTML : l'appelant doit donc échapper chaque message, sans
 * repasser par trans() (le texte est déjà traduit). Cette fonction n'échappe PAS : elle retourne le texte BRUT filtré, que l'appelant échappe par doli2shopRemoteMessages()
 * (convention du module, que TransParamGuardTest exige littéralement à l'appel de setEventMessages()). Fonction pure : entrée non tableau ou entrées non scalaires ignorées.
 *
 * @param  mixed $productRefusals Refus indexés par référence produit
 * @return string[]               Messages bruts filtrés (NON échappés), dans l'ordre
 * @since  2.6.7
 */
function doli2shopComposeLocalRefusalEventMessages($productRefusals)
{
    $messages = array();
    if (!is_array($productRefusals)) {
        return $messages;
    }
    foreach ($productRefusals as $refusalMessage) {
        if (!is_scalar($refusalMessage) || (string) $refusalMessage === '') {
            continue;
        }
        $messages[] = (string) $refusalMessage;
    }
    return $messages;
}

/**
 * Fabrique par défaut de l'action « Forcer le renvoi complet des images » : l'ImportProducts de la boutique COURANTE (jamais celui de la boutique par défaut).
 * Fonction nommée (review R1 du lot 4, Gap F1) pour que les tests l'exercent SANS lancer le renvoi : le test d'avant exécutait l'action entière avec le vrai ShopifyApi
 * (appels réseau réels, ~98 s de reprises à `sleep()` réels, un job de CI sans réseau aurait pendu).
 *
 * @param  DoliDB      $db     Connexion base de données
 * @param  int         $entity Entité
 * @param  object|null $store  Boutique courante de l'écran
 * @return ImportProducts
 * @since  2.6.11
 */
function doli2shopBuildImportProductsForStore($db, $entity, $store)
{
    require_once dirname(__FILE__) . '/../class/importproducts.class.php';
    return new ImportProducts($db, (int) $entity, $store);
}

/**
 * Action « Forcer le renvoi complet des images » d'UN produit, pour l'écran d'administration (2.7.0, re-review) : construit
 * l'ImportProducts de la boutique COURANTE, appelle ImportProducts::forceFullImageResync() et interprète le résultat. Extraite de
 * admin/setup.php pour être EXÉCUTÉE par les tests (le scan du texte de l'écran laissait passer un appel enveloppé dans `if (false)`,
 * un ImportProducts construit sans boutique — renvoi vers la boutique par défaut en multi-boutiques —, un identifiant produit décalé).
 *
 * @param  DoliDB        $db                     Connexion base de données
 * @param  object|null   $store                  Boutique courante de l'écran (doli2shopGetCurrentAdminStore()), jamais omise en multi-boutiques
 * @param  int           $entity                 Entité
 * @param  int           $dolibarrProductId      Produit Dolibarr (parent ou simple)
 * @param  callable|null $importProductsFactory  function ($db, int $entity, $store): ImportProducts — tests uniquement ; défaut : new ImportProducts
 * @return array{success: bool, numResynced: int, detail: string, refusals: array, redirectedTo: string} success = au moins un produit renvoyé
 *         (retour 0 = rien synchronisé, -1 = erreur interne : tous deux un ÉCHEC, jamais un message de réussite) ; redirectedTo = référence du
 *         PARENT quand le produit demandé est une déclinaison redirigée (ImportProducts::$redirectedProducts), sinon chaîne vide
 * @since  2.7.0
 */
function doli2shopRunForceImageResyncAction($db, $store, $entity, $dolibarrProductId, $importProductsFactory = null)
{
    if (!is_callable($importProductsFactory)) {
        $importProductsFactory = 'doli2shopBuildImportProductsForStore';
    }
    $importProducts = $importProductsFactory($db, (int) $entity, $store);
    $numResynced = (int) $importProducts->forceFullImageResync((int) $dolibarrProductId);
    $redirectedTo = '';
    if (isset($importProducts->redirectedProducts) && is_array($importProducts->redirectedProducts)) {
        foreach ($importProducts->redirectedProducts as $redirection) {
            if (is_array($redirection) && isset($redirection['requestedProductId'], $redirection['targetRef']) && (int) $redirection['requestedProductId'] === (int) $dolibarrProductId) {
                $redirectedTo = (string) $redirection['targetRef'];
                break;
            }
        }
    }
    return array(
        'success' => $numResynced > 0,
        'numResynced' => $numResynced,
        // 2.6.11 (review R3, Edge L5) : la remise à zéro n'a rien trouvé à remettre à zéro (aucune ligne d'état lue) : le renvoi est parti sans marqueur « forcé ».
        'nothingToReset' => (property_exists($importProducts, 'lastForceResetOutcome') && $importProducts->lastForceResetOutcome === null),
        // 2.6.11 (review R1, Edge E7) : images REPORTÉES (et non renvoyées) lors de ce passage : le renvoi n'est pas parti, reprise automatique au prochain cycle.
        'imagesDeferred' => (property_exists($importProducts, 'lastManualImagesDeferred') ? (int) $importProducts->lastManualImagesDeferred : 0),
        // 2.6.11 (review R3, Blind M1 / Edge R3-E3) : images BLOQUÉES (action requise, rien ne reprend seul), distinctes des images reportées.
        'imagesBlocked' => (property_exists($importProducts, 'lastManualImagesBlocked') ? (int) $importProducts->lastManualImagesBlocked : 0),
        // 2.6.11 (review R5, Blind M6 / Accept LOW-4) : parmi eux, ceux dont « Forcer » ne règle pas la cause (correction manuelle requise).
        'imagesBlockedManual' => (property_exists($importProducts, 'lastManualImagesBlockedManual') ? (int) $importProducts->lastManualImagesBlockedManual : 0),
        // 2.6.11 (review R4, Blind L2) : images au plafond d'echecs TRANSITOIRES d'ecriture d'etat (aucune action requise : ecriture retentee a chaque cycle, aucun renvoi chez Shopify).
        'imagesStateRetried' => (property_exists($importProducts, 'lastManualImagesStateRetried') ? (int) $importProducts->lastManualImagesStateRetried : 0),
        'detail' => !empty($importProducts->error) ? (string) $importProducts->error : '',
        'refusals' => is_array($importProducts->productRefusals) ? $importProducts->productRefusals : array(),
        'redirectedTo' => $redirectedTo,
    );
}

/**
 * Issue d'affichage de l'action « Forcer le renvoi complet des images » (2.6.11, review R2, Edge R2-E1 / gap G1 : l'écran annonçait un renvoi réussi alors que rien n'était parti).
 * Fonction pure, EXÉCUTÉE par les tests ; admin/setup.php choisit son message d'après elle.
 *  - `failed`           : aucun produit renvoyé (retour 0 ou -1) ;
 *  - `blocked`          : le passage s'est terminé mais les images de ce produit sont BLOQUÉES (lecture des médias tronquée et vide au-delà de la borne, état des médias non écrivable
 *                         pour une cause déterministe) : rien n'est parti et rien ne reprendra seul, la cause est à corriger (message dédié, action requise) ;
 *  - `blocked_manual`   : comme `blocked`, mais TOUS les produits bloqués ont une cause que « Forcer » ne règle pas (R5 : clé `variant_media_restore` au-delà de la borne, à rétablir à la main) : le message ne conseille pas « Forcer » ;
 *  - `state_retry`      : le produit est au plafond d'échecs TRANSITOIRES d'écriture d'état (R4) : aucun renvoi chez Shopify, l'écriture d'état est retentée à chaque cycle et la synchronisation
 *                         reprend d'elle-même dès qu'elle réussit (aucune action requise tant que cela ne dure pas) ;
 *  - `deferred`         : le passage s'est terminé mais les images de ce produit ont été REPORTÉES (lecture des médias tronquée, produit absent, budget de polling, lot en cours) :
 *                         rien n'est parti, le marqueur « forcé » reste posé, reprise automatique au prochain cycle ;
 *  - `nothing_to_reset` : aucune ligne d'état à remettre à zéro (renvoi parti sans marqueur « forcé ») ;
 *  - `forced`           : renvoi forcé réellement parti.
 *
 * @param  array $outcome Retour de doli2shopRunForceImageResyncAction()
 * @return string        `failed` | `blocked` | `blocked_manual` | `state_retry` | `deferred` | `nothing_to_reset` | `forced`
 * @since  2.6.11
 */
function doli2shopForceResyncOutcomeKind(array $outcome)
{
    if (empty($outcome['success'])) {
        return 'failed';
    }
    if (isset($outcome['imagesBlocked']) && (int) $outcome['imagesBlocked'] > 0) {
        return (isset($outcome['imagesBlockedManual']) && (int) $outcome['imagesBlockedManual'] >= (int) $outcome['imagesBlocked']) ? 'blocked_manual' : 'blocked';
    }
    if (isset($outcome['imagesStateRetried']) && (int) $outcome['imagesStateRetried'] > 0) {
        return 'state_retry';
    }
    if (isset($outcome['imagesDeferred']) && (int) $outcome['imagesDeferred'] > 0) {
        return 'deferred';
    }
    if (!empty($outcome['nothingToReset'])) {
        return 'nothing_to_reset';
    }
    return 'forced';
}

/**
 * Message d'écran de l'action « Forcer le renvoi complet des images » selon son issue (2.6.11, review R3, Blind L4). Fonction pure, EXÉCUTÉE par les tests : seule l'issue `forced` est un
 * message de succès ; `blocked`, `deferred` et `nothing_to_reset` sont des avertissements (jamais « renvoi réussi »), `failed` une erreur.
 *
 * @param  string $kind Retour de doli2shopForceResyncOutcomeKind()
 * @return array{key: string, type: string} Clé de traduction (un seul `%s` : la référence produit) et type de setEventMessages() (`mesgs` | `warnings` | `errors`)
 * @since  2.6.11
 */
function doli2shopForceResyncOutcomeMessageSpec($kind)
{
    switch ($kind) {
        case 'forced':
            return array('key' => 'ProductImagesResyncForced', 'type' => 'mesgs');
        case 'nothing_to_reset':
            return array('key' => 'ProductImagesResyncNothingToReset', 'type' => 'warnings');
        case 'deferred':
            return array('key' => 'ProductImagesResyncDeferred', 'type' => 'warnings');
        case 'blocked':
            return array('key' => 'ProductImagesResyncBlocked', 'type' => 'warnings');
        case 'blocked_manual':
            return array('key' => 'ProductImagesResyncBlockedManual', 'type' => 'warnings');
        case 'state_retry':
            return array('key' => 'ProductImagesResyncStateRetry', 'type' => 'warnings');
        default:
            return array('key' => 'ProductImagesResyncFailed', 'type' => 'errors');
    }
}

/**
 * Messages de refus LOCAUX d'une synchronisation manuelle prêts pour la réponse de l'API REST (2.6.7). Même assainissement que les
 * autres erreurs de l'API pour ce qui vient d'une saisie (la référence produit) : texte neutralisé par
 * doli2shopNeutralizeExternalText() en mode strict (aucun `<` ni `>`, caractères de contrôle remplacés, borne de longueur), mais le
 * TEXTE du refus est conservé (il n'est PAS remplacé par le message générique de sanitizeErrors() : il ne porte ni SQL ni réponse
 * Shopify, seulement des références et des identifiants). Fonction pure.
 *
 * @param  mixed $productRefusals Refus indexés par référence produit
 * @return string[]               Messages neutralisés, dans l'ordre, sans message vide
 * @since  2.6.7
 */
function doli2shopSanitizeLocalRefusalMessagesForApi($productRefusals)
{
    $messages = array();
    if (!is_array($productRefusals)) {
        return $messages;
    }
    foreach ($productRefusals as $refusalMessage) {
        $clean = doli2shopNeutralizeExternalText($refusalMessage, 1000, true);
        if ($clean !== '') {
            $messages[] = $clean;
        }
    }
    return $messages;
}
