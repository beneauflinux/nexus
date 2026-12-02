<?php
/**
 * Schutz für die Wegwerf-Tests
 * ============================================================================
 * smoke.php, reversi-vs-test.php und admin-login-test.php legen Konten an und
 * löschen sie wieder. Gegen eine produktive Datenbank dürfen sie niemals
 * laufen – auch nicht, wenn die Live-Installation direkt auf dem Server liegt
 * (DB_HOST = localhost, APP_URL leer). Deshalb gilt: im Zweifel abbrechen.
 *
 * Standard ist deshalb ABLEHNEN. Ausgeführt wird nur mit ausdrücklicher
 * Freigabe:
 *
 *   NEXUS_TEST_DB=1 php scripts/test-all.php
 *
 * Die Freigabe ist für eine dedizierte Testdatenbank gedacht (lokal oder in
 * CI). Zeigt DB_HOST oder APP_URL zusätzlich auf etwas, das nach Produktion
 * aussieht, wird das als Hinweis ausgegeben, damit niemand versehentlich die
 * falsche Umgebung freigibt.
 *
 * Exit-Code 3 = abgebrochen, weil keine Freigabe vorliegt.
 */

declare(strict_types=1);

/** Freigabe über die Umgebung? Genau ein "1" oder "true" gilt. */
function test_guard_approved(): bool
{
    $value = getenv('NEXUS_TEST_DB');
    return $value === '1' || $value === 'true';
}

/** Sieht der Host nach dem eigenen Rechner aus? (Port wird ignoriert) */
function test_guard_is_local_host(?string $host): bool
{
    $host = strtolower(trim((string)$host));
    if ($host === '') return false;

    $host = preg_replace('/:\d+$/', '', $host);
    $host = trim((string)$host, '[]');

    return $host === 'localhost'
        || $host === '::1'
        || $host === '127.0.0.1'
        || str_starts_with($host, '127.');
}

/**
 * Bricht ab, solange keine ausdrückliche Freigabe vorliegt.
 * Muss nach includes/init.php (also mit geladenen DB_*-Konstanten) laufen.
 */
function test_guard(string $script): void
{
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        exit("Nur auf der Kommandozeile.\n");
    }

    if (test_guard_approved()) {
        fwrite(STDERR, "Hinweis: {$script} läuft mit NEXUS_TEST_DB=1 gegen \"" . DB_NAME . "\".\n");
        return;
    }

    $hints = [];
    if (!test_guard_is_local_host(DB_HOST)) {
        $hints[] = 'DB_HOST zeigt nicht auf localhost (' . DB_HOST . ')';
    }
    $appUrl = defined('APP_URL') ? (string)APP_URL : '';
    if ($appUrl !== '') {
        $appHost = parse_url($appUrl, PHP_URL_HOST);
        if (!test_guard_is_local_host(is_string($appHost) ? $appHost : null)) {
            $hints[] = 'APP_URL ist keine lokale Adresse (' . $appUrl . ')';
        }
    }

    fwrite(STDERR,
        "ABBRUCH: {$script} hat keine Freigabe für eine Testdatenbank.\n"
        . ($hints !== [] ? '  - ' . implode("\n  - ", $hints) . "\n" : '')
        . "\nDer Test legt Konten an und löscht sie wieder – auf einer Live-Datenbank\n"
        . "darf er nicht laufen. Auch eine Live-Installation mit DB_HOST=localhost\n"
        . "und leerer APP_URL ist eine produktive Datenbank.\n\n"
        . "Für eine dedizierte Testdatenbank bewusst freigeben:\n"
        . "  NEXUS_TEST_DB=1 php {$script} ...\n");
    exit(3);
}
