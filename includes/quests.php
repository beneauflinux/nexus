<?php
/**
 * Quests: drei Tagesziele und drei Wochenziele quer durch die Spiele.
 * ============================================================================
 * Der Fortschritt wird aus den vorhandenen Daten berechnet (game_scores,
 * daily_attempts) – kein Zähler, der bei alten Partien nachgezogen werden
 * müsste. Belohnungen werden einmal pro Zeitraum in user_quest_claims
 * verbucht (Primärschlüssel user_id + quest_key + period_start).
 */

declare(strict_types=1);

/**
 * Alle Quest-Definitionen. metric bestimmt, woraus der Fortschritt kommt.
 *
 * @return array<int, array{key:string, scope:string, icon:string, title:string, desc:string,
 *                          metric:string, target:int, points:int, xp:int}>
 */
function quest_definitions(): array
{
    return [
        // ---------------------------------------------------------- Tagesziele
        [
            'key'    => 'd_rounds',
            'scope'  => 'daily',
            'icon'   => '🎯',
            'title'  => 'Drei Runden',
            'desc'   => 'Spiele heute 3 Runden – in welchem Spiel, ist egal.',
            'metric' => 'games',
            'target' => 3,
            'points' => 20,
            'xp'     => 30,
        ],
        [
            'key'    => 'd_mix',
            'scope'  => 'daily',
            'icon'   => '🎲',
            'title'  => 'Abwechslung',
            'desc'   => 'Spiele heute 2 verschiedene Spiele.',
            'metric' => 'distinct_games',
            'target' => 2,
            'points' => 25,
            'xp'     => 35,
        ],
        [
            'key'    => 'd_tile256',
            'scope'  => 'daily',
            'icon'   => '🔢',
            'title'  => '256-Kachel',
            'desc'   => 'Erreiche heute in 2048 die Kachel 256.',
            'metric' => 'tile_2048',
            'target' => 256,
            'points' => 40,
            'xp'     => 50,
        ],
        // --------------------------------------------------------- Wochenziele
        [
            'key'    => 'w_wins',
            'scope'  => 'weekly',
            'icon'   => '🥇',
            'title'  => 'Fünf Siege',
            'desc'   => 'Gewinne diese Woche 5 Partien.',
            'metric' => 'wins',
            'target' => 5,
            'points' => 80,
            'xp'     => 120,
        ],
        [
            'key'    => 'w_mix',
            'scope'  => 'weekly',
            'icon'   => '🧭',
            'title'  => 'Vier Spiele',
            'desc'   => 'Spiele diese Woche 4 verschiedene Spiele.',
            'metric' => 'distinct_games',
            'target' => 4,
            'points' => 70,
            'xp'     => 100,
        ],
        [
            'key'    => 'w_daily',
            'scope'  => 'weekly',
            'icon'   => '📅',
            'title'  => 'Daily-Fleiß',
            'desc'   => 'Schließe diese Woche 3 Tägliche Challenges ab.',
            'metric' => 'daily_done',
            'target' => 3,
            'points' => 90,
            'xp'     => 130,
        ],
    ];
}

/** Eine Definition per Schlüssel. */
function quest_definition(string $key): ?array
{
    foreach (quest_definitions() as $def) {
        if ($def['key'] === $key) {
            return $def;
        }
    }
    return null;
}

/**
 * Beginn des laufenden Zeitraums (Y-m-d). Die Woche startet montags.
 */
function quest_period_start(string $scope): string
{
    if ($scope === 'weekly') {
        return date('Y-m-d', strtotime('monday this week'));
    }
    return date('Y-m-d');
}

/** Ende des laufenden Zeitraums als Unix-Zeit (für den Countdown). */
function quest_period_ends(string $scope): int
{
    $start = strtotime(quest_period_start($scope) . ' 00:00:00');
    return $scope === 'weekly' ? strtotime('+7 days', $start) : strtotime('+1 day', $start);
}

/** Fortschritt eines Ziels aus den vorhandenen Daten. */
function quest_progress_value(int $userId, array $def): int
{
    $since = quest_period_start((string)$def['scope']);

    switch ($def['metric']) {
        case 'games':
            return (int)db_val(
                'SELECT COUNT(*) FROM game_scores WHERE user_id = ? AND created_at >= ?',
                [$userId, $since . ' 00:00:00']
            );

        case 'wins':
            return (int)db_val(
                'SELECT COUNT(*) FROM game_scores WHERE user_id = ? AND won = 1 AND created_at >= ?',
                [$userId, $since . ' 00:00:00']
            );

        case 'distinct_games':
            return (int)db_val(
                'SELECT COUNT(DISTINCT game_id) FROM game_scores WHERE user_id = ? AND created_at >= ?',
                [$userId, $since . ' 00:00:00']
            );

        case 'tile_2048':
            return (int)db_val(
                'SELECT COALESCE(MAX(gs.aux_value), 0)
                   FROM game_scores gs JOIN games g ON g.id = gs.game_id
                  WHERE gs.user_id = ? AND g.game_key = ? AND gs.created_at >= ?',
                [$userId, 'g2048', $since . ' 00:00:00']
            );

        case 'daily_done':
            return (int)db_val(
                'SELECT COUNT(*) FROM daily_attempts
                  WHERE user_id = ? AND finished_at IS NOT NULL AND challenge_date >= ?',
                [$userId, $since]
            );
    }

    return 0;
}

/**
 * Alle Quests mit Fortschritt, Zustand und Abhol-Status für die Anzeige.
 *
 * @return array{daily: array<int, array>, weekly: array<int, array>, daily_done:int,
 *               weekly_done:int, day_ends_in:int, week_ends_in:int}
 */
