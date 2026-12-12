<?php
/**
 * Räumt alte interne Notizen aus dem Admin-Protokoll auf.
 * - Notiztexte werden nach 180 Tagen geleert.
 * - Der Protokolleintrag selbst bleibt als Nachweis erhalten.
 *
 * Aufruf: php scripts/admin-log-cleanup.php
 * Cron: täglich, z. B. 03:15 (Einrichtung siehe README, „Wartung“).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur CLI.\n");
}

require_once __DIR__ . '/../includes/init.php';

// Ohne Treiber oder Verbindung würde db() die Anfrage still mit Code 0
// beenden; ein Cron-Lauf meldet dann fälschlich Erfolg.
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "PDO-Treiber pdo_mysql fehlt.\n");
    exit(1);
}

try {
    db(true);
} catch (Throwable $e) {
    fwrite(STDERR, 'Datenbank nicht erreichbar: ' . $e->getMessage() . "\n");
    exit(1);
}

if (!admin_log_notes_ready()) {
    fwrite(STDERR, "Tabelle admin_actions oder Spalte note fehlt. Bitte database/migrate-admin-action-notes.sql einspielen.\n");
    exit(1);
}

try {
    $count = admin_log_cleanup_notes(true);
} catch (Throwable $e) {
    fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n");
    exit(1);
}

echo 'Admin-Notizen aufgeräumt: ' . $count . ' Notiz(en) nach '
    . ADMIN_LOG_NOTE_DAYS . " Tagen geleert.\n";
