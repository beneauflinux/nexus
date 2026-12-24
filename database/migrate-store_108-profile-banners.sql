-- ============================================================================
--  Migration: Profil-Banner für bereits freigeschaltete Boss-Erfolge
-- ============================================================================
-- Die sieben Boss-Banner (sechs Boss-Motive und der Capstone „Thron des Bezwingers“)
-- werden normalerweise beim Freischalten des Erfolgs vergeben. Spieler, die
-- den Erfolg schon vor diesem Update hatten, bekommen das Banner hier
-- einmalig nachgetragen. INSERT IGNORE macht den Lauf wiederholbar; es wird
-- nichts ausgerüstet.
-- ============================================================================

SET NAMES utf8mb4;

INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
SELECT ua.user_id, rewards.item_key, 'cosmetic', 0, NOW()
  FROM user_achievements ua
  JOIN achievements a ON a.id = ua.achievement_id
  JOIN (
      SELECT 'boss_sudoku' AS ach_key, 'banner_sudoku_boss' AS item_key
      UNION ALL SELECT 'boss_flappy', 'banner_flappy_boss'
      UNION ALL SELECT 'boss_stack', 'banner_stack_boss'
      UNION ALL SELECT 'boss_snake', 'banner_snake_boss'
      UNION ALL SELECT 'boss_minesweeper', 'banner_minesweeper_boss'
      UNION ALL SELECT 'boss_pong', 'banner_pong_boss'
      UNION ALL SELECT 'boss_all', 'banner_boss'
  ) rewards ON rewards.ach_key = a.ach_key;
