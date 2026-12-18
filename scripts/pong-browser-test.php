<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Pong: Browser-Prüfung (Desktop und Mobil)
 * ============================================================================
 * Echter Chrome (headless, CDP):
 *   - Modus-Tabs (Gegen Bot / Andere Spieler), Stufenwahl, 16:9-Bühne links mit Erklärung rechts,
 *   - echte Tastatur-, Pointer-, Mausrad- und Mausbewegungs-Steuerung,
 *   - Steuerungswahl im Einstellungsmenü (Tastatur/Mausrad/Mausbewegung) samt localStorage,
 *   - Pause friert die Ticks ein, Neustart beginnt dieselbe Session neu,
 *   - manuelles Beenden über Toolbar und Pause, Pause-Timeout mit Countdown und Auto-Einreichung,
 *   - Auto-Einreichung beim Verlassen der Seite (pagehide, keepalive),
 *   - endloses Spiel über die Siegmarke hinaus, „Neue Runde“, „Beenden“ zurück,
 *   - Finish über den Testhook mit echter Serverwertung und Ergebnisdialog,
 *   - Daily-Banner, Daily-Start (festes Match bis 7) und Tagesranglisten-Aktion,
 *   - Boss 20:0 (Boss-Sieg), Boss-Meister 100:0, Boss-Niederlage,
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
        . ' var side = document.querySelector(".pong-side");'
        . ' var tabs = document.getElementById("pong-modes");'
        . ' if (!stage || !canvas) return null;'
        . ' var sr = stage.getBoundingClientRect(), cr = canvas.getBoundingClientRect();'
        . ' var sideR = side ? side.getBoundingClientRect() : null;'
        . ' var tabsR = tabs ? tabs.getBoundingClientRect() : null;'
        . ' var start = document.getElementById("pong-start");'
        . ' var str = start ? start.getBoundingClientRect() : null;'
        . ' return {'
        . '   vw: window.innerWidth, vh: window.innerHeight,'
        . '   clientWidth: document.documentElement.clientWidth,'
        . '   scrollWidth: document.documentElement.scrollWidth,'
        . '   stage: { left: sr.left, right: sr.right, top: sr.top, bottom: sr.bottom, width: sr.width, height: sr.height },'
        . '   canvas: { left: cr.left, right: cr.right, top: cr.top, bottom: cr.bottom, width: cr.width, height: cr.height },'
        . '   side: sideR ? { left: sideR.left, right: sideR.right, top: sideR.top, bottom: sideR.bottom, width: sideR.width, height: sideR.height } : null,'
        . '   tabs: tabsR ? { left: tabsR.left, right: tabsR.right, top: tabsR.top, bottom: tabsR.bottom, width: tabsR.width, height: tabsR.height } : null,'
        . '   start: str ? { left: str.left, right: str.right, top: str.top, bottom: str.bottom, width: str.width, height: str.height } : null'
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

