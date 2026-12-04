-- Lieblingsspiel-Pin: speichert, welches Spiel ein Nutzer im Profil und oben
-- in der Spiele-Bibliothek anzeigt. Wiederholbar (CREATE TABLE IF NOT EXISTS).
--
-- Import: phpMyAdmin → Datenbank → Importieren, oder php scripts/migrate.php.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS user_showcase (
  user_id    INT UNSIGNED NOT NULL,
  game_id    INT UNSIGNED NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  KEY idx_showcase_game (game_id),
  CONSTRAINT fk_showcase_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_showcase_game FOREIGN KEY (game_id) REFERENCES games (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
