<?php
/**
 * @file        class/productcorewriter.class.php
 * @brief       Point d'écriture commun des mises à jour de produit (Product::update() du cœur) lancées par le module, sans propagation du
 *              parent vers ses déclinaisons (story import-prix-enfants-reecrits-par-la-mise-a-jour-du-parent)
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.15
 * @since       2.6.15
 * @link        https://doli2shop.ptitetete.org
 */

// Protection contre accès direct (compatible CRON et modules)
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}
require_once dirname(__FILE__) . '/combinationtablepresence.class.php';

/**
 * Tout Product::update() du cœur lancé par le module passe par cette classe (garde : test/unit/ProductCoreWriteGuardTest.php).
 */
class ProductCoreWriter
{
    /**
     * Met à jour un produit du cœur sans que ses déclinaisons soient réécrites.
     *
     * Product::update() se termine, si le module Variants est actif, par ProductCombination::updateProperties() sur chaque déclinaison du
     * produit : prix, base, TVA, prix minimum et poids du parent (+ variation) remplacent ceux de l'enfant, sans paramètre pour l'éviter.
     * Shopify donne un prix par variante et les déclinaisons créées par le module n'ont pas de variation : ce serait un prix faux. Le cœur
     * (mesuré sur 18, 23 et 24) ne teste que `$conf->modules['variants']` : cette valeur est vidée le temps du SEUL appel, puis rétablie.
     *
     * Limite : la suspension vaut pour TOUT produit écrit par le module (parent, déclinaison, produit simple), sans vérifier s'il a des
     * déclinaisons. Le déclencheur PRODUCT_MODIFY s'exécute dans la fenêtre ; un module tiers y voit Variants inactif : `isVariant()` y rend
     * faux même sur une déclinaison, et en 23 et 24 `hasVariants()` rend 0 et un `delete()` de parent ne nettoierait pas ses combinaisons.
     *
     * @param Product $product           Produit du cœur, chargé et modifié
     * @param int     $dolibarrProductId Id Dolibarr passé à update()
     * @param User    $user              Utilisateur auteur de la modification
     * @return int Code retour de Product::update() ; ses exceptions sont propagées
     * @since 2.6.15
     */
    public static function updateWithoutVariantPropagation($product, $dolibarrProductId, $user)
    {
        global $conf;

        // L'objet est capturé : c'est lui, et non un `$conf` global remplacé entre-temps, qui sera rétabli.
        $suspendedConf = null;
        $enabledValue = null;
        if (is_object($conf) && isset($conf->modules) && is_array($conf->modules) && !empty($conf->modules['variants'])) {
            $suspendedConf = $conf;
            $enabledValue = $conf->modules['variants'];
            $suspendedConf->modules['variants'] = ''; // vidée, pas retirée : l'ordre de la liste est conservé
        }

        try {
            return $product->update($dolibarrProductId, $user);
        } finally {
            // Toute autre valeur, ou une clé absente, vient d'une configuration rechargée pendant l'appel (bascule d'entité) : elle fait foi.
            if ($suspendedConf !== null && isset($suspendedConf->modules['variants']) && $suspendedConf->modules['variants'] === '') {
                $suspendedConf->modules['variants'] = $enabledValue;
            }
        }
    }

