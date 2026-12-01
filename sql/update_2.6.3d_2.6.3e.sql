-- ============================================================================
-- Migration Doli2Shop : 2.6.3d -> 2.6.3e
--
-- Date        : 2026-11-09
-- Version     : 2.6.3e
-- Description : Story remboursement-shopify-avoir-et-retour-stock : table llx_doli2shop_refunds (remboursements Shopify
--               traites : identifiant numerique du remboursement, commande, facture d'origine, avoir, paiement negatif,
--               etat, drapeau stock_manuel). Fichier DISTINCT et DDL SEUL : un CREATE TABLE valide implicitement la
--               transaction en cours (MySQL/MariaDB) ; il ne doit jamais preceder de la DML dans le meme fichier (meme
--               patron que update_2.6.3c_2.6.3d.sql). Aucune donnee a migrer : la table se remplit au fil des
--               remboursements.
-- Author      : P'tite Tete
-- Copyright   : 2024-2026 P'tite Tete
-- License     : GPL v3+
--
-- Idempotent par information_schema + PREPARE (jamais IF NOT EXISTS), rejouable deux fois. Cle UNIQUE posee dans le
-- CREATE TABLE ; les ADD COLUMN idempotents en fin de fichier ne servent qu'a une table creee par une version anterieure
-- (jamais publiee) de cette migration. Meme schema que
-- sql/llx_doli2shop_refunds.sql (installation neuve).
-- ============================================================================

SET @exist_table := (SELECT COUNT(*) FROM information_schema.TABLES
                     WHERE TABLE_SCHEMA = DATABASE()
                     AND TABLE_NAME = 'llx_doli2shop_refunds');
SET @sqlstmt := IF(@exist_table = 0,
    'CREATE TABLE llx_doli2shop_refunds (
        rowid               INTEGER      AUTO_INCREMENT PRIMARY KEY,
        entity              INT(11)      NOT NULL DEFAULT 1,
        fk_store            INT(11)      NOT NULL DEFAULT 0 COMMENT ''Boutique (llx_doli2shop_stores.rowid), 0 = chemin historique'',
        shopify_refund_id   VARCHAR(20)  NOT NULL COMMENT ''Identifiant numerique Shopify du remboursement (legacyResourceId)'',
        fk_commande         INT(11)      NULL COMMENT ''Commande Dolibarr (llx_commande.rowid)'',
        fk_facture_source   INT(11)      NULL COMMENT ''Facture d''''origine (llx_facture.rowid)'',
        fk_facture_avoir    INT(11)      NULL COMMENT ''Avoir cree (llx_facture.rowid), NULL si manuel'',
        fk_paiement         INT(11)      NULL COMMENT ''Paiement negatif (llx_paiement.rowid), NULL tant que non rembourse'',
        total_ttc           DOUBLE(24,8) NOT NULL DEFAULT 0 COMMENT ''Total TTC de l''''avoir (negatif)'',
        status              VARCHAR(24)  NOT NULL DEFAULT ''avoir'' COMMENT ''avoir, paye, manuel (terminal), avoir_sans_paiement (terminal)'',
        manual_reason       VARCHAR(32)  NULL COMMENT ''Raison structuree d''''un statut terminal (manuel, avoir_sans_paiement)'',
        refund_date         DATETIME     NULL COMMENT ''Creation du remboursement chez Shopify (borne les reprises)'',
        stock_manuel        TINYINT      NOT NULL DEFAULT 0 COMMENT ''1 = article rembourse deja expedie, stock a regulariser a la main'',
        tms                 TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uk_doli2shop_refunds (entity, shopify_refund_id),
        KEY idx_doli2shop_refunds_commande (entity, fk_commande)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    'SELECT "Table llx_doli2shop_refunds already exists"');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Table creee par une version anterieure de cette migration (jamais publiee) SANS les colonnes manual_reason / refund_date
-- et avec status VARCHAR(16) : ajouts idempotents par information_schema (une table neuve les porte deja).
SET @exist_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
                   WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'llx_doli2shop_refunds' AND COLUMN_NAME = 'manual_reason');
SET @sqlstmt := IF(@exist_col = 0,
    'ALTER TABLE llx_doli2shop_refunds ADD COLUMN manual_reason VARCHAR(32) NULL COMMENT ''Raison structuree d''''un statut terminal (manuel, avoir_sans_paiement)'' AFTER status',
    'SELECT "manual_reason already exists"');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exist_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
                   WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'llx_doli2shop_refunds' AND COLUMN_NAME = 'refund_date');
SET @sqlstmt := IF(@exist_col = 0,
    'ALTER TABLE llx_doli2shop_refunds ADD COLUMN refund_date DATETIME NULL COMMENT ''Creation du remboursement chez Shopify (borne les reprises)'' AFTER manual_reason',
    'SELECT "refund_date already exists"');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @status_len := (SELECT COALESCE(MAX(CHARACTER_MAXIMUM_LENGTH), 0) FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME = 'llx_doli2shop_refunds' AND COLUMN_NAME = 'status');
SET @sqlstmt := IF(@status_len > 0 AND @status_len < 24,
    'ALTER TABLE llx_doli2shop_refunds MODIFY COLUMN status VARCHAR(24) NOT NULL DEFAULT ''avoir'' COMMENT ''avoir, paye, manuel (terminal), avoir_sans_paiement (terminal)''',
    'SELECT "status already wide enough"');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
