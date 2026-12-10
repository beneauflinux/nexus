<?php
/**
 * Kontaktanfragen: Themen, Validierung, Spam-Bremse, Speicherung und Aufräumen.
 */

declare(strict_types=1);

const CONTACT_MIN_SECONDS = 2;
const CONTACT_MAX_PER_HOUR = 3;
const CONTACT_MIN_INTERVAL_SECONDS = 60;
const CONTACT_IP_RETENTION_DAYS = 30;
const CONTACT_DONE_RETENTION_DAYS = 180;
const CONTACT_MAX_RETENTION_DAYS = 365;

/** Erlaubte Themen des Kontaktformulars. */
function contact_topics(): array
{
    return [
        'general' => 'Allgemeine Frage',
        'account' => 'Konto & Anmeldung',
        'privacy' => 'Datenschutz',
        'tech'    => 'Technik / Fehler',
        'other'   => 'Sonstiges',
    ];
}

function contact_topic_label(string $topic): string
{
    $topics = contact_topics();
    return $topics[$topic] ?? 'Allgemeine Frage';
}

function contact_status_label(string $status): string
{
    return match ($status) {
        'read'  => 'Gelesen',
        'done'  => 'Erledigt',
        default => 'Neu',
    };
}

function contact_status_class(string $status): string
{
    return match ($status) {
        'read'  => 'badge-medium',
        'done'  => 'badge-easy',
        default => 'badge-hard',
    };
}

/** Ist die Tabelle vorhanden? Schützt Seiten vor einem Fehler vor der Migration. */
function contact_schema_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        db_val('SELECT COUNT(*) FROM contact_requests');
        return $ready = true;
    } catch (Throwable $e) {
        return $ready = false;
    }
}

/** Pseudonymer IP-Hash für die Spam-Bremse – die Rohadresse wird nicht gespeichert. */
function contact_ip_hash(): string
{
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    return $ip === '' ? '' : hash('sha256', $ip);
}

/** Honeypot: Dieses Feld ist für Menschen unsichtbar und muss leer bleiben. */
function contact_is_spam(array $post): bool
{
    return trim((string)($post['website'] ?? '')) !== '';
}

/** Wurde das Formular zu schnell abgeschickt? */
function contact_time_trap_failed(): bool
{
    $started = (int)($_SESSION['contact_started_at'] ?? 0);
    return $started <= 0 || (time() - $started) < CONTACT_MIN_SECONDS;
}

/**
 * Serverseitige Prüfung der Formularwerte.
 *
 * @return array{data: array<string,mixed>, errors: list<string>}
 */
function contact_validate(array $post, ?array $user): array
{
    $topics = contact_topics();
    $name = trim((string)($post['name'] ?? ''));
    $email = trim((string)($post['email'] ?? ''));
    $topic = trim((string)($post['topic'] ?? ''));
    $subject = trim((string)($post['subject'] ?? ''));
    $message = trim((string)($post['message'] ?? ''));
    $privacy = !empty($post['privacy']);
    $errors = [];

    // Steuerzeichen entfernen, Zeilenumbrüche im Betreff zu Leerzeichen machen.
    $name = trim((string)preg_replace('/\s+/u', ' ', $name));
    $subject = trim((string)preg_replace('/[\r\n\t]+/', ' ', $subject));

    if ($name === '') {
        $errors[] = 'Bitte gib deinen Namen an.';
    } elseif (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
        $errors[] = 'Der Name muss zwischen 2 und 120 Zeichen lang sein.';
    }

    if ($email === '') {
        $errors[] = 'Bitte gib deine E-Mail-Adresse an.';
    } elseif (mb_strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Bitte gib eine gültige E-Mail-Adresse an.';
    }

    if (!isset($topics[$topic])) {
        $errors[] = 'Bitte wähle ein Thema.';
    }

    if ($subject === '') {
        $errors[] = 'Bitte gib einen Betreff an.';
    } elseif (mb_strlen($subject) < 3 || mb_strlen($subject) > 160) {
        $errors[] = 'Der Betreff muss zwischen 3 und 160 Zeichen lang sein.';
    }

    if ($message === '') {
        $errors[] = 'Bitte schreibe deine Nachricht.';
    } elseif (mb_strlen($message) < 20 || mb_strlen($message) > 5000) {
        $errors[] = 'Die Nachricht muss zwischen 20 und 5000 Zeichen lang sein.';
    }

    if (!$privacy) {
        $errors[] = 'Bitte bestätige die Datenschutzerklärung.';
    }

    return [
        'data' => [
            'user_id' => $user ? (int)$user['id'] : null,
            'name'    => $name,
            'email'   => $email,
            'topic'   => isset($topics[$topic]) ? $topic : 'general',
            'subject' => $subject,
            'message' => $message,
            'privacy' => $privacy,
        ],
        'errors' => $errors,
    ];
}

