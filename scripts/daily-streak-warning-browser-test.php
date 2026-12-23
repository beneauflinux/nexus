<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Serien-Hinweis im Browser
 * ============================================================================
 * Prüft mit echtem Chrome (headless, CDP):
 *   - der Hinweis erscheint angemeldet unter der Navigation, sobald eine
 *     Serie von gestern heute noch nicht gesichert ist,
 *   - Text, Restzeit, Countdown (daily.js zählt herunter) und „Serie retten“
 *     führen zur Tages-Challenge,
 *   - ein laufender Versuch wird als „Versuch fortsetzen“ mit ?daily=1
 *     verlinkt und führt zur Spielseite,
 *   - kein Hinweis auf der Daily-Seite, auf der Spielseite und nach dem
 *     heutigen Abschluss,
 *   - bei 320 px kein Überlauf, Hinweis unter der Navigation und ein
 *     bedienbarer Knopf mit mindestens 44 px Höhe.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/daily-streak-warning-browser-test.php [URL]
 *
 * Ohne Chrome wird der Test übersprungen (Exit 0). In der CI verlangt
 * SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/daily-streak-warning-browser-test.php');

const DSWB_PASSWORD = 'DailyStreakBrowser123!';

$checks = 0;
$failures = 0;

function dswb_check(string $label, bool $ok, string $detail = ''): void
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

function dswb_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

/** Messwerte des Serien-Hinweises für die Browserprüfung. */
function dswb_banner_state(ChromeCdp $cdp): array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var el = document.getElementById("streak-warning");'
        . ' if (!el) return null;'
        . ' var inner = el.querySelector(".streak-warning-inner");'
        . ' var textBox = el.querySelector(".streak-warning-text");'
        . ' var cta = el.querySelector(".streak-warning-cta");'
        . ' var nav = document.querySelector(".navbar");'
        . ' var cd = el.querySelector("[data-countdown]");'
        . ' var rect = function (n) { if (!n) return null; var r = n.getBoundingClientRect(); return { left: Math.round(r.left), right: Math.round(r.right), top: Math.round(r.top), bottom: Math.round(r.bottom), width: Math.round(r.width), height: Math.round(r.height) }; };'
        . ' var hit = function (n) { if (!n) return false; var r = n.getBoundingClientRect(); if (r.width <= 0 || r.height <= 0) return false; var t = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); return !!(t && (t === n || n.contains(t))); };'
        . ' return {'
        . '   heading: (function () { var h = el.querySelector(".streak-warning-text > strong"); return h ? h.textContent.replace(/\\s+/g, " ").trim() : ""; })(),'
        . '   sub: (function () { var s = el.querySelector(".streak-warning-text > span"); return s ? s.textContent.replace(/\\s+/g, " ").trim() : ""; })(),'
        . '   ctaText: cta ? cta.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   ctaHref: cta ? cta.getAttribute("href") || "" : "",'
        . '   ctaHit: hit(cta),'
        . '   ctaRect: rect(cta),'
        . '   innerRect: rect(inner),'
        . '   navRect: rect(nav),'
        . '   countdown: cd ? parseInt(cd.getAttribute("data-ends-in"), 10) : -1,'
        . '   countdownText: cd ? cd.textContent.trim() : "",'
        . '   ariaLabel: el.getAttribute("aria-label") || "",'
        . '   visible: !!(el && el.getBoundingClientRect().height > 0),'
        . '   belowNav: !!(nav && el.getBoundingClientRect().top >= nav.getBoundingClientRect().bottom - 1),'
        . '   innerFits: !!(inner && inner.scrollWidth <= inner.clientWidth + 1 && inner.getBoundingClientRect().left >= -1 && inner.getBoundingClientRect().right <= window.innerWidth + 1),'
        . '   textFits: !!(textBox && textBox.scrollWidth <= textBox.clientWidth + 1),'
        . '   ctaFits: !!(cta && cta.getBoundingClientRect().left >= -1 && cta.getBoundingClientRect().right <= window.innerWidth + 1),'
        . '   scrollWidth: document.documentElement.scrollWidth,'
        . '   innerWidth: window.innerWidth,'
        . '   path: location.pathname,'
        . '   search: location.search'
        . ' };'
        . '})()'
    );
    return is_array($state) ? $state : [];
}

