<?php
/**
 * @file        admin/disconnect_oauth.php
 * @brief       Disconnect Shopify OAuth and clear all synchronization data
 *
 * @package     Doli2Shop
 * @subpackage  Admin
 * @category    admin
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <doli2shop@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.15
 * @since       2.1.6
 * @link        http://www.dolibarr.org
 * @link        https://doli2shop.ptitetete.org
 */

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
    $res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
    $i--;
    $j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
    $res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
    $res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
    $res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
    $res = @include "../../../main.inc.php";
}
if (!$res) {
    die("Include of main fails");
}

// Include compatibility functions for older Dolibarr versions (verifToken(), Hotfix 2.4.6)
require_once dirname(__FILE__) . '/../lib/compatibility.lib.php';

// Libraries
dol_include_once('/core/lib/admin.lib.php');
require_once '../lib/doli2shop.lib.php';
require_once '../class/storeservice.class.php';
require_once '../class/configurationMigrator.class.php';

// Load translations
$langs->loadLangs(array("admin", "doli2shop@doli2shop"));

// Access control
if (!$user->admin) {
    accessforbidden();
}

// CSRF protection
// Hotfix 2.4.6 (2/2) : réimplémentait en dur la comparaison au mauvais jeton (`newToken()` =
// jeton de la PROCHAINE requête, jamais celui réellement soumis) — cassé en silence dès que
// MAIN_SECURITY_CSRF_TOKEN_RENEWAL_ON_EACH_CALL est actif. Délégué au helper partagé
// verifToken() (lib/compatibility.lib.php), seule source de vérité pour la comparaison.
if (!verifToken()) {
    // If no token or invalid token, show confirmation page
    $action = 'confirm';
} else {
    $action = GETPOST('action', 'aZ09');
}

/*
 * Résolution de la boutique cible (Story deconnexion-oauth-ignore-le-multi-boutiques, AC1)
 * ------------------------------------------------------------------------------------------
 * Validate du 09/09/2026, réserve n°1 : cet écran résout TOUJOURS une boutique explicite — par
 * défaut ou secondaire — jamais un contexte "non résolu" façon code aveugle (cron/webhooks). Le
 * `store_id` est porté explicitement par l'URL (lien "Déconnecter" de admin/setup.php ET lien de
 * confirmation ci-dessous), et REVALIDÉ ici à chaque requête (réserve n°5) : $_SESSION n'est
 * jamais utilisée comme source de vérité entre la page de confirmation et l'action réelle.
 */
$requestedStoreId = GETPOSTINT('store_id');
$storeService = new StoreService($db);
$allStores = $storeService->getAll();
$targetStore = doli2shopResolveOAuthDisconnectStore($allStores, $requestedStoreId);

if ($requestedStoreId > 0 && $targetStore === null) {
    dol_syslog("Doli2Shop disconnect_oauth: store_id=" . $requestedStoreId . " invalide ou hors entite, repli sur la boutique par defaut", LOG_WARNING);
} elseif ($requestedStoreId > 0 && $targetStore !== null && (int) $targetStore->rowid !== $requestedStoreId) {
    // Ne devrait jamais arriver (la recherche est par rowid) — garde défensive.
    dol_syslog("Doli2Shop disconnect_oauth: résolution de boutique incohérente pour store_id=" . $requestedStoreId, LOG_ERR);
}

// Review 3 couches du 09/09/2026 (HIGH, bord n°2) : `doli2shopResolveOAuthDisconnectStore()` ne
// renvoie `null` QUE quand aucune boutique par défaut n'a pu être identifiée (aucune boutique du
// tout, ou anomalie — aucune n'a `is_default = 1`). Continuer avec `$targetStoreId = 0` ferait
// poser AUCUN filtre `fk_store` à la purge plus bas → suppression de TOUTES les commandes de
// l'entité, toutes boutiques confondues (exactement le défaut n°2 que cette story corrigeait).
// On refuse donc explicitement l'action ici, avant tout autre traitement (GET comme POST).
if ($targetStore === null) {
    dol_syslog("Doli2Shop disconnect_oauth: aucune boutique par defaut resolue pour l'entite " . $conf->entity . " - deconnexion refusee (purge non bornee aurait ete requise)", LOG_ERR);
    setEventMessages(doli2shopBuildOAuthDisconnectNoStoreMessage($langs), null, 'errors');
    header('Location: ' . dol_buildpath('/doli2shop/admin/setup.php', 1) . '?tab=settings');
    exit;
}

