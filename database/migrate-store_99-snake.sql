-- ============================================================================
--  Snake: Schwierigkeitsstufen, Boss-Modus und Erfolge
--  Für bestehende Datenbanken. Neue Installationen nutzen database/database.sql.
--
--  Der Dateiname sortiert bewusst nach migrate-store_8-boss-title.sql:
--  Sonst würde die ältere Migration den boss_all-Text wieder überschreiben.
--  Die Migration ist idempotent.
-- ============================================================================

SET NAMES utf8mb4;

-- 1) Spiel registrieren -------------------------------------------------------
INSERT INTO games (game_key, name, description, category, cover_key, score_label, score_mode, score_direction, sort_order) VALUES
('snake', 'Snake',
 'Steuere die Schlange zu einem Futter nach dem anderen. Jeder Bissen macht sie länger – Wand, eigener Körper oder Hindernis beenden die Runde. Jede Runde wird serverseitig nachgespielt.',
 'Arcade', 'snake', 'Futter', 'best', 'desc', 16)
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

-- 2) Boss-Modus ---------------------------------------------------------------
-- Nur unkonfigurierte Standardzeilen aktivieren; Admin-Entscheidungen und
-- bereits gekaufte Bosse bleiben unangetastet.
UPDATE games
   SET boss_enabled = 1, boss_price = 500, boss_min_level = 5
 WHERE game_key = 'snake'
   AND boss_enabled = 0
   AND boss_price = 0
   AND boss_min_level = 1;

-- 3) Erfolge ------------------------------------------------------------------
INSERT INTO achievements
  (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
VALUES
  ('snake_first',      'Erste Schlange',        'Spiele deine erste Runde Snake.',                       'snake', 'gameplays:snake',     1,  30,  30, 87),
  ('snake_10',         'Zehn Bissen',           'Sammle in einer Runde 10 Futter.',                      'apple', 'gamemaxscore:snake', 10,  70,  70, 88),
  ('snake_25',         'Lange Schlange',        'Sammle in einer Runde 25 Futter.',                      'apple', 'gamemaxscore:snake', 25, 120, 120, 89),
  ('boss_snake',       'Boss: Snake',           'Erreiche im Boss-Modus von Snake 20 Futter.',           'mask', 'boss:snake',          1, 150, 150, 90),
  ('boss100_snake',    'Boss-Meister: Snake',   'Sammle im Boss-Modus von Snake 100 Futter.',            'crown', 'bossmax:snake',     100, 300, 300, 91)
ON DUPLICATE KEY UPDATE
  name            = VALUES(name),
  description     = VALUES(description),
  icon            = VALUES(icon),
  condition_type  = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward   = VALUES(points_reward),
  xp_reward       = VALUES(xp_reward),
  sort_order      = VALUES(sort_order);

-- 4) Boss-Bezwinger nennt jetzt alle vier Boss-Ziele -------------------------
UPDATE achievements
   SET description = 'Besiege Sudoku sowie 100 Röhren Flattervogel, 100 Blöcke Stack Tower und 100 Futter Snake im Boss-Modus.'
 WHERE ach_key = 'boss_all';
