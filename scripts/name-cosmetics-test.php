<?php
/**
 * Titel und Namenseffekt außerhalb des Profils
 * ============================================================================
 * Prüft Helfer, Styles, APIs und ausgelieferte Seiten:
 *   - Gebündeltes Laden für mehrere Spieler: nur ausgerüstete Artikel aus dem
 *     Katalog, passender Slot und gültige Effektklasse; fremde Slots,
 *     unbekannte Schlüssel und Spieler ohne Ausrüstung fehlen.
 *   - HTML-Helfer: Escaping, Klassen-Whitelist, Titel-Chip und Zeilen-Anhängen
 *     (auch mit `user_id` für die Tagesrangliste).
 *   - Globale Styles: alle Namenseffekte stehen in style.css (nicht nur in
 *     cosmetics.css), der Titel-Chip ist dort gestaltet und der Ruhige Modus
 *     setzt Effekte auf klaren Text.
 *   - Ranglisten (Global, 7 Tage, Pro Spiel, Freunde), Startseite,
 *     Tagesrangliste und Erfolgs-Freundesvergleich zeigen Titel und
 *     Namenseffekt am Namen; Spieler ohne Ausrüstung bleiben schlicht.
 *   - Freundes-API (Liste, Suche), Einladungs-API (Liste, Poll, Spielwahl)
 *     und Partie-API (Spieler X/O) liefern title und name_effect.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/name-cosmetics-test.php [URL]
 *
 * Es werden nur Wegwerfkonten angelegt und am Ende wieder gelöscht.
 */

declare(strict_types=1);

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
test_guard('scripts/name-cosmetics-test.php');

if (!function_exists('curl_init')) {
    fwrite(STDERR, "PHP-Erweiterung curl fehlt.\n");
    exit(2);
}

const NAME_TEST_PASSWORD = 'NameCosmetics123!';

$checks = 0;
$failures = 0;

function nc_check(string $label, bool $ok, string $detail = ''): void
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

/** HTTP-Client mit eigenem Cookie-Jar und CSRF-Token. */
final class NameCosmeticsClient
{
    public string $csrf = '';
    private string $base;
    private string $jar;

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nx_name_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    /** @return array{code:int,body:string,location:string} */
    public function request(string $method, string $path, $body = null, bool $json = false, bool $follow = true): array
    {
        $ch = curl_init($this->base . $path);
        $headers = ['X-Requested-With: fetch'];
        if ($this->csrf !== '') $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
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
            'code'     => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'body'     => is_string($raw) ? $raw : '',
            'location' => (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL),
        ];
        curl_close($ch);
        return $res;
    }

    public function get(string $path, bool $follow = true): array
    {
        return $this->request('GET', $path, null, false, $follow);
    }

    public function api(string $method, string $path, ?array $payload = null): array
    {
        $res = $this->request($method, $path, $payload, $payload !== null);
        $json = json_decode($res['body'], true);
        return is_array($json) ? $json : ['ok' => false, 'error' => 'HTTP ' . $res['code']];
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->get('/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) return false;
        $this->request('POST', '/login.php', [
            'csrf_token' => $m[1],
            'identity'   => $identity,
            'password'   => $password,
            'redirect'   => '',
        ]);
        $profile = $this->get('/profile.php');
        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $profile['body'], $mm)) {
            $this->csrf = $mm[1];
            return true;
        }
        return false;
    }
}

/** Wegwerfkonto anlegen. @return array{id:int,username:string} */
function nc_user(string $tag, string $suffix): array
{
    $username = 'nc_' . $tag . '_' . $suffix;
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(NAME_TEST_PASSWORD, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO user_stats (user_id, total_points, total_xp, level, games_played, wins) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, 0, 0, 1, 0, 0]
    );
    return ['id' => $id, 'username' => $username];
}

