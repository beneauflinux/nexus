-- --------------------------------------------------------------------------
-- Meister-Kosmetik für bereits freigeschaltete Erfolge nachziehen
-- --------------------------------------------------------------------------
-- Die Looks werden beim Freischalten des Erfolgs vergeben. Wer den Erfolg
-- schon vor diesem Update hatte, bekommt die Kosmetik hier einmalig
-- nachgetragen. INSERT IGNORE macht den Lauf wiederholbar.
-- --------------------------------------------------------------------------

SET NAMES utf8mb4;

INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
SELECT ua.user_id,
       CASE a.ach_key
           WHEN 'boss100_stack'   THEN 'stack_blocks_master'
           WHEN 'boss100_snake'   THEN 'snake_board_master'
           WHEN 'connect_four_10' THEN 'connect_four_tokens_master'
           WHEN 'chess_castle'    THEN 'chess_board_castle'
       END,
       'cosmetic', 0, NOW()
  FROM user_achievements ua
  JOIN achievements a ON a.id = ua.achievement_id
 WHERE a.ach_key IN ('boss100_stack', 'boss100_snake', 'connect_four_10', 'chess_castle');
