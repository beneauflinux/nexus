<?php
/**
 * Gleiswerk – Offline-Generator, Solver und Lösungsprüfung.
 *
 * Wird nur vom Bank-Builder und den Prüfskripten geladen, nicht im Betrieb.
 */

/** Deterministischer 32-Bit-Zufall (mulberry32, wie im Projekt üblich). */
function connect_tracks_rng_next(int &$state): float
{
    $state = ($state + 0x6D2B79F5) & 0xFFFFFFFF;
    $t = $state;
    $t = (($t ^ ($t >> 15)) * (1 | $t)) & 0xFFFFFFFF;
    $t = ($t + ((($t ^ ($t >> 7)) * (61 | $t)) & 0xFFFFFFFF)) & 0xFFFFFFFF;
    return (($t ^ ($t >> 14)) & 0xFFFFFFFF) / 4294967296.0;
}

/** Zufällige Ganzzahl 0..$max-1. */
function connect_tracks_rand_int(int &$state, int $max): int
{
    if ($max <= 1) return 0;
    return (int)floor(connect_tracks_rng_next($state) * $max);
}

/** Array deterministisch mischen. */
function connect_tracks_shuffle(array $items, int &$state): array
{
    for ($i = count($items) - 1; $i > 0; $i--) {
        $j = connect_tracks_rand_int($state, $i + 1);
        $tmp = $items[$i];
        $items[$i] = $items[$j];
        $items[$j] = $tmp;
    }
    return $items;
}


/**
 * Lösung eines Bankrätsels prüfen: ein einzelner Weg A→B, alle Öffnungen
 * verbunden, Zahlen und Vorgaben stimmen.
 */
function connect_tracks_validate_solution(array $puzzle): bool
{
    $n = (int)($puzzle['size'] ?? 0);
    $a = (int)($puzzle['a'] ?? -1);
    $b = (int)($puzzle['b'] ?? -1);
    $solution = $puzzle['solution'] ?? [];
    $givens = $puzzle['givens'] ?? [];
    if ($n < 4 || $n > 12 || $a < 0 || $b < 0 || $a === $b) return false;
    if (!isset($solution[$a], $solution[$b])) return false;
    if (!connect_tracks_is_border($a, $n) || !connect_tracks_is_border($b, $n)) return false;
    if (connect_tracks_is_corner($a, $n) || connect_tracks_is_corner($b, $n)) return false;

    $rows = array_fill(0, $n, 0);
    $cols = array_fill(0, $n, 0);
    foreach ($solution as $cell => $mask) {
        $cell = (int)$cell;
        $mask = (int)$mask;
        if ($cell < 0 || $cell >= $n * $n) return false;
        if (connect_tracks_popcount($mask) !== 2) return false;
        $rows[intdiv($cell, $n)]++;
        $cols[$cell % $n]++;
    }
    foreach ($solution as $cell => $mask) {
        $cell = (int)$cell;
        $mask = (int)$mask;
        $outside = connect_tracks_outside_bit($cell, $n);
        $isEndpoint = $cell === $a || $cell === $b;
        if ($isEndpoint) {
            if ($outside === 0 || ($mask & $outside) === 0) return false;
        } elseif (($mask & $outside) !== 0) {
            return false;
        }
        $innerOpenings = 0;
        foreach (connect_tracks_dirs() as $bit => $dir) {
            if (!($mask & $bit)) continue;
            if ($outside & $bit) {
                if (!$isEndpoint) return false;
                continue;
            }
            $innerOpenings++;
            $nb = connect_tracks_neighbor($cell, $bit, $n);
            if ($nb < 0 || !isset($solution[$nb])) return false;
            if (!((int)$solution[$nb] & connect_tracks_opposite($bit))) return false;
        }
        if ($isEndpoint) {
            if ($innerOpenings !== 1) return false;
        } elseif ($innerOpenings !== 2) {
            return false;
        }
    }
    // Wenigstens eine Randöffnung je Endpunkt (keine zwei in Ecken).
    foreach ([$a, $b] as $endpoint) {
        $outside = connect_tracks_outside_bit($endpoint, $n);
        if (connect_tracks_popcount($outside) !== 1) return false;
    }
    // Zusammenhang: von A aus alle Gleisfelder erreichen.
    $seen = [$a => true];
    $queue = [$a];
    while ($queue) {
        $cell = array_pop($queue);
        $mask = (int)$solution[$cell];
        foreach (connect_tracks_dirs() as $bit => $_) {
            if (!($mask & $bit)) continue;
            $nb = connect_tracks_neighbor($cell, $bit, $n);
            if ($nb >= 0 && isset($solution[$nb]) && !isset($seen[$nb])) {
                $seen[$nb] = true;
                $queue[] = $nb;
            }
        }
    }
    if (count($seen) !== count($solution)) return false;

    // Vorgaben müssen exakt zur Lösung passen und dürfen nur Track sein.
    foreach ($givens as $cell => $mask) {
        $cell = (int)$cell;
        if (!isset($solution[$cell]) || (int)$solution[$cell] !== (int)$mask) return false;
    }
    // Zahlen.
    if (array_values(array_map('intval', $puzzle['rows'] ?? [])) !== $rows) return false;
    if (array_values(array_map('intval', $puzzle['cols'] ?? [])) !== $cols) return false;
    return true;
}

