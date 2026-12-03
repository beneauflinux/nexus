<?php
/**
 * Authentifizierung: Sessions, Login/Logout, "Angemeldet bleiben",
 * Rate-Limiting und Current-User-Verwaltung.
 */

/**
 * Angemeldeten Benutzer laden (Session oder Remember-Me-Cookie).
 * Aktualisiert last_seen gedrosselt (max. 1x pro Minute).
 */
function current_user(): ?array
{
    static $user = null;
    static $loaded = false;
    if ($loaded) return $user;
    $loaded = true;

    // 1) Session
    $userId = $_SESSION['user_id'] ?? null;

    // 2) Remember-Me-Cookie
    if (!$userId && !empty($_COOKIE['nexus_remember'])) {
        $cookie = $_COOKIE['nexus_remember'];
        if (preg_match('/^[a-f0-9]{16}:[a-f0-9]{64}$/', $cookie)) {
            [$selector, $validator] = explode(':', $cookie);
            $row = db_row(
                'SELECT rt.user_id, rt.token_hash, rt.expires_at, u.username
                   FROM remember_tokens rt JOIN users u ON u.id = rt.user_id
                  WHERE rt.selector = ? AND rt.expires_at > NOW()',
                [$selector]
            );
            if ($row && hash_equals($row['token_hash'], hash('sha256', $validator))) {
                $userId = (int)$row['user_id'];
                // Rotation: neuen Validator erzeugen
                $newValidator = bin2hex(random_bytes(32));
                dbq(
                    'UPDATE remember_tokens SET token_hash = ? WHERE selector = ?',
                    [hash('sha256', $newValidator), $selector]
                );
                set_remember_cookie($selector . ':' . $newValidator);
                $_SESSION['user_id'] = $userId;
            } else {
                // Ungültiger Cookie → weg damit
                setcookie('nexus_remember', '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
            }
        } else {
            setcookie('nexus_remember', '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
        }
    }

    if (!$userId) return null;

    // Einzelne Spalten prüfen, damit auch eine teilweise eingespielte
    // Migration die Anmeldung nicht blockiert.
    $consentFields = implode(', ', [
        db_table_has_column('users', 'birthdate')
            ? 'u.birthdate' : 'NULL AS birthdate',
        db_table_has_column('users', 'terms_accepted_at')
            ? 'u.terms_accepted_at' : 'NULL AS terms_accepted_at',
        db_table_has_column('users', 'analytics_consent')
            ? 'u.analytics_consent' : '0 AS analytics_consent',
    ]);

    // LEFT JOIN: Konten ohne user_stats-Zeile (z. B. von Hand angelegte Admins)
    // sollen sich anmelden können, statt in einer Login-Schleife zu landen.
    $user = db_row(
        'SELECT u.id, u.username, u.email, u.avatar, u.created_at, u.last_seen, u.is_active, u.role,
                ' . $consentFields . ',
                COALESCE(s.total_points, 0) AS total_points,
                COALESCE(s.total_xp, 0) AS total_xp,
                COALESCE(s.level, 1) AS level,
                COALESCE(s.games_played, 0) AS games_played,
                COALESCE(s.wins, 0) AS wins,
                COALESCE(s.losses, 0) AS losses,
                COALESCE(s.draws, 0) AS draws,
                s.user_id AS stats_id
           FROM users u LEFT JOIN user_stats s ON s.user_id = u.id
          WHERE u.id = ? AND u.is_active = 1',
        [$userId]
    );
    if (!$user) {
        unset($_SESSION['user_id']);
        return null;
    }

    // Fehlende Statistik-Zeile nachziehen, damit Punkte/XP künftig ankommen.
    if ($user['stats_id'] === null) {
        ensure_user_stats((int)$userId);
        $user['stats_id'] = $userId;
    }

    // Online-Status gedrosselt aktualisieren
    if (empty($_SESSION['last_seen_updated']) || time() - $_SESSION['last_seen_updated'] > 60) {
        dbq('UPDATE users SET last_seen = NOW() WHERE id = ?', [$userId]);
        $_SESSION['last_seen_updated'] = time();
    }

    return $user;
}

/**
 * Stellt sicher, dass ein Konto eine user_stats-Zeile hat.
 * Ältere/importierte Konten (typisch: der erste Admin) haben oft keine.
 */
function ensure_user_stats(int $userId): void
{
    dbq('INSERT IGNORE INTO user_stats (user_id) VALUES (?)', [$userId]);
}

/** Ist jemand eingeloggt? */
function is_logged_in(): bool
{
    return current_user() !== null;
}

/** Hat der angemeldete Nutzer Admin-Rechte? */
function is_admin(): bool
{
    $u = current_user();
    return $u !== null && (($u['role'] ?? 'user') === 'admin');
}

/**
 * Admin erzwingen (für Admin-Panel-Seiten und Admin-Aktionen).
 * Gäste werden zum Login weitergeleitet, eingeloggte Nicht-Admins
 * sehen eine neutrale "Kein Zugriff"-Seite (HTTP 403).
 */
function require_admin(): void
{
    if (!is_logged_in()) {
        require_login();
        return;
    }
    if (!is_admin()) {
        if (is_api_request()) {
            json_error('Kein Zugriff. Dieser Bereich ist Administratoren vorbehalten.', 403);
        }
        http_response_code(403);
        die('<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Kein Zugriff</title>'
            . '<style>body{background:#0b0d14;color:#e6e8f0;font-family:system-ui,sans-serif;display:grid;place-items:center;min-height:100vh;margin:0}'
            . '.box{max-width:520px;text-align:center;padding:40px}h1{color:#8b5cf6}a{color:#22d3ee}</style></head>'
            . '<body><div class="box"><h1>&#128274; Kein Zugriff</h1>'
            . '<p>Dieser Bereich ist Administratoren vorbehalten.</p>'
            . '<p><a href="' . e(BASE_URL . '/index.php') . '">&larr; Zur Startseite</a></p></div></body></html>');
    }
}

/** Login erzwingen (für Dashboard, Freunde, API-Endpunkte) */
function require_login(): void
{
    if (!is_logged_in()) {
        if (is_api_request()) {
            json_error('Nicht eingeloggt. Bitte melde dich an.', 401);
        }
        redirect('login.php?redirect=' . urlencode($_SERVER['REQUEST_URI'] ?? 'dashboard.php'));
    }
}

/** AJAX-Erkennung */
function is_api_request(): bool
{
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    return str_contains($_SERVER['REQUEST_URI'] ?? '', '/api/')
        || str_contains($accept, 'application/json');
}

/** Remember-Me-Cookie setzen */
function set_remember_cookie(string $value): void
{
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    setcookie('nexus_remember', $value, [
        'expires'  => time() + REMEMBER_ME_DAYS * 86400,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** Benutzer einloggen: Session-Regeneration + Remember-Me-Token */
function login_user(int $userId, bool $remember = false): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
    $_SESSION['last_seen_updated'] = time();
    ensure_user_stats($userId);

    if ($remember) {
        $selector   = bin2hex(random_bytes(8));
        $validator  = bin2hex(random_bytes(32));
        dbq(
            'INSERT INTO remember_tokens (user_id, selector, token_hash, expires_at)
             VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? DAY))',
            [$userId, $selector, hash('sha256', $validator), REMEMBER_ME_DAYS]
        );
        set_remember_cookie($selector . ':' . $validator);
    }

    dbq('UPDATE users SET last_seen = NOW() WHERE id = ?', [$userId]);
}

/** Ausloggen: Session + Remember-Me löschen */
function logout_user(): void
{
    // Alle Remember-Tokens des Users entfernen
    if (!empty($_SESSION['user_id'])) {
        dbq('DELETE FROM remember_tokens WHERE user_id = ?', [$_SESSION['user_id']]);
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'domain'   => $p['domain'],
            'secure'   => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => 'Lax',
        ]);
    }
    session_destroy();
}

