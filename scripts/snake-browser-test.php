<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Snake: Browser-Runde mit Serververgleich
 * ============================================================================
 * Spielt mit einem echten Chrome (headless, CDP) eine angemeldete Runde Snake
 * in der Extra-Version und sammelt Futter über den echten Tastaturpfad.
 *
 * Danach wird geprüft:
 *   - der Wert „Futter“ im Ergebnis-Hub,
 *   - die serverseitig gespeicherte Punktzahl in game_scores,
 *   - das Replay aus Seed und aufgezeichneten Richtungswechseln.
 *
 * Alle drei Werte müssen gleich sein. Das prüft Client/Server-RNG und die
 * Tick-Aufzeichnung Ende zu Ende.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/snake-browser-test.php http://127.0.0.1:8080
 *
 * Der Server muss mit NEXUS_E2E=1 laufen, sonst ist der Test-Hook auf der
 * Spielseite aus und der Test bricht mit einer klaren Meldung ab.
 *
 * Ohne Chrome wird der Test übersprungen (Exit 0). In der CI verlangt
 * SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/snake-browser-test.php');

$checks = 0;
$failures = 0;

function sb_check(string $label, bool $ok, string $detail = ''): void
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

function sb_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

$userId = 0;
$profile = '';
$log = '';
$proc = null;
$cdp = null;

