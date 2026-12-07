<?php
/**
 * NEXUS Arcade – Test der Admin-Ledger-Korrektur
 * ============================================================================
 * Prüft gegen die Testdatenbank:
 *   - die rein lesende Diagnose (Statistik und Historie bleiben unverändert),
 *   - die Bestätigungsschranke (ohne --user, ohne oder mit falschem --confirm),
 *   - Variante B (Gegenbuchung, Guthaben bleibt),
 *   - Variante A (Punkte nachbuchen, keine neue Buchung),
 *   - die Ablehnung von Variante A bei negativer Abweichung,
 *   - die erneute Diagnose nach der Korrektur.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/admin-ledger-fix-test.php
 */

declare(strict_types=1);

require __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/admin-ledger-fix-test.php');

$checks = 0;
$failures = 0;
$userIds = [];

function lt_check(string $label, bool $ok, string $detail = ''): void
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

/** Wegwerfkonto mit Statistik und optionaler Ausgangsbuchung. */
function lt_user(string $prefix, int $points = 0, int $history = 462): int
{
    global $userIds;
    $suffix = bin2hex(random_bytes(4));
    $name = $prefix . '_' . $suffix;
    dbq(
        'INSERT INTO users (username, email, password_hash, is_active)
         VALUES (?, ?, ?, 0)',
        [$name, $name . '@example.invalid', 'test']
    );
    $id = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO user_stats (user_id, total_points, points_spent) VALUES (?, ?, 0)',
        [$id, $points]
    );
    if ($history !== 0) {
        dbq(
            'INSERT INTO point_transactions (user_id, delta, reason, game_id, created_at)
             VALUES (?, ?, ?, NULL, NOW())',
            [$id, $history, 'Test: Ledger-Abgleich']
        );
    }
    $userIds[] = $id;
    return $id;
}

/**
 * PHP-Argumente für Kindprozesse: Das -d des Aufrufers wird nicht vererbt.
 * Deshalb am Basis-PHP prüfen, ob pdo_mysql dort geladen ist (wie test-all.php).
 */
function lt_php_args(): string
{
    static $args = null;
    if ($args !== null) return $args;

    $modules = @shell_exec(escapeshellarg(PHP_BINARY) . ' -m');
    $loaded = is_string($modules) && preg_match('/^pdo_mysql$/mi', $modules) === 1;
    return $args = $loaded ? '' : '-d extension=pdo_mysql ';
}

/** Skript als echter CLI-Prozess ausführen (Ausgabe und Exit-Code prüfen). */
function lt_run(array $args): array
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . lt_php_args()
        . escapeshellarg(APP_ROOT . '/scripts/admin-ledger-fix.php');
    foreach ($args as $arg) {
        $cmd .= ' ' . escapeshellarg((string)$arg);
    }

    $output = [];
    $code = 0;
    exec($cmd . ' 2>&1', $output, $code);
    return [(int)$code, implode("\n", (array)$output)];
}

function lt_stats(int $userId): array
{
    $row = db_row(
        'SELECT total_points, points_spent FROM user_stats WHERE user_id = ?',
        [$userId]
    );
    return [
        'points' => (int)($row['total_points'] ?? 0),
        'spent'  => (int)($row['points_spent'] ?? 0),
    ];
}

function lt_history(int $userId): int
{
    return (int)db_val(
        'SELECT COALESCE(SUM(delta), 0) FROM point_transactions WHERE user_id = ?',
        [$userId]
    );
}

function lt_transactions(int $userId): int
{
    return (int)db_val(
        'SELECT COUNT(*) FROM point_transactions WHERE user_id = ?',
        [$userId]
    );
}

