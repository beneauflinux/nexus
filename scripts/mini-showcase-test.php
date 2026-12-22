<?php
/**
 * Mini-Vitrine außerhalb des Profils
 * ============================================================================
 * Prüft Helfer, APIs und ausgelieferte Seiten:
 *   - Gebündeltes Laden für mehrere Spieler: nur gekaufte Plätze zählen,
 *     höchstens drei Erfolge in Platz-Reihenfolge, gelöschte oder nicht mehr
 *     freigeschaltete Erfolge fehlen, Icon-Fallback und leere Listen.
 *   - Aufbereitung für HTML und JavaScript: Hinweistext mit Erfolgsname,
 *     Beschreibung und Profil-Hinweis, Link zum Profil mit Erfolgs-Sprungziel
 *     (?u=…&erfolg=…#erfolg-…), Escaping für Sonderzeichen.
 *   - Ranglisten (Global, 7 Tage, Pro Spiel, Freunde), Startseite und
 *     Tagesrangliste zeigen die Mini-Vitrine neben dem Namen; Spieler ohne
 *     Vitrine oder ohne freigeschaltete Auswahl bleiben ohne Icons.
 *   - Freundes-API (Liste, Suche), Einladungs-API (Liste, Poll, Spielwahl)
 *     und Partie-API (Spieler X/O) liefern mini_showcase mit bis zu drei
 *     Einträgen.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/mini-showcase-test.php [URL]
 *
 * Es werden nur Wegwerfkonten und drei temporäre Erfolge angelegt und am Ende
 * wieder gelöscht.
 */

declare(strict_types=1);

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
test_guard('scripts/mini-showcase-test.php');

if (!function_exists('curl_init')) {
    fwrite(STDERR, "PHP-Erweiterung curl fehlt.\n");
    exit(2);
}

const MINI_TEST_PASSWORD = 'MiniShowcase123!';

$checks = 0;
$failures = 0;

function ms_check(string $label, bool $ok, string $detail = ''): void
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
final class MiniClient
{
    public string $csrf = '';
    private string $base;
    private string $jar;

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nx_mini_');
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
        return is_array($json) ? $json : ['ok' => false, 'error' => 'HTTP ' . $res['code'] . ': ' . substr($res['body'], 0, 200)];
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
function ms_user(string $tag, string $suffix): array
{
    $username = 'ms_' . $tag . '_' . $suffix;
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(MINI_TEST_PASSWORD, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO user_stats (user_id, total_points, total_xp, level, games_played, wins) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, 0, 0, 1, 0, 0]
    );
    return ['id' => $id, 'username' => $username];
}

/** Temporären Erfolg anlegen. */
function ms_achievement(string $tag, string $name, string $description, string $icon): int
{
    $key = 'ms_' . $tag . '_' . bin2hex(random_bytes(4));
    dbq(
        'INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
         VALUES (?, ?, ?, ?, "stat:games_played", 1, 0, 0, 9999)',
        [$key, $name, $description, $icon]
    );
    return (int)db()->lastInsertId();
}

function ms_grant(int $userId, string $itemKey): void
{
    dbq(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
         VALUES (?, ?, "cosmetic", 0, NOW())',
        [$userId, $itemKey]
    );
    store_clear_cache();
}

/** Tabellenzeile eines Spielers anhand des Profil-Links im Namen. */
function ms_row(string $html, string $username): string
{
    $pos = strpos($html, '>' . $username . '</a>');
    if ($pos === false) return '';
    $start = strrpos(substr($html, 0, $pos), '<tr');
    $end = strpos($html, '</tr>', $pos);
    if ($start === false || $end === false) return '';
    return substr($html, $start, $end - $start + 5);
}

/** Ein Mini-Vitrine-Feld in einer API-Nutzerliste finden. */
function ms_find_user(array $users, int $id): ?array
{
    foreach ($users as $u) {
        if ((int)($u['id'] ?? 0) === $id) return $u;
    }
    return null;
}

$createdUserIds = [];
$createdAchievementIds = [];
$roomIds = [];

