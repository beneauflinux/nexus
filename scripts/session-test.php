<?php
/**
 * NEXUS Arcade – Session-Lock oder PHP-FPM-Pool?
 * ============================================================================
 * Schickt mehrere Anfragen gleichzeitig und misst, ob sie sich gegenseitig
 * blockieren. PHP sperrt die Session-Datei für die Dauer einer Anfrage; wenn
 * Aufrufe mit demselben Cookie in Treppenstufen fertig werden (T, 2T, 3T, 4T),
 * serialisiert der Session-Lock. Werden sie mit getrennten Cookies genauso
 * langsam, limitiert der PHP-FPM-Pool oder die CPU.
 *
 * Aufruf:
 *   php scripts/session-test.php https://duopen.de
 *   php scripts/session-test.php https://duopen.de --rounds=8 --k=4
 *   php scripts/session-test.php https://duopen.de --seconds=120   (Dauerbetrieb)
 *   php scripts/session-test.php https://duopen.de --out=storage/bench/session.csv
 *
 * Jede einzelne Anfrage landet sofort in einer CSV (eine Zeile je Aufruf, mit
 * fflush) und die Zusammenfassung in einer .txt daneben — standardmäßig unter
 * storage/bench/, also nicht in git. Damit sind die Zahlen belegbar.
 *
 * Verglichen werden drei Fälle, jeweils k Anfragen gleichzeitig:
 *   gleiche-session    ein Cookie für alle
 *   eigene-sessions    jede Anfrage ein eigenes Cookie
 *   statisch           CSS-Datei, kein PHP, kein Cookie
 *
 * Exit-Codes: 0 = gelaufen, 1 = nichts erreichbar, 2 = Aufruf falsch.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

$baseUrl = '';
$rounds  = 6;
$k       = 4;
$seconds = 0;
$outFile = '';

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--rounds=')) {
        $rounds = max(1, min(50, (int)substr($arg, 9)));
    } elseif (str_starts_with($arg, '--k=')) {
        $k = max(2, min(12, (int)substr($arg, 4)));
    } elseif (str_starts_with($arg, '--seconds=')) {
        $seconds = max(10, min(3600, (int)substr($arg, 10)));
    } elseif (str_starts_with($arg, '--out=')) {
        $outFile = substr($arg, 6);
    } elseif (str_starts_with($arg, '--')) {
        fwrite(STDERR, "Unbekannte Option: {$arg}\n");
        exit(2);
    } elseif ($baseUrl === '') {
        $baseUrl = $arg;
    }
}
if ($baseUrl === '') {
    fwrite(STDERR, "Aufruf: php scripts/session-test.php https://deine-domain.tld\n");
    exit(2);
}
$baseUrl = rtrim($baseUrl, '/');

require __DIR__ . '/lib/ca-bundle.php';

$ca = ca_bundle_path();

/** Ein Handle für eine Anfrage vorbereiten. */
function st_handle(string $url, ?string $cookie, ?string $ca): CurlHandle
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => 40,
        CURLOPT_USERAGENT      => 'NEXUS-Watch/1.0',
        CURLOPT_HTTPHEADER     => ['Cache-Control: no-cache'],
    ];
    if ($cookie !== null && $cookie !== '') $opts[CURLOPT_COOKIE] = $cookie;
    if ($ca !== null) $opts[CURLOPT_CAINFO] = $ca;
    else { $opts[CURLOPT_SSL_VERIFYPEER] = false; $opts[CURLOPT_SSL_VERIFYHOST] = 0; }
    curl_setopt_array($ch, $opts);
    return $ch;
}

