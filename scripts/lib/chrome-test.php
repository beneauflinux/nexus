<?php
declare(strict_types=1);

/**
 * Headless-Chrome für Browser-Tests.
 *
 * Startet Chrome mit einem eigenen Profil, liefert den CDP-Zielendpunkt und
 * räumt Prozess und Profil wieder auf. Die Helfer sind für alle Browser-Tests
 * gedacht; der CDP-Client selbst steht in chrome-cdp.php.
 */

require_once __DIR__ . '/chrome-cdp.php';

/** Chrome finden; SMOKE_CHROME gilt allein (auch für den Skip-Fall). */
function chrome_test_find(): ?string
{
    $explicit = getenv('SMOKE_CHROME');
    if (is_string($explicit) && $explicit !== '') {
        return is_file($explicit) ? $explicit : null;
    }
    $candidates = [
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
        '/usr/bin/google-chrome',
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    ];
    foreach ($candidates as $path) {
        if (is_file($path)) return $path;
    }
    return null;
}

function chrome_test_free_port(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) throw new RuntimeException('Kein freier Port: ' . $errstr);
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
}

/** @return resource */
function chrome_test_start(string $chrome, int $port, string $profile, string $log)
{
    $cmd = [
        $chrome,
        '--headless=new',
        '--disable-gpu',
        '--disable-dev-shm-usage',
        '--no-first-run',
        '--no-default-browser-check',
        '--remote-debugging-port=' . $port,
        '--remote-allow-origins=*',
        '--user-data-dir=' . $profile,
        '--window-size=440,900',
        // Weniger Hintergrundarbeit und kein Timer-Drosseln: hält Chrome in
        // langen Testläufen reaktionsfähig und spart Speicher.
        '--disable-background-networking',
        '--disable-background-timer-throttling',
        '--disable-backgrounding-occluded-windows',
        '--disable-renderer-backgrounding',
        '--disable-default-apps',
        '--disable-extensions',
        '--disable-sync',
        '--disable-ipc-flooding-protection',
        '--disable-breakpad',
        '--metrics-recording-only',
        '--mute-audio',
        'about:blank',
    ];
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $log, 'a'],
        2 => ['file', $log, 'a'],
    ];
    $pipes = [];
    $proc = @proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Chrome konnte nicht gestartet werden.');
    if (isset($pipes[0]) && is_resource($pipes[0])) fclose($pipes[0]);
    return $proc;
}

function chrome_test_target(int $port, string $log): string
{
    // Etwas mehr Luft für langsame CI-Rechner.
    $deadline = microtime(true) + 30;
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
        usleep(100000);
    }
    $tail = is_file($log) ? substr((string)file_get_contents($log), -1200) : '';
    throw new RuntimeException('CDP-Endpunkt nicht erreichbar.' . ($tail !== '' ? ' ' . $tail : ''));
}

/** Beendet einen Chrome-Prozess samt Kindprozessen und schließt ihn. */
function chrome_test_kill($proc): void
{
    if (!is_resource($proc)) return;

    $status = proc_get_status($proc);
    $pid = (int)($status['pid'] ?? 0);
    if (PHP_OS_FAMILY === 'Windows' && $pid > 0 && !empty($status['running'])) {
        @exec('taskkill /F /T /PID ' . $pid . ' 2>NUL');
    } elseif (!empty($status['running'])) {
        @proc_terminate($proc, 15);
        $deadline = microtime(true) + 2;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($proc);
            if (empty($status['running'])) break;
            usleep(50000);
        }
        if (!empty($status['running'])) @proc_terminate($proc, 9);
    }
    @proc_close($proc);
}

function chrome_test_stop($proc, string $profile, string $log): void
{
    chrome_test_kill($proc);

    if (is_dir($profile)) {
        usleep(250000);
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
 * Misst den offenen Ergebnis-Hub: Sichtbarkeit, Treffer, Scrollen und Inhalt.
 *
 * @return array<string,mixed>
 */
function chrome_test_hub_fit(ChromeCdp $cdp): array
{
    $res = $cdp->evaluate(
        '(function(){'
        . ' var b = document.querySelector(".result-hub-backdrop"); var d = document.querySelector(".result-hub");'
        . ' if (!b || !d) return null;'
        . ' var dr = d.getBoundingClientRect();'
        . ' var btns = Array.prototype.slice.call(d.querySelectorAll(".result-hub-actions .btn"));'
        . ' var list = btns.map(function(x){'
        . '   var r = x.getBoundingClientRect();'
        . '   var hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);'
        . '   return { text: x.textContent.trim(), left: Math.round(r.left), right: Math.round(r.right),'
        . '     top: Math.round(r.top), bottom: Math.round(r.bottom),'
        . '     inView: r.left >= -1 && r.right <= window.innerWidth + 1 && r.top >= -1 && r.bottom <= window.innerHeight + 1,'
        . '     hit: !!hit && (hit === x || x.contains(hit)) };'
        . ' });'
        . ' var reward = d.querySelector(".result-hub-reward");'
        . ' var note = d.querySelector(".result-hub-note");'
        . ' var rewardText = reward && !reward.hidden ? reward.innerText.trim() : "";'
        . ' var noteText = note && !note.hidden ? note.innerText.trim() : "";'
        . ' return { vw: window.innerWidth, vh: window.innerHeight,'
        . '   scrollHeight: b.scrollHeight, clientHeight: b.clientHeight, scrollTop: b.scrollTop,'
        . '   noScroll: b.scrollHeight <= b.clientHeight + 1,'
        . '   dialog: { left: Math.round(dr.left), right: Math.round(dr.right), top: Math.round(dr.top), bottom: Math.round(dr.bottom) },'
        . '   dialogInView: dr.left >= -1 && dr.right <= window.innerWidth + 1 && dr.top >= -1 && dr.bottom <= window.innerHeight + 1,'
        . '   statsCount: d.querySelectorAll(".result-hub-stat").length,'
        . '   rewardVisible: rewardText !== "", rewardHasPoints: rewardText.indexOf("Punkte") !== -1,'
        . '   rewardHasAchievement: rewardText.indexOf("Erfolg") !== -1,'
        . '   noteVisible: noteText !== "",'
        . '   buttons: list, buttonsCount: list.length,'
        . '   allButtonsInView: list.length > 0 && list.every(function(x){ return x.inView; }),'
        . '   allButtonsHit: list.length > 0 && list.every(function(x){ return x.hit; }) };'
        . '})()'
    );
    return is_array($res) ? $res : [];
}

/** Wartet auf einen JavaScript-Ausdruck, der wahr wird. */
function chrome_test_wait(ChromeCdp $cdp, string $expression, float $seconds, string $label): bool
{
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        try {
            if ($cdp->evaluate($expression)) return true;
        } catch (Throwable $e) {
            // Der Ausführungskontext wechselt während der Navigation.
        }
        usleep(200000);
    }
    echo "  … Timeout: {$label}\n";
    return false;
}
