<?php
/**
 * Punkteverlauf für angemeldete Spieler.
 *
 * Zeigt die letzten 20 Buchungen aus point_transactions mit Grund, Betrag und
 * Zeitpunkt. Die Seite gehört immer zum angemeldeten Konto.
 */
require_once __DIR__ . '/includes/init.php';
require_login();

$user = current_user();
$transactions = dbq(
    'SELECT delta, reason, created_at
       FROM point_transactions
      WHERE user_id = ?
      ORDER BY created_at DESC, id DESC
      LIMIT 20',
    [(int)$user['id']]
)->fetchAll();

$balance = max(0, (int)$user['total_points'] - (int)($user['points_spent'] ?? 0));

page_header(['title' => 'Punkteverlauf – ' . APP_NAME, 'nav' => 'profile']);
?>

<main>
<div class="container section">
    <div class="section-head">
        <div>
            <p class="sub"><a href="<?= url('profile.php') ?>">← Zum Profil</a></p>
            <h1>Punkteverlauf</h1>
            <p class="sub">
                Die letzten 20 Buchungen für @<?= e($user['username']) ?>.
                Punkte gesamt: <?= nf((int)$user['total_points']) ?> ·
                Verfügbar: <?= nf($balance) ?>
            </p>
        </div>
    </div>

    <?php if (!$transactions): ?>
    <div class="card center">
        <p class="text-muted">Noch keine Punktebuchungen. Spiele eine Runde, um Punkte zu sammeln.</p>
        <a class="btn btn-primary" href="<?= url('games.php') ?>">Spiele ansehen</a>
    </div>
    <?php else: ?>
    <section class="card" style="padding:0; overflow:hidden;">
        <div class="card-head" style="padding:14px 16px; margin-bottom:0;">
            <div>
                <h2><?= icon('coin', 16) ?> Letzte Buchungen</h2>
                <p class="card-sub">Gutschriften und Ausgaben, neueste zuerst.</p>
            </div>
        </div>
        <div class="table-scroll">
            <table class="lb-table points-table">
                <thead>
                    <tr><th>Datum</th><th>Grund</th><th style="text-align:right;">Punkte</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($transactions as $tx): ?>
                    <?php $delta = (int)$tx['delta']; ?>
                    <tr>
                        <td class="points-date">
                            <?= e(date('d.m.Y', strtotime((string)$tx['created_at']))) ?><br>
                            <span class="text-muted"><?= e(date('H:i', strtotime((string)$tx['created_at']))) ?></span>
                        </td>
                        <td><?= e((string)$tx['reason']) ?></td>
                        <td style="text-align:right;">
                            <span class="points-amount <?= $delta > 0 ? 'text-success' : ($delta < 0 ? 'text-danger' : 'text-muted') ?>">
                                <?= ($delta > 0 ? '+' : '') . nf($delta) ?>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>
</div>
</main>

<?php page_footer(); ?>