/**
 * E-Mail-Adresse eines Kontos nach Passwortprüfung ändern.
 *
 * Ein bestehendes Newsletter-Abo wird beendet und die alte Adresse aus der
 * Abonnenten-Tabelle und aus den Kampagnen-Snapshots entfernt. Offene
 * Passwort-Reset-Links werden ungültig.
 *
 * @return array{ok:bool,message:string,email?:string,newsletter_removed:bool}
 */
function account_change_email(int $userId, string $newEmail, string $currentPassword): array
{
    $newEmail = mb_strtolower(trim($newEmail));
    $user = db_row('SELECT email, password_hash FROM users WHERE id = ?', [$userId]);

    if ($user === null || !password_verify($currentPassword, (string)$user['password_hash'])) {
        return ['ok' => false, 'message' => 'Das aktuelle Passwort ist falsch.', 'newsletter_removed' => false];
    }
    if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || strlen($newEmail) > 190) {
        return ['ok' => false, 'message' => 'Bitte gib eine gültige E-Mail-Adresse ein.', 'newsletter_removed' => false];
    }
    $oldEmail = mb_strtolower(trim((string)$user['email']));
    if ($newEmail === $oldEmail) {
        return ['ok' => false, 'message' => 'Das ist bereits deine E-Mail-Adresse.', 'newsletter_removed' => false];
    }
    if (db_val('SELECT id FROM users WHERE LOWER(email) = ? AND id <> ?', [$newEmail, $userId]) !== null) {
        return ['ok' => false, 'message' => 'Diese E-Mail-Adresse wird bereits verwendet.', 'newsletter_removed' => false];
    }

    $pdo = db();
    $newsletterRemoved = false;
    try {
        $pdo->beginTransaction();
        dbq('UPDATE users SET email = ? WHERE id = ?', [$newEmail, $userId]);

        if (newsletter_schema_ready()) {
            $subscriber = newsletter_subscriber($userId);
            if ($subscriber !== null) {
                $newToken = newsletter_token();
                $stmt = dbq(
                    'UPDATE newsletter_subscribers
                        SET status = "unsubscribed", unsubscribed_at = NOW(), email = "", token = ?,
                            consent_ip = NULL, last_mail_at = NULL,
                            welcome_status = NULL, welcome_last_error = NULL,
                            welcome_next_attempt_at = NULL
                      WHERE user_id = ? OR LOWER(email) = ?',
                    [$newToken, $userId, $oldEmail]
                );
                $newsletterRemoved = $stmt->rowCount() > 0;
            }

            // Die Kampagnen speichern die Empfängeradresse als Snapshot. Auch
            // dort darf die alte Adresse nach der Änderung nicht stehen bleiben.
            if ($oldEmail !== '') {
                dbq(
                    'UPDATE newsletter_campaign_recipients
                        SET email = ""
                      WHERE email <> "" AND (user_id = ? OR LOWER(email) = ?)',
                    [$userId, $oldEmail]
                );
            }
        }

        // Ein alter Reset-Link darf nach der Adressänderung nicht mehr gelten.
        if (db_table_exists('password_resets')) {
            dbq(
                'UPDATE password_resets SET used_at = NOW()
                  WHERE user_id = ? AND used_at IS NULL',
                [$userId]
            );
        }

        $pdo->commit();
        return [
            'ok' => true,
            'email' => $newEmail,
            'newsletter_removed' => $newsletterRemoved,
            'message' => $newsletterRemoved
                ? 'E-Mail-Adresse geändert. Dein Newsletter-Abo wurde beendet und die alte Adresse entfernt. Bitte melde dich mit der neuen Adresse neu für den Newsletter an.'
                : 'E-Mail-Adresse geändert.',
        ];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[GamingPlatform] E-Mail-Adresse ändern: ' . $e->getMessage());
        return [
            'ok' => false,
            'message' => (string)$e->getCode() === '23000'
                ? 'Diese E-Mail-Adresse wird bereits verwendet.'
                : 'Die E-Mail-Adresse konnte nicht geändert werden. Bitte versuche es später erneut.',
            'newsletter_removed' => false,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[GamingPlatform] E-Mail-Adresse ändern: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Die E-Mail-Adresse konnte nicht geändert werden. Bitte versuche es später erneut.', 'newsletter_removed' => false];
    }
}

