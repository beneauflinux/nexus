-- ============================================================================
--  Profil-Banner in gespeicherten Looks
-- ============================================================================
--  Ergänzt user_profile_looks und user_profile_look_previous um die Spalte
--  profile_banner. Gespeichert wird nur der Schlüssel des Banners; beim
--  Anwenden prüft der Server Besitz und Katalog erneut.
--  Wiederholbar über information_schema. Fehlt eine Tabelle noch (ältere
--  Datenbank vor den Look-Migrationen), wird sie hier übersprungen; die
--  Look-Migrationen legen die Tabellen dann gleich mit der Spalte an.
-- ============================================================================

SET NAMES utf8mb4;

SET @looks_exists := (
  SELECT COUNT(*) FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'user_profile_looks'
);
SET @looks_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'user_profile_looks'
     AND COLUMN_NAME = 'profile_banner'
);
SET @ddl := IF(@looks_exists = 0 OR @looks_col > 0,
  'SELECT 1',
  'ALTER TABLE user_profile_looks ADD COLUMN profile_banner VARCHAR(64) NOT NULL DEFAULT '''' AFTER profile_theme');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @prev_exists := (
  SELECT COUNT(*) FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'user_profile_look_previous'
);
SET @prev_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'user_profile_look_previous'
     AND COLUMN_NAME = 'profile_banner'
);
SET @ddl := IF(@prev_exists = 0 OR @prev_col > 0,
  'SELECT 1',
  'ALTER TABLE user_profile_look_previous ADD COLUMN profile_banner VARCHAR(64) NOT NULL DEFAULT '''' AFTER profile_theme');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;
