<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Pong: Belohnungen, Daily, Boss und HTTP-Pfad
 * ============================================================================
 * Prüft am echten Schema und gegen den laufenden Testserver:
 *   - Migration idempotent, Spiel/Boss/Erfolge/Looks/Titel,
 *   - Start-API, normale Wertung, Wiederholung, Tageslimit,
 *   - ungültige, zu kurze und manipulierte Eingaben (422/409),
 *   - Boss-Sperre, Kauf über den Shop und Boss-Wertung (11:0, Flags),
 *   - Erfolge, verdiente Looks und Titel,
 *   - Daily: Seed/Stufe, ein Versuch, Rangliste (Sieg vor Niederlage,
 *     schnellste Siegzeit), keine Punktespalte.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/pong-reward-test.php [URL]
 */

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/pong.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/pong-reward-test.php');

$checks = 0;
$failures = 0;
$userIds = [];

function pr_check(string $label, bool $ok, string $detail = ''): void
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

function pr_user(string $prefix): int
{
    global $userIds;
    $suffix = bin2hex(random_bytes(4));
    $name = $prefix . '_' . $suffix;
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$name, $name . '@example.invalid', password_hash('PongReward123!', PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$id]);
    $userIds[] = $id;
    return $id;
}

function pr_cleanup(): void
{
    global $userIds;
    foreach ($userIds as $id) {
        try {
            dbq('DELETE FROM users WHERE id = ?', [$id]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
    }
    $userIds = [];
}
register_shutdown_function('pr_cleanup');

final class PongRewardClient
{
    public string $csrf = '';
    private string $base;
    private string $jar;
    private string $lastError = '';

    public function __construct(string $base)
    {
        $this->base = rtrim($base, '/');
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nx_pong_reward_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    public function error(): string { return $this->lastError; }

    /** @return array{code:int,body:string} */
    public function request(string $method, string $path, $body = null, bool $json = false): array
    {
        $ch = curl_init($this->base . $path);
        $headers = ['X-Requested-With: fetch'];
        if ($this->csrf !== '') $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_TIMEOUT => 30,
        ]);
        if ($method === 'POST') curl_setopt($ch, CURLOPT_POST, true);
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
            return ['ok' => false, 'error' => 'HTTP ' . $res['code'] . ': ' . substr($res['body'], 0, 200), '__status' => $res['code']];
        }
        $json['__status'] = $res['code'];
        return $json;
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->request('GET', '/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) {
            $this->lastError = 'CSRF-Feld auf login.php nicht gefunden';
            return false;
        }
        $this->request('POST', '/login.php', [
            'csrf_token' => $m[1],
            'identity' => $identity,
            'password' => $password,
        ]);
        $profile = $this->request('GET', '/profile.php');
        if (!preg_match('/<meta name="csrf-token" content="([^"]+)"/', $profile['body'], $mm)) {
            $this->lastError = 'Nicht eingeloggt (profile.php ohne CSRF-Meta)';
            return false;
        }
        $this->csrf = $mm[1];
        return true;
    }
}

/** Startet eine Runde, spielt sie mit dem Autopiloten und reicht sie ein. */
function pr_play(PongRewardClient $client, string $difficulty, bool $daily = false, string $strategy = 'win'): array
{
    $start = $client->api('/api/pong-start.php', [
        'difficulty' => $difficulty,
        'daily' => $daily,
    ]);
    if (empty($start['ok']) || empty($start['token'])) {
        return ['start' => $start, 'error' => (string)($start['error'] ?? 'Start fehlgeschlagen')];
    }

    $seed = (int)$start['seed'];
    $runDifficulty = (string)($start['difficulty'] ?? $difficulty);
    $inputs = pong_autopilot_inputs($seed, $runDifficulty, $strategy);
    $replay = pong_replay($seed, $inputs, $runDifficulty);
    if (empty($replay['ok'])) {
        return ['start' => $start, 'error' => 'Autopilot-Replay fehlgeschlagen: ' . (string)($replay['error'] ?? '')];
    }

    $seconds = (int)$replay['duration'] + 10;
    dbq(
        'UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL ' . $seconds . ' SECOND) WHERE token = ?',
        [(string)$start['token']]
    );
    if ($daily) {
        dbq(
            'UPDATE daily_attempts da JOIN game_sessions gs ON gs.id = da.session_id
                SET da.started_at = DATE_SUB(NOW(), INTERVAL ' . $seconds . ' SECOND)
              WHERE gs.token = ?',
            [(string)$start['token']]
        );
    }

    $submit = $client->api('/api/submit-score.php', [
        'token' => (string)$start['token'],
        'result' => ['inputs' => $inputs],
    ]);

    return ['start' => $start, 'inputs' => $inputs, 'replay' => $replay, 'submit' => $submit];
}

/** Punkte der in einer Antwort freigeschalteten Erfolge. */
function pr_achievement_points(array $achievements): int
{
    $keys = array_values(array_filter(array_map(static fn($a) => (string)($a['key'] ?? ''), $achievements)));
    if (!$keys) return 0;
    $rows = dbq(
        'SELECT ach_key, points_reward FROM achievements WHERE ach_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')',
        $keys
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    $sum = 0;
    foreach ($keys as $key) $sum += (int)($rows[$key] ?? 0);
    return $sum;
}

