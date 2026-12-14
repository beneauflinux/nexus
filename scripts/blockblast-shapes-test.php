<?php
/**
 * NEXUS Arcade – Block-Blast-Formen
 * ============================================================================
 * Prüft die Formenliste auf Vollständigkeit und Gleichstand mit dem Client:
 *   - die alten 21 Formen behalten ihren Index (laufende Spielstände),
 *   - das L (vier Steine) und das gespiegelte J gibt es in allen vier
 *     Drehungen, die große Ecke (V) ebenfalls in allen vier Drehungen,
 *   - das kleine Drei-Steine-L (Pferdesprung) bleibt in allen vier Drehungen,
 *   - der Server legt L, gespiegeltes L und V auf ein leeres Brett,
 *   - jede Form ist zusammenhängend, ohne Doppelfelder und passt aufs Feld,
 *   - der Zufall erreicht jede Form,
 *   - games/block-blast/game.js führt dieselben Formen mit denselben
 *     Gewichten in derselben Reihenfolge.
 *
 * Braucht weder Datenbank noch Webserver.
 *
 * Aufruf:
 *   php scripts/blockblast-shapes-test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/blockblast.php';

$failed = 0;

function bbtest_check(string $label, bool $ok, string $detail = ''): void
{
    global $failed;
    if ($ok) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failed++;
    echo "  ✗ {$label}" . ($detail !== '' ? " – {$detail}" : '') . "\n";
}

/** Felder so verschieben, dass die kleinste Zeile und Spalte 0 sind. */
function bbtest_normalize(array $cells): array
{
    $minR = min(array_column($cells, 0));
    $minC = min(array_column($cells, 1));
    return array_map(static fn(array $c): array => [$c[0] - $minR, $c[1] - $minC], $cells);
}

/** Eindeutiger Schlüssel einer Form (Lage egal, Drehung zählt). */
function bbtest_key(array $cells): string
{
    $cells = bbtest_normalize($cells);
    usort($cells, static fn(array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
    return json_encode($cells);
}

/** Form um 90° je Schritt drehen. */
function bbtest_rotate(array $cells, int $times): array
{
    for ($i = 0; $i < $times; $i++) {
        $cells = array_map(static fn(array $c): array => [$c[1], -$c[0]], $cells);
    }
    return bbtest_normalize($cells);
}

/** Die vier Drehungen einer Ausgangsform, ohne doppelte. */
function bbtest_rotations(array $base): array
{
    $out = [];
    for ($i = 0; $i < 4; $i++) {
        $out[bbtest_key(bbtest_rotate($base, $i))] = true;
    }
    return array_keys($out);
}

/** Orthogonal zusammenhängend? */
function bbtest_connected(array $cells): bool
{
    $cells = bbtest_normalize($cells);
    $lookup = [];
    foreach ($cells as [$r, $c]) {
        $lookup[$r . ':' . $c] = true;
    }
    $first = $cells[0];
    $queue = [$first];
    $seen = [$first[0] . ':' . $first[1] => true];
    while ($queue) {
        [$r, $c] = array_shift($queue);
        foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dr, $dc]) {
            $key = ($r + $dr) . ':' . ($c + $dc);
            if (!isset($lookup[$key]) || isset($seen[$key])) continue;
            $seen[$key] = true;
            $queue[] = [$r + $dr, $c + $dc];
        }
    }
    return count($seen) === count($cells);
}

$shapes = bb_shapes();
$keys = array_map(static fn(array $s): string => bbtest_key($s['c']), $shapes);

echo "Block Blast: Formen\n";

bbtest_check('32 Formen vorhanden', count($shapes) === 32, (string)count($shapes));
bbtest_check(
    'Alte 21 Formen behalten ihren Index',
    md5(json_encode(array_map(static fn(array $s): array => $s['c'], array_slice($shapes, 0, 21)))) === '386323f18b663f27492254d4d903749e'
);
bbtest_check('Keine doppelte Form', count(array_unique($keys)) === count($keys), (string)(count($keys) - count(array_unique($keys))) . ' doppelt');

$valid = true;
$detail = '';
foreach ($shapes as $i => $shape) {
    $cells = $shape['c'];
    $unique = array_unique(array_map(static fn(array $c): string => $c[0] . ':' . $c[1], $cells));
    $maxR = max(array_column($cells, 0));
    $maxC = max(array_column($cells, 1));
    if (count($unique) !== count($cells) || !bbtest_connected($cells) || $maxR >= BB_N || $maxC >= BB_N) {
        $valid = false;
        $detail = 'Form ' . $i;
        break;
    }
    if ($shape['w'] <= 0) {
        $valid = false;
        $detail = 'Gewicht Form ' . $i;
        break;
    }
}
bbtest_check('Alle Formen gültig, verbunden und auf 8×8 passend', $valid, $detail);

