<?php
require_once __DIR__ . '/includes/init.php';
require_login();

$user = current_user();
$gameKeys = array_keys(daily_games());
$requestedKey = trim((string)($_GET['game'] ?? ''));
$gameKey = $requestedKey !== '' ? $requestedKey : ($gameKeys[0] ?? '');
if ($requestedKey !== '' && !daily_config($requestedKey)) {
    // Ein Premium-Spiel ohne eigene Tages-Challenge (etwa 2048) führt zur
    // Spielseite, statt stillschweigend die erste Daily zu zeigen.
    $requestedGame = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$requestedKey]);
    if ($requestedGame && !empty($requestedGame['is_premium'])) {
        header('Location: ' . game_url($requestedKey));
        exit;
    }
    $gameKey = $gameKeys[0] ?? '';
}

$cfg       = daily_config($gameKey);
$date      = daily_today();
$dailyGame = $gameKey !== '' ? db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]) : null;
$premium   = $dailyGame !== null && !empty($dailyGame['is_premium']);
$unlocked  = !$premium || store_game_unlocked((int)$user['id'], $dailyGame);
$unlockPrice = $premium ? (int)($dailyGame['unlock_price'] ?? 0) : 0;
$challenge = $gameKey !== '' ? daily_challenge($gameKey) : null;
$attempt   = $gameKey !== '' ? daily_attempt((int)$user['id'], $gameKey, $date) : null;
if ($attempt) $attempt = daily_attempt_view($attempt);
$finished  = $attempt && $attempt['finished_at'] !== null;
$myRank    = $finished ? daily_rank($gameKey, $date, $attempt) : null;
$board     = $gameKey !== '' ? daily_leaderboard($gameKey, $date, 20) : [];
$streak    = daily_streak((int)$user['id']);
$endsIn    = daily_ends_in();
$levels    = $cfg ? (int)($cfg['levels'] ?? 0) : 0;
$label     = $cfg ? (string)($cfg['score_label'] ?? 'Wert') : 'Wert';
$note      = $cfg && !empty($cfg['note'])
    ? (string)$cfg['note']
    : ($levels > 0 ? $levels . ' Level für alle' : 'gleiches Spielfeld für alle');
$rule      = $cfg && !empty($cfg['rule'])
    ? (string)$cfg['rule']
    : ($levels > 0
        ? $levels . ' Level · schnellste Serverzeit gewinnt'
        : (($cfg['order'] ?? 'desc') === 'asc'
            ? 'gleiches Rätsel für alle · gewertet werden die wenigsten ' . $label
            : 'gleiches Spielfeld für alle · gewertet werden die meisten ' . $label));

