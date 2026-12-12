<?php
/**
 * NEXUS Arcade – Regressionstest: Konten ohne user_stats-Zeile
 * ============================================================================
 * Konten, die von Hand in der Datenbank angelegt wurden (typisch: der erste
 * Admin), haben oft keine Zeile in `user_stats`. Der INNER JOIN in
 * current_user() hat solche Konten nach dem Login wieder verworfen, sodass
 * dashboard.php zurück auf login.php?redirect=%2Fdashboard.php schickte –
 * eine Login-Schleife ohne Fehlermeldung.
 *
 * Der Test prüft deshalb beides:
 *   1. Login eines Admins ohne Statistik-Zeile (Weiterleitung, Dashboard,
 *      Admin-Panel, automatisch nachgezogene user_stats-Zeile) und dass ein
 *      normaler Nutzer am Panel scheitert.
 *   2. Ein Konto, das sich nie anmeldet (also ohne Statistik-Zeile bleibt),
 *      darf nicht unsichtbar sein: Profil, Freundesliste, Spielersuche und
 *      Spiel-Rangliste müssen es mit Startwerten zeigen.
 *   3. Eine normale Registrierung legt die Statistik-Zeile sofort mit an.
 *
 * Aufruf (Server läuft, z. B. php -d extension=pdo_mysql -S 127.0.0.1:8080 -t .):
 *   php -d extension=pdo_mysql scripts/admin-login-test.php http://127.0.0.1:8080
 *
 * Exit-Code 0 = alle Prüfungen bestanden.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

if (PHP_SAPI !== 'cli') exit("Nur CLI.\n");

// Keine Wegwerf-Konten in einer produktiven Datenbank anlegen – nur mit
// ausdrücklicher Freigabe (NEXUS_TEST_DB=1) laufen lassen.
test_guard('scripts/admin-login-test.php');

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8080', '/');
$failures = 0;

$probe = @file_get_contents($base . '/login.php', false, stream_context_create([
    'http' => ['timeout' => 5, 'ignore_errors' => true],
]));
if ($probe === false) {
    fwrite(STDERR, "Server nicht erreichbar: {$base}\nStarte ihn zuerst, z. B.:\n  php -d extension=pdo_mysql -S 127.0.0.1:8080 -t .\n");
    exit(2);
}

function ok(bool $cond, string $label, string $detail = ''): void
{
    global $failures;
    if ($cond) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failures++;
    echo "  ✗ {$label}" . ($detail !== '' ? " – {$detail}" : '') . "\n";
}

final class Client
{
    private string $base;
    private string $jar;
    public string $csrf = '';

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'adm_login_');
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    /**
     * @param array<string,mixed>|null $post Formulardaten
     * @param array<string,mixed>|null $json JSON-Body (API)
     * @return array{code:int, url:string, body:string}
     */
    public function request(string $method, string $path, ?array $post = null, ?array $json = null, bool $follow = true): array
    {
        $headers = ['X-Requested-With: fetch'];
        if ($this->csrf !== '') $headers[] = 'X-CSRF-Token: ' . $this->csrf;

        $ch = curl_init($this->base . $path);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 30,
        ];
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_CUSTOMREQUEST] = $method;
            $opts[CURLOPT_POSTFIELDS]    = json_encode($json);
        } elseif ($post !== null) {
            // Echte POST-Option: Nach einem Redirect macht cURL (wie ein
            // Browser) mit GET weiter. CUSTOMREQUEST würde das Formular an
            // die Zielseite erneut senden.
            if ($method === 'POST') {
                $opts[CURLOPT_POST] = true;
            } else {
                $opts[CURLOPT_CUSTOMREQUEST] = $method;
            }
            $opts[CURLOPT_POSTFIELDS] = http_build_query($post);
        } elseif ($method !== 'GET') {
            $opts[CURLOPT_CUSTOMREQUEST] = $method;
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);

        $body = (string)curl_exec($ch);
        $res  = [
            'code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'url'  => (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
            'body' => $body,
        ];
        curl_close($ch);
        return $res;
    }

    /** @return array{code:int, url:string, body:string} */
    public function get(string $path): array
    {
        return $this->request('GET', $path);
    }

    /** Login-Versuch; liefert die volle Antwort auch bei Fehlern. */
    public function attempt(string $user, string $pass): array
    {
        $page = $this->get('/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) {
            return ['code' => 0, 'url' => $this->base . '/login.php', 'body' => ''];
        }
        return $this->request('POST', '/login.php', [
            'csrf_token' => $m[1],
            'identity'   => $user,
            'password'   => $pass,
            'redirect'   => '',
        ]);
    }

    public function login(string $user, string $pass): bool
    {
        $page = $this->get('/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) return false;

        $res = $this->request('POST', '/login.php', [
            'csrf_token' => $m[1],
            'identity'   => $user,
            'password'   => $pass,
            'redirect'   => '',
        ]);

        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $res['body'], $mm)) $this->csrf = $mm[1];
        return !str_contains($res['url'], '/login.php');
    }
}

/** Legt ein Konto an; $withStats steuert die user_stats-Zeile, $isTest das Testkonto-Kennzeichen. */
function make_user(string $name, string $role, bool $withStats, bool $isTest = false): int
{
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, is_test, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, ?, ?, NOW())',
        [$name, $name . '@example.invalid', password_hash('Testpasswort123!', PASSWORD_DEFAULT), $role, $isTest ? 1 : 0]
    );
    $id = (int)db()->lastInsertId();
    if ($withStats) dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$id]);
    return $id;
}

$suffix     = bin2hex(random_bytes(3));
$adminName  = 'admt_' . $suffix;
$userName   = 'usrt_' . $suffix;
$shadowName = 'shdw_' . $suffix;
$blockName  = 'blkt_' . $suffix;
$adminId    = 0;
$userId     = 0;
$shadowId   = 0;
$blockId    = 0;
$emptyId    = 0;
$gameId     = 0;

