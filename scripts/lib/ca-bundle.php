<?php
/**
 * NEXUS Arcade – CA-Bündel für die Messskripte
 * ============================================================================
 * PHP unter Windows bringt kein CA-Bündel mit; ohne konfiguriertes
 * curl.cainfo schlägt die Zertifikatsprüfung mit „unable to get local issuer
 * certificate“ fehl, obwohl die Seite in Ordnung ist. Diese Datei sucht einmal
 * nach einem brauchbaren Bündel und merkt sich das Ergebnis.
 *
 * Wird von scripts/bench.php, scripts/bench-watch.php und
 * scripts/session-test.php eingebunden (require …/lib/ca-bundle.php).
 */

declare(strict_types=1);

/**
 * Pfad zum CA-Bündel oder null, wenn keines gefunden wurde.
 * Das Ergebnis wird je Prozess einmal ermittelt.
 */
function ca_bundle_path(): ?string
{
    static $found = false;
    if ($found !== false) {
        return $found;
    }

    $candidates = [
        (string)ini_get('curl.cainfo'),
        (string)ini_get('openssl.cafile'),
        (string)(openssl_get_cert_locations()['default_cert_file'] ?? ''),
        'C:/Program Files/Git/usr/ssl/certs/ca-bundle.crt',
        'C:/Program Files (x86)/Git/usr/ssl/certs/ca-bundle.crt',
        '/etc/ssl/certs/ca-certificates.crt',
        '/etc/pki/tls/certs/ca-bundle.crt',
        '/usr/local/etc/openssl/cert.pem',
    ];

    $found = null;
    foreach ($candidates as $file) {
        if ($file !== '' && is_file($file)) {
            $found = $file;
            break;
        }
    }
    return $found;
}
