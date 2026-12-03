<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'connect-four';
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

page_header([
    'title' => 'Vier gewinnt – Nexus Arcade',
    'css'   => ['games/connect-four/style.css'],
    'js'    => ['assets/js/versus.js', 'games/connect-four/game.js', 'games/connect-four/versus.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-connectfour">
    <?php if (!current_user()): ?>
    <div class="guest-banner">🕵️ <strong>Gastmodus:</strong> Punkte werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</div>
    <?php endif; ?>

    <!-- Kopfzeile: Titel + HUD (Modus, Runde, Zug) -->
    <div class="game-topbar">
      <h1>🔴🟡 Vier gewinnt</h1>
      <div class="hud">
        <div class="hud-item">
          <span class="hud-label">Modus</span>
          <span class="hud-value" id="cf-hud-diff">Mittel</span>
        </div>
        <div class="hud-item">
          <span class="hud-label">Runde</span>
          <span class="hud-value" id="cf-hud-round">1</span>
        </div>
        <div class="hud-item">
          <span class="hud-label">Zug</span>
          <span class="hud-value" id="cf-hud-turn">–</span>
        </div>
      </div>
    </div>

    <!-- Modus-Wahl -->
    <div class="cf-modes" role="tablist" aria-label="Spielmodus">
      <button type="button" class="cf-mode-btn active" id="cf-tab-ai" role="tab" aria-selected="true">🤖 Gegen Computer</button>
      <button type="button" class="cf-mode-btn" id="cf-tab-vs" role="tab" aria-selected="false">👥 Gegen Freund (1v1)</button>
    </div>

    <div id="cf-mode-ai">
    <div class="cf-layout">
      <!-- Spielbereich: Schwierigkeit, Status, Brett, Ergebnis -->
      <section class="game-panel cf-panel" aria-label="Vier gewinnt Spielbrett">
        <div class="cf-diff-wrap" id="cf-diff-wrap">
          <span class="cf-diff-label">Schwierigkeit</span>
          <div class="diff-group" id="cf-diff-group" role="group" aria-label="Schwierigkeitsgrad wählen">
            <button type="button" class="diff-btn" data-diff="easy">Leicht</button>
            <button type="button" class="diff-btn active" data-diff="medium">Mittel</button>
            <button type="button" class="diff-btn" data-diff="hard">Schwer</button>
          </div>
        </div>

        <div class="cf-daily-banner" id="cf-daily-banner" hidden>
          🔥 <strong>Tages-Challenge</strong> – ein Versuch pro Tag, die Stufe ist vorgegeben.
          <a href="<?= url('daily.php?game=connect-four') ?>">Zur Tagesrangliste</a>
        </div>

        <div class="cf-status is-player" id="cf-status" aria-live="polite">Du bist am Zug</div>

        <!-- Einwurf-Leiste: eine Taste pro Spalte -->
        <div class="cf-dropbar" id="cf-dropbar" role="group" aria-label="Spalte wählen">
          <?php for ($c = 0; $c < 7; $c++): ?>
          <button type="button" class="cf-drop" data-col="<?= $c ?>" aria-label="Stein in Spalte <?= $c + 1 ?> werfen">▼</button>
          <?php endfor; ?>
        </div>

        <div class="cf-board" id="cf-board" aria-label="Spielbrett 7x6">
          <?php for ($i = 0; $i < 42; $i++): ?>
          <button type="button" class="cf-cell" data-index="<?= $i ?>" data-col="<?= $i % 7 ?>" aria-label="Spalte <?= ($i % 7) + 1 ?>, Reihe <?= intdiv($i, 7) + 1 ?> – leer"></button>
          <?php endfor; ?>
        </div>

        <div class="cf-board-actions">
          <button type="button" class="btn btn-ghost btn-sm" id="cf-restart">🔄 Neu starten</button>
        </div>

        <div class="cf-legend" id="cf-legend">Du: <b class="you">X</b> · KI: <b class="ki">O</b></div>

        <!-- Inline-Ergebnispanel (wird am Rundenende eingeblendet) -->
        <div class="cf-result" id="cf-result" hidden>
          <div class="cf-result-title" id="cf-result-title">Sieg! 🎉</div>
          <div class="cf-result-points" id="cf-result-points"></div>
          <div class="cf-result-actions">
            <button type="button" class="btn btn-primary" id="cf-next">Nächste Runde</button>
            <button type="button" class="btn btn-ghost" id="cf-choose-diff">Schwierigkeit wählen</button>
            <a class="btn btn-ghost" id="cf-daily-link" href="<?= url('daily.php?game=connect-four') ?>" hidden>🏆 Tagesrangliste</a>
            <a class="btn btn-ghost" href="<?= url('games.php') ?>">📚 Zur Spieleübersicht</a>
          </div>
        </div>
      </section>

      <!-- Seitenleiste: Sitzungsstatistik + Regeln -->
      <aside class="cf-side">
        <div class="game-panel cf-stats">
          <h2>Sitzung</h2>
          <div class="cf-stat-row">
            <div class="cf-stat">
              <span class="cf-diamond d-win" aria-hidden="true"></span>
              <span class="cf-stat-num" id="cf-stat-win">0</span>
              <span class="cf-stat-label">Siege</span>
            </div>
            <div class="cf-stat">
              <span class="cf-diamond d-draw" aria-hidden="true"></span>
              <span class="cf-stat-num" id="cf-stat-draw">0</span>
              <span class="cf-stat-label">Remis</span>
            </div>
            <div class="cf-stat">
              <span class="cf-diamond d-loss" aria-hidden="true"></span>
              <span class="cf-stat-num" id="cf-stat-loss">0</span>
              <span class="cf-stat-label">Niederlagen</span>
            </div>
          </div>
          <div class="cf-stat-hint" id="cf-stat-hint">Noch keine Runden gespielt.</div>
        </div>

        <div class="game-panel cf-info">
          <h2>Spielregeln</h2>
          <ul>
            <li>Wer zuerst vier eigene Steine waagerecht, senkrecht oder diagonal verbindet, gewinnt.</li>
            <li>Steine fallen immer auf das tiefste freie Feld der gewählten Spalte.</li>
            <li>Du spielst <strong>X</strong> (gelb) und beginnst – die KI antwortet mit <strong>O</strong> (rot).</li>
            <li><strong>Leicht:</strong> patzt oft. <strong>Mittel:</strong> rechnet vier Züge voraus. <strong>Schwer:</strong> rechnet sieben Züge voraus und gewinnt, wenn es möglich ist.</li>
            <li><strong>1v1 gegen Freunde:</strong> fordere Freunde über 🎮 heraus (Freundesliste, Profil oder Tab oben). Der Herausforderer spielt X und beginnt.</li>
            <li>Brett voll, aber niemand vier in einer Reihe? Dann ist Remis.</li>
            <li>Jede beendete Runde wird serverseitig geprüft und gewertet.</li>
          </ul>
        </div>
      </aside>
    </div>
    </div>

    <!-- 1v1 gegen Freund -->
    <div id="cf-mode-vs" hidden>
      <section class="game-panel cf-panel" aria-label="Vier gewinnt 1v1">
        <div id="cf-vs-lobby">
          <div class="cf-status is-player">Fordere einen Freund zu einer Partie heraus</div>
          <div id="cf-vs-friends" class="cf-vs-list"></div>
          <h3 class="cf-vs-sub">📤 Deine Herausforderungen</h3>
          <div id="cf-vs-outgoing" class="cf-vs-list"></div>
        </div>

        <div id="cf-vs-login" hidden>
          <p class="text-muted" style="max-width:560px;">1v1-Partien laufen gegen Freunde – dafür musst du angemeldet sein.</p>
          <div class="flex gap-1">
            <a class="btn btn-primary" href="<?= url('login.php') ?>">Anmelden</a>
            <a class="btn btn-ghost" href="<?= url('register.php') ?>">Registrieren</a>
          </div>
        </div>

        <div id="cf-vs-match" hidden>
          <div class="cf-vs-bar" id="cf-vs-bar"></div>
          <div class="cf-status is-player" id="cf-vs-status" aria-live="polite"></div>

          <div class="cf-dropbar" id="cf-vs-dropbar" role="group" aria-label="Spalte wählen">
            <?php for ($c = 0; $c < 7; $c++): ?>
            <button type="button" class="cf-drop" data-col="<?= $c ?>" aria-label="Stein in Spalte <?= $c + 1 ?> werfen">▼</button>
            <?php endfor; ?>
          </div>

          <div class="cf-board" id="cf-vs-board" aria-label="1v1 Spielbrett 7x6">
            <?php for ($i = 0; $i < 42; $i++): ?>
            <button type="button" class="cf-cell" data-index="<?= $i ?>" data-col="<?= $i % 7 ?>" aria-label="Spalte <?= ($i % 7) + 1 ?>, Reihe <?= intdiv($i, 7) + 1 ?> – leer"></button>
            <?php endfor; ?>
          </div>

          <div class="cf-board-actions">
            <button type="button" class="btn btn-ghost btn-sm" id="cf-vs-resign">🏳️ Aufgeben</button>
            <button type="button" class="btn btn-ghost btn-sm" id="cf-vs-lobby-btn">⬅ Zurück zur Auswahl</button>
          </div>

          <div class="cf-result" id="cf-vs-result" hidden>
            <div class="cf-result-title" id="cf-vs-result-title"></div>
            <div class="cf-result-points" id="cf-vs-result-points"></div>
            <div class="cf-result-actions">
              <button type="button" class="btn btn-primary" id="cf-vs-rematch">🔁 Revanche</button>
              <a class="btn btn-ghost" href="<?= url('games.php') ?>">📚 Zur Spieleübersicht</a>
            </div>
          </div>
        </div>
      </section>
    </div>
  </div>
</main>
<?php page_footer();
