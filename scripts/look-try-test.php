<?php
/**
 * Look-Anprobe für alle 18 Spiele
 * ============================================================================
 * Prüft die allgemeine Anprobe im Looks-Tab ohne und mit HTTP-Server:
 *   - Definitionen: 18 Spiele, je Spiel mindestens zwei Farb-Slots, Effekte
 *     nie in der Anprobe, jede Auswahl hat Standard plus Katalog-Looks.
 *   - Regeln: Messwerte, Ergebnismatrix, Warnungen (Stack genau 3 Paare,
 *     Flappy/Minesweeper/Labyrinth/Krondoku/Schach/Reversi warnen, die übrigen
 *     Spiele warnen bei keiner Kombination), Standard ist überall lesbar.
 *   - Filter- und Farbmathematik, Cache, GET-Auswahl (leer = Standard,
 *     ungültig = angelegter Look), Reihenfolge der Looks.
 *   - HTML je Spiel: Auswahlfelder, Canvas oder DOM-Szene, Prüfwerte-Liste,
 *     Status, keine Effekt-Optionen.
 *   - HTTP: alle 18 Seiten liefern die Anprobe; Warnung per GET; angelegtes
 *     Set und GET-Überschreibung nur eines Slots; Karten- und Set-Links;
 *     Effektkarten ohne Anprobe-Link; GET kauft und rüstet nichts aus.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/look-try-test.php [URL]
 */

declare(strict_types=1);

$httpUrl = trim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: '')));
if ($httpUrl !== '') putenv('NEXUS_BASE_URL=' . rtrim($httpUrl, '/'));
else $httpUrl = 'http://127.0.0.1:8080';

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/game_look_try.php';
require_once __DIR__ . '/lib/test-guard.php';
test_guard('scripts/look-try-test.php');

const LT_PASSWORD = 'LookTryTest123!';

$checks = 0;
$failures = 0;
$createdIds = [];

function lt_check(string $label, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failures++;
    echo "  ✗ {$label}" . ($detail !== '' ? ' – ' . $detail : '') . "\n";
}

/** Spielinformation wie sie shop.php für den Looks-Tab baut (ohne Effekte). */
function lt_game_info(string $gameKey): array
{
    $info = game_cosmetic_games()[$gameKey];
    $all = array_filter(
        game_cosmetic_items_for_game($gameKey, false),
        static fn(array $item): bool => ($item['is_active'] ?? true) || ($item['slot'] ?? '') === 'effect'
    );
    $info['items'] = array_filter($all, static fn(array $item): bool => (string)($item['slot'] ?? '') !== 'effect');
    $info['earned'] = game_cosmetic_earned_items($gameKey);
    $info['sets'] = store_active_game_sets($gameKey);
    return $info;
}

/** Ausschnitt einer Karte anhand ihrer ID. */
function lt_card(string $html, string $cardId): string
{
    $pos = strpos($html, 'id="' . $cardId . '"');
    if ($pos === false) return '';
    $start = strrpos(substr($html, 0, $pos), '<article');
    $end = strpos($html, '</article>', $pos);
    if ($start === false || $end === false) return '';
    return substr($html, $start, $end - $start + strlen('</article>'));
}

/** HTML des Anprobe-Abschnitts. */
function lt_section(string $html): string
{
    $pos = strpos($html, 'data-look-preview="');
    if ($pos === false) return '';
    $start = strrpos(substr($html, 0, $pos), '<section');
    $end = strpos($html, '</section>', $pos);
    if ($start === false || $end === false) return '';
    return substr($html, $start, $end - $start + strlen('</section>'));
}

// ------------------------------------------------------------------ Katalog
$defs = game_look_try_defs();
lt_check('18 Spiele haben eine Anprobe', count($defs) === 18 && count(array_filter(array_keys($defs), 'game_look_try_supported')) === 18,
    implode(',', array_keys($defs)));
lt_check('Kein Spiel hat einen Effekt-Slot in der Anprobe',
    !array_filter($defs, static fn(array $def): bool => in_array('effect', $def['slots'], true)));
lt_check('Unbekanntes Spiel und Effekt-Slot sind nicht anprobierbar',
    !game_look_try_supported('effect') && !game_look_try_supported('gibt-es-nicht'));

