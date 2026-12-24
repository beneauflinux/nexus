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
 *   - Profil-Editor und Shop zeigen Profil-Deko, neue Themes, die drei
 *     Hochlevel-Sets und die Begleit-Sets und laden cosmetics.css,
 *   - neue gemalte Themes und Profil-Dekos werden im Profilkopf geladen.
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
        . ' var banner = document.querySelector(".profile-banner");'
        . ' var bannerArt = banner ? banner.querySelector(".pb-art") : null;'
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
        . ' var bannerBeforeCard = false;'
        . ' if (banner && cardRect) { var bb = banner.getBoundingClientRect(); bannerBeforeCard = bb.bottom <= cardRect.top + 1 && Math.abs(bb.left - cardRect.left) <= 1 && Math.abs(bb.width - cardRect.width) <= 1; }'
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
        . '   bannerClass: banner ? banner.className : "",'
        . '   bannerRole: banner ? banner.getAttribute("role") : null,'
        . '   bannerAria: banner ? banner.getAttribute("aria-label") : null,'
        . '   bannerArtBg: cs(bannerArt) ? cs(bannerArt).backgroundImage : "",'
        . '   bannerArtAnim: cs(bannerArt) ? cs(bannerArt).animationName : "",'
        . '   bannerScrimBg: cs(banner, "::after") ? cs(banner, "::after").backgroundImage : "",'
        . '   bannerPos: cs(banner) ? cs(banner).position : "",'
        . '   bannerRect: rect(banner),'
        . '   bannerBeforeCard: bannerBeforeCard,'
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
$oneUserId = 0;
$bannerUserId = 0;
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
    pb_check('Testkonto kauft das Märchenwald-Set und erhält die Märchenwald-Vitrine',
        !empty($buy['ok']) && user_owns($userId, 'vitrine_fable')
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "trophy_style"', [$userId]) === 'vitrine_fable',
        (string)($buy['error'] ?? ''));

    // Trophäen-Vitrine: alle drei Plätze gekauft (Platz 1 in der Vitrine, Platz 2 und 3 extra).
    foreach (['trophy_showcase', 'trophy_slot_2', 'trophy_slot_3'] as $trophyItemKey) {
        dbq(
            'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "cosmetic", 0, NOW())',
            [$userId, $trophyItemKey]
        );
    }
    store_clear_cache();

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
    // Unterschiedliche Freischaltdaten: Platz 2 frisch, Extra vor 2 Tagen,
    // Platz 3 vor 10 Tagen, Platz 1 vor 45 Tagen (nicht mehr „Neueste“).
    if (count($trophyPickRows) === 3 && $trophyExtraId > 0) {
        dbq('UPDATE user_achievements SET unlocked_at = DATE_SUB(NOW(), INTERVAL 45 DAY) WHERE user_id = ? AND achievement_id = ?', [$userId, (int)$trophyPickRows[0]['id']]);
        dbq('UPDATE user_achievements SET unlocked_at = DATE_SUB(NOW(), INTERVAL 10 DAY) WHERE user_id = ? AND achievement_id = ?', [$userId, (int)$trophyPickIds[2]]);
        dbq('UPDATE user_achievements SET unlocked_at = DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE user_id = ? AND achievement_id = ?', [$userId, $trophyExtraId]);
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
    pb_check('Testkonto hat vier freigeschaltete Erfolge, drei davon in der Vitrine, und drei Vitrinen-Plätze',
        count($trophyPickRows) === 3
        && $trophyExtraId > 0
        && trophy_showcase_owned_slots($userId) === 3
        && (int)db_val('SELECT COUNT(*) FROM user_trophy_showcase WHERE user_id = ?', [$userId]) === 3
        && (int)db_val('SELECT COUNT(*) FROM user_achievements WHERE user_id = ?', [$userId]) === 4);

    // Stand vor dem ersten eigenen Profilaufruf: Der Profilaufruf trägt die
    // Vitrine-Erfolge nach und schreibt Punkte und XP genau einmal gut.
    $mainBalanceBefore = user_points_balance($userId);
    $mainXpBefore = (int)db_val('SELECT total_xp FROM user_stats WHERE user_id = ?', [$userId]);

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
    store_clear_cache();
    $mainSyncShowcase = (int)db_val(
        'SELECT COUNT(*) FROM user_achievements ua JOIN achievements a ON a.id = ua.achievement_id
          WHERE ua.user_id = ? AND a.ach_key IN ("showcase_first", "showcase_second", "showcase_full")',
        [$userId]
    );
    $mainSyncBalance = user_points_balance($userId);
    $mainSyncXp = (int)db_val('SELECT total_xp FROM user_stats WHERE user_id = ?', [$userId]);
    $mainSyncLevel = (int)db_val('SELECT level FROM user_stats WHERE user_id = ?', [$userId]);
    pb_check('Profilaufruf trägt Vitrine-Erfolge für die bestehende Vitrine nach, ohne Triumph-Vitrine zu vergeben',
        $mainSyncShowcase === 3
        && !user_owns($userId, 'vitrine_triumph')
        && $mainSyncBalance === $mainBalanceBefore + 60 + 120 + 250
        && $mainSyncXp === $mainXpBefore + 60 + 120 + 250
        && $mainSyncLevel === 50
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "trophy_style"', [$userId]) === 'vitrine_fable',
        json_encode([$mainSyncShowcase, $mainSyncBalance, $mainSyncXp, $mainSyncLevel]));
    // 4 Seed-Erfolge + 3 Vitrine-Erfolge, die der Profilaufruf nachgetragen hat.
    $mainCardCount = (int)db_val('SELECT COUNT(*) FROM user_achievements WHERE user_id = ?', [$userId]);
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

    $setTrophyStyle = $cdp->evaluate(
        '(function () {'
        . ' var section = document.querySelector(".profile-head .profile-trophies");'
        . ' var tile = section ? section.querySelector(".trophy-tile-link") : null;'
        . ' return section ? { cls: section.className, tileBg: tile ? getComputedStyle(tile).backgroundImage : "" } : null;'
        . '})()'
    );
    pb_check('Märchenwald-Vitrine aus dem Set gestaltet den Profilkopf im Browser',
        is_array($setTrophyStyle)
        && ($setTrophyStyle['cls'] ?? '') === 'profile-trophies vitrine-fable'
        && str_contains((string)($setTrophyStyle['tileBg'] ?? ''), 'gradient'),
        json_encode($setTrophyStyle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $desktopTrophies = $cdp->evaluate(
        '(function () {'
        . ' var section = document.querySelector(".profile-head .profile-trophies");'
        . ' if (!section) return null;'
        . ' var grid = section.querySelector(".trophy-vitrine");'
        . ' var tiles = Array.prototype.slice.call(section.querySelectorAll(".trophy-tile-link"));'
        . ' var names = tiles.map(function (a) { var n = a.querySelector(".trophy-name"); return n ? n.textContent.trim() : ""; });'
        . ' var titles = tiles.map(function (a) { return a.getAttribute("title") || ""; });'
        . ' var hrefs = tiles.map(function (a) { return a.getAttribute("href") || ""; });'
        . ' var emblemSizes = tiles.map(function (a) { var s = a.querySelector(".trophy-emblem svg.ach-symbol"); if (!s) return 0; var r = s.getBoundingClientRect(); return Math.min(r.width, r.height); });'
        . ' var iconsResolved = tiles.length === 3 && tiles.every(function (a) { var s = a.querySelector(".trophy-emblem svg.ach-symbol"); if (!s) return false; var u = s.querySelector("use"); var href = u ? (u.getAttribute("href") || "") : ""; return !!(href && document.querySelector(href)); });'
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
        . '   iconsResolved: iconsResolved,'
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
        if (!is_string($trophyHref) || !str_ends_with($trophyHref, 'achievements.php?erfolg=' . $trophyHrefId . '#erfolg-' . $trophyHrefId)) {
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
            static fn($size): bool => (float)$size >= 26.0
        )) === 3
        && !empty($desktopTrophies['iconsResolved'])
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
        . ' var card = section.closest(".profile-card");'
        . ' var cardCs = card ? getComputedStyle(card) : null;'
        . ' var cardRect = card ? card.getBoundingClientRect() : null;'
        . ' var innerLeft = cardRect ? cardRect.left + parseFloat(cardCs.borderLeftWidth) + parseFloat(cardCs.paddingLeft) : 0;'
        . ' var innerRight = cardRect ? cardRect.right - parseFloat(cardCs.borderRightWidth) - parseFloat(cardCs.paddingRight) : 0;'
        . ' var sRect = section.getBoundingClientRect();'
        . ' var centerOf = function (el) { var r = el.getBoundingClientRect(); return (r.left + r.right) / 2; };'
        . ' var centered = rects.length === 3 && links.every(function (a) {'
        . '   var c = centerOf(a); var emblem = a.querySelector(".trophy-emblem"); var name = a.querySelector(".trophy-name");'
        . '   return !!emblem && !!name && Math.abs(centerOf(emblem) - c) <= 2 && Math.abs(centerOf(name) - c) <= 2;'
        . ' });'
        . ' return {'
        . '   columns: cs ? cs.gridTemplateColumns.trim().split(/\\s+/).length : 0,'
        . '   rects: rects,'
        . '   stacked: rects.length === 3 && rects[1].top >= rects[0].bottom - 0.5 && rects[2].top >= rects[1].bottom - 0.5,'
        . '   inBounds: rects.length === 3 && rects.every(function (r) { return r.left >= -1 && r.right <= window.innerWidth + 1; }),'
        . '   linksFit: links.every(function (a) { return a.scrollWidth <= a.clientWidth + 1; }),'
        . '   namesFit: names.every(function (n) { return n.scrollWidth <= n.clientWidth + 1 && n.getBoundingClientRect().right <= window.innerWidth + 1; }),'
        . '   spansCard: !!cardRect && Math.abs(sRect.left - innerLeft) <= 2 && Math.abs(sRect.right - innerRight) <= 2,'
        . '   vertical: links.every(function (a) { return getComputedStyle(a).flexDirection === "column"; }),'
        . '   centered: centered'
        . ' };'
        . '})()'
    );
    pb_check('Trophäen-Vitrine stapelt sich bei 320 px mittig und ohne Überlauf',
        is_array($mobileTrophies)
        && (int)($mobileTrophies['columns'] ?? 0) === 1
        && !empty($mobileTrophies['stacked'])
        && !empty($mobileTrophies['inBounds'])
        && !empty($mobileTrophies['linksFit'])
        && !empty($mobileTrophies['namesFit'])
        && !empty($mobileTrophies['spansCard'])
        && !empty($mobileTrophies['vertical'])
        && !empty($mobileTrophies['centered']),
        json_encode($mobileTrophies, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Bei 700 px bleibt die Vitrine mittig, höchstens 360 px breit und ohne Überlauf.
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 700, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    pb_check('Profil lädt bei 700 px neu', pb_reload($cdp));
    usleep(300000);
    $tabletTrophies = $cdp->evaluate(
        '(function () {'
        . ' var section = document.querySelector(".profile-head .profile-trophies");'
        . ' if (!section) return null;'
        . ' var grid = section.querySelector(".trophy-vitrine");'
        . ' var tiles = Array.prototype.slice.call(section.querySelectorAll(".trophy-tile"));'
        . ' var links = Array.prototype.slice.call(section.querySelectorAll(".trophy-tile-link"));'
        . ' var card = section.closest(".profile-card");'
        . ' var cs = getComputedStyle(grid); var cardCs = getComputedStyle(card);'
        . ' var gr = grid.getBoundingClientRect(); var cr = card.getBoundingClientRect();'
        . ' var centerOf = function (el) { var r = el.getBoundingClientRect(); return (r.left + r.right) / 2; };'
        . ' var cardCenter = (cr.left + parseFloat(cardCs.borderLeftWidth) + parseFloat(cardCs.paddingLeft) + cr.right - parseFloat(cardCs.borderRightWidth) - parseFloat(cardCs.paddingRight)) / 2;'
        . ' var kicker = section.querySelector(".profile-trophies-kicker");'
        . ' return {'
        . '   columns: cs.gridTemplateColumns.trim().split(/\\s+/).length,'
        . '   gridWidth: Math.round(gr.width),'
        . '   capped: gr.width <= 360.5,'
        . '   gridCentered: Math.abs(centerOf(grid) - cardCenter) <= 2,'
        . '   vertical: links.length === 3 && links.every(function (a) { return getComputedStyle(a).flexDirection === "column"; }),'
        . '   centered: links.length === 3 && links.every(function (a) { var c = centerOf(a); var e = a.querySelector(".trophy-emblem"); var n = a.querySelector(".trophy-name"); return !!e && !!n && Math.abs(centerOf(e) - c) <= 2 && Math.abs(centerOf(n) - c) <= 2; }),'
        . '   kickerCentered: !!kicker && Math.abs(centerOf(kicker) - cardCenter) <= 2,'
        . '   stacked: tiles.length === 3 && tiles[1].getBoundingClientRect().top >= tiles[0].getBoundingClientRect().bottom - 0.5 && tiles[2].getBoundingClientRect().top >= tiles[1].getBoundingClientRect().bottom - 0.5,'
        . '   docWidth: document.documentElement.scrollWidth, innerWidth: window.innerWidth'
        . ' };'
        . '})()'
    );
    pb_check('Trophäen-Vitrine bleibt bei 700 px mittig, höchstens 360 px breit und ohne Überlauf',
        is_array($tabletTrophies)
        && (int)($tabletTrophies['columns'] ?? 0) === 1
        && !empty($tabletTrophies['capped'])
        && !empty($tabletTrophies['gridCentered'])
        && !empty($tabletTrophies['vertical'])
        && !empty($tabletTrophies['centered'])
        && !empty($tabletTrophies['kickerCentered'])
        && !empty($tabletTrophies['stacked'])
        && (int)($tabletTrophies['docWidth'] ?? 9999) <= (int)($tabletTrophies['innerWidth'] ?? 0) + 1,
        json_encode($tabletTrophies, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);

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

    // Für die Vorschau: Titel, zweite Deko, Lieblingsspiel-Pin und zwei Vitrinen-Stile zusätzlich ausrüsten.
    dbq('INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "vitrine_glass", "cosmetic", 0, NOW())', [$userId]);
    dbq('INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "vitrine_gold", "cosmetic", 0, NOW())', [$userId]);
    dbq('INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "title_tinkerer", "cosmetic", 0, NOW())', [$userId]);
    dbq('INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "decor_bonsai", "cosmetic", 0, NOW())', [$userId]);
    dbq('INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "showcase_pin", "cosmetic", 0, NOW())', [$userId]);
    store_clear_cache();
    $pvTitleEquip = store_equip_cosmetic(db_row('SELECT * FROM users WHERE id = ?', [$userId]), 'title_tinkerer');
    $pvPinEquip = store_equip_cosmetic(db_row('SELECT * FROM users WHERE id = ?', [$userId]), 'showcase_pin');
    $pvGameRow = db_row('SELECT id, name FROM games WHERE is_active = 1 ORDER BY id LIMIT 1');
    $pvPinGameId = (int)($pvGameRow['id'] ?? 0);
    $pvPinGameName = (string)($pvGameRow['name'] ?? '');
    $pvPinGameSet = $pvPinGameId > 0 ? store_set_showcase_game($userId, $pvPinGameId) : ['ok' => false];
    $pvSecondGame = db_row('SELECT id, name FROM games WHERE is_active = 1 AND id <> ? ORDER BY id LIMIT 1', [$pvPinGameId]);
    $pvSecondGameId = (int)($pvSecondGame['id'] ?? 0);
    $pvSecondGameName = (string)($pvSecondGame['name'] ?? '');
    store_clear_cache();
    pb_check('Vorschau-Test: Titel, zweite Deko und Lieblingsspiel-Pin sind vorbereitet',
        !empty($pvTitleEquip['ok']) && !empty($pvPinEquip['ok']) && !empty($pvPinGameSet['ok'])
        && $pvPinGameId > 0 && $pvSecondGameId > 0
        && user_owns($userId, 'title_tinkerer') && user_owns($userId, 'decor_bonsai') && user_owns($userId, 'showcase_pin'),
        json_encode([$pvTitleEquip, $pvPinEquip, $pvPinGameSet, $pvPinGameName, $pvSecondGameName], JSON_UNESCAPED_UNICODE));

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

    // Reiter im Profil-Editor: Look ist Standard, Vitrine und Konto sind verborgen.
    $editorTabsDefault = $cdp->evaluate(
        '(function () {'
        . ' var tablist = document.querySelector("[data-pe-tabs]");'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' if (!tablist || !overlay) return null;'
        . ' var box = overlay.querySelector(".profile-edit-box");'
        . ' var tabs = Array.prototype.slice.call(tablist.querySelectorAll("[data-pe-tab]"));'
        . ' var panel = function (key) { return overlay.querySelector("[data-pe-panel=\\"" + key + "\\"]"); };'
        . ' var visible = function (el) { if (!el || el.hidden) return false; var r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0; };'
        . ' var look = panel("look"), vitrine = panel("vitrine"), konto = panel("konto");'
        . ' var lookSections = look ? Array.prototype.map.call(look.querySelectorAll(".pe-section h4"), function (h) { return h.textContent.replace(/\\s+/g, " ").trim(); }) : [];'
        . ' var kontoLinks = konto ? Array.prototype.map.call(konto.querySelectorAll("a[href]"), function (a) { return a.getAttribute("href") || ""; }) : [];'
        . ' var preview = overlay.querySelector(".pe-preview-profile");'
        . ' return {'
        . '   role: tablist.getAttribute("role"), label: tablist.getAttribute("aria-label"), keysAttr: tablist.getAttribute("data-pe-tab-keys"),'
        . '   labels: tabs.map(function (t) { return t.textContent.replace(/\\s+/g, " ").trim(); }),'
        . '   keys: tabs.map(function (t) { return t.getAttribute("data-pe-tab"); }),'
        . '   roles: tabs.map(function (t) { return t.getAttribute("role"); }),'
        . '   selected: tabs.map(function (t) { return t.getAttribute("aria-selected"); }),'
        . '   active: tabs.map(function (t) { return t.classList.contains("is-active"); }),'
        . '   tabindex: tabs.map(function (t) { return t.getAttribute("tabindex"); }),'
        . '   controlsOk: tabs.length === 3 && tabs.every(function (t) { return !!document.getElementById(t.getAttribute("aria-controls")); }),'
        . '   panelRolesOk: [look, vitrine, konto].every(function (p) { return !!p && p.getAttribute("role") === "tabpanel"; }),'
        . '   panelLabels: [look, vitrine, konto].map(function (p) { return p ? p.getAttribute("aria-labelledby") : ""; }),'
        . '   lookVisible: visible(look), vitrineVisible: visible(vitrine), kontoVisible: visible(konto),'
        . '   lookHasAvatar: !!(look && look.querySelector("button[data-preview-avatar]")),'
        . '   lookHasDecor: lookSections.indexOf("Profil-Deko") !== -1,'
        . '   lookHasPin: !!(look && look.querySelector("[data-preview-pin-select]")),'
        . '   lookHasFavorites: !!(look && look.querySelector("#showcase-game")),'
        . '   lookHasStyle: !!(look && look.querySelector("[data-preview-equip=\\"trophy_style\\"]")),'
        . '   lookHasShowcase: !!(look && look.querySelector("#trophy-vitrine")),'
        . '   vitrineHasStyle: !!(vitrine && vitrine.querySelector("[data-preview-equip=\\"trophy_style\\"]")),'
        . '   vitrineHasShowcase: !!(vitrine && vitrine.querySelector("#trophy-vitrine")),'
        . '   kontoHasSettings: kontoLinks.some(function (h) { return h.indexOf("settings.php") !== -1; }),'
        . '   kontoHasVisibility: kontoLinks.some(function (h) { return h.indexOf("settings.php#inventar-sichtbarkeit") !== -1; }),'
        . '   kontoHint: konto ? konto.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   previewOutside: !!preview && !overlay.querySelector("[data-pe-panel] .pe-preview-profile"),'
        . '   tabsBeforePreview: !!(preview && (tablist.compareDocumentPosition(preview) & Node.DOCUMENT_POSITION_FOLLOWING)),'
        . '   previewBeforePanels: !!(preview && look && (preview.compareDocumentPosition(look) & Node.DOCUMENT_POSITION_FOLLOWING)),'
        . '   headVisible: (function () { var h = overlay.querySelector(".profile-edit-head"); if (!h || !box) return false; var r = h.getBoundingClientRect(); var br = box.getBoundingClientRect(); return r.height > 0 && r.top >= br.top - 1 && r.top <= br.bottom; })(),'
        . '   url: location.search, scrollTop: box ? box.scrollTop : -1'
        . ' };'
        . '})()'
    );
    pb_check('Profil-Editor startet im Reiter Look und hält Vitrine und Konto verborgen',
        is_array($editorTabsDefault)
        && ($editorTabsDefault['role'] ?? '') === 'tablist'
        && ($editorTabsDefault['label'] ?? '') === 'Profil-Editor'
        && ($editorTabsDefault['keysAttr'] ?? '') === 'look,vitrine,konto'
        && ($editorTabsDefault['labels'] ?? []) === ['Look', 'Vitrine', 'Konto']
        && ($editorTabsDefault['keys'] ?? []) === ['look', 'vitrine', 'konto']
        && ($editorTabsDefault['roles'] ?? []) === ['tab', 'tab', 'tab']
        && ($editorTabsDefault['selected'] ?? []) === ['true', 'false', 'false']
        && ($editorTabsDefault['active'] ?? []) === [true, false, false]
        && ($editorTabsDefault['tabindex'] ?? []) === ['0', '-1', '-1']
        && !empty($editorTabsDefault['controlsOk'])
        && !empty($editorTabsDefault['panelRolesOk'])
        && ($editorTabsDefault['panelLabels'] ?? []) === ['pe-tab-look', 'pe-tab-vitrine', 'pe-tab-konto']
        && !empty($editorTabsDefault['lookVisible'])
        && ($editorTabsDefault['vitrineVisible'] ?? true) === false
        && ($editorTabsDefault['kontoVisible'] ?? true) === false
        && !empty($editorTabsDefault['lookHasAvatar'])
        && !empty($editorTabsDefault['lookHasDecor'])
        && !empty($editorTabsDefault['lookHasPin'])
        && !empty($editorTabsDefault['lookHasFavorites'])
        && ($editorTabsDefault['lookHasStyle'] ?? true) === false
        && ($editorTabsDefault['lookHasShowcase'] ?? true) === false
        && !empty($editorTabsDefault['vitrineHasStyle'])
        && !empty($editorTabsDefault['vitrineHasShowcase'])
        && !empty($editorTabsDefault['kontoHasSettings'])
        && !empty($editorTabsDefault['kontoHasVisibility'])
        && str_contains((string)($editorTabsDefault['kontoHint'] ?? ''), 'Einstellungen')
        && !empty($editorTabsDefault['previewOutside'])
        && !empty($editorTabsDefault['tabsBeforePreview'])
        && !empty($editorTabsDefault['previewBeforePanels'])
        && !empty($editorTabsDefault['headVisible'])
        && ($editorTabsDefault['url'] ?? '') === '?edit=1'
        && (int)($editorTabsDefault['scrollTop'] ?? -1) === 0,
        json_encode($editorTabsDefault, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $editorTabsClick = $cdp->evaluate(
        '(function () {'
        . ' var tablist = document.querySelector("[data-pe-tabs]");'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' if (!tablist || !overlay) return null;'
        . ' var box = overlay.querySelector(".profile-edit-box");'
        . ' var tabs = Array.prototype.slice.call(tablist.querySelectorAll("[data-pe-tab]"));'
        . ' var panel = function (key) { return overlay.querySelector("[data-pe-panel=\\"" + key + "\\"]"); };'
        . ' var shown = function (el) { if (!el || el.hidden) return false; var r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0; };'
        . ' var inView = function (el) { if (!el || el.hidden || !box) return false; var r = el.getBoundingClientRect(); var br = box.getBoundingClientRect(); return r.width > 0 && r.height > 0 && r.bottom > br.top + 1 && r.top < br.bottom - 1; };'
        . ' var state = function () { return {'
        . '   visible: ["look", "vitrine", "konto"].filter(function (k) { return shown(panel(k)); }).join(","),'
        . '   selected: tabs.map(function (t) { return t.getAttribute("aria-selected"); }).join(","),'
        . '   tabindex: tabs.map(function (t) { return t.getAttribute("tabindex"); }).join(","),'
        . '   active: tabs.map(function (t) { return t.classList.contains("is-active") ? "1" : "0"; }).join(","),'
        . '   url: location.search, tab: (/[?&]tab=([a-z]+)/.exec(location.search) || ["", ""])[1],'
        . '   scrollTop: box ? box.scrollTop : -1,'
        . '   headInView: inView(overlay.querySelector(".profile-edit-head")),'
        . '   previewInView: inView(document.getElementById("profile-preview")) }; };'
        . ' var out = {};'
        . ' if (box) box.scrollTop = 0;'
        . ' tabs[1].click();'
        . ' out.vitrine = state();'
        . ' out.vitrine.showcaseInView = inView(document.getElementById("trophy-vitrine"));'
        . ' var styleTile = overlay.querySelector("[data-pe-panel=\\"vitrine\\"] [data-preview-equip=\\"trophy_style\\"]");'
        . ' out.vitrine.stylePanel = !!styleTile && styleTile.closest("[data-pe-panel]") === panel("vitrine");'
        . ' tabs[2].click();'
        . ' out.konto = state();'
        . ' var settingsLink = overlay.querySelector("[data-pe-panel=\\"konto\\"] a[href*=\\"settings.php\\"]");'
        . ' out.konto.settingsInView = inView(settingsLink);'
        . ' out.konto.settingsLink = settingsLink ? { text: settingsLink.textContent.replace(/\\s+/g, " ").trim(), href: settingsLink.getAttribute("href") || "" } : null;'
        . ' tabs[0].click();'
        . ' out.look = state();'
        . ' out.look.avatarInView = inView(overlay.querySelector("[data-pe-panel=\\"look\\"] button[data-preview-avatar]"));'
        . ' return out;'
        . '})()'
    );
    pb_check('Klick auf Vitrine zeigt die Trophäen-Vitrine sofort ohne Scrollen',
        is_array($editorTabsClick)
        && ($editorTabsClick['vitrine']['visible'] ?? '') === 'vitrine'
        && ($editorTabsClick['vitrine']['selected'] ?? '') === 'false,true,false'
        && ($editorTabsClick['vitrine']['tabindex'] ?? '') === '-1,0,-1'
        && ($editorTabsClick['vitrine']['active'] ?? '') === '0,1,0'
        && ($editorTabsClick['vitrine']['url'] ?? '') === '?edit=1&tab=vitrine'
        && ($editorTabsClick['vitrine']['tab'] ?? '') === 'vitrine'
        && (int)($editorTabsClick['vitrine']['scrollTop'] ?? -1) === 0
        && !empty($editorTabsClick['vitrine']['headInView'])
        && !empty($editorTabsClick['vitrine']['previewInView'])
        && !empty($editorTabsClick['vitrine']['showcaseInView'])
        && !empty($editorTabsClick['vitrine']['stylePanel']),
        json_encode($editorTabsClick['vitrine'] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    pb_check('Klick auf Konto zeigt die Links zu den Konto-Einstellungen sofort',
        is_array($editorTabsClick)
        && ($editorTabsClick['konto']['visible'] ?? '') === 'konto'
        && ($editorTabsClick['konto']['selected'] ?? '') === 'false,false,true'
        && ($editorTabsClick['konto']['tabindex'] ?? '') === '-1,-1,0'
        && ($editorTabsClick['konto']['active'] ?? '') === '0,0,1'
        && ($editorTabsClick['konto']['url'] ?? '') === '?edit=1&tab=konto'
        && ($editorTabsClick['konto']['tab'] ?? '') === 'konto'
        && (int)($editorTabsClick['konto']['scrollTop'] ?? -1) === 0
        && !empty($editorTabsClick['konto']['previewInView'])
        && !empty($editorTabsClick['konto']['settingsInView'])
        && str_contains((string)($editorTabsClick['konto']['settingsLink']['text'] ?? ''), 'Einstellungen')
        && str_contains((string)($editorTabsClick['konto']['settingsLink']['href'] ?? ''), 'settings.php'),
        json_encode($editorTabsClick['konto'] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    pb_check('Klick zurück auf Look zeigt Avatarfarben und Kosmetik wieder ohne Scrollen',
        is_array($editorTabsClick)
        && ($editorTabsClick['look']['visible'] ?? '') === 'look'
        && ($editorTabsClick['look']['selected'] ?? '') === 'true,false,false'
        && ($editorTabsClick['look']['tabindex'] ?? '') === '0,-1,-1'
        && ($editorTabsClick['look']['active'] ?? '') === '1,0,0'
        && ($editorTabsClick['look']['url'] ?? '') === '?edit=1&tab=look'
        && ($editorTabsClick['look']['tab'] ?? '') === 'look'
        && (int)($editorTabsClick['look']['scrollTop'] ?? -1) === 0
        && !empty($editorTabsClick['look']['headInView'])
        && !empty($editorTabsClick['look']['previewInView'])
        && !empty($editorTabsClick['look']['avatarInView']),
        json_encode($editorTabsClick['look'] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $editorTabsKeys = $cdp->evaluate(
        '(function () {'
        . ' var tablist = document.querySelector("[data-pe-tabs]");'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' if (!tablist || !overlay) return null;'
        . ' var tabs = Array.prototype.slice.call(tablist.querySelectorAll("[data-pe-tab]"));'
        . ' var panel = function (key) { return overlay.querySelector("[data-pe-panel=\\"" + key + "\\"]"); };'
        . ' var press = function (key) {'
        . '   var target = document.activeElement && document.activeElement.getAttribute && document.activeElement.getAttribute("data-pe-tab") ? document.activeElement : tabs[0];'
        . '   target.dispatchEvent(new KeyboardEvent("keydown", { key: key, bubbles: true, cancelable: true }));'
        . '   return {'
        . '     focus: (document.activeElement && document.activeElement.getAttribute && document.activeElement.getAttribute("data-pe-tab")) || "",'
        . '     visible: ["look", "vitrine", "konto"].filter(function (k) { return shown(panel(k)); }).join(","),'
        . '     selected: tabs.filter(function (t) { return t.getAttribute("aria-selected") === "true"; }).map(function (t) { return t.getAttribute("data-pe-tab"); }).join(","),'
        . '     tabindex: tabs.filter(function (t) { return t.getAttribute("tabindex") === "0"; }).map(function (t) { return t.getAttribute("data-pe-tab"); }).join(","),'
        . '     urlTab: (/[?&]tab=([a-z]+)/.exec(location.search) || ["", ""])[1] };'
        . ' };'
        . ' function shown(el) { if (!el || el.hidden) return false; var r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0; }'
        . ' tabs[0].focus(); var out = {};'
        . ' out.right1 = press("ArrowRight");'
        . ' out.right2 = press("ArrowRight");'
        . ' out.left = press("ArrowLeft");'
        . ' out.home = press("Home");'
        . ' out.leftWrap = press("ArrowLeft");'
        . ' out.end = press("End");'
        . ' out.home2 = press("Home");'
        . ' var spaceEvent = new KeyboardEvent("keydown", { key: " ", bubbles: true, cancelable: true });'
        . ' tabs[0].dispatchEvent(spaceEvent);'
        . ' out.spacePrevented = spaceEvent.defaultPrevented;'
        . ' return out;'
        . '})()'
    );
    $tabStep = static fn(string $focus, string $visible, string $selected, string $tabindex, string $urlTab): array => [
        'focus' => $focus, 'visible' => $visible, 'selected' => $selected, 'tabindex' => $tabindex, 'urlTab' => $urlTab,
    ];
    pb_check('Pfeiltasten, Pos1 und Ende wechseln die Reiter und führen den Fokus mit',
        is_array($editorTabsKeys)
        && ($editorTabsKeys['right1'] ?? null) === $tabStep('vitrine', 'vitrine', 'vitrine', 'vitrine', 'vitrine')
        && ($editorTabsKeys['right2'] ?? null) === $tabStep('konto', 'konto', 'konto', 'konto', 'konto')
        && ($editorTabsKeys['left'] ?? null) === $tabStep('vitrine', 'vitrine', 'vitrine', 'vitrine', 'vitrine')
        && ($editorTabsKeys['home'] ?? null) === $tabStep('look', 'look', 'look', 'look', 'look')
        && ($editorTabsKeys['leftWrap'] ?? null) === $tabStep('konto', 'konto', 'konto', 'konto', 'konto')
        && ($editorTabsKeys['end'] ?? null) === $tabStep('konto', 'konto', 'konto', 'konto', 'konto')
        && ($editorTabsKeys['home2'] ?? null) === $tabStep('look', 'look', 'look', 'look', 'look')
        && ($editorTabsKeys['spacePrevented'] ?? false) === true,
        json_encode($editorTabsKeys, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Direktaufruf: ?tab=vitrine wählt den Reiter schon auf dem Server.
    $cdp->navigate($baseUrl . '/profile.php?edit=1&tab=vitrine', '/profile.php');
    chrome_test_wait($cdp, '(function () { return document.readyState === "complete" && !!document.getElementById("trophy-vitrine") && !!window.NexusProfileTabs && window.NexusProfileTabs.active() === "vitrine"; })()', 15, 'Editor mit Reiter Vitrine');
    usleep(250000);
    $editorTabsDirect = $cdp->evaluate(
        '(function () {'
        . ' var tablist = document.querySelector("[data-pe-tabs]");'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' if (!tablist || !overlay) return null;'
        . ' var box = overlay.querySelector(".profile-edit-box");'
        . ' var tabs = Array.prototype.slice.call(tablist.querySelectorAll("[data-pe-tab]"));'
        . ' var visible = function (key) { var el = overlay.querySelector("[data-pe-panel=\\"" + key + "\\"]"); if (!el || el.hidden) return false; var r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0; };'
        . ' return { url: location.search, hash: location.hash, active: window.NexusProfileTabs ? window.NexusProfileTabs.active() : "",'
        . '   selected: tabs.map(function (t) { return t.getAttribute("aria-selected"); }).join(","),'
        . '   tabindex: tabs.map(function (t) { return t.getAttribute("tabindex"); }).join(","),'
        . '   lookVisible: visible("look"), vitrineVisible: visible("vitrine"), kontoVisible: visible("konto"),'
        . '   scrollTop: box ? box.scrollTop : -1 };'
        . '})()'
    );
    pb_check('Direktaufruf mit ?tab=vitrine öffnet den Editor im Reiter Vitrine',
        is_array($editorTabsDirect)
        && ($editorTabsDirect['url'] ?? '') === '?edit=1&tab=vitrine'
        && ($editorTabsDirect['hash'] ?? 'x') === ''
        && ($editorTabsDirect['active'] ?? '') === 'vitrine'
        && ($editorTabsDirect['selected'] ?? '') === 'false,true,false'
        && ($editorTabsDirect['tabindex'] ?? '') === '-1,0,-1'
        && ($editorTabsDirect['lookVisible'] ?? true) === false
        && !empty($editorTabsDirect['vitrineVisible'])
        && ($editorTabsDirect['kontoVisible'] ?? true) === false
        && (int)($editorTabsDirect['scrollTop'] ?? -1) === 0,
        json_encode($editorTabsDirect, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Sprungziel ohne Reiter-Angabe: eigener Reiter wird aktiviert und angesteuert.
    $cdp->navigate($baseUrl . '/profile.php?edit=1#trophy-vitrine', '/profile.php');
    chrome_test_wait($cdp, '(function () { return document.readyState === "complete" && window.NexusProfileTabs && window.NexusProfileTabs.active() === "vitrine" && location.search.indexOf("tab=vitrine") !== -1; })()', 15, 'Editor-Sprungziel im Reiter Vitrine');
    usleep(300000);
    $editorTabsDeep = $cdp->evaluate(
        '(function () {'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' var box = overlay ? overlay.querySelector(".profile-edit-box") : null;'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var preview = document.getElementById("profile-preview");'
        . ' if (!overlay || !box || !section || !preview) return null;'
        . ' var panel = overlay.querySelector("[data-pe-panel=\\"vitrine\\"]");'
        . ' var sr = section.getBoundingClientRect(); var pr = preview.getBoundingClientRect(); var br = box.getBoundingClientRect();'
        . ' return { url: location.search, hash: location.hash, active: window.NexusProfileTabs ? window.NexusProfileTabs.active() : "",'
        . '   panelVisible: !!panel && !panel.hidden && panel.getBoundingClientRect().height > 0,'
        . '   lookHidden: (function () { var p = overlay.querySelector("[data-pe-panel=\\"look\\"]"); return !!p && p.hidden; })(),'
        . '   sectionVisible: sr.height > 0 && sr.top >= pr.bottom - 1 && sr.top < br.bottom - 80,'
        . '   sectionTop: Math.round(sr.top - br.top), previewBottom: Math.round(pr.bottom - br.top), scrollTop: Math.round(box.scrollTop) };'
        . '})()'
    );
    pb_check('Sprungziel #trophy-vitrine öffnet den Reiter Vitrine und zeigt den Abschnitt unter der Vorschau',
        is_array($editorTabsDeep)
        && ($editorTabsDeep['url'] ?? '') === '?edit=1&tab=vitrine'
        && ($editorTabsDeep['hash'] ?? '') === '#trophy-vitrine'
        && ($editorTabsDeep['active'] ?? '') === 'vitrine'
        && !empty($editorTabsDeep['panelVisible'])
        && !empty($editorTabsDeep['lookHidden'])
        && !empty($editorTabsDeep['sectionVisible']),
        json_encode($editorTabsDeep, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Schließen und Wiederöffnen über den Profil-Knopf behält den aktiven Reiter.
    $editorTabsReopen = $cdp->evaluate(
        '(function () {'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' var box = overlay ? overlay.querySelector(".profile-edit-box") : null;'
        . ' if (!overlay || !box) return null;'
        . ' var close = overlay.querySelector("[data-profile-edit-close]");'
        . ' var open = document.getElementById("profile-edit-open");'
        . ' if (!close || !open) return null;'
        . ' var active = function () { return window.NexusProfileTabs ? window.NexusProfileTabs.active() : ""; };'
        . ' close.click();'
        . ' var closed = { open: overlay.classList.contains("open"), search: location.search, hash: location.hash, active: active() };'
        . ' open.click();'
        . ' var panel = overlay.querySelector("[data-pe-panel=\\"vitrine\\"]");'
        . ' var shown = !!panel && !panel.hidden && panel.getBoundingClientRect().height > 0;'
        . ' var focusInside = !!document.activeElement && overlay.contains(document.activeElement);'
        . ' return { closed: closed, open: overlay.classList.contains("open"), search: location.search, hash: location.hash, active: active(), panelVisible: shown, focusInside: focusInside };'
        . '})()'
    );
    pb_check('Schließen und Wiederöffnen des Editors behält den Reiter Vitrine in URL und Anzeige',
        is_array($editorTabsReopen)
        && ($editorTabsReopen['closed']['open'] ?? true) === false
        && ($editorTabsReopen['closed']['search'] ?? 'x') === ''
        && ($editorTabsReopen['closed']['hash'] ?? 'x') === ''
        && ($editorTabsReopen['closed']['active'] ?? '') === 'vitrine'
        && ($editorTabsReopen['open'] ?? false) === true
        && ($editorTabsReopen['search'] ?? '') === '?edit=1&tab=vitrine'
        && ($editorTabsReopen['hash'] ?? 'x') === ''
        && ($editorTabsReopen['active'] ?? '') === 'vitrine'
        && !empty($editorTabsReopen['panelVisible'])
        && !empty($editorTabsReopen['focusInside']),
        json_encode($editorTabsReopen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Deep-Link von games.php: #showcase-game bleibt im Reiter Look und wird unter der Vorschau sichtbar.
    $cdp->navigate($baseUrl . '/profile.php?edit=1#showcase-game', '/profile.php');
    chrome_test_wait($cdp, '(function () { return document.readyState === "complete" && !!document.getElementById("showcase-game") && window.NexusProfileTabs && window.NexusProfileTabs.active() === "look" && location.search.indexOf("tab=look") !== -1; })()', 15, 'Editor-Sprungziel im Reiter Look');
    usleep(300000);
    $editorTabsGameDeep = $cdp->evaluate(
        '(function () {'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' var box = overlay ? overlay.querySelector(".profile-edit-box") : null;'
        . ' var select = document.getElementById("showcase-game");'
        . ' var preview = document.getElementById("profile-preview");'
        . ' if (!overlay || !box || !select || !preview) return null;'
        . ' var panel = function (key) { var el = overlay.querySelector("[data-pe-panel=\\"" + key + "\\"]"); return !!el && !el.hidden && el.getBoundingClientRect().height > 0; };'
        . ' var sr = select.getBoundingClientRect(); var pr = preview.getBoundingClientRect(); var br = box.getBoundingClientRect();'
        . ' return { search: location.search, hash: location.hash, active: window.NexusProfileTabs ? window.NexusProfileTabs.active() : "",'
        . '   lookVisible: panel("look"), vitrineHidden: !panel("vitrine"), kontoHidden: !panel("konto"),'
        . '   selectVisible: sr.height > 0 && sr.top >= pr.bottom - 1 && sr.top < br.bottom - 80, scrollTop: Math.round(box.scrollTop) };'
        . '})()'
    );
    pb_check('Sprungziel #showcase-game bleibt im Reiter Look und zeigt das Lieblingsspiel unter der Vorschau',
        is_array($editorTabsGameDeep)
        && ($editorTabsGameDeep['search'] ?? '') === '?edit=1&tab=look'
        && ($editorTabsGameDeep['hash'] ?? '') === '#showcase-game'
        && ($editorTabsGameDeep['active'] ?? '') === 'look'
        && !empty($editorTabsGameDeep['lookVisible'])
        && !empty($editorTabsGameDeep['vitrineHidden'])
        && !empty($editorTabsGameDeep['kontoHidden'])
        && !empty($editorTabsGameDeep['selectVisible']),
        json_encode($editorTabsGameDeep, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $cdp->navigate($baseUrl . '/profile.php?edit=1', '/profile.php');
    chrome_test_wait($cdp, '(function () { return document.readyState === "complete" && !!document.getElementById("profile-preview") && window.NexusProfileTabs && window.NexusProfileTabs.active() === "look"; })()', 15, 'Editor zurück im Reiter Look');
    usleep(250000);

    $pvInitial = $cdp->evaluate(
        '(function () {'
        . ' var root = document.getElementById("profile-preview");'
        . ' if (!root) return null;'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' var box = overlay ? overlay.querySelector(".profile-edit-box") : null;'
        . ' var view = root.querySelector("[data-preview-view]");'
        . ' var card = root.querySelector(".pe-preview-card");'
        . ' var decor = root.querySelector("[data-preview-decor]");'
        . ' var avatar = root.querySelector("[data-preview-avatar-el]");'
        . ' var name = root.querySelector("[data-preview-name]");'
        . ' var title = root.querySelector("[data-preview-title]");'
        . ' var pinRow = root.querySelector("[data-preview-pin-row]");'
        . ' var pinText = root.querySelector("[data-preview-pin-text]");'
        . ' var trophies = root.querySelector("[data-preview-trophies]");'
        . ' var tiles = Array.prototype.slice.call(root.querySelectorAll(".pe-pv-trophy"));'
        . ' var mainHead = document.querySelector("main.profile-view .profile-head");'
        . ' var firstCard = document.querySelector(".profile-card");'
        . ' var mainView = document.querySelector("main.profile-view");'
        . ' var cs = function (el, pseudo) { return el ? getComputedStyle(el, pseudo || null) : null; };'
        . ' var meta = root.querySelector(".pe-pv-meta");'
        . ' var xp = root.querySelector(".pe-pv-xp");'
        . ' var bar = root.querySelector(".pe-pv-progress .bar");'
        . ' var caption = root.querySelector(".pe-preview-caption");'
        . ' return {'
        . '   inOverlay: !!(overlay && overlay.contains(root)), inBox: !!(box && box.contains(root)),'
        . '   outsideMain: !root.closest("main"),'
        . '   mainFirst: !!(firstCard && !firstCard.classList.contains("pe-preview-card")),'
        . '   mainHasPreviewClass: !!(mainHead && mainHead.closest(".pe-preview-view")),'
        . '   caption: caption ? caption.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   position: cs(root).position,'
        . '   viewClass: view ? view.className : "",'
        . '   cardBg: card ? cs(card).backgroundImage : "", cardOverflow: card ? cs(card).overflow : "",'
        . '   decorClass: decor ? decor.className : "", decorHidden: decor ? decor.hidden : null,'
        . '   decorFrontBg: decor ? cs(decor.querySelector(".pd-front")).backgroundImage : "",'
        . '   decorZ: decor ? cs(decor).zIndex : "", headZ: cs(root.querySelector(".pe-pv-head")).zIndex,'
        . '   headPos: cs(root.querySelector(".pe-pv-head")).position,'
        . '   trophiesZ: cs(root.querySelector(".pe-pv-trophies")).zIndex,'
        . '   avatarClass: avatar ? avatar.className : "", avatarText: avatar ? avatar.textContent.trim() : "",'
        . '   avatarSize: avatar ? Math.round(avatar.getBoundingClientRect().width) : 0,'
        . '   nameClass: name ? name.className : "", nameText: name ? name.textContent.trim() : "",'
        . '   titleHidden: title ? title.hidden : null, titleText: title ? title.textContent.trim() : "",'
        . '   pinHidden: pinRow ? pinRow.hidden : null, pinText: pinText ? pinText.textContent.trim() : "",'
        . '   rootLinks: root.querySelectorAll("a").length,'
        . '   metaText: meta ? meta.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   xpText: xp ? xp.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   barWidth: bar ? bar.style.width : "",'
        . '   trophiesHidden: trophies ? trophies.hidden : null, trophyCount: tiles.length,'
        . '   trophyNames: tiles.map(function (li) { var n = li.querySelector(".pe-pv-trophy-name"); return n ? n.textContent.trim() : ""; }),'
        . '   trophyIcons: tiles.map(function (li) { var n = li.querySelector(".pe-pv-emblem"); var s = n ? n.querySelector("svg.ach-symbol") : null; return s ? (s.getAttribute("data-ach-icon") || "") : ""; }),'
        . '   trophyGames: tiles.map(function (li) { var n = li.querySelector(".pe-pv-trophy-game"); return n ? n.textContent.trim() : ""; }),'
        . '   rareBadges: root.querySelectorAll(".pe-pv-rare").length,'
        . '   focusable: root.querySelectorAll("a, button, input, select, textarea, [tabindex]").length,'
        . '   mainNames: Array.prototype.map.call(document.querySelectorAll(".profile-head .profile-trophies .trophy-tile .trophy-name"), function (n) { return n.textContent.trim(); }),'
        . '   mainAvatarClass: mainHead && mainHead.querySelector(".avatar") ? mainHead.querySelector(".avatar").className : "",'
        . '   mainHasTheme: !!(mainView && mainView.classList.contains("theme-roses") && mainView.classList.contains("has-decor")),'
        . '   mainTitle: mainHead && mainHead.querySelector(".profile-title") ? mainHead.querySelector(".profile-title").textContent.trim() : ""'
        . ' };'
        . '})()'
    );
    pb_check('Vorschau im Editor zeigt den Profilkopf wie für andere: Rahmen, Theme, Deko, Titel, Namenseffekt, Pin und Vitrine',
        is_array($pvInitial)
        && !empty($pvInitial['inOverlay']) && !empty($pvInitial['inBox']) && !empty($pvInitial['outsideMain'])
        && !empty($pvInitial['mainFirst']) && empty($pvInitial['mainHasPreviewClass'])
        && str_contains((string)($pvInitial['caption'] ?? ''), 'Vorschau')
        && str_contains((string)($pvInitial['caption'] ?? ''), 'So sehen andere deinen Profilkopf')
        && ($pvInitial['position'] ?? '') === 'sticky'
        && ($pvInitial['viewClass'] ?? '') === 'profile-view pe-preview-view has-theme theme-roses has-decor'
        && str_contains((string)($pvInitial['cardBg'] ?? ''), 'radial-gradient')
        && ($pvInitial['cardOverflow'] ?? '') === 'hidden'
        && str_contains((string)($pvInitial['decorClass'] ?? ''), 'decor-fable')
        && ($pvInitial['decorHidden'] ?? true) === false
        && str_contains((string)($pvInitial['decorFrontBg'] ?? ''), 'decor-front-640.webp')
        && ($pvInitial['decorZ'] ?? '') === '2' && ($pvInitial['headZ'] ?? '') === '3'
        && ($pvInitial['headPos'] ?? '') === 'relative' && ($pvInitial['trophiesZ'] ?? '') === '3'
        && ($pvInitial['avatarClass'] ?? '') === 'avatar c14 pe-pv-avatar'
        && ($pvInitial['avatarText'] ?? '') === strtoupper(substr($username, 0, 1))
        && (int)($pvInitial['avatarSize'] ?? 0) >= 40
        && ($pvInitial['nameClass'] ?? '') === 'pe-pv-name'
        && ($pvInitial['nameText'] ?? '') === $username
        && ($pvInitial['titleHidden'] ?? true) === false && ($pvInitial['titleText'] ?? '') === 'Tüftler'
        && ($pvInitial['pinHidden'] ?? true) === false
        && ($pvInitial['pinText'] ?? '') === $pvPinGameName
        && (int)($pvInitial['rootLinks'] ?? -1) === 0
        && str_contains((string)($pvInitial['metaText'] ?? ''), 'Level 50')
        && str_contains((string)($pvInitial['metaText'] ?? ''), 'Rang')
        && str_contains((string)($pvInitial['metaText'] ?? ''), 'Mitglied seit')
        && str_contains((string)($pvInitial['metaText'] ?? ''), '0 S / 0 N / 0 U')
        && str_contains((string)($pvInitial['xpText'] ?? ''), 'XP bis Level 51')
        && ($pvInitial['barWidth'] ?? '') !== ''
        && ($pvInitial['trophiesHidden'] ?? true) === false
        && (int)($pvInitial['trophyCount'] ?? 0) === 3
        && ($pvInitial['trophyNames'] ?? []) === $trophyExpectedNames
        && ($pvInitial['trophyIcons'] ?? []) === $trophyPickIcons
        && count(array_filter((array)($pvInitial['trophyIcons'] ?? []), static fn($icon): bool => array_key_exists((string)$icon, achievement_icon_paths()))) === 3
        && count(array_filter((array)($pvInitial['trophyGames'] ?? []), static fn($g) => str_contains((string)$g, '·'))) === 3
        && (int)($pvInitial['rareBadges'] ?? -1) === $trophyRareCount
        && (int)($pvInitial['focusable'] ?? -1) === 0
        && ($pvInitial['mainNames'] ?? []) === $trophyExpectedNames
        && str_contains((string)($pvInitial['mainAvatarClass'] ?? ''), 'c14')
        && !str_contains((string)($pvInitial['mainAvatarClass'] ?? ''), 'pe-pv-avatar')
        && !empty($pvInitial['mainHasTheme'])
        && ($pvInitial['mainTitle'] ?? '') === 'Tüftler',
        json_encode($pvInitial, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $pvSticky = $cdp->evaluate(
        '(function () {'
        . ' var box = document.querySelector("#profile-edit.open .profile-edit-box");'
        . ' var root = document.getElementById("profile-preview");'
        . ' if (!box || !root) return null;'
        . ' var top = function () { return root.getBoundingClientRect().top - box.getBoundingClientRect().top; };'
        . ' box.scrollTop = 0; var before = top();'
        . ' box.scrollTop = 520; var after = top(); var scrollTop = box.scrollTop;'
        . ' var r = root.getBoundingClientRect(); var br = box.getBoundingClientRect();'
        . ' var visible = r.top >= br.top - 1 && r.bottom <= br.bottom + 1;'
        . ' var fits = box.scrollWidth <= box.clientWidth + 1;'
        . ' box.scrollTop = 0;'
        . ' return { sticky: getComputedStyle(root).position, before: before, after: after, scrollTop: scrollTop, visible: visible, fits: fits };'
        . '})()'
    );
    pb_check('Vorschau bleibt beim Scrollen im Editor oben stehen',
        is_array($pvSticky)
        && ($pvSticky['sticky'] ?? '') === 'sticky'
        && (int)($pvSticky['scrollTop'] ?? 0) >= 500
        && (float)($pvSticky['before'] ?? -999) > (float)($pvSticky['after'] ?? 999)
        && (float)($pvSticky['after'] ?? 999) >= -1 && (float)($pvSticky['after'] ?? 999) <= 40
        && !empty($pvSticky['visible']) && !empty($pvSticky['fits']),
        json_encode($pvSticky));

    $pvLive = $cdp->evaluate(
        '(function () {'
        . ' var root = document.getElementById("profile-preview");'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' if (!root || !overlay) return null;'
        . ' var view = root.querySelector("[data-preview-view]");'
        . ' var card = root.querySelector(".pe-preview-card");'
        . ' var decor = root.querySelector("[data-preview-decor]");'
        . ' var avatar = root.querySelector("[data-preview-avatar-el]");'
        . ' var name = root.querySelector("[data-preview-name]");'
        . ' var title = root.querySelector("[data-preview-title]");'
        . ' var pinRow = root.querySelector("[data-preview-pin-row]");'
        . ' var pinText = root.querySelector("[data-preview-pin-text]");'
        . ' var mainAvatar = document.querySelector("main.profile-view .profile-head .avatar");'
        . ' window.__pvBlock = function (e) { e.preventDefault(); };'
        . ' document.addEventListener("submit", window.__pvBlock, true);'
        . ' var cs = function (el, pseudo) { return el ? getComputedStyle(el, pseudo || null) : null; };'
        . ' var snap = function () {'
        . '   return { viewClass: view.className, decorClass: decor.className, decorHidden: decor.hidden,'
        . '     avatarClass: avatar.className, nameClass: name.className, nameBg: cs(name).backgroundImage,'
        . '     titleHidden: title.hidden, titleText: title.textContent.trim(),'
        . '     pinHidden: pinRow.hidden, pinText: pinText.textContent.trim(), cardBg: cs(card).backgroundImage,'
        . '     decorFrontBg: cs(decor.querySelector(".pd-front")).backgroundImage,'
        . '     mainAvatarClass: mainAvatar ? mainAvatar.className : "", url: location.href };'
        . ' };'
        . ' var out = { start: snap() };'
        . ' var click = function (sel) { var el = overlay.querySelector(sel); if (el) { el.click(); return true; } return false; };'
        . ' var avatarBtn = overlay.querySelector("button[data-preview-avatar][value=\\"a3\\"]");'
        . ' out.avatarBtn = avatarBtn ? avatarBtn.getAttribute("data-preview-avatar") : "";'
        . ' if (avatarBtn) avatarBtn.click();'
        . ' out.avatar = snap();'
        . ' out.frameClicked = click("[data-preview-equip=\\"avatar_frame\\"]"); out.frame = snap();'
        . ' out.effectClicked = click("[data-preview-equip=\\"name_effect\\"]"); out.effect = snap();'
        . ' out.themeClicked = click("[data-preview-equip=\\"profile_theme\\"]"); out.theme = snap();'
        . ' out.decorClicked = click("[data-preview-equip=\\"profile_decor\\"]"); out.decor = snap();'
        . ' out.titleClearClicked = click("[data-preview-clear=\\"title\\"]"); out.titleOff = snap();'
        . ' var select = overlay.querySelector("[data-preview-pin-select]");'
        . ' out.pinOptions = select ? Array.prototype.map.call(select.options, function (o) { return { value: o.value, text: o.textContent.trim() }; }) : [];'
        . ' if (select) {'
        . '   select.value = "0"; select.dispatchEvent(new Event("change", { bubbles: true })); out.pinAuto = snap();'
        . '   var other = Array.prototype.filter.call(select.options, function (o) { return o.value !== "0" && o.textContent.trim() !== out.start.pinText; })[0];'
        . '   out.otherPinName = other ? other.textContent.trim() : "";'
        . '   if (other) { select.value = other.value; select.dispatchEvent(new Event("change", { bubbles: true })); }'
        . '   out.pinOther = snap();'
        . ' }'
        . ' out.pinOffClicked = click("[data-preview-pin=\\"off\\"]"); out.pinOff = snap();'
        . ' return out;'
        . '})()'
    );
    pb_check('Auswahl im Editor aktualisiert die Vorschau sofort, ohne die Seite zu verlassen',
        is_array($pvLive)
        && str_contains((string)($pvLive['start']['url'] ?? ''), 'profile.php?edit=1')
        && ($pvLive['avatarBtn'] ?? '') === 'a3'
        && ($pvLive['avatar']['avatarClass'] ?? '') === 'avatar a3 pe-pv-avatar'
        && str_contains((string)($pvLive['avatar']['mainAvatarClass'] ?? ''), 'c14')
        && !str_contains((string)($pvLive['avatar']['mainAvatarClass'] ?? ''), 'pe-pv-avatar')
        && !empty($pvLive['frameClicked'])
        && ($pvLive['frame']['avatarClass'] ?? '') === 'avatar a3 frame-fable pe-pv-avatar'
        && !empty($pvLive['effectClicked'])
        && ($pvLive['effect']['nameClass'] ?? '') === 'name-effect-fable pe-pv-name'
        && str_contains((string)($pvLive['effect']['nameBg'] ?? ''), 'linear-gradient')
        && !empty($pvLive['themeClicked'])
        && ($pvLive['theme']['viewClass'] ?? '') === 'profile-view pe-preview-view has-theme theme-fable has-decor'
        && str_contains((string)($pvLive['theme']['cardBg'] ?? ''), 'fable/bg-1280.webp')
        && !empty($pvLive['decorClicked'])
        && ($pvLive['decor']['decorClass'] ?? '') === 'profile-decor decor-bonsai'
        && ($pvLive['decor']['decorHidden'] ?? true) === false
        && str_contains((string)($pvLive['decor']['decorFrontBg'] ?? ''), 'bonsai/decor-front-640.webp')
        && !empty($pvLive['titleClearClicked'])
        && ($pvLive['titleOff']['titleHidden'] ?? false) === true
        && ($pvLive['titleOff']['titleText'] ?? 'x') === ''
        && ($pvLive['pinOptions'][0]['value'] ?? '') === '0'
        && ($pvLive['pinOptions'][0]['text'] ?? '') === 'Automatisch: meistgespielt'
        && count($pvLive['pinOptions'] ?? []) >= 3
        && ($pvLive['pinAuto']['pinHidden'] ?? true) === false
        && ($pvLive['pinAuto']['pinText'] ?? '') === 'Lieblingsspiel'
        && ($pvLive['otherPinName'] ?? '') !== '' && ($pvLive['otherPinName'] ?? '') !== $pvPinGameName
        && in_array($pvLive['otherPinName'] ?? '', array_column((array)($pvLive['pinOptions'] ?? []), 'text'), true)
        && ($pvLive['pinOther']['pinHidden'] ?? true) === false
        && ($pvLive['pinOther']['pinText'] ?? '') === $pvSecondGameName
        && !empty($pvLive['pinOffClicked'])
        && ($pvLive['pinOff']['pinHidden'] ?? false) === true
        && ($pvLive['pinOff']['pinText'] ?? '') === $pvSecondGameName
        && ($pvLive['pinOff']['url'] ?? '') === ($pvLive['start']['url'] ?? 'x'),
        json_encode($pvLive, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $pvUnblock = $cdp->evaluate('(function () { document.removeEventListener("submit", window.__pvBlock, true); delete window.__pvBlock; return "ok"; })()');
    pb_check('Vorschau-Test hebt die Submit-Sperre wieder auf', $pvUnblock === 'ok');
    try {
        $cdp->evaluate(
            '(function () {'
            . ' var btn = document.querySelector("#profile-edit button[data-preview-avatar][value=\\"a3\\"]");'
            . ' if (!btn) return "fehlt"; window.__pvSaveMarker = "1"; btn.click(); return "ok";'
            . '})()'
        );
    } catch (Throwable $e) {
        // Die Navigation kann den Ausführungskontext schon geschlossen haben.
    }
    pb_check('Avatarfarbe speichern lädt den Editor mit gespeicherter Vorschau neu', chrome_test_wait(
        $cdp,
        '(function () { var root = document.getElementById("profile-preview"); var avatar = root ? root.querySelector("[data-preview-avatar-el]") : null;'
        . ' var box = document.querySelector("#profile-edit.open .profile-edit-box");'
        . ' var markerGone = !window.__pvSaveMarker;'
        . ' return markerGone && document.readyState === "complete" && !!avatar && avatar.classList.contains("a3")'
        . ' && !!box && box.scrollTop === 0 && location.search.indexOf("edit=1") !== -1; })()',
        15,
        'Avatar gespeichert'
    ));
    $pvSaved = $cdp->evaluate(
        '(function () {'
        . ' var root = document.getElementById("profile-preview");'
        . ' if (!root) return null;'
        . ' var view = root.querySelector("[data-preview-view]");'
        . ' var decor = root.querySelector("[data-preview-decor]");'
        . ' var avatar = root.querySelector("[data-preview-avatar-el]");'
        . ' var name = root.querySelector("[data-preview-name]");'
        . ' var title = root.querySelector("[data-preview-title]");'
        . ' var pinRow = root.querySelector("[data-preview-pin-row]");'
        . ' var pinText = root.querySelector("[data-preview-pin-text]");'
        . ' var tiles = Array.prototype.slice.call(root.querySelectorAll(".pe-pv-trophy"));'
        . ' return { avatarClass: avatar.className, viewClass: view.className, decorClass: decor.className, decorHidden: decor.hidden,'
        . '   nameClass: name.className, titleHidden: title.hidden, titleText: title.textContent.trim(), pinHidden: pinRow.hidden, pinText: pinText.textContent.trim(),'
        . '   names: tiles.map(function (li) { var n = li.querySelector(".pe-pv-trophy-name"); return n ? n.textContent.trim() : ""; }),'
        . '   mainAvatarClass: (document.querySelector("main.profile-view .profile-head .avatar") || { className: "" }).className };'
        . '})()'
    );
    pb_check('Nach dem Speichern zeigt die Vorschau den gespeicherten Stand statt der verworfenen Klicks',
        is_array($pvSaved)
        && ($pvSaved['avatarClass'] ?? '') === 'avatar a3 pe-pv-avatar'
        && ($pvSaved['viewClass'] ?? '') === 'profile-view pe-preview-view has-theme theme-roses has-decor'
        && ($pvSaved['decorClass'] ?? '') === 'profile-decor decor-fable' && ($pvSaved['decorHidden'] ?? true) === false
        && ($pvSaved['nameClass'] ?? '') === 'pe-pv-name'
        && ($pvSaved['titleHidden'] ?? true) === false && ($pvSaved['titleText'] ?? '') === 'Tüftler'
        && ($pvSaved['pinHidden'] ?? true) === false && ($pvSaved['pinText'] ?? '') === $pvPinGameName
        && ($pvSaved['names'] ?? []) === $trophyExpectedNames
        && str_contains((string)($pvSaved['mainAvatarClass'] ?? ''), 'a3')
        && (string)db_val('SELECT avatar FROM users WHERE id = ?', [$userId]) === 'a3',
        json_encode([$pvSaved, (string)db_val('SELECT avatar FROM users WHERE id = ?', [$userId])], JSON_UNESCAPED_UNICODE));

    $pvExtraRare = achievement_rarity($trophyExtraId, $rarityStatsNow);
    $pvExpectedRare = (int)$pvExtraRare['rare']
        + (int)achievement_rarity((int)$trophyPickIds[1], $rarityStatsNow)['rare']
        + (int)achievement_rarity((int)$trophyPickIds[2], $rarityStatsNow)['rare'];
    $pvPickerOpen = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var tile = section ? section.querySelector("[data-trophy-slot-open=\\"1\\"]") : null;'
        . ' if (!tile) return "fehlt"; tile.click(); return "ok";'
        . '})()'
    );
    usleep(150000);
    $pvPickerLive = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var root = document.getElementById("profile-preview");'
        . ' if (!section || !root) return null;'
        . ' var read = function () { var tiles = Array.prototype.slice.call(root.querySelectorAll(".pe-pv-trophy")); return {'
        . '   names: tiles.map(function (li) { var n = li.querySelector(".pe-pv-trophy-name"); return n ? n.textContent.trim() : ""; }),'
        . '   icons: tiles.map(function (li) { var n = li.querySelector(".pe-pv-emblem"); var s = n ? n.querySelector("svg.ach-symbol") : null; return s ? (s.getAttribute("data-ach-icon") || "") : ""; }),'
        . '   rendered: tiles.length > 0 && tiles.every(function (li) { var s = li.querySelector(".pe-pv-emblem svg.ach-symbol"); if (!s) return false; var u = s.querySelector("use"); var href = u ? (u.getAttribute("href") || "") : ""; var r = s.getBoundingClientRect(); return !!(href && document.querySelector(href) && r.width >= 8 && r.height >= 8); }),'
        . '   rare: root.querySelectorAll(".pe-pv-rare").length, hidden: root.querySelector("[data-preview-trophies]").hidden,'
        . '   hiddenInputs: Array.prototype.map.call(section.querySelectorAll("[data-trophy-hidden]"), function (i) { return i.value; }) }; };'
        . ' var extraBtn = section.querySelector("[data-trophy-card][data-id=\\"' . $trophyExtraId . '\\"] [data-trophy-card-action]");'
        . ' var before = read();'
        . ' if (!extraBtn || extraBtn.disabled || extraBtn.hidden) return { before: before, extraValue: extraBtn ? extraBtn.value : "" };'
        . ' var extraValue = extraBtn.value;'
        . ' extraBtn.click(); var afterPick = read();'
        . ' var tileAgain = section.querySelector("[data-trophy-slot-open=\\"1\\"]");'
        . ' if (tileAgain) tileAgain.click();'
        . ' var backBtn = section.querySelector("[data-trophy-card][data-id=\\"' . $trophyPickIds[0] . '\\"] [data-trophy-card-action]");'
        . ' var backValue = backBtn ? backBtn.value : "";'
        . ' if (backBtn && !backBtn.disabled && !backBtn.hidden) backBtn.click();'
        . ' var afterBack = read();'
        . ' return { before: before, extraValue: extraValue, afterPick: afterPick, backValue: backValue, afterBack: afterBack };'
        . '})()'
    );
    pb_check('Erfolg aus der Liste aktualisiert die Vitrine in der Vorschau sofort',
        $pvPickerOpen === 'ok' && is_array($pvPickerLive)
        && ($pvPickerLive['extraValue'] ?? '') === 'pick:1:' . $trophyExtraId
        && ($pvPickerLive['afterPick']['names'] ?? []) === [$trophyExtraName, $trophyPickNames[1], $trophyPickNames[2]]
        && ($pvPickerLive['afterPick']['icons'] ?? []) === [$trophyExtraIcon, $trophyPickIcons[1], $trophyPickIcons[2]]
        && !empty($pvPickerLive['afterPick']['rendered']) && !empty($pvPickerLive['afterBack']['rendered'])
        && (int)($pvPickerLive['afterPick']['rare'] ?? -1) === $pvExpectedRare
        && ($pvPickerLive['afterPick']['hidden'] ?? true) === false
        && ($pvPickerLive['afterPick']['hiddenInputs'] ?? []) === [(string)$trophyExtraId, (string)$trophyPickIds[1], (string)$trophyPickIds[2]]
        && ($pvPickerLive['backValue'] ?? '') === 'pick:1:' . $trophyPickIds[0]
        && ($pvPickerLive['afterBack']['names'] ?? []) === $trophyPickNames
        && ($pvPickerLive['afterBack']['icons'] ?? []) === $trophyPickIcons
        && (int)($pvPickerLive['afterBack']['rare'] ?? -1) === $trophyRareCount
        && ($pvPickerLive['afterBack']['hiddenInputs'] ?? []) === array_map('strval', $trophyPickIds),
        json_encode($pvPickerLive, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $pvUnequip = store_unequip_cosmetic(db_row('SELECT * FROM users WHERE id = ?', [$userId]), 'showcase');
    $pvTitleUnequip = store_unequip_cosmetic(db_row('SELECT * FROM users WHERE id = ?', [$userId]), 'title');
    store_clear_cache();
    $cdp->navigate($baseUrl . '/profile.php?edit=1', '/profile.php');
    chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && !!document.getElementById("profile-preview") && !!document.querySelector("#profile-edit [data-preview-pin=\\"on\\"]"); })()',
        15,
        'Editor mit Pin-Knopf'
    );
    usleep(250000);
    $pvPinToggle = $cdp->evaluate(
        '(function () {'
        . ' var root = document.getElementById("profile-preview");'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' if (!root || !overlay) return null;'
        . ' var pinRow = root.querySelector("[data-preview-pin-row]");'
        . ' var pinText = root.querySelector("[data-preview-pin-text]");'
        . ' window.__pvBlock = function (e) { e.preventDefault(); };'
        . ' document.addEventListener("submit", window.__pvBlock, true);'
        . ' var titleEl = root.querySelector("[data-preview-title]");'
        . ' var titleBtn = overlay.querySelector("[data-preview-equip=\\"title\\"]");'
        . ' var btn = overlay.querySelector("[data-preview-pin=\\"on\\"]");'
        . ' var out = { hasSelect: !!overlay.querySelector("[data-preview-pin-select]"),'
        . '   btnText: btn ? btn.textContent.replace(/\\s+/g, " ").trim() : "", hiddenBefore: pinRow.hidden, textBefore: pinText.textContent.trim(),'
        . '   titleLabel: titleBtn ? titleBtn.getAttribute("data-preview-title") : "",'
        . '   titleHiddenBefore: titleEl.hidden, titleTextBefore: titleEl.textContent.trim() };'
        . ' if (btn) btn.click();'
        . ' out.hiddenAfter = pinRow.hidden; out.textAfter = pinText.textContent.trim();'
        . ' if (titleBtn) titleBtn.click();'
        . ' out.titleHiddenAfter = titleEl.hidden; out.titleTextAfter = titleEl.textContent.trim();'
        . ' document.removeEventListener("submit", window.__pvBlock, true); delete window.__pvBlock;'
        . ' return out;'
        . '})()'
    );
    pb_check('Pin anzeigen holt den Pin mit gespeichertem Lieblingsspiel in die Vorschau',
        !empty($pvUnequip['ok']) && is_array($pvPinToggle)
        && ($pvPinToggle['hiddenBefore'] ?? false) === true
        && ($pvPinToggle['hasSelect'] ?? true) === false
        && str_contains((string)($pvPinToggle['btnText'] ?? ''), 'Pin anzeigen')
        && ($pvPinToggle['hiddenAfter'] ?? true) === false
        && ($pvPinToggle['textAfter'] ?? '') === $pvPinGameName,
        json_encode([$pvPinToggle, $pvUnequip], JSON_UNESCAPED_UNICODE));
    pb_check('Titel auswählen blendet den Titel sofort in die Vorschau ein',
        !empty($pvTitleUnequip['ok']) && is_array($pvPinToggle)
        && ($pvPinToggle['titleHiddenBefore'] ?? false) === true
        && ($pvPinToggle['titleTextBefore'] ?? 'x') === ''
        && ($pvPinToggle['titleLabel'] ?? '') === 'Tüftler'
        && ($pvPinToggle['titleHiddenAfter'] ?? true) === false
        && ($pvPinToggle['titleTextAfter'] ?? '') === 'Tüftler',
        json_encode([$pvPinToggle, $pvTitleUnequip], JSON_UNESCAPED_UNICODE));

    // Vitrinen-Stil: Kachel und „Standard“ ändern die Vorschau sofort.
    $pvStyleEquip = store_equip_cosmetic(db_row('SELECT * FROM users WHERE id = ?', [$userId]), 'vitrine_gold');
    store_clear_cache();
    $cdp->navigate($baseUrl . '/profile.php?edit=1&tab=vitrine', '/profile.php');
    chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && !!document.getElementById("profile-preview") && !!document.querySelector("#profile-edit [data-preview-clear=\\"trophy_style\\"]"); })()',
        15,
        'Editor mit Vitrinen-Stil'
    );
    usleep(250000);
    $pvStyleLive = $cdp->evaluate(
        '(function () {'
        . ' var root = document.getElementById("profile-preview");'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' if (!root || !overlay) return null;'
        . ' var trophies = root.querySelector("[data-preview-trophies]");'
        . ' var tile = overlay.querySelector("[data-preview-equip=\\"trophy_style\\"]");'
        . ' var clearBtn = overlay.querySelector("[data-preview-clear=\\"trophy_style\\"]");'
        . ' window.__pvStyleBlock = function (e) { e.preventDefault(); };'
        . ' document.addEventListener("submit", window.__pvStyleBlock, true);'
        . ' var out = { initial: trophies ? trophies.className : "",'
        . '   tileClass: tile ? tile.getAttribute("data-preview-class") : "",'
        . '   tileSwatch: !!(tile && tile.querySelector(".vitrine-preview.vitrine-glass")),'
        . '   hasClear: !!clearBtn };'
        . ' if (clearBtn) clearBtn.click();'
        . ' out.afterClear = trophies ? trophies.className : "missing";'
        . ' if (tile) tile.click();'
        . ' out.afterEquip = trophies ? trophies.className : "missing";'
        . ' document.removeEventListener("submit", window.__pvStyleBlock, true); delete window.__pvStyleBlock;'
        . ' return out;'
        . '})()'
    );
    pb_check('Vitrinen-Stil wechselt in der Vorschau sofort und „Standard“ entfernt ihn',
        !empty($pvStyleEquip['ok']) && is_array($pvStyleLive)
        && ($pvStyleLive['initial'] ?? '') === 'profile-trophies pe-pv-trophies vitrine-gold'
        && ($pvStyleLive['tileClass'] ?? '') === 'vitrine-glass'
        && ($pvStyleLive['tileSwatch'] ?? false) === true
        && ($pvStyleLive['hasClear'] ?? false) === true
        && ($pvStyleLive['afterClear'] ?? '') === 'profile-trophies pe-pv-trophies'
        && ($pvStyleLive['afterEquip'] ?? '') === 'profile-trophies pe-pv-trophies vitrine-glass',
        json_encode([$pvStyleLive, $pvStyleEquip], JSON_UNESCAPED_UNICODE));

    // Gespeicherter Stil: Profilkopf und Editor-Vorschau beim echten Laden.
    $cdp->navigate($baseUrl . '/profile.php?edit=1', '/profile.php');
    chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && !!document.querySelector(".profile-head .profile-trophies.vitrine-gold"); })()',
        15,
        'Profil mit Gold-Vitrine'
    );
    usleep(250000);
    $pvStylePage = $cdp->evaluate(
        '(function () {'
        . ' var head = document.querySelector(".profile-head .profile-trophies");'
        . ' var tile = head ? head.querySelector(".trophy-tile-link") : null;'
        . ' var pv = document.querySelector("#profile-preview [data-preview-trophies]");'
        . ' return { headClass: head ? head.className : "",'
        . '   tileBg: tile ? getComputedStyle(tile).backgroundImage : "",'
        . '   tileBorder: tile ? getComputedStyle(tile).borderTopColor : "",'
        . '   pvClass: pv ? pv.className : "",'
        . '   overflow: document.documentElement.scrollWidth <= window.innerWidth + 1 };'
        . '})()'
    );
    pb_check('Gespeicherter Vitrinen-Stil färbt den Profilkopf und erscheint in der Vorschau',
        is_array($pvStylePage)
        && ($pvStylePage['headClass'] ?? '') === 'profile-trophies vitrine-gold'
        && str_contains((string)($pvStylePage['tileBg'] ?? ''), 'gradient')
        && ($pvStylePage['tileBorder'] ?? '') !== ''
        && ($pvStylePage['pvClass'] ?? '') === 'profile-trophies pe-pv-trophies vitrine-gold'
        && ($pvStylePage['overflow'] ?? false) === true,
        json_encode($pvStylePage, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Schmaler Bildschirm mit aktivem Stil: kein Überlauf, Stil bleibt sichtbar.
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    $cdp->navigate($baseUrl . '/profile.php', '/profile.php');
    chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && !!document.querySelector(".profile-head .profile-trophies.vitrine-gold .trophy-tile-link"); })()',
        15,
        'Profil mit Gold-Vitrine bei 320 px'
    );
    usleep(250000);
    $pvStyleMobile = $cdp->evaluate(
        '(function () {'
        . ' var section = document.querySelector(".profile-head .profile-trophies");'
        . ' var tile = section ? section.querySelector(".trophy-tile-link") : null;'
        . ' var r = tile ? tile.getBoundingClientRect() : null;'
        . ' return { innerWidth: window.innerWidth, scrollWidth: document.documentElement.scrollWidth,'
        . '   sectionClass: section ? section.className : "",'
        . '   tileBg: tile ? getComputedStyle(tile).backgroundImage : "",'
        . '   tileLeft: r ? Math.round(r.left) : -1, tileRight: r ? Math.round(r.right) : 999 };'
        . '})()'
    );
    pb_check('Vitrinen-Stil bei 320 px: kein Überlauf und Stil bleibt erhalten',
        is_array($pvStyleMobile)
        && ($pvStyleMobile['innerWidth'] ?? 0) === 320
        && (int)($pvStyleMobile['scrollWidth'] ?? 999) <= 321
        && ($pvStyleMobile['sectionClass'] ?? '') === 'profile-trophies vitrine-gold'
        && str_contains((string)($pvStyleMobile['tileBg'] ?? ''), 'gradient')
        && (int)($pvStyleMobile['tileLeft'] ?? -99) >= -1
        && (int)($pvStyleMobile['tileRight'] ?? 999) <= 321,
        json_encode($pvStyleMobile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 1100, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    $cdp->navigate($baseUrl . '/profile.php?edit=1&tab=vitrine', '/profile.php');
    chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && !!document.getElementById("profile-preview") && !!document.getElementById("trophy-vitrine") && window.NexusProfileTabs && window.NexusProfileTabs.active() === "vitrine"; })()',
        15,
        'Editor nach schmalem Profil'
    );
    usleep(250000);

    $editorTrophies = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' if (!section) return null;'
        . ' var form = document.getElementById("trophy-vitrine-form");'
        . ' var picker = section.querySelector("[data-trophy-picker]");'
        . ' var pickerTitle = document.getElementById("trophy-picker-title");'
        . ' var slots = Array.prototype.slice.call(section.querySelectorAll(".pe-trophy-slot"));'
        . ' var slotItems = slots.map(function (li) {'
        . '   var btn = li.querySelector("[data-trophy-slot-open]");'
        . '   var name = btn ? btn.querySelector(".trophy-name") : null;'
        . '   var emblem = btn ? btn.querySelector(".trophy-emblem") : null;'
        . '   var empty = btn ? btn.querySelector(".pe-trophy-slot-empty") : null;'
        . '   return { tag: btn ? btn.tagName : "", slot: btn ? btn.getAttribute("data-trophy-slot-open") : "",'
        . '     href: btn ? (btn.getAttribute("href") || "") : "", expanded: btn ? btn.getAttribute("aria-expanded") : "",'
        . '     controls: btn ? btn.getAttribute("aria-controls") : "", active: btn ? btn.classList.contains("is-active") : null,'
        . '     filled: btn ? btn.classList.contains("is-filled") : null,'
        . '     name: name ? name.textContent.trim() : "", icon: (function () { var s = emblem ? emblem.querySelector("svg.ach-symbol") : null; return s ? (s.getAttribute("data-ach-icon") || "") : ""; })(),'
        . '     empty: !!empty, emptyText: empty ? empty.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '     hasDesc: !!li.querySelector(".pe-trophy-slot-desc"), locked: li.classList.contains("is-locked"),'
        . '     buttons: li.querySelectorAll("button").length };'
        . ' });'
        . ' var cards = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-card]"));'
        . ' var cardInfo = cards.map(function (c) {'
        . '   var icon = c.querySelector(".ach-icon");'
        . '   var iconSvg = icon ? icon.querySelector("svg.ach-symbol") : null;'
        . '   var iconUse = iconSvg ? iconSvg.querySelector("use") : null;'
        . '   var iconHref = iconUse ? (iconUse.getAttribute("href") || "") : "";'
        . '   var h4 = c.querySelector("h4");'
        . '   var p = c.querySelector("p");'
        . '   var rarity = c.querySelector(".ach-rarity");'
        . '   var action = c.querySelector("[data-trophy-card-action]");'
        . '   var text = action ? action.querySelector("[data-trophy-card-action-text]") : null;'
        . '   return { id: parseInt(c.getAttribute("data-id"), 10), picked: c.classList.contains("is-picked"),'
        . '     icon: iconSvg ? (iconSvg.getAttribute("data-ach-icon") || "") : "",'
        . '     iconOk: !!(iconSvg && iconHref && document.querySelector(iconHref) && parseFloat(iconSvg.getAttribute("width")) >= 14 && parseFloat(iconSvg.getAttribute("height")) >= 14),'
        . '     name: h4 ? h4.textContent.trim() : "", desc: p ? p.textContent.trim() : "",'
        . '     rarity: rarity ? rarity.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '     actionCount: c.querySelectorAll("[data-trophy-card-action]").length,'
        . '     actionHidden: action ? action.hidden : null, actionDisabled: action ? action.disabled : null,'
        . '     actionValue: action ? (action.value || "") : "", actionText: text ? text.textContent.trim() : "",'
        . '     actionForm: action ? (action.getAttribute("form") || "") : "" };'
        . ' });'
        . ' var hidden = Array.prototype.map.call(form ? form.querySelectorAll("[data-trophy-hidden]") : [], function (i) { return i.value; });'
        . ' var search = section.querySelector("[data-trophy-search]");'
        . ' var status = document.getElementById("trophy-vitrine-status");'
        . ' var count = document.getElementById("trophy-vitrine-count");'
        . ' return { hasForm: !!form, selects: section.querySelectorAll("select").length,'
        . '   hidden: hidden, slotCount: slots.length, slots: slotItems, cardCount: cards.length, cards: cardInfo,'
        . '   maxSlots: section.getAttribute("data-trophy-max-slots"), activeSlot: section.getAttribute("data-trophy-active-slot"),'
        . '   pickerHidden: picker ? picker.hidden : null, pickerTitle: pickerTitle ? pickerTitle.textContent.trim() : "",'
        . '   moveButtons: section.querySelectorAll("[data-trophy-move]").length,'
        . '   searchVisible: !!(search && !search.hidden), statusRole: status ? status.getAttribute("role") : "",'
        . '   countText: count ? count.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   filterChips: Array.prototype.map.call(section.querySelectorAll("[data-trophy-filter]"), function (b) { return b.textContent.trim(); }),'
        . '   gameOptions: Array.prototype.map.call(section.querySelectorAll("[data-trophy-game] option"), function (o) { return o.value; }),'
        . '   sortOptions: Array.prototype.map.call(section.querySelectorAll("[data-trophy-sort] option"), function (o) { return o.value; }),'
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
        && ($editorTrophies['slots'][0]['tag'] ?? '') === 'A'
        && ($editorTrophies['slots'][0]['slot'] ?? '') === '1'
        && ($editorTrophies['slots'][1]['slot'] ?? '') === '2'
        && ($editorTrophies['slots'][2]['slot'] ?? '') === '3'
        && str_contains((string)($editorTrophies['slots'][0]['href'] ?? ''), 'profile.php?edit=1&trophy_slot=1#trophy-vitrine')
        && str_contains((string)($editorTrophies['slots'][1]['href'] ?? ''), 'profile.php?edit=1&trophy_slot=2#trophy-vitrine')
        && str_contains((string)($editorTrophies['slots'][2]['href'] ?? ''), 'profile.php?edit=1&trophy_slot=3#trophy-vitrine')
        && ($editorTrophies['slots'][0]['expanded'] ?? '') === 'false'
        && ($editorTrophies['slots'][1]['expanded'] ?? '') === 'false'
        && ($editorTrophies['slots'][2]['expanded'] ?? '') === 'false'
        && ($editorTrophies['slots'][0]['controls'] ?? '') === 'trophy-picker'
        && ($editorTrophies['slots'][0]['filled'] ?? false) === true
        && ($editorTrophies['slots'][1]['filled'] ?? false) === true
        && ($editorTrophies['slots'][2]['filled'] ?? false) === true
        && ($editorTrophies['slots'][0]['name'] ?? '') === $trophyPickNames[0]
        && ($editorTrophies['slots'][1]['name'] ?? '') === $trophyPickNames[1]
        && ($editorTrophies['slots'][2]['name'] ?? '') === $trophyPickNames[2]
        && ($editorTrophies['slots'][0]['icon'] ?? '') === $trophyPickIcons[0]
        && ($editorTrophies['slots'][1]['icon'] ?? '') === $trophyPickIcons[1]
        && ($editorTrophies['slots'][2]['icon'] ?? '') === $trophyPickIcons[2]
        && ($editorTrophies['slots'][0]['empty'] ?? true) === false
        && ($editorTrophies['slots'][1]['empty'] ?? true) === false
        && ($editorTrophies['slots'][2]['empty'] ?? true) === false
        && ($editorTrophies['slots'][0]['hasDesc'] ?? true) === false
        && ($editorTrophies['slots'][0]['locked'] ?? true) === false
        && ($editorTrophies['slots'][0]['buttons'] ?? -1) === 0
        && ($editorTrophies['slots'][2]['buttons'] ?? -1) === 0;
    pb_check('Profil-Editor zeigt drei kompakte Platz-Kacheln und hält die Erfolgsliste geschlossen',
        is_array($editorTrophies)
        && !empty($editorTrophies['hasForm'])
        && (int)($editorTrophies['selects'] ?? -1) === 2
        && ($editorTrophies['filterChips'] ?? []) === ['Alle', 'Selten', 'Neueste (30 Tage)']
        && count($editorTrophies['gameOptions'] ?? []) >= 2
        && ($editorTrophies['gameOptions'][0] ?? 'x') === ''
        && ($editorTrophies['sortOptions'] ?? []) === ['default', 'rarest', 'newest', 'oldest', 'name']
        && ($editorTrophies['action'] ?? '') === 'trophy_showcase'
        && !empty($editorTrophies['csrf'])
        && !empty($editorTrophies['searchVisible'])
        && ($editorTrophies['statusRole'] ?? '') === 'status'
        && ($editorTrophies['maxSlots'] ?? '') === '3'
        && ($editorTrophies['activeSlot'] ?? '') === '0'
        && ($editorTrophies['pickerHidden'] ?? false) === true
        && ($editorTrophies['pickerTitle'] ?? '') === 'Erfolg wählen'
        && (int)($editorTrophies['moveButtons'] ?? -1) === 0
        && str_contains((string)($editorTrophies['countText'] ?? ''), '3 von 3')
        && str_contains((string)($editorTrophies['text'] ?? ''), 'Vitrine speichern')
        && str_contains((string)($editorTrophies['text'] ?? ''), 'Erfolg wählen')
        && $editorSlotsOk,
        json_encode($editorTrophies, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    pb_check('Erfolgsliste im Editor zeigt alle Erfolge als Karten mit Icon, Beschreibung und Seltenheit; Aktionsknopf bleibt verborgen',
        is_array($editorTrophies)
        && (int)($editorTrophies['cardCount'] ?? 0) === $mainCardCount
        && count($editorCardsById) === $mainCardCount
        && ($editorCardsById[$trophyPickIds[0]]['picked'] ?? false) === true
        && ($editorCardsById[$trophyPickIds[1]]['picked'] ?? false) === true
        && ($editorCardsById[$trophyPickIds[2]]['picked'] ?? false) === true
        && ($editorCardsById[$trophyExtraId]['picked'] ?? true) === false
        && ($editorCardsById[$trophyExtraId]['icon'] ?? '') === $trophyExtraIcon
        && count(array_filter((array)($editorTrophies['cards'] ?? []), static fn($c): bool => !empty($c['iconOk']))) === $mainCardCount
        && ($editorCardsById[$trophyExtraId]['name'] ?? '') === $trophyExtraName
        && ($editorCardsById[$trophyExtraId]['desc'] ?? '') === $trophyExtraDesc
        && ($editorCardsById[$trophyPickIds[1]]['desc'] ?? '') === $trophyPickDescs[1]
        && str_contains((string)($editorCardsById[$trophyExtraId]['rarity'] ?? ''), $trophyExtraRarity['text'])
        && ($editorCardsById[$trophyExtraId]['actionCount'] ?? 0) === 1
        && ($editorCardsById[$trophyExtraId]['actionHidden'] ?? false) === true
        && ($editorCardsById[$trophyPickIds[0]]['actionHidden'] ?? false) === true
        && ($editorCardsById[$trophyExtraId]['actionForm'] ?? '') === 'trophy-vitrine-form',
        json_encode($editorTrophies, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $slot2Opened = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var links = section ? section.querySelectorAll("[data-trophy-slot-open]") : [];'
        . ' if (links.length < 2) return "fehlt";'
        . ' links[1].click(); return "ok";'
        . '})()'
    );
    usleep(150000);
    $pickerState = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' if (!section) return null;'
        . ' var picker = section.querySelector("[data-trophy-picker]");'
        . ' var pickerTitle = document.getElementById("trophy-picker-title");'
        . ' var search = section.querySelector("[data-trophy-search]");'
        . ' var empty = document.getElementById("trophy-picker-empty");'
        . ' var tiles = Array.prototype.map.call(section.querySelectorAll(".pe-trophy-slot"), function (li) {'
        . '   var btn = li.querySelector("[data-trophy-slot-open]");'
        . '   return { expanded: btn ? btn.getAttribute("aria-expanded") : "", active: btn ? btn.classList.contains("is-active") : null };'
        . ' });'
        . ' var cards = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-card]"));'
        . ' var cardMap = {};'
        . ' cards.forEach(function (c) {'
        . '   var action = c.querySelector("[data-trophy-card-action]");'
        . '   var text = action ? action.querySelector("[data-trophy-card-action-text]") : null;'
        . '   cardMap[c.getAttribute("data-id")] = { hidden: action ? action.hidden : null, disabled: action ? action.disabled : null,'
        . '     value: action ? (action.value || "") : "", text: text ? text.textContent.trim() : "",'
        . '     title: action ? (action.getAttribute("title") || "") : "", label: action ? (action.getAttribute("aria-label") || "") : "",'
        . '     current: c.classList.contains("is-current") };'
        . ' });'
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
        . ' return { pickerHidden: picker ? picker.hidden : null, title: pickerTitle ? pickerTitle.textContent.trim() : "",'
        . '   focusOnTitle: !!pickerTitle && document.activeElement === pickerTitle,'
        . '   searchVisible: !!(search && !search.hidden), tiles: tiles, cards: cardMap, search: { one: one, none: none, all: all } };'
        . '})()'
    );
    pb_check('Tippen auf Platz 2 öffnet die Erfolgsliste für Platz 2 und setzt den Fokus auf den Titel',
        $slot2Opened === 'ok' && is_array($pickerState)
        && ($pickerState['pickerHidden'] ?? true) === false
        && ($pickerState['title'] ?? '') === 'Erfolg für Platz 2 wählen'
        && !empty($pickerState['focusOnTitle'])
        && !empty($pickerState['searchVisible'])
        && ($pickerState['tiles'][1]['expanded'] ?? '') === 'true'
        && ($pickerState['tiles'][1]['active'] ?? false) === true
        && ($pickerState['tiles'][0]['expanded'] ?? '') === 'false'
        && ($pickerState['tiles'][2]['expanded'] ?? '') === 'false',
        json_encode($pickerState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $pickerCards = (array)($pickerState['cards'] ?? []);
    pb_check('Erfolgsliste im Editor zeigt je Karte einen Knopf: Entfernen, Belegt oder In Platz 2 legen',
        ($pickerCards[(string)$trophyPickIds[1]]['value'] ?? '') === 'remove:2'
        && ($pickerCards[(string)$trophyPickIds[1]]['text'] ?? '') === 'Entfernen'
        && ($pickerCards[(string)$trophyPickIds[1]]['hidden'] ?? true) === false
        && ($pickerCards[(string)$trophyPickIds[1]]['disabled'] ?? true) === false
        && ($pickerCards[(string)$trophyPickIds[1]]['current'] ?? false) === true
        && str_contains((string)($pickerCards[(string)$trophyPickIds[1]]['label'] ?? ''), 'aus Platz 2 entfernen')
        && ($pickerCards[(string)$trophyPickIds[0]]['text'] ?? '') === 'Belegt Platz 1'
        && ($pickerCards[(string)$trophyPickIds[0]]['disabled'] ?? false) === true
        && ($pickerCards[(string)$trophyPickIds[0]]['value'] ?? '') === 'pick:2:' . $trophyPickIds[0]
        && str_contains((string)($pickerCards[(string)$trophyPickIds[0]]['title'] ?? ''), 'bereits in deiner Vitrine')
        && ($pickerCards[(string)$trophyPickIds[2]]['text'] ?? '') === 'Belegt Platz 3'
        && ($pickerCards[(string)$trophyPickIds[2]]['disabled'] ?? false) === true
        && ($pickerCards[(string)$trophyExtraId]['text'] ?? '') === 'In Platz 2 legen'
        && ($pickerCards[(string)$trophyExtraId]['disabled'] ?? true) === false
        && ($pickerCards[(string)$trophyExtraId]['value'] ?? '') === 'pick:2:' . $trophyExtraId
        && ($pickerCards[(string)$trophyExtraId]['hidden'] ?? true) === false,
        json_encode($pickerCards, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    pb_check('Suche in der Erfolgsliste filtert Karten nach Name und blendet leere Gruppen aus',
        is_array($pickerState)
        && ($pickerState['search']['one']['visible'] ?? []) === [$trophyExtraId]
        && ($pickerState['search']['one']['emptyHidden'] ?? false) === true
        && ($pickerState['search']['one']['groups'] ?? 0) >= 1
        && ($pickerState['search']['none']['visible'] ?? ['x']) === []
        && ($pickerState['search']['none']['emptyHidden'] ?? true) === false
        && ($pickerState['search']['none']['groups'] ?? 1) === 0
        && ($pickerState['search']['all']['visible'] ?? 0) === $mainCardCount
        && ($pickerState['search']['all']['emptyHidden'] ?? false) === true
        && ($pickerState['search']['all']['groups'] ?? 0) >= 1,
        json_encode($pickerState['search'] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $filterDefaults = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine"); if (!section) return null;'
        . ' var cards = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-card]"));'
        . ' var groups = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-group]"));'
        . ' var gameSel = section.querySelector("[data-trophy-game]");'
        . ' var sortSel = section.querySelector("[data-trophy-sort]");'
        . ' return {'
        . '   cards: cards.map(function (c) { return { id: parseInt(c.getAttribute("data-id"), 10), game: c.getAttribute("data-game") || "", rare: c.getAttribute("data-rare") === "1", recent: c.getAttribute("data-recent") === "1", pct: parseInt(c.getAttribute("data-rarity-pct"), 10) || 0, count: parseInt(c.getAttribute("data-rarity-count"), 10) || 0, ts: parseInt(c.getAttribute("data-unlocked-ts"), 10) || 0, name: c.getAttribute("data-name") || "" }; }),'
        . '   groups: groups.map(function (g) { return g.getAttribute("data-game") || ""; }),'
        . '   order: groups.map(function (g) { return Array.prototype.map.call(g.querySelectorAll("[data-trophy-card]"), function (c) { return parseInt(c.getAttribute("data-id"), 10); }); }),'
        . '   chips: Array.prototype.map.call(section.querySelectorAll("[data-trophy-filter]"), function (b) { return { key: b.getAttribute("data-trophy-filter"), pressed: b.getAttribute("aria-pressed"), active: b.classList.contains("is-active") }; }),'
        . '   game: gameSel ? gameSel.value : "x", sort: sortSel ? sortSel.value : "x",'
        . '   emptyHidden: (document.getElementById("trophy-picker-empty") || {}).hidden'
        . ' };'
        . '})()'
    );
    $filterCards = [];
    $filterCardsById = [];
    foreach ((array)($filterDefaults['cards'] ?? []) as $filterCard) {
        $filterCards[] = $filterCard;
        $filterCardsById[(int)$filterCard['id']] = $filterCard;
    }
    $filterChipDefaultsOk = is_array($filterDefaults)
        && count($filterDefaults['chips'] ?? []) === 3
        && ($filterDefaults['chips'][0]['key'] ?? '') === 'all'
        && ($filterDefaults['chips'][0]['pressed'] ?? '') === 'true'
        && !empty($filterDefaults['chips'][0]['active'])
        && ($filterDefaults['chips'][1]['key'] ?? '') === 'rare'
        && ($filterDefaults['chips'][1]['pressed'] ?? '') === 'false'
        && ($filterDefaults['chips'][2]['key'] ?? '') === 'recent'
        && ($filterDefaults['chips'][2]['pressed'] ?? '') === 'false'
        && ($filterDefaults['game'] ?? 'x') === ''
        && ($filterDefaults['sort'] ?? 'x') === 'default'
        && ($filterDefaults['emptyHidden'] ?? false) === true;
    pb_check('Erfolgsliste zeigt Filter Alle, Selten, Neueste, Spiel und Sortierung in Grundstellung',
        $filterChipDefaultsOk
        && count($filterCards) === $mainCardCount
        && ($filterCardsById[$trophyPickIds[0]]['recent'] ?? true) === false
        && ($filterCardsById[$trophyPickIds[1]]['recent'] ?? false) === true
        && ($filterCardsById[$trophyPickIds[2]]['recent'] ?? false) === true
        && ($filterCardsById[$trophyExtraId]['recent'] ?? false) === true
        && (int)$filterCardsById[$trophyPickIds[0]]['ts'] < (int)$filterCardsById[$trophyPickIds[2]]['ts']
        && (int)$filterCardsById[$trophyPickIds[2]]['ts'] < (int)$filterCardsById[$trophyExtraId]['ts']
        && (int)$filterCardsById[$trophyExtraId]['ts'] < (int)$filterCardsById[$trophyPickIds[1]]['ts']
        && ($filterCardsById[$trophyPickIds[0]]['game'] ?? '') !== '',
        json_encode($filterDefaults, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $rareFilterState = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine"); if (!section) return null;'
        . ' var chip = section.querySelector("[data-trophy-filter=rare]"); if (!chip) return null;'
        . ' chip.click();'
        . ' var cards = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-card]"));'
        . ' var groups = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-group]"));'
        . ' return { visible: cards.filter(function (c) { return !c.hidden; }).map(function (c) { return parseInt(c.getAttribute("data-id"), 10); }),'
        . '   chips: Array.prototype.map.call(section.querySelectorAll("[data-trophy-filter]"), function (b) { return b.getAttribute("data-trophy-filter") + ":" + b.getAttribute("aria-pressed") + ":" + (b.classList.contains("is-active") ? "1" : "0"); }),'
        . '   emptyHidden: (document.getElementById("trophy-picker-empty") || {}).hidden,'
        . '   groupCounts: groups.map(function (g) { var c = g.querySelector("[data-trophy-group-count]"); return c ? c.textContent.trim() : ""; }),'
        . '   hiddenGroups: groups.filter(function (g) { return g.hidden; }).length,'
        . '   visibleRare: cards.filter(function (c) { return !c.hidden; }).every(function (c) { return c.getAttribute("data-rare") === "1"; }) };'
        . '})()'
    );
    $rareExpected = [];
    $rareGames = [];
    foreach ($filterCards as $filterCard) {
        if (!empty($filterCard['rare'])) {
            $rareExpected[] = (int)$filterCard['id'];
            $rareGames[(string)$filterCard['game']] = true;
        }
    }
    $expectedHiddenRareGroups = count((array)($filterDefaults['groups'] ?? [])) - count($rareGames);
    pb_check('Filter Selten zeigt nur seltene Erfolge und aktualisiert die Knöpfe',
        is_array($rareFilterState)
        && ($rareFilterState['visible'] ?? ['x']) === $rareExpected
        && ($rareFilterState['chips'] ?? []) === ['all:false:0', 'rare:true:1', 'recent:false:0']
        && ($rareFilterState['emptyHidden'] ?? null) === (count($rareExpected) > 0)
        && !empty($rareFilterState['visibleRare'])
        && (int)($rareFilterState['hiddenGroups'] ?? -1) === $expectedHiddenRareGroups,
        json_encode([$rareFilterState, $rareExpected], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $recentFilterState = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine"); if (!section) return null;'
        . ' var chip = section.querySelector("[data-trophy-filter=recent]"); if (!chip) return null;'
        . ' chip.click();'
        . ' var cards = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-card]"));'
        . ' return { visible: cards.filter(function (c) { return !c.hidden; }).map(function (c) { return parseInt(c.getAttribute("data-id"), 10); }),'
        . '   chips: Array.prototype.map.call(section.querySelectorAll("[data-trophy-filter]"), function (b) { return b.getAttribute("data-trophy-filter") + ":" + b.getAttribute("aria-pressed"); }),'
        . '   emptyHidden: (document.getElementById("trophy-picker-empty") || {}).hidden,'
        . '   visibleRecent: cards.filter(function (c) { return !c.hidden; }).every(function (c) { return c.getAttribute("data-recent") === "1"; }) };'
        . '})()'
    );
    $recentExpected = [];
    foreach ($filterCards as $filterCard) {
        if (!empty($filterCard['recent'])) $recentExpected[] = (int)$filterCard['id'];
    }
    pb_check('Filter Neueste zeigt nur in den letzten 30 Tagen freigeschaltete Erfolge',
        is_array($recentFilterState)
        && ($recentFilterState['visible'] ?? ['x']) === $recentExpected
        && count($recentExpected) === $mainCardCount - 1
        && !in_array((int)$trophyPickIds[0], $recentExpected, true)
        && ($recentFilterState['chips'] ?? []) === ['all:false', 'rare:false', 'recent:true']
        && ($recentFilterState['emptyHidden'] ?? false) === true
        && !empty($recentFilterState['visibleRecent']),
        json_encode([$recentFilterState, $recentExpected], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $extraGame = (string)($filterCardsById[$trophyExtraId]['game'] ?? '');
    $gameFilterState = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine"); if (!section) return null;'
        . ' var allChip = section.querySelector("[data-trophy-filter=all]"); if (allChip) allChip.click();'
        . ' var sel = section.querySelector("[data-trophy-game]"); if (!sel) return null;'
        . ' sel.value = ' . json_encode($extraGame) . '; sel.dispatchEvent(new Event("change", { bubbles: true }));'
        . ' var cards = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-card]"));'
        . ' return { value: sel.value, visible: cards.filter(function (c) { return !c.hidden; }).map(function (c) { return parseInt(c.getAttribute("data-id"), 10); }),'
        . '   visibleGame: cards.filter(function (c) { return !c.hidden; }).every(function (c) { return c.getAttribute("data-game") === sel.value; }),'
        . '   hidden: cards.filter(function (c) { return c.hidden; }).length,'
        . '   emptyHidden: (document.getElementById("trophy-picker-empty") || {}).hidden };'
        . '})()'
    );
    $gameExpected = [];
    foreach ($filterCards as $filterCard) {
        if ((string)$filterCard['game'] === $extraGame) $gameExpected[] = (int)$filterCard['id'];
    }
    $rareGameExpected = [];
    foreach ($filterCards as $filterCard) {
        if ((string)$filterCard['game'] === $extraGame && !empty($filterCard['rare'])) $rareGameExpected[] = (int)$filterCard['id'];
    }
    pb_check('Spiel-Filter zeigt nur die Erfolge des gewählten Spiels und wirkt mit Selten zusammen',
        $extraGame !== '' && is_array($gameFilterState)
        && ($gameFilterState['value'] ?? '') === $extraGame
        && ($gameFilterState['visible'] ?? ['x']) === $gameExpected
        && !empty($gameFilterState['visibleGame'])
        && (int)($gameFilterState['hidden'] ?? -1) === count($filterCards) - count($gameExpected)
        && ($gameFilterState['emptyHidden'] ?? false) === true,
        json_encode([$gameFilterState, $gameExpected], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    // Selten aktivieren, während der Spiel-Filter gesetzt ist.
    $rareGameState = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine"); if (!section) return null;'
        . ' var rareChip = section.querySelector("[data-trophy-filter=rare]"); if (!rareChip) return null;'
        . ' rareChip.click();'
        . ' var cards = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-card]"));'
        . ' return { rareVisible: cards.filter(function (c) { return !c.hidden && c.getAttribute("data-rare") === "1"; }).map(function (c) { return parseInt(c.getAttribute("data-id"), 10); }),'
        . '   visible: cards.filter(function (c) { return !c.hidden; }).map(function (c) { return parseInt(c.getAttribute("data-id"), 10); }) };'
        . '})()'
    );
    pb_check('Selten-Filter bleibt beim Spielwechsel aktiv',
        is_array($rareGameState)
        && ($rareGameState['visible'] ?? ['x']) === $rareGameExpected,
        json_encode([$rareGameState, $rareGameExpected], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $filterResetState = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine"); if (!section) return null;'
        . ' section.querySelector("[data-trophy-filter=all]").click();'
        . ' var gameSel = section.querySelector("[data-trophy-game]");'
        . ' gameSel.value = ""; gameSel.dispatchEvent(new Event("change", { bubbles: true }));'
        . ' var cards = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-card]"));'
        . ' return { value: gameSel.value, visible: cards.filter(function (c) { return !c.hidden; }).map(function (c) { return parseInt(c.getAttribute("data-id"), 10); }),'
        . '   chips: Array.prototype.map.call(section.querySelectorAll("[data-trophy-filter]"), function (b) { return b.getAttribute("data-trophy-filter") + ":" + b.getAttribute("aria-pressed"); }) };'
        . '})()'
    );
    $allIds = array_map(static fn(array $c): int => (int)$c['id'], $filterCards);
    pb_check('Alle setzt die Schnellfilter zurück und hebt den Spiel-Filter auf',
        is_array($filterResetState)
        && ($filterResetState['value'] ?? 'x') === ''
        && ($filterResetState['visible'] ?? []) === $allIds
        && ($filterResetState['chips'] ?? []) === ['all:true', 'rare:false', 'recent:false'],
        json_encode($filterResetState, JSON_UNESCAPED_UNICODE));

    $pbGroupOrder = static function (array $cards, array $groupOrder, callable $cmp): array {
        $byGroup = [];
        foreach ($cards as $idx => $card) {
            $card['_idx'] = $idx;
            $byGroup[$card['game']][] = $card;
        }
        $out = [];
        foreach ($groupOrder as $groupName) {
            $list = $byGroup[$groupName] ?? [];
            usort($list, $cmp);
            $out[] = array_map(static fn(array $c): int => (int)$c['id'], $list);
        }
        return $out;
    };
    $filterGroupOrder = (array)($filterDefaults['groups'] ?? []);
    $initialGroupOrder = (array)($filterDefaults['order'] ?? []);

    $sortState = [];
    foreach (['newest', 'oldest', 'rarest', 'name', 'default'] as $sortKey) {
        $sortState[$sortKey] = $cdp->evaluate(
            '(function () {'
            . ' var section = document.getElementById("trophy-vitrine"); if (!section) return null;'
            . ' var sel = section.querySelector("[data-trophy-sort]"); if (!sel) return null;'
            . ' sel.value = ' . json_encode($sortKey) . '; sel.dispatchEvent(new Event("change", { bubbles: true }));'
            . ' var groups = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-group]"));'
            . ' var cards = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-card]"));'
            . ' return { value: sel.value, order: groups.map(function (g) { return Array.prototype.map.call(g.querySelectorAll("[data-trophy-card]"), function (c) { return parseInt(c.getAttribute("data-id"), 10); }); }),'
            . '   hiddenCount: cards.filter(function (c) { return c.hidden; }).length,'
            . '   groupCount: groups.length };'
            . '})()'
        );
    }
    $expectedNewest = $pbGroupOrder($filterCards, $filterGroupOrder, static function (array $a, array $b): int {
        return ($b['ts'] <=> $a['ts']) ?: ($a['_idx'] <=> $b['_idx']);
    });
    $expectedOldest = $pbGroupOrder($filterCards, $filterGroupOrder, static function (array $a, array $b): int {
        return ($a['ts'] <=> $b['ts']) ?: ($a['_idx'] <=> $b['_idx']);
    });
    $expectedRarest = $pbGroupOrder($filterCards, $filterGroupOrder, static function (array $a, array $b): int {
        return ($a['pct'] <=> $b['pct']) ?: ($a['count'] <=> $b['count']) ?: (strcmp((string)$a['name'], (string)$b['name']) ?: ($a['_idx'] <=> $b['_idx']));
    });
    $expectedName = $pbGroupOrder($filterCards, $filterGroupOrder, static function (array $a, array $b): int {
        return strcmp((string)$a['name'], (string)$b['name']) ?: ($a['_idx'] <=> $b['_idx']);
    });
    $sortAllOk = true;
    foreach (['newest' => $expectedNewest, 'oldest' => $expectedOldest, 'rarest' => $expectedRarest, 'name' => $expectedName, 'default' => $initialGroupOrder] as $sortKey => $expectedOrder) {
        if (!is_array($sortState[$sortKey] ?? null)
            || ($sortState[$sortKey]['value'] ?? '') !== $sortKey
            || ($sortState[$sortKey]['order'] ?? []) !== $expectedOrder
            || (int)($sortState[$sortKey]['hiddenCount'] ?? -1) !== 0
            || (int)($sortState[$sortKey]['groupCount'] ?? 0) !== count($filterGroupOrder)) {
            $sortAllOk = false;
        }
    }
    $pb_checkNewestDiffers = $expectedNewest !== $initialGroupOrder;
    pb_check('Sortierung ordnet Seltenste, Neueste, Älteste und Name je Spielgruppe und stellt Standard wieder her',
        $sortAllOk && $pb_checkNewestDiffers && $expectedOldest !== $initialGroupOrder,
        json_encode(['state' => $sortState, 'newest' => $expectedNewest, 'rarest' => $expectedRarest, 'name' => $expectedName, 'initial' => $initialGroupOrder], JSON_UNESCAPED_UNICODE));

    $replaceClicked = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var cards = section ? section.querySelectorAll("[data-trophy-card]") : [];'
        . ' var btn = null;'
        . ' for (var i = 0; i < cards.length; i++) { if (parseInt(cards[i].getAttribute("data-id"), 10) === ' . $trophyExtraId . ') btn = cards[i].querySelector("[data-trophy-card-action]"); }'
        . ' if (!btn || btn.disabled || btn.hidden || btn.value !== "pick:2:' . $trophyExtraId . '") return "fehlt";'
        . ' btn.click(); return "ok";'
        . '})()'
    );
    usleep(150000);
    $afterReplace = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var form = document.getElementById("trophy-vitrine-form");'
        . ' var picker = section.querySelector("[data-trophy-picker]");'
        . ' var hidden = Array.prototype.map.call(form ? form.querySelectorAll("[data-trophy-hidden]") : [], function (i) { return i.value; });'
        . ' var slots = Array.prototype.map.call(section.querySelectorAll(".pe-trophy-slot"), function (li) {'
        . '   var btn = li.querySelector("[data-trophy-slot-open]");'
        . '   var name = btn ? btn.querySelector(".trophy-name") : null;'
        . '   var emblem = btn ? btn.querySelector(".trophy-emblem") : null;'
        . '   var empty = btn ? btn.querySelector(".pe-trophy-slot-empty") : null;'
        . '   return { name: name ? name.textContent.trim() : "", icon: (function () { var s = emblem ? emblem.querySelector("svg.ach-symbol") : null; return s ? (s.getAttribute("data-ach-icon") || "") : ""; })(),'
        . '     expanded: btn ? btn.getAttribute("aria-expanded") : "", empty: !!empty,'
        . '     emptyText: empty ? empty.textContent.replace(/\\s+/g, " ").trim() : "" };'
        . ' });'
        . ' var status = document.getElementById("trophy-vitrine-status");'
        . ' var cards = section.querySelectorAll("[data-trophy-card]");'
        . ' var extraCard = null; var freedCard = null;'
        . ' for (var i = 0; i < cards.length; i++) {'
        . '   var cid = parseInt(cards[i].getAttribute("data-id"), 10);'
        . '   if (cid === ' . $trophyExtraId . ') extraCard = cards[i];'
        . '   if (cid === ' . $trophyPickIds[1] . ') freedCard = cards[i];'
        . ' }'
        . ' var extraAction = extraCard ? extraCard.querySelector("[data-trophy-card-action]") : null;'
        . ' var freedAction = freedCard ? freedCard.querySelector("[data-trophy-card-action]") : null;'
        . ' var links = section.querySelectorAll("[data-trophy-slot-open]");'
        . ' return { hidden: hidden, slots: slots, pickerHidden: picker ? picker.hidden : null,'
        . '   status: status ? status.textContent.trim() : "", statusError: status ? status.classList.contains("is-error") : null,'
        . '   focusTile2: links.length > 1 && document.activeElement === links[1],'
        . '   extraPicked: extraCard ? extraCard.classList.contains("is-picked") : null,'
        . '   extraActionHidden: extraAction ? extraAction.hidden : null,'
        . '   freedPicked: freedCard ? freedCard.classList.contains("is-picked") : null,'
        . '   freedActionHidden: freedAction ? freedAction.hidden : null,'
        . '   count: (document.getElementById("trophy-vitrine-count") || {}).textContent || "" };'
        . '})()'
    );
    pb_check('Erfolg in Platz 2 legen ersetzt den bisherigen Erfolg, schließt die Liste und meldet es',
        $replaceClicked === 'ok'
        && ($afterReplace['hidden'] ?? []) === [(string)$trophyPickIds[0], (string)$trophyExtraId, (string)$trophyPickIds[2]]
        && ($afterReplace['slots'][1]['name'] ?? '') === $trophyExtraName
        && ($afterReplace['slots'][1]['icon'] ?? '') === $trophyExtraIcon
        && ($afterReplace['slots'][0]['name'] ?? '') === $trophyPickNames[0]
        && ($afterReplace['slots'][2]['name'] ?? '') === $trophyPickNames[2]
        && ($afterReplace['slots'][1]['expanded'] ?? '') === 'false'
        && ($afterReplace['pickerHidden'] ?? false) === true
        && ($afterReplace['status'] ?? '') === 'In die Vitrine aufgenommen (Platz 2).'
        && ($afterReplace['statusError'] ?? true) === false
        && !empty($afterReplace['focusTile2'])
        && ($afterReplace['extraPicked'] ?? false) === true
        && ($afterReplace['extraActionHidden'] ?? false) === true
        && ($afterReplace['freedPicked'] ?? true) === false
        && ($afterReplace['freedActionHidden'] ?? true) === true
        && str_contains((string)($afterReplace['count'] ?? ''), '3 von 3'),
        json_encode([$replaceClicked, $afterReplace], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $openSlot2Again = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var links = section ? section.querySelectorAll("[data-trophy-slot-open]") : [];'
        . ' if (links.length < 2) return "fehlt";'
        . ' links[1].click(); return "ok";'
        . '})()'
    );
    usleep(150000);
    $removeClicked = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var cards = section ? section.querySelectorAll("[data-trophy-card]") : [];'
        . ' var btn = null;'
        . ' for (var i = 0; i < cards.length; i++) { if (parseInt(cards[i].getAttribute("data-id"), 10) === ' . $trophyExtraId . ') btn = cards[i].querySelector("[data-trophy-card-action]"); }'
        . ' if (!btn || btn.disabled || btn.hidden || btn.value !== "remove:2") return "fehlt";'
        . ' btn.click(); return "ok";'
        . '})()'
    );
    usleep(150000);
    $afterRemove = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var form = document.getElementById("trophy-vitrine-form");'
        . ' var picker = section.querySelector("[data-trophy-picker]");'
        . ' var hidden = Array.prototype.map.call(form ? form.querySelectorAll("[data-trophy-hidden]") : [], function (i) { return i.value; });'
        . ' var slots = Array.prototype.map.call(section.querySelectorAll(".pe-trophy-slot"), function (li) {'
        . '   var btn = li.querySelector("[data-trophy-slot-open]");'
        . '   var name = btn ? btn.querySelector(".trophy-name") : null;'
        . '   var empty = btn ? btn.querySelector(".pe-trophy-slot-empty") : null;'
        . '   return { name: name ? name.textContent.trim() : "", empty: !!empty, emptyText: empty ? empty.textContent.replace(/\\s+/g, " ").trim() : "" };'
        . ' });'
        . ' var status = document.getElementById("trophy-vitrine-status");'
        . ' var cards = section.querySelectorAll("[data-trophy-card]");'
        . ' var extraCard = null; var pick0Btn = null; var pick2Btn = null;'
        . ' for (var i = 0; i < cards.length; i++) {'
        . '   var cid = parseInt(cards[i].getAttribute("data-id"), 10);'
        . '   if (cid === ' . $trophyExtraId . ') extraCard = cards[i];'
        . '   if (cid === ' . $trophyPickIds[0] . ') pick0Btn = cards[i].querySelector("[data-trophy-card-action]");'
        . '   if (cid === ' . $trophyPickIds[2] . ') pick2Btn = cards[i].querySelector("[data-trophy-card-action]");'
        . ' }'
        . ' var extraBtn = extraCard ? extraCard.querySelector("[data-trophy-card-action]") : null;'
        . ' var extraText = extraBtn ? extraBtn.querySelector("[data-trophy-card-action-text]") : null;'
        . ' return { hidden: hidden, slots: slots, pickerHidden: picker ? picker.hidden : null,'
        . '   status: status ? status.textContent.trim() : "", statusError: status ? status.classList.contains("is-error") : null,'
        . '   focusExtra: !!(extraBtn && document.activeElement === extraBtn),'
        . '   extraPicked: extraCard ? extraCard.classList.contains("is-picked") : null,'
        . '   extraText: extraText ? extraText.textContent.trim() : "", extraValue: extraBtn ? (extraBtn.value || "") : "",'
        . '   extraDisabled: extraBtn ? extraBtn.disabled : null,'
        . '   pick0Text: pick0Btn ? pick0Btn.querySelector("[data-trophy-card-action-text]").textContent.trim() : "",'
        . '   pick0Disabled: pick0Btn ? pick0Btn.disabled : null,'
        . '   pick2Text: pick2Btn ? pick2Btn.querySelector("[data-trophy-card-action-text]").textContent.trim() : "",'
        . '   pick2Disabled: pick2Btn ? pick2Btn.disabled : null,'
        . '   count: (document.getElementById("trophy-vitrine-count") || {}).textContent || "" };'
        . '})()'
    );
    pb_check('Entfernen in der Erfolgsliste lässt Platz 2 leer, Platz 3 bleibt und die Liste offen',
        $openSlot2Again === 'ok' && $removeClicked === 'ok'
        && ($afterRemove['hidden'] ?? []) === [(string)$trophyPickIds[0], '0', (string)$trophyPickIds[2]]
        && ($afterRemove['slots'][1]['empty'] ?? false) === true
        && str_contains((string)($afterRemove['slots'][1]['emptyText'] ?? ''), 'Erfolg wählen')
        && ($afterRemove['slots'][2]['name'] ?? '') === $trophyPickNames[2]
        && ($afterRemove['pickerHidden'] ?? true) === false
        && ($afterRemove['status'] ?? '') === 'Aus der Vitrine entfernt.'
        && ($afterRemove['statusError'] ?? true) === false
        && !empty($afterRemove['focusExtra'])
        && ($afterRemove['extraPicked'] ?? true) === false
        && ($afterRemove['extraText'] ?? '') === 'In Platz 2 legen'
        && ($afterRemove['extraValue'] ?? '') === 'pick:2:' . $trophyExtraId
        && ($afterRemove['extraDisabled'] ?? true) === false
        && ($afterRemove['pick0Text'] ?? '') === 'Belegt Platz 1' && ($afterRemove['pick0Disabled'] ?? false) === true
        && ($afterRemove['pick2Text'] ?? '') === 'Belegt Platz 3' && ($afterRemove['pick2Disabled'] ?? false) === true
        && str_contains((string)($afterRemove['count'] ?? ''), '2 von 3'),
        json_encode([$openSlot2Again, $removeClicked, $afterRemove], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $reAddClicked = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var cards = section ? section.querySelectorAll("[data-trophy-card]") : [];'
        . ' var btn = null;'
        . ' for (var i = 0; i < cards.length; i++) { if (parseInt(cards[i].getAttribute("data-id"), 10) === ' . $trophyExtraId . ') btn = cards[i].querySelector("[data-trophy-card-action]"); }'
        . ' if (!btn || btn.disabled || btn.hidden || btn.value !== "pick:2:' . $trophyExtraId . '") return "fehlt";'
        . ' btn.click(); return "ok";'
        . '})()'
    );
    usleep(150000);
    $afterReAdd = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var form = document.getElementById("trophy-vitrine-form");'
        . ' var picker = section.querySelector("[data-trophy-picker]");'
        . ' var hidden = Array.prototype.map.call(form ? form.querySelectorAll("[data-trophy-hidden]") : [], function (i) { return i.value; });'
        . ' var slots = Array.prototype.map.call(section.querySelectorAll(".pe-trophy-slot"), function (li) {'
        . '   var btn = li.querySelector("[data-trophy-slot-open]");'
        . '   var name = btn ? btn.querySelector(".trophy-name") : null;'
        . '   var emblem = btn ? btn.querySelector(".trophy-emblem") : null;'
        . '   var empty = btn ? btn.querySelector(".pe-trophy-slot-empty") : null;'
        . '   return { name: name ? name.textContent.trim() : "", icon: (function () { var s = emblem ? emblem.querySelector("svg.ach-symbol") : null; return s ? (s.getAttribute("data-ach-icon") || "") : ""; })(), empty: !!empty };'
        . ' });'
        . ' var status = document.getElementById("trophy-vitrine-status");'
        . ' var links = section.querySelectorAll("[data-trophy-slot-open]");'
        . ' return { hidden: hidden, slots: slots, pickerHidden: picker ? picker.hidden : null,'
        . '   status: status ? status.textContent.trim() : "", focusTile2: links.length > 1 && document.activeElement === links[1],'
        . '   count: (document.getElementById("trophy-vitrine-count") || {}).textContent || "" };'
        . '})()'
    );
    pb_check('Erneut in Platz 2 legen füllt die Lücke und schließt die Liste',
        $reAddClicked === 'ok'
        && ($afterReAdd['hidden'] ?? []) === [(string)$trophyPickIds[0], (string)$trophyExtraId, (string)$trophyPickIds[2]]
        && ($afterReAdd['slots'][1]['name'] ?? '') === $trophyExtraName
        && ($afterReAdd['slots'][1]['icon'] ?? '') === $trophyExtraIcon
        && ($afterReAdd['slots'][1]['empty'] ?? true) === false
        && ($afterReAdd['slots'][2]['name'] ?? '') === $trophyPickNames[2]
        && ($afterReAdd['pickerHidden'] ?? false) === true
        && ($afterReAdd['status'] ?? '') === 'In die Vitrine aufgenommen (Platz 2).'
        && !empty($afterReAdd['focusTile2'])
        && str_contains((string)($afterReAdd['count'] ?? ''), '3 von 3'),
        json_encode([$reAddClicked, $afterReAdd], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $openSlot3 = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var links = section ? section.querySelectorAll("[data-trophy-slot-open]") : [];'
        . ' if (links.length < 3) return null;'
        . ' links[2].click();'
        . ' var picker = section.querySelector("[data-trophy-picker]");'
        . ' var title = document.getElementById("trophy-picker-title");'
        . ' var cards = section.querySelectorAll("[data-trophy-card]");'
        . ' var map = {};'
        . ' for (var i = 0; i < cards.length; i++) {'
        . '   var action = cards[i].querySelector("[data-trophy-card-action]");'
        . '   var text = action ? action.querySelector("[data-trophy-card-action-text]") : null;'
        . '   map[cards[i].getAttribute("data-id")] = { value: action ? (action.value || "") : "", text: text ? text.textContent.trim() : "", disabled: action ? action.disabled : null, hidden: action ? action.hidden : null };'
        . ' }'
        . ' return { pickerHidden: picker ? picker.hidden : null, title: title ? title.textContent.trim() : "", cards: map };'
        . '})()'
    );
    pb_check('Tippen auf Platz 3 öffnet die Liste für Platz 3; belegte Karten sind gesperrt, freie wählbar',
        is_array($openSlot3)
        && ($openSlot3['pickerHidden'] ?? true) === false
        && ($openSlot3['title'] ?? '') === 'Erfolg für Platz 3 wählen'
        && ($openSlot3['cards'][(string)$trophyPickIds[2]]['value'] ?? '') === 'remove:3'
        && ($openSlot3['cards'][(string)$trophyPickIds[2]]['text'] ?? '') === 'Entfernen'
        && ($openSlot3['cards'][(string)$trophyPickIds[0]]['text'] ?? '') === 'Belegt Platz 1'
        && ($openSlot3['cards'][(string)$trophyPickIds[0]]['disabled'] ?? false) === true
        && ($openSlot3['cards'][(string)$trophyExtraId]['text'] ?? '') === 'Belegt Platz 2'
        && ($openSlot3['cards'][(string)$trophyExtraId]['disabled'] ?? false) === true
        && ($openSlot3['cards'][(string)$trophyPickIds[1]]['value'] ?? '') === 'pick:3:' . $trophyPickIds[1]
        && ($openSlot3['cards'][(string)$trophyPickIds[1]]['text'] ?? '') === 'In Platz 3 legen'
        && ($openSlot3['cards'][(string)$trophyPickIds[1]]['disabled'] ?? true) === false,
        json_encode($openSlot3, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $slot3ReplaceClicked = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var cards = section ? section.querySelectorAll("[data-trophy-card]") : [];'
        . ' var btn = null;'
        . ' for (var i = 0; i < cards.length; i++) { if (parseInt(cards[i].getAttribute("data-id"), 10) === ' . $trophyPickIds[1] . ') btn = cards[i].querySelector("[data-trophy-card-action]"); }'
        . ' if (!btn || btn.disabled || btn.hidden || btn.value !== "pick:3:' . $trophyPickIds[1] . '") return "fehlt";'
        . ' btn.click(); return "ok";'
        . '})()'
    );
    usleep(150000);
    $afterSlot3Replace = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var form = document.getElementById("trophy-vitrine-form");'
        . ' var picker = section.querySelector("[data-trophy-picker]");'
        . ' var hidden = Array.prototype.map.call(form ? form.querySelectorAll("[data-trophy-hidden]") : [], function (i) { return i.value; });'
        . ' var slots = Array.prototype.map.call(section.querySelectorAll(".pe-trophy-slot"), function (li) {'
        . '   var btn = li.querySelector("[data-trophy-slot-open]");'
        . '   var name = btn ? btn.querySelector(".trophy-name") : null;'
        . '   return { name: name ? name.textContent.trim() : "", expanded: btn ? btn.getAttribute("aria-expanded") : "" };'
        . ' });'
        . ' var status = document.getElementById("trophy-vitrine-status");'
        . ' var links = section.querySelectorAll("[data-trophy-slot-open]");'
        . ' return { hidden: hidden, slots: slots, pickerHidden: picker ? picker.hidden : null,'
        . '   status: status ? status.textContent.trim() : "", focusTile3: links.length > 2 && document.activeElement === links[2] };'
        . '})()'
    );
    pb_check('Erfolg in Platz 3 legen ersetzt den bisherigen Erfolg und fokussiert die Kachel',
        $slot3ReplaceClicked === 'ok'
        && ($afterSlot3Replace['hidden'] ?? []) === [(string)$trophyPickIds[0], (string)$trophyExtraId, (string)$trophyPickIds[1]]
        && ($afterSlot3Replace['slots'][2]['name'] ?? '') === $trophyPickNames[1]
        && ($afterSlot3Replace['slots'][1]['name'] ?? '') === $trophyExtraName
        && ($afterSlot3Replace['slots'][2]['expanded'] ?? '') === 'false'
        && ($afterSlot3Replace['pickerHidden'] ?? false) === true
        && ($afterSlot3Replace['status'] ?? '') === 'In die Vitrine aufgenommen (Platz 3).'
        && !empty($afterSlot3Replace['focusTile3']),
        json_encode([$slot3ReplaceClicked, $afterSlot3Replace], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Schließen mit Escape und mit dem Schließen-Link; der Fokus kehrt zur Kachel zurück.
    $escapeState = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' if (!section) return null;'
        . ' var links = section.querySelectorAll("[data-trophy-slot-open]");'
        . ' if (links.length < 1) return null;'
        . ' links[0].click();'
        . ' var picker = section.querySelector("[data-trophy-picker]");'
        . ' var opened = picker && !picker.hidden;'
        . ' var ev = new KeyboardEvent("keydown", { key: "Escape", bubbles: true, cancelable: true });'
        . ' section.dispatchEvent(ev);'
        . ' return { opened: !!opened, pickerHidden: picker ? picker.hidden : null,'
        . '   focusTile1: document.activeElement === links[0], expanded: links[0].getAttribute("aria-expanded"), active: links[0].classList.contains("is-active") };'
        . '})()'
    );
    pb_check('Escape schließt die Erfolgsliste und setzt den Fokus zurück auf die Platz-Kachel',
        is_array($escapeState)
        && !empty($escapeState['opened'])
        && ($escapeState['pickerHidden'] ?? false) === true
        && !empty($escapeState['focusTile1'])
        && ($escapeState['expanded'] ?? '') === 'false'
        && ($escapeState['active'] ?? true) === false,
        json_encode($escapeState, JSON_UNESCAPED_UNICODE));
    $closeState = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' if (!section) return null;'
        . ' var links = section.querySelectorAll("[data-trophy-slot-open]");'
        . ' if (links.length < 2) return null;'
        . ' var search = section.querySelector("[data-trophy-search]");'
        . ' if (search) { search.value = "zzzzzz"; search.dispatchEvent(new Event("input", { bubbles: true })); }'
        . ' var rareChip = section.querySelector("[data-trophy-filter=rare]"); if (rareChip) rareChip.click();'
        . ' var gameSel = section.querySelector("[data-trophy-game]");'
        . ' if (gameSel && gameSel.options.length > 1) { gameSel.value = gameSel.options[1].value; gameSel.dispatchEvent(new Event("change", { bubbles: true })); }'
        . ' var sortSel = section.querySelector("[data-trophy-sort]");'
        . ' if (sortSel) { sortSel.value = "name"; sortSel.dispatchEvent(new Event("change", { bubbles: true })); }'
        . ' history.replaceState(null, "", "/profile.php?edit=1&trophy_slot=2");'
        . ' links[1].click();'
        . ' var picker = section.querySelector("[data-trophy-picker]");'
        . ' var close = section.querySelector("[data-trophy-picker-close]");'
        . ' var opened = picker && !picker.hidden;'
        . ' if (close) close.click();'
        . ' var visibleCards = 0;'
        . ' var cards = section.querySelectorAll("[data-trophy-card]");'
        . ' for (var i = 0; i < cards.length; i++) { if (!cards[i].hidden) visibleCards++; }'
        . ' return { hadClose: !!close, opened: !!opened, pickerHidden: picker ? picker.hidden : null,'
        . '   focusTile2: document.activeElement === links[1], expanded: links[1].getAttribute("aria-expanded"),'
        . '   stillEdit: location.search === "?edit=1&tab=vitrine", searchCleared: search ? search.value === "" : true,'
        . '   chipsReset: Array.prototype.map.call(section.querySelectorAll("[data-trophy-filter]"), function (b) { return b.getAttribute("aria-pressed"); }).join(","),'
        . '   gameValue: gameSel ? gameSel.value : "x", sortValue: sortSel ? sortSel.value : "x",'
        . '   visibleCards: visibleCards,'
        . '   hidden: Array.prototype.map.call(document.querySelectorAll("#trophy-vitrine-form [data-trophy-hidden]"), function (i) { return i.value; }) };'
        . '})()'
    );
    pb_check('Schließen-Link schließt die Liste ohne Navigation, leert Suche und Platz-Parameter, setzt Filter zurück und behält die Auswahl',
        is_array($closeState)
        && !empty($closeState['hadClose']) && !empty($closeState['opened'])
        && ($closeState['pickerHidden'] ?? false) === true
        && !empty($closeState['focusTile2'])
        && ($closeState['expanded'] ?? '') === 'false'
        && !empty($closeState['stillEdit'])
        && !empty($closeState['searchCleared'])
        && ($closeState['chipsReset'] ?? '') === 'true,false,false'
        && ($closeState['gameValue'] ?? 'x') === ''
        && ($closeState['sortValue'] ?? 'x') === 'default'
        && ($closeState['visibleCards'] ?? 0) === $mainCardCount
        && ($closeState['hidden'] ?? []) === [(string)$trophyPickIds[0], (string)$trophyExtraId, (string)$trophyPickIds[1]],
        json_encode($closeState, JSON_UNESCAPED_UNICODE));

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

    // Editor bei 700 px: Der Dialog hat 18 px Innenabstand, die Vorschau läuft
    // trotzdem bündig und ohne waagerechten Überlauf (Bereich 641–760 px).
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 700, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    pb_check('Profil-Editor lädt bei 700 px neu', pb_reload($cdp));
    usleep(300000);
    $tabletPreview = $cdp->evaluate(
        '(function () {'
        . ' var root = document.getElementById("profile-preview");'
        . ' var box = document.querySelector("#profile-edit.open .profile-edit-box");'
        . ' if (!root || !box) return null;'
        . ' var r = root.getBoundingClientRect(); var br = box.getBoundingClientRect();'
        . ' return {'
        . '   fits: box.scrollWidth <= box.clientWidth + 1,'
        . '   scrollWidth: box.scrollWidth, clientWidth: box.clientWidth,'
        . '   inBox: r.left >= br.left - 1 && r.right <= br.right + 1,'
        . '   inViewport: r.left >= -1 && r.right <= window.innerWidth + 1,'
        . '   bleed: Math.round(r.left - br.left),'
        . '   pad: getComputedStyle(box).paddingLeft,'
        . '   marginLeft: getComputedStyle(root).marginLeft,'
        . '   sticky: getComputedStyle(root).position === "sticky"'
        . ' };'
        . '})()'
    );
    pb_check('Vorschau und Dialog laufen bei 700 px ohne Überlauf und bündig',
        is_array($tabletPreview)
        && !empty($tabletPreview['fits'])
        && !empty($tabletPreview['inBox'])
        && !empty($tabletPreview['inViewport'])
        && !empty($tabletPreview['sticky'])
        && (string)($tabletPreview['pad'] ?? '') === '18px'
        && (string)($tabletPreview['marginLeft'] ?? '') === '-18px'
        && (int)($tabletPreview['bleed'] ?? 99) >= 0 && (int)($tabletPreview['bleed'] ?? 99) <= 2,
        json_encode($tabletPreview, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Editor bei 320 px: einspaltige Vorschau, Karten und Dialog ohne Überlauf.
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 720, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    pb_check('Profil-Editor lädt bei 320 px neu', pb_reload($cdp));
    usleep(300000);
    $smallOpened = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var links = section ? section.querySelectorAll("[data-trophy-slot-open]") : [];'
        . ' if (!links.length) return "fehlt";'
        . ' links[0].click(); return "ok";'
        . '})()'
    );
    usleep(400000);
    $smallEditor = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' if (!section) return null;'
        . ' var picker = section.querySelector("[data-trophy-picker]");'
        . ' var search = section.querySelector("[data-trophy-search]");'
        . ' var action = section.querySelector("[data-trophy-card-action]");'
        . ' var slots = Array.prototype.slice.call(section.querySelectorAll(".pe-trophy-slot"));'
        . ' var rects = slots.map(function (li) { var r = li.getBoundingClientRect(); return { left: r.left, right: r.right, top: r.top, bottom: r.bottom }; });'
        . ' var cards = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-card]"));'
        . ' var grid = section.querySelector(".pe-trophy-slots");'
        . ' var cs = grid ? getComputedStyle(grid) : null;'
        . ' var box = document.querySelector(".profile-edit-box");'
        . ' var pickerRect = picker ? picker.getBoundingClientRect() : null;'
        . ' var searchRect = search ? search.getBoundingClientRect() : null;'
        . ' return {'
        . '   scrollWidth: document.documentElement.scrollWidth, innerWidth: window.innerWidth,'
        . '   pickerOpen: !!(picker && !picker.hidden),'
        . '   columns: cs ? cs.gridTemplateColumns.trim().split(/\\s+/).length : 0,'
        . '   stacked: rects.length === 3 && rects[1].top >= rects[0].bottom - 0.5 && rects[2].top >= rects[1].bottom - 0.5,'
        . '   slotsInBounds: rects.length === 3 && rects.every(function (r) { return r.left >= -1 && r.right <= window.innerWidth + 1; }),'
        . '   cardsInBounds: cards.length >= 4 && cards.every(function (c) { var r = c.getBoundingClientRect(); return r.height > 0 && r.left >= -1 && r.right <= window.innerWidth + 1 && c.scrollWidth <= c.clientWidth + 1; }),'
        . '   pickerInBounds: !!pickerRect && pickerRect.height > 0 && pickerRect.left >= -1 && pickerRect.right <= window.innerWidth + 1 && picker.scrollWidth <= picker.clientWidth + 1,'
        . '   searchFits: !!searchRect && searchRect.width > 0 && searchRect.left >= -1 && searchRect.right <= window.innerWidth + 1,'
        . '   filtersRect: (function () { var f = section.querySelector(".pe-trophy-filters"); if (!f) return null; var r = f.getBoundingClientRect(); return { width: r.width, height: r.height, left: r.left, right: r.right, scrollWidth: f.scrollWidth, clientWidth: f.clientWidth }; })(),'
        . '   selectsFit: Array.prototype.slice.call(section.querySelectorAll(".pe-trophy-select")).every(function (s) { var r = s.getBoundingClientRect(); return r.width > 0 && r.height > 0 && r.left >= -1 && r.right <= window.innerWidth + 1; }),'
        . '   actionVisible: !!(action && !action.hidden && !action.disabled),'
        . '   boxFits: box ? box.scrollWidth <= box.clientWidth + 1 : false'
        . ' };'
        . '})()'
    );
    pb_check('Profil-Editor mit offener Erfolgsliste läuft bei 320 px nicht über',
        $smallOpened === 'ok' && is_array($smallEditor)
        && (int)($smallEditor['scrollWidth'] ?? 999) <= 321
        && (int)($smallEditor['columns'] ?? 0) === 1
        && !empty($smallEditor['pickerOpen'])
        && !empty($smallEditor['stacked'])
        && !empty($smallEditor['slotsInBounds'])
        && !empty($smallEditor['cardsInBounds'])
        && !empty($smallEditor['pickerInBounds'])
        && !empty($smallEditor['searchFits'])
        && is_array($smallEditor['filtersRect'] ?? null)
        && ($smallEditor['filtersRect']['height'] ?? 0) > 0
        && ($smallEditor['filtersRect']['width'] ?? 0) > 0
        && ($smallEditor['filtersRect']['left'] ?? -99) >= -1
        && ($smallEditor['filtersRect']['right'] ?? 9999) <= (int)($smallEditor['innerWidth'] ?? 0) + 1
        && ($smallEditor['filtersRect']['scrollWidth'] ?? 9999) <= ($smallEditor['filtersRect']['clientWidth'] ?? 0) + 1
        && !empty($smallEditor['selectsFit'])
        && !empty($smallEditor['actionVisible'])
        && !empty($smallEditor['boxFits']),
        json_encode($smallEditor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $smallPreview = $cdp->evaluate(
        '(function () {'
        . ' var root = document.getElementById("profile-preview");'
        . ' var box = document.querySelector("#profile-edit.open .profile-edit-box");'
        . ' if (!root || !box) return null;'
        . ' var r = root.getBoundingClientRect(); var br = box.getBoundingClientRect();'
        . ' var tiles = Array.prototype.slice.call(root.querySelectorAll(".pe-pv-trophy"));'
        . ' var grid = root.querySelector(".pe-pv-trophy-list");'
        . ' var cs = grid ? getComputedStyle(grid) : null;'
        . ' var hint = root.querySelector(".pe-preview-caption-hint");'
        . ' var before = r.top - br.top;'
        . ' box.scrollTop = 240;'
        . ' var r2 = root.getBoundingClientRect(); var br2 = box.getBoundingClientRect();'
        . ' var after = r2.top - br2.top;'
        . ' var visibleAfter = r2.top >= br2.top - 1 && r2.bottom <= br2.bottom + 1;'
        . ' box.scrollTop = 0;'
        . ' return {'
        . '   inBounds: r.left >= -1 && r.right <= window.innerWidth + 1 && r.top >= br.top - 1 && r.bottom <= br.bottom + 1,'
        . '   height: Math.round(r.height), width: Math.round(r.width), viewport: window.innerWidth,'
        . '   columns: cs ? cs.gridTemplateColumns.trim().split(/\\s+/).length : 0,'
        . '   tilesInBounds: tiles.length === 3 && tiles.every(function (t) { var tr = t.getBoundingClientRect(); return tr.width > 0 && tr.left >= -1 && tr.right <= window.innerWidth + 1; }),'
        . '   tileTops: tiles.map(function (t) { return Math.round(t.getBoundingClientRect().top); }),'
        . '   hintHidden: hint ? getComputedStyle(hint).display === "none" : null,'
        . '   avatarSize: Math.round(root.querySelector("[data-preview-avatar-el]").getBoundingClientRect().width),'
        . '   before: before, after: after, visibleAfter: visibleAfter, fits: box.scrollWidth <= box.clientWidth + 1'
        . ' };'
        . '})()'
    );
    pb_check('Vorschau bleibt bei 320 px kompakt, einreihig und oben stehen',
        is_array($smallPreview)
        && !empty($smallPreview['inBounds']) && !empty($smallPreview['fits'])
        && (int)($smallPreview['width'] ?? 0) <= 321
        && (int)($smallPreview['height'] ?? 999) <= 250
        && (int)($smallPreview['columns'] ?? 0) === 3
        && !empty($smallPreview['tilesInBounds'])
        && count(array_unique((array)($smallPreview['tileTops'] ?? []))) === 1
        && !empty($smallPreview['hintHidden'])
        && (int)($smallPreview['avatarSize'] ?? 99) <= 48
        && (float)($smallPreview['before'] ?? 999) <= 40
        && (float)($smallPreview['after'] ?? 999) >= -1 && (float)($smallPreview['after'] ?? 999) <= 40
        && !empty($smallPreview['visibleAfter']),
        json_encode($smallPreview, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $smallTabs = $cdp->evaluate(
        '(function () {'
        . ' var tablist = document.querySelector("[data-pe-tabs]");'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' var box = overlay ? overlay.querySelector(".profile-edit-box") : null;'
        . ' if (!tablist || !overlay || !box) return null;'
        . ' var tabs = Array.prototype.slice.call(tablist.querySelectorAll("[data-pe-tab]"));'
        . ' var rows = tabs.map(function (t) {'
        . '   var r = t.getBoundingClientRect(); var span = t.querySelector("span"); var icon = t.querySelector(".icon");'
        . '   var sr = span ? span.getBoundingClientRect() : null; var ir = icon ? icon.getBoundingClientRect() : null;'
        . '   return { key: t.getAttribute("data-pe-tab"), left: r.left, right: r.right, top: Math.round(r.top), bottom: r.bottom, height: r.height, width: r.width,'
        . '     labelFits: !!sr && sr.width > 0 && sr.left >= r.left - 0.5 && sr.right <= r.right + 0.5,'
        . '     iconFits: !ir || (ir.width > 0 && ir.left >= r.left - 0.5 && ir.right <= r.right + 0.5) };'
        . ' });'
        . ' var lr = tablist.getBoundingClientRect(); var br = box.getBoundingClientRect();'
        . ' var activeBefore = tabs.filter(function (t) { return t.getAttribute("aria-selected") === "true"; }).map(function (t) { return t.getAttribute("data-pe-tab"); }).join(",");'
        . ' var panel = function (key) { return overlay.querySelector("[data-pe-panel=\\"" + key + "\\"]"); };'
        . ' var visible = function (el) { if (!el || el.hidden) return false; var r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0; };'
        . ' var out = { innerWidth: window.innerWidth, docWidth: document.documentElement.scrollWidth, boxFits: box.scrollWidth <= box.clientWidth + 1,'
        . '   rows: rows, oneRow: rows.length === 3 && Math.abs(rows[0].top - rows[1].top) < 2 && Math.abs(rows[1].top - rows[2].top) < 2,'
        . '   inBounds: rows.length === 3 && rows.every(function (r) { return r.left >= br.left - 1 && r.right <= br.right + 1 && r.left >= -1 && r.right <= window.innerWidth + 1 && r.height >= 36; }),'
        . '   listFits: lr.left >= br.left - 1 && lr.right <= br.right + 1 && lr.width <= br.width + 1,'
        . '   activeBefore: activeBefore, vitrineVisibleBefore: visible(panel("vitrine")), lookHiddenBefore: !visible(panel("look")) };'
        . ' tabs[0].click();'
        . ' var preview = document.getElementById("profile-preview");'
        . ' var pr = preview ? preview.getBoundingClientRect() : null; var br2 = box.getBoundingClientRect();'
        . ' out.lookSwitch = { active: window.NexusProfileTabs ? window.NexusProfileTabs.active() : "", lookVisible: visible(panel("look")), vitrineHidden: !visible(panel("vitrine")),'
        . '   urlTab: (/[?&]tab=([a-z]+)/.exec(location.search) || ["", ""])[1], scrollTop: box.scrollTop, boxFits: box.scrollWidth <= box.clientWidth + 1,'
        . '   previewInBounds: !!pr && pr.left >= br2.left - 1 && pr.right <= br2.right + 1 && pr.top >= br2.top - 1 && pr.bottom <= br2.bottom + 1,'
        . '   avatarInBounds: (function () { var a = overlay.querySelector("[data-pe-panel=\\"look\\"] button[data-preview-avatar]"); if (!a) return false; var r = a.getBoundingClientRect(); return r.width > 0 && r.left >= br2.left - 1 && r.right <= br2.right + 1; })() };'
        . ' tabs[1].click();'
        . ' out.backToVitrine = { active: window.NexusProfileTabs ? window.NexusProfileTabs.active() : "", vitrineVisible: visible(panel("vitrine")), urlTab: (/[?&]tab=([a-z]+)/.exec(location.search) || ["", ""])[1] };'
        . ' return out;'
        . '})()'
    );
    pb_check('Reiter passen bei 320 px in eine Zeile, sind gut tippbar und wechseln Look und Vitrine',
        is_array($smallTabs)
        && ($smallTabs['innerWidth'] ?? 0) === 320
        && (int)($smallTabs['docWidth'] ?? 999) <= 321
        && !empty($smallTabs['boxFits'])
        && count($smallTabs['rows'] ?? []) === 3
        && !empty($smallTabs['oneRow'])
        && !empty($smallTabs['inBounds'])
        && !empty($smallTabs['listFits'])
        && count(array_filter((array)($smallTabs['rows'] ?? []), static fn($r) => !empty($r['labelFits']) && !empty($r['iconFits']))) === 3
        && ($smallTabs['activeBefore'] ?? '') === 'vitrine'
        && !empty($smallTabs['vitrineVisibleBefore'])
        && !empty($smallTabs['lookHiddenBefore'])
        && ($smallTabs['lookSwitch']['active'] ?? '') === 'look'
        && !empty($smallTabs['lookSwitch']['lookVisible'])
        && !empty($smallTabs['lookSwitch']['vitrineHidden'])
        && ($smallTabs['lookSwitch']['urlTab'] ?? '') === 'look'
        && (int)($smallTabs['lookSwitch']['scrollTop'] ?? -1) === 0
        && !empty($smallTabs['lookSwitch']['boxFits'])
        && !empty($smallTabs['lookSwitch']['previewInBounds'])
        && !empty($smallTabs['lookSwitch']['avatarInBounds'])
        && ($smallTabs['backToVitrine']['active'] ?? '') === 'vitrine'
        && !empty($smallTabs['backToVitrine']['vitrineVisible'])
        && ($smallTabs['backToVitrine']['urlTab'] ?? '') === 'vitrine',
        json_encode($smallTabs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 1100, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);

    // Spielseite: Spielleiste zeigt gesperrten Erfolg mit Fortschritt und „Fast geschafft“.
    $stackGameId = (int)db_val('SELECT id FROM games WHERE game_key = "stack"');
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, variant, score_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "medium", "original", 22, 0, 0, 0, 0, "{}", NOW())',
        [$userId, $stackGameId]
    );
    $cdp->navigate($baseUrl . '/games/stack/', '/games/stack/');
    pb_check('Spielleiste auf der Spielseite ist vorhanden', chrome_test_wait(
        $cdp,
        'document.readyState === "complete" && !!document.querySelector("details.ach-strip")',
        15,
        'Spielleiste'
    ));
    $stripState = $cdp->evaluate(
        '(function () {'
        . ' var strip = document.querySelector("details.ach-strip");'
        . ' if (!strip) return null;'
        . ' strip.open = true;'
        . ' var near = null, zero = null;'
        . ' var items = strip.querySelectorAll(".ach-strip-item");'
        . ' for (var i = 0; i < items.length; i++) {'
        . '   if (items[i].textContent.indexOf("Bestwert 22 von 25") !== -1) near = items[i];'
        . '   if (items[i].textContent.indexOf("Tausend auf Experte") !== -1) zero = items[i];'
        . ' }'
        . ' if (!near) return { near: false };'
        . ' var p = near.querySelector(".ach-progress");'
        . ' var t = near.querySelector(".ach-progress-text");'
        . ' var b = near.querySelector(".ach-progress-near");'
        . ' var fill = p ? p.querySelector(".ach-progress-bar > span") : null;'
        . ' var track = p ? p.querySelector(".ach-progress-bar") : null;'
        . ' var wrap = near.querySelector(".ach-strip-text");'
        . ' var desc = wrap ? wrap.querySelector(":scope > span") : null;'
        . ' var trackWidth = track ? track.getBoundingClientRect().width : 0;'
        . ' return {'
        . '   nearClass: near.className,'
        . '   wrapperTag: wrap ? wrap.tagName : "",'
        . '   nearText: t ? t.textContent.trim() : "",'
        . '   nearBadge: b ? b.textContent.trim() : "",'
        . '   nearBadgeColor: b ? window.getComputedStyle(b).color : "",'
        . '   nearTextColor: t ? window.getComputedStyle(t).color : "",'
        . '   descColor: desc ? window.getComputedStyle(desc).color : "",'
        . '   nearWidth: (fill && trackWidth > 0) ? fill.getBoundingClientRect().width / trackWidth : 0,'
        . '   nearOpacity: window.getComputedStyle(near).opacity,'
        . '   textOpacity: t ? window.getComputedStyle(t).opacity : "0",'
        . '   borderColor: window.getComputedStyle(near).borderTopColor,'
        . '   zeroHasBar: !!(zero && zero.querySelector(".ach-progress")),'
        . '   stripOpen: strip.open'
        . ' };'
        . '})()'
    );
    pb_check('Spielleiste zeigt angemeldet „Bestwert 22 von 25“ mit Fast geschafft und ohne Balken bei 0',
        is_array($stripState)
        && str_contains((string)($stripState['nearClass'] ?? ''), 'open')
        && str_contains((string)($stripState['nearClass'] ?? ''), 'is-near')
        && ($stripState['wrapperTag'] ?? '') === 'DIV'
        && ($stripState['nearText'] ?? '') === 'Bestwert 22 von 25'
        && ($stripState['nearBadge'] ?? '') === 'Fast geschafft'
        && ($stripState['nearBadgeColor'] ?? '') === 'rgb(255, 210, 125)'
        && ($stripState['nearTextColor'] ?? '') === 'rgb(242, 243, 245)'
        && ($stripState['descColor'] ?? '') === 'rgb(160, 165, 175)'
        && (float)($stripState['nearWidth'] ?? 0) >= 0.8 && (float)($stripState['nearWidth'] ?? 0) <= 0.95
        && (float)($stripState['nearOpacity'] ?? 0) === 1.0
        && (float)($stripState['textOpacity'] ?? 0) === 1.0
        && str_contains((string)($stripState['borderColor'] ?? ''), '240, 180, 91')
        && ($stripState['zeroHasBar'] ?? true) === false
        && !empty($stripState['stripOpen']),
        json_encode($stripState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Eigenes Profil: Vitrine, kompakte Erfolgskarte und Link zur Erfolgsseite.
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
        . ' return {'
        . '   names: tiles.map(function (a) { var n = a.querySelector(".trophy-name"); return n ? n.textContent.trim() : ""; }),'
        . '   hrefs: tiles.map(function (a) { return a.getAttribute("href") || ""; }),'
        . '   editLink: Array.prototype.some.call(achCard.querySelectorAll("a"), function (a) { return (a.getAttribute("href") || "").indexOf("edit=1") !== -1; }),'
        . '   linkToAchievements: Array.prototype.some.call(achCard.querySelectorAll("a"), function (a) { return (a.getAttribute("href") || "").indexOf("achievements.php") !== -1; }),'
        . '   compactCard: achCard.classList.contains("ach-profile-card"),'
        . '   hasProgress: !!achCard.querySelector(".ach-profile-progress"),'
        . '   cardCount: achCard.querySelectorAll(".ach-card").length'
        . ' };'
        . '})()'
    );
    $ownHrefsOk = is_array($ownProfileState) && count($ownProfileState['hrefs'] ?? []) === 3;
    foreach ((array)($ownProfileState['hrefs'] ?? []) as $ownHrefIndex => $ownHref) {
        $ownHrefId = $expectedTrophyOrder[$ownHrefIndex] ?? 0;
        if (!str_ends_with((string)$ownHref, 'achievements.php?erfolg=' . $ownHrefId . '#erfolg-' . $ownHrefId)) $ownHrefsOk = false;
    }
    pb_check('Eigenes Profil zeigt Vitrine und kompakte Erfolgskarte statt der vollen Liste', (
        is_array($ownProfileState)
        && ($ownProfileState['names'] ?? []) === [$trophyPickNames[0], $trophyExtraName, $trophyPickNames[1]]
        && $ownHrefsOk
        && !empty($ownProfileState['editLink'])
        && !empty($ownProfileState['linkToAchievements'])
        && !empty($ownProfileState['compactCard'])
        && !empty($ownProfileState['hasProgress'])
        && (int)($ownProfileState['cardCount'] ?? -1) === 0
    ), json_encode($ownProfileState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Eigene Erfolgsseite: Karten mit direkter Auswahl, Seltenheit und Ankern.
    $cdp->navigate($baseUrl . '/achievements.php', '/achievements.php');
    pb_check('Eigene Erfolgsseite lädt mit allen Erfolgskarten', chrome_test_wait(
        $cdp,
        'document.readyState === "complete" && !!document.getElementById("erfolg-' . $trophyPickIds[0] . '") && document.querySelectorAll(".ach-card").length > 3',
        15,
        'Erfolgsseite mit Karten'
    ));
    usleep(200000);
    $ownAchState = $cdp->evaluate(
        '(function () {'
        . ' var achCard = document.getElementById("achievements");'
        . ' if (!achCard) return null;'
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
        . '   var icon = c.querySelector(".ach-icon");'
        . '   var group = c.closest("details");'
        . '   return { op: op ? op.value : "", button: button ? button.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '     icon: (function () { var s = icon ? icon.querySelector("svg.ach-symbol") : null; return s ? (s.getAttribute("data-ach-icon") || "") : ""; })(),'
        . '     buttonDisabled: button ? button.disabled : null, buttonTitle: button ? (button.getAttribute("title") || "") : "",'
        . '     badge: badge ? badge.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '     rarity: rarity ? rarity.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '     desc: desc ? desc.textContent.trim() : "", groupOpen: group ? group.open : null };'
        . ' }'
        . ' return {'
        . '   editLink: Array.prototype.some.call(document.querySelectorAll("a"), function (a) { var h = a.getAttribute("href") || ""; return h.indexOf("edit=1") !== -1 && h.indexOf("tab=vitrine") !== -1; }),'
        . '   pick0: cardState(' . $trophyPickIds[0] . '),'
        . '   pick1: cardState(' . $trophyPickIds[1] . '),'
        . '   pick2: cardState(' . $trophyPickIds[2] . '),'
        . '   extra: cardState(' . $trophyExtraId . ')'
        . ' };'
        . '})()'
    );
    pb_check('Eigene Erfolgsseite zeigt Karten mit direkter Vitrinen-Auswahl', (
        is_array($ownAchState)
        && !empty($ownAchState['editLink'])
        && ($ownAchState['pick0']['op'] ?? '') === 'remove'
        && str_contains((string)($ownAchState['pick0']['badge'] ?? ''), 'Platz 1 in der Vitrine')
        && str_contains((string)($ownAchState['pick0']['rarity'] ?? ''), $trophyRarityTexts[0])
        && ($ownAchState['pick0']['desc'] ?? '') === $trophyPickDescs[0]
        && ($ownAchState['pick0']['icon'] ?? '') === $trophyPickIcons[0]
        && ($ownAchState['pick1']['icon'] ?? '') === $trophyPickIcons[1]
        && ($ownAchState['extra']['icon'] ?? '') === $trophyExtraIcon
        && ($ownAchState['pick0']['groupOpen'] ?? true) === false
        && ($ownAchState['pick1']['op'] ?? '') === 'remove'
        && str_contains((string)($ownAchState['pick1']['badge'] ?? ''), 'Platz 3 in der Vitrine')
        && ($ownAchState['pick2']['op'] ?? '') === 'add'
        && ($ownAchState['pick2']['buttonDisabled'] ?? false) === true
        && str_contains((string)($ownAchState['pick2']['buttonTitle'] ?? ''), 'Vitrine ist voll')
        && str_contains((string)($ownAchState['extra']['badge'] ?? ''), 'Platz 2 in der Vitrine')
        && str_contains((string)($ownAchState['extra']['rarity'] ?? ''), $trophyExtraRarity['text'])
    ), json_encode($ownAchState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Gesperrte Erfolge: Stand, „Fast geschafft“ und lesbare Darstellung.
    $nearWinId = (int)db_val("SELECT id FROM achievements WHERE condition_type = 'gamemaxscore:stack' AND condition_value = 25");
    $farWinId = (int)db_val("SELECT id FROM achievements WHERE condition_type = 'gamemaxscore:stack' AND condition_value = 50");
    $zeroFriendId = (int)db_val("SELECT id FROM achievements WHERE ach_key = 'friends_10'");
    $recordBreakId = (int)db_val("SELECT id FROM achievements WHERE ach_key = 'record_break'");
    $achProgressState = $cdp->evaluate(
        '(function () {'
        . ' function card(id) { return document.getElementById("erfolg-" + id); }'
        . ' var near = card(' . $nearWinId . ');'
        . ' var far = card(' . $farWinId . ');'
        . ' var zero = card(' . $zeroFriendId . ');'
        . ' var record = card(' . $recordBreakId . ');'
        . ' if (!near || !far || !zero || !record) return { missing: true };'
        . ' var group = near.closest("details");'
        . ' var wasOpen = group ? group.open : false;'
        . ' if (group) group.open = true;'
        . ' var p = near.querySelector(".ach-progress");'
        . ' var t = p ? p.querySelector(".ach-progress-text") : null;'
        . ' var b = p ? p.querySelector(".ach-progress-near") : null;'
        . ' var fill = p ? p.querySelector(".ach-progress-bar > span") : null;'
        . ' var track = p ? p.querySelector(".ach-progress-bar") : null;'
        . ' var nearRect = near.getBoundingClientRect();'
        . ' var badgeRect = b ? b.getBoundingClientRect() : null;'
        . ' var trackWidth = track ? track.getBoundingClientRect().width : 0;'
        . ' var state = {'
        . '   nearClass: near.className,'
        . '   nearTitle: near.getAttribute("title") || "",'
        . '   nearText: t ? t.textContent.trim() : "",'
        . '   nearBadge: b ? b.textContent.trim() : "",'
        . '   nearBadgeColor: b ? window.getComputedStyle(b).color : "",'
        . '   nearTextColor: t ? window.getComputedStyle(t).color : "",'
        . '   nearWidth: (fill && trackWidth > 0) ? fill.getBoundingClientRect().width / trackWidth : 0,'
        . '   nearBorder: window.getComputedStyle(near).borderTopStyle,'
        . '   nearBorderColor: window.getComputedStyle(near).borderTopColor,'
        . '   nearOpacity: window.getComputedStyle(near).opacity,'
        . '   textOpacity: t ? window.getComputedStyle(t).opacity : "0",'
        . '   badgeInCard: !!(badgeRect && nearRect.width > 0 && badgeRect.right <= nearRect.right + 1 && badgeRect.left >= nearRect.left - 1),'
        . '   badgeVisible: !!(b && badgeRect && badgeRect.width > 0),'
        . '   farClass: far.className,'
        . '   farTitle: far.getAttribute("title") || "",'
        . '   farText: (far.querySelector(".ach-progress-text") || {}).textContent || "",'
        . '   farBorder: window.getComputedStyle(far).borderTopStyle,'
        . '   farBorderColor: window.getComputedStyle(far).borderTopColor,'
        . '   zeroHasBar: !!zero.querySelector(".ach-progress"),'
        . '   zeroTitle: zero.getAttribute("title") || "",'
        . '   recordHasBar: !!record.querySelector(".ach-progress"),'
        . '   recordTitle: record.getAttribute("title") || ""'
        . ' };'
        . ' if (group) group.open = wasOpen;'
        . ' return state;'
        . '})()'
    );
    pb_check('Erfolgsseite zeigt gesperrte Erfolge mit Stand, Balken und Fast-geschafft-Markierung',
        is_array($achProgressState)
        && str_contains((string)($achProgressState['nearClass'] ?? ''), 'locked')
        && str_contains((string)($achProgressState['nearClass'] ?? ''), 'is-near')
        && ($achProgressState['nearTitle'] ?? '') === 'Fast geschafft · Bestwert 22 von 25'
        && ($achProgressState['nearText'] ?? '') === 'Bestwert 22 von 25'
        && ($achProgressState['nearBadge'] ?? '') === 'Fast geschafft'
        && ($achProgressState['nearBadgeColor'] ?? '') === 'rgb(255, 210, 125)'
        && ($achProgressState['nearTextColor'] ?? '') === 'rgb(242, 243, 245)'
        && !empty($achProgressState['badgeInCard']) && !empty($achProgressState['badgeVisible'])
        && (float)($achProgressState['nearWidth'] ?? 0) >= 0.8 && (float)($achProgressState['nearWidth'] ?? 0) <= 0.95
        && ($achProgressState['nearBorder'] ?? '') === 'solid'
        && str_contains((string)($achProgressState['nearBorderColor'] ?? ''), '240, 180, 91')
        && (float)($achProgressState['nearOpacity'] ?? 0) === 1.0
        && (float)($achProgressState['textOpacity'] ?? 0) === 1.0,
        json_encode($achProgressState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    pb_check('Erfolgsseite zeigt unter 75 % ohne Markierung und blendet Balken bei 0 oder ohne Zähler aus',
        is_array($achProgressState)
        && ($achProgressState['farClass'] ?? '') === 'ach-card locked'
        && ($achProgressState['farTitle'] ?? '') === 'Noch gesperrt · Bestwert 22 von 50'
        && ($achProgressState['farText'] ?? '') === 'Bestwert 22 von 50'
        && ($achProgressState['farBorder'] ?? '') === 'dashed'
        && !str_contains((string)($achProgressState['farBorderColor'] ?? ''), '240, 180, 91')
        && ($achProgressState['zeroHasBar'] ?? true) === false
        && ($achProgressState['zeroTitle'] ?? '') === 'Noch gesperrt'
        && ($achProgressState['recordHasBar'] ?? true) === false
        && ($achProgressState['recordTitle'] ?? '') === 'Noch gesperrt',
        json_encode($achProgressState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Klick auf die erste Vitrinen-Kachel im Profil führt zur Erfolgskarte.
    $cdp->navigate($baseUrl . '/profile.php', '/profile.php');
    pb_check('Profil lädt für den Klick auf die Vitrinen-Kachel', chrome_test_wait(
        $cdp,
        'document.readyState === "complete" && !!document.querySelector(".profile-head .profile-trophies .trophy-tile-link")',
        15,
        'Profil mit Vitrinen-Kachel'
    ));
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
        . ' if (String(location.pathname) !== "/achievements.php") return false;'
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
        . ' var side = document.querySelector(".ach-side-card .card-sub");'
        . ' var alert = document.querySelector("#achievements .alert-success[role=status]");'
        . ' return { op: op ? op.value : "", button: btn ? btn.textContent.replace(/\\s+/g, " ").trim() : "", disabled: btn ? btn.disabled : null,'
        . '   hasBadge: !!badge, sideText: side ? side.textContent.replace(/\\s+/g, " ").trim() : "", alertInCard: !!(alert && alert.closest("#achievements")),'
        . '   active: !!(card && document.activeElement === card) };'
        . '})()'
    );
    pb_check('Entfernen über die Liste aktualisiert Karte, Seitenkarte, Fokus und Datenbank', (
        is_array($afterListRemove)
        && ($afterListRemove['op'] ?? '') === 'add'
        && ($afterListRemove['button'] ?? '') === 'In die Vitrine'
        && ($afterListRemove['disabled'] ?? true) === false
        && ($afterListRemove['hasBadge'] ?? true) === false
        && ($afterListRemove['sideText'] ?? '') === '2 von 3 Plätzen belegt'
        && !empty($afterListRemove['alertInCard'])
        && !empty($afterListRemove['active'])
        && trophy_showcase_ids($userId) === [$trophyPickIds[0], $trophyExtraId]
    ), json_encode([$afterListRemove, trophy_showcase_ids($userId)], JSON_UNESCAPED_UNICODE));

    $cdp->navigate($baseUrl . '/profile.php', '/profile.php');
    pb_check('Profilkopf zeigt nach dem Entfernen zwei Vitrinen-Kacheln', chrome_test_wait(
        $cdp,
        'document.readyState === "complete" && document.querySelectorAll(".profile-head .profile-trophies .trophy-tile").length === 2',
        15,
        'Profilkopf mit zwei Kacheln'
    ));
    $headAfterRemove = $cdp->evaluate(
        '(function () { return Array.prototype.map.call(document.querySelectorAll(".profile-head .profile-trophies .trophy-tile .trophy-name"), function (n) { return n.textContent.trim(); }); })()'
    );
    pb_check('Profilkopf zeigt nach dem Entfernen die verbliebenen Erfolge',
        $headAfterRemove === [$trophyPickNames[0], $trophyExtraName],
        json_encode($headAfterRemove, JSON_UNESCAPED_UNICODE));

    $cdp->navigate($baseUrl . '/achievements.php?erfolg=' . $trophyPickIds[1], '/achievements.php');
    pb_check('Erfolgsseite öffnet nach dem Zurücknavigieren die Karte wieder', chrome_test_wait(
        $cdp,
        'document.readyState === "complete" && !!document.getElementById("erfolg-' . $trophyPickIds[1] . '") && !!document.querySelector("details.ach-group[open]")',
        15,
        'Erfolgsseite mit offener Zielgruppe'
    ));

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
        . ' var side = document.querySelector(".ach-side-card .card-sub");'
        . ' var fullCard = document.getElementById("erfolg-' . $trophyPickIds[2] . '");'
        . ' var fullBtn = fullCard ? fullCard.querySelector("form button") : null;'
        . ' return { op: op ? op.value : "", badge: badge ? badge.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   badgeHidden: badge ? badge.hidden : null, sideText: side ? side.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   fullDisabled: fullBtn ? fullBtn.disabled : null,'
        . '   fullTitle: fullBtn ? (fullBtn.getAttribute("title") || "") : "" };'
        . '})()'
    );
    pb_check('Aufnehmen über die Liste stellt Karte, Abzeichen, Seitenkarte und Sperre wieder her', (
        is_array($afterListAdd)
        && ($afterListAdd['op'] ?? '') === 'remove'
        && str_contains((string)($afterListAdd['badge'] ?? ''), 'Platz 3 in der Vitrine')
        && ($afterListAdd['badgeHidden'] ?? true) === false
        && ($afterListAdd['sideText'] ?? '') === '3 von 3 Plätzen belegt'
        && ($afterListAdd['fullDisabled'] ?? false) === true
        && str_contains((string)($afterListAdd['fullTitle'] ?? ''), 'Vitrine ist voll')
        && trophy_showcase_ids($userId) === $expectedTrophyOrder
    ), json_encode([$afterListAdd, trophy_showcase_ids($userId)], JSON_UNESCAPED_UNICODE));

    // 320 px: eigene Erfolgsseite ohne horizontalen Überlauf.
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    $cdp->navigate($baseUrl . '/achievements.php', '/achievements.php');
    pb_check('Erfolgsseite lädt bei 320 px', chrome_test_wait(
        $cdp,
        'document.readyState === "complete" && !!document.querySelector(".ach-filters") && !!document.getElementById("achievements")',
        15,
        'Erfolgsseite bei 320 px'
    ));
    usleep(150000);
    $mobileAch = $cdp->evaluate(
        '(function () {'
        . ' var filter = document.querySelector(".ach-filters");'
        . ' var fr = filter ? filter.getBoundingClientRect() : null;'
        . ' var search = document.querySelector(".ach-filter-search input");'
        . ' var sr = search ? search.getBoundingClientRect() : null;'
        . ' var progress = document.querySelector(".ach-progress-card");'
        . ' var pr = progress ? progress.getBoundingClientRect() : null;'
        . ' return {'
        . '   innerWidth: window.innerWidth,'
        . '   docWidth: document.documentElement.scrollWidth,'
        . '   filterFits: !!fr && fr.width > 0 && fr.left >= -1 && fr.right <= window.innerWidth + 1,'
        . '   searchFits: !!sr && sr.width > 0 && sr.left >= -1 && sr.right <= window.innerWidth + 1,'
        . '   progressFits: !!pr && pr.width > 0 && pr.left >= -1 && pr.right <= window.innerWidth + 1'
        . ' };'
        . '})()'
    );
    pb_check('Erfolgsseite bleibt bei 320 px ohne Überlauf und mit sichtbarer Suche',
        is_array($mobileAch)
        && ($mobileAch['innerWidth'] ?? 0) === 320
        && (int)($mobileAch['docWidth'] ?? 9999) <= 321
        && !empty($mobileAch['filterFits'])
        && !empty($mobileAch['searchFits'])
        && !empty($mobileAch['progressFits']),
        json_encode($mobileAch, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 440, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);

    $cdp->navigate($baseUrl . '/shop.php?tab=style', '/shop.php');
    $shop = $cdp->evaluate(
        '(function () {'
        . ' var html = document.documentElement.outerHTML;'
        . ' var probe = document.createElement("span");'
        . ' probe.className = "theme-preview theme-library";'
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
        . '   hasObservatory: html.indexOf("set-set_observatory") !== -1,'
        . '   hasGreenhouse: html.indexOf("set-set_greenhouse") !== -1,'
        . '   hasRecordshop: html.indexOf("set-set_recordshop") !== -1,'
        . '   hasDecorLabel: html.indexOf("Profil-Deko") !== -1,'
        . '   hasDecorPreview: html.indexOf("decor-preview decor-bonsai") !== -1,'
        . '   hasNewDecorPreview: html.indexOf("decor-preview decor-library") !== -1,'
        . '   hasThemePreview: html.indexOf("theme-preview theme-autumn") !== -1,'
        . '   hasNewThemePreview: html.indexOf("theme-preview theme-library") !== -1,'
        . '   previewBg: probeBg,'
        . '   previewLabelBg: probeLabelBg,'
        . '   css: Array.prototype.some.call(document.querySelectorAll("link[rel=stylesheet]"), function (l) { return (l.getAttribute("href") || "").indexOf("cosmetics.css") !== -1; }),'
        . '   overflow: document.documentElement.scrollWidth <= window.innerWidth + 1'
        . ' };'
        . '})()'
    );
    pb_check('Shop zeigt Hochlevel- und Begleit-Sets, Profil-Deko, neue Motive und Kosmetik-CSS',
        is_array($shop)
        && !empty($shop['hasDeepsea']) && !empty($shop['hasClockwork']) && !empty($shop['hasFable'])
        && !empty($shop['hasObservatory']) && !empty($shop['hasGreenhouse']) && !empty($shop['hasRecordshop'])
        && !empty($shop['hasDecorLabel']) && !empty($shop['hasDecorPreview']) && !empty($shop['hasNewDecorPreview'])
        && !empty($shop['hasThemePreview']) && !empty($shop['hasNewThemePreview']) && !empty($shop['css'])
        && !empty($shop['overflow']),
        json_encode($shop, JSON_UNESCAPED_UNICODE));
    pb_check('Theme-Vorschau im Shop zeigt das gemalte Thumbnail mit dunklem Badge',
        is_array($shop)
        && str_contains((string)($shop['previewBg'] ?? ''), 'library/thumb-320.webp')
        && str_contains((string)($shop['previewBg'] ?? ''), 'rgba(')
        && ($shop['previewLabelBg'] ?? '') !== '' && ($shop['previewLabelBg'] ?? '') !== 'rgba(0, 0, 0, 0)',
        json_encode($shop, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Neues gemaltes Theme und neue Profil-Deko im echten Profilkopf.
    dbq('INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "theme_vulcan", "cosmetic", 0, NOW())', [$userId]);
    dbq('INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "decor_vulcan", "cosmetic", 0, NOW())', [$userId]);
    store_clear_cache();
    $vulcanTheme = store_equip_cosmetic(db_row('SELECT * FROM users WHERE id = ?', [$userId]), 'theme_vulcan');
    $vulcanDecor = store_equip_cosmetic(db_row('SELECT * FROM users WHERE id = ?', [$userId]), 'decor_vulcan');
    store_clear_cache();
    pb_check('Vulkan-Theme und Vulkan-Deko lassen sich ausrüsten',
        !empty($vulcanTheme['ok']) && !empty($vulcanDecor['ok']),
        json_encode([$vulcanTheme, $vulcanDecor], JSON_UNESCAPED_UNICODE));
    $cdp->navigate($baseUrl . '/profile.php?u=' . urlencode($username), '/profile.php');
    usleep(300000);
    $vulcanState = pb_profile_state($cdp);
    pb_check('Vulkan-Theme und Vulkan-Deko werden im Profilkopf geladen',
        str_contains((string)($vulcanState['viewClass'] ?? ''), 'theme-vulcan')
        && ($vulcanState['decorClass'] ?? '') === 'profile-decor decor-vulcan'
        && str_contains((string)($vulcanState['cardBg'] ?? ''), 'vulcan/bg-1280.webp')
        && str_contains((string)($vulcanState['cardBeforeBg'] ?? ''), 'vulcan/overlay-1280.webp')
        && str_contains((string)($vulcanState['midBg'] ?? ''), 'vulcan/decor-mid-640.webp')
        && str_contains((string)($vulcanState['frontBg'] ?? ''), 'vulcan/decor-front-640.webp'),
        json_encode($vulcanState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.setEmulatedMedia', [
        'features' => [['name' => 'prefers-reduced-motion', 'value' => 'reduce']],
    ]);
    pb_check('Vulkan-Profil lädt mit prefers-reduced-motion neu', pb_reload($cdp));
    usleep(300000);
    $vulcanReduced = pb_profile_state($cdp);
    pb_check('prefers-reduced-motion stoppt auch beim neuen Vulkan-Theme Overlay und Deko',
        ($vulcanReduced['midAnim'] ?? '') === 'none'
        && ($vulcanReduced['frontAnim'] ?? '') === 'none'
        && ($vulcanReduced['cardBeforeAnim'] ?? '') === 'none',
        json_encode([
            'midAnim' => $vulcanReduced['midAnim'] ?? null,
            'frontAnim' => $vulcanReduced['frontAnim'] ?? null,
            'cardBeforeAnim' => $vulcanReduced['cardBeforeAnim'] ?? null,
        ]));
    $cdp->call('Emulation.setEmulatedMedia', ['features' => []]);

    // Editor mit nur einem gekauften Platz: frisch gekaufte Vitrine auf Level 7.
    $oneSuffix = bin2hex(random_bytes(4));
    $oneUsername = 'one_' . $oneSuffix;
    $onePassword = 'OneSlotBrowser123!';
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$oneUsername, $oneUsername . '@example.invalid', password_hash($onePassword, PASSWORD_DEFAULT)]
    );
    $oneUserId = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, ?, ?, ?)',
        [$oneUserId, 1000, xp_for_level(7), 7]);
    dbq(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "trophy_showcase", "cosmetic", 0, NOW())',
        [$oneUserId]
    );
    dbq('INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW())',
        [$oneUserId, $trophyPickIds[0]]);
    store_clear_cache();
    $cdp->navigate($baseUrl . '/logout.php', '/index.php');
    chrome_test_wait($cdp, 'document.readyState === "complete" && String(location.pathname) !== "/logout.php"', 15, 'Abmelden');
    $cdp->navigate($baseUrl . '/login.php', '/login.php');
    $oneLogin = $cdp->evaluate(
        '(function () {'
        . ' var i = document.getElementById("identity");'
        . ' var p = document.getElementById("password");'
        . ' if (!i || !p || !i.form) return "Felder fehlen";'
        . ' i.value = ' . json_encode($oneUsername) . ';'
        . ' p.value = ' . json_encode($onePassword) . ';'
        . ' i.form.submit(); return "ok";'
        . '})()'
    );
    pb_check('Konto mit einem Vitrinen-Platz kann sich anmelden', $oneLogin === 'ok' && chrome_test_wait(
        $cdp,
        '(function () { return String(location.pathname) !== "/login.php" && !!(window.Platform && Platform.user); })()',
        15,
        'Login Ein-Platz-Konto'
    ), (string)$oneLogin);
    $cdp->navigate($baseUrl . '/profile.php?edit=1&tab=vitrine', '/profile.php');
    chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && !!document.getElementById("trophy-vitrine"); })()',
        15,
        'Editor Ein-Platz-Konto'
    );
    $oneEditor = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' if (!section) return null;'
        . ' var slots = Array.prototype.slice.call(section.querySelectorAll(".pe-trophy-slot"));'
        . ' var items = slots.map(function (li) {'
        . '   var btn = li.querySelector("[data-trophy-slot-open]");'
        . '   var locked = li.querySelector(".pe-trophy-slot-locked");'
        . '   var buy = li.querySelector(".pe-trophy-slot-buy");'
        . '   var mainForm = document.getElementById("trophy-vitrine-form");'
        . '   return { slot: li.getAttribute("data-slot"), locked: li.classList.contains("is-locked"),'
        . '     hasLink: !!btn, hasNestedForm: locked ? locked.querySelectorAll("form").length : -1,'
        . '     lockedText: locked ? locked.textContent.replace(/\s+/g, " ").trim() : "",'
        . '     missing: locked ? Array.prototype.map.call(locked.querySelectorAll(".pe-trophy-slot-missing"), function (m) { return m.textContent.trim(); }) : [],'
        . '     buyText: buy ? buy.textContent.trim() : "", buyDisabled: buy ? buy.disabled : null,'
        . '     buyName: buy ? (buy.getAttribute("name") || "") : "",'
        . '     buyValue: buy ? (buy.getAttribute("value") || "") : "",'
        . '     buyInMainForm: !!buy && !!mainForm && buy.form === mainForm };'
        . ' });'
        . ' var picker = section.querySelector("[data-trophy-picker]");'
        . ' var count = document.getElementById("trophy-vitrine-count");'
        . ' var cards = section.querySelectorAll("[data-trophy-card]");'
        . ' return { maxSlots: section.getAttribute("data-trophy-max-slots"), active: section.getAttribute("data-trophy-active-slot"),'
        . '   items: items, pickerHidden: picker ? picker.hidden : null, cardCount: cards.length,'
        . '   formCount: section.querySelectorAll("form").length,'
        . '   countText: count ? count.textContent.replace(/\s+/g, " ").trim() : "" };'
        . '})()'
    );
    $oneSlot2 = (array)($oneEditor['items'][1] ?? []);
    $oneSlot3 = (array)($oneEditor['items'][2] ?? []);
    pb_check('Editor mit einem Platz zeigt Kachel 1 und gesperrte Kacheln 2 und 3 mit Fehlbetrag und Kaufknopf',
        is_array($oneEditor)
        && ($oneEditor['maxSlots'] ?? '') === '1'
        && ($oneEditor['active'] ?? '') === '0'
        && ($oneEditor['cardCount'] ?? 0) === 1
        && count($oneEditor['items'] ?? []) === 3
        && ($oneEditor['items'][0]['locked'] ?? true) === false
        && ($oneEditor['items'][0]['hasLink'] ?? false) === true
        && ($oneSlot2['locked'] ?? false) === true
        && ($oneSlot2['hasLink'] ?? true) === false
        && ($oneSlot2['hasNestedForm'] ?? -1) === 0
        && str_contains((string)($oneSlot2['lockedText'] ?? ''), 'Platz 2')
        && str_contains((string)($oneSlot2['lockedText'] ?? ''), 'ab Level 12')
        && str_contains((string)($oneSlot2['lockedText'] ?? ''), '600 P.')
        && ($oneSlot2['missing'] ?? []) === ['Noch 5 Level']
        && ($oneSlot2['buyText'] ?? '') === 'Gesperrt'
        && ($oneSlot2['buyDisabled'] ?? false) === true
        && ($oneSlot2['buyName'] ?? '') === 'trophy_buy_slot'
        && ($oneSlot2['buyValue'] ?? '') === '2'
        && ($oneSlot2['buyInMainForm'] ?? false) === true
        && ($oneSlot3['locked'] ?? false) === true
        && ($oneSlot3['hasLink'] ?? true) === false
        && ($oneSlot3['hasNestedForm'] ?? -1) === 0
        && str_contains((string)($oneSlot3['lockedText'] ?? ''), 'Platz 3')
        && str_contains((string)($oneSlot3['lockedText'] ?? ''), 'ab Level 20')
        && str_contains((string)($oneSlot3['lockedText'] ?? ''), '1.100 P.')
        && ($oneSlot3['missing'] ?? []) === ['Braucht zuerst: Vitrine: Platz 2', 'Noch 13 Level · noch 100 Punkte']
        && ($oneSlot3['buyText'] ?? '') === 'Gesperrt'
        && ($oneSlot3['buyDisabled'] ?? false) === true
        && ($oneSlot3['buyName'] ?? '') === 'trophy_buy_slot'
        && ($oneSlot3['buyValue'] ?? '') === '3'
        && ($oneSlot3['buyInMainForm'] ?? false) === true
        && ($oneEditor['formCount'] ?? 0) === 1
        && !str_contains((string)($oneSlot2['lockedText'] ?? '') . (string)($oneSlot3['lockedText'] ?? ''), 'Im Shop')
        && ($oneEditor['pickerHidden'] ?? false) === true
        && ($oneEditor['countText'] ?? '') === '0 von 1 Plätzen belegt',
        json_encode($oneEditor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Gesperrte Kacheln passen bei 320 px einspaltig ohne Überlauf in die Breite.
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 720, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    $cdp->navigate($baseUrl . '/profile.php?edit=1&tab=vitrine', '/profile.php');
    chrome_test_wait($cdp, '(function () { return document.readyState === "complete" && !!document.getElementById("trophy-vitrine"); })()', 15, 'Editor Ein-Platz-Konto 320 px');
    usleep(300000);
    $lockedNarrow = $cdp->evaluate(
        '(function () {'
        . ' var vw = window.innerWidth;'
        . ' var tiles = Array.prototype.slice.call(document.querySelectorAll("#trophy-vitrine .pe-trophy-slot.is-locked"));'
        . ' var inBounds = tiles.length === 2 && tiles.every(function (li) {'
        . '   var r = li.getBoundingClientRect();'
        . '   var locked = li.querySelector(".pe-trophy-slot-locked");'
        . '   var btn = li.querySelector(".pe-trophy-slot-buy");'
        . '   var br = btn ? btn.getBoundingClientRect() : null;'
        . '   return r.width > 0 && r.left >= -1 && r.right <= vw + 1 && !!locked && locked.scrollWidth <= locked.clientWidth + 1'
        . '     && !!br && br.width > 0 && br.left >= r.left - 1 && br.right <= r.right + 1;'
        . ' });'
        . ' var stacked = tiles.length === 2 && Math.abs(tiles[0].getBoundingClientRect().left - tiles[1].getBoundingClientRect().left) < 2;'
        . ' return { vw: vw, count: tiles.length, inBounds: inBounds, stacked: stacked, docWidth: document.documentElement.scrollWidth };'
        . '})()'
    );
    pb_check('Gesperrte Platz-Kacheln stapeln sich bei 320 px ohne Überlauf',
        is_array($lockedNarrow)
        && ($lockedNarrow['count'] ?? 0) === 2
        && !empty($lockedNarrow['inBounds'])
        && !empty($lockedNarrow['stacked'])
        && ($lockedNarrow['docWidth'] ?? 9999) <= 321,
        json_encode($lockedNarrow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 1100, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    $cdp->navigate($baseUrl . '/profile.php?edit=1&tab=vitrine', '/profile.php');
    chrome_test_wait($cdp, '(function () { return document.readyState === "complete" && !!document.getElementById("trophy-vitrine"); })()', 15, 'Editor Ein-Platz-Konto');

    $oneOpen = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var links = section ? section.querySelectorAll("[data-trophy-slot-open]") : [];'
        . ' if (links.length !== 1) return null;'
        . ' links[0].click();'
        . ' var picker = section.querySelector("[data-trophy-picker]");'
        . ' var title = document.getElementById("trophy-picker-title");'
        . ' var cards = section.querySelectorAll("[data-trophy-card]");'
        . ' var card = cards.length === 1 ? cards[0] : null;'
        . ' var btn = card ? card.querySelector("[data-trophy-card-action]") : null;'
        . ' var text = btn ? btn.querySelector("[data-trophy-card-action-text]") : null;'
        . ' return { pickerHidden: picker ? picker.hidden : null, title: title ? title.textContent.trim() : "",'
        . '   value: btn ? (btn.value || "") : "", text: text ? text.textContent.trim() : "",'
        . '   disabled: btn ? btn.disabled : null, hiddenBtn: btn ? btn.hidden : null };'
        . '})()'
    );
    pb_check('Ein-Platz-Editor öffnet die Liste für Platz 1 mit wählbarem Erfolg',
        is_array($oneOpen)
        && ($oneOpen['pickerHidden'] ?? true) === false
        && ($oneOpen['title'] ?? '') === 'Erfolg für Platz 1 wählen'
        && ($oneOpen['value'] ?? '') === 'pick:1:' . $trophyPickIds[0]
        && ($oneOpen['text'] ?? '') === 'In Platz 1 legen'
        && ($oneOpen['disabled'] ?? true) === false
        && ($oneOpen['hiddenBtn'] ?? true) === false,
        json_encode($oneOpen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $onePick = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var cards = section ? section.querySelectorAll("[data-trophy-card]") : [];'
        . ' var btn = cards.length === 1 ? cards[0].querySelector("[data-trophy-card-action]") : null;'
        . ' if (!btn || btn.disabled || btn.hidden || btn.value !== "pick:1:' . $trophyPickIds[0] . '") return null;'
        . ' btn.click();'
        . ' var picker = section.querySelector("[data-trophy-picker]");'
        . ' var hidden = Array.prototype.map.call(section.querySelectorAll("[data-trophy-hidden]"), function (i) { return i.value; });'
        . ' var tileLi = Array.prototype.filter.call(section.querySelectorAll(".pe-trophy-slot"), function (li) { return li.getAttribute("data-slot") === "1"; })[0];'
        . ' var tile = tileLi ? tileLi.querySelector("[data-trophy-slot-open]") : null;'
        . ' var name = tile ? tile.querySelector(".trophy-name") : null;'
        . ' var emblem = tile ? tile.querySelector(".trophy-emblem") : null;'
        . ' var status = document.getElementById("trophy-vitrine-status");'
        . ' var count = document.getElementById("trophy-vitrine-count");'
        . ' return { hidden: hidden, pickerHidden: picker ? picker.hidden : null,'
        . '   name: name ? name.textContent.trim() : "", icon: (function () { var s = emblem ? emblem.querySelector("svg.ach-symbol") : null; return s ? (s.getAttribute("data-ach-icon") || "") : ""; })(),'
        . '   filled: tile ? tile.classList.contains("is-filled") : null,'
        . '   focusTile1: !!tile && document.activeElement === tile,'
        . '   status: status ? status.textContent.trim() : "",'
        . '   countText: count ? count.textContent.replace(/\s+/g, " ").trim() : "" };'
        . '})()'
    );
    pb_check('Erfolg auf Platz 1 legen füllt die Kachel, schließt die Liste und zählt 1 von 1',
        is_array($onePick)
        && ($onePick['hidden'] ?? []) === [(string)$trophyPickIds[0], '0', '0']
        && ($onePick['pickerHidden'] ?? false) === true
        && ($onePick['name'] ?? '') === $trophyPickNames[0]
        && ($onePick['icon'] ?? '') === $trophyPickIcons[0]
        && ($onePick['filled'] ?? false) === true
        && !empty($onePick['focusTile1'])
        && ($onePick['status'] ?? '') === 'In die Vitrine aufgenommen (Platz 1).'
        && ($onePick['countText'] ?? '') === '1 von 1 Plätzen belegt',
        json_encode($onePick, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $oneRemove = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var links = section ? section.querySelectorAll("[data-trophy-slot-open]") : [];'
        . ' if (links.length !== 1) return null;'
        . ' links[0].click();'
        . ' var cards = section.querySelectorAll("[data-trophy-card]");'
        . ' var btn = cards.length === 1 ? cards[0].querySelector("[data-trophy-card-action]") : null;'
        . ' var text = btn ? btn.querySelector("[data-trophy-card-action-text]") : null;'
        . ' var before = { value: btn ? (btn.value || "") : "", text: text ? text.textContent.trim() : "" };'
        . ' if (!btn || btn.disabled || btn.value !== "remove:1") return { before: before };'
        . ' btn.click();'
        . ' var picker = section.querySelector("[data-trophy-picker]");'
        . ' var hidden = Array.prototype.map.call(section.querySelectorAll("[data-trophy-hidden]"), function (i) { return i.value; });'
        . ' var tileLi = Array.prototype.filter.call(section.querySelectorAll(".pe-trophy-slot"), function (li) { return li.getAttribute("data-slot") === "1"; })[0];'
        . ' var tile = tileLi ? tileLi.querySelector("[data-trophy-slot-open]") : null;'
        . ' var empty = tile ? tile.querySelector(".pe-trophy-slot-empty") : null;'
        . ' var status = document.getElementById("trophy-vitrine-status");'
        . ' return { before: before, hidden: hidden, pickerHidden: picker ? picker.hidden : null,'
        . '   empty: empty ? empty.textContent.replace(/\s+/g, " ").trim() : "",'
        . '   status: status ? status.textContent.trim() : "" };'
        . '})()'
    );
    pb_check('Ein-Platz-Editor entfernt den Erfolg wieder und lässt die Liste offen',
        is_array($oneRemove)
        && ($oneRemove['before']['value'] ?? '') === 'remove:1'
        && ($oneRemove['before']['text'] ?? '') === 'Entfernen'
        && ($oneRemove['hidden'] ?? []) === ['0', '0', '0']
        && ($oneRemove['pickerHidden'] ?? true) === false
        && str_contains((string)($oneRemove['empty'] ?? ''), 'Erfolg wählen')
        && ($oneRemove['status'] ?? '') === 'Aus der Vitrine entfernt.',
        json_encode($oneRemove, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Direktkauf im Browser: Erfolg ungespeichert auf Platz 1 legen, dann Platz 2
    // kaufen. Der Kauf speichert die Auswahl mit, die Meldung steht im Abschnitt
    // und der Fokus liegt danach im Dialog.
    dbq('UPDATE user_stats SET total_points = 5000, points_spent = 0, total_xp = ?, level = 12 WHERE user_id = ?', [xp_for_level(12), $oneUserId]);
    dbq(
        'INSERT IGNORE INTO user_achievements (user_id, achievement_id, unlocked_at)
         SELECT ?, id, NOW() FROM achievements WHERE ach_key IN ("points_1000", "level_10")',
        [$oneUserId]
    );
    $firstTrophyPoints = (int)db_val('SELECT points_reward FROM achievements WHERE ach_key = "showcase_first"');
    store_clear_cache();
    $cdp->navigate($baseUrl . '/profile.php?edit=1&tab=vitrine', '/profile.php');
    chrome_test_wait($cdp, '(function () { return document.readyState === "complete" && !!document.querySelector("#trophy-vitrine [data-trophy-slot-open]"); })()', 15, 'Editor Ein-Platz-Konto zum Kauf');
    usleep(300000);
    $preBuy = $cdp->evaluate(
        '(function () {'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' var link = section.querySelector("[data-trophy-slot-open=\\"1\\"]"); if (link) link.click();'
        . ' var cards = Array.prototype.slice.call(section.querySelectorAll("[data-trophy-card]"));'
        . ' var btn = null;'
        . ' cards.forEach(function (c) { var b = c.querySelector("[data-trophy-card-action]"); if (b && b.value === "pick:1:' . $trophyPickIds[0] . '") btn = b; });'
        . ' if (!btn || btn.disabled) return null;'
        . ' btn.click();'
        . ' var hidden = Array.prototype.map.call(section.querySelectorAll("[data-trophy-hidden]"), function (i) { return i.value; });'
        . ' var buy = section.querySelector(".pe-trophy-slot-buy[name=\\"trophy_buy_slot\\"][value=\\"2\\"]");'
        . ' if (!buy || buy.disabled) return { hidden: hidden, ready: false, text: buy ? buy.textContent.trim() : "" };'
        . ' buy.click();'
        . ' return { hidden: hidden, ready: true, text: buy.textContent.trim() };'
        . '})()'
    );
    pb_check('Kaufknopf für Platz 2 ist nach ungespeicherter Auswahl im Browser klickbar',
        is_array($preBuy)
        && !empty($preBuy['ready'])
        && ($preBuy['text'] ?? '') === 'Kaufen'
        && ($preBuy['hidden'] ?? []) === [(string)$trophyPickIds[0], '0', '0'],
        json_encode($preBuy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $boughtReady = chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' if (!overlay || !overlay.classList.contains("open") || !section) return false;'
        . ' var alert = section.querySelector(".alert-success");'
        . ' var active = document.activeElement;'
        . ' return !!alert && location.hash === "#trophy-vitrine" && !!active && active !== document.body && overlay.contains(active);'
        . '})()',
        15,
        'Kauf von Platz 2 im Browser'
    );
    usleep(200000);
    $bought = $cdp->evaluate(
        '(function () {'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' var section = document.getElementById("trophy-vitrine");'
        . ' if (!overlay || !section) return null;'
        . ' var alert = section.querySelector(".alert-success");'
        . ' var box = overlay.querySelector(".profile-edit-box");'
        . ' var hidden = Array.prototype.map.call(section.querySelectorAll("[data-trophy-hidden]"), function (i) { return i.value; });'
        . ' var active = document.activeElement;'
        . ' var ar = alert ? alert.getBoundingClientRect() : null;'
        . ' var br = box ? box.getBoundingClientRect() : null;'
        . ' var slot2 = section.querySelector(".pe-trophy-slot[data-slot=\\"2\\"]");'
        . ' return { alertText: alert ? alert.textContent.replace(/\s+/g, " ").trim() : "",'
        . '   hidden: hidden, openSlots: section.querySelectorAll("[data-trophy-slot-open]").length,'
        . '   maxSlots: section.getAttribute("data-trophy-max-slots"),'
        . '   slot2Locked: !!(slot2 && slot2.classList.contains("is-locked")),'
        . '   slot2Open: !!(slot2 && slot2.querySelector("[data-trophy-slot-open]")),'
        . '   lockedCount: section.querySelectorAll(".pe-trophy-slot.is-locked").length,'
        . '   buyButtons: section.querySelectorAll(".pe-trophy-slot-buy").length,'
        . '   focusInDialog: !!overlay && !!active && active !== document.body && overlay.contains(active),'
        . '   alertVisible: !!(ar && br) && ar.top >= br.top - 1 && ar.bottom <= br.bottom + 1 };'
        . '})()'
    );
    pb_check('Direktkauf im Browser speichert Auswahl, zeigt Meldung im Abschnitt und setzt den Fokus in den Dialog',
        $boughtReady
        && is_array($bought)
        && str_contains((string)($bought['alertText'] ?? ''), 'Vitrine: Platz 2 freigeschaltet.')
        && str_contains((string)($bought['alertText'] ?? ''), 'Neuer Erfolg: Erste Trophäe.')
        && ($bought['hidden'] ?? []) === [(string)$trophyPickIds[0], '0', '0']
        && !empty($bought['focusInDialog'])
        && !empty($bought['alertVisible'])
        && ($bought['maxSlots'] ?? '') === '2'
        && ($bought['slot2Locked'] ?? true) === false
        && ($bought['slot2Open'] ?? false) === true
        && ($bought['openSlots'] ?? 0) === 2
        && ($bought['lockedCount'] ?? 9) === 1
        && ($bought['buyButtons'] ?? 9) === 1,
        json_encode([$boughtReady, $bought], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    pb_check('Nach dem Browser-Kauf sind Platz 2 frei, 600 Punkte abgebucht, „Erste Trophäe“ gutgeschrieben und die Auswahl gespeichert',
        user_owns($oneUserId, 'trophy_slot_2')
        && !user_owns($oneUserId, 'trophy_slot_3')
        && $firstTrophyPoints > 0
        && user_points_balance($oneUserId) === 4400 + $firstTrophyPoints
        && trophy_showcase_slots($oneUserId) === [1 => (int)$trophyPickIds[0], 2 => 0, 3 => 0]);

    // ------------------------------------------------------------ Profil-Banner
    echo "\nProfil-Banner\n";
    $bannerSuffix = bin2hex(random_bytes(4));
    $bannerUsername = 'bnr_' . $bannerSuffix;
    $bannerPassword = 'BannerBrowser123!';
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$bannerUsername, $bannerUsername . '@example.invalid', password_hash($bannerPassword, PASSWORD_DEFAULT)]
    );
    $bannerUserId = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, ?, ?, ?)',
        [$bannerUserId, 2000, xp_for_level(20), 20]);
    foreach (['banner_snake_boss', 'banner_pong_boss'] as $bannerGrantKey) {
        dbq(
            'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "cosmetic", 0, NOW())',
            [$bannerUserId, $bannerGrantKey]
        );
    }
    store_clear_cache();
    $bannerEquip = store_equip_cosmetic(db_row('SELECT * FROM users WHERE id = ?', [$bannerUserId]), 'banner_snake_boss');
    pb_check('Boss-Banner lässt sich ausrüsten', !empty($bannerEquip['ok']), (string)($bannerEquip['error'] ?? ''));

    $cdp->call('Emulation.setEmulatedMedia', ['features' => []]);
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 1100, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    $cdp->navigate($baseUrl . '/logout.php', '/index.php');
    chrome_test_wait($cdp, 'document.readyState === "complete" && String(location.pathname) !== "/logout.php"', 15, 'Abmelden');
    $cdp->navigate($baseUrl . '/login.php', '/login.php');
    $bannerLogin = $cdp->evaluate(
        '(function () {'
        . ' var i = document.getElementById("identity");'
        . ' var p = document.getElementById("password");'
        . ' if (!i || !p || !i.form) return "Felder fehlen";'
        . ' i.value = ' . json_encode($bannerUsername) . ';'
        . ' p.value = ' . json_encode($bannerPassword) . ';'
        . ' i.form.submit(); return "ok";'
        . '})()'
    );
    pb_check('Banner-Testkonto kann sich anmelden', $bannerLogin === 'ok' && chrome_test_wait(
        $cdp,
        '(function () { return String(location.pathname) !== "/login.php" && !!(window.Platform && Platform.user); })()',
        15,
        'Login Banner-Konto'
    ), (string)$bannerLogin);
    $cdp->navigate($baseUrl . '/profile.php', '/profile.php');
    chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && !!document.querySelector(".profile-banner .pb-art"); })()',
        15,
        'Banner-Profil geladen'
    );
    usleep(400000);
    $bannerState = pb_profile_state($cdp);
    $bannerStateDetail = json_encode($bannerState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    pb_check('Profil zeigt das Boss-Banner direkt über der Karte, getrennt vom Theme',
        ($bannerState['viewClass'] ?? '') === 'profile-view has-banner'
        && ($bannerState['bannerClass'] ?? '') === 'profile-banner banner-snake-boss'
        && ($bannerState['bannerRole'] ?? '') === 'img'
        && ($bannerState['bannerAria'] ?? '') === 'Profil-Banner: Schlangenthron'
        && ($bannerState['bannerPos'] ?? '') === 'relative'
        && !empty($bannerState['bannerBeforeCard'])
        && str_contains((string)($bannerState['bannerArtBg'] ?? ''), 'banner-snake-boss/banner-1280.webp')
        && str_contains((string)($bannerState['bannerScrimBg'] ?? ''), 'linear-gradient')
        && (float)($bannerState['bannerRect']['height'] ?? 0) >= 100
        && (float)($bannerState['bannerRect']['height'] ?? 0) <= 180,
        $bannerStateDetail);
    pb_check('Banner-Bild wird geladen, Profil bleibt ohne Theme und ohne Überlauf',
        !str_contains((string)($bannerState['viewClass'] ?? ''), 'has-theme')
        && count(array_filter((array)($bannerState['resources'] ?? []), static fn($u) => str_contains((string)$u, 'banner-snake-boss/banner-1280.webp'))) === 1
        && (int)($bannerState['scrollWidth'] ?? 9999) <= (int)($bannerState['innerWidth'] ?? 0) + 1
        && ($bannerState['bannerArtAnim'] ?? '') !== '' && ($bannerState['bannerArtAnim'] ?? '') !== 'none',
        $bannerStateDetail);
    $bannerCalmDisplay = $cdp->evaluate(
        '(function () { document.documentElement.classList.add("calm-mode"); var b = document.querySelector(".profile-banner"); var d = b ? getComputedStyle(b).display : ""; document.documentElement.classList.remove("calm-mode"); return d; })()'
    );
    pb_check('Ruhiger Modus blendet den Profil-Banner aus', $bannerCalmDisplay === 'none', (string)$bannerCalmDisplay);

    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    pb_check('Banner-Profil lädt bei 320 px neu', pb_reload($cdp));
    usleep(300000);
    $bannerMobile = pb_profile_state($cdp);
    pb_check('Banner bleibt bei 320 px im Rahmen und über der Karte',
        (int)($bannerMobile['innerWidth'] ?? 0) === 320
        && (int)($bannerMobile['scrollWidth'] ?? 9999) <= 321
        && !empty($bannerMobile['bannerBeforeCard'])
        && (float)($bannerMobile['bannerRect']['left'] ?? -1) >= -1
        && (float)($bannerMobile['bannerRect']['right'] ?? 9999) <= 321
        && (float)($bannerMobile['bannerRect']['height'] ?? 0) >= 80
        && (float)($bannerMobile['bannerRect']['height'] ?? 0) <= 130,
        json_encode($bannerMobile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 1100, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    $cdp->call('Emulation.setEmulatedMedia', [
        'features' => [['name' => 'prefers-reduced-motion', 'value' => 'reduce']],
    ]);
    pb_check('Banner-Profil lädt mit prefers-reduced-motion neu', pb_reload($cdp));
    usleep(300000);
    $bannerReduced = pb_profile_state($cdp);
    pb_check('prefers-reduced-motion stoppt die Banner-Bewegung',
        ($bannerReduced['bannerArtAnim'] ?? '') === 'none',
        (string)($bannerReduced['bannerArtAnim'] ?? ''));
    $bannerReduceClass = $cdp->evaluate(
        '(function () { document.documentElement.classList.add("reduce-motion"); var a = document.querySelector(".profile-banner .pb-art"); var r = a ? getComputedStyle(a).animationName : ""; document.documentElement.classList.remove("reduce-motion"); return r; })()'
    );
    pb_check('.reduce-motion stoppt die Banner-Bewegung', $bannerReduceClass === 'none', (string)$bannerReduceClass);
    $cdp->call('Emulation.setEmulatedMedia', ['features' => []]);

    // Editor-Vorschau: Bannerstreifen wechseln und leeren, ohne die Seite zu verlassen.
    $cdp->navigate($baseUrl . '/profile.php?edit=1', '/profile.php');
    chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && !!document.getElementById("profile-preview") && window.NexusProfileTabs && window.NexusProfileTabs.active() === "look"; })()',
        15,
        'Banner-Editor geladen'
    );
    usleep(300000);
    $bannerPreview = $cdp->evaluate(
        '(function () {'
        . ' var root = document.getElementById("profile-preview");'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' if (!root || !overlay) return null;'
        . ' var view = root.querySelector("[data-preview-view]");'
        . ' var banner = root.querySelector("[data-preview-banner]");'
        . ' var card = root.querySelector(".pe-preview-card");'
        . ' var art = banner ? banner.querySelector(".pb-art") : null;'
        . ' var cs = function (el, pseudo) { return el ? getComputedStyle(el, pseudo || null) : null; };'
        . ' var b = banner ? banner.getBoundingClientRect() : null;'
        . ' var c = card ? card.getBoundingClientRect() : null;'
        . ' var snap = function () {'
        . '   return { viewClass: view ? view.className : "", bannerClass: banner ? banner.className : "", hidden: banner ? banner.hidden : null, artBg: art ? cs(art).backgroundImage : "" };'
        . ' };'
        . ' window.__pvBlock = function (e) { e.preventDefault(); };'
        . ' document.addEventListener("submit", window.__pvBlock, true);'
        . ' var tiles = overlay.querySelectorAll("[data-preview-equip=\\"profile_banner\\"]");'
        . ' var out = { start: snap(), tileCount: tiles.length, clear: !!overlay.querySelector("[data-preview-clear=\\"profile_banner\\"]"),'
        . '   beforeCard: !!(b && c && b.bottom <= c.top + 1), height: b ? Math.round(b.height) : 0, overlayOpen: overlay.classList.contains("open") };'
        . ' var pong = overlay.querySelector("[data-preview-equip=\\"profile_banner\\"][data-preview-class=\\"banner-pong-boss\\"]");'
        . ' if (pong) pong.click();'
        . ' out.pong = snap();'
        . ' var clearBtn = overlay.querySelector("[data-preview-clear=\\"profile_banner\\"]");'
        . ' if (clearBtn) clearBtn.click();'
        . ' out.cleared = snap();'
        . ' document.removeEventListener("submit", window.__pvBlock, true); delete window.__pvBlock;'
        . ' return out;'
        . '})()'
    );
    pb_check('Editor-Vorschau zeigt den Bannerstreifen über dem Vorschaukopf und bietet Banner-Kacheln',
        is_array($bannerPreview)
        && !empty($bannerPreview['overlayOpen'])
        && ($bannerPreview['start']['viewClass'] ?? '') === 'profile-view pe-preview-view has-banner'
        && ($bannerPreview['start']['bannerClass'] ?? '') === 'profile-banner pe-pv-banner banner-snake-boss'
        && ($bannerPreview['start']['hidden'] ?? true) === false
        && str_contains((string)($bannerPreview['start']['artBg'] ?? ''), 'banner-snake-boss/banner-1280.webp')
        && !empty($bannerPreview['beforeCard'])
        && (int)($bannerPreview['height'] ?? 0) >= 36 && (int)($bannerPreview['height'] ?? 999) <= 56
        && (int)($bannerPreview['tileCount'] ?? 0) === 1
        && !empty($bannerPreview['clear']),
        json_encode($bannerPreview, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    pb_check('Banner-Kachel wechselt das Motiv sofort in der Vorschau',
        is_array($bannerPreview)
        && ($bannerPreview['pong']['viewClass'] ?? '') === 'profile-view pe-preview-view has-banner'
        && ($bannerPreview['pong']['bannerClass'] ?? '') === 'profile-banner pe-pv-banner banner-pong-boss'
        && ($bannerPreview['pong']['hidden'] ?? true) === false
        && str_contains((string)($bannerPreview['pong']['artBg'] ?? ''), 'banner-pong-boss/banner-1280.webp'),
        json_encode($bannerPreview, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    pb_check('Banner leeren blendet den Streifen in der Vorschau aus',
        is_array($bannerPreview)
        && ($bannerPreview['cleared']['viewClass'] ?? '') === 'profile-view pe-preview-view'
        && ($bannerPreview['cleared']['bannerClass'] ?? '') === 'profile-banner pe-pv-banner pe-pv-banner-empty'
        && ($bannerPreview['cleared']['hidden'] ?? false) === true,
        json_encode($bannerPreview, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Shop: Banner stehen als eigene Belohnungsart mit Vorschaukarte.
    $cdp->navigate($baseUrl . '/shop.php?tab=style&reward_type=banner', '/shop.php');
    usleep(300000);
    $bannerShop = $cdp->evaluate(
        '(function () {'
        . ' var card = document.getElementById("item-banner_boss");'
        . ' var prev = card ? card.querySelector(".banner-preview") : null;'
        . ' var art = prev ? prev.querySelector(".banner-preview-art") : null;'
        . ' return { cards: document.querySelectorAll(".shop-reward-card").length,'
        . '   prevClass: prev ? prev.className : "", bg: art ? getComputedStyle(art).backgroundImage : "",'
        . '   text: card ? card.textContent.replace(/\\s+/g, " ").trim() : "" };'
        . '})()'
    );
    pb_check('Shop zeigt die sieben Banner als eigene Belohnungsart mit Motivvorschau',
        is_array($bannerShop)
        && (int)($bannerShop['cards'] ?? 0) === 7
        && ($bannerShop['prevClass'] ?? '') === 'banner-preview banner-boss'
        && str_contains((string)($bannerShop['bg'] ?? ''), 'banner-boss/banner-preview-320.webp')
        && str_contains((string)($bannerShop['text'] ?? ''), 'Thron des Bezwingers')
        && str_contains((string)($bannerShop['text'] ?? ''), 'Gesperrt'),
        json_encode($bannerShop, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
} catch (Throwable $e) {
    pb_check('Profil-Kosmetik-Browser-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    if ($cdp instanceof ChromeCdp) $cdp->close();
    if ($profile !== '') chrome_test_stop($proc, $profile, $log);

    foreach (array_filter([$userId, $oneUserId, $bannerUserId]) as $cleanupUserId) {
        try {
            dbq('DELETE FROM user_trophy_showcase WHERE user_id = ?', [$cleanupUserId]);
            dbq('DELETE FROM user_achievements WHERE user_id = ?', [$cleanupUserId]);
            dbq('DELETE FROM user_cosmetic_equipment WHERE user_id = ?', [$cleanupUserId]);
            dbq('DELETE FROM user_entitlements WHERE user_id = ?', [$cleanupUserId]);
            dbq('DELETE FROM user_stats WHERE user_id = ?', [$cleanupUserId]);
            dbq('DELETE FROM users WHERE id = ?', [$cleanupUserId]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Profil-Kosmetik-Browser-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Profil-Kosmetik-Browser-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
