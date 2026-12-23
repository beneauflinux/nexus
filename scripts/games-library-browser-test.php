<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Spiele-Bibliothek „Meine Spiele“ im Browser
 * ============================================================================
 * Prüft mit echtem Chrome (headless, CDP):
 *   - Standardansicht: „Beliebteste“ aktiv, alle Kacheln sichtbar, Hinweis
 *     und Lieblingsspiel-Abzeichen versteckt, Kategorie-Zähler wie im Katalog,
 *   - Klick auf „Meine Spiele“: Hinweis sichtbar, Lieblingsspiel aus dem Pin
 *     steht oben und trägt das Abzeichen, danach folgen die übrigen Spiele
 *     nach eigenen Runden, selten gespielte (unter 2 eigenen Runden) sind
 *     ausgeblendet, die Kategorie-Zähler zeigen nur die sichtbaren Spiele,
 *   - Kategorie-Filter und Suche arbeiten in „Meine Spiele“ weiter; ein
 *     Treffer auf ein ausgeblendetes Spiel zeigt den leeren Hinweis,
 *   - „Kategorie“ und „Beliebteste“ stellen alle Kacheln, die Zähler und die
 *     Sortierung wieder her,
 *   - bei 320 px passen drei Sortierknöpfe und die „Meine Spiele“-Ansicht
 *     ohne waagerechten Überlauf,
 *   - ein Konto ohne eigene Runden und ohne Pin sieht den Hinweis
 *     „Noch keine Lieblingsspiele …“ und Zähler 0.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/games-library-browser-test.php [URL]
 *
 * Ohne Chrome wird der Test übersprungen (Exit 0). In der CI verlangt
 * SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/games-library-browser-test.php');

const GLB_PASSWORD = 'GamesLibraryBrowser123!';

$checks = 0;
$failures = 0;

function glb_check(string $label, bool $ok, string $detail = ''): void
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

function glb_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

