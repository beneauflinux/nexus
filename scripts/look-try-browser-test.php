<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Stack-Anprobe im Browser
 * ============================================================================
 * Prüft mit einem echten Chrome (headless, CDP) und einem angemeldeten
 * Testkonto die Anprobe im Looks-Tab von Stack Tower:
 *   - Canvas wird mit dem angelegten Wald-Set gezeichnet, Status „Gut lesbar“.
 *   - Schmaler Viewport (Mobile-CSS bis 560 px): kein Seiten-Überlauf, der
 *     Anker landet direkt unter der Kopfzeile, Auswahlfelder sind 44 px hoch
 *     und der Statustext steht unter dem Badge über die volle Breite.
 *   - Himmel-Auswahl wechselt live auf Polarhimmel: Warnung „Kontrast gering“
 *     mit Hinweis auf alle 46 Blockfarben, Canvas und Adresse ändern sich.
 *   - „Anprobe“ auf einer Block-Karte übernimmt den Block-Look, behält aber den
 *     aktuell gewählten Himmel; die Seite wird nicht neu geladen, und der
 *     Tastaturfokus springt in die Anprobe.
 *   - „Anprobe“ auf einer Himmel-Karte behält den aktuellen Block-Look.
 *   - „Anprobe“ auf einer Set-Karte setzt beide Teile und warnt beim Eis-Set.
 *   - Auswahl „Standard“ beider Slots hebt die Warnung auf.
 *   - Ein direkter Aufruf mit GET-Parametern liefert dieselbe Auswahl samt
 *     Warnung (Server-Fallback auch ohne Skript).
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/look-try-browser-test.php http://127.0.0.1:8080
 *
 * Ohne Chrome wird der Test übersprungen (Exit 0). In der CI verlangt
 * SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/look-try-browser-test.php');

$checks = 0;
$failures = 0;

function lt_check(string $label, bool $ok, string $detail = ''): void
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

function lt_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

/** Liest den Zustand der Anprobe aus der Seite, inklusive Canvas-Prüfsumme. */
function lt_state(ChromeCdp $cdp): array
{
    $raw = $cdp->evaluate(
        '(function () {'
        . ' var root = document.querySelector("[data-look-preview]");'
        . ' if (!root) return { missing: true };'
        . ' var canvas = root.querySelector("canvas");'
        . ' var blocks = root.querySelector("[data-try-blocks]");'
        . ' var sky = root.querySelector("[data-try-sky]");'
        . ' var status = root.querySelector("[data-try-status]");'
        . ' var badge = status ? status.querySelector("[data-try-badge]") : null;'
        . ' var text = status ? status.querySelector("[data-try-text]") : null;'
        . ' var hash = 0, colors = 0;'
        . ' if (canvas && canvas.getContext) {'
        . '   var data = canvas.getContext("2d").getImageData(0, 0, canvas.width, canvas.height).data;'
        . '   var seen = {};'
        . '   for (var i = 0; i < data.length; i += 4 * 997) {'
        . '     var key = data[i] + "," + data[i + 1] + "," + data[i + 2];'
        . '     if (!seen[key]) { seen[key] = 1; colors++; }'
        . '     hash = (hash * 31 + data[i] * 3 + data[i + 1] * 5 + data[i + 2] * 7) % 1000000007;'
        . '   }'
        . ' }'
        . ' return {'
        . '   ready: root.getAttribute("data-look-preview-ready") === "1",'
        . '   blocks: blocks ? blocks.value : null,'
        . '   sky: sky ? sky.value : null,'
        . '   statusOk: !!(status && status.classList.contains("is-ok")),'
        . '   statusWarn: !!(status && status.classList.contains("is-warn")),'
        . '   badge: badge ? badge.textContent.trim() : "",'
        . '   text: text ? text.textContent.trim() : "",'
        . '   role: status ? status.getAttribute("role") : "",'
        . '   live: status ? status.getAttribute("aria-live") : "",'
        . '   label: canvas ? canvas.getAttribute("aria-label") : "",'
        . '   canvasRole: canvas ? canvas.getAttribute("role") : "",'
        . '   colors: colors, hash: hash,'
        . '   search: location.search, path: location.pathname,'
        . '   labels: !!document.querySelector("label[for=\\"look-try-blocks\\"]")'
        . '     && !!document.querySelector("label[for=\\"look-try-sky\\"]"),'
        . '   activeId: document.activeElement && document.activeElement.id ? document.activeElement.id : ""'
        . ' };'
        . '})()'
    );
    $state = is_array($raw) ? $raw : [];
    return $state;
}

