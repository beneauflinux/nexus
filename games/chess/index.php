<?php
require_once __DIR__ . '/../../includes/init.php';

$gameKey = 'chess';
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) { http_response_code(404); die('Spiel nicht gefunden.'); }
store_require_game_access($game);

/** Voreingestellte Bedenkzeiten (Sekunden Basis + Inkrement). */
function chess_time_buttons(int $selectedBase = 300, int $selectedInc = 3): string
{
    $presets = [
        [60, 0], [120, 1],
        [180, 0], [180, 2], [300, 0], [300, 3],
        [600, 0], [600, 5], [900, 10], [1800, 0],
    ];
    $labels = ['bullet' => 'Bullet', 'blitz' => 'Blitz', 'rapid' => 'Schnellschach'];
    $html = '';
    foreach ($presets as [$base, $inc]) {
        $category = $base < 180 ? 'bullet' : ($base < 600 ? 'blitz' : 'rapid');
        $label = intdiv($base, 60) . '+' . $inc;
        $active = ($base === $selectedBase && $inc === $selectedInc) ? ' active' : '';
        $html .= '<button type="button" class="chess-time-btn cat-' . $category . $active . '"'
               . ' data-base="' . $base . '" data-inc="' . $inc . '"'
               . ' title="' . $labels[$category] . ' · ' . $label . '">' . $label . '</button>';
    }
    $html .= '<button type="button" class="chess-time-btn chess-time-custom-btn" data-time-custom="1">Eigene …</button>';
    return $html;
}

$myRatings = current_user() ? chess_ratings_public((int)current_user()['id']) : null;

