-- ============================================================================
-- Migration Doli2Shop : 2.6.11 -> 2.6.12
--
-- Date        : 2026-12-14
-- Version     : 2.6.12
-- Description : Hotfix 2.6.12 (story expedition-kits-faussees-reparation-automatique) : arme la reparation AUTOMATIQUE, UNE seule fois par
--               entite, des expeditions de kits faussees avant la 2.6.11 (cœurs 23/24 : lignes regroupees sous une cle nulle). Pose la constante
--               DOLI2SHOP_KIT_REPAIR_STATE de l'entite a 'pending' ; la reparation elle-meme est executee par le CRON « Rattrapage expeditions
--               manquantes » (ShopifyFulfillmentCatchupCron, KitExpeditionRepair) ou, s'il est desactive, par « Rattrapage des commandes » ; elle fait
--               passer l'etat de pending a running puis done (ou halted). Cette migration est executee a l'activation du module OU, sans reactivation,
--               par le premier passage d'un travail planifie (KitExpeditionRepair::ensureArmed(), qui execute avant elle 2.6.10_2.6.11 si besoin).
--               DML SEULE (aucun DDL : la table du registre est dans llx_doli2shop_expedition_repairs.sql).
-- Author      : P'tite Tete
-- Copyright   : 2024-2026 P'tite Tete
-- License     : GPL v3+
--
-- ENTITE : la migration est enregistree PAR ENTITE (llx_doli2shop_migrations, cle migration_version + entity). Elle ne touche que l'entite
--   en cours d'activation, lue dans la variable de session @doli2shop_migration_entity posee par MigrationManager::executeMigration() juste
--   avant les requetes (fail-closed : si le SET echoue, la migration n'est pas executee). Sans cette variable (fichier rejoue a la main, hors
--   MigrationManager) : AUCUNE ligne n'est ecrite (NULL ne correspond a aucune entite) ; rejeu manuel : poser d'abord
--   « SET @doli2shop_migration_entity = <entite>; » dans la meme connexion, puis le fichier.
-- NOM DU FICHIER : volontairement PAS « update_*.sql » (DolibarrModules::_load_tables() rejoue a chaque activation, sans historique ni variable
--   d'entite, tout fichier dont le nom commence par llx_, functions, data ou update). « catchup_* » ne tourne que par MigrationManager : une
--   reactivation ne remet jamais 'pending'.
-- IDEMPOTENCE : INSERT ... ON DUPLICATE KEY UPDATE name = name (la cle unique de llx_const est (name, entity, type)) ; jamais IF NOT EXISTS.
-- ============================================================================

INSERT INTO llx_const (name, entity, value, type, visible, note, tms)
SELECT 'DOLI2SHOP_KIT_REPAIR_STATE', @doli2shop_migration_entity, 'pending', 'chaine', 0, 'Doli2Shop 2.6.12 : etat de la reparation automatique des expeditions de kits faussees (pending, running, done, halted)', NOW()
FROM (SELECT 1 AS one) AS single_row
WHERE @doli2shop_migration_entity IS NOT NULL
ON DUPLICATE KEY UPDATE name = name;
