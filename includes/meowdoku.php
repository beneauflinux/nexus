<?php
/**
 * Kronendoku (Meowdoku) – serverseitige Rätsel und Zugprüfung.
 * ============================================================================
 * Das Spiel ist die Star-Battle-/Queens-Logik: Auf einem N×N-Feld liegt genau
 * eine Krone in jeder Reihe, jeder Spalte und jeder zusammenhängenden
 * Farbregion. Zwei Kronen dürfen sich nicht berühren – auch nicht diagonal.
 *
 * Der Server erzeugt das Rätsel aus einem Seed, behält die Lösung und prüft
 * jeden Zug. Der Client bekommt nur Regionen, Kronen und Markierungen; die
 * Lösung verlässt den Server nie. Herzen, Fehler und gelöste Rätsel entstehen
 * ausschließlich aus serverseitigem Zustand.
 *
 * RNG: mulberry32 (rng2048_next) – deterministisch pro Seed und Level, damit
 * alle Spieler einer Tages-Challenge exakt dasselbe Rätsel erhalten.
 */

require_once __DIR__ . '/game2048.php'; // rng2048_next (mulberry32)

if (!defined('MEOWDOKU_MAX_LEVELS'))   define('MEOWDOKU_MAX_LEVELS', 200);
if (!defined('MEOWDOKU_CLEAR_LEVELS')) define('MEOWDOKU_CLEAR_LEVELS', 10);
if (!defined('MEOWDOKU_HEARTS'))       define('MEOWDOKU_HEARTS', 3);
// Mindestdauer wie in score_meowdoku(): eine Runde dauert mindestens fünf
// Sekunden, je gelöstem Rätsel mindestens vier. Dieselben Werte gelten für die
// Sofortgutschrift, damit sie die Endwertung nicht umgeht.
if (!defined('MEOWDOKU_MIN_ROUND_SECONDS')) define('MEOWDOKU_MIN_ROUND_SECONDS', 5);
if (!defined('MEOWDOKU_MIN_LEVEL_SECONDS')) define('MEOWDOKU_MIN_LEVEL_SECONDS', 4);

/** Brettgröße je Schwierigkeit. */
function meowdoku_config(string $difficulty): array
{
    return [
        'easy'   => ['n' => 6],
        'medium' => ['n' => 7],
        'hard'   => ['n' => 8],
    ][$difficulty] ?? ['n' => 7];
}

/** Orthogonale Nachbarfelder in fester Reihenfolge. */
function meowdoku_neighbors(int $idx, int $n): array
{
    static $cache = [];
    if (isset($cache[$n][$idx])) return $cache[$n][$idx];

    $r = intdiv($idx, $n);
    $c = $idx % $n;
    $out = [];
    if ($r > 0)     $out[] = $idx - $n;
    if ($r < $n - 1) $out[] = $idx + $n;
    if ($c > 0)     $out[] = $idx - 1;
    if ($c < $n - 1) $out[] = $idx + 1;
    return $cache[$n][$idx] = $out;
}

