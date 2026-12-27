<?php
require_once __DIR__ . '/includes/init.php';
require_login();

$user = current_user();
$gameKeys = array_keys(daily_games());
$requestedKey = trim((string)($_GET['game'] ?? ''));
$gameKey = $requestedKey !== '' ? $requestedKey : ($gameKeys[0] ?? '');
if ($requestedKey !== '' && !daily_config($requestedKey)) {
    // Ein bestehendes Spiel ohne eigene Tages-Challenge (etwa 2048 oder das
    // entfernte Sudoku) führt zur Spielseite, statt stillschweigend die erste
    // Daily unter der falschen Adresse zu zeigen.
    $requestedGame = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$requestedKey]);
    if ($requestedGame) {
        header('Location: ' . game_url($requestedKey));
        exit;
    }
    $gameKey = $gameKeys[0] ?? '';
}

$cfg       = daily_config($gameKey);
$date      = daily_today();
// Saison-Looks nachtragen, bevor Serie und Hinweise angezeigt werden.
$seasonUnlocks = game_season_sync((int)$user['id']);
$dailyGame = $gameKey !== '' ? db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]) : null;
$premium   = $dailyGame !== null && !empty($dailyGame['is_premium']);
$unlocked  = !$premium || store_game_unlocked((int)$user['id'], $dailyGame);
$unlockPrice = $premium ? (int)($dailyGame['unlock_price'] ?? 0) : 0;
$unlockItem = $premium && $dailyGame ? store_game_item($dailyGame, false) : null;
$userLevel = store_user_level_by_id((int)$user['id']);
$userBalance = user_points_balance((int)$user['id']);
$requiredLevel = $unlockItem
    ? (int)($unlockItem['min_level'] ?? 1)
    : ($dailyGame ? (int)($dailyGame['unlock_min_level'] ?? 1) : 1);
$displayPrice = $unlockItem ? (int)$unlockItem['price'] : $unlockPrice;
$levelMissing = max(0, $requiredLevel - $userLevel);
$pointsMissing = max(0, $displayPrice - $userBalance);
$canBuyDaily = $unlockItem !== null
    && ($unlockItem['is_active'] ?? true)
    && $levelMissing === 0
    && $pointsMissing === 0;

// Direktkauf aus der Tages-Challenge. Der Kauf läuft über dieselbe
// serverseitige Prüfung wie der Shop; Preis, Level und Guthaben werden hier
// nur vorab angezeigt, damit niemand in eine deaktivierte Paywall läuft.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'buy_daily') {
    if (!csrf_valid()) {
        $_SESSION['daily_flash'] = [
            'type' => 'error',
            'message' => 'Deine Sitzung ist abgelaufen. Bitte lade die Daily neu und versuche es erneut.',
        ];
        redirect('daily.php?game=' . rawurlencode($gameKey));
    }

    $postedGame = trim((string)($_POST['game'] ?? ''));
    if ($postedGame !== $gameKey || $dailyGame === null || !$premium || $unlockItem === null) {
        $_SESSION['daily_flash'] = [
            'type' => 'error',
            'message' => 'Diese Tages-Challenge kann derzeit nicht freigeschaltet werden.',
        ];
        redirect('daily.php?game=' . rawurlencode($gameKey));
    }

    if ($unlocked) {
        $_SESSION['daily_flash'] = [
            'type' => 'success',
            'message' => 'Das Spiel ist bereits freigeschaltet.',
        ];
        redirect('daily.php?game=' . rawurlencode($gameKey) . '&unlocked=1');
    }

    $result = store_buy_entitlement($user, (string)$unlockItem['key']);
    if (!empty($result['ok'])) {
        $_SESSION['daily_flash'] = [
            'type' => 'success',
            'message' => (string)($result['message'] ?? 'Freischaltung erfolgreich.'),
        ];
        redirect('daily.php?game=' . rawurlencode($gameKey) . '&unlocked=1');
    }

    $_SESSION['daily_flash'] = [
        'type' => 'error',
        'message' => (string)($result['error'] ?? 'Freischaltung fehlgeschlagen.'),
    ];
    redirect('daily.php?game=' . rawurlencode($gameKey));
}

