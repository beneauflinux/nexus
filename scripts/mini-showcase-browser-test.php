<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Mini-Vitrine im Browser
 * ============================================================================
 * Prüft mit echtem Chrome (headless, CDP) an drei Wegwerfkonten (A mit drei
 * Vitrinen-Erfolgen, B mit einem, C ohne Vitrine):
 *   - Rangliste: Icons neben dem Namen, Hinweistext (title/aria-label),
 *     Profil-Link mit Erfolgs-Sprungziel, Klick öffnet das Profil beim Erfolg,
 *     kein horizontaler Überlauf bei 320 px.
 *   - Laufende 1v1-Partie im Navbar-Banner: Gegnername mit Mini-Vitrine.
 *   - Freundesliste: Freund A mit drei Icons, eingehende Anfrage C ohne Icons.
 *   - 1v1-Spielwahl (Profil): Gegnername mit drei Icons, Hinweistext und
 *     Profil-Link.
 *   - 1v1 Tic-Tac-Toe: Lobby-Zeile, Spielerleiste und Ergebnisdialog
 *     (A drei, B eins) samt Hinweistext, Profil-Link und 320-px-Darstellung.
 *   - 1v1 Schach: eigene Lobby-Zeile, eigene Spielerleiste und eigener
 *     Ergebnisdialog mit Mini-Vitrine in der Gegner-Kennzahl.
 *   - Titel und Namenseffekt: A trägt „Nexus-Legende“ und „Goldstaub“
 *     (globaler Effekt aus style.css), B „Tüftler“ und „Prisma“, C nichts;
 *     Rangliste, Navbar-Banner, Spielwahl, Freundesliste, Lobby, Spielerleiste
 *     und Ergebnisdialog zeigen beides am Namen, C bleibt ohne.
 *   - Vitrine-Sichtbarkeit: B schaltet „Vitrine nur für Freunde“ in den
 *     Einstellungen ein und wieder aus (Meldung, Häkchen, Datenbank); die
 *     Editor-Vorschau zeigt dabei einen sichtbaren Hinweis für Gäste und
 *     Nicht-Freunde. Danach sieht ein Gast weder Mini-Vitrine in der Rangliste
 *     noch die Profil-Vitrine von A, die Erfolge bleiben sichtbar.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/mini-showcase-browser-test.php http://127.0.0.1:8080
 *
 * Ohne Chrome wird der Test übersprungen (Exit 0). In der CI verlangt
 * SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/mini-showcase-browser-test.php');

const MINI_BROWSER_PASSWORD = 'MiniBrowser123!';

$checks = 0;
$failures = 0;

function mb_check(string $label, bool $ok, string $detail = ''): void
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

function mb_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

final class MiniBrowserClient
{
    public string $csrf = '';
    private string $base;
    private string $jar;

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nx_mini_b_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    public function request(string $method, string $path, $body = null, bool $json = false): array
    {
        $ch = curl_init($this->base . $path);
        $headers = ['X-Requested-With: fetch'];
        if ($this->csrf !== '') $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 30,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        }
        if ($body !== null) {
            if ($json) {
                $headers[] = 'Content-Type: application/json';
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
            } else {
                curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : (string)$body);
            }
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $raw = curl_exec($ch);
        $res = [
            'code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'body' => is_string($raw) ? $raw : '',
        ];
        curl_close($ch);
        return $res;
    }

    public function api(string $method, string $path, ?array $payload = null): array
    {
        $res = $this->request($method, $path, $payload, $payload !== null);
        $json = json_decode($res['body'], true);
        return is_array($json) ? $json : ['ok' => false, 'error' => 'HTTP ' . $res['code']];
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->request('GET', '/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) return false;
        $this->request('POST', '/login.php', [
            'csrf_token' => $m[1],
            'identity'   => $identity,
            'password'   => $password,
            'redirect'   => '',
        ]);
        $profile = $this->request('GET', '/profile.php');
        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $profile['body'], $mm)) {
            $this->csrf = $mm[1];
            return true;
        }
        return false;
    }
}

function mb_user(string $tag, string $suffix): array
{
    $username = 'mb_' . $tag . '_' . $suffix;
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(MINI_BROWSER_PASSWORD, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO user_stats (user_id, total_points, total_xp, level, games_played, wins) VALUES (?, ?, ?, ?, 5, 5)',
        [$id, 0, xp_for_level(60), 60]
    );
    return ['id' => $id, 'username' => $username];
}

function mb_achievement(string $tag, string $name, string $description, string $icon): int
{
    $key = 'mb_' . $tag . '_' . bin2hex(random_bytes(4));
    dbq(
        'INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
         VALUES (?, ?, ?, ?, "stat:games_played", 1, 0, 0, 9999)',
        [$key, $name, $description, $icon]
    );
    return (int)db()->lastInsertId();
}

function mb_grant(int $userId, string $itemKey): void
{
    dbq(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
         VALUES (?, ?, "cosmetic", 0, NOW())',
        [$userId, $itemKey]
    );
    store_clear_cache();
}

function mb_equip(int $userId, string $slot, string $itemKey): void
{
    dbq(
        'INSERT INTO user_cosmetic_equipment (user_id, slot, item_key) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE item_key = VALUES(item_key)',
        [$userId, $slot, $itemKey]
    );
    store_clear_cache();
}

/** Zustand einer Tabellenzeile mit Mini-Vitrine. */
function mb_row_state(ChromeCdp $cdp, string $username): ?array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var name = ' . json_encode($username) . ';'
        . ' var link = Array.prototype.slice.call(document.querySelectorAll(".lb-table a.name"))'
        . '   .filter(function (a) { return a.textContent.trim() === name; })[0];'
        . ' if (!link) return null;'
        . ' var row = link.closest("tr");'
        . ' var wrapper = row.querySelector(".mini-vitrine");'
        . ' var items = Array.prototype.slice.call(row.querySelectorAll(".mini-vitrine-item"));'
        . ' var effect = link.querySelector("span[class^=\\"name-effect-\\"]");'
        . ' if (!effect) effect = row.querySelector(".lb-user-main span[class^=\\"name-effect-\\"]");'
        . ' var effectStyle = effect ? getComputedStyle(effect) : null;'
        . ' var titleChip = row.querySelector(".user-title");'
        . ' var titleRect = titleChip ? titleChip.getBoundingClientRect() : null;'
        . ' return {'
        . '   count: items.length,'
        . '   effectClass: effect ? effect.className : "",'
        . '   effectText: effect ? effect.textContent.trim() : "",'
        . '   effectColor: effectStyle ? effectStyle.color : "",'
        . '   effectBg: effectStyle ? effectStyle.backgroundImage : "",'
        . '   effectAnimation: effectStyle ? effectStyle.animationName : "",'
        . '   title: titleChip ? titleChip.textContent.trim() : "",'
        . '   titleVisible: !!titleRect && titleRect.width > 0 && titleRect.height > 0,'
        . '   titles: items.map(function (a) { return a.getAttribute("title") || ""; }),'
        . '   labels: items.map(function (a) { return a.getAttribute("aria-label") || ""; }),'
        . '   hrefs: items.map(function (a) { return a.getAttribute("href") || ""; }),'
        . '   icons: items.map(function (a) { var s = a.querySelector(".mini-vitrine-icon svg.ach-symbol"); return s ? (s.getAttribute("data-ach-icon") || "") : ""; }),'
        . '   iconsRendered: items.length > 0 && items.every(function (a) { var s = a.querySelector(".mini-vitrine-icon svg.ach-symbol"); if (!s) return false; var u = s.querySelector("use"); var href = u ? (u.getAttribute("href") || "") : ""; var sym = href && document.querySelector(href); var r = s.getBoundingClientRect(); return !!sym && r.width >= 9 && r.height >= 9; }),'
        . '   display: items.length ? getComputedStyle(items[0]).display : "",'
        . '   vitrineDisplay: wrapper ? getComputedStyle(wrapper).display : "",'
        . '   visible: items.every(function (a) { var r = a.getBoundingClientRect(); return r.width > 0 && r.height > 0; }),'
        . '   nestedAnchors: row.querySelectorAll("a a").length,'
        . '   wrapperDirect: !wrapper || (wrapper.children.length === items.length'
        . '     && Array.prototype.every.call(wrapper.children, function (ch) { return ch.classList.contains("mini-vitrine-item"); })),'
        . '   nextToName: !wrapper || !!(wrapper.parentElement && wrapper.parentElement.contains(link)),'
        . '   docWidth: document.documentElement.scrollWidth, innerWidth: window.innerWidth'
        . ' };'
        . '})()'
    );
    return is_array($state) ? $state : null;
}

