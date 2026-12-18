<?php
/**
 * @file        class/webhookentrygate.class.php
 * @brief       Décisions du point d'entrée public des webhooks Shopify (405 / 413 / 400 / 401 / 429 / 503 / continuer)
 *
 * Story webhooks-hmac-avant-utilisateur-taille-debit (2.6.3, MEDIUM-6 / MEDIUM-7 / LOW-10 de
 * l'audit du 16/10/2026, périmètre A). Le point d'entrée webhooks/index.php exécutait des
 * opérations coûteuses (chargement d'utilisateur et de ses droits, instanciation de
 * WebhookManager donc de ShopifyApi avec rafraîchissement de jeton éventuel) AVANT d'avoir
 * authentifié la requête, lisait un corps sans plafond et ne limitait pas le débit.
 *
 * Cette classe porte TOUTES les décisions d'avant traitement, sans effet de bord : elle ne lit ni
 * `$_SERVER`, ni `php://input`, n'appelle ni `exit`, ni `http_response_code()`, ni `header()`, ni
 * `echo`. Elle reçoit un tableau de type `$_SERVER`, un flux injectable, l'authentificateur et le
 * compteur de débit (injectables) et RENVOIE une décision :
 *
 *   array(
 *     'http'     => int|null,     code HTTP à poser (null = continuer sans réponse),
 *     'body'     => string|null,  corps de la réponse,
 *     'headers'  => string[],     en-têtes à poser (ex. 'Retry-After: 60'),
 *     'log'      => string,       ligne de journal (déjà assainie, '' = aucune),
 *     'level'    => int,          niveau syslog de la ligne,
 *     'continue' => bool,         true = la requête passe à l'étape suivante,
 *     'cause'    => string,       cause machine du refus ('' si continue),
 *     'countEntity' => int,       entité VÉRIFIÉE pour le compteur de rejets (0 = aucune ; jamais `$conf->entity`,
 *                                 que l'appelant peut forger par `?loginfunction=1&entity=N`),
 *   )
 *
 * index.php n'applique que la décision : http_response_code(), en-têtes, echo, exit.
 *
 * Ordre garanti par evaluate() : méthode POST (405) -> plafond annoncé (413, AVANT toute lecture
 * du corps) -> lecture bornée à plafond + 1 octet (413) -> corps vide (400) -> en-têtes requis
 * (401 / 400) -> résolution d'entité (inchangée, Multicompany) -> authentification HMAC puis
 * domaine (WebhookAuthenticator : 401 uniforme / 503) -> limitation de débit (429, si activée).
 * Aucun utilisateur, aucun WebhookManager, aucun ShopifyApi n'est créé par cette classe : le
 * point d'entrée ne les crée qu'APRÈS une décision `continue`.
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    webhooks
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.14
 * @since       2.6.3
 * @link        https://doli2shop.ptitetete.org
 */

if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}

require_once dirname(__FILE__) . '/webhookauthenticator.class.php';
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';

class WebhookEntryGate
{
    /** @var object Authentificateur (méthode authenticate($db, $entity, $payload, $hmac, $shopDomain)) */
    private $authenticator;

    /** @var callable Compteur de débit : function ($db, $entity, $normalizedDomain, $limit): bool */
    private $rateLimitCounter;

    /** @var callable Détecteur de doublon : function ($db, $entity, $webhookId): bool */
    private $duplicateChecker;

    /**
     * @param object|null   $authenticator    Double d'authentificateur (défaut : WebhookAuthenticator)
     * @param callable|null $rateLimitCounter Compteur de débit (défaut : doli2shopWebhookRateLimitExceeded)
     * @param callable|null $duplicateChecker Détecteur de doublon (défaut : doli2shopWebhookAlreadyStored)
     */
    public function __construct($authenticator = null, $rateLimitCounter = null, $duplicateChecker = null)
    {
        $this->duplicateChecker = $duplicateChecker !== null ? $duplicateChecker : 'doli2shopWebhookAlreadyStored';
        $this->authenticator = $authenticator !== null ? $authenticator : new WebhookAuthenticator();
        $this->rateLimitCounter = $rateLimitCounter !== null ? $rateLimitCounter : 'doli2shopWebhookRateLimitExceeded';
    }

