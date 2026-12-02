<?php
/**
 * NEXUS Arcade – Deploy-Prüfung
 * ============================================================================
 * Läuft nach dem Upload (z. B. als Plesk-Deploy-Aktion) und beantwortet eine
 * einzige Frage: Ist diese Installation gerade wirklich einsatzbereit?
 *
 *   1. Migrationen einspielen (gleicher Ablauf wie scripts/migrate.php) und
 *      danach prüfen, dass wirklich keine Datei mehr offen ist
 *   2. Datenbank: Verbindung, Tabellen, Spieldaten, Schreibrechte, Zeitzone
 *   3. Echte Seiten über HTTP: Startseite, Login mit CSRF-Token, Weiterleitung
 *      des Dashboards, check.php ohne Datenbankfehler, CSS mit richtigem
 *      Content-Type, manifest.json als gültiges JSON
 *
 * Exit-Codes: 0 = alles in Ordnung, 1 = mindestens eine Prüfung fehlgeschlagen,
 * 2 = Aufruf ohne URL.
 *
 * Aufruf:
 *   php scripts/post-deploy.php https://example.com
 *   php scripts/post-deploy.php https://example.com --skip-migrate --timeout=15
 *
 * Ohne URL wird APP_URL aus includes/config.php verwendet; ist die leer, bricht
 * das Skript mit Hinweis ab (die automatische Basis-URL-Erkennung braucht einen
 * Web-Request, den es auf der Kommandozeile nicht gibt).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

require __DIR__ . '/../includes/init.php';

const PD_TIMEOUT = 10;

$baseUrl   = '';
$skipMigr  = false;
$timeout   = PD_TIMEOUT;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--skip-migrate') {
        $skipMigr = true;
    } elseif (str_starts_with($arg, '--timeout=')) {
        $timeout = max(3, (int)substr($arg, 10));
    } elseif (str_starts_with($arg, '--')) {
        fwrite(STDERR, "Unbekannte Option: {$arg}\n");
        exit(2);
    } elseif ($baseUrl === '') {
        $baseUrl = $arg;
    }
}

if ($baseUrl === '') {
    $baseUrl = defined('APP_URL') ? (string)APP_URL : '';
}
$baseUrl = rtrim($baseUrl, '/');

if ($baseUrl === '') {
    fwrite(STDERR, "Keine URL angegeben und APP_URL ist leer.\n");
    fwrite(STDERR, "Aufruf: php scripts/post-deploy.php https://deine-domain.tld\n");
    exit(2);
}

// ---------------------------------------------------------------- Ausgabe
$checks   = 0;
$failures = 0;
$failedLabels = [];
$migrationsRan = [];

function pd_check(string $label, bool $ok, string $detail = ''): void
{
    global $checks, $failures, $failedLabels;
    $checks++;
    if ($ok) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failures++;
    $failedLabels[] = $label;
    echo "  ✗ {$label}" . ($detail !== '' ? " – {$detail}" : '') . "\n";
}

/** Eine Seite abrufen; folgt keinen Weiterleitungen, damit 302 sichtbar bleibt. */
function pd_http(string $url, int $timeout): array
{
    $context = stream_context_create([
        'http' => [
            'method'          => 'GET',
            'timeout'         => $timeout,
            'follow_location' => 0,
            'ignore_errors'   => true,
            'header'          => "User-Agent: NEXUS-Deploy-Check\r\n",
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);

    $body    = @file_get_contents($url, false, $context);
    $status  = 0;
    $headers = [];

    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
            $status  = (int)$m[1];
            $headers = [];
            continue;
        }
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }
    }

    return [
        'status'  => $status,
        'headers' => $headers,
        'body'    => is_string($body) ? $body : '',
        'ok'      => is_string($body),
    ];
}

echo "NEXUS Arcade – Deploy-Prüfung\n";
echo "  URL:         {$baseUrl}\n";
echo "  Datenbank:   " . DB_NAME . ' @ ' . DB_HOST . "\n";
echo "  PHP:         " . PHP_VERSION . "\n\n";

// ---------------------------------------------------------------- Datenbank
echo "Datenbank\n";

$dbOk = true;
try {
    db(true);
} catch (Throwable $e) {
    $dbOk = false;
    pd_check('Verbindung zur Datenbank', false, $e->getMessage());
}