// Cas voisin (anomalie normalement empêchée depuis la migration update_2.6.0_2.6.0b.sql — index
// unique uk_doli2shop_stores_default_key — mais possible sur une installation restée en état
// incohérent AVANT cette migration, cf. story `doublon-is-default-boutiques-non-empeche`) : si
// PLUSIEURS lignes portent `is_default = 1`, la résolution retient la première de
// `StoreService::getAll()`, qui peut différer de la boutique affichée comme courante par
// `admin/setup.php`. On ne bloque pas (la boutique retenue reste nommée explicitement dans le
// texte de confirmation ci-dessous), mais on journalise l'anomalie pour qu'elle soit corrigée à
// la source. Détection mutualisée avec `StoreService::getDefault()` via
// `doli2shopCountDefaultStores()` (AC6, Validate 2026-09-23, point 6) — jamais une seconde boucle
// de comptage ad hoc en parallèle.
$defaultStoreCount = doli2shopCountDefaultStores($allStores);
if ($defaultStoreCount > 1) {
    dol_syslog("Doli2Shop disconnect_oauth: anomalie " . $defaultStoreCount . " boutiques is_default=1 pour l'entite " . $conf->entity . " - resolution retenue sur la boutique #" . (int) $targetStore->rowid, LOG_WARNING);
}

$targetIsDefault  = !empty($targetStore->is_default);
$targetStoreId    = (int) $targetStore->rowid;
$targetStoreLabel = doli2shopStoreDisplayLabel($targetStore);

// Review 3 couches du 09/09/2026 (HIGH, bord n°1) : sûr uniquement en mono-boutique garanti par
// construction (cf. PHPDoc de `doli2shopShouldPurgeOrphanedStoreRows()`, lib/doli2shop.lib.php).
$includeOrphanedStoreRows = doli2shopShouldPurgeOrphanedStoreRows($allStores, $targetIsDefault);

// Domaine affiché — même règle que admin/setup.php (:1072-1079) : la boutique par défaut lit les
// constantes globales legacy DOLI2SHOP_*, une boutique secondaire lit sa propre ligne `stores`.
$connected_shop = (!$targetStore->is_default)
    ? (string) $targetStore->shop_domain
    : getDolGlobalString('DOLI2SHOP_STORE_HOSTNAME');

/*
 * Actions
 */

