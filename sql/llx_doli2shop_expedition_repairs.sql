-- Date: 2026-12-16
-- Version: 2.6.13
-- Description: Registre PERSISTANT de la réparation automatique des expéditions de kits faussées avant la 2.6.11
--              (story expedition-kits-faussees-reparation-automatique). Une ligne par (entité, commande, fulfillment) : état de la
--              réparation, instantané de l'expédition supprimée (lignes, quantités, statut, référence, suivi, notes, liens, mouvements
--              d'origine) écrit DANS la transaction qui supprime l'expédition, pour recréer depuis le registre même si la commande sort de la
--              fenêtre de 48 h du rattrapage. Fichier llx_* rejoué à CHAQUE activation par le cœur : tolérant à l'existant (le CREATE TABLE
--              échoue en silence sur une table déjà là, comme llx_doli2shop_action_log.sql), index par information_schema + PREPARE.
-- Author: P'tite Tête
-- Copyright 2024-2026 P'tite Tête <doli2shop@ptitetete.com>
-- License: http://www.gnu.org/licenses/gpl.html GNU General Public License

CREATE TABLE llx_doli2shop_expedition_repairs
(
  rowid                integer AUTO_INCREMENT PRIMARY KEY,
  entity               integer NOT NULL DEFAULT 1,
  fk_store             integer DEFAULT NULL COMMENT 'Boutique de la commande (NULL = chemin historique fk_store 0)',
  fk_commande          integer NOT NULL COMMENT 'Commande Dolibarr',
  fulfillment_id       varchar(100) NOT NULL COMMENT 'Identifiant Shopify du fulfillment (marqueur de l expédition)',
  old_expedition_id    integer DEFAULT NULL COMMENT 'Expédition faussée supprimée',
  old_expedition_ref   varchar(30) DEFAULT NULL,
  old_status           smallint DEFAULT NULL COMMENT 'Statut de l expédition supprimée (-1 annulée, 0, 1, 2)',
  old_snapshot         mediumtext DEFAULT NULL COMMENT 'Instantané JSON de l expédition supprimée',
  state                varchar(20) NOT NULL DEFAULT 'detected' COMMENT 'detected|to_recreate|recreated|waiting_stock|verified|review|failed|skipped',
  attempts             integer NOT NULL DEFAULT 0 COMMENT 'Tentatives de recréation en échec',
  new_expedition_id    integer DEFAULT NULL,
  reason               varchar(255) DEFAULT NULL,
  date_creation        datetime NOT NULL,
  date_update          datetime NOT NULL
) ENGINE=innodb;

-- Clé unique (entité, commande, fulfillment)
SET @exist := (SELECT COUNT(*) FROM information_schema.STATISTICS
               WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'llx_doli2shop_expedition_repairs'
               AND INDEX_NAME = 'uk_doli2shop_expedition_repairs');
SET @sqlstmt := IF(@exist = 0,
                   'CREATE UNIQUE INDEX uk_doli2shop_expedition_repairs ON llx_doli2shop_expedition_repairs (entity, fk_commande, fulfillment_id)',
                   'SELECT "Index uk_doli2shop_expedition_repairs already exists"');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Index de lecture par état (par entité)
SET @exist := (SELECT COUNT(*) FROM information_schema.STATISTICS
               WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'llx_doli2shop_expedition_repairs'
               AND INDEX_NAME = 'idx_doli2shop_expedition_repairs_state');
SET @sqlstmt := IF(@exist = 0,
                   'CREATE INDEX idx_doli2shop_expedition_repairs_state ON llx_doli2shop_expedition_repairs (entity, state)',
                   'SELECT "Index idx_doli2shop_expedition_repairs_state already exists"');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2.6.12 (revue R1) : instantané en MEDIUMTEXT (16 Mo) ; une table créée avec `text` (64 Ko) est élargie une fois (idempotent)
SET @exist := (SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'llx_doli2shop_expedition_repairs'
               AND COLUMN_NAME = 'old_snapshot'
               AND DATA_TYPE = 'text');
SET @sqlstmt := IF(@exist > 0,
                   'ALTER TABLE llx_doli2shop_expedition_repairs MODIFY old_snapshot mediumtext DEFAULT NULL',
                   'SELECT "old_snapshot already mediumtext"');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
