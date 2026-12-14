<?php
/**
 * Kontrast- und Verdrahtungsprüfung der Spiel-Look-Farben.
 *
 * Geprüft werden Farbpaare, die der Katalog festlegt: Text auf einer
 * Look-Fläche sowie Markierungen und Steine auf ihrem Hintergrund.
 * Schwellen: 4,5:1 für Text, 3:1 für größere Grafiken (WCAG AA).
 * Dazu kommen Vertragsprüfungen für die CSS-Variablen.
 */
require_once __DIR__ . '/../includes/init.php';

$failures = 0;
$checks = 0;

function lc_luminance(string $hex): float
{
    $hex = ltrim($hex, '#');
    if (strlen($hex) !== 6) return 0.0;
    $parts = [];
    foreach ([0, 2, 4] as $offset) {
        $channel = hexdec(substr($hex, $offset, 2)) / 255;
        $parts[] = $channel <= 0.03928
            ? $channel / 12.92
            : (($channel + 0.055) / 1.055) ** 2.4;
    }
    return 0.2126 * $parts[0] + 0.7152 * $parts[1] + 0.0722 * $parts[2];
}

function lc_ratio(string $foreground, string $background): float
{
    $a = lc_luminance($foreground);
    $b = lc_luminance($background);
    return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
}

function lc_css_color(array $css, string $property): ?string
{
    $value = $css[$property] ?? null;
    return is_string($value) && preg_match('/^#[0-9a-f]{6}$/i', $value) === 1 ? $value : null;
}

function lc_color(array $items, string $key, string $property): ?string
{
    return lc_css_color((array)($items[$key]['css'] ?? []), $property);
}

/** Canvas-Looks (Flattervogel, Snake) liefern Farben im Feld palette. */
function lc_palette_color(array $items, string $key, string $property): ?string
{
    $value = $items[$key]['palette'][$property] ?? null;
    return is_string($value) && preg_match('/^#[0-9a-f]{6}$/i', $value) === 1 ? $value : null;
}

/** Himmelsverlauf wie im Canvas: 0 = oben, 0,55 = Mitte, 1 = unten. */
function lc_flappy_sky_stops(array $items, string $skyKey): array
{
    $stops = [];
    foreach ([[0.0, 'sky_top'], [0.55, 'sky_mid'], [1.0, 'sky_bottom']] as [$position, $property]) {
        $color = lc_palette_color($items, $skyKey, $property);
        if ($color === null) return [];
        $stops[] = ['at' => (float)$position, 'color' => $color];
    }
    return $stops;
}

/** Mischt zwei Hex-Farben wie ein linearer Canvas-Verlauf. */
function lc_gradient_color(array $stops, float $position): string
{
    $position = max(0.0, min(1.0, $position));
    $previous = $stops[0];
    $next = $stops[count($stops) - 1];
    foreach ($stops as $stop) {
        if ($stop['at'] <= $position) $previous = $stop;
        if ($stop['at'] >= $position) { $next = $stop; break; }
    }
    if ($next['at'] === $previous['at']) return $previous['color'];
    $mix = ($position - $previous['at']) / ($next['at'] - $previous['at']);
    $from = ltrim($previous['color'], '#');
    $to = ltrim($next['color'], '#');
    $color = '#';
    for ($channel = 0; $channel < 3; $channel++) {
        $a = hexdec(substr($from, $channel * 2, 2));
        $b = hexdec(substr($to, $channel * 2, 2));
        $color .= str_pad(dechex((int)round($a + ($b - $a) * $mix)), 2, '0', STR_PAD_LEFT);
    }
    return $color;
}

/** Kleinster Kontrast einer Farbe über den ganzen Himmel; liefert [Wert, Stelle]. */
function lc_flappy_min_ratio(string $color, array $stops): array
{
    $minimum = INF;
    $at = 0.0;
    for ($step = 0; $step <= 200; $step++) {
        $position = $step / 200;
        $ratio = lc_ratio($color, lc_gradient_color($stops, $position));
        if ($ratio < $minimum) {
            $minimum = $ratio;
            $at = $position;
        }
    }
    return [$minimum, $at];
}

function lc_css_var(string $block, string $name): ?string
{
    $pattern = '/' . preg_quote($name, '/') . '\s*:\s*(#[0-9a-f]{6})\s*;/i';
    return preg_match($pattern, $block, $match) === 1 ? $match[1] : null;
}

