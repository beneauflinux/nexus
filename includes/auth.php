<?php
/**
 * Authentifizierung: Sessions, Login/Logout, "Angemeldet bleiben",
 * Rate-Limiting und Current-User-Verwaltung.
 */

/**
 * Angemeldeten Benutzer laden (Session oder Remember-Me-Cookie).
 * Aktualisiert last_seen gedrosselt (max. 1x pro Minute).
 * Mit $reload = true wird derselbe Benutzer frisch aus der Datenbank geladen
 * (z. B. nach nachgetragenen Erfolgs-Belohnungen), ohne Session und Cookie
 * erneut zu prüfen.
 */
function current_user(bool $reload = false): ?array
{
    static $user = null;
    static $loaded = false;
    static $resolvedId = null;
    if ($loaded && !$reload) return $user;
    $firstLoad = !$loaded;
    $loaded = true;

    // 1) Session
    $userId = $firstLoad ? ($_SESSION['user_id'] ?? null) : $resolvedId;

    // 2) Remember-Me-Cookie
    if ($firstLoad && !$userId && !empty($_COOKIE['nexus_remember'])) {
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
    $resolvedId = (int)$userId;

    // Einzelne Spalten prüfen, damit auch eine teilweise eingespielte
    // Migration die Anmeldung nicht blockiert.
    $profileFields = implode(', ', [
        db_table_has_column('users', 'birthdate')
            ? 'u.birthdate' : 'NULL AS birthdate',
        db_table_has_column('users', 'terms_accepted_at')
            ? 'u.terms_accepted_at' : 'NULL AS terms_accepted_at',
        db_table_has_column('users', 'analytics_consent')
            ? 'u.analytics_consent' : '0 AS analytics_consent',
        db_table_has_column('users', 'game_autostart')
            ? 'u.game_autostart' : 'NULL AS game_autostart',
        db_table_has_column('users', 'game_quick_start')
            ? 'u.game_quick_start' : 'NULL AS game_quick_start',
        db_table_has_column('users', 'game_reduce_motion')
            ? 'u.game_reduce_motion' : 'NULL AS game_reduce_motion',
        db_table_has_column('users', 'calm_mode')
            ? 'u.calm_mode' : '0 AS calm_mode',
        db_table_has_column('users', 'inventory_visibility')
            ? 'u.inventory_visibility' : '"all" AS inventory_visibility',
        db_table_has_column('users', 'showcase_visibility')
            ? 'u.showcase_visibility' : '"all" AS showcase_visibility',
    ]);

    // LEFT JOIN: Konten ohne user_stats-Zeile (z. B. von Hand angelegte Admins)
    // sollen sich anmelden können, statt in einer Login-Schleife zu landen.
    $user = db_row(
        'SELECT u.id, u.username, u.email, u.avatar, u.created_at, u.last_seen, u.is_active, u.role,
                ' . $profileFields . ',
                COALESCE(s.total_points, 0) AS total_points,
                COALESCE(s.points_spent, 0) AS points_spent,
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
        if ($firstLoad) unset($_SESSION['user_id']);
        $user = null;
        return null;
    }

    // Fehlende Statistik-Zeile nachziehen, damit Punkte/XP künftig ankommen.
    if ($user['stats_id'] === null) {
        ensure_user_stats((int)$userId);
        $user['stats_id'] = $userId;
    }

    // Ausgerüstete Shop-Artikel einmal pro Request laden. Das hält
    // avatar_html() und die Navbar ohne zusätzliche Abfragen pro Anzeige aktuell.
    $user['cosmetics'] = store_equipped((int)$userId);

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
            . '<style>body{background:#101114;color:#f2f3f5;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;display:grid;place-items:center;min-height:100vh;margin:0}'
            . '.box{max-width:520px;text-align:center;padding:40px;border:1px solid #2a2d35;border-radius:10px;background:#1d2026}h1{color:#36d399;margin-top:0}a{color:#58a6ff}</style></head>'
            . '<body><div class="box"><h1>Kein Zugriff</h1>'
            . '<p>Dieser Bereich ist Administratoren vorbehalten.</p>'
            . '<p><a href="' . e(BASE_URL . '/index.php') . '">&larr; Zur Startseite</a></p></div></body></html>');
    }
}

/**
 * Rücksprungziel aus dem aktuellen Request (POST vor GET), nur intern.
 * Arrays und fremde Ziele ergeben null.
 */
function request_redirect_path(): ?string
{
    $raw = $_POST['redirect'] ?? null;
    if (!is_string($raw)) $raw = $_GET['redirect'] ?? '';
    return is_string($raw) ? safe_redirect_path($raw) : null;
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

/**
 * Sind Sperrgrund und Sperrende migriert?
 *
 * Die Anmeldung bleibt auch mit einer teilweise eingespielten Migration
 * nutzbar; dann gilt weiterhin die alte stille Sperre.
 */
function user_block_columns_ready(): bool
{
    return db_table_has_column('users', 'blocked_reason')
        && db_table_has_column('users', 'blocked_until');
}

/** Enddatum einer Sperre als TT.MM.JJJJ ('' wenn keins hinterlegt ist). */
function user_block_end_date($until): string
{
    $raw = substr((string)$until, 0, 10);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) !== 1) return '';
    return $m[3] . '.' . $m[2] . '.' . $m[1];
}

/**
 * Hebt eine abgelaufene Sperre auf.
 *
 * Die Bedingung steht im UPDATE, damit ein parallel gesetzter neuer Grund
 * nicht überschrieben wird. true = die Sperre wurde wirklich aufgehoben.
 */
