<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'connect-tracks';
$dailyCfg = daily_config($gameKey);
$dailyLevels = (int)($dailyCfg['levels'] ?? 3);
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

// Nur die Gastseite ist bewusst offline cachebar; angemeldete Seiten nicht.
if (!current_user() && !headers_sent()) header('X-Offline-Cache: 1');

page_header([
    'title' => 'Gleiswerk – Nexus Arcade',
    'css'   => ['games/connect-tracks/style.css'],
    'js'    => ['assets/js/daily.js', 'games/connect-tracks/bank.js', 'games/connect-tracks/game.js'],
    'nav'   => 'games',
]);
?>
  <main>
  <div class="container game-shell gp-connect-tracks" id="gw-root"
       data-game-key="<?= e($gameKey) ?>"
       data-daily-levels="<?= (int)$dailyLevels ?>"
       <?= game_cosmetic_attrs($gameKey) ?>>
    <?= game_cosmetic_link($gameKey) ?>

    <?php if (!current_user()): ?>
    <div class="guest-banner"><?= icon("user", 14) ?> <strong>Gastmodus:</strong> Rätsel und Spielstand bleiben lokal auf diesem Gerät; Punkte und Ranglisten gibt es nur mit Konto. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</div>
    <?php endif; ?>

    <div class="daily-banner" id="gw-daily-banner" hidden>
      <div class="daily-banner-main">
        <span class="daily-banner-icon"><?= icon('calendar', 18) ?></span>
        <div>
          <strong>Tages-Challenge</strong>
          <span class="daily-banner-sub">Ein Versuch pro Tag · <?= (int)$dailyLevels ?> Rätsel · schnellste Serverzeit gewinnt</span>
        </div>
      </div>
      <div class="daily-banner-meta">
        <span><?= icon('flame', 13) ?> <strong id="gw-daily-streak">0</strong> Tage Serie</span>
        <span>Rätsel <strong id="gw-daily-level">1</strong>/<strong id="gw-daily-levels"><?= (int)$dailyLevels ?></strong></span>
        <span>Endet in <strong id="gw-daily-countdown" data-countdown data-ends-in="0">–</strong></span>
        <span class="badge badge-medium" id="gw-daily-diff">Mittel</span>
      </div>
    </div>

    <div class="game-topbar">
      <div>
        <p class="gw-kicker">Das Gleisrätsel</p>
        <h1><span class="game-title-art" aria-hidden="true"><?= game_art("connect-tracks") ?></span> Gleiswerk</h1>
        <p class="gw-sub">Ein einziger Gleisweg von <strong>A</strong> nach <strong>B</strong> – ohne Abzweigung, Kreuzung oder loses Ende. Die Zahlen am Rand zeigen, wie viele Gleisfelder jede Reihe und Spalte enthält. Drei Herzen pro Rätsel, kein Zeitlimit.</p>
      </div>
      <div class="hud">
        <div class="hud-item"><span class="hud-label">Zeit</span><span class="hud-value" id="gw-time">0:00</span></div>
        <div class="hud-item"><span class="hud-label">Herzen</span><span class="hud-value gw-hearts" id="gw-hearts" aria-live="polite">♥♥♥</span></div>
        <div class="hud-item"><span class="hud-label">Rätsel</span><span class="hud-value" id="gw-level">1</span></div>
        <div class="hud-item"><span class="hud-label">Gelöst</span><span class="hud-value" id="gw-solved">0</span></div>
      </div>
    </div>

    <?= game_start_gate() ?>

    <div class="gw-toolbar">
      <div class="diff-group" id="gw-diff-group" role="group" aria-label="Schwierigkeitsgrad wählen">
        <button type="button" class="diff-btn" data-diff="easy" aria-pressed="false">Leicht</button>
        <button type="button" class="diff-btn active" data-diff="medium" aria-pressed="true">Mittel</button>
        <button type="button" class="diff-btn" data-diff="hard" aria-pressed="false">Schwer</button>
      </div>
      <div class="gw-mode-group" id="gw-mode-group" role="group" aria-label="Werkzeug wählen">
        <button type="button" class="btn btn-ghost btn-sm active" id="gw-mode-track" data-mode="track" aria-pressed="true"><?= icon("play", 13) ?> Gleis</button>
        <button type="button" class="btn btn-ghost btn-sm" id="gw-mode-note" data-mode="note" aria-pressed="false">× Notiz</button>
      </div>
      <button type="button" id="gw-reset" class="btn btn-ghost btn-sm"><?= icon("refresh", 13) ?> Rätsel neu</button>
      <button type="button" id="gw-finish" class="btn btn-primary btn-sm" disabled><?= icon("check", 13) ?> Runde beenden</button>
    </div>

    <div class="gw-message" id="gw-message" hidden></div>
    <p class="gw-sr-only" id="gw-status" role="status" aria-live="polite"></p>

    <div class="gw-stage">
      <div class="gw-board-wrap">
        <div class="gw-levelbar">
          <span class="gw-level-badge">Rätsel <strong id="gw-level-badge">1</strong></span>
          <span class="gw-diff-label" id="gw-diff-label">Mittel · 5×5</span>
        </div>

        <div class="gw-board" id="gw-board" role="grid"
             aria-label="Gleiswerk-Spielfeld: Ein Gleisweg von A nach B, Zahlen an den Rändern beachten"></div>

        <div class="gw-progress">
          <span id="gw-progress-label">0 / 5 Gleisfelder in der Lösung</span>
          <span class="gw-progress-note" id="gw-progress-note">Ziehe mit dem Finger oder der Maus.</span>
        </div>
      </div>

      <aside class="gw-side">
        <h2 class="gw-side-title">So funktioniert's</h2>
        <ul class="gw-rules">
          <li><span class="gw-legend gw-legend-ab" aria-hidden="true">A→B</span><span>Verbinde <strong>A</strong> und <strong>B</strong> mit einem einzigen, offenen Weg. Keine Verzweigung, keine Kreuzung, kein loses Ende.</span></li>
          <li><span class="gw-legend gw-legend-counts" aria-hidden="true">3</span><span>Die Zahlen am rechten und unteren Rand zählen die <strong>Gleisfelder</strong> in jeder Reihe und Spalte.</span></li>
          <li><span class="gw-legend gw-legend-rail" aria-hidden="true"></span><span>Sechs Formen: zwei Geraden und vier Kurven. Nachbarn verbinden nur, wenn beide Öffnungen zueinander zeigen.</span></li>
          <li><span class="gw-legend gw-legend-given" aria-hidden="true"></span><span>Blaue Gleise und A/B sind <strong>fix</strong>. Ziehe über die Felder, um Gleise zu legen; ein Tipp dreht die Form weiter.</span></li>
          <li><span class="gw-legend gw-legend-note" aria-hidden="true">×</span><span><strong>×</strong> ist nur eine Notiz und kostet kein Herz. Im Notizmodus tippst du Felder zum Markieren an.</span></li>
          <li><span class="gw-legend gw-legend-heart" aria-hidden="true">♥</span><span>Drei <strong>Herzen</strong> pro Rätsel. Ein falsches Feld oder eine falsche Richtung kostet ein Herz; bei null beginnt nur das aktuelle Rätsel neu.</span></li>
        </ul>

        <div class="gw-legend-box">
          <div><span class="gw-swatch gw-swatch-rail"></span> Spielergleis</div>
          <div><span class="gw-swatch gw-swatch-given"></span> Vorgabe</div>
          <div><span class="gw-swatch gw-swatch-note"></span> Notiz</div>
        </div>

        <p class="gw-tip"><?= icon("info", 13) ?> <strong>Tipp:</strong> Beginne an A oder an einer blauen Vorgabe und ziehe entlang der möglichen Richtung. Die Randzahlen verraten, wie viele Felder eine Reihe noch braucht.</p>
      </aside>
    </div>

  </div>
  </main>
<?php page_footer(); ?>
