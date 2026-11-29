-- ============================================================================
-- Migration 1.3.0: Rollen (User/Admin) für den Admin-Bereich
-- ----------------------------------------------------------------------------
-- Einmalig ausführen, z. B. in phpMyAdmin (Live-Datenbank auswählen → SQL-Tab).
-- Bestehende Nutzer bleiben unangetastet (DEFAULT 'user').
-- ============================================================================

ALTER TABLE users
  ADD COLUMN role ENUM('user','admin') NOT NULL DEFAULT 'user' AFTER is_active;

-- Optional: deinen eigenen Account zum Admin machen (Benutzername anpassen!):
-- UPDATE users SET role = 'admin' WHERE username = 'DEIN_BENUTZERNAME';
