-- ============================================================================
-- Migration Doli2Shop : 2.6.3e -> 2.6.3f
--
-- Date        : 2026-11-09
-- Version     : 2.6.3f
-- Description : Story remboursement-shopify-retour-stock-physique : colonnes de suivi du retour en stock physique des
--               articles rembourses dans llx_doli2shop_refunds. stock_status ('' = non evalue : lignes ecrites avant
--               cette story, jamais rattrapees ; none = rien a remettre ; restocked ; manual) et stock_reason (batch,
--               kit, ledger_short, avoir_brouillon_on_bill). DDL SEUL (aucune donnee a migrer). Fichier distinct de
--               update_2.6.3d_2.6.3e.sql, deja jouee sur les instances de test et de dev.
-- Author      : P'tite Tete
-- Copyright   : 2024-2026 P'tite Tete
-- License     : GPL v3+
--
-- Idempotent par information_schema + PREPARE (jamais IF NOT EXISTS), rejouable deux fois. Meme schema que
-- sql/llx_doli2shop_refunds.sql (installation neuve) : stock_status puis stock_reason, apres stock_manuel, avant tms.
-- ============================================================================

SET @exist_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
                   WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'llx_doli2shop_refunds' AND COLUMN_NAME = 'stock_status');
SET @sqlstmt := IF(@exist_col = 0,
    'ALTER TABLE llx_doli2shop_refunds ADD COLUMN stock_status VARCHAR(16) NOT NULL DEFAULT '''' COMMENT ''Retour en stock : vide = non evalue (ligne anterieure), none, restocked, manual'' AFTER stock_manuel',
    'SELECT "stock_status already exists"');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exist_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
                   WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'llx_doli2shop_refunds' AND COLUMN_NAME = 'stock_reason');
SET @sqlstmt := IF(@exist_col = 0,
    'ALTER TABLE llx_doli2shop_refunds ADD COLUMN stock_reason VARCHAR(32) NULL COMMENT ''Raison de stock_status = manual : batch, kit, ledger_short, avoir_brouillon_on_bill'' AFTER stock_status',
    'SELECT "stock_reason already exists"');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
