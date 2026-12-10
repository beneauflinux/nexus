-- ============================================================================
--  Snake: getrennte Bestwerte für Original und Extra
--  Für bestehende Datenbanken. Neue Installationen nutzen database/database.sql.
--  Die Migration ist idempotent.
-- ============================================================================

SET NAMES utf8mb4;

-- 1) Spalte game_scores.variant -------------------------------------------------
SET @tbl_exists := (
  SELECT COUNT(*) FROM information_schema.tables
   WHERE table_schema = DATABASE() AND table_name = 'game_scores'
);
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.columns
   WHERE table_schema = DATABASE() AND table_name = 'game_scores' AND column_name = 'variant'
);
SET @ddl := IF(@tbl_exists = 0 OR @col_exists > 0,
  'SELECT 1',
  'ALTER TABLE game_scores ADD COLUMN variant VARCHAR(16) NOT NULL DEFAULT ''original'' AFTER difficulty');
PREPARE nexus_snake_variant_stmt FROM @ddl;
EXECUTE nexus_snake_variant_stmt;
DEALLOCATE PREPARE nexus_snake_variant_stmt;

-- 2) Bestehende Snake-Zeilen aus dem Detail nachziehen -------------------------
-- Alte Zeilen ohne variant gelten als Original. Kaputtes JSON wird übersprungen.
UPDATE game_scores gs
  JOIN games g ON g.id = gs.game_id
   SET gs.variant = COALESCE(JSON_UNQUOTE(JSON_EXTRACT(gs.detail, '$.variant')), 'original')
 WHERE g.game_key = 'snake'
   AND gs.detail IS NOT NULL
   AND JSON_VALID(gs.detail)
   AND JSON_UNQUOTE(JSON_EXTRACT(gs.detail, '$.variant')) IN ('original', 'extra');

-- 3) Index für die getrennten Ranglisten --------------------------------------
SET @idx_exists := (
  SELECT COUNT(*) FROM information_schema.statistics
   WHERE table_schema = DATABASE() AND table_name = 'game_scores'
     AND index_name = 'idx_scores_lb_variant'
);
SET @ddl := IF(@tbl_exists = 0 OR @idx_exists > 0,
  'SELECT 1',
  'ALTER TABLE game_scores ADD INDEX idx_scores_lb_variant (game_id, variant, difficulty, score_value)');
PREPARE nexus_snake_variant_idx FROM @ddl;
EXECUTE nexus_snake_variant_idx;
DEALLOCATE PREPARE nexus_snake_variant_idx;
