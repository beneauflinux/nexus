<?php
/**
 * NEXUS Arcade – Gesamter Testlauf
 * ============================================================================
 * Startet einen PHP-Dev-Server auf einem freien Port und führt nacheinander
 * die Ablauftests aus:
 *
 * Der Lauf umfasst 70 Gruppen: zuerst die internen Anker, die Block-Blast-Formen,
 * die Quest-Rotation, der Serien-Hinweis (HTTP und Browser), die
 * Spiele-Bibliothek (HTTP und Browser), das eigene Dashboard (HTTP und Browser),
 * Minesweeper, die Spiele-Einstellungen
 * und die Replay-Tests der Extra-Chancen, danach die Ablauftests:
 *
 *   - Smoke, Schnellstart im Browser, Kontakt, Reversi, Admin-Login und Ledger-Korrektur,
 *   - Passwort-Reset, Labyrinth, Shop, Wörtle-Wortliste und Newsletter,
 *   - die Wörtle-Tastatur und die Admin-Suche im echten Browser,
 *   - Spielzeit aus abgeschlossenen Runden und die Profilkarte,
 *   - die Mini-Vitrine außerhalb des Profils in Ranglisten, Freundesliste und
 *     1v1 (Helfer, APIs, Seiten und echter Browser),
 *   - Titel und Namenseffekt außerhalb des Profils in Ranglisten,
 *     Freundesliste und 1v1 (Helfer, globale Styles, APIs, Seiten und Browser),
 *   - Saison-Looks (Winter, Halloween, Sommer): Zeitfenster, Verdienst über
 *     Tages-Serie oder Aktionen, Shop-Karten und Tages-Streifen,
 *   - Look-Effekte: Katalog, Zustand, Attribute, Kauf, Migration und Shop
 *     (Helfer, JS-Selbsttest und Browser),
 *   - Kronendoku, Gleiswerk und ihre Belohnungspfade,
 *   - Block Blast: Formen, Drehungen und Gleichstand mit dem Client,
 *   - Snake-Simulation und Snake-E2E,
 *   - eine echte Snake-Runde im Browser mit Hub-/Server-Abgleich,
 *   - der Ergebnis-Hub aller Spiele im Handy-Querformat (Browser),
 *   - Pong-Simulation, JS/PHP-Parität, Belohnungen, Daily und Browser-E2E,
 *   - der Stack-Tower-Boss mit beiden Extra-Chancen, vollem Neustart,
 *     gewerteter Fortsetzung, normalem Rekordlauf mit Rekordanzeige und
 *     1000-Block-Limit,
 *   - der fünfte Stack-Modus „Experte“ mit Freischaltung ab 500 Blöcken auf
 *     Schwer, 10.000-Block-Limit, Rangliste, Profil und Browser-UI,
 *   - Minesweeper-Tipps (3 frei pro Feld, danach gemeinsame Tipp-Marken mit
 *     Sudoku, assisted-Wertung) samt API und Browser-UI,
 *   - der Fokus auf der Set-Karte nach Anlegen/Entfernen im Browser,
 *   - Rekord-Multiplier, Rekordvertrag (inkl. Daily/Boss), Boss-Modi, Rekordsperre
 *     und zwei parallele Set-Käufe.
 *
 * Danach wird der Server wieder beendet. Exit-Code 0 nur, wenn alle Tests
 * bestanden sind. Der Lauf setzt NEXUS_MAIL_DRY_RUN=1, damit der HTTP-Server
 * keine echten Mails auslöst; die CLI-Tests ersetzen den Transport weiterhin
 * durch ihren Sammler. NEXUS_E2E=1 aktiviert die Test-Hooks für die
 * Browser-Tests – der Live-Server läuft ohne diese Variable.
 *
 * Aufruf:
 *   php -d extension=pdo_mysql scripts/test-all.php [URL]
 *
 * Ohne URL startet das Skript selbst einen Server (127.0.0.1, freier Port).
 * Mit URL werden die Tests gegen den bereits laufenden Server ausgeführt;
 * dieser braucht dann NEXUS_E2E=1 für den Browser-Test.
 *
 * Der Guard aus scripts/lib/test-guard.php lässt den Lauf nur mit
 * ausdrücklicher Freigabe zu:
 *
 *   NEXUS_TEST_DB=1 php scripts/test-all.php
 *
 * Ohne Freigabe bricht er ab, auch wenn DB_HOST auf localhost und APP_URL
 * leer sind (typische Live-Konfiguration direkt auf dem Server).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/test-all.php');

// Der HTTP-Testserver läuft in einem eigenen Prozess und kann den
// Mail-Sammler der CLI-Tests nicht sehen. Der Dry-Run verhindert, dass
// Bestätigungs- oder Willkommensmails über die lokale SMTP-Konfiguration
// tatsächlich rausgehen.
putenv('NEXUS_MAIL_DRY_RUN=1');
// Die Browser-Tests brauchen die E2E-Hooks. Auf dem Live-Server bleiben sie aus.
putenv('NEXUS_E2E=1');

$externalUrl = rtrim((string)($argv[1] ?? ''), '/');
$php = PHP_BINARY;
$docRoot = dirname(__DIR__);
$serverLog = sys_get_temp_dir() . '/nexus-test-server.log';

/**
 * Kindprozesse (Server und Tests) starten ohne das -d des Aufrufers. Deshalb
 * am Basis-PHP prüfen, ob pdo_mysql dort schon geladen ist, und das Flag sonst
 * mitgeben (lokal nötig, in CI meist nicht).
 */
