<?php
/**
 * @file        class/storeservice.class.php
 * @brief       Service CRUD pour la table llx_doli2shop_stores (configuration boutiques Shopify)
 *
 * @package     ShopifyIntegration
 * @subpackage  Class
 * @category    class
 * @author      P'tite Tête
 * @copyright   2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
 * @license     http://www.gnu.org/licenses/gpl.html GNU General Public License
 * @version     2.6.15
 * @since       2.3.1
 * @link        https://doli2shop.ptitetete.org
 */

// Protection contre accès direct
if (!defined('DOL_DOCUMENT_ROOT') && !defined('DOLIBARR_INC_FOR_MODULES')) {
    print "Erreur, accès interdit.\n";
    exit();
}

require_once dirname(__FILE__) . '/LoggerTrait.php';
require_once dirname(__FILE__) . '/storecategoryhelper.class.php';
require_once dirname(__FILE__) . '/../lib/doli2shop.lib.php';

/**
 * Service CRUD pour la gestion des boutiques Shopify dans Doli2Shop.
 *
 * Chaque opération filtre par entity pour garantir l'isolation multi-entité.
 * Les credentials (access_token, api_key, api_secret) ne sont JAMAIS loggés.
 */
class StoreService
{
    use LoggerTrait;

    /** @var DoliDB Gestionnaire de base de données */
    private $db;

    /** @var bool Vrai si la requête de getDefault() a échoué (≠ « aucune boutique par défaut ») */
    private $lastDefaultFailed = false;

    /** @var object|null Boutique par défaut retenue par classifyShopDomain() pour le chemin historique (D-B) */
    private $historicalStore = null;

    /** @var bool Écart constante/boutiques déjà journalisé (une fois par INSTANCE de service) */
    private $legacyMismatchLogged = false;

    /** @var bool Vrai si la dernière requête de fetch() a échoué (≠ « aucune ligne trouvée ») */
    private $lastFetchFailed = false;

    /**
     * @var bool Vrai si le DERNIER create() a dû retenter en boutique SECONDAIRE suite à une race
     *      TOCTOU sur l'index unique uk_doli2shop_stores_default_key (story
     *      doublon-is-default-boutiques-non-empeche, finding 1 de la review 3 couches du
     *      2026-09-26). Réinitialisé en tête de CHAQUE create(). Permet à l'appelant de distinguer
     *      « create() a réussi du premier coup en is_default=1 » (aucune race, la cible EST par
     *      défaut avec certitude, aucune relecture n'est nécessaire) de « create() a dû retenter
     *      en secondaire » (seul cas où une relecture apporte une information supplémentaire).
     */
    private $lastCreateDemotedByDefaultKeyRace = false;

    /** @var int Identifiant entité Dolibarr */
    private $entity;

    /** @var array Rapport du dernier backfillTechnicalTables() (cf. getLastBackfillReport()) */
    private $lastBackfillReport = array('tables' => array(), 'errors' => 0, 'conflicts' => 0, 'skipped' => 0);

    /**
     * Constructeur
     *
     * @param DoliDB   $db     Gestionnaire base de données
     * @param int|null $entity Entité Dolibarr (null = entité courante $conf->entity)
     */
    public function __construct($db, $entity = null)
    {
        global $conf;
        $this->db = $db;
        $this->entity = isset($entity) ? (int) $entity : (isset($conf->entity) ? (int) $conf->entity : 1);
        $this->log('Initialisation entity=' . $this->entity, LOG_DEBUG);
    }

    // =========================================================================
    // CRUD
    // =========================================================================

    /**
     * Crée une boutique.
     *
     * @param  array $data Données de la boutique (label, shop_domain obligatoires)
     * @return int         rowid créé (>0), ou -1 en cas d'erreur (SQL ou COMMIT refusé)
     */
    public function create(array $data): int
    {
        // Finding 1 (review 3 couches 2026-09-26) : réinitialisé à CHAQUE appel, y compris sur un
        // retour anticipé en erreur ci-dessous — un appelant qui inspecterait ce drapeau après un
        // create() en échec ne doit jamais lire l'état laissé par un appel PRÉCÉDENT.
        $this->lastCreateDemotedByDefaultKeyRace = false;

        if (empty($data['label']) || empty($data['shop_domain'])) {
            $this->log('create() - label et shop_domain obligatoires', LOG_WARNING);
            return -1;
        }

        // Hotfix 2.4.5 (AC4 — Validate correction #4) : construction DYNAMIQUE des colonnes,
        // en miroir exact du pattern array_key_exists/isset déjà utilisé par update(). Avant ce
        // correctif, create() référençait INCONDITIONNELLEMENT les 13 colonnes (dont
        // token_expires_at/refresh_token, ajoutées par la migration sql/update_2.4.0_2.4.1.sql) :
        // sur une base où cette migration n'a pas été rejouée (mise à jour par simple copie de
        // fichiers, sans désactivation/réactivation du module), la création d'une NOUVELLE
        // boutique échouait avec "Unknown column" alors que update() (colonnes non référencées
        // si absentes des $data) fonctionnait — asymétrie exploitée par le symptôme client
        // (2ᵉ boutique impossible à connecter). entity/label/shop_domain/datec restent toujours
        // présents (colonnes obligatoires, jamais optionnelles).
        $columns = array('entity', 'label', 'shop_domain');
        $values  = array((int) $this->entity, "'" . $this->db->escape($data['label']) . "'", "'" . $this->db->escape($data['shop_domain']) . "'");

        // Review 3 couches (MEDIUM) : miroir LITTÉRAL d'update() → array_key_exists(), pas
        // isset(). Une clé présente avec la valeur null doit écrire NULL explicitement, comme le
        // fait update() ; avec isset() les deux méthodes divergeraient silencieusement le jour où
        // une colonne optionnelle aurait un défaut SQL non-NULL.
        foreach (array('access_token', 'api_key', 'api_secret', 'location_id') as $textColumn) {
            if (array_key_exists($textColumn, $data)) {
                $columns[] = $textColumn;
                $values[]  = $data[$textColumn] !== null
                    ? "'" . $this->db->escape((string) $data[$textColumn]) . "'"
                    : 'NULL';
            }
        }
        if (array_key_exists('fk_categorie', $data)) {
            $columns[] = 'fk_categorie';
            $values[]  = $data['fk_categorie'] !== null ? (int) $data['fk_categorie'] : 'NULL';
        }
        // is_default / active : TOUJOURS écrits (défaut explicite 0/1 si absents des données) —
        // comportement historique de create(), volontairement conservé.
        $isDefaultRequested = isset($data['is_default']) && (int) (bool) $data['is_default'] === 1;
        $columns[] = 'is_default';
        $values[]  = $isDefaultRequested ? 1 : 0;
        $columns[] = 'active';
        $values[]  = isset($data['active']) ? (int) (bool) $data['active'] : 1;
        if (array_key_exists('token_expires_at', $data)) {
            $columns[] = 'token_expires_at';
            $values[]  = $data['token_expires_at'] !== null
                ? "'" . $this->db->escape((string) $data['token_expires_at']) . "'"
                : 'NULL';
        }
        if (array_key_exists('refresh_token', $data)) {
            if ($data['refresh_token'] !== null) {
                // Story 51-1 : usage unique, jamais loggué en clair — alerte précoce de troncature varchar(512)
                $refreshTokenRaw = (string) $data['refresh_token'];
                if (strlen($refreshTokenRaw) > 500) {
                    $this->log('create() - refresh_token > 500 caractères, risque de troncature silencieuse par la colonne varchar(512)', LOG_WARNING);
                }
                $columns[] = 'refresh_token';
                $values[]  = "'" . $this->db->escape($refreshTokenRaw) . "'";
            } else {
                $columns[] = 'refresh_token';
                $values[]  = 'NULL';
            }
        }

        $columns[] = 'datec';
        $values[]  = "'" . $this->db->idate(dol_now()) . "'";

        $label = $data['label']; // pour les messages de log ci-dessous (non vide, déjà validé plus haut)

        $this->db->begin();

        $sql  = 'INSERT INTO ' . MAIN_DB_PREFIX . 'doli2shop_stores';
        $sql .= ' (' . implode(', ', $columns) . ')';
        $sql .= ' VALUES (' . implode(', ', $values) . ')';

        $result = $this->db->query($sql);
        if (!$result) {
            // Story doublon-is-default-boutiques-non-empeche (AC1) : l'index unique
            // uk_doli2shop_stores_default_key (migration update_2.6.0_2.6.0b.sql) peut être violé
            // par une VRAIE race TOCTOU — deux process concurrents créent chacun une boutique
            // is_default=1 pour la MÊME entity au même instant (cf. StoreService::ensureDefaultStore(),
            // admin/oauth_receive.php, Validate 2026-09-23 point 3). Ce n'est PAS une erreur
            // applicative : une AUTRE boutique est devenue défaut entre-temps. On ne perd JAMAIS la
            // boutique demandée pour ce cas précis : nouvelle tentative IMMÉDIATE en boutique
            // SECONDAIRE (is_default=0), plutôt que d'échouer ou de laisser un doublon se créer.
            //
            // ⚠️ Les appelants qui avaient demandé is_default=1 DOIVENT relire l'état RÉEL de la
            // ligne créée (fetch()) avant d'agir dessus (ex. écrire des constantes globales
            // supposées "pour la boutique par défaut") — jamais faire confiance à leur propre
            // calcul d'avant l'INSERT (cf. admin/oauth_receive.php, qui relit après ce retour).
            if ($isDefaultRequested && $this->isDuplicateDefaultKeyError()) {
                // Finding 1 (review 3 couches 2026-09-26) : posé AVANT la tentative de retry
                // elle-même — si le retry échoue à son tour (ci-dessous, `if (!$result)` après ce
                // bloc), create() renvoie -1 et l'appelant ne consultera de toute façon jamais ce
                // drapeau (son propre chemin d'erreur ne branche pas dessus) ; le poser ici plutôt
                // qu'après le succès du retry évite un état incohérent si un futur appelant venait
                // à l'inspecter avant ce return -1.
                $this->lastCreateDemotedByDefaultKeyRace = true;
                $this->log(
                    'create() - Race TOCTOU détectée sur is_default=1 (entity=' . $this->entity
                    . ', label="' . $label . '") : une autre boutique est déjà devenue défaut'
                    . ' entre-temps — nouvelle tentative en boutique SECONDAIRE (is_default=0)',
                    LOG_WARNING
                );
                $isDefaultColumnIndex = array_search('is_default', $columns, true);
                if ($isDefaultColumnIndex !== false) {
                    $values[$isDefaultColumnIndex] = 0;
                }
                $sql  = 'INSERT INTO ' . MAIN_DB_PREFIX . 'doli2shop_stores';
                $sql .= ' (' . implode(', ', $columns) . ')';
                $sql .= ' VALUES (' . implode(', ', $values) . ')';
                $result = $this->db->query($sql);
            }

            if (!$result) {
                $this->db->rollback();
                $this->log('create() - Erreur INSERT boutique "' . $label . '": ' . $this->db->lasterror(), LOG_ERR);
                return -1;
            }
        }

        $dolibarrStoreId = $this->db->last_insert_id(MAIN_DB_PREFIX . 'doli2shop_stores');
        // Anti-ré-attribution : jamais de boutique qui hérite des données d'une boutique supprimée (MySQL < 8, compteur recalculé).
        $dolibarrStoreId = $this->relocateStoreIfRowidIsReferenced((int) $dolibarrStoreId, $label);
        if ($dolibarrStoreId <= 0) {
            return -1; // relogement refusé : rollback déjà fait et journalisé
        }
        if (!($this->db->commit() > 0)) {
            // Le cœur ne remet pas le compteur à 0 sur un COMMIT en échec : rollback obligatoire, APRÈS la lecture de la cause
            // (le rollback est une requête et écrase lasterror()).
            $commitError = $this->db->lasterror();
            $this->db->rollback();
            $this->log('create() - COMMIT refusé (boutique "' . $label . '" non créée) : ' . $commitError, LOG_ERR);
            return -1;
        }

        $this->log('create() - Boutique créée rowid=' . $dolibarrStoreId . ' label="' . $label . '"', LOG_INFO);

        // Story constantes-boutique-orphelines-purge (AC9, 2.6.3) : un rowid que cet INSERT vient d'obtenir n'a, par définition,
        // AUCUNE constante par boutique légitime (aucun écrivain n'en pose avant le retour de create()) : celles qui existent
        // sont les restes d'une boutique supprimée dont le rowid est réattribué (MySQL < 8), d'un cycle CRON déjà lancé à la
        // suppression, ou d'une suppression d'avant le correctif. Nettoyage APRÈS le COMMIT lu et avec le rowid FINAL (après un
        // éventuel relogement : il évite déjà les rowid dont des constantes subsistent, via findStoreRowidCollision(), mais seulement sur MySQL < 8 et en fail-open, et ne couvre pas les créations sans collision détectée) ; entité courante seulement ; jamais bloquant :
        // la boutique est créée, un refus ne peut pas l'annuler (WARNING, nom seul, jamais une valeur).
        try {
            $staleConstNames = doli2shopClearStoreScopedConstants($this->db, (int) $dolibarrStoreId, (int) $this->entity);
            if ($staleConstNames !== array()) {
                $this->log('create() - ' . count($staleConstNames) . ' constante(s) par boutique résiduelle(s) non supprimée(s) (rowid=' . $dolibarrStoreId . ') : ' . implode(', ', $staleConstNames), LOG_WARNING);
            }
        } catch (\Throwable $e) {
            $this->log('create() - nettoyage des constantes par boutique résiduelles ignoré (rowid=' . $dolibarrStoreId . ', ' . get_class($e) . ')', LOG_WARNING);
        }

        // Epic 47, Story 47-5 : créer les catégories Dolibarr typées pour la boutique (non bloquant)
        try {
            $storeForCategories = $this->fetch((int) $dolibarrStoreId);
            if ($storeForCategories !== null) {
                $categoryHelper = $this->buildStoreCategoryHelper();
                $categoryHelper->ensureStoreCategories($storeForCategories);
            }
        } catch (\Throwable $e) {
            // \Throwable (pas seulement Exception) : une constante de classe Categorie::TYPE_*
            // absente déclenche une Error fatale PHP, jamais rattrapée par catch (Exception) —
            // hotfix 2.4.5 (un client, 2026-07-28, HTTP 500 sur oauth_receive.php +
            // transaction laissée ouverte). Ne PAS ajouter de rollback() ici : l'INSERT de la
            // boutique est déjà commité juste au-dessus, un rollback casserait une transaction validée.
            $this->log('create() - Erreur création catégories boutique (non bloquant): ' . $e->getMessage(), LOG_WARNING);
        }

        return (int) $dolibarrStoreId;
    }

