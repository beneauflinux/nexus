<?php
/**
 * Passwort-Reset (Logik ohne UI)
 * ============================================================================
 * Gespeichert wird nur der SHA-256-Hash des Tokens. Ein Token gilt 60 Minuten
 * und lässt sich genau einmal einlösen. Anfragen sind pro E-Mail-Adresse und
 * pro IP gedrosselt; die Antwort nach außen ist immer dieselbe, damit sich
 * keine Konten aufspüren lassen.
 */

declare(strict_types=1);

const PASSWORD_RESET_TTL_MINUTES = 60;
const PASSWORD_RESET_MAX_PER_EMAIL_HOUR = 3;
const PASSWORD_RESET_MAX_PER_IP_HOUR = 10;

/** Fester Bcrypt-Hash für die Laufzeit-Angleichung bei unbekannten Adressen. */
const PASSWORD_RESET_DUMMY_HASH = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';

/** Abgelaufene Zeilen aufräumen (gleiches Muster wie cleanup_login_attempts). */
function password_reset_cleanup(): void
{
    try {
        dbq('DELETE FROM password_resets WHERE expires_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Reset-Aufräumen: ' . $e->getMessage());
    }
}

/** IP als VARBINARY(16) (IPv4/IPv6); null bei ungültiger Adresse. */
function password_reset_ip_binary(string $ip): ?string
{
    $ip = trim($ip);
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return null;
    }
    $packed = @inet_pton($ip);
    return is_string($packed) ? $packed : null;
}

/**
 * Reset anfordern.
 *
 * Gibt true zurück, wenn eine Mail rausging. false bedeutet: unbekannte
 * Adresse, Drosselung oder Versandfehler – nach außen bleibt die Antwort
 * trotzdem identisch.
 */
function password_reset_request(string $email, string $ip): bool
{
    $email = mb_strtolower(trim($email));

    try {
        password_reset_cleanup();

        $user = db_row(
            'SELECT id, username, email FROM users
              WHERE LOWER(email) = ? AND is_active = 1',
            [$email]
        );

        if (!$user) {
            // Gleiche Rechenzeit wie bei einem existierenden Konto.
            password_verify($email, PASSWORD_RESET_DUMMY_HASH);
            return false;
        }

        $userId = (int)$user['id'];

        $recentForEmail = (int)db_val(
            'SELECT COUNT(*) FROM password_resets
              WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)',
            [$userId]
        );
        if ($recentForEmail >= PASSWORD_RESET_MAX_PER_EMAIL_HOUR) {
            nexus_mail_log('Reset für ' . nexus_mail_mask_address($email) . ' gedrosselt (E-Mail-Limit)');
            return false;
        }

        $ipBinary = password_reset_ip_binary($ip);
        if ($ipBinary !== null) {
            $recentForIp = (int)db_val(
                'SELECT COUNT(*) FROM password_resets
                  WHERE request_ip = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)',
                [$ipBinary]
            );
            if ($recentForIp >= PASSWORD_RESET_MAX_PER_IP_HOUR) {
                nexus_mail_log('Reset für ' . nexus_mail_mask_address($email) . ' gedrosselt (IP-Limit)');
                return false;
            }
        }

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);

        // Ältere offene Links werden ungültig, sobald ein neuer angefordert wird.
        dbq(
            'UPDATE password_resets SET used_at = NOW()
              WHERE user_id = ? AND used_at IS NULL',
            [$userId]
        );
        dbq(
            'INSERT INTO password_resets (user_id, token_hash, created_at, expires_at, request_ip)
             VALUES (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? MINUTE), ?)',
            [$userId, $tokenHash, PASSWORD_RESET_TTL_MINUTES, $ipBinary]
        );

        $link = url('password-reset-confirm.php?token=' . $token);
        $mail = password_reset_mail($user, $link);
        $sent = nexus_send_mail($user['email'], $mail['subject'], $mail['text'], $mail['html']);

        if (!$sent) {
            // Ohne zugestellte Mail soll der Token nicht das Kontingent verbrauchen.
            dbq('DELETE FROM password_resets WHERE token_hash = ?', [$tokenHash]);
        }

        return $sent;
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Passwort-Reset: ' . $e->getMessage());
        nexus_mail_log('Passwort-Reset fehlgeschlagen: ' . $e->getMessage());
        return false;
    }
}

/**
 * Gültigen Reset-Datensatz zu einem Token laden (null = ungültig,
 * abgelaufen, benutzt oder Konto inaktiv).
 */
