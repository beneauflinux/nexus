<?php
/**
 * Quests: ein festes Login-Geschenk, drei rotierende Tagesziele und vier
 * rotierende Wochenziele.
 * ============================================================================
 * Der Fortschritt wird aus den vorhandenen Daten berechnet (game_scores,
 * daily_attempts) – kein Zähler, der bei alten Partien nachgezogen werden
 * müsste. Belohnungen werden einmal pro Zeitraum in user_quest_claims
 * verbucht (Primärschlüssel user_id + quest_key + period_start).
 *
 * Die Rotation ist global und deterministisch: derselbe Tag bzw. dieselbe
 * Woche liefert für alle Nutzer dasselbe Set. Die Auswahl entsteht aus einem
 * SHA-256-Hash des Zeitraums und des Quest-Schlüssels.
 */

declare(strict_types=1);

/**
 * Alle Quest-Definitionen.
 *
 * `fixed` kennzeichnet Ziele, die immer aktiv sind. `metric` bestimmt, woraus
 * der Fortschritt kommt.
 *
 * @return array<int, array{key:string, scope:string, icon:string, title:string,
 *                          desc:string, metric:string, target:int, points:int,
 *                          xp:int, fixed?:bool}>
 */
function quest_definitions(): array
{
    return [
        // ------------------------------------------------- Feste Tagesziele
        [
            'key'    => 'd_login',
            'scope'  => 'daily',
            'icon'   => '🎁',
            'title'  => 'Tägliches Geschenk',
            'desc'   => 'Logge dich ein und hol dir deine Tagesbelohnung.',
            'metric' => 'login',
            'target' => 1,
            'points' => 10,
            'xp'     => 15,
            'fixed'  => true,
        ],
        // ---------------------------------------------------- Tagespool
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
            'key'    => 'd_win',
            'scope'  => 'daily',
            'icon'   => '🏆',
            'title'  => 'Ein Sieg',
            'desc'   => 'Gewinne heute 1 Partie.',
            'metric' => 'wins',
            'target' => 1,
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
        [
            'key'    => 'd_mix3',
            'scope'  => 'daily',
            'icon'   => '🎲',
            'title'  => 'Drei Spiele',
            'desc'   => 'Spiele heute 3 verschiedene Spiele.',
            'metric' => 'distinct_games',
            'target' => 3,
            'points' => 30,
            'xp'     => 40,
        ],
        [
            'key'    => 'd_wins3',
            'scope'  => 'daily',
            'icon'   => '🏆',
            'title'  => 'Drei Siege',
            'desc'   => 'Gewinne heute 3 Partien.',
            'metric' => 'wins',
            'target' => 3,
            'points' => 35,
            'xp'     => 50,
        ],
        [
            'key'    => 'd_points',
            'scope'  => 'daily',
            'icon'   => '⭐',
            'title'  => 'Punkte sammeln',
            'desc'   => 'Sammle heute 60 Punkte in Spielen.',
            'metric' => 'points_earned',
            'target' => 60,
            'points' => 30,
            'xp'     => 45,
        ],
        [
            'key'    => 'd_tile128',
            'scope'  => 'daily',
            'icon'   => '🔢',
            'title'  => '128-Kachel',
            'desc'   => 'Erreiche heute in 2048 die Kachel 128.',
            'metric' => 'tile_2048',
            'target' => 128,
            'points' => 25,
            'xp'     => 35,
        ],
        [
            'key'    => 'd_minesweeper_win',
            'scope'  => 'daily',
            'icon'   => '💣',
            'title'  => 'Minenräumer',
            'desc'   => 'Gewinne heute 1 Runde Minesweeper.',
            'metric' => 'minesweeper_wins',
            'target' => 1,
            'points' => 30,
            'xp'     => 40,
        ],
        [
            'key'    => 'd_minesweeper_rounds',
            'scope'  => 'daily',
            'icon'   => '🧹',
            'title'  => 'Feldarbeit',
            'desc'   => 'Spiele heute 2 Runden Minesweeper.',
            'metric' => 'minesweeper_rounds',
            'target' => 2,
            'points' => 25,
            'xp'     => 35,
        ],
        // --------------------------------------------------- Wochenpool
        [
            'key'    => 'w_rounds',
            'scope'  => 'weekly',
            'icon'   => '🔁',
            'title'  => 'Zehn Runden',
            'desc'   => 'Spiele diese Woche 10 Runden.',
            'metric' => 'games',
            'target' => 10,
            'points' => 70,
            'xp'     => 100,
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
            'key'    => 'w_wins',
            'scope'  => 'weekly',
            'icon'   => '🥇',
            'title'  => 'Fünf Siege',
            'desc'   => 'Gewinne diese Woche 5 Partien.',
            'metric' => 'wins',
            'target' => 5,
            'points' => 90,
            'xp'     => 130,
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
        [
            'key'    => 'w_points',
            'scope'  => 'weekly',
            'icon'   => '⭐',
            'title'  => 'Punktejäger',
            'desc'   => 'Sammle diese Woche 150 Punkte in Spielen.',
            'metric' => 'points_earned',
            'target' => 150,
            'points' => 80,
            'xp'     => 120,
        ],
        [
            'key'    => 'w_rounds25',
            'scope'  => 'weekly',
            'icon'   => '🔁',
            'title'  => '25 Runden',
            'desc'   => 'Spiele diese Woche 25 Runden.',
            'metric' => 'games',
            'target' => 25,
            'points' => 100,
            'xp'     => 140,
        ],
        [
            'key'    => 'w_mix6',
            'scope'  => 'weekly',
            'icon'   => '🧭',
            'title'  => 'Sechs Spiele',
            'desc'   => 'Spiele diese Woche 6 verschiedene Spiele.',
            'metric' => 'distinct_games',
            'target' => 6,
            'points' => 90,
            'xp'     => 130,
        ],
        [
            'key'    => 'w_wins10',
            'scope'  => 'weekly',
            'icon'   => '🥇',
            'title'  => 'Zehn Siege',
            'desc'   => 'Gewinne diese Woche 10 Partien.',
            'metric' => 'wins',
            'target' => 10,
            'points' => 110,
            'xp'     => 150,
        ],
        [
            'key'    => 'w_points400',
            'scope'  => 'weekly',
            'icon'   => '⭐',
            'title'  => 'Punkteprofi',
            'desc'   => 'Sammle diese Woche 400 Punkte in Spielen.',
            'metric' => 'points_earned',
            'target' => 400,
            'points' => 100,
            'xp'     => 140,
        ],
        [
            'key'    => 'w_tile512',
            'scope'  => 'weekly',
            'icon'   => '🔢',
            'title'  => '512-Kachel',
            'desc'   => 'Erreiche diese Woche in 2048 die Kachel 512.',
            'metric' => 'tile_2048',
            'target' => 512,
            'points' => 110,
            'xp'     => 150,
        ],
        [
            'key'    => 'w_minesweeper_wins',
            'scope'  => 'weekly',
            'icon'   => '💣',
            'title'  => 'Minen-Serie',
            'desc'   => 'Gewinne diese Woche 3 Runden Minesweeper.',
            'metric' => 'minesweeper_wins',
            'target' => 3,
            'points' => 80,
            'xp'     => 110,
        ],
        [
            'key'    => 'w_minesweeper_hard',
            'scope'  => 'weekly',
            'icon'   => '👹',
            'title'  => 'Boss-Minen',
            'desc'   => 'Gewinne diese Woche 1 Runde Minesweeper auf Schwer oder Boss.',
            'metric' => 'minesweeper_hard_wins',
            'target' => 1,
            'points' => 100,
            'xp'     => 140,
        ],
    ];
}

/** Eine Definition per Schlüssel (auch für nicht mehr aktive Alt-Claims). */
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
 *
 * `$reference` ist für Tests gedacht; im normalen Betrieb bleibt es leer und
 * die aktuelle Serverzeit (Europe/Berlin) wird verwendet.
 */
function quest_period_start(string $scope, ?string $reference = null): string
{
    $raw = $reference !== null && trim($reference) !== ''
        ? substr(trim($reference), 0, 10)
        : date('Y-m-d');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
    if (!$date) {
        $date = new DateTimeImmutable('today');
    }
    if ($scope === 'weekly') {
        $date = $date->modify('monday this week');
    }
    return $date->format('Y-m-d');
}

/** Ende des laufenden Zeitraums als Unix-Zeit (für den Countdown). */
function quest_period_ends(string $scope, ?string $reference = null): int
{
    $start = new DateTimeImmutable(quest_period_start($scope, $reference) . ' 00:00:00');
    return $start->modify($scope === 'weekly' ? '+7 days' : '+1 day')->getTimestamp();
}

/**
 * Aktive Ziele eines Zeitraums.
 *
 * Feste Ziele kommen zuerst. Aus dem Pool werden täglich 3 und wöchentlich 4
 * Ziele nach einem stabilen Hash ausgewählt, höchstens eines pro Metrik, damit
 * sich Ziele nicht doppeln (z. B. „Fünf Siege“ und „Zehn Siege“). Die Ausgabe
 * bleibt in der
 * Reihenfolge der Definitionen, damit die Karten nicht innerhalb des
 * Zeitraums springen.
 *
 * @return array<int, array>
 */
function quest_active_definitions(?string $scope = null, ?string $reference = null): array
{
    $scopes = $scope === null ? ['daily', 'weekly'] : [$scope];
    $out = [];

    foreach ($scopes as $currentScope) {
        if ($currentScope !== 'daily' && $currentScope !== 'weekly') {
            continue;
        }

        $defs = array_values(array_filter(
            quest_definitions(),
            static fn(array $def): bool => $def['scope'] === $currentScope
        ));
        $period = quest_period_start($currentScope, $reference);

        $pool = array_values(array_filter(
            $defs,
            static fn(array $def): bool => empty($def['fixed'])
        ));

        usort($pool, static function (array $a, array $b) use ($period): int {
            $hashA = hash('sha256', $period . '|' . $a['key']);
            $hashB = hash('sha256', $period . '|' . $b['key']);
            return $hashA <=> $hashB ?: strcmp($a['key'], $b['key']);
        });

        $needed = $currentScope === 'weekly' ? 4 : 3;
        $selected = [];
        $usedMetrics = [];
        foreach ($pool as $def) {
            if (isset($usedMetrics[$def['metric']])) {
                continue;
            }
            $selected[] = $def;
            $usedMetrics[$def['metric']] = true;
            if (count($selected) >= $needed) {
                break;
            }
        }
        $selectedKeys = array_fill_keys(array_column($selected, 'key'), true);

        foreach ($defs as $def) {
            if (!empty($def['fixed'])) {
                $out[] = $def;
            }
        }
        foreach ($defs as $def) {
            if (empty($def['fixed']) && isset($selectedKeys[$def['key']])) {
                $out[] = $def;
            }
        }
    }

    return $out;
}

/** Ein aktives Ziel per Schlüssel; null, wenn es in diesem Zeitraum ruht. */
function quest_active_definition(string $key, ?string $reference = null): ?array
{
    $def = quest_definition($key);
    if ($def === null) {
        return null;
    }
    foreach (quest_active_definitions((string)$def['scope'], $reference) as $active) {
        if ($active['key'] === $key) {
            return $active;
        }
    }
    return null;
}

/** Fortschritt eines Ziels aus den vorhandenen Daten. */
function quest_progress_value(int $userId, array $def, ?string $reference = null): int
{
    $since = quest_period_start((string)$def['scope'], $reference);
    $sinceAt = $since . ' 00:00:00';

    switch ($def['metric']) {
        case 'login':
            return 1;

        case 'games':
            return (int)db_val(
                'SELECT COUNT(*) FROM game_scores WHERE user_id = ? AND created_at >= ?',
                [$userId, $sinceAt]
            );

        case 'wins':
            return (int)db_val(
                'SELECT COUNT(*) FROM game_scores WHERE user_id = ? AND won = 1 AND created_at >= ?',
                [$userId, $sinceAt]
            );

        case 'distinct_games':
            return (int)db_val(
                'SELECT COUNT(DISTINCT game_id) FROM game_scores WHERE user_id = ? AND created_at >= ?',
                [$userId, $sinceAt]
            );

        case 'points_earned':
            return (int)db_val(
                'SELECT COALESCE(SUM(points_earned), 0) FROM game_scores
                  WHERE user_id = ? AND created_at >= ?',
                [$userId, $sinceAt]
            );

        case 'tile_2048':
            return (int)db_val(
                'SELECT COALESCE(MAX(gs.aux_value), 0)
                   FROM game_scores gs JOIN games g ON g.id = gs.game_id
                  WHERE gs.user_id = ? AND g.game_key = ? AND gs.created_at >= ?',
                [$userId, 'g2048', $sinceAt]
            );

        case 'minesweeper_rounds':
            return (int)db_val(
                'SELECT COUNT(*) FROM game_scores gs JOIN games g ON g.id = gs.game_id
                  WHERE gs.user_id = ? AND g.game_key = "minesweeper" AND gs.created_at >= ?',
                [$userId, $sinceAt]
            );

        case 'minesweeper_wins':
            return (int)db_val(
                'SELECT COUNT(*) FROM game_scores gs JOIN games g ON g.id = gs.game_id
                  WHERE gs.user_id = ? AND g.game_key = "minesweeper" AND gs.won = 1 AND gs.created_at >= ?',
                [$userId, $sinceAt]
            );

        case 'minesweeper_hard_wins':
            return (int)db_val(
                'SELECT COUNT(*) FROM game_scores gs JOIN games g ON g.id = gs.game_id
                  WHERE gs.user_id = ? AND g.game_key = "minesweeper" AND gs.won = 1
                    AND gs.difficulty IN ("hard", "boss") AND gs.created_at >= ?',
                [$userId, $sinceAt]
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
 * Alle aktiven Quests mit Fortschritt, Zustand und Abhol-Status für die Anzeige.
 *
 * @return array{daily: array<int, array>, weekly: array<int, array>, daily_done:int,
 *               weekly_done:int, day_ends_in:int, week_ends_in:int}
 */
function quest_overview(int $userId, ?string $reference = null): array
{
    $claims = [];
    foreach (dbq('SELECT quest_key, period_start FROM user_quest_claims WHERE user_id = ?', [$userId]) as $row) {
        $claims[$row['quest_key'] . '|' . $row['period_start']] = true;
    }

    $out = [
        'daily' => [],
        'weekly' => [],
        'daily_done' => 0,
        'weekly_done' => 0,
        'day_ends_in' => max(0, quest_period_ends('daily', $reference) - time()),
        'week_ends_in' => max(0, quest_period_ends('weekly', $reference) - time()),
    ];

    foreach (quest_active_definitions(null, $reference) as $def) {
        $period   = quest_period_start($def['scope'], $reference);
        $progress = min($def['target'], quest_progress_value($userId, $def, $reference));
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
function quest_nav_summary(int $userId, ?string $reference = null): array
{
    $period = quest_period_start('daily', $reference);
    $cacheKey = $userId . '|' . $period;
    static $cache = [];
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $claimed = [];
    foreach (dbq('SELECT quest_key FROM user_quest_claims WHERE user_id = ? AND period_start = ?', [$userId, $period]) as $row) {
        $claimed[$row['quest_key']] = true;
    }

    $done = 0;
    $total = 0;
    foreach (quest_active_definitions('daily', $reference) as $def) {
        $total++;
        if (isset($claimed[$def['key']]) || quest_progress_value($userId, $def, $reference) >= $def['target']) {
            $done++;
        }
    }

    return $cache[$cacheKey] = ['done' => $done, 'total' => $total];
}

/**
 * Belohnung abholen (idempotent pro Zeitraum).
 *
 * Es können nur Ziele abgeholt werden, die im aktuellen Zeitraum aktiv sind.
 *
 * @return array{ok:bool, error?:string, code?:string, already?:bool, points?:int, xp?:int,
 *               level?:int, level_up?:bool}
 */
function quest_claim(int $userId, string $key): array
{
    $def = quest_active_definition($key);
    if (!$def) {
        return quest_definition($key) !== null
            ? ['ok' => false, 'code' => 'inactive', 'error' => 'Dieses Ziel ist gerade nicht aktiv.']
            : ['ok' => false, 'code' => 'unknown', 'error' => 'Unbekannte Quest.'];
    }

    $period = quest_period_start((string)$def['scope']);
    if (quest_progress_value($userId, $def) < $def['target']) {
        return ['ok' => false, 'code' => 'progress', 'error' => 'Ziel noch nicht erreicht.'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $reward = [
            'points' => (int)$def['points'],
            'xp'     => (int)$def['xp'],
        ];
        $ins = dbq(
            'INSERT IGNORE INTO user_quest_claims (user_id, quest_key, period_start, points_awarded, xp_awarded)
             VALUES (?, ?, ?, ?, ?)',
            [$userId, $key, $period, $reward['points'], $reward['xp']]
        );
        if ($ins->rowCount() === 0) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'already', 'already' => true, 'error' => 'Belohnung wurde bereits abgeholt.'];
        }

        // Punkte, XP und Level über denselben Ledger-Helper wie Runden,
        // 1v1 und Achievements. Eine Quest hängt an keinem einzelnen Spiel,
        // deshalb geht game_id als NULL in die Historie.
        $credit = credit_reward(
            $pdo,
            $userId,
            null,
            $reward['points'],
            $reward['xp'],
            'Quest: ' . $def['title']
        );

        // Punkte und Level aus der Belohnung können Erfolge freischalten
        // (z. B. 1.000 Punkte). Sonst bliebe ein Ziel mit 100 % gesperrt.
        check_achievements($pdo, $userId);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return [
        'ok'       => true,
        'points'   => $credit['points'],
        'xp'       => $credit['xp'],
        'level'    => $credit['new_level'],
        'level_up' => $credit['level_up'],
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
        'inactive' => 'Dieses Ziel ist gerade nicht aktiv.',
        'unknown'  => 'Unbekannte Quest.',
        'csrf'     => 'Deine Sitzung ist abgelaufen. Bitte die Seite neu laden und die Belohnung erneut abholen.',
    ];

    return $messages[$code] ?? 'Belohnung konnte nicht verbucht werden.';
}
