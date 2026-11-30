<?php
require_once __DIR__ . '/includes/init.php';

$user = current_user();
$board = $_GET['board'] ?? 'global';          // global | game | friends
$gameKey = $_GET['game'] ?? '';
$difficulty = $_GET['difficulty'] ?? '';

// ------------------------------------------------------------------ Spiel-Board?
$game = null;
if ($board === 'game' && $gameKey !== '') {
    $game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
    if (!$game) { $board = 'global'; }
}
if ($board === 'game' && !$game) {
    // Kein Spiel gewählt → erstes Spiel als Standard
    $game = db_row('SELECT * FROM games WHERE is_active = 1 ORDER BY sort_order LIMIT 1');
    $gameKey = $game['game_key'] ?? '';
}

// ------------------------------------------------------------------ Freundes-IDs
$friendIds = [];
if ($user) {
    $friendIds = array_map('intval', dbq(
        'SELECT CASE WHEN user_id_a = ? THEN user_id_b ELSE user_id_a END AS fid
           FROM friendships WHERE status = "accepted" AND (user_id_a = ? OR user_id_b = ?)',
        [$user['id'], $user['id'], $user['id']]
    )->fetchAll(PDO::FETCH_COLUMN));
}

if ($board === 'friends' && (!$user || !$friendIds)) {
    $board = 'global';
}

// ------------------------------------------------------------------ Ranglisten-Daten
$rows = [];
$columns = [];
$ownRank = null;
$ownRow = null;
$chessMissing = false;