/** Ein Cookie vom Server holen (Name=Wert). */
function st_cookie(string $baseUrl, ?string $ca): ?string
{
    $cookie = null;
    $ch = curl_init($baseUrl . '/login.php');
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_USERAGENT      => 'NEXUS-Watch/1.0',
        CURLOPT_HEADERFUNCTION => function ($ch, string $header) use (&$cookie): int {
            if (stripos($header, 'set-cookie:') === 0) {
                $pair = trim(explode(';', substr($header, 11))[0]);
                if (str_contains($pair, '=')) $cookie = $pair;
            }
            return strlen($header);
        },
    ];
    if ($ca !== null) $opts[CURLOPT_CAINFO] = $ca;
    else { $opts[CURLOPT_SSL_VERIFYPEER] = false; $opts[CURLOPT_SSL_VERIFYHOST] = 0; }
    curl_setopt_array($ch, $opts);
    curl_exec($ch);
    curl_close($ch);
    return $cookie;
}

/**
 * k Anfragen gleichzeitig abschicken.
 * @param string[] $cookies  je Anfrage ein Cookie (leer = ohne)
 * @return array{start:float, wall:int, times:int[], status:int[], bytes:int[], errors:string[]}
 */
function st_burst(string $url, array $cookies, ?string $ca): array
{
    $mh = curl_multi_init();
    $handles = [];
    foreach ($cookies as $cookie) {
        $ch = st_handle($url, $cookie, $ca);
        curl_multi_add_handle($mh, $ch);
        $handles[] = $ch;
    }
    $t0 = microtime(true);
    do {
        $mrc = curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 0.2);
    } while ($running > 0);
    $wall = (int)round((microtime(true) - $t0) * 1000);

    $times = []; $status = []; $bytes = []; $errors = [];
    foreach ($handles as $ch) {
        $info = curl_getinfo($ch);
        $times[]  = (int)round((float)($info['total_time'] ?? 0) * 1000);
        $status[] = (int)($info['http_code'] ?? 0);
        $bytes[]  = (int)($info['size_download'] ?? 0);
        $errors[] = (string)(curl_error($ch) ?: '');
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return ['start' => $t0, 'wall' => $wall, 'times' => $times, 'status' => $status, 'bytes' => $bytes, 'errors' => $errors];
}

/** Eine Zeile je Anfrage des Bursts sofort in die CSV schreiben. */
function st_write_rows($fp, array $burst, float $runStart, int $round, string $fall, string $pfad): void
{
    $t = (float)$burst['start'];
    $zeit = date('Y-m-d H:i:s', (int)$t) . sprintf('.%03d', (int)(($t - floor($t)) * 1000));
    foreach ($burst['times'] as $i => $ms) {
        fputcsv($fp, [
            $zeit,
            round($t - $runStart, 3),
            $round,
            $fall,
            $pfad,
            $burst['status'][$i] ?? 0,
            $ms,
            $burst['bytes'][$i] ?? 0,
            $burst['errors'][$i] ?? '',
        ]);
        fflush($fp);
    }
}

function st_median(array $v): int
{
    if ($v === []) return 0;
    sort($v);
    $n = count($v);
    return $n % 2 ? (int)$v[intdiv($n, 2)] : (int)(($v[$n / 2 - 1] + $v[$n / 2]) / 2);
}

$cookie = st_cookie($baseUrl, $ca);
if ($cookie === null) {
    fwrite(STDERR, "Kein Session-Cookie erhalten – läuft die Seite?\n");
    exit(1);
}

// ---------------------------------------------------------------- Ausgabedatei
if ($outFile === '') {
    $outFile = dirname(__DIR__) . '/storage/bench/session-' . date('Ymd-His') . '.csv';
}
$outDir = dirname($outFile);
if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    fwrite(STDERR, "Zielordner nicht anlegbar: {$outDir}\n");
    exit(2);
}
$fp = fopen($outFile, 'w');
if ($fp === false) {
    fwrite(STDERR, "Datei nicht schreibbar: {$outFile}\n");
    exit(2);
}
fputcsv($fp, ['zeit', 'sekunde', 'runde', 'fall', 'pfad', 'status', 'total_ms', 'bytes', 'fehler']);
fflush($fp);
$summaryFile = preg_replace('/\.csv$/i', '', $outFile) . '-summary.txt';

// Ausgabe sammeln: einmal auf den Schirm, einmal in die Zusammenfassung.
ob_start();

fwrite(STDERR, "Ziel: {$baseUrl}\nDatei: {$outFile}\n");

