<?php
/**
 * Schutz für die Wegwerf-Tests
 * ============================================================================
 * smoke.php, reversi-vs-test.php und admin-login-test.php legen Konten an und
 * löschen sie wieder. Gegen eine produktive Datenbank dürfen sie niemals
 * laufen. Dieser Guard prüft vor dem ersten Schreibzugriff, ob die
 * Konfiguration nach Entwicklung aussieht:
 *
 *   - DB_HOST muss auf localhost/127.0.0.1/::1 zeigen
 *   - APP_URL muss leer oder eine lokale Adresse sein
 *
 * Für eine dedizierte Testdatenbank auf einem anderen Host (z. B. CI) lässt
 * sich der Guard bewusst mit NEXUS_TEST_DB=1 freigeben.
 *
 * Exit-Code 3 = abgebrochen, weil die Datenbank produktiv wirkt.
 */

declare(strict_types=1);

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
 * Bricht ab, wenn die Konfiguration nach Produktion aussieht.
 * Muss nach includes/init.php (also mit geladenen DB_*-Konstanten) laufen.
 */
function test_guard(string $script): void
{
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        exit("Nur auf der Kommandozeile.\n");
    }

    $problems = [];
    if (!test_guard_is_local_host(DB_HOST)) {
        $problems[] = 'DB_HOST zeigt nicht auf localhost (' . DB_HOST . ')';
    }

    $appUrl = defined('APP_URL') ? (string)APP_URL : '';
    if ($appUrl !== '') {
        $appHost = parse_url($appUrl, PHP_URL_HOST);
        if (!test_guard_is_local_host(is_string($appHost) ? $appHost : null)) {
            $problems[] = 'APP_URL ist keine lokale Adresse (' . $appUrl . ')';
        }
    }

    if ($problems === []) return;

    if (getenv('NEXUS_TEST_DB') === '1') {
        fwrite(STDERR, "Hinweis: {$script} läuft mit NEXUS_TEST_DB=1 gegen \"" . DB_NAME . "\".\n");
        return;
    }

    fwrite(STDERR,
        "ABBRUCH: {$script} sieht nach einer produktiven Installation aus.\n"
        . '  - ' . implode("\n  - ", $problems) . "\n\n"
        . "Der Test legt Konten an und löscht sie wieder – auf einer Live-Datenbank\n"
        . "darf er nicht laufen. Für eine dedizierte Testdatenbank bewusst freigeben:\n"
        . "  NEXUS_TEST_DB=1 php {$script} ...\n");
    exit(3);
}
