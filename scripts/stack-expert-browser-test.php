<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Stack Tower: 5. Modus „Experte“ + 10.000-Block-Limit
 * ============================================================================
 * Prüft:
 *   - Konfiguration und Replay (Schwer bleibt bei 1.000, Experte bis 10.000),
 *   - Migration (ENUM enthält expert, zweimal ausführbar, database.sql gleich),
 *   - Freischaltung (499 auf Schwer gesperrt, 500 frei; Mittel/Boss zählen nicht),
 *   - 403/401/422 der Start-APIs inklusive zentralem /api/start-game.php,
 *   - echte gewertete 10.000-Block-Runde auf Experte mit Rekordbonus,
 *   - Rangliste (Filter Experte, Alle Schwierigkeiten mit Stufen-Abzeichen, nur Stack)
 *     und Profil-Badge,
 *   - Browser-UI: gesperrter Knopf mit sichtbarem Hinweis, Klick wirkungslos,
 *     ?difficulty=expert erst nach Freischaltung, Live-Freischaltung nach einer
 *     echten 500-Block-Runde auf Schwer ohne Neuladen, Start liefert 10.000er-Config.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/stack-expert-browser-test.php http://127.0.0.1:8080
 *
 * Ohne Chrome laufen die Server-/API-Prüfungen trotzdem; der Browserteil wird
 * übersprungen. In der CI verlangt SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/stack.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';
require_once __DIR__ . '/lib/stack-drops.php';

test_guard('scripts/stack-expert-browser-test.php');

$checks = 0;
$failures = 0;
$createdIds = [];
$proc = null;
$profile = '';
$log = '';
$cdp = null;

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

function se_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

/** HTTP-Client mit eigenem Cookie-Jar und CSRF-Token (Muster store-test.php). */
final class SeClient
{
    public string $csrf = '';
    private string $base;
    private string $jar;
    private string $lastError = '';

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nxs_stackexp_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    public function error(): string
    {
        return $this->lastError;
    }

    /** @return array{code:int, body:string, location:string} */
    public function request(string $method, string $path, $body = null, bool $jsonBody = false, bool $withCsrf = true): array
    {
        $ch = curl_init($this->base . $path);
        $headers = ['X-Requested-With: fetch'];
        if ($withCsrf && $this->csrf !== '') $headers[] = 'X-CSRF-Token: ' . $this->csrf;

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 60,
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
        $location = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $this->lastError = $raw === false ? (string)curl_error($ch) : '';
        curl_close($ch);

        return ['code' => $code, 'body' => is_string($raw) ? $raw : '', 'location' => $location];
    }

    public function api(string $method, string $path, ?array $payload = null): array
    {
        $res = $this->request($method, $path, $payload, $payload !== null);
        $json = json_decode($res['body'], true);
        if (!is_array($json)) {
            $this->lastError = 'Ungültige Antwort (HTTP ' . $res['code'] . ')';
            return ['ok' => false, 'error' => $this->lastError, '__status' => $res['code']];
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
            $this->lastError = 'Login fehlgeschlagen (dashboard.php ohne CSRF-Meta)';
            return false;
        }
        $this->csrf = $mm[1];
        return true;
    }
}

function se_user(string $username, string $password): int
{
    global $createdIds;
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash($password, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, ?, 30)', [$id, xp_for_level(30)]);
    $createdIds[] = $id;
    return $id;
}

function se_score(int $userId, int $gameId, string $difficulty, int $value): void
{
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, assisted, created_at)
         VALUES (?, ?, ?, ?, 0, NOW())',
        [$userId, $gameId, $difficulty, $value]
    );
}

function se_run_migration(string $file): void
{
    $sql = (string)file_get_contents(APP_ROOT . '/database/' . $file);
    $sql = (string)preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        db()->exec($statement);
    }
}

