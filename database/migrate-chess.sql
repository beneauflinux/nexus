-- ============================================================================
--  Migration: Schach (v1.5.0)
--  Nur für eine BESTEHENDE Datenbank ausführen – neue Installationen nutzen
--  bereits database/database.sql.
--
--  Ausführen z. B.:
--    mysql -u USER -p DATENBANK < database/migrate-chess.sql
--  oder im phpMyAdmin unter "SQL" einfügen.
-- ============================================================================

-- 1) Spiel eintragen ---------------------------------------------------------
INSERT INTO games (game_key, name, description, category, cover_key, score_label, score_mode, score_direction, sort_order)
VALUES ('chess', 'Schach',
        'Klassisches Schach gegen Stockfish – Schwierigkeitsstufen oder freie Bot-Elo von 500 bis 2800. Auch 1v1 gegen Freunde, inklusive Rochade, en passant und Umwandlung.',
        'Strategie', 'chess', 'Punkte', 'sum', 'desc', 5)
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

-- 2) Schach-Achievements -----------------------------------------------------
INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order) VALUES
('chess_first',  'Schach-Novize',      'Spiele deine erste Schachpartie.',                      'chess-pawn', 'gameplays:chess', 1,      30,  30, 21),
('chess_win',    'Erster Schach-Sieg', 'Gewinne deine erste Schachpartie.',                     'trophy', 'gamecount:chess', 1,      50,  50, 22),
('chess_wins_10','Schachstratege',     'Gewinne 10 Schachpartien.',                             'chess-rook', 'gamecount:chess', 10,     120, 120, 23),
('chess_hard',   'Stockfish-Bezwinger','Schlage den Bot im Schach-Modus "Schwer".',             'robot', 'gamecount_hard:chess', 1, 150, 150, 24),
('chess_ep',     'En passant',         'Schlage einen Bauern en passant.',                      'ghost', 'flagcount:chess:1', 1,    80,  80, 25),
('chess_castle', 'Rochade-Meister',    'Führe eine Rochade aus.',                               'castle', 'flagcount:chess:2', 1,    40,  40, 26),
('chess_promo',  'Beförderung',        'Wandle einen Bauern in eine Dame um.',                  'crown', 'flagcount:chess:4', 1,    50,  50, 27),
('chess_mate',   'Matt-Setzer',        'Gewinne eine Schachpartie durch Schachmatt.',           'swords', 'flagcount:chess:8', 1,   100, 100, 28)
ON DUPLICATE KEY UPDATE
    name = VALUES(name),
    description = VALUES(description),
    icon = VALUES(icon),
    condition_type = VALUES(condition_type),
    condition_value = VALUES(condition_value),
    points_reward = VALUES(points_reward),
    xp_reward = VALUES(xp_reward),
    sort_order = VALUES(sort_order);
