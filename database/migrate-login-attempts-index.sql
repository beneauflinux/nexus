-- ============================================================================
--  Migration: Index für das Aufräumen alter Login-Versuche
--
--  login_lock_remaining() löscht bei jedem Login-Versuch Einträge, die älter
--  als ein Tag sind. Der bestehende Index beginnt mit ip und deckt diese
--  Abfrage nicht ab; ohne eigenen Index wird daraus ein Full Scan.
--
--  Wiederholbar: Der Index wird nur angelegt, wenn er fehlt.
--
--  Ausführen z. B.:
--    php scripts/migrate.php
-- ============================================================================

SET NAMES utf8mb4;

SET @has_index := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'login_attempts'
     AND INDEX_NAME = 'idx_la_time'
);
SET @ddl := IF(@has_index = 0,
  'ALTER TABLE login_attempts ADD KEY idx_la_time (attempted_at)',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;