$challenge = $gameKey !== '' ? daily_challenge($gameKey) : null;
$attempt   = $gameKey !== '' ? daily_attempt((int)$user['id'], $gameKey, $date) : null;
if ($attempt) $attempt = daily_attempt_view($attempt);
$finished  = $attempt && $attempt['finished_at'] !== null;
$myRank    = $finished ? daily_rank($gameKey, $date, $attempt) : null;
$board     = $gameKey !== '' ? daily_leaderboard($gameKey, $date, 20) : [];
$miniShowcases = $board ? mini_showcase_for_users(array_column($board, 'user_id'), (int)$user['id']) : [];
if ($board) store_attach_name_cosmetics($board, 'user_id');
$isResultGame = daily_is_result_game($gameKey);
$myResult = $isResultGame && $finished ? daily_result($attempt) : null;
$streak    = daily_streak((int)$user['id']);
$endsIn    = daily_ends_in();
$dailyNotice = '';
$dailyError = '';
if (!empty($_SESSION['daily_flash'])) {
    $flash = $_SESSION['daily_flash'];
    unset($_SESSION['daily_flash']);
    if (($flash['type'] ?? '') === 'success') $dailyNotice = (string)($flash['message'] ?? '');
    else $dailyError = (string)($flash['message'] ?? '');
}
if ($dailyNotice === '' && $dailyError === '' && $unlocked && ($_GET['unlocked'] ?? '') === '1') {
    $dailyNotice = $finished
        ? 'Freischaltung erfolgreich – die Tages-Challenge ist für heute bereits gewertet.'
        : 'Freischaltung erfolgreich – du kannst jetzt an der Tages-Challenge teilnehmen.';
}
if ($dailyNotice === '' && $dailyError === '' && $seasonUnlocks) {
    $dailyNotice = game_season_unlock_message($seasonUnlocks);
}

