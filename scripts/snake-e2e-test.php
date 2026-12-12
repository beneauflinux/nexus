<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Snake: HTTP-End-to-End
 * ============================================================================
 * Prüft mit einem echten Testkonto und dem laufenden Testserver:
 *   - Spielseite, Versionswahl und Start-API,
 *   - eine normale Runde über den Autopiloten,
 *   - eine Extra-Runde mit Goldapfel und Superfood-Erfolg,
 *   - Bestwert und Rekord-Multiplier in einer zweiten Runde,
 *   - die Tages-Challenge,
 *   - Boss-Sperre ohne Freischaltung und eine echte Boss-Runde,
 *   - die Ablehnung manipulierter Richtungswechsel.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/snake-e2e-test.php http://127.0.0.1:8080
 */

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/snake-test.php';

test_guard('scripts/snake-e2e-test.php');

$checks = 0;
$failures = 0;
$userId = 0;
$username = '';

function se_check(string $label, bool $ok, string $detail = ''): void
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

/** Minimaler HTTP-Client mit Cookie-Jar und CSRF. */
final class SnakeClient
{
    public string $csrf = '';
    private string $base;
    private string $jar;

    public function __construct(string $base)
    {
        $this->base = rtrim($base, '/');
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nxs_snake_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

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
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($body));
            }
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['code' => $code, 'body' => is_string($raw) ? $raw : ''];
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->request('GET', '/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) return false;
        $this->request('POST', '/login.php', [
            'csrf_token' => $m[1],
            'identity' => $identity,
            'password' => $password,
        ]);
        $dash = $this->request('GET', '/dashboard.php');
        if (!preg_match('/<meta name="csrf-token" content="([^"]+)"/', $dash['body'], $mm)) return false;
        $this->csrf = $mm[1];
        return true;
    }

    public function api(string $path, array $payload): array
    {
        $res = $this->request('POST', $path, $payload, true);
        $json = json_decode($res['body'], true);
        if (!is_array($json)) return ['ok' => false, 'error' => 'HTTP ' . $res['code'] . ': ' . substr($res['body'], 0, 200)];
        $json['__status'] = $res['code'];
        return $json;
    }
}

/**
 * Eine Runde über die Start-API anlegen und mit dem Autopiloten werten.
 * Gibt die Serverantwort, das Replay und das erwartete Ergebnis zurück.
 */
function se_play(SnakeClient $client, string $difficulty, int $target, bool $daily = false, string $variant = 'original'): array
{
    $start = $client->api('/api/snake-start.php', [
        'difficulty' => $difficulty,
        'daily' => $daily,
        'variant' => $variant,
    ]);
    if (empty($start['ok']) || empty($start['token'])) {
        return ['start' => $start, 'error' => (string)($start['error'] ?? 'Start fehlgeschlagen')];
    }

    $seed = (int)$start['seed'];
    $runDifficulty = (string)($start['difficulty'] ?? $difficulty);
    $runVariant = (string)($start['variant'] ?? $variant);
    $moves = snake_test_autopilot($seed, $runDifficulty, $target, $runVariant);
    $replay = snake_replay($seed, $moves, $runDifficulty, $runVariant);
    if (empty($replay['ok'])) {
        return ['start' => $start, 'error' => 'Autopilot-Replay fehlgeschlagen'];
    }

    $cfg = snake_config($runDifficulty);
    $seconds = (int)ceil(((int)$replay['ticks']) / max(1, (int)$cfg['tps'])) + 10;
    dbq(
        'UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL ' . $seconds . ' SECOND) WHERE token = ?',
        [(string)$start['token']]
    );

    $submit = $client->api('/api/submit-score.php', [
        'token' => (string)$start['token'],
        'result' => ['moves' => $moves],
    ]);

    return ['start' => $start, 'replay' => $replay, 'submit' => $submit];
}

