-- ============================================================================
--  Migration: Erfolge rund um die Trophäen-Vitrine
-- ============================================================================
-- Ergänzt drei Erfolge für belegte Vitrinen-Plätze: „Erste Trophäe“ (1 Platz),
-- „Zweite Trophäe“ (2 Plätze) und „Volle Vitrine“ (3 Plätze). Belohnt werden
-- Punkte und XP. Die Triumph-Vitrine ist inzwischen kaufbar; diese Migration
-- trägt sie einmalig historisch für bereits freigeschaltete „Volle Vitrine“
-- nach, damit alter Besitz erhalten bleibt.
-- Wiederholbar (idempotent); es wird nichts ausgerüstet.
-- ============================================================================

SET NAMES utf8mb4;

INSERT INTO achievements
  (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
VALUES
  ('showcase_first',  'Erste Trophäe',  'Lege deinen ersten Erfolg in die Trophäen-Vitrine.',  'trophy',  'trophy_showcase', 1,  60,  60, 127),
  ('showcase_second', 'Zweite Trophäe', 'Stelle zwei Erfolge in deiner Trophäen-Vitrine aus.', 'medal',  'trophy_showcase', 2, 120, 120, 128),
  ('showcase_full',   'Volle Vitrine',  'Fülle alle drei Plätze deiner Trophäen-Vitrine.',     'museum', 'trophy_showcase', 3, 250, 250, 129)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  description = VALUES(description),
  icon = VALUES(icon),
  condition_type = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward = VALUES(points_reward),
  xp_reward = VALUES(xp_reward),
  sort_order = VALUES(sort_order);

-- Historische Nachvergabe für bereits freigeschaltete Erfolge. INSERT IGNORE
-- macht den Lauf wiederholbar; es wird nichts ausgerüstet.
INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
SELECT ua.user_id, 'vitrine_triumph', 'cosmetic', 0, NOW()
  FROM user_achievements ua
  JOIN achievements a ON a.id = ua.achievement_id
 WHERE a.ach_key = 'showcase_full';
