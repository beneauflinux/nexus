<?php
/**
 * Saison-Looks: Zeitfenster, Verdienst über Tages-Serie oder Saison-Aktionen,
 * dauerhafte Freischaltung, kein Kauf und die Anzeige in Shop und Tages-Challenge.
 * ============================================================================
 * Die Zeitfenster, Verdienstwege sowie Ansichtsmodell und Markup von
 * Shop-Karten und Tages-Streifen werden mit festen Daten geprüft, damit der
 * Test unabhängig vom Kalendertag dieselben Ergebnisse liefert – auch
 * außerhalb der Saison (Startdatum, Ziele, kein Fortschritt). Die
 * HTTP-Prüfungen kontrollieren die Saison-Sektion im Shop, den Streifen auf
 * der Tages-Challenge und – wenn heute eine Saison läuft – das Nachtragen
 * beim Öffnen der Seiten.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/season-looks-test.php [URL]
 *
 * Es werden ausschließlich Wegwerfkonten angelegt und im finally-Block
 * wieder gelöscht.
 */

declare(strict_types=1);

$baseUrl = rtrim((string)($argv[1] ?? (getenv('SEASON_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
test_guard('scripts/season-looks-test.php');

const SEASON_TEST_PASSWORD = 'SeasonTest123!';

$checks = 0;
$failures = 0;
$userIds = [];

function sl_check(string $label, bool $ok, string $detail = ''): void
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

/** Wegwerfkonto mit Profilwerten. @return array{id:int,username:string,password:string} */
function sl_user(string $tag = ''): array
{
    global $userIds;
    $tag = $tag !== '' ? $tag : 'u';
    $username = 'sl_' . $tag . '_' . bin2hex(random_bytes(4));
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(SEASON_TEST_PASSWORD, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, 0, 1)', [$id]);
    $userIds[] = $id;
    return ['id' => $id, 'username' => $username, 'password' => SEASON_TEST_PASSWORD];
}

/** Konto frisch aus der Datenbank laden. */
function sl_fetch(int $id): array
{
    store_clear_cache();
    $user = db_row(
        'SELECT u.*, s.total_points, s.points_spent, s.total_xp, s.level
           FROM users u JOIN user_stats s ON s.user_id = u.id WHERE u.id = ?',
        [$id]
    );
    if (!$user) throw new RuntimeException('Testkonto fehlt: ' . $id);
    $user['cosmetics'] = store_equipped($id);
    return $user;
}

function sl_streak(int $userId, int $current, string $lastDate): void
{
    dbq(
        'INSERT INTO user_daily_streaks (user_id, current_streak, longest_streak, last_date)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE current_streak = VALUES(current_streak), longest_streak = VALUES(longest_streak), last_date = VALUES(last_date)',
        [$userId, $current, $current, $lastDate]
    );
}

/** Gewertete Runde in game_scores anlegen. */
function sl_score(int $userId, int $gameId, string $createdAt, bool $won = false): void
{
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, variant, score_value, won, points_earned, xp_earned, created_at)
         VALUES (?, ?, "easy", "original", 100, ?, 10, 5, ?)',
        [$userId, $gameId, $won ? 1 : 0, $createdAt]
    );
}

/** Tages-Challenge-Versuch mit eigener Sitzung anlegen. */
function sl_daily(int $userId, int $gameId, string $date, bool $finished = true): void
{
    $token = bin2hex(random_bytes(32));
    dbq(
        'INSERT INTO game_sessions (user_id, game_id, difficulty, token, status, started_at, finished_at)
         VALUES (?, ?, "easy", ?, "finished", ?, ?)',
        [$userId, $gameId, $token, $date . ' 10:00:00', $finished ? $date . ' 10:05:00' : null]
    );
    $sessionId = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO daily_attempts (challenge_date, game_key, user_id, session_id, started_at, finished_at, score_value, points)
         VALUES (?, "maze", ?, ?, ?, ?, ?, ?)',
        [
            $date, $userId, $sessionId, $date . ' 10:00:00',
            $finished ? $date . ' 10:05:00' : null,
            $finished ? 60 : null,
            $finished ? 10 : null,
        ]
    );
}

function sl_entitlement_count(int $userId): int
{
    return (int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ?', [$userId]);
}

function sl_owns_all(int $userId, array $keys): bool
{
    foreach ($keys as $key) {
        if (!user_owns($userId, (string)$key)) return false;
    }
    return true;
}

/** HTTP-Client mit eigenem Cookie-Jar. */
final class SeasonClient
{
    private string $base;
    private string $jar;

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nxs_season_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    /** @return array{code:int, body:string, location:string} */
    public function request(string $method, string $path, ?array $form = null, bool $follow = true): array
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
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query((array)$form));
        }
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $location = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);
        return ['code' => $code, 'body' => is_string($raw) ? $raw : '', 'location' => $location];
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->request('GET', '/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) return false;
        $this->request('POST', '/login.php', [
            'csrf_token' => $m[1],
            'identity'   => $identity,
            'password'   => $password,
        ]);
        $dash = $this->request('GET', '/dashboard.php');
        return str_contains($dash['body'], '<meta name="csrf-token"');
    }
}

