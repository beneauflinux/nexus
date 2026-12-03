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

$welcomeSent = null;
$newsletterFrom = newsletter_from_address();
$newsletterBenefits = [
    ['🎮', 'Neue Spiele, Features und Updates'],
    ['🏆', 'Aktionen, Events und Community-News'],
    ['🔔', 'Wichtige Hinweise, zum Beispiel zu Wartungsarbeiten'],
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
            $result = newsletter_confirm($token, $welcomeSent);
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
            $icon = '📬';
            $heading = 'Fast geschafft';
            $message = 'Bitte bestätige deine Anmeldung mit einem Klick auf den Button. Erst danach bist du angemeldet.';
            break;
        case 'confirmed':
            if ($welcomeSent === false) {
                $icon = '✅';
                $heading = 'Abo aktiv';
                $message = 'Dein Abo ist aktiv und gespeichert. Die Willkommensmail konnte nicht verschickt werden.';
            } else {
                $icon = '🎉';
                $heading = 'Willkommen im Newsletter';
                $message = 'Dein Abo ist aktiv. Schön, dass du dabei bist.';
            }
            break;
        case 'active':
        case 'already':
            $icon = '✓';
            $heading = 'Dein Abo ist aktiv';
            $message = 'Du bist bereits für den Newsletter angemeldet. Du musst nichts weiter tun.';
            break;
        case 'unsubscribed':
            $icon = 'ℹ️';
            $heading = 'Abo ist abbestellt';
            $message = 'Dieser Link gehört zu einem bereits abbestellten Newsletter-Abo. Du kannst dich im Profil jederzeit neu anmelden.';
            break;
        case 'expired':
            $icon = '⌛';
            $heading = 'Link abgelaufen';
            $message = 'Der Bestätigungslink ist älter als 30 Tage. Melde dich im Profil erneut für den Newsletter an – dann bekommst du einen neuen Link.';
            break;
        default:
            $icon = '⚠️';
            $heading = 'Link ungültig';
            $message = $csrfError
                ? 'Deine Sitzung ist abgelaufen. Bitte öffne den Link aus der E-Mail erneut.'
                : 'Dieser Bestätigungslink ist ungültig oder gehört nicht zu einem aktiven Konto. Melde dich im Profil erneut für den Newsletter an.';
            break;
    }
} else {
    $title = 'Newsletter abbestellen';
    switch ($result) {
        case 'active':
        case 'pending':
            $icon = '📭';
            $heading = 'Newsletter abbestellen';
            $message = 'Möchtest du keine Newsletter-Mails mehr erhalten? Mit dem Klick auf den Button wirst du abgemeldet.';
            break;
        case 'unsubscribed':
            $icon = '✅';
            $heading = 'Erfolgreich abgemeldet';
            $message = 'Du erhältst ab sofort keine Newsletter-Mails mehr. Schade, dass du gehst – du kannst dich im Profil jederzeit wieder anmelden.';
            break;
        case 'already':
            $icon = 'ℹ️';
            $heading = 'Bereits abgemeldet';
            $message = 'Dieses Newsletter-Abo ist bereits abbestellt. Du erhältst keine Newsletter-Mails mehr.';
            break;
        default:
            $icon = '⚠️';
            $heading = 'Link ungültig';
            $message = $csrfError
                ? 'Deine Sitzung ist abgelaufen. Bitte öffne den Link aus der E-Mail erneut.'
                : 'Dieser Abbestelllink ist ungültig. Bitte nutze den Link aus der letzten Newsletter-Mail oder melde dich im Profil ab.';
            break;
    }
}

page_header(['title' => $title . ' – ' . APP_NAME]);
?>

