-- ============================================================================
--  Migration: Newsletter (Double-Opt-in, Abmeldung, Versandprotokoll)
--
--  newsletter_subscribers: ein Datensatz pro Nutzer, der im Profil zugestimmt
--  hat. status = pending bis zum Klick auf den Bestätigungslink, danach active.
--  Der Token dient nur Bestätigung und Abmeldung, nicht dem Login.
--
--  newsletter_campaigns: Protokoll der über den Admin-Bereich versendeten
--  Newsletter inklusive Empfängerzahlen.
--
--  Wiederholbar: CREATE TABLE IF NOT EXISTS.
--
--  Ausführen z. B.:
--    php scripts/migrate.php
-- ============================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS newsletter_subscribers (
  user_id         INT UNSIGNED NOT NULL,
  email           VARCHAR(190) NOT NULL,
  status          ENUM('pending','active','unsubscribed') NOT NULL DEFAULT 'pending',
  token           CHAR(64)     NOT NULL,
  consent_at      DATETIME     NOT NULL,
  consent_ip      VARBINARY(16) NULL DEFAULT NULL,
  last_mail_at    DATETIME     NULL DEFAULT NULL,
  confirmed_at    DATETIME     NULL DEFAULT NULL,
  unsubscribed_at DATETIME     NULL DEFAULT NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  UNIQUE KEY uq_nl_token (token),
  KEY idx_nl_status (status),
  CONSTRAINT fk_nl_subscriber_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS newsletter_campaigns (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  subject           VARCHAR(190) NOT NULL,
  body_text         MEDIUMTEXT   NOT NULL,
  send_token        CHAR(64)     NULL DEFAULT NULL,
  created_by        INT UNSIGNED NULL DEFAULT NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at           DATETIME     NULL DEFAULT NULL,
  status            ENUM('sending','sent','partial','failed') NOT NULL DEFAULT 'sending',
  recipients_total  INT UNSIGNED NOT NULL DEFAULT 0,
  recipients_sent   INT UNSIGNED NOT NULL DEFAULT 0,
  recipients_failed INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_nl_campaign_token (send_token),
  KEY idx_nl_campaign_sent (sent_at),
  CONSTRAINT fk_nl_campaign_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