/** Hinweis auf einer Seite vorhanden? */
function dswb_has_banner(ChromeCdp $cdp): bool
{
    return $cdp->evaluate('!!document.getElementById("streak-warning")') === true;
}

/** Messwerte des kompakten Serien-Pills in der Navigation. */
function dswb_nav_state(ChromeCdp $cdp): array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var a = document.getElementById("nav-streak");'
        . ' if (!a) return null;'
        . ' var nav = document.querySelector(".navbar");'
        . ' var label = a.querySelector(".nav-streak-label");'
        . ' var r = a.getBoundingClientRect();'
        . ' var nr = nav ? nav.getBoundingClientRect() : null;'
        . ' var t = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);'
        . ' return {'
        . '   text: a.textContent.replace(/\\s+/g, " ").trim(),'
        . '   href: a.getAttribute("href") || "",'
        . '   aria: a.getAttribute("aria-label") || "",'
        . '   visible: r.width > 0 && r.height > 0,'
        . '   inViewport: r.top >= 0 && r.bottom <= window.innerHeight,'
        . '   inNavbar: !!(nr && r.top >= nr.top - 1 && r.bottom <= nr.bottom + 1 && r.right <= nr.right + 1),'
        . '   hit: !!(t && (t === a || a.contains(t))),'
        . '   height: Math.round(r.height),'
        . '   left: Math.round(r.left),'
        . '   right: Math.round(r.right),'
        . '   labelVisible: !!(label && label.getBoundingClientRect().width > 0),'
        . '   navTop: nr ? Math.round(nr.top) : -999,'
        . '   scrollWidth: document.documentElement.scrollWidth,'
        . '   innerWidth: window.innerWidth'
        . ' };'
        . '})()'
    );
    return is_array($state) ? $state : [];
}

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');

$chrome = chrome_test_find();
if ($chrome === null) {
    if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
        dswb_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
    } else {
        dswb_skip('Serien-Hinweis-Browser-Test', 'kein Chrome/Chromium gefunden');
    }
    echo "\n" . ($failures === 0 ? "Optionaler Browser-Test übersprungen.\n" : "Browser-Test fehlgeschlagen.\n");
    exit($failures === 0 ? 0 : 1);
}

$userId = 0;
$attemptSessionId = 0;
$profile = '';
$log = '';
$proc = null;
$cdp = null;

