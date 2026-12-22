-- Minesweeper als 17. Spiel mit Boss-Stufe, Erfolgen und verdienten Looks.
-- Idempotent: vorhandene Admin-Preise, Erfolge und Belohnungen bleiben erhalten.

SET NAMES utf8mb4;

INSERT INTO games
  (game_key, name, description, category, cover_key, score_label, score_mode, score_direction, sort_order)
VALUES
  ('minesweeper', 'Minesweeper',
   'Räume das Minenfeld, ohne eine Mine aufzudecken. Leicht, Mittel, Schwer und der Boss-Modus mit 30×16-Feld und 99 Minen. Jede Runde wird serverseitig geprüft.',
   'Logik & Denken', 'minesweeper', 'Bestzeit', 'best', 'asc', 17)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  description = VALUES(description),
  category = VALUES(category),
  cover_key = VALUES(cover_key),
  score_label = VALUES(score_label),
  score_mode = VALUES(score_mode),
  score_direction = VALUES(score_direction),
  sort_order = VALUES(sort_order);

-- Nur eine noch unkonfigurierte Zeile wird aktiviert. Eine bewusst
-- deaktivierte Zeile (Mindestlevel ungleich 1) oder ein bestehender Kauf
-- bleibt unangetastet.
UPDATE games
   SET boss_enabled = 1, boss_price = 500, boss_min_level = 5
 WHERE game_key = 'minesweeper'
   AND boss_enabled = 0
   AND boss_price = 0
   AND boss_min_level = 1
   AND NOT EXISTS (
       SELECT 1 FROM user_entitlements ue
        WHERE ue.item_key = CONCAT('boss:', games.id)
   );

INSERT INTO achievements
  (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
VALUES
  ('minesweeper_first', 'Minen-Einstieg', 'Spiele deine erste Runde Minesweeper.', 'bomb', 'gameplays:minesweeper', 1, 30, 30, 98),
  ('minesweeper_win', 'Erstes Feld geräumt', 'Gewinne deine erste Runde Minesweeper.', 'flag', 'gamecount:minesweeper', 1, 40, 40, 99),
  ('minesweeper_10', 'Minenräumer', 'Gewinne 10 Runden Minesweeper.', 'broom', 'gamecount:minesweeper', 10, 120, 120, 100),
  ('minesweeper_50', 'Feldveteran', 'Gewinne 50 Runden Minesweeper.', 'medal', 'gamecount:minesweeper', 50, 250, 250, 101),
  ('minesweeper_hard', 'Schwere Kost', 'Gewinne eine Runde Minesweeper auf Schwer.', 'brain', 'gamecount_hard:minesweeper', 1, 150, 150, 102),
  ('minesweeper_nofail', 'Ohne Fahnen', 'Räume ein Feld, ohne eine Fahne zu setzen.', 'ban', 'flagcount:minesweeper:1', 1, 100, 100, 103),
  ('minesweeper_flags', 'Alle Minen markiert', 'Markiere alle Minen eines Feldes und räume es.', 'flag', 'flagcount:minesweeper:2', 1, 80, 80, 104),
  ('minesweeper_speed', 'Blitzräumer', 'Räume ein leichtes Feld in unter 30 Sekunden.', 'bolt', 'flagcount:minesweeper:4', 1, 100, 100, 105),
  ('minesweeper_all', 'Alle Stufen', 'Gewinne auf Leicht, Mittel und Schwer.', 'trophy', 'difficultyall:minesweeper', 3, 200, 200, 106),
  ('boss_minesweeper', 'Boss: Minesweeper', 'Bezwinge den Boss-Modus von Minesweeper.', 'mask', 'boss:minesweeper', 1, 150, 150, 107),
  ('boss_minesweeper_elite', 'Boss-Meister: Minesweeper', 'Räume das Boss-Feld in unter 10 Minuten.', 'crown', 'flagcount:minesweeper:8', 1, 300, 300, 108)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  description = VALUES(description),
  icon = VALUES(icon),
  condition_type = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward = VALUES(points_reward),
  xp_reward = VALUES(xp_reward),
  sort_order = VALUES(sort_order);

-- Belohnungen für bereits freigeschaltete Erfolge nachtragen. Neue Erfolge
-- können vor diesem Update noch nicht existieren; der Lauf bleibt trotzdem
-- wiederholbar.
INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
SELECT ua.user_id, rewards.item_key, 'cosmetic', 0, NOW()
  FROM user_achievements ua
  JOIN achievements a ON a.id = ua.achievement_id
  JOIN (
      SELECT 'minesweeper_50' AS ach_key, 'minesweeper_tiles_gold' AS item_key
      UNION ALL SELECT 'minesweeper_all', 'minesweeper_board_master'
      UNION ALL SELECT 'boss_minesweeper', 'minesweeper_tiles_boss'
      UNION ALL SELECT 'boss_minesweeper_elite', 'title_minesweeper_boss'
  ) rewards ON rewards.ach_key = a.ach_key;
