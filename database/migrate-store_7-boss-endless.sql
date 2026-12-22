-- Endlos-Bosse für Flattervogel und Stack Tower.
-- Die Ziele selbst stehen im Code (includes/flappy.php, includes/stack.php):
-- 20 Röhren/Blöcke bezwingen den Boss, 100 sind die Meistermarke. Diese
-- Migration aktualisiert nur die Achievement-Texte und ergänzt die beiden
-- 100er-Erfolge. Der Stack-Boss-Erfolg gibt seit
-- migrate-store_8-stack-boss-reward.sql 10/10; der Wert steht auch hier,
-- damit ein erneuter Lauf ihn nicht auf 150 zurücksetzt.

INSERT INTO achievements
  (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
VALUES
  ('boss_flappy', 'Boss: Flattervogel', 'Erreiche im Boss-Modus von Flattervogel 20 Röhren.', 'mask', 'boss:flappy', 1, 150, 150, 82),
  ('boss_stack',  'Boss: Stack Tower',  'Baue im Boss-Modus von Stack Tower 20 Blöcke.',      'mask', 'boss:stack',  1,  10,  10, 83),
  ('boss100_flappy', 'Boss-Meister: Flattervogel', 'Fliege im Boss-Modus von Flattervogel 100 Röhren.', 'crown', 'bossmax:flappy', 100, 300, 300, 84),
  ('boss100_stack',  'Boss-Meister: Stack Tower',  'Baue im Boss-Modus von Stack Tower 100 Blöcke.',    'crown', 'bossmax:stack',  100, 300, 300, 85)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  description = VALUES(description),
  icon = VALUES(icon),
  condition_type = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward = VALUES(points_reward),
  xp_reward = VALUES(xp_reward),
  sort_order = VALUES(sort_order);
