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

// Interne Notizen verfallen nach 180 Tagen; höchstens einmal pro Tag prüfen.
admin_log_cleanup_notes();

/** Kurze interne Notiz aus dem Formular. Alte Formulare senden kein Feld. */
$postedNote = static function (): string {
    return trim((string)($_POST['note'] ?? ''));
};
$blockReady = user_block_columns_ready();
// Testkonto-Kennzeichen aus migrate-test-accounts.sql; ohne Migration bleibt
// der Freipass abgeschaltet, statt die Seite zu brechen.
$testFlagReady = db_table_has_column('users', 'is_test');

// Änderung und Protokolleintrag laufen in einer Transaktion. Fehlt die
// Protokoll-Tabelle oder schlägt der Eintrag fehl, wird auch die Änderung
// zurückgerollt – kein erfolgreicher Eingriff ohne Spur.
$auditFailed = static function (string $back, Throwable $e): void {
    error_log('[GamingPlatform] Admin-Aktion protokollieren: ' . $e->getMessage());
    redirect($back . (str_contains($back, '?') ? '&' : '?') . 'err=' . urlencode(
        'Aktion nicht gespeichert. Bitte die Datenbank-Migration für das Admin-Protokoll prüfen.'
    ));
};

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

    // Rollen und Sperren am eigenen Konto sind gesperrt; einen Tageszusatz
    // darf der Admin auch bei sich selbst setzen (mit Audit-Spur).
    if ($uid === (int)$me['id'] && !in_array($action, ['add_allowance', 'free_pass'], true)) {
        redirect($back . (str_contains($back, '?') ? '&' : '?') . 'err=' . urlencode('Deinen eigenen Account kannst du nicht ändern.'));
    }

    $target = db_row(
        'SELECT u.id, u.username, u.role, u.is_active'
            . ($testFlagReady ? ', u.is_test' : ', 0 AS is_test')
            . ($blockReady ? ', u.blocked_reason, u.blocked_until' : '')
            . ', s.daily_cap_bonus, s.daily_cap_bonus_date, s.daily_cap_free_pass_date,
               (s.daily_cap_bonus_date = CURDATE()) AS cap_bonus_today,
               (s.daily_cap_free_pass_date = CURDATE()) AS cap_free_pass_today
           FROM users u
           LEFT JOIN user_stats s ON s.user_id = u.id
          WHERE u.id = ?',
        [$uid]
    );
    if (!$target) {
        redirect($back . (str_contains($back, '?') ? '&' : '?') . 'err=' . urlencode('Nutzer nicht gefunden.'));
    }

    // Ein Freipass wirkt nur bei Testkonten. Ein alter Datumswert allein hebt
    // das Tageslimit nicht auf – genau wie in points_cap_state().
    $targetIsTest = (int)($target['is_test'] ?? 0) === 1;
    $targetFreePassToday = $targetIsTest && (int)($target['cap_free_pass_today'] ?? 0) === 1;

    if ($action === 'add_allowance') {
        $added = 0;
        $newBonus = 0;
        try {
            admin_audit_action($me, 'add_allowance', $target,
                static function () use (&$added, &$newBonus): string {
                    return '+' . nf($added) . ' Punkte Tageszusatz (neu: +' . nf($newBonus)
                        . ' · max. ' . nf(POINTS_CAP_ALLOWANCE_MAX) . ' pro Tag).';
                },
                static function () use ($uid, &$added, &$newBonus): void {
                    $result = points_cap_add_allowance($uid);
                    if (!$result['ok']) {
                        throw new DomainException((string)($result['error'] ?? 'Der Tageszusatz ist ausgeschöpft.'));
                    }
                    $added = (int)$result['added'];
                    $newBonus = (int)$result['bonus'];
                }, $postedNote());
        } catch (DomainException $e) {
            redirect($back . (str_contains($back, '?') ? '&' : '?') . 'err=' . urlencode($e->getMessage()));
        } catch (Throwable $e) {
            $auditFailed($back, $e);
        }
        redirect($back . (str_contains($back, '?') ? '&' : '?') . 'ok=' . urlencode(
            "@{$target['username']}: +" . nf($added) . ' Punkte für heute – Tageslimit jetzt '
            . nf((int)POINTS_DAILY_CAP + $newBonus) . ' Punkte.'
        ));
    }

    if ($action === 'free_pass') {
        if (!$targetIsTest) {
            redirect($back . (str_contains($back, '?') ? '&' : '?') . 'err=' . urlencode(
                "@{$target['username']} ist kein Testkonto. Ein Freipass ist nur für Testkonten möglich."
            ));
        }
        $alreadyActive = static function () use ($back, $target): void {
            redirect($back . (str_contains($back, '?') ? '&' : '?') . 'ok=' . urlencode(
                "@{$target['username']} hat heute bereits einen Freipass."
            ));
        };
        if ($targetFreePassToday) {
            $alreadyActive();
        }
        try {
            admin_audit_action($me, 'free_pass', $target, 'Freipass für heute gesetzt (gilt bis Mitternacht).',
                static function () use ($uid): void {
                    // Die Sperre in points_cap_free_pass() fängt auch zwei
                    // gleichzeitige POSTs ab; nur der erste wird protokolliert.
                    if (!points_cap_free_pass($uid)) {
                        throw new DomainException('already-active');
                    }
                }, $postedNote());
        } catch (DomainException $e) {
            if ($e->getMessage() === 'already-active') $alreadyActive();
            $auditFailed($back, $e);
        } catch (Throwable $e) {
            $auditFailed($back, $e);
        }
        redirect($back . (str_contains($back, '?') ? '&' : '?') . 'ok=' . urlencode(
            "@{$target['username']} hat heute einen Freipass – das Tageslimit ist bis Mitternacht aufgehoben."
        ));
    }

    if ($action === 'set_test') {
        if (!$testFlagReady) {
            redirect($back . (str_contains($back, '?') ? '&' : '?') . 'err=' . urlencode(
                'Das Testkonto-Kennzeichen fehlt. Bitte im Projektordner php scripts/migrate.php ausführen.'
            ));
        }
        $isTest = !empty($_POST['is_test']) ? 1 : 0;
        if ((int)($target['is_test'] ?? 0) === $isTest) {
            redirect($back . (str_contains($back, '?') ? '&' : '?') . 'ok=' . urlencode(
                $isTest
                    ? "@{$target['username']} ist bereits Testkonto."
                    : "@{$target['username']} ist kein Testkonto."
            ));
        }
        try {
            admin_audit_action($me, 'set_test', $target,
                $isTest
                    ? 'Als Testkonto markiert – Freipass bis Mitternacht möglich.'
                    : 'Testkonto-Kennzeichen entfernt – ein Freipass gilt nicht mehr.',
                static fn() => dbq('UPDATE users SET is_test = ? WHERE id = ?', [$isTest, $uid]));
        } catch (Throwable $e) {
            $auditFailed($back, $e);
        }
        redirect($back . (str_contains($back, '?') ? '&' : '?') . 'ok=' . urlencode(
            $isTest
                ? "@{$target['username']} ist jetzt Testkonto – Freipass erlaubt."
                : "@{$target['username']} ist kein Testkonto mehr – Freipass nicht mehr möglich."
        ));
    }

    if ($action === 'set_role') {
        $role = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'user';
        $oldRole = (string)($target['role'] ?? 'user');
        if ($oldRole === $role) {
            redirect($back . (str_contains($back, '?') ? '&' : '?') . 'ok=' . urlencode(
                "@{$target['username']} hat bereits diese Rolle – nichts geändert."
            ));
        }
        try {
            admin_audit_action($me, 'set_role', $target,
                ($oldRole === 'admin' ? 'Admin' : 'User') . ' → ' . ($role === 'admin' ? 'Admin' : 'User'),
                static fn() => dbq('UPDATE users SET role = ? WHERE id = ?', [$role, $uid]));
        } catch (Throwable $e) {
            $auditFailed($back, $e);
        }
        redirect($back . (str_contains($back, '?') ? '&' : '?') . 'ok=' . urlencode(
            $role === 'admin' ? "@{$target['username']} ist jetzt Admin." : "@{$target['username']} ist jetzt normaler Nutzer."
        ));
    }

    if ($action === 'set_active') {
        $active = !empty($_POST['active']) ? 1 : 0;

        if ($active) {
            $oldReason = trim((string)($target['blocked_reason'] ?? ''));
            try {
                admin_audit_action($me, 'unblock', $target,
                    $oldReason !== '' ? 'Sperre aufgehoben (Grund: ' . $oldReason . ')' : 'Sperre aufgehoben',
                    static fn() => dbq(
                        $blockReady
                            ? 'UPDATE users SET is_active = 1, blocked_reason = NULL, blocked_until = NULL WHERE id = ?'
                            : 'UPDATE users SET is_active = 1 WHERE id = ?',
                        [$uid]
                    ));
            } catch (Throwable $e) {
                $auditFailed($back, $e);
            }
            redirect($back . (str_contains($back, '?') ? '&' : '?') . 'ok=' . urlencode(
                "Sperre für @{$target['username']} aufgehoben."
            ));
        }

        if (!$blockReady) {
            redirect($back . (str_contains($back, '?') ? '&' : '?') . 'err=' . urlencode(
                'Sperrgrund ist noch nicht eingerichtet – bitte die Datenbank-Migration ausführen.'
            ));
        }

        $reason = trim((string)($_POST['block_reason'] ?? ''));
        $reasonLength = mb_strlen($reason);
        if ($reasonLength < 3 || $reasonLength > 300) {
            redirect($back . (str_contains($back, '?') ? '&' : '?') . 'err=' . urlencode(
                'Bitte gib einen Grund mit 3 bis 300 Zeichen an.'
            ));
        }

        // Ein Enddatum ist optional. Gespeichert wird das Ende des Tages,
        // damit "gesperrt bis 31.12." den ganzen Tag umfasst.
        $untilRaw = trim((string)($_POST['block_until'] ?? ''));
        $until = null;
        if ($untilRaw !== '') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $untilRaw);
            if ($date === false || $date->format('Y-m-d') !== $untilRaw) {
                redirect($back . (str_contains($back, '?') ? '&' : '?') . 'err=' . urlencode(
                    'Bitte gib ein gültiges Enddatum an.'
                ));
            }
            if ($date < new DateTimeImmutable('today')) {
                redirect($back . (str_contains($back, '?') ? '&' : '?') . 'err=' . urlencode(
                    'Das Enddatum darf nicht in der Vergangenheit liegen.'
                ));
            }
            $until = $untilRaw . ' 23:59:59';
        }

        // Der Grund steht in der Tabellenzeile, nicht in der URL: Redirects
        // landen in Browser-Verlauf und Server-Logs.
        $untilLabel = $until !== null ? user_block_end_date($until) : '';
        try {
            admin_audit_action($me, 'block', $target,
                'Grund: ' . $reason . ' · ' . ($untilLabel !== '' ? 'bis ' . $untilLabel : 'unbefristet'),
                static fn() => dbq(
                    'UPDATE users SET is_active = 0, blocked_reason = ?, blocked_until = ? WHERE id = ?',
                    [$reason, $until, $uid]
                ), $postedNote());
        } catch (Throwable $e) {
            $auditFailed($back, $e);
        }
        redirect($back . (str_contains($back, '?') ? '&' : '?') . 'ok=' . urlencode(
            $untilLabel !== ''
                ? "@{$target['username']} wurde bis {$untilLabel} gesperrt."
                : "@{$target['username']} wurde unbefristet gesperrt."
        ));
    }

    redirect($back . (str_contains($back, '?') ? '&' : '?') . 'err=' . urlencode('Unbekannte Aktion.'));
}

