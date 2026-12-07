<?php
/**
 * Datenqualität durchzählen (nur lesend)
 * ============================================================================
 * Prüft die Live-Datenbank auf die Folgen von Konten, die ohne Statistik-Zeile
 * entstanden sind (von Hand eingetragen), sowie auf alte Login-Sperren und
 * Fehler im PHP-Log. Das Skript schreibt keine Datenbankinhalte – es ist auch
 * auf der Live-Installation unbedenklich:
 *
 *   php scripts/data-quality.php                       # Kurzfassung
 *   php scripts/data-quality.php --full                # alle Details
 *   php scripts/data-quality.php --fail-on-findings    # Exit 1 bei Befund
 *
 * Mit --fail-on-findings lässt sich das Skript als geplante Aufgabe nutzen:
 * Plesk (oder cron) meldet dann per E-Mail, wenn eine Prüfung auffällig war.
 * Ohne die Option ist der Exit-Code immer 0.
 *
 * Der vollständige Bericht landet immer in storage/logs/data-quality.txt
 * (im Plesk-Dateimanager zu öffnen). Zugangsdaten und Log-Meldungen selbst
 * werden nicht ausgegeben.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

require_once __DIR__ . '/../includes/init.php';

$full = in_array('--full', $argv ?? [], true);
$failOnFindings = in_array('--fail-on-findings', $argv ?? [], true);

/** Gesammelte Ausgabe: Kopf, Ergebnisse (mit Details) und Volltext. */
$DQ = ['head' => [], 'results' => [], 'lines' => [], 'anomalies' => 0];

function dq_head(string $line): void
{
    $GLOBALS['DQ']['head'][] = $line;
    $GLOBALS['DQ']['lines'][] = $line;
}

function dq_section(string $title): void
{
    $GLOBALS['DQ']['lines'][] = '';
    $GLOBALS['DQ']['lines'][] = $title;
    $GLOBALS['DQ']['lines'][] = str_repeat('-', mb_strlen($title));
}

/** Ein Befund. $details erscheinen in der Kurzfassung nur bei Auffälligkeiten. */
function dq_line(string $label, $value, bool $ok, array $details = []): void
{
    if (!$ok) $GLOBALS['DQ']['anomalies']++;
    $GLOBALS['DQ']['results'][] = ['label' => $label, 'value' => $value, 'ok' => $ok, 'details' => $details];
    $GLOBALS['DQ']['lines'][] = sprintf(
        "  %s %-52s %s\n",
        $ok ? 'ok  ' : '!   ',
        $label,
        is_bool($value) ? ($value ? 'ja' : 'nein') : $value
    );
    foreach ($details as $d) {
        $GLOBALS['DQ']['lines'][] = '       ' . $d . "\n";
    }
}

/** IDs (max. 10) zu einem Befund. */
function dq_ids(string $sql, array $params = []): string
{
    $ids = array_map('intval', dbq($sql . ' LIMIT 10', $params)->fetchAll(PDO::FETCH_COLUMN));
    return $ids ? 'IDs: ' . implode(', ', $ids) : 'keine';
}

$pdo = db();
$dbName = defined('DB_NAME') ? DB_NAME : '?';
$dbHost = defined('DB_HOST') ? DB_HOST : '?';