/** Artikel freischalten und in seinem Katalog-Slot ausrüsten. */
function nc_equip(int $userId, string $itemKey): void
{
    dbq(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
         VALUES (?, ?, "cosmetic", 0, NOW())',
        [$userId, $itemKey]
    );
    $item = store_static_item($itemKey);
    $slot = (string)($item['slot'] ?? '');
    if ($slot === '') return;
    dbq(
        'INSERT INTO user_cosmetic_equipment (user_id, slot, item_key) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE item_key = VALUES(item_key)',
        [$userId, $slot, $itemKey]
    );
    store_clear_cache();
}

/** Tabellenzeile eines Spielers anhand seines Profil-Links. */
function nc_row(string $html, string $username): string
{
    $needle = 'profile.php?u=' . rawurlencode($username) . '"';
    $pos = strpos($html, $needle);
    if ($pos === false) return '';
    $start = strrpos(substr($html, 0, $pos), '<tr');
    $end = strpos($html, '</tr>', $pos);
    if ($start === false || $end === false) return '';
    return substr($html, $start, $end - $start + 5);
}

/** Ausschnitt eines Elements um einen Suchtext (z. B. Listeneintrag). */
function nc_chunk(string $html, string $needle, string $open, string $close): string
{
    $pos = strpos($html, $needle);
    if ($pos === false) return '';
    $start = strrpos(substr($html, 0, $pos), $open);
    $end = strpos($html, $close, $pos);
    if ($start === false || $end === false) return '';
    return substr($html, $start, $end - $start + strlen($close));
}

/** Ein Spieler-Objekt in einer API-Liste finden. */
function nc_find_user(array $users, int $id): ?array
{
    foreach ($users as $u) {
        if ((int)($u['id'] ?? 0) === $id) return $u;
    }
    return null;
}

$createdUserIds = [];
$roomIds = [];

