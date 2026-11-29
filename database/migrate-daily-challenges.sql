-- ============================================================================
--  Migration: Tägliche Challenge
--  Version: 1.9.3
--
--  Drei Tabellen:
--   daily_challenges   – ein Seed pro Tag und Spiel (für alle Spieler gleich)
--   daily_attempts     – genau ein Versuch pro Spieler, Spiel und Tag
--   user_daily_streaks – globale Serie über alle Spiele
--
--  Nur für eine BESTEHENDE Datenbank ausführen – neue Installationen nutzen
--  bereits database/database.sql. Die Migration ist wiederholbar.
--
--  Ausführen z. B.:
--    mysql -u USER -p DATENBANK < database/migrate-daily-challenges.sql
--  oder im phpMyAdmin unter "SQL" einfügen.
-- ============================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS daily_challenges (
  challenge_date DATE         NOT NULL,
  game_key       VARCHAR(40)  NOT NULL,
  difficulty     ENUM('easy','medium','hard') NOT NULL DEFAULT 'medium',
  seed           INT UNSIGNED NOT NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (challenge_date, game_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS daily_attempts (
  challenge_date DATE            NOT NULL,
  game_key       VARCHAR(40)     NOT NULL,
  user_id        INT UNSIGNED    NOT NULL,
  session_id     BIGINT UNSIGNED NOT NULL,
  started_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at    DATETIME        NULL DEFAULT NULL,
  score_value    INT             NULL DEFAULT NULL,
  points         INT             NULL DEFAULT NULL,
  detail_json    JSON            NULL,
  PRIMARY KEY (challenge_date, game_key, user_id),
  UNIQUE KEY uq_daily_session (session_id),
  KEY idx_daily_rank (challenge_date, game_key, score_value),
  CONSTRAINT fk_daily_attempt_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_daily_attempt_session FOREIGN KEY (session_id) REFERENCES game_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_daily_streaks (
  user_id        INT UNSIGNED NOT NULL,
  current_streak INT UNSIGNED NOT NULL DEFAULT 0,
  longest_streak INT UNSIGNED NOT NULL DEFAULT 0,
  last_date      DATE         NULL DEFAULT NULL,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_daily_streak_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
