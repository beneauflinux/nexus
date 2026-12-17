<?php
/**
 * NEXUS Arcade – Rekord-Vertrag im echten Wertungspfad
 * ============================================================================
 * Prüft über echte evaluate_and_award()-Aufrufe:
 *   - Top-Level record, personal_best und identisches detail.record,
 *   - multiplier-abhängige points_earned und Ledger-Begründung,
 *   - keine XP-Multiplikation,
 *   - Daily: personal_best, aber kein record; Stack-Basis am Deckel plus Daily-Bonus,
 *   - Stack: Rekordbonus rechnet auf der gedeckelten Basis, kein separater stack_cap,
 *   - Boss: echter Sudoku-Boss ohne record und ohne personal_best,
 *   - Tageslimit: finale Punkte werden gedeckelt, record.nominal_points bleibt.
 *
 * Die Testkonten und alle Folgedaten werden am Ende gelöscht.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/record-e2e-test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/record-e2e-test.php');

$checks = 0;
$failures = 0;
$userIds = [];

function e2e_check(string $label, bool $ok, string $detail = ''): void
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

function e2e_user(): int
{
    global $userIds;
    $suffix = bin2hex(random_bytes(4));
    $name = 'rt_e2e_' . $suffix;
    dbq(
        'INSERT INTO users (username, email, password_hash, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "1990-01-01", NOW(), 1, "user", NOW())',
        [$name, $name . '@example.invalid', password_hash('RecordE2E123!', PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$id]);
    $userIds[] = $id;
    return $id;
}

/** @return array{token:string,id:int} */
function e2e_session(int $userId, int $gameId, array $state): array
{
    $token = bin2hex(random_bytes(32));
    dbq(
        'INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
         VALUES (?, ?, "medium", ?, ?, DATE_SUB(NOW(), INTERVAL 10 SECOND), "active")',
        [$userId, $gameId, $token, json_encode($state, JSON_UNESCAPED_UNICODE)]
    );
    return ['token' => $token, 'id' => (int)db()->lastInsertId()];
}

function e2e_state(int $score): array
{
    return [
        'board' => array_fill(0, 8, array_fill(0, 8, 0)),
        'score' => $score,
        'lines' => 1,
        'pieces' => 1,
        'max_clear' => 1,
    ];
}

/** Saubere Stack-Tipps für einen echten Daily-Lauf (gleiche Testhilfe wie smoke.php). */
function e2e_stack_drops(int $seed, int $count, string $difficulty = 'medium'): array
{
    $cfg = stack_config($difficulty);
    $half = intdiv((int)$cfg['base_w'], 2);
    $fp = ['x0' => -$half, 'x1' => $half, 'z0' => -$half, 'z1' => $half];
    $rng = $seed & 0xFFFFFFFF;
    $side = rng2048_next($rng) < 0.5 ? 1 : -1;

    $drops = [];
    $start = 0;
    $streak = 0;
    $need = (int)$cfg['grow_streak'];

    for ($level = 1; $level <= $count; $level++) {
        $s = stack_block_setup($level, $fp, $cfg, $side);
        $axis = (string)$s['axis'];
        $w = (int)$s['width'];
        $from = $level === 1 ? 0 : 8;
        $span = intdiv(2 * (int)$s['R'], max(1, (int)$s['speed'])) + 40;

        $bestT = $from;
        $bestDist = PHP_INT_MAX;
        for ($t = $from; $t < $from + $span; $t++) {
            $dist = abs(stack_position($s['side'], $s['speed'], $t, $s['R']));
            if ($dist < $bestDist) {
                $bestDist = $dist;
                $bestT = $t;
            }
            if ($dist === 0) break;
        }

        $drops[] = $start + $bestT;
        $p = stack_position($s['side'], $s['speed'], $bestT, $s['R']);
        $bLo = $p - intdiv($w, 2);
        $bHi = $bLo + $w;
        $oLo = max($fp[$axis . '0'], $bLo);
        $oHi = min($fp[$axis . '1'], $bHi);
        if ($oHi - $oLo <= 0) break;
        if ($oHi - $oLo < $w - (int)$s['tol']) {
            $fp[$axis . '0'] = $oLo;
            $fp[$axis . '1'] = $oHi;
            $streak = 0;
        } else {
            $streak++;
            if ($need > 0 && $streak % $need === 0) {
                $fp = stack_grow_footprint($fp, $cfg);
            }
        }

        $start = $drops[count($drops) - 1] + 1;
        $side = -$side;
    }

    return $drops;
}

