-- ============================================================================
--  Migration: Stack Tower (Turm aus Blöcken stapeln)
--  Nur für eine BESTEHENDE Datenbank ausführen – neue Installationen nutzen
--  bereits database/database.sql.
--
--  Ausführen z. B.:
--    mysql -u USER -p DATENBANK < database/migrate-stack.sql
--  oder im phpMyAdmin unter "SQL" einfügen.
--
--  Die Migration ist wiederholbar (idempotent): vorhandene Einträge werden
--  aktualisiert, nichts wird doppelt angelegt.
-- ============================================================================

SET NAMES utf8mb4;

-- 1) Spiel registrieren -------------------------------------------------------
INSERT INTO games (game_key, name, description, category, cover_key, score_label, score_mode, score_direction, sort_order) VALUES
('stack', 'Stack Tower',
 'Ein Block schwebt über dem Turm, du tippst im richtigen Moment. Was übersteht, wird abgeschnitten – jeder perfekte Treffer hält die Breite. Jede Runde wird serverseitig nachgespielt.',
 'Arcade', 'stack', 'Höchste Blockzahl', 'best', 'desc', 12)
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
('stack_first',   'Erster Turm',       'Spiele deine erste Runde Stack Tower.',                      'crane', 'gameplays:stack',    1,  30,  30, 56),
('stack_10',      'Zehn Blocks',       'Baue in einer Runde einen Turm aus 10 Blöcken.',              'bricks', 'gamemaxscore:stack', 10, 70,  70, 57),
('stack_25',      'Wolkenkratzer',     'Baue in einer Runde einen Turm aus 25 Blöcken.',              'city', 'gamemaxscore:stack', 25, 120, 120, 58),
('stack_perfect', 'Perfekt gestapelt', 'Stapel drei Blöcke in einer Runde ohne Versatz.',             'sparkles', 'flagcount:stack:1',  1,  180, 180, 59)
ON DUPLICATE KEY UPDATE
  name            = VALUES(name),
  description     = VALUES(description),
  icon            = VALUES(icon),
  condition_type  = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward   = VALUES(points_reward),
  xp_reward       = VALUES(xp_reward),
  sort_order      = VALUES(sort_order);
