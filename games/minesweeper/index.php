<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'minesweeper';
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

$msUser = current_user();
$msBossOwned = $msUser && store_boss_unlocked((int)$msUser['id'], $game);
$msBests = minesweeper_personal_bests($msUser ? (int)$msUser['id'] : 0);
$msConfigs = minesweeper_configs();
$msBossCfg = $msConfigs['boss'];
$msInitial = (string)($_GET['difficulty'] ?? 'medium');
if (!in_array($msInitial, ['easy', 'medium', 'hard'], true)) $msInitial = 'medium';
$msBossRequested = (($_GET['boss'] ?? '') === '1') || (($_GET['difficulty'] ?? '') === 'boss');
if ($msBossRequested && $msBossOwned) $msInitial = 'boss';

// Steuerungswahl im gemeinsamen Einstellungs-Popover. Die Wahl selbst liegt
// im Browser und wird von game.js sofort angewendet – ohne Neuladen.
$msSettingsHtml = '<p class="game-settings-title">Steuerung</p>'
    . '<div role="radiogroup" aria-label="Steuerung">'
    . '<label class="game-setting-option"><input type="radio" name="ms-control" value="flag-mode" checked>'
    . '<span class="game-setting-text"><strong>Fahnenmodus</strong><small>Tippen deckt auf. Lange drücken oder Rechtsklick setzt eine Fahne.</small></span></label>'
    . '<label class="game-setting-option"><input type="radio" name="ms-control" value="tap-flag">'
    . '<span class="game-setting-text"><strong>Tippen = Fahne</strong><small>Einmal tippen setzt eine Fahne, doppelt tippen deckt auf.</small></span></label>'
    . '</div>'
    . '<p class="game-settings-hint">Gilt sofort – auch mitten in einer Runde.</p>';

