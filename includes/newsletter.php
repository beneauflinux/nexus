<?php
/**
 * Newsletter: Double-Opt-in, Abmeldung und Versand
 * ============================================================================
 * Angemeldet wird ausschließlich in den Einstellungen – nicht bei der Registrierung.
 * Nach dem Klick auf „Newsletter abonnieren“ geht eine Bestätigungsmail raus;
 * erst der Klick auf der Bestätigungsseite aktiviert das Abo (Double-Opt-in).
 * Jede Mail enthält unten einen Abbestelllink. Gespeichert wird der Token im
 * Klartext, damit auch spätere Newsletter denselben Abbestelllink tragen
 * können; er erlaubt ausschließlich Abo-Bestätigung und Abmeldung, keinen Login.
 */

declare(strict_types=1);

const NEWSLETTER_MAX_SUBJECT_LENGTH = 190;
const NEWSLETTER_CONFIRM_TTL_DAYS = 30;
const NEWSLETTER_RESEND_COOLDOWN_SECONDS = 60;
const NEWSLETTER_SEND_STALE_MINUTES = 10;
const NEWSLETTER_WORKER_LOCK = 'nexus_newsletter_worker';
const NEWSLETTER_WORKER_BATCH_SIZE = 25;
const NEWSLETTER_WELCOME_MAX_ATTEMPTS = 3;
const NEWSLETTER_WELCOME_RETRY_MINUTES = 5;
const NEWSLETTER_WORKER_STALE_MINUTES = 15;

/** Sind Tabellen und Härtungsspalten vorhanden? */
function newsletter_schema_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    if (!db_table_exists('newsletter_subscribers')
        || !db_table_exists('newsletter_campaigns')
        || !db_table_exists('newsletter_campaign_recipients')) {
        return $ready = false;
    }

    $required = [
        'newsletter_subscribers' => [
            'last_mail_at', 'welcome_status', 'welcome_attempts',
            'welcome_last_error', 'welcome_next_attempt_at', 'welcome_sent_at',
        ],
        'newsletter_campaigns'   => [
            'send_token', 'status', 'started_at', 'finished_at',
            'heartbeat_at', 'worker_token', 'recipients_skipped',
        ],
    ];
    try {
        foreach ($required as $table => $columns) {
            foreach ($columns as $column) {
                $exists = (int)db_val(
                    'SELECT COUNT(*) FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                    [$table, $column]
                );
                if ($exists < 1) {
                    return $ready = false;
                }
            }
        }
        $uniqueTokenIndex = (int)db_val(
            'SELECT COUNT(*) FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "newsletter_campaigns"
                AND INDEX_NAME = "uq_nl_campaign_token" AND NON_UNIQUE = 0'
        );
        if ($uniqueTokenIndex < 1) {
            return $ready = false;
        }
        $uniqueRecipientIndex = (int)db_val(
            'SELECT COUNT(*) FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "newsletter_campaign_recipients"
                AND INDEX_NAME = "uq_nl_recipient" AND NON_UNIQUE = 0'
        );
        if ($uniqueRecipientIndex < 1) {
            return $ready = false;
        }
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Schema prüfen: ' . $e->getMessage());
        return $ready = false;
    }
    return $ready = true;
}

/** Datensatz eines Nutzers (null, wenn er noch nie zugestimmt hat). */
function newsletter_subscriber(int $userId): ?array
{
    if (!newsletter_schema_ready()) {
        return null;
    }
    try {
        return db_row(
            'SELECT user_id, email, status, token, consent_at, consent_ip, last_mail_at,
                 confirmed_at, unsubscribed_at, welcome_status, welcome_attempts,
                 welcome_last_error, welcome_last_attempt_at, welcome_next_attempt_at,
                 welcome_sent_at, created_at, updated_at
               FROM newsletter_subscribers
              WHERE user_id = ?',
            [$userId]
        );
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Abo laden: ' . $e->getMessage());
        return null;
    }
}

/**
 * Nicht bestätigte Anmeldungen nach Ablauf der Bestätigungsfrist entfernen.
 * Wird beim Öffnen der Statistik und bei einer neuen Anmeldung aufgerufen.
 */
function newsletter_cleanup_pending(int $days = NEWSLETTER_CONFIRM_TTL_DAYS): int
{
    if (!newsletter_schema_ready()) {
        return 0;
    }
    $days = max(1, $days);
    try {
        return dbq(
            'DELETE FROM newsletter_subscribers
              WHERE status = "pending"
                AND consent_at < DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)'
        )->rowCount();
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Aufräumen: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Zähler für Admin/Profil.
 *
 * @return array{total:int,active:int,pending:int,unsubscribed:int,welcome_pending:int,welcome_failed:int}
 */
function newsletter_stats(): array
{
    $out = [
        'total' => 0, 'active' => 0, 'pending' => 0, 'unsubscribed' => 0,
        'welcome_pending' => 0, 'welcome_failed' => 0,
    ];
    if (!newsletter_schema_ready()) {
        return $out;
    }
    try {
        $rows = dbq(
            'SELECT status, COUNT(*) AS anzahl FROM newsletter_subscribers GROUP BY status'
        )->fetchAll();
        foreach ($rows as $row) {
            $status = (string)$row['status'];
            $count = (int)$row['anzahl'];
            if (array_key_exists($status, $out)) {
                $out[$status] = $count;
            }
            $out['total'] += $count;
        }
        // „Aktiv“ bedeutet: tatsächlich empfangsbereit. Gesperrte Konten
        // werden beim Versand übersprungen und dürfen hier nicht mitzählen.
        $out['active'] = (int)db_val(
            'SELECT COUNT(*)
               FROM newsletter_subscribers ns
               JOIN users u ON u.id = ns.user_id
              WHERE ns.status = "active" AND u.is_active = 1'
        );
        $welcome = db_row(
            'SELECT
                COALESCE(SUM(ns.welcome_status IN ("pending", "sending")), 0) AS pending_count,
                COALESCE(SUM(ns.welcome_status = "failed"), 0) AS failed_count
               FROM newsletter_subscribers ns
               JOIN users u ON u.id = ns.user_id
              WHERE ns.status = "active" AND u.is_active = 1
                AND ns.welcome_status IN ("pending", "sending", "failed")'
        );
        $out['welcome_pending'] = (int)($welcome['pending_count'] ?? 0);
        $out['welcome_failed'] = (int)($welcome['failed_count'] ?? 0);
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Statistik: ' . $e->getMessage());
    }
    return $out;
}

/**
 * Zähler für die asynchrone Warteschlange.
 *
 * @return array{queued_campaigns:int,running_campaigns:int,pending_emails:int,failed_emails:int,last_activity:?string}
 */
function newsletter_queue_stats(): array
{
    $out = [
        'queued_campaigns' => 0, 'running_campaigns' => 0,
        'pending_emails' => 0, 'failed_emails' => 0, 'last_activity' => null,
    ];
    if (!newsletter_schema_ready()) {
        return $out;
    }
    try {
        $campaigns = db_row(
            'SELECT
                COALESCE(SUM(status = "queued"), 0) AS queued_count,
                COALESCE(SUM(status = "sending"), 0) AS running_count,
                MAX(heartbeat_at) AS last_heartbeat
               FROM newsletter_campaigns'
        );
        $out['queued_campaigns'] = (int)($campaigns['queued_count'] ?? 0);
        $out['running_campaigns'] = (int)($campaigns['running_count'] ?? 0);
        $lastHeartbeat = $campaigns['last_heartbeat'] ?? null;

        $recipients = db_row(
            'SELECT
                COALESCE(SUM(status IN ("pending", "sending")), 0) AS pending_count,
                COALESCE(SUM(status IN ("failed", "uncertain")), 0) AS failed_count
               FROM newsletter_campaign_recipients'
        );
        $out['pending_emails'] = (int)($recipients['pending_count'] ?? 0);
        $out['failed_emails'] = (int)($recipients['failed_count'] ?? 0);

        // Willkommensmails laufen auch ohne Kampagne. Für die Warnung zählt
        // daher die jüngste Aktivität aus beiden Quellen.
        $welcomeActivity = db_val(
            'SELECT MAX(welcome_last_attempt_at) FROM newsletter_subscribers'
        );
        $out['last_activity'] = $lastHeartbeat;
        if (is_string($welcomeActivity) && $welcomeActivity !== '') {
            if ($out['last_activity'] === null
                || strtotime($welcomeActivity) > strtotime((string)$out['last_activity'])) {
                $out['last_activity'] = $welcomeActivity;
            }
        }
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Warteschlange: ' . $e->getMessage());
    }
    return $out;
}

/**
 * Ist Arbeit offen, die der Worker automatisch abarbeiten müsste, und liegt
 * die letzte Aktivität zu weit zurück? Manuell fehlgeschlagene
 * Willkommensjobs ohne geplanten Retry zählen bewusst nicht als offene Arbeit.
 *
 * @return array{pending_work:int,last_activity:?string,minutes_since:?int,stale:bool}
 */
function newsletter_worker_health(): array
{
    $out = [
        'pending_work' => 0, 'last_activity' => null,
        'minutes_since' => null, 'stale' => false,
    ];
    if (!newsletter_schema_ready()) {
        return $out;
    }
    try {
        $queue = newsletter_queue_stats();
        $welcomeOpen = (int)db_val(
            'SELECT COUNT(*)
               FROM newsletter_subscribers ns
               JOIN users u ON u.id = ns.user_id
              WHERE ns.status = "active" AND u.is_active = 1
                AND (ns.welcome_status IN ("pending", "sending")
                     OR (ns.welcome_status = "failed" AND ns.welcome_next_attempt_at IS NOT NULL))'
        );
        $out['pending_work'] = (int)$queue['pending_emails'] + $welcomeOpen;
        $out['last_activity'] = $queue['last_activity'];
        if ($out['last_activity'] !== null) {
            $out['minutes_since'] = max(0, (int)floor((time() - (int)strtotime((string)$out['last_activity'])) / 60));
        }
        $out['stale'] = $out['pending_work'] > 0
            && ($out['last_activity'] === null
                || $out['minutes_since'] >= NEWSLETTER_WORKER_STALE_MINUTES);
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Worker-Health: ' . $e->getMessage());
    }
    return $out;
}

/**
 * Aktive Abonnenten mit aktueller E-Mail-Adresse aus dem Benutzerkonto.
 *
 * @return list<array{user_id:int,token:string,username:string,email:string}>
 */
function newsletter_active_subscribers(): array
{
    if (!newsletter_schema_ready()) {
        return [];
    }
    try {
        return dbq(
            'SELECT ns.user_id, ns.token, u.username, u.email
               FROM newsletter_subscribers ns
               JOIN users u ON u.id = ns.user_id
              WHERE ns.status = "active" AND u.is_active = 1
              ORDER BY ns.user_id'
        )->fetchAll();
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Empfänger: ' . $e->getMessage());
        return [];
    }
}

function newsletter_token(): string
{
    return bin2hex(random_bytes(32));
}

/**
 * Ein Versandtoken pro Admin-Sitzung. Zwei Tabs und ein Reload nach einem
 * Timeout sehen denselben Token; erst nach einem gestarteten Versand wird er
 * verbraucht. So kann derselbe Versand nicht versehentlich zweimal laufen.
 */
function newsletter_send_token(): string
{
    $token = $_SESSION['newsletter_send_token'] ?? '';
    if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
        $token = newsletter_token();
        $_SESSION['newsletter_send_token'] = $token;
    }
    return $token;
}

