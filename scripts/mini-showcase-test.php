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
 *   - Vitrine-Sichtbarkeit: Schalter „Vitrine nur für Freunde“ in den
 *     Einstellungen (CSRF, ungültige Werte, Speichern in beide Richtungen),
 *     unabhängig vom Inventar; Freunde und Admins sehen Profil-Vitrine und
 *     Mini-Vitrine, Gäste und Nicht-Freunde nicht.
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

    /** CSRF-Token aus einem Formular (Hidden-Input) lesen. */
    public function csrfFrom(string $html): string
    {
        if (preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m)) return $m[1];
        return '';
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
    $userD = ms_user('d', $suffix);
    $aId = $userA['id'];
    $bId = $userB['id'];
    $cId = $userC['id'];
    $dId = $userD['id'];
    dbq('UPDATE users SET role = "admin" WHERE id = ?', [$dId]);
    $createdUserIds = [$aId, $bId, $cId, $dId];

    $ach1 = ms_achievement('one', 'Test-Erfolg Eins', 'Beschreibung mit "Zitat" & <b>', 'target');
    $ach2 = ms_achievement('two', 'Test-Erfolg Zwei', 'Zweiter Erfolg.', 'flask');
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
        ($batch[$aId][2]['icon'] ?? '') === 'trophy');
    $legacyPayload = mini_showcase_payload([['id' => 1, 'name' => 'Alt', 'description' => '', 'icon' => '🎯']], 'alt');
    $legacyHtml = mini_showcase_html([['id' => 1, 'name' => 'Alt', 'description' => '', 'icon' => '🎯']], 'alt');
    $unknownPayload = mini_showcase_payload([['id' => 2, 'name' => 'Neu', 'description' => '', 'icon' => 'gibt-es-nicht']], 'neu');
    $legacyNoVsPayload = mini_showcase_payload([['id' => 3, 'name' => 'Alt', 'description' => '', 'icon' => '🕹']], 'alt');
    ms_check('Alte Emoji-Icons und unbekannte Werte nutzen den festen Symbolsatz',
        ($legacyPayload[0]['icon'] ?? '') === 'target'
        && str_contains($legacyHtml, 'data-ach-icon="target"')
        && str_contains($legacyHtml, 'href="#ach-sym-target"')
        && !str_contains($legacyHtml, '🎯')
        && ($legacyNoVsPayload[0]['icon'] ?? '') === 'joystick'
        && ($unknownPayload[0]['icon'] ?? '') === 'trophy');

    $itemsA = $batch[$aId] ?? [];
    $payloadA = mini_showcase_payload($itemsA, $userA['username']);
    ms_check('Payload enthält Hinweistext und Profil-Link mit Erfolgs-Sprungziel',
        count($payloadA) === 3
        && ($payloadA[0]['title'] ?? '') === 'Erfolg: Test-Erfolg Eins – Beschreibung mit "Zitat" & <b> · Zur Erfolgsseite von @' . $userA['username']
        && str_contains((string)($payloadA[0]['url'] ?? ''), 'achievements.php?u=' . rawurlencode($userA['username']) . '&erfolg=' . $ach1 . '#erfolg-' . $ach1)
        && ($payloadA[0]['icon'] ?? '') === 'target'
        && ($payloadA[1]['icon'] ?? '') === 'flask'
        && ($payloadA[2]['icon'] ?? '') === 'trophy');

    $htmlA = mini_showcase_html($itemsA, $userA['username']);
    ms_check('HTML zeigt drei verlinkte Icons mit Title und aria-label',
        substr_count($htmlA, 'class="mini-vitrine-item"') === 3
        && substr_count($htmlA, 'data-mini-vitrine') === 1
        && str_contains($htmlA, 'title="Erfolg: Test-Erfolg Eins – Beschreibung mit &quot;Zitat&quot; &amp; &lt;b&gt; · Zur Erfolgsseite von @' . $userA['username'] . '"')
        && str_contains($htmlA, 'aria-label="Erfolg: Test-Erfolg Eins')
        && str_contains($htmlA, 'achievements.php?u=' . rawurlencode($userA['username']) . '&amp;erfolg=' . $ach1 . '#erfolg-' . $ach1 . '"')
        && substr_count($htmlA, 'data-ach-icon="target"') === 1
        && substr_count($htmlA, 'data-ach-icon="flask"') === 1
        && substr_count($htmlA, 'data-ach-icon="trophy"') === 1
        && substr_count($htmlA, '<use href="#ach-sym-') === 3
        && !str_contains($htmlA, '🎯') && !str_contains($htmlA, '🧪') && !str_contains($htmlA, '🏆'));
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
    $expectedLinksA = 'achievements.php?u=' . rawurlencode($userA['username']) . '&amp;erfolg=' . $ach1 . '#erfolg-' . $ach1 . '"';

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
        $pageSpriteOk = str_contains($page['body'], '<svg class="ach-sprite"')
            && str_contains($page['body'], '<symbol id="ach-sym-target"')
            && str_contains($page['body'], '<symbol id="ach-sym-flask"')
            && str_contains($page['body'], '<symbol id="ach-sym-trophy"');
        ms_check($label . ': A zeigt drei Icons mit Hinweistext und Profil-Link',
            $page['code'] === 200
            && $pageSpriteOk
            && substr_count($rowHtmlA, 'class="mini-vitrine-item"') === 3
            && substr_count($rowHtmlA, '<use href="#ach-sym-') === 3
            && substr_count($rowHtmlA, '<use href="#ach-sym-target"></use>') === 1
            && substr_count($rowHtmlA, '<use href="#ach-sym-flask"></use>') === 1
            && substr_count($rowHtmlA, '<use href="#ach-sym-trophy"></use>') === 1
            && str_contains($rowHtmlA, 'title="Erfolg: Test-Erfolg Eins – Beschreibung mit &quot;Zitat&quot; &amp; &lt;b&gt; · Zur Erfolgsseite von @' . $userA['username'] . '"')
            && str_contains($rowHtmlA, $expectedLinksA),
            substr($rowHtmlA, 0, 500));
        ms_check($label . ': B zeigt nur ein Icon, C keine Mini-Vitrine',
            substr_count($rowHtmlB, 'class="mini-vitrine-item"') === 1
            && substr_count($rowHtmlB, '<use href="#ach-sym-target"></use>') === 1
            && substr_count($rowHtmlC, 'class="mini-vitrine-item"') === 0
            && !str_contains($rowHtmlC, 'data-ach-icon='),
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
        && str_contains($friendsBoard['body'], '<svg class="ach-sprite"')
        && substr_count($friendsRowA, 'class="mini-vitrine-item"') === 3
        && substr_count($friendsRowA, '<use href="#ach-sym-') === 3
        && str_contains($friendsRowA, $expectedLinksA));

    $dailyPage = $clientB->get('/daily.php?game=blockfill');
    $dailyRowA = ms_row($dailyPage['body'], $userA['username']);
    $dailyRowB = ms_row($dailyPage['body'], $userB['username']);
    $dailyRowC = ms_row($dailyPage['body'], $userC['username']);
    ms_check('Tagesrangliste zeigt Mini-Vitrinen (A drei, B eins, C keins)',
        $dailyPage['code'] === 200
        && str_contains($dailyPage['body'], '<svg class="ach-sprite"')
        && substr_count($dailyRowA, 'class="mini-vitrine-item"') === 3
        && substr_count($dailyRowA, '<use href="#ach-sym-') === 3
        && substr_count($dailyRowB, 'class="mini-vitrine-item"') === 1
        && substr_count($dailyRowB, '<use href="#ach-sym-target"></use>') === 1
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
        && ($friendA['mini_showcase'][0]['icon'] ?? '') === 'target'
        && str_contains((string)($friendA['mini_showcase'][0]['title'] ?? ''), 'Zur Erfolgsseite von @' . $userA['username'])
        && str_contains((string)($friendA['mini_showcase'][0]['url'] ?? ''), 'achievements.php?u=' . rawurlencode($userA['username']) . '&erfolg=' . $ach1 . '#erfolg-' . $ach1),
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
        && ($pickForB['mini_showcase'][0]['icon'] ?? '') === 'target'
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

    // ---------------------------------------------------------- 6. Vitrine-Sichtbarkeit
    echo "Vitrine-Sichtbarkeit\n";
    migration_run_file('migrate-profile-showcase-visibility.sql');
    migration_run_file('migrate-profile-showcase-visibility.sql');
    $schemaDump = (string)file_get_contents(APP_ROOT . '/database/database.sql');
    $checkSource = (string)file_get_contents(APP_ROOT . '/check.php');
    ms_check('Vitrine-Sichtbarkeit: Migration ist wiederholbar und Standard ist all',
        showcase_visibility_ready()
        && showcase_visibility(['showcase_visibility' => 'friends']) === 'friends'
        && showcase_visibility(['showcase_visibility' => 'quatsch']) === 'all'
        && showcase_visibility([]) === 'all'
        && (string)db_val('SELECT showcase_visibility FROM users WHERE id = ?', [$aId]) === 'all');
    ms_check('Schema und check.php enthalten die Vitrine-Sichtbarkeit',
        str_contains($schemaDump, 'showcase_visibility')
        && str_contains($checkSource, "'showcase_visibility' => 'migrate-profile-showcase-visibility.sql'"));

    $settingsA = $clientA->get('/settings.php');
    ms_check('Einstellungen zeigen den eigenen Schalter „Vitrine nur für Freunde“',
        $settingsA['code'] === 200
        && str_contains($settingsA['body'], 'id="vitrine-sichtbarkeit"')
        && str_contains($settingsA['body'], '<h2>Vitrine-Sichtbarkeit</h2>')
        && str_contains($settingsA['body'], 'name="action" value="showcase_visibility"')
        && str_contains($settingsA['body'], 'name="showcase_visibility" value="friends"')
        && str_contains($settingsA['body'], '<strong>Vitrine nur für Freunde</strong>')
        && !str_contains($settingsA['body'], 'name="showcase_visibility" value="friends" checked'),
        substr($settingsA['body'], max(0, (int)strpos($settingsA['body'], 'vitrine-sichtbarkeit')), 600));
    $settingsCsrf = $clientA->csrfFrom($settingsA['body']);
    // Formular-POSTs nur mit csrf_token-Feld prüfen; der Client sendet sonst
    // automatisch den X-CSRF-Token-Header aus der Profilseite mit.
    $clientACsrf = $clientA->csrf;
    $clientA->csrf = '';
    $noToken = $clientA->request('POST', '/settings.php', [
        'action' => 'showcase_visibility',
        'showcase_visibility' => 'friends',
    ]);
    ms_check('CSRF-Schutz lehnt Vitrine-Sichtbarkeit ohne Token ab',
        $noToken['code'] === 403
        && (string)db_val('SELECT showcase_visibility FROM users WHERE id = ?', [$aId]) === 'all');
    $badToken = $clientA->request('POST', '/settings.php', [
        'csrf_token' => str_repeat('0', 64),
        'action' => 'showcase_visibility',
        'showcase_visibility' => 'friends',
    ]);
    ms_check('CSRF-Schutz lehnt Vitrine-Sichtbarkeit mit falschem Token ab',
        $badToken['code'] === 403
        && (string)db_val('SELECT showcase_visibility FROM users WHERE id = ?', [$aId]) === 'all');
    $invalidVisibility = $clientA->request('POST', '/settings.php', [
        'csrf_token' => $settingsCsrf,
        'action' => 'showcase_visibility',
        'showcase_visibility' => 'quatsch',
    ]);
    ms_check('Ungültige Vitrine-Sichtbarkeit wird abgelehnt',
        $invalidVisibility['code'] === 200
        && str_contains($invalidVisibility['body'], 'gültige Sichtbarkeit für deine Vitrine')
        && (string)db_val('SELECT showcase_visibility FROM users WHERE id = ?', [$aId]) === 'all');

    $saveFriends = $clientA->request('POST', '/settings.php', [
        'csrf_token' => $settingsCsrf,
        'action' => 'showcase_visibility',
        'showcase_visibility' => 'friends',
    ]);
    ms_check('Schalter speichert „nur für Freunde“ unabhängig vom Inventar',
        $saveFriends['code'] === 200
        && str_contains($saveFriends['body'], 'Deine Vitrine ist jetzt nur für Freunde sichtbar.')
        && str_contains($saveFriends['body'], 'name="showcase_visibility" value="friends" checked')
        && (string)db_val('SELECT showcase_visibility FROM users WHERE id = ?', [$aId]) === 'friends'
        && (string)db_val('SELECT inventory_visibility FROM users WHERE id = ?', [$aId]) === 'all');

    $friendOnlyGuest = mini_showcase_for_users([$aId, $bId], null);
    $friendOnlyB = mini_showcase_for_users([$aId, $bId], $bId);
    $friendOnlyA = mini_showcase_for_users([$aId], $aId);
    $friendOnlyC = mini_showcase_for_users([$aId, $bId], $cId);
    $friendOnlyD = mini_showcase_for_users([$aId, $bId], $dId);
    ms_check('Freunde-Sichtbarkeit: Gast sieht A nicht, B bleibt sichtbar',
        !isset($friendOnlyGuest[$aId]) && count($friendOnlyGuest[$bId] ?? []) === 1);
    ms_check('Freunde-Sichtbarkeit: Freund B und A selbst sehen A',
        count($friendOnlyB[$aId] ?? []) === 3 && count($friendOnlyA[$aId] ?? []) === 3);
    ms_check('Freunde-Sichtbarkeit: Nicht-Freund C sieht A nicht, B bleibt sichtbar',
        !isset($friendOnlyC[$aId]) && count($friendOnlyC[$bId] ?? []) === 1);
    ms_check('Freunde-Sichtbarkeit: Admin D sieht A immer',
        count($friendOnlyD[$aId] ?? []) === 3 && count($friendOnlyD[$bId] ?? []) === 1);

    $ownProfileFriends = $clientA->get('/profile.php');
    ms_check('Eigenes Profil zeigt die Vitrine weiter und nennt die Sichtbarkeit',
        str_contains($ownProfileFriends['body'], '<section class="profile-trophies')
        && substr_count($ownProfileFriends['body'], 'class="trophy-tile"') === 3);
    $editorFriends = $clientA->get('/profile.php?edit=1&tab=vitrine');
    ms_check('Editor-Reiter Vitrine zeigt Sichtbarkeit und Link zu den Einstellungen',
        str_contains($editorFriends['body'], 'Sichtbarkeit für andere Profile:')
        && str_contains($editorFriends['body'], 'settings.php#vitrine-sichtbarkeit')
        && str_contains($editorFriends['body'], 'Vitrine-Sichtbarkeit')
        && str_contains($editorFriends['body'], 'Bei „Nur Freunde“ sehen Gäste und Nicht-Freunde deine Trophäen-Vitrine und die Mini-Vitrine nicht.'));
    $previewNotePos = strpos($editorFriends['body'], 'data-preview-visibility-note');
    $previewViewPos = strpos($editorFriends['body'], 'data-preview-view');
    ms_check('Editor-Vorschau warnt bei Freunde-Vitrine vor Gästen und Nicht-Freunden',
        $previewNotePos !== false && $previewViewPos !== false && $previewNotePos < $previewViewPos
        && str_contains($editorFriends['body'], 'role="note" data-preview-visibility-note')
        && str_contains($editorFriends['body'], '<strong>Vitrine nur für Freunde:</strong> Gäste und Nicht-Freunde sehen deine Trophäen-Vitrine nicht.')
        && strpos($editorFriends['body'], 'id="profile-preview"') < $previewNotePos);

    $guestProfileFriends = $guest->get('/profile.php?u=' . urlencode($userA['username']));
    ms_check('Gast sieht die Freunde-Vitrine im Profil nicht, die Erfolge bleiben sichtbar',
        $guestProfileFriends['code'] === 200
        && !str_contains($guestProfileFriends['body'], '<section class="profile-trophies')
        && !str_contains($guestProfileFriends['body'], 'class="trophy-tile"')
        && str_contains($guestProfileFriends['body'], 'id="achievements"'));
    $friendProfileFriends = $clientB->get('/profile.php?u=' . urlencode($userA['username']));
    ms_check('Freund B sieht die Freunde-Vitrine im Profil',
        str_contains($friendProfileFriends['body'], '<section class="profile-trophies')
        && substr_count($friendProfileFriends['body'], 'class="trophy-tile"') === 3);
    $clientC = new MiniClient($baseUrl);
    $clientD = new MiniClient($baseUrl);
    $clientC->login($userC['username'], MINI_TEST_PASSWORD);
    $clientD->login($userD['username'], MINI_TEST_PASSWORD);
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status) VALUES (?, ?, "pending")', [$cId, $aId]);
    $pendingHelper = mini_showcase_for_users([$aId, $bId], $cId);
    $pendingProfile = $clientC->get('/profile.php?u=' . urlencode($userA['username']));
    $pendingSearch = $clientC->api('POST', '/api/friends.php', ['action' => 'search', 'q' => $suffix]);
    $pendingSearchA = ms_find_user($pendingSearch['results'] ?? [], $aId);
    ms_check('Offene Freundschaftsanfrage gibt die Freunde-Vitrine nicht frei',
        !isset($pendingHelper[$aId]) && count($pendingHelper[$bId] ?? []) === 1
        && $pendingProfile['code'] === 200
        && !str_contains($pendingProfile['body'], '<section class="profile-trophies')
        && is_array($pendingSearchA) && ($pendingSearchA['mini_showcase'] ?? null) === []);
    $nonFriendProfile = $clientC->get('/profile.php?u=' . urlencode($userA['username']));
    ms_check('Nicht-Freund C sieht die Freunde-Vitrine im Profil nicht',
        $nonFriendProfile['code'] === 200
        && !str_contains($nonFriendProfile['body'], '<section class="profile-trophies')
        && !str_contains($nonFriendProfile['body'], 'class="trophy-tile"'));
    $adminProfile = $clientD->get('/profile.php?u=' . urlencode($userA['username']));
    ms_check('Admin D sieht die Freunde-Vitrine im Profil immer',
        $adminProfile['code'] === 200
        && str_contains($adminProfile['body'], '<section class="profile-trophies')
        && substr_count($adminProfile['body'], 'class="trophy-tile"') === 3);

    foreach ($boards as $label => [$path]) {
        $guestPage = $guest->get($path);
        $guestRowA = ms_row($guestPage['body'], $userA['username']);
        $guestRowB = ms_row($guestPage['body'], $userB['username']);
        ms_check($label . ': Gast sieht bei Freunde-Vitrine nur B',
            $guestPage['code'] === 200
            && substr_count($guestRowA, 'class="mini-vitrine-item"') === 0
            && substr_count($guestRowB, 'class="mini-vitrine-item"') === 1
            && !str_contains($guestRowA, 'mini-vitrine'),
            'A=' . substr_count($guestRowA, 'class="mini-vitrine-item"')
            . ' B=' . substr_count($guestRowB, 'class="mini-vitrine-item"'));
    }
    $friendBoard = $clientB->get('/leaderboard.php?board=global');
    $friendBoardRowA = ms_row($friendBoard['body'], $userA['username']);
    $friendBoardFriends = $clientB->get('/leaderboard.php?board=friends');
    $friendBoardFriendsRowA = ms_row($friendBoardFriends['body'], $userA['username']);
    ms_check('Freund B sieht die Mini-Vitrine von A in Global- und Freundes-Rangliste',
        substr_count($friendBoardRowA, 'class="mini-vitrine-item"') === 3
        && substr_count($friendBoardFriendsRowA, 'class="mini-vitrine-item"') === 3);
    $adminBoard = $clientD->get('/leaderboard.php?board=global');
    ms_check('Admin D sieht die Mini-Vitrine von A in der Rangliste',
        substr_count(ms_row($adminBoard['body'], $userA['username']), 'class="mini-vitrine-item"') === 3);
    $dailyFriends = $clientB->get('/daily.php?game=blockfill');
    $dailyNonFriend = $clientC->get('/daily.php?game=blockfill');
    ms_check('Tagesrangliste: Freund B sieht A, Nicht-Freund C nicht',
        substr_count(ms_row($dailyFriends['body'], $userA['username']), 'class="mini-vitrine-item"') === 3
        && substr_count(ms_row($dailyNonFriend['body'], $userA['username']), 'class="mini-vitrine-item"') === 0
        && substr_count(ms_row($dailyNonFriend['body'], $userB['username']), 'class="mini-vitrine-item"') === 1);

    $friendListB = $clientB->api('GET', '/api/friends.php?action=list');
    $friendListA = ms_find_user($friendListB['friends'] ?? [], $aId);
    ms_check('Freundesliste: Freund B erhält weiterhin drei Einträge von A',
        is_array($friendListA) && count($friendListA['mini_showcase'] ?? []) === 3);
    $searchC = $clientC->api('POST', '/api/friends.php', ['action' => 'search', 'q' => $suffix]);
    $searchCA = ms_find_user($searchC['results'] ?? [], $aId);
    $searchCB = ms_find_user($searchC['results'] ?? [], $bId);
    ms_check('Spielersuche: Nicht-Freund C erhält von A keine Mini-Vitrine, von B weiterhin eine',
        is_array($searchCA) && ($searchCA['mini_showcase'] ?? null) === []
        && is_array($searchCB) && count($searchCB['mini_showcase'] ?? []) === 1);
    $pickBFriends = $clientB->api('GET', '/api/invites.php?action=pick&user_id=' . $aId);
    ms_check('Spielwahl: Freund B erhält weiterhin drei Einträge von A',
        !empty($pickBFriends['ok']) && count($pickBFriends['mini_showcase'] ?? []) === 3);
    $stateBFriends = $clientB->api('GET', '/api/match.php?action=state&match_id=' . $matchId);
    ms_check('Partie: Freund B sieht die Mini-Vitrine von A weiterhin',
        count($stateBFriends['match']['players']['X']['mini_showcase'] ?? []) === 3);
    $pollBFriends = $clientB->api('GET', '/api/invites.php?action=poll');
    ms_check('Poll-Banner: Freund B sieht die Mini-Vitrine von A weiterhin',
        count($pollBFriends['active_matches'][0]['opponent']['mini_showcase'] ?? []) === 3);

    $saveAll = $clientA->request('POST', '/settings.php', [
        'csrf_token' => $settingsCsrf,
        'action' => 'showcase_visibility',
    ]);
    ms_check('Schalter ausschalten speichert „für alle Besucher“',
        $saveAll['code'] === 200
        && str_contains($saveAll['body'], 'Deine Vitrine ist jetzt für alle Besucher sichtbar.')
        && !str_contains($saveAll['body'], 'name="showcase_visibility" value="friends" checked')
        && (string)db_val('SELECT showcase_visibility FROM users WHERE id = ?', [$aId]) === 'all');
    $guestBoardAll = $guest->get('/leaderboard.php?board=global');
    $guestProfileAll = $guest->get('/profile.php?u=' . urlencode($userA['username']));
    ms_check('Nach dem Ausschalten sehen Gäste die Vitrine wieder',
        substr_count(ms_row($guestBoardAll['body'], $userA['username']), 'class="mini-vitrine-item"') === 3
        && str_contains($guestProfileAll['body'], '<section class="profile-trophies')
        && substr_count($guestProfileAll['body'], 'class="trophy-tile"') === 3);
    $editorAll = $clientA->get('/profile.php?edit=1');
    ms_check('Editor-Vorschau zeigt den Freunde-Hinweis bei Sichtbarkeit für alle nicht',
        $editorAll['code'] === 200
        && str_contains($editorAll['body'], 'id="profile-preview"')
        && !str_contains($editorAll['body'], 'data-preview-visibility-note'));
    $clientA->csrf = $clientACsrf;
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
