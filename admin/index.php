<?php
/**
 * Admin-Bereich: Übersicht (Dashboard).
 * Nur für Accounts mit role = "admin" erreichbar (require_admin()).
 */
require_once __DIR__ . '/../includes/init.php';
require_login();
require_admin();

// ------------------------------------------------------------------ Kennzahlen
$stats = [
    'users'    => (int)db_val('SELECT COUNT(*) FROM users'),
    'new7'     => (int)db_val('SELECT COUNT(*) FROM users WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)'),
    'online'   => (int)db_val('SELECT COUNT(*) FROM users WHERE last_seen >= DATE_SUB(NOW(), INTERVAL ? MINUTE)', [ONLINE_THRESHOLD_MINUTES]),
    'sessions' => (int)db_val('SELECT COUNT(*) FROM game_sessions'),
    'scores'   => (int)db_val('SELECT COUNT(*) FROM game_scores'),
    'matches'  => (int)db_val('SELECT COUNT(*) FROM multiplayer_matches WHERE status = "finished"'),
    'contact_new' => contact_new_count(),
];

// ------------------------------------------------------------------ Letzte Registrierungen
$recentUsers = dbq(
    'SELECT u.id, u.username, u.avatar, u.role, u.is_active, u.created_at, u.last_seen,
            s.level, s.total_points
       FROM users u LEFT JOIN user_stats s ON s.user_id = u.id
      ORDER BY u.id DESC LIMIT 10'
)->fetchAll();

// ------------------------------------------------------------------ Spiele-Statistik
$gameRows = dbq(
    'SELECT g.id, g.name, g.game_key,
            (SELECT COUNT(*) FROM game_sessions s WHERE s.game_id = g.id) AS sessions,
            (SELECT COUNT(*) FROM game_scores sc WHERE sc.game_id = g.id) AS scores,
            (SELECT COUNT(DISTINCT sc.user_id) FROM game_scores sc WHERE sc.game_id = g.id) AS players,
            (SELECT MAX(sc.points_earned) FROM game_scores sc WHERE sc.game_id = g.id) AS best_points
       FROM games g
      ORDER BY g.sort_order'
)->fetchAll();

// ------------------------------------------------------------------ Letzte 1v1-Partien
$recentMatches = dbq(
    'SELECT m.id, m.status, m.winner_user_id, m.created_at, g.name AS game_name,
            u1.username AS host_name, u2.username AS opp_name
       FROM multiplayer_matches m
       JOIN games g ON g.id = m.game_id
       LEFT JOIN game_participants p1 ON p1.room_id = m.room_id AND p1.is_host = 1
       LEFT JOIN users u1 ON u1.id = p1.user_id
       LEFT JOIN game_participants p2 ON p2.room_id = m.room_id AND p2.is_host = 0
       LEFT JOIN users u2 ON u2.id = p2.user_id
      ORDER BY m.id DESC LIMIT 8'
)->fetchAll();

// ------------------------------------------------------------------ Migrationen
$pendingMigrations = migration_pending();

// ------------------------------------------------------------------ Live-Abgleich
$deployStatus = deploy_status_read();
$deployAgeDays = $deployStatus ? (int)floor((time() - (int)$deployStatus['checked_at_ts']) / 86400) : null;

// ------------------------------------------------------------------ Nutzungsanalyse
$analyticsReady = analytics_schema_ready();
$an = analytics_summary(30);

page_header(['title' => 'Admin – ' . APP_NAME, 'nav' => 'admin']);
?>

