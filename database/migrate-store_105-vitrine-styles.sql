-- ============================================================================
--  Migration: Vitrinen-Stile – verdiente Stile nachtragen
-- ============================================================================
-- Trägt die zwei verdienten Vitrinen-Stile für bereits freigeschaltete
-- Erfolge nach: „Veteran“ (level_25) vergibt die Kristall-Vitrine,
-- „Serien-Sieger“ (wins_100) vergibt die Königs-Vitrine.
-- Wiederholbar (idempotent); es wird nichts ausgerüstet.
-- ============================================================================

SET NAMES utf8mb4;

INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
SELECT ua.user_id, rewards.item_key, 'cosmetic', 0, NOW()
  FROM user_achievements ua
  JOIN achievements a ON a.id = ua.achievement_id
  JOIN (
      SELECT 'level_25' AS ach_key, 'vitrine_crystal' AS item_key
      UNION ALL SELECT 'wins_100', 'vitrine_royal'
  ) rewards ON rewards.ach_key = a.ach_key;
