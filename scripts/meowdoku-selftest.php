<?php
/**
 * NEXUS Arcade – Selbsttest für Kronendoku
 * ============================================================================
 * Prüft ohne Browser und ohne Datenbank:
 *   1. Generator: Regeln, Regionen-Zusammenhang, Eindeutigkeit, Determinismus
 *   2. Zugprüfung: Herzen, Reset, Lösung
 *   3. Serverseitige Wertung: Punkte, Sterne, Daily-Pflicht
 *   4. Laufzeit der Generierung je Schwierigkeit
 *
 * Aufruf:
 *   php scripts/meowdoku-selftest.php
 * Exit-Code 0 = alle Prüfungen bestanden.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

$failures = 0;
$checks   = 0;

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

/** Regionen auf Zusammenhang prüfen (BFS ab der ersten Zelle). */
function regions_connected(int $n, array $regions): bool
{
    $total = $n * $n;
    for ($id = 0; $id < $n; $id++) {
        $cells = [];
        foreach ($regions as $cell => $regionId) {
            if ((int)$regionId === $id) $cells[] = $cell;
        }
        if (!$cells) return false;

        $seen = [$cells[0] => true];
        $queue = [$cells[0]];
        while ($queue) {
            $cell = array_pop($queue);
            foreach (meowdoku_neighbors($cell, $n) as $nb) {
                if (!isset($seen[$nb]) && (int)$regions[$nb] === $id) {
                    $seen[$nb] = true;
                    $queue[] = $nb;
                }
            }
        }
        if (count($seen) !== count($cells)) return false;
    }
    return true;
}

/** Kanonische Regionsform: Labels normalisieren und alle acht Symmetrien. */
function canonical_region_shape(array $regions, int $n): string
{
    $best = null;
    $total = $n * $n;
    for ($t = 0; $t < 8; $t++) {
        $mapped = array_fill(0, $total, -1);
        foreach ($regions as $cell => $id) {
            $mapped[meowdoku_transform_cell((int)$cell, $n, $t)] = (int)$id;
        }
        $labels = [];
        $next = 0;
        $parts = [];
        foreach ($mapped as $id) {
            if (!isset($labels[$id])) $labels[$id] = $next++;
            $parts[] = $labels[$id];
        }
        $key = implode(',', $parts);
        if ($best === null || strcmp($key, $best) < 0) $best = $key;
    }
    return $best;
}

// ---------------------------------------------------------------- Generator
section('Generator und Eindeutigkeit');

$sizes = ['easy' => 6, 'medium' => 7, 'hard' => 8];
$timings = [];
$generated = [];

foreach ($sizes as $difficulty => $n) {
    $puzzles = 24;
    $seedBase = 0x51A7 + $n * 7919;
    $times = [];
    $allRules = true;
    $allUnique = true;
    $allConnected = true;
    $allRegions = true;
    $allBalanced = true;
    $allNoSingleton = true;
    $deterministic = true;

    for ($i = 0; $i < $puzzles; $i++) {
        $seed = ($seedBase + $i * 104729) & 0xFFFFFFFF;
        $start = microtime(true);
        $puzzle = meowdoku_generate($difficulty, $seed);
        $times[] = (microtime(true) - $start) * 1000;

        $regions = array_map('intval', $puzzle['regions']);
        $solution = array_map('intval', $puzzle['solution']);

        if ($puzzle['n'] !== $n) $allRules = false;
        if (!meowdoku_solution_valid($n, $regions, $solution)) $allRules = false;
        if (!regions_connected($n, $regions)) $allConnected = false;

        $regionIds = array_values(array_unique($regions));
        sort($regionIds);
        if ($regionIds !== range(0, $n - 1)) $allRegions = false;

        // Keine Region darf das Brett dominieren (Obergrenze 1,75 × N).
        $regionSizes = array_count_values($regions);
        if (max($regionSizes) > (int)ceil(1.75 * $n)) $allBalanced = false;
        if (min($regionSizes) < 2) $allNoSingleton = false;

        if (meowdoku_count_solutions($n, $regions, 2) !== 1) $allUnique = false;

        // Zweiter Lauf mit demselben Seed muss exakt dasselbe Rätsel liefern.
        $again = meowdoku_generate($difficulty, $seed);
        if (json_encode($again) !== json_encode($puzzle)) $deterministic = false;

        $generated[$difficulty][] = $puzzle;
    }

    $timings[$difficulty] = $times;
    sort($times);
    $avg = array_sum($times) / count($times);
    $max = $times[count($times) - 1];

    check($allRules, "{$difficulty}: Lösung hält alle Regeln ein");
    check($allConnected, "{$difficulty}: alle Regionen sind zusammenhängend");
    check($allRegions, "{$difficulty}: genau {$n} Regionen");
    check($allBalanced, "{$difficulty}: keine Region über 1,75×N");
    check($allNoSingleton, "{$difficulty}: keine Ein-Zellen-Region");
    check($allUnique, "{$difficulty}: jede Lösung ist eindeutig");
    check($deterministic, "{$difficulty}: gleicher Seed erzeugt dasselbe Rätsel");
    printf("    %d Rätsel: ø %.1f ms · max %.1f ms\n", $puzzles, $avg, $max);
}