dq_head('Datenqualität – ' . APP_NAME);
dq_head('Datenbank: ' . $dbName . ' auf ' . $dbHost . ' · ' . date('d.m.Y H:i'));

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
dq_line('Konten ohne Statistik-Zeile', $noStat, $noStat === 0, $noStat > 0 ? [
    dq_ids('SELECT u.id FROM users u
              LEFT JOIN user_stats s ON s.user_id = u.id
             WHERE s.user_id IS NULL ORDER BY u.id'),
    'Behebung: php scripts/migrate.php (Backfill) oder Login des Kontos.',
] : []);
dq_line('Statistik-Zeilen ohne Konto', $orphan, $orphan === 0);

// ------------------------------------------------------------- Ranglisten-Werte
dq_section('Auffällige Ranglisten-Einträge');

$pointsNoGames = (int)db_val('SELECT COUNT(*) FROM user_stats WHERE total_points > 0 AND games_played = 0');
$negative      = (int)db_val('SELECT COUNT(*) FROM user_stats WHERE total_points < 0 OR total_xp < 0 OR level < 1');
$outcomesOver  = (int)db_val('SELECT COUNT(*) FROM user_stats WHERE wins + losses + draws > games_played');

dq_line('Punkte, aber keine gespielte Partie', $pointsNoGames, $pointsNoGames === 0, $pointsNoGames > 0 ? [
    dq_ids('SELECT user_id FROM user_stats
              WHERE total_points > 0 AND games_played = 0 ORDER BY user_id'),
] : []);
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
dq_line('Level passt nicht zu den XP', $levelMismatch, $levelMismatch === 0,
    $mismatchIds ? ['IDs: ' . implode(', ', $mismatchIds)] : []);

// ---------------------------------------------------- Punkte-Historie / Guthaben
// Jede Buchung muss total_points - points_spent um exakt ihren delta-Wert
// verändern. Weicht die Summe der Historie ab, wurde irgendwo direkt an
// user_stats geschrieben (alte Buchungspfade, Admin-Eingriffe, Importe).
dq_section('Punkte-Historie und Guthaben');

$ledgerMismatch = (int)db_val(
    'SELECT COUNT(*) FROM (
        SELECT s.user_id
          FROM user_stats s
          LEFT JOIN point_transactions t ON t.user_id = s.user_id
         GROUP BY s.user_id, s.total_points, s.points_spent
        HAVING COALESCE(SUM(t.delta), 0) <> s.total_points - s.points_spent
     ) AS ledger_mismatch'
);
$ledgerDetails = [];
if ($ledgerMismatch > 0) {
    $rows = dbq(
        'SELECT x.user_id, u.username, x.total_points, x.points_spent, x.history
           FROM (
                SELECT s.user_id, s.total_points, s.points_spent,
                       COALESCE(SUM(t.delta), 0) AS history
                  FROM user_stats s
                  LEFT JOIN point_transactions t ON t.user_id = s.user_id
                 GROUP BY s.user_id, s.total_points, s.points_spent
           ) x
           LEFT JOIN users u ON u.id = x.user_id
          WHERE x.history <> x.total_points - x.points_spent
          ORDER BY ABS(x.history - (x.total_points - x.points_spent)) DESC, x.user_id
          LIMIT 50'
    )->fetchAll();
    foreach ($rows as $row) {
        $history = (int)$row['history'];
        $points  = (int)$row['total_points'];
        $spent   = (int)$row['points_spent'];
        $ledgerDetails[] = sprintf(
            'ID %d %s: Historie %d, total_points %d, points_spent %d, Abweichung %+d',
            (int)$row['user_id'],
            $row['username'] !== null ? (string)$row['username'] : '(ohne Konto)',
            $history,
            $points,
            $spent,
            $history - ($points - $spent)
        );
    }
    if ($ledgerMismatch > count($rows)) {
        $ledgerDetails[] = '… und ' . ($ledgerMismatch - count($rows)) . ' weitere Konten.';
    }
    $ledgerDetails[] = 'Erwartet: SUM(point_transactions.delta) = total_points - points_spent.';
    $ledgerDetails[] = 'Es wurde nichts geändert; eine Korrektur braucht eine bewusste Entscheidung.';
}
dq_line('Konten mit abweichender Punkte-Historie', $ledgerMismatch, $ledgerMismatch === 0, $ledgerDetails);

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
$blockedDetails = [];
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
        $blockedDetails[] = sprintf('%-18s %-24s %2d Versuche, zuletzt %s',
            $masked, (string)$row['username'], (int)$row['n'], (string)$row['last']);
    }
}
dq_line('Aktuell gesperrte IP/Name-Kombinationen', $blocked, $blocked === 0, $blockedDetails);

// ------------------------------------------------------------------ Fehlerlog
dq_section('PHP-Fehlerlog');

