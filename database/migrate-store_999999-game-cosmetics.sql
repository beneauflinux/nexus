-- --------------------------------------------------------------------------
-- Spiel-Cosmetics (Looks) für alle aktiven Spiele
-- --------------------------------------------------------------------------
-- 1) Der Slot-Schlüssel heißt jetzt "<game_key>.<slot>" (z. B. flappy.bird).
--    48 Zeichen reichen auch für lange Spielnamen wie connect-tracks.tracks.
--    Die Änderung ist wiederholbar (immer dieselbe Definition).
-- 2) Verdiente Looks für Spieler nachtragen, die den Erfolg schon vor diesem
--    Update hatten. INSERT IGNORE macht den Lauf wiederholbar.
-- --------------------------------------------------------------------------

SET NAMES utf8mb4;

ALTER TABLE user_cosmetic_equipment
  MODIFY COLUMN slot VARCHAR(48) NOT NULL;

INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
SELECT ua.user_id, rewards.item_key, 'cosmetic', 0, NOW()
  FROM user_achievements ua
  JOIN achievements a ON a.id = ua.achievement_id
  JOIN (
      SELECT 'flappy_50'                  AS ach_key, 'flappy_bird_ember'             AS item_key
      UNION ALL SELECT 'boss_flappy',      'flappy_pipes_gold'
      UNION ALL SELECT 'boss100_flappy',   'flappy_sky_boss'
      UNION ALL SELECT 'boss_snake',       'snake_skin_boss'
      UNION ALL SELECT 'snake_rainbow',    'snake_food_rainbow'
      UNION ALL SELECT 'boss_stack',       'stack_blocks_boss'
      UNION ALL SELECT 'stack_25',         'stack_sky_dawn'
      UNION ALL SELECT 'boss_sudoku',      'sudoku_grid_boss'
      UNION ALL SELECT 'sudoku_hard',      'sudoku_numbers_master'
      UNION ALL SELECT 't2048_reach',      'g2048_tiles_gold'
      UNION ALL SELECT 'blast_quad',       'blockblast_blocks_blast'
      UNION ALL SELECT 'blockfill_nohint', 'blockfill_blocks_perfect'
      UNION ALL SELECT 'maze_perfect',     'maze_path_stars'
      UNION ALL SELECT 'meowdoku_perfect', 'meowdoku_board_perfect'
      UNION ALL SELECT 'connect_tracks_perfect', 'connect_tracks_tracks_perfect'
      UNION ALL SELECT 'chess_hard',       'chess_pieces_stockfish'
      UNION ALL SELECT 'connect_four_hard','connect_four_tokens_ai'
      UNION ALL SELECT 'reversi_hard',     'reversi_discs_ai'
      UNION ALL SELECT 'memory_hard',      'memory_cards_elephant'
      UNION ALL SELECT 'ttt_hard_win',     'tic_tac_toe_marks_ai'
      UNION ALL SELECT 'wordle_one',       'wordle_tiles_direct'
  ) rewards ON rewards.ach_key = a.ach_key;