/**
 * Pfadweiser Solver: zählt gültige Wege A→B (bis $limit). Ein Weg ist die
 * vollständige Lösung; Eindeutigkeit = genau ein Weg.
 *
 * @return array{count:int,aborted:bool,solutions:array}
 */
function connect_tracks_solve(array $puzzle, int $limit = 2, int $nodeLimit = 400000): array
{
    $n = (int)($puzzle['size'] ?? 0);
    $a = (int)($puzzle['a'] ?? -1);
    $b = (int)($puzzle['b'] ?? -1);
    $givens = $puzzle['givens'] ?? [];
    $rowsTarget = array_values(array_map('intval', $puzzle['rows'] ?? []));
    $colsTarget = array_values(array_map('intval', $puzzle['cols'] ?? []));
    if ($n < 4 || $n > 12 || !isset($givens[$a], $givens[$b])) {
        return ['count' => 0, 'aborted' => false, 'solutions' => []];
    }
    $aMask = (int)$givens[$a];
    $bMask = (int)$givens[$b];
    $aOutside = connect_tracks_outside_bit($a, $n);
    $bOutside = connect_tracks_outside_bit($b, $n);
    $aIn = $aMask & ~$aOutside;
    $bIn = $bMask & ~$bOutside;
    if (connect_tracks_popcount($aIn) !== 1 || connect_tracks_popcount($bIn) !== 1) {
        return ['count' => 0, 'aborted' => false, 'solutions' => []];
    }
    $first = connect_tracks_neighbor($a, $aIn, $n);
    if ($first < 0 || $first === $b) {
        return ['count' => 0, 'aborted' => false, 'solutions' => []];
    }
    $rowCounts = array_fill(0, $n, 0);
    $colCounts = array_fill(0, $n, 0);
    $rowCounts[intdiv($a, $n)] = 1;
    $colCounts[$a % $n] = 1;

    $ctx = [
        'n' => $n, 'a' => $a, 'b' => $b, 'givens' => $givens,
        'rows' => $rowsTarget, 'cols' => $colsTarget,
        'rowCounts' => $rowCounts, 'colCounts' => $colCounts,
        'visited' => [$a => true], 'masks' => [$a => $aMask],
        'solutions' => [], 'limit' => max(1, $limit),
        'nodeLimit' => max(1000, $nodeLimit), 'nodes' => 0,
        'aborted' => false, 'stop' => false,
    ];

    connect_tracks_solver_dfs($ctx, $first, $aIn);

    return [
        'count' => count($ctx['solutions']),
        'aborted' => (bool)$ctx['aborted'],
        'solutions' => array_values($ctx['solutions']),
    ];
}

