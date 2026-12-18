<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Ergebnis-Hub im Handy-Querformat
 * ============================================================================
 * Prüft mit echtem Chrome (headless, CDP) alle Spiele mit Ergebnis-Hub:
 *   - ein repräsentativer Hub (4 Kennzahlen, Belohnung mit Rekordzeile und
 *     4 Erfolgen, Hinweis, 6 Aktionen) passt bei 844×390 und 640×360 ohne
 *     Scrollen und zeigt alle Inhalte,
 *   - alle Knöpfe sind sichtbar und treffbar,
 *   - bei Snake, Stack und Flattervogel zusätzlich im Vollbild-Fallback,
 *     bei Stack und Flattervogel bleibt der Ausstiegsknopf frei und treffbar,
 *   - der echte Flattervogel-Hub einer Gast-Runde passt im Querformat.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/result-hub-browser-test.php http://127.0.0.1:8080
 *
 * Ohne Chrome wird der Test übersprungen (Exit 0). In der CI verlangt
 * SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/result-hub-browser-test.php');

$checks = 0;
$failures = 0;

function rh_check(string $label, bool $ok, string $detail = ''): void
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

function rh_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

function rh_fit_ok(
    array $fit,
    int $w,
    int $h,
    int $minStats = 4,
    int $minButtons = 6,
    bool $requireReward = true
): bool {
    $ok = !empty($fit['allButtonsInView']) && !empty($fit['allButtonsHit'])
        && !empty($fit['noScroll']) && !empty($fit['dialogInView'])
        && (int)($fit['vw'] ?? 0) === $w && (int)($fit['vh'] ?? 0) === $h
        && (int)($fit['statsCount'] ?? 0) >= $minStats
        && (int)($fit['buttonsCount'] ?? 0) >= $minButtons
        && !empty($fit['noteVisible']);
    if ($requireReward) {
        $ok = $ok && !empty($fit['rewardVisible']) && !empty($fit['rewardHasPoints'])
            && !empty($fit['rewardHasAchievement']);
    }
    return $ok;
}

/** Zeigt einen repräsentativen Hub mit 4 Kennzahlen, Belohnung, Hinweis und 6 Aktionen. */
function rh_show_hub(ChromeCdp $cdp, string $key, string $mountSelector = ''): bool
{
    $mount = $mountSelector !== ''
        ? 'document.querySelector(' . json_encode($mountSelector) . ')'
        : 'document.body';
    $js = '(function(){'
        . ' var mount = ' . $mount . ';'
        . ' if (!window.GameResult || !mount) return false;'
        . ' window.GameResult.show({'
        . '   mount: mount, gameKey: ' . json_encode($key) . ', difficulty: "medium",'
        . '   title: "Runde beendet", subtitle: "Testwert: 42",'
        . '   stats: ['
        . '     { label: "Punkte", value: "42" },'
        . '     { label: "Bestwert · Mittel", value: "99" },'
        . '     { label: "Serie", value: "7" },'
        . '     { label: "Zeit", value: "1:23" }'
        . '   ],'
        . '   rewardHtml: window.GameResult.rewardHtml({ points: 120, xp: 30, personal_best: true, record: null,'
        . '     achievements: [{ name: "Erste Runde" }, { name: "Erster Sieg" }, { name: "Zehn Bissen" }, { name: "Goldjäger" }] }),'
        . '   note: "Gastmodus – Punkte werden nicht gespeichert. Melde dich an, um Bestwerte und Belohnungen zu sichern.",'
        . '   actions: ['
        . '     { label: "Neue Runde", variant: "primary", onClick: function () {} },'
        . '     { label: "Beenden", onClick: function () {} }'
        . '   ]'
        . ' });'
        . ' return true;'
        . '})()';
    return $cdp->evaluate($js) === true;
}

/** Misst den offenen Hub bei 844×390 und danach bei 640×360. */
function rh_measure_both(ChromeCdp $cdp): array
{
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 844, 'height' => 390, 'deviceScaleFactor' => 2, 'mobile' => true,
    ]);
    usleep(300000);
    $large = chrome_test_hub_fit($cdp);
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 640, 'height' => 360, 'deviceScaleFactor' => 2, 'mobile' => true,
    ]);
    usleep(300000);
    $small = chrome_test_hub_fit($cdp);
    return [$large, $small];
}

