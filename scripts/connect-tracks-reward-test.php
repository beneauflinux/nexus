<?php
/**
 * NEXUS Arcade – Belohnungs- und API-Test für Gleiswerk
 * ============================================================================
 * Prüft am echten Schema:
 *   - Sofortgutschrift pro gelöstem Rätsel in normalen Runden
 *   - keine Doppelzahlung bei Wiederholung oder beim Abschluss
 *   - Tages-Challenge: keine Sofortgutschrift, Wertung erst am Ende und
 *     Ablehnung bei unplausiblen Rätseln
 *   - den vollständigen HTTP-Pfad (Start, Level, Zug, Idempotenz, Abschluss)
 *
 * Der direkte Teil läuft in einer Transaktion und wird zurückgerollt. Der
 * HTTP-Teil legt ein Testkonto an und löscht es wieder.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/connect-tracks-reward-test.php [URL]
 * Exit-Code 0 = alle Prüfungen bestanden.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/connect_tracks.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/connect-tracks-reward-test.php');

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

function input_id(string $prefix): string
{
    return $prefix . '-' . bin2hex(random_bytes(4));
}

function solution_cells(array $puzzle): array
{
    $cells = [];
    foreach ($puzzle['solution'] as $cell => $mask) {
        if (!isset($puzzle['givens'][$cell])) {
            $cells[] = ['cell' => (int)$cell, 'mask' => (int)$mask];
        }
    }
    return $cells;
}

/** Kleiner HTTP-Client mit eigener Session und CSRF. */
final class ConnectTracksHttpClient
{
    private string $base;
    private string $jar;
    private string $csrf = '';
    private string $lastError = '';