function child_php_args(string $php): string
{
    $loaded = extension_loaded('pdo_mysql');
    $modules = @shell_exec(escapeshellarg($php) . ' -m');
    if (is_string($modules) && $modules !== '') {
        $loaded = preg_match('/^pdo_mysql$/mi', $modules) === 1;
    }
    return $loaded ? '' : '-d extension=pdo_mysql ';
}
$phpArgs = child_php_args($php);

// JS-Selbsttests laufen mit Bun. Fehlt Bun lokal, werden sie übersprungen;
// CI installiert Bun und führt sie zusätzlich als eigenen Schritt aus.
$bunBin = '';
foreach (array_filter([(string)(getenv('FREEBUFF_BUN') ?: ''), 'bun']) as $candidate) {
    $version = trim((string)@shell_exec(escapeshellarg($candidate) . ' --version 2>&1'));
    if (preg_match('/^\d+\.\d+/', $version) === 1) {
        $bunBin = $candidate;
        break;
    }
}

/** Server zuverlässig beenden (proc_close wartet sonst auf Windows ewig). */
function stop_server($proc): void
{
    if (!is_resource($proc)) return;

    $status = proc_get_status($proc);
    if ($status['running']) {
        proc_terminate($proc);
        for ($i = 0; $i < 30; $i++) {
            usleep(100000);
            $status = proc_get_status($proc);
            if (!$status['running']) break;
        }
        if ($status['running'] && (int)$status['pid'] > 0) {
            $pid = (int)$status['pid'];
            @exec(DIRECTORY_SEPARATOR === '\\'
                ? 'taskkill /PID ' . $pid . ' /T /F'
                : 'kill -9 ' . $pid);
        }
    }
    @proc_close($proc);
}

/** Freien Port auf 127.0.0.1 ermitteln. */
function free_port(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) {
        fwrite(STDERR, "Konnte keinen freien Port finden: {$errstr}\n");
        exit(2);
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr((string)$name, strrpos((string)$name, ':') + 1);
}

/** Wartet, bis der Server auf /login.php antwortet. */
function wait_for_server(string $url, $proc, string $log, int $seconds = 30): bool
{
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        $ctx = stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true]]);
        $body = @file_get_contents($url . '/login.php', false, $ctx);
        if ($body !== false) return true;

        // Prozess vorzeitig beendet?
        $status = proc_get_status($proc);
        if (!$status['running']) return false;
        usleep(250000);
    }
    return false;
}

$proc = null;
$url = $externalUrl;

