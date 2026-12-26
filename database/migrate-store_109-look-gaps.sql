-- ============================================================================
--  Migration: Verdiente Looks für alle Slots (Bretter und Zweit-Slots)
-- ============================================================================
-- Schließt die Look-Lücken: Jeder Slot jedes Spiels hat jetzt mindestens
-- einen verdienten Look. Die zwölf neuen Looks hängen an bestehenden Erfolgen
-- und werden hier für Spieler nachgetragen, die den Erfolg schon hatten.
-- INSERT IGNORE macht den Lauf wiederholbar; es wird nichts ausgerüstet.
-- Die neuen kaufbaren Looks und Sets stehen im Code-Katalog
-- (includes/game_cosmetics.php) und brauchen keine eigenen Tabellenzeilen.
-- ============================================================================

SET NAMES utf8mb4;

INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
SELECT ua.user_id, rewards.item_key, 'cosmetic', 0, NOW()
  FROM user_achievements ua
  JOIN achievements a ON a.id = ua.achievement_id
  JOIN (
      SELECT 't2048_1024' AS ach_key, 'g2048_board_1024' AS item_key
      UNION ALL SELECT 'blast_win', 'blockblast_board_veteran'
      UNION ALL SELECT 'blockfill_5', 'blockfill_board_tinkerer'
      UNION ALL SELECT 'maze_5', 'maze_walls_gold'
      UNION ALL SELECT 'meowdoku_25', 'meowdoku_crowns_royal'
      UNION ALL SELECT 'connect_tracks_25', 'connect_tracks_board_switchyard'
      UNION ALL SELECT 'connect_four_win', 'connect_four_board_victory'
      UNION ALL SELECT 'reversi_10', 'reversi_board_master'
      UNION ALL SELECT 'memory_10', 'memory_table_velvet'
      UNION ALL SELECT 'ttt_wins_10', 'tic_tac_toe_board_ten'
      UNION ALL SELECT 'wordle_10', 'wordle_keyboard_smith'
      UNION ALL SELECT 'minesweeper_flags', 'minesweeper_flags_gold'
  ) rewards ON rewards.ach_key = a.ach_key;