<main>
    <div class="container section">
        <div class="card form-card newsletter-card center">
            <div style="font-size:2.6rem; line-height:1; margin-bottom:12px;" aria-hidden="true"><?= $icon ?></div>
            <h1><?= e($heading) ?></h1>
            <p class="text-muted"><?= e($message) ?></p>

            <?php if ($action === 'confirm' && $result === 'pending'): ?>
                <ul class="newsletter-benefits">
                    <?php foreach ($newsletterBenefits as [$benefitIcon, $benefitText]): ?>
                    <li><span class="nl-ico" aria-hidden="true"><?= $benefitIcon ?></span><span><?= e($benefitText) ?></span></li>
                    <?php endforeach; ?>
                </ul>
                <form method="post" action="<?= url('newsletter.php?action=confirm&token=' . rawurlencode($token)) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="confirm">
                    <input type="hidden" name="token" value="<?= e($token) ?>">
                    <button type="submit" class="btn btn-primary btn-block btn-lg">Newsletter-Abo jetzt bestätigen</button>
                </form>
                <p class="center mt-2 text-muted" style="font-size:.82rem;">
                    Mit dem Klick willigst du in den Empfang des Newsletters ein. Du kannst ihn jederzeit über den Link in jeder Mail oder im Profil abbestellen.
                </p>
                <p class="newsletter-tip">
                    Tipp: Speichere <?= $newsletterFrom !== '' ? '<strong>' . e($newsletterFrom) . '</strong>' : 'die Absenderadresse' ?>
                    in deinen Kontakten, damit die Bestätigungsmail nicht im Spam-Ordner landet.
                </p>
            <?php elseif ($action === 'confirm' && $result === 'confirmed'): ?>
                <?php if ($welcomeSent === false): ?>
                <div class="alert alert-error" style="text-align:left;">
                    <strong>Die Willkommensmail konnte gerade nicht verschickt werden.</strong>
                    Dein Abo ist trotzdem aktiv und gespeichert. Bitte wende dich an den Administrator,
                    wenn du keine Willkommensmail erhältst.
                </div>
                <?php endif; ?>
                <ul class="newsletter-benefits">
                    <?php foreach ($newsletterBenefits as [$benefitIcon, $benefitText]): ?>
                    <li><span class="nl-ico" aria-hidden="true"><?= $benefitIcon ?></span><span><?= e($benefitText) ?></span></li>
                    <?php endforeach; ?>
                </ul>
                <div class="newsletter-actions">
                    <a class="btn btn-primary btn-lg" href="<?= url('games.php') ?>">Jetzt spielen</a>
                    <a class="btn btn-secondary btn-lg" href="<?= url('profile.php#newsletter') ?>">Profil öffnen</a>
                </div>
                <p class="newsletter-tip">
                    Tipp: Speichere <?= $newsletterFrom !== '' ? '<strong>' . e($newsletterFrom) . '</strong>' : 'die Absenderadresse' ?>
                    in deinen Kontakten, damit die Newsletter nicht im Spam-Ordner landen.
                </p>
            <?php elseif ($action === 'confirm' && in_array($result, ['active', 'already'], true)): ?>
                <div class="newsletter-actions">
                    <a class="btn btn-primary btn-lg" href="<?= url('games.php') ?>">Jetzt spielen</a>
                    <a class="btn btn-secondary btn-lg" href="<?= url('profile.php#newsletter') ?>">Profil öffnen</a>
                </div>
            <?php elseif ($action === 'confirm' && in_array($result, ['expired', 'invalid'], true)): ?>
                <a class="btn btn-primary btn-block btn-lg" href="<?= url('profile.php#newsletter') ?>">Neue Bestätigungsmail anfordern</a>
                <p class="center mt-2 text-muted" style="font-size:.82rem;">
                    Falls du noch nicht angemeldet bist, führt dich der Link zuerst zur Anmeldung.
                </p>
            <?php elseif ($action === 'confirm' && $result === 'unsubscribed'): ?>
                <a class="btn btn-primary btn-block btn-lg" href="<?= url('profile.php#newsletter') ?>">Im Profil neu anmelden</a>
            <?php elseif ($action === 'unsubscribe' && in_array($result, ['active', 'pending'], true)): ?>
                <form method="post" action="<?= url('newsletter.php?action=unsubscribe&token=' . rawurlencode($token)) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="unsubscribe">
                    <input type="hidden" name="token" value="<?= e($token) ?>">
                    <button type="submit" class="btn btn-danger btn-block btn-lg">Newsletter abbestellen</button>
                </form>
                <p class="center mt-2 text-muted" style="font-size:.82rem;">
                    Du kannst dich jederzeit im Profil oder über den Abbestelllink in jeder Mail wieder abmelden.
                </p>
            <?php elseif ($action === 'unsubscribe' && $result === 'unsubscribed'): ?>
                <a class="btn btn-secondary btn-block btn-lg" href="<?= url('profile.php') ?>">Zum Profil</a>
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