// ------------------------------------------------------------------ Suche, Filter, Sortierung
$q      = trim($_GET['q'] ?? '');
$filter = (string)($_GET['filter'] ?? '');
if (!in_array($filter, ['limit', 'blocked', 'admin', 'inactive'], true)) $filter = '';
$sort   = (string)($_GET['sort'] ?? '');
if (!in_array($sort, ['points', 'last_seen'], true)) $sort = '';
$page   = max(1, (int)($_GET['page'] ?? 1));

$filterLabels = [
    'limit'    => 'Am Limit',
    'blocked'  => 'Gesperrt',
    'admin'    => 'Admins',
    'inactive' => '30 Tage inaktiv',
];
$activeFilterLabel = $filterLabels[$filter] ?? '';

$queryUrl = static function (array $overrides = []) use ($q, $filter, $sort): string {
    $params = array_merge(['q' => $q, 'filter' => $filter, 'sort' => $sort], $overrides);
    $params = array_filter($params, static fn($value): bool => $value !== '' && $value !== null);
    $query = http_build_query($params);
    return $query !== '' ? '?' . $query : '';
};

$whereParts = [];
$params = [];
if ($q !== '') {
    $whereParts[] = '(u.username LIKE ? OR u.email LIKE ?)';
    $like   = '%' . $q . '%';
    $params = [$like, $like];
}
if ($filter === 'blocked') $whereParts[] = 'u.is_active = 0';
if ($filter === 'admin') $whereParts[] = 'u.role = "admin"';
if ($filter === 'inactive') $whereParts[] = 'COALESCE(u.last_seen, u.created_at) < DATE_SUB(NOW(), INTERVAL 30 DAY)';

