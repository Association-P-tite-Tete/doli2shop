<?php
/**
 * @file        webhooks/index.php
 * @brief       Entry point for Shopify webhook HTTP POST requests
 *
 * This file receives webhook notifications from Shopify, validates HMAC signature,
 * and dispatches events to the WebhookManager for processing.
 *
 * Story webhooks-multicompany-sans-resolution-d-entite (v2.5.3) : sous Multicompany, ce
 * script résout maintenant l'entité qui porte la configuration de la boutique EMETTRICE
 * (X-Shopify-Shop-Domain) avant toute lecture de configuration, avant le chargement de $user
 * et avant l'instanciation de WebhookManager — voir doli2shopResolveEntityForShopDomain()
 * (lib/doli2shop.lib.php). AC6(e) — condition de sécurité documentée, non vérifiable par le
 * code : CHAQUE entité doit avoir sa PROPRE app Shopify (donc son propre secret HMAC). Deux
 * entités partageant le même secret rendraient un payload signé valide pour l'une rejouable
 * vers l'autre (le sélecteur d'entité, lui, n'est pas signé). La clé de déduplication des
 * webhooks porte sur (webhook_id, entity) — llx_doli2shop_webhook_events, index
 * uk_doli2shop_webhook_events_dedup — donc un tel rejeu ne serait PAS filtré comme doublon.
 *
 * Story webhooks-domaine-inconnu-rejete (v2.6.3, CRITICAL-1a) : un domaine de boutique non
 * configuré (hors format, inconnu, ou absent de `llx_doli2shop_stores` de l'entité) est refusé par
 * un 401 INDISCERNABLE d'un HMAC invalide, avant le chargement de $user, avant `new WebhookManager`
 * et avant tout INSERT ; une panne SQL pendant la vérification répond 503 + Retry-After. Ne ferme
 * PAS CRITICAL-1 seule (secret de l'app commun : voir webhooks-etat-relu-avant-ecriture).
 *
 * Story webhooks-hmac-avant-utilisateur-taille-debit (v2.6.3, MEDIUM-6 / MEDIUM-7 / LOW-10) : les
 * décisions d'avant traitement sont portées par WebhookEntryGate (405, 413, 400, 401, 429, 503,
 * continuer) ; ce script ne fait que les APPLIQUER. L'authentification (HMAC puis domaine) précède le
 * chargement de l'utilisateur ET `new WebhookManager` ; le corps est plafonné (413) ; la limitation
 * de débit par domaine (429) est livrée DÉSACTIVÉE ; aucune valeur d'en-tête brute n'est journalisée.
 *
 * @package     ShopifyIntegration
 * @subpackage  Webhooks
 * @category    webhooks
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.15
 * @since       2.1.8
 * @link        https://doli2shop.ptitetete.org
 */

// Webhook endpoint - no authentication required (HMAC validation is done instead)
define('NOLOGIN', 1);
define('NOCSRFCHECK', 1);
define('NOIPCHECK', 1);
define('NOBROWSERNOTIF', 1);
// Story 59-3 : un webhook Shopify n'est jamais rejoué par un navigateur avec cookie de session
// et s'authentifie par HMAC, pas par session. NOSESSION empêche main.inc.php d'appeler
// session_start() (main.inc.php ~L.127) : plus de fichier de session ouvert par appel entrant
// (jusqu'à des dizaines/minute). NOTOKENRENEWAL empêche la rotation du jeton CSRF
// (main.inc.php ~L.333) — sans session, $_SESSION['token']/['newtoken'] n'existeraient de toute
// façon pas, mais le déclarer documente l'intention et évite toute dépendance implicite.
// Sans impact sur $user : avec NOLOGIN déjà actif, master.inc.php ne peuple jamais $user depuis
// la session — il est reconstruit plus bas indépendamment, comme aujourd'hui.
define('NOSESSION', 1);
define('NOTOKENRENEWAL', 1);