function lc_css_property(string $block, string $property): ?string
{
    $pattern = '/' . preg_quote($property, '/') . '\s*:\s*([^;]+);/i';
    return preg_match($pattern, $block, $match) === 1 ? trim($match[1]) : null;
}

/** Ersetzt var(--name) durch den Hex-Wert aus :root. */
function lc_resolve_var(?string $value, string $root): ?string
{
    if ($value !== null && preg_match('/var\((--[\w-]+)\)/', $value, $match) === 1) {
        return lc_css_var($root, $match[1]);
    }
    return $value;
}

/** Führt die CSS-Werte ausgerüsteter Slots in Katalogreihenfolge zusammen. */
function lc_merged_css(array $items, array $keys): array
{
    $css = [];
    $tone = '';
    foreach ($items as $key => $item) {
        if (!in_array((string)$key, $keys, true)) continue;
        $css = array_merge($css, (array)($item['css'] ?? []));
        $tone = (string)($item['tone'] ?? $tone);
    }
    return [$css, $tone];
}

function lc_assert(string $label, bool $ok): void
{
    global $failures, $checks;
    $checks++;
    if (!$ok) $failures++;
    echo '  ' . ($ok ? '✓' : '✗') . ' ' . $label . "\n";
}

function lc_check(string $label, ?string $foreground, ?string $background, float $minimum): void
{
    global $failures, $checks;
    $checks++;
    if ($foreground === null || $background === null) {
        $failures++;
        echo "  ✗ {$label} – Farbe fehlt im Katalog\n";
        return;
    }
    $ratio = lc_ratio($foreground, $background);
    $ok = $ratio >= $minimum;
    if (!$ok) $failures++;
    printf("  %s %s (%.2f:1, mindestens %.1f:1)\n", $ok ? '✓' : '✗', $label, $ratio, $minimum);
}