/** Zustand einer Zeile in Freundesliste, Lobby oder Spielerleiste. */
function mb_named_row_state(ChromeCdp $cdp, string $containerSel, string $rowSel, string $username): ?array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var root = document.querySelector(' . json_encode($containerSel) . ');'
        . ' if (!root) return null;'
        . ' var name = ' . json_encode($username) . ';'
        . ' var targets = Array.prototype.slice.call(root.querySelectorAll("strong, .chess-vs-user-name-text"));'
        . ' var target = targets.filter(function (el) {'
        . '   return el.textContent.replace(/\\s*\\(Du\\)\\s*$/, "").trim() === name;'
        . ' })[0];'
        . ' if (!target) return null;'
        . ' var row = target.closest(' . json_encode($rowSel) . ');'
        . ' if (!row) return null;'
        . ' var wrapper = row.querySelector(".mini-vitrine");'
        . ' var items = Array.prototype.slice.call(row.querySelectorAll(".mini-vitrine-item"));'
        . ' var effect = target.querySelector("span[class^=\\"name-effect-\\"]");'
        . ' if (!effect && /(^|\\s)name-effect-/.test(target.className || "")) effect = target;'
        . ' var effectStyle = effect ? getComputedStyle(effect) : null;'
        . ' var titleChip = row.querySelector(".user-title");'
        . ' var titleRect = titleChip ? titleChip.getBoundingClientRect() : null;'
        . ' return {'
        . '   count: items.length,'
        . '   effectClass: effect ? effect.className : "",'
        . '   effectText: effect ? effect.textContent.trim() : "",'
        . '   effectColor: effectStyle ? effectStyle.color : "",'
        . '   effectBg: effectStyle ? effectStyle.backgroundImage : "",'
        . '   effectAnimation: effectStyle ? effectStyle.animationName : "",'
        . '   title: titleChip ? titleChip.textContent.trim() : "",'
        . '   titleVisible: !!titleRect && titleRect.width > 0 && titleRect.height > 0,'
        . '   titles: items.map(function (a) { return a.getAttribute("title") || ""; }),'
        . '   hrefs: items.map(function (a) { return a.getAttribute("href") || ""; }),'
        . '   icons: items.map(function (a) { var s = a.querySelector(".mini-vitrine-icon svg.ach-symbol"); return s ? (s.getAttribute("data-ach-icon") || "") : ""; }),'
        . '   iconsRendered: items.length > 0 && items.every(function (a) { var s = a.querySelector(".mini-vitrine-icon svg.ach-symbol"); if (!s) return false; var u = s.querySelector("use"); var href = u ? (u.getAttribute("href") || "") : ""; var sym = href && document.querySelector(href); var r = s.getBoundingClientRect(); return !!sym && r.width >= 9 && r.height >= 9; }),'
        . '   display: items.length ? getComputedStyle(items[0]).display : "",'
        . '   visible: items.every(function (a) { var r = a.getBoundingClientRect(); return r.width > 0 && r.height > 0; }),'
        . '   nestedAnchors: row.querySelectorAll("a a").length,'
        . '   wrapperDirect: !wrapper || (wrapper.children.length === items.length'
        . '     && Array.prototype.every.call(wrapper.children, function (ch) { return ch.classList.contains("mini-vitrine-item"); })),'
        . '   nextToName: !wrapper || !!(wrapper.parentElement && wrapper.parentElement.contains(target)),'
        . '   text: row.textContent.replace(/\\s+/g, " ").trim(),'
        . '   docWidth: document.documentElement.scrollWidth, innerWidth: window.innerWidth'
        . ' };'
        . '})()'
    );
    return is_array($state) ? $state : null;
}

/** Prüft eine Spielerleiste samt Mini-Vitrine auf 320 px. */
function mb_bar_fit(ChromeCdp $cdp, string $barSel, string $playerSel): ?array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var bar = document.querySelector(' . json_encode($barSel) . ');'
        . ' if (!bar) return null;'
        . ' var players = Array.prototype.slice.call(bar.querySelectorAll(' . json_encode($playerSel) . '));'
        . ' var items = Array.prototype.slice.call(bar.querySelectorAll(".mini-vitrine-item"));'
        . ' return {'
        . '   players: players.length,'
        . '   items: items.length,'
        . '   docWidth: document.documentElement.scrollWidth,'
        . '   innerWidth: window.innerWidth,'
        . '   barOverflow: bar.scrollWidth > bar.clientWidth + 1,'
        . '   playersFit: players.length > 0 && players.every(function (p) {'
        . '     var r = p.getBoundingClientRect();'
        . '     return r.width > 0 && r.left >= -1 && r.right <= window.innerWidth + 1;'
        . '   }),'
        . '   itemsVisible: items.length > 0 && items.every(function (i) {'
        . '     var r = i.getBoundingClientRect();'
        . '     return r.width > 0 && r.height > 0 && r.left >= -1 && r.right <= window.innerWidth + 1;'
        . '   })'
        . ' };'
        . '})()'
    );
    return is_array($state) ? $state : null;
}

/** Prüft den Ergebnisdialog samt Mini-Vitrine auf 320 px. */
function mb_result_fit(ChromeCdp $cdp): ?array
{
    $state = $cdp->evaluate(
        '(function () {'
        . ' var hub = document.querySelector(".result-hub");'
        . ' if (!hub) return null;'
        . ' var items = Array.prototype.slice.call(hub.querySelectorAll(".mini-vitrine-item"));'
        . ' var hr = hub.getBoundingClientRect();'
        . ' var name = hub.querySelector(".result-opponent-name");'
        . ' var mini = hub.querySelector(".mini-vitrine");'
        . ' return {'
        . '   items: items.length,'
        . '   docWidth: document.documentElement.scrollWidth,'
        . '   innerWidth: window.innerWidth,'
        . '   hubFit: hr.width > 0 && hr.left >= -1 && hr.right <= window.innerWidth + 1,'
        . '   hubOverflow: hub.scrollWidth > hub.clientWidth + 1,'
        . '   sameLine: !!name && !!mini && (function () {'
        . '     var nr = name.getBoundingClientRect(); var mr = mini.getBoundingClientRect();'
        . '     return nr.width > 0 && mr.width > 0 && nr.top < mr.bottom && mr.top < nr.bottom;'
        . '   })(),'
        . '   itemsVisible: items.length > 0 && items.every(function (i) {'
        . '     var r = i.getBoundingClientRect();'
        . '     return r.width > 0 && r.height > 0 && r.left >= -1 && r.right <= window.innerWidth + 1;'
        . '   })'
        . ' };'
        . '})()'
    );
    return is_array($state) ? $state : null;
}

/** Erwarteter Link zur Erfolgsseite eines Spielers mit Sprungziel. */
function mb_expected_href(string $username, int $achId, string $baseUrl): string
{
    return $baseUrl . '/achievements.php?u=' . rawurlencode($username) . '&erfolg=' . $achId . '#erfolg-' . $achId;
}

$createdUserIds = [];
$createdAchievementIds = [];
$roomIds = [];
$proc = null;
$profile = '';
$log = '';
$cdp = null;

function mb_cleanup(): void
{
    global $createdUserIds, $createdAchievementIds, $roomIds, $cdp, $proc, $profile, $log;
    if ($cdp instanceof ChromeCdp) {
        try { $cdp->close(); } catch (Throwable $e) {}
        $cdp = null;
    }
    if (is_resource($proc)) {
        chrome_test_stop($proc, $profile, $log);
        $proc = null;
    }
    foreach ($roomIds as $roomId) {
        try { dbq('DELETE FROM game_rooms WHERE id = ?', [(int)$roomId]); } catch (Throwable $e) {}
    }
    $roomIds = [];
    foreach ($createdUserIds as $id) {
        try { dbq('DELETE FROM users WHERE id = ?', [(int)$id]); } catch (Throwable $e) {}
    }
    $createdUserIds = [];
    foreach ($createdAchievementIds as $id) {
        try { dbq('DELETE FROM achievements WHERE id = ?', [(int)$id]); } catch (Throwable $e) {}
    }
    $createdAchievementIds = [];
}

register_shutdown_function('mb_cleanup');