try {
    $today = (string)db_val('SELECT CURDATE()');
    $yesterday = (string)db_val('SELECT DATE_SUB(CURDATE(), INTERVAL 1 DAY)');
    $wordleGame = db_row('SELECT id, name FROM games WHERE game_key = "wordle" AND is_active = 1');
    if (!$wordleGame) throw new RuntimeException('Wörtle fehlt oder ist inaktiv.');
    $wordleId = (int)$wordleGame['id'];
    $wordleCfg = daily_config('wordle');
    if (!$wordleCfg) throw new RuntimeException('Wörtle ist keine Tages-Challenge.');
    $wordleLabel = (string)$wordleCfg['label'];

    $staleWhere = 'username LIKE "dswb\\\\_%" AND email LIKE "dswb\\\\_%@example.invalid"';
    $staleRemoved = (int)db_val('SELECT COUNT(*) FROM users WHERE ' . $staleWhere);
    if ($staleRemoved > 0) dbq('DELETE FROM users WHERE ' . $staleWhere);

    $username = 'dswb_' . bin2hex(random_bytes(4));
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(DSWB_PASSWORD, PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, 0, 1)', [$userId]);
    dbq(
        'INSERT INTO user_daily_streaks (user_id, current_streak, longest_streak, last_date)
         VALUES (?, 7, 9, ?)',
        [$userId, $yesterday]
    );

    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_streak_warn_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_streak_warn.log';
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
        . ' p.value = ' . json_encode(DSWB_PASSWORD) . ';'
        . ' i.form.submit(); return "ok";'
        . '})()'
    );
    dswb_check('Login-Formular ist bedienbar', $login === 'ok', (string)$login);
    dswb_check('Browser ist als Testkonto angemeldet', chrome_test_wait(
        $cdp,
        '(function () { return String(location.pathname) !== "/login.php" && !!(window.Platform && Platform.user); })()',
        15,
        'Login'
    ));

    echo "\nHinweis bei 1100 px\n";
    $cdp->navigate($baseUrl . '/profile.php', '/profile.php');
    dswb_check('Profil zeigt den Serien-Hinweis', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && !!document.getElementById("streak-warning"); })()',
        15,
        'Serien-Hinweis im Profil'
    ));
    usleep(250000);
    $desktop = dswb_banner_state($cdp);
    $desktopJson = json_encode($desktop, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ctaDesktop = (array)($desktop['ctaRect'] ?? []);
    dswb_check('Hinweis nennt Serie, offene Daily, Restzeit und „Serie retten“',
        ($desktop['heading'] ?? '') === 'Deine Serie von 7 Tagen läuft heute um Mitternacht ab.'
        && ($desktop['sub'] ?? '') === 'Du hast heute noch keine Tages-Challenge gespielt. Spiel eine, um die Serie zu halten. Endet in ' . trim((string)($desktop['countdownText'] ?? '')) . '.'
        && str_contains((string)($desktop['ctaText'] ?? ''), 'Serie retten')
        && str_ends_with((string)($desktop['ctaHref'] ?? ''), '/daily.php')
        && (int)($desktop['countdown'] ?? -1) > 0
        && (int)($desktop['countdown'] ?? 0) <= 86400
        && ($desktop['ariaLabel'] ?? '') === 'Hinweis zur Tages-Serie',
        $desktopJson);
    dswb_check('Hinweis sitzt sichtbar unter der Navigation und ist bedienbar',
        !empty($desktop['visible'])
        && !empty($desktop['belowNav'])
        && !empty($desktop['ctaHit'])
        && !empty($desktop['innerFits'])
        && !empty($desktop['textFits'])
        && !empty($desktop['ctaFits'])
        && (int)($desktop['scrollWidth'] ?? 9999) <= (int)($desktop['innerWidth'] ?? 0) + 1
        && (int)($ctaDesktop['height'] ?? 0) >= 28,
        $desktopJson);
    $navDesktop = dswb_nav_state($cdp);
    dswb_check('Navigation zeigt den kompakten Serien-Pill mit Link zur Daily',
        !empty($navDesktop['visible'])
        && !empty($navDesktop['inNavbar'])
        && !empty($navDesktop['hit'])
        && str_ends_with((string)($navDesktop['href'] ?? ''), '/daily.php')
        && ($navDesktop['aria'] ?? '') === 'Serie retten – deine Serie von 7 Tagen läuft heute um Mitternacht ab'
        && (int)($navDesktop['height'] ?? 0) >= 28,
        json_encode($navDesktop, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $cdBefore = (int)($desktop['countdown'] ?? 0);
    usleep(1450000);
    $cdp->evaluate('(function () { window.scrollTo(0, 0); return true; })()');
    $afterTick = dswb_banner_state($cdp);
    $cdAfter = (int)($afterTick['countdown'] ?? -1);
    dswb_check('Countdown zählt im Hinweis herunter',
        $cdAfter > 0 && $cdAfter < $cdBefore && $cdBefore - $cdAfter <= 3,
        'vorher=' . $cdBefore . ' nachher=' . $cdAfter);

    echo "\nCountdown auf der Startseite (daily.js bedingt eingebunden)\n";
    $cdp->navigate($baseUrl . '/index.php', '/index.php');
    dswb_check('Startseite zeigt den Hinweis samt daily.js-Countdown', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && location.pathname === "/index.php" && !!document.getElementById("streak-warning"); })()',
        15,
        'Serien-Hinweis auf index.php'
    ));
    usleep(250000);
    $homeBefore = (int)(dswb_banner_state($cdp)['countdown'] ?? 0);
    usleep(1450000);
    $homeAfter = (int)(dswb_banner_state($cdp)['countdown'] ?? -1);
    dswb_check('Countdown zählt auch auf der Startseite herunter',
        $homeAfter > 0 && $homeAfter < $homeBefore && $homeBefore - $homeAfter <= 3,
        'vorher=' . $homeBefore . ' nachher=' . $homeAfter);

    $cdp->navigate($baseUrl . '/games.php', '/games.php');
    dswb_check('Spieleübersicht zeigt den Hinweis ebenfalls', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && !!document.getElementById("streak-warning"); })()',
        15,
        'Serien-Hinweis auf games.php'
    ));
    usleep(200000);
    $gamesState = dswb_banner_state($cdp);
    dswb_check('Hinweis auf der Spieleübersicht sichtbar und klickbar',
        ($gamesState['heading'] ?? '') === 'Deine Serie von 7 Tagen läuft heute um Mitternacht ab.'
        && !empty($gamesState['visible'])
        && !empty($gamesState['belowNav'])
        && !empty($gamesState['ctaHit']),
        json_encode($gamesState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $cdp->evaluate('(function () { window.scrollTo(0, 700); return true; })()');
    usleep(200000);
    $navSticky = dswb_nav_state($cdp);
    dswb_check('Serien-Pill bleibt beim Scrollen in der festen Navigation sichtbar',
        !empty($navSticky['visible'])
        && !empty($navSticky['inViewport'])
        && !empty($navSticky['inNavbar'])
        && !empty($navSticky['hit'])
        && (int)($navSticky['navTop'] ?? -1) === 0
        && (int)($navSticky['height'] ?? 0) >= 28,
        json_encode($navSticky, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->evaluate('(function () { window.scrollTo(0, 0); return true; })()');

    $clicked = $cdp->evaluate(
        '(function () { var a = document.querySelector("#streak-warning .streak-warning-cta"); if (!a) return "fehlt"; a.click(); return "ok"; })()'
    );
    dswb_check('Klick auf „Serie retten“ führt zur Tages-Challenge', $clicked === 'ok' && chrome_test_wait(
        $cdp,
        '(function () { var h = document.querySelector("main h1"); return location.pathname === "/daily.php" && document.readyState === "complete" && !!h && h.textContent.indexOf("Tägliche Challenge") !== -1 && !document.getElementById("streak-warning") && !document.getElementById("nav-streak"); })()',
        15,
        'Daily nach Klick'
    ), (string)$clicked);

    $cdp->navigate($baseUrl . '/daily.php', '/daily.php');
    dswb_check('Daily-Seite zeigt weder Banner noch Serien-Pill', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && location.pathname === "/daily.php"; })()',
        15,
        'Daily geladen'
    ) && !dswb_has_banner($cdp)
        && $cdp->evaluate('!document.getElementById("nav-streak")') === true);

    $cdp->navigate($baseUrl . '/games/wordle/', '/games/wordle/');
    dswb_check('Spielseite zeigt den Navigations-Pill statt des Banners', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && location.pathname.indexOf("/games/wordle/") === 0; })()',
        15,
        'Wörtle geladen'
    ) && !dswb_has_banner($cdp));
    usleep(250000);
    $navGame = dswb_nav_state($cdp);
    dswb_check('Serien-Pill auf der Spielseite sichtbar und mit der Daily verlinkt',
        !empty($navGame['visible'])
        && !empty($navGame['inNavbar'])
        && !empty($navGame['hit'])
        && str_ends_with((string)($navGame['href'] ?? ''), '/daily.php')
        && ($navGame['aria'] ?? '') === 'Serie retten – deine Serie von 7 Tagen läuft heute um Mitternacht ab',
        json_encode($navGame, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    echo "\nLaufender Versuch\n";
    $token = bin2hex(random_bytes(32));
    $state = json_encode(['daily' => $today], JSON_UNESCAPED_UNICODE);
    dbq(
        'INSERT INTO game_sessions (user_id, game_id, difficulty, state_json, token, status, started_at)
         VALUES (?, ?, "easy", ?, ?, "active", NOW())',
        [$userId, $wordleId, $state, $token]
    );
    $attemptSessionId = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO daily_attempts (challenge_date, game_key, user_id, session_id, started_at)
         VALUES (?, "wordle", ?, ?, NOW())',
        [$today, $userId, $attemptSessionId]
    );

    $cdp->navigate($baseUrl . '/profile.php', '/profile.php');
    dswb_check('Profil zeigt den Hinweis mit laufendem Versuch', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && !!document.getElementById("streak-warning"); })()',
        15,
        'Serien-Hinweis mit Versuch'
    ));
    usleep(250000);
    $attemptState = dswb_banner_state($cdp);
    dswb_check('Laufender Versuch wird als „Versuch fortsetzen“ mit ?daily=1 verlinkt',
        str_contains((string)($attemptState['sub'] ?? ''), 'Dein Versuch bei ' . $wordleLabel . ' läuft noch. Schließe ihn ab, um die Serie zu halten.')
        && str_contains((string)($attemptState['ctaText'] ?? ''), 'Versuch fortsetzen')
        && str_ends_with((string)($attemptState['ctaHref'] ?? ''), '/games/wordle/?daily=1')
        && !empty($attemptState['visible'])
        && !empty($attemptState['ctaHit'])
        && ($attemptState['heading'] ?? '') === 'Deine Serie von 7 Tagen läuft heute um Mitternacht ab.',
        json_encode($attemptState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $navAttempt = dswb_nav_state($cdp);
    dswb_check('Serien-Pill führt bei laufendem Versuch direkt zum Fortsetzen',
        str_ends_with((string)($navAttempt['href'] ?? ''), '/games/wordle/?daily=1')
        && !empty($navAttempt['visible'])
        && !empty($navAttempt['hit']),
        json_encode($navAttempt, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $clickedResume = $cdp->evaluate(
        '(function () { var a = document.querySelector("#streak-warning .streak-warning-cta"); if (!a) return "fehlt"; a.click(); return "ok"; })()'
    );
    dswb_check('Klick auf „Versuch fortsetzen“ öffnet die Spielseite mit ?daily=1', $clickedResume === 'ok' && chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && location.pathname.indexOf("/games/wordle/") === 0 && location.search.indexOf("daily=1") !== -1 && !document.getElementById("streak-warning"); })()',
        15,
        'Wörtle mit daily=1'
    ), (string)$clickedResume);

    echo "\nHinweis bei 320 px\n";
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 720, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    $cdp->navigate($baseUrl . '/games.php', '/games.php');
    dswb_check('Spieleübersicht lädt bei 320 px mit Hinweis', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && window.innerWidth === 320 && !!document.getElementById("streak-warning"); })()',
        15,
        'Serien-Hinweis 320 px'
    ));
    usleep(250000);
    $mobile = dswb_banner_state($cdp);
    $ctaMobile = (array)($mobile['ctaRect'] ?? []);
    $innerMobile = (array)($mobile['innerRect'] ?? []);
    $mobileOk = (int)($mobile['innerWidth'] ?? 0) === 320
        && (int)($mobile['scrollWidth'] ?? 9999) <= 321
        && !empty($mobile['visible'])
        && !empty($mobile['belowNav'])
        && !empty($mobile['innerFits'])
        && !empty($mobile['textFits'])
        && !empty($mobile['ctaFits'])
        && !empty($mobile['ctaHit'])
        && (int)($ctaMobile['height'] ?? 0) >= 44
        && (int)($ctaMobile['width'] ?? 0) >= (int)($innerMobile['width'] ?? 9999) - 2
        && (int)($ctaMobile['left'] ?? -1) >= (int)($innerMobile['left'] ?? 0) - 1
        && (int)($ctaMobile['right'] ?? 9999) <= (int)($innerMobile['right'] ?? 0) + 1
        && str_contains((string)($mobile['heading'] ?? ''), 'Deine Serie von 7 Tagen');
    dswb_check('Hinweis passt bei 320 px ohne Überlauf, Knopf volle Breite und mindestens 44 px hoch',
        $mobileOk,
        json_encode($mobile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $navMobile = dswb_nav_state($cdp);
    dswb_check('Serien-Pill passt bei 320 px in die Navigation (44 px, ohne Label)',
        !empty($navMobile['visible'])
        && !empty($navMobile['inNavbar'])
        && !empty($navMobile['hit'])
        && (int)($navMobile['height'] ?? 0) >= 44
        && (int)($navMobile['left'] ?? -1) >= 0
        && (int)($navMobile['right'] ?? 9999) <= 320
        && (int)($navMobile['scrollWidth'] ?? 9999) <= 321
        && empty($navMobile['labelVisible'])
        && str_ends_with((string)($navMobile['href'] ?? ''), '/games/wordle/?daily=1'),
        json_encode($navMobile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    echo "\nAblauf um Mitternacht\n";
    $shortened = $cdp->evaluate(
        '(function () { var cd = document.querySelector("#streak-warning [data-countdown]"); if (!cd) return "fehlt"; cd.setAttribute("data-ends-in", "1"); return "ok"; })()'
    );
    dswb_check('Hinweis verschwindet, sobald sein Countdown null erreicht', $shortened === 'ok' && chrome_test_wait(
        $cdp,
        '(function () { return !document.getElementById("streak-warning"); })()',
        6,
        'Hinweis nach Countdown-Ende entfernt'
    ), (string)$shortened);

    echo "\nNach dem heutigen Abschluss\n";
    dbq('UPDATE user_daily_streaks SET last_date = ?, current_streak = 8, longest_streak = 9 WHERE user_id = ?', [$today, $userId]);
    dbq('DELETE FROM daily_attempts WHERE user_id = ?', [$userId]);
    dbq('DELETE FROM game_sessions WHERE id = ?', [$attemptSessionId]);
    $attemptSessionId = 0;
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 1100, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    $cdp->navigate($baseUrl . '/games.php', '/games.php');
    dswb_check('Nach heutigem Abschluss verschwinden Hinweis und Serien-Pill', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && location.pathname === "/games.php" && !document.getElementById("streak-warning") && !document.getElementById("nav-streak"); })()',
        15,
        'ohne Hinweis nach Abschluss'
    ));
} catch (Throwable $e) {
    dswb_check('Serien-Hinweis-Browser-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    if ($cdp instanceof ChromeCdp) $cdp->close();
    if ($profile !== '') chrome_test_stop($proc, $profile, $log);
    if ($attemptSessionId > 0) {
        try {
            dbq('DELETE FROM daily_attempts WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM game_sessions WHERE id = ?', [$attemptSessionId]);
        } catch (Throwable $e) {
            // Kaskade beim Löschen des Kontos räumt ebenfalls auf.
        }
    }
    if ($userId > 0) {
        try {
            dbq('DELETE FROM users WHERE id = ?', [$userId]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Serien-Hinweis-Browser-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Serien-Hinweis-Browser-Prüfungen fehlgeschlagen.\n");
exit($failures === 0 ? 0 : 1);
