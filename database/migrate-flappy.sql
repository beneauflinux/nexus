-- ============================================================================
--  Migration: Flattervogel (Flappy-Bird-Nachbau) – Schritt 1
--  Nur für eine BESTEHENDE Datenbank ausführen – neue Installationen nutzen
--  bereits database/database.sql.
--
--  Ausführen z. B.:
--    mysql -u USER -p DATENBANK < database/migrate-flappy.sql
--  oder im phpMyAdmin unter "SQL" einfügen.
--
--  Die Migration ist wiederholbar (idempotent): vorhandene Einträge werden
--  aktualisiert, nichts wird doppelt angelegt.
-- ============================================================================

SET NAMES utf8mb4;

-- 1) Spiel registrieren -------------------------------------------------------
INSERT INTO games (game_key, name, description, category, cover_key, score_label, score_mode, score_direction, sort_order) VALUES
('flappy', 'Flattervogel',
 'Ein Flügelschlag, ein Tipp zu viel – fliege durch die Lücken zwischen den Röhren und sammle so viele wie möglich. Jede Runde wird serverseitig nachgespielt.',
 'Arcade', 'flappy', 'Höchste Röhrenzahl', 'best', 'desc', 9)
ON DUPLICATE KEY UPDATE
  name            = VALUES(name),
  description     = VALUES(description),
  category        = VALUES(category),
  cover_key       = VALUES(cover_key),
  score_label     = VALUES(score_label),
  score_mode      = VALUES(score_mode),
  score_direction = VALUES(score_direction),
  sort_order      = VALUES(sort_order),
  is_active       = 1;

-- 2) Erfolge ------------------------------------------------------------------
INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order) VALUES
('flappy_first', 'Erster Flug',     'Spiele deine erste Runde Flattervogel.',      'bird', 'gameplays:flappy', 1,     30,  30, 47),
('flappy_10',    'Röhrenflieger',   'Flog in einer Runde durch 10 Röhren.',          'feather', 'gamemaxscore:flappy', 10, 70,  70, 48),
('flappy_25',    'Windläufer',      'Flog in einer Runde durch 25 Röhren.',          'wind', 'gamemaxscore:flappy', 25, 120, 120, 49),
('flappy_50',    'Röhrenlegende',   'Flog in einer Runde durch 50 Röhren.',          'trophy', 'flagcount:flappy:1', 1,  180, 180, 50)
ON DUPLICATE KEY UPDATE
  name            = VALUES(name),
  description     = VALUES(description),
  icon            = VALUES(icon),
  condition_type  = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward   = VALUES(points_reward),
  xp_reward       = VALUES(xp_reward),
  sort_order      = VALUES(sort_order);
