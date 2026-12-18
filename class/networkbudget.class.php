<?php

/**
 * @file        class/networkbudget.class.php
 * @brief       Budget de durée réseau du module : constantes de délai, portées, décision de reprise avec attente
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @version     2.7.0
 * @since       2.7.0
 * @author      P'tite Tête <doli2shop@ptitetete.com>
 * @copyright   2024-2026 P'tite Tête <doli2shop@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @link        https://doli2shop.ptitetete.org
 *
 * Story shopify-delais-reseau-bornes. État PAR PROCESSUS (propriété statique, aucun accès base, aucune
 * constante de configuration), neutre vis-à-vis de `fk_store` et de l'entité. Ce fichier ne dépend d'aucune
 * autre classe du module : il se charge par `require_once` explicite.
 *
 * Toutes les durées sont des DURÉES (secondes), jamais des échéances absolues exposées à l'appelant.
 * L'horloge de portée est le temps réel : l'attente d'un verrou de base consomme donc la portée.
 */

/**
 * 2.7.0 (passe finale collnull) : échec d'un appel GraphQL vers Shopify (réseau, budget épuisé, redirection non suivie,
 * configuration ou client absents) levé par ShopifyApi::executeGraphQL(). Sert à CLASSER une exception par son TYPE : un appelant qui
 * attrape `\Exception` sait ainsi qu'une panne côté Shopify est en cause (et non une erreur locale : base, programmation) sans témoin
 * posé à la main autour de chaque appel. Sous-classe de `\Exception` : tout `catch (Exception)` existant continue de la rattraper.
 *
 * @since 2.7.0
 */
class ShopifyTransportException extends \Exception
{
}

/**
 * Levée quand le budget restant ne permet plus de lancer d'appel réseau. C'est un échec PASSAGER : le message
 * contient « GraphQL API error » pour être classé passager par ShopifyApi::isTransientFailureMessage().
 *
 * @since 2.7.0
 */
class NetworkBudgetExhaustedException extends ShopifyTransportException
{
    /**
     * Marqueur UNIQUE du message de l'exception : porté par ShopifyApi (qui la lève) et reconnu par le consommateur de webhooks quand
     * un handler l'a convertie en message d'erreur. Jamais un critère suffisant seul : il faut aussi l'état réel du budget
     * (WebhookManager::processEvent()).
     */
    const MESSAGE_MARKER = 'budget réseau épuisé';
}

/**
 * Class NetworkBudget
 *
 * @since 2.7.0
 */
class NetworkBudget
{
    /** Durée maximale de connexion (secondes). */
    const CONNECT_TIMEOUT_SECONDS = 5;

    /**
     * Plafond de durée d'un appel des clients HTTP AUTRES que `ShopifyApi::executeGraphQL()` (lectures de licence,
     * de version, d'image, du support) et base du calcul de portée du consommateur de webhooks.
     */
    const CALL_TOTAL_SECONDS = 20;

    /**
     * Plafond de durée d'un appel `ShopifyApi::executeGraphQL()` (tentatives, attentes et refresh compris), lectures
     * comme mutations : valeur d'avant la story, jamais abaissée sans mesure (décision D8).
     */
    const GRAPHQL_CALL_TOTAL_SECONDS = 30;

    /** Plafond d'un transfert d'image (envoi ou téléchargement, chaîne de sauts comprise). */
    const TRANSFER_TOTAL_SECONDS = 60;

    /** Durée minimale utile d'une tentative : en dessous, aucune E/S n'est lancée et aucune attente n'est faite. */
    const MIN_ATTEMPT_SECONDS = 2;

    /** Portée du déclencheur Dolibarr (commande, expédition, stock). */
    const TRIGGER_SCOPE_SECONDS = 10;

    /** Plafond du refresh et de l'échange de jeton. */
    const TOKEN_CALL_TOTAL_SECONDS = 15;

    /** Borne haute d'un délai lu de la configuration (support). */
    const CONFIGURED_TOTAL_CEILING_SECONDS = 20;

    /**
     * Durée d'une portée SANS échéance (décision D9) : ouverte avec `enterScope(UNBOUNDED_SCOPE_SECONDS, true)` par
     * les endpoints AJAX de lot et les tâches planifiées pour obtenir l'attente de reprise sans plafond de durée de
     * requête (ces traitements tournent avec `set_time_limit(0)`). Chaque appel reste plafonné par son propre plafond.
     */
    const UNBOUNDED_SCOPE_SECONDS = INF;

    /** @var array<int,array{deadline:float,backoff:?bool}> Portées actives, la plus interne en dernier. */
    private static $scopes = array();

    /** @var int Dernier jeton de portée distribué. */
    private static $lastToken = 0;

    /** @var callable|null Horloge injectée (secondes, flottant). */
    private static $clock = null;

    /** @var callable|null Attente injectée (secondes). */
    private static $sleeper = null;

    /** @var callable|null Sonde injectée du SAPI (rend une chaîne comme PHP_SAPI). */
    private static $sapiProbe = null;