/** Rekursiver Teil des Solvers. */
function connect_tracks_solver_dfs(array &$ctx, int $cell, int $inDir): void
{
    if ($ctx['stop'] || $ctx['aborted']) return;
    if (++$ctx['nodes'] > $ctx['nodeLimit']) {
        $ctx['aborted'] = true;
        return;
    }
    $n = $ctx['n'];
    if ($cell === $ctx['a'] || !empty($ctx['visited'][$cell])) return;
    $r = intdiv($cell, $n);
    $c = $cell % $n;
    $ctx['rowCounts'][$r]++;
    $ctx['colCounts'][$c]++;
    if ($ctx['rowCounts'][$r] > $ctx['rows'][$r] || $ctx['colCounts'][$c] > $ctx['cols'][$c]) {
        $ctx['rowCounts'][$r]--;
        $ctx['colCounts'][$c]--;
        return;
    }
    $ctx['visited'][$cell] = true;
    $back = connect_tracks_opposite($inDir);
    $prev = connect_tracks_neighbor($cell, $back, $n);

    $tryMask = function (int $mask, int $outDir) use (&$ctx, $cell, $prev, $n): void {
        // Jede Öffnung außer der Verbindung zum Vorgänger darf nicht auf ein
        // bereits besuchtes Feld zeigen (sonst Brücke, Schleife oder loses Ende).
        foreach (connect_tracks_dirs() as $bit => $_) {
            $nb = connect_tracks_neighbor($cell, $bit, $n);
            if ($nb < 0 || $nb === $prev || empty($ctx['visited'][$nb])) continue;
            if (($mask & $bit) || ((int)$ctx['masks'][$nb] & connect_tracks_opposite($bit))) {
                return;
            }
        }
        $ctx['masks'][$cell] = $mask;
        if ($cell === $ctx['b']) {
            $solution = connect_tracks_solver_finish($ctx, $mask);
            if ($solution !== null) {
                $ctx['solutions'][] = $solution;
                if (count($ctx['solutions']) >= $ctx['limit']) $ctx['stop'] = true;
            }
            unset($ctx['masks'][$cell]);
            return;
        }
        $next = connect_tracks_neighbor($cell, $outDir, $n);
        if ($next < 0 || $next === $ctx['a'] || !empty($ctx['visited'][$next])) {
            unset($ctx['masks'][$cell]);
            return;
        }
        // Ist das nächste Feld vorgegeben, muss es die Rücköffnung haben.
        if (isset($ctx['givens'][$next])
            && !((int)$ctx['givens'][$next] & connect_tracks_opposite($outDir))) {
            unset($ctx['masks'][$cell]);
            return;
        }
        connect_tracks_solver_dfs($ctx, $next, $outDir);
        unset($ctx['masks'][$cell]);
    };

    if ($cell === $ctx['b']) {
        $mask = (int)($ctx['givens'][$ctx['b']] ?? 0);
        if ($mask && ($mask & $back)) {
            $tryMask($mask, $back);
        }
    } elseif (isset($ctx['givens'][$cell])) {
        $mask = (int)$ctx['givens'][$cell];
        if ($mask & $back) {
            $other = $mask & ~$back;
            if (connect_tracks_popcount($other) === 1) {
                $tryMask($mask, $other);
            }
        }
    } else {
        foreach (connect_tracks_dirs() as $outBit => $_) {
            if ($outBit === $back) continue;
            $tryMask($back | $outBit, $outBit);
        }
    }

    unset($ctx['visited'][$cell]);
    $ctx['rowCounts'][$r]--;
    $ctx['colCounts'][$c]--;
}

/** Prüft einen vollständigen Pfad und liefert die Lösung oder null. */
function connect_tracks_solver_finish(array &$ctx, int $bMask): ?array
{
    $n = $ctx['n'];
    $b = $ctx['b'];
    if ($ctx['rowCounts'] !== $ctx['rows'] || $ctx['colCounts'] !== $ctx['cols']) return null;
    // Alle Vorgaben müssen auf dem Weg liegen.
    foreach ($ctx['givens'] as $givenCell => $_) {
        if (empty($ctx['visited'][(int)$givenCell])) return null;
    }
    $sol = $ctx['masks'];
    $sol[$b] = $bMask;
    ksort($sol);
    return $sol;
}

