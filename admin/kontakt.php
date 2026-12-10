<?php
/**
 * Admin-Bereich: Kontaktanfragen lesen und verwalten.
 * Nur für Accounts mit role = "admin" erreichbar (require_admin()).
 */
require_once __DIR__ . '/../includes/init.php';
require_login();
require_admin();

const CONTACT_PER_PAGE = 25;

$me = current_user();
$notice = isset($_GET['ok']) && is_string($_GET['ok']) ? trim($_GET['ok']) : '';
$error  = isset($_GET['err']) && is_string($_GET['err']) ? trim($_GET['err']) : '';

$schemaReady = contact_schema_ready();
if ($schemaReady) {
    contact_cleanup();
}

$listStatus = isset($_GET['status']) && is_string($_GET['status']) ? $_GET['status'] : 'all';
if (!in_array($listStatus, ['all', 'new', 'read', 'done'], true)) {
    $listStatus = 'all';
}
$q = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
$page = max(1, (int)($_GET['page'] ?? 1));
$id = max(0, (int)($_GET['id'] ?? 0));

$listUrl = static function (string $status, string $query, int $pageNo): string {
    return 'admin/kontakt.php?status=' . urlencode($status)
        . '&q=' . urlencode($query)
        . '&page=' . $pageNo;
};
$withQuery = static function (string $path, string $key, string $value): string {
    return $path . (str_contains($path, '?') ? '&' : '?') . $key . '=' . urlencode($value);
};

// ------------------------------------------------------------------ Aktionen (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        redirect('admin/kontakt.php?err=' . urlencode('Ungültiges Sicherheitstoken – bitte erneut versuchen.'));
    }
    if (!$schemaReady) {
        redirect('admin/kontakt.php?err=' . urlencode('Die Kontakt-Tabelle fehlt. Bitte die Migration ausführen.'));
    }

    $action = (string)($_POST['action'] ?? '');
    $requestId = (int)($_POST['id'] ?? 0);
    $returnTo = (string)($_POST['return'] ?? '') === 'detail' ? 'detail' : 'list';

    $postStatus = (string)($_POST['status'] ?? 'all');
    if (!in_array($postStatus, ['all', 'new', 'read', 'done'], true)) {
        $postStatus = 'all';
    }
    $postQ = trim((string)($_POST['q'] ?? ''));
    $postPage = max(1, (int)($_POST['page'] ?? 1));
    $returnList = $listUrl($postStatus, $postQ, $postPage);
    $returnDetail = 'admin/kontakt.php?id=' . $requestId;

    if ($requestId <= 0 || !db_row('SELECT id FROM contact_requests WHERE id = ?', [$requestId])) {
        redirect($withQuery($returnList, 'err', 'Anfrage nicht gefunden.'));
    }

    if ($action === 'done') {
        dbq(
            "UPDATE contact_requests
                SET status = 'done', handled_at = NOW(), handled_by = ?
              WHERE id = ?",
            [(int)$me['id'], $requestId]
        );
        $target = $returnTo === 'detail' ? $returnDetail : $returnList;
        redirect($withQuery($target, 'ok', 'Anfrage #' . $requestId . ' wurde als erledigt markiert.'));
    }

    if ($action === 'reopen') {
        dbq(
            "UPDATE contact_requests
                SET status = 'read', read_at = COALESCE(read_at, NOW()),
                    handled_at = NULL, handled_by = NULL
              WHERE id = ?",
            [$requestId]
        );
        $target = $returnTo === 'detail' ? $returnDetail : $returnList;
        redirect($withQuery($target, 'ok', 'Anfrage #' . $requestId . ' ist wieder offen.'));
    }

    if ($action === 'delete') {
        dbq('DELETE FROM contact_requests WHERE id = ?', [$requestId]);
        redirect($withQuery($returnList, 'ok', 'Anfrage #' . $requestId . ' wurde gelöscht.'));
    }

    redirect($withQuery($returnList, 'err', 'Unbekannte Aktion.'));
}

