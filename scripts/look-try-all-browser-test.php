<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Anprobe aller 18 Spiele im Browser
 * ============================================================================
 * Prüft mit echtem Chrome (headless, CDP) und angemeldetem Testkonto:
 *   - Jedes der 18 Spiele lädt die Anprobe, zeigt eine sichtbare Bühne
 *     (Canvas oder DOM-Szene), Status „Gut lesbar“, Prüfwerte-Liste und
 *     alle Farb-Slots als Auswahlfelder; kein Seiten-Überlauf.
 *   - Die sieben Spiele mit Warnkombinationen zeigen per GET-Aufruf
 *     „Kontrast gering“, eine fehlgeschlagene Regel und ein geändertes Bild.
 *   - Auswahlwechsel bei Snake zeichnet den Canvas neu und schreibt die
 *     Adresse; bei Sudoku (angelegtes Gitter) wechseln Karten-Link und
 *     Set-Link die Auswahl ohne Neuladen, der Fokus springt in die Anprobe.
 *   - Mobile 320 px: kein Überlauf, Bühne und Auswahlfelder bleiben sichtbar.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/look-try-all-browser-test.php http://127.0.0.1:8080
 *
 * Ohne Chrome wird der Test übersprungen (Exit 0). In der CI verlangt
 * SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/game_look_try.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/look-try-all-browser-test.php');

$checks = 0;
$failures = 0;

function lta_check(string $label, bool $ok, string $detail = ''): void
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

function lta_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