$items = game_cosmetic_items();
$css = (string)file_get_contents(APP_ROOT . '/assets/css/game-looks.css');
preg_match('/\.gp-sudoku\[data-look-tone="light"\]\s*\{([^}]*)\}/', $css, $sudokuLight);
$sudokuLightCss = $sudokuLight[1] ?? '';
$pairs = [
    ['Sudoku Papier: Zahl', ['sudoku_grid_parchment', 'accent-2'], ['sudoku_grid_parchment', 'board-surface'], 4.5],
    ['Sudoku Tinte: Zahl', ['sudoku_numbers_ink', 'accent-2'], ['sudoku_numbers_ink', 'board-surface'], 4.5],
    ['Sudoku Tinte: Vorgabe', ['sudoku_numbers_ink', 'accent'], ['sudoku_numbers_ink', 'board-bg'], 4.5],
    ['Sudoku hell: richtige Zahl', lc_css_var($sudokuLightCss, '--look-sudoku-correct'), ['sudoku_grid_parchment', 'board-surface'], 4.5],
    ['Sudoku hell: falsche Zahl', lc_css_var($sudokuLightCss, '--look-sudoku-wrong'), ['sudoku_grid_parchment', 'board-surface'], 4.5],
    ['Sudoku hell: Nummern-Zähler', lc_css_var($sudokuLightCss, '--look-sudoku-counter'), ['sudoku_grid_parchment', 'board-surface'], 4.5],
    ['Sudoku hell: Löschtaste', lc_css_var($sudokuLightCss, '--look-sudoku-wrong'), lc_css_var($sudokuLightCss, '--look-sudoku-erase-bg'), 4.5],
    ['Wörtle Nacht: grüne Taste', ['wordle_tiles_night', 'wd-g-text'], ['wordle_tiles_night', 'wd-g'], 4.5],
    ['Wörtle Nacht: gelbe Taste', ['wordle_tiles_night', 'wd-y-text'], ['wordle_tiles_night', 'wd-y'], 4.5],
    ['Wörtle Nacht: graue Taste', '#b9bfd0', ['wordle_tiles_night', 'wd-x'], 4.5],
    ['Wörtle Nacht: graue Kachel', '#e7e9f3', ['wordle_tiles_night', 'wd-x'], 4.5],
    ['Wörtle Creme: Taste', ['wordle_keyboard_cream', 'key-text'], ['wordle_keyboard_cream', 'key-bg'], 4.5],
    ['Wörtle Direkt: grüne Kachel', '#06230f', ['wordle_tiles_direct', 'wd-g'], 4.5],
    ['Wörtle Direkt: gelbe Kachel', '#241a00', ['wordle_tiles_direct', 'wd-y'], 4.5],
    ['Tic-Tac-Toe Kreide: X', ['tic_tac_toe_marks_chalk', 'mark-x'], ['tic_tac_toe_board_mint', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Kreide: O', ['tic_tac_toe_marks_chalk', 'mark-o'], ['tic_tac_toe_board_mint', 'board-surface'], 3.0],
    ['Tic-Tac-Toe KI: X', ['tic_tac_toe_marks_ai', 'mark-x'], ['tic_tac_toe_board_mint', 'board-surface'], 3.0],
    ['Tic-Tac-Toe KI: O', ['tic_tac_toe_marks_ai', 'mark-o'], ['tic_tac_toe_board_mint', 'board-surface'], 3.0],
    ['Gleiswerk Nacht: Gleis', ['connect_tracks_tracks_night', 'track'], ['connect_tracks_board_dusk', 'cell-bg'], 3.0],
    ['Gleiswerk Nacht: Vorgabe', ['connect_tracks_tracks_night', 'track-given'], ['connect_tracks_board_dusk', 'cell-bg'], 3.0],
    ['Gleiswerk Nacht: Ende', ['connect_tracks_tracks_night', 'track-alt'], ['connect_tracks_board_dusk', 'cell-bg'], 3.0],
    ['Gleiswerk Perfekt: Gleis', ['connect_tracks_tracks_perfect', 'track'], ['connect_tracks_board_dusk', 'cell-bg'], 3.0],
    ['Gleiswerk Perfekt: Vorgabe', ['connect_tracks_tracks_perfect', 'track-given'], ['connect_tracks_board_dusk', 'cell-bg'], 3.0],
    ['Gleiswerk Perfekt: Ende', ['connect_tracks_tracks_perfect', 'track-alt'], ['connect_tracks_board_dusk', 'cell-bg'], 3.0],
    ['Vier gewinnt Glow: X', ['connect_four_tokens_glow', 'cf-x'], ['connect_four_board_deep', 'cf-board-2'], 3.0],
    ['Vier gewinnt Glow: O', ['connect_four_tokens_glow', 'cf-o'], ['connect_four_board_deep', 'cf-board-2'], 3.0],
    ['Vier gewinnt KI: X', ['connect_four_tokens_ai', 'cf-x'], ['connect_four_board_deep', 'cf-board-2'], 3.0],
    ['Vier gewinnt KI: O', ['connect_four_tokens_ai', 'cf-o'], ['connect_four_board_deep', 'cf-board-2'], 3.0],
    ['Vier gewinnt Meister: X', ['connect_four_tokens_master', 'cf-x'], ['connect_four_board_deep', 'cf-board-2'], 3.0],
    ['Vier gewinnt Meister: O', ['connect_four_tokens_master', 'cf-o'], ['connect_four_board_deep', 'cf-board-2'], 3.0],
    ['Schach Rochade: helle Fläche', ['chess_board_castle', 'square-light'], ['chess_board_castle', 'square-dark'], 3.0],
    ['Reversi Eisbrett: heller Stein', ['reversi_discs_ember', 'rv-white'], ['reversi_board_ice', 'rv-board'], 3.0],
    ['Reversi Eisbrett: KI-Stein', ['reversi_discs_ai', 'rv-white'], ['reversi_board_ice', 'rv-board'], 3.0],
    ['Reversi Eisbrett: Stein-Rand', ['reversi_board_ice', 'rv-ring'], ['reversi_board_ice', 'rv-board'], 3.0],
    ['Reversi Glut: Rand auf Standardbrett', ['reversi_discs_ember', 'rv-ring'], '#2f7355', 3.0],
    ['Memory Weltraum: Kartenrand', ['memory_cards_space', 'card-edge'], ['memory_cards_space', 'card-back'], 3.0],
    ['Memory Elefant: Kartenrand', ['memory_cards_elephant', 'card-edge'], ['memory_cards_elephant', 'card-back'], 3.0],
];

echo "Farbkontrast\n";
foreach ($pairs as [$label, $foregroundSpec, $backgroundSpec, $minimum]) {
    $foreground = is_array($foregroundSpec) ? lc_color($items, ...$foregroundSpec) : $foregroundSpec;
    $background = is_array($backgroundSpec) ? lc_color($items, ...$backgroundSpec) : $backgroundSpec;
    lc_check($label, $foreground, $background, $minimum);
}

// Jedes komplette Flattervogel-Set muss über den ganzen Himmelsverlauf
// spielbar sein: Vogel und Röhren brauchen mindestens 3:1. Der Himmel ist ein
// Verlauf, deshalb zählt die schwächste Stelle, nicht nur der Mittelton.
echo "\nFlattervogel-Sets: Vogel und Röhren vor dem Himmel\n";
foreach (game_cosmetic_sets() as $set) {
    if (($set['game_key'] ?? '') !== 'flappy') continue;
    $bySlot = [];
    foreach ((array)($set['items'] ?? []) as $itemKey) {
        $slot = (string)($items[$itemKey]['slot'] ?? '');
        if ($slot !== '') $bySlot[$slot] = (string)$itemKey;
    }
    lc_assert($set['name'] . ': Set enthält Vogel, Röhren und Himmel', isset($bySlot['bird'], $bySlot['pipes'], $bySlot['sky']));
    if (!isset($bySlot['bird'], $bySlot['pipes'], $bySlot['sky'])) continue;
    $stops = lc_flappy_sky_stops($items, $bySlot['sky']);
    lc_assert($set['name'] . ': Himmel hat drei Verlaufsstufen', count($stops) === 3);
    if (count($stops) !== 3) continue;
    foreach (['bird' => ['Vogel', 'bird_body'], 'pipes' => ['Röhre', 'pipe_body']] as $slot => [$label, $property]) {
        $color = lc_palette_color($items, $bySlot[$slot], $property);
        if ($color === null) {
            lc_check($set['name'] . ': ' . $label . ' vor dem Himmel', null, null, 3.0);
            continue;
        }
        [$minimum, $at] = lc_flappy_min_ratio($color, $stops);
        lc_check(
            sprintf('%s: %s vor dem Himmel (schwächste Stelle bei %d %%)', $set['name'], $label, (int)round($at * 100)),
            $color,
            lc_gradient_color($stops, $at),
            3.0
        );
    }
}

echo "\nSudoku-Kombinationen\n";
$sudokuCombos = [
    ['Tinte allein', '', 'sudoku_numbers_ink', 'light'],
    ['Papier + Tinte', 'sudoku_grid_parchment', 'sudoku_numbers_ink', 'light'],
    ['Papier + Meister', 'sudoku_grid_parchment', 'sudoku_numbers_master', 'light'],
    ['Boss + Tinte', 'sudoku_grid_boss', 'sudoku_numbers_ink', 'dark'],
    ['Boss + Meister', 'sudoku_grid_boss', 'sudoku_numbers_master', 'dark'],
    ['Mitternacht + Eis', 'sudoku_grid_midnight', 'sudoku_numbers_ice', 'dark'],
];
foreach ($sudokuCombos as [$label, $gridKey, $numbersKey, $expectedTone]) {
    $equippedKeys = $gridKey === '' ? [$numbersKey] : [$gridKey, $numbersKey];
    [$comboCss, $tone] = lc_merged_css($items, $equippedKeys);
    lc_assert("Sudoku {$label}: Helligkeitsstufe", $tone === $expectedTone);
    $numberColor = $tone === 'dark'
        ? lc_css_color($comboCss, 'accent-2-on-dark') ?? lc_css_color($comboCss, 'accent-2')
        : lc_css_color($comboCss, 'accent-2-on-light') ?? lc_css_color($comboCss, 'accent-2');
    $givenColor = $tone === 'dark'
        ? lc_css_color($comboCss, 'accent-on-dark') ?? lc_css_color($comboCss, 'accent')
        : lc_css_color($comboCss, 'accent-on-light') ?? lc_css_color($comboCss, 'accent');
    lc_check("Sudoku {$label}: Zahl", $numberColor, lc_css_color($comboCss, 'board-surface'), 4.5);
    lc_check("Sudoku {$label}: Vorgabe", $givenColor, lc_css_color($comboCss, 'board-bg'), 4.5);
}

echo "\nCSS-Verdrahtung\n";
preg_match('/\.gp-tictactoe \.ttt-mark-x\s*\{([^}]*)\}/', $css, $tttRule);
lc_assert('Tic-Tac-Toe X behält den Text-Clip', str_contains($tttRule[1] ?? '', 'background-clip: text'));
preg_match('/\.gp-maze \.maze-tile\.is-wall\s*\{([^}]*)\}/', $css, $mazeWall);
preg_match('/\.gp-maze \.maze-tile\.is-floor:not\(\.is-player\)\s*\{([^}]*)\}/', $css, $mazeFloor);
lc_assert('Labyrinth: Wandfilter ist getrennt', str_contains($mazeWall[1] ?? '', '--look-wall-filter'));
lc_assert('Labyrinth: Wegfilter ist getrennt', str_contains($mazeFloor[1] ?? '', '--look-path-filter'));
lc_assert('Labyrinth: Katalog nutzt Wandfilter', isset($items['maze_walls_neon']['css']['wall-filter']));
lc_assert('Labyrinth: Katalog nutzt Wegfilter', isset($items['maze_path_stars']['css']['path-filter']));
preg_match('/\.gp-sudoku\[data-look-tone="dark"\]\s*\{([^}]*)\}/', $css, $sudokuDark);
lc_assert('Sudoku: heller Ton nutzt die helle Zahlenvariante', str_contains($sudokuLightCss, '--look-accent-2-on-light'));
lc_assert('Sudoku: dunkler Ton nutzt die dunkle Zahlenvariante', str_contains($sudokuDark[1] ?? '', '--look-accent-2-on-dark'));
lc_assert('Sudoku: Katalog liefert Variante für helle Gitter', isset($items['sudoku_numbers_master']['css']['accent-2-on-light']));
lc_assert('Sudoku: Katalog liefert Variante für dunkle Gitter', isset($items['sudoku_numbers_ink']['css']['accent-2-on-dark']));
preg_match('/\.gp-sudoku\[data-look-tone="light"\] \.gp-cell\.given\.peer\s*\{([^}]*)\}/', $css, $sudokuPeer);
lc_assert('Sudoku: helle Peer-Fläche nutzt die Look-Variable', str_contains($sudokuPeer[1] ?? '', 'background: var(--look-sudoku-peer-bg)'));
preg_match('/\.gp-sudoku\[data-look-tone="light"\] \.gp-cell\.same\s*\{([^}]*)\}/', $css, $sudokuSame);
lc_assert('Sudoku: gleiche Zahl nutzt die Look-Farbe', str_contains($sudokuSame[1] ?? '', 'color: var(--look-sudoku-number'));
preg_match('/\.gp-sudoku\[data-look-tone="light"\] \.gp-cell\.correct[^{]*\{([^}]*)\}/', $css, $sudokuCorrect);
lc_assert('Sudoku: richtige Zahl nutzt die dunkle Variable', str_contains($sudokuCorrect[1] ?? '', 'color: var(--look-sudoku-correct)'));
preg_match('/\.gp-sudoku\[data-look-tone="light"\] \.gp-cell\.wrong[^{]*\{([^}]*)\}/', $css, $sudokuWrong);
lc_assert('Sudoku: falsche Zahl nutzt die dunkle Variable', str_contains($sudokuWrong[1] ?? '', 'color: var(--look-sudoku-wrong)'));
preg_match('/\.gp-sudoku\[data-look-tone="light"\] \.gp-num\.gp-num-erase\s*\{([^}]*)\}/', $css, $sudokuErase);
lc_assert('Sudoku: Löschtaste nutzt auf hell eine helle Fläche', str_contains($sudokuErase[1] ?? '', 'background: var(--look-sudoku-erase-bg)'));
$reversiCss = (string)file_get_contents(APP_ROOT . '/games/reversi/style.css');
preg_match('/\.gp-reversi\s*\{([^}]*)\}/', $css, $reversiVars);
preg_match('/\.rv-stone\s*\{([^}]*)\}/', $reversiCss, $reversiStone);
lc_assert('Reversi: Look setzt den Steinrand', str_contains($reversiVars[1] ?? '', '--rv-ring: var(--look-rv-ring'));
lc_assert('Reversi: Stein nutzt den Look-Rand', str_contains($reversiStone[1] ?? '', 'var(--rv-ring'));

echo "\nProfil-Kosmetik (Pink)\n";
$profileCss = (string)file_get_contents(APP_ROOT . '/assets/css/style.css');
$ruleBody = static function (string $selector) use ($profileCss): string {
    $pattern = '/' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/';
    return preg_match($pattern, $profileCss, $match) === 1 ? $match[1] : '';
};
$ruleHexes = static function (string $body): array {
    preg_match_all('/#[0-9a-f]{6}/i', $body, $match);
    return array_map('strtolower', $match[0] ?? []);
};
$darkest = static function (array $colors): ?string {
    $best = null;
    foreach ($colors as $color) {
        if ($best === null || lc_luminance($color) < lc_luminance($best)) $best = $color;
    }
    return $best;
};

// Avatar c8: dunkle Initiale auf drei Verlaufsstufen.
$c8 = $ruleHexes($ruleBody('.avatar.c8'));
lc_assert('Avatar c8: drei Verlaufsstufen und Textfarbe', count($c8) === 4);
if (count($c8) === 4) {
    $c8Text = $c8[3];
    foreach (array_slice($c8, 0, 3) as $index => $stop) {
        lc_check('Avatar c8: Initiale auf Stufe ' . ($index + 1), $c8Text, $stop, 4.5);
    }
}

// Namenseffekt: der dunkelste Verlaufsstop muss auf allen Profilflächen lesbar bleiben.
$profileTheme = $ruleBody('.profile-view.theme-rose');
$headA = lc_css_var($profileTheme, '--pt-head-a');
$headB = lc_css_var($profileTheme, '--pt-head-b');
$rootVars = $ruleBody(':root');
$pageBg = lc_css_var($rootVars, '--bg') ?? '#101114';
$surface = lc_css_var($rootVars, '--surface') ?? '#1d2026';
$lightest = lc_css_var($rootVars, '--surface-3') ?? '#2a2d35';
$textDim = lc_css_var($rootVars, '--text-dim') ?? '#a0a5af';
$effectHexes = $ruleHexes($ruleBody('.name-effect-rose'));
lc_assert('Namenseffekt Rosé: Regel mit vier Verlaufsstufen', count($effectHexes) === 4);
$effectDark = $darkest($effectHexes);
lc_assert('Namenseffekt Rosé: dunkelster Stop gefunden', $effectDark !== null);
foreach (['Profilkopf oben' => $headA, 'Profilkopf unten' => $headB, 'Karte ohne Theme' => $surface] as $label => $background) {
    // Der Name steht als große fette Überschrift: 3:1 genügt nach WCAG AA.
    lc_check('Namenseffekt Rosé: dunkelster Stop auf ' . $label, $effectDark, $background, 3.0);
}

// Rosen-Avatar c11: dunkle Initiale auf dem Rotwein-Verlauf.
$c11 = $ruleHexes($ruleBody('.avatar.c11'));
lc_assert('Avatar c11: drei Verlaufsstufen und Textfarbe', count($c11) === 4);
if (count($c11) === 4) {
    $c11Text = $c11[3];
    foreach (array_slice($c11, 0, 3) as $index => $stop) {
        lc_check('Avatar c11: Initiale auf Stufe ' . ($index + 1), $c11Text, $stop, 4.5);
    }
}

// Rosen-Namenseffekt: alle Stufen bleiben auf dem dunklen Rosenkopf lesbar.
$rosesTheme = $ruleBody('.profile-view.theme-roses');
$rosesEffectHexes = $ruleHexes($ruleBody('.name-effect-roses'));
lc_assert('Namenseffekt Rosen: Regel mit vier Verlaufsstufen', count($rosesEffectHexes) === 4);
$rosesEffectDark = $darkest($rosesEffectHexes);
lc_assert('Namenseffekt Rosen: dunkelster Stop gefunden', $rosesEffectDark !== null);
foreach (['Profilkopf oben' => lc_css_var($rosesTheme, '--pt-head-a'), 'Profilkopf unten' => lc_css_var($rosesTheme, '--pt-head-b'), 'Karte ohne Theme' => $surface] as $label => $background) {
    lc_check('Namenseffekt Rosen: dunkelster Stop auf ' . $label, $rosesEffectDark, $background, 3.0);
}

// Theme: gedämpfter Text auf dem Rosé-Kopf.
$roseMuted = lc_css_var($profileTheme, '--muted');
lc_assert('Theme Rosé: eigene Textfarbe für gedämpften Text', $roseMuted !== null);
lc_check('Theme Rosé: gedämpfter Text oben', $roseMuted, $headA, 4.5);
lc_check('Theme Rosé: gedämpfter Text unten', $roseMuted, $headB, 4.5);
lc_check('Theme Rosé: gedämpfter Text auf hellster Kartenfläche', $roseMuted, $lightest, 4.5);
lc_assert('Theme Rosé: gedämpfter Text bleibt leiser als --text-dim',
    lc_luminance((string)$roseMuted) < lc_luminance($textDim));

// Sakura, Kosmos, Kupfer und Rosen: gleicher Vertrag wie Rosé.
foreach (['Sakura' => 'theme-sakura', 'Kosmos' => 'theme-cosmos', 'Kupfer' => 'theme-copper', 'Rosen' => 'theme-roses'] as $themeLabel => $themeClass) {
    $themeBody = $ruleBody('.profile-view.' . $themeClass);
    $themeMuted = lc_css_var($themeBody, '--muted');
    lc_assert("Theme {$themeLabel}: eigene Textfarbe für gedämpften Text", $themeMuted !== null);
    lc_check("Theme {$themeLabel}: gedämpfter Text oben", $themeMuted, lc_css_var($themeBody, '--pt-head-a'), 4.5);
    lc_check("Theme {$themeLabel}: gedämpfter Text unten", $themeMuted, lc_css_var($themeBody, '--pt-head-b'), 4.5);
    lc_check("Theme {$themeLabel}: gedämpfter Text auf hellster Kartenfläche", $themeMuted, $lightest, 4.5);
    lc_assert("Theme {$themeLabel}: gedämpfter Text bleibt leiser als --text-dim",
        lc_luminance((string)$themeMuted) < lc_luminance($textDim));

    $themePreview = $ruleHexes($ruleBody('.theme-preview.' . $themeClass));
    lc_assert("Theme-Vorschau {$themeLabel}: Fläche und Text", count($themePreview) >= 2);
    if (count($themePreview) >= 2) {
        $previewText = $themePreview[count($themePreview) - 1];
        foreach (array_slice($themePreview, 0, -1) as $previewBg) {
            lc_check("Theme-Vorschau {$themeLabel}: Text auf " . $previewBg, $previewText, $previewBg, 4.5);
        }
    }
}

// Rahmen: die sichtbaren pinken Ringbänder auf dem Seitengrund.
$frame = $ruleHexes($ruleBody('.avatar.frame-rose'));
lc_assert('Rahmen Rosé: Regel mit vier Ringen', count($frame) === 4);
$frameInner = $darkest($frame);
foreach (array_filter($frame, static fn(string $color): bool => $color !== $frameInner) as $ring) {
    lc_check('Rahmen Rosé: Ring ' . $ring, $ring, $pageBg, 3.0);
}

// Theme-Vorschau und Set-Hinweis im Shop.
$preview = $ruleHexes($ruleBody('.theme-preview.theme-rose'));
lc_assert('Theme-Vorschau Rosé: zwei Flächen und Text', count($preview) === 3);
if (count($preview) === 3) {
    $previewText = $preview[2];
    lc_check('Theme-Vorschau Rosé: Text oben', $previewText, $preview[0], 4.5);
    lc_check('Theme-Vorschau Rosé: Text unten', $previewText, $preview[1], 4.5);
}
$exclusive = $ruleHexes($ruleBody('.shop-set-exclusive'));
lc_assert('Shop: „Nur im Set“ hat eine Farbe', $exclusive !== []);
if ($exclusive !== []) {
    lc_check('Shop: „Nur im Set“ auf Kartenfläche', $exclusive[0], $surface, 4.5);
}

// Looks-Übersicht: Kacheltexte und der Hinweis über dem Raster.
$countsColor = lc_resolve_var(lc_css_property($ruleBody('.looks-overview-counts'), 'color'), $rootVars);
$lockColor = lc_resolve_var(lc_css_property($ruleBody('.looks-overview-lock'), 'color'), $rootVars);
$hintColor = lc_resolve_var(lc_css_property($ruleBody('.looks-overview-hint'), 'color'), $rootVars);
lc_check('Looks-Kachel: Anzahl auf der Kachel', $countsColor, $surface, 4.5);
lc_check('Looks-Kachel: Sperrhinweis auf der Kachel', $lockColor, $surface, 4.5);
lc_check('Looks-Übersicht: Hinweistext auf dem Seitengrund', $hintColor, $pageBg, 4.5);

echo "\nLook-Farben: {$checks} Prüfungen, {$failures} Fehler.\n";
exit($failures === 0 ? 0 : 1);
