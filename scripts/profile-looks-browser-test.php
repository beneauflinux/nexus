<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Gespeicherte Looks und Zufalls-Look im Browser
 * ============================================================================
 * Prüft mit echtem Chrome (headless, CDP) am Profil-Editor:
 *   - drei Look-Karten Alltag, Abend, Event und der Knopf Zufalls-Look,
 *   - Speichern per Klick mit Zusammenfassung und Meldung,
 *   - Anwenden stellt den Look wieder her und aktualisiert die Vorschau,
 *   - Zufalls-Look mischt nur eigene Teile und aktualisiert die Vorschau,
 *   - kompakte einspaltige Darstellung ohne Überlauf bei 320 px.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/profile-looks-browser-test.php [URL]
 *
 * Ohne Chrome wird der Test übersprungen (Exit 0). In der CI verlangt
 * SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/profile-looks-browser-test.php');

const PLB_PASSWORD = 'ProfileLooksBrowser123!';

$checks = 0;
$failures = 0;

function plb_check(string $label, bool $ok, string $detail = ''): void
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

function plb_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

function plb_grant(int $userId, string $itemKey): void
{
    dbq(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
         VALUES (?, ?, "cosmetic", 0, NOW())',
        [$userId, $itemKey]
    );
    store_clear_cache();
}

function plb_equip(int $userId, string $itemKey): void
{
    store_clear_cache();
    $user = db_row(
        'SELECT u.*, s.total_points, s.points_spent, s.total_xp, s.level
           FROM users u JOIN user_stats s ON s.user_id = u.id WHERE u.id = ?',
        [$userId]
    );
    if (!$user) throw new RuntimeException('Testkonto fehlt: ' . $userId);
    $user['cosmetics'] = store_equipped($userId);
    $result = store_equip_cosmetic($user, $itemKey);
    if (empty($result['ok'])) {
        throw new RuntimeException('Ausrüsten fehlgeschlagen: ' . $itemKey . ' – ' . (string)($result['error'] ?? ''));
    }
}

function plb_unequip(int $userId, string $slot): void
{
    store_clear_cache();
    $user = db_row(
        'SELECT u.*, s.total_points, s.points_spent, s.total_xp, s.level
           FROM users u JOIN user_stats s ON s.user_id = u.id WHERE u.id = ?',
        [$userId]
    );
    if (!$user) throw new RuntimeException('Testkonto fehlt: ' . $userId);
    $user['cosmetics'] = store_equipped($userId);
    $result = store_unequip_cosmetic($user, $slot);
    if (empty($result['ok'])) {
        throw new RuntimeException('Entfernen fehlgeschlagen: ' . $slot . ' – ' . (string)($result['error'] ?? ''));
    }
}

function plb_free_avatar(int $userId, string $preset): void
{
    dbq('UPDATE users SET avatar = ? WHERE id = ?', [$preset, $userId]);
    dbq('DELETE FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "avatar_color"', [$userId]);
    store_clear_cache();
}

function plb_pin_game(int $userId, int $gameId): void
{
    $result = store_set_showcase_game($userId, $gameId);
    if (empty($result['ok'])) {
        throw new RuntimeException('Lieblingsspiel nicht gesetzt: ' . (string)($result['error'] ?? ''));
    }
}