    /**
     * Écrit sur une déclinaison déjà importée le prix de SA variante Shopify, seulement s'il diffère, et met à jour l'« impact sur le prix » de
     * sa combinaison (sinon le prochain enregistrement du parent dans Dolibarr remettrait le prix du parent).
     *
     * Lecture du nombre : dans la base de prix de la déclinaison (HT à défaut), sans conversion. TVA, taxes locales, prix minimum, base, libellé de
     * prix et grille par quantité sont conservés. En multiprix, seul le niveau 1 est écrit, celui de la création.
     *
     * Déclinaison avec TVA : le prix n'est comparé et écrit que si la boutique et la fiche ont la MÊME base (HT ou TTC), que les prix soient exportés
     * ou non. Base différente ou réglage illisible : rien n'est écrit, sinon un prix TTC deviendrait un prix HT. Aucune conversion ici.
     *
     * @param DoliDB      $db                Base
     * @param int         $dolibarrProductId Déclinaison
     * @param string      $shopifyPrice      Prix de la variante, strictement positif
     * @param User        $user              Auteur
     * @param ShopifyApi  $shopifyApi        API de la boutique (réglage des taxes, lu une fois par processus)
     * @param string|null $reason            [sortie] Raison en clair quand le prix n'est pas repris ; prix écrit : combinaisons ignorées, '' sinon
     * @param bool        $priceExported     Les prix de cette boutique partent aussi de Dolibarr vers Shopify
     * @return string 'written', 'same', ou prix de la fiche gardé : 'computed' (formule), 'basis_unknown', 'basis_mismatch', 'other_level_exported',
     *                'rounded_to_zero', 'below_minimum'
     * @throws Exception Écriture impossible : l'appelant annule le produit
     * @since 2.6.15
     */
    public static function updateVariantPrice($db, $dolibarrProductId, $shopifyPrice, $user, $shopifyApi, &$reason = null, $priceExported = false)
    {
        $reason = '';
        $product = self::fetchProduct($db, $dolibarrProductId);
        if (!empty($product->fk_price_expression)) {
            $reason = "prix calculé par une formule dans Dolibarr";
            return 'computed';
        }
        $multi = getDolGlobalInt('PRODUIT_MULTIPRICES') > 0;
        // Prix lus au niveau 1. Deux autres modes ont aussi des niveaux (18 et 23 : llx_product.price y est le DERNIER niveau enregistré, pas le niveau 1),
        // mais Dolibarr n'y tient pas d'impact par niveau : $multi reste faux pour l'impact.
        $leveled = $multi || ((getDolGlobalInt('PRODUIT_CUSTOMER_PRICES_BY_QTY_MULTIPRICES') > 0 || getDolGlobalInt('PRODUIT_CUSTOMER_PRICES_AND_MULTIPRICES') > 0)
            && !empty($product->multiprices_base_type[1])); // vide : aucune ligne de prix de niveau 1
        $base = self::levelValue($product, $leveled, 'price_base_type') === 'TTC' ? 'TTC' : 'HT';
        $ownPrice = self::levelValue($product, $leveled, $base === 'TTC' ? 'price_ttc' : 'price');
        $otherPrice = self::levelValue($product, $leveled, $base === 'TTC' ? 'price' : 'price_ttc');
        // Comme le cœur : la TVA d'un niveau ne compte que si l'option « TVA par niveau » est active. Il la rend alors sous la forme « 20.000 (CODE) ».
        $levelVat = $leveled && getDolGlobalInt('PRODUIT_MULTIPRICES_USE_VAT_PER_LEVEL') > 0;
        $vatText = (string) self::levelValue($product, $levelVat, 'tva_tx');
        $vat = (float) $vatText;
        $vatCode = preg_match('/\((.+)\)/', $vatText, $match) ? $match[1] : ($vat === (float) $product->tva_tx ? (string) ($product->default_vat_code ?? '') : '');

        $newPrice = price2num($shopifyPrice, 'MU');
        $dot = strpos((string) $shopifyPrice, '.');
        $decimals = max(2, $dot === false ? 0 : strlen((string) $shopifyPrice) - $dot - 1);
        $target = round((float) $newPrice, $decimals);
        if ($vat != 0) {
            $taxesIncluded = $shopifyApi->getShopTaxesIncluded();
            if (!is_bool($taxesIncluded)) {
                $reason = "réglage des taxes de la boutique illisible (fiche en " . $base . ")";
                return 'basis_unknown';
            }
            if ($taxesIncluded !== ($base === 'TTC')) {
                if (round((float) $otherPrice, $decimals) === $target) {
                    return 'same'; // fiche 20 HT / 24 TTC, boutique TTC à 24 : le prix est déjà juste
                }
                $reason = "la fiche est en " . $base . " (" . (float) $ownPrice . ") et la boutique en " . ($taxesIncluded ? 'TTC' : 'HT');
                return 'basis_mismatch';
            }
        }
        if (round((float) $ownPrice, $decimals) === $target) {
            return 'same';
        }
        // Hors PRODUIT_MULTIPRICES, l'export envoie le prix de la FICHE. S'il vient d'un autre niveau (18 et 23 : le dernier enregistré), le prix lu chez
        // Shopify est celui de ce niveau-là : l'écrire remplacerait le niveau 1 par un prix que personne n'a saisi pour lui.
        $sheetPrice = (float) ($base === 'TTC' ? $product->price_ttc : $product->price);
        if ($priceExported && $leveled && !$multi && round($sheetPrice, $decimals) !== round((float) $ownPrice, $decimals)) {
            $reason = "la fiche porte le prix d'un autre niveau (" . $sheetPrice . "), et c'est lui qui est exporté vers Shopify ; niveau 1 (" . (float) $ownPrice . ") inchangé";
            return 'other_level_exported';
        }
        if (!((float) $newPrice > 0)) {
            $reason = "il s'arrondit à 0 avec le nombre de décimales réglé dans Dolibarr";
            return 'rounded_to_zero';
        }

        $localTaxes = array($product->localtax1_type ?? '0', $product->localtax1_tx ?? 0, $product->localtax2_type ?? '0', $product->localtax2_tx ?? 0);
        $minimum = self::levelValue($product, $leveled, $base === 'TTC' ? 'price_min_ttc' : 'price_min');
        // price_autogen : $ignore_autogen = 1, sinon le niveau 1 régénérerait tous les autres niveaux. Le libellé de prix n'existe qu'en 23 et 24.
        // TVA nulle en '0' : le cœur remplace une valeur == '' par la TVA du produit, et 0.0 == '' est vrai en PHP 7.
        $grid = isset($product->prices_by_qty[1]) ? 1 : 0;
        $hasGrid = !empty($product->prices_by_qty[$grid]);
        $result = $product->updatePrice($newPrice, $base, $user, $vat == 0 ? '0' : $vat, (float) $minimum, 1, (int) self::levelValue($product, $levelVat, 'recuperableonly', 'tva_npr'),
            $hasGrid ? 1 : 0, 1, $localTaxes, $vatCode, (string) ($product->price_label ?? ''));
        if ($result < 0) {
            $error = (string) ($product->error ?: implode(', ', (array) $product->errors));
            if ($error === 'ErrorPriceCantBeLowerThanMinPrice') { // refusé avant toute écriture (18, 23 et 24)
                $reason = "il est inférieur au prix minimum de la déclinaison (" . (float) $minimum . ")";
                return 'below_minimum';
            }
            throw new Exception("prix " . $newPrice . " refusé par Dolibarr pour la déclinaison " . $product->ref . " : " . $error);
        }
        if ($hasGrid) {
            self::copyQuantityGrid($db, $dolibarrProductId, (int) $product->prices_by_qty_id[$grid], $grid);
        }
        $reason = self::alignVariationPrice($db, $dolibarrProductId, $multi);
        return 'written';
    }

