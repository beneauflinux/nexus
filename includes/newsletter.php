<?php
/**
 * Newsletter: Double-Opt-in, Abmeldung und Versand
 * ============================================================================
 * Angemeldet wird ausschließlich im Profil – nicht bei der Registrierung.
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
const NEWSLETTER_SEND_LOCK = 'nexus_newsletter_send';

/** Sind Tabellen und Härtungsspalten vorhanden? */
function newsletter_schema_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    if (!db_table_exists('newsletter_subscribers') || !db_table_exists('newsletter_campaigns')) {
        return $ready = false;
    }

    $required = [
        'newsletter_subscribers' => ['last_mail_at'],
        'newsletter_campaigns'   => ['send_token', 'status'],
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
            'SELECT user_id, email, status, token, consent_at, consent_ip, last_mail_at, confirmed_at, unsubscribed_at, created_at, updated_at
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
 * @return array{total:int,active:int,pending:int,unsubscribed:int}
 */
function newsletter_stats(): array
{
    $out = ['total' => 0, 'active' => 0, 'pending' => 0, 'unsubscribed' => 0];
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
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Statistik: ' . $e->getMessage());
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
 * Eine neu angelegte pending-Zeile wird entfernt, damit im Profil nach einem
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
 * Newsletter im Profil anfordern (Double-Opt-in).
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
 * @param bool|null $welcomeSent Wird nur beim Übergang pending → active
 *                               gesetzt: true, wenn die Willkommensmail
 *                               angenommen wurde, sonst false.
 * @return string confirmed|already|unsubscribed|expired|invalid
 */
function newsletter_confirm(string $token, ?bool &$welcomeSent = null): string
{
    $welcomeSent = null;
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
                SET status = "active", confirmed_at = NOW(), unsubscribed_at = NULL
              WHERE token = ? AND status = "pending"',
            [$token]
        );
        if ($stmt->rowCount() === 1) {
            // Das Abo bleibt auch dann aktiv, wenn die Willkommensmail
            // scheitert; der Fehler wird im Mail-Log festgehalten.
            $welcomeSent = newsletter_send_welcome($token);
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
        $stmt = dbq(
            'UPDATE newsletter_subscribers
                SET status = "unsubscribed", unsubscribed_at = NOW(), email = "",
                    consent_ip = NULL, last_mail_at = NULL
              WHERE token = ? AND status IN ("pending", "active")',
            [$token]
        );
        if ($stmt->rowCount() === 1) {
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
        $stmt = dbq(
            'UPDATE newsletter_subscribers
                SET status = "unsubscribed", unsubscribed_at = NOW(), email = "",
                    consent_ip = NULL, last_mail_at = NULL
              WHERE user_id = ?',
            [$userId]
        );
        // Kein Datensatz bedeutet: Es gab nie ein Abo. Das Profil darf dann
        // keinen erfolgreichen Abmeldungszustand vortäuschen.
        return $stmt->rowCount() > 0;
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter im Profil abmelden: ' . $e->getMessage());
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
        '{{PROFILE_URL}}'     => newsletter_absolute_url('profile.php#newsletter'),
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
        . "Profil und Newsletter verwalten: {{PROFILE_URL}}\n\n"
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
 * Newsletter an alle aktiven Abonnenten verschicken.
 *
 * @return array{ok:bool,message:string,campaign_id?:int,total?:int,sent?:int,failed?:int}
 */
/**
 * Exklusiver, datenbankweiter Versand-Lock. Er verhindert, dass zwei
 * Admin-Sitzungen gleichzeitig dieselbe Empfängerliste versenden. Der Lock
 * hängt an der DB-Verbindung und wird bei einem Prozessabbruch automatisch
 * freigegeben.
 */
function newsletter_send_lock_acquire(): bool
{
    try {
        return (int)db_val('SELECT GET_LOCK(?, 0)', [NEWSLETTER_SEND_LOCK]) === 1;
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Versand-Lock: ' . $e->getMessage());
        return false;
    }
}

function newsletter_send_lock_release(): void
{
    try {
        dbq('SELECT RELEASE_LOCK(?)', [NEWSLETTER_SEND_LOCK])->fetchColumn();
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Versand-Lock freigeben: ' . $e->getMessage());
    }
}

function newsletter_send_campaign(int $adminId, string $subject, string $body, string $sendToken): array
{
    if (!newsletter_send_lock_acquire()) {
        return ['ok' => false, 'message' => 'Ein anderer Newsletter-Versand läuft noch. Bitte warte, bis er abgeschlossen ist, und prüfe dann die Kampagnenliste.'];
    }
    try {
        return newsletter_send_campaign_unlocked($adminId, $subject, $body, $sendToken);
    } finally {
        newsletter_send_lock_release();
    }
}

/** Interne Versandlogik; der öffentliche Einstieg hält den Versand-Lock. */
function newsletter_send_campaign_unlocked(int $adminId, string $subject, string $body, string $sendToken): array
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

    // Ein abgebrochener Lauf darf nicht dauerhaft alle weiteren blockieren;
    // nach zehn Minuten gilt er als fehlgeschlagen. Ein frischer "sending"-
    // Lauf blockiert dagegen einen zweiten Start (z. B. nach einem Timeout).
    dbq(
        'UPDATE newsletter_campaigns
            SET status = "failed", sent_at = NOW(), send_token = NULL
          WHERE status = "sending"
            AND created_at < DATE_SUB(NOW(), INTERVAL ' . NEWSLETTER_SEND_STALE_MINUTES . ' MINUTE)'
    );
    $running = db_val(
        'SELECT id FROM newsletter_campaigns
          WHERE status = "sending"
          ORDER BY id DESC LIMIT 1'
    );
    if ($running !== null) {
        return ['ok' => false, 'message' => 'Ein anderer Newsletter-Versand läuft noch. Bitte warte, bis er abgeschlossen ist, und prüfe dann die Kampagnenliste.'];
    }

    $subscribers = newsletter_active_subscribers();
    if ($subscribers === []) {
        return ['ok' => false, 'message' => 'Es gibt noch keine aktiven Newsletter-Abonnenten.'];
    }

    $total = count($subscribers);
    try {
        dbq(
            'INSERT INTO newsletter_campaigns
                (subject, body_text, send_token, status, created_by, created_at, recipients_total)
             VALUES (?, ?, ?, "sending", ?, NOW(), ?)',
            [$subject, $body, $sendToken, $adminId, $total]
        );
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') {
            return ['ok' => false, 'message' => 'Diese Kampagne wurde bereits gestartet. Es wurde keine weitere Mail versendet.'];
        }
        error_log('[GamingPlatform] Newsletter-Kampagne anlegen: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Die Kampagne konnte nicht angelegt werden. Bitte das PHP-Log prüfen.'];
    }

    $campaignId = (int)db()->lastInsertId();
    // Ab dem angelegten Kampagnendatensatz ist der Formular-Token verbraucht.
    newsletter_consume_send_token($sendToken);
    $sent = 0;
    $failed = 0;

    try {
        foreach ($subscribers as $subscriber) {
            $unsubscribeUrl = newsletter_unsubscribe_url((string)$subscriber['token']);
            $content = newsletter_campaign_content($body, $unsubscribeUrl);

            $ok = nexus_send_mail(
                (string)$subscriber['email'],
                $subject,
                $content['text'],
                $content['html'],
                'newsletter',
                newsletter_unsubscribe_headers($unsubscribeUrl, true)
            );
            if ($ok) {
                $sent++;
                dbq('UPDATE newsletter_campaigns SET recipients_sent = recipients_sent + 1 WHERE id = ?', [$campaignId]);
            } else {
                $failed++;
                dbq('UPDATE newsletter_campaigns SET recipients_failed = recipients_failed + 1 WHERE id = ?', [$campaignId]);
            }
        }

        $status = $failed === 0 ? 'sent' : ($sent > 0 ? 'partial' : 'failed');
        dbq(
            'UPDATE newsletter_campaigns
                SET status = ?, sent_at = NOW(), recipients_sent = ?, recipients_failed = ?
              WHERE id = ?',
            [$status, $sent, $failed, $campaignId]
        );

        return [
            'ok'          => $failed === 0,
            'campaign_id' => $campaignId,
            'total'       => $total,
            'sent'        => $sent,
            'failed'      => $failed,
            'message'     => $failed === 0
                ? "Newsletter an {$sent} Abonnenten verschickt."
                : "{$sent} von {$total} Mails verschickt, {$failed} fehlgeschlagen. Details stehen in storage/logs/mail.log.",
        ];
    } catch (Throwable $e) {
        // Ein Abbruch bleibt sichtbar und wird nicht als erfolgreicher
        // Versand ausgegeben. Bereits versendete Mails werden gezählt.
        $status = $sent > 0 ? 'partial' : 'failed';
        try {
            dbq(
                'UPDATE newsletter_campaigns
                    SET status = ?, sent_at = NOW(), recipients_sent = ?, recipients_failed = ?
                  WHERE id = ?',
                [$status, $sent, $failed, $campaignId]
            );
        } catch (Throwable $finalizeError) {
            error_log('[GamingPlatform] Newsletter-Abbruch speichern: ' . $finalizeError->getMessage());
        }
        error_log('[GamingPlatform] Newsletter-Versand: ' . $e->getMessage());
        return [
            'ok'          => false,
            'campaign_id' => $campaignId,
            'total'       => $total,
            'sent'        => $sent,
            'failed'      => $failed,
            'message'     => "Der Versand wurde unterbrochen ({$sent} von {$total} Mails verschickt). Bitte die Kampagnenzahlen und storage/logs/mail.log prüfen.",
        ];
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
        : newsletter_absolute_url('profile.php');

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
            'SELECT id, subject, created_at, sent_at, status, recipients_total, recipients_sent, recipients_failed
               FROM newsletter_campaigns
              ORDER BY id DESC
              LIMIT ' . $limit
        )->fetchAll();
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Newsletter-Kampagnen: ' . $e->getMessage());
        return [];
    }
}