$from = 'users u LEFT JOIN user_stats s ON s.user_id = u.id';
if ($filter === 'limit') {
    // Gleiche Tagesfenster-Logik wie points_earned_today() und scripts/points-cap.php.
    $from .= ' JOIN (
        SELECT t.user_id, SUM(t.delta) AS earned
          FROM point_transactions t
         WHERE ' . points_daily_window_sql() . '
         GROUP BY t.user_id
    ) cap ON cap.user_id = u.id';
    // Am Limit heißt: heute gezählte Punkte haben die individuelle Grenze
    // erreicht. Ein aktiver Freipass hat kein Limit und gehört nicht dazu.
    $whereParts[] = 'cap.earned >= ' . points_cap_limit_sql('s');
    // points_cap_free_pass_sql() liest users.is_test; ohne Migration gibt es
    // keine wirksamen Freipässe und damit nichts auszuschließen.
    if ($testFlagReady) $whereParts[] = 'NOT (' . points_cap_free_pass_sql('s') . ')';
}

$where = $whereParts ? ' WHERE ' . implode(' AND ', $whereParts) : '';
$orderBy = match ($sort) {
    'points'    => 'COALESCE(s.total_points, 0) DESC, u.username ASC',
    'last_seen' => 'COALESCE(u.last_seen, u.created_at) DESC, u.id DESC',
    default     => 'u.id DESC',
};

