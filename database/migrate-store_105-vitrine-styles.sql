-- ============================================================================
--  Migration: Vitrinen-Stile – historische Nachvergabe
-- ============================================================================
-- Trägt die zwei früheren Erfolgs-Stile einmalig für bereits freigeschaltete
-- Erfolge nach: „Veteran“ (level_25) erhielt die Kristall-Vitrine,
-- „Serien-Sieger“ (wins_100) erhielt die Königs-Vitrine. Beide Stile sind
-- inzwischen kaufbar; bestehende Freischaltungen bleiben erhalten.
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
