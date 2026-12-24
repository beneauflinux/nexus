<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/leaderboard_week.php';

$user = current_user();
$board = $_GET['board'] ?? 'global';          // global | week | game | friends
$gameKey = $_GET['game'] ?? '';
$difficulty = $_GET['difficulty'] ?? '';
$variant = 'original';
$hintAssistKeys = store_hint_assisted_game_keys();

// Unbekannte Board-Werte (auch alte Chess-Links) fallen auf Global zurück.
if (!in_array($board, ['global', 'week', 'game', 'friends'], true)) $board = 'global';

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
// Stack Tower hat mit Experte eine fünfte Stufe, die nur dort spielbar ist.
$allowExpert = ($game['game_key'] ?? '') === 'stack';
if (($game['game_key'] ?? '') === 'snake') {
    $variant = snake_variant((string)($_GET['variant'] ?? 'original'));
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

// ------------------------------------------------------------------ Sortierung
// Jede Statistik-Spalte der globalen/Freundes-Rangliste ist sortierbar.
$sortCols = [
    'level'  => 'Level',
    'points' => 'Punkte',
    'flappy' => 'Flappy',
    'streak' => 'Tages-Serie',
    'games'  => 'Partien',
    'wins'   => 'Siege',
];
$sortKey = (string)($_GET['sort'] ?? 'points');
if (!isset($sortCols[$sortKey])) $sortKey = 'points';
$sortDir = (($_GET['dir'] ?? 'desc') === 'asc') ? 'asc' : 'desc';

/**
 * Wie viele Spieler stehen in der globalen Rangliste vor mir?
 * Wird nur gebraucht, wenn die eigene Zeile außerhalb der Top 100 liegt.
 */
function lb_count_better(string $key, int $mine, string $dir): int
{
    if ($mine < 0) return 0;
    $op = $dir === 'asc' ? '<' : '>';
    switch ($key) {
        case 'level':
            $sql = "SELECT COUNT(*) FROM user_stats s WHERE s.games_played > 0 AND s.level $op ?";
            break;
        case 'games':
            $sql = "SELECT COUNT(*) FROM user_stats s WHERE s.games_played > 0 AND s.games_played $op ?";
            break;
        case 'wins':
            $sql = "SELECT COUNT(*) FROM user_stats s WHERE s.games_played > 0 AND s.wins $op ?";
            break;
        case 'streak':
            $sql = "SELECT COUNT(*) FROM user_stats s
                      JOIN user_daily_streaks ds ON ds.user_id = s.user_id
                     WHERE s.games_played > 0 AND " . daily_streak_sql_current('ds') . " $op ?";
            break;
        case 'flappy':
            $sql = "SELECT COUNT(*) FROM user_stats s
                      JOIN (SELECT gs.user_id, MAX(gs.score_value) AS b
                              FROM game_scores gs JOIN games g ON g.id = gs.game_id
          WHERE g.game_key = 'flappy'
                             GROUP BY gs.user_id) f ON f.user_id = s.user_id
                     WHERE s.games_played > 0 AND f.b $op ?";
            break;
        default:
            $sql = "SELECT COUNT(*) FROM user_stats s WHERE s.games_played > 0 AND s.total_points $op ?";
    }
    return (int)db_val($sql, [$mine]);
}

/**
 * Höchster Flattervogel-Wert je Spieler samt Stufe, auf der er liegt.
 * Bei Gleichstand zählt die schwerere Stufe (Leicht < Mittel < Schwer).
 *
 * @return array<int, array{value:int, difficulty:string}>
 */
function lb_flappy_bests(): array
{
    $bests = [];
    $diffRank = ['easy' => 1, 'medium' => 2, 'hard' => 3, 'boss' => 4];
    foreach (dbq(
        "SELECT gs.user_id, gs.difficulty, MAX(gs.score_value) AS best
           FROM game_scores gs JOIN games g ON g.id = gs.game_id
          WHERE g.game_key = 'flappy'
          GROUP BY gs.user_id, gs.difficulty"
    )->fetchAll() as $fr) {
        $uid  = (int)$fr['user_id'];
        $val  = (int)$fr['best'];
        $diff = in_array($fr['difficulty'], ['easy', 'medium', 'hard', 'boss'], true)
            ? (string)$fr['difficulty']
            : 'medium';
        $cur  = $bests[$uid] ?? null;
        if (!$cur || $val > $cur['value']
            || ($val === $cur['value'] && $diffRank[$diff] > $diffRank[$cur['difficulty']])) {
            $bests[$uid] = ['value' => $val, 'difficulty' => $diff];
        }
    }
    return $bests;
}

/**
 * Höchster Stack-Tower-Wert je Spieler samt Stufe, auf der er liegt.
 * Bei Gleichstand zählt die höhere Stufe (Leicht < Mittel < Schwer < Experte < Boss).
 *
 * @return array<int, array{value:int, difficulty:string}>
 */
function lb_stack_bests(): array
{
    $bests = [];
    $diffRank = ['easy' => 1, 'medium' => 2, 'hard' => 3, 'expert' => 4, 'boss' => 5];
    foreach (dbq(
        "SELECT gs.user_id, gs.difficulty, MAX(gs.score_value) AS best
           FROM game_scores gs JOIN games g ON g.id = gs.game_id
          WHERE g.game_key = 'stack'
          GROUP BY gs.user_id, gs.difficulty"
    )->fetchAll() as $sr) {
        $uid  = (int)$sr['user_id'];
        $val  = (int)$sr['best'];
        $diff = in_array($sr['difficulty'], ['easy', 'medium', 'hard', 'expert', 'boss'], true)
            ? (string)$sr['difficulty']
            : 'medium';
        $cur  = $bests[$uid] ?? null;
        if (!$cur || $val > $cur['value']
            || ($val === $cur['value'] && $diffRank[$diff] > $diffRank[$cur['difficulty']])) {
            $bests[$uid] = ['value' => $val, 'difficulty' => $diff];
        }
    }
    return $bests;
}

// ------------------------------------------------------------------ Ranglisten-Daten
$rows = [];
$columns = [];
$ownRank = null;
$ownRow = null;
$ownRowNotListed = false;

if ($board === 'week') {
    $rows = lb_week_rows();
    $columns = ['Punkte', 'Level'];

    if ($user) {
        $ownIndex = null;
        foreach ($rows as $i => $r) {
            if ((int)$r['id'] === (int)$user['id']) {
                $ownIndex = $i;
                break;
            }
        }
        if ($ownIndex !== null) {
            // Innerhalb der Top 100: Zeile und Platz stehen schon fest.
            $ownRow = $rows[$ownIndex];
            $ownRank = $ownIndex + 1;
        } else {
            $ownWeek = lb_week_own((int)$user['id']);
            if ($ownWeek !== null) {
                $ownRank = $ownWeek['rank'];
                $ownRow = $user;
                $ownRow['week_points'] = $ownWeek['points'];
                // Auch bei Gleichstand am Limit muss die eigene Zeile erscheinen.
                $ownRowNotListed = true;
            }
        }
    }
} elseif ($board === 'global') {
    $rows = dbq(
        "SELECT u.id, u.username, u.avatar, s.level, s.total_points, s.games_played, s.wins,
                COALESCE(f.best, 0) AS flappy_best,
                " . daily_streak_sql_current('ds') . " AS streak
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
    $columns = array_values($sortCols);

    if ($user) {
        $ownRow = $user;
    }
} elseif ($board === 'friends') {
    $in = implode(',', array_fill(0, count($friendIds), '?'));
    $params = array_merge(array_map('intval', $friendIds), [(int)$user['total_points']], array_map('intval', $friendIds));

    $rows = dbq(
        "SELECT u.id, u.username, u.avatar, s.level, s.total_points, s.games_played, s.wins,
                COALESCE(f.best, 0) AS flappy_best,
                " . daily_streak_sql_current('ds') . " AS streak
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
    $columns = array_values($sortCols);

    $ownRow = $user;
} else { // game
    $agg = $game['score_mode'] === 'sum'
        ? 'SUM(gs.points_earned)'
        : ($game['score_direction'] === 'asc' ? 'MIN(gs.score_value)' : 'MAX(gs.score_value)');
    $allowBoss = !empty($game['boss_enabled'])
        || ($user && store_boss_unlocked((int)$user['id'], $game));
    $diffAllowed = valid_difficulty($difficulty, $allowBoss)
        || ($allowExpert && $difficulty === 'expert');
    $diffFilter = $diffAllowed ? ' AND gs.difficulty = ?' : '';
    // Gekaufte Tipps (Sudoku und Minesweeper) sind Hilfe: Sie erscheinen nicht
    // in der unassisted Bestenliste und werden auch nicht zum persönlichen Bestwert.
    $assistFilter = in_array($game['game_key'], $hintAssistKeys, true) ? ' AND gs.assisted = 0' : '';
    // Snake hält Original und Extra getrennt, damit die Extra-Superfoods
    // die klassische Bestenliste nicht verändern.
    $variantFilter = $game['game_key'] === 'snake' ? ' AND gs.variant = ?' : '';
    // Minesweeper sortiert nach Zeit: Niederlagen dürfen keine Bestzeit stellen.
    $winFilter = $game['game_key'] === 'minesweeper' ? ' AND gs.won = 1' : '';

    $params = [$game['id']];
    if ($diffFilter !== '') $params[] = $difficulty;
    if ($variantFilter !== '') $params[] = $variant;

    $rows = dbq(
        // LEFT JOIN: Scores ohne user_stats-Zeile bleiben in der Rangliste sichtbar.
        "SELECT u.id, u.username, u.avatar, COALESCE(s.level, 1) AS level,
                $agg AS best, COUNT(gs.id) AS rounds
           FROM game_scores gs
           JOIN users u ON u.id = gs.user_id
      LEFT JOIN user_stats s ON s.user_id = u.id
          WHERE gs.game_id = ? $diffFilter $variantFilter $assistFilter $winFilter
          GROUP BY u.id, u.username, u.avatar, s.level
          ORDER BY best " . ($game['score_direction'] === 'asc' ? 'ASC' : 'DESC') . ", u.username
          LIMIT 100",
        $params
    )->fetchAll();
    $columns = [$game['score_label'], 'Partien', 'Level'];

    if ($user) {
        $myParams = array_merge([$user['id'], $game['id']], $diffFilter !== '' ? [$difficulty] : []);
        if ($variantFilter !== '') $myParams[] = $variant;
        $myVal = db_val(
            "SELECT $agg FROM game_scores gs WHERE gs.user_id = ? AND gs.game_id = ? $diffFilter $variantFilter $assistFilter $winFilter",
            $myParams
        );
        if ($myVal !== null) {
            $cmp = $game['score_direction'] === 'asc' ? '<' : '>';
            $betterParams = array_merge([$game['id'], $myVal, (int)$user['id']], $diffFilter !== '' ? [$difficulty] : []);
            if ($variantFilter !== '') $betterParams[] = $variant;
            $countBetter = (int)db_val(
                "SELECT COUNT(DISTINCT gs.user_id) FROM game_scores gs
                  WHERE gs.game_id = ? AND gs.score_value $cmp ? AND gs.user_id != ? $diffFilter $variantFilter $assistFilter $winFilter",
                $betterParams
            );
            $ownRank = $countBetter + 1;
            $roundsSql = 'SELECT COUNT(*) FROM game_scores WHERE user_id = ? AND game_id = ?';
            $roundsParams = [$user['id'], $game['id']];
            if ($game['game_key'] === 'snake') { $roundsSql .= ' AND variant = ?'; $roundsParams[] = $variant; }
            $ownRow = [
                'id'       => (int)$user['id'],
                'username' => $user['username'],
                'avatar'   => $user['avatar'],
                'level'    => $user['level'],
                'best'     => $myVal,
                'rounds'   => (int)db_val($roundsSql, $roundsParams),
            ];
        }
    }

    // Stack: Stufe mitzeigen, solange nicht nach einer Stufe gefiltert wird –
    // sonst ist in „Alle Schwierigkeiten“ nicht erkennbar, ob der Wert aus
    // Experte (10.000er-Limit) oder einer anderen Stufe stammt.
    if ($game['game_key'] === 'stack' && !$diffAllowed) {
        $stackBests = lb_stack_bests();
        foreach ($rows as &$r) {
            $r['stack_diff'] = $stackBests[(int)$r['id']]['difficulty'] ?? null;
        }
        unset($r);
        if ($ownRow && $user) {
            $ownRow['stack_diff'] = $stackBests[(int)$user['id']]['difficulty'] ?? null;
        }
    }

    // Flattervogel: Stufe mitzeigen, solange nicht nach einer Stufe gefiltert wird –
    // sonst ist der Bestwert (z. B. 23) nicht von Leicht oder Schwer zu unterscheiden.
    if ($game['game_key'] === 'flappy' && !valid_difficulty($difficulty, true)) {
        $flappyBests = lb_flappy_bests();
        foreach ($rows as &$r) {
            $r['flappy_diff'] = $flappyBests[(int)$r['id']]['difficulty'] ?? null;
        }
        unset($r);
        if ($ownRow && $user) {
            $ownRow['flappy_diff'] = $flappyBests[(int)$user['id']]['difficulty'] ?? null;
        }
    }
}

// Flappy-Bestwert samt Stufe und Tages-Serie für alle Zeilen (und die eigene).
if ($board === 'global' || $board === 'friends') {
    $flappyBest = lb_flappy_bests();

    foreach ($rows as &$r) {
        $hit = $flappyBest[(int)$r['id']] ?? null;
        $r['flappy_best'] = $hit['value'] ?? 0;
        $r['flappy_diff'] = $hit['difficulty'] ?? null;
    }
    unset($r);

    if ($user && $ownRow) {
        $hit = $flappyBest[(int)$user['id']] ?? null;
        $ownRow['flappy_best'] = $hit['value'] ?? 0;
        $ownRow['flappy_diff'] = $hit['difficulty'] ?? null;
        $streakRow = daily_streak((int)$user['id']);
        $ownRow['streak'] = (int)$streakRow['current'];
    }
}

// Sortieren und Sortier-Kopfzeilen bauen (globale und Freundes-Rangliste).
$headers = [];
if ($board === 'global' || $board === 'friends') {
    $sortValue = function (array $r) use ($sortKey): int {
        switch ($sortKey) {
            case 'level':  return (int)$r['level'];
            case 'flappy': return (int)($r['flappy_best'] ?? 0);
            case 'streak': return (int)($r['streak'] ?? 0);
            case 'games':  return (int)$r['games_played'];
            case 'wins':   return (int)$r['wins'];
            default:       return (int)$r['total_points'];
        }
    };

    usort($rows, function ($a, $b) use ($sortValue, $sortDir) {
        $va = $sortValue($a);
        $vb = $sortValue($b);
        if ($va === $vb) return strcmp((string)$a['username'], (string)$b['username']);
        return $sortDir === 'asc' ? ($va <=> $vb) : ($vb <=> $va);
    });

    // Eigene Position in der aktuell gewählten Sortierung.
    if ($user && $ownRow) {
        $pos = null;
        foreach ($rows as $i => $r) {
            if ((int)$r['id'] === (int)$user['id']) { $pos = $i + 1; break; }
        }
        if ($pos === null && $board === 'global') {
            $mine = $sortValue($ownRow);
            if ($mine >= 0) $pos = 1 + lb_count_better($sortKey, $mine, $sortDir);
        }
        $ownRank = $pos;
    }

    foreach ($sortCols as $key => $label) {
        $nextDir = ($sortKey === $key && $sortDir === 'desc') ? 'asc' : 'desc';
        $arrow = $sortKey === $key ? ($sortDir === 'desc' ? '▼' : '▲') : '↕';
        $headers[] = '<a class="lb-sort' . ($sortKey === $key ? ' active' : '') . '"'
            . ' href="' . e(url('leaderboard.php?board=' . $board . '&sort=' . $key . '&dir=' . $nextDir)) . '">'
            . e($label) . ' <span class="lb-sort-arrow">' . $arrow . '</span></a>';
    }
} else {
    $headers = array_map(fn($c) => e($c), $columns);
}

// Mini-Vitrine: bis zu drei gewählte Erfolge neben jedem Namen (gebündelt).
$showcaseIds = [];
foreach ($rows as $r) {
    if (!empty($r['id'])) $showcaseIds[] = (int)$r['id'];
}
if ($user) $showcaseIds[] = (int)$user['id'];
$miniShowcases = mini_showcase_for_users($showcaseIds, $user ? (int)$user['id'] : null);
foreach ($rows as &$r) {
    $r['mini_showcase_html'] = mini_showcase_html(
        $miniShowcases[(int)($r['id'] ?? 0)] ?? [],
        (string)($r['username'] ?? '')
    );
}
unset($r);
if ($ownRow && $user) {
    $ownRow['mini_showcase_html'] = mini_showcase_html(
        $miniShowcases[(int)$user['id']] ?? [],
        (string)$user['username']
    );
}

// Titel und Namenseffekt für alle Zeilen und die eigene Zeile gebündelt.
$nameRows = $rows;
if ($ownRow && $user) $nameRows[] = $ownRow;
store_attach_name_cosmetics($nameRows);
foreach ($rows as $i => $r) {
    $rows[$i]['title'] = (string)($nameRows[$i]['title'] ?? '');
    $rows[$i]['name_effect'] = (string)($nameRows[$i]['name_effect'] ?? '');
}
if ($ownRow && $user) {
    $ownCosmetics = $nameRows[count($nameRows) - 1] ?? [];
    $ownRow['title'] = (string)($ownCosmetics['title'] ?? '');
    $ownRow['name_effect'] = (string)($ownCosmetics['name_effect'] ?? '');
}

$fmtValue = function ($val) use ($board, $game, $hintAssistKeys) {
    if ($board === 'game' && $game && in_array($game['game_key'], $hintAssistKeys, true)) return format_time((int)$val);
    return nf($val);
};

page_header(['title' => 'Leaderboard – ' . APP_NAME, 'nav' => 'leaderboard']);
?>

<main>
    <div class="container section">
        <div class="page-head">
            <div>
                <h1>Ranglisten</h1>
                <p class="page-lede"><?= $board === 'week' ? 'Punkte der letzten 7 Tage – neue Spieler können schneller oben mitspielen.' : 'Alle Werte live aus der Datenbank – nach Punkten, Level, Partien und Tages-Serie sortierbar.' ?></p>
            </div>
            <div class="page-actions">
                <a class="btn btn-ghost" href="<?= url('games.php') ?>"><?= icon('gamepad', 15) ?> Spiele</a>
            </div>
        </div>

        <nav class="tabs" aria-label="Ranglisten">
            <a class="tab <?= $board === 'global' ? 'active' : '' ?>" href="<?= url('leaderboard.php?board=global') ?>" <?= $board === 'global' ? 'aria-current="page"' : '' ?>><?= icon('trophy', 14) ?> Global</a>
            <a class="tab <?= $board === 'week' ? 'active' : '' ?>" href="<?= url('leaderboard.php?board=week') ?>" <?= $board === 'week' ? 'aria-current="page"' : '' ?>><?= icon('calendar', 14) ?> 7 Tage</a>
            <a class="tab <?= $board === 'game' ? 'active' : '' ?>" href="<?= url('leaderboard.php?board=game') ?>" <?= $board === 'game' ? 'aria-current="page"' : '' ?>><?= icon('gamepad', 14) ?> Pro Spiel</a>
            <?php if ($user): ?>
            <a class="tab <?= $board === 'friends' ? 'active' : '' ?>" href="<?= url('leaderboard.php?board=friends') ?>" <?= $board === 'friends' ? 'aria-current="page"' : '' ?>><?= icon('users', 14) ?> Freunde</a>
            <?php endif; ?>
        </nav>

        <?php if ($board === 'week'): ?>
        <p class="lb-note"><?= icon('calendar', 13) ?> Nur Punkte der letzten 7 Tage. Der lebenslange Punktestand steht unter Global.</p>
        <?php endif; ?>

        <?php if ($board === 'game'): ?>
        <!-- Spiel- und Schwierigkeitsfilter -->
        <form method="get" action="<?= url('leaderboard.php') ?>" class="filter-bar mb-2">
            <input type="hidden" name="board" value="game">
            <label class="filter-field"><span>Spiel</span>
            <select class="input" name="game" onchange="this.form.submit()">
                <?php foreach (dbq('SELECT game_key, name FROM games WHERE is_active = 1 ORDER BY sort_order')->fetchAll() as $gopt): ?>
                <option value="<?= e($gopt['game_key']) ?>" <?= $gameKey === $gopt['game_key'] ? 'selected' : '' ?>><?= e($gopt['name']) ?></option>
                <?php endforeach; ?>
            </select>
            </label>
            <?php if (($game['game_key'] ?? '') === 'snake'): ?>
            <label class="filter-field"><span>Version</span>
            <select class="input" name="variant" onchange="this.form.submit()">
                <?php foreach (snake_variants() as $vkey => $vmeta): ?>
                <option value="<?= e($vkey) ?>" <?= $variant === $vkey ? 'selected' : '' ?>><?= e($vmeta['label']) ?></option>
                <?php endforeach; ?>
            </select>
            </label>
            <?php endif; ?>
            <label class="filter-field"><span>Schwierigkeit</span>
            <select class="input" name="difficulty" onchange="this.form.submit()">
                <option value="">Alle Schwierigkeiten</option>
                <option value="easy"   <?= $difficulty === 'easy'   ? 'selected' : '' ?>>Leicht</option>
                <option value="medium" <?= $difficulty === 'medium' ? 'selected' : '' ?>>Mittel</option>
                <option value="hard"   <?= $difficulty === 'hard'   ? 'selected' : '' ?>>Schwer</option>
                <?php if ($allowExpert): ?>
                <option value="expert" <?= $difficulty === 'expert' ? 'selected' : '' ?>>Experte</option>
                <?php endif; ?>
                <?php if ($allowBoss): ?>
                <option value="boss"   <?= $difficulty === 'boss'   ? 'selected' : '' ?>>Boss</option>
                <?php endif; ?>
            </select>
            </label>
        </form>
        <?php if (in_array((string)($game['game_key'] ?? ''), $hintAssistKeys, true)): ?>
        <p class="lb-note"><?= icon('info', 13) ?> Läufe mit gekauften Tipps (Sudoku und Minesweeper) werden hier nicht als unassisted Bestwert gewertet.</p>
        <?php elseif (($game['game_key'] ?? '') === 'snake'): ?>
        <p class="lb-note"><?= icon('info', 13) ?> Original und Extra haben getrennte Ranglisten. In beiden zählt nur die Menge Futter – Goldapfel- und Regenbogen-Bonus verbessern den Platz nicht.</p>
        <?php endif; ?>
        <?php endif; ?>

        <?php if ($board === 'friends' && !$friendIds): ?>
            <div class="empty-state">
                <p>Du hast noch keine Freunde auf der Plattform.</p>
                <a class="btn btn-primary btn-sm" href="<?= url('friends.php') ?>">Spieler finden</a>
            </div>
        <?php elseif (!$rows): ?>
            <?php
            // Direkt ins gewählte Spiel und in die gewählte Stufe springen,
            // statt nur die Spieleliste zu öffnen.
            $playHref = url('games.php');
            $playDiff = '';
            if ($board === 'game' && $game) {
                $playDiff = $diffAllowed ? (string)$difficulty : '';
                $playHref = game_url((string)$game['game_key']);
                $playQuery = [];
                if ($playDiff !== '') $playQuery[] = 'difficulty=' . rawurlencode($playDiff);
                if (($game['game_key'] ?? '') === 'snake') $playQuery[] = 'variant=' . rawurlencode($variant);
                if ($playQuery) $playHref .= '?' . implode('&', $playQuery);
                // Flappy, Stack und Sudoku starten den Boss über ?boss=1.
                if ($playDiff === 'boss') $playHref .= '&boss=1';
            }
            ?>
            <div class="empty-state">
                <?php if ($board === 'week'): ?>
                <p>Noch keine Punkte in den letzten 7 Tagen.</p>
                <?php else: ?>
                <p>Noch keine Einträge in dieser Rangliste<?= $board === 'game' && $game ? ' für ' . e($game['name']) . ($playDiff !== '' ? ' (' . e(difficulty_label($playDiff)) . ')' : '') : '' ?>.</p>
                <?php endif; ?>
                <a class="btn btn-primary btn-sm" href="<?= e($playHref) ?>">Jetzt spielen</a>
            </div>
        <?php else: ?>
        <div class="card" style="padding:0; overflow:hidden;">
            <div class="table-scroll">
            <table class="lb-table lb-board<?= ($board === 'global' || $board === 'friends') ? ' lb-stats' : '' ?><?= $board === 'week' ? ' lb-week' : '' ?>">
                <thead>
                    <tr>
                        <th>Rang</th><th>Spieler</th>
                        <?php foreach ($headers as $h): ?><th><?= $h ?></th><?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $renderRow = function (array $r, int $pos, bool $isMe) use ($fmtValue, $board, $columns) { ?>
                        <tr class="<?= $isMe ? 'me-row' : ($pos <= 3 ? 'podium-row podium-' . $pos : '') ?>">
                            <td class="rank-cell rank-<?= $pos <= 3 ? $pos : '' ?>">
                                <span>#<?= $pos ?></span>
                            </td>
                            <td>
                                <div class="lb-user">
                                    <?= avatar_html($r, 36) ?>
                                    <span class="lb-user-main">
                                        <a class="name" href="<?= url('profile.php?u=' . urlencode($r['username'])) ?>"><?= store_user_name_html($r) ?></a>
                                        <?= store_user_title_html($r) ?>
                                        <?= $r['mini_showcase_html'] ?? '' ?>
                                        <?= $isMe ? ' <span class="badge badge-level">Du</span>' : '' ?>
                                    </span>
                                </div>
                            </td>
                            <?php if ($board === 'week'): ?>
                                <td><strong class="is-score"><?= nf($r['week_points']) ?></strong></td>
                                <td>Lv. <?= (int)$r['level'] ?></td>
                            <?php elseif ($board === 'game'): ?>
                                <td>
                                    <strong class="is-score"><?= $fmtValue($r['best']) ?></strong><?= !empty($r['flappy_diff']) ? ' <span class="lb-diff">' . e(difficulty_label($r['flappy_diff'])) . '</span>' : '' ?><?= !empty($r['stack_diff']) ? ' <span class="lb-diff">' . e(difficulty_label($r['stack_diff'])) . '</span>' : '' ?>
                                </td>
                                <td><?= nf($r['rounds']) ?></td>
                                <td>Lv. <?= (int)$r['level'] ?></td>
                            <?php else: ?>
                                <td>Lv. <?= (int)$r['level'] ?></td>
                                <td><strong><?= nf($r['total_points']) ?></strong></td>
                                <td>
                                    <?php if ((int)($r['flappy_best'] ?? 0) > 0): ?>
                                        <?= nf($r['flappy_best']) ?><?= !empty($r['flappy_diff']) ? ' <span class="lb-diff">' . e(difficulty_label($r['flappy_diff'])) . '</span>' : '' ?>
                                    <?php else: ?>–<?php endif; ?>
                                </td>
                                <td><?= (int)($r['streak'] ?? 0) > 0 ? nf($r['streak']) : '–' ?></td>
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
                    if ($user && $ownRow && ($ownRowNotListed || $ownRank > 100)) {
                        $colSpan = count($headers) + 2;
                        echo '<tr><td colspan="' . $colSpan . '" class="lb-gap">…</td></tr>';
                        $renderRow($ownRow, $ownRank, true);
                    }
                    ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($user && $ownRank): ?>
        <div class="lb-own">
            <span class="lb-own-rank">#<?= nf($ownRank) ?></span>
            <div>
                <strong>Deine Position</strong>
                <span>
                    <?php if ($board === 'week'): ?>
                        mit <?= nf($ownRow['week_points']) ?> Punkten in den letzten 7 Tagen
                    <?php elseif ($board === 'game'): ?>
                                                            in <?= e($game['name']) ?><?= ($game['game_key'] ?? '') === 'snake' ? ' · ' . e(snake_variant_label($variant)) : '' ?><?= $diffAllowed ? ' (' . difficulty_label($difficulty) . ')' : '' ?>
                    <?php else: ?>
                        mit <?= nf($user['total_points']) ?> Punkten<?= $sortKey !== 'points' ? ' · sortiert nach ' . e($sortCols[$sortKey]) : '' ?>
                    <?php endif; ?>
                </span>
            </div>
        </div>
        <?php endif; ?>
    </div>
</main>

<?php page_footer();