<main>
<div class="container section">
    <div class="section-head">
        <h1>Admin-Bereich</h1>
        <p class="sub">Übersicht über Nutzer, Spiele und Partien – nur für dich sichtbar.</p>
    </div>

    <?= admin_subnav('index') ?>

    <?php if ($pendingMigrations): ?>
    <div class="alert alert-error mb-2">
        <strong><?= icon('alert', 14) ?> <?= count($pendingMigrations) ?> Migration(en) ausstehend:</strong>
        <?= e(implode(', ', $pendingMigrations)) ?>
        <br><span style="font-size:.88rem;">Auf dem Server im Projektordner <code>php scripts/migrate.php</code> ausführen.
        Vorher prüfen mit <code>--dry-run</code>, Details unter <a href="<?= url('admin/check.php') ?>">System-Check</a>.</span>
    </div>
    <?php endif; ?>

    <div class="stats-grid admin-stats">
        <div class="stat-card"><span class="stat-icon"><?= icon('users', 18) ?></span><span class="stat-value"><?= nf($stats['users']) ?></span><span class="stat-label">Nutzer</span></div>
        <div class="stat-card"><span class="stat-icon"><?= icon('spark', 18) ?></span><span class="stat-value"><?= nf($stats['new7']) ?></span><span class="stat-label">Neu (7 Tage)</span></div>
        <div class="stat-card"><span class="stat-icon"><?= icon('bolt', 18) ?></span><span class="stat-value"><?= nf($stats['online']) ?></span><span class="stat-label">Online jetzt</span></div>
        <div class="stat-card"><span class="stat-icon"><?= icon('gamepad', 18) ?></span><span class="stat-value"><?= nf($stats['sessions']) ?></span><span class="stat-label">Spielstarts</span></div>
        <div class="stat-card"><span class="stat-icon"><?= icon('trophy', 18) ?></span><span class="stat-value"><?= nf($stats['scores']) ?></span><span class="stat-label">Ergebnisse</span></div>
        <div class="stat-card"><span class="stat-icon"><?= icon('target', 18) ?></span><span class="stat-value"><?= nf($stats['matches']) ?></span><span class="stat-label">1v1-Partien</span></div>
        <a class="stat-card stat-card-link" href="<?= url('admin/kontakt.php?status=new') ?>" title="Offene Kontaktanfragen ansehen">
            <span class="stat-icon"><?= icon('mail', 18) ?></span>
            <span class="stat-value"><?= nf($stats['contact_new']) ?></span>
            <span class="stat-label">Offene Kontaktanfragen</span>
        </a>
    </div>

    <div class="card" style="margin-top:1rem;">
        <div class="admin-card-head">
            <h2><?= icon('refresh', 16) ?> Live-Abgleich <span class="text-muted" style="font-size:.72rem; font-weight:500;">· letzte Deploy-Prüfung</span></h2>
            <a class="btn btn-ghost btn-sm" href="<?= url('admin/check.php') ?>">System-Check</a>
        </div>
        <div style="padding:1rem 1.25rem;">
            <?php if (!$deployStatus): ?>
                <p class="text-muted" style="margin:0;">Noch keine Deploy-Prüfung gespeichert. Auf dem Server <code>php scripts/post-deploy.php https://duopen.de</code> ausführen – oder als Plesk-Deploy-Aktion eintragen.</p>
            <?php else: ?>
                <p style="margin:0 0 .6rem;">
                    <span class="badge <?= !empty($deployStatus['ok']) ? 'badge-level' : 'badge-ach' ?>">
                        <?= !empty($deployStatus['ok']) ? '✓ Deploy geprüft' : '✗ Deploy-Prüfung fehlgeschlagen' ?>
                    </span>
                    <strong><?= e((string)($deployStatus['checked_at'] ?? '?')) ?></strong>
                    · <?= nf((int)($deployStatus['checks'] ?? 0)) ?> Prüfungen
                    · <?= nf((int)($deployStatus['failures'] ?? 0)) ?> Fehler
                </p>
                <p class="text-muted" style="margin:0 0 .4rem; font-size:.9rem;">
                    Ziel: <?= e((string)($deployStatus['url'] ?? '')) ?>
                    · Version <?= e((string)($deployStatus['app_version'] ?? '?')) ?>
                    · PHP <?= e((string)($deployStatus['php'] ?? '?')) ?>
                </p>
                <p style="margin:0; font-size:.9rem;">
                    Offene Migrationen: <strong><?= count($deployStatus['pending_migrations'] ?? []) ?></strong>
                    <?php if (!empty($deployStatus['pending_migrations'])): ?>
                        – <?= e(implode(', ', (array)$deployStatus['pending_migrations'])) ?>
                    <?php endif; ?>
                </p>
                <?php if (!empty($deployStatus['failed'])): ?>
                    <p class="text-muted" style="margin:.5rem 0 0; font-size:.88rem;">
                        Fehlgeschlagen: <?= e(implode(', ', (array)$deployStatus['failed'])) ?>
                    </p>
                <?php endif; ?>
                <?php if ($deployAgeDays !== null && $deployAgeDays > 7): ?>
                    <p class="text-muted" style="margin:.5rem 0 0; font-size:.88rem;">
                        <?= icon('alert', 14) ?> Die letzte Prüfung ist <?= nf($deployAgeDays) ?> Tage alt – nach dem nächsten Deploy erneut ausführen.
                    </p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="card admin-analytics-teaser">
        <div class="admin-card-head">
            <h2><?= icon('chart', 16) ?> Nutzungsanalyse <span class="text-muted" style="font-size:.72rem; font-weight:500;">· nur mit Einwilligung, keine Gäste</span></h2>
            <a class="btn btn-ghost btn-sm" href="<?= url('admin/analytics.php') ?>">Details →</a>
        </div>
        <?php if (!$analyticsReady): ?>
            <p class="text-muted" style="padding:1rem 1.25rem;">Statistik-Tabellen fehlen – bitte die Migration einspielen.</p>
        <?php else: ?>
        <div class="an-teaser-grid">
            <div class="an-teaser"><span class="an-teaser-value"><?= nf($an['today']) ?></span><span class="an-teaser-label">Aufrufe heute</span></div>
            <div class="an-teaser"><span class="an-teaser-value"><?= nf($an['views7']) ?></span><span class="an-teaser-label">Aufrufe (7 Tage)</span></div>
            <div class="an-teaser"><span class="an-teaser-value"><?= nf($an['views30']) ?></span><span class="an-teaser-label">Aufrufe (30 Tage)</span></div>
            <div class="an-teaser"><span class="an-teaser-value"><?= nf($an['visitors30']) ?></span><span class="an-teaser-label">Nutzer (30 Tage)</span></div>
            <div class="an-teaser an-teaser-text">
                <span class="an-teaser-label">Top-Seite</span>
                <span class="an-teaser-value an-teaser-small"><?= $an['pages'] ? e($an['pages'][0]['path']) : '–' ?></span>
            </div>
            <div class="an-teaser an-teaser-text">
                <span class="an-teaser-label">Top-Region</span>
                <span class="an-teaser-value an-teaser-small"><?= $an['regions'] ? e($an['regions'][0]['label']) : '–' ?></span>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <div class="card" style="padding:0; overflow:hidden; margin-top:1.5rem;">
        <div class="admin-card-head">
            <h2><?= icon('users', 16) ?> Letzte Registrierungen</h2>
            <a class="btn btn-ghost btn-sm" href="<?= url('admin/users.php') ?>">Alle Nutzer verwalten →</a>
        </div>
        <?php if (!$recentUsers): ?>
            <p class="center text-muted" style="padding:1.5rem;">Noch keine Nutzer registriert.</p>
        <?php else: ?>
        <div class="table-scroll">
        <table class="lb-table admin-table">
            <thead>
                <tr><th>Nutzer</th><th>Rolle</th><th>Status</th><th>Level</th><th>Punkte</th><th>Registriert</th><th>Zuletzt online</th></tr>
            </thead>
            <tbody>
                <?php foreach ($recentUsers as $u): ?>
                <tr>
                    <td><a class="admin-user-link" href="<?= url('profile.php?u=' . urlencode($u['username'])) ?>"><?= avatar_html($u, 28) ?> <?= e($u['username']) ?></a></td>
                    <td><span class="badge role-<?= e($u['role'] ?? 'user') ?>"><?= ($u['role'] ?? 'user') === 'admin' ? icon('shield', 11) . ' Admin' : icon('user', 11) . ' User' ?></span></td>
                    <td><span class="badge <?= $u['is_active'] ? 'badge-easy' : 'badge-hard' ?>"><?= $u['is_active'] ? 'Aktiv' : 'Gesperrt' ?></span></td>
                    <td><?= (int)($u['level'] ?? 1) ?></td>
                    <td><?= nf($u['total_points'] ?? 0) ?></td>
                    <td><?= e(date('d.m.Y', strtotime($u['created_at']))) ?></td>
                    <td><?= e(time_ago($u['last_seen'])) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>

    <div class="admin-grid-2">
        <div class="card" style="padding:0; overflow:hidden;">
            <div class="admin-card-head"><h2><?= icon('gamepad', 16) ?> Spiele</h2></div>
            <div class="table-scroll">
            <table class="lb-table admin-table">
                <thead><tr><th>Spiel</th><th>Starts</th><th>Ergebnisse</th><th>Spieler</th><th>Beste Punkte</th></tr></thead>
                <tbody>
                    <?php foreach ($gameRows as $g): ?>
                    <tr>
                        <td><a class="admin-user-link" href="<?= url('leaderboard.php?board=game&game=' . urlencode($g['game_key'])) ?>"><?= e($g['name']) ?></a></td>
                        <td><?= nf($g['sessions']) ?></td>
                        <td><?= nf($g['scores']) ?></td>
                        <td><?= nf($g['players']) ?></td>
                        <td><?= $g['best_points'] !== null ? nf($g['best_points']) : '–' ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>

        <div class="card" style="padding:0; overflow:hidden;">
            <div class="admin-card-head"><h2><?= icon('target', 16) ?> Letzte 1v1-Partien</h2></div>
            <?php if (!$recentMatches): ?>
                <p class="center text-muted" style="padding:1.5rem;">Noch keine Partien gespielt.</p>
            <?php else: ?>
            <div class="table-scroll">
            <table class="lb-table admin-table">
                <thead><tr><th>#</th><th>Spieler</th><th>Spiel</th><th>Status</th><th>Sieger</th><th>Datum</th></tr></thead>
                <tbody>
                    <?php foreach ($recentMatches as $m): ?>
                    <tr>
                        <td>#<?= (int)$m['id'] ?></td>
                        <td><?= e($m['host_name'] ?? '?') ?> vs <?= e($m['opp_name'] ?? '?') ?></td>
                        <td><?= e($m['game_name']) ?></td>
                        <td><span class="badge <?= $m['status'] === 'finished' ? 'badge-easy' : ($m['status'] === 'active' ? 'badge-medium' : 'badge-hard') ?>"><?= e($m['status']) ?></span></td>
                        <td><?php
                            if ($m['status'] === 'finished') {
                                if ($m['winner_user_id'] === null) {
                                    echo 'Remis';
                                } else {
                                    $w = db_val('SELECT username FROM users WHERE id = ?', [$m['winner_user_id']]);
                                    echo e((string)$w ?: '?');
                                }
                            } else {
                                echo '–';
                            }
                        ?></td>
                        <td><?= e(time_ago($m['created_at'])) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
</main>

<?php page_footer(); ?>
