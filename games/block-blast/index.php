<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'blockblast';
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

$blastUser = current_user();
$blastBest = $blastUser ? game_personal_best((int)$blastUser['id'], 'blockblast') : 0;

page_header([
    'title' => 'Block Blast – Nexus Arcade',
    'css'   => ['games/block-blast/style.css'],
    'js'    => ['games/block-blast/game.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-blast" id="blast-root" data-game-key="<?= e($gameKey) ?>"
       data-best="<?= (int)$blastBest ?>">

    <?php if (!current_user()): ?>
    <div class="guest-banner">🕵️ <strong>Gastmodus:</strong> Punkte und Spielstände werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</div>
    <?php endif; ?>

    <div class="game-topbar">
      <div>
        <h1>💥 <span class="grad">Block Blast</span></h1>
        <p class="blast-sub">Lege die drei Blöcke auf das 8×8-Feld und räume volle Reihen. Combos bringen extra Punkte!</p>
      </div>
      <div class="hud">
        <div class="hud-item"><span class="hud-label">Score</span><span class="hud-value" id="blast-score">0</span></div>
        <div class="hud-item"><span class="hud-label">Bestwert</span><span class="hud-value" id="blast-best"><?= (int)$blastBest ?></span></div>
        <div class="hud-item"><span class="hud-label">Reihen</span><span class="hud-value" id="blast-lines">0</span></div>
        <div class="hud-item"><span class="hud-label">Combo</span><span class="hud-value" id="blast-combo">–</span></div>
      </div>
    </div>

    <div class="blast-toolbar">
      <button type="button" id="blast-new" class="btn btn-secondary btn-sm">🔄 Neues Spiel</button>
      <button type="button" id="blast-finish" class="btn btn-ghost btn-sm" disabled>🏁 Runde beenden</button>
      <span class="blast-hint" id="blast-hint">Wähle unten einen Block und tippe auf das Spielfeld.</span>
    </div>

    <div class="blast-stage">
      <div class="blast-board-wrap">
        <div class="blast-board" id="blast-board" role="application" aria-label="Block-Blast-Spielfeld, 8 mal 8"></div>
        <div class="blast-float-layer" id="blast-floats" aria-hidden="true"></div>
      </div>

      <aside class="blast-side">
        <div class="blast-tray-head">
          <span>Deine Blöcke</span>
          <span class="blast-combo-badge" id="blast-combo-badge" hidden></span>
        </div>
        <div class="blast-tray" id="blast-tray" aria-label="Verfügbare Blöcke"></div>
        <p class="blast-tip">💡 Blöcke lassen sich ziehen oder antippen. Volle <strong>Reihen und Spalten</strong> verschwinden. Kein Block passt mehr? Dann ist die Runde vorbei.</p>
      </aside>
    </div>

    <!-- Overlay: Runde beendet -->
    <div class="blast-overlay" id="blast-overlay" hidden>
      <div class="blast-modal" role="dialog" aria-modal="true" aria-labelledby="blast-ov-title">
        <div class="blast-ov-icon" id="blast-ov-icon" aria-hidden="true">💥</div>
        <h2 id="blast-ov-title">Runde beendet</h2>
        <p class="blast-ov-sub" id="blast-ov-sub"></p>
        <div class="blast-ov-score" id="blast-ov-score">0</div>
        <div class="blast-ov-facts" id="blast-ov-facts"></div>
        <div class="alert alert-success" id="blast-ov-reward" hidden></div>
        <div class="blast-ov-actions" id="blast-ov-actions"></div>
      </div>
    </div>

  </div>
</main>
<?php page_footer(); ?>
