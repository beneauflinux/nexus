<?php
/**
 * Newsletter: Bestätigung (Double-Opt-in) und Abmeldung.
 *
 * GET  newsletter.php?action=confirm&token=…      → Seite mit Bestätigungsbutton
 * POST newsletter.php?action=confirm&token=…      → aktiviert das Abo (CSRF)
 * GET  newsletter.php?action=unsubscribe&token=…  → Abmeldeseite
 * POST newsletter.php?action=unsubscribe&token=…  → One-Click-Abmeldung
 *      (List-Unsubscribe-Post, RFC 8058; Antwort ohne HTML)
 *
 * Ein reiner GET auf den Bestätigungslink ändert bewusst nichts: Link-Scanner
 * und Mail-Prefetcher sollen das Abo nicht ohne einen echten Klick aktivieren.
 * Der Token steht in der URL und wird nicht über den Referer weitergegeben.
 */
require_once __DIR__ . '/includes/init.php';

header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$welcomeQueued = null;
$newsletterFrom = newsletter_from_address();
$newsletterBenefits = [
    ['gamepad', 'Neue Spiele, Features und Updates'],
    ['trophy', 'Aktionen, Events und Community-News'],
    ['alert', 'Wichtige Hinweise, zum Beispiel zu Wartungsarbeiten'],
];

$action = (string)($_GET['action'] ?? ($_POST['action'] ?? ''));
$token  = trim((string)($_GET['token'] ?? ($_POST['token'] ?? '')));

// RFC 8058: Mailprogramme schicken im Formular-Body das Feld
// List-Unsubscribe mit dem Wert One-Click; PHP zerlegt das in genau diesen Wert.
$oneClick = $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['List-Unsubscribe'] ?? '') === 'One-Click';
if ($oneClick) {
    $action = 'unsubscribe';
}

if ($action !== 'confirm' && $action !== 'unsubscribe') {
    redirect($token !== '' ? 'newsletter.php?action=unsubscribe&token=' . rawurlencode($token) : 'login.php');
}

// One-Click-POST: schlichte Textantwort, keine Weiterleitung, kein HTML.
if ($oneClick) {
    $result = newsletter_unsubscribe($token);
    http_response_code($result === 'invalid' ? 400 : 200);
    header('Content-Type: text/plain; charset=utf-8');
    if ($result === 'invalid') {
        echo "Ungültiger oder unbekannter Link.\n";
    } else {
        echo "Abmeldung bestätigt.\n";
    }
    exit;
}

$csrfError = false;
if ($action === 'confirm') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Der Button auf der Seite ist die eigentliche Bestätigung.
        if (!csrf_valid()) {
            $csrfError = true;
            $result = 'invalid';
        } else {
            $result = newsletter_confirm($token, $welcomeQueued);
        }
    } else {
        // Nur den Status lesen – noch nichts aktivieren.
        $result = newsletter_confirm_status($token);
    }
} else {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Auch die sichtbare Abmeldung braucht einen echten Klick.
        if (!csrf_valid()) {
            $csrfError = true;
            $result = 'invalid';
        } else {
            $result = newsletter_unsubscribe($token);
        }
    } else {
        // Nur den Status lesen – noch nichts abmelden.
        $result = newsletter_unsubscribe_status($token);
    }
}

if ($action === 'confirm') {
    $title = 'Newsletter bestätigen';
    switch ($result) {
        case 'pending':
            $icon = 'mail';
            $heading = 'Fast geschafft';
            $message = 'Bitte bestätige deine Anmeldung mit einem Klick auf den Button. Erst danach bist du angemeldet.';
            break;
        case 'confirmed':
            $icon = 'trophy';
            $heading = 'Willkommen im Newsletter';
            $message = 'Dein Abo ist aktiv. Die Willkommensmail ist in der Warteschlange und wird in Kürze verschickt.';
            break;
        case 'active':
        case 'already':
            $icon = 'check';
            $heading = 'Dein Abo ist aktiv';
            $message = 'Du bist bereits für den Newsletter angemeldet. Du musst nichts weiter tun.';
            break;
        case 'unsubscribed':
            $icon = 'info';
            $heading = 'Abo ist abbestellt';
            $message = 'Dieser Link gehört zu einem bereits abbestellten Newsletter-Abo. Du kannst dich in den Einstellungen jederzeit neu anmelden.';
            break;
        case 'expired':
            $icon = 'clock';
            $heading = 'Link abgelaufen';
            $message = 'Der Bestätigungslink ist älter als 30 Tage. Melde dich in den Einstellungen erneut für den Newsletter an – dann bekommst du einen neuen Link.';
            break;
        default:
            $icon = 'alert';
            $heading = 'Link ungültig';
            $message = $csrfError
                ? 'Deine Sitzung ist abgelaufen. Bitte öffne den Link aus der E-Mail erneut.'
                : 'Dieser Bestätigungslink ist ungültig oder gehört nicht zu einem aktiven Konto. Melde dich in den Einstellungen erneut für den Newsletter an.';
            break;
    }
} else {
    $title = 'Newsletter abbestellen';
    switch ($result) {
        case 'active':
        case 'pending':
            $icon = 'mail';
            $heading = 'Newsletter abbestellen';
            $message = 'Möchtest du keine Newsletter-Mails mehr erhalten? Mit dem Klick auf den Button wirst du abgemeldet.';
            break;
        case 'unsubscribed':
            $icon = 'check';
            $heading = 'Erfolgreich abgemeldet';
            $message = 'Du erhältst ab sofort keine Newsletter-Mails mehr. Schade, dass du gehst – du kannst dich in den Einstellungen jederzeit wieder anmelden.';
            break;
        case 'already':
            $icon = 'info';
            $heading = 'Bereits abgemeldet';
            $message = 'Dieses Newsletter-Abo ist bereits abbestellt. Du erhältst keine Newsletter-Mails mehr.';
            break;
        default:
            $icon = 'alert';
            $heading = 'Link ungültig';
            $message = $csrfError
                ? 'Deine Sitzung ist abgelaufen. Bitte öffne den Link aus der E-Mail erneut.'
                : 'Dieser Abbestelllink ist ungültig. Bitte nutze den Link aus der letzten Newsletter-Mail oder melde dich in den Einstellungen ab.';
            break;
    }
}