/** Liest den Zustand der Anprobe inklusive Canvas-Prüfsumme und optionalem Stil. */
function lta_state(ChromeCdp $cdp, string $styleSelector = ''): array
{
    $raw = $cdp->evaluate(
        '(function () {' . "\n"
        . ' var root = document.querySelector("[data-look-preview]");' . "\n"
        . ' if (!root) return { missing: true };' . "\n"
        . ' var scene = root.querySelector("[data-try-scene]");' . "\n"
        . ' var canvas = root.querySelector("canvas");' . "\n"
        . ' var visual = canvas || scene;' . "\n"
        . ' var status = root.querySelector("[data-try-status]");' . "\n"
        . ' var checks = root.querySelector("[data-try-checks]");' . "\n"
        . ' var badge = status ? status.querySelector("[data-try-badge]") : null;' . "\n"
        . ' var text = status ? status.querySelector("[data-try-text]") : null;' . "\n"
        . ' var items = checks ? checks.querySelectorAll("[data-try-check-list] li") : [];' . "\n"
        . ' var summary = root.querySelector("[data-try-checks-summary]");' . "\n"
        . ' var selects = root.querySelectorAll("select[data-try-slot-select]");' . "\n"
        . ' var sel = {};' . "\n"
        . ' for (var s = 0; s < selects.length; s++) sel[selects[s].getAttribute("data-try-slot-select")] = selects[s].value;' . "\n"
        . ' var hash = 0;' . "\n"
        . ' if (canvas && canvas.getContext) {' . "\n"
        . '   var data = canvas.getContext("2d").getImageData(0, 0, canvas.width, canvas.height).data;' . "\n"
        . '   for (var i = 0; i < data.length; i += 4 * 997) {' . "\n"
        . '     hash = (hash * 31 + data[i] * 3 + data[i + 1] * 5 + data[i + 2] * 7) % 1000000007;' . "\n"
        . '   }' . "\n"
        . ' }' . "\n"
        . ' var leaks = 0;' . "\n"
        . ' var allEls = document.querySelectorAll("[class]");' . "\n"
        . ' for (var e = 0; e < allEls.length; e++) {' . "\n"
        . '   if (root.contains(allEls[e])) continue;' . "\n"
        . '   var cl = allEls[e].classList || [];' . "\n"
        . '   for (var c = 0; c < cl.length; c++) { if (cl[c].indexOf("lt-") === 0) { leaks++; break; } }' . "\n"
        . ' }' . "\n"
        . ' var rect = visual ? visual.getBoundingClientRect() : { width: 0, height: 0, left: 0, right: 0 };' . "\n"
        . ' var style = "";' . "\n"
        . ' var styleSel = ' . json_encode($styleSelector) . ';' . "\n"
        . ' if (styleSel) {' . "\n"
        . '   var el = root.querySelector(styleSel);' . "\n"
        . '   if (el) { var cs = getComputedStyle(el);' . "\n"
        . '     style = [cs.backgroundColor, cs.backgroundImage, cs.color, cs.borderLeftColor, cs.filter, cs.boxShadow].join("|"); }' . "\n"
        . ' }' . "\n"
        . ' var firstValue = items.length && items[0].querySelector("[data-try-check-value]") ? items[0].querySelector("[data-try-check-value]").textContent : "";' . "\n"
        . ' return {' . "\n"
        . '   ready: root.getAttribute("data-look-preview-ready") === "1",' . "\n"
        . '   kind: canvas ? "canvas" : (scene ? "dom" : ""),' . "\n"
        . '   selects: sel, selectCount: selects.length,' . "\n"
        . '   statusOk: !!(status && status.classList.contains("is-ok")),' . "\n"
        . '   statusWarn: !!(status && status.classList.contains("is-warn")),' . "\n"
        . '   badge: badge ? badge.textContent.trim() : "",' . "\n"
        . '   text: text ? text.textContent.trim() : "",' . "\n"
        . '   role: visual ? visual.getAttribute("role") : "",' . "\n"
        . '   label: visual ? visual.getAttribute("aria-label") : "",' . "\n"
        . '   checks: items.length, failed: checks ? checks.querySelectorAll("li[data-ok=\\"0\\"]").length : 0,' . "\n"
        . '   summary: summary ? summary.textContent.trim() : "",' . "\n"
        . '   firstValue: firstValue,' . "\n"
        . '   hash: hash, style: style, leaks: leaks,' . "\n"
        . '   visualW: Math.round(rect.width), visualH: Math.round(rect.height),' . "\n"
        . '   visualInside: rect.left >= -0.5 && rect.right <= window.innerWidth + 0.5,' . "\n"
        . '   overflowX: document.documentElement.scrollWidth - document.documentElement.clientWidth,' . "\n"
        . '   vw: window.innerWidth,' . "\n"
        . '   path: location.pathname, search: location.search,' . "\n"
        . '   activeId: document.activeElement && document.activeElement.id ? document.activeElement.id : "",' . "\n"
        . '   navCount: performance.getEntriesByType ? performance.getEntriesByType("navigation").length : 0' . "\n"
        . ' };' . "\n"
        . '})()'
    );
    return is_array($raw) ? $raw : [];
}

function lta_wait_ready(ChromeCdp $cdp, string $label): bool
{
    return chrome_test_wait(
        $cdp,
        '(function () { var r = document.querySelector("[data-look-preview]");'
        . ' return !!r && r.getAttribute("data-look-preview-ready") === "1"'
        . '   && !!r.querySelector("[data-try-status]"); })()',
        15,
        $label
    );
}

/** Stil-Selektor für DOM-Spiele mit Warnkombination; leer = Canvas. */
function lta_style_selector(string $gameKey): string
{
    return [
        'chess' => '.lt-chess-sq.is-dark',
        'reversi' => '.lt-rv-stone.is-white',
        'maze' => '.lt-maze-tile.is-floor',
        'meowdoku' => '.lt-mk-cell .mk-glyph',
        'minesweeper' => '.lt-ms-flag',
    ][$gameKey] ?? '';
}

