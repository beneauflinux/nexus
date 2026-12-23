<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Dashboard selbst wählen im Browser
 * ============================================================================
 * Prüft mit echtem Chrome (headless, CDP):
 *   - eigenes Profil zeigt die vier Karten in gespeicherter Reihenfolge,
 *     Lieblingsspiel zuerst mit Abzeichen, Freunde und offene Anfrage,
 *   - „Karten anordnen“ öffnet das Panel; Zeilen und Pfeilknöpfe sind
 *     sichtbar und bedienbar,
 *   - Klick auf „Freunde nach oben“ speichert, lädt mit offenem Panel neu,
 *     zeigt die Meldung im Panel und verschiebt die Karte Schritt für Schritt
 *     bis ganz nach oben,
 *   - nach neuem Laden ohne Parameter bleibt die Reihenfolge erhalten und das
 *     Panel ist geschlossen,
 *   - bei 320 px gibt es keinen waagerechten Überlauf, Panel und Knöpfe
 *     bleiben bedienbar.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/dashboard-layout-browser-test.php [URL]
 *
 * Ohne Chrome wird der Test übersprungen (Exit 0). In der CI verlangt
 * SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/dashboard-layout-browser-test.php');

const DLB_PASSWORD = 'DashboardBrowser123!';

$checks = 0;
$failures = 0;

function dlb_check(string $label, bool $ok, string $detail = ''): void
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

function dlb_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

/** Zustand des Dashboards im Browser. */
function dlb_state(ChromeCdp $cdp): array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var ids = {"dashboard-daily":"daily","quests":"quests","dashboard-favorites":"favorites","dashboard-friends":"friends"};'
        . ' var order = Array.from(document.querySelectorAll(".dashboard-cards > section.card")).map(function (s) { return ids[s.id] || s.id; });'
        . ' var panel = document.getElementById("dashboard-order");'
        . ' var summary = panel ? panel.querySelector("summary") : null;'
        . ' var rect = function (n) { if (!n) return null; var r = n.getBoundingClientRect(); return { left: Math.round(r.left), right: Math.round(r.right), top: Math.round(r.top), bottom: Math.round(r.bottom), width: Math.round(r.width), height: Math.round(r.height) }; };'
        . ' var hit = function (n) { if (!n) return false; var r = n.getBoundingClientRect(); if (r.width <= 0 || r.height <= 0) return false; var t = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); return !!(t && (t === n || n.contains(t))); };'
        . ' var rows = panel ? Array.from(panel.querySelectorAll(".dashboard-order-row")).map(function (row) {'
        . '   var btns = row.querySelectorAll("button");'
        . '   return { card: row.getAttribute("data-card"), upDisabled: !!(btns[0] && btns[0].disabled), downDisabled: !!(btns[1] && btns[1].disabled), upHit: hit(btns[0]), downHit: hit(btns[1]), upRect: rect(btns[0]), downRect: rect(btns[1]) };'
        . ' }) : [];'
        . ' var favorites = Array.from(document.querySelectorAll("#dashboard-favorites .dashboard-favorite")).map(function (row) {'
        . '   var name = row.querySelector("a strong");'
        . '   var badge = row.querySelector(".badge");'
        . '   return { name: name ? name.textContent.trim() : "", favorite: row.classList.contains("is-favorite"), badge: badge ? badge.textContent.replace(/\\s+/g, " ").trim() : "", rect: rect(row) };'
        . ' });'
        . ' var friends = Array.from(document.querySelectorAll("#dashboard-friends .dashboard-friend-name")).map(function (a) { return a.textContent.trim(); });'
        . ' var inbox = document.querySelector("#dashboard-friends .dashboard-friends-inbox");'
        . ' var alert = panel ? panel.querySelector(".dashboard-order-alert .alert") : null;'
        . ' var toggle = summary ? summary.querySelector(".dashboard-order-toggle") : null;'
        . ' var active = document.activeElement;'
        . ' var activeMove = "";'
        . ' if (active && active.closest) {'
        . '   var aRow = active.closest(".dashboard-order-row"); var aForm = active.closest("form");'
        . '   var aDir = aForm ? aForm.querySelector(\'input[name="dir"]\') : null;'
        . '   if (aRow) activeMove = aRow.getAttribute("data-card") + ":" + (aDir ? aDir.value : "");'
        . ' }'
        . ' return {'
        . '   order: order,'
        . '   panelOpen: !!(panel && panel.hasAttribute("open")),'
        . '   summaryText: summary ? summary.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   summaryHit: hit(summary),'
        . '   toggleHidden: !!(toggle && toggle.hasAttribute("aria-hidden")),'
        . '   activeMove: activeMove,'
        . '   summaryRect: rect(summary),'
        . '   rows: rows,'
        . '   alertText: alert ? alert.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   alertVisible: alert ? (alert.getBoundingClientRect().height > 0) : false,'
        . '   favorites: favorites,'
        . '   friends: friends,'
        . '   inboxText: inbox ? inbox.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   scrollWidth: document.documentElement.scrollWidth,'
        . '   innerWidth: window.innerWidth,'
        . '   path: location.pathname,'
        . '   search: location.search'
        . ' };'
        . '})()'
    );
    return is_array($state) ? $state : [];
}

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');

