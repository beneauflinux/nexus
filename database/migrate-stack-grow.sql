-- Stack Tower: Plattform wächst nach drei perfekten Treffern in Folge.
-- Neue Erfolge dafür (Bits der Stack-Flags in game_scores.aux_value):
--   8  = Plattform in der Runde gewachsen
--   16 = fünf perfekte Treffer in Folge
--   32 = neun perfekte Treffer in Folge

INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order) VALUES
('stack_grow',     'Plattform wächst', 'Lass die Plattform wachsen – drei perfekte Treffer in Folge.', 'sprout', 'flagcount:stack:8',  1,  70,  70, 60),
('stack_grow_3',   'Wachstumskur',     'Lass die Plattform in drei Runden wachsen.',                    'leaf', 'flagcount:stack:8',  3, 140, 140, 61),
('stack_streak5',  'Fünf in Serie',    'Fünf perfekte Treffer hintereinander in einer Runde.',          'flame', 'flagcount:stack:16', 1, 110, 110, 62),
('stack_streak9',  'Neun in Serie',    'Neun perfekte Treffer hintereinander in einer Runde.',          'sparkles', 'flagcount:stack:32', 1, 160, 160, 63)
ON DUPLICATE KEY UPDATE
  name             = VALUES(name),
  description      = VALUES(description),
  icon             = VALUES(icon),
  condition_type   = VALUES(condition_type),
  condition_value  = VALUES(condition_value),
  points_reward    = VALUES(points_reward),
  xp_reward        = VALUES(xp_reward),
  sort_order       = VALUES(sort_order);
