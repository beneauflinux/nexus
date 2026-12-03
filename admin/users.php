<?php
/**
 * Admin-Bereich: Nutzerverwaltung (Suche, Rolle setzen, sperren/entsperren).
 * Nur für Accounts mit role = "admin" erreichbar (require_admin()).
 */
require_once __DIR__ . '/../includes/init.php';
require_login();
require_admin();

$me = current_user();
const USERS_PER_PAGE = 25;

// ------------------------------------------------------------------ Aktionen (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF für klassische Form-Posts selbst prüfen (Redirect statt JSON-Fehler)
    $sent = $_POST['csrf_token'] ?? '';
    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$sent)) {
        redirect('admin/users.php?err=' . urlencode('Ungültiges Sicherheitstoken – bitte erneut versuchen.'));
    }

    $action = $_POST['action'] ?? '';
    $uid    = (int)($_POST['user_id'] ?? 0);
    $backQ  = $_POST['back'] ?? '';
    $back   = 'admin/users.php' . (is_string($backQ) && str_starts_with($backQ, '?') ? $backQ : '');

    if ($uid === (int)$me['id']) {
        redirect($back . (str_contains($back, '?') ? '&' : '?') . 'err=' . urlencode('Deinen eigenen Account kannst du nicht ändern.'));
    }

    $target = db_row('SELECT id, username, role, is_active FROM users WHERE id = ?', [$uid]);
    if (!$target) {
        redirect($back . (str_contains($back, '?') ? '&' : '?') . 'err=' . urlencode('Nutzer nicht gefunden.'));
    }

    if ($action === 'set_role') {
        $role = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'user';
        dbq('UPDATE users SET role = ? WHERE id = ?', [$role, $uid]);
        redirect($back . (str_contains($back, '?') ? '&' : '?') . 'ok=' . urlencode(
            $role === 'admin' ? "@{$target['username']} ist jetzt Admin." : "@{$target['username']} ist jetzt normaler Nutzer."
        ));
    }

    if ($action === 'set_active') {
        $active = !empty($_POST['active']) ? 1 : 0;
        dbq('UPDATE users SET is_active = ? WHERE id = ?', [$active, $uid]);
        redirect($back . (str_contains($back, '?') ? '&' : '?') . 'ok=' . urlencode(
            $active ? "Sperre für @{$target['username']} aufgehoben." : "@{$target['username']} wurde gesperrt."
        ));
    }

    redirect($back . (str_contains($back, '?') ? '&' : '?') . 'err=' . urlencode('Unbekannte Aktion.'));
}

