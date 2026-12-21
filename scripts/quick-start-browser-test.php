<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Schnellstart im Browser (angemeldetes Konto)
 * ============================================================================
 * Prüft mit echtem Chrome (headless, CDP):
 *   - Tic-Tac-Toe: Der Ergebnis-Hub wird übersprungen, die nächste Runde
 *     startet sofort und die alte Runde wird im Hintergrund gewertet.
 *   - Schach: Der Ergebnis-Hub wird übersprungen, die nächste Partie startet
 *     sofort, die alte Partie wird gewertet und der Elo-Hinweis erscheint.
 *   - Wörtle: Beim Verlieren mit Schnellstart nennt der kurze Ergebnis-Hinweis
 *     das Lösungswort; ohne Schnellstart zeigt der Hub Verlust und Lösung.
 *     Der Verlauf „Letzte Runden“ zeigt die Lösung dauerhaft, auch nach dem
 *     Neuladen und bei fehlgeschlagener Wertung, und listet keine laufende
 *     Runde.
 *   - Gegenfall je Spiel: Bei ausgeschaltetem Schnellstart erscheint der
 *     Ergebnis-Hub und die nächste Runde startet nicht automatisch. Ein Klick
 *     auf die Hauptaktion im Hub startet die nächste Runde manuell.
 *
 * Der Test legt ein Wegwerf-Konto mit Schnellstart für alle drei Spiele an und
 * schaltet ihn für den Gegenfall wieder aus. Der finally-Block entfernt das
 * Konto und alle daran hängenden Daten.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/quick-start-browser-test.php http://127.0.0.1:8080
 *
 * Ohne Chrome wird der Test übersprungen (Exit 0). In der CI verlangt
 * SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/quick-start-browser-test.php');

const QSB_PASSWORD = 'QuickStartBrowser123!';

$checks = 0;
$failures = 0;

function qsb_check(string $label, bool $ok, string $detail = ''): void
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

function qsb_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

/** Wegwerf-Konto mit Schnellstart für Tic-Tac-Toe, Schach und Wörtle. */
function qsb_user(): array
{
    $suffix = bin2hex(random_bytes(6));
    $username = 'qsb_' . substr(hash('sha256', $suffix), 0, 16);
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(QSB_PASSWORD, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    try {
        dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, ?, 10)', [$id, xp_for_level(10)]);
        dbq(
            'INSERT INTO user_game_settings (user_id, game_key, quick_start) VALUES (?, "tic-tac-toe", 1), (?, "chess", 1), (?, "wordle", 1)',
            [$id, $id, $id]
        );
    } catch (Throwable $e) {
        dbq('DELETE FROM users WHERE id = ?', [$id]);
        throw $e;
    }
    return ['id' => $id, 'username' => $username, 'password' => QSB_PASSWORD];
}

function qsb_login(ChromeCdp $cdp, array $user): bool
{
    $cdp->navigate($GLOBALS['baseUrl'] . '/login.php', '/login.php');
    $login = $cdp->evaluate(
        '(function () {'
        . ' var identity = document.getElementById("identity");'
        . ' var password = document.getElementById("password");'
        . ' if (!identity || !password || !identity.form) return "Felder fehlen";'
        . ' identity.value = ' . json_encode($user['username']) . ';'
        . ' password.value = ' . json_encode($user['password']) . ';'
        . ' identity.form.submit(); return "ok";'
        . '})()'
    );
    if ($login !== 'ok') return false;

    return chrome_test_wait(
        $cdp,
        '(function () { return String(location.pathname) !== "/login.php"'
        . ' && !!(window.Platform && Platform.user); })()',
        15,
        'Login'
    );
}

function qsb_active_session(int $userId, string $gameKey): int
{
    return (int)db_val(
        'SELECT gs.id
           FROM game_sessions gs
           JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ? AND g.game_key = ? AND gs.status = "active"
          ORDER BY gs.id DESC LIMIT 1',
        [$userId, $gameKey]
    );
}

function qsb_latest_session_id(int $userId, string $gameKey): int
{
    return (int)db_val(
        'SELECT COALESCE(MAX(gs.id), 0)
           FROM game_sessions gs
           JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ? AND g.game_key = ?',
        [$userId, $gameKey]
    );
}

/** Schnellstart für ein Spiel direkt in der Kontoeinstellung umschalten. */
function qsb_set_quick_start(int $userId, string $gameKey, bool $enabled): void
{
    dbq(
        'INSERT INTO user_game_settings (user_id, game_key, quick_start)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE quick_start = VALUES(quick_start)',
        [$userId, $gameKey, $enabled ? 1 : 0]
    );
}

function qsb_session_status(int $sessionId): string
{
    return (string)db_val('SELECT status FROM game_sessions WHERE id = ?', [$sessionId]);
}

/** @return array<string,mixed>|null */
function qsb_score_row(int $userId, string $gameKey): ?array
{
    $row = db_row(
        'SELECT points_earned, xp_earned
           FROM game_scores
          WHERE user_id = ? AND game_id = (SELECT id FROM games WHERE game_key = ?)
          ORDER BY id DESC LIMIT 1',
        [$userId, $gameKey]
    );
    return is_array($row) ? $row : null;
}

function qsb_wait_db(callable $check, float $seconds): bool
{
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        if ($check()) return true;
        usleep(150000);
    }
    return false;
}

/** Wartet auf eine neue aktive Serversitzung nach der bisherigen höchsten ID. */
function qsb_wait_new_active_session(
    int $userId,
    string $gameKey,
    int $previousMax,
    float $seconds,
    ?int &$newSession
): bool {
    $newSession = 0;
    return qsb_wait_db(function () use ($userId, $gameKey, $previousMax, &$newSession) {
        $newSession = qsb_active_session($userId, $gameKey);
        return $newSession > $previousMax;
    }, $seconds);
}

/** Wartet auf einen JavaScript-Ausdruck, ohne bei jedem Fehlversuch zu melden. */
function qsb_wait_js(ChromeCdp $cdp, string $expression, float $seconds): bool
{
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        try {
            if ($cdp->evaluate($expression)) return true;
        } catch (Throwable $e) {
            // Der Ausführungskontext wechselt während der Navigation.
        }
        usleep(150000);
    }
    return false;
}

/**
 * Sucht die sichtbare Hauptaktion im Ergebnis-Hub und liefert ihren Trefferpunkt.
 * Unsichtbare oder verdeckte Knöpfe ergeben null.
 *
 * @return array{x:float,y:float,label:string}|null
 */
function qsb_hub_primary_point(ChromeCdp $cdp): ?array
{
    $point = $cdp->evaluate(
        '(function () {'
        . ' var btn = document.querySelector(".result-hub-backdrop .result-hub-actions .btn-primary");'
        . ' if (!btn || btn.disabled || btn.closest("[inert]")) return null;'
        . ' var style = window.getComputedStyle(btn);'
        . ' if (style.display === "none" || style.visibility === "hidden") return null;'
        . ' var rect = btn.getBoundingClientRect();'
        . ' if (rect.width <= 0 || rect.height <= 0) return null;'
        . ' var x = rect.left + rect.width / 2;'
        . ' var y = rect.top + rect.height / 2;'
        . ' if (x < 0 || y < 0 || x >= window.innerWidth || y >= window.innerHeight) return null;'
        . ' var hit = document.elementFromPoint(x, y);'
        . ' if (!hit || (hit !== btn && !btn.contains(hit))) return null;'
        . ' return { x: x, y: y, label: btn.textContent.trim() };'
        . '})()'
    );
    if (!is_array($point) || !isset($point['x'], $point['y'])) return null;
    return [
        'x' => (float)$point['x'],
        'y' => (float)$point['y'],
        'label' => (string)($point['label'] ?? ''),
    ];
}