/** Prüft Sichtbarkeit, Treffer und Überlappung eines Ausstiegsknopfs neben dem Hub. */
function rh_exit_state(ChromeCdp $cdp, string $exitId): array
{
    $res = $cdp->evaluate(
        '(function(){'
        . ' var e = document.getElementById(' . json_encode($exitId) . ');'
        . ' var d = document.querySelector(".result-hub");'
        . ' if (!e || !d) return null;'
        . ' var er = e.getBoundingClientRect(); var dr = d.getBoundingClientRect();'
        . ' var cs = getComputedStyle(e);'
        . ' var hit = document.elementFromPoint(er.left + er.width / 2, er.top + er.height / 2);'
        . ' return { visible: cs.display !== "none" && cs.visibility !== "hidden" && er.width > 0 && er.height > 0,'
        . '   hit: !!hit && (hit === e || e.contains(hit)),'
        . '   overlap: !(er.right <= dr.left || er.left >= dr.right || er.bottom <= dr.top || er.top >= dr.bottom),'
        . '   rect: { left: Math.round(er.left), top: Math.round(er.top), right: Math.round(er.right), bottom: Math.round(er.bottom) } };'
        . '})()'
    );
    return is_array($res) ? $res : [];
}

$games = [];
foreach (glob(APP_ROOT . '/games/*/*.js') ?: [] as $file) {
    $key = basename(dirname($file));
    $src = (string)file_get_contents($file);
    if (str_contains($src, 'Result.show(') || str_contains($src, 'GameResult.show(')) {
        $games[$key] = true;
    }
}
$games = array_map('strval', array_keys($games));
sort($games);
rh_check('Spiele mit Ergebnis-Hub gefunden',
    count($games) >= 18
    && in_array('snake', $games, true)
    && in_array('stack', $games, true)
    && in_array('flappy', $games, true)
    && in_array('pong', $games, true),
    implode(', ', $games));

$chrome = chrome_test_find();
if ($chrome === null) {
    if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
        rh_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
    } else {
        rh_skip('Ergebnis-Hub-Browser-Test', 'kein Chrome/Chromium gefunden');
    }
    echo "\n" . ($failures === 0 ? "Optionaler Browser-Test übersprungen.\n" : "Browser-Test fehlgeschlagen.\n");
    exit($failures === 0 ? 0 : 1);
}

$flappyFlags = null;
$profile = '';
$log = '';
$proc = null;
$cdp = null;

