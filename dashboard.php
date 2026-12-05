<?php
require_once __DIR__ . '/includes/init.php';
require_login();

$user = current_user();
[$lvl, $xpIn, $xpNeed, $xpPct] = level_from_xp((int)$user['total_xp']);

// ---- Quests: Belohnung abholen (POST → Redirect, damit Neuladen nicht doppelt bucht) ----
$questError = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'claim_quest') {
    // Abgelaufenes Token nicht als rohe JSON-Antwort ausliefern, sondern mit
    // lesbarer Meldung zurück zur Quest-Karte schicken.
    if (!csrf_valid()) {
        redirect('dashboard.php?qerr=csrf#quests');
    }
    $questKey = (string)($_POST['quest'] ?? '');
    $claim    = quest_claim((int)$user['id'], $questKey);
    if (($claim['ok'] ?? false) === true) {
        // Mit Anker, damit die Seite nach dem Neuladen bei den Quests bleibt
        // statt wieder ganz oben zu stehen.
        redirect('dashboard.php?qdone=' . urlencode($questKey) . '#quests');
    }
    // Auch der Fehlerfall antwortet mit einer Weiterleitung: sonst bleibt die
    // POST-Seite stehen bzw. man landet oben und sieht die Meldung nicht.
    redirect('dashboard.php?qerr=' . urlencode((string)($claim['code'] ?? 'failed')) . '#quests');
}

// ---- Quest-Meldung nach der Weiterleitung (Erfolg oder Fehler) ----
$questFlash = null;
if (isset($_GET['qdone'])) {
    $doneDef = quest_definition((string)$_GET['qdone']);
    if ($doneDef) {
        $claimed = db_row(
            'SELECT points_awarded, xp_awarded FROM user_quest_claims
              WHERE user_id = ? AND quest_key = ? AND period_start = ?',
            [$user['id'], $doneDef['key'], quest_period_start($doneDef['scope'])]
        );
        if ($claimed) {
            $questFlash = [
                'title'  => $doneDef['title'],
                'points' => (int)$claimed['points_awarded'],
                'xp'     => (int)$claimed['xp_awarded'],
            ];
        }
    }
}
if (isset($_GET['qerr'])) {
    $questError = quest_claim_error_message((string)$_GET['qerr']);
}

$quests = quest_overview((int)$user['id']);

// ---- Eigene Ranglistenposition (globales Board) ----
$rank = 1 + (int)db_val(
    'SELECT COUNT(*) FROM user_stats WHERE total_points > ?',
    [(int)$user['total_points']]
);

// ---- Bestwerte pro Spiel ----
$games = dbq('SELECT * FROM games WHERE is_active = 1 ORDER BY sort_order')->fetchAll();
$bests = [];
foreach ($games as $g) {
    $assistFilter = $g['game_key'] === 'sudoku' ? ' AND assisted = 0' : '';
    if ($g['score_mode'] === 'sum') {
        $val = db_val(
            'SELECT COALESCE(SUM(points_earned), 0) FROM game_scores WHERE user_id = ? AND game_id = ?' . $assistFilter,
            [$user['id'], $g['id']]
        );
    } elseif ($g['score_direction'] === 'asc') {
        $val = db_val(
            'SELECT MIN(score_value) FROM game_scores WHERE user_id = ? AND game_id = ?' . $assistFilter,
            [$user['id'], $g['id']]
        );
    } else {
        $val = db_val(
            'SELECT MAX(score_value) FROM game_scores WHERE user_id = ? AND game_id = ?' . $assistFilter,
            [$user['id'], $g['id']]
        );
    }
    if ($val !== null) {
        $bests[$g['id']] = [
            'label' => $g['score_label'],
            'value' => $g['game_key'] === 'sudoku' ? format_time((int)$val) : nf($val),
            'key'   => $g['game_key'],
            'name'  => $g['name'],
            'icon'  => game_icon($g['cover_key']),
        ];
    }
}

// ---- Zuletzt gespielte Spiele ----
$recent = dbq(
    'SELECT g.name, g.game_key, g.cover_key, MAX(gs.created_at) AS last_played, COUNT(gs.id) AS rounds
       FROM game_scores gs JOIN games g ON g.id = gs.game_id
      WHERE gs.user_id = ?
      GROUP BY g.id
      ORDER BY last_played DESC
      LIMIT 4',
    [$user['id']]
)->fetchAll();