/** Klickt die sichtbare Hauptaktion im Ergebnis-Hub mit einer echten Maus. */
function qsb_click_hub_primary(ChromeCdp $cdp, string $expectedLabel = ''): bool
{
    $point = qsb_hub_primary_point($cdp);
    if ($point === null) return false;
    if ($expectedLabel !== '' && $point['label'] !== $expectedLabel) return false;
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mousePressed', 'x' => $point['x'], 'y' => $point['y'],
        'button' => 'left', 'buttons' => 1, 'clickCount' => 1,
    ]);
    $cdp->call('Input.dispatchMouseEvent', [
        'type' => 'mouseReleased', 'x' => $point['x'], 'y' => $point['y'],
        'button' => 'left', 'buttons' => 0, 'clickCount' => 1,
    ]);
    return true;
}

/** @return array<string,mixed> */
function qsb_ttt_state(ChromeCdp $cdp): array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var round = document.getElementById("ttt-hud-round");'
        . ' var flash = document.querySelector(".result-flash");'
        . ' var hub = document.querySelector(".result-hub-backdrop");'
        . ' var hubTitle = document.getElementById("result-hub-title");'
        . ' var hubPrimary = document.querySelector(".result-hub-backdrop .result-hub-actions .btn-primary");'
        . ' var cells = Array.prototype.slice.call(document.querySelectorAll("#ttt-board .ttt-cell"));'
        . ' return {'
        . '   round: round ? (parseInt(round.textContent, 10) || 0) : 0,'
        . '   flash: flash ? flash.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   hub: !!hub,'
        . '   hubTitle: hubTitle ? hubTitle.textContent.trim() : "",'
        . '   hubPrimary: hubPrimary ? hubPrimary.textContent.trim() : "",'
        . '   empty: cells.filter(function (c) { return !c.disabled && !c.textContent.trim(); }).length'
        . ' };'
        . '})()'
    );
    return is_array($state) ? $state : [];
}

/** Spielt eine Tic-Tac-Toe-Runde bis Hinweis, Hub oder neue Runde. */
function qsb_play_ttt_round(ChromeCdp $cdp, int $initialRound, float $seconds = 20): array
{
    $state = qsb_ttt_state($cdp);
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        $canClick = qsb_wait_js(
            $cdp,
            '(function () { var cells = Array.prototype.slice.call(document.querySelectorAll("#ttt-board .ttt-cell"));'
            . ' return cells.some(function (c) { return !c.disabled && !c.textContent.trim(); }); })()',
            1.5
        );
        if (!$canClick) {
            $state = qsb_ttt_state($cdp);
            if ((string)($state['flash'] ?? '') !== '' || !empty($state['hub'])
                || (int)($state['round'] ?? $initialRound) > $initialRound) {
                return $state;
            }
            continue;
        }

        $clicked = $cdp->evaluate(
            '(function () {'
            . ' var cells = Array.prototype.slice.call(document.querySelectorAll("#ttt-board .ttt-cell"));'
            . ' var cell = cells.filter(function (c) { return !c.disabled && !c.textContent.trim(); })[0];'
            . ' if (!cell) return false;'
            . ' cell.click(); return true;'
            . '})()'
        );
        if (!$clicked) continue;

        qsb_wait_js(
            $cdp,
            '(function () { var round = document.getElementById("ttt-hud-round");'
            . ' return !!document.querySelector(".result-flash") || !!document.querySelector(".result-hub-backdrop")'
            . ' || (!!round && (parseInt(round.textContent, 10) || 0) > ' . $initialRound . '); })()',
            1.5
        );
        $state = qsb_ttt_state($cdp);
        if ((string)($state['flash'] ?? '') !== '' || !empty($state['hub'])
            || (int)($state['round'] ?? $initialRound) > $initialRound) {
            return $state;
        }
    }
    return qsb_ttt_state($cdp);
}

/** @return array<string,mixed> */
function qsb_chess_state(ChromeCdp $cdp): array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var flash = document.querySelector(".result-flash");'
        . ' var hub = document.querySelector(".result-hub-backdrop");'
        . ' var hubTitle = document.getElementById("result-hub-title");'
        . ' var hubPrimary = document.querySelector(".result-hub-backdrop .result-hub-actions .btn-primary");'
        . ' var status = document.getElementById("chess-status");'
        . ' var toast = Array.prototype.map.call(document.querySelectorAll(".toast"), function (t) {'
        . '   return t.textContent.replace(/\\s+/g, " ").trim();'
        . ' }).join(" | ");'
        . ' return {'
        . '   flash: flash ? flash.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   hub: !!hub,'
        . '   hubTitle: hubTitle ? hubTitle.textContent.trim() : "",'
        . '   hubPrimary: hubPrimary ? hubPrimary.textContent.trim() : "",'
        . '   status: status ? status.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   toast: toast'
        . ' };'
        . '})()'
    );
    return is_array($state) ? $state : [];
}

/** @return array<string,mixed> */
function qsb_wordle_state(ChromeCdp $cdp): array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var flashEl = document.querySelector(".result-flash");'
        . ' var hub = document.querySelector(".result-hub-backdrop");'
        . ' var title = document.getElementById("result-hub-title");'
        . ' var sub = document.getElementById("result-hub-sub");'
        . ' var msg = document.getElementById("wd-message");'
        . ' var attempts = document.getElementById("wd-attempts");'
        . ' var submitted = 0;'
        . ' document.querySelectorAll("#wd-board .wd-row").forEach(function (row) {'
        . '   if (row.querySelector(".wd-tile.g, .wd-tile.y, .wd-tile.x")) submitted++;'
        . ' });'
        . ' var enter = document.querySelector("#wd-keys .wd-key[data-key=enter]");'
        . ' var flashRect = flashEl ? flashEl.getBoundingClientRect() : null;'
        . ' var flashText = flashEl ? flashEl.querySelector(".result-flash-text") : null;'
        . ' var historyEl = document.getElementById("wd-history");'
        . ' var historyList = document.getElementById("wd-history-list");'
        . ' var historyItems = historyList'
        . '   ? Array.prototype.slice.call(historyList.querySelectorAll(".wd-history-item"))'
        . '   : [];'
        . ' var historyRect = historyEl ? historyEl.getBoundingClientRect() : null;'
        . ' var historyJump = document.querySelector(".wd-history-jump");'
        . ' var historyJumpRect = historyJump ? historyJump.getBoundingClientRect() : null;'
        . ' return {'
        . '   submitted: submitted,'
        . '   flash: flashEl ? flashEl.textContent.replace(/\s+/g, " ").trim() : "",'
        . '   flashInside: !!flashRect && flashRect.left >= -0.5'
        . '     && flashRect.right <= window.innerWidth + 0.5'
        . '     && flashRect.top >= 0 && flashRect.bottom <= window.innerHeight + 0.5,'
        . '   flashUnclipped: !!flashText'
        . '     && getComputedStyle(flashText).overflow !== "hidden"'
        . '     && flashText.scrollWidth <= flashText.clientWidth + 1,'
        . '   hub: !!hub,'
        . '   hubTitle: title ? title.textContent.trim() : "",'
        . '   hubSub: sub ? sub.textContent.trim() : "",'
        . '   message: msg ? msg.textContent.trim() : "",'
        . '   attempts: attempts ? attempts.textContent.trim() : "",'
        . '   keysEnabled: !!enter && enter.disabled === false,'
        . '   history: historyItems.map(function (el) { return el.textContent.replace(/\s+/g, " ").trim(); }),'
        . '   historyCount: historyItems.length,'
        . '   historyVisible: !!historyEl && !historyEl.hidden && historyEl.offsetWidth > 0 && historyEl.offsetHeight > 0,'
        . '   historyInside: !!historyRect && historyRect.left >= -0.5'
        . '     && historyRect.right <= window.innerWidth + 0.5,'
        . '   historyUnclipped: !!historyEl && historyEl.scrollWidth <= historyEl.clientWidth + 1,'
        . '   historyJump: !!historyJump,'
        . '   historyJumpInside: !!historyJumpRect && historyJumpRect.left >= -0.5'
        . '     && historyJumpRect.right <= window.innerWidth + 0.5'
        . '     && historyJumpRect.top >= 0 && historyJumpRect.bottom <= window.innerHeight + 0.5,'
        . '   quickStart: !!(window.Platform && Platform.quickStart("wordle"))'
        . ' };'
        . '})()'
    );
    return is_array($state) ? $state : [];
}

