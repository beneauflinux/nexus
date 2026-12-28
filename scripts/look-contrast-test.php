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
    return game_palette_luminance($hex);
}

function lc_ratio(string $foreground, string $background): float
{
    return game_palette_ratio($foreground, $background);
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

/** Mischt zwei Hex-Farben linear wie ein Canvas-Verlauf. */
function lc_mix_hex(string $from, string $to, float $mix): string
{
    $mix = max(0.0, min(1.0, $mix));
    $a = ltrim($from, '#');
    $b = ltrim($to, '#');
    $out = '#';
    for ($channel = 0; $channel < 3; $channel++) {
        $start = hexdec(substr($a, $channel * 2, 2));
        $end = hexdec(substr($b, $channel * 2, 2));
        $out .= str_pad(dechex((int)round($start + ($end - $start) * $mix)), 2, '0', STR_PAD_LEFT);
    }
    return $out;
}

/** HSL-Farbe aus dem Stack-Canvas als Hex-Wert. */
function lc_hsl_hex(float $hue, float $saturation, float $lightness): string
{
    $h = fmod($hue + 360.0, 360.0);
    $s = $saturation / 100.0;
    $l = $lightness / 100.0;
    $c = (1.0 - abs(2.0 * $l - 1.0)) * $s;
    $x = $c * (1.0 - abs(fmod($h / 60.0, 2.0) - 1.0));
    $m = $l - $c / 2.0;
    if ($h < 60) [$r, $g, $b] = [$c, $x, 0.0];
    elseif ($h < 120) [$r, $g, $b] = [$x, $c, 0.0];
    elseif ($h < 180) [$r, $g, $b] = [0.0, $c, $x];
    elseif ($h < 240) [$r, $g, $b] = [0.0, $x, $c];
    elseif ($h < 300) [$r, $g, $b] = [$x, 0.0, $c];
    else [$r, $g, $b] = [$c, 0.0, $x];
    return sprintf('#%02x%02x%02x', (int)round(($r + $m) * 255), (int)round(($g + $m) * 255), (int)round(($b + $m) * 255));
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
    ['Wörtle Wald: grüne Kachel', ['wordle_tiles_forest', 'wd-g-text'], ['wordle_tiles_forest', 'wd-g'], 4.5],
    ['Wörtle Wald: gelbe Kachel', ['wordle_tiles_forest', 'wd-y-text'], ['wordle_tiles_forest', 'wd-y'], 4.5],
    ['Wörtle Wald: graue Kachel', '#e7e9f3', ['wordle_tiles_forest', 'wd-x'], 4.5],
    ['Wörtle Wald: graue Taste', '#b9bfd0', ['wordle_tiles_forest', 'wd-x'], 4.5],
    ['Wörtle Wald: Tastatur', ['wordle_keyboard_forest', 'key-text'], ['wordle_keyboard_forest', 'key-bg'], 4.5],
    ['Wörtle Schmiede: Tastatur', ['wordle_keyboard_smith', 'key-text'], ['wordle_keyboard_smith', 'key-bg'], 4.5],
    ['Tic-Tac-Toe Kreide: X', ['tic_tac_toe_marks_chalk', 'mark-x'], ['tic_tac_toe_board_mint', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Kreide: O', ['tic_tac_toe_marks_chalk', 'mark-o'], ['tic_tac_toe_board_mint', 'board-surface'], 3.0],
    ['Tic-Tac-Toe KI: X', ['tic_tac_toe_marks_ai', 'mark-x'], ['tic_tac_toe_board_mint', 'board-surface'], 3.0],
    ['Tic-Tac-Toe KI: O', ['tic_tac_toe_marks_ai', 'mark-o'], ['tic_tac_toe_board_mint', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Minz: Glut-X', ['tic_tac_toe_marks_ember', 'mark-x'], ['tic_tac_toe_board_mint', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Minz: Glut-O', ['tic_tac_toe_marks_ember', 'mark-o'], ['tic_tac_toe_board_mint', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Dämmer: Kreide-X', ['tic_tac_toe_marks_chalk', 'mark-x'], ['tic_tac_toe_board_dusk', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Dämmer: Kreide-O', ['tic_tac_toe_marks_chalk', 'mark-o'], ['tic_tac_toe_board_dusk', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Dämmer: KI-X', ['tic_tac_toe_marks_ai', 'mark-x'], ['tic_tac_toe_board_dusk', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Dämmer: KI-O', ['tic_tac_toe_marks_ai', 'mark-o'], ['tic_tac_toe_board_dusk', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Dämmer: Glut-X', ['tic_tac_toe_marks_ember', 'mark-x'], ['tic_tac_toe_board_dusk', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Dämmer: Glut-O', ['tic_tac_toe_marks_ember', 'mark-o'], ['tic_tac_toe_board_dusk', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Serienbrett: Kreide-X', ['tic_tac_toe_marks_chalk', 'mark-x'], ['tic_tac_toe_board_ten', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Serienbrett: Kreide-O', ['tic_tac_toe_marks_chalk', 'mark-o'], ['tic_tac_toe_board_ten', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Serienbrett: KI-X', ['tic_tac_toe_marks_ai', 'mark-x'], ['tic_tac_toe_board_ten', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Serienbrett: KI-O', ['tic_tac_toe_marks_ai', 'mark-o'], ['tic_tac_toe_board_ten', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Serienbrett: Glut-X', ['tic_tac_toe_marks_ember', 'mark-x'], ['tic_tac_toe_board_ten', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Serienbrett: Glut-O', ['tic_tac_toe_marks_ember', 'mark-o'], ['tic_tac_toe_board_ten', 'board-surface'], 3.0],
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
    ['Vier gewinnt Standard auf Vulkan: X', '#facc15', ['connect_four_board_ember', 'cf-board-2'], 3.0],
    ['Vier gewinnt Standard auf Vulkan: O', '#ef4444', ['connect_four_board_ember', 'cf-board-2'], 3.0],
    ['Vier gewinnt Standard auf Sieger-Brett: X', '#facc15', ['connect_four_board_victory', 'cf-board-2'], 3.0],
    ['Vier gewinnt Standard auf Sieger-Brett: O', '#ef4444', ['connect_four_board_victory', 'cf-board-2'], 3.0],
    ['Schach Rochade: helle Fläche', ['chess_board_castle', 'square-light'], ['chess_board_castle', 'square-dark'], 3.0],
    ['Schach Mitternacht: helle Fläche', ['chess_board_midnight', 'square-light'], ['chess_board_midnight', 'square-dark'], 3.0],
    ['Schach Mitternacht: helle Koordinate', '#8a5a2b', ['chess_board_midnight', 'square-light'], 4.5],
    ['Schach Mitternacht: dunkle Koordinate', '#fdf3e3', ['chess_board_midnight', 'square-dark'], 4.5],
    ['Reversi Eisbrett: heller Stein', ['reversi_discs_ember', 'rv-white'], ['reversi_board_ice', 'rv-board'], 3.0],
    ['Reversi Eisbrett: KI-Stein', ['reversi_discs_ai', 'rv-white'], ['reversi_board_ice', 'rv-board'], 3.0],
    ['Reversi Eisbrett: Stein-Rand', ['reversi_board_ice', 'rv-ring'], ['reversi_board_ice', 'rv-board'], 3.0],
    ['Reversi Glut: Rand auf Standardbrett', ['reversi_discs_ember', 'rv-ring'], '#2f7355', 3.0],
    ['Reversi Weinbrett: Bernstein-Stein', ['reversi_discs_amber', 'rv-white'], ['reversi_board_wine', 'rv-board'], 3.0],
    ['Reversi Weinbrett: KI-Stein', ['reversi_discs_ai', 'rv-white'], ['reversi_board_wine', 'rv-board'], 3.0],
    ['Reversi Weinbrett: Rand', ['reversi_discs_amber', 'rv-ring'], ['reversi_board_wine', 'rv-board'], 3.0],
    ['Reversi Beherrscher-Brett: Bernstein-Stein', ['reversi_discs_amber', 'rv-white'], ['reversi_board_master', 'rv-board'], 3.0],
    ['Reversi Beherrscher-Brett: KI-Stein', ['reversi_discs_ai', 'rv-white'], ['reversi_board_master', 'rv-board'], 3.0],
    ['Reversi Beherrscher-Brett: Glut-Stein', ['reversi_discs_ember', 'rv-white'], ['reversi_board_master', 'rv-board'], 3.0],
    ['Memory Weltraum: Kartenrand', ['memory_cards_space', 'card-edge'], ['memory_cards_space', 'card-back'], 3.0],
    ['Memory Elefant: Kartenrand', ['memory_cards_elephant', 'card-edge'], ['memory_cards_elephant', 'card-back'], 3.0],
    ['Memory Garten: Kartenrand', ['memory_cards_garden', 'card-edge'], ['memory_cards_garden', 'card-back'], 3.0],
    ['Minesweeper Sand: Zahl', ['minesweeper_tiles_sand', 'number'], ['minesweeper_tiles_sand', 'tile-open'], 4.5],
    ['Minesweeper Neon: Zahl', ['minesweeper_tiles_neon', 'number'], ['minesweeper_tiles_neon', 'tile-open'], 4.5],
    ['Minesweeper Gold: Zahl', ['minesweeper_tiles_gold', 'number'], ['minesweeper_tiles_gold', 'tile-open'], 4.5],
    ['Minesweeper Boss: Zahl', ['minesweeper_tiles_boss', 'number'], ['minesweeper_tiles_boss', 'tile-open'], 4.5],
    ['Minesweeper Korallen-Fahne', ['minesweeper_flags_coral', 'flag'], ['minesweeper_tiles_sand', 'tile-bg'], 3.0],
    ['Minesweeper Eis-Fahne', ['minesweeper_flags_ice', 'flag'], ['minesweeper_tiles_neon', 'tile-bg'], 3.0],
    ['Minesweeper Papier-Linie', ['minesweeper_board_paper', 'tile-line'], ['minesweeper_board_paper', 'board-surface'], 3.0],
    ['Minesweeper Nacht-Linie', ['minesweeper_board_night', 'tile-line'], ['minesweeper_board_night', 'board-surface'], 3.0],
    ['Minesweeper Gold-Fahne auf Neon', ['minesweeper_flags_gold', 'flag'], ['minesweeper_tiles_neon', 'tile-bg'], 3.0],
    ['Minesweeper Gold-Fahne auf Boss', ['minesweeper_flags_gold', 'flag'], ['minesweeper_tiles_boss', 'tile-bg'], 3.0],
    ['Wörtle Kürbis: grüne Kachel', ['wordle_tiles_pumpkin', 'wd-g-text'], ['wordle_tiles_pumpkin', 'wd-g'], 4.5],
    ['Wörtle Kürbis: gelbe Kachel', ['wordle_tiles_pumpkin', 'wd-y-text'], ['wordle_tiles_pumpkin', 'wd-y'], 4.5],
    ['Wörtle Kürbis: graue Kachel', '#e7e9f3', ['wordle_tiles_pumpkin', 'wd-x'], 4.5],
    ['Wörtle Kürbis: graue Taste', '#b9bfd0', ['wordle_tiles_pumpkin', 'wd-x'], 4.5],
    ['Wörtle Sonne: Tastatur', ['wordle_keyboard_sun', 'key-text'], ['wordle_keyboard_sun', 'key-bg'], 4.5],
    ['Wörtle Sonne: Tastenrand', ['wordle_keyboard_sun', 'key-border'], ['wordle_keyboard_sun', 'key-bg'], 1.5],
    ['Tic-Tac-Toe Kürbis auf Minz: X', ['tic_tac_toe_marks_pumpkin', 'mark-x'], ['tic_tac_toe_board_mint', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Kürbis auf Minz: O', ['tic_tac_toe_marks_pumpkin', 'mark-o'], ['tic_tac_toe_board_mint', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Kürbis auf Dämmer: X', ['tic_tac_toe_marks_pumpkin', 'mark-x'], ['tic_tac_toe_board_dusk', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Kürbis auf Dämmer: O', ['tic_tac_toe_marks_pumpkin', 'mark-o'], ['tic_tac_toe_board_dusk', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Kürbis auf Serienbrett: X', ['tic_tac_toe_marks_pumpkin', 'mark-x'], ['tic_tac_toe_board_ten', 'board-surface'], 3.0],
    ['Tic-Tac-Toe Kürbis auf Serienbrett: O', ['tic_tac_toe_marks_pumpkin', 'mark-o'], ['tic_tac_toe_board_ten', 'board-surface'], 3.0],
    ['Vier gewinnt Standard auf Sonnenuntergang: X', '#facc15', ['connect_four_board_sunset', 'cf-board-2'], 3.0],
    ['Vier gewinnt Standard auf Sonnenuntergang: O', '#ef4444', ['connect_four_board_sunset', 'cf-board-2'], 3.0],
    ['Memory Frost: Kartenrand', ['memory_cards_frost', 'card-edge'], ['memory_cards_frost', 'card-back'], 3.0],
    ['Minesweeper Frost: Zahl', ['minesweeper_tiles_frost', 'number'], ['minesweeper_tiles_frost', 'tile-open'], 4.5],
    ['Minesweeper Frost: Standard-Fahne', '#f87171', ['minesweeper_tiles_frost', 'tile-bg'], 3.0],
    ['Minesweeper Frost: Eis-Fahne', ['minesweeper_flags_ice', 'flag'], ['minesweeper_tiles_frost', 'tile-bg'], 3.0],
    ['Minesweeper Frost: Gold-Fahne', ['minesweeper_flags_gold', 'flag'], ['minesweeper_tiles_frost', 'tile-bg'], 3.0],
];

echo "Farbkontrast\n";
foreach ($pairs as [$label, $foregroundSpec, $backgroundSpec, $minimum]) {
    $foreground = is_array($foregroundSpec) ? lc_color($items, ...$foregroundSpec) : $foregroundSpec;
    $background = is_array($backgroundSpec) ? lc_color($items, ...$backgroundSpec) : $backgroundSpec;
    lc_check($label, $foreground, $background, $minimum);
}

echo "\nGleiswerk-Kombinationen\n";
$trackLooks = [
    'connect_tracks_tracks_night' => 'Nachtgleise',
    'connect_tracks_tracks_perfect' => 'Perfekte Gleise',
    'connect_tracks_tracks_forest' => 'Waldgleise',
];
$trackBoards = [
    'connect_tracks_board_dusk' => 'Dämmerbrett',
    'connect_tracks_board_forest' => 'Waldbrett',
    'connect_tracks_board_switchyard' => 'Stellwerk-Brett',
    'connect_tracks_board_pumpkin' => 'Geisterbrett',
];
foreach ($trackBoards as $boardKey => $boardLabel) {
    $cellBg = lc_color($items, $boardKey, 'cell-bg');
    foreach ($trackLooks as $trackKey => $trackLabel) {
        lc_check("Gleiswerk {$trackLabel} auf {$boardLabel}: Gleis", lc_color($items, $trackKey, 'track'), $cellBg, 3.0);
        lc_check("Gleiswerk {$trackLabel} auf {$boardLabel}: Vorgabe", lc_color($items, $trackKey, 'track-given'), $cellBg, 3.0);
        lc_check("Gleiswerk {$trackLabel} auf {$boardLabel}: Ende", lc_color($items, $trackKey, 'track-alt'), $cellBg, 3.0);
    }
}

echo "\nVier gewinnt: Kombinationen\n";
$tokenLooks = [
    'connect_four_tokens_glow' => 'Glow-Steine',
    'connect_four_tokens_ai' => 'KI-Steine',
    'connect_four_tokens_master' => 'Meister-Steine',
    'connect_four_tokens_ember' => 'Glut-Steine',
];
$tokenBoards = [
    'connect_four_board_deep' => 'Tiefes Blau',
    'connect_four_board_ember' => 'Vulkanbrett',
    'connect_four_board_victory' => 'Sieger-Brett',
    'connect_four_board_sunset' => 'Sonnenuntergangs-Brett',
];
foreach ($tokenBoards as $boardKey => $boardLabel) {
    $cellBg = lc_color($items, $boardKey, 'cf-board-2');
    foreach ($tokenLooks as $tokenKey => $tokenLabel) {
        lc_check("Vier gewinnt {$tokenLabel} auf {$boardLabel}: X", lc_color($items, $tokenKey, 'cf-x'), $cellBg, 3.0);
        lc_check("Vier gewinnt {$tokenLabel} auf {$boardLabel}: O", lc_color($items, $tokenKey, 'cf-o'), $cellBg, 3.0);
    }
}

// Pong: Schläger und Ball müssen vor jedem Spielfeld lesbar sein, die
// Kanten müssen sich von Schläger und Ball abheben. Geprüft werden alle
// Kombinationen aus Standard- und Look-Paletten.
echo "\nPong-Looks\n";
$pongDefault = game_cosmetic_default_palette('pong');
$pongPalette = static function (string $key) use ($items, $pongDefault): array {
    $palette = $pongDefault;
    if ($key !== '' && isset($items[$key]['palette'])) {
        $palette = array_merge($palette, (array)$items[$key]['palette']);
    }
    return $palette;
};
$pongBoards = ['' => 'Standard', 'pong_board_court' => 'Court', 'pong_board_slate' => 'Schiefer', 'pong_board_master' => 'Meister'];
$pongPaddles = ['' => 'Standard', 'pong_paddles_amber' => 'Bernstein', 'pong_paddles_ice' => 'Eis', 'pong_paddles_boss' => 'Boss'];
$pongBalls = ['' => 'Standard', 'pong_ball_ember' => 'Glut', 'pong_ball_cyan' => 'Cyan', 'pong_ball_gold' => 'Gold', 'pong_ball_ace' => 'Ass'];
foreach ($pongBoards as $key => $label) {
    $palette = $pongPalette($key);
    lc_check("Pong {$label}: Spielfeldlinie", $palette['board_line'] ?? null, $palette['board_bg'] ?? null, 1.5);
    lc_check("Pong {$label}: Spielfeldrand", $palette['board_edge'] ?? null, $palette['board_bg'] ?? null, 1.5);
}
foreach ($pongPaddles as $key => $label) {
    $palette = $pongPalette($key);
    lc_check("Pong {$label}: linker Schläger vor dem Feld", $palette['paddle_left'] ?? null, $pongDefault['board_bg'] ?? null, 3.0);
    lc_check("Pong {$label}: rechter Schläger vor dem Feld", $palette['paddle_right'] ?? null, $pongDefault['board_bg'] ?? null, 3.0);
    lc_check("Pong {$label}: linke Schlägerkante", $palette['paddle_edge'] ?? null, $palette['paddle_left'] ?? null, 3.0);
    lc_check("Pong {$label}: rechte Schlägerkante", $palette['paddle_edge'] ?? null, $palette['paddle_right'] ?? null, 3.0);
}
foreach ($pongBalls as $key => $label) {
    $palette = $pongPalette($key);
    lc_check("Pong {$label}: Ball vor dem Feld", $palette['ball'] ?? null, $pongDefault['board_bg'] ?? null, 3.0);
    lc_check("Pong {$label}: Ballkante", $palette['ball_edge'] ?? null, $palette['ball'] ?? null, 3.0);
}
$pongMixFailures = [];
foreach ($pongBoards as $boardKey => $boardLabel) {
    foreach ($pongPaddles as $paddleKey => $paddleLabel) {
        foreach ($pongBalls as $ballKey => $ballLabel) {
            $palette = array_merge(
                $pongPalette($boardKey),
                (array)($items[$paddleKey]['palette'] ?? []),
                (array)($items[$ballKey]['palette'] ?? [])
            );
            $bg = (string)($palette['board_bg'] ?? '');
            $pairsToCheck = [
                'linker Schläger' => [(string)($palette['paddle_left'] ?? ''), $bg],
                'rechter Schläger' => [(string)($palette['paddle_right'] ?? ''), $bg],
                'Ball' => [(string)($palette['ball'] ?? ''), $bg],
                'linke Kante' => [(string)($palette['paddle_edge'] ?? ''), (string)($palette['paddle_left'] ?? '')],
                'rechte Kante' => [(string)($palette['paddle_edge'] ?? ''), (string)($palette['paddle_right'] ?? '')],
                'Ballkante' => [(string)($palette['ball_edge'] ?? ''), (string)($palette['ball'] ?? '')],
            ];
            foreach ($pairsToCheck as $part => [$fg, $back]) {
                if ($fg === '' || $back === '' || lc_ratio($fg, $back) < 3.0) {
                    $pongMixFailures[] = "{$boardLabel}/{$paddleLabel}/{$ballLabel}: {$part}";
                }
            }
        }
    }
}
lc_assert('Pong: alle Kombinationen aus Feld, Schlägern und Ball halten 3:1',
    $pongMixFailures === [], implode(', ', array_slice($pongMixFailures, 0, 6)));

// Die PHP-Standardfarben müssen zu den LOOKS im Spielskript passen. Sonst
// prüft der Schutz eine andere Basis als der Browser zeichnet.
echo "\nFlattervogel-Standard\n";
$gameJs = (string)file_get_contents(APP_ROOT . '/games/flappy/game.js');
preg_match('/const LOOKS = Object\.assign\(\{(.*?)\},/s', $gameJs, $looksBlock);
preg_match_all('/([a-z_]+)\s*:\s*\'(#[0-9a-f]{6})\'/i', $looksBlock[1] ?? '', $defaultPairs, PREG_SET_ORDER);
$jsDefaults = [];
foreach ($defaultPairs as $defaultPair) $jsDefaults[strtolower($defaultPair[1])] = strtolower($defaultPair[2]);
$phpDefaults = game_cosmetic_default_palette('flappy');
ksort($jsDefaults);
ksort($phpDefaults);
lc_assert('PHP und Spiel nutzen dieselben Standardfarben', $jsDefaults === $phpDefaults);

// Jedes komplette Flattervogel-Set muss über den ganzen Himmelsverlauf
// spielbar sein: Vogel und Röhren brauchen mindestens 3:1. Der Himmel ist ein
// Verlauf, deshalb zählt die schwächste Stelle, nicht nur der Mittelton.
echo "\nFlattervogel-Sets: Vogel und Röhren vor dem Himmel\n";
$flappySets = [];
foreach (game_cosmetic_sets() as $set) {
    if (($set['game_key'] ?? '') !== 'flappy') continue;
    $bySlot = [];
    foreach ((array)($set['items'] ?? []) as $itemKey) {
        $slot = (string)($items[$itemKey]['slot'] ?? '');
        if ($slot !== '') $bySlot[$slot] = (string)$itemKey;
    }
    lc_assert($set['name'] . ': Set enthält Vogel, Röhren und Himmel', isset($bySlot['bird'], $bySlot['pipes'], $bySlot['sky']));
    if (!isset($bySlot['bird'], $bySlot['pipes'], $bySlot['sky'])) continue;
    $flappySets[] = ['name' => (string)$set['name']] + $bySlot;
    $palette = game_cosmetic_default_palette('flappy');
    foreach ($bySlot as $itemKey) $palette = array_merge($palette, (array)($items[$itemKey]['palette'] ?? []));
    $stops = game_flappy_sky_stops($palette);
    lc_assert($set['name'] . ': Himmel hat drei Verlaufsstufen', count($stops) === 3);
    if (count($stops) !== 3) continue;
    foreach (['bird' => ['Vogel', 'bird_body'], 'pipes' => ['Röhre', 'pipe_body']] as $slot => [$label, $property]) {
        [$minimum, $at] = game_flappy_min_contrast((string)($palette[$property] ?? ''), $stops);
        lc_check(
            sprintf('%s: %s vor dem Himmel (schwächste Stelle bei %d %%)', $set['name'], $label, (int)round($at * 100)),
            (string)($palette[$property] ?? ''),
            game_flappy_gradient_color($stops, $at),
            GAME_FLAPPY_MIN_CONTRAST
        );
    }
}

// Dunkellila soll sich klar vom Nachtflug-Set unterscheiden: die Röhren sind
// deutlich dunkler als die hellen Neon-Röhren.
echo "\nFlattervogel-Lookunterschiede\n";
$neonPipesColor = (string)($items['flappy_pipes_neon']['palette']['pipe_body'] ?? '');
$violetPipesColor = (string)($items['flappy_pipes_violet']['palette']['pipe_body'] ?? '');
$violetCapColor = (string)($items['flappy_pipes_violet']['palette']['pipe_cap'] ?? '');
lc_assert('Dunkellila-Röhren sind deutlich dunkler als Neon-Röhren',
    $neonPipesColor !== '' && $violetPipesColor !== ''
        && game_palette_luminance($violetPipesColor) * 3 <= game_palette_luminance($neonPipesColor));
$violetSkyStops = game_flappy_sky_stops((array)($items['flappy_sky_violet']['palette'] ?? []));
[$violetCapMin, $violetCapAt] = game_flappy_min_contrast($violetCapColor, $violetSkyStops);
lc_assert('Dunkellila-Röhrenkappe ist heller als die Röhre',
    $violetCapColor !== '' && $violetPipesColor !== ''
        && game_palette_luminance($violetCapColor) > game_palette_luminance($violetPipesColor));
lc_check(
    sprintf('Dunkellila-Röhrenkappe vor dem Himmel (schwächste Stelle bei %d %%)', (int)round($violetCapAt * 100)),
    $violetCapColor,
    game_flappy_gradient_color($violetSkyStops, $violetCapAt),
    GAME_FLAPPY_MIN_CONTRAST
);

// Punktestand: Das Spiel schreibt auf helle Himmel dunkel (Bodenfarbe des
// Looks) und sonst weiß. Schwelle und Farbwahl kommen aus game.js, damit der
// Test nicht einer eigenen Kopie der Regel folgt. Die Zahl steht bei 56 von
// 640 px Höhe.
echo "\nFlattervogel: Punktestand\n";
preg_match('/const lightSky = hexLuminance\(LOOKS\.sky_top\) > ([0-9.]+);/', $gameJs, $scoreRule);
$scoreThreshold = isset($scoreRule[1]) ? (float)$scoreRule[1] : null;
lc_assert('Spiel wählt die Punktestand-Farbe nach der Himmelshelligkeit', $scoreThreshold !== null);
lc_assert('Spiel schreibt auf hellen Himmel die dunkle Bodenfarbe mit heller Kontur',
    preg_match('/ctx\.strokeText\(String\(S\.score\), cx, 56\);\s+ctx\.fillStyle = LOOKS\.ground;\s+ctx\.fillText\(String\(S\.score\), cx, 56\);/', $gameJs) === 1);
lc_assert('Spiel lässt dunkle Himmel beim weißen Punktestand',
    preg_match('/ctx\.fillStyle = \'rgba\(255, 255, 255, \.92\)\';\s+ctx\.fillText\(String\(S\.score\), cx, 56\);/', $gameJs) === 1);
$scorePosition = 56 / 640;
$skyPalettes = ['Standard' => game_cosmetic_default_palette('flappy')];
foreach (game_cosmetic_items() as $item) {
    if (($item['game_key'] ?? '') !== 'flappy' || ($item['slot'] ?? '') !== 'sky') continue;
    $skyPalettes[(string)$item['name']] = array_merge(game_cosmetic_default_palette('flappy'), (array)($item['palette'] ?? []));
}
lc_assert('Jeder Flattervogel-Himmel hat eine Punktestand-Farbe', count($skyPalettes) >= 5);
$missingStops = [];
foreach ($skyPalettes as $name => $palette) {
    $stops = game_flappy_sky_stops($palette);
    if (count($stops) !== 3) { $missingStops[] = (string)$name; continue; }
    if ($scoreThreshold === null) continue;
    $ink = game_palette_luminance((string)$palette['sky_top']) > $scoreThreshold ? (string)$palette['ground'] : '#ffffff';
    lc_check(
        sprintf('Punktestand auf %s (bei %d px Höhe)', $name, 56),
        $ink,
        game_flappy_gradient_color($stops, $scorePosition),
        3.0
    );
}
lc_assert('Alle Flattervogel-Himmel haben drei Verlaufsstufen', $missingStops === [], implode(', ', $missingStops));

// Frühere Mischungen können nach einer Palettenänderung unter 3:1 liegen.
// Dann bleibt die größte lesbare Teilmenge erhalten (hier Röhren und Himmel).
$repairedParts = game_flappy_readable_parts([
    'bird' => (array)$items['flappy_bird_violet'],
    'pipes' => (array)$items['flappy_pipes_rose'],
    'sky' => (array)$items['flappy_sky_rose'],
]);
lc_assert('Unlesbare gespeicherte Mischung behält die größten lesbaren Teile',
    array_keys($repairedParts) === ['pipes', 'sky']);

// Gemischte Looks: Vogel, Röhren und Himmel dürfen aus verschiedenen Sets
// stammen. Der Schutz sperrt jede Kombination unter 3:1.
echo "\nFlattervogel-Mischungen\n";
$mixes = 0;
$blocked = 0;
$wrong = [];
foreach ($flappySets as $birdSet) {
    foreach ($flappySets as $pipeSet) {
        foreach ($flappySets as $skySet) {
            $palette = array_merge(
                (array)($items[$birdSet['bird']]['palette'] ?? []),
                (array)($items[$pipeSet['pipes']]['palette'] ?? []),
                (array)($items[$skySet['sky']]['palette'] ?? [])
            );
            $visibility = game_flappy_visibility($palette);
            $mixes++;
            $expected = $visibility['bird'] >= GAME_FLAPPY_MIN_CONTRAST
                && $visibility['pipes'] >= GAME_FLAPPY_MIN_CONTRAST;
            if ($visibility['ok'] !== $expected) {
                $wrong[] = $birdSet['name'] . ' / ' . $pipeSet['name'] . ' / ' . $skySet['name'];
            }
            if (!$visibility['ok']) $blocked++;
        }
    }
}
lc_assert('Alle Mischungen der Flattervogel-Sets geprüft', $mixes === count($flappySets) ** 3 && $mixes > 0);
lc_assert('Der Schutz bewertet jede Mischung nach 3:1', $wrong === [], implode(', ', $wrong));
printf("  … %d von %d Mischungen liegen unter 3:1 und werden gesperrt.\n", $blocked, $mixes);

$desertBird = '';
$nightPipes = '';
$nightSky = '';
foreach ($flappySets as $set) {
    if ($set['name'] === 'Nachtflug-Set') { $nightPipes = $set['pipes']; $nightSky = $set['sky']; }
    if ($set['name'] === 'Wüsten-Set') $desertBird = $set['bird'];
}
if ($desertBird !== '' && $nightPipes !== '' && $nightSky !== '') {
    $bad = game_flappy_visibility(array_merge(
        (array)($items[$desertBird]['palette'] ?? []),
        (array)($items[$nightPipes]['palette'] ?? []),
        (array)($items[$nightSky]['palette'] ?? [])
    ));
    lc_assert('Wüsten-Vogel auf Nacht-Himmel wird gesperrt', !$bad['ok']);
    $rose = game_flappy_visibility(array_merge(
        (array)($items['flappy_bird_rose']['palette'] ?? []),
        (array)($items['flappy_pipes_rose']['palette'] ?? []),
        (array)($items['flappy_sky_night']['palette'] ?? [])
    ));
    lc_assert('Rosé-Look auf Nacht-Himmel bleibt lesbar', $rose['ok']);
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

echo "\nStack Tower: HUD-Schrift auf neuen Himmeln\n";
// Canvas (game.js): Verlauf um (view.w/2, view.h*0.40), Innenradius 10,
// Außenradius view.h*0.85. Der Radius hängt nur von der Höhe ab, damit der
// senkrechte Verlauf im Querformat/Vollbild genauso aussieht wie hochkant.
$stackSkyAt = static function (array $palette, float $x, float $y, float $viewW, float $viewH): string {
    $inner = (string)($palette['sky_inner'] ?? '');
    $mid = (string)($palette['sky_mid'] ?? '');
    $outer = (string)($palette['sky_outer'] ?? '');
    $cx = $viewW / 2.0;
    $cy = $viewH * 0.40;
    $radius = $viewH * 0.85;
    $distance = sqrt(($x - $cx) ** 2 + ($y - $cy) ** 2);
    $t = max(0.0, min(1.0, ($distance - 10.0) / ($radius - 10.0)));
    return $t <= 0.45
        ? lc_mix_hex($inner, $mid, $t / 0.45)
        : lc_mix_hex($mid, $outer, ($t - 0.45) / 0.55);
};
// Dunkler Kopf-Verlauf über die ersten 124 px, Deckkraft 0,62 abfallend auf 0.
$stackBackgroundAt = static function (array $palette, float $x, float $y, float $viewW, float $viewH) use ($stackSkyAt): string {
    $shade = 0.62 * max(0.0, 1.0 - $y / 124.0);
    return lc_mix_hex($stackSkyAt($palette, $x, $y, $viewW, $viewH), '#030a1e', $shade);
};
$stackTextOn = static function (array $palette, float $x, float $y, float $alpha, float $viewW, float $viewH) use ($stackBackgroundAt): string {
    return lc_mix_hex($stackBackgroundAt($palette, $x, $y, $viewW, $viewH), '#ffffff', $alpha);
};
$stackJs = (string)file_get_contents(APP_ROOT . '/games/stack/game.js');
lc_assert('Stack: Himmelsradius folgt der Bühnenhöhe statt der Breite',
    str_contains($stackJs, 'const radius = view.h * 0.85;'));
lc_assert('Stack: Meldung „Plattform größer“ liegt auf dunklem Kasten',
    str_contains($stackJs, 'ctx.fillRect(view.w / 2 - 100, 126, 200, 30);'));
$stackSkies = [
    'stack_sky_forest' => 'Waldhimmel',
    'stack_sky_ice' => 'Polarhimmel',
    'stack_sky_storm' => 'Gewitterhimmel',
    'stack_sky_expert' => 'Tiefraum-Himmel',
];
// Hochformat 9:16, Querformat 16:9 im Vollbild und hohes Vollbild.
$stackViewports = [
    'Hochformat 360x640' => [360.0, 640.0],
    'Querformat 1138x640' => [1137.8, 640.0],
    'Vollbild hoch 360x779' => [360.0, 779.0],
];
foreach ($stackViewports as $viewName => [$viewW, $viewH]) {
    foreach ($stackSkies as $skyKey => $skyName) {
        $palette = (array)($items[$skyKey]['palette'] ?? []);
        $cx = $viewW / 2.0;
        lc_check("Stack {$skyName} ({$viewName}): Überschrift „Dein Turm“", $stackTextOn($palette, $cx, 44, 0.94, $viewW, $viewH), $stackBackgroundAt($palette, $cx, 44, $viewW, $viewH), 4.5);
        lc_check("Stack {$skyName} ({$viewName}): Blockzahl", $stackTextOn($palette, $cx, 88, 1.0, $viewW, $viewH), $stackBackgroundAt($palette, $cx, 88, $viewW, $viewH), 3.0);
        lc_check("Stack {$skyName} ({$viewName}): Serien-Hinweis", $stackTextOn($palette, $cx, 112, 0.95, $viewW, $viewH), $stackBackgroundAt($palette, $cx, 112, $viewW, $viewH), 3.0);
        // Die grüne Meldung „Plattform größer“ (y = 146) steht außerhalb des
        // Kopf-Verlaufs auf einem dunklen Kasten mit 55 % Deckkraft.
        $sky = $stackSkyAt($palette, $cx, 146.0, $viewW, $viewH);
        $growBox = lc_mix_hex($sky, '#040c20', 0.55);
        lc_check("Stack {$skyName} ({$viewName}): Meldung „Plattform größer“", '#86efac', $growBox, 4.5);
    }
}

// Die dunklen neuen Himmel dürfen die blauen Standardblöcke nicht verschlucken.
// Die hellen neuen Himmel (Wald, Polar) liegen mit 1,67–1,69:1 im selben Bereich
// wie der bestehende Neon-Himmel; dort trennt vor allem der Farbton die Blöcke.
// Ein Block zeigt drei Flächen mit eigener Helligkeit; für die Silhouette genügt
// eine klar abgesetzte Fläche. Deshalb gilt hier 2:1 statt der 3:1 für Grafiken.
foreach (['stack_sky_storm' => 'Gewitterhimmel', 'stack_sky_expert' => 'Tiefraum-Himmel'] as $skyKey => $skyName) {
    $palette = (array)($items[$skyKey]['palette'] ?? []);
    $minimumVisible = INF;
    // Alle 46 möglichen Grundfarbtöne der Standardblöcke (232..277) prüfen.
    for ($offset = 0; $offset <= 45; $offset++) {
        $baseHue = 232 + $offset;
        $faces = [
            lc_hsl_hex($baseHue, 48, 32),
            lc_hsl_hex($baseHue, 52, 43),
            lc_hsl_hex($baseHue, 62, 64),
        ];
        foreach ([300.0, 340.0, 380.0, 420.0, 460.0, 500.0, 540.0, 580.0, 620.0] as $y) {
            $sky = $stackSkyAt($palette, 180.0, $y, 360.0, 640.0);
            $bestFace = 0.0;
            foreach ($faces as $faceColor) {
                $bestFace = max($bestFace, lc_ratio($faceColor, $sky));
            }
            $minimumVisible = min($minimumVisible, $bestFace);
        }
    }
    lc_assert(
        sprintf('Stack %s: Standardblöcke bleiben sichtbar (%.2f:1, mindestens 2,0:1)', $skyName, $minimumVisible),
        $minimumVisible >= 2.0
    );
}

echo "\nStack Tower: Anprobe und Sichtbarkeit der Looks\n";
$stackDefaults = game_cosmetic_default_palette('stack');
lc_assert('Stack: Standard-Palette passt zum Canvas',
    $stackDefaults === [
        'block_hue_shift' => 0, 'block_saturation' => 1,
        'sky_inner' => '#5fd0ff', 'sky_mid' => '#2aa7ee', 'sky_outer' => '#0b3d91',
    ]);
lc_assert('Stack: Blockflächen folgen drawBlock (Standard)',
    game_stack_block_faces($stackDefaults, 232) === [
        lc_hsl_hex(232, 48, 32), lc_hsl_hex(232, 52, 43), lc_hsl_hex(232, 62, 64),
    ]);
lc_assert('Stack: Blockflächen verschieben Farbton und runden Sättigung',
    game_stack_block_faces(['block_hue_shift' => 300, 'block_saturation' => 1.12], 232) === [
        lc_hsl_hex(172, 54, 32), lc_hsl_hex(172, 58, 43), lc_hsl_hex(172, 69, 64),
    ]);
lc_assert('Stack: Farbabstand ΔE misst Schwarz gegen Weiß mit 100',
    abs(game_palette_delta_e('#000000', '#ffffff') - 100.0) < 0.01
    && game_palette_delta_e('#2aa7ee', '#2AA7EE') === 0.0);
lc_assert('Stack: Himmelsfarbe trifft den Verlauf an Mitte und Rand',
    game_stack_sky_color($stackDefaults, 180.0, 256.0) === '#5fd0ff'
    && game_stack_sky_color($stackDefaults, 180.0, 1340.0) === '#0b3d91');
$stackDefaultVisibility = game_stack_visibility($stackDefaults);
lc_assert(sprintf('Stack: Standard-Look ist lesbar (%.2f ΔE, mindestens %.0f)', $stackDefaultVisibility['min'], GAME_STACK_MIN_VISIBILITY),
    $stackDefaultVisibility['ok'] === true
    && $stackDefaultVisibility['min'] >= GAME_STACK_MIN_VISIBILITY
    && preg_match('/^#[0-9a-f]{6}$/', $stackDefaultVisibility['face']) === 1
    && preg_match('/^#[0-9a-f]{6}$/', $stackDefaultVisibility['sky']) === 1);
lc_assert('Stack: ungültige Himmelsfarbe gilt als nicht lesbar',
    game_stack_visibility(['sky_inner' => 'kein-hex'])['ok'] === false);

$stackBlocksPalettes = ['' => []];
$stackSkyPalettes = ['' => []];
foreach ($items as $itemKey => $catalogItem) {
    if (($catalogItem['game_key'] ?? '') !== 'stack') continue;
    $slotName = (string)($catalogItem['slot'] ?? '');
    if ($slotName === 'blocks') $stackBlocksPalettes[(string)$itemKey] = (array)($catalogItem['palette'] ?? []);
    elseif ($slotName === 'sky') $stackSkyPalettes[(string)$itemKey] = (array)($catalogItem['palette'] ?? []);
}
$stackWarningPairs = [];
$stackVisibilityOk = true;
foreach ($stackBlocksPalettes as $blocksKey => $blocksPalette) {
    foreach ($stackSkyPalettes as $skyKey => $skyPalette) {
        $warning = game_stack_combination_warning($blocksPalette, $skyPalette);
        if ($warning !== null) {
            $stackWarningPairs[] = $blocksKey . '|' . $skyKey;
            if ($warning !== game_stack_visibility_texts()['warn_text']) $stackVisibilityOk = false;
        }
        // Standard in einem Slot darf nie warnen; Ergebnis und Funktion müssen
        // übereinstimmen und Stichprobenwerte im gültigen Hex-Format liefern.
        if (($blocksKey === '' || $skyKey === '') && $warning !== null) $stackVisibilityOk = false;
        $visibility = game_stack_visibility(array_merge($stackDefaults, $blocksPalette, $skyPalette));
        if ($visibility['ok'] !== ($warning === null)
            || preg_match('/^#[0-9a-f]{6}$/', $visibility['face']) !== 1
            || preg_match('/^#[0-9a-f]{6}$/', $visibility['sky']) !== 1) {
            $stackVisibilityOk = false;
        }
    }
}
sort($stackWarningPairs);
lc_assert('Stack: alle Kombinationen mit Standard-Look sind lesbar', $stackVisibilityOk);
lc_assert('Stack: die drei schwächsten Farbpaare warnen (Boss/Polar, Eis/Polar, Phönix/Abend)',
    $stackWarningPairs === [
        'stack_blocks_boss|stack_sky_ice',
        'stack_blocks_ice|stack_sky_ice',
        'stack_blocks_phoenix|stack_sky_sunset',
    ], implode(', ', $stackWarningPairs));
$stackTexts = game_stack_visibility_texts();
lc_assert('Stack: Hinweistexte nennen den Ausschnitt der Anprobe',
    $stackTexts['ok_badge'] === 'Gut lesbar'
    && $stackTexts['warn_badge'] === 'Kontrast gering'
    && str_contains($stackTexts['ok_text'], 'Alle Blockfarben')
    && str_contains($stackTexts['warn_text'], 'alle 46')
    && str_contains($stackTexts['warn_text'], 'Ausschnitt')
    && !str_contains($stackTexts['warn_text'], 'Diese Kombination'));
$stackHueFormula = preg_match(
    '/function hueFor\(level\)\s*\{\s*return 232 \+ \(\(level \* (\d+) \+ \(S\.seed % (\d+)\)\) % (\d+)\)/',
    (string)file_get_contents(APP_ROOT . '/games/stack/game.js'),
    $stackHueMatch
) === 1;
$stackHueStep = $stackHueFormula ? (int)$stackHueMatch[1] : 13;
$stackHueSeed = $stackHueFormula ? (int)$stackHueMatch[2] : 29;
$stackHueMod = $stackHueFormula ? (int)$stackHueMatch[3] : 46;
$stackGcd = static function (int $a, int $b): int {
    while ($b !== 0) { [$a, $b] = [$b, $a % $b]; }
    return $a;
};
lc_assert('Stack: Farbton-Formel im Spiel nutzt 46 Farbtöne mit teilerfremdem Schritt',
    $stackHueFormula && $stackHueMod === 46 && $stackHueStep > 0 && $stackGcd($stackHueStep, $stackHueMod) === 1);
$stackAllHues = true;
foreach ([0, 7, 12345, 4294967295] as $stackSeed) {
    $seenHues = [];
    for ($level = 0; $level < $stackHueMod; $level++) {
        $seenHues[232 + (($level * $stackHueStep + ($stackSeed % $stackHueSeed)) % $stackHueMod)] = true;
    }
    if (count($seenHues) !== $stackHueMod) $stackAllHues = false;
}
lc_assert('Stack: jede Runde durchläuft alle 46 Blockfarben', $stackAllHues);
$stackSceneHues = [];
for ($level = 0; $level < 5; $level++) $stackSceneHues[] = 232 + (($level * $stackHueStep + (7 % $stackHueSeed)) % $stackHueMod);
$stackIceIce = game_stack_visibility(array_merge($stackDefaults, $stackBlocksPalettes['stack_blocks_ice'], $stackSkyPalettes['stack_sky_ice']));
lc_assert('Stack: Eis/Polar warnt wegen eines Farbtons außerhalb des Anprobe-Ausschnitts',
    $stackIceIce['ok'] === false && $stackIceIce['hue'] === 270
    && $stackSceneHues === [239, 252, 265, 232, 245]
    && !in_array($stackIceIce['hue'], $stackSceneHues, true));
$stackMatrix = game_stack_warning_matrix($stackBlocksPalettes, $stackSkyPalettes);
$stackMatrixPairs = array_map(static fn(array $pair): string => $pair[0] . '|' . $pair[1], $stackMatrix);
sort($stackMatrixPairs);
lc_assert('Stack: zwischengespeicherte Warnmatrix liefert dieselben drei Paare',
    $stackMatrixPairs === $stackWarningPairs
    && game_stack_warning_matrix($stackBlocksPalettes, $stackSkyPalettes) === $stackMatrix,
    implode(', ', $stackMatrixPairs));
$lookPreviewJs = (string)file_get_contents(APP_ROOT . '/assets/js/look-preview.js');
lc_assert('Stack: Anprobe-Skript nutzt dieselbe Farbtonfolge wie das Spiel',
    str_contains($stackJs, 'return 232 + ((level * 13 + (S.seed % 29)) % 46);')
    && str_contains($lookPreviewJs, 'return 232 + ((level * 13 + ((seed || 0) % 29)) % 46);'));
lc_assert('Stack: Anprobe-Skript zeichnet Himmel, Blockflächen und Kopf wie das Spiel',
    str_contains($lookPreviewJs, 'gradient.addColorStop(0.45, p.sky_mid);')
    && str_contains($lookPreviewJs, "'hsl(' + hue + ' ' + Math.round(48 * saturation) + '% 32%)'")
    && str_contains($lookPreviewJs, "ctx.fillText('Dein Turm', VW / 2, 44);"));

echo "\nCSS-Verdrahtung\n";
preg_match('/\.gp-tictactoe \.ttt-mark-x\s*\{([^}]*)\}/', $css, $tttRule);
lc_assert('Tic-Tac-Toe X behält den Text-Clip', str_contains($tttRule[1] ?? '', 'background-clip: text'));
preg_match('/\.gp-maze \.maze-tile\.is-wall\s*\{([^}]*)\}/', $css, $mazeWall);
preg_match('/\.gp-maze \.maze-tile\.is-floor:not\(\.is-player\)\s*\{([^}]*)\}/', $css, $mazeFloor);
lc_assert('Labyrinth: Wandfilter ist getrennt', str_contains($mazeWall[1] ?? '', '--look-wall-filter'));
lc_assert('Labyrinth: Wegfilter ist getrennt', str_contains($mazeFloor[1] ?? '', '--look-path-filter'));
lc_assert('Labyrinth: Katalog nutzt Wandfilter', isset($items['maze_walls_neon']['css']['wall-filter']));
$gradientStops = static function (string $gradient): array {
    preg_match_all('/#[0-9a-f]{6}/i', $gradient, $stopMatch);
    return array_map('strtolower', $stopMatch[0] ?? []);
};
$starsPath = (string)($items['maze_path_stars']['css']['board-surface'] ?? '');
$starsStops = $gradientStops($starsPath);
lc_assert('Labyrinth: Sternen-Weg setzt einen hellen goldenen Weg statt eines Farbfilters',
    !isset($items['maze_path_stars']['css']['path-filter'])
    && $starsStops === ['#fef9c3', '#fde68a']
    && ($items['maze_path_stars']['css']['board-bg'] ?? '') === '#0f172a');
$goldWalls = (string)($items['maze_walls_gold']['css']['wall-bg'] ?? '');
$goldWallStops = $gradientStops($goldWalls);
lc_assert('Labyrinth: Gold-Wände setzen eine eigene goldene Wandfläche',
    $goldWallStops === ['#fbbf24', '#92400e']
    && str_contains($mazeWall[1] ?? '', 'background: var(--look-wall-bg'));
$weakestWallPath = 21.0;
$floorAlwaysLighter = true;
foreach ($goldWallStops as $wallStop) {
    foreach ($starsStops as $floorStop) {
        $weakestWallPath = min($weakestWallPath, lc_ratio($floorStop, $wallStop));
        if (lc_luminance($floorStop) <= lc_luminance($wallStop)) $floorAlwaysLighter = false;
    }
}
lc_assert('Labyrinth: jede Gold-Wand bleibt dunkler als jeder Sternen-Weg-Stop',
    $floorAlwaysLighter && $weakestWallPath >= 1.3,
    sprintf('schwächstes Paar %.2f:1', $weakestWallPath));
lc_assert('Labyrinth: Vorschauen zeigen die echten Farben von Gold-Wänden und Sternen-Weg',
    ($items['maze_walls_gold']['preview'] ?? []) === array_merge($goldWallStops, ['#78350f'])
    && ($items['maze_path_stars']['preview'] ?? []) === array_merge($starsStops, ['#0f172a']));
preg_match('/\.gp-blockfill \.bf-cell\.is-playable:not\([^{]*\{([^}]*)\}/', $css, $blockfillCell);
$oceanStones = (string)($items['blockfill_blocks_ocean']['css']['block-bg'] ?? '');
lc_assert('Blockfill: Meer-Steine setzen eine eigene türkis-blaue Steinfläche',
    str_contains($oceanStones, '#38bdf8') && str_contains($oceanStones, '#22d3ee') && str_contains($oceanStones, '#0e7490')
    && str_contains($blockfillCell[1] ?? '', '--look-block-bg'));
foreach ([
    'blockfill_blocks_paper' => ['Papier-Steine', ['#e7e5e4', '#d6d3d1', '#a8a29e']],
    'blockfill_blocks_perfect' => ['Perfekt-Steine', ['#34d399', '#22d3ee', '#a7f3d0']],
] as $stoneKey => [$stoneLabel, $stoneStops]) {
    $stoneBg = (string)($items[$stoneKey]['css']['block-bg'] ?? '');
    $allStops = true;
    foreach ($stoneStops as $stop) $allStops = $allStops && str_contains($stoneBg, $stop);
    lc_assert("Blockfill: {$stoneLabel} setzen ihre eigene helle Fläche statt eines Brettfilters",
        $allStops && !isset($items[$stoneKey]['css']['block-filter'])
        && ($items[$stoneKey]['preview'] ?? []) === $stoneStops);
}
preg_match('/\.gp-minesweeper \.ms-cell\.flag::after\s*\{([^}]*)\}/', $css, $msFlagRule);
$goldFlagShadow = (string)($items['minesweeper_flags_gold']['css']['flag-shadow'] ?? '');
lc_assert('Minesweeper: Gold-Fahnen erhalten eine dunkle Kontur für helle Kacheln',
    str_contains($goldFlagShadow, 'drop-shadow') && str_contains($goldFlagShadow, '#78350f')
    && str_contains($msFlagRule[1] ?? '', 'filter: var(--look-flag-shadow'));
lc_check('Minesweeper: Kontur auf der Gold-Fahne', '#78350f', lc_color($items, 'minesweeper_flags_gold', 'flag'), 3.0);
lc_check('Minesweeper: Kontur auf Sandstein-Kacheln', '#78350f', lc_color($items, 'minesweeper_tiles_sand', 'tile-bg'), 3.0);
lc_check('Minesweeper: Kontur auf Gold-Kacheln', '#78350f', lc_color($items, 'minesweeper_tiles_gold', 'tile-bg'), 3.0);
$meowCss = (string)file_get_contents(APP_ROOT . '/games/meowdoku/style.css');
$meowJs = (string)file_get_contents(APP_ROOT . '/games/meowdoku/game.js');
preg_match('/\.gp-meowdoku \.mk-cell \{([^}]*)\}/', $css, $meowCellLook);
preg_match('/\.gp-meowdoku \.mk-cell \.mk-bg\s*\{([^}]*)\}/', $css, $meowBgLook);
preg_match('/\.gp-meowdoku \.mk-cell \.mk-bg\s*\{([^}]*)\}/', $meowCss, $meowBgBase);
lc_assert('Meowdoku: Brettfilter liegt nur auf der Hintergrund-Ebene',
    str_contains($meowBgLook[1] ?? '', '--look-board-filter')
    && !str_contains($meowCellLook[1] ?? '', '--look-board-filter')
    && str_contains($meowBgBase[1] ?? '', 'background: inherit')
    && str_contains($meowBgBase[1] ?? '', 'box-shadow: inherit')
    && str_contains($meowJs, "bg.className = 'mk-bg';"));
preg_match('/@media \(prefers-reduced-motion: reduce\)\s*\{([^}]*)\}/', $meowCss, $meowReduced);
lc_assert('Meowdoku: Hintergrund-Ebene folgt dem Reduced-Motion-Schalter',
    str_contains($meowReduced[1] ?? '', '.gp-meowdoku .mk-cell .mk-bg')
    && preg_match('/html\.reduce-motion \.gp-meowdoku \.mk-cell \.mk-bg\s*,/', $meowCss) === 1);
lc_assert('Meowdoku: Kirschblüten-Brett zeigt rosige Vorschaufarben',
    ($items['meowdoku_board_sakura']['preview'] ?? []) === ['#1a0b14', '#b85670', '#f3a6b8']);
lc_assert('Wörtle: Wald-Tastatur zeigt dunkle grüne Vorschaufarben',
    ($items['wordle_keyboard_forest']['preview'] ?? []) === ['#1b3a2a', '#166534', '#4ade80']);
lc_assert('Tiefsee-Bretter: Vorschau nutzt blaue Gitterlinien',
    ($items['g2048_board_ocean']['preview'] ?? []) === ['#082f49', '#0c4a6e', '#38bdf8']
    && ($items['blockfill_board_ocean']['preview'] ?? []) === ['#082f49', '#0c4a6e', '#38bdf8']);
lc_assert('Schach: Eis-Figuren hellen auch schwarze Figuren auf',
    str_contains((string)($items['chess_pieces_ice']['css']['piece-filter'] ?? ''), 'invert('));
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

// Hochlevel-Kosmetik: Avatarfarben und 3D-Rahmen stehen global in style.css.
foreach (['c12' => 'Tiefsee', 'c13' => 'Uhrwerk', 'c14' => 'Märchenwald'] as $avatarKey => $avatarLabel) {
    $avatarHexes = $ruleHexes($ruleBody('.avatar.' . $avatarKey));
    lc_assert("Avatar {$avatarLabel}: drei Verlaufsstufen und Textfarbe", count($avatarHexes) === 4);
    if (count($avatarHexes) === 4) {
        foreach (array_slice($avatarHexes, 0, 3) as $index => $stop) {
            lc_check("Avatar {$avatarLabel}: Initiale auf Stufe " . ($index + 1), $avatarHexes[3], $stop, 4.5);
        }
    }
}
foreach (['frame-compass' => 'Kompass', 'frame-coral' => 'Koralle', 'frame-crystal' => 'Kristall', 'frame-deepsea' => 'Perlen', 'frame-clockwork' => 'Zahnrad', 'frame-fable' => 'Ranken'] as $frameClass => $frameLabel) {
    $frameHexes = $ruleHexes($ruleBody('.avatar.' . $frameClass));
    lc_assert("Rahmen {$frameLabel}: Regel mit sichtbaren Ringen", count($frameHexes) >= 3);
    $brightest = null;
    foreach ($frameHexes as $frameHex) {
        if ($brightest === null || lc_luminance($frameHex) > lc_luminance($brightest)) $brightest = $frameHex;
    }
    lc_assert("Rahmen {$frameLabel}: hellster Ring gefunden", $brightest !== null);
    if ($brightest !== null) lc_check("Rahmen {$frameLabel}: hellster Ring auf dem Seitengrund", $brightest, $pageBg, 3.0);
}

// Gemalte Themes und Profil-Deko stehen in cosmetics.css; Namenseffekte stehen
// global in style.css, damit sie auch in Ranglisten, Freundesliste und 1v1 wirken.
$cosmeticCss = (string)file_get_contents(APP_ROOT . '/assets/css/cosmetics.css');
$cosmeticRuleBody = static function (string $selector) use ($cosmeticCss): string {
    $pattern = '/' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/';
    if (preg_match_all($pattern, $cosmeticCss, $matches) < 1) return '';
    // Bei gruppierten Selektoren kann der letzte Name auch in der Gruppenregel
    // stehen; dort fehlen die Theme-Variablen. Die längste Regel ist die eigene.
    $bodies = $matches[1];
    usort($bodies, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
    return $bodies[0];
};
$newThemes = [
    'Tiefsee' => 'theme-deepsea',
    'Uhrwerk' => 'theme-clockwork',
    'Märchenwald' => 'theme-fable',
    'Nordlicht' => 'theme-aurora',
    'Lagune' => 'theme-lagoon',
    'Herbstwald' => 'theme-autumn',
    'Vulkan' => 'theme-vulcan',
    'Raumstation' => 'theme-station',
    'Retro-Arcade' => 'theme-arcade',
    'Winterhütte' => 'theme-winter',
    'Wüstenschlucht' => 'theme-canyon',
    'Bibliothek' => 'theme-library',
    'Sternwarte' => 'theme-observatory',
    'Gewächshaus' => 'theme-greenhouse',
    'Plattenladen' => 'theme-recordshop',
];
$newThemeHeads = [];
foreach ($newThemes as $themeLabel => $themeClass) {
    $themeBody = $cosmeticRuleBody('.profile-view.' . $themeClass);
    $themeHeadA = lc_css_var($themeBody, '--pt-head-a');
    $themeHeadB = lc_css_var($themeBody, '--pt-head-b');
    $themeMuted = lc_css_var($themeBody, '--muted');
    $newThemeHeads[$themeLabel] = ['a' => $themeHeadA, 'b' => $themeHeadB];
    lc_assert("Theme {$themeLabel}: eigene Textfarbe für gedämpften Text", $themeMuted !== null);
    lc_assert("Theme {$themeLabel}: gemaltes Bild ist lokal verlinkt", str_contains($themeBody, "url('../img/cosmetics/"));
    lc_check("Theme {$themeLabel}: gedämpfter Text oben", $themeMuted, $themeHeadA, 4.5);
    lc_check("Theme {$themeLabel}: gedämpfter Text unten", $themeMuted, $themeHeadB, 4.5);
    lc_check("Theme {$themeLabel}: gedämpfter Text auf hellster Kartenfläche", $themeMuted, $lightest, 4.5);
    lc_assert("Theme {$themeLabel}: gedämpfter Text bleibt leiser als --text-dim",
        lc_luminance((string)$themeMuted) < lc_luminance($textDim));

    $previewBody = $cosmeticRuleBody('.theme-preview.' . $themeClass);
    $themePreview = $ruleHexes($previewBody);
    lc_assert("Theme-Vorschau {$themeLabel}: gemaltes Thumbnail und Scrim",
        str_contains($previewBody, "url('../img/cosmetics/")
        && str_contains($previewBody, 'rgba('));
    lc_assert("Theme-Vorschau {$themeLabel}: Textfarbe vorhanden", $themePreview !== []);
    if ($themePreview !== []) {
        $previewText = $themePreview[count($themePreview) - 1];
        $badgeBg = $ruleHexes($cosmeticRuleBody('.theme-preview-label'))[0] ?? null;
        lc_assert("Theme-Vorschau {$themeLabel}: dunkles Text-Badge vorhanden", $badgeBg !== null);
        if ($badgeBg !== null) {
            lc_check("Theme-Vorschau {$themeLabel}: Text auf dem Badge", $previewText, $badgeBg, 4.5);
        }
    }
}

foreach (['deepsea' => 'Meeresleuchten', 'clockwork' => 'Messingglanz', 'fable' => 'Feenlicht', 'golddust' => 'Goldstaub', 'oil' => 'Ölglanz', 'embers' => 'Glutfunken'] as $effectKey => $effectLabel) {
    $newEffectHexes = $ruleHexes($ruleBody('.name-effect-' . $effectKey));
    lc_assert("Namenseffekt {$effectLabel}: Regel mit vier Verlaufsstufen", count($newEffectHexes) === 4);
    $newEffectDark = $darkest($newEffectHexes);
    lc_assert("Namenseffekt {$effectLabel}: dunkelster Stop gefunden", $newEffectDark !== null);
    if ($newEffectDark !== null) {
        foreach ($newThemeHeads as $themeLabel => $heads) {
            lc_check("Namenseffekt {$effectLabel}: dunkelster Stop auf Theme {$themeLabel} oben", $newEffectDark, $heads['a'], 3.0);
            lc_check("Namenseffekt {$effectLabel}: dunkelster Stop auf Theme {$themeLabel} unten", $newEffectDark, $heads['b'], 3.0);
        }
        lc_check("Namenseffekt {$effectLabel}: dunkelster Stop auf Karte ohne Theme", $newEffectDark, $surface, 3.0);
    }
}

// Profil-Deko: alle zwölf Motive haben lokale Ebenen und einen dunklen Scrim.
foreach (['deepsea', 'clockwork', 'fable', 'bonsai', 'telescope', 'gramophone', 'vulcan', 'station', 'arcade', 'winter', 'canyon', 'library'] as $decorKey) {
    $decorBody = $cosmeticRuleBody('.profile-decor.decor-' . $decorKey);
    lc_assert("Profil-Deko {$decorKey}: mittlere und vordere Ebene lokal verlinkt",
        str_contains($decorBody, "decor-mid-640.webp") && str_contains($decorBody, "decor-front-640.webp"));
    $decorPreviewBody = $cosmeticRuleBody('.decor-preview.decor-' . $decorKey . ' .decor-preview-art');
    lc_assert("Profil-Deko {$decorKey}: eigene Vorschau lokal verlinkt", str_contains($decorPreviewBody, "decor-preview-320.webp"));
}
// Profil-Banner: sieben Motive mit lokalem breitem Bild, eigener Rahmenfarbe,
// dunklem Ersatzgrund und eigener Vorschau.
foreach (['sudoku-boss', 'flappy-boss', 'stack-boss', 'snake-boss', 'minesweeper-boss', 'pong-boss', 'boss'] as $bannerSlug) {
    $bannerBody = $cosmeticRuleBody('.profile-banner.banner-' . $bannerSlug);
    lc_assert("Profil-Banner {$bannerSlug}: eigenes Motiv ist lokal verlinkt",
        str_contains($bannerBody, "cosmetics/banner-{$bannerSlug}/banner-1280.webp"));
    $bannerLine = lc_css_var($bannerBody, '--pb-line');
    $bannerBgMatch = [];
    $bannerHasBg = preg_match('/background-color:\s*(#[0-9a-f]{6})/i', $bannerBody, $bannerBgMatch) === 1;
    lc_assert("Profil-Banner {$bannerSlug}: Rahmenfarbe und dunkler Ersatzgrund vorhanden",
        $bannerLine !== null && $bannerHasBg);
    if ($bannerLine !== null && $bannerHasBg) {
        lc_check("Profil-Banner {$bannerSlug}: Rahmen hebt sich vom Ersatzgrund ab", $bannerLine, $bannerBgMatch[1], 1.6);
    }
    $bannerPreviewBody = $cosmeticRuleBody('.banner-preview.banner-' . $bannerSlug . ' .banner-preview-art');
    lc_assert("Profil-Banner {$bannerSlug}: eigene Vorschau ist lokal verlinkt",
        str_contains($bannerPreviewBody, "cosmetics/banner-{$bannerSlug}/banner-preview-320.webp"));
}
$bannerScrim = $cosmeticRuleBody('.profile-banner::after');
lc_assert('Profil-Banner: dunkler Verlauf sichert den Streifen ab', str_contains($bannerScrim, 'linear-gradient') && str_contains($bannerScrim, 'rgba(4, 8, 12,'));

$decorScrim = $cosmeticRuleBody('.profile-decor .pd-scrim');
lc_assert('Profil-Deko: Scrim sichert den Textkontrast', str_contains($decorScrim, 'rgba(6, 8, 12,'));
lc_assert('Profil-Deko: Ebene ignoriert Klicks', str_contains($cosmeticRuleBody('.profile-decor'), 'pointer-events: none'));
lc_assert('Profil-Deko: Bewegung wird bei prefers-reduced-motion gestoppt',
    str_contains($cosmeticCss, '@media (prefers-reduced-motion: reduce)') && str_contains($cosmeticCss, '.reduce-motion .profile-decor .pd-layer'));

// Looks-Übersicht: Kacheltexte und der Hinweis über dem Raster.
$countsColor = lc_resolve_var(lc_css_property($ruleBody('.looks-overview-counts'), 'color'), $rootVars);
$lockColor = lc_resolve_var(lc_css_property($ruleBody('.looks-overview-lock'), 'color'), $rootVars);
$hintColor = lc_resolve_var(lc_css_property($ruleBody('.looks-overview-hint'), 'color'), $rootVars);
lc_check('Looks-Kachel: Anzahl auf der Kachel', $countsColor, $surface, 4.5);
lc_check('Looks-Kachel: Sperrhinweis auf der Kachel', $lockColor, $surface, 4.5);
lc_check('Looks-Übersicht: Hinweistext auf dem Seitengrund', $hintColor, $pageBg, 4.5);

// Stack-Anprobe: Einleitung, Feldbeschriftung, Statustext und Hinweis.
$tryTagColor = lc_resolve_var(lc_css_property($ruleBody('.look-try-head .looks-subtitle span'), 'color'), $rootVars);
$tryTitleColor = lc_resolve_var(lc_css_property($ruleBody('.look-try-head p'), 'color'), $rootVars);
$tryHintColor = lc_resolve_var(lc_css_property($ruleBody('.look-try-hint'), 'color'), $rootVars);
$tryFieldColor = lc_resolve_var(lc_css_property($ruleBody('.look-try-field'), 'color'), $rootVars);
$tryStatusColor = lc_resolve_var(lc_css_property($ruleBody('.look-try-status'), 'color'), $rootVars);
$surface2 = lc_css_var($rootVars, '--surface-2') ?? '#23262e';
lc_check('Stack-Anprobe: Zusatz „kostenlos“ neben der Überschrift', $tryTagColor, $surface, 4.5);
lc_check('Stack-Anprobe: Einleitungstext auf der Karte', $tryTitleColor, $surface, 4.5);
lc_check('Stack-Anprobe: Hinweis unter der Auswahl', $tryHintColor, $surface, 4.5);
lc_check('Stack-Anprobe: Beschriftung der Auswahlfelder', $tryFieldColor, $surface, 4.5);
lc_check('Stack-Anprobe: Statustext auf der Statusfläche', $tryStatusColor, $surface2, 4.5);
$tryChecksSummaryColor = lc_resolve_var(lc_css_property($ruleBody('.look-try-checks summary'), 'color'), $rootVars);
$tryChecksSummarySpan = lc_resolve_var(lc_css_property($ruleBody('.look-try-checks summary span'), 'color'), $rootVars);
$tryChecksStrong = lc_resolve_var(lc_css_property($ruleBody('.look-try-checks strong'), 'color'), $rootVars);
$tryChecksSmall = lc_resolve_var(lc_css_property($ruleBody('.look-try-checks small'), 'color'), $rootVars);
$tryChecksWarn = lc_resolve_var(lc_css_property($ruleBody('.look-try-checks li[data-ok="0"] strong'), 'color'), $rootVars);
lc_check('Anprobe: Prüfwerte-Überschrift auf der Fläche', $tryChecksSummaryColor, $surface2, 4.5);
lc_check('Anprobe: Prüfwerte-Zusammenfassung auf der Fläche', $tryChecksSummarySpan, $surface2, 4.5);
lc_check('Anprobe: Prüfwert auf der Fläche', $tryChecksStrong, $surface2, 4.5);
lc_check('Anprobe: Mindestwert auf der Fläche', $tryChecksSmall, $surface2, 4.5);
lc_check('Anprobe: fehlgeschlagener Prüfwert auf der Fläche', $tryChecksWarn, $surface2, 4.5);

// Saison-Looks: Katalog, Saison-Sets, Vorschauen und Flächen.
echo "\nSaison-Looks\n";
$seasonDefs = game_season_definitions();
lc_assert('Saison-Looks: drei Saisons in fester Reihenfolge',
    array_keys($seasonDefs) === ['winter', 'halloween', 'summer']);
$seasonFailures = [];
$seasonCatalogKeys = [];
foreach ($seasonDefs as $seasonKey => $seasonDef) {
    if ((int)($seasonDef['streak_days'] ?? 0) !== 7) $seasonFailures[] = $seasonKey . ' Serie';
    if (count((array)$seasonDef['items']) !== 3) $seasonFailures[] = $seasonKey . ' Anzahl';
    foreach (['rounds' => 10, 'dailies' => 3, 'wins' => 5] as $actionKey => $target) {
        if ((int)($seasonDef['actions'][$actionKey]['target'] ?? 0) !== $target) {
            $seasonFailures[] = $seasonKey . ' ' . $actionKey;
        }
    }
    foreach ((array)$seasonDef['items'] as $seasonItemKey) {
        $seasonCatalogKeys[(string)$seasonItemKey] = true;
        $seasonItem = $items[(string)$seasonItemKey] ?? null;
        if ($seasonItem === null) { $seasonFailures[] = $seasonItemKey . ' fehlt'; continue; }
        if (($seasonItem['season'] ?? '') !== $seasonKey) $seasonFailures[] = $seasonItemKey . ' season';
        if (empty($seasonItem['earned_only']) || !empty($seasonItem['is_active'])) $seasonFailures[] = $seasonItemKey . ' earned';
        if (!empty($seasonItem['unlock_achievement'])) $seasonFailures[] = $seasonItemKey . ' achievement';
        if (($seasonItem['reward_hint'] ?? '') !== game_season_reward_hint((string)$seasonKey)
            || !str_contains((string)($seasonItem['reward_hint'] ?? ''), (string)$seasonDef['period'])) {
            $seasonFailures[] = $seasonItemKey . ' hint';
        }
        if (($seasonItem['game_key'] ?? '') === '' || ($seasonItem['slot'] ?? '') === '') {
            $seasonFailures[] = $seasonItemKey . ' slot';
        }
    }
}
foreach ($items as $itemKey => $item) {
    if ((string)($item['season'] ?? '') === '') continue;
    if (!isset($seasonCatalogKeys[(string)$itemKey])) $seasonFailures[] = $itemKey . ' nicht im Saison-Set';
}
lc_assert('Saison-Looks: Katalog und Saison-Sets decken sich, verdient ohne Erfolg',
    $seasonFailures === [], implode(', ', $seasonFailures));

// Labyrinth: Schnee-Weg bleibt vor Standard- und Gold-Wänden lesbar.
$snowPath = $gradientStops((string)($items['maze_path_snow']['css']['board-surface'] ?? ''));
$snowDefaultWall = $gradientStops($mazeWall[1] ?? '');
lc_assert('Labyrinth: Schnee-Weg setzt einen hellen Weg auf dunklem Grund',
    !isset($items['maze_path_snow']['css']['path-filter'])
    && $snowPath === ['#f8fafc', '#dbeafe']
    && ($items['maze_path_snow']['css']['board-bg'] ?? '') === '#0f172a');
lc_assert('Labyrinth: Vorschau zeigt die echten Schnee-Farben',
    ($items['maze_path_snow']['preview'] ?? []) === array_merge($snowPath, ['#0f172a']));
lc_assert('Labyrinth: Standardwand besteht aus zwei dunklen Stops',
    $snowDefaultWall === ['#202638', '#111522'], implode(', ', $snowDefaultWall));
$snowMin = 99.0;
foreach ($snowPath as $snowStop) {
    foreach ($snowDefaultWall as $wallStop) $snowMin = min($snowMin, lc_ratio($snowStop, $wallStop));
    foreach ($goldWallStops as $wallStop) {
        lc_check("Labyrinth: Schnee-Weg {$snowStop} auf Gold-Wand", $snowStop, $wallStop, 1.3);
    }
}
lc_assert('Labyrinth: Schnee-Weg bleibt vor der Standardwand klar heller', $snowMin >= 3.0, sprintf('%.2f:1', $snowMin));

// 2048 Strandbrett und Wörtle Sonnen-Tastatur.
lc_assert('2048: Strandbrett zeigt Wasser und Sand',
    ($items['g2048_board_beach']['css'] ?? []) === ['board-bg' => '#0e7490', 'board-surface' => '#155e75']
    && ($items['g2048_board_beach']['preview'] ?? []) === ['#0e7490', '#155e75', '#fde68a']);
lc_check('2048: Strandbrett hebt die Fläche vom Grund ab',
    lc_color($items, 'g2048_board_beach', 'board-surface'), lc_color($items, 'g2048_board_beach', 'board-bg'), 1.3);
lc_assert('Wörtle: Sonnen-Tastatur zeigt die echten Tastenfarben',
    ($items['wordle_keyboard_sun']['preview'] ?? []) === ['#fef3c7', '#fde68a', '#f59e0b']);
lc_assert('Wörtle Kürbis: eigene Kachel- und Textfarben',
    lc_color($items, 'wordle_tiles_pumpkin', 'wd-g') === '#365314'
    && lc_color($items, 'wordle_tiles_pumpkin', 'wd-y') === '#9a3412'
    && lc_color($items, 'wordle_tiles_pumpkin', 'wd-x') === '#2e1065'
    && lc_color($items, 'wordle_tiles_pumpkin', 'wd-g-text') === '#f7fee7'
    && lc_color($items, 'wordle_tiles_pumpkin', 'wd-y-text') === '#fff7ed');

// Saison-Sets und Saison-Streifen: Texte auf Karten- und Streifenflächen.
$seasonHintColor = lc_resolve_var(lc_css_property($ruleBody('.season-sets-hint'), 'color'), $rootVars);
$seasonDescColor = lc_resolve_var(lc_css_property($ruleBody('.season-card-desc'), 'color'), $rootVars);
$seasonLabelColor = lc_resolve_var(lc_css_property($ruleBody('.season-progress-label'), 'color'), $rootVars);
$seasonActionColor = lc_resolve_var(lc_css_property($ruleBody('.season-actions li'), 'color'), $rootVars);
$seasonFootColor = lc_resolve_var(lc_css_property($ruleBody('.season-card-foot'), 'color'), $rootVars);
$seasonItemTitleColor = lc_resolve_var(lc_css_property($ruleBody('.season-item-text strong'), 'color'), $rootVars);
$seasonSmallColor = lc_resolve_var(lc_css_property($ruleBody('.season-item-text small'), 'color'), $rootVars);
$seasonStripNoteColor = lc_resolve_var(lc_css_property($ruleBody('.season-strip-note'), 'color'), $rootVars);
lc_check('Saison-Sets: Hinweistext auf dem Seitengrund', $seasonHintColor, $pageBg, 4.5);
lc_check('Saison-Karte: Beschreibung auf der Karte', $seasonDescColor, $surface, 4.5);
lc_check('Saison-Karte: Serien-Beschriftung auf der Karte', $seasonLabelColor, $surface, 4.5);
lc_check('Saison-Karte: Aktionszeile auf der Karte', $seasonActionColor, $surface, 4.5);
lc_check('Saison-Karte: Fußnote auf der Karte', $seasonFootColor, $surface, 4.5);
lc_check('Saison-Karte: Look-Name auf der Look-Fläche', $seasonItemTitleColor, $surface2, 4.5);
lc_check('Saison-Karte: Look-Zusatz auf der Look-Fläche', $seasonSmallColor, $surface2, 4.5);
lc_check('Saison-Streifen: Hinweis auf der Streifenfläche', $seasonStripNoteColor, $surface, 4.5);
lc_assert('Saison-Looks: Karten, Streifen und Balken haben eigene Regeln',
    str_contains($profileCss, '.season-strip.is-current') && str_contains($profileCss, '.season-card.is-active')
    && str_contains($profileCss, '.season-bar > span'));

echo "\nLook-Farben: {$checks} Prüfungen, {$failures} Fehler.\n";
exit($failures === 0 ? 0 : 1);
