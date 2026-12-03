<?php
require_once __DIR__ . '/includes/init.php';

// Ziel nach erfolgreicher Registrierung (z. B. die Premium-Paywall eines
// Spiels) einmal prüfen und über Fehler und das Formular hinweg erhalten.
$redirectPath = safe_redirect_path((string)($_POST['redirect'] ?? ($_GET['redirect'] ?? '')));

if (is_logged_in()) redirect($redirectPath ?? 'dashboard.php');

$errors = [];
$username = $email = $birthdate = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $username  = trim($_POST['username'] ?? '');
    $email     = trim($_POST['email'] ?? '');
    $password  = $_POST['password'] ?? '';
    $password2 = $_POST['password_confirm'] ?? '';
    $birthdate = trim($_POST['birthdate'] ?? '');
    $ageConfirm = !empty($_POST['age_confirm']);
    $terms = !empty($_POST['terms']);
    $analyticsConsent = !empty($_POST['analytics_consent']) ? 1 : 0;

    // --- Serverseitige Validierung ---
    if (!preg_match('/^[A-Za-z0-9_]{3,20}$/u', $username)) {
        $errors[] = 'Der Benutzername muss 3–20 Zeichen lang sein und darf nur Buchstaben, Zahlen und Unterstriche enthalten.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        $errors[] = 'Bitte gib eine gültige E-Mail-Adresse ein.';
    }
    if (strlen($password) < 8) {
        $errors[] = 'Das Passwort muss mindestens 8 Zeichen lang sein.';
    }
    if ($password !== $password2) {
        $errors[] = 'Die Passwörter stimmen nicht überein.';
    }

    $age = age_from_birthdate($birthdate);
    if ($age === null) {
        $errors[] = 'Bitte gib ein gültiges Geburtsdatum an.';
    } elseif ($age < 18) {
        $errors[] = 'Du musst mindestens 18 Jahre alt sein, um ein Konto zu erstellen.';
    }
    if (!$ageConfirm) {
        $errors[] = 'Bitte bestätige, dass du mindestens 18 Jahre alt bist.';
    }
    if (!$terms) {
        $errors[] = 'Bitte akzeptiere die Nutzungsbedingungen und die Datenschutzerklärung.';
    }
    if (!consent_schema_ready()) {
        $errors[] = 'Die Registrierung ist vorübergehend nicht möglich (Datenbank-Migration fehlt).';
    }

    // --- Eindeutigkeit prüfen ---
    if (!$errors) {
        if (db_val('SELECT id FROM users WHERE username = ?', [$username])) {
            $errors[] = 'Dieser Benutzername ist bereits vergeben.';
        }
        if (db_val('SELECT id FROM users WHERE email = ?', [$email])) {
            $errors[] = 'Diese E-Mail-Adresse wird bereits verwendet.';
        }
    }

    // --- Benutzer anlegen ---
    if (!$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'INSERT INTO users
                    (username, email, password_hash, birthdate, terms_accepted_at,
                     analytics_consent, analytics_consent_at, created_at)
                 VALUES (?, ?, ?, ?, NOW(), ?, ?, NOW())'
            )->execute([
                $username, $email, password_hash($password, PASSWORD_DEFAULT),
                $birthdate, $analyticsConsent,
                $analyticsConsent ? date('Y-m-d H:i:s') : null,
            ]);
            $userId = (int)$pdo->lastInsertId();
            // Zentrale Stelle für die Statistik-Zeile: Jede Kontoanlage bekommt
            // sie hier, damit Punkte/XP nie ins Leere laufen (idempotent).
            ensure_user_stats($userId);
            try {
                // Start-Elo für Schach (falls die Migration bereits eingespielt ist)
                $pdo->prepare('INSERT IGNORE INTO chess_ratings (user_id) VALUES (?)')->execute([$userId]);
            } catch (Throwable $e) {
                error_log('[GamingPlatform] chess_ratings bei Registrierung: ' . $e->getMessage());
            }
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            error_log('[GamingPlatform] Registrierung fehlgeschlagen: ' . $e->getMessage());
            $errors[] = 'Registrierung fehlgeschlagen. Bitte versuche es erneut.';
        }

        if (!$errors) {
            login_user($userId, false);
            redirect($redirectPath ?? 'dashboard.php?welcome=1');
        }
    }
}

