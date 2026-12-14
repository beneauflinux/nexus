-- ============================================================================
--  Inventar-Sichtbarkeit im Profil
-- ============================================================================
--  Jeder Nutzer legt selbst fest, wer die Kosmetik-Liste auf dem Profil sieht:
--    all     = alle Besucher, auch nicht angemeldete (Standard)
--    friends = nur bestätigte Freunde
--
--  Wiederholbar über information_schema, damit der Runner die Datei nach einem
--  Teilabbruch erneut ausführen kann.
-- ============================================================================

SET NAMES utf8mb4;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'users'
     AND COLUMN_NAME = 'inventory_visibility'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE users ADD COLUMN inventory_visibility ENUM(''all'',''friends'') NOT NULL DEFAULT ''all'' AFTER last_seen',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;