try {
    $pdo = db();
    $items = game_cosmetic_items();
    $defs = game_season_definitions();
    $gameId = (int)db_val('SELECT id FROM games WHERE game_key = "maze"');
    if ($gameId <= 0) $gameId = (int)db_val('SELECT id FROM games ORDER BY id LIMIT 1');

    // ------------------------------------------------------------ 1. Katalog
    echo "Katalog\n";
    sl_check('Drei Saisons in fester Reihenfolge: Winter, Halloween, Sommer',
        array_keys($defs) === ['winter', 'halloween', 'summer']);
    $defFailures = [];
    foreach ($defs as $seasonKey => $def) {
        if ((int)$def['streak_days'] !== 7) $defFailures[] = $seasonKey . ' Serie';
        if (count($def['items']) !== 3) $defFailures[] = $seasonKey . ' Looks';
        if (($def['actions']['rounds']['target'] ?? 0) !== 10
            || ($def['actions']['dailies']['target'] ?? 0) !== 3
            || ($def['actions']['wins']['target'] ?? 0) !== 5) {
            $defFailures[] = $seasonKey . ' Aktionen';
        }
        foreach ($def['items'] as $itemKey) {
            $item = $items[$itemKey] ?? null;
            if ($item === null) { $defFailures[] = $itemKey . ' fehlt'; continue; }
            if (($item['season'] ?? '') !== $seasonKey) $defFailures[] = $itemKey . ' season';
            if (($item['game_key'] ?? '') === '' || ($item['slot'] ?? '') === '') $defFailures[] = $itemKey . ' Slot';
            if (empty($item['earned_only']) || !empty($item['is_active'])) $defFailures[] = $itemKey . ' earned';
            if (!empty($item['unlock_achievement'])) $defFailures[] = $itemKey . ' Erfolg';
            if (($item['reward_hint'] ?? '') !== game_season_reward_hint((string)$seasonKey)
                || !str_contains((string)$item['reward_hint'], (string)$def['period'])) {
                $defFailures[] = $itemKey . ' Hinweis';
            }
        }
    }
    sl_check('Saison-Sets: je 3 Looks, 7 Tage Serie, Aktionen 10/3/5, verdient ohne Erfolg',
        $defFailures === [], implode(', ', $defFailures));
    sl_check('Aktions-Aufzählung und Belohnungshinweis nennen Ziele und Zeitraum',
        game_season_actions_text($defs['winter']) === '10 Runden spielen, 3 Tages-Challenges abschließen, 5 Partien gewinnen'
        && game_season_reward_hint('halloween') === 'Halloween-Set: 7 Tage Tages-Serie oder alle Halloween-Aktionen (10 Runden spielen, 3 Tages-Challenges abschließen, 5 Partien gewinnen; 1. – 31. Oktober)');

    $allSeasonItems = [];
    foreach ($defs as $def) foreach ($def['items'] as $itemKey) $allSeasonItems[] = (string)$itemKey;
    $catalogSeasonItems = [];
    foreach ($items as $itemKey => $item) {
        if ((string)($item['season'] ?? '') !== '') $catalogSeasonItems[] = (string)$itemKey;
    }
    sort($allSeasonItems);
    sort($catalogSeasonItems);
    sl_check('Katalog und Saison-Sets decken sich (9 Looks)', count($allSeasonItems) === 9 && $allSeasonItems === $catalogSeasonItems);

    $setLeak = [];
    foreach (store_set_catalog() as $setKey => $set) {
        foreach ((array)($set['items'] ?? []) as $part) {
            $partKey = (string)($part['key'] ?? '');
            if (in_array($partKey, $allSeasonItems, true)) $setLeak[] = $partKey . ' in ' . $setKey;
        }
    }
    sl_check('Saison-Looks stecken in keinem kaufbaren Set', $setLeak === [], implode(', ', $setLeak));
    sl_check('Saison-Look ist kein Set und nicht im Verkauf',
        store_set_item('maze_path_snow') === null
        && store_item('maze_path_snow') !== null
        && (string)(store_item('maze_path_snow')['season'] ?? '') === 'winter'
        && empty(store_item('maze_path_snow')['is_active'])
        && in_array('maze_path_snow', array_keys(store_earned_game_cosmetics()), true)
        && in_array('memory_cards_frost', array_keys(store_all_earned_cosmetics()), true));

    // ------------------------------------------------------------ 2. Zeitfenster
    echo "\nZeitfenster\n";
    $windowCases = [
        ['winter', '2025-12-01', '2025-12-01', '2026-02-28'],
        ['winter', '2026-01-15', '2025-12-01', '2026-02-28'],
        ['winter', '2026-02-28', '2025-12-01', '2026-02-28'],
        ['winter', '2027-12-31', '2027-12-01', '2028-02-29'],
        ['winter', '2028-02-29', '2027-12-01', '2028-02-29'],
        ['winter', '2026-03-01', null, null],
        ['winter', '2026-11-30', null, null],
        ['halloween', '2026-10-01', '2026-10-01', '2026-10-31'],
        ['halloween', '2026-10-31', '2026-10-01', '2026-10-31'],
        ['halloween', '2026-09-30', null, null],
        ['halloween', '2026-11-01', null, null],
        ['summer', '2026-06-01', '2026-06-01', '2026-08-31'],
        ['summer', '2026-07-15', '2026-06-01', '2026-08-31'],
        ['summer', '2026-08-31', '2026-06-01', '2026-08-31'],
        ['summer', '2026-05-31', null, null],
        ['summer', '2026-09-01', null, null],
    ];
    $windowFailures = [];
    foreach ($windowCases as [$key, $date, $start, $end]) {
        $window = game_season_window($key, $date);
        if ($start === null) {
            if ($window !== null) $windowFailures[] = "{$key} {$date} sollte offen sein";
            continue;
        }
        if ($window === null || $window['start'] !== $start || $window['end'] !== $end) {
            $windowFailures[] = "{$key} {$date}: " . ($window ? $window['start'] . '..' . $window['end'] : 'null');
        }
    }
    sl_check('Fenster: Winter inkl. Jahreswechsel und Schaltjahr, Halloween, Sommer', $windowFailures === [], implode(' | ', $windowFailures));

    $currentWinter = game_season_current('2026-12-31');
    $currentLeap = game_season_current('2028-01-10');
    sl_check('Laufende Saison: Winter über Silvester, Schaltjahr endet am 29. Februar',
        $currentWinter !== null && $currentWinter['season']['key'] === 'winter'
        && $currentWinter['window']['start'] === '2026-12-01' && $currentWinter['window']['end'] === '2027-02-28'
        && $currentLeap !== null && $currentLeap['window']['start'] === '2027-12-01'
        && $currentLeap['window']['end'] === '2028-02-29'
        && game_season_current('2026-11-30') === null && game_season_current('2026-03-01') === null);

    $nextCases = [
        ['2026-03-01', 'summer', '2026-06-01'],
        ['2026-05-31', 'summer', '2026-06-01'],
        ['2026-07-01', 'halloween', '2026-10-01'],
        ['2026-09-15', 'halloween', '2026-10-01'],
        ['2026-10-15', 'winter', '2026-12-01'],
        ['2026-11-05', 'winter', '2026-12-01'],
        ['2026-12-20', 'summer', '2027-06-01'],
        ['2027-02-28', 'summer', '2027-06-01'],
    ];
    $nextFailures = [];
    foreach ($nextCases as [$date, $key, $start]) {
        $next = game_season_next($date);
        if ($next === null || $next['key'] !== $key || $next['start'] !== $start) {
            $nextFailures[] = $date . ': ' . ($next ? $next['key'] . ' ' . $next['start'] : 'null');
        }
    }
    sl_check('Nächste Saison und Startdatum stimmen für jedes Datum', $nextFailures === [], implode(' | ', $nextFailures));
    sl_check('Startdatum und Zeitraum sind deutsch beschriftet',
        game_season_date_label('2026-06-01') === '1. Juni'
        && game_season_date_label('2026-10-01') === '1. Oktober'
        && game_season_date_label('2026-12-01') === '1. Dezember'
        && ($defs['winter']['period'] ?? '') === '1. Dezember – 28./29. Februar'
        && ($defs['halloween']['period'] ?? '') === '1. – 31. Oktober'
        && ($defs['summer']['period'] ?? '') === '1. Juni – 31. August');

    // ------------------------------------------------------------ 3. Verdienst über Tages-Serie
    echo "\nVerdienst über Tages-Serie\n";
    $winterKeys = $defs['winter']['items'];
    $streakUser = sl_user('streak');
    sl_streak($streakUser['id'], 7, '2026-01-15');
    $winterWindow = game_season_window('winter', '2026-01-15');
    $progress = game_season_progress_for_window($streakUser['id'], $winterWindow, '2026-01-15');
    sl_check('Serie: 7 aktive Tage erfüllen das Winter-Set ohne Aktionen',
        $progress['streak']['current'] === 7 && $progress['streak']['done'] === true
        && $progress['by_streak'] === true && $progress['by_actions'] === false && $progress['earned'] === true
        && $progress['actions']['rounds']['raw'] === 0);
    $unlocked = game_season_award($pdo, $streakUser['id'], '2026-01-15');
    sl_check('Serie: Winter-Set wird mit allen drei Looks freigeschaltet',
        count($unlocked) === 1 && $unlocked[0]['key'] === 'winter' && $unlocked[0]['name'] === 'Winter-Set'
        && count($unlocked[0]['items']) === 3 && sl_owns_all($streakUser['id'], $winterKeys),
        json_encode($unlocked));
    sl_check('Freischaltung ist dauerhaft und kostenlos (price_paid 0, kind cosmetic)',
        sl_entitlement_count($streakUser['id']) === 3
        && (int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND kind = "cosmetic" AND price_paid = 0', [$streakUser['id']]) === 3);
    sl_check('Kein Auto-Equip: verdiente Saison-Looks liegen nur im Inventar',
        (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ?', [$streakUser['id']]) === 0);
    $secondAward = game_season_award($pdo, $streakUser['id'], '2026-01-15');
    sl_check('Zweite Prüfung schaltet nichts doppelt frei', $secondAward === [] && sl_entitlement_count($streakUser['id']) === 3);
    $laterAward = game_season_award($pdo, $streakUser['id'], '2028-07-01');
    sl_check('Verdientes Set bleibt dauerhaft und wird später nicht erneut gemeldet',
        $laterAward === [] && sl_owns_all($streakUser['id'], $winterKeys));

    $equip = store_equip_cosmetic(sl_fetch($streakUser['id']), 'maze_path_snow');
    sl_check('Verdienter Saison-Look lässt sich anlegen',
        !empty($equip['ok']) && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "maze.path"', [$streakUser['id']]) === 'maze_path_snow',
        (string)($equip['error'] ?? ''));

    $buyUser = sl_user('buy');
    $buy = store_buy_entitlement(sl_fetch($buyUser['id']), 'maze_path_snow');
    sl_check('Saison-Look ist nicht kaufbar und nennt Tages-Serie/Aktionen als Weg',
        empty($buy['ok']) && str_contains((string)($buy['error'] ?? ''), 'Saison-Look')
        && str_contains((string)($buy['error'] ?? ''), 'Tages-Serie')
        && sl_entitlement_count($buyUser['id']) === 0
        && user_points_balance($buyUser['id']) === 0,
        (string)($buy['error'] ?? ''));

    $sixUser = sl_user('six');
    sl_streak($sixUser['id'], 6, '2026-01-15');
    $sixProgress = game_season_progress_for_window($sixUser['id'], $winterWindow, '2026-01-15');
    sl_check('Serie: 6 Tage reichen nicht',
        $sixProgress['streak']['current'] === 6 && $sixProgress['streak']['done'] === false
        && $sixProgress['earned'] === false
        && game_season_award($pdo, $sixUser['id'], '2026-01-15') === []
        && sl_entitlement_count($sixUser['id']) === 0);

    $oldStreakUser = sl_user('oldstreak');
    sl_streak($oldStreakUser['id'], 9, '2026-01-10');
    $oldProgress = game_season_progress_for_window($oldStreakUser['id'], $winterWindow, '2026-01-15');
    sl_check('Serie: länger als gestern zurückliegende Serie zählt nicht',
        $oldProgress['streak']['current'] === 0 && $oldProgress['earned'] === false
        && game_season_award($pdo, $oldStreakUser['id'], '2026-01-15') === []);

    $yesterdayUser = sl_user('yesterday');
    sl_streak($yesterdayUser['id'], 7, '2026-01-14');
    $yesterdayProgress = game_season_progress_for_window($yesterdayUser['id'], $winterWindow, '2026-01-15');
    sl_check('Serie: gestern gesicherte 7 Tage zählen heute noch',
        $yesterdayProgress['streak']['current'] === 7 && $yesterdayProgress['earned'] === true
        && count(game_season_award($pdo, $yesterdayUser['id'], '2026-01-15')) === 1);

    $offUser = sl_user('off');
    sl_streak($offUser['id'], 7, '2026-09-15');
    sl_check('Außerhalb der Saison wird nichts freigeschaltet',
        game_season_current('2026-09-15') === null
        && game_season_award($pdo, $offUser['id'], '2026-09-15') === []
        && sl_entitlement_count($offUser['id']) === 0);

    // ------------------------------------------------------------ 4. Verdienst über Aktionen
    echo "\nVerdienst über Aktionen\n";
    $actionUser = sl_user('actions');
    // 10 Runden im Fenster (5 davon Siege), je eine Runde davor und danach.
    for ($i = 0; $i < 10; $i++) {
        $day = sprintf('2026-01-%02d 12:00:00', 3 + $i);
        sl_score($actionUser['id'], $gameId, $day, $i < 5);
    }
    sl_score($actionUser['id'], $gameId, '2025-11-30 23:59:59', true);
    sl_score($actionUser['id'], $gameId, '2026-03-01 00:00:00', true);
    // 4 abgeschlossene Tages-Challenges im Fenster (inkl. letztem Wintertag),
    // eine offene im Fenster und eine außerhalb.
    sl_daily($actionUser['id'], $gameId, '2026-01-03');
    sl_daily($actionUser['id'], $gameId, '2026-01-04');
    sl_daily($actionUser['id'], $gameId, '2026-01-05');
    sl_daily($actionUser['id'], $gameId, '2026-01-06', false);
    sl_daily($actionUser['id'], $gameId, '2026-02-28');
    sl_daily($actionUser['id'], $gameId, '2026-03-01');

    $actionProgress = game_season_progress_for_window($actionUser['id'], $winterWindow, '2026-01-15');
    sl_check('Aktionen zählen nur Runden, Challenges und Siege im Saisonfenster',
        $actionProgress['by_streak'] === false
        && $actionProgress['actions']['rounds']['raw'] === 10
        && $actionProgress['actions']['dailies']['raw'] === 4
        && $actionProgress['actions']['dailies']['value'] === 3
        && $actionProgress['actions']['wins']['raw'] === 5
        && $actionProgress['by_actions'] === true && $actionProgress['earned'] === true,
        json_encode(array_map(static fn(array $a): array => [$a['raw'], $a['done']], $actionProgress['actions'])));
    $actionUnlocked = game_season_award($pdo, $actionUser['id'], '2026-01-15');
    sl_check('Aktionen: Winter-Set wird ohne Serie freigeschaltet',
        count($actionUnlocked) === 1 && $actionUnlocked[0]['key'] === 'winter'
        && sl_owns_all($actionUser['id'], $winterKeys));

    $partialUser = sl_user('partial');
    for ($i = 0; $i < 12; $i++) sl_score($partialUser['id'], $gameId, '2026-01-10 12:00:00', true);
    sl_daily($partialUser['id'], $gameId, '2026-01-10');
    sl_daily($partialUser['id'], $gameId, '2026-01-11');
    $partialProgress = game_season_progress_for_window($partialUser['id'], $winterWindow, '2026-01-15');
    sl_check('Zwei von drei Aktionen reichen nicht',
        $partialProgress['actions']['rounds']['done'] === true
        && $partialProgress['actions']['wins']['done'] === true
        && $partialProgress['actions']['dailies']['done'] === false
        && $partialProgress['earned'] === false
        && game_season_award($pdo, $partialUser['id'], '2026-01-15') === []
        && sl_entitlement_count($partialUser['id']) === 0);

    $summerUser = sl_user('summer');
    for ($i = 0; $i < 10; $i++) sl_score($summerUser['id'], $gameId, sprintf('2026-07-%02d 12:00:00', 1 + $i), $i < 5);
    sl_daily($summerUser['id'], $gameId, '2026-07-01');
    sl_daily($summerUser['id'], $gameId, '2026-07-02');
    sl_daily($summerUser['id'], $gameId, '2026-08-31');
    $summerUnlocked = game_season_award($pdo, $summerUser['id'], '2026-08-31');
    sl_check('Sommer-Aktionen schalten das Sommer-Set mit Strandbrett, Sonnenuntergang und Sonnen-Tastatur frei',
        count($summerUnlocked) === 1 && $summerUnlocked[0]['key'] === 'summer'
        && sl_owns_all($summerUser['id'], $defs['summer']['items']),
        json_encode($summerUnlocked));
    sl_check('Sommer-Set bleibt nach Saisonende erhalten, andere Saisons bleiben zu',
        game_season_award($pdo, $summerUser['id'], '2026-09-15') === []
        && sl_owns_all($summerUser['id'], $defs['summer']['items'])
        && !user_owns($summerUser['id'], 'maze_path_snow')
        && sl_entitlement_count($summerUser['id']) === 3);

    // ------------------------------------------------------------ 5. Saison-Ansicht mit festen Daten
    echo "\nSaison-Ansicht mit festen Daten\n";
    $viewUser = sl_user('view');
    $viewOwned = store_owned($viewUser['id']);

    $offDate = '2026-09-15';
    $offShop = game_season_view_models($viewUser['id'], $offDate, $viewOwned);
    $offModelsOk = array_keys($offShop) === ['winter', 'halloween', 'summer']
        && game_season_current($offDate) === null
        && ($offShop['winter']['current'] ?? null) === false
        && ($offShop['winter']['status'] ?? '') === 'upcoming'
        && ($offShop['winter']['window']['start'] ?? '') === '2026-12-01'
        && ($offShop['winter']['window']['end'] ?? '') === '2027-02-28'
        && ($offShop['halloween']['current'] ?? null) === false
        && ($offShop['halloween']['status'] ?? '') === 'upcoming'
        && ($offShop['halloween']['window']['start'] ?? '') === '2026-10-01'
        && ($offShop['halloween']['window']['end'] ?? '') === '2026-10-31'
        && ($offShop['summer']['current'] ?? null) === false
        && ($offShop['summer']['status'] ?? '') === 'upcoming'
        && ($offShop['summer']['window']['start'] ?? '') === '2027-06-01'
        && ($offShop['summer']['window']['end'] ?? '') === '2027-08-31'
        && array_key_exists('progress', $offShop['winter']) && $offShop['winter']['progress'] === null
        && array_key_exists('progress', $offShop['halloween']) && $offShop['halloween']['progress'] === null
        && array_key_exists('progress', $offShop['summer']) && $offShop['summer']['progress'] === null
        && ($offShop['halloween']['item_count'] ?? 0) === 3
        && ($offShop['halloween']['owned_count'] ?? -1) === 0
        && ($offShop['halloween']['owned_items'] ?? null) === []
        && ($offShop['halloween']['owned'] ?? null) === false;
    sl_check('Außerhalb der Saison: Shop-Ansichtsmodell liefert alle drei Saisons als kommend, ohne Fortschritt', $offModelsOk);

    $nextViewCases = [
        ['2026-09-15', 'halloween', 'Halloween-Set', '2026-10-01', '1. Oktober'],
        ['2026-04-01', 'summer', 'Sommer-Set', '2026-06-01', '1. Juni'],
        ['2026-11-15', 'winter', 'Winter-Set', '2026-12-01', '1. Dezember'],
    ];
    $offDailyFailures = [];
    foreach ($nextViewCases as [$day, $key, $name, $start, $startLabel]) {
        $dailyModels = game_season_view_models($viewUser['id'], $day, $viewOwned, true);
        $model = reset($dailyModels) ?: null;
        if (count($dailyModels) !== 1 || $model === null
            || ($model['key'] ?? '') !== $key || ($model['season']['name'] ?? '') !== $name
            || ($model['current'] ?? null) !== false || ($model['status'] ?? '') !== 'upcoming'
            || ($model['window']['start'] ?? '') !== $start
            || !array_key_exists('progress', $model) || $model['progress'] !== null
            || ($model['owned'] ?? null) !== false || ($model['item_count'] ?? 0) !== 3) {
            $offDailyFailures[] = $day . ' Modell';
            continue;
        }
        $strip = game_season_render_strip($model);
        if (!str_contains($strip, 'class="season-strip is-next" id="daily-season"')
            || !str_contains($strip, 'Startet am ' . $startLabel)
            || !str_contains($strip, 'Ab dem <strong>' . $startLabel . '</strong>')
            || !str_contains($strip, '7 Tage Tages-Serie in Folge oder alle drei Saison-Aktionen (10 Runden spielen, 3 Tages-Challenges abschließen, 5 Partien gewinnen) erfüllen und 3 Looks dauerhaft sichern.')
            || !str_contains($strip, 'Saison-Sets')
            || !str_contains($strip, 'shop.php?tab=looks#shop-seasons')
            || str_contains($strip, 'season-strip-progress') || str_contains($strip, 'season-bar')
            || str_contains($strip, 'is-current')
            || str_contains($strip, 'Saison läuft') || str_contains($strip, 'Set freigeschaltet')) {
            $offDailyFailures[] = $day . ' HTML';
        }
    }
    sl_check('Außerhalb der Saison: Tages-Streifen zeigt die nächste Saison mit Startdatum, Zielen und ohne Fortschritt', $offDailyFailures === [], implode(' | ', $offDailyFailures));

    $offCards = game_season_render_cards($offShop);
    $offCardsOk = substr_count($offCards, 'class="season-card is-upcoming"') === 3
        && str_contains($offCards, 'class="season-card is-upcoming" id="season-winter"')
        && str_contains($offCards, 'class="season-card is-upcoming" id="season-halloween"')
        && str_contains($offCards, 'class="season-card is-upcoming" id="season-summer"')
        && substr_count($offCards, 'Startet am ') === 3
        && str_contains($offCards, 'Startet am 1. Oktober')
        && str_contains($offCards, 'Startet am 1. Dezember')
        && str_contains($offCards, 'Startet am 1. Juni')
        && str_contains($offCards, '1. Dezember – 28./29. Februar')
        && str_contains($offCards, '1. – 31. Oktober')
        && str_contains($offCards, '1. Juni – 31. August')
        && preg_match_all('/class="season-item(?: is-owned)?"/', $offCards) === 9
        && substr_count($offCards, 'Wird in der Saison verdient') === 9
        && substr_count($offCards, 'season-card-goals') === 3
        && substr_count($offCards, 'Eine Bedingung reicht: 7 Tage Tages-Serie oder alle drei Aktionen in der Saison.') === 3
        && substr_count($offCards, 'Runden spielen') === 3
        && substr_count($offCards, 'Tages-Challenges abschließen') === 3
        && substr_count($offCards, 'Partien gewinnen') === 3
        && substr_count($offCards, '>10<') === 3
        && substr_count($offCards, '>7 Tage<') === 3
        && !str_contains($offCards, 'Läuft gerade')
        && !str_contains($offCards, 'Freigeschaltet')
        && !str_contains($offCards, 'Noch offen')
        && !str_contains($offCards, 'season-bar')
        && !str_contains($offCards, 'Tages-Serie:');
    sl_check('Außerhalb der Saison: Shop-Karten zeigen Startdatum, Ziele und kein Fortschrittselement', $offCardsOk);

    $sixOwned = store_owned($sixUser['id']);
    $sixModels = game_season_view_models($sixUser['id'], '2026-01-15', $sixOwned);
    $sixDailyList = game_season_view_models($sixUser['id'], '2026-01-15', null, true);
    $sixDaily = reset($sixDailyList) ?: null;
    $winterModel = $sixModels['winter'] ?? null;
    sl_check('In der Saison: Ansichtsmodell markiert die laufende Saison mit Fortschritt, kommende als kommend',
        $winterModel !== null
        && ($winterModel['current'] ?? null) === true
        && ($winterModel['status'] ?? '') === 'active'
        && ($winterModel['owned'] ?? null) === false
        && ($winterModel['owned_items'] ?? null) === []
        && ($winterModel['item_count'] ?? 0) === 3
        && is_array($winterModel['progress'] ?? null)
        && (int)($winterModel['progress']['streak']['current'] ?? -1) === 6
        && (int)($winterModel['progress']['streak']['target'] ?? -1) === 7
        && ($sixModels['halloween']['current'] ?? null) === false
        && ($sixModels['halloween']['status'] ?? '') === 'upcoming'
        && ($sixModels['halloween']['window']['start'] ?? '') === '2026-10-01'
        && ($sixModels['summer']['status'] ?? '') === 'upcoming'
        && ($sixModels['summer']['window']['start'] ?? '') === '2026-06-01'
        && array_key_exists('progress', $sixModels['halloween']) && $sixModels['halloween']['progress'] === null
        && count($sixDailyList) === 1 && $sixDaily !== null
        && ($sixDaily['key'] ?? '') === 'winter'
        && ($sixDaily['current'] ?? null) === true
        && ($sixDaily['status'] ?? '') === 'active'
        && is_array($sixDaily['progress'] ?? null)
        && (int)($sixDaily['progress']['streak']['current'] ?? -1) === 6,
        json_encode(array_map(static fn(array $m): string => (string)$m['status'], $sixModels)));

    $streakModels = game_season_view_models($streakUser['id'], '2026-01-15');
    $streakDailyList = game_season_view_models($streakUser['id'], '2026-01-15', null, true);
    $streakDaily = reset($streakDailyList) ?: null;
    $streakWinter = $streakModels['winter'] ?? null;
    sl_check('Besitz: verdientes Winter-Set bleibt freigeschaltet (Shop ohne Fortschritt, Tages-Streifen mit Fortschritt)',
        $streakWinter !== null
        && ($streakWinter['current'] ?? null) === true
        && ($streakWinter['owned'] ?? null) === true
        && ($streakWinter['owned_count'] ?? 0) === 3
        && ($streakWinter['owned_items'] ?? []) === $winterKeys
        && ($streakWinter['status'] ?? '') === 'owned'
        && array_key_exists('progress', $streakWinter) && $streakWinter['progress'] === null
        && $streakDaily !== null
        && ($streakDaily['owned'] ?? null) === true
        && ($streakDaily['status'] ?? '') === 'owned'
        && ($streakDaily['owned_items'] ?? []) === $winterKeys
        && is_array($streakDaily['progress'] ?? null)
        && !empty($streakDaily['progress']['earned']));

    $summerOwned = store_owned($summerUser['id']);
    $ownedOffModels = game_season_view_models($summerUser['id'], $offDate, $summerOwned);
    $ownedOffCards = game_season_render_cards($ownedOffModels);
    $summerCard = '';
    $summerPos = strpos($ownedOffCards, 'id="season-summer"');
    if ($summerPos !== false) {
        $summerEnd = strpos($ownedOffCards, '</article>', $summerPos);
        $summerCard = substr($ownedOffCards, $summerPos, $summerEnd !== false ? $summerEnd - $summerPos : null);
    }
    sl_check('Außerhalb der Saison bleibt ein verdientes Set als „Freigeschaltet“ markiert, die anderen starten später',
        substr_count($ownedOffCards, 'class="season-card is-upcoming"') === 2
        && substr_count($ownedOffCards, 'class="season-card is-owned"') === 1
        && str_contains($ownedOffCards, 'class="season-card is-owned" id="season-summer"')
        && substr_count($ownedOffCards, 'Startet am ') === 2
        && substr_count($summerCard, 'class="season-item is-owned"') === 3
        && str_contains($summerCard, 'Freigeschaltet')
        && !str_contains($summerCard, 'season-card-progress')
        && !str_contains($summerCard, 'Startet am '),
        'owned=' . substr_count($ownedOffCards, 'class="season-card is-owned"')
            . ', upcoming=' . substr_count($ownedOffCards, 'class="season-card is-upcoming"'));

    $ownedNextList = game_season_view_models($summerUser['id'], '2027-04-01', $summerOwned, true);
    $ownedNext = reset($ownedNextList) ?: null;
    $ownedNextStrip = game_season_render_strip($ownedNext);
    sl_check('Außerhalb der Saison: Besitz der kommenden Saison zeigt „Set freigeschaltet“ statt Startdatum und Zielhinweis',
        $ownedNext !== null
        && ($ownedNext['key'] ?? '') === 'summer'
        && ($ownedNext['current'] ?? null) === false
        && ($ownedNext['owned'] ?? null) === true
        && ($ownedNext['status'] ?? '') === 'owned'
        && ($ownedNext['owned_items'] ?? []) === $defs['summer']['items']
        && array_key_exists('progress', $ownedNext) && $ownedNext['progress'] === null
        && str_contains($ownedNextStrip, 'class="season-strip is-next" id="daily-season"')
        && str_contains($ownedNextStrip, 'Sommer-Set')
        && str_contains($ownedNextStrip, '1. Juni – 31. August')
        && str_contains($ownedNextStrip, 'Set freigeschaltet')
        && str_contains($ownedNextStrip, 'Das Set ist dauerhaft freigeschaltet und liegt im Shop unter Spiel-Looks.')
        && !str_contains($ownedNextStrip, 'Startet am')
        && !str_contains($ownedNextStrip, 'Ab dem')
        && !str_contains($ownedNextStrip, 'Looks dauerhaft sichern')
        && !str_contains($ownedNextStrip, 'Saison läuft')
        && !str_contains($ownedNextStrip, 'season-strip-progress'),
        $ownedNextStrip === '' ? 'leer' : substr($ownedNextStrip, 0, 200));

    $activeCards = game_season_render_cards($sixModels);
    $sixCard = '';
    $winterPos = strpos($activeCards, 'id="season-winter"');
    if ($winterPos !== false) {
        $winterEnd = strpos($activeCards, '</article>', $winterPos);
        $sixCard = substr($activeCards, $winterPos, $winterEnd !== false ? $winterEnd - $winterPos : null);
    }
    sl_check('In der Saison: Shop-Karte zeigt „Läuft gerade“ mit Serienbalken und drei Aktionszeilen',
        substr_count($activeCards, 'class="season-card is-active"') === 1
        && str_contains($activeCards, 'class="season-card is-active" id="season-winter"')
        && substr_count($activeCards, 'Startet am ') === 2
        && str_contains($sixCard, 'Läuft gerade')
        && !str_contains($sixCard, 'season-card-goals')
        && str_contains($sixCard, 'class="season-card-progress"')
        && str_contains($sixCard, '6 / 7 Tage')
        && str_contains($sixCard, 'class="season-bar"')
        && str_contains($sixCard, 'width: 86%;')
        && str_contains($sixCard, '0 / 10') && str_contains($sixCard, '0 / 3') && str_contains($sixCard, '0 / 5')
        && str_contains($sixCard, 'Runden spielen')
        && str_contains($sixCard, 'Tages-Challenges abschließen')
        && str_contains($sixCard, 'Partien gewinnen'));

    $activeStrip = game_season_render_strip($sixDaily);
    sl_check('In der Saison: Tages-Streifen zeigt „Saison läuft“, Serie, Aktionen und Zielhinweis',
        str_contains($activeStrip, 'class="season-strip is-current" id="daily-season"')
        && str_contains($activeStrip, 'Winter-Set')
        && str_contains($activeStrip, '1. Dezember – 28./29. Februar')
        && str_contains($activeStrip, 'Saison läuft')
        && str_contains($activeStrip, 'class="season-strip-progress"')
        && str_contains($activeStrip, '6 / 7 Tage')
        && str_contains($activeStrip, '0/10') && str_contains($activeStrip, '0/3') && str_contains($activeStrip, '0/5')
        && str_contains($activeStrip, 'Verdiene alle 3 Saison-Looks über 7 Tage Tages-Serie in Folge oder alle drei Aktionen.'));

    $ownedStrip = game_season_render_strip($streakDaily);
    $ownedCurrentCards = game_season_render_cards($streakModels);
    $ownedWinterCard = '';
    $ownedWinterPos = strpos($ownedCurrentCards, 'id="season-winter"');
    if ($ownedWinterPos !== false) {
        $ownedWinterEnd = strpos($ownedCurrentCards, '</article>', $ownedWinterPos);
        $ownedWinterCard = substr($ownedCurrentCards, $ownedWinterPos, $ownedWinterEnd !== false ? $ownedWinterEnd - $ownedWinterPos : null);
    }
    sl_check('Freigeschaltetes Set: Karte zeigt „Freigeschaltet“ ohne Fortschritt, Tages-Streifen meldet „Set freigeschaltet“',
        str_contains($ownedCurrentCards, 'class="season-card is-owned" id="season-winter"')
        && str_contains($ownedWinterCard, 'Freigeschaltet')
        && !str_contains($ownedWinterCard, 'season-card-progress')
        && substr_count($ownedWinterCard, 'class="season-item is-owned"') === 3
        && str_contains($ownedStrip, 'Set freigeschaltet')
        && str_contains($ownedStrip, '7 / 7 Tage')
        && str_contains($ownedStrip, 'Das Set ist dauerhaft freigeschaltet und liegt im Shop unter Spiel-Looks.')
        && !str_contains($ownedStrip, 'Saison läuft'));

    sl_check('Leere Saison-Ansicht liefert leeres Markup (Schutz für Aufrufer)',
        game_season_render_cards([]) === '' && game_season_render_strip(null) === '');

    // ------------------------------------------------------------ 6. Kulanz und Silvester
    echo "\nKulanz und Jahreswechsel\n";
    $graceUser = sl_user('grace');
    sl_streak($graceUser['id'], 8, '2026-10-31');
    $graceUnlocked = game_season_award($pdo, $graceUser['id'], '2026-11-01');
    sl_check('Kulanz: am Tag nach Saisonende zählt die gestern gesicherte Serie fürs Halloween-Set',
        game_season_current('2026-11-01') === null
        && count($graceUnlocked) === 1 && $graceUnlocked[0]['key'] === 'halloween'
        && sl_owns_all($graceUser['id'], $defs['halloween']['items']),
        json_encode($graceUnlocked));

    $graceLateUser = sl_user('gracelate');
    sl_streak($graceLateUser['id'], 8, '2026-10-31');
    sl_check('Kulanz gilt nur einen Tag',
        game_season_award($pdo, $graceLateUser['id'], '2026-11-02') === []
        && sl_entitlement_count($graceLateUser['id']) === 0);

    $graceActionUser = sl_user('graceaction');
    for ($i = 0; $i < 10; $i++) sl_score($graceActionUser['id'], $gameId, sprintf('2026-10-%02d 12:00:00', 1 + $i), $i < 5);
    sl_daily($graceActionUser['id'], $gameId, '2026-10-29');
    sl_daily($graceActionUser['id'], $gameId, '2026-10-30');
    sl_daily($graceActionUser['id'], $gameId, '2026-10-31');
    $graceActionUnlocked = game_season_award($pdo, $graceActionUser['id'], '2026-11-01');
    sl_check('Kulanz: am 1. November zählen auch die Halloween-Aktionen noch',
        count($graceActionUnlocked) === 1 && $graceActionUnlocked[0]['key'] === 'halloween'
        && sl_owns_all($graceActionUser['id'], $defs['halloween']['items']));

    $newYearUser = sl_user('newyear');
    sl_streak($newYearUser['id'], 7, '2026-01-01');
    $newYearUnlocked = game_season_award($pdo, $newYearUser['id'], '2026-01-01');
    sl_check('Silvester: dieselbe Winter-Saison wird am 1. Januar nicht doppelt gemeldet',
        count($newYearUnlocked) === 1 && $newYearUnlocked[0]['key'] === 'winter'
        && sl_entitlement_count($newYearUser['id']) === 3,
        json_encode($newYearUnlocked));

    $badDateUser = sl_user('baddate');
    sl_streak($badDateUser['id'], 7, daily_today());
    sl_check('Ungültige Datumswerte fallen auf das heutige Datum zurück',
        game_season_date('2026-02-30') === daily_today() && game_season_date('egal') === daily_today()
        && game_season_date('2026-01-15') === '2026-01-15');
    game_season_award($pdo, $badDateUser['id'], '2026-13-40');
    $todaySeason = game_season_current(daily_today());
    sl_check('Ungültiges Bezugsdatum nutzt die echte laufende Saison',
        $todaySeason === null
            ? sl_entitlement_count($badDateUser['id']) === 0
            : sl_owns_all($badDateUser['id'], $todaySeason['season']['items']));

    sl_check('Sync für unbekannte Konten und leere Serien bricht nicht ab',
        game_season_sync(0) === [] && game_season_sync(999999999) === []
        && game_season_progress_for_window(0, $winterWindow, '2026-01-15')['earned'] === false);

    // ------------------------------------------------------------ 7. Verdrahtung
    echo "\nVerdrahtung\n";
    $scoringSrc = (string)file_get_contents(APP_ROOT . '/includes/scoring.php');
    $resultJs = (string)file_get_contents(APP_ROOT . '/assets/js/game-result.js');
    sl_check('Ergebnisantwort enthält season_unlocks (auch bei Wiederholung)',
        str_contains($scoringSrc, '$newSeasonUnlocks = game_season_award($pdo, (int)$user[\'id\'])')
        && substr_count($scoringSrc, "'season_unlocks' => array_values(\$newSeasonUnlocks)") >= 3
        && str_contains($scoringSrc, "'season_unlocks' => \$seasonUnlocks"));
    sl_check('Saison-Prüfung ist im Scoring abgesichert und läuft auch nach 1v1-Partien',
        str_contains($scoringSrc, "error_log('[GamingPlatform] season award: '")
        && str_contains($scoringSrc, '$seasonUnlocks = game_season_award($pdo, $uid);')
        && str_contains($scoringSrc, "'season_unlocks' => array_values(\$seasonUnlocks),"));
    sl_check('Ergebnis-Hub zeigt freigeschaltete Saison-Looks an, auch bei 0 Restpunkten',
        str_contains($resultJs, 'awarded.season_unlocks') && str_contains($resultJs, 'Saison-Look: <strong>')
        && str_contains($resultJs, 'if (!(awarded.points > 0)) return seasonHtml;'));

    $today = daily_today();
    $currentToday = game_season_current($today);
    // Echte Verdienstwege: nur prüfbar, wenn heute eine Saison läuft, weil
    // evaluate_and_award() und award_multiplayer_result() das echte Datum nutzen.
    if ($currentToday !== null) {
        $todayKeys = (array)$currentToday['season']['items'];
        $todayKey = (string)$currentToday['season']['key'];

        // Gewertete Runde über evaluate_and_award(): Konto mit 7-Tage-Serie
        // schließt eine echte Block-Blast-Session ab.
        $roundUser = sl_user('round');
        sl_streak($roundUser['id'], 7, $today);
        $roundGameId = (int)db_val('SELECT id FROM games WHERE game_key = "blockblast"');
        $roundToken = bin2hex(random_bytes(32));
        dbq(
            'INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
             VALUES (?, ?, "medium", ?, ?, DATE_SUB(NOW(), INTERVAL 10 SECOND), "active")',
            [$roundUser['id'], $roundGameId, $roundToken, json_encode([
                'board' => array_fill(0, 8, array_fill(0, 8, 0)),
                'score' => 100,
                'lines' => 1,
                'pieces' => 1,
                'max_clear' => 1,
            ])]
        );
        $previousSession = $_SESSION ?? null;
        $previousCsrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        $_SESSION['user_id'] = $roundUser['id'];
        $_SESSION['csrf_token'] = $roundCsrf = bin2hex(random_bytes(32));
        $_SERVER['HTTP_X_CSRF_TOKEN'] = $roundCsrf;
        $roundResponse = evaluate_and_award($roundToken, []);
        $roundUnlocks = $roundResponse['season_unlocks'] ?? null;
        sl_check('Gewertete Runde schaltet das Saison-Set frei und meldet es in season_unlocks',
            ($roundResponse['ok'] ?? false) === true
            && is_array($roundUnlocks) && count($roundUnlocks) === 1
            && ($roundUnlocks[0]['key'] ?? '') === $todayKey
            && count($roundUnlocks[0]['items'] ?? []) === 3
            && sl_owns_all($roundUser['id'], $todayKeys),
            json_encode($roundUnlocks ?? $roundResponse, JSON_UNESCAPED_UNICODE));
        $_SESSION = $previousSession ?? [];
        if ($previousCsrf === null) unset($_SERVER['HTTP_X_CSRF_TOKEN']);
        else $_SERVER['HTTP_X_CSRF_TOKEN'] = $previousCsrf;

        // 1v1: award_multiplayer_result() prüft den Sieger mit aktiver Serie.
        // Der Aufruf läuft in einer Transaktion, die danach zurückgerollt wird.
        $duelWin = sl_user('duelwin');
        $duelLose = sl_user('duellose');
        sl_streak($duelWin['id'], 7, $today);
        $duelGameId = (int)db_val('SELECT id FROM games WHERE game_key = "tic-tac-toe"');
        $duelAwards = [];
        $duelError = '';
        $pdo->beginTransaction();
        try {
            $duelAwards = award_multiplayer_result(
                $pdo, $duelGameId, 'tic-tac-toe', 'Tic-Tac-Toe',
                [$duelWin['id'], $duelLose['id']], $duelWin['id'], ['difficulty' => 'medium']
            );
        } catch (Throwable $e) {
            $duelError = $e->getMessage();
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
        sl_check('1v1: Sieg mit aktiver Serie liefert season_unlocks für den Sieger',
            $duelError === ''
            && ($duelAwards[$duelWin['id']]['season_unlocks'][0]['key'] ?? '') === $todayKey
            && count($duelAwards[$duelWin['id']]['season_unlocks'][0]['items'] ?? []) === 3
            && ($duelAwards[$duelLose['id']]['season_unlocks'] ?? null) === [],
            $duelError !== '' ? $duelError : json_encode($duelAwards, JSON_UNESCAPED_UNICODE));
        sl_check('1v1: Saison-Prüfung bleibt in der Partie-Transaktion (Rollback hinterlässt keinen Besitz)',
            !sl_owns_all($duelWin['id'], $todayKeys) && sl_entitlement_count($duelWin['id']) === 0
            && sl_entitlement_count($duelLose['id']) === 0);
    }

    // ------------------------------------------------------------ 8. Shop und Tages-Challenge (HTTP)
    echo "\nShop und Tages-Challenge (HTTP)\n";

    $httpUser = sl_user('http');
    $shopClient = new SeasonClient($baseUrl);
    sl_check('Testkonto kann sich anmelden', $shopClient->login($httpUser['username'], SEASON_TEST_PASSWORD));
    $shop = $shopClient->request('GET', '/shop.php?tab=looks');
    $shopHtml = $shop['body'];
    sl_check('Looks-Tab zeigt die Saison-Sets mit drei Karten',
        $shop['code'] === 200
        && str_contains($shopHtml, 'id="shop-seasons"')
        && str_contains($shopHtml, 'Saison-Sets')
        && str_contains($shopHtml, 'id="season-winter"')
        && str_contains($shopHtml, 'id="season-halloween"')
        && str_contains($shopHtml, 'id="season-summer"')
        && substr_count($shopHtml, 'class="season-card ') === 3
        && preg_match_all('/class="season-item(?: is-owned)?"/', $shopHtml) === 9,
        'HTTP ' . $shop['code'] . ', Karten=' . substr_count($shopHtml, 'class="season-card ')
            . ', Looks=' . preg_match_all('/class="season-item(?: is-owned)?"/', $shopHtml));
    sl_check('Saison-Karten nennen Zeitraum, Beschreibung und Look-Namen',
        str_contains($shopHtml, '1. Dezember – 28./29. Februar')
        && str_contains($shopHtml, '1. – 31. Oktober')
        && str_contains($shopHtml, '1. Juni – 31. August')
        && str_contains($shopHtml, 'Frost-Karten') && str_contains($shopHtml, 'Schnee-Weg')
        && str_contains($shopHtml, 'Frost-Kacheln') && str_contains($shopHtml, 'Kürbis-Zeichen')
        && str_contains($shopHtml, 'Kürbis-Kacheln') && str_contains($shopHtml, 'Geisterbrett')
        && str_contains($shopHtml, 'Strandbrett') && str_contains($shopHtml, 'Sonnenuntergangs-Brett')
        && str_contains($shopHtml, 'Sonnen-Tastatur'));
    if ($currentToday !== null) {
        $currentKey = (string)$currentToday['season']['key'];
        sl_check('Laufende Saison ist im Shop als aktiv oder freigeschaltet markiert',
            preg_match('/id="season-' . preg_quote($currentKey, '/') . '"[^>]*>.*?Läuft gerade|id="season-' . preg_quote($currentKey, '/') . '"[^>]*>.*?Freigeschaltet/s', $shopHtml) === 1);
        sl_check('Laufende Saison zeigt Fortschritt mit Tages-Serie und drei Aktionen',
            str_contains($shopHtml, 'Tages-Serie') && str_contains($shopHtml, '0 / 7 Tage')
            && str_contains($shopHtml, 'Runden spielen') && str_contains($shopHtml, 'Tages-Challenges abschließen')
            && str_contains($shopHtml, 'Partien gewinnen')
            && str_contains($shopHtml, '0 / 10') && str_contains($shopHtml, '0 / 3') && str_contains($shopHtml, '0 / 5'));
    } else {
        sl_check('Außerhalb der Saison zeigen alle Karten ihr Startdatum',
            substr_count($shopHtml, 'Startet am') === 3);
    }
    sl_check('Jede Saison-Karte nennt Tages-Serie-Ziel und alle drei Aktionen (auch kommende Saisons)',
        substr_count($shopHtml, 'Runden spielen') === 3
        && substr_count($shopHtml, 'Tages-Challenges abschließen') === 3
        && substr_count($shopHtml, 'Partien gewinnen') === 3
        && substr_count($shopHtml, 'Tage Tages-Serie oder alle drei Aktionen') === 3,
        'Runden=' . substr_count($shopHtml, 'Runden spielen') . ', Challenges=' . substr_count($shopHtml, 'Tages-Challenges abschließen')
            . ', Siege=' . substr_count($shopHtml, 'Partien gewinnen') . ', Hinweise=' . substr_count($shopHtml, 'Tage Tages-Serie oder alle drei Aktionen'));
    sl_check('Looks-Tab trennt Saison-Sets von den kaufbaren Looks und zeigt keine Kaufknöpfe für Saison-Looks',
        stripos($shopHtml, 'id="shop-seasons"') < stripos($shopHtml, 'looks-overview')
        && !str_contains($shopHtml, 'name="item" value="maze_path_snow"')
        && !str_contains($shopHtml, 'name="item" value="wordle_keyboard_sun"'));
    sl_check('Andere Looks-Tabs zeigen die Saison-Sektion nicht',
        !str_contains($shopClient->request('GET', '/shop.php?tab=looks&game=maze')['body'], 'id="shop-seasons"'));

    $shopStyle = $shopClient->request('GET', '/shop.php?tab=style')['body'];
    sl_check('Style-Tab listet die Saison-Looks unter den verdienten Belohnungen',
        str_contains($shopStyle, 'id="item-maze_path_snow"')
        && str_contains($shopStyle, 'id="item-memory_cards_frost"')
        && str_contains($shopStyle, 'id="item-wordle_keyboard_sun"')
        && str_contains($shopStyle, '7 Tage Tages-Serie oder alle Winter-Aktionen')
        && str_contains($shopStyle, '10 Runden spielen, 3 Tages-Challenges abschließen, 5 Partien gewinnen; 1. Dezember – 28./29. Februar'));
    sl_check('Gesperrte Saison-Looks nennen Tages-Serie/Aktionen statt eines Erfolgs',
        str_contains($shopStyle, 'Wird über Tages-Serie oder Saison-Aktionen automatisch freigeschaltet.')
        && str_contains($shopStyle, 'durch Erfolge oder Saison-Aktionen bekommst'));

    $daily = $shopClient->request('GET', '/daily.php');
    $dailyHtml = $daily['body'];
    sl_check('Tages-Challenge zeigt den Saison-Streifen mit Link auf die Saison-Sets',
        $daily['code'] === 200
        && str_contains($dailyHtml, 'id="daily-season"')
        && str_contains($dailyHtml, 'shop.php?tab=looks#shop-seasons'));
    if ($currentToday !== null) {
        sl_check('Tages-Challenge zeigt die laufende Saison mit Serie und Aktionen',
            str_contains($dailyHtml, (string)$currentToday['season']['name'])
            && (str_contains($dailyHtml, 'Saison läuft') || str_contains($dailyHtml, 'Set freigeschaltet'))
            && str_contains($dailyHtml, 'Tages-Serie') && str_contains($dailyHtml, '/ 7 Tage')
            && str_contains($dailyHtml, 'Runden spielen') && str_contains($dailyHtml, 'Partien gewinnen'));
    } else {
        sl_check('Tages-Challenge zeigt außerhalb der Saison die nächste Saison mit Startdatum und Aktionszielen',
            str_contains($dailyHtml, 'Startet am')
            && str_contains($dailyHtml, (string)(game_season_next($today)['season']['name'] ?? 'keine'))
            && str_contains($dailyHtml, '10 Runden spielen, 3 Tages-Challenges abschließen, 5 Partien gewinnen'));
    }
    sl_check('Tages-Streifen nennt die drei Aktionen genau einmal',
        substr_count($dailyHtml, 'Partien gewinnen') === 1
        && substr_count($dailyHtml, 'Tages-Challenges abschließen') === 1);

    // Nachtragen beim Öffnen: Serie auf 7 Tage setzen und Seite laden. Das
    // greift nur, wenn heute eine Saison läuft; außerhalb der Saison bleibt
    // nur die Anzeige-Prüfung oben.
    if ($currentToday !== null) {
        $currentKeys = (array)$currentToday['season']['items'];
        $currentKey = (string)$currentToday['season']['key'];
        $day = $today;

        $shopSyncUser = sl_user('shopsync');
        sl_streak($shopSyncUser['id'], 7, $day);
        $syncClient = new SeasonClient($baseUrl);
        $syncClient->login($shopSyncUser['username'], SEASON_TEST_PASSWORD);
        $syncShop = $syncClient->request('GET', '/shop.php?tab=looks')['body'];
        sl_check('Shop trägt fällige Saison-Looks beim Öffnen nach und meldet sie',
            sl_owns_all($shopSyncUser['id'], $currentKeys)
            && str_contains($syncShop, 'Saison-Look freigeschaltet')
            && str_contains($syncShop, 'id="shop-flash"'),
            'Besitz=' . sl_entitlement_count($shopSyncUser['id']));
        sl_check('Nach dem Nachtragen zeigt die Karte „Freigeschaltet“ und keine offenen Aktionen mehr',
            preg_match('/class="season-card is-owned" id="season-' . preg_quote($currentKey, '/') . '"/', $syncShop) === 1
            && !str_contains(substr($syncShop, (int)strpos($syncShop, 'id="season-' . $currentKey . '"'), 4000), 'class="season-card-progress"'));

        $dailySyncUser = sl_user('dailysync');
        sl_streak($dailySyncUser['id'], 7, $day);
        $dailyClient = new SeasonClient($baseUrl);
        $dailyClient->login($dailySyncUser['username'], SEASON_TEST_PASSWORD);
        $syncDaily = $dailyClient->request('GET', '/daily.php')['body'];
        sl_check('Tages-Challenge trägt fällige Saison-Looks beim Öffnen nach und meldet sie',
            sl_owns_all($dailySyncUser['id'], $currentKeys)
            && str_contains($syncDaily, 'Saison-Look freigeschaltet')
            && str_contains($syncDaily, 'Set freigeschaltet'));
    }

    // ------------------------------------------------------------ 9. Reihenfolge der Looks in der Antwort
    echo "\nReihenfolge der Looks\n";
    $expectedGames = [
        'winter' => ['memory', 'maze', 'minesweeper'],
        'halloween' => ['tic-tac-toe', 'wordle', 'connect-tracks'],
        'summer' => ['g2048', 'connect-four', 'wordle'],
    ];
    $gameOrderOk = true;
    foreach ($expectedGames as $seasonKey => $games) {
        $actual = array_map(static fn(string $key): string => (string)($items[$key]['game_key'] ?? ''), $defs[$seasonKey]['items']);
        if ($actual !== $games) $gameOrderOk = false;
    }
    sl_check('Jedes Saison-Set verteilt seine drei Looks auf drei verschiedene Spiele', $gameOrderOk);
} catch (Throwable $e) {
    $failures++;
    echo '  ✗ Unerwarteter Fehler: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
} finally {
    foreach (array_reverse($userIds) as $userId) {
        try {
            dbq('DELETE FROM users WHERE id = ?', [(int)$userId]);
        } catch (Throwable $e) {
            echo '  ! Aufräumen fehlgeschlagen für Konto ' . (int)$userId . ': ' . $e->getMessage() . "\n";
        }
    }
}

echo "\nSaison-Looks: {$checks} Prüfungen, {$failures} Fehler.\n";
exit($failures === 0 ? 0 : 1);
