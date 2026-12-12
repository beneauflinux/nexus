-- Zusatz-Tageslimit und Freipass statt eines vollen Resets.
--
-- `daily_cap_bonus` gilt nur am Datum in `daily_cap_bonus_date`. Ein neuer Tag
-- lässt den Zusatz automatisch verfallen; die Historie bleibt unverändert.
-- `daily_cap_free_pass_date` markiert einen Freipass für genau einen Tag.
-- Der Freipass gilt nur für Konten mit `users.is_test = 1` (Migration
-- migrate-test-accounts.sql).
--
-- Idempotent: Jede Spalte wird nur ergänzt, wenn sie fehlt.

SET NAMES utf8mb4;

SET @tbl_exists := (
  SELECT COUNT(*) FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_stats'
);

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_stats' AND COLUMN_NAME = 'daily_cap_bonus'
);
SET @ddl := IF(@tbl_exists = 0 OR @col_exists > 0,
  'SELECT 1',
  'ALTER TABLE user_stats ADD COLUMN daily_cap_bonus INT NOT NULL DEFAULT 0 AFTER level');
PREPARE nexus_cap_bonus_stmt FROM @ddl;
EXECUTE nexus_cap_bonus_stmt;
DEALLOCATE PREPARE nexus_cap_bonus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_stats' AND COLUMN_NAME = 'daily_cap_bonus_date'
);
SET @ddl := IF(@tbl_exists = 0 OR @col_exists > 0,
  'SELECT 1',
  'ALTER TABLE user_stats ADD COLUMN daily_cap_bonus_date DATE NULL DEFAULT NULL AFTER daily_cap_bonus');
PREPARE nexus_cap_bonus_date_stmt FROM @ddl;
EXECUTE nexus_cap_bonus_date_stmt;
DEALLOCATE PREPARE nexus_cap_bonus_date_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_stats' AND COLUMN_NAME = 'daily_cap_free_pass_date'
);
SET @ddl := IF(@tbl_exists = 0 OR @col_exists > 0,
  'SELECT 1',
  'ALTER TABLE user_stats ADD COLUMN daily_cap_free_pass_date DATE NULL DEFAULT NULL AFTER daily_cap_bonus_date');
PREPARE nexus_cap_free_pass_stmt FROM @ddl;
EXECUTE nexus_cap_free_pass_stmt;
DEALLOCATE PREPARE nexus_cap_free_pass_stmt;
