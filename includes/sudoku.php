<?php
/**
 * Sudoku – serverseitige Rätsel- und Prüflogik.
 * ============================================================================
 * Der Server erzeugt das Rätsel selbst (Seed + eindeutige Lösung) und legt es
 * in game_sessions.state_json ab. Der Client bekommt nur die Vorgaben; beim
 * Abschluss wird das eingereichte Gitter gegen die Vorgaben und die Sudoku-
 * Regeln geprüft. Punkte und Zeit kommen aus der Session, nicht vom Client.
 *
 * Zustand (state_json):
 *   puzzle   int[81]  Vorgaben (0 = leer)
 *   solution int[81]  vollständige Lösung (bleibt serverseitig)
 *   givens   int      Anzahl der Vorgaben
 */

require_once __DIR__ . '/game2048.php'; // mulberry32 (rng2048_next)

const SUDOKU_TARGETS = ['easy' => 38, 'medium' => 32, 'hard' => 28, 'boss' => 24];
const SUDOKU_MIN_GIVENS = 22;

/** Mögliche Ziffern für eine Zelle (Zeile/Spalte/Block). */
function sudoku_candidates(array $board, int $idx): array
{
    $r = intdiv($idx, 9);
    $c = $idx % 9;
    $used = [];

    for ($i = 0; $i < 9; $i++) {
        $used[$board[$r * 9 + $i]] = true;
        $used[$board[$i * 9 + $c]] = true;
    }
    $br = intdiv($r, 3) * 3;
    $bc = intdiv($c, 3) * 3;
    for ($i = 0; $i < 3; $i++) {
        for ($j = 0; $j < 3; $j++) {
            $used[$board[($br + $i) * 9 + $bc + $j]] = true;
        }
    }

    $out = [];
    for ($d = 1; $d <= 9; $d++) {
        if (!isset($used[$d])) $out[] = $d;
    }
    return $out;
}

/** Gitter per Backtracking füllen (Kandidaten mit dem Seed gemischt). */
function sudoku_fill(array &$board, int &$rng): bool
{
    $idx = array_search(0, $board, true);
    if ($idx === false) return true;

    $cands = sudoku_candidates($board, $idx);
    for ($i = count($cands) - 1; $i > 0; $i--) {
        $j = (int)floor(rng2048_next($rng) * ($i + 1));
        [$cands[$i], $cands[$j]] = [$cands[$j], $cands[$i]];
    }

    foreach ($cands as $d) {
        $board[$idx] = $d;
        if (sudoku_fill($board, $rng)) return true;
        $board[$idx] = 0;
    }
    return false;
}

/** Lösungen zählen (Abbruch bei $limit) – für die Eindeutigkeitsprüfung. */
function sudoku_count(array $board, int $limit): int
{
    $idx = array_search(0, $board, true);
    if ($idx === false) return 1;

    $count = 0;
    foreach (sudoku_candidates($board, $idx) as $d) {
        $board[$idx] = $d;
        $count += sudoku_count($board, $limit - $count);
        if ($count >= $limit) return $count;
    }
    return $count;
}

/**
 * Rätsel mit eindeutiger Lösung erzeugen.
 * @return array{puzzle:int[],solution:int[],givens:int,seed:int}
 */
function sudoku_generate(string $difficulty, ?int $seed = null): array
{
    $rng = $seed ?? random_int(1, 4294967295);
    $target = max(SUDOKU_TARGETS[$difficulty] ?? 32, SUDOKU_MIN_GIVENS);

    $solution = array_fill(0, 81, 0);
    sudoku_fill($solution, $rng);

    $puzzle = $solution;
    $positions = range(0, 80);
    for ($i = 80; $i > 0; $i--) {
        $j = (int)floor(rng2048_next($rng) * ($i + 1));
        [$positions[$i], $positions[$j]] = [$positions[$j], $positions[$i]];
    }

    $givens = 81;
    foreach ($positions as $pos) {
        if ($givens <= $target) break;
        $backup = $puzzle[$pos];
        $puzzle[$pos] = 0;
        if (sudoku_count($puzzle, 2) !== 1) {
            $puzzle[$pos] = $backup;
        } else {
            $givens--;
        }
    }

    return ['puzzle' => $puzzle, 'solution' => $solution, 'givens' => $givens, 'seed' => $rng];
}

/**
 * Ist $grid eine gültige, vollständige Lösung des Rätsels?
 * Geprüft werden Vorgaben, Wertebereich und alle Reihen/Spalten/Blöcke.
 */
function sudoku_grid_is_valid(array $grid, array $puzzle): bool
{
    if (count($grid) !== 81 || count($puzzle) !== 81) return false;

    for ($i = 0; $i < 81; $i++) {
        $v = $grid[$i];
        if (!is_int($v) || $v < 1 || $v > 9) return false;
        if ((int)$puzzle[$i] !== 0 && (int)$puzzle[$i] !== $v) return false;
    }

    // Reihen und Spalten
    for ($k = 0; $k < 9; $k++) {
        $row = [];
        $col = [];
        for ($i = 0; $i < 9; $i++) {
            $row[$grid[$k * 9 + $i]] = true;
            $col[$grid[$i * 9 + $k]] = true;
        }
        if (count($row) !== 9 || count($col) !== 9) return false;
    }

    // 3×3-Blöcke
    for ($br = 0; $br < 3; $br++) {
        for ($bc = 0; $bc < 3; $bc++) {
            $box = [];
            for ($i = 0; $i < 3; $i++) {
                for ($j = 0; $j < 3; $j++) {
                    $box[$grid[($br * 3 + $i) * 9 + $bc * 3 + $j]] = true;
                }
            }
            if (count($box) !== 9) return false;
        }
    }

    return true;
}
