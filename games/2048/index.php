<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'g2048';
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

$g2048User = current_user();
$g2048Best = $g2048User ? game_personal_best((int)$g2048User['id'], 'g2048') : 0;

page_header([
    'title' => '2048 – Nexus Arcade',
    'css'   => ['games/2048/style.css'],
    'js'    => ['games/2048/game.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-2048" data-best="<?= (int)$g2048Best ?>">

    <?php if (!current_user()): ?>
    <div class="guest-banner">🕵️ <strong>Gastmodus:</strong> Punkte und Spielstände werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</div>
    <?php endif; ?>

    <div class="game-topbar">
      <div>
        <h1>🧊 2048</h1>
        <p class="text-muted mb-0" style="font-size:.9rem;">Verschiebe Kacheln mit den <strong>Pfeiltasten</strong>, <strong>WASD</strong> oder per <strong>Wisch-Geste</strong>. Gleiche Zahlen verschmelzen – Ziel: die 2048!</p>
      </div>
      <div class="hud">
        <div class="hud-item"><span class="hud-label">Score</span><span class="hud-value" id="hud-score">0</span></div>
        <div class="hud-item"><span class="hud-label">Bestwert</span><span class="hud-value" id="hud-best"><?= (int)$g2048Best ?></span></div>
        <div class="hud-item"><span class="hud-label">Zeit</span><span class="hud-value" id="hud-time">0:00</span></div>
      </div>
    </div>

    <div class="gp-actions">
      <button type="button" id="btn-new" class="btn btn-secondary btn-sm">🔄 Neues Spiel</button>
      <button type="button" id="btn-finish" class="btn btn-ghost btn-sm" disabled>🏁 Runde beenden</button>
    </div>

    <div class="gp-board-wrap">
      <!-- Hintergrund-Zellen -->
      <div class="gp-board" id="board">
        <?php for ($i = 0; $i < 16; $i++): ?><div class="gp-bg"></div><?php endfor; ?>
        <!-- Kachel-Ebene -->
        <div class="gp-tiles" id="tiles"></div>
      </div>

      <!-- Richtungs-Buttons (Mobile-Fallback) -->
      <div class="gp-dpad" id="dpad">
        <button type="button" data-dir="0" aria-label="Nach oben">▲</button>
        <button type="button" data-dir="3" aria-label="Nach links">◀</button>
        <button type="button" data-dir="2" aria-label="Nach unten">▼</button>
        <button type="button" data-dir="1" aria-label="Nach rechts">▶</button>
      </div>
    </div>

    <p class="text-muted center" style="font-size:.82rem;">Dein Spielstand wird automatisch gespeichert – du kannst jederzeit weitermachen.</p>

    <!-- Spiel-Vorbei-Overlay (Game Over / 2048 erreicht / Runde beendet) -->
    <div class="gp-result" id="overlay" hidden>
      <div class="gp-result-box">
        <div id="ov-icon" style="font-size:3rem;">🏁</div>
        <h2 id="ov-title">Runde beendet</h2>
        <p id="ov-sub" class="text-muted"></p>

        <div class="stats-grid" style="grid-template-columns:repeat(3,1fr);">
          <div class="stat-card"><span class="stat-label">Score</span><span class="stat-value" id="ov-score">0</span></div>
          <div class="stat-card"><span class="stat-label">Höchste Kachel</span><span class="stat-value" id="ov-tile">–</span></div>
          <div class="stat-card"><span class="stat-label">Zeit</span><span class="stat-value" id="ov-time">0:00</span></div>
        </div>

        <div id="ov-reward" class="alert alert-success mt-2" hidden></div>

        <div class="flex gap-1 mt-2" id="ov-actions" style="justify-content:center;"></div>
      </div>
    </div>

  </div>
</main>
<?php page_footer();