echo "Session-Lock-Test gegen {$baseUrl}\n";
echo "  Cookie: {$cookie}\n";
echo "  {$k} Anfragen gleichzeitig je Fall\n\n";

$cases = [
    'gleiche-session' => static fn(): array => array_fill(0, $k, $cookie),
    'eigene-sessions' => static function () use ($k, $baseUrl, $ca): array {
        $list = [];
        for ($i = 0; $i < $k; $i++) $list[] = st_cookie($baseUrl, $ca) ?? '';
        return $list;
    },
];

printf("  %-16s %4s %10s %10s %14s %8s\n", 'Fall', 'n', 'Wand', 'schnellste', 'Treppenfaktor', 'Status');
echo '  ' . str_repeat('-', 70) . "\n";

$result = [];
$stallEvents = ['single' => 0, 'together' => 0, 'queued' => 0];
$runStart = microtime(true);
$deadline = $seconds > 0 ? $runStart + $seconds : 0.0;
$round = 0;
$lastNote = $runStart;

while (true) {
    if ($deadline > 0) {
        if (microtime(true) >= $deadline) break;
    } elseif ($round >= $rounds) {
        break;
    }

    foreach ($cases as $name => $makeCookies) {
        $burst = st_burst($baseUrl . '/login.php', $makeCookies(), $ca);
        st_write_rows($fp, $burst, $runStart, $round + 1, $name, '/login.php');
        $times = $burst['times'];
        sort($times);
        $fastest = $times[0] ?? 0;
        $slowest = $times[count($times) - 1] ?? 0;
        $factor = $fastest > 0 ? round($slowest / $fastest, 2) : 0.0;
        $result[$name][] = ['wall' => $burst['wall'], 'fastest' => $fastest, 'slowest' => $slowest, 'factor' => $factor, 'status' => $burst['status']];

        // Aussetzer sofort protokollieren: gestaffelt = Warteschlange (Lock),
        // alle gleichzeitig lang = Pool oder CPU.
        if ($slowest > 1000) {
            $spread  = $slowest - $fastest;
            $slowCnt = count(array_filter($times, static fn(int $t): bool => $t > max(1000, $fastest * 3)));
            if ($slowCnt === 1) {
                $verdict = 'nur eine Anfrage – die anderen laufen normal';
                $stallEvents['single']++;
            } elseif ($spread < $slowest * 0.5) {
                $verdict = 'alle gleichzeitig lang (Pool/CPU)';
                $stallEvents['together']++;
            } else {
                $verdict = 'gestaffelt (Warteschlange/Lock)';
                $stallEvents['queued']++;
            }
            printf("  ! Runde %d %-16s %s ms · Wand %d ms → %s\n",
                $round + 1, $name, implode('/', $times), $burst['wall'], $verdict);
        }
    }

    $burst = st_burst($baseUrl . '/assets/css/style.css', array_fill(0, $k, ''), $ca);
    st_write_rows($fp, $burst, $runStart, $round + 1, 'statisch', '/assets/css/style.css');
    $times = $burst['times']; sort($times);
    $result['statisch'][] = [
        'wall' => $burst['wall'], 'fastest' => $times[0] ?? 0, 'slowest' => $times[count($times) - 1] ?? 0,
        'factor' => ($times[0] ?? 0) > 0 ? round($times[count($times) - 1] / $times[0], 2) : 0.0,
        'status' => $burst['status'],
    ];

    $round++;
    if (microtime(true) - $lastNote > 30) {
        fwrite(STDERR, sprintf("  %s: %d Runden\n", date('H:i:s'), $round));
        $lastNote = microtime(true);
    }
    usleep(300000);
}

fclose($fp);

foreach ($result as $name => $runs) {
    $walls = array_column($runs, 'wall');
    $fast  = array_column($runs, 'fastest');
    $facts = array_column($runs, 'factor');
    $ok    = 0;
    foreach ($runs as $r) foreach ($r['status'] as $s) if ($s === 200) $ok++;
    $total = 0;
    foreach ($runs as $r) $total += count($r['status']);
    printf("  %-16s %4d %7d ms %7d ms %14s %8s\n", $name, count($runs),
        st_median($walls), st_median($fast),
        number_format(st_median(array_map(static fn($f) => (int)round($f * 100), $facts)) / 100, 2, ',', '.'),
        $ok . '/' . $total);
}