function nc_cleanup(): void
{
    global $createdUserIds, $roomIds;
    foreach ($roomIds as $roomId) {
        try {
            dbq('DELETE FROM game_rooms WHERE id = ?', [(int)$roomId]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Aufräumen Raum fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
    }
    $roomIds = [];
    foreach ($createdUserIds as $id) {
        try {
            dbq('DELETE FROM users WHERE id = ?', [(int)$id]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Aufräumen Konto fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
    }
    $createdUserIds = [];
}

register_shutdown_function('nc_cleanup');

$probe = @file_get_contents($baseUrl . '/login.php', false, stream_context_create([
    'http' => ['timeout' => 5, 'ignore_errors' => true],
]));
if ($probe === false) {
    fwrite(STDERR, "Server nicht erreichbar: {$baseUrl}\nStarte ihn zuerst, z. B.:\n  NEXUS_BASE_URL={$baseUrl} php -d extension=pdo_mysql -S 127.0.0.1:8080 -t .\n");
    exit(2);
}

try {
    // ---------------------------------------------------------- Testdaten
    $suffix = bin2hex(random_bytes(4));
    $userA = nc_user('a', $suffix);
    $userB = nc_user('b', $suffix);
    $userC = nc_user('c', $suffix);
    $aId = $userA['id'];
    $bId = $userB['id'];
    $cId = $userC['id'];
    $createdUserIds = [$aId, $bId, $cId];

    // A: Titel „Nexus-Legende“ + Effekt „Goldstaub“ (aus style.css).
    // B: Titel „Tüftler“ + Effekt „Prisma“. C: nichts.
    nc_equip($aId, 'title_legend');
    nc_equip($aId, 'effect_golddust');
    nc_equip($bId, 'title_tinkerer');
    nc_equip($bId, 'effect_prism');

    // ---------------------------------------------------------- 1. Helfer
    echo "Helfer\n";
    $map = store_name_cosmetics_for_users([$aId, $bId, $cId, $aId, 0, -5]);
    nc_check('Gebündeltes Laden liefert nur Spieler mit gültiger Ausrüstung',
        ($map[$aId]['title'] ?? '') === 'Nexus-Legende'
        && ($map[$aId]['name_effect'] ?? '') === 'name-effect-golddust'
        && ($map[$bId]['title'] ?? '') === 'Tüftler'
        && ($map[$bId]['name_effect'] ?? '') === 'name-effect-prism'
        && !isset($map[$cId])
        && !isset($map[0]),
        json_encode($map));

    // Fremde Slots und unbekannte Schlüssel dürfen nichts liefern.
    dbq(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
         VALUES (?, "effect_prism", "cosmetic", 0, NOW()), (?, "title_legend", "cosmetic", 0, NOW())',
        [$cId, $cId]
    );
    dbq(
        'INSERT INTO user_cosmetic_equipment (user_id, slot, item_key) VALUES (?, "title", "effect_prism")
         ON DUPLICATE KEY UPDATE item_key = VALUES(item_key)',
        [$cId]
    );
    dbq(
        'INSERT INTO user_cosmetic_equipment (user_id, slot, item_key) VALUES (?, "name_effect", "title_legend")
         ON DUPLICATE KEY UPDATE item_key = VALUES(item_key)',
        [$cId]
    );
    $badMap = store_name_cosmetics_for_users([$cId]);
    dbq('DELETE FROM user_cosmetic_equipment WHERE user_id = ?', [$cId]);
    $unknownMap = store_name_cosmetics_for_users([$cId]);
    nc_check('Fremde Slots und unbekannte Artikel bleiben ohne Anzeige',
        $badMap === [] && $unknownMap === [],
        json_encode([$badMap, $unknownMap]));

    // Teilausrüstung: nur Titel bzw. nur Effekt.
    nc_equip($cId, 'title_legend');
    $onlyTitle = store_name_cosmetics_for_users([$cId]);
    dbq('DELETE FROM user_cosmetic_equipment WHERE user_id = ?', [$cId]);
    nc_equip($cId, 'effect_prism');
    $onlyEffect = store_name_cosmetics_for_users([$cId]);
    dbq('DELETE FROM user_cosmetic_equipment WHERE user_id = ?', [$cId]);
    nc_check('Nur Titel oder nur Effekt wird einzeln geliefert',
        ($onlyTitle[$cId]['title'] ?? '') === 'Nexus-Legende'
        && ($onlyTitle[$cId]['name_effect'] ?? 'x') === ''
        && ($onlyEffect[$cId]['title'] ?? 'x') === ''
        && ($onlyEffect[$cId]['name_effect'] ?? '') === 'name-effect-prism',
        json_encode([$onlyTitle, $onlyEffect]));

    $htmlName = store_user_name_html(['username' => '<b>X</b>', 'name_effect' => 'name-effect-prism']);
    $htmlEvil = store_user_name_html(['username' => 'Ada', 'name_effect' => 'name-effect-prism" onclick="x']);
    $htmlPlain = store_user_name_html(['username' => 'Ada', 'name_effect' => '']);
    $htmlTitle = store_user_title_html(['title' => 'A & <B>']);
    $htmlNoTitle = store_user_title_html([]);
    $effectClass = store_name_effect_class(['name_effect' => 'name-effect-golddust']);
    $badClass = store_name_effect_class(['name_effect' => 'theme-cosmos']);
    nc_check('HTML-Helfer escapen und lassen nur gültige Effektklassen zu',
        $htmlName === '<span class="name-effect-prism">&lt;b&gt;X&lt;/b&gt;</span>'
        && $htmlEvil === 'Ada'
        && $htmlPlain === 'Ada'
        && $htmlTitle === '<span class="user-title">A &amp; &lt;B&gt;</span>'
        && $htmlNoTitle === ''
        && $effectClass === 'name-effect-golddust'
        && $badClass === '',
        json_encode([$htmlName, $htmlEvil, $htmlTitle, $effectClass, $badClass]));

    $attachRows = [
        ['id' => $aId, 'username' => $userA['username']],
        ['id' => $cId, 'username' => $userC['username']],
    ];
    store_attach_name_cosmetics($attachRows);
    $dailyRows = [['user_id' => $bId]];
    store_attach_name_cosmetics($dailyRows, 'user_id');
    nc_check('Zeilen-Anhängen ergänzt title und name_effect für id und user_id',
        ($attachRows[0]['title'] ?? '') === 'Nexus-Legende'
        && ($attachRows[0]['name_effect'] ?? '') === 'name-effect-golddust'
        && ($attachRows[1]['title'] ?? 'x') === ''
        && ($attachRows[1]['name_effect'] ?? 'x') === ''
        && ($dailyRows[0]['title'] ?? '') === 'Tüftler'
        && ($dailyRows[0]['name_effect'] ?? '') === 'name-effect-prism');

    // ---------------------------------------------------------- 2. Globale Styles
    echo "Styles\n";
    $styleCss = (string)file_get_contents(APP_ROOT . '/assets/css/style.css');
    $allEffectsInStyle = true;
    $missingEffects = [];
    foreach (store_global_cosmetic_catalog() as $key => $item) {
        if (($item['slot'] ?? '') !== 'name_effect') continue;
        $cls = (string)($item['css_class'] ?? '');
        if ($cls === '' || !str_contains($styleCss, '.' . $cls . ' {')) {
            $allEffectsInStyle = false;
            $missingEffects[] = (string)$key;
        }
    }
    nc_check('Alle Namenseffekte stehen global in style.css', $allEffectsInStyle, implode(', ', $missingEffects));
    nc_check('Titel-Chip ist in style.css gestaltet',
        str_contains($styleCss, '.user-title {')
        && preg_match('/\.user-title\s*\{[^}]*text-overflow:\s*ellipsis/s', $styleCss) === 1);
    nc_check('Ruhiger Modus setzt Namenseffekte auf klaren Text',
        preg_match('/html\.calm-mode\s+\[class\*="name-effect-"\]\s*\{[^}]*color:\s*var\(--text\)\s*!important/s', $styleCss) === 1);
    nc_check('Reduzierte Bewegung stoppt alle Namenseffekte',
        preg_match('/@media\s*\(prefers-reduced-motion:\s*reduce\)\s*\{\s*\[class\*="name-effect-"\]\s*\{\s*animation:\s*none\s*!important;/s', $styleCss) === 1
        && preg_match('/\.reduce-motion\s+\[class\*="name-effect-"\]\s*\{\s*animation:\s*none\s*!important;/', $styleCss) === 1);

    // ---------------------------------------------------------- 3. Ranglisten-Daten
    $gameId = (int)db_val('SELECT id FROM games WHERE game_key = "tic-tac-toe"');
    $points = [$aId => 900000000, $bId => 800000000, $cId => 700000000];
    foreach ($points as $uid => $pts) {
        dbq(
            'UPDATE user_stats SET total_points = ?, total_xp = ?, level = ?, games_played = 5, wins = 5 WHERE user_id = ?',
            [$pts, xp_for_level(60), 60, $uid]
        );
        dbq('INSERT INTO point_transactions (user_id, delta, reason, created_at) VALUES (?, ?, "Test", NOW())', [$uid, intdiv($pts, 1000)]);
        dbq(
            'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, aux_value, won, assisted, points_earned, xp_earned, detail, created_at)
             VALUES (?, ?, "easy", ?, 0, 1, 0, 0, 0, "{}", NOW())',
            [$uid, $gameId, intdiv($pts, 1000000)]
        );
        $token = bin2hex(random_bytes(32));
        dbq(
            'INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, finished_at, status)
             VALUES (?, ?, "medium", ?, NULL, DATE_SUB(NOW(), INTERVAL 60 SECOND), NOW(), "finished")',
            [$uid, $gameId, $token]
        );
        $sessionId = (int)db()->lastInsertId();
        dbq(
            'INSERT INTO daily_attempts
                 (challenge_date, game_key, user_id, session_id, started_at, finished_at, score_value, points, assisted, detail_json)
             VALUES (?, "blockfill", ?, ?, DATE_SUB(NOW(), INTERVAL 60 SECOND), NOW(), ?, 10, 0, "{}")',
            [daily_today(), $uid, $sessionId, $points[$uid] === 900000000 ? 30 : ($points[$uid] === 800000000 ? 40 : 50)]
        );
    }

    // Freundschaften: A und B sind Freunde, C hat B eine Anfrage geschickt.
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status, responded_at) VALUES (?, ?, "accepted", NOW())', [$aId, $bId]);
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status) VALUES (?, ?, "pending")', [$cId, $bId]);

    // ---------------------------------------------------------- 4. Seiten
    echo "Ranglisten & Startseite\n";
    $guest = new NameCosmeticsClient($baseUrl);
    $effectA = '<span class="name-effect-golddust">' . e($userA['username']) . '</span>';
    $effectB = '<span class="name-effect-prism">' . e($userB['username']) . '</span>';
    $titleA = '<span class="user-title">Nexus-Legende</span>';
    $titleB = '<span class="user-title">Tüftler</span>';

    $boards = [
        'Global'     => '/leaderboard.php?board=global',
        '7 Tage'     => '/leaderboard.php?board=week',
        'Pro Spiel'  => '/leaderboard.php?board=game&game=tic-tac-toe',
        'Startseite' => '/',
    ];
    foreach ($boards as $label => $path) {
        $page = $guest->get($path);
        $rowA = nc_row($page['body'], $userA['username']);
        $rowB = nc_row($page['body'], $userB['username']);
        $rowC = nc_row($page['body'], $userC['username']);
        nc_check($label . ': A zeigt Namenseffekt und Titel am Namen',
            $page['code'] === 200
            && str_contains($rowA, $effectA)
            && str_contains($rowA, $titleA),
            substr($rowA, 0, 400));
        nc_check($label . ': B zeigt Prism-Effekt und Titel am Namen',
            str_contains($rowB, $effectB)
            && str_contains($rowB, $titleB),
            substr($rowB, 0, 400));
        nc_check($label . ': C bleibt ohne Effekt und Titel',
            $rowC !== ''
            && str_contains($rowC, e($userC['username']))
            && !str_contains($rowC, 'name-effect-')
            && !str_contains($rowC, 'user-title'),
            substr($rowC, 0, 400));
    }

    $clientA = new NameCosmeticsClient($baseUrl);
    $clientB = new NameCosmeticsClient($baseUrl);
    $clientC = new NameCosmeticsClient($baseUrl);
    nc_check('Login A', $clientA->login($userA['username'], NAME_TEST_PASSWORD));
    nc_check('Login B', $clientB->login($userB['username'], NAME_TEST_PASSWORD));
    nc_check('Login C', $clientC->login($userC['username'], NAME_TEST_PASSWORD));

    $dailyPage = $clientB->get('/daily.php?game=blockfill');
    $dailyRowA = nc_row($dailyPage['body'], $userA['username']);
    $dailyRowB = nc_row($dailyPage['body'], $userB['username']);
    $dailyRowC = nc_row($dailyPage['body'], $userC['username']);
    nc_check('Tagesrangliste: A zeigt Namenseffekt und Titel am Namen',
        $dailyPage['code'] === 200
        && str_contains($dailyRowA, $effectA) && str_contains($dailyRowA, $titleA),
        substr($dailyRowA, 0, 400));
    nc_check('Tagesrangliste: B zeigt Prism-Effekt und Titel am Namen',
        str_contains($dailyRowB, $effectB) && str_contains($dailyRowB, $titleB),
        substr($dailyRowB, 0, 400));
    nc_check('Tagesrangliste: C bleibt ohne Effekt und Titel',
        $dailyRowC !== ''
        && str_contains($dailyRowC, e($userC['username']))
        && !str_contains($dailyRowC, 'name-effect-')
        && !str_contains($dailyRowC, 'user-title'),
        substr($dailyRowC, 0, 400));

    $friendsBoard = $clientB->get('/leaderboard.php?board=friends');
    $friendsRowA = nc_row($friendsBoard['body'], $userA['username']);
    nc_check('Freunde-Rangliste zeigt Titel und Effekt des Freundes A',
        $friendsBoard['code'] === 200
        && str_contains($friendsRowA, $effectA) && str_contains($friendsRowA, $titleA),
        substr($friendsRowA, 0, 400));

    $ownProfile = $clientB->get('/profile.php');
    $profileFriendA = nc_chunk($ownProfile['body'], 'profile.php?u=' . rawurlencode($userA['username']) . '"', '<li', '</li>');
    nc_check('Eigenes Profil: Freundeskarte zeigt Titel und Effekt des Freundes A',
        $ownProfile['code'] === 200
        && str_contains($profileFriendA, 'dashboard-friend')
        && str_contains($profileFriendA, $effectA) && str_contains($profileFriendA, $titleA),
        substr($profileFriendA, 0, 400));

    $achPage = $clientB->get('/achievements.php');
    $achChunkA = nc_chunk($achPage['body'], 'profile.php?u=' . rawurlencode($userA['username']) . '"', '<li', '</li>');
    $achChunkB = nc_chunk($achPage['body'], 'profile.php?u=' . rawurlencode($userB['username']) . '"', '<li', '</li>');
    nc_check('Erfolgsseite: Freundesvergleich zeigt Titel und Effekt (A und eigene Zeile B)',
        $achPage['code'] === 200
        && str_contains($achChunkA, $effectA) && str_contains($achChunkA, $titleA)
        && str_contains($achChunkB, $effectB) && str_contains($achChunkB, $titleB),
        substr($achChunkA, 0, 300) . ' | ' . substr($achChunkB, 0, 300));

    // ---------------------------------------------------------- 5. Freundes-API
    echo "Freundes-API\n";
    $list = $clientB->api('GET', '/api/friends.php?action=list');
    $friendA = nc_find_user($list['friends'] ?? [], $aId);
    $incomingC = nc_find_user($list['incoming'] ?? [], $cId);
    nc_check('Freundesliste liefert Titel und Namenseffekt von A',
        is_array($friendA)
        && ($friendA['title'] ?? '') === 'Nexus-Legende'
        && ($friendA['name_effect'] ?? '') === 'name-effect-golddust',
        json_encode($list));
    nc_check('Eingehende Anfrage von C liefert leere Titel- und Effektfelder',
        is_array($incomingC)
        && array_key_exists('title', $incomingC)
        && array_key_exists('name_effect', $incomingC)
        && $incomingC['title'] === ''
        && $incomingC['name_effect'] === '',
        json_encode($incomingC));

    $search = $clientB->api('POST', '/api/friends.php', ['action' => 'search', 'q' => $suffix]);
    $foundA = nc_find_user($search['results'] ?? [], $aId);
    $foundB = nc_find_user($search['results'] ?? [], $bId);
    $foundC = nc_find_user($search['results'] ?? [], $cId);
    nc_check('Spielersuche liefert Titel und Namenseffekt (A ja, C leer, B selbst nicht)',
        is_array($foundA) && ($foundA['title'] ?? '') === 'Nexus-Legende'
        && ($foundA['name_effect'] ?? '') === 'name-effect-golddust'
        && $foundB === null
        && is_array($foundC) && ($foundC['title'] ?? 'x') === ''
        && ($foundC['name_effect'] ?? 'x') === '',
        json_encode($search));

    // ---------------------------------------------------------- 6. 1v1-APIs
    echo "1v1-APIs\n";
    $pick = $clientB->api('GET', '/api/invites.php?action=pick&user_id=' . $aId);
    nc_check('Spielwahl-API liefert Titel und Namenseffekt des Gegners',
        !empty($pick['ok'])
        && ($pick['username'] ?? '') === $userA['username']
        && ($pick['title'] ?? '') === 'Nexus-Legende'
        && ($pick['name_effect'] ?? '') === 'name-effect-golddust',
        json_encode($pick));

    $send = $clientA->api('POST', '/api/invites.php', ['action' => 'send', 'user_id' => $bId, 'game_key' => 'tic-tac-toe']);
    nc_check('Einladung gesendet', !empty($send['ok']), (string)($send['error'] ?? ''));

    $invB = $clientB->api('GET', '/api/invites.php?action=list');
    $fromA = $invB['incoming'][0]['from'] ?? null;
    nc_check('Eingehende Einladung liefert Titel und Namenseffekt des Absenders',
        is_array($fromA) && (int)($fromA['id'] ?? 0) === $aId
        && ($fromA['title'] ?? '') === 'Nexus-Legende'
        && ($fromA['name_effect'] ?? '') === 'name-effect-golddust',
        json_encode($fromA));

    $invA = $clientA->api('GET', '/api/invites.php?action=list');
    $toB = $invA['outgoing'][0]['to'] ?? null;
    nc_check('Gesendete Einladung liefert Titel und Namenseffekt des Empfängers',
        is_array($toB) && (int)($toB['id'] ?? 0) === $bId
        && ($toB['title'] ?? '') === 'Tüftler'
        && ($toB['name_effect'] ?? '') === 'name-effect-prism',
        json_encode($toB));

    $accept = $clientB->api('POST', '/api/invites.php', [
        'action' => 'accept',
        'invitation_id' => (int)($invB['incoming'][0]['invitation_id'] ?? 0),
    ]);
    $matchId = (int)($accept['match_id'] ?? 0);
    if ($matchId > 0) {
        $roomId = (int)db_val('SELECT room_id FROM multiplayer_matches WHERE id = ?', [$matchId]);
        if ($roomId > 0) $roomIds[] = $roomId;
    }
    nc_check('B nimmt an und die Partie startet', !empty($accept['ok']) && $matchId > 0, (string)($accept['error'] ?? ''));

    $state = $clientA->api('GET', '/api/match.php?action=state&match_id=' . $matchId);
    $players = $state['match']['players'] ?? [];
    nc_check('Partie liefert Titel und Namenseffekt beider Spieler (X A, O B)',
        ($players['X']['title'] ?? '') === 'Nexus-Legende'
        && ($players['X']['name_effect'] ?? '') === 'name-effect-golddust'
        && ($players['O']['title'] ?? '') === 'Tüftler'
        && ($players['O']['name_effect'] ?? '') === 'name-effect-prism',
        json_encode($players));

    $pollB = $clientB->api('GET', '/api/invites.php?action=poll');
    $bannerOpponent = $pollB['active_matches'][0]['opponent'] ?? null;
    nc_check('Poll-Banner liefert Titel und Namenseffekt des Gegners',
        is_array($bannerOpponent) && (int)($bannerOpponent['id'] ?? 0) === $aId
        && ($bannerOpponent['title'] ?? '') === 'Nexus-Legende'
        && ($bannerOpponent['name_effect'] ?? '') === 'name-effect-golddust',
        json_encode($bannerOpponent));

    $acceptedList = $clientA->api('GET', '/api/invites.php?action=list');
    $acceptedTo = $acceptedList['outgoing_accepted'][0]['to'] ?? null;
    nc_check('Angenommene Herausforderung liefert Titel und Namenseffekt weiter',
        is_array($acceptedTo)
        && ($acceptedTo['title'] ?? '') === 'Tüftler'
        && ($acceptedTo['name_effect'] ?? '') === 'name-effect-prism',
        json_encode($acceptedTo));
} catch (Throwable $e) {
    nc_check('Titel-und-Namenseffekt-Test ohne Ausnahme', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    nc_cleanup();
}

echo "\n";
echo $failures === 0
    ? "Titel & Namenseffekt: alle {$checks} Prüfungen bestanden.\n"
    : "Titel & Namenseffekt: {$failures} von {$checks} Prüfungen fehlgeschlagen.\n";
exit($failures === 0 ? 0 : 1);
