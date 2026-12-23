<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Ruhiger Modus / Hoher Kontrast im Browser
 * ============================================================================
 * Prüft mit echtem Chrome (headless, CDP):
 *   - ein Konto mit gemaltem Theme und Deko zeigt vor dem Einschalten
 *     Hintergrundbild und Deko-Ebene,
 *   - Einschalten über die Darstellungs-Karte in den Einstellungen lädt mit
 *     `html.calm-mode`, Meldung in der Karte und ausgewählter Checkbox neu,
 *   - berechnete Farben: dunklerer Hintergrund, hellerer Text, kräftigere
 *     Rahmen und Kontrastwerte; Karten und Eingaben nutzen sie,
 *   - auf dem Profil verschwinden Theme-Bild, Deko und Bildfläche der
 *     Editor-Vorschau; Profiltexte nutzen den helleren Gedämpft-Wert,
 *   - bei 320 px gibt es keinen waagerechten Überlauf, Karte und Formular
 *     bleiben bedienbar,
 *   - Ausschalten über die Karte entfernt `calm-mode`, Bild und Deko kehren
 *     zurück.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/calm-mode-browser-test.php [URL]
 *
 * Ohne Chrome wird der Test übersprungen (Exit 0). In der CI verlangt
 * SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/calm-mode-browser-test.php');

const CMB_PASSWORD = 'CalmModeBrowser123!';

$checks = 0;
$failures = 0;

function cmb_check(string $label, bool $ok, string $detail = ''): void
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

function cmb_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

/** Zustand der Einstellungs-Karte und Farben. */
function cmb_settings_state(ChromeCdp $cdp): array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var root = document.documentElement;'
        . ' var rs = getComputedStyle(root);'
        . ' var card = document.getElementById("darstellung");'
        . ' var box = card ? card.querySelector("input[name=\"calm_mode\"]") : null;'
        . ' var btn = card ? card.querySelector("button[type=\"submit\"]") : null;'
        . ' var alert = card ? card.querySelector(".alert-success") : null;'
        . ' var rect = function (n) { if (!n) return null; var r = n.getBoundingClientRect(); return { left: Math.round(r.left), right: Math.round(r.right), top: Math.round(r.top), bottom: Math.round(r.bottom), width: Math.round(r.width), height: Math.round(r.height) }; };'
        . ' var hit = function (n) { if (!n) return false; var r = n.getBoundingClientRect(); if (r.width <= 0 || r.height <= 0) return false; var t = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); return !!(t && (t === n || n.contains(t))); };'
        . ' var cs = card ? getComputedStyle(card) : null;'
        . ' return {'
        . '   calm: root.classList.contains("calm-mode"),'
        . '   classes: root.className,'
        . '   bg: rs.getPropertyValue("--bg").trim(),'
        . '   muted: rs.getPropertyValue("--muted").trim(),'
        . '   border: rs.getPropertyValue("--border").trim(),'
        . '   bodyColor: getComputedStyle(document.body).color,'
        . '   bodyBg: getComputedStyle(document.body).backgroundColor,'
        . '   cardBg: cs ? cs.backgroundColor : "",'
        . '   cardBorder: cs ? cs.borderTopColor : "",'
        . '   checked: !!(box && box.checked),'
        . '   alertText: alert ? alert.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   alertVisible: alert ? alert.getBoundingClientRect().height > 0 : false,'
        . '   cardRect: rect(card),'
        . '   boxRect: rect(box),'
        . '   btnRect: rect(btn),'
        . '   boxHit: hit(box),'
        . '   btnHit: hit(btn),'
        . '   scrollWidth: document.documentElement.scrollWidth,'
        . '   innerWidth: window.innerWidth,'
        . '   hash: location.hash,'
        . '   path: location.pathname'
        . ' };'
        . '})()'
    );
    return is_array($state) ? $state : [];
}