$logFile = APP_ROOT . '/storage/logs/php-errors.log';
if (!is_file($logFile)) {
    // Noch keine Fehler geschrieben – kein Befund (frische Installation/CI).
    dq_line('Logdatei', 'noch nicht vorhanden', true);
} else {
    dq_line('Logdatei', str_replace(APP_ROOT, '.', $logFile), true);
    dq_line('Größe', number_format((int)filesize($logFile), 0, ',', '.') . ' Bytes', true);

    // Zeilenweise lesen: Das Log kann deutlich größer als das PHP-Speicherlimit
    // sein (z. B. nach vielen Deprecation-Warnungen). file() würde die komplette
    // Datei in ein Array laden und den Lauf mit einem Fatal Error beenden.
    $handle = @fopen($logFile, 'rb');
    $lines = 0;
    $byDay = [];
    $uncaught = 0;
    $dbErrors = 0;
    if ($handle === false) {
        dq_line('Logdatei lesbar', 'nein', false, ['Die Datei konnte nicht geöffnet werden.']);
    } else {
        while (($line = fgets($handle)) !== false) {
            $lines++;
            $line = rtrim($line, "\r\n");
            if (preg_match('/^\[(\d{2})-([A-Za-z]{3})-(\d{4})/', $line, $m)) {
                $day = $m[1] . '.' . $m[2] . '.' . $m[3];
                $byDay[$day] = ($byDay[$day] ?? 0) + 1;
            }
            if (str_contains($line, 'Uncaught')) $uncaught++;
            if (str_contains($line, 'DB-Verbindung fehlgeschlagen')) $dbErrors++;
        }
        fclose($handle);
        dq_line('Zeilen gesamt', $lines, true);

        dq_line('Uncaught-Fehler', $uncaught, $uncaught === 0);
        dq_line('Fehlgeschlagene DB-Verbindungen', $dbErrors, $dbErrors === 0);

        if ($byDay) {
            $days = [];
            foreach ($byDay as $day => $count) $days[] = $day . ': ' . $count;
            // Neueste Tage zuerst, damit die Kurzfassung nicht an alten Tagen hängt.
            $days = array_reverse($days);
            dq_line('Log-Zeilen je Tag (neueste zuerst)', count($byDay) . ' Tage', true, $days);
        }
    }
}

$GLOBALS['DQ']['lines'][] = '';
$GLOBALS['DQ']['lines'][] = 'Fertig. Es wurden keine Daten verändert.';

// ------------------------------------------------------------------- Ausgabe
$fullText = implode("\n", $GLOBALS['DQ']['lines']) . "\n";

// Vollständigen Bericht immer ablegen (storage/logs ist vom Web gesperrt).
$reportFile = APP_ROOT . '/storage/logs/data-quality.txt';
$written = @file_put_contents($reportFile, $fullText) !== false;

echo implode("\n", $GLOBALS['DQ']['head']) . "\n";

if ($full) {
    echo "\n" . implode("\n", array_slice($GLOBALS['DQ']['lines'], count($GLOBALS['DQ']['head'])));
} else {
    // Kurzfassung: alle Kennzahlen, Details nur bei Auffälligkeiten.
    foreach ($GLOBALS['DQ']['results'] as $r) {
        echo sprintf("  %s %-50s %s\n",
            $r['ok'] ? 'ok  ' : '!   ',
            $r['label'],
            is_bool($r['value']) ? ($r['value'] ? 'ja' : 'nein') : $r['value']);
        if (!$r['ok']) {
            foreach ($r['details'] as $d) {
                echo '       ' . $d . "\n";
            }
        }
    }
    echo "\n";
    echo $written
        ? 'Vollständiger Bericht: ' . str_replace(APP_ROOT, '.', $reportFile) . "\n"
        : "Bericht konnte nicht geschrieben werden (" . $reportFile . ").\n";
    echo "Alle Details auf der Konsole: php scripts/data-quality.php --full\n";
}

$anomalies = (int)$GLOBALS['DQ']['anomalies'];
if ($anomalies === 0) {
    echo "\nKeine Auffälligkeiten.\n";
} elseif ($failOnFindings) {
    exit(1);
}
