-- Quests: abgeholte Belohnungen pro Nutzer, Quest und Zeitraum.
-- Fortschritt selbst wird berechnet (game_scores/daily_attempts), hier steht
-- nur, was schon ausgezahlt wurde – der Primärschlüssel verhindert Doppelzahlung.

CREATE TABLE IF NOT EXISTS user_quest_claims (
  user_id        INT UNSIGNED NOT NULL,
  quest_key      VARCHAR(40)  NOT NULL,
  period_start   DATE         NOT NULL,
  points_awarded INT          NOT NULL DEFAULT 0,
  xp_awarded     INT          NOT NULL DEFAULT 0,
  claimed_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, quest_key, period_start),
  CONSTRAINT fk_quest_claims_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