    /**
     * Détecte si la DERNIÈRE requête exécutée sur `$this->db` a échoué sur l'index unique
     * `uk_doli2shop_stores_default_key` (story doublon-is-default-boutiques-non-empeche) —
     * errno MySQL/MariaDB 1062 (clé dupliquée) ET message mentionnant précisément ce nom
     * d'index, jamais un 1062 générique qui pourrait provenir d'un tout autre index (ex.
     * `uk_doli2shop_stores_domain`, sur un doublon de `shop_domain` — cas différent, jamais
     * traité comme une race sur `is_default`).
     *
     * @return bool
     * @since  2.6.0
     */
    private function isDuplicateDefaultKeyError(): bool
    {
        if ((int) $this->db->lasterrno() !== 1062) {
            return false;
        }
        return stripos((string) $this->db->lasterror(), 'default_key') !== false;
    }

    /**
     * Anti-ré-attribution, dans la transaction ouverte de create() (après l'INSERT, avant le COMMIT) : si le rowid obtenu est
     * déjà référencé par des données d'une boutique supprimée, la boutique est relogée sur un rowid jamais utilisé.
     * Seulement sur MySQL < 8 (rowidReuseIsPossible()), seul moteur dont le compteur AUTO_INCREMENT peut redonner un rowid supprimé.
     * Le contrôle est « fail-open » : il n'empêche JAMAIS une création (erreur de lecture = WARNING, pas de relogement) ;
     * seul l'échec de l'UPDATE du rowid lui-même annule la création.
     *
     * @param  int    $dolibarrStoreId Rowid obtenu par l'INSERT
     * @param  string $label           Libellé (journal)
     * @return int                     Rowid définitif (> 0), ou -1 si le relogement a échoué (rollback déjà fait)
     * @since  2.6.3
     */
    private function relocateStoreIfRowidIsReferenced(int $dolibarrStoreId, string $label): int
    {
        if ($dolibarrStoreId <= 0 || !$this->rowidReuseIsPossible() || !$this->findStoreRowidCollision($dolibarrStoreId)) {
            return $dolibarrStoreId;
        }

        $newStoreId = $this->computeRelocationRowid($dolibarrStoreId);
        $previousLockWait = doli2shopSetSessionLockWaitTimeout($this->db, DOLI2SHOP_CLEANUP_LOCK_WAIT_SECONDS);
        $relocationError = '';
        try {
            $resultRelocation = $this->db->query(
                'UPDATE ' . MAIN_DB_PREFIX . 'doli2shop_stores SET rowid = ' . $newStoreId . ' WHERE rowid = ' . $dolibarrStoreId
            );
            // lasterror() lu ICI : le finally ci-dessous exécute encore deux requêtes qui l'écraseraient.
            $relocationError = $resultRelocation ? '' : $this->db->lasterror();
        } finally {
            if ($previousLockWait !== null) {
                doli2shopSetSessionLockWaitTimeout($this->db, $previousLockWait);
            }
        }
        if (!$resultRelocation) {
            $this->db->rollback();
            $this->log('create() - Relogement de la boutique "' . $label . '" (rowid ' . $dolibarrStoreId . ' -> ' . $newStoreId . ') refusé, création annulée : ' . $relocationError, LOG_ERR);
            return -1;
        }
        $this->reserveAutoIncrementAbove($newStoreId);
        $this->log('create() - rowid ' . $dolibarrStoreId . " déjà référencé par des données d'une boutique supprimée, boutique relogée en " . $newStoreId, LOG_WARNING);
        return $newStoreId;
    }

    /**
     * Relève le compteur AUTO_INCREMENT de llx_doli2shop_stores au-dessus de `$relocatedRowid`, sans dépendre du moteur : sur
     * MySQL 5.7 (seul moteur où le relogement s'exécute), un UPDATE de la colonne AUTO_INCREMENT ne relève PAS le compteur et la
     * création suivante tomberait sur « Duplicate entry » ; un INSERT à rowid explicite, lui, le relève. Une ligne témoin
     * (rowid + 1) est insérée puis supprimée dans la transaction de create() : DML seulement (jamais de DDL, qui validerait la
     * transaction, ni de droit ALTER) ; le compteur, lui, n'est pas annulé par la suppression ni par un rollback. Non bloquant :
     * un échec est journalisé (la création suivante pourrait alors échouer une fois).
     *
     * @param  int $relocatedRowid Rowid définitif de la boutique relogée
     * @return void
     * @since  2.6.3
     */
    private function reserveAutoIncrementAbove(int $relocatedRowid): void
    {
        $witnessRowid = $relocatedRowid + 1;
        $inserted = $this->db->query(
            'INSERT INTO ' . MAIN_DB_PREFIX . 'doli2shop_stores (rowid, entity, label, shop_domain, is_default, active) VALUES ('
            . $witnessRowid . ', ' . (int) $this->entity . ", 'rowid-reserve', '__rowid-reserve-" . $witnessRowid . "', 0, 0)"
        );
        if (!$inserted || !$this->db->query('DELETE FROM ' . MAIN_DB_PREFIX . 'doli2shop_stores WHERE rowid = ' . $witnessRowid . " AND shop_domain = '__rowid-reserve-" . $witnessRowid . "'")) {
            $this->log('create() - compteur AUTO_INCREMENT non relevé au-dessus du rowid ' . $relocatedRowid . ' : ' . $this->db->lasterror(), LOG_WARNING);
        }
    }

    /**
     * Vrai si le moteur peut redonner à une nouvelle boutique le rowid d'une boutique supprimée : MySQL < 8 (compteur
     * AUTO_INCREMENT recalculé au redémarrage). Point d'extension : surchargeable par une sous-classe de test (MySQL 8 et
     * MariaDB, qui persistent le compteur, ne déclenchent jamais naturellement le relogement). Version illisible = faux + WARNING.
     *
     * @return bool
     * @since  2.6.3
     */
    protected function rowidReuseIsPossible(): bool
    {
        $serverVersion = null;
        $resultVersion = $this->db->query('SELECT VERSION() AS server_version');
        if (is_object($resultVersion) && $this->db->num_rows($resultVersion) > 0) {
            $versionRow = $this->db->fetch_object($resultVersion);
            if (is_object($versionRow) && isset($versionRow->server_version)) {
                $serverVersion = (string) $versionRow->server_version;
            }
            $this->db->free($resultVersion);
        }
        if ($serverVersion === null) {
            $this->log('create() - version du serveur SQL illisible, contrôle de rowid déjà référencé ignoré', LOG_WARNING);
            return false;
        }
        return self::isRowidReusePossibleForServerVersion($serverVersion);
    }

    /**
     * Version du serveur -> risque de rowid réattribué : MySQL 5.x (et inférieur) oui ; MySQL >= 8 et MariaDB (toutes
     * versions, y compris la forme `5.5.5-10.x-MariaDB`) non ; chaîne illisible non.
     *
     * @param  string $serverVersion Résultat de SELECT VERSION()
     * @return bool
     * @since  2.6.3
     */
    public static function isRowidReusePossibleForServerVersion(string $serverVersion): bool
    {
        if (stripos($serverVersion, 'mariadb') !== false || preg_match('/^(\d+)\./', trim($serverVersion), $versionParts) !== 1) {
            return false;
        }
        return (int) $versionParts[1] < 8;
    }