// Laufzeit-Grenze: 8×8 darf auf Shared Hosting nicht aus dem Ruder laufen.
$hardMax = max($timings['hard']);
$hardAvg = array_sum($timings['hard']) / count($timings['hard']);
check($hardMax < 2500, 'schwer: kein Ausreißer über 2,5 s', sprintf('max %.0f ms', $hardMax));
check($hardAvg < 400, 'schwer: durchschnittlich unter 400 ms', sprintf('ø %.0f ms', $hardAvg));

// Eine echte 200-Level-Runde darf nicht auf wenigen Grundformen stehen bleiben.
section('Schwere 8×8-Runde über 200 Level');

$roundBase = 0x6D2B79F5;
$roundTimes = [];
$roundShapes = [];
$roundFast = true;
$roundValid = true;
for ($level = 1; $level <= 200; $level++) {
    $seed = meowdoku_level_seed($roundBase, $level);
    $start = microtime(true);
    // Den Produktionspfad messen: schneller Generator plus deterministischer
    // Bank-Fallback für Seeds, die ihr Versuchsbudget ausschöpfen.
    $puzzle = meowdoku_generate('hard', $seed);
    $roundTimes[] = (microtime(true) - $start) * 1000;
    if ($puzzle === null) { $roundFast = false; continue; }

    $sizes = array_count_values($puzzle['regions']);
    if (meowdoku_count_solutions(8, $puzzle['regions'], 2) !== 1
        || !meowdoku_solution_valid(8, $puzzle['regions'], $puzzle['solution'])
        || !regions_connected(8, $puzzle['regions'])
        || min($sizes) < 2 || max($sizes) > 12) {
        $roundValid = false;
    }
    $roundShapes[] = canonical_region_shape($puzzle['regions'], 8);
}
sort($roundTimes);
$roundShapeCounts = array_count_values($roundShapes);
$roundP95 = $roundTimes[(int)floor(0.95 * (count($roundTimes) - 1))];
$roundMax = max($roundTimes);
$roundRepeat = $roundShapeCounts ? max($roundShapeCounts) : 0;

check($roundFast, '200 Level werden ohne leeren Generatorlauf erzeugt');
check($roundValid, '200 Level sind gültig, zusammenhängend und eindeutig');
check(count($roundShapeCounts) >= 190, 'mindestens 190 verschiedene kanonische Formen', (string)count($roundShapeCounts));
check($roundRepeat <= 2, 'keine Form mehr als zweimal in 200 Leveln', (string)$roundRepeat);
check($roundP95 < 500, 'schwer: p95 unter 500 ms', sprintf('p95 %.0f ms', $roundP95));
check($roundMax < 2500, 'schwer: Worst Case unter 2,5 s', sprintf('max %.0f ms', $roundMax));
printf("    200 Level: %d Formen · max %d× · p95 %.0f ms · max %.0f ms\n",
    count($roundShapeCounts), $roundRepeat, $roundP95, $roundMax);