$gameInfos = [];
foreach ($defs as $gameKey => $def) {
    $info = lt_game_info($gameKey);
    $gameInfos[$gameKey] = $info;
    $choices = game_look_try_choices($gameKey, $info);
    lt_check("{$gameKey}: Auswahlfelder, Standard und Katalog-Looks",
        array_keys($choices) === $def['slots']
        && count($choices) >= 2
        && !in_array('effect', array_keys($choices), true)
        && array_reduce(array_keys($choices), static function (bool $ok, string $slot) use ($choices, $def): bool {
            return $ok && isset($choices[$slot]['']) && ($choices[$slot]['']['name'] ?? '') === ($def['std'][$slot] ?? '');
        }, true)
        && count(array_filter(array_keys($choices), static fn(string $slot): bool => count($choices[$slot]) > 1)) >= 1);
    $items = [];
    foreach ($choices as $slot => $opts) {
        if (count($opts) < 2) $items[] = $slot;
    }
    lt_check("{$gameKey}: jeder Slot hat mindestens einen wählbaren Look", $items === [], implode(',', $items));
}

// Effekte stehen nie zur Auswahl.
$effectKeys = [];
foreach (game_cosmetic_items() as $key => $item) {
    if ((string)($item['slot'] ?? '') === 'effect') $effectKeys[] = (string)$key;
}
$leaked = [];
foreach ($defs as $gameKey => $def) {
    $choices = game_look_try_choices($gameKey, $gameInfos[$gameKey]);
    foreach ($choices as $slot => $opts) {
        foreach (array_keys($opts) as $choiceKey) {
            if (in_array((string)$choiceKey, $effectKeys, true)) $leaked[] = $gameKey . ':' . $choiceKey;
        }
    }
}
lt_check('Effekt-Looks erscheinen in keinem Auswahlfeld', $leaked === [], implode(',', $leaked));

// ------------------------------------------------------------------ Matrix und Regeln
$expectedWarnings = [
    'flappy' => 170, 'snake' => 0, 'stack' => 3, 'pong' => 0, 'sudoku' => 0,
    'minesweeper' => 40, 'g2048' => 0, 'blockblast' => 0, 'blockfill' => 0,
    'maze' => 6, 'meowdoku' => 10, 'connect-tracks' => 0, 'chess' => 4,
    'connect-four' => 0, 'reversi' => 3, 'memory' => 0, 'tic-tac-toe' => 0, 'wordle' => 0,
];