/** Tagesversuch eines Zusatzkontos für die Ranglisten-Reihenfolge. */
function pr_daily_row(int $userId, int $gameId, string $difficulty, int $seed, string $outcome, int $duration): void
{
    $token = bin2hex(random_bytes(32));
    dbq(
        'INSERT INTO game_sessions (user_id, game_id, difficulty, state_json, token, status, started_at, finished_at)
         VALUES (?, ?, ?, ?, ?, "finished", DATE_SUB(NOW(), INTERVAL ' . $duration . ' SECOND), NOW())',
        [$userId, $gameId, $difficulty, json_encode(['seed' => $seed, 'mode' => 'ai'], JSON_UNESCAPED_UNICODE), $token]
    );
    $sessionId = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO daily_attempts (challenge_date, game_key, user_id, session_id, started_at, finished_at, score_value, points, assisted, detail_json)
         VALUES (?, "pong", ?, ?, DATE_SUB(NOW(), INTERVAL ' . $duration . ' SECOND), NOW(), 0, 0, 0, ?)',
        [daily_today(), $userId, $sessionId, json_encode(['outcome' => $outcome, 'duration' => $duration], JSON_UNESCAPED_UNICODE)]
    );
}

try {
    $baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
    $pdo = db();

    echo "Migration und Katalog\n";
    $migration = 'migrate-store_101-pong.sql';
    pr_check('Pong-Migration ist vorhanden', is_file(APP_ROOT . '/database/' . $migration));
    $run1 = migration_run_file($migration);
    $run2 = migration_run_file($migration);
    pr_check('Migration läuft zweimal ohne Fehler', $run1 > 0 && $run2 > 0, $run1 . '/' . $run2);

    $game = db_row('SELECT * FROM games WHERE game_key = "pong"');
    pr_check('Pong ist als 18. Arcade-Spiel registriert',
        $game !== null && (string)$game['category'] === 'Arcade' && (int)$game['sort_order'] === 18
        && (string)$game['score_label'] === 'Punkte' && (string)$game['score_mode'] === 'sum'
        && (string)$game['score_direction'] === 'desc' && (string)$game['cover_key'] === 'pong',
        json_encode($game));
    pr_check('Boss ist mit 500 Punkten ab Level 5 freigeschaltet',
        $game !== null && (int)$game['boss_enabled'] === 1 && (int)$game['boss_price'] === 500
        && (int)$game['boss_min_level'] === 5 && store_game_supports_boss($game),
        json_encode($game));
    $gameId = (int)($game['id'] ?? 0);

    $achKeys = dbq('SELECT ach_key FROM achievements ORDER BY sort_order')->fetchAll(PDO::FETCH_COLUMN);
    $pongAch = ['pong_first', 'pong_win', 'pong_10', 'pong_50', 'pong_hard', 'pong_all', 'pong_rally', 'boss_pong', 'boss_pong_elite'];
    pr_check('Alle neun Pong-Erfolge sind vorhanden',
        count(array_intersect($pongAch, $achKeys)) === 9, implode(',', array_diff($pongAch, $achKeys)));
    pr_check('Gesamtstand sind 125 Erfolge', count($achKeys) === 125, (string)count($achKeys));
    $pongAchRows = dbq(
        'SELECT ach_key, condition_type, condition_value, points_reward, xp_reward FROM achievements
          WHERE ach_key IN (' . implode(',', array_fill(0, 9, '?')) . ')',
        $pongAch
    )->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    pr_check('Erfolgsbedingungen und Belohnungen stimmen',
        ($pongAchRows['pong_first']['condition_type'] ?? '') === 'gameplays:pong'
        && ($pongAchRows['pong_win']['condition_type'] ?? '') === 'gamecount:pong'
        && (int)($pongAchRows['pong_10']['condition_value'] ?? 0) === 10
        && (int)($pongAchRows['pong_50']['condition_value'] ?? 0) === 50
        && ($pongAchRows['pong_hard']['condition_type'] ?? '') === 'gamecount_hard:pong'
        && ($pongAchRows['pong_all']['condition_type'] ?? '') === 'difficultyall:pong'
        && ($pongAchRows['pong_rally']['condition_type'] ?? '') === 'flagcount:pong:1'
        && ($pongAchRows['boss_pong']['condition_type'] ?? '') === 'boss:pong'
        && ($pongAchRows['boss_pong_elite']['condition_type'] ?? '') === 'flagcount:pong:2',
        json_encode($pongAchRows));

    $pongItems = array_filter(game_cosmetic_items(), static fn($item) => ($item['game_key'] ?? '') === 'pong');
    $buyable = array_filter($pongItems, static fn($item) => empty($item['earned_only']));
    $earned = array_filter($pongItems, static fn($item) => !empty($item['earned_only']));
    pr_check('Pong hat 10 Looks: 6 kaufbar, 4 verdient',
        count($pongItems) === 10 && count($buyable) === 6 && count($earned) === 4,
        count($pongItems) . '/' . count($buyable) . '/' . count($earned));
    pr_check('Kaufbare Looks kosten 200–300 Punkte ab Level 4–7',
        count(array_filter($buyable, static fn($item) => (int)$item['price'] >= 200 && (int)$item['price'] <= 300
            && (int)$item['min_level'] >= 4 && (int)$item['min_level'] <= 7)) === 6);
    $earnedMap = [];
    foreach ($earned as $key => $item) $earnedMap[$key] = (string)($item['unlock_achievement'] ?? '');
    pr_check('Verdiente Looks hängen an den richtigen Erfolgen',
        ($earnedMap['pong_ball_gold'] ?? '') === 'pong_50'
        && ($earnedMap['pong_board_master'] ?? '') === 'pong_all'
        && ($earnedMap['pong_ball_ace'] ?? '') === 'pong_rally'
        && ($earnedMap['pong_paddles_boss'] ?? '') === 'boss_pong',
        json_encode($earnedMap));
    $setCourt = store_set_item('set_pong_court');
    $setSlate = store_set_item('set_pong_slate');
    pr_check('Zwei Pong-Sets mit Rabatt 120/140 und Preis 630/660',
        $setCourt !== null && $setSlate !== null
        && (int)$setCourt['discount'] === 120 && (int)$setCourt['price'] === 630
        && (int)$setSlate['discount'] === 140 && (int)$setSlate['price'] === 660,
        json_encode([$setCourt['price'] ?? null, $setSlate['price'] ?? null]));
    pr_check('Titel title_pong_boss ist verdient und nicht kaufbar',
        achievement_reward_items()['boss_pong_elite'] === 'title_pong_boss'
        && in_array('title_pong_boss', achievement_reward_item_keys('boss_pong_elite'), true)
        && !empty(store_item('title_pong_boss')['earned_only'])
        && in_array('pong_ball_gold', game_cosmetic_reward_keys('pong_50'), true)
        && in_array('pong_board_master', game_cosmetic_reward_keys('pong_all'), true)
        && in_array('pong_ball_ace', game_cosmetic_reward_keys('pong_rally'), true)
        && in_array('pong_paddles_boss', game_cosmetic_reward_keys('boss_pong'), true));
    pr_check('Pong-Standardpalette ist vollständig',
        array_keys(game_cosmetic_default_palette('pong')) === ['board_bg', 'board_line', 'board_edge', 'paddle_left', 'paddle_right', 'paddle_edge', 'ball', 'ball_edge']);
    $styleCss = (string)file_get_contents(APP_ROOT . '/assets/css/style.css');
    $looksCss = (string)file_get_contents(APP_ROOT . '/assets/css/game-looks.css');
    pr_check('Vorschau-Typen und Pong-Look-Variablen sind im CSS',
        str_contains($styleCss, '.look-preview-paddles') && str_contains($styleCss, '.look-preview-ball')
        && str_contains($styleCss, '.look-preview-pong-board')
        && game_cosmetic_preview_type(game_cosmetic_items()['pong_board_court']) === 'pong-board'
        && str_contains($looksCss, '.gp-pong'));

    // Guard: unkonfigurierte Zeile wird aktiviert, bewusst deaktivierte bleibt aus.
    $pdo->beginTransaction();
    try {
        dbq('UPDATE games SET boss_enabled = 0, boss_price = 0, boss_min_level = 1 WHERE game_key = "pong"');
        migration_run_file($migration);
        $fresh = db_row('SELECT boss_enabled, boss_price, boss_min_level FROM games WHERE game_key = "pong"');
        dbq('UPDATE games SET boss_enabled = 0, boss_price = 0, boss_min_level = 5 WHERE game_key = "pong"');
        migration_run_file($migration);
        $disabled = db_row('SELECT boss_enabled, boss_price, boss_min_level FROM games WHERE game_key = "pong"');
        pr_check('Boss-Migration aktiviert nur unkonfigurierte Zeilen',
            (int)($fresh['boss_enabled'] ?? 0) === 1 && (int)($fresh['boss_price'] ?? 0) === 500
            && (int)($fresh['boss_min_level'] ?? 0) === 5
            && (int)($disabled['boss_enabled'] ?? 1) === 0 && (int)($disabled['boss_min_level'] ?? 0) === 5,
            json_encode([$fresh, $disabled]));
    } finally {
        $pdo->rollBack();
    }

    echo "\nSpielseite und Start-API\n";
    $username = 'pong_reward_' . bin2hex(random_bytes(4));
    $password = 'PongReward123!';
    $userId = pr_user('pong_reward');
    dbq('UPDATE users SET username = ?, email = ?, password_hash = ? WHERE id = ?',
        [$username, $username . '@example.invalid', password_hash($password, PASSWORD_DEFAULT), $userId]);
    $client = new PongRewardClient($baseUrl);
    pr_check('Testkonto kann sich einloggen', $client->login($username, $password), $client->error());

    $page = $client->request('GET', '/games/pong/')['body'];
    pr_check('Spielseite lädt Canvas, Start, Stufen und Engine',
        str_contains($page, 'id="pong-root"') && str_contains($page, 'id="pong-canvas"')
        && str_contains($page, 'width="960" height="540"') && str_contains($page, 'id="pong-start"')
        && str_contains($page, 'games/pong/engine.js') && str_contains($page, 'games/pong/game.js')
        && str_contains($page, 'games/pong/style.css'));
    pr_check('Modus-Tabs zeigen Gegen Bot aktiv und Andere Spieler als Demnächst',
        str_contains($page, 'role="tablist"') && str_contains($page, 'id="pong-tab-ai"')
        && str_contains($page, 'id="pong-tab-vs"') && str_contains($page, 'Gegen Bot')
        && str_contains($page, 'Andere Spieler') && str_contains($page, 'Demnächst')
        && !str_contains($page, 'id="pong-menu"'));
    pr_check('Bühne links, Erklärung rechts, ohne Startmenü-Overlay',
        str_contains($page, 'class="pong-layout"') && str_contains($page, 'class="pong-side"')
        && str_contains($page, 'id="pong-mode-ai"') && str_contains($page, 'id="pong-mode-vs"')
        && !str_contains($page, 'pong-menu-open'));
    pr_check('Stufen Leicht/Mittel/Schwer und Boss-Sperre stehen auf der Seite',
        str_contains($page, 'data-diff="easy"') && str_contains($page, 'data-diff="medium"')
        && str_contains($page, 'data-diff="hard"') && str_contains($page, 'shop.php?tab=boss')
        && !str_contains($page, 'data-diff="boss"')
        && str_contains($page, 'data-boss-target="11"') && str_contains($page, 'data-boss-elite="1"'));
    pr_check('Daily-Banner und Ergebnis-Mount sind vorbereitet',
        str_contains($page, 'id="pong-daily-banner"') && str_contains($page, 'id="pong-stage"')
        && str_contains($page, 'id="pong-pause-overlay"') && str_contains($page, 'id="pong-full"'));

    $start = $client->api('/api/pong-start.php', ['difficulty' => 'medium']);
    $token = (string)($start['token'] ?? '');
    pr_check('Start-API liefert Token, Seed und Konfiguration',
        ($start['ok'] ?? false) === true && preg_match('/^[a-f0-9]{64}$/', $token) === 1
        && is_int($start['seed'] ?? null) && ($start['difficulty'] ?? '') === 'medium'
        && ($start['daily'] ?? true) === false
        && (int)($start['config']['target_goals'] ?? 0) === 7
        && (int)($start['config']['tick_rate'] ?? 0) === 120,
        json_encode($start));
    $session = db_row('SELECT state_json, difficulty FROM game_sessions WHERE token = ?', [$token]);
    $state = json_decode((string)($session['state_json'] ?? ''), true);
    pr_check('Session speichert Seed und Modus ai',
        is_array($state) && (int)($state['seed'] ?? -1) === (int)($start['seed'] ?? -2)
        && ($state['mode'] ?? '') === 'ai' && ($session['difficulty'] ?? '') === 'medium');
    $invalidDiff = $client->api('/api/pong-start.php', ['difficulty' => 'quatsch']);
    pr_check('Unbekannte Stufe fällt auf Mittel zurück',
        ($invalidDiff['ok'] ?? false) === true && ($invalidDiff['difficulty'] ?? '') === 'medium');

    echo "\nNormale Wertung, Wiederholung und Tageslimit\n";
    $normal = pr_play($client, 'medium');
    $normalSubmit = (array)($normal['submit'] ?? []);
    $normalReplay = (array)($normal['replay'] ?? []);
    pr_check('Normale Runde wird gewertet',
        !empty($normalSubmit['ok']) && ($normalSubmit['won'] ?? false) === true
        && (int)($normalSubmit['points'] ?? 0) === 45 && (int)($normalSubmit['xp'] ?? 0) === 45
        && (int)($normalSubmit['score_value'] ?? 0) === 45,
        json_encode($normalSubmit));
    pr_check('Bestwerte werden je Stufe zurückgegeben',
        (int)($normalSubmit['bests']['medium'] ?? -1) === 45
        && (int)($normalSubmit['bests']['easy'] ?? -1) === 0,
        json_encode($normalSubmit['bests'] ?? null));
    $normalKeys = array_column((array)($normalSubmit['achievements'] ?? []), 'key');
    pr_check('Erste Runde schaltet pong_first und pong_win frei',
        in_array('pong_first', $normalKeys, true) && in_array('pong_win', $normalKeys, true),
        json_encode($normalKeys));
    $scoreRow = db_row(
        'SELECT difficulty, score_value, won, points_earned, xp_earned, aux_value, detail
           FROM game_scores WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $gameId]
    );
    $detail = json_decode((string)($scoreRow['detail'] ?? ''), true) ?: [];
    pr_check('Spieleintrag speichert Ergebnis, Dauer und Serverprüfung',
        (string)($scoreRow['difficulty'] ?? '') === 'medium' && (int)($scoreRow['score_value'] ?? 0) === 45
        && (int)($scoreRow['won'] ?? 0) === 1 && (int)($scoreRow['points_earned'] ?? 0) === 45
        && (int)($scoreRow['xp_earned'] ?? 0) === 45
        && ($detail['outcome'] ?? '') === 'win' && (int)($detail['score_left'] ?? 0) === 7
        && (int)($detail['duration'] ?? 0) === (int)($normalReplay['duration'] ?? -1)
        && ($detail['verified'] ?? '') === 'server' && ($detail['mode'] ?? '') === 'ai',
        json_encode([$scoreRow, $detail]));
    $stats = db_row('SELECT total_points, total_xp FROM user_stats WHERE user_id = ?', [$userId]);
    $expectedStats = 45 + pr_achievement_points((array)($normalSubmit['achievements'] ?? []));
    pr_check('Punkte und XP stehen in der Statistik (Runde + Erfolge)',
        (int)($stats['total_points'] ?? 0) === $expectedStats && (int)($stats['total_xp'] ?? 0) === $expectedStats,
        json_encode([$stats, 'expected' => $expectedStats]));
    $repeat = $client->api('/api/submit-score.php', [
        'token' => (string)$normal['start']['token'],
        'result' => ['inputs' => $normal['inputs']],
    ]);
    $statsAfter = db_row('SELECT total_points, total_xp FROM user_stats WHERE user_id = ?', [$userId]);
    $scoreCount = (int)db_val('SELECT COUNT(*) FROM game_scores WHERE user_id = ?', [$userId]);
    pr_check('Wiederholung wird mit 409 abgelehnt und zahlt nicht doppelt',
        ($repeat['ok'] ?? true) === false && (int)($repeat['__status'] ?? 0) === 409
        && $scoreCount === 1 && json_encode($statsAfter) === json_encode($stats),
        json_encode($repeat));

    // Ungültige Eingaben
    $badStart = $client->api('/api/pong-start.php', ['difficulty' => 'medium']);
    $badSubmit = $client->api('/api/submit-score.php', [
        'token' => (string)$badStart['token'],
        'result' => ['inputs' => [['tick' => 0, 'y' => 999999]]],
    ]);
    pr_check('Ungültige Eingaben werden mit 422 abgelehnt',
        ($badSubmit['ok'] ?? true) === false && (int)($badSubmit['__status'] ?? 0) === 422,
        json_encode($badSubmit));

    // Zu kurze Runde
    $shortStart = $client->api('/api/pong-start.php', ['difficulty' => 'medium']);
    $shortInputs = pong_autopilot_inputs((int)$shortStart['seed'], 'medium', 'win');
    $shortSubmit = $client->api('/api/submit-score.php', [
        'token' => (string)$shortStart['token'],
        'result' => ['inputs' => $shortInputs],
    ]);
    pr_check('Zu kurze Runde wird mit 422 abgelehnt',
        ($shortSubmit['ok'] ?? true) === false && (int)($shortSubmit['__status'] ?? 0) === 422
        && str_contains((string)($shortSubmit['error'] ?? ''), 'zu schnell'),
        json_encode($shortSubmit));

    // Manipulierte Eingaben: gültige Gewinn-Eingaben, aber ein Eintrag nach Matchende
    $manipStart = $client->api('/api/pong-start.php', ['difficulty' => 'medium']);
    $manipSeed = (int)$manipStart['seed'];
    $manipInputs = pong_autopilot_inputs($manipSeed, 'medium', 'win');
    $manipReplay = pong_replay($manipSeed, $manipInputs, 'medium');
    $manipInputs[] = ['tick' => (int)$manipReplay['ticks'], 'y' => 270000];
    dbq('UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL 120 SECOND) WHERE token = ?', [(string)$manipStart['token']]);
    $manipSubmit = $client->api('/api/submit-score.php', [
        'token' => (string)$manipStart['token'],
        'result' => ['inputs' => $manipInputs],
    ]);
    pr_check('Manipulierte Eingaben nach Matchende werden mit 422 abgelehnt',
        ($manipSubmit['ok'] ?? true) === false && (int)($manipSubmit['__status'] ?? 0) === 422,
        json_encode($manipSubmit));

    // 409: Session ohne serverseitigen Seed
    $noSeedToken = bin2hex(random_bytes(32));
    dbq(
        'INSERT INTO game_sessions (user_id, game_id, difficulty, state_json, token, status, started_at)
         VALUES (?, ?, "medium", "{}", ?, "active", DATE_SUB(NOW(), INTERVAL 30 SECOND))',
        [$userId, $gameId, $noSeedToken]
    );
    $noSeedSubmit = $client->api('/api/submit-score.php', [
        'token' => $noSeedToken,
        'result' => ['inputs' => []],
    ]);
    pr_check('Session ohne Seed wird mit 409 abgelehnt',
        ($noSeedSubmit['ok'] ?? true) === false && (int)($noSeedSubmit['__status'] ?? 0) === 409,
        json_encode($noSeedSubmit));
    $scoreCountAfterBad = (int)db_val('SELECT COUNT(*) FROM game_scores WHERE user_id = ?', [$userId]);
    pr_check('Abgelehnte Runden erzeugen keine Spieleinträge', $scoreCountAfterBad === 1, (string)$scoreCountAfterBad);

    // Tageslimit mit eigenem Konto
    $capUser = pr_user('pong_cap');
    $capName = (string)db_val('SELECT username FROM users WHERE id = ?', [$capUser]);
    dbq('UPDATE user_stats SET total_points = 4995, total_xp = 0 WHERE user_id = ?', [$capUser]);
    dbq(
        'INSERT INTO point_transactions (user_id, delta, reason, created_at) VALUES (?, 4995, "Test-Tageslimit", NOW())',
        [$capUser]
    );
    $capClient = new PongRewardClient($baseUrl);
    pr_check('Tageslimit-Testkonto kann sich einloggen', $capClient->login($capName, 'PongReward123!'), $capClient->error());
    $capRun = pr_play($capClient, 'medium');
    $capSubmit = (array)($capRun['submit'] ?? []);
    pr_check('Tageslimit kürzt die Runde auf den Rest',
        !empty($capSubmit['ok']) && (int)($capSubmit['points'] ?? -1) === 5
        && !empty($capSubmit['daily_cap']['capped'])
        && (int)($capSubmit['daily_cap']['full_points'] ?? 0) === 45
        && (int)($capSubmit['daily_cap']['credited_points'] ?? 0) === 5,
        json_encode($capSubmit));
    $capStats = db_row('SELECT total_points, total_xp FROM user_stats WHERE user_id = ?', [$capUser]);
    $capExpected = 4995 + 5 + pr_achievement_points((array)($capSubmit['achievements'] ?? []));
    $capTx = dbq('SELECT delta, reason FROM point_transactions WHERE user_id = ? ORDER BY id', [$capUser])->fetchAll();
    $capPongDeltas = array_values(array_map(static fn($r) => (int)$r['delta'], array_filter($capTx, static fn($r) => str_starts_with((string)$r['reason'], 'Pong:'))));
    pr_check('Tageslimit schreibt nur den gekürzten Betrag gut',
        (int)($capStats['total_points'] ?? 0) === $capExpected && $capPongDeltas === [5],
        json_encode([$capStats, 'expected' => $capExpected, 'pong_deltas' => $capPongDeltas]));
    $capRepeat = $capClient->api('/api/submit-score.php', [
        'token' => (string)$capRun['start']['token'],
        'result' => ['inputs' => $capRun['inputs']],
    ]);
    $capStatsAfter = db_row('SELECT total_points, total_xp FROM user_stats WHERE user_id = ?', [$capUser]);
    pr_check('Wiederholung am Tageslimit wird mit 409 abgelehnt und ändert nichts',
        ($capRepeat['ok'] ?? true) === false && (int)($capRepeat['__status'] ?? 0) === 409
        && json_encode($capStatsAfter) === json_encode($capStats),
        json_encode($capRepeat));

    echo "\nBoss-Sperre, Kauf und Boss-Wertung\n";
    $bossDenied = $client->api('/api/pong-start.php', ['difficulty' => 'boss']);
    pr_check('Boss-Start ohne Freischaltung wird mit 403 abgelehnt',
        ($bossDenied['ok'] ?? true) === false && (int)($bossDenied['__status'] ?? 0) === 403,
        json_encode($bossDenied));

    dbq('UPDATE user_stats SET total_points = 600, total_xp = 1000 WHERE user_id = ?', [$userId]);
    $shopPage = $client->request('GET', '/shop.php?tab=boss')['body'];
    $shopCsrf = '';
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $shopPage, $m)) $shopCsrf = $m[1];
    pr_check('Shop zeigt den Pong-Boss mit 500 Punkten', str_contains($shopPage, 'boss:' . $gameId)
        && str_contains($shopPage, 'Pong – Boss') && $shopCsrf !== '');
    $shopBuy = $client->request('POST', '/shop.php', [
        'csrf_token' => $shopCsrf,
        'action' => 'buy',
        'item' => 'boss:' . $gameId,
    ]);
    $bossOwned = (int)db_val(
        'SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key = ? AND kind = "boss"',
        [$userId, 'boss:' . $gameId]
    );
    $statsAfterBuy = db_row('SELECT total_points, points_spent FROM user_stats WHERE user_id = ?', [$userId]);
    $balanceAfterBuy = (int)($statsAfterBuy['total_points'] ?? 0) - (int)($statsAfterBuy['points_spent'] ?? 0);
    pr_check('Boss-Kauf über den Shop wird verbucht und kostet 500 Punkte',
        $bossOwned === 1 && $balanceAfterBuy === 100,
        json_encode(['owned' => $bossOwned, 'balance' => $balanceAfterBuy, 'http' => $shopBuy['code']]));
    $bossPage = $client->request('GET', '/games/pong/')['body'];
    pr_check('Boss-Knopf ist nach dem Kauf sichtbar', str_contains($bossPage, 'data-diff="boss"'));

    $bossRun = pr_play($client, 'boss');
    $bossStart = (array)($bossRun['start'] ?? []);
    $bossSubmit = (array)($bossRun['submit'] ?? []);
    $bossReplay = (array)($bossRun['replay'] ?? []);
    pr_check('Boss-Start liefert Boss-Konfiguration (Ziel 11, Meister ohne Gegentor)',
        !empty($bossStart['ok']) && ($bossStart['difficulty'] ?? '') === 'boss'
        && (int)($bossStart['config']['boss_target'] ?? 0) === 11
        && (int)($bossStart['config']['boss_elite'] ?? 0) === 1
        && (int)($bossStart['config']['target_goals'] ?? 0) === 11,
        json_encode($bossStart));
    pr_check('Boss-Autopilot gewinnt 11:0 und wird mit 140 Punkten gewertet',
        !empty($bossSubmit['ok']) && ($bossSubmit['won'] ?? false) === true
        && (int)($bossSubmit['points'] ?? 0) === 140 && (int)($bossSubmit['xp'] ?? 0) === 140
        && (int)($bossReplay['score_left'] ?? 0) === 11 && (int)($bossReplay['score_right'] ?? -1) === 0
        && (int)($bossReplay['flags'] ?? 0) === 3,
        json_encode($bossSubmit));
    $bossRow = db_row(
        'SELECT difficulty, score_value, won, aux_value, detail FROM game_scores
          WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $gameId]
    );
    $bossDetail = json_decode((string)($bossRow['detail'] ?? ''), true) ?: [];
    pr_check('Boss-Eintrag speichert Stufe, Flags und Boss-Detail',
        (string)($bossRow['difficulty'] ?? '') === 'boss' && (int)($bossRow['score_value'] ?? 0) === 140
        && (int)($bossRow['won'] ?? 0) === 1 && (int)($bossRow['aux_value'] ?? 0) === 3
        && !empty($bossDetail['boss']) && (int)($bossDetail['boss_target'] ?? 0) === 11
        && (int)($bossDetail['flags'] ?? 0) === 3,
        json_encode([$bossRow, $bossDetail]));
    $bossKeys = array_column((array)($bossSubmit['achievements'] ?? []), 'key');
    // Die lange Rallye kann schon in der normalen Runde vorher gefallen sein;
    // entscheidend ist, dass der Erfolg nach dem Boss-Lauf freigeschaltet ist.
    $rallyUnlocked = in_array('pong_rally', $bossKeys, true)
        || (int)db_val(
            'SELECT COUNT(*) FROM user_achievements ua
               JOIN achievements a ON a.id = ua.achievement_id
              WHERE ua.user_id = ? AND a.ach_key = "pong_rally"',
            [$userId]
        ) === 1;
    pr_check('Boss-Sieg schaltet boss_pong und boss_pong_elite frei, Rallye-Erfolg ist vorhanden',
        in_array('boss_pong', $bossKeys, true) && in_array('boss_pong_elite', $bossKeys, true)
        && $rallyUnlocked,
        json_encode($bossKeys));
    pr_check('Boss-Bestwert steht in den Bestwerten',
        (int)($bossSubmit['bests']['boss'] ?? -1) === 140, json_encode($bossSubmit['bests'] ?? null));

    $bossLossRun = pr_play($client, 'boss', false, 'lose');
    $bossLossSubmit = (array)($bossLossRun['submit'] ?? []);
    $bossLossReplay = (array)($bossLossRun['replay'] ?? []);
    $bossLossRow = db_row(
        'SELECT score_value, won, aux_value FROM game_scores
          WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $gameId]
    );
    pr_check('Boss-Niederlage wird mit 10 Punkten gewertet und lässt den Bestwert unverändert',
        !empty($bossLossSubmit['ok']) && ($bossLossSubmit['won'] ?? true) === false
        && (int)($bossLossSubmit['points'] ?? 0) === 10 && (int)($bossLossSubmit['xp'] ?? 0) === 10
        && (int)($bossLossSubmit['score_value'] ?? 0) === 10
        && empty($bossLossReplay['won']) && (int)($bossLossReplay['score_right'] ?? 0) === 11
        && (((int)($bossLossSubmit['flags'] ?? 0)) & 2) === 0
        && (int)($bossLossSubmit['bests']['boss'] ?? -1) === 140
        && (int)($bossLossRow['score_value'] ?? 0) === 10 && (int)($bossLossRow['won'] ?? 1) === 0
        && (((int)($bossLossRow['aux_value'] ?? 0)) & 2) === 0,
        json_encode([$bossLossSubmit, $bossLossRow]));

    echo "\nErfolge, Looks und Titel\n";
    $rewardKeys = dbq('SELECT item_key FROM user_entitlements WHERE user_id = ?', [$userId])->fetchAll(PDO::FETCH_COLUMN);
    pr_check('Boss- und Rallye-Erfolge schalten ihre Looks und den Titel frei',
        in_array('pong_paddles_boss', $rewardKeys, true)
        && in_array('pong_ball_ace', $rewardKeys, true)
        && in_array('title_pong_boss', $rewardKeys, true),
        json_encode($rewardKeys));
    $titleBuy = store_buy_entitlement(['id' => $userId], 'title_pong_boss');
    pr_check('Verdienter Titel lässt sich nicht kaufen', empty($titleBuy['ok']), json_encode($titleBuy));

    // 50 Siege auf allen Stufen für pong_10, pong_50, pong_hard, pong_all.
    $diffs = ['easy', 'medium', 'hard', 'boss'];
    for ($i = 0; $i < 50; $i++) {
        dbq(
            'INSERT INTO game_scores (user_id, game_id, difficulty, variant, score_value, won, assisted, points_earned, xp_earned, detail, created_at)
             VALUES (?, ?, ?, "default", 100, 1, 0, 0, 0, "{}", NOW())',
            [$userId, $gameId, $diffs[$i % 4]]
        );
    }
    $newAch = check_achievements(db(), $userId);
    $newKeys = array_column($newAch, 'key');
    pr_check('50 Siege auf allen Stufen schalten pong_10, pong_50, pong_hard und pong_all frei',
        in_array('pong_10', $newKeys, true) && in_array('pong_50', $newKeys, true)
        && in_array('pong_hard', $newKeys, true) && in_array('pong_all', $newKeys, true),
        json_encode($newKeys));
    $rewardKeys2 = dbq('SELECT item_key FROM user_entitlements WHERE user_id = ?', [$userId])->fetchAll(PDO::FETCH_COLUMN);
    pr_check('50 Siege und alle Stufen schalten Gold-Ball und Meister-Feld frei',
        in_array('pong_ball_gold', $rewardKeys2, true) && in_array('pong_board_master', $rewardKeys2, true),
        json_encode($rewardKeys2));
    $bestsAfter = pong_personal_bests($userId);
    pr_check('Bestwerte bleiben je Stufe getrennt',
        (int)$bestsAfter['medium'] === 100 && (int)$bestsAfter['boss'] === 140
        && (int)$bestsAfter['easy'] === 100 && (int)$bestsAfter['hard'] === 100,
        json_encode($bestsAfter));

    echo "\nTages-Challenge\n";
    $dailyRun = pr_play($client, 'medium', true);
    $dailyStart = (array)($dailyRun['start'] ?? []);
    $dailySubmit = (array)($dailyRun['submit'] ?? []);
    $dailyReplay = (array)($dailyRun['replay'] ?? []);
    $challenge = daily_challenge('pong');
    pr_check('Daily startet mit Tagesseed und normaler Stufe (kein Boss)',
        !empty($dailyStart['ok']) && !empty($dailyStart['daily'])
        && in_array((string)($dailyStart['difficulty'] ?? ''), ['easy', 'medium', 'hard'], true)
        && (int)($dailyStart['seed'] ?? -1) === (int)($challenge['seed'] ?? -2)
        && (string)($dailyStart['difficulty'] ?? '') === (string)($challenge['difficulty'] ?? ''),
        json_encode([$dailyStart, $challenge]));
    pr_check('Daily wird gewertet und liefert Ergebnisformat mit Bonuspunkten',
        !empty($dailySubmit['ok']) && ($dailySubmit['daily_result']['value_format'] ?? '') === 'result'
        && ($dailySubmit['daily_result']['score_label'] ?? '') === 'Ergebnis'
        && (int)($dailySubmit['daily_result']['points'] ?? 0) > 0,
        json_encode($dailySubmit['daily_result'] ?? null));
    $attempt = db_row(
        'SELECT finished_at, score_value, points, detail_json, started_at FROM daily_attempts
          WHERE user_id = ? AND game_key = "pong" AND challenge_date = ?',
        [$userId, daily_today()]
    );
    $attemptDetail = json_decode((string)($attempt['detail_json'] ?? ''), true) ?: [];
    $attemptResult = $attempt !== null ? daily_result($attempt) : null;
    // Die Serverzeit kann durch den Sekundenwechsel zwischen Backdating und
    // Einreichen um ein bis wenige Sekunden über der Replay-Dauer liegen.
    $dailyExpectedMin = (int)($dailyReplay['duration'] ?? -1) + 10;
    $dailyDuration = (int)($attemptResult['duration'] ?? 0);
    pr_check('Daily-Versuch ist abgeschlossen und speichert Sieg und Siegzeit',
        $attempt !== null && $attempt['finished_at'] !== null
        && ($attemptDetail['outcome'] ?? '') === 'win' && !empty($attemptDetail['daily'])
        && $attemptResult !== null && $attemptResult['won'] === true
        && $dailyDuration >= $dailyExpectedMin && $dailyDuration <= $dailyExpectedMin + 5,
        json_encode([$attempt, $attemptDetail, $attemptResult]));
    $dailyAgain = $client->api('/api/pong-start.php', ['difficulty' => 'medium', 'daily' => true]);
    pr_check('Zweiter Daily-Start wird mit 409 abgelehnt',
        ($dailyAgain['ok'] ?? true) === false && (int)($dailyAgain['__status'] ?? 0) === 409
        && str_contains((string)($dailyAgain['error'] ?? ''), 'ein Versuch pro Tag'),
        json_encode($dailyAgain));

    // Zusatzkonten für die Rangfolge: schneller Sieg, langsamer Sieg, Niederlage.
    $fastUser = pr_user('pong_fast');
    $slowUser = pr_user('pong_slow');
    $lossUser = pr_user('pong_loss');
    $fastName = (string)db_val('SELECT username FROM users WHERE id = ?', [$fastUser]);
    $slowName = (string)db_val('SELECT username FROM users WHERE id = ?', [$slowUser]);
    $lossName = (string)db_val('SELECT username FROM users WHERE id = ?', [$lossUser]);
    pr_daily_row($fastUser, $gameId, (string)$challenge['difficulty'], (int)$challenge['seed'], 'win', 1);
    pr_daily_row($slowUser, $gameId, (string)$challenge['difficulty'], (int)$challenge['seed'], 'win', 3600);
    pr_daily_row($lossUser, $gameId, (string)$challenge['difficulty'], (int)$challenge['seed'], 'loss', 5);

    $board = daily_leaderboard('pong', daily_today(), 20);
    $boardNames = array_column($board, 'username');
    pr_check('Tagesrangliste sortiert Siege vor Niederlagen und schnellste Siegzeit zuerst',
        $boardNames === [$fastName, $username, $slowName, $lossName],
        json_encode($boardNames));
    $mainAttempt = db_row(
        'SELECT * FROM daily_attempts WHERE user_id = ? AND game_key = "pong" AND challenge_date = ?',
        [$userId, daily_today()]
    );
    pr_check('Eigener Tagesrang ist korrekt', $mainAttempt !== null && daily_rank('pong', daily_today(), $mainAttempt) === 2);

    $dailyPage = $client->request('GET', '/daily.php?game=pong')['body'];
    pr_check('Daily-Seite zeigt Ergebnis und Zeit ohne Punktespalte',
        str_contains($dailyPage, '<th>Ergebnis</th>') && str_contains($dailyPage, '<th>Zeit</th>')
        && !str_contains($dailyPage, '<th>Punkte</th>')
        && str_contains($dailyPage, 'Sieg zählt, schnellster Sieg gewinnt')
        && str_contains($dailyPage, 'Gewonnen') && str_contains($dailyPage, 'Verloren'),
        'Punkte-Spalte vorhanden: ' . (str_contains($dailyPage, '<th>Punkte</th>') ? 'ja' : 'nein'));
    $tableStart = strpos($dailyPage, '<th>Ergebnis</th>');
    $tableHtml = $tableStart !== false ? substr($dailyPage, $tableStart) : '';
    $posFast = strpos($tableHtml, $fastName);
    $posMain = strpos($tableHtml, $username);
    $posSlow = strpos($tableHtml, $slowName);
    $posLoss = strpos($tableHtml, $lossName);
    pr_check('Daily-Seite zeigt die Rangfolge in der richtigen Reihenfolge',
        $posFast !== false && $posMain !== false && $posSlow !== false && $posLoss !== false
        && $posFast < $posMain && $posMain < $posSlow && $posSlow < $posLoss,
        json_encode([$posFast, $posMain, $posSlow, $posLoss]));

    $dailyApiRes = $client->request('GET', '/api/daily.php?game_key=pong');
    $dailyApi = json_decode($dailyApiRes['body'], true);
    $apiEntry = is_array($dailyApi) ? ($dailyApi['games'][0] ?? null) : null;
    $apiBoard = is_array($dailyApi) ? ($dailyApi['leaderboard'] ?? []) : [];
    pr_check('Daily-API liefert Ergebnisformat, Stufe und Rangliste',
        is_array($apiEntry) && ($apiEntry['value_format'] ?? '') === 'result'
        && ($apiEntry['score_label'] ?? '') === 'Ergebnis'
        && in_array((string)($apiEntry['difficulty'] ?? ''), ['easy', 'medium', 'hard'], true)
        && array_column($apiBoard, 'username') === [$fastName, $username, $slowName, $lossName],
        json_encode([$apiEntry, array_column($apiBoard, 'username')]));
} catch (Throwable $e) {
    pr_check('Pong-Reward-Test ohne Ausnahme', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    pr_cleanup();
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Pong-Belohnungsprüfungen bestanden.\n"
    : "{$failures} von {$checks} Pong-Belohnungsprüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
