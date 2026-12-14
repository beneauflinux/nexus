-- Spiele-Einstellungen: Schnellstart und kürzere Animationen.
-- Global (users) und pro Spiel (user_game_settings, NULL = globaler Standard).
-- Wiederholbar über information_schema bzw. CREATE TABLE IF NOT EXISTS.

SET NAMES utf8mb4;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'users'
     AND COLUMN_NAME = 'game_quick_start'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE users ADD COLUMN game_quick_start TINYINT(1) NOT NULL DEFAULT 0',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'users'
     AND COLUMN_NAME = 'game_reduce_motion'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE users ADD COLUMN game_reduce_motion TINYINT(1) NOT NULL DEFAULT 0',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

CREATE TABLE IF NOT EXISTS user_game_settings (
  user_id       INT UNSIGNED NOT NULL,
  game_key      VARCHAR(40)  NOT NULL,
  quick_start   TINYINT(1)   NULL DEFAULT NULL,
  reduce_motion TINYINT(1)   NULL DEFAULT NULL,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, game_key),
  CONSTRAINT fk_user_game_settings_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