/** Zustand des Profils und der Editor-Vorschau. */
function cmb_profile_state(ChromeCdp $cdp): array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var root = document.documentElement;'
        . ' var view = document.querySelector(".profile-view.has-theme");'
        . ' var card = view ? view.querySelector(".profile-card") : null;'
        . ' var decor = view ? view.querySelector(".profile-decor") : null;'
        . ' var pvCard = document.querySelector(".pe-preview-view .profile-card");'
        . ' var pvDecor = document.querySelector(".pe-preview-view .profile-decor");'
        . ' var themePrev = document.querySelector(".pe-preview-view ~ * .theme-preview.theme-deepsea, #profile-edit .theme-preview.theme-deepsea, .theme-preview.theme-deepsea");'
        . ' var decorPrev = document.querySelector(".decor-preview.decor-deepsea .decor-preview-art, .decor-preview-art");'
        . ' var cs = card ? getComputedStyle(card) : null;'
        . ' var vs = view ? getComputedStyle(view) : null;'
        . ' var ps = pvCard ? getComputedStyle(pvCard) : null;'
        . ' var ts = themePrev ? getComputedStyle(themePrev) : null;'
        . ' var ds = decorPrev ? getComputedStyle(decorPrev) : null;'
        . ' return {'
        . '   calm: root.classList.contains("calm-mode"),'
        . '   viewClass: view ? view.className : "",'
        . '   cardBgImage: cs ? cs.backgroundImage : "",'
        . '   cardBgColor: cs ? cs.backgroundColor : "",'
        . '   cardBorder: cs ? cs.borderTopColor : "",'
        . '   decorDisplay: decor ? getComputedStyle(decor).display : "",'
        . '   mutedVar: vs ? vs.getPropertyValue("--muted").trim() : "",'
        . '   previewCardBgImage: ps ? ps.backgroundImage : "",'
        . '   previewDecorDisplay: pvDecor ? getComputedStyle(pvDecor).display : "",'
        . '   themePrevExists: !!themePrev,'
        . '   themePrevBgImage: ts ? ts.backgroundImage : "",'
        . '   themePrevBgColor: ts ? ts.backgroundColor : "",'
        . '   decorPrevExists: !!decorPrev,'
        . '   decorPrevBgImage: ds ? ds.backgroundImage : "",'
        . '   decorPrevAfter: decorPrev && decorPrev.closest(".decor-preview") ? getComputedStyle(decorPrev.closest(".decor-preview"), "::after").content : "",'
        . '   nameEffect: (function () { var ne = document.querySelector(".name-effect-gradient"); if (!ne) return null; var ns = getComputedStyle(ne); return { color: ns.color, bgImage: ns.backgroundImage, animation: ns.animationName }; })(),'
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
        cmb_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
    } else {
        cmb_skip('Ruhiger-Modus-Browser-Test', 'kein Chrome/Chromium gefunden');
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
    migration_run_file('migrate-calm-mode.sql');

    $staleWhere = 'username LIKE "cmb\\\\_%" AND email LIKE "cmb\\\\_%@example.invalid"';
    $staleRemoved = (int)db_val('SELECT COUNT(*) FROM users WHERE ' . $staleWhere);
    if ($staleRemoved > 0) dbq('DELETE FROM users WHERE ' . $staleWhere);

    $username = 'cmb_' . bin2hex(random_bytes(6));
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(CMB_PASSWORD, PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    $createdIds[] = $userId;
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, 0, 1)', [$userId]);
    // Gemaltes Theme + Deko + Verlaufs-Namenseffekt ausrüsten.
    foreach (['theme_deepsea', 'decor_deepsea', 'effect_gradient'] as $itemKey) {
        dbq(
            'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid)
             VALUES (?, ?, "cosmetic", 0)
             ON DUPLICATE KEY UPDATE item_key = VALUES(item_key)',
            [$userId, $itemKey]
        );
    }
    dbq('INSERT INTO user_cosmetic_equipment (user_id, slot, item_key) VALUES (?, "profile_theme", "theme_deepsea")
         ON DUPLICATE KEY UPDATE item_key = VALUES(item_key)', [$userId]);
    dbq('INSERT INTO user_cosmetic_equipment (user_id, slot, item_key) VALUES (?, "profile_decor", "decor_deepsea")
         ON DUPLICATE KEY UPDATE item_key = VALUES(item_key)', [$userId]);
    dbq('INSERT INTO user_cosmetic_equipment (user_id, slot, item_key) VALUES (?, "name_effect", "effect_gradient")
         ON DUPLICATE KEY UPDATE item_key = VALUES(item_key)', [$userId]);

    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_calm_mode_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_calm_mode.log';
    @unlink($log);
    $proc = chrome_test_start($chrome, $port, $profile, $log);
    $cdp = new ChromeCdp(chrome_test_target($port, $log));
    $cdp->call('Page.bringToFront');
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 1100, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);

    echo "\nGast: lokaler Komfort-Schalter\n";
    $cdp->navigate($baseUrl . '/', '/');
    cmb_check('Startseite zeigt Gästen den Fußzeilen-Schalter', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && !!document.querySelector("[data-calm-toggle]"); })()',
        15,
        'Gast-Schalter'
    ));
    $cdp->evaluate('(function () { try { localStorage.setItem("nexus_cookie_notice_v2", "necessary"); } catch (e) {} var n = document.getElementById("cookie-notice"); if (n) n.remove(); return true; })()');
    $guestState = static function () use ($cdp): array {
        $res = $cdp->evaluate(
            '(function () {'
            . ' var root = document.documentElement; var b = document.querySelector("[data-calm-toggle]");'
            . ' return { calm: root.classList.contains("calm-mode"), pressed: b ? b.getAttribute("aria-pressed") : "",'
            . '   stored: localStorage.getItem("nexus_calm_mode_v1"), bodyBg: getComputedStyle(document.body).backgroundColor,'
            . '   scrollWidth: root.scrollWidth, innerWidth: window.innerWidth };'
            . ' })()'
        );
        return is_array($res) ? $res : [];
    };
    $guestBefore = $guestState();
    cmb_check('Gast startet ohne ruhigen Modus, Schalter ist nicht gedrückt',
        empty($guestBefore['calm']) && ($guestBefore['pressed'] ?? '') === 'false'
        && array_key_exists('stored', $guestBefore) && $guestBefore['stored'] === null);
    $clickedGuest = $cdp->evaluate('(function () { var b = document.querySelector("[data-calm-toggle]"); if (!b) return "fehlt"; b.click(); return "ok"; })()');
    cmb_check('Klick auf den Fußzeilen-Schalter aktiviert calm-mode sofort beim Gast',
        $clickedGuest === 'ok' && chrome_test_wait(
            $cdp,
            '(function () { var root = document.documentElement; var b = document.querySelector("[data-calm-toggle]"); return root.classList.contains("calm-mode") && !!b && b.getAttribute("aria-pressed") === "true"; })()',
            6,
            'Gast ruhig'
        ), (string)$clickedGuest);
    usleep(150000);
    $guestOn = $guestState();
    cmb_check('Gast-Modus liegt in localStorage und färbt die Seite dunkler',
        ($guestOn['stored'] ?? '') === '1'
        && ($guestOn['bodyBg'] ?? '') === 'rgb(10, 11, 14)'
        && ($guestOn['pressed'] ?? '') === 'true',
        json_encode($guestOn));
    $cdp->navigate($baseUrl . '/games/sudoku/', '/games/sudoku/');
    cmb_check('Gast behält den ruhigen Modus auf der Spielseite', chrome_test_wait(
        $cdp,
        '(function () { var root = document.documentElement; var b = document.querySelector("[data-calm-toggle]"); return document.readyState === "complete" && root.classList.contains("calm-mode") && !!b && b.getAttribute("aria-pressed") === "true"; })()',
        15,
        'Gast ruhig im Spiel'
    ));
    $cdp->evaluate('(function () { var b = document.querySelector("[data-calm-toggle]"); if (b) b.click(); return true; })()');
    cmb_check('Gast schaltet den ruhigen Modus wieder aus', chrome_test_wait(
        $cdp,
        '(function () { var root = document.documentElement; var b = document.querySelector("[data-calm-toggle]"); return !root.classList.contains("calm-mode") && localStorage.getItem("nexus_calm_mode_v1") === null && !!b && b.getAttribute("aria-pressed") === "false"; })()',
        6,
        'Gast aus'
    ));

    $cdp->navigate($baseUrl . '/login.php', '/login.php');
    $login = $cdp->evaluate(
        '(function () {'
        . ' var i = document.getElementById("identity"); var p = document.getElementById("password");'
        . ' if (!i || !p || !i.form) return "Felder fehlen";'
        . ' i.value = ' . json_encode($username) . '; p.value = ' . json_encode(CMB_PASSWORD) . ';'
        . ' i.form.submit(); return "ok";'
        . '})()'
    );
    cmb_check('Login-Formular ist bedienbar', $login === 'ok', (string)$login);
    cmb_check('Browser ist als Testkonto angemeldet', chrome_test_wait(
        $cdp,
        '(function () { return String(location.pathname) !== "/login.php" && !!(window.Platform && Platform.user); })()',
        15,
        'Login'
    ));
    echo "\nVor dem Einschalten\n";
    $cdp->navigate($baseUrl . '/profile.php', '/profile.php');
    cmb_check('Profil mit gemaltem Theme ist geladen', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && location.pathname === "/profile.php" && !!document.querySelector(".profile-view.theme-deepsea .profile-card"); })()',
        15,
        'Profil mit Theme'
    ));
    usleep(300000);
    $before = cmb_profile_state($cdp);
    cmb_check('Ohne ruhigen Modus fehlt calm-mode',
        empty($before['calm']));
    cmb_check('Gemaltes Theme zeigt Hintergrundbild, Deko ist sichtbar',
        str_contains((string)($before['cardBgImage'] ?? ''), 'url(')
        && ($before['decorDisplay'] ?? 'none') !== 'none',
        json_encode(['bg' => $before['cardBgImage'] ?? null, 'decor' => $before['decorDisplay'] ?? null]));

    echo "\nEinschalten über die Einstellungen\n";
    $cdp->navigate($baseUrl . '/settings.php', '/settings.php');
    cmb_check('Darstellungs-Karte ist geladen', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && location.pathname === "/settings.php" && !!document.querySelector("#darstellung input[name=\"calm_mode\"]"); })()',
        15,
        'Einstellungen'
    ));
    $toggle = $cdp->evaluate(
        '(function () {'
        . ' var card = document.getElementById("darstellung");'
        . ' if (!card) return "Karte fehlt";'
        . ' var box = card.querySelector("input[name=\"calm_mode\"]");'
        . ' if (!box) return "Checkbox fehlt";'
        . ' if (!box.checked) box.click();'
        . ' var btn = card.querySelector("button[type=\"submit\"]");'
        . ' if (!btn) return "Knopf fehlt";'
        . ' btn.click(); return "ok";'
        . '})()'
    );
    cmb_check('Checkbox und „Darstellung speichern“ lösen das Speichern aus',
        $toggle === 'ok' && chrome_test_wait(
            $cdp,
            '(function () { return document.readyState === "complete" && location.pathname === "/settings.php" && location.hash === "#darstellung" && document.documentElement.classList.contains("calm-mode") && !!document.querySelector("#darstellung .alert-success"); })()',
            15,
            'Ruhiger Modus aktiv'
        ),
        (string)$toggle);
    usleep(250000);
    $on = cmb_settings_state($cdp);
    cmb_check('Seite trägt calm-mode, Meldung steht in der Karte, Checkbox ist ausgewählt',
        !empty($on['calm'])
        && !empty($on['checked'])
        && !empty($on['alertVisible'])
        && str_contains((string)($on['alertText'] ?? ''), 'Ruhiger Modus aktiviert'));
    cmb_check('Kontrastwerte sind gesetzt und wirken auf Text, Karte und Rahmen',
        ($on['bg'] ?? '') === '#0a0b0e'
        && ($on['muted'] ?? '') === '#b9c0cc'
        && ($on['border'] ?? '') === '#6c7787'
        && ($on['bodyColor'] ?? '') === 'rgb(255, 255, 255)'
        && ($on['bodyBg'] ?? '') === 'rgb(10, 11, 14)'
        && ($on['cardBg'] ?? '') === 'rgb(21, 24, 30)'
        && ($on['cardBorder'] ?? '') === 'rgb(108, 119, 135)',
        json_encode(['bg' => $on['bg'] ?? null, 'muted' => $on['muted'] ?? null, 'border' => $on['border'] ?? null, 'body' => $on['bodyColor'] ?? null, 'card' => $on['cardBg'] ?? null, 'borderColor' => $on['cardBorder'] ?? null], JSON_UNESCAPED_UNICODE));
    $focus = $cdp->evaluate(
        '(function () {'
        . " var b = document.querySelector('#darstellung input[name=\"calm_mode\"]'); if (!b) return null;"
        . ' b.focus(); var cs = getComputedStyle(b); var fv = false;'
        . ' try { fv = b.matches(":focus-visible"); } catch (e) {}'
        . ' return { fv: fv, width: cs.outlineWidth, style: cs.outlineStyle, color: cs.outlineColor, shadow: cs.boxShadow };'
        . ' })()'
    );
    cmb_check('Fokus zeigt 3-px-Ring in Weiß mit dunkler Außenkante',
        is_array($focus) && !empty($focus['fv'])
        && ($focus['width'] ?? '') === '3px'
        && ($focus['style'] ?? '') === 'solid'
        && ($focus['color'] ?? '') === 'rgb(255, 255, 255)'
        && str_contains((string)($focus['shadow'] ?? ''), 'rgb(0, 0, 0) 0px 0px 0px 7px'),
        json_encode($focus));
    cmb_check('Kein waagerechter Überlauf bei 1100 px',
        (int)($on['scrollWidth'] ?? 9999) <= (int)($on['innerWidth'] ?? 0) + 1,
        'scrollWidth=' . ($on['scrollWidth'] ?? '?') . ' innerWidth=' . ($on['innerWidth'] ?? '?'));

    echo "\nProfil mit ruhigem Modus\n";
    $cdp->navigate($baseUrl . '/profile.php', '/profile.php');
    cmb_check('Profil ist mit calm-mode geladen', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && location.pathname === "/profile.php" && document.documentElement.classList.contains("calm-mode") && !!document.querySelector(".profile-view.theme-deepsea .profile-card"); })()',
        15,
        'Profil ruhig'
    ));
    usleep(300000);
    $calmProfile = cmb_profile_state($cdp);
    cmb_check('Gemaltes Theme, Deko und Editor-Vorschau zeigen keine Hintergrundbilder',
        ($calmProfile['cardBgImage'] ?? 'x') === 'none'
        && ($calmProfile['decorDisplay'] ?? '') === 'none'
        && ($calmProfile['previewCardBgImage'] ?? 'x') === 'none'
        && ($calmProfile['previewDecorDisplay'] ?? '') === 'none',
        json_encode(['card' => $calmProfile['cardBgImage'] ?? null, 'decor' => $calmProfile['decorDisplay'] ?? null, 'pvCard' => $calmProfile['previewCardBgImage'] ?? null, 'pvDecor' => $calmProfile['previewDecorDisplay'] ?? null]));
    cmb_check('Profilkarte wird zur ruhigen Fläche mit kräftigem Rahmen und hellem Text',
        ($calmProfile['cardBgColor'] ?? '') === 'rgb(21, 24, 30)'
        && ($calmProfile['cardBorder'] ?? '') === 'rgb(182, 192, 206)'
        && ($calmProfile['mutedVar'] ?? '') === '#dde1e8',
        json_encode(['bg' => $calmProfile['cardBgColor'] ?? null, 'border' => $calmProfile['cardBorder'] ?? null, 'muted' => $calmProfile['mutedVar'] ?? null]));
    $nameEffect = is_array($calmProfile['nameEffect'] ?? null) ? $calmProfile['nameEffect'] : [];
    cmb_check('Namenseffekt wird zu klarem weißem Text ohne Verlauf und Animation',
        ($nameEffect['color'] ?? '') === 'rgb(255, 255, 255)'
        && ($nameEffect['bgImage'] ?? 'x') === 'none'
        && ($nameEffect['animation'] ?? 'x') === 'none',
        json_encode($nameEffect));
    cmb_check('Theme- und Deko-Vorschau im Editor sind bildlos, Deko zeigt „Ohne Bild“',
        ($calmProfile['themePrevExists'] ?? false) === true
        && ($calmProfile['themePrevBgImage'] ?? 'x') === 'none'
        && ($calmProfile['themePrevBgColor'] ?? '') === 'rgb(21, 24, 30)'
        && ($calmProfile['decorPrevExists'] ?? false) === true
        && ($calmProfile['decorPrevBgImage'] ?? 'x') === 'none'
        && str_contains((string)($calmProfile['decorPrevAfter'] ?? ''), 'Ohne Bild'),
        json_encode(['themeExists' => $calmProfile['themePrevExists'] ?? null, 'themeBg' => $calmProfile['themePrevBgImage'] ?? null, 'themeColor' => $calmProfile['themePrevBgColor'] ?? null, 'decorExists' => $calmProfile['decorPrevExists'] ?? null, 'decorBg' => $calmProfile['decorPrevBgImage'] ?? null, 'decorAfter' => $calmProfile['decorPrevAfter'] ?? null]));
    cmb_check('Kein waagerechter Überlauf im Profil bei 1100 px',
        (int)($calmProfile['scrollWidth'] ?? 9999) <= (int)($calmProfile['innerWidth'] ?? 0) + 1);

    echo "\nMobil bei 320 px\n";
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    $cdp->navigate($baseUrl . '/settings.php', '/settings.php');
    cmb_check('Einstellungen sind bei 320 px geladen', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && location.pathname === "/settings.php" && document.documentElement.classList.contains("calm-mode") && !!document.getElementById("darstellung"); })()',
        15,
        'Einstellungen mobil'
    ));
    $cdp->evaluate('(function () { document.documentElement.style.scrollBehavior = "auto"; var c = document.getElementById("darstellung"); if (c) c.scrollIntoView({ block: "center" }); return true; })()');
    usleep(300000);
    $mobile = cmb_settings_state($cdp);
    $cardRect = (array)($mobile['cardRect'] ?? []);
    cmb_check('Darstellungs-Karte passt bei 320 px in den Bildschirm, Checkbox und Knopf sind bedienbar',
        (int)($mobile['scrollWidth'] ?? 9999) <= (int)($mobile['innerWidth'] ?? 0) + 1
        && (int)($cardRect['left'] ?? -1) >= 0
        && (int)($cardRect['right'] ?? 9999) <= 321
        && !empty($mobile['checked'])
        && !empty($mobile['boxHit'])
        && !empty($mobile['btnHit']),
        json_encode(['scrollWidth' => $mobile['scrollWidth'] ?? null, 'innerWidth' => $mobile['innerWidth'] ?? null, 'card' => $cardRect, 'boxHit' => $mobile['boxHit'] ?? null, 'btnHit' => $mobile['btnHit'] ?? null]));

    $cdp->navigate($baseUrl . '/profile.php', '/profile.php');
    cmb_check('Profil ist bei 320 px mit ruhigem Modus geladen', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && location.pathname === "/profile.php" && document.documentElement.classList.contains("calm-mode") && !!document.querySelector(".profile-view.theme-deepsea .profile-card"); })()',
        15,
        'Profil mobil'
    ));
    usleep(250000);
    $mobileProfile = cmb_profile_state($cdp);
    cmb_check('Profil bleibt bei 320 px ohne Überlauf und ohne Hintergrundbild/Deko',
        (int)($mobileProfile['scrollWidth'] ?? 9999) <= (int)($mobileProfile['innerWidth'] ?? 0) + 1
        && ($mobileProfile['cardBgImage'] ?? 'x') === 'none'
        && ($mobileProfile['decorDisplay'] ?? '') === 'none',
        'scrollWidth=' . ($mobileProfile['scrollWidth'] ?? '?') . ' innerWidth=' . ($mobileProfile['innerWidth'] ?? '?'));

    echo "\nAusschalten über die Einstellungen\n";
    $cdp->navigate($baseUrl . '/settings.php', '/settings.php');
    cmb_check('Einstellungen bei 320 px erneut geladen', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && location.pathname === "/settings.php" && !!document.querySelector("#darstellung input[name=\"calm_mode\"]"); })()',
        15,
        'Einstellungen aus'
    ));
    $offToggle = $cdp->evaluate(
        '(function () {'
        . ' var card = document.getElementById("darstellung");'
        . ' if (!card) return "Karte fehlt";'
        . ' var box = card.querySelector("input[name=\"calm_mode\"]");'
        . ' if (box && box.checked) box.click();'
        . ' var btn = card.querySelector("button[type=\"submit\"]");'
        . ' if (!btn) return "Knopf fehlt";'
        . ' btn.click(); return "ok";'
        . '})()'
    );
    cmb_check('Ausschalten lädt ohne calm-mode und meldet Erfolg',
        $offToggle === 'ok' && chrome_test_wait(
            $cdp,
            '(function () { return document.readyState === "complete" && location.pathname === "/settings.php" && location.hash === "#darstellung" && !document.documentElement.classList.contains("calm-mode") && !!document.querySelector("#darstellung .alert-success"); })()',
            15,
            'Ruhiger Modus aus'
        ),
        (string)$offToggle);
    usleep(200000);
    $off = cmb_settings_state($cdp);
    cmb_check('Meldung und Checkbox zeigen den ausgeschalteten Zustand',
        empty($off['calm'])
        && empty($off['checked'])
        && str_contains((string)($off['alertText'] ?? ''), 'Ruhiger Modus deaktiviert'));
    cmb_check('Standardwerte und Theme-Farbe sind wiederhergestellt',
        ($off['bg'] ?? '') === '#101114'
        && ($off['bodyBg'] ?? '') === 'rgb(16, 17, 20)'
        && ($off['bodyColor'] ?? '') === 'rgb(242, 243, 245)',
        json_encode(['bg' => $off['bg'] ?? null, 'bodyBg' => $off['bodyBg'] ?? null, 'bodyColor' => $off['bodyColor'] ?? null]));

    $cdp->navigate($baseUrl . '/profile.php', '/profile.php');
    cmb_check('Profil ist nach dem Ausschalten wieder im Standard geladen', chrome_test_wait(
        $cdp,
        '(function () { return document.readyState === "complete" && location.pathname === "/profile.php" && !document.documentElement.classList.contains("calm-mode") && !!document.querySelector(".profile-view.theme-deepsea .profile-card"); })()',
        15,
        'Profil Standard'
    ));
    usleep(300000);
    $after = cmb_profile_state($cdp);
    cmb_check('Hintergrundbild und Deko kehren zurück',
        str_contains((string)($after['cardBgImage'] ?? ''), 'url(')
        && ($after['decorDisplay'] ?? 'none') !== 'none',
        json_encode(['bg' => $after['cardBgImage'] ?? null, 'decor' => $after['decorDisplay'] ?? null]));
} catch (Throwable $e) {
    cmb_check('Ruhiger-Modus-Browser-Test ohne Ausnahme', false, $e->getMessage());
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
    ? "Alle {$checks} Ruhiger-Modus-Browser-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Ruhiger-Modus-Browser-Prüfungen fehlgeschlagen.\n");
exit($failures === 0 ? 0 : 1);