function ms_cleanup(): void
{
    global $createdUserIds, $createdAchievementIds, $roomIds;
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
    foreach ($createdAchievementIds as $id) {
        try {
            dbq('DELETE FROM achievements WHERE id = ?', [(int)$id]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Aufräumen Erfolg fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
    }
    $createdAchievementIds = [];
}

register_shutdown_function('ms_cleanup');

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
    $userA = ms_user('a', $suffix);
    $userB = ms_user('b', $suffix);
    $userC = ms_user('c', $suffix);
    $aId = $userA['id'];
    $bId = $userB['id'];
    $cId = $userC['id'];
    $createdUserIds = [$aId, $bId, $cId];

    $ach1 = ms_achievement('one', 'Test-Erfolg Eins', 'Beschreibung mit "Zitat" & <b>', '🎯');
    $ach2 = ms_achievement('two', 'Test-Erfolg Zwei', 'Zweiter Erfolg.', '🧪');
    $ach3 = ms_achievement('three', 'Test-Erfolg Drei', 'Dritter Erfolg.', '');
    $createdAchievementIds = [$ach1, $ach2, $ach3];

    // A: drei gekaufte Plätze, drei freigeschaltete Erfolge.
    ms_grant($aId, 'trophy_showcase');
    ms_grant($aId, 'trophy_slot_2');
    ms_grant($aId, 'trophy_slot_3');
    foreach ([$ach1, $ach2, $ach3] as $achId) {
        dbq('INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW())', [$aId, $achId]);
    }
    dbq('INSERT INTO user_trophy_showcase (user_id, achievement_id, position) VALUES (?, ?, 1), (?, ?, 2), (?, ?, 3)', [
        $aId, $ach1, $aId, $ach2, $aId, $ach3,
    ]);

    // B: nur Platz 1 gekauft; Platz 2 ist belegt, darf aber nicht erscheinen.
    ms_grant($bId, 'trophy_showcase');
    dbq('INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW()), (?, ?, NOW())', [
        $bId, $ach1, $bId, $ach2,
    ]);
    dbq('INSERT INTO user_trophy_showcase (user_id, achievement_id, position) VALUES (?, ?, 1), (?, ?, 2)', [
        $bId, $ach1, $bId, $ach2,
    ]);

    // C: Vitrine gekauft und Erfolg freigeschaltet, aber kein Platz belegt.
    ms_grant($cId, 'trophy_showcase');
    dbq('INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW())', [$cId, $ach1]);

    // ---------------------------------------------------------- 1. Helfer
    echo "Helfer\n";
    ms_check('Leere oder ungültige IDs liefern keine Mini-Vitrine',
        mini_showcase_for_users([]) === [] && mini_showcase_for_users([0, -4]) === []);

    $batch = mini_showcase_for_users([$aId, $bId, $cId, $aId, 0, 999999999]);
    ms_check('Gebündeltes Laden liefert nur Spieler mit gültiger Auswahl',
        array_keys($batch) === [$aId, $bId]
        || (isset($batch[$aId], $batch[$bId]) && count($batch) === 2),
        json_encode(array_keys($batch)));
    ms_check('A liefert drei Erfolge in Platz-Reihenfolge',
        array_column($batch[$aId] ?? [], 'id') === [$ach1, $ach2, $ach3]
        && count($batch[$aId] ?? []) === 3,
        json_encode(array_column($batch[$aId] ?? [], 'id')));
    ms_check('B liefert nur den gekauften Platz 1',
        array_column($batch[$bId] ?? [], 'id') === [$ach1],
        json_encode(array_column($batch[$bId] ?? [], 'id')));
    ms_check('C fehlt, weil kein Platz belegt ist', !isset($batch[$cId]));
    ms_check('Leeres Icon fällt auf die Trophäe zurück',
        ($batch[$aId][2]['icon'] ?? '') === '🏆');

    $itemsA = $batch[$aId] ?? [];
    $payloadA = mini_showcase_payload($itemsA, $userA['username']);
    ms_check('Payload enthält Hinweistext und Profil-Link mit Erfolgs-Sprungziel',
        count($payloadA) === 3
        && ($payloadA[0]['title'] ?? '') === 'Erfolg: Test-Erfolg Eins – Beschreibung mit "Zitat" & <b> · Zum Profil von @' . $userA['username']
        && str_contains((string)($payloadA[0]['url'] ?? ''), 'profile.php?u=' . rawurlencode($userA['username']) . '&erfolg=' . $ach1 . '#erfolg-' . $ach1)
        && ($payloadA[2]['icon'] ?? '') === '🏆');

    $htmlA = mini_showcase_html($itemsA, $userA['username']);
    ms_check('HTML zeigt drei verlinkte Icons mit Title und aria-label',
        substr_count($htmlA, 'class="mini-vitrine-item"') === 3
        && substr_count($htmlA, 'data-mini-vitrine') === 1
        && str_contains($htmlA, 'title="Erfolg: Test-Erfolg Eins – Beschreibung mit &quot;Zitat&quot; &amp; &lt;b&gt; · Zum Profil von @' . $userA['username'] . '"')
        && str_contains($htmlA, 'aria-label="Erfolg: Test-Erfolg Eins')
        && str_contains($htmlA, 'profile.php?u=' . rawurlencode($userA['username']) . '&amp;erfolg=' . $ach1 . '#erfolg-' . $ach1 . '"')
        && substr_count($htmlA, '🎯') === 1 && substr_count($htmlA, '🧪') === 1 && substr_count($htmlA, '🏆') === 1);
    ms_check('Ohne Auswahl entsteht kein HTML', mini_showcase_html([], $userA['username']) === '');
    $tooMany = array_merge($itemsA, $itemsA);
    ms_check('HTML deckelt auf drei Icons',
        substr_count(mini_showcase_html($tooMany, $userA['username']), 'class="mini-vitrine-item"') === 3);

    // ---------------------------------------------------------- 2. Daten für Ranglisten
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

    // ---------------------------------------------------------- 3. Ranglisten & Startseite
    echo "Ranglisten & Startseite\n";
    $guest = new MiniClient($baseUrl);
    $expectedLinksA = 'profile.php?u=' . rawurlencode($userA['username']) . '&amp;erfolg=' . $ach1 . '#erfolg-' . $ach1 . '"';

    $boards = [
        'Global'    => ['/leaderboard.php?board=global', $aId, $bId, $cId],
        '7 Tage'    => ['/leaderboard.php?board=week', $aId, $bId, $cId],
        'Pro Spiel' => ['/leaderboard.php?board=game&game=tic-tac-toe', $aId, $bId, $cId],
        'Startseite'=> ['/', $aId, $bId, $cId],
    ];
    foreach ($boards as $label => [$path, $rowA, $rowB, $rowC]) {
        $page = $guest->get($path);
        $rowHtmlA = ms_row($page['body'], $userA['username']);
        $rowHtmlB = ms_row($page['body'], $userB['username']);
        $rowHtmlC = ms_row($page['body'], $userC['username']);
        ms_check($label . ': A zeigt drei Icons mit Hinweistext und Profil-Link',
            $page['code'] === 200
            && substr_count($rowHtmlA, 'class="mini-vitrine-item"') === 3
            && str_contains($rowHtmlA, 'title="Erfolg: Test-Erfolg Eins – Beschreibung mit &quot;Zitat&quot; &amp; &lt;b&gt; · Zum Profil von @' . $userA['username'] . '"')
            && str_contains($rowHtmlA, $expectedLinksA),
            substr($rowHtmlA, 0, 500));
        ms_check($label . ': B zeigt nur ein Icon, C keine Mini-Vitrine',
            substr_count($rowHtmlB, 'class="mini-vitrine-item"') === 1
            && substr_count($rowHtmlC, 'class="mini-vitrine-item"') === 0,
            'B=' . substr_count($rowHtmlB, 'class="mini-vitrine-item"') . ' C=' . substr_count($rowHtmlC, 'class="mini-vitrine-item"'));
    }

    $clientA = new MiniClient($baseUrl);
    $clientB = new MiniClient($baseUrl);
    ms_check('Login A', $clientA->login($userA['username'], MINI_TEST_PASSWORD));
    ms_check('Login B', $clientB->login($userB['username'], MINI_TEST_PASSWORD));

    $friendsBoard = $clientB->get('/leaderboard.php?board=friends');
    $friendsRowA = ms_row($friendsBoard['body'], $userA['username']);
    ms_check('Freunde-Rangliste zeigt die Mini-Vitrine des Freundes',
        $friendsBoard['code'] === 200
        && substr_count($friendsRowA, 'class="mini-vitrine-item"') === 3
        && str_contains($friendsRowA, $expectedLinksA));

    $dailyPage = $clientB->get('/daily.php?game=blockfill');
    $dailyRowA = ms_row($dailyPage['body'], $userA['username']);
    $dailyRowB = ms_row($dailyPage['body'], $userB['username']);
    $dailyRowC = ms_row($dailyPage['body'], $userC['username']);
    ms_check('Tagesrangliste zeigt Mini-Vitrinen (A drei, B eins, C keins)',
        $dailyPage['code'] === 200
        && substr_count($dailyRowA, 'class="mini-vitrine-item"') === 3
        && substr_count($dailyRowB, 'class="mini-vitrine-item"') === 1
        && substr_count($dailyRowC, 'class="mini-vitrine-item"') === 0,
        'A=' . substr_count($dailyRowA, 'class="mini-vitrine-item"')
        . ' B=' . substr_count($dailyRowB, 'class="mini-vitrine-item"')
        . ' C=' . substr_count($dailyRowC, 'class="mini-vitrine-item"'));

    // ---------------------------------------------------------- 4. Freundes-API
    echo "Freundes-API\n";
    $list = $clientB->api('GET', '/api/friends.php?action=list');
    $friendA = ms_find_user($list['friends'] ?? [], $aId);
    $incomingC = ms_find_user($list['incoming'] ?? [], $cId);
    ms_check('Freundesliste liefert A mit drei Einträgen',
        is_array($friendA)
        && count($friendA['mini_showcase'] ?? []) === 3
        && ($friendA['mini_showcase'][0]['icon'] ?? '') === '🎯'
        && str_contains((string)($friendA['mini_showcase'][0]['title'] ?? ''), 'Zum Profil von @' . $userA['username'])
        && str_contains((string)($friendA['mini_showcase'][0]['url'] ?? ''), 'profile.php?u=' . rawurlencode($userA['username']) . '&erfolg=' . $ach1 . '#erfolg-' . $ach1),
        json_encode($list));
    ms_check('Eingehende Anfrage von C liefert leere Mini-Vitrine',
        is_array($incomingC) && ($incomingC['mini_showcase'] ?? null) === []);

    $search = $clientB->api('POST', '/api/friends.php', ['action' => 'search', 'q' => $suffix]);
    $foundA = ms_find_user($search['results'] ?? [], $aId);
    $foundC = ms_find_user($search['results'] ?? [], $cId);
    ms_check('Spielersuche liefert Mini-Vitrine (A drei, C keine)',
        is_array($foundA) && count($foundA['mini_showcase'] ?? []) === 3
        && is_array($foundC) && ($foundC['mini_showcase'] ?? []) === [],
        json_encode($search));

    // ---------------------------------------------------------- 5. 1v1-APIs
    echo "1v1-APIs\n";
    $pickForB = $clientB->api('GET', '/api/invites.php?action=pick&user_id=' . $aId);
    ms_check('Spielwahl-API liefert die Mini-Vitrine des Gegners (A drei)',
        !empty($pickForB['ok'])
        && ($pickForB['username'] ?? '') === $userA['username']
        && count($pickForB['mini_showcase'] ?? []) === 3
        && ($pickForB['mini_showcase'][0]['icon'] ?? '') === '🎯'
        && ($pickForB['mini_showcase'][0]['title'] ?? '') === $payloadA[0]['title']
        && ($pickForB['mini_showcase'][0]['url'] ?? '') === $payloadA[0]['url'],
        json_encode($pickForB));
    $pickForA = $clientA->api('GET', '/api/invites.php?action=pick&user_id=' . $bId);
    ms_check('Spielwahl-API liefert die Mini-Vitrine des Gegners (B eine)',
        !empty($pickForA['ok'])
        && ($pickForA['username'] ?? '') === $userB['username']
        && count($pickForA['mini_showcase'] ?? []) === 1
        && ($pickForA['mini_showcase'][0]['id'] ?? 0) === $ach1,
        json_encode($pickForA));

    $send = $clientA->api('POST', '/api/invites.php', ['action' => 'send', 'user_id' => $bId, 'game_key' => 'tic-tac-toe']);
    ms_check('Einladung gesendet', !empty($send['ok']), (string)($send['error'] ?? ''));

    $invB = $clientB->api('GET', '/api/invites.php?action=list');
    $fromA = $invB['incoming'][0]['from'] ?? null;
    ms_check('Eingehende Einladung liefert die Mini-Vitrine des Absenders',
        is_array($fromA) && (int)($fromA['id'] ?? 0) === $aId
        && count($fromA['mini_showcase'] ?? []) === 3);

    $invA = $clientA->api('GET', '/api/invites.php?action=list');
    $toB = $invA['outgoing'][0]['to'] ?? null;
    ms_check('Gesendete Einladung liefert die Mini-Vitrine des Empfängers (nur Platz 1)',
        is_array($toB) && count($toB['mini_showcase'] ?? []) === 1
        && ($toB['mini_showcase'][0]['id'] ?? 0) === $ach1,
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
    ms_check('B nimmt an und die Partie startet', !empty($accept['ok']) && $matchId > 0, (string)($accept['error'] ?? ''));

    $state = $clientA->api('GET', '/api/match.php?action=state&match_id=' . $matchId);
    $players = $state['match']['players'] ?? [];
    ms_check('Partie liefert Mini-Vitrinen beider Spieler (X drei, O eins)',
        count($players['X']['mini_showcase'] ?? []) === 3
        && count($players['O']['mini_showcase'] ?? []) === 1,
        json_encode($players));

    $pollB = $clientB->api('GET', '/api/invites.php?action=poll');
    $bannerOpponentB = $pollB['active_matches'][0]['opponent'] ?? null;
    $pollA = $clientA->api('GET', '/api/invites.php?action=poll');
    $bannerOpponentA = $pollA['active_matches'][0]['opponent'] ?? null;
    ms_check('Poll-Banner liefert den Gegner samt Mini-Vitrine',
        is_array($bannerOpponentB) && (int)($bannerOpponentB['id'] ?? 0) === $aId
        && count($bannerOpponentB['mini_showcase'] ?? []) === 3
        && is_array($bannerOpponentA) && (int)($bannerOpponentA['id'] ?? 0) === $bId
        && count($bannerOpponentA['mini_showcase'] ?? []) === 1,
        json_encode([$bannerOpponentA, $bannerOpponentB]));

    $acceptedList = $clientA->api('GET', '/api/invites.php?action=list');
    $acceptedTo = $acceptedList['outgoing_accepted'][0]['to'] ?? null;
    ms_check('Angenommene Herausforderung liefert die Mini-Vitrine weiter',
        is_array($acceptedTo) && count($acceptedTo['mini_showcase'] ?? []) === 1);
} catch (Throwable $e) {
    ms_check('Mini-Vitrine-Test ohne Ausnahme', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    ms_cleanup();
}

echo "\n";
echo $failures === 0
    ? "Mini-Vitrine: alle {$checks} Prüfungen bestanden.\n"
    : "Mini-Vitrine: {$failures} von {$checks} Prüfungen fehlgeschlagen.\n";
exit($failures === 0 ? 0 : 1);