/** Zustand des Look-Bereichs für den Desktop-Check. */
function plb_desktop_state(ChromeCdp $cdp): array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' var box = overlay ? overlay.querySelector(".profile-edit-box") : null;'
        . ' var section = document.getElementById("look-slots");'
        . ' if (!overlay || !box || !section) return null;'
        . ' var cards = Array.prototype.slice.call(section.querySelectorAll("[data-look-card]"));'
        . ' var grid = section.querySelector(".pe-look-grid");'
        . ' var randomBtn = section.querySelector(".pe-looks-random-form button[type=submit]");'
        . ' var avatarSection = document.querySelector("#pe-panel-look h4");'
        . ' if (grid) { box.scrollTop += grid.getBoundingClientRect().top - box.getBoundingClientRect().top - 320; }'
        . ' var rect = function (el) { if (!el) return null; var r = el.getBoundingClientRect(); return { left: Math.round(r.left), right: Math.round(r.right), top: Math.round(r.top), bottom: Math.round(r.bottom), width: Math.round(r.width), height: Math.round(r.height) }; };'
        . ' var hit = function (el) { if (!el) return false; var r = el.getBoundingClientRect(); var t = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); return !!(t && (t === el || el.contains(t))); };'
        . ' return {'
        . '   path: location.pathname, search: location.search, hash: location.hash,'
        . '   overlayOpen: overlay.classList.contains("open"),'
        . '   activeTab: window.NexusProfileTabs && window.NexusProfileTabs.active ? window.NexusProfileTabs.active() : "",'
        . '   notice: (function () { var a = overlay.querySelector(".alert"); return a ? a.textContent.replace(/\\s+/g, " ").trim() : ""; })(),'
        . '   sectionAfterAvatar: !!(avatarSection && (section.compareDocumentPosition(avatarSection) & Node.DOCUMENT_POSITION_PRECEDING)),'
        . '   heading: (function () { var h = section.querySelector("h4"); return h ? h.textContent.replace(/\\s+/g, " ").trim() : ""; })(),'
        . '   labels: cards.map(function (c) { var h = c.querySelector(".pe-look-title"); return h ? h.textContent.trim() : ""; }),'
        . '   states: cards.map(function (c) { var s = c.querySelector(".pe-look-state"); return s ? s.textContent.trim() : ""; }),'
        . '   filled: cards.map(function (c) { return c.classList.contains("is-filled"); }),'
        . '   cardCount: cards.length,'
        . '   columns: grid ? getComputedStyle(grid).gridTemplateColumns.trim().split(/\\s+/).length : 0,'
        . '   cardsFit: cards.every(function (c) { var r = c.getBoundingClientRect(); var br = box.getBoundingClientRect(); return r.height > 0 && r.left >= br.left - 1 && r.right <= br.right + 1 && c.scrollWidth <= c.clientWidth + 1; }),'
        . '   cardsHit: cards.every(hit),'
        . '   boxFits: box.scrollWidth <= box.clientWidth + 1,'
        . '   scrollWidth: document.documentElement.scrollWidth, innerWidth: window.innerWidth,'
        . '   randomText: randomBtn ? randomBtn.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   randomVisible: !!(randomBtn && randomBtn.getBoundingClientRect().height > 0 && hit(randomBtn)),'
        . '   randomRect: rect(randomBtn),'
        . '   firstCard: rect(cards[0]),'
        . '   alltag: (function () { var c = cards[0]; if (!c) return null; var chips = Array.prototype.slice.call(c.querySelectorAll(".pe-look-part")).map(function (x) { return x.textContent.replace(/\\s+/g, " ").trim(); }); var buttons = Array.prototype.slice.call(c.querySelectorAll("button[type=submit]")); return { state: c.querySelector(".pe-look-state") ? c.querySelector(".pe-look-state").textContent.trim() : "", chips: chips, avatarName: c.querySelector(".pe-look-avatar-name") ? c.querySelector(".pe-look-avatar-name").textContent.trim() : "", avatarClass: c.querySelector(".pe-look-avatar") ? c.querySelector(".pe-look-avatar").className : "", buttons: buttons.map(function (b) { return { text: b.textContent.replace(/\\s+/g, " ").trim(), aria: b.getAttribute("aria-label") || "", hit: hit(b) }; }) }; })()'
        . ' };'
        . '})()'
    );
    return is_array($state) ? $state : [];
}

