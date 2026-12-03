<?php
/**
 * SMTP-Versand für Systemmails (Passwort-Reset)
 * ============================================================================
 * Die Zugangsdaten stehen in includes/mail-config.php (nicht versioniert,
 * Vorlage: includes/mail-config.example.php). Versendet wird über SMTP mit
 * AUTH LOGIN; Port 465 nutzt SSL/TLS, Port 587 STARTTLS.
 *
 * Fehler brechen den auslösenden Request nicht ab: Sie landen in
 * storage/logs/mail.log, und die Funktion gibt false zurück. Inhalt und
 * Token werden nie protokolliert.
 */

declare(strict_types=1);

/**
 * Konfiguration aus includes/mail-config.php.
 *
 * "default" nutzt die obersten Schlüssel. Ein anderer Kanal (z. B.
 * "newsletter") muss als Array unter demselben Namen stehen und bringt
 * seine eigenen Zugangsdaten mit; er erbt bewusst keine Benutzer/Passwörter
 * vom Standard. Fehlt der Kanal, ist das Ergebnis leer – so wird nicht
 * versehentlich vom falschen Postfach versendet.
 */
function nexus_mail_config(string $channel = 'default'): array
{
    static $configs = [];
    if (array_key_exists($channel, $configs)) {
        return $configs[$channel];
    }

    $file = __DIR__ . '/mail-config.php';
    if (!is_file($file)) {
        return $configs[$channel] = [];
    }
    try {
        $loaded = require $file;
    } catch (Throwable $e) {
        // Eine kaputte optionale Mailkonfiguration darf die Seite nicht mitnehmen.
        nexus_mail_log('Mailkonfiguration nicht lesbar: ' . $e->getMessage());
        return $configs[$channel] = [];
    }
    if (!is_array($loaded)) {
        return $configs[$channel] = [];
    }

    $defaults = [
        'host'       => '',
        'port'       => 465,
        'encryption' => 'ssl',
        'username'   => '',
        'password'   => '',
        'from'       => '',
        'from_name'  => APP_NAME,
        'timeout'    => 15,
    ];

    if ($channel !== 'default') {
        if (!isset($loaded[$channel]) || !is_array($loaded[$channel])) {
            return $configs[$channel] = [];
        }
        return $configs[$channel] = array_merge($defaults, $loaded[$channel]);
    }

    return $configs[$channel] = array_merge($defaults, $loaded);
}

/** Fehler/Infos zum Mailversand protokollieren (ohne Mailinhalt und Token). */
function nexus_mail_log(string $message): void
{
    $dir = APP_ROOT . '/storage/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $line = '[' . date('Y-m-d H:i:s') . '] ' . str_replace(["\r", "\n"], ' ', $message) . PHP_EOL;
    @file_put_contents($dir . '/mail.log', $line, FILE_APPEND | LOCK_EX);
}

/** E-Mail-Adresse für Logs unkenntlich machen (n***@domain.tld). */
function nexus_mail_mask_address(string $email): string
{
    $email = trim($email);
    $at = strrpos($email, '@');
    if ($at === false) {
        return $email === '' ? '(leer)' : substr($email, 0, 1) . '***';
    }
    $local = substr($email, 0, $at);
    return ($local !== '' ? substr($local, 0, 1) : '') . '***' . substr($email, $at);
}

/**
 * Transport für Tests ersetzen (null = wieder echter SMTP-Versand).
 * Die Callback-Signatur ist (string $to, string $subject, string $text,
 * ?string $html, string $channel, array $extraHeaders): bool.
 */
function nexus_mail_override_transport(?callable $transport): void
{
    $GLOBALS['nexus_mail_transport'] = $transport;
}

