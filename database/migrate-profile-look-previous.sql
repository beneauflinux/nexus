-- ============================================================================
--  Vorheriger Profil-Look (Schnellwechsel und Fehlklick zurücknehmen)
-- ============================================================================
--  Speichert je Nutzer den Stand vor dem letzten Wechsel aus einem
--  gespeicherten Look oder dem Zufalls-Look. Der Look enthält nur Verweise;
--  beim Wiederherstellen prüft der Server Besitz und Katalog erneut.
--  Wiederholbar über CREATE TABLE IF NOT EXISTS.
-- ============================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS user_profile_look_previous (
  user_id          INT UNSIGNED NOT NULL,
  avatar           VARCHAR(4)   NOT NULL DEFAULT '',
  avatar_frame     VARCHAR(64)  NOT NULL DEFAULT '',
  profile_theme    VARCHAR(64)  NOT NULL DEFAULT '',
  profile_banner   VARCHAR(64)  NOT NULL DEFAULT '',
  profile_decor    VARCHAR(64)  NOT NULL DEFAULT '',
  title            VARCHAR(64)  NOT NULL DEFAULT '',
  name_effect      VARCHAR(64)  NOT NULL DEFAULT '',
  showcase         TINYINT(1)   NOT NULL DEFAULT 0,
  showcase_game_id INT UNSIGNED NULL DEFAULT NULL,
  saved_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  KEY idx_profile_look_prev_game (showcase_game_id),
  CONSTRAINT fk_profile_look_prev_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_profile_look_prev_game FOREIGN KEY (showcase_game_id) REFERENCES games (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