// Die Bank bleibt als Fallback verfügbar und muss weiterhin eindeutig sein.
$fallbackPuzzle = meowdoku_generate_hard_from_bank(meowdoku_level_seed($roundBase, 200));
$fallbackSizes = $fallbackPuzzle ? array_count_values($fallbackPuzzle['regions']) : [];
check($fallbackPuzzle !== null
    && meowdoku_count_solutions(8, $fallbackPuzzle['regions'], 2) === 1
    && meowdoku_solution_valid(8, $fallbackPuzzle['regions'], $fallbackPuzzle['solution'])
    && min($fallbackSizes) >= 2 && max($fallbackSizes) <= 12,
    'Fallback-Bank liefert weiterhin ein gültiges 8×8-Rätsel');

// Ein erzwungenes Ende des Fast-Generators muss deterministisch in der Bank
// landen – ohne Wanduhr und ohne einen zweiten, anderen Pfad.
$forcedFallback = meowdoku_generate('hard', meowdoku_level_seed($roundBase, 200), true, 0, 0);
check($forcedFallback !== null
    && meowdoku_count_solutions(8, $forcedFallback['regions'], 2) === 1
    && meowdoku_solution_valid(8, $forcedFallback['regions'], $forcedFallback['solution']),
    'öffentlicher Generator fällt bei erschöpftem Budget auf die Bank zurück');

// ---------------------------------------------------------------- Züge
section('Zugprüfung und Herzen');

$puzzle = $generated['medium'][0];
$level = [
    'n'        => $puzzle['n'],
    'regions'  => $puzzle['regions'],
    'solution' => $puzzle['solution'],
    'crowns'   => [],
    'marks'    => [],
    'hearts'   => MEOWDOKU_HEARTS,
    'solved'   => false,
    'stars'    => 0,
    'resets'   => 0,
    'wrong'    => 0,
];
$n = (int)$level['n'];

// Korrekte Krone setzen; ein Feld in derselben Zeile ist dann regelwidrig.
$solutionCell = (int)$level['solution'][0];
$seedCrown = meowdoku_apply_target($level, $solutionCell, 'crown');
check($seedCrown['ok'] === true && in_array($solutionCell, $level['crowns'], true), 'erste Lösungskrone wird gesetzt');

$wrongCell = -1;
for ($c = 0; $c < $n; $c++) {
    $candidate = intdiv($solutionCell, $n) * $n + $c;
    if ($candidate !== $solutionCell) { $wrongCell = $candidate; break; }
}
check($wrongCell >= 0, 'falsches Testfeld gefunden');

$first = meowdoku_apply_target($level, $wrongCell, 'crown');
check($first['wrong'] === true && $first['hearts'] === 2, 'regelwidrige Krone kostet ein Herz');
check(!in_array($wrongCell, $level['crowns'], true), 'regelwidrige Krone wird nicht gesetzt');

$level['started_at'] = time() - 30;
$level['solved_at'] = time() - 20;
$resetBefore = time();
$second = meowdoku_apply_target($level, $wrongCell, 'crown');
$third = meowdoku_apply_target($level, $wrongCell, 'crown');
check($second['hearts'] === 1 && $third['reset'] === true, 'dritter Fehler setzt das Rätsel zurück');
check($level['hearts'] === MEOWDOKU_HEARTS && $level['crowns'] === [] && $level['resets'] === 1,
    'Reset füllt Herzen auf und leert das Brett');
check($level['started_at'] >= $resetBefore, 'automatischer Reset beginnt eine neue Levelzeit');
check($level['solved_at'] === null, 'automatischer Reset löscht den alten Lösezeitpunkt');

$mark = meowdoku_apply_target($level, 0, 'mark');
check($mark['ok'] === true && in_array(0, $level['marks'], true), 'Markierung wird gesetzt');