try {
    echo "Diagnose (nur lesend)\n";
    $diag = lt_user('alf_diag');
    $before = lt_stats($diag);
    $beforeHistory = lt_history($diag);
    $beforeTx = lt_transactions($diag);

    [$code, $out] = lt_run(['--user=' . $diag]);
    lt_check('Diagnose endet mit Exit 0', $code === 0, 'Exit ' . $code);
    lt_check('Diagnose nennt die Abweichung +462', str_contains($out, 'Abweichung: +462'), $out);
    lt_check('Diagnose zeigt beide Varianten',
        str_contains($out, 'Variante A') && str_contains($out, 'Variante B'), $out);
    lt_check('Diagnose nennt die Bestätigung', str_contains($out, 'KORRIGIEREN'), $out);
    lt_check('Diagnose verändert die Statistik nicht',
        lt_stats($diag) === $before, json_encode(lt_stats($diag)));
    lt_check('Diagnose verändert die Historie nicht',
        lt_history($diag) === $beforeHistory && lt_transactions($diag) === $beforeTx,
        lt_history($diag) . ' / ' . lt_transactions($diag));

    echo "\nBestätigungsschranke\n";
    [$code, $out] = lt_run(['--user=' . $diag, '--variant=writeoff', '--apply']);
    lt_check('Apply ohne --confirm wird abgelehnt', $code === 2, 'Exit ' . $code);
    lt_check('Ablehnung schreibt keine Buchung', lt_transactions($diag) === $beforeTx);

    [$code, $out] = lt_run([
        '--user=' . $diag, '--variant=writeoff', '--apply', '--confirm=FALSCH',
    ]);
    lt_check('Falsche Bestätigung wird abgelehnt', $code === 2, 'Exit ' . $code);
    lt_check('Falsche Bestätigung lässt die Historie unverändert',
        lt_history($diag) === $beforeHistory && lt_transactions($diag) === $beforeTx);

    [$code, $out] = lt_run([
        '--variant=writeoff', '--apply', '--confirm=KORRIGIEREN',
    ]);
    lt_check('Apply ohne ausdrückliche --user-ID wird abgelehnt', $code === 2, 'Exit ' . $code);
    lt_check('Fehlende Konto-ID schreibt keine Buchung',
        lt_history($diag) === $beforeHistory && lt_transactions($diag) === $beforeTx);

    echo "\nVariante B – Gegenbuchung\n";
    $writeoff = lt_user('alf_wo');
    [$code, $out] = lt_run([
        '--user=' . $writeoff, '--variant=writeoff', '--apply', '--confirm=KORRIGIEREN',
    ]);
    lt_check('Variante B endet mit Exit 0', $code === 0, 'Exit ' . $code . "\n" . $out);
    lt_check('Variante B meldet die Korrektur', str_contains($out, 'Korrigiert (Variante B)'), $out);
    lt_check('Variante B lässt total_points und points_spent unverändert',
        lt_stats($writeoff) === ['points' => 0, 'spent' => 0], json_encode(lt_stats($writeoff)));
    lt_check('Variante B bringt die Historie auf 0', lt_history($writeoff) === 0, (string)lt_history($writeoff));
    lt_check('Variante B legt genau eine Gegenbuchung an',
        lt_transactions($writeoff) === 2
        && (int)db_val(
            'SELECT COUNT(*) FROM point_transactions
              WHERE user_id = ? AND delta = -462
                AND reason LIKE "Korrekturbuchung: Ledger-Abgleich %"',
            [$writeoff]
        ) === 1);

    [$code, $out] = lt_run(['--user=' . $writeoff]);
    lt_check('Variante B ist danach ohne Befund', $code === 0
        && str_contains($out, 'stimmen überein'), $out);

    echo "\nVariante A – Punkte nachbuchen\n";
    $credit = lt_user('alf_cr');
    [$code, $out] = lt_run([
        '--user=' . $credit, '--variant=credit', '--apply', '--confirm=KORRIGIEREN',
    ]);
    lt_check('Variante A endet mit Exit 0', $code === 0, 'Exit ' . $code . "\n" . $out);
    lt_check('Variante A meldet die Korrektur', str_contains($out, 'Korrigiert (Variante A)'), $out);
    lt_check('Variante A bucht 462 Punkte nach',
        lt_stats($credit) === ['points' => 462, 'spent' => 0], json_encode(lt_stats($credit)));
    lt_check('Variante A lässt die Historie unverändert', lt_history($credit) === 462);
    lt_check('Variante A legt keine neue Buchung an', lt_transactions($credit) === 1,
        (string)lt_transactions($credit));

    [$code, $out] = lt_run(['--user=' . $credit]);
    lt_check('Variante A ist danach ohne Befund', $code === 0
        && str_contains($out, 'stimmen überein'), $out);

    echo "\nVariante A bei negativer Abweichung\n";
    $negative = lt_user('alf_neg', 462, 0);
    [$code, $out] = lt_run([
        '--user=' . $negative, '--variant=credit', '--apply', '--confirm=KORRIGIEREN',
    ]);
    lt_check('Variante A wird bei Guthaben über der Historie abgelehnt', $code === 1,
        'Exit ' . $code . "\n" . $out);
    lt_check('Abgelehnte Variante A schreibt nichts',
        lt_stats($negative) === ['points' => 462, 'spent' => 0]
            && lt_history($negative) === 0
            && lt_transactions($negative) === 0,
        json_encode(lt_stats($negative)) . ' / ' . lt_history($negative));
} catch (Throwable $e) {
    lt_check('Ledger-Test ohne Ausnahme', false, $e->getMessage());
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