$total = (int)db_val('SELECT COUNT(*) FROM ' . $from . $where, $params);
$pages = max(1, (int)ceil($total / USERS_PER_PAGE));
$page  = min($page, $pages);
$offset = ($page - 1) * USERS_PER_PAGE;
$back = $queryUrl(['page' => $page]);

$blockColumns = $blockReady
    ? ', u.blocked_reason, u.blocked_until, (u.blocked_until IS NOT NULL AND u.blocked_until <= NOW()) AS block_expired'
    : ', NULL AS blocked_reason, NULL AS blocked_until, 0 AS block_expired';
$users = dbq(
    'SELECT u.id, u.username, u.email, u.avatar, u.role, u.is_active, u.created_at, u.last_seen'
    . ($testFlagReady ? ', u.is_test' : ', 0 AS is_test')
    . $blockColumns . ',
            s.level, s.total_points, s.daily_cap_bonus, s.daily_cap_bonus_date,
            s.daily_cap_free_pass_date, s.daily_cap_reset_at,
            (s.daily_cap_bonus_date = CURDATE()) AS cap_bonus_today,
            (s.daily_cap_free_pass_date = CURDATE() AND COALESCE(u.is_test, 0) = 1) AS cap_free_pass_today
       FROM ' . $from . $where .
    ' ORDER BY ' . $orderBy . '
      LIMIT ' . USERS_PER_PAGE . ' OFFSET ' . $offset,
    $params
)->fetchAll();

// Eine Abfrage für die ganze Seite; die Berechnung bleibt in scoring.php.
$earnedTodayMap = points_earned_today_map(array_column($users, 'id'));

// Letzte interne Notiz je Konto für die Statusspalte. Eine Abfrage für die
// ganze Seite statt einer pro Zeile.
$latestNoteMap = [];
if ($users && admin_log_notes_ready()) {
    $ids = array_map('intval', array_column($users, 'id'));
    $in = implode(',', array_fill(0, count($ids), '?'));
    $noteRows = dbq(
        "SELECT a.target_id, a.note
           FROM admin_actions a
           JOIN (SELECT target_id, MAX(id) AS latest_id
                   FROM admin_actions
                  WHERE note IS NOT NULL AND target_id IN ({$in})
                  GROUP BY target_id) last ON last.latest_id = a.id",
        $ids
    )->fetchAll();
    foreach ($noteRows as $noteRow) {
        $latestNoteMap[(int)$noteRow['target_id']] = (string)$noteRow['note'];
    }
}
$adminActions = admin_log_recent(20);

