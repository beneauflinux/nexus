-- Testkonto-Kennzeichen für Freipässe.
--
-- Ein Freipass hebt das Tageslimit bis Mitternacht auf. Er ist nur für
-- Testkonten gedacht, nicht für normale Konten. `users.is_test` ist deshalb
-- standardmäßig 0; ein Admin setzt das Kennzeichen in der Nutzerverwaltung.
--
-- Idempotent: Die Spalte wird nur ergänzt, wenn sie fehlt.

SET NAMES utf8mb4;

SET @tbl_exists := (
  SELECT COUNT(*) FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
);

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'is_test'
);
SET @ddl := IF(@tbl_exists = 0 OR @col_exists > 0,
  'SELECT 1',
  'ALTER TABLE users ADD COLUMN is_test TINYINT(1) NOT NULL DEFAULT 0 AFTER role');
PREPARE nexus_user_is_test_stmt FROM @ddl;
EXECUTE nexus_user_is_test_stmt;
DEALLOCATE PREPARE nexus_user_is_test_stmt;