    /**
     * Fabrique une décision complète.
     *
     * @param  int|null    $http     Code HTTP (null = aucune réponse)
     * @param  string|null $body     Corps
     * @param  string[]    $headers  En-têtes
     * @param  string      $log      Ligne de journal (assainie)
     * @param  int         $level    Niveau syslog
     * @param  bool        $continue Continuer ?
     * @param  string      $cause    Cause machine
     * @return array
     */
    private function decision($http, $body, array $headers, $log, $level, $continue, $cause = '')
    {
        return array(
            'http' => $http,
            'body' => $body,
            'headers' => $headers,
            'log' => (string) $log,
            'level' => (int) $level,
            'continue' => (bool) $continue,
            'cause' => (string) $cause,
            'countEntity' => 0,
        );
    }

    /**
     * Décision « continuer, rien à dire ».
     *
     * @return array
     */
    private function proceed()
    {
        return $this->decision(null, null, array(), '', LOG_DEBUG, true);
    }

    /**
     * Valeur d'en-tête HTTP brute d'un tableau de type $_SERVER ('' si absente ou non scalaire).
     *
     * @param  array  $server Tableau de type $_SERVER
     * @param  string $key    Clé (ex. HTTP_X_SHOPIFY_TOPIC)
     * @return string
     */
    private function serverValue(array $server, $key)
    {
        return isset($server[$key]) && is_scalar($server[$key]) ? (string) $server[$key] : '';
    }

    /**
     * En-têtes Shopify bruts (NON assainis : ils servent à la logique, jamais à un journal).
     *
     * @param  array $server Tableau de type $_SERVER
     * @return array{hmac:string, topic:string, shopDomain:string, apiVersion:string, webhookId:string}
     */
    public function extractHeaders(array $server)
    {
        return array(
            'hmac' => $this->serverValue($server, 'HTTP_X_SHOPIFY_HMAC_SHA256'),
            'topic' => $this->serverValue($server, 'HTTP_X_SHOPIFY_TOPIC'),
            'shopDomain' => $this->serverValue($server, 'HTTP_X_SHOPIFY_SHOP_DOMAIN'),
            'apiVersion' => $this->serverValue($server, 'HTTP_X_SHOPIFY_API_VERSION'),
            'webhookId' => $this->serverValue($server, 'HTTP_X_SHOPIFY_WEBHOOK_ID'),
        );
    }

    /**
     * Ligne de journal « Received » : construite UNIQUEMENT à partir de valeurs assainies
     * (doli2shopNeutralizeForLog), jamais d'en-tête brut.
     *
     * @param  array $server Tableau de type $_SERVER
     * @return string
     */
    public function describeRequest(array $server)
    {
        $headers = $this->extractHeaders($server);
        return 'Doli2Shop Webhook: Received - topic=' . doli2shopNeutralizeForLog($headers['topic'])
            . ' shop=' . doli2shopNeutralizeForLog($headers['shopDomain'])
            . ' api_version=' . doli2shopNeutralizeForLog($headers['apiVersion'])
            . ' webhook_id=' . doli2shopNeutralizeForLog($headers['webhookId']);
    }

    /**
     * Seule la méthode POST est acceptée (405 sinon). La méthode journalisée est assainie.
     *
     * @param  array $server Tableau de type $_SERVER
     * @return array Décision
     */
    public function checkMethod(array $server)
    {
        $method = isset($server['REQUEST_METHOD']) && is_scalar($server['REQUEST_METHOD']) ? (string) $server['REQUEST_METHOD'] : '';
        if ($method === 'POST') {
            return $this->proceed();
        }
        return $this->decision(
            405,
            '{"error":"Method Not Allowed"}',
            array(),
            'Doli2Shop Webhook: Rejected non-POST request: ' . doli2shopNeutralizeForLog($method),
            LOG_WARNING,
            false,
            'method_not_allowed'
        );
    }