/** Ist die Mailkonfiguration vollständig genug für echten Versand? */
function nexus_mail_configured(string $channel = 'default'): bool
{
    $cfg = nexus_mail_config($channel);
    return ($cfg['host'] ?? '') !== ''
        && (int)($cfg['port'] ?? 0) > 0
        && filter_var((string)($cfg['from'] ?? ''), FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Mail versenden. Gibt false zurück, wenn Versand oder Konfiguration
 * fehlschlagen – der Aufrufer entscheidet, ob das eine Rolle spielt.
 */
function nexus_send_mail(
    string $to,
    string $subject,
    string $text,
    ?string $html = null,
    string $channel = 'default',
    array $extraHeaders = []
): bool {
    $to = trim($to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to) === 1) {
        nexus_mail_log('Ungültiger Empfänger: ' . nexus_mail_mask_address($to));
        return false;
    }

    $subject = trim((string)preg_replace('/[\r\n]+/', ' ', $subject));

    $override = $GLOBALS['nexus_mail_transport'] ?? null;
    if (is_callable($override)) {
        try {
            return (bool)$override($to, $subject, $text, $html, $channel, $extraHeaders);
        } catch (Throwable $e) {
            nexus_mail_log('Test-Transport fehlgeschlagen: ' . $e->getMessage());
            return false;
        }
    }

    // Nur für Testserver: Mailaufbau und Erfolgsmeldung bleiben echt, der
    // SMTP-Versand wird übersprungen. Die Variable wird nie im Livebetrieb
    // gesetzt und schützt davor, dass HTTP-Tests echte Mails auslösen.
    $dryRun = getenv('NEXUS_MAIL_DRY_RUN');
    if ($dryRun === '1' || $dryRun === 'true') {
        nexus_mail_log('Dry-Run: Versand an ' . nexus_mail_mask_address($to) . ' übersprungen');
        return true;
    }

    if (!nexus_mail_configured($channel)) {
        nexus_mail_log('Mailversand für Kanal "' . $channel . '" nicht konfiguriert (includes/mail-config.php fehlt oder ist unvollständig)');
        return false;
    }

    $cfg = nexus_mail_config($channel);
    $from = trim((string)$cfg['from']);
    if (!filter_var($from, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $from) === 1) {
        nexus_mail_log('Ungültiger Absender in includes/mail-config.php');
        return false;
    }

    $message = nexus_mail_build_message($cfg, $from, $to, $subject, $text, $html, $extraHeaders);

    try {
        nexus_smtp_send($cfg, $from, $to, $message);
        return true;
    } catch (Throwable $e) {
        nexus_mail_log('Versand an ' . nexus_mail_mask_address($to) . ' fehlgeschlagen: ' . $e->getMessage());
        return false;
    }
}

/** Vollständige RFC-5322-Nachricht (Header + Body) bauen. */
function nexus_mail_build_message(
    array $cfg,
    string $from,
    string $to,
    string $subject,
    string $text,
    ?string $html,
    array $extraHeaders = []
): string {
    $host = parse_url((string)APP_URL, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        $host = 'localhost';
    }
    $host = (string)preg_replace('/[^A-Za-z0-9.\-]/', '', $host);
    if ($host === '') {
        $host = 'localhost';
    }

    $fromName = trim((string)($cfg['from_name'] ?? APP_NAME));
    $headers = [
        'Date: ' . date('r'),
        'From: ' . nexus_mail_encode_name($fromName) . ' <' . $from . '>',
        'To: <' . $to . '>',
        'Subject: ' . nexus_mail_encode_header($subject),
        'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $host . '>',
        'MIME-Version: 1.0',
        'X-Mailer: NEXUS Arcade',
    ];

    foreach ($extraHeaders as $name => $value) {
        $name = (string)preg_replace('/[^A-Za-z0-9-]/', '', (string)$name);
        $value = trim((string)preg_replace('/[\r\n]+/', ' ', (string)$value));
        if ($name === '' || $value === '') {
            continue;
        }
        $headers[] = $name . ': ' . $value;
    }

    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = str_replace("\n", "\r\n", $text);

    if ($html !== null && trim($html) !== '') {
        $boundary = 'nexus-' . bin2hex(random_bytes(12));
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';

        $html = str_replace(["\r\n", "\r"], "\n", $html);
        $html = str_replace("\n", "\r\n", $html);

        $body = '--' . $boundary . "\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text), 76, "\r\n") . "\r\n"
            . '--' . $boundary . "\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($html), 76, "\r\n") . "\r\n"
            . '--' . $boundary . "--\r\n";
    } else {
        $headers[] = 'Content-Type: text/plain; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: base64';
        $body = chunk_split(base64_encode($text), 76, "\r\n");
    }

    return implode("\r\n", $headers) . "\r\n\r\n" . $body;
}

/** Anzeigename für den From-Header (ASCII gequotet, sonst UTF-8-kodiert). */
function nexus_mail_encode_name(string $name): string
{
    $name = trim((string)preg_replace('/[\r\n]+/', ' ', $name));
    if ($name === '') {
        return '';
    }
    if (preg_match('/[^\x20-\x7E]/', $name) === 1) {
        return '=?UTF-8?B?' . base64_encode($name) . '?=';
    }
    return '"' . addcslashes($name, '"\\') . '"';
}

/** Header-Wert kodieren und Zeilenumbrüche entfernen. */
function nexus_mail_encode_header(string $value): string
{
    $value = trim((string)preg_replace('/[\r\n]+/', ' ', $value));
    if (preg_match('/[^\x20-\x7E]/', $value) === 1) {
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }
    return $value;
}

/** SMTP-Transport starten (Klasse nur über nexus_smtp_send verwenden). */
function nexus_smtp_send(array $cfg, string $from, string $to, string $data): void
{
    $client = new NexusSmtpClient($cfg);
    $client->send($from, $to, $data);
}

/**
 * Minimaler SMTP-Client: EHLO, optional STARTTLS, AUTH LOGIN/PLAIN,
 * MAIL/RCPT/DATA. Zertifikate werden geprüft.
 */
final class NexusSmtpClient
{
    private array $cfg;
    /** @var resource|null */
    private $socket = null;

    public function __construct(array $cfg)
    {
        $this->cfg = $cfg;
    }

    public function __destruct()
    {
        $this->close();
    }

    public function send(string $from, string $to, string $data): void
    {
        $this->connect();

        try {
            $this->expect($this->read(), [220]);

            $encryption = strtolower((string)($this->cfg['encryption'] ?? 'ssl'));
            $ehlo = $this->command('EHLO ' . $this->helo(), [250]);

            if ($encryption === 'tls' || $encryption === 'starttls') {
                $this->command('STARTTLS', [220]);
                $ok = @stream_socket_enable_crypto(
                    $this->socket,
                    true,
                    STREAM_CRYPTO_METHOD_TLS_CLIENT
                );
                if ($ok !== true) {
                    throw new RuntimeException('STARTTLS konnte nicht ausgehandelt werden');
                }
                $ehlo = $this->command('EHLO ' . $this->helo(), [250]);
            }

            $username = (string)($this->cfg['username'] ?? '');
            if ($username !== '') {
                $this->authenticate($ehlo, $username, (string)($this->cfg['password'] ?? ''));
            }

            $this->command('MAIL FROM:<' . $from . '>', [250]);
            $this->command('RCPT TO:<' . $to . '>', [250, 251]);
            $this->command('DATA', [354]);

            $payload = $this->dotStuff($data);
            $this->write($payload . ".\r\n");
            $this->expect($this->read(), [250]);

            try {
                $this->command('QUIT', [221]);
            } catch (Throwable $e) {
                // Server darf die Verbindung nach der Annahme schließen.
            }
        } finally {
            $this->close();
        }
    }

    private function authenticate(string $ehlo, string $username, string $password): void
    {
        if (preg_match('/AUTH[ =][^\n]*\bLOGIN\b/i', $ehlo) === 1) {
            $this->command('AUTH LOGIN', [334]);
            $this->command(base64_encode($username), [334]);
            $this->command(base64_encode($password), [235]);
            return;
        }
        if (preg_match('/AUTH[ =][^\n]*\bPLAIN\b/i', $ehlo) === 1) {
            $this->command(
                'AUTH PLAIN ' . base64_encode("\0" . $username . "\0" . $password),
                [235]
            );
            return;
        }
        throw new RuntimeException('SMTP-Server bietet kein AUTH LOGIN/PLAIN an');
    }

    private function connect(): void
    {
        $host = (string)($this->cfg['host'] ?? '');
        $port = (int)($this->cfg['port'] ?? 0);
        $encryption = strtolower((string)($this->cfg['encryption'] ?? 'ssl'));
        $timeout = max(5, (int)($this->cfg['timeout'] ?? 15));

        if ($host === '' || $port <= 0) {
            throw new RuntimeException('SMTP-Host oder -Port fehlt');
        }

        $context = stream_context_create([
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
                'SNI_enabled'      => true,
                'peer_name'        => $host,
            ],
        ]);

        $remote = ($encryption === 'ssl' || $encryption === 'smtps' ? 'ssl://' : 'tcp://')
            . $host . ':' . $port;

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            $remote,
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if (!is_resource($socket)) {
            throw new RuntimeException("Verbindung zu {$host}:{$port} fehlgeschlagen ({$errno} {$errstr})");
        }

        stream_set_timeout($socket, $timeout);
        $this->socket = $socket;
    }

    private function close(): void
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    private function command(string $command, array $expectedCodes): string
    {
        $this->write($command . "\r\n");
        return $this->expect($this->read(), $expectedCodes);
    }

    private function write(string $data): void
    {
        if (!is_resource($this->socket)) {
            throw new RuntimeException('SMTP-Verbindung nicht offen');
        }
        while ($data !== '') {
            $written = @fwrite($this->socket, $data);
            if ($written === false || $written === 0) {
                throw new RuntimeException('Schreiben zum SMTP-Server fehlgeschlagen');
            }
            $data = substr($data, $written);
        }
    }

    /** Eine vollständige Antwort lesen (auch mehrzeilig: 250-… bis 250␠). */
    private function read(): string
    {
        $lines = [];
        while (true) {
            $line = @fgets($this->socket, 2048);
            if ($line === false) {
                $meta = is_resource($this->socket) ? stream_get_meta_data($this->socket) : [];
                $hint = !empty($meta['timed_out']) ? ' (Timeout)' : '';
                throw new RuntimeException('SMTP-Server antwortet nicht' . $hint);
            }
            $lines[] = rtrim($line, "\r\n");
            if (preg_match('/^\d{3} /', $line) === 1) {
                return implode("\n", $lines);
            }
            if (count($lines) > 100) {
                throw new RuntimeException('SMTP-Antwort zu lang');
            }
        }
    }

    private function expect(string $response, array $expectedCodes): string
    {
        $code = (int)substr($response, 0, 3);
        if (!in_array($code, $expectedCodes, true)) {
            throw new RuntimeException('SMTP ' . $code . ': ' . $response);
        }
        return $response;
    }

    /** Zeilen mit führendem Punkt schützen und mit CRLF abschließen. */
    private function dotStuff(string $data): string
    {
        $data = str_replace(["\r\n", "\r"], "\n", $data);
        $lines = explode("\n", rtrim($data, "\n"));
        foreach ($lines as $i => $line) {
            if (isset($line[0]) && $line[0] === '.') {
                $lines[$i] = '.' . $line;
            }
        }
        return implode("\r\n", $lines) . "\r\n";
    }

    private function helo(): string
    {
        $host = parse_url((string)APP_URL, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            $host = gethostname() ?: 'localhost';
        }
        $host = (string)preg_replace('/[^A-Za-z0-9.\-]/', '', $host);
        return $host !== '' ? $host : 'localhost';
    }
}
