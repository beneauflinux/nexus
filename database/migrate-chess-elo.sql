-- ============================================================================
--  Migration: Schach-Elo + Zeitkontrollen (v1.6.0)
--  Nur für eine BESTEHENDE Datenbank ausführen – neue Installationen nutzen
--  bereits database/database.sql.
--
--  Ausführen z. B.:
--    mysql -u USER -p DATENBANK < database/migrate-chess-elo.sql
--  oder im phpMyAdmin unter "SQL" einfügen.
-- ============================================================================

-- 1) Elo-Tabellen ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS chess_ratings (
  user_id      INT UNSIGNED NOT NULL,
  bullet       INT NOT NULL DEFAULT 1200,
  blitz        INT NOT NULL DEFAULT 1200,
  rapid        INT NOT NULL DEFAULT 1200,
  bullet_games INT NOT NULL DEFAULT 0,
  blitz_games  INT NOT NULL DEFAULT 0,
  rapid_games  INT NOT NULL DEFAULT 0,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_chess_rating_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chess_rating_history (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id          INT UNSIGNED NOT NULL,
  category         VARCHAR(10) NOT NULL,
  rating_before    INT NOT NULL,
  rating_after     INT NOT NULL,
  delta            INT NOT NULL,
  opponent_rating  INT NOT NULL,
  opponent_user_id INT UNSIGNED NULL,
  match_id         BIGINT UNSIGNED NULL,
  result           ENUM('win','draw','loss') NOT NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_chess_hist_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_chess_hist_opponent FOREIGN KEY (opponent_user_id) REFERENCES users (id) ON DELETE SET NULL,
  KEY idx_chess_hist_user (user_id, created_at),
  KEY idx_chess_hist_match (match_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Einstellungen einer Einladung (Zeitkontrolle + gewertet/freundschaftlich)
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'game_rooms'
     AND COLUMN_NAME = 'settings_json'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE game_rooms ADD COLUMN settings_json TEXT NULL AFTER title',
  'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3) Alle bestehenden Nutzer starten bei 1200 (Bullet/Blitz/Schnellschach) --
INSERT IGNORE INTO chess_ratings (user_id) SELECT id FROM users;

-- 4) Spielbeschreibung aktualisieren ---------------------------------------
UPDATE games
   SET description = 'Klassisches Schach gegen Stockfish oder Freunde – mit Bullet-, Blitz- und Schnellschach-Elo, eigener Zeitkontrolle, Übungs- und Freundschaftsspielen.'
 WHERE game_key = 'chess';
