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
    'js'    => ['assets/js/game-effects.js', 'games/2048/game.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-2048" data-best="<?= (int)$g2048Best ?>" <?= game_cosmetic_attrs($gameKey) ?>>
    <?= game_tools_bar($gameKey) ?>

    <?php if (!current_user()): ?>
    <div class="guest-banner"><?= icon("user", 14) ?> <strong>Gastmodus:</strong> Punkte und Spielstände werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</div>
    <?php endif; ?>

    <div class="game-topbar">
      <div>
        <h1><span class="game-title-art" aria-hidden="true"><?= game_art("g2048") ?></span> 2048</h1>
        <p class="text-muted mb-0" style="font-size:.9rem;">Erreiche die Kachel <strong>2048</strong> – mit Pfeiltasten, WASD oder Wisch-Geste.</p>
      </div>
      <div class="hud">
        <div class="hud-item"><span class="hud-label">Score</span><span class="hud-value" id="hud-score">0</span></div>
        <div class="hud-item"><span class="hud-label">Bestwert</span><span class="hud-value" id="hud-best"><?= (int)$g2048Best ?></span></div>
        <div class="hud-item"><span class="hud-label">Zeit</span><span class="hud-value" id="hud-time">0:00</span></div>
      </div>
    </div>

    <?= game_start_gate() ?>

    <div class="g2048-play">
    <div class="gp-actions">
      <button type="button" id="btn-new" class="btn btn-secondary btn-sm"><?= icon("refresh", 13) ?> Neues Spiel</button>
      <button type="button" id="btn-finish" class="btn btn-ghost btn-sm" disabled><?= icon("check", 13) ?> Runde beenden</button>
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
        <button type="button" data-dir="1" aria-label="Nach rechts"><?= icon("play", 12) ?></button>
      </div>
    </div>

    <p class="text-muted center" style="font-size:.82rem;">Dein Spielstand wird automatisch gespeichert – du kannst jederzeit weitermachen.</p>
    </div>

    <aside class="g2048-side">
      <h2 class="g2048-side-title">So funktioniert's</h2>
      <ul class="g2048-rules">
        <li><span>Verschiebe alle Kacheln mit den <strong>Pfeiltasten</strong>, <strong>WASD</strong> oder per <strong>Wisch-Geste</strong>.</span></li>
        <li><span>Zwei gleiche Zahlen verschmelzen zu ihrer Summe. Nach jedem Zug erscheint eine neue <strong>2</strong> oder <strong>4</strong>.</span></li>
        <li><span>Für jede Verschmelzung gibt es Punkte. Ziel ist die Kachel <strong>2048</strong> – weiterspielen geht danach weiter.</span></li>
        <li><span>Passt kein Zug mehr, ist die Runde vorbei. Dein Spielstand wird automatisch gespeichert.</span></li>
      </ul>
      <p class="g2048-tip"><?= icon("info", 13) ?> Die Richtungstasten unter dem Feld zeigen auf dem Handy dieselben Züge.</p>
    </aside>

  </div>
</main>
<?php page_footer();