function user_block_lift_expired(int $userId): bool
{
    if ($userId <= 0 || !user_block_columns_ready()) return false;
    return dbq(
        'UPDATE users
            SET is_active = 1, blocked_reason = NULL, blocked_until = NULL
          WHERE id = ? AND is_active = 0
            AND blocked_until IS NOT NULL AND blocked_until <= NOW()',
        [$userId]
    )->rowCount() === 1;
}

/**
 * Meldung für ein gesperrtes Konto.
 *
 * Nur nach erfolgreicher Passwortprüfung aufrufen: Der Grund darf nicht an
 * Fremde gelangen, die nur einen Benutzernamen kennen.
 */
function user_block_login_message(array $user): string
{
    $reason = trim((string)($user['blocked_reason'] ?? ''));
    $until = user_block_end_date($user['blocked_until'] ?? null);
    // Der Grund ist freier Text. Ein fehlender Schlusspunkt würde sonst mit
    // dem nächsten Satz zusammenlaufen.
    if ($reason !== '' && preg_match('/[.!?]$/u', $reason) !== 1) $reason .= '.';

    $message = 'Dein Konto ist gesperrt.';
    $message .= $reason !== ''
        ? ' Grund: ' . $reason
        : ' Ein Grund ist nicht hinterlegt.';
    $message .= $until !== ''
        ? ' Die Sperre endet am ' . $until . '.'
        : ' Die Sperre ist unbefristet.';
    $message .= ' Bei Fragen wende dich an das Team.';

    return $message;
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
            // Gemeinsame Bereinigung für Abmeldung und E-Mail-Änderung. Der
            // Token wird hier rotiert, damit alte Links nicht weiter gelten.
            $newsletterRemoved = newsletter_forget_email($userId, $oldEmail, true);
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

/**
 * Stand der Benutzername-Änderungen eines Kontos.
 *
 * @return array{ready:bool,changes:int,free:bool,price:int}
 */
function account_username_change_state(int $userId): array
{
    $ready = db_table_has_column('users', 'username_changes');
    $changes = $ready
        ? (int)(db_val('SELECT username_changes FROM users WHERE id = ?', [$userId]) ?? 0)
        : 0;

    return [
        'ready' => $ready,
        'changes' => $changes,
        'free' => $changes === 0,
        'price' => store_username_change_price(),
    ];
}

/**
 * Benutzername nach Passwortprüfung ändern.
 *
 * Die erste Änderung ist kostenlos; jede weitere kostet den im Admin-Shop
 * konfigurierten Preis. Punkte und Name werden in einer Transaktion geändert,
 * damit ein ungültiger oder bereits vergebener Name nie Punkte kostet.
 *
 * @return array{ok:bool,message:string,username?:string,free?:bool,price?:int}
 */
function account_change_username(int $userId, string $newUsername, string $currentPassword): array
{
    $newUsername = trim($newUsername);

    if (!db_table_has_column('users', 'username_changes')) {
        return ['ok' => false, 'message' => 'Die Funktion ist noch nicht verfügbar (Datenbank-Migration fehlt).'];
    }

    $user = db_row('SELECT username, password_hash FROM users WHERE id = ?', [$userId]);
    if ($user === null || !password_verify($currentPassword, (string)$user['password_hash'])) {
        return ['ok' => false, 'message' => 'Das aktuelle Passwort ist falsch.'];
    }
    if (preg_match('/^[A-Za-z0-9_]{3,20}$/u', $newUsername) !== 1) {
        return ['ok' => false, 'message' => 'Der Benutzername muss 3–20 Zeichen lang sein und darf nur Buchstaben, Zahlen und Unterstriche enthalten.'];
    }
    if ($newUsername === (string)$user['username']) {
        return ['ok' => false, 'message' => 'Das ist bereits dein Benutzername.'];
    }
    if (db_val('SELECT id FROM users WHERE username = ? AND id <> ?', [$newUsername, $userId]) !== null) {
        return ['ok' => false, 'message' => 'Dieser Benutzername ist bereits vergeben.'];
    }

    $pdo = db();
    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare('SELECT username, username_changes FROM users WHERE id = ? FOR UPDATE');
        $stmt->execute([$userId]);
        $locked = $stmt->fetch();
        if (!$locked) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Konto nicht gefunden.'];
        }
        if ($newUsername === (string)$locked['username']) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Das ist bereits dein Benutzername.'];
        }

        $changes = (int)$locked['username_changes'];
        $free = $changes === 0;
        $price = $free ? 0 : store_username_change_price();

        if (!$free) {
            $spend = spend_points($pdo, $userId, $price, 'Benutzername ändern');
            if (empty($spend['ok'])) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => (string)($spend['error'] ?? 'Die Punkte konnten nicht abgebucht werden.')];
            }
        }

        $update = $pdo->prepare('UPDATE users SET username = ?, username_changes = username_changes + 1 WHERE id = ?');
        $update->execute([$newUsername, $userId]);
        if ($update->rowCount() !== 1) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Der Benutzername konnte nicht gespeichert werden.'];
        }

        $pdo->commit();
        return [
            'ok' => true,
            'message' => $free
                ? 'Benutzername geändert. Deine kostenlose Änderung ist damit verbraucht.'
                : 'Benutzername geändert. ' . nf($price) . ' Punkte wurden abgebucht.',
            'username' => $newUsername,
            'free' => $free,
            'price' => $price,
        ];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] Benutzername ändern: ' . $e->getMessage());
        return [
            'ok' => false,
            'message' => (string)$e->getCode() === '23000'
                ? 'Dieser Benutzername ist bereits vergeben.'
                : 'Der Benutzername konnte nicht geändert werden. Bitte versuche es später erneut.',
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] Benutzername ändern: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Der Benutzername konnte nicht geändert werden. Bitte versuche es später erneut.'];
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
