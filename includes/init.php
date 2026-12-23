<?php
/**
 * Bootstrap: wird von jeder PHP-Seite als allererstes geladen.
 * - Fehlerbehandlung (keine Fehler im Frontend, alles ins Log)
 * - Konfiguration, Session, Datenbank, Hilfsfunktionen, Auth
 */

declare(strict_types=1);

// ---------- Zeitzone ----------
// Alle Zeitangaben (Daily, Quests, Fristen, Datumsanzeigen) laufen auf
// deutscher Zeit. includes/database.php gibt denselben Offset an MySQL weiter,
// damit PHP time() und MySQL NOW() dieselbe Uhr benutzen.
date_default_timezone_set('Europe/Berlin');

// ---------- Basispfade ----------
define('APP_ROOT', dirname(__DIR__));

/** Release-Nummer (nur noch Notnagel, wenn eine Asset-Datei fehlt) */
define('APP_VERSION', '1.20.4');

// ---------- Fehlerbehandlung ----------
error_reporting(E_ALL);
ini_set('display_errors', '0');           // Besucher sehen niemals PHP-Fehler
ini_set('log_errors', '1');
$logDir = APP_ROOT . '/storage/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
if (is_dir($logDir) && is_writable($logDir)) {
    ini_set('error_log', $logDir . '/php-errors.log');
}

set_exception_handler(function (Throwable $e): void {
    error_log('[GamingPlatform] Uncaught: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    if (APP_DEBUG) {
        die('<pre style="color:#f87171;background:#101114;padding:20px">' . htmlspecialchars((string)$e, ENT_QUOTES, 'UTF-8') . '</pre>');
    }
    die('<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Fehler</title></head>'
        . '<body style="background:#101114;color:#f2f3f5;font-family:system-ui,sans-serif;display:grid;place-items:center;min-height:100vh;margin:0">'
        . '<div style="text-align:center"><h1 style="color:#36d399">Ups, ein Fehler ist aufgetreten</h1>'
        . '<p>Bitte versuche es später erneut.</p></div></body></html>');
});

// ---------- Konfiguration laden ----------
require_once __DIR__ . '/config.php';

// ---------- Basis-URL automatisch erkennen ----------
// Tests gegen einen Dev-Server setzen NEXUS_BASE_URL, damit absolute Links
// und Weiterleitungen auf den Testserver zeigen – auch wenn config.php eine
// Live-APP_URL enthält. Im normalen Betrieb ist die Variable nicht gesetzt.
$baseOverride = getenv('NEXUS_BASE_URL');
if (is_string($baseOverride) && $baseOverride !== '') {
    define('BASE_URL', rtrim($baseOverride, '/'));
} elseif (APP_URL !== '') {
    define('BASE_URL', rtrim(APP_URL, '/'));
} else {
    $fsRoot = str_replace('\\', '/', APP_ROOT);
    $docRoot = str_replace('\\', '/', rtrim($_SERVER['DOCUMENT_ROOT'] ?? '', '/'));
    $base = '';
    if ($docRoot !== '' && str_starts_with($fsRoot, $docRoot)) {
        $base = substr($fsRoot, strlen($docRoot));
    }
    define('BASE_URL', rtrim($base, '/'));
}

// ---------- Kern-Module ----------
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/migrations.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/legal.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/consent.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/game_settings.php';
require_once __DIR__ . '/comfort.php';
require_once __DIR__ . '/admin-log.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/password-reset.php';
require_once __DIR__ . '/newsletter.php';
require_once __DIR__ . '/contact.php';
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/playtime.php';
require_once __DIR__ . '/chess_rating.php';
require_once __DIR__ . '/scoring.php';
require_once __DIR__ . '/achievements.php';
require_once __DIR__ . '/quests.php';
require_once __DIR__ . '/dashboard.php';
require_once __DIR__ . '/header.php';

// ---------- Session sicher starten ----------
if (session_status() === PHP_SESSION_NONE) {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// ---------- Sicherheits-Header ----------
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
