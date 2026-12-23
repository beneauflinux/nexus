<?php
/**
 * Globale Hilfsfunktionen: Escaping, URLs, CSRF, Level-Berechnung,
 * Avatare, JSON-Ausgabe und kleine Utilities.
 */

/** HTML-Escaping (XSS-Schutz) */
function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Prüft, ob eine Tabelle existiert (für rückwärtskompatible Migrationen). */
function db_table_exists(string $table): bool
{
    static $cache = [];
    $name = str_replace('`', '', $table);
    if (array_key_exists($name, $cache)) return $cache[$name];
    try {
        $row = db_row(
            'SELECT 1 FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
              LIMIT 1',
            [$name]
        );
        $cache[$name] = (bool)$row;
    } catch (Throwable $e) {
        $cache[$name] = false;
    }
    return $cache[$name];
}

/** Prüft, ob eine Spalte existiert (für rückwärtskompatible Migrationen). */
function db_table_has_column(string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) return $cache[$key];
    try {
        $row = db_row(
            'SELECT 1 FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
              LIMIT 1',
            [str_replace('`', '', $table), $column]
        );
        $cache[$key] = (bool)$row;
    } catch (Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

/** Absolute URL innerhalb der Plattform (funktioniert auch in Unterverzeichnissen). */
function url(string $path = ''): string
{
    return BASE_URL . '/' . ltrim($path, '/');
}

/** Interne URL mit optionalem Rücksprungziel (?redirect=…). */
function url_with_redirect(string $path, ?string $redirectPath): string
{
    return url($path . ($redirectPath !== null ? '?redirect=' . rawurlencode($redirectPath) : ''));
}

/**
 * Änderungszeit einer Datei im Projektordner (0, wenn sie fehlt).
 */
function asset_mtime(string $path): int
{
    $file = APP_ROOT . '/' . ltrim($path, '/');
    $time = @filemtime($file);
    return $time === false ? 0 : (int)$time;
}

/**
 * URL einer Datei mit Cache-Buster aus ihrer Änderungszeit: ?v=<mtime>.
 *
 * Dadurch muss beim Release nichts von Hand hochgezählt werden – eine
 * geänderte Datei bekommt automatisch eine neue URL, der Browser lädt sie
 * neu und ein alter Cache kann sie nicht mehr ausliefern.
 */
function asset_url(string $path): string
{
    $stamp = asset_mtime($path);
    return url($path) . '?v=' . ($stamp > 0 ? $stamp : APP_VERSION);
}

/**
 * Gemeinsame Asset-Version: die jüngste Änderung in assets/, games/,
 * manifest.json und sw.js. Der Service Worker registriert sich mit dieser
 * Zahl in der URL und benennt seinen Cache danach – ändert sich ein Asset,
 * entsteht beim nächsten Besuch ein neuer Cache.
 */
function asset_version(): string
{
    static $version = null;
    if ($version !== null) {
        return $version;
    }

    // Rund 54 Dateien, einmal pro Seitenaufbau – das bleibt im Millisekunden-
    // bereich und braucht deshalb keinen Zwischenspeicher. So ist die Zahl
    // immer aktuell, auch direkt nach einem Deploy.
    $newest = 0;
    foreach (['assets', 'games'] as $dir) {
        $root = APP_ROOT . '/' . $dir;
        if (!is_dir($root)) {
            continue;
        }
        try {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                if ($file->isFile()) {
                    $newest = max($newest, (int)$file->getMTime());
                }
            }
        } catch (Throwable $e) {
            // Verzeichnis nicht lesbar → Fallback auf APP_VERSION
        }
    }
    foreach (['sw.js', 'manifest.json'] as $extra) {
        $newest = max($newest, asset_mtime($extra));
    }

    $version = $newest > 0 ? (string)$newest : APP_VERSION;
    return $version;
}

/** Pfad zu einem Spiel, relativ zum Projekt-Root (für Login-Rücksprünge). */
function game_path(string $gameKey): string
{
    static $folderMap = [
        'g2048'      => '2048',
        'maze'       => 'labyrinth',
        'blockblast' => 'block-blast',
    ];
    $folder = $folderMap[$gameKey] ?? $gameKey;
    return 'games/' . $folder . '/';
}

