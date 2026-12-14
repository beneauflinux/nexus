<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Wörtle im Browser
 * ============================================================================
 * Prüft mit einem echten Chrome (headless, CDP):
 *   - die Bildschirmtastatur im DOM: drei Reihen in deutschem QWERTZ,
 *     Umlaute an ihrer physischen Position und sichtbare Tasten,
 *   - Klicks auf ä, ö und ü: die Buchstaben landen in der aktiven Spielfeld-Zeile,
 *   - die Admin-Suche nach dem Hinzufügen und Entfernen eines Wortes:
 *     URL, Suchfeld und gefilterte Liste bleiben erhalten.
 *
 * Der Test legt dafür einen Wegwerf-Admin und das Testwort „müsli“ an. Der
 * finally-Block entfernt beides wieder. Die Tastatur wird nach dem Admin-Login
 * geprüft; Wörtle ist ein freies Spiel.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/wordle-browser-test.php http://127.0.0.1:8080
 *
 * Ohne Chrome wird der Test übersprungen (Exit 0). In der CI verlangt
 * SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/wordle-browser-test.php');

const WBT_PASSWORD = 'WordleBrowser123!';
const WBT_WORD = 'müsli';
const WBT_SEARCH = 'müsl';

$checks = 0;
$failures = 0;

function wbt_check(string $label, bool $ok, string $detail = ''): void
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

function wbt_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

/** Legt einen Wegwerf-Admin für den Browser-Login an. */
function wbt_admin(): array
{
    $suffix = bin2hex(random_bytes(6));
    $username = 'wbt_' . substr(hash('sha256', $suffix), 0, 16);
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "admin", NOW())',
        [$username, $username . '@example.invalid', password_hash(WBT_PASSWORD, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    try {
        dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, ?, 10)', [$id, xp_for_level(10)]);
    } catch (Throwable $e) {
        // Kein halbes Testkonto hinterlassen, wenn die Stats-Zeile scheitert.
        dbq('DELETE FROM users WHERE id = ?', [$id]);
        throw $e;
    }
    return ['id' => $id, 'username' => $username, 'password' => WBT_PASSWORD];
}

/** @return array<string,mixed> */
function wbt_keyboard_state(ChromeCdp $cdp): array
{
    $script = '(function () {'
        . ' var wrap = document.getElementById("wd-keys");'
        . ' if (!wrap) return { missing: true };'
        . ' var rows = Array.prototype.map.call(wrap.querySelectorAll(".wd-keyrow"), function (row) {'
        . '   return Array.prototype.map.call(row.querySelectorAll("[data-key]"), function (key) {'
        . '     return key.getAttribute("data-key");'
        . '   });'
        . ' });'
        . ' var keys = wrap.querySelectorAll(".wd-key");'
        . ' var wrapStyle = getComputedStyle(wrap);'
        . ' return {'
        . '   rows: rows,'
        . '   rowsCount: rows.length,'
        . '   visible: wrapStyle.display !== "none" && wrapStyle.visibility !== "hidden"'
        . '     && wrap.getBoundingClientRect().width > 0 && wrap.getBoundingClientRect().height > 0,'
        . '   keysVisible: keys.length > 0 && Array.prototype.every.call(keys, function (key) {'
        . '     var rect = key.getBoundingClientRect();'
        . '     return rect.width > 0 && rect.height > 0;'
        . '   }),'
        . '   labels: Array.prototype.map.call(keys, function (key) {'
        . '     return key.textContent.replace(/\s+/g, " ").trim();'
        . '   })'
        . ' };'
        . '})()';
    $state = $cdp->evaluate($script);
    return is_array($state) ? $state : [];
}

/**
 * Liest Suchzustand, Trefferliste und das Entfernen-Formular.
 *
 * @return array<string,mixed>
 */
