<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'memory';
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

page_header([
    'title' => 'Memory – Nexus Arcade',
    'css'   => ['games/memory/style.css'],
    'js'    => ['games/memory/game.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-memory">
    <?php if (!current_user()): ?>
    <div class="guest-banner">🕵️ <strong>Gastmodus:</strong> Punkte werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</div>
    <?php endif; ?>

    <!-- ============================================================
         Titelzeile
         ============================================================ -->
    <div class="game-topbar">
      <div>
        <h1 class="gp-memory-title">🧠 <span class="grad">Memory</span></h1>
        <p class="gp-memory-sub">Finde alle Kartenpaare – mit so wenigen Zügen wie möglich!</p>
      </div>
    </div>

    <!-- ============================================================
         Setup: Kartenset + Schwierigkeit + Start-Button
         ============================================================ -->
    <section id="gpMemSetup" class="game-panel gp-memory-setup" aria-label="Spiel-Einstellungen">
      <div class="gp-setup-grid">
        <div class="gp-setup-block">
          <span class="gp-setup-label">🃏 Kartenset</span>
          <div class="gp-chips" id="gpSetChips" role="group" aria-label="Kartenset auswählen">
            <button type="button" class="gp-chip is-active" data-set="animals">🐱 Tiere</button>
            <button type="button" class="gp-chip" data-set="space">🚀 Weltraum</button>
            <button type="button" class="gp-chip" data-set="food">🍕 Essen</button>
          </div>
        </div>

        <div class="gp-setup-block">
          <span class="gp-setup-label">🎚️ Schwierigkeit</span>
          <div class="gp-chips" id="gpDiffChips" role="group" aria-label="Schwierigkeit auswählen">
            <button type="button" class="gp-chip is-active" data-diff="easy">🟢 Leicht · 4×4</button>
            <button type="button" class="gp-chip" data-diff="medium">🟡 Mittel · 6×4</button>
            <button type="button" class="gp-chip" data-diff="hard">🔴 Schwer · 6×6</button>
          </div>
        </div>
      </div>

      <div class="gp-setup-actions">
        <button type="button" id="gpStartBtn" class="btn btn-primary btn-lg">🎮 Spiel starten</button>
        <div class="gp-setup-meta">
          <p class="gp-setup-info" id="gpSetupInfo">16 Karten · 8 Paare</p>
          <p class="gp-setup-hint" id="gpSetupHint"></p>
        </div>
      </div>
    </section>

    <!-- ============================================================
         Spielfeld mit HUD
         ============================================================ -->
    <section id="gpMemGame" class="game-panel gp-memory-game" hidden aria-label="Spielfeld">
      <div class="gp-memory-layout">
        <!-- HUD: Zeit, Züge, gefundene Paare, Modus -->
        <div class="hud gp-memory-hud">
          <div class="hud-item">
            <span class="hud-label">Zeit</span>
            <span class="hud-value" id="gpHudTime">0:00</span>
          </div>
          <div class="hud-item">
            <span class="hud-label">Züge</span>
            <span class="hud-value" id="gpHudMoves">0</span>
          </div>
          <div class="hud-item gp-hud-pairs">
            <span class="hud-label">Paare</span>
            <span class="hud-value" id="gpHudPairs">0/8</span>
            <span class="gp-pair-bar" aria-hidden="true"><span class="gp-pair-fill" id="gpHudPairFill"></span></span>
          </div>
          <div class="hud-item gp-hud-mode">
            <span class="hud-label">Modus</span>
            <span class="hud-value gp-hud-mode-value" id="gpHudMode" title="Modus">
              <span class="gp-mode-full">–</span><span class="gp-mode-short" aria-hidden="true">–</span>
            </span>
          </div>
        </div>

        <!-- Karten-Grid (Spaltenzahl steuert data-cols via CSS) -->
        <div class="gp-memory-board">
          <div class="gp-memory-grid" id="gpMemGrid" data-cols="4" aria-label="Memory-Spielfeld"></div>
        </div>

        <div class="gp-memory-foot">
          <button type="button" id="gpChangeSettings" class="btn btn-ghost btn-sm">⚙️ Einstellungen ändern</button>
        </div>
      </div>
    </section>

    <!-- ============================================================
         Ergebnis-Overlay (Sieg)
         ============================================================ -->
    <div id="gpMemOverlay" class="gp-memory-overlay" hidden>
      <div class="gp-memory-overlay-box" role="dialog" aria-modal="true" aria-labelledby="gpWinTitle">
        <div class="gp-win-icon" aria-hidden="true">🎉</div>
        <h2 id="gpWinTitle" class="gp-win-title">Alle Paare gefunden!</h2>

        <div class="gp-win-stats">
          <div class="gp-win-stat">
            <span class="gp-win-stat-label">Zeit</span>
            <strong class="gp-win-stat-value" id="gpWinTime">0:00</strong>
          </div>
          <div class="gp-win-stat">
            <span class="gp-win-stat-label">Züge</span>
            <strong class="gp-win-stat-value" id="gpWinMoves">0</strong>
          </div>
          <div class="gp-win-stat">
            <span class="gp-win-stat-label">Paare</span>
            <strong class="gp-win-stat-value" id="gpWinPairs">0/8</strong>
          </div>
        </div>

        <!-- Belohnungen (nur bei gewerteter Runde sichtbar) -->
        <div id="gpWinReward" class="gp-win-reward" hidden>
          <div class="gp-win-points" id="gpWinPoints"></div>
          <div class="gp-win-badges" id="gpWinBadges"></div>
        </div>

        <p class="gp-win-note" id="gpWinNote"></p>

        <div class="gp-win-actions">
          <button type="button" id="gpPlayAgain" class="btn btn-primary">🔁 Nochmal spielen</button>
          <button type="button" id="gpBackToSetup" class="btn btn-ghost">⚙️ Einstellungen ändern</button>
          <a class="btn btn-ghost" href="<?= url('games.php') ?>">📚 Zur Spieleübersicht</a>
        </div>
      </div>
    </div>
  </div>
</main>
<?php page_footer();
