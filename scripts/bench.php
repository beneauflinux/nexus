<?php
/**
 * NEXUS Arcade – Antwortzeiten messen
 * ============================================================================
 * Misst für die wichtigsten Seiten die Zeit bis zum ersten Byte (TTFB) und die
 * Gesamtzeit, jeweils mehrfach, und stellt sie einer statischen Datei gegenüber.
 * Damit lässt sich trennen, ob eine träge Installation am Server/Netz liegt
 * oder an PHP und der Datenbank.
 *
 * Aufruf:
 *   php scripts/bench.php https://deine-domain.tld
 *   php scripts/bench.php https://deine-domain.tld --runs=5 --timeout=20
 *   php scripts/bench.php https://deine-domain.tld --insecure   (nur messen, ohne Zertifikatsprüfung)
 *   php scripts/bench.php http://127.0.0.1:8080 --path=/ --path=/dashboard.php
 *
 * Ohne URL wird APP_URL aus includes/config.php verwendet.
 * Exit-Codes: 0 = Messung gelaufen, 1 = keine Seite erreichbar, 2 = Aufruf ohne URL.
 *
 * Hinweis für Git Bash unter Windows: Argumente wie --path=/dashboard.php werden
 * von der Shell in einen Windows-Pfad umgeschrieben. Dort mit
 * MSYS2_ARG_CONV_EXCL='*' php scripts/bench.php … aufrufen.
 *
 * Gemessen wird ohne Cache (Cache-Control: no-cache plus eigener Query-Parameter)
 * und ohne Kompression, damit die Werte untereinander vergleichbar sind.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

require __DIR__ . '/../includes/init.php';

/** Seiten, die für das Gefühl „die Seite ist langsam" den Ausschlag geben. */
const BENCH_PAGES = [
    '/'                     => 'Startseite',
    '/games.php'            => 'Spieleübersicht',
    '/leaderboard.php'      => 'Rangliste',
    '/daily.php'            => 'Tägliche Challenge (Weiterleitung ohne Login)',
    '/dashboard.php'        => 'Dashboard (Weiterleitung ohne Login)',
    '/assets/css/style.css' => 'Statisch: CSS',
];

// ---------------------------------------------------------------- Argumente
$baseUrl  = '';
$runs     = 3;
$timeout  = 15;
$paths    = [];
$insecure = false;

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--runs=')) {
        $runs = max(1, min(20, (int)substr($arg, 7)));
    } elseif ($arg === '--insecure') {
        $insecure = true;
    } elseif (str_starts_with($arg, '--timeout=')) {
        $timeout = max(3, min(60, (int)substr($arg, 10)));
    } elseif (str_starts_with($arg, '--path=')) {
        $path = substr($arg, 7);
        if (!str_starts_with($path, '/')) {
            // Git Bash übersetzt Argumente wie --path=/dashboard.php in einen
            // Windows-Pfad, bevor PHP sie sieht.
            fwrite(STDERR, "--path muss mit / beginnen (erhalten: {$path}).\n");
            fwrite(STDERR, "In Git Bash den Aufruf mit MSYS2_ARG_CONV_EXCL='*' schützen.\n");
            exit(2);
        }
        $paths[$path] = $path;
    } elseif (str_starts_with($arg, '--')) {
        fwrite(STDERR, "Unbekannte Option: {$arg}\n");
        exit(2);
    } elseif ($baseUrl === '') {
        $baseUrl = $arg;
    }
}

$baseUrl = rtrim($baseUrl !== '' ? $baseUrl : (defined('APP_URL') ? (string)APP_URL : ''), '/');
if ($baseUrl === '') {
    fwrite(STDERR, "Keine URL angegeben und APP_URL ist leer.\n");
    fwrite(STDERR, "Aufruf: php scripts/bench.php https://deine-domain.tld\n");
    exit(2);
}

$pages = $paths ?: BENCH_PAGES;

// ---------------------------------------------------------------- Messung

/**
 * CA-Bündel suchen: ohne konfiguriertes curl.cainfo schlägt die
 * Zertifikatsprüfung unter Windows sonst mit „unable to get local issuer
 * certificate“ fehl, obwohl die Seite in Ordnung ist.
 */
