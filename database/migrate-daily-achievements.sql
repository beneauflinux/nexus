-- ============================================================================
--  Migration: Daily-Erfolge (v1.11.0)
--  Nur für eine BESTEHENDE Datenbank ausführen – neue Installationen nutzen
--  bereits database/database.sql.
--
--  Ausführen z. B.:
--    mysql -u USER -p DATENBANK < database/migrate-daily-achievements.sql
--  oder im phpMyAdmin unter "SQL" einfügen.
--
--  Die Migration ist wiederholbar (idempotent): vorhandene Einträge werden
--  aktualisiert, nichts wird doppelt angelegt.
-- ============================================================================

SET NAMES utf8mb4;

INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order) VALUES
('daily_first', 'Daily-Einstieg',   'Schließe deine erste Tägliche Challenge ab.',                 'calendar', 'daily:completed', 1,  30,  30, 43),
('daily_week',  'Wochenserie',      'Halte deine Daily-Serie 7 Tage lang.',                        'flame', 'daily:streak', 7, 100, 100, 44),
('daily_month', 'Monatsserie',      'Halte deine Daily-Serie 30 Tage lang.',                       'medal', 'daily:streak', 30, 250, 250, 45),
('daily_all',   'Daily-Allrounder', 'Schließe die Tägliche Challenge in allen Daily-Spielen ab.',  'puzzle', 'daily:all', 1,    80,  80, 46)
ON DUPLICATE KEY UPDATE
  name            = VALUES(name),
  description     = VALUES(description),
  icon            = VALUES(icon),
  condition_type  = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward   = VALUES(points_reward),
  xp_reward       = VALUES(xp_reward),
  sort_order      = VALUES(sort_order);
