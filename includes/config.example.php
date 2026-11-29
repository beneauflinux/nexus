<?php
/**
 * Beispielkonfiguration für NEXUS Arcade
 * ============================================================================
 * Diese Datei nach  includes/config.php  kopieren und die Werte eintragen:
 *
 *   cp includes/config.example.php includes/config.php
 *
 * includes/config.php  wird von Git ignoriert und darf niemals committet
 * werden – dort stehen die echten Datenbank-Zugangsdaten.
 * ============================================================================
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Datenbank
// ---------------------------------------------------------------------------
define('DB_HOST', 'localhost');       // mit Port z. B. 'localhost:3306'
define('DB_NAME', 'nexus');
define('DB_USER', 'nexus');
define('DB_PASS', '');
define('DB_CHARSET', 'utf8mb4');

// ---------------------------------------------------------------------------
// Anwendung
// ---------------------------------------------------------------------------
define('APP_NAME', 'NEXUS Arcade');

// Leer lassen für automatische Erkennung. Im Live-Betrieb die vollständige
// HTTPS-Adresse eintragen, z. B. 'https://nexus.example.com'.
define('APP_URL', '');

// Im Live-Betrieb unbedingt false – sonst werden Fehlerdetails angezeigt.
define('APP_DEBUG', false);
define('APP_ENV', 'production');

// ---------------------------------------------------------------------------
// Sessions und Login-Schutz
// ---------------------------------------------------------------------------
define('SESSION_NAME', 'nexus_sid');
define('REMEMBER_ME_DAYS', 30);
define('LOGIN_MAX_ATTEMPTS', 5);
define('LOGIN_LOCK_MINUTES', 15);

// ---------------------------------------------------------------------------
// Punkte, XP und Online-Status
// ---------------------------------------------------------------------------
define('POINTS_DAILY_CAP', 3000);
define('XP_BASE_STEP', 100);
define('ONLINE_THRESHOLD_MINUTES', 5);
