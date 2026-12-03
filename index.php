<?php
require_once __DIR__ . '/includes/init.php';

$user = current_user();

// ---- Community-Statistiken ----
$totalUsers    = (int)db_val('SELECT COUNT(*) FROM users WHERE is_active = 1');
$totalPlays    = (int)db_val('SELECT COUNT(*) FROM game_scores');
$totalPoints   = (int)db_val('SELECT COALESCE(SUM(total_points), 0) FROM user_stats');
$totalAch      = (int)db_val('SELECT COUNT(*) FROM user_achievements');

// ---- Spiele + Aktivität (Runden bzw. Level bei mehrstufigen Spielen) ----
$gamesWithStats = dbq(
    'SELECT g.*, COUNT(gs.id) AS plays, ' . game_activity_sql() . ' AS units
       FROM games g LEFT JOIN game_scores gs ON gs.game_id = g.id
      WHERE g.is_active = 1
      GROUP BY g.id
      ORDER BY g.sort_order'
)->fetchAll();

$popular = $gamesWithStats;
usort($popular, fn($a, $b) => ((int)$b['units'] <=> (int)$a['units']) ?: ((int)$b['plays'] <=> (int)$a['plays']));
$popular = array_slice($popular, 0, 4);

// ---- Top-Spieler ----
$topPlayers = dbq(
    'SELECT u.id, u.username, u.avatar, s.total_points, s.level, s.games_played, s.wins
       FROM user_stats s JOIN users u ON u.id = s.user_id
      WHERE s.games_played > 0
      ORDER BY s.total_points DESC, s.level DESC
      LIMIT 5'
)->fetchAll();

