-- Flattervogel soll bereits ab Level 5 statt ab Level 10 freigeschaltet werden.
--
-- migrate-store_1-flappy-premium.sql setzt für neue Datenbanken bereits Level 5.
-- Auf Installationen, auf denen die Premium-Migration schon mit Level 10
-- gelaufen ist, ändert diese Migration den bestehenden Wert. Das "_3-" hält
-- die Reihenfolge nach der Premium- und der Daily-Aufräum-Migration ein.
-- Wiederholbar: ein zweiter Lauf ändert nichts.

SET NAMES utf8mb4;

UPDATE games
   SET unlock_min_level = 5
 WHERE game_key = 'flappy';