try {
    $chrome = chrome_test_find();
    if ($chrome === null) {
        if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
            mb_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
        } else {
            mb_skip('Mini-Vitrine (Browser)', 'kein Chrome/Chromium gefunden');
        }
        echo "\n" . ($failures === 0 ? "Optionaler Browser-Test übersprungen.\n" : "Browser-Test fehlgeschlagen.\n");
        exit($failures === 0 ? 0 : 1);
    }

    // ---------------------------------------------------------- Fixtures
    $suffix = bin2hex(random_bytes(4));
    $userA = mb_user('a', $suffix);
    $userB = mb_user('b', $suffix);
    $userC = mb_user('c', $suffix);
    $aId = $userA['id'];
    $bId = $userB['id'];
    $cId = $userC['id'];
    $createdUserIds = [$aId, $bId, $cId];

    $points = [$aId => 900000000, $bId => 800000000, $cId => 700000000];
    foreach ($points as $uid => $pts) {
        dbq('UPDATE user_stats SET total_points = ? WHERE user_id = ?', [$pts, $uid]);
    }

    $ach1 = mb_achievement('one', 'Browser-Erfolg Eins', 'Beschreibung eins.', 'target');
    $ach2 = mb_achievement('two', 'Browser-Erfolg Zwei', 'Beschreibung zwei.', 'flask');
    $ach3 = mb_achievement('three', 'Browser-Erfolg Drei', 'Beschreibung drei.', 'trophy');
    $createdAchievementIds = [$ach1, $ach2, $ach3];

    mb_grant($aId, 'trophy_showcase');
    mb_grant($aId, 'trophy_slot_2');
    mb_grant($aId, 'trophy_slot_3');
    foreach ([$ach1, $ach2, $ach3] as $achId) {
        dbq('INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW())', [$aId, $achId]);
    }
    dbq('INSERT INTO user_trophy_showcase (user_id, achievement_id, position) VALUES (?, ?, 1), (?, ?, 2), (?, ?, 3)', [
        $aId, $ach1, $aId, $ach2, $aId, $ach3,
    ]);

    mb_grant($bId, 'trophy_showcase');
    dbq('INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW())', [$bId, $ach1]);
    dbq('INSERT INTO user_trophy_showcase (user_id, achievement_id, position) VALUES (?, ?, 1)', [$bId, $ach1]);

    // Titel und Namenseffekt: A „Nexus-Legende“ + „Goldstaub“, B „Tüftler“ + „Prisma“.
    mb_grant($aId, 'title_legend');
    mb_grant($aId, 'effect_golddust');
    mb_grant($bId, 'title_tinkerer');
    mb_grant($bId, 'effect_prism');
    mb_equip($aId, 'title', 'title_legend');
    mb_equip($aId, 'name_effect', 'effect_golddust');
    mb_equip($bId, 'title', 'title_tinkerer');
    mb_equip($bId, 'name_effect', 'effect_prism');

    // A und B sind Freunde, C hat B eine Anfrage geschickt.
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status, responded_at) VALUES (?, ?, "accepted", NOW())', [$aId, $bId]);
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status) VALUES (?, ?, "pending")', [$cId, $bId]);

    // 1v1-Partie Tic-Tac-Toe anlegen (A lädt B ein, B nimmt an).
    $apiA = new MiniBrowserClient($baseUrl);
    $apiB = new MiniBrowserClient($baseUrl);
    if (!$apiA->login($userA['username'], MINI_BROWSER_PASSWORD) || !$apiB->login($userB['username'], MINI_BROWSER_PASSWORD)) {
        throw new RuntimeException('API-Login für die 1v1-Vorbereitung fehlgeschlagen.');
    }
    $sendTtt = $apiA->api('POST', '/api/invites.php', ['action' => 'send', 'user_id' => $bId, 'game_key' => 'tic-tac-toe']);
    $listB = $apiB->api('GET', '/api/invites.php?action=list');
    $invTtt = null;
    foreach (($listB['incoming'] ?? []) as $inv) {
        if (($inv['game_key'] ?? '') === 'tic-tac-toe') { $invTtt = $inv; break; }
    }
    $acceptTtt = $apiB->api('POST', '/api/invites.php', [
        'action' => 'accept',
        'invitation_id' => (int)($invTtt['invitation_id'] ?? 0),
    ]);
    $matchTtt = (int)($acceptTtt['match_id'] ?? 0);
    if ($matchTtt <= 0) throw new RuntimeException('Tic-Tac-Toe-Partie konnte nicht angelegt werden: ' . json_encode($acceptTtt));
    $roomTtt = (int)db_val('SELECT room_id FROM multiplayer_matches WHERE id = ?', [$matchTtt]);
    if ($roomTtt > 0) $roomIds[] = $roomTtt;

    // ---------------------------------------------------------- Chrome
    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_mini_browser_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_mini_browser.log';
    @unlink($log);
    $proc = chrome_test_start($chrome, $port, $profile, $log);
    $cdp = new ChromeCdp(chrome_test_target($port, $log));
    $cdp->call('Page.bringToFront');
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 440, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);

    $cdp->navigate($baseUrl . '/login.php', '/login.php');
    $login = $cdp->evaluate(
        '(function () {'
        . ' var i = document.getElementById("identity");'
        . ' var p = document.getElementById("password");'
        . ' if (!i || !p || !i.form) return "Felder fehlen";'
        . ' i.value = ' . json_encode($userB['username']) . ';'
        . ' p.value = ' . json_encode(MINI_BROWSER_PASSWORD) . ';'
        . ' i.form.submit(); return "ok";'
        . '})()'
    );
    mb_check('Login-Formular ist bedienbar', $login === 'ok', (string)$login);
    mb_check('Browser ist als B angemeldet', chrome_test_wait(
        $cdp,
        '(function () { return String(location.pathname) !== "/login.php" && !!(window.Platform && Platform.user); })()',
        15,
        'Login'
    ));

    // ---------------------------------------------------------- 1. Rangliste
    echo "Rangliste & Profil-Link\n";
    $cdp->navigate($baseUrl . '/leaderboard.php?board=global', '/leaderboard.php');
    $jsIconFallback = $cdp->evaluate(
        '(function () {'
        . ' return {'
        . '   unknown: Platform.achievementIconHtml("gibt-es-nicht", 14),'
        . '   typo: Platform.achievementIconHtml("sword", 14),'
        . '   known: Platform.achievementIconHtml("target", 14)'
        . ' };'
        . '})()'
    );
    mb_check('JS-Fallback nutzt bei unbekanntem Symbolnamen die Trophäe',
        is_array($jsIconFallback)
        && str_contains((string)($jsIconFallback['unknown'] ?? ''), 'data-ach-icon="trophy"')
        && str_contains((string)($jsIconFallback['unknown'] ?? ''), 'href="#ach-sym-trophy"')
        && str_contains((string)($jsIconFallback['typo'] ?? ''), 'data-ach-icon="trophy"')
        && str_contains((string)($jsIconFallback['known'] ?? ''), 'data-ach-icon="target"')
        && str_contains((string)($jsIconFallback['known'] ?? ''), 'href="#ach-sym-target"'),
        json_encode($jsIconFallback, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 440, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    $stateA = mb_row_state($cdp, $userA['username']);
    $stateB = mb_row_state($cdp, $userB['username']);
    $stateC = mb_row_state($cdp, $userC['username']);
    $expectedHrefA1 = mb_expected_href($userA['username'], $ach1, $baseUrl);
    $expectedTitleA1 = 'Erfolg: Browser-Erfolg Eins – Beschreibung eins. · Zur Erfolgsseite von @' . $userA['username'];
    mb_check('Rangliste zeigt bei A drei Icons mit Hinweistext und Profil-Link',
        is_array($stateA)
        && ($stateA['count'] ?? 0) === 3
        && in_array($stateA['display'] ?? '', ['flex', 'inline-flex'], true)
        && !empty($stateA['visible'])
        && ($stateA['titles'][0] ?? '') === $expectedTitleA1
        && ($stateA['labels'][0] ?? '') === $expectedTitleA1
        && ($stateA['hrefs'][0] ?? '') === $expectedHrefA1
        && ($stateA['hrefs'][1] ?? '') === mb_expected_href($userA['username'], $ach2, $baseUrl)
        && ($stateA['hrefs'][2] ?? '') === mb_expected_href($userA['username'], $ach3, $baseUrl)
        && ($stateA['icons'] ?? []) === ['target', 'flask', 'trophy']
        && !empty($stateA['iconsRendered'])
        && ($stateA['nestedAnchors'] ?? 1) === 0
        && !empty($stateA['wrapperDirect'])
        && !empty($stateA['nextToName']),
        json_encode($stateA, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    mb_check('Rangliste zeigt bei B ein Icon und bei C keine Mini-Vitrine',
        is_array($stateB) && ($stateB['count'] ?? 0) === 1
        && is_array($stateC) && ($stateC['count'] ?? 0) === 0,
        json_encode([$stateB, $stateC], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    mb_check('Rangliste zeigt Namenseffekt und Titel bei A und B, bei C nichts',
        is_array($stateA)
        && ($stateA['effectClass'] ?? '') === 'name-effect-golddust'
        && ($stateA['effectText'] ?? '') === $userA['username']
        && ($stateA['effectAnimation'] ?? '') === 'name-prism'
        && str_contains((string)($stateA['effectBg'] ?? ''), 'gradient')
        && ($stateA['effectColor'] ?? '') === 'rgba(0, 0, 0, 0)'
        && ($stateA['title'] ?? '') === 'Nexus-Legende'
        && !empty($stateA['titleVisible'])
        && is_array($stateB)
        && ($stateB['effectClass'] ?? '') === 'name-effect-prism'
        && ($stateB['effectText'] ?? '') === $userB['username']
        && ($stateB['title'] ?? '') === 'Tüftler'
        && !empty($stateB['titleVisible'])
        && is_array($stateC)
        && ($stateC['effectClass'] ?? 'x') === ''
        && ($stateC['title'] ?? 'x') === '',
        json_encode([$stateA, $stateB, $stateC], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Laufende Partie im Navbar-Banner (Opponent A mit drei Icons).
    mb_check('Navbar-Banner zeigt die Mini-Vitrine des Gegners', chrome_test_wait(
        $cdp,
        '(function () { var b = document.querySelector("#platform-match-banner:not([hidden]) .mini-vitrine-item"); return !!b; })()',
        15,
        'Partie-Banner'
    ));
    $banner = $cdp->evaluate(
        '(function () {'
        . ' var banner = document.getElementById("platform-match-banner");'
        . ' if (!banner) return null;'
        . ' var items = Array.prototype.slice.call(banner.querySelectorAll(".mini-vitrine-item"));'
        . ' return {'
        . '   hidden: banner.hidden,'
        . '   text: banner.textContent.replace(/\\s+/g, " ").trim(),'
        . '   count: items.length,'
        . '   title: items.length ? items[0].getAttribute("title") : "",'
        . '   href: items.length ? items[0].getAttribute("href") : "",'
        . '   effectClass: (function () { var e = banner.querySelector("b span[class^=\\"name-effect-\\"]"); return e ? e.className : ""; })(),'
        . '   effectBg: (function () { var e = banner.querySelector("b span[class^=\\"name-effect-\\"]"); return e ? getComputedStyle(e).backgroundImage : ""; })(),'
        . '   userTitle: (function () { var t = banner.querySelector(".user-title"); return t ? t.textContent.trim() : ""; })(),'
        . '   nestedAnchors: banner.querySelectorAll("a a").length,'
        . '   wrapperDirect: (function () { var v = banner.querySelector(".mini-vitrine"); return !!v && v.children.length === items.length; })()'
        . ' };'
        . '})()'
    );
    mb_check('Banner-Icons verweisen mit Hinweistext auf das Profil von A',
        is_array($banner)
        && empty($banner['hidden'])
        && ($banner['count'] ?? 0) === 3
        && ($banner['nestedAnchors'] ?? 1) === 0
        && !empty($banner['wrapperDirect'])
        && str_contains((string)($banner['text'] ?? ''), 'gegen ' . $userA['username'])
        && str_contains((string)($banner['text'] ?? ''), 'läuft!')
        && ($banner['title'] ?? '') === $expectedTitleA1
        && ($banner['href'] ?? '') === $expectedHrefA1
        && ($banner['effectClass'] ?? '') === 'name-effect-golddust'
        && str_contains((string)($banner['effectBg'] ?? ''), 'gradient')
        && ($banner['userTitle'] ?? '') === 'Nexus-Legende',
        json_encode($banner, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // 320 px: Rangliste ohne horizontalen Überlauf, Icons sichtbar.
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    usleep(150000);
    $mobileBoard = mb_row_state($cdp, $userA['username']);
    mb_check('Rangliste bleibt bei 320 px ohne Überlauf und zeigt die Icons',
        is_array($mobileBoard)
        && (int)($mobileBoard['count'] ?? 0) === 3
        && !empty($mobileBoard['visible'])
        && (int)($mobileBoard['docWidth'] ?? 9999) <= (int)($mobileBoard['innerWidth'] ?? 0) + 1,
        json_encode($mobileBoard, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 440, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    usleep(100000);

    // Klick auf das erste Icon öffnet die Erfolgsseite beim Erfolg.
    $clicked = $cdp->evaluate(
        '(function () {'
        . ' var name = ' . json_encode($userA['username']) . ';'
        . ' var link = Array.prototype.slice.call(document.querySelectorAll(".lb-table a.name"))'
        . '   .filter(function (a) { return a.textContent.trim() === name; })[0];'
        . ' if (!link) return false;'
        . ' var icon = link.closest("tr").querySelector(".mini-vitrine-item");'
        . ' if (!icon) return false;'
        . ' icon.click(); return true;'
        . '})()'
    );
    $arrived = $clicked === true && chrome_test_wait(
        $cdp,
        '(String(location.pathname) === "/achievements.php" && location.search.indexOf("erfolg=' . $ach1 . '") !== -1'
        . ' && document.readyState === "complete" && !!document.getElementById("erfolg-' . $ach1 . '"))',
        15,
        'Erfolgsseite mit Zielkarte'
    );
    $profileState = $arrived ? $cdp->evaluate(
        '(function () {'
        . ' var target = document.getElementById("erfolg-' . $ach1 . '");'
        . ' var group = target ? target.closest("details.ach-group") : null;'
        . ' return {'
        . '   path: location.pathname,'
        . '   search: location.search,'
        . '   hash: location.hash,'
        . '   hasTarget: !!target,'
        . '   isTarget: !!(target && target.classList.contains("is-target")),'
        . '   groupOpen: !!(group && group.open),'
        . '   hasList: !!document.getElementById("achievements")'
        . ' };'
        . '})()'
    ) : null;
    mb_check('Klick auf ein Mini-Icon öffnet die Erfolgsseite bei der Zielkarte',
        is_array($profileState)
        && ($profileState['path'] ?? '') === '/achievements.php'
        && str_contains((string)($profileState['search'] ?? ''), 'u=' . rawurlencode($userA['username']))
        && str_contains((string)($profileState['search'] ?? ''), 'erfolg=' . $ach1)
        && ($profileState['hash'] ?? '') === '#erfolg-' . $ach1
        && !empty($profileState['hasTarget'])
        && !empty($profileState['isTarget'])
        && !empty($profileState['groupOpen'])
        && !empty($profileState['hasList']),
        json_encode($profileState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Profil öffnen: 1v1-Spielwahl samt Mini-Vitrine des Gegners.
    $cdp->navigate($baseUrl . '/profile.php?u=' . rawurlencode($userA['username']), '/profile.php');
    mb_check('Profil des Freundes lädt für die 1v1-Spielwahl', chrome_test_wait(
        $cdp,
        '(document.readyState === "complete" && !!document.getElementById("btn-challenge"))',
        15,
        'Profil mit Herausfordern-Knopf'
    ));
    $pickerOpened = $cdp->evaluate(
        '(function () { var b = document.getElementById("btn-challenge"); if (!b) return false; b.click(); return true; })()'
    );
    mb_check('1v1-Spielwahl öffnet sich mit der Mini-Vitrine des Gegners',
        $pickerOpened === true && chrome_test_wait(
            $cdp,
            '(document.getElementById("vs-picker") && document.getElementById("vs-picker").classList.contains("open")'
            . ' && document.querySelectorAll("#vs-picker .vs-picker-opponent .mini-vitrine-item").length >= 3)',
            15,
            '1v1-Spielwahl'
        ));
    $pickerState = $cdp->evaluate(
        '(function () {'
        . ' var overlay = document.getElementById("vs-picker");'
        . ' if (!overlay) return null;'
        . ' var wrap = overlay.querySelector("[data-vs-picker-opponent]");'
        . ' var name = overlay.querySelector("[data-vs-picker-name]");'
        . ' var mini = wrap ? wrap.querySelector(".mini-vitrine") : null;'
        . ' var items = wrap ? Array.prototype.slice.call(wrap.querySelectorAll(".mini-vitrine-item")) : [];'
        . ' var heading = document.getElementById("vs-picker-title");'
        . ' var label = document.getElementById("vs-picker-label");'
        . ' return {'
        . '   open: overlay.classList.contains("open"),'
        . '   count: items.length,'
        . '   heading: heading ? heading.textContent : "",'
        . '   labelledBy: overlay.getAttribute("aria-labelledby") || "",'
        . '   labelText: label ? label.textContent : "",'
        . '   labelAnchors: label ? label.querySelectorAll("a").length : -1,'
        . '   effectClass: name ? name.className : "",'
        . '   effectBg: name ? getComputedStyle(name).backgroundImage : "",'
        . '   effectColor: name ? getComputedStyle(name).color : "",'
        . '   userTitle: wrap && wrap.querySelector(".user-title") ? wrap.querySelector(".user-title").textContent.trim() : "",'
        . '   name: name ? name.textContent.trim() : "",'
        . '   titles: items.map(function (a) { return a.getAttribute("title") || ""; }),'
        . '   labels: items.map(function (a) { return a.getAttribute("aria-label") || ""; }),'
        . '   hrefs: items.map(function (a) { return a.getAttribute("href") || ""; }),'
        . '   nestedAnchors: overlay.querySelectorAll("a a").length,'
        . '   wrapperDirect: !!mini && mini.children.length === items.length'
        . '     && Array.prototype.every.call(mini.children, function (ch) { return ch.classList.contains("mini-vitrine-item"); }),'
        . '   nextToName: !!wrap && !!name && !!mini && name.parentNode === wrap && mini.parentNode === wrap'
        . '     && (function () { var tc = wrap.querySelector(".user-title");'
        . '       return !!tc && tc.parentNode === wrap && name.nextElementSibling === tc && tc.nextElementSibling === mini;'
        . '     })(),'
        . '   visible: items.length > 0 && items.every(function (a) {'
        . '     var r = a.getBoundingClientRect();'
        . '     return r.width > 0 && r.height > 0 && r.left >= -1 && r.right <= window.innerWidth + 1;'
        . '   })'
        . ' };'
        . '})()'
    );
    mb_check('1v1-Spielwahl zeigt drei Icons mit Hinweistext und Profil-Link beim Gegnernamen',
        is_array($pickerState)
        && !empty($pickerState['open'])
        && ($pickerState['count'] ?? 0) === 3
        && ($pickerState['labelledBy'] ?? '') === 'vs-picker-label'
        && ($pickerState['labelText'] ?? '') === '1v1 gegen ' . $userA['username']
        && ($pickerState['labelAnchors'] ?? 1) === 0
        && ($pickerState['name'] ?? '') === $userA['username']
        && ($pickerState['effectClass'] ?? '') === 'name-effect-golddust'
        && str_contains((string)($pickerState['effectBg'] ?? ''), 'gradient')
        && ($pickerState['userTitle'] ?? '') === 'Nexus-Legende'
        && str_contains((string)($pickerState['heading'] ?? ''), '1v1 gegen')
        && str_contains((string)($pickerState['heading'] ?? ''), $userA['username'])
        && ($pickerState['titles'][0] ?? '') === $expectedTitleA1
        && ($pickerState['labels'][0] ?? '') === $expectedTitleA1
        && ($pickerState['hrefs'][0] ?? '') === $expectedHrefA1
        && ($pickerState['nestedAnchors'] ?? 1) === 0
        && !empty($pickerState['wrapperDirect'])
        && !empty($pickerState['nextToName'])
        && !empty($pickerState['visible']),
        json_encode($pickerState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $pickerClosed = $cdp->evaluate(
        '(function () {'
        . ' var overlay = document.getElementById("vs-picker");'
        . ' var b = overlay && overlay.querySelector("[data-vs-picker-close]");'
        . ' if (!b) return false; b.click(); return true;'
        . '})()'
    );
    mb_check('1v1-Spielwahl lässt sich schließen',
        $pickerClosed === true && chrome_test_wait(
            $cdp,
            '(!document.getElementById("vs-picker").classList.contains("open"))',
            5,
            '1v1-Spielwahl schließen'
        ));

    // ---------------------------------------------------------- 2. Freundesliste
    echo "Freundesliste\n";
    $cdp->navigate($baseUrl . '/friends.php', '/friends.php');
    mb_check('Freundesliste lädt die Mini-Vitrine', chrome_test_wait(
        $cdp,
        '(document.querySelectorAll("#friends-list .mini-vitrine-item").length >= 3)',
        15,
        'Freundesliste'
    ));
    $friendA = mb_named_row_state($cdp, '#friends-list', 'div.flex.items-center.gap-1', $userA['username']);
    $incomingC = mb_named_row_state($cdp, '#incoming-list', 'div.flex.items-center.gap-1', $userC['username']);
    mb_check('Freund A zeigt drei Icons mit Hinweistext und Profil-Link',
        is_array($friendA)
        && ($friendA['count'] ?? 0) === 3
        && !empty($friendA['visible'])
        && ($friendA['titles'][0] ?? '') === $expectedTitleA1
        && ($friendA['hrefs'][0] ?? '') === $expectedHrefA1
        && ($friendA['icons'] ?? []) === ['target', 'flask', 'trophy']
        && !empty($friendA['iconsRendered'])
        && ($friendA['nestedAnchors'] ?? 1) === 0
        && !empty($friendA['wrapperDirect'])
        && !empty($friendA['nextToName'])
        && ($friendA['effectClass'] ?? '') === 'name-effect-golddust'
        && ($friendA['effectText'] ?? '') === $userA['username']
        && ($friendA['title'] ?? '') === 'Nexus-Legende'
        && !empty($friendA['titleVisible'])
        && str_contains((string)($friendA['text'] ?? ''), 'Lv.')
        && str_contains((string)($friendA['text'] ?? ''), 'Punkte'),
        json_encode($friendA, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    mb_check('Eingehende Anfrage von C zeigt keine Mini-Vitrine, keinen Titel und keinen Effekt',
        is_array($incomingC) && ($incomingC['count'] ?? 0) === 0
        && ($incomingC['nestedAnchors'] ?? 1) === 0
        && ($incomingC['effectClass'] ?? 'x') === ''
        && ($incomingC['title'] ?? 'x') === '',
        json_encode($incomingC, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    usleep(150000);
    $friendMobile = mb_named_row_state($cdp, '#friends-list', 'div.flex.items-center.gap-1', $userA['username']);
    mb_check('Freundesliste bleibt bei 320 px ohne Überlauf',
        is_array($friendMobile)
        && (int)($friendMobile['count'] ?? 0) === 3
        && (int)($friendMobile['docWidth'] ?? 9999) <= (int)($friendMobile['innerWidth'] ?? 0) + 1,
        json_encode($friendMobile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 440, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    usleep(100000);

    // ---------------------------------------------------------- 3. Tic-Tac-Toe 1v1
    echo "1v1 Tic-Tac-Toe\n";
    $cdp->navigate($baseUrl . '/games/tic-tac-toe/', '/games/tic-tac-toe/');
    $cdp->evaluate('(function () { var t = document.getElementById("ttt-tab-vs"); if (t) t.click(); return true; })()');
    mb_check('1v1-Lobby zeigt die Mini-Vitrine des Freundes', chrome_test_wait(
        $cdp,
        '(document.querySelectorAll(".ttt-vs-row .mini-vitrine-item").length >= 3)',
        15,
        'TTT-Lobby'
    ));
    $lobbyA = mb_named_row_state($cdp, '#ttt-vs-friends', '.ttt-vs-row', $userA['username']);
    mb_check('Lobby-Zeile zeigt drei Icons mit Hinweistext und Profil-Link',
        is_array($lobbyA)
        && ($lobbyA['count'] ?? 0) === 3
        && !empty($lobbyA['visible'])
        && ($lobbyA['titles'][0] ?? '') === $expectedTitleA1
        && ($lobbyA['hrefs'][0] ?? '') === $expectedHrefA1
        && ($lobbyA['nestedAnchors'] ?? 1) === 0
        && !empty($lobbyA['wrapperDirect'])
        && !empty($lobbyA['nextToName'])
        && ($lobbyA['effectClass'] ?? '') === 'name-effect-golddust'
        && ($lobbyA['effectText'] ?? '') === $userA['username']
        && ($lobbyA['title'] ?? '') === 'Nexus-Legende'
        && !empty($lobbyA['titleVisible'])
        && str_contains((string)($lobbyA['text'] ?? ''), 'Lv.'),
        json_encode($lobbyA, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $cdp->navigate($baseUrl . '/games/tic-tac-toe/?match=' . $matchTtt, '/games/tic-tac-toe/');
    mb_check('Partie zeigt Mini-Vitrinen in der Spielerleiste', chrome_test_wait(
        $cdp,
        '(document.querySelectorAll(".ttt-vs-player .mini-vitrine-item").length >= 4)',
        15,
        'TTT-Partie'
    ));
    $playerA = mb_named_row_state($cdp, '.ttt-vs-bar', '.ttt-vs-player', $userA['username']);
    $playerB = mb_named_row_state($cdp, '.ttt-vs-bar', '.ttt-vs-player', $userB['username']);
    mb_check('Spielerleiste zeigt A drei und B ein Icon mit Profil-Link',
        is_array($playerA) && ($playerA['count'] ?? 0) === 3
        && ($playerA['titles'][0] ?? '') === $expectedTitleA1
        && ($playerA['hrefs'][0] ?? '') === $expectedHrefA1
        && ($playerA['icons'] ?? []) === ['target', 'flask', 'trophy']
        && !empty($playerA['iconsRendered']) && !empty($playerB['iconsRendered'])
        && is_array($playerB) && ($playerB['count'] ?? 0) === 1
        && ($playerB['hrefs'][0] ?? '') === mb_expected_href($userB['username'], $ach1, $baseUrl)
        && ($playerA['effectClass'] ?? '') === 'name-effect-golddust'
        && ($playerA['title'] ?? '') === 'Nexus-Legende'
        && !empty($playerA['titleVisible'])
        && ($playerB['effectClass'] ?? '') === 'name-effect-prism'
        && ($playerB['title'] ?? '') === 'Tüftler'
        && !empty($playerB['titleVisible'])
        && ($playerA['nestedAnchors'] ?? 1) === 0 && !empty($playerA['wrapperDirect']) && !empty($playerA['nextToName'])
        && ($playerB['nestedAnchors'] ?? 1) === 0 && !empty($playerB['wrapperDirect']) && !empty($playerB['nextToName']),
        json_encode([$playerA, $playerB], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    usleep(150000);
    $tttFit = mb_bar_fit($cdp, '.ttt-vs-bar', '.ttt-vs-player');
    mb_check('Tic-Tac-Toe-Spielerleiste passt bei 320 px ohne Überlauf',
        is_array($tttFit)
        && ($tttFit['players'] ?? 0) === 2
        && ($tttFit['items'] ?? 0) === 4
        && empty($tttFit['barOverflow'])
        && !empty($tttFit['playersFit'])
        && !empty($tttFit['itemsVisible'])
        && (int)($tttFit['docWidth'] ?? 9999) <= (int)($tttFit['innerWidth'] ?? 0) + 1,
        json_encode($tttFit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 440, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);

    // A gibt auf: B bekommt den Ergebnisdialog mit Gegnername und Mini-Vitrine.
    $resignTtt = $apiA->api('POST', '/api/match.php', ['action' => 'resign', 'match_id' => $matchTtt]);
    mb_check('A gibt die Tic-Tac-Toe-Partie auf', !empty($resignTtt['ok']), json_encode($resignTtt));
    mb_check('Tic-Tac-Toe-Ergebnisdialog öffnet sich mit der Mini-Vitrine des Gegners', chrome_test_wait(
        $cdp,
        '(document.querySelectorAll(".result-hub-sub .mini-vitrine-item").length >= 3)',
        15,
        'TTT-Ergebnisdialog'
    ));
    $tttResult = $cdp->evaluate(
        '(function () {'
        . ' var hub = document.querySelector(".result-hub");'
        . ' if (!hub) return null;'
        . ' var sub = hub.querySelector(".result-hub-sub");'
        . ' var items = sub ? Array.prototype.slice.call(sub.querySelectorAll(".mini-vitrine-item")) : [];'
        . ' var mini = sub ? sub.querySelector(".mini-vitrine") : null;'
        . ' var wrap = sub ? sub.querySelector(".result-opponent") : null;'
        . ' var name = sub ? sub.querySelector(".result-opponent-name") : null;'
        . ' var desc = hub.querySelector("#result-hub-desc");'
        . ' return {'
        . '   count: items.length,'
        . '   describedBy: hub.getAttribute("aria-describedby") || "",'
        . '   descText: desc ? desc.textContent : "",'
        . '   descAnchors: desc ? desc.querySelectorAll("a").length : -1,'
        . '   titles: items.map(function (a) { return a.getAttribute("title") || ""; }),'
        . '   labels: items.map(function (a) { return a.getAttribute("aria-label") || ""; }),'
        . '   hrefs: items.map(function (a) { return a.getAttribute("href") || ""; }),'
        . '   subtitle: sub ? sub.textContent : "",'
        . '   name: name ? name.textContent.trim() : "",'
        . '   effectClass: (function () { var e = name ? name.querySelector("span[class^=\\"name-effect-\\"]") : null; return e ? e.className : ""; })(),'
        . '   effectBg: (function () { var e = name ? name.querySelector("span[class^=\\"name-effect-\\"]") : null; return e ? getComputedStyle(e).backgroundImage : ""; })(),'
        . '   userTitle: wrap && wrap.querySelector(".user-title") ? wrap.querySelector(".user-title").textContent.trim() : "",'
        . '   nestedAnchors: hub.querySelectorAll("a a").length,'
        . '   wrapperDirect: !!mini && mini.children.length === items.length'
        . '     && Array.prototype.every.call(mini.children, function (ch) { return ch.classList.contains("mini-vitrine-item"); }),'
        . '   nextToName: !!wrap && !!name && !!mini && wrap.parentNode === sub'
        . '     && name.parentNode === wrap && mini.parentNode === wrap'
        . '     && (function () { var tc = wrap.querySelector(".user-title");'
        . '       return !!tc && tc.parentNode === wrap && name.nextElementSibling === tc && tc.nextElementSibling === mini;'
        . '     })(),'
        . '   sameLine: !!name && !!mini && (function () {'
        . '     var nr = name.getBoundingClientRect(); var mr = mini.getBoundingClientRect();'
        . '     return nr.width > 0 && mr.width > 0 && nr.top < mr.bottom && mr.top < nr.bottom;'
        . '   })(),'
        . '   visible: items.length > 0 && items.every(function (a) {'
        . '     var r = a.getBoundingClientRect(); return r.width > 0 && r.height > 0;'
        . '   })'
        . ' };'
        . '})()'
    );
    mb_check('Tic-Tac-Toe-Ergebnisdialog zeigt beim Gegnernamen drei Icons mit Hinweistext und Profil-Link',
        is_array($tttResult)
        && ($tttResult['count'] ?? 0) === 3
        && ($tttResult['describedBy'] ?? '') === 'result-hub-desc'
        && ($tttResult['descText'] ?? '') === 'Freundschaftsspiel gegen ' . $userA['username'] . '.'
        && ($tttResult['descAnchors'] ?? 1) === 0
        && ($tttResult['name'] ?? '') === $userA['username']
        && ($tttResult['effectClass'] ?? '') === 'name-effect-golddust'
        && str_contains((string)($tttResult['effectBg'] ?? ''), 'gradient')
        && ($tttResult['userTitle'] ?? '') === 'Nexus-Legende'
        && str_contains((string)($tttResult['subtitle'] ?? ''), 'Freundschaftsspiel gegen ' . $userA['username'])
        && ($tttResult['titles'][0] ?? '') === $expectedTitleA1
        && ($tttResult['labels'][0] ?? '') === $expectedTitleA1
        && ($tttResult['hrefs'][0] ?? '') === $expectedHrefA1
        && ($tttResult['nestedAnchors'] ?? 1) === 0
        && !empty($tttResult['wrapperDirect'])
        && !empty($tttResult['nextToName'])
        && !empty($tttResult['sameLine'])
        && !empty($tttResult['visible']),
        json_encode($tttResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    usleep(150000);
    $tttResultFit = mb_result_fit($cdp);
    mb_check('Tic-Tac-Toe-Ergebnisdialog passt bei 320 px und zeigt die Icons',
        is_array($tttResultFit)
        && ($tttResultFit['items'] ?? 0) === 3
        && !empty($tttResultFit['hubFit'])
        && empty($tttResultFit['hubOverflow'])
        && !empty($tttResultFit['sameLine'])
        && !empty($tttResultFit['itemsVisible'])
        && (int)($tttResultFit['docWidth'] ?? 9999) <= (int)($tttResultFit['innerWidth'] ?? 0) + 1,
        json_encode($tttResultFit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 440, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    usleep(100000);

    $hubClosed = $cdp->evaluate(
        '(function () { var b = document.querySelector(".result-hub-close"); if (!b) return false; b.click(); return true; })()'
    );
    mb_check('Ergebnisdialog lässt sich schließen',
        $hubClosed === true && chrome_test_wait($cdp, '(!document.querySelector(".result-hub"))', 5, 'Ergebnisdialog schließen'));

    // ---------------------------------------------------------- 4. Schach 1v1
    echo "1v1 Schach\n";
    $cdp->navigate($baseUrl . '/games/chess/', '/games/chess/');
    $cdp->evaluate('(function () { var t = document.getElementById("chess-tab-vs"); if (t) t.click(); return true; })()');
    mb_check('Schach-Lobby zeigt die Mini-Vitrine des Freundes', chrome_test_wait(
        $cdp,
        '(document.querySelectorAll(".chess-vs-row .mini-vitrine-item").length >= 3)',
        15,
        'Schach-Lobby'
    ));
    $chessLobbyA = mb_named_row_state($cdp, '#chess-vs-friends', '.chess-vs-row', $userA['username']);
    mb_check('Schach-Lobby-Zeile zeigt drei Icons mit Hinweistext und Profil-Link',
        is_array($chessLobbyA)
        && ($chessLobbyA['count'] ?? 0) === 3
        && !empty($chessLobbyA['visible'])
        && ($chessLobbyA['titles'][0] ?? '') === $expectedTitleA1
        && ($chessLobbyA['hrefs'][0] ?? '') === $expectedHrefA1
        && ($chessLobbyA['nestedAnchors'] ?? 1) === 0
        && !empty($chessLobbyA['wrapperDirect'])
        && !empty($chessLobbyA['nextToName'])
        && ($chessLobbyA['effectClass'] ?? '') === 'name-effect-golddust'
        && ($chessLobbyA['effectText'] ?? '') === $userA['username']
        && ($chessLobbyA['title'] ?? '') === 'Nexus-Legende'
        && !empty($chessLobbyA['titleVisible'])
        && str_contains((string)($chessLobbyA['text'] ?? ''), 'Elo'),
        json_encode($chessLobbyA, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $sendChess = $apiA->api('POST', '/api/invites.php', [
        'action' => 'send',
        'user_id' => $bId,
        'game_key' => 'chess',
        'rated' => false,
        'time_control' => ['base_seconds' => 300, 'increment_seconds' => 3],
    ]);
    $listB = $apiB->api('GET', '/api/invites.php?action=list');
    $invChess = null;
    foreach (($listB['incoming'] ?? []) as $inv) {
        if (($inv['game_key'] ?? '') === 'chess') { $invChess = $inv; break; }
    }
    $acceptChess = $apiB->api('POST', '/api/invites.php', [
        'action' => 'accept',
        'invitation_id' => (int)($invChess['invitation_id'] ?? 0),
    ]);
    $matchChess = (int)($acceptChess['match_id'] ?? 0);
    if ($matchChess <= 0) {
        throw new RuntimeException('Schach-Partie konnte nicht angelegt werden: ' . json_encode([$sendChess, $listB, $acceptChess]));
    }
    $roomChess = (int)db_val('SELECT room_id FROM multiplayer_matches WHERE id = ?', [$matchChess]);
    if ($roomChess > 0) $roomIds[] = $roomChess;

    $cdp->navigate($baseUrl . '/games/chess/?match=' . $matchChess, '/games/chess/');
    mb_check('Schach-Partie zeigt Mini-Vitrinen in der Spielerleiste', chrome_test_wait(
        $cdp,
        '(document.querySelectorAll(".chess-vs-player .mini-vitrine-item").length >= 4)',
        20,
        'Schach-Partie'
    ));
    $chessPlayerA = mb_named_row_state($cdp, '.chess-vs-bar', '.chess-vs-player', $userA['username']);
    $chessPlayerB = mb_named_row_state($cdp, '.chess-vs-bar', '.chess-vs-player', $userB['username']);
    mb_check('Schach-Spielerleiste zeigt A drei und B ein Icon mit Profil-Link',
        is_array($chessPlayerA) && ($chessPlayerA['count'] ?? 0) === 3
        && ($chessPlayerA['titles'][0] ?? '') === $expectedTitleA1
        && ($chessPlayerA['hrefs'][0] ?? '') === $expectedHrefA1
        && is_array($chessPlayerB) && ($chessPlayerB['count'] ?? 0) === 1
        && ($chessPlayerB['hrefs'][0] ?? '') === mb_expected_href($userB['username'], $ach1, $baseUrl)
        && ($chessPlayerA['effectClass'] ?? '') === 'name-effect-golddust'
        && ($chessPlayerA['title'] ?? '') === 'Nexus-Legende'
        && !empty($chessPlayerA['titleVisible'])
        && ($chessPlayerB['effectClass'] ?? '') === 'name-effect-prism'
        && ($chessPlayerB['title'] ?? '') === 'Tüftler'
        && !empty($chessPlayerB['titleVisible'])
        && ($chessPlayerA['nestedAnchors'] ?? 1) === 0 && !empty($chessPlayerA['wrapperDirect']) && !empty($chessPlayerA['nextToName'])
        && ($chessPlayerB['nestedAnchors'] ?? 1) === 0 && !empty($chessPlayerB['wrapperDirect']) && !empty($chessPlayerB['nextToName']),
        json_encode([$chessPlayerA, $chessPlayerB], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    usleep(150000);
    $chessFit = mb_bar_fit($cdp, '.chess-vs-bar', '.chess-vs-player');
    mb_check('Schach-Spielerleiste passt bei 320 px ohne Überlauf',
        is_array($chessFit)
        && ($chessFit['players'] ?? 0) === 2
        && ($chessFit['items'] ?? 0) === 4
        && empty($chessFit['barOverflow'])
        && !empty($chessFit['playersFit'])
        && !empty($chessFit['itemsVisible'])
        && (int)($chessFit['docWidth'] ?? 9999) <= (int)($chessFit['innerWidth'] ?? 0) + 1,
        json_encode($chessFit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 440, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    usleep(100000);

    // A gibt auf: B bekommt den Schach-Ergebnisdialog mit Gegner-Kennzahl.
    $resignChess = $apiA->api('POST', '/api/match.php', ['action' => 'resign', 'match_id' => $matchChess]);
    mb_check('A gibt die Schach-Partie auf', !empty($resignChess['ok']), json_encode($resignChess));
    mb_check('Schach-Ergebnisdialog öffnet sich mit der Mini-Vitrine beim Gegnernamen', chrome_test_wait(
        $cdp,
        '(document.querySelectorAll(".result-hub-stat .mini-vitrine-item").length >= 3)',
        20,
        'Schach-Ergebnisdialog'
    ));
    $chessResult = $cdp->evaluate(
        '(function () {'
        . ' var hub = document.querySelector(".result-hub");'
        . ' if (!hub) return null;'
        . ' var box = Array.prototype.slice.call(hub.querySelectorAll(".result-hub-stat"))'
        . '   .filter(function (b) { return b.querySelector(".mini-vitrine-item"); })[0];'
        . ' if (!box) return null;'
        . ' var items = Array.prototype.slice.call(box.querySelectorAll(".mini-vitrine-item"));'
        . ' var mini = box.querySelector(".mini-vitrine");'
        . ' var name = box.querySelector(".result-opponent-name");'
        . ' var wrap = box.querySelector(".result-opponent");'
        . ' var value = box.children[0];'
        . ' var label = box.children[1];'
        . ' return {'
        . '   count: items.length,'
        . '   titles: items.map(function (a) { return a.getAttribute("title") || ""; }),'
        . '   labels: items.map(function (a) { return a.getAttribute("aria-label") || ""; }),'
        . '   hrefs: items.map(function (a) { return a.getAttribute("href") || ""; }),'
        . '   valueText: value ? value.textContent : "",'
        . '   label: label ? label.textContent.trim() : "",'
        . '   name: name ? name.textContent.trim() : "",'
        . '   effectClass: (function () { var e = name ? name.querySelector("span[class^=\\"name-effect-\\"]") : null; return e ? e.className : ""; })(),'
        . '   effectBg: (function () { var e = name ? name.querySelector("span[class^=\\"name-effect-\\"]") : null; return e ? getComputedStyle(e).backgroundImage : ""; })(),'
        . '   userTitle: wrap && wrap.querySelector(".user-title") ? wrap.querySelector(".user-title").textContent.trim() : "",'
        . '   labelDisplay: label ? getComputedStyle(label).display : "",'
        . '   nameDisplay: name ? getComputedStyle(name).display : "",'
        . '   vitrineDisplay: mini ? getComputedStyle(mini).display : "",'
        . '   nestedAnchors: hub.querySelectorAll("a a").length,'
        . '   wrapperDirect: !!mini && mini.children.length === items.length'
        . '     && Array.prototype.every.call(mini.children, function (ch) { return ch.classList.contains("mini-vitrine-item"); }),'
        . '   nextToName: !!wrap && wrap.parentNode === value && !!name && name.parentNode === wrap'
        . '     && !!mini && mini.parentNode === wrap'
        . '     && (function () { var tc = wrap.querySelector(".user-title");'
        . '       return !!tc && tc.parentNode === wrap && name.nextElementSibling === tc && tc.nextElementSibling === mini;'
        . '     })(),'
        . '   sameLine: !!name && !!mini && (function () {'
        . '     var nr = name.getBoundingClientRect(); var mr = mini.getBoundingClientRect();'
        . '     return nr.width > 0 && mr.width > 0 && nr.top < mr.bottom && mr.top < nr.bottom;'
        . '   })(),'
        . '   visible: items.length > 0 && items.every(function (a) {'
        . '     var r = a.getBoundingClientRect(); return r.width > 0 && r.height > 0;'
        . '   })'
        . ' };'
        . '})()'
    );
    mb_check('Schach-Ergebnisdialog zeigt beim Gegnernamen drei Icons mit Hinweistext und Profil-Link',
        is_array($chessResult)
        && ($chessResult['count'] ?? 0) === 3
        && ($chessResult['label'] ?? '') === 'Gegner'
        && ($chessResult['name'] ?? '') === $userA['username']
        && ($chessResult['effectClass'] ?? '') === 'name-effect-golddust'
        && str_contains((string)($chessResult['effectBg'] ?? ''), 'gradient')
        && ($chessResult['userTitle'] ?? '') === 'Nexus-Legende'
        && str_contains((string)($chessResult['valueText'] ?? ''), $userA['username'])
        && ($chessResult['titles'][0] ?? '') === $expectedTitleA1
        && ($chessResult['labels'][0] ?? '') === $expectedTitleA1
        && ($chessResult['hrefs'][0] ?? '') === $expectedHrefA1
        && ($chessResult['nestedAnchors'] ?? 1) === 0
        && !empty($chessResult['wrapperDirect'])
        && !empty($chessResult['nextToName'])
        && !empty($chessResult['sameLine'])
        && !empty($chessResult['visible'])
        && ($chessResult['labelDisplay'] ?? '') === 'block'
        && in_array($chessResult['nameDisplay'] ?? '', ['block', 'inline'], true)
        && in_array($chessResult['vitrineDisplay'] ?? '', ['flex', 'inline-flex'], true),
        json_encode($chessResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    usleep(150000);
    $chessResultFit = mb_result_fit($cdp);
    mb_check('Schach-Ergebnisdialog passt bei 320 px und zeigt die Icons',
        is_array($chessResultFit)
        && ($chessResultFit['items'] ?? 0) === 3
        && !empty($chessResultFit['hubFit'])
        && empty($chessResultFit['hubOverflow'])
        && !empty($chessResultFit['sameLine'])
        && !empty($chessResultFit['itemsVisible'])
        && (int)($chessResultFit['docWidth'] ?? 9999) <= (int)($chessResultFit['innerWidth'] ?? 0) + 1,
        json_encode($chessResultFit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // ---------------------------------------------------------- 5. Vitrine-Sichtbarkeit
    echo "Vitrine-Sichtbarkeit\n";
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 440, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    $cdp->navigate($baseUrl . '/settings.php', '/settings.php');
    mb_check('Einstellungen laden den Schalter „Vitrine nur für Freunde“', chrome_test_wait(
        $cdp,
        '(function () { var c = document.getElementById("vitrine-sichtbarkeit"); return document.readyState === "complete" && !!c && !!c.querySelector("form"); })()',
        15,
        'Vitrine-Sichtbarkeit'
    ));
    $toggleState = $cdp->evaluate(
        '(function () {'
        . ' var card = document.getElementById("vitrine-sichtbarkeit");'
        . ' var form = card ? card.querySelector("form") : null;'
        . ' var box = form ? form.querySelector("input[type=checkbox][name=showcase_visibility][value=friends]") : null;'
        . ' var label = box ? box.closest("label") : null;'
        . ' var action = form ? form.querySelector("input[name=action]") : null;'
        . ' var button = form ? form.querySelector("button[type=submit]") : null;'
        . ' var inventory = document.getElementById("inventar-sichtbarkeit");'
        . ' return {'
        . '   heading: card && card.querySelector("h2") ? card.querySelector("h2").textContent.trim() : "",'
        . '   form: !!form,'
        . '   action: action ? action.value : "",'
        . '   checked: !!(box && box.checked),'
        . '   label: label ? label.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   button: button ? button.textContent.replace(/\\s+/g, " ").trim() : "",'
        . '   inventoryPresent: !!inventory,'
        . '   inventoryChecked: !!(inventory && inventory.querySelector("input[name=inventory_visibility][value=friends]:checked"))'
        . ' };'
        . '})()'
    );
    mb_check('Eigene Karte zeigt den ungesetzten Schalter getrennt vom Inventar',
        is_array($toggleState)
        && ($toggleState['heading'] ?? '') === 'Vitrine-Sichtbarkeit'
        && !empty($toggleState['form'])
        && ($toggleState['action'] ?? '') === 'showcase_visibility'
        && empty($toggleState['checked'])
        && str_contains((string)($toggleState['label'] ?? ''), 'Vitrine nur für Freunde')
        && str_contains((string)($toggleState['label'] ?? ''), 'Nur bestätigte Freunde sehen')
        && ($toggleState['button'] ?? '') === 'Vitrine-Sichtbarkeit speichern'
        && !empty($toggleState['inventoryPresent'])
        && empty($toggleState['inventoryChecked']),
        json_encode($toggleState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $toggleOn = $cdp->evaluate(
        '(function () {'
        . ' var card = document.getElementById("vitrine-sichtbarkeit");'
        . ' var box = card && card.querySelector("input[name=showcase_visibility][value=friends]");'
        . ' if (!box || !box.form || box.checked) return false;'
        . ' box.click(); box.form.submit(); return true;'
        . '})()'
    );
    mb_check('Schalter einschalten speichert „nur für Freunde“ und zeigt die Meldung',
        $toggleOn === true && chrome_test_wait(
            $cdp,
            '(function () {'
            . ' var b = document.querySelector("input[name=showcase_visibility][value=friends]");'
            . ' return document.readyState === "complete" && String(location.pathname) === "/settings.php"'
            . '   && document.body.textContent.indexOf("Deine Vitrine ist jetzt nur für Freunde sichtbar.") !== -1'
            . '   && !!(b && b.checked);'
            . '})()',
            15,
            'Vitrine nur für Freunde speichern'
        ));
    mb_check('Datenbank steht nach dem Einschalten auf friends, das Inventar bleibt unverändert',
        (string)db_val('SELECT showcase_visibility FROM users WHERE id = ?', [$bId]) === 'friends'
        && (string)db_val('SELECT inventory_visibility FROM users WHERE id = ?', [$bId]) === 'all');

    // Editor-Vorschau: klarer Hinweis bei „Vitrine nur für Freunde“.
    $cdp->navigate($baseUrl . '/profile.php?edit=1&tab=vitrine', '/profile.php');
    mb_check('Editor-Vorschau zeigt den Hinweis für Gäste und Nicht-Freunde', chrome_test_wait(
        $cdp,
        '(function () { var root = document.getElementById("profile-preview"); return document.readyState === "complete" && !!root && !!root.querySelector("[data-preview-visibility-note]"); })()',
        15,
        'Vorschau-Hinweis'
    ));
    $previewNoteState = $cdp->evaluate(
        '(function () {'
        . ' var root = document.getElementById("profile-preview");'
        . ' if (!root) return null;'
        . ' var note = root.querySelector("[data-preview-visibility-note]");'
        . ' var view = root.querySelector("[data-preview-view]");'
        . ' if (!note || !view) return null;'
        . ' var r = note.getBoundingClientRect();'
        . ' var cs = getComputedStyle(note);'
        . ' return {'
        . '   text: note.textContent.replace(/\\s+/g, " ").trim(),'
        . '   role: note.getAttribute("role") || "",'
        . '   inRoot: root.contains(note),'
        . '   outsideView: !view.contains(note),'
        . '   hiddenAncestor: !!note.closest("[aria-hidden=true]"),'
        . '   beforeView: !!(note.compareDocumentPosition(view) & Node.DOCUMENT_POSITION_FOLLOWING),'
        . '   display: cs.display,'
        . '   visible: r.width > 0 && r.height > 0 && r.left >= -1 && r.right <= window.innerWidth + 1,'
        . '   trophyCount: view.querySelectorAll(".pe-pv-trophy").length,'
        . '   docWidth: document.documentElement.scrollWidth,'
        . '   innerWidth: window.innerWidth'
        . ' };'
        . '})()'
    );
    mb_check('Vorschau-Hinweis nennt „Vitrine nur für Freunde“ und bleibt für Screenreader lesbar',
        is_array($previewNoteState)
        && ($previewNoteState['role'] ?? '') === 'note'
        && str_contains((string)($previewNoteState['text'] ?? ''), 'Vitrine nur für Freunde:')
        && str_contains((string)($previewNoteState['text'] ?? ''), 'Gäste und Nicht-Freunde sehen deine Trophäen-Vitrine nicht.')
        && !empty($previewNoteState['inRoot'])
        && !empty($previewNoteState['outsideView'])
        && empty($previewNoteState['hiddenAncestor'])
        && !empty($previewNoteState['beforeView'])
        && ($previewNoteState['display'] ?? '') === 'flex'
        && !empty($previewNoteState['visible'])
        && ($previewNoteState['trophyCount'] ?? 0) >= 1,
        json_encode($previewNoteState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 320, 'height' => 800, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    usleep(150000);
    $smallNoteState = $cdp->evaluate(
        '(function () {'
        . ' var note = document.querySelector("#profile-preview [data-preview-visibility-note]");'
        . ' if (!note) return null;'
        . ' var r = note.getBoundingClientRect();'
        . ' return {'
        . '   display: getComputedStyle(note).display,'
        . '   inBounds: r.left >= -1 && r.right <= window.innerWidth + 1 && r.width > 0 && r.height > 0,'
        . '   docWidth: document.documentElement.scrollWidth,'
        . '   innerWidth: window.innerWidth'
        . ' };'
        . '})()'
    );
    mb_check('Vorschau-Hinweis bleibt bei 320 px sichtbar und ohne Überlauf',
        is_array($smallNoteState)
        && ($smallNoteState['display'] ?? '') === 'flex'
        && !empty($smallNoteState['inBounds'])
        && (int)($smallNoteState['docWidth'] ?? 9999) <= (int)($smallNoteState['innerWidth'] ?? 0) + 1,
        json_encode($smallNoteState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->call('Emulation.setDeviceMetricsOverride', [
        'width' => 440, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false,
    ]);
    $cdp->navigate($baseUrl . '/settings.php', '/settings.php');
    chrome_test_wait($cdp, '(function () { return document.readyState === "complete" && !!document.querySelector("input[name=showcase_visibility][value=friends]"); })()', 15, 'Einstellungen nach Vorschau');

    $toggleOff = $cdp->evaluate(
        '(function () {'
        . ' var card = document.getElementById("vitrine-sichtbarkeit");'
        . ' var box = card && card.querySelector("input[name=showcase_visibility][value=friends]");'
        . ' if (!box || !box.form || !box.checked) return false;'
        . ' box.click(); box.form.submit(); return true;'
        . '})()'
    );
    mb_check('Schalter ausschalten speichert „für alle Besucher“ und zeigt die Meldung',
        $toggleOff === true && chrome_test_wait(
            $cdp,
            '(function () {'
            . ' var b = document.querySelector("input[name=showcase_visibility][value=friends]");'
            . ' return document.readyState === "complete" && String(location.pathname) === "/settings.php"'
            . '   && document.body.textContent.indexOf("Deine Vitrine ist jetzt für alle Besucher sichtbar.") !== -1'
            . '   && !!(b && !b.checked);'
            . '})()',
            15,
            'Vitrine für alle speichern'
        ));
    mb_check('Datenbank steht nach dem Ausschalten wieder auf all',
        (string)db_val('SELECT showcase_visibility FROM users WHERE id = ?', [$bId]) === 'all');

    // A stellt die Vitrine auf Freunde; Gast ohne Anmeldung sieht sie nicht.
    dbq('UPDATE users SET showcase_visibility = "friends" WHERE id = ?', [$aId]);
    $cdp->call('Network.clearBrowserCookies');
    $cdp->navigate($baseUrl . '/leaderboard.php?board=global', '/leaderboard.php');
    $guestBoardState = $cdp->evaluate(
        '(function () {'
        . ' function count(name) {'
        . '   var link = Array.prototype.slice.call(document.querySelectorAll(".lb-table a.name"))'
        . '     .filter(function (a) { return a.textContent.trim() === name; })[0];'
        . '   if (!link) return -1;'
        . '   var row = link.closest("tr");'
        . '   return row ? row.querySelectorAll(".mini-vitrine-item").length : -1;'
        . ' }'
        . ' return {'
        . '   a: count(' . json_encode($userA['username']) . '),'
        . '   b: count(' . json_encode($userB['username']) . '),'
        . '   guest: !(window.Platform && Platform.user)'
        . ' };'
        . '})()'
    );
    mb_check('Gast sieht bei Freunde-Vitrine nur die Mini-Vitrine von B',
        is_array($guestBoardState)
        && !empty($guestBoardState['guest'])
        && ($guestBoardState['a'] ?? -1) === 0
        && ($guestBoardState['b'] ?? -1) === 1,
        json_encode($guestBoardState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->navigate($baseUrl . '/profile.php?u=' . rawurlencode($userA['username']), '/profile.php');
    $guestProfileState = $cdp->evaluate(
        '(function () {'
        . ' var achCard = document.getElementById("achievements");'
        . ' return {'
        . '   trophies: document.querySelectorAll(".profile-trophies").length,'
        . '   tiles: document.querySelectorAll(".trophy-tile").length,'
        . '   achievements: !!achCard,'
        . '   compactCard: !!(achCard && achCard.classList.contains("ach-profile-card")),'
        . '   linkText: document.body.textContent.indexOf("Alle Erfolge ansehen") !== -1'
        . ' };'
        . '})()'
    );
    mb_check('Gast sieht die Profil-Vitrine von A nicht, die kompakte Erfolgskarte bleibt sichtbar',
        is_array($guestProfileState)
        && ($guestProfileState['trophies'] ?? -1) === 0
        && ($guestProfileState['tiles'] ?? -1) === 0
        && !empty($guestProfileState['achievements'])
        && !empty($guestProfileState['compactCard'])
        && !empty($guestProfileState['linkText']),
        json_encode($guestProfileState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cdp->navigate($baseUrl . '/achievements.php?u=' . rawurlencode($userA['username']), '/achievements.php');
    $guestPageState = $cdp->evaluate(
        '(function () {'
        . ' return {'
        . '   page: !!document.getElementById("achievements"),'
        . '   card: !!document.getElementById("erfolg-' . $ach1 . '"),'
        . '   successText: document.body.textContent.indexOf("Browser-Erfolg Eins") !== -1'
        . ' };'
        . '})()'
    );
    mb_check('Gast sieht auf der Erfolgsseite weiterhin die Erfolge von A',
        is_array($guestPageState)
        && !empty($guestPageState['page'])
        && !empty($guestPageState['card'])
        && !empty($guestPageState['successText']),
        json_encode($guestPageState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
} catch (Throwable $e) {
    mb_check('Mini-Vitrine-Browser-Test ohne Ausnahme', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    mb_cleanup();
}

echo "\n";
echo $failures === 0
    ? "Mini-Vitrine (Browser): alle {$checks} Prüfungen bestanden.\n"
    : "Mini-Vitrine (Browser): {$failures} von {$checks} Prüfungen fehlgeschlagen.\n";
exit($failures === 0 ? 0 : 1);
