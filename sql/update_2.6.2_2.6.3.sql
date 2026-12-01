-- ============================================================================
-- Migration Doli2Shop : 2.6.2 -> 2.6.3
--
-- Date        : 2026-10-16
-- Version     : 2.6.3
-- Description : Fichier de migration du cycle 2.6.3. Bloc 1 (story
--               extrafields-module-declares-entity-1-en-dur, epique 66 / 66-8) : les 15 extrafields du module
--               passent de l'entite 1 a l'entite 0 (toutes entites). Bloc 2 (story
--               webhooks-hmac-avant-utilisateur-taille-debit, epique 68) : index de la limitation de debit
--               des webhooks sur llx_doli2shop_webhook_events. Bloc 3 : delai des evenements bloques. Bloc 4 (story
--               donnees-shopify-neutralisees-transporteur-suivi-titre) : nettoyage des libelles D2S_* balises de
--               llx_c_shipment_mode.
-- Author      : P'tite Tete
-- Copyright   : 2024-2026 P'tite Tete
-- License     : GPL v3+
--
-- NOUVEAU FICHIER, cle de version NEUVE (2.6.2_2.6.3) : isMigrationApplied() compare la chaine de
-- version. Fichier PARTAGE par plusieurs stories du cycle : chaque story AJOUTE son bloc ici, sans
-- nouvelle cle ni seconde entree dans $migrations.
-- ============================================================================

-- ============================================================================
-- Bloc 1 — llx_extrafields : les 15 definitions du module en entity = 0
--
-- Cause : declarees entity = 1 en dur (update_2.1.4_2.1.5.sql, update_2.1.5_2.1.6.sql). Le coeur
-- (fetch_name_optionals_label) ecarte toute definition dont l'entite n'est ni 0 ni l'entite courante :
-- dans toute autre entite, valeurs ignorees ou effacees (insertExtraFields() en Dolibarr 18).
--
-- Correctif : UPDATE cible sur les 15 couples (name, elementtype), jamais « tous les shopify_% »
-- (extrafields du client intacts). Aucune valeur de llx_*_extrafields touchee, aucune colonne
-- ajoutee ni supprimee, aucun ExtraFields::update()/delete() (perte des valeurs en 18).
-- L'unicite uk_extrafields_name (name, entity, elementtype) interdit l'UPDATE quand une ligne
-- entity = 0 du meme couple existe deja : on supprime d'abord la ligne entity = 1 (jointure, pas de
-- sous-requete sur la table modifiee : erreur MySQL 1093). Lignes d'entite >= 2 conservees.
-- Idempotent : DML conditionnelle (WHERE entity = 1), 0 ligne affectee au second passage.
-- Rejoue par le coeur (tous les update_*.sql) ET par MigrationManager, une fois par entite active.
-- ============================================================================

DELETE e1 FROM llx_extrafields e1
INNER JOIN llx_extrafields e0
    ON e0.name = e1.name AND e0.elementtype = e1.elementtype AND e0.entity = 0
WHERE e1.entity = 1
AND (
    (e1.elementtype = 'product' AND e1.name IN ('shopify_tags', 'shopify_vendor'))
    OR (e1.elementtype = 'commande' AND e1.name IN ('pickup_provider', 'pickup_point_id', 'pickup_point_name', 'pickup_address_line1', 'pickup_address_line2', 'pickup_city', 'pickup_zip', 'pickup_country', 'pickup_phone', 'pickup_extra_data', 'pickup_point_info', 'shopify_metafields_raw'))
    OR (e1.elementtype = 'socpeople' AND e1.name = 'address_hash')
);

UPDATE llx_extrafields SET entity = 0
WHERE entity = 1
AND (
    (elementtype = 'product' AND name IN ('shopify_tags', 'shopify_vendor'))
    OR (elementtype = 'commande' AND name IN ('pickup_provider', 'pickup_point_id', 'pickup_point_name', 'pickup_address_line1', 'pickup_address_line2', 'pickup_city', 'pickup_zip', 'pickup_country', 'pickup_phone', 'pickup_extra_data', 'pickup_point_info', 'shopify_metafields_raw'))
    OR (elementtype = 'socpeople' AND name = 'address_hash')
);

