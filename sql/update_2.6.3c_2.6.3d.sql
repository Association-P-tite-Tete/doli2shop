-- ============================================================================
-- Migration Doli2Shop : 2.6.3c -> 2.6.3d
--
-- Date        : 2026-11-07
-- Version     : 2.6.3d
-- Description : Story import-historique-echec-jamais-retente : table llx_doli2shop_order_import_failures (commandes
--               Shopify dont l'import a echoue : boutique, identifiants, source, code de raison, message, tentatives,
--               dates, etat). Fichier DISTINCT et DDL SEUL : un CREATE TABLE valide implicitement la transaction en
--               cours (MySQL/MariaDB) ; il ne doit jamais preceder de la DML dans le meme fichier (meme patron que
--               update_2.6.3_2.6.3b.sql). Aucune donnee a migrer : la table se remplit au fil des echecs.
-- Author      : P'tite Tete
-- Copyright   : 2024-2026 P'tite Tete
-- License     : GPL v3+
--
-- Idempotent par information_schema + PREPARE (jamais IF NOT EXISTS), rejouable deux fois. Cle UNIQUE posee dans le
-- CREATE TABLE (aucun ALTER dans ce fichier : garde-fou ModuleExtrafieldsEntityZeroGuardTest). Meme schema que
-- sql/llx_doli2shop_order_import_failures.sql (installation neuve).
-- ============================================================================

SET @exist_table := (SELECT COUNT(*) FROM information_schema.TABLES
                     WHERE TABLE_SCHEMA = DATABASE()
                     AND TABLE_NAME = 'llx_doli2shop_order_import_failures');
SET @sqlstmt := IF(@exist_table = 0,
    'CREATE TABLE llx_doli2shop_order_import_failures (
        rowid               INTEGER      AUTO_INCREMENT PRIMARY KEY,
        entity              INT(11)      NOT NULL DEFAULT 1,
        fk_store            INT(11)      NOT NULL DEFAULT 0 COMMENT ''Boutique (llx_doli2shop_stores.rowid), 0 = chemin historique'',
        shopify_order_id    VARCHAR(20)  NOT NULL COMMENT ''Identifiant numerique Shopify de la commande'',
        shopify_order_name  VARCHAR(64)  NULL COMMENT ''Numero de commande Shopify (#1234), connu seulement si la commande a ete lue'',
        source              VARCHAR(16)  NOT NULL DEFAULT ''webhook'' COMMENT ''webhook, catchup, historical, retry'',
        reason_code         VARCHAR(32)  NOT NULL COMMENT ''import_error, not_found, exception, unpaid, unpaid_status_unknown, taxes_included_unknown'',
        message             VARCHAR(255) NULL COMMENT ''Message assaini, tronque a 255 octets UTF-8'',
        tries               INT(11)      NOT NULL DEFAULT 0 COMMENT ''Tentatives en echec, tous chemins'',
        auto_tries          INT(11)      NOT NULL DEFAULT 0 COMMENT ''Relances automatiques du rattrapage'',
        date_first_failure  DATETIME     NOT NULL,
        date_last_failure   DATETIME     NOT NULL,
        date_resolved       DATETIME     NULL,
        status              VARCHAR(16)  NOT NULL DEFAULT ''open'' COMMENT ''open, not_found, resolved, skipped'',
        UNIQUE KEY uk_doli2shop_order_import_failures (entity, fk_store, shopify_order_id),
        KEY idx_doli2shop_order_import_failures_status (entity, status, date_last_failure)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    'SELECT "Table llx_doli2shop_order_import_failures already exists"');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