/** Zustand der Spiele-Bibliothek für die Browserprüfung. */
function glb_state(ChromeCdp $cdp): array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var grid = document.getElementById("games-grid");'
        . ' if (!grid) return null;'
        . ' var slots = Array.prototype.slice.call(grid.querySelectorAll(".game-slot"));'
        . ' var info = function (s) {'
        . '   var card = s.querySelector(".game-card");'
        . '   var b = s.querySelector(".game-fav-badge");'
        . '   var br = b ? b.getBoundingClientRect() : null;'
        . '   var cs = b ? getComputedStyle(b) : null;'
        . '   var cr = card ? card.getBoundingClientRect() : null;'
        . '   return {'
        . '     name: s.getAttribute("data-name") || "",'
        . '     cat: s.getAttribute("data-cat") || "",'
        . '     mine: parseInt(s.getAttribute("data-mine") || "0", 10) || 0,'
        . '     fav: s.getAttribute("data-fav") === "1",'
        . '     plays: parseInt(s.getAttribute("data-plays") || "0", 10) || 0,'
        . '     order: parseInt(s.getAttribute("data-order") || "0", 10) || 0,'
        . '     hidden: !!s.hidden,'
        . '     badgeVisible: !!(b && cs && cs.display !== "none" && br && br.width > 0 && br.height > 0),'
        . '     badgeText: b ? b.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '     cardFavorite: !!(card && card.classList.contains("is-favorite")),'
        . '     favSrVisible: (function () { var sr = card ? card.querySelector(".game-fav-sr") : null; return !!(sr && getComputedStyle(sr).display !== "none"); })(),'
        . '     favSrText: (function () { var sr = card ? card.querySelector(".game-fav-sr") : null; return sr ? sr.textContent.replace(/\\s+/g, " ").trim() : ""; })(),'
        . '     left: cr ? Math.round(cr.left) : 0,'
        . '     right: cr ? Math.round(cr.right) : 0'
        . '   };'
        . ' };'
        . ' var all = slots.map(info);'
        . ' var visible = all.filter(function (x) { return !x.hidden; });'
        . ' var catOrderOk = true;'
        . ' for (var i = 1; i < visible.length; i++) {'
        . '   var a = visible[i - 1], c = visible[i];'
        . '   var cmp = String(a.cat).localeCompare(String(c.cat), "de");'
        . '   if (cmp > 0 || (cmp === 0 && a.order > c.order)) { catOrderOk = false; break; }'
        . ' }'
        . ' var chips = {};'
        . ' Array.prototype.forEach.call(document.querySelectorAll("#games-chips [data-cat]"), function (b) {'
        . '   var c = b.querySelector(".chip-count");'
        . '   chips[b.getAttribute("data-cat")] = {'
        . '     text: c ? c.textContent.trim() : "",'
        . '     total: c ? (c.getAttribute("data-total") || "") : "",'
        . '     active: b.classList.contains("active")'
        . '   };'
        . ' });'
        . ' var note = document.getElementById("games-sort-note");'
        . ' var nr = note ? note.getBoundingClientRect() : null;'
        . ' var empty = document.getElementById("games-empty");'
        . ' var er = empty ? empty.getBoundingClientRect() : null;'
        . ' var activeBtn = document.querySelector("#games-sort [data-sort].active");'
        . ' var sortBar = document.getElementById("games-sort");'
        . ' var sbr = sortBar ? sortBar.getBoundingClientRect() : null;'
        . ' var btns = sortBar ? Array.prototype.slice.call(sortBar.querySelectorAll("[data-sort]")).map(function (b) {'
        . '   var r = b.getBoundingClientRect();'
        . '   return { sort: b.getAttribute("data-sort"), text: b.textContent.replace(/\\s+/g, " ").trim(), pressed: b.getAttribute("aria-pressed"),'
        . '     left: Math.round(r.left), right: Math.round(r.right), top: Math.round(r.top), bottom: Math.round(r.bottom), height: Math.round(r.height) };'
        . ' }) : [];'
        . ' return {'
        . '   order: all.map(function (x) { return x.name; }),'
        . '   visible: visible.map(function (x) { return x.name; }),'
        . '   hidden: all.filter(function (x) { return x.hidden; }).map(function (x) { return x.name; }),'
        . '   slots: all,'
        . '   chips: chips,'
        . '   noteVisible: !!(note && !note.hidden && nr && nr.height > 0),'
        . '   noteText: note ? note.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   noteRole: note ? (note.getAttribute("role") || "") : "",'
        . '   emptyVisible: !!(empty && !empty.hidden && er && er.height > 0),'
        . '   emptyText: empty ? empty.textContent.trim() : "",'
        . '   isMine: grid.classList.contains("is-mine"),'
        . '   activeSort: activeBtn ? activeBtn.getAttribute("data-sort") : "",'
        . '   catOrderOk: catOrderOk,'
        . '   sortBar: sbr ? { left: Math.round(sbr.left), right: Math.round(sbr.right), width: Math.round(sbr.width), scrollWidth: sortBar.scrollWidth, clientWidth: sortBar.clientWidth } : null,'
        . '   buttons: btns,'
        . '   scrollWidth: document.documentElement.scrollWidth,'
        . '   innerWidth: window.innerWidth'
        . ' };'
        . '})()'
    );
    return is_array($state) ? $state : [];
}

/** @return array<string,mixed>|null */
function glb_slot(array $state, string $name): ?array
{
    foreach ((array)($state['slots'] ?? []) as $slot) {
        if (($slot['name'] ?? '') === $name) return $slot;
    }
    return null;
}

/** Sichtbare Kacheln sind nach Beliebtheit (data-plays) absteigend sortiert. */
function glb_plays_sorted(array $state): bool
{
    $prev = null;
    foreach ((array)($state['slots'] ?? []) as $slot) {
        if (!empty($slot['hidden'])) continue;
        $plays = (int)($slot['plays'] ?? 0);
        if ($prev !== null && $plays > $prev) return false;
        $prev = $plays;
    }
    return true;
}