page_header([
    'title' => 'Minesweeper – Nexus Arcade',
    'css'   => ['games/minesweeper/style.css'],
    'js'    => ['games/minesweeper/game.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-minesweeper" id="ms-root"
       data-game-key="<?= e($gameKey) ?>"
       data-bests="<?= json_attr($msBests) ?>"
       data-configs="<?= json_attr($msConfigs) ?>"
       data-initial-difficulty="<?= e($msInitial) ?>"
       data-boss-owned="<?= $msBossOwned ? '1' : '0' ?>"
       data-boss-requested="<?= $msBossRequested ? '1' : '0' ?>"
       <?= game_cosmetic_attrs($gameKey) ?>>
    <?= game_tools_bar($gameKey, $msSettingsHtml) ?>

    <?php if (!current_user()): ?>
    <div class="guest-banner"><?= icon("user", 14) ?> <strong>Gastmodus:</strong>
      Punkte und Bestzeiten werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</div>
    <?php endif; ?>

    <?php if ($msBossRequested && !$msBossOwned): ?>
    <div class="alert alert-info">
      <?= icon('lock', 14) ?> <strong>Boss-Modus:</strong> Das 30×16-Feld mit 99 Minen schaltest du im
      <a href="<?= url('shop.php?tab=boss') ?>">Shop</a> frei.
    </div>
    <?php endif; ?>

    <div class="game-topbar">
      <div>
        <h1><span class="game-title-art" aria-hidden="true"><?= game_art("minesweeper") ?></span> <?= e($game['name']) ?></h1>
        <p class="ms-sub">Decke alle sicheren Felder auf. Eine Mine beendet die Runde – die Bestzeit zählt.</p>
      </div>
      <div class="hud">
        <div class="hud-item"><span class="hud-label">Minen</span><span class="hud-value" id="ms-mines-left">10</span></div>
        <div class="hud-item"><span class="hud-label">Zeit</span><span class="hud-value" id="ms-time">0:00</span></div>
        <div class="hud-item"><span class="hud-label">Bestzeit</span><span class="hud-value" id="ms-best">0:00</span></div>
      </div>
    </div>

    <?= game_start_gate() ?>

    <div class="ms-toolbar">
      <button type="button" class="btn btn-primary btn-sm" id="ms-new"><?= icon("refresh", 13) ?> Neues Feld</button>
      <button type="button" class="btn btn-ghost btn-sm" id="ms-hint"><?= icon("info", 13) ?> <span id="ms-hint-text">Hinweis (3)</span></button>
      <button type="button" class="btn btn-ghost btn-sm" id="ms-flag-mode" aria-pressed="false">🚩 Fahnenmodus</button>
      <div class="difficulty-picker" id="ms-diff" role="group" aria-label="Schwierigkeit">
        <button type="button" class="diff-btn" data-diff="easy">Leicht</button>
        <button type="button" class="diff-btn active" data-diff="medium">Mittel</button>
        <button type="button" class="diff-btn" data-diff="hard">Schwer</button>
        <?php if (!empty($game['boss_enabled']) || $msBossOwned): ?>
          <?php if ($msBossOwned): ?>
          <button type="button" class="diff-btn" data-diff="boss">Boss</button>
          <?php else: ?>
          <a class="diff-btn" href="<?= url('shop.php?tab=boss') ?>" title="Boss-Modus im Shop freischalten"><?= icon("lock", 11) ?> Boss</a>
          <?php endif; ?>
        <?php endif; ?>
      </div>
      <span class="ms-boss-goal" id="ms-boss-goal" hidden>Boss-Feld: <strong><?= (int)$msBossCfg['cols'] ?>×<?= (int)$msBossCfg['rows'] ?></strong> · <strong><?= (int)$msBossCfg['mines'] ?></strong> Minen · Bestzeit zählt</span>
    </div>

    <div class="ms-layout">
      <section class="game-panel ms-panel" aria-label="Spielfeld">
        <div class="ms-board-wrap">
          <div class="ms-board" id="ms-board" role="grid" aria-label="Minenfeld"></div>
        </div>
        <p class="ms-status" id="ms-status" role="status" aria-live="polite">Wähle eine Stufe und decke das erste Feld auf.</p>
      </section>

      <aside class="ms-help">
        <h2 class="ms-help-title">So funktioniert's</h2>
        <ul class="ms-help-list">
          <li data-ms-help="flag-mode"><span><strong>Linksklick oder Tippen</strong> deckt ein Feld auf. Eine Zahl nennt die Minen in den acht Nachbarfeldern.</span></li>
          <li data-ms-help="flag-mode"><span><strong>Rechtsklick oder lange drücken</strong> setzt eine Fahne. Der Fahnenmodus macht Tippen auf dem Handy eindeutig.</span></li>
          <li data-ms-help="tap-flag" hidden><span><strong>Einmal tippen</strong> setzt oder entfernt eine Fahne. <strong>Doppelt tippen</strong> deckt das Feld auf.</span></li>
          <li data-ms-help="tap-flag" hidden><span><strong>Rechtsklick</strong> setzt ebenfalls Fahnen. Ein Doppeltipp auf eine offene Zahl deckt die Nachbarn auf.</span></li>
          <li><span>Ein Feld mit <strong>0</strong> öffnet alle verbundenen leeren Felder. Alle sicheren Felder zusammen gewinnen die Runde.</span></li>
          <li><span><strong>Hinweise:</strong> 3 pro Feld sind kostenlos. Danach kostet jeder Hinweis eine Tipp-Marke aus dem gemeinsamen Vorrat für Sudoku und Minesweeper – <a href="<?= url('shop.php?tab=hints') ?>">Tipp-Pakete im Punkte-Shop</a>. Bezahlte Tipps verbessern keine Bestzeit.</span></li>
          <li><span><strong>Boss:</strong> 30×16 Felder mit 99 Minen. Räume das Feld in unter 10 Minuten für den Meister-Erfolg.</span></li>
          <li><span>Deine Bestzeit wird je Stufe getrennt geführt. Ein Neues Feld startet sofort eine neue Runde.</span></li>
        </ul>
        <p class="ms-tip"><?= icon("info", 13) ?> Jede gewertete Runde wird serverseitig gegen das gespeicherte Feld geprüft.</p>
      </aside>
    </div>
  </div>
</main>
<?php page_footer(); ?>
