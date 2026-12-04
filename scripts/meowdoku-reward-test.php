<?php
/**
 * NEXUS Arcade – Regressionstest für Kronendoku-Belohnungen
 * ============================================================================
 * Prüft am echten Schema, dass ein gelöstes Rätsel seine Belohnung sofort
 * gutschreibt und die Endwertung diesen Betrag nicht ein zweites Mal zahlt.
 *
 * Der Test läuft in einer Transaktion und macht am Ende alles rückgängig –
 * es bleiben keine Testkonten oder Spieldaten zurück.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/meowdoku-reward-test.php
 * Exit-Code 0 = alle Prüfungen bestanden.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/meowdoku-reward-test.php');

$failures = 0;
$checks = 0;

function check(bool $ok, string $label, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failures++;
    echo "  ✗ {$label}" . ($detail !== '' ? " – {$detail}" : '') . "\n";
}

/** Kleiner HTTP-Client mit eigener Session für den echten API-Pfad. */
final class RewardHttpClient
{
    private string $base;
    private string $jar;
    private string $csrf = '';
    private string $lastError = '';

    public function __construct(string $base)
    {
        $this->base = rtrim($base, '/');
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'mk_reward_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    public function error(): string
    {
        return $this->lastError;
    }

    /** @return array{code:int,body:string} */
    public function request(string $method, string $path, $body = null, bool $jsonBody = false): array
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
            if ($jsonBody) {
                $headers[] = 'Content-Type: application/json';
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
            } else {
                curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : (string)$body);
            }
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $this->lastError = $raw === false ? (string)curl_error($ch) : '';
        curl_close($ch);
        return ['code' => $code, 'body' => is_string($raw) ? $raw : ''];
    }

    public function api(string $path, ?array $payload = null): array
    {
        $res = $this->request('POST', $path, $payload, $payload !== null);
        $json = json_decode($res['body'], true);
        if (!is_array($json)) {
            $this->lastError = 'Ungültige Antwort (HTTP ' . $res['code'] . ')';
            return ['ok' => false, 'error' => $this->lastError];
        }
        $json['__status'] = $res['code'];
        return $json;
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->request('GET', '/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) {
            $this->lastError = 'CSRF-Feld auf login.php nicht gefunden (HTTP ' . $page['code'] . ')';
            return false;
        }
        $this->request('POST', '/login.php', [
            'csrf_token' => $m[1],
            'identity'   => $identity,
            'password'   => $password,
        ]);

        $dash = $this->request('GET', '/dashboard.php');
        if (!preg_match('/<meta name="csrf-token" content="([^"]+)"/', $dash['body'], $mm)) {
            $this->lastError = 'Nicht eingeloggt (dashboard.php ohne CSRF-Meta)';
            return false;
        }
        $this->csrf = $mm[1];
        return true;
    }
}

/**
 * Echter Browser-/API-Pfad: Konto anlegen, einloggen, Level 1 lösen und
 * prüfen, dass die Belohnung in der Zugantwort und in der Statistik steht,
 * bevor Level 2 geladen wird.
 */