try {
    $baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');

    $snakeGame = db_row('SELECT * FROM games WHERE game_key = "snake"');
    sb_check('Snake ist registriert', $snakeGame !== null);
    if (!$snakeGame) throw new RuntimeException('Snake fehlt in der Datenbank.');
    $snakeGameId = (int)$snakeGame['id'];

    $chrome = chrome_test_find();
    if ($chrome === null) {
        if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
            sb_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
        } else {
            sb_skip('Snake-Browser-Test', 'kein Chrome/Chromium gefunden');
        }
        echo "\n" . ($failures === 0 ? "Optionaler Browser-Test übersprungen.\n" : "Browser-Test fehlgeschlagen.\n");
        exit($failures === 0 ? 0 : 1);
    }

    $suffix = bin2hex(random_bytes(4));
    $username = 'snake_browser_' . $suffix;
    $email = $username . '@example.invalid';
    $password = 'SnakeBrowser123!';
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $email, password_hash($password, PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$userId]);

    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_snake_browser_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_snake_browser.log';
    @unlink($log);
    $proc = chrome_test_start($chrome, $port, $profile, $log);
    $cdp = new ChromeCdp(chrome_test_target($port, $log));

    echo "Browser-Login\n";
    $cdp->navigate($baseUrl . '/login.php', '/login.php');
    $login = $cdp->evaluate(
        '(function () {'
        . ' const i = document.getElementById("identity");'
        . ' const p = document.getElementById("password");'
        . ' if (!i || !p || !i.form) return "Felder fehlen";'
        . ' const f = i.form;'
        . ' i.value = ' . json_encode($username) . ';'
        . ' p.value = ' . json_encode($password) . ';'
        . ' f.submit(); return "ok";'
        . '})()'
    );
    sb_check('Login-Formular ist bedienbar', $login === 'ok', (string)$login);
    $loggedIn = chrome_test_wait(
        $cdp,
        '(function(){ return String(location.pathname) !== "/login.php" && !!(window.Platform && Platform.user); })()',
        15,
        'Login'
    );
    sb_check('Browser ist als Testkonto angemeldet', $loggedIn);

    // Fester Extra-Bestwert für den Direktlink-Test. Die anschließende Runde
    // läuft auf Mittel und lässt diesen Wert unverändert.
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, variant, score_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "hard", "extra", 17, 0, 0, 0, 0, "{}", NOW())',
        [$userId, $snakeGameId]
    );

    echo "\nRunde im Browser\n";
    $cdp->navigate($baseUrl . '/games/snake/?e2e=1&difficulty=hard&variant=extra', '/games/snake/');
    $gate = $cdp->evaluate(
        '(function(){ var r = document.querySelector(".gp-snake"); return r ? r.getAttribute("data-e2e") : null; })()'
    );
    sb_check('E2E-Hook ist auf dem Testserver aktiv', $gate === '1', 'data-e2e=' . json_encode($gate));
    $ready = chrome_test_wait(
        $cdp,
        '(function(){ return !!window.__snakeE2E && !!document.getElementById("snake-start")'
        . ' && !!document.querySelector(\'#snake-variants [data-variant="extra"]\'); })()',
        15,
        'Snake-Seite'
    );
    sb_check('Snake-Seite und E2E-Hook sind bereit', $ready);

    echo "\nVollbild\n";
    $fsButton = $cdp->evaluate(
        '(function(){ var b = document.getElementById("snake-full");'
        . ' if (!b || b.hidden) return null; b.click(); return "ok"; })()'
    );
    sb_check('Vollbild-Knopf ist sichtbar und bedienbar', $fsButton === 'ok', json_encode($fsButton));
    $fsOn = chrome_test_wait(
        $cdp,
        '(function(){ var r = document.querySelector(".gp-snake");'
        . ' return !!(r && r.classList.contains("snake-fs")); })()',
        6,
        'Vollbild'
    );
    sb_check('Vollbild legt die Spiel-Shell über die Seite', $fsOn);
    $fsLocked = $cdp->evaluate('document.documentElement.classList.contains("snake-fs-open")');
    sb_check('Vollbild sperrt den Seiten-Scroll', $fsLocked === true, json_encode($fsLocked));
    $cdp->evaluate('window.scrollTo(0, 0); window.scrollBy(0, 250);');
    $fsScroll = $cdp->evaluate('window.scrollY');
    sb_check('Scrollversuch im Vollbild bleibt ohne Wirkung', (int)$fsScroll === 0, json_encode($fsScroll));
    $cdp->evaluate('document.getElementById("snake-full").click()');
    $fsOff = chrome_test_wait(
        $cdp,
        '(function(){ var r = document.querySelector(".gp-snake");'
        . ' return !document.fullscreenElement && r && !r.classList.contains("snake-fs")'
        . ' && !document.documentElement.classList.contains("snake-fs-open"); })()',
        6,
        'Vollbild beenden'
    );
    sb_check('Vollbild lässt sich wieder beenden', $fsOff);

    // Spätes fullscreenchange nach dem Beenden (z. B. verspätete Browser-
    // Antwort) darf die Shell nicht wieder öffnen.
    $fsRace = $cdp->evaluate(
        '(function () {'
        . ' var b = document.getElementById("snake-full");'
        . ' var root = document.querySelector(".gp-snake");'
        . ' var orig = root.requestFullscreen;'
        . ' root.requestFullscreen = function () { return new Promise(function () {}); };'
        . ' b.click(); b.click();'
        . ' Object.defineProperty(document, "fullscreenElement", {'
        . '   configurable: true, get: function () { return root; }'
        . ' });'
        . ' document.dispatchEvent(new Event("fullscreenchange"));'
        . ' var out = { fs: root.classList.contains("snake-fs"),'
        . '   lock: document.documentElement.classList.contains("snake-fs-open") };'
        . ' delete document.fullscreenElement;'
        . ' root.requestFullscreen = orig;'
        . ' return out;'
        . '})()'
    );
    sb_check('Spätes Vollbild nach dem Beenden bleibt aus',
        is_array($fsRace) && empty($fsRace['fs']) && empty($fsRace['lock']),
        json_encode($fsRace));

    $deep = $cdp->evaluate(
        '(function () {'
        . ' var b = document.getElementById("snake-best");'
        . ' var m = document.getElementById("snake-best-meta");'
        . ' var s = window.__snakeE2E.state();'
        . ' return { best: b ? b.textContent.trim() : null, meta: m ? m.textContent.trim() : null,'
        . '   variant: s.variant, difficulty: s.difficulty };'
        . '})()'
    );
    sb_check('Direktlink lädt Extra und Schwer',
        is_array($deep) && ($deep['variant'] ?? '') === 'extra' && ($deep['difficulty'] ?? '') === 'hard',
        json_encode($deep));
    sb_check('Direktlink zeigt den Server-Bestwert',
        is_array($deep) && (int)($deep['best'] ?? -1) === 17, json_encode($deep));
    sb_check('Direktlink nennt Version und Stufe',
        is_array($deep) && ($deep['meta'] ?? '') === 'Extra · Schwer', json_encode($deep));

    // Eine Runde reicht nicht immer: Bleibt der Autopilot vor dem 20. Futter
    // hängen, fehlen Goldapfel (7. Futter) und Regenbogen-Frucht (20. Futter).
    // Darum bis zu drei Runden mit frischem Seed versuchen; die Prüfungen
    // unten entscheiden danach über das Ergebnis.
    $run = null;
    $roundAttempts = 3;
    for ($roundAttempt = 1; $roundAttempt <= $roundAttempts; $roundAttempt++) {
        // Je Runde neu setzen: Sonst bewerten die Prüfungen unten ein
        // Ergebnis aus einem früheren Anlauf.
        $run = null;
        if ($roundAttempt > 1) {
            // Neue Spielseite: Die nächste Runde bekommt einen neuen Seed.
            $cdp->navigate($baseUrl . '/games/snake/?e2e=1&difficulty=hard&variant=extra', '/games/snake/');
            chrome_test_wait(
                $cdp,
                '!!window.__snakeE2E && !!document.getElementById("snake-start")'
                . ' && !!document.querySelector(\'#snake-variants [data-variant="extra"]\')',
                20,
                'Snake-Seite'
            );
        }

    $started = $cdp->evaluate(
        '(function () {'
        . ' var m = document.querySelector(\'#snake-diff [data-diff="medium"]\');'
        . ' if (m) m.click();'
        . ' document.querySelector(\'#snake-variants [data-variant="extra"]\').click();'
        . ' document.dispatchEvent(new KeyboardEvent("keydown", { key: "ArrowUp", bubbles: true, cancelable: true }));'
        . ' return window.__snakeE2E.state().variant;'
        . '})()'
    );
    if ($roundAttempt === 1) sb_check('Extra-Version ist gewählt', $started === 'extra', (string)$started);
    $running = chrome_test_wait(
        $cdp,
        '(function(){ var s = window.__snakeE2E.state(); return s.phase === "running" ? s : null; })()',
        15,
        'Rundenstart'
    );
    if ($roundAttempt === 1) sb_check('Runde läuft nach dem Start', $running);
    $startState = $cdp->evaluate('window.__snakeE2E.state()');
    if ($roundAttempt === 1) sb_check('Pfeiltaste startet die Runde',
        is_array($startState) && (($startState['dir'] ?? '') === 'up' || (int)($startState['queue'] ?? 0) > 0),
        json_encode($startState));

    // Autopilot im Browser: BFS zum Futter, danach in die nächste Wand.
    // Die Tasten laufen über den echten keydown-Pfad der Spielseite.
    $cdp->evaluate(
        '(function () {'
        . ' var api = window.__snakeE2E;'
        . ' if (!api) { window.__snakeRun = { done: true, error: "kein E2E-Hook" }; return true; }'
        . ' var TARGET = 20;'
        . ' var keys = { up: "ArrowUp", down: "ArrowDown", left: "ArrowLeft", right: "ArrowRight" };'
        . ' var opposite = { up: "down", down: "up", left: "right", right: "left" };'
        . ' var delta = { up: [0, -1], down: [0, 1], left: [-1, 0], right: [1, 0] };'
        . ' var timer = null, wallDir = null, startedAt = Date.now();'
        . ' function press(dir) { document.dispatchEvent(new KeyboardEvent("keydown", { key: keys[dir], bubbles: true, cancelable: true })); }'
        . ' function blocked(st) { var m = {}; (st.obstacles || []).forEach(function (c) { m[c[0] + "," + c[1]] = true; }); (st.body || []).forEach(function (c) { m[c[0] + "," + c[1]] = true; }); return m; }'
        . ' function bfs(st) {'
        . '   if (!st.food) return null;'
        . '   var m = blocked(st), head = st.body[0];'
        . '   delete m[head[0] + "," + head[1]];'
        . '   var queue = [[head[0], head[1], null]], seen = {}; seen[head[0] + "," + head[1]] = true;'
        . '   var reverse = opposite[st.dir], dirs = ["up", "left", "down", "right"];'
        . '   while (queue.length) {'
        . '     var cur = queue.shift(), x = cur[0], y = cur[1], first = cur[2];'
        . '     if (first !== null && x === st.food[0] && y === st.food[1]) return first;'
        . '     for (var i = 0; i < dirs.length; i++) {'
        . '       var d = dirs[i];'
        . '       if (first === null && d === reverse) continue;'
        . '       var nx = x + delta[d][0], ny = y + delta[d][1], k = nx + "," + ny;'
        . '       if (nx < 0 || nx >= st.cols || ny < 0 || ny >= st.rows || m[k] || seen[k]) continue;'
        . '       seen[k] = true; queue.push([nx, ny, first === null ? d : first]);'
        . '     }'
        . '   }'
        . '   return null;'
        . ' }'
        . ' function space(st, dir) {'
        . '   var d = delta[dir], head = st.body[0], nx = head[0] + d[0], ny = head[1] + d[1];'
        . '   if (nx < 0 || nx >= st.cols || ny < 0 || ny >= st.rows) return -1;'
        . '   var k = nx + "," + ny, obstacles = {};'
        . '   (st.obstacles || []).forEach(function (c) { obstacles[c[0] + "," + c[1]] = true; });'
        . '   if (obstacles[k]) return -1;'
        . '   var body = st.body.map(function (c) { return [c[0], c[1]]; });'
        . '   var eat = st.food && nx === st.food[0] && ny === st.food[1];'
        . '   var check = eat ? body : body.slice(0, -1);'
        . '   for (var i = 0; i < check.length; i++) if (check[i][0] === nx && check[i][1] === ny) return -1;'
        . '   var bm = obstacles; body.forEach(function (c) { bm[c[0] + "," + c[1]] = true; });'
        . '   delete bm[head[0] + "," + head[1]]; bm[k] = true;'
        . '   var q = [[nx, ny]], seen = {}, count = 0; seen[k] = true;'
        . '   while (q.length) { var p = q.shift(); count++;'
        . '     for (var j = 0; j < 4; j++) { var dd = delta[["up", "left", "down", "right"][j]];'
        . '       var ax = p[0] + dd[0], ay = p[1] + dd[1], kk = ax + "," + ay;'
        . '       if (ax < 0 || ax >= st.cols || ay < 0 || ay >= st.rows || bm[kk] || seen[kk]) continue;'
        . '       seen[kk] = true; q.push([ax, ay]);'
        . '     }'
        . '   }'
        . '   return count;'
        . ' }'
        . ' function choose(st) {'
        . '   var first = bfs(st); if (first) return first;'
        . '   var reverse = opposite[st.dir], best = st.dir, bestSpace = -2;'
        . '   ["up", "left", "down", "right"].forEach(function (d) {'
        . '     if (d === reverse) return; var s = space(st, d);'
        . '     if (s > bestSpace) { bestSpace = s; best = d; }'
        . '   });'
        . '   return best;'
        . ' }'
        . ' function finish(st, extra) {'
        . '   clearInterval(timer);'
        . '   window.__snakeRun = Object.assign({ done: true, score: st.score, ticks: st.ticks, seed: st.seed,'
        . '     difficulty: st.difficulty, variant: st.variant, moves: st.moves, bonus: st.bonus,'
        . '     gold: st.gold, rainbow: st.rainbow, target: TARGET }, extra || {});'
        . ' }'
        . ' timer = setInterval(function () {'
        . '   var st;'
        . '   try { st = api.state(); } catch (e) { clearInterval(timer); window.__snakeRun = { done: true, error: String(e) }; return; }'
        . '   if (st.phase === "over") { finish(st); return; }'
        . '   if (st.phase === "idle") { finish(st, { error: "Runde nicht gestartet" }); return; }'
        . '   if (Date.now() - startedAt > 150000) { finish(st, { timeout: true }); return; }'
        . '   if (st.phase !== "running" || st.queue > 0) return;'
        . '   if (!wallDir && st.score >= TARGET) {'
        . '     var dist = { up: st.body[0][1], down: st.rows - 1 - st.body[0][1], left: st.body[0][0], right: st.cols - 1 - st.body[0][0] };'
        . '     var options = ["up", "down", "left", "right"].filter(function (d) { return d !== opposite[st.dir]; });'
        . '     options.sort(function (a, b) { return dist[a] - dist[b]; });'
        . '     wallDir = options[0];'
        . '   }'
        . '   if (wallDir) { press(wallDir); return; }'
        . '   var dir = choose(st); if (dir && dir !== st.dir) press(dir);'
        . ' }, 30);'
        . ' return true;'
        . '})()'
    );

        if (chrome_test_wait($cdp, '!!(window.__snakeRun && window.__snakeRun.done)', 180, 'Runde')) {
            $run = $cdp->evaluate('window.__snakeRun');
        }
        if (!is_array($run)) {
            if ($roundAttempt < $roundAttempts) {
                echo "  … Runde {$roundAttempt}: kein Ergebnis – nächster Versuch.\n";
                continue;
            }
            break;
        }
        // Ab dem Ziel aus dem Autopiloten (20 Futter) liegen Goldapfel und
        // Regenbogen-Frucht im Plan. Eine kürzere Runde sagt nichts über die
        // Extra-Version aus.
        if ((int)($run['score'] ?? 0) >= (int)($run['target'] ?? 20)) break;
        echo "  … Runde {$roundAttempt}: nur " . (int)($run['score'] ?? 0)
            . " Futter – nächster Versuch.\n";
    }
    sb_check('Browser-Runde ist beendet', is_array($run), json_encode($run));
    if (!is_array($run)) throw new RuntimeException('Browser-Runde lieferte kein Ergebnis.');
    sb_check('Autopilot sammelt Futter', (int)($run['score'] ?? 0) >= 6, json_encode([
        'score' => $run['score'] ?? null,
        'ticks' => $run['ticks'] ?? null,
        'error' => $run['error'] ?? null,
        'timeout' => $run['timeout'] ?? null,
    ]));
    sb_check('Autopilot isst in Extra einen Goldapfel', (int)($run['gold'] ?? 0) >= 1, json_encode([
        'score' => $run['score'] ?? null,
        'gold' => $run['gold'] ?? null,
        'bonus' => $run['bonus'] ?? null,
    ]));
    sb_check('Autopilot isst in Extra eine Regenbogen-Frucht', (int)($run['rainbow'] ?? 0) >= 1, json_encode([
        'score' => $run['score'] ?? null,
        'rainbow' => $run['rainbow'] ?? null,
        'bonus' => $run['bonus'] ?? null,
        'timeout' => $run['timeout'] ?? null,
    ]));
    sb_check('Extra-Bonus ist mindestens 20 Punkte', (int)($run['bonus'] ?? 0) >= 20,
        'Bonus=' . (int)($run['bonus'] ?? 0));

    // Ergebnis-Hub abwarten und den angezeigten Futter-Wert lesen.
    $hubReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 60, 'Ergebnis-Hub');
    sb_check('Ergebnis-Hub wird angezeigt', $hubReady);
    $hub = $cdp->evaluate(
        '(function () {'
        . ' var h = document.querySelector(".result-hub");'
        . ' if (!h) return null;'
        . ' var stats = {};'
        . ' h.querySelectorAll(".result-hub-stat").forEach(function (el) {'
        . '   var label = el.querySelector("span"), value = el.querySelector("strong");'
        . '   if (label && value) stats[label.textContent.trim()] = value.textContent.trim();'
        . ' });'
        . ' var title = h.querySelector("#result-hub-title");'
        . ' return { title: title ? title.textContent.trim() : "", stats: stats };'
        . '})()'
    );
    sb_check('Ergebnis-Hub hat einen Futter-Wert', is_array($hub) && isset($hub['stats']['Futter']), json_encode($hub));
    sb_check('Ergebnis-Hub nennt die Extra-Version',
        is_array($hub) && isset($hub['stats']['Bestwert · Extra · Mittel']), json_encode($hub));

    $hubScore = is_array($hub) ? (int)($hub['stats']['Futter'] ?? -1) : -1;
    $row = db_row(
        'SELECT id, difficulty, variant, score_value, aux_value, detail FROM game_scores
          WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $snakeGameId]
    );
    $detail = json_decode((string)($row['detail'] ?? ''), true) ?: [];
    $serverScore = (int)($row['score_value'] ?? -1);

    echo "\nAbgleich\n";
    sb_check('Hub zeigt die Client-Punktzahl', $hubScore === (int)($run['score'] ?? -2),
        'Hub=' . $hubScore . ' Client=' . (int)($run['score'] ?? -2));
    sb_check('Server-Punktzahl stimmt mit dem Hub überein', $serverScore === $hubScore,
        'Server=' . $serverScore . ' Hub=' . $hubScore);
    sb_check('Server-Score ist plausibel', $serverScore >= 6, 'Server=' . $serverScore);
    sb_check('Server hat die Extra-Version gespeichert',
        ($row['variant'] ?? '') === 'extra' && ($detail['variant'] ?? '') === 'extra',
        json_encode(['variant' => $row['variant'] ?? null, 'detail' => $detail]));
    sb_check('Server-Seed stimmt mit dem Client überein',
        (int)($detail['seed'] ?? -1) === (int)($run['seed'] ?? -2),
        'Server=' . (int)($detail['seed'] ?? -1) . ' Client=' . (int)($run['seed'] ?? -2));
    sb_check('Browser-Runde ist serverseitig abgerechnet',
        db_row('SELECT status FROM game_sessions WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$userId])['status'] === 'finished');

    $replay = snake_replay(
        (int)($run['seed'] ?? 0),
        is_array($run['moves'] ?? null) ? $run['moves'] : [],
        (string)($run['difficulty'] ?? 'medium'),
        (string)($run['variant'] ?? 'original')
    );
    sb_check('Replay aus Seed und Ticks ergibt denselben Wert',
        !empty($replay['ok']) && (int)($replay['food'] ?? -1) === $hubScore,
        json_encode($replay));
    sb_check('Replay sieht die Superfoods wie der Client',
        (int)($replay['gold'] ?? -1) === (int)($run['gold'] ?? -2)
        && (int)($replay['bonus'] ?? -1) === (int)($run['bonus'] ?? -2),
        json_encode(['replay' => $replay, 'client' => ['gold' => $run['gold'] ?? null, 'bonus' => $run['bonus'] ?? null]]));

    echo "\nErgebnis-Hub im Querformat\n";
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 844, 'height' => 390, 'deviceScaleFactor' => 2, 'mobile' => true,
    ]);
    usleep(300000);
    $fitLandscape = chrome_test_hub_fit($cdp);
    sb_check('Ergebnis-Hub im Querformat (844×390) zeigt alle Knöpfe ohne Scrollen',
        !empty($fitLandscape['allButtonsInView']) && !empty($fitLandscape['allButtonsHit'])
        && !empty($fitLandscape['noScroll']) && !empty($fitLandscape['dialogInView'])
        && (int)($fitLandscape['vw'] ?? 0) === 844 && (int)($fitLandscape['vh'] ?? 0) === 390,
        json_encode($fitLandscape));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 640, 'height' => 360, 'deviceScaleFactor' => 2, 'mobile' => true,
    ]);
    usleep(300000);
    $fitSmall = chrome_test_hub_fit($cdp);
    sb_check('Ergebnis-Hub im Querformat (640×360) zeigt alle Knöpfe ohne Scrollen',
        !empty($fitSmall['allButtonsInView']) && !empty($fitSmall['allButtonsHit'])
        && !empty($fitSmall['noScroll']) && !empty($fitSmall['dialogInView']),
        json_encode($fitSmall));
} catch (Throwable $e) {
    sb_check('Snake-Browser-Test ohne Ausnahme', false, $e->getMessage());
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
    ? "Alle {$checks} Snake-Browser-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Snake-Browser-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