/** Klickt das Textfeld-Label einer Steuerungswahl im Einstellungs-Popover. */
function pb_click_control_mode(ChromeCdp $cdp, string $mode): bool
{
    $point = $cdp->evaluate(
        '(function(){ var input = document.querySelector(\'input[name="pong-control"][value="' . $mode . '"]\');'
        . ' if (!input) return null; var el = input.closest("label") || input;'
        . ' el.scrollIntoView({block:"center", inline:"center", behavior:"instant"});'
        . ' var r = el.getBoundingClientRect();'
        . ' if (r.width <= 0 || r.height <= 0) return null;'
        . ' var x = r.left + Math.min(r.width - 8, 24), y = r.top + r.height / 2;'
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

/** Setzt started_at der Session (und des Daily-Versuchs) auf Replay-Dauer + 10 s. */
function pb_backdate_session(string $token, int $seed, string $difficulty, bool $daily, string $strategy = 'win', array $autoOptions = []): int
{
    if ($daily) $autoOptions['end_at_target'] = true;
    $auto = pong_autopilot_run($seed, $difficulty, $strategy, $autoOptions);
    $replay = pong_replay($seed, $auto['inputs'], $difficulty, 'ai', [], (int)$auto['end_tick'], $daily);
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

/** Wartet auf eine neue Zeile in game_scores (max. 6 s). */
function pb_wait_score_count(int $userId, int $previous, float $seconds = 6.0): int
{
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        $count = (int)db_val('SELECT COUNT(*) FROM game_scores WHERE user_id = ?', [$userId]);
        if ($count > $previous) return $count;
        usleep(120000);
    }
    return (int)db_val('SELECT COUNT(*) FROM game_scores WHERE user_id = ?', [$userId]);
}

/** Wartet auf den Status einer Session (max. 6 s). */
function pb_wait_session_finished(string $token, float $seconds = 6.0): bool
{
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        $row = db_row('SELECT status, finished_at FROM game_sessions WHERE token = ?', [$token]);
        if (($row['status'] ?? '') === 'finished' && ($row['finished_at'] ?? null) !== null) return true;
        usleep(120000);
    }
    return false;
}

/** Prüft, ob der Ergebnis-Hub mit allen Aktionen in den Viewport passt. */
function pb_hub_fit(ChromeCdp $cdp): array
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
        . ' return { vw: window.innerWidth, vh: window.innerHeight,'
        . '   scrollHeight: b.scrollHeight, clientHeight: b.clientHeight, scrollTop: b.scrollTop,'
        . '   noScroll: b.scrollHeight <= b.clientHeight + 1,'
        . '   dialog: { left: Math.round(dr.left), right: Math.round(dr.right), top: Math.round(dr.top), bottom: Math.round(dr.bottom) },'
        . '   dialogInView: dr.left >= -1 && dr.right <= window.innerWidth + 1 && dr.top >= -1 && dr.bottom <= window.innerHeight + 1,'
        . '   buttons: list,'
        . '   allButtonsInView: list.length > 0 && list.every(function(x){ return x.inView; }),'
        . '   allButtonsHit: list.length > 0 && list.every(function(x){ return x.hit; }) };'
        . '})()'
    );
    return is_array($res) ? $res : [];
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
        . ' var sub = h.querySelector("#result-hub-sub");'
        . ' var reward = h.querySelector(".result-hub-reward");'
        . ' var note = h.querySelector(".result-hub-note");'
        . ' var actions = Array.prototype.slice.call(h.querySelectorAll("button, a.btn")).map(function (b) { return b.textContent.trim(); });'
        . ' return { title: title ? title.textContent.trim() : "", subtitle: sub ? sub.textContent.trim() : "", stats: stats,'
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

    echo "\nDesktop: Modus-Tabs, Bühne und Erklärung\n";
    $cdp->navigate($baseUrl . '/games/pong/?e2e=1&difficulty=medium', '/games/pong/');
    $gate = $cdp->evaluate(
        '(function(){ var r = document.getElementById("pong-root"); return r ? r.getAttribute("data-e2e") : null; })()'
    );
    pb_check('E2E-Hook ist auf dem Testserver aktiv', $gate === '1', 'data-e2e=' . json_encode($gate));
    $ready = chrome_test_wait(
        $cdp,
        '(function(){ return !!window.__pongE2E && !!document.getElementById("pong-start")'
        . ' && !!document.getElementById("pong-canvas") && !!document.getElementById("pong-modes")'
        . ' && !document.getElementById("pong-menu"); })()',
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
    $sideBox = $layout['side'] ?? [];
    pb_check('Erklärung steht rechts neben der Bühne',
        is_array($sideBox) && (float)($sideBox['width'] ?? 0) >= 260
        && (float)($sideBox['left'] ?? 0) >= (float)($stage['right'] ?? 0) + 8
        && abs((float)($sideBox['top'] ?? 0) - (float)($stage['top'] ?? 9999)) <= 4
        && (float)($sideBox['right'] ?? 9999) <= (float)($layout['clientWidth'] ?? 0) + 1,
        json_encode($layout));
    pb_check('Canvas füllt die Bühne und die Seite läuft nicht über',
        abs((float)($canvas['width'] ?? 0) - (float)($stage['width'] ?? 0)) <= 2.5
        && abs((float)($canvas['height'] ?? 0) - (float)($stage['height'] ?? 0)) <= 2.5
        && (int)($layout['scrollWidth'] ?? 9999) <= (int)($layout['vw'] ?? 0) + 1,
        json_encode($layout));

    $menuState = $cdp->evaluate(
        '(function(){'
        . ' var modes = Array.prototype.slice.call(document.querySelectorAll("#pong-modes .pong-mode-btn"));'
        . ' var diffs = Array.prototype.slice.call(document.querySelectorAll("#pong-diff button.diff-btn"));'
        . ' return {'
        . '   modes: modes.map(function (b) { return { id: b.id, active: b.classList.contains("active"), selected: b.getAttribute("aria-selected"), text: b.textContent.replace(/\\s+/g, " ").trim() }; }),'
        . '   diffs: diffs.map(function (b) { return { diff: b.getAttribute("data-diff"), tag: b.tagName, active: b.classList.contains("active"), disabled: b.disabled, text: b.textContent.trim() }; }),'
        . '   start: document.getElementById("pong-start") ? document.getElementById("pong-start").textContent.trim() : "",'
        . '   startDisabled: document.getElementById("pong-start") ? document.getElementById("pong-start").disabled : true,'
        . '   aiHidden: !!(document.getElementById("pong-mode-ai") && document.getElementById("pong-mode-ai").hidden),'
        . '   vsHidden: !!(document.getElementById("pong-mode-vs") && document.getElementById("pong-mode-vs").hidden),'
        . '   bossLink: !!document.querySelector("#pong-diff a[href*=\\"shop.php?tab=boss\\"]")'
        . ' }; })()'
    );
    $modes = is_array($menuState['modes'] ?? null) ? $menuState['modes'] : [];
    $diffs = is_array($menuState['diffs'] ?? null) ? $menuState['diffs'] : [];
    pb_check('Modus-Tabs: Gegen Bot aktiv, Andere Spieler als Demnächst sichtbar',
        count($modes) === 2
        && ($modes[0]['id'] ?? '') === 'pong-tab-ai' && !empty($modes[0]['active']) && ($modes[0]['selected'] ?? '') === 'true'
        && str_contains((string)($modes[0]['text'] ?? ''), 'Gegen Bot')
        && ($modes[1]['id'] ?? '') === 'pong-tab-vs' && empty($modes[1]['active'])
        && str_contains((string)($modes[1]['text'] ?? ''), 'Andere Spieler')
        && str_contains((string)($modes[1]['text'] ?? ''), 'Demnächst')
        && empty($menuState['aiHidden']) && !empty($menuState['vsHidden']),
        json_encode($menuState));
    pb_check('Stufen Leicht/Mittel/Schwer, Boss gesperrt mit Shop-Link',
        count($diffs) === 3 && ($diffs[0]['diff'] ?? '') === 'easy' && ($diffs[1]['diff'] ?? '') === 'medium'
        && ($diffs[2]['diff'] ?? '') === 'hard' && !empty($diffs[1]['active'])
        && !empty($menuState['bossLink']),
        json_encode($menuState));
    pb_check('Startknopf ist sichtbar und aktiv', str_contains((string)($menuState['start'] ?? ''), 'Start') && empty($menuState['startDisabled']));

    $controlUi = $cdp->evaluate(
        '(function(){'
        . ' var radios = Array.prototype.slice.call(document.querySelectorAll(\'input[name="pong-control"]\'));'
        . ' var finish = document.getElementById("pong-finish");'
        . ' var hint = document.getElementById("pong-control-hint");'
        . ' return { radios: radios.map(function (r) { return { value: r.value, checked: r.checked }; }),'
        . '   finishText: finish ? finish.textContent.trim() : "", finishDisabled: finish ? finish.disabled : true,'
        . '   hint: hint ? hint.textContent.trim() : "" }; })()'
    );
    $radioList = is_array($controlUi['radios'] ?? null) ? $controlUi['radios'] : [];
    pb_check('Einstellungsmenü bietet Tastatur/Mausrad/Mausbewegung, Standard Tastatur',
        count($radioList) === 3 && ($radioList[0]['value'] ?? '') === 'keyboard' && !empty($radioList[0]['checked'])
        && ($radioList[1]['value'] ?? '') === 'wheel' && empty($radioList[1]['checked'])
        && ($radioList[2]['value'] ?? '') === 'mouse' && empty($radioList[2]['checked'])
        && str_contains((string)($controlUi['hint'] ?? ''), 'Steuerung: Tastatur'),
        json_encode($controlUi));
    pb_check('Runde-beenden-Knopf ist vorhanden und im Idle deaktiviert',
        str_contains((string)($controlUi['finishText'] ?? ''), 'Runde beenden') && !empty($controlUi['finishDisabled']),
        json_encode($controlUi));

    // Modus-Tab wechseln und zurück.
    pb_click_selector($cdp, '#pong-tab-vs');
    usleep(150000);
    $vsView = $cdp->evaluate(
        '(function(){ var ai = document.getElementById("pong-mode-ai"), vs = document.getElementById("pong-mode-vs");'
        . ' return { view: window.__pongE2E.state().view, aiHidden: !!(ai && ai.hidden), vsHidden: !!(vs && vs.hidden),'
        . '   tab: document.getElementById("pong-tab-vs").getAttribute("aria-selected") }; })()'
    );
    pb_check('Andere Spieler öffnet den Platzhalter mit Rückweg',
        is_array($vsView) && ($vsView['view'] ?? '') === 'players' && !empty($vsView['aiHidden'])
        && empty($vsView['vsHidden']) && ($vsView['tab'] ?? '') === 'true',
        json_encode($vsView));
    pb_click_selector($cdp, '#pong-vs-back');
    usleep(150000);
    $botBack = $cdp->evaluate(
        '(function(){ var s = window.__pongE2E.state();'
        . ' return { view: s.view, aiHidden: s.modeBotHidden, vsHidden: s.modePlayersHidden }; })()'
    );
    pb_check('Gegen Bot spielen führt zurück zum Bot-Modus',
        is_array($botBack) && ($botBack['view'] ?? '') === 'bot' && empty($botBack['aiHidden']) && !empty($botBack['vsHidden']),
        json_encode($botBack));

    // Stufenwahl per echtem Klick.
    pb_click_selector($cdp, '#pong-diff [data-diff="easy"]');
    usleep(150000);
    $afterEasy = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Stufenwahl wechselt auf Leicht', ($afterEasy['difficulty'] ?? '') === 'easy', json_encode($afterEasy));
    pb_click_selector($cdp, '#pong-diff [data-diff="medium"]');
    usleep(150000);
    $afterMedium = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Stufenwahl wechselt zurück auf Mittel', ($afterMedium['difficulty'] ?? '') === 'medium', json_encode($afterMedium));

    echo "\nDesktop: Start im Vollbild\n";
    pb_click_selector($cdp, '#pong-full');
    usleep(250000);
    $fsIdle = $cdp->evaluate(
        '(function(){ var r = document.getElementById("pong-root"); var s = document.getElementById("pong-start");'
        . ' var f = document.getElementById("pong-full"); var st = document.getElementById("pong-stage");'
        . ' var sr = st.getBoundingClientRect(); var br = s.getBoundingClientRect();'
        . ' var hit = document.elementFromPoint(br.left + br.width / 2, br.top + br.height / 2);'
        . ' return { fs: r.classList.contains("pong-fs"), lock: document.documentElement.classList.contains("pong-fs-open"),'
        . '   native: document.fullscreenElement === r,'
        . '   startVisible: !s.hidden && !s.disabled && s.offsetParent !== null && br.width > 0 && br.height > 0,'
        . '   startHit: !!hit && (hit === s || s.contains(hit)), fullText: f ? f.textContent.trim() : "",'
        . '   stageInView: sr.left >= -1 && sr.top >= -1 && sr.right <= window.innerWidth + 1 && sr.bottom <= window.innerHeight + 1,'
        . '   ratio: sr.height > 0 ? sr.width / sr.height : 0, toolbarAboveStage: br.bottom <= sr.top + 1 }; })()'
    );
    pb_check('Vollbild zeigt Shell, HUD und Startknopf sichtbar über der Bühne',
        is_array($fsIdle) && !empty($fsIdle['fs']) && !empty($fsIdle['lock']) && !empty($fsIdle['native'])
        && !empty($fsIdle['startVisible'])
        && !empty($fsIdle['startHit']) && str_contains((string)($fsIdle['fullText'] ?? ''), 'Vollbild beenden')
        && !empty($fsIdle['stageInView']) && abs((float)($fsIdle['ratio'] ?? 0) - 16 / 9) < 0.03
        && !empty($fsIdle['toolbarAboveStage']),
        json_encode($fsIdle));
    pb_click_selector($cdp, '#pong-start');
    $runningInFs = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); var r = document.getElementById("pong-root");'
        . ' return s.phase === "running" && !s.resultOpen && s.startDisabled && r.classList.contains("pong-fs") ? s : null; })()',
        15,
        'Start im Vollbild'
    );
    pb_check('Runde startet direkt im Vollbild', $runningInFs);
    pb_click_selector($cdp, '#pong-full');
    usleep(250000);
    $fsClosed = $cdp->evaluate(
        '(function(){ var r = document.getElementById("pong-root"); return { fs: r.classList.contains("pong-fs"),'
        . ' lock: document.documentElement.classList.contains("pong-fs-open"), fullText: document.getElementById("pong-full").textContent.trim() }; })()'
    );
    pb_check('Vollbild beenden bringt die normale Seite während der Runde zurück',
        is_array($fsClosed) && empty($fsClosed['fs']) && empty($fsClosed['lock'])
        && !str_contains((string)($fsClosed['fullText'] ?? ''), 'beenden'),
        json_encode($fsClosed));

    echo "\nDesktop: Start, Tastatur und Pointer\n";
    $running = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Runde startet per Klick und der Startknopf ist gesperrt',
        is_array($running) && ($running['phase'] ?? '') === 'running' && !empty($running['startDisabled']),
        json_encode($running));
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
    $pauseInfo = $cdp->evaluate(
        '(function(){ var s = window.__pongE2E.state(); var el = document.getElementById("pong-pause-countdown");'
        . ' return { text: el ? el.textContent.trim() : "", hidden: !!(el && el.hidden), phase: s.phase, pauseHidden: s.pauseHidden }; })()'
    );
    pb_check('Pause zeigt den Countdown für das automatische Rundenende',
        is_array($pauseInfo) && empty($pauseInfo['hidden']) && ($pauseInfo['phase'] ?? '') === 'paused'
        && preg_match('/endet automatisch in \d+ s\./', (string)($pauseInfo['text'] ?? '')) === 1,
        json_encode($pauseInfo));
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
        '(function(){ var r = document.getElementById("pong-root"); var s = document.getElementById("pong-start");'
        . ' var f = document.getElementById("pong-full"); var st = document.getElementById("pong-stage");'
        . ' var cr = document.getElementById("pong-canvas").getBoundingClientRect(); var sr = st.getBoundingClientRect();'
        . ' return { cls: r.classList.contains("pong-fs"), lock: document.documentElement.classList.contains("pong-fs-open"),'
        . '   native: document.fullscreenElement === r,'
        . '   toolbarVisible: s.offsetParent !== null && f.offsetParent !== null && f.textContent.indexOf("Vollbild beenden") !== -1,'
        . '   canvasRatio: cr.height > 0 ? cr.width / cr.height : 0,'
        . '   stageInView: sr.left >= -1 && sr.top >= -1 && sr.right <= window.innerWidth + 1 && sr.bottom <= window.innerHeight + 1 }; })()'
    );
    pb_check('Vollbild-Knopf aktiviert die Spiel-Shell mit sichtbarer Werkzeugleiste',
        is_array($fsOn) && !empty($fsOn['cls']) && !empty($fsOn['lock']) && !empty($fsOn['native'])
        && !empty($fsOn['toolbarVisible'])
        && abs((float)($fsOn['canvasRatio'] ?? 0) - 16 / 9) < 0.03 && !empty($fsOn['stageInView']),
        json_encode($fsOn));
    pb_click_selector($cdp, '#pong-full');
    usleep(250000);
    $fsOff = $cdp->evaluate(
        '(function(){ var r = document.getElementById("pong-root"); return { fs: r.classList.contains("pong-fs"),'
        . ' lock: document.documentElement.classList.contains("pong-fs-open") }; })()'
    );
    pb_check('Vollbild beenden stellt die normale Bühne wieder her',
        is_array($fsOff) && empty($fsOff['fs']) && empty($fsOff['lock']), json_encode($fsOff));

    // Erzwungener Fallback ohne Browser-Vollbild (iPhone/iPad): Start bleibt
    // sichtbar, die Seite scrollt nicht und Escape beendet das Vollbild.
    $fallbackEntered = $cdp->evaluate(
        '(function(){'
        . ' var r = document.getElementById("pong-root");'
        . ' window.__pbFullscreenReq = r.requestFullscreen;'
        . ' Object.defineProperty(document, "fullscreenEnabled", { configurable: true, get: function(){ return false; } });'
        . ' r.requestFullscreen = null;'
        . ' document.getElementById("pong-full").click();'
        . ' window.scrollTo(0, 0); window.scrollBy(0, 250);'
        . ' return { fs: r.classList.contains("pong-fs"), lock: document.documentElement.classList.contains("pong-fs-open"),'
        . '   native: document.fullscreenElement === r, scrollY: window.scrollY,'
        . '   fullText: document.getElementById("pong-full").textContent.trim(),'
        . '   startVisible: document.getElementById("pong-start").offsetParent !== null };'
        . '})()'
    );
    pb_check('Vollbild-Fallback sperrt Scroll und hält Start sichtbar',
        is_array($fallbackEntered) && !empty($fallbackEntered['fs']) && !empty($fallbackEntered['lock'])
        && empty($fallbackEntered['native']) && (int)($fallbackEntered['scrollY'] ?? -1) === 0
        && str_contains((string)($fallbackEntered['fullText'] ?? ''), 'Vollbild beenden')
        && !empty($fallbackEntered['startVisible']),
        json_encode($fallbackEntered));
    $phaseBeforeEsc = $cdp->evaluate('window.__pongE2E.state().phase');
    pb_key($cdp, 'Escape', 'Escape', 27, 'keyDown');
    pb_key($cdp, 'Escape', 'Escape', 27, 'keyUp');
    usleep(150000);
    $fallbackExited = $cdp->evaluate(
        '(function(){'
        . ' var r = document.getElementById("pong-root");'
        . ' var out = { fs: r.classList.contains("pong-fs"), lock: document.documentElement.classList.contains("pong-fs-open"),'
        . '   phase: window.__pongE2E.state().phase, fullText: document.getElementById("pong-full").textContent.trim() };'
        . ' r.requestFullscreen = window.__pbFullscreenReq; delete window.__pbFullscreenReq;'
        . ' delete document.fullscreenEnabled;'
        . ' return out;'
        . '})()'
    );
    pb_check('Escape beendet den Vollbild-Fallback, ohne die Runde zu pausieren',
        is_array($fallbackExited) && empty($fallbackExited['fs']) && empty($fallbackExited['lock'])
        && ($fallbackExited['phase'] ?? '') === $phaseBeforeEsc
        && !str_contains((string)($fallbackExited['fullText'] ?? ''), 'beenden'),
        json_encode([$phaseBeforeEsc, $fallbackExited]));

    // Spätes fullscreenchange nach dem Beenden (z. B. verspätete Browser-
    // Antwort) darf die Shell nicht wieder öffnen.
    $fsRace = $cdp->evaluate(
        '(function () {'
        . ' var b = document.getElementById("pong-full");'
        . ' var root = document.getElementById("pong-root");'
        . ' var orig = root.requestFullscreen;'
        . ' root.requestFullscreen = function () { return new Promise(function () {}); };'
        . ' b.click(); b.click();'
        . ' Object.defineProperty(document, "fullscreenElement", {'
        . '   configurable: true, get: function () { return root; }'
        . ' });'
        . ' document.dispatchEvent(new Event("fullscreenchange"));'
        . ' var out = { fs: root.classList.contains("pong-fs"),'
        . '   lock: document.documentElement.classList.contains("pong-fs-open"),'
        . '   fullText: b.textContent.trim() };'
        . ' delete document.fullscreenElement;'
        . ' root.requestFullscreen = orig;'
        . ' return out;'
        . '})()'
    );
    pb_check('Spätes Vollbild nach dem Beenden bleibt aus',
        is_array($fsRace) && empty($fsRace['fs']) && empty($fsRace['lock'])
        && !str_contains((string)($fsRace['fullText'] ?? ''), 'beenden'),
        json_encode($fsRace));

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
    $finishedState = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Ergebnis-Hub zeigt Sieg und 7:0',
        ($hub['title'] ?? '') === 'Sieg' && ($hub['stats']['Du'] ?? '') === '7' && ($hub['stats']['KI'] ?? '') === '0'
        && ($finishedState['endReason'] ?? '') === 'manual',
        json_encode([$hub, $finishedState]));
    pb_check('Ergebnis-Hub zeigt Belohnung und Aktionen',
        str_contains((string)($hub['reward'] ?? ''), '+45 Punkte')
        && in_array('Neue Runde', (array)($hub['actions'] ?? []), true)
        && in_array('Beenden', (array)($hub['actions'] ?? []), true),
        json_encode($hub));
    $scoreRow = db_row(
        'SELECT score_value, won, points_earned, xp_earned, detail FROM game_scores
          WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $pongGameId]
    );
    $scoreDetail = json_decode((string)($scoreRow['detail'] ?? ''), true) ?: [];
    pb_check('Server speichert die echte Wertung (45 Punkte, Bestwert 7, Sieg 7:0, end_tick)',
        (int)($scoreRow['score_value'] ?? 0) === 7 && (int)($scoreRow['won'] ?? 0) === 1
        && (int)($scoreRow['points_earned'] ?? 0) === 45 && (int)($scoreRow['xp_earned'] ?? 0) === 45
        && ($scoreDetail['outcome'] ?? '') === 'win' && (int)($scoreDetail['score_left'] ?? 0) === 7
        && (int)($scoreDetail['score_right'] ?? -1) === 0 && ($scoreDetail['verified'] ?? '') === 'server'
        && (int)($scoreDetail['end_tick'] ?? 0) === (int)($finishedState['ticks'] ?? -1)
        && ($scoreDetail['win_achieved'] ?? false) === true && ($scoreDetail['elite_achieved'] ?? true) === false,
        json_encode([$scoreRow, $scoreDetail, $finishedState]));
    $sessionRow = db_row('SELECT status, finished_at FROM game_sessions WHERE token = ?', [$restartToken]);
    pb_check('Session ist serverseitig abgerechnet',
        ($sessionRow['status'] ?? '') === 'finished' && ($sessionRow['finished_at'] ?? null) !== null,
        json_encode($sessionRow));

    echo "\nDesktop: Neue Runde und Beenden\n";
    $clickedNew = pb_click_hub_action($cdp, 'Neue Runde');
    pb_check('Neue-Runde-Knopf ist bedienbar', $clickedNew);
    $newRound = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && !s.resultOpen && s.startDisabled ? s : null; })()',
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

    // Tab-Wechsel während laufender Runde pausiert; P/Escape dürfen sie nicht unsichtbar fortsetzen.
    pb_click_selector($cdp, '#pong-tab-vs');
    usleep(150000);
    $tabPause = $cdp->evaluate(
        '(function(){ var s = window.__pongE2E.state();'
        . ' return { phase: s.phase, view: s.view, botHidden: s.modeBotHidden, vsHidden: s.modePlayersHidden,'
        . '   pauseHidden: s.pauseHidden, ticks: s.ticks }; })()'
    );
    pb_check('Wechsel zu Andere Spieler pausiert die laufende Runde',
        is_array($tabPause) && ($tabPause['phase'] ?? '') === 'paused' && ($tabPause['view'] ?? '') === 'players'
        && !empty($tabPause['botHidden']) && empty($tabPause['vsHidden']) && empty($tabPause['pauseHidden']),
        json_encode($tabPause));
    pb_key($cdp, 'p', 'KeyP', 80, 'keyDown');
    pb_key($cdp, 'p', 'KeyP', 80, 'keyUp');
    pb_key($cdp, 'Escape', 'Escape', 27, 'keyDown');
    pb_key($cdp, 'Escape', 'Escape', 27, 'keyUp');
    usleep(350000);
    $tabStill = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('P und Escape setzen die verborgene Runde nicht fort',
        ($tabStill['phase'] ?? '') === 'paused' && ($tabStill['view'] ?? '') === 'players'
        && (int)($tabStill['ticks'] ?? -1) === (int)($tabPause['ticks'] ?? -2),
        json_encode([$tabPause, $tabStill]));
    pb_click_selector($cdp, '#pong-vs-back');
    usleep(150000);
    $backToBot = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Zurück zu Gegen Bot zeigt die pausierte Runde weiter',
        ($backToBot['view'] ?? '') === 'bot' && ($backToBot['phase'] ?? '') === 'paused'
        && empty($backToBot['modeBotHidden']) && empty($backToBot['pauseHidden']),
        json_encode($backToBot));
    pb_click_selector($cdp, '#pong-resume');
    chrome_test_wait($cdp, 'window.__pongE2E.state().phase === "running"', 5, 'Weiter nach Tab-Wechsel');

    echo "\nDesktop: Manuelles Rundenende über Toolbar\n";
    $manualBefore = $cdp->evaluate('window.__pongE2E.state()');
    $manualToken = (string)($manualBefore['token'] ?? '');
    pb_check('Runde-beenden-Knopf ist während der Runde aktiv',
        empty($manualBefore['finishDisabled']) && empty($manualBefore['finishHidden']),
        json_encode($manualBefore));
    sleep(3);
    $manualTicks = (int)($cdp->evaluate('window.__pongE2E.state().ticks') ?? 0);
    pb_click_selector($cdp, '#pong-finish');
    $manualHubReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 10, 'manuelles Rundenende');
    $manualHub = pb_hub($cdp);
    pb_check('Runde beenden (Toolbar) öffnet den Ergebnis-Hub als „Runde beendet“',
        $manualHubReady && ($manualHub['title'] ?? '') === 'Runde beendet'
        && str_contains((string)($manualHub['subtitle'] ?? ''), 'Mittel')
        && in_array('Neue Runde', (array)($manualHub['actions'] ?? []), true)
        && in_array('Beenden', (array)($manualHub['actions'] ?? []), true),
        json_encode($manualHub));
    $manualRow = db_row(
        'SELECT score_value, won, points_earned, detail FROM game_scores
          WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $pongGameId]
    );
    $manualDetail = json_decode((string)($manualRow['detail'] ?? ''), true) ?: [];
    $manualDone = pb_wait_session_finished($manualToken);
    pb_check('Manuelles Ende wird serverseitig mit end_tick und Trostpunkten gewertet',
        $manualDone && (int)($manualDetail['end_tick'] ?? 0) >= $manualTicks && (int)($manualDetail['end_tick'] ?? 0) > 0
        && (int)($manualRow['won'] ?? 1) === 0 && (int)($manualRow['points_earned'] ?? 0) === 8
        && (int)($manualRow['score_value'] ?? -1) === (int)($manualDetail['score_left'] ?? -2)
        && (int)($manualDetail['score_left'] ?? 7) < 7,
        json_encode([$manualRow, $manualDetail, 'ticks' => $manualTicks]));

    echo "\nDesktop: Runde beenden aus der Pause\n";
    pb_click_hub_action($cdp, 'Neue Runde');
    chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && !s.resultOpen && s.startDisabled ? s : null; })()',
        15,
        'Neue Runde nach manuellem Ende'
    );
    sleep(3);
    $pauseEndToken = (string)($cdp->evaluate('window.__pongE2E.state().token') ?? '');
    pb_click_selector($cdp, '#pong-pause');
    chrome_test_wait($cdp, 'window.__pongE2E.state().phase === "paused"', 5, 'Pause');
    $pauseEndText = trim((string)$cdp->evaluate('document.getElementById("pong-pause-menu").textContent'));
    pb_check('Pause-Overlay bietet „Runde beenden“ statt Verwerfen', $pauseEndText === 'Runde beenden', $pauseEndText);
    pb_click_selector($cdp, '#pong-pause-menu');
    $pauseEndHubReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 10, 'Runde beenden aus Pause');
    $pauseEndHub = pb_hub($cdp);
    pb_check('Runde beenden aus der Pause zeigt Ergebnis-Hub und reicht die Runde ein',
        $pauseEndHubReady && ($pauseEndHub['title'] ?? '') === 'Runde beendet'
        && pb_wait_session_finished($pauseEndToken),
        json_encode($pauseEndHub));
    pb_click_hub_action($cdp, 'Beenden');
    chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "idle" && !s.resultOpen && !s.startDisabled && !s.modeBotHidden ? s : null; })()',
        5,
        'Beenden aus dem Ergebnis-Hub'
    );

    echo "\nDesktop: Endlosspiel über die Siegmarke hinaus\n";
    pb_click_selector($cdp, '#pong-start');
    chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && s.startDisabled ? s : null; })()',
        15,
        'Start für Endlosspiel'
    );
    sleep(3);
    $endlessBefore = $cdp->evaluate('window.__pongE2E.state()');
    $endlessToken = (string)($endlessBefore['token'] ?? '');
    $endlessSeed = (int)($endlessBefore['seed'] ?? 0);
    $endlessBackdated = pb_backdate_session($endlessToken, $endlessSeed, 'medium', false, 'win', ['stop_points' => 9]);
    pb_check('Session für die 9:0-Endlosrunde zurückdatiert', $endlessBackdated > 0, (string)$endlessBackdated);
    $endlessPlay = $cdp->evaluate('window.__pongE2E.autopilotPlay("win", { stop_points: 9 })');
    usleep(200000);
    $afterNine = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Runde läuft nach dem 7. Punkt weiter (9:0, Siegmarke gesetzt, kein Hub)',
        is_array($endlessPlay) && ($afterNine['phase'] ?? '') === 'running'
        && (int)($afterNine['scoreLeft'] ?? 0) === 9 && (int)($afterNine['scoreRight'] ?? -1) === 0
        && !empty($afterNine['winAchieved']) && empty($afterNine['resultOpen']),
        json_encode([$endlessPlay, $afterNine]));
    pb_click_selector($cdp, '#pong-finish');
    $endlessHubReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 10, 'Endlos-Runde beenden');
    $endlessHub = pb_hub($cdp);
    $endlessRow = db_row(
        'SELECT score_value, won, points_earned, detail FROM game_scores
          WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $pongGameId]
    );
    $endlessDetail = json_decode((string)($endlessRow['detail'] ?? ''), true) ?: [];
    pb_check('Manuelles Ende nach 9:0 wird als Sieg mit 45 Punkten und Bestwert 9 gewertet',
        $endlessHubReady && ($endlessHub['title'] ?? '') === 'Sieg'
        && ($endlessHub['stats']['Du'] ?? '') === '9' && ($endlessHub['stats']['KI'] ?? '') === '0'
        && str_contains((string)($endlessHub['reward'] ?? ''), '+45 Punkte')
        && (int)($endlessRow['score_value'] ?? 0) === 9 && (int)($endlessRow['won'] ?? 0) === 1
        && (int)($endlessRow['points_earned'] ?? 0) === 45
        && ($endlessDetail['win_achieved'] ?? false) === true
        && (int)($endlessDetail['score_left'] ?? 0) === 9 && (int)($endlessDetail['score_right'] ?? -1) === 0
        && pb_wait_session_finished($endlessToken),
        json_encode([$endlessHub, $endlessRow, $endlessDetail]));
    pb_click_hub_action($cdp, 'Beenden');
    chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "idle" && !s.resultOpen && !s.startDisabled && !s.modeBotHidden ? s : null; })()',
        5,
        'Beenden nach Endlosrunde'
    );

    echo "\nDesktop: Pause-Timeout mit Auto-Einreichung\n";
    pb_click_selector($cdp, '#pong-start');
    chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && s.startDisabled ? s : null; })()',
        15,
        'Start für Pause-Timeout'
    );
    sleep(3);
    $timeoutToken = (string)($cdp->evaluate('window.__pongE2E.state().token') ?? '');
    $timeoutTicks = (int)($cdp->evaluate('window.__pongE2E.state().ticks') ?? 0);
    $timeoutSet = $cdp->evaluate('window.__pongE2E.setPauseTimeout(350)');
    pb_click_selector($cdp, '#pong-pause');
    $timeoutPausedReady = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "paused" && !s.pauseCountdownHidden && /endet automatisch/.test(s.pauseCountdown) ? s : null; })()',
        5,
        'Pause mit Countdown'
    );
    $timeoutPaused = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Pause-Countdown ist sichtbar, verkürzter Test-Timeout ist gesetzt',
        $timeoutPausedReady && is_array($timeoutPaused) && ($timeoutPaused['phase'] ?? '') === 'paused'
        && empty($timeoutPaused['pauseCountdownHidden']) && (int)($timeoutPaused['pauseTimeoutMs'] ?? 0) === 350
        && str_contains((string)($timeoutPaused['pauseCountdown'] ?? ''), 'endet automatisch'),
        json_encode([$timeoutSet, $timeoutPaused]));
    $timeoutHubReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 10, 'Pause-Timeout');
    $timeoutState = $cdp->evaluate('window.__pongE2E.state()');
    $timeoutHub = pb_hub($cdp);
    $timeoutRow = db_row(
        'SELECT detail FROM game_scores WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $pongGameId]
    );
    $timeoutDetail = json_decode((string)($timeoutRow['detail'] ?? ''), true) ?: [];
    pb_check('Pause-Timeout beendet die Runde automatisch und reicht sie ein',
        $timeoutHubReady && ($timeoutState['phase'] ?? '') === 'over'
        && ($timeoutState['endReason'] ?? '') === 'pause_timeout'
        && ($timeoutHub['title'] ?? '') === 'Runde beendet'
        && str_contains((string)($timeoutHub['note'] ?? ''), 'Pause zu lange')
        && pb_wait_session_finished($timeoutToken)
        && (int)($timeoutDetail['end_tick'] ?? 0) >= $timeoutTicks && (int)($timeoutDetail['end_tick'] ?? 0) > 0,
        json_encode([$timeoutState, $timeoutHub, $timeoutDetail, 'ticks' => $timeoutTicks]));
    usleep(900000);
    $timeoutStillOpen = $cdp->evaluate(
        '(function(){ var s = window.__pongE2E.state(); return { phase: s.phase, resultOpen: s.resultOpen, startDisabled: s.startDisabled }; })()'
    );
    pb_check('Nach Pause-Timeout startet kein Schnellstart im Hintergrund',
        ($timeoutStillOpen['phase'] ?? '') === 'over' && !empty($timeoutStillOpen['resultOpen']) && !empty($timeoutStillOpen['startDisabled']),
        json_encode($timeoutStillOpen));
    pb_click_hub_action($cdp, 'Beenden');
    chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "idle" && !s.resultOpen && !s.startDisabled ? s : null; })()',
        5,
        'Beenden nach Pause-Timeout'
    );

    echo "\nDesktop: Seite verlassen reicht die Runde automatisch ein\n";
    pb_click_selector($cdp, '#pong-start');
    chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && s.startDisabled ? s : null; })()',
        15,
        'Start für Seite verlassen'
    );
    $leaveBefore = $cdp->evaluate('window.__pongE2E.state()');
    $leaveToken = (string)($leaveBefore['token'] ?? '');
    $leaveSeed = (int)($leaveBefore['seed'] ?? 0);
    $scoreCountBeforeLeave = (int)db_val('SELECT COUNT(*) FROM game_scores WHERE user_id = ?', [$userId]);

    // BFCache: pagehide mit persisted lässt die Runde am Leben und reicht nichts ein.
    $cdp->evaluate(
        'window.dispatchEvent(new PageTransitionEvent("pagehide", { persisted: true }));'
        . ' window.dispatchEvent(new PageTransitionEvent("pageshow", { persisted: true })); true'
    );
    usleep(300000);
    $bfcacheState = $cdp->evaluate('window.__pongE2E.state()');
    $bfcacheSession = db_row('SELECT status, finished_at FROM game_sessions WHERE token = ?', [$leaveToken]);
    pb_check('BFCache (pagehide persisted) reicht die Runde nicht ein und lässt sie weiterlaufen',
        ($bfcacheState['phase'] ?? '') === 'running' && ($bfcacheState['endReason'] ?? '') === ''
        && (string)($bfcacheSession['status'] ?? '') === 'active' && $bfcacheSession['finished_at'] === null
        && (int)db_val('SELECT COUNT(*) FROM game_scores WHERE user_id = ?', [$userId]) === $scoreCountBeforeLeave,
        json_encode([$bfcacheState, $bfcacheSession]));

    // Mindestspielzeit des Clients (3 echte Sekunden) abwarten, bevor die Runde verlassen wird.
    sleep(3);
    // 3000 Eingaben: rohes JSON > 64 KiB, kompakte keepalive-Nutzlast deutlich darunter.
    $leaveInputs = [];
    for ($t = 0; $t < 3000; $t++) {
        $leaveInputs[] = ['tick' => $t, 'y' => ($t % 2 === 0) ? 0 : 540000];
    }
    $leaveRawBytes = strlen((string)json_encode(['inputs' => $leaveInputs, 'end_tick' => 3000]));
    $leavePackBytes = strlen(pong_pack_inputs($leaveInputs));
    $leaveBaseReplay = pong_replay($leaveSeed, $leaveInputs, 'medium', 'ai', [], 3000, false);
    $leaveBackdate = (int)($leaveBaseReplay['duration'] ?? 0) + 10;
    dbq(
        'UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL ' . $leaveBackdate . ' SECOND) WHERE token = ?',
        [$leaveToken]
    );
    $leaveLoaded = $cdp->evaluate(
        'window.__pongE2E.loadInputs(Array.from({ length: 3000 }, function (_, i) { return { tick: i, y: i % 2 === 0 ? 0 : 540000 }; }), 3000)'
    );
    usleep(250000);
    $leaveBefore = $cdp->evaluate('window.__pongE2E.state()');
    $leaveTicks = (int)($leaveBefore['ticks'] ?? 0);
    $cdp->evaluate('window.dispatchEvent(new PageTransitionEvent("pagehide")); true');
    $leaveFinished = pb_wait_session_finished($leaveToken, 8.0);
    $leaveScoreCount = pb_wait_score_count($userId, $scoreCountBeforeLeave, 8.0);
    usleep(500000);
    $leaveState = $cdp->evaluate('window.__pongE2E.state()');
    $leaveRow = db_row(
        'SELECT score_value, won, detail FROM game_scores WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $pongGameId]
    );
    $leaveDetail = json_decode((string)($leaveRow['detail'] ?? ''), true) ?: [];
    $leaveEndTick = (int)($leaveDetail['end_tick'] ?? 0);
    $leaveReplay = pong_replay($leaveSeed, $leaveInputs, 'medium', 'ai', [], $leaveEndTick, false);
    $leaveScoreCountAfterWait = (int)db_val('SELECT COUNT(*) FROM game_scores WHERE user_id = ?', [$userId]);
    pb_check('Seite verlassen reicht 3000 Eingaben (> 64 KiB roh) kompakt per keepalive ein',
        $leaveLoaded === 3000 && $leaveRawBytes > 65536 && $leavePackBytes < 30000
        && $leaveFinished && $leaveScoreCount === $scoreCountBeforeLeave + 1
        && $leaveScoreCountAfterWait === $leaveScoreCount
        && ($leaveState['phase'] ?? '') === 'over' && ($leaveState['endReason'] ?? '') === 'pagehide'
        && $leaveEndTick >= $leaveTicks && $leaveEndTick <= $leaveTicks + 120
        && !empty($leaveReplay['ok'])
        && (int)($leaveDetail['score_left'] ?? -1) === (int)($leaveReplay['score_left'] ?? -2)
        && (int)($leaveDetail['score_right'] ?? -1) === (int)($leaveReplay['score_right'] ?? -2)
        && (int)($leaveDetail['hits'] ?? -1) === (int)($leaveReplay['hits'] ?? -2)
        && (int)($leaveRow['score_value'] ?? -1) === (int)($leaveDetail['score_left'] ?? -2)
        && ($leaveDetail['verified'] ?? '') === 'server',
        json_encode([$leaveState, $leaveRow, $leaveDetail, 'raw' => $leaveRawBytes, 'pack' => $leavePackBytes, 'ticks' => $leaveTicks]));

    echo "\nDesktop: Steuerung im Einstellungsmenü (Mausrad, Mausbewegung)\n";
    $cdp->navigate($baseUrl . '/games/pong/?e2e=1&difficulty=medium', '/games/pong/');
    $controlsReady = chrome_test_wait(
        $cdp,
        '(function(){ return !!window.__pongE2E && !document.getElementById("pong-start").disabled && window.__pongE2E.state().phase === "idle"; })()',
        15,
        'Pong-Seite für Steuerungstests'
    );
    pb_check('Pong-Seite für Steuerungstests ist bereit', $controlsReady);
    $controlsDefault = $cdp->evaluate(
        '(function(){ var s = window.__pongE2E.state(); var saved = null; try { saved = localStorage.getItem("nexus_pong_controls"); } catch (e) {}'
        . ' return { mode: s.controlMode, saved: saved, hint: document.getElementById("pong-control-hint").textContent.trim() }; })()'
    );
    pb_check('Standardsteuerung ist Tastatur',
        ($controlsDefault['mode'] ?? '') === 'keyboard' && str_contains((string)($controlsDefault['hint'] ?? ''), 'Tastatur'),
        json_encode($controlsDefault));

    pb_click_selector($cdp, '#pong-start');
    chrome_test_wait($cdp, 'window.__pongE2E.state().phase === "running"', 15, 'Runde für Steuerungstests');
    pb_click_selector($cdp, '.game-settings-btn');
    usleep(150000);
    $settingsOpen = $cdp->evaluate(
        '(function(){ var p = document.querySelector(".game-settings-panel"); return p ? !p.hidden : false; })()'
    );
    $settingsLabels = $cdp->evaluate(
        'Array.prototype.slice.call(document.querySelectorAll(\'input[name="pong-control"]\')).map(function (i) { var l = i.closest("label"); return l ? l.textContent.replace(/\\s+/g, " ").trim() : ""; })'
    );
    pb_check('Einstellungs-Popover öffnet die Steuerungsauswahl mit drei Optionen',
        $settingsOpen === true && is_array($settingsLabels) && count($settingsLabels) === 3
        && str_contains((string)($settingsLabels[0] ?? ''), 'Tastatur')
        && str_contains((string)($settingsLabels[1] ?? ''), 'Mausrad')
        && str_contains((string)($settingsLabels[2] ?? ''), 'Mausbewegung'),
        json_encode([$settingsOpen, $settingsLabels]));
    $clickedWheel = pb_click_control_mode($cdp, 'wheel');
    usleep(200000);
    $wheelMode = $cdp->evaluate(
        '(function(){ var s = window.__pongE2E.state(); var saved = null; try { saved = localStorage.getItem("nexus_pong_controls"); } catch (e) {}'
        . ' var input = document.querySelector(\'input[name="pong-control"][value="wheel"]\');'
        . ' return { mode: s.controlMode, saved: saved, hint: document.getElementById("pong-control-hint").textContent.trim(), checked: !!(input && input.checked) }; })()'
    );
    pb_check('Mausrad im Einstellungsmenü wird sofort aktiv und gespeichert',
        $clickedWheel && ($wheelMode['mode'] ?? '') === 'wheel' && ($wheelMode['saved'] ?? '') === 'wheel'
        && !empty($wheelMode['checked']) && str_contains((string)($wheelMode['hint'] ?? ''), 'Mausrad'),
        json_encode($wheelMode));
    pb_click_selector($cdp, '.game-settings-btn');
    usleep(150000);

    $canvasRect = $cdp->evaluate(
        '(function(){ var r = document.getElementById("pong-canvas").getBoundingClientRect();'
        . ' return { left: r.left, top: r.top, width: r.width, height: r.height }; })()'
    );
    $cx = (float)$canvasRect['left'] + (float)$canvasRect['width'] / 2;
    $cy = (float)$canvasRect['top'] + (float)$canvasRect['height'] / 2;
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mouseMoved', 'x' => $cx, 'y' => $cy, 'button' => 'none', 'buttons' => 0,
    ]);
    usleep(150000);
    $beforeWheel = $cdp->evaluate('window.__pongE2E.state()');
    $scrollBefore = $cdp->evaluate('window.scrollY');
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mouseWheel', 'x' => $cx, 'y' => $cy, 'deltaX' => 0, 'deltaY' => 120,
    ]);
    usleep(350000);
    $afterWheelDown = $cdp->evaluate('window.__pongE2E.state()');
    $scrollAfter = $cdp->evaluate('window.scrollY');
    pb_check('Mausrad nach unten bewegt den Schläger fein nach unten',
        (int)($afterWheelDown['target'] ?? 0) > (int)($beforeWheel['target'] ?? 0)
        && (int)($afterWheelDown['leftY'] ?? 0) > (int)($beforeWheel['leftY'] ?? 0)
        && (int)($afterWheelDown['inputs'] ?? 0) > (int)($beforeWheel['inputs'] ?? 0),
        json_encode([$beforeWheel, $afterWheelDown]));
    pb_check('Mausrad über dem Spielfeld scrollt die Seite nicht',
        $scrollBefore === $scrollAfter, $scrollBefore . ' → ' . $scrollAfter);
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mouseWheel', 'x' => $cx, 'y' => $cy, 'deltaX' => 0, 'deltaY' => -120,
    ]);
    usleep(350000);
    $afterWheelUp = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Mausrad nach oben bewegt den Schläger nach oben',
        (int)($afterWheelUp['target'] ?? 0) < (int)($afterWheelDown['target'] ?? 0),
        json_encode([$afterWheelDown, $afterWheelUp]));

    // Mausrad bleibt nach dem Neuladen erhalten.
    $cdp->navigate($baseUrl . '/games/pong/?e2e=1&difficulty=medium', '/games/pong/');
    $reloadReady = chrome_test_wait(
        $cdp,
        '(function(){ return !!window.__pongE2E && !document.getElementById("pong-start").disabled && window.__pongE2E.state().phase === "idle"; })()',
        15,
        'Neuladen nach Steuerungswahl'
    );
    $wheelPersist = $cdp->evaluate(
        '(function(){ var s = window.__pongE2E.state(); var input = document.querySelector(\'input[name="pong-control"][value="wheel"]\');'
        . ' return { mode: s.controlMode, checked: !!(input && input.checked), hint: document.getElementById("pong-control-hint").textContent.trim() }; })()'
    );
    pb_check('Mausrad-Steuerung bleibt nach Neuladen erhalten',
        $reloadReady && ($wheelPersist['mode'] ?? '') === 'wheel' && !empty($wheelPersist['checked'])
        && str_contains((string)($wheelPersist['hint'] ?? ''), 'Mausrad'),
        json_encode($wheelPersist));

    // Mausbewegung: Schläger folgt dem Zeiger ohne Klicken; Wechsel zurück zur Tastatur mitten in der Runde.
    pb_click_selector($cdp, '#pong-start');
    chrome_test_wait($cdp, 'window.__pongE2E.state().phase === "running"', 15, 'Runde für Mausbewegung');
    pb_click_selector($cdp, '.game-settings-btn');
    usleep(150000);
    $clickedMouse = pb_click_control_mode($cdp, 'mouse');
    usleep(200000);
    $mouseMode = $cdp->evaluate(
        '(function(){ var s = window.__pongE2E.state(); var saved = null; try { saved = localStorage.getItem("nexus_pong_controls"); } catch (e) {}'
        . ' return { mode: s.controlMode, saved: saved, hint: document.getElementById("pong-control-hint").textContent.trim() }; })()'
    );
    pb_check('Mausbewegung im Einstellungsmenü wird sofort aktiv',
        $clickedMouse && ($mouseMode['mode'] ?? '') === 'mouse' && ($mouseMode['saved'] ?? '') === 'mouse'
        && str_contains((string)($mouseMode['hint'] ?? ''), 'Mausbewegung'),
        json_encode($mouseMode));
    pb_click_selector($cdp, '.game-settings-btn');
    usleep(150000);
    // Canvas mittig in den Viewport holen, damit auch die untere Zeigerposition im Spielfeld liegt.
    $cdp->evaluate('document.getElementById("pong-canvas").scrollIntoView({block:"center", inline:"center", behavior:"instant"})');
    usleep(250000);

    $canvasRect = $cdp->evaluate(
        '(function(){ var r = document.getElementById("pong-canvas").getBoundingClientRect();'
        . ' return { left: r.left, top: r.top, width: r.width, height: r.height }; })()'
    );
    $cx = (float)$canvasRect['left'] + (float)$canvasRect['width'] / 2;
    $topY = (float)$canvasRect['top'] + (float)$canvasRect['height'] * 0.15;
    $bottomY = (float)$canvasRect['top'] + (float)$canvasRect['height'] * 0.85;
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mouseMoved', 'x' => $cx, 'y' => $cy, 'button' => 'none', 'buttons' => 0,
    ]);
    usleep(200000);
    $beforeHover = $cdp->evaluate('window.__pongE2E.state()');
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mouseMoved', 'x' => $cx, 'y' => $topY, 'button' => 'none', 'buttons' => 0,
    ]);
    usleep(350000);
    $afterHoverTop = $cdp->evaluate('window.__pongE2E.state()');
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mouseMoved', 'x' => $cx, 'y' => $bottomY, 'button' => 'none', 'buttons' => 0,
    ]);
    usleep(350000);
    $afterHoverBottom = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Mausbewegung bewegt den Schläger ohne Klicken nach oben und unten',
        (int)($afterHoverTop['leftY'] ?? 0) < (int)($beforeHover['leftY'] ?? 0)
        && (int)($afterHoverBottom['leftY'] ?? 0) > (int)($afterHoverTop['leftY'] ?? 0)
        && (int)($afterHoverBottom['inputs'] ?? 0) > (int)($beforeHover['inputs'] ?? 0),
        json_encode([$beforeHover, $afterHoverTop, $afterHoverBottom]));

    pb_click_selector($cdp, '.game-settings-btn');
    usleep(150000);
    $clickedKeyboard = pb_click_control_mode($cdp, 'keyboard');
    usleep(200000);
    $keyboardMode = $cdp->evaluate(
        '(function(){ var s = window.__pongE2E.state(); var saved = null; try { saved = localStorage.getItem("nexus_pong_controls"); } catch (e) {}'
        . ' return { mode: s.controlMode, saved: saved, hint: document.getElementById("pong-control-hint").textContent.trim() }; })()'
    );
    pb_check('Wechsel zurück zur Tastatur mitten in der Runde wird sofort aktiv',
        $clickedKeyboard && ($keyboardMode['mode'] ?? '') === 'keyboard' && ($keyboardMode['saved'] ?? '') === 'keyboard'
        && str_contains((string)($keyboardMode['hint'] ?? ''), 'Tastatur'),
        json_encode($keyboardMode));
    pb_click_selector($cdp, '.game-settings-btn');
    usleep(150000);
    $beforeNoWheel = $cdp->evaluate('window.__pongE2E.state()');
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mouseWheel', 'x' => $cx, 'y' => $cy, 'deltaX' => 0, 'deltaY' => 120,
    ]);
    usleep(250000);
    $afterNoWheel = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Tastaturmodus ignoriert das Mausrad',
        (int)($afterNoWheel['target'] ?? -1) === (int)($beforeNoWheel['target'] ?? -2),
        json_encode([$beforeNoWheel, $afterNoWheel]));
    $beforeKeyAgain = $cdp->evaluate('window.__pongE2E.state()');
    pb_key($cdp, 'ArrowDown', 'ArrowDown', 40, 'keyDown');
    usleep(300000);
    pb_key($cdp, 'ArrowDown', 'ArrowDown', 40, 'keyUp');
    usleep(100000);
    $afterKeyAgain = $cdp->evaluate('window.__pongE2E.state()');
    pb_check('Tastatur bewegt den Schläger nach dem Zurückwechseln wieder',
        (int)($afterKeyAgain['leftY'] ?? 0) > (int)($beforeKeyAgain['leftY'] ?? 0),
        json_encode([$beforeKeyAgain, $afterKeyAgain]));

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
    pb_check('Daily ist ein festes Match bis 7 ohne Runde-beenden-Knopf',
        ($dailyState['endAtTarget'] ?? false) === true && !empty($dailyState['finishHidden']),
        json_encode($dailyState));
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
        && in_array('Beenden', (array)($dailyHub['actions'] ?? []), true),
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

    echo "\nDesktop: Boss-Ergebnis (20:0, Meister 100:0, Niederlage)\n";
    dbq(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
         SELECT ?, CONCAT("boss:", id), "boss", 0, NOW() FROM games WHERE game_key = "pong"',
        [$userId]
    );
    $cdp->navigate($baseUrl . '/games/pong/?e2e=1&difficulty=boss&boss=1', '/games/pong/');
    $bossReady = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E && window.__pongE2E.state();'
        . ' var goal = document.getElementById("pong-boss-goal");'
        . ' return !!s && s.difficulty === "boss" && !s.modeBotHidden && !s.startDisabled'
        . ' && s.bossTarget === 20 && s.bossEliteRequired === 100'
        . ' && !!goal && !goal.hidden && /20/.test(goal.textContent) && /100/.test(goal.textContent)'
        . ' && !!document.querySelector("#pong-diff button[data-diff=boss]"); })()',
        15,
        'Boss-Menü'
    );
    $bossGoalText = trim((string)$cdp->evaluate('document.getElementById("pong-boss-goal").textContent.replace(/\\s+/g, " ")'));
    pb_check('Boss-Stufe ist wählbar und nennt 20:0 sowie Meister 100 mit max. 10 Gegentoren',
        $bossReady && str_contains($bossGoalText, '20 Punkte ohne Gegentor')
        && str_contains($bossGoalText, '100 Punkte mit höchstens 10 Gegentoren'),
        $bossGoalText);
    pb_click_selector($cdp, '#pong-start');
    $bossRunning = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && s.difficulty === "boss" && !s.resultOpen && s.startDisabled ? s : null; })()',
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
    pb_check('Boss-Sieg 20:0 wird über den Testhook beendet', $bossFinish === true);
    $bossHubReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 20, 'Boss-Ergebnis');
    pb_check('Boss-Ergebnis-Hub wird angezeigt', $bossHubReady);
    $bossHub = pb_hub($cdp);
    pb_check('Boss 20:0 zeigt „Boss bezwungen“ (noch nicht Meister) und +140 Punkte',
        ($bossHub['title'] ?? '') === 'Boss bezwungen'
        && str_contains((string)($bossHub['reward'] ?? ''), '+140 Punkte')
        && ($bossHub['stats']['Meister erreicht'] ?? '') === '–'
        && ($bossHub['stats']['Boss-Ziel'] ?? '') === '20'
        && ($bossHub['stats']['Meister-Ziel'] ?? '') === '100'
        && ($bossHub['stats']['Du'] ?? '') === '20' && ($bossHub['stats']['KI'] ?? '') === '0',
        json_encode($bossHub));
    $bossRow = db_row(
        'SELECT score_value, aux_value, won, detail FROM game_scores WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $pongGameId]
    );
    $bossRowDetail = json_decode((string)($bossRow['detail'] ?? ''), true) ?: [];
    $bossEliteAch = (int)db_val(
        'SELECT COUNT(*) FROM user_achievements ua JOIN achievements a ON a.id = ua.achievement_id WHERE ua.user_id = ? AND a.ach_key = "boss_pong_elite"',
        [$userId]
    );
    pb_check('Boss 20:0 speichert 20 eigene Punkte, Boss-Sieg ohne Meister-Flag',
        (int)($bossRow['score_value'] ?? 0) === 20 && ((int)($bossRow['aux_value'] ?? 0) & 2) === 0
        && ((int)($bossRow['aux_value'] ?? 0) & 1) === 1 && (int)($bossRow['won'] ?? 0) === 1
        && ($bossRowDetail['win_achieved'] ?? false) === true && ($bossRowDetail['elite_achieved'] ?? true) === false
        && $bossEliteAch === 0,
        json_encode([$bossRow, $bossRowDetail, 'elite_ach' => $bossEliteAch]));

    // Boss-Meister: 100:0.
    pb_click_hub_action($cdp, 'Neue Runde');
    $masterRunning = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && s.difficulty === "boss" && !s.resultOpen && s.startDisabled ? s : null; })()',
        15,
        'Boss-Meister starten'
    );
    pb_check('Neue Runde startet direkt wieder den Boss', $masterRunning);
    $masterState = $cdp->evaluate('window.__pongE2E.state()');
    $masterToken = (string)($masterState['token'] ?? '');
    $masterSeed = (int)($masterState['seed'] ?? 0);
    $masterBackdated = pb_backdate_session($masterToken, $masterSeed, 'boss', false, 'win', ['stop_points' => 100]);
    pb_check('Meister-Session für 100 Punkte ausreichend zurückdatiert', $masterBackdated > 0, (string)$masterBackdated);
    sleep(4);
    $masterFinish = $cdp->evaluate('window.__pongE2E.autopilotFinish("win", { stop_points: 100 })');
    pb_check('Boss-Meister 100:0 wird über den Testhook beendet', $masterFinish === true);
    $masterHubReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 30, 'Boss-Meister-Ergebnis');
    pb_check('Boss-Meister-Ergebnis-Hub wird angezeigt', $masterHubReady);
    $masterHub = pb_hub($cdp);
    pb_check('Boss 100:0 zeigt Boss-Meister, Meister erreicht Ja und +140 Punkte',
        ($masterHub['title'] ?? '') === 'Boss-Meister'
        && str_contains((string)($masterHub['reward'] ?? ''), '+140 Punkte')
        && ($masterHub['stats']['Meister erreicht'] ?? '') === 'Ja'
        && ($masterHub['stats']['Boss-Ziel'] ?? '') === '20'
        && ($masterHub['stats']['Meister-Ziel'] ?? '') === '100'
        && ($masterHub['stats']['Du'] ?? '') === '100' && ($masterHub['stats']['KI'] ?? '') === '0',
        json_encode($masterHub));
    $masterRow = db_row(
        'SELECT score_value, aux_value, won, detail FROM game_scores WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $pongGameId]
    );
    $masterRowDetail = json_decode((string)($masterRow['detail'] ?? ''), true) ?: [];
    $eliteAchAfter = (int)db_val(
        'SELECT COUNT(*) FROM user_achievements ua JOIN achievements a ON a.id = ua.achievement_id WHERE ua.user_id = ? AND a.ach_key = "boss_pong_elite"',
        [$userId]
    );
    $titleOwned = (int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key = "title_pong_boss"', [$userId]);
    pb_check('Boss 100:0 speichert 100 Punkte, Meister-Flag, Erfolg und Titel',
        (int)($masterRow['score_value'] ?? 0) === 100 && ((int)($masterRow['aux_value'] ?? 0) & 2) === 2
        && (int)($masterRow['won'] ?? 0) === 1
        && ($masterRowDetail['win_achieved'] ?? false) === true && ($masterRowDetail['elite_achieved'] ?? false) === true
        && $eliteAchAfter === 1 && $titleOwned === 1,
        json_encode([$masterRow, $masterRowDetail, 'elite_ach' => $eliteAchAfter, 'title' => $titleOwned]));

    // Boss-Niederlage.
    pb_click_hub_action($cdp, 'Neue Runde');
    $bossLossRunning = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && s.difficulty === "boss" && !s.resultOpen && s.startDisabled ? s : null; })()',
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
    pb_check('Boss-Niederlage zeigt „Boss-Runde beendet“, Meister – und +10 Punkte',
        ($bossLossHub['title'] ?? '') === 'Boss-Runde beendet'
        && str_contains((string)($bossLossHub['reward'] ?? ''), '+10 Punkte')
        && ($bossLossHub['stats']['Meister erreicht'] ?? '') === '–'
        && ($bossLossHub['stats']['Boss-Ziel'] ?? '') === '20',
        json_encode($bossLossHub));
    $bossLossRow = db_row(
        'SELECT score_value, aux_value, won, detail FROM game_scores WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $pongGameId]
    );
    $bossLossDetail = json_decode((string)($bossLossRow['detail'] ?? ''), true) ?: [];
    pb_check('Boss-Niederlage speichert eigene Punkte, 10 Punkte und kein Flag 2',
        ((int)($bossLossRow['aux_value'] ?? 0) & 2) === 0 && (int)($bossLossRow['won'] ?? 1) === 0
        && (int)($bossLossRow['score_value'] ?? -1) === (int)($bossLossDetail['score_left'] ?? -2)
        && (int)($bossLossDetail['score_left'] ?? 99) < 20 && (int)($bossLossDetail['score_right'] ?? 0) === 20,
        json_encode([$bossLossRow, $bossLossDetail]));

    $clickedEnd = pb_click_hub_action($cdp, 'Beenden');
    pb_check('Beenden-Knopf im Ergebnis-Hub ist bedienbar', $clickedEnd);
    $afterEnd = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "idle" && !s.resultOpen && !s.startDisabled && !s.modeBotHidden ? s : null; })()',
        5,
        'Beenden'
    );
    pb_check('Beenden aus dem Ergebnis-Hub führt zurück zur Auswahl mit Startknopf', $afterEnd);

    echo "\nDesktop: Ergebnis-Hub im Vollbild\n";
    pb_click_selector($cdp, '#pong-start');
    chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && s.startDisabled ? s : null; })()',
        15,
        'Start für Vollbild-Hub'
    );
    $hubFsState = $cdp->evaluate('window.__pongE2E.state()');
    $hubFsToken = (string)($hubFsState['token'] ?? '');
    $hubFsSeed = (int)($hubFsState['seed'] ?? 0);
    $hubFsBackdated = pb_backdate_session($hubFsToken, $hubFsSeed, 'medium', false);
    pb_check('Session für den Ergebnis-Hub im Vollbild zurückdatiert', $hubFsBackdated > 0, (string)$hubFsBackdated);
    sleep(4);
    pb_click_selector($cdp, '#pong-full');
    usleep(250000);
    $hubFsFull = $cdp->evaluate(
        '(function(){ var r = document.getElementById("pong-root");'
        . ' return { fs: r.classList.contains("pong-fs"), native: document.fullscreenElement === r }; })()'
    );
    pb_check('Vollbild vor dem Rundenende ist aktiv',
        is_array($hubFsFull) && !empty($hubFsFull['fs']) && !empty($hubFsFull['native']), json_encode($hubFsFull));
    $hubFsFinished = $cdp->evaluate('window.__pongE2E.autopilotFinish()');
    $hubFsReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 20, 'Ergebnis-Hub im Vollbild');
    $hubFsUi = $cdp->evaluate(
        '(function(){'
        . ' var r = document.getElementById("pong-root"); var stage = document.getElementById("pong-stage");'
        . ' var hub = document.querySelector(".result-hub-backdrop"); var dialog = document.querySelector(".result-hub");'
        . ' var tb = document.querySelector(".pong-toolbar"); var full = document.getElementById("pong-full");'
        . ' var dr = dialog ? dialog.getBoundingClientRect() : null;'
        . ' return { fs: r.classList.contains("pong-fs"), hub: !!hub, hubInStage: !!(hub && stage && stage.contains(hub)),'
        . '   toolbarInert: !!(tb && tb.inert), buttonInert: !!(full && (full.inert || full.closest("[inert]"))),'
        . '   dialogInView: !!dr && dr.left >= 0 && dr.right <= window.innerWidth + 1 && dr.top >= 0 && dr.bottom <= window.innerHeight + 1,'
        . '   vw: window.innerWidth, vh: window.innerHeight };'
        . '})()'
    );
    pb_check('Ergebnis-Hub erscheint im Vollbild innerhalb des Viewports, Werkzeugleiste bleibt gesperrt',
        $hubFsReady && $hubFsFinished === true && is_array($hubFsUi) && !empty($hubFsUi['fs'])
        && !empty($hubFsUi['hub']) && !empty($hubFsUi['hubInStage']) && !empty($hubFsUi['toolbarInert'])
        && !empty($hubFsUi['buttonInert']) && !empty($hubFsUi['dialogInView']),
        json_encode([$hubFsFinished, $hubFsUi]));
    $hubFsEndClick = pb_click_hub_action($cdp, 'Beenden');
    $hubFsIdle = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "idle" && !s.resultOpen && !s.startDisabled ? s : null; })()',
        5,
        'Beenden im Vollbild-Hub'
    );
    pb_check('Beenden im Ergebnis-Hub schließt den Dialog im Vollbild',
        $hubFsEndClick && $hubFsIdle
        && $cdp->evaluate('document.getElementById("pong-root").classList.contains("pong-fs")') === true,
        json_encode($hubFsIdle));
    pb_click_selector($cdp, '#pong-full');
    usleep(250000);
    $hubFsExit = $cdp->evaluate(
        '(function(){ var r = document.getElementById("pong-root"); return { fs: r.classList.contains("pong-fs"),'
        . ' lock: document.documentElement.classList.contains("pong-fs-open"), fullText: document.getElementById("pong-full").textContent.trim() }; })()'
    );
    pb_check('Nach dem Ergebnis-Hub lässt sich das Vollbild über den Knopf beenden',
        is_array($hubFsExit) && empty($hubFsExit['fs']) && empty($hubFsExit['lock'])
        && !str_contains((string)($hubFsExit['fullText'] ?? ''), 'beenden'),
        json_encode($hubFsExit));

    echo "\nMobil (angemeldet): Ergebnis-Hub im Hochformat\n";
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 390, 'height' => 844, 'deviceScaleFactor' => 2, 'mobile' => true,
    ]);
    $cdp->navigate($baseUrl . '/games/pong/?e2e=1&difficulty=medium', '/games/pong/');
    $loggedMobileReady = chrome_test_wait(
        $cdp,
        '!!window.__pongE2E && !!document.getElementById("pong-start") && !document.getElementById("pong-start").disabled',
        15,
        'angemeldete Pong-Seite im Hochformat'
    );
    $cdp->evaluate('(function(){ var c = document.getElementById("cookie-notice"); if (c) c.remove(); return true; })()');
    pb_click_selector($cdp, '#pong-start');
    $loggedMobileRunning = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && s.startDisabled ? s : null; })()',
        15,
        'angemeldete Runde im Hochformat'
    );
    $loggedMobileState = $cdp->evaluate('window.__pongE2E.state()');
    $loggedMobileToken = (string)($loggedMobileState['token'] ?? '');
    $loggedMobileSeed = (int)($loggedMobileState['seed'] ?? 0);
    $loggedMobileBackdated = pb_backdate_session($loggedMobileToken, $loggedMobileSeed, 'medium', false);
    pb_check('Session für den angemeldeten Hochformat-Hub zurückdatiert', $loggedMobileBackdated > 0, (string)$loggedMobileBackdated);
    sleep(4);
    $loggedMobileFinish = $cdp->evaluate('window.__pongE2E.autopilotFinish("win")');
    $loggedMobileHubReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 20, 'angemeldeter Hochformat-Hub');
    $loggedMobileHub = pb_hub($cdp);
    $loggedMobileFit = pb_hub_fit($cdp);
    $loggedMobileOdd = $cdp->evaluate(
        '(function(){ var d = document.querySelector(".result-hub"); if (!d) return null;'
        . ' var row = d.querySelector(".result-hub-actions"); var btns = Array.prototype.slice.call(row.querySelectorAll(".btn"));'
        . ' if (btns.length % 2 === 0) return { odd: false, count: btns.length };'
        . ' var rr = row.getBoundingClientRect(); var last = btns[btns.length - 1].getBoundingClientRect();'
        . ' return { odd: true, count: btns.length, fullWidth: last.left <= rr.left + 2 && last.right >= rr.right - 2 }; })()'
    );
    pb_check('Angemeldeter Ergebnis-Hub im Hochformat zeigt fünf Aktionen ohne Scrollen, die letzte über die volle Breite',
        $loggedMobileReady && $loggedMobileRunning && $loggedMobileFinish === true && $loggedMobileHubReady
        && is_array($loggedMobileOdd) && ($loggedMobileOdd['count'] ?? 0) === 5
        && !empty($loggedMobileOdd['odd']) && !empty($loggedMobileOdd['fullWidth'])
        && !empty($loggedMobileFit['allButtonsInView']) && !empty($loggedMobileFit['allButtonsHit'])
        && !empty($loggedMobileFit['noScroll']) && !empty($loggedMobileFit['dialogInView']),
        json_encode([$loggedMobileHub, $loggedMobileFit, $loggedMobileOdd]));
    $loggedMobileEnd = pb_click_hub_action($cdp, 'Beenden');
    $loggedMobileIdle = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "idle" && !s.resultOpen ? s : null; })()',
        5,
        'Beenden im angemeldeten Hochformat-Hub'
    );
    pb_check('Beenden im angemeldeten Hochformat-Hub führt zurück zur Auswahl', $loggedMobileEnd && $loggedMobileIdle);
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 1280, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);

    echo "\nGastmodus\n";
    $cdp->call('Network.clearBrowserCookies');
    $cdp->navigate($baseUrl . '/games/pong/?e2e=1&difficulty=medium', '/games/pong/');
    $guestReady = chrome_test_wait(
        $cdp,
        '(function(){ return !!(window.Platform && Platform.isGuest) && !!window.__pongE2E'
        . ' && !document.getElementById("pong-start").disabled && !document.getElementById("pong-mode-ai").hidden; })()',
        15,
        'Gastseite'
    );
    pb_check('Gastmodus lädt ohne Anmeldung', $guestReady);
    $guestBanner = $cdp->evaluate(
        '(function(){ var b = document.querySelector(".guest-banner"); return b && !b.hidden ? b.textContent.trim() : ""; })()'
    );
    pb_check('Gast-Banner wird angezeigt', is_string($guestBanner) && str_contains($guestBanner, 'Gastmodus'), (string)$guestBanner);
    pb_check('Gast-Bestwert ist 0', trim((string)$cdp->evaluate('document.getElementById("pong-best").textContent')) === '0');
    pb_click_selector($cdp, '.game-settings-btn');
    usleep(150000);
    $guestWheelClicked = pb_click_control_mode($cdp, 'wheel');
    usleep(200000);
    $guestControl = $cdp->evaluate(
        '(function(){ var s = window.__pongE2E.state(); var saved = null; try { saved = localStorage.getItem("nexus_pong_controls"); } catch (e) {}'
        . ' return { mode: s.controlMode, saved: saved }; })()'
    );
    pb_check('Gast kann die Steuerung im Einstellungsmenü wechseln (localStorage)',
        $guestWheelClicked && ($guestControl['mode'] ?? '') === 'wheel' && ($guestControl['saved'] ?? '') === 'wheel',
        json_encode($guestControl));
    pb_click_selector($cdp, '.game-settings-btn');
    usleep(150000);
    pb_click_selector($cdp, '#pong-start');
    $guestRunning = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "running" && !s.resultOpen && s.startDisabled ? s : null; })()',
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

    echo "\nMobil: 390 px, Modus-Tabs, Bühne und Touch-Steuerung\n";
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 390, 'height' => 844, 'deviceScaleFactor' => 2, 'mobile' => true,
    ]);
    $cdp->call('Emulation.setTouchEmulationEnabled', ['enabled' => true, 'maxTouchPoints' => 1]);
    $cdp->navigate($baseUrl . '/games/pong/?e2e=1&difficulty=easy', '/games/pong/');
    $mobileReady = chrome_test_wait(
        $cdp,
        '!!window.__pongE2E && !!document.getElementById("pong-start") && !document.getElementById("pong-start").disabled && !document.getElementById("pong-mode-ai").hidden',
        15,
        'mobile Pong-Seite'
    );
    pb_check('Pong-Seite lädt auf dem Handy', $mobileReady);
    $mobileLayout = pb_layout($cdp);
    $mStage = $mobileLayout['stage'] ?? [];
    $mCanvas = $mobileLayout['canvas'] ?? [];
    $mSide = $mobileLayout['side'] ?? [];
    $mTabs = $mobileLayout['tabs'] ?? [];
    $mRatio = ($mCanvas['height'] ?? 0) > 0 ? (float)$mCanvas['width'] / (float)$mCanvas['height'] : 0;
    pb_check('Mobile Bühne passt in die Breite, Canvas bleibt 16:9 und nichts läuft über',
        abs($mRatio - 16 / 9) < 0.03
        && (float)($mStage['left'] ?? -1) >= -1 && (float)($mStage['right'] ?? 9999) <= 391
        && (float)($mStage['width'] ?? 0) >= 340
        && (float)($mStage['height'] ?? 0) >= 180
        && (int)($mobileLayout['scrollWidth'] ?? 9999) <= 391,
        json_encode($mobileLayout));
    $mStart = $mobileLayout['start'] ?? [];
    pb_check('Modus-Tabs, Startknopf und Erklärung passen auf dem Handy in die Breite',
        is_array($mTabs) && (float)($mTabs['left'] ?? -1) >= 0 && (float)($mTabs['right'] ?? 9999) <= 390
        && (float)($mStart['left'] ?? -1) >= 0 && (float)($mStart['right'] ?? 9999) <= 390
        && (float)($mStart['top'] ?? -1) >= (float)($mTabs['bottom'] ?? 9999) - 1
        && is_array($mSide) && (float)($mSide['left'] ?? -1) >= 0 && (float)($mSide['right'] ?? 9999) <= 390
        && (float)($mSide['top'] ?? 0) >= (float)($mStage['bottom'] ?? 9999) - 1
        && (float)($mStart['bottom'] ?? 9999) <= (float)($mStage['top'] ?? 0) + 1,
        json_encode($mobileLayout));

    echo "\nMobil: Vollbild und Start\n";
    pb_click_selector($cdp, '#pong-full');
    usleep(250000);
    $mFs = $cdp->evaluate(
        '(function(){ var r = document.getElementById("pong-root"); var s = document.getElementById("pong-start");'
        . ' var st = document.getElementById("pong-stage"); var cr = document.getElementById("pong-canvas").getBoundingClientRect();'
        . ' var sr = st.getBoundingClientRect(); var br = s.getBoundingClientRect();'
        . ' var hit = document.elementFromPoint(br.left + br.width / 2, br.top + br.height / 2);'
        . ' return { fs: r.classList.contains("pong-fs"),'
        . '   startVisible: !s.disabled && s.offsetParent !== null && br.width > 0 && br.height > 0'
        . '     && br.left >= 0 && br.right <= window.innerWidth + 1 && br.top >= 0 && br.bottom <= window.innerHeight + 1,'
        . '   startHit: !!hit && (hit === s || s.contains(hit)),'
        . '   stageInView: sr.left >= -1 && sr.top >= -1 && sr.right <= window.innerWidth + 1 && sr.bottom <= window.innerHeight + 1,'
        . '   toolbarAboveStage: br.bottom <= sr.top + 1, ratio: cr.height > 0 ? cr.width / cr.height : 0,'
        . '   scrollWidth: document.documentElement.scrollWidth, vw: window.innerWidth, vh: window.innerHeight }; })()'
    );
    pb_check('Mobiles Vollbild zeigt den Startknopf sichtbar und die Bühne passt in den Restplatz',
        is_array($mFs) && !empty($mFs['fs']) && !empty($mFs['startVisible']) && !empty($mFs['startHit'])
        && !empty($mFs['stageInView']) && !empty($mFs['toolbarAboveStage'])
        && abs((float)($mFs['ratio'] ?? 0) - 16 / 9) < 0.03
        && (int)($mFs['scrollWidth'] ?? 9999) <= 391,
        json_encode($mFs));
    pb_click_selector($cdp, '#pong-start');
    $mobileRunning = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); var r = document.getElementById("pong-root");'
        . ' return s.phase === "running" && !s.resultOpen && s.startDisabled && r.classList.contains("pong-fs") ? s : null; })()',
        15,
        'mobiler Start im Vollbild'
    );
    pb_check('Runde startet auf dem Handy direkt im Vollbild', $mobileRunning);
    pb_click_selector($cdp, '#pong-full');
    usleep(250000);
    $mobileFsOff = $cdp->evaluate(
        '(function(){ var r = document.getElementById("pong-root"); return { fs: r.classList.contains("pong-fs"),'
        . ' lock: document.documentElement.classList.contains("pong-fs-open") }; })()'
    );
    pb_check('Mobiles Vollbild lässt sich während der Runde beenden',
        is_array($mobileFsOff) && empty($mobileFsOff['fs']) && empty($mobileFsOff['lock']),
        json_encode($mobileFsOff));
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
    $mobileControlMode = (string)($cdp->evaluate('window.__pongE2E.state().controlMode') ?? '');
    pb_check('Touch-Ziehen bewegt den Schläger auf dem Handy (auch im gespeicherten Mausrad-Modus)',
        $mobileControlMode === 'wheel'
        && (int)($afterTouchTop['leftY'] ?? 0) < (int)($beforeTouch['leftY'] ?? 0)
        && (int)($afterTouchBottom['leftY'] ?? 0) > (int)($afterTouchTop['leftY'] ?? 0),
        json_encode([$mobileControlMode, $beforeTouch, $afterTouchTop, $afterTouchBottom]));
    $mobileAfter = pb_layout($cdp);
    pb_check('Mobile Seite bleibt während der Runde ohne horizontalen Überlauf',
        (int)($mobileAfter['scrollWidth'] ?? 9999) <= 391, json_encode($mobileAfter));

    echo "\nMobil: Ergebnis-Hub im Hoch- und Querformat\n";
    $portraitFinish = $cdp->evaluate('window.__pongE2E.autopilotFinish("win")');
    $portraitHubReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 20, 'Ergebnis-Hub im Hochformat');
    $portraitFit = pb_hub_fit($cdp);
    pb_check('Ergebnis-Hub im Hochformat zeigt alle Knöpfe ohne Scrollen',
        $portraitFinish === true && $portraitHubReady
        && !empty($portraitFit['allButtonsInView']) && !empty($portraitFit['allButtonsHit'])
        && !empty($portraitFit['noScroll']) && !empty($portraitFit['dialogInView']),
        json_encode($portraitFit));
    $portraitEnd = pb_click_hub_action($cdp, 'Beenden');
    $portraitIdle = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "idle" && !s.resultOpen ? s : null; })()',
        5,
        'Beenden im Hochformat-Hub'
    );
    pb_check('Beenden im Hochformat-Hub führt zurück zur Auswahl', $portraitEnd && $portraitIdle);

    // Querformat wie am Handy üblich (844×390), im Vollbild-Fallback.
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 844, 'height' => 390, 'deviceScaleFactor' => 2, 'mobile' => true,
    ]);
    $cdp->navigate($baseUrl . '/games/pong/?e2e=1&difficulty=easy', '/games/pong/');
    $landscapeReady = chrome_test_wait(
        $cdp,
        '!!window.__pongE2E && !!document.getElementById("pong-start") && !document.getElementById("pong-start").disabled',
        15,
        'Pong im Querformat'
    );
    // Der Cookie-Hinweis liegt im kurzen Querformat über der Werkzeugleiste.
    $cdp->evaluate('(function(){ var c = document.getElementById("cookie-notice"); if (c) c.remove(); return true; })()');
    // Fallback wie auf dem Handy ohne Element-Vollbild erzwingen.
    $cdp->evaluate(
        '(function(){ Object.defineProperty(document, "fullscreenEnabled", { configurable: true, get: function(){ return false; } });'
        . ' var r = document.getElementById("pong-root"); r.requestFullscreen = null; return true; })()'
    );
    pb_click_selector($cdp, '#pong-full');
    usleep(250000);
    pb_click_selector($cdp, '#pong-start');
    $landscapeRunning = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); var r = document.getElementById("pong-root");'
        . ' return s.phase === "running" && r.classList.contains("pong-fs") ? s : null; })()',
        15,
        'Start im Querformat-Vollbild'
    );
    $landscapeFinish = $landscapeRunning ? $cdp->evaluate('window.__pongE2E.autopilotFinish("win")') : false;
    $landscapeHubReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 20, 'Ergebnis-Hub im Querformat');
    $landscapeFit = pb_hub_fit($cdp);
    pb_check('Ergebnis-Hub im Querformat (844×390) zeigt alle Knöpfe ohne Scrollen',
        $landscapeReady && $landscapeRunning && $landscapeFinish === true && $landscapeHubReady
        && !empty($landscapeFit['allButtonsInView']) && !empty($landscapeFit['allButtonsHit'])
        && !empty($landscapeFit['noScroll']) && !empty($landscapeFit['dialogInView'])
        && (int)($landscapeFit['vw'] ?? 0) === 844 && (int)($landscapeFit['vh'] ?? 0) === 390,
        json_encode($landscapeFit));

    // Mit langer Belohnung (wie bei gewerteter Runde) müssen die Knöpfe
    // trotzdem sichtbar bleiben; auf sehr kleinen Querformat-Höhen haften sie.
    $cdp->evaluate(
        '(function(){ var r = document.querySelector(".result-hub-reward");'
        . ' r.innerHTML = "<strong>+120 Punkte</strong> · +30 XP<br>Rekord (Mittel): 7 Punkte statt 5 · ×1,50 (90 statt 60 Punkte)<br>Allzeit-Rekord (Mittel): +25 Punkte (bisher 6 Punkte)<br>Tageslimit 200: 120 → 120 Punkte.";'
        . ' r.hidden = false; return true; })()'
    );
    usleep(200000);
    $landscapeRewardFit = pb_hub_fit($cdp);
    pb_check('Ergebnis-Hub im Querformat zeigt alle Knöpfe auch mit langer Belohnung',
        !empty($landscapeRewardFit['allButtonsInView']) && !empty($landscapeRewardFit['allButtonsHit'])
        && !empty($landscapeRewardFit['noScroll']),
        json_encode($landscapeRewardFit));

    // Noch schmaler (640×360): Der Hub passt weiterhin ohne Scrollen.
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 640, 'height' => 360, 'deviceScaleFactor' => 2, 'mobile' => true,
    ]);
    usleep(300000);
    $smallFit = pb_hub_fit($cdp);
    pb_check('Ergebnis-Hub im Querformat (640×360) zeigt alle Knöpfe ohne Scrollen',
        !empty($smallFit['allButtonsInView']) && !empty($smallFit['allButtonsHit'])
        && !empty($smallFit['noScroll']) && !empty($smallFit['dialogInView']),
        json_encode($smallFit));

    // Sehr niedrig (568×320): Der Inhalt darf scrollen, die Knöpfe bleiben
    // durch die haftende Aktionsleiste sichtbar und bedienbar.
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 568, 'height' => 320, 'deviceScaleFactor' => 2, 'mobile' => true,
    ]);
    usleep(300000);
    $tinyFit = pb_hub_fit($cdp);
    pb_check('Ergebnis-Hub im sehr niedrigen Querformat (568×320) hält die Knöpfe sichtbar',
        !empty($tinyFit['allButtonsInView']) && !empty($tinyFit['allButtonsHit']),
        json_encode($tinyFit));

    $landscapeEnd = pb_click_hub_action($cdp, 'Beenden');
    $landscapeIdle = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__pongE2E.state(); return s.phase === "idle" && !s.resultOpen ? s : null; })()',
        5,
        'Beenden im Querformat-Hub'
    );
    pb_check('Beenden im Querformat-Hub ist bedienbar und führt zurück zur Auswahl', $landscapeEnd && $landscapeIdle);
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