function password_reset_find(string $token): ?array
{
    if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
        return null;
    }

    try {
        return db_row(
            'SELECT pr.id, pr.user_id, pr.expires_at, u.username, u.email
               FROM password_resets pr
               JOIN users u ON u.id = pr.user_id
              WHERE pr.token_hash = ?
                AND pr.used_at IS NULL
                AND pr.expires_at > NOW()
                AND u.is_active = 1',
            [hash('sha256', $token)]
        );
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Reset-Token prüfen: ' . $e->getMessage());
        return null;
    }
}

/**
 * Neues Passwort setzen und Token verbrauchen.
 *
 * Gibt die Benutzer-ID zurück oder null, wenn der Token nicht (mehr) gilt
 * oder das Passwort abgelehnt wird. $reason nennt den Grund:
 * "same_password", "too_short" oder "error".
 * Beendet alle "Angemeldet bleiben"-Sitzungen und räumt Login-Sperren auf.
 */
function password_reset_consume(string $token, string $newPassword, ?string &$reason = null): ?int
{
    $reason = null;

    if (strlen($newPassword) < 8) {
        $reason = 'too_short';
        return null;
    }

    $found = password_reset_find($token);
    if ($found === null) {
        return null;
    }

    $pdo = db();
    try {
        $pdo->beginTransaction();

        $row = db_row(
            'SELECT id, user_id FROM password_resets
              WHERE id = ? AND used_at IS NULL AND expires_at > NOW()
              FOR UPDATE',
            [(int)$found['id']]
        );
        if ($row === null) {
            $pdo->rollBack();
            return null;
        }

        $userId = (int)$row['user_id'];

        // Das vergessene Passwort darf nicht einfach wieder gesetzt werden.
        $currentHash = db_val('SELECT password_hash FROM users WHERE id = ?', [$userId]);
        if (is_string($currentHash) && password_verify($newPassword, $currentHash)) {
            $reason = 'same_password';
            $pdo->rollBack();
            return null;
        }

        dbq(
            'UPDATE users SET password_hash = ? WHERE id = ?',
            [password_hash($newPassword, PASSWORD_DEFAULT), $userId]
        );
        dbq('UPDATE password_resets SET used_at = NOW() WHERE id = ?', [(int)$row['id']]);
        dbq('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL', [$userId]);
        dbq('DELETE FROM remember_tokens WHERE user_id = ?', [$userId]);

        $account = db_row('SELECT username, email FROM users WHERE id = ?', [$userId]);
        if ($account !== null) {
            $identities = array_unique([
                mb_strtolower((string)$account['username']),
                mb_strtolower((string)$account['email']),
            ]);
            foreach ($identities as $identity) {
                dbq('DELETE FROM login_attempts WHERE username = ?', [$identity]);
            }
        }

        $pdo->commit();
        return $userId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[GamingPlatform] Passwort-Reset einlösen: ' . $e->getMessage());
        $reason = 'error';
        return null;
    }
}

/**
 * Betreff, Text und HTML der Reset-Mail aus den Templates bauen.
 *
 * @return array{subject:string,text:string,html:?string}
 */
function password_reset_mail(array $user, string $link): array
{
    $base = __DIR__ . '/mail-templates/password-reset';
    $textTemplate = @file_get_contents($base . '.txt');
    $htmlTemplate = @file_get_contents($base . '.html');

    $replace = [
        '{{USERNAME}}' => (string)($user['username'] ?? ''),
        '{{LINK}}'     => $link,
        '{{MINUTES}}'  => (string)PASSWORD_RESET_TTL_MINUTES,
        '{{APP_NAME}}' => APP_NAME,
        '{{APP_URL}}'  => rtrim((string)APP_URL, '/'),
    ];

    if (!is_string($textTemplate) || trim($textTemplate) === '') {
        $textTemplate = "Hallo {{USERNAME}},\n\n"
            . "du hast ein neues Passwort für dein {{APP_NAME}}-Konto angefordert.\n"
            . "Öffne diesen Link, um es zu setzen:\n\n{{LINK}}\n\n"
            . "Der Link ist {{MINUTES}} Minuten gültig und kann nur einmal verwendet werden.\n"
            . "Wenn du das nicht angefordert hast, ignoriere diese E-Mail.\n\n"
            . "{{APP_NAME}}\n{{APP_URL}}\n";
    }

    $text = strtr($textTemplate, $replace);

    $html = null;
    if (is_string($htmlTemplate) && trim($htmlTemplate) !== '') {
        $htmlReplace = [];
        foreach ($replace as $key => $value) {
            $htmlReplace[$key] = e($value);
        }
        $html = strtr($htmlTemplate, $htmlReplace);
    }

    return [
        'subject' => 'Neues Passwort für dein ' . APP_NAME . '-Konto',
        'text'    => $text,
        'html'    => $html,
    ];
}