try {
    $flappyFlags = db_row('SELECT is_premium, unlock_price, unlock_min_level FROM games WHERE game_key = "flappy"');
    if ($flappyFlags) {
        dbq('UPDATE games SET is_premium = 0, unlock_price = 0, unlock_min_level = 1 WHERE game_key = "flappy"');
    }

    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_result_hub_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_result_hub_' . bin2hex(random_bytes(4)) . '.log';
    $proc = chrome_test_start($chrome, $port, $profile, $log);
    $cdp = new ChromeCdp(chrome_test_target($port, $log));
    $cdp->call('Page.enable');
    $cdp->call('Runtime.enable');
    $cdp->call('Emulation.setTouchEmulationEnabled', ['enabled' => true, 'maxTouchPoints' => 1]);

    $stageMounts = [
        'snake' => '.snake-stage',
        'stack' => '.stack-stage',
        'flappy' => '.flappy-stage',
        'pong' => '.pong-stage',
    ];

    echo "Alle Spiele mit Ergebnis-Hub (repräsentativer Hub)\n";
    foreach ($games as $key) {
        $cdp->call('Emulation.setDeviceMetricsOverride', [
            'width' => 844, 'height' => 390, 'deviceScaleFactor' => 2, 'mobile' => true,
        ]);
        $cdp->navigate($baseUrl . '/games/' . $key . '/', '/games/' . $key . '/');
        $ready = chrome_test_wait(
            $cdp,
            '(function(){ return !!window.GameResult && !!window.Platform && document.readyState === "complete"; })()',
            15,
            'Spiel ' . $key
        );
        if (!$ready) {
            rh_check('Ergebnis-Hub passt im Querformat: ' . $key, false, 'Spielseite nicht bereit');
            continue;
        }
        $cdp->evaluate('(function(){ var c = document.getElementById("cookie-notice"); if (c) c.remove(); return true; })()');
        if (!rh_show_hub($cdp, $key, $stageMounts[$key] ?? '')) {
            rh_check('Ergebnis-Hub passt im Querformat: ' . $key, false, 'Hub konnte nicht geöffnet werden');
            continue;
        }
        usleep(250000);
        [$large, $small] = rh_measure_both($cdp);
        $ok = rh_fit_ok($large, 844, 390) && rh_fit_ok($small, 640, 360);
        rh_check('Ergebnis-Hub passt im Querformat (844×390 und 640×360): ' . $key, $ok,
            json_encode(['large' => $large, 'small' => $small], JSON_UNESCAPED_UNICODE));
        $cdp->evaluate('window.GameResult.hide(); true');
    }

    echo "\nVollbild-Fallback (Snake, Stack, Flattervogel)\n";
    $fsGames = [
        'snake' => ['stage' => '.snake-stage', 'root' => '.gp-snake', 'fs' => '.gp-snake.snake-fs', 'exit' => ''],
        'stack' => ['stage' => '.stack-stage', 'root' => '.gp-stack', 'fs' => '.stack-stage.stack-fs', 'exit' => 'stack-fs-exit'],
        'flappy' => ['stage' => '.flappy-stage', 'root' => '.gp-flappy', 'fs' => '.flappy-stage.flappy-fs', 'exit' => 'flappy-fs-exit'],
    ];
    foreach ($fsGames as $key => $cfg) {
        $cdp->call('Emulation.setDeviceMetricsOverride', [
            'width' => 844, 'height' => 390, 'deviceScaleFactor' => 2, 'mobile' => true,
        ]);
        $cdp->navigate($baseUrl . '/games/' . $key . '/', '/games/' . $key . '/');
        $ready = chrome_test_wait(
            $cdp,
            '(function(){ var b = document.getElementById(' . json_encode($key . '-full') . ');'
            . ' return !!window.GameResult && !!b && !b.hidden; })()',
            15,
            'Vollbild-Knopf ' . $key
        );
        if (!$ready) {
            rh_check('Ergebnis-Hub im Vollbild-Fallback passt im Querformat: ' . $key, false, 'Vollbild-Knopf nicht bereit');
            continue;
        }
        $cdp->evaluate('(function(){ var c = document.getElementById("cookie-notice"); if (c) c.remove(); return true; })()');
        $enter = $cdp->evaluate(
            '(function(){'
            . ' Object.defineProperty(document, "fullscreenEnabled", { configurable: true, get: function(){ return false; } });'
            . ' var stage = document.querySelector(' . json_encode($cfg['stage']) . ');'
            . ' var root = document.querySelector(' . json_encode($cfg['root']) . ');'
            . ' if (stage) stage.requestFullscreen = null;'
            . ' if (root) root.requestFullscreen = null;'
            . ' var b = document.getElementById(' . json_encode($key . '-full') . ');'
            . ' if (!b) return false; b.click(); return true;'
            . '})()'
        );
        $fsOn = chrome_test_wait(
            $cdp,
            '(function(){ return !!document.querySelector(' . json_encode($cfg['fs']) . '); })()',
            6,
            'Vollbild-Fallback ' . $key
        );
        if ($enter !== true || !$fsOn) {
            rh_check('Ergebnis-Hub im Vollbild-Fallback passt im Querformat: ' . $key, false, 'Vollbild nicht aktiv');
            continue;
        }
        if (!rh_show_hub($cdp, $key, $cfg['stage'])) {
            rh_check('Ergebnis-Hub im Vollbild-Fallback passt im Querformat: ' . $key, false, 'Hub konnte nicht geöffnet werden');
            continue;
        }
        usleep(250000);
        [$large, $small] = rh_measure_both($cdp);
        $ok = rh_fit_ok($large, 844, 390) && rh_fit_ok($small, 640, 360);
        $detail = ['large' => $large, 'small' => $small];
        if ($cfg['exit'] !== '') {
            $exitSmall = rh_exit_state($cdp, $cfg['exit']);
            $cdp->call('Emulation.setDeviceMetricsOverride', [
                'width' => 844, 'height' => 390, 'deviceScaleFactor' => 2, 'mobile' => true,
            ]);
            usleep(300000);
            $exitLarge = rh_exit_state($cdp, $cfg['exit']);
            $exitOk = !empty($exitLarge['visible']) && !empty($exitLarge['hit']) && empty($exitLarge['overlap'])
                && !empty($exitSmall['visible']) && !empty($exitSmall['hit']) && empty($exitSmall['overlap']);
            $ok = $ok && $exitOk;
            $detail['exitLarge'] = $exitLarge;
            $detail['exitSmall'] = $exitSmall;
        }
        rh_check('Ergebnis-Hub im Vollbild-Fallback passt im Querformat: ' . $key, $ok,
            json_encode($detail, JSON_UNESCAPED_UNICODE));
        $cdp->evaluate('window.GameResult.hide(); true');
    }

    echo "\nEchter Flattervogel-Hub (Gast)\n";
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 844, 'height' => 390, 'deviceScaleFactor' => 2, 'mobile' => true,
    ]);
    $cdp->navigate($baseUrl . '/games/flappy/', '/games/flappy/');
    $ready = chrome_test_wait(
        $cdp,
        '(function(){ var b = document.getElementById("flappy-start"); return !!window.GameResult && !!b && !b.hidden; })()',
        15,
        'Flattervogel'
    );
    if (!$ready) {
        rh_check('Echter Flattervogel-Hub passt im Querformat', false, 'Spielseite nicht bereit');
    } else {
        $cdp->evaluate('(function(){ var c = document.getElementById("cookie-notice"); if (c) c.remove(); return true; })()');
        $cdp->evaluate('document.getElementById("flappy-start").click(); true');
        $hubReady = chrome_test_wait($cdp, '!!document.querySelector(".result-hub")', 15, 'Flattervogel-Hub');
        if (!$hubReady) {
            rh_check('Echter Flattervogel-Hub passt im Querformat', false, 'Hub nicht erschienen');
        } else {
            usleep(300000);
            $hubInfo = $cdp->evaluate(
                '(function(){ var h = document.querySelector(".result-hub"); if (!h) return null;'
                . ' return { stats: h.querySelectorAll(".result-hub-stat").length,'
                . '   buttons: h.querySelectorAll(".result-hub-actions .btn").length,'
                . '   title: (h.querySelector("#result-hub-title") || {}).textContent || "" }; })()'
            );
            [$large, $small] = rh_measure_both($cdp);
            $ok = is_array($hubInfo) && (int)($hubInfo['stats'] ?? 0) >= 2
                && (int)($hubInfo['buttons'] ?? 0) >= 5
                && rh_fit_ok($large, 844, 390, 2, 5, false)
                && rh_fit_ok($small, 640, 360, 2, 5, false);
            rh_check('Echter Flattervogel-Hub passt im Querformat (844×390 und 640×360)', $ok,
                json_encode(['hub' => $hubInfo, 'large' => $large, 'small' => $small], JSON_UNESCAPED_UNICODE));
            $cdp->evaluate('window.GameResult.hide(); true');
        }
    }
} catch (Throwable $e) {
    rh_check('Ergebnis-Hub-Browser-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    if ($flappyFlags) {
        try {
            dbq('UPDATE games SET is_premium = ?, unlock_price = ?, unlock_min_level = ? WHERE game_key = "flappy"',
                [(int)$flappyFlags['is_premium'], (int)$flappyFlags['unlock_price'], (int)$flappyFlags['unlock_min_level']]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Flattervogel-Flags wiederherstellen fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
    }
    if ($cdp instanceof ChromeCdp) $cdp->close();
    if ($profile !== '') chrome_test_stop($proc, $profile, $log);
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Ergebnis-Hub-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Ergebnis-Hub-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
