<?php
/**
 * NEXUS Arcade – Minesweeper
 * ============================================================================
 * Prüft Feld, Opening, Replay, Wertung, Erfolge, Quests, Kosmetik, Boss-Shop
 * und den Ausschluss aus der Täglichen Challenge. Legt nur Wegwerfkonten an
 * und löscht sie am Ende.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/minesweeper-test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/minesweeper-test.php');

$checks = 0;
$failures = 0;
$userIds = [];

function ms_check(string $label, bool $ok, string $detail = ''): void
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

function ms_user(): int
{
    global $userIds;
    $suffix = bin2hex(random_bytes(4));
    $name = 'ms_test_' . $suffix;
    dbq(
        'INSERT INTO users (username, email, password_hash, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "1990-01-01", NOW(), 1, "user", NOW())',
        [$name, $name . '@example.invalid', password_hash('MinesweeperTest123!', PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$id]);
    $userIds[] = $id;
    return $id;
}

function ms_safe_indices(array $board): array
{
    $out = [];
    foreach ($board['mine_map'] as $index => $mine) {
        if ((int)$mine === 0) $out[] = (int)$index;
    }
    return $out;
}

function ms_mine_indices(array $board): array
{
    $out = [];
    foreach ($board['mine_map'] as $index => $mine) {
        if ((int)$mine === 1) $out[] = (int)$index;
    }
    return $out;
}

function ms_run_migration(string $file): void
{
    $sql = (string)file_get_contents(APP_ROOT . '/database/' . $file);
    $sql = (string)preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        db()->exec($statement);
    }
}

register_shutdown_function(static function (): void {
    global $userIds;
    foreach (array_reverse($userIds) as $id) {
        try { dbq('DELETE FROM users WHERE id = ?', [$id]); }
        catch (Throwable $e) { fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n"); }
    }
});

try {
    echo "Konfiguration\n";
    $configs = minesweeper_configs();
    ms_check('Vier Stufen vorhanden', array_keys($configs) === ['easy', 'medium', 'hard', 'boss'],
        implode(',', array_keys($configs)));
    ms_check('Leicht ist 9×9 mit 10 Minen',
        (int)$configs['easy']['rows'] === 9 && (int)$configs['easy']['cols'] === 9
        && (int)$configs['easy']['mines'] === 10);
    ms_check('Mittel ist 12×12 mit 24 Minen',
        (int)$configs['medium']['rows'] === 12 && (int)$configs['medium']['cols'] === 12
        && (int)$configs['medium']['mines'] === 24);
    ms_check('Schwer ist 16×16 mit 40 Minen',
        (int)$configs['hard']['rows'] === 16 && (int)$configs['hard']['cols'] === 16
        && (int)$configs['hard']['mines'] === 40);
    ms_check('Boss ist 30×16 mit 99 Minen',
        (int)$configs['boss']['rows'] === 16 && (int)$configs['boss']['cols'] === 30
        && (int)$configs['boss']['mines'] === 99);
    ms_check('Boss heißt boss, nicht expert', minesweeper_config('boss') !== null && minesweeper_config('expert') === null);
    ms_check('Trostpunkte und Niederlagen-Schwellen: Leicht 5 ab 10 s, Mittel 8 ab 20 s, Schwer 10 ab 30 s, Boss 10 ab 30 s',
        (int)$configs['easy']['loss_points'] === 5 && (int)$configs['easy']['loss_min_duration'] === 10
        && (int)$configs['medium']['loss_points'] === 8 && (int)$configs['medium']['loss_min_duration'] === 20
        && (int)$configs['hard']['loss_points'] === 10 && (int)$configs['hard']['loss_min_duration'] === 30
        && (int)$configs['boss']['loss_points'] === 10 && (int)$configs['boss']['loss_min_duration'] === 30);
    ms_check('Trostpunkte reichen je Stufe bis zur Obergrenze: Leicht 5–15, Mittel 8–20, Schwer 10–25, Boss 10–25',
        (int)$configs['easy']['loss_progress_max'] === 10
        && (int)$configs['medium']['loss_progress_max'] === 12
        && (int)$configs['hard']['loss_progress_max'] === 15
        && (int)$configs['boss']['loss_progress_max'] === 15
        && (int)$configs['easy']['loss_points'] + (int)$configs['easy']['loss_progress_max'] === 15
        && (int)$configs['medium']['loss_points'] + (int)$configs['medium']['loss_progress_max'] === 20
        && (int)$configs['hard']['loss_points'] + (int)$configs['hard']['loss_progress_max'] === 25
        && (int)$configs['boss']['loss_points'] + (int)$configs['boss']['loss_progress_max'] === 25);
    ms_check('Allgemeine Mindestdauer bleibt für Siege bei Leicht 3 s, Mittel 6 s, Schwer 10 s, Boss 30 s',
        (int)$configs['easy']['min_duration'] === 3
        && minesweeper_min_duration('easy') === 3
        && minesweeper_min_duration('medium') === 6
        && minesweeper_min_duration('hard') === 10
        && minesweeper_min_duration('boss') === 30);
    ms_check('Siege werden ab der allgemeinen Mindestdauer angenommen',
        minesweeper_duration_allowed('easy', 2) === false
        && minesweeper_duration_allowed('easy', 3) === true
        && minesweeper_duration_allowed('medium', 5) === false
        && minesweeper_duration_allowed('medium', 6) === true
        && minesweeper_duration_allowed('hard', 9) === false
        && minesweeper_duration_allowed('hard', 10) === true
        && minesweeper_duration_allowed('boss', 29) === false
        && minesweeper_duration_allowed('boss', 30) === true);
    ms_check('Niederlagen erhalten Trostpunkte erst ab 10/20/30/30 s',
        minesweeper_loss_min_duration('easy') === 10
        && minesweeper_loss_min_duration('medium') === 20
        && minesweeper_loss_min_duration('hard') === 30
        && minesweeper_loss_min_duration('boss') === 30
        && minesweeper_loss_duration_allowed('easy', 9) === false
        && minesweeper_loss_duration_allowed('easy', 10) === true
        && minesweeper_loss_duration_allowed('medium', 19) === false
        && minesweeper_loss_duration_allowed('medium', 20) === true
        && minesweeper_loss_duration_allowed('hard', 29) === false
        && minesweeper_loss_duration_allowed('hard', 30) === true
        && minesweeper_loss_duration_allowed('boss', 29) === false
        && minesweeper_loss_duration_allowed('boss', 30) === true);

    $game = db_row('SELECT * FROM games WHERE game_key = "minesweeper"');
    ms_check('Spielzeile vorhanden', $game !== null);
    ms_check('Spiel ist Logik & Denken mit Bestzeit aufsteigend',
        $game !== null && (string)$game['category'] === 'Logik & Denken'
        && (string)$game['score_label'] === 'Bestzeit'
        && (string)$game['score_mode'] === 'best'
        && (string)$game['score_direction'] === 'asc'
        && (int)$game['sort_order'] === 17);
    ms_check('Boss ist aktiviert', $game !== null && (int)$game['boss_enabled'] === 1
        && (int)$game['boss_price'] === 500 && (int)$game['boss_min_level'] === 5);
    ms_check('Boss-Support ist verdrahtet', $game !== null && store_game_supports_boss($game));
    ms_check('Boss-Shop-Item vorhanden', $game !== null && store_item('boss:' . (int)$game['id']) !== null);
    ms_check('Minesweeper ist nicht in der Täglichen Challenge',
        !in_array('minesweeper', array_column(daily_games(), 'game_key'), true));
    ms_check('Icon ist die Bombe', game_icon('minesweeper') === '💣');
    ms_check('Spielgrafik ist vorhanden', str_contains(game_art('minesweeper'), 'ga-primary'));

    echo "\nFeld\n";
    $board = minesweeper_generate('boss', 12345);
    ms_check('Boss-Feld hat 30×16 Felder', (int)$board['rows'] === 16 && (int)$board['cols'] === 30);
    ms_check('Boss-Feld hat 99 Minen', (int)$board['mines'] === 99);
    ms_check('Minenkarte ist vollständig', count($board['mine_map']) === 480 && count($board['numbers']) === 480);
    ms_check('Minenzahl stimmt', count(ms_mine_indices($board)) === 99);
    ms_check('Opening ist minenfrei', array_intersect($board['opening'], ms_mine_indices($board)) === []);
    ms_check('Opening räumt nicht das ganze Feld', count($board['opening']) < 480 - 99);
    ms_check('Opening ist nicht leer', count($board['opening']) > 0);
    $tightHidden = [];
    foreach ([733, 4358, 10074, 3006803814, 1337638306, 3289317104] as $tightSeed) {
        $tightBoard = minesweeper_generate('easy', $tightSeed);
        $tightSafe = (int)$tightBoard['rows'] * (int)$tightBoard['cols'] - (int)$tightBoard['mines'];
        $tightHidden[$tightSeed] = $tightSafe - count($tightBoard['opening']);
    }
    ms_check('Opening lässt mindestens sechs verdeckte sichere Felder',
        min($tightHidden) >= MINESWEEPER_MIN_HIDDEN_SAFE
        && MINESWEEPER_MIN_HIDDEN_SAFE >= MINESWEEPER_FREE_HINTS + 3,
        'verdeckt=' . json_encode($tightHidden));

    $numbersOk = true;
    foreach ($board['mine_map'] as $index => $mine) {
        if ((int)$mine === 1) continue;
        $expected = 0;
        foreach (minesweeper_neighbors((int)$index, 16, 30) as $next) {
            if ((int)$board['mine_map'][$next] === 1) $expected++;
        }
        if ((int)$board['numbers'][$index] !== $expected) { $numbersOk = false; break; }
    }
    ms_check('Alle Zahlen stimmen mit den Nachbarminen überein', $numbersOk);

    $same = minesweeper_generate('boss', 12345);
    ms_check('Feld ist deterministisch', $same['mine_map'] === $board['mine_map'] && $same['opening'] === $board['opening']);
    $other = minesweeper_generate('boss', 54321);
    ms_check('Anderer Seed ergibt ein anderes Feld', $other['mine_map'] !== $board['mine_map']);

    $view = minesweeper_public_view($board);
    ms_check('Client-Ansicht enthält Feld, Minen und Opening',
        (int)$view['rows'] === 16 && (int)$view['cols'] === 30 && (int)$view['mines'] === 99
        && (int)$view['safe_total'] === 381 && count($view['mine_map']) === 480
        && count($view['numbers']) === 480 && count($view['opening']) === count($board['opening']));

    echo "\nReplay\n";
    $safe = ms_safe_indices($board);
    $mines = ms_mine_indices($board);
    $win = minesweeper_replay_validate($board, $safe, $mines);
    ms_check('Alle sicheren Felder und alle Minen sind ein Sieg',
        !empty($win['ok']) && !empty($win['won']) && empty($win['mine_hit'])
        && (int)$win['safe_total'] === 381 && (int)$win['revealed'] === 381
        && (int)$win['correct_flags'] === 99 && !empty($win['all_flags_correct']));
    $loss = minesweeper_replay_validate($board, [$mines[0]], []);
    ms_check('Mine beendet die Runde als Niederlage',
        !empty($loss['ok']) && empty($loss['won']) && !empty($loss['mine_hit']));
    $incomplete = minesweeper_replay_validate($board, array_slice($safe, 0, -1), []);
    ms_check('Unvollständiges Feld wird abgelehnt', empty($incomplete['ok']));
    $duplicate = minesweeper_replay_validate($board, array_merge($safe, [$safe[0]]), []);
    ms_check('Doppelte Aufdeckung wird abgelehnt', empty($duplicate['ok']));
    $flagOnOpen = minesweeper_replay_validate($board, $safe, [$safe[0]]);
    ms_check('Fahne auf offenem Feld wird abgelehnt', empty($flagOnOpen['ok']));
    $tooManyFlags = minesweeper_replay_validate($board, $safe, array_fill(0, 100, $mines[0]));
    ms_check('Zu viele oder doppelte Fahnen werden abgelehnt', empty($tooManyFlags['ok']));

    echo "\nWertung\n";
    $session = ['difficulty' => 'boss', 'state_json' => json_encode(['seed' => 12345, 'board' => $board])];
    $score = score_minesweeper($session, ['revealed' => $safe, 'flags' => $mines], 120);
    ms_check('Boss-Sieg gibt 260 Punkte und 130 XP',
        (int)$score['points'] === 260 && (int)$score['xp'] === 130,
        'points=' . ($score['points'] ?? '?') . ' xp=' . ($score['xp'] ?? '?'));
    ms_check('Boss-Sieg speichert die Serverzeit als Bestzeit',
        (int)$score['score_value'] === 120 && !empty($score['won']));
    ms_check('Boss-Sieg setzt Alle-Minen- und Boss-Zeit-Bits',
        ((int)$score['aux_value'] & 2) === 2 && ((int)$score['aux_value'] & 8) === 8,
        (string)$score['aux_value']);
    ms_check('Detail nennt Feld, Minen und Serverprüfung',
        (int)$score['detail']['rows'] === 16 && (int)$score['detail']['cols'] === 30
        && (int)$score['detail']['mines'] === 99 && (string)$score['detail']['verified'] === 'server');

    $lossScore = score_minesweeper($session, ['revealed' => [$mines[0]], 'flags' => []], 120);
    ms_check('Boss-Niederlage gibt 10 Trostpunkte, 5 XP und won=0',
        (int)$lossScore['points'] === 10 && (int)$lossScore['xp'] === 5 && empty($lossScore['won'])
        && (int)($lossScore['detail']['safe_revealed'] ?? -1) === 0,
        'points=' . ($lossScore['points'] ?? '?') . ' xp=' . ($lossScore['xp'] ?? '?') . ' safe_revealed=' . ($lossScore['detail']['safe_revealed'] ?? '?'));
    $bossOpeningLoss = score_minesweeper(
        $session,
        ['revealed' => array_merge($board['opening'], [$mines[0]]), 'flags' => []],
        30
    );
    $bossSafeTotal = (int)$win['safe_total'];
    $bossLossBase = (int)$configs['boss']['loss_points'];
    $bossProgressMax = (int)$configs['boss']['loss_progress_max'];
    $bossOpeningExpected = $bossLossBase + min(
        $bossProgressMax,
        intdiv(count($board['opening']) * $bossProgressMax, $bossSafeTotal)
    );
    ms_check('Boss-Niederlage nach 30 s mit Startfeld gibt 10 Trostpunkte plus Fortschritt',
        (int)$bossOpeningLoss['points'] === $bossOpeningExpected && empty($bossOpeningLoss['won'])
        && (int)($bossOpeningLoss['detail']['safe_revealed'] ?? -1) === count($board['opening']),
        'points=' . ($bossOpeningLoss['points'] ?? '?') . ' expected=' . $bossOpeningExpected);
    $bossFullLoss = score_minesweeper(
        $session,
        ['revealed' => array_merge($safe, [$mines[0]]), 'flags' => []],
        30
    );
    $bossLossCap = $bossLossBase + $bossProgressMax;
    ms_check('Boss-Trostpunkte sind bei vollem Fortschritt auf 25 gedeckelt',
        (int)$bossFullLoss['points'] === $bossLossCap && (int)$bossFullLoss['xp'] === (int)ceil($bossLossCap / 2)
        && (int)($bossFullLoss['detail']['safe_revealed'] ?? -1) === $bossSafeTotal,
        'points=' . ($bossFullLoss['points'] ?? '?') . ' safe=' . ($bossFullLoss['detail']['safe_revealed'] ?? '?'));

    $easyBoard = minesweeper_generate('easy', 777);
    $easySafe = ms_safe_indices($easyBoard);
    $easySession = ['difficulty' => 'easy', 'state_json' => json_encode(['seed' => 777, 'board' => $easyBoard])];
    $easyMines = ms_mine_indices($easyBoard);
    $easyLossEarly = score_minesweeper($easySession, ['revealed' => [$easyMines[0]], 'flags' => []], 10);
    $easyLossProgress = score_minesweeper($easySession, [
        'revealed' => array_merge(array_slice($easySafe, 0, 36), [$easyMines[0]]),
        'flags'  => [],
    ], 10);
    $easyLossFull = score_minesweeper($easySession, [
        'revealed' => array_merge($easySafe, [$easyMines[0]]),
        'flags'  => [],
    ], 10);
    ms_check('Leicht-Niederlage nach 10 s gibt 5 Trostpunkte und 3 XP',
        (int)$easyLossEarly['points'] === 5 && (int)$easyLossEarly['xp'] === 3 && empty($easyLossEarly['won']),
        'points=' . ($easyLossEarly['points'] ?? '?') . ' xp=' . ($easyLossEarly['xp'] ?? '?'));
    ms_check('Leicht: mehr geräumte Felder geben mehr Trostpunkte',
        (int)$easyLossProgress['points'] === 10
        && (int)$easyLossProgress['detail']['safe_revealed'] === 36,
        'points=' . ($easyLossProgress['points'] ?? '?') . ' safe=' . ($easyLossProgress['detail']['safe_revealed'] ?? '?'));
    ms_check('Leicht-Trostpunkte sind bei vollem Fortschritt auf 15 gedeckelt',
        (int)$easyLossFull['points'] === 15 && (int)$easyLossFull['xp'] === 8,
        (string)($easyLossFull['points'] ?? '?'));

    $mediumBoard = minesweeper_generate('medium', 888);
    $mediumSafe = ms_safe_indices($mediumBoard);
    $mediumMines = ms_mine_indices($mediumBoard);
    $mediumSession = ['difficulty' => 'medium', 'state_json' => json_encode(['seed' => 888, 'board' => $mediumBoard])];
    $mediumSafeTotal = count($mediumSafe);
    $mediumProgressCount = intdiv($mediumSafeTotal, 2);
    $mediumProgressExpected = 14;
    $mediumLossEarly = score_minesweeper($mediumSession, ['revealed' => [$mediumMines[0]], 'flags' => []], 20);
    $mediumLossProgress = score_minesweeper($mediumSession, [
        'revealed' => array_merge(array_slice($mediumSafe, 0, $mediumProgressCount), [$mediumMines[0]]),
        'flags'  => [],
    ], 20);
    $mediumLossFull = score_minesweeper($mediumSession, [
        'revealed' => array_merge($mediumSafe, [$mediumMines[0]]),
        'flags'  => [],
    ], 20);
    ms_check('Mittel-Niederlage nach 20 s gibt 8 Trostpunkte und 4 XP',
        (int)$mediumLossEarly['points'] === 8 && (int)$mediumLossEarly['xp'] === 4 && empty($mediumLossEarly['won']),
        'points=' . ($mediumLossEarly['points'] ?? '?') . ' xp=' . ($mediumLossEarly['xp'] ?? '?'));
    ms_check('Mittel-Trostpunkte steigen mit geräumten Feldern',
        (int)$mediumLossProgress['points'] === $mediumProgressExpected
        && $mediumProgressExpected > 8 && $mediumProgressExpected < 20
        && (int)($mediumLossProgress['detail']['safe_revealed'] ?? -1) === $mediumProgressCount,
        'points=' . ($mediumLossProgress['points'] ?? '?') . ' expected=' . $mediumProgressExpected);
    ms_check('Mittel-Trostpunkte sind bei vollem Fortschritt auf 20 gedeckelt',
        (int)$mediumLossFull['points'] === 20 && (int)$mediumLossFull['xp'] === 10,
        'points=' . ($mediumLossFull['points'] ?? '?'));

    $hardBoard = minesweeper_generate('hard', 999);
    $hardSafe = ms_safe_indices($hardBoard);
    $hardMines = ms_mine_indices($hardBoard);
    $hardSession = ['difficulty' => 'hard', 'state_json' => json_encode(['seed' => 999, 'board' => $hardBoard])];
    $hardProgressCount = 108;
    $hardLossEarly = score_minesweeper($hardSession, ['revealed' => [$hardMines[0]], 'flags' => []], 30);
    $hardLossProgress = score_minesweeper($hardSession, [
        'revealed' => array_merge(array_slice($hardSafe, 0, $hardProgressCount), [$hardMines[0]]),
        'flags'  => [],
    ], 30);
    $hardLossFull = score_minesweeper($hardSession, [
        'revealed' => array_merge($hardSafe, [$hardMines[0]]),
        'flags'  => [],
    ], 30);
    ms_check('Schwer-Niederlage nach 30 s gibt 10 Trostpunkte und 5 XP',
        (int)$hardLossEarly['points'] === 10 && (int)$hardLossEarly['xp'] === 5 && empty($hardLossEarly['won']),
        'points=' . ($hardLossEarly['points'] ?? '?') . ' xp=' . ($hardLossEarly['xp'] ?? '?'));
    ms_check('Schwer-Trostpunkte steigen mit geräumten Feldern',
        (int)$hardLossProgress['points'] === 17
        && (int)($hardLossProgress['detail']['safe_revealed'] ?? -1) === $hardProgressCount,
        'points=' . ($hardLossProgress['points'] ?? '?') . ' safe=' . ($hardLossProgress['detail']['safe_revealed'] ?? '?'));
    ms_check('Schwer-Trostpunkte sind bei vollem Fortschritt auf 25 gedeckelt',
        (int)$hardLossFull['points'] === 25 && (int)$hardLossFull['xp'] === 13,
        'points=' . ($hardLossFull['points'] ?? '?'));

    $quickWins = [
        'Leicht' => score_minesweeper($easySession, ['revealed' => $easySafe, 'flags' => []], 3),
        'Mittel' => score_minesweeper($mediumSession, ['revealed' => $mediumSafe, 'flags' => []], 6),
        'Schwer' => score_minesweeper($hardSession, ['revealed' => $hardSafe, 'flags' => []], 10),
    ];
    ms_check('Schnelle Siege unter der Niederlagen-Schwelle bleiben gültig: Leicht 3 s = 100, Mittel 6 s = 140, Schwer 10 s = 200',
        !empty($quickWins['Leicht']['won']) && (int)$quickWins['Leicht']['points'] === 100
        && !empty($quickWins['Mittel']['won']) && (int)$quickWins['Mittel']['points'] === 140
        && !empty($quickWins['Schwer']['won']) && (int)$quickWins['Schwer']['points'] === 200,
        'Leicht=' . ($quickWins['Leicht']['points'] ?? '?')
        . ' Mittel=' . ($quickWins['Mittel']['points'] ?? '?')
        . ' Schwer=' . ($quickWins['Schwer']['points'] ?? '?'));

    $easyScore = score_minesweeper(
        $easySession,
        ['revealed' => $easySafe, 'flags' => []],
        25
    );
    ms_check('Leicht-Sieg ohne Fahnen unter 30 s setzt Bits 1 und 4',
        ((int)$easyScore['aux_value'] & 1) === 1 && ((int)$easyScore['aux_value'] & 4) === 4,
        (string)$easyScore['aux_value']);
    ms_check('Leicht-Sieg unter 30 s gibt 100 Punkte', (int)$easyScore['points'] === 100,
        (string)$easyScore['points']);

    echo "\nErfolge und Kosmetik\n";
    $userId = ms_user();
    $gameId = (int)$game['id'];
    $insertScore = static function (string $difficulty, int $scoreValue, int $aux, int $won = 1) use ($userId, $gameId): void {
        dbq(
            'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, aux_value, won, points_earned, xp_earned, detail, created_at)
             VALUES (?, ?, ?, ?, ?, ?, 0, 0, "{}", NOW())',
            [$userId, $gameId, $difficulty, $scoreValue, $aux, $won]
        );
    };
    for ($i = 0; $i < 50; $i++) $insertScore('easy', 25, 1);
    $insertScore('medium', 60, 0);
    $insertScore('hard', 120, 0);
    $insertScore('easy', 25, 2);
    $insertScore('easy', 25, 4);
    $insertScore('boss', 120, 8);

    $newAchievements = check_achievements(db(), $userId);
    $newKeys = array_column($newAchievements, 'key');
    foreach ([
        'minesweeper_first', 'minesweeper_win', 'minesweeper_10', 'minesweeper_50',
        'minesweeper_hard', 'minesweeper_nofail', 'minesweeper_flags', 'minesweeper_speed',
        'minesweeper_all', 'boss_minesweeper', 'boss_minesweeper_elite',
    ] as $key) {
        ms_check('Erfolg ' . $key . ' wird freigeschaltet', in_array($key, $newKeys, true));
    }
    ms_check('boss_all bleibt unverändert und wird nicht durch Minesweeper ausgelöst',
        !in_array('boss_all', $newKeys, true));
    ms_check('Minen-Boss-Titel wird freigeschaltet', user_owns($userId, 'title_minesweeper_boss'));
    ms_check('Erfolge werden dem Spiel Minesweeper zugeordnet',
        achievement_game_key('difficultyall:minesweeper') === 'minesweeper'
        && achievement_game_key('boss:minesweeper') === 'minesweeper'
        && achievement_game_key('flagcount:minesweeper:8') === 'minesweeper');
    ms_check('Gold-Kacheln werden für 50 Siege freigeschaltet', user_owns($userId, 'minesweeper_tiles_gold'));
    ms_check('Meister-Feld wird für alle drei Stufen freigeschaltet', user_owns($userId, 'minesweeper_board_master'));
    ms_check('Boss-Kacheln werden für den Boss-Sieg freigeschaltet', user_owns($userId, 'minesweeper_tiles_boss'));

    $bests = minesweeper_personal_bests($userId);
    ms_check('Bestzeiten werden je Stufe geführt',
        (int)$bests['easy'] === 25 && (int)$bests['medium'] === 60
        && (int)$bests['hard'] === 120 && (int)$bests['boss'] === 120,
        json_encode($bests));

    echo "\nQuests\n";
    $questDefs = [];
    foreach (['d_minesweeper_win', 'd_minesweeper_rounds', 'w_minesweeper_wins', 'w_minesweeper_hard'] as $key) {
        $questDefs[$key] = quest_definition($key);
    }
    ms_check('Vier Minesweeper-Quests sind definiert',
        $questDefs['d_minesweeper_win'] !== null && $questDefs['d_minesweeper_rounds'] !== null
        && $questDefs['w_minesweeper_wins'] !== null && $questDefs['w_minesweeper_hard'] !== null);
    ms_check('Runden-Quest zählt alle Runden',
        quest_progress_value($userId, $questDefs['d_minesweeper_rounds']) === 55,
        (string)quest_progress_value($userId, $questDefs['d_minesweeper_rounds']));
    ms_check('Sieges-Quest zählt alle Siege',
        quest_progress_value($userId, $questDefs['d_minesweeper_win']) === 55,
        (string)quest_progress_value($userId, $questDefs['d_minesweeper_win']));
    ms_check('Schwer/Boss-Quest zählt beide Stufen',
        quest_progress_value($userId, $questDefs['w_minesweeper_hard']) === 2,
        (string)quest_progress_value($userId, $questDefs['w_minesweeper_hard']));

    echo "\nKosmetik\n";
    $looks = game_cosmetic_items_for_game('minesweeper');
    ms_check('Minesweeper hat zehn Looks', count($looks) === 10, (string)count($looks));
    ms_check('Sechs Looks sind kaufbar', count(array_filter($looks, static fn(array $item): bool => empty($item['earned_only']))) === 6);
    ms_check('Vier Looks sind verdient', count(array_filter($looks, static fn(array $item): bool => !empty($item['earned_only']))) === 4);
    ms_check('Auch der Fahnen-Slot hat einen verdienten Look',
        ($looks['minesweeper_flags_gold']['unlock_achievement'] ?? '') === 'minesweeper_flags'
        && ($looks['minesweeper_flags_gold']['slot'] ?? '') === 'flags');
    ms_check('Slots sind Kacheln, Fahnen und Feld',
        array_keys(game_cosmetic_games()['minesweeper']['slots']) === ['tiles', 'flags', 'board']);
    ms_check('Fahnen haben einen eigenen Vorschau-Typ',
        game_cosmetic_preview_type(['slot' => 'flags']) === 'flags');
    $sets = game_cosmetic_sets_for_game('minesweeper');
    ms_check('Zwei Minesweeper-Sets vorhanden', count($sets) === 2, (string)count($sets));
    ms_check('Sets enthalten nur Minesweeper-Teile',
        array_reduce($sets, static fn(bool $ok, array $set): bool => $ok
            && array_reduce($set['items'], static fn(bool $inner, array $item): bool => $inner
                && (string)$item['game_key'] === 'minesweeper', true), true));

    echo "\nMigration\n";
    ms_run_migration('migrate-store_100-minesweeper.sql');
    ms_run_migration('migrate-store_100-minesweeper.sql');
    $migrationGame = db_row('SELECT * FROM games WHERE game_key = "minesweeper"');
    ms_check('Migration lässt genau eine Spielzeile', $migrationGame !== null
        && (int)db_val('SELECT COUNT(*) FROM games WHERE game_key = "minesweeper"') === 1);
    ms_check('Migration aktiviert den Boss', (int)$migrationGame['boss_enabled'] === 1
        && (int)$migrationGame['boss_price'] === 500 && (int)$migrationGame['boss_min_level'] === 5);
    $migrationAch = (int)db_val(
        'SELECT COUNT(*) FROM achievements WHERE ach_key IN
         ("minesweeper_first","minesweeper_win","minesweeper_10","minesweeper_50","minesweeper_hard",
          "minesweeper_nofail","minesweeper_flags","minesweeper_speed","minesweeper_all",
          "boss_minesweeper","boss_minesweeper_elite")'
    );
    ms_check('Migration legt elf Erfolge an', $migrationAch === 11, (string)$migrationAch);
    ms_check('Migration trägt Belohnungen nach und bleibt idempotent',
        (int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key = "minesweeper_tiles_gold"', [$userId]) === 1);

    echo "\nAnzeige\n";
    $leaderboard = (string)file_get_contents(APP_ROOT . '/leaderboard.php');
    ms_check('Rangliste filtert Minesweeper auf Siege und formatiert Zeit',
        str_contains($leaderboard, "minesweeper")
        && str_contains($leaderboard, 'gs.won = 1')
        && str_contains($leaderboard, 'store_hint_assisted_game_keys()'));
    $profile = (string)file_get_contents(APP_ROOT . '/profile.php');
    ms_check('Profil filtert Minesweeper auf Siege und formatiert Zeit',
        str_contains($profile, "minesweeper")
        && str_contains($profile, 'winFilter')
        && str_contains($profile, 'store_hint_assisted_game_keys()'));
    $gamesPage = (string)file_get_contents(APP_ROOT . '/games.php');
    ms_check('Spieleliste filtert Minesweeper auf Siege und formatiert Zeit',
        str_contains($gamesPage, 'minesweeper')
        && str_contains($gamesPage, 'gs.won = 1')
        && str_contains($gamesPage, 'store_hint_assisted_game_keys()'));
    $readme = (string)file_get_contents(APP_ROOT . '/README.md');
    ms_check('README nennt 18 Spiele, 137 Erfolge und die Migration',
        str_contains($readme, 'Achtzehn Spiele')
        && str_contains($readme, '137 Achievements')
        && str_contains($readme, 'migrate-store_100-minesweeper.sql'));
    $manifest = json_decode((string)file_get_contents(APP_ROOT . '/manifest.json'), true);
    ms_check('Manifest nennt achtzehn Spiele',
        is_array($manifest) && str_contains((string)($manifest['description'] ?? ''), 'Achtzehn Spiele'));
    $authAside = (string)file_get_contents(APP_ROOT . '/includes/ui.php');
    ms_check('Anmeldeseite nennt achtzehn Spiele',
        str_contains($authAside, 'Achtzehn Spiele. Ein Konto.'));
    $gamePage = (string)file_get_contents(APP_ROOT . '/games/minesweeper/index.php');
    $gameJs = (string)file_get_contents(APP_ROOT . '/games/minesweeper/game.js');
    ms_check('Steuerung ist neben den Looks umstellbar und gilt sofort',
        str_contains($gamePage, 'game_tools_bar($gameKey, $msSettingsHtml)')
        && str_contains($gamePage, 'value="flag-mode"')
        && str_contains($gamePage, 'value="tap-flag"')
        && str_contains($gamePage, 'Gilt sofort')
        && str_contains($gameJs, 'nexus_minesweeper_controls')
        && str_contains($gameJs, 'function applyControls')
        && str_contains($gameJs, 'function tapCell'));
} catch (Throwable $e) {
    ms_check('Minesweeper-Test ohne Ausnahme', false, $e->getMessage());
}

echo "\n";
if ($failures > 0) {
    echo "{$failures} von {$checks} Prüfungen fehlgeschlagen.\n";
    exit(1);
}
echo "Alle {$checks} Prüfungen bestanden.\n";
