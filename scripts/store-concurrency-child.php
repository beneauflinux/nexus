<?php
/**
 * Kindprozess für scripts/store-concurrency-test.php.
 *
 * Wartet auf das Start-Gate und kauft dann genau ein Set für den vorgegebenen
 * Testnutzer. Der Elternprozess startet zwei dieser Prozesse gleichzeitig;
 * dadurch treffen beide Set-Käufe ohne künstliche Serialisierung auf dieselbe
 * users-Zeile.
 *
 * Aufruf (intern):
 *   php scripts/store-concurrency-child.php USER_ID SET_KEY GATE_FILE READY_FILE
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/store-concurrency-child.php');

$userId = (int)($argv[1] ?? 0);
$setKey = (string)($argv[2] ?? '');
$gate = (string)($argv[3] ?? '');
$ready = (string)($argv[4] ?? '');

if ($userId <= 0 || $setKey === '' || $gate === '' || $ready === '') {
    fwrite(STDERR, "Ungültige Kindprozess-Argumente.\n");
    exit(2);
}

$user = db_row('SELECT * FROM users WHERE id = ?', [$userId]);
if (!$user) {
    fwrite(STDERR, "Testnutzer fehlt: {$userId}\n");
    exit(2);
}

// Beide Prozesse müssen initialisiert sein, bevor der Elternprozess das Gate
// öffnet. So betreten beide die Transaktion praktisch gleichzeitig.
file_put_contents($ready, 'ready');

$deadline = microtime(true) + 10;
while (!is_file($gate)) {
    if (microtime(true) >= $deadline) {
        fwrite(STDERR, "Start-Gate wurde nicht geöffnet.\n");
        exit(3);
    }
    usleep(1000);
}

try {
    $result = store_buy_set($user, $setKey);
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    fwrite(STDERR, 'Kindprozess-Fehler: ' . $e->getMessage() . "\n");
    exit(4);
}
