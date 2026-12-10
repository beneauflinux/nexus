<?php
/**
 * Öffentliches Kontaktformular.
 * Anfragen landen in contact_requests und sind im Admin-Bereich sichtbar.
 */
require_once __DIR__ . '/includes/init.php';

$user = current_user();
$schemaReady = contact_schema_ready();
contact_cleanup();

$errors = [];
$old = [
    'name'    => (string)($user['username'] ?? ''),
    'email'   => (string)($user['email'] ?? ''),
    'topic'   => 'general',
    'subject' => '',
    'message' => '',
    'privacy' => false,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Eingaben auch bei CSRF-, Zeit- oder Mengenfehlern erhalten.
    $old = [
        'name'    => trim((string)($_POST['name'] ?? $old['name'])),
        'email'   => trim((string)($_POST['email'] ?? $old['email'])),
        'topic'   => (string)($_POST['topic'] ?? 'general'),
        'subject' => trim((string)($_POST['subject'] ?? '')),
        'message' => trim((string)($_POST['message'] ?? '')),
        'privacy' => !empty($_POST['privacy']),
    ];
}

$okRaw = $_GET['ok'] ?? '';
$okRaw = is_string($okRaw) ? $okRaw : '';
$okId = 0;
$showSuccess = false;
if ($okRaw === 'sent') {
    $showSuccess = true;
} elseif ($okRaw === '1') {
    // Die ID kommt aus der Session, damit eine geratene URL keine Nummer erfindet.
    $showSuccess = true;
    $okId = (int)($_SESSION['contact_last_ok'] ?? 0);
    unset($_SESSION['contact_last_ok']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (contact_is_spam($_POST)) {
        // Bots bekommen eine neutrale Erfolgsseite, es wird aber nichts gespeichert.
        redirect('kontakt.php?ok=sent');
    }

    if (!csrf_valid()) {
        $errors[] = 'Die Sitzung ist abgelaufen. Bitte lade die Seite neu und versuche es erneut.';
    } elseif (contact_time_trap_failed()) {
        $errors[] = 'Bitte warte einen kleinen Moment und versuche es erneut.';
    } elseif (!$schemaReady) {
        $errors[] = 'Das Kontaktformular ist gerade nicht verfügbar. Bitte schreibe direkt an ' . LEGAL_EMAIL . '.';
    } else {
        $limitReason = contact_rate_limit_reason(contact_ip_hash());
        if ($limitReason !== null) {
            $errors[] = $limitReason;
        } else {
            $result = contact_validate($_POST, $user);
            $errors = $result['errors'];
            $old = array_merge($old, $result['data']);

            if (!$errors) {
                try {
                    $requestId = contact_create($result['data']);
                    $_SESSION['contact_last_ok'] = $requestId;
                    unset($_SESSION['contact_started_at']);

                    try {
                        contact_notify_admin($requestId);
                    } catch (Throwable $e) {
                        error_log('[Kontakt] Benachrichtigung fehlgeschlagen: ' . $e->getMessage());
                    }

                    redirect('kontakt.php?ok=1');
                } catch (Throwable $e) {
                    error_log('[Kontakt] Speichern fehlgeschlagen: ' . $e->getMessage());
                    $errors[] = 'Deine Anfrage konnte nicht gespeichert werden. Bitte versuche es später erneut oder schreibe direkt an ' . LEGAL_EMAIL . '.';
                }
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && empty($_SESSION['contact_started_at'])) {
    $_SESSION['contact_started_at'] = time();
}

page_header(['title' => 'Kontakt – ' . APP_NAME]);
?>

<main>
<div class="container section contact-page">
    <div class="section-head">
        <h1>Kontakt</h1>
        <p class="sub">Schreib uns – wir antworten per E-Mail.</p>
    </div>

    <?php if ($showSuccess): ?>
    <div class="card contact-success">
        <div class="alert alert-success">
            <?= icon('check', 16) ?> Danke! Deine Anfrage ist angekommen.
        </div>
        <?php if ($okId > 0): ?>
        <p class="text-muted">Anfrage #<?= $okId ?></p>
        <?php endif; ?>
        <p>Wir antworten an die angegebene E-Mail-Adresse. Bitte prüfe auch deinen Spam-Ordner.</p>
        <div class="form-actions">
            <a class="btn btn-primary" href="<?= url('games.php') ?>">Weiter zu den Spielen</a>
            <a class="btn btn-ghost" href="<?= url('kontakt.php') ?>">Weitere Anfrage</a>
        </div>
    </div>
    <?php else: ?>
    <div class="contact-grid">
        <div class="card">
            <?php if (!$schemaReady): ?>
            <div class="alert alert-error">
                <strong><?= icon('alert', 14) ?> Das Kontaktformular ist gerade nicht verfügbar.</strong>
                Bitte schreibe direkt an <?= legal_contact_link() ?>.
            </div>
            <?php else: ?>
                <?php if ($errors): ?>
                <div class="alert alert-error">
                    <strong><?= icon('alert', 14) ?> Bitte prüfe deine Eingaben:</strong>
                    <ul style="margin:.5rem 0 0 1.1rem;">
                        <?php foreach (array_unique($errors) as $err): ?>
                        <li><?= e($err) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <form method="post" action="<?= url('kontakt.php') ?>">
                    <?= csrf_field() ?>

                    <div class="contact-hp" aria-hidden="true">
                        <label for="contact-website">Website</label>
                        <input type="text" id="contact-website" name="website" tabindex="-1" autocomplete="off">
                    </div>

                    <div class="contact-row">
                        <div class="field">
                            <label for="contact-name">Name <span class="required">*</span></label>
                            <input class="input" type="text" id="contact-name" name="name"
                                   value="<?= e((string)$old['name']) ?>" maxlength="120" minlength="2"
                                   autocomplete="name" required>
                        </div>
                        <div class="field">
                            <label for="contact-email">E-Mail-Adresse <span class="required">*</span></label>
                            <input class="input" type="email" id="contact-email" name="email"
                                   value="<?= e((string)$old['email']) ?>" maxlength="190"
                                   autocomplete="email" required>
                        </div>
                    </div>

                    <div class="contact-row">
                        <div class="field">
                            <label for="contact-topic">Thema <span class="required">*</span></label>
                            <select class="input" id="contact-topic" name="topic" required>
                                <?php foreach (contact_topics() as $key => $label): ?>
                                <option value="<?= e($key) ?>"<?= (string)$old['topic'] === $key ? ' selected' : '' ?>>
                                    <?= e($label) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="contact-subject">Betreff <span class="required">*</span></label>
                            <input class="input" type="text" id="contact-subject" name="subject"
                                   value="<?= e((string)$old['subject']) ?>" maxlength="160" minlength="3" required>
                        </div>
                    </div>

                    <div class="field">
                        <label for="contact-message">Nachricht <span class="required">*</span></label>
                        <textarea class="input" id="contact-message" name="message" rows="8"
                                  maxlength="5000" minlength="20" required
                                  placeholder="Beschreibe dein Anliegen möglichst genau …"><?= e((string)$old['message']) ?></textarea>
                        <div class="form-hint">20 bis 5000 Zeichen. Bei Fehlern schreib uns bitte direkt per E-Mail.</div>
                    </div>

                    <label class="checkbox-row" style="margin:4px 0 16px;">
                        <input type="checkbox" name="privacy" value="1" required
                            <?= !empty($old['privacy']) ? 'checked' : '' ?>>
                        <span>
                            Ich habe die <a href="<?= url('datenschutz.php') ?>" target="_blank" rel="noopener">Datenschutzerklärung</a>
                            gelesen und zur Kenntnis genommen. Meine Angaben werden zur Bearbeitung der Anfrage verarbeitet.
                            <span class="required">*</span>
                        </span>
                    </label>

                    <div class="form-actions" style="margin-top:0;">
                        <button class="btn btn-primary" type="submit"><?= icon('mail', 15) ?> Anfrage senden</button>
                        <span class="form-hint" style="margin-top:0;">Pflichtfelder sind mit * markiert.</span>
                    </div>
                </form>
            <?php endif; ?>
        </div>

        <aside class="card contact-aside">
            <h2>Direkt per E-Mail</h2>
            <p><?= legal_contact_link() ?></p>
            <p class="text-muted">Wir antworten in der Regel innerhalb von 1–2 Werktagen.</p>

            <h2>Datenschutz</h2>
            <p class="text-muted">
                Deine Angaben nutzen wir nur zur Bearbeitung deiner Anfrage.
                Mehr dazu in der <a href="<?= url('datenschutz.php') ?>">Datenschutzerklärung</a>.
            </p>

            <h2>Rechtliches</h2>
            <p class="text-muted">
                <a href="<?= url('impressum.php') ?>">Impressum</a> ·
                <a href="<?= url('nutzungsbedingungen.php') ?>">Nutzungsbedingungen</a>
            </p>
        </aside>
    </div>
    <?php endif; ?>
</div>
</main>

<?php page_footer(); ?>