$families = [
    'L in allen vier Drehungen' => [[0, 0], [1, 0], [2, 0], [2, 1]],
    'Gespiegeltes L in allen vier Drehungen' => [[0, 1], [1, 1], [2, 0], [2, 1]],
    'Große Ecke (V) in allen vier Drehungen' => [[0, 0], [1, 0], [2, 0], [2, 1], [2, 2]],
    'Kleines L (Pferdesprung) in allen vier Drehungen' => [[0, 0], [0, 1], [1, 0]],
];
foreach ($families as $label => $base) {
    $rotations = bbtest_rotations($base);
    $hits = array_values(array_filter($rotations, static fn(string $key): bool => in_array($key, $keys, true)));
    bbtest_check($label, count($rotations) === 4 && count($hits) === 4, count($hits) . ' von ' . count($rotations));
}

$smallWeight = 0;
foreach (range(9, 12) as $i) $smallWeight += $shapes[$i]['w'];
$totalWeight = array_sum(array_column($shapes, 'w'));
bbtest_check(
    'Kleines L mindestens so oft wie vor den neuen Formen',
    $smallWeight * 70 >= 12 * $totalWeight,
    sprintf('%d/%d = %.2f %%, alt 12/70 = %.2f %%', $smallWeight, $totalWeight, 100 * $smallWeight / $totalWeight, 100 * 12 / 70)
);

$rng = 20261214;
$seen = [];
for ($i = 0; $i < 5000; $i++) {
    $seen[bb_random_shape($rng)] = true;
}
bbtest_check('Zufall nutzt alle 32 Formen', count($seen) === count($shapes), count($seen) . ' von ' . count($shapes));

$state = [
    'board' => array_fill(0, BB_N * BB_N, null),
    'tray' => [
        ['shape' => 21, 'color' => 0, 'used' => false],
        ['shape' => 25, 'color' => 1, 'used' => false],
        ['shape' => 29, 'color' => 2, 'used' => false],
    ],
    'score' => 0,
    'lines' => 0,
    'streak' => 0,
    'max_clear' => 0,
    'pieces' => 0,
    'rng' => 20261214,
    'status' => 'active',
    'game_over' => false,
    'last_gain' => 0,
    'cleared' => [],
];
$moveOk = bb_apply_move($state, 0, 0, 0)
    && bb_apply_move($state, 1, 0, 2)
    && bb_apply_move($state, 2, 4, 0);
$cellsOk = true;
foreach ([0, 8, 16, 17] as $idx) $cellsOk = $cellsOk && $state['board'][$idx] === 0;
foreach ([3, 11, 18, 19] as $idx) $cellsOk = $cellsOk && $state['board'][$idx] === 1;
foreach ([32, 33, 34, 40, 48] as $idx) $cellsOk = $cellsOk && $state['board'][$idx] === 2;
bbtest_check(
    'Server legt L, gespiegeltes L und große Ecke',
    $moveOk && $cellsOk && (int)$state['score'] === 26 && (int)$state['pieces'] === 3,
    'Score ' . $state['score'] . ', Steine ' . $state['pieces']
);

$js = (string)file_get_contents(__DIR__ . '/../games/block-blast/game.js');
preg_match_all('/^\s*\{ c: (\[\[[^\n]+?\]\]), w: (\d+) \},$/m', $js, $matches, PREG_SET_ORDER);
$same = count($matches) === count($shapes);
$detail = count($matches) . ' im Client';
if ($same) {
    foreach ($shapes as $i => $shape) {
        $cells = json_decode($matches[$i][1], true);
        if ($cells !== $shape['c'] || (int)$matches[$i][2] !== (int)$shape['w']) {
            $same = false;
            $detail = 'Form ' . $i . ' weicht ab';
            break;
        }
    }
}
bbtest_check('Client führt dieselben Formen, Gewichte und Reihenfolge', $same, $detail);

echo "\nBlock-Blast-Formen: " . ($failed === 0 ? 'alle Prüfungen bestanden.' : $failed . ' Prüfungen fehlgeschlagen.') . "\n";
exit($failed === 0 ? 0 : 1);
