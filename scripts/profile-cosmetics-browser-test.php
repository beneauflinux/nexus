<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Hochlevel-Profilkosmetik im Browser
 * ============================================================================
 * Prüft mit echtem Chrome (headless, CDP) an einem Testkonto mit dem
 * Märchenwald-Set:
 *   - Theme-Hintergrund, Overlay und Deko-Ebenen werden geladen und gerendert,
 *   - die Deko liegt hinter dem Profilkopf, hat aria-hidden und ignoriert
 *     Klicks (pointer-events: none),
 *   - 3D-Rahmen, Avatarfarbe und Namenseffekt sind aktiv,
 *   - der Bildausfall-Fallback (Verlauf + Flächenfarbe) bleibt erhalten,
 *   - bei 320 px Breite läuft nichts horizontal über,
 *   - prefers-reduced-motion und .reduce-motion stoppen die Animationen,
 *   - Profil-Editor und Shop zeigen Profil-Deko, neue Themes und die drei
 *     Hochlevel-Sets und laden cosmetics.css.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/profile-cosmetics-browser-test.php http://127.0.0.1:8080
 *
 * Ohne Chrome wird der Test übersprungen (Exit 0). In der CI verlangt
 * SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/profile-cosmetics-browser-test.php');

$checks = 0;
$failures = 0;

function pb_check(string $label, bool $ok, string $detail = ''): void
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

function pb_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

function pb_reload(ChromeCdp $cdp): bool
{
    try {
        $cdp->evaluate('window.__pbReload = true;');
        $cdp->call('Page.reload', ['ignoreCache' => true]);
    } catch (Throwable $e) {
        // Der Kontext kann schon während reload wechseln.
    }
    return chrome_test_wait(
        $cdp,
        '(document.readyState === "complete" && window.__pbReload !== true)',
        15,
        'Neuladen'
    );
}

