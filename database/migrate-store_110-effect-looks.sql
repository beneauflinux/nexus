-- ============================================================================
--  Migration: Verdiente Effekt-Looks (Leuchtspur, Schweif, Funken, Staub)
-- ============================================================================
-- Sechs Spiele haben einen neuen Look-Slot „Effekt“. Die sechs verdienten
-- Effekte hängen an bestehenden Erfolgen und werden hier für Spieler
-- nachgetragen, die den Erfolg schon hatten.
-- INSERT IGNORE macht den Lauf wiederholbar; es wird nichts ausgerüstet.
-- Die kaufbaren Effekte stehen im Code-Katalog (includes/game_cosmetics.php)
-- und brauchen keine eigenen Tabellenzeilen.
-- ============================================================================

SET NAMES utf8mb4;

INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
SELECT ua.user_id, rewards.item_key, 'cosmetic', 0, NOW()
  FROM user_achievements ua
  JOIN achievements a ON a.id = ua.achievement_id
  JOIN (
      SELECT 'pong_10' AS ach_key, 'pong_effect_aurora' AS item_key
      UNION ALL SELECT 'snake_25', 'snake_effect_stars'
      UNION ALL SELECT 't2048_512', 'g2048_effect_gold'
      UNION ALL SELECT 'stack_perfect', 'stack_effect_perfect'
      UNION ALL SELECT 'blast_triple', 'blockblast_effect_gold'
      UNION ALL SELECT 'blockfill_all', 'blockfill_effect_gold'
  ) rewards ON rewards.ach_key = a.ach_key;
