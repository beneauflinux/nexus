<?php
/**
 * NEXUS Arcade – Gesamter Testlauf
 * ============================================================================
 * Startet einen PHP-Dev-Server auf einem freien Port und führt nacheinander
 * die Ablauftests aus:
 *
 *   1. scripts/smoke.php            – Kernabläufe (Login, Wertung, Daily, 1v1)
 *   2. scripts/reversi-vs-test.php  – Reversi-1v1 bis zum Partieende
 *   3. scripts/admin-login-test.php – Login/Sichtbarkeit ohne user_stats
 *   4. scripts/password-reset-test.php – Token, Ablauf, Drosselung, Einlösen
 *   5. scripts/maze-test.php        – Serverlevel, Replay, Labyrinth-Wertung
 *   6. scripts/newsletter-test.php – Double-Opt-in, Warteschlange, Retry, Versand
 *   7. scripts/meowdoku-selftest.php – Generator, 200 Level, Fallback, Herzen
 *   8. scripts/meowdoku-reward-test.php – Sofortgutschrift und keine Doppelzahlung
 *   9. scripts/connect-tracks-selftest.php – Gleiswerk-Bank, Regeln, Wertung
 *  10. scripts/connect-tracks-reward-test.php – Gleiswerk-Belohnungen und API
 *  11. scripts/admin-ledger-fix-test.php – Ledger-Diagnose und Korrekturvarianten
 *
 * Vorab prüft scripts/anchor-check.php die internen Sprungmarken der App;
 * scripts/quests-test.php prüft die Quest-Rotation und das Login-Geschenk.
 * Danach wird der Server wieder beendet. Exit-Code 0 nur, wenn alle Tests
 * bestanden sind. Der Lauf setzt NEXUS_MAIL_DRY_RUN=1, damit der HTTP-Server
 * keine echten Mails auslöst; die CLI-Tests ersetzen den Transport weiterhin
 * durch ihren Sammler.
 *
 * Aufruf:
 *   php -d extension=pdo_mysql scripts/test-all.php [URL]
 *
 * Ohne URL startet das Skript selbst einen Server (127.0.0.1, freier Port).
 * Mit URL werden die Tests gegen den bereits laufenden Server ausgeführt.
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
    ['Quest-Rotation',      'scripts/quests-test.php'],
    ['Smoke (Kernabläufe)', 'scripts/smoke.php'],
    ['Reversi 1v1',         'scripts/reversi-vs-test.php'],
    ['Admin-Login',         'scripts/admin-login-test.php'],
    ['Ledger-Korrektur',    'scripts/admin-ledger-fix-test.php'],
    ['Passwort-Reset',      'scripts/password-reset-test.php'],
    ['Labyrinth-Serverprüfung', 'scripts/maze-test.php'],
    ['Shop & Premium-Gates', 'scripts/store-test.php'],
    ['Newsletter',          'scripts/newsletter-test.php'],
    ['Kronendoku',          'scripts/meowdoku-selftest.php'],
    ['Kronendoku-Belohnungen', 'scripts/meowdoku-reward-test.php'],
    ['Gleiswerk',           'scripts/connect-tracks-selftest.php'],
    ['Gleiswerk-Belohnungen', 'scripts/connect-tracks-reward-test.php'],
];

$results = [];
foreach ($tests as [$label, $script]) {
    echo "\n===== {$label} =====\n";
    $cmd = escapeshellarg($php) . ' ' . $phpArgs
        . escapeshellarg(APP_ROOT . '/' . $script) . ' ' . escapeshellarg($url);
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
