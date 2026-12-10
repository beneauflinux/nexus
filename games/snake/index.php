<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'snake';
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

$snakeUser = current_user();
$snakeBossOwned = $snakeUser && store_boss_unlocked((int)$snakeUser['id'], $game);
$snakeBossTarget = (int)(snake_config('boss')['boss_target'] ?? 0);
$snakeBossElite = (int)(snake_config('boss')['boss_elite'] ?? 0);
$snakeBests = $snakeUser
    ? snake_personal_bests((int)$snakeUser['id'])
    : ['easy' => 0, 'medium' => 0, 'hard' => 0, 'boss' => 0];

page_header([
    'title' => $game['name'] . ' – Nexus Arcade',
    'css'   => ['games/snake/style.css'],
    'js'    => ['assets/js/daily.js', 'games/snake/game.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-snake" id="snake-root"
       data-game-key="<?= e($gameKey) ?>"
       data-bests="<?= e(json_encode($snakeBests, JSON_UNESCAPED_UNICODE)) ?>"
       data-boss-target="<?= $snakeBossTarget ?>"
       data-boss-elite="<?= $snakeBossElite ?>">

    <?php if (!current_user()): ?>
    <div class="guest-banner"><?= icon("user", 14) ?> <strong>Gastmodus:</strong>
      <span class="gb-long">Punkte und Bestwerte werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</span>
      <span class="gb-short"><a href="<?= url('register.php') ?>">Registrieren</a> für Punkte.</span>
    </div>
    <?php endif; ?>

    <div class="daily-banner" id="snake-daily-banner" hidden>
      <div class="daily-banner-main">
        <span class="daily-banner-icon"><?= icon('calendar', 18) ?></span>
        <div>
          <strong>Tages-Challenge</strong>
          <span class="daily-banner-sub">Heute für alle dieselbe Schlange · ein Versuch pro Tag</span>
        </div>
      </div>
      <div class="daily-banner-meta">
        <span><?= icon('flame', 13) ?> <strong id="snake-daily-streak">0</strong> Tage Serie</span>
        <span>Neuer Tag in <strong id="snake-daily-countdown" data-countdown data-ends-in="0">–</strong></span>
      </div>
    </div>

    <div class="game-topbar">
      <div>
        <h1><span class="game-title-art" aria-hidden="true"><?= game_art("snake") ?></span> <?= e($game['name']) ?></h1>
        <p class="snake-sub">Führe die Schlange zum Futter. Jeder Bissen macht sie länger – weiche Wand, Körper und im Boss den Hindernissen aus.</p>
      </div>
      <div class="hud">
        <div class="hud-item"><span class="hud-label">Futter</span><span class="hud-value" id="snake-score">0</span></div>
        <div class="hud-item"><span class="hud-label">Länge</span><span class="hud-value" id="snake-length">3</span></div>
        <div class="hud-item"><span class="hud-label" id="snake-best-label">Bestwert · Mittel</span><span class="hud-value" id="snake-best"><?= (int)($snakeBests['medium'] ?? 0) ?></span></div>
      </div>
    </div>

    <div class="snake-toolbar">
      <button type="button" class="btn btn-primary btn-sm" id="snake-start"><?= icon("play", 12) ?> Start</button>
      <div class="snake-diff" id="snake-diff" role="group" aria-label="Schwierigkeit">
        <button type="button" class="diff-btn" data-diff="easy">Leicht</button>
        <button type="button" class="diff-btn active" data-diff="medium" aria-pressed="true">Mittel</button>
        <button type="button" class="diff-btn" data-diff="hard">Schwer</button>
        <?php if (!empty($game['boss_enabled']) || $snakeBossOwned): ?>
          <?php if ($snakeBossOwned): ?>
          <button type="button" class="diff-btn" data-diff="boss">Boss</button>
          <?php else: ?>
          <a class="diff-btn" href="<?= url('shop.php?tab=boss') ?>" title="Boss-Modus im Shop freischalten"><?= icon("lock", 11) ?> Boss</a>
          <?php endif; ?>
        <?php endif; ?>
      </div>
      <button type="button" class="btn btn-ghost btn-sm" id="snake-pause" disabled>Pause</button>
      <span class="snake-hint">Pfeiltasten, WASD, Wischen oder die Tasten unter dem Feld.</span>
      <span class="snake-hint snake-boss-goal" id="snake-boss-goal" hidden>Boss-Ziel: <strong id="snake-boss-target"><?= $snakeBossTarget ?></strong> Futter · Meister ab <strong id="snake-boss-elite"><?= $snakeBossElite ?></strong></span>
    </div>

    <div class="snake-stage">
      <canvas id="snake-canvas" class="snake-canvas" width="360" height="520"
              aria-label="Snake: Spielfeld mit Schlange und Futter. Pfeiltasten, Wischen oder die Richtungstasten steuern die Schlange."></canvas>
    </div>

    <div class="snake-boss" id="snake-boss" hidden>
      <div class="snake-boss-head">
        <span>Boss-Fortschritt</span>
        <strong><span id="snake-boss-count">0</span> / <span id="snake-boss-goal-value"><?= $snakeBossTarget ?></span></strong>
      </div>
      <div class="snake-boss-track"><span id="snake-boss-fill"></span></div>
    </div>

    <div class="snake-pad" id="snake-pad" role="group" aria-label="Richtungstasten">
      <button type="button" class="snake-pad-btn snake-pad-up" data-dir="up" aria-label="Nach oben">▲</button>
      <button type="button" class="snake-pad-btn snake-pad-left" data-dir="left" aria-label="Nach links">◀</button>
      <button type="button" class="snake-pad-btn snake-pad-right" data-dir="right" aria-label="Nach rechts">▶</button>
      <button type="button" class="snake-pad-btn snake-pad-down" data-dir="down" aria-label="Nach unten">▼</button>
    </div>

    <aside class="snake-side">
      <h2 class="snake-side-title">So funktioniert's</h2>
      <ul class="snake-rules">
        <li><span>Steuere die Schlange mit <strong>Pfeiltasten, WASD, Wischen</strong> oder den Richtungstasten.</span></li>
        <li><span>Jedes Futter macht die Schlange um ein Feld länger und zählt einen Punkt.</span></li>
        <li><span>Wand, eigener Körper oder ein Hindernis beenden die Runde. Eine 180°-Wendung ist nicht möglich.</span></li>
        <li><span><strong>Schwer</strong> läuft schneller und bringt 25 % mehr Punkte, <strong>Leicht</strong> 20 % weniger – die Bestwerte werden je Stufe getrennt geführt.</span></li>
        <li><span><strong>Boss:</strong> schnellere Schlange und feste Hindernisse. Ab 20 Futter ist der Boss bezwungen, ab 100 gibt es den Meister-Erfolg. Die Runde läuft weiter.</span></li>
        <li><span><strong>Pause</strong> hält die Zeit an; im Hintergrund pausiert das Spiel automatisch.</span></li>
      </ul>
      <p class="snake-tip"><?= icon("info", 13) ?> Jede Runde wird serverseitig aus dem Seed und deinen Richtungswechseln nachgespielt – der Punktewert lässt sich also nicht fälschen.</p>
    </aside>

  </div>
</main>
<?php page_footer(); ?>
