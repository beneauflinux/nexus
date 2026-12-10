<?php
/**
 * Räumt alte Kontaktanfragen auf.
 * - IP-Hashes werden nach 30 Tagen geleert.
 * - Erledigte Anfragen werden nach 180 Tagen gelöscht.
 *
 * Aufruf: php scripts/contact-cleanup.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur CLI.\n");
}

require_once __DIR__ . '/../includes/init.php';

if (!contact_schema_ready()) {
    fwrite(STDERR, "Tabelle contact_requests fehlt. Bitte database/migrate-contact-requests.sql einspielen.\n");
    exit(1);
}

$result = contact_cleanup(true);
echo 'Kontaktanfragen aufgeräumt: '
    . $result['ips'] . ' IP-Hash(es) geleert, '
    . $result['deleted'] . " alte Anfrage(n) gelöscht.\n";