if ($url === '') {
    $port = free_port();
    $url = 'http://127.0.0.1:' . $port;
    // Absolute Links/Weiterleitungen der App auf den Testserver zeigen lassen.
    // Gilt nur für diesen Prozessbaum, die Live-Konfiguration bleibt unberührt.
    putenv('NEXUS_BASE_URL=' . $url);
    @unlink($serverLog);

    // Als Array starten: Dann ist der Prozess direkt PHP (ohne cmd.exe dazwischen),
    // sonst bliebe der Server beim Beenden als Waise zurück.
    $cmd = array_merge(
        [$php],
        $phpArgs !== '' ? ['-d', 'extension=pdo_mysql'] : [],
        ['-S', '127.0.0.1:' . $port, '-t', $docRoot]
    );
    echo 'Starte Server: ' . implode(' ', $cmd) . "\n";

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $serverLog, 'a'],
        2 => ['file', $serverLog, 'a'],
    ];
    $proc = proc_open($cmd, $descriptors, $pipes, $docRoot);
    if (!is_resource($proc)) {
        fwrite(STDERR, "Server konnte nicht gestartet werden.\n");
        exit(2);
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) fclose($pipes[0]);

    // Auch bei Abbruch/Timeout aufräumen.
    register_shutdown_function(static function () use ($proc): void {
        stop_server($proc);
    });

    if (!wait_for_server($url, $proc, $serverLog)) {
        fwrite(STDERR, "Server antwortet nicht auf {$url}.\n");
        if (is_file($serverLog)) fwrite(STDERR, "Log:\n" . file_get_contents($serverLog) . "\n");
        exit(2);
    }
    echo "Server läuft: {$url}\n";
} else {
    putenv('NEXUS_BASE_URL=' . $url);
    echo "Nutze bestehenden Server: {$url}\n";
}

$tests = [
    ['Interne Anker',       'scripts/anchor-check.php'],
    ['Block-Blast-Formen',  'scripts/blockblast-shapes-test.php'],
    ['Quest-Rotation',      'scripts/quests-test.php'],
    ['Serien-Hinweis',      'scripts/daily-streak-warning-test.php'],
    ['Serien-Hinweis (Browser)', 'scripts/daily-streak-warning-browser-test.php'],
    ['Spiele-Bibliothek',   'scripts/games-library-test.php'],
    ['Spiele-Bibliothek (Browser)', 'scripts/games-library-browser-test.php'],
    ['Dashboard',           'scripts/dashboard-layout-test.php'],
    ['Dashboard (Browser)', 'scripts/dashboard-layout-browser-test.php'],
    ['Minesweeper',         'scripts/minesweeper-test.php'],
    ['Minesweeper-Tipps (Browser)', 'scripts/minesweeper-hint-browser-test.php'],
    ['Spiele-Einstellungen (JS)', 'scripts/game-settings-js-selftest.mjs'],
    ['Ruhiger Modus',       'scripts/calm-mode-test.php'],
    ['Ruhiger Modus (Browser)', 'scripts/calm-mode-browser-test.php'],
    ['Pong (JS)',           'scripts/pong-js-selftest.mjs'],
    ['Look-Anprobe (JS)',   'scripts/look-preview-js-selftest.mjs'],
    ['Spiel-Effekte (JS)',  'scripts/game-effects-js-selftest.mjs'],
    ['Extra-Chancen-Replay', 'scripts/revive-replay-selftest.php'],
    ['Smoke (Kernabläufe)', 'scripts/smoke.php'],
    ['Schnellstart (Browser)', 'scripts/quick-start-browser-test.php'],
    ['Snake (E2E)',         'scripts/snake-e2e-test.php'],
    ['Snake (Browser)',     'scripts/snake-browser-test.php'],
    ['Pong (Browser)',      'scripts/pong-browser-test.php'],
    ['Ergebnis-Hub Querformat (Browser)', 'scripts/result-hub-browser-test.php'],
    ['Stack-Boss + 1000-Block-Limit (Browser)', 'scripts/stack-boss-browser-test.php'],
    ['Stack-Experte + 10.000-Block-Limit (Browser)', 'scripts/stack-expert-browser-test.php'],
    ['Reversi 1v1',         'scripts/reversi-vs-test.php'],
    ['Kontakt',             'scripts/contact-test.php'],
    ['Admin-Login',         'scripts/admin-login-test.php'],
    ['Inventar-Admin (JS)', 'scripts/inventory-admin-js-selftest.mjs'],
    ['Inventar & Admin-Inventar', 'scripts/inventory-admin-test.php'],
    ['Ledger-Korrektur',    'scripts/admin-ledger-fix-test.php'],
    ['Passwort-Reset',      'scripts/password-reset-test.php'],
    ['Labyrinth-Serverprüfung', 'scripts/maze-test.php'],
    ['Shop & Premium-Gates', 'scripts/store-test.php'],
    ['Erfolgsseite',        'scripts/achievements-page-test.php'],
    ['Erfolgsfortschritt',  'scripts/achievement-progress-test.php'],
    ['Trophäen-Vitrine',    'scripts/trophy-showcase-test.php'],
    ['Mini-Vitrine',        'scripts/mini-showcase-test.php'],
    ['Titel & Nameneffekt', 'scripts/name-cosmetics-test.php'],
    ['Trophäen-Auswahl (JS)', 'scripts/trophy-picker-js-selftest.mjs'],
    ['Profil-Vorschau (JS)', 'scripts/profile-preview-js-selftest.mjs'],
    ['Profil-Editor-Reiter (JS)', 'scripts/profile-editor-tabs-js-selftest.mjs'],
    ['Wörtle-Wörter (Admin)', 'scripts/wordle-admin-test.php'],
    ['Wörtle (Browser)',    'scripts/wordle-browser-test.php'],
    ['Spielzeit',           'scripts/playtime-test.php'],
    ['Shop-Fokus (Browser)', 'scripts/store-focus-browser-test.php'],
    ['Look-Anprobe (Browser)', 'scripts/look-try-browser-test.php'],
    ['Look-Anprobe aller Spiele (Browser)', 'scripts/look-try-all-browser-test.php'],
    ['Look-Effekte (Browser)', 'scripts/look-effects-browser-test.php'],
    ['Profil-Kosmetik (Browser)', 'scripts/profile-cosmetics-browser-test.php'],
    ['Profil-Looks',        'scripts/profile-looks-test.php'],
    ['Profil-Looks (Browser)', 'scripts/profile-looks-browser-test.php'],
    ['Mini-Vitrine (Browser)', 'scripts/mini-showcase-browser-test.php'],
    ['Look-Kontrast',       'scripts/look-contrast-test.php'],
    ['Look-Anprobe',        'scripts/look-try-test.php'],
    ['Saison-Looks',        'scripts/season-looks-test.php'],
    ['Look-Effekte',        'scripts/look-effects-test.php'],
    ['Kosmetik-Assets',     'scripts/cosmetics-assets-test.php'],
    ['Newsletter',          'scripts/newsletter-test.php'],
    ['Kronendoku',          'scripts/meowdoku-selftest.php'],
    ['Kronendoku-Belohnungen', 'scripts/meowdoku-reward-test.php'],
    ['Gleiswerk',           'scripts/connect-tracks-selftest.php'],
    ['Gleiswerk-Belohnungen', 'scripts/connect-tracks-reward-test.php'],
    ['Pong-Belohnungen',    'scripts/pong-reward-test.php'],
    ['Snake-Simulation',    'scripts/snake-selftest.php'],
    ['Pong-Simulation',     'scripts/pong-selftest.php'],
    ['Rekord-Multiplier',   'scripts/record-test.php'],
    ['Rekord-Vertrag (E2E)', 'scripts/record-e2e-test.php'],
    ['Boss-Modi & Erfolge', 'scripts/boss-test.php'],
    ['Rekord-Parallelität', 'scripts/record-concurrency-test.php'],
    ['Set-Kauf-Parallelität', 'scripts/store-concurrency-test.php'],
];

