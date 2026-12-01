-- ============================================================================
--  Migration: Einwilligungen, Altersprüfung & anonyme Nutzungsstatistik
--  Version: 1.8.0
--
--  Wiederholbar: Spalten werden nur ergänzt, wenn sie fehlen; Tabellen werden
--  mit CREATE TABLE IF NOT EXISTS angelegt. Kein DELIMITER/Prozedur mehr, damit
--  der Runner (scripts/migrate.php) die Datei ausführen kann.
--
--  Ausführen z. B.:
--    php scripts/migrate.php
--  oder in phpMyAdmin unter "SQL".
-- ============================================================================

SET NAMES utf8mb4;

-- --------------------------------------------------------------------------
-- 1) Neue Spalten auf users (idempotent über information_schema)
-- --------------------------------------------------------------------------
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'users'
     AND COLUMN_NAME = 'birthdate'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE users ADD COLUMN birthdate DATE NULL DEFAULT NULL AFTER avatar',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'users'
     AND COLUMN_NAME = 'terms_accepted_at'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE users ADD COLUMN terms_accepted_at DATETIME NULL DEFAULT NULL AFTER birthdate',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'users'
     AND COLUMN_NAME = 'analytics_consent'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE users ADD COLUMN analytics_consent TINYINT(1) NOT NULL DEFAULT 0 AFTER terms_accepted_at',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'users'
     AND COLUMN_NAME = 'analytics_consent_at'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE users ADD COLUMN analytics_consent_at DATETIME NULL DEFAULT NULL AFTER analytics_consent',
  'SELECT 1');
PREPARE nexus_stmt FROM @ddl;
EXECUTE nexus_stmt;
DEALLOCATE PREPARE nexus_stmt;

-- --------------------------------------------------------------------------
-- 2) Anonyme Statistik-Tabellen
--    analytics_pageviews = Rohdaten (max. 90 Tage, keine IP-Adressen)
--    analytics_daily     = dauerhafte, aggregierte Tageswerte
-- --------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS analytics_pageviews (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id       INT UNSIGNED    NOT NULL,
  visitor_hash  CHAR(32)        NOT NULL,
  path          VARCHAR(190)    NOT NULL,
  referrer_host VARCHAR(190)    NULL DEFAULT NULL,
  region        VARCHAR(64)     NOT NULL DEFAULT 'Unbekannt',
  language      VARCHAR(16)     NULL DEFAULT NULL,
  timezone      VARCHAR(64)     NULL DEFAULT NULL,
  device        VARCHAR(16)     NOT NULL DEFAULT 'Desktop',
  browser       VARCHAR(32)     NOT NULL DEFAULT 'Andere',
  os            VARCHAR(16)     NOT NULL DEFAULT 'Andere',
  screen_w      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  screen_h      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_an_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  KEY idx_an_created (created_at),
  KEY idx_an_path (path),
  KEY idx_an_user (user_id, created_at),
  KEY idx_an_visitor (visitor_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS analytics_daily (
  day      DATE          NOT NULL,
  path     VARCHAR(190)  NOT NULL,
  region   VARCHAR(64)   NOT NULL DEFAULT 'Unbekannt',
  device   VARCHAR(16)   NOT NULL DEFAULT 'Desktop',
  browser  VARCHAR(32)   NOT NULL DEFAULT 'Andere',
  screen   VARCHAR(16)   NOT NULL DEFAULT '0x0',
  views    INT UNSIGNED  NOT NULL DEFAULT 0,
  PRIMARY KEY (day, path, region, device, browser, screen),
  KEY idx_an_daily_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- 3) Kein Daten-Reset mehr.
--
--    Ursprünglich (v1.8.0) wurden hier Bestwerte und Spielstände von Blockfill
--    und Labyrinth gelöscht, weil beide Spiele damals neu gestaltet wurden.
--    `database.sql` enthält diesen Altbestand längst nicht mehr, und eine
--    bestehende Installation, die diese Datei erst später über den Runner
--    einspielt, würde damit gültige Werte löschen. Deshalb ist der Reset hier
--    nur noch dokumentiert und läuft nicht mehr mit.
--
--    Wer ihn auf einer wirklich alten Datenbank bewusst nachholen will, führt
--    die beiden Anweisungen einmalig von Hand aus (z. B. in phpMyAdmin):
--
--    DELETE gs FROM game_scores gs
--      JOIN games g ON g.id = gs.game_id
--     WHERE g.game_key IN ('blockfill', 'maze');
--
--    DELETE sv FROM game_saves sv
--      JOIN games g ON g.id = sv.game_id
--     WHERE g.game_key IN ('blockfill', 'maze');
-- --------------------------------------------------------------------------
