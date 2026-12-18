<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Stack-Tower-Boss im Browser
 * ============================================================================
 * Prüft mit echtem Chrome (headless, CDP):
 *   - die Extra-Chance nach 25 Blöcken und die Fortsetzung,
 *   - die volle Startbreite der neuen Plattform,
 *   - die zweite Extra-Chance nach 60 Blöcken,
 *   - dieselbe Chance nach dem Rundenende „Turm zu schmal“,
 *   - die serverseitige Wertung einer fortgesetzten Runde (Blöcke, Chance),
 *   - einen normalen Hard-Rekordlauf mit Rekordbonus auf Basis des 300er-Deckels,
 *   - einen 1000-Block-Lauf, der im Client am Blocklimit endet und vom
 *     Server vollständig verifiziert wird.
 *
 * Der Test braucht den Testserver mit NEXUS_E2E=1 für den Zustands- und
 * Zeichen-Hook. Die Tipps laufen über echte pointerdown-Ereignisse; die
 * Animation wird über requestAnimationFrame schrittweise gesteuert.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/stack-boss-browser-test.php http://127.0.0.1:8080
 *
 * Ohne Chrome wird der Test übersprungen (Exit 0). In der CI verlangt
 * SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/stack.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/stack-boss-browser-test.php');

$checks = 0;
$failures = 0;

function sbb_check(string $label, bool $ok, string $detail = ''): void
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

function sbb_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}


/**
 * Perfekte Tipps ab $fromLevel bis $toLevel.
 *
 * @return array{drops:int[],fp:array,side:int}
 */
function sbb_perfect_drops(
    int $fromLevel,
    int $toLevel,
    array $fp,
    int $side,
    int $startFrame,
    string $difficulty = 'boss'
): array {
    $cfg = stack_config($difficulty);
    $drops = [];
    $frame = $startFrame;
    $streak = 0;

    for ($level = $fromLevel; $level <= $toLevel; $level++) {
        $s = stack_block_setup($level, $fp, $cfg, $side);
        $axis = (string)$s['axis'];
        $lo = (int)$fp[$axis . '0'];
        $hi = (int)$fp[$axis . '1'];
        $w = $hi - $lo;
        $drop = -1;
        for ($t = 0; $t < 20000; $t++) {
            $p = stack_position((int)$s['side'], (int)$s['speed'], $t, (int)$s['R']);
            $bLo = $p - intdiv($w, 2);
            $ov = min($hi, $bLo + $w) - max($lo, $bLo);
            if ($ov >= $w - (int)$s['tol']) { $drop = $frame + $t; break; }
        }
        if ($drop < 0) throw new RuntimeException('Kein perfekter Frame bei Block ' . $level);
        $drops[] = $drop;
        $streak++;
        if ($streak % max(1, (int)$cfg['grow_streak']) === 0) $fp = stack_grow_footprint($fp, $cfg);
        $side = -$side;
        $frame = $drop + 1;
    }

    return ['drops' => $drops, 'fp' => $fp, 'side' => $side];
}

/**
 * Perfekte Blöcke bis vor $target und ein Treffer auf $target, der den Turm
 * zu schmal macht.
 *
 * @return array{drops:int[],side:int}
 */
function sbb_narrow_drops(int $seed, array $cfg, int $target = 25): array
{
    $fp = stack_base_footprint($cfg);
    $rng = $seed & 0xFFFFFFFF;
    $side = rng2048_next($rng) < 0.5 ? 1 : -1;
    $frame = 0;
    $streak = 0;
    $drops = [];

    for ($level = 1; $level < $target; $level++) {
        $s = stack_block_setup($level, $fp, $cfg, $side);
        $axis = (string)$s['axis'];
        $lo = (int)$fp[$axis . '0'];
        $hi = (int)$fp[$axis . '1'];
        $w = $hi - $lo;
        $drop = -1;
        for ($t = 0; $t < 20000; $t++) {
            $p = stack_position((int)$s['side'], (int)$s['speed'], $t, (int)$s['R']);
            $bLo = $p - intdiv($w, 2);
            $ov = min($hi, $bLo + $w) - max($lo, $bLo);
            if ($ov >= $w - (int)$s['tol']) { $drop = $frame + $t; break; }
        }
        if ($drop < 0) throw new RuntimeException('Kein perfekter Frame im schmalen Aufbau');
        $drops[] = $drop;
        $streak++;
        if ($streak % max(1, (int)$cfg['grow_streak']) === 0) $fp = stack_grow_footprint($fp, $cfg);
        $side = -$side;
        $frame = $drop + 1;
    }

    $s = stack_block_setup($target, $fp, $cfg, $side);
    $axis = (string)$s['axis'];
    $lo = (int)$fp[$axis . '0'];
    $hi = (int)$fp[$axis . '1'];
    $w = $hi - $lo;
    $narrowT = -1;
    for ($t = 0; $t < 20000; $t++) {
        $p = stack_position((int)$s['side'], (int)$s['speed'], $t, (int)$s['R']);
        $bLo = $p - intdiv($w, 2);
        $ov = min($hi, $bLo + $w) - max($lo, $bLo);
        if ($ov > 0 && $ov < (int)$cfg['min_width']) { $narrowT = $t; break; }
    }
    if ($narrowT < 0) throw new RuntimeException('Kein schmaler Treffer bei Block ' . $target);

    $drops[] = $frame + $narrowT;
    return ['drops' => $drops, 'side' => $side];
}

$userId = 0;
$profile = '';
$log = '';
$proc = null;
$cdp = null;

$chrome = chrome_test_find();
if ($chrome === null) {
    if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
        sbb_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
    } else {
        sbb_skip('Stack-Boss-Browser-Test', 'kein Chrome/Chromium gefunden');
    }
    echo "\n" . ($failures === 0 ? "Optionaler Browser-Test übersprungen.\n" : "Browser-Test fehlgeschlagen.\n");
    exit($failures === 0 ? 0 : 1);
}

