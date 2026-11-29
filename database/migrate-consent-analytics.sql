-- ============================================================================
--  Migration: Einwilligungen, Altersprüfung & anonyme Nutzungsstatistik
--  Version: 1.8.0
--
--  Nur für eine BESTEHENDE Datenbank ausführen – neue Installationen nutzen
--  bereits database/database.sql.
--
--  Ausführen z. B.:
--    mysql -u USER -p DATENBANK < database/migrate-consent-analytics.sql
--  oder im phpMyAdmin unter "SQL" einfügen.
--
--  Die Migration ist wiederholbar: Spalten werden nur ergänzt, wenn sie
--  fehlen; Tabellen werden mit CREATE TABLE IF NOT EXISTS angelegt.
-- ============================================================================

SET NAMES utf8mb4;

-- --------------------------------------------------------------------------
-- 1) Neue Spalten auf users (idempotent über information_schema)
-- --------------------------------------------------------------------------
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

CALL nexus_add_column('users', 'birthdate',
    'birthdate DATE NULL DEFAULT NULL AFTER avatar');
CALL nexus_add_column('users', 'terms_accepted_at',
    'terms_accepted_at DATETIME NULL DEFAULT NULL AFTER birthdate');
CALL nexus_add_column('users', 'analytics_consent',
    'analytics_consent TINYINT(1) NOT NULL DEFAULT 0 AFTER terms_accepted_at');
CALL nexus_add_column('users', 'analytics_consent_at',
    'analytics_consent_at DATETIME NULL DEFAULT NULL AFTER analytics_consent');

DROP PROCEDURE IF EXISTS nexus_add_column;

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
-- 3) Alte Bestwerte/Speicherstände der neu gestalteten Spiele zurücksetzen.
--    Blockfill und Labyrinth sind jetzt laufzeitgenerierte Level-Puzzles;
--    alte Runden-Ergebnisse wären irreführend. Achievements bleiben erhalten.
-- --------------------------------------------------------------------------
DELETE gs FROM game_scores gs
  JOIN games g ON g.id = gs.game_id
 WHERE g.game_key IN ('blockfill', 'maze');

DELETE sv FROM game_saves sv
  JOIN games g ON g.id = sv.game_id
 WHERE g.game_key IN ('blockfill', 'maze');
