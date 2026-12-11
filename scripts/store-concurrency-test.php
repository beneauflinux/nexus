<?php
/**
 * NEXUS Arcade – Set-Kauf unter zwei parallelen Anfragen
 * ============================================================================
 * Startet zwei echte PHP-Kindprozesse, die gleichzeitig dasselbe Kupfer-Set
 * kaufen. Der Elternprozess hält zuerst die users-Zeile des Testkontos
 * gesperrt, damit beide Käufe nachweislich an derselben Sperre warten.
 *
 * Erwartung: Genau ein Kauf gelingt und bucht 1.700 Punkte ab. Der zweite
 * sieht nach dem Warten den vollständigen Set-Besitz und wird ohne weitere
 * Abbuchung abgelehnt. Es darf nur eine Ledger-Buchung und je ein
 * Besitz-/Ausrüstungs-Eintrag pro Teil geben.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/store-concurrency-test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/store-concurrency-test.php');

const STORE_CONCURRENCY_SET = 'set_copper';
const STORE_CONCURRENCY_PRICE = 1700;

$checks = 0;
$failures = 0;
$userId = 0;

function sc_check(string $label, bool $ok, string $detail = ''): void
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

function sc_cleanup(int $userId): void
{
    if ($userId <= 0) return;
    try {
        dbq('DELETE FROM users WHERE id = ?', [$userId]);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n");
    }
}

/** Eine Pipe nicht blockierend leeren. */
function sc_drain(array $pipes): array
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
function sc_finish($proc, array &$pipes): array
{
    $out = '';
    $err = '';
    $deadline = microtime(true) + 20;
    $timedOut = false;
    $exit = -1;

    while (true) {
        [$chunkOut, $chunkErr] = sc_drain($pipes);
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

    [$chunkOut, $chunkErr] = sc_drain($pipes);
    $out .= $chunkOut;
    $err .= $chunkErr;
    foreach ($pipes as $pipe) {
        if (is_resource($pipe)) fclose($pipe);
    }
    $closed = proc_close($proc);
    if ($exit < 0 && $closed >= 0) $exit = $closed;
    return ['exit' => $exit, 'out' => trim($out), 'err' => trim($err), 'timed_out' => $timedOut];
}

function sc_json(string $out): ?array
{
    $out = trim($out);
    if ($out === '') return null;
    $start = strpos($out, '{');
    if ($start === false) return null;
    $decoded = json_decode(substr($out, $start), true);
    return is_array($decoded) ? $decoded : null;
}

$gate = sys_get_temp_dir() . '/nexus-store-gate-' . bin2hex(random_bytes(8));
$readyA = $gate . '.A.ready';
$readyB = $gate . '.B.ready';
$proc1 = null;
$proc2 = null;
$lockPdo = null;

register_shutdown_function(static function () use (&$userId, $gate, $readyA, $readyB): void {
    foreach ([$gate, $readyA, $readyB] as $tmp) {
        if (is_file($tmp)) @unlink($tmp);
    }
    sc_cleanup((int)$userId);
});

try {
    $suffix = bin2hex(random_bytes(6));
    $name = 'sc_parallel_' . $suffix;
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$name, $name . '@example.invalid', password_hash('StoreParallel123!', PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 10000, ?, 30)',
        [$userId, xp_for_level(30)]
    );

    foreach ([$gate, $readyA, $readyB] as $tmp) {
        if (is_file($tmp)) @unlink($tmp);
    }

    // Beide Kinder sollen an derselben users-Zeile warten. Ohne diese Sperre
    // in store_buy_set() würden beide gleichzeitig den Set-Besitz lesen.
    $lockPdo = db();
    $lockPdo->beginTransaction();
    $lockPdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$userId]);

    $php = PHP_BINARY;
    $phpArgs = [];
    $modules = @shell_exec(escapeshellarg($php) . ' -m');
    $hasPdoMysql = is_string($modules) && preg_match('/^pdo_mysql$/mi', $modules) === 1;
    if (!$hasPdoMysql) $phpArgs = ['-d', 'extension=pdo_mysql'];

    $child = __DIR__ . '/store-concurrency-child.php';
    $cmdA = array_merge([$php], $phpArgs, [$child, (string)$userId, STORE_CONCURRENCY_SET, $gate, $readyA]);
    $cmdB = array_merge([$php], $phpArgs, [$child, (string)$userId, STORE_CONCURRENCY_SET, $gate, $readyB]);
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

    $readyDeadline = microtime(true) + 10;
    while (!is_file($readyA) || !is_file($readyB)) {
        if (microtime(true) >= $readyDeadline) break;
        usleep(10000);
    }
    sc_check('Beide Kindprozesse sind startbereit', is_file($readyA) && is_file($readyB));
    file_put_contents($gate, 'go');

    // Beide Käufe müssen jetzt auf die vom Elternprozess gehaltene users-Zeile
    // warten. Genau zwei Wartende belegen, dass beide dieselbe Sperre nehmen.
    $parentId = (int)db_val('SELECT CONNECTION_ID()');
    $waiters = 0;
    $waitDeadline = microtime(true) + 10;
    do {
        $waiters = 0;
        foreach (db()->query('SHOW PROCESSLIST')->fetchAll() as $thread) {
            if ((int)($thread['Id'] ?? 0) === $parentId) continue;
            $info = (string)($thread['Info'] ?? '');
            if (preg_match('~FROM\s+users\s+WHERE\s+id\s*=\s*\?\s+FOR\s+UPDATE~i', $info) === 1) {
                $waiters++;
            }
        }
        if ($waiters >= 2) break;
        usleep(10000);
    } while (microtime(true) < $waitDeadline);

    sc_check('Beide Set-Käufe warten auf dieselbe Nutzersperre', $waiters === 2,
        'gleichzeitig dort wartende Kindprozesse: ' . $waiters);
    $lockPdo->commit();
    $lockPdo = null;

    $resultA = sc_finish($proc1, $pipesA);
    $resultB = sc_finish($proc2, $pipesB);
    $proc1 = null;
    $proc2 = null;

    sc_check('Beide Kindprozesse enden erfolgreich',
        $resultA['exit'] === 0 && $resultB['exit'] === 0,
        'A=' . $resultA['exit'] . ' ' . $resultA['err'] . ' | B=' . $resultB['exit'] . ' ' . $resultB['err']);
    sc_check('Kein Kindprozess läuft in den Timeout', !$resultA['timed_out'] && !$resultB['timed_out']);

    $responseA = sc_json($resultA['out']);
    $responseB = sc_json($resultB['out']);
    sc_check('Beide Antworten sind gültiges JSON', is_array($responseA) && is_array($responseB),
        'A=' . $resultA['out'] . ' | B=' . $resultB['out']);

    $responses = array_values(array_filter([$responseA, $responseB], 'is_array'));
    $wins = array_values(array_filter($responses, static fn(array $r): bool => !empty($r['ok'])));
    $losses = array_values(array_filter($responses, static fn(array $r): bool => empty($r['ok'])));
    sc_check('Genau ein Set-Kauf ist erfolgreich', count($wins) === 1 && count($losses) === 1,
        'Erfolge: ' . count($wins) . ', Ablehnungen: ' . count($losses));
    sc_check('Der zweite Kauf meldet vollständigen Set-Besitz',
        count($losses) === 1 && str_contains((string)($losses[0]['error'] ?? ''), 'alle Teile'),
        (string)($losses[0]['error'] ?? 'keine Ablehnung'));
    sc_check('Der erfolgreiche Kauf berechnet den Setpreis',
        count($wins) === 1
            && (int)($wins[0]['price'] ?? 0) === STORE_CONCURRENCY_PRICE
            && (int)($wins[0]['saved'] ?? 0) === 350);

    sc_check('Der Setpreis wird genau einmal abgebucht',
        (int)db_val('SELECT points_spent FROM user_stats WHERE user_id = ?', [$userId]) === STORE_CONCURRENCY_PRICE
        && (int)db_val('SELECT total_points - points_spent FROM user_stats WHERE user_id = ?', [$userId]) === 8300);

    $ledger = dbq(
        'SELECT delta, reason FROM point_transactions WHERE user_id = ? ORDER BY id',
        [$userId]
    )->fetchAll();
    sc_check('Genau eine Set-Buchung in der Punkte-Historie', count($ledger) === 1
        && (int)$ledger[0]['delta'] === -STORE_CONCURRENCY_PRICE
        && (string)$ledger[0]['reason'] === 'Shop: Set: Kupfer-Set',
        'Buchungen: ' . count($ledger));
    sc_check('Ausgaben entsprechen den negativen Buchungen',
        (int)db_val(
            'SELECT COALESCE(-SUM(delta), 0) FROM point_transactions WHERE user_id = ? AND delta < 0',
            [$userId]
        ) === (int)db_val('SELECT points_spent FROM user_stats WHERE user_id = ?', [$userId]));

    $partKeys = ['avatar_copper', 'frame_copper', 'theme_copper', 'effect_copper'];
    $ownedCount = (int)db_val(
        'SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key IN (?, ?, ?, ?)',
        array_merge([$userId], $partKeys)
    );
    sc_check('Alle vier Set-Teile sind genau einmal freigeschaltet',
        $ownedCount === 4
        && (int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ?', [$userId]) === 4);

    $equip = dbq(
        'SELECT slot, item_key FROM user_cosmetic_equipment WHERE user_id = ? ORDER BY slot',
        [$userId]
    )->fetchAll();
    $equipMap = [];
    foreach ($equip as $row) {
        $equipMap[(string)$row['slot']] = (string)$row['item_key'];
    }
    sc_check('Alle vier Slots sind einmal ausgerüstet',
        $equipMap === [
            'avatar_color' => 'avatar_copper',
            'avatar_frame' => 'frame_copper',
            'name_effect'  => 'effect_copper',
            'profile_theme'=> 'theme_copper',
        ],
        json_encode($equipMap, JSON_UNESCAPED_UNICODE) ?: '');
    sc_check('Avatar-Farbe des Sets ist aktiv',
        (string)db_val('SELECT avatar FROM users WHERE id = ?', [$userId]) === 'c7');
} catch (Throwable $e) {
    sc_check('Parallelitätstest ohne Ausnahme', false, $e->getMessage());
} finally {
    if ($lockPdo instanceof PDO && $lockPdo->inTransaction()) {
        $lockPdo->rollBack();
    }
    if (is_resource($proc1)) @proc_terminate($proc1);
    if (is_resource($proc2)) @proc_terminate($proc2);
    foreach ([$gate, $readyA, $readyB] as $tmp) {
        if (is_file($tmp)) @unlink($tmp);
    }
    sc_cleanup($userId);
    $userId = 0;
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Parallelitäts-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Parallelitäts-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
