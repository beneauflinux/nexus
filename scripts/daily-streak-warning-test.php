<?php
/**
 * NEXUS Arcade – Hinweis auf eine gefährdete Tages-Serie
 * ============================================================================
 * Prüft den Warnhinweis, wenn eine bestehende Serie heute noch nicht durch
 * eine abgeschlossene Tages-Challenge gesichert ist:
 *   - keine Warnung ohne Serie, bei Serie 0, nach heutigem Abschluss und
 *     wenn die Serie bereits verfallen ist,
 *   - Warnung bei Serie von gestern mit Anzahl, Restzeit und Daily-Link,
 *   - laufender Versuch wird als „Versuch fortsetzen“ verlinkt, eine bereits
 *     abgerechnete Session dagegen nicht,
 *   - Anzeige im Kopf auf Profil, Spieleübersicht, Startseite und Rangliste,
 *     aber nicht auf der Daily-Seite, auf Spielseiten, für Gäste und für
 *     Konten ohne Serie,
 *   - Einzahl „1 Tag“ sowie Verschwinden nach dem heutigen Abschluss,
 *   - verfallene Serien: daily_streak() liefert 0 und die längste Serie bleibt
 *     erhalten; Profil, Spieleübersicht, Daily-Seite, API und Rangliste
 *     zeigen keine alte Serie mehr als aktuell.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/daily-streak-warning-test.php [URL]
 *
 * Es werden ausschließlich Wegwerfkonten angelegt und am Ende gelöscht.
 */

declare(strict_types=1);