/** Setzt die Lösung der neuesten aktiven Wörtle-Runde auf ein bekanntes Wort. */
function qsb_wordle_set_answer(int $userId, string $answer): bool
{
    $row = db_row(
        'SELECT gs.id, gs.state_json
           FROM game_sessions gs JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ? AND g.game_key = "wordle" AND gs.status = "active"
          ORDER BY gs.id DESC LIMIT 1',
        [$userId]
    );
    if (!is_array($row)) return false;
    $state = json_decode((string)($row['state_json'] ?? ''), true);
    if (!is_array($state) || !isset($state['seed'])) return false;
    $state['answer'] = $answer;
    $state['guesses'] = [];
    dbq('UPDATE game_sessions SET state_json = ? WHERE id = ?', [
        json_encode($state, JSON_UNESCAPED_UNICODE),
        (int)$row['id'],
    ]);
    return true;
}

/** Wartet auf den sichtbaren Verlauf mit genau $count Einträgen; optional
 *  muss der neueste Eintrag $word nennen. */
function qsb_wait_wordle_history(ChromeCdp $cdp, int $count, string $word = ''): bool
{
    $js = '(function () {'
        . ' var items = document.querySelectorAll("#wd-history-list .wd-history-item");'
        . ' var list = document.getElementById("wd-history-list");'
        . ' if (!list || list.hidden || items.length !== ' . $count . ') return false;'
        . ' for (var i = 0; i < items.length; i++) {'
        . '   if (items[i].offsetHeight <= 0) return false;'
        . ' }'
        . ($word !== ''
            ? ' return items[0].textContent.indexOf(' . json_encode($word) . ') !== -1;'
            : ' return true;')
        . ' })()';
    return qsb_wait_js($cdp, $js, 10);
}

/** Tippt eine Wörtle-Vermutung und wartet auf die gewertete Zeile. */
function qsb_wordle_submit_guess(ChromeCdp $cdp, string $guess, int $expectedRows): bool
{
    $letters = preg_split('//u', $guess, -1, PREG_SPLIT_NO_EMPTY);
    $cdp->evaluate(
        '(function (letters) {'
        . ' letters.forEach(function (letter) {'
        . '   document.dispatchEvent(new KeyboardEvent("keydown", { key: letter, bubbles: true, cancelable: true }));'
        . ' });'
        . ' document.dispatchEvent(new KeyboardEvent("keydown", { key: "Enter", bubbles: true, cancelable: true }));'
        . ' return true;'
        . '})(' . json_encode($letters) . ')'
    );
    return qsb_wait_js(
        $cdp,
        '(function () { var n = 0;'
        . ' document.querySelectorAll("#wd-board .wd-row").forEach(function (row) {'
        . '   if (row.querySelector(".wd-tile.g, .wd-tile.y, .wd-tile.x")) n++;'
        . ' });'
        . ' return n >= ' . $expectedRows . '; })()',
        6
    );
}

$userId = 0;
$profile = '';
$log = '';
$proc = null;
$cdp = null;

$chrome = chrome_test_find();
if ($chrome === null) {
    if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
        qsb_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
    } else {
        qsb_skip('Schnellstart-Browser-Test', 'kein Chrome/Chromium gefunden');
    }
    echo "\n" . ($failures === 0 ? "Optionaler Browser-Test übersprungen.\n" : "Browser-Test fehlgeschlagen.\n");
    exit($failures === 0 ? 0 : 1);
}