// ---- Letzte Achievements ----
$recentAch = dbq(
    'SELECT a.name, a.icon, a.description, ua.unlocked_at
       FROM user_achievements ua JOIN achievements a ON a.id = ua.achievement_id
      WHERE ua.user_id = ?
      ORDER BY ua.unlocked_at DESC
      LIMIT 4',
    [$user['id']]
)->fetchAll();

// ---- Offene Spielstände ----
$saves = dbq(
    'SELECT g.id, g.game_key, g.name, g.is_premium, sav.updated_at
       FROM game_saves sav JOIN games g ON g.id = sav.game_id
      WHERE sav.user_id = ?
      ORDER BY sav.updated_at DESC',
    [$user['id']]
)->fetchAll();
// Gespeicherte Premium-Spielstände erst nach der Freischaltung anbieten:
// Sonst führt "Fortsetzen" nur zur Paywall.
$saves = array_values(array_filter(
    $saves,
    fn(array $s): bool => store_game_unlocked((int)$user['id'], $s)
));

// ---- Tägliche Challenge ----
$dailyStreak = daily_streak((int)$user['id']);
$dailyEndsIn = daily_ends_in();
$dailyItems  = [];
foreach (daily_games() as $key => $cfg) {
    $challenge = daily_challenge($key);
    if (!$challenge) continue;
    $attempt  = daily_attempt((int)$user['id'], $key, (string)$challenge['challenge_date']);
    if ($attempt) $attempt = daily_attempt_view($attempt);
    $finished = $attempt && $attempt['finished_at'] !== null;
    $dailyGame = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$key]);
    $locked = $dailyGame !== null && !store_game_unlocked((int)$user['id'], $dailyGame);
    $resultText = null;
    if ($finished && $key === 'connect-four') {
        $cfResult = daily_connect_four_result($attempt);
        $resultText = $cfResult['label'] . ($cfResult['won'] ? ' · ' . daily_connect_four_time($cfResult) : '');
    }
    $dailyItems[] = [
        'key'        => $key,
        'label'      => $cfg['label'],
        'icon'       => game_icon($key),
        'difficulty' => (string)$challenge['difficulty'],
        'locked'     => $locked,
        'unlock_price' => $locked ? (int)($dailyGame['unlock_price'] ?? 0) : 0,
        'started'    => (bool)$attempt,
        'finished'   => $finished,
        'score'      => $finished ? (int)$attempt['score_value'] : null,
        'score_text' => $finished ? daily_value($key, (int)$attempt['score_value']) : null,
        'score_label'=> (string)$cfg['score_label'],
        'result_text'=> $resultText,
        'levels'     => (int)($cfg['levels'] ?? 0),
        'points'     => $finished ? (int)$attempt['points'] : null,
        'rank'       => $finished
            ? daily_rank($key, (string)$challenge['challenge_date'], $attempt)
            : null,
        'assisted'   => $finished && !empty($attempt['assisted']),
        'url'        => game_url($key),
    ];
}

page_header([
    'title' => 'Dashboard – ' . APP_NAME,
    'nav'   => 'dashboard',
    'js'    => ['assets/js/daily.js'],
]);
?>