$clear = meowdoku_apply_target($level, 0, 'empty');
check($clear['ok'] === true && !in_array(0, $level['marks'], true), 'Markierung wird gelöscht');

$solvedLevel = [
    'n'        => $puzzle['n'],
    'regions'  => $puzzle['regions'],
    'solution' => $puzzle['solution'],
    'crowns'   => [],
    'marks'    => [],
    'hearts'   => MEOWDOKU_HEARTS,
    'solved'   => false,
    'stars'    => 0,
    'resets'   => 0,
    'wrong'    => 0,
];
$last = [];
foreach ($puzzle['solution'] as $cell) {
    $last = meowdoku_apply_target($solvedLevel, (int)$cell, 'crown');
}
check($last['solved'] === true && $solvedLevel['solved'] === true, 'vollständige Lösung wird erkannt');
check($last['stars'] === 3 && $solvedLevel['stars'] === 3, 'Lösung ohne Fehler ergibt drei Sterne');
check(count($solvedLevel['crowns']) === $n, 'genau eine Krone pro Zeile/Spalte');

// ---------------------------------------------------------------- Wertung
section('Serverseitige Wertung');

$levels = [];
for ($i = 1; $i <= 10; $i++) {
    $levels[] = [
        'n' => 7, 'regions' => [], 'solution' => [],
        'crowns' => [], 'marks' => [], 'hearts' => 3,
        'solved' => true, 'stars' => $i === 1 ? 2 : 3, 'resets' => 0, 'wrong' => 0,
    ];
}
$state = ['seed' => 1, 'difficulty' => 'medium', 'levels' => $levels];
$eval = score_meowdoku(
    ['difficulty' => 'medium', 'state_json' => json_encode($state)],
    [],
    600
);
check($eval['score_value'] === 10, 'zehn gelöste Rätsel werden gezählt');
check($eval['points'] === 18 * 10 + 3 * 29 + 40, 'Punkteformel passt', (string)$eval['points']);
check(meowdoku_round_points(['solved' => 1, 'stars' => 3]) === 27, 'einzelnes Rätsel bringt 27 Punkte');
check(($eval['aux_value'] & 1) !== 0, 'Perfekt-Flag wird gesetzt');
check(($eval['aux_value'] & 4) !== 0, 'Ohne-Reset-Flag wird gesetzt');
check($eval['won'] === true, 'zehn Rätsel gelten als gewonnene Runde');
check($eval['detail']['verified'] === 'server', 'Wertung ist als serverseitig markiert');

// Zwischenwertung: Bereits pro Rätsel gutgeschriebene Punkte dürfen bei der
// Endwertung nicht ein zweites Mal gezahlt werden.
$paidState = $state;
$paidState['awarded_points'] = 18 * 10 + 3 * 29 + 40;
$paidState['awarded_xp'] = (int)ceil((18 * 10 + 3 * 29 + 40) / 2);
$paidEval = score_meowdoku(
    ['difficulty' => 'medium', 'state_json' => json_encode($paidState)],
    [],
    600
);
check($paidEval['points'] === 0 && $paidEval['xp'] === 0,
    'Endwertung zahlt bereits gutgeschriebene Rätsel nicht erneut',
    $paidEval['points'] . '/' . $paidEval['xp']);
check($paidEval['already_points'] === $paidState['awarded_points']
    && $paidEval['already_xp'] === $paidState['awarded_xp'],
    'bereits gutgeschriebene Beträge werden ausgewiesen');

$partialState = $state;
$partialState['levels'] = array_slice($state['levels'], 0, 2);
$partialState['awarded_points'] = 18 + 3 * 2; // erstes Rätsel mit zwei Sternen
$partialState['awarded_xp'] = (int)ceil($partialState['awarded_points'] / 2);
$partialEval = score_meowdoku(
    ['difficulty' => 'medium', 'state_json' => json_encode($partialState)],
    [],
    600
);
check($partialEval['points'] === (18 * 2 + 3 * 5) - $partialState['awarded_points'],
    'Endwertung zahlt nur den noch offenen Rest',
    (string)$partialEval['points']);

