-- ============================================================================
--  Ruhiger Modus / Hoher Kontrast
-- ============================================================================
--  Kostenlose Komfort-Option für die ganze Seite:
--    1 = ohne Hintergrundbilder und mit stärkeren Kontrasten
--    0 = Standarddarstellung (Standard)
--
--  Gilt pro Konto und nicht pro Spiel. Wiederholbar über information_schema,
--  damit der Runner die Datei nach einem Teilabbruch erneut ausführen kann.
-- ============================================================================

SET NAMES utf8mb4;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'users'
     AND COLUMN_NAME = 'calm_mode'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE users ADD COLUMN calm_mode TINYINT(1) NOT NULL DEFAULT 0',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;