$builds = [];
foreach ($defs as $gameKey => $def) {
    $info = $gameInfos[$gameKey];
    $build = game_look_try_build($gameKey, $info, [], []);
    $builds[$gameKey] = $build;
    $config = $build['config'];
    $choices = $build['choices'];
    $slots = $def['slots'];
    $comboCount = 1;
    foreach ($choices as $opts) $comboCount *= count($opts);

    // Ergebnismatrix gegen Definition und Auswahl prüfen.
    $recomputed = [];
    foreach ($config['results'] as $comboKey => $values) {
        $parts = explode('|', (string)$comboKey);
        $selection = [];
        $valid = count($parts) === count($slots);
        foreach ($slots as $i => $slot) {
            $key = (string)($parts[$i] ?? '');
            if ($valid && !isset($choices[$slot][$key])) $valid = false;
            $selection[$slot] = $key;
        }
        if (!$valid || !is_array($values) || count($values) !== count($def['checks'])) {
            $recomputed['ungueltig'] = true;
            continue;
        }
        $warn = !game_look_try_ok($def['checks'], $values);
        if ($warn) $recomputed[] = array_values($selection);
    }
    $configWarnings = $config['warnings'] ?? [];
    lt_check("{$gameKey}: Matrix deckt alle {$comboCount} Kombinationen mit Prüfwerten",
        count($config['results']) === $comboCount
        && !isset($recomputed['ungueltig'])
        && count($config['checks']) === count($def['checks'])
        && ($config['game'] ?? '') === $gameKey
        && ($config['slots'] ?? []) === $slots
        && count($config['order'] ?? []) === array_sum(array_map(static fn(array $opts): int => count($opts) - 1, $choices))
        && count($configWarnings) === ($expectedWarnings[$gameKey] ?? -1),
        'Kombis=' . count($config['results']) . ' Warnungen=' . count($configWarnings) . ' erwartet=' . ($expectedWarnings[$gameKey] ?? -1));
    $recomputedPairs = $recomputed;
    unset($recomputedPairs['ungueltig']);
    lt_check("{$gameKey}: Warnliste stimmt mit den Prüfwerten überein",
        $recomputedPairs === $configWarnings, json_encode(array_slice($recomputedPairs, 0, 3)));

    // Standard ist überall lesbar und jede Regel liefert einen Wert.
    $status = $build['status'];
    $standardValues = $config['results'][''] ?? null;
    if (!$standardValues) {
        $standardValues = $config['results'][implode('|', array_fill(0, count($slots), ''))] ?? [];
    }
    $allMeasured = count($standardValues) === count($def['checks']);
    foreach ($def['checks'] as $i => $check) {
        // Reversi prüft den Stein-Rand nur, wenn ein Look einen Rand setzt.
        if (($standardValues[$i] ?? null) === null && !($gameKey === 'reversi' && ($check['label'] ?? '') === 'Stein-Rand vor Brett')) {
            $allMeasured = false;
        }
    }
    lt_check("{$gameKey}: Standard ist ohne Warnung und alle Regeln messbar",
        empty($status['warn']) && ($status['badge'] ?? '') === 'Gut lesbar'
        && ($status['text'] ?? '') === $def['ok_text']
        && $allMeasured && count($status['list']) === count($def['checks']),
        json_encode($status['list']));

    // Darstellung der Prüfwerte.
    $listOk = true;
    foreach ($status['list'] as $entry) {
        if (!is_string($entry['label']) || $entry['label'] === '' || !in_array($entry['unit'], ['ratio', 'delta'], true)
            || !is_string(game_look_try_format_value($entry['value'], $entry['unit']))
            || !str_starts_with(game_look_try_format_min($entry['min'], $entry['unit']), 'mind. ')) {
            $listOk = false;
        }
    }
    lt_check("{$gameKey}: Prüfwerte-Liste ist vollständig und formatiert", $listOk);
    if (!empty($status['warn'])) echo '  Hinweis: Standard warnt bei ' . $gameKey . "\n";
}

lt_check('Stack warnt weiterhin vor genau den drei Paaren',
    $builds['stack']['config']['warnings'] === [
        ['stack_blocks_ice', 'stack_sky_ice'],
        ['stack_blocks_boss', 'stack_sky_ice'],
        ['stack_blocks_phoenix', 'stack_sky_sunset'],
    ], json_encode($builds['stack']['config']['warnings']));

// Warn-Beispiele für GET- und DOM-Prüfungen.
$knownWarnings = [
    'flappy' => ['bird' => '', 'pipes' => '', 'sky' => 'flappy_sky_desert'],
    'minesweeper' => ['tiles' => '', 'flags' => 'minesweeper_flags_coral', 'board' => ''],
    'maze' => ['walls' => '', 'path' => 'maze_path_dusk'],
    'meowdoku' => ['board' => '', 'crowns' => 'meowdoku_crowns_rose'],
    'chess' => ['board' => 'chess_board_midnight', 'pieces' => ''],
    'reversi' => ['board' => '', 'discs' => 'reversi_discs_ai'],
];
$badKnown = [];
foreach ($knownWarnings as $gameKey => $selection) {
    foreach ($selection as $slot => $key) {
        if (!isset($builds[$gameKey]['choices'][$slot][$key])) $badKnown[] = $gameKey . '.' . $slot . '=' . $key;
    }
    $warnBuild = game_look_try_build($gameKey, $gameInfos[$gameKey], [], []);
    $status = game_look_try_status($warnBuild['config'], $selection);
    if (empty($status['warn']) || !str_contains((string)$status['text'], 'Zu wenig Kontrast bei: ')) {
        $badKnown[] = $gameKey . ': keine Warnung';
    }
}
lt_check('Bekannte Warnkombinationen schlagen an und nennen die Regel', $badKnown === [], implode(', ', $badKnown));

