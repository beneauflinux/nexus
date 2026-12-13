-- Startverhalten für Solo-Runden: 1 = automatisch, 0 = erst nach Klick.
-- Die Spalte wird bewusst ohne AFTER ergänzt, damit ältere Datenbanken ohne
-- einzelne Nachbarspalten die Migration trotzdem ausführen können.
-- Wiederholbar über information_schema.

SET NAMES utf8mb4;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'users'
     AND COLUMN_NAME = 'game_autostart'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE users ADD COLUMN game_autostart TINYINT(1) NOT NULL DEFAULT 1',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;