    /**
     * 413 construit pour un dépassement de plafond.
     *
     * @param  string $detail Détail journalisé (déjà sûr : entiers uniquement)
     * @return array
     */
    private function tooLarge($detail)
    {
        return $this->decision(
            413,
            '{"error":"Payload Too Large"}',
            array('Connection: close'),
            'Doli2Shop Webhook: Rejected oversized payload (' . $detail . ')',
            LOG_WARNING,
            false,
            'payload_too_large'
        );
    }

    /**
     * Plafond de taille sur la longueur ANNONCÉE (Content-Length) : refus AVANT toute lecture du corps.
     *
     * @param  array $server Tableau de type $_SERVER
     * @param  int   $cap    Plafond en octets (0 = désactivé)
     * @return array Décision
     */
    public function checkDeclaredLength(array $server, $cap)
    {
        $cap = (int) $cap;
        $declared = $this->serverValue($server, 'CONTENT_LENGTH');
        if ($cap <= 0 || $declared === '' || !ctype_digit($declared)) {
            return $this->proceed();
        }
        // Comparaison sûre au-delà de PHP_INT_MAX : un entier saturé reste supérieur au plafond.
        if ((int) $declared > $cap) {
            return $this->tooLarge('declared ' . (strlen($declared) > 18 ? '>18 digits' : (int) $declared) . ' bytes, cap ' . $cap);
        }
        return $this->proceed();
    }

    /**
     * Lit le corps en ne dépassant JAMAIS plafond + 1 octet. Plus que le plafond = 413 (le
     * dépassement est détecté sans lire le reste du flux). Plafond 0 = lecture complète (comportement d'avant).
     *
     * @param  resource|null|false $stream Flux (php://input en production)
     * @param  int                 $cap    Plafond en octets (0 = désactivé)
     * @return array Décision, plus la clé 'payload' (string, '' si flux inutilisable ; null si 413)
     */
    public function readBoundedBody($stream, $cap)
    {
        $cap = (int) $cap;
        $payload = '';
        if (is_resource($stream)) {
            if ($cap > 0) {
                // Lecture par fragments, jamais `stream_get_contents($stream, $cap + 1)` : sous PHP < 8.2 (8.1 constaté) la
                // fonction PRÉALLOUE `$cap + 1` octets d'emblée, soit 1 Gio par requête pour un plafond réglé à 1 Gio, même
                // quand le corps réel pèse quelques octets.
                $limit = $cap + 1;
                while ($limit > 0 && !feof($stream)) {
                    $chunk = fread($stream, min(65536, $limit));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $payload .= $chunk;
                    $limit -= strlen($chunk);
                }
            } else {
                $read = stream_get_contents($stream);
                $payload = $read === false ? '' : (string) $read;
            }
        }
        if ($cap > 0 && strlen($payload) > $cap) {
            $decision = $this->tooLarge('stream longer than cap ' . $cap . ' bytes, reading stopped at cap + 1');
            $decision['payload'] = null;
            return $decision;
        }
        $decision = $this->proceed();
        $decision['payload'] = $payload;
        return $decision;
    }

