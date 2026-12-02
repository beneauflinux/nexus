<?php
/**
 * NEXUS Arcade – Dauerbeobachtung der Antwortzeiten
 * ============================================================================
 * Fragt mehrere Pfade reihum ab und schreibt jede einzelne Anfrage sofort auf
 * die Platte (CSV, Zeile für Zeile mit fflush). Daneben entsteht eine
 * Zusammenfassung mit Quote und Muster. Beides lässt sich bei einem Hoster
 * einreichen, ohne dass die Messung nachträglich nachgebaut werden muss.
 *
 * Aufruf:
 *   php scripts/bench-watch.php https://duopen.de --seconds=300
 *   php scripts/bench-watch.php https://duopen.de --seconds=600 --pause=500
 *   php scripts/bench-watch.php https://duopen.de --out=storage/bench/duopen.csv
 *
 * Standardpfade und was sie trennen:
 *   /                    Startseite – PHP mit Datenbank
 *   /login.php           Login als Gast – PHP ohne Datenbankzugriff
 *   /assets/css/style.css  statische Datei – kein PHP, keine Datenbank
 *
 * Ausgabe liegt standardmäßig unter storage/bench/ und ist nicht in git.
 * Exit-Codes: 0 = Messung gelaufen, 1 = keine Seite erreichbar, 2 = Aufruf falsch.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

const WATCH_PATHS = [
    '/'                     => ['seite', 'PHP + Datenbank'],
    '/login.php'            => ['login', 'PHP ohne Datenbank (Gast)'],
    '/assets/css/style.css' => ['css', 'statisch'],
];

$baseUrl = '';
$seconds = 300;
$pauseMs = 400;
$outFile = '';
$analyzeFile = '';
$insecure = false;

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--seconds=')) {
        $seconds = max(10, min(3600, (int)substr($arg, 10)));
    } elseif (str_starts_with($arg, '--pause=')) {
        $pauseMs = max(0, min(10000, (int)substr($arg, 8)));
    } elseif (str_starts_with($arg, '--out=')) {
        $outFile = substr($arg, 6);
    } elseif (str_starts_with($arg, '--analyze=')) {
        $analyzeFile = substr($arg, 10);
    } elseif ($arg === '--insecure') {
        $insecure = true;
    } elseif (str_starts_with($arg, '--')) {
        fwrite(STDERR, "Unbekannte Option: {$arg}\n");
        exit(2);
    } elseif ($baseUrl === '') {
        $baseUrl = $arg;
    }
}

if ($baseUrl === '') {
    fwrite(STDERR, "Aufruf: php scripts/bench-watch.php https://deine-domain.tld [--seconds=300]\n");
    exit(2);
}
$baseUrl = rtrim($baseUrl, '/');

/** CA-Bündel suchen (fehlt unter Windows oft). */
function watch_ca_bundle(): ?string
{
    static $found = false;
    if ($found !== false) return $found;
    $candidates = [
        (string)ini_get('curl.cainfo'),
        (string)ini_get('openssl.cafile'),
        (string)(openssl_get_cert_locations()['default_cert_file'] ?? ''),
        'C:/Program Files/Git/usr/ssl/certs/ca-bundle.crt',
        '/etc/ssl/certs/ca-certificates.crt',
        '/etc/pki/tls/certs/ca-bundle.crt',
    ];
    $found = null;
    foreach ($candidates as $file) {
        if ($file !== '' && is_file($file)) { $found = $file; break; }
    }
    return $found;
}

$ca = watch_ca_bundle();

// ---------------------------------------------------------------- Ausgabedatei
if ($outFile === '') {
    $dir = dirname(__DIR__) . '/storage/bench';
    $outFile = $dir . '/watch-' . date('Ymd-His') . '.csv';
}
if ($analyzeFile !== '') {
    $outFile = $analyzeFile;
}
$outDir = dirname($outFile);
if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    fwrite(STDERR, "Zielordner nicht anlegbar: {$outDir}\n");
    exit(2);
}

$summaryFile = preg_replace('/\.csv$/i', '', $outFile) . '-summary.txt';