if ($board === 'global') {
    $rows = dbq(
        "SELECT u.id, u.username, u.avatar, s.level, s.total_points, s.games_played, s.wins,
                COALESCE(f.best, 0) AS flappy_best,
                COALESCE(ds.current_streak, 0) AS streak
           FROM user_stats s
           JOIN users u ON u.id = s.user_id
           LEFT JOIN (SELECT gs.user_id, MAX(gs.score_value) AS best
                        FROM game_scores gs JOIN games g ON g.id = gs.game_id
                       WHERE g.game_key = 'flappy'
                       GROUP BY gs.user_id) f ON f.user_id = u.id
           LEFT JOIN user_daily_streaks ds ON ds.user_id = u.id
          WHERE s.games_played > 0
          ORDER BY s.total_points DESC, s.level DESC, u.username
          LIMIT 100"
    )->fetchAll();
    $columns = ['Level', 'Punkte', 'Elo', '🐤 Flappy', '🔥 Tages-Serie', 'Partien', 'Siege'];

    if ($user) {
        $ownRank = 1 + (int)db_val('SELECT COUNT(*) FROM user_stats WHERE total_points > ?', [(int)$user['total_points']]);
        $ownRow = $user;
        $ownElo = chess_ratings_public((int)$user['id']);
        $ownRow['elo'] = $ownElo['provisional'] ? null : $ownElo['overall'];
    }
} elseif ($board === 'friends') {
    $in = implode(',', array_fill(0, count($friendIds), '?'));
    $params = array_merge(array_map('intval', $friendIds), [(int)$user['total_points']], array_map('intval', $friendIds));

    $rows = dbq(
        "SELECT u.id, u.username, u.avatar, s.level, s.total_points, s.games_played, s.wins,
                COALESCE(f.best, 0) AS flappy_best,
                COALESCE(ds.current_streak, 0) AS streak
           FROM user_stats s
           JOIN users u ON u.id = s.user_id
           LEFT JOIN (SELECT gs.user_id, MAX(gs.score_value) AS best
                        FROM game_scores gs JOIN games g ON g.id = gs.game_id
                       WHERE g.game_key = 'flappy'
                       GROUP BY gs.user_id) f ON f.user_id = u.id
           LEFT JOIN user_daily_streaks ds ON ds.user_id = u.id
          WHERE u.id IN ($in) AND s.games_played > 0
          ORDER BY s.total_points DESC, s.level DESC, u.username
          LIMIT 100",
        array_slice($params, 0, count($friendIds))
    )->fetchAll();
    $columns = ['Level', 'Punkte', 'Elo', '🐤 Flappy', '🔥 Tages-Serie', 'Partien', 'Siege'];

    $ownRank = 1 + (int)db_val(
        "SELECT COUNT(*) FROM user_stats
          WHERE total_points > ? AND user_id IN ($in)",
        array_merge([(int)$user['total_points']], array_map('intval', $friendIds))
    );
    $ownRow = $user;
    $ownElo = chess_ratings_public((int)$user['id']);
    $ownRow['elo'] = $ownElo['provisional'] ? null : $ownElo['overall'];
} elseif ($board === 'chess') {
    try {
        $rows = dbq(
            'SELECT u.id, u.username, u.avatar,
                    cr.bullet, cr.blitz, cr.rapid,
                    (cr.bullet_games + cr.blitz_games + cr.rapid_games) AS chess_games,
                    ROUND((cr.bullet + cr.blitz + cr.rapid) / 3) AS overall
               FROM chess_ratings cr JOIN users u ON u.id = cr.user_id
              WHERE (cr.bullet_games + cr.blitz_games + cr.rapid_games) > 0
              ORDER BY overall DESC, u.username
              LIMIT 100'
        )->fetchAll();
    } catch (Throwable $e) {
        $rows = [];
        $chessMissing = true;
        error_log('[GamingPlatform] Schach-Leaderboard: ' . $e->getMessage());
    }
    $columns = ['Bullet', 'Blitz', 'Schnellschach', 'Gesamt', 'Partien'];

    if ($user && !$chessMissing) {
        $me = chess_rating_row((int)$user['id']);
        $myGames = (int)($me['bullet_games'] ?? 0) + (int)($me['blitz_games'] ?? 0) + (int)($me['rapid_games'] ?? 0);
        if ($myGames > 0) {
            $myOverall = chess_rating_overall($me);
            $ownRank = 1 + (int)db_val(
                'SELECT COUNT(*) FROM chess_ratings
                  WHERE (bullet_games + blitz_games + rapid_games) > 0
                    AND ROUND((bullet + blitz + rapid) / 3) > ?',
                [$myOverall]
            );
            $ownRow = [
                'id'          => $user['id'],
                'username'    => $user['username'],
                'avatar'      => $user['avatar'],
                'bullet'      => (int)$me['bullet'],
                'blitz'       => (int)$me['blitz'],
                'rapid'       => (int)$me['rapid'],
                'overall'     => $myOverall,
                'chess_games' => $myGames,
            ];
        }
    }
} else { // game
    $agg = $game['score_mode'] === 'sum'
        ? 'SUM(gs.points_earned)'
        : ($game['score_direction'] === 'asc' ? 'MIN(gs.score_value)' : 'MAX(gs.score_value)');
    $diffFilter = valid_difficulty($difficulty) ? ' AND gs.difficulty = ?' : '';

    $params = [$game['id']];
    if ($diffFilter !== '') $params[] = $difficulty;

    $rows = dbq(
        "SELECT u.id, u.username, u.avatar, s.level,
                $agg AS best, COUNT(gs.id) AS rounds
           FROM game_scores gs
           JOIN users u ON u.id = gs.user_id
           JOIN user_stats s ON s.user_id = u.id
          WHERE gs.game_id = ? $diffFilter
          GROUP BY u.id, u.username, u.avatar, s.level
          ORDER BY best " . ($game['score_direction'] === 'asc' ? 'ASC' : 'DESC') . ", u.username
          LIMIT 100",
        $params
    )->fetchAll();
    $columns = [$game['score_label'], 'Partien', 'Level'];

    if ($user) {
        $myParams = array_merge([$user['id'], $game['id']], $diffFilter !== '' ? [$difficulty] : []);
        $myVal = db_val(
            "SELECT $agg FROM game_scores gs WHERE gs.user_id = ? AND gs.game_id = ? $diffFilter",
            $myParams
        );
        if ($myVal !== null) {
            $cmp = $game['score_direction'] === 'asc' ? '<' : '>';
            $betterParams = array_merge([$game['id'], $myVal, (int)$user['id']], $diffFilter !== '' ? [$difficulty] : []);
            $countBetter = (int)db_val(
                "SELECT COUNT(DISTINCT gs.user_id) FROM game_scores gs
                  WHERE gs.game_id = ? AND gs.score_value $cmp ? AND gs.user_id != ? $diffFilter",
                $betterParams
            );
            $ownRank = $countBetter + 1;
            $ownRow = [
                'username' => $user['username'],
                'avatar'   => $user['avatar'],
                'level'    => $user['level'],
                'best'     => $myVal,
                'rounds'   => (int)db_val('SELECT COUNT(*) FROM game_scores WHERE user_id = ? AND game_id = ?', [$user['id'], $game['id']]),
            ];
        }
    }
}