// Ein schnelles Folgelevel darf eine bereits bezahlte Runde nicht nachträglich
// verwerfen; es wird nur selbst nicht belohnt.
$now = time();
$mixedLevels = [
    [
        'n' => 6, 'regions' => [], 'solution' => [], 'crowns' => [], 'marks' => [],
        'hearts' => 3, 'solved' => true, 'stars' => 3, 'resets' => 0, 'wrong' => 0,
        'started_at' => $now - 10, 'solved_at' => $now,
    ],
    [
        'n' => 6, 'regions' => [], 'solution' => [], 'crowns' => [], 'marks' => [],
        'hearts' => 3, 'solved' => true, 'stars' => 3, 'resets' => 0, 'wrong' => 0,
        'started_at' => $now, 'solved_at' => $now,
    ],
];
$mixedState = [
    'seed' => 1, 'difficulty' => 'easy', 'levels' => $mixedLevels,
    'awarded_points' => 27, 'awarded_xp' => 14,
];
$mixedEval = score_meowdoku(
    [
        'difficulty' => 'easy',
        'state_json' => json_encode($mixedState),
        'started_at' => date('Y-m-d H:i:s', $now - 10),
    ],
    [],
    10
);
check($mixedEval['points'] === 0 && $mixedEval['xp'] === 0,
    'Endwertung zahlt das schnelle Folgelevel nicht nach',
    $mixedEval['points'] . '/' . $mixedEval['xp']);
check($mixedEval['detail']['eligible_levels'] === 1 && $mixedEval['won'] === false,
    'Endwertung zählt nur das plausible Level und keine gewonnene Runde',
    (string)$mixedEval['detail']['eligible_levels']);

// Tages-Challenge: erst nach allen drei Rätseln werten, dann ganz normal.
$dailyLevelsArray = [];
for ($i = 0; $i < 3; $i++) {
    $dailyLevelsArray[] = [
        'n' => 7, 'regions' => [], 'solution' => [],
        'crowns' => [], 'marks' => [], 'hearts' => 3,
        'solved' => true, 'stars' => 3, 'resets' => 0, 'wrong' => 0,
        'started_at' => 0, 'solved_at' => 0,
    ];
}
$dailyState = [
    'seed' => 3, 'difficulty' => 'medium', 'daily' => daily_today(),
    'daily_levels' => 3, 'levels' => $dailyLevelsArray,
];
$dailyEval = score_meowdoku(
    ['difficulty' => 'medium', 'state_json' => json_encode($dailyState)],
    [],
    60
);
check($dailyEval['won'] === true, 'Tages-Challenge nach drei Rätseln gewonnen');
check($dailyEval['score_value'] === 3, 'Tages-Challenge zählt alle drei Rätsel');
check($dailyEval['detail']['daily'] === true && $dailyEval['detail']['daily_levels'] === 3,
    'Tages-Challenge ist als Daily markiert');
check($dailyEval['points'] > 0, 'Tages-Challenge bringt Punkte', (string)$dailyEval['points']);

$short = score_meowdoku(
    ['difficulty' => 'easy', 'state_json' => json_encode(['seed' => 2, 'difficulty' => 'easy', 'levels' => [
        ['n' => 6, 'regions' => [], 'solution' => [], 'crowns' => [], 'marks' => [], 'hearts' => 3, 'solved' => true, 'stars' => 2, 'resets' => 0],
    ]])],
    [],
    60
);
check($short['score_value'] === 1 && $short['won'] === false, 'eine Lösung ist noch keine gewonnene Runde');

// ---------------------------------------------------------------- Ergebnis
echo "\n";
if ($failures > 0) {
    echo "FEHLGESCHLAGEN: {$failures} von {$checks} Prüfungen.\n";
    exit(1);
}
echo "Alle {$checks} Prüfungen bestanden.\n";
exit(0);
