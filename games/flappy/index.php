<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'flappy';
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

$flappyUser = current_user();
$flappyBests = $flappyUser
    ? flappy_personal_bests((int)$flappyUser['id'])
    : ['easy' => 0, 'medium' => 0, 'hard' => 0];

page_header([
    'title' => $game['name'] . ' – Nexus Arcade',
    'css'   => ['games/flappy/style.css'],
    'js'    => ['games/flappy/game.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-flappy" id="flappy-root"
       data-game-key="<?= e($gameKey) ?>"
       data-bests="<?= e(json_encode($flappyBests, JSON_UNESCAPED_UNICODE)) ?>">

    <?php if (is_logged_in() && ($_GET['daily'] ?? '') === '1'): ?>
    <div class="alert alert-info">
      📅 <strong>Tages-Challenge:</strong> ein Versuch pro Tag mit demselben Seed für alle.
      Die Runde zählt bis Mitternacht.
    </div>
    <?php endif; ?>

    <div class="game-topbar">
      <div>
        <h1>🐤 <span class="grad"><?= e($game['name']) ?></span></h1>
        <p class="flappy-sub">Ein Flügelschlag, ein Tipp zu viel – fliege durch die Lücken zwischen den Röhren. Wie viele schaffst du in einer Runde?</p>
      </div>
      <div class="hud">
        <div class="hud-item"><span class="hud-label">Röhren</span><span class="hud-value" id="flappy-score">0</span></div>
        <div class="hud-item"><span class="hud-label" id="flappy-best-label">Bestwert · Normal</span><span class="hud-value" id="flappy-best"><?= (int)($flappyBests['medium'] ?? 0) ?></span></div>
      </div>
    </div>

    <div class="flappy-toolbar">
      <button type="button" class="btn btn-primary btn-sm" id="flappy-start">▶ Start</button>
      <div class="flappy-diff" id="flappy-diff" role="group" aria-label="Schwierigkeit">
        <button type="button" class="diff-btn" data-diff="easy">Leicht</button>
        <button type="button" class="diff-btn active" data-diff="medium" aria-pressed="true">Normal</button>
        <button type="button" class="diff-btn" data-diff="hard">Schwer</button>
      </div>
      <button type="button" class="btn btn-ghost btn-sm" id="flappy-full" aria-pressed="false" hidden>⛶ Vollbild</button>
      <span class="flappy-hint">Tippen, klicken oder Leertaste gibt einen Flügelschlag.</span>
    </div>

    <div class="flappy-stage">
      <canvas id="flappy-canvas" class="flappy-canvas" width="360" height="640"
              aria-label="Flattervogel: Spielfeld mit Röhren. Tippen, klicken oder Leertaste für einen Flügelschlag."></canvas>

      <!-- Overlay liegt in der Bühne, damit es im Vollbild sichtbar bleibt. -->
      <div class="flappy-overlay" id="flappy-overlay" hidden>
        <div class="flappy-modal" role="dialog" aria-modal="true" aria-labelledby="flappy-ov-title">
          <h2 id="flappy-ov-title">Runde beendet</h2>
          <div class="flappy-ov-facts" id="flappy-ov-facts"></div>
          <div class="alert alert-success" id="flappy-ov-reward" hidden></div>
          <div class="flappy-ov-actions" id="flappy-ov-actions"></div>
        </div>
      </div>
    </div>

    <aside class="flappy-side">
      <h2 class="flappy-side-title">So funktioniert's</h2>
      <ul class="flappy-rules">
        <li><span>Ein Tippen, Klicken oder <strong>Leertaste</strong> gibt einen Flügelschlag nach oben.</span></li>
        <li><span>Ohne Flügelschlag zieht die Schwerkraft dich nach unten.</span></li>
        <li><span>Berührst du Boden, Decke oder eine Röhre, ist die Runde vorbei.</span></li>
        <li><span>Jede durchflogene Lücke zählt eine Röhre – die Bestleistung landet in der Rangliste.</span></li>
        <li><span><strong>Schwer</strong> bringt 25 % mehr Punkte, <strong>Leicht</strong> 25 % weniger – die Bestwerte werden je Stufe getrennt geführt.</span></li>
      </ul>
      <p class="flappy-tip">💡 Jede Runde wird serverseitig aus dem Seed und deinen Flügelschlägen nachgespielt – der Punktewert lässt sich also nicht fälschen.</p>
    </aside>

  </div>
</main>
<?php page_footer(); ?>
