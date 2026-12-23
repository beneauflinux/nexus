-- ============================================================================
--  Dashboard-Reihenfolge (eigenes Profil)
-- ============================================================================
--  Jeder Nutzer legt selbst fest, in welcher Reihenfolge die vier Karten
--  Tages-Challenge, Quests, Lieblingsspiele und Freunde auf dem eigenen
--  Profil stehen. Gespeichert wird eine kommagetrennte Schlüsselliste;
--  leer oder fehlend bedeutet die Standardreihenfolge
--  (daily,quests,favorites,friends).
--  Wiederholbar über CREATE TABLE IF NOT EXISTS.
-- ============================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS user_dashboard_layout (
  user_id    INT UNSIGNED NOT NULL,
  card_order VARCHAR(64)  NOT NULL DEFAULT '',
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_dashboard_layout_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
