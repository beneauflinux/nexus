<?php
/**
 * NEXUS Arcade – Rekordsperre unter zwei parallelen Score-Submissions
 * ============================================================================
 * Startet zwei echte PHP-Kindprozesse, die gleichzeitig dieselbe
 * evaluate_and_award()-Transaktion betreten. Beide spielen dieselbe
 * Block-Blast-Punktzahl (50) gegen denselben vorherigen Bestwert (10).
 *
 * Erwartung: Die Game-Zeile serialisiert die beiden Läufe. Genau einer erhält
 * den persönlichen Rekord (2 → 4 Punkte), der andere sieht den bereits
 * gespeicherten Bestwert und bekommt nur die Basis (2 Punkte). Es darf weder
 * zwei record-Objekte noch eine doppelte Ledger-Gutschrift geben.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/record-concurrency-test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/record-concurrency-test.php');

$checks = 0;
$failures = 0;
$userIds = [];

function rc_check(string $label, bool $ok, string $detail = ''): void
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

function rc_user(): int
{
    global $userIds;
    $suffix = bin2hex(random_bytes(4));
    $name = 'rt_parallel_' . $suffix;
    dbq(
        'INSERT INTO users (username, email, password_hash, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "1990-01-01", NOW(), 1, "user", NOW())',
        [$name, $name . '@example.invalid', password_hash('RecordParallel123!', PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$id]);
    $userIds[] = $id;
    return $id;
}

function rc_state(int $score): array
{
    return [
        'board' => array_fill(0, 8, array_fill(0, 8, 0)),
        'score' => $score,
        'lines' => 1,
        'pieces' => 1,
        'max_clear' => 1,
    ];
}

/** @return array{token:string,id:int} */
function rc_session(int $userId, int $gameId, array $state): array
{
    $token = bin2hex(random_bytes(32));
    dbq(
        'INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
         VALUES (?, ?, "medium", ?, ?, DATE_SUB(NOW(), INTERVAL 10 SECOND), "active")',
        [$userId, $gameId, $token, json_encode($state, JSON_UNESCAPED_UNICODE)]
    );
    return ['token' => $token, 'id' => (int)db()->lastInsertId()];
}

function rc_cleanup(): void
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

/** Eine Pipe nicht blockierend leeren. */
function rc_drain(array $pipes): array
{
    $out = '';
    $err = '';
    foreach ([1, 2] as $fd) {
        if (!isset($pipes[$fd]) || !is_resource($pipes[$fd])) continue;
        $chunk = stream_get_contents($pipes[$fd]);
        if ($fd === 1) $out .= $chunk;
        else $err .= $chunk;
    }
    return [$out, $err];
}

/**
 * Kindprozess bis zum Ende oder Timeout einsammeln.
 * @return array{exit:int,out:string,err:string,timed_out:bool}
 */
function rc_finish($proc, array &$pipes): array
{
    $out = '';
    $err = '';
    $deadline = microtime(true) + 20;
    $timedOut = false;
    $exit = -1;

    while (true) {
        [$chunkOut, $chunkErr] = rc_drain($pipes);
        $out .= $chunkOut;
        $err .= $chunkErr;

        $status = proc_get_status($proc);
        if (!$status['running']) {
            $exit = (int)$status['exitcode'];
            break;
        }
        if (microtime(true) >= $deadline) {
            $timedOut = true;
            @proc_terminate($proc);
            usleep(100000);
            $status = proc_get_status($proc);
            $exit = $status['running'] ? 124 : (int)$status['exitcode'];
            break;
        }
        usleep(10000);
    }

    [$chunkOut, $chunkErr] = rc_drain($pipes);
    $out .= $chunkOut;
    $err .= $chunkErr;
    foreach ($pipes as $pipe) {
        if (is_resource($pipe)) fclose($pipe);
    }
    $closed = proc_close($proc);
    if ($exit < 0 && $closed >= 0) $exit = $closed;
    return ['exit' => $exit, 'out' => trim($out), 'err' => trim($err), 'timed_out' => $timedOut];
}

function rc_json(string $out): ?array
{
    $out = trim($out);
    if ($out === '') return null;
    $start = strpos($out, '{');
    if ($start === false) return null;
    $decoded = json_decode(substr($out, $start), true);
    return is_array($decoded) ? $decoded : null;
}

$gate = sys_get_temp_dir() . '/nexus-record-gate-' . bin2hex(random_bytes(8));
$readyA = $gate . '.A.ready';
$readyB = $gate . '.B.ready';
$proc1 = null;
$proc2 = null;
$lockPdo = null;

register_shutdown_function(static function () use (&$userIds, $gate, $readyA, $readyB): void {
    foreach ([$gate, $readyA, $readyB] as $tmp) {
        if (is_file($tmp)) @unlink($tmp);
    }
    foreach ($userIds as $id) {
        try {
            dbq('DELETE FROM users WHERE id = ?', [$id]);
        } catch (Throwable $e) {
            // Shutdown darf den Testabschluss nicht verdecken.
        }
    }
});