/** URL zu einem Spiel. Der Ordnername kann vom game_key abweichen (z. B. "g2048" → Ordner "2048"). */
function game_url(string $gameKey): string
{
    return url(game_path($gameKey));
}

/**
 * Projektinternes Rücksprungziel prüfen (z. B. "games/flappy/").
 *
 * Erlaubt nur relative Pfade aus Buchstaben, Zahlen und . _ - / ? = & %.
 * Schema, Host, Backslash, Steuerzeichen und ".."-Segmente sind damit
 * ausgeschlossen. Gibt null zurück, wenn das Ziel unbrauchbar ist.
 */
function safe_redirect_path(string $raw): ?string
{
    $path = trim($raw);
    if ($path === '' || strlen($path) > 500 || str_starts_with($path, '//')) return null;

    $path = ltrim($path, '/');
    if ($path === '' || str_contains($path, '..')) return null;
    return preg_match('#^[A-Za-z0-9_\-./?=&%]+$#', $path) === 1 ? $path : null;
}

/** Weiterleitung (relativ zum Projekt-Root) */
function redirect(string $path): void
{
    header('Location: ' . url($path));
    exit;
}

/** JSON-Antwort beenden */
function json_out(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/** JSON-Fehlerantwort */
function json_error(string $message, int $status = 400): void
{
    json_out(['ok' => false, 'error' => $message], $status);
}

// ---------------------------------------------------------------- CSRF

/** Aktuelles CSRF-Token (wird pro Session erzeugt) */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** Hidden-Input für klassische Formulare */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Gültiges CSRF-Token gesendet? Für klassische Formulare, die bei einem
 * abgelaufenen Token lieber selbst weiterleiten statt JSON anzuzeigen.
 */
function csrf_valid(): bool
{
    $sent = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return !empty($_SESSION['csrf_token'])
        && is_string($sent)
        && hash_equals($_SESSION['csrf_token'], $sent);
}

/** CSRF-Prüfung: Header X-CSRF-Token (AJAX) oder POST-Feld csrf_token */
function csrf_check(): void
{
    if (!csrf_valid()) {
        json_error('Ungültiges Sicherheitstoken (CSRF). Bitte Seite neu laden.', 403);
    }
}

// ---------------------------------------------------------------- Level / XP

/** XP, die für das Erreichen von Level $level nötig sind (kumulativ) */
function xp_for_level(int $level): int
{
    if ($level <= 1) return 0;
    return XP_BASE_STEP * ($level - 1) * $level / 2;
}

/**
 * Level aus Gesamt-XP berechnen.
 * @return array{0:int,1:int,2:int,3:int} [level, xpInAktuellemLevel, xpFürNächstesLevel, fortschrittProzent]
 */
function level_from_xp(int $xp): array
{
    $level = 1;
    while ($level < 999 && $xp >= xp_for_level($level + 1)) {
        $level++;
    }
    $start = xp_for_level($level);
    $end   = xp_for_level($level + 1);
    $in    = $xp - $start;
    $need  = max(1, $end - $start);
    $pct   = (int)round($in / $need * 100);
    return [$level, $in, $need, min(100, $pct)];
}

// ---------------------------------------------------------------- Avatar

/** Verfügbare Avatar-Farbverläufe */
function avatar_presets(): array
{
    // a1–a6 sind frei; c1–c14 sind Premium-Farben aus dem Shop. Die Prüfung
    // auf Besitz erfolgt beim Speichern bzw. beim Kauf, nicht hier.
    return ['a1', 'a2', 'a3', 'a4', 'a5', 'a6', 'c1', 'c2', 'c3', 'c4', 'c5', 'c6', 'c7', 'c8', 'c9', 'c10', 'c11', 'c12', 'c13', 'c14'];
}

/** Aufgelöste Avatar-Vorlage: gespeicherter Wert oder Standard aus dem Namen. */
function avatar_resolved_preset(?array $user): string
{
    $name   = $user['username'] ?? '?';
    $preset = $user['avatar'] ?? null;
    if (!in_array($preset, avatar_presets(), true)) {
        $preset = 'a' . ((crc32($name) % 6) + 1);
    }
    return $preset;
}

/** Avatar-HTML: Farbverlauf-Kreis mit Initiale */
function avatar_html(?array $user, int $size = 40, string $extraClass = ''): string
{
    $name    = $user['username'] ?? '?';
    $initial = mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8');
    $preset  = avatar_resolved_preset($user);
    $frame = $user['cosmetics']['avatar_frame'] ?? null;
    $frameClass = (is_string($frame) && function_exists('store_cosmetic_class'))
        ? store_cosmetic_class($frame)
        : '';
    $classes = 'avatar ' . e($preset);
    if ($frameClass !== '') $classes .= ' ' . e($frameClass);
    if ($extraClass !== '') $classes .= ' ' . e($extraClass);

    $fs = (int)round($size * 0.42);
    return '<span class="' . $classes . '" style="width:' . $size . 'px;height:' . $size . 'px;font-size:' . $fs . 'px">' . e($initial) . '</span>';
}

// ---------------------------------------------------------------- Utilities

/** Zeitstempel "vor X Minuten" */
function time_ago(?string $datetime): string
{
    if (!$datetime) return 'unbekannt';
    $ts  = strtotime($datetime);
    if ($ts === false) return 'unbekannt';
    $diff = time() - $ts;
    if ($diff < 60)      return 'gerade eben';
    if ($diff < 3600)    return 'vor ' . floor($diff / 60) . ' Min.';
    if ($diff < 86400)   return 'vor ' . floor($diff / 3600) . ' Std.';
    if ($diff < 604800) {
        $days = (int)floor($diff / 86400);
        return $days === 1 ? 'vor 1 Tag' : 'vor ' . $days . ' Tagen';
    }
    return date('d.m.Y', $ts);
}

/** Ist ein Nutzer online? (letzte Aktivität innerhalb der Schwelle) */
function is_online(?string $lastSeen): bool
{
    if (!$lastSeen) return false;
    return (time() - strtotime($lastSeen)) < (ONLINE_THRESHOLD_MINUTES * 60);
}

/** Sekunden als mm:ss formatieren */
function format_time(int $seconds): string
{
    $m = intdiv($seconds, 60);
    $s = $seconds % 60;
    if ($m >= 60) {
        return sprintf('%d:%02d:%02d', intdiv($m, 60), $m % 60, $s);
    }
    return sprintf('%d:%02d', $m, $s);
}

/**
 * Restzeit für Fristen lesbar machen: Tage und Stunden statt einer
 * Stundenzahl wie "166:12:00" (Quest-Fristen, Wochenziele).
 */
function format_remaining(int $seconds): string
{
    $seconds = max(0, $seconds);
    $days    = intdiv($seconds, 86400);
    $hours   = intdiv($seconds % 86400, 3600);
    $mins    = intdiv($seconds % 3600, 60);

    if ($days > 0) {
        $text = $days === 1 ? '1 Tag' : $days . ' Tagen';
        if ($hours > 0) {
            $text .= ' ' . $hours . ' Std.';
        }
        return $text;
    }
    if ($hours > 0) {
        return $hours . ' Std.' . ($mins > 0 ? ' ' . $mins . ' Min.' : '');
    }
    if ($mins > 0) {
        return $mins . ' Min.';
    }
    return 'unter einer Minute';
}

/** Deutsche Zahlenformatierung */
function nf($number): string
{
    return number_format((float)$number, 0, ',', '.');
}

/** Bilanz-Karte für Profil und Dashboard: Siege, Niederlagen und Unentschieden in einer Karte. */
function stat_record_card(int $wins, int $losses, int $draws): string
{
    return '<div class="stat-card stat-record">'
        . '<span class="stat-icon">' . icon('trophy', 18) . '</span>'
        . '<span class="stat-record-row"><strong>' . nf($wins) . '</strong><span>Siege</span></span>'
        . '<span class="stat-record-row"><strong>' . nf($losses) . '</strong><span>Niederlagen</span></span>'
        . '<span class="stat-record-row"><strong>' . nf($draws) . '</strong><span>Unentschieden</span></span>'
        . '</div>';
}

/** Nur erlaubte Schwierigkeitsgrade durchlassen */
function valid_difficulty(?string $d, bool $allowBoss = false): bool
{
    $valid = ['easy', 'medium', 'hard'];
    if ($allowBoss) $valid[] = 'boss';
    return in_array($d, $valid, true);
}

/** XSS/JSON-sicheres Einbetten von Daten in HTML-Attribute */
function json_attr(array $data): string
{
    return e(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP));
}

