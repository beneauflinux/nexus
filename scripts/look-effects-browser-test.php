<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Look-Effekte im Browser
 * ============================================================================
 * Prüft mit echtem Chrome (headless, CDP):
 *   - Shop: Effekt-Vorschau ist sichtbar und statisch (Verlauf + Funke),
 *     Karten sind ausgerüstet bzw. als „Effekt · Verdient“ markiert.
 *   - Pong: Leuchtspur läuft im Spiel (`data-effect-applied="trail"`),
 *     `html.calm-mode` entfernt sie sofort und nimmt sie danach zurück.
 *   - Snake: Funkenspur setzt den Marker im laufenden Spiel.
 *   - 2048: Sternenfunken erscheinen beim ersten Verschmelzen, inklusive
 *     Teilchen im `.gp-sparks`-Layer.
 *   - Stack Tower: Staub beim Aufsetzen setzt den Marker (`gold`).
 *   - Block Blast und Blockfill: Staub-Ebene ist im DOM, der gemeinsame
 *     Helfer erzeugt Teilchen mit den richtigen Keyframes, `calm-mode`
 *     schaltet die Erlaubnis ab, Aufräumen entfernt die Teilchen.
 *   - `prefers-reduced-motion: reduce`: keine Effektspur in Pong.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/look-effects-browser-test.php [URL]
 *
 * Ohne Chrome wird der Test übersprungen (Exit 0). In der CI verlangt
 * SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/look-effects-browser-test.php');

const LEB_PASSWORD = 'LookEffectsBrowser123!';

$checks = 0;
$failures = 0;
$createdIds = [];

function leb_check(string $label, bool $ok, string $detail = ''): void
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

function leb_click_selector(ChromeCdp $cdp, string $selector): bool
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
    foreach (['mousePressed', 'mouseReleased'] as $type) {
        $cdp->call('Input.dispatchMouseEvent', [
            'type' => $type, 'x' => $x, 'y' => $y,
            'button' => 'left', 'buttons' => $type === 'mousePressed' ? 1 : 0, 'clickCount' => 1,
        ]);
    }
    return true;
}

function leb_marker(ChromeCdp $cdp, string $rootId): string
{
    $value = $cdp->evaluate(
        '(function(){ var r = document.getElementById(' . json_encode($rootId) . ');'
        . ' return r ? (r.getAttribute("data-effect-applied") || "") : "root-fehlt"; })()'
    );
    return (string)$value;
}

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');

$chrome = chrome_test_find();
if ($chrome === null) {
    if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
        leb_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
    } else {
        echo "  ⊘ Look-Effekte (Browser) – ÜBERSPRUNGEN: kein Chrome/Chromium gefunden\n";
    }
    echo "\n" . ($failures === 0 ? "Optionaler Browser-Test übersprungen.\n" : "Browser-Test fehlgeschlagen.\n");
    exit($failures === 0 ? 0 : 1);
}

$profile = '';
$log = '';
$proc = null;
$cdp = null;

