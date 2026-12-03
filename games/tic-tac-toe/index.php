<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'tic-tac-toe';
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

page_header([
    'title' => 'Tic-Tac-Toe – Nexus Arcade',
    'css'   => ['games/tic-tac-toe/style.css'],
    'js'    => ['assets/js/versus.js', 'games/tic-tac-toe/game.js', 'games/tic-tac-toe/versus.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-tictactoe">
    <?php if (!current_user()): ?>
    <div class="guest-banner">🕵️ <strong>Gastmodus:</strong> Punkte werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</div>
    <?php endif; ?>

    <!-- Kopfzeile: Titel + HUD (Modus, Runde, Zug) -->
    <div class="game-topbar">
      <h1>✖️⭕ Tic-Tac-Toe</h1>
      <div class="hud">
        <div class="hud-item">
          <span class="hud-label">Modus</span>
          <span class="hud-value" id="ttt-hud-diff">Mittel</span>
        </div>
        <div class="hud-item">
          <span class="hud-label">Runde</span>
          <span class="hud-value" id="ttt-hud-round">1</span>
        </div>
        <div class="hud-item">
          <span class="hud-label">Zug</span>
          <span class="hud-value" id="ttt-hud-turn">–</span>
        </div>
      </div>
    </div>

    <!-- Modus-Wahl -->
    <div class="ttt-modes" role="tablist" aria-label="Spielmodus">
      <button type="button" class="ttt-mode-btn active" id="ttt-tab-ai" role="tab" aria-selected="true">🤖 Gegen Computer</button>
      <button type="button" class="ttt-mode-btn" id="ttt-tab-vs" role="tab" aria-selected="false">👥 Gegen Freund (1v1)</button>
    </div>

    <div id="ttt-mode-ai">
    <div class="ttt-layout">
      <!-- Spielbereich: Schwierigkeit, Status, Brett, Ergebnis -->
      <section class="game-panel ttt-panel" aria-label="Tic-Tac-Toe Spielbrett">
        <div class="ttt-diff-wrap" id="ttt-diff-wrap">
          <span class="ttt-diff-label">Schwierigkeit</span>
          <div class="diff-group" id="ttt-diff-group" role="group" aria-label="Schwierigkeitsgrad wählen">
            <button type="button" class="diff-btn" data-diff="easy">Leicht</button>
            <button type="button" class="diff-btn active" data-diff="medium">Mittel</button>
            <button type="button" class="diff-btn" data-diff="hard">Schwer</button>
          </div>
        </div>

        <div class="ttt-status is-player" id="ttt-status" aria-live="polite">Du bist am Zug</div>

        <div class="ttt-board" id="ttt-board" data-turn="X" aria-label="Spielbrett 3x3">
          <?php for ($i = 0; $i < 9; $i++): ?>
          <button type="button" class="ttt-cell" data-index="<?= $i ?>" aria-label="Feld <?= $i + 1 ?> – leer"></button>
          <?php endfor; ?>
        </div>

        <div class="ttt-board-actions">
          <button type="button" class="btn btn-ghost btn-sm" id="ttt-restart">🔄 Neu starten</button>
        </div>

        <div class="ttt-legend" id="ttt-legend">Du: <b class="you">X</b> · KI: <b class="ki">O</b></div>

        <!-- Inline-Ergebnispanel (wird am Rundenende eingeblendet) -->
        <div class="ttt-result" id="ttt-result" hidden>
          <div class="ttt-result-title" id="ttt-result-title">Sieg! 🎉</div>
          <div class="ttt-result-points" id="ttt-result-points"></div>
          <div class="ttt-result-actions">
            <button type="button" class="btn btn-primary" id="ttt-next">Nächste Runde</button>
            <button type="button" class="btn btn-ghost" id="ttt-choose-diff">Schwierigkeit wählen</button>
            <a class="btn btn-ghost" href="<?= url('games.php') ?>">📚 Zur Spieleübersicht</a>
          </div>
        </div>
      </section>

      <!-- Seitenleiste: Sitzungsstatistik + Regeln -->
      <aside class="ttt-side">
        <div class="game-panel ttt-stats">
          <h2>Sitzung</h2>
          <div class="ttt-stat-row">
            <div class="ttt-stat">
              <span class="ttt-diamond d-win" aria-hidden="true"></span>
              <span class="ttt-stat-num" id="ttt-stat-win">0</span>
              <span class="ttt-stat-label">Siege</span>
            </div>
            <div class="ttt-stat">
              <span class="ttt-diamond d-draw" aria-hidden="true"></span>
              <span class="ttt-stat-num" id="ttt-stat-draw">0</span>
              <span class="ttt-stat-label">Remis</span>
            </div>
            <div class="ttt-stat">
              <span class="ttt-diamond d-loss" aria-hidden="true"></span>
              <span class="ttt-stat-num" id="ttt-stat-loss">0</span>
              <span class="ttt-stat-label">Niederlagen</span>
            </div>
          </div>
          <div class="ttt-stat-hint" id="ttt-stat-hint">Noch keine Runden gespielt.</div>
        </div>

        <div class="game-panel ttt-info">
          <h2>Spielregeln</h2>
          <ul>
            <li>Drei gleiche Zeichen in einer Reihe, Spalte oder Diagonale gewinnen.</li>
            <li>Du beginnst in Runde 1 – der Startspieler wechselt jede Runde.</li>
            <li><strong>Leicht:</strong> spielt zufällig. <strong>Mittel:</strong> taktisch, aber schlagbar. <strong>Schwer:</strong> perfekter Minimax – in 1 von 100 Runden patzt die KI aber komplett und spielt zufällig (Wurfrunde).</li>
            <li><strong>1v1 gegen Freunde:</strong> Fordere Freunde über 🎮 heraus (Freundeliste, Profil oder Tab oben). Der Herausforderer spielt X und beginnt.</li>
            <li>Jede beendete Runde wird gewertet: Punkte, XP und Achievements gibt es über die Plattform.</li>
          </ul>
        </div>
      </aside>
    </div>
    </div>

    <!-- 1v1 gegen Freund -->
    <div id="ttt-mode-vs" hidden>
      <section class="game-panel ttt-panel" aria-label="Tic-Tac-Toe 1v1">
        <div id="ttt-vs-lobby">
          <div class="ttt-status is-player">Fordere einen Freund zu einer Partie heraus</div>
          <div id="ttt-vs-friends" class="ttt-vs-list"></div>
          <h3 class="ttt-vs-sub">📤 Deine Herausforderungen</h3>
          <div id="ttt-vs-outgoing" class="ttt-vs-list"></div>
        </div>

        <div id="ttt-vs-login" hidden>
          <p class="text-muted" style="max-width:560px;">1v1-Partien laufen gegen Freunde – dafür musst du angemeldet sein.</p>
          <div class="flex gap-1">
            <a class="btn btn-primary" href="<?= url('login.php') ?>">Anmelden</a>
            <a class="btn btn-ghost" href="<?= url('register.php') ?>">Registrieren</a>
          </div>
        </div>

        <div id="ttt-vs-match" hidden>
          <div class="ttt-vs-bar" id="ttt-vs-bar"></div>
          <div class="ttt-status is-player" id="ttt-vs-status" aria-live="polite"></div>

          <div class="ttt-board" id="ttt-vs-board" aria-label="1v1 Spielbrett">
            <?php for ($i = 0; $i < 9; $i++): ?>
            <button type="button" class="ttt-cell" data-index="<?= $i ?>" aria-label="Feld <?= $i + 1 ?> – leer"></button>
            <?php endfor; ?>
          </div>

          <div class="ttt-board-actions">
            <button type="button" class="btn btn-ghost btn-sm" id="ttt-vs-resign">🏳️ Aufgeben</button>
            <button type="button" class="btn btn-ghost btn-sm" id="ttt-vs-lobby-btn">⬅ Zurück zur Auswahl</button>
          </div>

          <div class="ttt-result" id="ttt-vs-result" hidden>
            <div class="ttt-result-title" id="ttt-vs-result-title"></div>
            <div class="ttt-result-points" id="ttt-vs-result-points"></div>
            <div class="ttt-result-actions">
              <button type="button" class="btn btn-primary" id="ttt-vs-rematch">🔁 Revanche</button>
              <a class="btn btn-ghost" href="<?= url('games.php') ?>">📚 Zur Spieleübersicht</a>
            </div>
          </div>
        </div>
      </section>
    </div>
  </div>
</main>
<?php page_footer();
