-- ============================================================================
--  Migration: Asynchrone Newsletter-Warteschlange + Willkommens-Retry
--
--  Kampagnen werden nicht mehr im Admin-Request versendet. Der Admin legt
--  eine Kampagne mit Status 'queued' an; ein CLI-Worker (Plesk-Cron) holt
--  sie in Batches ab. Jeder Empfänger bekommt eine eigene Zeile, damit ein
--  abgebrochener Lauf ohne Doppelversand fortgesetzt werden kann.
--
--  Newsletter-Abonnenten tragen den Willkommensstatus. Die Bestätigung setzt
--  ihn auf 'pending'; der Worker versendet und wiederholt Fehlversuche. Nach
--  drei automatischen Versuchen bleibt der Job als 'failed' für den Admin
--  sichtbar und kann dort erneut eingereiht werden.
--
--  Wiederholbar: Spalten/Indexe werden nur ergänzt, wenn sie fehlen.
-- ============================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------- Abonnenten
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_subscribers'
     AND COLUMN_NAME = 'welcome_status'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE newsletter_subscribers ADD COLUMN welcome_status ENUM(''pending'',''sending'',''sent'',''failed'') NULL DEFAULT NULL AFTER unsubscribed_at',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_subscribers'
     AND COLUMN_NAME = 'welcome_attempts'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE newsletter_subscribers ADD COLUMN welcome_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER welcome_status',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_subscribers'
     AND COLUMN_NAME = 'welcome_last_error'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE newsletter_subscribers ADD COLUMN welcome_last_error VARCHAR(255) NULL DEFAULT NULL AFTER welcome_attempts',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_subscribers'
     AND COLUMN_NAME = 'welcome_last_attempt_at'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE newsletter_subscribers ADD COLUMN welcome_last_attempt_at DATETIME NULL DEFAULT NULL AFTER welcome_last_error',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_subscribers'
     AND COLUMN_NAME = 'welcome_next_attempt_at'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE newsletter_subscribers ADD COLUMN welcome_next_attempt_at DATETIME NULL DEFAULT NULL AFTER welcome_last_attempt_at',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_subscribers'
     AND COLUMN_NAME = 'welcome_sent_at'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE newsletter_subscribers ADD COLUMN welcome_sent_at DATETIME NULL DEFAULT NULL AFTER welcome_next_attempt_at',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @index_exists := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_subscribers'
     AND INDEX_NAME = 'idx_nl_welcome_due'
);
SET @ddl := IF(@index_exists = 0,
  'ALTER TABLE newsletter_subscribers ADD KEY idx_nl_welcome_due (welcome_status, welcome_next_attempt_at)',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

-- ---------------------------------------------------------------- Kampagnen
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_campaigns'
     AND COLUMN_NAME = 'started_at'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE newsletter_campaigns ADD COLUMN started_at DATETIME NULL DEFAULT NULL AFTER sent_at',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_campaigns'
     AND COLUMN_NAME = 'finished_at'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE newsletter_campaigns ADD COLUMN finished_at DATETIME NULL DEFAULT NULL AFTER started_at',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_campaigns'
     AND COLUMN_NAME = 'heartbeat_at'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE newsletter_campaigns ADD COLUMN heartbeat_at DATETIME NULL DEFAULT NULL AFTER finished_at',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_campaigns'
     AND COLUMN_NAME = 'worker_token'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE newsletter_campaigns ADD COLUMN worker_token CHAR(32) NULL DEFAULT NULL AFTER heartbeat_at',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_campaigns'
     AND COLUMN_NAME = 'recipients_skipped'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE newsletter_campaigns ADD COLUMN recipients_skipped INT UNSIGNED NOT NULL DEFAULT 0 AFTER recipients_failed',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

-- Statuswerte für die Warteschlange ergänzen. MODIFY ist wiederholbar.
ALTER TABLE newsletter_campaigns
  MODIFY COLUMN status ENUM('queued','sending','sent','partial','failed','cancelled')
  NOT NULL DEFAULT 'queued';

-- ---------------------------------------------------------------- Empfänger
CREATE TABLE IF NOT EXISTS newsletter_campaign_recipients (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  campaign_id INT UNSIGNED NOT NULL,
  user_id     INT UNSIGNED NULL DEFAULT NULL,
  email       VARCHAR(190) NOT NULL,
  status      ENUM('pending','sending','sent','failed','skipped','uncertain') NOT NULL DEFAULT 'pending',
  attempts    TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_error  VARCHAR(255) NULL DEFAULT NULL,
  locked_at   DATETIME NULL DEFAULT NULL,
  sent_at     DATETIME NULL DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_nl_recipient (campaign_id, user_id),
  KEY idx_nl_recipient_queue (campaign_id, status, id),
  CONSTRAINT fk_nl_recipient_campaign FOREIGN KEY (campaign_id) REFERENCES newsletter_campaigns (id) ON DELETE CASCADE,
  CONSTRAINT fk_nl_recipient_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @index_exists := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'newsletter_campaign_recipients'
     AND INDEX_NAME = 'idx_nl_recipient_status'
);
SET @ddl := IF(@index_exists = 0,
  'ALTER TABLE newsletter_campaign_recipients ADD KEY idx_nl_recipient_status (status)',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

-- Alte, beim Deploy hängende Läufe sind ohne Empfänger-Snapshots nicht
-- fortsetzbar. Sie werden ehrlich als fehlgeschlagen markiert. Kampagnen mit
-- Empfängerzeilen gehören zur neuen Warteschlange und bleiben unangetastet.
UPDATE newsletter_campaigns c
   SET c.status = 'failed',
       c.sent_at = COALESCE(c.sent_at, NOW()),
       c.finished_at = COALESCE(c.finished_at, c.sent_at, NOW())
 WHERE c.status = 'sending'
   AND c.sent_at IS NULL
   AND NOT EXISTS (
       SELECT 1 FROM newsletter_campaign_recipients r WHERE r.campaign_id = c.id
   );

-- Bestehende aktive Abos nicht rückwirkend mit Willkommensmails belasten.
-- Nur neue Bestätigungen setzen welcome_status = 'pending'.