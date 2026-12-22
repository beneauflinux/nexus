-- ============================================================================
--  Migration: Stack Tower – weitere Erfolge und verdiente Looks
-- ============================================================================
-- Ergänzt neun Erfolge (50/100 Blöcke, 10 Siege, 10 Siege auf Schwer,
-- 10 Wachstumsrunden, 12/15 perfekte Treffer in Folge sowie 100/1.000 Blöcke
-- auf Experte) und trägt die vier zugehörigen Looks für bereits freigeschaltete
-- Erfolge nach. Wiederholbar (idempotent).
-- ============================================================================

SET NAMES utf8mb4;

INSERT INTO achievements
  (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
VALUES
  ('stack_50',          'Fünfzig Stockwerke', 'Baue in einer Runde einen Turm aus 50 Blöcken.',                         'building', 'gamemaxscore:stack',     50,   180, 180, 118),
  ('stack_100',         'Hundertturm',        'Baue in einer Runde einen Turm aus 100 Blöcken.',                        'tower', 'gamemaxscore:stack',    100,   240, 240, 119),
  ('stack_wins_10',     'Turmveteran',        'Gewinne zehn Runden Stack Tower.',                                      'medal', 'gamecount:stack',        10,   120, 120, 120),
  ('stack_hard_10',     'Schwerbau',          'Gewinne zehn Runden Stack Tower auf Schwer.',                           'gear', 'gamecount_hard:stack',   10,   180, 180, 121),
  ('stack_grow_10',     'Dauerwachstum',      'Lass die Plattform in zehn Runden wachsen.',                            'tree', 'flagcount:stack:8',      10,   220, 220, 122),
  ('stack_streak12',    'Perfekte Zwölf',     'Erziele zwölf perfekte Treffer hintereinander in einer Runde.',          'target', 'flagcount:stack:64',      1,   220, 220, 123),
  ('stack_streak15',    'Perfekte Breite',    'Erziele fünfzehn perfekte Treffer hintereinander in einer Runde.',       'trophy', 'flagcount:stack:128',     1,   280, 280, 124),
  ('stack_expert_100',  'Experten-Einstieg',  'Baue in einer Expertenrunde 100 Blöcke.',                               'flask', 'flagcount:stack:256',     1,   180, 180, 125),
  ('stack_expert_1000', 'Tausend auf Experte', 'Baue in einer Expertenrunde 1.000 Blöcke.',                            'planet', 'flagcount:stack:512',     1,   350, 350, 126)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  description = VALUES(description),
  icon = VALUES(icon),
  condition_type = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward = VALUES(points_reward),
  xp_reward = VALUES(xp_reward),
  sort_order = VALUES(sort_order);

-- Belohnungen für bereits freigeschaltete Erfolge nachtragen. INSERT IGNORE
-- macht den Lauf wiederholbar.
INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
SELECT ua.user_id, rewards.item_key, 'cosmetic', 0, NOW()
  FROM user_achievements ua
  JOIN achievements a ON a.id = ua.achievement_id
  JOIN (
      SELECT 'stack_50' AS ach_key, 'stack_blocks_aurora' AS item_key
      UNION ALL SELECT 'stack_100', 'stack_sky_storm'
      UNION ALL SELECT 'stack_streak15', 'stack_blocks_phoenix'
      UNION ALL SELECT 'stack_expert_1000', 'stack_sky_expert'
  ) rewards ON rewards.ach_key = a.ach_key;