/** GET-Abfrage einer bekannten Warnkombination je Spiel. */
function lta_warn_query(string $gameKey): string
{
    return [
        'flappy' => 'try_bird=&try_pipes=&try_sky=flappy_sky_desert',
        'stack' => 'try_blocks=stack_blocks_boss&try_sky=stack_sky_ice',
        'minesweeper' => 'try_tiles=&try_flags=minesweeper_flags_coral&try_board=',
        'maze' => 'try_walls=&try_path=maze_path_dusk',
        'meowdoku' => 'try_board=&try_crowns=meowdoku_crowns_rose',
        'chess' => 'try_board=chess_board_midnight&try_pieces=',
        'reversi' => 'try_board=&try_discs=reversi_discs_ai',
    ][$gameKey] ?? '';
}

$userId = 0;
$profile = '';
$log = '';
$proc = null;
$cdp = null;

try {
    $baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
    $chrome = chrome_test_find();
    if ($chrome === null) {
        if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
            lta_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
        } else {
            lta_skip('Look-Anprobe aller Spiele (Browser)', 'kein Chrome/Chromium gefunden');
        }
        echo "\n" . ($failures === 0 ? "Optionaler Browser-Test übersprungen.\n" : "Browser-Test fehlgeschlagen.\n");
        exit($failures === 0 ? 0 : 1);
    }

    $defs = game_look_try_defs();
    $suffix = bin2hex(random_bytes(4));
    $username = 'lta_' . $suffix;
    $password = 'LookTryAll123!';
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash($password, PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, ?, ?, ?)',
        [$userId, 10000, xp_for_level(30), 30]);

    // Fixture: Sudoku-Gitter „Papier“ anlegen, Zahlen bleiben Standard.
    $sudokuAll = array_filter(game_cosmetic_items_for_game('sudoku', false), static fn(array $item): bool => ($item['is_active'] ?? true));
    $sudokuBuild = game_look_try_build('sudoku', [
        'items' => array_filter($sudokuAll, static fn(array $item): bool => (string)($item['slot'] ?? '') !== 'effect'),
        'earned' => game_cosmetic_earned_items('sudoku'),
    ], [], []);
    $sudokuChoices = $sudokuBuild['choices'];
    $gridKey = '';
    $numbersKey = '';
    foreach ($sudokuChoices['grid'] as $key => $choice) {
        if ((string)$key !== '' && ($choice['group'] ?? '') === 'Kaufbar') { $gridKey = (string)$key; break; }
    }
    foreach ($sudokuChoices['numbers'] as $key => $choice) {
        if ((string)$key !== '' && ($choice['group'] ?? '') === 'Kaufbar') { $numbersKey = (string)$key; break; }
    }
    $paperSet = store_active_game_sets('sudoku')['set_sudoku_paper'] ?? null;
    $setParts = [];
    if (is_array($paperSet)) {
        foreach ((array)$paperSet['items'] as $part) {
            $setParts[(string)$part['slot']] = (string)$part['key'];
            dbq('INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "cosmetic", 0, NOW())',
                [$userId, (string)$part['key']]);
        }
        foreach ((array)$paperSet['items'] as $part) {
            if ((string)$part['slot'] === 'grid') {
                dbq('INSERT INTO user_cosmetic_equipment (user_id, slot, item_key, updated_at) VALUES (?, ?, ?, NOW())',
                    [$userId, game_cosmetic_slot_key($part), (string)$part['key']]);
            }
        }
    }
    store_clear_cache();
    $gridName = (string)($sudokuChoices['grid'][$gridKey]['name'] ?? '');
    $numbersName = (string)($sudokuChoices['numbers'][$numbersKey]['name'] ?? '');
    lta_check('Testkonto und Sudoku-Set-Fixdaten stehen bereit',
        $gridKey !== '' && $numbersKey !== '' && is_array($paperSet) && ($setParts['grid'] ?? '') === $gridKey && ($setParts['numbers'] ?? '') === $numbersKey);

    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_look_try_all_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_look_try_all.log';
    @unlink($log);
    $proc = chrome_test_start($chrome, $port, $profile, $log);
    $cdp = new ChromeCdp(chrome_test_target($port, $log));
    $cdp->call('Page.bringToFront');

    $cdp->navigate($baseUrl . '/login.php', '/login.php');
    $login = $cdp->evaluate(
        '(function () {'
        . ' var i = document.getElementById("identity");'
        . ' var p = document.getElementById("password");'
        . ' if (!i || !p || !i.form) return "Felder fehlen";'
        . ' i.value = ' . json_encode($username) . ';'
        . ' p.value = ' . json_encode($password) . ';'
        . ' i.form.submit(); return "ok";'
        . '})()'
    );
    lta_check('Login-Formular ist bedienbar', $login === 'ok', (string)$login);
    lta_check('Browser ist als Testkonto angemeldet', chrome_test_wait(
        $cdp,
        '(function(){ return String(location.pathname) !== "/login.php" && !!(window.Platform && Platform.user); })()',
        15,
        'Login'
    ));

    echo "\nAnprobe: Assets nur bei der Anprobe\n";
    $cdp->navigate($baseUrl . '/shop.php?tab=looks', '/shop.php');
    $overview = $cdp->evaluate(
        '(function () {'
        . ' return {'
        . '   css: document.querySelectorAll("link[href*=\\"look-try.css\\"]").length,'
        . '   js: document.querySelectorAll("script[src*=\\"look-preview.js\\"]").length,'
        . '   anprobe: document.querySelectorAll("[data-look-preview]").length,'
        . '   scenes: document.querySelectorAll(".look-try-dom").length' . ' };'
        . '})()'
    );
    lta_check('Looks-Übersicht lädt weder Anprobe-CSS noch -Skript noch Szene',
        is_array($overview) && ($overview['css'] ?? -1) === 0 && ($overview['js'] ?? -1) === 0
        && ($overview['anprobe'] ?? -1) === 0 && ($overview['scenes'] ?? -1) === 0,
        json_encode($overview));

    // Filter-Mathematik: PHP-Matrix gegen echte Canvas-Filter in Chrome.
    $filterStrings = [];
    foreach (game_cosmetic_items() as $item) {
        foreach ((array)($item['css'] ?? []) as $prop => $value) {
            if (str_ends_with((string)$prop, '-filter') && is_string($value) && trim($value) !== '') {
                $filterStrings[$value] = true;
            }
        }
    }
    $filterStrings = array_keys($filterStrings);
    $filterCases = [];
    foreach ($filterStrings as $filter) {
        foreach (['#ff0000', '#00ff00', '#0000ff', '#808080', '#123456', '#fbbf24', '#ffffff'] as $hex) {
            $filterCases[] = [$filter, $hex, game_look_try_filter_apply($hex, (string)$filter)];
        }
    }
    $filterRaw = $filterCases === [] ? '-1' : $cdp->evaluate(
        '(function (cases) {'
        . ' var canvas = document.createElement("canvas"); canvas.width = 1; canvas.height = 1;'
        . ' var ctx = canvas.getContext("2d"); if (!ctx || !("filter" in ctx)) return -2;'
        . ' var worst = 0;'
        . ' for (var i = 0; i < cases.length; i++) {'
        . '   ctx.filter = "none"; ctx.fillStyle = "#000000"; ctx.fillRect(0, 0, 1, 1);'
        . '   ctx.filter = cases[i][0] || "none"; ctx.fillStyle = cases[i][1]; ctx.fillRect(0, 0, 1, 1);'
        . '   var d = ctx.getImageData(0, 0, 1, 1).data;'
        . '   var h = cases[i][2];'
        . '   var exp = [parseInt(h.substr(1, 2), 16), parseInt(h.substr(3, 2), 16), parseInt(h.substr(5, 2), 16)];'
        . '   for (var c = 0; c < 3; c++) { var diff = Math.abs(d[c] - exp[c]); if (diff > worst) worst = diff; }'
        . ' }'
        . ' return worst;'
        . '})(' . json_encode($filterCases) . ')'
    );
    $filterMax = is_numeric($filterRaw) ? (int)$filterRaw : -1;
    lta_check('Filter-Mathematik: PHP und Chrome weichen höchstens 4/255 ab',
        $filterCases !== [] && $filterMax >= 0 && $filterMax <= 4,
        count($filterStrings) . ' Filter, ' . count($filterCases) . ' Fälle, max=' . $filterMax);

    echo "\nAnprobe: alle 18 Spiele\n";
    foreach ($defs as $gameKey => $def) {
        $cdp->navigate($baseUrl . '/shop.php?tab=looks&game=' . rawurlencode($gameKey) . '#anprobe', '/shop.php');
        $ready = lta_wait_ready($cdp, 'Anprobe ' . $gameKey);
        $selector = lta_style_selector($gameKey);
        $state = $ready ? lta_state($cdp, $selector) : [];
        $wantKind = $def['canvas'] ? 'canvas' : 'dom';
        $slotKeys = array_keys((array)($state['selects'] ?? []));
        $slotKeysOk = $slotKeys === $def['slots'];
        $ok = $ready
            && ($state['kind'] ?? '') === $wantKind
            && ($state['statusOk'] ?? false) === true && ($state['statusWarn'] ?? true) === false
            && ($state['badge'] ?? '') === 'Gut lesbar'
            && ($state['role'] ?? '') === 'img'
            && str_starts_with((string)($state['label'] ?? ''), 'Anprobe: ')
            && ($state['checks'] ?? -1) === count($def['checks'])
            && ($state['failed'] ?? -1) === 0
            && str_contains((string)($state['summary'] ?? ''), count($def['checks']) . ' von ' . count($def['checks']) . ' Regeln erfüllt')
            && ($state['firstValue'] ?? '') !== ''
            && $slotKeysOk && ($state['selectCount'] ?? 0) === count($def['slots'])
            && ($state['visualW'] ?? 0) >= 150 && ($state['visualH'] ?? 0) >= 150
            && ($state['overflowX'] ?? -1) === 0 && ($state['leaks'] ?? -1) === 0;
        lta_check("{$gameKey}: Bühne sichtbar, Status ok, Prüfwerte und Auswahl vollständig", $ok,
            json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $warnQuery = lta_warn_query($gameKey);
        if ($warnQuery === '') continue;

        echo "\nAnprobe: {$gameKey} mit Warnkombination\n";
        $beforeHash = (int)($state['hash'] ?? 0);
        $beforeStyle = (string)($state['style'] ?? '');
        $beforeLabel = (string)($state['label'] ?? '');
        $cdp->navigate($baseUrl . '/shop.php?tab=looks&game=' . rawurlencode($gameKey) . '&' . $warnQuery . '#anprobe', '/shop.php');
        $warnReady = lta_wait_ready($cdp, 'Warnung ' . $gameKey);
        $warn = $warnReady ? lta_state($cdp, $selector) : [];
        $changed = $selector !== ''
            ? ((string)($warn['style'] ?? '') !== '' && (string)($warn['style'] ?? '') !== $beforeStyle)
            : ((int)($warn['hash'] ?? 0) !== $beforeHash);
        lta_check("{$gameKey}: Warnkombination zeigt „Kontrast gering“, Regel und geändertes Bild",
            $warnReady
            && ($warn['statusWarn'] ?? false) === true && ($warn['statusOk'] ?? true) === false
            && ($warn['badge'] ?? '') === 'Kontrast gering'
            && ($warn['text'] ?? '') !== '' && ($warn['text'] ?? '') !== ($state['text'] ?? '')
            && ($warn['failed'] ?? 0) >= 1
            && ($warn['checks'] ?? 0) === count($def['checks'])
            && str_contains((string)($warn['summary'] ?? ''), ' von ' . count($def['checks']) . ' Regeln erfüllt')
            && !str_contains((string)($warn['summary'] ?? ''), count($def['checks']) . ' von ' . count($def['checks']))
            && ($warn['label'] ?? '') !== '' && ($warn['label'] ?? '') !== $beforeLabel
            && $changed,
            json_encode(['warn' => $warn, 'beforeHash' => $beforeHash, 'beforeStyle' => $beforeStyle], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    echo "\nAnprobe: Auswahl und Links im Browser\n";
    // Snake: Select-Wechsel zeichnet neu und schreibt die Adresse.
    $cdp->navigate($baseUrl . '/shop.php?tab=looks&game=snake#anprobe', '/shop.php');
    $snakeReady = lta_wait_ready($cdp, 'Snake');
    $snakeBefore = $snakeReady ? lta_state($cdp) : [];
    $snakePick = $cdp->evaluate(
        '(function () {'
        . ' var root = document.querySelector("[data-look-preview]");'
        . ' var sel = root ? root.querySelector("[data-try-skin]") : null;'
        . ' if (!sel) return "";'
        . ' var pick = "";'
        . ' for (var i = 0; i < sel.options.length; i++) { if (sel.options[i].value) { pick = sel.options[i].value; break; } }'
        . ' if (!pick) return "";'
        . ' sel.value = pick; sel.dispatchEvent(new Event("change", { bubbles: true }));'
        . ' return pick + "|" + sel.options[sel.selectedIndex].textContent;'
        . '})()'
    );
    $snakeAfter = lta_wait_ready($cdp, 'Snake-Wechsel') ? lta_state($cdp) : [];
    $snakeParts = explode('|', (string)$snakePick, 2);
    lta_check('Snake: Auswahl wechselt Canvas, Adresse und Bildbeschreibung ohne Warnung',
        $snakeReady && count($snakeParts) === 2 && $snakeParts[0] !== ''
        && ($snakeAfter['selects']['skin'] ?? '') === $snakeParts[0]
        && ($snakeAfter['hash'] ?? 0) !== ($snakeBefore['hash'] ?? 0)
        && str_contains((string)($snakeAfter['search'] ?? ''), 'try_skin=' . rawurlencode($snakeParts[0]))
        && str_contains((string)($snakeAfter['label'] ?? ''), $snakeParts[1])
        && ($snakeAfter['statusOk'] ?? false) === true,
        json_encode(['pick' => $snakePick, 'before' => $snakeBefore, 'after' => $snakeAfter], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Sudoku: angelegtes Gitter, Kartenlink (Zahlen) und Set-Link.
    $cdp->navigate($baseUrl . '/shop.php?tab=looks&game=sudoku#anprobe', '/shop.php');
    $sudokuReady = lta_wait_ready($cdp, 'Sudoku');
    $sudokuBase = $sudokuReady ? lta_state($cdp, '.lt-sudoku') : [];
    lta_check('Sudoku: angelegtes Gitter startet mit Standard-Zahlen',
        $sudokuReady
        && ($sudokuBase['selects']['grid'] ?? '') === $gridKey && ($sudokuBase['selects']['numbers'] ?? '') === ''
        && ($sudokuBase['label'] ?? '') === 'Anprobe: ' . $gridName . ' mit Standard-Zahlen'
        && ($sudokuBase['statusOk'] ?? false) === true
        && ($sudokuBase['navCount'] ?? 0) === 1,
        json_encode($sudokuBase, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $clicked = $cdp->evaluate(
        '(function () { var card = document.getElementById(' . json_encode('item-' . $numbersKey) . ');'
        . ' var link = card ? card.querySelector("a[data-try-slot]") : null;'
        . ' if (!link) return "kein Link"; link.click(); return "ok"; })()'
    );
    $numbersSet = chrome_test_wait(
        $cdp,
        '(function () { var root = document.querySelector("[data-look-preview]");'
        . ' return !!root && root.querySelector("[data-try-numbers]").value === ' . json_encode($numbersKey) . '; })()',
        10,
        'Zahlen-Karte'
    );
    $sudokuNumbers = $numbersSet ? lta_state($cdp, '.lt-sudoku') : [];
    lta_check('Sudoku: Zahlen-Karte wechselt nur die Zahlen, behält das Gitter und zeigt die neue CSS-Farbe',
        $clicked === 'ok' && $numbersSet
        && ($sudokuNumbers['selects']['grid'] ?? '') === $gridKey && ($sudokuNumbers['selects']['numbers'] ?? '') === $numbersKey
        && ($sudokuNumbers['label'] ?? '') === 'Anprobe: ' . $gridName . ' mit ' . $numbersName
        && ($sudokuNumbers['path'] ?? '') === '/shop.php' && ($sudokuNumbers['navCount'] ?? 0) === 1
        && ($sudokuNumbers['activeId'] ?? '') === 'look-try-title'
        && ($sudokuNumbers['style'] ?? '') !== ($sudokuBase['style'] ?? '')
        && str_contains((string)($sudokuNumbers['search'] ?? ''), 'try_grid=' . rawurlencode($gridKey))
        && str_contains((string)($sudokuNumbers['search'] ?? ''), 'try_numbers=' . rawurlencode($numbersKey))
        && ($sudokuNumbers['statusOk'] ?? false) === true,
        json_encode(['base' => $sudokuBase, 'after' => $sudokuNumbers], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $clickedSet = $cdp->evaluate(
        '(function () { var link = document.querySelector("#set-set_sudoku_paper a[data-try-slot=\\"set\\"]");'
        . ' if (!link) return "kein Link"; link.click(); return "ok"; })()'
    );
    $setApplied = chrome_test_wait(
        $cdp,
        '(function () { var root = document.querySelector("[data-look-preview]");'
        . ' return !!root && root.querySelector("[data-try-grid]").value === ' . json_encode((string)($setParts['grid'] ?? '')) . ''
        . '   && root.querySelector("[data-try-numbers]").value === ' . json_encode((string)($setParts['numbers'] ?? '')) . '; })()',
        10,
        'Set-Link'
    );
    $sudokuSet = $setApplied ? lta_state($cdp, '.lt-sudoku') : [];
    lta_check('Sudoku: Set-Link setzt beide Slots ohne Neuladen, Fokus bleibt in der Anprobe',
        $clickedSet === 'ok' && $setApplied
        && ($sudokuSet['selects']['grid'] ?? '') === (string)($setParts['grid'] ?? '')
        && ($sudokuSet['selects']['numbers'] ?? '') === (string)($setParts['numbers'] ?? '')
        && ($sudokuSet['label'] ?? '') === 'Anprobe: ' . $gridName . ' mit ' . $numbersName
        && ($sudokuSet['navCount'] ?? 0) === 1 && ($sudokuSet['path'] ?? '') === '/shop.php'
        && ($sudokuSet['activeId'] ?? '') === 'look-try-title'
        && ($sudokuSet['statusOk'] ?? false) === true,
        json_encode($sudokuSet, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    echo "\nAnprobe: Mittlere und kleine Breiten\n";
    $cdp->call('Emulation.setDeviceMetricsOverride', ['width' => 600, 'height' => 760, 'deviceScaleFactor' => 1, 'mobile' => false]);
    $cdp->navigate($baseUrl . '/shop.php?tab=looks&game=minesweeper#anprobe', '/shop.php');
    $mobile600Ready = lta_wait_ready($cdp, 'Minesweeper 600');
    $mobile600 = $mobile600Ready ? lta_state($cdp) : [];
    $selectWidths = $mobile600Ready ? $cdp->evaluate(
        '(function () { var r = document.querySelector("[data-look-preview]"); if (!r) return [];'
        . ' var sel = r.querySelectorAll("select[data-try-slot-select]"); var out = [];'
        . ' for (var i = 0; i < sel.length; i++) out.push(Math.round(sel[i].getBoundingClientRect().width)); return out; })()'
    ) : [];
    $smallestSelect = is_array($selectWidths) && $selectWidths !== [] ? min(array_map('intval', $selectWidths)) : 0;
    lta_check('Minesweeper bei 600 px: kein Überlauf, drei Auswahlfelder bleiben breit genug',
        $mobile600Ready && ($mobile600['vw'] ?? 0) === 600 && ($mobile600['overflowX'] ?? -1) === 0
        && ($mobile600['visualInside'] ?? false) === true && ($mobile600['leaks'] ?? -1) === 0
        && count((array)$selectWidths) === 3 && $smallestSelect >= 100,
        json_encode(['state' => $mobile600, 'selectWidths' => $selectWidths], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.setDeviceMetricsOverride', ['width' => 390, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => true]);
    $cdp->navigate($baseUrl . '/shop.php?tab=looks&game=chess#anprobe', '/shop.php');
    $chess390Ready = lta_wait_ready($cdp, 'Schach 390');
    $chess390 = $chess390Ready ? lta_state($cdp, '.lt-chess-sq.is-dark') : [];
    $chessSelectHeight = $chess390Ready ? (int)$cdp->evaluate(
        '(function () { var s = document.querySelector("[data-look-preview] select[data-try-slot-select]");'
        . ' return s ? Math.round(s.getBoundingClientRect().height) : 0; })()'
    ) : 0;
    lta_check('Schach bei 390 px: kein Überlauf, Bühne sichtbar, Auswahlfelder 44 px hoch',
        $chess390Ready && ($chess390['vw'] ?? 0) === 390 && ($chess390['overflowX'] ?? -1) === 0
        && ($chess390['visualInside'] ?? false) === true && ($chess390['visualW'] ?? 0) >= 150
        && $chessSelectHeight >= 44 && ($chess390['leaks'] ?? -1) === 0,
        json_encode(['state' => $chess390, 'selectHeight' => $chessSelectHeight], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    echo "\nAnprobe: Mobile 320 px\n";
    $cdp->call('Emulation.setDeviceMetricsOverride', ['width' => 320, 'height' => 760, 'deviceScaleFactor' => 1, 'mobile' => true]);
    usleep(350000);
    $sudokuMobile = lta_state($cdp, '.lt-sudoku');
    lta_check('Sudoku bei 320 px: kein Überlauf, Bühne und Auswahl bleiben im Bild',
        ($sudokuMobile['vw'] ?? 0) === 320 && ($sudokuMobile['overflowX'] ?? -1) === 0
        && ($sudokuMobile['visualInside'] ?? false) === true && ($sudokuMobile['visualW'] ?? 0) >= 150
        && ($sudokuMobile['visualH'] ?? 0) >= 250,
        json_encode($sudokuMobile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->navigate($baseUrl . '/shop.php?tab=looks&game=flappy&try_bird=&try_pipes=&try_sky=flappy_sky_desert#anprobe', '/shop.php');
    $flappyMobileReady = lta_wait_ready($cdp, 'Flappy mobil');
    $flappyMobile = $flappyMobileReady ? lta_state($cdp) : [];
    lta_check('Flappy bei 320 px: kein Überlauf, Canvas sichtbar, Warnung bleibt',
        ($flappyMobile['vw'] ?? 0) === 320 && ($flappyMobile['overflowX'] ?? -1) === 0
        && ($flappyMobile['visualInside'] ?? false) === true && ($flappyMobile['visualW'] ?? 0) >= 150
        && ($flappyMobile['statusWarn'] ?? false) === true,
        json_encode($flappyMobile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.clearDeviceMetricsOverride');
} catch (Throwable $e) {
    lta_check('Look-Anprobe-Browser-Test aller Spiele ohne Ausnahme', false, $e->getMessage());
} finally {
    if ($cdp instanceof ChromeCdp) $cdp->close();
    if ($profile !== '') chrome_test_stop($proc, $profile, $log);

    if ($userId > 0) {
        try {
            dbq('DELETE FROM user_cosmetic_equipment WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM user_entitlements WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM user_stats WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM users WHERE id = ?', [$userId]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Look-Anprobe-Browser-Prüfungen (alle Spiele) bestanden.\n"
    : "{$failures} von {$checks} Look-Anprobe-Browser-Prüfungen (alle Spiele) fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
