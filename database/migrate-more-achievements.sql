-- Zusätzliche Erfolge, damit jedes Spiel mindestens vier Erfolge hat.
-- Sudoku 3 -> 4, Tic-Tac-Toe 1 -> 4, Memory 2 -> 4, 2048 1 -> 4.
-- Die bestehenden Erfolge dieser vier Spiele werden mit umsortiert, damit
-- die Stufen aufsteigend erscheinen (z. B. 256 -> 512 -> 1024 -> 2048).
-- Idempotent: mehrfaches Ausführen aktualisiert nur die Einträge.

INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
VALUES
  ('sudoku_25',    'Sudoku-Routinier',  'Spiele 25 Sudokus.',                                   'abacus', 'gameplays:sudoku', 25,           90,  90, 60),
  ('ttt_first',    'Drei gewinnt',      'Spiele deine erste Partie Tic-Tac-Toe.',               'ring', 'gameplays:tic-tac-toe', 1,       30,  30, 62),
  ('ttt_win',      'Erster Dreier',     'Gewinne deine erste Partie Tic-Tac-Toe.',              'cross', 'gamecount:tic-tac-toe', 1,       40,  40, 63),
  ('ttt_wins_10',  'Dreier-Serie',      'Gewinne 10 Partien Tic-Tac-Toe.',                       'rosette', 'gamecount:tic-tac-toe', 10,     120, 120, 64),
  ('memory_5',     'Paarfinder',        'Löse fünf Memory-Spiele.',                              'search', 'gamecount:memory', 5,            60,  60, 66),
  ('memory_10',    'Memory-Fan',        'Löse 10 Memory-Spiele.',                                'cards', 'gamecount:memory', 10,          100, 100, 67),
  ('t2048_256',    '256-Kachel',        'Erreiche die 256-Kachel in 2048.',                      'tiles', 'auxmax:g2048', 256,              40,  40, 69),
  ('t2048_512',    '512-Kachel',        'Erreiche die 512-Kachel in 2048.',                      'tiles', 'auxmax:g2048', 512,              80,  80, 70),
  ('t2048_1024',   '1024-Kachel',       'Erreiche die 1024-Kachel in 2048.',                     'tiles', 'auxmax:g2048', 1024,            120, 120, 71)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  description = VALUES(description),
  icon = VALUES(icon),
  condition_type = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward = VALUES(points_reward),
  xp_reward = VALUES(xp_reward),
  sort_order = VALUES(sort_order);

-- Bestehende Erfolge dieser Spiele hinter die neuen Stufen einsortieren.
UPDATE achievements SET sort_order = 61 WHERE ach_key = 'sudoku_hard';
UPDATE achievements SET sort_order = 65 WHERE ach_key = 'ttt_hard_win';
UPDATE achievements SET sort_order = 68 WHERE ach_key = 'memory_hard';
UPDATE achievements SET sort_order = 72 WHERE ach_key = 't2048_reach';