function bench_ca_bundle(): ?string
{
    static $found = false;
    if ($found !== false) return $found;

    $candidates = [
        (string)ini_get('curl.cainfo'),
        (string)ini_get('openssl.cafile'),
        (string)(openssl_get_cert_locations()['default_cert_file'] ?? ''),
        'C:/Program Files/Git/usr/ssl/certs/ca-bundle.crt',
        'C:/Program Files (x86)/Git/usr/ssl/certs/ca-bundle.crt',
        '/etc/ssl/certs/ca-certificates.crt',
        '/etc/pki/tls/certs/ca-bundle.crt',
        '/usr/local/etc/openssl/cert.pem',
    ];

    $found = null;
    foreach ($candidates as $file) {
        if ($file !== '' && is_file($file)) {
            $found = $file;
            break;
        }
    }
    return $found;
}

/**
 * Eine Anfrage messen.
 * @return array{ok:bool, status:int, connect:float, ttfb:float, total:float, size:int, error:string}
 */
function bench_request(string $url, int $timeout): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_CONNECTTIMEOUT  => $timeout,
            CURLOPT_TIMEOUT         => $timeout,
            CURLOPT_USERAGENT       => 'NEXUS-Bench/1.0',
            CURLOPT_HTTPHEADER      => ['Cache-Control: no-cache', 'Pragma: no-cache'],
        ]);

        $ca = bench_ca_bundle();
        if ($ca !== null) {
            curl_setopt($ch, CURLOPT_CAINFO, $ca);
        }
        if (($GLOBALS['bench_insecure'] ?? false) === true) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        }

        $body = curl_exec($ch);
        $info   = curl_getinfo($ch);
        $err    = curl_error($ch);
        curl_close($ch);

        $ttfb = (float)($info['starttransfer_time'] ?? 0.0);
        $total = (float)($info['total_time'] ?? 0.0);

        return [
            'ok'      => $body !== false,
            'status'  => (int)($info['http_code'] ?? 0),
            'connect' => (float)($info['connect_time'] ?? 0.0),
            'ttfb'    => $ttfb > 0 ? $ttfb : $total,
            'total'   => $total,
            'size'    => (int)($info['size_download'] ?? 0),
            'error'   => $err,
        ];
    }

    // Ohne cURL-Erweiterung: eigener HTTP-Aufruf über einen Socket. Die
    // TLS-Aushandlung zählt dabei zur Verbindungszeit.
    $parts  = parse_url($url);
    $scheme = $parts['scheme'] ?? 'http';
    $host   = $parts['host'] ?? '127.0.0.1';
    $port   = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    $path   = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

    $start   = microtime(true);
    $socket  = @stream_socket_client(
        ($scheme === 'https' ? 'ssl://' : 'tcp://') . $host . ':' . $port,
        $errno,
        $errstr,
        (float)$timeout
    );
    if ($socket === false) {
        return ['ok' => false, 'status' => 0, 'connect' => 0.0, 'ttfb' => 0.0, 'total' => 0.0, 'size' => 0, 'error' => $errstr ?: 'Verbindung fehlgeschlagen'];
    }

    $connect = microtime(true) - $start;
    stream_set_timeout($socket, $timeout);
    fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: {$host}\r\nUser-Agent: NEXUS-Bench/1.0\r\n"
        . "Cache-Control: no-cache\r\nAccept: */*\r\nConnection: close\r\n\r\n");

    $body  = '';
    $ttfb  = 0.0;
    $first = microtime(true);
    while (!feof($socket)) {
        $chunk = fread($socket, 8192);
        if ($chunk === false || $chunk === '') {
            usleep(2000);
            $meta = stream_get_meta_data($socket);
            if ($meta['timed_out'] ?? false) break;
            continue;
        }
        if ($ttfb === 0.0) {
            $ttfb = microtime(true) - $first;
        }
        $body .= $chunk;
    }
    $total = microtime(true) - $start;
    fclose($socket);

    $status = 0;
    if (preg_match('#^HTTP/\S+\s+(\d{3})#', $body, $m) === 1) {
        $status = (int)$m[1];
    }

    return [
        'ok'      => $status > 0,
        'status'  => $status,
        'connect' => $connect,
        'ttfb'    => $ttfb > 0 ? $ttfb : $total,
        'total'   => $total,
        'size'    => strlen($body),
        'error'   => $status > 0 ? '' : 'keine gültige Antwort',
    ];
}

