<?php
/**
 * Admin-Bereich: Newsletter verfassen und an aktive Abonnenten versenden.
 * Der Versand wird über den eigenen Mailkanal "newsletter" asynchron vom
 * Worker erledigt; jede Mail enthält unten einen Abbestelllink.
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
        }
    } elseif ($action === 'retry_welcome') {
        $targetUserId = (int)($_POST['user_id'] ?? 0);
        $result = newsletter_retry_welcome($targetUserId)
            ? ['ok' => true, 'message' => 'Willkommensmail wurde erneut in die Warteschlange gestellt.']
            : ['ok' => false, 'message' => 'Dieser Willkommensjob ist nicht mehr offen oder das Abo ist nicht aktiv.'];
    } elseif ($action === 'retry_campaign') {
        $result = newsletter_retry_campaign((int)($_POST['campaign_id'] ?? 0));
    } else {
        $result = ['ok' => false, 'message' => 'Unbekannte Aktion.'];
    }

    redirect('admin/newsletter.php?' . ($result['ok'] ? 'ok=' : 'err=') . urlencode($result['message']));
}

$ready     = newsletter_schema_ready();
$mailReady = newsletter_mail_ready();
$stats     = newsletter_stats();
$queue     = newsletter_queue_stats();
$worker    = newsletter_worker_health();
$campaigns = newsletter_campaigns(10);
$welcomeJobs = newsletter_welcome_jobs(20);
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
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/store.php') ?>">🎛 Shop</a>
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/check.php') ?>">🩺 System-Check</a>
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
        <code>database/migrate-newsletter_hardening.sql</code> sowie
        <code>database/migrate-newsletter_queue.sql</code> in phpMyAdmin einspielen.
        Mit SSH: <code>php scripts/migrate.php</code>.
    </div>
    <?php else: ?>
        <?php if ($worker['stale']): ?>
        <div class="alert alert-error">
            <strong>⚠ Die Newsletter-Warteschlange wird nicht abgearbeitet.</strong>
            <?= nf($worker['pending_work']) ?> Mail(s) warten in der Warteschlange.
            <?php if ($worker['last_activity'] !== null): ?>
                Letzte Mailaktivität: <strong><?= e(date('d.m.Y H:i:s', strtotime((string)$worker['last_activity']))) ?></strong>
                (vor <?= nf($worker['minutes_since']) ?> Minuten).
            <?php else: ?>
                Es wurde noch <strong>keine Mailaktivität</strong> protokolliert.
            <?php endif; ?>
            <?php if (!$mailReady): ?>
                Der Newsletter-Mailkanal ist nicht eingerichtet; deshalb kann der Worker nicht senden.
            <?php else: ?>
                Bitte den Plesk-Cron prüfen:
                <code>/opt/plesk/php/8.3/bin/php scripts/newsletter-worker.php</code>
                (jede Minute).
            <?php endif; ?>
        </div>
        <?php endif; ?>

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

        <div class="stats-grid admin-stats" style="margin-bottom:1.25rem;">
            <div class="stat-card"><span class="stat-icon">⏱️</span><span class="stat-value"><?= nf($queue['queued_campaigns']) ?></span><span class="stat-label">Kampagnen in Warteschlange</span></div>
            <div class="stat-card"><span class="stat-icon">📨</span><span class="stat-value"><?= nf($queue['pending_emails']) ?></span><span class="stat-label">Mails wartend</span></div>
            <div class="stat-card"><span class="stat-icon">👋</span><span class="stat-value"><?= nf($stats['welcome_pending']) ?></span><span class="stat-label">Willkommensmails offen</span></div>
            <div class="stat-card"><span class="stat-icon">⚠️</span><span class="stat-value"><?= nf($stats['welcome_failed']) ?></span><span class="stat-label">Willkommensmails fehlgeschlagen</span></div>
        </div>

        <div class="alert" style="background:rgba(34,211,238,.10); border:1px solid rgba(34,211,238,.28);">
            <strong>Asynchroner Versand:</strong> Kampagnen und Willkommensmails werden nicht im Browser,
            sondern vom Worker in Batches verschickt. In Plesk unter <em>Geplante Aufgaben</em> jede Minute
            <code>/opt/plesk/php/8.3/bin/php scripts/newsletter-worker.php</code> ausführen.
            <?php if ($queue['last_activity']): ?>
                Letzte Mailaktivität: <strong><?= e(date('d.m.Y H:i:s', strtotime((string)$queue['last_activity']))) ?></strong>.
            <?php else: ?>
                Noch keine Mailaktivität protokolliert.
            <?php endif; ?>
        </div>

        <div class="card mb-3">
            <h2 style="margin-top:0;">Newsletter verfassen</h2>
            <p class="text-muted" style="font-size:.88rem;">
                Der Text wird als Klartext eingegeben und in der Mail als HTML dargestellt.
                Jede Mail enthält automatisch unten den Abbestelllink. Verschickt wird nur an
                <strong>aktive</strong> Abonnenten (Double-Opt-in abgeschlossen). Der Versand wird
                eingereiht und vom Worker in Batches abgearbeitet.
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
                    📤 Newsletter in die Warteschlange stellen
                </button>
                <?php if (!$mailReady): ?>
                <p class="form-hint" style="margin-top:10px;">
                    Der Versand ist gesperrt, bis der Newsletter-Mailkanal vollständig eingerichtet ist.
                </p>
                <?php endif; ?>
            </form>
        </div>

        <div class="card" style="padding:0; overflow:hidden; margin-bottom:1.25rem;">
            <div class="admin-card-head" style="padding:1rem 1.25rem;">
                <h2 style="margin:0;">Willkommensmails</h2>
            </div>
            <?php if (!$welcomeJobs): ?>
                <p class="text-muted" style="padding:0 1.25rem 1.25rem; margin:0;">Keine offenen oder fehlgeschlagenen Willkommensmails.</p>
            <?php else: ?>
            <div class="table-scroll">
                <table class="lb-table admin-table">
                    <thead>
                        <tr>
                            <th>Empfänger</th>
                            <th>Status</th>
                            <th>Versuche</th>
                            <th>Nächster Versuch</th>
                            <th>Letzter Fehler</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($welcomeJobs as $job): ?>
                        <tr>
                            <td><?= e((string)$job['email']) ?></td>
                            <td><?= e(match ((string)$job['welcome_status']) {
                                'sent'    => 'Gesendet',
                                'sending' => 'Wird gesendet',
                                'failed'  => 'Fehlgeschlagen',
                                default   => 'Wartet',
                            }) ?></td>
                            <td><?= nf((int)$job['welcome_attempts']) ?></td>
                            <td><?= !empty($job['welcome_next_attempt_at'])
                                ? e(date('d.m.Y H:i', strtotime((string)$job['welcome_next_attempt_at'])))
                                : 'manuell' ?></td>
                            <td style="max-width:280px;"><?= e((string)($job['welcome_last_error'] ?? '')) ?></td>
                            <td>
                                <?php if (($job['welcome_status'] ?? '') === 'failed'): ?>
                                <form method="post" action="<?= url('admin/newsletter.php') ?>" style="margin:0;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="retry_welcome">
                                    <input type="hidden" name="user_id" value="<?= (int)$job['user_id'] ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm">Erneut einreihen</button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <div class="card" style="padding:0; overflow:hidden;">
            <div class="admin-card-head" style="padding:1rem 1.25rem;">
                <h2 style="margin:0;">Letzte Kampagnen</h2>
            </div>
            <?php if (!$campaigns): ?>
                <p class="text-muted" style="padding:0 1.25rem 1.25rem; margin:0;">Noch keine Kampagne angelegt.</p>
            <?php else: ?>
            <div class="table-scroll">
                <table class="lb-table admin-table">
                    <thead>
                        <tr>
                            <th>Angelegt / beendet</th>
                            <th>Betreff</th>
                            <th>Empfänger</th>
                            <th>Wartend</th>
                            <th>Status</th>
                            <th>Versendet</th>
                            <th>Fehlgeschlagen</th>
                            <th>Übersprungen</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($campaigns as $campaign): ?>
                        <tr>
                            <td><?= e(date('d.m.Y H:i', strtotime((string)($campaign['finished_at'] ?? $campaign['sent_at'] ?? $campaign['created_at'])))) ?></td>
                            <td><?= e((string)$campaign['subject']) ?></td>
                            <td><?= nf((int)$campaign['recipients_total']) ?></td>
                            <td><?= nf(max(0, (int)$campaign['recipients_total']
                                - (int)$campaign['recipients_sent']
                                - (int)$campaign['recipients_failed']
                                - (int)($campaign['recipients_skipped'] ?? 0))) ?></td>
                            <td><?php
                                $campaignStatus = (string)($campaign['status'] ?? 'sending');
                                echo e(match ($campaignStatus) {
                                    'queued'  => 'In Warteschlange',
                                    'sending' => 'Wird gesendet',
                                    'sent'    => 'Gesendet',
                                    'partial' => 'Teilweise / abgebrochen',
                                    'failed'  => 'Fehlgeschlagen',
                                    default   => $campaignStatus,
                                });
                            ?></td>
                            <td><?= nf((int)$campaign['recipients_sent']) ?></td>
                            <td<?= (int)$campaign['recipients_failed'] > 0 ? ' style="color:#f87171;"' : '' ?>><?= nf((int)$campaign['recipients_failed']) ?></td>
                            <td><?= nf((int)($campaign['recipients_skipped'] ?? 0)) ?></td>
                            <td>
                                <?php if (in_array((string)$campaign['status'], ['partial', 'failed'], true)): ?>
                                <form method="post" action="<?= url('admin/newsletter.php') ?>" style="margin:0;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="retry_campaign">
                                    <input type="hidden" name="campaign_id" value="<?= (int)$campaign['id'] ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm">Fehlgeschlagene erneut</button>
                                </form>
                                <?php endif; ?>
                            </td>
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
