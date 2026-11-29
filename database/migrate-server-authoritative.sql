-- ============================================================================
--  Migration: Serverseitige Punktevergabe (Tic-Tac-Toe)
--  Version: 1.8.3
--
--  Legt die Spalte game_sessions.state_json an. Darin führt der Server den
--  Spielzustand von Tic-Tac-Toe selbst (Brett, Symbol, Zug, Ergebnis), damit
--  Punkte nicht mehr auf Client-Angaben beruhen.
--
--  Nur für eine BESTEHENDE Datenbank ausführen – neue Installationen nutzen
--  bereits database/database.sql. Die Migration ist wiederholbar.
--
--  Ausführen z. B.:
--    mysql -u USER -p DATENBANK < database/migrate-server-authoritative.sql
--  oder im phpMyAdmin unter "SQL" einfügen.
-- ============================================================================

SET NAMES utf8mb4;

DROP PROCEDURE IF EXISTS nexus_add_column;

DELIMITER $$
CREATE PROCEDURE nexus_add_column(IN tbl VARCHAR(64), IN col VARCHAR(64), IN ddl VARCHAR(255))
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = tbl
           AND COLUMN_NAME = col
    ) THEN
        SET @nexus_sql = CONCAT('ALTER TABLE `', tbl, '` ADD COLUMN ', ddl);
        PREPARE nexus_stmt FROM @nexus_sql;
        EXECUTE nexus_stmt;
        DEALLOCATE PREPARE nexus_stmt;
    END IF;
END$$
DELIMITER ;

CALL nexus_add_column('game_sessions', 'state_json',
    'state_json MEDIUMTEXT NULL DEFAULT NULL AFTER difficulty');

DROP PROCEDURE IF EXISTS nexus_add_column;