function bench_median(array $values): float
{
    if ($values === []) return 0.0;
    sort($values);
    $count = count($values);
    $mid   = intdiv($count, 2);
    return $count % 2 === 1 ? (float)$values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
}

function bench_ms(float $seconds, int $decimals = 0): string
{
    return number_format($seconds * 1000, $decimals, ',', '.');
}

// ---------------------------------------------------------------- Lauf
echo "NEXUS Arcade – Antwortzeiten\n";
echo "  Ziel:   {$baseUrl}\n";
echo "  Läufe:  {$runs} pro Seite, Zeitlimit {$timeout}s\n";
$GLOBALS['bench_insecure'] = $insecure;

echo "  Client: " . (function_exists('curl_init') ? 'cURL' : 'Socket') . ', PHP ' . PHP_VERSION . "\n";
if ($insecure) {
    echo "  TLS:    Zertifikatsprüfung aus (nur Messung)\n";
} elseif (function_exists('curl_init') && str_starts_with($baseUrl, 'https') && bench_ca_bundle() === null) {
    echo "  TLS:    kein CA-Bündel gefunden (curl.cainfo/openssl.cafile) – HTTPS braucht --insecure\n";
}
echo "\n";

printf("  %-38s %-6s %9s %11s %11s %8s\n", 'Seite', 'Status', 'Connect', 'TTFB', 'Gesamt', 'Größe');
echo '  ' . str_repeat('-', 88) . "\n";

$results   = [];
$reachable = 0;

foreach ($pages as $path => $label) {
    $url   = $baseUrl . $path . (str_contains($path, '?') ? '&' : '?') . 'bench=' . time();
    $ttfbs = [];
    $totals = [];
    $connects = [];
    $status = 0;
    $size   = 0;
    $error  = '';

    for ($i = 0; $i < $runs; $i++) {
        $r = bench_request($url, $timeout);
        if (!$r['ok']) {
            $error = $r['error'];
            continue;
        }
        $status   = $r['status'];
        $size     = $r['size'];
        $ttfbs[]  = $r['ttfb'];
        $totals[] = $r['total'];
        $connects[] = $r['connect'];
    }

    if ($ttfbs === []) {
        printf("  %-38s %-6s %9s %11s %11s %8s\n", $label, '—', '—', '—', '—', '—');
        echo '    ✗ ' . ($error !== '' ? $error : 'nicht erreichbar') . "\n";
        $results[$path] = ['label' => $label, 'ok' => false];
        continue;
    }

    $reachable++;
    $medianTotal = bench_median($totals);
    $worstTotal  = max($totals);
    $spikeLimit  = max(0.4, $medianTotal * 3);
    $spikes      = 0;
    foreach ($totals as $total) {
        if ($total > $spikeLimit) $spikes++;
    }

    $results[$path] = [
        'label'   => $label,
        'ok'      => true,
        'status'  => $status,
        'ttfb'    => bench_median($ttfbs),
        'total'   => $medianTotal,
        'connect' => bench_median($connects),
        'size'    => $size,
        'spread'  => max($ttfbs) - min($ttfbs),
        'spikes'  => $spikes,
        'worst'   => $worstTotal,
    ];

    printf(
        "  %-38s %-6d %8s ms %8s ms %8s ms %7s KB\n",
        $label,
        $status,
        bench_ms($results[$path]['connect']),
        bench_ms($results[$path]['ttfb']),
        bench_ms($results[$path]['total']),
        number_format($size / 1024, 0, ',', '.')
    );
}

echo "\n";

if ($reachable === 0) {
    echo "✗ Keine Seite erreichbar – URL, Netz und Webserver prüfen.\n";
    exit(1);
}

// ---------------------------------------------------------------- Einordnung
$static  = $results['/assets/css/style.css'] ?? null;
$phpTtfb = [];
foreach ($results as $path => $r) {
    if ($r['ok'] && $path !== '/assets/css/style.css') {
        $phpTtfb[] = $r['ttfb'];
    }
}
$phpMedian = bench_median($phpTtfb);
$connectMedian = bench_median(array_map(static fn(array $r): float => (float)$r['connect'], array_filter($results, static fn(array $r): bool => (bool)$r['ok'])));

