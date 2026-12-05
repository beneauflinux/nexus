<?php
/**
 * Admin-Bereich: anonyme Nutzungsstatistik.
 * Rohdaten werden nach 90 Tagen zu Tages-Aggregaten verdichtet.
 */
require_once __DIR__ . '/../includes/init.php';
require_login();
require_admin();

$analyticsReady = analytics_schema_ready();

// Aufräumen mindestens einmal pro Tag anstoßen (unabhängig vom Seiten-Traffic).
if ($analyticsReady && ($_SESSION['analytics_cleanup_day'] ?? '') !== date('Y-m-d')) {
    try {
        analytics_cleanup();
        $_SESSION['analytics_cleanup_day'] = date('Y-m-d');
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Analytics-Cleanup (Admin): ' . $e->getMessage());
    }
}

$a = analytics_summary(30);
$chartMax = 1;
foreach ($a['daily'] as $d) {
    if ((int)$d['views'] > $chartMax) $chartMax = (int)$d['views'];
}

page_header(['title' => 'Admin · Analyse – ' . APP_NAME, 'nav' => 'admin']);
?>

<div class="container section">
    <div class="section-head">
        <h1>📊 Nutzungsanalyse</h1>
        <p class="sub">Anonyme Seitenaufrufe – nur von Nutzern mit ausdrücklicher Einwilligung.</p>
    </div>

    <div class="admin-subnav">
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/index.php') ?>">← Übersicht</a>
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/users.php') ?>">👥 Nutzer</a>
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/newsletter.php') ?>">📧 Newsletter</a>
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/store.php') ?>">🎛 Shop</a>
        <a class="btn btn-ghost btn-sm" href="<?= url('admin/check.php') ?>">🩺 System-Check</a>
        <span class="admin-subnav-active">📊 Analyse</span>
    </div>

    <?php if (!$analyticsReady): ?>
    <div class="alert alert-error">
        ⚠ Die Statistik-Tabellen fehlen. Bitte <code>database/migrate-consent-analytics.sql</code> einspielen.
    </div>
    <?php elseif ($a['views30'] === 0): ?>
    <div class="alert alert-info">
        ℹ Noch keine Statistikdaten. Erfasst wird erst nach freiwilliger Einwilligung in den Einstellungen – Gäste werden nie getrackt.
    </div>
    <?php endif; ?>

    <div class="stats-grid admin-stats analytics-stats">
        <div class="stat-card"><span class="stat-icon">📅</span><span class="stat-value"><?= nf($a['today']) ?></span><span class="stat-label">Heute</span></div>
        <div class="stat-card"><span class="stat-icon">7️⃣</span><span class="stat-value"><?= nf($a['views7']) ?></span><span class="stat-label">7 Tage</span></div>
        <div class="stat-card"><span class="stat-icon">📈</span><span class="stat-value"><?= nf($a['views30']) ?></span><span class="stat-label">30 Tage</span></div>
        <div class="stat-card"><span class="stat-icon">👣</span><span class="stat-value"><?= nf($a['visitors30']) ?></span><span class="stat-label">Besucher (30 T.)</span></div>
        <div class="stat-card"><span class="stat-icon">🗂️</span><span class="stat-value"><?= nf($a['lifetime']) ?></span><span class="stat-label">Gesamt (anonym)</span></div>
    </div>

    <div class="card analytics-chart-card">
        <div class="admin-card-head">
            <h2>Seitenaufrufe der letzten 14 Tage</h2>
            <span class="text-muted" style="font-size:.78rem;">max. <?= nf($chartMax) ?> pro Tag</span>
        </div>
        <div class="an-bars" aria-label="Seitenaufrufe der letzten 14 Tage">
            <?php foreach ($a['daily'] as $d): $h = max(3, (int)round(((int)$d['views'] / $chartMax) * 100)); ?>
            <div class="an-bar-item" title="<?= e(date('d.m.Y', strtotime($d['day']))) ?>: <?= nf($d['views']) ?> Aufrufe">
                <span class="an-bar-value"><?= nf($d['views']) ?></span>
                <span class="an-bar" style="height:<?= $h ?>%"></span>
                <span class="an-bar-label"><?= e(date('d.m.', strtotime($d['day']))) ?></span>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="admin-grid-2">
        <div class="card analytics-list-card">
            <div class="admin-card-head"><h2>🔝 Meistbesuchte Seiten</h2><span class="text-muted" style="font-size:.76rem;">30 Tage</span></div>
            <?php if (!$a['pages']): ?>
                <p class="text-muted" style="padding:1.25rem;">Noch keine Daten – sobald Nutzer einwilligen, erscheinen hier Seitenaufrufe.</p>
            <?php else: ?>
            <div class="table-scroll">
            <table class="lb-table admin-table">
                <thead><tr><th>Seite</th><th>Aufrufe</th><th>Besucher</th></tr></thead>
                <tbody>
                <?php foreach ($a['pages'] as $p): ?>
                    <tr>
                        <td><code class="an-path"><?= e($p['path']) ?></code></td>
                        <td><?= nf($p['views']) ?></td>
                        <td><?= nf($p['visitors']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>

        <div class="card analytics-list-card">
            <div class="admin-card-head"><h2>🌍 Ungefähre Regionen</h2><span class="text-muted" style="font-size:.76rem;">30 Tage</span></div>
            <?php if (!$a['regions']): ?>
                <p class="text-muted" style="padding:1.25rem;">Noch keine Regionsdaten.</p>
            <?php else: ?>
            <div class="an-rank-list">
                <?php foreach ($a['regions'] as $r): $pct = $a['views30'] > 0 ? round($r['views'] / $a['views30'] * 100) : 0; ?>
                <div class="an-rank">
                    <div class="an-rank-head"><span><?= e($r['label']) ?></span><strong><?= nf($r['views']) ?> <small>(<?= $pct ?> %)</small></strong></div>
                    <div class="an-rank-bar"><span style="width:<?= max(2, $pct) ?>%"></span></div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="admin-grid-2">
        <div class="card analytics-list-card">
            <div class="admin-card-head"><h2>📱 Geräte</h2></div>
            <div class="an-rank-list">
                <?php foreach ($a['devices'] as $r): $pct = $a['views30'] > 0 ? round($r['views'] / $a['views30'] * 100) : 0; ?>
                <div class="an-rank">
                    <div class="an-rank-head"><span><?= e($r['label']) ?></span><strong><?= nf($r['views']) ?> <small>(<?= $pct ?> %)</small></strong></div>
                    <div class="an-rank-bar"><span style="width:<?= max(2, $pct) ?>%"></span></div>
                </div>
                <?php endforeach; ?>
                <?php if (!$a['devices']): ?><p class="text-muted">Noch keine Daten.</p><?php endif; ?>
            </div>
        </div>

        <div class="card analytics-list-card">
            <div class="admin-card-head"><h2>🧭 Browser</h2></div>
            <div class="an-rank-list">
                <?php foreach ($a['browsers'] as $r): $pct = $a['views30'] > 0 ? round($r['views'] / $a['views30'] * 100) : 0; ?>
                <div class="an-rank">
                    <div class="an-rank-head"><span><?= e($r['label']) ?></span><strong><?= nf($r['views']) ?> <small>(<?= $pct ?> %)</small></strong></div>
                    <div class="an-rank-bar"><span style="width:<?= max(2, $pct) ?>%"></span></div>
                </div>
                <?php endforeach; ?>
                <?php if (!$a['browsers']): ?><p class="text-muted">Noch keine Daten.</p><?php endif; ?>
            </div>
        </div>
    </div>

    <div class="card analytics-list-card" style="margin-top:1.5rem;">
        <div class="admin-card-head"><h2>🖥️ Bildschirmgrößen</h2><span class="text-muted" style="font-size:.76rem;">30 Tage</span></div>
        <?php if (!$a['screens']): ?>
            <p class="text-muted" style="padding:1.25rem;">Noch keine Bildschirmdaten.</p>
        <?php else: ?>
        <div class="an-screen-grid">
            <?php foreach ($a['screens'] as $r): $pct = $a['views30'] > 0 ? round($r['views'] / $a['views30'] * 100) : 0; ?>
            <div class="an-screen">
                <span class="an-screen-size"><?= e($r['label']) ?></span>
                <strong><?= nf($r['views']) ?></strong>
                <span class="an-screen-pct"><?= $pct ?> %</span>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <p class="text-muted analytics-note">
        🔒 Es werden keine IP-Adressen gespeichert. Rohdaten werden nach 90 Tagen automatisch gelöscht und
        nur als anonyme Tageswerte weitergeführt. Die Statistik ist ausschließlich für Administratoren sichtbar.
        <a href="<?= url('datenschutz.php') ?>">Datenschutzerklärung</a>
    </p>
</div>

<?php page_footer(); ?>
