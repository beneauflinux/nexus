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

function lc_color(array $items, string $key, string $property): ?string
{
    $value = $items[$key]['css'][$property] ?? null;
    return is_string($value) && preg_match('/^#[0-9a-f]{6}$/i', $value) === 1 ? $value : null;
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
$pairs = [
    ['Sudoku Papier: Zahl', ['sudoku_grid_parchment', 'accent-2'], ['sudoku_grid_parchment', 'board-surface'], 4.5],
    ['Sudoku Tinte: Zahl', ['sudoku_numbers_ink', 'accent-2'], ['sudoku_numbers_ink', 'board-surface'], 4.5],
    ['Sudoku Tinte: Vorgabe', ['sudoku_numbers_ink', 'accent'], ['sudoku_numbers_ink', 'board-bg'], 4.5],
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

echo "\nCSS-Verdrahtung\n";
$css = (string)file_get_contents(APP_ROOT . '/assets/css/game-looks.css');
preg_match('/\.gp-tictactoe \.ttt-mark-x\s*\{([^}]*)\}/', $css, $tttRule);
lc_assert('Tic-Tac-Toe X behält den Text-Clip', str_contains($tttRule[1] ?? '', 'background-clip: text'));
preg_match('/\.gp-maze \.maze-tile\.is-wall\s*\{([^}]*)\}/', $css, $mazeWall);
preg_match('/\.gp-maze \.maze-tile\.is-floor:not\(\.is-player\)\s*\{([^}]*)\}/', $css, $mazeFloor);
lc_assert('Labyrinth: Wandfilter ist getrennt', str_contains($mazeWall[1] ?? '', '--look-wall-filter'));
lc_assert('Labyrinth: Wegfilter ist getrennt', str_contains($mazeFloor[1] ?? '', '--look-path-filter'));
lc_assert('Labyrinth: Katalog nutzt Wandfilter', isset($items['maze_walls_neon']['css']['wall-filter']));
lc_assert('Labyrinth: Katalog nutzt Wegfilter', isset($items['maze_path_stars']['css']['path-filter']));

echo "\nLook-Farben: {$checks} Prüfungen, {$failures} Fehler.\n";
exit($failures === 0 ? 0 : 1);
