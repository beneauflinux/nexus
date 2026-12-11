-- ============================================================================
--  Sperre mit Grund und optionalem Ende
-- ============================================================================
--  Bisher war is_active = 0 eine stille Sperre. Der Admin kann jetzt einen
--  Grund und ein optionales Enddatum hinterlegen; beides sieht der Nutzer
--  nach der Passwortprüfung beim Login.
--
--  Wiederholbar über information_schema, damit ein erneuter Lauf nach einem
--  Teilabbruch nicht an "Duplicate column" scheitert.
-- ============================================================================

SET NAMES utf8mb4;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'users'
     AND COLUMN_NAME = 'blocked_reason'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE users ADD COLUMN blocked_reason VARCHAR(300) NULL DEFAULT NULL AFTER is_active',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'users'
     AND COLUMN_NAME = 'blocked_until'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE users ADD COLUMN blocked_until DATETIME NULL DEFAULT NULL AFTER blocked_reason',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;
