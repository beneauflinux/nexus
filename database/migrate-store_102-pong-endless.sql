-- Pong: Endlosmodus und neue Boss-Ziele (20 Punkte ohne Gegentor = Boss-Sieg,
-- 100 Punkte mit höchstens 10 Gegentoren = Meister). Die Regeln selbst stehen
-- in includes/pong.php und games/pong/engine.js. Hier werden die
-- Erfolgsbeschreibung angepasst und alte Bestwerte (score_value war früher die
-- Belohnung) auf die eigenen Punkte aus detail.score_left umgestellt.
-- Idempotent: kann mehrfach ausgeführt werden.

SET NAMES utf8mb4;

INSERT INTO achievements
  (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
VALUES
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

UPDATE game_scores gs
  JOIN games g ON g.id = gs.game_id
   SET gs.score_value = CAST(JSON_UNQUOTE(JSON_EXTRACT(gs.detail, '$.score_left')) AS UNSIGNED)
 WHERE g.game_key = 'pong'
   AND JSON_VALID(gs.detail)
   AND JSON_EXTRACT(gs.detail, '$.score_left') IS NOT NULL
   AND CAST(JSON_UNQUOTE(JSON_EXTRACT(gs.detail, '$.score_left')) AS UNSIGNED) <> gs.score_value;