// ------------------------------------------------------------------ Auswahl und GET
$sudokuChoices = $builds['sudoku']['choices'];
$gridKey = '';
$numbersKey = '';
foreach ($sudokuChoices['grid'] as $key => $choice) {
    if ((string)$key !== '' && ($choice['group'] ?? '') === 'Kaufbar') { $gridKey = (string)$key; break; }
}
foreach ($sudokuChoices['numbers'] as $key => $choice) {
    if ((string)$key !== '' && ($choice['group'] ?? '') === 'Kaufbar') { $numbersKey = (string)$key; break; }
}
$equipped = ['sudoku.grid' => $gridKey];
$pick = game_look_try_selection('sudoku', $sudokuChoices, $equipped, ['try_numbers' => $numbersKey]);
lt_check('GET ergänzt den angelegten Look um einen Slot',
    $pick === ['grid' => $gridKey, 'numbers' => $numbersKey], json_encode($pick));
$pick = game_look_try_selection('sudoku', $sudokuChoices, $equipped, ['try_grid' => '', 'try_numbers' => 'fremd']);
lt_check('Leeres GET setzt zurück, ungültiges GET bleibt beim Angelegten',
    $pick === ['grid' => '', 'numbers' => ''], json_encode($pick));
$pick = game_look_try_selection('sudoku', $sudokuChoices, ['sudoku.grid' => 'gibt-es-nicht'], []);
lt_check('Ungültiger angelegter Look fällt auf Standard zurück', $pick === ['grid' => '', 'numbers' => '']);

$gridChoice = $sudokuChoices['grid'][$gridKey];
$numChoice = $sudokuChoices['numbers'][$numbersKey];
$merged = game_look_try_merged_css('sudoku', $sudokuChoices, ['grid' => $gridKey, 'numbers' => '']);
$selectedItems = game_look_try_selected_items('sudoku', $sudokuChoices, ['grid' => $gridKey, 'numbers' => '']);
lt_check('Auswahl liefert CSS und Helligkeitsstufe des Looks',
    ($merged[1] ?? 'x') === ($gridChoice['tone'] ?? '') && ($merged[0] ?? []) === ($gridChoice['css'] ?? [])
    && count($selectedItems) === 1 && ($selectedItems[0]['key'] ?? '') === $gridKey,
    json_encode($merged));
$tone = game_look_try_merged_css('sudoku', $sudokuChoices, ['grid' => '', 'numbers' => $numbersKey]);
lt_check('Zahlen-Look allein liefert die Zahlen-CSS des Looks',
    ($tone[1] ?? 'x') === ($numChoice['tone'] ?? '') && ($tone[0] ?? []) === ($numChoice['css'] ?? []),
    json_encode($tone));

// ------------------------------------------------------------------ Filter und Farben
$gray = game_look_try_filter_apply('#ff0000', 'grayscale(1)');
$inverted = game_look_try_filter_apply('#000000', 'invert(1)');
$rotated = game_look_try_filter_apply('#ff0000', 'hue-rotate(120deg)');
$bright = game_look_try_filter_apply('#808080', 'brightness(2)');
[$grayR, $grayG, $grayB] = array_map('hexdec', str_split(substr($gray, 1), 2));
[$rotR, $rotG, $rotB] = array_map('hexdec', str_split(substr($rotated, 1), 2));
[$briR] = array_map('hexdec', str_split(substr($bright, 1), 2));
lt_check('CSS-Filter: grayscale, invert, hue-rotate und brightness',
    $grayR === $grayG && $grayG === $grayB
    && $inverted === '#ffffff' && $rotR <= 3 && $rotG >= 100 && $rotG > $rotR && $rotB <= 3
    && $briR >= 250 && game_look_try_filter_apply('#ff0000', '') === '#ff0000',
    json_encode([$gray, $inverted, $rotated, $bright]));
lt_check('Verlaufsparameter und Mindestkontrast werden berechnet',
    game_look_try_stops('linear-gradient(145deg, #111111, #333333)') === ['#111111', '#333333']
    && abs(game_look_try_min_ratio(['#000000'], ['#ffffff']) - 21.0) < 0.01
    && game_look_try_min_ratio(['#777777'], ['#777777']) === 1.0);
$defaultsPalette = game_look_try_palette('snake', $builds['snake']['choices'], ['skin' => '', 'food' => '', 'board' => '']);
lt_check('Snake hat eine vollständige Standard-Palette',
    ($defaultsPalette['snake_light'] ?? '') !== '' && ($defaultsPalette['board_sky_top'] ?? '') !== ''
    && count($defaultsPalette) >= 15, (string)count($defaultsPalette));