// ---------------------------------------------------------------- Rate-Limiting

/**
 * Alte Fehlversuche entfernen (älter als ein Tag).
 *
 * Läuft bei jedem Login-Versuch, nicht nur beim Protokollieren eines neuen
 * Fehlversuchs – sonst blieben die Zeilen liegen, solange niemand mehr ein
 * falsches Passwort eingibt.
 */
function cleanup_login_attempts(): void
{
    dbq('DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
}

/** Prüfen, ob Login für IP/Username aktuell gesperrt ist. Gibt verbleibende Sekunden zurück (0 = erlaubt). */
function login_lock_remaining(string $ip, string $identity): int
{
    cleanup_login_attempts();

    $row = db_val(
        'SELECT COUNT(*) FROM login_attempts
          WHERE ip = ? AND (username = ? OR username = "")
            AND attempted_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)',
        [$ip, $identity, LOGIN_LOCK_MINUTES]
    );
    if ((int)$row < LOGIN_MAX_ATTEMPTS) return 0;
    $oldest = db_val(
        'SELECT MIN(attempted_at) FROM login_attempts
          WHERE ip = ? AND (username = ? OR username = "")
            AND attempted_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)',
        [$ip, $identity, LOGIN_LOCK_MINUTES]
    );
    $unlockAt = strtotime((string)$oldest) + LOGIN_LOCK_MINUTES * 60;
    return max(1, $unlockAt - time());
}

/** Fehlversuch protokollieren (Aufräumen erledigt login_lock_remaining()). */
function log_login_attempt(string $ip, string $identity): void
{
    dbq('INSERT INTO login_attempts (ip, username, attempted_at) VALUES (?, ?, NOW())', [$ip, $identity]);
}

/** Erfolgreiche Versuche des Nutzers löschen */
function clear_login_attempts(string $ip, string $identity): void
{
    dbq('DELETE FROM login_attempts WHERE ip = ? AND username = ?', [$ip, $identity]);
}
