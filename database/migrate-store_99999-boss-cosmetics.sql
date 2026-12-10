-- --------------------------------------------------------------------------
-- Boss-Kosmetik für bereits freigeschaltete Erfolge nachziehen
-- --------------------------------------------------------------------------
-- Neue Boss-Erfolge vergeben ihre Belohnung beim Freischalten. Spieler, die
-- den Erfolg schon vor diesem Update hatten, bekommen die Kosmetik hier
-- einmalig nachgetragen. INSERT IGNORE macht den Lauf wiederholbar.
-- --------------------------------------------------------------------------

SET NAMES utf8mb4;

INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
SELECT ua.user_id,
       CASE a.ach_key
           WHEN 'boss_sudoku' THEN 'title_sudoku_boss'
           WHEN 'boss_flappy' THEN 'frame_flappy_boss'
           WHEN 'boss_stack'  THEN 'frame_stack_boss'
           WHEN 'boss_snake'  THEN 'effect_snake_boss'
           WHEN 'boss_all'    THEN 'title_boss'
       END,
       'cosmetic', 0, NOW()
  FROM user_achievements ua
  JOIN achievements a ON a.id = ua.achievement_id
 WHERE a.ach_key IN ('boss_sudoku', 'boss_flappy', 'boss_stack', 'boss_snake', 'boss_all');