    /**
     * Prix par quantité : le cœur attache les paliers à une LIGNE de prix. La nouvelle ligne écrite par updatePrice() n'en a pas : ceux de la
     * précédente y sont recopiés tels quels (prix unitaires et remises, indépendants du prix principal) ; l'historique garde les siens.
     */
    private static function copyQuantityGrid($db, $dolibarrProductId, $previousPriceId, $grid)
    {
        $columns = "price, price_base_type, quantity, remise_percent, remise, unitprice, fk_user_creat, fk_user_modif, fk_multicurrency, multicurrency_code, multicurrency_tx,"
            . " multicurrency_price, multicurrency_price_ttc";
        $product = self::fetchProduct($db, $dolibarrProductId);
        $priceId = (int) ($product->prices_by_qty_id[$grid] ?? 0);
        if ($priceId <= 0 || $priceId === $previousPriceId || !$db->query("INSERT INTO " . MAIN_DB_PREFIX . "product_price_by_qty (fk_product_price, " . $columns . ")"
            . " SELECT " . $priceId . ", " . $columns . " FROM " . MAIN_DB_PREFIX . "product_price_by_qty WHERE fk_product_price = " . (int) $previousPriceId)) {
            throw new Exception("prix par quantité non conservés pour la déclinaison " . $product->ref);
        }
    }

