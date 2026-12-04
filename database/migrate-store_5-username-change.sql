-- Benutzername ändern: Die erste Änderung ist kostenlos, jede weitere wird
-- mit Punkten bezahlt. Der Zähler bleibt bei manuellen Admin-Änderungen außen
-- vor, weil nur Änderungen über das Profil inkrementiert werden.
--
-- Wiederholbar über information_schema, damit ein erneuter Lauf nach einem
-- Teilabbruch nicht an "Duplicate column" scheitert.

SET NAMES utf8mb4;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'users'
     AND COLUMN_NAME = 'username_changes'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE users ADD COLUMN username_changes INT UNSIGNED NOT NULL DEFAULT 0 AFTER avatar',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;