echo "\nEinordnung\n";

$phpSpikes   = 0;
$staticSpikes = 0;
$spikeLines  = [];
foreach ($results as $path => $r) {
    if (!$r['ok'] || ($r['spikes'] ?? 0) === 0) continue;
    if ($path === '/assets/css/style.css') {
        $staticSpikes += (int)$r['spikes'];
    } else {
        $phpSpikes += (int)$r['spikes'];
    }
    $spikeLines[] = '  – ' . $r['label'] . ': ' . $r['spikes'] . ' von ' . $runs
        . ' Läufen über ' . bench_ms((float)max(0.4, $r['total'] * 3)) . ' ms, schlechtester '
        . bench_ms((float)$r['worst']) . ' ms';
}
if ($spikeLines !== []) {
    echo "  • Ausreißer (mehr als das Dreifache des Medians):\n" . implode("\n", $spikeLines) . "\n";
}

if ($static !== null && $static['ok'] && $connectMedian > 0.2) {
    echo "  • Verbindungsaufbau im Median " . bench_ms($connectMedian) . " ms: Das ist Netz-/Serverdistanz,\n"
        . "    bevor überhaupt PHP startet. Bei so einem Wert bremst die Leitung oder der Host,\n"
        . "    nicht die Anwendung.\n";
}

if ($static !== null && $static['ok']) {
    $staticTtfb = $static['ttfb'];

    if ($staticSpikes === 0 && $phpSpikes > 0) {
        echo "  • Ausfälle treffen nur PHP-Seiten, die statische Datei ist stabil: Das spricht für\n"
            . "    PHP-FPM, MySQL oder die Platte des Hosters (Worker-Start, Verbindungsaufbau,\n"
            . "    IO-Spitzen) – nicht für die Leitung und nicht für zu große Datenmengen.\n";
    } elseif ($staticSpikes > 0) {
        echo "  • Auch die statische Datei hat Ausreißer: Das deutet auf den Host oder die Leitung\n"
            . "    (Auslastung, IO, Packet Loss), nicht auf PHP.\n";
    } elseif ($staticTtfb > 0.4) {
        echo "  • Auch die statische CSS-Datei braucht " . bench_ms($staticTtfb) . " ms bis zum ersten Byte.\n"
            . "    Eine Datei ohne PHP und ohne Datenbank ist langsam – das spricht für den Server\n"
            . "    (CPU, Platte, Auslastung) oder die Leitung, nicht für den Anwendungscode.\n";
    } elseif ($phpMedian > 0.3 && $phpMedian > $staticTtfb * 3) {
        echo "  • Statisch " . bench_ms($staticTtfb) . " ms, PHP-Seiten " . bench_ms($phpMedian) . " ms: Der Unterschied\n"
            . "    entsteht in PHP und Datenbank. Kandidaten sind die Abfragen pro Seite, ein kleiner\n"
            . "    MySQL-Puffer oder eine kalte Verbindung – nicht die Leitung.\n";
    } else {
        echo "  • Statisch " . bench_ms($staticTtfb) . " ms, PHP-Seiten " . bench_ms($phpMedian) . " ms – der Abstand ist\n"
            . "    unauffällig. Wenn sich das langsam anfühlt, liegt es eher am Netz oder am Gerät.\n";
    }
}

$worst = null;
foreach ($results as $path => $r) {
    if ($r['ok'] && ($worst === null || $r['ttfb'] > $worst['ttfb'])) {
        $worst = $r + ['path' => $path];
    }
}
if ($worst !== null) {
    echo "  • Langsamste Seite: " . $worst['label'] . ' mit ' . bench_ms($worst['ttfb']) . " ms TTFB";
    if ($worst['spread'] > 0.3) {
        echo ' (Schwankung ' . bench_ms((float)$worst['spread']) . ' ms über die Läufe)';
    }
    echo ".\n";
}

echo "\nFertig. Für einen Vergleich: gleiche Messung noch einmal über ein anderes Netz\n"
    . "(z. B. Handy-Hotspot) – bleibt es langsam, liegt es am Server.\n";

exit(0);