if ($dbOk) {
    pd_check('Verbindung zur Datenbank', true);

    // 1) Migrationen einspielen – gleicher Ablauf wie scripts/migrate.php.
    if ($skipMigr) {
        echo "  ⊘ Migrationen – ÜBERSPRUNGEN (--skip-migrate)\n";
    } else {
        migration_ensure_table();
        $pending = migration_pending();
        if ($pending) {
            echo '  → ' . count($pending) . " offene Migration(en) werden eingespielt:\n";
            foreach ($pending as $file) {
                try {
                    $count = migration_run_file($file);
                    migration_mark($file, 'run');
                    $migrationsRan[] = $file;
                    echo "    ✓ {$file} ({$count} Anweisung" . ($count === 1 ? '' : 'en') . ")\n";
                } catch (Throwable $e) {
                    pd_check("Migration {$file}", false, $e->getMessage());
                }
            }
        }
    }

    $stillPending = migration_pending();
    pd_check(
        'Keine offenen Migrationen',
        $stillPending === [],
        $stillPending ? 'offen: ' . implode(', ', $stillPending) : ''
    );

    // 2) Schema und Daten
    pd_check('Tabelle users vorhanden', db_table_exists('users'));
    pd_check('Tabelle games vorhanden', db_table_exists('games'));

    $gameCount = (int)db_val('SELECT COUNT(*) FROM games WHERE is_active = 1');
    pd_check('Aktive Spiele vorhanden', $gameCount > 0, "gezählt: {$gameCount}");

    // 3) Laufzeitumgebung
    $logDir = APP_ROOT . '/storage/logs';
    pd_check('storage/logs beschreibbar', is_dir($logDir) && is_writable($logDir), $logDir);

    pd_check(
        'Zeitzone Europe/Berlin',
        date_default_timezone_get() === 'Europe/Berlin',
        'aktiv: ' . date_default_timezone_get()
    );
}

// ---------------------------------------------------------------- Seiten
echo "\nSeiten\n";

$pages = [
    ['/', ['200'], 'NEXUS', 'Startseite'],
    ['/login.php', ['200'], 'name="csrf_token"', 'Login mit CSRF-Token'],
];
foreach ($pages as [$path, $expected, $needle, $label]) {
    $res = pd_http($baseUrl . $path, $timeout);
    $ok  = $res['ok'] && in_array((string)$res['status'], $expected, true) && str_contains($res['body'], $needle);
    $why = '';
    if (!$res['ok']) {
        $why = 'keine Antwort';
    } elseif (!in_array((string)$res['status'], $expected, true)) {
        $why = 'HTTP ' . $res['status'];
    } elseif (!str_contains($res['body'], $needle)) {
        $why = "Inhalt ohne \"{$needle}\"";
    }
    pd_check($label . " ({$path})", $ok, $why);
}

// Dashboard ohne Anmeldung muss auf den Login umleiten.
$res = pd_http($baseUrl . '/dashboard.php', $timeout);
$location = $res['headers']['location'] ?? '';
pd_check(
    'Dashboard leitet ohne Login um',
    $res['ok'] && (int)$res['status'] === 302 && str_contains($location, 'login.php'),
    'HTTP ' . $res['status'] . ($location !== '' ? " → {$location}" : '')
);

// check.php darf keinen Datenbankfehler zeigen (200 als Admin, 302 als Gast).
$res  = pd_http($baseUrl . '/check.php', $timeout);
$body = $res['body'];
$errorMarkers = ['SQLSTATE', 'DB-Fehler', 'Datenbank nicht erreichbar', 'Wartung'];
$found = '';
foreach ($errorMarkers as $marker) {
    if (str_contains($body, $marker)) {
        $found = $marker;
        break;
    }
}
pd_check(
    'check.php ohne Systemfehler',
    $res['ok'] && in_array((int)$res['status'], [200, 302], true) && $found === '',
    $found !== '' ? "Fehlermarkierung \"{$found}\"" : 'HTTP ' . $res['status']
);

// Statische Dateien: erreichbar und mit passendem Content-Type.
$res = pd_http($baseUrl . '/assets/css/style.css', $timeout);
$ct  = $res['headers']['content-type'] ?? '';
pd_check(
    'CSS erreichbar (text/css)',
    $res['ok'] && (int)$res['status'] === 200 && str_contains($ct, 'text/css'),
    'HTTP ' . $res['status'] . ', Content-Type: ' . ($ct !== '' ? $ct : 'fehlt')
);

$res = pd_http($baseUrl . '/manifest.json', $timeout);
pd_check(
    'manifest.json ist gültiges JSON',
    $res['ok'] && (int)$res['status'] === 200 && is_array(json_decode($res['body'], true)),
    'HTTP ' . $res['status']
);

// ---------------------------------------------------------------- Ergebnis
$status = [
    'checked_at'         => date('Y-m-d H:i:s'),
    'checked_at_ts'      => time(),
    'url'                => $baseUrl,
    'php'                => PHP_VERSION,
    'app_version'        => APP_VERSION,
    'ok'                 => $failures === 0,
    'checks'             => $checks,
    'failures'           => $failures,
    'failed'             => $failedLabels,
    'pending_migrations' => $dbOk ? migration_pending() : [],
    'migrations_ran'     => $migrationsRan,
];
$statusSaved = deploy_status_write($status);

echo "\n" . str_repeat('-', 60) . "\n";
echo $statusSaved
    ? "  Status gespeichert (storage/logs/deploy-status.json).\n"
    : "  ! Statusdatei konnte nicht geschrieben werden – storage/logs prüfen.\n";
if ($failures === 0) {
    echo "✓ Deploy-Prüfung bestanden ({$checks} Prüfungen).\n";
    exit(0);
}

echo "✗ Deploy-Prüfung fehlgeschlagen: {$failures} von {$checks} Prüfungen.\n";
echo "  Details siehe oben; auf dem Server zusätzlich php scripts/migrate.php --status.\n";
exit(1);
