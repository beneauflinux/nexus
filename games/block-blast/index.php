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
    'js'    => ['assets/js/game-effects.js', 'games/block-blast/game.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-blast" id="blast-root" data-game-key="<?= e($gameKey) ?>"
       data-e2e="<?= getenv('NEXUS_E2E') === '1' ? '1' : '0' ?>"
       data-best="<?= (int)$blastBest ?>" <?= game_cosmetic_attrs($gameKey) ?>>
    <?= game_tools_bar($gameKey) ?>

    <?php if (!current_user()): ?>
    <div class="guest-banner"><?= icon("user", 14) ?> <strong>Gastmodus:</strong> Punkte und Spielstände werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</div>
    <?php endif; ?>

    <div class="game-topbar">
      <div>
        <h1><span class="game-title-art" aria-hidden="true"><?= game_art("blockblast") ?></span> Block Blast</h1>
        <p class="blast-sub">Lege die drei Blöcke auf das 8×8-Feld und räume volle Reihen. Combos bringen extra Punkte!</p>
      </div>
      <div class="hud">
        <div class="hud-item"><span class="hud-label">Score</span><span class="hud-value" id="blast-score">0</span></div>
        <div class="hud-item"><span class="hud-label">Bestwert</span><span class="hud-value" id="blast-best"><?= (int)$blastBest ?></span></div>
        <div class="hud-item"><span class="hud-label">Reihen</span><span class="hud-value" id="blast-lines">0</span></div>
        <div class="hud-item"><span class="hud-label">Combo</span><span class="hud-value" id="blast-combo">–</span></div>
      </div>
    </div>

    <?= game_start_gate() ?>

    <div class="blast-toolbar">
      <button type="button" id="blast-new" class="btn btn-secondary btn-sm"><?= icon("refresh", 13) ?> Neues Spiel</button>
      <button type="button" id="blast-finish" class="btn btn-ghost btn-sm" disabled><?= icon("check", 13) ?> Runde beenden</button>
      <span class="blast-hint" id="blast-hint">Wähle unten einen Block und tippe auf das Spielfeld.</span>
    </div>

    <div class="blast-stage">
      <div class="blast-board-wrap">
        <div class="blast-board" id="blast-board" role="application" aria-label="Block-Blast-Spielfeld, 8 mal 8"></div>
        <div class="blast-fx" id="blast-fx" aria-hidden="true"></div>
        <div class="blast-float-layer" id="blast-floats" aria-hidden="true"></div>
      </div>

      <aside class="blast-side">
        <div class="blast-tray-head">
          <span>Deine Blöcke</span>
          <span class="blast-combo-badge" id="blast-combo-badge" hidden></span>
        </div>
        <div class="blast-tray" id="blast-tray" aria-label="Verfügbare Blöcke"></div>
        <div class="blast-side-help">
          <h2 class="blast-side-title">So funktioniert's</h2>
          <ul class="blast-rules">
            <li>Du bekommst <strong>drei Blöcke</strong> pro Runde. Zieh sie auf das Feld oder tippe erst den Block, dann das Zielfeld an.</li>
            <li>Volle <strong>Reihen und Spalten</strong> verschwinden und geben Punkte. Mehrere gleichzeitig geräumt ergeben einen <strong>Combo</strong>-Bonus.</li>
            <li>Jeder platzierte Block zählt Punkte. Passt kein Block mehr auf das 8×8-Feld, endet die Runde.</li>
            <li><strong>Neues Spiel</strong> startet eine frische Runde, <strong>Runde beenden</strong> beendet sie vorzeitig. Angemeldet wird dein Bestwert gespeichert.</li>
          </ul>
        </div>
      </aside>
    </div>

  </div>
</main>
<?php page_footer(); ?>
