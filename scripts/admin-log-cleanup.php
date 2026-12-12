<?php
/**
 * Räumt alte interne Notizen aus dem Admin-Protokoll auf.
 * - Notiztexte werden nach 180 Tagen geleert.
 * - Der Protokolleintrag selbst bleibt als Nachweis erhalten.
 *
 * Aufruf: php scripts/admin-log-cleanup.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur CLI.\n");
}

require_once __DIR__ . '/../includes/init.php';

if (!admin_log_notes_ready()) {
    fwrite(STDERR, "Tabelle admin_actions oder Spalte note fehlt. Bitte database/migrate-admin-action-notes.sql einspielen.\n");
    exit(1);
}

$count = admin_log_cleanup_notes(true);
echo 'Admin-Notizen aufgeräumt: ' . $count . ' Notiz(en) nach '
    . ADMIN_LOG_NOTE_DAYS . " Tagen geleert.\n";
