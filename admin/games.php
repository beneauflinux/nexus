<?php
/**
 * Admin-Bereich: Spiele-Einstellungen.
 * ============================================================================
 * Reiter „Spiele“ mit Spielauswahl. Bisher hat nur Wörtle Einstellungen:
 * die Wortliste. Wörter lassen sich hinzufügen und entfernen; jede Änderung
 * wird im Admin-Protokoll festgehalten.
 *
 * Die Tabelle wordle_words ist nach dem ersten Seeding maßgeblich. Der
 * Startbestand kommt einmalig aus includes/wordle.php.
 */
require_once __DIR__ . '/../includes/init.php';
require_login();
require_admin();

$me = current_user();

// ------------------------------------------------------------------ Spiele
$games = dbq('SELECT id, game_key, name FROM games WHERE is_active = 1 ORDER BY sort_order, id')->fetchAll();

$gameKey = is_string($_GET['game'] ?? null) ? (string)$_GET['game'] : 'wordle';
$selectedGame = null;
foreach ($games as $gameRow) {
    if ((string)$gameRow['game_key'] === $gameKey) {
        $selectedGame = $gameRow;
        break;
    }
}
if ($selectedGame === null && $games) {
    // Unbekanntes oder fehlendes Spiel: auf Wörtle zurückfallen.
    foreach ($games as $gameRow) {
        if ((string)$gameRow['game_key'] === 'wordle') {
            $selectedGame = $gameRow;
            break;
        }
    }
}
$gameKey = (string)($selectedGame['game_key'] ?? '');
$isWordle = $gameKey === 'wordle';
$wordsReady = wordle_words_table_ready();

/** Zurück zur Spiele-Seite mit lesbarer Meldung und erhaltener Suche. */
function admin_games_redirect(string $type, string $message): void
{
    $query = trim(is_string($_POST['q'] ?? null) ? (string)$_POST['q'] : '');
    if (mb_strlen($query, 'UTF-8') > 30) {
        $query = mb_substr($query, 0, 30, 'UTF-8');
    }
    $url = 'admin/games.php?game=wordle&' . ($type === 'ok' ? 'ok' : 'err') . '=' . urlencode($message);
    if ($query !== '') {
        $url .= '&q=' . urlencode($query);
    }
    redirect($url);
}

// ------------------------------------------------------------------ Aktionen
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        admin_games_redirect('err', 'Ungültiges Sicherheitstoken – bitte erneut versuchen.');
    }

    $action = is_string($_POST['action'] ?? null) ? (string)$_POST['action'] : '';
    if (in_array($action, ['wordle_add_word', 'wordle_remove_word'], true)) {
        if (!$wordsReady) {
            admin_games_redirect('err', 'Die Tabelle wordle_words fehlt. Bitte php scripts/migrate.php ausführen.');
        }

        $word = wordle_clean_word((string)($_POST['word'] ?? ''));
        if ($word === null) {
            admin_games_redirect('err', 'Bitte genau fünf Buchstaben eingeben – a bis z sowie ä, ö und ü.');
        }

        $target = ['id' => 0, 'username' => 'Wörtle'];
        try {
            if ($action === 'wordle_add_word') {
                if ((int)db_val('SELECT COUNT(*) FROM wordle_words WHERE word = ?', [$word]) > 0) {
                    admin_games_redirect('err', 'Das Wort „' . $word . '“ steht schon in der Liste.');
                }
                admin_audit_action(
                    $me,
                    'wordle_word_add',
                    $target,
                    static function () use ($word): string {
                        $count = (int)db_val('SELECT COUNT(*) FROM wordle_words');
                        return 'Wort „' . $word . '“ hinzugefügt (' . nf($count) . ' Wörter).';
                    },
                    static function () use ($word, $me): void {
                        $order = (int)db_val('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM wordle_words');
                        $created = dbq(
                            'INSERT INTO wordle_words (word, sort_order, created_by, created_at)
                             VALUES (?, ?, ?, NOW())',
                            [$word, $order, (int)$me['id']]
                        )->rowCount();
                        if ($created !== 1) {
                            throw new DomainException('Das Wort konnte nicht gespeichert werden.');
                        }
                    }
                );
                admin_games_redirect('ok', 'Wort „' . $word . '“ hinzugefügt.');
            }

            admin_audit_action(
                $me,
                'wordle_word_remove',
                $target,
                static function () use ($word): string {
                    $count = (int)db_val('SELECT COUNT(*) FROM wordle_words');
                    return 'Wort „' . $word . '“ entfernt (' . nf($count) . ' Wörter).';
                },
                static function () use ($word): void {
                    $count = (int)db_val('SELECT COUNT(*) FROM wordle_words');
                    if ($count <= 1) {
                        throw new DomainException('Mindestens ein Wort muss in der Liste bleiben.');
                    }
                    if ((int)dbq('DELETE FROM wordle_words WHERE word = ?', [$word])->rowCount() !== 1) {
                        throw new DomainException('Das Wort steht nicht mehr in der Liste.');
                    }
                }
            );
            admin_games_redirect('ok', 'Wort „' . $word . '“ entfernt.');
        } catch (DomainException $e) {
            admin_games_redirect('err', $e->getMessage());
        } catch (Throwable $e) {
            error_log('[GamingPlatform] Wörtle-Wortliste: ' . $e->getMessage());
            admin_games_redirect('err', 'Änderung nicht gespeichert. Bitte das Admin-Protokoll und die Datenbank prüfen.');
        }
    }
}

