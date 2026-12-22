-- Reversi / Othello: Spieleintrag + Erfolge in der Datenbank anlegen.
-- Idempotent: mehrfaches Ausführen aktualisiert nur die Einträge.

INSERT INTO games (game_key, name, description, category, cover_key, score_label, score_mode, score_direction, sort_order)
VALUES ('reversi', 'Reversi', 'Umdrehe gegnerische Steine, indem du sie zwischen deinen einschließt. Am Ende gewinnt, wer die meisten Steine auf dem Brett hat – drei KI-Stufen, jede Runde wird serverseitig nachgespielt.', 'Strategie', 'reversi', 'Punkte', 'sum', 'desc', 13)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  description = VALUES(description),
  category = VALUES(category),
  cover_key = VALUES(cover_key),
  score_label = VALUES(score_label),
  score_mode = VALUES(score_mode),
  score_direction = VALUES(score_direction),
  sort_order = VALUES(sort_order),
  is_active = 1;

-- Erfolge (idempotent über ach_key)
INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
VALUES
  ('reversi_first', 'Reversi: Einstieg', 'Spiele deine erste Runde Reversi.', 'reversi', 'gameplays:reversi', 1, 30, 30, 64),
  ('reversi_win',   'Umdreher',         'Gewinne deine erste Partie Reversi.', 'reversi', 'gamecount:reversi', 1, 40, 40, 65),
  ('reversi_10',    'Brettbeherrscher', 'Gewinne zehn Partien Reversi.', 'checkered', 'gamecount:reversi', 10, 120, 120, 66),
  ('reversi_hard',  'KI auf dem Brett', 'Schlage die KI in Reversi auf "Schwer".', 'robot', 'gamecount_hard:reversi', 1, 150, 150, 67)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  description = VALUES(description),
  icon = VALUES(icon),
  condition_type = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward = VALUES(points_reward),
  xp_reward = VALUES(xp_reward),
  sort_order = VALUES(sort_order);
