<?php
/**
 * @file        class/webhookauthenticator.class.php
 * @brief       Authentification d'un webhook Shopify entrant : signature HMAC puis domaine de boutique
 *
 * Story webhooks-domaine-inconnu-rejete (2.6.3, CRITICAL-1a). Classe VOLONTAIREMENT indépendante
 * de WebhookManager : `WebhookManager::__construct()` instancie ShopifyWebhooks puis ShopifyApi
 * (loadConfiguration, ensureFreshToken = HTTP et écritures, initClient). L'authentification doit
 * pouvoir s'exécuter AVANT cela, et avant tout INSERT, avant le chargement de l'utilisateur.
 *
 * Ordre : (1) HMAC (ShopifyWebhooks::verifyHmacStatic), (2) domaine (StoreService::classifyShopDomain).
 * Réponse externe : un domaine inconnu est INDISCERNABLE d'une signature invalide (401, même
 * corps) ; une panne SQL après HMAC valide répond 503 retentable (jamais 401, jamais le chemin
 * historique). La cause réelle n'est visible que dans le journal. Aucune écriture, aucune sortie.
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
require_once dirname(__FILE__) . '/shopifywebhooks.class.php';
require_once dirname(__FILE__) . '/storeservice.class.php';
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';

class WebhookAuthenticator
{
    use LoggerTrait;

    /**
     * Instancie StoreService (protégée : injection de double en test).
     *
     * @param  DoliDB $db     Connexion
     * @param  int    $entity Entité
     * @return StoreService
     */
    protected function createStoreService($db, int $entity): StoreService
    {
        return new StoreService($db, $entity);
    }

    /**
     * Authentifie un webhook : HMAC puis domaine.
     *
     * @param  DoliDB $db         Connexion
     * @param  int    $entity     Entité sous laquelle le domaine doit être configuré
     * @param  string $payload    Corps brut
     * @param  string $hmacHeader En-tête X-Shopify-Hmac-Sha256
     * @param  string $shopDomain En-tête X-Shopify-Shop-Domain (brut, non signé)
     * @return array{code: string, http: int, domain: string}
     *         code = 'ok' | 'hmac_invalid' | 'domain_unknown' | 'store_lookup_failed'
     *         http = 200 | 401 | 503 ; domain = domaine NORMALISÉ (vide si non authentifié)
     */
    public function authenticate($db, int $entity, $payload, $hmacHeader, $shopDomain): array
    {
        // 1. Signature d'abord : une signature fausse ne révèle jamais l'état des boutiques.
        if (!ShopifyWebhooks::verifyHmacStatic($payload, $hmacHeader)) {
            $this->log('WebhookAuthenticator::authenticate - cause=hmac_invalid', LOG_ERR);
            return array('code' => 'hmac_invalid', 'http' => 401, 'domain' => '');
        }

        // 2. Domaine : ligne `stores` de l'entité, sinon constante historique (D-B : même si `stores` n'est pas vide).
        $classification = $this->createStoreService($db, $entity)->classifyShopDomain((string) $shopDomain);

        switch ($classification['status']) {
            case 'store':
            case 'legacy_constant':
                $normalized = doli2shopNormalizeShopDomain($shopDomain);
                return array('code' => 'ok', 'http' => 200, 'domain' => ($normalized === false ? '' : $normalized));

            case 'error':
                $this->log('WebhookAuthenticator::authenticate - cause=store_lookup_failed (panne SQL pendant la résolution de boutique, réponse 503 retentable)', LOG_ERR);
                return array('code' => 'store_lookup_failed', 'http' => 503, 'domain' => '');

            default:
                // Valeur d'en-tête journalisée UNIQUEMENT si elle a la forme d'un domaine Shopify.
                $loggable = doli2shopNormalizeShopDomain($shopDomain);
                $this->log(
                    'WebhookAuthenticator::authenticate - cause=domain_unknown, domain not configured : '
                        . ($loggable === false ? 'invalid_format' : $loggable),
                    LOG_ERR
                );
                return array('code' => 'domain_unknown', 'http' => 401, 'domain' => '');
        }
    }
}
