-- ============================================================================
--  Migration: Newsletter-Härtung
--
--  Ergänzt den Zeitpunkt der letzten Bestätigungsmail (Drosselung) und einen
--  eindeutigen Versandtoken samt Status für Kampagnen. Damit können weder
--  Bestätigungsmails beliebig oft ausgelöst noch Newsletter per Doppelklick
--  doppelt versendet werden.
--
--  Wiederholbar: Spalten und Index werden nur ergänzt, wenn sie fehlen.
-- ============================================================================

SET NAMES utf8mb4;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_subscribers'
     AND COLUMN_NAME = 'last_mail_at'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE newsletter_subscribers ADD COLUMN last_mail_at DATETIME NULL DEFAULT NULL AFTER consent_ip',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_campaigns'
     AND COLUMN_NAME = 'send_token'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE newsletter_campaigns ADD COLUMN send_token CHAR(64) NULL DEFAULT NULL AFTER body_text',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_campaigns'
     AND COLUMN_NAME = 'status'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE newsletter_campaigns ADD COLUMN status ENUM(''sending'',''sent'',''partial'',''failed'') NOT NULL DEFAULT ''sending'' AFTER sent_at',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @index_exists := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_campaigns'
     AND INDEX_NAME = 'uq_nl_campaign_token'
);
SET @ddl := IF(@index_exists = 0,
  'ALTER TABLE newsletter_campaigns ADD UNIQUE KEY uq_nl_campaign_token (send_token)',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

-- Bereits abgeschlossene Altkampagnen erhalten einen ehrlichen Status.
UPDATE newsletter_campaigns
   SET status = CASE
       WHEN sent_at IS NULL THEN 'failed'
       WHEN recipients_failed = 0 THEN 'sent'
       WHEN recipients_sent > 0 THEN 'partial'
       ELSE 'failed'
   END
 WHERE status = 'sending' AND sent_at IS NOT NULL;