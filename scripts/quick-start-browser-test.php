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
 *
 * Der Test legt ein Wegwerf-Konto mit Schnellstart für beide Spiele an. Der
 * finally-Block entfernt das Konto und alle daran hängenden Daten.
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

/** Wegwerf-Konto mit Schnellstart für Tic-Tac-Toe und Schach. */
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
            'INSERT INTO user_game_settings (user_id, game_key, quick_start) VALUES (?, "tic-tac-toe", 1), (?, "chess", 1)',
            [$id, $id]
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

/** @return array<string,mixed> */
function qsb_ttt_state(ChromeCdp $cdp): array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var round = document.getElementById("ttt-hud-round");'
        . ' var flash = document.querySelector(".result-flash");'
        . ' var hub = document.querySelector(".result-hub-backdrop");'
        . ' var cells = Array.prototype.slice.call(document.querySelectorAll("#ttt-board .ttt-cell"));'
        . ' return {'
        . '   round: round ? (parseInt(round.textContent, 10) || 0) : 0,'
        . '   flash: flash ? flash.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   hub: !!hub,'
        . '   empty: cells.filter(function (c) { return !c.disabled && !c.textContent.trim(); }).length'
        . ' };'
        . '})()'
    );
    return is_array($state) ? $state : [];
}

/** @return array<string,mixed> */
function qsb_chess_state(ChromeCdp $cdp): array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var flash = document.querySelector(".result-flash");'
        . ' var hub = document.querySelector(".result-hub-backdrop");'
        . ' var status = document.getElementById("chess-status");'
        . ' var toast = Array.prototype.map.call(document.querySelectorAll(".toast"), function (t) {'
        . '   return t.textContent.replace(/\\s+/g, " ").trim();'
        . ' }).join(" | ");'
        . ' return {'
        . '   flash: flash ? flash.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   hub: !!hub,'
        . '   status: status ? status.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   toast: toast'
        . ' };'
        . '})()'
    );
    return is_array($state) ? $state : [];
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
    $flash = '';
    $hub = false;
    $round = $initialRound;
    $deadline = microtime(true) + 20;

    while (microtime(true) < $deadline) {
        $canClick = qsb_wait_js(
            $cdp,
            '(function () { var cells = Array.prototype.slice.call(document.querySelectorAll("#ttt-board .ttt-cell"));'
            . ' return cells.some(function (c) { return !c.disabled && !c.textContent.trim(); }); })()',
            1.5
        );
        if (!$canClick) {
            $state = qsb_ttt_state($cdp);
            $flash = (string)($state['flash'] ?? '');
            $hub = !empty($state['hub']);
            $round = (int)($state['round'] ?? $initialRound);
            if ($flash !== '' || $hub || $round > $initialRound) break;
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
        $flash = (string)($state['flash'] ?? '');
        $hub = !empty($state['hub']);
        $round = (int)($state['round'] ?? $initialRound);
        if ($flash !== '' || $hub || $round > $initialRound) break;
    }

    qsb_check('Tic-Tac-Toe: kurzer Ergebnis-Hinweis erscheint', $flash !== '', json_encode($flash));
    qsb_check('Tic-Tac-Toe: kein Ergebnis-Hub', !$hub);
    qsb_check('Tic-Tac-Toe: Ergebnis-Hinweis ist ein Rundenergebnis',
        in_array($flash, ['Sieg!', 'Niederlage', 'Remis'], true), $flash);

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