    /**
     * Impact sur le prix = prix de la déclinaison moins prix du parent, dans la base du parent : exactement ce que
     * ProductCombination::updateProperties() ajoutera. En pourcentage si l'impact l'était (et si le parent a un prix). En multiprix, la ligne du
     * niveau 1 seulement ; les autres niveaux n'ont pas de ligne ou gardent la leur. SQL direct : ProductCombination::update() réécrirait le prix.
     *
     * @return string Combinaisons ignorées car leur parent n'existe plus, '' sinon
     */
    private static function alignVariationPrice($db, $dolibarrProductId, $multi)
    {
        if (CombinationTablePresence::isAbsent($db)) {
            return ''; // module Variantes jamais activé (23 et 24) : pas d'impact à tenir
        }
        $table = MAIN_DB_PREFIX . 'product_attribute_combination';
        $links = self::rows($db, "SELECT rowid, fk_product_parent, variation_price_percentage FROM " . $table . " WHERE fk_product_child = " . (int) $dolibarrProductId);
        if (empty($links)) {
            return '';
        }
        $ignored = '';
        $child = self::fetchProduct($db, $dolibarrProductId);
        foreach ($links as $link) {
            $parent = self::fetchProduct($db, (int) $link->fk_product_parent, true);
            if ($parent === null) { // le cœur 23 et 24 ne nettoie les combinaisons d'un parent supprimé que si le module Variantes est actif
                $ignored .= ($ignored === '' ? '' : ' ; ') . 'combinaison ' . (int) $link->rowid . ' ignorée, son parent ' . (int) $link->fk_product_parent . " n'existe plus";
                continue;
            }
            $key = self::levelValue($parent, $multi, 'price_base_type') === 'TTC' ? 'price_ttc' : 'price';
            $parentPrice = (float) self::levelValue($parent, $multi, $key);
            $childPrice = (float) self::levelValue($child, $multi, $key);
            $percentage = (int) $link->variation_price_percentage;
            if ($multi) {
                $levels = self::rows($db, "SELECT variation_price_percentage FROM " . $table . "_price_level WHERE fk_product_attribute_combination = " . (int) $link->rowid . " AND fk_price_level = 1");
                $percentage = empty($levels) ? $percentage : (int) $levels[0]->variation_price_percentage;
            }
            $percentage = ($percentage && $parentPrice != 0) ? 1 : 0;
            $impact = number_format($percentage ? ($childPrice / $parentPrice - 1) * 100 : $childPrice - $parentPrice, 8, '.', '');
            if ($multi) {
                $sql = "INSERT INTO " . $table . "_price_level (fk_product_attribute_combination, fk_price_level, variation_price, variation_price_percentage)"
                    . " VALUES (" . (int) $link->rowid . ", 1, " . $impact . ", " . $percentage . ")"
                    . " ON DUPLICATE KEY UPDATE variation_price = " . $impact . ", variation_price_percentage = " . $percentage;
            } else {
                $sql = "UPDATE " . $table . " SET variation_price = " . $impact . ", variation_price_percentage = " . $percentage . " WHERE rowid = " . (int) $link->rowid;
            }
            if (!$db->query($sql)) {
                throw new Exception("impact sur le prix non enregistré pour la déclinaison " . $child->ref);
            }
        }
        return $ignored;
    }

    /** Valeur d'une propriété de prix : celle du niveau 1 en multiprix s'il est renseigné, sinon celle du produit. */
    private static function levelValue($product, $multi, $name, $property = null)
    {
        if ($multi) {
            $levels = $product->{strpos($name, 'price') === 0 ? 'multiprices' . substr($name, 5) : 'multiprices_' . $name} ?? null;
            if (is_array($levels) && isset($levels[1])) {
                return $levels[1];
            }
        }
        return $product->{$property ?? $name} ?? null;
    }

    /** @return Product|null null seulement si $missingAllowed et produit introuvable ; une erreur de lecture lève toujours */
    private static function fetchProduct($db, $dolibarrProductId, $missingAllowed = false)
    {
        $product = new Product($db);
        $result = $product->fetch((int) $dolibarrProductId);
        if ($result === 0 && $missingAllowed) {
            return null;
        }
        if ($result <= 0) {
            throw new Exception("produit " . (int) $dolibarrProductId . " illisible");
        }
        return $product;
    }

    /** @return array<int,object> */
    private static function rows($db, $sql)
    {
        $result = $db->query($sql);
        if (!$result) {
            throw new Exception("lecture des combinaisons impossible");
        }
        $rows = array();
        while ($row = $db->fetch_object($result)) {
            $rows[] = $row;
        }
        return $rows;
    }
}
