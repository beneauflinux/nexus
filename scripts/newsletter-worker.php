<?php
/**
 * NEXUS Arcade – Newsletter-Worker
 * ============================================================================
 * Arbeitet die asynchrone Warteschlange ab:
 *   - fällige Willkommensmails (mit dauerhaftem Retry)
 *   - eine Kampagne in einem Batch von 25 Empfängern
 *
 * Der Worker wird jede Minute per Plesk-Cron aufgerufen. Ein DB-weiter Lock
 * verhindert parallele Läufe. Bereits versendete Empfänger stehen auf "sent"
 * und werden nie erneut angeschrieben; unklare Zustellungen bleiben als
 * "uncertain" sichtbar und werden nicht automatisch wiederholt.
 *
 * Aufruf:
 *   php scripts/newsletter-worker.php
 *   php scripts/newsletter-worker.php --batch=50
 *   php scripts/newsletter-worker.php --campaign=123   (nur zum Testen)
 *
 * Exit-Codes: 0 = Lauf okay (auch ohne offene Jobs), 1 = Fehler.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

require_once __DIR__ . '/../includes/init.php';

// Ein Batch kann bei langsamen SMTP-Timeouts einige Minuten brauchen.
@set_time_limit(420);

$batchSize = NEWSLETTER_WORKER_BATCH_SIZE;
$campaignId = null;

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--batch=')) {
        $batchSize = max(1, min(100, (int)substr($arg, 8)));
    } elseif (str_starts_with($arg, '--campaign=')) {
        $campaignId = max(1, (int)substr($arg, 11));
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Aufruf: php scripts/newsletter-worker.php [--batch=25] [--campaign=ID]\n";
        exit(0);
    } else {
        fwrite(STDERR, "Unbekannte Option: {$arg}\n");
        exit(2);
    }
}

$result = newsletter_worker_run($batchSize, $campaignId);

if (!$result['ok']) {
    fwrite(STDERR, '✗ ' . $result['message'] . "\n");
    exit(1);
}

$welcome = $result['welcome'] ?? null;
if (is_array($welcome)) {
    echo '  👋 ' . $welcome['message'] . "\n";
}

if (isset($result['campaign_id'])) {
    echo '  📨 Kampagne #' . (int)$result['campaign_id']
        . ' · ' . (string)($result['status'] ?? '')
        . ' · ' . (int)($result['sent'] ?? 0) . ' in diesem Batch versendet'
        . ' · ' . (int)($result['pending'] ?? 0) . " wartend\n";
} else {
    echo '  ' . $result['message'] . "\n";
}

exit(0);