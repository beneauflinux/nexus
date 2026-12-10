-- ============================================================================
--  Snake heißt sichtbar Schlange; der technische Key bleibt "snake".
--  Für bestehende Datenbanken. Neue Installationen nutzen database/database.sql.
--  Die Migration ist idempotent und läuft nach migrate-store_999-snake-extra.sql.
-- ============================================================================

SET NAMES utf8mb4;

-- 1) Spielname -----------------------------------------------------------------
UPDATE games SET name = 'Schlange' WHERE game_key = 'snake';

-- 2) Erfolge, die den alten Spielnamen nennen ----------------------------------
--    Die technischen Schlüssel (snake_*, boss:snake, ...) bleiben unverändert.
UPDATE achievements
   SET name = REPLACE(name, 'Snake', 'Schlange'),
       description = REPLACE(description, 'Snake', 'Schlange')
 WHERE name LIKE '%Snake%' OR description LIKE '%Snake%';
