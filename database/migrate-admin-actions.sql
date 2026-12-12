-- ============================================================================
--  Protokoll der Admin-Aktionen
-- ============================================================================
--  Rollenwechsel, Sperren/Entsperren und Tageslimit-Aktionen werden dauerhaft
--  festgehalten. Die Benutzernamen stehen als Text in der Zeile, damit das
--  Protokoll auch nach einer Kontolöschung lesbar bleibt (kein Fremdschlüssel).
--
--  Wiederholbar über CREATE TABLE IF NOT EXISTS.
-- ============================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS admin_actions (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_id        INT UNSIGNED    NULL DEFAULT NULL,
  actor_username  VARCHAR(24)     NOT NULL,
  action          VARCHAR(32)     NOT NULL,
  target_id       INT UNSIGNED    NULL DEFAULT NULL,
  target_username VARCHAR(24)     NOT NULL,
  details         VARCHAR(500)    NULL DEFAULT NULL,
  created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_admin_actions_created (created_at),
  KEY idx_admin_actions_actor (actor_id),
  KEY idx_admin_actions_target (target_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
