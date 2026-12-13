<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'sudoku';
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);
$hintMarks = current_user() ? store_consumable_quantity((int)current_user()['id'], 'hint') : 0;
$bossOwned = current_user() && store_boss_unlocked((int)current_user()['id'], $game);

page_header([
    'title' => 'Sudoku – Nexus Arcade',
    'css'   => ['games/sudoku/style.css'],
    'js'    => ['games/sudoku/game.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-sudoku" <?= game_cosmetic_attrs($gameKey) ?>>
    <?= game_cosmetic_link($gameKey) ?>

    <?php if (!current_user()): ?>
    <div class="guest-banner"><?= icon("user", 14) ?> <strong>Gastmodus:</strong> Punkte und Spielstände werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</div>
    <?php endif; ?>

    <div class="game-topbar">
      <div>
        <h1><span class="game-title-art" aria-hidden="true"><?= game_art("sudoku") ?></span> Sudoku</h1>
        <p class="text-muted mb-0" style="font-size:.9rem;">Fülle das Gitter so, dass in jeder Zeile, Spalte und jedem 3×3-Block jede Zahl 1–9 genau einmal vorkommt.</p>
      </div>
    </div>

    <?= game_start_gate() ?>

    <section class="game-panel gp-sudoku-panel" aria-label="Spielfeld">
      <div class="gp-sudoku-layout">
        <!-- HUD: Zeit, Fehler, Hinweise -->
        <div class="hud gp-sudoku-hud">
          <div class="hud-item"><span class="hud-label">Zeit</span><span class="hud-value" id="hud-time">0:00</span></div>
          <div class="hud-item"><span class="hud-label">Fehler</span><span class="hud-value" id="hud-errors">0</span></div>
          <div class="hud-item"><span class="hud-label">Hinweise</span><span class="hud-value" id="hud-hints">3</span></div>
        </div>

        <!-- Schwierigkeit + Aktionen -->
        <div class="gp-toolbar">
          <div class="difficulty-picker" id="diff-picker" role="group" aria-label="Schwierigkeit">
            <button type="button" class="diff-btn active" data-diff="easy">Leicht</button>
            <button type="button" class="diff-btn" data-diff="medium">Mittel</button>
            <button type="button" class="diff-btn" data-diff="hard">Schwer</button>
            <?php if (!empty($game['boss_enabled']) || $bossOwned): ?>
              <?php if ($bossOwned): ?>
              <button type="button" class="diff-btn" data-diff="boss">Boss</button>
              <?php else: ?>
              <a class="diff-btn" href="<?= url('shop.php?tab=boss') ?>" title="Boss-Modus im Shop freischalten"><?= icon("lock", 11) ?> Boss</a>
              <?php endif; ?>
            <?php endif; ?>
          </div>
          <div class="gp-toolbar-actions">
            <button type="button" id="btn-new" class="btn btn-secondary btn-sm"><?= icon("refresh", 13) ?> Neues Rätsel</button>
            <button type="button" id="btn-pause" class="btn btn-ghost btn-sm"><?= icon("pause", 13) ?> Pause</button>
            <button type="button" id="btn-notes" class="btn btn-ghost btn-sm" aria-pressed="false">Notizen</button>
            <button type="button" id="btn-hint" class="btn btn-ghost btn-sm" data-marks="<?= (int)$hintMarks ?>"><span><?= icon("info", 13) ?> Hinweis (<span id="hint-left">3</span>)</span></button>
          </div>
        </div>

        <!-- Brett -->
        <div class="gp-board-wrap">
          <div class="gp-board" id="board" role="group" tabindex="0" aria-label="Sudoku-Spielfeld – Pfeiltasten navigieren, 1 bis 9 setzen"></div>

          <!-- Pause-Overlay -->
          <div class="gp-pause" id="pause-overlay" hidden>
            <div class="gp-pause-box">
              <div style="font-size:3rem;"><?= icon("pause", 40) ?></div>
              <h3>Pausiert</h3>
              <p class="text-muted">Der Timer steht – dein Spielstand ist sicher.</p>
              <button type="button" id="btn-resume" class="btn btn-primary"><?= icon("play", 12) ?> Weiter spielen</button>
            </div>
          </div>
        </div>

        <!-- Nummern-Pad: Zähler zeigt, wie viele Ziffern noch fehlen -->
        <div class="gp-numpad" id="numpad">
          <button type="button" class="gp-num" data-num="1">1<span class="gp-num-left" aria-hidden="true"></span></button>
          <button type="button" class="gp-num" data-num="2">2<span class="gp-num-left" aria-hidden="true"></span></button>
          <button type="button" class="gp-num" data-num="3">3<span class="gp-num-left" aria-hidden="true"></span></button>
          <button type="button" class="gp-num" data-num="4">4<span class="gp-num-left" aria-hidden="true"></span></button>
          <button type="button" class="gp-num" data-num="5">5<span class="gp-num-left" aria-hidden="true"></span></button>
          <button type="button" class="gp-num" data-num="6">6<span class="gp-num-left" aria-hidden="true"></span></button>
          <button type="button" class="gp-num" data-num="7">7<span class="gp-num-left" aria-hidden="true"></span></button>
          <button type="button" class="gp-num" data-num="8">8<span class="gp-num-left" aria-hidden="true"></span></button>
          <button type="button" class="gp-num" data-num="9">9<span class="gp-num-left" aria-hidden="true"></span></button>
          <button type="button" class="gp-num gp-num-erase" data-num="0">⌫</button>
        </div>

        <aside class="gp-help gp-sudoku-help">
          <h2 class="gp-sudoku-help-title">So funktioniert's</h2>
          <ul class="gp-sudoku-help-list">
            <li>Jede Zahl von <strong>1–9</strong> steht genau einmal in jeder Reihe, Spalte und jedem 3×3-Block.</li>
            <li><strong>1–9</strong> setzt eine Zahl, <strong>0/Backspace</strong> löscht, die <strong>Pfeiltasten</strong> wechseln das Feld. Richtig gesetzte Zahlen sind gesperrt.</li>
            <li>Dein Spielstand wird automatisch gespeichert. Nach den 3 kostenlosen Hinweisen gibt es <a href="<?= url('shop.php?tab=hints') ?>">Tipp-Pakete im Punkte-Shop</a>.</li>
          </ul>
        </aside>
      </div>
    </section>

  </div>
</main>
<?php page_footer();