try {
    $game = db_row('SELECT * FROM games WHERE game_key = "stack"');
    if (!$game) throw new RuntimeException('Stack fehlt in der Datenbank.');
    $suffix = bin2hex(random_bytes(5));
    $username = 'stack_boss_' . $suffix;
    $password = 'StackBoss123!';
    dbq(
        'INSERT INTO users (username,email,password_hash,avatar,birthdate,terms_accepted_at,is_active,role,created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash($password, PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id,total_points,total_xp,level) VALUES (?,0,?,30)', [$userId, xp_for_level(30)]);
    dbq('INSERT INTO user_entitlements (user_id,item_key,kind,price_paid,acquired_at) VALUES (?, ?, "game", 0, NOW())',
        [$userId, 'game:' . (int)$game['id']]);
    dbq('INSERT INTO user_entitlements (user_id,item_key,kind,price_paid,acquired_at) VALUES (?, ?, "boss", 0, NOW())',
        [$userId, 'boss:' . (int)$game['id']]);

    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_stack_boss_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_stack_boss_' . bin2hex(random_bytes(4)) . '.log';
    $proc = chrome_test_start($chrome, $port, $profile, $log);
    $cdp = new ChromeCdp(chrome_test_target($port, $log));
    $cdp->call('Page.enable');
    $cdp->call('Runtime.enable');

    $cdp->navigate($baseUrl . '/login.php', '/login.php');
    $login = $cdp->evaluate(
        '(function(){var i=document.getElementById("identity"),p=document.getElementById("password");'
        . ' if(!i||!p||!i.form) return "missing";'
        . ' i.value=' . json_encode($username) . '; p.value=' . json_encode($password) . ';'
        . ' i.form.submit(); return "ok";})()'
    );
    sbb_check('Login-Formular ist bedienbar', $login === 'ok', (string)$login);
    $logged = chrome_test_wait(
        $cdp,
        '(function(){return String(location.pathname)!=="/login.php" && !!(window.Platform&&Platform.user);})()',
        15,
        'Login'
    );
    sbb_check('Browser ist als Testkonto angemeldet', $logged);
    if (!$logged) throw new RuntimeException('Login fehlgeschlagen.');

    // Die Animation wird kontrolliert. So treffen die Tipps dieselben Frames
    // wie das Server-Replay, ohne auf Browser-Timer angewiesen zu sein.
    $driver = <<<'JS'
(function () {
  window.__stackRaf = [];
  window.__stackPumpCount = 0;
  window.__stackPumpTime = 0;
  window.requestAnimationFrame = function (cb) {
    window.__stackRaf.push(cb);
    return window.__stackRaf.length;
  };
  window.__stackState = function () {
    return window.__stackE2E ? window.__stackE2E.state() : null;
  };
  window.__stackPumpOne = function () {
    window.__stackPumpCount++;
    window.__stackPumpTime += 1000 / 60;
    var q = window.__stackRaf.splice(0);
    for (var i = 0; i < q.length; i++) q[i](window.__stackPumpTime);
  };
  window.__stackPumpToFrame = function (target) {
    var guard = 0;
    while (window.__stackState() && window.__stackState().frame < target) {
      if (document.querySelector('.result-hub')) break;
      window.__stackPumpOne();
      if (++guard > 5000) break;
    }
    return window.__stackState();
  };
  window.__stackTap = function () {
    var canvas = document.getElementById('stack-canvas');
    if (!canvas) return false;
    var rect = canvas.getBoundingClientRect();
    canvas.dispatchEvent(new PointerEvent('pointerdown', {
      bubbles: true, cancelable: true,
      clientX: rect.left + rect.width / 2, clientY: rect.top + rect.height / 2,
      pointerId: 1, pointerType: 'mouse', isPrimary: true
    }));
    return true;
  };
  window.__stackDropAt = function (target) {
    window.__stackPumpToFrame(target);
    var state = window.__stackState();
    if (!state || state.frame !== target) return { error: 'Frame nicht erreicht', state: state };
    window.__stackTap();
    var guard = 0;
    while (window.__stackState() && window.__stackState().pendingDrop
      && !document.querySelector('.result-hub')) {
      window.__stackPumpOne();
      if (++guard > 100) break;
    }
    return { state: window.__stackState() };
  };
  window.__stackPlay = function (targets) {
    var result = null;
    for (var i = 0; i < targets.length; i++) {
      result = window.__stackDropAt(targets[i]);
      if (result.error || document.querySelector('.result-hub')) break;
    }
    return {
      state: window.__stackState(),
      hub: document.querySelector('.result-hub')
        ? document.querySelector('.result-hub').innerText.replace(/\s+/g, ' ').trim()
        : null,
      actions: Array.prototype.map.call(
        document.querySelectorAll('.result-hub-actions button'),
        function (b) { return b.textContent.trim(); }
      )
    };
  };
  window.__stackClickContinue = function () {
    var b = Array.prototype.find.call(
      document.querySelectorAll('.result-hub-actions button'),
      function (x) { return x.textContent.trim().indexOf('Weiter bei') === 0; }
    );
    if (!b) return false;
    b.click();
    return true;
  };
  window.__stackExtraOfferOpen = function () {
    var hub = document.querySelector('.result-hub');
    return !!hub && hub.innerText.indexOf('Weiter bei') !== -1;
  };
})()
JS;
    $cdp->call('Page.addScriptToEvaluateOnNewDocument', ['source' => $driver]);

    $cdp->navigate($baseUrl . '/games/stack/?boss=1', '/games/stack/');
    $ready = chrome_test_wait(
        $cdp,
        '(function(){return !!window.__stackE2E && !!document.getElementById("stack-start")'
        . ' && !!document.querySelector("#stack-diff .diff-btn[data-diff=boss]");})()',
        15,
        'Stack-Boss-Seite'
    );
    sbb_check('Stack-Boss-Seite und E2E-Hook sind bereit', $ready);
    $e2e = $cdp->evaluate('(function(){var r=document.querySelector(".gp-stack");return r?r.getAttribute("data-e2e"):null;})()');
    sbb_check('Test-Hook ist auf dem Testserver aktiv', $e2e === '1', 'data-e2e=' . json_encode($e2e));
    $bossActive = $cdp->evaluate('(function(){var b=document.querySelector("#stack-diff .diff-btn[data-diff=boss]");return b?b.classList.contains("active"):false;})()');
    sbb_check('Boss ist ausgewählt', $bossActive === true);

    $startRun = function () use ($cdp, $userId): array {
        // Nur eine NEUE Session zählt. Sonst liest der Test nach einem Reload
        // leicht den Seed des vorigen Laufs und trifft die falsche Seite.
        $beforeId = (int)db_val(
            'SELECT COALESCE(MAX(id), 0) FROM game_sessions WHERE user_id = ?',
            [$userId]
        );
        $cdp->evaluate('document.getElementById("stack-start").click(); "ok"');
        $session = null;
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            $session = db_row(
                'SELECT id, token, difficulty, state_json, started_at FROM game_sessions
                  WHERE user_id = ? AND id > ? ORDER BY id DESC LIMIT 1',
                [$userId, $beforeId]
            );
            if ($session && ($session['difficulty'] ?? '') === 'boss') break;
            usleep(200000);
        }
        if (!$session || ($session['difficulty'] ?? '') !== 'boss') {
            throw new RuntimeException('Neue Boss-Session fehlt.');
        }
        $running = chrome_test_wait(
            $cdp,
            '(function(){return !!window.__stackE2E && window.__stackE2E.state().phase === "running";})()',
            15,
            'Spielphase'
        );
        if (!$running) throw new RuntimeException('Spielphase startet nicht.');
        $state = json_decode((string)$session['state_json'], true) ?: [];
        $clientSeed = $cdp->evaluate('window.__stackE2E.state().seed');
        return [
            'token' => (string)($session['token'] ?? ''),
            'seed' => (int)($state['seed'] ?? 0),
            'client_seed' => (int)$clientSeed,
            'started_at' => (string)($session['started_at'] ?? ''),
        ];
    };

    // Jeder Lauf beginnt auf einer frischen Seite mit einer neuen Session.
    $newBossRun = function (string $label) use ($cdp, $baseUrl, $startRun): array {
        $cdp->navigate($baseUrl . '/games/stack/?boss=1', '/games/stack/');
        $ready = chrome_test_wait(
            $cdp,
            '(function(){return !!window.__stackE2E && !!document.getElementById("stack-start")'
            . ' && !!document.querySelector("#stack-diff .diff-btn[data-diff=boss]");})()',
            15,
            $label
        );
        sbb_check($label, $ready);
        return $startRun();
    };

    $base = stack_config('boss');
    $fpBase = stack_base_footprint($base);

    $run = $startRun();
    sbb_check('Erste Boss-Session startet', (int)$run['seed'] > 0
        && (int)$run['client_seed'] === (int)$run['seed']);
    $rng = (int)$run['seed'] & 0xFFFFFFFF;
    $firstSide = rng2048_next($rng) < 0.5 ? 1 : -1;
    $first = sbb_perfect_drops(1, 25, $fpBase, $firstSide, 0);
    $last25 = (int)end($first['drops']);
    $miss25 = $last25 + 4;

    $p1 = $cdp->evaluate('window.__stackPlay(' . json_encode(array_merge($first['drops'], [$miss25])) . ')');
    sbb_check('25 Blöcke und Fehlwurf erreichen die erste Chance',
        is_array($p1) && (int)($p1['state']['score'] ?? 0) === 25
        && ($p1['state']['endReason'] ?? '') === 'miss'
        && is_string($p1['hub'] ?? null) && str_contains((string)$p1['hub'], 'Weiter bei 25'),
        json_encode($p1, JSON_UNESCAPED_UNICODE));
    sbb_check('Extra-Chance nach 25 erscheint', is_array($p1) && str_contains((string)($p1['hub'] ?? ''), 'Weiter bei 25'));

    // Den ersten Dialog fortsetzen wir mit einer echten Enter-Taste. Der
    // Dialog bleibt ohne X und Escape offen, Enter muss ihn trotzdem auslösen.
    sbb_check('Extra-Chance nach 25 ist vor Enter offen', $cdp->evaluate('window.__stackExtraOfferOpen()') === true);
    $cdp->call('Input.dispatchKeyEvent', [
        'type' => 'keyDown', 'key' => 'Enter', 'code' => 'Enter',
        'windowsVirtualKeyCode' => 13, 'nativeVirtualKeyCode' => 13,
    ]);
    $cdp->call('Input.dispatchKeyEvent', [
        'type' => 'keyUp', 'key' => 'Enter', 'code' => 'Enter',
        'windowsVirtualKeyCode' => 13, 'nativeVirtualKeyCode' => 13,
    ]);
    sbb_check('Enter schließt die Extra-Chance',
        chrome_test_wait($cdp, '(function(){return !document.querySelector(".result-hub");})()', 10, 'Extra-Chance per Enter'));
    $after25 = $cdp->evaluate('window.__stackState()');
    sbb_check('Nach der Chance bleiben 25 Blöcke und die volle Startbreite',
        is_array($after25)
        && (int)($after25['score'] ?? 0) === 25
        && ($after25['phase'] ?? '') === 'running'
        && (int)($after25['width'] ?? 0) === (int)$base['base_w']
        && (int)($after25['fp']['x1'] ?? 0) - (int)($after25['fp']['x0'] ?? 0) === (int)$base['base_w'],
        json_encode($after25));

    $rest = sbb_perfect_drops(26, 60, $fpBase, $first['side'], $miss25 + 1);
    $first26 = (int)$rest['drops'][0];
    $d26 = $cdp->evaluate('window.__stackDropAt(' . $first26 . ')');
    sbb_check('Der erste Block nach der Chance bleibt in voller Startbreite',
        is_array($d26) && (int)($d26['state']['score'] ?? 0) === 26
        && (int)($d26['state']['width'] ?? 0) === (int)$base['base_w'],
        json_encode($d26));
    $last60 = (int)end($rest['drops']);
    $miss60 = $last60 + 4;
    $after60 = array_slice($rest['drops'], 1);
    $after60[] = $miss60;
    $p2 = $cdp->evaluate('window.__stackPlay(' . json_encode($after60) . ')');
    sbb_check('60 Blöcke und Fehlwurf erreichen die zweite Chance',
        is_array($p2) && (int)($p2['state']['score'] ?? 0) === 60
        && ($p2['state']['endReason'] ?? '') === 'miss'
        && is_string($p2['hub'] ?? null) && str_contains((string)$p2['hub'], 'Weiter bei 60'),
        json_encode($p2, JSON_UNESCAPED_UNICODE));
    sbb_check('Extra-Chance nach 60 erscheint', is_array($p2) && str_contains((string)($p2['hub'] ?? ''), 'Weiter bei 60'));
    $click60 = $cdp->evaluate('window.__stackClickContinue()');
    sbb_check('Weiter bei 60 ist bedienbar', $click60 === true);
    $after60State = $cdp->evaluate('window.__stackState()');
    sbb_check('Nach 60 bleiben 60 Blöcke und die volle Startbreite',
        is_array($after60State)
        && (int)($after60State['score'] ?? 0) === 60
        && ($after60State['phase'] ?? '') === 'running'
        && (int)($after60State['width'] ?? 0) === (int)$base['base_w'],
        json_encode($after60State));
    $next60 = sbb_perfect_drops(61, 61, $fpBase, $rest['side'], $miss60 + 1);
    $d61 = $cdp->evaluate('window.__stackDropAt(' . (int)$next60['drops'][0] . ')');
    sbb_check('Nach 60 geht es mit Block 61 in voller Startbreite weiter',
        is_array($d61) && (int)($d61['state']['score'] ?? 0) === 61
        && (int)($d61['state']['width'] ?? 0) === (int)$base['base_w']
        && (int)($d61['state']['perfect'] ?? 0) === 61,
        json_encode($d61));

    // Zweiter Lauf: Der 25. Treffer macht den Turm zu schmal.
    $run2 = $newBossRun('Zweiter Lauf ist bereit');
    sbb_check('Zweiter Lauf nutzt den neuen Seed',
        (int)$run2['client_seed'] === (int)$run2['seed']
        && (int)$run2['seed'] !== (int)$run['seed']);
    $narrow = sbb_narrow_drops((int)$run2['seed'], $base);
    $narrowFrame = (int)end($narrow['drops']);
    $narrowState = $cdp->evaluate('window.__stackPlay(' . json_encode($narrow['drops']) . ')');
    sbb_check('Turm zu schmal erreicht die Extra-Chance',
        is_array($narrowState) && (int)($narrowState['state']['score'] ?? 0) === 25
        && ($narrowState['state']['endReason'] ?? '') === 'narrow'
        && is_string($narrowState['hub'] ?? null) && str_contains((string)$narrowState['hub'], 'Weiter bei 25'),
        json_encode($narrowState, JSON_UNESCAPED_UNICODE));
    $clickNarrow = $cdp->evaluate('window.__stackClickContinue()');
    sbb_check('Auch nach „Turm zu schmal“ ist Weiter bedienbar', $clickNarrow === true);
    $narrowAfter = $cdp->evaluate('window.__stackState()');
    sbb_check('Nach schmalem Turm geht es mit voller Startbreite weiter',
        is_array($narrowAfter)
        && (int)($narrowAfter['score'] ?? 0) === 25
        && ($narrowAfter['phase'] ?? '') === 'running'
        && (int)($narrowAfter['width'] ?? 0) === (int)$base['base_w']
        && (int)($narrowAfter['side'] ?? 0) === -$narrow['side'],
        json_encode($narrowAfter) . ' expected_side=' . (-$narrow['side']));
    sbb_check('Der schmale Treffer wurde als Extra-Chance verbraucht',
        is_array($narrowAfter) && !empty($narrowAfter['used25']));
    $nextNarrow = sbb_perfect_drops(26, 26, $fpBase, -$narrow['side'], $narrowFrame + 1);
    $dNarrow = $cdp->evaluate('window.__stackDropAt(' . (int)$nextNarrow['drops'][0] . ')');
    sbb_check('Nach schmalem Turm geht es mit einem perfekten Block 26 weiter',
        is_array($dNarrow) && (int)($dNarrow['state']['score'] ?? 0) === 26
        && (int)($dNarrow['state']['width'] ?? 0) === (int)$base['base_w']
        && (int)($dNarrow['state']['perfect'] ?? 0) === 25,
        json_encode($dNarrow));

    // Die fortgesetzte Runde wird jetzt wirklich eingereicht. Der Server spielt
    // die Tipps samt Extra-Chance nach und vergibt die Blöcke. Vorher muss die
    // echte Sitzungszeit zur Replay-Länge passen, sonst lehnt der Server den
    // Lauf als „Spieldauer unplausibel“ ab; die Frames laufen hier gesteuert.
    $blockFrame = (int)($dNarrow['state']['frame'] ?? 0) - 1;
    // Vier Frames Abstand zum letzten Tipp: score_stack() weist dichtere
    // Eingaben ab. Bei t=3 liegt der Block noch neben der Plattform → Fehlwurf.
    $finalMiss = $blockFrame + 4;
    $framesSubmitted = $finalMiss + 1;
    $minSeconds = max(3, (int)ceil($framesSubmitted / max(1, (int)$base['fps'])) - 5 + 1);
    $startedTs = strtotime((string)($run2['started_at'] ?? ''));
    $waitSeconds = $startedTs > 0 ? $startedTs + $minSeconds - time() : 0;
    if ($waitSeconds > 0) sleep($waitSeconds);

    $afterSubmit = $cdp->evaluate('window.__stackDropAt(' . $finalMiss . ')');
    sbb_check('Die fortgesetzte Runde endet mit einem Fehlwurf bei 26 Blöcken',
        is_array($afterSubmit)
        && (int)($afterSubmit['state']['score'] ?? 0) === 26
        && (int)($afterSubmit['state']['level'] ?? 0) === 27
        && ($afterSubmit['state']['endReason'] ?? '') === 'miss',
        json_encode($afterSubmit));
    sbb_check('Ergebnis der fortgesetzten Runde ist bereit',
        chrome_test_wait($cdp, '(function(){return !!document.querySelector(".result-hub");})()', 20, 'Ergebnis der fortgesetzten Runde'));
    $submitHub = $cdp->evaluate(
        '(function(){var h=document.querySelector(".result-hub");'
        . ' var r=document.querySelector(".result-hub-reward");'
        . ' return {state:window.__stackState(),'
        . ' hub:h?h.innerText.replace(/\\s+/g," ").trim():null,'
        . ' reward:(r&&!r.hidden)?r.innerText.replace(/\\s+/g," ").trim():null};})()'
    );
    // Die Belohnung erscheint nur, wenn der Server die Runde angenommen hat
    // (rewardHtml() ist ohne awarded.points leer).
    sbb_check('Der Ergebnis-Hub zeigt die gewertete Runde ohne Fehlerhinweis',
        is_array($submitHub)
        && is_string($submitHub['hub'] ?? null)
        && is_string($submitHub['reward'] ?? null)
        && str_contains((string)$submitHub['reward'], 'Punkte')
        && str_contains((string)$submitHub['hub'], '26')
        && !str_contains((string)$submitHub['hub'], 'nicht gespeichert')
        && !str_contains((string)$submitHub['hub'], 'nicht gewertet')
        && !str_contains((string)$submitHub['hub'], 'keine Punkte'),
        json_encode($submitHub, JSON_UNESCAPED_UNICODE));

    echo "\nErgebnis-Hub im Querformat\n";
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 844, 'height' => 390, 'deviceScaleFactor' => 2, 'mobile' => true,
    ]);
    usleep(300000);
    $fitLandscape = chrome_test_hub_fit($cdp);
    sbb_check('Ergebnis-Hub im Querformat (844×390) zeigt alle Knöpfe ohne Scrollen',
        !empty($fitLandscape['allButtonsInView']) && !empty($fitLandscape['allButtonsHit'])
        && !empty($fitLandscape['noScroll']) && !empty($fitLandscape['dialogInView'])
        && (int)($fitLandscape['vw'] ?? 0) === 844 && (int)($fitLandscape['vh'] ?? 0) === 390,
        json_encode($fitLandscape));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 640, 'height' => 360, 'deviceScaleFactor' => 2, 'mobile' => true,
    ]);
    usleep(300000);
    $fitSmall = chrome_test_hub_fit($cdp);
    sbb_check('Ergebnis-Hub im Querformat (640×360) zeigt alle Knöpfe ohne Scrollen',
        !empty($fitSmall['allButtonsInView']) && !empty($fitSmall['allButtonsHit'])
        && !empty($fitSmall['noScroll']) && !empty($fitSmall['dialogInView']),
        json_encode($fitSmall));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 440, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    usleep(200000);

    $scoreRow = null;
    $deadline = microtime(true) + 20;
    while (microtime(true) < $deadline) {
        $scoreRow = db_row(
            'SELECT gs.score_value, gs.difficulty, gs.detail, gs.points_earned, gs.xp_earned
               FROM game_scores gs JOIN games g ON g.id = gs.game_id
              WHERE gs.user_id = ? AND g.game_key = "stack"
              ORDER BY gs.id DESC LIMIT 1',
            [$userId]
        );
        if ($scoreRow) break;
        usleep(200000);
    }
    $scoreDetail = $scoreRow ? (json_decode((string)$scoreRow['detail'], true) ?: []) : [];
    sbb_check('Die fortgesetzte Runde vergibt 26 Blöcke und eine Extra-Chance',
        $scoreRow !== null
        && (int)$scoreRow['score_value'] === 26
        && (string)$scoreRow['difficulty'] === 'boss'
        && (int)($scoreDetail['blocks'] ?? 0) === 26
        && (int)($scoreDetail['revives'] ?? 0) === 1
        && (string)($scoreDetail['verified'] ?? '') === 'server',
        json_encode(['row' => $scoreRow, 'detail' => $scoreDetail], JSON_UNESCAPED_UNICODE));
    $expectedBossRaw = (int)round(((int)($scoreDetail['blocks'] ?? 0) * 6 + (int)($scoreDetail['perfect'] ?? 0) * 4) * stack_points_factor('boss'));
    $expectedBossPoints = min(STACK_MAX_POINTS, $expectedBossRaw);
    $expectedBossXp = (int)ceil($expectedBossPoints / 2);
    sbb_check('Die gewertete Boss-Runde ergibt ' . $expectedBossPoints . ' Punkte und ' . $expectedBossXp . ' XP',
        $scoreRow !== null
        && (int)$scoreRow['points_earned'] === $expectedBossPoints
        && (int)$scoreRow['xp_earned'] === $expectedBossXp
        && $expectedBossPoints <= STACK_MAX_POINTS,
        json_encode($scoreRow) . ' erwartet=' . $expectedBossPoints . '/' . $expectedBossXp . ' roh=' . $expectedBossRaw);

    // Dritter Lauf: Auch an der 60er-Marke löst „Turm zu schmal“ die Chance aus.
    $run3 = $newBossRun('Dritter Lauf ist bereit');
    sbb_check('Dritter Lauf nutzt den neuen Seed',
        (int)$run3['client_seed'] === (int)$run3['seed']
        && (int)$run3['seed'] !== (int)$run2['seed']);
    $narrow60 = sbb_narrow_drops((int)$run3['seed'], $base, 60);
    $narrow60Frame = (int)end($narrow60['drops']);
    $narrow60State = $cdp->evaluate('window.__stackPlay(' . json_encode($narrow60['drops']) . ')');
    sbb_check('Turm zu schmal bei 60 erreicht die zweite Chance',
        is_array($narrow60State) && (int)($narrow60State['state']['score'] ?? 0) === 60
        && ($narrow60State['state']['endReason'] ?? '') === 'narrow'
        && is_string($narrow60State['hub'] ?? null) && str_contains((string)$narrow60State['hub'], 'Weiter bei 60'),
        json_encode($narrow60State, JSON_UNESCAPED_UNICODE));
    $clickNarrow60 = $cdp->evaluate('window.__stackClickContinue()');
    sbb_check('Auch nach „Turm zu schmal“ bei 60 ist Weiter bedienbar', $clickNarrow60 === true);
    $narrow60After = $cdp->evaluate('window.__stackState()');
    sbb_check('Nach schmalem Turm bei 60 gilt die 60er-Chance und volle Startbreite',
        is_array($narrow60After)
        && (int)($narrow60After['score'] ?? 0) === 60
        && ($narrow60After['phase'] ?? '') === 'running'
        && (int)($narrow60After['width'] ?? 0) === (int)$base['base_w']
        && (int)($narrow60After['side'] ?? 0) === -$narrow60['side']
        && !empty($narrow60After['used60']) && empty($narrow60After['used25']),
        json_encode($narrow60After) . ' expected_side=' . (-$narrow60['side']));
    $nextNarrow60 = sbb_perfect_drops(61, 61, $fpBase, -$narrow60['side'], $narrow60Frame + 1);
    $dNarrow60 = $cdp->evaluate('window.__stackDropAt(' . (int)$nextNarrow60['drops'][0] . ')');
    sbb_check('Nach schmalem Turm bei 60 geht es mit perfektem Block 61 weiter',
        is_array($dNarrow60) && (int)($dNarrow60['state']['score'] ?? 0) === 61
        && (int)($dNarrow60['state']['width'] ?? 0) === (int)$base['base_w']
        && (int)($dNarrow60['state']['perfect'] ?? 0) === 60,
        json_encode($dNarrow60));

    // Vierter Lauf: Unter 25 Blöcken gibt es keine Extra-Chance.
    $run4 = $newBossRun('Vierter Lauf ist bereit');
    $belowRng = (int)$run4['seed'] & 0xFFFFFFFF;
    $belowSide = rng2048_next($belowRng) < 0.5 ? 1 : -1;
    $below = sbb_perfect_drops(1, 5, $fpBase, $belowSide, 0);
    $missBelow = (int)end($below['drops']) + 4;
    $cdp->evaluate('window.__stackPlay(' . json_encode(array_merge($below['drops'], [$missBelow])) . ')');
    sbb_check('Ergebnis unter 25 Blöcken ist bereit',
        chrome_test_wait($cdp, '(function(){return !!document.querySelector(".result-hub");})()', 10, 'Ergebnis unter 25'));
    $belowEnd = $cdp->evaluate(
        '(function(){var h=document.querySelector(".result-hub");'
        . ' return {state:window.__stackState(),'
        . ' hub:h?h.innerText.replace(/\\s+/g," ").trim():null,'
        . ' actions:Array.prototype.map.call(document.querySelectorAll(".result-hub-actions button"),'
        . ' function(b){return b.textContent.trim();})};})()'
    );
    sbb_check('Unter 25 Blöcken erscheint keine Extra-Chance',
        is_array($belowEnd) && (int)($belowEnd['state']['score'] ?? 0) === 5
        && ($belowEnd['state']['endReason'] ?? '') === 'miss'
        && is_string($belowEnd['hub'] ?? null)
        && !str_contains((string)$belowEnd['hub'], 'Weiter bei')
        && !in_array('Weiter bei 5', (array)($belowEnd['actions'] ?? []), true),
        json_encode($belowEnd, JSON_UNESCAPED_UNICODE));

    // Fünfter Lauf: Jede Marke gilt nur einmal. Nach der 25er-Chance beendet
    // ein sofortiger Fehlwurf die Runde ohne ein zweites Angebot.
    $run5 = $newBossRun('Fünfter Lauf ist bereit');
    $reuseRng = (int)$run5['seed'] & 0xFFFFFFFF;
    $reuseSide = rng2048_next($reuseRng) < 0.5 ? 1 : -1;
    $reuse = sbb_perfect_drops(1, 25, $fpBase, $reuseSide, 0);
    $missReuse = (int)end($reuse['drops']) + 4;
    $offerReuse = $cdp->evaluate('window.__stackPlay(' . json_encode(array_merge($reuse['drops'], [$missReuse])) . ')');
    sbb_check('25er-Chance erscheint auch im fünften Lauf',
        is_array($offerReuse) && str_contains((string)($offerReuse['hub'] ?? ''), 'Weiter bei 25'),
        json_encode($offerReuse, JSON_UNESCAPED_UNICODE));
    sbb_check('25er-Chance ist bedienbar', $cdp->evaluate('window.__stackClickContinue()') === true);
    // Der nächste Block startet am Rand. Ein Tipp bei t=1 verfehlt ihn und
    // beendet die Runde erneut bei 25 Blöcken.
    $reuseDrop = $cdp->evaluate('window.__stackDropAt(' . ($missReuse + 2) . ')');
    sbb_check('Runde endet erneut bei 25 Blöcken',
        is_array($reuseDrop) && (int)($reuseDrop['state']['score'] ?? 0) === 25,
        json_encode($reuseDrop));
    sbb_check('Ergebnis nach verbrauchter Chance ist bereit',
        chrome_test_wait($cdp, '(function(){return !!document.querySelector(".result-hub");})()', 10, 'Ergebnis nach verbrauchter Chance'));
    $reuseEnd = $cdp->evaluate(
        '(function(){var h=document.querySelector(".result-hub");'
        . ' return {state:window.__stackState(),'
        . ' hub:h?h.innerText.replace(/\\s+/g," ").trim():null,'
        . ' actions:Array.prototype.map.call(document.querySelectorAll(".result-hub-actions button"),'
        . ' function(b){return b.textContent.trim();})};})()'
    );
    sbb_check('Die 25er-Chance erscheint kein zweites Mal',
        is_array($reuseEnd) && ($reuseEnd['state']['endReason'] ?? '') === 'miss'
        && !empty($reuseEnd['state']['used25'])
        && is_string($reuseEnd['hub'] ?? null)
        && !str_contains((string)$reuseEnd['hub'], 'Weiter bei')
        && !in_array('Weiter bei 25', (array)($reuseEnd['actions'] ?? []), true),
        json_encode($reuseEnd, JSON_UNESCAPED_UNICODE));

    // Normaler Hard-Lauf mit einem alten Bestwert: Die Basis ist auf
    // STACK_MAX_POINTS (300) begrenzt, der Rekordbonus rechnet darauf. Der
    // Ergebnis-Hub zeigt den Rekordwert auf gedeckelter Basis und keinen
    // separaten Deckel-Hinweis.
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, assisted, created_at)
         VALUES (?, ?, "hard", 1, 0, NOW())',
        [$userId, (int)$game['id']]
    );
    $cdp->navigate($baseUrl . '/games/stack/', '/games/stack/');
    $normalReady = chrome_test_wait(
        $cdp,
        '(function(){return !!window.__stackE2E && !!document.getElementById("stack-start")'
        . ' && !!document.querySelector("#stack-diff .diff-btn[data-diff=hard]");})()',
        15,
        'Normale Stack-Seite'
    );
    sbb_check('Normale Stack-Seite ist bereit', $normalReady);
    $cdp->evaluate('(function(){var b=document.querySelector("#stack-diff .diff-btn[data-diff=hard]"); if(b) b.click(); return true;})()');
    $hardSelected = chrome_test_wait(
        $cdp,
        '(function(){return !!window.__stackE2E && window.__stackE2E.state().difficulty === "hard";})()',
        5,
        'Normale Schwere'
    );
    sbb_check('Normale Schwere ist ausgewählt', $hardSelected);

    $beforeNormalId = (int)db_val('SELECT COALESCE(MAX(id), 0) FROM game_sessions WHERE user_id = ?', [$userId]);
    $cdp->evaluate('document.getElementById("stack-start").click(); "ok"');
    $normalSession = null;
    $normalDeadline = microtime(true) + 15;
    while (microtime(true) < $normalDeadline) {
        $normalSession = db_row(
            'SELECT id, difficulty, state_json, started_at FROM game_sessions
              WHERE user_id = ? AND id > ? ORDER BY id DESC LIMIT 1',
            [$userId, $beforeNormalId]
        );
        if ($normalSession && ($normalSession['difficulty'] ?? '') === 'hard') break;
        usleep(200000);
    }
    sbb_check('Normale Hard-Session startet',
        $normalSession !== null && (string)($normalSession['difficulty'] ?? '') === 'hard');
    if (!$normalSession) throw new RuntimeException('Normale Hard-Session fehlt.');
    $normalRunning = chrome_test_wait(
        $cdp,
        '(function(){return !!window.__stackE2E && window.__stackE2E.state().phase === "running";})()',
        15,
        'Normaler Lauf'
    );
    if (!$normalRunning) throw new RuntimeException('Normaler Lauf startet nicht.');

    $normalState = json_decode((string)$normalSession['state_json'], true) ?: [];
    $normalSeed = (int)($normalState['seed'] ?? 0);
    $rafReady = $cdp->evaluate(
        '(function(){return {raf: Array.isArray(window.__stackRaf)?window.__stackRaf.length:null,'
        . ' pump: window.__stackPumpCount, req: String(window.requestAnimationFrame).slice(0,80)};})()'
    );
    sbb_check('Normale Seite nutzt den Frame-Treiber',
        is_array($rafReady)
        && is_int($rafReady['raf'] ?? null) && (int)$rafReady['raf'] > 0
        && str_contains((string)($rafReady['req'] ?? ''), '__stackRaf'),
        json_encode($rafReady));
    $hardBase = stack_config('hard');
    $fpHard = stack_base_footprint($hardBase);
    $rngHard = $normalSeed & 0xFFFFFFFF;
    $hardSide = rng2048_next($rngHard) < 0.5 ? 1 : -1;
    $normalDrops = sbb_perfect_drops(1, 26, $fpHard, $hardSide, 0, 'hard');
    $normalPerfect = $cdp->evaluate('window.__stackPlay(' . json_encode($normalDrops['drops']) . ')');
    sbb_check('Normale Runde erreicht 26 perfekte Blöcke',
        is_array($normalPerfect) && (int)($normalPerfect['state']['score'] ?? 0) === 26,
        json_encode($normalPerfect));

    $normalLast = (int)end($normalDrops['drops']);
    $normalMiss = $normalLast + 4;
    $normalFrames = $normalMiss + 1;
    $normalMinSeconds = max(3, (int)ceil($normalFrames / max(1, (int)$hardBase['fps'])) - 5 + 1);
    $normalStartedTs = strtotime((string)($normalSession['started_at'] ?? ''));
    $normalWait = $normalStartedTs > 0 ? $normalStartedTs + $normalMinSeconds - time() : 0;
    if ($normalWait > 0) sleep($normalWait);
    $normalEnd = $cdp->evaluate('window.__stackDropAt(' . $normalMiss . ')');
    sbb_check('Normale Runde endet mit einem Fehlwurf bei 26 Blöcken',
        is_array($normalEnd)
        && (int)($normalEnd['state']['score'] ?? 0) === 26
        && ($normalEnd['state']['endReason'] ?? '') === 'miss',
        json_encode($normalEnd));

    $normalHub = chrome_test_wait(
        $cdp,
        '(function(){var r=document.querySelector(".result-hub-reward");'
        . ' return !!r && r.innerText.indexOf("Rekord") !== -1;})()',
        20,
        'Rekord-Anzeige'
    );
    sbb_check('Rekordlauf zeigt den Rekord im Ergebnis-Hub', $normalHub);
    $normalScore = db_row(
        'SELECT difficulty, points_earned, xp_earned, detail
           FROM game_scores WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, (int)$game['id']]
    );
    $normalDetail = json_decode((string)($normalScore['detail'] ?? ''), true);
    $normalRaw = (int)round(((int)($normalDetail['blocks'] ?? 0) * 6 + (int)($normalDetail['perfect'] ?? 0) * 4) * stack_points_factor('hard'));
    $normalBase = min(STACK_MAX_POINTS, $normalRaw);
    $normalPersonal = min(600, (int)round($normalBase * 2));
    $normalWorldBonus = !empty($normalDetail['record']['world']) ? WORLD_RECORD_BONUS : 0;
    $normalExpected = $normalPersonal + $normalWorldBonus;
    $normalExpectedXp = (int)ceil($normalBase / 2);
    $normalReward = $cdp->evaluate(
        '(function(){var r=document.querySelector(".result-hub-reward");'
        . ' return r?r.innerText.replace(/\\s+/g," ").trim():null;})()'
    );
    sbb_check('Rekord-Anzeige nennt den Rekordwert auf gedeckelter Basis',
        is_string($normalReward) && $normalBase <= STACK_MAX_POINTS && $normalExpected > 200
        && (int)($normalDetail['record']['base_points'] ?? 0) === $normalBase
        && (int)($normalDetail['record']['record_points'] ?? 0) === $normalPersonal
        && (int)($normalDetail['record']['world_bonus'] ?? -1) === $normalWorldBonus
        && str_contains($normalReward, $normalPersonal . ' statt ' . $normalBase . ' Punkte')
        && str_contains($normalReward, '+' . $normalExpected . ' Punkte')
        && !str_contains($normalReward, 'Stack-Deckel')
        && !str_contains($normalReward, 'nominal'),
        (string)$normalReward . ' erwartet Basis=' . $normalBase . ' roh=' . $normalRaw);
    sbb_check('Rekordlauf speichert die Werte auf gedeckelter Basis',
        $normalScore !== null
        && (string)($normalScore['difficulty'] ?? '') === 'hard'
        && (int)($normalScore['points_earned'] ?? 0) === $normalExpected
        && (int)($normalScore['xp_earned'] ?? 0) === $normalExpectedXp
        && $normalExpectedXp > 100,
        json_encode($normalScore) . ' erwartet=' . $normalExpected . '/' . $normalExpectedXp . ' basis=' . $normalBase . ' roh=' . $normalRaw);
    sbb_check('Rekordlauf speichert keinen separaten stack_cap',
        !isset($normalDetail['stack_cap']), json_encode($normalDetail['stack_cap'] ?? null));

    // Sechster Lauf: Der Client spielt 1000 perfekte Boss-Blöcke und muss die
    // Runde in genau dem Frame beenden, in dem das Blocklimit erreicht ist.
    // Die Tipps gehen anschließend als echte Wertung an den Server.
    $limitRun = $newBossRun('Sechster Lauf für das Blocklimit ist bereit');
    $limitReadyAt = microtime(true);
    sbb_check('Sechster Lauf nutzt den neuen Seed',
        (int)$limitRun['client_seed'] === (int)$limitRun['seed']
        && (int)$limitRun['seed'] !== (int)$run5['seed']);
    $limitRng = (int)$limitRun['seed'] & 0xFFFFFFFF;
    $limitSide = rng2048_next($limitRng) < 0.5 ? 1 : -1;
    $limitPerfect = sbb_perfect_drops(1, 1000, $fpBase, $limitSide, 0, 'boss');
    $limitTargets = array_values($limitPerfect['drops']);
    sbb_check('Der 1000-Block-Lauf hat 1000 perfekte Tipps',
        count($limitTargets) === 1000 && (int)end($limitTargets) < (int)$base['max_frames'],
        'tipps=' . count($limitTargets) . ' letzter=' . (int)end($limitTargets));

    // In kleinen Stücken pumpen, damit ein einzelner CDP-Aufruf nicht in den
    // Socket-Timeout läuft. Jedes Stück prüft, dass die Runde weiterläuft.
    $cdp->evaluate('window.__stackE2E.setDrawEnabled(false); "ok"');
    $limitChunkState = null;
    $limitChunksOk = true;
    $limitExpected = 0;
    foreach (array_chunk(array_slice($limitTargets, 0, 999), 10) as $chunk) {
        $limitExpected += count($chunk);
        $limitChunkState = $cdp->evaluate(
            'window.__stackPlay(' . json_encode(array_values($chunk)) . ')'
        );
        if (!is_array($limitChunkState)
            || (int)($limitChunkState['state']['score'] ?? -1) !== $limitExpected
            || ($limitChunkState['state']['phase'] ?? '') !== 'running'
            || !empty($limitChunkState['hub'])) {
            $limitChunksOk = false;
            break;
        }
    }
    sbb_check('Client erreicht 999 Blöcke ohne vorzeitiges Rundenende',
        $limitChunksOk && is_array($limitChunkState)
        && (int)($limitChunkState['state']['score'] ?? 0) === 999
        && ($limitChunkState['state']['phase'] ?? '') === 'running'
        && (int)($limitChunkState['state']['perfect'] ?? 0) === 999
        && empty($limitChunkState['state']['used25'])
        && empty($limitChunkState['state']['used60']),
        json_encode($limitChunkState, JSON_UNESCAPED_UNICODE));
    if (!$limitChunksOk) {
        throw new RuntimeException('1000-Block-Lauf endete vorzeitig: '
            . json_encode($limitChunkState, JSON_UNESCAPED_UNICODE));
    }

    // Der Client wertet Runden erst ab 3 Sekunden; der Server vergleicht die
    // Replay-Länge mit started_at. Die Wartezeit des Clients und die
    // Serverdauer werden aus dem letzten Tipp abgeleitet.
    $limitElapsed = microtime(true) - $limitReadyAt;
    if ($limitElapsed < 3.5) {
        usleep((int)ceil((3.5 - $limitElapsed) * 1000000));
    }
    $limitFrames = (int)end($limitTargets) + 1;
    $limitMinSeconds = max(10, (int)ceil($limitFrames / max(1, (int)$base['fps'])) + 10);
    dbq(
        'UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL '
        . $limitMinSeconds . ' SECOND) WHERE token = ?',
        [$limitRun['token']]
    );

    $limitLast = (int)end($limitTargets);
    $limitEnd = $cdp->evaluate('window.__stackDropAt(' . $limitLast . ')');
    $cdp->evaluate('window.__stackE2E.setDrawEnabled(true); "ok"');
    sbb_check('Client beendet die Runde im 1000. Block mit dem Blocklimit',
        is_array($limitEnd)
        && (int)($limitEnd['state']['score'] ?? 0) === 1000
        && (int)($limitEnd['state']['level'] ?? 0) === 1001
        && ($limitEnd['state']['phase'] ?? '') === 'over'
        && ($limitEnd['state']['endReason'] ?? '') === 'tall'
        && empty($limitEnd['state']['pendingDrop']),
        json_encode($limitEnd));

    $limitHubReady = chrome_test_wait(
        $cdp,
        '(function(){var h=document.querySelector(".result-hub");'
        . ' var r=document.querySelector(".result-hub-reward");'
        . ' return !!h && !!r && !r.hidden && r.innerText.indexOf("Punkte") !== -1;})()',
        30,
        'Ergebnis des 1000-Block-Laufs'
    );
    $limitResult = $cdp->evaluate(
        '(function(){var h=document.querySelector(".result-hub");'
        . ' var r=document.querySelector(".result-hub-reward");'
        . ' return {hub:h?h.innerText.replace(/\\s+/g," ").trim():null,'
        . ' reward:(r&&!r.hidden)?r.innerText.replace(/\\s+/g," ").trim():null};})()'
    );
    sbb_check('Ergebnis-Hub des 1000-Block-Laufs zeigt die gewertete Runde',
        $limitHubReady && is_array($limitResult)
        && is_string($limitResult['hub'] ?? null)
        && is_string($limitResult['reward'] ?? null)
        && str_contains((string)$limitResult['hub'], '1000')
        && str_contains((string)$limitResult['reward'], 'Punkte')
        && !str_contains((string)$limitResult['hub'], 'nicht gespeichert')
        && !str_contains((string)$limitResult['hub'], 'nicht gewertet')
        && !str_contains((string)$limitResult['hub'], 'keine Punkte'),
        json_encode($limitResult, JSON_UNESCAPED_UNICODE));

    $limitScore = null;
    $limitDeadline = microtime(true) + 20;
    while (microtime(true) < $limitDeadline) {
        $limitScore = db_row(
            'SELECT score_value, difficulty, points_earned, xp_earned, detail
               FROM game_scores WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
            [$userId, (int)$game['id']]
        );
        if ($limitScore && (int)($limitScore['score_value'] ?? 0) === 1000) break;
        usleep(200000);
    }
    $limitDetail = $limitScore ? (json_decode((string)$limitScore['detail'], true) ?: []) : [];
    $limitSession = db_row('SELECT status FROM game_sessions WHERE token = ?', [$limitRun['token']]);
    sbb_check('Server speichert den 1000-Block-Lauf verifiziert als gewertet',
        $limitScore !== null
        && (int)($limitScore['score_value'] ?? 0) === 1000
        && (string)($limitScore['difficulty'] ?? '') === 'boss'
        && (int)($limitDetail['blocks'] ?? 0) === 1000
        && (int)($limitDetail['perfect'] ?? 0) === 1000
        && (int)($limitDetail['frames'] ?? 0) > 0
        && (int)($limitDetail['frames'] ?? 0) <= (int)$base['max_frames']
        && (int)($limitDetail['revives'] ?? 0) === 0
        && (string)($limitDetail['verified'] ?? '') === 'server'
        && (int)($limitScore['points_earned'] ?? 0) > 0
        && (int)($limitScore['xp_earned'] ?? 0) > 0
        && (string)($limitSession['status'] ?? '') === 'finished',
        json_encode([
            'score' => $limitScore,
            'detail' => $limitDetail,
            'session' => $limitSession,
        ], JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) {
    sbb_check('Stack-Boss-Browser-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    if ($cdp instanceof ChromeCdp) {
        try { $cdp->call('Browser.close'); } catch (Throwable $e) {}
        $cdp->close();
    }
    if ($proc !== null) chrome_test_stop($proc, $profile, $log);
    if ($userId > 0) {
        foreach (['game_scores','game_sessions','daily_attempts','user_achievements','user_entitlements','user_stats'] as $table) {
            try { dbq('DELETE FROM ' . $table . ' WHERE user_id = ?', [$userId]); } catch (Throwable $e) {}
        }
        try { dbq('DELETE FROM users WHERE id = ?', [$userId]); } catch (Throwable $e) {}
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Stack-Boss-Browser-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Stack-Boss-Browser-Prüfungen fehlgeschlagen.\n");
exit($failures === 0 ? 0 : 1);
