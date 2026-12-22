-- Pong als 18. Spiel mit Boss-Stufe, Erfolgen und verdienten Looks.
-- Idempotent: vorhandene Admin-Preise, Erfolge und Belohnungen bleiben erhalten.

SET NAMES utf8mb4;

INSERT INTO games
  (game_key, name, description, category, cover_key, score_label, score_mode, score_direction, sort_order)
VALUES
  ('pong', 'Pong',
   'Klassisches Pong gegen die KI: Bewege deinen Schläger, schlage den Ball zurück und spiele ihn am Gegner vorbei. Der Ball wird mit jedem Treffer schneller – vier Stufen inklusive Boss.',
   'Arcade', 'pong', 'Punkte', 'sum', 'desc', 18)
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
 WHERE game_key = 'pong'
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
  ('pong_first', 'Erster Aufschlag', 'Spiele deine erste Runde Pong.', 'paddle', 'gameplays:pong', 1, 30, 30, 109),
  ('pong_win', 'Erster Satz', 'Gewinne deine erste Partie Pong.', 'target', 'gamecount:pong', 1, 40, 40, 110),
  ('pong_10', 'Ballkünstler', 'Gewinne 10 Partien Pong.', 'medal', 'gamecount:pong', 10, 120, 120, 111),
  ('pong_50', 'Pong-Veteran', 'Gewinne 50 Partien Pong.', 'trophy', 'gamecount:pong', 50, 250, 250, 112),
  ('pong_hard', 'Zu schnell', 'Gewinne eine Partie Pong auf Schwer.', 'brain', 'gamecount_hard:pong', 1, 150, 150, 113),
  ('pong_all', 'Alle Stufen', 'Gewinne auf Leicht, Mittel und Schwer.', 'trophy', 'difficultyall:pong', 3, 200, 200, 114),
  ('pong_rally', 'Lange Rallye', 'Schlage den Ball in einer Rallye 15-mal zurück.', 'bolt', 'flagcount:pong:1', 1, 100, 100, 115),
  ('boss_pong', 'Boss: Pong', 'Bezwinge den Boss-Modus von Pong.', 'mask', 'boss:pong', 1, 150, 150, 116),
  ('boss_pong_elite', 'Boss-Meister: Pong', 'Erreiche 100 Punkte im Boss-Modus mit höchstens 10 Gegentoren.', 'crown', 'flagcount:pong:2', 1, 300, 300, 117)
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
      SELECT 'pong_50' AS ach_key, 'pong_ball_gold' AS item_key
      UNION ALL SELECT 'pong_all', 'pong_board_master'
      UNION ALL SELECT 'pong_rally', 'pong_ball_ace'
      UNION ALL SELECT 'boss_pong', 'pong_paddles_boss'
      UNION ALL SELECT 'boss_pong_elite', 'title_pong_boss'
  ) rewards ON rewards.ach_key = a.ach_key;
