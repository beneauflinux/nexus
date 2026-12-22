-- ============================================================================
--  Migration: Gleiswerk (Connect Tracks)
--  Nur für eine BESTEHENDE Datenbank ausführen – neue Installationen nutzen
--  bereits database/database.sql.
--
--  Ausführen z. B.:
--    mysql -u USER -p DATENBANK < database/migrate-connect-tracks.sql
--  oder im phpMyAdmin unter "SQL" einfügen.
--
--  Die Migration ist wiederholbar (idempotent).
-- ============================================================================

SET NAMES utf8mb4;

-- 1) Spiel registrieren -------------------------------------------------------
INSERT INTO games (game_key, name, description, category, cover_key, score_label, score_mode, score_direction, sort_order) VALUES
('connect-tracks', 'Gleiswerk',
 'Verbinde A und B mit einem einzigen Gleisweg – ohne Abzweigung, Kreuzung oder loses Ende. Die Zahlen am Rand zeigen, wie viele Gleisfelder jede Reihe und Spalte enthält. Drei Herzen pro Rätsel, sechs Gleisformen und eine tägliche Challenge.',
 'Logik & Denken', 'connect-tracks', 'Gelöste Rätsel', 'best', 'desc', 15)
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
('connect_tracks_first',   'Erste Fahrt',       'Spiele deine erste Runde Gleiswerk.',                       'rails', 'gameplays:connect-tracks',    1,  30,  30, 77),
('connect_tracks_10',      'Gleisplaner',       'Löse in einer Runde 10 Gleiswerk-Rätsel.',                    'rails', 'gamemaxscore:connect-tracks', 10, 80,  80, 78),
('connect_tracks_25',      'Weichensteller',    'Löse in einer Runde 25 Gleiswerk-Rätsel.',                    'crane', 'gamemaxscore:connect-tracks', 25, 150, 150, 79),
('connect_tracks_perfect', 'Makellose Strecke', 'Beende eine Runde Gleiswerk ohne Fehler und ohne Reset.',      'sparkles', 'flagcount:connect-tracks:1',  1, 100, 100, 80)
ON DUPLICATE KEY UPDATE
  name            = VALUES(name),
  description     = VALUES(description),
  icon            = VALUES(icon),
  condition_type  = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward   = VALUES(points_reward),
  xp_reward       = VALUES(xp_reward),
  sort_order      = VALUES(sort_order);
