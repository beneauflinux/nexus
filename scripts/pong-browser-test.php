<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Pong: Browser-Prüfung (Desktop und Mobil)
 * ============================================================================
 * Echter Chrome (headless, CDP):
 *   - Startmenü, Modus-/Stufenwahl, große zentrierte 16:9-Bühne ohne Überlauf,
 *   - echte Tastatur- und Pointer-Steuerung,
 *   - Pause friert die Ticks ein, Neustart beginnt dieselbe Session neu,
 *   - Finish über den Testhook mit echter Serverwertung und Ergebnisdialog,
 *   - „Neue Runde“ startet direkt dieselbe Stufe, „Hauptmenü“ zurück,
 *   - Daily-Banner, Daily-Start und Tagesranglisten-Aktion,
 *   - mobiler Viewport mit Touch-Ziehen.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/pong-browser-test.php http://127.0.0.1:8080
 *
 * Der Server muss mit NEXUS_E2E=1 laufen. Ohne Chrome wird der Test
 * übersprungen (Exit 0); SMOKE_REQUIRE_BROWSER=1 verlangt einen echten Lauf.
 */

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/pong.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/pong-browser-test.php');

$checks = 0;
$failures = 0;

function pb_check(string $label, bool $ok, string $detail = ''): void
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

function pb_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

/** Klickt ein Element per echtem Mausereignis an der Elementmitte. */
function pb_click_selector(ChromeCdp $cdp, string $selector): bool
{
    $point = $cdp->evaluate(
        '(function(){ var el = document.querySelector(' . json_encode($selector) . ');'
        . ' if (!el) return null; el.scrollIntoView({block:"center", inline:"center", behavior:"instant"});'
        . ' var r = el.getBoundingClientRect();'
        . ' if (r.width <= 0 || r.height <= 0) return null;'
        . ' var x = r.left + r.width / 2, y = r.top + r.height / 2;'
        . ' var hit = document.elementFromPoint(x, y);'
        . ' if (!hit || (hit !== el && !el.contains(hit))) return null;'
        . ' return { x: x, y: y }; })()'
    );
    if (!is_array($point)) return false;
    $x = (float)$point['x'];
    $y = (float)$point['y'];
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mousePressed', 'x' => $x, 'y' => $y,
        'button' => 'left', 'buttons' => 1, 'clickCount' => 1,
    ]);
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mouseReleased', 'x' => $x, 'y' => $y,
        'button' => 'left', 'buttons' => 0, 'clickCount' => 1,
    ]);
    return true;
}

/** Klickt einen Button im Ergebnis-Hub anhand seines Textes. */
function pb_click_hub_action(ChromeCdp $cdp, string $label): bool
{
    $point = $cdp->evaluate(
        '(function(){ var h = document.querySelector(".result-hub"); if (!h) return null;'
        . ' var buttons = Array.prototype.slice.call(h.querySelectorAll("button, a.btn"));'
        . ' var el = buttons.find(function (b) { return b.textContent.trim() === ' . json_encode($label) . '; });'
        . ' if (!el) return null;'
        . ' var r = el.getBoundingClientRect();'
        . ' var x = r.left + r.width / 2, y = r.top + r.height / 2;'
        . ' var hit = document.elementFromPoint(x, y);'
        . ' if (!hit || (hit !== el && !el.contains(hit))) return null;'
        . ' return { x: x, y: y }; })()'
    );
    if (!is_array($point)) return false;
    $x = (float)$point['x'];
    $y = (float)$point['y'];
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mousePressed', 'x' => $x, 'y' => $y,
        'button' => 'left', 'buttons' => 1, 'clickCount' => 1,
    ]);
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mouseReleased', 'x' => $x, 'y' => $y,
        'button' => 'left', 'buttons' => 0, 'clickCount' => 1,
    ]);
    return true;
}

function pb_key(ChromeCdp $cdp, string $key, string $code, int $vk, string $type): void
{
    $cdp->call('Input.dispatchKeyEvent', [
        'type' => $type,
        'key' => $key,
        'code' => $code,
        'windowsVirtualKeyCode' => $vk,
        'nativeVirtualKeyCode' => $vk,
    ]);
}

/** Bühnenmaße und Überlauf für den aktuellen Viewport. */
function pb_layout(ChromeCdp $cdp): array
{
    $res = $cdp->evaluate(
        '(function(){'
        . ' var stage = document.getElementById("pong-stage");'
        . ' var canvas = document.getElementById("pong-canvas");'
        . ' var menu = document.getElementById("pong-menu");'
        . ' if (!stage || !canvas) return null;'
        . ' var sr = stage.getBoundingClientRect(), cr = canvas.getBoundingClientRect();'
        . ' var panel = menu ? menu.querySelector(".pong-panel") : null;'
        . ' var pr = panel ? panel.getBoundingClientRect() : null;'
        . ' var start = document.getElementById("pong-start");'
        . ' var str = start ? start.getBoundingClientRect() : null;'
        . ' return {'
        . '   vw: window.innerWidth, vh: window.innerHeight,'
        . '   clientWidth: document.documentElement.clientWidth,'
        . '   scrollWidth: document.documentElement.scrollWidth,'
        . '   stage: { left: sr.left, right: sr.right, top: sr.top, bottom: sr.bottom, width: sr.width, height: sr.height },'
        . '   canvas: { left: cr.left, right: cr.right, top: cr.top, bottom: cr.bottom, width: cr.width, height: cr.height },'
        . '   panel: pr ? { left: pr.left, right: pr.right, top: pr.top, bottom: pr.bottom, width: pr.width, height: pr.height } : null,'
        . '   start: str ? { left: str.left, right: str.right, top: str.top, bottom: str.bottom, width: str.width, height: str.height } : null,'
        . '   menuHidden: !!(menu && menu.hidden)'
        . ' }; })()'
    );
    return is_array($res) ? $res : [];
}