try {
    $baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
    $snakeGame = db_row('SELECT * FROM games WHERE game_key = "snake"');
    se_check('Snake ist registriert', $snakeGame !== null);
    if (!$snakeGame) throw new RuntimeException('Snake fehlt in der Datenbank.');
    $snakeGameId = (int)$snakeGame['id'];

    $suffix = bin2hex(random_bytes(4));
    $username = 'snake_e2e_' . $suffix;
    $email = $username . '@example.invalid';
    $password = 'SnakeE2E123!';
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $email, password_hash($password, PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$userId]);

    $client = new SnakeClient($baseUrl);
    se_check('Testkonto kann sich anmelden', $client->login($username, $password));

    $page = $client->request('GET', '/games/snake/')['body'];
    se_check('Spielseite lädt mit Start und quadratischem Canvas',
        str_contains($page, 'snake-start') && str_contains($page, 'snake-canvas')
        && str_contains($page, 'width="480" height="480"')
        && str_contains($page, 'games/snake/game.js'));
    se_check('Vollbild-Knopf steht auf der Spielseite', str_contains($page, 'id="snake-full"'));
    se_check('Versionswahl Original/Extra steht auf der Seite',
        str_contains($page, 'id="snake-variants"')
        && str_contains($page, 'data-variant="original"')
        && str_contains($page, 'data-variant="extra"'));
    se_check('Boss-Ziel und Meistermarke stehen auf der Seite',
        str_contains($page, 'data-boss-target="20"') && str_contains($page, 'data-boss-elite="100"'));
    se_check('Boss-Knopf ist ohne Kauf gesperrt',
        str_contains($page, 'shop.php?tab=boss') && !str_contains($page, 'data-diff="boss"'));

    echo "\nNormale Runde\n";
    $first = se_play($client, 'medium', 6);
    $firstSubmit = (array)($first['submit'] ?? []);
    $firstReplay = (array)($first['replay'] ?? []);
    se_check('Original ist die Standard-Version',
        (string)($first['start']['variant'] ?? '') === 'original');
    se_check('Normale Runde wird gewertet',
        !empty($firstSubmit['ok']) && (int)($firstSubmit['score_value'] ?? -1) === (int)($firstReplay['food'] ?? -2),
        (string)($firstSubmit['error'] ?? ($first['error'] ?? '')));
    se_check('Runde bringt Punkte', (int)($firstSubmit['points'] ?? 0) > 0);
    se_check('Erste Runde ist kein Rekord', empty($firstSubmit['personal_best']) && !isset($firstSubmit['record']));

    echo "\nExtra-Runde und Rekord\n";
    // Getrennte Bestwerte: Die Original-Runde (6) darf die Extra-Runde (15)
    // nicht blockieren. Eine kleine Extra-Bestmarke macht die 15 zum Rekord.
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, variant, score_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "medium", "extra", 5, 0, 0, 0, 0, "{}", NOW())',
        [$userId, $snakeGameId]
    );
    $second = se_play($client, 'medium', 15, false, 'extra');
    $secondSubmit = (array)($second['submit'] ?? []);
    $secondReplay = (array)($second['replay'] ?? []);
    se_check('Start-API liefert die Extra-Version',
        (string)($second['start']['variant'] ?? '') === 'extra'
        && ($second['start']['config']['superfoods'] ?? false) === true,
        json_encode($second['start'] ?? null));
    se_check('Zweite Runde ist länger',
        !empty($secondSubmit['ok']) && (int)($secondReplay['food'] ?? 0) > (int)($firstReplay['food'] ?? 0),
        'erste=' . (int)($firstReplay['food'] ?? 0) . ' zweite=' . (int)($secondReplay['food'] ?? 0));
    se_check('Zweite Runde ist ein normaler Sieg', ($secondSubmit['won'] ?? false) === true);
    se_check('Zweite Runde bricht den Bestwert', !empty($secondSubmit['personal_best']));
    se_check('Bestwerte werden nach Version und Stufe geliefert',
        (int)($secondSubmit['bests']['extra']['medium'] ?? -1) === (int)($secondReplay['food'] ?? -2)
        && (int)($secondSubmit['bests']['original']['medium'] ?? -1) === (int)($firstReplay['food'] ?? -2),
        json_encode($secondSubmit['bests'] ?? null));
    se_check('Rekord-Multiplier ist vorhanden',
        isset($secondSubmit['record']) && ($secondSubmit['record']['personal'] ?? false) === true
        && (float)($secondSubmit['record']['multiplier'] ?? 0) >= 1.0);

    $extraRow = db_row(
        'SELECT score_value, aux_value, variant, detail FROM game_scores
          WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $snakeGameId]
    );
    $extraDetail = json_decode((string)($extraRow['detail'] ?? ''), true) ?: [];
    se_check('Extra-Runde speichert Version und Goldapfel',
        ($extraRow['variant'] ?? '') === 'extra'
        && ($extraDetail['variant'] ?? '') === 'extra'
        && (int)($extraDetail['gold'] ?? 0) >= 1
        && ((int)($extraRow['aux_value'] ?? 0) & 32) !== 0,
        json_encode([$extraRow, $extraDetail]));
    $extraAchievements = array_column((array)($secondSubmit['achievements'] ?? []), 'key');
    se_check('Goldapfel schaltet snake_gold frei', in_array('snake_gold', $extraAchievements, true));

    echo "\nGetrennte Ranglisten\n";
    $lbExtra = $client->request('GET', '/leaderboard.php?board=game&game=snake&difficulty=medium&variant=extra')['body'];
    $lbOriginal = $client->request('GET', '/leaderboard.php?board=game&game=snake&difficulty=medium&variant=original')['body'];
    $ownRowScore = static function (string $html): ?int {
        return preg_match('/<tr class="me-row">.*?<strong class="is-score">(\d+)<\/strong>/s', $html, $m) === 1
            ? (int)$m[1] : null;
    };
    se_check('Rangliste Extra zeigt den Extra-Bestwert',
        $ownRowScore($lbExtra) === (int)($secondReplay['food'] ?? -1),
        'Seite=' . json_encode($ownRowScore($lbExtra)) . ' Extra=' . (int)($secondReplay['food'] ?? -1));
    se_check('Rangliste Original zeigt den Original-Bestwert',
        $ownRowScore($lbOriginal) === (int)($firstReplay['food'] ?? -1),
        'Seite=' . json_encode($ownRowScore($lbOriginal)) . ' Original=' . (int)($firstReplay['food'] ?? -1));
    se_check('Rangliste bietet die Versionswahl',
        str_contains($lbExtra, 'name="variant"') && str_contains($lbExtra, 'value="extra"'));

    echo "\nDirektlink\n";
    // Feste Bestwerte für Schwer: Der Direktlink muss sofort die Werte der
    // gewählten Version zeigen, nicht Mittel/Original.
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, variant, score_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "hard", "extra", 17, 0, 0, 0, 0, "{}", NOW())',
        [$userId, $snakeGameId]
    );
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, variant, score_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "hard", "original", 9, 0, 0, 0, 0, "{}", NOW())',
        [$userId, $snakeGameId]
    );
    $deepExtraPage = $client->request('GET', '/games/snake/?difficulty=hard&variant=extra')['body'];
    $deepOriginalPage = $client->request('GET', '/games/snake/?difficulty=hard')['body'];
    preg_match('/id="snake-best">(\d+)</', $deepExtraPage, $deepExtraBest);
    preg_match('/id="snake-best-meta">([^<]+)</', $deepExtraPage, $deepExtraMeta);
    preg_match('/id="snake-best">(\d+)</', $deepOriginalPage, $deepOriginalBest);
    se_check('Direktlink zeigt den Extra-Bestwert der Stufe',
        (int)($deepExtraBest[1] ?? -1) === 17, json_encode($deepExtraBest));
    se_check('Direktlink nennt Extra und Schwer',
        trim((string)($deepExtraMeta[1] ?? '')) === 'Extra · Schwer', json_encode($deepExtraMeta));
    se_check('Direktlink ohne Version zeigt Original',
        (int)($deepOriginalBest[1] ?? -1) === 9, json_encode($deepOriginalBest));

    echo "\nProfil und Spielekarte\n";
    $profilePage = $client->request('GET', '/profile.php?u=' . rawurlencode($username))['body'];
    se_check('Profil zeigt Snake Original und Extra getrennt',
        str_contains($profilePage, 'Schlange · Original') && str_contains($profilePage, 'Schlange · Extra'));
    $gamesPage = $client->request('GET', '/games.php')['body'];
    $cardBest = 'Orig. ' . nf((int)($deepOriginalBest[1] ?? -1))
        . ' · Extra ' . nf((int)($deepExtraBest[1] ?? -1));
    se_check('Spielekarte zeigt beide Snake-Bestwerte',
        str_contains($gamesPage, $cardBest), 'erwartet: ' . $cardBest);

    echo "\nTages-Challenge\n";
    $daily = se_play($client, 'medium', 10, true);
    $dailySubmit = (array)($daily['submit'] ?? []);
    $dailyStart = (array)($daily['start'] ?? []);
    se_check('Daily startet mit einer normalen Stufe',
        !empty($dailyStart['ok']) && !empty($dailyStart['daily'])
        && in_array((string)($dailyStart['difficulty'] ?? ''), ['easy', 'medium', 'hard'], true),
        json_encode($dailyStart));
    se_check('Daily läuft immer in der Original-Version',
        (string)($dailyStart['variant'] ?? '') === 'original'
        && ($dailyStart['config']['superfoods'] ?? true) === false,
        json_encode($dailyStart));
    se_check('Daily wird gewertet', !empty($dailySubmit['ok']), (string)($dailySubmit['error'] ?? ''));
    $attempt = db_row(
        'SELECT finished_at, score_value FROM daily_attempts
          WHERE user_id = ? AND game_key = "snake" AND challenge_date = ?',
        [$userId, daily_today()]
    );
    se_check('Daily-Versuch ist abgeschlossen',
        $attempt !== null && $attempt['finished_at'] !== null,
        json_encode($attempt));

    echo "\nBoss\n";
    $bossDenied = $client->api('/api/snake-start.php', ['difficulty' => 'boss']);
    se_check('Boss-Start ohne Freischaltung wird abgelehnt',
        empty($bossDenied['ok']) && (int)($bossDenied['__status'] ?? 0) === 403,
        json_encode($bossDenied));

    dbq(
        'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid) VALUES (?, ?, "boss", 0)',
        [$userId, 'boss:' . $snakeGameId]
    );
    $bossPage = $client->request('GET', '/games/snake/')['body'];
    se_check('Boss-Knopf ist nach der Freischaltung sichtbar', str_contains($bossPage, 'data-diff="boss"'));

    $boss = se_play($client, 'boss', 22);
    $bossSubmit = (array)($boss['submit'] ?? []);
    $bossReplay = (array)($boss['replay'] ?? []);
    $bossRow = db_row(
        'SELECT difficulty, score_value, won FROM game_scores
          WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $snakeGameId]
    );
    se_check('Boss-Runde wird gewertet',
        !empty($bossSubmit['ok']) && (int)($bossReplay['food'] ?? 0) >= 20,
        (string)($bossSubmit['error'] ?? ''));
    se_check('Boss-Runde ist siegreich',
        ($bossSubmit['won'] ?? false) === true && (int)($bossRow['won'] ?? 0) === 1
        && (string)($bossRow['difficulty'] ?? '') === 'boss');
    se_check('Boss-Runde bringt keinen Rekord-Multiplier', !isset($bossSubmit['record']));
    $bossAchievements = array_column((array)($bossSubmit['achievements'] ?? []), 'key');
    se_check('Erfolg boss_snake wird freigeschaltet', in_array('boss_snake', $bossAchievements, true));

    echo "\nErfolge\n";
    // Direkte Zeilen prüfen die neuen Bedingungstypen variantmax und sumscore.
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, variant, score_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "medium", "extra", 25, 0, 0, 0, 0, ?, NOW())',
        [$userId, $snakeGameId, json_encode(['variant' => 'extra'])]
    );
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, variant, score_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "medium", "original", 25, 0, 0, 0, 0, ?, NOW())',
        [$userId, $snakeGameId, json_encode(['variant' => 'original'])]
    );
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, variant, score_value, aux_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "medium", "extra", 10, 64, 0, 0, 0, 0, ?, NOW())',
        [$userId, $snakeGameId, json_encode(['variant' => 'extra', 'rainbow' => 1])]
    );
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, variant, score_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "medium", "original", 500, 0, 0, 0, 0, ?, NOW())',
        [$userId, $snakeGameId, json_encode(['variant' => 'original'])]
    );
    $unlockedKeys = array_column(check_achievements(db(), $userId), 'key');
    se_check('Extra 25 schaltet snake_extra25 frei', in_array('snake_extra25', $unlockedKeys, true), json_encode($unlockedKeys));
    se_check('Original 25 schaltet snake_purist frei', in_array('snake_purist', $unlockedKeys, true), json_encode($unlockedKeys));
    se_check('50 Futter schaltet snake_50 frei', in_array('snake_50', $unlockedKeys, true), json_encode($unlockedKeys));
    se_check('Regenbogen-Frucht schaltet snake_rainbow frei', in_array('snake_rainbow', $unlockedKeys, true), json_encode($unlockedKeys));
    se_check('500 Futter schalten snake_food500 frei', in_array('snake_food500', $unlockedKeys, true), json_encode($unlockedKeys));

    echo "\nManipulation\n";
    $tamperedStart = $client->api('/api/snake-start.php', ['difficulty' => 'medium']);
    dbq(
        'UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL 30 SECOND) WHERE token = ?',
        [(string)($tamperedStart['token'] ?? '')]
    );
    $tampered = $client->api('/api/submit-score.php', [
        'token' => (string)($tamperedStart['token'] ?? ''),
        'result' => ['moves' => [['tick' => 1, 'dir' => 'left']]],
    ]);
    se_check('Ungültige Wendung wird serverseitig abgelehnt',
        empty($tampered['ok']) && (int)($tampered['__status'] ?? 0) === 422,
        json_encode($tampered));
} catch (Throwable $e) {
    se_check('Snake-E2E ohne Ausnahme', false, $e->getMessage());
} finally {
    if ($userId > 0) {
        try {
            dbq('DELETE FROM game_sessions WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM game_scores WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM daily_attempts WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM user_entitlements WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM user_stats WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM users WHERE id = ?', [$userId]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Snake-E2E-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Snake-E2E-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