function quest_overview(int $userId): array
{
    $claims = [];
    foreach (dbq('SELECT quest_key, period_start FROM user_quest_claims WHERE user_id = ?', [$userId]) as $row) {
        $claims[$row['quest_key'] . '|' . $row['period_start']] = true;
    }

    $out = ['daily' => [], 'weekly' => [], 'daily_done' => 0, 'weekly_done' => 0,
            'day_ends_in' => max(0, quest_period_ends('daily') - time()),
            'week_ends_in' => max(0, quest_period_ends('weekly') - time())];

    foreach (quest_definitions() as $def) {
        $period   = quest_period_start($def['scope']);
        $progress = min($def['target'], quest_progress_value($userId, $def));
        $claimed  = isset($claims[$def['key'] . '|' . $period]);
        $done     = $progress >= $def['target'];

        $item = $def + [
            'progress' => $progress,
            'done'     => $done,
            'claimed'  => $claimed,
            'pct'      => $def['target'] > 0 ? (int)round($progress / $def['target'] * 100) : 0,
        ];

        $out[$def['scope'] === 'weekly' ? 'weekly' : 'daily'][] = $item;
        if ($done) {
            $out[$def['scope'] === 'weekly' ? 'weekly_done' : 'daily_done']++;
        }
    }

    return $out;
}

/**
 * Kompakter Stand für die Navigation: erledigte Tagesziele (auch noch nicht
 * abgeholte) und Gesamtzahl.
 *
 * @return array{done:int, total:int}
 */
function quest_nav_summary(int $userId): array
{
    static $cache = [];
    if (isset($cache[$userId])) {
        return $cache[$userId];
    }

    $period  = quest_period_start('daily');
    $claimed = [];
    foreach (dbq('SELECT quest_key FROM user_quest_claims WHERE user_id = ? AND period_start = ?', [$userId, $period]) as $row) {
        $claimed[$row['quest_key']] = true;
    }

    $done = 0;
    $total = 0;
    foreach (quest_definitions() as $def) {
        if ($def['scope'] !== 'daily') {
            continue;
        }
        $total++;
        if (isset($claimed[$def['key']]) || quest_progress_value($userId, $def) >= $def['target']) {
            $done++;
        }
    }

    return $cache[$userId] = ['done' => $done, 'total' => $total];
}

/**
 * Belohnung abholen (idempotent pro Zeitraum).
 *
 * @return array{ok:bool, error?:string, code?:string, already?:bool, points?:int, xp?:int, level?:int, level_up?:bool}
 */
function quest_claim(int $userId, string $key): array
{
    $def = quest_definition($key);
    if (!$def) {
        return ['ok' => false, 'code' => 'unknown', 'error' => 'Unbekannte Quest.'];
    }

    $period = quest_period_start($def['scope']);
    if (quest_progress_value($userId, $def) < $def['target']) {
        return ['ok' => false, 'code' => 'progress', 'error' => 'Ziel noch nicht erreicht.'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $ins = dbq(
            'INSERT IGNORE INTO user_quest_claims (user_id, quest_key, period_start, points_awarded, xp_awarded)
             VALUES (?, ?, ?, ?, ?)',
            [$userId, $key, $period, $def['points'], $def['xp']]
        );
        if ($ins->rowCount() === 0) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'already', 'already' => true, 'error' => 'Belohnung wurde bereits abgeholt.'];
        }

        // Altkonten ohne Statistik-Zeile: erst anlegen, sonst liefe das UPDATE
        // unten ins Leere und die Quest-Belohnung wäre verloren.
        $stats = db_row('SELECT total_xp, level FROM user_stats WHERE user_id = ? FOR UPDATE', [$userId]);
        if (!$stats) {
            dbq('INSERT IGNORE INTO user_stats (user_id) VALUES (?)', [$userId]);
            $stats = db_row('SELECT total_xp, level FROM user_stats WHERE user_id = ? FOR UPDATE', [$userId]);
        }
        $oldLevel = (int)$stats['level'];
        $newXp    = (int)$stats['total_xp'] + (int)$def['xp'];
        [$newLevel] = level_from_xp($newXp);

        dbq(
            'UPDATE user_stats SET total_points = total_points + ?, total_xp = total_xp + ?,
                    level = ?, updated_at = NOW() WHERE user_id = ?',
            [(int)$def['points'], (int)$def['xp'], $newLevel, $userId]
        );

        $reason = 'Quest: ' . $def['title'];
        if ((int)$def['points'] > 0) {
            dbq('INSERT INTO point_transactions (user_id, delta, reason, created_at) VALUES (?, ?, ?, NOW())',
                [$userId, (int)$def['points'], $reason]);
        }
        if ((int)$def['xp'] > 0) {
            dbq('INSERT INTO xp_transactions (user_id, delta, reason, created_at) VALUES (?, ?, ?, NOW())',
                [$userId, (int)$def['xp'], $reason]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return [
        'ok'       => true,
        'points'   => (int)$def['points'],
        'xp'       => (int)$def['xp'],
        'level'    => $newLevel,
        'level_up' => $newLevel > $oldLevel,
    ];
}

/**
 * Fehlertext zu einem Fehlercode aus quest_claim(). Über den Code (statt über
 * den Text selbst) ist die Weiterleitung adressierbar und ein manipuliertes
 * ?qerr= kann nur bekannte Meldungen zeigen.
 */
function quest_claim_error_message(string $code): string
{
    $messages = [
        'already'  => 'Belohnung wurde bereits abgeholt.',
        'progress' => 'Ziel noch nicht erreicht.',
        'unknown'  => 'Unbekannte Quest.',
        'csrf'     => 'Deine Sitzung ist abgelaufen. Bitte die Seite neu laden und die Belohnung erneut abholen.',
    ];

    return $messages[$code] ?? 'Belohnung konnte nicht verbucht werden.';
}
