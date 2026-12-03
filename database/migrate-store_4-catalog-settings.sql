-- Shop-Einstellungen: Preise, Mindestlevel und Verkaufsstatus des statischen
-- Katalogs (Kosmetik und Tipp-Pakete) im Admin-Bereich pflegbar machen.
--
-- NULL bei price/min_level bedeutet: Standardwert aus includes/store.php.
-- Eine fehlende Zeile bedeutet ebenfalls Standardwerte.
-- Wiederholbar: CREATE TABLE IF NOT EXISTS.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS store_catalog_overrides (
  item_key   VARCHAR(64)  NOT NULL,
  price      INT UNSIGNED NULL DEFAULT NULL,
  min_level  INT UNSIGNED NULL DEFAULT NULL,
  is_active  TINYINT(1)   NOT NULL DEFAULT 1,
  updated_by INT UNSIGNED NULL DEFAULT NULL,
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (item_key),
  CONSTRAINT fk_store_override_user FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