-- ============================================================================
-- Bloc 2 — llx_doli2shop_webhook_events : index de la limitation de debit des webhooks
-- (story webhooks-hmac-avant-utilisateur-taille-debit, epique 68)
--
-- Le comptage « combien d'evenements stockes pour ce couple (entite, domaine) sur les 60 dernieres
-- secondes » n'avait aucun index : chaque webhook (limiteur actif) balayerait toute l'entite
-- (jusqu'a 48 h d'historique). Index (entity, shop_domain(100), date_reception).
-- Prefixe de 100 caracteres sur shop_domain (varchar(255), jusqu'a 1 020 octets en utf8mb4) pour
-- rester sous la limite de 767 octets des lignes COMPACT (table heritee d'un MySQL 5.6) ; un domaine
-- .myshopify.com tient largement en 100 caracteres.
-- Livre meme si la limitation est desactivee (defaut) : evite une seconde migration a l'activation.
-- Aucune donnee touchee. Idempotent par information_schema + PREPARE, rejouable deux fois.
-- Meme index que celui de sql/llx_doli2shop_webhook_events.sql (installation neuve).
-- ============================================================================

SET @tbl := (SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME = 'llx_doli2shop_webhook_events');
SET @exist := (SELECT COUNT(*) FROM information_schema.STATISTICS
               WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'llx_doli2shop_webhook_events'
               AND INDEX_NAME = 'idx_doli2shop_webhook_events_rate');
SET @sqlstmt := IF(@tbl = 1 AND @exist = 0,
    'ALTER TABLE llx_doli2shop_webhook_events ADD INDEX idx_doli2shop_webhook_events_rate (entity, shop_domain(100), date_reception)',
    'SELECT "Index idx_doli2shop_webhook_events_rate already exists or table absent"');
PREPARE stmt FROM @sqlstmt; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- Bloc 3 — llx_const : delai de recuperation des evenements webhook bloques (status = 3), 5 -> 15 minutes
-- (story webhooks-reprise-bornee, 68-14a, correctifs de review du 18/10)
--
-- A 5 minutes, un traitement legitimement lent (commande avec client, lignes, facture, paiement) etait repris
-- par un autre worker pendant qu'il tournait encore. Le nouveau defaut (descripteur et code) est 15 minutes ;
-- la valeur 5 posee par l'ancien descripteur est celle de TOUTES les installations qui n'y ont pas touche.
-- Une valeur choisie par le client (autre que 5) n'est jamais modifiee. DML conditionnelle (WHERE value = '5') :
-- 0 ligne affectee au second passage, rejouable deux fois, aucune table creee ni modifiee.
-- ============================================================================

-- Garde par information_schema (colonne `value`) + PREPARE : la table du coeur `llx_const` est absente des bases jetables des tests
-- de migration (et le DML ne doit jamais echouer pour cela) ; presente sur toute installation reelle.
SET @tbl := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME = 'llx_const' AND COLUMN_NAME = 'value');
SET @sqlstmt := IF(@tbl = 1,
    'UPDATE llx_const SET value = ''15'' WHERE name = ''DOLI2SHOP_WEBHOOK_STUCK_TIMEOUT_MIN'' AND value = ''5''',
    'SELECT "llx_const absent, rien a faire"');
PREPARE stmt FROM @sqlstmt; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- Bloc 4 — llx_c_shipment_mode : nettoyage des libelles D2S_* qui portent du balisage
-- (story donnees-shopify-neutralisees-transporteur-suivi-titre, epique 68 / securite, F1)
--
-- Cause : jusqu'a 2.6.2, le nom du transporteur saisi chez Shopify etait insere TEL QUEL comme libelle d'un mode
-- d'expedition auto-cree (code D2S_<LETTRES>), puis imprime sans echappement par le coeur
-- (Form::selectShippingMethod(), `print ... $obj->label`) sur les fiches et listes de commandes et de devis.
-- A partir de 2.6.3 le libelle est neutralise a l'ecriture, cette migration nettoie ceux qui existent deja.
--
-- Nettoyage volontairement MINIMAL : retrait de `<` et `>` (sans ces deux caracteres, le texte restant est inerte dans
-- un <option>). Un libelle vide apres nettoyage prend la valeur du CODE : jamais vide. Les lignes dont le code ne
-- commence pas par D2S_ ne sont JAMAIS touchees (test LEFT(code, 4) = 'D2S_', pas de LIKE avec `_` : l'echappement du
-- joker dans une chaine preparee depend du mode SQL). Aucune ligne n'est supprimee ni renommee de code : une
-- expedition existante pointe vers le rowid. Toutes les entites sont couvertes (les D2S_* de chaque entite).
-- Idempotent : la clause WHERE ne retrouve plus aucune ligne au second passage (0 ligne affectee), garde par
-- information_schema (colonnes code et libelle) + PREPARE, sans effet si le dictionnaire est absent. Aucun backfill lie
-- a la boutique par defaut (invariant migration/seeding) : seulement un nettoyage de texte.
-- ============================================================================

SET @cols := (SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'llx_c_shipment_mode'
              AND COLUMN_NAME IN ('code', 'libelle'));
SET @sqlstmt := IF(@cols = 2,
    'UPDATE llx_c_shipment_mode SET libelle = CASE WHEN TRIM(REPLACE(REPLACE(libelle, ''<'', ''''), ''>'', '''')) = '''' THEN code ELSE TRIM(REPLACE(REPLACE(libelle, ''<'', ''''), ''>'', '''')) END WHERE LEFT(code, 4) = ''D2S_'' AND (libelle LIKE ''%<%'' OR libelle LIKE ''%>%'')',
    'SELECT "llx_c_shipment_mode absent, rien a faire"');
PREPARE stmt FROM @sqlstmt; EXECUTE stmt; DEALLOCATE PREPARE stmt;