/** Wartet, bis die Anprobe gestartet und der erwartete Zustand da ist. */
function lt_wait(ChromeCdp $cdp, string $expression, string $label): bool
{
    return chrome_test_wait($cdp, $expression, 15, $label);
}

/** Setzt beide Auswahlfelder und löst das Änderungsereignis aus. */
function lt_apply(ChromeCdp $cdp, string $blocks, string $sky): void
{
    $cdp->evaluate(
        '(function () {'
        . ' var root = document.querySelector("[data-look-preview]");'
        . ' var b = root.querySelector("[data-try-blocks]");'
        . ' var s = root.querySelector("[data-try-sky]");'
        . ' b.value = ' . json_encode($blocks) . '; b.dispatchEvent(new Event("change", { bubbles: true }));'
        . ' s.value = ' . json_encode($sky) . '; s.dispatchEvent(new Event("change", { bubbles: true }));'
        . ' return "ok";'
        . '})()'
    );
}

/** Klickt den „Anprobe“-Link einer Karte. */
function lt_click_link(ChromeCdp $cdp, string $cardId): string
{
    $result = $cdp->evaluate(
        '(function () {'
        . ' var card = document.getElementById(' . json_encode($cardId) . ');'
        . ' var link = card ? card.querySelector("a[data-try-slot]") : null;'
        . ' if (!link) return "kein Link";'
        . ' link.click();'
        . ' return "ok";'
        . '})()'
    );
    return is_string($result) ? $result : '';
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
            lt_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
        } else {
            lt_skip('Look-Anprobe-Browser-Test', 'kein Chrome/Chromium gefunden');
        }
        echo "\n" . ($failures === 0 ? "Optionaler Browser-Test übersprungen.\n" : "Browser-Test fehlgeschlagen.\n");
        exit($failures === 0 ? 0 : 1);
    }

    $suffix = bin2hex(random_bytes(4));
    $username = 'look_try_' . $suffix;
    $password = 'LookTry123!';
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash($password, PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, ?, ?, ?)',
        [$userId, 10000, xp_for_level(30), 30]
    );
    $bought = store_buy_set(db_row('SELECT * FROM users WHERE id = ?', [$userId]), 'set_stack_forest');
    lt_check('Testkonto kauft und trägt das Wald-Set', !empty($bought['ok']), (string)($bought['error'] ?? ''));

    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_look_try_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_look_try.log';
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
    lt_check('Login-Formular ist bedienbar', $login === 'ok', (string)$login);
    lt_check('Browser ist als Testkonto angemeldet', chrome_test_wait(
        $cdp,
        '(function(){ return String(location.pathname) !== "/login.php" && !!(window.Platform && Platform.user); })()',
        15,
        'Login'
    ));

    echo "\nAnprobe: Start mit angelegtem Wald-Set\n";
    $cdp->navigate($baseUrl . '/shop.php?tab=looks&game=stack#anprobe', '/shop.php');
    lt_check('Anprobe startet und zeichnet den Canvas', lt_wait(
        $cdp,
        '(function () {'
        . ' var root = document.querySelector("[data-look-preview]");'
        . ' if (!root || root.getAttribute("data-look-preview-ready") !== "1") return false;'
        . ' var canvas = root.querySelector("canvas");'
        . ' if (!canvas || !canvas.getContext) return false;'
        . ' var data = canvas.getContext("2d").getImageData(0, 0, canvas.width, canvas.height).data;'
        . ' var seen = {}, colors = 0;'
        . ' for (var i = 0; i < data.length; i += 4 * 397) {'
        . '   var key = data[i] + "," + data[i + 1] + "," + data[i + 2];'
        . '   if (!seen[key]) { seen[key] = 1; colors++; }'
        . ' }'
        . ' return colors >= 8;'
        . '})()',
        'Anprobe-Canvas'
    ));
    $initial = lt_state($cdp);
    lt_check('Startzustand zeigt Wald-Blöcke mit Waldhimmel',
        ($initial['ready'] ?? false) === true
        && ($initial['blocks'] ?? '') === 'stack_blocks_forest'
        && ($initial['sky'] ?? '') === 'stack_sky_forest'
        && ($initial['label'] ?? '') === 'Anprobe: Wald-Blöcke mit Waldhimmel',
        json_encode($initial));
    lt_check('Startzustand meldet „Gut lesbar“ ohne Warnung',
        ($initial['statusOk'] ?? false) === true && ($initial['statusWarn'] ?? true) === false
        && ($initial['badge'] ?? '') === 'Gut lesbar'
        && str_contains((string)($initial['text'] ?? ''), 'heben sich klar ab')
        && ($initial['role'] ?? '') === 'status' && ($initial['live'] ?? '') === 'polite'
        && ($initial['canvasRole'] ?? '') === 'img' && ($initial['labels'] ?? false) === true
        && !str_contains((string)($initial['search'] ?? ''), 'try_blocks'),
        json_encode($initial));
    // Der Anker scrollt weich; erst im Endband (20 px unter der Kopfzeile) messen.
    chrome_test_wait(
        $cdp,
        '(function () { var r = document.querySelector("#anprobe"), h = document.querySelector("header"); if (!r) return false;'
        . ' var gap = r.getBoundingClientRect().top - (h ? h.getBoundingClientRect().bottom : 0);'
        . ' return Math.abs(gap - 20) <= 3; })()',
        5,
        'Ankerposition'
    );
    $narrow = $cdp->evaluate(
        '(function () {'
        . ' var de = document.documentElement;'
        . ' var root = document.querySelector("[data-look-preview]");'
        . ' var header = document.querySelector("header");'
        . ' if (!root) return null;'
        . ' var status = root.querySelector("[data-try-status]");'
        . ' var badge = status ? status.querySelector(".look-try-badge") : null;'
        . ' var text = status ? status.querySelector(".look-try-text") : null;'
        . ' var select = root.querySelector("[data-try-blocks]");'
        . ' var canvas = root.querySelector("canvas");'
        . ' if (!status || !badge || !text || !select || !canvas) return null;'
        . ' var b = badge.getBoundingClientRect(), t = text.getBoundingClientRect();'
        . ' var rr = root.getBoundingClientRect(), sr = status.getBoundingClientRect();'
        . ' var sel = select.getBoundingClientRect(), cr = canvas.getBoundingClientRect();'
        . ' var hb = header ? header.getBoundingClientRect().bottom : 0;'
        . ' return {'
        . '   vw: window.innerWidth, overflowX: de.scrollWidth - de.clientWidth,'
        . '   anprobeTop: Math.round(rr.top), headerBottom: Math.round(hb),'
        . '   inside: rr.left >= -0.5 && rr.right <= window.innerWidth + 0.5,'
        . '   canvasInside: cr.left >= rr.left - 0.5 && cr.right <= rr.right + 0.5,'
        . '   canvasRatio: Math.round((cr.width / cr.height) * 100) / 100,'
        . '   selectHeight: Math.round(sel.height), selectInside: sel.left >= rr.left - 0.5 && sel.right <= rr.right + 0.5,'
        . '   stacked: t.top >= b.bottom - 0.5 && Math.abs(t.left - b.left) < 1.5,'
        . '   fullWidthText: t.width >= sr.width - 30'
        . ' };'
        . '})()'
    );
    lt_check('Schmaler Viewport: kein Seiten-Überlauf, Anker direkt unter der Kopfzeile',
        is_array($narrow) && ($narrow['vw'] ?? 0) <= 560 && ($narrow['overflowX'] ?? -1) === 0
        && ($narrow['inside'] ?? false) === true && ($narrow['canvasInside'] ?? false) === true
        && abs((float)($narrow['canvasRatio'] ?? 0) - 0.56) < 0.02
        && ($narrow['selectInside'] ?? false) === true && ($narrow['selectHeight'] ?? 0) >= 44
        && abs(($narrow['anprobeTop'] ?? 0) - ($narrow['headerBottom'] ?? 0) - 20) <= 3,
        json_encode($narrow));
    lt_check('Schmaler Viewport: Statustext steht unter dem Badge und nutzt die Breite',
        is_array($narrow) && ($narrow['stacked'] ?? false) === true
        && ($narrow['fullWidthText'] ?? false) === true,
        json_encode($narrow));

    echo "\nAnprobe: Auswahl wechseln\n";
    lt_apply($cdp, 'stack_blocks_boss', 'stack_sky_ice');
    $warned = lt_state($cdp);
    lt_check('Boss-Blöcke mit Polarhimmel zeigen die Warnung',
        ($warned['blocks'] ?? '') === 'stack_blocks_boss' && ($warned['sky'] ?? '') === 'stack_sky_ice'
        && ($warned['statusWarn'] ?? false) === true && ($warned['statusOk'] ?? true) === false
        && ($warned['badge'] ?? '') === 'Kontrast gering'
        && str_contains((string)($warned['text'] ?? ''), 'zu nah am Himmel')
        && str_contains((string)($warned['text'] ?? ''), 'alle 46')
        && str_contains((string)($warned['text'] ?? ''), 'nur einen Ausschnitt')
        && ($warned['label'] ?? '') === 'Anprobe: Boss-Blöcke mit Polarhimmel',
        json_encode($warned));
    lt_check('Auswahl und Warnung landen in der Adresse',
        str_contains((string)($warned['search'] ?? ''), 'try_blocks=stack_blocks_boss')
        && str_contains((string)($warned['search'] ?? ''), 'try_sky=stack_sky_ice'),
        (string)($warned['search'] ?? ''));
    lt_check('Canvas zeichnet die neue Kombination', ($warned['hash'] ?? 0) !== ($initial['hash'] ?? 0));

    echo "\nAnprobe: Links auf Karten und Sets\n";
    lt_check('Block-Karte bietet einen Anprobe-Link', lt_click_link($cdp, 'item-stack_blocks_neon') === 'ok');
    lt_check('Block-Karte wechselt den Block-Look ohne Neuladen', lt_wait(
        $cdp,
        '(function () {'
        . ' var root = document.querySelector("[data-look-preview]");'
        . ' return !!root && root.querySelector("[data-try-blocks]").value === "stack_blocks_neon";'
        . '})()',
        'Block-Karte'
    ));
    $neon = lt_state($cdp);
    lt_check('Block-Karte behält den aktuell gewählten Himmel und hebt die Warnung auf',
        ($neon['path'] ?? '') === '/shop.php'
        && ($neon['blocks'] ?? '') === 'stack_blocks_neon' && ($neon['sky'] ?? '') === 'stack_sky_ice'
        && ($neon['statusOk'] ?? false) === true && ($neon['statusWarn'] ?? true) === false
        && ($neon['badge'] ?? '') === 'Gut lesbar'
        && ($neon['label'] ?? '') === 'Anprobe: Neon-Blöcke mit Polarhimmel'
        && str_contains((string)($neon['search'] ?? ''), 'try_blocks=stack_blocks_neon')
        && str_contains((string)($neon['search'] ?? ''), 'try_sky=stack_sky_ice')
        && ($neon['hash'] ?? 0) !== ($warned['hash'] ?? 0),
        json_encode($neon));
    lt_check('Fokus springt nach dem Karten-Klick in die Anprobe',
        ($neon['activeId'] ?? '') === 'look-try-title', (string)($neon['activeId'] ?? ''));

    lt_check('Set-Karte bietet einen Anprobe-Link', lt_click_link($cdp, 'set-set_stack_ice') === 'ok');
    lt_check('Eis-Set setzt Block- und Himmel-Look', lt_wait(
        $cdp,
        '(function () {'
        . ' var root = document.querySelector("[data-look-preview]");'
        . ' return !!root && root.querySelector("[data-try-blocks]").value === "stack_blocks_ice"'
        . '   && root.querySelector("[data-try-sky]").value === "stack_sky_ice";'
        . '})()',
        'Eis-Set'
    ));
    $iceSet = lt_state($cdp);
    lt_check('Eis-Set zeigt die Kontrastwarnung für Eis/Polar',
        ($iceSet['statusWarn'] ?? false) === true && ($iceSet['badge'] ?? '') === 'Kontrast gering'
        && str_contains((string)($iceSet['text'] ?? ''), 'nur einen Ausschnitt')
        && ($iceSet['label'] ?? '') === 'Anprobe: Eis-Blöcke mit Polarhimmel'
        && str_contains((string)($iceSet['search'] ?? ''), 'try_sky=stack_sky_ice')
        && ($iceSet['hash'] ?? 0) !== ($neon['hash'] ?? 0),
        json_encode($iceSet));

    lt_check('Himmel-Karte bietet einen Anprobe-Link', lt_click_link($cdp, 'item-stack_sky_sunset') === 'ok');
    lt_check('Himmel-Karte wechselt nur den Himmel', lt_wait(
        $cdp,
        '(function () { var s = document.querySelector("[data-try-sky]"); return !!s && s.value === "stack_sky_sunset"; })()',
        'Himmel-Karte'
    ));
    $skyCard = lt_state($cdp);
    lt_check('Himmel-Karte behält den aktuellen Block-Look',
        ($skyCard['blocks'] ?? '') === 'stack_blocks_ice' && ($skyCard['sky'] ?? '') === 'stack_sky_sunset'
        && ($skyCard['statusOk'] ?? false) === true && ($skyCard['badge'] ?? '') === 'Gut lesbar'
        && ($skyCard['label'] ?? '') === 'Anprobe: Eis-Blöcke mit Abendhimmel'
        && str_contains((string)($skyCard['search'] ?? ''), 'try_sky=stack_sky_sunset'),
        json_encode($skyCard));

    echo "\nAnprobe: Standard und direkter Aufruf\n";
    lt_apply($cdp, '', '');
    $standard = lt_state($cdp);
    lt_check('Standard in beiden Slots ist „Gut lesbar“',
        ($standard['blocks'] ?? 'x') === '' && ($standard['sky'] ?? 'x') === ''
        && ($standard['statusOk'] ?? false) === true && ($standard['badge'] ?? '') === 'Gut lesbar'
        && ($standard['label'] ?? '') === 'Anprobe: Standard-Blöcke mit Standard-Himmel'
        && str_contains((string)($standard['search'] ?? ''), 'try_blocks=')
        && str_contains((string)($standard['search'] ?? ''), 'try_sky='),
        json_encode($standard));

    $cdp->navigate(
        $baseUrl . '/shop.php?tab=looks&game=stack&try_blocks=stack_blocks_phoenix&try_sky=stack_sky_sunset#anprobe',
        '/shop.php'
    );
    lt_check('Direkter Aufruf mit GET-Parametern startet die Anprobe', lt_wait(
        $cdp,
        '(function () { var r = document.querySelector("[data-look-preview]");'
        . ' return !!r && r.getAttribute("data-look-preview-ready") === "1"; })()',
        'GET-Anprobe'
    ));
    $direct = lt_state($cdp);
    lt_check('Direkter Aufruf zeigt Phönix/Abend samt Warnung',
        ($direct['blocks'] ?? '') === 'stack_blocks_phoenix' && ($direct['sky'] ?? '') === 'stack_sky_sunset'
        && ($direct['statusWarn'] ?? false) === true && ($direct['badge'] ?? '') === 'Kontrast gering'
        && ($direct['label'] ?? '') === 'Anprobe: Phönix-Blöcke mit Abendhimmel'
        && ($direct['colors'] ?? 0) >= 8,
        json_encode($direct));
} catch (Throwable $e) {
    lt_check('Look-Anprobe-Browser-Test ohne Ausnahme', false, $e->getMessage());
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
    ? "Alle {$checks} Look-Anprobe-Browser-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Look-Anprobe-Browser-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
