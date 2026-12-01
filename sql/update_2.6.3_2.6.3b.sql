-- ============================================================================
-- Migration Doli2Shop : 2.6.3 -> 2.6.3b
--
-- Date        : 2026-10-18
-- Version     : 2.6.3b
-- Description : Story produit-shopify-supprime-mapping-jamais-nettoye : table llx_doli2shop_cleanup_guard (disjoncteur
--               persiste de l'auto-nettoyage des mappings). Fichier DISTINCT de update_2.6.2_2.6.3.sql : un CREATE TABLE
--               valide implicitement la transaction en cours (MySQL/MariaDB) ; place dans le fichier des extrafields, il
--               aurait rendu leur conversion definitive meme si une instruction suivante echouait (le ROLLBACK de
--               MigrationManager n'aurait plus rien a annuler : constate par testExtrafieldsMigrationThroughRealMigrationManager*).
--               Ce fichier ne contient QUE du DDL ; toute future DML va dans un fichier a part.
-- Author      : P'tite Tete
-- Copyright   : 2024-2026 P'tite Tete
-- License     : GPL v3+
-- ============================================================================

-- ============================================================================
-- llx_doli2shop_cleanup_guard
--
-- Story produit-shopify-supprime-mapping-jamais-nettoye (2.6.3). Une ligne par (entity, fk_store) :
-- plafond de nettoyages sur une fenêtre de 24 h, remise à zéro à son expiration, reserve par un UPDATE atomique. DDL idempotent par
-- information_schema (jamais IF NOT EXISTS) ; cle UNIQUE posee dans le CREATE TABLE (aucun ALTER dans ce fichier : garde-fou
-- ModuleExtrafieldsEntityZeroGuardTest). Aucune donnee a migrer : la ligne est creee a la demande.
-- ============================================================================

SET @exist_table := (SELECT COUNT(*) FROM information_schema.TABLES
                     WHERE TABLE_SCHEMA = DATABASE()
                     AND TABLE_NAME = 'llx_doli2shop_cleanup_guard');
SET @sqlstmt := IF(@exist_table = 0,
    'CREATE TABLE llx_doli2shop_cleanup_guard (
        rowid           INTEGER      AUTO_INCREMENT PRIMARY KEY,
        entity          INT(11)      NOT NULL DEFAULT 1,
        fk_store        INT(11)      NOT NULL DEFAULT 0 COMMENT ''Boutique (llx_doli2shop_stores.rowid), 0 = chemin historique'',
        window_start    DATETIME     NOT NULL COMMENT ''Debut de la fenetre de 24 h (horloge de la base)'',
        cleanup_count   INT(11)      NOT NULL DEFAULT 0 COMMENT ''Nettoyages reserves dans la fenetre'',
        refused_count   INT(11)      NOT NULL DEFAULT 0 COMMENT ''Nettoyages refuses (plafond atteint) dans la fenetre'',
        refusal_logged  TINYINT      NOT NULL DEFAULT 0 COMMENT ''1 = la ligne LOG_ERR de la fenetre a deja ete ecrite'',
        UNIQUE KEY uk_doli2shop_cleanup_guard (entity, fk_store)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    'SELECT "Table llx_doli2shop_cleanup_guard already exists"');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
