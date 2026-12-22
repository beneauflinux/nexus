-- Verdienter Boss-Titel.
-- Der Erfolg prüft die drei bestehenden Boss-Ziele (Sudoku-Sieg, 100 Röhren
-- Flattervogel, 100 Blöcke Stack Tower) und schaltet über
-- achievement_reward_items() den Titel title_boss frei. Der Titel selbst ist
-- standardmäßig nicht im Verkauf und kann im Admin-Menü verwaltet werden.
-- Idempotent: vorhandene Erfolge bleiben erhalten.

INSERT INTO achievements
  (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
VALUES
  ('boss_all', 'Boss-Bezwinger', 'Besiege Sudoku sowie 100 Röhren Flattervogel und 100 Blöcke Stack Tower im Boss-Modus.', 'trophy', 'bossall', 1, 500, 500, 86)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  description = VALUES(description),
  icon = VALUES(icon),
  condition_type = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward = VALUES(points_reward),
  xp_reward = VALUES(xp_reward),
  sort_order = VALUES(sort_order);