/** Versandtoken nach einem tatsächlich gestarteten Versand verbrauchen. */
function newsletter_consume_send_token(string $token): void
{
    $current = $_SESSION['newsletter_send_token'] ?? '';
    if (is_string($current) && hash_equals($current, $token)) {
        unset($_SESSION['newsletter_send_token']);
    }
}

/** IP als VARBINARY(16) für den Einwilligungsnachweis. */
function newsletter_ip_binary(string $ip): ?string
{
    $ip = trim($ip);
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return null;
    }
    $packed = @inet_pton($ip);
    return is_string($packed) ? $packed : null;
}

function newsletter_confirm_url(string $token): string
{
    return newsletter_absolute_url('newsletter.php?action=confirm&token=' . rawurlencode($token));
}

function newsletter_unsubscribe_url(string $token): string
{
    return newsletter_absolute_url('newsletter.php?action=unsubscribe&token=' . rawurlencode($token));
}

/**
 * Absolute Basis für Links in Mails. Bevorzugt APP_URL/BASE_URL; ist beides
 * leer (Live-Konfiguration ohne APP_URL), wird der Host des aktuellen
 * Web-Requests verwendet. CLI-Aufrufe ohne Host bleiben relativ.
 */
function newsletter_base_url(): string
{
    $base = rtrim((string)BASE_URL, '/');
    if (preg_match('~^https?://~i', $base) === 1) {
        return $base;
    }

    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($host !== '' && preg_match('/^[A-Za-z0-9.\-]+(?::\d+)?$/', $host) === 1) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') === '443');
        return ($https ? 'https' : 'http') . '://' . $host . $base;
    }

    return $base;
}

/** Absolute URL für einen Pfad in einer Mail. */
function newsletter_absolute_url(string $path = ''): string
{
    return newsletter_base_url() . '/' . ltrim($path, '/');
}

/**
 * Ist der eigene Newsletter-Kanal vollständig genug?
 * Für den Versand über das eigene Postfach müssen Benutzer und Passwort
 * gesetzt sein; der Platzhalter aus der Vorlage zählt nicht als Passwort.
 */
function newsletter_mail_ready(): bool
{
    // Die Testläufe ersetzen den Transport durch einen Sammler. Dann gilt
    // der Kanal als simuliert; im normalen Betrieb zählt ausschließlich die
    // echte Konfiguration.
    if (is_callable($GLOBALS['nexus_mail_transport'] ?? null)) {
        return true;
    }
    // Der HTTP-Testserver überspringt den SMTP-Versand per Dry-Run. Dann ist
    // der Kanal simuliert und die Abläufe lassen sich ohne echte Zugangsdaten
    // prüfen; im Livebetrieb ist die Variable nie gesetzt.
    $dryRun = getenv('NEXUS_MAIL_DRY_RUN');
    if ($dryRun === '1' || $dryRun === 'true') {
        return true;
    }
    if (!nexus_mail_configured('newsletter')) {
        return false;
    }
    $cfg = nexus_mail_config('newsletter');
    $username = trim((string)($cfg['username'] ?? ''));
    $password = trim((string)($cfg['password'] ?? ''));
    return $username !== ''
        && $password !== ''
        && $password !== 'HIER_DAS_NEWSLETTER_PASSWORT';
}

/** Absenderadresse des Newsletter-Kanals (für Reply-To). */
function newsletter_from_address(): string
{
    $cfg = nexus_mail_config('newsletter');
    $from = trim((string)($cfg['from'] ?? ''));
    return filter_var($from, FILTER_VALIDATE_EMAIL) !== false ? $from : '';
}

/**
 * Gemeinsame Newsletter-Header. Reply-To und List-Id helfen Mailprogrammen,
 * die Mail als Newsletter einzuordnen; Precedence: bulk kennzeichnet
 * Massenmails. Die One-Click-Header kommen nur dort dazu, wo ein Token
 * tatsächlich existiert.
 */
function newsletter_common_headers(bool $bulk = false): array
{
    $headers = [];
    $from = newsletter_from_address();
    if ($from !== '') {
        $headers['Reply-To'] = $from;
    }
    $host = parse_url(newsletter_base_url(), PHP_URL_HOST);
    if (is_string($host) && preg_match('/^[A-Za-z0-9.\-]+$/', $host) === 1) {
        $headers['List-Id'] = APP_NAME . ' Newsletter <newsletter.' . $host . '>';
    }
    if ($bulk) {
        $headers['Precedence'] = 'bulk';
    }
    return $headers;
}