try {
    $adminId  = make_user($adminName, 'admin', false);   // Admin ohne Statistik-Zeile
    $userId   = make_user($userName, 'user', true, true); // Testkonto: darf einen Freipass erhalten
    $shadowId = make_user($shadowName, 'user', false);   // meldet sich nie an
    $blockId  = make_user($blockName, 'user', true);     // Ziel für die Sperre
    $emptyId  = make_user('nstt_' . $suffix, 'user', false); // ohne Statistik-Zeile

    $game = db_row('SELECT id, game_key, name FROM games WHERE is_active = 1 ORDER BY sort_order LIMIT 1');
    if (!$game) throw new RuntimeException('Kein aktives Spiel für den Ranglisten-Test gefunden.');
    $gameId = (int)$game['id'];

    // Der Schatten-Nutzer hat einen Score und eine Freundschaft, aber keine stats.
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, aux_value, won, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "medium", 7, 0, 0, 0, 0, NULL, NOW())',
        [$shadowId, $gameId]
    );
    dbq(
        'INSERT INTO friendships (user_id_a, user_id_b, status, created_at, responded_at)
         VALUES (?, ?, "accepted", NOW(), NOW())',
        [$userId, $shadowId]
    );

    ok((int)db_val('SELECT COUNT(*) FROM user_stats WHERE user_id = ?', [$adminId]) === 0,
        'Admin startet ohne user_stats-Zeile');

    // ---------------------------------------------------------------- Admin
    $admin = new Client($base);
    $loggedIn = $admin->login($adminName, 'Testpasswort123!');
    ok($loggedIn, 'Login führt nicht zurück auf login.php');

    $dash = $admin->get('/dashboard.php');
    ok(str_contains($dash['url'], '/profile.php'), 'Übersicht leitet aufs Profil', $dash['url']);
    ok(str_contains($dash['body'], 'Dein Profil') && !str_contains($dash['body'], 'Willkommen zurück'),
        'Profil wird gerendert', 'Seite wirkt wie das Login-Formular');

    $panel = $admin->get('/admin/index.php');
    ok(str_contains($panel['body'], 'Live-Abgleich'), 'Admin-Panel zeigt den Live-Abgleich');
    ok($panel['code'] === 200 && !str_contains($panel['body'], 'Kein Zugriff'),
        'Admin-Panel öffnet sich', 'HTTP ' . $panel['code']);

    ok((int)db_val('SELECT COUNT(*) FROM user_stats WHERE user_id = ?', [$adminId]) === 1,
        'Fehlende Statistik-Zeile wurde nachgezogen');

    // ------------------------------------------- Tageslimit: Zusatz statt Reset
    dbq(
        'INSERT INTO point_transactions (user_id, delta, reason, created_at)
         VALUES (?, ?, "Test: Tageslimit", NOW())',
        [$userId, POINTS_DAILY_CAP]
    );
    ok(points_earned_today($userId) === POINTS_DAILY_CAP, 'Testkonto steht am Tageslimit');

    $userList = $admin->get('/admin/users.php?q=' . urlencode($userName));
    ok($userList['code'] === 200
        && str_contains($userList['body'], '+500 heute')
        && str_contains($userList['body'], 'Freipass')
        && str_contains($userList['body'], nf(POINTS_DAILY_CAP)),
        'Admin-Übersicht zeigt Tageslimit, Zusatz und Freipass', 'HTTP ' . $userList['code']);

    // --------------------------------------------------- Filter und Sortierung
    dbq('UPDATE user_stats SET total_points = 1234 WHERE user_id = ?', [$userId]);
    dbq('UPDATE users SET last_seen = NOW() WHERE id = ?', [$userId]);
    dbq('UPDATE users SET last_seen = DATE_SUB(NOW(), INTERVAL 40 DAY) WHERE id = ?', [$shadowId]);

    ok(str_contains($userList['body'], 'Am Limit')
        && str_contains($userList['body'], 'Gesperrt')
        && str_contains($userList['body'], 'Admins')
        && str_contains($userList['body'], '30 Tage inaktiv')
        && str_contains($userList['body'], 'Punkte')
        && str_contains($userList['body'], 'Zuletzt online'),
        'Nutzerliste zeigt alle Filter und Sortierungen');

    // Die Admin-Aktionsliste steht unter der Tabelle und darf die Namensprüfung
    // der Filter nicht verfälschen.
    $listOnly = static fn(string $html): string => explode('id="admin-actions"', $html, 2)[0];
    $filterBase = '/admin/users.php?q=' . urlencode($suffix);

    $limitFilter = $admin->get($filterBase . '&filter=limit');
    $limitBody = $listOnly($limitFilter['body']);
    ok($limitFilter['code'] === 200
        && str_contains($limitBody, $userName)
        && !str_contains($limitBody, $blockName),
        'Filter „Am Limit“ zeigt nur Konten am Limit', 'HTTP ' . $limitFilter['code']);

    $pointsSort = $admin->get($filterBase . '&sort=points');
    $pointsBody = $listOnly($pointsSort['body']);
    $userPos = strpos($pointsBody, $userName);
    $blockPos = strpos($pointsBody, $blockName);
    ok($pointsSort['code'] === 200
        && $userPos !== false && $blockPos !== false && $userPos < $blockPos,
        'Sortierung nach Punkten sortiert absteigend', 'HTTP ' . $pointsSort['code']);

    $seenSort = $admin->get($filterBase . '&sort=last_seen');
    $seenBody = $listOnly($seenSort['body']);
    $userSeen = strpos($seenBody, $userName);
    $shadowSeen = strpos($seenBody, $shadowName);
    ok($seenSort['code'] === 200
        && $userSeen !== false && $shadowSeen !== false && $userSeen < $shadowSeen,
        'Sortierung nach zuletzt online sortiert absteigend', 'HTTP ' . $seenSort['code']);

    $inactiveFilter = $admin->get($filterBase . '&filter=inactive');
    $inactiveBody = $listOnly($inactiveFilter['body']);
    ok($inactiveFilter['code'] === 200
        && str_contains($inactiveBody, $shadowName)
        && !str_contains($inactiveBody, $userName),
        'Filter „30 Tage inaktiv“ zeigt lange inaktive Konten', 'HTTP ' . $inactiveFilter['code']);

    // Der Filter-Test soll das Schatten-Konto nicht dauerhaft als inaktiv
    // markieren; spätere Sichtbarkeitstests hängen nicht davon ab.
    dbq('UPDATE users SET last_seen = NULL WHERE id = ?', [$shadowId]);

    preg_match('/name="csrf_token" value="([^"]+)"/', $userList['body'], $csrfMatch);
    $csrf = $csrfMatch[1] ?? $admin->csrf;
    // Ohne Redirect-Verfolgung, damit die 302-Antwort selbst prüfbar bleibt.
    $allowanceResponse = $admin->request('POST', '/admin/users.php', [
        'csrf_token' => $csrf,
        'action'     => 'add_allowance',
        'user_id'    => $userId,
        'back'       => '?q=' . urlencode($userName) . '&page=1',
        'note'       => 'Event-Gewinner',
    ], null, false);
    ok($allowanceResponse['code'] === 302,
        '+500 leitet nach Erfolg zurück', 'HTTP ' . $allowanceResponse['code']);
    $capAfterAllowance = points_cap_status($userId);
    ok($capAfterAllowance['limit'] === POINTS_DAILY_CAP + 500
        && $capAfterAllowance['bonus'] === 500
        && !$capAfterAllowance['free_pass'],
        '+500 erhöht das Tageslimit für heute', json_encode($capAfterAllowance));
    ok(points_earned_today($userId) === POINTS_DAILY_CAP,
        '+500 verändert den heutigen Punktezähler nicht');
    ok((int)db_val(
        'SELECT COUNT(*) FROM user_stats WHERE user_id = ? AND daily_cap_reset_at IS NOT NULL',
        [$userId]
    ) === 0, '+500 setzt keinen alten Reset-Zeitpunkt');
    ok((int)db_val('SELECT COUNT(*) FROM point_transactions WHERE user_id = ?', [$userId]) === 1,
        '+500 löscht keine Buchungshistorie');
    $allowanceLog = db_row(
        'SELECT * FROM admin_actions WHERE actor_id = ? AND target_id = ? AND action = "add_allowance" ORDER BY id DESC LIMIT 1',
        [$adminId, $userId]
    );
    ok($allowanceLog !== null
        && $allowanceLog['actor_username'] === $adminName
        && $allowanceLog['target_username'] === $userName
        && str_contains((string)$allowanceLog['details'], '+500 Punkte Tageszusatz'),
        'Tageszusatz wird protokolliert');
    ok((string)($allowanceLog['note'] ?? '') === 'Event-Gewinner',
        'Tageszusatz speichert die interne Notiz');

    $userListAllowance = $admin->get('/admin/users.php?q=' . urlencode($userName));
    ok(preg_match('/' . preg_quote(nf(POINTS_DAILY_CAP), '/') . '\s*\/\s*' . preg_quote(nf(POINTS_DAILY_CAP + 500), '/') . '/', $userListAllowance['body']) === 1
        && str_contains($userListAllowance['body'], '+500 heute'),
        'Übersicht zeigt 5.000 / 5.500 nach dem Zusatz', 'HTTP ' . $userListAllowance['code']);

    // Volle Belohnung und gekürzter Wert stehen gemeinsam in der Antwort.
    $cut = apply_daily_cap($userId, [
        'points' => 700,
        'xp' => 350,
        'minimum' => 1,
        'reason' => 'Test · Tages-Challenge +60',
    ]);
    ok($cut['points'] === 500
        && $cut['daily_cap']['full_points'] === 700
        && $cut['daily_cap']['credited_points'] === 500
        && $cut['daily_cap']['limit'] === POINTS_DAILY_CAP + 500
        && $cut['daily_cap']['capped'] === true
        && $cut['daily_cap']['reached'] === false,
        'Teilkürzung nennt vollen und gutgeschriebenen Wert', json_encode($cut['daily_cap']));
    ok(str_contains($cut['reason'], 'Tages-Challenge +60')
        && str_contains($cut['reason'], 'Tageslimit: 700 → 500'),
        'Gekürzter Grund enthält Challenge und Limit-Hinweis', $cut['reason']);

    // Mehrfaches Klicken ist bei 5.000 Zusatz gedeckelt und schreibt keinen
    // weiteren Protokolleintrag.
    dbq('UPDATE user_stats SET daily_cap_bonus = ?, daily_cap_bonus_date = CURDATE() WHERE user_id = ?',
        [POINTS_CAP_ALLOWANCE_MAX, $userId]);
    $maxResponse = $admin->request('POST', '/admin/users.php', [
        'csrf_token' => $csrf,
        'action'     => 'add_allowance',
        'user_id'    => $userId,
        'back'       => '?q=' . urlencode($userName) . '&page=1',
    ], null, true);
    ok(str_contains($maxResponse['body'], 'ausgeschöpft')
        && (int)db_val(
            'SELECT COUNT(*) FROM admin_actions WHERE actor_id = ? AND target_id = ? AND action = "add_allowance"',
            [$adminId, $userId]
        ) === 1,
        'Tageszusatz ist bei 5.000 gedeckelt und wird nicht doppelt protokolliert');
    dbq('UPDATE user_stats SET daily_cap_bonus = 500 WHERE user_id = ?', [$userId]);

    $freePassResponse = $admin->request('POST', '/admin/users.php', [
        'csrf_token' => $csrf,
        'action'     => 'free_pass',
        'user_id'    => $userId,
        'back'       => '?q=' . urlencode($userName) . '&page=1',
    ], null, false);
    ok($freePassResponse['code'] === 302, 'Freipass leitet nach Erfolg zurück');
    $capAfterFreePass = points_cap_status($userId);
    ok($capAfterFreePass['free_pass'] === true
        && $capAfterFreePass['limit'] === POINTS_DAILY_CAP + 500,
        'Freipass gilt für heute', json_encode($capAfterFreePass));
    $freePassLog = db_row(
        'SELECT * FROM admin_actions WHERE actor_id = ? AND target_id = ? AND action = "free_pass" ORDER BY id DESC LIMIT 1',
        [$adminId, $userId]
    );
    ok($freePassLog !== null
        && str_contains((string)$freePassLog['details'], 'Freipass für heute'),
        'Freipass wird protokolliert');
    $freePassAgain = $admin->request('POST', '/admin/users.php', [
        'csrf_token' => $csrf,
        'action'     => 'free_pass',
        'user_id'    => $userId,
        'back'       => '?q=' . urlencode($userName) . '&page=1',
    ], null, true);
    ok(str_contains($freePassAgain['body'], 'bereits einen Freipass')
        && (int)db_val(
            'SELECT COUNT(*) FROM admin_actions WHERE actor_id = ? AND target_id = ? AND action = "free_pass"',
            [$adminId, $userId]
        ) === 1,
        'Zweiter Freipass wird nicht doppelt protokolliert');

    $freeAward = cap_reward($userId, 700, 350, 1, 'Test · Tages-Challenge +60');
    ok($freeAward['points'] === 700
        && $freeAward['capped'] === false
        && $freeAward['free_pass'] === true
        && $freeAward['full_points'] === 700,
        'Freipass überspringt die Kürzung', json_encode($freeAward));

    // ------------------------------------------- Freipass nur für Testkonten
    $nonTestResponse = $admin->request('POST', '/admin/users.php', [
        'csrf_token' => $csrf,
        'action'     => 'free_pass',
        'user_id'    => $blockId,
        'back'       => '?q=' . urlencode($blockName) . '&page=1',
    ], null, true);
    ok(str_contains($nonTestResponse['body'], 'ist kein Testkonto')
        && (int)db_val('SELECT COUNT(*) FROM admin_actions WHERE target_id = ? AND action = "free_pass"', [$blockId]) === 0,
        'Freipass wird bei einem normalen Konto abgelehnt und nicht protokolliert', 'HTTP ' . $nonTestResponse['code']);
    dbq('UPDATE user_stats SET daily_cap_free_pass_date = CURDATE() WHERE user_id = ?', [$blockId]);
    $nonTestCap = points_cap_status($blockId);
    ok($nonTestCap['free_pass'] === false && $nonTestCap['limit'] === POINTS_DAILY_CAP,
        'Alter Freipass-Eintrag hebt bei einem normalen Konto kein Limit auf', json_encode($nonTestCap));
    $nonTestDetail = $admin->get('/admin/user.php?id=' . $blockId);
    ok(str_contains($nonTestDetail['body'], 'Freipass ohne Wirkung'),
        'Nutzerdetails nennen einen Freipass ohne Wirkung', 'HTTP ' . $nonTestDetail['code']);
    dbq('UPDATE user_stats SET daily_cap_free_pass_date = NULL WHERE user_id = ?', [$blockId]);

    // Testkonto-Kennzeichen läuft über den Admin und wird protokolliert.
    $setTestResponse = $admin->request('POST', '/admin/users.php', [
        'csrf_token' => $csrf,
        'action'     => 'set_test',
        'user_id'    => $shadowId,
        'back'       => '?q=' . urlencode($shadowName) . '&page=1',
        'is_test'    => '1',
    ], null, true);
    ok((int)db_val('SELECT is_test FROM users WHERE id = ?', [$shadowId]) === 1
        && str_contains($setTestResponse['body'], 'ist jetzt Testkonto'),
        'Admin markiert ein Konto als Testkonto', 'HTTP ' . $setTestResponse['code']);
    ok((int)db_val(
        'SELECT COUNT(*) FROM admin_actions WHERE target_id = ? AND action = "set_test"',
        [$shadowId]
    ) === 1, 'Testkonto-Kennzeichen wird protokolliert');
    $unsetTestResponse = $admin->request('POST', '/admin/users.php', [
        'csrf_token' => $csrf,
        'action'     => 'set_test',
        'user_id'    => $shadowId,
        'back'       => '?q=' . urlencode($shadowName) . '&page=1',
        'is_test'    => '0',
    ], null, true);
    ok((int)db_val('SELECT is_test FROM users WHERE id = ?', [$shadowId]) === 0
        && str_contains($unsetTestResponse['body'], 'ist kein Testkonto mehr'),
        'Admin entfernt das Testkonto-Kennzeichen', 'HTTP ' . $unsetTestResponse['code']);

    // Gestern gesetzte Werte gelten heute nicht mehr; danach wiederherstellen.
    dbq(
        'UPDATE user_stats SET daily_cap_bonus_date = DATE_SUB(CURDATE(), INTERVAL 1 DAY),
                daily_cap_free_pass_date = DATE_SUB(CURDATE(), INTERVAL 1 DAY)
          WHERE user_id = ?',
        [$userId]
    );
    $expired = points_cap_status($userId);
    ok($expired['bonus'] === 0
        && $expired['free_pass'] === false
        && $expired['limit'] === POINTS_DAILY_CAP,
        'Zusatz und Freipass verfallen am nächsten Tag', json_encode($expired));
    dbq(
        'UPDATE user_stats SET daily_cap_bonus_date = CURDATE(), daily_cap_free_pass_date = CURDATE()
          WHERE user_id = ?',
        [$userId]
    );

    $userListAfter = $admin->get('/admin/users.php?q=' . urlencode($userName));
    ok(str_contains($userListAfter['body'], 'Freipass')
        && str_contains($userListAfter['body'], 'gilt bis Mitternacht'),
        'Übersicht zeigt den aktiven Freipass', 'HTTP ' . $userListAfter['code']);
    $limitAfterFreePass = $admin->get($filterBase . '&filter=limit');
    ok(!str_contains($listOnly($limitAfterFreePass['body']), $userName),
        'Freipass-Konten erscheinen nicht im Filter „Am Limit“');

    // ------------------------------------------- Sperre mit Grund und Enddatum
    $blockUrl  = '/admin/users.php?q=' . urlencode($blockName);
    $blockList = $admin->get($blockUrl);
    ok(str_contains($blockList['body'], 'name="block_reason"')
        && str_contains($blockList['body'], 'name="block_until"')
        && str_contains($blockList['body'], 'data-confirm="@' . $blockName . ' +500 Punkte Tageslimit für heute geben?"')
        && str_contains($blockList['body'], 'Freipass nur für Testkonto')
        && str_contains($blockList['body'], 'Als Testkonto'),
        'Admin-Formular fragt Sperrgrund und Enddatum ab; Freipass nur für Testkonten sichtbar');

    preg_match('/name="csrf_token" value="([^"]+)"/', $blockList['body'], $blockCsrfMatch);
    $blockCsrf = $blockCsrfMatch[1] ?? $admin->csrf;
    $blockPost = static function (array $fields) use ($admin, $blockId, $blockName, $blockCsrf): array {
        return $admin->request('POST', '/admin/users.php', array_merge([
            'csrf_token' => $blockCsrf,
            'action'     => 'set_active',
            'user_id'    => $blockId,
            'back'       => '?q=' . urlencode($blockName) . '&page=1',
            'active'     => '0',
        ], $fields), null, false);
    };
    $blockRow = static function () use ($blockId): array {
        return db_row(
            'SELECT is_active, blocked_reason, blocked_until FROM users WHERE id = ?',
            [$blockId]
        ) ?? [];
    };

    $blockPost(['block_reason' => '', 'block_until' => '']);
    ok((int)($blockRow()['is_active'] ?? 0) === 1, 'Sperre ohne Grund wird abgelehnt');

    $blockPost(['block_reason' => 'Testgrund', 'block_until' => date('Y-m-d', strtotime('-1 day'))]);
    ok((int)($blockRow()['is_active'] ?? 0) === 1, 'Sperre mit vergangenem Enddatum wird abgelehnt');

    // Rollenwechsel wird ebenfalls protokolliert.
    $roleResponse = $admin->request('POST', '/admin/users.php', [
        'csrf_token' => $blockCsrf,
        'action'     => 'set_role',
        'user_id'    => $blockId,
        'back'       => '?q=' . urlencode($blockName) . '&page=1',
        'role'       => 'admin',
    ], null, false);
    ok($roleResponse['code'] === 302
        && (string)db_val('SELECT role FROM users WHERE id = ?', [$blockId]) === 'admin',
        'Admin kann die Rolle ändern');
    $roleLog = db_row(
        'SELECT * FROM admin_actions WHERE actor_id = ? AND target_id = ? AND action = "set_role" ORDER BY id DESC LIMIT 1',
        [$adminId, $blockId]
    );
    ok($roleLog !== null
        && $roleLog['actor_username'] === $adminName
        && str_contains((string)$roleLog['details'], 'User → Admin'),
        'Rollenwechsel wird protokolliert');

    // Eine unveränderte Rolle ist kein Rollenwechsel und erzeugt keinen Eintrag.
    $noopRole = $admin->request('POST', '/admin/users.php', [
        'csrf_token' => $blockCsrf,
        'action'     => 'set_role',
        'user_id'    => $blockId,
        'back'       => '?q=' . urlencode($blockName) . '&page=1',
        'role'       => 'admin',
    ], null, false);
    ok($noopRole['code'] === 302
        && (int)db_val(
            'SELECT COUNT(*) FROM admin_actions WHERE actor_id = ? AND target_id = ? AND action = "set_role"',
            [$adminId, $blockId]
        ) === 1,
        'Gleiche Rolle erzeugt keinen Protokolleintrag');

    $adminFilter = $admin->get($filterBase . '&filter=admin');
    $adminBody = $listOnly($adminFilter['body']);
    ok($adminFilter['code'] === 200
        && str_contains($adminBody, $adminName)
        && str_contains($adminBody, $blockName)
        && !str_contains($adminBody, $userName),
        'Filter „Admins“ zeigt nur Admin-Konten', 'HTTP ' . $adminFilter['code']);

    $blockPost(['block_reason' => 'Wiederholter Spam im Chat', 'block_until' => '', 'note' => 'Support-Fall 4711']);
    $row = $blockRow();
    ok((int)($row['is_active'] ?? 1) === 0
        && (string)($row['blocked_reason'] ?? '') === 'Wiederholter Spam im Chat'
        && ($row['blocked_until'] ?? null) === null,
        'Sperre speichert den Grund und bleibt ohne Datum unbefristet');
    $blockLog = db_row(
        'SELECT * FROM admin_actions WHERE actor_id = ? AND target_id = ? AND action = "block" ORDER BY id DESC LIMIT 1',
        [$adminId, $blockId]
    );
    ok($blockLog !== null
        && str_contains((string)$blockLog['details'], 'Wiederholter Spam im Chat')
        && str_contains((string)$blockLog['details'], 'unbefristet'),
        'Sperre wird mit Grund protokolliert');
    ok((string)($blockLog['note'] ?? '') === 'Support-Fall 4711',
        'Sperre speichert die interne Notiz');

    $blockedList = $admin->get($blockUrl);
    $blockedTable = $listOnly($blockedList['body']);
    ok(str_contains($blockedTable, 'Wiederholter Spam im Chat')
        && str_contains($blockedTable, 'unbefristet')
        && str_contains($blockedTable, 'Support-Fall 4711')
        && !str_contains($blockedTable, 'name="block_reason"'),
        'Admin-Tabelle zeigt Grund, unbefristete Sperre und die interne Notiz');
    $noteDetail = $admin->get('/admin/user.php?id=' . $blockId);
    ok(str_contains($noteDetail['body'], 'Support-Fall 4711'),
        'Nutzerdetails zeigen die interne Notiz', 'HTTP ' . $noteDetail['code']);

    // Zwei interne Notizen am selben Konto: Die Liste zeigt nur die neueste.
    admin_log_action(
        ['id' => $adminId, 'username' => $adminName],
        'set_test',
        ['id' => $blockId, 'username' => $blockName],
        'Zweite Notiz',
        'Neuere interne Notiz'
    );
    $twoNotesList = $admin->get($blockUrl);
    $twoNotesBody = $listOnly($twoNotesList['body']);
    ok(str_contains($twoNotesBody, 'Neuere interne Notiz')
        && !str_contains($twoNotesBody, 'Support-Fall 4711'),
        'Nutzerliste zeigt von zwei Notizen nur die neueste', 'HTTP ' . $twoNotesList['code']);

    $blockedFilter = $admin->get($filterBase . '&filter=blocked');
    $blockedFilterBody = $listOnly($blockedFilter['body']);
    ok($blockedFilter['code'] === 200
        && str_contains($blockedFilterBody, $blockName)
        && !str_contains($blockedFilterBody, $userName),
        'Filter „Gesperrt“ zeigt nur gesperrte Konten', 'HTTP ' . $blockedFilter['code']);

    // Der Grund erscheint erst nach der richtigen Passwortprüfung.
    $wrongClient = new Client($base);
    $wrongLogin = $wrongClient->attempt($blockName, 'FalschesPasswort1!');
    ok(str_contains($wrongLogin['body'], 'oder Passwort ist falsch')
        && !str_contains($wrongLogin['body'], 'Wiederholter Spam im Chat'),
        'Falsches Passwort zeigt den Sperrgrund nicht');

    $blockedClient = new Client($base);
    $blockedLogin = $blockedClient->attempt($blockName, 'Testpasswort123!');
    ok(str_contains($blockedLogin['url'], '/login.php')
        && str_contains($blockedLogin['body'], 'Dein Konto ist gesperrt')
        && str_contains($blockedLogin['body'], 'Wiederholter Spam im Chat')
        && str_contains($blockedLogin['body'], 'Sperre ist unbefristet'),
        'Gesperrtes Konto sieht Grund und unbefristete Sperre');
    ok((int)db_val('SELECT is_active FROM users WHERE id = ?', [$blockId]) === 0,
        'Gesperrtes Konto wird trotz richtigem Passwort nicht angemeldet');
    ok(!str_contains($blockedLogin['body'], 'Support-Fall 4711'),
        'Interne Notiz bleibt dem Nutzer verborgen');

    // Interne Notizen verfallen nach 180 Tagen; der Eintrag bleibt.
    admin_log_action(
        ['id' => $adminId, 'username' => $adminName],
        'block',
        ['id' => $blockId, 'username' => $blockName],
        'Alte Sperre',
        str_repeat('x', 260)
    );
    $longNote = (string)db_val(
        'SELECT note FROM admin_actions WHERE actor_id = ? AND details = "Alte Sperre" ORDER BY id DESC LIMIT 1',
        [$adminId]
    );
    ok(mb_strlen($longNote) === 200, 'Interne Notiz wird auf 200 Zeichen gekürzt', (string)mb_strlen($longNote));
    admin_log_action(
        ['id' => $adminId, 'username' => $adminName],
        'block',
        ['id' => $blockId, 'username' => $blockName],
        'Frische Sperre',
        'Bleibt erhalten'
    );
    dbq('UPDATE admin_actions SET created_at = DATE_SUB(NOW(), INTERVAL 181 DAY) WHERE details = "Alte Sperre"');
    $cleanedNotes = admin_log_cleanup_notes(true);
    ok($cleanedNotes >= 1
        && (int)db_val('SELECT COUNT(*) FROM admin_actions WHERE details = "Alte Sperre" AND note IS NOT NULL') === 0
        && (int)db_val('SELECT COUNT(*) FROM admin_actions WHERE details = "Alte Sperre"') === 1
        && (int)db_val('SELECT COUNT(*) FROM admin_actions WHERE details = "Frische Sperre" AND note = "Bleibt erhalten"') === 1,
        'Alte Notizen werden nach 180 Tagen geleert, frische und der Eintrag bleiben');

    // Entsperren räumt die Sperrdaten auf.
    $admin->request('POST', '/admin/users.php', [
        'csrf_token' => $blockCsrf,
        'action'     => 'set_active',
        'user_id'    => $blockId,
        'back'       => '?q=' . urlencode($blockName) . '&page=1',
        'active'     => '1',
    ], null, false);
    $row = $blockRow();
    ok((int)($row['is_active'] ?? 0) === 1
        && ($row['blocked_reason'] ?? null) === null
        && ($row['blocked_until'] ?? null) === null,
        'Entsperren löscht Grund und Enddatum');
    $unblockLog = db_row(
        'SELECT * FROM admin_actions WHERE actor_id = ? AND target_id = ? AND action = "unblock" ORDER BY id DESC LIMIT 1',
        [$adminId, $blockId]
    );
    ok($unblockLog !== null
        && str_contains((string)$unblockLog['details'], 'Wiederholter Spam im Chat'),
        'Entsperren wird protokolliert');
    ok((new Client($base))->login($blockName, 'Testpasswort123!'), 'Entsperrtes Konto meldet sich wieder an');

    // Befristete Sperre: Grund und Enddatum stehen auf der Login-Seite.
    // Der Grund enthält HTML, damit die Maskierung mitgeprüft wird.
    $futureDate = date('Y-m-d', strtotime('+7 days'));
    $futureReason = 'Regelverstoß: <b>Beleidigungen</b>';
    $blockPost(['block_reason' => $futureReason, 'block_until' => $futureDate]);
    $row = $blockRow();
    ok((string)($row['blocked_until'] ?? '') === $futureDate . ' 23:59:59',
        'Befristete Sperre speichert das Tagesende');

    $futureClient = new Client($base);
    $futureLogin = $futureClient->attempt($blockName, 'Testpasswort123!');
    ok(str_contains($futureLogin['body'], e($futureReason))
        && str_contains($futureLogin['body'], 'Die Sperre endet am ' . date('d.m.Y', strtotime($futureDate)) . '.'),
        'Login zeigt Grund und Enddatum der Sperre');
    $futureList = $admin->get($blockUrl);
    ok(str_contains($futureList['body'], e($futureReason))
        && !str_contains($futureList['body'], '<b>Beleidigungen</b>')
        && str_contains($futureList['body'], 'bis ' . date('d.m.Y', strtotime($futureDate))),
        'Admin-Übersicht zeigt Grund und Enddatum maskiert');
    $escapedLogStart = strpos($futureList['body'], 'id="admin-actions"');
    $escapedLog = $escapedLogStart !== false ? substr($futureList['body'], $escapedLogStart) : '';
    ok($escapedLog !== ''
        && str_contains($escapedLog, e($futureReason))
        && !str_contains($escapedLog, '<b>Beleidigungen</b>'),
        'Protokoll maskiert den Sperrgrund');

    // Die Detailseite zeigt den aktuellen Sperrstatus und den Verlauf.
    $blockedDetail = $admin->get('/admin/user.php?id=' . $blockId);
    ok($blockedDetail['code'] === 200
        && str_contains($blockedDetail['body'], 'Konto ist gesperrt')
        && str_contains($blockedDetail['body'], 'Bis ' . date('d.m.Y', strtotime($futureDate)))
        && str_contains($blockedDetail['body'], e($futureReason))
        && !str_contains($blockedDetail['body'], '<b>Beleidigungen</b>')
        && str_contains($blockedDetail['body'], 'Nutzer gesperrt')
        && str_contains($blockedDetail['body'], 'Sperre aufgehoben'),
        'Nutzerdetails zeigen Sperre und Verlauf', 'HTTP ' . $blockedDetail['code']);

    // Abgelaufene Sperre wird beim Login automatisch aufgehoben.
    dbq(
        'UPDATE users SET is_active = 0, blocked_reason = ?, blocked_until = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = ?',
        ['Alte Sperre', $blockId]
    );
    ok((new Client($base))->login($blockName, 'Testpasswort123!'),
        'Abgelaufene Sperre lässt den Login wieder zu');
    $row = $blockRow();
    ok((int)($row['is_active'] ?? 0) === 1
        && ($row['blocked_reason'] ?? null) === null
        && ($row['blocked_until'] ?? null) === null,
        'Abgelaufene Sperre wird beim Login entfernt');

    // ------------------------------------------- Protokoll im Admin-Bereich
    $logPage = $admin->get('/admin/users.php');
    $logStart = strpos($logPage['body'], 'id="admin-actions"');
    $logHtml = $logStart !== false ? substr($logPage['body'], $logStart) : '';
    ok($logHtml !== ''
        && str_contains($logHtml, 'Letzte Admin-Aktionen')
        && str_contains($logHtml, 'Tageszusatz gewährt')
        && str_contains($logHtml, 'Freipass für heute')
        && str_contains($logHtml, 'Rolle geändert')
        && str_contains($logHtml, 'Nutzer gesperrt')
        && str_contains($logHtml, 'Sperre aufgehoben')
        && str_contains($logHtml, $adminName)
        && str_contains($logHtml, 'User → Admin'),
        'Admin-Bereich zeigt die letzten Aktionen');

    // Die Anzeige ist auf 20 Einträge begrenzt, neueste zuerst.
    for ($i = 1; $i <= 25; $i++) {
        admin_log_action(
            ['id' => $adminId, 'username' => $adminName],
            'set_role',
            ['id' => $blockId, 'username' => $blockName],
            'Fülltest ' . $i
        );
    }
    $recentLog = admin_log_recent(20);
    ok(count($recentLog) === 20
        && (string)$recentLog[0]['details'] === 'Fülltest 25',
        'Protokoll liefert genau die letzten 20 Einträge');
    $cappedPage = $admin->get('/admin/users.php');
    ok(substr_count($cappedPage['body'], 'Fülltest ') === 20
        && str_contains($cappedPage['body'], 'Fülltest 25')
        && !str_contains($cappedPage['body'], 'Fülltest 5</td>'),
        'Admin-Bereich zeigt nur die letzten 20 Einträge');

    // ---------------------------------------------------- Nutzerdetails (Admin)
    dbq('UPDATE user_stats SET total_points = 1234 WHERE user_id = ?', [$userId]);
    dbq(
        'INSERT INTO point_transactions (user_id, delta, reason, created_at)
         VALUES (?, 123, "Test: Detailseite", NOW())',
        [$userId]
    );
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, aux_value, won, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "medium", 42, 0, 0, 10, 5, NULL, NOW())',
        [$userId, $gameId]
    );

    $detail = $admin->get('/admin/user.php?id=' . $userId);
    ok($detail['code'] === 200
        && str_contains($detail['body'], $userName)
        && str_contains($detail['body'], 'stat-value">' . nf(POINTS_DAILY_CAP + 123) . '</span>')
        && str_contains($detail['body'], 'stat-value">' . nf(1234) . '</span>')
        && str_contains($detail['body'], 'Letzte Runden')
        && str_contains($detail['body'], e((string)$game['name']))
        && str_contains($detail['body'], 'Tageslimit-Verlauf')
        && str_contains($detail['body'], '+500 Punkte Tageszusatz')
        && str_contains($detail['body'], 'Freipass für heute gesetzt'),
        'Nutzerdetails zeigen Punkte, Runden und Tageslimit-Aktionen', 'HTTP ' . $detail['code']);
    ok(str_contains($userListAfter['body'], 'admin/user.php?id=' . $userId),
        'Nutzerliste verlinkt auf die Details');

    // Die Listen sind begrenzt, neueste zuerst und nur für diesen Nutzer.
    for ($i = 1; $i <= 16; $i++) {
        dbq(
            'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, aux_value, won, points_earned, xp_earned, detail, created_at)
             VALUES (?, ?, "medium", ?, 0, 0, 0, 0, NULL, NOW())',
            [$userId, $gameId, 900000 + $i]
        );
    }
    $testAdmin = ['id' => $adminId, 'username' => $adminName];
    $testTarget = ['id' => $userId, 'username' => $userName];
    for ($i = 1; $i <= 11; $i++) {
        admin_log_action($testAdmin, 'add_allowance', $testTarget,
            'Zusatz-Fülltest ' . str_pad((string)$i, 2, '0', STR_PAD_LEFT));
    }
    admin_log_action($testAdmin, 'free_pass', ['id' => $blockId, 'username' => $blockName], 'Fremd-Freipass');
    for ($i = 1; $i <= 11; $i++) {
        admin_log_action($testAdmin, 'block', $testTarget,
            'Block-Fülltest ' . str_pad((string)$i, 2, '0', STR_PAD_LEFT));
    }
    admin_log_action($testAdmin, 'block', ['id' => $blockId, 'username' => $blockName], 'Fremd-Sperre');

    $detailCapped = $admin->get('/admin/user.php?id=' . $userId);
    $cappedBody = $detailCapped['body'];
    $roundValue = static fn(int $v): string => $game['game_key'] === 'sudoku' ? format_time($v) : nf($v);
    $newestPos = strpos($cappedBody, $roundValue(900016));
    $olderPos = strpos($cappedBody, $roundValue(900015));
    ok($detailCapped['code'] === 200
        && $newestPos !== false && $olderPos !== false && $newestPos < $olderPos
        && !str_contains($cappedBody, $roundValue(900001)),
        'Nutzerdetails begrenzen die Runden auf die letzten 15', 'HTTP ' . $detailCapped['code']);
    ok(str_contains($cappedBody, 'Zusatz-Fülltest 11')
        && str_contains($cappedBody, 'Zusatz-Fülltest 02')
        && !str_contains($cappedBody, 'Zusatz-Fülltest 01')
        && !str_contains($cappedBody, 'Fremd-Freipass'),
        'Nutzerdetails begrenzen und trennen die Tageslimit-Aktionen');
    ok(str_contains($cappedBody, 'Block-Fülltest 11')
        && str_contains($cappedBody, 'Block-Fülltest 02')
        && !str_contains($cappedBody, 'Block-Fülltest 01')
        && !str_contains($cappedBody, 'Fremd-Sperre'),
        'Nutzerdetails begrenzen und trennen die Sperr-Ereignisse');

    $emptyDetail = $admin->get('/admin/user.php?id=' . $emptyId);
    ok($emptyDetail['code'] === 200
        && str_contains($emptyDetail['body'], 'Noch keine Runden gespielt.')
        && str_contains($emptyDetail['body'], 'Noch keine Tageslimit-Aktionen protokolliert.')
        && str_contains($emptyDetail['body'], 'Noch keine Sperren protokolliert.'),
        'Nutzerdetails zeigen leere Listen', 'HTTP ' . $emptyDetail['code']);

    $emptyClient = new Client($base);
    ok($emptyClient->login('nstt_' . $suffix, 'Testpasswort123!'), 'Leeres Konto meldet sich an');
    $emptyPoints = $emptyClient->get('/points.php');
    ok($emptyPoints['code'] === 200
        && str_contains($emptyPoints['body'], 'Noch keine Punktebuchungen'),
        'Punkteverlauf zeigt den leeren Zustand', 'HTTP ' . $emptyPoints['code']);

    $missingDetail = $admin->get('/admin/user.php?id=999999999');
    ok($missingDetail['code'] === 404, 'Unbekannter Nutzer liefert 404', 'HTTP ' . $missingDetail['code']);

    // ---------------------------------------------------------------- Kontrolle
    $user = new Client($base);
    ok($user->login($userName, 'Testpasswort123!'), 'Normaler Nutzer meldet sich an');

    // Punkteverlauf: eigene Buchungen, Betrag, Grund und Datum.
    dbq(
        'INSERT INTO point_transactions (user_id, delta, reason, created_at)
         VALUES (?, 40, ?, NOW()), (?, -15, ?, NOW())',
        [$userId, 'Test: Punkteverlauf <b>Plus</b>', $userId, 'Test: Punkteverlauf Minus']
    );
    dbq(
        'INSERT INTO point_transactions (user_id, delta, reason, created_at)
         VALUES (?, 999, ?, NOW())',
        [$blockId, 'Fremder Verlauf']
    );
    $pointsPage = $user->get('/points.php');
    ok($pointsPage['code'] === 200
        && str_contains($pointsPage['body'], 'Punkteverlauf')
        && str_contains($pointsPage['body'], e('Test: Punkteverlauf <b>Plus</b>'))
        && !str_contains($pointsPage['body'], '<b>Plus</b>')
        && str_contains($pointsPage['body'], '+40')
        && str_contains($pointsPage['body'], 'Test: Punkteverlauf Minus')
        && str_contains($pointsPage['body'], '-15')
        && !str_contains($pointsPage['body'], 'Fremder Verlauf')
        && preg_match('/\d{2}\.\d{2}\.\d{4}/', $pointsPage['body']) === 1
        && preg_match('/\b\d{2}:\d{2}\b/', $pointsPage['body']) === 1,
        'Punkteverlauf zeigt die eigenen Buchungen', 'HTTP ' . $pointsPage['code']);
    $guestPoints = (new Client($base))->get('/points.php');
    ok(str_contains($guestPoints['url'], 'login.php'), 'Punkteverlauf verlangt Login');
    $profilePage = $user->get('/profile.php');
    ok(str_contains($profilePage['body'], 'points.php'), 'Profil verlinkt den Punkteverlauf');
    ok(str_contains($profilePage['body'], 'Freipass')
        && str_contains($profilePage['body'], 'Heute zählt jede Runde voll')
        && !str_contains($profilePage['body'], 'cap-progress')
        && !str_contains($profilePage['body'], '+500 Zusatz heute'),
        'Profil zeigt den Freipass ohne Fortschrittsbalken oder Zusatztext');

    // Alte Reset-Zeitstempel bleiben sichtbar, starten das Limit aber nicht neu.
    $earnedBeforeLegacy = points_earned_today($userId);
    dbq('UPDATE user_stats SET daily_cap_reset_at = NOW() + INTERVAL 1 DAY WHERE user_id = ?', [$userId]);
    ok($earnedBeforeLegacy > 0 && points_earned_today($userId) === $earnedBeforeLegacy,
        'Alter Reset verändert den heutigen Punktezähler nicht',
        $earnedBeforeLegacy . ' → ' . points_earned_today($userId));
    dbq('UPDATE user_stats SET daily_cap_reset_at = NOW() WHERE user_id = ?', [$userId]);
    ok(points_earned_today($userId) === $earnedBeforeLegacy,
        'Alter Reset heute verändert den Punktezähler nicht',
        $earnedBeforeLegacy . ' → ' . points_earned_today($userId));
    $legacyList = $admin->get('/admin/users.php?q=' . urlencode($userName));
    ok(str_contains($legacyList['body'], 'alt. Reset'),
        'Nutzerliste kennzeichnet einen alten Reset', 'HTTP ' . $legacyList['code']);
    $legacyDetail = $admin->get('/admin/user.php?id=' . $userId);
    ok(str_contains($legacyDetail['body'], 'Alter Reset heute'),
        'Nutzerdetails erklären den alten Reset', 'HTTP ' . $legacyDetail['code']);
    dbq('UPDATE user_stats SET daily_cap_reset_at = NULL WHERE user_id = ?', [$userId]);

    // Die Liste ist auf die letzten 20 Buchungen begrenzt.
    for ($i = 1; $i <= 21; $i++) {
        dbq(
            'INSERT INTO point_transactions (user_id, delta, reason, created_at)
             VALUES (?, 1, ?, NOW())',
            [$userId, 'Verlauf-Fülltest ' . str_pad((string)$i, 2, '0', STR_PAD_LEFT)]
        );
    }
    $pointsCapped = $user->get('/points.php');
    ok(substr_count($pointsCapped['body'], 'Verlauf-Fülltest ') === 20
        && str_contains($pointsCapped['body'], 'Verlauf-Fülltest 21')
        && !str_contains($pointsCapped['body'], 'Verlauf-Fülltest 01'),
        'Punkteverlauf zeigt nur die letzten 20 Buchungen');

    $userPanel = $user->get('/admin/index.php');
    ok($userPanel['code'] === 403, 'Normaler Nutzer bekommt kein Admin-Panel', 'HTTP ' . $userPanel['code']);
    $userLogPage = $user->get('/admin/users.php');
    ok($userLogPage['code'] === 403, 'Normaler Nutzer sieht das Admin-Protokoll nicht', 'HTTP ' . $userLogPage['code']);
    $userDetail = $user->get('/admin/user.php?id=' . $userId);
    ok($userDetail['code'] === 403, 'Normaler Nutzer sieht keine Nutzerdetails', 'HTTP ' . $userDetail['code']);

    // ------------------------------------------- Konto ohne Statistik bleibt sichtbar
    ok((int)db_val('SELECT COUNT(*) FROM user_stats WHERE user_id = ?', [$shadowId]) === 0,
        'Schatten-Konto hat weiterhin keine user_stats-Zeile');

    $profile = $user->get('/profile.php?u=' . urlencode($shadowName));
    ok($profile['code'] === 200
        && !str_contains($profile['body'], 'Profil nicht gefunden')
        && str_contains($profile['body'], $shadowName),
        'Profil ohne Statistik-Zeile wird gefunden', 'HTTP ' . $profile['code']);
    ok(preg_match('/Level\s*1\s*·/u', $profile['body']) === 1 && str_contains($profile['body'], 'Mitglied seit'),
        'Profil zeigt Startwerte (Level 1)', 'Level-Anzeige fehlt');

    $friends = json_decode($user->get('/api/friends.php?action=list')['body'], true);
    $friendNames = array_column(array_merge(
        $friends['friends'] ?? [], $friends['incoming'] ?? [], $friends['outgoing'] ?? []
    ), 'username');
    ok(in_array($shadowName, $friendNames, true),
        'Freundesliste zeigt das Konto', 'Namen: ' . implode(', ', $friendNames));

    $search = json_decode($user->request('POST', '/api/friends.php', null, [
        'action' => 'search',
        'q'      => substr($shadowName, 0, 7),
    ])['body'], true);
    ok(in_array($shadowName, array_column($search['results'] ?? [], 'username'), true),
        'Spielersuche findet das Konto', 'Treffer: ' . implode(', ', array_column($search['results'] ?? [], 'username')));

    $lb = $user->get('/leaderboard.php?board=game&game=' . urlencode((string)$game['game_key']));
    ok($lb['code'] === 200 && str_contains($lb['body'], $shadowName),
        'Spiel-Rangliste zeigt den Score', 'HTTP ' . $lb['code']);

    // ------------------------------------------------- Registrierung schützt die Zeile
    $regName = 'regt_' . $suffix;
    $reg = new Client($base);
    $regPage = $reg->get('/register.php');
    $registered = false;
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $regPage['body'], $m)) {
        $res = $reg->request('POST', '/register.php', [
            'csrf_token'       => $m[1],
            'username'         => $regName,
            'email'            => $regName . '@example.invalid',
            'password'         => 'Testpasswort123!',
            'password_confirm' => 'Testpasswort123!',
            'birthdate'        => '1990-01-01',
            'age_confirm'      => '1',
            'terms'            => '1',
        ]);
        $registered = !str_contains($res['url'], '/register.php');
    }
    $regId = (int)(db_val('SELECT id FROM users WHERE username = ?', [$regName]) ?? 0);
    ok($registered && $regId > 0
        && (int)db_val('SELECT COUNT(*) FROM user_stats WHERE user_id = ?', [$regId]) === 1,
        'Registrierung legt die Statistik-Zeile an',
        $registered ? 'Konto angelegt, aber ohne user_stats-Zeile' : 'Registrierung fehlgeschlagen');

    echo "\nErgebnis: " . ($failures === 0 ? 'alle Prüfungen bestanden' : $failures . ' Fehler') . "\n";
} catch (Throwable $e) {
    $failures++;
    echo 'ABBRUCH: ' . $e->getMessage() . "\n";
} finally {
    try { dbq('DELETE FROM admin_actions WHERE actor_id = ?', [$adminId]); } catch (Throwable $e) {}
    foreach ([$adminId, $userId, $shadowId, $blockId, $emptyId, $regId ?? 0] as $id) {
        if (!$id) continue;
        try { dbq('DELETE FROM game_scores WHERE user_id = ?', [$id]); } catch (Throwable $e) {}
        try { dbq('DELETE FROM friendships WHERE user_id_a = ? OR user_id_b = ?', [$id, $id]); } catch (Throwable $e) {}
        try { dbq('DELETE FROM user_stats WHERE user_id = ?', [$id]); } catch (Throwable $e) {}
        try { dbq('DELETE FROM users WHERE id = ?', [$id]); } catch (Throwable $e) {}
    }
    echo "Testkonten gelöscht.\n";
}

exit($failures === 0 ? 0 : 1);
