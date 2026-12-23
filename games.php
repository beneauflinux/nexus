<?php
require_once __DIR__ . '/includes/init.php';

$user = current_user();

// Der Lieblingsspiel-Pin steht nur Nutzern zur Verfügung, die ihn ausgerüstet haben.
$showcaseGame = null;
if ($user && (($user['cosmetics']['showcase'] ?? '') === 'showcase_pin')) {
    $showcaseGame = store_showcase_game((int)$user['id']);
}

$games = dbq(
    'SELECT g.*, COUNT(gs.id) AS plays, ' . game_activity_sql() . ' AS units
       FROM games g LEFT JOIN game_scores gs ON gs.game_id = g.id
      WHERE g.is_active = 1
      GROUP BY g.id
      ORDER BY units DESC, plays DESC, g.sort_order'
)->fetchAll();

// Persönliche Bestwerte & gespeicherte Spielstände
$myBests = [];
$mySaves = [];
$myRounds = [];
$hintAssistKeys = store_hint_assisted_game_keys();
if ($user) {
    // Eigene gewertete Runden je Spiel für die Sortierung „Meine Spiele“.
    foreach (dbq(
        'SELECT game_id, COUNT(*) AS rounds FROM game_scores WHERE user_id = ? GROUP BY game_id',
        [$user['id']]
    )->fetchAll() as $r) {
        $myRounds[(int)$r['game_id']] = (int)$r['rounds'];
    }

    $assistPlaceholders = implode(', ', array_fill(0, count($hintAssistKeys), '?'));
    $rows = dbq(
        'SELECT g.id, g.score_direction, g.score_mode, g.score_label,
                MAX(gs.score_value) AS max_v, MIN(gs.score_value) AS min_v, SUM(gs.points_earned) AS sum_v
           FROM game_scores gs JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ? AND (g.game_key NOT IN (' . $assistPlaceholders . ') OR gs.assisted = 0)
            AND (g.game_key <> "snake" OR gs.variant = "original")
            AND (g.game_key <> "minesweeper" OR gs.won = 1)
          GROUP BY g.id',
        array_merge([$user['id']], $hintAssistKeys)
    )->fetchAll();

    foreach ($rows as $r) {
        if ($r['score_mode'] === 'sum') {
            $myBests[$r['id']] = ['label' => $r['score_label'], 'value' => (int)$r['sum_v']];
        } elseif ($r['score_direction'] === 'asc') {
            $myBests[$r['id']] = ['label' => $r['score_label'], 'value' => (int)$r['min_v']];
        } else {
            $myBests[$r['id']] = ['label' => $r['score_label'], 'value' => (int)$r['max_v']];
        }
    }

    // Snake zeigt beide Versionen kompakt auf der Karte, damit
    // Extra-Bestwerte nicht unsichtbar werden.
    $snakeGame = db_row('SELECT id, score_label FROM games WHERE game_key = "snake"');
    if ($snakeGame) {
        $snakeRows = dbq(
            'SELECT variant, MAX(score_value) AS best
               FROM game_scores WHERE user_id = ? AND game_id = ?
              GROUP BY variant',
            [$user['id'], (int)$snakeGame['id']]
        )->fetchAll();
        $snakeParts = [];
        foreach ($snakeRows as $snakeRow) {
            $snakeParts[snake_variant((string)($snakeRow['variant'] ?? 'original'))] = (int)($snakeRow['best'] ?? 0);
        }
        if ($snakeParts) {
            $bits = [];
            if (isset($snakeParts['original'])) $bits[] = 'Orig. ' . nf($snakeParts['original']);
            if (isset($snakeParts['extra'])) $bits[] = 'Extra ' . nf($snakeParts['extra']);
            $myBests[(int)$snakeGame['id']] = ['label' => $snakeGame['score_label'], 'value' => implode(' · ', $bits)];
        }
    }

    $saves = dbq(
        'SELECT DISTINCT g.id, g.is_premium
           FROM game_saves sav JOIN games g ON g.id = sav.game_id
          WHERE sav.user_id = ?',
        [$user['id']]
    )->fetchAll();
    foreach ($saves as $s) {
        // Premium-Spielstände erst nach der Freischaltung als "Weiterspielen"
        // anbieten – sonst führt der Link nur zur Paywall.
        if (store_game_unlocked((int)$user['id'], ['id' => (int)$s['id'], 'is_premium' => (int)$s['is_premium']])) {
            $mySaves[(int)$s['id']] = true;
        }
    }
}