if ($action == 'disconnect' && verifToken()) {
    $error = 0;

    // 2.6.3 : aucun recalcul des CRONs produits ici — la déconnexion ne retire QUE les constantes OAuth de la boutique par
    // défaut (13 noms) ou, pour une secondaire, sa série d'échecs d'échange (3 noms suffixés), et purge ses données : la ligne `llx_doli2shop_stores` garde son jeton, donc l'union des boutiques traitées par
    // les CRONs ne change pas (un recalcul serait inerte et ferait deux passages inutiles par le gate de licence).

    $db->begin();
    $legacyPurgeLog = '';

    // 1. Delete OAuth constants — les 13 constantes globales SEULEMENT si la cible est la boutique par défaut (AC1) ; une secondaire n'a que ses 3 FAIL_*_<rowid> (branche else). Les
    //    constantes DOLI2SHOP_* sont globales à l'entité et n'appartiennent qu'à la boutique par
    //    défaut (invariant Epic 47) : les supprimer pour une boutique SECONDAIRE couperait la
    //    connexion de la boutique par défaut au lieu de celle réellement sélectionnée — exactement
    //    le défaut n°1 de cette story. La déconnexion des identifiants propres d'une boutique
    //    secondaire (ligne `llx_doli2shop_stores`) n'est pas couverte ici — cf. réserve n°3 du
    //    Validate, sémantique volontairement non spécifiée par cette story (hors périmètre).
    if ($targetIsDefault) {
        $consts_to_delete = array(
            'DOLI2SHOP_STORE_HOSTNAME',
            'DOLI2SHOP_ACCESS_TOKEN',
            'DOLI2SHOP_API_KEY',
            'DOLI2SHOP_API_SECRET_KEY',
            'DOLI2SHOP_OAUTH_SCOPES',
            'DOLI2SHOP_OAUTH_CONNECTED_AT',
            'DOLI2SHOP_LOCATION_ID',
            'DOLI2SHOP_VENDOR',
            // 2.6.3 (disconnect-oauth-residus-jeton) : le reste du triplet du jeton et la série d'échecs d'échange. REFRESH_TOKEN
            // est un SECRET (il permet d'obtenir un nouveau jeton d'accès) ; EXPIRES_AT se lit avec lui (freshestTokenState()) ;
            // la série FAIL_* n'est plus écartée une fois OAUTH_CONNECTED_AT supprimé (marqueur vide = « pas périmée »), donc
            // resterait vivante pour une boutique déconnectée. Noms identiques à ShopifyApi::TOKEN_EXCHANGE_FAIL_*_CONST.
            // RESTE HORS DE CETTE LISTE (story 2.7.0 disconnect-oauth-ligne-stores-garde-les-secrets) : les colonnes
            // access_token, api_key et api_secret de la ligne `llx_doli2shop_stores` (refresh_token et token_expires_at de la
            // ligne sont vidés plus bas).
            'DOLI2SHOP_REFRESH_TOKEN',
            'DOLI2SHOP_TOKEN_EXPIRES_AT',
            'DOLI2SHOP_TOKEN_EXCHANGE_FAIL_SINCE',
            'DOLI2SHOP_TOKEN_EXCHANGE_FAIL_COUNT',
            'DOLI2SHOP_TOKEN_EXCHANGE_FAIL_LAST'
        );
        // 2.6.3 (deconnexion-jeton-ressuscite-par-migration-sql-2-1-6) : sql/update_2.1.5_2.1.6.sql, rejoué par le cœur à chaque
        // activation du module, recopie SHOPIFYINTEGRATION_* puis SHOPIFY_* vers DOLI2SHOP_* dès que la cible est absente ; aucun code
        // ne supprimait jamais ces anciens noms, donc une boutique déconnectée récupérait ses anciens identifiants. Supprimés ici, dans
        // la même transaction et par la même boucle unique, entité courante seulement. Noms DÉRIVÉS de $consts_to_delete (remplacement
        // du préfixe), jamais une seconde liste : les 13 SHOPIFYINTEGRATION_* puis les 13 SHOPIFY_* (ordre figé). Les constantes
        // vivantes SHOPIFY_WEBHOOK_* / SHOPIFY_INTEGRATION_* n'ont aucun suffixe commun avec la liste : elles ne sont jamais visées.
        // $consts_to_delete reste, telle quelle, l'unique argument de getLegacyColumnsForConstants() plus bas.
        $legacyConstNamesToDelete = array();
        foreach (array('SHOPIFYINTEGRATION_', 'SHOPIFY_') as $legacyConstPrefix) {
            foreach ($consts_to_delete as $connectionConstName) {
                $legacyConstNamesToDelete[] = $legacyConstPrefix . substr($connectionConstName, strlen('DOLI2SHOP_'));
            }
        }
        $constNamesToDelete = array_merge($consts_to_delete, $legacyConstNamesToDelete);
    } else {
        // 2.6.3 (deconnexion-secondaire-marqueur-et-compteurs) : boutique SECONDAIRE = SEULEMENT sa série d'échecs d'échange
        // (noms de base de ShopifyApi::TOKEN_EXCHANGE_FAIL_*_CONST + '_<rowid ciblé>', noms exacts, jamais de LIKE). Une série
        // périmée est sans objet une fois déconnectée, et un nouvel échec la recrée. RESTENT volontairement : le marqueur
        // DOLI2SHOP_OAUTH_CONNECTED_AT_<rowid> et les identifiants de la ligne `stores` (la secondaire reste synchronisée et
        // éligible à la migration du jeton) : story 2.7.0 disconnect-oauth-ligne-stores-garde-les-secrets, étendue aux secondaires.
        // Littéraux terminés par '_' (reconnus par StoreScopedConstantsRegistryGuardTest comme sites des bases du registre ; la page ne charge
        // pas ShopifyApi, donc pas d'appel au registre `doli2shopStoreScopedConstantNames`). Variable DISTINCTE de $consts_to_delete (liste des 13 de la boutique par défaut, lue par les gardes), ordre figé.
        $secondaryStreakConstsToDelete = array(
            'DOLI2SHOP_TOKEN_EXCHANGE_FAIL_SINCE_' . $targetStoreId,
            'DOLI2SHOP_TOKEN_EXCHANGE_FAIL_COUNT_' . $targetStoreId,
            'DOLI2SHOP_TOKEN_EXCHANGE_FAIL_LAST_' . $targetStoreId
        );
        $constNamesToDelete = $secondaryStreakConstsToDelete;
    }

    // Boucle UNIQUE de suppression (une seule dans la page : garde OAuthTokenTripletWriterGuardTest), retour lu.
    foreach ($constNamesToDelete as $const_name) {
        $result = dolibarr_del_const($db, $const_name, $conf->entity);
        if ($result < 0) {
            $error++;
            dol_syslog("Doli2Shop disconnect_oauth: Failed to delete constant " . $const_name, LOG_ERR);
        }
    }

    if ($targetIsDefault) {
        // 2.6.3 (review 4 couches, MEDIUM) : la ligne `stores` de la boutique par défaut garde sinon l'ANCIEN couple
        // refresh_token / token_expires_at ; après une reconnexion sans couple signé, fetchFreshTokenState() préfère cette
        // ligne (les constantes n'ont plus d'échéance) et apparie le jeton d'accès NEUF à l'ancien refresh_token (invalid_grant
        // au renouvellement suivant). Vidés ici, dans la même transaction, retour lu. api_key / api_secret / access_token de la
        // ligne restent : story 2.7.0 disconnect-oauth-ligne-stores-garde-les-secrets. Jamais de valeur dans le journal.
        $sqlClearStoreRenewal = "UPDATE " . MAIN_DB_PREFIX . "doli2shop_stores SET refresh_token = NULL, token_expires_at = NULL"
            . " WHERE rowid = " . $targetStoreId . " AND entity = " . (int) $conf->entity;
        if (!$db->query($sqlClearStoreRenewal)) {
            $error++;
            dol_syslog("Doli2Shop disconnect_oauth: Failed to clear refresh_token/token_expires_at of store #" . $targetStoreId . ": " . $db->lasterror(), LOG_ERR);
        }

        // 2.6.3 (deconnexion-jeton-ressuscite-par-migration-legacy) : l'ancienne table `llx_doli2shop_storedetails`, tant qu'elle
        // existe (installations jamais nettoyées par un POST/CLI), garde les MÊMES valeurs que les constantes supprimées ci-dessus ;
        // ConfigurationMigrator les recopierait dans llx_const (GET additif, POST, CLI, activation) : la boutique redeviendrait
        // « connectée » avec les anciens identifiants. Vidées ici, dans la même transaction, pour l'entité courante SEULEMENT et
        // pour les colonnes de la liste déduite du mapping du migrateur (`$consts_to_delete` passée telle quelle) : les réglages
        // ordinaires de la ligne ne sont pas touchés, la ligne et la table restent à la charge de la migration (hors GET). Colonne
        // NOT NULL (schéma historique : hôte, jeton, clé, secret) => '' ; sinon NULL. Retour lu : refus => $error, rollback commun.
        // Colonnes lues dans information_schema (table absente => aucune colonne => rien à faire). Jamais de valeur dans le journal.
        // Review 13/11/2026 : lecture d'information_schema et DATABASE() = MySQL/MariaDB seulement (type de base lu) ; colonne NOT NULL
        // NON textuelle (INT, DATETIME...) : '' serait refusé en mode strict et NULL aussi, la colonne est laissée telle quelle et
        // journalisée (WARNING, noms seulement) plutôt que de bloquer la déconnexion ; table disparue entre la lecture du schéma et
        // l'UPDATE (course avec le DROP de la migration, erreur 1146) = « rien à faire ». Le journal de succès part APRÈS le commit.
        $legacyDbType = isset($db->type) ? (string) $db->type : 'mysqli';
        if (in_array($legacyDbType, array('mysql', 'mysqli'), true)) {
            $legacyTable = MAIN_DB_PREFIX . 'doli2shop_storedetails';
            $legacyColumnsToClear = ConfigurationMigrator::getLegacyColumnsForConstants($consts_to_delete);
            $sqlLegacySchema = "SELECT COLUMN_NAME AS column_name, IS_NULLABLE AS is_nullable, DATA_TYPE AS data_type FROM information_schema.COLUMNS"
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $db->escape($legacyTable) . "'";
            $resqlLegacySchema = $db->query($sqlLegacySchema);
            if (!$resqlLegacySchema) {
                $error++;
                dol_syslog("Doli2Shop disconnect_oauth: Failed to read the schema of " . $legacyTable . ": " . $db->lasterror(), LOG_ERR);
            } else {
                $legacyAssignments = array();
                $legacySkipped = array();
                while ($legacyColumn = $db->fetch_object($resqlLegacySchema)) {
                    if (!in_array(strtolower((string) $legacyColumn->column_name), $legacyColumnsToClear, true)) {
                        continue;
                    }
                    $legacyName = (string) $legacyColumn->column_name;
                    $legacyIsTextual = in_array(strtolower((string) $legacyColumn->data_type), array('char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'), true);
                    if (strtoupper((string) $legacyColumn->is_nullable) === 'YES') {
                        $legacyValue = 'NULL';
                    } elseif ($legacyIsTextual) {
                        $legacyValue = "''";
                    } else {
                        $legacySkipped[] = $legacyName;
                        continue;
                    }
                    $legacyAssignments[$legacyName] = '`' . str_replace('`', '``', $legacyName) . '` = ' . $legacyValue;
                }
                $db->free($resqlLegacySchema);
                if (!empty($legacySkipped)) {
                    dol_syslog("Doli2Shop disconnect_oauth: Legacy credential columns left as is (NOT NULL and not textual): " . implode(', ', $legacySkipped), LOG_WARNING);
                }
                if (!empty($legacyAssignments)) {
                    $sqlClearLegacy = "UPDATE `" . $legacyTable . "` SET " . implode(', ', $legacyAssignments)
                        . " WHERE entity = " . (int) $conf->entity;
                    $resqlClearLegacy = $db->query($sqlClearLegacy);
                    if (!$resqlClearLegacy) {
                        if ((int) $db->lasterrno() !== 1146) {
                            $error++;
                            dol_syslog("Doli2Shop disconnect_oauth: Failed to clear legacy credential columns (" . implode(', ', array_keys($legacyAssignments)) . ") of " . $legacyTable . ": " . $db->lasterror(), LOG_ERR);
                        }
                    } elseif ($db->affected_rows($resqlClearLegacy) > 0) {
                        $legacyPurgeLog = "Doli2Shop disconnect_oauth: Cleared legacy credential columns (" . implode(', ', array_keys($legacyAssignments)) . ") of " . $legacyTable . " for entity " . (int) $conf->entity;
                    }
                }
            }
        }
    }

    // 2.6.3 : l'attente de détection d'emplacement de la boutique déconnectée (constante par boutique) est remise à zéro.
    doli2shopClearLocationDetectionRetry($db, $targetStoreId, (int) $conf->entity);

    // Story reconnect-flag-jamais-remis-a-zero-disconnect-oauth.md (AC2 — DÉCISION DU MAINTENEUR,
    // review 3 couches 2026-09-23) : REMPLACE le choix initial du Dev Agent Record ci-dessous
    // (conservé en historique) — le flag "reconnexion requise"
    // (`stores.token_reconnect_required` / DOLI2SHOP_TOKEN_RECONNECT_REQUIRED) EST DÉSORMAIS
    // REMIS À 0 aussi à la déconnexion, sur la boutique EXPLICITEMENT ciblée par CE disconnect
    // ($targetStore résolu ci-dessus par doli2shopResolveOAuthDisconnectStore() — jamais un
    // contexte implicite) : ligne `stores` toujours, constante DOLI2SHOP_TOKEN_RECONNECT_REQUIRED
    // seulement si $targetIsDefault (invariant Epic 47 inchangé). Best-effort journalisé (voir
    // doli2shopResetReconnectRequiredAfterDisconnect(), lib/doli2shop.lib.php) — appelé APRÈS le
    // $db->commit() plus bas, jamais dans ce bloc $error/rollback : un échec isolé de cette
    // écriture ne doit jamais faire échouer un disconnect par ailleurs réussi.
    //
    // Ancien choix (Task 1 du Dev Agent Record, ne plus s'y fier) : « ne pas toucher au flag au
    // disconnect », justifié par le fait qu'une reconnexion complète le remet de toute façon à 0.
    // Ce raisonnement restait vrai, mais laissait un signal "reconnexion requise" affiché pour une
    // boutique déjà déconnectée — trompeur pour l'admin entre le disconnect et la prochaine
    // reconnexion. Le mainteneur a tranché pour l'effacement immédiat.

    // 2. Purge des commandes synchronisées, bornée à la boutique déconnectée (AC2 de
    //    deconnexion-oauth-ignore-le-multi-boutiques.md, story distincte de celle documentée
    //    juste au-dessus). Les tables `doli2shop_products_mapping` et
    //    `doli2shop_collections_mapping` promises par l'ancien
    //    texte n'existent dans AUCUN fichier sql/ du dépôt (AC3, Validate constat n°3) — le code
    //    mort correspondant est retiré, sans y substituer de nouvelle purge (llx_doli2shop_products
    //    et llx_doli2shop_collections ne sont pas touchées ; llx_doli2shop_collections n'a d'ailleurs
    //    pas de colonne fk_store — réserve n°4 du Validate, lecture sûre).
    $table = MAIN_DB_PREFIX . 'doli2shop_orders';
    $sql_check = "SHOW TABLES LIKE '" . $db->escape($table) . "'";
    $resql_check = $db->query($sql_check);
    if ($resql_check && $db->num_rows($resql_check) > 0) {
        $sql = doli2shopBuildOAuthPurgeSql($table, (int) $conf->entity, $targetStoreId, $includeOrphanedStoreRows);
        $resql = $db->query($sql);
        if (!$resql) {
            $error++;
            dol_syslog("Doli2Shop disconnect_oauth: Failed to purge table " . $table . ": " . $db->lasterror(), LOG_ERR);
        } else {
            $affected = $db->affected_rows($resql);
            dol_syslog("Doli2Shop disconnect_oauth: Purged " . $affected . " rows from " . $table . " (store #" . $targetStoreId . ", orphaned fk_store=0 rows included: " . ($includeOrphanedStoreRows ? 'yes' : 'no') . ")", LOG_INFO);
        }
    }

    // 3. Clear ShopifyApi cache (will be rebuilt on next use)
    // This is done automatically when new configuration is loaded

    // 2.6.3 : retour de commit() LU (le cœur rend 1 ou 0). Un COMMIT refusé (interblocage, connexion
    // perdue, base en lecture seule) bascule sur la branche d'échec ci-dessous (rollback + message
    // ShopifyDisconnectError) : ni remise à zéro du drapeau de reconnexion ni redirection de succès.
    if (!$error) {
        $committed = ($db->commit() > 0);
        if (!$committed) {
            $error++;
            dol_syslog("Doli2Shop disconnect_oauth: COMMIT refused, disconnect rolled back (store #" . $targetStoreId . ")", LOG_ERR);
        }
    }

    if (!$error) {
        // AC2 (décision mainteneur, review 3 couches 2026-09-23) : best-effort journalisé, APRÈS
        // le commit ci-dessus, jamais dans le $error/rollback qui gouverne la suppression des
        // constantes et la purge des commandes plus haut.
        doli2shopResetReconnectRequiredAfterDisconnect($db, $storeService, $targetStore, $targetIsDefault, (int) $conf->entity);
        if ($legacyPurgeLog !== '') {
            dol_syslog($legacyPurgeLog, LOG_INFO);
        }

        dol_syslog("Doli2Shop disconnect_oauth: Successfully disconnected Shopify OAuth for entity " . $conf->entity . " (store #" . $targetStoreId . ")", LOG_INFO);
        setEventMessages($langs->trans("ShopifyDisconnectSuccess"), null, 'mesgs');
        header('Location: ' . dol_buildpath('/doli2shop/admin/setup.php', 1) . '?tab=settings&disconnected=1&store_id=' . $targetStoreId);
        exit;
    } else {
        $db->rollback();
        setEventMessages($langs->trans("ShopifyDisconnectError"), null, 'errors');
    }
}