// Load Dolibarr environment - cascade 3 levels
$res = 0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
    $res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"] . "/main.inc.php";
}
// Try main.inc.php into web root detected using web root calculated from SCRIPT_FILENAME
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
    $i--;
    $j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1)) . "/main.inc.php")) {
    $res = @include substr($tmp, 0, ($i + 1)) . "/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1))) . "/main.inc.php")) {
    $res = @include dirname(substr($tmp, 0, ($i + 1))) . "/main.inc.php";
}
// Try main.inc.php using relative path
if (!$res && file_exists("../../main.inc.php")) {
    $res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
    $res = @include "../../../main.inc.php";
}
if (!$res) {
    http_response_code(500);
    echo json_encode(['error' => 'Dolibarr environment not found']);
    exit;
}

// Include compatibility functions for older Dolibarr versions
require_once dirname(__FILE__) . '/../lib/compatibility.lib.php';

// Story webhooks-multicompany-sans-resolution-d-entite : fonctions de résolution d'entité
// multi-tenant (doli2shopResolveEntityForShopDomain(), doli2shopValidateShopDomainFormat()).
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';

// Load WebhookManager (which loads handlers internally). La CLASSE est chargée ici, mais
// n'est INSTANCIÉE (new WebhookManager) que plus bas, APRÈS l'authentification (2.6.3) : son
// constructeur instancie ShopifyApi (configuration, rafraîchissement de jeton : HTTP et écritures).
require_once dirname(__FILE__) . '/../class/webhookmanager.class.php';
require_once dirname(__FILE__) . '/../class/webhookauthenticator.class.php';
require_once dirname(__FILE__) . '/../class/webhookentrygate.class.php';

// ========================================
// Décisions d'avant traitement (WebhookEntryGate, 2.6.3)
// ========================================
// Ordre porté par WebhookEntryGate::evaluate() : méthode POST (405) -> plafond de taille (413,
// avant la lecture du corps, lecture bornée à plafond + 1 octet) -> corps vide (400) -> en-têtes
// requis -> résolution d'entité -> authentification HMAC puis domaine (401 uniforme / 503) ->
// limitation de débit (429, désactivée par défaut). Ce script n'applique que la décision.
//
// Anciens commentaires de ce bloc, conservés car l'ordre en dépend :
//
// (a) Revue 3 couches (webhooks-multicompany-sans-resolution-d-entite, HIGH, Blind Hunter) : les
//     contrôles méthode / corps / en-têtes précèdent la résolution d'entité. Placés après, ils
//     créaient un oracle d'énumération : une simple requête GET (sans HMAC, sans corps) portant un
//     domaine déclaré sur DEUX entités sortait en 401 par la branche « ambiguïté », alors que le
//     même GET portant un autre domaine sortait en 405. Aucun de ces contrôles ne lit la
//     configuration (ni getDolGlobalString(), ni $user, ni WebhookManager) — à UNE exception
//     documentée : le plafond de taille (doli2shopWebhookMaxBodyBytes), limite d'INSTANCE lue sur
//     l'entité courante parce que le 413 doit précéder la lecture du corps.
// (b) AC6 : X-Shopify-Shop-Domain n'est PAS signé et est lu avant toute vérification HMAC. Ce
//     sélecteur reste sain à condition que RIEN ne soit écrit en base avant la validation de la
//     signature (WebhookManager::receive() refait HMAC -> dédup lecture seule -> INSERT).
// (c) AC6(e) — condition de sécurité non vérifiable par le code : CHAQUE entité doit avoir sa
//     PROPRE app Shopify (donc son propre secret HMAC).
// (d) Résolution d'entité : `ambiguous`, `invalid_format`, `unknown` = 401 INDISCERNABLE d'un HMAC
//     invalide (AC6(b) : jamais un oracle d'énumération des boutiques) ; `error` (panne SQL) =
//     503 retentable, jamais 401 ; `disabled` (Multicompany inactif) : rien à résoudre.

// Ligne « Received » : valeurs assainies (doli2shopNeutralizeForLog), jamais d'en-tête brut.
$webhookGate = new WebhookEntryGate();
dol_syslog($webhookGate->describeRequest($_SERVER), LOG_INFO);

