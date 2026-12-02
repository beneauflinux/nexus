<?php
/**
 * Datenqualität durchzählen (nur lesend)
 * ============================================================================
 * Prüft die Live-Datenbank auf die Folgen von Konten, die ohne Statistik-Zeile
 * entstanden sind (von Hand eingetragen), sowie auf alte Login-Sperren und
 * Fehler im PHP-Log. Das Skript schreibt nichts – es ist auch auf der
 * Live-Installation unbedenklich:
 *
 *   php scripts/data-quality.php
 *
 * Ausgabe: Kennzahlen und bis zu zehn betroffene Datensätze je Befund.
 * Zugangsdaten und Log-Meldungen werden nicht ausgegeben.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

require_once __DIR__ . '/../includes/init.php';

/** Kopfzeile eines Abschnitts. */
function dq_section(string $title): void
{
    echo "\n" . $title . "\n" . str_repeat('-', mb_strlen($title)) . "\n";
}

/** Kennzahl mit Bewertung. */
function dq_line(string $label, $value, bool $ok): void
{
    printf("  %s %-52s %s\n", $ok ? 'ok  ' : '!   ', $label, is_bool($value) ? ($value ? 'ja' : 'nein') : $value);
}

/** Liste von IDs (max. 10) für einen Befund. */
function dq_ids(string $sql, array $params = []): string
{
    $ids = array_map('intval', dbq($sql . ' LIMIT 10', $params)->fetchAll(PDO::FETCH_COLUMN));
    return $ids ? 'IDs: ' . implode(', ', $ids) : 'keine';
}

$pdo = db();
$dbName = defined('DB_NAME') ? DB_NAME : '?';
$dbHost = defined('DB_HOST') ? DB_HOST : '?';

echo "Datenqualität – " . APP_NAME . "\n";
echo 'Datenbank: ' . $dbName . ' auf ' . $dbHost . ' · ' . date('d.m.Y H:i') . "\n";

// ---------------------------------------------------------------- Konten/Stats
dq_section('Konten und Statistik-Zeilen');

