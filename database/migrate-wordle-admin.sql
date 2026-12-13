-- ============================================================================
--  Migration: Wörtle-Wortliste im Admin-Bereich
--  Nur für eine BESTEHENDE Datenbank ausführen – neue Installationen nutzen
--  bereits database/database.sql.
--
--  Die Tabelle wordle_words ist nach dem ersten Zugriff maßgeblich. Der
--  Startbestand kommt einmalig aus includes/wordle.php; danach pflegt der
--  Admin-Reiter „Spiele“ die Liste.
--
--  wordle_daily_words hält das Tageswort pro Datum fest, damit alle Spieler
--  desselben Tages dasselbe Wort sehen, auch nach einer Listenänderung.
--
--  Wiederholbar: CREATE TABLE IF NOT EXISTS.
-- ============================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS wordle_words (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  -- Binär vergleichen: apfel und äpfel sind verschiedene Wörter.
  word        VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  sort_order  INT UNSIGNED NOT NULL DEFAULT 0,
  created_by  INT UNSIGNED NULL DEFAULT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_wordle_word (word),
  KEY idx_wordle_sort (sort_order),
  CONSTRAINT fk_wordle_word_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wordle_daily_words (
  challenge_date DATE        NOT NULL,
  word           VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  created_at     DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (challenge_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