/** Deutsche Schwierigkeits-Labels */
function difficulty_label(string $d): string
{
    return ['easy' => 'Leicht', 'medium' => 'Mittel', 'hard' => 'Schwer', 'expert' => 'Experte', 'boss' => 'Boss'][$d] ?? $d;
}

/** Spiel-Icon (Emoji) passend zum cover_key */
function game_icon(string $coverKey): string
{
    $map = [
        'sudoku'      => '🔢',
        'tic-tac-toe' => '⭕',
        'memory'      => '🃏',
        'g2048'       => '🧊',
        'chess'       => '♟️',
        'blockfill'   => '🧱',
        'meowdoku'    => '👑',
        'connect-tracks' => '🚆',
        'maze'        => '🎨',
        'blockblast'  => '💥',
        'flappy'      => '🐤',
        'stack'       => '🏗️',
        'snake'       => '🐍',
        'wordle'      => '🅰️',
        'connect-four' => '🔴',
        'reversi'     => '⚫',
        'minesweeper' => '💣',
        'pong'        => '🏓',
        'default'     => '🎮',
    ];
    return $map[$coverKey] ?? $map['default'];
}

/**
 * SQL-Ausdruck für die Aktivität eines Spiels.
 *
 * Normale Spiele zählen eine Runde. Labyrinth, Blockfill und Kronendoku
 * bestehen aus mehreren Leveln bzw. Rätseln; dort zählt die Anzahl der
 * geschafften Einheiten, damit eine lange Runde nicht wie eine einzelne
 * Partie aussieht. Mindestens 1 pro gewerteter Runde, falls score_value bei
 * alten Einträgen 0 ist.
 */
