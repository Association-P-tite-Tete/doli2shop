-- Date: 2026-11-09
-- Version: 2.6.3
-- Description: Remboursements Shopify traites (story remboursement-shopify-avoir-et-retour-stock). UNE ligne par
--              (entity, shopify_refund_id) : identifiant NUMERIQUE du remboursement Shopify (unique chez Shopify, donc
--              sans fk_store dans la cle), commande Dolibarr, facture d'origine, avoir cree, paiement negatif, total TTC
--              de l'avoir, etat (avoir, paye, manuel ; manuel est TERMINAL) et drapeau stock_manuel (article rembourse
--              deja expedie : stock a regulariser) ; stock_status / stock_reason (story remboursement-shopify-retour-stock-physique :
--              etat du retour en stock physique). Ecrite par ShopifyRefundService::reconcile() ; table du module,
--              pas des extrafields : un identifiant externe et un etat de synchronisation vont dans une table a cle.
--              fk_store = rowid de llx_doli2shop_stores (0 = chemin historique sans boutique).
-- Author: P'tite Tête
-- Copyright 2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
-- License: http://www.gnu.org/licenses/gpl.html GNU General Public License

CREATE TABLE llx_doli2shop_refunds
(
  rowid               integer AUTO_INCREMENT PRIMARY KEY,
  entity              integer NOT NULL DEFAULT 1,
  fk_store            integer NOT NULL DEFAULT 0 COMMENT 'Boutique (llx_doli2shop_stores.rowid), 0 = chemin historique',
  shopify_refund_id   varchar(20) NOT NULL COMMENT 'Identifiant numerique Shopify du remboursement (legacyResourceId)',
  fk_commande         integer NULL COMMENT 'Commande Dolibarr (llx_commande.rowid)',
  fk_facture_source   integer NULL COMMENT 'Facture d''origine (llx_facture.rowid)',
  fk_facture_avoir    integer NULL COMMENT 'Avoir cree (llx_facture.rowid), NULL si manuel',
  fk_paiement         integer NULL COMMENT 'Paiement negatif (llx_paiement.rowid), NULL tant que non rembourse',
  total_ttc           double(24,8) NOT NULL DEFAULT 0 COMMENT 'Total TTC de l''avoir (negatif)',
  status              varchar(24) NOT NULL DEFAULT 'avoir' COMMENT 'avoir, paye, manuel (terminal), avoir_sans_paiement (terminal)',
  manual_reason       varchar(32) NULL COMMENT 'Raison structuree d''un statut terminal (manuel, avoir_sans_paiement)',
  refund_date         datetime NULL COMMENT 'Creation du remboursement chez Shopify (borne les reprises)',
  stock_manuel        tinyint NOT NULL DEFAULT 0 COMMENT '1 = article rembourse deja expedie, stock a regulariser a la main',
  stock_status        varchar(16) NOT NULL DEFAULT '' COMMENT 'Retour en stock : vide = non evalue (ligne anterieure), none, restocked, manual',
  stock_reason        varchar(32) NULL COMMENT 'Raison de stock_status = manual : batch, kit, ledger_short, avoir_brouillon_on_bill',
  tms                 timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_doli2shop_refunds (entity, shopify_refund_id),
  KEY idx_doli2shop_refunds_commande (entity, fk_commande)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