function e2e_cleanup(): void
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

register_shutdown_function('e2e_cleanup');

try {
    $gameId = (int)db_val('SELECT id FROM games WHERE game_key = "blockblast"');
    if ($gameId <= 0) {
        throw new RuntimeException('Block-Blast-Spiel fehlt.');
    }

    $userId = e2e_user();
    // Persönlicher Bestwert 50; der neue Lauf erreicht 100.
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, assisted, created_at)
         VALUES (?, ?, "medium", 50, 0, NOW())',
        [$userId, $gameId]
    );
    $session = e2e_session($userId, $gameId, e2e_state(100));

    $_SESSION['user_id'] = $userId;
    $_SESSION['csrf_token'] = $csrf = bin2hex(random_bytes(32));
    $_SERVER['HTTP_X_CSRF_TOKEN'] = $csrf;

    $response = evaluate_and_award($session['token'], []);

    e2e_check('Normal: Antwort ist ok', ($response['ok'] ?? false) === true);
    e2e_check('Normal: Top-Level record vorhanden', isset($response['record']));
    e2e_check('Normal: personal_best wird gemeldet', ($response['personal_best'] ?? false) === true);
    e2e_check('Normal: finale Punkte sind 4 × 2,00', (int)($response['points'] ?? 0) === 8,
        (string)($response['points'] ?? ''));
    e2e_check('Normal: Rekordbasis ist 4', (int)($response['record']['base_points'] ?? 0) === 4);
    e2e_check('Normal: Rekordpunkte sind 8', (int)($response['record']['record_points'] ?? 0) === 8);
    e2e_check('Normal: persönlicher Bonus ist 4', (int)($response['record']['personal_bonus'] ?? 0) === 4);
    e2e_check('Normal: Weltbonus bleibt aus', ($response['record']['world'] ?? true) === false);
    e2e_check('Normal: XP bleiben bei der Basis (2)', (int)($response['xp'] ?? 0) === 2,
        (string)($response['xp'] ?? ''));

    $score = db_row(
        'SELECT score_value, points_earned, xp_earned, detail
           FROM game_scores
          WHERE user_id = ? AND game_id = ?
          ORDER BY id DESC LIMIT 1',
        [$userId, $gameId]
    );
    $detail = json_decode((string)($score['detail'] ?? ''), true);
    e2e_check('Normal: Spieleintrag speichert den Rekordscore', (int)($score['score_value'] ?? 0) === 100);
    e2e_check('Normal: Spieleintrag speichert die Rekordpunkte', (int)($score['points_earned'] ?? 0) === 8);
    e2e_check('Normal: Spieleintrag speichert nur Basis-XP', (int)($score['xp_earned'] ?? 0) === 2);
    e2e_check('Normal: detail.record entspricht der API-Antwort',
        json_encode($detail['record'] ?? null, JSON_UNESCAPED_UNICODE)
            === json_encode($response['record'] ?? null, JSON_UNESCAPED_UNICODE));

    $ledger = db_row(
        'SELECT delta, reason FROM point_transactions
          WHERE user_id = ? AND game_id = ? AND reason LIKE "Block Blast:%"
          ORDER BY id DESC LIMIT 1',
        [$userId, $gameId]
    );
    e2e_check('Normal: Ledger bucht die finalen Punkte', (int)($ledger['delta'] ?? 0) === 8,
        'Delta ' . (string)($ledger['delta'] ?? '?'));
    e2e_check('Normal: Ledger-Grund nennt den Rekord-Multiplier',
        str_contains((string)($ledger['reason'] ?? ''), 'Rekord ×2,00'),
        (string)($ledger['reason'] ?? ''));

    // Daily: echter Stack-Daily-Start mit Challenge-Seed. Der persönliche
    // Bestwert wird gemeldet, Multiplier und Bonus bleiben aus.
    $stackId = (int)db_val('SELECT id FROM games WHERE game_key = "stack"');
    $dailyToken = daily_start('stack');
    $dailySession = db_row('SELECT id, difficulty, state_json FROM game_sessions WHERE token = ?', [$dailyToken]);
    $dailyState = json_decode((string)($dailySession['state_json'] ?? ''), true);
    // Die Tages-Challenge rotiert die Stufe; der Replay folgt der Session.
    $dailyDifficulty = (string)($dailySession['difficulty'] ?? 'medium');
    // Der frühere Bestwert muss dieselbe Stufe haben wie die Tagesrunde.
    // Sonst findet die Rekordprüfung keinen persönlichen Bestwert.
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, assisted, created_at)
         VALUES (?, ?, ?, 1, 0, NOW())',
        [$userId, $stackId, $dailyDifficulty]
    );
    dbq('UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL 120 SECOND) WHERE token = ?', [$dailyToken]);
    $dailyDrops = e2e_stack_drops((int)($dailyState['seed'] ?? 0), 26, $dailyDifficulty);
    $dailyReplay = stack_replay((int)($dailyState['seed'] ?? 0), $dailyDrops, $dailyDifficulty);
    $dailyRaw = (int)round(((int)$dailyReplay['blocks'] * 6 + (int)$dailyReplay['perfect'] * 4) * stack_points_factor($dailyDifficulty));
    $dailyBase = min(STACK_MAX_POINTS, $dailyRaw);
    $dailyBonus = min(60, (int)floor($dailyBase * 0.2));
    $dailyExpected = $dailyBase + $dailyBonus;
    $dailyExpectedXp = (int)ceil($dailyBase / 2) + (int)ceil($dailyBonus / 2);
    $dailyResponse = evaluate_and_award($dailyToken, ['drops' => $dailyDrops]);

    e2e_check('Daily: Stack-Replay liefert 26 Blöcke', (int)($dailyReplay['blocks'] ?? 0) === 26,
        (string)($dailyReplay['blocks'] ?? ''));
    e2e_check('Daily: personal_best bleibt true', ($dailyResponse['personal_best'] ?? false) === true);
    e2e_check('Daily: kein record-Objekt', !isset($dailyResponse['record']));
    e2e_check('Daily: Basis bleibt am Stack-Deckel und Bonus kommt obendrauf',
        (int)($dailyResponse['points'] ?? 0) === $dailyExpected
        && $dailyBase === min(STACK_MAX_POINTS, $dailyRaw)
        && $dailyBase <= STACK_MAX_POINTS
        && $dailyExpected > 200,
        'erwartet ' . $dailyExpected . ' (' . $dailyRaw . ' → ' . $dailyBase . ' + ' . $dailyBonus . '), erhalten ' . (string)($dailyResponse['points'] ?? ''));
    e2e_check('Daily: XP folgen der gedeckelten Basis plus Bonus',
        (int)($dailyResponse['xp'] ?? 0) === $dailyExpectedXp && $dailyExpectedXp > 100,
        'erwartet ' . $dailyExpectedXp . ', erhalten ' . (string)($dailyResponse['xp'] ?? ''));
    e2e_check('Daily: kein separater stack_cap in der Antwort',
        !isset($dailyResponse['stack_cap']), json_encode($dailyResponse['stack_cap'] ?? null));
    e2e_check('Daily: Tagesergebnis vorhanden', is_array($dailyResponse['daily_result'] ?? null));
    $dailyScore = db_row(
        'SELECT points_earned, xp_earned, detail FROM game_scores WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $stackId]
    );
    e2e_check('Daily: Spieleintrag speichert die gedeckelten Werte',
        (int)($dailyScore['points_earned'] ?? 0) === $dailyExpected
        && (int)($dailyScore['xp_earned'] ?? 0) === $dailyExpectedXp,
        json_encode($dailyScore));
    $dailyDetail = json_decode((string)($dailyScore['detail'] ?? ''), true);
    e2e_check('Daily: detail enthält keinen record und keinen stack_cap',
        !isset($dailyDetail['record']) && !isset($dailyDetail['stack_cap']));
    e2e_check('Daily: Tagesbonus wurde gewährt',
        (int)($dailyDetail['daily']['bonus'] ?? 0) > 0,
        json_encode($dailyDetail['daily'] ?? null));
    $dailyLedger = db_row(
        'SELECT delta, reason FROM point_transactions
          WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $stackId]
    );
    e2e_check('Daily: Ledger bucht die vollen Punkte', (int)($dailyLedger['delta'] ?? 0) === $dailyExpected,
        json_encode($dailyLedger));
    e2e_check('Daily: Ledger nennt keinen separaten Stack-Deckel-Hinweis',
        !str_contains((string)($dailyLedger['reason'] ?? ''), 'Stack-Deckel'),
        (string)($dailyLedger['reason'] ?? ''));

    // Normaler Stack-Lauf mit Rekord: Der Rekordbonus rechnet auf der auf
    // STACK_MAX_POINTS (300) gedeckelten Basis; einen separaten stack_cap-
    // Hinweis in der Endabrechnung gibt es nicht.
    $recordDifficulty = $dailyDifficulty === 'hard' ? 'medium' : 'hard';
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, assisted, created_at)
         VALUES (?, ?, ?, 1, 0, NOW())',
        [$userId, $stackId, $recordDifficulty]
    );
    $recordSeed = random_int(1, 4294967295);
    $recordToken = bin2hex(random_bytes(32));
    dbq(
        'INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
         VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 120 SECOND), "active")',
        [$userId, $stackId, $recordDifficulty, $recordToken, json_encode(['seed' => $recordSeed], JSON_UNESCAPED_UNICODE)]
    );
    $recordDrops = e2e_stack_drops($recordSeed, 26, $recordDifficulty);
    $recordReplay = stack_replay($recordSeed, $recordDrops, $recordDifficulty);
    $recordRaw = (int)round(((int)$recordReplay['blocks'] * 6 + (int)$recordReplay['perfect'] * 4) * stack_points_factor($recordDifficulty));
    $recordBase = min(STACK_MAX_POINTS, $recordRaw);
    $recordResponse = evaluate_and_award($recordToken, ['drops' => $recordDrops]);
    $recordPersonalPoints = min(600, (int)round($recordBase * 2));
    $recordWorldBonus = !empty($recordResponse['record']['world']) ? WORLD_RECORD_BONUS : 0;
    $recordExpected = $recordPersonalPoints + $recordWorldBonus;
    $recordExpectedXp = (int)ceil($recordBase / 2);
    e2e_check('Record: normaler Stack-Lauf hat einen Rekord', isset($recordResponse['record']));
    e2e_check('Record: nominal_points entsprechen Rekordwert plus Weltbonus',
        (int)($recordResponse['record']['record_points'] ?? 0) === $recordPersonalPoints
        && (int)($recordResponse['record']['base_points'] ?? 0) === $recordBase
        && (int)($recordResponse['record']['world_bonus'] ?? -1) === $recordWorldBonus
        && (int)($recordResponse['record']['nominal_points'] ?? 0) === $recordExpected
        && $recordBase <= STACK_MAX_POINTS
        && $recordExpected > 200,
        'erwartet ' . $recordExpected . ' auf Basis ' . $recordBase . ' (' . $recordRaw . ' roh), erhalten ' . (string)($recordResponse['record']['nominal_points'] ?? ''));
    e2e_check('Record: Stack-Punkte folgen Basisdeckel und Rekordbonus',
        (int)($recordResponse['points'] ?? 0) === $recordExpected,
        'erwartet ' . $recordExpected . ', erhalten ' . (string)($recordResponse['points'] ?? ''));
    e2e_check('Record: Stack-XP folgen dem Basisdeckel',
        (int)($recordResponse['xp'] ?? 0) === $recordExpectedXp && $recordExpectedXp > 100,
        'erwartet ' . $recordExpectedXp . ', erhalten ' . (string)($recordResponse['xp'] ?? ''));
    e2e_check('Record: kein separater stack_cap in der Antwort',
        !isset($recordResponse['stack_cap']), json_encode($recordResponse['stack_cap'] ?? null));
    $recordScore = db_row(
        'SELECT points_earned, xp_earned, detail FROM game_scores
          WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $stackId]
    );
    e2e_check('Record: Spieleintrag speichert die Werte auf gedeckelter Basis',
        (int)($recordScore['points_earned'] ?? 0) === $recordExpected
        && (int)($recordScore['xp_earned'] ?? 0) === $recordExpectedXp,
        json_encode($recordScore));
    $recordDetail = json_decode((string)($recordScore['detail'] ?? ''), true);
    e2e_check('Record: detail enthält keinen separaten stack_cap',
        !isset($recordDetail['stack_cap']), json_encode($recordDetail['stack_cap'] ?? null));
    $recordLedger = db_row(
        'SELECT delta, reason FROM point_transactions
          WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $stackId]
    );
    e2e_check('Record: Ledger bucht die vollen Punkte', (int)($recordLedger['delta'] ?? 0) === $recordExpected,
        json_encode($recordLedger));
    e2e_check('Record: Ledger nennt den Rekord, keinen separaten Deckel-Hinweis',
        str_contains((string)($recordLedger['reason'] ?? ''), 'Rekord ×2,00')
        && !str_contains((string)($recordLedger['reason'] ?? ''), 'Stack-Deckel'),
        (string)($recordLedger['reason'] ?? ''));

    // Boss: Sudoku ist der bestehende Boss-Modus. Über start_game_session()
    // läuft die echte Freischaltung und danach die echte Wertung; der
    // Rekord-Helper darf hier weder record noch personal_best erzeugen.
    $sudoku = db_row('SELECT * FROM games WHERE game_key = "sudoku"');
    $bossKey = 'boss:' . (int)$sudoku['id'];
    dbq(
        'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid)
         VALUES (?, ?, "boss", 0)',
        [$userId, $bossKey]
    );
    e2e_check('Boss: echte Freischaltung erlaubt den Start',
        store_boss_unlocked($userId, $sudoku)
            && store_game_access_allowed($userId, $sudoku, 'boss'));

    $bossSeed = random_int(1, 4294967295);
    $bossState = sudoku_generate('boss', $bossSeed);
    $bossToken = start_game_session('sudoku', 'boss', $bossState);
    dbq('UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL 30 SECOND) WHERE token = ?', [$bossToken]);
    $bossResponse = evaluate_and_award($bossToken, [
        'grid' => array_map('intval', $bossState['solution']),
    ]);
    $bossScore = db_row(
        'SELECT difficulty, score_value, points_earned, detail
           FROM game_scores WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, (int)$sudoku['id']]
    );
    $bossDetail = json_decode((string)($bossScore['detail'] ?? ''), true);

    e2e_check('Boss: Wertung ist ok', ($bossResponse['ok'] ?? false) === true);
    e2e_check('Boss: kein record-Objekt', !isset($bossResponse['record']));
    e2e_check('Boss: personal_best bleibt false', ($bossResponse['personal_best'] ?? true) === false);
    e2e_check('Boss: Punkte bleiben die Sudoku-Basis', (int)($bossResponse['points'] ?? 0) === 280,
        (string)($bossResponse['points'] ?? ''));
    e2e_check('Boss: Spieleintrag behält difficulty=boss', (string)($bossScore['difficulty'] ?? '') === 'boss');
    e2e_check('Boss: Spieleintrag speichert die Boss-Punkte', (int)($bossScore['points_earned'] ?? 0) === 280);
    e2e_check('Boss: detail enthält keinen record', !isset($bossDetail['record']));
    e2e_check('Boss: Erfolg boss_sudoku wird freigeschaltet',
        in_array('boss_sudoku', array_column((array)($bossResponse['achievements'] ?? []), 'key'), true));

    // Tageslimit: eine zusätzliche hohe Buchung schöpft das Limit aus. Die
    // finale API-Gutschrift wird auf 1 gedeckelt, die nominale Rekordsumme
    // bleibt im record-Objekt erhalten. Ein hoher Sentinel-Testwert verhindert,
    // dass echte Bestwerte aus der lokalen Datenbank den Allzeit-Bonus auslösen.
    $sentinel = e2e_user();
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, assisted, created_at)
         VALUES (?, ?, "medium", 2000000, 0, NOW())',
        [$sentinel, $gameId]
    );
    dbq(
        'INSERT INTO point_transactions (user_id, delta, reason, created_at)
         VALUES (?, ?, "Test-Tageslimit", NOW())',
        [$userId, POINTS_DAILY_CAP]
    );
    $capSession = e2e_session($userId, $gameId, e2e_state(200));
    $capResponse = evaluate_and_award($capSession['token'], []);

    e2e_check('Cap: record bleibt vorhanden', isset($capResponse['record']));
    e2e_check('Cap: API-Punkte werden auf 1 gedeckelt', (int)($capResponse['points'] ?? 0) === 1,
        (string)($capResponse['points'] ?? ''));
    e2e_check('Cap: nominal_points bleiben 16 vor dem Tageslimit',
        (int)($capResponse['record']['base_points'] ?? 0) === 8
        && (int)($capResponse['record']['record_points'] ?? 0) === 16
        && (int)($capResponse['record']['world_bonus'] ?? -1) === 0
        && (int)($capResponse['record']['nominal_points'] ?? 0) === 16,
        (string)($capResponse['record']['nominal_points'] ?? ''));
    e2e_check('Cap: Tageslimit wird gemeldet', ($capResponse['daily_cap']['reached'] ?? false) === true);

    $stackPage = (string)@file_get_contents(APP_ROOT . '/games/stack/index.php');
    e2e_check('Stack-HUD nutzt den Label-Vertrag Mittel',
        preg_match('~data-diff="medium"[^>]*>Mittel</button>~', $stackPage) === 1);
} catch (Throwable $e) {
    e2e_check('E2E-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    e2e_cleanup();
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} E2E-Rekord-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} E2E-Rekord-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