// Flappy-Bestwert und Tages-Serie für die eigene Zeile (falls außerhalb Top 100).
if (($board === 'global' || $board === 'friends') && $user && $ownRow) {
    $ownRow['flappy_best'] = (int)db_val(
        "SELECT COALESCE(MAX(gs.score_value), 0) FROM game_scores gs JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ? AND g.game_key = 'flappy'",
        [(int)$user['id']]
    );
    $streakRow = daily_streak((int)$user['id']);
    $ownRow['streak'] = (int)$streakRow['current'];
}

// Gesamt-Elo für globale/freundesinterne Ranglisten ergänzen.
if ($board === 'global' || $board === 'friends') {
    $ratingMap = chess_ratings_many(array_column($rows, 'id'));
    foreach ($rows as &$r) {
        $rating = $ratingMap[(int)$r['id']] ?? null;
        $r['elo'] = ($rating && empty($rating['provisional'])) ? $rating['overall'] : null;
    }
    unset($r);
}

$fmtValue = function ($val) use ($board, $game) {
    if ($board === 'game' && $game && $game['game_key'] === 'sudoku') return format_time((int)$val);
    return nf($val);
};

page_header(['title' => 'Leaderboard – ' . APP_NAME, 'nav' => 'leaderboard']);
?>

<main>
    <div class="container section">
        <div class="section-head">
            <div>
                <h2>Ranglisten</h2>
                <p class="sub">Wer hat die Nase vorn? – Alle Werte live aus der Datenbank</p>
            </div>
        </div>

        <!-- Board-Tabs -->
        <div class="tabs">
            <a class="tab <?= $board === 'global' ? 'active' : '' ?>" href="<?= url('leaderboard.php?board=global') ?>">🌍 Global</a>
            <a class="tab <?= $board === 'game' ? 'active' : '' ?>" href="<?= url('leaderboard.php?board=game') ?>">🎮 Pro Spiel</a>
            <a class="tab <?= $board === 'chess' ? 'active' : '' ?>" href="<?= url('leaderboard.php?board=chess') ?>">♟️ Schach-Elo</a>
            <?php if ($user): ?>
            <a class="tab <?= $board === 'friends' ? 'active' : '' ?>" href="<?= url('leaderboard.php?board=friends') ?>">👥 Freunde</a>
            <?php endif; ?>
        </div>

        <?php if ($board === 'game'): ?>
        <!-- Spiel- und Schwierigkeitsfilter -->
        <form method="get" action="<?= url('leaderboard.php') ?>" class="flex gap-1 flex-wrap mb-2">
            <input type="hidden" name="board" value="game">
            <select class="input" name="game" style="max-width:230px;" onchange="this.form.submit()">
                <?php foreach (dbq('SELECT game_key, name FROM games WHERE is_active = 1 ORDER BY sort_order')->fetchAll() as $gopt): ?>
                <option value="<?= e($gopt['game_key']) ?>" <?= $gameKey === $gopt['game_key'] ? 'selected' : '' ?>><?= e($gopt['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <select class="input" name="difficulty" style="max-width:200px;" onchange="this.form.submit()">
                <option value="">Alle Schwierigkeiten</option>
                <option value="easy"   <?= $difficulty === 'easy'   ? 'selected' : '' ?>>Leicht</option>
                <option value="medium" <?= $difficulty === 'medium' ? 'selected' : '' ?>>Mittel</option>
                <option value="hard"   <?= $difficulty === 'hard'   ? 'selected' : '' ?>>Schwer</option>
            </select>
        </form>
        <?php endif; ?>

        <?php if ($board === 'friends' && !$friendIds): ?>
            <div class="card center text-muted">
                Du hast noch keine Freunde auf der Plattform. <a href="<?= url('friends.php') ?>">Finde Spieler →</a>
            </div>
        <?php elseif ($board === 'chess' && !$rows): ?>
            <div class="card center text-muted">
                <?php if ($chessMissing): ?>
                    Die Schach-Elo-Tabellen fehlen noch – bitte die Datenbank-Migration ausführen.
                <?php else: ?>
                    Noch keine gewerteten Schachpartien – <a href="<?= url('games/chess/') ?>">starte die erste!</a>
                <?php endif; ?>
            </div>
        <?php elseif (!$rows): ?>
            <div class="card center text-muted">
                Noch keine Einträge in dieser Rangliste – <a href="<?= url('games.php') ?>">sei der erste auf dem Board!</a>
            </div>
        <?php else: ?>
        <div class="card" style="padding:0; overflow:hidden;">
            <div class="table-scroll">
            <table class="lb-table lb-board">
                <thead>
                    <tr>
                        <th>Rang</th><th>Spieler</th>
                        <?php foreach ($columns as $col): ?><th><?= e($col) ?></th><?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $renderRow = function (array $r, int $pos, bool $isMe) use ($fmtValue, $board, $columns) { ?>
                        <tr class="<?= $isMe ? 'me-row' : ($pos <= 3 ? 'podium-row podium-' . $pos : '') ?>">
                            <td class="rank-cell rank-<?= $pos <= 3 ? $pos : '' ?>">
                                <?= ['🥇', '🥈', '🥉'][$pos - 1] ?? '#' . $pos ?>
                            </td>
                            <td>
                                <div class="lb-user">
                                    <?= avatar_html($r, 36) ?>
                                    <span>
                                        <a class="name" href="<?= url('profile.php?u=' . urlencode($r['username'])) ?>"><?= e($r['username']) ?></a>
                                        <?= $isMe ? ' <span class="badge badge-level">Du</span>' : '' ?>
                                    </span>
                                </div>
                            </td>
                            <?php if ($board === 'game'): ?>
                                <td><strong style="color:var(--accent-2)"><?= $fmtValue($r['best']) ?></strong></td>
                                <td><?= nf($r['rounds']) ?></td>
                                <td>Lv. <?= (int)$r['level'] ?></td>
                            <?php elseif ($board === 'chess'): ?>
                                <td><?= nf($r['bullet']) ?></td>
                                <td><?= nf($r['blitz']) ?></td>
                                <td><?= nf($r['rapid']) ?></td>
                                <td><strong style="color:var(--accent-2)"><?= nf($r['overall']) ?></strong></td>
                                <td><?= nf($r['chess_games']) ?></td>
                            <?php else: ?>
                                <td>Lv. <?= (int)$r['level'] ?></td>
                                <td><strong><?= nf($r['total_points']) ?></strong></td>
                                <td><strong style="color:var(--accent-2)"><?= $r['elo'] === null ? '–' : nf($r['elo']) ?></strong></td>
                                <td><?= (int)($r['flappy_best'] ?? 0) > 0 ? '🐤 ' . nf($r['flappy_best']) : '–' ?></td>
                                <td><?= (int)($r['streak'] ?? 0) > 0 ? '🔥 ' . nf($r['streak']) : '–' ?></td>
                                <td><?= nf($r['games_played']) ?></td>
                                <td><?= nf($r['wins']) ?></td>
                            <?php endif; ?>
                        </tr>
                    <?php };

                    // Top 3 zuerst (Podium), dann Rest
                    $top = array_slice($rows, 0, 3);
                    $rest = array_slice($rows, 3);
                    foreach ($top as $i => $r) $renderRow($r, $i + 1, $user && (int)$r['id'] === (int)$user['id']);
                    foreach ($rest as $i => $r) $renderRow($r, $i + 4, $user && (int)$r['id'] === (int)$user['id']);

                    // Eigene Zeile anhängen, falls nicht in Top 100
                    if ($user && $ownRow && $ownRank > 100) {
                        echo '<tr><td colspan="10" style="padding:6px; text-align:center; color:var(--muted);">⋯</td></tr>';
                        $renderRow($ownRow, $ownRank, true);
                    }
                    ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($user && $ownRank): ?>
        <div class="card mt-2 flex items-center gap-2 flex-wrap">
            <strong>📍 Deine Position: #<?= nf($ownRank) ?></strong>
            <?php if ($board === 'game'): ?>
                <span class="text-muted">in <?= e($game['name']) ?><?= valid_difficulty($difficulty) ? ' (' . difficulty_label($difficulty) . ')' : '' ?></span>
            <?php elseif ($board === 'chess'): ?>
                <span class="text-muted">mit <?= nf($ownRow['overall']) ?> Gesamt-Elo</span>
            <?php else: ?>
                <span class="text-muted">mit <?= nf($user['total_points']) ?> Punkten</span>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</main>

<?php page_footer();
