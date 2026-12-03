<?php
/**
 * NEXUS Arcade – Test für den Passwort-Reset
 * ============================================================================
 * Prüft die Logik aus includes/password-reset.php gegen die Datenbank:
 *
 *   - unbekannte Adresse → kein Versand, gleiche Antwort
 *   - Token wird nur als SHA-256-Hash gespeichert
 *   - ältere Links werden bei einer neuen Anfrage ungültig
 *   - Rate-Limit pro E-Mail-Adresse greift
 *   - abgelaufene und benutzte Token sind ungültig
 *   - Einlösen ändert das Passwort, ist einmalig und löscht
 *     Remember-Me-Token sowie Login-Sperren
 *
 * Der Mailer wird durch einen Sammel-Transport ersetzt; es geht keine echte
 * Mail raus. Das Testkonto wird am Ende wieder gelöscht.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/password-reset-test.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "pdo_mysql fehlt. Aufruf: php -d extension=pdo_mysql scripts/password-reset-test.php\n");
    exit(2);
}

require __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/password-reset-test.php');

$checks = 0;
$failures = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failures++;
    echo "  ✗ {$label}" . ($detail !== '' ? ' – ' . $detail : '') . "\n";
}

/** Token aus dem Text der versendeten Mail holen. */
function pr_extract_token(array $mail): string
{
    if (preg_match('~password-reset-confirm\.php\?token=([a-f0-9]{64})~', (string)($mail['text'] ?? ''), $m) === 1) {
        return $m[1];
    }
    return '';
}

/** Seite per HTTP laden (Status + Body); ohne Server wird nichts geprüft. */
function pr_http_get(string $url): array
{
    $ctx = stream_context_create(['http' => [
        'timeout'         => 10,
        'ignore_errors'   => true,
        'follow_location' => 0,
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m) === 1) {
            $status = (int)$m[1];
        }
    }
    return ['status' => $status, 'body' => is_string($body) ? $body : ''];
}

$baseUrl  = rtrim((string)($argv[1] ?? ''), '/');
$suffix   = substr(bin2hex(random_bytes(4)), 0, 6);
$username = 'pr_' . $suffix;
$email    = $username . '@example.invalid';
$oldPass  = 'AltPasswort123!';
$newPass  = 'NeuPasswort456!';
$ip       = '203.0.113.10';
$userId   = 0;

/** @var list<array{to:string,subject:string,text:string,html:?string}> $mails */
$mails = [];
nexus_mail_override_transport(static function (string $to, string $subject, string $text, ?string $html) use (&$mails): bool {
    $mails[] = ['to' => $to, 'subject' => $subject, 'text' => $text, 'html' => $html];
    return true;
});

echo "Passwort-Reset\n";

