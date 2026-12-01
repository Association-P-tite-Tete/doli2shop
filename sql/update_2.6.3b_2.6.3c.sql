-- ============================================================================
-- Migration Doli2Shop : 2.6.3b -> 2.6.3c
--
-- Date        : 2026-10-18
-- Version     : 2.6.3c
-- Description : Story webhooks-413-trop-gros-reprise : llx_doli2shop_webhook_events recoit la colonne object_gid
--               (GID Shopify de l'objet vise par un evenement trop gros pour la base, ligne minimale sans corps) et le
--               statut 4 « trop gros, a relire » (commentaire de la colonne status). Fichier DISTINCT et DDL SEUL : une
--               instruction DDL (ALTER) commite implicitement la transaction en cours (MySQL/MariaDB) : elle ne doit jamais preceder
--               de la DML dans le meme fichier (meme patron que update_2.6.3_2.6.3b.sql). Aucune donnee a migrer : seules
--               les lignes minimales ecrites par receive() portent object_gid.
-- Author      : P'tite Tete
-- Copyright   : 2024-2026 P'tite Tete
-- License     : GPL v3+
--
-- Idempotent par information_schema + PREPARE (jamais IF NOT EXISTS), rejouable deux fois, table absente = sans effet.
-- Meme schema que sql/llx_doli2shop_webhook_events.sql (installation neuve).
-- ============================================================================

-- ----------------------------------------------------------------------------
-- Colonne object_gid : varchar(64) NULL (un GID `gid://shopify/Order/<20 chiffres>` fait 41 caracteres)
-- ----------------------------------------------------------------------------
SET @tbl := (SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME = 'llx_doli2shop_webhook_events');
SET @exist := (SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'llx_doli2shop_webhook_events'
               AND COLUMN_NAME = 'object_gid');
SET @sqlstmt := IF(@tbl = 1 AND @exist = 0,
    'ALTER TABLE llx_doli2shop_webhook_events ADD COLUMN object_gid varchar(64) DEFAULT NULL COMMENT ''GID Shopify de l objet vise (ligne minimale trop gros, status 4)''',
    'SELECT "Column object_gid already exists or table absent"');
PREPARE stmt FROM @sqlstmt; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- Commentaire de status : 4 = trop gros, a relire (aucun changement de type, de valeur par defaut ni de nullabilite)
-- ----------------------------------------------------------------------------
SET @tbl := (SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME = 'llx_doli2shop_webhook_events');
SET @commented := (SELECT COUNT(*) FROM information_schema.COLUMNS
                   WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'llx_doli2shop_webhook_events'
                   AND COLUMN_NAME = 'status'
                   AND COLUMN_COMMENT LIKE '%4=oversize%');
SET @sqlstmt := IF(@tbl = 1 AND @commented = 0,
    'ALTER TABLE llx_doli2shop_webhook_events MODIFY COLUMN status tinyint NOT NULL DEFAULT 0 COMMENT ''0=pending, 1=processed, 2=error, 3=processing, 4=oversize (trop gros, a relire)''',
    'SELECT "Column status comment already up to date or table absent"');
PREPARE stmt FROM @sqlstmt; EXECUTE stmt; DEALLOCATE PREPARE stmt;
