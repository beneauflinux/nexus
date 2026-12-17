<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'pong';
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

$pongUser = current_user();
$pongBossOwned = $pongUser && store_boss_unlocked((int)$pongUser['id'], $game);
$pongBossCfg = pong_config('boss');
$pongBossTarget = (int)($pongBossCfg['boss_target'] ?? 20);
$pongBossMaxAgainst = (int)($pongBossCfg['boss_max_against'] ?? 0);
$pongBossElite = (int)($pongBossCfg['boss_elite'] ?? 100);
$pongBossEliteMaxAgainst = (int)($pongBossCfg['boss_elite_max_against'] ?? 10);
$pongBests = pong_personal_bests($pongUser ? (int)$pongUser['id'] : 0);
$pongE2E = getenv('NEXUS_E2E') === '1' ? '1' : '0';
$pongInitialDifficulty = (string)($_GET['difficulty'] ?? 'medium');
if (!in_array($pongInitialDifficulty, ['easy', 'medium', 'hard'], true)
    && !($pongInitialDifficulty === 'boss' && $pongBossOwned && ($_GET['boss'] ?? '') === '1')) {
    $pongInitialDifficulty = 'medium';
}

// Steuerungswahl im gemeinsamen Einstellungs-Popover (wie bei Minesweeper).
// Die Wahl liegt im Browser und wird von game.js sofort angewendet.
$pongSettingsHtml = '<p class="game-settings-title">Steuerung</p>'
    . '<div role="radiogroup" aria-label="Steuerung">'
    . '<label class="game-setting-option"><input type="radio" name="pong-control" value="keyboard" checked>'
    . '<span class="game-setting-text"><strong>Tastatur</strong><small>Pfeiltasten oder WASD bewegen den Schläger.</small></span></label>'
    . '<label class="game-setting-option"><input type="radio" name="pong-control" value="wheel">'
    . '<span class="game-setting-text"><strong>Mausrad</strong><small>Mausrad über dem Spielfeld bewegt den Schläger fein nach oben und unten.</small></span></label>'
    . '<label class="game-setting-option"><input type="radio" name="pong-control" value="mouse">'
    . '<span class="game-setting-text"><strong>Mausbewegung</strong><small>Der Schläger folgt dem Mauszeiger über dem Spielfeld – ohne Klicken.</small></span></label>'
    . '</div>'
    . '<p class="game-settings-hint">Gilt sofort – auch mitten in einer Runde. Touch-Ziehen bleibt auf dem Handy aktiv.</p>';

