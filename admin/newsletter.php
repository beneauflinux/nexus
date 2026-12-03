<?php
/**
 * Admin-Bereich: Newsletter verfassen und an aktive Abonnenten versenden.
 * Der Versand erfolgt über den eigenen Mailkanal "newsletter"; jede Mail
 * enthält unten einen Abbestelllink.
 */
require_once __DIR__ . '/../includes/init.php';
require_login();
require_admin();

@set_time_limit(180);

$me = current_user();
$notice = trim((string)($_GET['ok'] ?? ''));
$error  = trim((string)($_GET['err'] ?? ''));

// ------------------------------------------------------------------ Aktionen (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        redirect('admin/newsletter.php?err=' . urlencode('Ungültiges Sicherheitstoken – bitte erneut versuchen.'));
    }
    if (newsletter_schema_ready()) {
        // Aufräumen nur bei einer echten Aktion, nicht beim bloßen Ansehen.
        newsletter_cleanup_pending();
    }

    $action  = (string)($_POST['action'] ?? '');
    $subject = trim((string)($_POST['subject'] ?? ''));
    $body    = trim((string)($_POST['body'] ?? ''));

    if ($action === 'send_test') {
        $result = newsletter_send_test((int)$me['id'], $subject, $body);
    } elseif ($action === 'send') {
        if (empty($_POST['confirm_send'])) {
            $result = ['ok' => false, 'message' => 'Bitte das Häkchen „Ich habe den Text geprüft“ setzen, bevor du an alle verschickst.'];
        } else {
            $result = newsletter_send_campaign((int)$me['id'], $subject, $body, (string)($_POST['send_token'] ?? ''));
            if (($result['ok'] ?? false) === true || !empty($result['campaign_id'])) {
                // Erst ein gestarteter Versand verbraucht den Sitzungstoken;
                // bei Validierungsfehlern bleibt derselbe Token gültig.
                newsletter_consume_send_token((string)($_POST['send_token'] ?? ''));
            }
        }
    } else {
        $result = ['ok' => false, 'message' => 'Unbekannte Aktion.'];
    }

    redirect('admin/newsletter.php?' . ($result['ok'] ? 'ok=' : 'err=') . urlencode($result['message']));
}

$ready     = newsletter_schema_ready();
$mailReady = newsletter_mail_ready();
$stats     = newsletter_stats();
$campaigns = newsletter_campaigns(10);
$sendToken = newsletter_send_token();

page_header(['title' => 'Newsletter – Admin', 'nav' => 'admin']);
?>