function http_reward_test(string $baseUrl, PDO $pdo): void
{
    $suffix = bin2hex(random_bytes(4));
    $username = 'mk-http-' . $suffix;
    $password = 'RewardTest123!';
    $userId = 0;

    try {
        $pdo->prepare('INSERT INTO users (username, email, password_hash, birthdate, terms_accepted_at)
                       VALUES (?, ?, ?, "1990-01-01", NOW())')
            ->execute([$username, $username . '@example.test', password_hash($password, PASSWORD_DEFAULT)]);
        $userId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO user_stats (user_id) VALUES (?)')->execute([$userId]);

        $client = new RewardHttpClient($baseUrl);
        check($client->login($username, $password), 'Testkonto kann sich einloggen', $client->error());

        $start = $client->api('/api/start-game.php', ['game_key' => 'meowdoku', 'difficulty' => 'easy']);
        $token = (string)($start['token'] ?? '');
        check(($start['ok'] ?? false) === true && preg_match('/^[a-f0-9]{64}$/', $token) === 1,
            'Kronendoku-Session startet', (string)($start['error'] ?? ''));
        if ($token === '') return;

        $stateJson = (string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$token]);
        $state = json_decode($stateJson, true);
        $seed = is_array($state) ? (int)($state['seed'] ?? 0) : 0;
        $puzzle = meowdoku_generate('easy', meowdoku_level_seed($seed, 1));

        $level = $client->api('/api/meowdoku-level.php', ['token' => $token, 'level' => 1]);
        check(($level['ok'] ?? false) === true, 'Level 1 lässt sich laden', (string)($level['error'] ?? ''));

        // Die Sofortgutschrift muss dieselbe Mindestdauer pro Level prüfen.
        // Deshalb erst kurz vor der letzten Krone die Levelzeit erreichen.
        $solution = array_values($puzzle['solution']);
        $lastCell = (int)array_pop($solution);
        $last = null;
        foreach ($solution as $cell) {
            $last = $client->api('/api/meowdoku-move.php', [
                'token' => $token,
                'level' => 1,
                'cell' => (int)$cell,
                'target' => 'crown',
                'req' => bin2hex(random_bytes(6)),
            ]);
            if (($last['ok'] ?? false) !== true) break;
        }
        sleep(6);
        $last = $client->api('/api/meowdoku-move.php', [
            'token' => $token,
            'level' => 1,
            'cell' => $lastCell,
            'target' => 'crown',
            'req' => bin2hex(random_bytes(6)),
        ]);

        check(($last['ok'] ?? false) === true, 'Lösung wird angenommen',
            (string)($last['error'] ?? ''));
        check(($last['solved'] ?? false) === true, 'Level 1 gilt als gelöst');
        check((int)($last['award']['points'] ?? 0) === 27,
            'Zugantwort enthält 27 Punkte Sofortbelohnung',
            (string)($last['award']['points'] ?? 0));

        $stats = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
        check((int)($stats['total_points'] ?? 0) === 27, 'Punkte sind sofort in der Statistik');

        $next = $client->api('/api/meowdoku-level.php', ['token' => $token, 'level' => 2]);
        check(($next['ok'] ?? false) === true && (int)($next['puzzle']['level'] ?? 0) === 2,
            'Level 2 startet nach dem ersten Rätsel', (string)($next['error'] ?? ''));

        $stats = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
        check((int)($stats['total_points'] ?? 0) === 27, 'Levelwechsel verliert die Belohnung nicht');

        // Beim Fortsetzen eines alten Spielstands darf ein bereits gelöstes
        // Level ohne Zeitstempel nicht neu gestempelt werden; sonst würde die
        // Plausibilitätsprüfung des nächsten Levels blockiert.
        $resumeJson = (string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$token]);
        $resumeState = json_decode($resumeJson, true);
        if (is_array($resumeState) && isset($resumeState['levels'][0]['started_at'])) {
            unset($resumeState['levels'][0]['started_at'], $resumeState['levels'][0]['solved_at']);
            $pdo->prepare('UPDATE game_sessions SET state_json = ? WHERE token = ?')
                ->execute([json_encode($resumeState, JSON_UNESCAPED_UNICODE), $token]);
        }
        $resumeLevel = $client->api('/api/meowdoku-level.php', ['token' => $token, 'level' => 1]);
        check(($resumeLevel['ok'] ?? false) === true, 'Altes gelöstes Level lässt sich erneut laden',
            (string)($resumeLevel['error'] ?? ''));
        $resumeStored = json_decode(
            (string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$token]),
            true
        );
        check(is_array($resumeStored) && !isset($resumeStored['levels'][0]['started_at']),
            'gelöstes Alt-Level wird nicht neu gestempelt');

        // Die Endwertung muss die bereits gezahlten 27 Punkte abziehen. Die
        // Server-Mindestdauer für eine Runde beträgt fünf Sekunden.
        sleep(6);
        $submit = $client->api('/api/submit-score.php', ['token' => $token, 'result' => []]);
        check(($submit['ok'] ?? false) === true, 'Runde lässt sich abschließen',
            (string)($submit['error'] ?? ''));
        check((int)($submit['points'] ?? -1) === 0 && (int)($submit['run_points'] ?? 0) === 27,
            'Endwertung zahlt die Sofortbelohnung nicht erneut',
            (string)($submit['points'] ?? '') . '/' . (string)($submit['run_points'] ?? ''));

        $score = db_row('SELECT points_earned, xp_earned FROM game_scores
                          WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$userId]);
        check((int)($score['points_earned'] ?? 0) === 27, 'Spieleintrag zeigt die volle Rundenbelohnung',
            (string)($score['points_earned'] ?? 0));
        $zeroPoints = (int)db_val(
            'SELECT COUNT(*) FROM point_transactions WHERE user_id = ? AND delta = 0',
            [$userId]
        );
        $zeroXp = (int)db_val(
            'SELECT COUNT(*) FROM xp_transactions WHERE user_id = ? AND delta = 0',
            [$userId]
        );
        check($zeroPoints === 0 && $zeroXp === 0, 'keine 0-Punkte-/0-XP-Buchungen in der Historie',
            $zeroPoints . '/' . $zeroXp);

        // Tages-Challenge: keine Sofortgutschrift, erst nach dem letzten der
        // drei Rätsel. Die Punkte dürfen sich beim ersten Rätsel nicht ändern.
        $beforeDaily = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
        $dailyStart = $client->api('/api/start-game.php', [
            'game_key' => 'meowdoku', 'difficulty' => 'easy', 'daily' => true,
        ]);
        $dailyToken = (string)($dailyStart['token'] ?? '');
        check(($dailyStart['ok'] ?? false) === true
            && preg_match('/^[a-f0-9]{64}$/', $dailyToken) === 1,
            'Tages-Challenge startet', (string)($dailyStart['error'] ?? ''));
        if ($dailyToken !== '') {
            $dailyLevel = $client->api('/api/meowdoku-level.php', ['token' => $dailyToken, 'level' => 1]);
            check(($dailyLevel['ok'] ?? false) === true, 'Daily-Level 1 lässt sich laden',
                (string)($dailyLevel['error'] ?? ''));

            $dailySession = db_row('SELECT difficulty, state_json FROM game_sessions WHERE token = ?', [$dailyToken]);
            $dailyState = json_decode((string)($dailySession['state_json'] ?? ''), true);
            $dailySeed = is_array($dailyState) ? (int)($dailyState['seed'] ?? 0) : 0;
            $dailyDifficulty = (string)($dailySession['difficulty'] ?? 'easy');
            $dailyPuzzle = meowdoku_generate($dailyDifficulty, meowdoku_level_seed($dailySeed, 1));
            sleep(6);

            $dailyLast = null;
            foreach ($dailyPuzzle['solution'] as $cell) {
                $dailyLast = $client->api('/api/meowdoku-move.php', [
                    'token' => $dailyToken,
                    'level' => 1,
                    'cell' => (int)$cell,
                    'target' => 'crown',
                    'req' => bin2hex(random_bytes(6)),
                ]);
                if (($dailyLast['ok'] ?? false) !== true) break;
            }
            check(($dailyLast['solved'] ?? false) === true, 'Daily-Level 1 gilt als gelöst',
                (string)($dailyLast['error'] ?? ''));
            check(($dailyLast['award'] ?? null) === null,
                'Tages-Challenge wird nicht zwischengewertet');
            $afterDaily = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
            check((int)($afterDaily['total_points'] ?? 0) === (int)($beforeDaily['total_points'] ?? 0),
                'Daily-Level 1 verändert die Punkte nicht');
        }
    } finally {
        if ($userId > 0) {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
        }
    }
}

