<?php
/**
 * NEXUS Arcade – Belohnungs- und API-Test für Gleiswerk
 * ============================================================================
 * Prüft am echten Schema:
 *   - Sofortgutschrift pro gelöstem Rätsel
 *   - keine Doppelzahlung bei Wiederholung oder beim Abschluss
 *   - Tages-Challenge erst nach drei Rätseln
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

/** HTTP-Pfad: Start, Level, falscher Zug, Lösung, Idempotenz, Abschluss, Daily. */
function http_test(string $baseUrl, PDO $pdo): void
{
    // Eine eigene Tagesrunde mit fast ausgeschöpftem Tageslimit: Die
    // Sofortgutschrift und der Daily-/Serienbonus werden gedeckelt. Genau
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

        // Schnelles 4×4 über den echten Submit-Pfad: Die Lösung erfolgt hier
        // ohne Wartezeit und muss trotzdem 8 + 5 Punkte bringen.
        $fast4Token = bin2hex(random_bytes(32));
        $fast4State = connect_tracks_init_state(['seed' => 414141], 'easy');
        $fast4State['level'] = 2;
        $fast4State['solved'] = [[
            'level' => 1, 'size' => 4, 'id' => 1, 'seconds' => 0,
            'mistakes' => 0, 'resets' => 0, 'points' => 13, 'plausible' => true,
        ]];
        $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                       VALUES (?, ?, "easy", ?, ?, NOW(), "active")')
            ->execute([$userId, (int)($session['game_id'] ?? 0), $fast4Token, json_encode($fast4State, JSON_UNESCAPED_UNICODE)]);
        $fast4Submit = $client->api('/api/submit-score.php', ['token' => $fast4Token, 'result' => []]);
        check(($fast4Submit['ok'] ?? false) === true && (int)($fast4Submit['run_points'] ?? 0) === 13,
            'schnelles fehlerfreies 4×4 bringt über HTTP 13 Punkte', json_encode($fast4Submit));
        $pdo->prepare('DELETE FROM game_sessions WHERE token = ?')->execute([$fast4Token]);

        // Kein Zeitlimit für Gleiswerk: Eine legitime, sehr alte Runde darf
        // nicht am globalen 24h-Schutz anderer Spiele scheitern.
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
        check(($level60Submit['ok'] ?? false) === true && (int)($level60Submit['run_points'] ?? 0) > 0,
            'Level-60-Runde lässt sich abschließen', json_encode($level60Submit));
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

        // Tages-Challenge: drei Rätsel, Sofortgutschrift je Rätsel, Abschluss danach.
        // Eine Serie aus dem Vortag erzwingt den Serienbonus im Endstand.
        $pdo->prepare('INSERT INTO user_daily_streaks (user_id, current_streak, longest_streak, last_date)
                       VALUES (?, 2, 2, DATE_SUB(CURDATE(), INTERVAL 1 DAY))
                       ON DUPLICATE KEY UPDATE current_streak = 2, longest_streak = 2,
                           last_date = DATE_SUB(CURDATE(), INTERVAL 1 DAY)')
            ->execute([$userId]);
        $beforeDaily = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
        $dailyStart = $client->api('/api/start-game.php', [
            'game_key' => 'connect-tracks', 'difficulty' => 'medium', 'daily' => true,
        ]);
        $dailyToken = (string)($dailyStart['token'] ?? '');
        check(($dailyStart['ok'] ?? false) === true && $dailyToken !== '', 'Tages-Challenge startet',
            (string)($dailyStart['error'] ?? ''));
        if ($dailyToken !== '') {
            $dailySession = db_row('SELECT difficulty, state_json FROM game_sessions WHERE token = ?', [$dailyToken]);
            $dailyState = json_decode((string)($dailySession['state_json'] ?? ''), true);
            $dailySeed = is_array($dailyState) ? (int)($dailyState['seed'] ?? 0) : 0;
            $dailyDifficulty = (string)($dailySession['difficulty'] ?? 'medium');
            $dailyLevels = is_array($dailyState) ? (int)($dailyState['daily_levels'] ?? 3) : 3;
            check($dailyLevels === 3, 'Daily besteht aus genau drei Rätseln', (string)$dailyLevels);
            $dailySolved = 0;
            $dailyInstant = 0;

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

                $wait = (int)($dailyLevel['elapsed'] ?? 0);
                if ($wait < 5) sleep(5 - $wait);
                $dailyMove = $client->api('/api/connect-tracks-move.php', [
                    'token' => $dailyToken, 'level' => $no, 'action' => 'set',
                    'cells' => solution_cells($dailyPuzzle),
                    'req' => bin2hex(random_bytes(6)),
                ]);
                check(($dailyMove['ok'] ?? false) === true && !empty($dailyMove['solved']),
                    'Daily-Rätsel ' . $no . ' gilt als gelöst', (string)($dailyMove['error'] ?? ''));
                $instantPoints = (int)($dailyMove['award']['points'] ?? 0);
                check($instantPoints > 0,
                    'Daily-Rätsel ' . $no . ' wird sofort gutgeschrieben',
                    json_encode($dailyMove['award'] ?? null));
                if (empty($dailyMove['solved'])) break;
                $dailySolved++;
                $dailyInstant += $instantPoints;

                $afterLevel = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
                check((int)($afterLevel['total_points'] ?? 0)
                    === (int)($beforeDaily['total_points'] ?? 0) + $dailyInstant,
                    'Daily-Rätsel ' . $no . ' erhöht die Punkte sofort');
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
                check(($dailySubmit['ok'] ?? false) === true, 'Tages-Challenge lässt sich abschließen',
                    (string)($dailySubmit['error'] ?? ''));
                check((int)($dailySubmit['points'] ?? 0) > 0,
                    'Daily wird nach dem letzten Rätsel gewertet', (string)($dailySubmit['points'] ?? ''));
                check((int)($dailySubmit['run_points'] ?? 0) > 37,
                    'Daily-Rundenpunkte enthalten den Serienbonus',
                    (string)($dailySubmit['run_points'] ?? ''));
                check(($dailySubmit['daily_result']['value_format'] ?? '') === 'time'
                    && (int)($dailySubmit['daily_result']['score_value'] ?? 0) > 0,
                    'Daily-Ergebnis enthält die Serverzeit');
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

    echo "\nSofortige und schnelle Rätsel\n";
    $fast4Puzzle = connect_tracks_pool(4)[0];
    $fast4 = connect_tracks_init_state(['seed' => 9], 'easy');
    $fast4['board'] = [];
    foreach ($fast4Puzzle['solution'] as $cell => $mask) {
        if (!isset($fast4Puzzle['givens'][$cell])) $fast4['board'][$cell] = $mask;
    }
    connect_tracks_finalize_level($fast4, $fast4Puzzle, ['started_at' => date('Y-m-d H:i:s')]);
    check((int)($fast4['solved'][0]['points'] ?? 0) === 13,
        'ein schnelles fehlerfreies 4×4 bringt 8 + 5 Punkte',
        (string)($fast4['solved'][0]['points'] ?? ''));

    $reset4 = connect_tracks_init_state(['seed' => 11], 'easy');
    $reset4['level_resets'] = 1;
    $reset4['total_resets'] = 1;
    $reset4['board'] = [];
    foreach ($fast4Puzzle['solution'] as $cell => $mask) {
        if (!isset($fast4Puzzle['givens'][$cell])) $reset4['board'][$cell] = $mask;
    }
    connect_tracks_finalize_level($reset4, $fast4Puzzle, ['started_at' => date('Y-m-d H:i:s')]);
    check((int)($reset4['solved'][0]['points'] ?? 0) === 13,
        'ein Reset ohne Fehler behält den +5-Bonus in der Rätselwertung',
        (string)($reset4['solved'][0]['points'] ?? ''));

    $fast = connect_tracks_init_state(['seed' => 9], 'medium');
    $fastPuzzle = connect_tracks_pool(5)[1];
    $fast['board'] = [];
    foreach ($fastPuzzle['solution'] as $cell => $mask) {
        if (!isset($fastPuzzle['givens'][$cell])) $fast['board'][$cell] = $mask;
    }
    connect_tracks_finalize_level($fast, $fastPuzzle, ['started_at' => date('Y-m-d H:i:s')]);
    check((int)($fast['solved'][0]['points'] ?? 0) === 15,
        'ein schnell gelöstes Rätsel zählt voll', (string)($fast['solved'][0]['points'] ?? ''));
    $fast['level_started_at'] = time();
    $fastToken = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
                   VALUES (?, ?, ?, ?, ?, NOW(), "active")')
        ->execute([$userId, (int)$game['id'], 'medium', $fastToken, json_encode($fast, JSON_UNESCAPED_UNICODE)]);
    $fastSession = db_row('SELECT * FROM game_sessions WHERE token = ?', [$fastToken]);
    $before = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
    $fastAward = connect_tracks_award_progress($pdo, $fastSession, $fast, $userId);
    check(is_array($fastAward) && (int)($fastAward['points'] ?? 0) === 15,
        'ein sofort gelöstes 5×5-Rätsel wird voll gutgeschrieben',
        (string)($fastAward['points'] ?? ''));
    $after = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
    check((int)($after['total_points'] ?? 0) === (int)($before['total_points'] ?? 0) + 15,
        'die Sofortgutschrift erhöht die Statistik');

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
    $beforeDaily = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
    $dailyAward = connect_tracks_award_progress($pdo, $dailySession, $dailyState, $userId);
    check(is_array($dailyAward) && (int)($dailyAward['points'] ?? 0) > 0,
        'Daily wird sofort zwischengewertet', json_encode($dailyAward));
    $afterDaily = db_row('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]);
    check((int)($afterDaily['total_points'] ?? 0)
        === (int)($beforeDaily['total_points'] ?? 0) + (int)($dailyAward['points'] ?? 0),
        'Daily erhöht die Punkte sofort');
    $dailyEval = score_connect_tracks($dailySession, [], 40);
    check((int)($dailyEval['score_value'] ?? 0) === 3 && (int)($dailyEval['points'] ?? 0) > 0,
        'Daily wird nach drei Rätseln gewertet',
        (string)($dailyEval['points'] ?? ''));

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
