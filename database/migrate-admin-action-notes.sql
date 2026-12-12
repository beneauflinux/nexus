-- Interne Notizen an Admin-Aktionen.
--
-- Eine Notiz gibt Kontext zu einer Sperre oder einer Tageslimit-Aktion,
-- zum Beispiel "watch", "Support-Fall" oder "Event-Gewinner". Sie ist nur im
-- Admin-Bereich sichtbar und wird nie an Nutzer ausgeliefert.
--
-- Aufbewahrung: `admin_log_cleanup_notes()` löscht den Notiztext nach
-- 180 Tagen. Der Protokolleintrag selbst bleibt erhalten.
--
-- Idempotent: Die Spalte wird nur ergänzt, wenn sie fehlt.

SET NAMES utf8mb4;

SET @tbl_exists := (
  SELECT COUNT(*) FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_actions'
);

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_actions' AND COLUMN_NAME = 'note'
);
SET @ddl := IF(@tbl_exists = 0 OR @col_exists > 0,
  'SELECT 1',
  'ALTER TABLE admin_actions ADD COLUMN note VARCHAR(200) NULL DEFAULT NULL AFTER details');
PREPARE nexus_admin_note_stmt FROM @ddl;
EXECUTE nexus_admin_note_stmt;
DEALLOCATE PREPARE nexus_admin_note_stmt;