$resolveWebhookEntity = function ($shopDomainHeader) use ($db) {
    return doli2shopResolveEntityForShopDomain($db, $shopDomainHeader);
};
$applyWebhookEntity = function (array $entityResolution) use ($db) {
    global $conf, $mysoc;
    $resolvedEntity = (int) $entityResolution['entity'];
    // AC5 : rétrocompatibilité stricte — si l'entité résolue est déjà l'entité courante, aucun
    // rechargement (setEntityValues() elle-même no-op sur entité inchangée, mais on évite même
    // l'appel pour ne pas rebuilder $mysoc pour rien).
    if ($resolvedEntity === (int) $conf->entity) {
        return;
    }
    $conf->setEntityValues($db, $resolvedEntity);

    // AC5bis : $mysoc est construit une seule fois dans master.inc.php, AVANT que l'entité ne soit
    // connue (chemin NOLOGIN) — donc depuis les constantes MAIN_INFO_SOCIETE_* de l'entité 1.
    // setEntityValues() recharge $conf mais PAS $mysoc. Sans ce rechargement, une commande de
    // l'entité résolue serait calculée (Commande::addline()/calcul_price_total()) avec la société de
    // l'entité 1 : pays du vendeur et régime de TVA faux, erreur comptable silencieuse.
    if (is_object($mysoc) && method_exists($mysoc, 'setMysoc')) {
        $mysoc->setMysoc($conf);
    }

    dol_syslog(
        "Doli2Shop Webhook: entity resolved to " . $resolvedEntity
            . " (source=" . doli2shopNeutralizeForLog(isset($entityResolution['source']) ? $entityResolution['source'] : '') . "), config + \$mysoc reloaded",
        LOG_INFO
    );
};
$currentWebhookEntity = function () {
    global $conf;
    return (int) $conf->entity;
};
// Seuil de débit lu APRÈS la résolution d'entité (constante de l'entité de la boutique émettrice).
$webhookRateLimitSetting = function () {
    return doli2shopWebhookRateLimitPerMinute();
};

$entryDecision = $webhookGate->evaluate(
    $_SERVER,
    fopen('php://input', 'rb'),
    $db,
    doli2shopWebhookMaxBodyBytes(),
    $resolveWebhookEntity,
    $applyWebhookEntity,
    $currentWebhookEntity,
    $webhookRateLimitSetting
);
// Refus (405, 413, 400, 401, 503, 429) : la réponse part ICI, avant toute autre opération.
// 2.6.3 (webhooks-rejets-hmac-visibles, 68-14b) : le comptage des rejets `hmac_invalid` / `domain_unknown`
// est le rappel de l'applicateur : il s'exécute APRÈS l'envoi de la réponse (flush), dans un try/catch isolé,
// et branché sur la CAUSE de la décision (jamais sur un message d'erreur), pour l'entité VÉRIFIÉE portée par la décision
// (`countEntity`) et jamais pour `$conf->entity`, que l'appelant peut forger (`?loginfunction=1&entity=N`). Code et corps des
// réponses inchangés ; seuls les deux refus comptés partent avec `Connection: close` et `Content-Length`.
doli2shopApplyWebhookEntryDecision($entryDecision, function () use ($db, $entryDecision) {
    doli2shopRecordWebhookRejection($db, $entryDecision, $_SERVER);
});

$payload = $entryDecision['request']['payload'];
$hmacHeader = $entryDecision['request']['hmac'];
$topic = $entryDecision['request']['topic'];
// Le domaine AUTHENTIFIÉ (normalisé) remplace la valeur brute de l'en-tête pour la suite.
$authenticatedDomain = $entryDecision['request']['shopDomain'];
$apiVersion = $entryDecision['request']['apiVersion'];
$webhookId = $entryDecision['request']['webhookId'];
// Valeurs d'en-tête NON assainies : aucune ne s'écrit dans un journal, seulement les versions ci-dessous.
$logTopic = doli2shopNeutralizeForLog($topic);
$logWebhookId = doli2shopNeutralizeForLog($webhookId);
dol_syslog("Doli2Shop Webhook: authenticated shop_domain=" . $authenticatedDomain, LOG_DEBUG);