/**
 * Zufälligen induzierten Pfad A→B erzeugen. Induziert heißt: keine zwei
 * nicht aufeinanderfolgenden Gleisfelder sind benachbart. Dadurch können
 * keine ungewollten Verbindungen zwischen parallelen Gleisen entstehen.
 *
 * @return array{path:int[],a:int,b:int,masks:array,rows:array,cols:array}|null
 */
function connect_tracks_generate_path(int $n, int $seed, int $nodeLimit = 400000): ?array
{
    $state = $seed & 0xFFFFFFFF;
    $borders = [];
    for ($cell = 0; $cell < $n * $n; $cell++) {
        if (connect_tracks_is_border($cell, $n) && !connect_tracks_is_corner($cell, $n)) {
            $borders[] = $cell;
        }
    }
    if (!$borders) return null;

    for ($attempt = 0; $attempt < 24; $attempt++) {
        $a = $borders[connect_tracks_rand_int($state, count($borders))];
        $outside = connect_tracks_outside_bit($a, $n);
        $internalChoices = [];
        foreach (connect_tracks_dirs() as $bit => $_) {
            if (!($outside & $bit)) $internalChoices[] = $bit;
        }
        if (!$internalChoices) continue;
        $aIn = $internalChoices[connect_tracks_rand_int($state, count($internalChoices))];
        $first = connect_tracks_neighbor($a, $aIn, $n);
        if ($first < 0) continue;

        $minLen = max(6, 2 * $n);
        $factor = $n <= 6
            ? 0.35 + connect_tracks_rng_next($state) * 0.25
            : 0.25 + connect_tracks_rng_next($state) * 0.15;
        $targetLen = max($minLen, (int)round($n * $n * $factor));
        $maxLen = min($n * $n, $targetLen + max(4, (int)round($n * 0.75)));

        $path = [$a, $first];
        $visited = [$a => true, $first => true];
        $nodes = 0;
        $found = connect_tracks_path_extend($n, $path, $visited, $first, $aIn, $state, $targetLen, $maxLen, $nodes, $nodeLimit);
        if ($found === null) continue;

        $path = $found;
        $masks = [];
        $rows = array_fill(0, $n, 0);
        $cols = array_fill(0, $n, 0);
        $masks[$a] = $outside | $aIn;
        $rows[intdiv($a, $n)]++;
        $cols[$a % $n]++;
        for ($i = 1; $i < count($path); $i++) {
            $cell = $path[$i];
            $in = connect_tracks_bit_between($path[$i - 1], $cell, $n);
            $back = connect_tracks_opposite($in);
            if ($i === count($path) - 1) {
                $out = connect_tracks_outside_bit($cell, $n);
                if ($out === 0) continue 2;
                $mask = $back | $out;
                if (connect_tracks_popcount($mask) !== 2) continue 2;
            } else {
                $out = connect_tracks_bit_between($cell, $path[$i + 1], $n);
                if (!$out || $out === $back) continue 2;
                $mask = $back | $out;
            }
            $masks[$cell] = $mask;
            $rows[intdiv($cell, $n)]++;
            $cols[$cell % $n]++;
        }
        if (count($masks) < $minLen) continue;
        if (in_array(0, $rows, true) || in_array(0, $cols, true)) continue;
        return [
            'path' => $path, 'a' => $a, 'b' => $path[count($path) - 1],
            'masks' => $masks, 'rows' => $rows, 'cols' => $cols,
        ];
    }
    return null;
}