    /**
     * Heure courante en secondes (horloge injectée, sinon monotone).
     *
     * @return float
     */
    private static function now()
    {
        if (self::$clock !== null) {
            return (float) call_user_func(self::$clock);
        }
        if (function_exists('hrtime')) {
            return hrtime(true) / 1e9;
        }
        return microtime(true);
    }

    /**
     * Ouvre une portée de durée dure.
     *
     * @param  float     $hardSeconds Durée de la portée à partir de maintenant
     * @param  bool|null $backoff     true/false : déclare si l'attente de reprise est permise ; null : hérite
     * @return int                    Jeton (> 0) à passer à leaveScope()
     */
    public static function enterScope($hardSeconds, $backoff = null)
    {
        self::$lastToken++;
        self::$scopes[self::$lastToken] = array(
            'deadline' => self::now() + (float) $hardSeconds,
            'backoff' => ($backoff === null ? null : (bool) $backoff),
        );
        return self::$lastToken;
    }

    /**
     * Ferme une portée. Idempotent : un jeton inconnu (ou 0) est sans effet, une sortie dans le désordre
     * n'affecte pas les autres portées.
     *
     * @param  int $token Jeton rendu par enterScope()
     * @return void
     */
    public static function leaveScope($token)
    {
        $token = (int) $token;
        if ($token > 0 && isset(self::$scopes[$token])) {
            unset(self::$scopes[$token]);
        }
    }

    /**
     * Secondes restantes : minimum des portées actives (plancher 0), null sans portée.
     *
     * @return float|null
     */
    public static function remaining()
    {
        if (empty(self::$scopes)) {
            return null;
        }
        $now = self::now();
        $minimum = null;
        foreach (self::$scopes as $scope) {
            $left = max(0.0, $scope['deadline'] - $now);
            if ($minimum === null || $left < $minimum) {
                $minimum = $left;
            }
        }
        return $minimum;
    }

    /**
     * Peut-on encore lancer un appel ? Vrai sans portée, ou si le restant est d'au moins $minSeconds.
     *
     * @param  float $minSeconds Durée minimale utile
     * @return bool
     */
    public static function canStartCall($minSeconds = self::MIN_ATTEMPT_SECONDS)
    {
        $left = self::remaining();
        return $left === null || $left >= (float) $minSeconds;
    }

    /**
     * Délais d'un appel : total = min(plafond, restant), connexion = min(5 s, total).
     *
     * @param  int|float $ceilingSeconds Plafond de l'appel (numérique et > 0, sinon InvalidArgumentException)
     * @throws \InvalidArgumentException Plafond non numérique ou <= 0
     * @return array{connect:float,total:float}|null null = ne lancer aucune E/S
     */
    public static function timeouts($ceilingSeconds)
    {
        self::assertCeiling($ceilingSeconds);
        $left = self::remaining();
        $total = ($left === null) ? (float) $ceilingSeconds : min((float) $ceilingSeconds, $left);
        if ($total < self::MIN_ATTEMPT_SECONDS) {
            return null;
        }
        return array('connect' => min((float) self::CONNECT_TIMEOUT_SECONDS, $total), 'total' => $total);
    }

    /**
     * Refuse un plafond qui n'est pas un nombre strictement positif (un tableau de variables passé par erreur comme
     * second argument d'`executeGraphQL()` valait 1.0 après conversion et faisait déclarer le budget épuisé).
     *
     * @param  mixed $ceilingSeconds Plafond reçu
     * @return void
     * @throws \InvalidArgumentException Plafond non numérique, non fini ou <= 0
     */
    public static function assertCeiling($ceilingSeconds)
    {
        if ((!is_int($ceilingSeconds) && !is_float($ceilingSeconds)) || is_nan((float) $ceilingSeconds) || is_infinite((float) $ceilingSeconds) || $ceilingSeconds <= 0) {
            throw new \InvalidArgumentException('NetworkBudget - plafond de durée invalide (nombre > 0 attendu, ' . (is_scalar($ceilingSeconds) ? var_export($ceilingSeconds, true) : gettype($ceilingSeconds)) . ' reçu)');
        }
    }

    /**
     * Arrondit une durée en secondes à la milliseconde supérieure (entier de millisecondes).
     *
     * @param  float $seconds Durée
     * @return int
     */
    private static function toMilliseconds($seconds)
    {
        return (int) ceil(round($seconds * 1000, 6));
    }

    /**
     * Options Guzzle de délai (secondes, arrondies à la milliseconde supérieure).
     *
     * @param  int|float $ceilingSeconds Plafond de l'appel
     * @return array{connect_timeout:float,timeout:float}|null null = ne lancer aucune E/S
     */
    public static function guzzleOptions($ceilingSeconds)
    {
        $timeouts = self::timeouts($ceilingSeconds);
        if ($timeouts === null) {
            return null;
        }
        return array(
            'connect_timeout' => self::toMilliseconds($timeouts['connect']) / 1000.0,
            'timeout' => self::toMilliseconds($timeouts['total']) / 1000.0,
        );
    }