try {
    $gameId = (int)db_val('SELECT id FROM games WHERE game_key = "blockblast"');
    if ($gameId <= 0) {
        throw new RuntimeException('Block-Blast-Spiel fehlt.');
    }

    $userId = rc_user();
    // Beide Läufe sehen anfangs denselben persönlichen Bestwert 10.
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, assisted, created_at)
         VALUES (?, ?, "medium", 10, 0, NOW())',
        [$userId, $gameId]
    );
    $sessionA = rc_session($userId, $gameId, rc_state(50));
    $sessionB = rc_session($userId, $gameId, rc_state(50));
    $csrf = bin2hex(random_bytes(32));
    foreach ([$gate, $readyA, $readyB] as $tmp) {
        if (is_file($tmp)) @unlink($tmp);
    }

    // Die Statistikzeile wird vor dem Gate gesperrt. Der erste Lauf kommt
    // dadurch bis zur Tageslimit-Sperre in cap_reward und bleibt dort hängen;
    // der zweite wartet an der games-Zeile. Ohne die Game-Sperre würden beide
    // bis zur Statistik-Sperre durchkommen und beide einen Rekord berechnen.
    // Es werden keine Trigger- oder PROCESS-Rechte benötigt.
    $lockPdo = db();
    $lockPdo->beginTransaction();
    $lockPdo->prepare('SELECT user_id FROM user_stats WHERE user_id = ? FOR UPDATE')->execute([$userId]);

    $php = PHP_BINARY;
    $phpArgs = [];
    $modules = @shell_exec(escapeshellarg($php) . ' -m');
    $hasPdoMysql = is_string($modules) && preg_match('/^pdo_mysql$/mi', $modules) === 1;
    if (!$hasPdoMysql) $phpArgs = ['-d', 'extension=pdo_mysql'];

    $baseCmd = array_merge([$php], $phpArgs, [__DIR__ . '/record-concurrency-child.php']);
    $cmdA = array_merge($baseCmd, [(string)$userId, $sessionA['token'], $csrf, $gate, $readyA]);
    $cmdB = array_merge($baseCmd, [(string)$userId, $sessionB['token'], $csrf, $gate, $readyB]);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc1 = proc_open($cmdA, $descriptors, $pipesA);
    $proc2 = proc_open($cmdB, $descriptors, $pipesB);
    if (!is_resource($proc1) || !is_resource($proc2)) {
        throw new RuntimeException('Parallele Kindprozesse konnten nicht gestartet werden.');
    }
    foreach ([$pipesA, $pipesB] as $pipes) {
        if (isset($pipes[0]) && is_resource($pipes[0])) fclose($pipes[0]);
        foreach ([1, 2] as $fd) {
            if (isset($pipes[$fd]) && is_resource($pipes[$fd])) stream_set_blocking($pipes[$fd], false);
        }
    }

    // Beide Kinder müssen zuerst ihre Bereitschaft melden. Erst wenn beide
    // initialisiert sind, öffnet das Gate; damit beginnt die eigentliche
    // Transaktion praktisch gleichzeitig.
    $readyDeadline = microtime(true) + 10;
    while (!is_file($readyA) || !is_file($readyB)) {
        if (microtime(true) >= $readyDeadline) break;
        usleep(10000);
    }
    rc_check('Beide Kindprozesse sind startbereit', is_file($readyA) && is_file($readyB));
    file_put_contents($gate, 'go');

    // Nicht auf eine feste Zeit verlassen: Wir warten, bis ein Kindprozess
    // nachweislich an der Statistik-Sperre hängt. Genau einer darf dort warten
    // (cap_reward oder credit_reward); der andere muss noch an der games-Zeile
    // blockiert sein. Bei fehlender Game-Sperre wären es zwei. Die Cap-Abfrage
    // beginnt mit daily_cap_bonus, weil SHOW PROCESSLIST lange Abfragen
    // abschneidet.
    $parentId = (int)db_val('SELECT CONNECTION_ID()');
    $waiters = 0;
    $waitDeadline = microtime(true) + 10;
    do {
        $waiters = 0;
        foreach (db()->query('SHOW PROCESSLIST')->fetchAll() as $thread) {
            if ((int)($thread['Id'] ?? 0) === $parentId) continue;
            $info = (string)($thread['Info'] ?? '');
            if (preg_match('~daily_cap_bonus|FROM\s+user_stats\s+WHERE\s+user_id\s*=\s*\?\s+FOR\s+UPDATE~i', $info) === 1) {
                $waiters++;
            }
        }
        if ($waiters >= 1) break;
        usleep(10000);
    } while (microtime(true) < $waitDeadline);

    rc_check('Genau ein Lauf wartet an der Statistik-Sperre', $waiters === 1,
        'gleichzeitig dort wartende Kindprozesse: ' . $waiters);
    $lockPdo->commit();
    $lockPdo = null;

    $resultA = rc_finish($proc1, $pipesA);
    $resultB = rc_finish($proc2, $pipesB);
    $proc1 = null;
    $proc2 = null;

    rc_check('Beide Kindprozesse enden erfolgreich',
        $resultA['exit'] === 0 && $resultB['exit'] === 0,
        'A=' . $resultA['exit'] . ' ' . $resultA['err'] . ' | B=' . $resultB['exit'] . ' ' . $resultB['err']);
    rc_check('Kein Kindprozess läuft in den Timeout', !$resultA['timed_out'] && !$resultB['timed_out']);

    $responseA = rc_json($resultA['out']);
    $responseB = rc_json($resultB['out']);
    rc_check('Beide Antworten sind gültiges JSON', is_array($responseA) && is_array($responseB),
        'A=' . $resultA['out'] . ' | B=' . $resultB['out']);

    $responses = array_values(array_filter([$responseA, $responseB], 'is_array'));
    rc_check('Beide Wertungen sind ok',
        count($responses) === 2
            && ($responses[0]['ok'] ?? false) === true
            && ($responses[1]['ok'] ?? false) === true);

    $withRecord = array_values(array_filter($responses, static fn(array $r): bool => isset($r['record'])));
    $withPersonal = array_values(array_filter(
        $responses,
        static fn(array $r): bool => ($r['personal_best'] ?? false) === true
    ));
    rc_check('Genau eine Submission erhält personal_best', count($withPersonal) === 1);
    rc_check('Genau eine Submission erhält ein record-Objekt', count($withRecord) === 1);
    rc_check('Der Rekord ist kein Allzeit-Rekord',
        count($withRecord) === 1 && ($withRecord[0]['record']['world'] ?? true) === false);
    rc_check('Der Rekord bleibt bei nominal 4 Punkten',
        count($withRecord) === 1
            && (int)($withRecord[0]['record']['nominal_points'] ?? 0) === 4
            && (int)($withRecord[0]['record']['personal_bonus'] ?? 0) === 2);

    $points = array_map(static fn(array $r): int => (int)($r['points'] ?? 0), $responses);
    sort($points);
    rc_check('Punkte sind einmal Basis (2) und einmal Rekord (4)', $points === [2, 4],
        'erhalten: ' . implode(', ', $points));

    $rows = dbq(
        'SELECT score_value, points_earned, detail FROM game_scores
          WHERE user_id = ? AND game_id = ? AND score_value = 50
          ORDER BY id',
        [$userId, $gameId]
    )->fetchAll();
    $rowPoints = array_map(static fn(array $r): int => (int)$r['points_earned'], $rows);
    sort($rowPoints);
    $rowRecords = array_filter($rows, static function (array $row): bool {
        $detail = json_decode((string)($row['detail'] ?? ''), true);
        return is_array($detail) && isset($detail['record']);
    });
    rc_check('Datenbank speichert beide Läufe mit 50 Score', count($rows) === 2
        && (int)$rows[0]['score_value'] === 50 && (int)$rows[1]['score_value'] === 50);
    rc_check('Datenbank speichert die Punkte einmal 2 und einmal 4', $rowPoints === [2, 4],
        'erhalten: ' . implode(', ', $rowPoints));
    rc_check('Nur ein Spieleintrag trägt detail.record', count($rowRecords) === 1);

    $recordLedger = (int)db_val(
        'SELECT COUNT(*) FROM point_transactions
          WHERE user_id = ? AND game_id = ? AND reason LIKE "%Rekord ×2,00%"',
        [$userId, $gameId]
    );
    rc_check('Nur eine Ledger-Buchung nennt den Rekord-Multiplier', $recordLedger === 1,
        'Buchungen: ' . $recordLedger);

    $active = (int)db_val(
        'SELECT COUNT(*) FROM game_sessions WHERE token IN (?, ?) AND status = "active"',
        [$sessionA['token'], $sessionB['token']]
    );
    rc_check('Beide Sessions sind abgeschlossen', $active === 0, 'noch aktiv: ' . $active);
} catch (Throwable $e) {
    rc_check('Parallelitätstest ohne Ausnahme', false, $e->getMessage());
} finally {
    if ($lockPdo instanceof PDO && $lockPdo->inTransaction()) {
        $lockPdo->rollBack();
    }
    if (is_resource($proc1)) @proc_terminate($proc1);
    if (is_resource($proc2)) @proc_terminate($proc2);
    foreach ([$gate, $readyA, $readyB] as $tmp) {
        if (is_file($tmp)) @unlink($tmp);
    }
    rc_cleanup();
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Parallelitäts-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Parallelitäts-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