/** Header für sichtbare und One-Click-Abmeldung nach RFC 8058. */
function newsletter_unsubscribe_headers(string $url, bool $bulk = false): array
{
    $headers = newsletter_common_headers($bulk);
    $headers['List-Unsubscribe'] = '<' . $url . '>';
    $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
    return $headers;
}

/**
 * Nach einem fehlgeschlagenen Mailversand den vorherigen Zustand erhalten.
 * Eine neu angelegte pending-Zeile wird entfernt, damit in den Einstellungen nach einem
 * Reload kein falsches „Mail ist unterwegs“ stehen bleibt. War der Nutzer
 * vorher bereits abgemeldet oder wartete schon auf eine ältere Mail, werden
 * dessen Felder wiederhergestellt.
 */
function newsletter_restore_failed_subscription(int $userId, ?array $previous): void
{
    try {
        if ($previous === null) {
            dbq('DELETE FROM newsletter_subscribers WHERE user_id = ? AND status = "pending"', [$userId]);
            return;
        }
        dbq(
            'UPDATE newsletter_subscribers
                SET status = ?, email = ?, token = ?, consent_at = ?, consent_ip = ?,
                    last_mail_at = ?, confirmed_at = ?, unsubscribed_at = ?
              WHERE user_id = ? AND status = "pending"',
            [
                (string)$previous['status'],
                (string)$previous['email'],
                (string)$previous['token'],
                (string)$previous['consent_at'],
                $previous['consent_ip'],
                $previous['last_mail_at'] ?? null,
                $previous['confirmed_at'] ?: null,
                $previous['unsubscribed_at'] ?: null,
                $userId,
            ]
        );
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Zustand nach Mailfehler: ' . $e->getMessage());
    }
}

/**
 * Newsletter in den Einstellungen anfordern (Double-Opt-in).
 *
 * @return array{ok:bool,status:string,message:string}
 */
function newsletter_subscribe(int $userId, string $ip): array
{
    if (!newsletter_schema_ready()) {
        return [
            'ok'      => false,
            'status'  => 'error',
            'message' => 'Der Newsletter ist noch nicht eingerichtet (Datenbank-Migration fehlt).',
        ];
    }
    if (!newsletter_mail_ready()) {
        return [
            'ok'      => false,
            'status'  => 'error',
            'message' => 'Der Newsletter-Versand ist noch nicht eingerichtet. Bitte den Administrator informieren.',
        ];
    }

    try {
        $user = db_row(
            'SELECT id, username, email, is_active FROM users WHERE id = ?',
            [$userId]
        );
        if ($user === null || (int)$user['is_active'] !== 1) {
            return ['ok' => false, 'status' => 'error', 'message' => 'Konto nicht gefunden.'];
        }

        newsletter_cleanup_pending();
        $existing = newsletter_subscriber($userId);
        $previous = $existing;
        if ($existing !== null && $existing['status'] === 'active') {
            return [
                'ok'      => true,
                'status'  => 'active',
                'message' => 'Du bist bereits für den Newsletter angemeldet.',
            ];
        }

        $token = $existing['token'] ?? '';
        if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            $token = newsletter_token();
        }

        $email = (string)$user['email'];
        $ipBinary = newsletter_ip_binary($ip);

        if ($existing !== null) {
            // Anspruch atomar setzen: Nur eine Anfrage innerhalb des
            // Cooldowns darf eine neue Bestätigungsmail auslösen. Eine
            // abgemeldete Zeile ist bewusst sofort wieder anmeldbar.
            $claim = dbq(
                'UPDATE newsletter_subscribers
                    SET email = ?, status = "pending", token = ?, consent_at = NOW(),
                        consent_ip = ?, last_mail_at = NOW(), confirmed_at = NULL, unsubscribed_at = NULL
                  WHERE user_id = ?
                    AND (status = "unsubscribed" OR last_mail_at IS NULL
                         OR last_mail_at < DATE_SUB(NOW(), INTERVAL ' . NEWSLETTER_RESEND_COOLDOWN_SECONDS . ' SECOND))',
                [$email, $token, $ipBinary, $userId]
            );
            if ($claim->rowCount() !== 1) {
                $current = newsletter_subscriber($userId);
                if (($current['status'] ?? '') === 'active') {
                    return [
                        'ok'      => true,
                        'status'  => 'active',
                        'message' => 'Du bist bereits für den Newsletter angemeldet.',
                    ];
                }
                return [
                    'ok'      => true,
                    'status'  => 'pending',
                    'message' => 'Die Bestätigungsmail wurde gerade verschickt. Bitte prüfe dein Postfach und warte einen Moment, bevor du sie erneut anforderst.',
                ];
            }
        } else {
            try {
                dbq(
                    'INSERT INTO newsletter_subscribers
                        (user_id, email, status, token, consent_at, consent_ip, last_mail_at, confirmed_at, unsubscribed_at)
                     VALUES (?, ?, "pending", ?, NOW(), ?, NOW(), NULL, NULL)',
                    [$userId, $email, $token, $ipBinary]
                );
            } catch (PDOException $e) {
                // Zwei parallele Klicks: Die zweite Anfrage darf keine zweite
                // Mail auslösen; die erste hat die Zeile bereits angelegt.
                if ((string)$e->getCode() === '23000') {
                    return [
                        'ok'      => true,
                        'status'  => 'pending',
                        'message' => 'Die Bestätigungsmail wurde gerade verschickt. Bitte prüfe dein Postfach und warte einen Moment, bevor du sie erneut anforderst.',
                    ];
                }
                throw $e;
            }
        }

        if (!newsletter_send_confirmation($user, $token)) {
            newsletter_restore_failed_subscription($userId, $previous);
            return [
                'ok'      => false,
                'status'  => 'error',
                'message' => 'Die Bestätigungsmail konnte nicht versendet werden. Bitte prüfe die Mailkonfiguration oder versuche es später erneut.',
            ];
        }

        return [
            'ok'      => true,
            'status'  => 'pending',
            'message' => 'Fast geschafft: Wir haben dir eine Bestätigungsmail an ' . $user['email']
                . ' geschickt. Erst nach dem Klick auf den Link bist du angemeldet.',
        ];
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Anmeldung: ' . $e->getMessage());
        return [
            'ok'      => false,
            'status'  => 'error',
            'message' => 'Die Anmeldung konnte nicht gespeichert werden. Bitte versuche es später erneut.',
        ];
    }
}

/**
 * Status eines Bestätigungslinks, ohne etwas zu verändern.
 *
 * @return string pending|active|unsubscribed|expired|invalid
 */
function newsletter_confirm_status(string $token): string
{
    if (!newsletter_schema_ready() || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
        return 'invalid';
    }

    try {
        $row = db_row(
            'SELECT ns.user_id, ns.status, ns.consent_at
               FROM newsletter_subscribers ns
               JOIN users u ON u.id = ns.user_id
              WHERE ns.token = ? AND u.is_active = 1',
            [$token]
        );
        if ($row === null) {
            return 'invalid';
        }
        if ($row['status'] === 'active') {
            return 'active';
        }
        if ($row['status'] === 'unsubscribed') {
            return 'unsubscribed';
        }

        $consentAt = strtotime((string)$row['consent_at']);
        if ($consentAt === false || $consentAt < time() - NEWSLETTER_CONFIRM_TTL_DAYS * 86400) {
            return 'expired';
        }
        return 'pending';
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Bestätigungsstatus: ' . $e->getMessage());
        return 'invalid';
    }
}

/**
 * Bestätigung ausführen. Wird nur von einem POST auf der Bestätigungsseite
 * aufgerufen – ein reiner GET-Link darf das Abo nicht aktivieren.
 *
 * @param bool|null $welcomeQueued Wird nur beim Übergang pending → active
 *                                 gesetzt: true, wenn die Willkommensmail
 *                                 dauerhaft in die Warteschlange gestellt wurde.
 * @return string confirmed|already|unsubscribed|expired|invalid
 */
