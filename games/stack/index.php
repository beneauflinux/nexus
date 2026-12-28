<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'stack';
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

$stackUser = current_user();
$stackBossOwned = $stackUser && store_boss_unlocked((int)$stackUser['id'], $game);
$stackBossTarget = (int)(stack_config('boss')['boss_target'] ?? 0);
$stackBossElite = (int)(stack_config('boss')['boss_elite'] ?? 0);
$stackBests = $stackUser
    ? stack_personal_bests((int)$stackUser['id'])
    : ['easy' => 0, 'medium' => 0, 'hard' => 0, 'expert' => 0, 'boss' => 0];
$stackExpertUnlocked = $stackUser && stack_difficulty_unlocked((int)$stackUser['id'], 'expert');
$stackExpertRequirement = STACK_EXPERT_UNLOCK_HARD;
$stackHardBest = (int)($stackBests['hard'] ?? 0);

page_header([
    'title' => $game['name'] . ' – Nexus Arcade',
    'css'   => ['games/stack/style.css'],
    'js'    => ['assets/js/daily.js', 'assets/js/game-effects.js', 'games/stack/game.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-stack" id="stack-root"
       data-game-key="<?= e($gameKey) ?>"
       data-e2e="<?= getenv('NEXUS_E2E') === '1' ? '1' : '0' ?>"
       data-bests="<?= e(json_encode($stackBests, JSON_UNESCAPED_UNICODE)) ?>"
       data-boss-target="<?= $stackBossTarget ?>"
       data-boss-elite="<?= $stackBossElite ?>"
       data-expert-unlocked="<?= $stackExpertUnlocked ? '1' : '0' ?>"
       data-expert-requirement="<?= $stackExpertRequirement ?>"
       <?= game_cosmetic_attrs($gameKey) ?>>
    <?= game_tools_bar($gameKey) ?>

    <?php if (!current_user()): ?>
    <div class="guest-banner"><?= icon("user", 14) ?> <strong>Gastmodus:</strong>
      <span class="gb-long">Punkte und Bestwerte werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</span>
      <span class="gb-short"><a href="<?= url('register.php') ?>">Registrieren</a> für Punkte.</span>
    </div>
    <?php endif; ?>

    <div class="daily-banner" id="stack-daily-banner" hidden>
      <div class="daily-banner-main">
        <span class="daily-banner-icon"><?= icon('calendar', 18) ?></span>
        <div>
          <strong>Tages-Challenge</strong>
          <span class="daily-banner-sub">Heute für alle derselbe Turm · ein Versuch pro Tag</span>
        </div>
      </div>
      <div class="daily-banner-meta">
        <span><?= icon('flame', 13) ?> <strong id="stack-daily-streak">0</strong> Tage Serie</span>
        <span>Neuer Tag in <strong id="stack-daily-countdown" data-countdown data-ends-in="0">–</strong></span>
      </div>
    </div>

    <div class="game-topbar">
      <div>
        <h1><span class="game-title-art" aria-hidden="true"><?= game_art("stack") ?></span> <?= e($game['name']) ?></h1>
        <p class="stack-sub">Tippe im richtigen Moment: Was über den Turm hinausragt, wird abgeschnitten. Ein Treffer fast ohne Versatz hält die Breite.</p>
      </div>
      <div class="hud">
        <div class="hud-item"><span class="hud-label">Blöcke</span><span class="hud-value" id="stack-score">0</span></div>
        <div class="hud-item"><span class="hud-label">Perfekt</span><span class="hud-value" id="stack-perfect">0</span></div>
        <div class="hud-item"><span class="hud-label" id="stack-best-label">Bestwert · Mittel</span><span class="hud-value" id="stack-best"><?= (int)($stackBests['medium'] ?? 0) ?></span></div>
      </div>
    </div>

    <div class="stack-toolbar">
      <button type="button" class="btn btn-primary btn-sm" id="stack-start"><?= icon("play", 12) ?> Start</button>
      <div class="stack-diff" id="stack-diff" role="group" aria-label="Schwierigkeit">
        <button type="button" class="diff-btn" data-diff="easy">Leicht</button>
        <button type="button" class="diff-btn active" data-diff="medium" aria-pressed="true">Mittel</button>
        <button type="button" class="diff-btn" data-diff="hard">Schwer</button>
        <?php if ($stackExpertUnlocked): ?>
        <button type="button" class="diff-btn" data-diff="expert">Experte</button>
        <?php else: ?>
        <button type="button" class="diff-btn" data-locked="1" disabled aria-label="Experte – ab <?= $stackExpertRequirement ?> Blöcken auf Schwer freigeschaltet" title="Ab <?= $stackExpertRequirement ?> Blöcken auf Schwer freigeschaltet"><?= icon("lock", 11) ?> Experte</button>
        <?php endif; ?>
        <?php if (!empty($game['boss_enabled']) || $stackBossOwned): ?>
          <?php if ($stackBossOwned): ?>
          <button type="button" class="diff-btn" data-diff="boss">Boss</button>
          <?php else: ?>
          <a class="diff-btn" href="<?= url('shop.php?tab=boss') ?>" title="Boss-Modus im Shop freischalten"><?= icon("lock", 11) ?> Boss</a>
          <?php endif; ?>
        <?php endif; ?>
      </div>
      <button type="button" class="btn btn-ghost btn-sm" id="stack-full" aria-pressed="false" hidden>⛶ Vollbild</button>
      <span class="stack-hint">Tippen, klicken oder Leertaste setzt den Block.</span>
      <?php if (!$stackExpertUnlocked): ?>
      <span class="stack-expert-hint" id="stack-expert-hint"><?php if ($stackUser): ?>
        Experte ab <?= $stackExpertRequirement ?> Blöcken auf Schwer (Bestwert: <strong id="stack-expert-best"><?= nf($stackHardBest) ?></strong>/<?= $stackExpertRequirement ?>)
      <?php else: ?>
        <a href="<?= url('login.php') ?>">Anmelden</a> und <?= $stackExpertRequirement ?> Blöcke auf Schwer schaffen, um Experte zu spielen
      <?php endif; ?></span>
      <?php endif; ?>
      <span class="stack-hint stack-boss-goal" id="stack-boss-goal" hidden>Boss-Ziel: <strong id="stack-boss-target"><?= $stackBossTarget ?></strong> Blöcke · Meister ab <strong id="stack-boss-elite"><?= $stackBossElite ?></strong></span>
    </div>

    <div class="stack-stage">
      <canvas id="stack-canvas" class="stack-canvas" width="360" height="640"
              aria-label="Stack Tower: Turm aus Blöcken. Tippen, klicken oder Leertaste setzt den schwebenden Block."></canvas>
      <button type="button" class="game-fs-exit" id="stack-fs-exit" data-result-keep-active>🗗 Vollbild beenden</button>

    </div>

    <aside class="stack-side">
      <h2 class="stack-side-title">So funktioniert's</h2>
      <ul class="stack-rules">
        <li><span>Der Block läuft über den Turm – ein <strong>Tippen, Klicken oder die Leertaste</strong> lässt ihn fallen.</span></li>
        <li><span>Was über den Turm hinausragt, wird abgeschnitten: Der Turm wird mit jedem Versatz schmaler.</span></li>
        <li><span>Ein Treffer mit fast keinem Versatz ist <strong>perfekt</strong> – die Breite bleibt vollständig erhalten.</span></li>
        <li><span><strong>Drei perfekte Treffer in Folge</strong> lassen die Plattform wieder wachsen (bis zur Startbreite).</span></li>
        <li><span>Verfehlt der Block den Turm oder wird er zu schmal, ist die Runde vorbei. Jeder Block zählt einen Punkt.</span></li>
        <li><span><strong>Schwer</strong> läuft schneller und bringt 25 % mehr Punkte, <strong>Leicht</strong> 25 % weniger – die Bestwerte werden je Stufe getrennt geführt.</span></li>
        <li><span><strong>Experte</strong> liegt zwischen Schwer und Boss und wird ab <strong>500 Blöcken auf Schwer</strong> freigeschaltet. Dort liegt das Blocklimit bei <strong>10.000</strong> statt 1.000, und es gibt 35 % mehr Punkte.</span></li>
        <li><span><strong>Boss:</strong> deutlich schnellerer Block, schmalere Todesschwelle und endlos spielbar. Ab 20 Blöcken ist der Boss bezwungen, ab 100 gibt es den Meister-Erfolg.</span></li>
      </ul>
      <p class="stack-tip"><?= icon("info", 13) ?> Jede Runde wird serverseitig aus dem Seed und deinen Tipps nachgespielt – der Punktewert lässt sich also nicht fälschen.</p>
    </aside>

  </div>
</main>
<?php page_footer(); ?>
