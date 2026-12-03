<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'reversi';
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

page_header([
    'title' => 'Reversi – Nexus Arcade',
    'css'   => ['games/reversi/style.css'],
    'js'    => ['assets/js/versus.js', 'games/reversi/game.js', 'games/reversi/versus.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-reversi">
    <?php if (!current_user()): ?>
    <div class="guest-banner">🕵️ <strong>Gastmodus:</strong> Punkte werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</div>
    <?php endif; ?>

    <div class="game-topbar">
      <h1>⚫⚪ Reversi</h1>
      <div class="hud" id="rv-hud">
        <div class="hud-item">
          <span class="hud-label">Modus</span>
          <span class="hud-value" id="rv-hud-diff">Mittel</span>
        </div>
        <div class="hud-item">
          <span class="hud-label">Runde</span>
          <span class="hud-value" id="rv-hud-round">1</span>
        </div>
        <div class="hud-item">
          <span class="hud-label">Zug</span>
          <span class="hud-value" id="rv-hud-turn">–</span>
        </div>
      </div>
    </div>

    <div class="rv-modes" role="tablist" aria-label="Spielmodus">
      <button type="button" class="rv-mode-btn active" id="rv-tab-ai" role="tab" aria-selected="true">🤖 Gegen Computer</button>
      <button type="button" class="rv-mode-btn" id="rv-tab-vs" role="tab" aria-selected="false">👥 Gegen Freund (1v1)</button>
    </div>

    <!-- ================= Gegen Computer ================= -->
    <div id="rv-mode-ai">
      <div class="rv-layout">
        <section class="game-panel rv-panel" aria-label="Reversi Spielbrett">
          <div class="rv-diff-wrap">
            <span class="rv-diff-label">Schwierigkeit</span>
            <div class="diff-group" id="rv-diff-group" role="group" aria-label="Schwierigkeitsgrad wählen">
              <button type="button" class="diff-btn" data-diff="easy">Leicht</button>
              <button type="button" class="diff-btn active" data-diff="medium">Mittel</button>
              <button type="button" class="diff-btn" data-diff="hard">Schwer</button>
            </div>
          </div>

          <div class="rv-status is-player" id="rv-status" aria-live="polite">Du bist am Zug</div>

          <div class="rv-scorebar" aria-label="Steinestand">
            <span class="rv-score"><span class="rv-score-stone rv-stone-black" aria-hidden="true"></span>
              Du <span class="rv-score-sym" id="rv-sym-you">X</span> <b id="rv-count-you">2</b></span>
            <span class="rv-score-sep" aria-hidden="true">·</span>
            <span class="rv-score"><span class="rv-score-stone rv-stone-white" aria-hidden="true"></span>
              KI <span class="rv-score-sym" id="rv-sym-ai">O</span> <b id="rv-count-ai">2</b></span>
          </div>

          <div class="rv-board" id="rv-board" role="grid" aria-label="Spielbrett 8x8">
            <?php for ($i = 0; $i < 64; $i++): ?>
            <button type="button" class="rv-cell" data-index="<?= $i ?>" role="gridcell"
                    aria-label="Reihe <?= intdiv($i, 8) + 1 ?>, Spalte <?= ($i % 8) + 1 ?> – leer"></button>
            <?php endfor; ?>
          </div>

          <div class="rv-board-actions">
            <button type="button" class="btn btn-ghost btn-sm" id="rv-restart">🔄 Neu starten</button>
          </div>

          <div class="rv-result" id="rv-result" hidden>
            <div class="rv-result-title" id="rv-result-title">Sieg! 🎉</div>
            <div class="rv-result-points" id="rv-result-points"></div>
            <div class="rv-result-actions">
              <button type="button" class="btn btn-primary" id="rv-next">Nächste Runde</button>
              <button type="button" class="btn btn-ghost" id="rv-choose-diff">Schwierigkeit wählen</button>
              <a class="btn btn-ghost" href="<?= url('games.php') ?>">📚 Zur Spieleübersicht</a>
            </div>
          </div>
        </section>

        <aside class="rv-side">
          <div class="game-panel rv-stats">
            <h2>Sitzung</h2>
            <div class="rv-stat-row">
              <div class="rv-stat">
                <span class="rv-stat-icon" aria-hidden="true">🏆</span>
                <span class="rv-stat-num" id="rv-stat-win">0</span>
                <span class="rv-stat-label">Siege</span>
              </div>
              <div class="rv-stat">
                <span class="rv-stat-icon" aria-hidden="true">🤝</span>
                <span class="rv-stat-num" id="rv-stat-draw">0</span>
                <span class="rv-stat-label">Remis</span>
              </div>
              <div class="rv-stat">
                <span class="rv-stat-icon" aria-hidden="true">😔</span>
                <span class="rv-stat-num" id="rv-stat-loss">0</span>
                <span class="rv-stat-label">Niederlagen</span>
              </div>
            </div>
            <div class="rv-stat-hint" id="rv-stat-hint">Noch keine Runden gespielt.</div>
          </div>

          <div class="game-panel rv-info">
            <h2>Spielregeln</h2>
            <ul>
              <li>Setze einen Stein so, dass er gegnerische Steine zwischen deinen einschließt – waagerecht, senkrecht oder diagonal. Alle eingeschlossenen Steine werden umgedreht.</li>
              <li>Du spielst <strong>X</strong> (schwarz) und beginnst. Grün gepunktete Felder sind deine erlaubten Züge.</li>
              <li>Kann eine Seite nicht ziehen, setzt sie aus. Die Partie endet, wenn keine Seite mehr ziehen kann – es gewinnt, wer die meisten Steine hat.</li>
              <li><strong>Leicht:</strong> spielt oft zufällig. <strong>Mittel:</strong> achtet auf Ecken und Stellung. <strong>Schwer:</strong> rechnet vier Züge voraus.</li>
              <li><strong>1v1:</strong> fordere Freunde über die Lobby heraus. Der Herausforderer spielt X und beginnt.</li>
              <li>Jede beendete Runde wird serverseitig geprüft und gewertet.</li>
            </ul>
          </div>
        </aside>
      </div>
    </div>

    <!-- ================= 1v1 gegen Freund ================= -->
    <div id="rv-mode-vs" hidden>
      <section class="game-panel rv-panel" aria-label="Reversi 1v1">
        <div id="rv-vs-lobby">
          <div class="rv-status is-player">Fordere einen Freund zu einer Partie heraus</div>
          <div id="rv-vs-friends" class="rv-vs-list"></div>
          <h3 class="rv-vs-sub">📤 Deine Herausforderungen</h3>
          <div id="rv-vs-outgoing" class="rv-vs-list"></div>
        </div>

        <div id="rv-vs-login" hidden>
          <p class="text-muted" style="max-width:560px;">1v1-Partien laufen gegen Freunde – dafür musst du angemeldet sein.</p>
          <div class="flex gap-1">
            <a class="btn btn-primary" href="<?= url('login.php') ?>">Anmelden</a>
            <a class="btn btn-ghost" href="<?= url('register.php') ?>">Registrieren</a>
          </div>
        </div>

        <div id="rv-vs-match" hidden>
          <div class="rv-vs-bar" id="rv-vs-bar"></div>
          <div class="rv-status is-player" id="rv-vs-status" aria-live="polite"></div>

          <div class="rv-scorebar" id="rv-vs-scorebar" aria-label="Steinestand"></div>

          <div class="rv-board" id="rv-vs-board" role="grid" aria-label="1v1-Spielbrett 8x8">
            <?php for ($i = 0; $i < 64; $i++): ?>
            <button type="button" class="rv-cell" data-index="<?= $i ?>" role="gridcell"
                    aria-label="Reihe <?= intdiv($i, 8) + 1 ?>, Spalte <?= ($i % 8) + 1 ?> – leer"></button>
            <?php endfor; ?>
          </div>

          <div class="rv-board-actions">
            <button type="button" class="btn btn-ghost btn-sm" id="rv-vs-resign">🏳️ Aufgeben</button>
            <button type="button" class="btn btn-ghost btn-sm" id="rv-vs-lobby-btn">⬅ Zurück zur Auswahl</button>
          </div>

          <div class="rv-result" id="rv-vs-result" hidden>
            <div class="rv-result-title" id="rv-vs-result-title"></div>
            <div class="rv-result-points" id="rv-vs-result-points"></div>
            <div class="rv-result-actions">
              <button type="button" class="btn btn-primary" id="rv-vs-rematch">🔁 Revanche</button>
              <a class="btn btn-ghost" href="<?= url('games.php') ?>">📚 Zur Spieleübersicht</a>
            </div>
          </div>
        </div>
      </section>
    </div>
  </div>
</main>
<?php page_footer();