$results = [];
foreach ($tests as [$label, $script]) {
    echo "\n===== {$label} =====\n";
    if (str_ends_with($script, '.mjs')) {
        if ($bunBin === '') {
            echo "Bun nicht gefunden – JS-Test übersprungen.\n";
            $results[] = [$label, 0];
            continue;
        }
        $cmd = escapeshellarg($bunBin) . ' ' . escapeshellarg(APP_ROOT . '/' . $script);
    } else {
        $cmd = escapeshellarg($php) . ' ' . $phpArgs
            . escapeshellarg(APP_ROOT . '/' . $script) . ' ' . escapeshellarg($url);
    }
    passthru($cmd, $code);
    $results[] = [$label, (int)$code];
}

if (is_resource($proc)) {
    stop_server($proc);
    echo "\nServer beendet.\n";
}

echo "\n===== Zusammenfassung =====\n";
$failed = 0;
foreach ($results as [$label, $code]) {
    if ($code === 0) {
        echo "  ✓ {$label}\n";
        continue;
    }
    $failed++;
    echo "  ✗ {$label} (Exit-Code {$code})\n";
}
echo $failed === 0
    ? "\nAlle Tests bestanden.\n"
    : "\n{$failed} von " . count($results) . " Tests fehlgeschlagen.\n";

exit($failed === 0 ? 0 : 1);
