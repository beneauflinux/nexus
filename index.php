<?php
require_once __DIR__ . '/includes/init.php';

$user = current_user();

// ---- Community-Kennzahlen (echte Daten, keine Demo-Zahlen) ----
$totalUsers  = (int)db_val('SELECT COUNT(*) FROM users WHERE is_active = 1');
$totalPlays  = (int)db_val('SELECT COUNT(*) FROM game_scores');
$totalPoints = (int)db_val('SELECT COALESCE(SUM(total_points), 0) FROM user_stats');
$totalGames  = (int)db_val('SELECT COUNT(*) FROM games WHERE is_active = 1');

// ---- Spiele + Aktivität ----
$gamesWithStats = dbq(
    'SELECT g.*, COUNT(gs.id) AS plays, ' . game_activity_sql() . ' AS units
       FROM games g LEFT JOIN game_scores gs ON gs.game_id = g.id
      WHERE g.is_active = 1
      GROUP BY g.id
      ORDER BY g.sort_order'
)->fetchAll();

$popular = $gamesWithStats;
usort($popular, fn($a, $b) => ((int)$b['units'] <=> (int)$a['units']) ?: ((int)$b['plays'] <=> (int)$a['plays']));
$popular = array_slice($popular, 0, 5);
$featured = $popular[0] ?? null;
$morePopular = array_slice($popular, 1);
$featuredUnits = $featured ? (int)($featured['units'] ?? $featured['plays'] ?? 0) : 0;
$featuredMulti = $featured && in_array((string)$featured['game_key'], ['maze', 'blockfill', 'meowdoku', 'connect-tracks'], true) && $featuredUnits > 0;
$featuredLabel = $featured && in_array((string)$featured['game_key'], ['meowdoku', 'connect-tracks'], true) ? 'Rätsel' : ($featuredMulti ? 'Level' : 'Partien');

// ---- Kategorien aus dem echten Katalog ----
$categories = [];
foreach ($gamesWithStats as $g) {
    $cat = (string)$g['category'];
    $categories[$cat] = ($categories[$cat] ?? 0) + 1;
}
ksort($categories);

// ---- Top-Spieler ----
$topPlayers = dbq(
    'SELECT u.id, u.username, u.avatar, s.total_points, s.level, s.games_played, s.wins
       FROM user_stats s JOIN users u ON u.id = s.user_id
      WHERE s.games_played > 0
      ORDER BY s.total_points DESC, s.level DESC
      LIMIT 5'
)->fetchAll();

