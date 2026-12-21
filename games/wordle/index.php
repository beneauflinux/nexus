<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'wordle';
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

page_header([
    'title' => $game['name'] . ' – Nexus Arcade',
    'css'   => ['games/wordle/style.css'],
    'js'    => ['assets/js/daily.js', 'games/wordle/game.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-wordle" id="wordle-root" data-game-key="<?= e($gameKey) ?>" <?= game_cosmetic_attrs($gameKey) ?>>
    <?= game_tools_bar($gameKey) ?>

    <?php if (!current_user()): ?>
    <div class="guest-banner"><?= icon("user", 14) ?> <strong>Gastmodus:</strong>
      <span class="gb-long">Wörtle braucht ein Konto, damit dein Tagesversuch gezählt wird. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a>.</span>
      <span class="gb-short"><a href="<?= url('register.php') ?>">Registrieren</a> und mitspielen.</span>
    </div>
    <?php endif; ?>

    <div class="daily-banner" id="wd-daily-banner" hidden>
      <div class="daily-banner-main">
        <span class="daily-banner-icon"><?= icon('calendar', 18) ?></span>
        <div>
          <strong>Tagesrätsel</strong>
          <span class="daily-banner-sub">Heute für alle dasselbe Wort · ein Versuch pro Tag</span>
        </div>
      </div>
      <div class="daily-banner-meta">
        <span><?= icon('flame', 13) ?> <strong id="wd-daily-streak">0</strong> Tage Serie</span>
        <span>Neuer Tag in <strong id="wd-daily-countdown" data-countdown data-ends-in="0">–</strong></span>
      </div>
    </div>

    <div class="game-topbar">
      <div>
        <h1><span class="game-title-art" aria-hidden="true"><?= game_art("wordle") ?></span> <?= e($game['name']) ?></h1>
        <p class="wd-sub">Errate das Wort in sechs Versuchen – grün ist richtig, gelb ist im Wort enthalten.</p>
      </div>
      <div class="hud">
        <div class="hud-item"><span class="hud-label">Versuch</span><span class="hud-value" id="wd-attempts">–/6</span></div>
        <div class="hud-item"><span class="hud-label">Modus</span><span class="hud-value" id="wd-mode">Frei</span></div>
      </div>
    </div>

    <div class="wd-toolbar">
      <button type="button" class="btn btn-primary btn-sm" id="wd-start"><?= icon("play", 12) ?> Runde starten</button>
      <button type="button" class="btn btn-ghost btn-sm" id="wd-daily"><?= icon('calendar', 14) ?> Tagesrätsel</button>
      <button type="button" class="btn btn-ghost btn-sm" id="wd-restart" hidden><?= icon("refresh", 13) ?> Neue Runde</button>
      <?php if (current_user()): ?>
      <a class="btn btn-ghost btn-sm wd-history-jump" href="#wd-history">Letzte Runden</a>
      <?php endif; ?>
      <span class="wd-hint">Buchstaben tippen, <kbd>Enter</kbd> prüft das Wort.</span>
    </div>

    <div class="wd-stage">
      <div class="wd-board" id="wd-board" role="grid" aria-label="Wörtle-Rätsel: sechs Zeilen mit je fünf Buchstaben"></div>
      <p class="wd-message" id="wd-message" role="status" aria-live="polite">Starte eine Runde – die Lösung bleibt auf dem Server.</p>
      <div class="wd-keys" id="wd-keys" aria-label="Bildschirmtastatur"></div>
      <ul class="wd-legend">
        <li><span class="wd-swatch wd-g"></span> richtige Stelle</li>
        <li><span class="wd-swatch wd-y"></span> im Wort enthalten</li>
        <li><span class="wd-swatch wd-x"></span> nicht enthalten</li>
      </ul>
    </div>

    <aside class="wd-side">
      <?php if (current_user()): ?>
      <section class="wd-history" id="wd-history" aria-labelledby="wd-history-title">
        <h2 class="wd-side-title" id="wd-history-title">Letzte Runden</h2>
        <ol class="wd-history-list" id="wd-history-list" hidden></ol>
        <p class="wd-history-empty" id="wd-history-empty">Noch keine beendeten Runden. Deine letzten Lösungen bleiben hier nachschaubar.</p>
      </section>
      <?php endif; ?>
      <h2 class="wd-side-title">So funktioniert's</h2>
      <ul class="wd-rules">
        <li><span><strong>Grün</strong>: Buchstabe an der richtigen Stelle.</span></li>
        <li><span><strong>Gelb</strong>: Buchstabe kommt im Wort vor, aber woanders.</span></li>
        <li><span><strong>Grau</strong>: Buchstabe kommt nicht vor.</span></li>
        <li><span>Mehr Versuche übrig heißt mehr Punkte: gelöst in 1 bis 6 Versuchen zählt 120 bis 40 Punkte.</span></li>
        <li><span>Beim Tagesrätsel spielen alle dasselbe Wort – ein Versuch pro Tag, Rangliste nach wenigsten Versuchen.</span></li>
      </ul>
      <p class="wd-tip"><?= icon("info", 13) ?> Die Lösung liegt nur auf dem Server; jede Vermutung wird dort gegen das Wort geprüft.</p>
    </aside>

  </div>
</main>
<?php page_footer(); ?>