// ------------------------------------------------------------------ Szenen und HTML
$sceneErrors = [];
foreach ($defs as $gameKey => $def) {
    $scene = game_look_try_scene_html($gameKey);
    if ($def['canvas']) {
        if ($scene !== '') $sceneErrors[] = $gameKey . ': Canvas-Spiel hat DOM-Szene';
        continue;
    }
    if ($scene === '' || !str_contains($scene, 'lt-') || !str_contains($scene, 'aria-hidden="true"')) {
        $sceneErrors[] = $gameKey . ': DOM-Szene fehlt';
    }
}
lt_check('Alle 14 DOM-Spiele haben eine eigene Szene, Canvas-Spiele nicht', $sceneErrors === [], implode(', ', $sceneErrors));

$htmlErrors = [];
foreach ($defs as $gameKey => $def) {
    $build = $builds[$gameKey];
    $html = game_look_try_render_section($gameKey, $build);
    $section = lt_section($html);
    if ($section === '' || !str_contains($section, 'data-look-preview="') || !str_contains($section, 'Prüfwerte')
        || substr_count($section, 'data-ok="') !== count($def['checks'])
        || !str_contains($section, 'data-try-checks-summary') || !str_contains($section, 'look-try-status is-ok')
        || !str_contains($section, 'aria-label="Anprobe: ')) {
        $htmlErrors[] = $gameKey . ': Abschnitt unvollständig';
        continue;
    }
    foreach ($def['slots'] as $slot) {
        if (!str_contains($section, 'data-try-slot-select="' . $slot . '"') || !str_contains($section, 'data-try-' . $slot . '=""')) {
            $htmlErrors[] = $gameKey . ': Select ' . $slot;
        }
    }
    if ($def['canvas'] && !str_contains($section, 'id="look-try-canvas"')) $htmlErrors[] = $gameKey . ': Canvas';
    if (!$def['canvas'] && (!str_contains($section, 'data-try-scene') || !str_contains($section, 'data-try-game="' . $gameKey . '"'))) {
        $htmlErrors[] = $gameKey . ': Szene';
    }
    foreach ($effectKeys as $effectKey) {
        if (str_contains($section, 'value="' . $effectKey . '"')) $htmlErrors[] = $gameKey . ': Effekt ' . $effectKey;
    }
    if (!str_contains($section, 'n von n Regeln') && !str_contains($section, count($def['checks']) . ' von ' . count($def['checks']) . ' Regeln erfüllt')) {
        $htmlErrors[] = $gameKey . ': Zusammenfassung';
    }
}
lt_check('HTML der Anprobe enthält Auswahl, Bühne, Prüfwerte und keine Effekte', $htmlErrors === [], implode('; ', array_slice($htmlErrors, 0, 5)));

$warnHtml = game_look_try_render_section('chess', game_look_try_build('chess', $gameInfos['chess'], [], ['try_board' => 'chess_board_midnight']));
lt_check('Warnauswahl im HTML: Status, Text und fehlgeschlagene Regel',
    str_contains($warnHtml, 'look-try-status is-warn') && str_contains($warnHtml, 'data-warn="1"')
    && str_contains($warnHtml, 'Kontrast gering') && str_contains($warnHtml, 'Figuren vor den Feldern')
    && str_contains($warnHtml, 'Helle vor dunkler Fläche')
    && preg_match('/<li data-ok="0">/', $warnHtml) === 1,
    'Warnzustand fehlt');

// ------------------------------------------------------------------ Cache
$cacheFile = APP_ROOT . '/storage/cache/look-try-stack.json';
$cacheOk = true;
foreach (array_keys($defs) as $gameKey) {
    $file = APP_ROOT . '/storage/cache/look-try-' . $gameKey . '.json';
    if (!is_file($file) || filesize($file) < 100) $cacheOk = false;
}
$a = game_look_try_matrix('chess', $builds['chess']['choices']);
$b = game_look_try_matrix('chess', $builds['chess']['choices']);
lt_check('Matrix wird je Spiel zwischengespeichert und wiederholt gleich geliefert',
    $cacheOk && is_array($a) && $a === $b
    && ($a['results'] ?? null) === $builds['chess']['config']['results']
    && ($a['warnings'] ?? null) === $builds['chess']['config']['warnings'],
    $cacheFile);

// ------------------------------------------------------------------ HTTP-Teil
final class LtClient
{
    private string $base;
    private string $jar;

