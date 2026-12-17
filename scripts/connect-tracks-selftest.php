<?php
/**
 * NEXUS Arcade – Selbsttest für Gleiswerk
 * ============================================================================
 * Prüft ohne Browser:
 *   1. die vorberechnete Serverbank (Größen, Gültigkeit, Eindeutigkeit)
 *   2. die Gästebank (4–8, Lösungen, IDs)
 *   3. Levelgrößen und Determinismus
 *   4. Zugprüfung: Teilmasken, Fehler, Herzen, Reset, Lösung
 *   5. Punkte, Zusammenfassung und serverseitige Wertung
 *
 * Aufruf:
 *   php -d extension=pdo_mysql scripts/connect-tracks-selftest.php
 * Exit-Code 0 = alle Prüfungen bestanden.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/connect_tracks.php';
require_once __DIR__ . '/../includes/connect_tracks_generator.php';

$failures = 0;
$checks = 0;

function check(bool $ok, string $label, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failures++;
    echo "  ✗ {$label}" . ($detail !== '' ? " – {$detail}" : '') . "\n";
}

function section(string $title): void
{
    echo "\n{$title}\n";
}

function empty_state(): array
{
    $state = connect_tracks_init_state(['seed' => 123456], 'medium');
    $state['level_started_at'] = time() - 20;
    return $state;
}

function apply_solution_cells(array $puzzle): array
{
    $cells = [];
    foreach ($puzzle['solution'] as $cell => $mask) {
        if (!isset($puzzle['givens'][$cell])) {
            $cells[] = ['cell' => (int)$cell, 'mask' => (int)$mask];
        }
    }
    return $cells;
}

// ------------------------------------------------------------------- Serverbank
section('Serverbank');

$bank = connect_tracks_bank();
check(count($bank['all']) === 180, '180 Server-Rätsel vorhanden', (string)count($bank['all']));
$bySize = [];
foreach ($bank['all'] as $puzzle) {
    $size = (int)($puzzle['size'] ?? 0);
    $bySize[$size] = ($bySize[$size] ?? 0) + 1;
}
ksort($bySize);
check(array_keys($bySize) === range(4, 12), 'Größen 4 bis 12 vorhanden');
$sizeOk = true;
foreach ($bySize as $size => $count) {
    if ($count !== 20) $sizeOk = false;
}
check($sizeOk, 'je 20 Rätsel pro Größe', json_encode($bySize));

$ids = [];
$valid = true;
$rowsCols = true;
foreach ($bank['all'] as $puzzle) {
    $ids[] = (int)$puzzle['id'];
    if (!connect_tracks_validate_solution($puzzle)) $valid = false;
    if (count($puzzle['rows']) !== (int)$puzzle['size'] || count($puzzle['cols']) !== (int)$puzzle['size']) $rowsCols = false;
}
check(count(array_unique($ids)) === count($ids), 'Rätsel-IDs sind eindeutig');
check($valid, 'alle Lösungen sind regelkonform');
check($rowsCols, 'alle Randzahlen sind vollständig');

// Stichprobe: die teure Eindeutigkeitsprüfung nicht für alle 180 Rätsel.
$unique = true;
$uniqueChecked = 0;
foreach (range(4, 12) as $size) {
    $pool = $bank['by_size'][$size] ?? [];
    foreach ([0, count($pool) - 1] as $index) {
        $puzzle = $pool[$index] ?? null;
        if (!$puzzle) { $unique = false; continue; }
        $result = connect_tracks_solve($puzzle, 2, 2000000);
        if ($result['aborted'] || $result['count'] !== 1) $unique = false;
        $uniqueChecked++;
    }
}
check($unique, 'Stichprobe: Lösungen sind eindeutig (' . $uniqueChecked . ' Rätsel)');

// ------------------------------------------------------------------- Gästebank
section('Gästebank');

$guestFile = __DIR__ . '/../games/connect-tracks/bank.js';
$guestRaw = is_file($guestFile) ? (string)file_get_contents($guestFile) : '';
$guest = [];
if (preg_match('/window\.CONNECT_TRACKS_GUEST_BANK\s*=\s*(\[.*\]);/s', $guestRaw, $m)) {
    $decoded = json_decode($m[1], true);
    if (is_array($decoded)) $guest = $decoded;
}
check(count($guest) === 60, '60 Gäste-Rätsel vorhanden', (string)count($guest));
$guestBySize = [];
$guestValid = true;
$guestIds = [];
foreach ($guest as $puzzle) {
    $guestBySize[(int)$puzzle['size']] = ($guestBySize[(int)$puzzle['size']] ?? 0) + 1;
    $guestIds[] = (int)$puzzle['id'];
    $converted = [
        'size' => (int)$puzzle['size'],
        'a' => (int)$puzzle['a'],
        'b' => (int)$puzzle['b'],
        'rows' => array_values(array_map('intval', $puzzle['rows'])),
        'cols' => array_values(array_map('intval', $puzzle['cols'])),
        'givens' => [],
        'solution' => array_map('intval', $puzzle['solution']),
    ];
    foreach (($puzzle['givens'] ?? []) as $given) {
        $converted['givens'][(int)$given['cell']] = (int)$given['mask'];
    }
    if (!connect_tracks_validate_solution($converted)) $guestValid = false;
}
ksort($guestBySize);
check($guestBySize === [4 => 12, 5 => 12, 6 => 12, 7 => 12, 8 => 12], 'je 12 Gäste-Rätsel pro Größe 4–8', json_encode($guestBySize));
check($guestValid, 'alle Gäste-Lösungen sind regelkonform');
check(count(array_unique($guestIds)) === count($guestIds), 'Gäste-IDs sind eindeutig');
check(!str_contains($guestRaw, '"solution":null'), 'Gäste-Lösungen sind vorhanden');

// ------------------------------------------------------------------- Level
section('Level und Determinismus');

check(connect_tracks_size_for_level('easy', 1) === 4, 'Leicht startet bei 4×4');
check(connect_tracks_size_for_level('easy', 17) === 8, 'Leicht endet bei 8×8');
check(connect_tracks_size_for_level('medium', 1) === 5, 'Mittel startet bei 5×5');
check(connect_tracks_size_for_level('medium', 22) === 10, 'Mittel endet bei 10×10');
check(connect_tracks_size_for_level('hard', 1) === 6, 'Schwer startet bei 6×6');
check(connect_tracks_size_for_level('hard', 13) === 12, 'Schwer endet bei 12×12');

$a = connect_tracks_puzzle_for_level(987654, 'medium', 3);
$b = connect_tracks_puzzle_for_level(987654, 'medium', 3);
check($a !== null && $b !== null && (int)$a['id'] === (int)$b['id'], 'gleicher Seed und Level liefern dasselbe Rätsel');
$public = connect_tracks_public_puzzle($a);
check(!array_key_exists('solution', $public), 'öffentliches Rätsel enthält keine Lösung');

// ---------------------------------------------------------------- Zugprüfung
section('Zugprüfung');

$puzzle = connect_tracks_pool(5)[0];
$state = empty_state();
$solutionCell = null;
foreach ($puzzle['solution'] as $cell => $mask) {
    if (!isset($puzzle['givens'][$cell])) { $solutionCell = (int)$cell; break; }
}
$wrongCell = -1;
for ($i = 0; $i < 25; $i++) {
    if (!isset($puzzle['solution'][$i])) { $wrongCell = $i; break; }
}
$wrongMask = 5;
if (isset($puzzle['solution'][$wrongCell]) || $wrongCell < 0) $wrongMask = 5;

$wrong = connect_tracks_apply_cells($state, $puzzle, [['cell' => $wrongCell, 'mask' => $wrongMask]], 'set');
check($wrong['ok'] && $wrong['wrong'] && $wrong['hearts'] === 2, 'falsches Feld kostet genau ein Herz');
check(empty($state['board']), 'falsches Feld wird nicht übernommen');

$solutionMask = (int)$puzzle['solution'][$solutionCell];
$partial = $solutionMask & -$solutionMask;
$partialResult = connect_tracks_apply_cells($state, $puzzle, [['cell' => $solutionCell, 'mask' => $partial]], 'set');
check($partialResult['ok'] && !$partialResult['wrong'] && !$partialResult['solved'], 'Teilmaske der Lösung wird akzeptiert');
check((int)$state['board'][$solutionCell] === $partial, 'Teilmaske steht auf dem Brett');

$clear = connect_tracks_apply_cells($state, $puzzle, [['cell' => $solutionCell, 'mask' => 0]], 'clear');
check($clear['ok'] && !isset($state['board'][$solutionCell]), 'Löschen entfernt ein Gleis ohne Fehler');

$resetState = empty_state();
$reset = connect_tracks_apply_cells($resetState, $puzzle, [], 'reset');
check($reset['ok'] && $reset['reset'] && $reset['hearts'] === 3, 'Reset füllt die Herzen auf');
check((int)$resetState['level_resets'] === 1 && (int)$resetState['total_resets'] === 1, 'Reset wird gezählt');

$fresh = empty_state();
$full = connect_tracks_apply_cells($fresh, $puzzle, apply_solution_cells($puzzle), 'set');
check($full['ok'] && $full['solved'], 'vollständige Lösung wird erkannt');
check(connect_tracks_board_solved($puzzle, $fresh['board']), 'Brett entspricht der Lösung');
check($fresh['hearts'] === 3, 'Lösen kostet kein Herz');

$final = connect_tracks_finalize_level($fresh, $puzzle, ['started_at' => date('Y-m-d H:i:s', time() - 20)]);
check((int)$final['summary']['points'] === 15, '5×5 ohne Fehler gibt 15 Punkte');
check((int)$fresh['level'] === 2 && count($fresh['solved']) === 1, 'gelöstes Rätsel erhöht das Level');
check((int)$final['summary']['solved'] === 1 && !empty($final['summary']['perfect']), 'Zusammenfassung zählt Solved und Perfect');

// Zeitprüfung pro Rätsel: zu schnell = 0 Punkte, spätere Rätsel bleiben wertbar.
check(connect_tracks_min_level_seconds(4) === 2
    && connect_tracks_min_level_seconds(12) === 12,
    'Mindestdauer skaliert mit der Brettgröße',
    connect_tracks_min_level_seconds(4) . '/' . connect_tracks_min_level_seconds(12));
$fastState = connect_tracks_init_state(['seed' => 55], 'medium');
$fastState['level_started_at'] = time();
$fastFinal = connect_tracks_finalize_level($fastState, $puzzle, ['started_at' => date('Y-m-d H:i:s')]);
check(empty($fastState['solved'][0]['plausible'])
    && (int)($fastState['solved'][0]['points'] ?? -1) === 0
    && (int)($fastFinal['summary']['points'] ?? -1) === 0
    && (int)($fastFinal['summary']['plausible'] ?? -1) === 0,
    'zu schnelles Rätsel bringt keine Punkte',
    json_encode($fastState['solved'][0] ?? null));
check(empty($fastFinal['summary']['perfect']),
    'zu schnelles Rätsel zählt nicht als Perfect',
    json_encode($fastFinal['summary'] ?? null));
$fastState['level_started_at'] = time() - 20;
$secondPuzzle = connect_tracks_pool(5)[1];
connect_tracks_finalize_level($fastState, $secondPuzzle, ['started_at' => date('Y-m-d H:i:s', time() - 20)]);
$mixedSummary = connect_tracks_summary($fastState);
check((int)$mixedSummary['solved'] === 2 && (int)$mixedSummary['plausible'] === 1
    && (int)$mixedSummary['points'] === 15
    && empty($mixedSummary['perfect']),
    'späteres normales Rätsel zählt nach einem zu schnellen, die Runde ist aber nicht Perfect',
    json_encode($mixedSummary));

// Dritter Fehler setzt nur das aktuelle Rätsel zurück.
$exhaust = empty_state();
for ($i = 0; $i < 3; $i++) {
    connect_tracks_apply_cells($exhaust, $puzzle, [['cell' => $wrongCell, 'mask' => $wrongMask]], 'set');
}
check($exhaust['hearts'] === 3 && empty($exhaust['board']) && (int)$exhaust['total_mistakes'] === 3, 'dritter Fehler setzt Rätsel und Herzen zurück');

// ------------------------------------------------------------------- Wertung
section('Wertung');

$scoringState = empty_state();
$entry = [
    'level' => 1, 'size' => 5, 'id' => (int)$puzzle['id'], 'seconds' => 10,
    'mistakes' => 0, 'resets' => 0, 'points' => 15, 'plausible' => true,
];
$scoringState['solved'] = [$entry];
$scoringState['level'] = 2;
$scoringState['total_mistakes'] = 0;
$scoringState['total_resets'] = 0;
$scored = score_connect_tracks(
    ['started_at' => date('Y-m-d H:i:s', time() - 30), 'state_json' => json_encode($scoringState)],
    [],
    30
);
check((int)$scored['score_value'] === 1, 'Wertung zählt gelöste Rätsel');
check((int)$scored['points'] === 15 && (int)$scored['already_points'] === 0, 'Wertung zahlt die Rätselpunkte');
check(((int)$scored['aux_value'] & 1) === 1, 'perfect-Flag wird gesetzt');
check(connect_tracks_level_points(5, 0) === 15, 'Reset ohne Fehler behält den +5-Bonus');
check(connect_tracks_level_points(5, 1) === 10, 'ein Fehler entfernt den +5-Bonus');

check(CONNECT_TRACKS_MAX_POINTS >= 400 && CONNECT_TRACKS_MAX_POINTS <= 500,
    'Gleiswerk-Rundendeckel liegt bei etwa 450 Punkten',
    (string)CONNECT_TRACKS_MAX_POINTS);
check(connect_tracks_round_points(600) === CONNECT_TRACKS_MAX_POINTS
    && connect_tracks_round_points(120) === 120,
    'Rundenpunkte-Helfer kappt nur oberhalb des Deckels');
$capState = empty_state();
$capState['solved'] = [];
for ($i = 0; $i < 40; $i++) {
    $capState['solved'][] = [
        'level' => $i + 1, 'size' => 5, 'id' => $i + 1, 'seconds' => 10,
        'mistakes' => 0, 'resets' => 0, 'points' => 15, 'plausible' => true,
    ];
}
$capState['level'] = 41;
$capSummary = connect_tracks_summary($capState);
check((int)$capSummary['solved'] === 40 && (int)$capSummary['plausible'] === 40
    && (int)$capSummary['points'] === CONNECT_TRACKS_MAX_POINTS,
    'Rundendeckel begrenzt 40 plausible Rätsel auf 450 Punkte',
    json_encode($capSummary));
$capped = score_connect_tracks(
    ['started_at' => date('Y-m-d H:i:s', time() - 300), 'state_json' => json_encode($capState)],
    [],
    300
);
check((int)$capped['points'] === CONNECT_TRACKS_MAX_POINTS
    && (int)$capped['detail']['points'] === CONNECT_TRACKS_MAX_POINTS
    && (int)$capped['bonus_base'] === CONNECT_TRACKS_MAX_POINTS,
    'Endwertung und Bonus-Basis sind auf 450 gedeckelt',
    json_encode(['points' => $capped['points'] ?? null, 'basis' => $capped['bonus_base'] ?? null]));

$dailyState = empty_state();
$dailyState['daily'] = '2026-12-06';
$dailyState['daily_levels'] = 3;
$dailyState['solved'] = [
    ['level' => 1, 'size' => 5, 'id' => 1, 'seconds' => 8, 'mistakes' => 0, 'resets' => 0, 'points' => 15, 'plausible' => true],
    ['level' => 2, 'size' => 5, 'id' => 2, 'seconds' => 8, 'mistakes' => 0, 'resets' => 0, 'points' => 15, 'plausible' => true],
    ['level' => 3, 'size' => 6, 'id' => 3, 'seconds' => 8, 'mistakes' => 0, 'resets' => 0, 'points' => 18, 'plausible' => true],
];
$dailyState['total_mistakes'] = 0;
$dailyState['total_resets'] = 0;
$daily = score_connect_tracks(
    ['started_at' => date('Y-m-d H:i:s', time() - 40), 'state_json' => json_encode($dailyState)],
    [],
    40
);
check((int)$daily['score_value'] === 3, 'Daily wertet genau drei Rätsel');
check((int)$daily['detail']['levels'] === 3, 'Daily-Detail enthält drei Level');
check((int)$daily['points'] === 48 && (int)$daily['already_points'] === 0
    && ($daily['won'] ?? false) === true
    && ((int)$daily['aux_value'] & 1) === 1,
    'Daily wird vollständig in der Endwertung gewertet und ist ohne Fehler perfekt',
    json_encode([
        'points' => $daily['points'] ?? null,
        'already' => $daily['already_points'] ?? null,
        'aux' => $daily['aux_value'] ?? null,
    ]));

// ------------------------------------------------------------------- Ergebnis
echo "\n";
if ($failures === 0) {
    echo "Gleiswerk-Selbsttest bestanden: {$checks} Prüfungen.\n";
    exit(0);
}
echo "Gleiswerk-Selbsttest fehlgeschlagen: {$failures} von {$checks} Prüfungen.\n";
exit(1);
