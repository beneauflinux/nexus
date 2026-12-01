-- ============================================================================
--  Migration 1.3.0: Rollen (User/Admin) für den Admin-Bereich
-- ----------------------------------------------------------------------------
--  Wiederholbar: Die Spalte wird nur angelegt, wenn sie noch fehlt – der
--  Runner darf diese Datei also auch auf einer Datenbank starten, in der sie
--  schon von Hand eingespielt wurde.
--
--  Ausführen z. B.:
--    php scripts/migrate.php
--  oder in phpMyAdmin unter "SQL".
--  Bestehende Nutzer bleiben unangetastet (DEFAULT 'user').
-- ============================================================================

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'users'
     AND COLUMN_NAME = 'role'
);

SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE users ADD COLUMN role ENUM(''user'',''admin'') NOT NULL DEFAULT ''user'' AFTER is_active',
  'SELECT 1');

PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Optional: deinen eigenen Account zum Admin machen (Benutzername anpassen!):
-- UPDATE users SET role = 'admin' WHERE username = 'DEIN_BENUTZERNAME';