/** Liest einen Canvas-Pixel an logischen Koordinaten (960 × 540). */
function pb_pixel(ChromeCdp $cdp, float $x, float $y): array
{
    $res = $cdp->evaluate(
        '(function(){ var c = document.getElementById("pong-canvas");'
        . ' if (!c) return null; var ctx = c.getContext("2d");'
        . ' var sx = c.width / 960, sy = c.height / 540;'
        . ' var d = ctx.getImageData(Math.round(' . json_encode($x) . ' * sx), Math.round(' . json_encode($y) . ' * sy), 1, 1).data;'
        . ' return [d[0], d[1], d[2], d[3]]; })()'
    );
    return is_array($res) ? array_map('intval', $res) : [];
}

/** Setzt started_at der Session (und des Daily-Versuchs) auf Replay-Dauer + 10 s. */
function pb_backdate_session(string $token, int $seed, string $difficulty, bool $daily, string $strategy = 'win'): int
{
    $inputs = pong_autopilot_inputs($seed, $difficulty, $strategy);
    $replay = pong_replay($seed, $inputs, $difficulty);
    if (empty($replay['ok'])) return 0;
    $seconds = (int)$replay['duration'] + 10;
    dbq(
        'UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL ' . $seconds . ' SECOND) WHERE token = ?',
        [$token]
    );
    if ($daily) {
        dbq(
            'UPDATE daily_attempts da JOIN game_sessions gs ON gs.id = da.session_id
                SET da.started_at = DATE_SUB(NOW(), INTERVAL ' . $seconds . ' SECOND)
              WHERE gs.token = ?',
            [$token]
        );
    }
    return (int)$replay['duration'];
}

/** Liest den Ergebnis-Hub aus. */
function pb_hub(ChromeCdp $cdp): array
{
    $res = $cdp->evaluate(
        '(function(){ var h = document.querySelector(".result-hub"); if (!h) return null;'
        . ' var stats = {};'
        . ' h.querySelectorAll(".result-hub-stat").forEach(function (el) {'
        . '   var label = el.querySelector("span"), value = el.querySelector("strong");'
        . '   if (label && value) stats[label.textContent.trim()] = value.textContent.trim();'
        . ' });'
        . ' var title = h.querySelector("#result-hub-title");'
        . ' var reward = h.querySelector(".result-hub-reward");'
        . ' var note = h.querySelector(".result-hub-note");'
        . ' var actions = Array.prototype.slice.call(h.querySelectorAll("button, a.btn")).map(function (b) { return b.textContent.trim(); });'
        . ' return { title: title ? title.textContent.trim() : "", stats: stats,'
        . '   reward: reward && !reward.hidden ? reward.textContent.trim() : "",'
        . '   note: note && !note.hidden ? note.textContent.trim() : "", actions: actions }; })()'
    );
    return is_array($res) ? $res : [];
}

$userId = 0;
$profile = '';
$log = '';
$proc = null;
$cdp = null;

