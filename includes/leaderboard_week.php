<?php
/**
 * 7-Tage-Punkterangliste
 * ============================================================================
 * Gemeinsame Abfragen für leaderboard.php und profile.php.
 *
 * Grundlage ist der Punkte-Ledger (point_transactions), also dieselben Daten
 * wie user_stats.total_points. Gezählt werden nur die letzten sieben Tage
 * (rollierend, kein Wochenreset) und nur Gutschriften. Käufe senken den
 * Wochenwert nicht.
 */

/** SQL-Bedingung für das rollende 7-Tage-Fenster der Punkterangliste. */
function lb_week_window_sql(): string
{
    return 'created_at >= (NOW() - INTERVAL 7 DAY)';
}

/**
 * Punkte der letzten sieben Tage je Spieler aus dem Punkte-Ledger.
 *
 * Grundlage ist derselbe Ledger wie user_stats.total_points: Spielrunden,
 * Daily, 1v1, Quests und Erfolge. Käufe (negative Buchungen) senken den
 * Wochenwert nicht.
 *
 * @return list<array<string,mixed>>
 */
function lb_week_rows(): array
{
    // Bewusst ohne games_played-Filter: Auch Quest- und Erfolgs-Punkte zählen,
    // damit neue Spieler sofort in der Wochenwertung auftauchen können.
    return dbq(
        'SELECT u.id, u.username, u.avatar,
                COALESCE(s.level, 1) AS level,
                SUM(t.delta) AS week_points
           FROM point_transactions t
           JOIN users u ON u.id = t.user_id
      LEFT JOIN user_stats s ON s.user_id = u.id
          WHERE t.delta > 0
            AND u.is_active = 1
            AND t.' . lb_week_window_sql() . '
          GROUP BY u.id, u.username, u.avatar, s.level
          ORDER BY week_points DESC, u.username
          LIMIT 100'
    )->fetchAll();
}

/**
 * Wochenpunkte und Platz eines Spielers.
 *
 * @return array{points:int,rank:int}|null null = keine Punkte in den letzten 7 Tagen
 */
function lb_week_own(int $userId): ?array
{
    $name = db_val('SELECT username FROM users WHERE id = ? AND is_active = 1', [$userId]);
    if ($name === null) return null;

    $points = (int)db_val(
        'SELECT COALESCE(SUM(t.delta), 0)
           FROM point_transactions t
          WHERE t.user_id = ? AND t.delta > 0
            AND t.' . lb_week_window_sql(),
        [$userId]
    );
    if ($points <= 0) return null;

    // Gleiche Reihenfolge wie die Rangliste: Punkte absteigend, bei
    // Gleichstand der Name. So zeigt das Profil denselben Platz wie die
    // Tabellenzeile auf leaderboard.php?board=week.
    $better = (int)db_val(
        'SELECT COUNT(*) FROM (
            SELECT u.username, SUM(t.delta) AS pts
              FROM point_transactions t
              JOIN users u ON u.id = t.user_id
             WHERE t.delta > 0 AND u.is_active = 1
               AND t.' . lb_week_window_sql() . '
             GROUP BY u.id, u.username
         ) w
         WHERE w.pts > ? OR (w.pts = ? AND w.username < ?)',
        [$points, $points, (string)$name]
    );
    return ['points' => $points, 'rank' => $better + 1];
}
