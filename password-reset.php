<?php
require_once __DIR__ . '/includes/init.php';

if (is_logged_in()) redirect('dashboard.php');

header('X-Robots-Tag: noindex, nofollow');

$error = '';
$email = '';
$sent = ($_GET['sent'] ?? '') === '1';

if (($_GET['err'] ?? '') === 'csrf') {
    $error = 'Deine Sitzung ist abgelaufen. Bitte versuche es erneut.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        redirect('password-reset.php?err=csrf');
    }

    $email = trim((string)($_POST['email'] ?? ''));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        $error = 'Bitte gib eine gültige E-Mail-Adresse ein.';
    } else {
        // Antwort ist immer dieselbe – unabhängig davon, ob das Konto existiert.
        password_reset_request($email, (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
        redirect('password-reset.php?sent=1');
    }
}

page_header(['title' => 'Passwort vergessen – ' . APP_NAME, 'nav' => 'login']);
?>

<main class="auth-page">
    <div class="container">
        <div class="auth-grid">
            <?= auth_aside() ?>
            <section class="auth-main">
        <div class="form-card">
            <h1>Passwort vergessen</h1>
            <p class="auth-intro">Gib deine E-Mail-Adresse ein – wir schicken dir einen Link zum Zurücksetzen.</p>

            <?php if ($error): ?>
            <div class="alert alert-error"><?= icon('alert', 14) ?> <?= e($error) ?></div>
            <?php endif; ?>

            <?php if ($sent): ?>
            <div class="alert alert-success">
                <?= icon('check', 14) ?> Wenn ein Konto mit dieser Adresse existiert, ist eine E-Mail unterwegs.
                Der Link ist 60 Minuten gültig. Prüfe bitte auch den Spam-Ordner.
            </div>
            <?php else: ?>
            <form method="post" action="<?= url('password-reset.php') ?>">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="email">E-Mail-Adresse</label>
                    <input class="input" type="email" id="email" name="email" maxlength="190" required
                           value="<?= e($email) ?>" placeholder="du@beispiel.de" autocomplete="email" autofocus>
                </div>
                <button type="submit" class="btn btn-primary btn-block btn-lg">Link anfordern</button>
            </form>
            <?php endif; ?>

            <p class="center mt-2 text-muted">
                <a href="<?= url('login.php') ?>">&larr; Zurück zum Login</a>
            </p>
        </div>
            </section>
        </div>
    </div>
</main>

<?php page_footer();
?>