// ------------------------------------------------------------------ Daten laden
$fetchRequest = static function (int $requestId): ?array {
    return db_row(
        'SELECT r.*, u.username, h.username AS handler_name
           FROM contact_requests r
           LEFT JOIN users u ON u.id = r.user_id
           LEFT JOIN users h ON h.id = r.handled_by
          WHERE r.id = ?',
        [$requestId]
    );
};

$request = null;
$requests = [];
$total = 0;
$pages = 1;

if ($schemaReady && $id > 0) {
    $request = $fetchRequest($id);
    if (!$request) {
        redirect($withQuery($listUrl($listStatus, $q, $page), 'err', 'Anfrage nicht gefunden.'));
    }

    // Beim Öffnen gilt die Anfrage als gelesen.
    if ($request['status'] === 'new') {
        dbq("UPDATE contact_requests SET status = 'read', read_at = NOW() WHERE id = ? AND status = 'new'", [$id]);
        $request = $fetchRequest($id);
    }
} elseif ($schemaReady) {
    $where = [];
    $params = [];

    if ($listStatus !== 'all') {
        $where[] = 'r.status = ?';
        $params[] = $listStatus;
    }
    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = '(r.name LIKE ? OR r.email LIKE ? OR r.subject LIKE ? OR r.message LIKE ?)';
        array_push($params, $like, $like, $like, $like);
    }

    $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $total = (int)db_val('SELECT COUNT(*) FROM contact_requests r' . $whereSql, $params);
    $pages = max(1, (int)ceil($total / CONTACT_PER_PAGE));
    $page = min($page, $pages);
    $offset = ($page - 1) * CONTACT_PER_PAGE;

    $requests = dbq(
        "SELECT r.id, r.name, r.email, r.topic, r.subject, r.status, r.created_at, r.user_id, u.username
           FROM contact_requests r
           LEFT JOIN users u ON u.id = r.user_id"
        . $whereSql
        . " ORDER BY FIELD(r.status, 'new', 'read', 'done'), r.created_at DESC
            LIMIT " . CONTACT_PER_PAGE . ' OFFSET ' . $offset,
        $params
    )->fetchAll();
}

$detailUrl = static function (int $requestId) use ($listStatus, $q, $page): string {
    return 'admin/kontakt.php?id=' . $requestId
        . '&status=' . urlencode($listStatus)
        . '&q=' . urlencode($q)
        . '&page=' . $page;
};

$pageTitle = $request ? 'Kontaktanfrage #' . (int)$request['id'] : 'Kontaktanfragen';
page_header(['title' => $pageTitle . ' – Admin', 'nav' => 'admin']);
?>

