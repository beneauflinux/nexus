<?php
/**
 * Admin-Bereich: Details zu einem Nutzer.
 *
 * Zeigt Punkte heute und gesamt, die letzten Runden, Tageslimit-Aktionen und
 * Sperr-Ereignisse. Nur für Accounts mit role = "admin" erreichbar.
 */
require_once __DIR__ . '/../includes/init.php';
require_login();
require_admin();

// Interne Notizen verfallen nach 180 Tagen; höchstens einmal pro Tag prüfen.
admin_log_cleanup_notes();

$id = (int)($_GET['id'] ?? 0);
$blockReady = user_block_columns_ready();
$testFlagReady = db_table_has_column('users', 'is_test');

$user = $id > 0 ? db_row(
    'SELECT u.id, u.username, u.email, u.avatar, u.role, u.is_active, u.created_at, u.last_seen'
        . ($testFlagReady ? ', u.is_test' : ', 0 AS is_test')
        . ($blockReady
            ? ', u.blocked_reason, u.blocked_until,
                 (u.blocked_until IS NOT NULL AND u.blocked_until <= NOW()) AS block_expired'
            : ', NULL AS blocked_reason, NULL AS blocked_until, 0 AS block_expired')
        . ',
            s.level, s.total_points, s.games_played, s.daily_cap_reset_at, s.daily_cap_free_pass_date,
            (s.daily_cap_free_pass_date = CURDATE()) AS free_pass_today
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

$cap = points_cap_status($id);
$today = $cap['earned'];
$isTestAccount = (int)($user['is_test'] ?? 0) === 1;
// Datumswert allein reicht nicht: Ein Freipass wirkt nur bei Testkonten.
// Das Datum vergleicht die Datenbank, damit PHP- und MySQL-Zeitzone nicht
// auseinanderlaufen.
$staleFreePass = !$isTestAccount && (int)($user['free_pass_today'] ?? 0) === 1;
$legacyResetAt = null;
if (!empty($user['daily_cap_reset_at'])) {
    $resetTimestamp = strtotime((string)$user['daily_cap_reset_at']);
    if ($resetTimestamp !== false && $resetTimestamp >= strtotime('today')) {
        $legacyResetAt = date('d.m.Y H:i', $resetTimestamp);
    }
}
$logReady = admin_log_ready();
$notesReady = admin_log_notes_ready();

/** Tabelle mit Zeit, Admin, Aktion, Details und optional der internen Notiz. */
$renderHistory = static function (array $rows, string $empty) use ($notesReady): void {
    if (!$rows): ?>
        <p class="text-muted"><?= e($empty) ?></p>
    <?php else: ?>
        <div class="table-scroll">
            <table class="lb-table admin-table">
                <thead><tr><th>Zeit</th><th>Admin</th><th>Aktion</th><th>Details</th><?php if ($notesReady): ?><th>Notiz</th><?php endif; ?></tr></thead>
                <tbody>
                    <?php foreach ($rows as $entry): ?>
                    <tr>
                        <td class="admin-action-time"><?= e(date('d.m.Y H:i', strtotime((string)$entry['created_at']))) ?></td>
                        <td>@<?= e((string)$entry['actor_username']) ?></td>
                        <td><span class="badge badge-cat"><?= e(admin_log_label((string)$entry['action'])) ?></span></td>
                        <td class="admin-action-details"><?= e(admin_log_details_text((string)($entry['details'] ?? ''))) ?></td>
                        <?php if ($notesReady): ?><td class="admin-action-note"><?= e((string)($entry['note'] ?? '')) ?></td><?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif;
};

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

$capActions = [];
$blocks = [];
$inventoryActions = [];
$inventoryCount = db_table_exists('user_entitlements')
    ? (int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND kind = "cosmetic"', [$id])
    : 0;
if ($logReady) {
    $noteColumn = admin_log_notes_ready() ? 'note' : 'NULL AS note';
    $capActions = dbq(
        'SELECT actor_username, action, details, ' . $noteColumn . ', created_at
           FROM admin_actions
          WHERE target_id = ? AND action IN ("reset_cap", "add_allowance", "free_pass")
          ORDER BY id DESC LIMIT 10',
        [$id]
    )->fetchAll();
    $blocks = dbq(
        'SELECT actor_username, action, details, ' . $noteColumn . ', created_at
           FROM admin_actions
          WHERE target_id = ? AND action IN ("block", "unblock")
          ORDER BY id DESC LIMIT 10',
        [$id]
    )->fetchAll();
    $inventoryActions = dbq(
        'SELECT actor_username, action, details, ' . $noteColumn . ', created_at
           FROM admin_actions
          WHERE target_id = ? AND action IN ("inventory_add", "inventory_remove", "inventory_restore")
          ORDER BY id DESC LIMIT 10',
        [$id]
    )->fetchAll();
}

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
                <?php if ($isTestAccount): ?>
                <span class="badge badge-cat" title="Testkonto: Freipass erlaubt">Testkonto</span>
                <?php endif; ?>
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
        <?= icon('alert', 14) ?> Die Tabelle <code>admin_actions</code> fehlt. Tageslimit-Aktionen und Sperren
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
            <span class="stat-label">Punkte heute (<?= $cap['free_pass'] ? 'Freipass' : 'von ' . nf($cap['limit']) ?>)</span>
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
            <span class="stat-icon"><?= icon('unlock', 18) ?></span>
            <span class="stat-value" style="font-size:1.05rem;"><?= $cap['free_pass'] ? 'Freipass' : '+' . nf($cap['bonus']) ?></span>
            <span class="stat-label"><?= $cap['free_pass'] ? 'Tageslimit bis Mitternacht aufgehoben' : 'Zusatz heute · Limit ' . nf($cap['limit']) ?></span>
        </div>
    </div>

    <?php if ($staleFreePass): ?>
    <div class="alert alert-info" style="margin-top:1rem;">
        <?= icon('info', 14) ?> <strong>Freipass ohne Wirkung:</strong>
        Für heute ist ein Freipass gespeichert, aber dieses Konto ist kein Testkonto.
        Das Tageslimit bleibt aktiv; ein Freipass ist nur für Testkonten möglich.
    </div>
    <?php endif; ?>

    <?php if ($legacyResetAt !== null): ?>
    <div class="alert alert-info" style="margin-top:1rem;">
        <?= icon('info', 14) ?> <strong>Alter Reset heute (<?= e($legacyResetAt) ?>):</strong>
        Nur ein Hinweis. Das Tageslimit begann trotzdem um Mitternacht; der alte Zeitstempel
        startet das Limit nicht neu. Neue Aktionen nutzen den Zusatz oder Freipass.
    </div>
    <?php endif; ?>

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
                <h2><?= icon('refresh', 16) ?> Tageslimit-Verlauf</h2>
                <p class="card-sub">Die letzten 10 protokollierten Zusätze, Freipässe und alten Resets. Ein Zusatz oder Freipass gilt nur für den Tag der Aktion; ein Freipass wirkt nur bei Testkonten.</p>
            </div>
        </div>
        <?php $renderHistory($capActions, $logReady ? 'Noch keine Tageslimit-Aktionen protokolliert.' : 'Protokoll nicht verfügbar.'); ?>
    </section>

    <section class="card mt-2">
        <div class="card-head">
            <div>
                <h2><?= icon('lock', 16) ?> Sperren &amp; Entsperren</h2>
                <p class="card-sub">Die letzten 10 protokollierten Ereignisse. Automatische Freigaben beim Login stehen nicht im Protokoll; der aktuelle Stand steht oben.</p>
            </div>
        </div>
        <?php $renderHistory($blocks, $logReady ? 'Noch keine Sperren protokolliert.' : 'Protokoll nicht verfügbar.'); ?>
    </section>

    <section class="card mt-2" id="inventar">
        <div class="card-head">
            <div>
                <h2><?= icon('spark', 16) ?> Inventar-Verlauf</h2>
                <p class="card-sub"><?= nf($inventoryCount) ?> Artikel im Inventar. Die letzten 10 Änderungen; Hinzufügen, Entfernen und Wiederherstellen im öffentlichen Profil.</p>
            </div>
            <?php if ($user['is_active']): ?>
            <a class="btn btn-ghost btn-sm" href="<?= url('profile.php?u=' . urlencode((string)$user['username']) . '#kosmetik') ?>">
                <?= icon('external', 12) ?> Inventar verwalten
            </a>
            <?php endif; ?>
        </div>
        <?php $renderHistory($inventoryActions, $logReady ? 'Noch keine Inventar-Änderungen protokolliert.' : 'Protokoll nicht verfügbar.'); ?>
    </section>
</div>
</main>

<?php page_footer(); ?>