echo "\nEinordnung:\n";

if (array_sum($stallEvents) > 0) {
    printf("  • Aussetzer beobachtet: %d-mal nur eine Anfrage je Runde, %d-mal alle gleichzeitig,\n"
        . "    %d-mal gestaffelt.\n", $stallEvents['single'], $stallEvents['together'], $stallEvents['queued']);
    if ($stallEvents['single'] > 0 && $stallEvents['queued'] === 0 && $stallEvents['together'] === 0) {
        echo "    Eine hängende Anfrage blockiert die gleichzeitigen anderen nicht – auch nicht bei\n"
            . "    gleichem Session-Cookie. Also weder Session-Lock noch ein erschöpfter Pool: Die\n"
            . "    Verzögerung entsteht in genau einem Worker (Start, Recycling oder Node-Aussetzer).\n";
    }
}

$same = $result['gleiche-session'] ?? [];
$own  = $result['eigene-sessions'] ?? [];
$stat = $result['statisch'] ?? [];

$sameFactor = st_median(array_map(static fn($r) => (int)round($r['factor'] * 100), $same)) / 100;
$ownFactor  = st_median(array_map(static fn($r) => (int)round($r['factor'] * 100), $own)) / 100;

if ($sameFactor >= $k * 0.6 && $ownFactor < $k * 0.6) {
    echo "  • Mit einem Cookie wachsen die Laufzeiten treppenförmig (Faktor {$sameFactor}), mit eigenen\n"
        . '    Cookies nicht (Faktor ' . number_format($ownFactor, 2, ',', '.') . "): Der Session-Lock serialisiert parallele Anfragen.\n";
} elseif ($ownFactor >= $k * 0.6 && $sameFactor >= $k * 0.6) {
    echo '  • Beide Fälle laufen treppenförmig (' . number_format($sameFactor, 2, ',', '.') . ' bzw. '
        . number_format($ownFactor, 2, ',', '.') . "): Der Server\n"
        . "    verarbeitet nur wenige PHP-Anfragen gleichzeitig – das ist der PHP-FPM-Pool oder die CPU,\n"
        . "    nicht der Session-Lock.\n";
} elseif ($sameFactor < $k * 0.6 && $ownFactor < $k * 0.6) {
    echo '  • Keine Treppen in beiden Fällen (' . number_format($sameFactor, 2, ',', '.') . ' bzw. '
        . number_format($ownFactor, 2, ',', '.') . "): Anfragen laufen\n"
        . "    parallel durch, weder Session-Lock noch Pool begrenzen. Aussetzer kommen dann aus\n"
        . "    einzelnen langsamen Anfragen (siehe scripts/bench-watch.php).\n";
} else {
    echo '  • Gemischt: gleiche Session Faktor ' . number_format($sameFactor, 2, ',', '.')
        . ', eigene Sessions ' . number_format($ownFactor, 2, ',', '.') . ". Die Rohwerte\n"
        . "    oben zeigen, welcher Fall ausbricht.\n";
}

$statWall = st_median(array_column($stat, 'wall'));
$ownWall  = st_median(array_column($own, 'wall'));
if ($statWall > 0 && $ownWall > 0) {
    printf("\n  Vergleich: statische Datei %d ms Wand für %d parallele Anfragen, PHP mit eigenen Sessions %d ms.\n",
        $statWall, $k, $ownWall);
}

// Ausgabe jetzt zeigen und zugleich als Zusammenfassung ablegen.
$report = (string)ob_get_clean();
echo $report;
if (file_put_contents($summaryFile, $report) === false) {
    fwrite(STDERR, "Zusammenfassung nicht schreibbar: {$summaryFile}\n");
}
printf("\nRohdaten: %s\nZusammenfassung: %s\n", $outFile, $summaryFile);

exit(0);