$chrome = chrome_test_find();
if ($chrome === null) {
    if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
        dlb_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
    } else {
        dlb_skip('Dashboard-Browser-Test', 'kein Chrome/Chromium gefunden');
    }
    echo "\n" . ($failures === 0 ? "Optionaler Browser-Test übersprungen.\n" : "Browser-Test fehlgeschlagen.\n");
    exit($failures === 0 ? 0 : 1);
}

$createdIds = [];
$profile = '';
$log = '';
$proc = null;
$cdp = null;

try {
    $connectFour = db_row('SELECT id, name FROM games WHERE game_key = "connect-four" AND is_active = 1');
    $wordle = db_row('SELECT id, name FROM games WHERE game_key = "wordle" AND is_active = 1');
    $snake = db_row('SELECT id, name FROM games WHERE game_key = "snake" AND is_active = 1');
    if (!$connectFour || !$wordle || !$snake) throw new RuntimeException('Testspiele fehlen oder sind inaktiv.');

    $staleWhere = 'username LIKE "dlb\\\\_%" AND email LIKE "dlb\\\\_%@example.invalid"';
    $staleRemoved = (int)db_val('SELECT COUNT(*) FROM users WHERE ' . $staleWhere);
    if ($staleRemoved > 0) dbq('DELETE FROM users WHERE ' . $staleWhere);

    $makeUser = static function (string $tag) use (&$createdIds): array {
        $username = 'dlb_' . $tag . '_' . bin2hex(random_bytes(4));
        dbq(
            'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
             VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
            [$username, $username . '@example.invalid', password_hash(DLB_PASSWORD, PASSWORD_DEFAULT)]
        );
        $id = (int)db()->lastInsertId();
        dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, 0, 1)', [$id]);
        $createdIds[] = $id;
        return ['id' => $id, 'username' => $username];
    };
    $me = $makeUser('me');
    $friend = $makeUser('friend');
    $pending = $makeUser('pending');

    $addRounds = static function (int $userId, int $gameId, int $rounds): void {
        for ($i = 0; $i < $rounds; $i++) {
            dbq(
                'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, points_earned, xp_earned, created_at)
                 VALUES (?, ?, "easy", 1, 0, 0, NOW())',
                [$userId, $gameId]
            );
        }
    };
    $addRounds($me['id'], (int)$connectFour['id'], 5);
    $addRounds($me['id'], (int)$wordle['id'], 3);
    $addRounds($me['id'], (int)$snake['id'], 1);
    dbq(
        'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid) VALUES (?, "showcase_pin", "cosmetic", 0)',
        [$me['id']]
    );
    dbq(
        'INSERT INTO user_cosmetic_equipment (user_id, slot, item_key) VALUES (?, "showcase", "showcase_pin")',
        [$me['id']]
    );
    dbq('INSERT INTO user_showcase (user_id, game_id) VALUES (?, ?)', [$me['id'], (int)$snake['id']]);
    dbq('UPDATE users SET last_seen = NOW() WHERE id = ?', [$friend['id']]);
    dbq(
        'INSERT INTO friendships (user_id_a, user_id_b, status, responded_at) VALUES (?, ?, "accepted", NOW())',
        [$me['id'], $friend['id']]
    );
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status) VALUES (?, ?, "pending")', [$pending['id'], $me['id']]);

    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_dash_layout_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_dash_layout.log';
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
        . ' var i = document.getElementById("identity"); var p = document.getElementById("password");'
        . ' if (!i || !p || !i.form) return "Felder fehlen";'
        . ' i.value = ' . json_encode($me['username']) . '; p.value = ' . json_encode(DLB_PASSWORD) . ';'
        . ' i.form.submit(); return "ok";'
        . '})()'
    );
    dlb_check('Login-Formular ist bedienbar', $login === 'ok', (string)$login);
    dlb_check('Browser ist als Testkonto angemeldet', chrome_test_wait(
        $cdp,
        '(function () { return String(location.pathname) !== "/login.php" && !!(window.Platform && Platform.user); })()',
        15,
        'Login'
    ));
    // Cookie-Hinweis schließen, damit er bei 320 px keine Knöpfe überdeckt.
    $cdp->evaluate('(function () { try { localStorage.setItem("nexus_cookie_notice_v2", "necessary"); } catch (e) {} var n = document.getElementById("cookie-notice"); if (n) n.remove(); return true; })()');

    echo "\nEigenes Profil bei 1100 px\n";
    $cdp->navigate($baseUrl . '/profile.php', '/profile.php');
    dlb_check('Dashboard ist geladen', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && location.pathname === "/profile.php" && !!document.getElementById("dashboard-order") && !!document.getElementById("dashboard-favorites"); })()',
        15,
        'Dashboard im Profil'
    ));
    usleep(250000);
    $desktop = dlb_state($cdp);
    dlb_check('Vier Karten stehen in der Standardreihenfolge',
        ($desktop['order'] ?? []) === ['daily', 'quests', 'favorites', 'friends'],
        json_encode($desktop['order'] ?? null));
    dlb_check('Anordnen-Panel ist geschlossen, Zusammenfassung sichtbar, klickbar und für Screenreader benannt',
        empty($desktop['panelOpen'])
        && !empty($desktop['summaryHit'])
        && empty($desktop['toggleHidden'])
        && str_contains((string)($desktop['summaryText'] ?? ''), 'Dein Dashboard')
        && str_contains((string)($desktop['summaryText'] ?? ''), 'Karten anordnen'));
    $favDesktop = $desktop['favorites'] ?? [];
    dlb_check('Lieblingsspiele: Pin zuerst mit Abzeichen, danach eigene Runden',
        array_column($favDesktop, 'name') === [(string)$snake['name'], (string)$connectFour['name'], (string)$wordle['name']]
        && ($favDesktop[0]['favorite'] ?? false) === true
        && ($favDesktop[0]['badge'] ?? '') === 'Lieblingsspiel'
        && ($favDesktop[1]['favorite'] ?? true) === false
        && ($favDesktop[1]['badge'] ?? 'x') === '',
        json_encode($favDesktop, JSON_UNESCAPED_UNICODE));
    dlb_check('Freunde-Karte zeigt den Freund und die offene Anfrage',
        ($desktop['friends'] ?? []) === [$friend['username']]
        && str_contains((string)($desktop['inboxText'] ?? ''), '1 offene Anfrage'),
        json_encode(['friends' => $desktop['friends'] ?? null, 'inbox' => $desktop['inboxText'] ?? null], JSON_UNESCAPED_UNICODE));
    dlb_check('Kein waagerechter Überlauf bei 1100 px',
        (int)($desktop['scrollWidth'] ?? 9999) <= (int)($desktop['innerWidth'] ?? 0) + 1,
        'scrollWidth=' . ($desktop['scrollWidth'] ?? '?') . ' innerWidth=' . ($desktop['innerWidth'] ?? '?'));

    echo "\nPanel öffnen und Karten verschieben\n";
    $opened = $cdp->evaluate(
        '(function () { var s = document.querySelector("#dashboard-order > summary"); if (!s) return "fehlt"; s.click(); return "ok"; })()'
    );
    dlb_check('Klick auf „Karten anordnen“ öffnet das Panel', $opened === 'ok' && chrome_test_wait(
        $cdp,
        '(function () { var p = document.getElementById("dashboard-order"); return !!(p && p.hasAttribute("open")); })()',
        6,
        'Panel geöffnet'
    ), (string)$opened);
    usleep(200000);
    $openState = dlb_state($cdp);
    $rows = $openState['rows'] ?? [];
    dlb_check('Panel listet die vier Karten mit deaktivierten Grenzknöpfen',
        array_column($rows, 'card') === ['daily', 'quests', 'favorites', 'friends']
        && ($rows[0]['upDisabled'] ?? false) === true && ($rows[0]['downDisabled'] ?? true) === false
        && ($rows[3]['upDisabled'] ?? true) === false && ($rows[3]['downDisabled'] ?? false) === true,
        json_encode($rows, JSON_UNESCAPED_UNICODE));
    dlb_check('Pfeilknöpfe sind sichtbar, anklickbar und ausreichend groß',
        ($rows[3]['upHit'] ?? false) === true
        && ($rows[0]['downHit'] ?? false) === true
        && (int)($rows[3]['upRect']['height'] ?? 0) >= 28
        && (int)($rows[3]['upRect']['width'] ?? 0) >= 28,
        json_encode([$rows[0]['downRect'] ?? null, $rows[3]['upRect'] ?? null]));
    dlb_check('Panel passt bei 1100 px in die Breite',
        (int)($openState['scrollWidth'] ?? 9999) <= (int)($openState['innerWidth'] ?? 0) + 1);

    $clickUp = static function (ChromeCdp $cdp): string {
        return (string)$cdp->evaluate(
            '(function () {'
            . ' var input = document.querySelector(\'.dashboard-order-row[data-card="friends"] input[name="dir"][value="up"]\');'
            . ' if (!input) return "fehlt";'
            . ' var form = input.closest("form"); var btn = form ? form.querySelector("button") : null;'
            . ' if (!btn || btn.disabled) return "gesperrt";'
            . ' btn.click(); return "ok";'
            . '})()'
        );
    };
    $clicked = $clickUp($cdp);
    dlb_check('Klick auf „Freunde nach oben“ speichert und lädt das offene Panel neu',
        $clicked === 'ok' && chrome_test_wait(
            $cdp,
            '(function () {'
            . ' var cards = Array.from(document.querySelectorAll(".dashboard-cards > section.card")).map(function (s) { return s.id; });'
            . ' var p = document.getElementById("dashboard-order");'
            . ' return document.readyState === "complete" && location.pathname === "/profile.php" && location.search.indexOf("anordnen=1") !== -1'
            . '   && !!p && p.hasAttribute("open") && cards.join(",") === "dashboard-daily,quests,dashboard-friends,dashboard-favorites";'
            . '})()',
            15,
            'Freunde auf Platz 3'
        ), $clicked);
    usleep(250000);
    $afterOne = dlb_state($cdp);
    dlb_check('Erfolgsmeldung steht sichtbar im offenen Panel',
        str_contains((string)($afterOne['alertText'] ?? ''), 'Dashboard-Reihenfolge gespeichert.')
        && !empty($afterOne['alertVisible'])
        && !empty($afterOne['panelOpen']),
        json_encode(['alert' => $afterOne['alertText'] ?? null, 'visible' => $afterOne['alertVisible'] ?? null], JSON_UNESCAPED_UNICODE));
    dlb_check('Nach dem Verschieben hat der nächste Pfeil der Karte den Fokus',
        ($afterOne['activeMove'] ?? '') === 'friends:up', (string)($afterOne['activeMove'] ?? ''));
    dlb_check('Karten und Panel-Zeilen zeigen die neue Reihenfolge',
        ($afterOne['order'] ?? []) === ['daily', 'quests', 'friends', 'favorites']
        && array_column($afterOne['rows'] ?? [], 'card') === ['daily', 'quests', 'friends', 'favorites']
        && ($afterOne['rows'][3]['downDisabled'] ?? false) === true,
        json_encode($afterOne['order'] ?? null));

    $clicked2 = $clickUp($cdp);
    dlb_check('Zweiter Klick schiebt „Freunde“ auf Platz 2', $clicked2 === 'ok' && chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var cards = Array.from(document.querySelectorAll(".dashboard-cards > section.card")).map(function (s) { return s.id; });'
        . ' return document.readyState === "complete" && cards.join(",") === "dashboard-daily,dashboard-friends,quests,dashboard-favorites";'
        . '})()',
        15,
        'Freunde auf Platz 2'
    ), $clicked2);
    $clicked3 = $clickUp($cdp);
    dlb_check('Dritter Klick schiebt „Freunde“ ganz nach oben und oben ist der Pfeil gesperrt',
        $clicked3 === 'ok' && chrome_test_wait(
            $cdp,
            '(function () {'
            . ' var cards = Array.from(document.querySelectorAll(".dashboard-cards > section.card")).map(function (s) { return s.id; });'
            . ' var rows = Array.from(document.querySelectorAll(".dashboard-order-row"));'
            . ' var up = rows[0] ? rows[0].querySelectorAll("button")[0] : null;'
            . ' return document.readyState === "complete" && cards.join(",") === "dashboard-friends,dashboard-daily,quests,dashboard-favorites"'
            . '   && !!up && up.disabled === true;'
            . '})()',
            15,
            'Freunde auf Platz 1'
        ), $clicked3);
    usleep(250000);
    $afterThree = dlb_state($cdp);
    dlb_check('Oben steht „Freunde“, unten „Lieblingsspiele“ mit gesperrtem Pfeil',
        array_column($afterThree['rows'] ?? [], 'card') === ['friends', 'daily', 'quests', 'favorites']
        && ($afterThree['rows'][0]['upDisabled'] ?? false) === true
        && ($afterThree['rows'][3]['downDisabled'] ?? false) === true,
        json_encode($afterThree['rows'] ?? null));

    echo "\nNeu laden ohne Parameter\n";
    $cdp->navigate($baseUrl . '/profile.php', '/profile.php');
    dlb_check('Reihenfolge bleibt erhalten und das Panel ist wieder geschlossen', chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var cards = Array.from(document.querySelectorAll(".dashboard-cards > section.card")).map(function (s) { return s.id; });'
        . ' var p = document.getElementById("dashboard-order");'
        . ' return document.readyState === "complete" && !!p && !p.hasAttribute("open")'
        . '   && cards.join(",") === "dashboard-friends,dashboard-daily,quests,dashboard-favorites";'
        . '})()',
        15,
        'Reihenfolge nach neuem Laden'
    ));
    usleep(200000);
    $reloaded = dlb_state($cdp);
    dlb_check('Keine alte Erfolgsmeldung nach neuem Laden',
        ($reloaded['alertText'] ?? 'x') === '');

    echo "\nMobil bei 320 px\n";
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    $cdp->navigate($baseUrl . '/profile.php', '/profile.php');
    dlb_check('Dashboard ist bei 320 px geladen', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && location.pathname === "/profile.php" && !!document.getElementById("dashboard-order"); })()',
        15,
        'Dashboard mobil'
    ));
    usleep(250000);
    $mobileClosed = dlb_state($cdp);
    dlb_check('Kein waagerechter Überlauf bei 320 px mit geschlossenem Panel',
        (int)($mobileClosed['scrollWidth'] ?? 9999) <= (int)($mobileClosed['innerWidth'] ?? 0) + 1
        && !empty($mobileClosed['summaryHit']),
        'scrollWidth=' . ($mobileClosed['scrollWidth'] ?? '?') . ' innerWidth=' . ($mobileClosed['innerWidth'] ?? '?'));
    $favFits = true;
    foreach (($mobileClosed['favorites'] ?? []) as $favRow) {
        $r = (array)($favRow['rect'] ?? []);
        if (($r['left'] ?? -1) < 0 || ($r['right'] ?? 9999) > 321) $favFits = false;
    }
    dlb_check('Lieblingsspiele-Zeilen passen bei 320 px in den Bildschirm', $favFits,
        json_encode($mobileClosed['favorites'] ?? null, JSON_UNESCAPED_UNICODE));

    $mobileOpened = $cdp->evaluate(
        '(function () { var s = document.querySelector("#dashboard-order > summary"); if (!s) return "fehlt"; s.click(); return "ok"; })()'
    );
    dlb_check('Panel lässt sich bei 320 px öffnen', $mobileOpened === 'ok' && chrome_test_wait(
        $cdp,
        '(function () { var p = document.getElementById("dashboard-order"); return !!(p && p.hasAttribute("open")); })()',
        6,
        'Panel mobil geöffnet'
    ), (string)$mobileOpened);
    usleep(200000);
    // Zeile in den sichtbaren Bereich holen, damit elementFromPoint die Knöpfe prüft.
    $cdp->evaluate('(function () { var row = document.querySelector(\'.dashboard-order-row[data-card="daily"]\'); if (row) row.scrollIntoView({ block: "center" }); return true; })()');
    usleep(150000);
    $mobileOpen = dlb_state($cdp);
    $mobileRows = $mobileOpen['rows'] ?? [];
    $rowsFit = count($mobileRows) === 4;
    foreach ($mobileRows as $row) {
        foreach (['upRect', 'downRect'] as $key) {
            $r = (array)($row[$key] ?? []);
            if (($r['left'] ?? -1) < 0 || ($r['right'] ?? 9999) > 321) $rowsFit = false;
        }
    }
    dlb_check('Panel-Zeilen und Pfeile passen bei 320 px ohne Überlauf und sind bedienbar',
        $rowsFit
        && (int)($mobileOpen['scrollWidth'] ?? 9999) <= (int)($mobileOpen['innerWidth'] ?? 0) + 1
        && ($mobileRows[1]['upHit'] ?? false) === true
        && ($mobileRows[1]['upDisabled'] ?? true) === false
        && (int)($mobileRows[1]['upRect']['height'] ?? 0) >= 28
        && (int)($mobileRows[1]['upRect']['width'] ?? 0) >= 28,
        json_encode(['rows' => $mobileRows, 'scrollWidth' => $mobileOpen['scrollWidth'] ?? null, 'innerWidth' => $mobileOpen['innerWidth'] ?? null], JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) {
    dlb_check('Dashboard-Browser-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    if ($cdp instanceof ChromeCdp) $cdp->close();
    if ($profile !== '') chrome_test_stop($proc, $profile, $log);
    foreach ($createdIds as $id) {
        try {
            dbq('DELETE FROM users WHERE id = ?', [(int)$id]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Dashboard-Browser-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Dashboard-Browser-Prüfungen fehlgeschlagen.\n");
exit($failures === 0 ? 0 : 1);