try {
    $username = 'leb_' . bin2hex(random_bytes(6));
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(LEB_PASSWORD, PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    $createdIds[] = $userId;
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, 0, 30)', [$userId]);

    // Spiele freischalten und je einen Effekt ausrüsten.
    $equipped = [
        'pong' => ['pong.effect', 'pong_effect_trail'],
        'snake' => ['snake.effect', 'snake_effect_glitter'],
        'g2048' => ['g2048.effect', 'g2048_effect_stars'],
        'stack' => ['stack.effect', 'stack_effect_perfect'],
        'blockblast' => ['blockblast.effect', 'blockblast_effect_ember'],
        'blockfill' => ['blockfill.effect', 'blockfill_effect_gold'],
    ];
    foreach ($equipped as [$slot, $itemKey]) {
        dbq('INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid) VALUES (?, ?, "cosmetic", 0)', [$userId, $itemKey]);
        dbq(
            'INSERT INTO user_cosmetic_equipment (user_id, slot, item_key) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE item_key = VALUES(item_key)',
            [$userId, $slot, $itemKey]
        );
    }
    foreach (['pong', 'snake', 'g2048', 'stack', 'blockblast', 'blockfill'] as $gameKey) {
        $game = db_row('SELECT id FROM games WHERE game_key = ?', [$gameKey]);
        if ($game) {
            dbq('INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid) VALUES (?, ?, "game", 0)',
                [$userId, 'game:' . (int)$game['id']]);
        }
    }

    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_look_fx_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_look_fx.log';
    @unlink($log);
    $proc = chrome_test_start($chrome, $port, $profile, $log);
    $cdp = new ChromeCdp(chrome_test_target($port, $log));
    $cdp->call('Page.bringToFront');
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 1280, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);

    echo "\nLogin\n";
    $cdp->navigate($baseUrl . '/login.php', '/login.php');
    $login = $cdp->evaluate(
        '(function () {'
        . ' var i = document.getElementById("identity"); var p = document.getElementById("password");'
        . ' if (!i || !p || !i.form) return "Felder fehlen";'
        . ' i.value = ' . json_encode($username) . '; p.value = ' . json_encode(LEB_PASSWORD) . ';'
        . ' i.form.submit(); return "ok";'
        . '})()'
    );
    leb_check('Login-Formular ist bedienbar', $login === 'ok', (string)$login);
    leb_check('Browser ist als Testkonto angemeldet', chrome_test_wait(
        $cdp,
        '(function () { return String(location.pathname) !== "/login.php" && !!(window.Platform && Platform.user); })()',
        15,
        'Login'
    ));

    echo "\nShop: Effekt-Vorschau und Karten\n";
    $cdp->navigate($baseUrl . '/shop.php?tab=looks&game=pong', '/shop.php?tab=looks&game=pong');
    leb_check('Pong-Shop mit Effekt-Karten ist geladen', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && !!document.getElementById("item-pong_effect_trail") && !!document.getElementById("item-pong_effect_aurora"); })()',
        15,
        'Shop'
    ));
    $shopState = $cdp->evaluate(
        '(function () {'
        . ' var trail = document.getElementById("item-pong_effect_trail");'
        . ' var aurora = document.getElementById("item-pong_effect_aurora");'
        . ' var art = trail ? trail.querySelector(".look-preview-effect .look-preview-art") : null;'
        . ' var before = art ? getComputedStyle(art, "::before") : null;'
        . ' var after = art ? getComputedStyle(art, "::after") : null;'
        . ' var subs = Array.prototype.map.call(document.querySelectorAll(".looks-subtitle"), function (n) { return n.textContent.replace(/\\s+/g, " ").trim(); });'
        . ' var r = trail ? trail.getBoundingClientRect() : null;'
        . ' return {'
        . '   trailOwned: !!(trail && trail.classList.contains("is-owned")),'
        . '   trailEquipped: !!(trail && trail.classList.contains("is-equipped")),'
        . '   auroraSlot: aurora && aurora.querySelector(".looks-slot") ? aurora.querySelector(".looks-slot").textContent.trim() : "",'
        . '   hasPreview: !!art,'
        . '   beforeBg: before ? before.backgroundImage : "",'
        . '   beforeAnim: before ? before.animationName : "",'
        . '   afterBg: after ? after.backgroundImage : "",'
        . '   subtitles: subs,'
        . '   cardWidth: r ? Math.round(r.width) : 0,'
        . '   scrollWidth: document.documentElement.scrollWidth,'
        . '   innerWidth: window.innerWidth'
        . ' }; })()'
    );
    leb_check('Effekt-Vorschau ist statisch sichtbar (Verlauf und Funke)',
        is_array($shopState) && !empty($shopState['hasPreview'])
        && str_contains((string)($shopState['beforeBg'] ?? ''), 'linear-gradient')
        && str_contains((string)($shopState['afterBg'] ?? ''), 'radial-gradient')
        && ($shopState['beforeAnim'] ?? '') === 'none'
        && (int)($shopState['cardWidth'] ?? 0) > 60,
        json_encode($shopState));
    leb_check('Effekt-Karten zeigen Angelegt und „Effekt · Verdient“',
        is_array($shopState) && !empty($shopState['trailOwned']) && !empty($shopState['trailEquipped'])
        && ($shopState['auroraSlot'] ?? '') === 'Effekt · Verdient');
    $subtitles = is_array($shopState) ? (array)($shopState['subtitles'] ?? []) : [];
    $subSingle = null;
    $subFx = null;
    $subEarned = null;
    foreach ($subtitles as $i => $label) {
        if ($subSingle === null && str_starts_with($label, 'Einzelne Looks')) $subSingle = $i;
        if ($subFx === null && str_starts_with($label, 'Effekte')) $subFx = $i;
        if ($subEarned === null && str_starts_with($label, 'Verdient')) $subEarned = $i;
    }
    leb_check('Abschnitte stehen in der Reihenfolge Einzelne Looks, Effekte, Verdient',
        $subSingle !== null && $subFx !== null && $subEarned !== null
        && $subSingle < $subFx && $subFx < $subEarned,
        json_encode($subtitles));
    leb_check('Shop läuft bei 1280 px nicht waagerecht über',
        (int)($shopState['scrollWidth'] ?? 9999) <= (int)($shopState['innerWidth'] ?? 0) + 1);

    echo "\nPong: Leuchtspur und ruhiger Modus\n";
    $cdp->navigate($baseUrl . '/games/pong/?e2e=1&difficulty=medium', '/games/pong/');
    leb_check('Pong ist geladen und der Startknopf ist aktiv', chrome_test_wait(
        $cdp,
        '(function () { var b = document.getElementById("pong-start"); return document.readyState === "complete" && !!window.GameEffects && !!b && !b.disabled; })()',
        15,
        'Pong bereit'
    ));
    $pongRoot = $cdp->evaluate('(function(){ var r = document.getElementById("pong-root"); return { effect: r ? r.getAttribute("data-look-effect") : "", fx: typeof window.GameEffects }; })()');
    leb_check('Pong trägt data-look-effect="trail" und hat den Effekt-Helfer',
        is_array($pongRoot) && ($pongRoot['effect'] ?? '') === 'trail' && ($pongRoot['fx'] ?? '') === 'object',
        json_encode($pongRoot));
    leb_check('Pong-Startknopf lässt sich klicken', leb_click_selector($cdp, '#pong-start'));
    leb_check('Pong-Runde läuft', chrome_test_wait($cdp, 'window.__pongE2E && window.__pongE2E.state().phase === "running"', 10, 'Pong läuft'));
    leb_check('Leuchtspur wird im laufenden Spiel angewendet', chrome_test_wait(
        $cdp,
        'document.getElementById("pong-root").getAttribute("data-effect-applied") === "trail"',
        10,
        'Pong-Effekt'
    ));
    $cdp->evaluate('document.documentElement.classList.add("calm-mode"); "ok"');
    leb_check('calm-mode entfernt die Leuchtspur sofort', chrome_test_wait(
        $cdp,
        '!document.getElementById("pong-root").getAttribute("data-effect-applied")',
        6,
        'Pong ruhig'
    ));
    $cdp->evaluate('document.documentElement.classList.remove("calm-mode"); "ok"');
    leb_check('Ohne calm-mode kehrt die Leuchtspur zurück', chrome_test_wait(
        $cdp,
        'document.getElementById("pong-root").getAttribute("data-effect-applied") === "trail"',
        8,
        'Pong Effekt zurück'
    ));

    echo "\nSnake: Funkenspur\n";
    $cdp->navigate($baseUrl . '/games/snake/?e2e=1&difficulty=medium', '/games/snake/');
    leb_check('Snake ist geladen und der Startknopf ist aktiv', chrome_test_wait(
        $cdp,
        '(function () { var b = document.getElementById("snake-start"); return document.readyState === "complete" && !!window.GameEffects && !!window.__snakeE2E && !!b && !b.disabled; })()',
        15,
        'Snake bereit'
    ));
    $snakeRoot = $cdp->evaluate('(function(){ var r = document.getElementById("snake-root"); return { effect: r ? r.getAttribute("data-look-effect") : "", fx: typeof window.GameEffects }; })()');
    leb_check('Snake trägt data-look-effect="sparkle" und hat den Effekt-Helfer',
        is_array($snakeRoot) && ($snakeRoot['effect'] ?? '') === 'sparkle' && ($snakeRoot['fx'] ?? '') === 'object',
        json_encode($snakeRoot));
    leb_check('Snake-Startknopf lässt sich klicken', leb_click_selector($cdp, '#snake-start'));
    leb_check('Snake-Runde läuft', chrome_test_wait($cdp, 'window.__snakeE2E.state().phase === "running"', 10, 'Snake läuft'));
    leb_check('Funkenspur wird im laufenden Spiel angewendet', chrome_test_wait(
        $cdp,
        'document.getElementById("snake-root").getAttribute("data-effect-applied") === "sparkle"',
        10,
        'Snake-Effekt'
    ));

    echo "\n2048: Sternenfunken beim Verschmelzen\n";
    $cdp->navigate($baseUrl . '/games/2048/', '/games/2048/');
    leb_check('2048 ist geladen und der Effekt-Helfer aktiv', chrome_test_wait(
        $cdp,
        'document.readyState === "complete" && !!window.GameEffects && !!document.getElementById("board")',
        15,
        '2048 bereit'
    ));
    $g2048Root = $cdp->evaluate(
        '(function () { var r = document.querySelector("[data-look-game=\\"g2048\\"]");'
        . ' var cs = r ? getComputedStyle(r) : null;'
        . ' return { effect: r ? r.getAttribute("data-look-effect") : "",'
        . '   c1: cs ? cs.getPropertyValue("--look-effect-color").trim() : "",'
        . '   c2: cs ? cs.getPropertyValue("--look-effect-color-2").trim() : "" }; })()'
    );
    leb_check('2048 trägt data-look-effect="stars" und die Eisblau-Variablen',
        is_array($g2048Root) && ($g2048Root['effect'] ?? '') === 'stars'
        && ($g2048Root['c1'] ?? '') === '#7dd3fc' && ($g2048Root['c2'] ?? '') === '#f0f9ff',
        json_encode($g2048Root));
    $started2048 = chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var gate = document.querySelector("[data-game-start-gate]:not([hidden]) [data-game-start]");'
        . ' if (gate) { gate.click(); return false; }'
        . ' return document.querySelectorAll("#board .gp-tile").length >= 2;'
        . '})()',
        12,
        '2048 Kacheln'
    );
    leb_check('2048 startet mit zwei Kacheln', $started2048);
    $keys2048 = ['ArrowLeft', 'ArrowDown', 'ArrowRight', 'ArrowDown'];
    $fx2048 = null;
    for ($i = 0; $i < 32; $i++) {
        $key = $keys2048[$i % count($keys2048)];
        $cdp->evaluate(
            'document.dispatchEvent(new KeyboardEvent("keydown", { key: ' . json_encode($key) . ', bubbles: true, cancelable: true })); "ok"'
        );
        usleep(200000);
        $state = $cdp->evaluate(
            '(function () { var r = document.querySelector("[data-look-game=\\"g2048\\"]");'
            . ' var layer = document.querySelector("#board .gp-sparks");'
            . ' return { applied: r ? (r.getAttribute("data-effect-applied") || "") : "",'
            . '   particles: layer ? layer.querySelectorAll(".fx-particle").length : 0 }; })()'
        );
        if (is_array($state) && ($state['applied'] ?? '') === 'stars') {
            $fx2048 = $state;
            break;
        }
    }
    leb_check('Sternenfunken erscheinen beim Verschmelzen im .gp-sparks-Layer',
        is_array($fx2048) && ($fx2048['applied'] ?? '') === 'stars' && (int)($fx2048['particles'] ?? 0) > 0,
        json_encode($fx2048));

    echo "\nStack Tower: Staub beim Aufsetzen\n";
    $cdp->navigate($baseUrl . '/games/stack/', '/games/stack/');
    leb_check('Stack Tower ist geladen und der Startknopf ist aktiv', chrome_test_wait(
        $cdp,
        '(function () { var b = document.getElementById("stack-start"); return document.readyState === "complete" && !!window.GameEffects && !!b && !b.disabled; })()',
        15,
        'Stack bereit'
    ));
    $stackRoot = $cdp->evaluate('(function(){ var r = document.getElementById("stack-root"); return { effect: r ? r.getAttribute("data-look-effect") : "", fx: typeof window.GameEffects }; })()');
    leb_check('Stack trägt data-look-effect="gold" und hat den Effekt-Helfer',
        is_array($stackRoot) && ($stackRoot['effect'] ?? '') === 'gold' && ($stackRoot['fx'] ?? '') === 'object',
        json_encode($stackRoot));
    leb_check('Stack-Startknopf lässt sich klicken', leb_click_selector($cdp, '#stack-start'));
    usleep(700000);
    $stackPhase = $cdp->evaluate('(function(){ return window.__stackE2E ? window.__stackE2E.state().phase : "kein-hook"; })()');
    leb_check('Stack-Runde läuft', $stackPhase === 'running', (string)$stackPhase);
    leb_check('Tippen auf das Feld setzt einen Block', leb_click_selector($cdp, '#stack-canvas'));
    leb_check('Staub beim Aufsetzen wird angewendet', chrome_test_wait(
        $cdp,
        'document.getElementById("stack-root").getAttribute("data-effect-applied") === "gold"',
        18,
        'Stack-Effekt'
    ));

    echo "\nBlock Blast und Blockfill: Staub-Ebene, Helfer und Auslöser\n";
    $domChecks = [
        [
            'path' => '/games/block-blast/?e2e=1',
            'root' => '.gp-blast',
            'effect' => 'ember',
            'layer' => 'blast-fx',
            'gameKey' => 'blockblast',
            'kind' => 'ember',
            'anim' => 'blast-fx-dust',
            'needs' => 'blast-board',
            'hook' => '__blastE2E',
            'cells' => '#blast-board .blast-cell',
            'minCells' => 64,
        ],
        [
            'path' => '/games/blockfill/?e2e=1',
            'root' => '.gp-blockfill',
            'effect' => 'gold',
            'layer' => 'bf-fx',
            'gameKey' => 'blockfill',
            'kind' => 'gold',
            'anim' => 'bf-fx-dust',
            'needs' => 'bf-board',
            'hook' => '__blockfillE2E',
            'cells' => '#bf-board .bf-cell',
            'minCells' => 9,
        ],
    ];
    foreach ($domChecks as $case) {
        $cdp->navigate($baseUrl . $case['path'], $case['path']);
        $name = $case['gameKey'];
        $loaded = chrome_test_wait(
            $cdp,
            '(function () { if (document.readyState !== "complete") return false;'
            . ' var gate = document.querySelector("[data-game-start-gate]:not([hidden]) [data-game-start]");'
            . ' if (gate) { gate.click(); return false; }'
            . ' return !!window.GameEffects'
            . ' && !!window.' . $case['hook']
            . ' && !!document.getElementById(' . json_encode($case['needs']) . ')'
            . ' && document.querySelectorAll(' . json_encode($case['cells']) . ').length >= ' . (int)$case['minCells']
            . ' && !!document.getElementById(' . json_encode($case['layer']) . '); })()',
            15,
            $name . ' bereit'
        );
        leb_check($name . ': Seite, Spielfeld und Staub-Ebene sind geladen', $loaded);
        if (!$loaded) continue;
        $probe = $cdp->evaluate(
            '(function () {'
            . ' var root = document.querySelector(' . json_encode($case['root']) . ');'
            . ' var layer = document.getElementById(' . json_encode($case['layer']) . ');'
            . ' if (!root || !layer || !window.GameEffects) return "fehlt";'
            . ' var rect = layer.getBoundingClientRect();'
            . ' var created = window.GameEffects.burst(layer, [{ x: 30, y: 30 }, { x: 54, y: 30 }], {'
            . '   perPoint: 1, max: 4, lifeMs: 500, kind: ' . json_encode($case['kind']) . ','
            . '   gameKey: ' . json_encode($case['gameKey']) . ', allowed: true });'
            . ' var p = layer.querySelector(".fx-particle");'
            . ' var cs = p ? getComputedStyle(p, "::before") : null;'
            . ' var anim = cs ? cs.animationName : "";'
            . ' var res = { effect: root.getAttribute("data-look-effect") || "", created: created,'
            . '   count: layer.querySelectorAll(".fx-particle").length,'
            . '   anim: anim, layerW: Math.round(rect.width), layerH: Math.round(rect.height),'
            . '   allowed: window.GameEffects.effectsAllowed(root) };'
            . ' document.documentElement.classList.add("calm-mode");'
            . ' res.calmAllowed = window.GameEffects.effectsAllowed(root);'
            . ' var calmCs = p ? getComputedStyle(p, "::before") : null;'
            . ' res.calmOpacity = calmCs ? calmCs.opacity : "";'
            . ' res.calmAnim = calmCs ? calmCs.animationName : "";'
            . ' document.documentElement.classList.remove("calm-mode");'
            . ' window.GameEffects.clearLayer(layer);'
            . ' res.after = layer.querySelectorAll(".fx-particle").length;'
            . ' return res; })()'
        );
        leb_check($name . ': Staub-Teilchen entstehen mit den eigenen Keyframes in der Ebene',
            is_array($probe) && ($probe['effect'] ?? '') === $case['effect']
            && (int)($probe['created'] ?? 0) === 2 && (int)($probe['count'] ?? 0) === 2
            && ($probe['anim'] ?? '') === $case['anim']
            && (int)($probe['layerW'] ?? 0) > 50 && (int)($probe['layerH'] ?? 0) > 50
            && !empty($probe['allowed']) && empty($probe['calmAllowed'])
            && (int)($probe['after'] ?? -1) === 0,
            json_encode($probe));
        leb_check($name . ': calm-mode blendet laufende Staub-Teilchen sofort aus',
            is_array($probe) && ($probe['calmOpacity'] ?? '') === '0' && ($probe['calmAnim'] ?? '') === 'none',
            json_encode($probe));

        if ($name === 'blockblast') {
            $trigger = $cdp->evaluate(
                '(function () { if (!window.__blastE2E) return "kein-hook";'
                . ' var root = document.getElementById("blast-root");'
                . ' var layer = document.getElementById("blast-fx");'
                . ' var marker = window.__blastE2E.dust([0, 1, 2, 3, 4, 5, 6, 7]);'
                . ' var p = layer.querySelector(".fx-particle");'
                . ' var cs = p ? getComputedStyle(p, "::before") : null;'
                . ' var res = { marker: marker, count: layer.querySelectorAll(".fx-particle").length,'
                . '   anim: cs ? cs.animationName : "" };'
                . ' window.__blastE2E.clear();'
                . ' res.after = layer.querySelectorAll(".fx-particle").length;'
                . ' res.cleared = root ? (root.getAttribute("data-effect-applied") || "") : "root-fehlt";'
                . ' return res; })()'
            );
            leb_check('blockblast: Staub-Auslöser setzt Teilchen auf die geräumten Zellen und räumt auf',
                is_array($trigger) && ($trigger['marker'] ?? '') === 'ember'
                && (int)($trigger['count'] ?? 0) === 8 && ($trigger['anim'] ?? '') === 'blast-fx-dust'
                && (int)($trigger['after'] ?? -1) === 0 && ($trigger['cleared'] ?? 'x') === '',
                json_encode($trigger));
        }

        if ($name === 'blockfill') {
            $trigger = $cdp->evaluate(
                '(function () { if (!window.__blockfillE2E) return "kein-hook";'
                . ' var root = document.getElementById("blockfill-root");'
                . ' var layer = document.getElementById("bf-fx");'
                . ' var started = window.__blockfillE2E.complete();'
                . ' var p = layer.querySelector(".fx-particle");'
                . ' return { started: started, marker: root ? (root.getAttribute("data-effect-applied") || "") : "",'
                . '   count: layer.querySelectorAll(".fx-particle").length,'
                . '   anim: p ? getComputedStyle(p, "::before").animationName : "",'
                . '   resultOpen: !!document.querySelector(".result-hub-backdrop") }; })()'
            );
            leb_check('blockfill: Abschluss zeigt Staub entlang der Linie, bevor der Ergebnis-Dialog erscheint',
                is_array($trigger) && !empty($trigger['started']) && ($trigger['marker'] ?? '') === 'gold'
                && (int)($trigger['count'] ?? 0) >= 1 && ($trigger['anim'] ?? '') === 'bf-fx-dust'
                && empty($trigger['resultOpen']),
                json_encode($trigger));
            $resultOpen = chrome_test_wait($cdp, '!!document.querySelector(".result-hub-backdrop")', 3, 'Blockfill Ergebnis');
            leb_check('blockfill: Ergebnis-Dialog erscheint nach der Staubdauer', $resultOpen);
            $cdp->evaluate('(function () { var b = document.querySelector(".result-hub-close"); if (b) b.click(); return true; })()');
        }
    }

    echo "\nReduzierte Bewegung (prefers-reduced-motion)\n";
    $cdp->call('Emulation.setEmulatedMedia', [
        'features' => [['name' => 'prefers-reduced-motion', 'value' => 'reduce']],
    ]);
    $cdp->navigate($baseUrl . '/games/pong/?e2e=1&difficulty=medium', '/games/pong/');
    $rmReady = chrome_test_wait(
        $cdp,
        '(function () { var b = document.getElementById("pong-start"); return document.readyState === "complete" && !!window.GameEffects && !!b && !b.disabled; })()',
        15,
        'Pong reduziert bereit'
    );
    leb_check('Pong lädt mit reduzierter Bewegung', $rmReady);
    if ($rmReady) {
        leb_click_selector($cdp, '#pong-start');
        chrome_test_wait($cdp, 'window.__pongE2E && window.__pongE2E.state().phase === "running"', 10, 'Pong reduziert läuft');
        usleep(1800000);
        $rmState = $cdp->evaluate(
            '(function () { var r = document.getElementById("pong-root");'
            . ' return { phase: window.__pongE2E ? window.__pongE2E.state().phase : "",'
            . '   applied: r ? (r.getAttribute("data-effect-applied") || "") : "root-fehlt",'
            . '   allowed: window.GameEffects ? window.GameEffects.effectsAllowed(r) : null }; })()'
        );
        leb_check('Bei reduzierter Bewegung bleibt die Leuchtspur aus',
            is_array($rmState) && ($rmState['applied'] ?? 'x') === '' && empty($rmState['allowed']),
            json_encode($rmState));
    }
    $cdp->call('Emulation.setEmulatedMedia', ['features' => []]);
} catch (Throwable $e) {
    leb_check('Look-Effekte-Browser-Test ohne Ausnahme', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($cdp instanceof ChromeCdp) $cdp->close();
    if ($profile !== '') chrome_test_stop($proc, $profile, $log);
    foreach ($createdIds as $id) {
        try {
            dbq('DELETE FROM users WHERE id = ?', [(int)$id]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Look-Effekt-Browser-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Look-Effekt-Browser-Prüfungen fehlgeschlagen.\n");
exit($failures === 0 ? 0 : 1);