page_header([
    'title' => $game['name'] . ' – Nexus Arcade',
    'css'   => ['games/pong/style.css'],
    'js'    => ['assets/js/daily.js', 'games/pong/engine.js', 'games/pong/game.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-pong" id="pong-root"
       data-game-key="<?= e($gameKey) ?>"
       data-e2e="<?= $pongE2E ?>"
       data-bests="<?= e(json_encode($pongBests, JSON_UNESCAPED_UNICODE)) ?>"
       data-boss-target="<?= $pongBossTarget ?>"
       data-boss-max-against="<?= $pongBossMaxAgainst ?>"
       data-boss-elite="<?= $pongBossElite ?>"
       data-boss-elite-max-against="<?= $pongBossEliteMaxAgainst ?>"
       data-boss-owned="<?= $pongBossOwned ? '1' : '0' ?>"
       <?= game_cosmetic_attrs($gameKey) ?>>
    <?= game_tools_bar($gameKey, $pongSettingsHtml) ?>

    <?php if (!current_user()): ?>
    <div class="guest-banner"><?= icon("user", 14) ?> <strong>Gastmodus:</strong>
      <span class="gb-long">Punkte und Bestwerte werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</span>
      <span class="gb-short"><a href="<?= url('register.php') ?>">Registrieren</a> für Punkte.</span>
    </div>
    <?php endif; ?>

    <div class="daily-banner" id="pong-daily-banner" hidden>
      <div class="daily-banner-main">
        <span class="daily-banner-icon"><?= icon('calendar', 18) ?></span>
        <div>
          <strong>Tages-Challenge</strong>
          <span class="daily-banner-sub">Heute für alle dieselbe KI-Stufe · ein Versuch pro Tag</span>
        </div>
      </div>
      <div class="daily-banner-meta">
        <span><?= icon('flame', 13) ?> <strong id="pong-daily-streak">0</strong> Tage Serie</span>
        <span>Neuer Tag in <strong id="pong-daily-countdown" data-countdown data-ends-in="0">–</strong></span>
      </div>
    </div>

    <div class="game-topbar">
      <div>
        <h1><span class="game-title-art" aria-hidden="true"><?= game_art("pong") ?></span> <?= e($game['name']) ?></h1>
        <p class="pong-sub">Schlage den Ball zurück und spiele ihn am Gegner vorbei. Mit jedem Treffer wird der Ball schneller. Spiele endlos und beende die Runde selbst.</p>
      </div>
      <div class="hud">
        <div class="hud-item"><span class="hud-label">Rallye</span><span class="hud-value" id="pong-rally">0</span></div>
        <div class="hud-item"><span class="hud-label">Tempo</span><span class="hud-value" id="pong-speed">1,0×</span></div>
        <div class="hud-item"><span class="hud-label">Bestwert<span class="hud-sublabel" id="pong-best-meta"><?= e(difficulty_label($pongInitialDifficulty)) ?></span></span><span class="hud-value" id="pong-best"><?= (int)($pongBests[$pongInitialDifficulty] ?? 0) ?></span></div>
      </div>
    </div>

    <!-- Modus-Auswahl wie bei Tic-Tac-Toe und Schach -->
    <div class="pong-modes" id="pong-modes" role="tablist" aria-label="Spielmodus">
      <button type="button" class="pong-mode-btn active" id="pong-tab-ai" role="tab"
              aria-selected="true" aria-controls="pong-mode-ai">Gegen Bot</button>
      <button type="button" class="pong-mode-btn" id="pong-tab-vs" role="tab"
              aria-selected="false" aria-controls="pong-mode-vs" tabindex="-1"><?= icon('users', 14) ?> Andere Spieler <span class="pong-soon">Demnächst</span></button>
    </div>

    <div id="pong-mode-ai" class="pong-mode-view" role="tabpanel" aria-labelledby="pong-tab-ai">
      <div class="pong-toolbar">
        <button type="button" class="btn btn-primary btn-sm" id="pong-start"><?= icon("play", 12) ?> <span id="pong-start-label">Start</span></button>
        <button type="button" class="btn btn-ghost btn-sm" id="pong-pause" disabled>Pause</button>
        <button type="button" class="btn btn-ghost btn-sm" id="pong-restart" disabled>Neustart</button>
        <button type="button" class="btn btn-ghost btn-sm" id="pong-finish" disabled>Runde beenden</button>
        <button type="button" class="btn btn-ghost btn-sm" id="pong-full" aria-pressed="false" hidden>⛶ Vollbild</button>
        <div class="pong-diff" id="pong-diff" role="group" aria-label="Schwierigkeit">
          <button type="button" class="diff-btn<?= $pongInitialDifficulty === 'easy' ? ' active' : '' ?>" data-diff="easy" aria-pressed="<?= $pongInitialDifficulty === 'easy' ? 'true' : 'false' ?>">
            <span>Leicht</span><small data-best-for="easy"><?= (int)($pongBests['easy'] ?? 0) ?> P</small>
          </button>
          <button type="button" class="diff-btn<?= $pongInitialDifficulty === 'medium' ? ' active' : '' ?>" data-diff="medium" aria-pressed="<?= $pongInitialDifficulty === 'medium' ? 'true' : 'false' ?>">
            <span>Mittel</span><small data-best-for="medium"><?= (int)($pongBests['medium'] ?? 0) ?> P</small>
          </button>
          <button type="button" class="diff-btn<?= $pongInitialDifficulty === 'hard' ? ' active' : '' ?>" data-diff="hard" aria-pressed="<?= $pongInitialDifficulty === 'hard' ? 'true' : 'false' ?>">
            <span>Schwer</span><small data-best-for="hard"><?= (int)($pongBests['hard'] ?? 0) ?> P</small>
          </button>
          <?php if (!empty($game['boss_enabled']) || $pongBossOwned): ?>
            <?php if ($pongBossOwned): ?>
            <button type="button" class="diff-btn<?= $pongInitialDifficulty === 'boss' ? ' active' : '' ?>" data-diff="boss" aria-pressed="<?= $pongInitialDifficulty === 'boss' ? 'true' : 'false' ?>">
              <span>Boss</span><small data-best-for="boss"><?= (int)($pongBests['boss'] ?? 0) ?> P</small>
            </button>
            <?php else: ?>
            <a class="diff-btn" href="<?= url('shop.php?tab=boss') ?>" title="Boss-Modus im Shop freischalten">
              <span><?= icon("lock", 11) ?> Boss</span><small>ab Level 5</small>
            </a>
            <?php endif; ?>
          <?php endif; ?>
        </div>
        <span class="pong-hint" id="pong-control-hint">Steuerung: Tastatur · P = Pause</span>
        <span class="pong-hint pong-boss-goal" id="pong-boss-goal" hidden>Boss-Ziel: <strong><?= $pongBossTarget ?></strong> Punkte ohne Gegentor · Meister: <strong><?= $pongBossElite ?></strong> Punkte mit höchstens <strong><?= $pongBossEliteMaxAgainst ?></strong> Gegentoren</span>
        <span class="pong-menu-note" id="pong-menu-note">Gegen Bot · endlos · 7 Punkte sichern den Sieg</span>
      </div>

      <div class="pong-layout">
        <div class="pong-main">
          <div class="pong-stage" id="pong-stage">
            <div class="pong-scoreboard" aria-live="polite">
              <div class="pong-score-side pong-score-left">
                <span class="pong-score-name" id="pong-score-name-left">Du</span>
                <strong class="pong-score-value" id="pong-score-left">0</strong>
              </div>
              <span class="pong-score-sep" aria-hidden="true">:</span>
              <div class="pong-score-side pong-score-right">
                <strong class="pong-score-value" id="pong-score-right">0</strong>
                <span class="pong-score-name" id="pong-score-name-right">KI</span>
              </div>
            </div>
            <canvas id="pong-canvas" class="pong-canvas" width="960" height="540" tabindex="0"
                    aria-label="Pong: Spielfeld mit zwei Schlägern und Ball. Steuere den linken Schläger per Tastatur, Mausrad oder Mausbewegung. Touch-Ziehen funktioniert immer. Die Steuerung wählst du in den Einstellungen."></canvas>

            <button type="button" class="game-fs-exit" id="pong-fs-exit" data-result-keep-active>🗗 Vollbild beenden</button>

            <div class="pong-overlay" id="pong-pause-overlay" hidden>
              <div class="pong-panel pong-panel-small">
                <span class="pong-kicker">Pause</span>
                <h2>Spiel pausiert</h2>
                <p class="pong-panel-sub">Der Ball wartet. Deine Eingaben bleiben erhalten.</p>
                <p class="pong-pause-note" id="pong-pause-countdown" role="timer" aria-live="off">Runde endet automatisch in 60 s.</p>
                <div class="pong-menu-actions pong-pause-actions">
                  <button type="button" class="btn btn-primary" id="pong-resume">Weiter</button>
                  <button type="button" class="btn btn-ghost" id="pong-pause-restart">Neustart</button>
                  <button type="button" class="btn btn-ghost" id="pong-pause-menu">Runde beenden</button>
                </div>
              </div>
            </div>
          </div>
        </div>

        <aside class="pong-side">
          <h2 class="pong-side-title">So funktioniert's</h2>
          <ul class="pong-rules">
            <li><span>Bewege deinen <strong>linken Schläger</strong> mit Pfeiltasten/WASD, Mausrad oder Mausbewegung. Die Steuerung wählst du in den <strong>Einstellungen</strong>; Touch-Ziehen funktioniert auf dem Handy immer.</span></li>
            <li><span>Triff den Ball mit dem Schläger. Je weiter außen du triffst, desto steiler fliegt er zurück.</span></li>
            <li><span>Geht der Ball hinter dem gegnerischen Schläger vorbei, bekommst du einen Punkt. Hinter deinem Schläger punktet die KI.</span></li>
            <li><span>Der Ball wird mit jedem Schlägertreffer und mit jedem Punkt schneller – bis zu einem festen Limit.</span></li>
            <li><span><strong>Endlos:</strong> Leicht, Mittel, Schwer und Boss laufen weiter, bis du <strong>Runde beenden</strong> wählst. <strong>Leicht, Mittel, Schwer:</strong> 7 Punkte sichern den Sieg. <strong>Boss:</strong> 20 Punkte ohne Gegentor = Boss-Sieg; 100 Punkte mit höchstens 10 Gegentoren = Meister. Die Marken zählen in dem Moment, in dem du sie erreichst.</span></li>
            <li><span><strong>Pause</strong> hält die Simulation an (auch automatisch im Hintergrund). Nach <strong>60 Sekunden Pause</strong> endet die Runde automatisch. <strong>Runde beenden</strong> reicht die Runde ein; beim Verlassen der Seite wird sie automatisch eingereicht. <strong>Neustart</strong> beginnt dieselbe Runde mit demselben Seed neu.</span></li>
            <li><span><strong>Tages-Challenge:</strong> gleiche KI-Stufe für alle, ein Versuch pro Tag, festes Match bis 7 Punkte. Gewertet werden Sieg und schnellste Siegzeit.</span></li>
          </ul>
          <p class="pong-tip"><?= icon("info", 13) ?> Jede Runde wird serverseitig aus dem Seed und deinen Schlägerzielen nachgespielt – Punkte lassen sich nicht fälschen. Zwei Spieler an einem Gerät oder online sind technisch vorbereitet und folgen später.</p>
        </aside>
      </div>
    </div>

    <div id="pong-mode-vs" class="pong-mode-view" role="tabpanel" aria-labelledby="pong-tab-vs" hidden>
      <section class="pong-vs-panel" aria-label="Andere Spieler">
        <span class="pong-kicker">2 Spieler</span>
        <h2>Andere Spieler – Demnächst</h2>
        <p>2 Spieler lokal an einem Gerät und 2 Spieler online sind in Vorbereitung. Spiele bis dahin gegen den Bot.</p>
        <button type="button" class="btn btn-primary btn-sm" id="pong-vs-back"><?= icon("play", 12) ?> Gegen Bot spielen</button>
      </section>
    </div>

  </div>
</main>
<?php page_footer(); ?>