try {
    $baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
    $pongGame = db_row('SELECT * FROM games WHERE game_key = "pong"');
    pb_check('Pong ist registriert', $pongGame !== null);
    if (!$pongGame) throw new RuntimeException('Pong fehlt in der Datenbank.');
    $pongGameId = (int)$pongGame['id'];

    $chrome = chrome_test_find();
    if ($chrome === null) {
        if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
            pb_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
        } else {
            pb_skip('Pong-Browser-Test', 'kein Chrome/Chromium gefunden');
        }
        echo "\n" . ($failures === 0 ? "Optionaler Browser-Test übersprungen.\n" : "Browser-Test fehlgeschlagen.\n");
        exit($failures === 0 ? 0 : 1);
    }

    $suffix = bin2hex(random_bytes(4));
    $username = 'pong_browser_' . $suffix;
    $email = $username . '@example.invalid';
    $password = 'PongBrowser123!';
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $email, password_hash($password, PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$userId]);

    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_pong_browser_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_pong_browser.log';
    @unlink($log);
    $proc = chrome_test_start($chrome, $port, $profile, $log);
    $cdp = new ChromeCdp(chrome_test_target($port, $log));
    $cdp->call('Page.bringToFront');
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 1280, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);

    echo "Browser-Login\n";
    $cdp->navigate($baseUrl . '/login.php', '/login.php');
    $login = $cdp->evaluate(
        '(function () {'
        . ' const i = document.getElementById("identity");'
        . ' const p = document.getElementById("password");'
        . ' if (!i || !p || !i.form) return "Felder fehlen";'
        . ' i.value = ' . json_encode($username) . ';'
        . ' p.value = ' . json_encode($password) . ';'
        . ' i.form.submit(); return "ok";'
        . '})()'
    );
    pb_check('Login-Formular ist bedienbar', $login === 'ok', (string)$login);
    $loggedIn = chrome_test_wait(
        $cdp,
        '(function(){ return String(location.pathname) !== "/login.php" && !!(window.Platform && Platform.user); })()',
        15,
        'Login'
    );
    pb_check('Browser ist als Testkonto angemeldet', $loggedIn);

    echo "\nDesktop: Startmenü und Bühne\n";
    $cdp->navigate($baseUrl . '/games/pong/?e2e=1&difficulty=medium', '/games/pong/');
    $gate = $cdp->evaluate(
        '(function(){ var r = document.getElementById("pong-root"); return r ? r.getAttribute("data-e2e") : null; })()'
    );
    pb_check('E2E-Hook ist auf dem Testserver aktiv', $gate === '1', 'data-e2e=' . json_encode($gate));
    $ready = chrome_test_wait(
        $cdp,
        '(function(){ return !!window.__pongE2E && !!document.getElementById("pong-start")'
        . ' && !!document.getElementById("pong-canvas") && !!document.getElementById("pong-menu"); })()',
        15,
        'Pong-Seite'
    );
    pb_check('Pong-Seite und E2E-Hook sind bereit', $ready);

    $layout = pb_layout($cdp);
    $stage = $layout['stage'] ?? [];
    $canvas = $layout['canvas'] ?? [];
    $ratio = ($stage['height'] ?? 0) > 0 ? (float)$stage['width'] / (float)$stage['height'] : 0;
    pb_check('Bühne ist 16:9 und groß auf dem Desktop',
        abs($ratio - 16 / 9) < 0.02 && (float)($stage['width'] ?? 0) >= 700,
        json_encode($layout));
    pb_check('Bühne ist horizontal zentriert',
        abs((float)($stage['left'] ?? 0) - ((float)($layout['clientWidth'] ?? 0) - (float)($stage['right'] ?? 0))) <= 2,
        json_encode($layout));
    pb_check('Canvas füllt die Bühne und die Seite läuft nicht über',
        abs((float)($canvas['width'] ?? 0) - (float)($stage['width'] ?? 0)) <= 2.5
        && abs((float)($canvas['height'] ?? 0) - (float)($stage['height'] ?? 0)) <= 2.5
        && (int)($layout['scrollWidth'] ?? 9999) <= (int)($layout['vw'] ?? 0) + 1,
        json_encode($layout));

    $menuState = $cdp->evaluate(
        '(function(){'
        . ' var modes = Array.prototype.slice.call(document.querySelectorAll("#pong-modes .pong-mode"));'
        . ' var diffs = Array.prototype.slice.call(document.querySelectorAll("#pong-diff button.diff-btn"));'
        . ' return {'
        . '   modes: modes.map(function (b) { return { mode: b.getAttribute("data-mode"), disabled: b.disabled, active: b.classList.contains("active") }; }),'
        . '   diffs: diffs.map(function (b) { return { diff: b.getAttribute("data-diff"), tag: b.tagName, active: b.classList.contains("active"), disabled: b.disabled, text: b.textContent.trim() }; }),'
        . '   start: document.getElementById("pong-start") ? document.getElementById("pong-start").textContent.trim() : "",'
        . '   bossLink: !!document.querySelector("#pong-diff a[href*=\\"shop.php?tab=boss\\"]")'
        . ' }; })()'
    );
    $modes = is_array($menuState['modes'] ?? null) ? $menuState['modes'] : [];
    $diffs = is_array($menuState['diffs'] ?? null) ? $menuState['diffs'] : [];
    pb_check('Startmenü: KI aktiv, 2 Spieler lokal/online deaktiviert',
        count($modes) === 3
        && ($modes[0]['mode'] ?? '') === 'ai' && !empty($modes[0]['active']) && empty($modes[0]['disabled'])
        && ($modes[1]['mode'] ?? '') === 'local' && !empty($modes[1]['disabled'])
        && ($modes[2]['mode'] ?? '') === 'online' && !empty($modes[2]['disabled']),
        json_encode($menuState));
    pb_check('Startmenü: Stufen Leicht/Mittel/Schwer, Boss gesperrt mit Shop-Link',
        count($diffs) === 3 && ($diffs[0]['diff'] ?? '') === 'easy' && ($diffs[1]['diff'] ?? '') === 'medium'
        && ($diffs[2]['diff'] ?? '') === 'hard' && !empty($diffs[1]['active'])
        && !empty($menuState['bossLink']),
        json_encode($menuState));
    pb_check('Startknopf ist sichtbar', str_contains((string)($menuState['start'] ?? ''), 'Runde starten'));

    // Stufenwahl per echtem Klick.
    pb_click_selector($cdp, '#pong-diff [data-diff="easy"]');
    usleep(150000);
    $afterEasy = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Stufenwahl wechselt auf Leicht', ($afterEasy['difficulty'] ?? '') === 'easy', json_encode($afterEasy));
    pb_click_selector($cdp, '#pong-diff [data-diff="medium"]');
    usleep(150000);
    $afterMedium = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Stufenwahl wechselt zurück auf Mittel', ($afterMedium['difficulty'] ?? '') === 'medium', json_encode($afterMedium));

    echo "\nDesktop: Start, Tastatur und Pointer\n";
    pb_click_selector($cdp, '#pong-start');
    $running = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && s.menuHidden ? s : null; })()',
        15,
        'Rundenstart'
    );
    pb_check('Runde startet per Klick und das Startmenü schließt', $running);
    $startState = $cdp->evaluate('window.__pongE2E.state()');
    $startToken = (string)($startState['token'] ?? '');
    $startSeed = (int)($startState['seed'] ?? 0);
    pb_check('Start liefert Token und Seed', $startToken !== '' && $startSeed >= 0, json_encode($startState));

    $pixelState = $cdp->evaluate('window.__pongE2E.state()');
    $leftPixelY = max(0.0, min(539.0, (float)($pixelState['leftY'] ?? 270000) / 1000));
    $rightPixelY = max(0.0, min(539.0, (float)($pixelState['rightY'] ?? 270000) / 1000));
    $leftPixel = pb_pixel($cdp, 30, $leftPixelY);
    $rightPixel = pb_pixel($cdp, 930, $rightPixelY);
    pb_check('Linker Schläger wird grün gezeichnet',
        count($leftPixel) === 4 && $leftPixel[1] > $leftPixel[0] + 20 && $leftPixel[1] > $leftPixel[2] + 20,
        json_encode($leftPixel));
    pb_check('Rechter KI-Schläger wird bernsteinfarben gezeichnet',
        count($rightPixel) === 4 && $rightPixel[0] > $rightPixel[2] + 30 && $rightPixel[1] > $rightPixel[2] + 20,
        json_encode($rightPixel));

    $beforeKey = $cdp->evaluate('window.__pongE2E.state()');
    pb_key($cdp, 'ArrowDown', 'ArrowDown', 40, 'keyDown');
    usleep(350000);
    pb_key($cdp, 'ArrowDown', 'ArrowDown', 40, 'keyUp');
    usleep(100000);
    $afterDown = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Pfeiltaste nach unten bewegt den linken Schläger',
        (int)($afterDown['leftY'] ?? 0) > (int)($beforeKey['leftY'] ?? 0)
        && (int)($afterDown['inputs'] ?? 0) > (int)($beforeKey['inputs'] ?? 0),
        json_encode([$beforeKey, $afterDown]));
    pb_key($cdp, 'ArrowUp', 'ArrowUp', 38, 'keyDown');
    usleep(300000);
    pb_key($cdp, 'ArrowUp', 'ArrowUp', 38, 'keyUp');
    usleep(100000);
    $afterUp = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Pfeiltaste nach oben bewegt den linken Schläger zurück',
        (int)($afterUp['leftY'] ?? 0) < (int)($afterDown['leftY'] ?? 0),
        json_encode([$afterDown, $afterUp]));

    $canvasRect = $cdp->evaluate(
        '(function(){ var r = document.getElementById("pong-canvas").getBoundingClientRect();'
        . ' return { left: r.left, top: r.top, width: r.width, height: r.height }; })()'
    );
    $cx = (float)$canvasRect['left'] + (float)$canvasRect['width'] / 2;
    $topY = (float)$canvasRect['top'] + (float)$canvasRect['height'] * 0.15;
    $bottomY = (float)$canvasRect['top'] + (float)$canvasRect['height'] * 0.85;
    $beforePointer = $cdp->evaluate('window.__pongE2E.state()');
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mousePressed', 'x' => $cx, 'y' => $topY,
        'button' => 'left', 'buttons' => 1, 'clickCount' => 1,
    ]);
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mouseMoved', 'x' => $cx, 'y' => $topY,
        'button' => 'left', 'buttons' => 1,
    ]);
    usleep(300000);
    $afterPointerTop = $cdp->evaluate('window.__pongE2E.state()');
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mouseMoved', 'x' => $cx, 'y' => $bottomY,
        'button' => 'left', 'buttons' => 1,
    ]);
    usleep(300000);
    $afterPointerBottom = $cdp->evaluate('window.__pongE2E.state()');
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mouseReleased', 'x' => $cx, 'y' => $bottomY,
        'button' => 'left', 'buttons' => 0, 'clickCount' => 1,
    ]);
    pb_check('Maus-Ziehen bewegt den Schläger nach oben',
        (int)($afterPointerTop['leftY'] ?? 0) < (int)($beforePointer['leftY'] ?? 0),
        json_encode([$beforePointer, $afterPointerTop]));
    pb_check('Maus-Ziehen bewegt den Schläger nach unten',
        (int)($afterPointerBottom['leftY'] ?? 0) > (int)($afterPointerTop['leftY'] ?? 0),
        json_encode([$afterPointerTop, $afterPointerBottom]));

    echo "\nDesktop: Pause und Neustart\n";
    pb_click_selector($cdp, '#pong-pause');
    $paused = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "paused" && !s.pauseHidden ? s : null; })()',
        5,
        'Pause'
    );
    pb_check('Pause-Knopf öffnet das Pause-Overlay', $paused);
    $ticksPaused = (int)($cdp->evaluate('window.__pongE2E.state().ticks') ?? 0);
    usleep(350000);
    $ticksStill = (int)($cdp->evaluate('window.__pongE2E.state().ticks') ?? 0);
    pb_check('Pause friert die Simulationszeit ein', $ticksPaused === $ticksStill, $ticksPaused . ' → ' . $ticksStill);
    pb_click_selector($cdp, '#pong-resume');
    $resumed = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && s.pauseHidden ? s : null; })()',
        5,
        'Weiter'
    );
    pb_check('Weiter setzt die Runde fort', $resumed);
    usleep(250000);
    $ticksResumed = (int)($cdp->evaluate('window.__pongE2E.state().ticks') ?? 0);
    pb_check('Nach Weiter laufen die Ticks wieder', $ticksResumed > $ticksStill, $ticksStill . ' → ' . $ticksResumed);

    // P-Taste pausiert ebenfalls.
    pb_key($cdp, 'p', 'KeyP', 80, 'keyDown');
    pb_key($cdp, 'p', 'KeyP', 80, 'keyUp');
    $pausedByKey = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "paused" ? s : null; })()',
        5,
        'Pause per P'
    );
    pb_check('P-Taste pausiert die Runde', $pausedByKey);
    pb_click_selector($cdp, '#pong-resume');
    chrome_test_wait($cdp, 'window.__pongE2E.state().phase === "running"', 5, 'Weiter');

    $beforeRestart = $cdp->evaluate('window.__pongE2E.state()');
    usleep(250000);
    pb_click_selector($cdp, '#pong-restart');
    usleep(250000);
    $afterRestart = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Neustart beginnt dieselbe Session mit gleichem Seed und Token neu',
        ($afterRestart['phase'] ?? '') === 'running'
        && (int)($afterRestart['ticks'] ?? 999999) < (int)($beforeRestart['ticks'] ?? 0)
        && (int)($afterRestart['scoreLeft'] ?? -1) === 0 && (int)($afterRestart['scoreRight'] ?? -1) === 0
        && (int)($afterRestart['seed'] ?? -1) === (int)($beforeRestart['seed'] ?? -2)
        && (string)($afterRestart['token'] ?? '') === (string)($beforeRestart['token'] ?? 'x'),
        json_encode([$beforeRestart, $afterRestart]));

    echo "\nDesktop: Vollbild\n";
    pb_click_selector($cdp, '#pong-full');
    usleep(250000);
    $fsOn = $cdp->evaluate(
        '(function(){ var s = document.getElementById("pong-stage"); var b = document.getElementById("pong-fs-exit");'
        . ' return { cls: s.classList.contains("pong-fs"), exitVisible: !!b && getComputedStyle(b).display !== "none" }; })()'
    );
    pb_check('Vollbild-Knopf aktiviert den Vollbildmodus',
        is_array($fsOn) && !empty($fsOn['cls']) && !empty($fsOn['exitVisible']), json_encode($fsOn));
    pb_click_selector($cdp, '#pong-fs-exit');
    usleep(250000);
    $fsOff = $cdp->evaluate('document.getElementById("pong-stage").classList.contains("pong-fs")');
    pb_check('Vollbild beenden stellt die normale Bühne wieder her', $fsOff === false);

    echo "\nDesktop: Finish über Testhook und echte Wertung\n";
    $restartToken = (string)($afterRestart['token'] ?? '');
    $restartSeed = (int)($afterRestart['seed'] ?? 0);
    $replayDuration = pb_backdate_session($restartToken, $restartSeed, 'medium', false);
    pb_check('Session für die Wertung ausreichend lang zurückdatiert', $replayDuration > 0, (string)$replayDuration);
    sleep(4);
    $finishCalled = $cdp->evaluate('window.__pongE2E.autopilotFinish()');
    pb_check('Testhook beendet die Runde über echte Eingaben', $finishCalled === true);
    $hubReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 20, 'Ergebnis-Hub');
    pb_check('Ergebnis-Hub wird angezeigt', $hubReady);
    $hub = pb_hub($cdp);
    pb_check('Ergebnis-Hub zeigt Sieg und 7:0',
        ($hub['title'] ?? '') === 'Sieg' && ($hub['stats']['Du'] ?? '') === '7' && ($hub['stats']['KI'] ?? '') === '0',
        json_encode($hub));
    pb_check('Ergebnis-Hub zeigt Belohnung und Aktionen',
        str_contains((string)($hub['reward'] ?? ''), '+45 Punkte')
        && in_array('Neue Runde', (array)($hub['actions'] ?? []), true)
        && in_array('Hauptmenü', (array)($hub['actions'] ?? []), true),
        json_encode($hub));
    $scoreRow = db_row(
        'SELECT score_value, won, points_earned, xp_earned, detail FROM game_scores
          WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $pongGameId]
    );
    $scoreDetail = json_decode((string)($scoreRow['detail'] ?? ''), true) ?: [];
    pb_check('Server speichert die echte Wertung (45 Punkte, Sieg 7:0)',
        (int)($scoreRow['score_value'] ?? 0) === 45 && (int)($scoreRow['won'] ?? 0) === 1
        && (int)($scoreRow['points_earned'] ?? 0) === 45 && (int)($scoreRow['xp_earned'] ?? 0) === 45
        && ($scoreDetail['outcome'] ?? '') === 'win' && (int)($scoreDetail['score_left'] ?? 0) === 7
        && (int)($scoreDetail['score_right'] ?? -1) === 0 && ($scoreDetail['verified'] ?? '') === 'server',
        json_encode([$scoreRow, $scoreDetail]));
    $sessionRow = db_row('SELECT status, finished_at FROM game_sessions WHERE token = ?', [$restartToken]);
    pb_check('Session ist serverseitig abgerechnet',
        ($sessionRow['status'] ?? '') === 'finished' && ($sessionRow['finished_at'] ?? null) !== null,
        json_encode($sessionRow));

    echo "\nDesktop: Neue Runde und Hauptmenü\n";
    $clickedNew = pb_click_hub_action($cdp, 'Neue Runde');
    pb_check('Neue-Runde-Knopf ist bedienbar', $clickedNew);
    $newRound = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && s.menuHidden && !s.resultOpen ? s : null; })()',
        15,
        'Neue Runde'
    );
    pb_check('Neue Runde startet direkt dieselbe Stufe', $newRound);
    $newState = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Neue Runde hat eine neue Session, aber dieselbe Stufe',
        ($newState['difficulty'] ?? '') === 'medium'
        && (string)($newState['token'] ?? '') !== ''
        && (string)($newState['token'] ?? '') !== $restartToken,
        json_encode($newState));

    pb_click_selector($cdp, '#pong-pause');
    chrome_test_wait($cdp, 'window.__pongE2E.state().phase === "paused"', 5, 'Pause');
    pb_click_selector($cdp, '#pong-pause-menu');
    $idle = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "idle" && !s.menuHidden && !s.resultOpen ? s : null; })()',
        5,
        'Hauptmenü'
    );
    pb_check('Hauptmenü aus der Pause zeigt das Startmenü', $idle);

    echo "\nDesktop: Daily-Banner und Daily-Runde\n";
    $cdp->navigate($baseUrl . '/games/pong/?e2e=1&daily=1', '/games/pong/');
    $dailyReady = chrome_test_wait(
        $cdp,
        '(function(){ var b = document.getElementById("pong-daily-banner");'
        . ' var s = window.__pongE2E && window.__pongE2E.state();'
        . ' return !!s && s.daily && b && !b.hidden && document.getElementById("pong-diff").querySelector(".diff-btn").disabled; })()',
        15,
        'Daily-Banner'
    );
    pb_check('Daily-Banner ist sichtbar und die Stufen sind gesperrt', $dailyReady);
    $dailyUi = $cdp->evaluate(
        '(function(){ var b = document.getElementById("pong-daily-banner");'
        . ' var note = document.getElementById("pong-menu-note");'
        . ' var start = document.getElementById("pong-start");'
        . ' return { banner: b ? b.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   note: note ? note.textContent.trim() : "", start: start ? start.textContent.trim() : "" }; })()'
    );
    pb_check('Daily-Banner nennt Serie und Countdown, Startknopf heißt Tages-Challenge',
        str_contains((string)($dailyUi['banner'] ?? ''), 'Tages-Challenge')
        && str_contains((string)($dailyUi['banner'] ?? ''), 'Tage Serie')
        && str_contains((string)($dailyUi['note'] ?? ''), 'Tages-Challenge')
        && str_contains((string)($dailyUi['start'] ?? ''), 'Tages-Challenge starten'),
        json_encode($dailyUi));

    pb_click_selector($cdp, '#pong-start');
    $dailyRunning = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && s.daily ? s : null; })()',
        15,
        'Daily-Start'
    );
    pb_check('Daily-Runde startet', $dailyRunning);
    $dailyState = $cdp->evaluate('window.__pongE2E.state()');
    $dailyToken = (string)($dailyState['token'] ?? '');
    $dailySeed = (int)($dailyState['seed'] ?? 0);
    $dailyDifficulty = (string)($dailyState['difficulty'] ?? '');
    $challenge = daily_challenge('pong');
    pb_check('Daily nutzt Tagesseed und normale Stufe',
        in_array($dailyDifficulty, ['easy', 'medium', 'hard'], true)
        && $dailySeed === (int)($challenge['seed'] ?? -1)
        && $dailyDifficulty === (string)($challenge['difficulty'] ?? ''),
        json_encode([$dailyState, $challenge]));
    $dailyReplayDuration = pb_backdate_session($dailyToken, $dailySeed, $dailyDifficulty, true);
    pb_check('Daily-Session für die Wertung zurückdatiert', $dailyReplayDuration > 0, (string)$dailyReplayDuration);
    sleep(4);
    $dailyFinish = $cdp->evaluate('window.__pongE2E.autopilotFinish()');
    pb_check('Daily-Runde wird über den Testhook beendet', $dailyFinish === true);
    $dailyHubReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 20, 'Daily-Ergebnis');
    pb_check('Daily-Ergebnis-Hub wird angezeigt', $dailyHubReady);
    $dailyHub = pb_hub($cdp);
    pb_check('Daily-Ergebnis zeigt Tages-Challenge und Tagesrangliste',
        ($dailyHub['title'] ?? '') === 'Tages-Challenge beendet'
        && in_array('Tagesrangliste', (array)($dailyHub['actions'] ?? []), true)
        && in_array('Normale Runde', (array)($dailyHub['actions'] ?? []), true)
        && in_array('Hauptmenü', (array)($dailyHub['actions'] ?? []), true),
        json_encode($dailyHub));
    $dailyAttempt = db_row(
        'SELECT finished_at, detail_json FROM daily_attempts
          WHERE user_id = ? AND game_key = "pong" AND challenge_date = ?',
        [$userId, daily_today()]
    );
    $dailyDetail = json_decode((string)($dailyAttempt['detail_json'] ?? ''), true) ?: [];
    pb_check('Daily-Versuch ist serverseitig abgeschlossen',
        $dailyAttempt !== null && $dailyAttempt['finished_at'] !== null
        && ($dailyDetail['outcome'] ?? '') === 'win' && !empty($dailyDetail['daily']),
        json_encode([$dailyAttempt, $dailyDetail]));

    echo "\nDesktop: Boss-Ergebnis\n";
    dbq(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
         SELECT ?, CONCAT("boss:", id), "boss", 0, NOW() FROM games WHERE game_key = "pong"',
        [$userId]
    );
    $cdp->navigate($baseUrl . '/games/pong/?e2e=1&difficulty=boss&boss=1', '/games/pong/');
    $bossReady = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E && window.__pongE2E.state();'
        . ' return !!s && s.difficulty === "boss" && !document.getElementById("pong-menu").hidden'
        . ' && !!document.querySelector("#pong-diff button[data-diff=\\"boss\\"]"); })()',
        15,
        'Boss-Menü'
    );
    pb_check('Boss-Stufe ist nach Freischaltung wählbar', $bossReady);
    pb_click_selector($cdp, '#pong-start');
    $bossRunning = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && s.difficulty === "boss" && s.menuHidden ? s : null; })()',
        15,
        'Boss-Start'
    );
    pb_check('Boss-Runde startet', $bossRunning);
    $bossState = $cdp->evaluate('window.__pongE2E.state()');
    $bossToken = (string)($bossState['token'] ?? '');
    $bossSeed = (int)($bossState['seed'] ?? 0);
    pb_backdate_session($bossToken, $bossSeed, 'boss', false, 'win');
    sleep(4);
    $bossFinish = $cdp->evaluate('window.__pongE2E.autopilotFinish("win")');
    pb_check('Boss-Sieg wird über den Testhook beendet', $bossFinish === true);
    $bossHubReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 20, 'Boss-Ergebnis');
    pb_check('Boss-Ergebnis-Hub wird angezeigt', $bossHubReady);
    $bossHub = pb_hub($cdp);
    pb_check('Boss-Sieg zeigt Boss-Meister, Meister ohne Gegentor Ja und +140 Punkte',
        ($bossHub['title'] ?? '') === 'Boss-Meister'
        && str_contains((string)($bossHub['reward'] ?? ''), '+140 Punkte')
        && ($bossHub['stats']['Meister ohne Gegentor'] ?? '') === 'Ja'
        && ($bossHub['stats']['Boss-Ziel'] ?? '') === '11'
        && ($bossHub['stats']['Du'] ?? '') === '11' && ($bossHub['stats']['KI'] ?? '') === '0',
        json_encode($bossHub));
    $bossRow = db_row(
        'SELECT score_value, aux_value, won FROM game_scores WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $pongGameId]
    );
    pb_check('Boss-Sieg speichert 140 Punkte und Flag 2',
        (int)($bossRow['score_value'] ?? 0) === 140 && ((int)($bossRow['aux_value'] ?? 0) & 2) === 2
        && (int)($bossRow['won'] ?? 0) === 1,
        json_encode($bossRow));

    pb_click_hub_action($cdp, 'Neue Runde');
    $bossLossRunning = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && s.difficulty === "boss" && s.menuHidden ? s : null; })()',
        15,
        'Boss-Niederlage starten'
    );
    pb_check('Neue Runde startet direkt wieder den Boss', $bossLossRunning);
    $bossLossState = $cdp->evaluate('window.__pongE2E.state()');
    $bossLossToken = (string)($bossLossState['token'] ?? '');
    $bossLossSeed = (int)($bossLossState['seed'] ?? 0);
    pb_backdate_session($bossLossToken, $bossLossSeed, 'boss', false, 'lose');
    sleep(4);
    $bossLossFinish = $cdp->evaluate('window.__pongE2E.autopilotFinish("lose")');
    pb_check('Boss-Niederlage wird über den Testhook beendet', $bossLossFinish === true);
    $bossLossHubReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 20, 'Boss-Niederlage');
    pb_check('Boss-Niederlage zeigt Ergebnis-Hub', $bossLossHubReady);
    $bossLossHub = pb_hub($cdp);
    pb_check('Boss-Niederlage zeigt Meister ohne Gegentor – und +10 Punkte',
        ($bossLossHub['title'] ?? '') === 'Boss-Runde beendet'
        && str_contains((string)($bossLossHub['reward'] ?? ''), '+10 Punkte')
        && ($bossLossHub['stats']['Meister ohne Gegentor'] ?? '') === '–',
        json_encode($bossLossHub));
    $bossLossRow = db_row(
        'SELECT score_value, aux_value, won FROM game_scores WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $pongGameId]
    );
    pb_check('Boss-Niederlage speichert 10 Punkte ohne Flag 2',
        (int)($bossLossRow['score_value'] ?? 0) === 10 && ((int)($bossLossRow['aux_value'] ?? 0) & 2) === 0
        && (int)($bossLossRow['won'] ?? 0) === 0,
        json_encode($bossLossRow));

    echo "\nGastmodus\n";
    $cdp->call('Network.clearBrowserCookies');
    $cdp->navigate($baseUrl . '/games/pong/?e2e=1&difficulty=medium', '/games/pong/');
    $guestReady = chrome_test_wait(
        $cdp,
        '(function(){ return !!(window.Platform && Platform.isGuest) && !!window.__pongE2E'
        . ' && !!document.getElementById("pong-menu") && !document.getElementById("pong-menu").hidden; })()',
        15,
        'Gastseite'
    );
    pb_check('Gastmodus lädt ohne Anmeldung', $guestReady);
    $guestBanner = $cdp->evaluate(
        '(function(){ var b = document.querySelector(".guest-banner"); return b && !b.hidden ? b.textContent.trim() : ""; })()'
    );
    pb_check('Gast-Banner wird angezeigt', is_string($guestBanner) && str_contains($guestBanner, 'Gastmodus'), (string)$guestBanner);
    pb_check('Gast-Bestwert ist 0', trim((string)$cdp->evaluate('document.getElementById("pong-best").textContent')) === '0');
    pb_click_selector($cdp, '#pong-start');
    $guestRunning = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && s.menuHidden ? s : null; })()',
        15,
        'Gast-Runde'
    );
    pb_check('Gast-Runde startet', $guestRunning);
    sleep(4);
    $guestFinish = $cdp->evaluate('window.__pongE2E.autopilotFinish("win")');
    pb_check('Gast-Runde wird über den Testhook beendet', $guestFinish === true);
    $guestHubReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 20, 'Gast-Ergebnis');
    pb_check('Gast-Ergebnis-Hub wird angezeigt', $guestHubReady);
    $guestHub = pb_hub($cdp);
    pb_check('Gast-Ergebnis nennt fehlende Punkte',
        str_contains((string)($guestHub['note'] ?? ''), 'Gastmodus') && ($guestHub['reward'] ?? '') === '',
        json_encode($guestHub));
    $guestBest = $cdp->evaluate(
        '(function(){ return { best: document.getElementById("pong-best").textContent.trim(),'
        . ' keys: Object.keys(localStorage).filter(function(k){ return k.indexOf("nexus_pong_best_") === 0; }) }; })()'
    );
    pb_check('Gast speichert keine Punkte oder Bestwerte',
        ($guestBest['best'] ?? '') === '0' && empty($guestBest['keys']), json_encode($guestBest));

    echo "\nMobil: 390 px, Startmenü und Touch-Steuerung\n";
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 390, 'height' => 844, 'deviceScaleFactor' => 2, 'mobile' => true,
    ]);
    $cdp->call('Emulation.setTouchEmulationEnabled', ['enabled' => true, 'maxTouchPoints' => 1]);
    $cdp->navigate($baseUrl . '/games/pong/?e2e=1&difficulty=easy', '/games/pong/');
    $mobileReady = chrome_test_wait(
        $cdp,
        '!!window.__pongE2E && !!document.getElementById("pong-start") && !document.getElementById("pong-menu").hidden',
        15,
        'mobile Pong-Seite'
    );
    pb_check('Pong-Seite lädt auf dem Handy', $mobileReady);
    $mobileLayout = pb_layout($cdp);
    $mStage = $mobileLayout['stage'] ?? [];
    $mCanvas = $mobileLayout['canvas'] ?? [];
    $mPanel = $mobileLayout['panel'] ?? [];
    $mRatio = ($mCanvas['height'] ?? 0) > 0 ? (float)$mCanvas['width'] / (float)$mCanvas['height'] : 0;
    pb_check('Mobile Bühne passt in die Breite, Canvas bleibt 16:9 und nichts läuft über',
        abs($mRatio - 16 / 9) < 0.03
        && (float)($mStage['left'] ?? -1) >= -1 && (float)($mStage['right'] ?? 9999) <= 391
        && (float)($mStage['width'] ?? 0) >= 340
        && (float)($mStage['height'] ?? 0) >= 500
        && (int)($mobileLayout['scrollWidth'] ?? 9999) <= 391,
        json_encode($mobileLayout));
    $mStart = $mobileLayout['start'] ?? [];
    pb_check('Startmenü und Startknopf passen auf dem Handy in die Bühne',
        is_array($mPanel) && (float)($mPanel['left'] ?? -1) >= 0 && (float)($mPanel['right'] ?? 9999) <= 390
        && (float)($mPanel['width'] ?? 0) > 200
        && (float)($mPanel['bottom'] ?? 9999) <= (float)($mStage['bottom'] ?? 0) + 1
        && (float)($mStart['bottom'] ?? 9999) <= (float)($mStage['bottom'] ?? 0) + 1
        && (float)($mStart['bottom'] ?? 9999) <= (float)($mobileLayout['vh'] ?? 0) + 1
        && (float)($mStart['top'] ?? -1) >= (float)($mStage['top'] ?? 0) - 1,
        json_encode($mobileLayout));

    pb_click_selector($cdp, '#pong-start');
    $mobileRunning = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && s.menuHidden ? s : null; })()',
        15,
        'mobile Runde'
    );
    pb_check('Runde startet auf dem Handy', $mobileRunning);
    // Canvas mittig in den Viewport holen, damit der Touch nicht im Sticky-Kopf landet.
    $cdp->evaluate('document.getElementById("pong-canvas").scrollIntoView({block:"center", inline:"center", behavior:"instant"})');
    usleep(200000);
    $mCanvas = $cdp->evaluate(
        '(function(){ var r = document.getElementById("pong-canvas").getBoundingClientRect();'
        . ' return { left: r.left, top: r.top, width: r.width, height: r.height }; })()'
    );
    $tx = (float)$mCanvas['left'] + (float)$mCanvas['width'] / 2;
    $tTop = (float)$mCanvas['top'] + (float)$mCanvas['height'] * 0.15;
    $tBottom = (float)$mCanvas['top'] + (float)$mCanvas['height'] * 0.85;
    $beforeTouch = $cdp->evaluate('window.__pongE2E.state()');
    $cdp->call('Input.dispatchTouchEvent', [
        'type' => 'touchStart',
        'touchPoints' => [['x' => $tx, 'y' => $tTop, 'id' => 1, 'radiusX' => 4, 'radiusY' => 4, 'force' => 1]],
    ]);
    $cdp->call('Input.dispatchTouchEvent', [
        'type' => 'touchMove',
        'touchPoints' => [['x' => $tx, 'y' => $tTop, 'id' => 1, 'radiusX' => 4, 'radiusY' => 4, 'force' => 1]],
    ]);
    usleep(300000);
    $afterTouchTop = $cdp->evaluate('window.__pongE2E.state()');
    $cdp->call('Input.dispatchTouchEvent', [
        'type' => 'touchMove',
        'touchPoints' => [['x' => $tx, 'y' => $tBottom, 'id' => 1, 'radiusX' => 4, 'radiusY' => 4, 'force' => 1]],
    ]);
    usleep(300000);
    $afterTouchBottom = $cdp->evaluate('window.__pongE2E.state()');
    $cdp->call('Input.dispatchTouchEvent', ['type' => 'touchEnd', 'touchPoints' => []]);
    pb_check('Touch-Ziehen bewegt den Schläger auf dem Handy',
        (int)($afterTouchTop['leftY'] ?? 0) < (int)($beforeTouch['leftY'] ?? 0)
        && (int)($afterTouchBottom['leftY'] ?? 0) > (int)($afterTouchTop['leftY'] ?? 0),
        json_encode([$beforeTouch, $afterTouchTop, $afterTouchBottom]));
    $mobileAfter = pb_layout($cdp);
    pb_check('Mobile Seite bleibt während der Runde ohne horizontalen Überlauf',
        (int)($mobileAfter['scrollWidth'] ?? 9999) <= 391, json_encode($mobileAfter));
} catch (Throwable $e) {
    pb_check('Pong-Browser-Test ohne Ausnahme', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($cdp instanceof ChromeCdp) $cdp->close();
    if ($profile !== '') chrome_test_stop($proc, $profile, $log);

    if ($userId > 0) {
        try {
            dbq('DELETE FROM game_sessions WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM game_scores WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM daily_attempts WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM user_achievements WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM user_entitlements WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM user_stats WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM users WHERE id = ?', [$userId]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Pong-Browser-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Pong-Browser-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