page_header([
    'title' => 'Schach – ' . APP_NAME,
    'css'   => ['games/chess/style.css'],
    'js'    => ['games/chess/chess-core.js', 'games/chess/pieces.js', 'games/chess/board.js', 'games/chess/engine.js', 'games/chess/game.js', 'games/chess/versus.js'],
    'nav'   => 'games',
]);
?>
<main>
  <div class="container game-shell gp-chess">
    <?php if (!current_user()): ?>
    <div class="guest-banner">🕵️ <strong>Gastmodus:</strong> Punkte, Elo und Erfolge werden nicht gespeichert. <a href="<?= url('register.php') ?>">Jetzt kostenlos registrieren</a> und Fortschritte sammeln!</div>
    <?php endif; ?>

    <div class="game-topbar">
      <h1>♟️ Schach</h1>
      <div class="hud">
        <div class="hud-item">
          <span class="hud-label">Gegner</span>
          <span class="hud-value" id="chess-hud-opponent">Bot</span>
        </div>
        <div class="hud-item">
          <span class="hud-label">Stärke</span>
          <span class="hud-value" id="chess-hud-level">Mittel</span>
        </div>
        <div class="hud-item">
          <span class="hud-label">Zug</span>
          <span class="hud-value" id="chess-hud-turn">–</span>
        </div>
      </div>
    </div>

    <?php if ($myRatings && !empty($myRatings['provisional'])): ?>
    <div class="chess-selfassess" id="chess-selfassess">
      <div class="chess-ratings-head">
        <span>♟️ Deine Spielstärke</span>
        <span class="chess-ratings-note">Einmalig, gilt für Bullet, Blitz und Schnellschach</span>
      </div>
      <p class="chess-selfassess-text">
        Du startest nicht bei 1200 Elo: Schätze dich einmal ein – zwischen 100 (Anfänger)
        und 2000 (starker Vereinsspieler). Mit diesem Wert beginnt dein Elo.
      </p>
      <div class="chess-selfassess-row">
        <input type="range" id="chess-self-elo" min="100" max="2000" step="50" value="1000"
               aria-label="Eigene Spielstärke in Elo">
        <output id="chess-self-elo-out" for="chess-self-elo">1000 Elo</output>
        <button type="button" class="btn btn-primary btn-sm" id="chess-self-save">Speichern</button>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($myRatings && empty($myRatings['provisional'])): ?>
    <div class="chess-ratings" id="chess-ratings" aria-label="Dein Schach-Elo">
      <div class="chess-ratings-head">
        <span>♟️ Dein Schach-Elo</span>
        <span class="chess-ratings-note">Gesamt = Durchschnitt der drei Zeitmodi</span>
      </div>
      <div class="chess-ratings-grid">
        <?php foreach ([['bullet', 'Bullet'], ['blitz', 'Blitz'], ['rapid', 'Schnellschach'], ['overall', 'Gesamt']] as [$key, $label]): ?>
        <div class="chess-rating-item <?= $key === 'overall' ? 'total' : '' ?>">
          <span class="chess-rating-label"><?= e($label) ?></span>
          <strong data-chess-rating="<?= e($key) ?>"><?= (int)$myRatings[$key] ?></strong>
          <?php if ($key !== 'overall'): ?>
          <small data-chess-games="<?= e($key) ?>"><?= (int)$myRatings['games'][$key] === 1 ? '1 Partie' : (int)$myRatings['games'][$key] . ' Partien' ?></small>
          <?php else: ?>
          <small>Ø aus 3 Kategorien</small>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>

    <div class="chess-modes" role="tablist" aria-label="Spielmodus">
      <button type="button" class="chess-mode-btn active" id="chess-tab-ai" role="tab" aria-selected="true">🤖 Gegen Bot</button>
      <button type="button" class="chess-mode-btn" id="chess-tab-vs" role="tab" aria-selected="false">👥 Gegen Freund (1v1)</button>
    </div>

    <!-- ============================================================ BOT-MODUS -->
    <div id="chess-mode-ai">
      <div class="chess-layout">
        <section class="game-panel chess-panel" aria-label="Schachbrett gegen den Bot">
          <div class="chess-setup" id="chess-setup">
            <div class="chess-setup-row">
              <span class="chess-setup-label">Spielart</span>
              <div class="chess-seg" id="chess-bot-mode" role="group" aria-label="Spielart">
                <button type="button" class="chess-seg-btn active" data-bot-mode="rated">⚔️ Gewertet</button>
                <button type="button" class="chess-seg-btn" data-bot-mode="practice">🧪 Übungsspiel</button>
              </div>
            </div>
            <div class="chess-setup-row">
              <span class="chess-setup-label">Schwierigkeit</span>
              <div class="diff-group" id="chess-diff-group" role="group" aria-label="Schwierigkeitsgrad">
                <button type="button" class="diff-btn" data-diff="easy">Leicht</button>
                <button type="button" class="diff-btn active" data-diff="medium">Mittel</button>
                <button type="button" class="diff-btn" data-diff="hard">Schwer</button>
              </div>
            </div>
            <div class="chess-setup-row" id="chess-bot-time-row">
              <span class="chess-setup-label">Bedenkzeit</span>
              <div class="chess-time-group" id="chess-bot-time-group" role="group" aria-label="Bedenkzeit">
                <?= chess_time_buttons() ?>
              </div>
            </div>
            <div class="chess-custom-time" id="chess-bot-custom" hidden>
              <label class="chess-custom-field">Minuten
                <input type="number" id="chess-bot-min" min="1" max="60" step="1" value="10" inputmode="numeric">
              </label>
              <label class="chess-custom-field">Inkrement (Sek.)
                <input type="number" id="chess-bot-inc" min="0" max="60" step="1" value="0" inputmode="numeric">
              </label>
              <button type="button" class="btn btn-ghost btn-sm" id="chess-bot-apply">Übernehmen</button>
            </div>
            <p class="chess-time-note" id="chess-bot-time-note">Blitz · 5+3 · Punkte, kein Elo</p>
            <p class="chess-practice-note" id="chess-practice-note" hidden>🧪 <strong>Übungsspiel:</strong> kein Zeitlimit, Züge zurücknehmen erlaubt – ohne Punkte und ohne Elo.</p>
            <div class="chess-setup-row">
              <span class="chess-setup-label">Advanced</span>
              <button type="button" class="chess-advanced-toggle" id="chess-advanced-toggle" aria-expanded="false">
                🎚️ Bot-Elo selbst einstellen
              </button>
            </div>
            <div class="chess-advanced" id="chess-advanced" hidden>
              <div class="chess-advanced-head">
                <span>Bot-Stärke</span>
                <output id="chess-elo-out" for="chess-elo">1400 Elo</output>
              </div>
              <input type="range" id="chess-elo" min="500" max="2800" step="50" value="1400" aria-label="Bot-Elo">
              <div class="chess-elo-presets" role="group" aria-label="Elo-Voreinstellungen">
                <button type="button" class="btn btn-ghost btn-sm" data-elo="800">800</button>
                <button type="button" class="btn btn-ghost btn-sm" data-elo="1200">1200</button>
                <button type="button" class="btn btn-ghost btn-sm" data-elo="1600">1600</button>
                <button type="button" class="btn btn-ghost btn-sm" data-elo="2000">2000</button>
                <button type="button" class="btn btn-ghost btn-sm" data-elo="2400">2400</button>
                <button type="button" class="btn btn-ghost btn-sm" data-elo="2800">2800</button>
              </div>
              <p class="chess-advanced-hint">Je höher die Elo, desto tiefer rechnet Stockfish. Unter 1350 Elo patzt der Bot zusätzlich absichtlich.</p>
            </div>
          </div>

          <div class="chess-player" id="chess-player-bot">
            <span class="chess-player-avatar">🤖</span>
            <span class="chess-player-meta">
              <strong>Stockfish</strong>
              <span class="text-muted" id="chess-bot-label">Mittel · 1400 Elo</span>
            </span>
            <span class="chess-captured" id="chess-captured-bot" aria-label="Geschlagene Figuren"></span>
            <span class="chess-clock is-bot" id="chess-bot-clock" title="Der Bot spielt ohne Zeitlimit">∞</span>
          </div>

          <div class="chess-board-wrap">
            <div class="chess-board" id="chess-board" role="grid" aria-label="Schachbrett 8x8"></div>
            <div class="chess-promo" id="chess-promo" hidden>
              <div class="chess-promo-box" role="dialog" aria-label="Umwandlung wählen">
                <p>Umwandeln in:</p>
                <div class="chess-promo-options" id="chess-promo-options"></div>
              </div>
            </div>
            <div class="chess-board-loading" id="chess-board-loading" hidden>Engine lädt …</div>
          </div>

          <div class="chess-player is-me" id="chess-player-me">
            <span class="chess-player-avatar"><?= current_user() ? e(mb_strtoupper(mb_substr(current_user()['username'], 0, 1))) : '🙂' ?></span>
            <span class="chess-player-meta">
              <strong><?= current_user() ? e(current_user()['username']) : 'Gast' ?></strong>
              <span class="text-muted" id="chess-me-label">Weiß · Du beginnst</span>
            </span>
            <span class="chess-captured" id="chess-captured-me" aria-label="Geschlagene Figuren"></span>
            <span class="chess-clock is-me" id="chess-me-clock">5:00</span>
          </div>

          <div class="chess-status" id="chess-status" aria-live="polite">Weiß ist am Zug – du beginnst.</div>

          <div class="chess-actions">
            <button type="button" class="btn btn-primary btn-sm" id="chess-new">🔄 Neue Partie</button>
            <button type="button" class="btn btn-ghost btn-sm" id="chess-undo" hidden>↩️ Zug zurück</button>
            <button type="button" class="btn btn-ghost btn-sm" id="chess-draw">🤝 Remis anbieten</button>
            <button type="button" class="btn btn-ghost btn-sm" id="chess-resign">🏳️ Aufgeben</button>
            <button type="button" class="btn btn-ghost btn-sm" id="chess-flip">🔃 Drehen</button>
          </div>

          <div class="chess-result" id="chess-result" hidden>
            <div class="chess-result-title" id="chess-result-title">Sieg! 🎉</div>
            <div class="chess-result-text" id="chess-result-text"></div>
            <div class="chess-result-points" id="chess-result-points"></div>
            <div class="chess-result-elo" id="chess-result-elo"></div>
            <div class="chess-result-actions">
              <button type="button" class="btn btn-primary" id="chess-next">Neue Partie</button>
              <a class="btn btn-ghost" href="<?= url('games.php') ?>">📚 Zur Spieleübersicht</a>
            </div>
          </div>
        </section>

        <aside class="chess-side">
          <div class="game-panel chess-moves-panel">
            <div class="chess-moves-head">
              <h2>Züge</h2>
              <span class="text-muted" id="chess-move-count">0</span>
            </div>
            <ol class="chess-moves" id="chess-moves" aria-label="Zugliste"></ol>
            <p class="chess-moves-empty" id="chess-moves-empty">Noch keine Züge.</p>
          </div>

          <div class="game-panel chess-info">
            <h2>So spielst du</h2>
            <ul>
              <li>Figur antippen, dann das Zielfeld. Grüne Punkte zeigen erlaubte Züge.</li>
              <li><strong>Leicht / Mittel / Schwer</strong> sind feste Stufen – oder stelle im <strong>Advanced</strong>-Modus die Bot-Elo frei ein (500–2800).</li>
              <li>Der Bot rechnet mit <strong>Stockfish</strong> direkt in deinem Browser (WASM) und spielt ohne Zeitlimit.</li>
              <li><strong>Gewertete Partien</strong> haben eine Uhr für dich und geben Punkte und XP. Elo gibt es nur im 1v1 gegen Freunde.</li>
              <li>Im <strong>Übungsspiel</strong> gibt es kein Zeitlimit und du kannst Züge zurücknehmen – ohne Punkte und Elo.</li>
            </ul>
          </div>
        </aside>
      </div>
    </div>

    <!-- ============================================================ 1v1 -->
    <div id="chess-mode-vs" hidden>
      <section class="game-panel chess-panel" aria-label="Schach 1v1">
        <div id="chess-vs-lobby">
          <div class="chess-status">Fordere einen Freund zu einer Partie Schach heraus.</div>

          <div class="chess-vs-settings">
            <div class="chess-setup-row">
              <span class="chess-setup-label">Bedenkzeit</span>
              <div class="chess-time-group" id="chess-vs-time-group" role="group" aria-label="Bedenkzeit für die Herausforderung">
                <?= chess_time_buttons() ?>
              </div>
            </div>
            <div class="chess-custom-time" id="chess-vs-custom" hidden>
              <label class="chess-custom-field">Minuten
                <input type="number" id="chess-vs-min" min="1" max="60" step="1" value="10" inputmode="numeric">
              </label>
              <label class="chess-custom-field">Inkrement (Sek.)
                <input type="number" id="chess-vs-inc" min="0" max="60" step="1" value="0" inputmode="numeric">
              </label>
              <button type="button" class="btn btn-ghost btn-sm" id="chess-vs-apply">Übernehmen</button>
            </div>
            <div class="chess-vs-setting-row">
              <div class="chess-seg" id="chess-vs-rated-mode" role="group" aria-label="Partieart">
                <button type="button" class="chess-seg-btn active" data-vs-rated="1" aria-pressed="true">⚔️ Gewertet</button>
                <button type="button" class="chess-seg-btn" data-vs-rated="0" aria-pressed="false">🤝 Freundschaftsspiel</button>
              </div>
              <span class="chess-time-note" id="chess-vs-time-note">Blitz · 5+3 · gewertet</span>
            </div>
          </div>

          <div id="chess-vs-friends" class="chess-vs-list"></div>
          <h3 class="chess-vs-sub">📤 Deine Herausforderungen</h3>
          <div id="chess-vs-outgoing" class="chess-vs-list"></div>
        </div>

        <div id="chess-vs-login" hidden>
          <p class="text-muted" style="max-width:560px;">1v1-Partien laufen gegen Freunde – dafür musst du angemeldet sein.</p>
          <div class="flex gap-1">
            <a class="btn btn-primary" href="<?= url('login.php') ?>">Anmelden</a>
            <a class="btn btn-ghost" href="<?= url('register.php') ?>">Registrieren</a>
          </div>
        </div>

        <div id="chess-vs-match" hidden>
          <div class="chess-vs-bar" id="chess-vs-bar"></div>
          <div class="chess-vs-meta" id="chess-vs-meta"></div>

          <div class="chess-board-wrap">
            <div class="chess-board" id="chess-vs-board" role="grid" aria-label="1v1-Schachbrett"></div>
            <div class="chess-promo" id="chess-vs-promo" hidden>
              <div class="chess-promo-box" role="dialog" aria-label="Umwandlung wählen">
                <p>Umwandeln in:</p>
                <div class="chess-promo-options" id="chess-vs-promo-options"></div>
              </div>
            </div>
          </div>

          <div class="chess-status" id="chess-vs-status" aria-live="polite"></div>

          <div class="chess-actions">
            <button type="button" class="btn btn-ghost btn-sm" id="chess-vs-draw">🤝 Remis anbieten</button>
            <button type="button" class="btn btn-ghost btn-sm" id="chess-vs-resign">🏳️ Aufgeben</button>
            <button type="button" class="btn btn-ghost btn-sm" id="chess-vs-flip">🔃 Drehen</button>
            <button type="button" class="btn btn-ghost btn-sm" id="chess-vs-lobby-btn">⬅ Zurück zur Auswahl</button>
          </div>

          <details class="chess-vs-moves" open>
            <summary>Zugliste <span class="text-muted" id="chess-vs-move-count">0</span></summary>
            <ol class="chess-moves" id="chess-vs-moves" aria-label="Zugliste"></ol>
            <p class="chess-moves-empty" id="chess-vs-moves-empty">Noch keine Züge.</p>
          </details>

          <div class="chess-result" id="chess-vs-result" hidden>
            <div class="chess-result-title" id="chess-vs-result-title"></div>
            <div class="chess-result-text" id="chess-vs-result-text"></div>
            <div class="chess-result-points" id="chess-vs-result-points"></div>
            <div class="chess-result-elo" id="chess-vs-result-elo"></div>
            <div class="chess-result-actions">
              <button type="button" class="btn btn-primary" id="chess-vs-rematch">🔁 Revanche</button>
              <a class="btn btn-ghost" href="<?= url('games.php') ?>">📚 Zur Spieleübersicht</a>
            </div>
          </div>
        </div>
      </section>
    </div>
  </div>
</main>
<?php page_footer(); ?>