$baseUrl = rtrim((string)($argv[1] ?? (getenv('DAILY_STREAK_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
test_guard('scripts/daily-streak-warning-test.php');

const DSW_PASSWORD = 'DailyStreakWarn123!';

$checks = 0;
$failures = 0;

function dsw_check(string $label, bool $ok, string $detail = ''): void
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

/** HTTP-Client mit eigenem Cookie-Jar für die angemeldeten Prüfungen. */
final class DswClient
{
    public string $csrf = '';
    private string $base;
    private string $jar;
    private string $lastError = '';

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nxs_streak_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    public function error(): string
    {
        return $this->lastError;
    }

    /** @return array{code:int, body:string, url:string} */
    public function request(string $method, string $path, $body = null, bool $follow = true): array
    {
        $ch = curl_init($this->base . $path);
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
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : (string)$body);
        }
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $finalUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $this->lastError = $raw === false ? (string)curl_error($ch) : '';
        curl_close($ch);
        return ['code' => $code, 'body' => is_string($raw) ? $raw : '', 'url' => $finalUrl];
    }

    public function postForm(string $path, array $fields, bool $follow = true): array
    {
        return $this->request('POST', $path, $fields, $follow);
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->request('GET', '/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) {
            $this->lastError = 'CSRF-Feld auf login.php fehlt (HTTP ' . $page['code'] . ')';
            return false;
        }
        $this->postForm('/login.php', [
            'csrf_token' => $m[1],
            'identity'   => $identity,
            'password'   => $password,
            'redirect'   => '',
        ]);
        $profile = $this->request('GET', '/profile.php');
        if (!preg_match('/<meta name="csrf-token" content="([^"]+)"/', $profile['body'], $mm)) {
            $this->lastError = 'Login fehlgeschlagen (Profil ohne CSRF-Meta)';
            return false;
        }
        $this->csrf = $mm[1];
        return true;
    }
}

/** @return array{id:int, username:string, password:string} */
function dsw_user(string $tag): array
{
    $username = 'dsw_' . substr(hash('sha256', $tag . random_bytes(6)), 0, 16);
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(DSW_PASSWORD, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, 0, 1)', [$id]);
    return ['id' => $id, 'username' => $username, 'password' => DSW_PASSWORD];
}

function dsw_dates(): array
{
    return [
        'today'    => (string)db_val('SELECT CURDATE()'),
        'yesterday'=> (string)db_val('SELECT DATE_SUB(CURDATE(), INTERVAL 1 DAY)'),
        'two_days' => (string)db_val('SELECT DATE_SUB(CURDATE(), INTERVAL 2 DAY)'),
    ];
}

function dsw_set_streak(int $userId, int $current, ?string $lastDate, ?int $longest = null): void
{
    dbq(
        'INSERT INTO user_daily_streaks (user_id, current_streak, longest_streak, last_date)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE current_streak = VALUES(current_streak),
                                 longest_streak = VALUES(longest_streak),
                                 last_date = VALUES(last_date)',
        [$userId, $current, $longest ?? max(0, $current), $lastDate]
    );
}

/** Laufenden Tagesversuch anlegen; gibt Session-ID zurück. */
function dsw_open_attempt(int $userId, string $gameKey, string $status, string $today): int
{
    $gameId = (int)db_val('SELECT id FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
    if ($gameId <= 0) throw new RuntimeException('Spiel fehlt: ' . $gameKey);
    $token = bin2hex(random_bytes(32));
    $state = json_encode(['daily' => $today], JSON_UNESCAPED_UNICODE);
    dbq(
        'INSERT INTO game_sessions (user_id, game_id, difficulty, state_json, token, status, started_at, finished_at)
         VALUES (?, ?, "easy", ?, ?, ?, NOW(), ?)',
        [$userId, $gameId, $state, $token, $status, $status === 'active' ? null : date('Y-m-d H:i:s')]
    );
    $sessionId = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO daily_attempts (challenge_date, game_key, user_id, session_id, started_at)
         VALUES (?, ?, ?, ?, NOW())',
        [$today, $gameKey, $userId, $sessionId]
    );
    return $sessionId;
}

function dsw_clear_attempt(int $userId, string $gameKey, string $today): void
{
    $sessionId = (int)db_val(
        'SELECT session_id FROM daily_attempts WHERE challenge_date = ? AND game_key = ? AND user_id = ?',
        [$today, $gameKey, $userId]
    );
    dbq('DELETE FROM daily_attempts WHERE challenge_date = ? AND game_key = ? AND user_id = ?', [$today, $gameKey, $userId]);
    if ($sessionId > 0) dbq('DELETE FROM game_sessions WHERE id = ?', [$sessionId]);
}

function dsw_cta_href(string $html): string
{
    if (preg_match('~streak-warning-cta" href="([^"]+)"~', $html, $m) === 1) {
        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return '';
}

function dsw_nav_streak_href(string $html): string
{
    if (preg_match('~id="nav-streak" href="([^"]+)"~', $html, $m) === 1) {
        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return '';
}

/** Aktuelle Serie aus dem Tages-Chip im Profil. */
function dsw_profile_streak(string $html): ?int
{
    if (preg_match('~<span class="daily-chip">.*?<strong>([^<]+)</strong> Tage Serie~su', $html, $m) === 1) {
        return (int)$m[1];
    }
    return null;
}

/** Aktuelle Serie aus dem Tages-Banner der Spieleübersicht. */
function dsw_games_streak(string $html): ?int
{
    if (preg_match('~<div class="daily-banner-meta">.*?<strong>([^<]+)</strong> Tage Serie~su', $html, $m) === 1) {
        return (int)$m[1];
    }
    return null;
}

/** Wert einer Kennzahl der Daily-Seite (z. B. „Tage Serie“). */
function dsw_daily_value(string $html, string $label): ?int
{
    if (preg_match('~<span class="scoreline-value">([^<]+)</span>\s*<span class="scoreline-label">' . preg_quote($label, '~') . '</span>~u', $html, $m) === 1) {
        return (int)$m[1];
    }
    return null;
}

/**
 * Tabellenzeile eines Spielers in der Rangliste samt Position im HTML.
 *
 * @return array{offset:int, cells:array<int, string>}|null
 */
function dsw_lb_user_row(string $html, string $username): ?array
{
    if (preg_match_all('~<tr\b[^>]*>.*?</tr>~su', $html, $rows, PREG_OFFSET_CAPTURE) < 1) return null;
    $needle = '>' . e($username) . '<';
    foreach ($rows[0] as [$row, $offset]) {
        if (!str_contains($row, $needle)) continue;
        preg_match_all('~<td\b[^>]*>(.*?)</td>~su', $row, $tds);
        $cells = array_map(
            static fn(string $cell): string => trim(html_entity_decode(strip_tags($cell), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            $tds[1]
        );
        return ['offset' => (int)$offset, 'cells' => $cells];
    }
    return null;
}

$createdIds = [];
register_shutdown_function(static function () use (&$createdIds): void {
    try {
        foreach ($createdIds as $id) {
            dbq('DELETE FROM users WHERE id = ?', [(int)$id]);
        }
    } catch (Throwable $e) {
        // Nächster Lauf räumt Reste über das Muster auf.
    }
});

$staleWhere = 'username LIKE "dsw\\\\_%" AND email LIKE "dsw\\\\_%@example.invalid"';
$staleRemoved = (int)db_val('SELECT COUNT(*) FROM users WHERE ' . $staleWhere);
if ($staleRemoved > 0) dbq('DELETE FROM users WHERE ' . $staleWhere);
echo "  ℹ {$staleRemoved} Reste abgebrochener Läufe entfernt.\n";

try {
    $dates = dsw_dates();
    $today = $dates['today'];
    $yesterday = $dates['yesterday'];
    $twoDays = $dates['two_days'];

    if (db_val('SELECT id FROM games WHERE game_key = "wordle" AND is_active = 1') === false) {
        throw new RuntimeException('Wörtle fehlt oder ist inaktiv.');
    }
    $wordle = daily_config('wordle');
    if (!$wordle) throw new RuntimeException('Wörtle ist keine Tages-Challenge.');
    $wordleLabel = (string)$wordle['label'];

    $userA = dsw_user('a');
    $userB = dsw_user('b');
    $userC = dsw_user('c');
    $createdIds = [$userA['id'], $userB['id'], $userC['id']];

    echo "\nFunktion daily_streak_warning()\n";

    dsw_check('Ohne Serienzeile kein Hinweis', daily_streak_warning($userA['id']) === null);

    dsw_set_streak($userC['id'], 0, $yesterday);
    dsw_check('Serie 0 erzeugt keinen Hinweis', daily_streak_warning($userC['id']) === null);

    dsw_set_streak($userA['id'], 5, $yesterday);
    $warn = daily_streak_warning($userA['id']);
    $endsIn = daily_ends_in();
    dsw_check('Serie von gestern mit Stand 5 erzeugt einen Hinweis',
        is_array($warn)
        && (int)($warn['streak'] ?? 0) === 5
        && array_key_exists('attempt_game', $warn) && $warn['attempt_game'] === null
        && array_key_exists('attempt_label', $warn) && $warn['attempt_label'] === null
        && ($warn['cta'] ?? '') === 'Serie retten'
        && ($warn['url'] ?? '') === url('daily.php'),
        json_encode($warn, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    dsw_check('Hinweis nennt eine sinnvolle Restzeit bis Mitternacht',
        is_array($warn)
        && (int)($warn['ends_in'] ?? -1) > 0
        && (int)$warn['ends_in'] <= 86400
        && abs((int)$warn['ends_in'] - $endsIn) <= 2,
        'ends_in=' . (int)($warn['ends_in'] ?? -1) . ' erwartet≈' . $endsIn);

    dsw_set_streak($userC['id'], 1, $yesterday);
    $warnOne = daily_streak_warning($userC['id']);
    dsw_check('Serie von 1 Tag erzeugt ebenfalls einen Hinweis',
        is_array($warnOne) && (int)($warnOne['streak'] ?? 0) === 1,
        json_encode($warnOne, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    dsw_set_streak($userC['id'], 5, $today);
    dsw_check('Heute abgeschlossene Serie erzeugt keinen Hinweis', daily_streak_warning($userC['id']) === null);

    dsw_set_streak($userC['id'], 5, $twoDays);
    dsw_check('Bereits verfallene Serie erzeugt keinen Hinweis', daily_streak_warning($userC['id']) === null);

    dsw_set_streak($userC['id'], 5, null);
    dsw_check('Serie ohne Datum erzeugt keinen Hinweis', daily_streak_warning($userC['id']) === null);

    dsw_set_streak($userA['id'], 5, $yesterday);
    $activeSession = dsw_open_attempt($userA['id'], 'wordle', 'active', $today);
    $warnOpen = daily_streak_warning($userA['id']);
    dsw_check('Laufender Versuch wird als Fortsetzen angeboten',
        is_array($warnOpen)
        && ($warnOpen['attempt_game'] ?? '') === 'wordle'
        && ($warnOpen['attempt_label'] ?? '') === $wordleLabel
        && ($warnOpen['cta'] ?? '') === 'Versuch fortsetzen'
        && ($warnOpen['url'] ?? '') === game_url('wordle') . '?daily=1',
        json_encode($warnOpen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    dbq('UPDATE game_sessions SET status = "finished", finished_at = NOW() WHERE id = ?', [$activeSession]);
    $warnStale = daily_streak_warning($userA['id']);
    dsw_check('Bereits abgerechnete Session gilt nicht als laufender Versuch',
        is_array($warnStale)
        && array_key_exists('attempt_game', $warnStale) && $warnStale['attempt_game'] === null
        && ($warnStale['cta'] ?? '') === 'Serie retten',
        json_encode($warnStale, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    dsw_clear_attempt($userA['id'], 'wordle', $today);

    echo "\nFunktion daily_streak()\n";

    $noStreak = daily_streak($userB['id']);
    dsw_check('Ohne Serienzeile gilt Serie 0',
        $noStreak === ['current' => 0, 'longest' => 0, 'last_date' => null],
        json_encode($noStreak));

    dsw_set_streak($userA['id'], 5, $today, 7);
    $streakToday = daily_streak($userA['id']);
    dsw_check('Heute abgeschlossene Serie bleibt aktuell',
        $streakToday['current'] === 5 && $streakToday['longest'] === 7 && $streakToday['last_date'] === $today,
        json_encode($streakToday));

    dsw_set_streak($userA['id'], 5, $yesterday, 7);
    $streakYesterday = daily_streak($userA['id']);
    dsw_check('Serie vom Vortag zählt noch bis Mitternacht',
        $streakYesterday['current'] === 5 && $streakYesterday['longest'] === 7,
        json_encode($streakYesterday));

    dsw_set_streak($userA['id'], 5, $twoDays, 9);
    $streakExpired = daily_streak($userA['id']);
    dsw_check('Verfallene Serie zählt als 0, längste Serie bleibt erhalten',
        $streakExpired['current'] === 0 && $streakExpired['longest'] === 9 && $streakExpired['last_date'] === $twoDays,
        json_encode($streakExpired));

    dsw_set_streak($userA['id'], 4, null, 6);
    $streakNoDate = daily_streak($userA['id']);
    dsw_check('Serie ohne Datum zählt als 0, längste Serie bleibt erhalten',
        $streakNoDate['current'] === 0 && $streakNoDate['longest'] === 6 && $streakNoDate['last_date'] === null,
        json_encode($streakNoDate));

    dsw_check('SQL-Ausdruck für die aktuelle Serie liefert bei verfallenem Datum 0',
        (int)db_val(
            'SELECT ' . daily_streak_sql_current('ds') . ' FROM user_daily_streaks ds WHERE ds.user_id = ?',
            [$userA['id']]
        ) === 0);
    dsw_set_streak($userA['id'], 5, $yesterday, 9);
    dsw_check('SQL-Ausdruck für die aktuelle Serie liefert bei Datum von gestern den Stand',
        (int)db_val(
            'SELECT ' . daily_streak_sql_current('ds') . ' FROM user_daily_streaks ds WHERE ds.user_id = ?',
            [$userA['id']]
        ) === 5);

    echo "\nHTTP-Anzeige\n";
    $clientA = new DswClient($baseUrl);
    dsw_check('Testkonto A meldet sich an', $clientA->login($userA['username'], DSW_PASSWORD), $clientA->error());
    $clientB = new DswClient($baseUrl);
    dsw_check('Testkonto B meldet sich an', $clientB->login($userB['username'], DSW_PASSWORD), $clientB->error());
    $guest = new DswClient($baseUrl);

    dsw_set_streak($userA['id'], 5, $yesterday);
    $profile = $clientA->request('GET', '/profile.php');
    dsw_check('Profil zeigt den Serien-Hinweis mit Text, Restzeit und Daily-Link',
        $profile['code'] === 200
        && str_contains($profile['body'], 'id="streak-warning"')
        && str_contains($profile['body'], 'Deine Serie von 5 Tagen läuft heute um Mitternacht ab.')
        && str_contains($profile['body'], 'Du hast heute noch keine Tages-Challenge gespielt. Spiel eine, um die Serie zu halten.')
        && preg_match('~data-countdown data-ends-in="\d+"~', $profile['body']) === 1
        && str_contains($profile['body'], 'class="btn btn-primary btn-sm streak-warning-cta"')
        && str_ends_with(dsw_cta_href($profile['body']), '/daily.php')
        && preg_match('~<a[^>]*streak-warning-cta[^>]*>.*?Serie retten~su', $profile['body']) === 1,
        'HTTP ' . $profile['code'] . ' href=' . dsw_cta_href($profile['body']));
    dsw_check('Profil lädt daily.js für den Countdown des Hinweises',
        preg_match('~<script src="[^"]*assets/js/daily\.js(?:\?v=\d+)?"~', $profile['body']) === 1);
    dsw_check('Profil zeigt den kompakten Serien-Pill in der Navigation',
        str_contains($profile['body'], 'id="nav-streak"')
        && str_ends_with(dsw_nav_streak_href($profile['body']), '/daily.php')
        && str_contains($profile['body'], 'aria-label="Serie retten – deine Serie von 5 Tagen läuft heute um Mitternacht ab"'),
        'href=' . dsw_nav_streak_href($profile['body']));

    $games = $clientA->request('GET', '/games.php');
    dsw_check('Spieleübersicht zeigt den Serien-Hinweis',
        $games['code'] === 200
        && str_contains($games['body'], 'id="streak-warning"')
        && str_contains($games['body'], 'id="nav-streak"')
        && str_contains($games['body'], 'Deine Serie von 5 Tagen'),
        'HTTP ' . $games['code']);

    $home = $clientA->request('GET', '/index.php');
    dsw_check('Startseite zeigt den Serien-Hinweis für angemeldete Konten',
        $home['code'] === 200
        && str_contains($home['body'], 'id="streak-warning"')
        && str_contains($home['body'], 'id="nav-streak"'),
        'HTTP ' . $home['code']);
    dsw_check('Startseite lädt daily.js nur wegen des Hinweises',
        preg_match('~<script src="[^"]*assets/js/daily\.js(?:\?v=\d+)?"~', $home['body']) === 1,
        'daily.js fehlt auf index.php');

    $board = $clientA->request('GET', '/leaderboard.php');
    dsw_check('Rangliste zeigt den Serien-Hinweis',
        $board['code'] === 200 && str_contains($board['body'], 'id="streak-warning"'),
        'HTTP ' . $board['code']);

    $daily = $clientA->request('GET', '/daily.php');
    dsw_check('Daily-Seite zeigt weder Banner noch Serien-Pill',
        $daily['code'] === 200
        && !str_contains($daily['body'], 'id="streak-warning"')
        && !str_contains($daily['body'], 'id="nav-streak"')
        && str_contains($daily['body'], 'Tage Serie'),
        'HTTP ' . $daily['code']);

    $wordlePage = $clientA->request('GET', '/games/wordle/');
    dsw_check('Spielseite zeigt nur den Navigations-Pill statt des Banners',
        $wordlePage['code'] === 200
        && !str_contains($wordlePage['body'], 'id="streak-warning"')
        && str_contains($wordlePage['body'], 'id="nav-streak"')
        && str_ends_with(dsw_nav_streak_href($wordlePage['body']), '/daily.php'),
        'HTTP ' . $wordlePage['code'] . ' href=' . dsw_nav_streak_href($wordlePage['body']));

    $guestHome = $guest->request('GET', '/index.php');
    $guestGames = $guest->request('GET', '/games.php');
    dsw_check('Gäste sehen weder Hinweis noch Serien-Pill und laden kein daily.js',
        $guestHome['code'] === 200 && !str_contains($guestHome['body'], 'id="streak-warning"')
        && !str_contains($guestHome['body'], 'id="nav-streak"')
        && !str_contains($guestHome['body'], 'assets/js/daily.js')
        && $guestGames['code'] === 200 && !str_contains($guestGames['body'], 'id="streak-warning"')
        && !str_contains($guestGames['body'], 'id="nav-streak"'),
        'HTTP ' . $guestHome['code'] . '/' . $guestGames['code']);

    $profileB = $clientB->request('GET', '/profile.php');
    dsw_check('Konto ohne Serie sieht weder Hinweis noch Serien-Pill',
        $profileB['code'] === 200 && !str_contains($profileB['body'], 'id="streak-warning"')
        && !str_contains($profileB['body'], 'id="nav-streak"'),
        'HTTP ' . $profileB['code']);

    dsw_set_streak($userA['id'], 1, $yesterday);
    $profileOne = $clientA->request('GET', '/profile.php');
    dsw_check('Einzahl heißt „1 Tag“',
        str_contains($profileOne['body'], 'Deine Serie von 1 Tag läuft heute um Mitternacht ab.'),
        dsw_cta_href($profileOne['body']));

    dsw_set_streak($userA['id'], 5, $yesterday);
    dsw_open_attempt($userA['id'], 'wordle', 'active', $today);
    $profileOpen = $clientA->request('GET', '/profile.php');
    dsw_check('Profil verlinkt einen laufenden Versuch zum Fortsetzen',
        str_contains($profileOpen['body'], 'Dein Versuch bei ' . e($wordleLabel) . ' läuft noch. Schließe ihn ab, um die Serie zu halten.')
        && preg_match('~<a[^>]*streak-warning-cta[^>]*>.*?Versuch fortsetzen~su', $profileOpen['body']) === 1
        && str_ends_with(dsw_cta_href($profileOpen['body']), '/games/wordle/?daily=1')
        && str_ends_with(dsw_nav_streak_href($profileOpen['body']), '/games/wordle/?daily=1'),
        'href=' . dsw_cta_href($profileOpen['body']) . ' nav=' . dsw_nav_streak_href($profileOpen['body']));
    $wordleOpen = $clientA->request('GET', '/games/wordle/');
    dsw_check('Auch der Navigations-Pill führt zum laufenden Versuch',
        $wordleOpen['code'] === 200
        && str_contains($wordleOpen['body'], 'id="nav-streak"')
        && !str_contains($wordleOpen['body'], 'id="streak-warning"')
        && str_ends_with(dsw_nav_streak_href($wordleOpen['body']), '/games/wordle/?daily=1'),
        'href=' . dsw_nav_streak_href($wordleOpen['body']));
    dsw_clear_attempt($userA['id'], 'wordle', $today);

    dsw_set_streak($userA['id'], 5, $today);
    $profileDone = $clientA->request('GET', '/profile.php');
    $gamesDone = $clientA->request('GET', '/games.php');
    $wordleDone = $clientA->request('GET', '/games/wordle/');
    dsw_check('Nach dem heutigen Abschluss verschwinden Hinweis und Serien-Pill',
        !str_contains($profileDone['body'], 'id="streak-warning"')
        && !str_contains($profileDone['body'], 'id="nav-streak"')
        && !str_contains($gamesDone['body'], 'id="streak-warning"')
        && !str_contains($gamesDone['body'], 'id="nav-streak"')
        && !str_contains($wordleDone['body'], 'id="nav-streak"'),
        'Profil=' . (str_contains($profileDone['body'], 'id="streak-warning"') ? 'ja' : 'nein'));

    dsw_set_streak($userA['id'], 5, $twoDays);
    $profileGone = $clientA->request('GET', '/profile.php');
    dsw_check('Verfallene Serie zeigt weder Hinweis noch Serien-Pill',
        !str_contains($profileGone['body'], 'id="streak-warning"')
        && !str_contains($profileGone['body'], 'id="nav-streak"'));

    dsw_set_streak($userA['id'], 0, $yesterday);
    $profileZero = $clientA->request('GET', '/profile.php');
    dsw_check('Serie 0 zeigt weder Hinweis noch Serien-Pill',
        !str_contains($profileZero['body'], 'id="streak-warning"')
        && !str_contains($profileZero['body'], 'id="nav-streak"'));

    echo "\nVerfallene Serie in den Anzeigen\n";

    dsw_set_streak($userA['id'], 5, $twoDays, 9);
    dsw_set_streak($userB['id'], 2, $today, 3);

    $profileExpired = $clientA->request('GET', '/profile.php');
    dsw_check('Profil zeigt eine verfallene Serie als 0 Tage',
        $profileExpired['code'] === 200
        && dsw_profile_streak($profileExpired['body']) === 0
        && !str_contains($profileExpired['body'], 'id="streak-warning"')
        && !str_contains($profileExpired['body'], 'id="nav-streak"'),
        'HTTP ' . $profileExpired['code'] . ' Serie=' . var_export(dsw_profile_streak($profileExpired['body']), true));

    $gamesExpired = $clientA->request('GET', '/games.php');
    dsw_check('Spieleübersicht zeigt eine verfallene Serie als 0 Tage',
        $gamesExpired['code'] === 200
        && dsw_games_streak($gamesExpired['body']) === 0
        && !str_contains($gamesExpired['body'], 'id="streak-warning"')
        && !str_contains($gamesExpired['body'], 'id="nav-streak"'),
        'HTTP ' . $gamesExpired['code'] . ' Serie=' . var_export(dsw_games_streak($gamesExpired['body']), true));

    $dailyExpired = $clientA->request('GET', '/daily.php');
    dsw_check('Daily-Seite zeigt die verfallene Serie als 0 und die längste Serie weiter an',
        $dailyExpired['code'] === 200
        && dsw_daily_value($dailyExpired['body'], 'Tage Serie') === 0
        && dsw_daily_value($dailyExpired['body'], 'Längste Serie') === 9,
        'HTTP ' . $dailyExpired['code']
        . ' Serie=' . var_export(dsw_daily_value($dailyExpired['body'], 'Tage Serie'), true)
        . ' Längste=' . var_export(dsw_daily_value($dailyExpired['body'], 'Längste Serie'), true));

    $apiExpired = $clientA->request('GET', '/api/daily.php');
    $apiStreak = json_decode($apiExpired['body'], true)['streak'] ?? null;
    dsw_check('API liefert die verfallene Serie als 0 und die längste Serie weiter',
        $apiExpired['code'] === 200
        && is_array($apiStreak)
        && (int)($apiStreak['current'] ?? -1) === 0
        && (int)($apiStreak['longest'] ?? -1) === 9
        && ($apiStreak['last_date'] ?? '') === $twoDays,
        'HTTP ' . $apiExpired['code'] . ' ' . json_encode($apiStreak));

    // Beide Konten sicher in die Top 100 heben, unabhängig von der Testdatenbank.
    $topPoints = min(2147483640, (int)db_val('SELECT COALESCE(MAX(total_points), 0) FROM user_stats') + 2);
    dbq('UPDATE user_stats SET total_points = ?, games_played = 1 WHERE user_id = ?', [$topPoints, $userA['id']]);
    dbq('UPDATE user_stats SET total_points = ?, games_played = 1 WHERE user_id = ?', [$topPoints - 1, $userB['id']]);
    $boardExpired = $clientB->request('GET', '/leaderboard.php?board=global&sort=streak&dir=desc');
    $rowA = dsw_lb_user_row($boardExpired['body'], $userA['username']);
    $rowB = dsw_lb_user_row($boardExpired['body'], $userB['username']);
    dsw_check('Rangliste zeigt die verfallene Serie als „–“ und sortiert sie hinter eine aktive Serie',
        $boardExpired['code'] === 200
        && $rowA !== null && ($rowA['cells'][5] ?? '') === '–'
        && $rowB !== null && ($rowB['cells'][5] ?? '') === '2'
        && $rowB['offset'] < $rowA['offset'],
        'HTTP ' . $boardExpired['code']
        . ' A=' . json_encode($rowA['cells'] ?? null, JSON_UNESCAPED_UNICODE)
        . ' B=' . json_encode($rowB['cells'] ?? null, JSON_UNESCAPED_UNICODE));

    dbq(
        'INSERT INTO friendships (user_id_a, user_id_b, status, responded_at) VALUES (?, ?, "accepted", NOW())',
        [$userA['id'], $userB['id']]
    );
    // Die Freundes-Rangliste listet nur Freunde: B sieht A, A sieht B.
    $friendsB = $clientB->request('GET', '/leaderboard.php?board=friends&sort=streak&dir=desc');
    $friendRowA = dsw_lb_user_row($friendsB['body'], $userA['username']);
    $friendsA = $clientA->request('GET', '/leaderboard.php?board=friends&sort=streak&dir=desc');
    $friendRowB = dsw_lb_user_row($friendsA['body'], $userB['username']);
    dsw_check('Freundes-Rangliste zeigt die verfallene Serie als „–“ und die aktive Serie mit Stand',
        $friendsB['code'] === 200 && $friendsA['code'] === 200
        && $friendRowA !== null && ($friendRowA['cells'][5] ?? '') === '–'
        && $friendRowB !== null && ($friendRowB['cells'][5] ?? '') === '2',
        'HTTP ' . $friendsB['code'] . '/' . $friendsA['code']
        . ' A=' . json_encode($friendRowA['cells'] ?? null, JSON_UNESCAPED_UNICODE)
        . ' B=' . json_encode($friendRowB['cells'] ?? null, JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) {
    dsw_check('Test ohne Ausnahme', false, $e->getMessage());
} finally {
    foreach ($createdIds as $id) {
        try {
            dbq('DELETE FROM users WHERE id = ?', [(int)$id]);
        } catch (Throwable $e) {
            // Shutdown-Funktion versucht es erneut.
        }
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Serien-Hinweis-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Serien-Hinweis-Prüfungen fehlgeschlagen.\n");
exit($failures === 0 ? 0 : 1);