<main>
    <div class="container section">
        <?php if (isset($_GET['welcome'])): ?>
        <div class="alert alert-success">🎉 Willkommen bei <?= e(APP_NAME) ?>, <?= e($user['username']) ?>! Starte dein erstes Spiel und sammle Punkte.</div>
        <?php endif; ?>

        <!-- Begrüßung + Level -->
        <div class="card mb-3">
            <div class="profile-head">
                <?= avatar_html($user, 76) ?>
                <div class="ph-info">
                    <h1>Hallo, <?= e($user['username']) ?> 👋</h1>
                    <p class="ph-meta mb-1">Mitglied seit <?= date('d.m.Y', strtotime($user['created_at'])) ?> ·
                        Globaler Rang <strong style="color:var(--accent-2)">#<?= nf($rank) ?></strong></p>
                    <div class="flex items-center gap-2 mb-1">
                        <span class="text-muted" style="font-size:.85rem; white-space:nowrap;">Level <?= $lvl ?></span>
                        <div class="progress" style="flex:1; max-width:420px;">
                            <div class="bar" style="width:<?= $xpPct ?>%"></div>
                        </div>
                        <span class="text-muted" style="font-size:.85rem; white-space:nowrap;"><?= nf($xpIn) ?> / <?= nf($xpNeed) ?> XP</span>
                    </div>
                </div>
                <div class="flex gap-1 flex-wrap">
                    <a class="btn btn-primary" href="<?= url('games.php') ?>">🎮 Spielen</a>
                    <a class="btn btn-ghost" href="<?= url('leaderboard.php') ?>">🏆 Rangliste</a>
                </div>
            </div>
        </div>

        <!-- Tägliche Challenge -->
        <?php if ($dailyItems): ?>
        <div class="card daily-card mb-3">
            <div class="daily-head">
                <div>
                    <h3>📅 Tägliche Challenge</h3>
                    <p>Ein Versuch pro Tag · Wertung nach dem letzten Level</p>
                </div>
                <div class="daily-meta">
                    <span class="daily-chip">🔥 <strong><?= nf($dailyStreak['current']) ?></strong> Tage Serie</span>
                    <span class="daily-chip">⏳ Endet in <strong data-countdown data-ends-in="<?= $dailyEndsIn ?>"><?= e(format_remaining((int)$dailyEndsIn)) ?></strong></span>
                </div>
            </div>
            <div class="daily-list">
                <?php foreach ($dailyItems as $d): ?>
                <div class="daily-item">
                    <span class="daily-icon"><?= $d['icon'] ?></span>
                    <div class="daily-info">
                        <strong><?= e($d['label']) ?> <span class="badge badge-<?= e($d['difficulty']) ?>"><?= e(difficulty_label($d['difficulty'])) ?></span></strong>
                        <span>
                            <?php if ($d['finished']): ?>
                                Gewertet<?= $d['rank'] ? ' · Rang #' . nf($d['rank']) : '' ?><?= $d['assisted'] ? ' · Tipp-Hilfe' : '' ?>
                                <?php if ($d['result_text'] !== null): ?>
                                    · <?= e($d['result_text']) ?>
                                <?php else: ?>
                                    · <?= e($d['score_text']) ?> <?= e($d['score_label']) ?> · <?= nf($d['points']) ?> Punkte
                                <?php endif; ?>
                            <?php elseif ($d['locked']): ?>
                                Premium-Spiel – zum Spielen freischalten
                            <?php elseif ($d['started']): ?>
                                Versuch läuft – heute nicht neu startbar
                            <?php else: ?>
                                Noch offen – <?= $d['levels'] > 0 ? (int)$d['levels'] . ' Level, Wertung automatisch' : 'jetzt deinen Versuch starten' ?>
                            <?php endif; ?>
                        </span>
                    </div>
                    <div class="daily-result">
                        <?php if ($d['locked']): ?>
                            <span class="badge badge-ach">🔒 Premium<?= $d['unlock_price'] > 0 ? ' · ' . nf($d['unlock_price']) . ' 💠' : '' ?></span>
                            <a class="btn btn-primary btn-sm" href="<?= e($d['url']) ?>?daily=1">Freischalten</a>
                        <?php elseif ($d['finished']): ?>
                            <span class="daily-score"><?= e($d['result_text'] ?? $d['score_text']) ?></span>
                            <a class="btn btn-ghost btn-sm" href="<?= url('daily.php?game=' . urlencode($d['key'])) ?>">Rangliste</a>
                        <?php elseif ($d['started']): ?>
                            <a class="btn btn-primary btn-sm" href="<?= e($d['url']) ?>?daily=1">Fortsetzen ▶</a>
                        <?php else: ?>
                            <a class="btn btn-primary btn-sm" href="<?= e($d['url']) ?>?daily=1">Spielen ▶</a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <a class="daily-more" href="<?= url('daily.php') ?>">Zur Tagesrangliste →</a>
        </div>
        <?php endif; ?>

        <!-- Quests -->
        <div class="card quest-card mb-3" id="quests">
            <?php if ($questFlash): ?>
            <div class="alert alert-success">✅ Quest „<?= e($questFlash['title']) ?>“ abgeholt: +<?= nf($questFlash['points']) ?> Punkte, +<?= nf($questFlash['xp']) ?> XP.</div>
            <?php endif; ?>
            <?php if ($questError): ?>
            <div class="alert alert-danger"><?= e($questError) ?></div>
            <?php endif; ?>
            <div class="quest-head">
                <div>
                    <h3>🎯 Quests</h3>
                    <p>Drei Ziele am Tag, drei in der Woche – quer durch die Spiele.</p>
                </div>
                <div class="quest-meta">
                    <span class="daily-chip">✅ <strong><?= $quests['daily_done'] ?>/3</strong> heute</span>
                    <span class="daily-chip">📅 <strong><?= $quests['weekly_done'] ?>/3</strong> diese Woche</span>
                </div>
            </div>

            <?php foreach ([['Heute', $quests['daily'], $quests['day_ends_in']], ['Diese Woche', $quests['weekly'], $quests['week_ends_in']]] as [$questGroup, $questItems, $questEndsIn]): ?>
            <h4 class="quest-group"><?= e($questGroup) ?> <span>· endet in <?= e(format_remaining((int)$questEndsIn)) ?></span></h4>
            <?php foreach ($questItems as $q): ?>
            <div class="quest-item<?= $q['done'] ? ' is-done' : '' ?>">
                <span class="quest-icon"><?= $q['icon'] ?></span>
                <div class="quest-info">
                    <strong><?= e($q['title']) ?></strong>
                    <span><?= e($q['desc']) ?></span>
                    <div class="progress quest-bar"><div class="bar" style="width:<?= (int)$q['pct'] ?>%"></div></div>
                </div>
                <div class="quest-side">
                    <span class="quest-count"><?= nf($q['progress']) ?> / <?= nf($q['target']) ?></span>
                    <?php if ($q['claimed']): ?>
                        <span class="quest-done">✓ Abgeholt</span>
                    <?php elseif ($q['done']): ?>
                        <form method="post" action="<?= url('dashboard.php') ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="claim_quest">
                            <input type="hidden" name="quest" value="<?= e($q['key']) ?>">
                            <button type="submit" class="btn btn-primary btn-sm">Abholen</button>
                        </form>
                    <?php else: ?>
                        <span class="quest-reward">+<?= nf($q['xp']) ?> XP · +<?= nf($q['points']) ?> P</span>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
            <?php endforeach; ?>
        </div>

        <!-- Statistik-Karten -->
        <div class="stats-grid stats-grid-4 mb-3">
            <div class="stat-card"><span class="stat-icon">💠</span><span class="stat-value"><?= nf($user['total_points']) ?></span><span class="stat-label">Gesamtpunkte</span></div>
            <div class="stat-card"><span class="stat-icon">🎯</span><span class="stat-value"><?= nf($user['games_played']) ?></span><span class="stat-label">Partien</span></div>
            <?= stat_record_card((int)$user['wins'], (int)$user['losses'], (int)$user['draws']) ?>
            <div class="stat-card"><span class="stat-icon">⭐</span><span class="stat-value">Lv. <?= $lvl ?></span><span class="stat-label">Aktuelles Level</span></div>
        </div>

        <!-- Schach-Elo -->
        <?php $chessElo = chess_ratings_public((int)$user['id']); ?>
        <div class="card mb-3">
            <div class="flex items-center justify-between gap-2 flex-wrap" style="margin-bottom:14px;">
                <h3 style="margin:0;">♟️ Schach-Elo <span class="text-muted" style="font-size:.8rem; font-weight:500;">Bullet · Blitz · Schnellschach</span></h3>
                <a class="btn btn-ghost btn-sm" href="<?= url('games/chess/') ?>">Zum Schach →</a>
            </div>
            <div class="chess-elo-row">
                <?php foreach ([['bullet', 'Bullet'], ['blitz', 'Blitz'], ['rapid', 'Schnellschach']] as [$eloKey, $eloLabel]): ?>
                <div class="chess-elo-item">
                    <span><?= e($eloLabel) ?></span>
                    <strong><?= $chessElo['provisional'] ? '–' : (int)$chessElo[$eloKey] ?></strong>
                    <small><?= (int)$chessElo['games'][$eloKey] === 1 ? '1 Partie' : (int)$chessElo['games'][$eloKey] . ' Partien' ?></small>
                </div>
                <?php endforeach; ?>
                <div class="chess-elo-item total">
                    <span>Gesamt</span>
                    <strong><?= $chessElo['provisional'] ? '–' : (int)$chessElo['overall'] ?></strong>
                    <small>Durchschnitt</small>
                </div>
            </div>
        </div>

        <div class="grid-2">
            <div>
                <!-- Persönliche Bestleistungen -->
                <div class="card mb-3">
                    <h3 style="margin-bottom:14px;">🏅 Persönliche Bestleistungen</h3>
                    <?php if ($bests): ?>
                    <div class="table-scroll">
                    <table class="lb-table">
                        <tbody>
                        <?php foreach ($bests as $b): ?>
                            <tr>
                                <td style="width:52px;"><span style="font-size:1.5rem;"><?= $b['icon'] ?></span></td>
                                <td><a href="<?= game_url($b['key']) ?>"><strong><?= e($b['name']) ?></strong></a></td>
                                <td class="text-muted" style="font-size:.85rem;"><?= e($b['label']) ?></td>
                                <td style="text-align:right;"><strong style="color:var(--accent-2); font-size:1.05rem;"><?= $b['value'] ?></strong></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                    <?php else: ?>
                    <p class="text-muted mb-0">Noch keine Bestwerte – <a href="<?= url('games.php') ?>">starte deine erste Partie!</a></p>
                    <?php endif; ?>
                </div>

                <!-- Zuletzt gespielt -->
                <div class="card">
                    <h3 style="margin-bottom:14px;">⏱️ Zuletzt gespielt</h3>
                    <?php if ($recent): ?>
                    <div class="table-scroll">
                    <table class="lb-table">
                        <tbody>
                        <?php foreach ($recent as $r): ?>
                            <tr>
                                <td style="width:52px;"><span style="font-size:1.5rem;"><?= game_icon($r['cover_key']) ?></span></td>
                                <td><a href="<?= game_url($r['game_key']) ?>"><strong><?= e($r['name']) ?></strong></a>
                                    <br><span class="text-muted" style="font-size:.8rem;"><?= (int)$r['rounds'] ?> Partien</span></td>
                                <td style="text-align:right;" class="text-muted"><?= time_ago($r['last_played']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                    <?php else: ?>
                    <p class="text-muted mb-0">Noch keine Partien gespielt.</p>
                    <?php endif; ?>
                </div>
            </div>

            <div>
                <!-- Fortschritt -->
                <div class="card mb-3">
                    <h3 style="margin-bottom:14px;">🚀 Dein Fortschritt</h3>
                    <div class="center mb-2">
                        <div class="level-badge" style="margin-inline:auto;"><?= $lvl ?></div>
                        <div class="text-muted mt-1" style="font-size:.9rem;">Level <?= $lvl ?> · <?= nf((int)$user['total_xp']) ?> XP total</div>
                    </div>
                    <div class="progress mb-1"><div class="bar" style="width:<?= $xpPct ?>%"></div></div>
                    <p class="text-muted center mb-0" style="font-size:.85rem;">
                        Noch <strong><?= nf($xpNeed - $xpIn) ?> XP</strong> bis Level <?= $lvl + 1 ?>
                    </p>
                </div>

                <!-- Fortsetzbare Spielstände -->
                <?php if ($saves): ?>
                <div class="card mb-3">
                    <h3 style="margin-bottom:14px;">💾 Spielstände</h3>
                    <?php foreach ($saves as $s): ?>
                    <div class="flex items-center gap-2 mb-1">
                        <span style="font-size:1.3rem;"><?= game_icon($s['game_key']) ?></span>
                        <strong><?= e($s['name']) ?></strong>
                        <span class="text-muted" style="font-size:.82rem;"><?= time_ago($s['updated_at']) ?></span>
                        <a class="btn btn-secondary btn-sm" style="margin-left:auto;" href="<?= game_url($s['game_key']) ?>">Fortsetzen ▶</a>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <!-- Letzte Achievements -->
                <div class="card">
                    <h3 style="margin-bottom:14px;">🏆 Letzte Achievements</h3>
                    <?php if ($recentAch): ?>
                    <div class="flex flex-wrap gap-1">
                        <?php foreach ($recentAch as $a): ?>
                        <div class="ach-card" style="flex:1; min-width:180px;">
                            <div class="ach-icon"><?= $a['icon'] ?></div>
                            <div>
                                <h4><?= e($a['name']) ?></h4>
                                <p><?= e($a['description']) ?></p>
                                <span class="ach-xp"><?= time_ago($a['unlocked_at']) ?></span>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <p class="text-muted mb-0">Noch keine Achievements – <a href="<?= url('games.php') ?>">los geht's!</a></p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</main>

<?php page_footer();