/** Fisher-Yates mit dem deterministischen RNG. */
function meowdoku_shuffle(array $items, int &$rng): array
{
    for ($i = count($items) - 1; $i > 0; $i--) {
        $j = (int)floor(rng2048_next($rng) * ($i + 1));
        if ($j > $i) $j = $i;
        [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
    }
    return $items;
}

/**
 * Gültige Kronenverteilung: eine Krone pro Zeile/Spalte, benachbarte Zeilen
 * mindestens zwei Spalten auseinander (verhindert diagonale Berührung).
 *
 * @return int[]|null Spalte je Zeile
 */
function meowdoku_star_layout(int $n, int &$rng): ?array
{
    $cols = array_fill(0, $n, -1);
    $used = array_fill(0, $n, false);

    $search = function (int $row, int $prev) use (&$search, &$cols, &$used, $n, &$rng): bool {
        if ($row === $n) return true;

        $order = meowdoku_shuffle(range(0, $n - 1), $rng);
        foreach ($order as $c) {
            if ($used[$c]) continue;
            if ($prev >= 0 && abs($c - $prev) < 2) continue;

            $used[$c] = true;
            $cols[$row] = $c;
            if ($search($row + 1, $c)) return true;
            $used[$c] = false;
            $cols[$row] = -1;
        }
        return false;
    };

    if (!$search(0, -1)) return null;
    return $cols;
}

/**
 * Regionen wachsen lassen – unter ständiger Eindeutigkeitsprüfung.
 *
 * Jede Region startet an ihrer Lösungskrone. Dann wird Zelle für Zelle eine
 * freie Zelle an eine benachbarte Region gehängt; nach jedem Schritt zählt
 * der Solver die Lösungen. Nur wenn die gesetzte Lösung weiterhin die einzige
 * ist, bleibt die Zelle zugewiesen. So entsteht am Ende ein zusammenhängendes
 * Regionsbild mit genau einer logischen Lösung – ohne teures Verwerfen
 * fertiger Zufalls-Partitionen.
 *
 * @param int[] $stars Spalte je Zeile
 * @return int[]|null Regions-ID je Feld
 */
function meowdoku_grow_regions(int $n, array $stars, int &$rng, int $maxRestarts = 40): ?array
{
    $total = $n * $n;
    // Kompaktere Regionen: weniger große Blobs und mehr sichtbare Farbwechsel.
    $cap = max(3, (int)ceil(2.1 * $n));

    for ($restart = 0; $restart < $maxRestarts; $restart++) {
        $region = array_fill(0, $total, -1);
        $sizes = array_fill(0, $n, 1);
        $assigned = 0;
        foreach ($stars as $row => $col) {
            $region[$row * $n + $col] = $row;
            $assigned++;
        }

        $complete = true;
        while ($assigned < $total) {
            $small = [];
            $roomy = [];
            $capped = [];
            for ($cell = 0; $cell < $total; $cell++) {
                if ($region[$cell] !== -1) continue;
                $seen = [];
                foreach (meowdoku_neighbors($cell, $n) as $nb) {
                    $id = $region[$nb];
                    if ($id >= 0 && !isset($seen[$id])) {
                        $seen[$id] = true;
                        $pair = [$cell, $id];
                        if ($sizes[$id] === 1) $small[] = $pair;
                        elseif ($sizes[$id] < $cap) $roomy[] = $pair;
                        else $capped[] = $pair;
                    }
                }
            }
            if (!$small && !$roomy && !$capped) { $complete = false; break; }

            // Kleine Regionen zuerst wachsen lassen, dann die normalen, erst
            // zuletzt Regionen über der Obergrenze. Die drei Töpfe sind
            // disjunkt – so prüft der Solver keine Zelle doppelt.
            $accepted = false;
            foreach ([$small, $roomy, $capped] as $pool) {
                if (!$pool) continue;
                foreach (meowdoku_shuffle($pool, $rng) as [$cell, $id]) {
                    $region[$cell] = $id;
                    if (meowdoku_count_solutions($n, $region, 2) === 1) {
                        $sizes[$id]++;
                        $assigned++;
                        $accepted = true;
                        break 2;
                    }
                    $region[$cell] = -1;
                }
            }
            if (!$accepted) { $complete = false; break; }
        }

        if ($complete && max($sizes) <= $cap && min($sizes) >= 2) return $region;
    }
    return null;
}

/** Prüft, ob alle Zellen einer Region orthogonal zusammenhängen. */
function meowdoku_region_connected(int $n, array $regions, int $id): bool
{
    $cells = [];
    foreach ($regions as $cell => $regionId) {
        if ((int)$regionId === $id) $cells[] = (int)$cell;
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
    return count($seen) === count($cells);
}

/**
 * Ein einzelner Einzelzellen-Tausch reicht bei engen Regionen oft nicht, weil
 * die Eindeutigkeit sonst kippt. Dieser Fallback verschiebt zwei Zellen einer
 * zu großen Region gemeinsam in dieselbe Nachbarregion.
 *
 * @return array{0:int[],1:int,2:int}|null [Regionen, Geber-ID, Nehmer-ID]
 */
function meowdoku_try_pair_move(int $n, array $regions, array $solution, array $sizes, int $targetMax, array $ids): ?array
{
    foreach ($ids as $id) {
        if (($sizes[$id] ?? 0) <= $targetMax) continue;
        $cells = [];
        foreach ($regions as $cell => $regionId) {
            if ((int)$regionId === $id && !in_array((int)$cell, $solution, true)) {
                $cells[] = (int)$cell;
            }
        }

        for ($i = 0; $i < count($cells); $i++) {
            for ($j = $i + 1; $j < count($cells); $j++) {
                $candidates = [];
                foreach ([$cells[$i], $cells[$j]] as $cell) {
                    foreach (meowdoku_neighbors($cell, $n) as $nb) {
                        $other = (int)$regions[$nb];
                        if ($other !== $id && ($sizes[$other] ?? 0) + 2 <= $targetMax) {
                            $candidates[$other] = true;
                        }
                    }
                }
                uksort($candidates, static function (int $a, int $b) use ($sizes): int {
                    return ($sizes[$a] ?? 0) <=> ($sizes[$b] ?? 0) ?: $a <=> $b;
                });

                foreach (array_keys($candidates) as $other) {
                    $next = $regions;
                    $next[$cells[$i]] = $other;
                    $next[$cells[$j]] = $other;
                    if (!meowdoku_region_connected($n, $next, $id)) continue;
                    if (!meowdoku_region_connected($n, $next, $other)) continue;
                    if (meowdoku_count_solutions($n, $next, 2) !== 1) continue;
                    return [$next, $id, $other];
                }
            }
        }
    }
    return null;
}

/**
 * Macht große Regionen kompakter: Randzellen wandern in benachbarte kleinere
 * Regionen, sofern die Geberregion zusammenhängend und die Lösung weiterhin
 * eindeutig bleibt. Das ist deutlich billiger als ein noch engerer
 * Wachstums-Cap und verhindert einzelne Riesenblobs.
 */
function meowdoku_compact_regions(int $n, array $regions, array $solution, int $targetMax): array
{
    $targetMax = max(3, $targetMax);
    for ($pass = 0; $pass < 12; $pass++) {
        $sizes = array_count_values($regions);
        $ids = array_keys($sizes);
        usort($ids, static function (int $a, int $b) use ($sizes): int {
            return ($sizes[$b] ?? 0) <=> ($sizes[$a] ?? 0) ?: $a <=> $b;
        });

        $moved = false;
        foreach ($ids as $id) {
            if (($sizes[$id] ?? 0) <= $targetMax) continue;

            $cells = [];
            foreach ($regions as $cell => $regionId) {
                if ((int)$regionId === $id) $cells[] = (int)$cell;
            }

            foreach ($cells as $cell) {
                // Lösungskronen bleiben in ihrer Region; sonst passt die
                // gespeicherte Lösung nicht mehr zu den neuen Regionen.
                if (in_array($cell, $solution, true)) continue;
                $candidates = [];
                foreach (meowdoku_neighbors($cell, $n) as $nb) {
                    $other = (int)$regions[$nb];
                    if ($other !== $id && ($sizes[$other] ?? 0) < $targetMax) {
                        $candidates[$other] = true;
                    }
                }
                uksort($candidates, static function (int $a, int $b) use ($sizes): int {
                    return ($sizes[$a] ?? 0) <=> ($sizes[$b] ?? 0) ?: $a <=> $b;
                });

                foreach (array_keys($candidates) as $other) {
                    $next = $regions;
                    $next[$cell] = $other;
                    if (!meowdoku_region_connected($n, $next, $id)) continue;
                    if (meowdoku_count_solutions($n, $next, 2) !== 1) continue;

                    $regions = $next;
                    $sizes[$id]--;
                    $sizes[$other]++;
                    $moved = true;
                    break 2;
                }
            }
        }

        if (!$moved) {
            $pair = meowdoku_try_pair_move($n, $regions, $solution, $sizes, $targetMax, $ids);
            if ($pair !== null) {
                $regions = $pair[0];
                $moved = true;
            }
        }

        if (!$moved) break;
    }
    return $regions;
}

/**
 * Lösungen zählen (höchstens $limit). Zeilenweise Suche mit Spalten- und
 * Regions-Bitmasken; benachbarte Zeilen brauchen mindestens eine Spalte Abstand.
 */
function meowdoku_count_solutions(int $n, array $regions, int $limit = 2): int
{
    $count = 0;
    $colUsed = 0;
    $regUsed = 0;
    $nodes = 0;
    $nodeLimit = 200000;

    $search = function (int $row, int $prevCol) use (&$search, &$count, &$colUsed, &$regUsed, &$nodes, $nodeLimit, $n, $regions, $limit): void {
        if ($count >= $limit) return;
        if (++$nodes > $nodeLimit) { $count = $limit; return; } // pathologisch: als mehrdeutig verwerfen
        if ($row === $n) { $count++; return; }

        for ($c = 0; $c < $n; $c++) {
            if ($colUsed & (1 << $c)) continue;
            if ($prevCol >= 0 && abs($c - $prevCol) < 2) continue;

            $cell = $row * $n + $c;
            $regionId = (int)($regions[$cell] ?? -1);
            if ($regionId < 0 || $regionId >= $n) continue;
            if ($regUsed & (1 << $regionId)) continue;

            $colUsed |= (1 << $c);
            $regUsed |= (1 << $regionId);
            $search($row + 1, $c);
            $colUsed &= ~(1 << $c);
            $regUsed &= ~(1 << $regionId);

            if ($count >= $limit) return;
        }
    };

    $search(0, -1);
    return $count;
}

/** Prüft eine vollständige Lösung gegen die Star-Battle-Regeln. */
function meowdoku_solution_valid(int $n, array $regions, array $cells): bool
{
    if (count($cells) !== $n) return false;
    $rows = [];
    $cols = [];
    $regs = [];
    foreach ($cells as $cell) {
        if (!is_int($cell) && !ctype_digit((string)$cell)) return false;
        $cell = (int)$cell;
        if ($cell < 0 || $cell >= $n * $n) return false;
        $r = intdiv($cell, $n);
        $c = $cell % $n;
        $id = (int)($regions[$cell] ?? -1);
        if ($id < 0 || $id >= $n) return false;
        if (isset($rows[$r]) || isset($cols[$c]) || isset($regs[$id])) return false;
        $rows[$r] = true;
        $cols[$c] = true;
        $regs[$id] = true;
    }

    foreach ($cells as $i => $a) {
        foreach ($cells as $j => $b) {
            if ($j <= $i) continue;
            $a = (int)$a;
            $b = (int)$b;
            if (abs(intdiv($a, $n) - intdiv($b, $n)) <= 1
                && abs(($a % $n) - ($b % $n)) <= 1) return false;
        }
    }
    return true;
}

/** Seed für ein einzelnes Level aus dem Runden-Seed ableiten. */
function meowdoku_level_seed(int $seed, int $level): int
{
    return ($seed + $level * 0x9E3779B9) & 0xFFFFFFFF;
}

/** Zellindex unter einer der acht Diedergruppen-Symmetrien abbilden. */
function meowdoku_transform_cell(int $cell, int $n, int $transform): int
{
    $r = intdiv($cell, $n);
    $c = $cell % $n;
    switch ($transform % 8) {
        case 1: $nr = $c; $nc = $n - 1 - $r; break;             // 90°
        case 2: $nr = $n - 1 - $r; $nc = $n - 1 - $c; break;     // 180°
        case 3: $nr = $n - 1 - $c; $nc = $r; break;             // 270°
        case 4: $nr = $r; $nc = $n - 1 - $c; break;             // horizontal
        case 5: $nr = $n - 1 - $r; $nc = $c; break;             // vertikal
        case 6: $nr = $c; $nc = $r; break;                       // diagonal
        case 7: $nr = $n - 1 - $c; $nc = $n - 1 - $r; break;     // antidiagonal
        default: $nr = $r; $nc = $c;
    }
    return $nr * $n + $nc;
}

/**
 * Schwere 8×8-Bretter aus vorberechneten, geprüften Grundlayouts. Die
 * Grundform wird symmetrisch gedreht/gespiegelt und die Regions-IDs werden
 * seedabhängig permutiert. Dadurch bleibt jede Lösung eindeutig, während die
 * teure Suche nach einer neuen Partition entfällt.
 *
 * Der Bankinhalt enthält serverseitig auch die Lösung; der Browser erhält nur
 * die Regionen und berechnet die eindeutige Lösung lokal.
 *
 * @return array{n:int,regions:int[],solution:int[]}|null
 */
function meowdoku_generate_hard_from_bank(int $seed): ?array
{
    static $bank = null;
    if ($bank === null) {
        $file = __DIR__ . '/meowdoku-bank-hard.php';
        $loaded = is_file($file) ? require $file : [];
        $bank = is_array($loaded) ? $loaded : [];
    }
    if (!$bank) return null;

    $n = 8;
    $rng = $seed & 0xFFFFFFFF;
    $entry = $bank[(int)floor(rng2048_next($rng) * count($bank))];
    $transform = (int)floor(rng2048_next($rng) * 8);
    $regions = array_fill(0, $n * $n, -1);
    foreach ($entry['regions'] as $cell => $id) {
        $regions[meowdoku_transform_cell((int)$cell, $n, $transform)] = (int)$id;
    }
    $solution = [];
    foreach ($entry['solution'] as $cell) {
        $solution[] = meowdoku_transform_cell((int)$cell, $n, $transform);
    }
    sort($solution);

    // Regions-IDs permutieren; die Zellform bleibt unverändert.
    $permutation = meowdoku_shuffle(range(0, $n - 1), $rng);
    foreach ($regions as $cell => $id) {
        $regions[$cell] = (int)$permutation[$id];
    }

    if (count(array_unique($regions)) !== $n) return null;
    if (meowdoku_count_solutions($n, $regions, 2) !== 1) return null;

    return ['n' => $n, 'regions' => $regions, 'solution' => $solution];
}

/**
 * Alle gültigen Kronenlayouts für ein Brett einmalig aufzählen. Für 8×8 sind
 * das 5.242 Layouts; sie dienen dem schnellen Generator als Konkurrenzliste.
 *
 * @return array<int, int[]>
 */
function meowdoku_all_star_layouts(int $n): array
{
    static $cache = [];
    if (isset($cache[$n])) return $cache[$n];

    $out = [];
    $cols = array_fill(0, $n, -1);
    $used = array_fill(0, $n, false);
    meowdoku_enumerate_star_layouts(0, -1, $n, $cols, $used, $out);
    return $cache[$n] = $out;
}

/** Rekursive Hilfe für meowdoku_all_star_layouts(). */
function meowdoku_enumerate_star_layouts(int $row, int $prev, int $n, array &$cols, array &$used, array &$out): void
{
    if ($row === $n) {
        $cells = [];
        for ($r = 0; $r < $n; $r++) $cells[] = $r * $n + $cols[$r];
        $out[] = $cells;
        return;
    }
    for ($c = 0; $c < $n; $c++) {
        if ($used[$c] || ($prev >= 0 && abs($c - $prev) < 2)) continue;
        $used[$c] = true;
        $cols[$row] = $c;
        meowdoku_enumerate_star_layouts($row + 1, $c, $n, $cols, $used, $out);
        $used[$c] = false;
    }
}

/**
 * Sucht eine eindeutige Regionenpartition mit inkrementeller Blockierung aller
 * konkurrierenden Kronenlayouts. Jede gesetzte Zelle aktualisiert nur die
 * Layouts, die diese Zelle enthalten; dadurch entfällt der teure Solver nach
 * jedem Schritt. Backtracking korrigiert Sackgassen, statt neu zu würfeln.
 */
function meowdoku_fast_search(
    int $n,
    int $total,
    int $cap,
    int $nodeLimit,
    array $byCell,
    int $chosenIndex,
    array &$region,
    array &$sizes,
    array &$remaining,
    array &$mask,
    array &$dead,
    int &$assigned,
    int &$nodes,
    int &$rng
): bool {
    if ($assigned === $total) return min($sizes) >= 2;
    if (++$nodes > $nodeLimit) return false;

    // Nur der Kandidat mit den wenigsten möglichen Regionen wird gebraucht.
    // Direkt suchen statt alle Kandidaten zu sortieren; bei Gleichstand zählt
    // wie bisher die kleinere Zelle.
    $cell = -1;
    $cellIds = [];
    $cellOptions = PHP_INT_MAX;
    $candidateCount = 0;
    for ($candidate = 0; $candidate < $total; $candidate++) {
        if ($region[$candidate] !== -1) continue;
        $seen = [];
        $ids = [];
        foreach (meowdoku_neighbors($candidate, $n) as $nb) {
            $id = $region[$nb];
            if ($id >= 0 && $sizes[$id] < $cap && !isset($seen[$id])) {
                $seen[$id] = true;
                $ids[] = $id;
            }
        }
        if (!$ids) continue;
        $candidateCount++;
        $options = count($ids);
        if ($options < $cellOptions || ($options === $cellOptions && $candidate < $cell)) {
            $cell = $candidate;
            $cellIds = $ids;
            $cellOptions = $options;
        }
    }
    if ($cell < 0) return false;

    // Die frühere Kandidaten-Mischung hat den RNG-Zustand mitbestimmt. Die
    // gleiche Anzahl Züge nachziehen, damit die deterministische Levelfolge
    // unverändert bleibt (die Reihenfolge selbst wird nicht mehr gebraucht).
    for ($i = $candidateCount - 1; $i > 0; $i--) {
        rng2048_next($rng);
    }

    foreach ($cellIds as $id) {
        if ($sizes[$id] >= $cap) continue;
        $undo = [];
        $completes = false;
        foreach ($byCell[$cell] as $li) {
            if ($dead[$li] || $remaining[$li] === 0) continue;
            $undo[] = [$li, $remaining[$li], $mask[$li], $dead[$li]];
            if ($mask[$li] & (1 << $id)) {
                $dead[$li] = true;
                continue;
            }
            $mask[$li] |= 1 << $id;
            $remaining[$li]--;
            if ($remaining[$li] === 0 && $li !== $chosenIndex) $completes = true;
        }
        if ($completes) {
            foreach (array_reverse($undo) as [$li, $rem, $m, $d]) {
                $remaining[$li] = $rem;
                $mask[$li] = $m;
                $dead[$li] = $d;
            }
            continue;
        }

        $region[$cell] = $id;
        $sizes[$id]++;
        $assigned++;
        if (meowdoku_fast_search($n, $total, $cap, $nodeLimit, $byCell, $chosenIndex, $region, $sizes, $remaining, $mask, $dead, $assigned, $nodes, $rng)) {
            return true;
        }
        $assigned--;
        $sizes[$id]--;
        $region[$cell] = -1;
        foreach (array_reverse($undo) as [$li, $rem, $m, $d]) {
            $remaining[$li] = $rem;
            $mask[$li] = $m;
            $dead[$li] = $d;
        }
    }
    return false;
}

/**
 * Echter, schneller 8×8-Generator. Die Bank ist nur noch der Fallback, wenn
 * diese Suche ihr festes, seeddeterministisches Versuchsbudget ausschöpft.
 *
 * @return array{n:int,regions:int[],solution:int[]}|null
 */
function meowdoku_generate_hard_fast(int $seed, int $maxRestarts = 30, int $nodeLimit = 16000): ?array
{
    // Die 5.242 Kronenlayouts ändern sich nie. Zellindex und Layoutliste nur
    // einmal aufbauen statt bei jedem der 200 Level einer Runde erneut.
    static $index = null;
    if ($index === null) {
        $layouts = meowdoku_all_star_layouts(8);
        $byCell = array_fill(0, 64, []);
        $chosenKeys = [];
        foreach ($layouts as $li => $cells) {
            foreach ($cells as $cell) $byCell[$cell][] = $li;
            $chosenKeys[implode(',', $cells)] = $li;
        }
        $index = ['layouts' => $layouts, 'byCell' => $byCell, 'chosenKeys' => $chosenKeys];
    }

    $n = 8;
    $total = 64;
    $cap = 12;
    $layouts = $index['layouts'];
    $byCell = $index['byCell'];
    $chosenKeys = $index['chosenKeys'];

    $rng = $seed & 0xFFFFFFFF;
    for ($restart = 0; $restart < $maxRestarts; $restart++) {
        $stars = meowdoku_star_layout($n, $rng);
        if ($stars === null) continue;
        $chosen = [];
        for ($row = 0; $row < $n; $row++) $chosen[] = $row * $n + $stars[$row];
        $chosenIndex = $chosenKeys[implode(',', $chosen)] ?? null;
        if ($chosenIndex === null) continue;

        $region = array_fill(0, $total, -1);
        $sizes = array_fill(0, $n, 1);
        $remaining = array_fill(0, count($layouts), $n);
        $mask = array_fill(0, count($layouts), 0);
        $dead = array_fill(0, count($layouts), false);
        $assigned = 0;
        foreach ($chosen as $row => $cell) {
            $region[$cell] = $row;
            $assigned++;
            foreach ($byCell[$cell] as $li) {
                if ($dead[$li]) continue;
                if ($mask[$li] & (1 << $row)) {
                    $dead[$li] = true;
                } else {
                    $mask[$li] |= 1 << $row;
                    $remaining[$li]--;
                }
            }
        }

        $nodes = 0;
        if (!meowdoku_fast_search($n, $total, $cap, $nodeLimit, $byCell, $chosenIndex, $region, $sizes, $remaining, $mask, $dead, $assigned, $nodes, $rng)) {
            continue;
        }
        $puzzle = ['n' => $n, 'regions' => $region, 'solution' => $chosen];
        $puzzle = meowdoku_diversify_hard($puzzle, $seed);
        $regionSizes = array_count_values($puzzle['regions']);
        if (min($regionSizes) < 2 || max($regionSizes) > $cap) continue;
        if (meowdoku_count_solutions($n, $puzzle['regions'], 2) !== 1) continue;
        return $puzzle;
    }
    return null;
}

/**
 * Erzeugt aus einer eindeutigen Partition weitere gültige Formen. Die
 * Verschiebungen ändern keine Kronenzelle, halten Regionen zusammenhängend
 * und verwerfen jede Variante, die nicht mehr eindeutig ist.
 *
 * @param array{n:int,regions:int[],solution:int[]} $puzzle
 * @return array{n:int,regions:int[],solution:int[]}
 */
function meowdoku_diversify_hard(array $puzzle, int $seed, int $moves = 8): array
{
    $n = 8;
    $cap = 12;
    $regions = array_values(array_map('intval', $puzzle['regions']));
    $protected = array_fill_keys(array_map('intval', $puzzle['solution']), true);
    $rng = ($seed ^ 0xA5A5A5A5) & 0xFFFFFFFF;

    for ($move = 0; $move < $moves; $move++) {
        $sizes = array_count_values($regions);
        $candidates = [];
        for ($cell = 0; $cell < $n * $n; $cell++) {
            if (isset($protected[$cell])) continue;
            $id = (int)$regions[$cell];
            if (($sizes[$id] ?? 0) <= 2) continue;
            foreach (meowdoku_neighbors($cell, $n) as $nb) {
                $other = (int)$regions[$nb];
                if ($other !== $id && ($sizes[$other] ?? 0) < $cap) {
                    $candidates[] = [$cell, $other];
                }
            }
        }
        if (!$candidates) break;
        $candidates = meowdoku_shuffle($candidates, $rng);
        $moved = false;
        foreach ($candidates as [$cell, $other]) {
            $next = $regions;
            $next[$cell] = $other;
            if (!meowdoku_region_connected($n, $next, $regions[$cell])) continue;
            if (meowdoku_count_solutions($n, $next, 2) !== 1) continue;
            $regions = $next;
            $moved = true;
            break;
        }
        if (!$moved) break;
    }

    return [
        'n' => $n,
        'regions' => $regions,
        'solution' => array_map('intval', $puzzle['solution']),
    ];
}

/**
 * Rätsel erzeugen. Deterministisch für gleichen Seed und gleiche Schwierigkeit.
 * Es wird so lange neu partitioniert, bis die Lösung eindeutig ist.
 *
 * @return array{n:int,regions:int[],solution:int[]}
 */
function meowdoku_generate(string $difficulty, int $seed, bool $useBank = true, int $maxRestarts = 30, int $nodeLimit = 16000): array
{
    $conf = meowdoku_config($difficulty);
    $n = (int)$conf['n'];

    // 8×8 zuerst mit dem echten Generator erzeugen. Nur wenn er sein festes
    // Versuchsbudget ausschöpft oder keine eindeutige Form findet, greift die
    // vorberechnete Bank als schneller Fallback. Keine Wanduhr: derselbe Seed
    // liefert auf schnellen und langsamen Hosts dasselbe Brett.
    if ($n === 8) {
        $fastPuzzle = meowdoku_generate_hard_fast($seed, $maxRestarts, $nodeLimit);
        if ($fastPuzzle !== null) return $fastPuzzle;
        if ($useBank) {
            $bankPuzzle = meowdoku_generate_hard_from_bank($seed);
            if ($bankPuzzle !== null) return $bankPuzzle;
        }
        throw new RuntimeException('Kronendoku: Für diesen Seed ließ sich kein eindeutiges 8×8-Rätsel erzeugen.');
    }

    $rng = $seed & 0xFFFFFFFF;

    for ($layoutTry = 0; $layoutTry < 20; $layoutTry++) {
        $cols = meowdoku_star_layout($n, $rng);
        if ($cols === null) continue;

        $solution = [];
        foreach ($cols as $row => $col) $solution[] = $row * $n + $col;

        $regions = meowdoku_grow_regions($n, $cols, $rng);
        if ($regions === null) continue;
        if (meowdoku_count_solutions($n, $regions, 2) !== 1) continue;
        $regions = meowdoku_compact_regions($n, $regions, $solution, (int)ceil(1.5 * $n));
        if (meowdoku_count_solutions($n, $regions, 2) !== 1) continue;
        // Das Größen Ziel ist Teil der Erzeugung: Sonst wird das nächste
        // Layout probiert, statt einen Riesenblob auszuliefern.
        if (max(array_count_values($regions)) > (int)ceil(1.75 * $n)) continue;

        return [
            'n'        => $n,
            'regions'  => $regions,
            'solution' => $solution,
        ];
    }

    throw new RuntimeException('Kronendoku: Für diesen Seed ließ sich kein eindeutiges Rätsel erzeugen.');
}

/** Seed und Level aus game_sessions.state_json lesen (null = keine Server-Runde). */
function meowdoku_state(?string $stateJson): ?array
{
    if (!$stateJson) return null;
    $decoded = json_decode($stateJson, true);
    if (!is_array($decoded) || !isset($decoded['seed']) || !isset($decoded['levels']) || !is_array($decoded['levels'])) {
        return null;
    }
    return $decoded;
}

/**
 * Aktive Kronendoku-Session zum Token laden (innerhalb der Transaktion des
 * Aufrufers).
 *
 * @return array{ok:bool,status?:int,error?:string,session?:array}
 */
function meowdoku_load_session(PDO $pdo, string $token, int $userId): array
{
    if (!db_table_has_column('game_sessions', 'state_json')) {
        return ['ok' => false, 'status' => 503, 'error' => 'Serverseitige Spielstände fehlen – bitte database/migrate-server-authoritative.sql importieren.'];
    }

    $stmt = $pdo->prepare(
        'SELECT gs.*, g.game_key
           FROM game_sessions gs JOIN games g ON g.id = gs.game_id
          WHERE gs.token = ? FOR UPDATE'
    );
    $stmt->execute([$token]);
    $session = $stmt->fetch();

    if (!$session || (int)$session['user_id'] !== $userId) {
        return ['ok' => false, 'status' => 404, 'error' => 'Spielsitzung nicht gefunden.'];
    }
    if ($session['game_key'] !== 'meowdoku') {
        return ['ok' => false, 'status' => 400, 'error' => 'Diese Spielsitzung gehört nicht zu Kronendoku.'];
    }
    if ($session['status'] !== 'active') {
        return ['ok' => false, 'status' => 409, 'error' => 'Diese Spielsitzung ist bereits abgeschlossen.'];
    }
    return ['ok' => true, 'session' => $session];
}

/** Öffentliche Sicht auf ein Level – ohne Lösung. */
function meowdoku_public_level(array $level, int $levelNo): array
{
    return [
        'level'      => $levelNo,
        'n'          => (int)$level['n'],
        'regions'    => array_values(array_map('intval', $level['regions'])),
        'crowns'     => array_values(array_map('intval', $level['crowns'] ?? [])),
        'marks'      => array_values(array_map('intval', $level['marks'] ?? [])),
        'hearts'     => (int)($level['hearts'] ?? MEOWDOKU_HEARTS),
        'hearts_max' => MEOWDOKU_HEARTS,
        'solved'     => !empty($level['solved']),
        'stars'      => (int)($level['stars'] ?? 0),
        'resets'     => (int)($level['resets'] ?? 0),
        'wrong'      => (int)($level['wrong'] ?? 0),
    ];
}

/** Verletzt eine neue Krone Zeile, Spalte, Region oder Nachbarschaft? */
function meowdoku_conflict(int $n, array $regions, array $crowns, int $cell): bool
{
    $r = intdiv($cell, $n);
    $c = $cell % $n;
    $regionId = (int)($regions[$cell] ?? -1);

    foreach ($crowns as $other) {
        $other = (int)$other;
        if ($other === $cell) continue;
        $or = intdiv($other, $n);
        $oc = $other % $n;

        if ($or === $r || $oc === $c) return true;
        if (abs($or - $r) <= 1 && abs($oc - $c) <= 1) return true;
        if ($regionId >= 0 && (int)($regions[$other] ?? -2) === $regionId) return true;
    }
    return false;
}

/** Sterne für ein gelöstes Rätsel nach verbleibenden Herzen. */
function meowdoku_stars(int $hearts): int
{
    return max(1, min(3, $hearts));
}

/** Nur führend gelöste Rätsel zählen für die Runde. */
function meowdoku_summary(array $state): array
{
    $solved = 0;
    $stars = 0;
    $perfect = false;
    foreach ($state['levels'] as $level) {
        if (empty($level['solved'])) break;
        $solved++;
        $s = max(1, min(3, (int)($level['stars'] ?? 1)));
        $stars += $s;
        if ($s >= 3) $perfect = true;
    }

    $resets = 0;
    foreach ($state['levels'] as $level) {
        $resets += max(0, (int)($level['resets'] ?? 0));
    }
    return [
        'solved'  => $solved,
        'stars'   => $stars,
        'perfect' => $perfect,
        'resets'  => $resets,
    ];
}

/**
 * Plausible gelöste Rätsel anhand der Level-Zeitstempel.
 *
 * `timed` ist false, wenn noch kein gelöstes Level Zeitstempel besitzt (alte
 * Spielstände). Dann verwendet der Aufrufer weiterhin die bisherige
 * Rundendauer-Prüfung. Sobald Zeitstempel vorhanden sind, zählt jedes Rätsel
 * einzeln: zu schnelle Level werden übersprungen, spätere normale Level aber
 * weiterhin belohnt.
 *
 * @return array{timed:bool,solved:int,stars:int,perfect:bool,resets:int,total_solved:int}
 */
function meowdoku_plausible_summary(array $state, int $sessionStartedAt, int $now): array
{
    $summary = meowdoku_summary($state);
    $timed = false;
    $solved = 0;
    $stars = 0;
    $perfect = false;

    foreach ($state['levels'] as $level) {
        if (empty($level['solved'])) break;

        $startedAt = (int)($level['started_at'] ?? 0);
        $solvedAt = (int)($level['solved_at'] ?? 0);
        if ($startedAt > 0 || $solvedAt > 0) $timed = true;

        $measureStart = $startedAt > 0 ? $startedAt : $sessionStartedAt;
        $measureEnd = $solvedAt > 0 ? $solvedAt : $now;
        $seconds = ($measureStart > 0 && $measureEnd >= $measureStart)
            ? $measureEnd - $measureStart
            : 0;
        if ($seconds < MEOWDOKU_MIN_LEVEL_SECONDS) continue;

        $solved++;
        $levelStars = max(1, min(3, (int)($level['stars'] ?? 1)));
        $stars += $levelStars;
        if ($levelStars >= 3) $perfect = true;
    }

    return [
        'timed'        => $timed,
        'solved'       => $solved,
        'stars'        => $stars,
        'perfect'      => $perfect,
        'resets'       => (int)$summary['resets'],
        'total_solved' => (int)$summary['solved'],
    ];
}

/**
 * Belohnung für den aktuellen Rundenstand (ohne Tageslimit).
 *
 * Wird sowohl für die Zwischenwertung nach jedem gelösten Rätsel als auch
 * für die Endwertung verwendet. So verwenden beide exakt dieselbe Formel;
 * die Endwertung zieht nur die bereits gutgeschriebenen Beträge ab.
 *
 * @param array $summary Ergebnis von meowdoku_summary()
 */
function meowdoku_round_points(array $summary): int
{
    $solved = max(0, (int)($summary['solved'] ?? 0));
    $stars  = max(0, (int)($summary['stars'] ?? 0));
    $points = 18 * $solved + 3 * $stars + ($solved >= MEOWDOKU_CLEAR_LEVELS ? 40 : 0);
    return max(0, min(450, $points));
}

/** Aktuelles Rätsel leeren; zählt als Reset und deckelt die Sterne auf 1. */
function meowdoku_reset_level(array &$level): void
{
    $level['hearts'] = MEOWDOKU_HEARTS;
    $level['crowns'] = [];
    $level['marks'] = [];
    $level['resets'] = (int)($level['resets'] ?? 0) + 1;
    // Der Reset beginnt einen neuen Versuch: Die Plausibilitätsprüfung pro
    // Level misst ab jetzt, nicht die Zeit vor dem Reset.
    $level['started_at'] = time();
    $level['solved_at'] = null;
}

/**
 * Einen Zug anwenden. Mutiert $level und liefert Flags für den Client.
 *
 * @param string $target 'mark' | 'crown' | 'empty' | 'reset'
 * @return array{ok:bool,error?:string,wrong?:bool,reset?:bool,solved?:bool,stars?:int,hearts?:int}
 */
function meowdoku_apply_target(array &$level, int $cell, string $target): array
{
    $n = (int)($level['n'] ?? 0);
    if (!in_array($target, ['mark', 'crown', 'empty', 'reset'], true)) {
        return ['ok' => false, 'error' => 'Ungültige Aktion.'];
    }
    if (!empty($level['solved'])) {
        return ['ok' => false, 'error' => 'Dieses Rätsel ist bereits gelöst.'];
    }
    if ($target === 'reset') {
        meowdoku_reset_level($level);
        return ['ok' => true, 'wrong' => false, 'reset' => true, 'solved' => false, 'stars' => 0, 'hearts' => MEOWDOKU_HEARTS];
    }
    if ($n < 4 || $n > 10 || $cell < 0 || $cell >= $n * $n) {
        return ['ok' => false, 'error' => 'Ungültiges Feld.'];
    }

    $crowns = array_values(array_map('intval', $level['crowns'] ?? []));
    $marks  = array_values(array_map('intval', $level['marks'] ?? []));
    $hasCrown = in_array($cell, $crowns, true);
    $hasMark  = in_array($cell, $marks, true);

    $result = ['ok' => true, 'wrong' => false, 'reset' => false, 'solved' => false, 'stars' => 0];

    if ($target === 'empty') {
        $crowns = array_values(array_filter($crowns, fn($x) => $x !== $cell));
        $marks  = array_values(array_filter($marks, fn($x) => $x !== $cell));
    } elseif ($target === 'mark') {
        $crowns = array_values(array_filter($crowns, fn($x) => $x !== $cell));
        if (!$hasMark) $marks[] = $cell;
    } else { // crown
        if (!$hasCrown) {
            $marks = array_values(array_filter($marks, fn($x) => $x !== $cell));
            if (meowdoku_conflict($n, array_values(array_map('intval', $level['regions'])), $crowns, $cell)) {
                $level['hearts'] = max(0, (int)($level['hearts'] ?? MEOWDOKU_HEARTS) - 1);
                $level['wrong'] = (int)($level['wrong'] ?? 0) + 1;
                $result['wrong'] = true;

                if ($level['hearts'] <= 0) {
                    // Derselbe Reset-Pfad wie beim manuellen Neustart: Auch der
                    // automatische Reset beginnt einen neuen Versuch und setzt
                    // die Zeitmessung zurück.
                    meowdoku_reset_level($level);
                    $crowns = [];
                    $marks = [];
                    $result['reset'] = true;
                }
            } else {
                $crowns[] = $cell;
                $solution = array_map('intval', $level['solution'] ?? []);
                sort($crowns);
                sort($solution);
                if (count($crowns) === $n && $crowns === $solution) {
                    $level['solved'] = true;
                    // Ein Reset (auch der automatische bei 0 Herzen) deckelt
                    // die Sterne auf 1 – sonst wäre Neustarten gratis.
                    $level['stars'] = ((int)($level['resets'] ?? 0) > 0)
                        ? 1
                        : meowdoku_stars((int)($level['hearts'] ?? MEOWDOKU_HEARTS));
                    $result['solved'] = true;
                    $result['stars'] = (int)$level['stars'];
                }
            }
        }
    }

    sort($crowns);
    sort($marks);
    $level['crowns'] = array_values(array_unique($crowns));
    $level['marks'] = array_values(array_unique($marks));
    $result['hearts'] = (int)($level['hearts'] ?? MEOWDOKU_HEARTS);
    return $result;
}