<div class="container section">
    <div class="section-head">
        <h1>📧 Newsletter</h1>
        <p class="sub">Nachrichten an alle aktiven Abonnenten – mit Abbestelllink in jeder Mail.</p>
    </div>

    <div class="admin-subnav">
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/index.php') ?>">← Übersicht</a>
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/users.php') ?>">👥 Nutzer</a>
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/analytics.php') ?>">📈 Analyse</a>
        <span class="admin-subnav-active">📧 Newsletter</span>
    </div>

    <?php if ($notice !== ''): ?>
    <div class="alert alert-success">✅ <?= e($notice) ?></div>
    <?php elseif ($error !== ''): ?>
    <div class="alert alert-error">⚠ <?= e($error) ?></div>
    <?php endif; ?>

    <?php if (!$ready): ?>
    <div class="alert alert-error">
        <strong>Das Newsletter-Schema ist unvollständig.</strong>
        Bei Plesk <strong>Deploy now</strong> mit der Aktion <code>post-deploy.php</code> ausführen;
        ohne SSH die Dateien <code>database/migrate-newsletter.sql</code> und
        <code>database/migrate-newsletter_hardening.sql</code> in phpMyAdmin einspielen.
        Mit SSH: <code>php scripts/migrate.php</code>.
    </div>
    <?php else: ?>
        <?php if (!$mailReady): ?>
        <div class="alert alert-error">
            <strong>Der Newsletter-Mailkanal ist noch nicht vollständig eingerichtet.</strong>
            Trage in <code>includes/mail-config.php</code> den Block <code>'newsletter'</code> mit dem Postfach
            <code>newsletter@duopen.de</code>, Benutzername und Passwort ein
            (Vorlage: <code>includes/mail-config.example.php</code>). Ohne diesen Block wird bewusst
            <strong>keine</strong> Newsletter-Mail versendet.
        </div>
        <?php endif; ?>

        <div class="stats-grid admin-stats" style="margin-bottom:1.25rem;">
            <div class="stat-card"><span class="stat-icon">📬</span><span class="stat-value"><?= nf($stats['active']) ?></span><span class="stat-label">Aktiv</span></div>
            <div class="stat-card"><span class="stat-icon">⏳</span><span class="stat-value"><?= nf($stats['pending']) ?></span><span class="stat-label">Wartet auf Bestätigung</span></div>
            <div class="stat-card"><span class="stat-icon">🚫</span><span class="stat-value"><?= nf($stats['unsubscribed']) ?></span><span class="stat-label">Abgemeldet</span></div>
            <div class="stat-card"><span class="stat-icon">👥</span><span class="stat-value"><?= nf($stats['total']) ?></span><span class="stat-label">Gesamt</span></div>
        </div>

        <div class="card mb-3">
            <h2 style="margin-top:0;">Newsletter verfassen</h2>
            <p class="text-muted" style="font-size:.88rem;">
                Der Text wird als Klartext eingegeben und in der Mail als HTML dargestellt.
                Jede Mail enthält automatisch unten den Abbestelllink. Verschickt wird nur an
                <strong>aktive</strong> Abonnenten (Double-Opt-in abgeschlossen).
            </p>

            <?php if ($stats['active'] === 0): ?>
            <div class="alert" style="background:rgba(139,92,246,.12); border:1px solid rgba(139,92,246,.3);">
                Es gibt noch keine aktiven Abonnenten. Du kannst den Text trotzdem als Testmail an dich senden.
            </div>
            <?php endif; ?>

            <form method="post" action="<?= url('admin/newsletter.php') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="send_token" value="<?= e($sendToken) ?>">
                <div class="field">
                    <label for="nl-subject">Betreff</label>
                    <input class="input" type="text" id="nl-subject" name="subject" maxlength="190" required
                           placeholder="z. B. Neue Spiele im NEXUS Arcade">
                </div>
                <div class="field">
                    <label for="nl-body">Nachrichtentext</label>
                    <textarea class="input" id="nl-body" name="body" rows="10" required
                              placeholder="Schreibe hier deine Neuigkeiten …"></textarea>
                    <div class="form-hint">Zeilenumbrüche bleiben erhalten. HTML wird nicht interpretiert.</div>
                </div>

                <div class="flex gap-1 flex-wrap" style="align-items:center;">
                    <button type="submit" name="action" value="send_test" class="btn btn-secondary btn-sm"<?= $mailReady ? '' : ' disabled' ?>>
                        ✉️ Testmail an mich senden
                    </button>
                </div>

                <hr style="border:0; border-top:1px solid var(--border); margin:18px 0;">

                <label class="checkbox-row" style="margin-bottom:12px;">
                    <input type="checkbox" name="confirm_send" value="1"<?= $mailReady ? '' : ' disabled' ?>>
                    <span>Ich habe den Text geprüft und möchte den Newsletter jetzt an
                        <strong><?= nf($stats['active']) ?> aktive Abonnenten</strong> verschicken.</span>
                </label>

                <button type="submit" name="action" value="send" class="btn btn-primary"<?= $mailReady ? '' : ' disabled' ?>>
                    📤 Newsletter an alle aktiven Abonnenten senden
                </button>
                <?php if (!$mailReady): ?>
                <p class="form-hint" style="margin-top:10px;">
                    Der Versand ist gesperrt, bis der Newsletter-Mailkanal vollständig eingerichtet ist.
                </p>
                <?php endif; ?>
            </form>
        </div>

        <div class="card" style="padding:0; overflow:hidden;">
            <div class="admin-card-head" style="padding:1rem 1.25rem;">
                <h2 style="margin:0;">Letzte Kampagnen</h2>
            </div>
            <?php if (!$campaigns): ?>
                <p class="text-muted" style="padding:0 1.25rem 1.25rem; margin:0;">Noch kein Newsletter versendet.</p>
            <?php else: ?>
            <div class="table-scroll">
                <table class="lb-table admin-table">
                    <thead>
                        <tr>
                            <th>Datum</th>
                            <th>Betreff</th>
                            <th>Empfänger</th>
                            <th>Status</th>
                            <th>Versendet</th>
                            <th>Fehlgeschlagen</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($campaigns as $campaign): ?>
                        <tr>
                            <td><?= e(date('d.m.Y H:i', strtotime((string)($campaign['sent_at'] ?? $campaign['created_at'])))) ?></td>
                            <td><?= e((string)$campaign['subject']) ?></td>
                            <td><?= nf((int)$campaign['recipients_total']) ?></td>
                            <td><?php
                                $campaignStatus = (string)($campaign['status'] ?? 'sending');
                                echo e(match ($campaignStatus) {
                                    'sent'    => 'Gesendet',
                                    'partial' => 'Teilweise / abgebrochen',
                                    'failed'  => 'Fehlgeschlagen',
                                    default   => 'Läuft / abgebrochen',
                                });
                            ?></td>
                            <td><?= nf((int)$campaign['recipients_sent']) ?></td>
                            <td<?= (int)$campaign['recipients_failed'] > 0 ? ' style="color:#f87171;"' : '' ?>><?= nf((int)$campaign['recipients_failed']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<?php page_footer(); ?>