// Saison-Streifen: laufende Saison mit Fortschritt oder nächste Saison mit Start.
$seasonCurrent = game_season_current($date);
$seasonNext = game_season_next($date);
$seasonOwned = store_owned((int)$user['id']);
$seasonView = null;
if ($seasonCurrent !== null) {
    $seasonDef = $seasonCurrent['season'];
    $seasonWindow = $seasonCurrent['window'];
    $seasonItemKeys = (array)$seasonDef['items'];
    $seasonOwnedCount = 0;
    foreach ($seasonItemKeys as $seasonLookKey) {
        if (isset($seasonOwned[(string)$seasonLookKey])) $seasonOwnedCount++;
    }
    $seasonView = [
        'current'     => true,
        'season'      => $seasonDef,
        'window'      => $seasonWindow,
        'progress'    => game_season_progress_for_window((int)$user['id'], $seasonWindow, $date),
        'owned'       => $seasonOwnedCount >= count($seasonItemKeys),
        'item_count'  => count($seasonItemKeys),
    ];
} elseif ($seasonNext !== null) {
    $seasonView = [
        'current'     => false,
        'season'      => $seasonNext['season'],
        'window'      => $seasonNext['window'],
        'progress'    => null,
        'owned'       => false,
        'item_count'  => count((array)$seasonNext['season']['items']),
    ];
}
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
    <div class="page-head">
      <div>
        <h1>Tägliche Challenge</h1>
        <p class="page-lede">Ein Versuch pro Tag · <?= e($rule) ?> · ein abgebrochener Versuch verbraucht den Tag.</p>
      </div>
      <div class="page-actions">
        <a class="btn btn-ghost" href="<?= url('games.php') ?>"><?= icon('gamepad', 15) ?> Alle Spiele</a>
      </div>
    </div>

    <section class="scoreline">
      <div class="scoreline-item">
        <span class="scoreline-value"><?= nf($streak['current']) ?></span>
        <span class="scoreline-label">Tage Serie</span>
      </div>
      <div class="scoreline-item">
        <span class="scoreline-value"><?= nf($streak['longest']) ?></span>
        <span class="scoreline-label">Längste Serie</span>
      </div>
      <div class="scoreline-item">
        <span class="scoreline-value" data-countdown data-ends-in="<?= $endsIn ?>"><?= e(format_remaining((int)$endsIn)) ?></span>
        <span class="scoreline-label">Zeit bis Mitternacht</span>
      </div>
      <div class="scoreline-item">
        <span class="scoreline-value" style="font-size:1.15rem;"><?= date('d.m.Y', strtotime($date)) ?></span>
        <span class="scoreline-label">Heutige Challenge</span>
      </div>
    </section>

    <?php if ($seasonView !== null): $sv = $seasonView; $svSeason = $sv['season']; ?>
    <section class="season-strip<?= $sv['current'] ? ' is-current' : ' is-next' ?>" id="daily-season" aria-labelledby="daily-season-title">
      <span class="season-strip-icon" aria-hidden="true"><?= e((string)$svSeason['icon']) ?></span>
      <div class="season-strip-main">
        <div class="season-strip-head">
          <h2 id="daily-season-title"><?= e((string)$svSeason['name']) ?>
            <span class="season-strip-period"><?= $sv['current'] ? e((string)$svSeason['period']) : 'Startet am ' . e(game_season_date_label((string)$sv['window']['start'])) ?></span>
          </h2>
          <?php if ($sv['current'] && $sv['owned']): ?>
          <span class="badge badge-ach"><?= icon('check', 10) ?> Set freigeschaltet</span>
          <?php elseif ($sv['current']): ?>
          <span class="badge badge-level"><?= icon('bolt', 10) ?> Saison läuft</span>
          <?php else: ?>
          <span class="badge badge-cat"><?= icon('clock', 10) ?> <?= e((string)$svSeason['period']) ?></span>
          <?php endif; ?>
        </div>
        <?php if ($sv['current'] && $sv['progress'] !== null): $sp = $sv['progress']; ?>
        <div class="season-strip-progress">
          <div class="season-progress-row">
            <span class="season-progress-label">Tages-Serie</span>
            <span class="season-progress-value<?= $sp['streak']['done'] ? ' is-done' : '' ?>"><?= nf((int)$sp['streak']['value']) ?> / <?= nf((int)$sp['streak']['target']) ?> Tage</span>
          </div>
          <div class="season-bar" role="img" aria-label="Tages-Serie: <?= (int)$sp['streak']['value'] ?> von <?= (int)$sp['streak']['target'] ?> Tagen">
            <span style="width: <?= (int)round(100 * (int)$sp['streak']['value'] / max(1, (int)$sp['streak']['target'])) ?>%;"></span>
          </div>
          <ul class="season-actions season-strip-actions">
            <?php foreach ($sp['actions'] as $seasonAction): ?>
            <li class="<?= $seasonAction['done'] ? 'is-done' : '' ?>">
              <span class="season-action-label"><?= e((string)$seasonAction['label']) ?></span>
              <span class="season-action-value"><?= nf((int)$seasonAction['value']) ?>/<?= nf((int)$seasonAction['target']) ?><?= $seasonAction['done'] ? ' ' . icon('check', 11) : '' ?></span>
            </li>
            <?php endforeach; ?>
          </ul>
          <p class="season-strip-note">
            <?= $sv['owned']
                ? 'Das Set ist dauerhaft freigeschaltet und liegt im Shop unter Spiel-Looks.'
                : 'Verdiene alle ' . nf((int)$sv['item_count']) . ' Saison-Looks über ' . (int)$svSeason['streak_days'] . ' Tage Tages-Serie in Folge oder alle drei Aktionen.' ?>
          </p>
        </div>
        <?php else: ?>
        <p class="season-strip-note">Ab dem <strong><?= e(game_season_date_label((string)$sv['window']['start'])) ?></strong>: <?= (int)$svSeason['streak_days'] ?> Tage Tages-Serie in Folge oder alle drei Saison-Aktionen (<?= e(game_season_actions_text($svSeason)) ?>) erfüllen und <?= nf((int)$sv['item_count']) ?> Looks dauerhaft sichern.</p>
        <?php endif; ?>
      </div>
      <a class="btn btn-secondary btn-sm season-strip-link" href="<?= e(url('shop.php?tab=looks') . '#shop-seasons') ?>">Saison-Sets <?= icon('arrow-right', 12) ?></a>
    </section>
    <?php endif; ?>

    <?php if (count($gameKeys) > 1): ?>
    <nav class="tabs" aria-label="Tages-Challenges">
      <?php foreach (daily_games() as $key => $g): ?>
      <a class="tab <?= $key === $gameKey ? 'active' : '' ?>" href="<?= url('daily.php?game=' . urlencode($key)) ?>" <?= $key === $gameKey ? 'aria-current="page"' : '' ?>><?= icon('target', 13) ?> <?= e($g['label']) ?></a>
      <?php endforeach; ?>
    </nav>
    <?php endif; ?>

    <?php if (!$challenge || !$cfg): ?>
      <div class="card center text-muted">Die heutige Challenge konnte nicht geladen werden.</div>
    <?php else: ?>
    <?php if ($dailyNotice): ?>
      <div class="alert alert-success daily-unlock-success">
        <span><?= icon('check', 15) ?> <?= e($dailyNotice) ?></span>
        <?php if ($unlocked && !$finished): ?>
          <a class="btn btn-primary btn-sm" href="<?= game_url($gameKey) ?>?daily=1"><?= $attempt ? 'Fortsetzen ' . icon('play', 12) : 'Jetzt spielen ' . icon('play', 12) ?></a>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php if ($dailyError): ?>
      <div class="alert alert-error"><?= icon('alert', 15) ?> <?= e($dailyError) ?></div>
    <?php endif; ?>
    <?php if (!$unlocked): ?>
      <div class="alert alert-info">
        <?= icon('lock', 15) ?> <strong>Premium-Spiel:</strong> Diese Tages-Challenge ist für alle sichtbar,
        aber nur mit freigeschaltetem Spiel startbar.
        <a href="#daily-unlock">Preis &amp; Freischaltung</a>
      </div>
    <?php endif; ?>
    <div class="card daily-card mb-3">
      <div class="daily-head">
        <div>
          <h2><?= e($cfg['label']) ?><?php if (!$unlocked): ?> <span class="badge badge-ach"><?= icon('lock', 11) ?> Premium</span><?php endif; ?></h2>
          <p>
            Schwierigkeit <span class="badge badge-<?= e($challenge['difficulty']) ?>"><?= e(difficulty_label($challenge['difficulty'])) ?></span>
            · <?= e($note) ?>
            · <?= $levels > 0 ? 'Wertung automatisch nach dem letzten Level' : 'Wertung am Rundenende' ?>
          </p>
        </div>
        <div class="daily-result">
          <?php if ($finished): ?>
            <span class="badge badge-level"><?= $myRank ? (!empty($attempt['view_closed']) ? 'Gewertet · ' : '') . 'Rang #' . nf($myRank) : 'Gewertet' ?></span>
            <?php if ($isResultGame && $myResult): ?>
            <strong><?= e($myResult['label']) ?><?= $myResult['won'] ? ' · ' . e(daily_result_time($myResult)) : '' ?></strong>
            <?php else: ?>
            <strong><?= daily_value($gameKey, (int)$attempt['score_value']) ?> <?= e($cfg['score_label']) ?></strong>
            <span class="text-muted">· <?= nf($attempt['points']) ?> Punkte</span>
            <?php endif; ?>
            <?php if (!empty($attempt['assisted'])): ?>
            <span class="badge badge-medium" title="Mit gekauften Tipps gespielt">Tipp-Hilfe</span>
            <?php endif; ?>
          <?php endif; ?>
          <?php if (!$unlocked): ?>
            <span class="badge badge-ach"><?= icon('lock', 11) ?> Premium<?= $unlockPrice > 0 ? ' · ' . nf($unlockPrice) . ' Punkte' : '' ?></span>
            <a class="btn btn-primary btn-sm" href="#daily-unlock">Freischalten</a>
          <?php elseif (!$finished && $attempt): ?>
            <span class="badge badge-medium">Versuch läuft</span>
            <a class="btn btn-primary btn-sm" href="<?= game_url($gameKey) ?>?daily=1">Fortsetzen <?= icon('play', 12) ?></a>
          <?php elseif (!$finished): ?>
            <span class="badge badge-easy">Noch offen</span>
            <a class="btn btn-primary btn-sm" href="<?= game_url($gameKey) ?>?daily=1">Jetzt spielen <?= icon('play', 12) ?></a>
          <?php endif; ?>
        </div>
      </div>

      <?php if (!$unlocked): ?>
      <div class="daily-unlock" id="daily-unlock">
        <div class="daily-unlock-head">
          <h3>Tages-Challenge freischalten</h3>
          <span class="badge badge-ach">Premium</span>
        </div>
        <div class="daily-unlock-stats">
          <div class="daily-unlock-stat">
            <span>Preis</span>
            <strong><?= $unlockItem ? nf($displayPrice) . ' P' : '–' ?></strong>
            <small>einmalig, dauerhaft</small>
          </div>
          <div class="daily-unlock-stat">
            <span>Mindestlevel</span>
            <strong><?= nf($requiredLevel) ?></strong>
            <small>Dein Level: <?= nf($userLevel) ?></small>
          </div>
          <div class="daily-unlock-stat">
            <span>Dein Guthaben</span>
            <strong><?= nf($userBalance) ?> Punkte</strong>
            <small><?= $unlockItem === null ? 'Derzeit nicht im Verkauf' : ($pointsMissing > 0 ? 'Es fehlen ' . nf($pointsMissing) . ' Punkte' : 'Reicht für die Freischaltung') ?></small>
          </div>
        </div>
        <?php if (!$unlockItem): ?>
          <p class="daily-unlock-note is-blocked">Dieses Premium-Spiel ist derzeit nicht im Shop verfügbar.</p>
          <button class="btn btn-primary" type="button" disabled>Derzeit nicht verfügbar</button>
        <?php elseif ($levelMissing > 0): ?>
          <p class="daily-unlock-note is-blocked">
            <?= icon('lock', 13) ?> Du brauchst <strong>Level <?= nf($requiredLevel) ?></strong>.
            Dir <?= $levelMissing === 1 ? 'fehlt' : 'fehlen' ?> noch <strong><?= nf($levelMissing) ?> Level</strong>.
            <a href="<?= url('games.php') ?>">Level sammeln</a>
          </p>
          <button class="btn btn-primary" type="button" disabled>Ab Level <?= nf($requiredLevel) ?> freischalten</button>
        <?php elseif ($pointsMissing > 0): ?>
          <p class="daily-unlock-note is-blocked">
            Dir <?= $pointsMissing === 1 ? 'fehlt' : 'fehlen' ?> noch <strong><?= nf($pointsMissing) ?> <?= $pointsMissing === 1 ? 'Punkt' : 'Punkte' ?></strong> für die Freischaltung.
            <a href="<?= url('games.php') ?>">Punkte sammeln</a>
          </p>
          <button class="btn btn-primary" type="button" disabled>Noch <?= nf($pointsMissing) ?> Punkte nötig</button>
        <?php elseif (!$canBuyDaily): ?>
          <p class="daily-unlock-note is-blocked">Dieses Premium-Spiel ist derzeit nicht im Shop verfügbar.</p>
          <button class="btn btn-primary" type="button" disabled>Derzeit nicht verfügbar</button>
        <?php else: ?>
          <p class="daily-unlock-note is-ready">Einmalig kaufen, dauerhaft spielen. Die Freischaltung gilt sofort für die heutige Tages-Challenge.</p>
          <form method="post" action="<?= url('daily.php?game=' . urlencode($gameKey)) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="buy_daily">
            <input type="hidden" name="game" value="<?= e($gameKey) ?>">
            <input type="hidden" name="item" value="<?= e((string)$unlockItem['key']) ?>">
            <button class="btn btn-primary" type="submit">Für <?= nf($displayPrice) ?> Punkte freischalten</button>
          </form>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php if (!$finished): ?>
      <p class="text-muted" style="font-size:.88rem; margin:0;">
        <?php if (!$unlocked): ?>
          Schalte das Spiel frei, um an dieser Tages-Challenge teilzunehmen. Die Rangliste bleibt für alle sichtbar.
        <?php else: ?>
          <?= $attempt
              ? 'Dein heutiger Versuch ist gestartet – setze ihn über deinen Spielstand fort. Ein Neustart ist nicht möglich.'
              : ($isResultGame
                  ? ($gameKey === 'pong'
                      ? 'Der Versuch startet mit dem ersten Aufschlag und zählt bis Mitternacht. Gewertet wird das Ergebnis: Sieg oder Niederlage – bei einem Sieg zählt die benötigte Zeit.'
                      : 'Der Versuch startet mit dem ersten Zug und zählt bis Mitternacht. Gewertet wird das Ergebnis: Sieg, Remis oder Niederlage – bei einem Sieg zählt die benötigte Zeit.')
                  : 'Der Versuch startet mit dem ersten Level und zählt bis Mitternacht. Punkte gibt es nach der serverseitigen Prüfung inklusive Tagesbonus.') ?>
        <?php endif; ?>
      </p>
      <?php endif; ?>
    </div>

    <div class="card" style="padding:0; overflow:hidden;">
      <div class="table-scroll">
        <table class="lb-table lb-board">
          <thead>
            <?php if ($isResultGame): ?>
            <tr><th>Rang</th><th>Spieler</th><th>Ergebnis</th><th>Zeit</th><th>Serie</th></tr>
            <?php else: ?>
            <tr><th>Rang</th><th>Spieler</th><th><?= e($cfg['score_label']) ?></th><th>Punkte</th><th>Serie</th><th>Uhrzeit</th></tr>
            <?php endif; ?>
          </thead>
          <tbody>
            <?php if (!$board): ?>
            <tr><td colspan="<?= $isResultGame ? 5 : 6 ?>" class="center text-muted" style="padding:26px;">Noch niemand heute gewertet – sei der Erste!</td></tr>
            <?php else: ?>
              <?php foreach ($board as $i => $r): $pos = $i + 1; $isMe = (int)$r['user_id'] === (int)$user['id']; ?>
              <?php $rowResult = $isResultGame ? daily_result($r) : null; ?>
              <tr class="<?= $isMe ? 'me-row' : ($pos <= 3 ? 'podium-row podium-' . $pos : '') ?>">
                <td class="rank-cell rank-<?= $pos <= 3 ? $pos : '' ?>"><span>#<?= $pos ?></span></td>
                <td>
                  <div class="lb-user">
                    <?= avatar_html(['username' => $r['username'], 'avatar' => $r['avatar']], 36) ?>
                    <span class="lb-user-main">
                      <a class="name" href="<?= url('profile.php?u=' . urlencode($r['username'])) ?>"><?= store_user_name_html($r) ?></a>
                      <?= store_user_title_html($r) ?>
                      <?= mini_showcase_html($miniShowcases[(int)$r['user_id']] ?? [], (string)$r['username']) ?>
                      <?= $isMe ? ' <span class="badge badge-level">Du</span>' : '' ?>
                    </span>
                  </div>
                </td>
                <?php if ($isResultGame && $rowResult): ?>
                <td><strong><?= e($rowResult['label']) ?></strong></td>
                <td class="text-muted"><?= e(daily_result_time($rowResult)) ?></td>
                <td title="Längste Serie"><?= nf($r['longest_streak']) ?></td>
                <?php else: ?>
                <td><strong class="is-score"><?= daily_value($gameKey, (int)$r['score_value']) ?></strong></td>
                <td><?= nf($r['points']) ?></td>
                <td title="Längste Serie"><?= nf($r['longest_streak']) ?></td>
                <td class="text-muted"><?= date('H:i', strtotime($r['finished_at'])) ?></td>
                <?php endif; ?>
              </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php if ($finished && $myRank > count($board)): ?>
    <div class="lb-own">
      <span class="lb-own-rank">#<?= nf($myRank) ?></span>
      <div>
        <strong>Deine Position</strong>
        <span>
          <?php if ($isResultGame && $myResult): ?>
          mit <?= e($myResult['label']) ?><?= $myResult['won'] ? ' in ' . e(daily_result_time($myResult)) : '' ?>
          <?php else: ?>
          mit <?= daily_value($gameKey, (int)$attempt['score_value']) ?> <?= e($cfg['score_label']) ?> und <?= nf($attempt['points']) ?> Punkten
          <?php endif; ?>
        </span>
      </div>
    </div>
    <?php endif; ?>
    <?php endif; ?>
  </div>
</main>
<?php page_footer(); ?>