    /**
     * Corps vide (400) puis en-têtes requis : HMAC (401), topic (400), domaine (400). Inchangé.
     *
     * @param  array  $server Tableau de type $_SERVER
     * @param  string $body   Corps lu
     * @return array Décision
     */
    public function checkBodyAndHeaders(array $server, $body)
    {
        $headers = $this->extractHeaders($server);
        // `=== ''` et non empty() : le corps « 0 » est un corps non vide (empty('0') est true en PHP).
        if ((string) $body === '') {
            $declared = $this->serverValue($server, 'CONTENT_LENGTH');
            $log = 'Doli2Shop Webhook: Rejected empty payload';
            if ($declared !== '' && ctype_digit($declared) && (int) $declared > 0) {
                // Corps vide alors que Shopify en annonce un : typiquement post_max_size inférieur à la taille envoyée.
                $log .= ' (corps vide malgré Content-Length ' . (strlen($declared) > 18 ? '>18 digits' : (int) $declared) . ' : vérifier post_max_size)';
            }
            return $this->decision(400, '{"error":"Empty payload"}', array(), $log, LOG_WARNING, false, 'empty_payload');
        }
        if ($headers['hmac'] === '') {
            return $this->decision(401, '{"error":"Missing HMAC header"}', array(), 'Doli2Shop Webhook: Missing X-Shopify-Hmac-Sha256 header', LOG_WARNING, false, 'missing_hmac');
        }
        if ($headers['topic'] === '') {
            return $this->decision(400, '{"error":"Missing topic header"}', array(), 'Doli2Shop Webhook: Missing X-Shopify-Topic header', LOG_WARNING, false, 'missing_topic');
        }
        if ($headers['shopDomain'] === '') {
            return $this->decision(400, '{"error":"Missing shop domain header"}', array(), 'Doli2Shop Webhook: Missing X-Shopify-Shop-Domain header', LOG_WARNING, false, 'missing_shop_domain');
        }
        return $this->proceed();
    }

    /**
     * Traduit le résultat de doli2shopResolveEntityForShopDomain() en décision. `resolved` et
     * `disabled` continuent (le rechargement de l'entité reste l'affaire de l'appelant) ; `ambiguous`,
     * `invalid_format` et `unknown` sont un 401 INDISCERNABLE d'un HMAC invalide ; `error` (panne SQL)
     * est un 503 retentable, jamais un 401.
     *
     * @param  array  $resolution Résultat du résolveur d'entité
     * @param  string $shopDomain En-tête brut (jamais journalisé tel quel)
     * @return array Décision
     */
    public function checkEntityResolution(array $resolution, $shopDomain)
    {
        $status = isset($resolution['status']) ? (string) $resolution['status'] : 'disabled';
        $uniform401 = '{"error":"Invalid HMAC signature"}';
        switch ($status) {
            case 'ambiguous':
                $entities = isset($resolution['entities']) && is_array($resolution['entities']) ? $resolution['entities'] : array();
                $normalized = doli2shopNormalizeShopDomain($shopDomain);
                return $this->decision(
                    401,
                    $uniform401,
                    array(),
                    'Doli2Shop Webhook: Ambiguous shop_domain=' . ($normalized === false ? 'invalid_format' : $normalized)
                        . ' found on entities=[' . implode(',', array_map('intval', $entities)) . ']'
                        . ' (source=' . doli2shopNeutralizeForLog(isset($resolution['source']) ? $resolution['source'] : '') . ') — webhook refused, entity resolution aborted',
                    LOG_ERR,
                    false,
                    'domain_ambiguous'
                );
            case 'invalid_format':
            case 'unknown':
                $normalized = doli2shopNormalizeShopDomain($shopDomain);
                return $this->decision(
                    401,
                    $uniform401,
                    array(),
                    'Doli2Shop Webhook: cause=domain_unknown (Multicompany, domain not configured) : ' . ($normalized === false ? 'invalid_format' : $normalized),
                    LOG_WARNING,
                    false,
                    'domain_unknown'
                );
            case 'error':
                return $this->decision(
                    503,
                    '{"error":"Service Unavailable"}',
                    array('Retry-After: 60'),
                    'Doli2Shop Webhook: cause=store_lookup_failed (échec SQL du résolveur d\'entité), 503 retentable',
                    LOG_ERR,
                    false,
                    'store_lookup_failed'
                );
            default:
                return $this->proceed();
        }
    }