/*
 * View
 */

$page_name = $langs->trans("DisconnectShopify");
llxHeader('', $page_name);

// Story licence-prevenir-et-permettre-de-renouveler (AC3) : bandeau de licence sur tous les
// écrans d'administration, pas seulement les deux onglets historiques.
doli2shopShowLicenseWarningBanner();

print load_fiche_titre($page_name, '', 'title_setup');

$head = doli2shopAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans("Doli2ShopSetup"), -1, "doli2shop@doli2shop");
// Pas de barre de contexte : le store_id résolu ci-dessus (URL, jamais la session) pilote déjà
// intégralement la boutique concernée sur cet écran.

// Confirmation page
print '<div class="center" style="padding: 30px;">';

print '<div style="background: linear-gradient(135deg, #dc3545 0%, #c82333 100%); border-radius: 12px; padding: 30px; color: white; max-width: 600px; margin: 0 auto;">';
print '<h2 style="margin: 0 0 20px 0; color: white;"><i class="fas fa-exclamation-triangle"></i> ' . $langs->trans("DisconnectShopifyConfirmTitle") . '</h2>';

// Current connection info
if (!empty($connected_shop)) {
    print '<p style="background: rgba(255,255,255,0.2); padding: 15px; border-radius: 8px; margin-bottom: 20px;">';
    print '<strong>' . $langs->trans("CurrentlyConnectedTo") . ':</strong><br>';
    print '<span style="font-size: 1.2em;">' . dol_escape_htmltag($connected_shop) . '</span>';
    print '</p>';
}