/** Liest den sichtbaren Kosmetik-Zustand des Profils. */
function pb_profile_state(ChromeCdp $cdp): array
{
    $script = '(function () {'
        . ' var view = document.querySelector(".profile-view");'
        . ' var card = document.querySelector(".profile-card");'
        . ' var head = card ? card.querySelector(".profile-head") : null;'
        . ' var decor = card ? card.querySelector(".profile-decor") : null;'
        . ' var mid = decor ? decor.querySelector(".pd-mid") : null;'
        . ' var front = decor ? decor.querySelector(".pd-front") : null;'
        . ' var scrim = decor ? decor.querySelector(".pd-scrim") : null;'
        . ' var avatar = card ? card.querySelector(".avatar") : null;'
        . ' var name = card ? card.querySelector(".profile-head h1 span[class^=\\"name-effect\\"]") : null;'
        . ' var h1 = card ? card.querySelector(".profile-head h1") : null;'
        . ' var cs = function (el, pseudo) { return el ? getComputedStyle(el, pseudo || null) : null; };'
        . ' var links = Array.prototype.map.call(document.querySelectorAll("link[rel=stylesheet]"), function (l) { return l.getAttribute("href") || ""; });'
        . ' var resources = performance.getEntriesByType("resource").map(function (r) { return r.name; });'
        . ' var rect = function (el) { if (!el) return null; var r = el.getBoundingClientRect(); return { left: r.left, right: r.right, top: r.top, bottom: r.bottom, width: r.width, height: r.height }; };'
        . ' var cardRect = card ? card.getBoundingClientRect() : null;'
        . ' var hit = null;'
        . ' if (decor && cardRect && cardRect.width > 0) hit = document.elementFromPoint(cardRect.right - 24, cardRect.top + cardRect.height / 2);'
        . ' return {'
        . '   path: location.pathname,'
        . '   viewClass: view ? view.className : "",'
        . '   decorClass: decor ? decor.className : "",'
        . '   ariaHidden: decor ? decor.getAttribute("aria-hidden") : null,'
        . '   decorPointer: cs(decor) ? cs(decor).pointerEvents : null,'
        . '   decorPos: cs(decor) ? cs(decor).position : null,'
        . '   decorZ: cs(decor) ? cs(decor).zIndex : null,'
        . '   headPos: cs(head) ? cs(head).position : null,'
        . '   headZ: cs(head) ? cs(head).zIndex : null,'
        . '   midBg: cs(mid) ? cs(mid).backgroundImage : "",'
        . '   frontBg: cs(front) ? cs(front).backgroundImage : "",'
        . '   midAnim: cs(mid) ? cs(mid).animationName : "",'
        . '   frontAnim: cs(front) ? cs(front).animationName : "",'
        . '   scrimBg: cs(scrim) ? cs(scrim).backgroundImage : "",'
        . '   cardBg: cs(card) ? cs(card).backgroundImage : "",'
        . '   cardBgColor: cs(card) ? cs(card).backgroundColor : "",'
        . '   cardOverflow: cs(card) ? cs(card).overflow : "",'
        . '   cardPos: cs(card) ? cs(card).position : "",'
        . '   cardBeforeBg: cs(card, "::before") ? cs(card, "::before").backgroundImage : "",'
        . '   cardBeforeAnim: cs(card, "::before") ? cs(card, "::before").animationName : "",'
        . '   avatarClass: avatar ? avatar.className : "",'
        . '   nameClip: name ? (cs(name).webkitBackgroundClip || cs(name).backgroundClip) : "",'
        . '   nameBg: name ? cs(name).backgroundImage : "",'
        . '   nameAnim: name ? cs(name).animationName : "",'
        . '   cssLinks: links.filter(function (h) { return h.indexOf("cosmetics.css") !== -1; }),'
        . '   resources: resources.filter(function (u) { return u.indexOf("/assets/img/cosmetics/") !== -1; }),'
        . '   scrollWidth: document.documentElement.scrollWidth,'
        . '   innerWidth: window.innerWidth,'
        . '   cardRect: rect(card),'
        . '   decorRect: rect(decor),'
        . '   decorVisual: (function () { if (!decor) return null; var d = decor.getBoundingClientRect(); return { position: cs(decor).position, overflow: cs(decor).overflow, width: d.width, height: d.height }; })(),'
        . '   h1Rect: rect(h1),'
        . '   hitDecor: !!(hit && hit.closest && hit.closest(".profile-decor")),'
        . '   hitTag: hit ? hit.tagName : null'
        . ' };'
        . '})()';
    $state = $cdp->evaluate($script);
    return is_array($state) ? $state : [];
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
            pb_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
        } else {
            pb_skip('Profil-Kosmetik-Browser-Test', 'kein Chrome/Chromium gefunden');
        }
        echo "\n" . ($failures === 0 ? "Optionaler Browser-Test übersprungen.\n" : "Browser-Test fehlgeschlagen.\n");
        exit($failures === 0 ? 0 : 1);
    }

    $suffix = bin2hex(random_bytes(4));
    $username = 'fable_' . $suffix;
    $password = 'FableBrowser123!';
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash($password, PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, ?, ?, ?)',
        [$userId, 20000, xp_for_level(50), 50]);

    $buy = store_buy_set(db_row('SELECT * FROM users WHERE id = ?', [$userId]), 'set_fable');
    pb_check('Testkonto kauft das Märchenwald-Set', !empty($buy['ok']), (string)($buy['error'] ?? ''));

    // Trophäen-Vitrine: drei freigeschaltete Erfolge in der Vitrine, ein vierter für die Auswahl.
    $trophyPickRows = dbq('SELECT id, name, description, icon FROM achievements ORDER BY sort_order, id LIMIT 2')->fetchAll();
    $trophyLongRow = null;
    if (count($trophyPickRows) === 2) {
        $trophyLongRow = db_row(
            'SELECT id, name, description, icon FROM achievements WHERE id NOT IN (?, ?) ORDER BY CHAR_LENGTH(name) DESC, id LIMIT 1',
            [(int)$trophyPickRows[0]['id'], (int)$trophyPickRows[1]['id']]
        );
    }
    if (count($trophyPickRows) === 2 && $trophyLongRow) $trophyPickRows[] = $trophyLongRow;
    $trophyExpectedNames = array_map(static fn(array $row): string => (string)$row['name'], $trophyPickRows);
    if (count($trophyPickRows) === 3) {
        foreach ($trophyPickRows as $trophyPos => $trophyRow) {
            dbq(
                'INSERT IGNORE INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW())',
                [$userId, (int)$trophyRow['id']]
            );
            dbq(
                'INSERT INTO user_trophy_showcase (user_id, achievement_id, position) VALUES (?, ?, ?)',
                [$userId, (int)$trophyRow['id'], $trophyPos + 1]
            );
        }
    }
    $trophyPickIds = array_map(static fn(array $row): int => (int)$row['id'], $trophyPickRows);
    $trophyPickNames = array_map(static fn(array $row): string => (string)$row['name'], $trophyPickRows);
    $trophyPickDescs = array_map(static fn(array $row): string => (string)$row['description'], $trophyPickRows);
    $trophyPickIcons = array_map(static fn(array $row): string => (string)$row['icon'], $trophyPickRows);
    $trophyExtraRow = count($trophyPickRows) === 3
        ? db_row(
            'SELECT id, name, description, icon FROM achievements WHERE id NOT IN (?, ?, ?) ORDER BY sort_order, id LIMIT 1',
            $trophyPickIds
        )
        : null;
    $trophyExtraId = (int)($trophyExtraRow['id'] ?? 0);
    $trophyExtraName = (string)($trophyExtraRow['name'] ?? '');
    $trophyExtraDesc = (string)($trophyExtraRow['description'] ?? '');
    $trophyExtraIcon = (string)($trophyExtraRow['icon'] ?? '');
    if ($trophyExtraRow) {
        dbq(
            'INSERT IGNORE INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW())',
            [$userId, $trophyExtraId]
        );
    }
    $rarityStatsNow = achievement_rarity_stats();
    $trophyRarityTexts = array_map(
        static fn(int $id): string => achievement_rarity($id, $rarityStatsNow)['text'],
        $trophyPickIds
    );
    $trophyRareCount = count(array_filter(
        $trophyPickIds,
        static fn(int $id): bool => achievement_rarity($id, $rarityStatsNow)['rare']
    ));
    $trophyExtraRarity = achievement_rarity($trophyExtraId, $rarityStatsNow);
    pb_check('Testkonto hat vier freigeschaltete Erfolge, drei davon in der Vitrine',
        count($trophyPickRows) === 3
        && $trophyExtraId > 0
        && (int)db_val('SELECT COUNT(*) FROM user_trophy_showcase WHERE user_id = ?', [$userId]) === 3
        && (int)db_val('SELECT COUNT(*) FROM user_achievements WHERE user_id = ?', [$userId]) === 4);

    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_profile_cosmetics_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_profile_cosmetics.log';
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
        . ' p.value = ' . json_encode($password) . ';'
        . ' i.form.submit(); return "ok";'
        . '})()'
    );
    pb_check('Login-Formular ist bedienbar', $login === 'ok', (string)$login);
    pb_check('Browser ist als Testkonto angemeldet', chrome_test_wait(
        $cdp,
        '(function () { return String(location.pathname) !== "/login.php" && !!(window.Platform && Platform.user); })()',
        15,
        'Login'
    ));

    echo "Profil bei Desktop-Breite\n";
    $cdp->navigate($baseUrl . '/profile.php', '/profile.php');
    chrome_test_wait(
        $cdp,
        '(function () { var d = document.querySelector(".profile-decor .pd-front"); return document.readyState === "complete" && !!d; })()',
        15,
        'Profil geladen'
    );
    usleep(400000);
    $desktop = pb_profile_state($cdp);
    $desktopDetail = json_encode($desktop, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    pb_check('Profil trägt Theme-, Deko- und Namenseffekt-Klassen',
        str_contains((string)$desktop['viewClass'], 'theme-fable')
        && str_contains((string)$desktop['decorClass'], 'decor-fable')
        && str_contains((string)$desktop['avatarClass'], 'c14')
        && str_contains((string)$desktop['avatarClass'], 'frame-fable')
        && str_contains((string)$desktop['nameBg'], 'linear-gradient'),
        $desktopDetail);
    pb_check('Profil-Deko ist für Screenreader ausgeblendet und klickdurchlässig',
        ($desktop['ariaHidden'] ?? null) === 'true'
        && ($desktop['decorPointer'] ?? null) === 'none',
        $desktopDetail);
    pb_check('Profil-Deko liegt hinter dem Profilkopf',
        ($desktop['decorPos'] ?? '') === 'absolute'
        && (int)($desktop['decorZ'] ?? 0) === 2
        && ($desktop['headPos'] ?? '') === 'relative'
        && (int)($desktop['headZ'] ?? 0) === 3
        && ($desktop['hitDecor'] ?? true) === false,
        $desktopDetail);
    pb_check('Deko-Ebenen, Overlay und Theme-Hintergrund werden geladen',
        str_contains((string)$desktop['midBg'], 'decor-mid-640.webp')
        && str_contains((string)$desktop['frontBg'], 'decor-front-640.webp')
        && str_contains((string)$desktop['cardBg'], 'bg-1280.webp')
        && str_contains((string)$desktop['cardBeforeBg'], 'overlay-1280.webp')
        && str_contains((string)$desktop['scrimBg'], 'linear-gradient')
        && ($desktop['resources'] ?? []) !== [],
        $desktopDetail);
    pb_check('cosmetics.css ist auf dem Profil geladen',
        ($desktop['cssLinks'] ?? []) !== [],
        $desktopDetail);
    pb_check('Namenseffekt nutzt Textclip mit Verlauf',
        ($desktop['nameClip'] ?? '') === 'text',
        $desktopDetail);
    pb_check('Profil läuft bei 1100 px nicht horizontal über',
        (int)($desktop['scrollWidth'] ?? 0) <= (int)($desktop['innerWidth'] ?? 0) + 1,
        $desktopDetail);

    $desktopTrophies = $cdp->evaluate(
        '(function () {'
        . ' var section = document.querySelector(".profile-head .profile-trophies");'
        . ' if (!section) return null;'
        . ' var grid = section.querySelector(".trophy-vitrine");'
        . ' var tiles = Array.prototype.slice.call(section.querySelectorAll(".trophy-tile-link"));'
        . ' var names = tiles.map(function (a) { var n = a.querySelector(".trophy-name"); return n ? n.textContent.trim() : ""; });'
        . ' var titles = tiles.map(function (a) { return a.getAttribute("title") || ""; });'
        . ' var hrefs = tiles.map(function (a) { return a.getAttribute("href") || ""; });'
        . ' var emblemSizes = tiles.map(function (a) { var e = a.querySelector(".trophy-emblem"); return e ? parseFloat(getComputedStyle(e).fontSize) : 0; });'
        . ' var first = tiles[0] || null;'
        . ' var hit = null;'
        . ' if (first) { var r = first.getBoundingClientRect(); hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); }'
        . ' var cs = grid ? getComputedStyle(grid) : null;'
        . ' var longTile = tiles.reduce(function (best, a) {'
        . '   var n = a.querySelector(".trophy-name");'
        . '   return n && (!best || n.textContent.length > best.textContent.length) ? n : best;'
        . ' }, null);'
        . ' var kicker = section.querySelector(".profile-trophies-kicker");'
        . ' return {'
        . '   inHead: !!section.closest(".profile-head"),'
        . '   kicker: kicker ? kicker.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   count: tiles.length,'
        . '   names: names,'
        . '   titles: titles,'
        . '   hrefs: hrefs,'
        . '   emblemSizes: emblemSizes,'
        . '   columns: cs ? cs.gridTemplateColumns.trim().split(/\\s+/).length : 0,'
        . '   hitInTrophy: !!(hit && hit.closest && hit.closest(".profile-trophies")),'
        . '   longFits: longTile ? (longTile.scrollWidth <= longTile.clientWidth + 1) : false,'
        . '   rareBadges: section.querySelectorAll(".trophy-rare").length'
        . ' };'
        . '})()'
    );
    $desktopTrophyHrefsOk = count($desktopTrophies['hrefs'] ?? []) === 3;
    foreach (($desktopTrophies['hrefs'] ?? []) as $trophyHrefIndex => $trophyHref) {
        $trophyHrefId = $trophyPickIds[$trophyHrefIndex] ?? 0;
        if (!is_string($trophyHref) || !str_ends_with($trophyHref, 'profile.php?erfolg=' . $trophyHrefId . '#erfolg-' . $trophyHrefId)) {
            $desktopTrophyHrefsOk = false;
        }
    }
    $desktopTrophyTitlesOk = count($desktopTrophies['titles'] ?? []) === 3;
    foreach (($desktopTrophies['titles'] ?? []) as $trophyTitleIndex => $trophyTitle) {
        if (!str_contains((string)$trophyTitle, 'Freigeschaltet am')
            || !str_contains((string)$trophyTitle, $trophyRarityTexts[$trophyTitleIndex] ?? '___')) {
            $desktopTrophyTitlesOk = false;
        }
    }
    pb_check('Trophäen-Vitrine steht groß im Profilkopf',
        is_array($desktopTrophies)
        && !empty($desktopTrophies['inHead'])
        && str_contains((string)($desktopTrophies['kicker'] ?? ''), 'Trophäen-Vitrine')
        && (int)($desktopTrophies['count'] ?? 0) === 3
        && ($desktopTrophies['names'] ?? []) === $trophyExpectedNames
        && count(array_filter(
            (array)($desktopTrophies['emblemSizes'] ?? []),
            static fn($size): bool => (float)$size >= 28.0
        )) === 3
        && $desktopTrophyHrefsOk
        && $desktopTrophyTitlesOk
        && (int)($desktopTrophies['rareBadges'] ?? -1) === $trophyRareCount
        && (int)($desktopTrophies['columns'] ?? 0) === 3
        && !empty($desktopTrophies['hitInTrophy'])
        && !empty($desktopTrophies['longFits']),
        json_encode($desktopTrophies, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $fallback = $cdp->evaluate(
        '(function () {'
        . ' var card = document.querySelector(".profile-card");'
        . ' if (!card) return null;'
        . ' card.style.setProperty("--pt-art", "none");'
        . ' var out = { bg: getComputedStyle(card).backgroundImage, color: getComputedStyle(card).backgroundColor };'
        . ' card.style.removeProperty("--pt-art");'
        . ' return out;'
        . '})()'
    );
    pb_check('Bildausfall-Fallback behält Verlauf und Flächenfarbe',
        is_array($fallback)
        && str_contains((string)($fallback['bg'] ?? ''), 'linear-gradient')
        && ($fallback['color'] ?? '') !== '' && ($fallback['color'] ?? '') !== 'rgba(0, 0, 0, 0)',
        json_encode($fallback));

    pb_check('Deko und Theme animieren bei normaler Bewegung',
        ($desktop['midAnim'] ?? 'none') !== 'none'
        && ($desktop['frontAnim'] ?? 'none') !== 'none'
        && ($desktop['cardBeforeAnim'] ?? 'none') !== 'none',
        $desktopDetail);

    echo "Profil bei 320 px\n";
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    pb_check('Profil lädt bei 320 px neu', pb_reload($cdp));
    usleep(300000);
    $mobile = pb_profile_state($cdp);
    $mobileDetail = json_encode($mobile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    pb_check('Bei 320 px läuft die Seite nicht horizontal über',
        (int)($mobile['innerWidth'] ?? 0) === 320
        && (int)($mobile['scrollWidth'] ?? 999) <= 321,
        $mobileDetail);
    pb_check('Profilkarte und Deko bleiben bei 320 px im Rahmen',
        ($mobile['cardRect']['left'] ?? -1) >= -1
        && ($mobile['cardRect']['right'] ?? 999) <= 321
        && ($mobile['h1Rect']['right'] ?? 999) <= 321
        && ($mobile['decorVisual']['width'] ?? 0) > 0,
        $mobileDetail);
    pb_check('Mobiles Theme nutzt den stärkeren Verlauf',
        str_contains((string)$mobile['cardBg'], 'linear-gradient'),
        $mobileDetail);

    $mobileTrophies = $cdp->evaluate(
        '(function () {'
        . ' var section = document.querySelector(".profile-trophies");'
        . ' if (!section) return null;'
        . ' var grid = section.querySelector(".trophy-vitrine");'
        . ' var tiles = Array.prototype.slice.call(section.querySelectorAll(".trophy-tile"));'
        . ' var rects = tiles.map(function (t) { var r = t.getBoundingClientRect(); return { left: r.left, right: r.right, top: r.top, bottom: r.bottom }; });'
        . ' var links = Array.prototype.slice.call(section.querySelectorAll(".trophy-tile-link"));'
        . ' var names = Array.prototype.slice.call(section.querySelectorAll(".trophy-name"));'
        . ' var cs = grid ? getComputedStyle(grid) : null;'
        . ' return {'
        . '   columns: cs ? cs.gridTemplateColumns.trim().split(/\\s+/).length : 0,'
        . '   rects: rects,'
        . '   stacked: rects.length === 3 && rects[1].top >= rects[0].bottom - 0.5 && rects[2].top >= rects[1].bottom - 0.5,'
        . '   inBounds: rects.length === 3 && rects.every(function (r) { return r.left >= -1 && r.right <= window.innerWidth + 1; }),'
        . '   linksFit: links.every(function (a) { return a.scrollWidth <= a.clientWidth + 1; }),'
        . '   namesFit: names.every(function (n) { return n.scrollWidth <= n.clientWidth + 1 && n.getBoundingClientRect().right <= window.innerWidth + 1; })'
        . ' };'
        . '})()'
    );
    pb_check('Trophäen-Vitrine stapelt sich bei 320 px ohne Überlauf',
        is_array($mobileTrophies)
        && (int)($mobileTrophies['columns'] ?? 0) === 1
        && !empty($mobileTrophies['stacked'])
        && !empty($mobileTrophies['inBounds'])
        && !empty($mobileTrophies['linksFit'])
        && !empty($mobileTrophies['namesFit']),
        json_encode($mobileTrophies, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    echo "Reduzierte Bewegung\n";
    $cdp->call('Emulation.setEmulatedMedia', [
        'features' => [['name' => 'prefers-reduced-motion', 'value' => 'reduce']],
    ]);
    pb_check('Profil lädt mit prefers-reduced-motion neu', pb_reload($cdp));
    usleep(300000);
    $reduced = pb_profile_state($cdp);
    $reducedDetail = json_encode([
        'midAnim' => $reduced['midAnim'] ?? null,
        'frontAnim' => $reduced['frontAnim'] ?? null,
        'cardBeforeAnim' => $reduced['cardBeforeAnim'] ?? null,
        'nameAnim' => $reduced['nameAnim'] ?? null,
    ]);
    pb_check('prefers-reduced-motion stoppt Deko, Theme-Overlay und Namenseffekt',
        ($reduced['midAnim'] ?? '') === 'none'
        && ($reduced['frontAnim'] ?? '') === 'none'
        && ($reduced['cardBeforeAnim'] ?? '') === 'none'
        && ($reduced['nameAnim'] ?? '') === 'none',
        $reducedDetail);

    $cdp->call('Emulation.setEmulatedMedia', ['features' => []]);
    pb_check('Profil lädt mit normaler Bewegung neu', pb_reload($cdp));
    $classReduced = $cdp->evaluate(
        '(function () {'
        . ' document.documentElement.classList.add("reduce-motion");'
        . ' var cs = function (sel, pseudo) { var el = document.querySelector(sel); return el ? getComputedStyle(el, pseudo || null).animationName : "fehlt"; };'
        . ' var out = { mid: cs(".pd-mid"), front: cs(".pd-front"), before: cs(".profile-card", "::before"), name: cs(".profile-head h1 span[class^=\\"name-effect\\"]") };'
        . ' document.documentElement.classList.remove("reduce-motion");'
        . ' return out;'
        . '})()'
    );
    pb_check('.reduce-motion stoppt Deko, Theme-Overlay und Namenseffekt',
        is_array($classReduced)
        && ($classReduced['mid'] ?? '') === 'none'
        && ($classReduced['front'] ?? '') === 'none'
        && ($classReduced['before'] ?? '') === 'none'
        && ($classReduced['name'] ?? '') === 'none',
        json_encode($classReduced));

    echo "Deko ohne Theme und altes Theme mit Deko\n";
    dbq('DELETE FROM user_cosmetic_equipment WHERE user_id = ? AND slot IN ("avatar_frame", "profile_theme", "name_effect")', [$userId]);
    store_clear_cache();
    pb_check('Profil lädt mit Deko ohne Theme neu', pb_reload($cdp));
    usleep(300000);
    $decorOnly = pb_profile_state($cdp);
    $decorOnlyDetail = json_encode($decorOnly, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    pb_check('Deko ohne Theme setzt has-decor auf .profile-view und behält den Fallback',
        str_contains((string)$decorOnly['viewClass'], 'has-decor')
        && !str_contains((string)$decorOnly['viewClass'], 'has-theme')
        && ($decorOnly['cardPos'] ?? '') === 'relative'
        && ($decorOnly['cardOverflow'] ?? '') === 'hidden'
        && (int)($decorOnly['headZ'] ?? 0) === 3
        && (int)($decorOnly['decorZ'] ?? 0) === 2
        && ($decorOnly['hitDecor'] ?? true) === false
        && str_contains((string)$decorOnly['cardBg'], 'radial-gradient(circle at 84% 42%')
        && str_contains((string)$decorOnly['frontBg'], 'decor-front-640.webp'),
        $decorOnlyDetail);

    dbq('INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "theme_roses", "cosmetic", 0, NOW())', [$userId]);
    $oldEquip = store_equip_cosmetic(db_row('SELECT * FROM users WHERE id = ?', [$userId]), 'theme_roses');
    store_clear_cache();
    pb_check('Altes Rosen-Theme lässt sich zusätzlich zur Deko ausrüsten', !empty($oldEquip['ok']), (string)($oldEquip['error'] ?? ''));
    pb_check('Profil lädt mit altem Theme und Deko neu', pb_reload($cdp));
    usleep(300000);
    $oldTheme = pb_profile_state($cdp);
    $oldThemeDetail = json_encode($oldTheme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    pb_check('Altes Theme behält seinen Hintergrund und legt die Deko dahinter',
        str_contains((string)$oldTheme['viewClass'], 'theme-roses')
        && str_contains((string)$oldTheme['viewClass'], 'has-decor')
        && str_contains((string)$oldTheme['cardBg'], 'radial-gradient(circle at 86%')
        && !str_contains((string)$oldTheme['cardBg'], 'circle at 84% 42%')
        && ($oldTheme['cardOverflow'] ?? '') === 'hidden'
        && (int)($oldTheme['headZ'] ?? 0) === 3
        && (int)($oldTheme['decorZ'] ?? 0) === 2
        && ($oldTheme['hitDecor'] ?? true) === false,
        $oldThemeDetail);

    echo "Profil-Editor und Shop\n";
    $cdp->navigate($baseUrl . '/profile.php?edit=1', '/profile.php');
    $editor = $cdp->evaluate(
        '(function () {'
        . ' var sections = Array.prototype.map.call(document.querySelectorAll(".pe-section h4"), function (h) { return h.textContent.replace(/\\s+/g, " ").trim(); });'
        . ' var themePreview = document.querySelector(".pe-preview .theme-preview.theme-fable");'
        . ' return {'
        . '   sections: sections,'
        . '   decorPreview: !!document.querySelector(".decor-preview.decor-fable"),'
        . '   themePreviewBg: themePreview ? getComputedStyle(themePreview).backgroundImage : "",'
        . '   themePreviewLabel: !!(themePreview && themePreview.querySelector(".theme-preview-label")),'
        . '   css: Array.prototype.some.call(document.querySelectorAll("link[rel=stylesheet]"), function (l) { return (l.getAttribute("href") || "").indexOf("cosmetics.css") !== -1; })'
        . ' };'
        . '})()'
    );
    pb_check('Profil-Editor bietet einen Abschnitt Profil-Deko mit Vorschau',
        is_array($editor)
        && in_array('Profil-Deko', array_map(static fn($s) => trim(preg_replace('/\s+/u', ' ', (string)$s)), $editor['sections'] ?? []), true)
        && !empty($editor['decorPreview'])
        && !empty($editor['css']),
        json_encode($editor, JSON_UNESCAPED_UNICODE));
    pb_check('Theme-Vorschau im Editor zeigt das gemalte Thumbnail mit Text-Badge',
        is_array($editor)
        && str_contains((string)($editor['themePreviewBg'] ?? ''), 'thumb-320.webp')
        && str_contains((string)($editor['themePreviewBg'] ?? ''), 'rgba(')
        && !empty($editor['themePreviewLabel']),
        json_encode($editor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $editorTrophies = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' if (!section) return null;'
        . ' var form = document.getElementById("trophy-vitrine-form");'
        . ' var slots = Array.prototype.slice.call(section.querySelectorAll(".pe-trophy-slot"));'
        . ' var slotItems = slots.map(function (li) {'
        . '   var tile = li.querySelector(".pe-trophy-slot-tile");'
        . '   var empty = li.querySelector(".pe-trophy-slot-empty");'
        . '   var icon = tile ? tile.querySelector(".trophy-emblem") : null;'
        . '   var name = tile ? tile.querySelector(".trophy-name") : null;'
        . '   var desc = tile ? tile.querySelector(".pe-trophy-slot-desc") : null;'
        . '   var rarity = tile ? tile.querySelector(".pe-trophy-slot-rarity") : null;'
        . '   var buttons = Array.prototype.map.call(li.querySelectorAll("button"), function (b) {'
        . '     return { text: b.textContent.trim(), disabled: !!b.disabled, action: b.value || "", label: b.getAttribute("aria-label") || "" };'
        . '   });'
        . '   return { empty: !!empty, emptyText: empty ? empty.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '     name: name ? name.textContent.trim() : "", desc: desc ? desc.textContent.trim() : "",'
        . '     icon: icon ? icon.textContent.trim() : "", rarity: rarity ? rarity.textContent.replace(/\\s+/g, " ").trim() : "", buttons: buttons };'
        . ' });'
        . ' var cards = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-card]"));'
        . ' var cardInfo = cards.map(function (c) {'
        . '   var icon = c.querySelector(".ach-icon");'
        . '   var h4 = c.querySelector("h4");'
        . '   var p = c.querySelector("p");'
        . '   var rarity = c.querySelector(".ach-rarity");'
        . '   var add = c.querySelector("[data-trophy-pick=add]");'
        . '   var remove = c.querySelector("[data-trophy-pick=remove]");'
        . '   var badge = c.querySelector("[data-trophy-badge]");'
        . '   return { id: parseInt(c.getAttribute("data-id"), 10), picked: c.classList.contains("is-picked"),'
        . '     icon: icon ? icon.textContent.trim() : "", name: h4 ? h4.textContent.trim() : "", desc: p ? p.textContent.trim() : "",'
        . '     rarity: rarity ? rarity.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '     addHidden: add ? add.hidden : null, addDisabled: add ? add.disabled : null, addTitle: add ? (add.getAttribute("title") || "") : "",'
        . '     removeHidden: remove ? remove.hidden : null, badgeHidden: badge ? badge.hidden : null,'
        . '     badge: badge ? badge.textContent.replace(/\\s+/g, " ").trim() : "" };'
        . ' });'
        . ' var hidden = Array.prototype.map.call(form ? form.querySelectorAll("[data-trophy-hidden]") : [], function (i) { return i.value; });'
        . ' var search = section.querySelector("[data-trophy-search]");'
        . ' var status = document.getElementById("trophy-vitrine-status");'
        . ' var count = document.getElementById("trophy-vitrine-count");'
        . ' return { hasForm: !!form, selects: section.querySelectorAll("select").length,'
        . '   hidden: hidden, slotCount: slots.length, slots: slotItems, cardCount: cards.length, cards: cardInfo,'
        . '   searchVisible: !!(search && !search.hidden), statusRole: status ? status.getAttribute("role") : "",'
        . '   countText: count ? count.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   action: form ? (form.querySelector("input[name=action]") || {}).value : "",'
        . '   csrf: !!(form && form.querySelector("input[name=csrf_token]")),'
        . '   text: section.textContent.replace(/\\s+/g, " ").trim() };'
        . '})()'
    );
    $editorCardsById = [];
    foreach ((array)($editorTrophies['cards'] ?? []) as $editorCardInfo) {
        $editorCardsById[(int)$editorCardInfo['id']] = $editorCardInfo;
    }
    $editorSlotsOk = is_array($editorTrophies)
        && ($editorTrophies['slotCount'] ?? 0) === 3
        && ($editorTrophies['hidden'] ?? []) === array_map('strval', $trophyPickIds)
        && ($editorTrophies['slots'][0]['name'] ?? '') === $trophyPickNames[0]
        && ($editorTrophies['slots'][1]['name'] ?? '') === $trophyPickNames[1]
        && ($editorTrophies['slots'][2]['name'] ?? '') === $trophyPickNames[2]
        && ($editorTrophies['slots'][0]['desc'] ?? '') === $trophyPickDescs[0]
        && ($editorTrophies['slots'][1]['desc'] ?? '') === $trophyPickDescs[1]
        && ($editorTrophies['slots'][2]['desc'] ?? '') === $trophyPickDescs[2]
        && ($editorTrophies['slots'][0]['icon'] ?? '') === $trophyPickIcons[0]
        && ($editorTrophies['slots'][1]['icon'] ?? '') === $trophyPickIcons[1]
        && ($editorTrophies['slots'][0]['buttons'][0]['disabled'] ?? false) === true
        && ($editorTrophies['slots'][0]['buttons'][1]['disabled'] ?? true) === false
        && ($editorTrophies['slots'][2]['buttons'][0]['disabled'] ?? true) === false
        && ($editorTrophies['slots'][2]['buttons'][1]['disabled'] ?? false) === true
        && ($editorTrophies['slots'][2]['buttons'][2]['text'] ?? '') === 'Entfernen'
        && str_contains((string)($editorTrophies['slots'][2]['buttons'][2]['label'] ?? ''), $trophyPickNames[2]);
    pb_check('Profil-Editor zeigt Platz-Kacheln mit Icon, Name und Beschreibung statt Auswahlfeldern',
        is_array($editorTrophies)
        && !empty($editorTrophies['hasForm'])
        && (int)($editorTrophies['selects'] ?? -1) === 0
        && ($editorTrophies['action'] ?? '') === 'trophy_showcase'
        && !empty($editorTrophies['csrf'])
        && !empty($editorTrophies['searchVisible'])
        && ($editorTrophies['statusRole'] ?? '') === 'status'
        && str_contains((string)($editorTrophies['countText'] ?? ''), '3 von 3')
        && str_contains((string)($editorTrophies['text'] ?? ''), 'Vitrine speichern')
        && str_contains((string)($editorTrophies['text'] ?? ''), 'Erfolg wählen')
        && $editorSlotsOk,
        json_encode($editorTrophies, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    pb_check('Profil-Editor zeigt alle Erfolge als Karten mit Icon, Beschreibung und Seltenheit',
        is_array($editorTrophies)
        && (int)($editorTrophies['cardCount'] ?? 0) === 4
        && count($editorCardsById) === 4
        && ($editorCardsById[$trophyPickIds[0]]['picked'] ?? false) === true
        && ($editorCardsById[$trophyPickIds[1]]['picked'] ?? false) === true
        && ($editorCardsById[$trophyPickIds[2]]['picked'] ?? false) === true
        && ($editorCardsById[$trophyExtraId]['picked'] ?? true) === false
        && ($editorCardsById[$trophyExtraId]['icon'] ?? '') === $trophyExtraIcon
        && ($editorCardsById[$trophyExtraId]['name'] ?? '') === $trophyExtraName
        && ($editorCardsById[$trophyExtraId]['desc'] ?? '') === $trophyExtraDesc
        && ($editorCardsById[$trophyPickIds[1]]['desc'] ?? '') === $trophyPickDescs[1]
        && str_contains((string)($editorCardsById[$trophyExtraId]['rarity'] ?? ''), $trophyExtraRarity['text'])
        && ($editorCardsById[$trophyExtraId]['addHidden'] ?? false) === false
        && ($editorCardsById[$trophyExtraId]['addDisabled'] ?? false) === true
        && str_contains((string)($editorCardsById[$trophyExtraId]['addTitle'] ?? ''), 'Vitrine ist voll')
        && ($editorCardsById[$trophyPickIds[0]]['addHidden'] ?? false) === true
        && ($editorCardsById[$trophyPickIds[0]]['removeHidden'] ?? true) === false
        && ($editorCardsById[$trophyPickIds[0]]['badgeHidden'] ?? true) === false
        && str_contains((string)($editorCardsById[$trophyPickIds[0]]['badge'] ?? ''), 'Platz 1 in der Vitrine')
        && ($editorCardsById[$trophyPickIds[2]]['badgeHidden'] ?? true) === false
        && str_contains((string)($editorCardsById[$trophyPickIds[2]]['badge'] ?? ''), 'Platz 3 in der Vitrine'),
        json_encode($editorTrophies, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $removeClicked = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var cards = section ? section.querySelectorAll("[data-trophy-card]") : [];'
        . ' var target = null;'
        . ' for (var i = 0; i < cards.length; i++) { if (parseInt(cards[i].getAttribute("data-id"), 10) === ' . $trophyPickIds[2] . ') target = cards[i]; }'
        . ' var btn = target ? target.querySelector("[data-trophy-pick=remove]") : null;'
        . ' if (!btn || btn.disabled || btn.hidden) return "fehlt";'
        . ' btn.click(); return "ok";'
        . '})()'
    );
    $afterRemove = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var form = document.getElementById("trophy-vitrine-form");'
        . ' var hidden = Array.prototype.map.call(form ? form.querySelectorAll("[data-trophy-hidden]") : [], function (i) { return i.value; });'
        . ' var slots = Array.prototype.map.call(section.querySelectorAll(".pe-trophy-slot"), function (li) {'
        . '   var name = li.querySelector(".trophy-name");'
        . '   var empty = li.querySelector(".pe-trophy-slot-empty");'
        . '   return { name: name ? name.textContent.trim() : "", empty: !!empty, emptyText: empty ? empty.textContent.replace(/\\s+/g, " ").trim() : "" };'
        . ' });'
        . ' var status = document.getElementById("trophy-vitrine-status");'
        . ' var cards = section.querySelectorAll("[data-trophy-card]");'
        . ' var addBtn = null;'
        . ' for (var i = 0; i < cards.length; i++) { if (parseInt(cards[i].getAttribute("data-id"), 10) === ' . $trophyPickIds[2] . ') addBtn = cards[i].querySelector("[data-trophy-pick=add]"); }'
        . ' return { hidden: hidden, slots: slots, status: status ? status.textContent.trim() : "",'
        . '   statusError: status ? status.classList.contains("is-error") : null,'
        . '   focusAdd: !!(addBtn && document.activeElement === addBtn),'
        . '   count: (document.getElementById("trophy-vitrine-count") || {}).textContent || "" };'
        . '})()'
    );
    pb_check('Entfernen im Editor aktualisiert Vorschau, verborgene Felder und Statusmeldung',
        $removeClicked === 'ok'
        && ($afterRemove['hidden'] ?? []) === [(string)$trophyPickIds[0], (string)$trophyPickIds[1], '0']
        && ($afterRemove['slots'][2]['empty'] ?? false) === true
        && str_contains((string)($afterRemove['slots'][2]['emptyText'] ?? ''), 'Platz 3')
        && ($afterRemove['status'] ?? '') === 'Aus der Vitrine entfernt.'
        && ($afterRemove['statusError'] ?? true) === false
        && !empty($afterRemove['focusAdd'])
        && str_contains((string)($afterRemove['count'] ?? ''), '2 von 3'),
        json_encode([$removeClicked, $afterRemove], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $addClicked = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var cards = section ? section.querySelectorAll("[data-trophy-card]") : [];'
        . ' var btn = null;'
        . ' for (var i = 0; i < cards.length; i++) { if (parseInt(cards[i].getAttribute("data-id"), 10) === ' . $trophyExtraId . ') btn = cards[i].querySelector("[data-trophy-pick=add]"); }'
        . ' if (!btn || btn.disabled || btn.hidden) return "fehlt";'
        . ' btn.click(); return "ok";'
        . '})()'
    );
    $afterAdd = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var form = document.getElementById("trophy-vitrine-form");'
        . ' var slots = section.querySelectorAll(".pe-trophy-slot");'
        . ' var hidden = Array.prototype.map.call(form ? form.querySelectorAll("[data-trophy-hidden]") : [], function (i) { return i.value; });'
        . ' var names = Array.prototype.map.call(section.querySelectorAll(".pe-trophy-slot .trophy-name"), function (n) { return n.textContent.trim(); });'
        . ' var desc = slots.length > 2 ? slots[2].querySelector(".pe-trophy-slot-desc") : null;'
        . ' var status = document.getElementById("trophy-vitrine-status");'
        . ' var cards = section.querySelectorAll("[data-trophy-card]");'
        . ' var extraCard = null; var freedCard = null;'
        . ' for (var i = 0; i < cards.length; i++) {'
        . '   var cid = parseInt(cards[i].getAttribute("data-id"), 10);'
        . '   if (cid === ' . $trophyExtraId . ') extraCard = cards[i];'
        . '   if (cid === ' . $trophyPickIds[2] . ') freedCard = cards[i];'
        . ' }'
        . ' var extraAdd = extraCard ? extraCard.querySelector("[data-trophy-pick=add]") : null;'
        . ' var freedAdd = freedCard ? freedCard.querySelector("[data-trophy-pick=add]") : null;'
        . ' var extraBadge = extraCard ? extraCard.querySelector("[data-trophy-badge]") : null;'
        . ' return { hidden: hidden, names: names, desc: desc ? desc.textContent.trim() : "",'
        . '   status: status ? status.textContent.trim() : "",'
        . '   extraPicked: extraCard ? extraCard.classList.contains("is-picked") : null,'
        . '   extraAddHidden: extraAdd ? extraAdd.hidden : null, extraAddDisabled: extraAdd ? extraAdd.disabled : null,'
        . '   freedAddDisabled: freedAdd ? freedAdd.disabled : null,'
        . '   badge: extraBadge ? extraBadge.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   badgeHidden: extraBadge ? extraBadge.hidden : null };'
        . '})()'
    );
    pb_check('Hinzufügen im Editor füllt Platz 3 mit Icon und Beschreibung in der Vorschau',
        $addClicked === 'ok'
        && ($afterAdd['hidden'] ?? []) === [(string)$trophyPickIds[0], (string)$trophyPickIds[1], (string)$trophyExtraId]
        && ($afterAdd['names'] ?? []) === [$trophyPickNames[0], $trophyPickNames[1], $trophyExtraName]
        && ($afterAdd['desc'] ?? '') === $trophyExtraDesc
        && ($afterAdd['status'] ?? '') === 'In die Vitrine aufgenommen (Platz 3).'
        && !empty($afterAdd['extraPicked'])
        && ($afterAdd['extraAddHidden'] ?? false) === true
        && ($afterAdd['badgeHidden'] ?? true) === false
        && str_contains((string)($afterAdd['badge'] ?? ''), 'Platz 3 in der Vitrine')
        && ($afterAdd['freedAddDisabled'] ?? false) === true,
        json_encode([$addClicked, $afterAdd], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $moveClicked = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var slots = section ? section.querySelectorAll(".pe-trophy-slot") : [];'
        . ' var btn = slots.length > 2 ? slots[2].querySelector("[data-trophy-move=left]") : null;'
        . ' if (!btn || btn.disabled) return "fehlt";'
        . ' btn.click(); return "ok";'
        . '})()'
    );
    $afterMove = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var form = document.getElementById("trophy-vitrine-form");'
        . ' var hidden = Array.prototype.map.call(form ? form.querySelectorAll("[data-trophy-hidden]") : [], function (i) { return i.value; });'
        . ' var names = Array.prototype.map.call(section.querySelectorAll(".pe-trophy-slot .trophy-name"), function (n) { return n.textContent.trim(); });'
        . ' var status = document.getElementById("trophy-vitrine-status");'
        . ' var cards = section.querySelectorAll("[data-trophy-card]");'
        . ' var badges = {};'
        . ' for (var i = 0; i < cards.length; i++) { var b = cards[i].querySelector("[data-trophy-badge-text]"); badges[cards[i].getAttribute("data-id")] = b ? b.textContent.trim() : ""; }'
        . ' return { hidden: hidden, names: names, status: status ? status.textContent.trim() : "", badges: badges };'
        . '})()'
    );
    pb_check('Tauschen im Editor ändert Reihenfolge und Platz-Abzeichen sofort',
        $moveClicked === 'ok'
        && ($afterMove['hidden'] ?? []) === [(string)$trophyPickIds[0], (string)$trophyExtraId, (string)$trophyPickIds[1]]
        && ($afterMove['names'] ?? []) === [$trophyPickNames[0], $trophyExtraName, $trophyPickNames[1]]
        && ($afterMove['status'] ?? '') === 'Reihenfolge geändert.'
        && ($afterMove['badges'][(string)$trophyExtraId] ?? '') === 'Platz 2 in der Vitrine'
        && ($afterMove['badges'][(string)$trophyPickIds[1]] ?? '') === 'Platz 3 in der Vitrine',
        json_encode([$moveClicked, $afterMove], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $afterSearch = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var search = section.querySelector("[data-trophy-search]");'
        . ' var empty = document.getElementById("trophy-picker-empty");'
        . ' if (!search || !empty) return null;'
        . ' var cards = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-card]"));'
        . ' var groups = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-group]"));'
        . ' var visibleIds = function () { return cards.filter(function (c) { return !c.hidden; }).map(function (c) { return parseInt(c.getAttribute("data-id"), 10); }); };'
        . ' var visibleGroups = function () { return groups.filter(function (g) { return !g.hidden; }).length; };'
        . ' search.value = ' . json_encode($trophyExtraName) . ';'
        . ' search.dispatchEvent(new Event("input", { bubbles: true }));'
        . ' var one = { visible: visibleIds(), emptyHidden: empty.hidden, groups: visibleGroups() };'
        . ' search.value = "zzzzzz";'
        . ' search.dispatchEvent(new Event("input", { bubbles: true }));'
        . ' var none = { visible: visibleIds(), emptyHidden: empty.hidden, groups: visibleGroups() };'
        . ' search.value = "";'
        . ' search.dispatchEvent(new Event("input", { bubbles: true }));'
        . ' var all = { visible: visibleIds().length, emptyHidden: empty.hidden, groups: visibleGroups() };'
        . ' return { one: one, none: none, all: all };'
        . '})()'
    );
    pb_check('Suche im Editor filtert Karten nach Name und blendet leere Gruppen aus',
        is_array($afterSearch)
        && ($afterSearch['one']['visible'] ?? []) === [$trophyExtraId]
        && ($afterSearch['one']['emptyHidden'] ?? false) === true
        && ($afterSearch['one']['groups'] ?? 0) >= 1
        && ($afterSearch['none']['visible'] ?? ['x']) === []
        && ($afterSearch['none']['emptyHidden'] ?? true) === false
        && ($afterSearch['none']['groups'] ?? 1) === 0
        && ($afterSearch['all']['visible'] ?? 0) === 4
        && ($afterSearch['all']['emptyHidden'] ?? false) === true
        && ($afterSearch['all']['groups'] ?? 0) >= 1,
        json_encode($afterSearch, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    try {
        $cdp->evaluate(
            '(function () {'
            . ' var btn = document.querySelector(".pe-trophy-actions button[type=submit]");'
            . ' if (!btn) return "fehlt";'
            . ' btn.click(); return "ok";'
            . '})()'
        );
    } catch (Throwable $e) {
        // Die Navigation kann den Ausführungskontext schon geschlossen haben.
    }
    pb_check('Vitrine speichern im Editor zeigt die Meldung oben im Editor', chrome_test_wait(
        $cdp,
        '(function () { var box = document.querySelector("#profile-edit.open .profile-edit-box");'
        . ' var alert = box ? box.querySelector(".alert-success[role=status]") : null;'
        . ' if (!alert) return false;'
        . ' var ar = alert.getBoundingClientRect(); var br = box.getBoundingClientRect();'
        . ' return document.readyState === "complete" && box.scrollTop === 0'
        . ' && ar.top >= br.top - 1 && ar.bottom <= br.bottom + 1'
        . ' && alert.textContent.indexOf("Trophäen-Vitrine gespeichert.") !== -1; })()',
        15,
        'Vitrine gespeichert'
    ));
    $expectedTrophyOrder = [$trophyPickIds[0], $trophyExtraId, $trophyPickIds[1]];
    pb_check('Gespeicherte Reihenfolge aus Vorschau und Tausch steht in der Datenbank',
        trophy_showcase_ids($userId) === $expectedTrophyOrder,
        json_encode(trophy_showcase_ids($userId)));
    $savedOrder = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' if (!section) return null;'
        . ' return {'
        . '   names: Array.prototype.map.call(section.querySelectorAll(".pe-trophy-slot .trophy-name"), function (n) { return n.textContent.trim(); }),'
        . '   hidden: Array.prototype.map.call(document.querySelectorAll("#trophy-vitrine-form [data-trophy-hidden]"), function (i) { return i.value; })'
        . ' };'
        . '})()'
    );
    pb_check('Editor zeigt nach dem Speichern die neue Reihenfolge',
        is_array($savedOrder)
        && ($savedOrder['names'] ?? []) === [$trophyPickNames[0], $trophyExtraName, $trophyPickNames[1]]
        && ($savedOrder['hidden'] ?? []) === array_map('strval', $expectedTrophyOrder),
        json_encode($savedOrder, JSON_UNESCAPED_UNICODE));

    // Doppelte Auswahl über manipulierte verborgene Felder absenden: Die Fehlermeldung
    // muss nach dem Redirect oben sichtbar sein und darf nicht weggescrollt werden.
    try {
        $cdp->evaluate(
            '(function () {'
            . ' var form = document.getElementById("trophy-vitrine-form");'
            . ' var box = document.querySelector(".profile-edit-box");'
            . ' var hidden = form ? form.querySelectorAll("[data-trophy-hidden]") : [];'
            . ' var button = document.querySelector(".pe-trophy-actions button[type=submit]");'
            . ' if (hidden.length < 3 || !button || !box) return "form fehlt";'
            . ' hidden[2].value = hidden[1].value;'
            . ' box.scrollTop = box.scrollHeight;'
            . ' button.click();'
            . ' return "ok";'
            . '})()'
        );
    } catch (Throwable $e) {
        // Die Navigation kann den Ausführungskontext schon geschlossen haben.
    }
    pb_check('Abgelehnte Vitrine zeigt die Fehlermeldung sichtbar im Editor', chrome_test_wait(
        $cdp,
        '(function () { var box = document.querySelector("#profile-edit.open .profile-edit-box");'
        . ' var alert = box ? box.querySelector(".alert-error[role=alert]") : null;'
        . ' if (!alert) return false;'
        . ' var ar = alert.getBoundingClientRect(); var br = box.getBoundingClientRect();'
        . ' return document.readyState === "complete" && box.scrollTop === 0'
        . ' && ar.top >= br.top - 1 && ar.bottom <= br.bottom + 1'
        . ' && alert.textContent.indexOf("nur einmal") !== -1; })()',
        15,
        'Vitrine-Fehlermeldung'
    ));
    pb_check('Abgelehnte Vitrine lässt die gespeicherte Auswahl unverändert',
        trophy_showcase_ids($userId) === $expectedTrophyOrder);

    // Editor bei 320 px: einspaltige Vorschau, Karten und Dialog ohne Überlauf.
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 720, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    pb_check('Profil-Editor lädt bei 320 px neu', pb_reload($cdp));
    usleep(300000);
    $smallEditor = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' if (!section) return null;'
        . ' var slots = Array.prototype.slice.call(section.querySelectorAll(".pe-trophy-slot"));'
        . ' var rects = slots.map(function (li) { var r = li.getBoundingClientRect(); return { left: r.left, right: r.right, top: r.top, bottom: r.bottom }; });'
        . ' var cards = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-card]"));'
        . ' var grid = section.querySelector(".pe-trophy-slots");'
        . ' var cs = grid ? getComputedStyle(grid) : null;'
        . ' var box = document.querySelector(".profile-edit-box");'
        . ' return {'
        . '   scrollWidth: document.documentElement.scrollWidth, innerWidth: window.innerWidth,'
        . '   columns: cs ? cs.gridTemplateColumns.trim().split(/\\s+/).length : 0,'
        . '   stacked: rects.length === 3 && rects[1].top >= rects[0].bottom - 0.5 && rects[2].top >= rects[1].bottom - 0.5,'
        . '   slotsInBounds: rects.length === 3 && rects.every(function (r) { return r.left >= -1 && r.right <= window.innerWidth + 1; }),'
        . '   cardsInBounds: cards.length === 4 && cards.every(function (c) { var r = c.getBoundingClientRect(); return r.left >= -1 && r.right <= window.innerWidth + 1 && c.scrollWidth <= c.clientWidth + 1; }),'
        . '   boxFits: box ? box.scrollWidth <= box.clientWidth + 1 : false'
        . ' };'
        . '})()'
    );
    pb_check('Profil-Editor mit Kartenauswahl läuft bei 320 px nicht über',
        is_array($smallEditor)
        && (int)($smallEditor['scrollWidth'] ?? 999) <= 321
        && (int)($smallEditor['columns'] ?? 0) === 1
        && !empty($smallEditor['stacked'])
        && !empty($smallEditor['slotsInBounds'])
        && !empty($smallEditor['cardsInBounds'])
        && !empty($smallEditor['boxFits']),
        json_encode($smallEditor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 1100, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);

    // Eigenes Profil: direkte Auswahl, Sprungziel und Seltenheit in der Erfolgsliste.
    $cdp->navigate($baseUrl . '/profile.php', '/profile.php');
    pb_check('Profil zeigt nach dem Speichern die neue Vitrine', chrome_test_wait(
        $cdp,
        'document.readyState === "complete" && document.querySelectorAll(".profile-head .profile-trophies .trophy-tile").length === 3',
        15,
        'Profil mit neuer Vitrine'
    ));
    usleep(300000);
    $ownProfileState = $cdp->evaluate(
        '(function () {'
        . ' var achCard = document.getElementById("achievements");'
        . ' var section = document.querySelector(".profile-head .profile-trophies");'
        . ' if (!achCard || !section) return null;'
        . ' var tiles = Array.prototype.slice.call(section.querySelectorAll(".trophy-tile-link"));'
        . ' function cardById(id) {'
        . '   var cards = achCard.querySelectorAll(".ach-card");'
        . '   for (var i = 0; i < cards.length; i++) { if (cards[i].id === "erfolg-" + id) return cards[i]; }'
        . '   return null;'
        . ' }'
        . ' function cardState(id) {'
        . '   var c = cardById(id);'
        . '   if (!c) return null;'
        . '   var form = c.querySelector("form");'
        . '   var button = form ? form.querySelector("button") : null;'
        . '   var op = form ? form.querySelector("input[name=op]") : null;'
        . '   var rarity = c.querySelector(".ach-rarity");'
        . '   var desc = c.querySelector("p");'
        . '   var badge = c.querySelector(".ach-vitrine-state");'
        . '   var group = c.closest("details");'
        . '   return { op: op ? op.value : "", button: button ? button.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '     buttonDisabled: button ? button.disabled : null, buttonTitle: button ? (button.getAttribute("title") || "") : "",'
        . '     badge: badge ? badge.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '     rarity: rarity ? rarity.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '     desc: desc ? desc.textContent.trim() : "", groupOpen: group ? group.open : null };'
        . ' }'
        . ' return {'
        . '   names: tiles.map(function (a) { var n = a.querySelector(".trophy-name"); return n ? n.textContent.trim() : ""; }),'
        . '   hrefs: tiles.map(function (a) { return a.getAttribute("href") || ""; }),'
        . '   editLink: Array.prototype.some.call(achCard.querySelectorAll("a"), function (a) { return (a.getAttribute("href") || "").indexOf("edit=1") !== -1; }),'
        . '   pick0: cardState(' . $trophyPickIds[0] . '),'
        . '   pick1: cardState(' . $trophyPickIds[1] . '),'
        . '   pick2: cardState(' . $trophyPickIds[2] . '),'
        . '   extra: cardState(' . $trophyExtraId . ')'
        . ' };'
        . '})()'
    );
    $ownHrefsOk = is_array($ownProfileState) && count($ownProfileState['hrefs'] ?? []) === 3;
    foreach ((array)($ownProfileState['hrefs'] ?? []) as $ownHrefIndex => $ownHref) {
        $ownHrefId = $expectedTrophyOrder[$ownHrefIndex] ?? 0;
        if (!str_ends_with((string)$ownHref, 'profile.php?erfolg=' . $ownHrefId . '#erfolg-' . $ownHrefId)) $ownHrefsOk = false;
    }
    pb_check('Eigenes Profil zeigt Vitrine und Erfolgskarten mit direkter Auswahl', (
        is_array($ownProfileState)
        && ($ownProfileState['names'] ?? []) === [$trophyPickNames[0], $trophyExtraName, $trophyPickNames[1]]
        && $ownHrefsOk
        && !empty($ownProfileState['editLink'])
        && ($ownProfileState['pick0']['op'] ?? '') === 'remove'
        && str_contains((string)($ownProfileState['pick0']['badge'] ?? ''), 'Platz 1 in der Vitrine')
        && str_contains((string)($ownProfileState['pick0']['rarity'] ?? ''), $trophyRarityTexts[0])
        && ($ownProfileState['pick0']['desc'] ?? '') === $trophyPickDescs[0]
        && ($ownProfileState['pick0']['groupOpen'] ?? true) === false
        && ($ownProfileState['pick1']['op'] ?? '') === 'remove'
        && str_contains((string)($ownProfileState['pick1']['badge'] ?? ''), 'Platz 3 in der Vitrine')
        && ($ownProfileState['pick2']['op'] ?? '') === 'add'
        && ($ownProfileState['pick2']['buttonDisabled'] ?? false) === true
        && str_contains((string)($ownProfileState['pick2']['buttonTitle'] ?? ''), 'Vitrine ist voll')
        && str_contains((string)($ownProfileState['extra']['badge'] ?? ''), 'Platz 2 in der Vitrine')
        && str_contains((string)($ownProfileState['extra']['rarity'] ?? ''), $trophyExtraRarity['text'])
    ), json_encode($ownProfileState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Klick auf die erste Vitrinen-Kachel führt zur Erfolgskarte.
    try {
        $cdp->evaluate(
            '(function () {'
            . ' var a = document.querySelector(".profile-head .profile-trophies .trophy-tile-link");'
            . ' if (!a) return "fehlt";'
            . ' a.click(); return "ok";'
            . '})()'
        );
    } catch (Throwable $e) {
        // Die Navigation kann den Ausführungskontext schon geschlossen haben.
    }
    $firstPickId = $trophyPickIds[0];
    pb_check('Klick auf die Vitrinen-Kachel öffnet die Erfolgsgruppe und hebt die Karte hervor', chrome_test_wait(
        $cdp,
        '(function () { var card = document.getElementById("erfolg-' . $firstPickId . '");'
        . ' if (!card || document.readyState !== "complete") return false;'
        . ' if (location.hash !== "#erfolg-' . $firstPickId . '" || location.search.indexOf("erfolg=' . $firstPickId . '") === -1) return false;'
        . ' var group = card.closest("details");'
        . ' var r = card.getBoundingClientRect();'
        // Der Sprung scrollt weich (scroll-behavior: smooth). Erst wenn die Karte
        // ganz im Fenster steht, ist die Animation fertig und der Zustand stabil.
        . ' return card.classList.contains("is-target") && !!(group && group.open)'
        . ' && r.top >= 0 && r.bottom <= window.innerHeight + 1; })()',
        15,
        'Sprung zur Erfolgskarte'
    ));
    $targetState = $cdp->evaluate(
        '(function () {'
        . ' var card = document.getElementById("erfolg-' . $firstPickId . '");'
        . ' if (!card) return null;'
        . ' var group = card.closest("details");'
        . ' var r = card.getBoundingClientRect();'
        . ' return { active: document.activeElement === card, top: r.top, bottom: r.bottom, innerHeight: window.innerHeight,'
        . '   open: !!(group && group.open), target: card.classList.contains("is-target"),'
        . '   openGroups: document.querySelectorAll("details.ach-group[open]").length };'
        . '})()'
    );
    pb_check('Sprungziel öffnet nur die Zielgruppe, setzt den Fokus und zeigt die Karte im Fenster',
        is_array($targetState)
        && !empty($targetState['target'])
        && !empty($targetState['open'])
        && (int)($targetState['openGroups'] ?? 0) === 1
        && !empty($targetState['active'])
        && (float)($targetState['top'] ?? -1) >= 0
        && (float)($targetState['bottom'] ?? 99999) <= (float)($targetState['innerHeight'] ?? 0) + 1,
        json_encode($targetState));

    // Direkt aus der Erfolgsliste entfernen und wieder aufnehmen.
    try {
        $cdp->evaluate(
            '(function () {'
            . ' var card = document.getElementById("erfolg-' . $trophyPickIds[1] . '");'
            . ' var form = card ? card.querySelector("form") : null;'
            . ' var btn = form ? form.querySelector("button") : null;'
            . ' var op = form ? form.querySelector("input[name=op]") : null;'
            . ' if (!btn || !op || op.value !== "remove" || btn.disabled) return "fehlt";'
            . ' btn.click(); return "ok";'
            . '})()'
        );
    } catch (Throwable $e) {
        // Die Navigation kann den Ausführungskontext schon geschlossen haben.
    }
    pb_check('Erfolgsliste entfernt den Erfolg und meldet es in der Erfolgskarte', chrome_test_wait(
        $cdp,
        '(function () { var card = document.getElementById("erfolg-' . $trophyPickIds[1] . '");'
        . ' var alert = document.querySelector("#achievements .alert-success[role=status]");'
        . ' if (!card || !alert || document.readyState !== "complete") return false;'
        . ' var group = card.closest("details");'
        . ' var r = card.getBoundingClientRect();'
        . ' var ar = alert.getBoundingClientRect();'
        . ' return alert.textContent.indexOf("Aus der Vitrine entfernt.") !== -1'
        . ' && alert.closest(".ach-card") === card'
        . ' && ar.top >= -1 && ar.bottom <= window.innerHeight + 1 && r.bottom > 0'
        . ' && location.search.indexOf("erfolg=' . $trophyPickIds[1] . '") !== -1'
        . ' && location.hash === "#erfolg-' . $trophyPickIds[1] . '"'
        . ' && !!(group && group.open); })()',
        15,
        'Direkt entfernt'
    ));
    $afterListRemove = $cdp->evaluate(
        '(function () {'
        . ' var card = document.getElementById("erfolg-' . $trophyPickIds[1] . '");'
        . ' var form = card ? card.querySelector("form") : null;'
        . ' var btn = form ? form.querySelector("button") : null;'
        . ' var op = form ? form.querySelector("input[name=op]") : null;'
        . ' var badge = card ? card.querySelector(".ach-vitrine-state") : null;'
        . ' var tiles = document.querySelectorAll(".profile-head .profile-trophies .trophy-tile");'
        . ' var alert = document.querySelector("#achievements .alert-success[role=status]");'
        . ' return { op: op ? op.value : "", button: btn ? btn.textContent.replace(/\\s+/g, " ").trim() : "", disabled: btn ? btn.disabled : null,'
        . '   hasBadge: !!badge, tiles: tiles.length, alertInCard: !!(alert && alert.closest("#achievements")),'
        . '   active: !!(card && document.activeElement === card) };'
        . '})()'
    );
    pb_check('Entfernen über die Liste aktualisiert Karte, Kopf, Fokus und Datenbank', (
        is_array($afterListRemove)
        && ($afterListRemove['op'] ?? '') === 'add'
        && ($afterListRemove['button'] ?? '') === 'In die Vitrine'
        && ($afterListRemove['disabled'] ?? true) === false
        && ($afterListRemove['hasBadge'] ?? true) === false
        && (int)($afterListRemove['tiles'] ?? 0) === 2
        && !empty($afterListRemove['alertInCard'])
        && !empty($afterListRemove['active'])
        && trophy_showcase_ids($userId) === [$trophyPickIds[0], $trophyExtraId]
    ), json_encode([$afterListRemove, trophy_showcase_ids($userId)], JSON_UNESCAPED_UNICODE));

    try {
        $cdp->evaluate(
            '(function () {'
            . ' var card = document.getElementById("erfolg-' . $trophyPickIds[1] . '");'
            . ' var form = card ? card.querySelector("form") : null;'
            . ' var btn = form ? form.querySelector("button") : null;'
            . ' var op = form ? form.querySelector("input[name=op]") : null;'
            . ' if (!btn || !op || op.value !== "add" || btn.disabled) return "fehlt";'
            . ' btn.click(); return "ok";'
            . '})()'
        );
    } catch (Throwable $e) {
        // Die Navigation kann den Ausführungskontext schon geschlossen haben.
    }
    pb_check('Erfolgsliste nimmt den Erfolg wieder auf Platz 3 auf', chrome_test_wait(
        $cdp,
        '(function () { var card = document.getElementById("erfolg-' . $trophyPickIds[1] . '");'
        . ' var alert = document.querySelector("#achievements .alert-success[role=status]");'
        . ' if (!card || !alert || document.readyState !== "complete") return false;'
        . ' var ar = alert.getBoundingClientRect();'
        . ' return alert.textContent.indexOf("In die Vitrine aufgenommen (Platz 3).") !== -1'
        . ' && alert.closest(".ach-card") === card'
        . ' && ar.top >= -1 && ar.bottom <= window.innerHeight + 1'
        . ' && location.search.indexOf("erfolg=' . $trophyPickIds[1] . '") !== -1'
        . ' && location.hash === "#erfolg-' . $trophyPickIds[1] . '"; })()',
        15,
        'Wieder aufgenommen'
    ));
    $afterListAdd = $cdp->evaluate(
        '(function () {'
        . ' var card = document.getElementById("erfolg-' . $trophyPickIds[1] . '");'
        . ' var form = card ? card.querySelector("form") : null;'
        . ' var btn = form ? form.querySelector("button") : null;'
        . ' var op = form ? form.querySelector("input[name=op]") : null;'
        . ' var badge = card ? card.querySelector(".ach-vitrine-state") : null;'
        . ' var tiles = Array.prototype.map.call(document.querySelectorAll(".profile-head .profile-trophies .trophy-tile .trophy-name"), function (n) { return n.textContent.trim(); });'
        . ' var fullCard = document.getElementById("erfolg-' . $trophyPickIds[2] . '");'
        . ' var fullBtn = fullCard ? fullCard.querySelector("form button") : null;'
        . ' return { op: op ? op.value : "", badge: badge ? badge.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   badgeHidden: badge ? badge.hidden : null, tiles: tiles,'
        . '   fullDisabled: fullBtn ? fullBtn.disabled : null,'
        . '   fullTitle: fullBtn ? (fullBtn.getAttribute("title") || "") : "" };'
        . '})()'
    );
    pb_check('Aufnehmen über die Liste stellt Vitrine, Abzeichen und Sperre wieder her', (
        is_array($afterListAdd)
        && ($afterListAdd['op'] ?? '') === 'remove'
        && str_contains((string)($afterListAdd['badge'] ?? ''), 'Platz 3 in der Vitrine')
        && ($afterListAdd['badgeHidden'] ?? true) === false
        && ($afterListAdd['tiles'] ?? []) === [$trophyPickNames[0], $trophyExtraName, $trophyPickNames[1]]
        && ($afterListAdd['fullDisabled'] ?? false) === true
        && str_contains((string)($afterListAdd['fullTitle'] ?? ''), 'Vitrine ist voll')
        && trophy_showcase_ids($userId) === $expectedTrophyOrder
    ), json_encode([$afterListAdd, trophy_showcase_ids($userId)], JSON_UNESCAPED_UNICODE));

    $cdp->navigate($baseUrl . '/shop.php?tab=style', '/shop.php');
    $shop = $cdp->evaluate(
        '(function () {'
        . ' var html = document.documentElement.outerHTML;'
        . ' var probe = document.createElement("span");'
        . ' probe.className = "theme-preview theme-autumn";'
        . ' probe.style.cssText = "position:absolute;left:-9999px;top:0;";'
        . ' probe.innerHTML = "<span class=\\"theme-preview-label\\">Aa</span>";'
        . ' document.body.appendChild(probe);'
        . ' var probeBg = getComputedStyle(probe).backgroundImage;'
        . ' var probeLabelBg = getComputedStyle(probe.firstChild).backgroundColor;'
        . ' document.body.removeChild(probe);'
        . ' return {'
        . '   hasDeepsea: html.indexOf("set-set_deepsea") !== -1,'
        . '   hasClockwork: html.indexOf("set-set_clockwork") !== -1,'
        . '   hasFable: html.indexOf("set-set_fable") !== -1,'
        . '   hasDecorLabel: html.indexOf("Profil-Deko") !== -1,'
        . '   hasDecorPreview: html.indexOf("decor-preview decor-bonsai") !== -1,'
        . '   hasThemePreview: html.indexOf("theme-preview theme-autumn") !== -1,'
        . '   previewBg: probeBg,'
        . '   previewLabelBg: probeLabelBg,'
        . '   css: Array.prototype.some.call(document.querySelectorAll("link[rel=stylesheet]"), function (l) { return (l.getAttribute("href") || "").indexOf("cosmetics.css") !== -1; }),'
        . '   overflow: document.documentElement.scrollWidth <= window.innerWidth + 1'
        . ' };'
        . '})()'
    );
    pb_check('Shop zeigt die drei Hochlevel-Sets, Profil-Deko und Kosmetik-CSS',
        is_array($shop)
        && !empty($shop['hasDeepsea']) && !empty($shop['hasClockwork']) && !empty($shop['hasFable'])
        && !empty($shop['hasDecorLabel']) && !empty($shop['hasDecorPreview'])
        && !empty($shop['hasThemePreview']) && !empty($shop['css'])
        && !empty($shop['overflow']),
        json_encode($shop, JSON_UNESCAPED_UNICODE));
    pb_check('Theme-Vorschau im Shop zeigt das gemalte Thumbnail mit dunklem Badge',
        is_array($shop)
        && str_contains((string)($shop['previewBg'] ?? ''), 'thumb-320.webp')
        && str_contains((string)($shop['previewBg'] ?? ''), 'rgba(')
        && ($shop['previewLabelBg'] ?? '') !== '' && ($shop['previewLabelBg'] ?? '') !== 'rgba(0, 0, 0, 0)',
        json_encode($shop, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
} catch (Throwable $e) {
    pb_check('Profil-Kosmetik-Browser-Test ohne Ausnahme', false, $e->getMessage());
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
    ? "Alle {$checks} Profil-Kosmetik-Browser-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Profil-Kosmetik-Browser-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
