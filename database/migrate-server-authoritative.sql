-- ============================================================================
--  Migration: Serverseitige Punktevergabe (Tic-Tac-Toe)
--  Version: 1.8.3
--
--  Legt die Spalte game_sessions.state_json an. Darin führt der Server den
--  Spielzustand von Tic-Tac-Toe selbst (Brett, Symbol, Zug, Ergebnis), damit
--  Punkte nicht mehr auf Client-Angaben beruhen.
--
--  Wiederholbar: Die Spalte wird nur angelegt, wenn sie fehlt. Kein
--  DELIMITER/Prozedur mehr, damit der Runner (scripts/migrate.php) die Datei
--  ausführen kann.
--
--  Ausführen z. B.:
--    php scripts/migrate.php
--  oder in phpMyAdmin unter "SQL".
-- ============================================================================

SET NAMES utf8mb4;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'game_sessions'
     AND COLUMN_NAME = 'state_json'
);

SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE game_sessions ADD COLUMN state_json MEDIUMTEXT NULL DEFAULT NULL AFTER difficulty',
  'SELECT 1');

PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;
