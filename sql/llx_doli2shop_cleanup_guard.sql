-- Date: 2026-10-18
-- Version: 2.6.3
-- Description: Disjoncteur persiste de l'auto-nettoyage des mappings de produits Shopify supprimes (story
--              produit-shopify-supprime-mapping-jamais-nettoye). UNE ligne par (entity, fk_store) : plafond de nettoyages
--              sur une fenetre de 24 h. La reservation d'un nettoyage est un UPDATE atomique
--              (cleanup_count = cleanup_count + 1 ... WHERE cleanup_count < plafond) dont le nombre de lignes affectees
--              decide : deux executions concurrentes partagent le meme plafond. Table du module plutot que des constantes
--              llx_const : lecture puis ecriture d'une constante n'est pas atomique.
--              fk_store = rowid de llx_doli2shop_stores (0 = chemin historique sans boutique).
-- Author: P'tite Tête
-- Copyright 2024-2026 P'tite Tête <shopifyintegration@ptitetete.com>
-- License: http://www.gnu.org/licenses/gpl.html GNU General Public License

CREATE TABLE llx_doli2shop_cleanup_guard
(
  rowid           integer AUTO_INCREMENT PRIMARY KEY,
  entity          integer NOT NULL DEFAULT 1,
  fk_store        integer NOT NULL DEFAULT 0 COMMENT 'Boutique (llx_doli2shop_stores.rowid), 0 = chemin historique',
  window_start    datetime NOT NULL COMMENT 'Debut de la fenetre de 24 h (horloge de la base)',
  cleanup_count   integer NOT NULL DEFAULT 0 COMMENT 'Nettoyages reserves dans la fenetre',
  refused_count   integer NOT NULL DEFAULT 0 COMMENT 'Nettoyages refuses (plafond atteint) dans la fenetre',
  refusal_logged  tinyint NOT NULL DEFAULT 0 COMMENT '1 = la ligne LOG_ERR de la fenetre a deja ete ecrite',
  UNIQUE KEY uk_doli2shop_cleanup_guard (entity, fk_store)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