    /**
     * Options cURL de délai (millisecondes entières).
     *
     * @param  int|float $ceilingSeconds Plafond de l'appel
     * @return array<int,int>|null null = ne lancer aucune E/S
     */
    public static function curlOptions($ceilingSeconds)
    {
        $timeouts = self::timeouts($ceilingSeconds);
        if ($timeouts === null) {
            return null;
        }
        return array(
            CURLOPT_CONNECTTIMEOUT_MS => self::toMilliseconds($timeouts['connect']),
            CURLOPT_TIMEOUT_MS => self::toMilliseconds($timeouts['total']),
        );
    }

    /**
     * Délai lu de la configuration, borné : <= 0 donne le défaut, sinon min(valeur, 20 s).
     *
     * @param  int $configured Valeur configurée
     * @param  int $default    Valeur par défaut
     * @return int
     */
    public static function clampConfigured($configured, $default)
    {
        $configured = (int) $configured;
        if ($configured <= 0) {
            return (int) $default;
        }
        return min($configured, self::CONFIGURED_TOTAL_CEILING_SECONDS);
    }

    /**
     * SAPI courant (sonde injectable : PHP_SAPI n'est pas simulable).
     *
     * @return string
     */
    private static function sapi()
    {
        if (self::$sapiProbe !== null) {
            return (string) call_user_func(self::$sapiProbe);
        }
        return PHP_SAPI;
    }

    /**
     * L'attente de reprise est-elle permise dans le contexte courant ? Ordre : réglage de la portée active
     * la plus interne qui en déclare un ; contexte technique du module (webhook, tâche) ; ligne de commande
     * ou NOLOGIN ; sinon NON (session d'écran, AJAX).
     *
     * @return bool
     */
    public static function backoffAllowed()
    {
        foreach (array_reverse(self::$scopes) as $scope) {
            if ($scope['backoff'] !== null) {
                return $scope['backoff'];
            }
        }
        if (function_exists('doli2shopIsTechnicalContext') && doli2shopIsTechnicalContext()) {
            return true;
        }
        if (self::sapi() === 'cli') {
            return true;
        }
        if (function_exists('doli2shopNoLoginDefined') && doli2shopNoLoginDefined()) {
            return true;
        }
        return false;
    }

    /**
     * Attente d'une reprise réseau : SEUL point du module qui dort pour cela. Rend false, sans attendre,
     * si le contexte ne l'autorise pas ou s'il resterait moins de MIN_ATTEMPT_SECONDS après l'attente.
     *
     * @param  float $seconds Durée d'attente demandée
     * @return bool           true si l'attente a eu lieu
     */
    public static function sleep($seconds)
    {
        $seconds = (float) $seconds;
        if (!self::backoffAllowed()) {
            return false;
        }
        $left = self::remaining();
        if ($left !== null && ($left - $seconds) < self::MIN_ATTEMPT_SECONDS) {
            return false;
        }
        if (self::$sleeper !== null) {
            call_user_func(self::$sleeper, $seconds);
        } elseif ($seconds > 0) {
            usleep((int) round($seconds * 1000000));
        }
        return true;
    }

    /**
     * Durée d'attente permise pour un verrou de base (secondes entières) : 0 si l'attente de reprise n'est pas permise
     * (requête d'utilisateur), sinon min($maxSeconds, restant - MIN_ATTEMPT_SECONDS), plancher 0.
     *
     * @param  int $maxSeconds Attente maximale souhaitée
     * @return int
     */
    public static function lockWaitSeconds($maxSeconds)
    {
        if (!self::backoffAllowed()) {
            return 0;
        }
        $left = self::remaining();
        if ($left === null) {
            return max(0, (int) $maxSeconds);
        }
        return max(0, (int) min((float) $maxSeconds, floor($left - self::MIN_ATTEMPT_SECONDS)));
    }

    /**
     * Injecte l'horloge (tests). null restaure l'horloge réelle.
     *
     * @param  callable|null $clock Horloge (secondes)
     * @return void
     */
    public static function setClock($clock)
    {
        self::$clock = $clock;
    }

    /**
     * Injecte l'attente (tests). null restaure l'attente réelle.
     *
     * @param  callable|null $sleeper Attente (secondes)
     * @return void
     */
    public static function setSleeper($sleeper)
    {
        self::$sleeper = $sleeper;
    }

    /**
     * Injecte la sonde du SAPI (tests). null restaure PHP_SAPI.
     *
     * @param  callable|null $probe Sonde
     * @return void
     */
    public static function setSapiProbe($probe)
    {
        self::$sapiProbe = $probe;
    }

    /**
     * Remet tout à zéro : portées, horloge, attente, sonde (tests).
     *
     * @return void
     */
    public static function reset()
    {
        self::$scopes = array();
        self::$lastToken = 0;
        self::$clock = null;
        self::$sleeper = null;
        self::$sapiProbe = null;
    }
}