// AC3 : le texte décrit EXACTEMENT ce qui va se passer, la boutique concernée nommément, et ce
// qui est conservé — clé paramétrée (réserve n°6 du Validate, 5 langues).
print '<p style="margin-bottom: 25px;">' . $langs->trans("DisconnectShopifyWarning", doli2shopTransParam($targetStoreLabel)) . '</p>';

print '<ul style="text-align: left; background: rgba(255,255,255,0.1); padding: 15px 15px 15px 35px; border-radius: 8px; margin-bottom: 25px;">';
if ($targetIsDefault) {
    print '<li>' . $langs->trans("DisconnectWarningCredentials") . '</li>';
}
print '<li>' . $langs->trans("DisconnectWarningOrders") . '</li>';
print '<li>' . $langs->trans("DisconnectWarningMappingsKept") . '</li>';
if (!$targetIsDefault) {
    print '<li>' . $langs->trans("DisconnectWarningSecondaryCredentialsUnchanged") . '</li>';
}
print '</ul>';

print '<p style="font-weight: bold; margin-bottom: 25px;">' . $langs->trans("DisconnectActionIrreversible") . '</p>';

print '<div style="display: flex; gap: 15px; justify-content: center; flex-wrap: wrap;">';

// Cancel button
print '<a href="' . dol_buildpath('/doli2shop/admin/setup.php', 1) . '?tab=settings&store_id=' . $targetStoreId . '" class="button" style="background: white; color: #333; border: none; padding: 12px 25px;">';
print '<i class="fas fa-arrow-left"></i> ' . $langs->trans("Cancel");
print '</a>';

// Confirm disconnect button — store_id porté explicitement (réserve n°5), jamais la session.
print '<a href="' . dol_escape_htmltag($_SERVER['PHP_SELF']) . '?action=disconnect&token=' . newToken() . '&store_id=' . $targetStoreId . '" class="button" style="background: #fff; color: #dc3545; border: 2px solid #fff; padding: 12px 25px; font-weight: bold;">';
print '<i class="fas fa-unlink"></i> ' . $langs->trans("ConfirmDisconnect");
print '</a>';

print '</div>';
print '</div>';

print '</div>';

print dol_get_fiche_end();

llxFooter();
$db->close();