function newsletter_confirm(string $token, ?bool &$welcomeQueued = null): string
{
    $welcomeQueued = null;
    $status = newsletter_confirm_status($token);
    if ($status === 'invalid') {
        return 'invalid';
    }
    if ($status === 'active') {
        return 'already';
    }
    if ($status === 'unsubscribed') {
        return 'unsubscribed';
    }
    if ($status === 'expired') {
        return 'expired';
    }

    try {
        // Status und Update hängen am selben Token. Eine parallel erfolgte
        // Abmeldung kann so nicht überschrieben werden.
        $stmt = dbq(
            'UPDATE newsletter_subscribers
                SET status = "active", confirmed_at = NOW(), unsubscribed_at = NULL,
                    welcome_status = "pending", welcome_attempts = 0,
                    welcome_last_error = NULL, welcome_last_attempt_at = NULL,
                    welcome_next_attempt_at = NOW(), welcome_sent_at = NULL
              WHERE token = ? AND status = "pending"',
            [$token]
        );
        if ($stmt->rowCount() === 1) {
            // Der eigentliche Versand läuft im Worker. Damit bleibt die
            // Bestätigungsseite schnell und die Mail überlebt einen
            // fehlgeschlagenen SMTP-Versuch als dauerhaften Retry-Job.
            $welcomeQueued = true;
            return 'confirmed';
        }

        $after = newsletter_confirm_status($token);
        if ($after === 'active') {
            return 'already';
        }
        if ($after === 'unsubscribed') {
            return 'unsubscribed';
        }
        if ($after === 'expired') {
            return 'expired';
        }
        return 'invalid';
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter bestätigen: ' . $e->getMessage());
        return 'invalid';
    }
}

/**
 * Status eines Abmeldelinks, ohne etwas zu verändern.
 *
 * @return string pending|active|unsubscribed|invalid
 */
function newsletter_unsubscribe_status(string $token): string
{
    if (!newsletter_schema_ready() || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
        return 'invalid';
    }

    try {
        $status = db_val('SELECT status FROM newsletter_subscribers WHERE token = ?', [$token]);
        return is_string($status) ? $status : 'invalid';
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Abmeldestatus: ' . $e->getMessage());
        return 'invalid';
    }
}

/**
 * Entfernt eine Adresse aus allen Newsletter-Daten.
 *
 * Der Abonnenten-Datensatz wird abgemeldet und E-Mail sowie IP werden
 * geleert. Zusätzlich werden die Empfänger-Snapshots aller Kampagnen
 * bereinigt. Mit $rotateToken werden alte Bestätigungs- und Abmeldelinks
 * ungültig; die normale Abmeldung behält ihren Token für idempotente
 * Wiederholungen.
 */
function newsletter_forget_email(int $userId, string $email, bool $rotateToken = false): bool
{
    if (!newsletter_schema_ready()) {
        return false;
    }

    $email = mb_strtolower(trim($email));
    $baseSet = 'status = "unsubscribed", unsubscribed_at = NOW(), email = "",
                consent_ip = NULL, last_mail_at = NULL,
                welcome_status = NULL, welcome_last_error = NULL,
                welcome_next_attempt_at = NULL';

    $set = $baseSet;
    $params = [];
    if ($rotateToken) {
        $set .= ', token = ?';
        $params[] = newsletter_token();
    }
    $params[] = $userId;
    $removed = dbq(
        'UPDATE newsletter_subscribers SET ' . $set . ' WHERE user_id = ?',
        $params
    )->rowCount() > 0;

    if ($email !== '') {
        // Auch Altbestand mit derselben Adresse bereinigen, ohne dessen Token
        // zu verändern. Die Adresse darf danach in keiner Newsletter-Zeile
        // mehr stehen.
        $removed = dbq(
            'UPDATE newsletter_subscribers SET ' . $baseSet . '
              WHERE user_id <> ? AND LOWER(email) = ?',
            [$userId, $email]
        )->rowCount() > 0 || $removed;

        dbq(
            'UPDATE newsletter_campaign_recipients
                SET email = ""
              WHERE email <> "" AND (user_id = ? OR LOWER(email) = ?)',
            [$userId, $email]
        );
    }

    return $removed;
}

/**
 * Abmeldung ausführen. Wird von der Abmeldeseite per POST (CSRF) oder von
 * einem RFC-8058-One-Click-POST aufgerufen, nicht von einem reinen GET.
 * E-Mail und IP werden entfernt; Status und Abmeldezeitpunkt bleiben, damit
 * kein weiterer Versand erfolgt.
 *
 * @return string unsubscribed|already|invalid
 */
function newsletter_unsubscribe(string $token): string
{
    $status = newsletter_unsubscribe_status($token);
    if ($status === 'invalid') {
        return 'invalid';
    }
    if ($status === 'unsubscribed') {
        return 'already';
    }

    try {
        $subscriber = db_row(
            'SELECT user_id, email FROM newsletter_subscribers WHERE token = ?',
            [$token]
        );
        if ($subscriber === null) {
            return 'invalid';
        }
        if (newsletter_forget_email((int)$subscriber['user_id'], (string)$subscriber['email'])) {
            return 'unsubscribed';
        }
        return newsletter_unsubscribe_status($token) === 'unsubscribed' ? 'already' : 'invalid';
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter abmelden: ' . $e->getMessage());
        return 'invalid';
    }
}

/** Abmeldung aus dem Profil (ohne Token, dafür mit Login und CSRF). */
function newsletter_unsubscribe_user(int $userId): bool
{
    if (!newsletter_schema_ready()) {
        return false;
    }
    try {
        $subscriber = newsletter_subscriber($userId);
        if ($subscriber === null) {
            return false;
        }
        // Kein Datensatz bedeutet: Es gab nie ein Abo. Das Profil darf dann
        // keinen erfolgreichen Abmeldungszustand vortäuschen.
        return newsletter_forget_email($userId, (string)$subscriber['email']);
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter in den Einstellungen abmelden: ' . $e->getMessage());
        return false;
    }
}

/** Text aus einer Mailvorlage rendern (Fallback, falls Datei fehlt). */
function newsletter_render_template(string $name, array $replace, string $fallback): string
{
    $path = __DIR__ . '/mail-templates/' . basename($name);
    $template = @file_get_contents($path);
    if (!is_string($template) || trim($template) === '') {
        $template = $fallback;
    }
    return strtr($template, $replace);
}

/**
 * Willkommensmail nach der erfolgreichen Bestätigung.
 * Die Mail nennt die wichtigsten Inhalte und alle Wege zur Abmeldung.
 * Sie wird nur beim einmaligen Übergang pending → active gesendet.
 */
function newsletter_send_welcome(string $token): bool
{
    if (!newsletter_schema_ready() || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
        return false;
    }
    try {
        $user = db_row(
            'SELECT u.id, u.username, u.email
               FROM newsletter_subscribers ns
               JOIN users u ON u.id = ns.user_id
              WHERE ns.token = ? AND ns.status = "active" AND u.is_active = 1',
            [$token]
        );
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Willkommensmail laden: ' . $e->getMessage());
        return false;
    }
    if ($user === null) {
        return false;
    }

    $unsubscribeUrl = newsletter_unsubscribe_url($token);
    $replace = [
        '{{USERNAME}}'        => (string)$user['username'],
        '{{GAMES_URL}}'       => newsletter_absolute_url('games.php'),
        '{{PROFILE_URL}}'     => newsletter_absolute_url('settings.php#newsletter'),
        '{{UNSUBSCRIBE_URL}}' => $unsubscribeUrl,
        '{{PRIVACY_URL}}'     => newsletter_absolute_url('datenschutz.php'),
        '{{IMPRESSUM_URL}}'   => newsletter_absolute_url('impressum.php'),
        '{{APP_NAME}}'        => APP_NAME,
        '{{APP_URL}}'         => newsletter_base_url(),
    ];

    $textFallback = "Hallo {{USERNAME}},\n\n"
        . "willkommen beim Newsletter von {{APP_NAME}} – schön, dass du dabei bist.\n\n"
        . "Was dich erwartet:\n"
        . "- Neue Spiele, Features und Updates\n"
        . "- Aktionen, Events und Community-News\n"
        . "- Wichtige Hinweise, zum Beispiel zu Wartungsarbeiten\n\n"
        . "Jetzt spielen: {{GAMES_URL}}\n"
        . "Konto und Newsletter verwalten: {{PROFILE_URL}}\n\n"
        . "Tipp: Speichere die Absenderadresse dieser Mail in deinen Kontakten, "
        . "damit die Newsletter nicht im Spam-Ordner landen.\n\n"
        . "Du kannst den Newsletter jederzeit abbestellen:\n{{UNSUBSCRIBE_URL}}\n\n"
        . "Viele Grüße\n{{APP_NAME}}\n{{APP_URL}}\n\n"
        . "Datenschutz: {{PRIVACY_URL}}\nImpressum: {{IMPRESSUM_URL}}\n";

    $text = newsletter_render_template('newsletter-welcome.txt', $replace, $textFallback);

    $htmlReplace = [];
    foreach ($replace as $key => $value) {
        $htmlReplace[$key] = e($value);
    }
    $html = newsletter_render_template('newsletter-welcome.html', $htmlReplace, '');

    return nexus_send_mail(
        (string)$user['email'],
        'Willkommen beim Newsletter von ' . APP_NAME,
        $text,
        $html,
        'newsletter',
        newsletter_unsubscribe_headers($unsubscribeUrl)
    );
}