// ---- Zuletzt gespielt (eingeloggter Nutzer) ----
$recentlyPlayed = [];
$hasSave = [];
if ($user) {
    $rows = dbq(
        'SELECT g.*, MAX(gs.created_at) AS last_played
           FROM game_scores gs JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ?
          GROUP BY g.id
          ORDER BY last_played DESC
          LIMIT 3',
        [$user['id']]
    )->fetchAll();

    foreach ($rows as $row) {
        $recentlyPlayed[] = ['game' => $row];
    }

    // Offene Spielstände
    $saves = dbq(
        'SELECT g.game_key FROM game_saves sav JOIN games g ON g.id = sav.game_id WHERE sav.user_id = ?',
        [$user['id']]
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($saves as $k) $hasSave[$k] = true;
}

page_header(['title' => APP_NAME . ' – Spiele, level auf, werde Legende', 'nav' => 'home']);
?>

<main>
    <!-- ============ HERO ============ -->
    <section class="hero">
        <div class="container">
            <div>
                <span class="kicker">⚡ Deine Browser-Gaming-Community</span>
                <h1>Spiele. Level auf.<br><span class="grad">Werde eine Legende.</span></h1>
                <p class="lead">
                    <?= e(APP_NAME) ?> ist deine Plattform für klassische Browsergames mit Fortschritt:
                    Sammle Punkte und XP, schalte Achievements frei, speichere deine Spielstände
                    in der Cloud und kämpfe mit Freunden um die Top-Plätze der Ranglisten.
                </p>
                <div class="hero-actions">
                    <a class="btn btn-primary btn-lg" href="<?= url('games.php') ?>">🎮 Spiele entdecken</a>
                    <?php if (!$user): ?>
                    <a class="btn btn-ghost btn-lg" href="<?= url('register.php') ?>">Kostenlos registrieren</a>
                    <?php else: ?>
                    <a class="btn btn-ghost btn-lg" href="<?= url('dashboard.php') ?>">Zu meinem Dashboard</a>
                    <?php endif; ?>
                </div>
            </div>
            <div class="hero-preview">
                <div class="preview-grid">
                    <?php foreach ($popular as $g): ?>
                    <a href="<?= game_url($g['game_key']) ?>" class="mini-cover cover-<?= e($g['cover_key']) ?>" title="<?= e($g['name']) ?>">
                        <?= game_icon($g['cover_key']) ?>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </section>

    <!-- ============ COMMUNITY-STATISTIKEN ============ -->
    <section class="section-tight">
        <div class="container">
            <div class="stats-grid">
                <div class="stat-card"><span class="stat-icon">👥</span><span class="stat-value"><?= nf($totalUsers) ?></span><span class="stat-label">Spieler</span></div>
                <div class="stat-card"><span class="stat-icon">🎯</span><span class="stat-value"><?= nf($totalPlays) ?></span><span class="stat-label">Gespielte Partien</span></div>
                <div class="stat-card"><span class="stat-icon">💠</span><span class="stat-value"><?= nf($totalPoints) ?></span><span class="stat-label">Punkte verteilt</span></div>
                <div class="stat-card"><span class="stat-icon">🏆</span><span class="stat-value"><?= nf($totalAch) ?></span><span class="stat-label">Achievements freigeschaltet</span></div>
            </div>
        </div>
    </section>

    <!-- ============ ZULETZT GESPIELT ============ -->
    <?php if ($user && $recentlyPlayed): ?>
    <section class="section">
        <div class="container">
            <div class="section-head">
                <div><h2>Weiter spielen</h2><p class="sub">Deine letzten Partien</p></div>
                <a class="link-more" href="<?= url('dashboard.php') ?>">Zum Dashboard →</a>
            </div>
            <div class="games-grid">
                <?php foreach ($recentlyPlayed as $r):
                    $g = $r['game'];
                    echo game_card($g, ['plays' => 0], null, isset($hasSave[$g['game_key']]));
                endforeach; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <!-- ============ BELIEBTESTE SPIELE ============ -->
    <section class="section">
        <div class="container">
            <div class="section-head">
                <div><h2>Beliebte Spiele</h2><p class="sub">Am meisten gespielt in der Community</p></div>
                <a class="link-more" href="<?= url('games.php') ?>">Alle Spiele →</a>
            </div>
            <div class="games-grid">
                <?php foreach ($popular as $g) echo game_card($g, ['plays' => (int)$g['plays'], 'units' => (int)$g['units']]); ?>
            </div>
        </div>
    </section>

    <!-- ============ TOP-SPIELER ============ -->
    <section class="section">
        <div class="container">
            <div class="section-head">
                <div><h2>Top-Spieler</h2><p class="sub">Die aktuelle Elite der Plattform</p></div>
                <a class="link-more" href="<?= url('leaderboard.php') ?>">Zum Leaderboard →</a>
            </div>
            <?php if ($topPlayers): ?>
            <div class="card" style="padding:0; overflow:hidden;">
                <div class="table-scroll">
                <table class="lb-table">
                    <thead>
                        <tr><th>Rang</th><th>Spieler</th><th>Level</th><th>Punkte</th><th>Siege</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($topPlayers as $i => $p): ?>
                        <tr class="<?= $i < 3 ? 'podium-row podium-' . ($i + 1) : '' ?>">
                            <td class="rank-cell rank-<?= $i + 1 ?>"><?= ['🥇', '🥈', '🥉'][$i] ?? '#' . ($i + 1) ?></td>
                            <td>
                                <div class="lb-user">
                                    <?= avatar_html($p, 36) ?>
                                    <a class="name" href="<?= url('profile.php?u=' . urlencode($p['username'])) ?>"><?= e($p['username']) ?></a>
                                </div>
                            </td>
                            <td>Lv. <?= (int)$p['level'] ?></td>
                            <td><strong><?= nf($p['total_points']) ?></strong></td>
                            <td><?= nf($p['wins']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </div>
            <?php else: ?>
            <div class="card center text-muted">Noch keine Partien gespielt – <a href="<?= url('games.php') ?>">sei der erste Held!</a></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- ============ ALLE SPIELE / NEU ============ -->
    <section class="section">
        <div class="container">
            <div class="section-head">
                <div><h2>Alle Spiele</h2><p class="sub">Direkt im Browser spielbar – ohne Download</p></div>
                <a class="link-more" href="<?= url('games.php') ?>">Spiele-Bibliothek →</a>
            </div>
            <div class="games-grid">
                <?php foreach ($gamesWithStats as $g) echo game_card($g, ['plays' => (int)$g['plays'], 'units' => (int)$g['units']]); ?>
            </div>
        </div>
    </section>
</main>

<?php page_footer();
