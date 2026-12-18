-- ============================================================================
-- Migration Doli2Shop : 2.6.10 -> 2.6.11
--
-- Date        : 2026-12-12
-- Version     : 2.6.11
-- Description : Hotfix 2.6.11 (spec variantes-mapping-partiel-50-non-rattrape-par-le-cycle) : rattrapage UNIQUE du
--               mapping partiel laisse par la 2.6.9, qui ne mappait que les 50 premieres variantes d'un produit
--               (productSet a variants(first: 50)). Le cycle automatique ne renvoie pas ces produits en contenu
--               (ni checkProductNeedsUpdate(), ni la selection du cron ne regardent le nombre de variantes
--               mappees) : on remet last_content_sync a NULL sur la ligne PARENT, ce qui rend le produit eligible
--               et force un productSet (2.6.10 completeShopifyVariantNodes()), un produit par creneau, sous le
--               budget habituel du cron. DML SEULE (aucun DDL), aucun code PHP de selection modifie.
-- Author      : P'tite Tete
-- Copyright   : 2024-2026 P'tite Tete
-- License     : GPL v3+
--
-- Ligne parent touchee SI ET SEULEMENT SI (toutes les conditions) :
--   - fk_product_parent IS NULL, shopifyProductId non vide ni '0', pas un identifiant provisoire
--     (LEFT(..., 10) <> 'TEMP_LOCK_' : jamais NOT LIKE 'TEMP_LOCK_%', le « _ » etant un joker LIKE) ;
--   - ENTITE : la migration est enregistree PAR ENTITE (llx_doli2shop_migrations, cle migration_version + entity) ;
--     elle ne touche donc que l'entite en cours d'activation, lue dans la variable de session
--     @doli2shop_migration_entity posee par MigrationManager::executeMigration() juste avant les requetes (fail-closed : si
--     le SET echoue, la migration n'est pas executee) et remise a NULL apres. Sans cette variable (fichier rejoue a la
--     main, hors MigrationManager) : TOUTES les entites, comme le precedent 2.6.2. REJEU MANUEL : poser d'abord
--     « SET @doli2shop_migration_entity = <entite>; » dans la meme connexion, puis le fichier ;
--   - NOM DU FICHIER (review R2, E1) : volontairement PAS « update_*.sql ». DolibarrModules::_load_tables() (18, 23, 24)
--     execute a CHAQUE activation tout fichier de sql/ dont le nom commence par llx_, functions, data ou update, avant
--     MigrationManager et sans variable d'entite : sous un nom update_*, le rattrapage aurait marque toutes les entites a
--     chaque reactivation et le journal aurait affiche un faux 0. Ce fichier ne tourne que par MigrationManager ;
--   - last_content_sync IS NOT NULL (les NULL sont deja a renvoyer) ;
--   - pas de verrou VIVANT : last_sync_status n'est pas 'pending', OU il est 'pending' avec un sync_lock PERIME
--     (plus de 5 minutes, meme seuil et meme lecture que buildContentComparableStatusCondition() / STALE_LOCK_MINUTES
--     de importproducts : un cron tue en cours de synchro ne doit pas exclure le produit a jamais). Un 'pending' sans
--     sync_lock n'est pas touche (comme la selection du cron). last_sync_status NULL (colonne sans NOT NULL, defaut
--     'pending') est traite comme « pas pending » : ces lignes sont deja candidates du cron, les marquer est inoffensif ;
--   - au moins 50 lignes ENFANTS a shopifyVariantId renseigne (meme entity, meme fk_store ; population de
--     l'incident : la troncature de la 2.6.9 donnait exactement 50) dont la declinaison existe encore dans
--     llx_product_attribute_combination du parent (une ligne enfant orpheline, combinaison supprimee, ne gonfle
--     pas le compte : 49 vivantes + 1 orpheline = 49, non touche) ;
--   - ET au moins une declinaison Dolibarr EN VENTE (COALESCE(tosell, 1) <> 0, meme definition que l'envoi) sans
--     ligne de mapping a shopifyVariantId renseigne dans la meme entity et la meme boutique.
-- Limites documentees :
--   - un parent fk_store > 0 dont les enfants sont restes a fk_store = 0 compte 0 mappe et n'est PAS rattrape (decision
--     de la spec : un enfant a fk_store = 0 est invisible du cycle d'une boutique > 0, le renvoyer risquerait de
--     recreer des variantes). Le module journalise le nombre de ces parents a l'activation (WARNING) ;
--   - un produit de 50 mappes ou plus qui garde une declinaison permanente sans id (sans SKU, refusee) est rattrape UNE
--     fois PAR ENTITE (la migration ne se rejoue pas dans une entite deja enregistree : pas de boucle) ;
--   - un parent a 49 declinaisons vivantes mappees + des lignes orphelines n'est pas rattrape (seuil sur les vivantes) ;
--   - un parent 'skipped' archive hors vente est marque mais le cycle ne l'envoie pas (inoffensif).
--
-- Pieges SQL (MySQL ET MariaDB) :
--   - erreur MySQL 1093 : aucune sous-requete sur llx_doli2shop_products dans le WHERE de l'UPDATE de cette meme
--     table ; les deux calculs passent par des tables derivees A GROUP BY (donc non fusionnables : une table
--     derivee simple serait fusionnee par l'optimiseur et lever 1093 quand meme) ;
--   - ONLY_FULL_GROUP_BY : chaque colonne des tables derivees est groupee ou agregee ;
--   - « tms = tms » : sans cette affectation explicite, ON UPDATE CURRENT_TIMESTAMP repositionnerait tms ;
--   - garde d'existence des trois tables par information_schema + PREPARE (jamais IF EXISTS), sous une forme
--     (IN) volontairement differente du motif « TABLE_NAME = x » que le test de migrations utilise pour decider
--     quelles tables du coeur cloner.
-- Aucune dependance a la boutique par defaut (aucune lecture de llx_doli2shop_stores) ; jointure par
-- (entity, fk_store) identiques entre parent et enfants.
--
-- Le nombre de lignes marquees est publie dans @doli2shop_catchup_rows (ROW_COUNT() de l'UPDATE, NULL si la garde a
-- saute) : le module le lit pour son journal d'activation (pas de comptage avant/apres, sensible aux crons concurrents).
--
-- Idempotent (en cas de rejeu manuel) : apres le rattrapage le parent a last_content_sync NULL (exclu) puis, apres renvoi, 54/54 mappes
-- (plus de declinaison en vente sans id). Une reexecution ne touche aucune ligne supplementaire.
-- ============================================================================

SET @core_tables := (SELECT COUNT(*) FROM information_schema.TABLES
                     WHERE TABLE_NAME IN ('llx_doli2shop_products', 'llx_product', 'llx_product_attribute_combination')
                     AND TABLE_SCHEMA = DATABASE());
SET @doli2shop_catchup_rows := NULL;
SET @sqlstmt := IF(@core_tables = 3,
                   'UPDATE llx_doli2shop_products sync INNER JOIN (SELECT mp.entity AS calc_entity, mp.fk_store AS calc_store, mp.fk_product_parent AS calc_parent, COUNT(DISTINCT mp.fk_product) AS mapped_count FROM llx_doli2shop_products mp INNER JOIN llx_product_attribute_combination mpc ON mpc.fk_product_child = mp.fk_product AND mpc.fk_product_parent = mp.fk_product_parent WHERE mp.fk_product_parent IS NOT NULL AND mp.shopifyVariantId IS NOT NULL AND mp.shopifyVariantId <> '''' GROUP BY mp.entity, mp.fk_store, mp.fk_product_parent HAVING COUNT(DISTINCT mp.fk_product) >= 50) calc ON calc.calc_entity = sync.entity AND calc.calc_store = sync.fk_store AND calc.calc_parent = sync.fk_product INNER JOIN (SELECT par.id AS gap_sync_id, COUNT(*) AS unmapped_count FROM llx_doli2shop_products par INNER JOIN llx_product_attribute_combination pac ON pac.fk_product_parent = par.fk_product INNER JOIN llx_product cp ON cp.rowid = pac.fk_product_child LEFT JOIN llx_doli2shop_products mc ON mc.fk_product = pac.fk_product_child AND mc.entity = par.entity AND mc.fk_store = par.fk_store AND mc.shopifyVariantId IS NOT NULL AND mc.shopifyVariantId <> '''' WHERE par.fk_product_parent IS NULL AND mc.id IS NULL AND COALESCE(cp.tosell, 1) <> 0 GROUP BY par.id) gap ON gap.gap_sync_id = sync.id SET sync.last_content_sync = NULL, sync.tms = sync.tms WHERE sync.fk_product_parent IS NULL AND sync.entity = COALESCE(@doli2shop_migration_entity, sync.entity) AND sync.shopifyProductId NOT IN ('''', ''0'') AND LEFT(sync.shopifyProductId, 10) <> ''TEMP_LOCK_'' AND sync.last_content_sync IS NOT NULL AND (COALESCE(sync.last_sync_status, '''') <> ''pending'' OR sync.sync_lock < DATE_SUB(NOW(), INTERVAL 5 MINUTE))',
                   'SELECT "Catch-up of partial variant mapping skipped: llx_doli2shop_products / llx_product / llx_product_attribute_combination missing"');
PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
SET @doli2shop_catchup_rows := IF(@core_tables = 3, ROW_COUNT(), NULL);
DEALLOCATE PREPARE stmt;

-- ============================================================================
-- FIN DE LA MIGRATION
-- ============================================================================