// ------------------------------------------------------------------ Suche + Pagination
$q    = trim($_GET['q'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$back = '?q=' . urlencode($q) . '&page=' . $page;

$where  = '';
$params = [];
if ($q !== '') {
    $where  = ' WHERE u.username LIKE ? OR u.email LIKE ? ';
    $like   = '%' . $q . '%';
    $params = [$like, $like];
}

$total = (int)db_val('SELECT COUNT(*) FROM users u' . $where, $params);
$pages = max(1, (int)ceil($total / USERS_PER_PAGE));
$page  = min($page, $pages);
$offset = ($page - 1) * USERS_PER_PAGE;

$users = dbq(
    'SELECT u.id, u.username, u.email, u.avatar, u.role, u.is_active, u.created_at, u.last_seen,
            s.level, s.total_points
       FROM users u LEFT JOIN user_stats s ON s.user_id = u.id'
    . $where .
    ' ORDER BY u.id DESC
      LIMIT ' . USERS_PER_PAGE . ' OFFSET ' . $offset,
    $params
)->fetchAll();

page_header(['title' => 'Nutzerverwaltung – Admin', 'nav' => 'admin']);
?>

<div class="container section">
    <div class="section-head">
        <h1>👥 Nutzerverwaltung</h1>
        <p class="sub"><?= nf($total) ?> Nutzer gefunden – Rollen verwalten und Accounts sperren.</p>
    </div>

    <div class="admin-subnav">
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/index.php') ?>">← Übersicht</a>
        <span class="admin-subnav-active">👥 Nutzer</span>
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/newsletter.php') ?>">📧 Newsletter</a>
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/analytics.php') ?>">📈 Analyse</a>
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/store.php') ?>">🎛 Shop</a>
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/check.php') ?>">🩺 System-Check</a>
    </div>

    <div style="display:flex; gap:.75rem; flex-wrap:wrap; align-items:center; margin-bottom:1rem;">
        <form method="get" action="<?= url('admin/users.php') ?>" class="flex gap-1" style="margin-left:auto;">
            <input class="input" type="search" name="q" value="<?= e($q) ?>" placeholder="Name oder E-Mail suchen…" style="max-width:280px;">
            <button class="btn btn-primary btn-sm" type="submit">Suchen</button>
            <?php if ($q !== ''): ?><a class="btn btn-ghost btn-sm" href="<?= url('admin/users.php') ?>">✕</a><?php endif; ?>
        </form>
    </div>

    <?php if (!empty($_GET['ok'])): ?>
    <div class="alert alert-success">✅ <?= e($_GET['ok']) ?></div>
    <?php elseif (!empty($_GET['err'])): ?>
    <div class="alert alert-error">⚠ <?= e($_GET['err']) ?></div>
    <?php endif; ?>

    <?php if (!$users): ?>
    <div class="card center text-muted">Keine Nutzer gefunden.</div>
    <?php else: ?>
    <div class="card" style="padding:0; overflow:hidden;">
        <div class="table-scroll">
        <table class="lb-table admin-table">
            <thead>
                <tr><th>Nutzer</th><th>E-Mail</th><th>Rolle</th><th>Status</th><th>Level</th><th>Punkte</th><th>Registriert</th><th>Zuletzt online</th><th style="text-align:right;">Aktionen</th></tr>
            </thead>
            <tbody>
                <?php foreach ($users as $u): ?>
                <tr>
                    <td><a class="admin-user-link" href="<?= url('profile.php?u=' . urlencode($u['username'])) ?>"><?= avatar_html($u, 28) ?> <?= e($u['username']) ?></a></td>
                    <td class="admin-email"><?= e($u['email']) ?></td>
                    <td><span class="badge role-<?= e($u['role'] ?? 'user') ?>"><?= ($u['role'] ?? 'user') === 'admin' ? '🛡 Admin' : '👤 User' ?></span></td>
                    <td><span class="badge <?= $u['is_active'] ? 'badge-easy' : 'badge-hard' ?>"><?= $u['is_active'] ? 'Aktiv' : 'Gesperrt' ?></span></td>
                    <td><?= (int)($u['level'] ?? 1) ?></td>
                    <td>💠 <?= nf($u['total_points'] ?? 0) ?></td>
                    <td><?= e(date('d.m.Y', strtotime($u['created_at']))) ?></td>
                    <td><?= e(time_ago($u['last_seen'])) ?></td>
                    <td>
                        <?php if ((int)$u['id'] === (int)$me['id']): ?>
                            <span class="text-muted admin-self-hint">Das bist du</span>
                        <?php else: ?>
                        <div class="admin-actions">
                            <form method="post" action="<?= url('admin/users.php') ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="set_role">
                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                <input type="hidden" name="back" value="<?= e($back) ?>">
                                <input type="hidden" name="role" value="<?= ($u['role'] ?? 'user') === 'admin' ? 'user' : 'admin' ?>">
                                <button class="btn btn-ghost btn-sm" type="submit" title="Rolle wechseln">
                                    <?= ($u['role'] ?? 'user') === 'admin' ? '⬇ zu User' : '⬆ zu Admin' ?>
                                </button>
                            </form>
                            <form method="post" action="<?= url('admin/users.php') ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="set_active">
                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                <input type="hidden" name="back" value="<?= e($back) ?>">
                                <input type="hidden" name="active" value="<?= $u['is_active'] ? '0' : '1' ?>">
                                <button class="btn <?= $u['is_active'] ? 'btn-danger' : 'btn-primary' ?> btn-sm" type="submit">
                                    <?= $u['is_active'] ? '🔒 Sperren' : '🔓 Entsperren' ?>
                                </button>
                            </form>
                        </div>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>

    <?php if ($pages > 1): ?>
    <div class="admin-pagination">
        <?php if ($page > 1): ?>
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/users.php?q=' . urlencode($q) . '&page=' . ($page - 1)) ?>">← Zurück</a>
        <?php endif; ?>
        <span class="text-muted">Seite <?= $page ?> von <?= $pages ?></span>
        <?php if ($page < $pages): ?>
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/users.php?q=' . urlencode($q) . '&page=' . ($page + 1)) ?>">Weiter →</a>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<?php page_footer(); ?>