function wbt_admin_state(ChromeCdp $cdp): array
{
    $script = '(function () {'
        . ' var params = new URLSearchParams(location.search);'
        . ' var search = document.getElementById("wordle-search");'
        . ' var empty = document.querySelector(".word-admin-empty");'
        . ' var items = Array.prototype.map.call(document.querySelectorAll(".word-admin-item strong"), function (el) {'
        . '   return el.textContent.replace(/\s+/g, " ").trim();'
        . ' });'
        . ' var removeForm = document.querySelector(".word-admin-remove-form");'
        . ' var removeQuery = removeForm ? removeForm.querySelector("input[name=q]") : null;'
        . ' return {'
        . '   q: params.get("q"),'
        . '   game: params.get("game"),'
        . '   searchValue: search ? search.value : null,'
        . '   items: items,'
        . '   empty: empty ? empty.textContent.replace(/\s+/g, " ").trim() : null,'
        . '   removeQuery: removeQuery ? removeQuery.value : null'
        . ' };'
        . '})()';
    $state = $cdp->evaluate($script);
    return is_array($state) ? $state : [];
}

$adminId = 0;
$profile = '';
$log = '';
$proc = null;
$cdp = null;

$chrome = chrome_test_find();
if ($chrome === null) {
    if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
        wbt_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
    } else {
        wbt_skip('Wörtle-Browser-Test', 'kein Chrome/Chromium gefunden');
    }
    echo "\n" . ($failures === 0 ? "Optionaler Browser-Test übersprungen.\n" : "Browser-Test fehlgeschlagen.\n");
    exit($failures === 0 ? 0 : 1);
}