    public function __construct(string $base)
    {
        $this->base = rtrim($base, '/');
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'gw_reward_');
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
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $this->lastError = $raw === false ? (string)curl_error($ch) : '';
        curl_close($ch);
        return ['code' => $code, 'body' => is_string($raw) ? $raw : ''];
    }

    public function api(string $path, ?array $payload = null): array
    {
        $res = $this->request('POST', $path, $payload ?? [], true);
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
 * Ein Tageslauf mit unplausiblen Rätseln muss die Endwertung mit 422
 * ablehnen: keine Punkte, kein Spieleintrag, Versuch bleibt offen und die
 * Serie unverändert.
 */
function invalid_daily_http_case(string $baseUrl, PDO $pdo, array $solvedEntries, string $label): void
{
    $username = input_id('gw-baddaily');
    $password = 'RewardTest123!';
    $userId = 0;
    try {
        $pdo->prepare('INSERT INTO users (username, email, password_hash, birthdate, terms_accepted_at)
                       VALUES (?, ?, ?, "1990-01-01", NOW())')
            ->execute([$username, $username . '@example.test', password_hash($password, PASSWORD_DEFAULT)]);
        $userId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO user_stats (user_id) VALUES (?)')->execute([$userId]);
        $yesterday = (string)db_val('SELECT DATE_SUB(?, INTERVAL 1 DAY)', [daily_today()]);
        $pdo->prepare('INSERT INTO user_daily_streaks (user_id, current_streak, longest_streak, last_date)
                       VALUES (?, 2, 2, ?)')
            ->execute([$userId, $yesterday]);

        $gameId = (int)db_val('SELECT id FROM games WHERE game_key = "connect-tracks"');
        $state = connect_tracks_init_state([
            'seed' => 939393,
            'daily' => daily_today(),
            'daily_levels' => 3,
        ], 'medium');
        $state['level'] = 4;
        $state['solved'] = $solvedEntries;
        $state['total_mistakes'] = 0;
        $state['total_resets'] = 0;
        $token = bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                       VALUES (?, ?, "medium", ?, ?, DATE_SUB(NOW(), INTERVAL 40 SECOND), "active")')
            ->execute([$userId, $gameId, $token, json_encode($state, JSON_UNESCAPED_UNICODE)]);
        $sessionId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO daily_attempts (challenge_date, game_key, user_id, session_id, started_at)
                       VALUES (?, "connect-tracks", ?, ?, DATE_SUB(NOW(), INTERVAL 40 SECOND))')
            ->execute([daily_today(), $userId, $sessionId]);

        $client = new ConnectTracksHttpClient($baseUrl);
        check($client->login($username, $password), $label . ': Testkonto kann sich einloggen', $client->error());
        $submit = $client->api('/api/submit-score.php', ['token' => $token, 'result' => []]);
        check(($submit['ok'] ?? true) === false
            && (int)($submit['__status'] ?? 0) === 422
            && str_contains((string)($submit['error'] ?? ''), 'Die Tages-Challenge enthält ein unplausibles Rätsel.'),
            $label . ': Endwertung lehnt den Tageslauf mit HTTP 422 ab',
            json_encode($submit));

        $stats = db_row('SELECT total_points, total_xp FROM user_stats WHERE user_id = ?', [$userId]);
        check((int)($stats['total_points'] ?? -1) === 0 && (int)($stats['total_xp'] ?? -1) === 0,
            $label . ': unplausibler Tageslauf vergibt weder Punkte noch XP',
            json_encode($stats));
        $scoreCount = (int)db_val('SELECT COUNT(*) FROM game_scores WHERE user_id = ?', [$userId]);
        $ledgerCount = (int)db_val('SELECT COUNT(*) FROM point_transactions WHERE user_id = ?', [$userId]);
        $sessionRow = db_row('SELECT status, finished_at FROM game_sessions WHERE id = ?', [$sessionId]);
        $attempt = db_row(
            'SELECT finished_at, points, assisted FROM daily_attempts
              WHERE user_id = ? AND game_key = "connect-tracks" AND challenge_date = ?',
            [$userId, daily_today()]
        );
        $streak = db_row('SELECT current_streak, longest_streak, last_date FROM user_daily_streaks WHERE user_id = ?', [$userId]);
        check($scoreCount === 0 && $ledgerCount === 0
            && (string)($sessionRow['status'] ?? '') === 'active'
            && ($sessionRow['finished_at'] ?? null) === null
            && $attempt !== null && $attempt['finished_at'] === null
            && (int)($attempt['points'] ?? 0) === 0,
            $label . ': kein Spieleintrag, keine Buchung, Session und Tagesversuch bleiben offen',
            json_encode(['scores' => $scoreCount, 'ledger' => $ledgerCount, 'session' => $sessionRow, 'attempt' => $attempt]));
        $dailyRank = $attempt !== null ? daily_rank('connect-tracks', daily_today(), $attempt) : -1;
        $listedInDaily = false;
        foreach (daily_leaderboard('connect-tracks', daily_today()) as $row) {
            if ((int)($row['user_id'] ?? 0) === $userId) { $listedInDaily = true; break; }
        }
        check($dailyRank === null && !$listedInDaily,
            $label . ': Tagesrangliste führt den abgelehnten Versuch nicht',
            json_encode(['rank' => $dailyRank, 'listed' => $listedInDaily]));
        check((int)($streak['current_streak'] ?? -1) === 2
            && (int)($streak['longest_streak'] ?? -1) === 2
            && (string)($streak['last_date'] ?? '') === $yesterday,
            $label . ': Serie bleibt unverändert',
            json_encode($streak));
    } finally {
        if ($userId > 0) $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
    }
}

/** HTTP-Pfad: Start, Level, falscher Zug, Lösung, Idempotenz, Abschluss, Daily. */
function http_test(string $baseUrl, PDO $pdo): void
{
    invalid_daily_http_case($baseUrl, $pdo, [
        ['level' => 1, 'size' => 5, 'id' => 1, 'seconds' => 10, 'mistakes' => 0, 'resets' => 0, 'points' => 15, 'plausible' => true],
        ['level' => 2, 'size' => 5, 'id' => 2, 'seconds' => 0, 'mistakes' => 0, 'resets' => 0, 'points' => 0, 'plausible' => false],
        ['level' => 3, 'size' => 6, 'id' => 3, 'seconds' => 10, 'mistakes' => 0, 'resets' => 0, 'points' => 18, 'plausible' => true],
    ], 'Daily mit einem zu schnellen Rätsel');
    invalid_daily_http_case($baseUrl, $pdo, [
        ['level' => 1, 'size' => 5, 'id' => 1, 'seconds' => 0, 'mistakes' => 0, 'resets' => 0, 'points' => 0, 'plausible' => false],
        ['level' => 2, 'size' => 5, 'id' => 2, 'seconds' => 0, 'mistakes' => 0, 'resets' => 0, 'points' => 0, 'plausible' => false],
        ['level' => 3, 'size' => 6, 'id' => 3, 'seconds' => 0, 'mistakes' => 0, 'resets' => 0, 'points' => 0, 'plausible' => false],
    ], 'Daily mit drei zu schnellen Rätseln');

    // Eine eigene Tagesrunde mit fast ausgeschöpftem Tageslimit: Die
    // Tagesrunde und der Daily-/Serienbonus werden gedeckelt. Genau
    // dieser gedeckelte Betrag muss die Wiederholung unverändert liefern.
    $capUser = 0;
    try {
        $capName = input_id('gw-cap');
        $capPassword = 'RewardTest123!';
        $pdo->prepare('INSERT INTO users (username, email, password_hash, birthdate, terms_accepted_at)
                       VALUES (?, ?, ?, "1990-01-01", NOW())')
            ->execute([$capName, $capName . '@example.test', password_hash($capPassword, PASSWORD_DEFAULT)]);
        $capUser = (int)$pdo->lastInsertId();
        $capStart = POINTS_DAILY_CAP - 5;
        $pdo->prepare('INSERT INTO user_stats (user_id, total_points) VALUES (?, ?)')->execute([$capUser, $capStart]);
        $pdo->prepare('INSERT INTO point_transactions (user_id, delta, reason, created_at)
                       VALUES (?, ?, "Test-Tageslimit", NOW())')->execute([$capUser, $capStart]);
        $pdo->prepare('INSERT INTO user_daily_streaks (user_id, current_streak, longest_streak, last_date)
                       VALUES (?, 2, 2, DATE_SUB(CURDATE(), INTERVAL 1 DAY))')->execute([$capUser]);

        $capState = connect_tracks_init_state(['seed' => 818181], 'medium');
        $capState['daily'] = daily_today();
        $capState['daily_levels'] = 3;
        $capState['level'] = 4;
        $capState['solved'] = [
            ['level' => 1, 'size' => 5, 'id' => 1, 'seconds' => 10, 'mistakes' => 0, 'resets' => 0, 'points' => 10, 'plausible' => true],
            ['level' => 2, 'size' => 6, 'id' => 2, 'seconds' => 10, 'mistakes' => 0, 'resets' => 0, 'points' => 12, 'plausible' => true],
            ['level' => 3, 'size' => 7, 'id' => 3, 'seconds' => 10, 'mistakes' => 0, 'resets' => 0, 'points' => 15, 'plausible' => true],
        ];
        $capToken = bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                       SELECT ?, id, "medium", ?, ?, DATE_SUB(NOW(), INTERVAL 40 SECOND), "active"
                       FROM games WHERE game_key = "connect-tracks"')
            ->execute([$capUser, $capToken, json_encode($capState, JSON_UNESCAPED_UNICODE)]);
        $capSessionId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO daily_attempts (challenge_date, game_key, user_id, session_id, started_at)
                       VALUES (?, "connect-tracks", ?, ?, DATE_SUB(NOW(), INTERVAL 40 SECOND))')
            ->execute([daily_today(), $capUser, $capSessionId]);

        $capClient = new ConnectTracksHttpClient($baseUrl);
        check($capClient->login($capName, $capPassword), 'Tageslimit-Testkonto kann sich einloggen', $capClient->error());
        $capFirst = $capClient->api('/api/submit-score.php', ['token' => $capToken, 'result' => []]);
        check(($capFirst['ok'] ?? false) === true && (int)($capFirst['run_points'] ?? 0) === 5,
            'Tageslimit deckelt die Tagesrunde auf den Rest', json_encode($capFirst));
        $capStats = db_row('SELECT * FROM user_stats WHERE user_id = ?', [$capUser]);
        $capScoreStmt = $pdo->prepare('SELECT * FROM game_scores WHERE user_id = ? ORDER BY id');
        $capScoreStmt->execute([$capUser]);
        $capScores = $capScoreStmt->fetchAll(PDO::FETCH_ASSOC);
        $capRepeat = $capClient->api('/api/submit-score.php', ['token' => $capToken, 'result' => []]);
        check(($capRepeat['ok'] ?? false) === true && !empty($capRepeat['duplicate'])
            && (int)($capRepeat['run_points'] ?? -1) === (int)($capFirst['run_points'] ?? -2)
            && (int)($capRepeat['run_xp'] ?? -1) === (int)($capFirst['run_xp'] ?? -2)
            && json_encode($capRepeat['daily_result'] ?? null) === json_encode($capFirst['daily_result'] ?? null),
            'Tageslimit-Wiederholung liefert exakt denselben gedeckelten Endstand',
            json_encode($capRepeat));
        $capStatsAfter = db_row('SELECT * FROM user_stats WHERE user_id = ?', [$capUser]);
        $capScoreStmt->execute([$capUser]);
        $capScoresAfter = $capScoreStmt->fetchAll(PDO::FETCH_ASSOC);
        check(json_encode($capStats) === json_encode($capStatsAfter),
            'Tageslimit-Wiederholung lässt user_stats unverändert');
        check(json_encode($capScores) === json_encode($capScoresAfter),
            'Tageslimit-Wiederholung lässt game_scores unverändert');
    } finally {
        if ($capUser > 0) $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$capUser]);
    }

    $username = input_id('gw-http');
    $password = 'RewardTest123!';
    $userId = 0;

    try {
        $pdo->prepare('INSERT INTO users (username, email, password_hash, birthdate, terms_accepted_at)
                       VALUES (?, ?, ?, "1990-01-01", NOW())')
            ->execute([$username, $username . '@example.test', password_hash($password, PASSWORD_DEFAULT)]);
        $userId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO user_stats (user_id) VALUES (?)')->execute([$userId]);

        $client = new ConnectTracksHttpClient($baseUrl);
        check($client->login($username, $password), 'Testkonto kann sich einloggen', $client->error());

        $start = $client->api('/api/start-game.php', ['game_key' => 'connect-tracks', 'difficulty' => 'medium']);
        $token = (string)($start['token'] ?? '');
        check(($start['ok'] ?? false) === true && preg_match('/^[a-f0-9]{64}$/', $token) === 1,
            'Gleiswerk-Session startet', (string)($start['error'] ?? ''));
        if ($token === '') return;

        $session = db_row('SELECT game_id, difficulty, state_json FROM game_sessions WHERE token = ?', [$token]);
        $state = json_decode((string)($session['state_json'] ?? ''), true);
        $seed = is_array($state) ? (int)($state['seed'] ?? 0) : 0;
        $difficulty = (string)($session['difficulty'] ?? 'medium');
        $puzzle = connect_tracks_puzzle_for_level($seed, $difficulty, 1);
        check($puzzle !== null && (int)($puzzle['size'] ?? 0) === 5, 'HTTP-Runde beginnt mit 5×5');

        // Nach Level 60 muss ein Reload den Endstand liefern statt eines 409.
        $finishedToken = bin2hex(random_bytes(32));
        $finishedState = connect_tracks_init_state(['seed' => 424242], 'easy');
        $finishedState['level'] = CONNECT_TRACKS_MAX_LEVELS + 1;
        $finishedState['solved'] = array_fill(0, CONNECT_TRACKS_MAX_LEVELS, ['points' => 1, 'plausible' => 1]);
        $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                       VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 60 SECOND), "active")')
            ->execute([$userId, (int)($session['game_id'] ?? 0), 'easy', $finishedToken, json_encode($finishedState, JSON_UNESCAPED_UNICODE)]);
        $finishedLevel = $client->api('/api/connect-tracks-level.php', ['token' => $finishedToken, 'level' => 0]);
        check(($finishedLevel['ok'] ?? false) === true && !empty($finishedLevel['finished']),
            'abgeschlossene Level-60-Runde liefert beim Neuladen den Endstand',
            (string)($finishedLevel['error'] ?? ''));
        check((int)($finishedLevel['solved_levels'] ?? 0) === CONNECT_TRACKS_MAX_LEVELS,
            'Endstand nennt alle 60 gelösten Level', (string)($finishedLevel['solved_levels'] ?? ''));
        $pdo->prepare('DELETE FROM game_sessions WHERE token = ?')->execute([$finishedToken]);

        $level = $client->api('/api/connect-tracks-level.php', ['token' => $token, 'level' => 1]);
        check(($level['ok'] ?? false) === true, 'Level 1 lässt sich laden', (string)($level['error'] ?? ''));
        check(!array_key_exists('solution', $level['puzzle'] ?? []), 'Level-Antwort enthält keine Lösung');
        check((int)($level['hearts'] ?? 0) === 3, 'Level startet mit drei Herzen');
        check((int)($level['elapsed'] ?? -1) >= 0, 'Serverzeit wird mitgeliefert');

        // Falscher Zug: muss ein Herz kosten und darf nicht im Brett bleiben.
        $solutionCells = solution_cells($puzzle);
        $wrongCell = -1;
        for ($i = 0; $i < 25; $i++) {
            if (!isset($puzzle['solution'][$i])) { $wrongCell = $i; break; }
        }
        if ($wrongCell >= 0) {
            $wrong = $client->api('/api/connect-tracks-move.php', [
                'token' => $token, 'level' => 1, 'action' => 'set',
                'cells' => [['cell' => $wrongCell, 'mask' => 5]],
                'req' => bin2hex(random_bytes(6)),
            ]);
            check(($wrong['ok'] ?? false) === true && !empty($wrong['wrong']) && (int)($wrong['hearts'] ?? 0) === 2,
                'falsches Feld kostet genau ein Herz', (string)($wrong['error'] ?? ''));
            check(empty((array)($wrong['board'] ?? [])), 'falsches Feld bleibt nicht auf dem Brett');
        }

        // Mindestdauer pro Level abwarten, dann die komplette Lösung setzen.
        $elapsed = (int)($level['elapsed'] ?? 0);
        if ($elapsed < 5) sleep(5 - $elapsed);
        $req = bin2hex(random_bytes(6));
        $solvePayload = [
            'token' => $token, 'level' => 1, 'action' => 'set',
            'cells' => $solutionCells, 'req' => $req,
        ];
        $solved = $client->api('/api/connect-tracks-move.php', $solvePayload);
        check(($solved['ok'] ?? false) === true && !empty($solved['solved']),
            'Level 1 gilt als gelöst', (string)($solved['error'] ?? ''));
        check((int)($solved['award']['points'] ?? 0) === 10,
            'Sofortgutschrift nach einem Fehler beträgt 10 Punkte',
            (string)($solved['award']['points'] ?? 0));
        check((int)($solved['next_level'] ?? 0) === 2, 'Server erhöht auf Level 2');

        $stats = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
        check((int)($stats['total_points'] ?? 0) === 10, 'Punkte stehen sofort in der Statistik');

        // Derselbe Request muss exakt die alte Antwort liefern, ohne erneut zu zahlen.
        $replay = $client->api('/api/connect-tracks-move.php', $solvePayload);
        check(($replay['ok'] ?? false) === true && ($replay['replayed'] ?? false) === true,
            'wiederholter Zug wird idempotent beantwortet');
        $stats = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
        check((int)($stats['total_points'] ?? 0) === 10, 'Wiederholung zahlt keine Punkte erneut');

        $next = $client->api('/api/connect-tracks-level.php', ['token' => $token, 'level' => 2]);
        check(($next['ok'] ?? false) === true && (int)($next['puzzle']['size'] ?? 0) === 5,
            'Level 2 lässt sich laden', (string)($next['error'] ?? ''));

        sleep(5);
        $submit = $client->api('/api/submit-score.php', ['token' => $token, 'result' => []]);
        check(($submit['ok'] ?? false) === true, 'Runde lässt sich abschließen', (string)($submit['error'] ?? ''));
        check((int)($submit['points'] ?? -1) === 0 && (int)($submit['run_points'] ?? 0) === 10,
            'Endwertung zahlt die Sofortgutschrift nicht erneut',
            (string)($submit['points'] ?? '') . '/' . (string)($submit['run_points'] ?? ''));
        $repeatSubmit = $client->api('/api/submit-score.php', ['token' => $token, 'result' => []]);
        check(($repeatSubmit['ok'] ?? false) === true && !empty($repeatSubmit['duplicate'])
            && (int)($repeatSubmit['run_points'] ?? -1) === (int)($submit['run_points'] ?? -2)
            && (int)($repeatSubmit['run_xp'] ?? -1) === (int)($submit['run_xp'] ?? -2),
            'verlorene Abschlussantwort liefert exakt dieselbe Belohnung',
            (string)($repeatSubmit['error'] ?? ''));
        $score = db_row('SELECT points_earned FROM game_scores WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$userId]);
        check((int)($score['points_earned'] ?? 0) === 10, 'Spieleintrag zeigt die Rundenpunkte',
            (string)($score['points_earned'] ?? ''));

        // Zu schnelles 4×4 über den echten Zugpfad: Die Zeitprüfung pro Rätsel
        // muss schon die Sofortgutschrift stoppen; die Runde endet mit 0 Punkten.
        $fastStart = $client->api('/api/start-game.php', ['game_key' => 'connect-tracks', 'difficulty' => 'easy']);
        $fastToken = (string)($fastStart['token'] ?? '');
        check(($fastStart['ok'] ?? false) === true && $fastToken !== '',
            'schnelle Easy-Runde startet', (string)($fastStart['error'] ?? ''));
        if ($fastToken !== '') {
            $fastSessionRow = db_row('SELECT state_json FROM game_sessions WHERE token = ?', [$fastToken]);
            $fastMeta = json_decode((string)($fastSessionRow['state_json'] ?? ''), true);
            $fastSeed = is_array($fastMeta) ? (int)($fastMeta['seed'] ?? 0) : 0;
            $fastPuzzle = connect_tracks_puzzle_for_level($fastSeed, 'easy', 1);
            check($fastPuzzle !== null && (int)($fastPuzzle['size'] ?? 0) === 4,
                'Easy-Runde beginnt mit 4×4');
            $fastLevel = $client->api('/api/connect-tracks-level.php', ['token' => $fastToken, 'level' => 1]);
            check(($fastLevel['ok'] ?? false) === true, 'schnelles 4×4 lässt sich laden',
                (string)($fastLevel['error'] ?? ''));
            if ($fastPuzzle !== null) {
                // Levelzeit in die Zukunft setzen, damit die Lösung garantiert
                // unter der Mindestdauer bleibt (keine Racy-Grenze).
                $fastRow = db_row('SELECT state_json FROM game_sessions WHERE token = ?', [$fastToken]);
                $fastSaved = json_decode((string)($fastRow['state_json'] ?? ''), true);
                $fastSaved['level_started_at'] = time() + 60;
                $pdo->prepare('UPDATE game_sessions SET state_json = ? WHERE token = ?')
                    ->execute([json_encode($fastSaved, JSON_UNESCAPED_UNICODE), $fastToken]);
                $fastMove = $client->api('/api/connect-tracks-move.php', [
                    'token' => $fastToken, 'level' => 1, 'action' => 'set',
                    'cells' => solution_cells($fastPuzzle), 'req' => bin2hex(random_bytes(6)),
                ]);
                check(($fastMove['ok'] ?? false) === true && !empty($fastMove['solved'])
                    && ($fastMove['award'] ?? null) === null
                    && (int)($fastMove['points_total'] ?? -1) === 0
                    && (int)($fastMove['summary']['plausible'] ?? -1) === 0,
                    'zu schnelles 4×4 bringt über HTTP keine Punkte', json_encode($fastMove));
                $fastSubmit = $client->api('/api/submit-score.php', ['token' => $fastToken, 'result' => []]);
                check(($fastSubmit['ok'] ?? false) === true
                    && (int)($fastSubmit['points'] ?? -1) === 0
                    && (int)($fastSubmit['run_points'] ?? -1) === 0
                    && (int)($fastSubmit['run_xp'] ?? -1) === 0
                    && (int)($fastSubmit['score_value'] ?? -1) === 0
                    && ($fastSubmit['won'] ?? true) === false,
                    'Runde aus nur zu schnellen Rätseln bringt 0 Punkte, keinen Sieg und kein gelöstes Rätsel',
                    json_encode($fastSubmit));
            }
            $pdo->prepare('DELETE FROM game_sessions WHERE token = ?')->execute([$fastToken]);
        }

        // Ohne globales 24h-Limit für Gleiswerk gilt weiter: Eine legitime,
        // sehr alte Runde mit plausiblen Rätseln wird gewertet.
        $fast4State = connect_tracks_init_state(['seed' => 414141], 'easy');
        $fast4State['level'] = 2;
        $fast4State['solved'] = [[
            'level' => 1, 'size' => 4, 'id' => 1, 'seconds' => 10,
            'mistakes' => 0, 'resets' => 0, 'points' => 13, 'plausible' => true,
        ]];
        $longToken = bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                       VALUES (?, ?, "easy", ?, ?, DATE_SUB(NOW(), INTERVAL 2 DAY), "active")')
            ->execute([$userId, (int)($session['game_id'] ?? 0), $longToken, json_encode($fast4State, JSON_UNESCAPED_UNICODE)]);
        $longSubmit = $client->api('/api/submit-score.php', ['token' => $longToken, 'result' => []]);
        check(($longSubmit['ok'] ?? false) === true && (int)($longSubmit['run_points'] ?? 0) === 13,
            'eine Gleiswerk-Runde über 24 Stunden wird weiterhin gewertet', json_encode($longSubmit));
        $pdo->prepare('DELETE FROM game_sessions WHERE token = ?')->execute([$longToken]);

        // Eine echte 60-Level-Runde abschließen und den Wiederholungsrequest
        // mit dem bereits abgerechneten Endstand vergleichen.
        $level60Token = bin2hex(random_bytes(32));
        $level60State = connect_tracks_init_state(['seed' => 606060], 'easy');
        $level60State['level'] = CONNECT_TRACKS_MAX_LEVELS + 1;
        $level60State['solved'] = [];
        for ($i = 1; $i <= CONNECT_TRACKS_MAX_LEVELS; $i++) {
            $level60State['solved'][] = [
                'level' => $i, 'size' => 4, 'id' => $i, 'seconds' => 10,
                'mistakes' => 0, 'resets' => 0, 'points' => 13, 'plausible' => true,
            ];
        }
        $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                       VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 60 SECOND), "active")')
            ->execute([$userId, (int)($session['game_id'] ?? 0), 'easy', $level60Token, json_encode($level60State, JSON_UNESCAPED_UNICODE)]);
        $level60Submit = $client->api('/api/submit-score.php', ['token' => $level60Token, 'result' => []]);
        check(($level60Submit['ok'] ?? false) === true
            && (int)($level60Submit['score_value'] ?? 0) === 60
            && (int)($level60Submit['run_points'] ?? 0) === CONNECT_TRACKS_MAX_POINTS
            && (int)($level60Submit['run_xp'] ?? 0) === (int)ceil(CONNECT_TRACKS_MAX_POINTS / 2)
            && (int)($level60Submit['points'] ?? 0) === CONNECT_TRACKS_MAX_POINTS
            && (int)($level60Submit['xp'] ?? 0) === (int)ceil(CONNECT_TRACKS_MAX_POINTS / 2),
            'Level-60-Runde wird auf 450 Basispunkte gedeckelt und lässt sich abschließen',
            json_encode($level60Submit));
        $statsBeforeRepeat = db_row('SELECT * FROM user_stats WHERE user_id = ?', [$userId]);
        $scoreStmt = $pdo->prepare('SELECT * FROM game_scores WHERE user_id = ? ORDER BY id');
        $scoreStmt->execute([$userId]);
        $scoresBeforeRepeat = $scoreStmt->fetchAll(PDO::FETCH_ASSOC);
        $level60Repeat = $client->api('/api/submit-score.php', ['token' => $level60Token, 'result' => []]);
        check(($level60Repeat['ok'] ?? false) === true && !empty($level60Repeat['duplicate'])
            && (int)($level60Repeat['run_points'] ?? -1) === (int)($level60Submit['run_points'] ?? -2)
            && (int)($level60Repeat['run_xp'] ?? -1) === (int)($level60Submit['run_xp'] ?? -2)
            && (int)($level60Repeat['elapsed'] ?? -1) === (int)($level60Submit['elapsed'] ?? -2)
            && (int)($level60Repeat['level'] ?? -1) === (int)($level60Submit['level'] ?? -2)
            && (int)($level60Repeat['old_level'] ?? -1) === (int)($level60Submit['old_level'] ?? -2)
            && (bool)($level60Repeat['level_up'] ?? null) === (bool)($level60Submit['level_up'] ?? null)
            && (bool)($level60Repeat['personal_best'] ?? null) === (bool)($level60Submit['personal_best'] ?? null)
            && json_encode($level60Repeat['achievements'] ?? null) === json_encode($level60Submit['achievements'] ?? null),
            'Level-60-Wiederholung liefert exakt dieselbe Belohnung',
            (string)($level60Repeat['error'] ?? ''));
        $statsAfterRepeat = db_row('SELECT * FROM user_stats WHERE user_id = ?', [$userId]);
        $scoreStmt = $pdo->prepare('SELECT * FROM game_scores WHERE user_id = ? ORDER BY id');
        $scoreStmt->execute([$userId]);
        $scoresAfterRepeat = $scoreStmt->fetchAll(PDO::FETCH_ASSOC);
        check(json_encode($statsBeforeRepeat) === json_encode($statsAfterRepeat),
            'Level-60-Wiederholung lässt user_stats unverändert');
        check(json_encode($scoresBeforeRepeat) === json_encode($scoresAfterRepeat),
            'Level-60-Wiederholung lässt game_scores unverändert');
        $pdo->prepare('DELETE FROM game_sessions WHERE token = ?')->execute([$level60Token]);

        // Tages-Challenge: drei Rätsel, keine Sofortgutschrift, volle Wertung
        // erst beim Abschluss. Eine Serie aus dem Vortag erzwingt den
        // Serienbonus im Endstand.
        $pdo->prepare('INSERT INTO user_daily_streaks (user_id, current_streak, longest_streak, last_date)
                       VALUES (?, 2, 2, DATE_SUB(CURDATE(), INTERVAL 1 DAY))
                       ON DUPLICATE KEY UPDATE current_streak = 2, longest_streak = 2,
                           last_date = DATE_SUB(CURDATE(), INTERVAL 1 DAY)')
            ->execute([$userId]);
        $beforeDaily = db_row('SELECT total_points, total_xp FROM user_stats WHERE user_id = ?', [$userId]);
        $dailyStart = $client->api('/api/start-game.php', [
            'game_key' => 'connect-tracks', 'difficulty' => 'medium', 'daily' => true,
        ]);
        $dailyToken = (string)($dailyStart['token'] ?? '');
        check(($dailyStart['ok'] ?? false) === true && $dailyToken !== '', 'Tages-Challenge startet',
            (string)($dailyStart['error'] ?? ''));
        if ($dailyToken !== '') {
            // Sessionstart zurückdatieren, damit die Serverzeit sicher größer 0
            // ist: Der Test löst alle drei Rätsel schneller als eine Sekunde.
            $pdo->prepare('UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL 30 SECOND) WHERE token = ?')
                ->execute([$dailyToken]);
            $dailySession = db_row('SELECT difficulty, state_json FROM game_sessions WHERE token = ?', [$dailyToken]);
            $dailyState = json_decode((string)($dailySession['state_json'] ?? ''), true);
            $dailySeed = is_array($dailyState) ? (int)($dailyState['seed'] ?? 0) : 0;
            $dailyDifficulty = (string)($dailySession['difficulty'] ?? 'medium');
            $dailyLevels = is_array($dailyState) ? (int)($dailyState['daily_levels'] ?? 3) : 3;
            check($dailyLevels === 3, 'Daily besteht aus genau drei Rätseln', (string)$dailyLevels);
            $dailySolved = 0;
            $dailyRoundPoints = 0;

            for ($no = 1; $no <= $dailyLevels; $no++) {
                $dailyLevel = $client->api('/api/connect-tracks-level.php', [
                    'token' => $dailyToken, 'level' => $no,
                ]);
                check(($dailyLevel['ok'] ?? false) === true, 'Daily-Level ' . $no . ' lässt sich laden',
                    (string)($dailyLevel['error'] ?? ''));
                if (($dailyLevel['ok'] ?? false) !== true) break;

                $dailyPuzzle = connect_tracks_puzzle_for_level($dailySeed, $dailyDifficulty, $no);
                check($dailyPuzzle !== null, 'Daily-Rätsel ' . $no . ' liegt in der Bank');
                if ($dailyPuzzle === null) break;

                // Mindestdauer dieses Rätsels abwarten (per Backdating, damit
                // der Test nicht künstlich langsam wird).
                $dailyRow = db_row('SELECT state_json FROM game_sessions WHERE token = ?', [$dailyToken]);
                $dailySaved = json_decode((string)($dailyRow['state_json'] ?? ''), true);
                $dailySaved['level_started_at'] = time() - connect_tracks_min_level_seconds((int)$dailyPuzzle['size']) - 1;
                $pdo->prepare('UPDATE game_sessions SET state_json = ? WHERE token = ?')
                    ->execute([json_encode($dailySaved, JSON_UNESCAPED_UNICODE), $dailyToken]);
                $dailyMove = $client->api('/api/connect-tracks-move.php', [
                    'token' => $dailyToken, 'level' => $no, 'action' => 'set',
                    'cells' => solution_cells($dailyPuzzle),
                    'req' => bin2hex(random_bytes(6)),
                ]);
                check(($dailyMove['ok'] ?? false) === true && !empty($dailyMove['solved']),
                    'Daily-Rätsel ' . $no . ' gilt als gelöst', (string)($dailyMove['error'] ?? ''));
                check(($dailyMove['award'] ?? null) === null,
                    'Daily-Rätsel ' . $no . ' wird nicht sofort gutgeschrieben',
                    json_encode($dailyMove['award'] ?? null));
                if (empty($dailyMove['solved'])) break;
                $dailySolved++;
                $dailyRoundPoints = (int)($dailyMove['points_total'] ?? 0);
                check($dailyRoundPoints > 0,
                    'Daily-Rätsel ' . $no . ' erhöht den Rundenstand',
                    (string)$dailyRoundPoints);

                $afterLevel = db_row('SELECT total_points, total_xp FROM user_stats WHERE user_id = ?', [$userId]);
                check((int)($afterLevel['total_points'] ?? -1) === (int)($beforeDaily['total_points'] ?? -2)
                    && (int)($afterLevel['total_xp'] ?? -1) === (int)($beforeDaily['total_xp'] ?? -2),
                    'Daily-Rätsel ' . $no . ' lässt die Statistik bis zur Endwertung unverändert');
            }

            check($dailySolved === $dailyLevels, 'alle drei Daily-Rätsel sind gelöst', $dailySolved . '/' . $dailyLevels);
            check(!empty($dailyMove['complete']),
                'die dritte Daily-Zugantwort meldet den automatischen Abschluss',
                json_encode($dailyMove['complete'] ?? null));
            if ($dailySolved === $dailyLevels) {
                // Nach einem Reload muss die UI den Endstand erfahren und
                // die Runde sicher abschließen können – kein 409.
                $finishedLevel = $client->api('/api/connect-tracks-level.php', [
                    'token' => $dailyToken, 'level' => 0,
                ]);
                check(($finishedLevel['ok'] ?? false) === true && !empty($finishedLevel['finished']),
                    'abgeschlossene Daily liefert beim Neuladen den Endstand',
                    (string)($finishedLevel['error'] ?? ''));
                check((int)($finishedLevel['solved_levels'] ?? 0) === $dailyLevels,
                    'Endstand nennt alle gelösten Daily-Rätsel',
                    (string)($finishedLevel['solved_levels'] ?? ''));

                // Bei genau drei Rätseln muss die dritte Zugantwort den Abschluss melden.
                $lastMove = $client->api('/api/connect-tracks-move.php', [
                    'token' => $dailyToken, 'level' => 3, 'action' => 'set',
                    'cells' => [], 'req' => bin2hex(random_bytes(6)),
                ]);
                check(($lastMove['ok'] ?? false) === false, 'kein leerer Zug nach dem Daily-Abschluss');

                $dailySubmit = $client->api('/api/submit-score.php', [
                    'token' => $dailyToken, 'result' => [],
                ]);
                $dailyBonusExpected = min(60, (int)floor($dailyRoundPoints * 0.2));
                $dailyStreakExpected = 20; // Serie 2 vom Vortag → heute 3 → 10 × (3 − 1)
                $dailyExpected = $dailyRoundPoints + $dailyBonusExpected + $dailyStreakExpected;
                $dailyExpectedXp = (int)ceil($dailyRoundPoints / 2)
                    + (int)ceil(($dailyBonusExpected + $dailyStreakExpected) / 2);
                check(($dailySubmit['ok'] ?? false) === true, 'Tages-Challenge lässt sich abschließen',
                    (string)($dailySubmit['error'] ?? ''));
                check((int)($dailySubmit['points'] ?? 0) === $dailyExpected
                    && (int)($dailySubmit['run_points'] ?? 0) === $dailyExpected
                    && (int)($dailySubmit['xp'] ?? 0) === $dailyExpectedXp
                    && (int)($dailySubmit['run_xp'] ?? 0) === $dailyExpectedXp,
                    'Daily wird nach dem letzten Rätsel vollständig mit Tages- und Serienbonus gewertet',
                    json_encode([
                        'expected' => $dailyExpected,
                        'points' => $dailySubmit['points'] ?? null,
                        'run_points' => $dailySubmit['run_points'] ?? null,
                        'expected_xp' => $dailyExpectedXp,
                        'xp' => $dailySubmit['xp'] ?? null,
                    ]));
                $dailyAchievementPoints = 0;
                $dailyAchievementXp = 0;
                foreach ((array)($dailySubmit['achievements'] ?? []) as $achievement) {
                    if (!is_array($achievement)) continue;
                    $dailyAchievementXp += (int)($achievement['xp'] ?? 0);
                    $dailyAchievementPoints += (int)db_val(
                        'SELECT points_reward FROM achievements WHERE ach_key = ?',
                        [(string)($achievement['key'] ?? '')]
                    );
                }
                $afterDailySubmit = db_row('SELECT total_points, total_xp FROM user_stats WHERE user_id = ?', [$userId]);
                check((int)($afterDailySubmit['total_points'] ?? -1)
                    === (int)($beforeDaily['total_points'] ?? 0) + $dailyExpected + $dailyAchievementPoints
                    && (int)($afterDailySubmit['total_xp'] ?? -1)
                    === (int)($beforeDaily['total_xp'] ?? 0) + $dailyExpectedXp + $dailyAchievementXp,
                    'Daily-Endwertung erhöht Punkte und XP genau einmal um den vollen Betrag und Erfolgsboni',
                    json_encode([
                        'before' => $beforeDaily,
                        'after' => $afterDailySubmit,
                        'daily_points' => $dailyExpected,
                        'achievement_points' => $dailyAchievementPoints,
                        'daily_xp' => $dailyExpectedXp,
                        'achievement_xp' => $dailyAchievementXp,
                    ]));
                $dailyScoreRow = db_row(
                    'SELECT points_earned, xp_earned, detail FROM game_scores
                      WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
                    [$userId, (int)($session['game_id'] ?? 0)]
                );
                $dailyScoreDetail = json_decode((string)($dailyScoreRow['detail'] ?? ''), true);
                check((int)($dailyScoreRow['points_earned'] ?? -1) === $dailyExpected
                    && (int)($dailyScoreRow['xp_earned'] ?? -1) === $dailyExpectedXp
                    && (int)($dailyScoreDetail['daily']['daily_bonus'] ?? -1) === $dailyBonusExpected
                    && (int)($dailyScoreDetail['daily']['streak_bonus'] ?? -1) === $dailyStreakExpected
                    && (int)($dailyScoreDetail['daily']['streak'] ?? -1) === 3
                    && (int)($dailyScoreDetail['daily']['bonus'] ?? -1) === $dailyBonusExpected + $dailyStreakExpected
                    && (int)($dailyScoreDetail['awarded_points'] ?? -1) === 0,
                    'Daily-Spieleintrag speichert volle Punkte, XP und Bonusaufteilung ohne Vorauszahlung',
                    json_encode($dailyScoreRow));
                check(($dailySubmit['daily_result']['value_format'] ?? '') === 'time'
                    && (int)($dailySubmit['daily_result']['score_value'] ?? 0) > 0,
                    'Daily-Ergebnis enthält die Serverzeit',
                    json_encode($dailySubmit['daily_result'] ?? null));
                $statsBeforeDailyRepeat = db_row('SELECT * FROM user_stats WHERE user_id = ?', [$userId]);
                $scoreStmt = $pdo->prepare('SELECT * FROM game_scores WHERE user_id = ? ORDER BY id');
                $scoreStmt->execute([$userId]);
                $scoresBeforeDailyRepeat = $scoreStmt->fetchAll(PDO::FETCH_ASSOC);
                $repeatDaily = $client->api('/api/submit-score.php', [
                    'token' => $dailyToken, 'result' => [],
                ]);
                check(($repeatDaily['ok'] ?? false) === true && !empty($repeatDaily['duplicate'])
                    && (int)($repeatDaily['run_points'] ?? -1) === (int)($dailySubmit['run_points'] ?? -2)
                    && (int)($repeatDaily['run_xp'] ?? -1) === (int)($dailySubmit['run_xp'] ?? -2)
                    && (int)($repeatDaily['elapsed'] ?? -1) === (int)($dailySubmit['elapsed'] ?? -2)
                    && json_encode($repeatDaily['daily_result'] ?? null)
                        === json_encode($dailySubmit['daily_result'] ?? null),
                    'Daily-Abschluss liefert exakt dieselbe Belohnung und Zeit',
                    (string)($repeatDaily['error'] ?? ''));
                $statsAfterDailyRepeat = db_row('SELECT * FROM user_stats WHERE user_id = ?', [$userId]);
                $scoreStmt = $pdo->prepare('SELECT * FROM game_scores WHERE user_id = ? ORDER BY id');
                $scoreStmt->execute([$userId]);
                $scoresAfterDailyRepeat = $scoreStmt->fetchAll(PDO::FETCH_ASSOC);
                check(json_encode($statsBeforeDailyRepeat) === json_encode($statsAfterDailyRepeat),
                    'Daily-Wiederholung lässt user_stats unverändert');
                check(json_encode($scoresBeforeDailyRepeat) === json_encode($scoresAfterDailyRepeat),
                    'Daily-Wiederholung lässt game_scores unverändert');
                $dailyReloadAfterSubmit = $client->api('/api/connect-tracks-level.php', [
                    'token' => $dailyToken, 'level' => 0,
                ]);
                check(($dailyReloadAfterSubmit['ok'] ?? false) === true
                    && !empty($dailyReloadAfterSubmit['finished']),
                    'Daily-Runde bleibt nach dem Abschluss ladbar',
                    (string)($dailyReloadAfterSubmit['error'] ?? ''));
                $dailyAttempt = db_row(
                    'SELECT finished_at, points FROM daily_attempts
                      WHERE user_id = ? AND game_key = ? AND challenge_date = ?',
                    [$userId, 'connect-tracks', daily_today()]
                );
                check($dailyAttempt !== null && $dailyAttempt['finished_at'] !== null
                    && (int)($dailyAttempt['points'] ?? -1) === (int)($dailySubmit['run_points'] ?? -2),
                    'Daily-Versuch speichert die tatsächlich gutgeschriebenen Punkte',
                    json_encode($dailyAttempt));
            }
        }
    } finally {
        if ($userId > 0) {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
        }
    }
}

// ---------------------------------------------------------------------------
$pdo = db();
$pdo->beginTransaction();

try {
    $username = input_id('gw-direct');
    $pdo->prepare('INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)')
        ->execute([$username, $username . '@example.test', 'test']);
    $userId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO user_stats (user_id) VALUES (?)')->execute([$userId]);

    $game = db_row('SELECT id FROM games WHERE game_key = ?', ['connect-tracks']);
    if (!$game) throw new RuntimeException('Gleiswerk fehlt in der Datenbank.');

    $puzzle = connect_tracks_pool(5)[0];
    $state = connect_tracks_init_state(['seed' => 7], 'medium');
    $state['level_started_at'] = time() - 10;
    $state['board'] = [];
    foreach ($puzzle['solution'] as $cell => $mask) {
        if (!isset($puzzle['givens'][$cell])) $state['board'][$cell] = $mask;
    }
    connect_tracks_finalize_level($state, $puzzle, ['started_at' => date('Y-m-d H:i:s', time() - 20)]);

    $token = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                   VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 20 SECOND), "active")')
        ->execute([$userId, (int)$game['id'], 'medium', $token, json_encode($state, JSON_UNESCAPED_UNICODE)]);
    $session = db_row('SELECT * FROM game_sessions WHERE token = ?', [$token]);

    echo "\nSofortgutschrift\n";
    $award = connect_tracks_award_progress($pdo, $session, $state, $userId);
    check(is_array($award) && (int)($award['points'] ?? 0) === 15,
        'ein 5×5-Rätsel ohne Fehler bringt 15 Punkte',
        (string)($award['points'] ?? 0));
    $stats = db_row('SELECT total_points, total_xp FROM user_stats WHERE user_id = ?', [$userId]);
    check((int)($stats['total_points'] ?? 0) === 15 && (int)($stats['total_xp'] ?? 0) === 8,
        'Punkte und XP stehen in der Statistik',
        (string)($stats['total_points'] ?? '') . '/' . (string)($stats['total_xp'] ?? ''));
    check((int)($state['awarded_points'] ?? 0) === 15, 'Session merkt sich die Vorauszahlung');

    echo "\nKeine Doppelzahlung\n";
    $again = connect_tracks_award_progress($pdo, $session, $state, $userId);
    check($again === null, 'zweiter Aufruf ohne neues Rätsel zahlt nichts');
    $session['state_json'] = json_encode($state, JSON_UNESCAPED_UNICODE);
    $eval = score_connect_tracks($session, [], 60);
    check((int)($eval['points'] ?? -1) === 0 && (int)($eval['already_points'] ?? -1) === 15,
        'Endwertung zahlt die Vorauszahlung nicht erneut',
        (string)($eval['points'] ?? '') . '/' . (string)($eval['already_points'] ?? ''));
    check((int)($eval['score_value'] ?? 0) === 1, 'Endwertung zählt das gelöste Rätsel');

    echo "\nZeitprüfung pro Rätsel\n";
    $fast4Puzzle = connect_tracks_pool(4)[0];
    $fast4 = connect_tracks_init_state(['seed' => 9], 'easy');
    $fast4['level_started_at'] = time();
    $fast4['board'] = [];
    foreach ($fast4Puzzle['solution'] as $cell => $mask) {
        if (!isset($fast4Puzzle['givens'][$cell])) $fast4['board'][$cell] = $mask;
    }
    $fast4Final = connect_tracks_finalize_level($fast4, $fast4Puzzle, ['started_at' => date('Y-m-d H:i:s')]);
    check((int)($fast4['solved'][0]['seconds'] ?? 99) < connect_tracks_min_level_seconds(4)
        && empty($fast4['solved'][0]['plausible'])
        && (int)($fast4['solved'][0]['points'] ?? -1) === 0
        && (int)($fast4Final['summary']['points'] ?? -1) === 0
        && empty($fast4Final['summary']['perfect']),
        'ein zu schnelles fehlerfreies 4×4 bringt 0 Punkte und kein Perfect',
        json_encode($fast4['solved'][0] ?? null));

    $reset4 = connect_tracks_init_state(['seed' => 11], 'easy');
    $reset4['level_started_at'] = time() - 20;
    $reset4['level_resets'] = 1;
    $reset4['total_resets'] = 1;
    $reset4['board'] = [];
    foreach ($fast4Puzzle['solution'] as $cell => $mask) {
        if (!isset($fast4Puzzle['givens'][$cell])) $reset4['board'][$cell] = $mask;
    }
    connect_tracks_finalize_level($reset4, $fast4Puzzle, ['started_at' => date('Y-m-d H:i:s', time() - 20)]);
    check(!empty($reset4['solved'][0]['plausible'])
        && (int)($reset4['solved'][0]['points'] ?? 0) === 13,
        'ein Reset ohne Fehler behält nach Mindestdauer den +5-Bonus',
        (string)($reset4['solved'][0]['points'] ?? ''));

    $fast = connect_tracks_init_state(['seed' => 9], 'medium');
    $fastPuzzle = connect_tracks_pool(5)[1];
    $fast['level_started_at'] = time();
    $fast['board'] = [];
    foreach ($fastPuzzle['solution'] as $cell => $mask) {
        if (!isset($fastPuzzle['givens'][$cell])) $fast['board'][$cell] = $mask;
    }
    $fastFinal = connect_tracks_finalize_level($fast, $fastPuzzle, ['started_at' => date('Y-m-d H:i:s')]);
    check(empty($fastFinal['summary']['plausible'])
        && (int)($fastFinal['summary']['points'] ?? -1) === 0
        && empty($fastFinal['summary']['perfect'])
        && (int)($fast['level'] ?? 0) === 2,
        'ein sofort gelöstes 5×5 bringt 0 Punkte und kein Perfect',
        json_encode($fast['solved'][0] ?? null));
    $fastToken = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                   VALUES (?, ?, ?, ?, ?, NOW(), "active")')
        ->execute([$userId, (int)$game['id'], 'medium', $fastToken, json_encode($fast, JSON_UNESCAPED_UNICODE)]);
    $fastSession = db_row('SELECT * FROM game_sessions WHERE token = ?', [$fastToken]);
    $before = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
    $fastAward = connect_tracks_award_progress($pdo, $fastSession, $fast, $userId);
    check($fastAward === null, 'ein zu schnelles Rätsel löst keine Sofortgutschrift aus',
        json_encode($fastAward));
    $after = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
    check((int)($after['total_points'] ?? -1) === (int)($before['total_points'] ?? -2),
        'die Statistik bleibt bei zu schnellem Rätsel unverändert');

    // Ein späteres normales Rätsel in derselben Runde bleibt wertbar.
    $fast['level_started_at'] = time() - 20;
    $secondPuzzle = connect_tracks_pool(5)[0];
    $fast['board'] = [];
    foreach ($secondPuzzle['solution'] as $cell => $mask) {
        if (!isset($secondPuzzle['givens'][$cell])) $fast['board'][$cell] = $mask;
    }
    connect_tracks_finalize_level($fast, $secondPuzzle, ['started_at' => date('Y-m-d H:i:s', time() - 20)]);
    $mixedSummary = connect_tracks_summary($fast);
    check((int)$mixedSummary['solved'] === 2 && (int)$mixedSummary['plausible'] === 1
        && (int)$mixedSummary['points'] === 15
        && empty($mixedSummary['perfect']),
        'ein späteres normales Rätsel zählt nach einem zu schnellen, die Runde ist aber nicht Perfect',
        json_encode($mixedSummary));
    $mixedToken = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                   VALUES (?, ?, ?, ?, ?, NOW(), "active")')
        ->execute([$userId, (int)$game['id'], 'medium', $mixedToken, json_encode($fast, JSON_UNESCAPED_UNICODE)]);
    $mixedSession = db_row('SELECT * FROM game_sessions WHERE token = ?', [$mixedToken]);
    $mixedEval = score_connect_tracks($mixedSession, [], 30);
    check((int)($mixedEval['score_value'] ?? -1) === 1
        && (int)($mixedEval['detail']['levels'] ?? -1) === 2
        && (int)($mixedEval['detail']['plausible'] ?? -1) === 1
        && ($mixedEval['won'] ?? true) === false
        && ($mixedEval['detail']['perfect'] ?? true) === false
        && ((int)($mixedEval['aux_value'] ?? 0) & 1) === 0,
        'gemischte Runde wertet nur das plausible Rätsel als score_value, nicht als Sieg und nicht als Perfect',
        json_encode([
            'score_value' => $mixedEval['score_value'] ?? null,
            'levels' => $mixedEval['detail']['levels'] ?? null,
            'plausible' => $mixedEval['detail']['plausible'] ?? null,
            'won' => $mixedEval['won'] ?? null,
            'perfect' => $mixedEval['detail']['perfect'] ?? null,
            'aux_value' => $mixedEval['aux_value'] ?? null,
        ]));
    $mixedAward = connect_tracks_award_progress($pdo, $fastSession, $fast, $userId);
    check(is_array($mixedAward) && (int)($mixedAward['points'] ?? 0) === 15,
        'die Sofortgutschrift zahlt nur das plausible Rätsel',
        json_encode($mixedAward));
    $afterMixed = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
    check((int)($afterMixed['total_points'] ?? 0) === (int)($before['total_points'] ?? 0) + 15,
        'die Sofortgutschrift erhöht die Statistik um die plausiblen Punkte');

    // Runde ohne plausibles Rätsel: kein score_value, kein Perfect-Flag, kein
    // Sieg, kein Mindestpunkt und kein Tages-/Serienbonus.
    $fastOnlyState = connect_tracks_init_state(['seed' => 91], 'easy');
    $fastOnlyState['level_started_at'] = time() + 60;
    $fastOnlyState['board'] = [];
    foreach ($fast4Puzzle['solution'] as $cell => $mask) {
        if (!isset($fast4Puzzle['givens'][$cell])) $fastOnlyState['board'][$cell] = $mask;
    }
    connect_tracks_finalize_level($fastOnlyState, $fast4Puzzle, ['started_at' => date('Y-m-d H:i:s')]);
    $fastOnlyToken = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                   VALUES (?, ?, ?, ?, ?, NOW(), "active")')
        ->execute([$userId, (int)$game['id'], 'easy', $fastOnlyToken, json_encode($fastOnlyState, JSON_UNESCAPED_UNICODE)]);
    $fastOnlySession = db_row('SELECT * FROM game_sessions WHERE token = ?', [$fastOnlyToken]);
    $fastOnlyEval = score_connect_tracks($fastOnlySession, [], 30);
    check((int)($fastOnlyEval['score_value'] ?? -1) === 0
        && (int)($fastOnlyEval['aux_value'] ?? -1) === 0
        && ($fastOnlyEval['won'] ?? true) === false
        && ($fastOnlyEval['outcome'] ?? '') === 'loss'
        && (int)($fastOnlyEval['minimum'] ?? -1) === 0,
        'nur zu schnelle Rätsel zählen nicht als gelöst, perfekt oder gewonnen',
        json_encode([
            'score_value' => $fastOnlyEval['score_value'] ?? null,
            'aux_value' => $fastOnlyEval['aux_value'] ?? null,
            'won' => $fastOnlyEval['won'] ?? null,
            'minimum' => $fastOnlyEval['minimum'] ?? null,
        ]));

    echo "\nRundendeckel 450\n";
    $capPuzzle = connect_tracks_pool(12)[0];
    $capState = connect_tracks_init_state(['seed' => 12], 'hard');
    $capSession = $session;
    $beforeCap = (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
    $afterEleven = null;
    $lastCapAward = null;
    for ($i = 0; $i < 12; $i++) {
        $capState['level_started_at'] = time() - 30;
        $capState['board'] = [];
        connect_tracks_finalize_level($capState, $capPuzzle, ['started_at' => date('Y-m-d H:i:s', time() - 400)]);
        if ($i === 10) {
            $afterEleven = (int)(connect_tracks_summary($capState)['points'] ?? -1);
        }
        $lastCapAward = connect_tracks_award_progress($pdo, $capSession, $capState, $userId);
    }
    $capSummary = connect_tracks_summary($capState);
    check($afterEleven === 440,
        'nach elf fehlerfreien 12×12-Rätseln stehen 440 Punkte auf der Runde',
        (string)$afterEleven);
    check((int)$capSummary['solved'] === 12 && (int)$capSummary['plausible'] === 12
        && (int)$capSummary['points'] === CONNECT_TRACKS_MAX_POINTS
        && CONNECT_TRACKS_MAX_POINTS >= 400 && CONNECT_TRACKS_MAX_POINTS <= 500,
        'Rundendeckel begrenzt zwölf fehlerfreie 12×12-Rätsel auf 450 Punkte',
        json_encode($capSummary));
    check(is_array($lastCapAward) && (int)($lastCapAward['points'] ?? 0) === 10
        && (int)($capState['awarded_points'] ?? 0) === CONNECT_TRACKS_MAX_POINTS,
        'die Sofortgutschrift zahlt am Deckel nur noch den Rest bis 450',
        json_encode(['award' => $lastCapAward, 'awarded' => $capState['awarded_points'] ?? null]));
    $afterCap = (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
    check($afterCap === $beforeCap + CONNECT_TRACKS_MAX_POINTS,
        'die Runde zahlt auch über mehrere Sofortgutschriften höchstens 450 Punkte',
        ($afterCap - $beforeCap) . ' statt ' . CONNECT_TRACKS_MAX_POINTS);
    $capSession['state_json'] = json_encode($capState, JSON_UNESCAPED_UNICODE);
    $capEval = score_connect_tracks($capSession, [], 400);
    check((int)($capEval['points'] ?? -1) === 0
        && (int)($capEval['already_points'] ?? -1) === CONNECT_TRACKS_MAX_POINTS
        && (int)($capEval['bonus_base'] ?? -1) === CONNECT_TRACKS_MAX_POINTS
        && (int)($capEval['detail']['points'] ?? -1) === CONNECT_TRACKS_MAX_POINTS,
        'die Endwertung zahlt keinen Rest und nennt 450 als Bonus-Basis',
        json_encode([
            'points' => $capEval['points'] ?? null,
            'already' => $capEval['already_points'] ?? null,
            'bonus_base' => $capEval['bonus_base'] ?? null,
        ]));

    // Ganze Level-60-Runde ohne Vorauszahlung: roh 780 Punkte → 450.
    $capFinalState = connect_tracks_init_state(['seed' => 13], 'easy');
    $capFinalState['level'] = CONNECT_TRACKS_MAX_LEVELS + 1;
    $capFinalState['solved'] = [];
    for ($i = 1; $i <= CONNECT_TRACKS_MAX_LEVELS; $i++) {
        $capFinalState['solved'][] = [
            'level' => $i, 'size' => 4, 'id' => $i, 'seconds' => 10,
            'mistakes' => 0, 'resets' => 0, 'points' => 13, 'plausible' => true,
        ];
    }
    $capFinalSession = $session;
    $capFinalSession['state_json'] = json_encode($capFinalState, JSON_UNESCAPED_UNICODE);
    $capFinalEval = score_connect_tracks($capFinalSession, [], 600);
    check((int)($capFinalEval['points'] ?? -1) === CONNECT_TRACKS_MAX_POINTS
        && (int)($capFinalEval['already_points'] ?? -1) === 0
        && (int)($capFinalEval['bonus_base'] ?? -1) === CONNECT_TRACKS_MAX_POINTS
        && (int)($capFinalEval['score_value'] ?? 0) === CONNECT_TRACKS_MAX_LEVELS,
        'eine ganze Level-60-Runde wird in der Endwertung auf 450 Punkte gedeckelt',
        json_encode([
            'points' => $capFinalEval['points'] ?? null,
            'bonus_base' => $capFinalEval['bonus_base'] ?? null,
            'score_value' => $capFinalEval['score_value'] ?? null,
        ]));

    $dailyState = connect_tracks_init_state(['seed' => 11, 'daily' => daily_today(), 'daily_levels' => 3], 'medium');
    $dailyState['solved'] = [
        ['level' => 1, 'size' => 5, 'id' => 1, 'seconds' => 10, 'mistakes' => 0, 'resets' => 0, 'points' => 15, 'plausible' => true],
        ['level' => 2, 'size' => 5, 'id' => 2, 'seconds' => 10, 'mistakes' => 0, 'resets' => 0, 'points' => 15, 'plausible' => true],
        ['level' => 3, 'size' => 6, 'id' => 3, 'seconds' => 10, 'mistakes' => 0, 'resets' => 0, 'points' => 18, 'plausible' => true],
    ];
    $dailyToken = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                   VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 40 SECOND), "active")')
        ->execute([$userId, (int)$game['id'], 'medium', $dailyToken, json_encode($dailyState, JSON_UNESCAPED_UNICODE)]);
    $dailySession = db_row('SELECT * FROM game_sessions WHERE token = ?', [$dailyToken]);
    $beforeDaily = db_row('SELECT total_points, total_xp FROM user_stats WHERE user_id = ?', [$userId]);
    $dailyAward = connect_tracks_award_progress($pdo, $dailySession, $dailyState, $userId);
    check($dailyAward === null, 'Daily wird nicht zwischengewertet', json_encode($dailyAward));
    $afterDaily = db_row('SELECT total_points, total_xp FROM user_stats WHERE user_id = ?', [$userId]);
    check((int)($afterDaily['total_points'] ?? -1) === (int)($beforeDaily['total_points'] ?? -2)
        && (int)($afterDaily['total_xp'] ?? -1) === (int)($beforeDaily['total_xp'] ?? -2),
        'Daily verändert Punkte und XP vor der Endwertung nicht');
    check((int)($dailyState['awarded_points'] ?? -1) === 0
        && (int)($dailyState['awarded_xp'] ?? -1) === 0,
        'Daily merkt sich keine Vorauszahlung');
    $dailyEval = score_connect_tracks($dailySession, [], 40);
    check((int)($dailyEval['score_value'] ?? 0) === 3
        && (int)($dailyEval['points'] ?? 0) === 48
        && (int)($dailyEval['already_points'] ?? -1) === 0
        && (int)($dailyEval['bonus_base'] ?? -1) === 48
        && ($dailyEval['won'] ?? false) === true
        && ($dailyEval['detail']['perfect'] ?? false) === true,
        'Daily wird nach drei Rätseln in der Endwertung vollständig gewertet',
        json_encode([
            'points' => $dailyEval['points'] ?? null,
            'already' => $dailyEval['already_points'] ?? null,
            'perfect' => $dailyEval['detail']['perfect'] ?? null,
        ]));

    // Legacy-Session ohne settled_award: Der Fallback muss den zu dieser
    // Runde gehörenden game_scores-Eintrag lesen, nicht einen späteren Lauf.
    $legacyState = connect_tracks_init_state(['seed' => 777], 'easy');
    $legacyState['solved'] = [[
        'level' => 1, 'size' => 4, 'id' => 1, 'seconds' => 10,
        'mistakes' => 0, 'resets' => 0, 'points' => 13, 'plausible' => true,
    ]];
    $legacyToken = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO game_sessions
                      (user_id, game_id, difficulty, token, state_json, started_at, finished_at, status)
                   VALUES (?, ?, "easy", ?, ?, DATE_SUB(NOW(), INTERVAL 10 MINUTE),
                           DATE_SUB(NOW(), INTERVAL 9 MINUTE), "finished")')
        ->execute([$userId, (int)$game['id'], $legacyToken, json_encode($legacyState, JSON_UNESCAPED_UNICODE)]);
    $legacySession = db_row('SELECT * FROM game_sessions WHERE token = ?', [$legacyToken]);
    $pdo->prepare('INSERT INTO game_scores
                      (user_id, game_id, difficulty, score_value, aux_value, won, assisted,
                       points_earned, xp_earned, detail, created_at)
                   VALUES (?, ?, "easy", 1, 0, 1, 0, 13, 7, ?, DATE_SUB(NOW(), INTERVAL 9 MINUTE))')
        ->execute([$userId, (int)$game['id'], json_encode(['duration' => 60])]);
    $pdo->prepare('INSERT INTO game_scores
                      (user_id, game_id, difficulty, score_value, aux_value, won, assisted,
                       points_earned, xp_earned, detail, created_at)
                   VALUES (?, ?, "easy", 1, 0, 1, 0, 99, 50, ?, DATE_SUB(NOW(), INTERVAL 1 MINUTE))')
        ->execute([$userId, (int)$game['id'], json_encode(['duration' => 61])]);
    $legacyReplay = connect_tracks_replay_award($legacySession, ['id' => $userId]);
    check(is_array($legacyReplay) && (int)($legacyReplay['run_points'] ?? 0) === 13
        && (int)($legacyReplay['run_xp'] ?? 0) === 7
        && (int)($legacyReplay['elapsed'] ?? 0) === 60,
        'Legacy-Replay liest den eigenen Score statt eines späteren Laufs',
        json_encode($legacyReplay));

    $pdo->rollBack();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'Test abgebrochen: ' . $e->getMessage() . "\n");
    exit(2);
}

$baseUrl = rtrim((string)($argv[1] ?? ''), '/');
if ($baseUrl !== '') {
    echo "\nHTTP-Pfad\n";
    try {
        http_test($baseUrl, $pdo);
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