/**
 * Offene Willkommensjobs für die Admin-Sicht.
 *
 * @return list<array<string,mixed>>
 */
function newsletter_welcome_jobs(int $limit = 20): array
{
    if (!newsletter_schema_ready()) {
        return [];
    }
    $limit = max(1, min(100, $limit));
    try {
        return dbq(
            'SELECT ns.user_id, u.username, u.email, ns.welcome_status,
                    ns.welcome_attempts, ns.welcome_last_error,
                    ns.welcome_last_attempt_at, ns.welcome_next_attempt_at,
                    ns.welcome_sent_at
               FROM newsletter_subscribers ns
               JOIN users u ON u.id = ns.user_id
              WHERE ns.status = "active" AND u.is_active = 1
                AND ns.welcome_status IN ("pending", "failed", "sending")
              ORDER BY ns.welcome_status = "failed" DESC,
                       COALESCE(ns.welcome_next_attempt_at, "1970-01-01") ASC,
                       ns.user_id ASC
              LIMIT ' . $limit
        )->fetchAll();
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Willkommensjobs: ' . $e->getMessage());
        return [];
    }
}

/** Einen fehlgeschlagenen Willkommensjob für einen manuellen Retry einreihen. */
function newsletter_retry_welcome(int $userId): bool
{
    if (!newsletter_schema_ready() || $userId < 1) {
        return false;
    }
    try {
        $job = db_row(
            'SELECT user_id FROM newsletter_subscribers
              WHERE user_id = ? AND status = "active"
                AND welcome_status IN ("pending", "failed")',
            [$userId]
        );
        if ($job === null) {
            return false;
        }
        dbq(
            'UPDATE newsletter_subscribers
                SET welcome_status = "pending", welcome_attempts = 0,
                    welcome_last_error = NULL, welcome_next_attempt_at = NOW(),
                    welcome_sent_at = NULL
              WHERE user_id = ? AND status = "active"
                AND welcome_status IN ("pending", "failed")',
            [$userId]
        );
        return true;
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Willkommensretry: ' . $e->getMessage());
        return false;
    }
}

/**
 * Fällige Willkommensmails senden. Der Aufruf erfolgt aus dem Worker; die
 * Jobzeile wird vor dem SMTP-Versuch auf "sending" gesetzt. Ein abgebrochener
 * Lauf wird nach zehn Minuten als fehlgeschlagen erneut eingereiht und nie
 * blind als versendet markiert.
 *
 * @return array{ok:bool,message:string,sent:int,failed:int,processed:int}
 */
function newsletter_process_welcome_queue(int $limit = 10): array
{
    $out = ['ok' => true, 'message' => '', 'sent' => 0, 'failed' => 0, 'processed' => 0];
    if (!newsletter_schema_ready()) {
        $out['ok'] = false;
        $out['message'] = 'Newsletter-Schema unvollständig.';
        return $out;
    }
    if (!newsletter_mail_ready()) {
        $out['ok'] = false;
        $out['message'] = 'Newsletter-Mailkanal nicht eingerichtet.';
        return $out;
    }

    $limit = max(1, min(50, $limit));
    try {
        dbq(
            'UPDATE newsletter_subscribers
                SET welcome_status = "failed",
                    welcome_last_error = "Versandstatus unklar (Worker abgebrochen)",
                    welcome_next_attempt_at = DATE_ADD(NOW(), INTERVAL ' . NEWSLETTER_WELCOME_RETRY_MINUTES . ' MINUTE)
              WHERE welcome_status = "sending"
                AND welcome_last_attempt_at < DATE_SUB(NOW(), INTERVAL ' . NEWSLETTER_SEND_STALE_MINUTES . ' MINUTE)'
        );

        $rows = dbq(
            'SELECT ns.user_id, ns.token, ns.welcome_attempts
               FROM newsletter_subscribers ns
               JOIN users u ON u.id = ns.user_id
              WHERE ns.status = "active" AND u.is_active = 1
                AND ns.welcome_status IN ("pending", "failed")
                AND ns.welcome_next_attempt_at IS NOT NULL
                AND ns.welcome_next_attempt_at <= NOW()
              ORDER BY ns.welcome_next_attempt_at ASC, ns.user_id ASC
              LIMIT ' . $limit
        )->fetchAll();

        foreach ($rows as $row) {
            $userId = (int)$row['user_id'];
            $claim = dbq(
                'UPDATE newsletter_subscribers
                    SET welcome_status = "sending", welcome_last_attempt_at = NOW()
                  WHERE user_id = ? AND status = "active"
                    AND welcome_status IN ("pending", "failed")
                    AND welcome_next_attempt_at IS NOT NULL
                    AND welcome_next_attempt_at <= NOW()',
                [$userId]
            );
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $out['processed']++;

            if (newsletter_send_welcome((string)$row['token'])) {
                dbq(
                    'UPDATE newsletter_subscribers
                        SET welcome_status = "sent", welcome_sent_at = NOW(),
                            welcome_last_error = NULL, welcome_next_attempt_at = NULL
                      WHERE user_id = ? AND welcome_status = "sending"',
                    [$userId]
                );
                $out['sent']++;
                continue;
            }

            $attempts = (int)$row['welcome_attempts'] + 1;
            $exhausted = $attempts >= NEWSLETTER_WELCOME_MAX_ATTEMPTS;
            $nextAttempt = $exhausted
                ? null
                : date('Y-m-d H:i:s', time() + NEWSLETTER_WELCOME_RETRY_MINUTES * 60);
            dbq(
                'UPDATE newsletter_subscribers
                    SET welcome_status = "failed", welcome_attempts = ?,
                        welcome_last_error = ?, welcome_next_attempt_at = ?
                  WHERE user_id = ? AND welcome_status = "sending"',
                [
                    $attempts,
                    'Zustellung fehlgeschlagen; Details im Mail-Log.',
                    $nextAttempt,
                    $userId,
                ]
            );
            $out['failed']++;
        }

        $out['message'] = "Willkommensmails: {$out['sent']} versendet, {$out['failed']} fehlgeschlagen.";
        return $out;
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Willkommensqueue: ' . $e->getMessage());
        $out['ok'] = false;
        $out['message'] = 'Willkommensqueue konnte nicht verarbeitet werden. Bitte das PHP-Log prüfen.';
        return $out;
    }
}