page_header([
    'title' => 'Nutzerverwaltung – Admin',
    'nav'   => 'admin',
    'js'    => ['assets/js/admin-users.js'],
]);
?>

<main>
<div class="container section">
    <div class="section-head">
        <h1>Nutzerverwaltung</h1>
        <p class="sub"><?= nf($total) ?> Nutzer gefunden<?= $activeFilterLabel !== '' ? ' – Filter: ' . e($activeFilterLabel) : '' ?> – Rollen verwalten, Accounts sperren und das Tageslimit (<?= nf(POINTS_DAILY_CAP) ?> Punkte) befristet erhöhen.</p>
    </div>

    <?= admin_subnav('users') ?>

    <p class="text-muted" style="font-size:.8rem; margin:-.2rem 0 1rem;">
        Tageslimit: seit Mitternacht. Ein alter Reset ist nur ein Hinweis und startet das Limit nicht neu.
        <strong>+500 heute</strong> erhöht nur die Obergrenze für diesen Tag,
        <strong>Freipass</strong> hebt sie bis Mitternacht auf – nur bei Konten mit dem Kennzeichen <strong>Testkonto</strong>.
        Punkte und Buchungen bleiben lückenlos erhalten.
    </p>

    <div class="admin-filterbar">
        <div class="admin-filter-chips" role="group" aria-label="Nutzer filtern">
            <span class="text-muted">Filter:</span>
            <a class="btn btn-sm <?= $filter === '' ? 'btn-primary' : 'btn-ghost' ?>"
               href="<?= url('admin/users.php' . $queryUrl(['filter' => ''])) ?>"<?= $filter === '' ? ' aria-current="page"' : '' ?>>Alle</a>
            <?php foreach ($filterLabels as $key => $label): ?>
            <a class="btn btn-sm <?= $filter === $key ? 'btn-primary' : 'btn-ghost' ?>"
               href="<?= url('admin/users.php' . $queryUrl(['filter' => $key])) ?>"<?= $filter === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach; ?>
        </div>
        <div class="admin-sort" role="group" aria-label="Nutzer sortieren">
            <span class="text-muted">Sortierung:</span>
            <a class="<?= $sort === '' ? 'is-active' : '' ?>"
               href="<?= url('admin/users.php' . $queryUrl(['sort' => ''])) ?>"<?= $sort === '' ? ' aria-current="true"' : '' ?>>Neueste</a>
            <a class="<?= $sort === 'points' ? 'is-active' : '' ?>"
               href="<?= url('admin/users.php' . $queryUrl(['sort' => 'points'])) ?>"<?= $sort === 'points' ? ' aria-current="true"' : '' ?>>Punkte</a>
            <a class="<?= $sort === 'last_seen' ? 'is-active' : '' ?>"
               href="<?= url('admin/users.php' . $queryUrl(['sort' => 'last_seen'])) ?>"<?= $sort === 'last_seen' ? ' aria-current="true"' : '' ?>>Zuletzt online</a>
        </div>
    </div>

    <div style="display:flex; gap:.75rem; flex-wrap:wrap; align-items:center; margin-bottom:1rem;">
        <form method="get" action="<?= url('admin/users.php') ?>" class="flex gap-1" style="margin-left:auto;">
            <input type="hidden" name="filter" value="<?= e($filter) ?>">
            <input type="hidden" name="sort" value="<?= e($sort) ?>">
            <input class="input" type="search" name="q" value="<?= e($q) ?>" placeholder="Name oder E-Mail suchen…" style="max-width:280px;">
            <button class="btn btn-primary btn-sm" type="submit">Suchen</button>
            <?php if ($q !== '' || $filter !== '' || $sort !== ''): ?><a class="btn btn-ghost btn-sm" href="<?= url('admin/users.php') ?>" title="Suche und Filter zurücksetzen"><?= icon('close', 12) ?></a><?php endif; ?>
        </form>
    </div>

    <?php if (!empty($_GET['ok'])): ?>
    <div class="alert alert-success"><?= icon('check', 14) ?> <?= e($_GET['ok']) ?></div>
    <?php elseif (!empty($_GET['err'])): ?>
    <div class="alert alert-error"><?= icon('alert', 14) ?> <?= e($_GET['err']) ?></div>
    <?php endif; ?>

    <?php if (!$users): ?>
    <div class="card center text-muted">
        <p><?= ($q !== '' || $filter !== '') ? 'Keine Nutzer für diese Auswahl gefunden.' : 'Keine Nutzer gefunden.' ?></p>
        <?php if ($q !== '' || $filter !== '' || $sort !== ''): ?>
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/users.php') ?>">Filter zurücksetzen</a>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="card" style="padding:0; overflow:hidden;">
        <div class="table-scroll admin-users-scroll">
        <table class="lb-table admin-table admin-users-table">
            <thead>
                <tr><th>Nutzer</th><th>E-Mail</th><th>Rolle</th><th>Status</th><th>Level</th><th>Punkte gesamt</th><th>Tageslimit</th><th>Registriert</th><th>Zuletzt online</th><th style="text-align:right;">Aktionen</th></tr>
            </thead>
            <tbody>
                <?php foreach ($users as $u): ?>
                <tr>
                    <td><a class="admin-user-link" href="<?= url('admin/user.php?id=' . (int)$u['id']) ?>" title="Nutzerdetails"><?= avatar_html($u, 28) ?> <?= e($u['username']) ?></a></td>
                    <td class="admin-email" data-label="E-Mail" title="<?= e($u['email']) ?>"><?= e($u['email']) ?></td>
                    <td data-label="Rolle">
                        <span class="badge role-<?= e($u['role'] ?? 'user') ?>"><?= ($u['role'] ?? 'user') === 'admin' ? icon('shield', 11) . ' Admin' : icon('user', 11) . ' User' ?></span>
                        <?php if ((int)($u['is_test'] ?? 0) === 1): ?>
                        <span class="badge badge-cat" title="Testkonto: Freipass erlaubt">Testkonto</span>
                        <?php endif; ?>
                    </td>
                    <td data-label="Status">
                        <span class="badge <?= $u['is_active'] ? 'badge-easy' : 'badge-hard' ?>"><?= $u['is_active'] ? 'Aktiv' : 'Gesperrt' ?></span>
                        <?php $latestNote = $latestNoteMap[(int)$u['id']] ?? ''; ?>
                        <?php if ($latestNote !== ''): ?>
                        <div class="admin-latest-note" title="Letzte interne Notiz: <?= e($latestNote) ?>">
                            <span>Notiz</span> <?= e($latestNote) ?>
                        </div>
                        <?php endif; ?>
                        <?php if (!$u['is_active']): ?>
                        <div class="admin-block-note">
                            <span><?= e($u['blocked_reason'] ?: 'Kein Grund hinterlegt') ?></span><br>
                            <?php if (!empty($u['blocked_until'])): ?>
                                bis <?= e(user_block_end_date($u['blocked_until'])) ?>
                            <?php else: ?>
                                unbefristet
                            <?php endif; ?>
                            <?php if (!empty($u['block_expired'])): ?> · abgelaufen<?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </td>
                    <td data-label="Level"><?= (int)($u['level'] ?? 1) ?></td>
                    <td data-label="Punkte gesamt"><?= nf($u['total_points'] ?? 0) ?></td>
                    <td data-label="Tageslimit">
                        <?php
                        $earnedTodayCount = (int)($earnedTodayMap[(int)$u['id']] ?? 0);
                        $bonusToday = (int)($u['cap_bonus_today'] ?? 0) === 1 ? max(0, (int)($u['daily_cap_bonus'] ?? 0)) : 0;
                        $isTestAccount = (int)($u['is_test'] ?? 0) === 1;
                        $freePassToday = $isTestAccount && (int)($u['cap_free_pass_today'] ?? 0) === 1;
                        $effectiveLimit = points_cap_limit_for_bonus($bonusToday);
                        $bonusMaxReached = $bonusToday >= POINTS_CAP_ALLOWANCE_MAX;
                        $legacyResetToday = !empty($u['daily_cap_reset_at'])
                            && strtotime((string)$u['daily_cap_reset_at']) >= strtotime('today');
                        ?>
                        <?php if ($freePassToday): ?>
                        <span class="badge badge-free-pass" title="Tageslimit bis Mitternacht aufgehoben"><?= icon('unlock', 11) ?> Freipass</span>
                        <?php else: ?>
                        <span class="badge <?= $earnedTodayCount >= $effectiveLimit ? 'badge-hard' : 'badge-easy' ?>"
                              title="Seit Mitternacht<?= $bonusToday > 0 ? ' · inkl. ' . nf($bonusToday) . ' Zusatz' : '' ?>">
                            <?= nf($earnedTodayCount) ?> / <?= nf($effectiveLimit) ?>
                        </span>
                        <?php endif; ?>
                        <?php if ($legacyResetToday): ?>
                        <div class="text-muted admin-self-hint" title="Alter Reset – nur Anzeige; er startet das Tageslimit nicht neu">
                            alt. Reset <?= e(date('H:i', strtotime((string)$u['daily_cap_reset_at']))) ?> · nur Anzeige
                        </div>
                        <?php endif; ?>
                        <div class="admin-cap-actions">
                            <?php if (!$freePassToday): ?>
                            <form method="post" action="<?= url('admin/users.php') ?>"
                                  data-confirm="@<?= e($u['username']) ?> +500 Punkte Tageslimit für heute geben?"
                                  onsubmit="return confirm(this.dataset.confirm);">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="add_allowance">
                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                <input type="hidden" name="back" value="<?= e($back) ?>">
                                <button class="btn btn-primary btn-sm" type="submit"
                                        <?= $bonusMaxReached ? 'disabled' : '' ?>
                                        title="<?= $bonusMaxReached ? 'Tageszusatz ausgeschöpft' : '+500 Punkte für heute (maximal ' . nf(POINTS_CAP_ALLOWANCE_MAX) . ' pro Tag)' ?>">
                                    +500 heute
                                </button>
                                <details class="admin-note-field">
                                    <summary title="Interne Notiz zu dieser Aktion">Notiz</summary>
                                    <input class="input" type="text" name="note" maxlength="200"
                                           placeholder="intern, z. B. Event-Gewinn"
                                           aria-label="Interne Notiz für @<?= e($u['username']) ?>">
                                </details>
                            </form>
                            <?php if ($isTestAccount): ?>
                            <form method="post" action="<?= url('admin/users.php') ?>"
                                  data-confirm="@<?= e($u['username']) ?> für heute einen Freipass geben? Das Tageslimit ist bis Mitternacht aufgehoben."
                                  onsubmit="return confirm(this.dataset.confirm);">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="free_pass">
                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                <input type="hidden" name="back" value="<?= e($back) ?>">
                                <button class="btn btn-ghost btn-sm" type="submit" title="Tageslimit für heute aufheben">
                                    <?= icon('unlock', 12) ?> Freipass
                                </button>
                                <details class="admin-note-field">
                                    <summary title="Interne Notiz zu dieser Aktion">Notiz</summary>
                                    <input class="input" type="text" name="note" maxlength="200"
                                           placeholder="intern, z. B. Support-Fall"
                                           aria-label="Interne Notiz für @<?= e($u['username']) ?>">
                                </details>
                            </form>
                            <?php else: ?>
                            <span class="text-muted admin-self-hint" title="Freipass nur für Testkonten">Freipass nur für Testkonto</span>
                            <?php endif; ?>
                            <?php else: ?>
                            <span class="text-muted admin-self-hint">gilt bis Mitternacht</span>
                            <?php endif; ?>
                            <?php if ($testFlagReady && (int)$u['id'] !== (int)$me['id']): ?>
                            <form method="post" action="<?= url('admin/users.php') ?>"
                                  data-confirm="@<?= e($u['username']) ?><?= $isTestAccount ? ' das Testkonto-Kennzeichen entfernen? Ein Freipass gilt dann nicht mehr.' : ' als Testkonto markieren? Nur Testkonten dürfen einen Freipass erhalten.' ?>"
                                  onsubmit="return confirm(this.dataset.confirm);">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="set_test">
                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                <input type="hidden" name="back" value="<?= e($back) ?>">
                                <input type="hidden" name="is_test" value="<?= $isTestAccount ? 0 : 1 ?>">
                                <button class="btn btn-ghost btn-sm" type="submit"
                                        title="<?= $isTestAccount ? 'Testkonto-Kennzeichen entfernen' : 'Als Testkonto markieren (Freipass erlauben)' ?>">
                                    <?= $isTestAccount ? 'Kein Testkonto' : 'Als Testkonto' ?>
                                </button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td data-label="Registriert"><?= e(date('d.m.Y', strtotime($u['created_at']))) ?></td>
                    <td data-label="Zuletzt online"><?= e(time_ago($u['last_seen'])) ?></td>
                    <td data-label="Aktionen">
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
                                    <?= ($u['role'] ?? 'user') === 'admin' ? 'zu User' : 'zu Admin' ?>
                                </button>
                            </form>
                            <?php if (!$u['is_active']): ?>
                            <form method="post" action="<?= url('admin/users.php') ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="set_active">
                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                <input type="hidden" name="back" value="<?= e($back) ?>">
                                <input type="hidden" name="active" value="1">
                                <button class="btn btn-primary btn-sm" type="submit">
                                    <?= icon('check', 12) ?> Entsperren
                                </button>
                            </form>
                            <?php elseif ($blockReady): ?>
                            <details class="admin-block">
                                <summary class="btn btn-danger btn-sm"><?= icon('lock', 12) ?> Sperren</summary>
                                <form class="admin-block-form" method="post" action="<?= url('admin/users.php') ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="set_active">
                                    <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                    <input type="hidden" name="back" value="<?= e($back) ?>">
                                    <input type="hidden" name="active" value="0">
                                    <label>Grund
                                        <input class="input" type="text" name="block_reason" minlength="3" maxlength="300" required placeholder="z. B. Spam">
                                    </label>
                                    <label>Sperre bis (optional)
                                        <input class="input" type="date" name="block_until" min="<?= e(date('Y-m-d')) ?>">
                                    </label>
                                    <label>Interne Notiz (optional)
                                        <input class="input" type="text" name="note" maxlength="200"
                                               placeholder="nur Admins, z. B. Support-Fall">
                                    </label>
                                    <button class="btn btn-danger btn-sm" type="submit">Konto sperren</button>
                                </form>
                            </details>
                            <?php else: ?>
                            <span class="text-muted admin-self-hint">Sperrgrund fehlt (Migration)</span>
                            <?php endif; ?>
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
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/users.php' . $queryUrl(['page' => $page - 1])) ?>">← Zurück</a>
        <?php endif; ?>
        <span class="text-muted">Seite <?= $page ?> von <?= $pages ?></span>
        <?php if ($page < $pages): ?>
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/users.php' . $queryUrl(['page' => $page + 1])) ?>">Weiter →</a>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <section class="card mt-2" id="admin-actions">
        <div class="card-head">
            <div>
                <h2><?= icon('clock', 16) ?> Letzte Admin-Aktionen</h2>
                <p class="card-sub">Die letzten 20 Einträge: Rollen, Testkonten, Sperren, Tageszusätze und Freipässe.</p>
            </div>
        </div>
        <?php if (!admin_log_ready()): ?>
        <div class="alert alert-error">
            <?= icon('alert', 14) ?> Die Tabelle <code>admin_actions</code> fehlt. Bitte im Projektordner
            <code>php scripts/migrate.php</code> ausführen.
        </div>
        <?php elseif (!$adminActions): ?>
        <p class="text-muted">Noch keine Aktionen aufgezeichnet.</p>
        <?php else: ?>
        <div class="table-scroll">
            <table class="lb-table admin-table">
                <thead>
                    <tr><th>Zeit</th><th>Admin</th><th>Aktion</th><th>Nutzer</th><th>Details</th><th>Notiz</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($adminActions as $entry): ?>
                    <tr>
                        <td class="admin-action-time"><?= e(date('d.m.Y H:i', strtotime((string)$entry['created_at']))) ?></td>
                        <td>@<?= e((string)$entry['actor_username']) ?></td>
                        <td><span class="badge badge-cat"><?= e(admin_log_label((string)$entry['action'])) ?></span></td>
                        <td>@<?= e((string)$entry['target_username']) ?></td>
                        <td class="admin-action-details"><?= e((string)($entry['details'] ?? '')) ?></td>
                        <td class="admin-action-note"><?= e((string)($entry['note'] ?? '')) ?></td>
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
