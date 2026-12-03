-- Flattervogel wird das erste Premium-Spiel der Arcade.
--
-- Produktentscheidung:
--   * einmalige Freischaltung für 1.000 Punkte
--   * Mindestlevel 5
--
-- Die Spalten is_premium, unlock_price und unlock_min_level kommen aus
-- migrate-store.sql. Das "_1-" im Dateinamen ist Absicht: Dadurch läuft diese
-- Migration alphabetisch nach migrate-store.sql. Mit einem Bindestrich würde
-- sie davor einsortiert und auf einer alten Datenbank an den noch fehlenden
-- Spalten scheitern. Diese Migration setzt nur die Werte und ist wiederholbar;
-- ein zweiter Lauf ändert nichts. Für frische Installationen steht derselbe
-- Stand zusätzlich in database/database.sql, weil scripts/dev-db.php den Dump
-- importiert und alle Migrationen als Baseline übernimmt.

SET NAMES utf8mb4;

UPDATE games
   SET is_premium = 1,
       unlock_price = 1000,
       unlock_min_level = 5
 WHERE game_key = 'flappy';