// „Meine Spiele“: Lieblingsspiel aus dem Pin oben anheften, selten gespielte
// Spiele ausblenden. Produktentscheidung: selten gespielt heißt höchstens eine
// eigene gewertete Runde (Schwelle 2); das angeheftete Lieblingsspiel bleibt
// unabhängig von der Rundenzahl sichtbar.
$mineMinRounds = 2;
$favoriteId = $showcaseGame ? (int)$showcaseGame['id'] : 0;

// Kategorien für die Filterleiste
$categories = [];
foreach ($games as $g) {
    $cat = (string)$g['category'];
    $categories[$cat] = ($categories[$cat] ?? 0) + 1;
}
ksort($categories);

// Deep-Links aus Navigation, Startseite und Suche
$initialCategory = trim((string)($_GET['kategorie'] ?? ''));
if ($initialCategory !== '' && !isset($categories[$initialCategory])) {
    $initialCategory = '';
}
$initialQuery = trim((string)($_GET['q'] ?? ''));

// Tages-Challenges: Einstieg direkt aus der Übersicht
$dailyGames = daily_games();
$streakCur = 0;
if ($user) {
    $streak = daily_streak((int)$user['id']);
    $streakCur = is_array($streak) ? (int)($streak['current'] ?? 0) : (int)$streak;
}

page_header([
    'title' => 'Spiele – ' . APP_NAME,
    'nav'   => 'games',
    'js'    => ['assets/js/daily.js', 'assets/js/games.js'],
]);
?>

