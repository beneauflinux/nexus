-- ============================================================================
--  Migration: Tabelle für Passwort-Reset-Token
--
--  Gespeichert wird nur der SHA-256-Hash des Tokens (CHAR(64)); der Link mit
--  dem eigentlichen Token existiert ausschließlich in der E-Mail. Ein Token
--  gilt 60 Minuten und wird beim Einlösen als benutzt markiert.
--
--  Wiederholbar: CREATE TABLE IF NOT EXISTS.
--
--  Ausführen z. B.:
--    php scripts/migrate.php
-- ============================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS password_resets (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED NOT NULL,
  token_hash CHAR(64)     NOT NULL,
  created_at DATETIME     NOT NULL,
  expires_at DATETIME     NOT NULL,
  used_at    DATETIME     NULL DEFAULT NULL,
  request_ip VARBINARY(16) NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_pr_token (token_hash),
  KEY idx_pr_user (user_id),
  KEY idx_pr_expires (expires_at),
  CONSTRAINT fk_pr_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