try {
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $email, password_hash($oldPass, PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$userId]);

    echo "\nUnbekannte Adresse\n";
    check('Kein Versand', password_reset_request('gibtsnicht_' . $suffix . '@example.invalid', $ip) === false);
    check('Keine Mail', count($mails) === 0);

    echo "\nToken anfordern\n";
    check('Anfrage angenommen', password_reset_request($email, $ip) === true);
    check('Genau eine Mail', count($mails) === 1, 'mails=' . count($mails));
    check('Empfänger ist das Konto', ($mails[0]['to'] ?? '') === $email);
    $token1 = pr_extract_token($mails[0]);
    check('Mail enthält gültigen Link', $token1 !== '');

    $stored = (string)db_val(
        'SELECT token_hash FROM password_resets WHERE user_id = ? ORDER BY id DESC LIMIT 1',
        [$userId]
    );
    check('Nur der Hash liegt in der Datenbank', $stored === hash('sha256', $token1) && $stored !== $token1);
    check('Token gilt', is_array(password_reset_find($token1)));
    check('Ungültiges Format wird abgelehnt', password_reset_find('nicht-hex') === null);

    echo "\nNeue Anfrage entwertet den alten Link\n";
    check('Zweite Anfrage angenommen', password_reset_request($email, $ip) === true);
    $token2 = pr_extract_token($mails[1] ?? []);
    check('Neuer Link vorhanden', $token2 !== '' && $token2 !== $token1);
    check('Alter Link ist ungültig', password_reset_find($token1) === null);
    check('Neuer Link gilt', is_array(password_reset_find($token2)));

    echo "\nDrosselung\n";
    check('Dritte Anfrage angenommen', password_reset_request($email, $ip) === true);
    $token3 = pr_extract_token($mails[2] ?? []);
    check('Dritter Link vorhanden', $token3 !== '');
    $mailCount = count($mails);
    check('Vierte Anfrage wird gedrosselt', password_reset_request($email, $ip) === false);
    check('Keine weitere Mail', count($mails) === $mailCount, 'mails=' . count($mails));

    if ($baseUrl !== '') {
        echo "\nSeiten\n";
        $page = pr_http_get($baseUrl . '/password-reset.php');
        check('Formular erreichbar', $page['status'] === 200 && str_contains($page['body'], 'name="email"'),
            'HTTP ' . $page['status']);

        $bad = pr_http_get($baseUrl . '/password-reset-confirm.php?token=' . str_repeat('a', 64));
        check('Ungültiger Link zeigt Fehlerseite', $bad['status'] === 200 && str_contains($bad['body'], 'Link ungültig'),
            'HTTP ' . $bad['status']);

        $good = pr_http_get($baseUrl . '/password-reset-confirm.php?token=' . $token3);
        check('Gültiger Link zeigt Formular', $good['status'] === 200 && str_contains($good['body'], 'Neues Passwort setzen'),
            'HTTP ' . $good['status']);
    }

    echo "\nAblauf und Einlösen\n";
    dbq(
        'UPDATE password_resets SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE token_hash = ?',
        [hash('sha256', $token3)]
    );
    check('Abgelaufener Link ist ungültig', password_reset_find($token3) === null);
    dbq(
        'UPDATE password_resets SET expires_at = DATE_ADD(NOW(), INTERVAL 60 MINUTE) WHERE token_hash = ?',
        [hash('sha256', $token3)]
    );

    dbq(
        'INSERT INTO remember_tokens (user_id, selector, token_hash, expires_at)
         VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 30 DAY))',
        [$userId, bin2hex(random_bytes(8)), hash('sha256', 'reset-test')]
    );
    dbq(
        'INSERT INTO login_attempts (ip, username, attempted_at) VALUES (?, ?, NOW())',
        [$ip, mb_strtolower($username)]
    );

    $sameReason = null;
    check('Altes Passwort wird als neues abgelehnt',
        password_reset_consume($token3, $oldPass, $sameReason) === null);
    check('Ablehnung nennt den Grund', $sameReason === 'same_password', (string)$sameReason);
    check('Token bleibt nach der Ablehnung gültig', is_array(password_reset_find($token3)));
    check('Passwort bleibt unverändert',
        password_verify($oldPass, (string)db_val('SELECT password_hash FROM users WHERE id = ?', [$userId])));

    check('Passwort geändert', password_reset_consume($token3, $newPass) === $userId);
    $hash = (string)db_val('SELECT password_hash FROM users WHERE id = ?', [$userId]);
    check('Neues Passwort gilt', password_verify($newPass, $hash));
    check('Altes Passwort gilt nicht mehr', !password_verify($oldPass, $hash));
    check('Link ist verbraucht', password_reset_find($token3) === null);
    check('Link ist nicht wiederverwendbar', password_reset_consume($token3, 'NochEinPasswort789!') === null);
    check('Alle Remember-Me-Token gelöscht', (int)db_val(
        'SELECT COUNT(*) FROM remember_tokens WHERE user_id = ?',
        [$userId]
    ) === 0);
    check('Login-Sperren gelöscht', (int)db_val(
        'SELECT COUNT(*) FROM login_attempts WHERE username = ?',
        [mb_strtolower($username)]
    ) === 0);
} catch (Throwable $e) {
    check('Test ohne Ausnahme', false, $e->getMessage());
} finally {
    if ($userId > 0) {
        dbq('DELETE FROM login_attempts WHERE username = ?', [mb_strtolower($username)]);
        dbq('DELETE FROM users WHERE id = ?', [$userId]);
    }
    nexus_mail_override_transport(null);
}

echo "\n{$checks} Prüfungen, {$failures} Fehler.\n";
exit($failures === 0 ? 0 : 1);
