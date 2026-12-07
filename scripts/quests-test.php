<?php
/**
 * NEXUS Arcade – Quest-Test
 * ============================================================================
 * Prüft ohne HTTP-Server:
 *   - feste und rotierende Tages-/Wochenziele,
 *   - deterministische Rotation und Wochenwechsel,
 *   - alle Fortschritts-Metriken inklusive points_earned,
 *   - Login-Serie, Serienbelohnung und Reset nach einer Lücke,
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

    qt_check('Täglich genau 3 aktive Ziele', count($daily) === 3, (string)count($daily));
    qt_check('Wöchentlich genau 3 aktive Ziele', count($weekly) === 3, (string)count($weekly));
    qt_check('Tagesziele ohne Duplikate', count(array_unique($dailyKeys)) === 3, implode(',', $dailyKeys));
    qt_check('Wochenziele ohne Duplikate', count(array_unique($weeklyKeys)) === 3, implode(',', $weeklyKeys));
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
    for ($i = 0; $i < 14; $i++) {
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
        'Über 14 Tage erscheinen alle Tagespool-Ziele',
        $seenDailyKeys === $dailyPool,
        implode(',', $seenDailyKeys)
    );
    qt_check(
        'Täglich bleiben genau zwei Pool-Ziele aktiv',
        count($poolKeys) === 2 && !in_array('d_login', $poolKeys, true),
        implode(',', $poolKeys)
    );

    $weeklyPool = [];
    foreach (quest_definitions() as $def) {
        if ($def['scope'] === 'weekly') {
            $weeklyPool[] = $def['key'];
        }
    }
    $seenWeekly = [];
    for ($i = 0; $i < 8; $i++) {
        $reference = date('Y-m-d', strtotime('+' . ($i * 7) . ' days'));
        foreach (quest_active_definitions('weekly', $reference) as $def) {
            $seenWeekly[$def['key']] = true;
        }
    }
    sort($weeklyPool);
    $seenWeeklyKeys = array_keys($seenWeekly);
    sort($seenWeeklyKeys);
    qt_check(
        'Über acht Wochen erscheinen alle Wochenpool-Ziele',
        $seenWeeklyKeys === $weeklyPool,
        implode(',', $seenWeeklyKeys)
    );

    qt_check('Tageszeitraum ist der Referenztag', quest_period_start('daily', '2026-12-07') === '2026-12-07');
    qt_check('Woche startet montags', quest_period_start('weekly', '2026-12-13') === '2026-12-07',
        quest_period_start('weekly', '2026-12-13'));
    qt_check('Montag bleibt Montag', quest_period_start('weekly', '2026-12-07') === '2026-12-07',
        quest_period_start('weekly', '2026-12-07'));

    echo "\nMetriken\n";
    $metricUser = qt_user();
    $gameIds = [];
    foreach (dbq('SELECT id, game_key FROM games WHERE game_key IN ("sudoku", "memory", "wordle", "g2048")') as $row) {
        $gameIds[$row['game_key']] = (int)$row['id'];
    }
    qt_check('Testspiele vorhanden', count($gameIds) === 4, implode(',', array_keys($gameIds)));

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
    foreach (['d_rounds', 'd_mix', 'd_win', 'd_daily', 'd_tile256', 'w_points'] as $key) {
        $metricDefs[$key] = quest_definition($key);
    }
    qt_check('Runden werden gezählt', quest_progress_value($metricUser, $metricDefs['d_rounds']) === 4,
        (string)quest_progress_value($metricUser, $metricDefs['d_rounds']));
    qt_check('Verschiedene Spiele werden gezählt', quest_progress_value($metricUser, $metricDefs['d_mix']) === 4,
        (string)quest_progress_value($metricUser, $metricDefs['d_mix']));
    qt_check('Siege werden gezählt', quest_progress_value($metricUser, $metricDefs['d_win']) === 1,
        (string)quest_progress_value($metricUser, $metricDefs['d_win']));
    qt_check('Daily-Abschluss wird gezählt', quest_progress_value($metricUser, $metricDefs['d_daily']) === 1,
        (string)quest_progress_value($metricUser, $metricDefs['d_daily']));
    qt_check('2048-Kachel wird gezählt', quest_progress_value($metricUser, $metricDefs['d_tile256']) === 256,
        (string)quest_progress_value($metricUser, $metricDefs['d_tile256']));
    qt_check('Punkte aus Spielen werden gezählt', quest_progress_value($metricUser, $metricDefs['w_points']) === 160,
        (string)quest_progress_value($metricUser, $metricDefs['w_points']));

    $overview = quest_overview($metricUser);
    qt_check('Übersicht liefert 3 Tages- und 3 Wochenziele',
        count($overview['daily']) === 3 && count($overview['weekly']) === 3,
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

    echo "\nLogin-Serie\n";
    $loginUser = qt_user();
    $streak = quest_login_streak($loginUser);
    qt_check('Ohne Abholung startet die Serie bei 0', $streak['current'] === 0 && $streak['next_streak'] === 1,
        json_encode($streak));
    $first = quest_claim($loginUser, 'd_login');
    qt_check('Erstes Login-Geschenk abgeholt', ($first['ok'] ?? false) === true && ($first['streak'] ?? 0) === 1,
        json_encode($first));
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

    $dayFourUser = qt_user();
    qt_claim_days($dayFourUser, 3);
    $dayFourStreak = quest_login_streak($dayFourUser);
    qt_check('Drei Vortage ergeben Tag 4', $dayFourStreak['current'] === 3 && $dayFourStreak['next_streak'] === 4,
        json_encode($dayFourStreak));
    $dayFour = quest_claim($dayFourUser, 'd_login');
    qt_check('Tag 4 zahlt 16 Punkte und 24 XP',
        ($dayFour['ok'] ?? false) === true && ($dayFour['streak'] ?? 0) === 4
        && (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$dayFourUser]) === 16
        && (int)db_val('SELECT total_xp FROM user_stats WHERE user_id = ?', [$dayFourUser]) === 24,
        json_encode($dayFour));

    $gapUser = qt_user();
    dbq(
        'INSERT INTO user_quest_claims (user_id, quest_key, period_start, points_awarded, xp_awarded)
         VALUES (?, ?, ?, 0, 0)',
        [$gapUser, 'd_login', qt_date(-2)]
    );
    $gapStreak = quest_login_streak($gapUser);
    qt_check('Lücke setzt die Serie zurück', $gapStreak['current'] === 0 && $gapStreak['next_streak'] === 1,
        json_encode($gapStreak));
    $gapClaim = quest_claim($gapUser, 'd_login');
    qt_check('Nach einer Lücke gilt wieder Tag 1',
        ($gapClaim['ok'] ?? false) === true && ($gapClaim['streak'] ?? 0) === 1
        && (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$gapUser]) === 10,
        json_encode($gapClaim));

    $capUser = qt_user();
    qt_claim_days($capUser, 10);
    $capStreak = quest_login_streak($capUser);
    qt_check('Lange Serie bleibt erhalten', $capStreak['current'] === 10 && $capStreak['next_streak'] === 11,
        json_encode($capStreak));
    $capClaim = quest_claim($capUser, 'd_login');
    qt_check('Serienbonus ist ab Tag 7 gedeckelt',
        ($capClaim['ok'] ?? false) === true
        && (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$capUser]) === 22
        && (int)db_val('SELECT total_xp FROM user_stats WHERE user_id = ?', [$capUser]) === 33,
        json_encode($capClaim));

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
        $loginGift !== null && $loginGift['claimed'] === true && $loginGift['login_streak'] === 1,
        json_encode($loginGift));
    qt_check('Navigation zählt das Login-Geschenk mit',
        quest_nav_summary($loginUser)['total'] === 3 && quest_nav_summary($loginUser)['done'] >= 1,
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
