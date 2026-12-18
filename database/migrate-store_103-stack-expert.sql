-- ============================================================================
--  Migration: Stack Tower – 5. Modus „Experte“
--  Ergänzt den Schwierigkeits-ENUM von game_scores und game_sessions um
--  'expert'. Die Stufe wird ab 500 Blöcken auf Schwer freigeschaltet und hat
--  als einzige ein Blocklimit von 10.000.
--
--  Wiederholbar (idempotent): MODIFY auf denselben ENUM-Typ ändert nichts.
--  Ausführen mit: php scripts/migrate.php
-- ============================================================================

SET NAMES utf8mb4;

ALTER TABLE game_scores
  MODIFY difficulty ENUM('easy','medium','hard','boss','expert') NOT NULL DEFAULT 'easy';

ALTER TABLE game_sessions
  MODIFY difficulty ENUM('easy','medium','hard','boss','expert') NOT NULL DEFAULT 'easy';