try {
    $expert = stack_config('expert');
    $hard = stack_config('hard');
    $medium = stack_config('medium');
    $boss = stack_config('boss');

    echo "Konfiguration\n";
    se_check('Fünf Stack-Stufen in fester Reihenfolge',
        array_keys(stack_difficulties()) === ['easy', 'medium', 'hard', 'expert', 'boss'],
        implode(',', array_keys(stack_difficulties())));
    se_check('Experte liegt bei Tempo, Todesschwelle und Punkten zwischen Schwer und Boss',
        (int)$expert['speed_num'] === 7 && (int)$expert['speed_den'] === 5
        && (int)$expert['speed_base'] === 22 && (int)$expert['speed_step'] === 2 && (int)$expert['speed_max'] === 45
        && (int)$expert['min_width'] === 100 && (int)$hard['min_width'] === 90 && (int)$boss['min_width'] === 110
        && (int)intdiv((int)$expert['speed_max'] * (int)$expert['speed_num'], (int)$expert['speed_den']) === 63
        && stack_points_factor('hard') === 1.25 && stack_points_factor('expert') === 1.35 && stack_points_factor('boss') === 1.5
        && (int)$hard['max_blocks'] === 1000 && (int)$expert['max_blocks'] === 10000 && (int)$boss['max_blocks'] === 1000
        && (int)$medium['max_blocks'] === 1000 && (int)$expert['max_frames'] === 400000
        && (int)$hard['max_frames'] === 60000 && (int)$boss['max_frames'] === 72000,
        json_encode(['expert' => $expert, 'hard' => $hard, 'boss' => $boss]));
    se_check('Stack-Stufenprüfung kennt Experte, globale valid_difficulty nicht',
        stack_is_difficulty('expert') && stack_is_difficulty('boss') && !stack_is_difficulty('foo')
        && difficulty_label('expert') === 'Experte'
        && !valid_difficulty('expert') && valid_difficulty('hard'));

    echo "\nReplay und Blocklimit\n";
    $seedHard = 12345;
    $rngHard = $seedHard & 0xFFFFFFFF;
    $sideHard = rng2048_next($rngHard) < 0.5 ? 1 : -1;
    $hardDrops = stack_test_perfect_drops(1, 1001, stack_base_footprint($hard), $sideHard, 0, 'hard');
    $hardReplay = stack_replay($seedHard, $hardDrops['drops'], 'hard');
    se_check('Schwer endet weiter bei 1.000 Blöcken',
        $hardReplay['ok'] && (int)$hardReplay['blocks'] === 1000 && (int)$hardReplay['perfect'] === 1000
        && (int)$hardReplay['frames'] < 60000,
        json_encode($hardReplay));

    $seedExpert = 987654321;
    $rngExpert = $seedExpert & 0xFFFFFFFF;
    $sideExpert = rng2048_next($rngExpert) < 0.5 ? 1 : -1;
    $expertDrops = stack_test_perfect_drops(1, 10000, stack_base_footprint($expert), $sideExpert, 0, 'expert');
    $expertReplay = stack_replay($seedExpert, $expertDrops['drops'], 'expert');
    se_check('10.000 perfekte Experten-Tipps liegen unter dem Frame-Limit',
        count($expertDrops['drops']) === 10000 && (int)end($expertDrops['drops']) < 400000,
        'letzter=' . (int)end($expertDrops['drops']));
    se_check('Server-Replay endet im Experten-Modus bei 10.000 Blöcken',
        !empty($expertReplay['ok']) && (int)$expertReplay['blocks'] === 10000
        && (int)$expertReplay['perfect'] === 10000 && (int)$expertReplay['frames'] < 400000
        && empty($expertReplay['died']) && empty($expertReplay['narrow']),
        json_encode($expertReplay));

    echo "\nMigration\n";
    $migrationOk = true;
    $migrationError = '';
    try {
        se_run_migration('migrate-store_103-stack-expert.sql');
        se_run_migration('migrate-store_103-stack-expert.sql');
    } catch (Throwable $e) {
        $migrationOk = false;
        $migrationError = $e->getMessage();
    }
    se_check('Migration läuft zweimal fehlerfrei', $migrationOk, $migrationError);
    $colScore = dbq("SHOW COLUMNS FROM game_scores LIKE 'difficulty'")->fetch(PDO::FETCH_ASSOC) ?: [];
    $colSession = dbq("SHOW COLUMNS FROM game_sessions LIKE 'difficulty'")->fetch(PDO::FETCH_ASSOC) ?: [];
    se_check('ENUM game_scores enthält expert', str_contains((string)($colScore['Type'] ?? ''), "'expert'"), json_encode($colScore));
    se_check('ENUM game_sessions enthält expert', str_contains((string)($colSession['Type'] ?? ''), "'expert'"), json_encode($colSession));
    $rewardMigrationOk = true;
    $rewardMigrationError = '';
    try {
        se_run_migration('migrate-store_104-stack-rewards.sql');
        se_run_migration('migrate-store_104-stack-rewards.sql');
    } catch (Throwable $e) {
        $rewardMigrationOk = false;
        $rewardMigrationError = $e->getMessage();
    }
    se_check('Stack-Reward-Migration läuft zweimal fehlerfrei', $rewardMigrationOk, $rewardMigrationError);
    $dump = (string)file_get_contents(APP_ROOT . '/database/database.sql');
    se_check('database.sql hat denselben ENUM-Stand',
        substr_count($dump, "ENUM('easy','medium','hard','boss','expert')") === 2);
    $newStackAchKeys = ['stack_50', 'stack_100', 'stack_wins_10', 'stack_hard_10', 'stack_grow_10',
        'stack_streak12', 'stack_streak15', 'stack_expert_100', 'stack_expert_1000'];
    $newStackAchCount = (int)db_val(
        'SELECT COUNT(*) FROM achievements WHERE ach_key IN (' . implode(',', array_fill(0, count($newStackAchKeys), '?')) . ')',
        $newStackAchKeys
    );
    $missingDump = array_values(array_filter($newStackAchKeys, static fn(string $key): bool => !str_contains($dump, "('" . $key . "'")));
    se_check('Migration und database.sql enthalten die neun neuen Stack-Erfolge',
        $newStackAchCount === 9 && $missingDump === [],
        'db=' . $newStackAchCount . ' · fehlend=' . implode(',', $missingDump));

    $game = db_row('SELECT * FROM games WHERE game_key = "stack"');
    if (!$game) throw new RuntimeException('Stack fehlt in der Datenbank.');
    $gameId = (int)$game['id'];
    $suffix = bin2hex(random_bytes(4));
    $password = 'StackExpert123!';

    $multiId = se_user('se_multi_' . $suffix, $password);
    for ($i = 0; $i < 10; $i++) {
        dbq(
            'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, aux_value, won, assisted, created_at)
             VALUES (?, ?, "hard", 12, 8, 1, 0, NOW())',
            [$multiId, $gameId]
        );
    }
    $multiKeys = array_column(check_achievements(db(), $multiId), 'key');
    se_check('Zehn Schwer-Siege mit Wachstum schalten die Mehr-Runden-Erfolge frei',
        in_array('stack_wins_10', $multiKeys, true)
        && in_array('stack_hard_10', $multiKeys, true)
        && in_array('stack_grow_10', $multiKeys, true),
        implode(',', $multiKeys));

    echo "\nFreischaltung und Start-APIs\n";
    $lockedName = 'se_lock_' . $suffix;
    $lockedId = se_user($lockedName, $password);
    se_score($lockedId, $gameId, 'hard', 499);
    se_score($lockedId, $gameId, 'medium', 600);
    se_score($lockedId, $gameId, 'boss', 600);
    se_check('499 auf Schwer (plus 600 auf Mittel/Boss) schalten nicht frei',
        !stack_expert_unlocked($lockedId) && !stack_difficulty_unlocked($lockedId, 'expert'));

    $guest = new SeClient($baseUrl);
    $guestStart = $guest->api('POST', '/api/stack-start.php', ['difficulty' => 'expert']);
    se_check('Gast wird beim Experten-Start mit 401 abgewiesen',
        ($guestStart['__status'] ?? 0) === 401 && empty($guestStart['ok']),
        json_encode($guestStart));
    $guestCentral = $guest->api('POST', '/api/start-game.php', ['game_key' => 'stack', 'difficulty' => 'expert']);
    se_check('Gast wird auch zentral mit 401 abgewiesen',
        ($guestCentral['__status'] ?? 0) === 401 && empty($guestCentral['ok']),
        json_encode($guestCentral));

    $lockedClient = new SeClient($baseUrl);
    se_check('Login gesperrtes Testkonto', $lockedClient->login($lockedName, $password), $lockedClient->error());
    $lockedStart = $lockedClient->api('POST', '/api/stack-start.php', ['difficulty' => 'expert']);
    se_check('Gesperrt: /api/stack-start.php lehnt Experte mit 403 ab',
        ($lockedStart['__status'] ?? 0) === 403 && empty($lockedStart['ok'])
        && str_contains((string)($lockedStart['error'] ?? ''), 'noch nicht freigeschaltet'),
        json_encode($lockedStart));
    $lockedCentral = $lockedClient->api('POST', '/api/start-game.php', ['game_key' => 'stack', 'difficulty' => 'expert']);
    se_check('Gesperrt: /api/start-game.php lehnt Experte mit 403 ab',
        ($lockedCentral['__status'] ?? 0) === 403 && empty($lockedCentral['ok']),
        json_encode($lockedCentral));
    $lockedDaily = $lockedClient->api('POST', '/api/stack-start.php', ['difficulty' => 'expert', 'daily' => true]);
    se_check('Experte ist nicht Teil der Tages-Challenge (422)',
        ($lockedDaily['__status'] ?? 0) === 422 && empty($lockedDaily['ok']),
        json_encode($lockedDaily));
    $fallback = $lockedClient->api('POST', '/api/stack-start.php', ['difficulty' => 'gibtsnicht']);
    se_check('Unbekannte Stufe fällt weiter auf Mittel zurück',
        !empty($fallback['ok']) && ($fallback['difficulty'] ?? '') === 'medium'
        && (int)($fallback['config']['max_blocks'] ?? 0) === 1000,
        json_encode($fallback));

    $openName = 'se_open_' . $suffix;
    $openId = se_user($openName, $password);
    se_score($openId, $gameId, 'hard', 500);
    se_score($openId, $gameId, 'expert', 50);
    se_check('500 auf Schwer schalten frei', stack_expert_unlocked($openId) && stack_difficulty_unlocked($openId, 'expert'));

    $openClient = new SeClient($baseUrl);
    se_check('Login freigeschaltetes Testkonto', $openClient->login($openName, $password), $openClient->error());
    $openDaily = $openClient->api('POST', '/api/stack-start.php', ['difficulty' => 'expert', 'daily' => true]);
    se_check('Tages-Challenge lehnt Experte auch für Freigeschaltete ab (422)',
        ($openDaily['__status'] ?? 0) === 422, json_encode($openDaily));

    $start = $openClient->api('POST', '/api/stack-start.php', ['difficulty' => 'expert']);
    se_check('Freigeschalteter Nutzer startet Experte mit 10.000er-Konfiguration',
        !empty($start['ok']) && ($start['difficulty'] ?? '') === 'expert'
        && (int)($start['config']['max_blocks'] ?? 0) === 10000
        && (int)($start['config']['max_frames'] ?? 0) === 400000
        && (int)($start['config']['min_width'] ?? 0) === 100
        && (int)($start['config']['speed_base'] ?? 0) === 22
        && (int)($start['config']['speed_step'] ?? 0) === 2
        && (int)($start['config']['speed_max'] ?? 0) === 45
        && (int)($start['bests']['expert'] ?? 0) === 50,
        json_encode($start));
    if (empty($start['ok']) || empty($start['token'])) throw new RuntimeException('Experten-Start fehlgeschlagen.');
    $startSession = db_row('SELECT id, difficulty, state_json, started_at FROM game_sessions WHERE token = ?', [$start['token']]);
    se_check('Experten-Session ist als expert gespeichert',
        $startSession !== null && (string)($startSession['difficulty'] ?? '') === 'expert');

    echo "\nGewerteter 10.000-Block-Lauf auf Experte\n";
    $seed = (int)($start['seed'] ?? 0);
    $rng = $seed & 0xFFFFFFFF;
    $side = rng2048_next($rng) < 0.5 ? 1 : -1;
    $dropsRun = stack_test_perfect_drops(1, 10000, stack_base_footprint($expert), $side, 0, 'expert')['drops'];
    $framesRun = (int)end($dropsRun) + 1;
    // Serverzeit an die Replay-Länge anpassen: frames <= (serverDuration + 5) * fps.
    $backdate = max(10, (int)ceil($framesRun / max(1, (int)$expert['fps'])) + 10);
    dbq('UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL ' . $backdate . ' SECOND) WHERE token = ?', [$start['token']]);
    $submit = $openClient->api('POST', '/api/submit-score.php', [
        'token'  => $start['token'],
        'result' => ['drops' => $dropsRun, 'revives' => []],
    ]);
    se_check('Server nimmt den 10.000-Block-Lauf an und wertet ihn',
        !empty($submit['ok']) && (int)($submit['score_value'] ?? 0) === 10000
        && !empty($submit['won']) && !empty($submit['personal_best']),
        json_encode($submit, JSON_UNESCAPED_UNICODE));
    $record = $submit['record'] ?? [];
    se_check('Experten-Rekord rechnet auf dem 300er-Deckel mit Faktor 1,35',
        (int)($record['base_points'] ?? 0) === STACK_MAX_POINTS
        && (int)($record['record_points'] ?? 0) === 600
        && (int)($record['world_bonus'] ?? -1) === 0
        && (int)($submit['points'] ?? 0) === 600
        && (int)($submit['xp'] ?? 0) === (int)ceil(STACK_MAX_POINTS / 2)
        && ($record['difficulty'] ?? '') === 'expert'
        && ($record['difficulty_label'] ?? '') === 'Experte',
        json_encode($record, JSON_UNESCAPED_UNICODE));
    se_check('Antwort liefert den neuen Experten-Bestwert',
        (int)($submit['bests']['expert'] ?? 0) === 10000
        && (int)($submit['bests']['hard'] ?? 0) === 500,
        json_encode($submit['bests'] ?? null));
    $awardedKeys = array_column((array)($submit['achievements'] ?? []), 'key');
    $missingNewAchievements = array_values(array_diff(
        ['stack_50', 'stack_100', 'stack_streak12', 'stack_streak15', 'stack_expert_100', 'stack_expert_1000'],
        $awardedKeys
    ));
    se_check('Experten-Lauf schaltet die neuen Stack-Erfolge frei',
        $missingNewAchievements === [], 'fehlend=' . implode(',', $missingNewAchievements) . ' · ' . implode(',', $awardedKeys));
    $earnedRewards = dbq(
        'SELECT item_key FROM user_entitlements WHERE user_id = ? AND item_key IN (?, ?, ?, ?)',
        [$openId, 'stack_blocks_aurora', 'stack_sky_storm', 'stack_blocks_phoenix', 'stack_sky_expert']
    )->fetchAll(PDO::FETCH_COLUMN);
    se_check('Die vier neuen Erfolgs-Looks werden gutgeschrieben',
        count($earnedRewards) === 4, implode(',', $earnedRewards));

    $row = db_row(
        'SELECT difficulty, score_value, aux_value, won, points_earned, xp_earned, detail
           FROM game_scores WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$openId, $gameId]
    );
    $detail = $row ? (json_decode((string)$row['detail'], true) ?: []) : [];
    $sessionAfter = db_row('SELECT status FROM game_sessions WHERE token = ?', [$start['token']]);
    se_check('Datenbank speichert den Lauf als expert mit 10.000 Blöcken und Rekord',
        $row !== null
        && (string)($row['difficulty'] ?? '') === 'expert'
        && (int)($row['score_value'] ?? 0) === 10000
        && (int)($row['won'] ?? 0) === 1
        && (int)($row['points_earned'] ?? 0) === 600
        && (int)($row['xp_earned'] ?? 0) === (int)ceil(STACK_MAX_POINTS / 2)
        && (int)($detail['blocks'] ?? 0) === 10000 && (int)($detail['perfect'] ?? 0) === 10000
        && ($detail['difficulty'] ?? '') === 'expert' && ($detail['verified'] ?? '') === 'server'
        && ($detail['record']['difficulty'] ?? '') === 'expert'
        && (string)($sessionAfter['status'] ?? '') === 'finished',
        json_encode(['row' => $row, 'detail' => $detail, 'session' => $sessionAfter], JSON_UNESCAPED_UNICODE));
    $flags = (int)($row['aux_value'] ?? 0);
    se_check('Experten-Lauf setzt die Flags für Serie und Expertenmarken',
        ($flags & 64) !== 0 && ($flags & 128) !== 0 && ($flags & 256) !== 0 && ($flags & 512) !== 0,
        'flags=' . $flags);

    $central = $openClient->api('POST', '/api/start-game.php', ['game_key' => 'stack', 'difficulty' => 'expert']);
    $centralSession = !empty($central['token'])
        ? db_row('SELECT difficulty FROM game_sessions WHERE token = ?', [$central['token']])
        : null;
    se_check('Zentraler Startweg erlaubt Experte mit Freischaltung',
        !empty($central['ok']) && $centralSession !== null && ($centralSession['difficulty'] ?? '') === 'expert',
        json_encode($central));

    echo "\nRangliste und Profil\n";
    $lbExpert = $openClient->request('GET', '/leaderboard.php?board=game&game=stack&difficulty=expert');
    se_check('Rangliste filtert Stack nach Experte',
        $lbExpert['code'] === 200 && str_contains($lbExpert['body'], 'value="expert"')
        && str_contains($lbExpert['body'], $openName) && str_contains($lbExpert['body'], '>10.000<'));
    $lbAll = $openClient->request('GET', '/leaderboard.php?board=game&game=stack');
    se_check('Rangliste „Alle Schwierigkeiten“ zeigt den Experten-Wert',
        $lbAll['code'] === 200 && str_contains($lbAll['body'], $openName) && str_contains($lbAll['body'], '>10.000<'));
    $lbHard = $openClient->request('GET', '/leaderboard.php?board=game&game=stack&difficulty=hard');
    se_check('Schwer-Filter zeigt nur den Schwer-Wert',
        $lbHard['code'] === 200 && str_contains($lbHard['body'], $openName)
        && str_contains($lbHard['body'], '>500<') && !str_contains($lbHard['body'], '>10.000<'));
    se_check('Rangliste „Alle Schwierigkeiten“ kennzeichnet die Stack-Stufe',
        preg_match('~<span class="lb-diff">Experte</span>~', $lbAll['body']) === 1);
    se_check('Gefilterte Stack-Rangliste zeigt kein Stufen-Abzeichen',
        !str_contains($lbHard['body'], 'lb-diff'));
    $lbSnake = $openClient->request('GET', '/leaderboard.php?board=game&game=snake');
    se_check('Experten-Filter erscheint nur bei Stack', !str_contains($lbSnake['body'], 'value="expert"'));
    $profilePage = $openClient->request('GET', '/profile.php?u=' . rawurlencode($openName));
    se_check('Profil zeigt das Experte-Badge',
        $profilePage['code'] === 200 && str_contains($profilePage['body'], 'badge-expert')
        && str_contains($profilePage['body'], 'Experte'));

    echo "\nBrowser-Oberfläche\n";
    $chrome = chrome_test_find();
    if ($chrome === null) {
        if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
            se_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
        } else {
            se_skip('Stack-Experten-Browser-Test', 'kein Chrome/Chromium gefunden');
        }
    } else {
        $port = chrome_test_free_port();
        $profile = sys_get_temp_dir() . '/nx_stack_expert_' . bin2hex(random_bytes(4));
        $log = sys_get_temp_dir() . '/nx_stack_expert_' . bin2hex(random_bytes(4)) . '.log';
        $proc = chrome_test_start($chrome, $port, $profile, $log);
        $cdp = new ChromeCdp(chrome_test_target($port, $log));
        $cdp->call('Page.enable');
        $cdp->call('Runtime.enable');

        // Animation kontrolliert pumpen, damit der Schwer-Lauf für die
        // Live-Freischaltung dieselben Frames trifft wie das Server-Replay.
        $driver = <<<'JS'
(function () {
  window.__stackRaf = [];
  window.__stackPumpCount = 0;
  window.__stackPumpTime = 0;
  window.requestAnimationFrame = function (cb) {
    window.__stackRaf.push(cb);
    return window.__stackRaf.length;
  };
  window.__stackState = function () {
    return window.__stackE2E ? window.__stackE2E.state() : null;
  };
  window.__stackPumpOne = function () {
    window.__stackPumpCount++;
    window.__stackPumpTime += 1000 / 60;
    var q = window.__stackRaf.splice(0);
    for (var i = 0; i < q.length; i++) q[i](window.__stackPumpTime);
  };
  window.__stackPumpToFrame = function (target) {
    var guard = 0;
    while (window.__stackState() && window.__stackState().frame < target) {
      if (document.querySelector('.result-hub')) break;
      window.__stackPumpOne();
      if (++guard > 5000) break;
    }
    return window.__stackState();
  };
  window.__stackTap = function () {
    var canvas = document.getElementById('stack-canvas');
    if (!canvas) return false;
    var rect = canvas.getBoundingClientRect();
    canvas.dispatchEvent(new PointerEvent('pointerdown', {
      bubbles: true, cancelable: true,
      clientX: rect.left + rect.width / 2, clientY: rect.top + rect.height / 2,
      pointerId: 1, pointerType: 'mouse', isPrimary: true
    }));
    return true;
  };
  window.__stackDropAt = function (target) {
    window.__stackPumpToFrame(target);
    var state = window.__stackState();
    if (!state || state.frame !== target) return { error: 'Frame nicht erreicht', state: state };
    window.__stackTap();
    var guard = 0;
    while (window.__stackState() && window.__stackState().pendingDrop
      && !document.querySelector('.result-hub')) {
      window.__stackPumpOne();
      if (++guard > 100) break;
    }
    return { state: window.__stackState() };
  };
  window.__stackPlay = function (targets) {
    var result = null;
    for (var i = 0; i < targets.length; i++) {
      result = window.__stackDropAt(targets[i]);
      if (result.error || document.querySelector('.result-hub')) break;
    }
    return {
      state: window.__stackState(),
      hub: document.querySelector('.result-hub')
        ? document.querySelector('.result-hub').innerText.replace(/\s+/g, ' ').trim()
        : null
    };
  };
})()
JS;
        $cdp->call('Page.addScriptToEvaluateOnNewDocument', ['source' => $driver]);

        $readDiffUi = function () use ($cdp): array {
            $ui = $cdp->evaluate(
                '(function(){'
                . ' var root=document.querySelector(".gp-stack");'
                . ' var btns=Array.prototype.map.call(document.querySelectorAll("#stack-diff .diff-btn"), function(b){'
                . '   return {diff:b.getAttribute("data-diff"), locked:b.hasAttribute("data-locked"), disabled:b.disabled, tag:b.tagName, text:b.textContent.replace(/\\s+/g," ").trim()};});'
                . ' var hint=document.getElementById("stack-expert-hint");'
                . ' var hr=hint?hint.getBoundingClientRect():null;'
                . ' return {unlocked:root?root.getAttribute("data-expert-unlocked"):null, btns:btns,'
                . '  hint:hint?hint.innerText.replace(/\\s+/g," ").trim():null,'
                . '  hintVisible: !!hint && hint.offsetParent !== null && getComputedStyle(hint).display !== "none" && !!hr && hr.width > 0,'
                . '  state: window.__stackE2E ? window.__stackE2E.state() : null,'
                . '  bestLabel: (document.getElementById("stack-best-label")||{}).textContent||null,'
                . '  overflow: document.documentElement.scrollWidth - window.innerWidth};'
                . '})()'
            );
            return is_array($ui) ? $ui : [];
        };

        // 1) Gastansicht (frisches Profil, keine Cookies).
        $cdp->navigate($baseUrl . '/games/stack/', '/games/stack/');
        $guestReady = chrome_test_wait(
            $cdp,
            '(function(){return !!window.__stackE2E && !!document.querySelector("#stack-diff .diff-btn[data-diff=hard]");})()',
            15,
            'Gastansicht Stack'
        );
        se_check('Stack-Seite ist als Gast bereit', $guestReady);
        $guestUi = $readDiffUi();
        $guestDiffs = array_map(static fn(array $b): string => (string)($b['diff'] ?? $b['text'] ?? ''), (array)($guestUi['btns'] ?? []));
        $guestLocked = $guestUi['btns'][3] ?? [];
        se_check('Gast sieht gesperrten Experten-Knopf an Position 4 mit Anmelde-Hinweis',
            ($guestUi['unlocked'] ?? '') === '0'
            && !in_array('expert', $guestDiffs, true)
            && ($guestLocked['locked'] ?? false) === true && ($guestLocked['disabled'] ?? false) === true
            && str_contains((string)($guestLocked['text'] ?? ''), 'Experte')
            && ($guestUi['hintVisible'] ?? false) === true
            && str_contains((string)($guestUi['hint'] ?? ''), 'Anmelden')
            && str_contains((string)($guestUi['hint'] ?? ''), '500'),
            json_encode($guestUi, JSON_UNESCAPED_UNICODE));

        // 2) Als gesperrtes Konto anmelden (499 auf Schwer).
        $cdp->navigate($baseUrl . '/login.php', '/login.php');
        $login = $cdp->evaluate(
            '(function(){var i=document.getElementById("identity"),p=document.getElementById("password");'
            . ' if(!i||!p||!i.form) return "missing";'
            . ' i.value=' . json_encode($lockedName) . '; p.value=' . json_encode($password) . ';'
            . ' i.form.submit(); return "ok";})()'
        );
        se_check('Login-Formular ist bedienbar', $login === 'ok', (string)$login);
        $logged = chrome_test_wait(
            $cdp,
            '(function(){return String(location.pathname)!=="/login.php" && !!(window.Platform&&Platform.user);})()',
            15,
            'Login gesperrtes Konto'
        );
        se_check('Browser ist als gesperrtes Testkonto angemeldet', $logged);
        if (!$logged) throw new RuntimeException('Login fehlgeschlagen.');

        $cdp->navigate($baseUrl . '/games/stack/', '/games/stack/');
        chrome_test_wait(
            $cdp,
            '(function(){return !!window.__stackE2E && !!document.querySelector("#stack-diff .diff-btn[data-diff=hard]");})()',
            15,
            'Stack gesperrtes Konto'
        );
        $lockedUi = $readDiffUi();
        $lockedBtns = (array)($lockedUi['btns'] ?? []);
        $lockedBtn = $lockedBtns[3] ?? [];
        $lockedTexts = array_map(static fn(array $b): string => (string)($b['text'] ?? ''), $lockedBtns);
        se_check('Gesperrtes Konto sieht fünf Stufen in der richtigen Reihenfolge',
            ($lockedUi['unlocked'] ?? '') === '0'
            && count($lockedBtns) === 5
            && str_starts_with($lockedTexts[0] ?? '', 'Leicht')
            && str_starts_with($lockedTexts[1] ?? '', 'Mittel')
            && str_starts_with($lockedTexts[2] ?? '', 'Schwer')
            && str_contains($lockedTexts[3] ?? '', 'Experte')
            && str_contains($lockedTexts[4] ?? '', 'Boss')
            && ($lockedBtn['locked'] ?? false) === true && ($lockedBtn['disabled'] ?? false) === true
            && ($lockedBtn['diff'] ?? null) === null,
            json_encode($lockedTexts, JSON_UNESCAPED_UNICODE));
        se_check('Gesperrter Hinweis ist sichtbar und nennt Bestwert 499/500',
            ($lockedUi['hintVisible'] ?? false) === true
            && str_contains((string)($lockedUi['hint'] ?? ''), 'Experte ab 500 Blöcken auf Schwer')
            && str_contains((string)($lockedUi['hint'] ?? ''), '499/500'),
            json_encode($lockedUi['hint'] ?? null, JSON_UNESCAPED_UNICODE));

        $clickLocked = $cdp->evaluate(
            '(function(){var b=document.querySelector("#stack-diff .diff-btn[data-locked]"); if(!b) return null;'
            . ' b.click(); b.dispatchEvent(new MouseEvent("click",{bubbles:true,cancelable:true}));'
            . ' var a=document.querySelector("#stack-diff .diff-btn.active");'
            . ' return {disabled:b.disabled, activeDiff:a?a.getAttribute("data-diff"):null, state:window.__stackE2E.state().difficulty};})()'
        );
        se_check('Klick auf den gesperrten Knopf ändert die Stufe nicht',
            is_array($clickLocked) && ($clickLocked['disabled'] ?? false) === true
            && ($clickLocked['activeDiff'] ?? '') === 'medium'
            && ($clickLocked['state'] ?? '') === 'medium',
            json_encode($clickLocked));

        $cdp->navigate($baseUrl . '/games/stack/?difficulty=expert', '/games/stack/');
        chrome_test_wait($cdp, '(function(){return !!window.__stackE2E && !!document.querySelector("#stack-diff .diff-btn[data-diff=hard]");})()', 15, 'Stack gesperrt URL');
        $lockedUrlDiff = $cdp->evaluate('window.__stackE2E.state().difficulty');
        se_check('?difficulty=expert wird ohne Freischaltung ignoriert', $lockedUrlDiff === 'medium', (string)$lockedUrlDiff);

        // Schmale Ansicht: Hinweis sichtbar, kein waagerechter Überlauf.
        $cdp->call('Emulation.setDeviceMetricsOverride', ['width' => 640, 'height' => 360, 'deviceScaleFactor' => 1, 'mobile' => true]);
        $mobileUi = $readDiffUi();
        se_check('Auf schmalem Querformat bleiben Hinweis sichtbar und kein waagerechter Überlauf',
            ($mobileUi['hintVisible'] ?? false) === true && (int)($mobileUi['overflow'] ?? 99) <= 1,
            json_encode(['hintVisible' => $mobileUi['hintVisible'] ?? null, 'overflow' => $mobileUi['overflow'] ?? null]));
        $cdp->call('Emulation.clearDeviceMetricsOverride');

        // 3) Live-Freischaltung: 500 Schwer-Blöcke echt spielen und werten.
        //    Danach muss Experte ohne Neuladen nutzbar sein.
        $cdp->navigate($baseUrl . '/games/stack/', '/games/stack/');
        chrome_test_wait($cdp, '(function(){return !!window.__stackE2E && !!document.querySelector("#stack-diff .diff-btn[data-diff=hard]");})()', 15, 'Stack für Schwer-Lauf');
        $cdp->evaluate('(function(){var b=document.querySelector("#stack-diff .diff-btn[data-diff=hard]"); if(b) b.click(); return true;})()');
        chrome_test_wait($cdp, '(function(){return !!window.__stackE2E && window.__stackE2E.state().difficulty === "hard";})()', 5, 'Schwer ausgewählt');

        $hardBeforeId = (int)db_val('SELECT COALESCE(MAX(id), 0) FROM game_sessions WHERE user_id = ?', [$lockedId]);
        $cdp->evaluate('document.getElementById("stack-start").click(); "ok"');
        $hardSession = null;
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            $hardSession = db_row(
                'SELECT id, token, difficulty, state_json FROM game_sessions
                  WHERE user_id = ? AND id > ? ORDER BY id DESC LIMIT 1',
                [$lockedId, $hardBeforeId]
            );
            if ($hardSession && ($hardSession['difficulty'] ?? '') === 'hard') break;
            usleep(200000);
        }
        if (!$hardSession || ($hardSession['difficulty'] ?? '') !== 'hard') {
            throw new RuntimeException('Schwer-Session für die Live-Freischaltung fehlt.');
        }
        $hardRunning = chrome_test_wait(
            $cdp,
            '(function(){return !!window.__stackE2E && window.__stackE2E.state().phase === "running";})()',
            15,
            'Schwer-Runde läuft'
        );
        if (!$hardRunning) throw new RuntimeException('Schwer-Runde startet nicht.');
        $hardRunStart = microtime(true);
        $hardState = json_decode((string)$hardSession['state_json'], true) ?: [];
        $hardSeed = (int)($hardState['seed'] ?? 0);
        $hardRng = $hardSeed & 0xFFFFFFFF;
        $hardSide = rng2048_next($hardRng) < 0.5 ? 1 : -1;
        $hardTargetDrops = stack_test_perfect_drops(1, 500, stack_base_footprint($hard), $hardSide, 0, 'hard')['drops'];

        // Serverzeit passend zur Replay-Länge, bevor der letzte Fehlwurf fällt.
        $hardFrames = (int)end($hardTargetDrops) + 5;
        $hardBackdate = max(10, (int)ceil($hardFrames / max(1, (int)$hard['fps'])) + 10);
        dbq(
            'UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL ' . $hardBackdate . ' SECOND) WHERE token = ?',
            [$hardSession['token']]
        );

        $cdp->evaluate('window.__stackE2E.setDrawEnabled(false); "ok"');
        $hardChunkState = null;
        $hardExpected = 0;
        foreach (array_chunk($hardTargetDrops, 25) as $chunk) {
            $hardExpected += count($chunk);
            $hardChunkState = $cdp->evaluate('window.__stackPlay(' . json_encode(array_values($chunk)) . ')');
            if (!is_array($hardChunkState)
                || (int)($hardChunkState['state']['score'] ?? -1) !== $hardExpected
                || ($hardChunkState['state']['phase'] ?? '') !== 'running'
                || !empty($hardChunkState['hub'])) {
                throw new RuntimeException('Schwer-Lauf endete vorzeitig: ' . json_encode($hardChunkState, JSON_UNESCAPED_UNICODE));
            }
        }
        se_check('Browser spielt 500 perfekte Schwer-Blöcke', is_array($hardChunkState)
            && (int)($hardChunkState['state']['score'] ?? 0) === 500
            && ($hardChunkState['state']['phase'] ?? '') === 'running');

        // Der Client wertet erst ab 3 Sekunden echter Spielzeit.
        $elapsedReal = microtime(true) - $hardRunStart;
        if ($elapsedReal < 3.6) usleep((int)ceil((3.6 - $elapsedReal) * 1000000));
        $hardFinalMiss = (int)end($hardTargetDrops) + 4;
        $hardEnd = $cdp->evaluate('window.__stackDropAt(' . $hardFinalMiss . ')');
        $cdp->evaluate('window.__stackE2E.setDrawEnabled(true); "ok"');
        se_check('Schwer-Runde endet mit Fehlwurf bei 500 Blöcken',
            is_array($hardEnd) && (int)($hardEnd['state']['score'] ?? 0) === 500
            && ($hardEnd['state']['endReason'] ?? '') === 'miss',
            json_encode($hardEnd));

        $hardScore = null;
        $hardDeadline = microtime(true) + 20;
        while (microtime(true) < $hardDeadline) {
            $hardScore = db_row(
                'SELECT difficulty, score_value FROM game_scores
                  WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
                [$lockedId, $gameId]
            );
            if ($hardScore && (string)($hardScore['difficulty'] ?? '') === 'hard'
                && (int)($hardScore['score_value'] ?? 0) === 500) break;
            usleep(200000);
        }
        se_check('Server speichert die 500 Schwer-Blöcke', $hardScore !== null
            && (string)($hardScore['difficulty'] ?? '') === 'hard'
            && (int)($hardScore['score_value'] ?? 0) === 500,
            json_encode($hardScore));
        se_check('Ergebnis-Hub der Schwer-Runde ist offen',
            chrome_test_wait($cdp, '(function(){return !!document.querySelector(".result-hub");})()', 15, 'Ergebnis Schwer-Lauf'));

        $closedHub = $cdp->evaluate(
            '(function(){var b=Array.prototype.find.call(document.querySelectorAll(".result-hub-actions button"),'
            . ' function(x){return x.textContent.trim()==="Neue Runde";}); if(!b) return false; b.click(); return true;})()'
        );
        se_check('„Neue Runde“ schließt den Ergebnis-Hub', $closedHub === true);
        $liveIdle = chrome_test_wait(
            $cdp,
            '(function(){return !!window.__stackE2E && window.__stackE2E.state().phase === "idle" && !document.querySelector(".result-hub");})()',
            10,
            'Zurück im Startmenü'
        );
        $liveUi = $readDiffUi();
        $liveBtns = (array)($liveUi['btns'] ?? []);
        $liveExpert = $liveBtns[3] ?? [];
        se_check('Live-Freischaltung: Experte ist nach 500 auf Schwer ohne Neuladen aktiv',
            $liveIdle
            && ($liveExpert['diff'] ?? '') === 'expert' && ($liveExpert['locked'] ?? true) === false
            && ($liveExpert['disabled'] ?? true) === false
            && str_contains((string)($liveExpert['text'] ?? ''), 'Experte')
            && ($liveUi['hint'] ?? null) === null,
            json_encode($liveUi, JSON_UNESCAPED_UNICODE));

        // 4) Server-Render nach Neuladen und Direktlink ?difficulty=expert.
        $cdp->navigate($baseUrl . '/games/stack/', '/games/stack/');
        $unlockedReady = chrome_test_wait(
            $cdp,
            '(function(){return !!window.__stackE2E && !!document.querySelector("#stack-diff .diff-btn[data-diff=expert]");})()',
            15,
            'Stack freigeschaltet'
        );
        se_check('Nach Neuladen ist der Experten-Knopf auch serverseitig aktiv', $unlockedReady);
        $openUi = $readDiffUi();
        $openBtns = (array)($openUi['btns'] ?? []);
        $expertBtn = $openBtns[3] ?? [];
        se_check('Freigeschaltete Ansicht zeigt Experte ohne Sperre und ohne Hinweis',
            ($openUi['unlocked'] ?? '') === '1'
            && count($openBtns) === 5
            && ($expertBtn['diff'] ?? '') === 'expert' && ($expertBtn['locked'] ?? true) === false
            && ($expertBtn['disabled'] ?? true) === false && str_contains((string)($expertBtn['text'] ?? ''), 'Experte')
            && ($openUi['hint'] ?? null) === null,
            json_encode($openUi, JSON_UNESCAPED_UNICODE));

        $cdp->navigate($baseUrl . '/games/stack/?difficulty=expert', '/games/stack/');
        chrome_test_wait($cdp, '(function(){return !!window.__stackE2E && !!document.querySelector("#stack-diff .diff-btn[data-diff=expert]");})()', 15, 'Stack Experte URL');
        $openUrlDiff = $cdp->evaluate('window.__stackE2E.state().difficulty');
        se_check('?difficulty=expert wählt die Stufe nach der Freischaltung', $openUrlDiff === 'expert', (string)$openUrlDiff);
        $cdp->navigate($baseUrl . '/games/stack/', '/games/stack/');
        chrome_test_wait($cdp, '(function(){return !!window.__stackE2E && !!document.querySelector("#stack-diff .diff-btn[data-diff=expert]");})()', 15, 'Stack freigeschaltet neutral');

        $cdp->evaluate('(function(){var b=document.querySelector("#stack-diff .diff-btn[data-diff=expert]"); if(b) b.click(); return true;})()');
        $expertSelected = chrome_test_wait(
            $cdp,
            '(function(){return !!window.__stackE2E && window.__stackE2E.state().difficulty === "expert";})()',
            5,
            'Experte ausgewählt'
        );
        se_check('Klick auf Experte wählt die Stufe', $expertSelected);
        $bestLabel = $cdp->evaluate('(document.getElementById("stack-best-label")||{}).textContent||""');
        se_check('HUD nennt „Bestwert · Experte“', $bestLabel === 'Bestwert · Experte', (string)$bestLabel);

        $beforeId = (int)db_val('SELECT COALESCE(MAX(id), 0) FROM game_sessions WHERE user_id = ?', [$lockedId]);
        $cdp->evaluate('document.getElementById("stack-start").click(); "ok"');
        $expertSession = null;
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            $expertSession = db_row(
                'SELECT id, token, difficulty, state_json FROM game_sessions
                  WHERE user_id = ? AND id > ? ORDER BY id DESC LIMIT 1',
                [$lockedId, $beforeId]
            );
            if ($expertSession && ($expertSession['difficulty'] ?? '') === 'expert') break;
            usleep(200000);
        }
        se_check('Browser startet eine echte Experten-Session', $expertSession !== null
            && ($expertSession['difficulty'] ?? '') === 'expert');
        $running = chrome_test_wait(
            $cdp,
            '(function(){return !!window.__stackE2E && window.__stackE2E.state().phase === "running";})()',
            15,
            'Experten-Runde läuft'
        );
        $runState = $cdp->evaluate('window.__stackE2E.state()');
        se_check('Client übernimmt 10.000 Blöcke und 400.000 Frames vom Server',
            $running && is_array($runState)
            && ($runState['difficulty'] ?? '') === 'expert'
            && (int)($runState['maxBlocks'] ?? 0) === 10000
            && (int)($runState['maxFrames'] ?? 0) === 400000,
            json_encode($runState));
        $expertBtnDuringRun = $cdp->evaluate(
            '(function(){var b=document.querySelector("#stack-diff .diff-btn[data-diff=expert]");'
            . ' return b ? {disabled:b.disabled, active:b.classList.contains("active")} : null;})()'
        );
        se_check('Stufen-Knöpfe sind während der Experten-Runde gesperrt',
            is_array($expertBtnDuringRun) && ($expertBtnDuringRun['disabled'] ?? false) === true
            && ($expertBtnDuringRun['active'] ?? false) === true,
            json_encode($expertBtnDuringRun));
    }
} catch (Throwable $e) {
    se_check('Stack-Experten-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    if ($cdp instanceof ChromeCdp) {
        try { $cdp->call('Browser.close'); } catch (Throwable $e) {}
        $cdp->close();
    }
    if ($proc !== null) chrome_test_stop($proc, $profile, $log);
    foreach ($createdIds as $id) {
        foreach (['game_scores', 'game_sessions', 'daily_attempts', 'user_achievements', 'user_entitlements', 'user_stats'] as $table) {
            try { dbq('DELETE FROM ' . $table . ' WHERE user_id = ?', [$id]); } catch (Throwable $e) {}
        }
        try { dbq('DELETE FROM users WHERE id = ?', [$id]); } catch (Throwable $e) {}
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Stack-Experten-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Stack-Experten-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
