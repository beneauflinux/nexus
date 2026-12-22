-- Boss-Modi für Flattervogel und Stack Tower sowie je ein Boss-Erfolg.
-- Idempotent: vorhandene Admin-Preise und bereits vergebene Erfolge bleiben.
-- Nur unkonfigurierte Standardzeilen werden aktiviert. Eine bewusst
-- deaktivierte Zeile erkennt man am gesetzten Mindestlevel (nicht 1); so
-- überschreibt die Migration keine Admin-Entscheidung.

UPDATE games
   SET boss_enabled = 1, boss_price = 500, boss_min_level = 5
 WHERE game_key IN ('flappy', 'stack')
   AND boss_enabled = 0
   AND boss_price = 0
   AND boss_min_level = 1
   -- Wer den Boss bereits besitzt, war offensichtlich konfiguriert.
   AND NOT EXISTS (
       SELECT 1 FROM user_entitlements ue
        WHERE ue.item_key = CONCAT('boss:', games.id)
   );

INSERT IGNORE INTO achievements
  (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
VALUES
  ('boss_sudoku', 'Boss: Sudoku',       'Bezwinge den Boss-Modus von Sudoku.',       'mask', 'boss:sudoku', 1, 150, 150, 81),
  ('boss_flappy', 'Boss: Flattervogel', 'Meistere den Boss-Modus von Flattervogel.', 'mask', 'boss:flappy', 1, 150, 150, 82),
  ('boss_stack',  'Boss: Stack Tower',  'Bezwinge den Boss-Modus von Stack Tower.',  'mask', 'boss:stack',  1,  10,  10, 83);