-- Punkte-Shop: Guthaben, Kosmetik, Verbrauchsgüter und Premium-/Boss-Zugänge.
-- Bestehende Punkte bleiben als total_points erhalten; points_spent zählt nur
-- die tatsächlich ausgegebenen Punkte.
--
-- Wiederholbar: Spalten/Tabellen werden nur ergänzt, wenn sie fehlen. Der
-- Runner (scripts/migrate.php) kann die Datei nach einem Teilabbruch erneut
-- ausführen, ohne an „Duplicate column“ zu scheitern.

SET NAMES utf8mb4;

-- --------------------------------------------------------------------------
-- 1) Guthaben
-- --------------------------------------------------------------------------
SET @tbl_exists := (
  SELECT COUNT(*) FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_stats'
);
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_stats' AND COLUMN_NAME = 'points_spent'
);
SET @ddl := IF(@tbl_exists = 0 OR @col_exists > 0,
  'SELECT 1',
  'ALTER TABLE user_stats ADD COLUMN points_spent INT NOT NULL DEFAULT 0 AFTER total_points');
PREPARE nexus_store_stmt FROM @ddl;
EXECUTE nexus_store_stmt;
DEALLOCATE PREPARE nexus_store_stmt;

-- --------------------------------------------------------------------------
-- 2) Dauerhafte Käufe, ausgerüstete Kosmetik und Verbrauchsgüter
-- --------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS user_entitlements (
  user_id    INT UNSIGNED NOT NULL,
  item_key   VARCHAR(64)  NOT NULL,
  kind       ENUM('cosmetic','game','boss') NOT NULL,
  price_paid INT UNSIGNED NOT NULL DEFAULT 0,
  acquired_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, item_key),
  KEY idx_entitlements_kind (user_id, kind),
  CONSTRAINT fk_entitlement_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_cosmetic_equipment (
  user_id  INT UNSIGNED NOT NULL,
  slot     VARCHAR(24) NOT NULL,
  item_key VARCHAR(64) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, slot),
  KEY idx_equipment_item (user_id, item_key),
  CONSTRAINT fk_equipment_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_equipment_entitlement FOREIGN KEY (user_id, item_key)
    REFERENCES user_entitlements (user_id, item_key) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_consumables (
  user_id  INT UNSIGNED NOT NULL,
  item_key VARCHAR(32) NOT NULL,
  quantity INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id, item_key),
  CONSTRAINT fk_consumable_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- 3) Premium- und Boss-Felder an games
-- --------------------------------------------------------------------------
SET @tbl_exists := (
  SELECT COUNT(*) FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'games'
);

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'games' AND COLUMN_NAME = 'is_premium'
);
SET @ddl := IF(@tbl_exists = 0 OR @col_exists > 0,
  'SELECT 1',
  'ALTER TABLE games ADD COLUMN is_premium TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active');
PREPARE nexus_store_stmt FROM @ddl;
EXECUTE nexus_store_stmt;
DEALLOCATE PREPARE nexus_store_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'games' AND COLUMN_NAME = 'unlock_price'
);
SET @ddl := IF(@tbl_exists = 0 OR @col_exists > 0,
  'SELECT 1',
  'ALTER TABLE games ADD COLUMN unlock_price INT UNSIGNED NOT NULL DEFAULT 0 AFTER is_premium');
PREPARE nexus_store_stmt FROM @ddl;
EXECUTE nexus_store_stmt;
DEALLOCATE PREPARE nexus_store_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'games' AND COLUMN_NAME = 'unlock_min_level'
);
SET @ddl := IF(@tbl_exists = 0 OR @col_exists > 0,
  'SELECT 1',
  'ALTER TABLE games ADD COLUMN unlock_min_level INT UNSIGNED NOT NULL DEFAULT 1 AFTER unlock_price');
PREPARE nexus_store_stmt FROM @ddl;
EXECUTE nexus_store_stmt;
DEALLOCATE PREPARE nexus_store_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'games' AND COLUMN_NAME = 'boss_enabled'
);
SET @ddl := IF(@tbl_exists = 0 OR @col_exists > 0,
  'SELECT 1',
  'ALTER TABLE games ADD COLUMN boss_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER unlock_min_level');
PREPARE nexus_store_stmt FROM @ddl;
EXECUTE nexus_store_stmt;
DEALLOCATE PREPARE nexus_store_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'games' AND COLUMN_NAME = 'boss_price'
);
SET @ddl := IF(@tbl_exists = 0 OR @col_exists > 0,
  'SELECT 1',
  'ALTER TABLE games ADD COLUMN boss_price INT UNSIGNED NOT NULL DEFAULT 0 AFTER boss_enabled');
PREPARE nexus_store_stmt FROM @ddl;
EXECUTE nexus_store_stmt;
DEALLOCATE PREPARE nexus_store_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'games' AND COLUMN_NAME = 'boss_min_level'
);
SET @ddl := IF(@tbl_exists = 0 OR @col_exists > 0,
  'SELECT 1',
  'ALTER TABLE games ADD COLUMN boss_min_level INT UNSIGNED NOT NULL DEFAULT 1 AFTER boss_price');
PREPARE nexus_store_stmt FROM @ddl;
EXECUTE nexus_store_stmt;
DEALLOCATE PREPARE nexus_store_stmt;

-- --------------------------------------------------------------------------
-- 4) assisted-Markierung und Boss-Schwierigkeit
-- --------------------------------------------------------------------------
SET @tbl_exists := (
  SELECT COUNT(*) FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'game_scores'
);
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'game_scores' AND COLUMN_NAME = 'assisted'
);
SET @ddl := IF(@tbl_exists = 0 OR @col_exists > 0,
  'SELECT 1',
  'ALTER TABLE game_scores ADD COLUMN assisted TINYINT(1) NOT NULL DEFAULT 0 AFTER won');
PREPARE nexus_store_stmt FROM @ddl;
EXECUTE nexus_store_stmt;
DEALLOCATE PREPARE nexus_store_stmt;

SET @ddl := IF(@tbl_exists = 0,
  'SELECT 1',
  'ALTER TABLE game_scores MODIFY COLUMN difficulty ENUM(''easy'',''medium'',''hard'',''boss'') NOT NULL DEFAULT ''easy''');
PREPARE nexus_store_stmt FROM @ddl;
EXECUTE nexus_store_stmt;
DEALLOCATE PREPARE nexus_store_stmt;

SET @tbl_exists := (
  SELECT COUNT(*) FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'game_sessions'
);
SET @ddl := IF(@tbl_exists = 0,
  'SELECT 1',
  'ALTER TABLE game_sessions MODIFY COLUMN difficulty ENUM(''easy'',''medium'',''hard'',''boss'') NOT NULL DEFAULT ''easy''');
PREPARE nexus_store_stmt FROM @ddl;
EXECUTE nexus_store_stmt;
DEALLOCATE PREPARE nexus_store_stmt;