<main>
<div class="container section">
    <div class="section-head">
        <h1><?= e($pageTitle) ?></h1>
        <p class="sub"><?= $request
            ? 'Anfrage lesen, beantworten oder als erledigt markieren.'
            : 'Anfragen aus dem öffentlichen Kontaktformular.' ?></p>
    </div>

    <?= admin_subnav('contact') ?>

    <?php if ($notice !== ''): ?>
    <div class="alert alert-success"><?= icon('check', 14) ?> <?= e($notice) ?></div>
    <?php elseif ($error !== ''): ?>
    <div class="alert alert-error"><?= icon('alert', 14) ?> <?= e($error) ?></div>
    <?php endif; ?>

    <?php if (!$schemaReady): ?>
    <div class="alert alert-error">
        <strong><?= icon('alert', 14) ?> Die Kontakt-Tabelle fehlt.</strong>
        Bitte die Migration <code>database/migrate-contact-requests.sql</code> einspielen.
        Mit SSH: <code>php scripts/migrate.php</code>. Ohne SSH die Datei in phpMyAdmin importieren.
    </div>
    <?php elseif ($request): ?>
    <?php
        $mailto = 'mailto:' . (string)$request['email']
            . '?subject=' . rawurlencode('Re: ' . (string)$request['subject']);
    ?>
    <div style="display:flex; gap:.75rem; flex-wrap:wrap; align-items:center; margin-bottom:1rem;">
        <a class="btn btn-ghost btn-sm" href="<?= url($listUrl($listStatus, $q, $page)) ?>">← Zur Liste</a>
        <span class="badge <?= e(contact_status_class((string)$request['status'])) ?>">
            <?= e(contact_status_label((string)$request['status'])) ?>
        </span>
        <?php if (!empty($request['handled_at'])): ?>
        <span class="text-muted" style="font-size:.8rem;">
            Erledigt am <?= e(date('d.m.Y H:i', strtotime((string)$request['handled_at']))) ?>
            <?= !empty($request['handler_name']) ? 'von @' . e((string)$request['handler_name']) : '' ?>
        </span>
        <?php endif; ?>
    </div>

    <div class="admin-grid-2">
        <div class="card" style="padding:0; overflow:hidden;">
            <div class="admin-card-head">
                <h2><?= icon('mail', 16) ?> <?= e((string)$request['subject']) ?></h2>
            </div>
            <div style="padding:1.1rem 1.25rem 1.35rem;">
                <p class="text-muted" style="margin-top:0; font-size:.86rem; line-height:1.7;">
                    Von <strong><?= e((string)$request['name']) ?></strong>
                    · <a href="<?= e($mailto) ?>"><?= e((string)$request['email']) ?></a><br>
                    Thema: <?= e(contact_topic_label((string)$request['topic'])) ?>
                    · Eingegangen: <?= e(date('d.m.Y H:i', strtotime((string)$request['created_at']))) ?>
                    <?php if (!empty($request['user_id']) && !empty($request['username'])): ?>
                    · Konto: <a href="<?= url('profile.php?u=' . urlencode((string)$request['username'])) ?>">@<?= e((string)$request['username']) ?></a>
                    <?php else: ?>
                    · Gast
                    <?php endif; ?>
                </p>
                <div class="contact-message"><?= nl2br(e((string)$request['message'])) ?></div>
            </div>
        </div>

        <aside class="card" style="padding:1.25rem;">
            <h2 style="margin-top:0;">Aktionen</h2>
            <p class="text-muted" style="font-size:.86rem;">
                Antworte direkt per E-Mail. Danach kannst du die Anfrage als erledigt markieren.
            </p>
            <a class="btn btn-primary" href="<?= e($mailto) ?>"><?= icon('mail', 14) ?> Antworten</a>

            <div class="admin-actions" style="justify-content:flex-start; margin-top:1rem;">
                <?php if ($request['status'] === 'done'): ?>
                <form method="post" action="<?= url('admin/kontakt.php') ?>" style="margin:0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="reopen">
                    <input type="hidden" name="id" value="<?= (int)$request['id'] ?>">
                    <input type="hidden" name="return" value="detail">
                    <input type="hidden" name="status" value="<?= e($listStatus) ?>">
                    <input type="hidden" name="q" value="<?= e($q) ?>">
                    <input type="hidden" name="page" value="<?= (int)$page ?>">
                    <button class="btn btn-secondary btn-sm" type="submit"><?= icon('refresh', 13) ?> Wieder öffnen</button>
                </form>
                <?php else: ?>
                <form method="post" action="<?= url('admin/kontakt.php') ?>" style="margin:0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="done">
                    <input type="hidden" name="id" value="<?= (int)$request['id'] ?>">
                    <input type="hidden" name="return" value="detail">
                    <input type="hidden" name="status" value="<?= e($listStatus) ?>">
                    <input type="hidden" name="q" value="<?= e($q) ?>">
                    <input type="hidden" name="page" value="<?= (int)$page ?>">
                    <button class="btn btn-primary btn-sm" type="submit"><?= icon('check', 13) ?> Als erledigt markieren</button>
                </form>
                <?php endif; ?>

                <form method="post" action="<?= url('admin/kontakt.php') ?>" style="margin:0;"
                      onsubmit="return confirm('Anfrage #<?= (int)$request['id'] ?> endgültig löschen?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= (int)$request['id'] ?>">
                    <input type="hidden" name="return" value="list">
                    <input type="hidden" name="status" value="<?= e($listStatus) ?>">
                    <input type="hidden" name="q" value="<?= e($q) ?>">
                    <input type="hidden" name="page" value="<?= (int)$page ?>">
                    <button class="btn btn-danger btn-sm" type="submit"><?= icon('trash', 13) ?> Löschen</button>
                </form>
            </div>
        </aside>
    </div>
    <?php else: ?>
    <div style="display:flex; gap:.75rem; flex-wrap:wrap; align-items:center; margin-bottom:1rem;">
        <div class="flex gap-1 flex-wrap">
            <?php foreach (['all' => 'Alle', 'new' => 'Neu', 'read' => 'Gelesen', 'done' => 'Erledigt'] as $key => $label): ?>
            <a class="btn <?= $listStatus === $key ? 'btn-primary' : 'btn-ghost' ?> btn-sm"
               href="<?= url($listUrl($key, $q, 1)) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </div>

        <form method="get" action="<?= url('admin/kontakt.php') ?>" class="flex gap-1" style="margin-left:auto;">
            <input type="hidden" name="status" value="<?= e($listStatus) ?>">
            <input class="input" type="search" name="q" value="<?= e($q) ?>"
                   placeholder="Name, E-Mail oder Betreff suchen…" style="max-width:280px;">
            <button class="btn btn-primary btn-sm" type="submit">Suchen</button>
            <?php if ($q !== ''): ?>
            <a class="btn btn-ghost btn-sm" href="<?= url($listUrl($listStatus, '', 1)) ?>" title="Suche löschen"><?= icon('close', 12) ?></a>
            <?php endif; ?>
        </form>
    </div>

    <?php if (!$requests): ?>
    <div class="card center text-muted" style="padding:1.5rem;">Keine Kontaktanfragen gefunden.</div>
    <?php else: ?>
    <div class="card" style="padding:0; overflow:hidden;">
        <div class="table-scroll">
        <table class="lb-table admin-table">
            <thead>
                <tr>
                    <th>Status</th>
                    <th>Eingegangen</th>
                    <th>Absender</th>
                    <th>Thema</th>
                    <th>Betreff</th>
                    <th>Konto</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($requests as $row): ?>
                <tr>
                    <td>
                        <span class="badge <?= e(contact_status_class((string)$row['status'])) ?>">
                            <?= e(contact_status_label((string)$row['status'])) ?>
                        </span>
                    </td>
                    <td><?= e(date('d.m.Y H:i', strtotime((string)$row['created_at']))) ?></td>
                    <td>
                        <strong><?= e((string)$row['name']) ?></strong><br>
                        <span class="text-muted admin-contact-email"><?= e((string)$row['email']) ?></span>
                        <span class="admin-contact-mobile-subject"><?= e((string)$row['subject']) ?></span>
                        <a class="admin-contact-mobile-link" href="<?= url($detailUrl((int)$row['id'])) ?>">Ansehen →</a>
                    </td>
                    <td><?= e(contact_topic_label((string)$row['topic'])) ?></td>
                    <td><a href="<?= url($detailUrl((int)$row['id'])) ?>"><?= e((string)$row['subject']) ?></a></td>
                    <td>
                        <?php if (!empty($row['user_id']) && !empty($row['username'])): ?>
                        <a href="<?= url('profile.php?u=' . urlencode((string)$row['username'])) ?>">@<?= e((string)$row['username']) ?></a>
                        <?php else: ?>
                        <span class="text-muted">Gast</span>
                        <?php endif; ?>
                    </td>
                    <td><a class="btn btn-ghost btn-sm" href="<?= url($detailUrl((int)$row['id'])) ?>">Ansehen →</a></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>

    <?php if ($pages > 1): ?>
    <div class="admin-pagination">
        <?php if ($page > 1): ?>
        <a class="btn btn-ghost btn-sm" href="<?= url($listUrl($listStatus, $q, $page - 1)) ?>">← Zurück</a>
        <?php endif; ?>
        <span class="text-muted">Seite <?= $page ?> von <?= $pages ?></span>
        <?php if ($page < $pages): ?>
        <a class="btn btn-ghost btn-sm" href="<?= url($listUrl($listStatus, $q, $page + 1)) ?>">Weiter →</a>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>
</div>
</main>

<?php page_footer(); ?>