    /**
     * Authentification : HMAC puis domaine de boutique configuré (délégation à WebhookAuthenticator).
     * 503 retentable sur panne SQL, 401 uniforme sinon. Aucune instanciation de WebhookManager,
     * ShopifyWebhooks (instance) ni ShopifyApi.
     *
     * @param  DoliDB $db         Connexion
     * @param  int    $entity     Entité effective
     * @param  string $payload    Corps brut
     * @param  string $hmacHeader En-tête HMAC
     * @param  string $shopDomain En-tête domaine (brut)
     * @return array Décision, plus la clé 'domain' (domaine normalisé authentifié) quand continue
     */
    public function authenticate($db, $entity, $payload, $hmacHeader, $shopDomain)
    {
        $result = $this->authenticator->authenticate($db, (int) $entity, $payload, $hmacHeader, $shopDomain);
        $http = isset($result['http']) ? (int) $result['http'] : 401;
        $cause = isset($result['code']) ? (string) $result['code'] : 'hmac_invalid';
        if ($http === 200) {
            $decision = $this->proceed();
            $decision['domain'] = isset($result['domain']) ? (string) $result['domain'] : '';
            return $decision;
        }
        if ($http === 503) {
            return $this->decision(503, '{"error":"Service Unavailable"}', array('Retry-After: 60'), '', LOG_ERR, false, $cause);
        }
        return $this->decision(401, '{"error":"Invalid HMAC signature"}', array(), '', LOG_ERR, false, $cause);
    }

    /**
     * Limitation de débit par domaine AUTHENTIFIÉ (donc normalisé). Désactivée (seuil <= 0) : ni le compteur
     * ni le détecteur de doublon ne sont JAMAIS appelés. Les sujets critiques (orders/*, refunds/*, customers/*,
     * app_subscriptions/*, inventory_levels/*, app/uninstalled, shop/redact) sont EXEMPTÉS : jamais refusés,
     * jamais comptés. Un doublon (même X-Shopify-Webhook-Id déjà stocké) n'est jamais refusé : receive() répondra « duplicate ».
     * Un compteur qui échoue ou lève une exception laisse passer (notre panne ne refuse jamais un webhook
     * légitime). 429 : rien n'est stocké (le refus précède receive()). Le seuil est souple (comptage puis
     * INSERT non atomiques).
     *
     * ⚠️ Les en-têtes X-Shopify-Shop-Domain et X-Shopify-Topic ne sont PAS signés (seul le corps l'est) : le
     * domaine ici est celui d'une requête déjà authentifiée par HMAC, mais le sujet reste choisi par l'émetteur,
     * et l'EXEMPTION repose donc sur un en-tête non signé. Le limiteur est un confort d'exploitation contre un
     * emballement, PAS une défense contre qui détient le secret. La normalisation du sujet (minuscules, espaces
     * de bord retirés) est partagée avec le comptage SQL : doli2shopWebhookNormalizeTopic().
     *
     * @param  DoliDB $db               Connexion
     * @param  int    $entity           Entité effective
     * @param  string $normalizedDomain Domaine authentifié, normalisé
     * @param  int    $limit            Seuil d'événements stockés par minute (<= 0 : désactivé)
     * @param  string $topic            Sujet (X-Shopify-Topic, brut : jamais journalisé tel quel)
     * @param  string $webhookId        Identifiant du webhook (X-Shopify-Webhook-Id, brut)
     * @return array Décision
     */
    public function checkRateLimit($db, $entity, $normalizedDomain, $limit, $topic = '', $webhookId = '')
    {
        $limit = (int) $limit;
        if ($limit <= 0 || doli2shopWebhookTopicIsRateLimitExempt($topic)) {
            return $this->proceed();
        }
        try {
            if ((string) $webhookId !== '' && call_user_func($this->duplicateChecker, $db, (int) $entity, (string) $webhookId)) {
                return $this->proceed();
            }
            $exceeded = (bool) call_user_func($this->rateLimitCounter, $db, (int) $entity, (string) $normalizedDomain, $limit);
        } catch (\Throwable $e) {
            $decision = $this->proceed();
            $decision['log'] = 'Doli2Shop Webhook: rate limit counter failed (' . get_class($e) . '), webhook accepted';
            $decision['level'] = LOG_WARNING;
            return $decision;
        }
        if (!$exceeded) {
            return $this->proceed();
        }
        return $this->decision(
            429,
            '{"error":"Too Many Requests"}',
            array('Retry-After: 60'),
            'Doli2Shop Webhook: rate limit exceeded for shop_domain=' . doli2shopNeutralizeForLog($normalizedDomain)
                . ' (limit ' . $limit . '/min), event not stored',
            LOG_INFO,
            false,
            'rate_limited'
        );
    }