function game_activity_sql(string $gameAlias = 'g', string $scoreAlias = 'gs'): string
{
    return "COALESCE(SUM(CASE WHEN {$gameAlias}.game_key IN ('maze','blockfill','meowdoku','connect-tracks')
        THEN GREATEST(1, COALESCE({$scoreAlias}.score_value, 1)) ELSE 1 END), 0)";
}

/**
 * Spielkarte für Startseite und Spiele-Bibliothek.
 * $variant: 'default' oder 'featured' (breite Karte mit größerer Grafik).
 * $favorite: markiert das Lieblingsspiel aus dem Pin; Abzeichen und Screenreader-Text
 * zeigt die Bibliothek nur in der Ansicht „Meine Spiele“ (Grid-Klasse is-mine).
 */
function game_card(array $game, ?array $stats = null, ?string $myBest = null, ?bool $hasSave = null, string $variant = 'default', bool $favorite = false): string
{
    $plays = (int)($stats['plays'] ?? 0);
    $achUser = current_user();
    $premium = !empty($game['is_premium']);
    $unlocked = !$premium || ($achUser && store_game_unlocked((int)$achUser['id'], $game));
    $locked = $premium && !$unlocked;
    // Spiele mit mehreren Leveln pro Runde werden nach Leveln statt nur nach
    // Runden gezählt. Sonst wirkt eine 15-Level-Runde wie eine einzige Partie.
    $multiLevel = in_array((string)$game['game_key'], ['maze', 'blockfill', 'meowdoku', 'connect-tracks'], true) && (int)($stats['units'] ?? 0) > 0;
    $units = (int)($stats['units'] ?? $plays);
    $activity = $multiLevel ? $units : $plays;
    $isPuzzleRun = in_array((string)$game['game_key'], ['meowdoku', 'connect-tracks'], true);
    $activityLabel = $isPuzzleRun ? 'Rätsel' : ($multiLevel ? 'Level' : 'Partien');
    $activityTitle = $isPuzzleRun ? 'Gelöste Rätsel aus allen Runden'
        : ($multiLevel ? 'Level aus allen Runden' : 'Abgeschlossene Partien');
    $achGroup = $achUser ? game_achievement_progress((string)$game['game_key'], (int)$achUser['id']) : null;
    if ($achGroup && (int)$achGroup['total'] <= 0) $achGroup = null;
    $target = game_url((string)$game['game_key']);
    $saved = (bool)($hasSave ?? false);
    $buttonLabel = $locked ? 'Freischalten' : ($saved ? 'Weiter spielen' : 'Spielen');
    $classes = 'game-card card-hover' . ($variant === 'featured' ? ' is-featured' : '') . ($favorite ? ' is-favorite' : '');

    ob_start(); ?>
    <article class="<?= e($classes) ?>">
        <a class="game-cover cover-<?= e($game['cover_key']) ?>" href="<?= $target ?>" tabindex="-1" aria-hidden="true">
            <?= game_art((string)$game['cover_key']) ?>
            <?php if ($locked): ?>
            <span class="game-cover-badge"><?= icon('lock', 11) ?> Premium</span>
            <?php endif; ?>
            <?php if ($favorite): ?>
            <span class="game-fav-badge"><?= icon('star', 11) ?> Lieblingsspiel</span>
            <?php endif; ?>
        </a>
        <div class="card-body">
            <div class="card-meta">
                <span class="cat"><?= e($game['category']) ?></span>
                <span class="plays" title="<?= e($activityTitle) ?>"><?= nf($activity) ?> <?= $activityLabel ?></span>
            </div>
            <h3><a href="<?= $target ?>"><?= e($game['name']) ?></a><?php if ($favorite): ?><span class="sr-only game-fav-sr"> – Lieblingsspiel</span><?php endif; ?></h3>
            <p class="game-desc"><?= e($game['description']) ?></p>
            <?php if ($locked || $achGroup): ?>
            <div class="card-tags">
                <?php if ($locked): ?>
                <span class="badge badge-medium"><?= icon('lock', 11) ?> <?= nf((int)($game['unlock_price'] ?? 0)) ?> Punkte</span>
                <span class="badge badge-level">ab Level <?= (int)($game['unlock_min_level'] ?? 1) ?></span>
                <?php elseif ($achGroup): ?>
                <span class="badge badge-level" title="Deine Erfolge in diesem Spiel – im Spiel aufklappbar">
                    <?= icon('trophy', 11) ?> <?= (int)$achGroup['unlocked'] ?>/<?= (int)$achGroup['total'] ?> Erfolge
                </span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <div class="card-foot">
                <?php if ($myBest !== null): ?>
                <span class="best">Bestwert <strong><?= e($myBest) ?></strong></span>
                <?php elseif ($saved): ?>
                <span class="best">Spielstand gespeichert</span>
                <?php else: ?>
                <span class="best">Direkt im Browser</span>
                <?php endif; ?>
                <a class="btn <?= $variant === 'featured' ? 'btn-primary' : 'btn-ghost' ?> btn-sm" href="<?= $target ?>">
                    <?= e($buttonLabel) ?> <?= icon('play', 14) ?>
                </a>
            </div>
        </div>
    </article>
    <?php
    return ob_get_clean();
}