// ------------------------------------------------------------------ Wortliste
$allWords = $wordsReady ? wordle_words() : wordle_builtin_words();
$sorted = false;
if (class_exists('Collator')) {
    try {
        $collator = new Collator('de_DE');
        usort($allWords, static fn(string $a, string $b): int => $collator->compare($a, $b));
        $sorted = true;
    } catch (Throwable $e) {
        // Ohne nutzbare ICU-Daten greift die Umlaut-Faltung unten.
    }
}
if (!$sorted) {
    // Umlaute für die alphabetische Reihenfolge auf ihre Grundbuchstaben abbilden.
    $keyOf = static fn(string $word): string => strtr($word, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss']);
    usort($allWords, static function (string $a, string $b) use ($keyOf): int {
        return strcmp($keyOf($a), $keyOf($b)) ?: strcmp($a, $b);
    });
}

$query = trim(is_string($_GET['q'] ?? null) ? (string)$_GET['q'] : '');
if (mb_strlen($query, 'UTF-8') > 30) {
    $query = mb_substr($query, 0, 30, 'UTF-8');
}
$shownWords = $query === ''
    ? $allWords
    : array_values(array_filter($allWords, static fn(string $word): bool => mb_stripos($word, $query, 0, 'UTF-8') !== false));

$ok = is_string($_GET['ok'] ?? null) ? (string)$_GET['ok'] : '';
$err = is_string($_GET['err'] ?? null) ? (string)$_GET['err'] : '';
$recent = admin_log_ready()
    ? dbq(
        "SELECT actor_username, action, details, created_at
           FROM admin_actions
          WHERE action IN ('wordle_word_add', 'wordle_word_remove')
          ORDER BY id DESC LIMIT 5"
    )->fetchAll()
    : [];

page_header(['title' => 'Spiele-Einstellungen – Admin – ' . APP_NAME, 'nav' => 'admin']);
?>

<main>
<div class="container section">
    <div class="section-head">
        <h1>Spiele-Einstellungen</h1>
        <p class="sub">Spiel auswählen und Einstellungen pflegen. Bisher hat Wörtle eine einstellbare Wortliste.</p>
    </div>

    <?= admin_subnav('games') ?>

    <?php if ($ok !== ''): ?>
    <div class="alert alert-success"><?= icon('check', 14) ?> <?= e($ok) ?></div>
    <?php elseif ($err !== ''): ?>
    <div class="alert alert-error"><?= icon('alert', 14) ?> <?= e($err) ?></div>
    <?php endif; ?>

    <div class="card admin-store-card">
        <div class="admin-card-head">
            <h2><?= icon('gamepad', 16) ?> Spiel wählen</h2>
            <span class="text-muted admin-store-caption">Einstellungen gelten sofort für neue Runden</span>
        </div>
        <form method="get" action="<?= url('admin/games.php') ?>" class="admin-store-form" style="padding:1rem 1.25rem; display:flex; gap:.6rem; flex-wrap:wrap; align-items:center;">
            <label for="admin-games-select" class="text-muted" style="font-size:.86rem;">Spiel</label>
            <select id="admin-games-select" name="game" class="input" style="max-width:280px;">
                <?php foreach ($games as $gameRow): ?>
                <option value="<?= e((string)$gameRow['game_key']) ?>" <?= (string)$gameRow['game_key'] === $gameKey ? 'selected' : '' ?>>
                    <?= e((string)$gameRow['name']) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-primary btn-sm" type="submit">Anzeigen</button>
        </form>
    </div>

    <?php if (!$isWordle): ?>
    <div class="card mt-2">
        <div class="admin-card-head">
            <h2><?= icon('gamepad', 16) ?> <?= e((string)($selectedGame['name'] ?? 'Spiel')) ?></h2>
        </div>
        <p class="text-muted" style="padding:1rem 1.25rem; margin:0;">
            Für dieses Spiel gibt es noch keine Einstellungen. Wähle Wörtle, um die Wortliste zu pflegen.
        </p>
    </div>
    <?php else: ?>

    <div class="card mt-2">
        <div class="admin-card-head word-admin-changes-head">
            <h2><?= icon('clock', 16) ?> Letzte Wort-Änderungen</h2>
            <a class="btn btn-ghost btn-sm" href="<?= url('admin/users.php#admin-actions') ?>">Alle Admin-Aktionen</a>
        </div>
        <?php if (!$recent): ?>
        <p class="text-muted" style="padding:1rem 1.25rem; margin:0;">Noch keine Wort-Änderungen aufgezeichnet.</p>
        <?php else: ?>
        <ol class="word-admin-changes">
            <?php foreach ($recent as $entry): ?>
            <li class="word-admin-change">
                <div class="word-admin-change-meta">
                    <span class="badge badge-cat"><?= e(admin_log_label((string)$entry['action'])) ?></span>
                    <span class="word-admin-change-actor">@<?= e((string)$entry['actor_username']) ?></span>
                    <time datetime="<?= e(date('c', strtotime((string)$entry['created_at']))) ?>">
                        <?= e(date('d.m.Y H:i', strtotime((string)$entry['created_at']))) ?>
                    </time>
                </div>
                <p class="word-admin-change-detail"><?= e((string)($entry['details'] ?? '')) ?></p>
            </li>
            <?php endforeach; ?>
        </ol>
        <?php endif; ?>
    </div>

    <div class="card admin-store-card mt-2" id="wordle-words">
        <div class="admin-card-head">
            <h2><?= icon('spark', 16) ?> Wörtle-Wortliste</h2>
            <span class="text-muted admin-store-caption">
                <?= nf(count($allWords)) ?> Wörter · fünf Zeichen, auch ä, ö und ü
            </span>
        </div>

        <?php if (!$wordsReady): ?>
        <div class="alert alert-error" style="margin:1rem 1.25rem;">
            <?= icon('alert', 14) ?> Die Tabelle <code>wordle_words</code> fehlt. Bitte im Projektordner
            <code>php scripts/migrate.php</code> ausführen. Bis dahin gilt die eingebaute Liste und lässt sich nicht ändern.
        </div>
        <?php else: ?>
        <div style="padding:1rem 1.25rem 0;">
            <form method="post" action="<?= url('admin/games.php') ?>" class="admin-store-form" style="display:flex; gap:.6rem; flex-wrap:wrap; align-items:flex-end;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="wordle_add_word">
                <input type="hidden" name="q" value="<?= e($query) ?>">
                <label style="display:flex; flex-direction:column; gap:.3rem; font-size:.84rem;">
                    Neues Wort
                    <input class="input" type="text" name="word" maxlength="5" required autocomplete="off"
                           spellcheck="false" placeholder="z. B. müsli" aria-describedby="wordle-word-hint">
                </label>
                <button class="btn btn-primary btn-sm" type="submit">Wort hinzufügen</button>
                <span class="text-muted" id="wordle-word-hint" style="font-size:.78rem; padding-bottom:.45rem;">
                    Genau fünf Buchstaben; Großbuchstaben werden klein.
                </span>
            </form>
        </div>
        <?php endif; ?>

        <div style="padding:1rem 1.25rem 0;">
            <form method="get" action="<?= url('admin/games.php') ?>" class="admin-store-form" style="display:flex; gap:.6rem; flex-wrap:wrap; align-items:center;">
                <input type="hidden" name="game" value="wordle">
                <label for="wordle-search" class="text-muted" style="font-size:.86rem;">Suchen</label>
                <input id="wordle-search" class="input" type="search" name="q" value="<?= e($query) ?>"
                       maxlength="30" placeholder="Wort oder Anfang" style="max-width:240px;">
                <button class="btn btn-ghost btn-sm" type="submit">Filtern</button>
                <?php if ($query !== ''): ?>
                <a class="btn btn-ghost btn-sm" href="<?= url('admin/games.php?game=wordle') ?>">Zurücksetzen</a>
                <?php endif; ?>
                <span id="wordle-list-hint" class="text-muted" style="font-size:.8rem;">
                    <?= $query !== ''
                        ? nf(count($shownWords)) . ' von ' . nf(count($allWords)) . ' Treffern'
                        : nf(count($allWords)) . ' Wörter · Liste scrollbar' ?>
                </span>
            </form>
        </div>

        <?php if (!$shownWords): ?>
        <p class="text-muted word-admin-empty">Kein Wort passt zur Suche.</p>
        <?php else: ?>
        <form method="post" action="<?= url('admin/games.php') ?>" class="word-admin-remove-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="wordle_remove_word">
            <input type="hidden" name="q" value="<?= e($query) ?>">
            <div class="word-admin-scroll" role="region" aria-label="Wörtle-Wortliste"
                 aria-describedby="wordle-list-hint" tabindex="0">
                <ul class="word-admin-list">
                    <?php foreach ($shownWords as $word): ?>
                    <li class="word-admin-item">
                        <strong><?= e($word) ?></strong>
                        <?php if ($wordsReady): ?>
                        <button class="word-admin-remove" type="submit" name="word" value="<?= e($word) ?>"
                                aria-label="Wort „<?= e($word) ?>“ entfernen"
                                title="Wort „<?= e($word) ?>“ entfernen"
                                <?= count($allWords) <= 1 ? 'disabled' : '' ?>>
                            <?= icon('close', 13) ?>
                        </button>
                        <?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </form>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
</main>

<?php page_footer(); ?>
