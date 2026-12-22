-- ============================================================================
--  Migration: Kronendoku (Meowdoku / Star Battle mit Kronen)
--  Nur für eine BESTEHENDE Datenbank ausführen – neue Installationen nutzen
--  bereits database/database.sql.
--
--  Ausführen z. B.:
--    mysql -u USER -p DATENBANK < database/migrate-meowdoku.sql
--  oder im phpMyAdmin unter "SQL" einfügen.
--
--  Die Migration ist wiederholbar (idempotent): vorhandene Einträge werden
--  aktualisiert, nichts wird doppelt angelegt.
-- ============================================================================

SET NAMES utf8mb4;

-- 1) Spiel registrieren -------------------------------------------------------
INSERT INTO games (game_key, name, description, category, cover_key, score_label, score_mode, score_direction, sort_order) VALUES
('meowdoku', 'Kronendoku',
 'Setze genau eine Krone in jede Reihe, jede Spalte und jede Farbregion – ohne dass sich zwei Kronen berühren, auch nicht diagonal. Drei Herzen pro Rätsel, frische Rätsel und eine tägliche Challenge.',
 'Logik & Denken', 'meowdoku', 'Gelöste Rätsel', 'best', 'desc', 14)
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
('meowdoku_first',   'Erste Krone',       'Spiele deine erste Runde Kronendoku.',                        'crown', 'gameplays:meowdoku',    1,  30,  30, 73),
('meowdoku_10',      'Kronensammler',     'Löse in einer Runde 10 Kronendoku-Rätsel.',                   'diamond', 'gamemaxscore:meowdoku', 10, 80,  80, 74),
('meowdoku_25',      'Königliche Logik',  'Löse in einer Runde 25 Kronendoku-Rätsel.',                   'castle', 'gamemaxscore:meowdoku', 25, 150, 150, 75),
('meowdoku_perfect', 'Makellos',          'Löse ein Kronendoku-Rätsel ohne einen einzigen Herzverlust.', 'sparkles', 'flagcount:meowdoku:1',  1,  100, 100, 76)
ON DUPLICATE KEY UPDATE
  name            = VALUES(name),
  description     = VALUES(description),
  icon            = VALUES(icon),
  condition_type  = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward   = VALUES(points_reward),
  xp_reward       = VALUES(xp_reward),
  sort_order      = VALUES(sort_order);