/** Vorschau-Zustand nach einer Aktion. */
function plb_preview_state(ChromeCdp $cdp): array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var root = document.getElementById("profile-preview");'
        . ' if (!root) return null;'
        . ' var view = root.querySelector("[data-preview-view]");'
        . ' var avatar = root.querySelector("[data-preview-avatar-el]");'
        . ' var title = root.querySelector("[data-preview-title]");'
        . ' var pin = root.querySelector("[data-preview-pin-row]");'
        . ' var name = root.querySelector("[data-preview-name]");'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' var alert = overlay ? overlay.querySelector(".alert") : null;'
        . ' return {'
        . '   viewClass: view ? view.className : "",'
        . '   avatarClass: avatar ? avatar.className : "",'
        . '   title: title ? title.textContent.trim() : "", titleHidden: title ? title.hidden : true,'
        . '   pinHidden: pin ? pin.hidden : true,'
        . '   pinText: root.querySelector("[data-preview-pin-text]") ? root.querySelector("[data-preview-pin-text]").textContent.trim() : "",'
        . '   nameClass: name ? name.className : "",'
        . '   notice: alert ? alert.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   search: location.search,'
        . '   overlayOpen: overlay ? overlay.classList.contains("open") : false'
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

try {
    $baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');

    $chrome = chrome_test_find();
    if ($chrome === null) {
        if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
            plb_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
        } else {
            plb_skip('Profil-Looks-Browser-Test', 'kein Chrome/Chromium gefunden');
        }
        echo "\n" . ($failures === 0 ? "Optionaler Browser-Test übersprungen.\n" : "Browser-Test fehlgeschlagen.\n");
        exit($failures === 0 ? 0 : 1);
    }

    $gameRows = dbq(
        'SELECT id, name FROM games WHERE is_active = 1 ORDER BY sort_order, id LIMIT 2'
    )->fetchAll();
    if (count($gameRows) < 2) throw new RuntimeException('Zu wenige aktive Spiele.');
    $gameA = (int)$gameRows[0]['id'];
    $gameAName = (string)$gameRows[0]['name'];
    $gameB = (int)$gameRows[1]['id'];
    $frameGoldName = (string)store_static_item('frame_gold')['name'];

    $suffix = bin2hex(random_bytes(4));
    $username = 'lookb_' . $suffix;
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(PLB_PASSWORD, PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, ?, 50)', [$userId, xp_for_level(50)]);
    foreach ([
        'avatar_polar', 'avatar_ocean', 'frame_gold', 'frame_neon', 'theme_cosmos',
        'theme_midnight', 'decor_bonsai', 'decor_telescope', 'title_legend',
        'title_tinkerer', 'effect_prism', 'effect_glow', 'showcase_pin',
        'trophy_showcase', 'vitrine_gold', 'g2048_tiles_candy',
    ] as $key) {
        plb_grant($userId, $key);
    }
    plb_equip($userId, 'avatar_polar');
    plb_equip($userId, 'frame_gold');
    plb_equip($userId, 'theme_cosmos');
    plb_equip($userId, 'decor_bonsai');
    plb_equip($userId, 'title_legend');
    plb_equip($userId, 'effect_prism');
    plb_equip($userId, 'showcase_pin');
    plb_pin_game($userId, $gameA);
    plb_equip($userId, 'vitrine_gold');
    plb_equip($userId, 'g2048_tiles_candy');

    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_profile_looks_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_profile_looks.log';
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
        . ' p.value = ' . json_encode(PLB_PASSWORD) . ';'
        . ' i.form.submit(); return "ok";'
        . '})()'
    );
    plb_check('Login-Formular ist bedienbar', $login === 'ok', (string)$login);
    plb_check('Browser ist als Testkonto angemeldet', chrome_test_wait(
        $cdp,
        '(function(){ return String(location.pathname) !== "/login.php" && !!(window.Platform && Platform.user); })()',
        15,
        'Login'
    ));

    echo "\nProfil-Editor bei 1100 px\n";
    $cdp->navigate($baseUrl . '/profile.php?edit=1&tab=look', '/profile.php');
    plb_check('Look-Bereich ist im Editor geladen', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && !!document.getElementById("look-slots") && !!document.querySelectorAll("#look-slots [data-look-card]").length && !!window.NexusProfileTabs && window.NexusProfileTabs.active() === "look"; })()',
        15,
        'Editor mit Look-Bereich'
    ));
    usleep(250000);
    $desktop = plb_desktop_state($cdp);
    $desktopDetail = json_encode($desktop, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    plb_check('Drei Karten heißen Alltag, Abend und Event und starten leer',
        ($desktop['cardCount'] ?? 0) === 3
        && ($desktop['labels'] ?? []) === ['Alltag', 'Abend', 'Event']
        && ($desktop['states'] ?? []) === ['Noch leer', 'Noch leer', 'Noch leer']
        && ($desktop['filled'] ?? []) === [false, false, false]
        && str_contains((string)($desktop['heading'] ?? ''), 'Meine Looks')
        && !empty($desktop['sectionAfterAvatar'])
        && !empty($desktop['overlayOpen'])
        && ($desktop['activeTab'] ?? '') === 'look',
        $desktopDetail);
    plb_check('Desktop zeigt drei Spalten und den sichtbaren Knopf Zufalls-Look',
        ($desktop['columns'] ?? 0) === 3
        && ($desktop['randomText'] ?? '') === 'Zufalls-Look'
        && !empty($desktop['randomVisible'])
        && !empty($desktop['cardsFit'])
        && !empty($desktop['cardsHit'])
        && !empty($desktop['boxFits'])
        && (int)($desktop['scrollWidth'] ?? 9999) <= (int)($desktop['innerWidth'] ?? 0) + 1,
        $desktopDetail);

    echo "\nAlltag speichern\n";
    $clickSave = $cdp->evaluate(
        '(function () { var b = document.querySelector("[data-look-card=\\"alltag\\"] button[type=submit]"); if (!b) return "fehlt"; b.click(); return "ok"; })()'
    );
    plb_check('Speichern-Knopf für Alltag ist bedienbar', $clickSave === 'ok', (string)$clickSave);
    plb_check('Nach dem Speichern erscheint die Meldung und Alltag ist gefüllt', chrome_test_wait(
        $cdp,
        '(function () { var overlay = document.getElementById("profile-edit"); var a = overlay ? overlay.querySelector(".alert") : null; var c = document.querySelector("[data-look-card=\\"alltag\\"].is-filled"); return document.readyState === "complete" && !!a && a.textContent.indexOf("Look „Alltag“ gespeichert.") !== -1 && !!c && location.search.indexOf("tab=look") !== -1; })()',
        15,
        'Alltag gespeichert'
    ));
    usleep(250000);
    $afterSave = plb_desktop_state($cdp);
    $afterSaveDetail = json_encode($afterSave, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $savedChips = (array)($afterSave['alltag']['chips'] ?? []);
    $hasChip = static fn(string $needle): bool => count(array_filter(
        $savedChips,
        static fn($chip): bool => is_string($chip) && str_contains($chip, $needle)
    )) === 1;
    plb_check('Gefüllte Karte zeigt Zusammenfassung und beide Aktionen',
        ($afterSave['filled'] ?? []) === [true, false, false]
        && $savedChips !== []
        && $hasChip($frameGoldName)
        && ($afterSave['alltag']['avatarName'] ?? '') === 'Polarlicht'
        && $hasChip('Lieblingsspiel: ' . $gameAName)
        && str_contains((string)($afterSave['alltag']['avatarClass'] ?? ''), 'c1')
        && str_contains((string)($afterSave['alltag']['avatarClass'] ?? ''), 'frame-gold')
        && count((array)($afterSave['alltag']['buttons'] ?? [])) === 2
        && ($afterSave['alltag']['buttons'][0]['text'] ?? '') === 'Anwenden'
        && ($afterSave['alltag']['buttons'][0]['aria'] ?? '') === 'Alltag anwenden'
        && ($afterSave['alltag']['buttons'][1]['text'] ?? '') === 'Überschreiben'
        && ($afterSave['alltag']['buttons'][1]['aria'] ?? '') === 'Alltag mit aktuellem Look überschreiben'
        && !empty($afterSave['alltag']['buttons'][0]['hit'])
        && !empty($afterSave['alltag']['buttons'][1]['hit']),
        $afterSaveDetail);

    echo "\nAlltag überschreiben\n";
    $clickOverwrite = $cdp->evaluate(
        '(function () { var b = document.querySelector("[data-look-card=\\"alltag\\"] button[aria-label=\\"Alltag mit aktuellem Look überschreiben\\"]"); if (!b) return "fehlt"; b.click(); return "ok"; })()'
    );
    plb_check('Überschreiben-Knopf für Alltag ist bedienbar', $clickOverwrite === 'ok', (string)$clickOverwrite);
    plb_check('Überschreiben speichert den Look und zeigt die Meldung', chrome_test_wait(
        $cdp,
        '(function () { var overlay = document.getElementById("profile-edit"); var a = overlay ? overlay.querySelector(".alert") : null; var c = document.querySelector("[data-look-card=\\"alltag\\"].is-filled"); return document.readyState === "complete" && !!a && a.textContent.indexOf("Look „Alltag“ gespeichert.") !== -1 && !!c && c.textContent.indexOf(' . json_encode($gameAName) . ') !== -1 && location.search.indexOf("tab=look") !== -1; })()',
        15,
        'Alltag überschrieben'
    ));
    usleep(200000);

    echo "\nAlltag anwenden\n";
    // Anderen Look direkt in der Datenbank setzen und Seite neu laden.
    plb_free_avatar($userId, 'a2');
    plb_equip($userId, 'frame_neon');
    plb_equip($userId, 'theme_midnight');
    plb_equip($userId, 'decor_telescope');
    plb_equip($userId, 'title_tinkerer');
    plb_equip($userId, 'effect_glow');
    plb_pin_game($userId, $gameB);
    $cdp->call('Page.reload', ['ignoreCache' => true]);
    plb_check('Geänderter Look ist vor dem Anwenden sichtbar', chrome_test_wait(
        $cdp,
        '(function () { var v = document.querySelector("#profile-preview [data-preview-view]"); var a = document.querySelector("#profile-preview [data-preview-avatar-el]"); return document.readyState === "complete" && !!v && v.className.indexOf("theme-midnight") !== -1 && !!a && a.className.indexOf("frame-neon") !== -1; })()',
        15,
        'Geänderter Look'
    ));
    $clickApply = $cdp->evaluate(
        '(function () { var b = document.querySelector("[data-look-card=\\"alltag\\"] button[aria-label=\\"Alltag anwenden\\"]"); if (!b) return "fehlt"; b.click(); return "ok"; })()'
    );
    plb_check('Anwenden-Knopf für Alltag ist bedienbar', $clickApply === 'ok', (string)$clickApply);
    plb_check('Anwenden zeigt die Meldung und stellt die Vorschau wieder her', chrome_test_wait(
        $cdp,
        '(function () { var o = document.getElementById("profile-edit"); var a = o ? o.querySelector(".alert") : null; var v = document.querySelector("#profile-preview [data-preview-view]"); var av = document.querySelector("#profile-preview [data-preview-avatar-el]"); return document.readyState === "complete" && !!a && a.textContent.indexOf("Look „Alltag“ angewendet.") !== -1 && !!v && v.className.indexOf("theme-cosmos") !== -1 && !!av && av.className.indexOf("frame-gold") !== -1 && av.className.indexOf("c1") !== -1; })()',
        15,
        'Alltag angewendet'
    ));
    usleep(200000);
    $previewApply = plb_preview_state($cdp);
    store_clear_cache();
    $equippedApply = store_equipped($userId);
    plb_check('Vorschau und Server stimmen nach dem Anwenden überein',
        ($previewApply['viewClass'] ?? '') === 'profile-view pe-preview-view has-theme theme-cosmos has-decor'
        && ($previewApply['avatarClass'] ?? '') === 'avatar c1 frame-gold pe-pv-avatar'
        && ($previewApply['title'] ?? '') === 'Nexus-Legende'
        && ($previewApply['titleHidden'] ?? true) === false
        && ($previewApply['pinHidden'] ?? true) === false
        && ($previewApply['pinText'] ?? '') === $gameAName
        && ($equippedApply['avatar_frame'] ?? '') === 'frame_gold'
        && ($equippedApply['profile_theme'] ?? '') === 'theme_cosmos'
        && ($equippedApply['title'] ?? '') === 'title_legend'
        && ($equippedApply['showcase'] ?? '') === 'showcase_pin'
        && store_showcase_game_id($userId) === $gameA,
        json_encode($previewApply, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ' ' . json_encode($equippedApply));

    echo "\nZufalls-Look\n";
    $clickRandom = $cdp->evaluate(
        '(function () { var b = document.querySelector("#look-slots .pe-looks-random-form button[type=submit]"); if (!b) return "fehlt"; b.click(); return "ok"; })()'
    );
    plb_check('Zufalls-Look-Knopf ist bedienbar', $clickRandom === 'ok', (string)$clickRandom);
    plb_check('Zufalls-Look erscheint als Meldung und ändert die Vorschau', chrome_test_wait(
        $cdp,
        '(function () { var o = document.getElementById("profile-edit"); var a = o ? o.querySelector(".alert") : null; var v = document.querySelector("#profile-preview [data-preview-view]"); var av = document.querySelector("#profile-preview [data-preview-avatar-el]"); var pin = document.querySelector("#profile-preview [data-preview-pin-row]"); return document.readyState === "complete" && !!a && a.textContent.indexOf("Zufalls-Look angewendet.") !== -1 && !!v && v.className.indexOf("theme-midnight") !== -1 && !!av && av.className.indexOf("frame-neon") !== -1 && av.className.indexOf("c1") === -1 && !!pin && pin.hidden; })()',
        15,
        'Zufalls-Look angewendet'
    ));
    usleep(200000);
    $previewRandom = plb_preview_state($cdp);
    store_clear_cache();
    $equippedRandom = store_equipped($userId);
    $avatarRandom = (string)db_val('SELECT avatar FROM users WHERE id = ?', [$userId]);
    plb_check('Zufalls-Look nutzt nur eigene Teile und aktualisiert die Vorschau',
        in_array($avatarRandom, store_available_avatars($userId), true)
        && $avatarRandom !== 'c1'
        && ($equippedRandom['avatar_frame'] ?? '') === 'frame_neon'
        && ($equippedRandom['profile_theme'] ?? '') === 'theme_midnight'
        && ($equippedRandom['profile_decor'] ?? '') === 'decor_telescope'
        && ($equippedRandom['title'] ?? '') === 'title_tinkerer'
        && ($equippedRandom['name_effect'] ?? '') === 'effect_glow'
        && !isset($equippedRandom['showcase'])
        && ($equippedRandom['g2048.tiles'] ?? '') === 'g2048_tiles_candy'
        && ($equippedRandom['trophy_style'] ?? '') === 'vitrine_gold'
        && str_contains((string)($previewRandom['viewClass'] ?? ''), 'theme-midnight')
        && str_contains((string)($previewRandom['avatarClass'] ?? ''), 'avatar ' . $avatarRandom . ' frame-neon pe-pv-avatar')
        && ($previewRandom['pinHidden'] ?? false) === true
        && ($previewRandom['title'] ?? '') === 'Tüftler',
        json_encode($previewRandom, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ' ' . json_encode($equippedRandom));

    echo "\nProfil-Editor bei 320 px\n";
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 720, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    $cdp->call('Page.reload', ['ignoreCache' => true]);
    plb_check('Editor lädt bei 320 px neu', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && window.innerWidth === 320 && !!document.getElementById("look-slots"); })()',
        15,
        'Editor 320 px'
    ));
    usleep(250000);
    $mobile = $cdp->evaluate(
        '(function () {'
        . ' var overlay = document.getElementById("profile-edit");'
        . ' var box = overlay ? overlay.querySelector(".profile-edit-box") : null;'
        . ' var section = document.getElementById("look-slots");'
        . ' if (!overlay || !box || !section) return null;'
        . ' var cards = Array.prototype.slice.call(section.querySelectorAll("[data-look-card]"));'
        . ' var grid = section.querySelector(".pe-look-grid");'
        . ' var randomBtn = section.querySelector(".pe-looks-random-form button[type=submit]");'
        . ' var rect = function (el) { var r = el.getBoundingClientRect(); return { left: r.left, right: r.right, top: r.top, bottom: r.bottom, width: r.width, height: r.height }; };'
        . ' var cardRects = cards.map(rect);'
        . ' var buttons = Array.prototype.slice.call(section.querySelectorAll("button[type=submit]"));'
        . ' var boxRect = box.getBoundingClientRect();'
        . ' return {'
        . '   innerWidth: window.innerWidth,'
        . '   scrollWidth: document.documentElement.scrollWidth,'
        . '   boxFits: box.scrollWidth <= box.clientWidth + 1,'
        . '   sectionFits: section.scrollWidth <= section.clientWidth + 1,'
        . '   columns: grid ? getComputedStyle(grid).gridTemplateColumns.trim().split(/\\s+/).length : 0,'
        . '   stacked: cardRects.length === 3 && cardRects[1].top >= cardRects[0].bottom - 1 && cardRects[2].top >= cardRects[1].bottom - 1,'
        . '   cardsInBox: cardRects.every(function (r) { return r.width > 0 && r.left >= boxRect.left - 1 && r.right <= boxRect.right + 1 && r.right <= window.innerWidth + 1; }),'
        . '   cardsFit: cards.every(function (c) { return c.scrollWidth <= c.clientWidth + 1; }),'
        . '   randomVisible: !!(randomBtn && randomBtn.getBoundingClientRect().height > 0 && randomBtn.scrollWidth <= randomBtn.clientWidth + 1 && randomBtn.getBoundingClientRect().right <= window.innerWidth + 1),'
        . '   buttonsTouch: buttons.length >= 5 && buttons.every(function (b) { var r = b.getBoundingClientRect(); return r.width > 0 && r.height >= 44 && r.left >= boxRect.left - 1 && r.right <= boxRect.right + 1 && b.scrollWidth <= b.clientWidth + 1; }),'
        . '   cardRects: cardRects,'
        . '   boxRect: { left: boxRect.left, right: boxRect.right, top: boxRect.top, bottom: boxRect.bottom },'
        . '   sectionRect: rect(section),'
        . '   randomRect: randomBtn ? rect(randomBtn) : null'
        . ' };'
        . '})()'
    );
    plb_check('Bei 320 px stapeln sich die Look-Karten ohne Überlauf',
        is_array($mobile)
        && (int)($mobile['innerWidth'] ?? 0) === 320
        && (int)($mobile['scrollWidth'] ?? 999) <= 321
        && !empty($mobile['boxFits'])
        && !empty($mobile['sectionFits'])
        && ($mobile['columns'] ?? 0) === 1
        && !empty($mobile['stacked'])
        && !empty($mobile['cardsInBox'])
        && !empty($mobile['cardsFit'])
        && !empty($mobile['randomVisible'])
        && !empty($mobile['buttonsTouch']),
        json_encode($mobile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
} catch (Throwable $e) {
    plb_check('Profil-Looks-Browser-Test ohne Ausnahme', false, $e->getMessage());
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
    ? "Alle {$checks} Profil-Looks-Browser-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Profil-Looks-Browser-Prüfungen fehlgeschlagen.\n");
exit($failures === 0 ? 0 : 1);