/** Bestätigungsmail mit Double-Opt-in-Link verschicken. */
function newsletter_send_confirmation(array $user, string $token): bool
{
    $confirmUrl = newsletter_confirm_url($token);
    $unsubscribeUrl = newsletter_unsubscribe_url($token);

    $replace = [
        '{{USERNAME}}'        => (string)$user['username'],
        '{{CONFIRM_URL}}'     => $confirmUrl,
        '{{UNSUBSCRIBE_URL}}' => $unsubscribeUrl,
        '{{PRIVACY_URL}}'     => newsletter_absolute_url('datenschutz.php'),
        '{{IMPRESSUM_URL}}'   => newsletter_absolute_url('impressum.php'),
        '{{APP_NAME}}'        => APP_NAME,
        '{{APP_URL}}'         => newsletter_base_url(),
    ];

    $textFallback = "Hallo {{USERNAME}},\n\n"
        . "du möchtest den Newsletter von {{APP_NAME}} abonnieren.\n"
        . "Bitte öffne diesen Link und bestätige dort mit einem Klick:\n\n{{CONFIRM_URL}}\n\n"
        . "Der Bestätigungslink ist " . NEWSLETTER_CONFIRM_TTL_DAYS . " Tage gültig.\n"
        . "Erst nach dem Klick bist du angemeldet. Wenn du das nicht warst, klicke hier zum Abbrechen:\n"
        . "{{UNSUBSCRIBE_URL}}\n\n"
        . "Viele Grüße\n{{APP_NAME}}\n{{APP_URL}}\n\n"
        . "Datenschutz: {{PRIVACY_URL}}\nImpressum: {{IMPRESSUM_URL}}\n";

    $text = newsletter_render_template('newsletter-confirm.txt', $replace, $textFallback);

    $htmlReplace = [];
    foreach ($replace as $key => $value) {
        $htmlReplace[$key] = e($value);
    }
    // Fehlt die HTML-Vorlage, wird die Mail als reiner Text versendet.
    $html = newsletter_render_template('newsletter-confirm.html', $htmlReplace, '');

    return nexus_send_mail(
        (string)$user['email'],
        'Bitte bestätige dein Newsletter-Abo',
        $text,
        $html,
        'newsletter',
        newsletter_unsubscribe_headers($unsubscribeUrl)
    );
}

/**
 * Text- und HTML-Fassung eines Newsletters mit Abbestellfuß.
 *
 * @return array{text:string,html:string}
 */
function newsletter_campaign_content(string $body, string $unsubscribeUrl): array
{
    $body = trim(str_replace(["\r\n", "\r"], "\n", $body));
    $baseUrl = newsletter_base_url();
    $privacyUrl = newsletter_absolute_url('datenschutz.php');
    $impressumUrl = newsletter_absolute_url('impressum.php');

    $text = $body . "\n\n-- \n"
        . 'Du erhältst diese E-Mail, weil du den Newsletter von ' . APP_NAME . " abonniert hast.\n"
        . "Newsletter abbestellen: {$unsubscribeUrl}\n"
        . "Datenschutz: {$privacyUrl}\n"
        . "Impressum: {$impressumUrl}\n";

    // Fehlt die HTML-Vorlage, wird die Mail als reiner Text versendet.
    $html = newsletter_render_template('newsletter-campaign.html', [
        '{{CONTENT}}'         => nl2br(e($body), false),
        '{{UNSUBSCRIBE_URL}}' => e($unsubscribeUrl),
        '{{PRIVACY_URL}}'     => e($privacyUrl),
        '{{IMPRESSUM_URL}}'   => e($impressumUrl),
        '{{APP_NAME}}'        => e(APP_NAME),
        '{{APP_URL}}'         => e($baseUrl),
    ], '');

    return ['text' => $text, 'html' => $html];
}

/**
 * Kampagne in die asynchrone Warteschlange stellen.
 *
 * Der Admin-Request verschickt keine Mail mehr. Er legt die Kampagne und
 * einen Empfänger-Snapshot an; der CLI-Worker arbeitet die Zeilen in Batches
 * ab. Der Formular-Token wird erst nach erfolgreichem Commit verbraucht.
 *
 * @return array{ok:bool,message:string,campaign_id?:int,total?:int,sent?:int,failed?:int,queued?:bool}
 */
