-- Date: 2026-11-07
-- Version: 2.6.3
-- Description: Commandes Shopify dont l'import a echoue (story import-historique-echec-jamais-retente). UNE ligne par
--              (entity, fk_store, shopify_order_id) : source (webhook, catchup, historical, retry), code de raison, message
--              assaini (255 octets), tentatives (tries = toutes, auto_tries = relances automatiques du rattrapage), dates et
--              etat (open, not_found, resolved, skipped). Ecrite et resolue par ShopifyOrderManager::processSingleOrderFromWebhook(),
--              point unique de tous les imports par identifiant. Table du module, pas des extrafields : un etat de
--              synchronisation va dans une table a cle (entity, boutique, commande).
--              fk_store = rowid de llx_doli2shop_stores (0 = chemin historique sans boutique).
-- Author: P'tite Tête
-- Copyright 2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
-- License: http://www.gnu.org/licenses/gpl.html GNU General Public License

CREATE TABLE llx_doli2shop_order_import_failures
(
  rowid               integer AUTO_INCREMENT PRIMARY KEY,
  entity              integer NOT NULL DEFAULT 1,
  fk_store            integer NOT NULL DEFAULT 0 COMMENT 'Boutique (llx_doli2shop_stores.rowid), 0 = chemin historique',
  shopify_order_id    varchar(20) NOT NULL COMMENT 'Identifiant numerique Shopify de la commande',
  shopify_order_name  varchar(64) NULL COMMENT 'Numero de commande Shopify (#1234), connu seulement si la commande a ete lue',
  source              varchar(16) NOT NULL DEFAULT 'webhook' COMMENT 'webhook, catchup, historical, retry',
  reason_code         varchar(32) NOT NULL COMMENT 'import_error, not_found, exception, unpaid, unpaid_status_unknown, taxes_included_unknown',
  message             varchar(255) NULL COMMENT 'Message assaini, tronque a 255 octets UTF-8',
  tries               integer NOT NULL DEFAULT 0 COMMENT 'Tentatives en echec, tous chemins',
  auto_tries          integer NOT NULL DEFAULT 0 COMMENT 'Relances automatiques du rattrapage',
  date_first_failure  datetime NOT NULL,
  date_last_failure   datetime NOT NULL,
  date_resolved       datetime NULL,
  status              varchar(16) NOT NULL DEFAULT 'open' COMMENT 'open, not_found, resolved, skipped',
  UNIQUE KEY uk_doli2shop_order_import_failures (entity, fk_store, shopify_order_id),
  KEY idx_doli2shop_order_import_failures_status (entity, status, date_last_failure)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
