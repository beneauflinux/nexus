-- Vier gewinnt: Spieleintrag + Erfolge in der Datenbank anlegen.
-- Idempotent: mehrfaches Ausführen aktualisiert nur die Einträge.

INSERT INTO games (game_key, name, description, category, cover_key, score_label, score_mode, score_direction, sort_order)
VALUES ('connect-four', 'Vier gewinnt', 'Wirf deine Steine in eine der sieben Spalten und verbinde vier in einer Reihe, Spalte oder Diagonale. Drei KI-Stufen – jede Runde wird serverseitig nachgespielt.', 'Strategie', 'connect-four', 'Punkte', 'sum', 'desc', 11)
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
  ('connect_four_first', 'Vier gewinnt: Einstieg', 'Spiele deine erste Runde Vier gewinnt.', 'disc', 'gameplays:connect-four', 1, 30, 30, 56),
  ('connect_four_win',   'Vier in einer Reihe',   'Gewinne deine erste Partie Vier gewinnt.', 'trophy', 'gamecount:connect-four', 1, 40, 40, 57),
  ('connect_four_10',    'Reihenmeister',         'Gewinne zehn Partien Vier gewinnt.', 'disc', 'gamecount:connect-four', 10, 120, 120, 58),
  ('connect_four_hard',  'KI-Besieger (Vier gewinnt)', 'Schlage die KI in Vier gewinnt auf "Schwer".', 'robot', 'gamecount_hard:connect-four', 1, 150, 150, 59)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  description = VALUES(description),
  icon = VALUES(icon),
  condition_type = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward = VALUES(points_reward),
  xp_reward = VALUES(xp_reward),
  sort_order = VALUES(sort_order);
