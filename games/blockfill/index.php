<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'blockfill';
$dailyCfg = daily_config($gameKey);
$dailyLevels = (int)($dailyCfg['levels'] ?? 3);
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

page_header([
    'title' => 'Blockfill – Nexus Arcade',
    'css'   => ['games/blockfill/style.css'],
    'js'    => ['assets/js/daily.js', 'games/blockfill/game.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-blockfill" id="blockfill-root"
       data-game-key="<?= e($gameKey) ?>">

    <?php if (!current_user()): ?>
    <div class="guest-banner">🕵️ <strong>Gastmodus:</strong> Punkte und Spielstände werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</div>
    <?php endif; ?>

    <div class="daily-banner" id="bf-daily-banner" hidden>
      <div class="daily-banner-main">
        <span class="daily-banner-icon">📅</span>
        <div>
          <strong>Tages-Challenge</strong>
          <span class="daily-banner-sub">Ein Versuch pro Tag · <?= $dailyLevels ?> Level · Wertung nach dem letzten Level</span>
        </div>
      </div>
      <div class="daily-banner-meta">
        <span>🔥 <strong id="bf-daily-streak">0</strong> Tage Serie</span>
        <span>Level <strong id="bf-daily-level">1</strong>/<strong id="bf-daily-levels"><?= $dailyLevels ?></strong></span>
        <span>Endet in <strong id="bf-daily-countdown" data-countdown data-ends-in="0">–</strong></span>
        <span class="badge badge-medium" id="bf-daily-diff">Mittel</span>
      </div>
    </div>

    <div class="game-topbar">
      <div>
        <h1>🧱 <span class="grad">Blockfill</span></h1>
        <p class="bf-sub">Zeichne <strong>eine durchgängige Linie</strong> vom Start durch jedes graue Feld – ohne Kreuzung. Die Linie muss in einer Sackgasse enden. Jedes Level wird frisch erzeugt und ist garantiert lösbar.</p>
      </div>
      <div class="hud">
        <div class="hud-item"><span class="hud-label">Sterne</span><span class="hud-value" id="bf-stars">0</span></div>
        <div class="hud-item"><span class="hud-label">Zeit</span><span class="hud-value" id="bf-time">0:00</span></div>
      </div>
    </div>

    <div class="bf-toolbar">
      <button type="button" id="bf-undo" class="btn btn-ghost btn-sm" disabled>↩ Rückgängig</button>
      <button type="button" id="bf-hint" class="btn btn-secondary btn-sm">💡 Hinweis</button>
      <button type="button" id="bf-reset" class="btn btn-ghost btn-sm">🔄 Level neu</button>
      <div class="bf-diff-wrap">
        <span>Schwierigkeit</span>
        <div class="diff-group" id="bf-diff-group" role="group" aria-label="Schwierigkeitsgrad wählen">
          <button type="button" class="diff-btn" data-diff="easy" aria-pressed="false">Leicht</button>
          <button type="button" class="diff-btn active" data-diff="medium" aria-pressed="true">Mittel</button>
          <button type="button" class="diff-btn" data-diff="hard" aria-pressed="false">Schwer</button>
        </div>
      </div>
      <button type="button" id="bf-finish" class="btn btn-ghost btn-sm" disabled>🏁 Runde beenden</button>
    </div>

    <div class="bf-message" id="bf-message" hidden></div>

    <div class="bf-stage">
      <div class="bf-board-wrap">
        <div class="bf-levelbar">
          <span class="bf-level-badge">Level <strong id="bf-level">1</strong></span>
          <span class="bf-diff-label" id="bf-diff-label">Mittel</span>
        </div>

        <div class="bf-board" id="bf-board" role="application" aria-label="Blockfill-Raster: Linie vom Start durch alle grauen Felder ziehen"></div>

        <div class="bf-progress" role="progressbar" aria-label="Gezeichnete Felder" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="bf-progress">
          <span class="bf-progress-fill" id="bf-progress-fill"></span>
          <span class="bf-progress-label" id="bf-progress-label">0 / 0 Felder</span>
        </div>
      </div>

      <aside class="bf-side">
        <h2 class="bf-side-title">So funktioniert's</h2>
        <ul class="bf-rules">
          <li><span class="bf-legend bf-legend-start"></span><span>Starte am <strong>markierten Kreis</strong>.</span></li>
          <li><span class="bf-legend bf-legend-path"></span><span>Ziehe die Linie durch <strong>jedes graue Feld</strong> – waagerecht oder senkrecht, nie diagonal.</span></li>
          <li><span class="bf-legend bf-legend-finish"></span><span>Beende die Linie in einer <strong>Sackgasse</strong> (ein Feld mit nur einem Nachbarn).</span></li>
          <li><span>Keine Kreuzung, kein doppeltes Feld. Tippe ein früheres Feld an, um dorthin zurückzuspringen.</span></li>
        </ul>
        <p class="bf-tip">💡 <strong>Tipp:</strong> Auf dem Handy ziehst du die Linie einfach mit dem Finger über die Felder – auch schnell, übersprungene Felder werden nachgezogen. Rückwärts über die eigene Linie = ein Schritt zurück.</p>
        <div class="bf-starinfo">
          <span>⭐⭐⭐ ohne Hinweis</span>
          <span>⭐⭐ mit höchstens 2 Hinweisen</span>
          <span>⭐ sonst</span>
        </div>
      </aside>
    </div>

    <!-- Overlay: Level geschafft / Runde beendet -->
    <div class="bf-overlay" id="bf-overlay" hidden>
      <div class="bf-modal" role="dialog" aria-modal="true" aria-labelledby="bf-ov-title">
        <div class="bf-ov-icon" id="bf-ov-icon" aria-hidden="true">🎉</div>
        <h2 id="bf-ov-title">Level geschafft!</h2>
        <p class="bf-ov-sub" id="bf-ov-sub"></p>
        <div class="bf-ov-stars" id="bf-ov-stars" aria-label="Sterne"></div>
        <div class="bf-ov-facts" id="bf-ov-facts"></div>
        <div class="alert alert-success" id="bf-ov-reward" hidden></div>
        <div class="bf-ov-actions" id="bf-ov-actions"></div>
      </div>
    </div>

  </div>
</main>
<?php page_footer(); ?>
