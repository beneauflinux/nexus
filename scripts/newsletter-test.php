<?php
/**
 * NEXUS Arcade – Test für den Newsletter
 * ============================================================================
 * Prüft die Logik aus includes/newsletter.php gegen die Datenbank:
 *
 *   - Anmeldung startet mit Status "pending" und verschickt eine Bestätigungsmail
 *   - erst der Bestätigungslink aktiviert das Abo (Double-Opt-in)
 *   - die Bestätigung reiht genau eine Willkommensmail dauerhaft ein
 *   - jede Mail enthält Abbestelllink und List-Unsubscribe-Header
 *   - erneutes Anfordern behält den Token und verschickt erneut
 *   - Versand geht nur an aktive Abonnenten aktiver Konten
 *   - Abmeldung per Token, per Profil und per One-Click-POST
 *   - der Worker versendet Willkommensmails und Kampagnen in Batches
 *   - fehlgeschlagene Willkommensmails können über den Admin-Retry erneut laufen
 *
 * Der Mailer wird durch einen Sammel-Transport ersetzt. Der HTTP-Testserver
 * läuft zusätzlich mit NEXUS_MAIL_DRY_RUN=1, damit auch dort keine echte Mail
 * rausgeht. Testkonten und Kampagnen werden am Ende wieder gelöscht.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/newsletter-test.php [URL]
 *
 * Für den HTTP-Teil muss der Server mit NEXUS_MAIL_DRY_RUN=1 laufen; sonst
 * werden die Seitenprüfungen bewusst übersprungen, damit keine echte Mail
 * ausgelöst wird.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "pdo_mysql fehlt. Aufruf: php -d extension=pdo_mysql scripts/newsletter-test.php\n");
    exit(2);
}

require __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/newsletter-test.php');

@set_time_limit(90);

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

/** Token aus einer Mail holen. */
function nl_extract_token(string $text, string $action = 'confirm'): string
{
    $pattern = '~newsletter\.php\?action=' . preg_quote($action, '~') . '&(?:amp;)?token=([a-f0-9]{64})~';
    return preg_match($pattern, $text, $m) === 1 ? $m[1] : '';
}

/** Einfacher HTTP-Aufruf für die öffentlichen Seiten. */
function nl_http(string $url, string $method = 'GET', string $body = '', string $cookie = ''): array
{
    $options = [
        'timeout'         => 10,
        'ignore_errors'   => true,
        'follow_location' => 0,
        'header'          => "Referer: https://example.test/\r\n",
    ];
    if ($cookie !== '') {
        $options['header'] .= "Cookie: {$cookie}\r\n";
    }
    if ($method === 'POST') {
        $options['method'] = 'POST';
        $options['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n";
        $options['content'] = $body;
    }

    $ctx = stream_context_create(['http' => $options]);
    $responseBody = @file_get_contents($url, false, $ctx);
    $status = 0;
    $headers = $http_response_header ?? [];
    foreach ($headers as $line) {
        if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m) === 1) {
            $status = (int)$m[1];
        }
    }
    return [
        'status'  => $status,
        'body'    => is_string($responseBody) ? $responseBody : '',
        'headers' => $headers,
    ];
}

/** Letzte Mail an eine Adresse (die Kampagne kann weitere Empfänger haben). */
function nl_last_mail_to(array $mails, string $email): ?array
{
    for ($i = count($mails) - 1; $i >= 0; $i--) {
        if (($mails[$i]['to'] ?? '') === $email) {
            return $mails[$i];
        }
    }
    return null;
}

/** Session-Cookie aus einer Antwort holen. */
function nl_cookie_from_headers(array $headers): string
{
    foreach ($headers as $line) {
        if (preg_match('~^Set-Cookie:\s*([^;]+)~i', $line, $m) === 1) {
            return trim($m[1]);
        }
    }
    return '';
}

/** CSRF-Token aus dem Formular der Bestätigungsseite holen. */
function nl_csrf_from_body(string $body): string
{
    return preg_match('~name="csrf_token"\s+value="([^"]+)"~', $body, $m) === 1 ? $m[1] : '';
}

/** Eine Kampagne über mehrere Worker-Batches leerlaufen lassen. */
function nl_drain_campaign(int $campaignId, int $batchSize = 100): array
{
    $last = [];
    for ($i = 0; $i < 20; $i++) {
        $last = newsletter_worker_run($batchSize, $campaignId);
        if (($last['status'] ?? '') !== 'queued') {
            break;
        }
    }
    return $last;
}

/** Testkonto anlegen (inkl. user_stats). */
function nl_create_user(string $username, string $email): int
{
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $email, password_hash('NewsletterTest123!', PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$id]);
    return $id;
}

$baseUrl = rtrim((string)($argv[1] ?? ''), '/');
$suffix  = substr(bin2hex(random_bytes(4)), 0, 6);
$newSendToken = static fn(): string => bin2hex(random_bytes(32));
$userId  = 0;
$userId2 = 0;
$ip      = '203.0.113.42';
$created = [];

/** @var list<array{to:string,subject:string,text:string,html:?string,channel:string,headers:array}> $mails */
$mails = [];
$failRecipients = [];
$collector = static function (
    string $to,
    string $subject,
    string $text,
    ?string $html,
    string $channel = 'default',
    array $headers = []
) use (&$mails, &$failRecipients): bool {
    $mails[] = [
        'to'      => $to,
        'subject' => $subject,
        'text'    => $text,
        'html'    => $html,
        'channel' => $channel,
        'headers' => $headers,
    ];
    return !in_array($to, $failRecipients, true);
};
nexus_mail_override_transport($collector);

echo "Newsletter\n";