    public function __construct(string $base)
    {
        $this->base = rtrim($base, '/');
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nxs_looktry_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    /** @return array{code:int, body:string, location:string} */
    public function request(string $method, string $path, ?array $form = null): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_TIMEOUT => 30,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query((array)$form));
        }
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $location = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);
        return ['code' => $code, 'body' => is_string($raw) ? $raw : '', 'location' => $location];
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->request('GET', '/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) return false;
        $this->request('POST', '/login.php', ['csrf_token' => $m[1], 'identity' => $identity, 'password' => $password]);
        $dash = $this->request('GET', '/dashboard.php');
        return str_contains($dash['body'], 'name="csrf-token"');
    }
}

$userId = 0;
try {
    $username = 'lt_shop_' . bin2hex(random_bytes(4));
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(LT_PASSWORD, PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    $createdIds[] = $userId;
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, ?, ?, ?)',
        [$userId, 5000, xp_for_level(30), 30]);

    // Fixture: Papier-Set für Sudoku anlegen (Kauf wird in store-test geprüft).
    $paperSet = $gameInfos['sudoku']['sets']['set_sudoku_paper'] ?? null;
    if ($paperSet === null) throw new RuntimeException('Set set_sudoku_paper fehlt');
    foreach ((array)$paperSet['items'] as $part) {
        dbq('INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "cosmetic", 0, NOW())',
            [$userId, (string)$part['key']]);
        dbq('INSERT INTO user_cosmetic_equipment (user_id, slot, item_key, updated_at) VALUES (?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE item_key = VALUES(item_key), updated_at = NOW()',
            [$userId, game_cosmetic_slot_key($part), (string)$part['key']]);
    }
    $entitlementCount = (int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ?', [$userId]);

    $client = new LtClient($httpUrl);
    lt_check('HTTP: Testkonto meldet sich an', $client->login($username, LT_PASSWORD));

    $httpErrors = [];
    $warnGameHtml = [];
    foreach (array_keys($defs) as $gameKey) {
        $res = $client->request('GET', '/shop.php?tab=looks&game=' . rawurlencode($gameKey));
        $body = $res['body'];
        $section = lt_section($body);
        if ($res['code'] !== 200 || $section === '' || !str_contains($body, 'assets/js/look-preview.js')
            || !str_contains($body, 'assets/css/look-try.css') || !str_contains($body, 'data-look-preview="')) {
            $httpErrors[] = $gameKey . ': HTTP ' . $res['code'];
            continue;
        }
        foreach ($defs[$gameKey]['slots'] as $slot) {
            if (!str_contains($section, 'data-try-slot-select="' . $slot . '"')) $httpErrors[] = $gameKey . ': Select ' . $slot;
        }
        if (substr_count($section, '<li data-ok="') !== count($defs[$gameKey]['checks'])) $httpErrors[] = $gameKey . ': Prüfwerte';
        if ($defs[$gameKey]['canvas']) {
            if (!str_contains($section, 'id="look-try-canvas"')) $httpErrors[] = $gameKey . ': Canvas';
        } else {
            if (!str_contains($section, 'data-try-scene') || !str_contains($section, 'class="look-try-dom"')) $httpErrors[] = $gameKey . ': Szene';
        }
        foreach ($effectKeys as $effectKey) {
            if (str_contains($section, 'value="' . $effectKey . '"')) $httpErrors[] = $gameKey . ': Effekt ' . $effectKey;
        }
        if (!str_contains($section, 'look-try-status is-ok') || !str_contains($section, 'Prüfwerte')) $httpErrors[] = $gameKey . ': Standardstatus';
        $warnGameHtml[$gameKey] = $body;
    }
    lt_check('HTTP: alle 18 Spiele liefern Anprobe mit Bühne, Prüfwerten und ohne Effekte', $httpErrors === [], implode('; ', array_slice($httpErrors, 0, 6)));

    // Sudoku: angelegtes Set ist ausgewählt.
    $sudokuHtml = $warnGameHtml['sudoku'] ?? '';
    $sudokuSection = lt_section($sudokuHtml);
    $paperNames = [];
    $setParts = [];
    foreach ((array)$paperSet['items'] as $part) {
        $paperNames[(string)$part['slot']] = (string)$part['name'];
        $setParts[(string)$part['slot']] = (string)$part['key'];
    }
    $expectedSetLabel = 'aria-label="Anprobe: ' . $paperNames['grid'] . ' mit ' . $paperNames['numbers'] . '"';
    $selectedGrid = '<option value="' . e($gridKey) . '" selected>' . e($paperNames['grid']) . '</option>';
    $selectedNumbers = '<option value="' . e($numbersKey) . '" selected>' . e($paperNames['numbers']) . '</option>';
    lt_check('HTTP: angelegtes Set startet in der Anprobe',
        str_contains($sudokuSection, $selectedGrid) && str_contains($sudokuSection, $selectedNumbers)
        && str_contains($sudokuSection, 'look-try-status is-ok') && str_contains($sudokuSection, $expectedSetLabel),
        $expectedSetLabel);

    // GET überschreibt nur einen Slot.
    $one = $client->request('GET', '/shop.php?tab=looks&game=sudoku&try_numbers=');
    $oneSection = lt_section($one['body']);
    lt_check('HTTP: GET leert nur den gewählten Slot, der Rest bleibt angelegt',
        str_contains($oneSection, $selectedGrid)
        && preg_match('/<option value="" selected>Standard<\/option>/', $oneSection) === 1
        && !str_contains($oneSection, $selectedNumbers)
        && str_contains($oneSection, 'aria-label="Anprobe: ' . $paperNames['grid'] . ' mit Standard-Zahlen"'),
        'GET-Auswahl falsch');
    $foreign = $client->request('GET', '/shop.php?tab=looks&game=sudoku&try_grid=stack_blocks_boss');
    lt_check('HTTP: fremder Schlüssel wird ignoriert und bleibt beim angelegten Look',
        str_contains(lt_section($foreign['body']), $selectedGrid)
        && !str_contains($foreign['body'], 'stack_blocks_boss'));

    // Warnungen per GET.
    $chessWarn = $client->request('GET', '/shop.php?tab=looks&game=chess&try_board=chess_board_midnight&try_pieces=');
    $chessSection = lt_section($chessWarn['body']);
    $chessBuild = game_look_try_build('chess', $gameInfos['chess'], [], ['try_board' => 'chess_board_midnight', 'try_pieces' => '']);
    lt_check('HTTP: Schach warnt vor dunklem Brett mit Standard-Figuren',
        str_contains($chessSection, 'look-try-status is-warn') && str_contains($chessSection, 'data-warn="1"')
        && str_contains($chessSection, 'Kontrast gering')
        && str_contains($chessSection, e((string)$chessBuild['status']['text']))
        && preg_match('/<li data-ok="0">/', $chessSection) === 1
        && str_contains($chessSection, '1 von 2 Regeln erfüllt'),
        e((string)$chessBuild['status']['text']));
    $stackWarn = $client->request('GET', '/shop.php?tab=looks&game=stack&try_blocks=stack_blocks_boss&try_sky=stack_sky_ice');
    lt_check('HTTP: Stack warnt vor Boss-Blöcken mit Polarhimmel',
        str_contains(lt_section($stackWarn['body']), 'look-try-status is-warn')
        && str_contains($stackWarn['body'], 'Anprobe: Boss-Blöcke mit Polarhimmel')
        && str_contains($stackWarn['body'], 'alle 46'));
    $flappyWarn = $client->request('GET', '/shop.php?tab=looks&game=flappy&try_bird=&try_pipes=&try_sky=flappy_sky_desert');
    $flappySection = lt_section($flappyWarn['body']);
    lt_check('HTTP: Flappy warnt vor Wüstenhimmel mit Standard-Vogel und -Röhren',
        str_contains($flappySection, 'look-try-status is-warn')
        && str_contains($flappySection, 'data-warn="1"')
        && str_contains($flappySection, 'Zu wenig Kontrast bei: '),
        'Flappy-Warnung fehlt');

    // Links auf Karten und Sets (Sudoku: Papier-Set angelegt).
    $numberCard = lt_card($sudokuHtml, 'item-' . $numbersKey);
    lt_check('HTTP: Zahlen-Karte bietet Anprobe mit angelegtem Gitter',
        $numbersKey !== '' && $numberCard !== ''
        && str_contains($numberCard, 'data-try-slot="numbers"')
        && str_contains($numberCard, 'data-try-item="' . $numbersKey . '"')
        && str_contains($numberCard, 'try_grid=' . rawurlencode($gridKey) . '&amp;try_numbers=' . rawurlencode($numbersKey) . '#anprobe')
        && str_contains($numberCard, 'aria-label="Anprobe: '),
        $numbersKey);
    $paperCard = lt_card($sudokuHtml, 'set-set_sudoku_paper');
    lt_check('HTTP: Set-Karte bietet Anprobe des ganzen Sets',
        $paperCard !== '' && str_contains($paperCard, 'data-try-slot="set"')
        && str_contains($paperCard, 'data-try-set=')
        && str_contains($paperCard, 'data-try-grid="' . e($setParts['grid']) . '"')
        && str_contains($paperCard, 'data-try-numbers="' . e($setParts['numbers']) . '"')
        && str_contains($paperCard, 'try_grid=' . rawurlencode($setParts['grid']) . '&amp;try_numbers=' . rawurlencode($setParts['numbers']) . '#anprobe')
        && str_contains($paperCard, 'aria-label="Anprobe: ' . e((string)$paperSet['name']) . '"'),
        json_encode($setParts));
    $snakeHtml = $warnGameHtml['snake'] ?? '';
    $winterPackageCard = lt_card($snakeHtml, 'set-set_winter');
    lt_check('HTTP: Spielseite zeigt das passende Paket mit Teil-Anprobe',
        str_contains($snakeHtml, 'Pakete mit Schlange')
        && $winterPackageCard !== ''
        && str_contains($winterPackageCard, 'shop-set-part-try')
        && str_contains($winterPackageCard, 'game=snake&amp;try_skin=snake_skin_ice#anprobe'),
        'Paket-Karte auf der Spielseite fehlt');
    $partTry = $client->request('GET', '/shop.php?tab=looks&game=snake&try_skin=snake_skin_ice');
    lt_check('HTTP: Paket-Teil-Anprobe wählt den Look in der Spiel-Anprobe',
        str_contains(lt_section($partTry['body']), '<option value="snake_skin_ice" selected>Eis-Schlange</option>'),
        'Auswahl fehlt');
    $pongHtml = $warnGameHtml['pong'] ?? '';
    $effectCard = lt_card($pongHtml, 'item-pong_effect_trail');
    lt_check('HTTP: Effektkarte hat keinen Anprobe-Link',
        $effectCard !== '' && !str_contains($effectCard, 'data-try-slot=') && !str_contains($effectCard, 'try_'));
    $stackHtml = $warnGameHtml['stack'] ?? '';
    $earnedKey = '';
    foreach ($gameInfos['stack']['earned'] as $key => $item) {
        if (in_array((string)($item['slot'] ?? ''), ['blocks', 'sky'], true)) { $earnedKey = (string)$key; break; }
    }
    $earnedCard = $earnedKey !== '' ? lt_card($stackHtml, 'item-' . $earnedKey) : '';
    lt_check('HTTP: verdiente Stack-Looks lassen sich anproben',
        $earnedKey !== '' && $earnedCard !== '' && str_contains($earnedCard, 'data-try-slot=')
        && str_contains($earnedCard, 'data-try-item="' . $earnedKey . '"'));

    // GET kauft und rüstet nichts aus.
    $equippedRows = dbq('SELECT slot, item_key FROM user_cosmetic_equipment WHERE user_id = ? ORDER BY slot', [$userId])->fetchAll();
    $afterEntitlements = (int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ?', [$userId]);
    $equippedKeys = array_column($equippedRows, 'item_key');
    sort($equippedKeys);
    $expectedKeys = array_values($setParts);
    sort($expectedKeys);
    lt_check('HTTP: Anprobe per GET ändert weder Ausrüstung noch Besitz',
        $afterEntitlements === $entitlementCount && count($equippedRows) === 2 && $equippedKeys === $expectedKeys,
        json_encode($equippedRows));
} finally {
    foreach ($createdIds as $id) {
        dbq('DELETE FROM user_cosmetic_equipment WHERE user_id = ?', [$id]);
        dbq('DELETE FROM user_entitlements WHERE user_id = ?', [$id]);
        dbq('DELETE FROM user_stats WHERE user_id = ?', [$id]);
        dbq('DELETE FROM users WHERE id = ?', [$id]);
    }
}

echo "\n{$checks} Prüfungen, {$failures} fehlgeschlagen.\n";
exit($failures === 0 ? 0 : 1);
