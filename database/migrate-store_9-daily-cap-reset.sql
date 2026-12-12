-- Altbestand: früherer Admin-Reset für das Punkte-Tageslimit.
-- `daily_cap_reset_at` wird von der Anwendung nur noch angezeigt. Er startet
-- das Tagesfenster nicht mehr neu; Punkte, XP und die Buchungshistorie bleiben
-- unverändert. Idempotent: die Spalte wird nur ergänzt, wenn sie fehlt.

SET NAMES utf8mb4;

SET @tbl_exists := (
  SELECT COUNT(*) FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_stats'
);
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_stats' AND COLUMN_NAME = 'daily_cap_reset_at'
);
SET @ddl := IF(@tbl_exists = 0 OR @col_exists > 0,
  'SELECT 1',
  'ALTER TABLE user_stats ADD COLUMN daily_cap_reset_at DATETIME NULL DEFAULT NULL AFTER level');
PREPARE nexus_cap_stmt FROM @ddl;
EXECUTE nexus_cap_stmt;
DEALLOCATE PREPARE nexus_cap_stmt;