    /**
     * Vrai si le rowid est déjà référencé par des données d'une boutique supprimée : une ligne `fk_store = N` dans l'une
     * des tables du registre, ou l'une des constantes par boutique (doli2shopStoreScopedConstantNames(N, 'all')).
     * Fail-open : une table, une colonne ou `llx_const` illisible = WARNING nommant la source, source ignorée.
     * Coût (MySQL < 8 seulement) : un SELECT ... LIMIT 1 par table ; les tables `keep` volumineuses (action_log, orders, refunds)
     * n'ont pas toutes un index en tête sur fk_store : parcours possible, accepté car limité aux créations qui obtiennent un rowid
     * recyclé sur ce moteur.
     * AUCUN filtre d'entité : le rowid de llx_doli2shop_stores est global (un seul compteur pour toutes les entités),
     * exception assumée à la règle « toujours filtrer par entité ».
     *
     * @param  int $dolibarrStoreId Rowid obtenu par l'INSERT
     * @return bool
     * @since  2.6.3
     */
    private function findStoreRowidCollision(int $dolibarrStoreId): bool
    {
        foreach (self::getStoreScopedTableSpecs() as $tableSpec) {
            $resultCollision = $this->db->query('SELECT 1 FROM ' . MAIN_DB_PREFIX . $tableSpec['table'] . ' WHERE fk_store = ' . $dolibarrStoreId . ' LIMIT 1');
            if (!$resultCollision) {
                $this->log('create() - contrôle de rowid ignoré pour ' . $tableSpec['table'] . ' (lecture impossible) : ' . $this->db->lasterror(), LOG_WARNING);
                continue;
            }
            $hasRow = $this->db->num_rows($resultCollision) > 0;
            $this->db->free($resultCollision);
            if ($hasRow) {
                return true;
            }
        }

        try {
            $escapedNames = array();
            foreach (doli2shopStoreScopedConstantNames($dolibarrStoreId, 'all') as $constName) {
                $escapedNames[] = "'" . $this->db->escape($constName) . "'";
            }
            if ($escapedNames !== array()) {
                $resultConst = $this->db->query('SELECT 1 FROM ' . MAIN_DB_PREFIX . 'const WHERE name IN (' . implode(', ', $escapedNames) . ') LIMIT 1');
                if (!$resultConst) {
                    $this->log('create() - contrôle de rowid ignoré pour const (lecture impossible) : ' . $this->db->lasterror(), LOG_WARNING);
                } else {
                    $hasConst = $this->db->num_rows($resultConst) > 0;
                    $this->db->free($resultConst);
                    if ($hasConst) {
                        return true;
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->log('create() - contrôle de rowid ignoré pour const (registre indisponible : ' . get_class($e) . ')', LOG_WARNING);
        }
        return false;
    }

    /**
     * Nouveau rowid d'une boutique à reloger : max(MAX(fk_store) des tables du registre, MAX(rowid) de stores, rowid
     * obtenu) + 1, toutes entités confondues. Une lecture impossible est ignorée (WARNING) : le plancher reste le rowid obtenu.
     *
     * @param  int $dolibarrStoreId Rowid obtenu par l'INSERT
     * @return int                  Rowid libre (> $dolibarrStoreId)
     * @since  2.6.3
     */
    private function computeRelocationRowid(int $dolibarrStoreId): int
    {
        $sources = array('doli2shop_stores' => 'rowid');
        foreach (self::getStoreScopedTableSpecs() as $tableSpec) {
            $sources[$tableSpec['table']] = 'fk_store';
        }
        $maxKnownRowid = $dolibarrStoreId;
        foreach ($sources as $table => $column) {
            $resultMax = $this->db->query('SELECT MAX(' . $column . ') AS max_value FROM ' . MAIN_DB_PREFIX . $table);
            if (!$resultMax) {
                $this->log('create() - MAX(' . $column . ') illisible pour ' . $table . ' : ' . $this->db->lasterror(), LOG_WARNING);
                continue;
            }
            $maxRow = $this->db->num_rows($resultMax) > 0 ? $this->db->fetch_object($resultMax) : null;
            $this->db->free($resultMax);
            if (is_object($maxRow) && isset($maxRow->max_value)) {
                $maxKnownRowid = max($maxKnownRowid, (int) $maxRow->max_value);
            }
        }
        // Un rowid encore référencé (notamment par des constantes `llx_const` par boutique, que le MAX des tables ignore) est sauté ;
        // borne : au-delà, le dernier candidat est gardé (WARNING), la création n'est jamais bloquée.
        $candidateRowid = $maxKnownRowid + 1;
        for ($attempt = 0; $attempt < 50 && $this->findStoreRowidCollision($candidateRowid); $attempt++) {
            $candidateRowid++;
        }
        if ($attempt >= 50) {
            $this->log('create() - 50 rowids consécutifs référencés, relogement en ' . $candidateRowid . ' sans garantie', LOG_WARNING);
        }
        return $candidateRowid;
    }

    /**
     * Indique si le DERNIER appel à create() a dû retenter la création en boutique SECONDAIRE
     * suite à une race TOCTOU sur l'index unique uk_doli2shop_stores_default_key (finding 1,
     * review 3 couches 2026-09-26, story doublon-is-default-boutiques-non-empeche).
     *
     * Permet à l'appelant de distinguer, SANS relecture, le cas où create() a inséré la ligne
     * avec is_default=1 du PREMIER coup (aucune race : la cible EST par défaut avec certitude) du
     * cas où une race a été détectée et gérée en interne (seul cas où une relecture apporte une
     * information supplémentaire — cf. admin/oauth_receive.php, qui ne relit plus qu'après un
     * `true` ici, jamais systématiquement).
     *
     * @return bool
     * @since  2.6.0
     */
    public function lastCreateWasDemotedByDefaultKeyRace(): bool
    {
        return $this->lastCreateDemotedByDefaultKeyRace;
    }

    /**
     * Instancie le helper de catégories boutique.
     *
     * Extrait en méthode protégée (hotfix 2.4.5) pour permettre son remplacement par
     * un double de test simulant une \Error fatale (ex. constante Categorie::TYPE_*
     * absente) sans dépendre du comportement réel de Categorie — sert à vérifier que
     * create() n'importe jamais une telle erreur au-delà de son bloc catégories.
     *
     * @return StoreCategoryHelper
     * @since  2.4.5
     */
    protected function buildStoreCategoryHelper(): StoreCategoryHelper
    {
        return new StoreCategoryHelper($this->db, $this->entity);
    }

    /**
     * Récupère une boutique par son rowid (filtrée par entity).
     *
     * @param  int         $dolibarrStoreId Rowid de la boutique
     * @return object|null                  Objet boutique ou null si non trouvée
     */
    public function fetch(int $dolibarrStoreId): ?object
    {
        $sql  = 'SELECT rowid, entity, label, shop_domain, access_token, api_key, api_secret,';
        $sql .= '       location_id, fk_categorie, fk_categorie_order, fk_categorie_invoice, fk_categorie_proposal,';
        $sql .= '       is_default, active, license_status, license_checked, serial_number,';
        $sql .= '       token_expires_at, refresh_token, token_reconnect_required, datec, tms';
        $sql .= ' FROM ' . MAIN_DB_PREFIX . 'doli2shop_stores';
        $sql .= ' WHERE rowid = ' . $dolibarrStoreId;
        $sql .= ' AND entity = ' . (int) $this->entity;

        // Review 3 couches (MEDIUM) : `fetch()` renvoie `null` aussi bien pour « ligne absente »
        // que pour « la requête a échoué ». update() doit distinguer les deux, sous peine de
        // logger « boutique inexistante » sur une simple panne SQL — précisément le diagnostic
        // trompeur que la story 58-3 corrige ailleurs. D'où ce drapeau interne.
        $this->lastFetchFailed = false;

        $result = $this->db->query($sql);
        if (!$result) {
            $this->lastFetchFailed = true;
            $this->log('fetch() - Erreur requête rowid=' . $dolibarrStoreId . ': ' . $this->db->lasterror(), LOG_ERR);
            return null;
        }

        $row = $this->db->fetch_object($result);
        return $row ?: null;
    }

    /**
     * Met à jour une boutique existante.
     *
     * Contrat de retour (Story 58-3, AC2) :
     *  -  1 : ligne modifiée.
     *  -  0 : ligne EXISTANTE mais valeurs déjà identiques (no-op légitime). Le driver mysqli de
     *         Dolibarr se connecte SANS `CLIENT_FOUND_ROWS` (cf. `core/db/mysqli.class.php`) :
     *         `affected_rows()` compte les lignes CHANGÉES, pas MATCHÉES. Reconnecter une boutique
     *         au même shop avec un token identique (scénario réel : Shopify renvoie souvent le même
     *         `access_token` tant que l'app n'est pas désinstallée) donne légitimement 0 — NE JAMAIS
     *         traiter ce cas comme une erreur, ce serait un faux positif bloquant des reconnexions
     *         valides.
     *  - -1 : erreur SQL sur l'UPDATE.
     *  - -2 : boutique inexistante ou hors entité — détecté via `fetch()` AVANT l'UPDATE (qui
     *         n'est alors PAS exécuté). Distinct de 0 : ici la ligne n'existe pas du tout.
     *  - -3 : promotion à boutique par défaut (`is_default => 1`) REFUSÉE par une race TOCTOU sur
     *         l'index unique `uk_doli2shop_stores_default_key` (story
     *         doublon-is-default-boutiques-non-empeche) — une AUTRE boutique est devenue défaut
     *         entre-temps. Les AUTRES champs de `$data`, s'il y en avait, ont quand même été
     *         appliqués (nouvelle tentative sans `is_default`) ; SEULE la promotion a échoué.
     *         Aucun appelant actuel ne passe `is_default` à `update()` (cf. Validate 2026-09-23) :
     *         cette sentinelle prépare un futur appelant (ex. action « promouvoir » d'admin/stores.php).
     *
     * Tout appelant testant `< 0` traite déjà `-2`/`-3` comme un échec sans modification COMPLÈTE
     * (mais `-3` peut avoir appliqué les autres champs — un appelant qui en tient compte doit
     * distinguer `-1`/`-2` de `-3` explicitement plutôt que se contenter de `< 0`).
     *
     * ⚠️ LOW (review 3 couches 2026-09-26) — ORDRE pour un futur appelant « promouvoir » : cette
     * méthode ne démote JAMAIS elle-même une AUTRE boutique de la même entity. Un futur appelant
     * qui voudrait faire passer la boutique par défaut de A à B DOIT démoter A (`update(A, ['is_default' => 0])`)
     * AVANT de promouvoir B (`update(B, ['is_default' => 1])`), jamais l'inverse ni les deux en
     * parallèle : tant que A porte encore `is_default=1`, promouvoir B viole l'index unique
     * `uk_doli2shop_stores_default_key` (les deux produiraient le même `default_key = entity`) et
     * la promotion de B échoue SYSTÉMATIQUEMENT en `-3` — pas une race occasionnelle, un échec
     * garanti à chaque appel tant que l'ordre démotion-puis-promotion n'est pas respecté.
     *
     * @param  int   $dolibarrStoreId Rowid de la boutique à mettre à jour
     * @param  array $data            Données à modifier (seules les clés présentes sont mises à jour)
     * @return int                    1 = modifié, 0 = no-op légitime, -1 = erreur SQL ou COMMIT refusé,
     *                                -2 = inexistante/hors entité, -3 = promotion défaut refusée (race)
     * @since  2.5.0 Sentinelle -2 ajoutée (Story 58-3) — contrat étendu, voir ci-dessus
     * @since  2.6.0 Sentinelle -3 ajoutée (story doublon-is-default-boutiques-non-empeche)
     */
    public function update(int $dolibarrStoreId, array $data): int
    {
        if (empty($data)) {
            return -1;
        }

        // AC2 (Story 58-3) : vérifier l'existence AVANT l'UPDATE plutôt que de réinterpréter
        // affected_rows()==0 (qui, sans CLIENT_FOUND_ROWS, ne distingue pas "rien à changer" de
        // "ligne absente" — cf. PHPDoc ci-dessus). fetch() filtre déjà par entity : id inexistant
        // et id hors entité produisent le même null, comme avant cette story.
        if ($this->fetch($dolibarrStoreId) === null) {
            if ($this->lastFetchFailed) {
                // La vérification elle-même a échoué : erreur SQL (-1), pas boutique absente (-2).
                $this->log('update() - Vérification d\'existence impossible pour rowid=' . $dolibarrStoreId . ' (erreur SQL), UPDATE non exécuté', LOG_ERR);
                return -1;
            }
            $this->log('update() - Boutique rowid=' . $dolibarrStoreId . ' inexistante ou hors entité (entity=' . (int) $this->entity . '), UPDATE non exécuté', LOG_WARNING);
            return -2;
        }

        $setClauses = array();

        if (isset($data['label'])) {
            $setClauses[] = "label = '" . $this->db->escape($data['label']) . "'";
        }
        if (isset($data['shop_domain'])) {
            $setClauses[] = "shop_domain = '" . $this->db->escape($data['shop_domain']) . "'";
        }
        if (array_key_exists('access_token', $data)) {
            $setClauses[] = 'access_token = ' . ($data['access_token'] !== null ? "'" . $this->db->escape($data['access_token']) . "'" : 'NULL');
        }
        if (array_key_exists('api_key', $data)) {
            $setClauses[] = 'api_key = ' . ($data['api_key'] !== null ? "'" . $this->db->escape($data['api_key']) . "'" : 'NULL');
        }
        if (array_key_exists('api_secret', $data)) {
            $setClauses[] = 'api_secret = ' . ($data['api_secret'] !== null ? "'" . $this->db->escape($data['api_secret']) . "'" : 'NULL');
        }
        if (array_key_exists('location_id', $data)) {
            $setClauses[] = 'location_id = ' . ($data['location_id'] !== null ? "'" . $this->db->escape($data['location_id']) . "'" : 'NULL');
        }
        if (array_key_exists('fk_categorie', $data)) {
            $setClauses[] = 'fk_categorie = ' . ($data['fk_categorie'] !== null ? (int) $data['fk_categorie'] : 'NULL');
        }
        if (array_key_exists('fk_categorie_order', $data)) {
            $setClauses[] = 'fk_categorie_order = ' . ($data['fk_categorie_order'] !== null ? (int) $data['fk_categorie_order'] : 'NULL');
        }
        if (array_key_exists('fk_categorie_invoice', $data)) {
            $setClauses[] = 'fk_categorie_invoice = ' . ($data['fk_categorie_invoice'] !== null ? (int) $data['fk_categorie_invoice'] : 'NULL');
        }
        if (array_key_exists('fk_categorie_proposal', $data)) {
            $setClauses[] = 'fk_categorie_proposal = ' . ($data['fk_categorie_proposal'] !== null ? (int) $data['fk_categorie_proposal'] : 'NULL');
        }
        $isDefaultSetClause = null;
        $isDefaultRequestedOn = false;
        if (isset($data['is_default'])) {
            $isDefaultRequestedOn = (int) (bool) $data['is_default'] === 1;
            $isDefaultSetClause = 'is_default = ' . (int) (bool) $data['is_default'];
            $setClauses[] = $isDefaultSetClause;
        }
        if (isset($data['active'])) {
            $setClauses[] = 'active = ' . (int) (bool) $data['active'];
        }
        if (isset($data['license_status'])) {
            $allowed = ['valid', 'invalid', 'unknown'];
            $ls = in_array($data['license_status'], $allowed, true) ? $data['license_status'] : 'unknown';
            $setClauses[] = "license_status = '" . $this->db->escape($ls) . "'";
        }
        if (array_key_exists('license_checked', $data)) {
            $setClauses[] = 'license_checked = ' . ($data['license_checked'] !== null ? "'" . $this->db->escape($data['license_checked']) . "'" : 'NULL');
        }
        if (array_key_exists('token_reconnect_required', $data)) {
            $setClauses[] = 'token_reconnect_required = ' . ((int) (bool) $data['token_reconnect_required']);
        }
        if (array_key_exists('token_expires_at', $data)) {
            $setClauses[] = 'token_expires_at = ' . ($data['token_expires_at'] !== null ? "'" . $this->db->escape((string) $data['token_expires_at']) . "'" : 'NULL');
        }
        if (array_key_exists('refresh_token', $data)) {
            // Story 51-1 : usage unique, jamais loggué en clair — alerte précoce de troncature varchar(512)
            if ($data['refresh_token'] !== null && strlen((string) $data['refresh_token']) > 500) {
                $this->log('update() - refresh_token > 500 caractères, risque de troncature silencieuse par la colonne varchar(512)', LOG_WARNING);
            }
            $setClauses[] = 'refresh_token = ' . ($data['refresh_token'] !== null ? "'" . $this->db->escape((string) $data['refresh_token']) . "'" : 'NULL');
        }
        if (array_key_exists('serial_number', $data)) {
            // Contrainte longueur 50 + escape ; NULL autorisé pour effacement
            $snVal = $data['serial_number'];
            if ($snVal !== null) {
                $snVal = substr((string) $snVal, 0, 50);
                $setClauses[] = "serial_number = '" . $this->db->escape($snVal) . "'";
            } else {
                $setClauses[] = 'serial_number = NULL';
            }
        }

        if (empty($setClauses)) {
            return -1;
        }

        $this->db->begin();

        $sql  = 'UPDATE ' . MAIN_DB_PREFIX . 'doli2shop_stores';
        $sql .= ' SET ' . implode(', ', $setClauses);
        $sql .= ' WHERE rowid = ' . $dolibarrStoreId;
        $sql .= ' AND entity = ' . (int) $this->entity;

        $result = $this->db->query($sql);
        if (!$result) {
            // Story doublon-is-default-boutiques-non-empeche : même race TOCTOU que create()
            // (cf. son commentaire) mais côté UPDATE — une promotion à défaut (is_default => 1)
            // qui perd la course contre une autre boutique concurrente. Aucun appelant actuel ne
            // passe is_default à update() (Validate 2026-09-23), mais on gère proprement ce cas
            // dès maintenant plutôt que de laisser un futur appelant redécouvrir la race : les
            // AUTRES champs sont réappliqués SANS la promotion, jamais un échec total qui perdrait
            // des changements par ailleurs valides.
            if ($isDefaultRequestedOn && $this->isDuplicateDefaultKeyError()) {
                $this->log(
                    'update() - Race TOCTOU détectée sur is_default=1 (rowid=' . $dolibarrStoreId
                    . ', entity=' . (int) $this->entity . ') : une autre boutique est déjà devenue'
                    . ' défaut entre-temps — promotion refusée',
                    LOG_WARNING
                );
                $retrySetClauses = array_values(array_filter(
                    $setClauses,
                    function ($clause) use ($isDefaultSetClause) {
                        return $clause !== $isDefaultSetClause;
                    }
                ));

                if (empty($retrySetClauses)) {
                    // is_default était le SEUL changement demandé : rien d'autre à retenter.
                    $this->db->rollback();
                    return -3;
                }

                $retrySql  = 'UPDATE ' . MAIN_DB_PREFIX . 'doli2shop_stores';
                $retrySql .= ' SET ' . implode(', ', $retrySetClauses);
                $retrySql .= ' WHERE rowid = ' . $dolibarrStoreId;
                $retrySql .= ' AND entity = ' . (int) $this->entity;
                $retryResult = $this->db->query($retrySql);

                if ($retryResult) {
                    // Commit direct ICI : les autres champs sont appliqués, la promotion ne l'est
                    // PAS — ne JAMAIS traverser le bloc de purge d'overrides plus bas (MEDIUM-4),
                    // qui suppose $data['is_default']==1 réellement écrit (déplacerait le défaut
                    // au lieu de le supprimer, cf. mémoire projet).
                    if (!($this->db->commit() > 0)) {
                        // Rien n'est persisté : échec (-1), pas « promotion refusée » (-3).
                        $commitError = $this->db->lasterror();
                        $this->db->rollback();
                        $this->log('update() - COMMIT refusé rowid=' . $dolibarrStoreId . ' (chemin promotion refusée) : ' . $commitError, LOG_ERR);
                        return -1;
                    }
                    return -3;
                }

                // Le retry lui-même a échoué : traité comme une erreur SQL ordinaire ci-dessous.
            }

            $this->db->rollback();
            $this->log('update() - Erreur UPDATE rowid=' . $dolibarrStoreId . ': ' . $this->db->lasterror(), LOG_ERR);
            return -1;
        }

        $affected = $this->db->affected_rows($result);
        if (!($this->db->commit() > 0)) {
            // Le cœur ne remet pas le compteur à 0 sur un COMMIT en échec : rollback obligatoire, APRÈS la lecture de la cause
            // (le rollback est une requête et écrase lasterror()).
            $commitError = $this->db->lasterror();
            $this->db->rollback();
            $this->log('update() - COMMIT refusé rowid=' . $dolibarrStoreId . ' : ' . $commitError, LOG_ERR);
            return -1;
        }
        if ($affected <= 0) {
            // Story 58-3 : l'existence est désormais garantie (vérifiée ci-dessus AVANT l'UPDATE) —
            // ce cas est un no-op légitime (valeurs déjà identiques), PAS une anomalie.
            $this->log('update() - Aucune ligne modifiée pour rowid=' . $dolibarrStoreId . ' (entity=' . (int) $this->entity . ' : valeurs déjà identiques, no-op légitime)', LOG_DEBUG);
            return 0;
        }

        // MEDIUM-4 : si la boutique devient boutique par défaut (is_default=1), purger ses overrides
        // per-store — la nouvelle défaut lit désormais les constantes globales (cohérent P1).
        // Non bloquant : un échec de purge n'annule pas la mise à jour principale.
        if (isset($data['is_default']) && (int) (bool) $data['is_default'] === 1) {
            require_once dirname(__FILE__) . '/storesettings.class.php';
            $sqlPurge  = 'DELETE FROM ' . MAIN_DB_PREFIX . 'doli2shop_store_settings';
            $sqlPurge .= ' WHERE entity = ' . (int) $this->entity;
            $sqlPurge .= ' AND fk_store = ' . (int) $dolibarrStoreId;
            $resPurge = $this->db->query($sqlPurge);
            if (!$resPurge) {
                $this->log(
                    'update() - WARNING : purge overrides per-store échouée pour rowid=' . $dolibarrStoreId . ' : ' . $this->db->lasterror(),
                    LOG_WARNING
                );
            } else {
                $purgedCount = $this->db->affected_rows($resPurge);
                StoreSettings::clearCache($dolibarrStoreId);
                $this->log(
                    'update() - Boutique rowid=' . $dolibarrStoreId . ' promue défaut : ' . $purgedCount . ' override(s) per-store purgé(s)',
                    LOG_INFO
                );
            }
        }

        $this->log('update() - Boutique mise à jour rowid=' . $dolibarrStoreId, LOG_INFO);
        return 1;
    }

    /**
     * Supprime une boutique, purge ses tables de configuration et d'état (getStoreScopedTableSpecs(), mode `purge`), puis
     * ses constantes par boutique (registre doli2shopStoreScopedConstantNames()), puis retire son id de la liste JSON
     * DOLI2SHOP_PRODUCT_EXPORT_SKIPPED_STORES (nettoyage non bloquant).
     *
     * La boutique et la purge forment UNE transaction (tout ou rien) ; l'attente d'un verrou de ligne y est bornée
     * (DOLI2SHOP_CLEANUP_LOCK_WAIT_SECONDS) : sous charge CRON la suppression peut échouer (-1) et se rejouer.
     * La boutique par défaut n'est jamais supprimée (garde dans la requête, indépendante de l'écran).
     * À ne PAS appeler sous une transaction ouverte : le COMMIT interne serait alors un simple décompte, et un échec du nettoyage
     * (interblocage) annulerait la suppression côté serveur alors que delete() rend 1. Seul appelant : admin/stores.php.
     *
     * @param  int $dolibarrStoreId Rowid de la boutique à supprimer (> 0)
     * @return int                  1 si supprimée, 0 si rien supprimé (inexistante, hors entité, par défaut, id <= 0),
     *                              -1 en cas d'erreur (SQL, purge refusée ou COMMIT refusé)
     */
    public function delete(int $dolibarrStoreId): int
    {
        if ($dolibarrStoreId <= 0) {
            return 0;
        }

        $purgedCounts = array();
        $previousLockWait = doli2shopSetSessionLockWaitTimeout($this->db, DOLI2SHOP_CLEANUP_LOCK_WAIT_SECONDS);
        try {
            $outcome = $this->deleteStoreAndPurgeLinkedTables($dolibarrStoreId, $purgedCounts);
        } finally {
            if ($previousLockWait !== null) {
                doli2shopSetSessionLockWaitTimeout($this->db, $previousLockWait);
            }
        }
        if ($outcome !== 1) {
            return $outcome;
        }

        // clearCache() vide le cache de $conf->entity, pas de $this->entity : sans conséquence tant que le seul appelant
        // (admin/stores.php) passe l'entité courante.
        require_once dirname(__FILE__) . '/storesettings.class.php';
        StoreSettings::clearCache($dolibarrStoreId);

        // Constantes par boutique (9 familles du registre : marqueur « Connecté le », série d'échecs du jeton, attente de
        // détection d'emplacement, curseur d'import, rotation des passes, plafond d'options, empreinte des enfants déliés) :
        // plus de raison d'être. Nettoyage APRÈS le COMMIT lu, jamais bloquant : la boutique est supprimée, un refus ne peut
        // pas annuler ce fait accompli (WARNING, nom seul).
        $failedConstNames = doli2shopClearStoreScopedConstants($this->db, $dolibarrStoreId, (int) $this->entity);
        $purgedSummary = array();
        foreach ($purgedCounts as $purgedTable => $purgedRows) {
            $purgedSummary[] = $purgedTable . '=' . $purgedRows;
        }
        $this->log('delete() - Boutique supprimée rowid=' . $dolibarrStoreId . ', purgées : ' . ($purgedSummary !== array() ? implode(', ', $purgedSummary) : 'aucune'), LOG_INFO);
        if ($failedConstNames !== array()) {
            $this->log('delete() - ' . count($failedConstNames) . ' constante(s) par boutique non supprimée(s) : ' . implode(', ', $failedConstNames), LOG_WARNING);
        }
        // Liste JSON des boutiques à export ignoré : retirer l'id de la boutique supprimée (non bloquant, entité de ce service).
        doli2shopForgetProductExportSkippedStore($this->db, $dolibarrStoreId, (int) $this->entity);
        return 1;
    }

    /**
     * Transaction de delete() : DELETE de la boutique (jamais la boutique par défaut), purge des tables du registre si une
     * ligne a été supprimée, COMMIT. Tout ou rien.
     *
     * @param  int   $dolibarrStoreId Rowid de la boutique (> 0)
     * @param  array $purgedCounts    (sortie) nombre de lignes purgées par table (noms sans préfixe)
     * @return int                    1 supprimée et purgée, 0 rien supprimé, -1 erreur (tout annulé)
     * @since  2.6.3
     */
    private function deleteStoreAndPurgeLinkedTables(int $dolibarrStoreId, array &$purgedCounts): int
    {
        $this->db->begin();

        $sql  = 'DELETE FROM ' . MAIN_DB_PREFIX . 'doli2shop_stores';
        $sql .= ' WHERE rowid = ' . $dolibarrStoreId;
        $sql .= ' AND entity = ' . (int) $this->entity;
        // Garde de service, indépendante de l'écran : la boutique par défaut (fk_store = 0 / lignes backfillées) n'est jamais supprimée.
        $sql .= ' AND is_default = 0';

        $result = $this->db->query($sql);
        if (!$result) {
            $this->db->rollback();
            $this->log('delete() - Erreur DELETE rowid=' . $dolibarrStoreId . ': ' . $this->db->lasterror(), LOG_ERR);
            return -1;
        }

        $affected = $this->db->affected_rows($result);
        if ($affected > 0) {
            $failedPurge = $this->purgeLinkedTables($dolibarrStoreId, $purgedCounts);
            if ($failedPurge !== null) {
                // lasterror() lu AVANT le rollback (le rollback est une requête et l'écrase).
                $purgeError = $this->db->lasterror();
                $this->db->rollback();
                $purgedCounts = array();
                $this->log('delete() - purge ' . $failedPurge . ' refusée rowid=' . $dolibarrStoreId . ' : ' . $purgeError, LOG_ERR);
                return -1;
            }
        }

        if (!($this->db->commit() > 0)) {
            // Le cœur ne remet pas le compteur à 0 sur un COMMIT en échec : rollback obligatoire, APRÈS la lecture de la cause
            // (le rollback est une requête et écrase lasterror()).
            $commitError = $this->db->lasterror();
            $this->db->rollback();
            $purgedCounts = array();
            $this->log('delete() - COMMIT refusé rowid=' . $dolibarrStoreId . ' : ' . $commitError, LOG_ERR);
            return -1;
        }
        if ($affected <= 0) {
            $this->log('delete() - Aucune boutique supprimée pour rowid=' . $dolibarrStoreId . ' (entity=' . (int) $this->entity . ' : inexistante, hors entité, ou boutique par défaut)', LOG_WARNING);
            return 0;
        }
        return 1;
    }

    /**
     * Purge, dans la transaction ouverte de delete(), les lignes d'une boutique supprimée dans les tables de mode `purge`
     * du registre. Filtre STRICT `entity = E AND fk_store = X` (X > 0) : jamais `IN (0, X)`, jamais sans entité (la
     * sémantique de doli2shopBuildStoreScopedSqlFilter() pour la boutique par défaut ne doit PAS être réutilisée ici).
     * `$this->db->query()` direct, jamais dolibarr_del_const() (qui afficherait une erreur SQL sur un verrou).
     * Une table ou une colonne absente (module mis à jour sans réactivation) est ignorée avec un WARNING ; toute autre erreur
     * (verrou refusé, interblocage...) arrête la purge.
     *
     * @param  int   $dolibarrStoreId Rowid de la boutique supprimée (> 0)
     * @param  array $purgedCounts    (sortie) nombre de lignes purgées par table (noms sans préfixe)
     * @return string|null            null si tout est purgé ; sinon le nom de la table dont la purge est refusée
     *                                (lasterror() de la connexion décrit alors la cause)
     * @since  2.6.3
     */
    private function purgeLinkedTables(int $dolibarrStoreId, array &$purgedCounts): ?string
    {
        foreach (self::getStoreScopedTableSpecs() as $tableSpec) {
            if ($tableSpec['mode'] !== 'purge') {
                continue;
            }
            $sqlPurge  = 'DELETE FROM ' . MAIN_DB_PREFIX . $tableSpec['table'];
            $sqlPurge .= ' WHERE entity = ' . (int) $this->entity;
            $sqlPurge .= ' AND fk_store = ' . $dolibarrStoreId;
            $resultPurge = $this->db->query($sqlPurge);
            if (!$resultPurge) {
                if ($this->isMissingSchemaError()) {
                    $this->log('delete() - table ou colonne fk_store absente de ' . $tableSpec['table'] . ' (module mis à jour sans réactivation), purge ignorée', LOG_WARNING);
                    continue;
                }
                return $tableSpec['table'];
            }
            $purgedCounts[$tableSpec['table']] = (int) $this->db->affected_rows($resultPurge);
        }
        return null;
    }

    /**
     * Vrai si la DERNIÈRE requête a échoué parce qu'une table ou une colonne n'existe pas (base non migrée).
     *
     * @return bool
     * @since  2.6.3
     */
    private function isMissingSchemaError(): bool
    {
        return method_exists($this->db, 'lasterrno') && self::isMissingSchemaErrno($this->db->lasterrno());
    }

    /**
     * Reconnaît « table absente » (1146) et « colonne absente » (1054), qu'`errno` soit la chaîne du cœur
     * (DB_ERROR_NOSUCHTABLE / DB_ERROR_NOSUCHFIELD) ou l'entier brut que rendent certains doubles de test.
     *
     * @param  mixed $errno Valeur de DoliDB::lasterrno()
     * @return bool
     * @since  2.6.3
     */
    public static function isMissingSchemaErrno($errno): bool
    {
        if (is_int($errno) || (is_string($errno) && ctype_digit($errno))) {
            return in_array((int) $errno, array(1146, 1054), true);
        }
        return is_string($errno) && in_array($errno, array('DB_ERROR_NOSUCHTABLE', 'DB_ERROR_NOSUCHFIELD'), true);
    }

    /**
     * Registre UNIQUE des tables du module qui portent une colonne de boutique (`fk_store`), et de ce qu'une suppression de
     * boutique en fait : `purge` (configuration et état technique : supprimés dans la transaction de delete()) ou `keep`
     * (identité de synchronisation et historique : conservés, archivage en place).
     *
     * Lu par delete() (purge), par create() (détection d'un rowid déjà référencé) et par la garde de dérive
     * StoreScopedTablesRegistryGuardTest : toute table à colonne de boutique doit y figurer. Distinct de
     * getBackfillTableSpecs() (objet différent : rattachement des lignes fk_store = 0).
     *
     * Exclusions vérifiées, volontairement absentes : `order_status_dol2shop` / `order_status_shop2dol` (leur `fk_shopify_store`
     * vaut toujours 1, valeur fixe de compatibilité, pas une référence de boutique) ; `webhook_events` (boutique désignée par
     * `shop_domain`) ; `collections`, `stock_queue`, `image_hashes`, `fulfillment_events`, `shipping`, `migrations` (aucune colonne
     * de boutique).
     *
     * @return array<int, array{table: string, mode: string, reason: string}> table sans préfixe, `purge`|`keep`, motif
     * @since  2.6.3
     */
    public static function getStoreScopedTableSpecs(): array
    {
        return array(
            array('table' => 'doli2shop_store_settings', 'mode' => 'purge', 'reason' => 'réglages par boutique'),
            array('table' => 'doli2shop_shipping_rules', 'mode' => 'purge', 'reason' => 'correspondances transporteurs (configuration)'),
            array('table' => 'doli2shop_payments', 'mode' => 'purge', 'reason' => 'correspondances moyens de paiement (configuration)'),
            array('table' => 'doli2shop_webhooks', 'mode' => 'purge', 'reason' => "inscriptions de webhooks (les jetons partent avec la boutique)"),
            array('table' => 'doli2shop_inventory', 'mode' => 'purge', 'reason' => "cache d'items d'inventaire, reconstruit par l'API"),
            array('table' => 'doli2shop_cleanup_guard', 'mode' => 'purge', 'reason' => 'compteur technique du plafond de nettoyages'),
            array('table' => 'doli2shop_order_import_failures', 'mode' => 'purge', 'reason' => "état de relance des imports de commandes"),
            array('table' => 'doli2shop_products', 'mode' => 'keep', 'reason' => 'lien Dolibarr/Shopify : purger crée des doublons pour les produits sans SKU'),
            array('table' => 'doli2shop_product_images', 'mode' => 'keep', 'reason' => "protège les fichiers du nettoyage des doublons d'images"),
            array('table' => 'doli2shop_orders', 'mode' => 'keep', 'reason' => 'historique commande Shopify/Dolibarr'),
            array('table' => 'doli2shop_refunds', 'mode' => 'keep', 'reason' => 'historique comptable et idempotence des remboursements (clé unique sans fk_store)'),
            array('table' => 'doli2shop_customers', 'mode' => 'keep', 'reason' => 'lien client Shopify/tiers'),
            array('table' => 'doli2shop_action_log', 'mode' => 'keep', 'reason' => 'journal (fk_store NULL = global)'),
            array('table' => 'doli2shop_expedition_repairs', 'mode' => 'keep', 'reason' => 'registre de traçabilité de la réparation des expéditions de kits (2.6.12) : aucune purge avec la boutique'),
        );
    }

    /**
     * Retourne toutes les boutiques de l'entité.
     *
     * @param  bool  $onlyActive Si true, filtre uniquement les boutiques actives
     * @return array             Tableau d'objets boutique (peut être vide)
     */
    public function getAll(bool $onlyActive = false): array
    {
        return $this->getAllOrNull($onlyActive) ?? array();
    }

    /**
     * Comme getAll(), mais distingue « aucune boutique » (tableau vide) de « lecture impossible »
     * (null sur erreur SQL). Une action destructrice ne doit jamais prendre une panne de lecture pour
     * une installation sans boutique.
     *
     * @param  bool       $onlyActive Si true, filtre uniquement les boutiques actives
     * @return array|null             Boutiques de l'entité (peut être vide), null si la requête échoue
     * @since  2.6.3
     */
    public function getAllOrNull(bool $onlyActive = false): ?array
    {
        $sql  = 'SELECT rowid, entity, label, shop_domain, access_token, api_key, api_secret,';
        $sql .= '       location_id, fk_categorie, fk_categorie_order, fk_categorie_invoice, fk_categorie_proposal,';
        $sql .= '       is_default, active, license_status, license_checked, serial_number,';
        $sql .= '       token_expires_at, refresh_token, token_reconnect_required, datec, tms';
        $sql .= ' FROM ' . MAIN_DB_PREFIX . 'doli2shop_stores';
        $sql .= ' WHERE entity = ' . (int) $this->entity;
        if ($onlyActive) {
            $sql .= ' AND active = 1';
        }
        $sql .= ' ORDER BY is_default DESC, label ASC';

        $result = $this->db->query($sql);
        if (!$result) {
            $this->log('getAll() - Erreur requête: ' . $this->db->lasterror(), LOG_ERR);
            return null;
        }

        $stores = array();
        while ($row = $this->db->fetch_object($result)) {
            $stores[] = $row;
        }
        return $stores;
    }

    /**
     * Retourne la boutique par défaut de l'entité (is_default=1).
     *
     * Story `doublon-is-default-boutiques-non-empeche` (AC3) : la migration
     * `update_2.6.0_2.6.0b.sql` (index unique `uk_doli2shop_stores_default_key`) empêche
     * désormais qu'une entity porte deux lignes `is_default=1` — mais reste une défense en
     * profondeur pour une installation restée en état incohérent AVANT cette migration. Une
     * seule requête, SANS `LIMIT 1` (il faut pouvoir compter les lignes réellement présentes) ;
     * si plus d'une ligne existe, l'anomalie est journalisée et la boutique au `rowid` le plus
     * petit est retournée (comportement inchangé pour l'appelant).
     *
     * ⚠️ Finding 3 (review 3 couches 2026-09-26) : pourquoi `MIN(rowid)` suffit ICI et n'a PAS
     * été aligné sur la règle de départage « shop_domain == constante DOLI2SHOP_STORE_HOSTNAME »
     * qu'applique désormais `update_2.6.0_2.6.0b.sql` — plutôt que de dupliquer cette même
     * requête `llx_const` dans ce chemin de lecture appelé à CHAQUE requête (contrairement à la
     * migration, exécutée une seule fois) :
     * - Après application de la migration, l'index unique garantit qu'il ne peut plus JAMAIS y
     *   avoir plus d'une ligne `is_default=1` par entity pour une écriture normale (`create()`/
     *   `update()` gèrent déjà la race sur cet index) — la branche `$rowCount > 1` ci-dessous
     *   n'est donc plus atteignable en fonctionnement normal APRÈS migration.
     * - Elle ne reste atteignable que sur une installation dont `update_2.6.0_2.6.0b.sql` n'a PAS
     *   encore tourné (mise à jour de fichiers sans réactivation du module) — un état transitoire
     *   qui se résout de lui-même dès la prochaine activation, et qui est de toute façon DÉJÀ
     *   celui qui existait avant cette story (aucune régression : `MIN(rowid)` est exactement le
     *   tie-break historique de `getDefault()`, inchangé sur ce cas précis).
     * - `getDefault()` alarme déjà l'admin (`LOG_WARNING`) dans ce cas : la story ne laisse donc
     *   jamais ce cas silencieux, elle documente seulement pourquoi le choix précis de LAQUELLE
     *   des deux lignes est retournée n'a pas besoin d'imiter la préférence de la migration.
     *
     * @return object|null Objet boutique par défaut, ou null si aucune
     */
    public function getDefault(): ?object
    {
        $this->lastDefaultFailed = false;
        $sql  = 'SELECT rowid, entity, label, shop_domain, access_token, api_key, api_secret,';
        $sql .= '       location_id, fk_categorie, fk_categorie_order, fk_categorie_invoice, fk_categorie_proposal,';
        $sql .= '       is_default, active, license_status, license_checked, serial_number,';
        $sql .= '       token_expires_at, refresh_token, token_reconnect_required, datec, tms';
        $sql .= ' FROM ' . MAIN_DB_PREFIX . 'doli2shop_stores';
        $sql .= ' WHERE entity = ' . (int) $this->entity;
        $sql .= ' AND is_default = 1';
        $sql .= ' ORDER BY rowid ASC';

        $result = $this->db->query($sql);
        if (!$result) {
            $this->lastDefaultFailed = true;
            $this->log('getDefault() - Erreur requête: ' . $this->db->lasterror(), LOG_ERR);
            return null;
        }

        // AC3 : détection défensive du doublon — num_rows() sur le résultat COMPLET (pas de
        // LIMIT ci-dessus), avant le fetch_object() qui suit et qui ne consomme que la 1ère ligne.
        $rowCount = (int) $this->db->num_rows($result);
        if ($rowCount > 1) {
            $this->log(
                'getDefault() - ANOMALIE : ' . $rowCount . ' lignes is_default=1 pour entity='
                . $this->entity . ' (la contrainte unique uk_doli2shop_stores_default_key aurait dû'
                . ' l\'empêcher — installation non migrée, ou état antérieur à la migration'
                . ' update_2.6.0_2.6.0b.sql) — retour de la boutique au rowid le plus petit',
                LOG_WARNING
            );
        }

        $row = $this->db->fetch_object($result);
        return $row ?: null;
    }

    /**
     * Retourne la boutique correspondant au shop_domain donné (filtrée par entity).
     *
     * Utilisée par le routage webhooks : recherche sur TOUS les statuts active/inactive
     * (un webhook légitime d'une boutique connue doit être traité même si inactive).
     *
     * @param  string      $domain Shop domain (ex: "mystore.myshopify.com")
     * @return object|null         Objet boutique ou null si aucune boutique ne correspond
     */
    public function getByShopDomain(string $domain): ?object
    {
        if (empty($domain)) {
            $this->log('getByShopDomain() - domain vide, retour null', LOG_DEBUG);
            return null;
        }

        // Les domaines Shopify sont en minuscules ; normaliser pour un match robuste
        $domain = strtolower(trim($domain));

        $sql  = 'SELECT rowid, entity, label, shop_domain, access_token, api_key, api_secret,';
        $sql .= '       location_id, fk_categorie, fk_categorie_order, fk_categorie_invoice, fk_categorie_proposal,';
        $sql .= '       is_default, active, license_status, license_checked, serial_number,';
        $sql .= '       token_expires_at, refresh_token, token_reconnect_required, datec, tms';
        $sql .= ' FROM ' . MAIN_DB_PREFIX . 'doli2shop_stores';
        $sql .= ' WHERE entity = ' . (int) $this->entity;
        $sql .= " AND LOWER(shop_domain) = '" . $this->db->escape($domain) . "'";
        $sql .= ' LIMIT 1';

        $result = $this->db->query($sql);
        if (!$result) {
            $this->log('getByShopDomain() - Erreur requête domain="' . $domain . '": ' . $this->db->lasterror(), LOG_ERR);
            return null;
        }

        $row = $this->db->fetch_object($result);
        $this->db->free($result);
        return $row ?: null;
    }

    /**
     * Classe un domaine de boutique reçu (X-Shopify-Shop-Domain) par rapport aux boutiques
     * CONFIGURÉES de l'entité — story webhooks-domaine-inconnu-rejete (2.6.3).
     *
     * Une boutique connue est une ligne de `llx_doli2shop_stores` de l'entité (comparaison
     * normalisée faite en PHP : casse, espaces, schéma, « / » finale) ; à défaut de TOUTE ligne
     * `stores` portant ce domaine, la constante historique DOLI2SHOP_STORE_HOSTNAME (décision D-B :
     * même si `stores` n'est pas vide ; routée vers la boutique PAR DÉFAUT, écart journalisé une
     * fois par instance de service). Tout autre domaine est inconnu : il n'y a PLUS de repli
     * général sur la boutique par défaut.
     *
     * Requête légère : jamais getAll() (qui charge jetons et secrets) ni countStores() (qui
     * renvoient vide/0 sur panne SQL — une panne se lirait comme « table vide » et ouvrirait le
     * chemin historique précisément pendant la panne).
     *
     * @param  string|null $shopDomain Valeur brute (non fiable)
     * @return array{status: string, rowid: int, reason: string}
     *         status = 'store' (rowid renseigné) | 'legacy_constant' | 'unknown' | 'error'
     *         reason = cause du statut, pour le journal ('invalid_format', 'empty', 'not_configured', ...)
     * @since  2.6.3
     */
    public function classifyShopDomain(?string $shopDomain): array
    {
        if ($shopDomain === null || trim($shopDomain) === '') {
            return array('status' => 'unknown', 'rowid' => 0, 'reason' => 'empty');
        }

        $normalized = doli2shopNormalizeShopDomain($shopDomain);
        if ($normalized === false) {
            // Aucune requête SQL avec cette valeur.
            return array('status' => 'unknown', 'rowid' => 0, 'reason' => 'invalid_format');
        }

        $sql  = 'SELECT rowid, shop_domain, is_default, active';
        $sql .= ' FROM ' . MAIN_DB_PREFIX . 'doli2shop_stores';
        $sql .= ' WHERE entity = ' . (int) $this->entity;
        $result = $this->db->query($sql);
        if (!$result) {
            $this->log('classifyShopDomain() - Erreur requête boutiques: ' . $this->db->lasterror(), LOG_ERR);
            return array('status' => 'error', 'rowid' => 0, 'reason' => 'store_lookup_failed');
        }

        $rowCount = 0;
        $matchedRowid = 0;
        while ($row = $this->db->fetch_object($result)) {
            $rowCount++;
            // Boutique inactive (active = 0) : domaine quand même « connu » (décision 7).
            if ($matchedRowid === 0 && doli2shopStripShopDomain($row->shop_domain) === $normalized) {
                $matchedRowid = (int) $row->rowid;
            }
        }
        $this->db->free($result);

        if ($matchedRowid > 0) {
            return array('status' => 'store', 'rowid' => $matchedRowid, 'reason' => 'store');
        }

        // Repli historique (décision D-B du mainteneur, 16/10/2026) : aucune ligne `stores` ne porte
        // ce domaine ET il est égal à la constante DOLI2SHOP_STORE_HOSTNAME normalisée (non vide) :
        // accepté sur le chemin historique (store = null), MÊME si `stores` n'est pas vide (une ligne
        // `stores` portant ce domaine, elle, reste prioritaire : voir plus haut). L'écart est journalisé
        // une fois par instance de service quand `stores` n'est pas vide.
        $legacyConstant = doli2shopStripShopDomain(getDolGlobalString('DOLI2SHOP_STORE_HOSTNAME', ''));
        if ($legacyConstant !== '' && $legacyConstant === $normalized) {
            if ($rowCount > 0 && !$this->legacyMismatchLogged) {
                $this->legacyMismatchLogged = true;
                $this->log('classifyShopDomain() - domaine accepté via la constante DOLI2SHOP_STORE_HOSTNAME alors que ' . $rowCount . ' boutique(s) sont enregistrées sans ce domaine (chemin historique) : "' . $normalized . '"', LOG_WARNING);
            }
            // D-B : routage vers la BOUTIQUE PAR DÉFAUT (comme l'ancien repli) pour que le gate de
            // licence et fk_store s'appliquent ; aucune boutique par défaut = store null (chemin
            // historique) ; panne SQL de getDefault() = error (jamais lue comme « aucune »).
            $historical = $this->resolveHistoricalStore();
            if ($historical['status'] === 'error') {
                return array('status' => 'error', 'rowid' => 0, 'reason' => 'store_lookup_failed');
            }
            $this->historicalStore = $historical['store'];
            return array('status' => 'legacy_constant', 'rowid' => 0, 'reason' => 'legacy_constant');
        }

        return array('status' => 'unknown', 'rowid' => 0, 'reason' => 'not_configured');
    }

    /**
     * Chemin HISTORIQUE (décisions D-A et D-B du mainteneur, 16/10/2026) : boutique par défaut de
     * l'entité si elle existe (le gate de licence et fk_store s'appliquent alors), sinon `null`
     * (chemin entité/constantes). Une panne SQL de getDefault() donne `error` — jamais lue comme
     * « pas de boutique par défaut ».
     *
     * @return array{status: string, store: ?object, reason: string}
     *         status = 'legacy_constant' (store = boutique par défaut ou null) | 'error'
     * @since  2.6.3
     */
    public function resolveHistoricalStore(): array
    {
        $store = $this->getDefault();
        if ($store === null && $this->lastDefaultFailed) {
            return array('status' => 'error', 'store' => null, 'reason' => 'store_lookup_failed');
        }
        return array(
            'status' => 'legacy_constant',
            'store' => $store,
            'reason' => ($store !== null) ? 'historical_default_store' : 'historical_no_default_store',
        );
    }

    /**
     * Résout la boutique d'un webhook entrant (entrée ET traitement).
     *
     * Remplace resolveStoreForRouting() : plus de repli sur la boutique par défaut, plus de
     * « null = chemin historique » pour un domaine inconnu.
     *
     * @param  string|null $shopDomain Valeur brute de X-Shopify-Shop-Domain
     * @return array{status: string, store: ?object, reason: string}
     *         status = 'store' (store = ligne complète) | 'legacy_constant' (store = null,
     *         chemin entité/constantes) | 'unknown' | 'error' (panne SQL, retentable)
     * @since  2.6.3
     */
    public function resolveStoreForWebhook(?string $shopDomain): array
    {
        $classification = $this->classifyShopDomain($shopDomain);

        if ($classification['status'] === 'store') {
            $store = $this->fetch((int) $classification['rowid']);
            if ($store === null) {
                // fetch() échoué (panne) = error ; ligne supprimée entre-temps = unknown.
                if ($this->lastFetchFailed) {
                    return array('status' => 'error', 'store' => null, 'reason' => 'store_lookup_failed');
                }
                return array('status' => 'unknown', 'store' => null, 'reason' => 'not_configured');
            }
            return array('status' => 'store', 'store' => $store, 'reason' => 'store');
        }

        return array(
            'status' => $classification['status'],
            // legacy_constant (D-B) : boutique par défaut de l'entité, ou null s'il n'y en a pas
            'store' => ($classification['status'] === 'legacy_constant') ? $this->historicalStore : null,
            'reason' => $classification['reason'],
        );
    }

    /**
     * Compte le nombre de boutiques de l'entité.
     *
     * @return int Nombre de boutiques (0 si aucune ou erreur)
     */
    public function countStores(): int
    {
        $sql  = 'SELECT COUNT(*) as nb';
        $sql .= ' FROM ' . MAIN_DB_PREFIX . 'doli2shop_stores';
        $sql .= ' WHERE entity = ' . (int) $this->entity;

        $result = $this->db->query($sql);
        if (!$result) {
            $this->log('countStores() - Erreur requête: ' . $this->db->lasterror(), LOG_ERR);
            return 0;
        }

        $row = $this->db->fetch_object($result);
        return (int) ($row->nb ?? 0);
    }

    /**
     * Compte le nombre TOTAL de boutiques déclarées (actives ou non) de l'entité, en distinguant
     * EXPLICITEMENT « aucune boutique » (retour 0) d'une erreur SQL (retour null) — contrairement
     * à getAll()/countStores() qui renvoient tous les deux un résultat "vide" (tableau vide / 0)
     * dans les deux cas. Utilisée par ShopifyStockTrigger pour ne JAMAIS retomber sur le chemin
     * legacy global sur une erreur SQL indéterminée (Story 52-1 review passe 2, MEDIUM-1).
     *
     * @return int|null Nombre de boutiques (>= 0) sur succès, null si erreur SQL. L'appelant ne
     *                   doit JAMAIS interpréter null comme "0 boutique" (pas de fallback legacy).
     */
    public function countAllOrNull(): ?int
    {
        $sql  = 'SELECT COUNT(*) as nb';
        $sql .= ' FROM ' . MAIN_DB_PREFIX . 'doli2shop_stores';
        $sql .= ' WHERE entity = ' . (int) $this->entity;

        $result = $this->db->query($sql);
        if (!$result) {
            $this->log('countAllOrNull() - Erreur requête: ' . $this->db->lasterror(), LOG_ERR);
            return null;
        }

        $row = $this->db->fetch_object($result);
        return (int) ($row->nb ?? 0);
    }

    // =========================================================================
    // LICENCE PAR BOUTIQUE (Story 47-6)
    // =========================================================================

    /**
     * Met à jour le statut de licence d'une boutique et horodate la vérification.
     *
     * Valeurs autorisées pour $status : 'valid', 'invalid', 'unknown'.
     * Toute autre valeur est normalisée à 'unknown'.
     *
     * @param  int    $storeId Rowid de la boutique
     * @param  string $status  Nouveau statut licence ('valid'|'invalid'|'unknown')
     * @return int             1 si OK, 0 si boutique non trouvée/hors entité, -1 en cas d'erreur (SQL ou COMMIT refusé)
     */
    public function setLicenseStatus(int $storeId, string $status): int
    {
        $allowed = ['valid', 'invalid', 'unknown'];
        $safeStatus = in_array($status, $allowed, true) ? $status : 'unknown';

        $this->db->begin();

        $sql  = 'UPDATE ' . MAIN_DB_PREFIX . 'doli2shop_stores';
        $sql .= " SET license_status = '" . $this->db->escape($safeStatus) . "'";
        $sql .= ', license_checked = NOW()';
        $sql .= ' WHERE rowid = ' . (int) $storeId;
        $sql .= ' AND entity = ' . (int) $this->entity;

        $result = $this->db->query($sql);
        if (!$result) {
            $this->db->rollback();
            $this->log('setLicenseStatus() - Erreur UPDATE rowid=' . $storeId . ': ' . $this->db->lasterror(), LOG_ERR);
            return -1;
        }

        $affected = $this->db->affected_rows($result);
        if (!($this->db->commit() > 0)) {
            // Le cœur ne remet pas le compteur à 0 sur un COMMIT en échec : rollback obligatoire, APRÈS la lecture de la cause
            // (le rollback est une requête et écrase lasterror()).
            $commitError = $this->db->lasterror();
            $this->db->rollback();
            $this->log('setLicenseStatus() - COMMIT refusé rowid=' . $storeId . ' : ' . $commitError, LOG_ERR);
            return -1;
        }

        if ($affected <= 0) {
            $this->log('setLicenseStatus() - Boutique rowid=' . $storeId . ' non trouvée ou hors entité', LOG_DEBUG);
            return 0;
        }

        $this->log('setLicenseStatus() - Statut licence rowid=' . $storeId . ' mis à jour → ' . $safeStatus, LOG_DEBUG);
        return 1;
    }

    /**
     * Positionne/lève le drapeau "reconnexion Shopify requise" d'une boutique (Story 51-1).
     *
     * Champ DÉDIÉ explicite (distinct de license_status, sémantique différente) : positionné
     * à 1 quand le refresh automatique du token OAuth échoue DÉFINITIVEMENT (401 persistant
     * après retry en T5, ou échec de persistance après consommation du refresh token
     * usage-unique en T4). Remis à 0 automatiquement dès qu'un refresh réussit.
     *
     * N'A JAMAIS pour effet de désactiver la boutique (invariant Epic 47 : la boutique par
     * défaut n'est jamais bloquée automatiquement) — signal purement informatif pour l'admin.
     *
     * @param  int  $storeId  Rowid de la boutique
     * @param  bool $required true = reconnexion requise, false = résolu (reset après refresh OK)
     * @return int             Forward direct de update() (Story 58-3) : 1 = OK, 0 = no-op
     *                         légitime, -1 = erreur SQL, -2 = boutique non trouvée/hors entité.
     *                         Best-effort : la valeur de retour n'est volontairement pas
     *                         exploitée par l'appelant (cf. shopifyapi.class.php).
     * @since  2.4.1
     */
    public function setReconnectRequired(int $storeId, bool $required): int
    {
        return $this->update($storeId, ['token_reconnect_required' => $required]);
    }

    /**
     * Enregistre le numéro de série DoliStore pour une boutique.
     *
     * Valide le format SI-YYYY-XXXX-XXXX avant toute écriture.
     * Le serial N'EST JAMAIS loggué (donnée sensible).
     *
     * @param  int    $storeId Rowid de la boutique
     * @param  string $serial  Numéro de série (format SI-YYYY-[A-Z0-9]{4}-[A-Z0-9]{4})
     * @return int             1 si OK, 0 si boutique non trouvée/hors entité, -1 en cas d'erreur (SQL ou COMMIT refusé)
     * @since  2.4.0
     */
    public function setSerialNumber(int $storeId, string $serial): int
    {
        // Validation stricte du format SI-YYYY-XXXX-XXXX
        if (!preg_match('/^SI-\d{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $serial)) {
            $this->log('setSerialNumber() - Format invalide pour rowid=' . $storeId, LOG_WARNING);
            return -1;
        }

        // Contrainte longueur + escape (serial jamais dans les logs)
        $escapedSerial = $this->db->escape(substr($serial, 0, 50));

        $this->db->begin();

        $sql  = 'UPDATE ' . MAIN_DB_PREFIX . 'doli2shop_stores';
        $sql .= " SET serial_number = '" . $escapedSerial . "'";
        $sql .= ' WHERE rowid = ' . (int) $storeId;
        $sql .= ' AND entity = ' . (int) $this->entity;

        $result = $this->db->query($sql);
        if (!$result) {
            $this->db->rollback();
            $this->log('setSerialNumber() - Erreur UPDATE rowid=' . $storeId . ': ' . $this->db->lasterror(), LOG_ERR);
            return -1;
        }

        $affected = $this->db->affected_rows($result);
        if (!($this->db->commit() > 0)) {
            // Le cœur ne remet pas le compteur à 0 sur un COMMIT en échec : rollback obligatoire, APRÈS la lecture de la cause
            // (le rollback est une requête et écrase lasterror()).
            $commitError = $this->db->lasterror();
            $this->db->rollback();
            $this->log('setSerialNumber() - COMMIT refusé rowid=' . $storeId . ' : ' . $commitError, LOG_ERR);
            return -1;
        }

        if ($affected <= 0) {
            $this->log('setSerialNumber() - Boutique rowid=' . $storeId . ' non trouvée ou hors entité', LOG_DEBUG);
            return 0;
        }

        $this->log('setSerialNumber() - Numéro de série enregistré pour rowid=' . $storeId, LOG_DEBUG);
        return 1;
    }

    // =========================================================================
    // SEEDING boutique par défaut
    // =========================================================================

    /**
     * Crée la boutique par défaut depuis les constantes DOLI2SHOP_* si aucune boutique n'existe.
     *
     * Idempotent : si au moins une boutique existe pour l'entité, ne fait rien (return 0).
     * Si les constantes DOLI2SHOP_STORE_HOSTNAME et DOLI2SHOP_ACCESS_TOKEN sont vides,
     * ne crée pas de boutique (install fraîche sans configuration — return 0 sans erreur).
     *
     * @return int 1 si une boutique par défaut a été créée, 0 si no-op, -1 si erreur
     */
    public function ensureDefaultStore(): int
    {
        // Idempotence : ne rien faire si au moins une boutique existe déjà
        if ($this->countStores() > 0) {
            $this->log('ensureDefaultStore() - Boutiques déjà présentes (entity=' . $this->entity . '), pas de seeding', LOG_DEBUG);
            return 0;
        }

        // Lecture des constantes de connexion (jamais loggées)
        $shopHostname = getDolGlobalString('DOLI2SHOP_STORE_HOSTNAME');
        $accessToken  = getDolGlobalString('DOLI2SHOP_ACCESS_TOKEN');

        // Sans hostname ET access_token, pas de seeding (install fraîche non configurée)
        if (empty($shopHostname) || empty($accessToken)) {
            $this->log('ensureDefaultStore() - Constantes DOLI2SHOP_STORE_HOSTNAME/DOLI2SHOP_ACCESS_TOKEN absentes, pas de seeding', LOG_DEBUG);
            return 0;
        }

        $apiKey      = getDolGlobalString('DOLI2SHOP_API_KEY');
        $apiSecret   = getDolGlobalString('DOLI2SHOP_API_SECRET_KEY');
        $locationId  = getDolGlobalString('DOLI2SHOP_LOCATION_ID');
        $fkCategorie = getDolGlobalString('DOLI2SHOP_DOLIBARR_PROCATE');

        $data = array(
            'label'        => 'Boutique par défaut',
            'shop_domain'  => $shopHostname,
            'access_token' => $accessToken,
            'api_key'      => $apiKey,
            'api_secret'   => $apiSecret,
            'location_id'  => $locationId ?: null,
            'fk_categorie' => $fkCategorie ? (int) $fkCategorie : null,
            'is_default'   => 1,
            'active'       => 1,
        );

        $dolibarrStoreId = $this->create($data);
        if ($dolibarrStoreId <= 0) {
            // Story doublon-is-default-boutiques-non-empeche (Validate 2026-09-23, point 3) :
            // countStores()===0 puis create() n'est PAS atomique — une AUTRE requête concurrente
            // déclenchant elle aussi l'init du module sur la MÊME entity (double chargement de
            // page, cron + admin en parallèle) peut avoir créé la boutique par défaut entre notre
            // countStores() et notre create() (l'INSERT échoue alors sur shop_domain identique —
            // uk_doli2shop_stores_domain — ou, plus rarement selon l'ordre de vérification
            // MySQL/MariaDB, sur is_default identique — uk_doli2shop_stores_default_key). Ce n'est
            // PAS un échec réel : on relit l'état AVANT d'alarmer, au lieu de faire confiance à ce
            // seul retour.
            if ($this->countStores() > 0) {
                $this->log(
                    'ensureDefaultStore() - Race TOCTOU détectée (entity=' . $this->entity . ') :'
                    . ' une autre requête concurrente a déjà créé la boutique par défaut entre-temps'
                    . ' — no-op',
                    LOG_INFO
                );
                return 0;
            }
            $this->log('ensureDefaultStore() - Échec création boutique par défaut (entity=' . $this->entity . ')', LOG_ERR);
            return -1;
        }

        $this->log('ensureDefaultStore() - Boutique par défaut créée rowid=' . $dolibarrStoreId . ' (entity=' . $this->entity . ')', LOG_INFO);

        // Epic 47, Story 47-5 : les catégories sont déjà gérées par create() → StoreService::create()
        // appelle ensureStoreCategories() en interne (non bloquant).
        // Note : pour la boutique par défaut dont fk_categorie = PROCATE, le tag produit est
        // intentionnellement skippé (rétrocompat mono-boutique — AC #5/#6).

        return 1;
    }

    // =========================================================================
    // PURGE DES CONSTANTES PAR BOUTIQUE ORPHELINES (2.6.3)
    // =========================================================================

    /** Nombre maximal de rowid orphelins traités par appel (reste rejouable à la réactivation suivante). */
    public const ORPHAN_CONSTANTS_PURGE_CAP = 50;

    /**
     * Noms exacts des constantes par boutique d'un rowid (registre, groupe `all`). Point d'extension : surchargeable par une
     * sous-classe de test (le registre lève sur un paquet incomplet, ce que rien ne reproduit naturellement dans un test).
     *
     * @param  int $dolibarrStoreId Rowid (> 0)
     * @return string[]
     * @throws \Throwable Paquet incomplet (chargement de la classe d'API impossible)
     * @since  2.6.3
     */
    protected function getScopedConstantNamesForStore(int $dolibarrStoreId): array
    {
        return doli2shopStoreScopedConstantNames($dolibarrStoreId, 'all');
    }

    /**
     * Purge les constantes par boutique des boutiques DÉJÀ supprimées avant le correctif de `delete()` (story
     * suppression-boutique-residus-constantes-oauth) : leurs noms suffixés `_<rowid>` sont restés dans llx_const.
     *
     * Un orphelin = un nom de llx_const de l'entité courante qui se termine par `_<N>` (N >= 1, sans zéro initial) ET appartient
     * EXACTEMENT au groupe `all` du registre pour ce N (le registre est la seule liste des familles : aucune base n'est écrite
     * ici), alors que N est absent de llx_doli2shop_stores (toutes entités, actif ou non, par défaut ou non : un rowid présent
     * est vivant). Suppression uniquement par `doli2shopClearStoreScopedConstants()` (noms exacts, entité courante).
     *
     * Fail closed : boutique par défaut illisible, lecture de llx_const ou de llx_doli2shop_stores en erreur, registre
     * indisponible, ensemble des boutiques vide => rien n'est supprimé, `skipped` dit pourquoi. llx_const est lue AVANT les
     * boutiques : une boutique créée entre les deux lectures est vue vivante. Au plus ORPHAN_CONSTANTS_PURGE_CAP rowid par appel
     * (les plus petits d'abord). À appeler APRÈS ensureDefaultStore() (invariant Epic 47). Idempotente. Jamais de valeur au journal.
     *
     * @return array{skipped:?string,orphanStoreIds:int[],capped:bool,failed:string[]}
     * @since  2.6.3
     */
    public function purgeOrphanStoreScopedConstants(): array
    {
        $report = array('skipped' => null, 'orphanStoreIds' => array(), 'capped' => false, 'failed' => array());
        $entity = (int) $this->entity;

        if ($this->getDefault() === null) {
            // L'erreur SQL éventuelle est déjà journalisée par getDefault() ; une absence n'est pas une anomalie ici.
            $report['skipped'] = 'no_default_store';
            $this->log('purgeOrphanStoreScopedConstants() - pas de boutique par défaut lisible (entity=' . $entity . '), purge ignorée', LOG_DEBUG);
            return $report;
        }

        // (1) Lecture seule des noms de l'entité courante. Le LIKE n'est permis qu'ici, jamais pour supprimer.
        $resultConst = $this->db->query('SELECT name FROM ' . MAIN_DB_PREFIX . "const WHERE entity = " . $entity . " AND name LIKE 'DOLI2SHOP%'");
        if (!$resultConst) {
            $report['skipped'] = 'const_read_failed';
            $this->log('purgeOrphanStoreScopedConstants() - lecture de la table des constantes impossible (entity=' . $entity . '), purge ignorée : ' . $this->db->lasterror(), LOG_WARNING);
            return $report;
        }
        $constNames = array();
        while ($constRow = $this->db->fetch_object($resultConst)) {
            $constNames[] = (string) $constRow->name;
        }
        $this->db->free($resultConst);

        // (2) Candidats : suffixe `_<N>` (N >= 1, sans zéro initial, 10 chiffres au plus) ET appartenance exacte au registre.
        $candidateStoreIds = array();
        $registryNamesByStoreId = array();
        foreach ($constNames as $constName) {
            if (preg_match('/_([1-9][0-9]{0,9})$/', $constName, $suffixParts) !== 1) {
                continue;
            }
            $candidateStoreId = (int) $suffixParts[1];
            try {
                if (!isset($registryNamesByStoreId[$candidateStoreId])) {
                    $registryNamesByStoreId[$candidateStoreId] = $this->getScopedConstantNamesForStore($candidateStoreId);
                }
            } catch (\Throwable $e) {
                $report['skipped'] = 'registry_unavailable';
                $this->log('purgeOrphanStoreScopedConstants() - registre des constantes par boutique indisponible, purge ignorée (' . get_class($e) . ')', LOG_WARNING);
                return $report;
            }
            if (in_array($constName, $registryNamesByStoreId[$candidateStoreId], true)) {
                $candidateStoreIds[$candidateStoreId] = true;
            }
        }
        if ($candidateStoreIds === array()) {
            return $report;
        }

        // (3) PUIS les boutiques présentes. AUCUN filtre d'entité, exception volontaire et dans le sens prudent : un rowid
        // présent dans une autre entité est vivant, ses constantes de l'entité courante ne sont jamais purgées.
        $resultStores = $this->db->query('SELECT rowid FROM ' . MAIN_DB_PREFIX . 'doli2shop_stores');
        if (!$resultStores) {
            $report['skipped'] = 'stores_read_failed';
            $this->log('purgeOrphanStoreScopedConstants() - lecture des boutiques impossible, purge ignorée : ' . $this->db->lasterror(), LOG_WARNING);
            return $report;
        }
        $liveStoreIds = array();
        while ($storeRow = $this->db->fetch_object($resultStores)) {
            $liveStoreIds[(int) $storeRow->rowid] = true;
        }
        $this->db->free($resultStores);
        if ($liveStoreIds === array()) {
            $report['skipped'] = 'no_store';
            return $report;
        }

        // (4) Orphelins = candidats absents des boutiques, les plus petits d'abord, bornés.
        $orphanStoreIds = array_values(array_filter(array_keys($candidateStoreIds), function (int $candidateStoreId) use ($liveStoreIds): bool {
            return !isset($liveStoreIds[$candidateStoreId]);
        }));
        sort($orphanStoreIds);
        if (count($orphanStoreIds) > self::ORPHAN_CONSTANTS_PURGE_CAP) {
            $orphanStoreIds = array_slice($orphanStoreIds, 0, self::ORPHAN_CONSTANTS_PURGE_CAP);
            $report['capped'] = true;
        }
        $report['orphanStoreIds'] = $orphanStoreIds;

        foreach ($orphanStoreIds as $orphanStoreId) {
            $report['failed'] = array_merge($report['failed'], doli2shopClearStoreScopedConstants($this->db, $orphanStoreId, $entity));
        }

        // (5) Journal : rowid et noms seulement, jamais une valeur. Le compte est celui des TENTATIVES.
        if ($orphanStoreIds !== array()) {
            $this->log(
                'purgeOrphanStoreScopedConstants() - tentative de purge des constantes de ' . count($orphanStoreIds) . ' boutique(s) supprimée(s) (rowid : '
                . implode(', ', $orphanStoreIds) . ', entity=' . $entity . ')' . ($report['capped'] ? ', borne atteinte : le reste à la réactivation suivante' : ''),
                LOG_INFO
            );
        }
        if ($report['failed'] !== array()) {
            $this->log('purgeOrphanStoreScopedConstants() - ' . count($report['failed']) . ' constante(s) non supprimée(s) : ' . implode(', ', $report['failed']), LOG_WARNING);
        }

        return $report;
    }

    // =========================================================================
    // BACKFILL fk_store (Epic 47-2)
    // =========================================================================

    /**
     * Backfille la colonne fk_store sur la table llx_doli2shop_webhooks.
     *
     * Assigne tous les webhooks de l'entité courante ayant fk_store = 0
     * à la boutique par défaut de l'entité.
     *
     * Idempotent : ne touche que les lignes où fk_store = 0.
     * No-op si aucune boutique par défaut n'existe pour l'entité.
     *
     * NOTE : Cette méthode doit être appelée APRÈS ensureDefaultStore() dans
     * modDoli2Shop::init(), car la migration SQL tourne avant le seeding.
     *
     * @return int Nombre de lignes mises à jour (0 si no-op), -1 en cas d'erreur
     * @since 2.3.5
     */
    public function backfillWebhooksStore(): int
    {
        $defaultStore = $this->getDefault();
        if ($defaultStore === null) {
            $this->log('backfillWebhooksStore() - Pas de boutique par défaut pour entity=' . $this->entity . ', backfill ignoré', LOG_DEBUG);
            return 0;
        }

        $defaultRowid = (int) ($defaultStore->rowid ?? 0);
        if ($defaultRowid <= 0) {
            $this->log('backfillWebhooksStore() - Boutique par défaut sans rowid valide (entity=' . $this->entity . '), backfill ignoré', LOG_WARNING);
            return 0;
        }

        $entity = (int) $this->entity;

        $sql  = 'UPDATE ' . MAIN_DB_PREFIX . 'doli2shop_webhooks';
        $sql .= ' SET fk_store = ' . $defaultRowid;
        $sql .= ' WHERE entity = ' . $entity;
        $sql .= ' AND fk_store = 0';

        $result = $this->db->query($sql);
        if (!$result) {
            $this->log('backfillWebhooksStore() - Erreur UPDATE webhooks: ' . $this->db->lasterror(), LOG_ERR);
            return -1;
        }

        $updated = (int) $this->db->affected_rows($result);

        $this->log(
            'backfillWebhooksStore() - Backfill webhooks terminé entity=' . $entity
            . ' fk_store=' . $defaultRowid
            . ' lignes mises à jour=' . $updated,
            $updated > 0 ? LOG_INFO : LOG_DEBUG
        );

        return $updated;
    }

    /**
     * Complète la config de la boutique par DÉFAUT existante depuis les constantes globales.
     *
     * Les installations qui ont seedé la boutique par défaut AVANT que la liaison catégorie /
     * entrepôt soit gérée (ou avec la constante encore vide au moment du seed) gardent une
     * boutique par défaut dont fk_categorie / location_id sont NULL — jamais re-remplis car
     * ensureDefaultStore() est idempotent (no-op dès qu'une boutique existe). C'est le symptôme
     * « catégorie produit non liée » signalé après migration (Story 48-3).
     *
     * Rattrape ces champs SANS JAMAIS écraser une valeur déjà renseignée :
     * - fk_categorie <- DOLI2SHOP_DOLIBARR_PROCATE (si store.fk_categorie vide et constante définie)
     * - location_id  <- DOLI2SHOP_LOCATION_ID      (si store.location_id vide et constante définie)
     *
     * Idempotent : ne met à jour que les champs vides → no-op aux init() suivants.
     * No-op si aucune boutique par défaut.
     *
     * @return int 1 si la boutique par défaut a été complétée, 0 si rien à faire, -1 en cas d'erreur
     * @since 2.3.6
     */
    public function backfillDefaultStoreConfig(): int
    {
        $defaultStore = $this->getDefault();
        if ($defaultStore === null) {
            $this->log('backfillDefaultStoreConfig() - Pas de boutique par défaut (entity=' . $this->entity . '), no-op', LOG_DEBUG);
            return 0;
        }

        $defaultRowid = (int) ($defaultStore->rowid ?? 0);
        if ($defaultRowid <= 0) {
            $this->log('backfillDefaultStoreConfig() - Boutique par défaut sans rowid valide (entity=' . $this->entity . '), no-op', LOG_WARNING);
            return 0;
        }

        $patch = array();

        // fk_categorie (catégorie produit) <- PROCATE, uniquement si non déjà renseigné
        if (empty($defaultStore->fk_categorie)) {
            $procate = getDolGlobalString('DOLI2SHOP_DOLIBARR_PROCATE');
            if (!empty($procate)) {
                $patch['fk_categorie'] = (int) $procate;
            }
        }

        // location_id (entrepôt Shopify) <- LOCATION_ID, uniquement si non déjà renseigné
        if (empty($defaultStore->location_id)) {
            $locationId = getDolGlobalString('DOLI2SHOP_LOCATION_ID');
            if (!empty($locationId)) {
                $patch['location_id'] = $locationId;
            }
        }

        if (empty($patch)) {
            $this->log('backfillDefaultStoreConfig() - Boutique par défaut déjà complète ou constantes absentes (entity=' . $this->entity . '), no-op', LOG_DEBUG);
            return 0;
        }

        if ($this->update($defaultRowid, $patch) < 0) {
            $this->log('backfillDefaultStoreConfig() - Échec mise à jour boutique par défaut #' . $defaultRowid, LOG_ERR);
            return -1;
        }

        $this->log('backfillDefaultStoreConfig() - Boutique par défaut #' . $defaultRowid . ' complétée (' . implode(', ', array_keys($patch)) . ')', LOG_INFO);
        return 1;
    }

    /**
     * Backfille la colonne fk_store sur les tables techniques de mapping.
     *
     * Met à jour toutes les lignes de l'entité courante ayant fk_store = 0
     * en les assignant à la boutique par défaut de l'entité.
     *
     * Idempotent : ne touche que les lignes où fk_store = 0 (filtre explicit).
     *
     * ⚠️ Transaction : chaque table a SA transaction (begin/commit/rollback). DoliDB::rollback()
     * ne fait que DÉCRÉMENTER le compteur si une transaction englobante est ouverte
     * (DoliDB.class.php ~268-274) : rien n'est alors annulé. L'appelant doit donc l'appeler HORS
     * transaction (cas actuel : modDoli2Shop::init() après _init()).
     * No-op si aucune boutique par défaut n'existe pour l'entité.
     *
     * Tables concernées : llx_doli2shop_products, llx_doli2shop_orders,
     * llx_doli2shop_inventory, llx_doli2shop_shipping_rules, llx_doli2shop_payments (Story 48-4).
     *
     * @return int Nombre total de lignes mises à jour (0 si no-op), -1 en cas d'erreur
     */
    public function backfillTechnicalTables(): int
    {
        $defaultStore = $this->getDefault();
        if ($defaultStore === null) {
            $this->log('backfillTechnicalTables() - Pas de boutique par défaut pour entity=' . $this->entity . ', backfill ignoré', LOG_DEBUG);
            return 0;
        }

        $defaultRowid = (int) ($defaultStore->rowid ?? 0);
        if ($defaultRowid <= 0) {
            // Garde défensive : une boutique par défaut sans rowid valide ne doit JAMAIS
            // servir de cible de backfill (sinon fk_store resterait à 0 → idempotence rompue,
            // backfill rejoué en boucle à chaque init()).
            $this->log('backfillTechnicalTables() - Boutique par défaut sans rowid valide (entity=' . $this->entity . '), backfill ignoré', LOG_WARNING);
            return 0;
        }

        $entity = (int) $this->entity;

        $this->lastBackfillReport = array('tables' => array(), 'errors' => 0, 'conflicts' => 0, 'skipped' => 0);

        $totalChanged = 0;
        $specs = self::getBackfillTableSpecs();

        // Hotfix 2.6.2 : UNE transaction par table. L'ancienne transaction unique faisait annuler les
        // quatre premières tables par l'échec de la dernière (payments) — et l'échec se rejouait à
        // chaque init(). Une table en échec est journalisée et comptée, les autres restent commitées.
        foreach ($specs as $name => $spec) {
            $tableReport = $this->backfillOneTable($name, $spec, $entity, $defaultRowid);
            $this->lastBackfillReport['tables'][$name] = $tableReport;
            if ($tableReport['error']) {
                $this->lastBackfillReport['errors']++;
                continue;
            }
            $totalChanged += $tableReport['updated'] + $tableReport['deleted'];
            $this->lastBackfillReport['conflicts'] += $tableReport['conflicts'];
            $this->lastBackfillReport['skipped'] += $tableReport['skipped'];
        }

        $this->log(
            'backfillTechnicalTables() - Backfill terminé entity=' . $entity
            . ' fk_store=' . $defaultRowid
            . ' lignes modifiées=' . $totalChanged
            . ' tables en échec=' . $this->lastBackfillReport['errors']
            . ' conflits=' . $this->lastBackfillReport['conflicts']
            . ' ignorées (homologue déjà rattaché)=' . $this->lastBackfillReport['skipped'],
            ($totalChanged > 0 || $this->lastBackfillReport['errors'] > 0) ? LOG_INFO : LOG_DEBUG
        );

        // -1 seulement si AUCUNE table n'a pu être traitée ; un échec partiel se lit dans le rapport.
        if ($this->lastBackfillReport['errors'] >= count($specs)) {
            return -1;
        }

        return $totalChanged;
    }

    /**
     * Rapport du DERNIER backfillTechnicalTables() : par table `updated`, `deleted`, `skipped`,
     * `conflicts`, `error` ; plus les totaux `errors`, `conflicts`, `skipped`.
     *
     * @return array{tables: array<string, array<string, mixed>>, errors: int, conflicts: int, skipped: int}
     */
    public function getLastBackfillReport(): array
    {
        return $this->lastBackfillReport;
    }

    /**
     * Définition des 5 tables rattachées par le backfill : `key` = condition de jointure sur les
     * colonnes de la clé unique SANS fk_store (a = ligne orpheline fk_store=0, h = homologue déjà
     * rattaché). Index réels relevés dans sql/ (information_schema.STATISTICS, MySQL ET MariaDB) :
     * products (fk_product, entity, fk_product_parent[_key], fk_store) ; orders (fk_commande, fk_store)
     * ET (shopifyOrderId, fk_store) ; inventory (shopify_inventory_item_id, entity, fk_store) ;
     * shipping_rules (entity, fk_store, rule_type, shopify_pattern) ; payments (shopify_payment_method,
     * entity, fk_store). `mode` = colonne comparée avant de supprimer une orpheline redondante
     * (null = jamais de suppression : on ne fait que ne pas la rattacher). `label` = colonnes de clé
     * lisibles pour le journal.
     *
     * @return array<string, array{table: string, key: string, mode: ?string, label: string[]}>
     */
    public static function getBackfillTableSpecs(): array
    {
        return array(
            'products' => array(
                'table' => 'doli2shop_products',
                // COALESCE : même sémantique que la colonne générée fk_product_parent_key
                // (NULL = produit simple), sans dépendre de sa présence sur une base ancienne.
                'key'   => 'h.fk_product = a.fk_product AND h.entity = a.entity'
                    . ' AND COALESCE(h.fk_product_parent, 0) = COALESCE(a.fk_product_parent, 0)',
                'mode'  => null,
                'label' => array('fk_product', 'fk_product_parent'),
            ),
            'orders' => array(
                'table' => 'doli2shop_orders',
                'key'   => '(h.fk_commande = a.fk_commande OR h.shopifyOrderId = a.shopifyOrderId)',
                'mode'  => null,
                'label' => array('fk_commande', 'shopifyOrderId'),
            ),
            'inventory' => array(
                'table' => 'doli2shop_inventory',
                'key'   => 'h.shopify_inventory_item_id = a.shopify_inventory_item_id AND h.entity = a.entity',
                'mode'  => null,
                'label' => array('shopify_inventory_item_id'),
            ),
            'shipping_rules' => array(
                'table' => 'doli2shop_shipping_rules',
                'key'   => 'h.entity = a.entity AND h.rule_type = a.rule_type AND h.shopify_pattern = a.shopify_pattern',
                'mode'  => 'dol_shipping_method_id',
                // Toutes les colonnes de contenu (hors clé, entity, fk_store, rowid, tms) : comparées avec <=>
                'content' => array('dol_shipping_method_id', 'delivery_days', 'active'),
                'label' => array('rule_type', 'shopify_pattern'),
            ),
            'payments' => array(
                'table' => 'doli2shop_payments',
                'key'   => 'h.shopify_payment_method = a.shopify_payment_method AND h.entity = a.entity',
                'mode'  => 'dolibarr_payment_id',
                'content' => array('dolibarr_payment_id', 'active'),
                'label' => array('shopify_payment_method'),
            ),
        );
    }

    /**
     * Rattache à la boutique par défaut les lignes fk_store=0 d'UNE table, dans SA transaction.
     *
     * Pourquoi pas un UPDATE nu : une orpheline (clé, fk_store=0) coexistant avec son homologue
     * (clé, fk_store=<défaut>) violerait la clé unique (« Duplicate entry 'card-1-1' »). Anti-jointure
     * (équivalent d'un NOT EXISTS ; MySQL refuse 1093 un NOT EXISTS sur la table mise à jour) :
     * seules les orphelines SANS homologue sont rattachées. Pour payments / shipping_rules, une
     * orpheline de MÊME mode que son homologue est supprimée (redondante) ; de mode DIFFÉRENT elle
     * est conservée (la rattachée gagne) et signalée : rien n'est perdu en silence.
     * Aucune suppression sur products/orders/inventory (états de synchronisation) : signalées seulement.
     *
     * @param  string $name       Clé de getBackfillTableSpecs()
     * @param  array  $spec       Entrée correspondante
     * @param  int    $entity     Entité
     * @param  int    $defaultRowid Boutique par défaut (> 0)
     * @return array{updated:int, deleted:int, skipped:int, conflicts:int, error:bool}
     */
    private function backfillOneTable(string $name, array $spec, int $entity, int $defaultRowid): array
    {
        $report = array('updated' => 0, 'deleted' => 0, 'skipped' => 0, 'conflicts' => 0, 'error' => false);
        $table = MAIN_DB_PREFIX . $spec['table'];
        $join = ' h ON h.fk_store = ' . $defaultRowid . ' AND ' . $spec['key'];

        $this->db->begin();

        // 1. Orpheline redondante (même mode que son homologue rattaché) : supprimée.
        if ($spec['mode'] !== null) {
            $sameContent = '';
            foreach ($spec['content'] as $contentColumn) {
                $sameContent .= ' AND h.' . $contentColumn . ' <=> a.' . $contentColumn;
            }
            $sql = 'DELETE a FROM ' . $table . ' a JOIN ' . $table . $join
                . $sameContent
                . ' WHERE a.entity = ' . $entity . ' AND a.fk_store = 0';
            $result = $this->db->query($sql);
            if (!$result) {
                return $this->failBackfillTable($name, 'DELETE', $report);
            }
            $report['deleted'] = (int) $this->db->affected_rows($result);
        }

        // 2. Rattachement des seules orphelines sans homologue.
        $sql = 'UPDATE ' . $table . ' a LEFT JOIN ' . $table . $join
            . ' SET a.fk_store = ' . $defaultRowid
            . ' WHERE a.entity = ' . $entity . ' AND a.fk_store = 0 AND h.fk_store IS NULL';
        $result = $this->db->query($sql);
        if (!$result) {
            return $this->failBackfillTable($name, 'UPDATE', $report);
        }
        $report['updated'] = (int) $this->db->affected_rows($result);

        // 3. Orphelines restantes AVEC homologue (mode différent, ou table sans suppression).
        $selectLabel = array();
        foreach ($spec['label'] as $labelColumn) {
            $selectLabel[] = 'a.' . $labelColumn . ' AS k_' . $labelColumn;
        }
        $modeSelect = '';
        if ($spec['mode'] !== null) {
            foreach ($spec['content'] as $contentColumn) {
                $modeSelect .= ', a.' . $contentColumn . ' AS o_' . $contentColumn . ', h.' . $contentColumn . ' AS h_' . $contentColumn;
            }
        }
        $sql = 'SELECT ' . implode(', ', $selectLabel) . $modeSelect
            . ' FROM ' . $table . ' a JOIN ' . $table . $join
            . ' WHERE a.entity = ' . $entity . ' AND a.fk_store = 0';
        $result = $this->db->query($sql);
        if (!$result) {
            return $this->failBackfillTable($name, 'SELECT conflits', $report);
        }
        $remaining = 0;
        while (($row = $this->db->fetch_object($result))) {
            $remaining++;
            if ($remaining > 20) {
                continue; // compteur exact, journal borné à 20 lignes
            }
            $keyText = array();
            foreach ($spec['label'] as $labelColumn) {
                $keyText[] = $labelColumn . '=' . $row->{'k_' . $labelColumn};
            }
            $this->log(
                'backfillTechnicalTables() - ' . $name . ' : ligne fk_store=0 conservée (' . implode(', ', $keyText)
                . ') car son homologue est déjà rattaché à la boutique ' . $defaultRowid
                . ($spec['mode'] !== null
                    ? ' avec une valeur DIFFÉRENTE (' . $this->describeContentDifferences($spec, $row)
                        . ') — la correspondance rattachée est conservée'
                    : ' (doublon non fusionné automatiquement)'),
                LOG_WARNING
            );
        }
        if ($spec['mode'] !== null) {
            $report['conflicts'] = $remaining;
        } else {
            $report['skipped'] = $remaining;
        }

        if (!($this->db->commit() > 0)) {
            return $this->failBackfillTable($name, 'COMMIT', $report);
        }

        if ($report['updated'] > 0 || $report['deleted'] > 0) {
            $this->log(
                'backfillTechnicalTables() - ' . $name . ' : ' . $report['updated'] . ' rattachée(s), '
                . $report['deleted'] . ' orpheline(s) redondante(s) supprimée(s)',
                LOG_INFO
            );
        }

        return $report;
    }

    /**
     * Décrit les colonnes de contenu qui diffèrent entre l'orpheline et son homologue.
     *
     * @param array  $spec Spec de la table
     * @param object $row  Ligne du SELECT de conflits (o_<col> / h_<col>)
     * @return string
     */
    private function describeContentDifferences(array $spec, $row): string
    {
        $parts = array();
        foreach ($spec['content'] as $contentColumn) {
            $orphanValue = $row->{'o_' . $contentColumn};
            $attachedValue = $row->{'h_' . $contentColumn};
            if ($orphanValue !== $attachedValue) {
                $parts[] = $contentColumn . ' ' . ($orphanValue === null ? 'NULL' : $orphanValue)
                    . ' contre ' . ($attachedValue === null ? 'NULL' : $attachedValue);
            }
        }
        return implode(', ', $parts);
    }

    /**
     * Annule la transaction de la table en cours, journalise l'échec, marque le rapport en erreur.
     *
     * @param string $name   Table
     * ⚠️ Le rollback n'annule réellement que si aucune transaction englobante n'est ouverte :
     * DoliDB::rollback() ne fait alors que décrémenter le compteur (DoliDB.class.php ~268-274).
     *
     * @param string $step   Étape (DELETE/UPDATE/SELECT)
     * @param array  $report Rapport partiel
     * @return array Rapport avec error=true
     */
    private function failBackfillTable(string $name, string $step, array $report): array
    {
        // Cause lue AVANT le rollback (requête qui écrase lasterror()).
        $cause = $this->db->lasterror();
        $this->db->rollback();
        $this->log('backfillTechnicalTables() - Erreur ' . $step . ' ' . $name . ': ' . $cause, LOG_ERR);
        if ($step === 'COMMIT') {
            // Rien n'est persisté : le rapport de la table ne doit pas annoncer de lignes rattachées ou supprimées.
            $report['updated'] = 0;
            $report['deleted'] = 0;
        }
        $report['error'] = true;
        return $report;
    }
}
