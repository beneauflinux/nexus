<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'meowdoku';
$dailyCfg = daily_config($gameKey);
$dailyLevels = (int)($dailyCfg['levels'] ?? 3);
// Muss zu den rg-0…rg-15-Klassen in style.css passen.
$regionPalette = 16;
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

// Nur die Gastseite ist bewusst offline cachebar; angemeldete Seiten nicht.
if (!current_user() && !headers_sent()) header('X-Offline-Cache: 1');

page_header([
    'title' => 'Kronendoku – Nexus Arcade',
    'css'   => ['games/meowdoku/style.css'],
    'js'    => ['assets/js/daily.js', 'games/meowdoku/bank.js', 'games/meowdoku/game.js'],
    'nav'   => 'games',
]);
?>
  <div class="container game-shell gp-meowdoku" id="meowdoku-root"
       data-game-key="<?= e($gameKey) ?>"
       data-region-palette="<?= (int)$regionPalette ?>"
       data-daily-levels="<?= (int)$dailyLevels ?>">

    <?php if (!current_user()): ?>
    <div class="guest-banner">🕵️ <strong>Gastmodus:</strong> Rätsel und Spielstand bleiben lokal auf diesem Gerät; Punkte und Ranglisten gibt es nur mit Konto. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</div>
    <?php endif; ?>

    <div class="daily-banner" id="mk-daily-banner" hidden>
      <div class="daily-banner-main">
        <span class="daily-banner-icon">📅</span>
        <div>
          <strong>Tages-Challenge</strong>
          <span class="daily-banner-sub">Ein Versuch pro Tag · <?= (int)$dailyLevels ?> Rätsel · schnellste Serverzeit gewinnt</span>
        </div>
      </div>
      <div class="daily-banner-meta">
        <span>🔥 <strong id="mk-daily-streak">0</strong> Tage Serie</span>
        <span>Rätsel <strong id="mk-daily-level">1</strong>/<strong id="mk-daily-levels"><?= (int)$dailyLevels ?></strong></span>
        <span>Endet in <strong id="mk-daily-countdown" data-countdown data-ends-in="0">–</strong></span>
        <span class="badge badge-medium" id="mk-daily-diff">Mittel</span>
      </div>
    </div>

    <div class="game-topbar">
      <div>
        <h1><span class="mk-title-crown" aria-hidden="true">👑</span> <span class="grad">Kronendoku</span></h1>
        <p class="mk-sub">Setze genau <strong>eine Krone</strong> in jede Reihe, jede Spalte und jede Farbregion. Zwei Kronen dürfen sich nie berühren – auch nicht diagonal. Reine Deduktion, kein Raten.</p>
      </div>
      <div class="hud">
        <div class="hud-item"><span class="hud-label">Zeit</span><span class="hud-value" id="mk-time">0:00</span></div>
        <div class="hud-item"><span class="hud-label">Herzen</span><span class="hud-value mk-hearts" id="mk-hearts" aria-live="polite">♥♥♥</span></div>
        <div class="hud-item"><span class="hud-label">Rätsel</span><span class="hud-value" id="mk-level">1</span></div>
        <div class="hud-item"><span class="hud-label">Sterne</span><span class="hud-value" id="mk-stars">0</span></div>
      </div>
    </div>

    <div class="mk-toolbar">
      <div class="diff-group" id="mk-diff-group" role="group" aria-label="Schwierigkeitsgrad wählen">
        <button type="button" class="diff-btn" data-diff="easy" aria-pressed="false">Leicht</button>
        <button type="button" class="diff-btn active" data-diff="medium" aria-pressed="true">Mittel</button>
        <button type="button" class="diff-btn" data-diff="hard" aria-pressed="false">Schwer</button>
      </div>
      <button type="button" id="mk-reset" class="btn btn-ghost btn-sm">🔄 Rätsel neu</button>
      <button type="button" id="mk-finish" class="btn btn-primary btn-sm" disabled>🏁 Runde beenden</button>
    </div>

    <div class="mk-message" id="mk-message" hidden></div>
    <p class="mk-sr-only" id="mk-status" role="status" aria-live="polite"></p>

    <div class="mk-stage">
      <div class="mk-board-wrap">
        <div class="mk-levelbar">
          <span class="mk-level-badge">Rätsel <strong id="mk-level-badge">1</strong></span>
          <span class="mk-diff-label" id="mk-diff-label">Mittel</span>
        </div>

        <div class="mk-board" id="mk-board" role="grid"
             aria-label="Kronendoku-Spielfeld: Eine Krone pro Reihe, Spalte und Farbregion, keine Berührung"></div>

        <div class="mk-progress">
          <span id="mk-progress-label">0 / 7 Kronen</span>
          <span class="mk-progress-stars" id="mk-progress-stars" aria-label="Sterne">☆☆☆</span>
        </div>
      </div>

      <aside class="mk-side">
        <h2 class="mk-side-title">So funktioniert's</h2>
        <ul class="mk-rules">
          <li><span class="mk-legend mk-legend-region" aria-hidden="true"></span><span>Jede <strong>Farbregion</strong> enthält genau eine Krone.</span></li>
          <li><span class="mk-legend mk-legend-row" aria-hidden="true"></span><span>Jede <strong>Reihe</strong> und jede <strong>Spalte</strong> enthält genau eine Krone.</span></li>
          <li><span class="mk-legend mk-legend-touch" aria-hidden="true">✕</span><span>Keine zwei Kronen <strong>berühren</strong> sich – auch nicht diagonal.</span></li>
          <li><span class="mk-legend mk-legend-crown" aria-hidden="true">👑</span><span>Einmal tippen setzt <strong>✕</strong> oder entfernt es; doppelt tippen setzt die <strong>Krone</strong>. Einmal auf eine Krone tippen entfernt sie.</span></li>
          <li><span class="mk-legend mk-legend-heart" aria-hidden="true">♥</span><span>Drei <strong>Herzen</strong> pro Rätsel. Eine regelwidrige Krone kostet ein Herz; bei null beginnt das Rätsel neu.</span></li>
        </ul>

        <div class="mk-legend-box">
          <span>Regionen</span>
          <div class="mk-region-dots" aria-hidden="true">
            <?php for ($regionColor = 0; $regionColor < $regionPalette; $regionColor++): ?>
            <i class="rg-<?= (int)$regionColor ?>"></i>
            <?php endfor; ?>
          </div>
        </div>

        <p class="mk-tip">💡 <strong>Tipp:</strong> Streiche Felder mit ✕, die durch eine Krone ausgeschlossen sind. Einmal tippen setzt oder entfernt ✕, doppelt tippen setzt eine Krone; eine Krone verschwindet mit einem Tipp. Mit den Pfeiltasten und Enter geht es auch ohne Maus.</p>
        <div class="mk-starinfo">
          <span>★★★ ohne Herzverlust</span>
          <span>★★ mit einem Fehler</span>
          <span>★ mit zwei Fehlern oder nach Reset</span>
        </div>
      </aside>
    </div>

    <div class="mk-overlay" id="mk-overlay" hidden>
      <div class="mk-modal" role="dialog" aria-modal="true" aria-labelledby="mk-ov-title">
        <div class="mk-ov-icon" id="mk-ov-icon" aria-hidden="true">👑</div>
        <h2 id="mk-ov-title">Rätsel gelöst!</h2>
        <p class="mk-ov-sub" id="mk-ov-sub"></p>
        <div class="mk-ov-stars" id="mk-ov-stars" aria-label="Sterne"></div>
        <div class="mk-ov-facts" id="mk-ov-facts"></div>
        <div class="alert alert-success" id="mk-ov-reward" hidden></div>
        <div class="mk-ov-actions" id="mk-ov-actions"></div>
      </div>
    </div>

  </div>
<?php page_footer(); ?>