// ------------------------------------------------------------------ Kompatibilität

// ------------------------------------------------------------------ Bestwerte

/**
 * Persönlicher Bestwert eines Spiels aus den serverseitig geprüften
 * Wertungen in game_scores – nie aus dem localStorage des Geräts.
 */
function game_personal_best(int $userId, string $gameKey): int
{
    return (int)db_val(
        'SELECT COALESCE(MAX(gs.score_value), 0) FROM game_scores gs
           JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ? AND g.game_key = ?',
        [$userId, $gameKey]
    );
}

// ------------------------------------------------------------------ Deploy-Status

/** Pfad der Statusdatei, die scripts/post-deploy.php nach jedem Lauf schreibt. */
function deploy_status_path(): string
{
    return APP_ROOT . '/storage/logs/deploy-status.json';
}

/** Letzten Deploy-Status lesen (null, wenn noch keiner geschrieben wurde). */
function deploy_status_read(): ?array
{
    $file = deploy_status_path();
    if (!is_file($file)) return null;
    $raw = @file_get_contents($file);
    if (!is_string($raw) || $raw === '') return null;
    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['checked_at_ts'], $data['ok'])) return null;
    return $data;
}

/** Deploy-Status schreiben; false, wenn die Datei nicht geschrieben werden kann. */
function deploy_status_write(array $status): bool
{
    $file = deploy_status_path();
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $json = json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) return false;
    return @file_put_contents($file, $json, LOCK_EX) !== false;
}

/** PHP-8-Helfer für ältere PHP-7.4-Installationen (Achievements nutzen sie). */
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool
    {
        return $needle === '' || strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool
    {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}
