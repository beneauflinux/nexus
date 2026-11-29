-- ============================================================================
--  Migration: Schach-Selbsteinschätzung (Start-Elo statt pauschal 1200)
--  Nur für eine BESTEHENDE Datenbank ausführen – wiederholbar.
--
--  Ohne diese Spalte werden Rating-Zeilen ohne gewertete Partie weiterhin als
--  „nicht eingeschätzt“ behandelt, sofern alle drei Werte 1200 sind. Mit der
--  Spalte zählt eine ausdrückliche Einschätzung – auch wenn sie 1200 lautet.
--
--  Ausführen z. B.:
--    mysql -u USER -p DATENBANK < database/migrate-chess-selfassessment.sql
--  oder im phpMyAdmin unter "SQL" einfügen.
-- ============================================================================

SET @tbl_exists := (
  SELECT COUNT(*) FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'chess_ratings'
);

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'chess_ratings'
     AND COLUMN_NAME = 'assessed_at'
);

SET @ddl := IF(@tbl_exists = 0,
  'SELECT 1',
  IF(@col_exists = 0,
    'ALTER TABLE chess_ratings ADD COLUMN assessed_at DATETIME NULL DEFAULT NULL AFTER rapid_games',
    'SELECT 1'));

PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
