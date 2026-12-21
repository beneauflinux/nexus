-- Trophäen-Vitrine: speichert bis zu drei gewählte Erfolge für den Profilkopf.
-- Wiederholbar (CREATE TABLE IF NOT EXISTS).
--
-- Der zusammengesetzte Fremdschlüssel auf user_achievements stellt sicher, dass
-- nur freigeschaltete Erfolge in der Vitrine stehen. Wird eine Freischaltung
-- oder ein Erfolg entfernt, verschwindet der Eintrag per Cascade.
--
-- Import: phpMyAdmin → Datenbank → Importieren, oder php scripts/migrate.php.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS user_trophy_showcase (
  user_id        INT UNSIGNED NOT NULL,
  achievement_id INT UNSIGNED NOT NULL,
  position       TINYINT UNSIGNED NOT NULL,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, position),
  UNIQUE KEY uq_trophy_achievement (user_id, achievement_id),
  KEY idx_trophy_achievement (achievement_id),
  CONSTRAINT fk_trophy_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_trophy_unlocked FOREIGN KEY (user_id, achievement_id)
    REFERENCES user_achievements (user_id, achievement_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
