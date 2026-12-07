<?php
/**
 * Kindprozess für scripts/record-concurrency-test.php.
 *
 * Wartet auf das Start-Gate, meldet den vorgegebenen Testnutzer an und wertet
 * genau eine Session. Der Elternprozess startet zwei dieser Prozesse
 * gleichzeitig; dadurch treffen beide Score-Submissions ohne künstliche
 * Serialisierung auf dieselbe Game-Zeile.
 *
 * Aufruf (intern):
 *   php scripts/record-concurrency-child.php USER_ID TOKEN CSRF GATE_FILE READY_FILE
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/record-concurrency-child.php');

$userId = (int)($argv[1] ?? 0);
$token = (string)($argv[2] ?? '');
$csrf = (string)($argv[3] ?? '');
$gate = (string)($argv[4] ?? '');
$ready = (string)($argv[5] ?? '');

if ($userId <= 0 || strlen($token) !== 64 || strlen($csrf) !== 64 || $gate === '' || $ready === '') {
    fwrite(STDERR, "Ungültige Kindprozess-Argumente.\n");
    exit(2);
}

// Beide Prozesse müssen initialisiert sein, bevor der Elternprozess das Gate
// öffnet. So startet die eigentliche Transaktion wirklich gleichzeitig.
file_put_contents($ready, 'ready');

// Beide Prozesse stehen kurz vor derselben Transaktion; das Gate verhindert,
// dass der erste Prozess die Sperre bereits vor dem Start des zweiten hält.
$deadline = microtime(true) + 10;
while (!is_file($gate)) {
    if (microtime(true) >= $deadline) {
        fwrite(STDERR, "Start-Gate wurde nicht geöffnet.\n");
        exit(3);
    }
    usleep(1000);
}

$_SESSION['user_id'] = $userId;
$_SESSION['csrf_token'] = $csrf;
$_SERVER['HTTP_X_CSRF_TOKEN'] = $csrf;

try {
    $result = evaluate_and_award($token, []);
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    fwrite(STDERR, 'Kindprozess-Fehler: ' . $e->getMessage() . "\n");
    exit(4);
}