/** Ein gelöstes Testrätsel mit drei Sternen und plausibler Levelzeit. */
function solved_level(int $stars = 3, int $seconds = 10): array
{
    $now = time();
    return [
        'n' => 6, 'regions' => [], 'solution' => [],
        'crowns' => [], 'marks' => [], 'hearts' => 3,
        'solved' => true, 'stars' => $stars, 'resets' => 0, 'wrong' => 0,
        'last_req' => '',
        'started_at' => $now - $seconds,
        'solved_at' => $now,
    ];
}

/** Ein gelöstes Rätsel, das gerade erst begonnen hat (unplausibel schnell). */
function solved_level_now(int $stars = 3): array
{
    $now = time();
    return [
        'n' => 6, 'regions' => [], 'solution' => [],
        'crowns' => [], 'marks' => [], 'hearts' => 3,
        'solved' => true, 'stars' => $stars, 'resets' => 0, 'wrong' => 0,
        'last_req' => '',
        'started_at' => $now,
        'solved_at' => $now,
    ];
}

$pdo = db();
$pdo->beginTransaction();

try {
    $suffix = bin2hex(random_bytes(4));
    $pdo->prepare('INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)')
        ->execute(['mk-reward-' . $suffix, 'mk-reward-' . $suffix . '@example.test', 'test']);
    $userId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO user_stats (user_id) VALUES (?)')->execute([$userId]);

    $game = db_row('SELECT id FROM games WHERE game_key = ?', ['meowdoku']);
    if (!$game) {
        throw new RuntimeException('Kronendoku-Spiel fehlt in der Datenbank.');
    }

    $token = bin2hex(random_bytes(32));
    $state = [
        'seed' => 1,
        'difficulty' => 'easy',
        'levels' => [solved_level(3)],
    ];
    $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                   VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 10 SECOND), "active")')
        ->execute([$userId, (int)$game['id'], 'easy', $token, json_encode($state, JSON_UNESCAPED_UNICODE)]);

    $session = db_row('SELECT * FROM game_sessions WHERE token = ?', [$token]);
    if (!$session) {
        throw new RuntimeException('Testsession wurde nicht angelegt.');
    }

    echo "\nPlausibilitätsprüfung pro Level\n";
    $fastState = $state;
    $fastState['levels'] = [solved_level_now(3)];
    $fastAward = meowdoku_award_progress($pdo, $session, $fastState, $userId);
    check($fastAward === null, 'zu schnelles Rätsel wird nicht sofort gutgeschrieben');
    $fastStats = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
    check((int)$fastStats['total_points'] === 0, 'unplausibles Rätsel verändert die Statistik nicht');

    echo "\nSofortgutschrift pro Rätsel\n";
    $award = meowdoku_award_progress($pdo, $session, $state, $userId);
    check(is_array($award), 'erstes gelöstes Rätsel wird gutgeschrieben');
    check((int)($award['points'] ?? 0) === 27, 'drei Sterne bringen 27 Punkte',
        (string)($award['points'] ?? 0));
    check((int)($award['xp'] ?? 0) === 14, 'XP passen zu den Punkten',
        (string)($award['xp'] ?? 0));

    $stats = db_row('SELECT total_points, total_xp FROM user_stats WHERE user_id = ?', [$userId]);
    check((int)$stats['total_points'] === 27 && (int)$stats['total_xp'] === 14,
        'Punkte und XP stehen in der Statistik');
    check((int)$state['awarded_points'] === 27 && (int)$state['awarded_xp'] === 14,
        'Session merkt sich die bereits gutgeschriebenen Beträge');
    check((int)db_val('SELECT COUNT(*) FROM point_transactions WHERE user_id = ?', [$userId]) === 1,
        'genau eine Punkte-Transaktion');

    echo "\nKeine Doppelzahlung\n";
    $again = meowdoku_award_progress($pdo, $session, $state, $userId);
    check($again === null, 'zweiter Aufruf ohne neues Rätsel zahlt nichts');
    $stats = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
    check((int)$stats['total_points'] === 27, 'Statistik bleibt unverändert');

    $session['state_json'] = json_encode($state, JSON_UNESCAPED_UNICODE);
    $eval = score_meowdoku($session, [], 60);
    check((int)$eval['points'] === 0 && (int)$eval['xp'] === 0,
        'Endwertung zahlt das bereits belohnte Rätsel nicht erneut',
        $eval['points'] . '/' . $eval['xp']);
    check((int)($eval['already_points'] ?? -1) === 27, 'Endwertung weist die Vorauszahlung aus');

    echo "\nZweites Rätsel\n";
    $state['levels'][] = solved_level(3);
    $second = meowdoku_award_progress($pdo, $session, $state, $userId);
    check((int)($second['points'] ?? 0) === 27, 'zweites Rätsel bringt nur den Unterschied',
        (string)($second['points'] ?? 0));
    $stats = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
    check((int)$stats['total_points'] === 54, 'Statistik summiert beide Rätsel');

    $session['state_json'] = json_encode($state, JSON_UNESCAPED_UNICODE);
    $eval = score_meowdoku($session, [], 60);
    check((int)$eval['points'] === 0, 'auch nach zwei Rätseln keine Doppelzahlung');

    echo "\nAlt-Spielstand ohne Zeitstempel\n";
    $legacySuffix = bin2hex(random_bytes(4));
    $pdo->prepare('INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)')
        ->execute(['mk-legacy-' . $legacySuffix, 'mk-legacy-' . $legacySuffix . '@example.test', 'test']);
    $legacyUserId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO user_stats (user_id) VALUES (?)')->execute([$legacyUserId]);
    $legacyToken = bin2hex(random_bytes(32));
    $legacyState = [
        'seed' => 1,
        'difficulty' => 'easy',
        'levels' => [
            [
                'n' => 6, 'regions' => [], 'solution' => [],
                'crowns' => [], 'marks' => [], 'hearts' => 3,
                'solved' => true, 'stars' => 3, 'resets' => 0, 'wrong' => 0,
                'last_req' => '',
            ],
            solved_level(3),
        ],
    ];
    $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                   VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 10 SECOND), "active")')
        ->execute([$legacyUserId, (int)$game['id'], 'easy', $legacyToken, json_encode($legacyState, JSON_UNESCAPED_UNICODE)]);
    $legacySession = db_row('SELECT * FROM game_sessions WHERE token = ?', [$legacyToken]);
    $legacyAward = meowdoku_award_progress($pdo, $legacySession, $legacyState, $legacyUserId);
    check((int)($legacyAward['points'] ?? 0) === 54,
        'Alt-Spielstand zahlt gelöstes Level ohne Zeitstempel nach',
        (string)($legacyAward['points'] ?? 0));

    echo "\nSchnelles Level blockiert spätere Belohnungen nicht\n";
    $mixSuffix = bin2hex(random_bytes(4));
    $pdo->prepare('INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)')
        ->execute(['mk-mix-' . $mixSuffix, 'mk-mix-' . $mixSuffix . '@example.test', 'test']);
    $mixUserId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO user_stats (user_id) VALUES (?)')->execute([$mixUserId]);
    $mixToken = bin2hex(random_bytes(32));
    $mixState = [
        'seed' => 1,
        'difficulty' => 'easy',
        'levels' => [solved_level_now(3), solved_level(3, 4)],
    ];
    $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                   VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 5 SECOND), "active")')
        ->execute([$mixUserId, (int)$game['id'], 'easy', $mixToken, json_encode($mixState, JSON_UNESCAPED_UNICODE)]);
    $mixSession = db_row('SELECT * FROM game_sessions WHERE token = ?', [$mixToken]);
    $mixAward = meowdoku_award_progress($pdo, $mixSession, $mixState, $mixUserId);
    check((int)($mixAward['points'] ?? 0) === 27,
        'schnelles Level wird übersprungen, normales 4-s-Level zählt',
        (string)($mixAward['points'] ?? 0));
    $mixStats = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$mixUserId]);
    check((int)$mixStats['total_points'] === 27, 'nur das normale Rätsel wird gutgeschrieben');

    echo "\nAbgelaufene Session\n";
    $expiredSuffix = bin2hex(random_bytes(4));
    $pdo->prepare('INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)')
        ->execute(['mk-exp-' . $expiredSuffix, 'mk-exp-' . $expiredSuffix . '@example.test', 'test']);
    $expiredUserId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO user_stats (user_id) VALUES (?)')->execute([$expiredUserId]);
    $expiredToken = bin2hex(random_bytes(32));
    $expiredState = ['seed' => 1, 'difficulty' => 'easy', 'levels' => [solved_level(3)]];
    $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                   VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 2 DAY), "active")')
        ->execute([$expiredUserId, (int)$game['id'], 'easy', $expiredToken, json_encode($expiredState, JSON_UNESCAPED_UNICODE)]);
    $expiredSession = db_row('SELECT * FROM game_sessions WHERE token = ?', [$expiredToken]);
    $expiredAward = meowdoku_award_progress($pdo, $expiredSession, $expiredState, $expiredUserId);
    check($expiredAward === null, 'abgelaufene Session wird nicht sofort gutgeschrieben');
    $expiredStats = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$expiredUserId]);
    check((int)$expiredStats['total_points'] === 0, 'abgelaufene Session verändert die Statistik nicht');

    echo "\nTages-Challenge\n";
    $dailyState = [
        'seed' => 1,
        'difficulty' => 'easy',
        'daily' => daily_today(),
        'daily_levels' => 3,
        'levels' => [solved_level(3)],
    ];
    $dailyToken = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                   VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 10 SECOND), "active")')
        ->execute([$userId, (int)$game['id'], 'easy', $dailyToken, json_encode($dailyState, JSON_UNESCAPED_UNICODE)]);
    $dailySession = db_row('SELECT * FROM game_sessions WHERE token = ?', [$dailyToken]);
    $beforeDaily = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
    $dailyAward = meowdoku_award_progress($pdo, $dailySession, $dailyState, $userId);
    check($dailyAward === null, 'Tages-Challenge wird nicht zwischengewertet');
    $afterDaily = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
    check((int)$afterDaily['total_points'] === (int)$beforeDaily['total_points'],
        'Tages-Challenge verändert vor dem letzten Rätsel keine Punkte');

    $pdo->rollBack();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'Test abgebrochen: ' . $e->getMessage() . "\n");
    exit(2);
}

$baseUrl = rtrim((string)($argv[1] ?? ''), '/');
if ($baseUrl !== '') {
    echo "\nHTTP-Pfad (Zugantwort und Statistik)\n";
    try {
        http_reward_test($baseUrl, $pdo);
    } catch (Throwable $e) {
        fwrite(STDERR, 'HTTP-Test abgebrochen: ' . $e->getMessage() . "\n");
        exit(2);
    }
} else {
    echo "\nHTTP-Pfad übersprungen (keine Server-URL angegeben).\n";
}

echo "\n";
if ($failures > 0) {
    echo "FEHLGESCHLAGEN: {$failures} von {$checks} Prüfungen.\n";
    exit(1);
}
echo "Alle {$checks} Prüfungen bestanden.\n";
exit(0);