/** Rekursive Verlängerung des induzierten Pfads. */
function connect_tracks_path_extend(
    int $n, array $path, array $visited, int $current, int $inDir,
    int &$state, int $targetLen, int $maxLen, int &$nodes, int $nodeLimit
): ?array {
    if (++$nodes > $nodeLimit) return null;
    $len = count($path);
    if ($len >= $targetLen && connect_tracks_is_border($current, $n) && !connect_tracks_is_corner($current, $n)) {
        return $path;
    }
    if ($len >= $maxLen) return null;

    $dirs = [];
    foreach (connect_tracks_dirs() as $bit => $_) {
        if ($bit === connect_tracks_opposite($inDir)) continue;
        $nb = connect_tracks_neighbor($current, $bit, $n);
        if ($nb < 0 || isset($visited[$nb])) continue;
        // Induziert: der nächste Schritt darf an kein bereits besuchtes Feld
        // außer dem aktuellen angrenzen.
        $touches = false;
        foreach (connect_tracks_dirs() as $d => $_) {
            $nn = connect_tracks_neighbor($nb, $d, $n);
            if ($nn >= 0 && $nn !== $current && isset($visited[$nn])) {
                $touches = true;
                break;
            }
        }
        if ($touches) continue;
        $dirs[] = $bit;
    }
    $dirs = connect_tracks_shuffle($dirs, $state);
    foreach ($dirs as $bit) {
        $nb = connect_tracks_neighbor($current, $bit, $n);
        if ($nb < 0) continue;
        $path[] = $nb;
        $visited[$nb] = true;
        $found = connect_tracks_path_extend($n, $path, $visited, $nb, $bit, $state, $targetLen, $maxLen, $nodes, $nodeLimit);
        if ($found !== null) return $found;
        array_pop($path);
        unset($visited[$nb]);
    }
    return null;
}

/**
 * Aus einem erzeugten Pfad ein Rätsel mit möglichst wenigen Givens bauen.
 * Es werden so lange Vorgaben ergänzt, bis der Solver nur noch eine Lösung
 * findet. null, wenn das Budget überschritten wird.
 */
function connect_tracks_make_puzzle(int $n, int $seed, int $nodeLimit = 400000): ?array
{
    $generated = connect_tracks_generate_path($n, $seed, $nodeLimit);
    if ($generated === null) return null;

    $solution = $generated['masks'];
    ksort($solution);
    $puzzle = [
        'size' => $n,
        'a' => $generated['a'],
        'b' => $generated['b'],
        'rows' => array_values($generated['rows']),
        'cols' => array_values($generated['cols']),
        'givens' => [
            $generated['a'] => $solution[$generated['a']],
            $generated['b'] => $solution[$generated['b']],
        ],
        'solution' => $solution,
    ];
    if (!connect_tracks_validate_solution($puzzle)) return null;

    $maxGivens = max(4, (int)floor(count($solution) * 0.7));
    $batch = max(2, (int)ceil(count($solution) * 0.08));
    $state = ($seed ^ 0x5F3759DF) & 0xFFFFFFFF;
    while (true) {
        $res = connect_tracks_solve($puzzle, 2, $nodeLimit);
        if ($res['count'] === 0 && !$res['aborted']) return null;
        if ($res['count'] === 1 && !$res['aborted']) break;
        if (count($puzzle['givens']) >= $maxGivens) return null;

        $add = 1;
        $pick = null;
        if (!$res['aborted']) {
            $alt = $res['solutions'][1] ?? null;
            if (is_array($alt)) {
                foreach ($solution as $cell => $mask) {
                    $other = (int)($alt[$cell] ?? 0);
                    if ($other !== (int)$mask) { $pick = (int)$cell; break; }
                }
            }
            if ($pick === null) return null;
        } else {
            // Ein abgebrochener Beweis sagt nichts über Eindeutigkeit. Mehrere
            // Vorgaben auf einmal verkleinern den Suchraum schnell genug.
            $add = $batch;
        }

        if ($pick !== null) {
            $puzzle['givens'][$pick] = $solution[$pick];
        } else {
            $candidates = [];
            foreach ($solution as $cell => $mask) {
                if (!isset($puzzle['givens'][$cell])) $candidates[] = (int)$cell;
            }
            if (!$candidates) return null;
            $candidates = connect_tracks_shuffle($candidates, $state);
            $add = min($add, count($candidates));
            for ($i = 0; $i < $add; $i++) {
                $cell = (int)$candidates[$i];
                $puzzle['givens'][$cell] = $solution[$cell];
            }
        }
    }

    ksort($puzzle['givens']);
    $puzzle['given_count'] = count($puzzle['givens']);
    return $puzzle;
}