function glb_click_sort(ChromeCdp $cdp, string $sort): void
{
    $cdp->evaluate(
        '(function () { var b = document.querySelector("#games-sort [data-sort=\"' . $sort . '\"]"); if (b) b.click(); return !!b; })()'
    );
}

function glb_click_chip(ChromeCdp $cdp, string $cat): void
{
    $selector = '#games-chips [data-cat=' . json_encode($cat) . ']';
    $cdp->evaluate(
        '(function () { var b = document.querySelector(' . json_encode($selector) . '); if (b) b.click(); return !!b; })()'
    );
}

function glb_search(ChromeCdp $cdp, string $value): void
{
    $cdp->evaluate(
        '(function () { var i = document.getElementById("games-search"); if (!i) return false; i.value = ' . json_encode($value) . '; i.dispatchEvent(new Event("input", { bubbles: true })); return true; })()'
    );
}

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');

$chrome = chrome_test_find();
if ($chrome === null) {
    if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
        glb_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
    } else {
        glb_skip('Spiele-Bibliothek-Browser-Test', 'kein Chrome/Chromium gefunden');
    }
    echo "\n" . ($failures === 0 ? "Optionaler Browser-Test übersprungen.\n" : "Browser-Test fehlgeschlagen.\n");
    exit($failures === 0 ? 0 : 1);
}

$userId = 0;
$profile = '';
$log = '';
$proc = null;
$cdp = null;

