-- ============================================================================
--  Migration: Index für die 7-Tage-Punkterangliste
--
--  Die Rangliste summiert positive Punktebuchungen der letzten sieben Tage.
--  Der bestehende Index beginnt mit user_id; für das Zeitfenster über alle
--  Spieler fehlt ein Index auf created_at.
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
     AND TABLE_NAME = 'point_transactions'
     AND INDEX_NAME = 'idx_ptx_created'
);
SET @ddl := IF(@has_index = 0,
  'ALTER TABLE point_transactions ADD KEY idx_ptx_created (created_at)',
  'SELECT 1');
PREPARE nexus_week_idx_stmt FROM @ddl;
EXECUTE nexus_week_idx_stmt;
DEALLOCATE PREPARE nexus_week_idx_stmt;