try {
    // Reste eines abgebrochenen Laufs entfernen; der finally-Block räumt
    // danach noch einmal auf.
    dbq('DELETE FROM wordle_words WHERE word = ?', [WBT_WORD]);
    wordle_words(true);

    $admin = wbt_admin();
    $adminId = (int)$admin['id'];

    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_wordle_browser_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_wordle_browser.log';
    @unlink($log);
    $proc = chrome_test_start($chrome, $port, $profile, $log);
    $cdp = new ChromeCdp(chrome_test_target($port, $log));
    $cdp->call('Page.bringToFront');

    echo "\nAdmin-Login\n";
    $cdp->navigate($baseUrl . '/login.php', '/login.php');
    $login = $cdp->evaluate(
        '(function () {'
        . ' var identity = document.getElementById("identity");'
        . ' var password = document.getElementById("password");'
        . ' if (!identity || !password || !identity.form) return "Felder fehlen";'
        . ' identity.value = ' . json_encode($admin['username']) . ';'
        . ' password.value = ' . json_encode($admin['password']) . ';'
        . ' identity.form.submit(); return "ok";'
        . '})()'
    );
    wbt_check('Login-Formular ist bedienbar', $login === 'ok', (string)$login);
    $loggedIn = chrome_test_wait(
        $cdp,
        '(function () { return String(location.pathname) !== "/login.php"'
        . ' && !!(window.Platform && Platform.user); })()',
        15,
        'Login'
    );
    $loginState = $cdp->evaluate(
        '(function () {'
        . ' var alert = document.querySelector(".alert-error");'
        . ' return { path: location.pathname, title: document.title,'
        . '   user: !!(window.Platform && Platform.user),'
        . '   error: alert ? alert.textContent.replace(/\s+/g, " ").trim() : null };'
        . '})()'
    );
    wbt_check('Browser ist als Testadmin angemeldet', $loggedIn, json_encode($loginState, JSON_UNESCAPED_UNICODE));
    if (!$loggedIn) throw new RuntimeException('Admin-Login im Browser fehlgeschlagen.');

    echo "\nTastatur (DOM)\n";
    $cdp->navigate($baseUrl . '/games/wordle/', '/games/wordle/');
    $keyboardReady = chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var wrap = document.getElementById("wd-keys");'
        . ' return !!wrap && wrap.querySelectorAll(".wd-keyrow").length === 3'
        . '   && wrap.querySelectorAll(".wd-key").length === 31;'
        . '})()',
        20,
        'Wörtle-Tastatur'
    );
    wbt_check('Wörtle baut die Bildschirmtastatur im DOM auf', $keyboardReady);

    $keyboard = wbt_keyboard_state($cdp);
    $expectedRows = [
        ['q', 'w', 'e', 'r', 't', 'z', 'u', 'i', 'o', 'p', 'ü'],
        ['a', 's', 'd', 'f', 'g', 'h', 'j', 'k', 'l', 'ö', 'ä'],
        ['enter', 'y', 'x', 'c', 'v', 'b', 'n', 'm', 'back'],
    ];
    $rows = is_array($keyboard['rows'] ?? null) ? $keyboard['rows'] : [];
    wbt_check(
        'Erste Tastaturreihe ist qwertzuiopü',
        ($rows[0] ?? []) === $expectedRows[0],
        json_encode($rows[0] ?? null, JSON_UNESCAPED_UNICODE)
    );
    wbt_check(
        'Zweite Tastaturreihe ist asdfghjklöä',
        ($rows[1] ?? []) === $expectedRows[1],
        json_encode($rows[1] ?? null, JSON_UNESCAPED_UNICODE)
    );
    wbt_check(
        'Dritte Tastaturreihe ist Enter yxcvbnm ⌫',
        ($rows[2] ?? []) === $expectedRows[2],
        json_encode($rows[2] ?? null, JSON_UNESCAPED_UNICODE)
    );
    $expectedLabels = [
        'q', 'w', 'e', 'r', 't', 'z', 'u', 'i', 'o', 'p', 'ü',
        'a', 's', 'd', 'f', 'g', 'h', 'j', 'k', 'l', 'ö', 'ä',
        'Enter', 'y', 'x', 'c', 'v', 'b', 'n', 'm', '⌫',
    ];
    wbt_check(
        'Tasten zeigen ihre sichtbaren Beschriftungen',
        ($keyboard['labels'] ?? []) === $expectedLabels,
        json_encode($keyboard['labels'] ?? null, JSON_UNESCAPED_UNICODE)
    );
    wbt_check(
        'Tastatur bleibt bei drei Reihen ohne separate Umlautreihe',
        ($keyboard['rowsCount'] ?? 0) === 3
        && !in_array(['ä', 'ö', 'ü'], $rows, true),
        json_encode($rows, JSON_UNESCAPED_UNICODE)
    );
    wbt_check(
        'Tastatur und alle Tasten sind sichtbar',
        ($keyboard['visible'] ?? false) === true && ($keyboard['keysVisible'] ?? false) === true,
        json_encode($keyboard, JSON_UNESCAPED_UNICODE)
    );

    echo "\nUmlaut-Tasten\n";
    $start = $cdp->evaluate(
        '(function () {'
        . ' var button = document.getElementById("wd-start");'
        . ' if (!button) return "Startknopf fehlt";'
        . ' button.click(); return "ok";'
        . '})()'
    );
    $roundReady = $start === 'ok' && chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var key = document.querySelector(\'#wd-keys .wd-key[data-key="ä"]\');'
        . ' return !!key && key.disabled === false;'
        . '})()',
        20,
        'Rundenstart'
    );
    wbt_check('Freie Runde startet für die Tastenprüfung', $roundReady, (string)$start);
    if (!$roundReady) throw new RuntimeException('Wörtle-Runde startete nicht.');

    $umlauts = $cdp->evaluate(
        '(function () {'
        . ' function board() {'
        . '   var row = document.querySelector(".wd-row");'
        . '   var tiles = row ? row.querySelectorAll(".wd-tile") : [];'
        . '   return Array.prototype.map.call(tiles, function (tile) {'
        . '     return tile.textContent.trim();'
        . '   }).join("");'
        . ' }'
        . ' var clicks = [];'
        . ' ["ä", "ö", "ü"].forEach(function (letter) {'
        . '   var button = document.querySelector(\'#wd-keys .wd-key[data-key="\' + letter + \'\"]\');'
        . '   var state = { letter: letter, found: !!button, disabled: button ? button.disabled : null, board: board() };'
        . '   if (button && !button.disabled) {'
        . '     button.click();'
        . '     state.board = board();'
        . '   }'
        . '   clicks.push(state);'
        . ' });'
        . ' return { clicks: clicks, board: board() };'
        . '})()'
    );
    $clicks = is_array($umlauts['clicks'] ?? null) ? $umlauts['clicks'] : [];
    $expectedStages = ['ä' => 'Ä', 'ö' => 'ÄÖ', 'ü' => 'ÄÖÜ'];
    foreach ($expectedStages as $letter => $expectedBoard) {
        $click = [];
        foreach ($clicks as $entry) {
            if (($entry['letter'] ?? null) === $letter) { $click = $entry; break; }
        }
        wbt_check(
            'Klick auf „' . $letter . '“ landet im Spielfeld',
            ($click['found'] ?? false) === true
            && ($click['disabled'] ?? true) === false
            && ($click['board'] ?? null) === $expectedBoard,
            json_encode($click, JSON_UNESCAPED_UNICODE)
        );
    }
    wbt_check(
        'Aktive Spielfeld-Zeile zeigt ÄÖÜ',
        ($umlauts['board'] ?? null) === 'ÄÖÜ',
        json_encode($umlauts, JSON_UNESCAPED_UNICODE)
    );

    echo "\nAdmin-Suche\n";
    $cdp->navigate($baseUrl . '/admin/games.php?game=wordle', '/admin/games.php');
    $adminReady = chrome_test_wait(
        $cdp,
        '!!document.getElementById("wordle-search")'
        . ' && document.querySelectorAll(".word-admin-item").length > 0',
        20,
        'Admin-Wortliste'
    );
    wbt_check('Admin-Seite zeigt Suchfeld und Wortliste', $adminReady);

    $searchSubmit = $cdp->evaluate(
        '(function () {'
        . ' var search = document.getElementById("wordle-search");'
        . ' if (!search || !search.form) return "Suchfeld fehlt";'
        . ' search.value = ' . json_encode(WBT_SEARCH) . ';'
        . ' search.form.submit(); return "ok";'
        . '})()'
    );
    wbt_check('Suchformular ist im Browser bedienbar', $searchSubmit === 'ok', (string)$searchSubmit);
    $filtered = chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var params = new URLSearchParams(location.search);'
        . ' var search = document.getElementById("wordle-search");'
        . ' return params.get("q") === ' . json_encode(WBT_SEARCH)
        . '   && !!search && search.value === ' . json_encode(WBT_SEARCH)
        . '   && !!document.querySelector(".word-admin-empty");'
        . '})()',
        15,
        'Suche'
    );
    wbt_check('Suche filtert die Wortliste auf den Suchbegriff', $filtered);

    $searched = wbt_admin_state($cdp);
    wbt_check(
        'Suchzustand steht in URL und Suchfeld',
        ($searched['q'] ?? null) === WBT_SEARCH
        && ($searched['game'] ?? null) === 'wordle'
        && ($searched['searchValue'] ?? null) === WBT_SEARCH,
        json_encode($searched, JSON_UNESCAPED_UNICODE)
    );
    wbt_check(
        'Suche ohne Treffer zeigt den Leer-Hinweis',
        ($searched['items'] ?? null) === []
        && ($searched['empty'] ?? null) === 'Kein Wort passt zur Suche.',
        json_encode($searched, JSON_UNESCAPED_UNICODE)
    );

    $addSubmit = $cdp->evaluate(
        '(function () {'
        . ' var action = document.querySelector(\'input[name="action"][value="wordle_add_word"]\');'
        . ' var word = action && action.form ? action.form.querySelector(\'input[name="word"]\') : null;'
        . ' if (!action || !word) return "Formular fehlt";'
        . ' word.value = "MÜSLI";'
        . ' action.form.submit(); return "ok";'
        . '})()'
    );
    wbt_check('Hinzufügen-Formular ist im Browser bedienbar', $addSubmit === 'ok', (string)$addSubmit);

    $addReady = chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var params = new URLSearchParams(location.search);'
        . ' var search = document.getElementById("wordle-search");'
        . ' var flash = document.querySelector(".alert-success");'
        . ' var words = document.querySelectorAll(".word-admin-item strong");'
        . ' return params.get("q") === ' . json_encode(WBT_SEARCH)
        . '   && !!search && search.value === ' . json_encode(WBT_SEARCH)
        . '   && !!flash && flash.textContent.indexOf("hinzugefügt") !== -1'
        . '   && words.length === 1 && words[0].textContent.trim() === ' . json_encode(WBT_WORD) . ';'
        . '})()',
        15,
        'Hinzufügen mit Suche'
    );
    wbt_check('Hinzufügen behält die Suche und zeigt das neue Wort', $addReady);

    $afterAdd = wbt_admin_state($cdp);
    wbt_check(
        'URL und Suchfeld bleiben nach dem Hinzufügen gefüllt',
        ($afterAdd['q'] ?? null) === WBT_SEARCH
        && ($afterAdd['game'] ?? null) === 'wordle'
        && ($afterAdd['searchValue'] ?? null) === WBT_SEARCH,
        json_encode($afterAdd, JSON_UNESCAPED_UNICODE)
    );
    wbt_check(
        'Gefilterte Liste zeigt nach dem Hinzufügen nur müsli',
        ($afterAdd['items'] ?? null) === [WBT_WORD],
        json_encode($afterAdd['items'] ?? null, JSON_UNESCAPED_UNICODE)
    );
    wbt_check(
        'Entfernen-Formular übernimmt die aktive Suche',
        ($afterAdd['removeQuery'] ?? null) === WBT_SEARCH,
        json_encode($afterAdd, JSON_UNESCAPED_UNICODE)
    );
    wbt_check(
        'Server speichert das neue Wort',
        (int)db_val('SELECT COUNT(*) FROM wordle_words WHERE word = ?', [WBT_WORD]) === 1
    );

    $removeSubmit = $cdp->evaluate(
        '(function () {'
        . ' var button = document.querySelector(".word-admin-remove");'
        . ' if (!button) return "Entfernen-Knopf fehlt";'
        . ' button.click(); return "ok";'
        . '})()'
    );
    wbt_check('Entfernen-Knopf der gefilterten Liste ist bedienbar', $removeSubmit === 'ok', (string)$removeSubmit);

    $removeReady = chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var params = new URLSearchParams(location.search);'
        . ' var search = document.getElementById("wordle-search");'
        . ' var flash = document.querySelector(".alert-success");'
        . ' var empty = document.querySelector(".word-admin-empty");'
        . ' return params.get("q") === ' . json_encode(WBT_SEARCH)
        . '   && !!search && search.value === ' . json_encode(WBT_SEARCH)
        . '   && !!flash && flash.textContent.indexOf("entfernt") !== -1'
        . '   && !!empty && document.querySelectorAll(".word-admin-item").length === 0;'
        . '})()',
        15,
        'Entfernen mit Suche'
    );
    wbt_check('Entfernen behält die Suche und filtert weiter', $removeReady);

    $afterRemove = wbt_admin_state($cdp);
    wbt_check(
        'URL und Suchfeld bleiben nach dem Entfernen gefüllt',
        ($afterRemove['q'] ?? null) === WBT_SEARCH
        && ($afterRemove['game'] ?? null) === 'wordle'
        && ($afterRemove['searchValue'] ?? null) === WBT_SEARCH,
        json_encode($afterRemove, JSON_UNESCAPED_UNICODE)
    );
    wbt_check(
        'Nach dem Entfernen bleibt die Liste auf die Suche beschränkt',
        ($afterRemove['items'] ?? null) === []
        && ($afterRemove['empty'] ?? null) === 'Kein Wort passt zur Suche.',
        json_encode($afterRemove, JSON_UNESCAPED_UNICODE)
    );
    wbt_check(
        'Server hat das Testwort entfernt',
        (int)db_val('SELECT COUNT(*) FROM wordle_words WHERE word = ?', [WBT_WORD]) === 0
    );
} catch (Throwable $e) {
    wbt_check('Wörtle-Browser-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    if ($cdp instanceof ChromeCdp) $cdp->close();
    if ($profile !== '') chrome_test_stop($proc, $profile, $log);

    try {
        dbq('DELETE FROM wordle_words WHERE word = ?', [WBT_WORD]);
        wordle_words(true);
        if ($adminId > 0) {
            dbq(
                "DELETE FROM admin_actions WHERE actor_id = ? AND action IN ('wordle_word_add', 'wordle_word_remove')",
                [$adminId]
            );
            dbq('DELETE FROM game_sessions WHERE user_id = ?', [$adminId]);
            dbq('DELETE FROM game_scores WHERE user_id = ?', [$adminId]);
            dbq('DELETE FROM daily_attempts WHERE user_id = ?', [$adminId]);
            dbq('DELETE FROM user_achievements WHERE user_id = ?', [$adminId]);
            dbq('DELETE FROM user_stats WHERE user_id = ?', [$adminId]);
            dbq('DELETE FROM users WHERE id = ?', [$adminId]);
        }
    } catch (Throwable $e) {
        wbt_check('Aufräumen der Testdaten', false, $e->getMessage());
        fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n");
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Wörtle-Browser-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Wörtle-Browser-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
