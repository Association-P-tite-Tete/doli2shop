<?php
/**
 * @file        class/webhookrejectioncounter.class.php
 * @brief       Compteurs agrégés des webhooks refusés (signature invalide, domaine non configuré)
 *
 * Story webhooks-rejets-hmac-visibles (68-14b, 2.6.3, périmètre « fond sans écran »). Un secret
 * HMAC erroné rend TOUS les webhooks muets sans un mot à l'écran. Cette classe tient deux familles
 * de compteurs PAR ENTITÉ, en constantes (`dolibarr_set_const`, aucun schéma, aucune migration) :
 *
 *   - `hmac_invalid`   : signature invalide (DOLI2SHOP_WEBHOOK_HMAC_REJECT_COUNT, _LAST_AT, _LAST_SHOP, _LAST_TOPIC) ;
 *   - `domain_unknown` : domaine non configuré, refusé en 401 (DOLI2SHOP_WEBHOOK_DOMAIN_UNKNOWN_COUNT,
 *                        DOLI2SHOP_WEBHOOK_LAST_DOMAIN_UNKNOWN_AT / _SHOP / _TOPIC) ;
 *   - DOLI2SHOP_WEBHOOK_LAST_ACCEPTED_AT : dernier webhook accepté, écrit seulement si un compteur non nul existe.
 *
 * Le compteur est un compteur de MINUTES AVEC REJET, pas de rejets : une écriture au plus par minute
 * et par entité et par famille (la constante `…_AT` sert elle-même de garde : aucune table, aucun
 * verrou). Un compteur exact ouvrirait une surface d'écriture anonyme. La garde `…_AT` est écrite EN
 * PREMIER : si une écriture suivante échoue, la minute est perdue (au plus une minute de comptage) mais
 * une base en panne n'est pas sollicitée ni journalisée à chaque requête anonyme.
 *
 * ENTITÉ VÉRIFIÉE SEULEMENT (revue 4 couches, HIGH) : le cœur laisse l'appelant choisir `$conf->entity`
 * (`?loginfunction=1&entity=N`, master.inc.php 18 :194 / 23 :286 / 24 :300). Le compteur n'écrit donc que
 * pour l'entité que l'appelant lui désigne (constructeur) : celle d'une résolution de boutique réussie, ou
 * l'entité 1 sans résolution. Si `$conf->entity` diffère de cette entité (paramètre forgé), la lecture de la
 * garde serait celle d'une autre entité : l'écriture est IGNORÉE, jamais redirigée.
 *
 * Signal INDICATIF : un anonyme qui connaît un domaine de l'entité et forge les quatre en-têtes peut faire
 * progresser le compteur et écraser dernier domaine / dernier sujet, au plus une fois par minute. Le compteur
 * dit « il y a eu des rejets récemment », jamais « voici qui ».
 *
 * Ne compte que les requêtes qui ressemblent à de vrais webhooks Shopify : les QUATRE en-têtes
 * `X-Shopify-Hmac-Sha256`, `X-Shopify-Webhook-Id`, `X-Shopify-Topic`, `X-Shopify-Shop-Domain` doivent
 * être présents (le bruit des scanners n'est jamais compté). Le point de comptage est l'APPLICATION de
 * la décision d'authentification (cause `hmac_invalid` / `domain_unknown` portée par
 * WebhookAuthenticator / WebhookEntryGate), jamais une chaîne d'erreur. Une panne SQL de résolution
 * (503, cause `store_lookup_failed`) n'est comptée nulle part.
 *
 * Jamais stocké : corps, en-tête de signature, secret. Le domaine est validé par
 * doli2shopNormalizeShopDomain() (seul validateur du module, motif de doli2shopValidateShopDomainFormat())
 * sinon « inconnu » ; le sujet passe une liste blanche `^[a-z_/]+$`, tronquée, sinon « inconnu ».
 *
 * Jamais bloquant : aucune exception ne sort de cette classe (un compteur qui ferait échouer ce qu'il
 * observe serait pire que pas de compteur). L'appelant le déclenche APRÈS le flush de la réponse.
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

require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';

// Requis pour dolibarr_set_const() / dolibarr_del_const() : core/lib/admin.lib.php n'est PAS
// auto-chargé hors contexte admin (le stub de test masquerait l'oubli).
if (defined('DOL_DOCUMENT_ROOT')) {
    @include_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
}

class WebhookRejectionCounter
{
    use LoggerTrait;

    /** Familles de rejet comptées. */
    const FAMILY_HMAC_INVALID = 'hmac_invalid';
    const FAMILY_DOMAIN_UNKNOWN = 'domain_unknown';

    /** Intervalle minimal entre deux écritures d'une même famille, par entité (secondes). */
    const WRITE_INTERVAL_SECONDS = 60;

    /** Valeur stockée quand un domaine ou un sujet ne passe pas la validation. */
    const UNKNOWN = 'inconnu';

    /** Longueur maximale conservée d'un sujet. */
    const TOPIC_MAX_LENGTH = 60;

    /** Longueur maximale conservée d'un domaine (au-delà : « inconnu », jamais tronqué en un faux domaine). */
    const DOMAIN_MAX_LENGTH = 100;

    const CONST_HMAC_COUNT = 'DOLI2SHOP_WEBHOOK_HMAC_REJECT_COUNT';
    const CONST_HMAC_LAST_AT = 'DOLI2SHOP_WEBHOOK_HMAC_REJECT_LAST_AT';
    const CONST_HMAC_LAST_SHOP = 'DOLI2SHOP_WEBHOOK_HMAC_REJECT_LAST_SHOP';
    const CONST_HMAC_LAST_TOPIC = 'DOLI2SHOP_WEBHOOK_HMAC_REJECT_LAST_TOPIC';
    const CONST_DOMAIN_COUNT = 'DOLI2SHOP_WEBHOOK_DOMAIN_UNKNOWN_COUNT';
    const CONST_DOMAIN_LAST_AT = 'DOLI2SHOP_WEBHOOK_LAST_DOMAIN_UNKNOWN_AT';
    const CONST_DOMAIN_LAST_SHOP = 'DOLI2SHOP_WEBHOOK_LAST_DOMAIN_UNKNOWN_SHOP';
    const CONST_DOMAIN_LAST_TOPIC = 'DOLI2SHOP_WEBHOOK_LAST_DOMAIN_UNKNOWN_TOPIC';
    const CONST_LAST_ACCEPTED_AT = 'DOLI2SHOP_WEBHOOK_LAST_ACCEPTED_AT';

    /** @var object Connexion base de données */
    private $db;

    /** @var int|null Entité VÉRIFIÉE visée par les écritures ; null = entité courante (écran, remise à zéro) */
    private $entity;

    /**
     * @param object   $db     Connexion base de données
     * @param int|null $entity Entité vérifiée visée par les écritures (null = entité courante de $conf)
     */
    public function __construct($db, $entity = null)
    {
        $this->db = $db;
        $this->entity = ($entity === null) ? null : (int) $entity;
    }

    /**
     * Toutes les constantes tenues par le compteur (remise à zéro, gardes de test).
     *
     * @return string[]
     */
    public static function allConstantNames(): array
    {
        return array(
            self::CONST_HMAC_COUNT, self::CONST_HMAC_LAST_AT, self::CONST_HMAC_LAST_SHOP, self::CONST_HMAC_LAST_TOPIC,
            self::CONST_DOMAIN_COUNT, self::CONST_DOMAIN_LAST_AT, self::CONST_DOMAIN_LAST_SHOP, self::CONST_DOMAIN_LAST_TOPIC,
            self::CONST_LAST_ACCEPTED_AT,
        );
    }

    /**
     * Quels en-têtes Shopify la requête porte-t-elle ? Lit un tableau de type $_SERVER. Une valeur vide
     * ou non scalaire compte pour absente. Aucune valeur n'est renvoyée : seulement leur présence.
     *
     * @param  array $server Tableau de type $_SERVER
     * @return array{hmac:bool, webhookId:bool, topic:bool, shopDomain:bool}
     */
    public static function headersPresentFromServer(array $server): array
    {
        $present = function ($key) use ($server) {
            return isset($server[$key]) && is_scalar($server[$key]) && trim((string) $server[$key]) !== '';
        };
        return array(
            'hmac' => $present('HTTP_X_SHOPIFY_HMAC_SHA256'),
            'webhookId' => $present('HTTP_X_SHOPIFY_WEBHOOK_ID'),
            'topic' => $present('HTTP_X_SHOPIFY_TOPIC'),
            'shopDomain' => $present('HTTP_X_SHOPIFY_SHOP_DOMAIN'),
        );
    }

    /**
     * Les quatre en-têtes d'un vrai webhook Shopify sont-ils tous présents ?
     *
     * @param  array $headersPresent Résultat de headersPresentFromServer()
     * @return bool
     */
    public static function looksLikeShopifyWebhook(array $headersPresent): bool
    {
        foreach (array('hmac', 'webhookId', 'topic', 'shopDomain') as $name) {
            if (empty($headersPresent[$name])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Domaine à stocker : normalisé et validé par le validateur UNIQUE du module, sinon « inconnu ».
     *
     * @param  mixed $domain En-tête brut
     * @return string
     */
    public static function sanitizeDomain($domain): string
    {
        if (!is_scalar($domain)) {
            return self::UNKNOWN;
        }
        $normalized = doli2shopNormalizeShopDomain($domain);
        if ($normalized === false || strlen($normalized) > self::DOMAIN_MAX_LENGTH) {
            return self::UNKNOWN;
        }
        return doli2shopNeutralizeForLog($normalized, self::DOMAIN_MAX_LENGTH);
    }

    /**
     * Sujet à stocker : minuscules, liste blanche `^[a-z_/]+$`, tronqué, sinon « inconnu ».
     *
     * @param  mixed $topic En-tête brut
     * @return string
     */
    public static function sanitizeTopic($topic): string
    {
        if (!is_scalar($topic)) {
            return self::UNKNOWN;
        }
        $normalized = doli2shopWebhookNormalizeTopic($topic);
        if (!preg_match('#^[a-z_/]+$#', $normalized)) {
            return self::UNKNOWN;
        }
        return substr($normalized, 0, self::TOPIC_MAX_LENGTH);
    }

    /**
     * Relecture d'une valeur stockée : vide reste vide (rien enregistré), sinon re-neutralisée.
     *
     * @param  string $raw      Valeur de la constante
     * @param  bool   $isDomain true = domaine, false = sujet
     * @return string
     */
    private static function sanitizeStored($raw, bool $isDomain): string
    {
        if ((string) $raw === '') {
            return '';
        }
        return $isDomain ? self::sanitizeDomain($raw) : self::sanitizeTopic($raw);
    }

    /**
     * Compte une minute avec rejet de signature (famille `hmac_invalid`).
     *
     * @param  mixed    $domain         En-tête X-Shopify-Shop-Domain brut
     * @param  mixed    $topic          En-tête X-Shopify-Topic brut
     * @param  array    $headersPresent Résultat de headersPresentFromServer()
     * @param  int|null $now            Horloge injectable (tests) ; null = time()
     * @return bool                     true : constantes écrites
     */
    public function record($domain, $topic, array $headersPresent, $now = null): bool
    {
        return $this->recordFamily(
            self::FAMILY_HMAC_INVALID,
            self::CONST_HMAC_COUNT,
            self::CONST_HMAC_LAST_AT,
            self::CONST_HMAC_LAST_SHOP,
            self::CONST_HMAC_LAST_TOPIC,
            $domain,
            $topic,
            $headersPresent,
            $now
        );
    }

    /**
     * Compte une minute avec webhook refusé pour domaine non configuré (famille `domain_unknown`).
     *
     * @param  mixed    $domain         En-tête X-Shopify-Shop-Domain brut
     * @param  mixed    $topic          En-tête X-Shopify-Topic brut
     * @param  array    $headersPresent Résultat de headersPresentFromServer()
     * @param  int|null $now            Horloge injectable (tests) ; null = time()
     * @return bool                     true : constantes écrites
     */
    public function recordDomainUnknown($domain, $topic, array $headersPresent, $now = null): bool
    {
        return $this->recordFamily(
            self::FAMILY_DOMAIN_UNKNOWN,
            self::CONST_DOMAIN_COUNT,
            self::CONST_DOMAIN_LAST_AT,
            self::CONST_DOMAIN_LAST_SHOP,
            self::CONST_DOMAIN_LAST_TOPIC,
            $domain,
            $topic,
            $headersPresent,
            $now
        );
    }

    /**
     * Écrit `DOLI2SHOP_WEBHOOK_LAST_ACCEPTED_AT` quand un webhook est accepté, qu'un compteur non nul existe
     * (une instance saine n'écrit jamais) ET que le dernier accepté n'est pas déjà postérieur au dernier rejet
     * (une écriture par épisode de rejet, pas une par minute de trafic sain), au plus une fois par minute et par entité.
     *
     * @param  int|null $now Horloge injectable (tests) ; null = time()
     * @return bool          true : constante écrite
     */
    public function recordAccepted($now = null): bool
    {
        try {
            if (!$this->targetEntityIsLoaded()) {
                return false; // entité forgée par l'appelant : la garde lue serait celle d'une autre entité
            }
            $now = ($now === null) ? time() : (int) $now;
            if (getDolGlobalInt(self::CONST_HMAC_COUNT, 0) <= 0 && getDolGlobalInt(self::CONST_DOMAIN_COUNT, 0) <= 0) {
                return false;
            }
            $lastAccepted = getDolGlobalInt(self::CONST_LAST_ACCEPTED_AT, 0);
            // Une fois « rétabli » (dernier accepté postérieur au dernier rejet), plus aucune écriture tant
            // qu'un nouveau rejet n'a pas eu lieu : sans cela, chaque minute de trafic sain réécrirait la constante.
            $lastRejection = max(getDolGlobalInt(self::CONST_HMAC_LAST_AT, 0), getDolGlobalInt(self::CONST_DOMAIN_LAST_AT, 0));
            if ($lastAccepted > $lastRejection) {
                return false;
            }
            if (!$this->intervalElapsed($lastAccepted, $now)) {
                return false;
            }
            return $this->writeConstant(self::CONST_LAST_ACCEPTED_AT, (string) $now, 'entier');
        } catch (\Throwable $e) {
            $this->logFailure($e);
            return false;
        }
    }

    /**
     * Valeurs stockées pour l'entité COURANTE, relues et re-neutralisées (les constantes restent
     * modifiables depuis l'écran de constantes du cœur). L'affichage devra encore échapper
     * (`dol_escape_htmltag`) : ces valeurs sont sûres pour le stockage, pas pour du HTML brut.
     *
     * @return array{hasData:bool, hmac_invalid:array, domain_unknown:array, lastAcceptedAt:int}
     */
    public function getSummary(): array
    {
        $hmac = array(
            'count' => max(0, getDolGlobalInt(self::CONST_HMAC_COUNT, 0)),
            'lastAt' => max(0, getDolGlobalInt(self::CONST_HMAC_LAST_AT, 0)),
            'lastShop' => self::sanitizeStored(getDolGlobalString(self::CONST_HMAC_LAST_SHOP, ''), true),
            'lastTopic' => self::sanitizeStored(getDolGlobalString(self::CONST_HMAC_LAST_TOPIC, ''), false),
        );
        $domain = array(
            'count' => max(0, getDolGlobalInt(self::CONST_DOMAIN_COUNT, 0)),
            'lastAt' => max(0, getDolGlobalInt(self::CONST_DOMAIN_LAST_AT, 0)),
            'lastShop' => self::sanitizeStored(getDolGlobalString(self::CONST_DOMAIN_LAST_SHOP, ''), true),
            'lastTopic' => self::sanitizeStored(getDolGlobalString(self::CONST_DOMAIN_LAST_TOPIC, ''), false),
        );
        return array(
            'hasData' => $hmac['count'] > 0 || $domain['count'] > 0,
            self::FAMILY_HMAC_INVALID => $hmac,
            self::FAMILY_DOMAIN_UNKNOWN => $domain,
            'lastAcceptedAt' => max(0, getDolGlobalInt(self::CONST_LAST_ACCEPTED_AT, 0)),
        );
    }

    /**
     * Remise à zéro explicite (entité courante) : supprime toutes les constantes du compteur.
     *
     * @return bool true si toutes les suppressions ont réussi
     */
    public function reset(): bool
    {
        $ok = true;
        try {
            $entity = $this->currentEntity();
            foreach (self::allConstantNames() as $name) {
                if (dolibarr_del_const($this->db, $name, $entity) <= 0) {
                    $ok = false;
                }
            }
        } catch (\Throwable $e) {
            $this->logFailure($e);
            return false;
        }
        return $ok;
    }

    /**
     * Cœur commun : garde d'entité, garde d'en-têtes, garde d'une écriture par minute, écriture du compteur.
     * Ordre d'écriture : l'horodatage EN PREMIER (c'est la garde : la minute est consommée dès la première
     * écriture, même si les suivantes échouent), puis compteur, domaine, sujet. Une écriture échouée perd donc au
     * plus une minute de comptage, mais ne fait jamais écrire ni journaliser à chaque requête anonyme.
     *
     * @return bool
     */
    private function recordFamily($family, $countConst, $atConst, $shopConst, $topicConst, $domain, $topic, array $headersPresent, $now): bool
    {
        try {
            if (!self::looksLikeShopifyWebhook($headersPresent)) {
                return false; // bruit de scanner : ni compté, ni écrit
            }
            if (!$this->targetEntityIsLoaded()) {
                return false; // entité forgée par l'appelant : jamais d'écriture hors entité vérifiée
            }
            $now = ($now === null) ? time() : (int) $now;
            if (!$this->intervalElapsed(getDolGlobalInt($atConst, 0), $now)) {
                return false; // une écriture au plus par minute
            }
            $count = max(0, getDolGlobalInt($countConst, 0)) + 1;
            $safeDomain = self::sanitizeDomain($domain);
            $safeTopic = self::sanitizeTopic($topic);
            $written = $this->writeConstant($atConst, (string) $now, 'entier')
                && $this->writeConstant($countConst, (string) $count, 'entier')
                && $this->writeConstant($shopConst, $safeDomain, 'chaine')
                && $this->writeConstant($topicConst, $safeTopic, 'chaine');
            if (!$written) {
                $this->log('cause=counter_write_failed family=' . $family . ' : compteur de rejets non (entièrement) écrit, minute consommée (la réponse HTTP est déjà partie)', LOG_ERR);
                return false;
            }
            $this->log('family=' . $family . ' minutes_with_rejection=' . $count . ' shop=' . $safeDomain . ' topic=' . $safeTopic, LOG_DEBUG);
            return true;
        } catch (\Throwable $e) {
            $this->logFailure($e);
            return false;
        }
    }

    /**
     * Les constantes de $conf->global sont-elles celles de l'entité visée ? Sans entité explicite (null),
     * l'entité visée EST l'entité courante. Faux quand `$conf->entity` a été déplacé par le cœur (paramètre
     * `loginfunction` + `entity` fourni par l'appelant) : la garde lue ne serait pas celle de l'entité écrite.
     *
     * @return bool
     */
    private function targetEntityIsLoaded(): bool
    {
        return $this->entity === null || ($this->entity > 0 && $this->entity === $this->loadedEntity());
    }

    /**
     * @return int Entité chargée dans $conf (celle des lectures getDolGlobal*)
     */
    private function loadedEntity(): int
    {
        global $conf;
        return isset($conf->entity) ? (int) $conf->entity : 1;
    }

    /**
     * Une minute s'est-elle écoulée depuis la dernière écriture ? Un horodatage futur (horloge reculée)
     * ne bloque pas : l'écriture le corrige.
     *
     * @param  int $last Dernier horodatage écrit (0 = jamais)
     * @param  int $now  Maintenant
     * @return bool
     */
    private function intervalElapsed($last, $now): bool
    {
        return !($last > 0 && $now >= $last && ($now - $last) < self::WRITE_INTERVAL_SECONDS);
    }

    /**
     * Écrit une constante de l'entité visée. Un échec (retour <= 0 ou exception) donne false.
     *
     * @return bool
     */
    private function writeConstant($name, $value, $type): bool
    {
        try {
            return dolibarr_set_const($this->db, $name, (string) $value, $type, 0, '', $this->currentEntity()) > 0;
        } catch (\Throwable $e) {
            $this->logFailure($e);
            return false;
        }
    }

    /**
     * @return int Entité visée par les écritures : l'entité vérifiée du constructeur, sinon l'entité courante
     */
    private function currentEntity(): int
    {
        return $this->entity !== null ? $this->entity : $this->loadedEntity();
    }

    /**
     * Journalise un échec sans jamais propager (et sans message d'exception : il pourrait porter une valeur d'en-tête).
     *
     * @param  \Throwable $e Échec
     * @return void
     */
    private function logFailure(\Throwable $e): void
    {
        try {
            $this->log('cause=counter_exception ' . get_class($e) . ' : compteur de rejets non écrit', LOG_ERR);
        } catch (\Throwable $ignored) {
            // un journal ne doit jamais faire échouer ce qu'il observe
        }
    }
}