try {
    check('Newsletter-Tabellen und Härtungsspalten vorhanden', newsletter_schema_ready());

    $_SESSION['newsletter_send_token'] = '';
    $sessionToken1 = newsletter_send_token();
    $sessionToken2 = newsletter_send_token();
    check('Versandtoken bleibt in der Sitzung stabil',
        $sessionToken1 === $sessionToken2 && preg_match('/^[a-f0-9]{64}$/', $sessionToken1) === 1);
    newsletter_consume_send_token($sessionToken1);
    check('Versandtoken wird nach dem Start verbraucht', empty($_SESSION['newsletter_send_token']));
    $sessionToken3 = newsletter_send_token();
    check('Nach dem Verbrauch entsteht ein neuer Token', $sessionToken3 !== $sessionToken1);
    unset($_SESSION['newsletter_send_token']);

    // Die Testdatenbank kann bereits echte Abonnenten enthalten. Deshalb
    // werden alle Zähler relativ zu diesem Ausgangsstand geprüft.
    $baseStats  = newsletter_stats();
    $baseActive = (int)$baseStats['active'];
    $baseCampaigns = (int)db_val('SELECT COUNT(*) FROM newsletter_campaigns');

    $username = 'nl_' . $suffix;
    $email    = $username . '@example.invalid';
    $userId   = nl_create_user($username, $email);
    $created[] = $userId;

    echo "\nAnmeldung (Double-Opt-in)\n";
    check('Noch kein Abo', newsletter_subscriber($userId) === null);

    $result = newsletter_subscribe($userId, $ip);
    check('Anmeldung angenommen', $result['ok'] === true, $result['message']);
    check('Status ist pending', $result['status'] === 'pending', $result['status']);
    check('Genau eine Mail', count($mails) === 1, 'mails=' . count($mails));
    $mail = $mails[0] ?? [];
    check('Empfänger ist das Konto', ($mail['to'] ?? '') === $email);
    check('Kanal ist newsletter', ($mail['channel'] ?? '') === 'newsletter', (string)($mail['channel'] ?? ''));
    check('Betreff nennt Newsletter', str_contains((string)($mail['subject'] ?? ''), 'Newsletter'));

    $token = nl_extract_token((string)($mail['text'] ?? ''), 'confirm');
    $unsubToken = nl_extract_token((string)($mail['text'] ?? ''), 'unsubscribe');
    check('Bestätigungslink vorhanden', $token !== '');
    check('Abbestelllink in der Mail', $unsubToken !== '');
    check('Beide Links nutzen denselben Token', $token === $unsubToken);
    check('HTML enthält Bestätigungslink', str_contains((string)($mail['html'] ?? ''), 'action=confirm'));
    check('HTML enthält Abbestelllink', str_contains((string)($mail['html'] ?? ''), 'action=unsubscribe'));
    check('Text enthält Datenschutz-Link', str_contains((string)($mail['text'] ?? ''), 'Datenschutz:'));
    check('Text enthält Impressum-Link', str_contains((string)($mail['text'] ?? ''), 'Impressum:'));
    check('HTML enthält Datenschutz-Link', str_contains((string)($mail['html'] ?? ''), 'datenschutz.php'));
    check('HTML enthält Impressum-Link', str_contains((string)($mail['html'] ?? ''), 'impressum.php'));
    check('List-Unsubscribe-Header', isset($mail['headers']['List-Unsubscribe'])
        && str_contains((string)$mail['headers']['List-Unsubscribe'], $token));
    check('One-Click-Header', ($mail['headers']['List-Unsubscribe-Post'] ?? '') === 'List-Unsubscribe=One-Click');

    $row = newsletter_subscriber($userId);
    check('Datenbankstatus pending', ($row['status'] ?? '') === 'pending');
    check('Token ist 64 Hex-Zeichen', preg_match('/^[a-f0-9]{64}$/', (string)($row['token'] ?? '')) === 1);
    check('E-Mail gespeichert', ($row['email'] ?? '') === $email);
    check('Einwilligungszeit gesetzt', !empty($row['consent_at']));
    check('Einwilligungs-IP gespeichert', ($row['consent_ip'] ?? '') === inet_pton($ip));

    echo "\nErneut anfordern\n";
    $result = newsletter_subscribe($userId, $ip);
    check('Erneut angenommen, aber gedrosselt', $result['ok'] === true && $result['status'] === 'pending',
        $result['message']);
    check('Keine zweite Mail im Cooldown', count($mails) === 1, 'mails=' . count($mails));
    check('Drosselmeldung ist verständlich', str_contains($result['message'], 'gerade verschickt'));

    dbq(
        'UPDATE newsletter_subscribers SET last_mail_at = DATE_SUB(NOW(), INTERVAL ' . (NEWSLETTER_RESEND_COOLDOWN_SECONDS + 1) . ' SECOND) WHERE user_id = ?',
        [$userId]
    );
    $result = newsletter_subscribe($userId, $ip);
    check('Nach Cooldown erneut angenommen', $result['ok'] === true && $result['status'] === 'pending');
    check('Zweite Mail', count($mails) === 2, 'mails=' . count($mails));
    $tokenAgain = nl_extract_token((string)($mails[1]['text'] ?? ''), 'confirm');
    check('Token bleibt stabil', $tokenAgain === $token);

    echo "\nBestätigen\n";
    check('Ungültiges Format wird abgelehnt', newsletter_confirm('nicht-hex') === 'invalid');
    check('Unbekannter Token wird abgelehnt', newsletter_confirm(str_repeat('a', 64)) === 'invalid');
    $welcomeQueued = null;
    check('Bestätigung erfolgreich', newsletter_confirm($token, $welcomeQueued) === 'confirmed');
    check('Willkommensmail eingereiht', $welcomeQueued === true);
    check('Noch keine Willkommensmail im Request', count($mails) === 2, 'mails=' . count($mails));
    $row = newsletter_subscriber($userId);
    check('Status ist active', ($row['status'] ?? '') === 'active');
    check('Willkommensstatus pending', ($row['welcome_status'] ?? '') === 'pending');
    check('Willkommensversuche starten bei 0', (int)($row['welcome_attempts'] ?? -1) === 0);
    check('Bestätigungszeit gesetzt', !empty($row['confirmed_at']));
    check('Abmeldezeit ist leer', empty($row['unsubscribed_at']));

    $welcomeRun = newsletter_process_welcome_queue(10);
    check('Willkommensqueue läuft', $welcomeRun['ok'] === true, $welcomeRun['message']);
    check('Mindestens eine Willkommensmail versendet', $welcomeRun['sent'] >= 1, $welcomeRun['message']);
    $row = newsletter_subscriber($userId);
    check('Willkommensstatus sent', ($row['welcome_status'] ?? '') === 'sent');
    check('Willkommenszeit gesetzt', !empty($row['welcome_sent_at']));
    $unsubUrl = newsletter_unsubscribe_url($token);
    $welcomeMail = nl_last_mail_to($mails, $email) ?? [];
    check('Willkommensmail verschickt', str_contains((string)($welcomeMail['subject'] ?? ''), 'Willkommen'),
        (string)($welcomeMail['subject'] ?? ''));
    check('Willkommensmail geht an das Konto', ($welcomeMail['to'] ?? '') === $email);
    check('Willkommensmail nutzt den Newsletter-Kanal', ($welcomeMail['channel'] ?? '') === 'newsletter');
    check('Willkommensmail nennt die Spiele', str_contains((string)($welcomeMail['text'] ?? ''), 'games.php'));
    check('Willkommensmail nennt die Einstellungen', str_contains((string)($welcomeMail['text'] ?? ''), 'settings.php#newsletter'));
    check('Willkommensmail hat Abbestelllink', str_contains((string)($welcomeMail['text'] ?? ''), $unsubUrl));
    check('Willkommensmail hat Datenschutz-Link', str_contains((string)($welcomeMail['text'] ?? ''), 'Datenschutz:'));
    check('Willkommensmail HTML enthält Spiele-Link', str_contains((string)($welcomeMail['html'] ?? ''), 'games.php'));
    check('Willkommensmail hat One-Click-Header',
        ($welcomeMail['headers']['List-Unsubscribe-Post'] ?? '') === 'List-Unsubscribe=One-Click');

    $mailCount = count($mails);
    check('Bestätigung ist idempotent', newsletter_confirm($token) === 'already');
    $row = newsletter_subscriber($userId);
    check('Keine zweite Willkommensmail eingereiht', ($row['welcome_status'] ?? '') === 'sent');

    $stats = newsletter_stats();
    check('Statistik zählt aktiv', ($stats['active'] ?? 0) === $baseActive + 1,
        'active=' . ($stats['active'] ?? 0) . ', Basis=' . $baseActive);
    $active = newsletter_active_subscribers();
    $activeForUser = array_values(array_filter($active, static fn(array $a): bool => (int)$a['user_id'] === $userId));
    check('Aktiver Abonnent wird gelistet', count($activeForUser) === 1);
    check('Aktive Adresse kommt aus dem Konto', ($activeForUser[0]['email'] ?? '') === $email);

    $mailCount = count($mails);
    $result = newsletter_subscribe($userId, $ip);
    check('Aktives Abo wird nicht erneut angefordert', $result['ok'] === true && $result['status'] === 'active');
    check('Keine weitere Mail', count($mails) === $mailCount);

    echo "\nInhalt\n";
    $unsubUrl = newsletter_unsubscribe_url($token);
    $content = newsletter_campaign_content("Hallo Welt\nZweite Zeile", $unsubUrl);
    check('Text enthält Nachricht', str_contains($content['text'], "Hallo Welt\nZweite Zeile"));
    check('Text enthält Abbestelllink', str_contains($content['text'], $unsubUrl));
    check('HTML enthält Nachricht', str_contains($content['html'], 'Hallo Welt'));
    check('HTML enthält Zeilenumbruch', str_contains($content['html'], '<br>'));
    check('HTML enthält Abbestelllink', str_contains($content['html'], 'action=unsubscribe'));

    echo "\nTest- und Kampagnenversand\n";
    $mailCount = count($mails);
    $result = newsletter_send_test($userId, 'Testbetreff', "Testnachricht\nZeile 2");
    check('Testmail verschickt', $result['ok'] === true, $result['message']);
    check('Genau eine Testmail', count($mails) === $mailCount + 1);
    $testMail = $mails[count($mails) - 1];
    check('Testmail geht an das Konto', $testMail['to'] === $email);
    check('Testmail ist markiert', str_starts_with($testMail['subject'], '[Test] '));
    check('Testmail enthält Abbestelllink', str_contains($testMail['text'], $unsubUrl));

    $testToken = $newSendToken();
    check('Fehlender Versandtoken wird abgelehnt',
        newsletter_send_campaign($userId, 'Betreff', 'Text', '')['ok'] === false);
    check('Leerer Betreff wird abgelehnt', newsletter_send_campaign($userId, '', 'Text', $testToken)['ok'] === false);
    check('Leerer Text wird abgelehnt', newsletter_send_campaign($userId, 'Betreff', '', $testToken)['ok'] === false);
    check('Zu langer Betreff wird abgelehnt',
        newsletter_send_campaign($userId, str_repeat('x', 191), 'Text', $testToken)['ok'] === false);

    $expectedRecipients = $baseActive + 1;
    $mailCount = count($mails);
    $campaignToken = $newSendToken();
    $result = newsletter_send_campaign($userId, 'Neuigkeiten', "Hallo zusammen\nNeue Spiele sind da.", $campaignToken);
    check('Kampagne eingereiht', $result['ok'] === true, $result['message']);
    check('Kampagne ist noch nicht versendet', ($result['queued'] ?? false) === true);
    check('Empfängerzahl im Snapshot', ($result['total'] ?? 0) === $expectedRecipients,
        'total=' . ($result['total'] ?? 0) . ', erwartet=' . $expectedRecipients);
    check('Einreihen sendet keine Mail', count($mails) === $mailCount);
    $campaignId = (int)($result['campaign_id'] ?? 0);
    $campaign = db_row(
        'SELECT status, sent_at, started_at, finished_at, recipients_total, recipients_sent, recipients_failed, recipients_skipped
           FROM newsletter_campaigns WHERE id = ?',
        [$campaignId]
    );
    check('Kampagne steht auf queued', ($campaign['status'] ?? '') === 'queued');
    check('Kampagne hat noch keinen Versandzeitpunkt', empty($campaign['sent_at']));
    check('Empfänger-Snapshot angelegt',
        (int)db_val('SELECT COUNT(*) FROM newsletter_campaign_recipients WHERE campaign_id = ?', [$campaignId]) === $expectedRecipients);

    $queueStats = newsletter_queue_stats();
    check('Queue-Statistik zählt wartende Kampagne', $queueStats['queued_campaigns'] >= 1);
    check('Queue-Statistik zählt wartende Mails', $queueStats['pending_emails'] >= $expectedRecipients);

    // Für die Warnung zählt die jüngste Aktivität aus Kampagnen-Heartbeat und
    // Willkommensversuchen. Beides künstlich altern lassen, damit der offene
    // Queue-Bestand als überfällig erkannt wird.
    dbq('UPDATE newsletter_campaigns SET heartbeat_at = NULL WHERE id = ?', [$campaignId]);
    dbq('UPDATE newsletter_subscribers SET welcome_last_attempt_at = DATE_SUB(NOW(), INTERVAL 30 MINUTE) WHERE welcome_last_attempt_at IS NOT NULL');
    $staleHealth = newsletter_worker_health();
    check('Worker-Warnung erkennt überfällige Warteschlange', $staleHealth['stale'] === true,
        'pending=' . ($staleHealth['pending_work'] ?? 0) . ', last=' . ($staleHealth['last_activity'] ?? 'nie'));
    check('Worker-Warnung zählt wartende Arbeit', $staleHealth['pending_work'] >= $expectedRecipients,
        'pending=' . ($staleHealth['pending_work'] ?? 0));

    $worker = nl_drain_campaign($campaignId);
    check('Worker verarbeitet die Kampagne', $worker['ok'] === true, $worker['message']);
    check('Worker meldet gesendet', ($worker['status'] ?? '') === 'sent', (string)($worker['status'] ?? ''));
    check('Worker zählt alle Empfänger', ($worker['sent'] ?? 0) === $expectedRecipients,
        'sent=' . ($worker['sent'] ?? 0));
    $healthyAfterRun = newsletter_worker_health();
    check('Worker-Warnung verschwindet nach dem Lauf', $healthyAfterRun['stale'] === false,
        'pending=' . ($healthyAfterRun['pending_work'] ?? 0) . ', last=' . ($healthyAfterRun['last_activity'] ?? 'nie'));
    check('Mails an alle Empfänger', count($mails) === $mailCount + $expectedRecipients);
    $campaignMail = nl_last_mail_to($mails, $email) ?? [];
    check('Kampagnenmail an Abonnent', ($campaignMail['to'] ?? '') === $email);
    check('Kampagnenmail hat Betreff', ($campaignMail['subject'] ?? '') === 'Neuigkeiten');
    check('Kampagnenmail enthält Text', str_contains((string)($campaignMail['text'] ?? ''), 'Neue Spiele sind da.'));
    check('Kampagnenmail enthält Abbestelllink', str_contains((string)($campaignMail['text'] ?? ''), $unsubUrl));
    check('Kampagnenmail enthält Datenschutz-Link', str_contains((string)($campaignMail['text'] ?? ''), 'Datenschutz:'));
    check('Kampagnenmail hat One-Click-Header',
        ($campaignMail['headers']['List-Unsubscribe-Post'] ?? '') === 'List-Unsubscribe=One-Click');
    check('Kampagnenmail ist als Massenmail markiert',
        ($campaignMail['headers']['Precedence'] ?? '') === 'bulk');

    $campaign = db_row(
        'SELECT subject, sent_at, finished_at, status, recipients_total, recipients_sent, recipients_failed, recipients_skipped
           FROM newsletter_campaigns WHERE id = ?',
        [$campaignId]
    );
    check('Kampagne gespeichert', ($campaign['subject'] ?? '') === 'Neuigkeiten');
    check('Kampagne als versendet markiert',
        !empty($campaign['sent_at']) && !empty($campaign['finished_at']) && ($campaign['status'] ?? '') === 'sent');
    check('Kampagnenzähler stimmen', (int)($campaign['recipients_total'] ?? 0) === $expectedRecipients
        && (int)($campaign['recipients_sent'] ?? 0) === $expectedRecipients
        && (int)($campaign['recipients_failed'] ?? 0) === 0
        && (int)($campaign['recipients_skipped'] ?? 0) === 0);
    check('Alle Empfängerzeilen sind sent',
        (int)db_val('SELECT COUNT(*) FROM newsletter_campaign_recipients WHERE campaign_id = ? AND status = "sent"', [$campaignId]) === $expectedRecipients);
    check('Genau ein neuer Kampagneneintrag',
        (int)db_val('SELECT COUNT(*) FROM newsletter_campaigns') === $baseCampaigns + 1);

    $mailCount = count($mails);
    $duplicate = newsletter_send_campaign($userId, 'Neuigkeiten', "Hallo zusammen\nNeue Spiele sind da.", $campaignToken);
    check('Doppelter Versand mit gleichem Token wird abgelehnt',
        $duplicate['ok'] === false && str_contains($duplicate['message'], 'bereits in die Warteschlange'));
    check('Doppelter Versand sendet keine Mail', count($mails) === $mailCount);
    check('Doppelter Versand legt keine Kampagne an',
        (int)db_val('SELECT COUNT(*) FROM newsletter_campaigns') === $baseCampaigns + 1);

    echo "\nZweites Konto und Sperre\n";
    $username2 = 'nl2_' . $suffix;
    $email2    = $username2 . '@example.invalid';
    $userId2   = nl_create_user($username2, $email2);
    $created[] = $userId2;
    $result = newsletter_subscribe($userId2, $ip);
    $token2 = nl_extract_token((string)($mails[count($mails) - 1]['text'] ?? ''), 'confirm');
    check('Zweites Abo angefordert', $result['ok'] === true && $token2 !== '');
    check('Zweites Abo bestätigt', newsletter_confirm($token2) === 'confirmed');
    check('Zwei aktive Abonnenten', (newsletter_stats()['active'] ?? 0) === $baseActive + 2);

    $welcomeRun2 = newsletter_process_welcome_queue(10);
    check('Willkommensmail des zweiten Kontos versendet', $welcomeRun2['ok'] === true && ($welcomeRun2['sent'] ?? 0) >= 1);

    dbq('UPDATE users SET is_active = 0 WHERE id = ?', [$userId2]);
    $expectedRecipients = $baseActive + 1;
    $mailCount = count($mails);
    $queued = newsletter_send_campaign($userId, 'Nur aktive Konten', 'Test', $newSendToken());
    check('Gesperrtes Konto wird beim Einreihen übersprungen',
        ($queued['total'] ?? 0) === $expectedRecipients);
    $disabledWorker = nl_drain_campaign((int)($queued['campaign_id'] ?? 0));
    check('Gesperrtes Konto erhält keine Mail',
        ($disabledWorker['sent'] ?? 0) === $expectedRecipients && count($mails) === $mailCount + $expectedRecipients);
    dbq('UPDATE users SET is_active = 1 WHERE id = ?', [$userId2]);

    $expectedRecipients = $baseActive + 2;
    $mailCount = count($mails);
    $queued = newsletter_send_campaign($userId, 'An alle', 'Test', $newSendToken());
    check('Beide Konten werden eingereiht', ($queued['total'] ?? 0) === $expectedRecipients);
    $allWorker = nl_drain_campaign((int)($queued['campaign_id'] ?? 0));
    check('Beide Konten erhalten die Mail',
        ($allWorker['sent'] ?? 0) === $expectedRecipients && ($allWorker['status'] ?? '') === 'sent');
    check('Mails an alle aktiven Konten', count($mails) === $mailCount + $expectedRecipients);

    echo "\nBatch-Fortsetzung\n";
    $batchQueued = newsletter_send_campaign($userId, 'Batch-Test', 'Test', $newSendToken());
    $batchId = (int)($batchQueued['campaign_id'] ?? 0);
    check('Batch-Kampagne eingereiht', ($batchQueued['ok'] ?? false) === true && $batchId > 0);
    $mailCount = count($mails);
    $firstBatch = newsletter_worker_run(1, $batchId);
    check('Erster Batch verarbeitet genau eine Mail', ($firstBatch['sent'] ?? 0) === 1,
        'sent=' . ($firstBatch['sent'] ?? 0));
    check('Batch lässt die Kampagne in der Warteschlange', ($firstBatch['status'] ?? '') === 'queued');
    $secondBatch = newsletter_worker_run(1, $batchId);
    check('Zweiter Batch setzt fort', ($secondBatch['ok'] ?? false) === true);
    check('Batch-Kampagne abgeschlossen', ($secondBatch['status'] ?? '') === 'sent',
        (string)($secondBatch['status'] ?? ''));
    check('Keine Mail im Batch doppelt', count($mails) === $mailCount + $expectedRecipients,
        'mails=' . count($mails) . ', erwartet=' . ($mailCount + $expectedRecipients));
    $batchCampaign = db_row(
        'SELECT status, recipients_total, recipients_sent FROM newsletter_campaigns WHERE id = ?',
        [$batchId]
    );
    check('Batch-Zähler stimmen', ($batchCampaign['status'] ?? '') === 'sent'
        && (int)($batchCampaign['recipients_sent'] ?? 0) === $expectedRecipients);

    echo "\nAbgebrochener Worker\n";
    $staleToken = $newSendToken();
    dbq(
        'INSERT INTO newsletter_campaigns
            (subject, body_text, send_token, status, created_by, created_at, started_at, heartbeat_at, recipients_total)
         VALUES ("Abgebrochen", "Test", ?, "sending", ?, NOW(), NOW(), DATE_SUB(NOW(), INTERVAL 11 MINUTE), 1)',
        [$staleToken, $userId]
    );
    $staleId = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO newsletter_campaign_recipients (campaign_id, user_id, email, status)
         VALUES (?, ?, ?, "sending")',
        [$staleId, $userId, $email]
    );
    $mailCount = count($mails);
    $staleWorker = newsletter_worker_run(25, $staleId);
    check('Abgebrochener Lauf wird erkannt', ($staleWorker['ok'] ?? false) === true, $staleWorker['message']);
    check('Unklare Mail wird nicht erneut gesendet', count($mails) === $mailCount);
    check('Unklare Mail bleibt sichtbar',
        (int)db_val('SELECT COUNT(*) FROM newsletter_campaign_recipients WHERE campaign_id = ? AND status = "uncertain"', [$staleId]) === 1);
    check('Abgebrochene Kampagne wird nicht als Erfolg markiert',
        in_array((string)db_val('SELECT status FROM newsletter_campaigns WHERE id = ?', [$staleId]), ['failed', 'partial'], true));

    echo "\nAbmeldung\n";
    check('Unbekannter Abmeldetoken ist ungültig', newsletter_unsubscribe(str_repeat('b', 64)) === 'invalid');
    $tokenSnapshotCount = (int)db_val(
        'SELECT COUNT(*) FROM newsletter_campaign_recipients WHERE user_id = ? AND email <> ""',
        [$userId]
    );
    check('Kampagnen-Snapshot vor Token-Abmeldung vorhanden', $tokenSnapshotCount > 0, 'Treffer=' . $tokenSnapshotCount);
    check('Abmeldung per Token', newsletter_unsubscribe($token) === 'unsubscribed');
    check('Alte Adresse aus Kampagnen-Snapshots nach Token-Abmeldung entfernt',
        (int)db_val('SELECT COUNT(*) FROM newsletter_campaign_recipients WHERE user_id = ? AND email <> ""', [$userId]) === 0);
    check('Abmeldung ist idempotent', newsletter_unsubscribe($token) === 'already');
    $row = newsletter_subscriber($userId);
    check('Status ist unsubscribed', ($row['status'] ?? '') === 'unsubscribed');
    check('Abmeldezeit gesetzt', !empty($row['unsubscribed_at']));
    check('Einwilligungs-IP bei Abmeldung gelöscht', empty($row['consent_ip']));
    check('E-Mail bei Abmeldung minimiert', ($row['email'] ?? null) === '');
    check('Nur noch ein aktives Abo', (newsletter_stats()['active'] ?? 0) === $baseActive + 1);

    $profileSnapshotCount = (int)db_val(
        'SELECT COUNT(*) FROM newsletter_campaign_recipients WHERE user_id = ? AND email <> ""',
        [$userId2]
    );
    check('Kampagnen-Snapshot vor Profil-Abmeldung vorhanden', $profileSnapshotCount > 0, 'Treffer=' . $profileSnapshotCount);
    check('Abmeldung im Profil', newsletter_unsubscribe_user($userId2) === true);
    check('Alte Adresse aus Kampagnen-Snapshots nach Profil-Abmeldung entfernt',
        (int)db_val('SELECT COUNT(*) FROM newsletter_campaign_recipients WHERE user_id = ? AND email <> ""', [$userId2]) === 0);
    $row2 = newsletter_subscriber($userId2);
    check('Zweites Abo abgemeldet', ($row2['status'] ?? '') === 'unsubscribed');
    check('IP auch im Profil gelöscht', empty($row2['consent_ip']));
    check('E-Mail auch im Profil minimiert', ($row2['email'] ?? null) === '');
    check('Keine aktiven Abos mehr', (newsletter_stats()['active'] ?? 0) === $baseActive);

    echo "\nErneute Anmeldung\n";
    $result = newsletter_subscribe($userId, $ip);
    check('Nach Abmeldung wieder pending', $result['ok'] === true && $result['status'] === 'pending');
    $token3 = nl_extract_token((string)($mails[count($mails) - 1]['text'] ?? ''), 'confirm');
    check('Neuer Bestätigungslink vorhanden', $token3 !== '');
    check('Erneut bestätigt', newsletter_confirm($token3) === 'confirmed');
    check('Wieder ein aktives Abo', (newsletter_stats()['active'] ?? 0) === $baseActive + 1);

    if ($baseUrl !== '' && getenv('NEXUS_MAIL_DRY_RUN') === '1') {
        echo "\nSeiten\n";
        $pending = newsletter_subscribe($userId2, $ip);
        $token4 = nl_extract_token((string)($mails[count($mails) - 1]['text'] ?? ''), 'confirm');
        check('Drittes Abo angefordert', $pending['ok'] === true && $token4 !== '');

        // Ein abgelaufener Link darf nicht aktivieren.
        dbq(
            'UPDATE newsletter_subscribers SET consent_at = DATE_SUB(NOW(), INTERVAL 31 DAY) WHERE user_id = ?',
            [$userId2]
        );
        check('Abgelaufener Bestätigungslink', newsletter_confirm($token4) === 'expired');
        $page = nl_http($baseUrl . '/newsletter.php?action=confirm&token=' . $token4);
        check('Abgelaufene Seite wird erklärt', $page['status'] === 200 && str_contains($page['body'], 'Link abgelaufen'),
            'HTTP ' . $page['status']);
        check('Abgelaufener Link ändert nichts', (newsletter_subscriber($userId2)['status'] ?? '') === 'pending');

        dbq('UPDATE newsletter_subscribers SET consent_at = NOW() WHERE user_id = ?', [$userId2]);

        $page = nl_http($baseUrl . '/newsletter.php?action=confirm&token=' . $token4);
        check('Bestätigungsseite erreichbar', $page['status'] === 200
            && str_contains($page['body'], 'Newsletter-Abo jetzt bestätigen'), 'HTTP ' . $page['status']);
        check('Bestätigungsseite zeigt den Nutzen', str_contains($page['body'], 'Neue Spiele, Features und Updates')
            && str_contains($page['body'], 'Aktionen, Events und Community-News'));
        check('Seite setzt Referrer-Policy', in_array('Referrer-Policy: no-referrer', $page['headers'], true));
        check('GET allein aktiviert nicht', (newsletter_subscriber($userId2)['status'] ?? '') === 'pending');

        $csrf = nl_csrf_from_body($page['body']);
        $cookie = nl_cookie_from_headers($page['headers']);
        check('Bestätigungsformular hat CSRF-Token', $csrf !== '');
        check('Bestätigungsformular hat Session-Cookie', $cookie !== '');

        $postUrl = $baseUrl . '/newsletter.php?action=confirm&token=' . $token4;
        $page = nl_http($postUrl, 'POST', http_build_query([
            'action'     => 'confirm',
            'token'      => $token4,
            'csrf_token' => $csrf,
        ]), $cookie);
        check('POST bestätigt das Abo', $page['status'] === 200 && str_contains($page['body'], 'Willkommen im Newsletter'),
            'HTTP ' . $page['status']);
        check('Erfolgsseite bietet den Einstieg ins Spiel', str_contains($page['body'], 'Jetzt spielen'));
        check('Bestätigung nach POST aktiv', (newsletter_subscriber($userId2)['status'] ?? '') === 'active');

        $page = nl_http($baseUrl . '/newsletter.php?action=confirm&token=' . $token4);
        check('Aktiver Link meldet „bereits angemeldet“', $page['status'] === 200
            && str_contains($page['body'], 'Dein Abo ist aktiv'), 'HTTP ' . $page['status']);

        $page = nl_http($baseUrl . '/newsletter.php?action=unsubscribe&token=' . $token4);
        check('Abmeldeseite erreichbar', $page['status'] === 200
            && str_contains($page['body'], 'Newsletter abbestellen'), 'HTTP ' . $page['status']);
        check('GET allein meldet nicht ab', (newsletter_subscriber($userId2)['status'] ?? '') === 'active');

        $unsubCsrf = nl_csrf_from_body($page['body']);
        $unsubCookie = nl_cookie_from_headers($page['headers']);
        check('Abmeldeformular hat CSRF-Token', $unsubCsrf !== '');
        check('Abmeldeformular hat Session-Cookie', $unsubCookie !== '');

        $unsubPostUrl = $baseUrl . '/newsletter.php?action=unsubscribe&token=' . $token4;
        $page = nl_http($unsubPostUrl, 'POST', http_build_query([
            'action'     => 'unsubscribe',
            'token'      => $token4,
            'csrf_token' => $unsubCsrf,
        ]), $unsubCookie);
        check('POST meldet ab', $page['status'] === 200 && str_contains($page['body'], 'Erfolgreich abgemeldet'),
            'HTTP ' . $page['status']);
        check('Abmeldung nach POST', (newsletter_subscriber($userId2)['status'] ?? '') === 'unsubscribed');

        $newsletter = newsletter_subscribe($userId2, $ip);
        $token5 = nl_extract_token((string)($mails[count($mails) - 1]['text'] ?? ''), 'confirm');
        check('Viertes Abo angefordert', $newsletter['ok'] === true && $token5 !== '');
        $page = nl_http(
            $baseUrl . '/newsletter.php?action=unsubscribe&token=' . $token5,
            'POST',
            'List-Unsubscribe=One-Click'
        );
        check('One-Click-POST antwortet', $page['status'] === 200 && str_contains($page['body'], 'Abmeldung bestätigt'),
            'HTTP ' . $page['status']);
        check('One-Click-POST meldet ab', (newsletter_subscriber($userId2)['status'] ?? '') === 'unsubscribed');

        $page = nl_http(
            $baseUrl . '/newsletter.php?action=unsubscribe&token=' . str_repeat('c', 64),
            'POST',
            'List-Unsubscribe=One-Click'
        );
        check('Ungültiger One-Click-POST wird abgelehnt', $page['status'] === 400,
            'HTTP ' . $page['status']);
    } else {
        echo "\nSeiten\n";
        if ($baseUrl === '') {
            echo "  · HTTP-Prüfungen übersprungen (keine URL übergeben).\n";
        } else {
            echo "  · HTTP-Prüfungen übersprungen (Server ohne NEXUS_MAIL_DRY_RUN=1).\n";
        }
    }

    echo "\nWillkommensmail-Fehler\n";
    $username4 = 'nl4_' . $suffix;
    $email4    = $username4 . '@example.invalid';
    $userId4   = nl_create_user($username4, $email4);
    $created[] = $userId4;
    $welcomeFail = newsletter_subscribe($userId4, $ip);
    $welcomeFailToken = nl_extract_token((string)($mails[count($mails) - 1]['text'] ?? ''), 'confirm');
    check('Viertes Abo für Willkommensfehler angefordert', $welcomeFail['ok'] === true && $welcomeFailToken !== '');
    $failRecipients = [$email4];
    $welcomeFailureQueued = null;
    check('Bestätigung reiht Willkommensmail auch bei SMTP-Fehler ein',
        newsletter_confirm($welcomeFailToken, $welcomeFailureQueued) === 'confirmed');
    check('Willkommensmail ist dauerhaft vorgemerkt', $welcomeFailureQueued === true);
    check('Abo bleibt nach Willkommensfehler aktiv',
        (newsletter_subscriber($userId4)['status'] ?? '') === 'active');
    $welcomeFailRun = newsletter_process_welcome_queue(10);
    check('Willkommensfehler wird gezählt', $welcomeFailRun['ok'] === true && ($welcomeFailRun['failed'] ?? 0) >= 1);
    $failedWelcome = newsletter_subscriber($userId4);
    check('Willkommensjob bleibt fehlgeschlagen sichtbar', ($failedWelcome['welcome_status'] ?? '') === 'failed');
    check('Willkommensversuch wurde gezählt', (int)($failedWelcome['welcome_attempts'] ?? 0) === 1);
    check('Fehlermeldung ist für den Admin sichtbar', !empty($failedWelcome['welcome_last_error']));
    $jobIds = array_map(static fn(array $job): int => (int)$job['user_id'], newsletter_welcome_jobs(100));
    check('Fehlgeschlagener Job erscheint in der Admin-Sicht', in_array($userId4, $jobIds, true));
    $failRecipients = [];
    check('Admin kann den Willkommensjob erneut einreihen', newsletter_retry_welcome($userId4) === true);
    $retryJob = newsletter_subscriber($userId4);
    check('Retry setzt den Job auf pending', ($retryJob['welcome_status'] ?? '') === 'pending');
    check('Retry setzt die Versuche zurück', (int)($retryJob['welcome_attempts'] ?? -1) === 0);
    $welcomeRetryRun = newsletter_process_welcome_queue(10);
    check('Willkommensretry wird versendet', ($welcomeRetryRun['sent'] ?? 0) >= 1);
    check('Willkommensjob ist danach sent',
        (newsletter_subscriber($userId4)['welcome_status'] ?? '') === 'sent');

    echo "\nE-Mail-Adresse ändern\n";
    $newEmail4 = 'nl4neu_' . $suffix . '@example.invalid';
    $wrongPasswordChange = account_change_email($userId4, $newEmail4, 'FalschesPasswort123!');
    check('E-Mail-Änderung mit falschem Passwort abgelehnt', $wrongPasswordChange['ok'] === false);
    check('Alte E-Mail bleibt bei falschem Passwort',
        (string)db_val('SELECT email FROM users WHERE id = ?', [$userId4]) === $email4);
    check('Newsletter bleibt bei falschem Passwort aktiv',
        (newsletter_subscriber($userId4)['status'] ?? '') === 'active');

    $sameEmailChange = account_change_email($userId4, $email4, 'NewsletterTest123!');
    check('Gleiche E-Mail-Adresse wird abgelehnt', $sameEmailChange['ok'] === false);
    $duplicateEmailChange = account_change_email($userId4, $email, 'NewsletterTest123!');
    check('Bereits vergebene E-Mail-Adresse wird abgelehnt', $duplicateEmailChange['ok'] === false);

    // Alte Empfänger-Snapshots aus Kampagnen müssen mit verschwinden.
    dbq(
        'INSERT INTO newsletter_campaign_recipients (campaign_id, user_id, email, status)
         VALUES (?, ?, ?, "sent")',
        [$campaignId, $userId4, $email4]
    );
    // Auch verwaiste Snapshots (z. B. nach einer früheren Kontolöschung)
    // dürfen die alte Adresse nicht behalten.
    dbq(
        'INSERT INTO newsletter_campaign_recipients (campaign_id, user_id, email, status)
         VALUES (?, NULL, ?, "skipped")',
        [$campaignId, $email4]
    );
    $resetHash4 = hash('sha256', 'email-change-' . $suffix);
    dbq(
        'INSERT INTO password_resets (user_id, token_hash, created_at, expires_at)
         VALUES (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL 60 MINUTE))',
        [$userId4, $resetHash4]
    );
    $oldToken4 = (string)(newsletter_subscriber($userId4)['token'] ?? '');
    $emailChange = account_change_email($userId4, $newEmail4, 'NewsletterTest123!');
    check('E-Mail-Änderung mit korrektem Passwort', $emailChange['ok'] === true, $emailChange['message']);
    check('Neue E-Mail-Adresse gespeichert',
        (string)db_val('SELECT email FROM users WHERE id = ?', [$userId4]) === $newEmail4);
    $removedSubscriber = newsletter_subscriber($userId4);
    check('Newsletter-Abo nach E-Mail-Änderung beendet',
        ($removedSubscriber['status'] ?? '') === 'unsubscribed');
    check('Alte Adresse aus Newsletter entfernt', ($removedSubscriber['email'] ?? null) === '');
    check('Newsletter-Token nach E-Mail-Änderung rotiert',
        $oldToken4 !== '' && ($removedSubscriber['token'] ?? '') !== $oldToken4);
    check('Alter Bestätigungslink ist ungültig', newsletter_confirm_status($oldToken4) === 'invalid');
    check('Offener Passwort-Reset wird ungültig',
        db_val('SELECT used_at FROM password_resets WHERE token_hash = ?', [$resetHash4]) !== null);
    check('Keine aktive Newsletter-Zeile mit alter Adresse',
        (int)db_val('SELECT COUNT(*) FROM newsletter_subscribers WHERE user_id = ? AND status = "active"', [$userId4]) === 0);
    check('Alte Adresse aus Kampagnen-Snapshots entfernt',
        (string)db_val('SELECT email FROM newsletter_campaign_recipients WHERE campaign_id = ? AND user_id = ?', [$campaignId, $userId4]) === '');
    $oldEmailRows = (int)db_val('SELECT COUNT(*) FROM newsletter_subscribers WHERE LOWER(email) = ?', [$email4])
        + (int)db_val('SELECT COUNT(*) FROM newsletter_campaign_recipients WHERE LOWER(email) = ?', [$email4]);
    check('Alte Adresse in keinen Newsletter-Zeilen mehr', $oldEmailRows === 0, 'Treffer=' . $oldEmailRows);
    $resubscribe = newsletter_subscribe($userId4, $ip);
    check('Neuanmeldung mit neuer Adresse möglich',
        $resubscribe['ok'] === true && ($resubscribe['status'] ?? '') === 'pending', $resubscribe['message']);
    check('Neue Adresse steht im Newsletter',
        (newsletter_subscriber($userId4)['email'] ?? '') === $newEmail4);

    echo "\nAufräumen\n";
    $username3 = 'nl3_' . $suffix;
    $email3    = $username3 . '@example.invalid';
    $userId3   = nl_create_user($username3, $email3);
    $created[] = $userId3;

    $failRecipients = [$email3];
    $failedMail = newsletter_subscribe($userId3, $ip);
    check('Mailfehler wird als Fehler gemeldet', $failedMail['ok'] === false && $failedMail['status'] === 'error');
    check('Nach Mailfehler bleibt kein pending-Abo', newsletter_subscriber($userId3) === null);
    $failRecipients = [];

    $result = newsletter_subscribe($userId3, $ip);
    check('Drittes Testkonto pending', $result['ok'] === true && $result['status'] === 'pending');
    dbq(
        'UPDATE newsletter_subscribers SET consent_at = DATE_SUB(NOW(), INTERVAL 31 DAY) WHERE user_id = ?',
        [$userId3]
    );
    check('Abgelaufene pending-Zeile wird entfernt', newsletter_cleanup_pending() >= 1);
    check('Abgelaufenes pending-Abo ist weg', newsletter_subscriber($userId3) === null);

    echo "\nTeilfehler beim Versand\n";
    $partialOptIn = newsletter_subscribe($userId2, $ip);
    $partialToken = nl_extract_token((string)($mails[count($mails) - 1]['text'] ?? ''), 'confirm');
    check('Zweites Abo für Teilfehler angefordert', $partialOptIn['ok'] === true && $partialToken !== '');
    check('Zweites Abo für Teilfehler bestätigt', newsletter_confirm($partialToken) === 'confirmed');
    newsletter_process_welcome_queue(10);

    $failRecipients = [$email];
    $result = newsletter_send_campaign($userId, 'Teilfehler-Test', 'Test', $newSendToken());
    $partialId = (int)($result['campaign_id'] ?? 0);
    $partialWorker = nl_drain_campaign($partialId);
    check('Teilfehler wird gemeldet', ($partialWorker['status'] ?? '') === 'partial',
        (string)($partialWorker['status'] ?? ''));
    check('Teilfehler werden gezählt',
        ($partialWorker['failed'] ?? 0) >= 1);
    $failedCampaign = db_row(
        'SELECT status, recipients_total, recipients_sent, recipients_failed
           FROM newsletter_campaigns WHERE id = ?',
        [$partialId]
    );
    check('Teilfehler haben den Status partial', ($failedCampaign['status'] ?? '') === 'partial');
    check('Fehler stehen im Kampagnenprotokoll',
        (int)($failedCampaign['recipients_failed'] ?? 0) >= 1);

    $failRecipients = [];
    $mailCount = count($mails);
    $retryCampaign = newsletter_retry_campaign($partialId);
    check('Kampagnenretry reiht nur Fehlgeschlagene ein', ($retryCampaign['ok'] ?? false) === true,
        (string)($retryCampaign['message'] ?? ''));
    check('Kampagnenretry zählt die Fehlgeschlagenen', ($retryCampaign['retried'] ?? 0) >= 1);
    check('Kampagne steht nach Retry wieder auf queued',
        (string)db_val('SELECT status FROM newsletter_campaigns WHERE id = ?', [$partialId]) === 'queued');
    $retryWorker = nl_drain_campaign($partialId);
    check('Kampagnenretry versendet nur die offene Mail', count($mails) === $mailCount + 1,
        'mails=' . count($mails) . ', erwartet=' . ($mailCount + 1));
    check('Kampagnenretry endet erfolgreich', ($retryWorker['status'] ?? '') === 'sent',
        (string)($retryWorker['status'] ?? ''));
    $retryCampaignRow = db_row(
        'SELECT recipients_sent, recipients_failed FROM newsletter_campaigns WHERE id = ?',
        [$partialId]
    );
    check('Kampagnenretry korrigiert die Zähler',
        (int)($retryCampaignRow['recipients_failed'] ?? -1) === 0
        && (int)($retryCampaignRow['recipients_sent'] ?? 0) === (int)($failedCampaign['recipients_total'] ?? 0));
    $failRecipients = [];
} catch (Throwable $e) {
    check('Test ohne Ausnahme', false, $e->getMessage());
} finally {
    nexus_mail_override_transport(null);
    if ($created !== []) {
        $placeholders = implode(',', array_fill(0, count($created), '?'));
        dbq('DELETE FROM newsletter_campaigns WHERE created_by IN (' . $placeholders . ')', $created);
        dbq('DELETE FROM users WHERE id IN (' . $placeholders . ')', $created);
    }
}

echo "\n{$checks} Prüfungen, {$failures} Fehler.\n";
exit($failures === 0 ? 0 : 1);
