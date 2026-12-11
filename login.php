<?php
require_once __DIR__ . '/includes/init.php';

if (is_logged_in()) redirect('dashboard.php');

$error = '';
$identity = '';

// Rücksprungziel (z. B. die Premium-Paywall eines Spiels) einmal prüfen und
// über Fehlversuche und das Formular hinweg erhalten.
$redirectPath = request_redirect_path();

if (($_GET['age'] ?? '') === 'blocked') {
    $error = 'Dein Account wurde gesperrt und gelöscht, da die Nutzung erst ab 18 Jahren möglich ist.';
}
if (($_GET['err'] ?? '') === 'csrf') {
    $error = 'Deine Sitzung ist abgelaufen. Bitte melde dich erneut an.';
}

$notice = '';
if (($_GET['deleted'] ?? '') === '1') {
    $notice = 'Dein Konto und alle zugehörigen Daten wurden sofort und endgültig gelöscht.';
}
if (($_GET['reset'] ?? '') === '1') {
    $notice = 'Dein Passwort wurde geändert. Bitte melde dich mit dem neuen Passwort an.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Abgelaufenes Token nicht als rohe JSON-Antwort ausliefern, sondern zum
    // Formular zurück (inkl. gewünschtem Ziel), damit eine lesbare Meldung erscheint.
    if (!csrf_valid()) {
        $back = 'login.php?err=csrf';
        if ($redirectPath !== null) {
            $back .= '&redirect=' . urlencode($redirectPath);
        }
        redirect($back);
    }

    $identity = trim($_POST['identity'] ?? '');
    $password = $_POST['password'] ?? '';
    $remember = !empty($_POST['remember']);
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

    // --- Rate-Limiting ---
    $lockRemaining = login_lock_remaining($ip, mb_strtolower($identity));
    if ($lockRemaining > 0) {
        $mins = (int)ceil($lockRemaining / 60);
        $error = "Zu viele fehlgeschlagene Anmeldeversuche. Bitte warte {$mins} Minute(n).";
    } else {
        // Gesperrte Konten werden mitgeladen, damit der Grund erst nach der
        // Passwortprüfung erscheint. Vorher bleibt die Meldung neutral.
        $blockReady = user_block_columns_ready();
        $blockSelect = $blockReady
            ? ', blocked_reason, blocked_until, (blocked_until IS NOT NULL AND blocked_until <= NOW()) AS block_expired'
            : ', NULL AS blocked_reason, NULL AS blocked_until, 0 AS block_expired';
        $user = db_row(
            'SELECT id, password_hash, is_active' . $blockSelect . '
               FROM users
              WHERE (LOWER(username) = ? OR LOWER(email) = ?)',
            [mb_strtolower($identity), mb_strtolower($identity)]
        );

        if ($user && password_verify($password, (string)$user['password_hash'])) {
            // Eine abgelaufene Sperre wird beim Login aufgehoben. Vorher prüfen
            // wir das Passwort, damit niemand fremde Konten freischaltet.
            if (!(int)$user['is_active'] && $blockReady && !empty($user['block_expired'])) {
                if (user_block_lift_expired((int)$user['id'])) {
                    $user['is_active'] = 1;
                } else {
                    // Zwischen Prüfung und Update kann der Admin eine neue
                    // Sperre gesetzt haben. Dann gilt der neue Stand.
                    $fresh = db_row(
                        'SELECT is_active, blocked_reason, blocked_until,
                                (blocked_until IS NOT NULL AND blocked_until <= NOW()) AS block_expired
                           FROM users WHERE id = ?',
                        [(int)$user['id']]
                    );
                    if ($fresh) $user = array_merge($user, $fresh);
                }
            }

            if (!(int)$user['is_active']) {
                $error = user_block_login_message($user);
            } else {
                clear_login_attempts($ip, mb_strtolower($identity));
                login_user((int)$user['id'], $remember);

                // Sichere Weiterleitung (nur relative Pfade innerhalb der Plattform),
                // damit z. B. die Premium-Paywall nicht verloren geht.
                if ($redirectPath !== null) {
                    redirect($redirectPath);
                }
                redirect('dashboard.php');
            }
        } else {
            log_login_attempt($ip, mb_strtolower($identity));
            $error = 'Benutzername/E-Mail oder Passwort ist falsch.';
        }
    }
}

page_header(['title' => 'Login – ' . APP_NAME, 'nav' => 'login']);
?>

<main class="auth-page">
    <div class="container">
        <div class="auth-grid">
            <?= auth_aside() ?>
            <section class="auth-main">
        <div class="form-card">
            <h1>Willkommen zurück</h1>
            <p class="auth-intro">Melde dich an, um deine Bestwerte, Spielstände und Ranglisten zu sehen.</p>

            <?php if ($error): ?>
            <div class="alert alert-error"><?= icon('alert', 14) ?> <?= e($error) ?></div>
            <?php endif; ?>

            <?php if ($notice): ?>
            <div class="alert alert-success"><?= icon('check', 14) ?> <?= e($notice) ?></div>
            <?php endif; ?>

            <form method="post" action="<?= e(url_with_redirect('login.php', $redirectPath)) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="redirect" value="<?= e($redirectPath ?? '') ?>">
                <div class="field">
                    <label for="identity">Benutzername oder E-Mail</label>
                    <input class="input" type="text" id="identity" name="identity" required
                           value="<?= e($identity) ?>" placeholder="z. B. PixelHunter" autofocus>
                </div>
                <div class="field">
                    <label for="password">Passwort</label>
                    <input class="input" type="password" id="password" name="password" required>
                    <div class="form-hint"><a href="<?= url('password-reset.php') ?>">Passwort vergessen?</a></div>
                </div>
                <div class="field">
                    <label class="checkbox-row">
                        <input type="checkbox" name="remember" value="1"> Angemeldet bleiben (30 Tage)
                    </label>
                </div>
                <button type="submit" class="btn btn-primary btn-block btn-lg">Anmelden</button>
            </form>

            <p class="center mt-2 text-muted">
                Noch kein Account? <a href="<?= url_with_redirect('register.php', $redirectPath) ?>">Jetzt registrieren</a>
            </p>
        </div>
            </section>
        </div>
    </div>
</main>

<?php page_footer();
