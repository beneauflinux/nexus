-- Daily-Wertung: gekaufte Sudoku-Tipps markieren.
--
-- Eigene Migration, weil migrate-store.sql auf bestehenden Installationen
-- bereits als ausgeführt registriert sein kann. Wiederholbar über
-- information_schema, damit ein Teilabbruch gefahrlos erneut laufen darf.

SET NAMES utf8mb4;

SET @tbl_exists := (
  SELECT COUNT(*) FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_attempts'
);
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_attempts' AND COLUMN_NAME = 'assisted'
);
SET @ddl := IF(@tbl_exists = 0 OR @col_exists > 0,
  'SELECT 1',
  'ALTER TABLE daily_attempts ADD COLUMN assisted TINYINT(1) NOT NULL DEFAULT 0 AFTER points');
PREPARE nexus_store_daily_stmt FROM @ddl;
EXECUTE nexus_store_daily_stmt;
DEALLOCATE PREPARE nexus_store_daily_stmt;