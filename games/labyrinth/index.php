<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'maze';
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

page_header([
    'title' => 'Labyrinth malen – Nexus Arcade',
    'css'   => ['games/labyrinth/style.css'],
    'js'    => ['games/labyrinth/game.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-maze" id="maze-root"
       data-game-key="<?= e($gameKey) ?>">

    <?php if (!current_user()): ?>
    <div class="guest-banner">🕵️ <strong>Gastmodus:</strong> Punkte und Spielstände werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</div>
    <?php endif; ?>

    <div class="game-topbar">
      <div>
        <h1>🎨 <span class="grad">Labyrinth malen</span></h1>
        <p class="maze-sub">Eine Bewegung läuft <strong>immer bis zur nächsten Wand</strong> – anhalten ist nicht möglich. Bemale jeden Boden des Labyrinths. Übermalen ist erlaubt, doch jede Extrarunde kostet Sterne.</p>
      </div>
      <div class="hud">
        <div class="hud-item"><span class="hud-label">Sterne</span><span class="hud-value" id="mz-stars">0</span></div>
        <div class="hud-item"><span class="hud-label">Züge</span><span class="hud-value" id="mz-moves">0</span></div>
        <div class="hud-item"><span class="hud-label">Zeit</span><span class="hud-value" id="mz-time">0:00</span></div>
      </div>
    </div>

    <div class="maze-toolbar">
      <button type="button" id="mz-undo" class="btn btn-ghost btn-sm" disabled>↩ Rückgängig</button>
      <button type="button" id="mz-restart" class="btn btn-ghost btn-sm">🔄 Level neu</button>
      <div class="maze-diff-wrap">
        <span>Schwierigkeit</span>
        <div class="diff-group" id="mz-diff-group" role="group" aria-label="Schwierigkeitsgrad wählen">
          <button type="button" class="diff-btn" data-diff="easy" aria-pressed="false">Leicht</button>
          <button type="button" class="diff-btn active" data-diff="medium" aria-pressed="true">Mittel</button>
          <button type="button" class="diff-btn" data-diff="hard" aria-pressed="false">Schwer</button>
        </div>
      </div>
      <button type="button" id="mz-finish" class="btn btn-secondary btn-sm" disabled>🏁 Runde beenden</button>
    </div>

    <div class="maze-stage">
      <div class="maze-board-wrap">
        <div class="maze-levelbar">
          <span class="maze-level-badge">Level <strong id="mz-level">1</strong></span>
          <span class="maze-diff-label" id="mz-diff-label">Mittel</span>
        </div>

        <div class="maze-board" id="mz-board" role="application" aria-label="Labyrinth: bewege dich mit Pfeiltasten, WASD, Wisch-Geste oder Steuerkreuz; bemaltes Nachbarfeld antippen für einen Einzelschritt"></div>

        <div class="maze-progress" role="progressbar" aria-label="Bemalte Felder" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="mz-progress">
          <span class="maze-progress-fill" id="mz-progress-fill"></span>
          <span class="maze-progress-label" id="mz-progress-label">0 / 0 Felder</span>
        </div>

        <div class="maze-dpad" id="mz-dpad" aria-label="Steuerung">
          <button type="button" data-dir="0" aria-label="Nach oben">▲</button>
          <button type="button" data-dir="2" aria-label="Nach links">◀</button>
          <button type="button" data-dir="1" aria-label="Nach unten">▼</button>
          <button type="button" data-dir="3" aria-label="Nach rechts">▶</button>
        </div>
      </div>

      <aside class="maze-side">
        <h2 class="maze-side-title">So funktioniert's</h2>
        <ul class="maze-rules">
          <li><span class="maze-swatch maze-swatch-player"></span><span>Du bewegst dich in eine Richtung – und <strong>rutschst bis zur nächsten Wand</strong>.</span></li>
          <li><span class="maze-swatch maze-swatch-painted"></span><span>Jedes Feld, das du überquerst, wird bemalt. Ziel: <strong>alle Bodenfelder</strong>.</span></li>
          <li><span class="maze-swatch maze-swatch-over"></span><span>Schon bemalte Felder darfst du erneut überqueren.</span></li>
          <li><span class="maze-swatch maze-swatch-player"></span><span>Steckst du fest? <strong>Tippe ein bemaltes Nachbarfeld an</strong> – so läufst du Schritt für Schritt zurück und kommst an jedes Restfeld.</span></li>
          <li><span>Jedes Level wird frisch erzeugt und bleibt durch den Rückweg immer lösbar.</span></li>
        </ul>
        <p class="maze-tip">💡 <strong>Tipp:</strong> Pfeiltasten, WASD, Wischen oder das Steuerkreuz rutschen bis zur Wand. Mit <strong>Shift + Pfeil</strong> (oder Antippen eines bemalten Nachbarfelds) gehst du einen einzelnen Schritt. Eine Runde umfasst 15 Labyrinthe – oben steht die aktuelle Levelnummer.</p>
        <div class="maze-starinfo">
          <span>⭐⭐⭐ fast ohne Umwege</span>
          <span>⭐⭐ mit kleinen Umwegen</span>
          <span>⭐ mit Neustarts oder vielen Extrarunden</span>
        </div>
      </aside>
    </div>

    <!-- Overlay: Level geschafft / Runde beendet -->
    <div class="maze-overlay" id="mz-overlay" hidden>
      <div class="maze-modal" role="dialog" aria-modal="true" aria-labelledby="mz-ov-title">
        <div class="maze-ov-icon" id="mz-ov-icon" aria-hidden="true">🎉</div>
        <h2 id="mz-ov-title">Level geschafft!</h2>
        <p class="maze-ov-sub" id="mz-ov-sub"></p>
        <div class="maze-ov-stars" id="mz-ov-stars" aria-label="Sterne"></div>
        <div class="maze-ov-facts" id="mz-ov-facts"></div>
        <div class="alert alert-success" id="mz-ov-reward" hidden></div>
        <div class="maze-ov-actions" id="mz-ov-actions"></div>
      </div>
    </div>

  </div>
</main>
<?php page_footer(); ?>
