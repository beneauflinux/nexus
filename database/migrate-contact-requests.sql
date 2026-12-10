-- --------------------------------------------------------------------------
-- Kontaktanfragen über das öffentliche Kontaktformular
-- Idempotent: kann ohne Datenverlust mehrfach ausgeführt werden.
-- --------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS contact_requests (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED    NULL DEFAULT NULL,
  name        VARCHAR(120)    NOT NULL,
  email       VARCHAR(190)    NOT NULL,
  topic       VARCHAR(32)     NOT NULL DEFAULT 'general',
  subject     VARCHAR(160)    NOT NULL,
  message     TEXT            NOT NULL,
  status      ENUM('new','read','done') NOT NULL DEFAULT 'new',
  ip_hash     CHAR(64)        NOT NULL DEFAULT '',
  created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  read_at     DATETIME        NULL DEFAULT NULL,
  handled_at  DATETIME        NULL DEFAULT NULL,
  handled_by  INT UNSIGNED    NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_contact_status (status, created_at),
  KEY idx_contact_ip (ip_hash, created_at),
  KEY idx_contact_email (email),
  KEY idx_contact_created (created_at),
  CONSTRAINT fk_contact_user
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_contact_handler
    FOREIGN KEY (handled_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
