-- ============================================================================
--  Migration: Wörtle (Worträtsel im Wordle-Stil)
--  Nur für eine BESTEHENDE Datenbank ausführen – neue Installationen nutzen
--  bereits database/database.sql.
--
--  Ausführen z. B.:
--    mysql -u USER -p DATENBANK < database/migrate-wordle.sql
--  oder im phpMyAdmin unter "SQL" einfügen.
--
--  Die Migration ist wiederholbar (idempotent): vorhandene Einträge werden
--  aktualisiert, nichts wird doppelt angelegt.
-- ============================================================================

SET NAMES utf8mb4;

-- 1) Spiel registrieren -------------------------------------------------------
INSERT INTO games (game_key, name, description, category, cover_key, score_label, score_mode, score_direction, sort_order) VALUES
('wordle', 'Wörtle',
 'Sechs Versuche für ein Wort mit fünf Buchstaben. Grün heißt richtige Stelle, gelb heißt im Wort enthalten. Die Lösung bleibt auf dem Server – jede Runde wird dort geprüft.',
 'Wortspiele', 'wordle', 'Beste Versuche', 'best', 'asc', 10)
ON DUPLICATE KEY UPDATE
  name            = VALUES(name),
  description     = VALUES(description),
  category        = VALUES(category),
  cover_key       = VALUES(cover_key),
  score_label     = VALUES(score_label),
  score_mode      = VALUES(score_mode),
  score_direction = VALUES(score_direction),
  sort_order      = VALUES(sort_order),
  is_active       = 1;

-- 2) Erfolge ------------------------------------------------------------------
INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order) VALUES
('wordle_first', 'Erste Buchstaben', 'Spiele deine erste Runde Wörtle.',                              'letter', 'gameplays:wordle',  1,   30,  30, 51),
('wordle_win',   'Wort gefunden',    'Löse dein erstes Wörtle.',                                      'note', 'gamecount:wordle',  1,   40,  40, 52),
('wordle_10',    'Wortschmied',      'Löse zehn Wörtle.',                                             'pen', 'gamecount:wordle', 10,  120, 120, 53),
('wordle_three', 'Kurz und bündig',  'Löse ein Wörtle in höchstens drei Versuchen.',                  'bolt', 'flagcount:wordle:2', 1,   80,  80, 54),
('wordle_one',   'Direkttreffer',    'Löse ein Wörtle mit dem allerersten Versuch.',                  'target', 'flagcount:wordle:4', 1,  150, 150, 55)
ON DUPLICATE KEY UPDATE
  name            = VALUES(name),
  description     = VALUES(description),
  icon            = VALUES(icon),
  condition_type  = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward   = VALUES(points_reward),
  xp_reward       = VALUES(xp_reward),
  sort_order      = VALUES(sort_order);
