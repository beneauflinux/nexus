<?php
/**
 * NEXUS Arcade – Smoke-Test
 * ============================================================================
 * Prüft in einem Lauf die Kernpfade gegen einen laufenden Dev-/Live-Server:
 *
 *   1. Login zweier Wegwerf-Konten (HTTP, echte Session + CSRF)
 *   2. Wertung: Wörtle-Runde starten, lösen, einreichen → 120 Punkte und 60 XP
 *   3. Tages-Challenge: Daily-Runde lösen → Versuch abgeschlossen, Bonus
 *   4. 1v1: Einladung → Annahme → Partie bis zum Sieg → 30/3 Punkte
 *   5. Abbruch-Regel: angefangene Partie veraltet → "abgebrochen"
 *      und eine neue Herausforderung ist wieder möglich
 *   6. Mindestpunkt: ausgeschöpftes Tageslimit → genau 1 Punkt
 *
 * Alle Testkonten und deren Daten werden am Ende gelöscht (CASCADE).
 *
 * Aufruf:
 *   php -d extension=pdo_mysql scripts/smoke.php [http://127.0.0.1:8080]
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "pdo_mysql fehlt. Aufruf: php -d extension=pdo_mysql scripts/smoke.php\n");
    exit(2);
}

require __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/maze-solver.php';
require_once __DIR__ . '/lib/chrome-cdp.php';
require_once __DIR__ . '/lib/chrome-test.php';
require_once __DIR__ . '/lib/snake-test.php';

// Keine Wegwerf-Konten in einer produktiven Datenbank anlegen – nur mit
// ausdrücklicher Freigabe (NEXUS_TEST_DB=1) laufen lassen.
test_guard('scripts/smoke.php');

const SMOKE_PASSWORD = 'SmokeTest123!';

$baseUrl = rtrim((string)($argv[1] ?? (getenv('SMOKE_URL') ?: 'http://127.0.0.1:8080')), '/');

$checks = 0;
$failures = 0;
$skips = 0;
$skipped = [];

function check(string $label, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failures++;
    echo "  ✗ {$label}" . ($detail !== '' ? ' – ' . $detail : '') . "\n";
}

/**
 * Prüfung, die nicht laufen konnte (z. B. fehlender Browser).
 * Zählt nicht als bestanden – die Zusammenfassung weist sie aus.
 */
function skip(string $label, string $reason): void
{
    global $skips, $skipped;
    $skips++;
    $skipped[] = $label;
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

/** HTTP-Client mit eigenem Cookie-Jar (eine Session pro Testkonto). */
final class SmokeClient
{
    public string $csrf = '';
    private string $base;
    private string $jar;
    private string $lastError = '';

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nxs_smoke_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    public function error(): string
    {
        return $this->lastError;
    }

    /** Cookies aus dem Netscape-Jar für einen echten Browser setzen. */
    public function cookieValues(): array
    {
        $out = [];
        $lines = @file($this->jar, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach (is_array($lines) ? $lines : [] as $line) {
            if (str_starts_with($line, '#HttpOnly_')) $line = substr($line, 10);
            elseif (str_starts_with($line, '#')) continue;
            $parts = explode("\t", $line);
            if (count($parts) < 7) continue;
            $out[] = [
                'domain' => $parts[0],
                'path' => $parts[2],
                'secure' => $parts[3] === 'TRUE',
                'expires' => (int)$parts[4],
                'name' => $parts[5],
                'value' => $parts[6],
            ];
        }
        return $out;
    }

    /** @return array{code:int, body:string} */
    public function request(string $method, string $path, $body = null, bool $jsonBody = false): array
    {
        $ch = curl_init($this->base . $path);
        $headers = ['X-Requested-With: fetch'];
        if ($this->csrf !== '') $headers[] = 'X-CSRF-Token: ' . $this->csrf;

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 30,
        ]);

        // Echte Methoden statt CUSTOMREQUEST: nach einem Redirect muss cURL
        // (wie der Browser) mit GET weitermachen, nicht mit POST.
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        }

        if ($body !== null) {
            if ($jsonBody) {
                $headers[] = 'Content-Type: application/json';
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
            } else {
                curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : (string)$body);
            }
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $this->lastError = $raw === false ? (string)curl_error($ch) : '';
        curl_close($ch);

        return ['code' => $code, 'body' => is_string($raw) ? $raw : ''];
    }

    /** JSON-API aufrufen und dekodierte Antwort zurückgeben. */
    public function api(string $method, string $path, ?array $payload = null): array
    {
        $res = $this->request($method, $path, $payload, $payload !== null);
        $json = json_decode($res['body'], true);
        if (!is_array($json)) {
            $this->lastError = 'Ungültige Antwort (HTTP ' . $res['code'] . ')';
            return ['ok' => false, 'error' => $this->lastError, 'raw' => substr($res['body'], 0, 300)];
        }
        $json['__status'] = $res['code'];
        return $json;
    }

    /** Einloggen (Formular mit CSRF) und danach das API-Token aus dem Meta-Tag lesen. */
    public function login(string $identity, string $password): bool
    {
        $page = $this->request('GET', '/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) {
            $this->lastError = 'CSRF-Feld auf login.php nicht gefunden (HTTP ' . $page['code'] . ')';
            return false;
        }

        $this->request('POST', '/login.php', [
            'csrf_token' => $m[1],
            'identity'   => $identity,
            'password'   => $password,
        ]);

        $dash = $this->request('GET', '/dashboard.php');
        if (!preg_match('/<meta name="csrf-token" content="([^"]+)"/', $dash['body'], $mm)) {
            $this->lastError = 'Nicht eingeloggt (dashboard.php ohne CSRF-Meta)';
            return false;
        }
        $this->csrf = $mm[1];
        return true;
    }
}

/** Wegwerf-Konto anlegen (Passwort bekannt, Statistik-Zeile vorhanden). */
function smoke_user(string $username): int
{
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(SMOKE_PASSWORD, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$id]);
    return $id;
}

/** Seed einer laufenden Spielsession (für den Wörtle-Lösungsweg). */
function smoke_seed(string $token): int
{
    $state = json_decode((string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$token]), true);
    return is_array($state) ? (int)($state['seed'] ?? 0) : 0;
}

/** Warten, bis die Session mindestens $min Sekunden alt ist (Server-Mindestdauer). */
function wait_round(float $startedAt, float $min = 3.5): void
{
    $wait = $min - (microtime(true) - $startedAt);
    if ($wait > 0) usleep((int)ceil($wait * 1000000));
}

/** Die beim Start festgeschriebene Lösung aus der Session lesen. */
function smoke_wordle_answer(string $token): string
{
    $state = json_decode((string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$token]), true);
    if (is_array($state)) {
        $stored = wordle_clean_word((string)($state['answer'] ?? ''));
        if ($stored !== null) return $stored;
    }
    return wordle_answer(smoke_seed($token));
}

/** Eine vollständige Wörtle-Runde spielen und einreichen. */
function smoke_wordle_round(SmokeClient $client, bool $daily = false): array
{
    // Wörtle-Runden werden über api/wordle-start.php mit Seed angelegt.
    $start = $client->api('POST', '/api/wordle-start.php', $daily ? ['daily' => true] : []);
    $token = (string)($start['token'] ?? '');
    if ($token === '') return ['ok' => false, 'error' => $start['error'] ?? 'kein Token'];

    $startedAt = microtime(true);
    $answer = smoke_wordle_answer($token);
    $guess = $client->api('POST', '/api/wordle-guess.php', ['token' => $token, 'guess' => $answer]);
    if (($guess['ok'] ?? false) !== true) return ['ok' => false, 'error' => $guess['error'] ?? 'Vermutung abgelehnt'];

    // Genau der Aufruf, mit dem die Wörtle-Seite einen offenen Versuch lädt.
    $stateRes = $client->api('POST', '/api/wordle-guess.php', ['token' => $token]);

    wait_round($startedAt);
    $result = $client->api('POST', '/api/submit-score.php', ['token' => $token, 'result' => []]);
    $result['wordle_state'] = $stateRes;
    return $result;
}

/**
 * Frames für einen sauberen Stack-Turm (Testhilfe).
 *
 * Spiegelt die Simulation aus includes/stack.php, um für jeden Block den
 * Frame mit dem geringsten Versatz zur Turmmitte zu finden. Der Server prüft
 * die Runde anschließend trotzdem vollständig selbst nach.
 */
function smoke_stack_drops(int $seed, int $count, string $difficulty = 'medium'): array
{
    $cfg = stack_config($difficulty);
    $half = intdiv((int)$cfg['base_w'], 2);
    $fp = ['x0' => -$half, 'x1' => $half, 'z0' => -$half, 'z1' => $half];
    $rng = $seed & 0xFFFFFFFF;
    $side = rng2048_next($rng) < 0.5 ? 1 : -1;

    $drops = [];
    $start = 0;   // Frame, in dem der aktuelle Block bei t = 0 steht
    $streak = 0;  // perfekte Treffer in Folge (für das Plattform-Wachstum)
    $need = (int)$cfg['grow_streak'];

    for ($level = 1; $level <= $count; $level++) {
        $s = stack_block_setup($level, $fp, $cfg, $side);
        $axis = (string)$s['axis'];
        $w = (int)$s['width'];
        $from = $level === 1 ? 0 : 8;   // Mindestabstand zwischen Tipps

        // Nur der erste Durchlauf über den Turm zählt: Dort liegt der Frame
        // mit dem geringsten Versatz. (Später kreuzt der Block erneut, würde
        // die Aufzeichnung aber künstlich in die Länge ziehen.)
        $span = intdiv(2 * (int)$s['R'], max(1, (int)$s['speed'])) + 40;
        $bestT = $from;
        $bestDist = PHP_INT_MAX;
        for ($t = $from; $t < $from + $span; $t++) {
            $dist = abs(stack_position($s['side'], $s['speed'], $t, $s['R']));
            if ($dist < $bestDist) { $bestDist = $dist; $bestT = $t; }
            if ($dist === 0) break;
        }

        $drops[] = $start + $bestT;

        $p = stack_position($s['side'], $s['speed'], $bestT, $s['R']);
        $bLo = $p - intdiv($w, 2);
        $bHi = $bLo + $w;
        $oLo = max($fp[$axis . '0'], $bLo);
        $oHi = min($fp[$axis . '1'], $bHi);
        if ($oHi - $oLo <= 0) break;
        if ($oHi - $oLo < $w - (int)$s['tol']) {
            $fp[$axis . '0'] = $oLo;
            $fp[$axis . '1'] = $oHi;
            $streak = 0;
        } else {
            // Perfekt: dieselbe Wachstumsregel wie im Replay nachziehen.
            $streak++;
            if ($need > 0 && $streak % $need === 0) {
                $fp = stack_grow_footprint($fp, $cfg);
            }
        }

        $start = $drops[count($drops) - 1] + 1;
        $side = -$side;
    }

    return $drops;
}

/** Chromium/Chrome für die Pixelmessung finden (optional, sonst übersprungen). */
function smoke_chrome(): ?string
{
    // Explizit gesetzter Pfad gilt allein: so lässt sich der Übersprungen-Fall testen.
    $explicit = getenv('SMOKE_CHROME');
    if (is_string($explicit) && $explicit !== '') {
        return is_file($explicit) ? $explicit : null;
    }

    $candidates = array_filter([
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
        '/usr/bin/google-chrome',
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    ]);
    foreach ($candidates as $path) {
        if (is_file($path)) return $path;
    }
    return null;
}

/** Startet Chrome mit CDP-Port; gibt den Prozess-Handle zurück. */
function smoke_cdp_start(string $chrome, int $port, string $profile, string $log, string $windowSize = '390,844')
{
    // Array-Form: unter Unix startet Chrome direkt statt über eine Shell.
    // Nur so beendet proc_terminate() später den Browser und nicht nur die Shell.
    $cmd = [
        $chrome,
        '--headless=new',
        '--disable-gpu',
        '--no-first-run',
        '--no-default-browser-check',
        '--remote-debugging-port=' . $port,
        '--remote-allow-origins=*',
        '--user-data-dir=' . $profile,
        '--window-size=' . $windowSize,
        'about:blank',
    ];
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $log, 'a'],
        2 => ['file', $log, 'a'],
    ];
    $pipes = [];
    $proc = @proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('Chrome konnte nicht gestartet werden.');
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) fclose($pipes[0]);
    return $proc;
}

/** Liefert die WebSocket-URL der ersten CDP-Page (optional bis $deadline). */
function smoke_cdp_page_target(int $port, string $log, ?float $deadline = null): string
{
    $deadline = $deadline ?? microtime(true) + 15;
    $created = false;

    while (microtime(true) < $deadline) {
        $ch = curl_init('http://127.0.0.1:' . $port . '/json/list');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT => 2,
        ]);
        $json = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($code === 200 && is_string($json)) {
            $targets = json_decode($json, true);
            if (is_array($targets)) {
                foreach ($targets as $target) {
                    if (($target['type'] ?? '') === 'page' && !empty($target['webSocketDebuggerUrl'])) {
                        return (string)$target['webSocketDebuggerUrl'];
                    }
                }
            }
        }

        if (!$created && microtime(true) > $deadline - 10) {
            $created = true;
            $ch = curl_init('http://127.0.0.1:' . $port . '/json/new?about:blank');
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'PUT',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 1,
                CURLOPT_TIMEOUT => 2,
            ]);
            curl_exec($ch);
            curl_close($ch);
        }
        usleep(100000);
    }

    $tail = is_file($log) ? substr((string)file_get_contents($log), -1200) : '';
    throw new RuntimeException('CDP-Endpunkt nicht erreichbar.' . ($tail !== '' ? ' ' . $tail : ''));
}

/** Beendet den Chrome-Prozess und räumt Profil/Log auf. */
function smoke_cdp_stop($proc, string $profile, string $log): void
{
    chrome_test_kill($proc);

    if (is_dir($profile)) {
        // Chrome gibt Dateihandles erst kurz nach dem Prozessende frei.
        usleep(300000);
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($profile, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($profile);
            if (!is_dir($profile)) break;
            usleep(100000);
        }
    }
    @unlink($log);
}

/**
 * Führt eine temporäre Testseite per CDP in einem eigenen Chrome-Lauf aus.
 *
 * Die Testseite schreibt ihr Ergebnis als JSON in <pre id="out">. Gewartet
 * wird bis zur Gesamtdeadline; ein hängender Lauf wird beendet und liefert
 * eine klare Zeitlimit-Meldung. Bewusst ohne --virtual-time-budget: Chrome
 * hält die virtuelle Zeit an, solange Netzwerk-Anfragen offen sind.
 *
 * @return array{data?:array<string,mixed>,error?:string,timeout?:bool}
 */
function smoke_cdp_harness_json(
    string $baseUrl,
    string $root,
    string $harnessFile,
    string $html,
    string $chrome,
    int $timeoutSeconds,
    string $label,
    string $windowSize
): array {
    $harness = $root . '/' . $harnessFile;
    $port = smoke_cdp_free_port();
    $profile = sys_get_temp_dir() . '/nx_smoke_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_smoke_' . bin2hex(random_bytes(4)) . '.log';
    @mkdir($profile, 0700, true);
    $proc = null;
    $cdp = null;
    $deadline = microtime(true) + $timeoutSeconds;
    $timeoutError = "Chrome-Zeitlimit: „{$label}“ hat nach {$timeoutSeconds} s nicht geantwortet; Chrome wurde beendet.";
    $timeoutResult = ['error' => $timeoutError, 'timeout' => true];

    try {
        if (file_put_contents($harness, $html) === false) {
            return ['error' => 'Testseite konnte nicht geschrieben werden.'];
        }
        $proc = smoke_cdp_start($chrome, $port, $profile, $log, $windowSize);
        $ws = smoke_cdp_page_target($port, $log, $deadline);
        $cdp = new ChromeCdp($ws, max(0.05, $deadline - microtime(true)));
        $cdp->setTimeout(max(0.05, $deadline - microtime(true)));
        $cdp->call('Page.enable');
        $cdp->setTimeout(max(0.05, $deadline - microtime(true)));
        $cdp->call('Runtime.enable');
        $cdp->setTimeout(max(0.05, $deadline - microtime(true)));
        $cdp->call('Page.navigate', ['url' => $baseUrl . '/' . $harnessFile]);

        while (microtime(true) < $deadline) {
            $cdp->setTimeout(max(0.05, $deadline - microtime(true)));
            try {
                $raw = $cdp->evaluate(
                    "(function () { var o = document.getElementById('out'); return o ? String(o.textContent || '') : ''; })()"
                );
            } catch (Throwable $e) {
                if (microtime(true) >= $deadline) break;
                // Der Ausführungskontext wechselt während der Navigation.
                usleep(100000);
                continue;
            }
            if (is_string($raw) && str_starts_with($raw, '{')) {
                $data = json_decode($raw, true);
                if (is_array($data) && $data !== []) {
                    return ['data' => $data];
                }
            }
            usleep(100000);
        }

        return $timeoutResult;
    } catch (Throwable $e) {
        if (microtime(true) >= $deadline) return $timeoutResult;
        return ['error' => 'Browser-Prüfung fehlgeschlagen: ' . $e->getMessage()];
    } finally {
        if ($cdp instanceof ChromeCdp) $cdp->close();
        try {
            smoke_cdp_stop($proc, $profile, $log);
        } catch (Throwable $e) {
            // Aufräumfehler darf das Ergebnis nicht verdecken.
        }
        @unlink($harness);
    }
}

/**
 * Cache-Buster im gelieferten HTML gegen die echten Dateizeiten prüfen.
 *
 * Muss ?v=<filemtime> sein – eine feste Release-Nummer würde alte Assets
 * ausliefern, eine veraltete Zahl ebenfalls.
 *
 * @return array{checked:int, mismatches:list<string>, meta:?string}
 */
function smoke_asset_versions(string $html, string $root): array
{
    $checked = 0;
    $mismatches = [];

    if (preg_match_all('~(?:src|href)="([^"?#]+)\?v=([^"&]+)"~', $html, $m)) {
        foreach ($m[1] as $i => $src) {
            $path = (string)(parse_url($src, PHP_URL_PATH) ?: '');
            if ($path === '') {
                continue;
            }
            $file = null;
            foreach (['/assets/', '/games/'] as $needle) {
                $pos = strpos($path, $needle);
                if ($pos !== false) {
                    $file = $root . substr($path, $pos);
                    break;
                }
            }
            if ($file === null || !is_file($file)) {
                continue;
            }
            $checked++;
            $expected = (string)filemtime($file);
            if ($m[2][$i] !== $expected) {
                $mismatches[] = basename($file) . ': v=' . $m[2][$i] . ' statt ' . $expected;
            }
        }
    }

    $meta = preg_match('~<meta name="asset-version" content="([^"]+)">~', $html, $mm) === 1 ? $mm[1] : null;

    return ['checked' => $checked, 'mismatches' => $mismatches, 'meta' => $meta];
}

/**
 * Kamera am ausgelieferten games/stack/game.js messen.
 *
 * Der Test rechnet NICHT selbst nach: Er legt eine Messseite an, die die echte
 * Spielseite im iframe lädt, und liest die Blockbreite aus dem gerenderten
 * Canvas. Damit hängt die Prüfung am ausgelieferten Skript.
 *
 * @return array{scale:float,widestVirt:float,airVirt:float,minYvirt:float}|array{error:string}|null
 *         null = kein Browser gefunden
 */
function smoke_stack_camera(string $baseUrl, string $root): ?array
{
    $chrome = smoke_chrome();
    if ($chrome === null) return null;

    $html = <<<'HTML'
<?php
// Temporäre Messseite des Smoke-Tests (wird nach dem Lauf gelöscht).
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html><html lang="de"><body>
<iframe id="f" src="/games/stack/" style="width:380px;height:680px;border:0"></iframe>
<pre id="out"></pre>
<script>
(function () {
  var out = document.getElementById('out');
  var f = document.getElementById('f');
  var done = false, tries = 0;

  function finish(obj) { out.textContent = JSON.stringify(obj); done = true; }

  function measure() {
    var w = f.contentWindow, d = w.document;
    var c = d.getElementById('stack-canvas');
    if (!c || !c.width || !c.height) return false;

    var ctx = c.getContext('2d');
    var img = ctx.getImageData(0, 0, c.width, c.height).data;
    var W = c.width, H = c.height;
    var runs = [], cur = null;

    for (var y = 0; y < H; y++) {
      var first = -1, last = -1;
      for (var x = 0; x < W; x++) {
        var i = (y * W + x) * 4, r = img[i], g = img[i + 1], b = img[i + 2];
        if ((b - r) > 45 && Math.abs(r - g) < 18 && r > 25) { if (first < 0) first = x; last = x; }
      }
      if (first >= 0) {
        if (!cur || y - cur.bottom > 4) { cur = { top: y, bottom: y, span: 0 }; runs.push(cur); }
        cur.bottom = y;
        if (last - first + 1 > cur.span) cur.span = last - first + 1;
      }
    }
    if (!runs.length) return false;

    // Unterster zusammenhängender Bereich = Grundblock (oben schwebt der Block).
    var base = runs[runs.length - 1];
    var dpr = Math.min(2, w.devicePixelRatio || 1);
    var scale = Math.min((W / dpr) / 360, (H / dpr) / 640);
    var widest = base.span / (dpr * scale);

    finish({
      canvas: { w: W, h: H }, dpr: dpr, scale: +scale.toFixed(4),
      widestVirt: +widest.toFixed(1),
      airVirt: +((360 - widest) / 2).toFixed(1),
      baseTopVirt: +(base.top / (dpr * scale)).toFixed(1)
    });
    return true;
  }

  function tick() {
    if (done) return;
    try { if (measure()) return; } catch (e) { finish({ error: String(e) }); return; }
    if (++tries > 60) { finish({ error: 'kein Canvas gezeichnet' }); return; }
    setTimeout(tick, 100);
  }

  f.addEventListener('load', function () { setTimeout(tick, 200); });
})();
</script></body></html>
HTML;

    $run = smoke_cdp_harness_json(
        $baseUrl,
        $root,
        '_smoke-stack-camera.php',
        $html,
        $chrome,
        55,
        'Kamera-Messung im Browser',
        '420,760'
    );
    if (isset($run['error'])) {
        return ['error' => $run['error']];
    }
    return $run['data'];
}

/**
 * Browser: Eingeloggte Nutzer dürfen keinen localStorage-Bestwert sehen.
 *
 * Prüft 2048 und Block Blast nacheinander in je einem eigenen Chrome-Lauf:
 * Die Testseite meldet den Nutzer serverseitig an, setzt bewusst falsche
 * localStorage-Bestwerte und lädt das Spiel in einem iframe. Gelesen wird
 * der tatsächlich gerenderte HUD-Wert, sobald der iframe fertig geladen ist.
 *
 * Jeder Lauf hat ein Zeitlimit und wird bei einem Fehler ohne gültiges
 * Ergebnis höchstens einmal wiederholt. So bleibt die Gesamtlaufzeit begrenzt.
 *
 * @return array{actual:array<string,string>,local:array<string,?string>,errors:array<string,string>}|null
 *         null = kein Browser gefunden
 */
function smoke_best_localstorage(string $baseUrl, string $root, int $userId, int $expected2048, int $expectedBlast): ?array
{
    $chrome = smoke_chrome();
    if ($chrome === null) return null;

    $games = [
        'g2048' => [
            'path' => '/games/2048/',
            'hud' => 'hud-best',
            'bestKey' => 'nxs_2048_best',
            'expected' => $expected2048,
            'label' => 'Bestwerte 2048 im Browser',
            'ready' => '(doc.querySelector(".modal-box") !== null) || (doc.getElementById("btn-finish") !== null && !doc.getElementById("btn-finish").disabled)',
        ],
        'blockblast' => [
            'path' => '/games/block-blast/',
            'hud' => 'blast-best',
            'bestKey' => 'nxs_blockblast_best',
            'expected' => $expectedBlast,
            'label' => 'Bestwerte Block Blast im Browser',
            'ready' => '(doc.querySelector(".modal-box") !== null) || (doc.querySelector("#blast-tray .blast-slot .blast-mini") !== null)',
        ],
    ];
    $attempts = 2;
    $timeoutSeconds = 25;
    $result = ['actual' => [], 'local' => [], 'errors' => []];

    foreach ($games as $gameKey => $game) {
        $run = null;
        $lastTimeout = false;
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $run = smoke_best_localstorage_once($baseUrl, $root, $userId, $gameKey, $game, $chrome, $timeoutSeconds);
            if (!isset($run['error'])) break;
            $lastTimeout = !empty($run['timeout']);
            if ($attempt < $attempts) usleep(300000);
        }
        if ($run === null || isset($run['error'])) {
            $error = (string)($run['error'] ?? 'kein Versuch ausgeführt');
            if ($lastTimeout && $attempts > 1) {
                $error = "Chrome-Zeitlimit: „{$game['label']}“ hat im {$attempts}. Versuch nach {$timeoutSeconds} s nicht geantwortet; Chrome wurde beendet.";
            }
            $result['errors'][$gameKey] = $error;
            continue;
        }
        $result['actual'][$gameKey] = (string)($run['actual'] ?? '');
        $result['local'][$gameKey] = $run['local'] ?? null;
        if ($result['actual'][$gameKey] !== (string)$game['expected']
            || $result['local'][$gameKey] !== '999999') {
            $result['errors'][$gameKey] = 'Erwartet ' . $game['expected'] . ', gelesen ' . json_encode([
                'actual' => $result['actual'][$gameKey],
                'local' => $result['local'][$gameKey],
            ]);
        }
    }
    return $result;
}

/**
 * Ein einzelner Chrome-Lauf für ein Spiel: Testseite schreiben, per CDP
 * öffnen, bis zum Ergebnis oder zum Zeitlimit warten und Chrome beenden.
 *
 * Bewusst ohne --virtual-time-budget: Chrome hält die virtuelle Zeit an,
 * solange Netzwerk-Anfragen offen sind; eine hängende Anfrage (etwa der
 * Statusabruf der angemeldeten Seite) würde den Lauf sonst nie beenden.
 *
 * @param array{path:string,hud:string,bestKey:string,expected:int,label:string,ready:string} $game
 * @return array{actual?:string,local?:?string,error?:string,timeout?:bool}
 */
function smoke_best_localstorage_once(string $baseUrl, string $root, int $userId, string $gameKey, array $game, string $chrome, int $timeoutSeconds): array
{
    $harnessFile = '_smoke-best-' . $gameKey . '.php';
    $template = <<<'HTML'
<?php
require_once __DIR__ . '/includes/init.php';
login_user(__USER_ID__);
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html><html lang="de"><body>
<script>
localStorage.setItem('__BEST_KEY__', '999999');
</script>
<iframe id="game" src="__GAME_PATH__" style="width:480px;height:700px;border:0"></iframe>
<pre id="out"></pre>
<script>
(function () {
  var out = document.getElementById('out');
  var frame = document.getElementById('game');
  var bestKey = '__BEST_KEY__';
  var hudId = '__HUD_ID__';
  var done = false, ticks = 0, loadedAt = 0;

  function digits(value) { return String(value || '').replace(/[^\d]/g, ''); }
  function finish(obj) { out.textContent = JSON.stringify(obj); done = true; }

  function isReady(doc) {
    if (doc.querySelector('.modal-box')) return true;
    return (__READY__);
  }

  function read() {
    var doc = frame.contentDocument;
    if (!doc || doc.readyState !== 'complete') return false;
    var hud = doc.getElementById(hudId);
    if (!hud) return false;
    if (!isReady(doc)) return false;
    // Kurz warten, damit auch späte Initialisierung den HUD-Wert gesetzt hat.
    if (!loadedAt) loadedAt = Date.now();
    if (Date.now() - loadedAt < 300) return false;
    finish({ actual: digits(hud.textContent), local: localStorage.getItem(bestKey) });
    return true;
  }

  function tick() {
    if (done) return;
    if (++ticks > 180) { finish({ error: 'Timeout beim Lesen des HUD-Werts' }); return; }
    try { if (read()) return; } catch (e) { /* Frame lädt noch */ }
    setTimeout(tick, 100);
  }

  setTimeout(tick, 100);
})();
</script></body></html>
HTML;

    $html = str_replace(
        ['__USER_ID__', '__BEST_KEY__', '__GAME_PATH__', '__HUD_ID__', '__READY__'],
        [(string)$userId, $game['bestKey'], $game['path'], $game['hud'], $game['ready']],
        $template
    );
    $run = smoke_cdp_harness_json(
        $baseUrl,
        $root,
        $harnessFile,
        $html,
        $chrome,
        $timeoutSeconds,
        $game['label'],
        '390,844'
    );
    if (isset($run['error'])) {
        return $run;
    }
    $data = $run['data'];
    if (isset($data['error'])) {
        return ['error' => $game['label'] . ': ' . (string)$data['error']];
    }
    return [
        'actual' => (string)($data['actual'] ?? ''),
        'local' => isset($data['local']) ? (string)$data['local'] : null,
    ];
}

/**
 * Browser: Mobiler Block-Blast-Drag.
 *
 * Setzt einen bekannten Gast-Spielstand mit einem 2×2-Stein, lädt das Spiel
 * in einem 390×844-iframe und zieht den Stein an seiner unteren rechten
 * Ankerzelle auf Brettzelle 9. Geprüft werden die berührte Ankerzelle, der
 * Geist, der schwebende Block und der tatsächlich abgelegte Stein.
 *
 * @return array{ok?:bool,expected?:array,actual?:array,error?:string}|null
 *         null = kein Browser gefunden
 */
function smoke_blockblast_drag(string $baseUrl, string $root): ?array
{
    $chrome = smoke_chrome();
    if ($chrome === null) return null;

    $state = json_encode([
        'v' => 1,
        'started' => true,
        'finished' => false,
        'score' => 0,
        'lines' => 0,
        'streak' => 0,
        'maxClear' => 0,
        'piecesPlaced' => 0,
        'duration' => 0,
        'board' => array_fill(0, 64, null),
        'pieces' => [
            ['s' => 8, 'c' => 2, 'u' => false], // 2×2-Quadrat
            ['s' => 0, 'c' => 0, 'u' => true],
            ['s' => 0, 'c' => 0, 'u' => true],
        ],
    ], JSON_UNESCAPED_UNICODE);
    $template = <<<'HTML'
<?php
// Temporäre Browserseite des Smoke-Tests (wird nach dem Lauf gelöscht).
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html><html lang="de"><body>
<pre id="out"></pre>
<script>
(function () {
  var out = document.getElementById('out');
  var state = __STATE__;
  var done = false, running = false, ticks = 0, scrolled = false, resumed = false;
  var f;

  function finish(obj) { out.textContent = JSON.stringify(obj); done = true; }
  function fail(msg) { finish({ error: msg }); }
  function delay(ms) { return new Promise(function (resolve) { setTimeout(resolve, ms); }); }

  try {
    localStorage.setItem('nexus_cookie_notice_v2', 'necessary');
    localStorage.setItem('nxs_save_blockblast', JSON.stringify(state));
  } catch (e) {
    fail('localStorage nicht verfügbar: ' + e);
    return;
  }

  f = document.createElement('iframe');
  f.id = 'f';
  f.src = '/games/block-blast/';
  f.style.width = '390px';
  f.style.height = '844px';
  f.style.border = '0';
  document.body.appendChild(f);

  async function startDrag(w, d) {
    try {
      var board = d.getElementById('blast-board');
      var hint = d.getElementById('blast-hint');
      var slot = d.querySelector('#blast-tray .blast-slot[data-slot="0"]');
      var minis = slot.querySelectorAll('.blast-mini');
      var mini = minis[3];
      var mr = mini.getBoundingClientRect();
      var sx = mr.left + mr.width / 2;
      var sy = mr.top + mr.height / 2;
      var startAt = d.elementFromPoint(sx, sy);
      var startOk = !!startAt && startAt.classList.contains('is-block') && slot.contains(startAt);
      var before = {
        boardDocTop: board.getBoundingClientRect().top + w.scrollY,
        hintHeight: hint.getBoundingClientRect().height,
        scrollY: w.scrollY
      };

      var pointer = function (type, x, y, buttons) {
        return new w.PointerEvent(type, {
          bubbles: true,
          cancelable: true,
          pointerId: 41,
          pointerType: 'touch',
          isPrimary: true,
          clientX: x,
          clientY: y,
          buttons: buttons
        });
      };

      (startAt || slot).dispatchEvent(pointer('pointerdown', sx, sy, 1));
      await delay(60);

      var afterDown = {
        boardDocTop: board.getBoundingClientRect().top + w.scrollY,
        hintHeight: hint.getBoundingClientRect().height,
        scrollY: w.scrollY
      };
      var target = d.querySelector('#blast-board .blast-cell[data-idx="9"]');
      var tr = target.getBoundingClientRect();
      var targetCenter = { x: tr.left + tr.width / 2, y: tr.top + tr.height / 2 };
      var fx = targetCenter.x;
      var fy = targetCenter.y + 80;

      d.dispatchEvent(pointer('pointermove', fx, fy, 1));
      await delay(60);

      var floating = d.querySelector('.blast-drag');
      var anchorEls = floating ? floating.querySelectorAll('.blast-mini.is-block') : [];
      var anchorMini = anchorEls.length ? anchorEls[anchorEls.length - 1] : null;
      if (!floating || !anchorMini) {
        d.dispatchEvent(pointer('pointercancel', fx, fy, 0));
        fail('Kein schwebender Anker gefunden');
        return;
      }

      // Den Zeiger um die sichtbare Abweichung korrigieren, statt die
      // interne 24/27/12-Geometrie nachzurechnen.
      var ar1 = anchorMini.getBoundingClientRect();
      var ax1 = ar1.left + ar1.width / 2;
      var ay1 = ar1.top + ar1.height / 2;
      var fx2 = fx + (targetCenter.x - ax1);
      var fy2 = fy + (targetCenter.y - ay1);
      d.dispatchEvent(pointer('pointermove', fx2, fy2, 1));
      await delay(60);

      var floating2 = d.querySelector('.blast-drag');
      var anchorEls2 = floating2 ? floating2.querySelectorAll('.blast-mini.is-block') : [];
      var anchorMini2 = anchorEls2.length ? anchorEls2[anchorEls2.length - 1] : null;
      if (!floating2 || !anchorMini2) {
        d.dispatchEvent(pointer('pointercancel', fx2, fy2, 0));
        fail('Schwebender Anker verschwand beim Zielen');
        return;
      }

      var fr = floating2.getBoundingClientRect();
      var ar2 = anchorMini2.getBoundingClientRect();
      var ax = ar2.left + ar2.width / 2;
      var ay = ar2.top + ar2.height / 2;
      var atAnchor = d.elementFromPoint(ax, ay);
      var ghost = [];
      var bad = 0;
      var ghostEls = d.querySelectorAll('#blast-board .is-ghost, #blast-board .is-ghost-bad');
      for (var i = 0; i < ghostEls.length; i++) {
        ghost.push(parseInt(ghostEls[i].dataset.idx, 10));
        if (ghostEls[i].classList.contains('is-ghost-bad')) bad++;
      }
      ghost.sort(function (a, b) { return a - b; });

      var expectedGhost = [0, 1, 8, 9];
      var ghostOk = bad === 0 && ghost.length === expectedGhost.length;
      for (var g = 0; ghostOk && g < expectedGhost.length; g++) {
        if (ghost[g] !== expectedGhost[g]) ghostOk = false;
      }
      var anchorOk = !!atAnchor && atAnchor.dataset
        && parseInt(atAnchor.dataset.idx, 10) === 9;
      var aligned = Math.abs(ax - targetCenter.x) <= 1.5
        && Math.abs(ay - targetCenter.y) <= 1.5;
      var fingerOffset = +(fy2 - ay).toFixed(2);
      var fingerAbove = fingerOffset >= 10;
      var fingerVisible = fx2 >= 0 && fx2 <= w.innerWidth && fy2 >= 0 && fy2 <= w.innerHeight;
      var boardStable = Math.abs(afterDown.boardDocTop - before.boardDocTop) <= 1;

      var result = {
        startAt: startAt ? startAt.className : null,
        startOk: startOk,
        targetCenter: [targetCenter.x, targetCenter.y],
        floating: fr ? { left: fr.left, top: fr.top, width: fr.width, height: fr.height } : null,
        floatingMini: ar2 ? { left: ar2.left, top: ar2.top, width: ar2.width, height: ar2.height } : null,
        anchorCenter: [ax, ay],
        finger: [fx2, fy2],
        fingerOffset: fingerOffset,
        fingerAbove: fingerAbove,
        fingerVisible: fingerVisible,
        atAnchor: atAnchor ? atAnchor.className : null,
        ghost: ghost,
        ghostOk: ghostOk,
        anchorOk: anchorOk,
        aligned: aligned,
        boardStable: boardStable,
        boardShift: +(afterDown.boardDocTop - before.boardDocTop).toFixed(2),
        hintBefore: before.hintHeight,
        hintAfter: afterDown.hintHeight,
        scrollBefore: before.scrollY,
        scrollAfter: afterDown.scrollY
      };

      d.dispatchEvent(pointer('pointerup', fx2, fy2, 0));
      await delay(500);

      var placed = [];
      var filled = d.querySelectorAll('#blast-board .blast-cell');
      for (var p = 0; p < filled.length; p++) {
        if (/(^|\s)c\d+/.test(filled[p].className)) placed.push(p);
      }
      placed.sort(function (a, b) { return a - b; });
      var expectedPlaced = [0, 1, 8, 9];
      var placedOk = placed.length === expectedPlaced.length;
      for (var q = 0; placedOk && q < expectedPlaced.length; q++) {
        if (placed[q] !== expectedPlaced[q]) placedOk = false;
      }
      result.placed = placed;
      result.placedOk = placedOk;
      result.floatingAfter = !!d.querySelector('.blast-drag');
      result.ghostAfter = d.querySelectorAll('#blast-board .is-ghost, #blast-board .is-ghost-bad').length;
      result.ok = startOk && anchorOk && ghostOk && aligned && fingerAbove && fingerVisible
        && placedOk && !result.floatingAfter && result.ghostAfter === 0 && boardStable;
      finish(result);
    } catch (e) {
      fail('Drag-Ausnahme: ' + (e && e.message ? e.message : e));
    }
  }

  function tick() {
    if (done || running) return;
    if (++ticks > 240) { fail('Timeout beim mobilen Block-Blast-Drag'); return; }
    try {
      var w = f.contentWindow;
      var d = w && w.document;
      if (!d) { setTimeout(tick, 100); return; }

      if (!resumed) {
        var modal = d.querySelector('.modal-box');
        if (modal) {
          var buttons = modal.querySelectorAll('button');
          for (var i = 0; i < buttons.length; i++) {
            if (buttons[i].textContent.indexOf('Fortsetzen') >= 0) {
              buttons[i].click();
              resumed = true;
              setTimeout(tick, 100);
              return;
            }
          }
          setTimeout(tick, 100);
          return;
        }
      }

      var slot = d.querySelector('#blast-tray .blast-slot[data-slot="0"]');
      if (!slot) { setTimeout(tick, 100); return; }

      var mini = slot.querySelectorAll('.blast-mini')[3];
      var target = d.querySelector('#blast-board .blast-cell[data-idx="9"]');
      if (!mini || !target) { setTimeout(tick, 100); return; }

      var usedSlots = d.querySelectorAll('#blast-tray .blast-slot.is-used').length;
      var coloredBefore = 0;
      var boardCells = d.querySelectorAll('#blast-board .blast-cell');
      for (var b = 0; b < boardCells.length; b++) {
        if (/(^|\s)c\d+/.test(boardCells[b].className)) coloredBefore++;
      }
      if (usedSlots !== 2 || coloredBefore !== 0) {
        fail('Test-Spielstand nicht geladen: used=' + usedSlots + ', board=' + coloredBefore);
        return;
      }
      if (!mini.classList.contains('is-block')) {
        fail('Teststein wurde nicht geladen');
        return;
      }

      if (!scrolled) {
        var targetDocTop = target.getBoundingClientRect().top + w.scrollY;
        var miniDocBottom = mini.getBoundingClientRect().bottom + w.scrollY;
        var maxScroll = Math.max(0, d.documentElement.scrollHeight - w.innerHeight);
        var scroll = Math.max(0, Math.min(maxScroll, targetDocTop - 120));
        if (miniDocBottom - scroll > w.innerHeight - 16) {
          scroll = Math.max(0, Math.min(maxScroll, miniDocBottom - w.innerHeight + 16));
        }
        d.documentElement.style.scrollBehavior = 'auto';
        w.scrollTo(0, scroll);
        scrolled = true;
        setTimeout(tick, 150);
        return;
      }

      var mr = mini.getBoundingClientRect();
      var tr = target.getBoundingClientRect();
      if (mr.top < 0 || mr.bottom > w.innerHeight || tr.top < 0 || tr.bottom > w.innerHeight) {
        if (ticks > 200) { fail('Anker oder Zielzelle nicht sichtbar'); return; }
        setTimeout(tick, 100);
        return;
      }
      var sx = mr.left + mr.width / 2;
      var sy = mr.top + mr.height / 2;
      var at = d.elementFromPoint(sx, sy);
      if (!at || !slot.contains(at) || !at.classList.contains('is-block')) {
        if (ticks > 200) { fail('Anker-Mini ist nicht sichtbar/trefbar'); return; }
        setTimeout(tick, 100);
        return;
      }

      running = true;
      startDrag(w, d);
    } catch (e) {
      fail('Harness-Ausnahme: ' + (e && e.message ? e.message : e));
    }
  }

  setTimeout(tick, 100);
})();
</script></body></html>
HTML;

    $html = str_replace('__STATE__', $state, $template);
    $run = smoke_cdp_harness_json(
        $baseUrl,
        $root,
        '_smoke-blockblast-drag.php',
        $html,
        $chrome,
        70,
        'Block Blast: mobiler Drag',
        '500,900'
    );
    if (isset($run['error'])) {
        return ['error' => $run['error']];
    }
    $data = $run['data'];
    if (isset($data['error'])) return ['error' => (string)$data['error']];
    return [
        'actual' => $data,
        'expected' => [
            'anchor' => [1, 1],
            'target' => 9,
            'ghost' => [0, 1, 8, 9],
            'placed' => [0, 1, 8, 9],
        ],
    ];
}

/** Liefert einen freien lokalen TCP-Port für Chrome CDP. */
function smoke_cdp_free_port(): int
{
    $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (is_resource($server)) {
        $name = (string)stream_socket_get_name($server, false);
        fclose($server);
        $pos = strrpos($name, ':');
        if ($pos !== false) return (int)substr($name, $pos + 1);
    }
    return random_int(9300, 9900);
}

/**
 * Browser: Echter mobiler Touch-Drag über das Chrome DevTools Protocol.
 *
 * Anders als smoke_blockblast_drag() werden hier echte Touch-Ereignisse
 * (Input.dispatchTouchEvent) gesendet. Dadurch laufen Pointer-Capture und
 * touch-action durch den nativen Browser-Input-Pfad. Geprüft werden
 * Capture, Scroll-Stabilität sowie Anker, Geist und Abwurf. Der 390×640-
 * Viewport prüft zusätzlich, dass Brett und feste Blockleiste gleichzeitig
 * sichtbar sind.
 *
 * @return array{ok?:bool,expected?:array,actual?:array,error?:string}|null
 *         null = kein Browser gefunden
 */
function smoke_blockblast_touch(string $baseUrl): ?array
{
    $chrome = smoke_chrome();
    if ($chrome === null) return null;

    $state = [
        'v' => 1,
        'started' => true,
        'finished' => false,
        'score' => 0,
        'lines' => 0,
        'streak' => 0,
        'maxClear' => 0,
        'piecesPlaced' => 0,
        'duration' => 0,
        'board' => array_fill(0, 64, null),
        'pieces' => [
            ['s' => 8, 'c' => 2, 'u' => false], // 2×2-Quadrat
            ['s' => 0, 'c' => 0, 'u' => true],
            ['s' => 0, 'c' => 0, 'u' => true],
        ],
    ];
    $stateJson = json_encode($state, JSON_UNESCAPED_UNICODE);
    $bootstrap = "(function(){try{localStorage.setItem('nexus_cookie_notice_v2','necessary');"
        . "localStorage.setItem('nxs_save_blockblast',JSON.stringify(" . $stateJson . "));}catch(e){}})();";

    $port = smoke_cdp_free_port();
    $profile = sys_get_temp_dir() . '/nx_smoke_cdp_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_smoke_cdp_' . bin2hex(random_bytes(4)) . '.log';
    @mkdir($profile, 0700, true);
    $proc = null;
    $cdp = null;

    try {
        $proc = smoke_cdp_start($chrome, $port, $profile, $log);
        $cdp = new ChromeCdp(smoke_cdp_page_target($port, $log));
        $cdp->call('Page.enable');
        $cdp->call('Runtime.enable');
        $cdp->call('Emulation.setDeviceMetricsOverride', [
            'width' => 390,
            'height' => 640,
            'deviceScaleFactor' => 1,
            'mobile' => true,
        ]);
        $cdp->call('Emulation.setTouchEmulationEnabled', [
            'enabled' => true,
            'maxTouchPoints' => 5,
        ]);
        $cdp->call('Page.addScriptToEvaluateOnNewDocument', ['source' => $bootstrap]);
        $cdp->navigate($baseUrl . '/games/block-blast/', '/games/block-blast/');

        $ready = null;
        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline) {
            try {
                $probe = $cdp->evaluate(<<<'JS'
(() => {
  const resume = [...document.querySelectorAll('.modal-box button')]
    .find((b) => b.textContent.includes('Fortsetzen'));
  if (resume) { resume.click(); return { clicked: true }; }
  const slot = document.querySelector('#blast-tray .blast-slot[data-slot="0"]');
  const used = document.querySelectorAll('#blast-tray .blast-slot.is-used').length;
  const board = [...document.querySelectorAll('#blast-board .blast-cell')]
    .filter((el) => /(^|\s)c\d+/.test(el.className)).length;
  return { clicked: false, slot: !!slot, used, board };
})()
JS
                );
            } catch (Throwable $e) {
                usleep(100000);
                continue;
            }
            if (is_array($probe)) {
                if (!empty($probe['clicked'])) {
                    usleep(200000);
                    continue;
                }
                if (!empty($probe['slot']) && (int)($probe['used'] ?? 0) === 2
                    && (int)($probe['board'] ?? -1) === 0) {
                    $ready = $probe;
                    break;
                }
            }
            usleep(100000);
        }
        if ($ready === null) {
            return ['error' => 'Test-Spielstand wurde nicht geladen.'];
        }

        // Direkt nach dem Fortsetzen, also vor jedem Test-Scrollen: Das Brett
        // muss über der festen Blockleiste bereits vollständig sichtbar sein.
        $entryInfo = $cdp->evaluate(<<<'JS'
(() => {
  const w = window, d = document;
  const board = d.getElementById('blast-board');
  const side = d.querySelector('.blast-side');
  if (!board || !side) return null;
  const br = board.getBoundingClientRect();
  const sr = side.getBoundingClientRect();
  const nav = d.querySelector('.navbar');
  const navH = nav ? nav.getBoundingClientRect().height : 0;
  const trayFixed = getComputedStyle(side).position === 'fixed';
  return {
    scrollY: w.scrollY,
    trayFixed: trayFixed,
    boardTop: br.top,
    boardBottom: br.bottom,
    sideTop: sr.top,
    sideBottom: sr.bottom,
    bothVisible: trayFixed && br.top >= navH - 1 && br.bottom <= sr.top + 1 && sr.bottom <= w.innerHeight + 1
  };
})()
JS
        );

        $scrollInfo = $cdp->evaluate(<<<'JS'
(() => {
  const w = window, d = document;
  d.documentElement.style.scrollBehavior = 'auto';
  const board = d.getElementById('blast-board');
  const boardTop = board.getBoundingClientRect().top + w.scrollY;
  const maxScroll = Math.max(0, d.documentElement.scrollHeight - w.innerHeight);
  const scroll = Math.max(0, Math.min(maxScroll, boardTop - 80));
  w.scrollTo(0, scroll);
  return { scroll, maxScroll };
})()
JS
        );
        usleep(200000);

        $layout = $cdp->evaluate(<<<'JS'
(() => {
  const w = window, d = document;
  const slot = d.querySelector('#blast-tray .blast-slot[data-slot="0"]');
  const mini = slot.querySelectorAll('.blast-mini')[3];
  const target = d.querySelector('#blast-board .blast-cell[data-idx="9"]');
  const board = d.getElementById('blast-board');
  const side = d.querySelector('.blast-side');
  const mr = mini.getBoundingClientRect();
  const tr = target.getBoundingClientRect();
  const br = board.getBoundingClientRect();
  const sr = side.getBoundingClientRect();
  const nav = d.querySelector('.navbar');
  const navH = nav ? nav.getBoundingClientRect().height : 0;
  const trayFixed = getComputedStyle(side).position === 'fixed';
  const boardVisible = br.top >= navH - 1 && br.bottom <= w.innerHeight;
  const trayVisible = sr.top >= 0 && sr.bottom <= w.innerHeight + 1;
  const bothVisible = trayFixed && boardVisible && trayVisible && br.bottom <= sr.top + 1;
  const sx = mr.left + mr.width / 2, sy = mr.top + mr.height / 2;
  const startEl = document.elementFromPoint(sx, sy);
  return {
    scrollY: w.scrollY,
    inner: [w.innerWidth, w.innerHeight],
    trayFixed: trayFixed,
    bothVisible: bothVisible,
    board: { top: br.top, bottom: br.bottom, height: br.height },
    side: { top: sr.top, bottom: sr.bottom, height: sr.height },
    mini: { x: sx, y: sy, top: mr.top, bottom: mr.bottom, width: mr.width, height: mr.height },
    target: { x: tr.left + tr.width / 2, y: tr.top + tr.height / 2, top: tr.top, bottom: tr.bottom, width: tr.width, height: tr.height },
    startAt: startEl ? {
      cls: startEl.className,
      tag: startEl.tagName,
      isBlock: startEl.classList.contains('is-block'),
      inSlot0: slot.contains(startEl),
      slot: startEl.closest('.blast-slot') ? startEl.closest('.blast-slot').dataset.slot : null
    } : null,
    miniVisible: mr.top >= 0 && mr.bottom <= w.innerHeight,
    targetVisible: tr.top >= 0 && tr.bottom <= w.innerHeight,
    slotTouchAction: getComputedStyle(slot).touchAction,
    miniTouchAction: getComputedStyle(mini).touchAction
  };
})()
JS
        );
        if (!is_array($scrollInfo)
            || (int)($scrollInfo['maxScroll'] ?? 0) <= 0
            || (int)($scrollInfo['scroll'] ?? 0) <= 0) {
            return ['error' => 'Seite bietet keinen Scrollraum für den touch-action-Nachweis: ' . json_encode($scrollInfo)];
        }
        if (!is_array($layout)
            || empty($layout['miniVisible'])
            || empty($layout['targetVisible'])
            || empty($layout['mini'])
            || empty($layout['target'])) {
            return ['error' => 'Tray oder Zielzelle ist im mobilen Viewport nicht sichtbar: ' . json_encode($layout)];
        }
        if (empty($layout['bothVisible'])) {
            return ['error' => 'Brett und Blockleiste sind auf dem kurzen Handy nicht gleichzeitig sichtbar: ' . json_encode($layout)];
        }

        $cdp->evaluate(<<<'JS'
(() => {
  window.__touchProbe = { down: null, moves: [], up: null, cancel: null };
  document.addEventListener('pointerdown', (e) => {
    if (e.pointerType !== 'touch') return;
    window.__touchProbe.down = {
      id: e.pointerId, target: e.target.className, tag: e.target.tagName,
      isBlock: e.target.classList.contains('is-block'),
      slot: e.target.closest('.blast-slot') ? e.target.closest('.blast-slot').dataset.slot : null
    };
  }, true);
  document.addEventListener('pointermove', (e) => {
    if (e.pointerType !== 'touch') return;
    window.__touchProbe.moves.push({ id: e.pointerId, target: e.target.className, tag: e.target.tagName });
  }, true);
  document.addEventListener('pointerup', (e) => {
    if (e.pointerType !== 'touch') return;
    window.__touchProbe.up = { id: e.pointerId, target: e.target.className, tag: e.target.tagName };
  }, true);
  document.addEventListener('pointercancel', (e) => {
    if (e.pointerType !== 'touch') return;
    window.__touchProbe.cancel = { id: e.pointerId, target: e.target.className };
  }, true);
  return true;
})()
JS
        );

        $startX = (float)$layout['mini']['x'];
        $startY = (float)$layout['mini']['y'];
        $cdp->touch('touchStart', [['x' => $startX, 'y' => $startY, 'id' => 1]]);
        usleep(150000);

        $afterStart = $cdp->evaluate(<<<'JS'
(() => {
  const p = window.__touchProbe;
  const slot = document.querySelector('#blast-tray .blast-slot[data-slot="0"]');
  return {
    down: p.down,
    capture: !!(p.down && slot.hasPointerCapture(p.down.id)),
    scrollY: window.scrollY,
    hint: document.querySelector('#blast-hint').getBoundingClientRect().height,
    selected: slot.className
  };
})()
JS
        );

        $targetX = (float)$layout['target']['x'];
        $targetY = (float)$layout['target']['y'];
        $initialX = $targetX;
        $initialY = $targetY + 80;
        $cdp->touch('touchMove', [['x' => $initialX, 'y' => $initialY, 'id' => 1]]);
        usleep(150000);

        $float1 = $cdp->evaluate(<<<'JS'
(() => {
  const f = document.querySelector('.blast-drag');
  if (!f) return null;
  const minis = [...f.querySelectorAll('.blast-mini.is-block')];
  const a = minis[minis.length - 1];
  if (!a) return null;
  const r = a.getBoundingClientRect();
  return { x: r.left + r.width / 2, y: r.top + r.height / 2 };
})()
JS
        );
        if (!is_array($float1)) {
            return ['error' => 'Kein schwebender Block nach echtem Touch-Move.'];
        }

        $fx2 = $initialX + ($targetX - (float)$float1['x']);
        $fy2 = $initialY + ($targetY - (float)$float1['y']);
        $cdp->touch('touchMove', [['x' => $fx2, 'y' => $fy2, 'id' => 1]]);
        usleep(150000);

        $final = $cdp->evaluate(<<<'JS'
(() => {
  const w = window, d = document;
  const slot = d.querySelector('#blast-tray .blast-slot[data-slot="0"]');
  const f = d.querySelector('.blast-drag');
  if (!f) return { error: 'kein schwebender Block' };
  const minis = [...f.querySelectorAll('.blast-mini.is-block')];
  const a = minis[minis.length - 1];
  if (!a) return { error: 'kein Anker-Mini' };
  const ar = a.getBoundingClientRect();
  const ax = ar.left + ar.width / 2, ay = ar.top + ar.height / 2;
  const target = d.querySelector('#blast-board .blast-cell[data-idx="9"]');
  const tr = target.getBoundingClientRect();
  const tc = { x: tr.left + tr.width / 2, y: tr.top + tr.height / 2 };
  const at = d.elementFromPoint(ax, ay);
  const ghost = [...d.querySelectorAll('#blast-board .is-ghost, #blast-board .is-ghost-bad')]
    .map((el) => ({ idx: parseInt(el.dataset.idx, 10), bad: el.classList.contains('is-ghost-bad') }));
  const p = window.__touchProbe;
  return {
    floating: { left: f.getBoundingClientRect().left, top: f.getBoundingClientRect().top, width: f.getBoundingClientRect().width, height: f.getBoundingClientRect().height },
    floatingMini: { left: ar.left, top: ar.top, width: ar.width, height: ar.height },
    anchor: [ax, ay], target: [tc.x, tc.y],
    atAnchor: at ? { cls: at.className, idx: at.dataset ? at.dataset.idx : null } : null,
    ghost,
    scrollY: w.scrollY,
    capture: !!(p.down && slot.hasPointerCapture(p.down.id)),
    moves: p.moves,
    miniTouchAction: getComputedStyle(slot.querySelectorAll('.blast-mini')[3]).touchAction,
    slotTouchAction: getComputedStyle(slot).touchAction
  };
})()
JS
        );
        if (!is_array($final) || isset($final['error'])) {
            return ['error' => 'Echter Touch-Drag lieferte keinen schwebenden Anker: ' . json_encode($final)];
        }

        $cdp->touch('touchEnd', []);
        usleep(600000);

        $after = $cdp->evaluate(<<<'JS'
(() => {
  const d = document;
  const placed = [...d.querySelectorAll('#blast-board .blast-cell')]
    .map((el, idx) => ({ idx, cls: el.className }))
    .filter((x) => /(^|\s)c\d+/.test(x.cls))
    .map((x) => x.idx);
  const p = window.__touchProbe;
  const slot = d.querySelector('#blast-tray .blast-slot[data-slot="0"]');
  return {
    placed,
    floatingAfter: !!d.querySelector('.blast-drag'),
    ghostAfter: d.querySelectorAll('#blast-board .is-ghost, #blast-board .is-ghost-bad').length,
    scrollY: window.scrollY,
    up: p.up,
    cancel: p.cancel,
    captureAfter: !!(p.down && slot.hasPointerCapture(p.down.id))
  };
})()
JS
        );

        $anchor = $final['anchor'] ?? [];
        $target = $final['target'] ?? [];
        $ghost = [];
        $ghostBad = 0;
        foreach (($final['ghost'] ?? []) as $item) {
            $ghost[] = (int)($item['idx'] ?? -1);
            if (!empty($item['bad'])) $ghostBad++;
        }
        sort($ghost);
        $expectedGhost = [0, 1, 8, 9];
        $ghostOk = $ghostBad === 0 && $ghost === $expectedGhost;
        $atAnchor = $final['atAnchor'] ?? [];
        $anchorOk = isset($atAnchor['idx']) && (int)$atAnchor['idx'] === 9;
        $aligned = count($anchor) === 2 && count($target) === 2
            && abs((float)$anchor[0] - (float)$target[0]) <= 1.5
            && abs((float)$anchor[1] - (float)$target[1]) <= 1.5;
        $fingerOffset = count($anchor) === 2 ? $fy2 - (float)$anchor[1] : 0.0;
        $fingerAbove = $fingerOffset >= 10;

        $viewport = is_array($layout['inner'] ?? null) ? $layout['inner'] : [];
        $viewportOk = count($viewport) === 2
            && (int)$viewport[0] === 390
            && (int)$viewport[1] === 640;
        $fingerVisible = count($viewport) === 2
            && $fx2 >= 0 && $fx2 <= (int)$viewport[0]
            && $fy2 >= 0 && $fy2 <= (int)$viewport[1];

        $scrollBefore = (int)($layout['scrollY'] ?? -1);
        $scrollAfterStart = (int)($afterStart['scrollY'] ?? -2);
        $scrollDuring = (int)($final['scrollY'] ?? -3);
        $scrollAfter = (int)($after['scrollY'] ?? -4);
        $maxScroll = (int)($scrollInfo['maxScroll'] ?? 0);
        $requestedScroll = (int)($scrollInfo['scroll'] ?? 0);
        $scrollSetupOk = $maxScroll > 0
            && $requestedScroll > 0
            && $requestedScroll <= $maxScroll
            && $scrollBefore > 0
            && $scrollBefore <= $maxScroll
            && abs($scrollBefore - $requestedScroll) <= 1;
        // Scrollpositionen werden vom Browser auf ganze CSS-Pixel gerundet;
        // ein Pixel Nachlauf nach dem Loslassen ist kein Scrollen des Inhalts.
        $scrollStable = $scrollSetupOk
            && abs($scrollAfterStart - $scrollBefore) <= 1
            && abs($scrollDuring - $scrollBefore) <= 1
            && abs($scrollAfter - $scrollBefore) <= 1;
        $touchAction = ($layout['slotTouchAction'] ?? '') === 'none'
            && ($layout['miniTouchAction'] ?? '') === 'none';
        $entryOk = is_array($entryInfo) && !empty($entryInfo['bothVisible']);

        $startAt = is_array($layout['startAt'] ?? null) ? $layout['startAt'] : [];
        $down = is_array($afterStart['down'] ?? null) ? $afterStart['down'] : [];
        $startOk = ($startAt['isBlock'] ?? false) === true
            && ($startAt['inSlot0'] ?? false) === true
            && (string)($startAt['slot'] ?? '') === '0'
            && ($down['isBlock'] ?? false) === true
            && (string)($down['slot'] ?? '') === '0';
        $captureDown = !empty($afterStart['capture']);
        $up = is_array($after['up'] ?? null) ? $after['up'] : [];
        $pointerId = isset($down['id']) ? (int)$down['id'] : null;
        $moves = is_array($final['moves'] ?? null) ? $final['moves'] : [];
        $captureMoves = $pointerId !== null && $moves !== [];
        foreach ($moves as $move) {
            if ($pointerId === null
                || (int)($move['id'] ?? -1) !== $pointerId
                || !str_contains((string)($move['target'] ?? ''), 'blast-slot')) {
                $captureMoves = false;
                break;
            }
        }
        $captureUp = $pointerId !== null
            && (int)($up['id'] ?? -1) === $pointerId
            && isset($up['target'])
            && str_contains((string)$up['target'], 'blast-slot');

        $placed = array_map('intval', $after['placed'] ?? []);
        sort($placed);
        $placedOk = $placed === $expectedGhost;
        $ok = $startOk && $captureDown && $captureMoves && $captureUp
            && $touchAction && $scrollSetupOk && $scrollStable
            && $viewportOk && $anchorOk && $aligned
            && $ghostOk && $placedOk && $fingerAbove && $fingerVisible
            && $entryOk && !empty($layout['bothVisible']) && !empty($layout['trayFixed'])
            && empty($after['floatingAfter']) && (int)($after['ghostAfter'] ?? 1) === 0;

        return [
            'actual' => [
                'startOk' => $startOk,
                'captureDown' => $captureDown,
                'captureMoves' => $captureMoves,
                'captureUp' => $captureUp,
                'slotTouchAction' => $layout['slotTouchAction'] ?? null,
                'miniTouchAction' => $layout['miniTouchAction'] ?? null,
                'scrollSetupOk' => $scrollSetupOk,
                'maxScroll' => $maxScroll,
                'requestedScroll' => $requestedScroll,
                'scrollBefore' => $scrollBefore,
                'scrollAfterStart' => $scrollAfterStart,
                'scrollDuring' => $scrollDuring,
                'scrollAfter' => $scrollAfter,
                'scrollStable' => $scrollStable,
                'viewport' => $viewport,
                'viewportOk' => $viewportOk,
                'trayFixed' => !empty($layout['trayFixed']),
                'bothVisible' => !empty($layout['bothVisible']),
                'entryOk' => $entryOk,
                'entry' => $entryInfo,
                'boardRect' => $layout['board'] ?? null,
                'sideRect' => $layout['side'] ?? null,
                'pointerId' => $pointerId,
                'anchor' => $anchor,
                'target' => $target,
                'anchorOk' => $anchorOk,
                'aligned' => $aligned,
                'fingerOffset' => $fingerOffset,
                'fingerAbove' => $fingerAbove,
                'fingerVisible' => $fingerVisible,
                'atAnchor' => $atAnchor,
                'ghost' => $ghost,
                'ghostOk' => $ghostOk,
                'placed' => $placed,
                'placedOk' => $placedOk,
                'floatingAfter' => !empty($after['floatingAfter']),
                'ghostAfter' => (int)($after['ghostAfter'] ?? -1),
                'up' => $after['up'] ?? null,
                'cancel' => $after['cancel'] ?? null,
                'captureAfter' => !empty($after['captureAfter']),
                'moves' => $moves,
                'ok' => $ok,
            ],
            'expected' => [
                'anchor' => [1, 1],
                'target' => 9,
                'ghost' => $expectedGhost,
                'placed' => $expectedGhost,
            ],
        ];
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    } finally {
        if ($cdp instanceof ChromeCdp) {
            // Sauber herunterfahren, damit Chrome das Profil freigibt.
            try { $cdp->call('Browser.close'); } catch (Throwable $e) { /* Prozess wird ohnehin beendet */ }
            $cdp->close();
        }
        smoke_cdp_stop($proc, $profile, $log);
    }
}

/**
 * Browser: kompakte Blockleiste im Querformat und auf 320 px Breite.
 *
 * Prüft mit einem hohen (4×1) und einem breiten (1×5) Stein, dass beide
 * vollständig in ihre Slots passen, die Leiste nicht überläuft und Brett
 * sowie Leiste nach dem Fortsetzen gleichzeitig sichtbar sind:
 *   - Querformat 667×375: Brett und seitliche Leiste nebeneinander
 *   - Hochformat 320×568: Brett über der festen unteren Leiste
 *
 * @return array{landscapeOk?:bool,narrowOk?:bool,actual?:array,error?:string}|null
 */
function smoke_blockblast_compact_layout(string $baseUrl): ?array
{
    $chrome = smoke_chrome();
    if ($chrome === null) return null;

    $state = [
        'v' => 1,
        'started' => true,
        'finished' => false,
        'score' => 0,
        'lines' => 0,
        'streak' => 0,
        'maxClear' => 0,
        'piecesPlaced' => 0,
        'duration' => 0,
        'board' => array_fill(0, 64, null),
        'pieces' => [
            ['s' => 6, 'c' => 1, 'u' => false], // hoch: 4×1
            ['s' => 7, 'c' => 0, 'u' => false], // breit: 1×5
            ['s' => 8, 'c' => 2, 'u' => false], // 2×2 als Gegenprobe
        ],
    ];
    $stateJson = json_encode($state, JSON_UNESCAPED_UNICODE);
    $bootstrap = "(function(){try{localStorage.setItem('nexus_cookie_notice_v2','necessary');"
        . "localStorage.setItem('nxs_save_blockblast',JSON.stringify(" . $stateJson . "));}catch(e){}})();";

    $port = smoke_cdp_free_port();
    $profile = sys_get_temp_dir() . '/nx_smoke_cdp_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_smoke_cdp_' . bin2hex(random_bytes(4)) . '.log';
    @mkdir($profile, 0700, true);
    $proc = null;
    $cdp = null;

    try {
        $proc = smoke_cdp_start($chrome, $port, $profile, $log);
        $cdp = new ChromeCdp(smoke_cdp_page_target($port, $log));
        $cdp->call('Page.enable');
        $cdp->call('Runtime.enable');
        $cdp->call('Page.addScriptToEvaluateOnNewDocument', ['source' => $bootstrap]);

        $scenarios = [
            'landscape' => ['width' => 667, 'height' => 375],
            'narrow' => ['width' => 320, 'height' => 568],
        ];
        $actual = [];

        foreach ($scenarios as $name => $size) {
            $cdp->call('Emulation.setDeviceMetricsOverride', [
                'width' => $size['width'],
                'height' => $size['height'],
                'deviceScaleFactor' => 1,
                'mobile' => true,
            ]);
            $cdp->navigate(
                $baseUrl . '/games/block-blast/?layout=' . $name,
                '/games/block-blast/'
            );

            $ready = null;
            $deadline = microtime(true) + 20;
            while (microtime(true) < $deadline) {
                try {
                    $probe = $cdp->evaluate(<<<'JS'
(() => {
  const resume = [...document.querySelectorAll('.modal-box button')]
    .find((b) => b.textContent.includes('Fortsetzen'));
  if (resume) { resume.click(); return { clicked: true }; }
  const slots = [...document.querySelectorAll('#blast-tray .blast-slot')];
  const counts = slots.map((s) => s.querySelectorAll('.blast-mini.is-block').length);
  const used = document.querySelectorAll('#blast-tray .blast-slot.is-used').length;
  const board = [...document.querySelectorAll('#blast-board .blast-cell')]
    .filter((el) => /(^|\s)c\d+/.test(el.className)).length;
  return { clicked: false, slots: slots.length, counts, used, board };
})()
JS
                    );
                } catch (Throwable $e) {
                    usleep(100000);
                    continue;
                }
                if (is_array($probe)) {
                    if (!empty($probe['clicked'])) {
                        usleep(180000);
                        continue;
                    }
                    if ((int)($probe['slots'] ?? 0) === 3
                        && ($probe['counts'] ?? []) === [4, 5, 4]
                        && (int)($probe['used'] ?? -1) === 0
                        && (int)($probe['board'] ?? -1) === 0) {
                        $ready = $probe;
                        break;
                    }
                }
                usleep(100000);
            }
            if ($ready === null) {
                return ['error' => 'Test-Spielstand (' . $name . ') wurde nicht geladen.'];
            }
            usleep(120000);

            $measure = $cdp->evaluate(<<<'JS'
(() => {
  const w = window, d = document;
  const nav = d.querySelector('.navbar');
  const navH = nav ? nav.getBoundingClientRect().height : 0;
  const board = d.getElementById('blast-board');
  const side = d.querySelector('.blast-side');
  const tray = d.getElementById('blast-tray');
  const br = board.getBoundingClientRect();
  const sr = side.getBoundingClientRect();
  const sideStyle = getComputedStyle(side);
  const slots = [...d.querySelectorAll('#blast-tray .blast-slot')].map((el) => {
    const r = el.getBoundingClientRect();
    const minis = [...el.querySelectorAll('.blast-mini.is-block')];
    const rects = minis.map((m) => m.getBoundingClientRect());
    const inside = rects.length > 0 && rects.every((m) =>
      m.left >= r.left - 0.5 && m.right <= r.right + 0.5 &&
      m.top >= r.top - 0.5 && m.bottom <= r.bottom + 0.5);
    const lefts = new Set(rects.map((m) => Math.round(m.left * 2) / 2));
    const tops = new Set(rects.map((m) => Math.round(m.top * 2) / 2));
    const first = rects[0] || null;
    return {
      slot: parseInt(el.dataset.slot, 10),
      count: minis.length,
      width: r.width,
      height: r.height,
      left: r.left, right: r.right, top: r.top, bottom: r.bottom,
      overflowX: el.scrollWidth > el.clientWidth + 1,
      overflowY: el.scrollHeight > el.clientHeight + 1,
      inside: inside,
      cols: lefts.size,
      rows: tops.size,
      mini: first ? { w: first.width, h: first.height } : null
    };
  });
  const slotsVisible = slots.every((s) =>
    s.left >= 0 && s.right <= w.innerWidth + 0.5 &&
    s.top >= 0 && s.bottom <= w.innerHeight + 0.5);
  const boardVisible = br.top >= navH - 1 && br.bottom <= w.innerHeight + 0.5;
  const sideFixed = sideStyle.position === 'fixed';
  const sideVisible = sr.top >= 0 && sr.bottom <= w.innerHeight + 0.5;
  const together = sideFixed
    ? boardVisible && sideVisible && br.bottom <= sr.top + 1
    : boardVisible && sideVisible && sr.top >= navH - 1 && br.right <= sr.left + 1;
  return {
    inner: [w.innerWidth, w.innerHeight],
    scrollY: w.scrollY,
    navH: navH,
    orientation: w.innerHeight >= w.innerWidth ? 'portrait' : 'landscape',
    trayDir: getComputedStyle(tray).flexDirection,
    sidePosition: sideStyle.position,
    board: { top: br.top, bottom: br.bottom, left: br.left, right: br.right, width: br.width, height: br.height },
    side: { top: sr.top, bottom: sr.bottom, left: sr.left, right: sr.right, width: sr.width, height: sr.height },
    slots: slots,
    slotsVisible: slotsVisible,
    boardVisible: boardVisible,
    sideVisible: sideVisible,
    together: together,
    pageOverflowX: d.documentElement.scrollWidth > w.innerWidth + 1
  };
})()
JS
            );
            // Auch die Bedienung der kompakten Leiste prüfen: hohen und breiten
            // Stein über ihre sichtbare Trefferfläche antippen und den breiten
            // Stein per Tap auf Zelle 8 ablegen.
            if (is_array($measure)) {
                $measure['interaction'] = $cdp->evaluate(<<<'JS'
(() => {
  const d = document;
  const slots = [...d.querySelectorAll('#blast-tray .blast-slot')];
  const slotAt = (slot) => slots.find((el) => parseInt(el.dataset.slot, 10) === slot);
  const tapSlot = (slot) => {
    const el = slotAt(slot);
    const mini = el ? el.querySelector('.blast-mini.is-block') : null;
    if (!mini) return false;
    const r = mini.getBoundingClientRect();
    const hit = d.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
    if (!hit || !el.contains(hit)) return false;
    hit.click();
    return el.classList.contains('is-selected');
  };
  const tallSelected = tapSlot(0);
  const wideSelected = tapSlot(1);
  const cell = d.querySelector('#blast-board .blast-cell[data-idx="8"]');
  let boardHit = false;
  let colored = 0;
  let slotUsed = false;
  if (cell) {
    const cr = cell.getBoundingClientRect();
    const hit = d.elementFromPoint(cr.left + cr.width / 2, cr.top + cr.height / 2);
    const targetCell = hit && hit.closest ? hit.closest('.blast-cell') : null;
    boardHit = targetCell === cell;
    if (boardHit) targetCell.click();
    d.querySelectorAll('#blast-board .blast-cell').forEach((el) => {
      if (/(^|\s)c\d+/.test(el.className)) colored++;
    });
    const wideEl = slotAt(1);
    slotUsed = !!(wideEl && wideEl.classList.contains('is-used'));
  }
  return {
    tallSelected: tallSelected,
    wideSelected: wideSelected,
    boardHit: boardHit,
    colored: colored,
    slotUsed: slotUsed,
    placed: tallSelected && wideSelected && boardHit && colored === 5 && slotUsed
  };
})()
JS
                );
            }
            $actual[$name] = $measure;
        }

        $land = is_array($actual['landscape'] ?? null) ? $actual['landscape'] : [];
        $landSlots = is_array($land['slots'] ?? null) ? $land['slots'] : [];
        $landOk = ($land['inner'] ?? []) === [667, 375]
            && ($land['orientation'] ?? '') === 'landscape'
            && ($land['sidePosition'] ?? '') === 'static'
            && ($land['trayDir'] ?? '') === 'column'
            && !empty($land['slotsVisible'])
            && !empty($land['together'])
            && empty($land['pageOverflowX'])
            && (float)($land['board']['width'] ?? 0) >= 250
            && (float)($land['side']['height'] ?? 0) <= 375
            && count($landSlots) === 3
            && smoke_blockblast_slot_ok($landSlots[0] ?? [], 4, 4, 1, 12.0)
            && smoke_blockblast_slot_ok($landSlots[1] ?? [], 5, 1, 5, 12.0)
            && smoke_blockblast_slot_ok($landSlots[2] ?? [], 4, 2, 2, 12.0)
            && !empty($land['interaction']['placed']);

        $narrow = is_array($actual['narrow'] ?? null) ? $actual['narrow'] : [];
        $narrowSlots = is_array($narrow['slots'] ?? null) ? $narrow['slots'] : [];
        $narrowOk = ($narrow['inner'] ?? []) === [320, 568]
            && ($narrow['orientation'] ?? '') === 'portrait'
            && ($narrow['sidePosition'] ?? '') === 'fixed'
            && ($narrow['trayDir'] ?? '') === 'row'
            && !empty($narrow['slotsVisible'])
            && !empty($narrow['together'])
            && empty($narrow['pageOverflowX'])
            && (float)($narrow['board']['right'] ?? 999) <= 320
            && (float)($narrow['board']['left'] ?? -1) >= 0
            && count($narrowSlots) === 3
            && smoke_blockblast_slot_ok($narrowSlots[0] ?? [], 4, 4, 1, 13.0)
            && smoke_blockblast_slot_ok($narrowSlots[1] ?? [], 5, 1, 5, 13.0)
            && smoke_blockblast_slot_ok($narrowSlots[2] ?? [], 4, 2, 2, 13.0)
            && !empty($narrow['interaction']['placed']);

        return [
            'landscapeOk' => $landOk,
            'narrowOk' => $narrowOk,
            'actual' => $actual,
        ];
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    } finally {
        if ($cdp instanceof ChromeCdp) {
            try { $cdp->call('Browser.close'); } catch (Throwable $e) { /* Prozess wird ohnehin beendet */ }
            $cdp->close();
        }
        smoke_cdp_stop($proc, $profile, $log);
    }
}

/** Hilfsprüfung für einen Block-Bl.-Slot: Anzahl, Raster, Mini-Größe, kein Überlauf. */
function smoke_blockblast_slot_ok(array $slot, int $count, int $rows, int $cols, float $miniSize): bool
{
    if ($slot === []) return false;
    $mini = is_array($slot['mini'] ?? null) ? $slot['mini'] : [];
    return (int)($slot['count'] ?? 0) === $count
        && (int)($slot['rows'] ?? 0) === $rows
        && (int)($slot['cols'] ?? 0) === $cols
        && !empty($slot['inside'])
        && empty($slot['overflowX'])
        && empty($slot['overflowY'])
        && abs((float)($mini['w'] ?? 0) - $miniSize) <= 0.6
        && abs((float)($mini['h'] ?? 0) - $miniSize) <= 0.6;
}

/**
 * Browser: echtes Pointer-Ziehen und schnelles Tippen im Gäste-Gleiswerk.
 *
 * Die Zellen werden über Input.dispatchMouseEvent angesteuert, damit der
 * gleiche Pointerdown/pointermove/pointerup-Pfad wie beim Menschen läuft.
 * Das Rätsel 100013 enthält mehrere Kurven; die Tap-Variante tippt jede Zelle
 * mit dem echten 450-ms-Debounce des Spiels bis zur Lösungsform.
 *
 * @return array{error?:string,drag?:array,tap?:array}|null null = kein Browser
 */
function smoke_connect_tracks_ui(string $baseUrl): ?array
{
    $chrome = smoke_chrome();
    if ($chrome === null) return null;

    $port = smoke_cdp_free_port();
    $profile = sys_get_temp_dir() . '/nx_smoke_ct_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_smoke_ct_' . bin2hex(random_bytes(4)) . '.log';
    @mkdir($profile, 0700, true);
    $proc = null;
    $cdp = null;

    try {
        $proc = smoke_cdp_start($chrome, $port, $profile, $log);
        $cdp = new ChromeCdp(smoke_cdp_page_target($port, $log));
        $cdp->call('Page.enable');
        $cdp->call('Runtime.enable');
        $cdp->call('Emulation.setDeviceMetricsOverride', [
            'width' => 430,
            'height' => 1300,
            'deviceScaleFactor' => 1,
            'mobile' => false,
        ]);

        $probe = function () use ($cdp): array {
            $value = $cdp->evaluate(<<<'JS'
(() => {
  const cells = document.querySelectorAll('#gw-board .gw-cell').length;
  const solved = parseInt((document.querySelector('#gw-solved') || {}).textContent || '0', 10);
  const resume = [...document.querySelectorAll('button')]
    .find((b) => b.textContent.trim() === 'Fortsetzen');
  return { cells, solved, resume: !!resume, title: document.title };
})()
JS
            );
            return is_array($value) ? $value : [];
        };

        $loadGuest = function (string $puzzleId, int $seed) use ($cdp, $baseUrl, $probe): void {
            // Erst die Startseite laden: erst dort darf localStorage für diese
            // Origin gesetzt werden. Die Spielseite speichert beim Verlassen
            // ihren alten Stand, deshalb wird der Teststand danach neu gesetzt.
            $cdp->navigate($baseUrl . '/', '/');
            $save = [
                'v' => 1, 'started' => true, 'finished' => false,
                'puzzleId' => (int)$puzzleId, 'seed' => $seed, 'level' => 1,
                'difficulty' => 'easy', 'solved' => 0, 'hearts' => 3,
                'mistakes' => 0, 'totalMistakes' => 0,
                'board' => (object)[], 'notepad' => (object)[],
                'server' => false, 'daily' => false, 'dailyLevels' => 3,
                'token' => null, 'elapsed' => 0,
            ];
            $encoded = json_encode(json_encode($save, JSON_UNESCAPED_UNICODE));
            $cdp->evaluate("(() => { localStorage.setItem('nexus_cookie_notice_v2', 'necessary'); localStorage.setItem('nxs_save_connect-tracks', " . $encoded . "); return true; })()");
            $cdp->navigate($baseUrl . '/games/connect-tracks/', '/games/connect-tracks/');
            $deadline = microtime(true) + 20;
            while (microtime(true) < $deadline) {
                $state = $probe();
                if (!empty($state['resume'])) {
                    $cdp->evaluate(<<<'JS'
(() => {
  const button = [...document.querySelectorAll('button')]
    .find((b) => b.textContent.trim() === 'Fortsetzen');
  if (button) button.click();
  return !!button;
})()
JS
                    );
                    usleep(250000);
                    continue;
                }
                if ((int)($state['cells'] ?? 0) === 25) return;
                usleep(100000);
            }
            throw new RuntimeException('Gäste-Rätsel 100013 wurde nicht geladen: ' . json_encode($probe()));
        };

        $mouse = function (string $type, float $x, float $y) use ($cdp): void {
            $cdp->call('Input.dispatchMouseEvent', [
                'type' => $type, 'x' => $x, 'y' => $y,
                'button' => 'left', 'buttons' => $type === 'mouseReleased' ? 0 : 1,
                'clickCount' => 1,
            ]);
        };

        $scrollBoard = function () use ($cdp): void {
            $cdp->evaluate(<<<'JS'
(() => {
  const board = document.querySelector('#gw-board');
  if (board) board.scrollIntoView({ block: 'center' });
  window.scrollBy(0, -80);
  return true;
})()
JS
            );
            usleep(250000);
        };

        $cellCenter = function (int $cell) use ($cdp): ?array {
            $value = $cdp->evaluate("(() => { const el = document.querySelector('#gw-board .gw-cell[data-idx=\"" . $cell . "\"]'); if (!el) return null; const r = el.getBoundingClientRect(); return { x: r.left + r.width / 2, y: r.top + r.height / 2 }; })()");
            return is_array($value) ? $value : null;
        };

        $loadGuest('100013', 12345);
        $scrollBoard();
        $cdp->evaluate(<<<'JS'
(() => {
  window.__ctTrace = { down: 0, moves: 0, up: 0, targets: [] };
  for (const type of ['pointerdown', 'pointermove', 'pointerup']) {
    document.addEventListener(type, (event) => {
      const t = window.__ctTrace;
      t[type === 'pointerdown' ? 'down' : type === 'pointermove' ? 'moves' : 'up']++;
      if (t.targets.length < 30) t.targets.push({ type, cls: event.target.className, idx: event.target.closest('.gw-cell') ? event.target.closest('.gw-cell').dataset.idx : null });
    }, true);
  }
  return true;
})()
JS
        );
        $pathCells = [21, 20, 15, 10, 11, 6, 1, 2, 3, 8, 13, 18, 19];
        $layoutDebug = $cdp->evaluate(<<<'JS'
(() => {
  const path = [21, 20, 15, 10, 11, 6, 1, 2, 3, 8, 13, 18, 19];
  return {
    inner: [innerWidth, innerHeight], scroll: [scrollX, scrollY],
    board: (() => { const r = document.querySelector('#gw-board').getBoundingClientRect(); return { left: r.left, top: r.top, right: r.right, bottom: r.bottom }; })(),
    cells: path.map((idx) => {
      const el = document.querySelector('#gw-board .gw-cell[data-idx="' + idx + '"]');
      const r = el.getBoundingClientRect();
      const x = r.left + r.width / 2, y = r.top + r.height / 2;
      const hit = document.elementFromPoint(x, y);
      return { idx, x, y, top: r.top, bottom: r.bottom, hit: hit ? hit.className : null, tag: hit ? hit.tagName : null };
    }),
  };
})()
JS
        );
        $points = [];
        foreach ($pathCells as $cell) {
            $center = $cellCenter($cell);
            if ($center === null) throw new RuntimeException('Drag-Zelle ' . $cell . ' fehlt.');
            $points[] = $center;
        }
        $mouse('mousePressed', $points[0]['x'], $points[0]['y']);
        usleep(30000);
        foreach (array_slice($points, 1) as $point) {
            $mouse('mouseMoved', $point['x'], $point['y']);
            usleep(25000);
        }
        $last = $points[count($points) - 1];
        $mouse('mouseReleased', $last['x'], $last['y']);
        usleep(900000);
        $drag = $probe();
        if ((int)($drag['solved'] ?? 0) < 1) {
            $debug = $cdp->evaluate(<<<'JS'
(() => {
  const cells = [...document.querySelectorAll('#gw-board .gw-cell')].map((el) => ({
    idx: el.dataset.idx,
    svg: el.querySelector('svg') ? el.querySelector('svg').outerHTML.slice(0, 100) : '',
    aria: el.getAttribute('aria-label'),
  }));
  return { trace: window.__ctTrace, cells, scrollY: window.scrollY };
})()
JS
            );
            return ['error' => 'Drag-Lösung wurde nicht erkannt: ' . json_encode($drag) . ' Layout: ' . json_encode($layoutDebug) . ' Debug: ' . json_encode($debug)];
        }

        $loadGuest('100013', 12345);
        $scrollBoard();
        $data = $cdp->evaluate(<<<'JS'
(() => {
  const puzzle = (window.CONNECT_TRACKS_GUEST_BANK || []).find((p) => p.id === 100013);
  if (!puzzle) return null;
  return { solution: puzzle.solution, givens: puzzle.givens || [] };
})()
JS
        );
        if (!is_array($data) || !is_array($data['solution'] ?? null)) {
            throw new RuntimeException('Gäste-Lösung 100013 nicht im Browser gefunden.');
        }
        $givenCells = [];
        foreach (($data['givens'] ?? []) as $given) {
            if (is_array($given) && isset($given['cell'])) $givenCells[(int)$given['cell']] = true;
        }
        $tapCounts = [3 => 1, 6 => 2, 12 => 3, 9 => 4, 5 => 5, 10 => 6];
        foreach (($data['solution'] ?? []) as $cell => $mask) {
            $cell = (int)$cell;
            if (isset($givenCells[$cell])) continue;
            $taps = $tapCounts[(int)$mask] ?? 0;
            if ($taps < 1) throw new RuntimeException('Unbekannte Lösungsform in Zelle ' . $cell . '.');
            $center = $cellCenter($cell);
            if ($center === null) throw new RuntimeException('Tap-Zelle ' . $cell . ' fehlt.');
            // Schnell tippen: alle Klicks einer Zelle liegen unter dem 450-ms-
            // Debounce, erst danach wird die gewählte Form verbindlich gesetzt.
            for ($i = 0; $i < $taps; $i++) {
                $mouse('mousePressed', $center['x'], $center['y']);
                $mouse('mouseReleased', $center['x'], $center['y']);
                usleep(15000);
            }
            usleep(560000);
        }
        usleep(700000);
        $tap = $probe();
        if ((int)($tap['solved'] ?? 0) < 1) {
            return ['error' => 'Tap-Lösung wurde nicht erkannt: ' . json_encode($tap)];
        }

        return ['drag' => $drag, 'tap' => $tap];
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    } finally {
        if ($cdp !== null && $proc !== null) {
            // ChromeCdp schließt seine Verbindung im Destruktor; der Prozess
            // wird über die gemeinsame Smoke-Hilfe beendet.
            smoke_cdp_stop($proc, $profile, $log);
        }
    }
}

/**
 * Browser: eine echte, bereits vollständige Level-60-Runde zweimal über
 * die Spielseite abschließen. Der zweite Aufruf muss denselben Endstand
 * anzeigen wie der erste (Server liefert den gespeicherten Settled-Award).
 *
 * @return array{error?:string,first?:array,second?:array,equal?:bool}|null
 */
function smoke_connect_tracks_duplicate(string $baseUrl, bool $daily = false, bool $rejected = false): ?array
{
    $chrome = smoke_chrome();
    if ($chrome === null) return null;
    require_once APP_ROOT . '/includes/connect_tracks.php';

    $username = 'ctdup_' . bin2hex(random_bytes(5));
    $userId = 0;
    $client = new SmokeClient($baseUrl);
    $gameId = (int)db_val("SELECT id FROM games WHERE game_key = 'connect-tracks'");
    $token = bin2hex(random_bytes(32));
    $port = smoke_cdp_free_port();
    $profile = sys_get_temp_dir() . '/nx_smoke_ctdup_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_smoke_ctdup_' . bin2hex(random_bytes(4)) . '.log';
    @mkdir($profile, 0700, true);
    $proc = null;
    $cdp = null;

    try {
        $userId = smoke_user($username);
        if (!$client->login($username, SMOKE_PASSWORD)) {
            throw new RuntimeException('Testkonto konnte nicht eingeloggt werden: ' . $client->error());
        }

        $state = connect_tracks_init_state(['seed' => $daily ? 606062 : 606061], $daily ? 'medium' : 'easy');
        $state['solved'] = [];
        if ($daily) {
            $state['daily'] = daily_today();
            $state['daily_levels'] = 3;
            $state['level'] = 4;
            foreach ([5 => 10, 6 => 12, 7 => 15] as $size => $points) {
                $entry = [
                    'level' => count($state['solved']) + 1, 'size' => $size, 'id' => $size,
                    'seconds' => 10, 'mistakes' => 0, 'resets' => 0,
                    'points' => $points, 'plausible' => true,
                ];
                if ($rejected && count($state['solved']) === 1) {
                    $entry['seconds'] = 0;
                    $entry['points'] = 0;
                    $entry['plausible'] = false;
                }
                $state['solved'][] = $entry;
            }
        } else {
            $state['level'] = CONNECT_TRACKS_MAX_LEVELS + 1;
            for ($i = 1; $i <= CONNECT_TRACKS_MAX_LEVELS; $i++) {
                $state['solved'][] = [
                    'level' => $i, 'size' => 4, 'id' => $i, 'seconds' => 10,
                    'mistakes' => 0, 'resets' => 0, 'points' => 13, 'plausible' => true,
                ];
            }
        }
        dbq(
            'INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
             VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 60 SECOND), "active")',
            [$userId, $gameId, $daily ? 'medium' : 'easy', $token, json_encode($state, JSON_UNESCAPED_UNICODE)]
        );
        if ($daily) {
            $sessionId = (int)db_val('SELECT id FROM game_sessions WHERE token = ?', [$token]);
            dbq(
                'INSERT INTO daily_attempts (challenge_date, game_key, user_id, session_id, started_at)
                 VALUES (?, "connect-tracks", ?, ?, DATE_SUB(NOW(), INTERVAL 60 SECOND))',
                [daily_today(), $userId, $sessionId]
            );
        }

        $proc = smoke_cdp_start($chrome, $port, $profile, $log);
        $cdp = new ChromeCdp(smoke_cdp_page_target($port, $log));
        $cdp->call('Page.enable');
        $cdp->call('Runtime.enable');
        $cdp->call('Network.enable');
        $cdp->call('Emulation.setDeviceMetricsOverride', [
            'width' => 430, 'height' => 1300, 'deviceScaleFactor' => 1, 'mobile' => false,
        ]);
        foreach ($client->cookieValues() as $cookie) {
            $cdp->call('Network.setCookie', [
                'name' => $cookie['name'], 'value' => $cookie['value'],
                'url' => $baseUrl . '/', 'path' => $cookie['path'] ?: '/',
                'secure' => $cookie['secure'], 'httpOnly' => true,
            ]);
        }

        if ($daily) {
            $levelProbe = $client->api('POST', '/api/connect-tracks-level.php', ['token' => $token, 'level' => 0]);
            if (($levelProbe['ok'] ?? false) !== true || empty($levelProbe['finished'])) {
                throw new RuntimeException('Daily-Session ist serverseitig nicht fertig: ' . json_encode($levelProbe));
            }
        }

        $save = [
            'v' => 1, 'started' => true, 'finished' => false, 'server' => true,
            'token' => $token, 'difficulty' => $daily ? 'medium' : 'easy',
            'daily' => $daily, 'dailyLevels' => 3,
            'level' => $daily ? 4 : CONNECT_TRACKS_MAX_LEVELS + 1,
            'solved' => $daily ? 3 : CONNECT_TRACKS_MAX_LEVELS,
            'elapsed' => 60, 'notes' => (object)[],
        ];
        $openRound = function () use ($cdp, $baseUrl, $save, $userId, $gameId): void {
            // Erst die Spielseite verlassen und dem asynchronen clearSave()
            // des vorherigen Ergebnisses Zeit geben. Sonst kann es den
            // gerade neu angelegten zweiten Spielstand wieder löschen.
            $cdp->navigate($baseUrl . '/', '/');
            usleep(400000);
            // Eingeloggte Spieler laden ihren Slot aus der Datenbank, nicht
            // aus localStorage.
            dbq(
                'INSERT INTO game_saves (user_id, game_id, slot, state, updated_at)
                 VALUES (?, ?, "auto", ?, NOW())
                 ON DUPLICATE KEY UPDATE state = VALUES(state), updated_at = NOW()',
                [$userId, $gameId, json_encode($save, JSON_UNESCAPED_UNICODE)]
            );
            $encoded = json_encode(json_encode($save, JSON_UNESCAPED_UNICODE));
            $cdp->evaluate("(() => { localStorage.setItem('nexus_cookie_notice_v2', 'necessary'); localStorage.setItem('nxs_save_connect-tracks', " . $encoded . "); return true; })()");
            $cdp->navigate($baseUrl . '/games/connect-tracks/', '/games/connect-tracks/');
            $deadline = microtime(true) + 20;
            while (microtime(true) < $deadline) {
                $stateNow = $cdp->evaluate(<<<'JS'
(() => {
  const resume = [...document.querySelectorAll('button')]
    .find((b) => b.textContent.trim() === 'Fortsetzen');
  if (resume) { resume.click(); return { clicked: true }; }
  const hub = document.querySelector('.result-hub');
  if (!hub) return { clicked: false };
  return {
    clicked: false,
    result: {
      title: (document.querySelector('#result-hub-title') || {}).textContent || '',
      subtitle: (document.querySelector('#result-hub-sub') || {}).textContent || '',
      stats: [...document.querySelectorAll('.result-hub-stat')].map((el) => ({
        value: (el.querySelector('strong') || {}).textContent || '',
        label: (el.querySelector('span') || {}).textContent || '',
      })),
      reward: (document.querySelector('.result-hub-reward') || {}).innerText || '',
    },
  };
})()
JS
                );
                if (is_array($stateNow) && !empty($stateNow['result'])) return;
                usleep(150000);
            }
            $debug = $cdp->evaluate(<<<'JS'
(() => ({
  isGuest: window.Platform ? window.Platform.isGuest : 'no-platform',
  save: localStorage.getItem('nxs_save_connect-tracks'),
  csrf: (document.querySelector('meta[name="csrf-token"]') || {}).content || '',
  cookies: document.cookie,
  body: document.body.innerText.slice(0, 300),
}))()
JS
            );
            throw new RuntimeException('Ergebnisdialog erschien nicht: ' . json_encode($debug));
        };

        // Erster Abschluss: die Session ist serverseitig vollständig, aber
        // noch nicht abgerechnet. loadServerLevel erkennt das und submittet.
        $openRound();
        $first = $cdp->evaluate(<<<'JS'
(() => {
  const hub = document.querySelector('.result-hub');
  return hub ? {
    title: (document.querySelector('#result-hub-title') || {}).textContent || '',
    subtitle: (document.querySelector('#result-hub-sub') || {}).textContent || '',
    stats: [...document.querySelectorAll('.result-hub-stat')].map((el) => ({
      value: (el.querySelector('strong') || {}).textContent || '',
      label: (el.querySelector('span') || {}).textContent || '',
    })),
    reward: (document.querySelector('.result-hub-reward') || {}).innerText || '',
  } : null;
})()
JS
        );
        if (!is_array($first)) throw new RuntimeException('Erster Ergebnisdialog fehlt.');

        if ($rejected) {
            $extra = $cdp->evaluate(<<<'JS'
(() => {
  const hub = document.querySelector('.result-hub');
  return hub ? {
    note: (document.querySelector('.result-hub-note') || {}).textContent || '',
    actions: [...document.querySelectorAll('.result-hub-actions .btn')]
      .map((el) => el.textContent.trim()),
    hasClose: !!document.querySelector('.result-hub-close'),
  } : null;
})()
JS
            );
            $sessionId = (int)db_val('SELECT id FROM game_sessions WHERE token = ?', [$token]);
            $scores = (int)db_val('SELECT COUNT(*) FROM game_scores WHERE user_id = ?', [$userId]);
            $stats = db_row('SELECT total_points, total_xp FROM user_stats WHERE user_id = ?', [$userId]);
            $attempt = db_row(
                'SELECT finished_at FROM daily_attempts
                  WHERE user_id = ? AND game_key = "connect-tracks" AND challenge_date = ?',
                [$userId, daily_today()]
            );
            return [
                'rejected' => true,
                'ui' => $first,
                'extra' => $extra,
                'scores' => $scores,
                'stats' => $stats,
                'attempt' => $attempt,
                'session_status' => (string)db_val('SELECT status FROM game_sessions WHERE id = ?', [$sessionId]),
            ];
        }

        // Zweiter Abschluss: gleicher Token, Server antwortet mit dem
        // gespeicherten Duplicate-Award; die Anzeige muss identisch sein.
        $openRound();
        $second = $cdp->evaluate(<<<'JS'
(() => {
  const hub = document.querySelector('.result-hub');
  return hub ? {
    title: (document.querySelector('#result-hub-title') || {}).textContent || '',
    subtitle: (document.querySelector('#result-hub-sub') || {}).textContent || '',
    stats: [...document.querySelectorAll('.result-hub-stat')].map((el) => ({
      value: (el.querySelector('strong') || {}).textContent || '',
      label: (el.querySelector('span') || {}).textContent || '',
    })),
    reward: (document.querySelector('.result-hub-reward') || {}).innerText || '',
  } : null;
})()
JS
        );
        if (!is_array($second)) throw new RuntimeException('Zweiter Ergebnisdialog fehlt.');

        $equal = $first === $second;
        return ['first' => $first, 'second' => $second, 'equal' => $equal];
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    } finally {
        if ($cdp !== null && $proc !== null) {
            smoke_cdp_stop($proc, $profile, $log);
        }
        if ($userId > 0) dbq('DELETE FROM users WHERE id = ?', [$userId]);
    }
}

/**
 * Browser + Netzwerk: Ein Direktlink auf eine 1v1-Partie (?match=…) darf
 * keine KI-Runde starten, und der Gast-Fall von Vier gewinnt mit ?daily=1
 * bleibt eine normale Runde.
 *
 * Der Test hängt vor dem Laden jedes Dokuments fetch und XMLHttpRequest ab
 * und sammelt alle angefragten URLs. Eine KI-Runde erkennt er an einer
 * Anfrage an /api/start-game.php. Zur Gegenprobe startet dieselbe Seite
 * ohne ?match= eine Runde und muss die Anfrage auslösen – sonst wäre der
 * Mitschnitt blind für echte Fehler.
 *
 * @return array{error?:string,control?:int,direct?:array,guest?:array}|null
 *         null = kein Browser gefunden
 */
function smoke_match_direct(string $baseUrl): ?array
{
    $chrome = smoke_chrome();
    if ($chrome === null) return null;

    $username = 'md_' . bin2hex(random_bytes(5));
    $userId = 0;
    $port = smoke_cdp_free_port();
    $profile = sys_get_temp_dir() . '/nx_smoke_match_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_smoke_match_' . bin2hex(random_bytes(4)) . '.log';
    @mkdir($profile, 0700, true);
    $proc = null;
    $cdp = null;

    try {
        $userId = smoke_user($username);
        $client = new SmokeClient($baseUrl);
        if (!$client->login($username, SMOKE_PASSWORD)) {
            throw new RuntimeException('Direktlink-Testkonto konnte nicht eingeloggt werden: ' . $client->error());
        }

        $proc = smoke_cdp_start($chrome, $port, $profile, $log);
        $cdp = new ChromeCdp(smoke_cdp_page_target($port, $log));
        $cdp->call('Page.enable');
        $cdp->call('Runtime.enable');
        $cdp->call('Network.enable');
        $cdp->call('Emulation.setDeviceMetricsOverride', [
            'width' => 390, 'height' => 844, 'deviceScaleFactor' => 2, 'mobile' => true,
        ]);
        foreach ($client->cookieValues() as $cookie) {
            $cdp->call('Network.setCookie', [
                'name' => $cookie['name'], 'value' => $cookie['value'],
                'url' => $baseUrl . '/', 'path' => $cookie['path'] ?: '/',
                'secure' => $cookie['secure'], 'httpOnly' => true,
            ]);
        }

        // Vor dem ersten Dokument: fetch und XHR mitschreiben. Resource-Timing
        // allein würde einen gepufferten Eintrag verlieren, dieser Mitschnitt
        // sieht jede Anfrage des Spielskripts.
        $cdp->call('Page.addScriptToEvaluateOnNewDocument', ['source' => <<<'JS'
(() => {
  const hits = [];
  window.__smokeNet = hits;
  const record = (url) => { try { hits.push(String(url)); } catch (e) {} };
  if (window.fetch) {
    const orig = window.fetch;
    window.fetch = function (input) {
      record(input && input.url ? input.url : input);
      return orig.apply(this, arguments);
    };
  }
  const open = XMLHttpRequest.prototype.open;
  XMLHttpRequest.prototype.open = function (method, url) {
    record(url);
    return open.apply(this, arguments);
  };
})()
JS
        ]);

        $startRequests = function () use ($cdp): array {
            $value = $cdp->evaluate(<<<'JS'
(() => {
  const hits = Array.isArray(window.__smokeNet) ? window.__smokeNet : [];
  const out = [];
  for (let i = 0; i < hits.length; i++) {
    if (String(hits[i]).indexOf('/api/start-game.php') !== -1) out.push(String(hits[i]));
  }
  return out;
})()
JS
            );
            return is_array($value) ? array_values($value) : [];
        };

        $gateState = function () use ($cdp): array {
            $value = $cdp->evaluate(<<<'JS'
(() => {
  const gate = document.querySelector('[data-game-start-gate]');
  const banner = document.querySelector('#cf-daily-banner');
  return {
    gate: !!gate && !gate.hidden,
    banner: !!banner && !banner.hidden,
    hud: (document.querySelector('#cf-hud-diff') || {}).textContent || '',
    filled: document.querySelectorAll('#cf-board .cf-cell.filled').length,
    guest: window.Platform ? window.Platform.isGuest === true : null,
    net: Array.isArray(window.__smokeNet) ? window.__smokeNet.length : -1,
    ready: document.readyState,
  };
})()
JS
            );
            return is_array($value) ? $value : [];
        };

        // Erwartete Anfragen abwarten, aber höchstens $seconds.
        $waitFor = function (callable $probe, float $seconds): array {
            $deadline = microtime(true) + $seconds;
            $result = $probe();
            while (microtime(true) < $deadline) {
                if ($result !== []) break;
                usleep(100000);
                $result = $probe();
            }
            return $result;
        };

        // Gegenprobe: dieselbe Spielseite ohne ?match= startet eine Runde.
        // Angemeldete Nutzer sehen zuerst die 1v1-Lobby; der Wechsel auf
        // „Gegen Computer“ startet die aufgeschobene Runde.
        $cdp->navigate($baseUrl . '/games/connect-four/', '/games/connect-four/');
        $control = $waitFor($startRequests, 2);
        if ($control === []) {
            $cdp->evaluate("(() => { const tab = document.getElementById('cf-tab-ai'); if (tab) tab.click(); return true; })()");
            $control = $waitFor($startRequests, 20);
        }
        $controlPage = $gateState();

        $direct = [];
        foreach (['chess', 'connect-four', 'reversi', 'tic-tac-toe'] as $game) {
            $cdp->navigate($baseUrl . '/games/' . $game . '/?match=999999', '/games/' . $game . '/');
            // Lange genug für einen verzögerten Start (Engine-Init, Timer).
            usleep(2500000);
            $page = $gateState();
            $direct[$game] = [
                'start' => $startRequests(),
                'gate' => (bool)($page['gate'] ?? false),
            ];
        }

        // Gast: ?daily=1 ist ohne Konto keine Tages-Challenge, sondern eine
        // normale Runde. Ein Stein muss fallen können.
        $cdp->call('Network.clearBrowserCookies');
        $cdp->navigate($baseUrl . '/games/connect-four/?daily=1', '/games/connect-four/');
        $deadline = microtime(true) + 10;
        $guestPage = $gateState();
        while (microtime(true) < $deadline && ($guestPage['ready'] ?? '') !== 'complete') {
            usleep(100000);
            $guestPage = $gateState();
        }
        usleep(400000);
        $guestPage = $gateState();
        $cdp->evaluate(<<<'JS'
(() => {
  const drop = document.querySelector('#cf-dropbar .cf-drop[data-col="3"]');
  if (drop) drop.click();
  return true;
})()
JS
        );
        $deadline = microtime(true) + 8;
        while (microtime(true) < $deadline) {
            $guestPage = $gateState();
            if ((int)($guestPage['filled'] ?? 0) > 0) break;
            usleep(150000);
        }
        $guestPage['start'] = $startRequests();
        $guestPage['guest'] = $guestPage['guest'] ?? null;

        return [
            'control' => count($control),
            'controlPage' => $controlPage,
            'direct' => $direct,
            'guest' => $guestPage,
        ];
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    } finally {
        if ($cdp !== null && $proc !== null) {
            smoke_cdp_stop($proc, $profile, $log);
        }
        if ($userId > 0) dbq('DELETE FROM users WHERE id = ?', [$userId]);
    }
}

/**
 * Zellen des Gleiswegs in der Reihenfolge A→B aus der Serverlösung.
 *
 * Die Lösung enthält pro Feld die Öffnungsmaske. Vom Startfeld aus folgt
 * der Test immer dem einzigen Nachbarn, der zum vorherigen Feld zurückzeigt;
 * so entsteht genau die Strecke, die später als ein Drag gezogen wird.
 *
 * @param array $puzzle Bankeintrag inklusive Lösung
 * @return list<int>
 */
function smoke_connect_tracks_path(array $puzzle): array
{
    $n = (int)$puzzle['size'];
    $a = (int)$puzzle['a'];
    $b = (int)$puzzle['b'];
    $solution = array_map('intval', (array)($puzzle['solution'] ?? []));
    if (!isset($solution[$a], $solution[$b])) {
        throw new RuntimeException('A/B fehlen in der Serverlösung.');
    }

    $path = [$a];
    $prev = -1;
    $cell = $a;
    for ($guard = 0; $guard < $n * $n; $guard++) {
        if ($cell === $b) return $path;
        $next = -1;
        foreach (connect_tracks_dirs() as $bit => $_) {
            if (!((int)$solution[$cell] & $bit)) continue;
            $candidate = connect_tracks_neighbor($cell, $bit, $n);
            if ($candidate < 0 || $candidate === $prev || !isset($solution[$candidate])) continue;
            if (!((int)$solution[$candidate] & connect_tracks_opposite($bit))) continue;
            $next = $candidate;
            break;
        }
        if ($next < 0) {
            throw new RuntimeException('Gleisweg endet vor B in Zelle ' . $cell . '.');
        }
        $path[] = $next;
        $prev = $cell;
        $cell = $next;
    }

    throw new RuntimeException('Gleisweg wurde nicht vollständig durchlaufen.');
}

/**
 * Browser: ein echter Drei-Rätsel-Daily-Durchlauf über die Oberfläche.
 *
 * Der Test startet die Tages-Challenge auf der Spielseite, zieht für jedes
 * Rätsel den vollständigen A→B-Weg mit echten Pointer-Ereignissen und
 * vergleicht den ersten Abschluss mit der Wiederholung desselben Tokens.
 * Die Lösung bleibt im Testprozess; der Browser erhält sie wie im Betrieb
 * niemals. Der doppelte Abschluss läuft über den gespeicherten Spielstand
 * und „Fortsetzen“ – also über denselben Reload-Pfad wie die vorhandenen
 * Prüfungen, die unverändert bleiben.
 *
 * @return array{error?:string,solved?:int,equal?:bool,...}|null
 *         null = kein Browser gefunden
 */
function smoke_connect_tracks_daily(string $baseUrl): ?array
{
    $chrome = smoke_chrome();
    if ($chrome === null) return null;
    require_once APP_ROOT . '/includes/connect_tracks.php';

    $username = 'ctd_' . bin2hex(random_bytes(5));
    $userId = 0;
    $gameId = (int)db_val("SELECT id FROM games WHERE game_key = 'connect-tracks'");
    $port = smoke_cdp_free_port();
    $profile = sys_get_temp_dir() . '/nx_smoke_ctdaily_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_smoke_ctdaily_' . bin2hex(random_bytes(4)) . '.log';
    @mkdir($profile, 0700, true);
    $proc = null;
    $cdp = null;

    try {
        if ($gameId <= 0) throw new RuntimeException('Gleiswerk ist nicht registriert.');
        $userId = smoke_user($username);
        $client = new SmokeClient($baseUrl);
        if (!$client->login($username, SMOKE_PASSWORD)) {
            throw new RuntimeException('Daily-Testkonto konnte nicht eingeloggt werden: ' . $client->error());
        }

        $proc = smoke_cdp_start($chrome, $port, $profile, $log);
        $cdp = new ChromeCdp(smoke_cdp_page_target($port, $log));
        $cdp->call('Page.enable');
        $cdp->call('Runtime.enable');
        $cdp->call('Network.enable');
        $cdp->call('Emulation.setDeviceMetricsOverride', [
            'width' => 430, 'height' => 1300, 'deviceScaleFactor' => 1, 'mobile' => false,
        ]);
        foreach ($client->cookieValues() as $cookie) {
            $cdp->call('Network.setCookie', [
                'name' => $cookie['name'], 'value' => $cookie['value'],
                'url' => $baseUrl . '/', 'path' => $cookie['path'] ?: '/',
                'secure' => $cookie['secure'], 'httpOnly' => true,
            ]);
        }

        $probe = function () use ($cdp): array {
            $value = $cdp->evaluate(<<<'JS'
(() => {
  const text = (id) => { const el = document.getElementById(id); return el ? el.textContent.trim() : ''; };
  const banner = document.getElementById('gw-daily-banner');
  return {
    cells: document.querySelectorAll('#gw-board .gw-cell').length,
    level: text('gw-level'),
    solved: text('gw-solved'),
    hearts: text('gw-hearts'),
    daily: !!banner && !banner.hidden,
    hub: !!document.querySelector('.result-hub'),
    message: text('gw-message'),
    title: document.title,
    body: document.body.innerText.slice(0, 400),
  };
})()
JS
            );
            return is_array($value) ? $value : [];
        };

        $hub = function () use ($cdp): ?array {
            $value = $cdp->evaluate(<<<'JS'
(() => {
  const root = document.querySelector('.result-hub');
  if (!root) return null;
  return {
    title: (document.querySelector('#result-hub-title') || {}).textContent || '',
    subtitle: (document.querySelector('#result-hub-sub') || {}).textContent || '',
    stats: [...document.querySelectorAll('.result-hub-stat')].map((el) => ({
      value: (el.querySelector('strong') || {}).textContent || '',
      label: (el.querySelector('span') || {}).textContent || '',
    })),
    reward: (document.querySelector('.result-hub-reward') || {}).innerText || '',
  };
})()
JS
            );
            return is_array($value) ? $value : null;
        };

        $mouse = function (string $type, float $x, float $y) use ($cdp): void {
            $cdp->call('Input.dispatchMouseEvent', [
                'type' => $type, 'x' => $x, 'y' => $y,
                'button' => 'left', 'buttons' => $type === 'mouseReleased' ? 0 : 1,
                'clickCount' => 1,
            ]);
        };

        $scrollBoard = function () use ($cdp): void {
            $cdp->evaluate(<<<'JS'
(() => {
  const board = document.querySelector('#gw-board');
  if (board) board.scrollIntoView({ block: 'center' });
  window.scrollBy(0, -80);
  return true;
})()
JS
            );
            usleep(250000);
        };

        $cellCenter = function (int $cell) use ($cdp): ?array {
            $value = $cdp->evaluate("(() => { const el = document.querySelector('#gw-board .gw-cell[data-idx=\"" . $cell . "\"]'); if (!el) return null; const r = el.getBoundingClientRect(); return { x: r.left + r.width / 2, y: r.top + r.height / 2 }; })()");
            return is_array($value) ? $value : null;
        };

        $sessionRow = function () use ($userId, $gameId): ?array {
            $row = db_row(
                'SELECT * FROM game_sessions WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
                [$userId, $gameId]
            );
            return $row ?: null;
        };

        // Startseite für die Cookie-Notiz, danach die Tages-Challenge über
        // genau den Link, den auch der Hub verwendet.
        $cdp->navigate($baseUrl . '/', '/');
        $cdp->evaluate("(() => { localStorage.setItem('nexus_cookie_notice_v2', 'necessary'); return true; })()");
        $cdp->navigate($baseUrl . '/games/connect-tracks/?daily=1', '/games/connect-tracks/');

        // Tages-Challenges warten bewusst auf das Start-Gate.
        $deadline = microtime(true) + 10;
        $gateClicked = false;
        while (microtime(true) < $deadline) {
            $clicked = $cdp->evaluate("(() => { const g = document.querySelector('[data-game-start-gate]'); const b = document.querySelector('[data-game-start]'); if (!g || g.hidden || !b || typeof b.onclick !== 'function') return false; b.click(); return true; })()");
            if ($clicked === true) {
                $gateClicked = true;
                break;
            }
            usleep(100000);
        }
        if (!$gateClicked) {
            throw new RuntimeException('Daily-Start-Gate erschien nicht: ' . json_encode($probe()));
        }

        $deadline = microtime(true) + 30;
        $dailyStarted = false;
        while (microtime(true) < $deadline) {
            $page = $probe();
            if (!empty($page['daily']) && (int)($page['cells'] ?? 0) > 0
                && (string)($page['level'] ?? '') === '1') {
                $dailyStarted = true;
                break;
            }
            usleep(150000);
        }
        if (!$dailyStarted) {
            throw new RuntimeException('Daily-Start erschien nicht: ' . json_encode($probe()));
        }

        $deadline = microtime(true) + 20;
        $token = '';
        $initialRow = null;
        $initialState = null;
        while (microtime(true) < $deadline) {
            $row = $sessionRow();
            $state = $row ? connect_tracks_session_state($row) : null;
            if ($row && $state && (int)$state['level'] === 1 && !empty($state['puzzle_id'])) {
                $token = (string)$row['token'];
                $initialRow = $row;
                $initialState = $state;
                break;
            }
            usleep(100000);
        }
        if ($initialRow === null || $initialState === null) {
            throw new RuntimeException('Daily-Session wurde serverseitig nicht angelegt: ' . json_encode($probe()));
        }
        if (($initialState['daily'] ?? '') !== daily_today()) {
            throw new RuntimeException('Daily-Session trägt den falschen Tag: ' . json_encode($initialState));
        }
        $initialAttempt = db_row(
            'SELECT * FROM daily_attempts WHERE challenge_date = ? AND game_key = "connect-tracks" AND user_id = ?',
            [daily_today(), $userId]
        );
        if (!$initialAttempt || (int)$initialAttempt['session_id'] !== (int)$initialRow['id']) {
            throw new RuntimeException('Daily-Versuch fehlt oder zeigt auf eine andere Session: ' . json_encode($initialAttempt));
        }

        $solvedUi = [];
        $sizes = [];
        $puzzleIds = [];
        for ($level = 1; $level <= 3; $level++) {
            $deadline = microtime(true) + 20;
            $row = null;
            $state = null;
            $page = [];
            while (microtime(true) < $deadline) {
                $row = $sessionRow();
                $state = $row ? connect_tracks_session_state($row) : null;
                $page = $probe();
                if (!empty($page['hub'])) {
                    throw new RuntimeException('Daily endete vor Rätsel ' . $level . ': ' . json_encode($page));
                }
                if ($state && (int)$state['level'] === $level
                    && !empty($state['puzzle_id'])
                    && count($state['solved'] ?? []) === $level - 1
                    && (string)($page['level'] ?? '') === (string)$level
                    && (int)($page['solved'] ?? 0) === $level - 1
                    && (int)($page['cells'] ?? 0) > 0) {
                    break;
                }
                usleep(100000);
            }
            if (!$row || !$state || (int)$state['level'] !== $level || empty($state['puzzle_id'])) {
                throw new RuntimeException('Rätsel ' . $level . ' wurde nicht geladen: '
                    . json_encode(['page' => $page, 'state' => $state]));
            }

            if (!is_array($state['board'] ?? null) || $state['board'] !== []) {
                throw new RuntimeException('Rätsel ' . $level . ' startet nicht mit leerem Serverbrett: '
                    . json_encode($state['board'] ?? null));
            }

            $puzzle = connect_tracks_puzzle_by_id((int)$state['puzzle_id']);
            if ($puzzle === null) {
                throw new RuntimeException('Rätsel ' . (int)$state['puzzle_id'] . ' fehlt in der Serverbank.');
            }
            $n = (int)$puzzle['size'];
            $deadline = microtime(true) + 10;
            while ((int)($probe()['cells'] ?? 0) !== $n * $n && microtime(true) < $deadline) {
                usleep(100000);
            }
            $page = $probe();
            if ((int)($page['cells'] ?? 0) !== $n * $n) {
                throw new RuntimeException('Rätsel ' . $level . ' zeigt ' . ($page['cells'] ?? 0)
                    . ' statt ' . ($n * $n) . ' Felder: ' . json_encode($page));
            }

            // Der Browser-Test löst sofort; für die Zeitprüfung pro Rätsel wird
            // die Levelzeit wie in den anderen E2E-Tests vorab gealtert.
            $agedState = $state;
            $agedState['level_started_at'] = time() - connect_tracks_min_level_seconds($n) - 1;
            dbq(
                'UPDATE game_sessions SET state_json = ? WHERE token = ?',
                [json_encode($agedState, JSON_UNESCAPED_UNICODE), $token]
            );

            $path = smoke_connect_tracks_path($puzzle);
            $scrollBoard();
            $points = [];
            foreach ($path as $cell) {
                $center = $cellCenter($cell);
                if ($center === null) throw new RuntimeException('Drag-Zelle ' . $cell . ' fehlt in Rätsel ' . $level . '.');
                $points[] = $center;
            }
            $mouse('mousePressed', $points[0]['x'], $points[0]['y']);
            usleep(30000);
            foreach (array_slice($points, 1) as $point) {
                $mouse('mouseMoved', $point['x'], $point['y']);
                usleep(20000);
            }
            usleep(30000);
            $last = $points[count($points) - 1];
            $mouse('mouseReleased', $last['x'], $last['y']);

            $deadline = microtime(true) + 15;
            $solvedNow = false;
            while (microtime(true) < $deadline) {
                $page = $probe();
                if ((int)($page['solved'] ?? 0) >= $level || !empty($page['hub'])) {
                    $solvedNow = true;
                    break;
                }
                usleep(100000);
            }
            if (!$solvedNow) {
                $row = $sessionRow();
                $state = $row ? connect_tracks_session_state($row) : null;
                throw new RuntimeException('Rätsel ' . $level . ' wurde nicht über die Oberfläche gelöst: '
                    . json_encode([
                        'page' => $page,
                        'board' => $state['board'] ?? null,
                        'path' => $path,
                        'puzzle' => (int)$puzzle['id'],
                    ]));
            }
            $solvedUi[] = (int)($page['solved'] ?? 0);
            $sizes[] = $n;
            $puzzleIds[] = (int)$puzzle['id'];
        }

        $deadline = microtime(true) + 30;
        $first = null;
        while (microtime(true) < $deadline) {
            if (!empty($probe()['hub'])) {
                $first = $hub();
                break;
            }
            usleep(150000);
        }
        if ($first === null) {
            throw new RuntimeException('Daily-Ergebnis erschien nach drei Rätseln nicht: ' . json_encode($probe()));
        }

        $settledRow = db_row('SELECT * FROM game_sessions WHERE token = ?', [$token]);
        $settledState = $settledRow ? connect_tracks_session_state($settledRow) : null;
        if (!$settledRow || !$settledState) {
            throw new RuntimeException('Abgeschlossene Daily-Session fehlt: ' . json_encode($settledRow));
        }
        $settledLevel = max(2, (int)$settledState['level']);
        $settledCount = count($settledState['solved'] ?? []);
        $statsBefore = db_row(
            'SELECT total_points, total_xp FROM user_stats WHERE user_id = ?',
            [$userId]
        );
        $attemptBefore = db_row(
            'SELECT * FROM daily_attempts WHERE challenge_date = ? AND game_key = "connect-tracks" AND user_id = ?',
            [daily_today(), $userId]
        );
        if (!$attemptBefore || $attemptBefore['finished_at'] === null) {
            throw new RuntimeException('Daily-Versuch wurde nach dem ersten Abschluss nicht gewertet: '
                . json_encode($attemptBefore));
        }

        // Denselben Token als gespeicherten Spielstand erneut öffnen. Der
        // Server erkennt die abgerechnete Session und liefert den gespeicherten
        // Endstand; die Anzeige muss exakt der ersten entsprechen.
        //
        // finishRound() ruft clearSave() asynchron auf. Der Aufruf wird noch
        // auf der Ergebnis-Seite abgewartet; erst danach wird navigiert und
        // der neue Spielstand geschrieben. Ein verspätetes DELETE kann so
        // nicht den Wiederholungsstand treffen. Den Insert zusätzlich
        // zurücklesen und bei einem Wettlauf wiederholen.
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            if (db_val(
                'SELECT id FROM game_saves WHERE user_id = ? AND game_id = ? AND slot = "auto"',
                [$userId, $gameId]
            ) === null) break;
            usleep(100000);
        }
        if (db_val(
            'SELECT id FROM game_saves WHERE user_id = ? AND game_id = ? AND slot = "auto"',
            [$userId, $gameId]
        ) !== null) {
            dbq('DELETE FROM game_saves WHERE user_id = ? AND game_id = ? AND slot = "auto"', [$userId, $gameId]);
            $deadline = microtime(true) + 1;
            while (microtime(true) < $deadline) {
                if (db_val(
                    'SELECT id FROM game_saves WHERE user_id = ? AND game_id = ? AND slot = "auto"',
                    [$userId, $gameId]
                ) === null) break;
                usleep(50000);
            }
        }
        if (db_val(
            'SELECT id FROM game_saves WHERE user_id = ? AND game_id = ? AND slot = "auto"',
            [$userId, $gameId]
        ) !== null) {
            throw new RuntimeException('Alter Daily-Spielstand konnte nicht entfernt werden.');
        }
        $cdp->navigate($baseUrl . '/', '/');

        $save = [
            'v' => 1, 'started' => true, 'finished' => false, 'server' => true,
            'token' => $token, 'difficulty' => 'medium',
            'daily' => true, 'dailyLevels' => 3,
            'level' => $settledLevel, 'solved' => $settledCount,
            'elapsed' => 60, 'notes' => (object)[],
        ];
        $saveJson = json_encode($save, JSON_UNESCAPED_UNICODE);
        $storedState = null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            dbq(
                'INSERT INTO game_saves (user_id, game_id, slot, state, updated_at)
                 VALUES (?, ?, "auto", ?, NOW())
                 ON DUPLICATE KEY UPDATE state = VALUES(state), updated_at = NOW()',
                [$userId, $gameId, $saveJson]
            );
            usleep(150000);
            $stored = db_row(
                'SELECT state FROM game_saves WHERE user_id = ? AND game_id = ? AND slot = "auto"',
                [$userId, $gameId]
            );
            $storedState = $stored ? json_decode((string)$stored['state'], true) : null;
            if (is_array($storedState) && (string)($storedState['token'] ?? '') === $token) break;
        }
        if (!is_array($storedState) || (string)($storedState['token'] ?? '') !== $token) {
            throw new RuntimeException('Der Daily-Spielstand für die Wiederholung wurde nicht gespeichert.');
        }
        $encoded = json_encode($saveJson);
        $cdp->evaluate("(() => { localStorage.setItem('nexus_cookie_notice_v2', 'necessary'); localStorage.setItem('nxs_save_connect-tracks', " . $encoded . "); return true; })()");
        $cdp->navigate($baseUrl . '/games/connect-tracks/', '/games/connect-tracks/');

        $deadline = microtime(true) + 30;
        $second = null;
        $clicked = false;
        while (microtime(true) < $deadline) {
            $page = $probe();
            if (!empty($page['hub'])) {
                // Ohne „Fortsetzen“ wäre der Dialog nicht das Ergebnis eines
                // zweiten Abschlusses, sondern ein alter/hängen gebliebener
                // Hub. Das darf nicht als bestandener Doppelabschluss gelten.
                if (!$clicked) {
                    throw new RuntimeException('Ergebnis erschien vor dem Fortsetzen-Klick: ' . json_encode($page));
                }
                $second = $hub();
                break;
            }
            if (!$clicked) {
                $clickedNow = $cdp->evaluate(<<<'JS'
(() => {
  const button = [...document.querySelectorAll('button')]
    .find((b) => b.textContent.trim() === 'Fortsetzen');
  if (!button) return false;
  button.click();
  return true;
})()
JS
                );
                if ($clickedNow === true) $clicked = true;
            }
            usleep(150000);
        }
        if (!$clicked || $second === null) {
            throw new RuntimeException('Zweiter Daily-Abschluss erschien nicht: ' . json_encode($probe()));
        }

        $attemptAfter = db_row(
            'SELECT * FROM daily_attempts WHERE challenge_date = ? AND game_key = "connect-tracks" AND user_id = ?',
            [daily_today(), $userId]
        );
        $attemptUnchanged = $attemptBefore !== null && $attemptAfter !== null
            && (string)($attemptAfter['finished_at'] ?? '') === (string)($attemptBefore['finished_at'] ?? '')
            && (int)($attemptAfter['score_value'] ?? -1) === (int)($attemptBefore['score_value'] ?? -2)
            && (int)($attemptAfter['points'] ?? -1) === (int)($attemptBefore['points'] ?? -2)
            && (int)($attemptAfter['assisted'] ?? -1) === (int)($attemptBefore['assisted'] ?? -2);
        $score = db_row(
            'SELECT * FROM game_scores WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
            [$userId, $gameId]
        );
        $statsAfter = db_row(
            'SELECT total_points, total_xp FROM user_stats WHERE user_id = ?',
            [$userId]
        );
        $scoreCount = (int)db_val(
            'SELECT COUNT(*) FROM game_scores WHERE user_id = ? AND game_id = ?',
            [$userId, $gameId]
        );

        $firstStats = is_array($first['stats'] ?? null) ? $first['stats'] : [];
        $timeRows = array_values(array_filter($firstStats, function ($stat) {
            return is_array($stat) && in_array((string)($stat['label'] ?? ''), ['Zeit', 'Tageswert'], true);
        }));
        $firstTime = (string)($timeRows[0]['value'] ?? '');
        $firstTimeSeconds = null;
        if ($firstTime !== '' && preg_match('/^(?:(\d+):)?(\d{1,2}):(\d{2})$/', $firstTime, $timeMatch)) {
            $firstTimeSeconds = (int)($timeMatch[1] ?? 0) * 3600
                + (int)$timeMatch[2] * 60 + (int)$timeMatch[3];
        }

        return [
            'solved' => count($solvedUi),
            'solved_ui' => $solvedUi,
            'sizes' => $sizes,
            'puzzle_ids' => $puzzleIds,
            'first' => $first,
            'second' => $second,
            'equal' => $first === $second,
            'one_daily_stat' => count($timeRows) === 1
                && (string)($timeRows[0]['label'] ?? '') === 'Tageswert',
            'first_time' => $firstTime,
            'first_time_seconds' => $firstTimeSeconds,
            'no_double_credit' => (int)($statsAfter['total_points'] ?? -1) === (int)($statsBefore['total_points'] ?? -2)
                && (int)($statsAfter['total_xp'] ?? -1) === (int)($statsBefore['total_xp'] ?? -2)
                && $scoreCount === 1
                && $attemptUnchanged,
            'attempt_unchanged' => $attemptUnchanged,
            'points_before_duplicate' => (int)($statsBefore['total_points'] ?? 0),
            'points_after_duplicate' => (int)($statsAfter['total_points'] ?? 0),
            'xp_before_duplicate' => (int)($statsBefore['total_xp'] ?? 0),
            'xp_after_duplicate' => (int)($statsAfter['total_xp'] ?? 0),
            'score_count' => $scoreCount,
            'attempt' => $attemptAfter ? [
                'finished_at' => $attemptAfter['finished_at'],
                'score_value' => (int)$attemptAfter['score_value'],
                'points' => (int)$attemptAfter['points'],
            ] : null,
            'score' => $score ? [
                'score_value' => (int)$score['score_value'],
                'points_earned' => (int)$score['points_earned'],
                'xp_earned' => (int)$score['xp_earned'],
            ] : null,
            'session' => [
                'status' => (string)($settledRow['status'] ?? ''),
                'finished_at' => $settledRow['finished_at'] ?? null,
            ],
        ];
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    } finally {
        if ($proc !== null) {
            smoke_cdp_stop($proc, $profile, $log);
        }
        if ($userId > 0) dbq('DELETE FROM users WHERE id = ?', [$userId]);
    }
}

/**
 * Gast-Fortsetzen im echten Browser prüfen.
 *
 * Die Testseite lädt das Spiel in einem iframe, wartet auf den automatisch
 * gespeicherten v3-Spielstand, verändert ihn kontrolliert (zwei bemalte
 * Felder, sieben Züge), entfernt den alten Frame und lädt einen neuen. Danach
 * klickt sie „Fortsetzen“ und liest Brett, Zähler und localStorage aus.
 *
 * @return array{ok?:bool,expected?:array,actual?:array,error?:string}|null
 *         null = kein Browser gefunden
 */
function smoke_maze_guest_resume(string $baseUrl, string $root): ?array
{
    $chrome = smoke_chrome();
    if ($chrome === null) return null;

    $html = <<<'HTML'
<?php
// Temporäre Browserseite des Smoke-Tests (wird nach dem Lauf gelöscht).
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html><html lang="de"><body>
<iframe id="f" src="/games/labyrinth/" style="width:420px;height:700px;border:0"></iframe>
<pre id="out"></pre>
<script>
(function () {
  var out = document.getElementById('out');
  var f = document.getElementById('f');
  var done = false, phase = 0, ticks = 0, mismatchTicks = 0, expected = null, pending = null;

  function finish(obj) { out.textContent = JSON.stringify(obj); done = true; }
  function save() {
    try { return JSON.parse(localStorage.getItem('nxs_save_maze') || 'null'); }
    catch (e) { return null; }
  }
  function paintCount(state) {
    var n = parseInt(state.n, 10) || 0;
    var walls = typeof state.walls === 'string' ? state.walls : '';
    var painted = typeof state.painted === 'string' ? state.painted : '';
    var count = 0;
    for (var i = 0; i < n * n; i++) {
      if (walls[i] === '0' && painted[i] === '1') count++;
    }
    return count;
  }
  function tick() {
    if (done) return;
    if (++ticks > 240) { finish({ error: 'Timeout in Phase ' + phase }); return; }
    try {
      if (phase === 0) {
        var state = save();
        if (!state || state.v !== 3 || !Array.isArray(state.levels) || state.levels.length !== 15) {
          setTimeout(tick, 250);
          return;
        }
        if (parseInt(state.solved, 10) !== 0 || !state.levels[0]
            || state.levels[0].walls !== state.walls) {
          finish({ error: 'Unerwarteter Ausgangsspielstand' });
          return;
        }

        var n = parseInt(state.n, 10), walls = state.walls, start = parseInt(state.start, 10);
        var beforeDoc = f.contentWindow.document;
        var beforeTiles = beforeDoc.querySelectorAll('.maze-tile');
        var beforeWalls = '';
        for (var i = 0; i < beforeTiles.length; i++) {
          beforeWalls += beforeTiles[i].classList.contains('is-wall') ? '1' : '0';
        }
        if (beforeWalls !== walls) {
          finish({ error: 'Brett vor dem Reload weicht vom Spielstand ab', expected: walls, actual: beforeWalls });
          return;
        }
        var painted = '';
        for (var i = 0; i < n * n; i++) painted += i === start ? '1' : '0';
        var dirs = [[-1, 0], [1, 0], [0, -1], [0, 1]], neighbor = -1;
        for (var d = 0; d < dirs.length; d++) {
          var r = Math.floor(start / n) + dirs[d][0];
          var c = (start % n) + dirs[d][1];
          if (r >= 0 && c >= 0 && r < n && c < n && walls[r * n + c] === '0') {
            neighbor = r * n + c;
            break;
          }
        }
        if (neighbor >= 0) painted = painted.slice(0, neighbor) + '1' + painted.slice(neighbor + 1);

        state.painted = painted;
        state.player = start;
        state.moves = 7;
        state.levelMoves = 7;
        state.levelRoute = [];
        state.routes = [];
        state.completed = false;
        state.finished = false;
        expected = {
          painted: neighbor >= 0 ? 2 : 1,
          moves: 7,
          levels: 15,
          n: n,
          start: start,
          walls: beforeWalls
        };
        pending = state;

        // Alten Frame entfernen; sein Unload-Speichern darf den präparierten
        // Stand nicht mehr überschreiben.
        f.remove();
        phase = 1;
        ticks = 0;
        setTimeout(tick, 250);
        return;
      }

      if (phase === 1) {
        if (ticks < 4) { setTimeout(tick, 250); return; }
        localStorage.setItem('nxs_save_maze', JSON.stringify(pending));
        var frame = document.createElement('iframe');
        frame.id = 'f';
        frame.src = '/games/labyrinth/?maze-resume-test=' + Date.now();
        frame.style.cssText = 'width:420px;height:700px;border:0';
        document.body.appendChild(frame);
        f = frame;
        phase = 2;
        ticks = 0;
        setTimeout(tick, 250);
        return;
      }

      if (phase === 2) {
        var doc = f.contentWindow.document;
        var buttons = doc.querySelectorAll('button');
        var resume = null;
        for (var b = 0; b < buttons.length; b++) {
          if ((buttons[b].textContent || '').indexOf('Fortsetzen') >= 0) { resume = buttons[b]; break; }
        }
        if (!resume) { setTimeout(tick, 250); return; }
        resume.click();
        phase = 3;
        ticks = 0;
        mismatchTicks = 0;
        setTimeout(tick, 250);
        return;
      }

      if (phase === 3) {
        var doc2 = f.contentWindow.document;
        var progress = doc2.getElementById('mz-progress-label');
        var saved = save();
        var paintedTiles = doc2.querySelectorAll('.maze-tile.is-painted').length;
        var tiles = doc2.querySelectorAll('.maze-tile');
        var actualWalls = '';
        for (var t = 0; t < tiles.length; t++) {
          actualWalls += tiles[t].classList.contains('is-wall') ? '1' : '0';
        }
        var levelIndex = saved ? (parseInt(saved.solved, 10) || 0) : 0;
        var savedLevel = saved && Array.isArray(saved.levels) ? saved.levels[levelIndex] : null;
        var savedWalls = saved && typeof saved.walls === 'string' ? saved.walls : '';
        var savedLevelWalls = savedLevel && typeof savedLevel.walls === 'string' ? savedLevel.walls : '';
        var matches = progress && saved && saved.moves === 7 && paintedTiles === expected.painted
            && actualWalls === expected.walls && savedWalls === expected.walls
            && savedLevelWalls === expected.walls
            && parseInt(saved.n, 10) === expected.n && parseInt(saved.start, 10) === expected.start;
        if (!matches) {
          if (++mismatchTicks > 20) {
            finish({
              error: 'Fortsetzen lieferte nicht den erwarteten Stand',
              expected: expected,
              actual: {
                painted: paintedTiles,
                walls: actualWalls,
                savedWalls: savedWalls,
                savedLevelWalls: savedLevelWalls,
                moves: saved ? saved.moves : null,
                n: saved ? parseInt(saved.n, 10) : null,
                start: saved ? parseInt(saved.start, 10) : null
              }
            });
            return;
          }
          setTimeout(tick, 250);
          return;
        }
        finish({
          ok: true,
          expected: expected,
          actual: {
            painted: paintedTiles,
            moves: parseInt(doc2.getElementById('mz-moves').textContent, 10),
            progress: progress.textContent,
            levels: Array.isArray(saved.levels) ? saved.levels.length : null,
            savePainted: paintCount(saved),
            n: parseInt(saved.n, 10),
            start: parseInt(saved.start, 10),
            walls: actualWalls,
            savedWalls: savedWalls,
            savedLevelWalls: savedLevelWalls
          }
        });
        return;
      }
    } catch (e) {
      // Frame kann während des Reloads kurz nicht lesbar sein.
    }
    setTimeout(tick, 250);
  }

  setTimeout(tick, 250);
})();
</script></body></html>
HTML;

    $run = smoke_cdp_harness_json(
        $baseUrl,
        $root,
        '_smoke-maze-resume.php',
        $html,
        $chrome,
        75,
        'Gast-Fortsetzen im Browser',
        '480,820'
    );
    if (isset($run['error'])) {
        return ['error' => $run['error']];
    }
    return $run['data'];
}

/**
 * Browser: Installationsbanner darf bei 390 px die Hero-Karte nicht überdecken.
 *
 * Der Test lädt die Startseite als Gast, fordert das Banner bei offenem
 * Cookie-Hinweis an und misst die Überlappung mit der aktiven Hero-Karte –
 * einmal solange der Hinweis offen ist und einmal nach dem Schließen.
 *
 * @return array{cookieOverlapPx:int,overlapPx:int,bannerVisible:bool,innerWidth:int}|array{error:string}|null
 *         null = kein Browser gefunden
 */
function smoke_hero_install_banner(string $baseUrl): ?array
{
    $chrome = smoke_chrome();
    if ($chrome === null) return null;

    $port = smoke_cdp_free_port();
    $profile = sys_get_temp_dir() . '/nx_smoke_hero_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_smoke_hero_' . bin2hex(random_bytes(4)) . '.log';
    @mkdir($profile, 0700, true);
    $proc = null;
    $cdp = null;

    try {
        $proc = smoke_cdp_start($chrome, $port, $profile, $log);
        $cdp = new ChromeCdp(smoke_cdp_page_target($port, $log));
        $cdp->call('Page.enable');
        $cdp->call('Runtime.enable');
        $cdp->call('Emulation.setDeviceMetricsOverride', [
            'width' => 390,
            'height' => 844,
            'deviceScaleFactor' => 1,
            'mobile' => true,
        ]);
        $cdp->call('Emulation.setTouchEmulationEnabled', [
            'enabled' => true,
            'maxTouchPoints' => 5,
        ]);
        $cdp->navigate($baseUrl . '/', '/');

        $measure = <<<'JS'
(() => {
  const card = document.querySelector('.feature-slide.is-active');
  const banner = document.getElementById('install-banner');
  const rect = (el) => {
    if (!el) return null;
    const r = el.getBoundingClientRect();
    return { top: r.top, bottom: r.bottom };
  };
  const c = rect(card), b = rect(banner);
  const overlap = (c && b)
    ? Math.max(0, Math.min(c.bottom, b.bottom) - Math.max(c.top, b.top))
    : 0;
  return {
    cookieOpen: !!document.getElementById('cookie-notice'),
    bannerVisible: !!banner && banner.classList.contains('open'),
    card: c,
    banner: b,
    overlapPx: Math.round(overlap),
    innerWidth: window.innerWidth,
  };
})()
JS;

        $state = null;
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $probe = $cdp->evaluate($measure);
            if (is_array($probe) && !empty($probe['cookieOpen']) && !empty($probe['card'])) {
                $state = $probe;
                break;
            }
            usleep(100000);
        }
        if ($state === null) {
            return ['error' => 'Cookie-Hinweis oder Hero-Karte nicht gefunden.'];
        }
        if ((int)($state['innerWidth'] ?? 0) !== 390) {
            return ['error' => 'Viewport ist nicht 390 px breit.'];
        }

        // Anfrage bei offenem Cookie-Hinweis: Das Banner darf die Karte nicht treffen.
        $cdp->evaluate("Platform.showInstallBanner('android'); true");
        usleep(400000);
        $withCookie = $cdp->evaluate($measure);
        if (!is_array($withCookie)) {
            return ['error' => 'Messung bei offenem Cookie-Hinweis fehlgeschlagen.'];
        }

        $clicked = $cdp->evaluate(<<<'JS'
(() => {
  const btn = document.querySelector('#cookie-notice .cookie-notice-actions .btn');
  if (!btn) return false;
  btn.click();
  return true;
})()
JS
        );
        if ($clicked !== true) {
            return ['error' => 'Cookie-Hinweis ließ sich nicht schließen.'];
        }

        $after = null;
        $deadline = microtime(true) + 8;
        while (microtime(true) < $deadline) {
            $probe = $cdp->evaluate($measure);
            if (is_array($probe) && !empty($probe['bannerVisible'])) {
                $after = $probe;
                break;
            }
            usleep(100000);
        }
        if ($after === null) {
            return ['error' => 'Installationsbanner erschien nach dem Cookie-Hinweis nicht.'];
        }
        usleep(300000); // Öffnungsanimation abwarten
        $after = $cdp->evaluate($measure);

        return [
            'cookieOverlapPx' => (int)($withCookie['overlapPx'] ?? -1),
            'overlapPx' => (int)($after['overlapPx'] ?? -1),
            'bannerVisible' => !empty($after['bannerVisible']),
            'innerWidth' => (int)($after['innerWidth'] ?? 0),
        ];
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    } finally {
        if ($cdp instanceof ChromeCdp) {
            // Sauber herunterfahren, damit Chrome das Profil freigibt.
            try { $cdp->call('Browser.close'); } catch (Throwable $e) { /* Prozess wird ohnehin beendet */ }
            $cdp->close();
        }
        smoke_cdp_stop($proc, $profile, $log);
    }
}

/** Drückt mit einer echten Maus an der angegebenen Stelle. */
function smoke_cdp_mouse_click(ChromeCdp $cdp, float $x, float $y): void
{
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mousePressed', 'x' => $x, 'y' => $y,
        'button' => 'left', 'buttons' => 1, 'clickCount' => 1,
    ]);
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mouseReleased', 'x' => $x, 'y' => $y,
        'button' => 'left', 'buttons' => 0, 'clickCount' => 1,
    ]);
}

/**
 * Browser: Vollbild prüfen – nativ oder als Fallback ohne Element-Vollbild.
 *
 * Beide Wege nutzen dieselbe Einrichtung und dieselbe Dialogprüfung. Nur der
 * Einstieg unterscheidet sich: nativ mit einer echten Maus (Nutzergeste für
 * requestFullscreen), im Fallback mit abgeschaltetem Element-Vollbild.
 *
 * @param bool $native true = echtes Browser-Vollbild, false = Fallback
 * @return array<string,mixed>|array{error:string}|null
 *         null = kein Browser gefunden
 */
function smoke_game_fullscreen_run(string $baseUrl, string $game, bool $native): ?array
{
    $chrome = smoke_chrome();
    if ($chrome === null) return null;

    $port = smoke_cdp_free_port();
    $profile = sys_get_temp_dir() . '/nx_smoke_fs_' . $game . '_' . bin2hex(random_bytes(4));
    $log = $profile . '.log';
    @mkdir($profile, 0700, true);
    $proc = null;
    $cdp = null;

    $stageSel = json_encode('.' . $game . '-stage');
    $fsClass = json_encode($game . '-fs');
    $lockClass = json_encode($game . '-fs-open');
    $buttonSel = json_encode($game . '-full');
    $exitSel = json_encode($game . '-fs-exit');

    $stateJs = '(function(){'
        . ' var stage = document.querySelector(' . $stageSel . ');'
        . ' var exit = document.getElementById(' . $exitSel . ');'
        . ' var btn = document.getElementById(' . $buttonSel . ');'
        . ' var style = stage ? getComputedStyle(stage) : null;'
        . ' var rect = stage ? stage.getBoundingClientRect() : null;'
        . ' return {'
        . '  native: !!stage && document.fullscreenElement === stage,'
        . '  entered: !!stage && stage.classList.contains(' . $fsClass . '),'
        . '  fixed: !!style && style.position === "fixed",'
        . '  width: rect ? Math.round(rect.width) : -1,'
        . '  height: rect ? Math.round(rect.height) : -1,'
        . '  clientW: Math.round(document.documentElement.clientWidth),'
        . '  clientH: Math.round(document.documentElement.clientHeight),'
        . '  locked: document.documentElement.classList.contains(' . $lockClass . '),'
        . '  exitVisible: !!exit && getComputedStyle(exit).display !== "none",'
        . '  toolbarVisible: !!btn && !btn.hidden && btn.offsetParent !== null'
        . ' };'
        . '})()';

    try {
        $proc = smoke_cdp_start($chrome, $port, $profile, $log);
        $cdp = new ChromeCdp(smoke_cdp_page_target($port, $log));
        $cdp->call('Page.enable');
        $cdp->call('Runtime.enable');
        $cdp->call('Emulation.setDeviceMetricsOverride', [
            'width' => 390,
            'height' => 844,
            'deviceScaleFactor' => 1,
            'mobile' => true,
        ]);
        if ($native) {
            // Ohne Fensterfokus verweigert Chrome das echte Vollbild.
            $cdp->call('Page.bringToFront');
            $cdp->call('Emulation.setFocusEmulationEnabled', ['enabled' => true]);
        } else {
            $cdp->call('Emulation.setTouchEmulationEnabled', [
                'enabled' => true,
                'maxTouchPoints' => 5,
            ]);
        }
        $cdp->navigate($baseUrl . '/games/' . $game . '/', '/games/' . $game . '/');

        $ready = false;
        for ($i = 0; $i < 50; $i++) {
            $ready = $cdp->evaluate(
                '(function(){ var b = document.getElementById(' . $buttonSel . ');'
                . ' return !!b && !b.hidden; })()'
            );
            if ($ready === true) break;
            usleep(100000);
        }
        if ($ready !== true) {
            return ['error' => 'Vollbild-Knopf fehlt oder bleibt verborgen.'];
        }

        $cdp->evaluate(
            '(function(){ var c = document.getElementById("cookie-notice"); if (c) c.remove(); return true; })()'
        );
        if ($native) {
            $buttonPoint = $cdp->evaluate(
                '(function(){ var b = document.getElementById(' . $buttonSel . ');'
                . ' var r = b.getBoundingClientRect();'
                . ' return { x: r.left + r.width / 2, y: r.top + r.height / 2 }; })()'
            );
            if (!is_array($buttonPoint) || (float)($buttonPoint['x'] ?? -1) <= 0) {
                return ['error' => 'Vollbild-Knopf ist nicht anklickbar.'];
            }
            // Echter Mausklick liefert die Nutzergeste für requestFullscreen.
            smoke_cdp_mouse_click($cdp, (float)$buttonPoint['x'], (float)$buttonPoint['y']);

            $nativeOk = false;
            for ($i = 0; $i < 40; $i++) {
                $nativeOk = $cdp->evaluate(
                    '(function(){ var s = document.querySelector(' . $stageSel . ');'
                    . ' return !!s && document.fullscreenElement === s; })()'
                );
                if ($nativeOk === true) break;
                usleep(100000);
            }
            if ($nativeOk !== true) {
                return ['error' => 'Echtes Vollbild startet nicht (document.fullscreenElement bleibt leer).'];
            }
            usleep(300000);
        } else {
            $cdp->evaluate(
                '(function(){'
                . ' Object.defineProperty(document, "fullscreenEnabled", {'
                . '  configurable: true, get: function(){ return false; } });'
                . ' var stage = document.querySelector(' . $stageSel . ');'
                . ' if (stage) stage.requestFullscreen = null;'
                . ' document.getElementById(' . $buttonSel . ').click();'
                . ' return true;'
                . '})()'
            );
            usleep(500000);
        }
        $entered = $cdp->evaluate($stateJs);
        if (!is_array($entered)) {
            return ['error' => 'Vollbild-Status nicht lesbar.'];
        }

        $scrollY = 0;
        if (!$native) {
            $cdp->evaluate('window.scrollTo(0, 0); window.scrollBy(0, 300);');
            $scroll = $cdp->evaluate('window.scrollY');
            // Nicht lesbar = -1, damit die Scrollsperre nicht fälschlich besteht.
            $scrollY = is_int($scroll) || is_float($scroll) ? (int)$scroll : -1;
        }

        // Ergebnis-Dialog: Er wird in die Bühne gehängt und darf den
        // Beenden-Knopf weder verdecken noch sperren.
        $hubStateJs = '(function(){'
            . ' var stage = document.querySelector(' . $stageSel . ');'
            . ' var exit = document.getElementById(' . $exitSel . ');'
            . ' var hub = document.querySelector(".result-hub-backdrop");'
            . ' var dialog = document.querySelector(".result-hub");'
            . ' var r = exit ? exit.getBoundingClientRect() : null;'
            . ' var d = dialog ? dialog.getBoundingClientRect() : null;'
            . ' var hit = r ? document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2) : null;'
            . ' var focusable = false;'
            . ' var tabWraps = false;'
            . ' var tabReachesExit = false;'
            . ' var dialogButtons = dialog ? dialog.querySelectorAll("button, a[href], [tabindex]:not([tabindex=\"-1\"])") : null;'
            . ' if (dialogButtons && dialogButtons.length) {'
            . '  dialogButtons[dialogButtons.length - 1].focus({ preventScroll: true });'
            . '  document.dispatchEvent(new KeyboardEvent("keydown", {'
            . '   key: "Tab", bubbles: true, cancelable: true }));'
            . '  tabReachesExit = document.activeElement === exit;'
            . ' }'
            . ' if (exit && exit.offsetParent !== null) {'
            . '  try { exit.focus({ preventScroll: true }); focusable = document.activeElement === exit; } catch (err) {}'
            . ' }'
            . ' if (focusable) {'
            . '  document.dispatchEvent(new KeyboardEvent("keydown", {'
            . '   key: "Tab", shiftKey: true, bubbles: true, cancelable: true }));'
            . '  tabWraps = !!(dialog && document.activeElement && dialog.contains(document.activeElement));'
            . ' }'
            . ' return {'
            . '  open: !!(window.GameResult && window.GameResult.isOpen()),'
            . '  hubInStage: !!(hub && stage && stage.contains(hub)),'
            . '  exitVisible: !!exit && getComputedStyle(exit).display !== "none",'
            . '  exitReachable: !!exit && !!hit && (hit === exit || exit.contains(hit)),'
            . '  exitInert: !!(exit && exit.inert),'
            . '  exitFocusable: focusable,'
            . '  tabWraps: tabWraps,'
            . '  tabReachesExit: tabReachesExit,'
            . '  modal: dialog ? dialog.getAttribute("aria-modal") : "missing",'
            . '  dialogOverlap: !!(r && d && !(d.top >= r.bottom || d.bottom <= r.top || d.left >= r.right || d.right <= r.left)),'
            . '  x: r ? r.left + r.width / 2 : -1,'
            . '  y: r ? r.top + r.height / 2 : -1'
            . ' };'
            . '})()';

        $hubSubtitle = json_encode($native ? 'Echtes Vollbild prüfen' : 'Vollbild prüfen');
        $cdp->evaluate(
            '(function(){'
            . ' var stage = document.querySelector(' . $stageSel . ');'
            . ' window.GameResult.show({ mount: stage, title: "Test", subtitle: ' . $hubSubtitle . ', autoActions: false, actions: [{ label: "Weiter", variant: "primary" }] });'
            . ' return true;'
            . '})()'
        );
        usleep(400000);
        $hubEntered = $cdp->evaluate($hubStateJs);

        if (is_array($hubEntered) && (float)($hubEntered['x'] ?? -1) > 0) {
            if ($native) {
                smoke_cdp_mouse_click($cdp, (float)$hubEntered['x'], (float)$hubEntered['y']);
            } else {
                // Echter Tipp auf den Knopf, nicht element.click().
                $cdp->touch('touchStart', [
                    ['x' => (float)$hubEntered['x'], 'y' => (float)$hubEntered['y'], 'id' => 1],
                ]);
                $cdp->touch('touchEnd', []);
            }
        }
        if ($native) {
            // Auf den Ausstieg warten statt fest zu schlafen.
            for ($i = 0; $i < 30; $i++) {
                $left = $cdp->evaluate(
                    '(function(){ var s = document.querySelector(' . $stageSel . ');'
                    . ' return document.fullscreenElement !== s'
                    . ' && !document.documentElement.classList.contains(' . $lockClass . '); })()'
                );
                if ($left === true) break;
                usleep(100000);
            }
            $exited = $cdp->evaluate($stateJs);
            return [
                'entered' => $entered,
                'hub' => is_array($hubEntered) ? $hubEntered : ['error' => true],
                'exited' => is_array($exited) ? $exited : ['error' => true],
            ];
        }
        usleep(450000);
        $hubExited = $cdp->evaluate($stateJs);
        $cdp->evaluate('if (window.GameResult) window.GameResult.hide(); true');
        usleep(250000);

        $cdp->evaluate('document.getElementById(' . $buttonSel . ').click();');
        usleep(400000);
        $cdp->evaluate('document.getElementById(' . $exitSel . ').click();');
        usleep(400000);
        $exited = $cdp->evaluate($stateJs);

        $cdp->evaluate('document.getElementById(' . $buttonSel . ').click();');
        usleep(400000);
        // Escape trifft den offenen Ergebnis-Dialog zuerst und muss den
        // Vollbild-Modus trotzdem beenden.
        $cdp->evaluate(
            '(function(){'
            . ' var stage = document.querySelector(' . $stageSel . ');'
            . ' window.GameResult.show({ mount: stage, title: "Test", subtitle: "Escape prüfen", autoActions: false });'
            . ' return true;'
            . '})()'
        );
        usleep(400000);
        $reentered = $cdp->evaluate($stateJs);
        $escapeHubBefore = $cdp->evaluate('!!(window.GameResult && window.GameResult.isOpen())');
        $cdp->evaluate(
            'document.dispatchEvent(new KeyboardEvent("keydown", {'
            . ' key: "Escape", bubbles: true, cancelable: true }));'
        );
        usleep(400000);
        $escapeExited = $cdp->evaluate($stateJs);

        return [
            'entered' => $entered,
            'scrollY' => $scrollY,
            'hub' => is_array($hubEntered) ? $hubEntered : ['error' => true],
            'hubExited' => is_array($hubExited) ? $hubExited : ['error' => true],
            'escapeHubBefore' => $escapeHubBefore === true,
            'exited' => is_array($exited) ? $exited : ['error' => true],
            'reentered' => is_array($reentered) ? $reentered : ['error' => true],
            'escapeExited' => is_array($escapeExited) ? $escapeExited : ['error' => true],
        ];
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    } finally {
        if ($cdp instanceof ChromeCdp) {
            try { $cdp->call('Browser.close'); } catch (Throwable $e) { /* egal */ }
            $cdp->close();
        }
        smoke_cdp_stop($proc, $profile, $log);
    }
}

/** Browser: Vollbild-Fallback ohne Element-Vollbild (iPhone/iPad). */
function smoke_game_fullscreen_fallback(string $baseUrl, string $game): ?array
{
    return smoke_game_fullscreen_run($baseUrl, $game, false);
}

/** Browser: echtes Element-Vollbild mit Ergebnis-Hub. */
function smoke_game_fullscreen_native(string $baseUrl, string $game): ?array
{
    return smoke_game_fullscreen_run($baseUrl, $game, true);
}

/**
 * Browser: Stack-Runde beenden und den Ergebnis-Hub mit dem X schließen.
 *
 * Danach müssen Start und Schwierigkeitswahl wieder nutzbar sein. Der Test
 * wählt „Schwer“ und startet eine neue Runde.
 *
 * @return array{hub:array,closed:array,restart:array,running:array}|array{error:string}|null
 *         null = kein Browser gefunden
 */
function smoke_stack_result_close(string $baseUrl): ?array
{
    $chrome = smoke_chrome();
    if ($chrome === null) return null;

    $port = smoke_cdp_free_port();
    $profile = sys_get_temp_dir() . '/nx_smoke_stackclose_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_smoke_stackclose_' . bin2hex(random_bytes(4)) . '.log';
    @mkdir($profile, 0700, true);
    $proc = null;
    $cdp = null;

    try {
        $proc = smoke_cdp_start($chrome, $port, $profile, $log);
        $cdp = new ChromeCdp(smoke_cdp_page_target($port, $log));
        $cdp->call('Page.enable');
        $cdp->call('Runtime.enable');
        $cdp->call('Emulation.setDeviceMetricsOverride', [
            'width' => 390,
            'height' => 844,
            'deviceScaleFactor' => 1,
            'mobile' => true,
        ]);
        $cdp->call('Emulation.setTouchEmulationEnabled', [
            'enabled' => true,
            'maxTouchPoints' => 5,
        ]);
        $cdp->navigate($baseUrl . '/games/stack/', '/games/stack/');
        $cdp->evaluate("(function(){ var c = document.getElementById('cookie-notice'); if (c) c.remove(); return 'ok'; })()");

        // Runde starten und den Block in festen Abständen fallen lassen.
        $cdp->evaluate("document.getElementById('stack-start').click(); 'ok'");
        usleep(400000);

        $hub = null;
        $probeHub = <<<'JS'
(() => {
  const hub = document.querySelector('.result-hub');
  return hub ? {
    close: !!document.querySelector('.result-hub-close'),
    startDisabled: document.getElementById('stack-start').disabled,
  } : null;
})()
JS;
        for ($i = 0; $i < 24; $i++) {
            $cdp->evaluate(<<<'JS'
(() => {
  const canvas = document.getElementById('stack-canvas');
  const rect = canvas.getBoundingClientRect();
  canvas.dispatchEvent(new PointerEvent('pointerdown', {
    bubbles: true, cancelable: true,
    clientX: rect.left + rect.width / 2, clientY: rect.top + rect.height / 2,
    pointerId: 1, pointerType: 'mouse', isPrimary: true,
  }));
  return true;
})()
JS
            );
            usleep(140000);
            if ($i % 4 === 3) {
                $probe = $cdp->evaluate($probeHub);
                if (is_array($probe)) { $hub = $probe; break; }
            }
        }
        if ($hub === null) {
            $deadline = microtime(true) + 4;
            while (microtime(true) < $deadline) {
                $probe = $cdp->evaluate($probeHub);
                if (is_array($probe)) { $hub = $probe; break; }
                usleep(150000);
            }
        }
        if ($hub === null) {
            return ['error' => 'Stack-Runde endete nicht im Ergebnis-Hub.'];
        }

        $clicked = $cdp->evaluate(
            "(function(){ var b = document.querySelector('.result-hub-close'); if (!b) return false; b.click(); return true; })()"
        );
        if ($clicked !== true) {
            return ['error' => 'X im Ergebnis-Hub fehlt.'];
        }
        usleep(300000);

        $closed = $cdp->evaluate(<<<'JS'
(() => {
  const start = document.getElementById('stack-start');
  const diffs = [...document.querySelectorAll('#stack-diff .diff-btn')];
  return {
    open: GameResult.isOpen(),
    startDisabled: !!start.disabled,
    diffCount: diffs.length,
    diffDisabled: diffs.filter((b) => b.disabled).length,
  };
})()
JS
        );
        if (!is_array($closed)) {
            return ['error' => 'Status nach dem Schließen nicht lesbar.'];
        }

        $restart = $cdp->evaluate(<<<'JS'
(() => {
  const hard = [...document.querySelectorAll('#stack-diff .diff-btn')]
    .find((b) => b.textContent.trim() === 'Schwer');
  if (!hard || hard.disabled) return { ok: false, reason: 'Schwer nicht wählbar' };
  hard.click();
  document.getElementById('stack-start').click();
  return { ok: true, startDisabled: document.getElementById('stack-start').disabled };
})()
JS
        );
        usleep(400000);
        $running = $cdp->evaluate(
            "(() => ({ disabled: document.getElementById('stack-start').disabled, hub: GameResult.isOpen() }))()"
        );

        return [
            'hub' => $hub,
            'closed' => $closed,
            'restart' => $restart,
            'running' => $running,
        ];
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    } finally {
        if ($cdp instanceof ChromeCdp) {
            // Sauber herunterfahren, damit Chrome das Profil freigibt.
            try { $cdp->call('Browser.close'); } catch (Throwable $e) { /* Prozess wird ohnehin beendet */ }
            $cdp->close();
        }
        smoke_cdp_stop($proc, $profile, $log);
    }
}

/**
 * Browser: Snake-Runde bis zum Wandtod laufen lassen und den Hub schließen.
 *
 * Danach müssen Start und Stufen wieder nutzbar sein. Der Test wählt
 * „Schwer“ und startet eine neue Runde.
 *
 * @return array{hub:array,closed:array,restart:array,running:array}|array{error:string}|null
 *         null = kein Browser gefunden
 */
function smoke_snake_result_close(string $baseUrl): ?array
{
    $chrome = smoke_chrome();
    if ($chrome === null) return null;

    $port = smoke_cdp_free_port();
    $profile = sys_get_temp_dir() . '/nx_smoke_snakeclose_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_smoke_snakeclose_' . bin2hex(random_bytes(4)) . '.log';
    @mkdir($profile, 0700, true);
    $proc = null;
    $cdp = null;

    try {
        $proc = smoke_cdp_start($chrome, $port, $profile, $log);
        $cdp = new ChromeCdp(smoke_cdp_page_target($port, $log));
        $cdp->call('Page.enable');
        $cdp->call('Runtime.enable');
        $cdp->call('Emulation.setDeviceMetricsOverride', [
            'width' => 390,
            'height' => 844,
            'deviceScaleFactor' => 1,
            'mobile' => true,
        ]);
        $cdp->call('Emulation.setTouchEmulationEnabled', [
            'enabled' => true,
            'maxTouchPoints' => 5,
        ]);
        $cdp->navigate($baseUrl . '/games/snake/', '/games/snake/');
        $cdp->evaluate("(function(){ var c = document.getElementById('cookie-notice'); if (c) c.remove(); return 'ok'; })()");

        $cdp->evaluate("document.getElementById('snake-start').click(); 'ok'");
        $hub = null;
        $probeHub = <<<'JS'
(() => {
  const hub = document.querySelector('.result-hub');
  return hub ? {
    close: !!document.querySelector('.result-hub-close'),
    startDisabled: document.getElementById('snake-start').disabled,
  } : null;
})()
JS;
        for ($i = 0; $i < 50; $i++) {
            $probe = $cdp->evaluate($probeHub);
            if (is_array($probe)) { $hub = $probe; break; }
            usleep(150000);
        }
        if ($hub === null) {
            return ['error' => 'Snake-Runde endete nicht im Ergebnis-Hub.'];
        }

        $clicked = $cdp->evaluate(
            "(function(){ var b = document.querySelector('.result-hub-close'); if (!b) return false; b.click(); return true; })()"
        );
        if ($clicked !== true) {
            return ['error' => 'X im Snake-Ergebnis-Hub fehlt.'];
        }
        usleep(300000);

        $closed = $cdp->evaluate(<<<'JS'
(() => {
  const start = document.getElementById('snake-start');
  const diffs = [...document.querySelectorAll('#snake-diff .diff-btn')].filter((b) => b.tagName === 'BUTTON');
  return {
    open: GameResult.isOpen(),
    startDisabled: !!start.disabled,
    diffCount: diffs.length,
    diffDisabled: diffs.filter((b) => b.disabled).length,
  };
})()
JS
        );
        if (!is_array($closed)) {
            return ['error' => 'Status nach dem Schließen nicht lesbar.'];
        }

        $restart = $cdp->evaluate(<<<'JS'
(() => {
  const hard = document.querySelector('#snake-diff .diff-btn[data-diff="hard"]');
  if (!hard || hard.disabled) return { ok: false, reason: 'Schwer nicht wählbar' };
  hard.click();
  document.getElementById('snake-start').click();
  return { ok: true, startDisabled: document.getElementById('snake-start').disabled };
})()
JS
        );
        usleep(160000);
        $running = $cdp->evaluate(
            "(() => ({ disabled: document.getElementById('snake-start').disabled, hub: GameResult.isOpen() }))()"
        );

        return [
            'hub' => $hub,
            'closed' => $closed,
            'restart' => $restart,
            'running' => $running,
        ];
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    } finally {
        if ($cdp instanceof ChromeCdp) {
            try { $cdp->call('Browser.close'); } catch (Throwable $e) { /* Prozess wird ohnehin beendet */ }
            $cdp->close();
        }
        smoke_cdp_stop($proc, $profile, $log);
    }
}

/** Partie-Zustand direkt aus der DB (nur für Testmanipulation). */
function match_state_row(int $matchId): array
{
    $state = json_decode((string)db_val('SELECT state FROM multiplayer_matches WHERE id = ?', [$matchId]), true);
    return is_array($state) ? $state : [];
}

echo "NEXUS Smoke-Test gegen {$baseUrl}\n\n";

$suffix = substr(bin2hex(random_bytes(4)), 0, 6);
$nameA = 'sm_' . $suffix . 'a';
$nameB = 'sm_' . $suffix . 'b';
$userA = 0;
$userB = 0;
$userQ = 0;
$userCfWin = 0;
$userConsent = 0;
$oldLoginName = '';
$freshLoginName = '';

try {
    $userA = smoke_user($nameA);
    $userB = smoke_user($nameB);
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status, created_at, responded_at)
         VALUES (?, ?, "accepted", NOW(), NOW())', [$userA, $userB]);

    echo "Login\n";
    $clientA = new SmokeClient($baseUrl);
    $clientB = new SmokeClient($baseUrl);
    check('Login ' . $nameA, $clientA->login($nameA, SMOKE_PASSWORD), $clientA->error());
    check('Login ' . $nameB, $clientB->login($nameB, SMOKE_PASSWORD), $clientB->error());

    echo "\nRechtsseiten\n";
    $impressumPage = $clientA->request('GET', '/impressum.php');
    $impressumBody = $impressumPage['body'];
    check('Impressum erreichbar', $impressumPage['code'] === 200, 'HTTP ' . $impressumPage['code']);
    check('Impressum nennt Betreiber und Anschrift',
        str_contains($impressumBody, 'Arthur Ismaik')
        && str_contains($impressumBody, 'Gera Str. 5')
        && str_contains($impressumBody, '80993 München'));
    check('Impressum nennt die Kontaktadresse',
        str_contains($impressumBody, 'mailto:' . LEGAL_EMAIL)
        && str_contains($impressumBody, LEGAL_EMAIL));
    check('Impressum ohne alte Gmail-Adresse', !str_contains($impressumBody, 'gmail.com'));
    check('Impressum ohne falsche Rechtsgrundlage',
        !str_contains($impressumBody, '§ 5 DDG')
        && !str_contains($impressumBody, 'Verantwortlich für den Inhalt'));

    $termsPage = $clientA->request('GET', '/nutzungsbedingungen.php');
    check('Nutzungsbedingungen erreichbar', $termsPage['code'] === 200, 'HTTP ' . $termsPage['code']);
    $termsText = (string)preg_replace('/\s+/', ' ', $termsPage['body']);
    check('Nutzungsbedingungen nennen die Kontaktadresse',
        str_contains($termsText, LEGAL_EMAIL) && !str_contains($termsText, 'gmail.com'));
    check('§ 1 regelt die Nutzung ohne Konto statt Zustimmung durch Nutzung',
        str_contains($termsText, 'Für die Nutzung ohne Konto gelten sie entsprechend')
        && !str_contains($termsText, 'oder der Nutzung'));
    check('§ 10 schließt Zustimmung durch Weiternutzung aus',
        str_contains($termsText, 'Die weitere Nutzung allein gilt nicht als Zustimmung')
        && !str_contains($termsText, 'nach Inkrafttreten weiter'));

    $privacyPage = $clientA->request('GET', '/datenschutz.php');
    check('Datenschutz erreichbar', $privacyPage['code'] === 200, 'HTTP ' . $privacyPage['code']);
    check('Datenschutz nennt Verantwortlichen und Kontaktadresse',
        str_contains($privacyPage['body'], 'Gera Str. 5')
        && str_contains($privacyPage['body'], LEGAL_EMAIL)
        && !str_contains($privacyPage['body'], 'gmail.com'));

    $registerPage = (new SmokeClient($baseUrl))->request('GET', '/register.php')['body'];
    check('Registrierung nutzt den gemeinsamen Einwilligungstext',
        substr_count($registerPage, 'Ich akzeptiere die <a') === 1
        && str_contains($registerPage, 'nutzungsbedingungen.php')
        && str_contains($registerPage, 'datenschutz.php'));

    check('Bestandsnutzer-Popup nutzt denselben Einwilligungstext',
        str_contains((string)file_get_contents(APP_ROOT . '/includes/consent.php'), 'legal_consent_label_html()'));

    $consentName = 'sm_' . $suffix . 'c';
    $userConsent = smoke_user($consentName);
    dbq('UPDATE users SET birthdate = NULL, terms_accepted_at = NULL WHERE id = ?', [$userConsent]);
    $clientConsent = new SmokeClient($baseUrl);
    $clientConsent->login($consentName, SMOKE_PASSWORD);
    $consentPage = $clientConsent->request('GET', '/dashboard.php')['body'];
    check('Bestandsnutzer-Popup rendert den gemeinsamen Einwilligungstext',
        str_contains($consentPage, 'id="consent-overlay"')
        && substr_count($consentPage, 'Ich akzeptiere die <a') === 1,
        'Länge=' . strlen($consentPage));

    check('Rechtsdaten zentral in includes/legal.php',
        is_file(APP_ROOT . '/includes/legal.php')
        && preg_match("~^require_once __DIR__ \\. '/legal\\.php';~m", (string)file_get_contents(APP_ROOT . '/includes/init.php')) === 1);

    echo "\nWertung (Wörtle)\n";
    $pointsBefore = (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$userA]);
    $round = smoke_wordle_round($clientA);
    check('Runde eingereicht', ($round['ok'] ?? false) === true, (string)($round['error'] ?? ''));
    check('Punkte vergeben', (int)($round['points'] ?? 0) === 120, 'points=' . ($round['points'] ?? 'fehlt'));
    check('XP vergeben', (int)($round['xp'] ?? 0) === 60, 'xp=' . ($round['xp'] ?? 'fehlt'));
    check('Normale Runde meldet kein Tageslimit',
        ($round['daily_cap']['reached'] ?? null) === false,
        'daily_cap=' . json_encode($round['daily_cap'] ?? null));
    $pointsAfter = (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$userA]);
    check('Gesamtpunkte erhöht', $pointsAfter > $pointsBefore, "{$pointsBefore} → {$pointsAfter}");

    echo "\nWörtle-Verlauf (API)\n";
    $historyA = $clientA->api('GET', '/api/wordle-history.php');
    $historyRowsA = is_array($historyA['rounds'] ?? null) ? $historyA['rounds'] : [];
    $roundAnswerA = (string)($round['wordle_state']['answer'] ?? '');
    check('Wörtle-Verlauf listet die beendete Runde mit Lösung',
        ($historyA['ok'] ?? false) === true
            && count($historyRowsA) === 1
            && $roundAnswerA !== ''
            && ($historyRowsA[0]['word'] ?? '') === $roundAnswerA
            && ($historyRowsA[0]['solved'] ?? null) === true
            && (int)($historyRowsA[0]['attempts'] ?? 0) === 1
            && ($historyRowsA[0]['daily'] ?? null) === false,
        json_encode($historyA, JSON_UNESCAPED_UNICODE));
    $historyGuest = (new SmokeClient($baseUrl))->api('GET', '/api/wordle-history.php');
    check('Wörtle-Verlauf verlangt Anmeldung',
        ($historyGuest['ok'] ?? null) === false,
        json_encode($historyGuest, JSON_UNESCAPED_UNICODE));

    // Alle Belohnungsstufen direkt gegen die Serverwertung prüfen.
    echo "\nWörtle-Belohnungsstufen\n";
    foreach ([[1, 120, 60], [2, 100, 50], [3, 84, 42], [4, 68, 34], [5, 52, 26], [6, 40, 20], [7, 10, 5]] as [$rewardAttempts, $expectPoints, $expectXp]) {
        $rewardGuesses = [];
        for ($i = 1; $i <= $rewardAttempts; $i++) {
            $rewardGuesses[] = $rewardAttempts <= WORDLE_MAX_GUESSES && $i === $rewardAttempts ? 'apfel' : 'abend';
        }
        $rewardEval = score_wordle(
            ['state_json' => json_encode(['seed' => 1, 'answer' => 'apfel', 'guesses' => $rewardGuesses])],
            [],
            5
        );
        $rewardLabel = $rewardAttempts <= WORDLE_MAX_GUESSES
            ? 'gelöst in ' . $rewardAttempts . ' ' . ($rewardAttempts === 1 ? 'Versuch' : 'Versuchen')
            : 'nicht gelöst';
        check("Wörtle {$rewardLabel}: {$expectPoints} Punkte, {$expectXp} XP",
            (int)$rewardEval['points'] === $expectPoints
                && (int)$rewardEval['xp'] === $expectXp
                && (int)$rewardEval['score_value'] === min($rewardAttempts, WORDLE_MAX_GUESSES + 1),
            'points=' . $rewardEval['points'] . ', xp=' . $rewardEval['xp'] . ', score_value=' . $rewardEval['score_value']);
    }

    echo "\nTages-Challenge (Wörtle)\n";
    $daily = smoke_wordle_round($clientB, true);
    check('Daily eingereicht', ($daily['ok'] ?? false) === true, (string)($daily['error'] ?? ''));
    check('Daily gewertet', is_array($daily['daily_result'] ?? null), (string)($daily['error'] ?? ''));
    check('Daily-Bonus: 144 Punkte', (int)($daily['points'] ?? 0) === 144, 'points=' . ($daily['points'] ?? 'fehlt'));
    check('Daily-XP-Bonus: 72 XP', (int)($daily['xp'] ?? 0) === 72, 'xp=' . ($daily['xp'] ?? 'fehlt'));
    check('Fortsetzen lädt bisherige Versuche', count($daily['wordle_state']['guesses'] ?? []) === 1);
    $finished = db_val('SELECT finished_at FROM daily_attempts WHERE user_id = ? AND game_key = "wordle" AND challenge_date = CURDATE()', [$userB]);
    check('Versuch abgeschlossen', $finished !== null && $finished !== false && $finished !== '', (string)$finished);

    $historyAIsolated = $clientA->api('GET', '/api/wordle-history.php');
    $historyBIsolated = $clientB->api('GET', '/api/wordle-history.php');
    $rowsAIsolated = is_array($historyAIsolated['rounds'] ?? null) ? $historyAIsolated['rounds'] : [];
    $rowsBIsolated = is_array($historyBIsolated['rounds'] ?? null) ? $historyBIsolated['rounds'] : [];
    check('Wörtle-Verlauf trennt Konten und zeigt den Tagesversuch',
        count($rowsAIsolated) === 1
            && count($rowsBIsolated) === 1
            && ($rowsAIsolated[0]['daily'] ?? null) === false
            && ($rowsBIsolated[0]['daily'] ?? null) === true,
        json_encode(['a' => $historyAIsolated, 'b' => $historyBIsolated], JSON_UNESCAPED_UNICODE));

    echo "\n1v1 (Tic-Tac-Toe)\n";
    $invite = $clientA->api('POST', '/api/invites.php', [
        'action'   => 'send',
        'user_id'  => $userB,
        'game_key' => 'tic-tac-toe',
    ]);
    check('Herausforderung gesendet', !empty($invite['invitation_id']), (string)($invite['error'] ?? ''));

    $accept = $clientB->api('POST', '/api/invites.php', [
        'action'        => 'accept',
        'invitation_id' => (int)($invite['invitation_id'] ?? 0),
    ]);
    $matchId = (int)($accept['match_id'] ?? 0);
    check('Herausforderung angenommen', $matchId > 0, (string)($accept['error'] ?? ''));

    foreach ([[$clientA, 0], [$clientB, 3], [$clientA, 1], [$clientB, 4]] as [$client, $cell]) {
        $move = $client->api('POST', '/api/match.php', ['action' => 'move', 'match_id' => $matchId, 'cell' => $cell]);
        if (($move['ok'] ?? false) !== true) {
            check('Zug ' . $cell . ' akzeptiert', false, (string)($move['error'] ?? ''));
        }
    }
    $win = $clientA->api('POST', '/api/match.php', ['action' => 'move', 'match_id' => $matchId, 'cell' => 2]);
    check('Sieg gewertet', (int)($win['awarded']['points'] ?? 0) === 30, 'points=' . ($win['awarded']['points'] ?? 'fehlt'));
    $rivalPoints = (int)($win['match']['awards'][(string)$userB]['points'] ?? 0);
    check('Gegner erhält Trostpunkte', $rivalPoints >= 1, 'points=' . $rivalPoints);

    echo "\n1v1 (Vier gewinnt bis zum Sieg)\n";
    $cfWinInvite = $clientA->api('POST', '/api/invites.php', [
        'action'   => 'send',
        'user_id'  => $userB,
        'game_key' => 'connect-four',
    ]);
    $cfWinAccept = $clientB->api('POST', '/api/invites.php', [
        'action'        => 'accept',
        'invitation_id' => (int)($cfWinInvite['invitation_id'] ?? 0),
    ]);
    $cfWinMatch = (int)($cfWinAccept['match_id'] ?? 0);
    check('Vier gewinnt: Partie angelegt', $cfWinMatch > 0, (string)($cfWinAccept['error'] ?? ''));

    // A spielt X und gewinnt senkrecht in Spalte 0, B wirft dazwischen in Spalte 1.
    $cfWinLast = [];
    foreach ([[$clientA, 0], [$clientB, 1], [$clientA, 0], [$clientB, 1], [$clientA, 0], [$clientB, 1], [$clientA, 0]] as [$client, $column]) {
        $cfWinLast = $client->api('POST', '/api/match.php', ['action' => 'move', 'match_id' => $cfWinMatch, 'column' => $column]);
        if (($cfWinLast['ok'] ?? false) !== true) {
            check('Vier gewinnt: Zug in Spalte ' . $column . ' akzeptiert', false, (string)($cfWinLast['error'] ?? ''));
        }
    }
    check('Vier gewinnt: Sieg gewertet', (int)($cfWinLast['awarded']['points'] ?? 0) === 30,
        'points=' . ($cfWinLast['awarded']['points'] ?? 'fehlt'));

    echo "\n1v1 (Schach, Aufgabe)\n";
    $chInvite = $clientA->api('POST', '/api/invites.php', [
        'action'   => 'send',
        'user_id'  => $userB,
        'game_key' => 'chess',
        'rated'    => false,
    ]);
    $chAccept = $clientB->api('POST', '/api/invites.php', [
        'action'        => 'accept',
        'invitation_id' => (int)($chInvite['invitation_id'] ?? 0),
    ]);
    $chMatch = (int)($chAccept['match_id'] ?? 0);
    check('Schach: Partie angelegt', $chMatch > 0, (string)($chAccept['error'] ?? ''));

    $chMove1 = $clientA->api('POST', '/api/match.php', ['action' => 'move', 'match_id' => $chMatch, 'from' => 'e2', 'to' => 'e4']);
    check('Schach: erster Zug akzeptiert', ($chMove1['ok'] ?? false) === true, (string)($chMove1['error'] ?? ''));
    $chMove2 = $clientB->api('POST', '/api/match.php', ['action' => 'move', 'match_id' => $chMatch, 'from' => 'e7', 'to' => 'e5']);
    check('Schach: Antwortzug akzeptiert', ($chMove2['ok'] ?? false) === true, (string)($chMove2['error'] ?? ''));

    $chResign = $clientB->api('POST', '/api/match.php', ['action' => 'resign', 'match_id' => $chMatch]);
    check('Schach: Aufgabe akzeptiert', ($chResign['ok'] ?? false) === true, (string)($chResign['error'] ?? ''));
    $chRow = db_row('SELECT status, winner_user_id FROM multiplayer_matches WHERE id = ?', [$chMatch]);
    check('Schach: Partie beendet, Gegner siegt',
        ($chRow['status'] ?? '') === 'finished' && (int)($chRow['winner_user_id'] ?? 0) === $userA,
        'status=' . ($chRow['status'] ?? '?') . ', winner=' . ($chRow['winner_user_id'] ?? '?'));
    check('Schach: Sieger erhält Punkte', (int)db_val(
        'SELECT COALESCE(SUM(points_earned), 0) FROM game_scores WHERE user_id = ? AND game_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)',
        [$userA, (int)db_val('SELECT id FROM games WHERE game_key = "chess"')]
    ) > 0);

    echo "\n1v1 (Schach, Narrenmatt)\n";
    $fmInvite = $clientA->api('POST', '/api/invites.php', [
        'action'   => 'send',
        'user_id'  => $userB,
        'game_key' => 'chess',
        'rated'    => false,
    ]);
    $fmAccept = $clientB->api('POST', '/api/invites.php', [
        'action'        => 'accept',
        'invitation_id' => (int)($fmInvite['invitation_id'] ?? 0),
    ]);
    $fmMatch = (int)($fmAccept['match_id'] ?? 0);
    check('Narrenmatt: Partie angelegt', $fmMatch > 0, (string)($fmAccept['error'] ?? ''));

    // 1. f3 e5 2. g4 Qh4# – Weiß (A) wird in vier Halbzügen matt gesetzt.
    $fmMoves = [
        [$clientA, 'f2', 'f3'],
        [$clientB, 'e7', 'e5'],
        [$clientA, 'g2', 'g4'],
        [$clientB, 'd8', 'h4'],
    ];
    $fmLast = [];
    foreach ($fmMoves as [$client, $from, $to]) {
        $fmLast = $client->api('POST', '/api/match.php', ['action' => 'move', 'match_id' => $fmMatch, 'from' => $from, 'to' => $to]);
        if (($fmLast['ok'] ?? false) !== true) {
            check("Narrenmatt: Zug {$from}-{$to} akzeptiert", false, (string)($fmLast['error'] ?? ''));
        }
    }

    $fmRow = db_row('SELECT status, winner_user_id, state FROM multiplayer_matches WHERE id = ?', [$fmMatch]);
    $fmState = json_decode((string)($fmRow['state'] ?? ''), true) ?: [];
    check('Narrenmatt: Partie ist beendet', ($fmRow['status'] ?? '') === 'finished', 'status=' . ($fmRow['status'] ?? '?'));
    check('Narrenmatt: Grund ist Schachmatt', ($fmState['result_reason'] ?? '') === 'checkmate',
        'reason=' . ($fmState['result_reason'] ?? 'fehlt'));
    check('Narrenmatt: Schwarz siegt', (int)($fmRow['winner_user_id'] ?? 0) === $userB,
        'winner=' . ($fmRow['winner_user_id'] ?? '?'));
    check('Narrenmatt: Sieger erhält Punkte', (int)db_val(
        'SELECT COALESCE(SUM(points_earned), 0) FROM game_scores WHERE user_id = ? AND game_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)',
        [$userB, (int)db_val('SELECT id FROM games WHERE game_key = "chess"')]
    ) > 0);

    echo "\nAbbruch-Regel (Vier gewinnt)\n";
    $cfInvite = $clientA->api('POST', '/api/invites.php', [
        'action'   => 'send',
        'user_id'  => $userB,
        'game_key' => 'connect-four',
    ]);
    $cfAccept = $clientB->api('POST', '/api/invites.php', [
        'action'        => 'accept',
        'invitation_id' => (int)($cfInvite['invitation_id'] ?? 0),
    ]);
    $cfMatch = (int)($cfAccept['match_id'] ?? 0);
    check('Partie angelegt', $cfMatch > 0, (string)($cfAccept['error'] ?? ''));

    $cfMove = $clientA->api('POST', '/api/match.php', ['action' => 'move', 'match_id' => $cfMatch, 'column' => 3]);
    check('Erster Zug akzeptiert', (int)($cfMove['match']['moves'] ?? 0) === 1, (string)($cfMove['error'] ?? ''));

    // Partie künstlich altern lassen: letzter Zug vor 4 Tagen.
    $state = match_state_row($cfMatch);
    $state['updated_at'] = time() - 4 * 86400;
    dbq('UPDATE multiplayer_matches SET state = ? WHERE id = ?', [json_encode($state, JSON_UNESCAPED_UNICODE), $cfMatch]);

    $stale = $clientA->api('GET', '/api/match.php?action=state&match_id=' . $cfMatch);
    check('Partie verfällt', ($stale['match']['status'] ?? '') === 'aborted', 'status=' . ($stale['match']['status'] ?? 'fehlt'));

    $reInvite = $clientA->api('POST', '/api/invites.php', [
        'action'   => 'send',
        'user_id'  => $userB,
        'game_key' => 'connect-four',
    ]);
    check('Neue Herausforderung wieder möglich', !empty($reInvite['invitation_id']), (string)($reInvite['error'] ?? ''));

    echo "\nDaily-Fortsetzen (Vier gewinnt)\n";
    $dailyStart = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'connect-four', 'daily' => true]);
    $dailyToken = (string)($dailyStart['token'] ?? '');
    check('Daily-Runde gestartet', $dailyToken !== '', (string)($dailyStart['error'] ?? ''));

    $dailyMove = $clientA->api('POST', '/api/connect-four-move.php', ['token' => $dailyToken, 'column' => 3]);
    check('Zug in der Daily-Runde', ($dailyMove['ok'] ?? false) === true, (string)($dailyMove['error'] ?? ''));

    $dailyAgain = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'connect-four', 'daily' => true]);
    check('Fortsetzen liefert dieselbe Session', ($dailyAgain['token'] ?? '') === $dailyToken, (string)($dailyAgain['error'] ?? ''));

    $resume = $clientA->api('POST', '/api/connect-four-move.php', ['token' => $dailyToken, 'column' => -1]);
    check('Spielstand bleibt erhalten', (int)($resume['moves'] ?? 0) === 2, 'moves=' . ($resume['moves'] ?? 'fehlt'));

    $dailyPage = $clientA->request('GET', '/daily.php?game=connect-four')['body'];
    check('Fortsetzen-Link behält den Daily-Modus', preg_match('~href="[^"]*\?daily=1"[^>]*>Fortsetzen~u', $dailyPage) === 1);

    // Gemeldeter Fall: Versuch offen, Partie serverseitig schon entschieden
    // (Niederlage), aber nie eingereicht. Fortsetzen muss ihn abschließen.
    $lostStart = $clientB->api('POST', '/api/start-game.php', ['game_key' => 'connect-four', 'daily' => true]);
    $lostToken = (string)($lostStart['token'] ?? '');
    $lostStartedAt = microtime(true);

    $board = array_fill(0, 42, '');
    // X in Spalte 1 (unten drei), O in Spalte 0 (unten vier) → O gewinnt senkrecht.
    foreach ([36, 29, 22] as $i) $board[$i] = 'X';
    foreach ([35, 28, 21, 14] as $i) $board[$i] = 'O';
    $lostState = [
        'board' => $board, 'player' => 'X', 'ai' => 'O', 'turn' => null,
        'status' => 'finished', 'winner' => 'O', 'line' => [14, 21, 28, 35],
        'moves' => 7, 'difficulty' => 'medium', 'ai_move' => 0, 'last' => 14,
        'daily' => (string)daily_today(),   // Tagesmarke gehört zum Versuch
    ];
    dbq('UPDATE game_sessions SET state_json = ? WHERE token = ?', [json_encode($lostState), $lostToken]);

    $resumed = $clientB->api('POST', '/api/start-game.php', ['game_key' => 'connect-four', 'daily' => true]);
    check('Offener Versuch wird fortgesetzt', ($resumed['token'] ?? '') === $lostToken, (string)($resumed['error'] ?? ''));

    $lostView = $clientB->api('POST', '/api/connect-four-move.php', ['token' => $lostToken, 'column' => -1]);
    check('Entschiedene Partie wird geladen', ($lostView['status'] ?? '') === 'finished', 'status=' . ($lostView['status'] ?? 'fehlt'));

    wait_round($lostStartedAt);
    $lostSubmit = $clientB->api('POST', '/api/submit-score.php', ['token' => $lostToken, 'result' => []]);
    check('Fortgesetzter Versuch wird gewertet', ($lostSubmit['ok'] ?? false) === true, (string)($lostSubmit['error'] ?? ''));
    check('Trostpunkt für die Niederlage', (int)($lostSubmit['points'] ?? 0) >= 1, 'points=' . ($lostSubmit['points'] ?? 'fehlt'));

    $afterPage = $clientB->request('GET', '/daily.php?game=connect-four')['body'];
    check('Versuch nicht mehr offen', strpos($afterPage, 'Versuch läuft') === false);

    // Eine schnelle Sieg-Zeile einsetzen: Die Tagesrangliste muss Ergebnis und
    // Siegzeit zeigen, nach Siegzeit sortieren und auf die Punkte-Spalte
    // verzichten. Der synthetische Gegner wird unten wieder gelöscht.
    $cfWinName = 'sm_' . $suffix . 'w';
    $userCfWin = smoke_user($cfWinName);
    $cfGameId = (int)db_val('SELECT id FROM games WHERE game_key = "connect-four"');
    $cfWinToken = bin2hex(random_bytes(32));
    dbq(
        'INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, finished_at, status)
         VALUES (?, ?, "medium", ?, NULL, DATE_SUB(NOW(), INTERVAL 90 SECOND), DATE_SUB(NOW(), INTERVAL 30 SECOND), "finished")',
        [$userCfWin, $cfGameId, $cfWinToken]
    );
    $cfWinSessionId = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO daily_attempts
             (challenge_date, game_key, user_id, session_id, started_at, finished_at, score_value, points, assisted, detail_json)
         VALUES (?, "connect-four", ?, ?, DATE_SUB(NOW(), INTERVAL 90 SECOND), DATE_SUB(NOW(), INTERVAL 30 SECOND), 40, 48, 0, ?)',
        [daily_today(), $userCfWin, $cfWinSessionId, json_encode(['outcome' => 'win', 'moves' => 7, 'verified' => 'server'])]
    );

    $cfWinPage = $clientA->request('GET', '/daily.php?game=connect-four')['body'];
    check('Tagesrangliste Vier gewinnt zeigt Ergebnis und Siegzeit',
        str_contains($cfWinPage, '<th>Ergebnis</th>')
        && str_contains($cfWinPage, '<th>Zeit</th>')
        && str_contains($cfWinPage, 'Gewonnen')
        && str_contains($cfWinPage, '1:00'));
    check('Tagesrangliste Vier gewinnt zeigt Niederlage statt Punkte',
        str_contains($cfWinPage, 'Verloren')
        && !str_contains($cfWinPage, '<th>Punkte</th>'));
    check('Schnellster Sieg steht vor der Niederlage',
        strpos($cfWinPage, $cfWinName) !== false
        && strpos($cfWinPage, $nameB) !== false
        && strpos($cfWinPage, $cfWinName) < strpos($cfWinPage, $nameB));

    $cfWinAttempt = db_row(
        'SELECT * FROM daily_attempts WHERE challenge_date = ? AND game_key = "connect-four" AND user_id = ?',
        [daily_today(), $userCfWin]
    );
    check('Schnellster Sieg erhält Rang 1', $cfWinAttempt && daily_rank('connect-four', daily_today(), $cfWinAttempt) === 1);

    // Der gemeinsame Result-Hub baut den Daily-Link zentral aus gameKey.
    $resultHubSource = (string)@file_get_contents(APP_ROOT . '/assets/js/game-result.js');
    $dailyGameLinks = [
        'stack' => 'games/stack/game.js',
        'wordle' => 'games/wordle/game.js',
        'blockfill' => 'games/blockfill/game.js',
        'meowdoku' => 'games/meowdoku/game.js',
        'connect-tracks' => 'games/connect-tracks/game.js',
        'flappy' => 'games/flappy/game.js',
        'connect-four' => 'games/connect-four/game.js',
    ];
    $missingDailyLinks = [];
    if (!str_contains($resultHubSource, 'daily.php?game=')) $missingDailyLinks[] = 'result-hub';
    foreach ($dailyGameLinks as $linkKey => $linkFile) {
        $source = (string)@file_get_contents(APP_ROOT . '/' . $linkFile);
        $keyPattern = '/gameKey\s*:\s*(?:GAME_KEY|["\']' . preg_quote($linkKey, '/') . '["\'])/';
        if (!preg_match($keyPattern, $source)
            || (!str_contains($source, 'Result.show') && !str_contains($source, 'GameResult.show'))) {
            $missingDailyLinks[] = $linkKey;
        }
    }
    check('Daily-Link wird zentral gebaut und je Spiel verdrahtet', $missingDailyLinks === [], implode(',', $missingDailyLinks));

    echo "\nTages-Challenge (Flattervogel)\n";
    $flappyGame = db_row('SELECT id, is_premium, unlock_price FROM games WHERE game_key = "flappy"');
    if ($flappyGame && (int)$flappyGame['is_premium'] === 1) {
        // Premium-Spiele bleiben sichtbar, sind ohne Freischaltung aber gesperrt.
        $flappyPage = $clientA->request('GET', '/daily.php?game=flappy');
        check('Flattervogel bleibt in der Daily-Übersicht',
            (int)$flappyPage['code'] === 200
                && str_contains($flappyPage['body'], 'Flattervogel')
                && str_contains($flappyPage['body'], 'id="daily-unlock"')
                && str_contains($flappyPage['body'], 'Mindestlevel')
                && str_contains($flappyPage['body'], 'Dein Guthaben')
                && !str_contains($flappyPage['body'], 'Jetzt spielen'));

        $flappyApi = $clientA->api('GET', '/api/daily.php?game_key=flappy');
        $flappyEntry = null;
        foreach (($flappyApi['games'] ?? []) as $entry) {
            if (($entry['game_key'] ?? '') === 'flappy') $flappyEntry = $entry;
        }
        check('Flattervogel-Daily ist in der API gesperrt',
            is_array($flappyEntry)
                && !empty($flappyEntry['premium'])
                && !empty($flappyEntry['locked'])
                && (int)($flappyEntry['unlock_price'] ?? 0) === 1000);

        $flappyPremium = $clientA->api('POST', '/api/flappy-start.php', ['daily' => true]);
        check(
            'Flattervogel: Start ohne Freischaltung gesperrt',
            empty($flappyPremium['ok'])
                && (int)($flappyPremium['__status'] ?? 0) === 403
                && str_contains((string)($flappyPremium['error'] ?? ''), 'freigeschaltet'),
            'status=' . ($flappyPremium['__status'] ?? '?') . ', ' . ($flappyPremium['error'] ?? '')
        );
        check('Gesperrter Start legt keinen Versuch an', (int)db_val(
            'SELECT COUNT(*) FROM daily_attempts WHERE user_id = ? AND game_key = "flappy" AND challenge_date = ?',
            [$userA, daily_today()]
        ) === 0);

        // Freischaltung simulieren: Danach muss derselbe Daily startbar und
        // fortsetzbar sein. Der Kauf selbst wird im Store-Test geprüft.
        dbq(
            'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "game", 0, NOW())',
            [$userA, 'game:' . (int)$flappyGame['id']]
        );
        $flappyOwnedPage = $clientA->request('GET', '/daily.php?game=flappy');
        check('Freigeschaltete Flattervogel-Daily bietet den Start',
            (int)$flappyOwnedPage['code'] === 200
                && str_contains($flappyOwnedPage['body'], '?daily=1')
                && !str_contains($flappyOwnedPage['body'], 'Jetzt freischalten'));
        $flappyA = $clientA->api('POST', '/api/flappy-start.php', ['daily' => true]);
        $flappyB = $clientA->api('POST', '/api/flappy-start.php', ['daily' => true]);
        check(
            'Flattervogel: Fortsetzen liefert dieselbe Session und denselben Seed',
            ($flappyA['token'] ?? '') !== ''
                && ($flappyA['token'] ?? '') === ($flappyB['token'] ?? '')
                && ($flappyA['seed'] ?? -1) === ($flappyB['seed'] ?? -2),
            (string)($flappyB['error'] ?? '')
        );

        // Auch die Wertung muss über den Daily-Pfad laufen – früher blockte
        // score_flappy() jede Tagesrunde pauschal ab.
        $flappyToken = (string)($flappyA['token'] ?? '');
        if ($flappyToken !== '') {
            dbq('UPDATE game_sessions SET started_at = started_at - INTERVAL 5 SECOND WHERE token = ?', [$flappyToken]);
            $flappySubmit = $clientA->api('POST', '/api/submit-score.php', [
                'token' => $flappyToken,
                'result' => ['flaps' => []],
            ]);
            check('Freigeschaltete Flattervogel-Daily wird gewertet',
                ($flappySubmit['ok'] ?? false) === true && is_array($flappySubmit['daily_result'] ?? null),
                (string)($flappySubmit['error'] ?? ''));
        }
    } else {
        $flappyA = $clientA->api('POST', '/api/flappy-start.php', ['daily' => true]);
        $flappyB = $clientA->api('POST', '/api/flappy-start.php', ['daily' => true]);
        check(
            'Flattervogel: Fortsetzen liefert dieselbe Session und denselben Seed',
            ($flappyA['token'] ?? '') !== ''
                && ($flappyA['token'] ?? '') === ($flappyB['token'] ?? '')
                && ($flappyA['seed'] ?? -1) === ($flappyB['seed'] ?? -2),
            (string)($flappyB['error'] ?? '')
        );
    }

    echo "\nBlockfill: Wiedereinstieg ohne gespeicherten Spielstand\n";
    $bfStart = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'blockfill', 'daily' => true]);
    $bfToken = (string)($bfStart['token'] ?? '');
    $bfSession = db_row('SELECT difficulty, state_json FROM game_sessions WHERE token = ?', [$bfToken]);
    $bfState = json_decode((string)($bfSession['state_json'] ?? ''), true) ?: [];
    $bfSeed = (int)($bfState['seed'] ?? 0);

    // Testhilfe: die serverseitigen Lösungen der Level nachbauen.
    $bfSolution = function (int $level) use ($bfSession, $bfSeed): array {
        return blockfill_generate((string)$bfSession['difficulty'], blockfill_level_seed($bfSeed, $level))['path'];
    };

    $bfPaths = [];
    for ($level = 1; $level <= 3; $level++) {
        $payload = ['token' => $bfToken, 'level' => $level];
        if ($level > 1) $payload['path'] = $bfPaths[$level - 2];
        $loaded = $clientA->api('POST', '/api/blockfill-level.php', $payload);
        check('Level ' . $level . ' geladen', ($loaded['ok'] ?? false) === true, (string)($loaded['error'] ?? ''));
        $bfPaths[] = $bfSolution($level);
    }

    // Seite neu geladen, kein lokaler Spielstand: Session und Fortschritt kommen vom Server.
    $bfReload = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'blockfill', 'daily' => true]);
    check('Reload liefert dieselbe Session', ($bfReload['token'] ?? '') === $bfToken, (string)($bfReload['error'] ?? ''));

    $bfProgress = $clientA->api('POST', '/api/blockfill-level.php', ['token' => $bfToken, 'level' => 1]);
    check('Server liefert zwei geprüfte Level', count($bfProgress['done'] ?? []) === 2, 'done=' . count($bfProgress['done'] ?? []));

    // Wertung bleibt streng: alle drei Linien werden beim Abschluss neu geprüft.
    dbq('UPDATE game_sessions SET started_at = started_at - INTERVAL 30 SECOND WHERE token = ?', [$bfToken]);
    $bfSubmit = $clientA->api('POST', '/api/submit-score.php', ['token' => $bfToken, 'result' => ['levels' => [
        ['level' => 1, 'path' => $bfPaths[0]],
        ['level' => 2, 'path' => $bfPaths[1]],
        ['level' => 3, 'path' => $bfPaths[2]],
    ]]]);
    check('Fortgesetzte Daily gewertet', ($bfSubmit['ok'] ?? false) === true, (string)($bfSubmit['error'] ?? ''));
    check('Daily-Versuch abgeschlossen', is_array($bfSubmit['daily_result'] ?? null));

    // Eine ungültige Linie darf den Fortschritt nicht vergiften.
    $bfB = $clientB->api('POST', '/api/start-game.php', ['game_key' => 'blockfill', 'daily' => true]);
    $bfBToken = (string)($bfB['token'] ?? '');
    $clientB->api('POST', '/api/blockfill-level.php', ['token' => $bfBToken, 'level' => 2, 'path' => [0, 1]]);
    $bfBCheck = $clientB->api('POST', '/api/blockfill-level.php', ['token' => $bfBToken, 'level' => 1]);
    check('Ungültige Linie wird nicht gespeichert', count($bfBCheck['done'] ?? []) === 0);

    echo "\nSnake\n";
    $snStart = $clientA->api('POST', '/api/snake-start.php', ['difficulty' => 'medium']);
    $snToken = (string)($snStart['token'] ?? '');
    $snSeed = (int)($snStart['seed'] ?? 0);
    check('Runde gestartet', $snToken !== '' && isset($snStart['config']), (string)($snStart['error'] ?? ''));
    check('Snake-Konfiguration geliefert',
        (int)($snStart['config']['cols'] ?? 0) === 22
        && (int)($snStart['config']['rows'] ?? 0) === 22
        && (int)($snStart['config']['tps'] ?? 0) === 8
        && ($snStart['config']['variant'] ?? '') === 'original'
        && ($snStart['config']['superfoods'] ?? true) === false);

    $snMoves = snake_test_autopilot($snSeed, 'medium', 12);
    $snReplay = snake_replay($snSeed, $snMoves, 'medium');
    check('Autopilot sammelt mindestens 12 Futter',
        ($snReplay['ok'] ?? false) === true && (int)($snReplay['food'] ?? 0) >= 12,
        json_encode($snReplay));
    $snSeconds = (int)ceil(((int)($snReplay['ticks'] ?? 0)) / 8) + 10;
    dbq('UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL ' . $snSeconds . ' SECOND) WHERE token = ?', [$snToken]);
    $snSubmit = $clientA->api('POST', '/api/submit-score.php', ['token' => $snToken, 'result' => ['moves' => $snMoves]]);
    check('Runde gewertet',
        ($snSubmit['ok'] ?? false) === true
        && (int)($snSubmit['score_value'] ?? -1) === (int)($snReplay['food'] ?? -2),
        (string)($snSubmit['error'] ?? ''));
    check('Bestwert gespeichert',
        (int)($snSubmit['bests']['original']['medium'] ?? -1) === (int)($snReplay['food'] ?? -2),
        json_encode($snSubmit['bests'] ?? null));
    check('Punkte für Snake', (int)($snSubmit['points'] ?? 0) > 0, 'points=' . ($snSubmit['points'] ?? 'fehlt'));

    $snPage = $clientA->request('GET', '/games/snake/')['body'];
    check('Spielseite lädt', strpos($snPage, 'snake-canvas') !== false && strpos($snPage, 'snake-start') !== false);
    $snGamesPage = $clientA->request('GET', '/games.php')['body'];
    check('Schlange in der Spieleübersicht', strpos($snGamesPage, 'data-name="Schlange"') !== false);
    $snAssets = smoke_asset_versions($snPage, APP_ROOT);
    check('Snake-Assets tragen ihre Änderungszeit als Version',
        $snAssets['checked'] >= 2 && $snAssets['mismatches'] === [],
        'geprüft=' . $snAssets['checked']
            . ($snAssets['mismatches'] ? ' – ' . implode('; ', array_slice($snAssets['mismatches'], 0, 3)) : ''));

    $snDaily = $clientA->api('POST', '/api/snake-start.php', ['daily' => true]);
    $snDailyToken = (string)($snDaily['token'] ?? '');
    $snDailySeed = (int)($snDaily['seed'] ?? 0);
    $snDailyDifficulty = (string)($snDaily['difficulty'] ?? 'medium');
    check('Daily gestartet',
        $snDailyToken !== '' && !empty($snDaily['daily'])
        && in_array($snDailyDifficulty, ['easy', 'medium', 'hard'], true),
        json_encode($snDaily));
    $snDailyMoves = snake_test_autopilot($snDailySeed, $snDailyDifficulty, 8);
    $snDailyReplay = snake_replay($snDailySeed, $snDailyMoves, $snDailyDifficulty);
    $snDailyCfg = snake_config($snDailyDifficulty);
    $snDailySeconds = (int)ceil(((int)($snDailyReplay['ticks'] ?? 0)) / max(1, (int)$snDailyCfg['tps'])) + 10;
    dbq('UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL ' . $snDailySeconds . ' SECOND) WHERE token = ?', [$snDailyToken]);
    $snDailySubmit = $clientA->api('POST', '/api/submit-score.php', [
        'token' => $snDailyToken, 'result' => ['moves' => $snDailyMoves],
    ]);
    check('Daily gewertet', ($snDailySubmit['ok'] ?? false) === true && is_array($snDailySubmit['daily_result'] ?? null),
        (string)($snDailySubmit['error'] ?? ''));
    $snAttempt = db_row(
        'SELECT finished_at, score_value FROM daily_attempts
          WHERE user_id = ? AND game_key = "snake" AND challenge_date = ?',
        [$userA, daily_today()]
    );
    check('Snake-Daily-Versuch abgeschlossen', $snAttempt && $snAttempt['finished_at'] !== null, json_encode($snAttempt));
    $snDailySecond = $clientA->api('POST', '/api/snake-start.php', ['daily' => true]);
    check('Zweiter Snake-Daily-Versuch abgelehnt', ($snDailySecond['ok'] ?? true) === false, json_encode($snDailySecond));

    $snBoss = $clientA->api('POST', '/api/snake-start.php', ['difficulty' => 'boss']);
    check('Snake-Boss ohne Freischaltung abgelehnt', ($snBoss['ok'] ?? true) === false, json_encode($snBoss));

    echo "\nStack Tower\n";
    $stStart = $clientA->api('POST', '/api/stack-start.php', ['difficulty' => 'medium']);
    $stToken = (string)($stStart['token'] ?? '');
    $stSeed = (int)($stStart['seed'] ?? 0);
    check('Runde gestartet', $stToken !== '' && isset($stStart['config']), (string)($stStart['error'] ?? ''));
    check('Konfiguration geliefert', (int)($stStart['config']['base_w'] ?? 0) === 1000);

    $stReplayA = stack_replay($stSeed, [40, 90, 140], 'medium');
    $stReplayB = stack_replay($stSeed, [40, 90, 140], 'medium');
    check('Replay ist deterministisch', ($stReplayA['ok'] ?? false) === true && $stReplayA === $stReplayB);

    $stMiss = stack_replay($stSeed, [0], 'medium');
    check('Tipp neben dem Turm beendet die Runde',
        ($stMiss['ok'] ?? false) === true && (int)$stMiss['blocks'] === 0 && ($stMiss['died'] ?? false) === true);

    // Plattform-Wachstum: gleiche Rechnung wie im Client, Grenze über der Startbreite
    check('Wachstumsregel in der Konfiguration',
        (int)($stStart['config']['grow_streak'] ?? 0) === 3
        && (int)($stStart['config']['grow_step'] ?? 0) === 60
        && (int)($stStart['config']['grow_max'] ?? 0) === 1300);

    $stCfg = stack_config('medium');
    $stNarrow = ['x0' => -400, 'x1' => 300, 'z0' => -380, 'z1' => 400];
    $stGrown = stack_grow_footprint($stNarrow, $stCfg);
    check('Plattform wächst je Seite um 30',
        $stGrown['x0'] === -430 && $stGrown['x1'] === 330 && $stGrown['z0'] === -410 && $stGrown['z1'] === 430,
        json_encode($stGrown));
    $stCapped = stack_grow_footprint(['x0' => -650, 'x1' => 650, 'z0' => -650, 'z1' => 650], $stCfg);
    check('Plattform wächst nicht über grow_max',
        $stCapped === ['x0' => -650, 'x1' => 650, 'z0' => -650, 'z1' => 650], json_encode($stCapped));

    // Kamera-Maßstab: Er richtet sich nach der größtmöglichen Plattform
    // (grow_max), nicht nach der Startbreite. Geprüft wird das ausgelieferte
    // game.js: Headless-Chrome rendert die Spielseite, der Test misst die
    // Blockbreite im Canvas (nicht die eigene Formel nachrechnen).
    $stCam = smoke_stack_camera($baseUrl, APP_ROOT);
    if ($stCam === null) {
        skip('Kamera rechnet mit grow_max (Blockbreite statt 271 px)', 'kein Chromium gefunden (SMOKE_CHROME setzen)');
        skip('Seitlich bleibt Luft', 'kein Chromium gefunden (SMOKE_CHROME setzen)');
    } elseif (isset($stCam['error'])) {
        check('Kamera-Messung im Browser', false, (string)$stCam['error']);
    } else {
        check(
            'Kamera rechnet mit grow_max (Blockbreite statt 271 px)',
            $stCam['widestVirt'] >= 180 && $stCam['widestVirt'] <= 240,
            'gemessen=' . $stCam['widestVirt'] . 'px (Startbreite waere ~271)'
        );
        check('Seitlich bleibt Luft', $stCam['airVirt'] >= 50,
            'luft=' . $stCam['airVirt'] . 'px je Seite');
        echo '    [debug] ' . json_encode($stCam) . "\n";
    }

    $stGrowDrops = smoke_stack_drops($stSeed, 9, 'medium');
    $stGrowReplay = stack_replay($stSeed, $stGrowDrops, 'medium');
    check('Replay zählt neun perfekte Treffer', (int)($stGrowReplay['perfect'] ?? 0) === 9,
        'perfect=' . ($stGrowReplay['perfect'] ?? '?'));
    check('Replay vergrößert die Plattform dreimal', (int)($stGrowReplay['grows'] ?? 0) === 3,
        'grows=' . ($stGrowReplay['grows'] ?? '?'));
    check('Replay merkt sich die Serie', (int)($stGrowReplay['max_streak'] ?? 0) === 9,
        'streak=' . ($stGrowReplay['max_streak'] ?? '?'));

    $stDrops = smoke_stack_drops($stSeed, 12, 'medium');
    check('Testfolge baut 12 Blöcke', count($stDrops) === 12);

    // Mindestdauer der Wertung per Backdating erfüllen statt zu warten.
    dbq('UPDATE game_sessions SET started_at = started_at - INTERVAL 30 SECOND WHERE token = ?', [$stToken]);
    $stSubmit = $clientA->api('POST', '/api/submit-score.php', ['token' => $stToken, 'result' => ['drops' => $stDrops]]);
    check('Runde gewertet', ($stSubmit['ok'] ?? false) === true, (string)($stSubmit['error'] ?? ''));
    check('Punkte für den Turm', (int)($stSubmit['points'] ?? 0) > 0, 'points=' . ($stSubmit['points'] ?? 'fehlt'));

    $stScore = db_row(
        'SELECT score_value FROM game_scores
          WHERE user_id = ? AND game_id = (SELECT id FROM games WHERE game_key = "stack")
          ORDER BY id DESC LIMIT 1',
        [$userA]
    );
    check('Blockzahl im Leaderboard', (int)($stScore['score_value'] ?? 0) >= 10, 'score=' . ($stScore['score_value'] ?? 'fehlt'));

    // Perfekt-Fenster hängt am Tempo: mittige Tipps müssen als perfekt zählen.
    $stDetail = json_decode((string)db_val(
        'SELECT detail FROM game_scores
          WHERE user_id = ? AND game_id = (SELECT id FROM games WHERE game_key = "stack")
          ORDER BY id DESC LIMIT 1',
        [$userA]
    ), true) ?: [];
    check('Perfekt-Fenster greift im Replay', (int)($stDetail['perfect'] ?? 0) >= 1, 'perfect=' . ($stDetail['perfect'] ?? 'fehlt'));
    check('Plattform im Detail vergrößert', (int)($stDetail['grows'] ?? 0) >= 3, 'grows=' . ($stDetail['grows'] ?? 'fehlt'));

    $stFlags = (int)db_val(
        'SELECT aux_value FROM game_scores
          WHERE user_id = ? AND game_id = (SELECT id FROM games WHERE game_key = "stack")
          ORDER BY id DESC LIMIT 1',
        [$userA]
    );
    check('Wachstums-Flags in der Wertung', ($stFlags & 8) !== 0 && ($stFlags & 16) !== 0 && ($stFlags & 32) !== 0,
        'flags=' . $stFlags);

    $stAchKeys = array_map(fn($a) => (string)($a['key'] ?? ''), (array)($stSubmit['achievements'] ?? []));
    check('Erfolg „Plattform wächst“ freigeschaltet', in_array('stack_grow', $stAchKeys, true), implode(',', $stAchKeys));
    check('Erfolg „Fünf in Serie“ freigeschaltet', in_array('stack_streak5', $stAchKeys, true), implode(',', $stAchKeys));
    check('Erfolg „Neun in Serie“ freigeschaltet', in_array('stack_streak9', $stAchKeys, true), implode(',', $stAchKeys));

    // Achievement-Boni laufen über denselben Ledger-Helper: je Erfolg genau
    // eine Punkte- und eine XP-Buchung, beide ohne Spielbezug.
    $stAchPointRows = dbq(
        'SELECT COUNT(*) FROM point_transactions WHERE user_id = ? AND reason LIKE ? AND game_id IS NULL',
        [$userA, 'Achievement: % – Bonus']
    )->fetchColumn();
    $stAchXpRows = dbq(
        'SELECT COUNT(*) FROM xp_transactions WHERE user_id = ? AND reason LIKE ? AND game_id IS NULL',
        [$userA, 'Achievement: % – Bonus']
    )->fetchColumn();
    check('Achievement-Bonus je Erfolg einmal gebucht',
        (int)$stAchPointRows >= count($stAchKeys) && (int)$stAchPointRows === (int)$stAchXpRows,
        'punkte=' . $stAchPointRows . ' xp=' . $stAchXpRows . ' erfolge=' . count($stAchKeys));

    // Bestwerte kommen aus game_scores, nicht aus dem localStorage des Geräts.
    $stBPage = $clientB->request('GET', '/games/stack/');
    $stBPageBests = [];
    if (preg_match('/data-bests="([^"]*)"/', $stBPage['body'], $stBPageMatch) === 1) {
        $stBPageBests = json_decode(html_entity_decode($stBPageMatch[1], ENT_QUOTES, 'UTF-8'), true) ?: [];
    }
    check('Stack-Bestwert wird serverseitig auf die Spielseite geliefert',
        (int)($stBPageBests['medium'] ?? -1) === 0,
        'bests=' . json_encode($stBPageBests));

    // Vorher 5 Blöcke gespeichert, jetzt 12 aus demselben deterministischen
    // Seed-Replay: Der Server muss bests erhöhen und personal_best melden.
    $stGameId = (int)db_val('SELECT id FROM games WHERE game_key = "stack"');
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, aux_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "medium", 5, 0, 0, 0, 0, 0, "{}", NOW())',
        [$userB, $stGameId]
    );
    $stBRecordStart = $clientB->api('POST', '/api/stack-start.php', ['difficulty' => 'medium']);
    check('Stack-Start liefert den Server-Bestwert',
        (int)($stBRecordStart['bests']['medium'] ?? -1) === 5,
        json_encode($stBRecordStart['bests'] ?? null));
    $stBRecordToken = (string)($stBRecordStart['token'] ?? '');
    dbq(
        'UPDATE game_sessions SET state_json = ?, started_at = started_at - INTERVAL 30 SECOND WHERE token = ?',
        [json_encode(['seed' => $stSeed]), $stBRecordToken]
    );
    $stBRecordDrops = smoke_stack_drops($stSeed, 12, 'medium');
    $stBRecordSubmit = $clientB->api('POST', '/api/submit-score.php', [
        'token'  => $stBRecordToken,
        'result' => ['drops' => $stBRecordDrops],
    ]);
    check('Neuer Stack-Rekord erhöht bests und meldet personal_best',
        ($stBRecordSubmit['ok'] ?? false) === true
        && ($stBRecordSubmit['personal_best'] ?? false) === true
        && (int)($stBRecordSubmit['bests']['medium'] ?? 0) === 12,
        (string)($stBRecordSubmit['error'] ?? ''));

    // Eine schwächere Folgerunde darf den serverseitigen Bestwert nicht senken.
    $stBLowerStart = $clientB->api('POST', '/api/stack-start.php', ['difficulty' => 'medium']);
    $stBLowerToken = (string)($stBLowerStart['token'] ?? '');
    dbq(
        'UPDATE game_sessions SET state_json = ?, started_at = started_at - INTERVAL 30 SECOND WHERE token = ?',
        [json_encode(['seed' => $stSeed]), $stBLowerToken]
    );
    $stBLowerSubmit = $clientB->api('POST', '/api/submit-score.php', [
        'token'  => $stBLowerToken,
        'result' => ['drops' => smoke_stack_drops($stSeed, 3, 'medium')],
    ]);
    check('Stack-Wertung behält den serverseitigen Bestwert',
        ($stBLowerSubmit['ok'] ?? false) === true
        && (int)($stBLowerSubmit['bests']['medium'] ?? 0) === 12
        && empty($stBLowerSubmit['personal_best']),
        (string)($stBLowerSubmit['error'] ?? ''));

    $stDaily = $clientA->api('POST', '/api/stack-start.php', ['daily' => true]);
    $stDailyToken = (string)($stDaily['token'] ?? '');
    $stDailyAgain = $clientA->api('POST', '/api/stack-start.php', ['daily' => true]);
    check(
        'Daily gestartet und fortsetzbar',
        $stDailyToken !== ''
            && $stDailyToken === ($stDailyAgain['token'] ?? '')
            && (int)($stDaily['seed'] ?? -1) === (int)($stDailyAgain['seed'] ?? -2),
        (string)($stDaily['error'] ?? '')
    );

    // Die Tages-Challenge rotiert die Stufe; Start-API und Session liefern sie.
    $stDailyDrops = smoke_stack_drops((int)($stDaily['seed'] ?? 0), 6, (string)($stDaily['difficulty'] ?? 'medium'));
    dbq('UPDATE game_sessions SET started_at = started_at - INTERVAL 30 SECOND WHERE token = ?', [$stDailyToken]);
    $stDailySubmit = $clientA->api('POST', '/api/submit-score.php', ['token' => $stDailyToken, 'result' => ['drops' => $stDailyDrops]]);
    check('Daily gewertet', ($stDailySubmit['ok'] ?? false) === true, (string)($stDailySubmit['error'] ?? ''));

    $stAttempt = db_row(
        'SELECT finished_at, score_value FROM daily_attempts
          WHERE user_id = ? AND game_key = "stack" AND challenge_date = ?',
        [$userA, daily_today()]
    );
    check('Daily-Versuch abgeschlossen', $stAttempt && $stAttempt['finished_at'] !== null, json_encode($stAttempt));

    $stSecond = $clientA->api('POST', '/api/stack-start.php', ['daily' => true]);
    check('Zweiter Daily-Versuch abgelehnt', ($stSecond['ok'] ?? true) === false, json_encode($stSecond));

    // Dritte Runde mit Wachstum → „Wachstumskur“ (drei Runden)
    $stThird = $clientA->api('POST', '/api/stack-start.php', ['difficulty' => 'medium']);
    $stThirdToken = (string)($stThird['token'] ?? '');
    $stThirdDrops = smoke_stack_drops((int)($stThird['seed'] ?? 0), 9, 'medium');
    dbq('UPDATE game_sessions SET started_at = started_at - INTERVAL 30 SECOND WHERE token = ?', [$stThirdToken]);
    $stThirdSubmit = $clientA->api('POST', '/api/submit-score.php', ['token' => $stThirdToken, 'result' => ['drops' => $stThirdDrops]]);
    $stThirdKeys = array_map(fn($a) => (string)($a['key'] ?? ''), (array)($stThirdSubmit['achievements'] ?? []));
    check('Dritte Wachstumsrunde gewertet', ($stThirdSubmit['ok'] ?? false) === true, (string)($stThirdSubmit['error'] ?? ''));
    check('Erfolg „Wachstumskur“ nach drei Runden', in_array('stack_grow_3', $stThirdKeys, true), implode(',', $stThirdKeys));

    $stGamesPage = $clientA->request('GET', '/games.php')['body'];
    check('Stack Tower in der Spieleübersicht', strpos($stGamesPage, 'Stack Tower') !== false);
    $stPage = $clientA->request('GET', '/games/stack/')['body'];
    check('Spielseite lädt', strpos($stPage, 'stack-canvas') !== false && strpos($stPage, 'stack-perfect') !== false);

    // Cache-Busting: jede Asset-URL muss die Änderungszeit der Datei tragen
    $stAssets = smoke_asset_versions($stPage, APP_ROOT);
    check(
        'Assets tragen ihre Änderungszeit als Version',
        $stAssets['checked'] >= 2 && $stAssets['mismatches'] === [],
        'geprüft=' . $stAssets['checked']
            . ($stAssets['mismatches'] ? ' – ' . implode('; ', array_slice($stAssets['mismatches'], 0, 3)) : '')
    );
    check(
        'Service-Worker-Version stammt aus den Assets',
        $stAssets['meta'] === asset_version() && ctype_digit((string)$stAssets['meta']),
        'meta=' . ($stAssets['meta'] ?? 'fehlt') . ' · erwartet=' . asset_version()
    );

    echo "\nStack: Ergebnis-Hub mit dem X schließen\n";
    $stackClose = smoke_stack_result_close($baseUrl);
    if ($stackClose === null) {
        skip('Stack: X schließt den Ergebnis-Hub', 'kein Chromium gefunden (SMOKE_CHROME setzen)');
    } elseif (isset($stackClose['error'])) {
        check('Stack: X schließt den Ergebnis-Hub', false, (string)$stackClose['error']);
    } else {
        check('Stack: Ergebnis-Hub lässt sich mit dem X schließen',
            !empty($stackClose['hub']['close'])
            && ($stackClose['closed']['open'] ?? true) === false);
        check('Stack: Start und Schwierigkeit sind danach nutzbar',
            empty($stackClose['closed']['startDisabled'])
            && (int)($stackClose['closed']['diffDisabled'] ?? 1) === 0
            && !empty($stackClose['restart']['ok'])
            && !empty($stackClose['running']['disabled'])
            && empty($stackClose['running']['hub']));
    }

    echo "\nSnake: Ergebnis-Hub mit dem X schließen\n";
    $snakeClose = smoke_snake_result_close($baseUrl);
    if ($snakeClose === null) {
        skip('Snake: X schließt den Ergebnis-Hub', 'kein Chromium gefunden (SMOKE_CHROME setzen)');
    } elseif (isset($snakeClose['error'])) {
        check('Snake: X schließt den Ergebnis-Hub', false, (string)$snakeClose['error']);
    } else {
        check('Snake: Ergebnis-Hub lässt sich mit dem X schließen',
            !empty($snakeClose['hub']['close'])
            && ($snakeClose['closed']['open'] ?? true) === false);
        check('Snake: Start und Schwierigkeit sind danach nutzbar',
            empty($snakeClose['closed']['startDisabled'])
            && (int)($snakeClose['closed']['diffDisabled'] ?? 1) === 0
            && !empty($snakeClose['restart']['ok'])
            && !empty($snakeClose['running']['disabled'])
            && empty($snakeClose['running']['hub']));
    }

    echo "\nVollbild-Fallback ohne Element-Vollbild\n";
    $fsChecks = ['stack' => smoke_game_fullscreen_fallback($baseUrl, 'stack')];
    $nativeChecks = ['stack' => smoke_game_fullscreen_native($baseUrl, 'stack')];
    // Flattervogel ist Premium; für die reine Oberflächenprüfung kurz frei.
    $flappyFlags = db_row('SELECT is_premium, unlock_price, unlock_min_level FROM games WHERE game_key = "flappy"');
    if ($flappyFlags) {
        dbq('UPDATE games SET is_premium = 0, unlock_price = 0, unlock_min_level = 1 WHERE game_key = "flappy"');
    }
    try {
        $fsChecks['flappy'] = smoke_game_fullscreen_fallback($baseUrl, 'flappy');
        $nativeChecks['flappy'] = smoke_game_fullscreen_native($baseUrl, 'flappy');
    } finally {
        if ($flappyFlags) {
            dbq(
                'UPDATE games SET is_premium = ?, unlock_price = ?, unlock_min_level = ? WHERE game_key = "flappy"',
                [(int)$flappyFlags['is_premium'], (int)$flappyFlags['unlock_price'], (int)$flappyFlags['unlock_min_level']]
            );
        }
    }

    foreach ($fsChecks as $fsKey => $fsResult) {
        $fsLabel = $fsKey === 'stack' ? 'Stack Tower' : 'Flattervogel';
        if ($fsResult === null) {
            skip($fsLabel . ': Vollbild-Fallback', 'kein Chromium gefunden (SMOKE_CHROME setzen)');
            continue;
        }
        if (isset($fsResult['error'])) {
            check($fsLabel . ': Vollbild-Fallback', false, (string)$fsResult['error']);
            continue;
        }
        $fsEntered = (array)($fsResult['entered'] ?? []);
        $fsExited = (array)($fsResult['exited'] ?? []);
        $fsReentered = (array)($fsResult['reentered'] ?? []);
        $fsEscape = (array)($fsResult['escapeExited'] ?? []);
        check($fsLabel . ': Vollbild-Knopf ist ohne Browser-Vollbild sichtbar',
            !empty($fsEntered['toolbarVisible']) && !empty($fsEntered['exitVisible']));
        check($fsLabel . ': Vollbild füllt den Bildschirm und sperrt den Scroll',
            !empty($fsEntered['entered']) && !empty($fsEntered['fixed']) && !empty($fsEntered['locked'])
            && (int)($fsEntered['width'] ?? -1) === (int)($fsEntered['clientW'] ?? -2)
            && (int)($fsEntered['height'] ?? -1) === (int)($fsEntered['clientH'] ?? -2)
            && (int)($fsResult['scrollY'] ?? -1) === 0);
        $fsHub = (array)($fsResult['hub'] ?? []);
        $fsHubExited = (array)($fsResult['hubExited'] ?? []);
        check($fsLabel . ': Beenden-Knopf bleibt im Ergebnis-Hub erreichbar',
            !empty($fsHub['open']) && !empty($fsHub['hubInStage']) && !empty($fsHub['exitVisible'])
            && !empty($fsHub['exitReachable'])
            && array_key_exists('exitInert', $fsHub) && $fsHub['exitInert'] === false
            && array_key_exists('dialogOverlap', $fsHub) && $fsHub['dialogOverlap'] === false);
        check($fsLabel . ': Beenden-Knopf ist im Ergebnis-Hub per Tastatur erreichbar',
            array_key_exists('modal', $fsHub) && $fsHub['modal'] === null
            && !empty($fsHub['exitFocusable']) && !empty($fsHub['tabReachesExit'])
            && !empty($fsHub['tabWraps']));
        check($fsLabel . ': Beenden-Knopf beendet den Modus trotz Ergebnis-Hub',
            array_key_exists('entered', $fsHubExited) && $fsHubExited['entered'] === false
            && array_key_exists('locked', $fsHubExited) && $fsHubExited['locked'] === false
            && array_key_exists('fixed', $fsHubExited) && $fsHubExited['fixed'] === false);
        check($fsLabel . ': Vollbild-Knopf beendet den Modus',
            array_key_exists('entered', $fsExited) && $fsExited['entered'] === false
            && array_key_exists('locked', $fsExited) && $fsExited['locked'] === false
            && array_key_exists('fixed', $fsExited) && $fsExited['fixed'] === false);
        check($fsLabel . ': Escape beendet den Modus',
            !empty($fsReentered['entered'])
            && array_key_exists('entered', $fsEscape) && $fsEscape['entered'] === false
            && array_key_exists('locked', $fsEscape) && $fsEscape['locked'] === false);
        check($fsLabel . ': Escape beendet den Modus auch mit Ergebnis-Hub',
            !empty($fsResult['escapeHubBefore'])
            && array_key_exists('entered', $fsEscape) && $fsEscape['entered'] === false
            && array_key_exists('locked', $fsEscape) && $fsEscape['locked'] === false);
    }

    echo "\nEchtes Browser-Vollbild mit Ergebnis-Hub\n";
    foreach ($nativeChecks as $fsKey => $nativeResult) {
        $fsLabel = $fsKey === 'stack' ? 'Stack Tower' : 'Flattervogel';
        if ($nativeResult === null) {
            skip($fsLabel . ': echtes Browser-Vollbild', 'kein Chromium gefunden (SMOKE_CHROME setzen)');
            continue;
        }
        if (isset($nativeResult['error'])) {
            check($fsLabel . ': echtes Browser-Vollbild', false, (string)$nativeResult['error']);
            continue;
        }
        $fsNative = (array)($nativeResult['entered'] ?? []);
        $fsNativeHub = (array)($nativeResult['hub'] ?? []);
        $fsNativeExited = (array)($nativeResult['exited'] ?? []);
        check($fsLabel . ': echtes Vollbild startet',
            !empty($fsNative['native']) && !empty($fsNative['entered'])
            && !empty($fsNative['locked']) && !empty($fsNative['exitVisible']));
        check($fsLabel . ': Beenden-Knopf bleibt im echten Vollbild erreichbar',
            !empty($fsNativeHub['open']) && !empty($fsNativeHub['hubInStage'])
            && !empty($fsNativeHub['exitVisible']) && !empty($fsNativeHub['exitReachable'])
            && array_key_exists('exitInert', $fsNativeHub) && $fsNativeHub['exitInert'] === false
            && array_key_exists('dialogOverlap', $fsNativeHub) && $fsNativeHub['dialogOverlap'] === false);
        check($fsLabel . ': Beenden-Knopf ist im echten Vollbild per Tastatur erreichbar',
            array_key_exists('modal', $fsNativeHub) && $fsNativeHub['modal'] === null
            && !empty($fsNativeHub['exitFocusable']) && !empty($fsNativeHub['tabReachesExit'])
            && !empty($fsNativeHub['tabWraps']));
        check($fsLabel . ': Beenden-Knopf beendet das echte Vollbild',
            array_key_exists('native', $fsNativeExited) && $fsNativeExited['native'] === false
            && array_key_exists('entered', $fsNativeExited) && $fsNativeExited['entered'] === false
            && array_key_exists('locked', $fsNativeExited) && $fsNativeExited['locked'] === false);
    }

    echo "\nRangliste: letzte 7 Tage\n";
    $weekSuffix = bin2hex(random_bytes(3));
    // Der niedrigere Name sortiert vor dem höheren: Punkte müssen trotzdem gewinnen.
    $weekHighName = 'sm_' . $weekSuffix . 'wz';
    $weekLowName = 'sm_' . $weekSuffix . 'wa';
    $weekOldName = 'sm_' . $weekSuffix . 'wo';
    $weekTieOneName = 'sm_' . $weekSuffix . 't1';
    $weekTieTwoName = 'sm_' . $weekSuffix . 't2';
    $weekInactiveName = 'sm_' . $weekSuffix . 'wx';
    $weekHigh = $weekLow = $weekOld = $weekTieOne = $weekTieTwo = $weekInactive = 0;
    try {
        $weekHigh = smoke_user($weekHighName);
        $weekLow = smoke_user($weekLowName);
        $weekOld = smoke_user($weekOldName);
        $weekTieOne = smoke_user($weekTieOneName);
        $weekTieTwo = smoke_user($weekTieTwoName);
        $weekInactive = smoke_user($weekInactiveName);

        // Punktebuchungen und Lebenszeit-Punkte bleiben zusammen stimmig.
        $addWeekPoints = function (int $userId, int $points, int $daysAgo): void {
            $daysAgo = max(0, $daysAgo);
            dbq(
                'INSERT INTO point_transactions (user_id, delta, reason, game_id, created_at)
                 VALUES (?, ?, ?, NULL, NOW() - INTERVAL ' . $daysAgo . ' DAY)',
                [$userId, $points, 'Test: Wochenrangliste']
            );
            dbq('UPDATE user_stats SET total_points = total_points + ? WHERE user_id = ?', [$points, $userId]);
        };
        // Zwei Gutschriften: SUM muss 2.500 ergeben, MAX oder AVG nur 1.500/1.250.
        $addWeekPoints($weekHigh, 1500, 6);
        $addWeekPoints($weekHigh, 1000, 2);
        $addWeekPoints($weekLow, 1200, 1);
        // Hohe Lebenszeit-Werte, aber beide Buchungen sind älter als sieben Tage.
        $addWeekPoints($weekHigh, 5000, 9);
        $addWeekPoints($weekOld, 90000, 9);
        // Gleichstand: Beide haben 800 Punkte, die Reihenfolge kommt vom Namen.
        $addWeekPoints($weekTieOne, 800, 1);
        $addWeekPoints($weekTieTwo, 800, 1);
        // Deaktivierte Konten dürfen weder Rangliste noch Profil-Platz verschieben.
        $addWeekPoints($weekInactive, 50000, 1);
        dbq('UPDATE users SET is_active = 0 WHERE id = ?', [$weekInactive]);

        // Kauf: Die negative Buchung darf den Wochenwert nicht senken.
        dbq(
            'INSERT INTO point_transactions (user_id, delta, reason, game_id, created_at)
             VALUES (?, -700, ?, NULL, NOW() - INTERVAL 3 DAY)',
            [$weekHigh, 'Test: Wochenrangliste Kauf']
        );
        dbq('UPDATE user_stats SET points_spent = 700 WHERE user_id = ?', [$weekHigh]);

        $weekGuest = new SmokeClient($baseUrl);
        $weekPage = $weekGuest->request('GET', '/leaderboard.php?board=week');
        $weekHtml = $weekPage['body'];
        check('7-Tage-Rangliste ist öffentlich',
            $weekPage['code'] === 200 && strpos($weekHtml, 'board=week') !== false,
            'HTTP ' . $weekPage['code']);
        check('7-Tage-Rangliste erklärt das Zeitfenster',
            strpos($weekHtml, 'Nur Punkte der letzten 7 Tage') !== false
            && strpos($weekHtml, '>Punkte</th>') !== false);
        check('7-Tage-Rangliste zeigt nur aktuelle Punkte',
            strpos($weekHtml, $weekHighName) !== false
            && strpos($weekHtml, $weekLowName) !== false
            && strpos($weekHtml, $weekOldName) === false);
        $weekHighPos = mb_strpos($weekHtml, $weekHighName);
        $weekLowPos = mb_strpos($weekHtml, $weekLowName);
        check('7-Tage-Rangliste sortiert nach Wochenpunkten',
            $weekHighPos !== false && $weekLowPos !== false && $weekHighPos < $weekLowPos,
            'high=' . ($weekHighPos === false ? 'fehlt' : (string)$weekHighPos)
                . ' low=' . ($weekLowPos === false ? 'fehlt' : (string)$weekLowPos));

        // Zeile des Spielers statt Volltext: der Wert muss zur Person gehören.
        $weekRow = static function (string $html, string $username): string {
            foreach (preg_split('~</tr>~i', $html) ?: [] as $chunk) {
                if (strpos($chunk, $username) !== false) return $chunk;
            }
            return '';
        };
        $weekHighRow = $weekRow($weekHtml, $weekHighName);
        $weekLowRow = $weekRow($weekHtml, $weekLowName);
        check('7-Tage-Rangliste summiert alle Gutschriften',
            $weekHighRow !== '' && strpos($weekHighRow, nf(2500)) !== false,
            'Zeile=' . ($weekHighRow === '' ? 'fehlt' : trim(strip_tags($weekHighRow))));
        check('7-Tage-Rangliste zeigt 1.200 Punkte für den zweiten Spieler',
            $weekLowRow !== '' && strpos($weekLowRow, nf(1200)) !== false,
            'Zeile=' . ($weekLowRow === '' ? 'fehlt' : trim(strip_tags($weekLowRow))));

        $weekClient = new SmokeClient($baseUrl);
        $weekLogin = $weekClient->login($weekHighName, SMOKE_PASSWORD);
        $weekOwnPage = $weekClient->request('GET', '/leaderboard.php?board=week');
        $weekOwn = $weekOwnPage['body'];
        $weekOwnBlock = '';
        if (preg_match('~<div class="lb-own">.*?</div>\s*</div>~s', $weekOwn, $weekOwnMatch)) {
            $weekOwnBlock = $weekOwnMatch[0];
        }
        check('7-Tage-Rangliste zeigt die eigene Position mit Wochenpunkten',
            $weekLogin
            && $weekOwnPage['code'] === 200
            && $weekOwnBlock !== ''
            && strpos($weekOwnBlock, nf(2500)) !== false
            && strpos($weekOwnBlock, nf(7500)) === false
            && strpos($weekOwnBlock, 'in den letzten 7 Tagen') !== false,
            $weekLogin ? 'HTTP ' . $weekOwnPage['code'] : $weekClient->error());

        $weekOldClient = new SmokeClient($baseUrl);
        $weekOldLogin = $weekOldClient->login($weekOldName, SMOKE_PASSWORD);
        $weekOldResult = $weekOldClient->request('GET', '/leaderboard.php?board=week');
        check('7-Tage-Rangliste nutzt keine Lebenszeit-Punkte für den eigenen Platz',
            $weekOldLogin && $weekOldResult['code'] === 200
            && strpos($weekOldResult['body'], 'Deine Position') === false,
            $weekOldLogin ? 'HTTP ' . $weekOldResult['code'] : $weekOldClient->error());

        // Profil: Rang und Wochenpunkte sind öffentlich sichtbar.
        $weekProfilePage = $weekGuest->request('GET', '/profile.php?u=' . urlencode($weekHighName));
        $weekProfileBlock = '';
        if (preg_match('~<div class="profile-week">(.*?)</div>~s', $weekProfilePage['body'], $weekProfileMatch)) {
            $weekProfileBlock = $weekProfileMatch[1];
        }
        check('Profil zeigt Rang und Punkte der letzten 7 Tage',
            $weekProfilePage['code'] === 200
            && $weekProfileBlock !== ''
            && strpos($weekProfileBlock, nf(2500)) !== false
            && strpos($weekProfileBlock, nf(7500)) === false
            && strpos($weekProfileBlock, 'in den letzten 7 Tagen') !== false
            && strpos($weekProfilePage['body'], 'leaderboard.php?board=week') !== false,
            'HTTP ' . $weekProfilePage['code']);

        $weekOldProfile = $weekGuest->request('GET', '/profile.php?u=' . urlencode($weekOldName));
        $weekOldBlock = '';
        if (preg_match('~<div class="profile-week">(.*?)</div>~s', $weekOldProfile['body'], $weekOldProfileMatch)) {
            $weekOldBlock = $weekOldProfileMatch[1];
        }
        check('Profil ohne Wochenpunkte zeigt keinen alten Platz',
            $weekOldProfile['code'] === 200
            && $weekOldBlock !== ''
            && strpos($weekOldBlock, 'Noch keine Punkte') !== false
            && strpos($weekOldBlock, nf(90000)) === false,
            'HTTP ' . $weekOldProfile['code']);

        // Der Result-Hub bietet die Wochenrangliste nach jeder Runde an.
        $weekHubSource = (string)@file_get_contents(APP_ROOT . '/assets/js/game-result.js');
        check('Result-Hub verlinkt die 7-Tage-Rangliste',
            strpos($weekHubSource, 'leaderboard.php?board=week') !== false
            && strpos($weekHubSource, '7-Tage-Rangliste') !== false);

        // Profil und Tabellenzeile müssen denselben Platz zeigen – auch bei
        // Gleichstand und trotz deaktivierter Konten.
        $weekBoardRank = static function (string $html, string $username): ?int {
            foreach (preg_split('~</tr>~i', $html) ?: [] as $chunk) {
                if (strpos($chunk, $username) === false) continue;
                if (preg_match('~<span>#(\d+)</span>~', $chunk, $m) === 1) return (int)$m[1];
            }
            return null;
        };
        $weekProfileRank = static function (string $html): ?int {
            return preg_match('~<div class="profile-week">.*?<strong class="profile-week-rank">#(\d+)</strong>~s', $html, $m) === 1
                ? (int)$m[1] : null;
        };
        $weekHighBoardRank = $weekBoardRank($weekHtml, $weekHighName);
        $weekHighProfileRank = $weekProfileRank($weekProfilePage['body']);
        check('Profil-Platz entspricht der Zeile in der 7-Tage-Rangliste',
            $weekHighBoardRank !== null && $weekHighBoardRank === $weekHighProfileRank,
            'board=' . var_export($weekHighBoardRank, true) . ' profil=' . var_export($weekHighProfileRank, true));

        $weekTieOneProfile = $weekGuest->request('GET', '/profile.php?u=' . urlencode($weekTieOneName));
        $weekTieTwoProfile = $weekGuest->request('GET', '/profile.php?u=' . urlencode($weekTieTwoName));
        $weekTieOneBoard = $weekBoardRank($weekHtml, $weekTieOneName);
        $weekTieTwoBoard = $weekBoardRank($weekHtml, $weekTieTwoName);
        $weekTieOneRank = $weekProfileRank($weekTieOneProfile['body']);
        $weekTieTwoRank = $weekProfileRank($weekTieTwoProfile['body']);
        check('Gleichstand: Profil zeigt den Platz aus der Rangliste',
            $weekTieOneBoard !== null && $weekTieOneRank !== null
            && $weekTieTwoBoard !== null && $weekTieTwoRank !== null
            && $weekTieOneBoard === $weekTieOneRank
            && $weekTieTwoBoard === $weekTieTwoRank,
            'A board=' . var_export($weekTieOneBoard, true) . ' profil=' . var_export($weekTieOneRank, true)
                . ' · B board=' . var_export($weekTieTwoBoard, true) . ' profil=' . var_export($weekTieTwoRank, true));
        check('Gleichstand sortiert in der 7-Tage-Rangliste nach Namen',
            $weekTieOneBoard !== null && $weekTieTwoBoard !== null
            && ($weekTieOneBoard < $weekTieTwoBoard) === (strcmp($weekTieOneName, $weekTieTwoName) < 0));
        check('7-Tage-Rangliste und Profilplatz ignorieren deaktivierte Konten',
            strpos($weekHtml, $weekInactiveName) === false
            && $weekHighBoardRank !== null && $weekHighBoardRank === $weekHighProfileRank);
    } finally {
        foreach ([$weekHigh, $weekLow, $weekOld, $weekTieOne, $weekTieTwo, $weekInactive] as $weekId) {
            if ($weekId > 0) dbq('DELETE FROM users WHERE id = ?', [$weekId]);
        }
    }

    echo "\nStartseite: Installationsbanner auf 390 px\n";
    $heroBanner = smoke_hero_install_banner($baseUrl);
    if ($heroBanner === null) {
        skip('Installationsbanner und Hero-Karte auf 390 px', 'kein Chromium gefunden (SMOKE_CHROME setzen)');
    } elseif (isset($heroBanner['error'])) {
        check('Installationsbanner und Hero-Karte auf 390 px', false, (string)$heroBanner['error']);
    } else {
        check('Installationsbanner bleibt bei offenem Cookie-Hinweis von der Hero-Karte frei',
            (int)($heroBanner['cookieOverlapPx'] ?? -1) === 0,
            'Überlappung=' . ($heroBanner['cookieOverlapPx'] ?? '?') . ' px');
        check('Installationsbanner überlappt die Hero-Karte auf 390 px nicht',
            !empty($heroBanner['bannerVisible']) && (int)($heroBanner['overlapPx'] ?? -1) === 0,
            'sichtbar=' . (!empty($heroBanner['bannerVisible']) ? 'ja' : 'nein')
                . ' · Überlappung=' . ($heroBanner['overlapPx'] ?? '?') . ' px');
    }

    echo "\nBestwerte 2048 / Block Blast\n";

    // 2048: Bestwert kommt aus game_scores, nicht aus localStorage.
    $g2PageBefore = $clientB->request('GET', '/games/2048/')['body'];
    $g2BestBefore = preg_match('/data-best="([^"]*)"/', $g2PageBefore, $g2BestMatch) === 1
        ? (int)$g2BestMatch[1] : -1;
    check('2048-Bestwert wird serverseitig auf die Spielseite geliefert', $g2BestBefore === 0, 'best=' . $g2BestBefore);

    $g2GameId = (int)db_val('SELECT id FROM games WHERE game_key = "g2048"');
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, aux_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "easy", 2, 2, 0, 0, 0, 0, "{}", NOW())',
        [$userB, $g2GameId]
    );
    // Der Server spielt Seed + Zugfolge nach. Erwartungswerte kommen deshalb
    // aus derselben Replay-Logik wie beim Server; Seed 42 vermeidet den
    // Grenzwert 0 als Testeingabe.
    $g2Seed = 42;
    $g2Moves = [0, 1];
    [$g2RecordScore, $g2RecordMaxTile] = replay2048($g2Seed, $g2Moves);
    check('2048-Testreplay liefert einen neuen Rekordwert',
        $g2RecordScore > 2 && $g2RecordMaxTile >= 4,
        'score=' . $g2RecordScore . ' max=' . $g2RecordMaxTile);
    $g2Start = $clientB->api('POST', '/api/start-game.php', ['game_key' => 'g2048', 'difficulty' => 'easy']);
    $g2Token = (string)($g2Start['token'] ?? '');
    dbq('UPDATE game_sessions SET started_at = started_at - INTERVAL 10 SECOND WHERE token = ?', [$g2Token]);
    $g2Submit = $clientB->api('POST', '/api/submit-score.php', [
        'token'  => $g2Token,
        'result' => [
            'score'            => $g2RecordScore,
            'max_tile'         => $g2RecordMaxTile,
            'duration_seconds' => 5,
            'seed'             => $g2Seed,
            'moves'            => $g2Moves,
        ],
    ]);
    check('Neuer 2048-Rekord erhöht best und meldet personal_best',
        ($g2Submit['ok'] ?? false) === true
        && ($g2Submit['personal_best'] ?? false) === true
        && (int)($g2Submit['best'] ?? 0) === $g2RecordScore,
        (string)($g2Submit['error'] ?? json_encode($g2Submit)));

    $g2LowerSeed = 2;
    $g2LowerMoves = [0];
    [$g2LowerScore, $g2LowerMaxTile] = replay2048($g2LowerSeed, $g2LowerMoves);
    check('2048-Testreplay für den kleineren Wert bleibt unter dem Rekord',
        $g2LowerScore < $g2RecordScore,
        'score=' . $g2LowerScore . ' rekord=' . $g2RecordScore);
    $g2LowerStart = $clientB->api('POST', '/api/start-game.php', ['game_key' => 'g2048', 'difficulty' => 'easy']);
    $g2LowerToken = (string)($g2LowerStart['token'] ?? '');
    dbq('UPDATE game_sessions SET started_at = started_at - INTERVAL 10 SECOND WHERE token = ?', [$g2LowerToken]);
    $g2LowerSubmit = $clientB->api('POST', '/api/submit-score.php', [
        'token'  => $g2LowerToken,
        'result' => [
            'score'            => $g2LowerScore,
            'max_tile'         => $g2LowerMaxTile,
            'duration_seconds' => 5,
            'seed'             => $g2LowerSeed,
            'moves'            => $g2LowerMoves,
        ],
    ]);
    check('2048-Wertung behält den serverseitigen Bestwert',
        ($g2LowerSubmit['ok'] ?? false) === true
        && (int)($g2LowerSubmit['best'] ?? 0) === $g2RecordScore
        && empty($g2LowerSubmit['personal_best']),
        (string)($g2LowerSubmit['error'] ?? json_encode($g2LowerSubmit)));
    $g2PageAfter = $clientB->request('GET', '/games/2048/')['body'];
    $g2BestAfter = preg_match('/data-best="([^"]*)"/', $g2PageAfter, $g2BestAfterMatch) === 1
        ? (int)$g2BestAfterMatch[1] : -1;
    check('2048-Seite zeigt den Server-Bestwert nach dem Rekord', $g2BestAfter === $g2RecordScore, 'best=' . $g2BestAfter);

    // Block Blast: Score und Bestwert stammen aus dem Serverzustand.
    $bbPageBefore = $clientB->request('GET', '/games/block-blast/')['body'];
    $bbBestBefore = preg_match('/data-best="([^"]*)"/', $bbPageBefore, $bbBestMatch) === 1
        ? (int)$bbBestMatch[1] : -1;
    check('Block-Blast-Bestwert wird serverseitig auf die Spielseite geliefert', $bbBestBefore === 0, 'best=' . $bbBestBefore);

    $bbGameId = (int)db_val('SELECT id FROM games WHERE game_key = "blockblast"');
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, aux_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "medium", 50, 0, 0, 0, 0, 0, "{}", NOW())',
        [$userB, $bbGameId]
    );
    $bbStart = $clientB->api('POST', '/api/start-game.php', ['game_key' => 'blockblast', 'difficulty' => 'medium']);
    $bbToken = (string)($bbStart['token'] ?? '');
    $bbState = [
        'board' => array_fill(0, 64, null),
        'score' => 100,
        'lines' => 2,
        'pieces' => 1,
        'max_clear' => 2,
        'status' => 'active',
        'game_over' => false,
    ];
    dbq(
        'UPDATE game_sessions SET state_json = ?, started_at = started_at - INTERVAL 10 SECOND WHERE token = ?',
        [json_encode($bbState, JSON_UNESCAPED_UNICODE), $bbToken]
    );
    $bbSubmit = $clientB->api('POST', '/api/submit-score.php', ['token' => $bbToken, 'result' => []]);
    check('Neuer Block-Blast-Rekord erhöht best und meldet personal_best',
        ($bbSubmit['ok'] ?? false) === true
        && ($bbSubmit['personal_best'] ?? false) === true
        && (int)($bbSubmit['best'] ?? 0) === 100,
        (string)($bbSubmit['error'] ?? ''));

    $bbLowerStart = $clientB->api('POST', '/api/start-game.php', ['game_key' => 'blockblast', 'difficulty' => 'medium']);
    $bbLowerToken = (string)($bbLowerStart['token'] ?? '');
    $bbLowerState = [
        'board' => array_fill(0, 64, null),
        'score' => 20,
        'lines' => 0,
        'pieces' => 1,
        'max_clear' => 0,
        'status' => 'active',
        'game_over' => false,
    ];
    dbq(
        'UPDATE game_sessions SET state_json = ?, started_at = started_at - INTERVAL 10 SECOND WHERE token = ?',
        [json_encode($bbLowerState, JSON_UNESCAPED_UNICODE), $bbLowerToken]
    );
    $bbLowerSubmit = $clientB->api('POST', '/api/submit-score.php', ['token' => $bbLowerToken, 'result' => []]);
    check('Block-Blast-Wertung behält den serverseitigen Bestwert',
        ($bbLowerSubmit['ok'] ?? false) === true
        && (int)($bbLowerSubmit['best'] ?? 0) === 100
        && empty($bbLowerSubmit['personal_best']),
        (string)($bbLowerSubmit['error'] ?? ''));
    $bbPageAfter = $clientB->request('GET', '/games/block-blast/')['body'];
    $bbBestAfter = preg_match('/data-best="([^"]*)"/', $bbPageAfter, $bbBestAfterMatch) === 1
        ? (int)$bbBestAfterMatch[1] : -1;
    check('Block-Blast-Seite zeigt den Server-Bestwert nach dem Rekord', $bbBestAfter === 100, 'best=' . $bbBestAfter);

    // Die vorherigen Prüfungen setzen den Server-Bestwert für 2048 und 100
    // für Block Blast.
    $bestBrowser = smoke_best_localstorage($baseUrl, APP_ROOT, $userB, $g2RecordScore, 100);
    if ($bestBrowser === null) {
        skip('2048 zeigt im Browser den Server-Bestwert', 'kein Chromium gefunden (SMOKE_CHROME setzen)');
        skip('Block Blast zeigt im Browser den Server-Bestwert', 'kein Chromium gefunden (SMOKE_CHROME setzen)');
    } else {
        $bestActual = $bestBrowser['actual'] ?? [];
        $bestLocal = $bestBrowser['local'] ?? [];
        $bestErrors = $bestBrowser['errors'] ?? [];
        check('2048 zeigt im Browser den Server-Bestwert',
            ($bestActual['g2048'] ?? null) === (string)$g2RecordScore
            && ($bestLocal['g2048'] ?? null) === '999999',
            $bestErrors['g2048'] ?? json_encode($bestBrowser));
        check('Block Blast zeigt im Browser den Server-Bestwert',
            ($bestActual['blockblast'] ?? null) === '100'
            && ($bestLocal['blockblast'] ?? null) === '999999',
            $bestErrors['blockblast'] ?? json_encode($bestBrowser));
    }

    echo "\nBlock Blast: mobiler Drag\n";
    $bbDrag = smoke_blockblast_drag($baseUrl, APP_ROOT);
    if ($bbDrag === null) {
        skip('Block Blast: mobiler Drag trifft den berührten Anker', 'kein Chromium gefunden (SMOKE_CHROME setzen)');
        skip('Block Blast: Geist und Abwurf folgen dem schwebenden Block', 'kein Chromium gefunden (SMOKE_CHROME setzen)');
    } elseif (isset($bbDrag['error'])) {
        check('Block Blast: mobiler Drag trifft den berührten Anker', false, (string)$bbDrag['error']);
        check('Block Blast: Geist und Abwurf folgen dem schwebenden Block', false, (string)$bbDrag['error']);
    } else {
        $bbDragActual = $bbDrag['actual'] ?? [];
        $bbDragExpected = $bbDrag['expected'] ?? [];
        check('Block Blast: mobiler Drag trifft den berührten Anker',
            ($bbDragActual['startOk'] ?? false) === true
            && ($bbDragActual['anchorOk'] ?? false) === true
            && ($bbDragActual['ghost'] ?? []) === ($bbDragExpected['ghost'] ?? []),
            json_encode($bbDrag));
        check('Block Blast: Geist und Abwurf folgen dem schwebenden Block',
            ($bbDragActual['aligned'] ?? false) === true
            && ($bbDragActual['fingerAbove'] ?? false) === true
            && ($bbDragActual['fingerVisible'] ?? false) === true
            && ($bbDragActual['placed'] ?? []) === ($bbDragExpected['placed'] ?? [])
            && ($bbDragActual['floatingAfter'] ?? true) === false
            && ($bbDragActual['ghostAfter'] ?? 1) === 0
            && ($bbDragActual['boardStable'] ?? false) === true,
            json_encode($bbDrag));
    }

    echo "\nBlock Blast: echter Touch über CDP\n";
    $bbTouch = smoke_blockblast_touch($baseUrl);
    if ($bbTouch === null) {
        $bbMissing = 'kein Chromium gefunden (SMOKE_CHROME setzen)';
        if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
            // In CI darf der echte Touch-Pfad nicht stillschweigend ausfallen.
            check('Block Blast: echter Touch hält den Zeiger gefangen', false, $bbMissing);
            check('Block Blast: touch-action:none verhindert Scrollen beim Touch-Drag', false, $bbMissing);
            check('Block Blast: echter Touch setzt den Block am Anker ab', false, $bbMissing);
            check('Block Blast: Brett und Blockleiste sind auf dem kurzen Handy gleichzeitig sichtbar', false, $bbMissing);
        } else {
            skip('Block Blast: echter Touch hält den Zeiger gefangen', $bbMissing);
            skip('Block Blast: touch-action:none verhindert Scrollen beim Touch-Drag', $bbMissing);
            skip('Block Blast: echter Touch setzt den Block am Anker ab', $bbMissing);
            skip('Block Blast: Brett und Blockleiste sind auf dem kurzen Handy gleichzeitig sichtbar', $bbMissing);
        }
    } elseif (isset($bbTouch['error'])) {
        check('Block Blast: echter Touch hält den Zeiger gefangen', false, (string)$bbTouch['error']);
        check('Block Blast: touch-action:none verhindert Scrollen beim Touch-Drag', false, (string)$bbTouch['error']);
        check('Block Blast: echter Touch setzt den Block am Anker ab', false, (string)$bbTouch['error']);
        check('Block Blast: Brett und Blockleiste sind auf dem kurzen Handy gleichzeitig sichtbar', false, (string)$bbTouch['error']);
    } else {
        $bbTouchActual = $bbTouch['actual'] ?? [];
        check('Block Blast: echter Touch hält den Zeiger gefangen',
            ($bbTouchActual['startOk'] ?? false) === true
            && ($bbTouchActual['captureDown'] ?? false) === true
            && ($bbTouchActual['captureMoves'] ?? false) === true
            && ($bbTouchActual['captureUp'] ?? false) === true,
            json_encode($bbTouch));
        check('Block Blast: touch-action:none verhindert Scrollen beim Touch-Drag',
            ($bbTouchActual['slotTouchAction'] ?? '') === 'none'
            && ($bbTouchActual['miniTouchAction'] ?? '') === 'none'
            && ($bbTouchActual['scrollSetupOk'] ?? false) === true
            && ($bbTouchActual['scrollStable'] ?? false) === true
            && ($bbTouchActual['viewportOk'] ?? false) === true,
            json_encode($bbTouch));
        check('Block Blast: echter Touch setzt den Block am Anker ab',
            ($bbTouchActual['anchorOk'] ?? false) === true
            && ($bbTouchActual['aligned'] ?? false) === true
            && ($bbTouchActual['ghostOk'] ?? false) === true
            && ($bbTouchActual['placedOk'] ?? false) === true
            && ($bbTouchActual['fingerAbove'] ?? false) === true
            && ($bbTouchActual['fingerVisible'] ?? false) === true
            && ($bbTouchActual['floatingAfter'] ?? true) === false
            && ($bbTouchActual['ghostAfter'] ?? 1) === 0,
            json_encode($bbTouch));
        check('Block Blast: Brett und Blockleiste sind auf dem kurzen Handy gleichzeitig sichtbar',
            ($bbTouchActual['trayFixed'] ?? false) === true
            && ($bbTouchActual['bothVisible'] ?? false) === true
            && ($bbTouchActual['entryOk'] ?? false) === true
            && ($bbTouchActual['viewportOk'] ?? false) === true,
            json_encode($bbTouch));
    }

    echo "\nBlock Blast: Querformat und 320 px Breite\n";
    $bbCompact = smoke_blockblast_compact_layout($baseUrl);
    if ($bbCompact === null) {
        $bbCompactMissing = 'kein Chromium gefunden (SMOKE_CHROME setzen)';
        if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
            check('Block Blast: Querformat hält Brett und kompakte Leiste mit hohem und breitem Stein sichtbar', false, $bbCompactMissing);
            check('Block Blast: 320 px Breite hält hohen und breiten Stein in der festen Leiste', false, $bbCompactMissing);
        } else {
            skip('Block Blast: Querformat hält Brett und kompakte Leiste mit hohem und breitem Stein sichtbar', $bbCompactMissing);
            skip('Block Blast: 320 px Breite hält hohen und breiten Stein in der festen Leiste', $bbCompactMissing);
        }
    } elseif (isset($bbCompact['error'])) {
        check('Block Blast: Querformat hält Brett und kompakte Leiste mit hohem und breitem Stein sichtbar', false, (string)$bbCompact['error']);
        check('Block Blast: 320 px Breite hält hohen und breiten Stein in der festen Leiste', false, (string)$bbCompact['error']);
    } else {
        check('Block Blast: Querformat hält Brett und kompakte Leiste mit hohem und breitem Stein sichtbar',
            ($bbCompact['landscapeOk'] ?? false) === true,
            json_encode($bbCompact));
        check('Block Blast: 320 px Breite hält hohen und breiten Stein in der festen Leiste',
            ($bbCompact['narrowOk'] ?? false) === true,
            json_encode($bbCompact));
    }

    echo "\nGleiswerk: echter Pointer und Tap\n";
    $ctUi = smoke_connect_tracks_ui($baseUrl);
    if ($ctUi === null) {
        $ctMissing = 'kein Chromium gefunden (SMOKE_CHROME setzen)';
        if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
            check('Gleiswerk: Drag löst das gebogene Gäste-Rätsel', false, $ctMissing);
            check('Gleiswerk: schnelles Tippen löst das gebogene Gäste-Rätsel', false, $ctMissing);
        } else {
            skip('Gleiswerk: Drag löst das gebogene Gäste-Rätsel', $ctMissing);
            skip('Gleiswerk: schnelles Tippen löst das gebogene Gäste-Rätsel', $ctMissing);
        }
    } elseif (isset($ctUi['error'])) {
        check('Gleiswerk: Drag löst das gebogene Gäste-Rätsel', false, (string)$ctUi['error']);
        check('Gleiswerk: schnelles Tippen löst das gebogene Gäste-Rätsel', false, (string)$ctUi['error']);
    } else {
        check('Gleiswerk: Drag löst das gebogene Gäste-Rätsel',
            (int)($ctUi['drag']['solved'] ?? 0) >= 1, json_encode($ctUi));
        check('Gleiswerk: schnelles Tippen löst das gebogene Gäste-Rätsel',
            (int)($ctUi['tap']['solved'] ?? 0) >= 1, json_encode($ctUi));
    }

    echo "\nGleiswerk: zweiter Abschluss im Browser\n";
    $ctDup = smoke_connect_tracks_duplicate($baseUrl);
    if ($ctDup === null) {
        skip('Gleiswerk: zweiter Abschluss zeigt denselben Endstand',
            'kein Chromium gefunden (SMOKE_CHROME setzen)');
    } elseif (isset($ctDup['error'])) {
        check('Gleiswerk: zweiter Abschluss zeigt denselben Endstand', false, (string)$ctDup['error']);
    } else {
        check('Gleiswerk: zweiter Abschluss zeigt denselben Endstand',
            ($ctDup['equal'] ?? false) === true, json_encode($ctDup));
    }

    echo "\nGleiswerk: Daily-Abschluss im Browser\n";
    $ctDailyDup = smoke_connect_tracks_duplicate($baseUrl, true);
    if ($ctDailyDup === null) {
        skip('Gleiswerk: Daily-Wiederholung zeigt denselben Endstand',
            'kein Chromium gefunden (SMOKE_CHROME setzen)');
    } elseif (isset($ctDailyDup['error'])) {
        check('Gleiswerk: Daily-Wiederholung zeigt denselben Endstand', false, (string)$ctDailyDup['error']);
    } else {
        check('Gleiswerk: Daily-Wiederholung zeigt denselben Endstand',
            ($ctDailyDup['equal'] ?? false) === true, json_encode($ctDailyDup));
        $ctDailyStats = (array)($ctDailyDup['first']['stats'] ?? []);
        $ctDailyTimeRows = array_values(array_filter($ctDailyStats, function ($stat) {
            return is_array($stat) && in_array((string)($stat['label'] ?? ''), ['Zeit', 'Tageswert'], true);
        }));
        check('Gleiswerk: Daily-Ergebnis zeigt genau einen Tageswert',
            count($ctDailyTimeRows) === 1 && (string)($ctDailyTimeRows[0]['label'] ?? '') === 'Tageswert',
            json_encode($ctDailyStats));
    }

    echo "\nGleiswerk: Daily-Ablehnung im Browser\n";
    $ctDailyRejected = smoke_connect_tracks_duplicate($baseUrl, true, true);
    if ($ctDailyRejected === null) {
        skip('Gleiswerk: unplausible Daily zeigt Ergebnisdialog mit normaler Runde',
            'kein Chromium gefunden (SMOKE_CHROME setzen)');
    } elseif (isset($ctDailyRejected['error'])) {
        check('Gleiswerk: unplausible Daily zeigt Ergebnisdialog mit normaler Runde', false, (string)$ctDailyRejected['error']);
    } else {
        $ctRejectedActions = (array)($ctDailyRejected['extra']['actions'] ?? []);
        check('Gleiswerk: unplausible Daily zeigt Ergebnisdialog mit normaler Runde',
            ($ctDailyRejected['ui']['title'] ?? '') === 'Tages-Challenge nicht gewertet'
            && str_contains((string)($ctDailyRejected['extra']['note'] ?? ''), 'zu schnelles Rätsel')
            && ($ctDailyRejected['extra']['hasClose'] ?? true) === false
            && in_array('Normale Runde', $ctRejectedActions, true)
            && in_array('Spieleübersicht', $ctRejectedActions, true)
            && ($ctDailyRejected['session_status'] ?? '') === 'active'
            && ($ctDailyRejected['attempt']['finished_at'] ?? null) === null
            && (int)($ctDailyRejected['scores'] ?? -1) === 0
            && (int)($ctDailyRejected['stats']['total_points'] ?? -1) === 0
            && (int)($ctDailyRejected['stats']['total_xp'] ?? -1) === 0,
            json_encode($ctDailyRejected));
    }

    echo "\nGleiswerk: echter Drei-Rätsel-Daily-Durchlauf\n";
    $ctRealDaily = smoke_connect_tracks_daily($baseUrl);
    if ($ctRealDaily === null) {
        $ctRealMissing = 'kein Chromium gefunden (SMOKE_CHROME setzen)';
        if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
            check('Gleiswerk: Drei-Rätsel-Daily über die Oberfläche gelöst', false, $ctRealMissing);
            check('Gleiswerk: echter Daily-Doppelabschluss zeigt denselben Endstand', false, $ctRealMissing);
            check('Gleiswerk: echter Daily-Doppelabschluss zeigt genau einen Tageswert', false, $ctRealMissing);
        } else {
            skip('Gleiswerk: Drei-Rätsel-Daily über die Oberfläche gelöst', $ctRealMissing);
            skip('Gleiswerk: echter Daily-Doppelabschluss zeigt denselben Endstand', $ctRealMissing);
            skip('Gleiswerk: echter Daily-Doppelabschluss zeigt genau einen Tageswert', $ctRealMissing);
        }
    } elseif (isset($ctRealDaily['error'])) {
        check('Gleiswerk: Drei-Rätsel-Daily über die Oberfläche gelöst', false, (string)$ctRealDaily['error']);
        check('Gleiswerk: echter Daily-Doppelabschluss zeigt denselben Endstand', false, (string)$ctRealDaily['error']);
        check('Gleiswerk: echter Daily-Doppelabschluss zeigt genau einen Tageswert', false, (string)$ctRealDaily['error']);
    } else {
        $ctRealSizes = (array)($ctRealDaily['sizes'] ?? []);
        $ctRealStats = [];
        foreach ((array)($ctRealDaily['first']['stats'] ?? []) as $stat) {
            if (is_array($stat)) {
                $ctRealStats[(string)($stat['label'] ?? '')] = (string)($stat['value'] ?? '');
            }
        }
        check('Gleiswerk: Drei-Rätsel-Daily über die Oberfläche gelöst',
            ($ctRealDaily['solved'] ?? 0) === 3
            && ($ctRealDaily['solved_ui'] ?? []) === [1, 2, 3]
            && count($ctRealDaily['puzzle_ids'] ?? []) === 3
            && count($ctRealSizes) === 3 && min($ctRealSizes) >= 4 && max($ctRealSizes) <= 12
            && ($ctRealDaily['attempt']['finished_at'] ?? null) !== null
            && (int)($ctRealDaily['attempt']['points'] ?? 0) > 0
            && (int)($ctRealDaily['score']['score_value'] ?? 0) === 3
            && ($ctRealDaily['session']['status'] ?? '') === 'finished',
            json_encode($ctRealDaily));
        check('Gleiswerk: echter Daily-Doppelabschluss zeigt denselben Endstand',
            ($ctRealDaily['equal'] ?? false) === true
            && (string)($ctRealDaily['first']['title'] ?? '') === 'Tages-Challenge abgeschlossen'
            && ($ctRealStats['Rätsel'] ?? '') === '3 / 3'
            && ($ctRealStats['Fehler'] ?? '') === '0'
            && ($ctRealDaily['no_double_credit'] ?? false) === true,
            json_encode($ctRealDaily));
        check('Gleiswerk: echter Daily-Doppelabschluss zeigt genau einen Tageswert',
            ($ctRealDaily['one_daily_stat'] ?? false) === true
            && ($ctRealDaily['first_time'] ?? '') !== ''
            && is_int($ctRealDaily['first_time_seconds'] ?? null)
            && (int)$ctRealDaily['first_time_seconds'] === (int)($ctRealDaily['attempt']['score_value'] ?? -1)
            && (int)($ctRealDaily['attempt']['points'] ?? 0) > 0
            && (int)($ctRealDaily['score']['points_earned'] ?? 0) > 0,
            json_encode($ctRealDaily));
    }

    echo "\nSudoku nicht mehr in der Daily\n";
    $sdA = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'sudoku', 'daily' => true]);
    check('Sudoku-Daily wird abgelehnt', ($sdA['ok'] ?? true) === false
        && (int)($sdA['__status'] ?? 0) === 400
        && str_contains((string)($sdA['error'] ?? ''), 'keine Tages-Challenge'), json_encode($sdA));

    $sdPage = $clientA->request('GET', '/daily.php')['body'];
    check('Daily-Übersicht führt Sudoku nicht', strpos($sdPage, 'daily.php?game=sudoku') === false);

    $sdRedirect = $clientA->request('GET', '/daily.php?game=sudoku');
    check('Daily-Adresse für Sudoku führt zur Spielseite',
        (int)$sdRedirect['code'] === 200
        && str_contains($sdRedirect['body'], 'gp-sudoku')
        && !str_contains($sdRedirect['body'], 'Tägliche Challenge – '));

    $sdApi = $clientA->api('GET', '/api/daily.php');
    check('Daily-API führt Sudoku nicht',
        !in_array('sudoku', array_column((array)($sdApi['games'] ?? []), 'game_key'), true));

    $sdDash = $clientA->request('GET', '/dashboard.php')['body'];
    check('Dashboard zeigt keine Sudoku-Daily',
        strpos($sdDash, 'Tägliche Challenges') !== false
        && strpos($sdDash, 'daily.php?game=sudoku') === false
        && strpos($sdDash, 'games/sudoku/?daily=1') === false);

    echo "\nMinesweeper-Niederlage (API)\n";
    $msStart = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'minesweeper', 'difficulty' => 'easy']);
    $msToken = (string)($msStart['token'] ?? '');
    $msMap = is_array($msStart['minesweeper']['mine_map'] ?? null) ? $msStart['minesweeper']['mine_map'] : [];
    $msMine = array_search(1, array_map('intval', $msMap), true);
    check('Minesweeper-Runde gestartet', $msToken !== '' && $msMine !== false, (string)($msStart['error'] ?? ''));
    if ($msToken !== '' && $msMine !== false) {
        dbq('UPDATE game_sessions SET started_at = started_at - INTERVAL 7 SECOND WHERE token = ?', [$msToken]);
        $msFast = $clientA->api('POST', '/api/submit-score.php', [
            'token' => $msToken,
            'result' => ['revealed' => [(int)$msMine], 'flags' => []],
        ]);
        check('Minesweeper-Niederlage vor 10 s wird abgelehnt',
            ($msFast['ok'] ?? true) === false
            && (int)($msFast['__status'] ?? 0) === 422
            && str_contains((string)($msFast['error'] ?? ''), 'zu schnell'),
            json_encode($msFast, JSON_UNESCAPED_UNICODE));
        dbq('UPDATE game_sessions SET started_at = NOW() - INTERVAL 12 SECOND WHERE token = ?', [$msToken]);
        $msSubmit = $clientA->api('POST', '/api/submit-score.php', [
            'token' => $msToken,
            'result' => ['revealed' => [(int)$msMine], 'flags' => []],
        ]);
        check('Minesweeper-Niederlage gibt 5 Trostpunkte und 3 XP', ($msSubmit['ok'] ?? false) === true
            && ($msSubmit['won'] ?? null) === false
            && (int)($msSubmit['points'] ?? 0) === 5
            && (int)($msSubmit['xp'] ?? 0) === 3
            && (int)($msSubmit['bests']['easy'] ?? -1) === 0,
            json_encode($msSubmit, JSON_UNESCAPED_UNICODE));
        $msRow = db_row(
            'SELECT gs.won, gs.points_earned, gs.xp_earned
               FROM game_scores gs JOIN games g ON g.id = gs.game_id
              WHERE gs.user_id = ? AND g.game_key = "minesweeper"
              ORDER BY gs.id DESC LIMIT 1',
            [$userA]
        );
        check('Minesweeper-Niederlage wird als won=0 gespeichert',
            $msRow !== null && (int)$msRow['won'] === 0
            && (int)$msRow['points_earned'] === 5 && (int)$msRow['xp_earned'] === 3,
            json_encode($msRow));
    }

    echo "\nDaily Vier gewinnt: Fortsetzen\n";
    $cfStart = microtime(true);
    $cf = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'connect-four', 'daily' => true]);
    $cfToken = (string)($cf['token'] ?? '');
    check('Daily Vier gewinnt gestartet', $cfToken !== '', (string)($cf['error'] ?? ''));

    $cfMove = $clientA->api('POST', '/api/connect-four-move.php', ['token' => $cfToken, 'column' => 3]);
    check('Zug im Tagesversuch erlaubt', ($cfMove['ok'] ?? false) === true, (string)($cfMove['error'] ?? ''));

    $cfSession = db_row('SELECT * FROM game_sessions WHERE token = ?', [$cfToken]);
    $cfState = json_decode((string)($cfSession['state_json'] ?? ''), true) ?: [];
    check('Tagesmarke bleibt im Spielzustand', ($cfState['daily'] ?? '') === daily_today(),
        'daily=' . ($cfState['daily'] ?? 'fehlt'));

    // Alter Fehlerzustand: Session abgerechnet, Versuch offen, Marke verloren.
    dbq('UPDATE game_sessions SET status = "finished", finished_at = NOW(), state_json = ? WHERE token = ?',
        [json_encode(['board' => $cfState['board'] ?? [], 'status' => 'finished']), $cfToken]);

    // Anzeige: schon abgerechnet → direkt als gewertet, ohne die Daten zu ändern.
    $cfDash = $clientA->request('GET', '/dashboard.php')['body'];
    check('Dashboard zeigt den Versuch als gewertet',
        strpos($cfDash, 'games/connect-four/?daily=1') === false
        && strpos($cfDash, 'daily.php?game=connect-four') !== false);
    $cfDailyPage = $clientA->request('GET', '/daily.php?game=connect-four')['body'];
    check('Daily-Seite zeigt gewertet statt "Versuch läuft"',
        strpos($cfDailyPage, 'Versuch läuft') === false && strpos($cfDailyPage, 'Gewertet') !== false);
    check('Anzeige verändert den Versuch nicht',
        db_val('SELECT finished_at FROM daily_attempts
                 WHERE user_id = ? AND game_key = "connect-four" AND challenge_date = ?', [$userA, daily_today()]) === null);

    $cfClose = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'connect-four', 'daily' => true]);
    check('Gewerteter Versuch wird nicht erneut gestartet', ($cfClose['ok'] ?? true) === false, json_encode($cfClose));

    $cfAttempt = db_row('SELECT finished_at, session_id FROM daily_attempts
                          WHERE user_id = ? AND game_key = "connect-four" AND challenge_date = ?', [$userA, daily_today()]);
    check('Versuch gilt als abgeschlossen', $cfAttempt && $cfAttempt['finished_at'] !== null, 'finished_at=null');
    check('Kein zweiter Lauf angelegt', $cfAttempt && (int)$cfAttempt['session_id'] === (int)$cfSession['id'],
        'session_id=' . ($cfAttempt['session_id'] ?? '?'));

    $cfPage = $clientA->request('GET', '/daily.php?game=connect-four')['body'];
    check('Daily-Seite zeigt keinen laufenden Versuch', strpos($cfPage, 'Versuch läuft') === false);

    echo "\nQuests\n";
    $questName = 'sm_' . $suffix . 'q';
    $userQ = smoke_user($questName);
    $activeDefs = quest_active_definitions();
    check(
        'Vier Tages- und vier Wochenziele',
        count(array_filter($activeDefs, fn($d) => $d['scope'] === 'daily')) === 4
        && count(array_filter($activeDefs, fn($d) => $d['scope'] === 'weekly')) === 4
    );
    check('Aktive Quest-Schlüssel eindeutig',
        count(array_unique(array_column($activeDefs, 'key'))) === count($activeDefs));
    check('Login-Geschenk ist Teil der Tagesziele', in_array('d_login', array_column($activeDefs, 'key'), true));

    $overview = quest_overview($userQ);
    check('Übersicht liefert alle acht Quests', count($overview['daily']) === 4 && count($overview['weekly']) === 4);
    $loginGift = null;
    foreach ($overview['daily'] as $item) {
        if ($item['key'] === 'd_login') {
            $loginGift = $item;
            break;
        }
    }
    check('Login-Geschenk ist sofort erledigt',
        $loginGift !== null && $loginGift['done'] === true && $loginGift['progress'] === 1,
        $loginGift ? json_encode($loginGift) : 'fehlt');

    $questClient = new SmokeClient($baseUrl);
    check('Quest-Testkonto angemeldet', $questClient->login($questName, SMOKE_PASSWORD));
    $beforePoints = (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$userQ]);
    $beforeXp     = (int)db_val('SELECT total_xp FROM user_stats WHERE user_id = ?', [$userQ]);
    $claimPage = $questClient->request('POST', '/dashboard.php', [
        'csrf_token' => $questClient->csrf,
        'action'     => 'claim_quest',
        'quest'      => 'd_login',
    ]);
    check('Login-Geschenk per HTTP abgeholt',
        str_contains($claimPage['body'], 'Tägliches Geschenk')
        && str_contains($claimPage['body'], 'abgeholt: +10 Punkte, +15 XP'),
        'HTTP ' . $claimPage['code']);
    $afterPoints = (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$userQ]);
    $afterXp     = (int)db_val('SELECT total_xp FROM user_stats WHERE user_id = ?', [$userQ]);
    check('Login-Geschenk zahlt 10 Punkte', $afterPoints - $beforePoints === 10,
        "{$beforePoints} → {$afterPoints}");
    check('Login-Geschenk zahlt 15 XP', $afterXp - $beforeXp === 15,
        "{$beforeXp} → {$afterXp}");
    check('Login-Geschenk steht im Punkte-Ledger',
        (int)db_val(
            'SELECT COUNT(*) FROM point_transactions WHERE user_id = ? AND reason = ? AND game_id IS NULL',
            [$userQ, 'Quest: Tägliches Geschenk']
        ) === 1);
    check('Punkte-Historie entspricht total_points − points_spent',
        (int)db_val('SELECT COALESCE(SUM(delta), 0) FROM point_transactions WHERE user_id = ?', [$userQ])
            === (int)db_val('SELECT total_points - points_spent FROM user_stats WHERE user_id = ?', [$userQ]));

    $again = quest_claim($userQ, 'd_login');
    check('Doppeltes Login-Geschenk verweigert',
        ($again['ok'] ?? true) === false && ($again['already'] ?? false) === true);
    check('Keine zweite Login-Gutschrift',
        (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$userQ]) === $afterPoints);

    $activeKeys = array_column(quest_active_definitions('daily'), 'key');
    $inactiveKey = null;
    foreach (quest_definitions() as $def) {
        if ($def['scope'] === 'daily' && empty($def['fixed']) && !in_array($def['key'], $activeKeys, true)) {
            $inactiveKey = $def['key'];
            break;
        }
    }
    check('Ein heute inaktives Tagesziel ist vorhanden', $inactiveKey !== null);
    if ($inactiveKey !== null) {
        $inactive = quest_claim($userQ, $inactiveKey);
        check('Inaktives Tagesziel wird abgelehnt',
            ($inactive['ok'] ?? true) === false && ($inactive['code'] ?? '') === 'inactive',
            json_encode($inactive));
    }

    $questPage = $clientA->request('GET', '/dashboard.php')['body'];
    check('Dashboard zeigt die Quest-Karte', str_contains($questPage, 'id="quests"') && str_contains($questPage, '>Quests<'));
    check('Navigation zeigt den Tagesziel-Zähler', preg_match('~class="nav-quest[^"]*"[^>]*>.*?\d/4~su', $questPage) === 1);
    check('Startseite ist nur noch über das Logo verlinkt',
        preg_match('~>\s*Home\s*</a>~u', $questPage) === 0
        && preg_match(
            '~<a\b(?=[^>]*\bhref="[^"]*index\.php")(?=[^>]*\bclass="[^"]*\bbrand\b)(?=[^>]*\baria-label="NEXUS Arcade – zur Startseite")[^>]*>~u',
            $questPage
        ) === 1);
    check('Dashboard listet acht Quests', substr_count($questPage, 'class="quest-item') === 8,
        'gefunden=' . substr_count($questPage, 'class="quest-item'));
    check('Login-Geschenk zeigt keine Serie', !str_contains($questPage, 'quest-gift-streak'));
    check('Dashboard zeigt das Login-Geschenk',
        str_contains($questPage, 'Tägliches Geschenk') && str_contains($questPage, 'is-gift'));
    check('Dashboard erklärt die wechselnden Ziele',
        str_contains($questPage, 'drei wechselnde Ziele'));

    // Profil und Dashboard teilen dieselbe Bilanz-Karte: Siege, Niederlagen und
    // Unentschieden stehen zusammen in einer Karte statt in drei Einzelkarten.
    check('Dashboard zeigt Siege, Niederlagen und Unentschieden',
        str_contains($questPage, '<span class="scoreline-label">Siege</span>')
        && preg_match('~\d+ S / \d+ N / \d+ U~u', $questPage) === 1,
        'Scoreline=' . substr_count($questPage, 'scoreline-item'));
    // Tageslimit: Dashboard und eigenes Profil zeigen denselben Stand.
    $capPattern = '~<strong>[\d.]+</strong> von [\d.]+ Punkten heute gezählt~u';
    check('Dashboard zeigt das Tageslimit mit Tagesstand, Rest und Reset',
        preg_match($capPattern, $questPage) === 1
        && str_contains($questPage, 'Punkte noch frei')
        && str_contains($questPage, 'Zurücksetzen um Mitternacht'),
        'Tagesstand=' . (preg_match($capPattern, $questPage) === 1 ? 'ja' : 'nein'));
    $profilePage = $clientA->request('GET', '/profile.php')['body'];
    check('Eigenes Profil zeigt dasselbe Tageslimit',
        preg_match($capPattern, $profilePage) === 1
        && str_contains($profilePage, 'Zurücksetzen um Mitternacht'),
        'Tagesstand=' . (preg_match($capPattern, $profilePage) === 1 ? 'ja' : 'nein'));
    check('Profil zeigt dieselbe Sieg-Niederlage-Bilanz',
        str_contains($profilePage, '<span class="scoreline-label">Siege</span>')
        && preg_match('~\d+ S / \d+ N / \d+ U~u', $profilePage) === 1,
        'Scoreline=' . substr_count($profilePage, 'scoreline-item'));
    check('Profil bietet Editor und Einstellungen an',
        str_contains($profilePage, 'id="profile-edit-open"')
        && str_contains($profilePage, 'id="profile-edit"')
        && str_contains($profilePage, 'settings.php'));
    $settingsPage = $clientA->request('GET', '/settings.php')['body'];
    check('Einstellungen bündeln Konto, Passwort und Newsletter',
        str_contains($settingsPage, 'id="username"')
        && str_contains($settingsPage, 'id="email"')
        && str_contains($settingsPage, 'id="newsletter"')
        && str_contains($settingsPage, 'Passwort ändern'),
        'Länge=' . strlen($settingsPage));

    echo "\nEinstellungen: Konto-Aktionen\n";
    $settingsPost = function (array $fields) use ($clientA): array {
        return $clientA->request('POST', '/settings.php', $fields + [
            'csrf_token' => $clientA->csrf,
        ]);
    };

    check('Einstellungen enthalten die Spiele-Sektion',
        str_contains($settingsPage, 'id="spiele"')
        && str_contains($settingsPage, 'name="game_autostart" value="0"')
        && str_contains($settingsPage, 'Startverhalten speichern'));

    $gameManual = $settingsPost(['action' => 'game_start', 'game_autostart' => '0']);
    check('Manueller Spielstart wird gespeichert',
        str_contains($gameManual['body'], 'Spiele warten jetzt auf den Klick')
        && (int)db_val('SELECT game_autostart FROM users WHERE id = ?', [$userA]) === 0);
    $cardStart = strpos($gameManual['body'], 'id="spiele"');
    $cardEnd = strpos($gameManual['body'], 'Startverhalten speichern');
    $cardHtml = ($cardStart !== false && $cardEnd !== false && $cardEnd > $cardStart)
        ? substr($gameManual['body'], $cardStart, $cardEnd - $cardStart) : '';
    check('Spiele-Flash steht sichtbar in der Spiele-Karte',
        str_contains($cardHtml, 'Spiele warten jetzt auf den Klick')
        && str_contains($cardHtml, 'alert-success'));
    $manualSettings = $clientA->request('GET', '/settings.php')['body'];
    check('Flash erscheint nach dem Neuladen nicht erneut',
        !str_contains($manualSettings, 'Spiele warten jetzt auf den Klick'));
    check('Manueller Spielstart ist ausgewählt',
        preg_match('~name="game_autostart" value="0"\s+checked~', $manualSettings) === 1);

    $manualSudoku = $clientA->request('GET', '/games/sudoku/')['body'];
    check('Sudoku zeigt Gate und Manuell-Flag',
        str_contains($manualSudoku, 'data-game-start-gate')
        && str_contains($manualSudoku, '"autostart":false'));
    $manualDaily = $clientA->request('GET', '/games/blockfill/?daily=1')['body'];
    check('Tages-Challenge zeigt das Gate', str_contains($manualDaily, 'data-game-start-gate'));

    $gateGames = ['sudoku', '2048', 'block-blast', 'blockfill', 'labyrinth', 'meowdoku',
                  'connect-tracks', 'chess', 'connect-four', 'reversi', 'tic-tac-toe'];
    $missingGate = [];
    foreach ($gateGames as $gateGame) {
        $index = APP_ROOT . '/games/' . $gateGame . '/index.php';
        if (!is_file($index) || !str_contains((string)file_get_contents($index), 'game_start_gate()')) {
            $missingGate[] = $gateGame;
        }
    }
    check('Alle automatisch startenden Spiele haben ein Gate', $missingGate === [],
        'Fehlt: ' . implode(', ', $missingGate));

    $bossAutoStart = [];
    foreach (['flappy', 'snake', 'stack'] as $directGame) {
        $source = (string)file_get_contents(APP_ROOT . '/games/' . $directGame . '/game.js');
        if (preg_match('/if \(bossStart\) startRun\(\);/', $source) === 1) $bossAutoStart[] = $directGame;
    }
    check('Direktspiele starten Boss-Runden nicht automatisch', $bossAutoStart === [],
        'Startet noch: ' . implode(', ', $bossAutoStart));

    $gameAuto = $settingsPost(['action' => 'game_start', 'game_autostart' => '1']);
    check('Automatischer Spielstart wird gespeichert',
        str_contains($gameAuto['body'], 'Spiele starten Runden jetzt automatisch')
        && (int)db_val('SELECT game_autostart FROM users WHERE id = ?', [$userA]) === 1);
    $autoSudoku = $clientA->request('GET', '/games/sudoku/')['body'];
    check('Automatik meldet autostart=true', str_contains($autoSudoku, '"autostart":true'));

    $csrfBackup = $clientA->csrf;
    $clientA->csrf = '';
    $clientA->request('POST', '/settings.php', ['action' => 'game_start', 'game_autostart' => '0']);
    $clientA->csrf = $csrfBackup;
    check('Spielstart-POST ohne CSRF abgelehnt',
        (int)db_val('SELECT game_autostart FROM users WHERE id = ?', [$userA]) === 1);

    $guestSudoku = (new SmokeClient($baseUrl))->request('GET', '/games/sudoku/')['body'];
    check('Gast behält Automatik ohne Konto-Flag',
        !str_contains($guestSudoku, 'id="platform-user"')
        && str_contains($guestSudoku, 'data-game-start-gate'));

    echo "\nEinstellungen: Spiele-Standard und pro Spiel\n";
    check('Spiele-Karte zeigt Schnellstart und Animationen',
        str_contains($settingsPage, 'name="game_quick_start"')
        && str_contains($settingsPage, 'name="game_reduce_motion"')
        && str_contains($settingsPage, 'Spiele-Standard speichern'));

    $defaultsSaved = $settingsPost([
        'action' => 'game_defaults',
        'game_quick_start' => '1',
        'game_reduce_motion' => '1',
    ]);
    check('Spiele-Standard wird gespeichert',
        str_contains($defaultsSaved['body'], 'Standardeinstellungen gespeichert')
        && (int)db_val('SELECT game_quick_start FROM users WHERE id = ?', [$userA]) === 1
        && (int)db_val('SELECT game_reduce_motion FROM users WHERE id = ?', [$userA]) === 1);
    $defaultsPage = $clientA->request('GET', '/settings.php')['body'];
    check('Gespeicherter Spiele-Standard ist ausgewählt',
        preg_match('~name="game_quick_start" value="1"\s+checked~', $defaultsPage) === 1
        && preg_match('~name="game_reduce_motion" value="1"\s+checked~', $defaultsPage) === 1);

    $reducedSudoku = $clientA->request('GET', '/games/sudoku/')['body'];
    check('Spielseite übernimmt reduzierte Animationen serverseitig',
        str_contains($reducedSudoku, 'data-game-key="sudoku"')
        && str_contains($reducedSudoku, 'class="reduce-motion"')
        && str_contains($reducedSudoku, '"gameSettings":{"defaults":{"quick_start":true,"reduce_motion":true}'));
    check('Spielseite enthält das gemeinsame Einstellungsmenü',
        str_contains($reducedSudoku, 'data-game-settings')
        && str_contains($reducedSudoku, 'data-game-setting="quick_start"')
        && str_contains($reducedSudoku, 'data-game-setting="reduce_motion"'));

    $setOverride = $clientA->api('POST', '/api/game-settings.php', [
        'game_key' => 'sudoku',
        'quick_start' => true,
    ]);
    check('Spiel-Ausnahme wird per API gespeichert',
        !empty($setOverride['ok'])
        && !empty($setOverride['effective']['quick_start'])
        && (int)db_val('SELECT quick_start FROM user_game_settings WHERE user_id = ? AND game_key = "sudoku"', [$userA]) === 1);
    $overrideSudoku = $clientA->request('GET', '/games/sudoku/')['body'];
    check('Spielseite meldet die Ausnahme im Header',
        str_contains($overrideSudoku, '"overrides":{"sudoku":{"quick_start":true'));

    $resetOverride = $clientA->api('POST', '/api/game-settings.php', [
        'game_key' => 'sudoku',
        'quick_start' => null,
    ]);
    check('Zurücksetzen erbt wieder den globalen Standard',
        !empty($resetOverride['ok'])
        && !empty($resetOverride['effective']['quick_start'])
        && (int)db_val('SELECT COUNT(*) FROM user_game_settings WHERE user_id = ? AND game_key = "sudoku"', [$userA]) === 0);

    $badGameSetting = $clientA->api('POST', '/api/game-settings.php', [
        'game_key' => 'gibt-es-nicht',
        'quick_start' => true,
    ]);
    check('Unbekanntes Spiel wird abgelehnt', empty($badGameSetting['ok']));

    $csrfBackup2 = $clientA->csrf;
    $clientA->csrf = '';
    $noCsrfSetting = $clientA->api('POST', '/api/game-settings.php', [
        'game_key' => 'sudoku',
        'quick_start' => true,
    ]);
    $clientA->csrf = $csrfBackup2;
    check('Spiel-Einstellung ohne CSRF abgelehnt', empty($noCsrfSetting['ok']));

    $guestSetting = (new SmokeClient($baseUrl))->api('POST', '/api/game-settings.php', [
        'game_key' => 'sudoku',
        'quick_start' => true,
    ]);
    check('Gast kann keine Konto-Einstellung speichern', empty($guestSetting['ok']));

    $missingSettings = [];
    foreach (glob(APP_ROOT . '/games/*/index.php') ?: [] as $indexFile) {
        $source = (string)file_get_contents($indexFile);
        if (!str_contains($source, 'game_tools_bar(')) {
            $missingSettings[] = basename(dirname($indexFile));
        }
    }
    check('Alle Spielseiten haben das Einstellungsmenü', $missingSettings === [],
        'Fehlt: ' . implode(', ', $missingSettings));

    $settingsReset = $settingsPost(['action' => 'game_defaults']);
    check('Spiele-Standard lässt sich wieder ausschalten',
        !empty($settingsReset['code'])
        && (int)db_val('SELECT game_quick_start FROM users WHERE id = ?', [$userA]) === 0
        && (int)db_val('SELECT game_reduce_motion FROM users WHERE id = ?', [$userA]) === 0);

    $wrongPassword = $settingsPost([
        'action'               => 'password',
        'current_password'     => 'Falsch123!',
        'new_password'         => 'SmokeNeu123!',
        'new_password_confirm' => 'SmokeNeu123!',
    ]);
    check('Passwortänderung mit falschem Passwort abgelehnt',
        str_contains($wrongPassword['body'], 'Das aktuelle Passwort ist falsch.'));
    check('Passwort bleibt bei falscher Eingabe unverändert',
        password_verify(SMOKE_PASSWORD, (string)db_val('SELECT password_hash FROM users WHERE id = ?', [$userA])));

    $passwordMismatch = $settingsPost([
        'action'               => 'password',
        'current_password'     => SMOKE_PASSWORD,
        'new_password'         => 'SmokeNeu123!',
        'new_password_confirm' => 'SmokeAnders123!',
    ]);
    check('Passwortänderung mit abweichender Wiederholung abgelehnt',
        str_contains($passwordMismatch['body'], 'Die neuen Passwörter stimmen nicht überein.')
        && password_verify(SMOKE_PASSWORD, (string)db_val('SELECT password_hash FROM users WHERE id = ?', [$userA])));

    $passwordTooShort = $settingsPost([
        'action'               => 'password',
        'current_password'     => SMOKE_PASSWORD,
        'new_password'         => 'Kurz123',
        'new_password_confirm' => 'Kurz123',
    ]);
    check('Zu kurzes Passwort abgelehnt',
        str_contains($passwordTooShort['body'], 'Das neue Passwort muss mindestens 8 Zeichen lang sein.')
        && password_verify(SMOKE_PASSWORD, (string)db_val('SELECT password_hash FROM users WHERE id = ?', [$userA])));

    $newPassword = 'SmokeNeu123!';
    $passwordChanged = $settingsPost([
        'action'               => 'password',
        'current_password'     => SMOKE_PASSWORD,
        'new_password'         => $newPassword,
        'new_password_confirm' => $newPassword,
    ]);
    check('Passwortänderung über die Einstellungen bestätigt',
        str_contains($passwordChanged['body'], 'Passwort erfolgreich geändert.'));
    check('Neues Passwort wird gespeichert',
        password_verify($newPassword, (string)db_val('SELECT password_hash FROM users WHERE id = ?', [$userA])));

    $passwordRestored = $settingsPost([
        'action'               => 'password',
        'current_password'     => $newPassword,
        'new_password'         => SMOKE_PASSWORD,
        'new_password_confirm' => SMOKE_PASSWORD,
    ]);
    check('Passwort lässt sich wieder zurücksetzen',
        str_contains($passwordRestored['body'], 'Passwort erfolgreich geändert.')
        && password_verify(SMOKE_PASSWORD, (string)db_val('SELECT password_hash FROM users WHERE id = ?', [$userA])));

    $subscribed = $settingsPost(['action' => 'newsletter']);
    check('Newsletter-Anmeldung startet das Double-Opt-in',
        str_contains($subscribed['body'], 'Fast geschafft')
        && str_contains($subscribed['body'], $nameA . '@example.invalid'));
    check('Newsletter-Anmeldung wartet auf Bestätigung',
        db_val('SELECT status FROM newsletter_subscribers WHERE user_id = ?', [$userA]) === 'pending');

    $pendingSettings = $clientA->request('GET', '/settings.php')['body'];
    check('Einstellungen zeigen die wartende Bestätigung',
        str_contains($pendingSettings, 'Wartet auf Bestätigung')
        && str_contains($pendingSettings, 'Bestätigungsmail erneut senden'));

    $unsubscribed = $settingsPost(['action' => 'newsletter', 'newsletter_action' => 'unsubscribe']);
    check('Newsletter-Abmeldung über die Einstellungen bestätigt',
        str_contains($unsubscribed['body'], 'Du hast den Newsletter abbestellt.'));
    check('Abgemeldetes Abo behält keine E-Mail-Adresse',
        db_val('SELECT status FROM newsletter_subscribers WHERE user_id = ?', [$userA]) === 'unsubscribed'
        && (string)db_val('SELECT email FROM newsletter_subscribers WHERE user_id = ?', [$userA]) === '');

    $resubscribed = $settingsPost(['action' => 'newsletter']);
    check('Erneute Newsletter-Anmeldung nach Abmeldung möglich',
        str_contains($resubscribed['body'], 'Fast geschafft')
        && db_val('SELECT status FROM newsletter_subscribers WHERE user_id = ?', [$userA]) === 'pending');

    $newEmail = $nameA . '@example.org';
    $emailWrongPassword = $settingsPost([
        'action'           => 'email',
        'new_email'        => $newEmail,
        'current_password' => 'Falsch123!',
    ]);
    check('E-Mail-Änderung mit falschem Passwort abgelehnt',
        str_contains($emailWrongPassword['body'], 'Das aktuelle Passwort ist falsch.'));
    check('E-Mail und Abo bleiben bei falschem Passwort unverändert',
        db_val('SELECT email FROM users WHERE id = ?', [$userA]) === $nameA . '@example.invalid'
        && db_val('SELECT status FROM newsletter_subscribers WHERE user_id = ?', [$userA]) === 'pending');

    $emailInvalid = $settingsPost([
        'action'           => 'email',
        'new_email'        => 'keine-mail',
        'current_password' => SMOKE_PASSWORD,
    ]);
    check('Ungültige E-Mail-Adresse abgelehnt',
        str_contains($emailInvalid['body'], 'Bitte gib eine gültige E-Mail-Adresse ein.')
        && db_val('SELECT email FROM users WHERE id = ?', [$userA]) === $nameA . '@example.invalid');

    $emailTaken = $settingsPost([
        'action'           => 'email',
        'new_email'        => $nameB . '@example.invalid',
        'current_password' => SMOKE_PASSWORD,
    ]);
    check('Bereits vergebene E-Mail-Adresse abgelehnt',
        str_contains($emailTaken['body'], 'Diese E-Mail-Adresse wird bereits verwendet.')
        && db_val('SELECT email FROM users WHERE id = ?', [$userA]) === $nameA . '@example.invalid'
        && db_val('SELECT status FROM newsletter_subscribers WHERE user_id = ?', [$userA]) === 'pending');

    $emailChanged = $settingsPost([
        'action'           => 'email',
        'new_email'        => $newEmail,
        'current_password' => SMOKE_PASSWORD,
    ]);
    check('E-Mail-Adresse über die Einstellungen geändert',
        str_contains($emailChanged['body'], 'E-Mail-Adresse geändert.')
        && db_val('SELECT email FROM users WHERE id = ?', [$userA]) === $newEmail);
    check('E-Mail-Änderung beendet das Newsletter-Abo',
        str_contains($emailChanged['body'], 'Dein Newsletter-Abo wurde beendet')
        && db_val('SELECT status FROM newsletter_subscribers WHERE user_id = ?', [$userA]) === 'unsubscribed'
        && (string)db_val('SELECT email FROM newsletter_subscribers WHERE user_id = ?', [$userA]) === '');

    echo "\nSpiele-Bibliothek\n";
    $gamesPage = $clientA->request('GET', '/games.php')['body'];
    preg_match_all('~data-plays="(\d+)"~', $gamesPage, $playsMatch);
    $plays = array_map('intval', $playsMatch[1] ?? []);
    $playsSorted = $plays;
    rsort($playsSorted);
    check('Spiele nach Beliebtheit sortiert', count($plays) > 1 && $plays === $playsSorted,
        'folge=' . implode(',', array_slice($plays, 0, 6)));
    check('Umschalter auf Kategorie vorhanden', str_contains($gamesPage, 'data-sort="category"'));
    check('Kategorie-Filter weiterhin vorhanden', str_contains($gamesPage, 'id="games-chips"')
        && str_contains($gamesPage, 'data-cat="Puzzle"'));

    echo "\nLabyrinth: Serverlevel beim Start\n";
    $mazeStart = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'maze', 'difficulty' => 'easy']);
    $mazeLevels = $mazeStart['maze']['levels'] ?? [];
    check('Maze-Runde gestartet', ($mazeStart['ok'] ?? false) === true && ($mazeStart['token'] ?? '') !== '',
        (string)($mazeStart['error'] ?? ''));
    check('Server liefert 15 Level', count($mazeLevels) === 15, 'levels=' . count($mazeLevels));
    check('Level enthalten Wände und Startfeld',
        is_array($mazeLevels[0] ?? null)
        && strlen((string)($mazeLevels[0]['walls'] ?? '')) === 49
        && (($mazeLevels[0]['walls'][(int)($mazeLevels[0]['start'] ?? -1)] ?? '1') === '0'));

    // Ende-zu-Ende: dieselben Zugfolgen, die der Client aufzeichnet,
    // einreichen. Zwei Level prüfen auch die Mehrfach-Level-Wertung.
    $mazeToken = (string)($mazeStart['token'] ?? '');
    $mazeSeed = (int)($mazeStart['maze']['seed'] ?? 0);
    $mazeRoute = maze_solve_route($mazeLevels[0] ?? []);
    $mazeRoute2 = maze_solve_route($mazeLevels[1] ?? []);
    check('Testlöser findet Zugfolgen für zwei Level',
        is_array($mazeRoute) && count($mazeRoute) > 0
        && is_array($mazeRoute2) && count($mazeRoute2) > 0,
        'route1=' . (is_array($mazeRoute) ? count($mazeRoute) : 'null')
        . ', route2=' . (is_array($mazeRoute2) ? count($mazeRoute2) : 'null'));

    if ($mazeToken !== '' && $mazeSeed > 0 && is_array($mazeRoute) && is_array($mazeRoute2)) {
        // Der Client startet beim Fortsetzen mit demselben Seed neu, behält
        // aber das alte Session-Token. Genau diesen Pfad hier nachbilden.
        $mazeResume = $clientA->api('POST', '/api/start-game.php', [
            'game_key'  => 'maze',
            'difficulty' => 'easy',
            'seed'      => $mazeSeed,
        ]);
        check('Fortsetzen liefert dieselben Level',
            ($mazeResume['ok'] ?? false) === true
            && (($mazeResume['maze']['levels'][0]['walls'] ?? '') === ($mazeLevels[0]['walls'] ?? '')),
            (string)($mazeResume['error'] ?? ''));

        // Serverdauer erfüllen, ohne den Test künstlich zu verlangsamen.
        dbq('UPDATE game_sessions SET started_at = started_at - INTERVAL 30 SECOND WHERE token = ?', [$mazeToken]);
        $mazeSubmit = $clientA->api('POST', '/api/submit-score.php', [
            'token'  => $mazeToken,
            'result' => [
                'routes' => [$mazeRoute, $mazeRoute2],
                // Absichtlich gefälschte Aggregate: Der Server muss sie ignorieren.
                'levels' => 15,
                'stars'  => 45,
                'perfect_levels' => 15,
            ],
        ]);
        check('Eingeloggte Labyrinth-Runde gewertet', ($mazeSubmit['ok'] ?? false) === true,
            (string)($mazeSubmit['error'] ?? ''));
        check('Gültige Zugfolge bringt Punkte', (int)($mazeSubmit['points'] ?? 0) > 0,
            'points=' . ($mazeSubmit['points'] ?? 'fehlt'));

        $mazeScore = db_row(
            'SELECT score_value, detail FROM game_scores
              WHERE user_id = ? AND game_id = (SELECT id FROM games WHERE game_key = "maze")
              ORDER BY id DESC LIMIT 1',
            [$userA]
        );
        $mazeDetail = json_decode((string)($mazeScore['detail'] ?? ''), true) ?: [];
        check('Score zählt nur die zwei geprüften Level', (int)($mazeScore['score_value'] ?? 0) === 2,
            'score_value=' . ($mazeScore['score_value'] ?? 'fehlt'));
        check('Score ist serverseitig verifiziert', ($mazeDetail['verified'] ?? '') === 'server',
            'verified=' . ($mazeDetail['verified'] ?? 'fehlt'));
        check('Session ist abgeschlossen',
            db_val('SELECT status FROM game_sessions WHERE token = ?', [$mazeToken]) === 'finished');
    }

    echo "\nLabyrinth: Gast-Fortsetzen im Browser\n";
    $mazeBrowser = smoke_maze_guest_resume($baseUrl, APP_ROOT);
    if ($mazeBrowser === null) {
        skip('Gast-Fortsetzen im Browser', 'kein Chromium gefunden (SMOKE_CHROME setzen)');
    } elseif (isset($mazeBrowser['error'])) {
        check('Gast-Fortsetzen im Browser', false, (string)$mazeBrowser['error']);
    } else {
        $mazeExpected = $mazeBrowser['expected'] ?? [];
        $mazeActual = $mazeBrowser['actual'] ?? [];
        check('Gast-Fortsetzen lädt den Spielstand', ($mazeBrowser['ok'] ?? false) === true,
            json_encode($mazeBrowser));
        check('Bemaltes Brett bleibt nach Reload erhalten',
            (int)($mazeActual['painted'] ?? -1) === (int)($mazeExpected['painted'] ?? -2)
            && (int)($mazeActual['savePainted'] ?? -1) === (int)($mazeExpected['painted'] ?? -2),
            'ist=' . ($mazeActual['painted'] ?? '?') . ', gespeichert=' . ($mazeActual['savePainted'] ?? '?'));
        check('Züge und 15 Gastlevel bleiben erhalten',
            (int)($mazeActual['moves'] ?? 0) === 7 && (int)($mazeActual['levels'] ?? 0) === 15,
            json_encode($mazeActual));
        $mazeWalls = (string)($mazeExpected['walls'] ?? '');
        check('Levelwände, Startfeld und Brett überleben den Reload',
            $mazeWalls !== ''
            && (string)($mazeActual['walls'] ?? '') === $mazeWalls
            && (string)($mazeActual['savedWalls'] ?? '') === $mazeWalls
            && (string)($mazeActual['savedLevelWalls'] ?? '') === $mazeWalls
            && (int)($mazeActual['n'] ?? 0) === (int)($mazeExpected['n'] ?? -1)
            && (int)($mazeActual['start'] ?? -1) === (int)($mazeExpected['start'] ?? -2),
            'erwartet=' . $mazeWalls . ' · Brett=' . ($mazeActual['walls'] ?? '?')
                . ' · gespeichert=' . ($mazeActual['savedWalls'] ?? '?')
                . ' · Level=' . ($mazeActual['savedLevelWalls'] ?? '?'));
    }

    echo "\nDirektlinks auf laufende 1v1-Partien\n";
    $matchDirect = smoke_match_direct($baseUrl);
    if ($matchDirect === null) {
        skip('Direktlinks auf 1v1-Partien starten keine KI-Runde',
            'kein Chromium gefunden (SMOKE_CHROME setzen)');
    } elseif (isset($matchDirect['error'])) {
        check('Direktlinks auf 1v1-Partien starten keine KI-Runde', false, (string)$matchDirect['error']);
    } else {
        $controlPage = $matchDirect['controlPage'] ?? [];
        check('Netzmitschnitt sieht den normalen Rundenstart', (int)($matchDirect['control'] ?? 0) > 0,
            'start-game-Anfragen=' . (int)($matchDirect['control'] ?? 0)
            . ' · Mitschnitt=' . json_encode($controlPage['net'] ?? null)
            . ' · Gast=' . json_encode($controlPage['guest'] ?? null)
            . ' · Gate=' . json_encode($controlPage['gate'] ?? null));
        foreach (['chess', 'connect-four', 'reversi', 'tic-tac-toe'] as $matchGame) {
            $entry = $matchDirect['direct'][$matchGame] ?? [];
            check('1v1-Direktlink startet keine KI-Runde (' . $matchGame . ')',
                ($entry['start'] ?? null) === [],
                'Anfragen: ' . implode(', ', (array)($entry['start'] ?? [])));
            check('1v1-Direktlink zeigt das Start-Gate (' . $matchGame . ')',
                ($entry['gate'] ?? false) === true);
        }

        $guest = $matchDirect['guest'] ?? [];
        check('Gast erkennt ?daily=1 nicht als Tages-Challenge',
            ($guest['guest'] ?? null) === true
            && ($guest['banner'] ?? true) === false
            && ($guest['hud'] ?? '') !== 'Tages-Challenge',
            json_encode(['gast' => $guest['guest'] ?? null, 'banner' => $guest['banner'] ?? null,
                'hud' => $guest['hud'] ?? null]));
        check('Gast startet ohne Start-Gate eine normale Runde',
            ($guest['gate'] ?? true) === false && (int)($guest['filled'] ?? 0) > 0,
            'gate=' . json_encode($guest['gate'] ?? null) . ' · Steine=' . (int)($guest['filled'] ?? 0));
        check('Gast öffnet keine Spielsession', ($guest['start'] ?? null) === [],
            implode(', ', (array)($guest['start'] ?? [])));
    }

    echo "\nMindestpunkt bei ausgeschöpftem Tageslimit\n";
    dbq('INSERT INTO point_transactions (user_id, delta, reason, created_at)
         VALUES (?, ?, "Smoke-Test: Tageslimit", NOW())', [$userB, POINTS_DAILY_CAP]);
    $capped = smoke_wordle_round($clientB);
    check('Runde trotz Tageslimit gewertet', ($capped['ok'] ?? false) === true, (string)($capped['error'] ?? ''));
    check('Genau ein Mindestpunkt', (int)($capped['points'] ?? 0) === 1, 'points=' . ($capped['points'] ?? 'fehlt'));
    check('XP am Tageslimit ebenfalls begrenzt', (int)($capped['xp'] ?? 0) === 1, 'xp=' . ($capped['xp'] ?? 'fehlt'));
    check('Antwort meldet das erreichte Tageslimit',
        ($capped['daily_cap']['reached'] ?? null) === true,
        'daily_cap=' . json_encode($capped['daily_cap'] ?? null));
    check('Antwort nennt das Tageslimit',
        (int)($capped['daily_cap']['limit'] ?? 0) === POINTS_DAILY_CAP,
        'limit=' . ($capped['daily_cap']['limit'] ?? 'fehlt'));

    echo "\nLogin-Aufräumen\n";
    $loginIp = '127.0.0.1';
    $oldLoginName = 'sm_' . $suffix . 'old';
    $freshLoginName = 'sm_' . $suffix . 'fresh';

    dbq('INSERT INTO login_attempts (ip, username, attempted_at) VALUES
         (?, ?, DATE_SUB(NOW(), INTERVAL 3 DAY)), (?, ?, DATE_SUB(NOW(), INTERVAL 2 DAY))',
        [$loginIp, $oldLoginName, $loginIp, $oldLoginName]);
    $staleLogin = new SmokeClient($baseUrl);
    $staleLogin->login($oldLoginName, 'FalschesPasswort1!');
    check('Alter Login-Versuch verschwindet beim nächsten Versuch',
        (int)db_val('SELECT COUNT(*) FROM login_attempts
                      WHERE username = ? AND attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)', [$oldLoginName]) === 0);

    for ($i = 0; $i < 5; $i++) {
        dbq('INSERT INTO login_attempts (ip, username, attempted_at) VALUES (?, ?, NOW())', [$loginIp, $freshLoginName]);
    }
    $lockedLogin = new SmokeClient($baseUrl);
    $loginPage = $lockedLogin->request('GET', '/login.php');
    preg_match('/name="csrf_token" value="([^"]+)"/', $loginPage['body'], $loginCsrf);
    $lockResponse = $lockedLogin->request('POST', '/login.php', [
        'csrf_token' => $loginCsrf[1] ?? '',
        'identity'   => $freshLoginName,
        'password'   => 'FalschesPasswort1!',
    ]);
    check('Aktive Sperre greift weiterhin',
        str_contains($lockResponse['body'], 'Zu viele fehlgeschlagene Anmeldeversuche'));
    check('Frische Login-Versuche bleiben erhalten',
        (int)db_val('SELECT COUNT(*) FROM login_attempts WHERE username = ?', [$freshLoginName]) === 5,
        'verbleibend: ' . (int)db_val('SELECT COUNT(*) FROM login_attempts WHERE username = ?', [$freshLoginName]));

    echo "\nKonto löschen\n";
    // Raum von A, in dem B nur Gast ist: Der Raum gehört A und verschwindet nicht
    // über Bs CASCADE – er muss trotzdem mit, samt aktiver Partie.
    $ghostGame = (int)db_val('SELECT id FROM games WHERE game_key = "chess"');
    dbq('INSERT INTO game_rooms (game_id, host_id, join_code, title, status)
         VALUES (?, ?, ?, "Smoke-Löschung", "playing")', [$ghostGame, $userA, 'SM' . strtoupper($suffix)]);
    $ghostRoom = (int)db()->lastInsertId();
    dbq('INSERT INTO game_participants (room_id, user_id, is_host) VALUES (?, ?, 1), (?, ?, 0)',
        [$ghostRoom, $userA, $ghostRoom, $userB]);
    dbq('INSERT INTO multiplayer_matches (room_id, game_id, status, state)
         VALUES (?, ?, "active", ?)', [$ghostRoom, $ghostGame, json_encode(['note' => 'Partie mit ' . $nameB])]);
    $ghostMatch = (int)db()->lastInsertId();

    // Login-Versuche in verschiedenen Schreibweisen (Benutzername, gemischt, E-Mail).
    dbq('INSERT INTO login_attempts (ip, username) VALUES ("10.0.0.9", ?), ("10.0.0.9", ?), ("10.0.0.9", ?)',
        [mb_strtolower($nameB), ucfirst($nameB), $nameB . '@example.invalid']);

    $deleted = $clientB->request('POST', '/settings.php', [
        'csrf_token'       => $clientB->csrf,
        'action'           => 'delete_account',
        'current_password' => SMOKE_PASSWORD,
        'confirm'          => 'LÖSCHEN',
    ]);
    check('Löschung bestätigt und weitergeleitet', str_contains($deleted['body'], 'endgültig gelöscht'));
    check('Konto sofort gelöscht', (int)db_val('SELECT COUNT(*) FROM users WHERE id = ?', [$userB]) === 0);
    check('Daten mitgelöscht', (int)db_val('SELECT COUNT(*) FROM game_sessions WHERE user_id = ?', [$userB]) === 0);
    check('Gast-Raum entfernt', (int)db_val('SELECT COUNT(*) FROM game_rooms WHERE id = ?', [$ghostRoom]) === 0);
    check('Partie mit Gast entfernt', (int)db_val('SELECT COUNT(*) FROM multiplayer_matches WHERE id = ?', [$ghostMatch]) === 0);
    check('Login-Versuche entfernt', (int)db_val('SELECT COUNT(*) FROM login_attempts WHERE username LIKE ?', ['%' . $nameB . '%']) === 0,
        'verbleibend: ' . (int)db_val('SELECT COUNT(*) FROM login_attempts WHERE username LIKE ?', ['%' . $nameB . '%']));
} catch (Throwable $e) {
    check('Smoke-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    // CASCADE räumt Partien, Sessions, Scores, Buchungen und Statistiken mit ab.
    if ($userA > 0) dbq('DELETE FROM users WHERE id = ?', [$userA]);
    if ($userB > 0) dbq('DELETE FROM users WHERE id = ?', [$userB]);
    if ($userQ > 0) dbq('DELETE FROM users WHERE id = ?', [$userQ]);
    if ($userCfWin > 0) dbq('DELETE FROM users WHERE id = ?', [$userCfWin]);
    if ($userConsent > 0) dbq('DELETE FROM users WHERE id = ?', [$userConsent]);
    dbq('DELETE FROM login_attempts WHERE ip = "10.0.0.9"');
    if ($oldLoginName !== '') dbq('DELETE FROM login_attempts WHERE username = ?', [$oldLoginName]);
    if ($freshLoginName !== '') dbq('DELETE FROM login_attempts WHERE username = ?', [$freshLoginName]);

    $left = (int)db_val('SELECT COUNT(*) FROM users WHERE id IN (?, ?, ?)', [$userA, $userB, $userQ]);
    $claimsLeft = (int)db_val('SELECT COUNT(*) FROM user_quest_claims WHERE user_id IN (?, ?, ?)', [$userA, $userB, $userQ]);
    check('Quest-Buchungen mitgelöscht', $claimsLeft === 0, 'verbleibend: ' . $claimsLeft);
    echo "\nAufräumen\n";
    check('Testkonten gelöscht', $left === 0, 'verbleibend: ' . $left);
}

echo "\nMigrations-Runner\n";
// Regressionstest für einen Live-Fehler: MySQL-Migrationen mit PREPARE/EXECUTE
// geben ein Ergebnisset zurück. Ohne closeCursor() bricht die nächste Anweisung
// mit "unbuffered queries are active" ab.
$probe = APP_ROOT . '/database/migrate-smoke-runner.sql';
file_put_contents($probe, "SET @smoke_sql := 'SELECT 1';\nPREPARE smoke_stmt FROM @smoke_sql;\nEXECUTE smoke_stmt;\nDEALLOCATE PREPARE smoke_stmt;\n");
try {
    $ran = migration_run_file(basename($probe));
    check('Mehrteilige Migration mit PREPARE/EXECUTE läuft durch', $ran === 4, 'Anweisungen=' . $ran);
} catch (Throwable $e) {
    check('Mehrteilige Migration mit PREPARE/EXECUTE läuft durch', false, $e->getMessage());
} finally {
    @unlink($probe);
}
check('Testmigration wieder entfernt', !is_file($probe));

// Client-seitige Kommandos (DELIMITER, \G, CREATE PROCEDURE …) kann der Runner
// nicht ausführen – die Datei würde erst beim Deploy abbrechen. Deshalb vorab
// prüfen, was nach dem Entfernen von Kommentaren an den Server ginge.
$clientCommands = [];
$destructive = [];
foreach (migration_files() as $migrationFile) {
    $raw = (string)file_get_contents(migration_dir() . '/' . $migrationFile);
    // Bewusste Ausnahme für Dateien, die wirklich aufräumen sollen.
    $allowed = str_contains($raw, 'smoke: destruktiv erlaubt');
    $clientHit = false;
    foreach (migration_statements($raw) as $statement) {
        $flat = trim(preg_replace('/\s+/', ' ', $statement));
        if (!$clientHit && (preg_match('/^DELIMITER\b/i', $flat)
            || preg_match('/\bCREATE\s+(PROCEDURE|FUNCTION|TRIGGER|EVENT)\b/i', $flat)
            || preg_match('/^USE\s+\S+/i', $flat)
            || preg_match('/\\\\G\s*$/', $flat))) {
            $clientCommands[] = $migrationFile . ' → ' . substr($flat, 0, 40);
            $clientHit = true;
        }

        // Datenlöschung braucht eine bewusste Entscheidung: DELETE, TRUNCATE
        // oder ein UPDATE ohne WHERE trifft sonst ganze Tabellen.
        if ($allowed) {
            continue;
        }
        if (preg_match('/^TRUNCATE\b/i', $flat)
            || preg_match('/^DELETE\b/i', $flat)
            || (preg_match('/^UPDATE\b/i', $flat) && !preg_match('/\bWHERE\b/i', $flat))) {
            $destructive[] = $migrationFile . ' → ' . substr($flat, 0, 50);
        }
    }
}
check(
    'Migrationsdateien ohne client-seitige Kommandos',
    $clientCommands === [],
    implode(' | ', $clientCommands)
);
check(
    'Migrationsdateien ohne ungeprüfte Löschbefehle',
    $destructive === [],
    implode(' | ', $destructive)
);

if ($failures > 0) {
    $summary = "{$failures} von {$checks} Prüfungen fehlgeschlagen";
} elseif ($skips > 0) {
    $summary = "{$checks} Prüfungen bestanden – aber {$skips} ÜBERSPRUNGEN,"
        . ' der Lauf ist NICHT vollständig geprüft';
} else {
    $summary = "Alle {$checks} Prüfungen bestanden";
}

echo "\n" . $summary . ".\n";
if ($skips > 0) {
    echo "   nicht geprüft:\n";
    foreach ($skipped as $label) echo "     - {$label}\n";
}

exit($failures === 0 ? 0 : 1);