// ---- Zuletzt gespielt (nur für angemeldete Nutzer) ----
$recentlyPlayed = [];
$hasSave = [];
if ($user) {
    $rows = dbq(
        'SELECT g.*, MAX(gs.created_at) AS last_played, COUNT(*) AS plays,
                ' . game_activity_sql('g', 'gs') . ' AS units
           FROM game_scores gs JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ?
          GROUP BY g.id
          ORDER BY last_played DESC
          LIMIT 3',
        [$user['id']]
    )->fetchAll();
    foreach ($rows as $row) $recentlyPlayed[] = $row;

    $saves = dbq(
        'SELECT g.game_key FROM game_saves sav JOIN games g ON g.id = sav.game_id WHERE sav.user_id = ?',
        [$user['id']]
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($saves as $k) $hasSave[$k] = true;
}

page_header(['title' => APP_NAME . ' – Spiele im Browser, Fortschritt in deinem Konto']);
?>

<main>
    <section class="hero">
        <div class="container hero-grid">
            <div class="hero-copy">
                <p class="hero-eyebrow">Browser-Gaming-Plattform</p>
                <h1>Spiele im Browser. Behalte deinen Fortschritt.</h1>
                <p class="lead">
                    Sudoku, Schach, 2048 und zwölf weitere Spiele – mit einem Konto,
                    Bestwerten, täglichen Challenges und Ranglisten. Ohne Download,
                    ohne Installation.
                </p>
                <div class="hero-actions">
                    <a class="btn btn-primary btn-lg" href="<?= url('games.php') ?>">
                        <?= icon('play', 16) ?> Spiele öffnen
                    </a>
                    <?php if (!$user): ?>
                    <a class="btn btn-ghost btn-lg" href="<?= url('register.php') ?>">Kostenlos registrieren</a>
                    <?php else: ?>
                    <a class="btn btn-ghost btn-lg" href="<?= url('dashboard.php') ?>">Zum Dashboard</a>
                    <?php endif; ?>
                </div>
                <div class="hero-meta">
                    <span><?= icon('check', 14) ?> <?= nf($totalGames) ?> Spiele</span>
                    <span><?= icon('check', 14) ?> Spielstände im Konto</span>
                    <span><?= icon('check', 14) ?> Kostenlos spielbar</span>
                </div>
            </div>

            <?php if ($featured): ?>
            <div class="hero-feature">
                <a class="feature-plate" href="<?= game_url((string)$featured['game_key']) ?>">
                    <div class="feature-art"><?= game_art((string)$featured['cover_key']) ?></div>
                    <div class="feature-body">
                        <span class="feature-kicker">Meistgespielt</span>
                        <div class="feature-title-row">
                            <h2><?= e($featured['name']) ?></h2>
                            <span class="feature-cat"><?= e($featured['category']) ?></span>
                        </div>
                        <div class="feature-foot">
                            <span><?= nf($featuredUnits) ?> <?= $featuredLabel ?></span>
                            <span class="feature-play">Spielen <?= icon('arrow-right', 14) ?></span>
                        </div>
                    </div>
                </a>
            </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="section-band">
        <div class="container">
            <div class="scoreline" aria-label="Plattform-Zahlen">
                <div class="scoreline-item">
                    <span class="scoreline-value"><?= nf($totalUsers) ?></span>
                    <span class="scoreline-label">Spieler</span>
                </div>
                <div class="scoreline-item">
                    <span class="scoreline-value"><?= nf($totalPlays) ?></span>
                    <span class="scoreline-label">Gespielte Partien</span>
                </div>
                <div class="scoreline-item">
                    <span class="scoreline-value"><?= nf($totalPoints) ?></span>
                    <span class="scoreline-label">Punkte verteilt</span>
                </div>
                <div class="scoreline-item">
                    <span class="scoreline-value"><?= nf($totalGames) ?></span>
                    <span class="scoreline-label">Spiele im Katalog</span>
                </div>
            </div>
        </div>
    </section>

    <?php if ($user && $recentlyPlayed): ?>
    <section class="section" style="padding-bottom:0;">
        <div class="container">
            <div class="section-head">
                <div>
                    <h2>Weiter spielen</h2>
                    <p class="sub">Deine letzten Partien.</p>
                </div>
                <a class="link-more" href="<?= url('dashboard.php') ?>">Zum Dashboard <?= icon('arrow-right', 14) ?></a>
            </div>
            <div class="games-grid games-grid--three">
                <?php foreach ($recentlyPlayed as $g): ?>
                    <?= game_card($g, ['plays' => (int)($g['plays'] ?? 0), 'units' => (int)($g['units'] ?? 0)], null, isset($hasSave[$g['game_key']])) ?>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <section class="section">
        <div class="container">
            <div class="section-head">
                <div>
                    <h2>Mehr gespielt</h2>
                    <p class="sub">Weitere Spiele aus der Bibliothek.</p>
                </div>
                <a class="link-more" href="<?= url('games.php') ?>">Alle <?= nf($totalGames) ?> Spiele <?= icon('arrow-right', 14) ?></a>
            </div>

            <?php if ($morePopular): ?>
            <div class="games-grid games-grid--home">
                <?= game_card($morePopular[0], ['plays' => (int)$morePopular[0]['plays'], 'units' => (int)$morePopular[0]['units']], null, null, 'featured') ?>
                <?php foreach (array_slice($morePopular, 1) as $g): ?>
                    <?= game_card($g, ['plays' => (int)$g['plays'], 'units' => (int)$g['units']]) ?>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <p class="empty-state">Noch keine Spiele veröffentlicht.</p>
            <?php endif; ?>
        </div>
    </section>

    <section class="section section-band" id="kategorien">
        <div class="container">
            <div class="section-head">
                <div>
                    <h2>Kategorien</h2>
                    <p class="sub">Nach Genre in die Bibliothek einsteigen.</p>
                </div>
                <a class="link-more" href="<?= url('games.php') ?>">Bibliothek öffnen <?= icon('arrow-right', 14) ?></a>
            </div>
            <div class="category-index">
                <?php foreach ($categories as $cat => $count): ?>
                <a class="category-row" href="<?= url('games.php?kategorie=' . urlencode($cat)) ?>">
                    <span><?= e($cat) ?></span>
                    <span class="cat-count"><?= nf($count) ?> <?= $count === 1 ? 'Spiel' : 'Spiele' ?></span>
                    <?= icon('arrow-right', 15) ?>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <section class="section">
        <div class="container">
            <div class="section-head">
                <div>
                    <h2>Community</h2>
                    <p class="sub">Die fünf punktbesten Spieler der Plattform.</p>
                </div>
                <a class="link-more" href="<?= url('leaderboard.php') ?>">Alle Ranglisten <?= icon('arrow-right', 14) ?></a>
            </div>

            <?php if ($topPlayers): ?>
            <div class="table-scroll">
                <table class="lb-table lb-table--home">
                    <thead>
                        <tr>
                            <th scope="col">Rang</th>
                            <th scope="col">Spieler</th>
                            <th scope="col">Level</th>
                            <th scope="col">Punkte</th>
                            <th scope="col">Siege</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($topPlayers as $i => $p): ?>
                        <tr>
                            <td class="rank-cell rank-<?= $i < 3 ? $i + 1 : '' ?>"><?= $i + 1 ?></td>
                            <td>
                                <div class="lb-user">
                                    <?= avatar_html($p, 30) ?>
                                    <a class="name" href="<?= url('profile.php?u=' . urlencode((string)$p['username'])) ?>"><?= e($p['username']) ?></a>
                                </div>
                            </td>
                            <td>Level <?= (int)$p['level'] ?></td>
                            <td><strong><?= nf($p['total_points']) ?></strong></td>
                            <td><?= nf($p['wins']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="empty-state">
                Noch keine gewerteten Partien. <a href="<?= url('games.php') ?>">Spiele das erste Spiel.</a>
            </div>
            <?php endif; ?>
        </div>
    </section>
</main>

<?php page_footer(); ?>