page_header(['title' => 'Registrieren – ' . APP_NAME, 'nav' => 'register']);
?>

<main>
    <div class="container section">
        <div class="card form-card">
            <h1 class="center">🚀 Account erstellen</h1>
            <p class="center text-muted">Werde Teil der Community – sammle Punkte, level auf und tritt gegen Freunde an.</p>

            <?php if ($errors): ?>
            <div class="alert alert-error">
                <?php foreach ($errors as $err): ?><div>⚠ <?= e($err) ?></div><?php endforeach; ?>
            </div>
            <?php endif; ?>

            <form method="post" action="<?= e(url('register.php' . ($redirectPath !== null ? '?redirect=' . rawurlencode($redirectPath) : ''))) ?>" autocomplete="on">
                <?= csrf_field() ?>
                <input type="hidden" name="redirect" value="<?= e($redirectPath ?? '') ?>">
                <div class="field">
                    <label for="username">Benutzername</label>
                    <input class="input" type="text" id="username" name="username" maxlength="20"
                           pattern="[A-Za-z0-9_]{3,20}" required
                           value="<?= e($username) ?>" placeholder="z. B. PixelHunter">
                    <div class="form-hint">3–20 Zeichen, nur Buchstaben, Zahlen und _</div>
                </div>
                <div class="field">
                    <label for="email">E-Mail-Adresse</label>
                    <input class="input" type="email" id="email" name="email" maxlength="190" required
                           value="<?= e($email) ?>" placeholder="du@beispiel.de">
                </div>
                <div class="field">
                    <label for="birthdate">Geburtsdatum</label>
                    <input class="input" type="date" id="birthdate" name="birthdate" required
                           max="<?= e(date('Y-m-d', strtotime('-18 years'))) ?>"
                           value="<?= e($birthdate) ?>" autocomplete="bday">
                    <div class="form-hint">Du musst mindestens 18 Jahre alt sein.</div>
                </div>
                <div class="field">
                    <label for="password">Passwort</label>
                    <input class="input" type="password" id="password" name="password" minlength="8" required>
                    <div class="form-hint">Mindestens 8 Zeichen</div>
                </div>
                <div class="field">
                    <label for="password_confirm">Passwort bestätigen</label>
                    <input class="input" type="password" id="password_confirm" name="password_confirm" minlength="8" required>
                </div>

                <div class="consent-options">
                    <label class="checkbox-row consent-check">
                        <input type="checkbox" name="age_confirm" value="1" required>
                        <span>Ich bestätige, dass ich <strong>mindestens 18 Jahre alt</strong> bin.</span>
                    </label>
                    <label class="checkbox-row consent-check">
                        <input type="checkbox" name="terms" value="1" required>
                        <span>Ich akzeptiere die <a href="<?= url('nutzungsbedingungen.php') ?>" target="_blank" rel="noopener">Nutzungsbedingungen</a> und die <a href="<?= url('datenschutz.php') ?>" target="_blank" rel="noopener">Datenschutzerklärung</a>.</span>
                    </label>
                    <label class="checkbox-row consent-check">
                        <input type="checkbox" name="analytics_consent" value="1">
                        <span><strong>Optional:</strong> Anonyme Nutzungsstatistik erlauben (Seitenaufrufe, Gerät, Browser, Bildschirmgröße, grobe Region). Jederzeit im Profil widerrufbar.</span>
                    </label>
                </div>

                <button type="submit" class="btn btn-primary btn-block btn-lg">Account erstellen</button>
            </form>

            <p class="center mt-2 text-muted">
                Bereits registriert? <a href="<?= url('login.php' . ($redirectPath !== null ? '?redirect=' . rawurlencode($redirectPath) : '')) ?>">Jetzt anmelden</a>
            </p>
        </div>
    </div>
</main>

<?php page_footer();
