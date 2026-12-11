<?php
/**
 * Admin-Bereich: Details zu einem Nutzer.
 *
 * Zeigt Punkte heute und gesamt, die letzten Runden, Tageslimit-Resets und
 * Sperr-Ereignisse. Nur für Accounts mit role = "admin" erreichbar.
 */
require_once __DIR__ . '/../includes/init.php';
require_login();
require_admin();

$id = (int)($_GET['id'] ?? 0);
$blockReady = user_block_columns_ready();

$user = $id > 0 ? db_row(
    'SELECT u.id, u.username, u.email, u.avatar, u.role, u.is_active, u.created_at, u.last_seen'
        . ($blockReady
            ? ', u.blocked_reason, u.blocked_until,
                 (u.blocked_until IS NOT NULL AND u.blocked_until <= NOW()) AS block_expired'
            : ', NULL AS blocked_reason, NULL AS blocked_until, 0 AS block_expired')
        . ',
            s.level, s.total_points, s.games_played, s.daily_cap_reset_at
       FROM users u
       LEFT JOIN user_stats s ON s.user_id = u.id
      WHERE u.id = ?',
    [$id]
) : null;

if (!$user) {
    http_response_code(404);
    page_header(['title' => 'Nutzer nicht gefunden – Admin', 'nav' => 'admin']);
    ?>
    <main>
    <div class="container section">
        <div class="section-head">
            <h1>Nutzer nicht gefunden</h1>
        </div>
        <?= admin_subnav('users') ?>
        <div class="card center">
            <p class="text-muted">Dieses Konto gibt es nicht oder es wurde gelöscht.</p>
            <a class="btn btn-primary" href="<?= url('admin/users.php') ?>">Zur Nutzerverwaltung</a>
        </div>
    </div>
    </main>
    <?php
    page_footer();
    exit;
}

$today = points_earned_today($id);
$logReady = admin_log_ready();

$rounds = dbq(
            'SELECT gs.created_at, gs.difficulty, gs.score_value, gs.points_earned, gs.xp_earned, gs.won,
            g.name AS game_name, g.game_key, g.score_label
       FROM game_scores gs
       JOIN games g ON g.id = gs.game_id
      WHERE gs.user_id = ?
      ORDER BY gs.created_at DESC, gs.id DESC
      LIMIT 15',
    [$id]
)->fetchAll();

$resets = [];
$blocks = [];
if ($logReady) {
    $resets = dbq(
        'SELECT actor_username, details, created_at
           FROM admin_actions
          WHERE target_id = ? AND action = "reset_cap"
          ORDER BY id DESC LIMIT 10',
        [$id]
    )->fetchAll();
    $blocks = dbq(
        'SELECT actor_username, action, details, created_at
           FROM admin_actions
          WHERE target_id = ? AND action IN ("block", "unblock")
          ORDER BY id DESC LIMIT 10',
        [$id]
    )->fetchAll();
}

$resetAt = !empty($user['daily_cap_reset_at'])
    ? date('d.m.Y H:i', strtotime((string)$user['daily_cap_reset_at']))
    : '–';

page_header(['title' => 'Nutzerdetails – Admin', 'nav' => 'admin']);
?>