// ========================================
// Setup user context for webhook processing
// ========================================
// 2.6.3 (webhooks-hmac-avant-utilisateur-taille-debit) : bloc DÉPLACÉ TEL QUEL APRÈS l'authentification
// et la limitation de débit. Aucune lecture de la table `user`, aucun getRights(), aucun
// WebhookManager (donc aucun ShopifyApi) pour une requête non authentifiée ou refusée en 413/429.
// Avec NOLOGIN, $user est vide (ID=0, pas de droits).
// Les handlers webhook ont besoin d'un utilisateur avec droits (création commandes, produits, etc.)
// On charge l'utilisateur de traitement des webhooks configuré, ou à défaut l'ID 1 (si valide).
// Lu APRES la résolution d'entité ci-dessus : DOLI2SHOP_WEBHOOK_USER_ID est une constante par
// entité (llx_const), donc lue depuis la MAUVAISE entité si elle était consultée plus tôt.
$configuredWebhookUserId = getDolGlobalInt('DOLI2SHOP_WEBHOOK_USER_ID', 0);
// Story 68-2 : une valeur <= 0 (ex. -1 enregistré par la ligne vide du sélecteur) signifie « aucun
// utilisateur choisi » : repli sur l'administrateur (ID=1), au lieu de provoquer un HTTP 500.
// Story 68-22 lot A (2.6.3) : le compte retenu est VALIDÉ (existant, actif, interne, entité
// courante ou 0). Le compte ne sert QU'AU TRAITEMENT IMMÉDIAT (phase 4) : un compte invalide ne
// bloque donc JAMAIS la réception (sinon Shopify recevrait des 503 puis supprimerait
// l'abonnement). Il saute seulement la phase 4 : aucun User::fetch ni getRights, LOG_ERR
// explicite, l'événement reste à traiter (status 0) pour la tâche planifiée, qui s'exécute sous le
// compte du cron Dolibarr (global $user chargé par cron_run_jobs.php) et ne passe pas par ici.
// Jamais de repli vers un compte plus privilégié (décision du 16/10/2026). Seule une erreur SQL de
// la validation reste un 503 (panne de base : receive() échouerait aussi). Il n'existe pas
// d'utilisateur « du CRON » configurable dans le cœur.
$webhookUserResolution = doli2shopResolveWebhookUser($db, $configuredWebhookUserId, (int) $conf->entity);
$webhookUserId = $webhookUserResolution['userId'];
$webhookUserSource = $webhookUserResolution['fallback'] ? "repli, aucun utilisateur configuré" : "DOLI2SHOP_WEBHOOK_USER_ID";
$webhookUserUsable = (bool) $webhookUserResolution['ok'];
if (!$webhookUserUsable && $webhookUserResolution['reason'] === 'db_error') {
    http_response_code(503);
    header('Retry-After: 60');
    echo json_encode(['error' => 'Service Unavailable']);
    dol_syslog("Doli2Shop Webhook: cause=webhook_user_validation_sql_error (ID=" . $webhookUserId . ", " . $webhookUserSource . ") : webhook refusé (503)", LOG_ERR);
    exit;
}
if (!$webhookUserUsable) {
    // LOG_ERR complet au plus une fois par heure et par entité (DOLI2SHOP_TECH_USER_ERR_LAST) ;
    // les autres webhooks laissent une ligne DEBUG courte (aucune sortie avant http_response_code).
    if (doli2shopTechUserErrOncePerHour($db, (int) $conf->entity)) {
        dol_syslog("Doli2Shop Webhook: utilisateur de traitement ID=" . $webhookUserId . " (" . $webhookUserSource . ") inutilisable, cause="
            . $webhookUserResolution['reason'] . " : réception maintenue, traitement immédiat sauté, événements laissés à la tâche planifiée, aucun repli vers un autre compte."
            . " Action : choisir un compte actif, interne, de l'entité dans la configuration des webhooks (en multicompany, un compte de l'entité).", LOG_ERR);
    } else {
        dol_syslog("Doli2Shop Webhook: utilisateur de traitement ID=" . $webhookUserId . " inutilisable, cause=" . $webhookUserResolution['reason'] . " (LOG_ERR déjà émis dans l'heure)", LOG_DEBUG);
    }
} else {
    if ($webhookUserResolution['fallback']) {
        dol_syslog("Doli2Shop Webhook: aucun utilisateur configuré (DOLI2SHOP_WEBHOOK_USER_ID=" . $configuredWebhookUserId . "), repli sur l'utilisateur ID=" . $webhookUserId, LOG_WARNING);
    }

    // Charger l'utilisateur avec ses droits
    require_once DOL_DOCUMENT_ROOT . '/user/class/user.class.php';
    $user = new User($db);
    $fetchResult = $user->fetch($webhookUserId);
    if ($fetchResult <= 0) {
        // Compte validé en SQL mais non chargeable par le cœur : même traitement qu'un compte invalide.
        $webhookUserUsable = false;
        $webhookUserFetchMessage = "Doli2Shop Webhook: utilisateur de traitement ID=" . $webhookUserId . " (" . $webhookUserSource . ") non chargeable par le cœur (fetch=" . (int) $fetchResult
            . ") : réception maintenue, traitement immédiat sauté, événements laissés à la tâche planifiée. Action : choisir un compte actif, interne, de l'entité.";
        dol_syslog($webhookUserFetchMessage, doli2shopTechUserErrOncePerHour($db, (int) $conf->entity) ? LOG_ERR : LOG_DEBUG);
    } else {
        $user->getRights();
        dol_syslog("Doli2Shop Webhook: Using user ID=" . $user->id . " (" . $user->login . ") admin=" . ($user->admin ? "yes" : "no"), LOG_DEBUG);
    }
}

