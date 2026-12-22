-- ============================================================================
--  Vitrine-Sichtbarkeit im Profil
-- ============================================================================
--  Zusätzlich zur Inventar-Sichtbarkeit legt jeder Nutzer selbst fest, wer
--  die Trophäen-Vitrine im Profil und die Mini-Vitrine außerhalb des Profils
--  sieht:
--    all     = alle Besucher, auch nicht angemeldete (Standard)
--    friends = nur bestätigte Freunde; Besitzer und Admins sehen sie immer
--
--  Wiederholbar über information_schema, damit der Runner die Datei nach einem
--  Teilabbruch erneut ausführen kann.
-- ============================================================================

SET NAMES utf8mb4;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'users'
     AND COLUMN_NAME = 'showcase_visibility'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE users ADD COLUMN showcase_visibility ENUM(''all'',''friends'') NOT NULL DEFAULT ''all'' AFTER inventory_visibility',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;
