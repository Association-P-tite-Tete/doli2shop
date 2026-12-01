-- ============================================================================
-- Migration Doli2Shop : 2.6.3f -> 2.6.3g
--
-- Date        : 2026-11-10
-- Version     : 2.6.3g
-- Description : Story file-stock-lignes-orphelines-produit-supprime : nettoyage UNIQUE des lignes de la file de push
--               stock (llx_doli2shop_stock_queue) dont le produit n'existe plus dans llx_product. DML SEULE (aucun DDL),
--               dans un fichier distinct de tout DDL. Perimetre : status 0 (pending) et 2 (dead-letter), TOUTES entites ;
--               les lignes status 1 (done : jamais reprises, purgees par la retention) et status 3 (claim en cours) restent.
--               Produit « existant » = une ligne llx_product.rowid = fk_product, quelle que soit son entity (meme
--               semantique que Product::fetch($id), qui n'applique aucun filtre d'entite). Le drainage retire ensuite
--               lui-meme ces lignes (StockPushQueueService::abandonMissingProducts() / sweepOrphanDeadLetters()).
-- Author      : P'tite Tete
-- Copyright   : 2024-2026 P'tite Tete
-- License     : GPL v3+
--
-- Idempotent : le DELETE ne vise que des lignes sans produit (0 ligne affectee au second passage), et n'est execute que
-- si les deux tables existent (information_schema + PREPARE, jamais IF EXISTS). Aucun changement du schema neuf
-- (sql/llx_doli2shop_stock_queue.sql inchange : pas de cle etrangere sur la file).
-- ============================================================================

SET @exist_tables := (SELECT COUNT(*) FROM information_schema.TABLES
                      WHERE TABLE_SCHEMA = DATABASE()
                      AND TABLE_NAME IN ('llx_doli2shop_stock_queue', 'llx_product'));
SET @sqlstmt := IF(@exist_tables = 2,
    'DELETE q FROM llx_doli2shop_stock_queue q LEFT JOIN llx_product p ON p.rowid = q.fk_product WHERE p.rowid IS NULL AND q.status IN (0, 2)',
    'SELECT "stock_queue or product table absent, nothing to clean"');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
