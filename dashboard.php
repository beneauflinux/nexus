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
            if ($doneDef['key'] === 'd_login') {
                $questFlash['streak'] = quest_login_streak((int)$user['id'])['current'];
            }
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
        if ((int)$val <= 0) continue;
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
            'cover_key' => $g['cover_key'],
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
        'cover_key'  => $key,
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
        <div class="alert alert-success"><?= icon('check', 15) ?> Willkommen bei <?= e(APP_NAME) ?>, <?= e($user['username']) ?>. Starte dein erstes Spiel und sammle Punkte.</div>
        <?php endif; ?>

        <header class="dashboard-head">
            <?= avatar_html($user, 68) ?>
            <div class="dashboard-id">
                <span class="dashboard-kicker">Dein Konto</span>
                <h1>Hallo, <?= e($user['username']) ?></h1>
                <p class="dashboard-meta">
                    Mitglied seit <?= date('d.m.Y', strtotime($user['created_at'])) ?>
                    <span aria-hidden="true">·</span>
                    Globaler Rang <strong class="is-score">#<?= nf($rank) ?></strong>
                    <span aria-hidden="true">·</span>
                    <?= nf($user['wins']) ?> S / <?= nf($user['losses']) ?> N / <?= nf($user['draws']) ?> U
                </p>
                <div class="dashboard-level">
                    <span>Level <?= $lvl ?></span>
                    <div class="progress dashboard-progress"><div class="bar" style="width:<?= $xpPct ?>%"></div></div>
                    <span><?= nf($xpIn) ?> / <?= nf($xpNeed) ?> XP</span>
                </div>
            </div>
            <div class="dashboard-actions">
                <a class="btn btn-primary" href="<?= url('games.php') ?>"><?= icon('gamepad', 15) ?> Spielen</a>
                <a class="btn btn-ghost" href="<?= url('leaderboard.php') ?>"><?= icon('trophy', 15) ?> Rangliste</a>
            </div>
        </header>

        <section class="scoreline dashboard-scoreline" aria-label="Deine Statistiken">
            <div class="scoreline-item">
                <span class="scoreline-value"><?= nf($user['total_points']) ?></span>
                <span class="scoreline-label">Punkte gesamt</span>
            </div>
            <div class="scoreline-item">
                <span class="scoreline-value"><?= nf($user['games_played']) ?></span>
                <span class="scoreline-label">Partien</span>
            </div>
            <div class="scoreline-item">
                <span class="scoreline-value"><?= nf($user['wins']) ?></span>
                <span class="scoreline-label">Siege</span>
            </div>
            <div class="scoreline-item">
                <span class="scoreline-value"><?= nf($dailyStreak['current']) ?></span>
                <span class="scoreline-label">Tage Serie</span>
            </div>
        </section>

        <?= points_cap_card((int)$user['id']) ?>

        <?php if ($dailyItems): ?>
        <section class="card daily-card dashboard-daily">
            <div class="card-head">
                <div>
                    <h2>Tägliche Challenges</h2>
                    <p class="card-sub">Ein Versuch pro Tag, Wertung nach dem letzten Level.</p>
                </div>
                <div class="daily-meta">
                    <span class="daily-chip"><?= icon('flame', 13) ?> <strong><?= nf($dailyStreak['current']) ?></strong> Tage Serie</span>
                    <span class="daily-chip"><?= icon('clock', 13) ?> Endet in <strong data-countdown data-ends-in="<?= $dailyEndsIn ?>"><?= e(format_remaining((int)$dailyEndsIn)) ?></strong></span>
                </div>
            </div>
            <div class="daily-list">
                <?php foreach ($dailyItems as $d): ?>
                <div class="daily-item">
                    <span class="dash-game-mark" aria-hidden="true"><?= game_art((string)$d['cover_key']) ?></span>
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
                            <span class="badge badge-ach"><?= icon('lock', 11) ?> Premium<?= $d['unlock_price'] > 0 ? ' · ' . nf($d['unlock_price']) . ' Punkte' : '' ?></span>
                            <a class="btn btn-primary btn-sm" href="<?= e($d['url']) ?>?daily=1">Freischalten</a>
                        <?php elseif ($d['finished']): ?>
                            <span class="daily-score"><?= e($d['result_text'] ?? $d['score_text']) ?></span>
                            <a class="btn btn-ghost btn-sm" href="<?= url('daily.php?game=' . urlencode($d['key'])) ?>">Rangliste</a>
                        <?php elseif ($d['started']): ?>
                            <a class="btn btn-primary btn-sm" href="<?= e($d['url']) ?>?daily=1">Fortsetzen <?= icon('play', 12) ?></a>
                        <?php else: ?>
                            <a class="btn btn-primary btn-sm" href="<?= e($d['url']) ?>?daily=1">Spielen <?= icon('play', 12) ?></a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <a class="daily-more" href="<?= url('daily.php') ?>">Zur Tagesrangliste <?= icon('arrow-right', 13) ?></a>
        </section>
        <?php endif; ?>

        <div class="dashboard-grid">
            <div class="dashboard-main">
                <section class="card quest-card" id="quests">
                    <?php if ($questFlash): ?>
                    <div class="alert alert-success"><?= icon('check', 15) ?> Quest „<?= e($questFlash['title']) ?>“ abgeholt: +<?= nf($questFlash['points']) ?> Punkte, +<?= nf($questFlash['xp']) ?> XP<?php if (isset($questFlash['streak'])): ?> · Serie <?= nf($questFlash['streak']) ?> Tage<?php endif; ?>.</div>
                    <?php endif; ?>
                    <?php if ($questError): ?>
                    <div class="alert alert-danger"><?= e($questError) ?></div>
                    <?php endif; ?>
                    <div class="card-head">
                        <div>
                            <h2>Quests</h2>
                            <p class="card-sub">Dein Login-Geschenk plus zwei wechselnde Ziele am Tag, drei wechselnde Ziele in der Woche.</p>
                        </div>
                        <div class="quest-meta">
                            <span class="daily-chip"><?= icon('check', 12) ?> <strong><?= $quests['daily_done'] ?>/3</strong> heute</span>
                            <span class="daily-chip"><?= icon('calendar', 12) ?> <strong><?= $quests['weekly_done'] ?>/3</strong> diese Woche</span>
                        </div>
                    </div>

                    <?php foreach ([['Heute', $quests['daily'], $quests['day_ends_in']], ['Diese Woche', $quests['weekly'], $quests['week_ends_in']]] as [$questGroup, $questItems, $questEndsIn]): ?>
                    <h3 class="quest-group"><?= e($questGroup) ?> <span>· endet in <?= e(format_remaining((int)$questEndsIn)) ?></span></h3>
                    <?php foreach ($questItems as $q): ?>
                    <?php $isLoginGift = $q['key'] === 'd_login'; ?>
                    <div class="quest-item<?= $q['done'] ? ' is-done' : '' ?><?= $isLoginGift ? ' is-gift' : '' ?>">
                        <span class="quest-icon"><?= icon($isLoginGift ? 'flame' : 'target', 15) ?></span>
                        <div class="quest-info">
                            <strong><?= e($q['title']) ?></strong>
                            <span><?= e($q['desc']) ?></span>
                            <?php if ($isLoginGift): ?>
                                <div class="quest-gift-streak"><?= icon('flame', 12) ?> Serie <?= nf($q['login_streak']) ?> Tage</div>
                            <?php else: ?>
                                <div class="progress quest-bar"><div class="bar" style="width:<?= (int)$q['pct'] ?>%"></div></div>
                            <?php endif; ?>
                        </div>
                        <div class="quest-side">
                            <?php if ($isLoginGift): ?>
                                <?php if ($q['claimed']): ?>
                                    <span class="quest-done"><?= icon('check', 12) ?> Abgeholt · Serie <?= nf($q['login_streak']) ?></span>
                                <?php else: ?>
                                    <span class="quest-count">Heute Tag <?= nf($q['login_next_streak']) ?></span>
                                    <form method="post" action="<?= url('dashboard.php') ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="claim_quest">
                                        <input type="hidden" name="quest" value="<?= e($q['key']) ?>">
                                        <button type="submit" class="btn btn-primary btn-sm">Abholen</button>
                                    </form>
                                    <span class="quest-reward">+<?= nf($q['xp']) ?> XP · +<?= nf($q['points']) ?> P</span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="quest-count"><?= nf($q['progress']) ?> / <?= nf($q['target']) ?></span>
                                <?php if ($q['claimed']): ?>
                                    <span class="quest-done"><?= icon('check', 12) ?> Abgeholt</span>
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
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php endforeach; ?>
                </section>

                <?php $chessElo = chess_ratings_public((int)$user['id']); ?>
                <section class="card">
                    <div class="card-head">
                        <div>
                            <h2>Schach-Elo</h2>
                            <p class="card-sub">Bullet · Blitz · Schnellschach</p>
                        </div>
                        <a class="btn btn-ghost btn-sm" href="<?= url('games/chess/') ?>">Zum Schach <?= icon('arrow-right', 13) ?></a>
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
                </section>

                <div class="dashboard-split">
                    <section class="card">
                        <div class="card-head">
                            <h2>Persönliche Bestleistungen</h2>
                            <a class="card-link" href="<?= url('profile.php') ?>">Profil</a>
                        </div>
                        <?php if ($bests): ?>
                        <div class="table-scroll">
                        <table class="lb-table dash-table">
                            <tbody>
                            <?php foreach ($bests as $b): ?>
                                <tr>
                                    <td class="cell-mark"><span class="dash-game-mark" aria-hidden="true"><?= game_art((string)$b['cover_key']) ?></span></td>
                                    <td><a href="<?= game_url($b['key']) ?>"><strong><?= e($b['name']) ?></strong></a></td>
                                    <td class="text-muted cell-label"><?= e($b['label']) ?></td>
                                    <td class="cell-num"><strong><?= $b['value'] ?></strong></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        </div>
                        <?php else: ?>
                        <p class="text-muted mb-0">Noch keine Bestwerte – <a href="<?= url('games.php') ?>">starte deine erste Partie</a>.</p>
                        <?php endif; ?>
                    </section>

                    <section class="card">
                        <div class="card-head">
                            <h2>Zuletzt gespielt</h2>
                        </div>
                        <?php if ($recent): ?>
                        <div class="table-scroll">
                        <table class="lb-table dash-table">
                            <tbody>
                            <?php foreach ($recent as $r): ?>
                                <tr>
                                    <td class="cell-mark"><span class="dash-game-mark" aria-hidden="true"><?= game_art((string)$r['cover_key']) ?></span></td>
                                    <td><a href="<?= game_url($r['game_key']) ?>"><strong><?= e($r['name']) ?></strong></a>
                                        <br><span class="text-muted cell-label"><?= (int)$r['rounds'] ?> Partien</span></td>
                                    <td class="text-muted cell-time"><?= time_ago($r['last_played']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        </div>
                        <?php else: ?>
                        <p class="text-muted mb-0">Noch keine Partien gespielt.</p>
                        <?php endif; ?>
                    </section>
                </div>
            </div>

            <aside class="dashboard-rail">
                <section class="card">
                    <div class="card-head">
                        <h2>Dein Fortschritt</h2>
                    </div>
                    <div class="rail-level">
                        <div class="level-badge"><?= $lvl ?></div>
                        <div>
                            <strong>Level <?= $lvl ?></strong>
                            <span><?= nf((int)$user['total_xp']) ?> XP gesamt</span>
                        </div>
                    </div>
                    <div class="progress"><div class="bar" style="width:<?= $xpPct ?>%"></div></div>
                    <p class="rail-note">Noch <strong><?= nf($xpNeed - $xpIn) ?> XP</strong> bis Level <?= $lvl + 1 ?>.</p>
                </section>

                <?php if ($saves): ?>
                <section class="card">
                    <div class="card-head">
                        <h2>Spielstände</h2>
                    </div>
                    <?php foreach ($saves as $s): ?>
                    <div class="rail-save">
                        <span class="dash-game-mark" aria-hidden="true"><?= game_art((string)$s['game_key']) ?></span>
                        <div>
                            <strong><?= e($s['name']) ?></strong>
                            <span><?= time_ago($s['updated_at']) ?></span>
                        </div>
                        <a class="btn btn-secondary btn-sm" href="<?= game_url($s['game_key']) ?>">Fortsetzen</a>
                    </div>
                    <?php endforeach; ?>
                </section>
                <?php endif; ?>

                <section class="card">
                    <div class="card-head">
                        <h2>Letzte Erfolge</h2>
                        <a class="card-link" href="<?= url('profile.php') ?>#achievements">Alle</a>
                    </div>
                    <?php if ($recentAch): ?>
                    <div class="rail-achievements">
                        <?php foreach ($recentAch as $a): ?>
                        <div class="rail-ach">
                            <span class="rail-ach-icon"><?= icon('trophy', 15) ?></span>
                            <div>
                                <strong><?= e($a['name']) ?></strong>
                                <span><?= time_ago($a['unlocked_at']) ?></span>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <p class="text-muted mb-0">Noch keine Erfolge – <a href="<?= url('games.php') ?>">los geht's</a>.</p>
                    <?php endif; ?>
                </section>
            </aside>
        </div>
    </div>
</main>

<?php page_footer();