$users  = (int)db_val('SELECT COUNT(*) FROM users');
$stats  = (int)db_val('SELECT COUNT(*) FROM user_stats');
$noStat = (int)db_val('SELECT COUNT(*) FROM users u
                        LEFT JOIN user_stats s ON s.user_id = u.id
                       WHERE s.user_id IS NULL');
$orphan = (int)db_val('SELECT COUNT(*) FROM user_stats s
                        LEFT JOIN users u ON u.id = s.user_id
                       WHERE u.id IS NULL');

dq_line('Konten gesamt', $users, true);
dq_line('Statistik-Zeilen gesamt', $stats, true);
dq_line('Konten ohne Statistik-Zeile', $noStat, $noStat === 0);
if ($noStat > 0) {
    echo '       ' . dq_ids('SELECT u.id FROM users u
                               LEFT JOIN user_stats s ON s.user_id = u.id
                              WHERE s.user_id IS NULL ORDER BY u.id') . "\n";
    echo "       Behebung: php scripts/migrate.php (Backfill) oder Login des Kontos.\n";
}
dq_line('Statistik-Zeilen ohne Konto', $orphan, $orphan === 0);

// ------------------------------------------------------------- Ranglisten-Werte
dq_section('Auffällige Ranglisten-Einträge');

$pointsNoGames = (int)db_val('SELECT COUNT(*) FROM user_stats WHERE total_points > 0 AND games_played = 0');
$negative      = (int)db_val('SELECT COUNT(*) FROM user_stats WHERE total_points < 0 OR total_xp < 0 OR level < 1');
$outcomesOver  = (int)db_val('SELECT COUNT(*) FROM user_stats WHERE wins + losses + draws > games_played');

dq_line('Punkte, aber keine gespielte Partie', $pointsNoGames, $pointsNoGames === 0);
if ($pointsNoGames > 0) {
    echo '       ' . dq_ids('SELECT user_id FROM user_stats
                              WHERE total_points > 0 AND games_played = 0 ORDER BY user_id') . "\n";
}
dq_line('Negative Punkte/XP oder Level < 1', $negative, $negative === 0);
dq_line('Siege + Niederlagen + Remis > Partien', $outcomesOver, $outcomesOver === 0);

// Level gegen XP prüfen (Formel aus includes/functions.php).
$levelMismatch = 0;
$mismatchIds   = [];
foreach (dbq('SELECT user_id, total_xp, level FROM user_stats ORDER BY user_id') as $row) {
    [$expected] = level_from_xp((int)$row['total_xp']);
    if ((int)$row['level'] !== (int)$expected) {
        $levelMismatch++;
        if (count($mismatchIds) < 10) $mismatchIds[] = (int)$row['user_id'];
    }
}
dq_line('Level passt nicht zu den XP', $levelMismatch, $levelMismatch === 0);
if ($mismatchIds) echo '       IDs: ' . implode(', ', $mismatchIds) . "\n";

// ------------------------------------------------------------- Login-Sperren
dq_section('Login-Versuche und alte Sperren');

$attempts     = (int)db_val('SELECT COUNT(*) FROM login_attempts');
$olderThanDay = (int)db_val('SELECT COUNT(*) FROM login_attempts
                              WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
$blocked = (int)db_val(
    'SELECT COUNT(*) FROM (
        SELECT ip, username FROM login_attempts
         WHERE attempted_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)
         GROUP BY ip, username
        HAVING COUNT(*) >= ?
     ) AS x',
    [LOGIN_LOCK_MINUTES, LOGIN_MAX_ATTEMPTS]
);

dq_line('Einträge gesamt', $attempts, true);
dq_line('Älter als ein Tag (Cleanup verpasst)', $olderThanDay, $olderThanDay === 0);
dq_line('Aktuell gesperrte IP/Name-Kombinationen', $blocked, $blocked === 0);
if ($blocked > 0) {
    foreach (dbq(
        'SELECT ip, username, COUNT(*) AS n, MAX(attempted_at) AS last
           FROM login_attempts
          WHERE attempted_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)
          GROUP BY ip, username HAVING n >= ?
          ORDER BY n DESC LIMIT 10',
        [LOGIN_LOCK_MINUTES, LOGIN_MAX_ATTEMPTS]
    ) as $row) {
        // IP teilweise maskieren; der Name bleibt zur Zuordnung sichtbar.
        $ip = (string)$row['ip'];
        $dot = strrpos($ip, '.');
        $masked = $dot !== false ? substr($ip, 0, $dot + 1) . 'x' : substr($ip, 0, 4) . '…';
        printf("       %-18s %-24s %2d Versuche, zuletzt %s\n",
            $masked, (string)$row['username'], (int)$row['n'], (string)$row['last']);
    }
}

// ------------------------------------------------------------------ Fehlerlog
dq_section('PHP-Fehlerlog');

$logFile = APP_ROOT . '/storage/logs/php-errors.log';
if (!is_file($logFile)) {
    dq_line('Logdatei vorhanden', 'nein (' . $logFile . ')', false);
} else {
    dq_line('Logdatei', str_replace(APP_ROOT, '.', $logFile), true);
    dq_line('Größe', number_format((int)filesize($logFile), 0, ',', '.') . ' Bytes', true);

    $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    dq_line('Zeilen gesamt', count($lines), true);

    $byDay = [];
    $uncaught = 0;
    $dbErrors = 0;
    foreach ($lines as $line) {
        if (preg_match('/^\[(\d{2})-([A-Za-z]{3})-(\d{4})/', $line, $m)) {
            $day = $m[1] . '.' . $m[2] . '.' . $m[3];
            $byDay[$day] = ($byDay[$day] ?? 0) + 1;
        }
        if (str_contains($line, 'Uncaught')) $uncaught++;
        if (str_contains($line, 'DB-Verbindung fehlgeschlagen')) $dbErrors++;
    }

    dq_line('Uncaught-Fehler', $uncaught, $uncaught === 0);
    dq_line('Fehlgeschlagene DB-Verbindungen', $dbErrors, $dbErrors === 0);
    if ($byDay) {
        echo "       Verteilung nach Tag:\n";
        foreach ($byDay as $day => $count) {
            printf("       %-14s %s\n", $day, $count);
        }
    }
}

echo "\nFertig. Es wurden keine Daten verändert.\n";
