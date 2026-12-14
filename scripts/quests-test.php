<?php
/**
 * NEXUS Arcade – Quest-Test
 * ============================================================================
 * Prüft ohne HTTP-Server:
 *   - feste und rotierende Tages-/Wochenziele,
 *   - deterministische Rotation und Wochenwechsel,
 *   - alle Fortschritts-Metriken inklusive points_earned,
 *   - Login-Geschenk ohne Serie und mit fester Belohnung,
 *   - Idempotenz, nur aktive Ziele und den Punkte-/XP-Ledger.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/quests-test.php
 */

declare(strict_types=1);

require __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/quests-test.php');

$checks = 0;
$failures = 0;
$userIds = [];

function qt_check(string $label, bool $ok, string $detail = ''): void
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

function qt_user(): int
{
    global $userIds;
    $suffix = bin2hex(random_bytes(4));
    $name = 'qt_' . $suffix;
    dbq(
        'INSERT INTO users (username, email, password_hash, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "1990-01-01", NOW(), 1, "user", NOW())',
        [$name, $name . '@example.invalid', password_hash('QuestTest123!', PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$id]);
    $userIds[] = $id;
    return $id;
}

function qt_date(int $offsetDays): string
{
    return date('Y-m-d', strtotime(($offsetDays >= 0 ? '+' : '') . $offsetDays . ' days'));
}

function qt_keys(array $defs): array
{
    return array_map(static fn(array $def): string => (string)$def['key'], $defs);
}

function qt_claim_days(int $userId, int $days): void
{
    for ($i = 1; $i <= $days; $i++) {
        dbq(
            'INSERT INTO user_quest_claims (user_id, quest_key, period_start, points_awarded, xp_awarded)
             VALUES (?, ?, ?, 0, 0)',
            [$userId, 'd_login', qt_date(-$i)]
        );
    }
}

try {
    echo "Rotation\n";
    $today = date('Y-m-d');
    $daily = quest_active_definitions('daily', $today);
    $weekly = quest_active_definitions('weekly', $today);
    $dailyKeys = qt_keys($daily);
    $weeklyKeys = qt_keys($weekly);

    qt_check('Täglich genau 4 aktive Ziele', count($daily) === 4, (string)count($daily));
    qt_check('Wöchentlich genau 4 aktive Ziele', count($weekly) === 4, (string)count($weekly));
    qt_check('Tagesziele ohne Duplikate', count(array_unique($dailyKeys)) === 4, implode(',', $dailyKeys));
    qt_check('Wochenziele ohne Duplikate', count(array_unique($weeklyKeys)) === 4, implode(',', $weeklyKeys));
    qt_check('Login-Geschenk ist immer aktiv', in_array('d_login', $dailyKeys, true), implode(',', $dailyKeys));
    qt_check('Wochenziele enthalten kein Login-Geschenk', !in_array('d_login', $weeklyKeys, true), implode(',', $weeklyKeys));
    qt_check(
        'Rotation ist für denselben Tag stabil',
        qt_keys(quest_active_definitions('daily', $today)) === $dailyKeys
            && qt_keys(quest_active_definitions('weekly', $today)) === $weeklyKeys
    );

    $poolKeys = array_values(array_filter(
        array_column(quest_active_definitions('daily', $today), 'key'),
        static fn(string $key): bool => $key !== 'd_login'
    ));
    $dailyPool = [];
    foreach (quest_definitions() as $def) {
        if ($def['scope'] === 'daily' && empty($def['fixed'])) {
            $dailyPool[] = $def['key'];
        }
    }
    $seenDaily = [];
    for ($i = 0; $i < 28; $i++) {
        foreach (quest_active_definitions('daily', qt_date($i)) as $def) {
            if ($def['key'] !== 'd_login') {
                $seenDaily[$def['key']] = true;
            }
        }
    }
    sort($dailyPool);
    $seenDailyKeys = array_keys($seenDaily);
    sort($seenDailyKeys);
    qt_check(
        'Über 28 Tage erscheinen alle Tagespool-Ziele',
        $seenDailyKeys === $dailyPool,
        implode(',', $seenDailyKeys)
    );
    qt_check(
        'Täglich bleiben genau drei Pool-Ziele aktiv',
        count($poolKeys) === 3 && !in_array('d_login', $poolKeys, true),
        implode(',', $poolKeys)
    );

    $weeklyPool = [];
    foreach (quest_definitions() as $def) {
        if ($def['scope'] === 'weekly') {
            $weeklyPool[] = $def['key'];
        }
    }
    $seenWeekly = [];
    for ($i = 0; $i < 26; $i++) {
        $reference = date('Y-m-d', strtotime('+' . ($i * 7) . ' days'));
        foreach (quest_active_definitions('weekly', $reference) as $def) {
            $seenWeekly[$def['key']] = true;
        }
    }
    sort($weeklyPool);
    $seenWeeklyKeys = array_keys($seenWeekly);
    sort($seenWeeklyKeys);
    qt_check(
        'Über 26 Wochen erscheinen alle Wochenpool-Ziele',
        $seenWeeklyKeys === $weeklyPool,
        implode(',', $seenWeeklyKeys)
    );

    $duplicateMetrics = [];
    for ($i = 0; $i < 60; $i++) {
        $seenMetrics = [];
        foreach (quest_active_definitions('daily', qt_date($i)) as $def) {
            if (isset($seenMetrics[$def['metric']])) {
                $duplicateMetrics[] = qt_date($i) . ':' . $def['metric'];
            }
            $seenMetrics[$def['metric']] = true;
        }
    }
    for ($i = 0; $i < 52; $i++) {
        $reference = date('Y-m-d', strtotime('+' . ($i * 7) . ' days'));
        $seenMetrics = [];
        foreach (quest_active_definitions('weekly', $reference) as $def) {
            if (isset($seenMetrics[$def['metric']])) {
                $duplicateMetrics[] = $reference . ':' . $def['metric'];
            }
            $seenMetrics[$def['metric']] = true;
        }
    }
    qt_check(
        'Aktive Ziele haben je Zeitraum verschiedene Metriken',
        $duplicateMetrics === [],
        implode(',', array_slice($duplicateMetrics, 0, 6))
    );

    qt_check('Tageszeitraum ist der Referenztag', quest_period_start('daily', '2026-12-07') === '2026-12-07');
    qt_check('Woche startet montags', quest_period_start('weekly', '2026-12-13') === '2026-12-07',
        quest_period_start('weekly', '2026-12-13'));
    qt_check('Montag bleibt Montag', quest_period_start('weekly', '2026-12-07') === '2026-12-07',
        quest_period_start('weekly', '2026-12-07'));

    echo "\nMetriken\n";
    $metricUser = qt_user();
    $gameIds = [];
    foreach (dbq('SELECT id, game_key FROM games WHERE game_key IN ("sudoku", "memory", "wordle", "g2048", "minesweeper")') as $row) {
        $gameIds[$row['game_key']] = (int)$row['id'];
    }
    qt_check('Testspiele vorhanden', count($gameIds) === 5, implode(',', array_keys($gameIds)));

    $addScore = static function (string $gameKey, int $points, int $won = 0, int $aux = 0, string $when = 'NOW()')
        use ($metricUser, $gameIds): void {
        dbq(
            'INSERT INTO game_scores (user_id, game_id, score_value, aux_value, won, points_earned, xp_earned, created_at)
             VALUES (?, ?, 5, ?, ?, ?, ?, ' . $when . ')',
            [$metricUser, $gameIds[$gameKey], $aux, $won, $points, $points]
        );
    };
    $addScore('sudoku', 100, 1);
    $addScore('memory', 30);
    $addScore('wordle', 20);
    $addScore('g2048', 10, 0, 256);
    $addScore('sudoku', 999, 1, 0, 'DATE_SUB(NOW(), INTERVAL 40 DAY)');

    $sessionGame = $gameIds['sudoku'];
    dbq(
        'INSERT INTO game_sessions (user_id, game_id, difficulty, state_json, token, status, started_at)
         VALUES (?, ?, "medium", NULL, ?, "finished", NOW())',
        [$metricUser, $sessionGame, bin2hex(random_bytes(32))]
    );
    $sessionId = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO daily_attempts (challenge_date, game_key, user_id, session_id, started_at, finished_at)
         VALUES (?, "sudoku", ?, ?, NOW(), NOW())',
        [date('Y-m-d'), $metricUser, $sessionId]
    );

    $metricDefs = [];
    foreach (['d_rounds', 'd_mix', 'd_win', 'd_wins3', 'd_points', 'd_tile128', 'd_tile256', 'w_daily', 'w_points'] as $key) {
        $metricDefs[$key] = quest_definition($key);
    }
    qt_check('Runden werden gezählt', quest_progress_value($metricUser, $metricDefs['d_rounds']) === 4,
        (string)quest_progress_value($metricUser, $metricDefs['d_rounds']));
    qt_check('Verschiedene Spiele werden gezählt', quest_progress_value($metricUser, $metricDefs['d_mix']) === 4,
        (string)quest_progress_value($metricUser, $metricDefs['d_mix']));
    qt_check('Siege werden gezählt', quest_progress_value($metricUser, $metricDefs['d_win']) === 1,
        (string)quest_progress_value($metricUser, $metricDefs['d_win']));
    qt_check('Drei-Siege-Ziel zählt den einen Sieg', quest_progress_value($metricUser, $metricDefs['d_wins3']) === 1,
        (string)quest_progress_value($metricUser, $metricDefs['d_wins3']));
    qt_check('Tagespunkte werden gezählt', quest_progress_value($metricUser, $metricDefs['d_points']) === 160,
        (string)quest_progress_value($metricUser, $metricDefs['d_points']));
    qt_check('Daily-Abschluss wird gezählt', quest_progress_value($metricUser, $metricDefs['w_daily']) === 1,
        (string)quest_progress_value($metricUser, $metricDefs['w_daily']));
    qt_check('128-Kachel wird gezählt', quest_progress_value($metricUser, $metricDefs['d_tile128']) === 256,
        (string)quest_progress_value($metricUser, $metricDefs['d_tile128']));
    qt_check('2048-Kachel wird gezählt', quest_progress_value($metricUser, $metricDefs['d_tile256']) === 256,
        (string)quest_progress_value($metricUser, $metricDefs['d_tile256']));
    qt_check('Punkte aus Spielen werden gezählt', quest_progress_value($metricUser, $metricDefs['w_points']) === 160,
        (string)quest_progress_value($metricUser, $metricDefs['w_points']));

    echo "\nMinesweeper-Metriken\n";
    $msUser = qt_user();
    $addMsScore = static function (string $difficulty, int $won) use ($msUser, $gameIds): void {
        dbq(
            'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, aux_value, won, points_earned, xp_earned, created_at)
             VALUES (?, ?, ?, 60, 0, ?, 60, 30, NOW())',
            [$msUser, $gameIds['minesweeper'], $difficulty, $won]
        );
    };
    $addMsScore('easy', 1);
    $addMsScore('hard', 1);
    $addMsScore('boss', 1);
    $addMsScore('medium', 0);
    $msDefs = [];
    foreach (['d_minesweeper_win', 'd_minesweeper_rounds', 'w_minesweeper_wins', 'w_minesweeper_hard'] as $key) {
        $msDefs[$key] = quest_definition($key);
    }
    qt_check('Minesweeper-Quests sind definiert',
        $msDefs['d_minesweeper_win'] !== null && $msDefs['d_minesweeper_rounds'] !== null
        && $msDefs['w_minesweeper_wins'] !== null && $msDefs['w_minesweeper_hard'] !== null);
    qt_check('Minesweeper-Runden werden gezählt',
        quest_progress_value($msUser, $msDefs['d_minesweeper_rounds']) === 4,
        (string)quest_progress_value($msUser, $msDefs['d_minesweeper_rounds']));
    qt_check('Minesweeper-Siege werden gezählt',
        quest_progress_value($msUser, $msDefs['d_minesweeper_win']) === 3,
        (string)quest_progress_value($msUser, $msDefs['d_minesweeper_win']));
    qt_check('Minesweeper-Wochensiege werden gezählt',
        quest_progress_value($msUser, $msDefs['w_minesweeper_wins']) === 3,
        (string)quest_progress_value($msUser, $msDefs['w_minesweeper_wins']));
    qt_check('Schwer- und Boss-Siege zählen für die Wochenquest',
        quest_progress_value($msUser, $msDefs['w_minesweeper_hard']) === 2,
        (string)quest_progress_value($msUser, $msDefs['w_minesweeper_hard']));

    $overview = quest_overview($metricUser);
    qt_check('Übersicht liefert 4 Tages- und 4 Wochenziele',
        count($overview['daily']) === 4 && count($overview['weekly']) === 4,
        count($overview['daily']) . '/' . count($overview['weekly']));
    $overviewGift = null;
    foreach ($overview['daily'] as $item) {
        if ($item['key'] === 'd_login') {
            $overviewGift = $item;
            break;
        }
    }
    qt_check('Login-Geschenk steht in der Übersicht', $overviewGift !== null);
    qt_check('Login-Geschenk ist sofort erledigt', $overviewGift !== null && $overviewGift['done'] === true);
    qt_check('Tageszähler zählt das Login-Geschenk mit', $overview['daily_done'] >= 1,
        (string)$overview['daily_done']);

    echo "\nLogin-Geschenk\n";
    $loginUser = qt_user();
    $first = quest_claim($loginUser, 'd_login');
    qt_check('Erstes Login-Geschenk abgeholt', ($first['ok'] ?? false) === true,
        json_encode($first));
    qt_check('Geschenk hat keine Serie', !array_key_exists('streak', $first), json_encode($first));
    qt_check('Tag 1 zahlt 10 Punkte und 15 XP',
        (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$loginUser]) === 10
        && (int)db_val('SELECT total_xp FROM user_stats WHERE user_id = ?', [$loginUser]) === 15);
    $again = quest_claim($loginUser, 'd_login');
    qt_check('Doppeltes Login-Geschenk wird verweigert',
        ($again['ok'] ?? true) === false && ($again['already'] ?? false) === true);
    qt_check('Doppelte Abholung zahlt nicht erneut',
        (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$loginUser]) === 10);
    qt_check('Login-Buchung steht im Ledger',
        (int)db_val(
            'SELECT COUNT(*) FROM point_transactions WHERE user_id = ? AND reason = ? AND game_id IS NULL',
            [$loginUser, 'Quest: Tägliches Geschenk']
        ) === 1);
    qt_check('Punkte-Ledger passt zur Statistik',
        (int)db_val('SELECT COALESCE(SUM(delta), 0) FROM point_transactions WHERE user_id = ?', [$loginUser])
            === (int)db_val('SELECT total_points - points_spent FROM user_stats WHERE user_id = ?', [$loginUser]));

    $longUser = qt_user();
    qt_claim_days($longUser, 10);
    $longClaim = quest_claim($longUser, 'd_login');
    qt_check('Geschenk zahlt auch nach zehn Tagen 10 Punkte und 15 XP',
        ($longClaim['ok'] ?? false) === true && !array_key_exists('streak', $longClaim)
        && (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$longUser]) === 10
        && (int)db_val('SELECT total_xp FROM user_stats WHERE user_id = ?', [$longUser]) === 15,
        json_encode($longClaim));

    echo "\nAktive Ziele\n";
    $activeKeys = qt_keys(quest_active_definitions('daily', date('Y-m-d')));
    $inactiveKey = null;
    foreach (quest_definitions() as $def) {
        if ($def['scope'] === 'daily' && empty($def['fixed']) && !in_array($def['key'], $activeKeys, true)) {
            $inactiveKey = $def['key'];
            break;
        }
    }
    qt_check('Ein heute inaktives Tagesziel ist vorhanden', $inactiveKey !== null);
    if ($inactiveKey !== null) {
        $inactive = quest_claim($loginUser, $inactiveKey);
        qt_check('Inaktives Ziel wird abgelehnt',
            ($inactive['ok'] ?? true) === false && ($inactive['code'] ?? '') === 'inactive',
            json_encode($inactive));
        qt_check('Inaktives Ziel erzeugt keine Buchung',
            (int)db_val(
                'SELECT COUNT(*) FROM user_quest_claims WHERE user_id = ? AND quest_key = ?',
                [$loginUser, $inactiveKey]
            ) === 0);
    }

    $unknown = quest_claim($loginUser, 'gibt_es_nicht');
    qt_check('Unbekanntes Ziel wird abgelehnt',
        ($unknown['ok'] ?? true) === false && ($unknown['code'] ?? '') === 'unknown',
        json_encode($unknown));

    $loginOverview = quest_overview($loginUser);
    $loginGift = null;
    foreach ($loginOverview['daily'] as $item) {
        if ($item['key'] === 'd_login') {
            $loginGift = $item;
            break;
        }
    }
    qt_check('Abgeholtes Login-Geschenk ist in der Übersicht markiert',
        $loginGift !== null && $loginGift['claimed'] === true && !isset($loginGift['login_streak']),
        json_encode($loginGift));
    qt_check('Navigation zählt das Login-Geschenk mit',
        quest_nav_summary($loginUser)['total'] === 4 && quest_nav_summary($loginUser)['done'] >= 1,
        json_encode(quest_nav_summary($loginUser)));
} catch (Throwable $e) {
    qt_check('Quest-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    foreach (array_reverse($userIds) as $id) {
        dbq('DELETE FROM users WHERE id = ?', [$id]);
    }
}

echo "\n";
if ($failures > 0) {
    echo "{$failures} von {$checks} Prüfungen fehlgeschlagen.\n";
    exit(1);
}
echo "Alle {$checks} Prüfungen bestanden.\n";