page_header(['title' => $title . ' – ' . APP_NAME]);
?>

<main class="auth-page">
    <div class="container">
        <div class="card form-card newsletter-card">
            <div class="consent-icon" aria-hidden="true"><?= icon($icon, 20) ?></div>
            <h1><?= e($heading) ?></h1>
            <p class="text-muted"><?= e($message) ?></p>

            <?php if ($action === 'confirm' && $result === 'pending'): ?>
                <ul class="newsletter-benefits">
                    <?php foreach ($newsletterBenefits as [$benefitIcon, $benefitText]): ?>
                    <li><span class="nl-ico" aria-hidden="true"><?= icon($benefitIcon, 16) ?></span><span><?= e($benefitText) ?></span></li>
                    <?php endforeach; ?>
                </ul>
                <form method="post" action="<?= url('newsletter.php?action=confirm&token=' . rawurlencode($token)) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="confirm">
                    <input type="hidden" name="token" value="<?= e($token) ?>">
                    <button type="submit" class="btn btn-primary btn-block btn-lg">Newsletter-Abo jetzt bestätigen</button>
                </form>
                <p class="center mt-2 text-muted" style="font-size:.82rem;">
                    Mit dem Klick willigst du in den Empfang des Newsletters ein. Du kannst ihn jederzeit über den Link in jeder Mail oder in den Einstellungen abbestellen.
                </p>
                <p class="newsletter-tip">
                    Tipp: Speichere <?= $newsletterFrom !== '' ? '<strong>' . e($newsletterFrom) . '</strong>' : 'die Absenderadresse' ?>
                    in deinen Kontakten, damit die Bestätigungsmail nicht im Spam-Ordner landet.
                </p>
            <?php elseif ($action === 'confirm' && $result === 'confirmed'): ?>
                <ul class="newsletter-benefits">
                    <?php foreach ($newsletterBenefits as [$benefitIcon, $benefitText]): ?>
                    <li><span class="nl-ico" aria-hidden="true"><?= icon($benefitIcon, 16) ?></span><span><?= e($benefitText) ?></span></li>
                    <?php endforeach; ?>
                </ul>
                <div class="newsletter-actions">
                    <a class="btn btn-primary btn-lg" href="<?= url('games.php') ?>">Jetzt spielen</a>
                    <a class="btn btn-secondary btn-lg" href="<?= url('settings.php#newsletter') ?>">Einstellungen öffnen</a>
                </div>
                <p class="newsletter-tip">
                    Tipp: Speichere <?= $newsletterFrom !== '' ? '<strong>' . e($newsletterFrom) . '</strong>' : 'die Absenderadresse' ?>
                    in deinen Kontakten, damit die Newsletter nicht im Spam-Ordner landen.
                </p>
            <?php elseif ($action === 'confirm' && in_array($result, ['active', 'already'], true)): ?>
                <div class="newsletter-actions">
                    <a class="btn btn-primary btn-lg" href="<?= url('games.php') ?>">Jetzt spielen</a>
                    <a class="btn btn-secondary btn-lg" href="<?= url('settings.php#newsletter') ?>">Einstellungen öffnen</a>
                </div>
            <?php elseif ($action === 'confirm' && in_array($result, ['expired', 'invalid'], true)): ?>
                <a class="btn btn-primary btn-block btn-lg" href="<?= url('settings.php#newsletter') ?>">Neue Bestätigungsmail anfordern</a>
                <p class="center mt-2 text-muted" style="font-size:.82rem;">
                    Falls du noch nicht angemeldet bist, führt dich der Link zuerst zur Anmeldung.
                </p>
            <?php elseif ($action === 'confirm' && $result === 'unsubscribed'): ?>
                <a class="btn btn-primary btn-block btn-lg" href="<?= url('settings.php#newsletter') ?>">In den Einstellungen neu anmelden</a>
            <?php elseif ($action === 'unsubscribe' && in_array($result, ['active', 'pending'], true)): ?>
                <form method="post" action="<?= url('newsletter.php?action=unsubscribe&token=' . rawurlencode($token)) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="unsubscribe">
                    <input type="hidden" name="token" value="<?= e($token) ?>">
                    <button type="submit" class="btn btn-danger btn-block btn-lg">Newsletter abbestellen</button>
                </form>
                <p class="center mt-2 text-muted" style="font-size:.82rem;">
                    Du kannst dich jederzeit in den Einstellungen oder über den Abbestelllink in jeder Mail wieder abmelden.
                </p>
            <?php elseif ($action === 'unsubscribe' && $result === 'unsubscribed'): ?>
                <a class="btn btn-secondary btn-block btn-lg" href="<?= url('settings.php#newsletter') ?>">Zu den Einstellungen</a>
            <?php endif; ?>

            <p class="center mt-2 text-muted" style="font-size:.9rem;">
                <a href="<?= url('index.php') ?>">Zur Startseite</a>
                · <a href="<?= url('datenschutz.php') ?>">Datenschutz</a>
                · <a href="<?= url('impressum.php') ?>">Impressum</a>
            </p>
        </div>
    </div>
</main>

<?php page_footer(); ?>