try {
    $user = qsb_user();
    $userId = (int)$user['id'];

    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_quick_start_browser_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_quick_start_browser.log';
    @unlink($log);
    $proc = chrome_test_start($chrome, $port, $profile, $log);
    $cdp = new ChromeCdp(chrome_test_target($port, $log));
    $cdp->call('Page.bringToFront');

    echo "\nLogin\n";
    $loggedIn = qsb_login($cdp, $user);
    qsb_check('Browser ist mit dem Testkonto angemeldet', $loggedIn);
    if (!$loggedIn) throw new RuntimeException('Login im Browser fehlgeschlagen.');

    // ------------------------------------------------------------ Tic-Tac-Toe
    echo "\nTic-Tac-Toe: Schnellstart\n";
    $cdp->navigate($baseUrl . '/games/tic-tac-toe/', '/games/tic-tac-toe/');
    $tttReady = chrome_test_wait(
        $cdp,
        '(function () { return document.querySelectorAll("#ttt-board .ttt-cell").length === 9'
        . ' && !!document.getElementById("ttt-hud-round"); })()',
        20,
        'Tic-Tac-Toe-Seite'
    );
    qsb_check('Tic-Tac-Toe-Seite ist bereit', $tttReady);
    if (!$tttReady) throw new RuntimeException('Tic-Tac-Toe-Seite wurde nicht bereit.');

    $tttSession = 0;
    $deadline = microtime(true) + 15;
    while (microtime(true) < $deadline) {
        $tttSession = qsb_active_session($userId, 'tic-tac-toe');
        if ($tttSession > 0) break;
        usleep(200000);
    }
    qsb_check('Tic-Tac-Toe: Serverrunde gestartet', $tttSession > 0);
    if ($tttSession <= 0) throw new RuntimeException('Keine aktive Tic-Tac-Toe-Runde.');

    $initial = qsb_ttt_state($cdp);
    $initialRound = (int)($initial['round'] ?? 1);
    $state = qsb_play_ttt_round($cdp, $initialRound);
    $flash = (string)($state['flash'] ?? '');
    $hub = !empty($state['hub']);

    qsb_check('Tic-Tac-Toe: kurzer Ergebnis-Hinweis erscheint', $flash !== '', json_encode($flash));
    qsb_check('Tic-Tac-Toe: kein Ergebnis-Hub', !$hub);
    qsb_check('Tic-Tac-Toe: Ergebnis-Hinweis ist ein Rundenergebnis',
        in_array($flash, ['Sieg!', 'Niederlage', 'Unentschieden'], true), $flash);

    $nextRound = chrome_test_wait(
        $cdp,
        '(function () { var el = document.getElementById("ttt-hud-round");'
        . ' return !!el && (parseInt(el.textContent, 10) || 0) > ' . $initialRound . '; })()',
        6,
        'Tic-Tac-Toe nächste Runde'
    );
    qsb_check('Tic-Tac-Toe: nächste Runde startet automatisch', $nextRound);

    $tttFinished = qsb_wait_db(
        fn() => qsb_session_status($tttSession) === 'finished',
        12
    );
    $tttScore = qsb_score_row($userId, 'tic-tac-toe');
    qsb_check('Tic-Tac-Toe: alte Runde wird im Hintergrund gewertet',
        $tttFinished && $tttScore !== null && (int)$tttScore['points_earned'] > 0,
        json_encode(['finished' => $tttFinished, 'score' => $tttScore], JSON_UNESCAPED_UNICODE));

    $tttNewSession = 0;
    $tttNewReady = qsb_wait_db(function () use ($userId, $tttSession, &$tttNewSession) {
        $tttNewSession = qsb_active_session($userId, 'tic-tac-toe');
        return $tttNewSession > 0 && $tttNewSession !== $tttSession;
    }, 6);
    qsb_check('Tic-Tac-Toe: neue Runde läuft bereits', $tttNewReady,
        json_encode(['alt' => $tttSession, 'neu' => $tttNewSession]));

    // ------------------------------------------- Tic-Tac-Toe: Gegenfall (aus)
    echo "\nTic-Tac-Toe: Gegenfall mit ausgeschaltetem Schnellstart\n";
    qsb_set_quick_start($userId, 'tic-tac-toe', false);
    $tttOffPrevMax = qsb_latest_session_id($userId, 'tic-tac-toe');

    $cdp->navigate($baseUrl . '/games/tic-tac-toe/', '/games/tic-tac-toe/');
    $tttOffReady = chrome_test_wait(
        $cdp,
        '(function () { return document.querySelectorAll("#ttt-board .ttt-cell").length === 9'
        . ' && !!document.getElementById("ttt-hud-round")'
        . ' && !!(window.Platform && Platform.quickStart("tic-tac-toe") === false); })()',
        20,
        'Tic-Tac-Toe-Seite (Schnellstart aus)'
    );
    qsb_check('Tic-Tac-Toe: Seite ist mit ausgeschaltetem Schnellstart bereit', $tttOffReady);
    if (!$tttOffReady) throw new RuntimeException('Tic-Tac-Toe-Seite (Schnellstart aus) wurde nicht bereit.');

    $tttOffSession = 0;
    $tttOffStarted = qsb_wait_db(function () use ($userId, $tttOffPrevMax, &$tttOffSession) {
        $tttOffSession = qsb_active_session($userId, 'tic-tac-toe');
        return $tttOffSession > $tttOffPrevMax;
    }, 15);
    qsb_check('Tic-Tac-Toe: Serverrunde für den Gegenfall gestartet', $tttOffStarted,
        json_encode(['vorher' => $tttOffPrevMax, 'jetzt' => $tttOffSession]));
    if (!$tttOffStarted) throw new RuntimeException('Keine aktive Tic-Tac-Toe-Runde für den Gegenfall.');

    $tttOffInitial = (int)(qsb_ttt_state($cdp)['round'] ?? 1);
    $tttOffState = qsb_play_ttt_round($cdp, $tttOffInitial);
    qsb_check('Tic-Tac-Toe: Ergebnis-Hub erscheint bei ausgeschaltetem Schnellstart',
        !empty($tttOffState['hub'])
        && (string)($tttOffState['hubTitle'] ?? '') !== ''
        && (string)($tttOffState['hubPrimary'] ?? '') === 'Nächste Runde',
        json_encode($tttOffState, JSON_UNESCAPED_UNICODE));

    // Länger als die normale Schnellstart-Pause (600 ms) warten.
    usleep(1800000);
    $tttOffAfter = qsb_ttt_state($cdp);
    $tttOffMaxAfter = qsb_latest_session_id($userId, 'tic-tac-toe');
    $tttOffStillOpen = !empty($tttOffAfter['hub']);
    $tttOffStay = (int)($tttOffAfter['round'] ?? 0) === $tttOffInitial;
    $tttOffNoNewRound = $tttOffStay
        && (string)($tttOffAfter['flash'] ?? '') === ''
        && $tttOffMaxAfter === $tttOffSession;
    qsb_check('Tic-Tac-Toe: nächste Runde startet bei ausgeschaltetem Schnellstart nicht automatisch',
        $tttOffStillOpen && $tttOffNoNewRound,
        json_encode([
            'hub' => $tttOffStillOpen,
            'round' => $tttOffAfter['round'] ?? null,
            'erwartet' => $tttOffInitial,
            'flash' => $tttOffAfter['flash'] ?? '',
            'session_max' => $tttOffMaxAfter,
            'session_erwartet' => $tttOffSession,
        ], JSON_UNESCAPED_UNICODE));

    $tttOffPrimaryClicked = qsb_click_hub_primary($cdp, 'Nächste Runde');
    $tttOffManualStarted = $tttOffPrimaryClicked && chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var hub = document.querySelector(".result-hub-backdrop");'
        . ' var round = document.getElementById("ttt-hud-round");'
        . ' return !hub && !!round && (parseInt(round.textContent, 10) || 0) > ' . $tttOffInitial . ';'
        . '})()',
        6,
        'Tic-Tac-Toe nächste Runde nach Hub-Aktion'
    );
    qsb_check('Tic-Tac-Toe: Hauptaktion im Ergebnis-Hub startet die nächste Runde',
        $tttOffManualStarted,
        json_encode([
            'geklickt' => $tttOffPrimaryClicked,
            'zustand' => qsb_ttt_state($cdp),
            'erwartet' => $tttOffInitial + 1,
        ], JSON_UNESCAPED_UNICODE));

    $tttOffNextSession = 0;
    $tttOffWorkReady = $tttOffManualStarted && qsb_wait_new_active_session(
        $userId, 'tic-tac-toe', $tttOffMaxAfter, 6, $tttOffNextSession
    );
    qsb_check('Tic-Tac-Toe: neue Serverrunde läuft nach der Hauptaktion', $tttOffWorkReady,
        json_encode(['alt' => $tttOffMaxAfter, 'neu' => $tttOffNextSession]));

    // ----------------------------------------------------------------- Schach
    echo "\nSchach: Schnellstart und Elo-Hinweis\n";
    $cdp->navigate($baseUrl . '/games/chess/', '/games/chess/');
    $chessReady = chrome_test_wait(
        $cdp,
        '(function () { return document.querySelectorAll("#chess-board .chess-sq").length === 64'
        . ' && !!document.getElementById("chess-resign"); })()',
        20,
        'Schach-Seite'
    );
    qsb_check('Schach-Seite ist bereit', $chessReady);
    if (!$chessReady) throw new RuntimeException('Schach-Seite wurde nicht bereit.');

    $chessSession = 0;
    $deadline = microtime(true) + 15;
    while (microtime(true) < $deadline) {
        $chessSession = qsb_active_session($userId, 'chess');
        if ($chessSession > 0) break;
        usleep(200000);
    }
    qsb_check('Schach: Serverpartie gestartet', $chessSession > 0);
    if ($chessSession <= 0) throw new RuntimeException('Keine aktive Schach-Partie.');

    // Der Server verlangt mindestens fünf Sekunden Partiezeit.
    sleep(6);

    $resign = $cdp->evaluate(
        '(function () { var b = document.getElementById("chess-resign");'
        . ' if (!b) return "fehlt"; b.click(); return "ok"; })()'
    );
    qsb_check('Schach: Aufgeben-Knopf ist bedienbar', $resign === 'ok', (string)$resign);

    $confirmReady = chrome_test_wait(
        $cdp,
        '!!document.querySelector("#platform-modal.open .modal-actions .btn-primary")',
        5,
        'Schach Aufgeben bestätigen'
    );
    qsb_check('Schach: Aufgeben-Dialog erscheint', $confirmReady);
    if (!$confirmReady) throw new RuntimeException('Aufgeben-Dialog fehlt.');

    $confirmed = $cdp->evaluate(
        '(function () { var b = document.querySelector("#platform-modal.open .modal-actions .btn-primary");'
        . ' if (!b) return false; b.click(); return true; })()'
    );
    qsb_check('Schach: Aufgeben wird bestätigt', $confirmed === true);

    // Den kurzen Flash sofort nach dem Aufgeben erfassen; er verschwindet nach
    // 2,6 s und darf nicht hinter Toast- und Session-Wartezeiten geraten.
    qsb_wait_js($cdp, '!!document.querySelector(".result-flash")', 3);
    $chessState = qsb_chess_state($cdp);
    qsb_check('Schach: kurzer Ergebnis-Hinweis erscheint',
        (string)($chessState['flash'] ?? '') !== '', json_encode($chessState, JSON_UNESCAPED_UNICODE));
    qsb_check('Schach: kein Ergebnis-Hub', empty($chessState['hub']));

    $eloToast = chrome_test_wait(
        $cdp,
        '(function () { return Array.prototype.some.call(document.querySelectorAll(".toast"), function (t) {'
        . ' return t.textContent.indexOf("Elo nur im 1v1") !== -1; }); })()',
        8,
        'Schach Elo-Hinweis'
    );
    qsb_check('Schach: Elo-Hinweis erscheint beim Schnellstart', $eloToast);

    $chessNewSession = 0;
    $chessNewReady = qsb_wait_db(function () use ($userId, $chessSession, &$chessNewSession) {
        $chessNewSession = qsb_active_session($userId, 'chess');
        return $chessNewSession > 0 && $chessNewSession !== $chessSession;
    }, 6);
    qsb_check('Schach: neue Partie läuft bereits', $chessNewReady,
        json_encode(['alt' => $chessSession, 'neu' => $chessNewSession]));

    $newGame = chrome_test_wait(
        $cdp,
        '(function () { var s = document.getElementById("chess-status");'
        . ' return !!s && s.textContent.indexOf("Du bist am Zug") !== -1; })()',
        3,
        'Schach nächste Partie'
    );
    qsb_check('Schach: nächste Partie startet automatisch', $newGame);

    $chessFinished = qsb_wait_db(
        fn() => qsb_session_status($chessSession) === 'finished',
        10
    );
    $chessScore = qsb_score_row($userId, 'chess');
    qsb_check('Schach: alte Partie wird im Hintergrund gewertet',
        $chessFinished && $chessScore !== null && (int)$chessScore['points_earned'] > 0,
        json_encode(['finished' => $chessFinished, 'score' => $chessScore], JSON_UNESCAPED_UNICODE));

    // ------------------------------------------------- Schach: Gegenfall (aus)
    echo "\nSchach: Gegenfall mit ausgeschaltetem Schnellstart\n";
    qsb_set_quick_start($userId, 'chess', false);
    $chessOffPrevMax = qsb_latest_session_id($userId, 'chess');

    $cdp->navigate($baseUrl . '/games/chess/', '/games/chess/');
    $chessOffReady = chrome_test_wait(
        $cdp,
        '(function () { return document.querySelectorAll("#chess-board .chess-sq").length === 64'
        . ' && !!document.getElementById("chess-resign")'
        . ' && !!(window.Platform && Platform.quickStart("chess") === false); })()',
        20,
        'Schach-Seite (Schnellstart aus)'
    );
    qsb_check('Schach: Seite ist mit ausgeschaltetem Schnellstart bereit', $chessOffReady);
    if (!$chessOffReady) throw new RuntimeException('Schach-Seite (Schnellstart aus) wurde nicht bereit.');

    $chessOffSession = 0;
    $chessOffStarted = qsb_wait_db(function () use ($userId, $chessOffPrevMax, &$chessOffSession) {
        $chessOffSession = qsb_active_session($userId, 'chess');
        return $chessOffSession > $chessOffPrevMax;
    }, 15);
    qsb_check('Schach: Serverpartie für den Gegenfall gestartet', $chessOffStarted,
        json_encode(['vorher' => $chessOffPrevMax, 'jetzt' => $chessOffSession]));
    if (!$chessOffStarted) throw new RuntimeException('Keine aktive Schach-Partie für den Gegenfall.');

    // Der Server verlangt mindestens fünf Sekunden Partiezeit.
    sleep(6);

    $chessOffResign = $cdp->evaluate(
        '(function () { var b = document.getElementById("chess-resign");'
        . ' if (!b) return "fehlt"; b.click(); return "ok"; })()'
    );
    qsb_check('Schach: Aufgeben-Knopf im Gegenfall ist bedienbar', $chessOffResign === 'ok', (string)$chessOffResign);

    $chessOffConfirm = chrome_test_wait(
        $cdp,
        '!!document.querySelector("#platform-modal.open .modal-actions .btn-primary")',
        5,
        'Schach Aufgeben im Gegenfall bestätigen'
    );
    qsb_check('Schach: Aufgeben-Dialog im Gegenfall erscheint', $chessOffConfirm);
    if (!$chessOffConfirm) throw new RuntimeException('Aufgeben-Dialog im Gegenfall fehlt.');

    $chessOffConfirmed = $cdp->evaluate(
        '(function () { var b = document.querySelector("#platform-modal.open .modal-actions .btn-primary");'
        . ' if (!b) return false; b.click(); return true; })()'
    );
    qsb_check('Schach: Aufgeben im Gegenfall wird bestätigt', $chessOffConfirmed === true);

    $chessOffHubWait = chrome_test_wait(
        $cdp,
        '(function () { var hub = document.querySelector(".result-hub-backdrop");'
        . ' var title = document.getElementById("result-hub-title");'
        . ' return !!hub && !!title && title.textContent.trim() !== ""; })()',
        8,
        'Schach Ergebnis-Hub (Schnellstart aus)'
    );
    $chessOffState = qsb_chess_state($cdp);
    qsb_check('Schach: Ergebnis-Hub erscheint bei ausgeschaltetem Schnellstart',
        $chessOffHubWait
        && !empty($chessOffState['hub'])
        && (string)($chessOffState['hubTitle'] ?? '') !== ''
        && (string)($chessOffState['hubPrimary'] ?? '') === 'Neue Partie'
        && (string)($chessOffState['flash'] ?? '') === '',
        json_encode($chessOffState, JSON_UNESCAPED_UNICODE));

    // Länger als die normale Schnellstart-Pause (600 ms) warten.
    usleep(1800000);
    $chessOffAfter = qsb_chess_state($cdp);
    $chessOffMaxAfter = qsb_latest_session_id($userId, 'chess');
    $chessOffStatus = (string)($chessOffState['status'] ?? '');
    $chessOffStillOpen = !empty($chessOffAfter['hub'])
        && (string)($chessOffAfter['hubTitle'] ?? '') === (string)($chessOffState['hubTitle'] ?? '');
    $chessOffNoNewGame = (string)($chessOffAfter['status'] ?? '') === $chessOffStatus
        && $chessOffMaxAfter === $chessOffSession;
    qsb_check('Schach: nächste Partie startet bei ausgeschaltetem Schnellstart nicht automatisch',
        $chessOffStillOpen && $chessOffNoNewGame,
        json_encode([
            'hub' => $chessOffStillOpen,
            'status' => $chessOffAfter['status'] ?? '',
            'status_erwartet' => $chessOffStatus,
            'session_max' => $chessOffMaxAfter,
            'session_erwartet' => $chessOffSession,
        ], JSON_UNESCAPED_UNICODE));

    $chessOffPrimaryClicked = qsb_click_hub_primary($cdp, 'Neue Partie');
    $chessOffManualStarted = $chessOffPrimaryClicked && chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var hub = document.querySelector(".result-hub-backdrop");'
        . ' var s = document.getElementById("chess-status");'
        . ' return !hub && !!s && s.textContent.indexOf("Du bist am Zug") !== -1;'
        . '})()',
        6,
        'Schach nächste Partie nach Hub-Aktion'
    );
    qsb_check('Schach: Hauptaktion im Ergebnis-Hub startet die nächste Partie',
        $chessOffManualStarted,
        json_encode([
            'geklickt' => $chessOffPrimaryClicked,
            'zustand' => qsb_chess_state($cdp),
        ], JSON_UNESCAPED_UNICODE));

    $chessOffNextSession = 0;
    $chessOffWorkReady = $chessOffManualStarted && qsb_wait_new_active_session(
        $userId, 'chess', $chessOffMaxAfter, 6, $chessOffNextSession
    );
    qsb_check('Schach: neue Serverpartie läuft nach der Hauptaktion', $chessOffWorkReady,
        json_encode(['alt' => $chessOffMaxAfter, 'neu' => $chessOffNextSession]));

    // ----------------------------------------------------------------- Wörtle
    echo "\nWörtle: Schnellstart mit Lösungshinweis\n";
    // Schmaler Handy-Viewport: Der Lösungshinweis muss auch auf 320 px
    // vollständig sichtbar bleiben und darf nicht abgeschnitten werden.
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320,
        'height' => 568,
        'deviceScaleFactor' => 1,
        'mobile' => true,
    ]);
    $wordlePrevMax = qsb_latest_session_id($userId, 'wordle');
    $cdp->navigate($baseUrl . '/games/wordle/', '/games/wordle/');
    // Solo-Spiele starten bei game_autostart=1 von selbst; auf die aktive
    // Eingabe warten, damit die Serverrunde sicher angelegt ist.
    $wordleReady = chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var b = document.querySelector("#wd-keys .wd-key[data-key=enter]");'
        . ' return !!b && b.disabled === false'
        . ' && document.querySelectorAll("#wd-keys .wd-key").length === 31'
        . ' && !!(window.Platform && Platform.quickStart("wordle") === true); })()',
        20,
        'Wörtle-Seite'
    );
    qsb_check('Wörtle-Seite ist mit Schnellstart bereit', $wordleReady);
    if (!$wordleReady) throw new RuntimeException('Wörtle-Seite wurde nicht bereit.');

    $wordleSession = 0;
    $wordleStarted = qsb_wait_db(function () use ($userId, $wordlePrevMax, &$wordleSession) {
        $wordleSession = qsb_active_session($userId, 'wordle');
        return $wordleSession > $wordlePrevMax;
    }, 10);
    qsb_check('Wörtle: Serverrunde gestartet', $wordleStarted,
        json_encode(['vorher' => $wordlePrevMax, 'jetzt' => $wordleSession]));
    if (!$wordleStarted) throw new RuntimeException('Keine aktive Wörtle-Runde.');

    $wordleInput = chrome_test_wait(
        $cdp,
        '(function () { var b = document.querySelector("#wd-keys .wd-key[data-key=enter]");'
        . ' return !!b && b.disabled === false; })()',
        10,
        'Wörtle Eingabe'
    );
    qsb_check('Wörtle: Eingabe ist aktiv', $wordleInput);

    $wordleAnswer = 'apfel';
    $wordleAnswerSet = qsb_wordle_set_answer($userId, $wordleAnswer);
    qsb_check('Wörtle: Testlösung ist in der Serverrunde gesetzt', $wordleAnswerSet);
    if (!$wordleAnswerSet) throw new RuntimeException('Wörtle-Testlösung konnte nicht gesetzt werden.');

    $wordleGuesses = ['abend', 'adler', 'akten', 'album', 'alter', 'ampel'];
    $wordleRowsOk = true;
    foreach ($wordleGuesses as $index => $guess) {
        $wordleRowsOk = qsb_wordle_submit_guess($cdp, $guess, $index + 1);
        if (!$wordleRowsOk) break;
    }
    qsb_check('Wörtle: sechs Vermutungen werden gewertet', $wordleRowsOk);
    $wordleResultShown = $wordleRowsOk && qsb_wait_js(
        $cdp,
        '!!document.querySelector(".result-flash") || !!document.querySelector(".result-hub-backdrop")',
        6
    );
    $wordleState = qsb_wordle_state($cdp);
    qsb_check('Wörtle: kurzer Ergebnis-Hinweis erscheint statt des Hubs',
        $wordleResultShown
        && ($wordleState['flash'] ?? '') !== ''
        && empty($wordleState['hub']),
        json_encode($wordleState, JSON_UNESCAPED_UNICODE));
    $wordleFlash = (string)($wordleState['flash'] ?? '');
    qsb_check('Wörtle: Verlust-Hinweis nennt das Lösungswort',
        str_contains($wordleFlash, 'Verloren')
        && str_contains($wordleFlash, 'Lösung: APFEL'),
        json_encode($wordleState, JSON_UNESCAPED_UNICODE));
    qsb_check('Wörtle: Solutionshinweis passt auf 320 px ohne Abschneiden',
        !empty($wordleState['flashInside']) && !empty($wordleState['flashUnclipped']),
        json_encode($wordleState, JSON_UNESCAPED_UNICODE));

    $wordleNewSession = 0;
    $wordleNextReady = qsb_wait_db(function () use ($userId, $wordleSession, &$wordleNewSession) {
        $wordleNewSession = qsb_active_session($userId, 'wordle');
        return $wordleNewSession > 0 && $wordleNewSession !== $wordleSession;
    }, 6);
    $wordleUiReady = chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var b = document.querySelector("#wd-keys .wd-key[data-key=enter]");'
        . ' var a = document.getElementById("wd-attempts");'
        . ' return !!b && b.disabled === false && !!a && a.textContent.trim() === "0/6"; })()',
        6,
        'Wörtle nächste Runde'
    );
    $wordleAfter = qsb_wordle_state($cdp);
    qsb_check('Wörtle: nächste Runde startet automatisch',
        $wordleNextReady && $wordleUiReady,
        json_encode([
            'alt' => $wordleSession,
            'neu' => $wordleNewSession,
            'ui' => $wordleAfter,
        ], JSON_UNESCAPED_UNICODE));
    qsb_check('Wörtle: Solutionshinweis bleibt beim Start der nächsten Runde sichtbar',
        str_contains((string)($wordleAfter['flash'] ?? ''), 'Lösung: APFEL')
        && empty($wordleAfter['hub']),
        json_encode($wordleAfter, JSON_UNESCAPED_UNICODE));

    // Nur die beendete Runde steht im Verlauf; die gerade laufende nächste
    // Runde darf dort nicht auftauchen. Der Verlauf muss auf 320 px passen.
    $wordleHistoryShown = qsb_wait_wordle_history($cdp, 1, 'APFEL');
    $wordleHistoryState = qsb_wordle_state($cdp);
    $wordleHistoryItems = is_array($wordleHistoryState['history'] ?? null) ? $wordleHistoryState['history'] : [];
    $wordleHistoryLine = (string)($wordleHistoryItems[0] ?? '');
    qsb_check('Wörtle: Verlust-Runde steht mit Lösung im Verlauf',
        $wordleHistoryShown
        && (int)($wordleHistoryState['historyCount'] ?? 0) === 1
        && str_contains($wordleHistoryLine, 'Verloren')
        && str_contains($wordleHistoryLine, 'APFEL')
        && str_contains($wordleHistoryLine, '6/6')
        && str_contains($wordleHistoryLine, 'Frei')
        && !empty($wordleHistoryState['historyVisible'])
        && !empty($wordleHistoryState['historyInside'])
        && !empty($wordleHistoryState['historyUnclipped']),
        json_encode($wordleHistoryState, JSON_UNESCAPED_UNICODE));

    // Der Verlauf muss auf 320 px auch erreichbar sein, nicht nur existieren.
    $wordleHistoryJumpHash = $cdp->evaluate(
        '(function () { var a = document.querySelector(".wd-history-jump");'
        . ' if (!a) return "fehlt"; a.click(); return location.hash; })()'
    );
    $wordleHistoryJumped = $wordleHistoryJumpHash === '#wd-history' && chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var el = document.getElementById("wd-history");'
        . ' if (!el) return false;'
        . ' var r = el.getBoundingClientRect();'
        . ' return location.hash === "#wd-history" && r.top < window.innerHeight && r.bottom > 0;'
        . '})()',
        4,
        'Wörtle Verlauf Anker'
    );
    qsb_check('Wörtle: Verlauf ist über „Letzte Runden“ auf 320 px erreichbar',
        $wordleHistoryJumped
        && !empty($wordleHistoryState['historyJump'])
        && !empty($wordleHistoryState['historyJumpInside']),
        json_encode(['hash' => $wordleHistoryJumpHash, 'zustand' => $wordleHistoryState], JSON_UNESCAPED_UNICODE));

    // ------------------------------------------- Wörtle: Gegenfall (aus)
    echo "\nWörtle: Gegenfall mit ausgeschaltetem Schnellstart\n";
    qsb_set_quick_start($userId, 'wordle', false);
    $wordleOffPrevMax = qsb_latest_session_id($userId, 'wordle');
    $cdp->navigate($baseUrl . '/games/wordle/', '/games/wordle/');
    $wordleOffReady = chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var b = document.querySelector("#wd-keys .wd-key[data-key=enter]");'
        . ' return !!b && b.disabled === false'
        . ' && document.querySelectorAll("#wd-keys .wd-key").length === 31'
        . ' && !!(window.Platform && Platform.quickStart("wordle") === false); })()',
        20,
        'Wörtle-Seite (Schnellstart aus)'
    );
    qsb_check('Wörtle: Seite ist mit ausgeschaltetem Schnellstart bereit', $wordleOffReady);
    if (!$wordleOffReady) throw new RuntimeException('Wörtle-Seite (Schnellstart aus) wurde nicht bereit.');

    $wordleOffSession = 0;
    $wordleOffStarted = qsb_wait_db(function () use ($userId, $wordleOffPrevMax, &$wordleOffSession) {
        $wordleOffSession = qsb_active_session($userId, 'wordle');
        return $wordleOffSession > $wordleOffPrevMax;
    }, 10);
    qsb_check('Wörtle: Serverrunde für den Gegenfall gestartet', $wordleOffStarted,
        json_encode(['vorher' => $wordleOffPrevMax, 'jetzt' => $wordleOffSession]));
    if (!$wordleOffStarted) throw new RuntimeException('Keine aktive Wörtle-Runde für den Gegenfall.');

    $wordleOffInput = chrome_test_wait(
        $cdp,
        '(function () { var b = document.querySelector("#wd-keys .wd-key[data-key=enter]");'
        . ' return !!b && b.disabled === false; })()',
        10,
        'Wörtle Eingabe (Schnellstart aus)'
    );
    qsb_check('Wörtle: Eingabe im Gegenfall ist aktiv', $wordleOffInput);

    $wordleOffHistoryLoaded = qsb_wait_wordle_history($cdp, 1, 'APFEL');
    $wordleOffHistoryState = qsb_wordle_state($cdp);
    qsb_check('Wörtle: Verlauf bleibt nach Neuladen erhalten',
        $wordleOffHistoryLoaded
        && (int)($wordleOffHistoryState['historyCount'] ?? 0) === 1
        && !empty($wordleOffHistoryState['historyVisible']),
        json_encode($wordleOffHistoryState, JSON_UNESCAPED_UNICODE));

    // Anderes Lösungswort als im ersten Verlust, damit der Test Reihenfolge
    // und Duplikate im Verlauf wirklich erkennt.
    $wordleOffAnswer = 'birne';
    $wordleOffAnswerSet = qsb_wordle_set_answer($userId, $wordleOffAnswer);
    qsb_check('Wörtle: Testlösung im Gegenfall ist gesetzt', $wordleOffAnswerSet);
    if (!$wordleOffAnswerSet) throw new RuntimeException('Wörtle-Testlösung im Gegenfall konnte nicht gesetzt werden.');

    $wordleOffRowsOk = true;
    foreach ($wordleGuesses as $index => $guess) {
        $wordleOffRowsOk = qsb_wordle_submit_guess($cdp, $guess, $index + 1);
        if (!$wordleOffRowsOk) break;
    }
    qsb_check('Wörtle: sechs Vermutungen im Gegenfall werden gewertet', $wordleOffRowsOk);
    $wordleOffResult = $wordleOffRowsOk && qsb_wait_js(
        $cdp,
        '!!document.querySelector(".result-hub-backdrop")',
        6
    );
    $wordleOffState = qsb_wordle_state($cdp);
    qsb_check('Wörtle: Ergebnis-Hub zeigt Verlust und Lösung bei ausgeschaltetem Schnellstart',
        $wordleOffResult
        && !empty($wordleOffState['hub'])
        && (string)($wordleOffState['hubTitle'] ?? '') === 'Leider nicht gelöst'
        && str_contains((string)($wordleOffState['hubSub'] ?? ''), 'Lösung: birne')
        && (string)($wordleOffState['flash'] ?? '') === '',
        json_encode($wordleOffState, JSON_UNESCAPED_UNICODE));

    // Länger als die normale Schnellstart-Pause (350 ms) warten.
    usleep(1000000);
    $wordleOffAfter = qsb_wordle_state($cdp);
    $wordleOffMaxAfter = qsb_latest_session_id($userId, 'wordle');
    qsb_check('Wörtle: nächste Runde startet bei ausgeschaltetem Schnellstart nicht automatisch',
        !empty($wordleOffAfter['hub'])
        && $wordleOffMaxAfter === $wordleOffSession
        && ($wordleOffAfter['submitted'] ?? 0) === 6,
        json_encode([
            'hub' => !empty($wordleOffAfter['hub']),
            'session_max' => $wordleOffMaxAfter,
            'session_erwartet' => $wordleOffSession,
            'zustand' => $wordleOffAfter,
        ], JSON_UNESCAPED_UNICODE));

    $wordleOffHistoryUpdated = qsb_wait_wordle_history($cdp, 2, 'BIRNE');
    $wordleOffHistoryAfter = qsb_wordle_state($cdp);
    $wordleOffHistoryItems = is_array($wordleOffHistoryAfter['history'] ?? null) ? $wordleOffHistoryAfter['history'] : [];
    qsb_check('Wörtle: Verlauf ergänzt jede beendete Runde in richtiger Reihenfolge',
        $wordleOffHistoryUpdated
        && count($wordleOffHistoryItems) === 2
        && str_contains((string)($wordleOffHistoryItems[0] ?? ''), 'Verloren')
        && str_contains((string)($wordleOffHistoryItems[0] ?? ''), 'BIRNE')
        && str_contains((string)($wordleOffHistoryItems[1] ?? ''), 'Verloren')
        && str_contains((string)($wordleOffHistoryItems[1] ?? ''), 'APFEL')
        && !empty($wordleOffHistoryAfter['historyVisible'])
        && !empty($wordleOffHistoryAfter['historyUnclipped']),
        json_encode($wordleOffHistoryAfter, JSON_UNESCAPED_UNICODE));

    // Ein angezeigter Verlust bleibt im Verlauf, auch wenn die Wertung
    // fehlschlägt und die Serverrunde deshalb nie "finished" wird.
    echo "\nWörtle: Verlauf trotz fehlgeschlagener Wertung\n";
    $wordleUnscoredPrimary = qsb_click_hub_primary($cdp, 'Neue Runde');
    $wordleUnscoredReady = $wordleUnscoredPrimary && chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var hub = document.querySelector(".result-hub-backdrop");'
        . ' var b = document.querySelector("#wd-keys .wd-key[data-key=enter]");'
        . ' var a = document.getElementById("wd-attempts");'
        . ' return !hub && !!b && b.disabled === false && !!a && a.textContent.trim() === "0/6";'
        . '})()',
        8,
        'Wörtle neue Runde ohne Wertung'
    );
    qsb_check('Wörtle: neue Runde vor fehlgeschlagener Wertung startet',
        $wordleUnscoredReady,
        json_encode(['geklickt' => $wordleUnscoredPrimary, 'zustand' => qsb_wordle_state($cdp)], JSON_UNESCAPED_UNICODE));
    if ($wordleUnscoredReady) {
        $cdp->evaluate(
            'window.__qsbSubmitResult = window.Platform.submitResult;'
            . ' window.Platform.submitResult = async function () {'
            . '   window.Platform.lastSubmitError = "Netzwerkfehler – bist du online?"; return null; };'
        );
        $wordleUnscoredSet = qsb_wordle_set_answer($userId, 'zebra');
        $wordleUnscoredRows = $wordleUnscoredSet;
        if ($wordleUnscoredSet) {
            foreach ($wordleGuesses as $index => $guess) {
                $wordleUnscoredRows = qsb_wordle_submit_guess($cdp, $guess, $index + 1);
                if (!$wordleUnscoredRows) break;
            }
        }
        $wordleUnscoredHub = $wordleUnscoredRows && chrome_test_wait(
            $cdp,
            '!!document.querySelector(".result-hub-backdrop")',
            6,
            'Wörtle Ergebnis ohne Wertung'
        );
        $wordleUnscoredHistory = $wordleUnscoredHub && qsb_wait_wordle_history($cdp, 3, 'ZEBRA');
        $wordleUnscoredState = qsb_wordle_state($cdp);
        $wordleUnscoredItems = is_array($wordleUnscoredState['history'] ?? null) ? $wordleUnscoredState['history'] : [];
        qsb_check('Wörtle: Verlust ohne Wertung zeigt Lösung und steht im Verlauf',
            $wordleUnscoredHub
            && str_contains((string)($wordleUnscoredState['hubSub'] ?? ''), 'Lösung: zebra')
            && $wordleUnscoredHistory
            && count($wordleUnscoredItems) === 3
            && str_contains((string)($wordleUnscoredItems[0] ?? ''), 'Verloren')
            && str_contains((string)($wordleUnscoredItems[0] ?? ''), 'ZEBRA')
            && str_contains((string)($wordleUnscoredItems[1] ?? ''), 'BIRNE')
            && str_contains((string)($wordleUnscoredItems[2] ?? ''), 'APFEL'),
            json_encode($wordleUnscoredState, JSON_UNESCAPED_UNICODE));

        $wordleUnscoredHubState = $cdp->evaluate(
            '(function () {'
            . ' var hub = document.querySelector(".result-hub-backdrop");'
            . ' if (!hub) return {};'
            . ' var note = hub.querySelector(".result-hub-note");'
            . ' var buttons = Array.prototype.slice.call(hub.querySelectorAll(".result-hub-actions .btn"));'
            . ' return {'
            . '   note: note && !note.hidden ? note.textContent.trim() : "",'
            . '   buttons: buttons.map(function (b) { return b.textContent.trim(); }),'
            . '   primary: buttons.filter(function (b) { return b.classList.contains("btn-primary"); })'
            . '     .map(function (b) { return b.textContent.trim(); })'
            . ' };'
            . '})()'
        );
        qsb_check('Wörtle: fehlgeschlagene Wertung nennt den Grund und bietet erneutes Senden',
            str_contains((string)($wordleUnscoredHubState['note'] ?? ''), 'Die Wertung konnte nicht gespeichert werden.')
            && str_contains((string)($wordleUnscoredHubState['note'] ?? ''), 'Netzwerkfehler')
            && ($wordleUnscoredHubState['primary'] ?? []) === ['Wertung erneut senden']
            && in_array('Neue Runde', is_array($wordleUnscoredHubState['buttons'] ?? null) ? $wordleUnscoredHubState['buttons'] : [], true),
            json_encode($wordleUnscoredHubState, JSON_UNESCAPED_UNICODE));

        // Wertung wiederherstellen und über den Knopf im Hub erfolgreich nachholen.
        $wordleUnscoredSession = qsb_active_session($userId, 'wordle');
        $wordleRetryClicked = $cdp->evaluate(
            '(function () { Platform.submitResult = window.__qsbSubmitResult;'
            . ' var b = document.querySelector(".result-hub-backdrop .result-hub-actions .btn-primary");'
            . ' if (!b) return false; b.click(); return true; })()'
        );
        $wordleRetryDone = $wordleRetryClicked && $wordleUnscoredSession > 0 && qsb_wait_db(
            fn() => qsb_session_status($wordleUnscoredSession) === 'finished',
            10
        );
        $wordleRetryHub = $wordleRetryDone && chrome_test_wait(
            $cdp,
            '(function () {'
            . ' var hub = document.querySelector(".result-hub-backdrop");'
            . ' var reward = hub ? hub.querySelector(".result-hub-reward") : null;'
            . ' return !!hub && !!reward && !reward.hidden && reward.textContent.indexOf("+10 Punkte") !== -1;'
            . '})()',
            6,
            'Wörtle Wertung nachgeholt'
        );
        $wordleRetryState = qsb_wordle_state($cdp);
        qsb_check('Wörtle: erneutes Senden rechnet die Runde ab und zeigt die Belohnung',
            $wordleRetryDone && $wordleRetryHub
            && (string)($wordleRetryState['hubTitle'] ?? '') === 'Leider nicht gelöst'
            && str_contains((string)($wordleRetryState['hubSub'] ?? ''), 'Lösung: zebra'),
            json_encode([
                'session' => $wordleUnscoredSession,
                'geklickt' => $wordleRetryClicked,
                'zustand' => $wordleRetryState,
            ], JSON_UNESCAPED_UNICODE));
    }

    // Bei einem Ladefehler muss der Verlauf einen Fehler nennen statt eine
    // leere Liste vorzutäuschen.
    echo "\nWörtle: Verlauf bei Ladefehler\n";
    $cdp->call('Network.enable');
    $cdp->call('Network.setBlockedURLs', ['urls' => ['*wordle-history.php*']]);
    $cdp->navigate($baseUrl . '/games/wordle/', '/games/wordle/');
    $wordleHistoryError = chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var empty = document.getElementById("wd-history-empty");'
        . ' var list = document.getElementById("wd-history-list");'
        . ' return !!empty && !empty.hidden'
        . '   && empty.textContent.indexOf("Verlauf konnte nicht geladen werden") !== -1'
        . '   && !!list && list.hidden;'
        . '})()',
        10,
        'Wörtle Verlauf Fehlerhinweis'
    );
    $wordleHistoryErrorState = qsb_wordle_state($cdp);
    qsb_check('Wörtle: Verlauf meldet Ladefehler statt leerer Liste',
        $wordleHistoryError && (int)($wordleHistoryErrorState['historyCount'] ?? -1) === 0,
        json_encode($wordleHistoryErrorState, JSON_UNESCAPED_UNICODE));
    $cdp->call('Network.setBlockedURLs', ['urls' => []]);
} catch (Throwable $e) {
    qsb_check('Schnellstart-Browser-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    if ($cdp instanceof ChromeCdp) $cdp->close();
    if ($profile !== '') chrome_test_stop($proc, $profile, $log);

    if ($userId > 0) {
        try {
            dbq('DELETE FROM users WHERE id = ?', [$userId]);
        } catch (Throwable $e) {
            qsb_check('Aufräumen des Testkontos', false, $e->getMessage());
        }
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Schnellstart-Browser-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Schnellstart-Browser-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