    /**
     * Pipeline complet d'avant traitement, dans l'ordre. S'arrête à la première décision qui ne
     * continue pas. Quand tout passe : décision `continue` + clé 'request' (payload, en-têtes bruts,
     * domaine NORMALISÉ authentifié, entité effective).
     *
     * @param  array          $server          Tableau de type $_SERVER
     * @param  resource|false $stream          Flux du corps (php://input)
     * @param  DoliDB         $db              Connexion
     * @param  int            $cap             Plafond de taille (0 = désactivé)
     * @param  callable       $resolveEntity   function (string $shopDomain): array — résolveur d'entité (lecture seule)
     * @param  callable       $applyEntity     function (array $resolution): void — recharge l'entité quand status = resolved
     * @param  callable       $currentEntity   function (): int — entité effective après résolution
     * @param  callable       $rateLimitSetting function (): int — seuil par minute, lu APRÈS la résolution d'entité
     * @return array Décision
     */
    public function evaluate(array $server, $stream, $db, $cap, $resolveEntity, $applyEntity, $currentEntity, $rateLimitSetting)
    {
        $decision = $this->checkMethod($server);
        if (!$decision['continue']) {
            return $decision;
        }
        $decision = $this->checkDeclaredLength($server, $cap);
        if (!$decision['continue']) {
            return $decision;
        }
        $read = $this->readBoundedBody($stream, $cap);
        if (!$read['continue']) {
            return $read;
        }
        $payload = (string) $read['payload'];
        $decision = $this->checkBodyAndHeaders($server, $payload);
        if (!$decision['continue']) {
            return $decision;
        }

        $headers = $this->extractHeaders($server);
        $resolution = call_user_func($resolveEntity, $headers['shopDomain']);
        $decision = $this->checkEntityResolution(is_array($resolution) ? $resolution : array('status' => 'error'), $headers['shopDomain']);
        if (!$decision['continue']) {
            // Refus avant toute entité vérifiée (domaine inconnu sous Multicompany) : entité fixe 1.
            $decision['countEntity'] = 1;
            return $decision;
        }
        // Entité VÉRIFIÉE destinée au compteur de rejets (revue 4 couches, HIGH) : l'entité d'une résolution de
        // boutique réussie, sinon l'entité fixe 1. JAMAIS `$conf->entity`, que le cœur laisse choisir à l'appelant
        // (`?loginfunction=1&entity=N`, master.inc.php) : une entité forgée y ferait écrire des constantes arbitraires.
        $countEntity = 1;
        if (is_array($resolution) && isset($resolution['status']) && $resolution['status'] === 'resolved') {
            call_user_func($applyEntity, $resolution);
            $countEntity = max(1, (int) $resolution['entity']);
        }
        $entity = (int) call_user_func($currentEntity);

        $authentication = $this->authenticate($db, $entity, $payload, $headers['hmac'], $headers['shopDomain']);
        if (!$authentication['continue']) {
            $authentication['countEntity'] = $countEntity;
            return $authentication;
        }
        $domain = $authentication['domain'];

        $decision = $this->checkRateLimit($db, $entity, $domain, (int) call_user_func($rateLimitSetting), $headers['topic'], $headers['webhookId']);
        if (!$decision['continue']) {
            return $decision;
        }

        $decision['request'] = array(
            'payload' => $payload,
            'hmac' => $headers['hmac'],
            'topic' => $headers['topic'],
            'shopDomain' => $domain,
            'apiVersion' => $headers['apiVersion'],
            'webhookId' => $headers['webhookId'],
            'entity' => $entity,
            'countEntity' => $countEntity,
        );
        return $decision;
    }
}