// ========================================
// Phase 1 : Stockage du webhook (< 500ms)
// ========================================
try {
    $webhookManager = new WebhookManager($db);

    // receive() fait stockage SEUL (HMAC + dedup + INSERT)
    // Retour : >0 = eventId, 0 = doublon, <0 = erreur
    $eventId = $webhookManager->receive(
        $payload,
        $hmacHeader,
        $topic,
        $authenticatedDomain,
        $apiVersion,
        $webhookId
    );

    // ========================================
    // Phase 2 : Réponse HTTP immédiate
    // ========================================
    if ($eventId > 0 && $webhookManager->lastReceiveOversize) {
        // 2.6.3 (webhooks-413-trop-gros-reprise, décision D1) : requête plus grosse que le max_allowed_packet du serveur
        // de base, MAIS ligne minimale (sans corps) stockée : l'événement est tenu, la tâche planifiée le relit chez
        // Shopify. 200 (et non 413) : Shopify ne rejoue pas un événement déjà conservé, et ne supprime pas l'abonnement.
        // Aucun fragment du corps dans la réponse ni dans le journal ; pas de traitement en ligne (voir Phase 4).
        http_response_code(200);
        echo json_encode(['status' => 'accepted_oversize']);
        dol_syslog("Doli2Shop Webhook: Oversize event " . $eventId . " kept as a minimal row for topic=" . $logTopic . ", re-read by the scheduled task", LOG_INFO);
    } elseif ($eventId > 0) {
        http_response_code(200);
        echo json_encode(['status' => 'accepted']);
        dol_syslog("Doli2Shop Webhook: Stored event " . $eventId . " for topic=" . $logTopic, LOG_INFO);
    } elseif ($eventId == 0) {
        // Doublon détecté (pré-check ou ON DUPLICATE KEY)
        http_response_code(200);
        echo json_encode(['status' => 'duplicate']);
        dol_syslog("Doli2Shop Webhook: Duplicate webhook for topic=" . $logTopic . " webhook_id=" . $logWebhookId, LOG_INFO);
    } elseif (in_array('Invalid HMAC signature', $webhookManager->errors)) {
        // Signature invalide — ne pas accepter
        http_response_code(401);
        echo json_encode(['error' => 'Invalid HMAC signature']);
        dol_syslog("Doli2Shop Webhook: HMAC validation failed for topic=" . $logTopic . " from " . $authenticatedDomain, LOG_ERR);
    } elseif (in_array(WebhookManager::ERROR_PACKET_TOO_LARGE, $webhookManager->errors, true)) {
        // 2.6.3 (webhooks-plafond-aligne-max-allowed-packet) : requête plus grosse que le
        // max_allowed_packet du serveur de base, sur un sujet HORS de la liste fermée `orders/*` / `products/*`
        // (ceux-là sont conservés en ligne minimale, voir la branche `accepted_oversize` plus haut :
        // webhooks-413-trop-gros-reprise). Postérieur à l'authentification (rien ne fuit) ;
        // 413 et non 500 : Shopify rejouerait le même corps à l'identique. http_response_code()
        // part avant toute sortie.
        http_response_code(413);
        echo json_encode(['error' => 'Payload Too Large']);
        dol_syslog("Doli2Shop Webhook: cause=packet_too_large_for_database for topic=" . $logTopic, LOG_INFO);
    } elseif (in_array(WebhookManager::ERROR_OVERSIZE_STORE_FAILED, $webhookManager->errors, true)) {
        // 2.6.3 (webhooks-413-trop-gros-reprise) : l'INSERT de la ligne minimale a échoué (base indisponible) : le corps
        // n'est plus le problème, Shopify doit retenter (503 + Retry-After), jamais 413 ni 200.
        http_response_code(503);
        header('Retry-After: 60');
        echo json_encode(['error' => 'Service Unavailable']);
        dol_syslog("Doli2Shop Webhook: cause=oversize_minimal_row_not_stored for topic=" . $logTopic . " : webhook refusé (503), Shopify retentera", LOG_ERR);
    } elseif (in_array('Store lookup failed', $webhookManager->errors)) {
        // Panne SQL pendant la résolution de boutique (défense en profondeur de receive()) :
        // 503 retentable, jamais 401.
        http_response_code(503);
        header('Retry-After: 60');
        echo json_encode(['error' => 'Service Unavailable']);
        dol_syslog("Doli2Shop Webhook: cause=store_lookup_failed for topic=" . $logTopic, LOG_ERR);
    } else {
        // Erreur de stockage — l'event n'a PAS été stocké, Shopify doit retenter
        // NE PAS retourner 200 : l'event serait perdu (pas en base, CRON ne peut pas retraiter)
        http_response_code(500);
        echo json_encode(['error' => 'Storage error']);
        dol_syslog("Doli2Shop Webhook: Storage error for topic=" . $logTopic . ": " . doli2shopNeutralizeForLog(implode(', ', $webhookManager->errors), 500), LOG_ERR);
    }

    // ========================================
    // Phase 3 : Flush — envoyer la réponse au client
    // ========================================
    if (function_exists('fastcgi_finish_request')) {
        // PHP-FPM : méthode optimale, libère le process FPM
        fastcgi_finish_request();
        dol_syslog("Doli2Shop Webhook: Response flushed via fastcgi_finish_request", LOG_DEBUG);
    } else {
        // Apache mod_php ou autre : flush manuel avec headers de fermeture connexion
        // Note : le pattern async peut ne pas fonctionner sur certains hébergeurs Apache
        header("Connection: close");
        header("Content-Length: " . ob_get_length());
        if (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
        dol_syslog("Doli2Shop Webhook: Response flushed via ob_end_flush (mod_php fallback)", LOG_DEBUG);
    }

    // ========================================
    // Phase 3bis : rétablissement (après flush, avant le traitement inline)
    // ========================================
    // 2.6.3 (webhooks-rejets-hmac-visibles) : un webhook ACCEPTÉ (stocké ou doublon, donc HTTP 200) renseigne
    // « dernier accepté » seulement si un compteur de rejets non nul existe (aucune écriture sur une instance
    // saine), au plus une fois par minute. Isolé : un échec n'a aucun effet sur la réponse déjà envoyée.
    if ($eventId >= 0) {
        try {
            // Entité VÉRIFIÉE (résolution de boutique, sinon 1), jamais `$conf->entity` forgeable par l'appelant.
            doli2shopRecordWebhookAccepted($db, null, isset($entryDecision['request']['countEntity']) ? (int) $entryDecision['request']['countEntity'] : 0);
        } catch (\Throwable $e) {
            dol_syslog("Doli2Shop Webhook: accepted counter failed (" . get_class($e) . ")", LOG_ERR);
        }
    }

    // ========================================
    // Phase 4 : Traitement inline (après flush)
    // ========================================
    // Le client a déjà reçu la réponse HTTP.
    // Si SHOPIFY_WEBHOOK_IMMEDIATE_PROCESS est actif : traitement inline maintenant.
    // Sinon : l'event reste en status=0 (pending) et sera traité par le CRON.
    // Dans les deux cas, le CRON sert de filet de sécurité pour les events non traités.
    // Une ligne minimale « trop gros » n'est JAMAIS traitée ici (relecture réseau) : tâche planifiée seulement.
    if ($eventId > 0 && !$webhookManager->lastReceiveOversize && $webhookUserUsable && getDolGlobalString('SHOPIFY_WEBHOOK_IMMEDIATE_PROCESS')) {
        // Protéger le script contre l'interruption et limiter le temps d'exécution
        // Seulement si un event doit être traité en inline
        ignore_user_abort(true);
        set_time_limit(30);
        // 2.6.3 : traitement en ligne = contexte TECHNIQUE (l'utilisateur chargé ci-dessus est l'utilisateur de traitement du module) ; refermé
        // dans le finally de ce seul bloc, pas pour toute la requête. La pose d'un droit avancé n'a lieu que si ce compte EST l'utilisateur
        // technique configuré explicitement (DOLI2SHOP_WEBHOOK_USER_ID), jamais pour le repli sur l'ID 1.
        $technicalContextToken = doli2shopEnterTechnicalContext('webhook');
        try {
            // Epic 47-4 : passer $authenticatedDomain pour le routage par boutique (lu ci-dessus)
            $result = $webhookManager->processEvent($eventId, $topic, $payload, $authenticatedDomain);
            if ($result > 0) {
                dol_syslog("Doli2Shop Webhook: Processed inline event " . $eventId . " for topic=" . $logTopic, LOG_INFO);
            } elseif ($result == 0) {
                // 0 = non traité volontairement (licence, etc.) : jamais rejoué.
                dol_syslog("Doli2Shop Webhook: Inline processing skipped event " . $eventId . " (not processed, no retry)", LOG_WARNING);
            } else {
                // 68-14a : le message dit ce que la reprise bornée a réellement décidé (status 0 = reprise
                // planifiée par le CRON après un délai ; sinon dead-letter, rejeu manuel).
                $retryDecision = $webhookManager->lastRetryDecision;
                if (is_array($retryDecision) && $retryDecision['status'] === 0 && $retryDecision['reason'] === 'reconnect_required') {
                    dol_syslog("Doli2Shop Webhook: Inline processing could not run for event " . $eventId . " (Shopify token requires reconnection), event left pending, no try consumed", LOG_WARNING);
                } elseif (is_array($retryDecision) && $retryDecision['status'] === 0 && $retryDecision['reason'] === 'technical_user') {
                    dol_syslog("Doli2Shop Webhook: Inline processing could not run for event " . $eventId . " (processing user unusable), event left pending for the scheduled task, no try consumed", LOG_WARNING);
                } elseif (is_array($retryDecision) && $retryDecision['status'] === 0) {
                    dol_syslog("Doli2Shop Webhook: Inline processing failed for event " . $eventId . ", automatic retry by the scheduled task in at least " . (int) $retryDecision['delayMinutes'] . " min", LOG_WARNING);
                } else {
                    dol_syslog("Doli2Shop Webhook: Inline processing failed for event " . $eventId . ", no automatic retry (dead-letter"
                        . (is_array($retryDecision) ? ", reason=" . $retryDecision['reason'] : "") . "), manual replay required", LOG_WARNING);
                }
            }
        } catch (\Throwable $e) {
            dol_syslog("Doli2Shop Webhook: Inline processing exception for event " . $eventId . ": " . doli2shopNeutralizeForLog($e->getMessage(), 500), LOG_ERR);
            // Event reste en status=3 (processus non terminé) : la tâche planifiée le récupère (tentative consommée, bornée par DOLI2SHOP_WEBHOOK_MAX_TRIES)
        } finally {
            doli2shopLeaveTechnicalContext($technicalContextToken);
        }
    }
} catch (\Throwable $e) {
    // Si le flush a déjà été envoyé, http_response_code() et echo sont sans effet (connexion fermée)
    // On ne tente l'écriture HTTP que si headers pas encore envoyés
    if (!headers_sent()) {
        http_response_code(500);
        echo json_encode(['error' => 'Internal server error']);
    }
    dol_syslog("Doli2Shop Webhook: " . get_class($e) . ": " . doli2shopNeutralizeForLog($e->getMessage(), 500), LOG_ERR);
}

// Fermer proprement
if (isset($db)) {
    $db->close();
}