<main aria-label="Spiele-Bibliothek">
    <div class="container section">
        <div class="page-head">
            <div>
                <h1>Spiele</h1>
                <p class="page-lede">
                    <?= count($games) ?> Spiele direkt im Browser – mit Bestwerten, Spielständen
                    und Ranglisten. Ohne Download.
                </p>
            </div>
            <div class="page-actions">
                <?php if ($user): ?>
                <a class="btn btn-ghost" href="<?= url('daily.php') ?>"><?= icon('calendar', 16) ?> Tägliche Challenge</a>
                <?php else: ?>
                <a class="btn btn-ghost" href="<?= url('register.php') ?>">Konto erstellen</a>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($showcaseGame): ?>
        <div class="pinned-game">
            <span class="pinned-game-icon" aria-hidden="true"><?= game_art((string)$showcaseGame['cover_key']) ?></span>
            <div class="pinned-game-text">
                <span class="pinned-game-kicker">Dein Lieblingsspiel</span>
                <strong><?= e($showcaseGame['name']) ?></strong>
            </div>
            <div class="pinned-game-actions">
                <a class="btn btn-primary btn-sm" href="<?= e(game_url((string)$showcaseGame['game_key'])) ?>"><?= icon('play', 14) ?> Spielen</a>
                <a class="btn btn-ghost btn-sm" href="<?= url('profile.php?edit=1') ?>#showcase-game">Ändern</a>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($dailyGames): ?>
        <div class="daily-banner">
            <div class="daily-banner-main">
                <span class="daily-banner-icon" aria-hidden="true"><?= icon('calendar', 18) ?></span>
                <div>
                    <strong>Tägliche Challenges</strong>
                    <span class="daily-banner-sub">
                        <?= count($dailyGames) ?> <?= count($dailyGames) === 1 ? 'Spiel' : 'Spiele' ?>, ein Versuch pro Tag
                    </span>
                </div>
            </div>
            <div class="daily-banner-meta">
                <?php if ($user): ?>
                <span><?= icon('flame', 14) ?> <strong><?= $streakCur ?></strong> Tage Serie</span>
                <?php endif; ?>
                <span>Neuer Tag in <strong data-countdown data-ends-in="<?= (int)daily_ends_in() ?>">–</strong></span>
                <a class="btn btn-primary btn-sm" href="<?= url('daily.php') ?>">Tagesspiele</a>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($mySaves): ?>
        <div class="continue-strip">
            <h3>Weiterspielen</h3>
            <?php foreach ($games as $g): if (!isset($mySaves[$g['id']])) continue; ?>
            <a class="continue-link" href="<?= e(game_url($g['game_key'])) ?>">
                <?= icon('play', 13) ?><?= e($g['name']) ?>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="games-filter" id="kategorien">
            <div class="games-chips" id="games-chips" role="group" aria-label="Nach Kategorie filtern">
                <button type="button" class="games-chip active" data-cat="all" aria-pressed="true">
                    Alle <span class="chip-count" data-total="<?= count($games) ?>"><?= count($games) ?></span>
                </button>
                <?php foreach ($categories as $cat => $count): ?>
                <button type="button" class="games-chip" data-cat="<?= e($cat) ?>" aria-pressed="false">
                    <?= e($cat) ?> <span class="chip-count" data-total="<?= $count ?>"><?= $count ?></span>
                </button>
                <?php endforeach; ?>
            </div>
            <label class="games-search" for="games-search">
                <span class="sr-only">Spiele suchen</span>
                <?= icon('search', 14) ?>
                <input type="search" id="games-search" placeholder="Spiel suchen" autocomplete="off"
                       value="<?= e($initialQuery) ?>" aria-label="Spiele durchsuchen">
            </label>
            <div class="games-sort" id="games-sort" role="group" aria-label="Spiele sortieren">
                <button type="button" class="games-sort-btn active" data-sort="popular" aria-pressed="true">Beliebteste</button>
                <button type="button" class="games-sort-btn" data-sort="category" aria-pressed="false">Kategorie</button>
                <?php if ($user): ?>
                <button type="button" class="games-sort-btn" data-sort="mine" aria-pressed="false" title="Lieblingsspiel oben anheften, selten gespielte ausblenden">Meine Spiele</button>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($user): ?>
        <p class="games-sort-note" id="games-sort-note" role="status" hidden>
            <?= icon('star', 13) ?>
            <span>Meine Spiele: Dein Lieblingsspiel steht oben und bleibt sichtbar; Spiele mit weniger als <?= (int)$mineMinRounds ?> eigenen Runden sind ausgeblendet.</span>
        </p>
        <?php endif; ?>

        <div class="games-grid mt-2" id="games-grid"
             data-initial-cat="<?= e($initialCategory) ?>"
             data-initial-q="<?= e($initialQuery) ?>"
             data-mine-min="<?= (int)$mineMinRounds ?>">
            <?php foreach ($games as $g):
                $best = $myBests[$g['id']] ?? null;
                $bestText = $best ? (is_string($best['value']) ? $best['value'] : nf($best['value'])) : null;
                if ($best && in_array($g['game_key'], $hintAssistKeys, true)) $bestText = format_time((int)$best['value']);
                $haystack = mb_strtolower($g['name'] . ' ' . $g['description'] . ' ' . $g['category']);
                $ownRounds = $myRounds[(int)$g['id']] ?? 0;
                $isFavorite = $favoriteId > 0 && (int)$g['id'] === $favoriteId;
            ?>
            <div class="game-slot" data-cat="<?= e($g['category']) ?>" data-search="<?= e($haystack) ?>"
                 data-plays="<?= (int)$g['units'] ?>" data-order="<?= (int)$g['sort_order'] ?>" data-name="<?= e($g['name']) ?>"
                 data-mine="<?= (int)$ownRounds ?>" data-fav="<?= $isFavorite ? '1' : '0' ?>">
                <?= game_card($g, ['plays' => (int)$g['plays'], 'units' => (int)$g['units']], $bestText, isset($mySaves[$g['id']]), 'default', $isFavorite) ?>
            </div>
            <?php endforeach; ?>
        </div>

        <p class="games-empty" id="games-empty" role="status" hidden>Kein Spiel passt zu Suche und Filter.</p>

        <?php if (!$user): ?>
        <div class="alert alert-info mt-3" style="margin-top:24px;">
            <?= icon('info', 15) ?> Teste die Spiele im Gastmodus – Premium-Titel schaltest du mit einem
            <a href="<?= url('register.php') ?>">kostenlosen Konto</a> frei. Dort bleiben auch Bestwerte und Spielstände erhalten.
        </div>
        <?php endif; ?>
    </div>
</main>

<?php page_footer(); ?>