try {
    $gameRows = [];
    foreach (['connect-four', 'wordle', 'sudoku', 'snake', 'chess'] as $key) {
        $row = db_row('SELECT id, name, category FROM games WHERE game_key = ? AND is_active = 1', [$key]);
        if (!$row) throw new RuntimeException('Spiel fehlt oder ist inaktiv: ' . $key);
        $gameRows[$key] = ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'category' => (string)$row['category']];
    }
    $catalogCount = (int)db_val('SELECT COUNT(*) FROM games WHERE is_active = 1');

    $staleWhere = 'username LIKE "glb\\\\_%" AND email LIKE "glb\\\\_%@example.invalid"';
    $staleRemoved = (int)db_val('SELECT COUNT(*) FROM users WHERE ' . $staleWhere);
    if ($staleRemoved > 0) dbq('DELETE FROM users WHERE ' . $staleWhere);

    $username = 'glb_' . bin2hex(random_bytes(4));
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(GLB_PASSWORD, PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, 0, 1)', [$userId]);

    // Eigene Runden: Vier gewinnt 5, Wörtle 3, Sudoku 2, Schlange 1.
    $roundPlan = ['connect-four' => 5, 'wordle' => 3, 'sudoku' => 2, 'snake' => 1];
    foreach ($roundPlan as $key => $rounds) {
        for ($i = 0; $i < $rounds; $i++) {
            dbq(
                'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, points_earned, xp_earned, created_at)
                 VALUES (?, ?, "easy", 1, 0, 0, NOW())',
                [$userId, $gameRows[$key]['id']]
            );
        }
    }
    // Lieblingsspiel-Pin ausrüsten und Schlange (1 eigene Runde) anheften.
    dbq('INSERT INTO user_entitlements (user_id, item_key, kind, price_paid) VALUES (?, "showcase_pin", "cosmetic", 0)', [$userId]);
    dbq('INSERT INTO user_cosmetic_equipment (user_id, slot, item_key) VALUES (?, "showcase", "showcase_pin")', [$userId]);
    dbq('INSERT INTO user_showcase (user_id, game_id) VALUES (?, ?)', [$userId, $gameRows['snake']['id']]);

    $expectedMineOrder = [
        $gameRows['snake']['name'],
        $gameRows['connect-four']['name'],
        $gameRows['wordle']['name'],
        $gameRows['sudoku']['name'],
    ];
    $expectedMineByCat = [];
    foreach (['snake', 'connect-four', 'wordle', 'sudoku'] as $key) {
        $cat = $gameRows[$key]['category'];
        $expectedMineByCat[$cat] = ($expectedMineByCat[$cat] ?? 0) + 1;
    }
    $wordleCat = $gameRows['wordle']['category'];
    $expectedWordleCat = [];
    foreach (['snake', 'connect-four', 'wordle', 'sudoku'] as $key) {
        if ($gameRows[$key]['category'] === $wordleCat) $expectedWordleCat[] = $gameRows[$key]['name'];
    }

    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_games_lib_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_games_lib.log';
    @unlink($log);
    $proc = chrome_test_start($chrome, $port, $profile, $log);
    $cdp = new ChromeCdp(chrome_test_target($port, $log));
    $cdp->call('Page.bringToFront');
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 1100, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);

    $cdp->navigate($baseUrl . '/login.php', '/login.php');
    $login = $cdp->evaluate(
        '(function () {'
        . ' var i = document.getElementById("identity");'
        . ' var p = document.getElementById("password");'
        . ' if (!i || !p || !i.form) return "Felder fehlen";'
        . ' i.value = ' . json_encode($username) . ';'
        . ' p.value = ' . json_encode(GLB_PASSWORD) . ';'
        . ' i.form.submit(); return "ok";'
        . '})()'
    );
    glb_check('Login-Formular ist bedienbar', $login === 'ok', (string)$login);
    glb_check('Browser ist als Testkonto angemeldet', chrome_test_wait(
        $cdp,
        '(function () { return String(location.pathname) !== "/login.php" && !!(window.Platform && Platform.user); })()',
        15,
        'Login'
    ));

    echo "\nStandardansicht (1100 px)\n";
    $cdp->navigate($baseUrl . '/games.php', '/games.php');
    glb_check('Spiele-Bibliothek lädt', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && location.pathname === "/games.php" && document.querySelectorAll("#games-grid .game-slot").length > 0; })()',
        15,
        'games.php'
    ));
    usleep(200000);
    $initial = glb_state($cdp);
    glb_check('„Beliebteste“ ist aktiv, alle Kacheln sichtbar, Hinweis und Abzeichen versteckt',
        ($initial['activeSort'] ?? '') === 'popular'
        && empty($initial['isMine'])
        && empty($initial['noteVisible'])
        && empty($initial['emptyVisible'])
        && count((array)($initial['visible'] ?? [])) === $catalogCount
        && count((array)($initial['hidden'] ?? [])) === 0
        && count(array_filter((array)($initial['slots'] ?? []), static fn(array $s): bool => !empty($s['badgeVisible']) || !empty($s['favSrVisible']))) === 0,
        json_encode(['active' => $initial['activeSort'] ?? '', 'visible' => count((array)($initial['visible'] ?? [])), 'hinweis' => $initial['noteVisible'] ?? null], JSON_UNESCAPED_UNICODE));
    glb_check('Drei Sortierknöpfe vorhanden, „Meine Spiele“ noch nicht gedrückt',
        count((array)($initial['buttons'] ?? [])) === 3
        && array_column((array)($initial['buttons'] ?? []), 'sort') === ['popular', 'category', 'mine']
        && ($initial['buttons'][2]['text'] ?? '') === 'Meine Spiele'
        && ($initial['buttons'][2]['pressed'] ?? '') === 'false',
        json_encode($initial['buttons'] ?? [], JSON_UNESCAPED_UNICODE));
    glb_check('Kategorie-Zähler zeigen den Katalogstand',
        (string)($initial['chips']['all']['text'] ?? '') === (string)$catalogCount
        && (string)($initial['chips']['all']['total'] ?? '') === (string)$catalogCount
        && count(array_filter((array)($initial['chips'] ?? []), static fn(array $c): bool => $c['text'] !== $c['total'])) === 0,
        json_encode($initial['chips']['all'] ?? null, JSON_UNESCAPED_UNICODE));
    glb_check('Standardansicht ist nach Beliebtheit sortiert', glb_plays_sorted($initial));

    echo "\nSortierung „Meine Spiele“\n";
    glb_click_sort($cdp, 'mine');
    usleep(150000);
    $mine = glb_state($cdp);
    glb_check('„Meine Spiele“ ist aktiv, Hinweis und Abzeichen erscheinen',
        ($mine['activeSort'] ?? '') === 'mine'
        && !empty($mine['isMine'])
        && !empty($mine['noteVisible'])
        && ($mine['noteText'] ?? '') === 'Meine Spiele: Dein Lieblingsspiel steht oben und bleibt sichtbar; Spiele mit weniger als 2 eigenen Runden sind ausgeblendet.'
        && ($mine['noteRole'] ?? '') === 'status'
        && ($mine['buttons'][2]['pressed'] ?? '') === 'true'
        && empty($mine['emptyVisible']),
        json_encode(['active' => $mine['activeSort'] ?? '', 'note' => $mine['noteText'] ?? '', 'isMine' => $mine['isMine'] ?? null], JSON_UNESCAPED_UNICODE));
    glb_check('Lieblingsspiel steht oben, danach folgen die Spiele nach eigenen Runden, selten gespielte sind ausgeblendet',
        ($mine['visible'] ?? []) === $expectedMineOrder
        && count((array)($mine['hidden'] ?? [])) === $catalogCount - count($expectedMineOrder)
        && in_array($gameRows['chess']['name'], (array)($mine['hidden'] ?? []), true)
        && (glb_slot($mine, $gameRows['snake']['name'])['mine'] ?? -1) === 1,
        json_encode(['sichtbar' => $mine['visible'] ?? [], 'erwartet' => $expectedMineOrder], JSON_UNESCAPED_UNICODE));
    $badgeSlots = array_values(array_filter((array)($mine['slots'] ?? []), static fn(array $s): bool => !empty($s['badgeVisible'])));
    $srSlots = array_values(array_filter((array)($mine['slots'] ?? []), static fn(array $s): bool => !empty($s['favSrVisible'])));
    glb_check('Nur das angeheftete Lieblingsspiel zeigt das Abzeichen „Lieblingsspiel“ – sichtbar und für Screenreader',
        count($badgeSlots) === 1
        && ($badgeSlots[0]['name'] ?? '') === $gameRows['snake']['name']
        && ($badgeSlots[0]['badgeText'] ?? '') === 'Lieblingsspiel'
        && !empty($badgeSlots[0]['cardFavorite'])
        && empty(glb_slot($mine, $gameRows['connect-four']['name'])['badgeVisible'])
        && count($srSlots) === 1
        && ($srSlots[0]['name'] ?? '') === $gameRows['snake']['name']
        && str_contains((string)($srSlots[0]['favSrText'] ?? ''), 'Lieblingsspiel'),
        json_encode(['badge' => $badgeSlots, 'sr' => $srSlots], JSON_UNESCAPED_UNICODE));
    $chipCountsOk = (string)($mine['chips']['all']['text'] ?? '') === (string)count($expectedMineOrder)
        && (string)($mine['chips']['all']['total'] ?? '') === (string)$catalogCount;
    foreach ((array)($mine['chips'] ?? []) as $cat => $chip) {
        if ($cat === 'all') continue;
        if ((string)$chip['text'] !== (string)($expectedMineByCat[$cat] ?? 0)) $chipCountsOk = false;
    }
    glb_check('Kategorie-Zähler zeigen in „Meine Spiele“ nur die sichtbaren Spiele',
        $chipCountsOk,
        json_encode($mine['chips'] ?? [], JSON_UNESCAPED_UNICODE));

    echo "\nKategorie und Suche in „Meine Spiele“\n";
    glb_click_chip($cdp, $wordleCat);
    usleep(120000);
    $mineCat = glb_state($cdp);
    glb_check('Kategorie-Chip filtert die Ansicht „Meine Spiele“ weiter',
        ($mineCat['visible'] ?? []) === $expectedWordleCat
        && !empty($mineCat['noteVisible'])
        && !empty($mineCat['chips'][$wordleCat]['active'] ?? false)
        && empty($mineCat['emptyVisible']),
        json_encode(['sichtbar' => $mineCat['visible'] ?? [], 'erwartet' => $expectedWordleCat], JSON_UNESCAPED_UNICODE));
    glb_click_chip($cdp, 'all');
    usleep(120000);
    glb_search($cdp, $gameRows['chess']['name']);
    usleep(120000);
    $mineSearchNone = glb_state($cdp);
    glb_check('Suche auf ein ausgeblendetes Spiel zeigt den leeren Hinweis',
        count((array)($mineSearchNone['visible'] ?? [])) === 0
        && !empty($mineSearchNone['emptyVisible'])
        && ($mineSearchNone['emptyText'] ?? '') === 'Kein Spiel passt zu Suche und Filter.',
        json_encode(['leer' => $mineSearchNone['emptyVisible'] ?? null, 'text' => $mineSearchNone['emptyText'] ?? ''], JSON_UNESCAPED_UNICODE));
    glb_search($cdp, $gameRows['connect-four']['name']);
    usleep(120000);
    $mineSearchHit = glb_state($cdp);
    glb_check('Suche findet ein sichtbares Spiel in „Meine Spiele“',
        ($mineSearchHit['visible'] ?? []) === [$gameRows['connect-four']['name']]
        && empty($mineSearchHit['emptyVisible']),
        json_encode($mineSearchHit['visible'] ?? [], JSON_UNESCAPED_UNICODE));
    glb_search($cdp, '');
    usleep(120000);
    $mineReset = glb_state($cdp);
    glb_check('Nach dem Leeren der Suche sind wieder die eigenen Spiele sichtbar',
        ($mineReset['visible'] ?? []) === $expectedMineOrder && empty($mineReset['emptyVisible']));

    echo "\nZurück zu Kategorie und Beliebteste\n";
    glb_click_sort($cdp, 'category');
    usleep(120000);
    $byCat = glb_state($cdp);
    glb_check('„Kategorie“ zeigt wieder alle Spiele, Zähler und Sortierung nach Kategorie',
        ($byCat['activeSort'] ?? '') === 'category'
        && empty($byCat['isMine'])
        && empty($byCat['noteVisible'])
        && count((array)($byCat['visible'] ?? [])) === $catalogCount
        && ($byCat['chips']['all']['text'] ?? '') === (string)$catalogCount
        && count(array_filter((array)($byCat['slots'] ?? []), static fn(array $s): bool => !empty($s['badgeVisible']) || !empty($s['favSrVisible']))) === 0
        && !empty($byCat['catOrderOk']),
        json_encode(['active' => $byCat['activeSort'] ?? '', 'catOrderOk' => $byCat['catOrderOk'] ?? null, 'sichtbar' => count((array)($byCat['visible'] ?? []))], JSON_UNESCAPED_UNICODE));
    glb_click_sort($cdp, 'popular');
    usleep(120000);
    $popular = glb_state($cdp);
    glb_check('„Beliebteste“ stellt die Standardsortierung wieder her',
        ($popular['activeSort'] ?? '') === 'popular'
        && count((array)($popular['visible'] ?? [])) === $catalogCount
        && empty($popular['noteVisible'])
        && empty($popular['isMine'])
        && glb_plays_sorted($popular),
        json_encode(['active' => $popular['activeSort'] ?? '', 'sichtbar' => count((array)($popular['visible'] ?? []))], JSON_UNESCAPED_UNICODE));

    echo "\nSchmaler Bildschirm (320 px)\n";
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 720, 'deviceScaleFactor' => 1, 'mobile' => true,
    ]);
    $cdp->navigate($baseUrl . '/games.php', '/games.php');
    glb_check('Spiele-Bibliothek lädt bei 320 px', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && document.querySelectorAll("#games-grid .game-slot").length > 0; })()',
        15,
        'games.php bei 320 px'
    ));
    usleep(200000);
    $mobile = glb_state($cdp);
    $buttonsFit = count((array)($mobile['buttons'] ?? [])) === 3;
    foreach ((array)($mobile['buttons'] ?? []) as $btn) {
        if ((int)($btn['left'] ?? -1) < 0 || (int)($btn['right'] ?? 9999) > 321 || (int)($btn['height'] ?? 0) < 44) $buttonsFit = false;
    }
    glb_check('Drei Sortierknöpfe passen bei 320 px ohne Überlauf und sind 44 px hoch',
        $buttonsFit
        && (int)($mobile['sortBar']['scrollWidth'] ?? 9999) <= (int)($mobile['sortBar']['clientWidth'] ?? 0) + 1
        && (int)($mobile['scrollWidth'] ?? 9999) <= 321,
        json_encode(['buttons' => $mobile['buttons'] ?? [], 'sortBar' => $mobile['sortBar'] ?? null, 'scrollWidth' => $mobile['scrollWidth'] ?? null], JSON_UNESCAPED_UNICODE));
    glb_click_sort($cdp, 'mine');
    usleep(150000);
    $mobileMine = glb_state($cdp);
    $cardsFit = true;
    foreach ((array)($mobileMine['slots'] ?? []) as $slot) {
        if (empty($slot['hidden']) && ((int)($slot['left'] ?? -1) < -1 || (int)($slot['right'] ?? 9999) > 321)) $cardsFit = false;
    }
    glb_check('„Meine Spiele“ passt bei 320 px ohne waagerechten Überlauf',
        ($mobileMine['visible'] ?? []) === $expectedMineOrder
        && !empty($mobileMine['noteVisible'])
        && $cardsFit
        && (int)($mobileMine['scrollWidth'] ?? 9999) <= 321,
        json_encode(['sichtbar' => $mobileMine['visible'] ?? [], 'scrollWidth' => $mobileMine['scrollWidth'] ?? null, 'cardsFit' => $cardsFit], JSON_UNESCAPED_UNICODE));

    echo "\nKonto ohne eigene Runden und ohne Pin\n";
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 1100, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    dbq('DELETE FROM game_scores WHERE user_id = ?', [$userId]);
    dbq('DELETE FROM user_showcase WHERE user_id = ?', [$userId]);
    dbq('DELETE FROM user_cosmetic_equipment WHERE user_id = ?', [$userId]);
    dbq('DELETE FROM user_entitlements WHERE user_id = ?', [$userId]);
    $cdp->navigate($baseUrl . '/games.php', '/games.php');
    glb_check('Spiele-Bibliothek lädt für das Konto ohne Runden', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && location.pathname === "/games.php" && document.querySelectorAll("#games-grid .game-slot").length > 0; })()',
        15,
        'games.php ohne Runden'
    ));
    usleep(200000);
    glb_click_sort($cdp, 'mine');
    usleep(150000);
    $none = glb_state($cdp);
    glb_check('Ohne eigene Runden und Pin erscheint der Hinweis „Noch keine Lieblingsspiele“ mit Zähler 0',
        count((array)($none['visible'] ?? [])) === 0
        && count((array)($none['hidden'] ?? [])) === $catalogCount
        && !empty($none['emptyVisible'])
        && ($none['emptyText'] ?? '') === 'Noch keine Lieblingsspiele: Spiele ein Spiel mindestens 2-mal, dann erscheint es hier.'
        && (string)($none['chips']['all']['text'] ?? '') === '0'
        && count(array_filter((array)($none['slots'] ?? []), static fn(array $s): bool => !empty($s['badgeVisible']))) === 0
        && !empty($none['noteVisible']),
        json_encode(['leer' => $none['emptyVisible'] ?? null, 'text' => $none['emptyText'] ?? '', 'alle' => $none['chips']['all'] ?? null], JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) {
    glb_check('Spiele-Bibliothek-Browser-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    if ($cdp instanceof ChromeCdp) $cdp->close();
    if ($profile !== '') chrome_test_stop($proc, $profile, $log);
    if ($userId > 0) {
        try {
            dbq('DELETE FROM users WHERE id = ?', [$userId]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Spiele-Bibliothek-Browser-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Spiele-Bibliothek-Browser-Prüfungen fehlgeschlagen.\n");
exit($failures === 0 ? 0 : 1);
