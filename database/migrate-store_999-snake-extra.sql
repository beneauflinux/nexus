-- ============================================================================
--  Snake: zwei Versionen (Original/Extra) und neue Erfolge
--  Für bestehende Datenbanken. Neue Installationen nutzen database/database.sql.
--  Die Migration ist idempotent.
-- ============================================================================

SET NAMES utf8mb4;

INSERT INTO achievements
  (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
VALUES
  ('snake_first',      'Erste Schlange',      'Spiele deine erste Runde Snake.',                                  'snake', 'gameplays:snake',                 1,  30,  30, 87),
  ('snake_10',         'Zehn Bissen',         'Sammle in einer Runde 10 Futter.',                                 'apple', 'gamemaxscore:snake',             10,  70,  70, 88),
  ('snake_25',         'Lange Schlange',      'Sammle in einer Runde 25 Futter.',                                 'apple', 'gamemaxscore:snake',             25, 120, 120, 89),
  ('boss_snake',       'Boss: Snake',         'Erreiche im Boss-Modus von Snake 20 Futter.',                      'mask', 'boss:snake',                      1, 150, 150, 90),
  ('boss100_snake',    'Boss-Meister: Snake', 'Sammle im Boss-Modus von Snake 100 Futter.',                       'crown', 'bossmax:snake',                 100, 300, 300, 91),
  ('snake_50',         'Fünfzig Bissen',      'Sammle in einer Runde 50 Futter.',                                 'trophy', 'gamemaxscore:snake',             50, 200, 200, 92),
  ('snake_gold',       'Goldjäger',           'Sammle in der Extra-Version einen Goldapfel.',                     'star', 'flagcount:snake:32',              1,  60,  60, 93),
  ('snake_rainbow',    'Regenbogen',          'Sammle in der Extra-Version eine Regenbogen-Frucht.',              'rainbow', 'flagcount:snake:64',              1, 100, 100, 94),
  ('snake_purist',     'Purist',              'Sammle 25 Futter in der Original-Version.',                        'leaf', 'variantmax:snake:original',      25, 150, 150, 95),
  ('snake_extra25',    'Extra-Läufer',        'Sammle 25 Futter in der Extra-Version.',                           'sparkles', 'variantmax:snake:extra',         25, 150, 150, 96),
  ('snake_food500',    'Futtersammler',       'Sammle insgesamt 500 Futter in Snake.',                            'box', 'sumscore:snake',                500, 250, 250, 97)
ON DUPLICATE KEY UPDATE
  name            = VALUES(name),
  description     = VALUES(description),
  icon            = VALUES(icon),
  condition_type  = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward   = VALUES(points_reward),
  xp_reward       = VALUES(xp_reward),
  sort_order      = VALUES(sort_order);
