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
  <div class="container game-shell gp-memory" <?= game_cosmetic_attrs($gameKey) ?>>
    <?= game_cosmetic_link($gameKey) ?>
    <?php if (!current_user()): ?>
    <div class="guest-banner"><?= icon("user", 14) ?> <strong>Gastmodus:</strong> Punkte werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</div>
    <?php endif; ?>

    <!-- ============================================================
         Titelzeile
         ============================================================ -->
    <div class="game-topbar">
      <div>
        <h1><span class="game-title-art" aria-hidden="true"><?= game_art("memory") ?></span> Memory</h1>
        <p class="gp-memory-sub">Finde alle Kartenpaare – mit so wenigen Zügen wie möglich!</p>
      </div>
    </div>

    <!-- ============================================================
         Setup: Kartenset + Schwierigkeit + Start-Button
         ============================================================ -->
    <div class="mem-main">
    <section id="gpMemSetup" class="game-panel gp-memory-setup" aria-label="Spiel-Einstellungen">
      <div class="gp-setup-grid">
        <div class="gp-setup-block">
          <span class="gp-setup-label">Kartenset</span>
          <div class="gp-chips" id="gpSetChips" role="group" aria-label="Kartenset auswählen">
            <button type="button" class="gp-chip is-active" data-set="animals">Tiere</button>
            <button type="button" class="gp-chip" data-set="space"><?= icon('spark', 14) ?> Weltraum</button>
            <button type="button" class="gp-chip" data-set="food">Essen</button>
          </div>
        </div>

        <div class="gp-setup-block">
          <span class="gp-setup-label">Schwierigkeit</span>
          <div class="gp-chips" id="gpDiffChips" role="group" aria-label="Schwierigkeit auswählen">
            <button type="button" class="gp-chip is-active" data-diff="easy">Leicht · 4×4</button>
            <button type="button" class="gp-chip" data-diff="medium">Mittel · 6×4</button>
            <button type="button" class="gp-chip" data-diff="hard">Schwer · 6×6</button>
          </div>
        </div>
      </div>

      <div class="gp-setup-actions">
        <button type="button" id="gpStartBtn" class="btn btn-primary btn-lg"><?= icon('play', 16) ?> Spiel starten</button>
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
          <button type="button" id="gpChangeSettings" class="btn btn-ghost btn-sm"><?= icon('settings', 15) ?> Einstellungen ändern</button>
        </div>
      </div>
    </section>
    </div>

    <aside class="mem-side">
      <h2 class="mem-side-title">So funktioniert's</h2>
      <ul class="mem-rules">
        <li><span>Decke zwei Karten auf. Gleiche Motive bleiben offen, verschiedene Karten drehen sich wieder um.</span></li>
        <li><span>Finde alle Paare mit so wenigen Zügen wie möglich – jeder Zug zählt zwei aufgedeckte Karten.</span></li>
        <li><span>Die Zeit läuft ab dem ersten Zug. Weniger Züge und weniger Zeit bringen mehr Punkte.</span></li>
        <li><span>Leicht ist 4×4, Mittel 6×4 und Schwer 6×6. Jedes Kartenset hat eigene Motive.</span></li>
        <li><span>Dein Ergebnis wird gespeichert und zählt für die Rangliste.</span></li>
      </ul>
      <p class="mem-tip"><?= icon("info", 13) ?> Tipp: Präge dir die Positionen ein, auch wenn ein Paar nicht passt.</p>
    </aside>

  </div>
</main>
<?php page_footer();
