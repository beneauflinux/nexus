<?php
require_once __DIR__ . '/includes/init.php';

// Der Token steht in der URL – nicht über den Referer nach außen tragen.
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

$token = trim((string)($_POST['token'] ?? ($_GET['token'] ?? '')));
$error = '';
$invalid = false;
$row = password_reset_find($token);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($row === null) {
        $invalid = true;
    } elseif (!csrf_valid()) {
        $error = 'Deine Sitzung ist abgelaufen. Bitte öffne den Link aus der E-Mail erneut.';
    } else {
        $password = (string)($_POST['password'] ?? '');
        $password2 = (string)($_POST['password_confirm'] ?? '');

        if (strlen($password) < 8) {
            $error = 'Das Passwort muss mindestens 8 Zeichen lang sein.';
        } elseif ($password !== $password2) {
            $error = 'Die Passwörter stimmen nicht überein.';
        } else {
            $reason = null;
            $userId = password_reset_consume($token, $password, $reason);
            if ($userId === null) {
                if ($reason === 'same_password') {
                    $error = 'Das neue Passwort muss sich vom bisherigen unterscheiden. Bitte wähle ein anderes Passwort.';
                } elseif ($reason === 'too_short') {
                    $error = 'Das Passwort muss mindestens 8 Zeichen lang sein.';
                } elseif ($reason === 'error') {
                    $error = 'Das Passwort konnte nicht gespeichert werden. Bitte versuche es erneut.';
                } else {
                    $invalid = true;
                }
            } else {
                // Falls im selben Browser noch das alte Konto angemeldet war.
                if (($_SESSION['user_id'] ?? null) === $userId) {
                    logout_user();
                }
                redirect('login.php?reset=1');
            }
        }
    }
} elseif ($row === null) {
    $invalid = true;
}

page_header(['title' => 'Neues Passwort – ' . APP_NAME, 'nav' => 'login']);
?>

<main class="auth-page">
    <div class="container">
        <div class="auth-grid">
            <?= auth_aside() ?>
            <section class="auth-main">
        <div class="form-card">
            <?php if ($invalid): ?>
            <h1>Link ungültig</h1>
            <p class="auth-intro">
                Dieser Link ist abgelaufen, wurde bereits verwendet oder ist nicht gültig.
                Fordere einfach einen neuen Link an.
            </p>
            <a class="btn btn-primary btn-block btn-lg" href="<?= url('password-reset.php') ?>">Neuen Link anfordern</a>
            <p class="center mt-2 text-muted">
                <a href="<?= url('login.php') ?>">&larr; Zurück zum Login</a>
            </p>
            <?php else: ?>
            <h1>Neues Passwort setzen</h1>
            <p class="auth-intro">
                Für das Konto <strong><?= e($row['username']) ?></strong>. Wähle ein neues Passwort mit mindestens 8 Zeichen.
            </p>

            <?php if ($error): ?>
            <div class="alert alert-error"><?= icon('alert', 14) ?> <?= e($error) ?></div>
            <?php endif; ?>

            <form method="post" action="<?= url('password-reset-confirm.php') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="token" value="<?= e($token) ?>">
                <div class="field">
                    <label for="password">Neues Passwort</label>
                    <input class="input" type="password" id="password" name="password" minlength="8" required
                           autocomplete="new-password" autofocus>
                    <div class="form-hint">Mindestens 8 Zeichen</div>
                </div>
                <div class="field">
                    <label for="password_confirm">Neues Passwort bestätigen</label>
                    <input class="input" type="password" id="password_confirm" name="password_confirm" minlength="8" required
                           autocomplete="new-password">
                </div>
                <button type="submit" class="btn btn-primary btn-block btn-lg">Passwort speichern</button>
            </form>
            <?php endif; ?>
        </div>
            </section>
        </div>
    </div>
</main>

<?php page_footer();
?>