function newsletter_send_campaign(int $adminId, string $subject, string $body, string $sendToken): array
{
    if (!newsletter_schema_ready()) {
        return ['ok' => false, 'message' => 'Die Newsletter-Tabellen fehlen. Bitte die Migration einspielen.'];
    }
    if (!newsletter_mail_ready()) {
        return ['ok' => false, 'message' => 'Der Newsletter-Mailkanal ist nicht vollständig eingerichtet. Es wurde nichts versendet.'];
    }

    $sendToken = trim($sendToken);
    if (preg_match('/^[a-f0-9]{64}$/', $sendToken) !== 1) {
        return ['ok' => false, 'message' => 'Der Versandtoken fehlt oder ist ungültig. Bitte die Seite neu laden und erneut senden.'];
    }

    $subject = trim((string)preg_replace('/[\r\n]+/', ' ', $subject));
    $body = trim($body);

    if ($subject === '' || mb_strlen($subject) > NEWSLETTER_MAX_SUBJECT_LENGTH) {
        return ['ok' => false, 'message' => 'Bitte einen Betreff mit höchstens 190 Zeichen angeben.'];
    }
    if ($body === '') {
        return ['ok' => false, 'message' => 'Bitte einen Nachrichtentext eingeben.'];
    }
    if (newsletter_active_subscribers() === []) {
        return ['ok' => false, 'message' => 'Es gibt noch keine aktiven Newsletter-Abonnenten.'];
    }

    $pdo = db();
    $campaignId = 0;
    try {
        $pdo->beginTransaction();
        dbq(
            'INSERT INTO newsletter_campaigns
                (subject, body_text, send_token, status, created_by, created_at, recipients_total)
             VALUES (?, ?, ?, "queued", ?, NOW(), 0)',
            [$subject, $body, $sendToken, $adminId]
        );
        $campaignId = (int)$pdo->lastInsertId();

        // Snapshot der jetzt aktiven Empfänger. Spätere Abmeldungen werden
        // beim Worker zusätzlich gegen den aktuellen Status geprüft.
        $snapshot = dbq(
            'INSERT INTO newsletter_campaign_recipients (campaign_id, user_id, email)
             SELECT ?, ns.user_id, u.email
               FROM newsletter_subscribers ns
               JOIN users u ON u.id = ns.user_id
              WHERE ns.status = "active" AND u.is_active = 1
              ORDER BY ns.user_id',
            [$campaignId]
        );
        $total = $snapshot->rowCount();
        if ($total < 1) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Es gibt noch keine aktiven Newsletter-Abonnenten.'];
        }
        dbq('UPDATE newsletter_campaigns SET recipients_total = ? WHERE id = ?', [$total, $campaignId]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ((string)$e->getCode() === '23000') {
            return ['ok' => false, 'message' => 'Diese Kampagne wurde bereits in die Warteschlange gestellt. Es wurde nichts doppelt angelegt.'];
        }
        error_log('[GamingPlatform] Newsletter-Kampagne einreihen: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Die Kampagne konnte nicht eingereiht werden. Bitte das PHP-Log prüfen.'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[GamingPlatform] Newsletter-Kampagne einreihen: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Die Kampagne konnte nicht eingereiht werden. Bitte das PHP-Log prüfen.'];
    }

    newsletter_consume_send_token($sendToken);

    return [
        'ok'          => true,
        'queued'      => true,
        'campaign_id' => $campaignId,
        'total'       => $total,
        'sent'        => 0,
        'failed'      => 0,
        'message'     => "Newsletter für {$total} Empfänger in die Warteschlange gestellt. Der Worker versendet ihn in Batches.",
    ];
}

/**
 * Exklusiver Worker-Lock. Der Lock hängt an der DB-Verbindung und wird bei
 * einem Prozessabbruch automatisch freigegeben.
 */
function newsletter_worker_lock_acquire(): bool
{
    try {
        return (int)db_val('SELECT GET_LOCK(?, 0)', [NEWSLETTER_WORKER_LOCK]) === 1;
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Worker-Lock: ' . $e->getMessage());
        return false;
    }
}

function newsletter_worker_lock_release(): void
{
    try {
        dbq('SELECT RELEASE_LOCK(?)', [NEWSLETTER_WORKER_LOCK])->fetchColumn();
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Worker-Lock freigeben: ' . $e->getMessage());
    }
}

/** Abgebrochene Kampagnen wieder aufnehmen, ohne unklare Mails erneut zu senden. */
function newsletter_worker_recover_stale(): void
{
    $staleMinutes = NEWSLETTER_SEND_STALE_MINUTES;
    try {
        dbq(
            'UPDATE newsletter_campaign_recipients r
               JOIN newsletter_campaigns c ON c.id = r.campaign_id
                SET r.status = "uncertain",
                    r.last_error = "Worker abgebrochen; Zustellung unklar",
                    r.locked_at = NULL
              WHERE c.status = "sending"
                AND COALESCE(c.heartbeat_at, c.started_at, c.created_at) < DATE_SUB(NOW(), INTERVAL ' . $staleMinutes . ' MINUTE)
                AND r.status = "sending"'
        );
        dbq(
            'UPDATE newsletter_campaigns
                SET status = "queued", worker_token = NULL, heartbeat_at = NOW()
              WHERE status = "sending"
                AND COALESCE(heartbeat_at, started_at, created_at) < DATE_SUB(NOW(), INTERVAL ' . $staleMinutes . ' MINUTE)'
        );
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Worker-Recovery: ' . $e->getMessage());
    }
}

/**
 * Eine Kampagne beanspruchen und einen Batch abarbeiten.
 *
 * @return array{ok:bool,message:string,campaign_id?:int,status?:string,sent?:int,failed?:int,skipped?:int,pending?:int}
 */
function newsletter_worker_process_campaign(int $campaignId, int $batchSize = NEWSLETTER_WORKER_BATCH_SIZE): array
{
    $batchSize = max(1, min(100, $batchSize));
    $workerToken = bin2hex(random_bytes(16));

    $claim = dbq(
        'UPDATE newsletter_campaigns
            SET status = "sending", worker_token = ?, heartbeat_at = NOW(),
                started_at = COALESCE(started_at, NOW())
          WHERE id = ? AND status = "queued"',
        [$workerToken, $campaignId]
    );
    if ($claim->rowCount() !== 1) {
        return ['ok' => false, 'message' => 'Kampagne ist nicht (mehr) in der Warteschlange.'];
    }

    $sent = 0;
    $failed = 0;
    $skipped = 0;

    try {
        $pdo = db();
        $pdo->beginTransaction();
        $batch = dbq(
            'SELECT id FROM newsletter_campaign_recipients
              WHERE campaign_id = ? AND status = "pending"
              ORDER BY id ASC
              LIMIT ' . $batchSize . '
              FOR UPDATE',
            [$campaignId]
        )->fetchAll();
        if ($batch !== []) {
            $ids = array_map(static fn(array $row): int => (int)$row['id'], $batch);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            dbq(
                'UPDATE newsletter_campaign_recipients
                    SET status = "sending", locked_at = NOW()
                  WHERE id IN (' . $placeholders . ') AND status = "pending"',
                $ids
            );
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        error_log('[GamingPlatform] Newsletter-Batch beanspruchen: ' . $e->getMessage());
        dbq(
            'UPDATE newsletter_campaigns
                SET status = "queued", worker_token = NULL, heartbeat_at = NOW()
              WHERE id = ? AND status = "sending"',
            [$campaignId]
        );
        return ['ok' => false, 'message' => 'Batch konnte nicht beansprucht werden.'];
    }

    $batch = dbq(
        'SELECT r.id, r.user_id, r.email AS snapshot_email,
                ns.token, ns.status AS subscriber_status,
                u.email AS current_email, u.is_active
           FROM newsletter_campaign_recipients r
           LEFT JOIN newsletter_subscribers ns ON ns.user_id = r.user_id
           LEFT JOIN users u ON u.id = r.user_id
          WHERE r.campaign_id = ? AND r.status = "sending"
          ORDER BY r.id ASC',
        [$campaignId]
    )->fetchAll();

    $campaign = db_row('SELECT subject, body_text FROM newsletter_campaigns WHERE id = ?', [$campaignId]);
    if ($campaign === null) {
        return ['ok' => false, 'message' => 'Kampagne nicht gefunden.'];
    }

    foreach ($batch as $recipient) {
        $recipientId = (int)$recipient['id'];
        $email = trim((string)($recipient['current_email'] ?? ''));
        $token = (string)($recipient['token'] ?? '');
        $skipReason = '';

        if (empty($recipient['user_id']) || (int)($recipient['is_active'] ?? 0) !== 1) {
            $skipReason = 'Konto nicht mehr aktiv';
        } elseif (($recipient['subscriber_status'] ?? '') !== 'active') {
            $skipReason = 'Newsletter-Abo nicht mehr aktiv';
        } elseif (preg_match('/^[a-f0-9]{64}$/', $token) !== 1
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $skipReason = 'Empfängeradresse oder Token ungültig';
        }

        if ($skipReason !== '') {
            dbq(
                'UPDATE newsletter_campaign_recipients
                    SET status = "skipped", attempts = attempts + 1,
                        last_error = ?, locked_at = NULL
                  WHERE id = ? AND status = "sending"',
                [$skipReason, $recipientId]
            );
            $skipped++;
            dbq('UPDATE newsletter_campaigns SET heartbeat_at = NOW() WHERE id = ?', [$campaignId]);
            continue;
        }

        $unsubscribeUrl = newsletter_unsubscribe_url($token);
        $content = newsletter_campaign_content((string)$campaign['body_text'], $unsubscribeUrl);
        $ok = nexus_send_mail(
            $email,
            (string)$campaign['subject'],
            $content['text'],
            $content['html'],
            'newsletter',
            newsletter_unsubscribe_headers($unsubscribeUrl, true)
        );

        if ($ok) {
            dbq(
                'UPDATE newsletter_campaign_recipients
                    SET status = "sent", attempts = attempts + 1,
                        sent_at = NOW(), last_error = NULL, locked_at = NULL
                  WHERE id = ? AND status = "sending"',
                [$recipientId]
            );
            $sent++;
        } else {
            dbq(
                'UPDATE newsletter_campaign_recipients
                    SET status = "failed", attempts = attempts + 1,
                        last_error = "SMTP-Zustellung fehlgeschlagen", locked_at = NULL
                  WHERE id = ? AND status = "sending"',
                [$recipientId]
            );
            $failed++;
        }

        // Ein Batch kann durch SMTP-Zeitüberschreitungen länger als das
        // Stale-Fenster dauern. Deshalb den Heartbeat pro Mail erneuern.
        dbq('UPDATE newsletter_campaigns SET heartbeat_at = NOW() WHERE id = ?', [$campaignId]);
    }

    dbq('UPDATE newsletter_campaigns SET heartbeat_at = NOW() WHERE id = ?', [$campaignId]);

    $counts = db_row(
        'SELECT
            COALESCE(SUM(status = "sent"), 0) AS sent_count,
            COALESCE(SUM(status = "failed"), 0) AS failed_count,
            COALESCE(SUM(status = "skipped"), 0) AS skipped_count,
            COALESCE(SUM(status = "uncertain"), 0) AS uncertain_count,
            COALESCE(SUM(status IN ("pending", "sending")), 0) AS pending_count
           FROM newsletter_campaign_recipients
          WHERE campaign_id = ?',
        [$campaignId]
    );
    $totalSent = (int)($counts['sent_count'] ?? 0);
    $totalFailed = (int)($counts['failed_count'] ?? 0) + (int)($counts['uncertain_count'] ?? 0);
    $totalSkipped = (int)($counts['skipped_count'] ?? 0);
    $totalPending = (int)($counts['pending_count'] ?? 0);

    if ($totalPending > 0) {
        dbq(
            'UPDATE newsletter_campaigns
                SET status = "queued", worker_token = NULL, heartbeat_at = NOW(),
                    recipients_sent = ?, recipients_failed = ?, recipients_skipped = ?
              WHERE id = ?',
            [$totalSent, $totalFailed, $totalSkipped, $campaignId]
        );
        $status = 'queued';
    } else {
        $status = $totalFailed > 0
            ? ($totalSent > 0 ? 'partial' : 'failed')
            : ($totalSkipped > 0 && $totalSent > 0 ? 'partial' : ($totalSent > 0 ? 'sent' : 'failed'));
        dbq(
            'UPDATE newsletter_campaigns
                SET status = ?, worker_token = NULL,
                    sent_at = NOW(), finished_at = NOW(), heartbeat_at = NOW(),
                    recipients_sent = ?, recipients_failed = ?, recipients_skipped = ?
              WHERE id = ?',
            [$status, $totalSent, $totalFailed, $totalSkipped, $campaignId]
        );
    }

    return [
        'ok'          => true,
        'campaign_id' => $campaignId,
        'status'      => $status,
        'sent'        => $sent,
        'failed'      => $failed,
        'skipped'     => $skipped,
        'pending'     => $totalPending,
        'message'     => "Batch: {$sent} versendet, {$failed} fehlgeschlagen, {$skipped} übersprungen.",
    ];
}

/**
 * Worker-Lauf: Willkommensjobs und genau eine Kampagne (ein Batch) abarbeiten.
 * Der Plesk-Cron ruft dieses Skript jede Minute auf.
 *
 * @return array{ok:bool,message:string,campaign_id?:int,status?:string,sent?:int,failed?:int,skipped?:int,pending?:int,welcome?:array}
 */
function newsletter_worker_run(int $batchSize = NEWSLETTER_WORKER_BATCH_SIZE, ?int $campaignId = null): array
{
    if (!newsletter_schema_ready()) {
        return ['ok' => false, 'message' => 'Newsletter-Schema unvollständig.'];
    }
    if (!newsletter_mail_ready()) {
        return ['ok' => false, 'message' => 'Newsletter-Mailkanal nicht eingerichtet.'];
    }
    if (!newsletter_worker_lock_acquire()) {
        return ['ok' => false, 'message' => 'Ein anderer Worker-Lauf ist aktiv.'];
    }

    try {
        $welcome = newsletter_process_welcome_queue(10);
        newsletter_worker_recover_stale();

        if ($campaignId !== null) {
            $campaign = db_row(
                'SELECT id FROM newsletter_campaigns WHERE id = ? AND status = "queued"',
                [$campaignId]
            );
        } else {
            $campaign = db_row(
                'SELECT id FROM newsletter_campaigns WHERE status = "queued" ORDER BY id ASC LIMIT 1'
            );
        }

        if ($campaign === null) {
            return [
                'ok'      => true,
                'welcome' => $welcome,
                'message' => 'Keine Kampagne in der Warteschlange.',
            ];
        }

        $result = newsletter_worker_process_campaign((int)$campaign['id'], $batchSize);
        $result['welcome'] = $welcome;
        return $result;
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Worker: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Worker-Lauf fehlgeschlagen. Bitte das PHP-Log prüfen.'];
    } finally {
        newsletter_worker_lock_release();
    }
}

/**
 * Nur fehlgeschlagene Empfänger einer abgeschlossenen Kampagne erneut
 * einreihen. Bereits versendete Zeilen bleiben unangetastet; unklare
 * Zustellungen werden bewusst nicht automatisch wiederholt.
 *
 * @return array{ok:bool,message:string,retried?:int}
 */
function newsletter_retry_campaign(int $campaignId): array
{
    if (!newsletter_schema_ready() || $campaignId < 1) {
        return ['ok' => false, 'message' => 'Kampagne nicht gefunden.'];
    }
    $campaign = db_row('SELECT id, status FROM newsletter_campaigns WHERE id = ?', [$campaignId]);
    if ($campaign === null) {
        return ['ok' => false, 'message' => 'Kampagne nicht gefunden.'];
    }
    if (!in_array((string)$campaign['status'], ['partial', 'failed'], true)) {
        return ['ok' => false, 'message' => 'Nur teilweise oder vollständig fehlgeschlagene Kampagnen können wiederholt werden.'];
    }

    $pdo = db();
    try {
        $pdo->beginTransaction();
        $retry = dbq(
            'UPDATE newsletter_campaign_recipients
                SET status = "pending", last_error = NULL, locked_at = NULL
              WHERE campaign_id = ? AND status = "failed"',
            [$campaignId]
        );
        $count = $retry->rowCount();
        if ($count < 1) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Es gibt keine eindeutig fehlgeschlagenen Empfänger zum Wiederholen.'];
        }
        dbq(
            'UPDATE newsletter_campaigns
                SET status = "queued", worker_token = NULL, heartbeat_at = NOW(),
                    sent_at = NULL, finished_at = NULL,
                    recipients_failed = GREATEST(0, recipients_failed - ?)
              WHERE id = ?',
            [$count, $campaignId]
        );
        $pdo->commit();
        return [
            'ok'      => true,
            'retried' => $count,
            'message' => "{$count} fehlgeschlagene Empfänger erneut in die Warteschlange gestellt.",
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[GamingPlatform] Newsletter-Kampagnenretry: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Kampagne konnte nicht erneut eingereiht werden.'];
    }
}

/** Testmail an den angemeldeten Admin (ohne Abonnentenliste zu verändern). */
function newsletter_send_test(int $adminId, string $subject, string $body): array
{
    if (!newsletter_mail_ready()) {
        return ['ok' => false, 'message' => 'Der Newsletter-Mailkanal ist nicht vollständig eingerichtet. Es wurde nichts versendet.'];
    }

    $subject = trim((string)preg_replace('/[\r\n]+/', ' ', $subject));
    $body = trim($body);
    if ($subject === '' || $body === '') {
        return ['ok' => false, 'message' => 'Bitte Betreff und Nachrichtentext eingeben.'];
    }

    $user = db_row('SELECT id, username, email FROM users WHERE id = ?', [$adminId]);
    if ($user === null) {
        return ['ok' => false, 'message' => 'Admin-Konto nicht gefunden.'];
    }

    $subscriber = newsletter_subscriber($adminId);
    $unsubscribeUrl = $subscriber !== null && !empty($subscriber['token'])
        ? newsletter_unsubscribe_url((string)$subscriber['token'])
        : newsletter_absolute_url('settings.php#newsletter');

    $content = newsletter_campaign_content($body, $unsubscribeUrl);
    // Die Testmail trägt dieselben Listen-Header wie eine Kampagne. Ohne Abo
    // gibt es keinen Ein-Klick-Token; dann nur den sichtbaren Abmeldelink
    // anbieten, statt einen falschen One-Click-Header zu setzen.
    $headers = newsletter_common_headers(true);
    $headers['List-Unsubscribe'] = '<' . $unsubscribeUrl . '>';
    if ($subscriber !== null && !empty($subscriber['token'])) {
        $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
    }
    $ok = nexus_send_mail(
        (string)$user['email'],
        mb_substr('[Test] ' . $subject, 0, NEWSLETTER_MAX_SUBJECT_LENGTH),
        $content['text'],
        $content['html'],
        'newsletter',
        $headers
    );

    return [
        'ok'      => $ok,
        'message' => $ok
            ? 'Testmail an ' . $user['email'] . ' verschickt.'
            : 'Testmail konnte nicht verschickt werden. Bitte includes/mail-config.php und storage/logs/mail.log prüfen.',
    ];
}

/** Letzte Kampagnen für die Admin-Übersicht. */
function newsletter_campaigns(int $limit = 10): array
{
    if (!newsletter_schema_ready()) {
        return [];
    }
    $limit = max(1, min(50, $limit));
    try {
        return dbq(
            'SELECT id, subject, created_at, started_at, finished_at, sent_at, heartbeat_at,
                    status, recipients_total, recipients_sent, recipients_failed, recipients_skipped
               FROM newsletter_campaigns
              ORDER BY id DESC
              LIMIT ' . $limit
        )->fetchAll();
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Kampagnen: ' . $e->getMessage());
        return [];
    }
}
