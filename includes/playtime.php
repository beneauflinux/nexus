<?php
/**
 * NEXUS Arcade – Spielzeit aus abgeschlossenen Server-Runden.
 * ============================================================================
 * Es werden keine neuen Daten erhoben: Die Zeit stammt aus started_at und
 * finished_at der Spielsitzung, die Punkte aus game_scores.points_earned.
 * Nur abgeschlossene Runden zählen. Sehr lange offene Runden werden pro Runde
 * auf vier Stunden begrenzt, damit ein vergessener Tab die Statistik nicht
 * unbrauchbar macht.
 */

const PLAYTIME_MAX_ROUND_SECONDS = 4 * 3600;

/** Sekunden als lesbare Gesamtzeit formatieren, z. B. „12 Std. 34 Min.“. */
function format_playtime(int $seconds): string
{
    $seconds = max(0, $seconds);
    if ($seconds <= 0) return '0 Min.';
    if ($seconds < 60) return 'unter 1 Min.';

    $minutes = intdiv($seconds, 60);
    if ($minutes < 60) return $minutes . ' Min.';

    $hours = intdiv($minutes, 60);
    $rest  = $minutes % 60;
    return $hours . ' Std.' . ($rest > 0 ? ' ' . $rest . ' Min.' : '');
}

/** Punkte pro Minute mit einer Nachkommastelle; ohne Messwert „–“. */
function format_points_per_minute(?float $value): string
{
    return $value === null ? '–' : number_format($value, 1, ',', '.');
}

/** Punkte pro Minute aus Punkten und Dauer; bei null Sekunden kein Wert. */
function playtime_points_per_minute(int $points, int $seconds): ?float
{
    return $seconds > 0 ? round($points / ($seconds / 60), 1) : null;
}

/**
 * Spielzeit und Rundenpunkte eines Spielers.
 *
 * @return array{
 *   seconds:int,
 *   rounds:int,
 *   points:int,
 *   avg_seconds:int,
 *   points_per_minute:?float,
 *   games:list<array{
 *     game_id:int,
 *     game_key:string,
 *     name:string,
 *     cover_key:string,
 *     seconds:int,
 *     rounds:int,
 *     points:int,
 *     points_per_minute:?float
 *   }>
 * }
 */
function playtime_stats(int $userId): array
{
    $empty = [
        'seconds' => 0,
        'rounds' => 0,
        'points' => 0,
        'avg_seconds' => 0,
        'points_per_minute' => null,
        'games' => [],
    ];
    if ($userId <= 0) return $empty;

    // Eine Zeile pro Spiel. Die Dauer wird direkt in der Datenbank begrenzt,
    // damit auch alte oder ungewöhnlich lange Sitzungen die Summe nicht kippen.
    $sessions = dbq(
        'SELECT s.game_id, g.game_key, g.name, g.cover_key,
                COUNT(*) AS rounds,
                COALESCE(SUM(LEAST(
                    GREATEST(TIMESTAMPDIFF(SECOND, s.started_at, s.finished_at), 0),
                    ' . PLAYTIME_MAX_ROUND_SECONDS . '
                )), 0) AS seconds
           FROM game_sessions s
           JOIN games g ON g.id = s.game_id
          WHERE s.user_id = ?
            AND s.status = "finished"
            AND s.finished_at IS NOT NULL
            AND s.finished_at >= s.started_at
          GROUP BY s.game_id, g.game_key, g.name, g.cover_key',
        [$userId]
    )->fetchAll();

    if (!$sessions) return $empty;

    $pointRows = dbq(
        'SELECT game_id, COALESCE(SUM(points_earned), 0) AS points
           FROM game_scores
          WHERE user_id = ?
          GROUP BY game_id',
        [$userId]
    )->fetchAll();
    $pointsByGame = [];
    foreach ($pointRows as $row) {
        $pointsByGame[(int)$row['game_id']] = (int)$row['points'];
    }

    $games = [];
    $totalSeconds = 0;
    $totalRounds = 0;
    $totalPoints = 0;
    foreach ($sessions as $row) {
        $gameId = (int)$row['game_id'];
        $seconds = max(0, (int)$row['seconds']);
        $rounds = max(0, (int)$row['rounds']);
        $points = $pointsByGame[$gameId] ?? 0;
        $games[] = [
            'game_id' => $gameId,
            'game_key' => (string)$row['game_key'],
            'name' => (string)$row['name'],
            'cover_key' => (string)$row['cover_key'],
            'seconds' => $seconds,
            'rounds' => $rounds,
            'points' => $points,
            'points_per_minute' => playtime_points_per_minute($points, $seconds),
        ];
        $totalSeconds += $seconds;
        $totalRounds += $rounds;
        $totalPoints += $points;
    }

    usort($games, static function (array $a, array $b): int {
        return ($b['seconds'] <=> $a['seconds'])
            ?: strcasecmp($a['name'], $b['name']);
    });

    return [
        'seconds' => $totalSeconds,
        'rounds' => $totalRounds,
        'points' => $totalPoints,
        'avg_seconds' => $totalRounds > 0 ? (int)round($totalSeconds / $totalRounds) : 0,
        // Die Gesamtkennzahl bleibt unter einer Minute bewusst leer.
        'points_per_minute' => $totalSeconds >= 60
            ? playtime_points_per_minute($totalPoints, $totalSeconds)
            : null,
        'games' => array_slice($games, 0, 5),
    ];
}