// Entweder neu messen oder eine vorhandene Rohdatendatei auswerten.
$rows = [];
$start = 0.0;
$reachable = 0;
if ($analyzeFile !== '') {
    $handle = fopen($analyzeFile, 'r');
    if ($handle === false) {
        fwrite(STDERR, "Datei nicht lesbar: {$analyzeFile}\n");
        exit(2);
    }
    $head = fgetcsv($handle) ?: [];
    while (($line = fgetcsv($handle)) !== false) {
        if ($line === [null] || count($line) < count($head)) continue;
        $row = array_combine($head, $line);
        foreach (['status', 'connect_ms', 'tls_ms', 'ttfb_ms', 'total_ms', 'bytes'] as $key) {
            $row[$key] = (int)$row[$key];
        }
        $row['sekunde'] = (float)$row['sekunde'];
        $rows[] = $row;
    }
    fclose($handle);
    // Messbeginn aus der Datei ableiten, damit die Dauer stimmt.
    $start = microtime(true) - ($rows === [] ? 0.0 : (float)end($rows)['sekunde']);
    $reachable = count(array_filter($rows, static fn(array $r): bool => $r['status'] === 200 && $r['fehler'] === ''));
    fwrite(STDERR, 'Auswertung von ' . $analyzeFile . ' (' . count($rows) . " Zeilen)\n");
} else {
$fp = fopen($outFile, 'w');
if ($fp === false) {
    fwrite(STDERR, "Datei nicht schreibbar: {$outFile}\n");
    exit(2);
}
fputcsv($fp, ['zeit', 'sekunde', 'art', 'pfad', 'status', 'connect_ms', 'tls_ms', 'ttfb_ms', 'total_ms', 'bytes', 'fehler']);
fflush($fp);


// ---------------------------------------------------------------- Messung
$start = microtime(true);
$rows  = [];
$reachable = 0;
$lastNote  = $start;

fwrite(STDERR, "Ziel: {$baseUrl}\nDauer: {$seconds}s, Pause {$pauseMs} ms\nDatei: {$outFile}\n");
if (str_starts_with($baseUrl, 'https') && $ca === null) {
    fwrite(STDERR, "Hinweis: kein CA-Bündel gefunden – Zertifikatsprüfung aus, Zeiten unberührt.\n");
}

while (microtime(true) - $start < $seconds) {
    foreach (WATCH_PATHS as $path => [$kind, $note]) {
        if (microtime(true) - $start >= $seconds) break;

        $ch = curl_init($baseUrl . $path);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_USERAGENT      => 'NEXUS-Watch/1.0',
            CURLOPT_HTTPHEADER     => ['Cache-Control: no-cache', 'Pragma: no-cache'],
        ];
        if ($ca !== null) $opts[CURLOPT_CAINFO] = $ca;
        if ($insecure || ($ca === null && str_starts_with($baseUrl, 'https'))) {
            $opts[CURLOPT_SSL_VERIFYPEER] = false;
            $opts[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        curl_setopt_array($ch, $opts);

        $t0   = microtime(true);
        $body = curl_exec($ch);
        $info = curl_getinfo($ch);
        $err  = curl_error($ch);
        curl_close($ch);

        $row = [
            'zeit'       => date('Y-m-d H:i:s', (int)$t0) . sprintf('.%03d', (int)(($t0 - floor($t0)) * 1000)),
            'sekunde'    => round($t0 - $start, 3),
            'art'        => $kind,
            'pfad'       => $path,
            'status'     => (int)($info['http_code'] ?? 0),
            'connect_ms' => (int)round((float)($info['connect_time'] ?? 0) * 1000),
            'tls_ms'     => (int)round((float)($info['appconnect_time'] ?? 0) * 1000),
            'ttfb_ms'    => (int)round((float)($info['starttransfer_time'] ?? 0) * 1000),
            'total_ms'   => (int)round((float)($info['total_time'] ?? 0) * 1000),
            'bytes'      => (int)($info['size_download'] ?? 0),
            'fehler'     => $body === false ? ($err ?: 'Abbruch') : '',
        ];

        fputcsv($fp, array_values($row));
        fflush($fp);
        $rows[] = $row;
        if ($row['status'] === 200 && $row['fehler'] === '') $reachable++;

        if (microtime(true) - $lastNote > 30) {
            fwrite(STDERR, sprintf("  %s: %d Anfragen\n", date('H:i:s'), count($rows)));
            $lastNote = microtime(true);
        }
        usleep($pauseMs * 1000);
    }
}
fclose($fp);
}

// ---------------------------------------------------------------- Auswertung
function watch_pct(array $values, float $p): int
{
    if ($values === []) return 0;
    sort($values);
    $idx = (int)ceil($p / 100 * count($values)) - 1;
    return (int)$values[max(0, min(count($values) - 1, $idx))];
}

$dauer = microtime(true) - $start;
$fehler = array_values(array_filter($rows, static fn(array $r): bool => $r['fehler'] !== '' || $r['status'] !== 200));

$lines = [];
$lines[] = 'NEXUS-Watch – Antwortzeiten ' . $baseUrl;
$lines[] = sprintf('Messfenster: %s bis %s (%.0f s), %d Anfragen, %d Fehler',
    $rows ? substr($rows[0]['zeit'], 0, 19) : '-',
    $rows ? substr(end($rows)['zeit'], 0, 19) : '-',
    $dauer, count($rows), count($fehler));
$lines[] = 'Client: ' . gethostname() . ', PHP ' . PHP_VERSION . (function_exists('curl_init') ? ', cURL' : ', Socket')
    . ($ca === null && str_starts_with($baseUrl, 'https') ? ', TLS ohne Zertifikatsprüfung (nur Messung)' : '');
$lines[] = '';
$lines[] = sprintf('%-7s %-26s %4s %7s %7s %7s %7s %6s %6s', 'Art', 'Bedeutung', 'n', 'p50', 'p90', 'p99', 'max', '>1 s', '>3 s');
$lines[] = str_repeat('-', 88);

foreach (WATCH_PATHS as $path => [$kind, $note]) {
    $set = array_values(array_filter($rows, static fn(array $r): bool => $r['art'] === $kind));
    if ($set === []) continue;
    $total = array_map(static fn(array $r): int => $r['total_ms'], $set);
    $over1 = count(array_filter($total, static fn(int $v): bool => $v > 1000));
    $over3 = count(array_filter($total, static fn(int $v): bool => $v > 3000));
    $lines[] = sprintf('%-7s %-26s %4d %6d ms %6d ms %6d ms %6d ms %5d %5d',
        $kind, $note, count($set),
        watch_pct($total, 50), watch_pct($total, 90), watch_pct($total, 99), max($total), $over1, $over3);
}

$lines[] = '';
$lines[] = 'Zusatzzeit durch Aussetzer (Summe der Überschüsse über 500 ms):';
$extraTotal = 0.0;
foreach (WATCH_PATHS as $path => [$kind, $note]) {
    $set = array_filter($rows, static fn(array $r): bool => $r['art'] === $kind);
    $extra = 0;
    foreach ($set as $r) {
        if ($r['total_ms'] > 500) $extra += $r['total_ms'] - 500;
    }
    $extraTotal += $extra / 1000;
    $lines[] = sprintf('  %-7s %6.1f s bei %d Anfragen', $kind, $extra / 1000, count($set));
}

$stalls = array_values(array_filter($rows, static fn(array $r): bool => $r['total_ms'] > 1000));
$lines[] = '';
$lines[] = 'Alle Anfragen über 1 Sekunde (' . count($stalls) . '):';
$prev = null;
foreach ($stalls as $r) {
    $gap = $prev === null ? '' : sprintf(' (+%.0f s)', $r['sekunde'] - $prev);
    $lines[] = sprintf('  %s %-7s %-24s ttfb %5d ms · gesamt %6d ms · verbinden %3d ms%s',
        $r['zeit'], $r['art'], $r['pfad'], $r['ttfb_ms'], $r['total_ms'], $r['connect_ms'], $gap);
    $prev = $r['sekunde'];
}

// Vergleich der drei Arten: sagt, welche Schicht hängt.
$stats = [];
foreach (['seite', 'login', 'css'] as $kind) {
    $set = array_values(array_filter($rows, static fn(array $r): bool => $r['art'] === $kind));
    $stats[$kind] = [
        'n'     => count($set),
        'stall' => count(array_filter($set, static fn(array $r): bool => $r['total_ms'] > 1000)),
    ];
}
$lines[] = '';
$lines[] = 'Einordnung:';
if ($stats['seite']['stall'] === 0 && $stats['login']['stall'] === 0 && $stats['css']['stall'] === 0) {
    $lines[] = '  Keine Aussetzer über 1 s in diesem Fenster.';
} elseif ($stats['seite']['stall'] > 0 && $stats['login']['stall'] === 0 && $stats['css']['stall'] === 0) {
    $lines[] = '  Nur die Seite mit Datenbankzugriff hakt, PHP ohne Datenbank und die statische Datei';
    $lines[] = '  sind stabil: Der Verdacht liegt bei MySQL (Verbindung, Abfrage, IO).';
} elseif ($stats['login']['stall'] > 0 && $stats['css']['stall'] === 0) {
    $lines[] = '  Auch PHP ohne Datenbankzugriff hakt, nur die statische Datei nicht: Das spricht für';
    $lines[] = '  den PHP-FPM-Pool (Worker-Start, Auslastung) oder die CPU des Hosters, nicht für MySQL.';
} elseif ($stats['css']['stall'] > 0) {
    $lines[] = '  Auch die statische Datei hat Aussetzer: Das deutet auf Host oder Leitung';
    $lines[] = '  (Auslastung, IO, Packet Loss), nicht auf PHP oder MySQL.';
}

$summary = implode("\n", $lines) . "\n";
file_put_contents($summaryFile, $summary);

echo $summary;
echo "\nRohdaten: {$outFile}\nZusammenfassung: {$summaryFile}\n";

exit($reachable > 0 ? 0 : 1);