<main>
<div class="container section">
    <div class="section-head">
        <div>
            <p class="sub"><a href="<?= url('admin/users.php') ?>">← Zur Nutzerverwaltung</a></p>
            <div class="flex" style="align-items:center; gap:.6rem; flex-wrap:wrap;">
                <?= avatar_html($user, 40) ?>
                <h1 style="margin:0;">@<?= e($user['username']) ?></h1>
            </div>
            <p class="sub">
                <?= e($user['email']) ?> ·
                <span class="badge role-<?= e($user['role'] ?? 'user') ?>">
                    <?= ($user['role'] ?? 'user') === 'admin' ? icon('shield', 11) . ' Admin' : icon('user', 11) . ' User' ?>
                </span>
                <span class="badge <?= $user['is_active'] ? 'badge-easy' : 'badge-hard' ?>">
                    <?= $user['is_active'] ? 'Aktiv' : 'Gesperrt' ?>
                </span>
                · Level <?= (int)($user['level'] ?? 1) ?>
                · Mitglied seit <?= e(date('d.m.Y', strtotime((string)$user['created_at']))) ?>
                · Zuletzt online <?= e(time_ago($user['last_seen'])) ?>
            </p>
        </div>
        <a class="btn btn-ghost btn-sm" href="<?= url('profile.php?u=' . urlencode((string)$user['username'])) ?>">
            <?= icon('external', 12) ?> Öffentliches Profil
        </a>
    </div>

    <?= admin_subnav('users') ?>

    <?php if (!$logReady): ?>
    <div class="alert alert-error">
        <?= icon('alert', 14) ?> Die Tabelle <code>admin_actions</code> fehlt. Resets und Sperren
        werden deshalb nicht angezeigt. Bitte im Projektordner <code>php scripts/migrate.php</code> ausführen.
    </div>
    <?php endif; ?>

    <?php if (!$user['is_active']): ?>
    <div class="alert alert-error">
        <strong><?= icon('lock', 14) ?> Konto ist gesperrt.</strong><br>
        Grund: <?= e($user['blocked_reason'] ?: 'Kein Grund hinterlegt') ?><br>
        <?php if (!empty($user['blocked_until'])): ?>
            Bis <?= e(user_block_end_date((string)$user['blocked_until'])) ?>
            <?php if ($user['block_expired']): ?> · abgelaufen – wird beim nächsten Login aufgehoben<?php endif; ?>
        <?php else: ?>
            Unbefristet
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="stats-grid">
        <div class="stat-card">
            <span class="stat-icon"><?= icon('coin', 18) ?></span>
            <span class="stat-value"><?= nf($today) ?></span>
            <span class="stat-label">Punkte heute (von <?= nf(POINTS_DAILY_CAP) ?>)</span>
        </div>
        <div class="stat-card">
            <span class="stat-icon"><?= icon('trophy', 18) ?></span>
            <span class="stat-value"><?= nf((int)($user['total_points'] ?? 0)) ?></span>
            <span class="stat-label">Punkte gesamt</span>
        </div>
        <div class="stat-card">
            <span class="stat-icon"><?= icon('gamepad', 18) ?></span>
            <span class="stat-value"><?= nf((int)($user['games_played'] ?? 0)) ?></span>
            <span class="stat-label">Runden gespielt</span>
        </div>
        <div class="stat-card">
            <span class="stat-icon"><?= icon('refresh', 18) ?></span>
            <span class="stat-value" style="font-size:1.05rem;"><?= e($resetAt) ?></span>
            <span class="stat-label">Letzter Tageslimit-Reset</span>
        </div>
    </div>

    <section class="card mt-2">
        <div class="card-head">
            <div>
                <h2><?= icon('gamepad', 16) ?> Letzte Runden</h2>
                <p class="card-sub">Die letzten 15 Einträge aus den Spielergebnissen.</p>
            </div>
        </div>
        <?php if (!$rounds): ?>
        <p class="text-muted">Noch keine Runden gespielt.</p>
        <?php else: ?>
        <div class="table-scroll">
            <table class="lb-table admin-table">
                <thead>
                    <tr><th>Zeit</th><th>Spiel</th><th>Stufe</th><th>Ergebnis</th><th>Punkte</th><th>XP</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($rounds as $round): ?>
                    <?php
                        $roundDifficulty = (string)$round['difficulty'];
                        $roundIsTime = (string)$round['game_key'] === 'sudoku';
                        $roundValue = $roundIsTime
                            ? format_time((int)$round['score_value'])
                            : nf((int)$round['score_value']);
                        $roundValueLabel = $roundIsTime ? 'Zeit' : (string)$round['score_label'];
                    ?>
                    <tr>
                        <td class="admin-action-time"><?= e(date('d.m.Y H:i', strtotime((string)$round['created_at']))) ?></td>
                        <td>
                            <?= e((string)$round['game_name']) ?>
                            <?php if (!empty($round['won'])): ?><span class="badge badge-easy">Sieg</span><?php endif; ?>
                        </td>
                        <td><span class="badge badge-<?= e($roundDifficulty) ?>"><?= e(difficulty_label($roundDifficulty)) ?></span></td>
                        <td><strong><?= e($roundValue) ?></strong> <span class="text-muted" style="font-size:.72rem;"><?= e($roundValueLabel) ?></span></td>
                        <td><?= nf((int)$round['points_earned']) ?></td>
                        <td><?= nf((int)$round['xp_earned']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <section class="card mt-2">
        <div class="card-head">
            <div>
                <h2><?= icon('refresh', 16) ?> Tageslimit-Resets</h2>
                <p class="card-sub">Die letzten 10 protokollierten Resets. Ältere Resets stehen nicht im Protokoll; der Zeitpunkt oben kommt aus dem Nutzerkonto.</p>
            </div>
        </div>
        <?php if (!$resets): ?>
        <p class="text-muted"><?= $logReady ? 'Noch keine Resets protokolliert.' : 'Protokoll nicht verfügbar.' ?></p>
        <?php else: ?>
        <div class="table-scroll">
            <table class="lb-table admin-table">
                <thead><tr><th>Zeit</th><th>Admin</th><th>Details</th></tr></thead>
                <tbody>
                    <?php foreach ($resets as $entry): ?>
                    <tr>
                        <td class="admin-action-time"><?= e(date('d.m.Y H:i', strtotime((string)$entry['created_at']))) ?></td>
                        <td>@<?= e((string)$entry['actor_username']) ?></td>
                        <td class="admin-action-details"><?= e((string)($entry['details'] ?? '')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <section class="card mt-2">
        <div class="card-head">
            <div>
                <h2><?= icon('lock', 16) ?> Sperren &amp; Entsperren</h2>
                <p class="card-sub">Die letzten 10 protokollierten Ereignisse. Automatische Freigaben beim Login stehen nicht im Protokoll; der aktuelle Stand steht oben.</p>
            </div>
        </div>
        <?php if (!$blocks): ?>
        <p class="text-muted"><?= $logReady ? 'Noch keine Sperren protokolliert.' : 'Protokoll nicht verfügbar.' ?></p>
        <?php else: ?>
        <div class="table-scroll">
            <table class="lb-table admin-table">
                <thead><tr><th>Zeit</th><th>Admin</th><th>Aktion</th><th>Details</th></tr></thead>
                <tbody>
                    <?php foreach ($blocks as $entry): ?>
                    <tr>
                        <td class="admin-action-time"><?= e(date('d.m.Y H:i', strtotime((string)$entry['created_at']))) ?></td>
                        <td>@<?= e((string)$entry['actor_username']) ?></td>
                        <td><span class="badge badge-cat"><?= e(admin_log_label((string)$entry['action'])) ?></span></td>
                        <td class="admin-action-details"><?= e((string)($entry['details'] ?? '')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>
</main>

<?php page_footer(); ?>