/** Grund für eine Sperre oder null, wenn die Anfrage erlaubt ist. */
function contact_rate_limit_reason(string $ipHash): ?string
{
    if ($ipHash === '' || !contact_schema_ready()) {
        return null;
    }

    $lastHour = (int)db_val(
        'SELECT COUNT(*) FROM contact_requests
          WHERE ip_hash = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)',
        [$ipHash]
    );
    if ($lastHour >= CONTACT_MAX_PER_HOUR) {
        return 'Du hast in der letzten Stunde bereits mehrere Anfragen gesendet. '
            . 'Bitte warte etwas oder schreibe direkt an ' . LEGAL_EMAIL . '.';
    }

    $lastMinute = (int)db_val(
        'SELECT COUNT(*) FROM contact_requests
          WHERE ip_hash = ? AND created_at >= DATE_SUB(NOW(), INTERVAL '
        . CONTACT_MIN_INTERVAL_SECONDS . ' SECOND)',
        [$ipHash]
    );
    if ($lastMinute > 0) {
        return 'Bitte warte eine Minute, bevor du eine weitere Anfrage sendest.';
    }

    return null;
}

/** Anfrage speichern und die neue ID zurückgeben. */
function contact_create(array $data): int
{
    dbq(
        'INSERT INTO contact_requests
            (user_id, name, email, topic, subject, message, ip_hash, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())',
        [
            $data['user_id'] ?? null,
            (string)$data['name'],
            (string)$data['email'],
            (string)$data['topic'],
            (string)$data['subject'],
            (string)$data['message'],
            contact_ip_hash(),
        ]
    );

    return (int)db()->lastInsertId();
}

/**
 * Best-effort-Benachrichtigung an den Betreiber.
 * Die Mail enthält bewusst nur ID und Admin-Link, keine Kontaktdaten oder
 * Nachricht. Ein Mailfehler darf die gespeicherte Anfrage nicht verhindern.
 */
function contact_notify_admin(int $id): bool
{
    if ($id <= 0) {
        return false;
    }

    $body = "Neue Kontaktanfrage #{$id}.\n\n"
        . "Im Admin-Bereich ansehen:\n"
        . url('admin/kontakt.php?id=' . $id) . "\n";

    return nexus_send_mail(
        LEGAL_EMAIL,
        'Neue Kontaktanfrage #' . $id,
        $body
    );
}

/**
 * Alte IP-Hashes leeren und alte Anfragen löschen.
 * Erledigte Anfragen: 180 Tage, alle übrigen: spätestens 365 Tage.
 *
 * @return array{ips: int, deleted: int}
 */
function contact_cleanup(bool $force = false): array
{
    static $last = null;
    if (!$force && $last !== null) {
        return $last;
    }
    if (!contact_schema_ready()) {
        return $last = ['ips' => 0, 'deleted' => 0];
    }

    try {
        $ips = dbq(
            "UPDATE contact_requests
                SET ip_hash = ''
              WHERE ip_hash <> ''
                AND created_at < DATE_SUB(NOW(), INTERVAL "
            . CONTACT_IP_RETENTION_DAYS . ' DAY)'
        )->rowCount();

        $deletedDone = dbq(
            "DELETE FROM contact_requests
              WHERE status = 'done'
                AND handled_at IS NOT NULL
                AND handled_at < DATE_SUB(NOW(), INTERVAL "
            . CONTACT_DONE_RETENTION_DAYS . ' DAY)'
        )->rowCount();

        $deletedOld = dbq(
            "DELETE FROM contact_requests
              WHERE created_at < DATE_SUB(NOW(), INTERVAL "
            . CONTACT_MAX_RETENTION_DAYS . ' DAY)'
        )->rowCount();

        return $last = ['ips' => $ips, 'deleted' => $deletedDone + $deletedOld];
    } catch (Throwable $e) {
        error_log('[Kontakt] Aufräumen fehlgeschlagen: ' . $e->getMessage());
        return $last = ['ips' => 0, 'deleted' => 0];
    }
}

/** Anzahl der noch nicht geöffneten Anfragen für die Admin-Navigation. */
function contact_new_count(): int
{
    if (!contact_schema_ready()) {
        return 0;
    }
    try {
        return (int)db_val("SELECT COUNT(*) FROM contact_requests WHERE status = 'new'");
    } catch (Throwable $e) {
        return 0;
    }
}