page_header([
    'title' => 'Tägliche Challenge – ' . APP_NAME,
    'nav'   => 'daily',
    'js'    => ['assets/js/daily.js'],
]);
?>
<main>
  <div class="container section">
    <div class="section-head">
      <div>
        <h2>Tägliche Challenge</h2>
        <p class="sub">Ein Versuch pro Tag · <?= e($rule) ?> · ein abgebrochener Versuch verbraucht den Tag</p>
      </div>
      <a class="btn btn-ghost btn-sm" href="<?= url('games.php') ?>">🎮 Alle Spiele</a>
    </div>

    <div class="daily-stats">
      <div class="daily-stat">
        <span class="daily-stat-icon">🔥</span>
        <span class="daily-stat-value"><?= nf($streak['current']) ?></span>
        <span class="daily-stat-label">Tage Serie</span>
      </div>
      <div class="daily-stat">
        <span class="daily-stat-icon">🏅</span>
        <span class="daily-stat-value"><?= nf($streak['longest']) ?></span>
        <span class="daily-stat-label">Längste Serie</span>
      </div>
      <div class="daily-stat">
        <span class="daily-stat-icon">⏳</span>
        <span class="daily-stat-value" data-countdown data-ends-in="<?= $endsIn ?>"><?= e(format_remaining((int)$endsIn)) ?></span>
        <span class="daily-stat-label">Zeit bis Mitternacht</span>
      </div>
      <div class="daily-stat">
        <span class="daily-stat-icon">📅</span>
        <span class="daily-stat-value" style="font-size:1.05rem;"><?= date('d.m.Y', strtotime($date)) ?></span>
        <span class="daily-stat-label">Heutige Challenge</span>
      </div>
    </div>

    <?php if (count($gameKeys) > 1): ?>
    <div class="tabs">
      <?php foreach (daily_games() as $key => $g): ?>
      <a class="tab <?= $key === $gameKey ? 'active' : '' ?>" href="<?= url('daily.php?game=' . urlencode($key)) ?>"><?= game_icon($key) ?> <?= e($g['label']) ?></a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (!$challenge || !$cfg): ?>
      <div class="card center text-muted">Die heutige Challenge konnte nicht geladen werden.</div>
    <?php else: ?>
    <?php if ($unlocked && ($_GET['unlocked'] ?? '') === '1'): ?>
      <div class="alert alert-success">✔ Freischaltung erfolgreich – du kannst jetzt an der Tages-Challenge teilnehmen.</div>
    <?php endif; ?>
    <?php if (!$unlocked): ?>
      <div class="alert alert-info">
        🔒 <strong>Premium-Spiel:</strong> Diese Tages-Challenge ist für alle sichtbar,
        aber nur mit freigeschaltetem Spiel startbar.
        <a href="<?= game_url($gameKey) ?>?daily=1">Jetzt freischalten</a>
      </div>
    <?php endif; ?>
    <div class="card daily-card mb-3">
      <div class="daily-head">
        <div>
          <h3><?= game_icon($gameKey) ?> <?= e($cfg['label']) ?><?php if (!$unlocked): ?> <span class="badge badge-ach">🔒 Premium</span><?php endif; ?></h3>
          <p>
            Schwierigkeit <span class="badge badge-<?= e($challenge['difficulty']) ?>"><?= e(difficulty_label($challenge['difficulty'])) ?></span>
            · <?= e($note) ?>
            · <?= $levels > 0 ? 'Wertung automatisch nach dem letzten Level' : 'Wertung am Rundenende' ?>
          </p>
        </div>
        <div class="daily-result">
          <?php if ($finished): ?>
            <span class="badge badge-level"><?= $myRank ? (!empty($attempt['view_closed']) ? 'Gewertet · ' : '') . 'Rang #' . nf($myRank) : 'Gewertet' ?></span>
            <strong><?= daily_value($gameKey, (int)$attempt['score_value']) ?> <?= e($cfg['score_label']) ?></strong>
            <span class="text-muted">· <?= nf($attempt['points']) ?> Punkte</span>
            <?php if (!empty($attempt['assisted'])): ?>
            <span class="badge badge-medium" title="Mit gekauften Tipps gespielt">Tipp-Hilfe</span>
            <?php endif; ?>
          <?php endif; ?>
          <?php if (!$unlocked): ?>
            <span class="badge badge-ach">🔒 Premium<?= $unlockPrice > 0 ? ' · ' . nf($unlockPrice) . ' 💠' : '' ?></span>
            <a class="btn btn-primary btn-sm" href="<?= game_url($gameKey) ?>?daily=1">Freischalten</a>
          <?php elseif (!$finished && $attempt): ?>
            <span class="badge badge-medium">Versuch läuft</span>
            <a class="btn btn-primary btn-sm" href="<?= game_url($gameKey) ?>?daily=1">Fortsetzen ▶</a>
          <?php elseif (!$finished): ?>
            <span class="badge badge-easy">Noch offen</span>
            <a class="btn btn-primary btn-sm" href="<?= game_url($gameKey) ?>?daily=1">Jetzt spielen ▶</a>
          <?php endif; ?>
        </div>
      </div>

      <?php if (!$finished): ?>
      <p class="text-muted" style="font-size:.88rem; margin:0;">
        <?php if (!$unlocked): ?>
          Schalte das Spiel frei, um an dieser Tages-Challenge teilzunehmen. Die Rangliste bleibt für alle sichtbar.
        <?php else: ?>
          <?= $attempt
              ? 'Dein heutiger Versuch ist gestartet – setze ihn über deinen Spielstand fort. Ein Neustart ist nicht möglich.'
              : 'Der Versuch startet mit dem ersten Level und zählt bis Mitternacht. Punkte gibt es nach der serverseitigen Prüfung inklusive Tagesbonus.' ?>
        <?php endif; ?>
      </p>
      <?php endif; ?>
    </div>

    <div class="card" style="padding:0; overflow:hidden;">
      <div class="table-scroll">
        <table class="lb-table lb-board">
          <thead>
            <tr><th>Rang</th><th>Spieler</th><th><?= e($cfg['score_label']) ?></th><th>Punkte</th><th>Serie</th><th>Zeit</th></tr>
          </thead>
          <tbody>
            <?php if (!$board): ?>
            <tr><td colspan="6" class="center text-muted" style="padding:26px;">Noch niemand heute gewertet – sei der Erste!</td></tr>
            <?php else: ?>
              <?php foreach ($board as $i => $r): $pos = $i + 1; $isMe = (int)$r['user_id'] === (int)$user['id']; ?>
              <tr class="<?= $isMe ? 'me-row' : ($pos <= 3 ? 'podium-row podium-' . $pos : '') ?>">
                <td class="rank-cell rank-<?= $pos <= 3 ? $pos : '' ?>"><?= ['🥇', '🥈', '🥉'][$pos - 1] ?? '#' . $pos ?></td>
                <td>
                  <div class="lb-user">
                    <?= avatar_html(['username' => $r['username'], 'avatar' => $r['avatar']], 36) ?>
                    <span>
                      <a class="name" href="<?= url('profile.php?u=' . urlencode($r['username'])) ?>"><?= e($r['username']) ?></a>
                      <?= $isMe ? ' <span class="badge badge-level">Du</span>' : '' ?>
                    </span>
                  </div>
                </td>
                <td><strong style="color:var(--accent-2)"><?= daily_value($gameKey, (int)$r['score_value']) ?></strong></td>
                <td><?= nf($r['points']) ?></td>
                <td title="Längste Serie">🔥 <?= nf($r['longest_streak']) ?></td>
                <td class="text-muted"><?= date('H:i', strtotime($r['finished_at'])) ?></td>
              </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
      <?php if ($gameKey === 'sudoku'): ?>
      <p class="text-muted" style="padding:10px 14px; margin:0; font-size:.82rem;">
        Läufe mit gekauften Tipps sind als assisted markiert und nicht in der Tagesrangliste.
      </p>
      <?php endif; ?>
    </div>

    <?php if ($finished && $myRank > count($board)): ?>
    <div class="card mt-2 flex items-center gap-2 flex-wrap">
      <strong>📍 Deine Position: #<?= nf($myRank) ?></strong>
      <span class="text-muted">mit <?= daily_value($gameKey, (int)$attempt['score_value']) ?> <?= e($cfg['score_label']) ?> und <?= nf($attempt['points']) ?> Punkten</span>
    </div>
    <?php endif; ?>
    <?php endif; ?>
  </div>
</main>
<?php page_footer(); ?>
