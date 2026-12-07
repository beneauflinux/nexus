<?php
/**
 * Admin-Ledger: Diagnose und vorbereitete Korrektur (nur Kommandozeile)
 * ============================================================================
 * Das Skript liest standardmäßig ausschließlich. Es schreibt erst mit
 * --apply UND der ausdrücklichen Bestätigung --confirm=KORRIGIEREN.
 *
 *   php scripts/admin-ledger-fix.php
 *   php scripts/admin-ledger-fix.php --user=1
 *   php scripts/admin-ledger-fix.php --variant=credit
 *   php scripts/admin-ledger-fix.php --variant=writeoff
 *
 *   # Variante A: fehlende Lebenszeit-Punkte nachbuchen. Nur sinnvoll, wenn
 *   # die Historie höher als der Kontostand ist. Es wird KEINE neue Buchung
 *   # angelegt, weil die Punkte bereits in der Historie stehen.
 *   php scripts/admin-ledger-fix.php --user=1 --variant=credit --apply --confirm=KORRIGIEREN
 *
 *   # Variante B: Historie mit einer Gegenbuchung ausgleichen; total_points
 *   # und points_spent bleiben unverändert. Bei +462 entsteht -462.
 *   php scripts/admin-ledger-fix.php --user=1 --variant=writeoff --apply --confirm=KORRIGIEREN
 *
 * Vor dem Schreiben ein Backup der Tabellen user_stats und point_transactions
 * anlegen. Danach `php scripts/data-quality.php --fail-on-findings` prüfen.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

require_once __DIR__ . '/../includes/init.php';

const ALF_CONFIRM = 'KORRIGIEREN';

function alf_usage(): void
{
    echo <<<TXT
NEXUS Arcade – Admin-Ledger prüfen und korrigieren

  php scripts/admin-ledger-fix.php [--user=1] [--variant=credit|writeoff]
      Nur lesen: Befund, Buchungen und beide Korrekturpläne anzeigen.

  php scripts/admin-ledger-fix.php --user=1 --variant=credit --apply --confirm=KORRIGIEREN
      Variante A: fehlende Punkte in total_points nachbuchen.
      Nur möglich, wenn die Historie höher als der Kontostand ist.

  php scripts/admin-ledger-fix.php --user=1 --variant=writeoff --apply --confirm=KORRIGIEREN
      Variante B: Differenz als Gegenbuchung in point_transactions eintragen,
      total_points und points_spent bleiben unverändert.

  --user=ID       Konto für die Diagnose (Standard: 1); beim Schreiben Pflicht
  --variant=…     credit oder writeoff
  --apply         Schreiben; ohne --user und --confirm=KORRIGIEREN abgelehnt
  --confirm=…     exakt KORRIGIEREN
  --help          diese Hilfe

TXT;
}

function alf_signed(int $value): string
{
    return $value === 0 ? '0' : sprintf('%+d', $value);
}

function alf_state(int $userId): ?array
{
    $user = db_row('SELECT id, username, role FROM users WHERE id = ?', [$userId]);
    if (!$user) return null;

    $hasSpent = db_table_has_column('user_stats', 'points_spent');
    $stats = db_row(
        'SELECT total_points' . ($hasSpent ? ', points_spent' : '') . ' FROM user_stats WHERE user_id = ?',
        [$userId]
    );

    $history = (int)db_val(
        'SELECT COALESCE(SUM(delta), 0) FROM point_transactions WHERE user_id = ?',
        [$userId]
    );
    $transactions = dbq(
        'SELECT id, delta, reason, game_id, created_at
           FROM point_transactions
          WHERE user_id = ?
          ORDER BY id
          LIMIT 50',
        [$userId]
    )->fetchAll();

    $total = $stats ? (int)$stats['total_points'] : null;
    $spent = $stats ? (int)($stats['points_spent'] ?? 0) : null;
    $balance = $stats ? $total - $spent : null;

    return [
        'user'         => $user,
        'has_stats'    => $stats !== null,
        'total_points' => $total,
        'points_spent' => $spent,
        'balance'      => $balance,
        'history'      => $history,
        'diff'         => $stats ? $history - $balance : null,
        'transactions' => $transactions,
    ];
}

function alf_print_state(array $state): void
{
    $user = $state['user'];
    echo "  Konto:        ID " . (int)$user['id'] . ' ' . (string)$user['username']
        . ' (' . (string)($user['role'] ?? 'user') . ")\n";

    if (!$state['has_stats']) {
        echo "  Statistik:    fehlt (keine Zeile in user_stats)\n";
        echo "\nKeine Korrektur möglich – zuerst `php scripts/migrate.php` prüfen.\n";
        return;
    }

    echo '  total_points: ' . nf((int)$state['total_points'])
        . ' · points_spent: ' . nf((int)$state['points_spent'])
        . ' · Guthaben: ' . nf((int)$state['balance']) . "\n";
    echo '  Historie:     ' . nf((int)$state['history'])
        . ' · Abweichung: ' . alf_signed((int)$state['diff']) . "\n";

    if ($state['transactions']) {
        echo "\nBuchungen (älteste zuerst, maximal 50):\n";
        foreach ($state['transactions'] as $tx) {
            echo sprintf(
                "  %8d  %-19s  %+6d  %s%s\n",
                (int)$tx['id'],
                (string)$tx['created_at'],
                (int)$tx['delta'],
                (string)$tx['reason'],
                $tx['game_id'] !== null ? ' [Spiel ' . (int)$tx['game_id'] . ']' : ''
            );
        }
    } else {
        echo "\nKeine Buchungen in point_transactions.\n";
    }
}

function alf_apply(int $userId, string $variant, int $expectedDiff, string $username): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $hasSpent = db_table_has_column('user_stats', 'points_spent');
        $stmt = $pdo->prepare(
            'SELECT total_points' . ($hasSpent ? ', points_spent' : '') . '
               FROM user_stats WHERE user_id = ? FOR UPDATE'
        );
        $stmt->execute([$userId]);
        $stats = $stmt->fetch();
        if (!$stats) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Die Statistikzeile fehlt inzwischen.'];
        }

        $historyStmt = $pdo->prepare('SELECT COALESCE(SUM(delta), 0) FROM point_transactions WHERE user_id = ?');
        $historyStmt->execute([$userId]);
        $beforeHistory = (int)$historyStmt->fetchColumn();
        $beforePoints = (int)$stats['total_points'];
        $beforeSpent = (int)($stats['points_spent'] ?? 0);
        $beforeDiff = $beforeHistory - ($beforePoints - $beforeSpent);

        if ($beforeDiff !== $expectedDiff) {
            $pdo->rollBack();
            return [
                'ok' => false,
                'error' => 'Der Ledger hat sich seit der Diagnose geändert (Abweichung jetzt '
                    . alf_signed($beforeDiff) . ' statt ' . alf_signed($expectedDiff)
                    . '). Es wurde nichts geschrieben.',
            ];
        }

        if ($variant === 'credit') {
            if ($beforeDiff <= 0) {
                $pdo->rollBack();
                return [
                    'ok' => false,
                    'error' => 'Variante credit ist nur bei einer positiven Abweichung möglich '
                        . '(Historie höher als Guthaben).',
                ];
            }
            $pdo->prepare(
                'UPDATE user_stats
                    SET total_points = total_points + ?, updated_at = NOW()
                  WHERE user_id = ?'
            )->execute([$beforeDiff, $userId]);
        } else {
            // Gegenbuchung: Historie wird auf den unveränderten Kontostand gebracht.
            $delta = -$beforeDiff;
            $reason = mb_substr('Korrekturbuchung: Ledger-Abgleich ' . $username, 0, 190, 'UTF-8');
            $pdo->prepare(
                'INSERT INTO point_transactions (user_id, delta, reason, game_id, created_at)
                 VALUES (?, ?, ?, NULL, NOW())'
            )->execute([$userId, $delta, $reason]);
        }

        // Innerhalb der Transaktion prüfen, erst dann festschreiben.
        $after = $pdo->prepare(
            'SELECT total_points' . ($hasSpent ? ', points_spent' : '') . ' FROM user_stats WHERE user_id = ?'
        );
        $after->execute([$userId]);
        $afterStats = $after->fetch();
        $historyStmt->execute([$userId]);
        $afterHistory = (int)$historyStmt->fetchColumn();
        $afterPoints = (int)$afterStats['total_points'];
        $afterSpent = (int)($afterStats['points_spent'] ?? 0);

        if ($afterHistory !== $afterPoints - $afterSpent) {
            $pdo->rollBack();
            return [
                'ok' => false,
                'error' => 'Verifikation fehlgeschlagen (Historie ' . $afterHistory
                    . ' <> ' . ($afterPoints - $afterSpent) . '); Änderung zurückgerollt.',
            ];
        }

        $pdo->commit();
        return [
            'ok' => true,
            'before' => ['points' => $beforePoints, 'spent' => $beforeSpent, 'history' => $beforeHistory],
            'after'  => ['points' => $afterPoints, 'spent' => $afterSpent, 'history' => $afterHistory],
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

// ------------------------------------------------------------------ Optionen
$userId    = 1;
$userGiven = false;
$variant   = null;
$apply     = false;
$confirm   = null;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        alf_usage();
        exit(0);
    }
    if (str_starts_with($arg, '--user=')) {
        $raw = substr($arg, 7);
        if (!ctype_digit($raw) || (int)$raw <= 0) {
            fwrite(STDERR, "Ungültige --user-ID: {$raw}\n");
            exit(2);
        }
        $userId = (int)$raw;
        $userGiven = true;
    } elseif (str_starts_with($arg, '--variant=')) {
        $variant = substr($arg, 10);
        if (!in_array($variant, ['credit', 'writeoff'], true)) {
            fwrite(STDERR, "Unbekannte Variante: {$variant} (erlaubt: credit, writeoff)\n");
            exit(2);
        }
    } elseif ($arg === '--apply') {
        $apply = true;
    } elseif (str_starts_with($arg, '--confirm=')) {
        $confirm = substr($arg, 10);
    } else {
        fwrite(STDERR, "Unbekannte Option: {$arg}\n\n");
        alf_usage();
        exit(2);
    }
}

if ($apply) {
    if (!$userGiven) {
        fwrite(STDERR, "Zum Schreiben bitte das Konto ausdrücklich mit --user=ID angeben.\n"
            . "Es wurde nichts geschrieben.\n");
        exit(2);
    }
    if ($variant === null) {
        fwrite(STDERR, "Zum Schreiben bitte --variant=credit oder --variant=writeoff wählen.\n");
        exit(2);
    }
    if ($confirm !== ALF_CONFIRM) {
        fwrite(STDERR, "Es wurde nichts geschrieben. Ausdrückliche Bestätigung fehlt:\n"
            . "  --apply --confirm=" . ALF_CONFIRM . "\n");
        exit(2);
    }
}

// ------------------------------------------------------------------ Diagnose
$state = alf_state($userId);
if ($state === null) {
    fwrite(STDERR, "Konto mit ID {$userId} nicht gefunden. Es wurde nichts geändert.\n");
    exit(1);
}

echo "NEXUS Arcade – Admin-Ledger\n";
echo '  Datenbank:    ' . DB_NAME . ' @ ' . DB_HOST . "\n";
alf_print_state($state);

if (!$state['has_stats']) {
    exit(1);
}

$diff = (int)$state['diff'];
if ($diff === 0) {
    echo "\nHistorie und Guthaben stimmen überein – keine Korrektur nötig.\n";
    echo "Es wurde nichts geändert.\n";
    exit(0);
}

$user = $state['user'];
$username = (string)$user['username'];
$id = (int)$user['id'];
$history = (int)$state['history'];
$balance = (int)$state['balance'];
$points = (int)$state['total_points'];
$spent = (int)$state['points_spent'];
$reason = 'Korrekturbuchung: Ledger-Abgleich ' . $username;

echo "\nAbweichung: " . alf_signed($diff) . "\n";

$plans = [
    'credit' => [
        'title' => 'Variante A – Punkte nachbuchen',
        'lines' => $diff > 0 ? [
            'Wirkung: total_points ' . nf($points) . ' → ' . nf($points + $diff)
                . '; Guthaben ' . nf($balance) . ' → ' . nf($balance + $diff)
                . '; Historie unverändert (' . nf($history) . ').',
            'SQL: UPDATE user_stats SET total_points = total_points + ' . $diff
                . ', updated_at = NOW() WHERE user_id = ' . $id . ';',
            'Hinweis: Die ' . nf($diff) . ' Punkte stehen bereits in der Historie; '
                . 'deshalb wird KEINE neue Buchung angelegt.',
        ] : [
            'Nicht anwendbar: Das Guthaben (' . nf($balance) . ') liegt über der Historie ('
                . nf($history) . '). Variante B gleicht die Historie aus.',
        ],
        'available' => $diff > 0,
    ],
    'writeoff' => [
        'title' => 'Variante B – Gegenbuchung, Guthaben bleibt',
        'lines' => [
            'Wirkung: Historie ' . nf($history) . ' → ' . nf($balance)
                . '; neuer Eintrag ' . alf_signed(-$diff)
                . '; total_points und points_spent unverändert.',
            'SQL: INSERT INTO point_transactions (user_id, delta, reason, game_id, created_at)'
                . ' VALUES (' . $id . ', ' . (-$diff) . ', ' . "'" . $reason . "'" . ', NULL, NOW());',
        ],
        'available' => true,
    ],
];

foreach ($plans as $key => $plan) {
    if ($variant !== null && $variant !== $key) continue;
    echo "\n" . $plan['title'] . "\n";
    foreach ($plan['lines'] as $line) {
        echo '  ' . $line . "\n";
    }
    if ($plan['available']) {
        echo '  Anwenden: php scripts/admin-ledger-fix.php --user=' . $id
            . ' --variant=' . $key . ' --apply --confirm=' . ALF_CONFIRM . "\n";
    }
}

if (!$apply) {
    echo "\nEs wurde nichts geändert. Vor dem Schreiben Backup von user_stats und\n";
    echo "point_transactions anlegen und die Bestätigung --confirm=" . ALF_CONFIRM . " verwenden.\n";
    exit(0);
}

// ------------------------------------------------------------------ Korrektur
$result = alf_apply($id, (string)$variant, $diff, $username);
if (!$result['ok']) {
    fwrite(STDERR, "\nKorrektur nicht ausgeführt: " . $result['error'] . "\n");
    exit(1);
}

echo "\nKorrigiert (Variante " . ((string)$variant === 'credit' ? 'A' : 'B') . ').' . "\n";
echo '  total_points: ' . nf($result['before']['points']) . ' → ' . nf($result['after']['points']) . "\n";
echo '  points_spent: ' . nf($result['before']['spent']) . ' → ' . nf($result['after']['spent']) . "\n";
echo '  Historie:     ' . nf($result['before']['history']) . ' → ' . nf($result['after']['history']) . "\n";
echo '  Abweichung:   ' . alf_signed($result['before']['history'] - ($result['before']['points'] - $result['before']['spent']))
    . ' → ' . alf_signed($result['after']['history'] - ($result['after']['points'] - $result['after']['spent'])) . "\n";
echo "\nNächster Schritt: php scripts/data-quality.php --fail-on-findings\n";
exit(0);
