<?php
/**
 * Block Blast – serverseitige Spiellogik.
 * ============================================================================
 * Der Server führt Brett, Tray, Punkte, Combos und Reihen selbst. Der Client
 * sendet nur Platzierungen (Slot + Zielkoordinaten); alles Wertrelevante
 * (Score, Reihen, beste Räumung, Spielende) entsteht hier.
 *
 * Der Zustand liegt als JSON in game_sessions.state_json:
 *   board      array<int,int|null> 64 Felder (Farbe 0..7 oder null)
 *   tray       array<int,array{shape:int,color:int,used:bool}> 3 Blöcke
 *   score      int
 *   lines      int   geräumte Reihen/Spalten gesamt
 *   streak     int   aufeinanderfolgende Räumungen (Combo)
 *   max_clear  int   meiste Reihen in einer Räumung
 *   pieces     int   gesetzte Blöcke
 *   rng        int   mulberry32-Zustand für die Tray-Erzeugung
 *   status     'active'|'finished'
 *   game_over  bool
 *   last_gain  int   Punkte des letzten Zuges (für die Anzeige)
 *   cleared    int[] zuletzt geräumte Felder (für die Animation)
 */

require_once __DIR__ . '/game2048.php'; // mulberry32 (rng2048_next) wiederverwenden

const BB_N = 8;
const BB_COLORS = 8;

/** Alle Formen mit Gewicht (identisch zu games/block-blast/game.js). */
function bb_shapes(): array
{
    static $shapes = null;
    if ($shapes !== null) return $shapes;

    $raw = [
        [[[0, 0]], 2],
        [[[0, 0], [0, 1]], 6],
        [[[0, 0], [1, 0]], 6],
        [[[0, 0], [0, 1], [0, 2]], 6],
        [[[0, 0], [1, 0], [2, 0]], 6],
        [[[0, 0], [0, 1], [0, 2], [0, 3]], 4],
        [[[0, 0], [1, 0], [2, 0], [3, 0]], 4],
        [[[0, 0], [0, 1], [0, 2], [0, 3], [0, 4]], 2],
        [[[0, 0], [0, 1], [1, 0], [1, 1]], 6],
        // Das kleine L (Pferdesprung) bekommt Gewicht 5, damit es nach den neuen
        // Formen mindestens so oft wie vorher (12/70) kommt.
        [[[0, 0], [0, 1], [1, 0]], 5],
        [[[0, 0], [0, 1], [1, 1]], 5],
        [[[0, 1], [1, 0], [1, 1]], 5],
        [[[0, 0], [1, 0], [1, 1]], 5],
        [[[0, 0], [0, 1], [1, 1], [1, 2]], 3],
        [[[0, 1], [0, 2], [1, 0], [1, 1]], 3],
        [[[0, 0], [0, 1], [0, 2], [1, 1]], 3],
        [[[0, 0], [1, 0], [2, 0], [2, 1], [2, 2]], 2],
        [[[0, 0], [0, 1], [0, 2], [1, 0], [1, 1]], 2],
        [[[0, 0], [0, 1], [0, 2], [1, 0], [1, 1], [1, 2]], 1],
        [[[0, 0], [0, 1], [0, 2], [1, 0], [1, 1], [1, 2], [2, 0], [2, 1], [2, 2]], 1],
        [[[0, 0], [0, 1], [1, 0], [1, 1], [2, 0], [2, 1]], 1],
        // Das L (vier Steine, drei in einer Reihe) und das gespiegelte J in allen
        // vier Drehungen. Das kleine Drei-Steine-L (Pferdesprung) steht oben.
        [[[0, 0], [1, 0], [2, 0], [2, 1]], 3],
        [[[0, 0], [0, 1], [0, 2], [1, 0]], 3],
        [[[0, 0], [0, 1], [1, 1], [2, 1]], 3],
        [[[0, 2], [1, 0], [1, 1], [1, 2]], 3],
        [[[0, 1], [1, 1], [2, 0], [2, 1]], 3],
        [[[0, 0], [1, 0], [1, 1], [1, 2]], 3],
        [[[0, 0], [0, 1], [1, 0], [2, 0]], 3],
        [[[0, 0], [0, 1], [0, 2], [1, 2]], 3],
        // Die große Ecke (V) in den übrigen drei Drehungen.
        [[[0, 0], [0, 1], [0, 2], [1, 0], [2, 0]], 2],
        [[[0, 0], [0, 1], [0, 2], [1, 2], [2, 2]], 2],
        [[[0, 2], [1, 2], [2, 0], [2, 1], [2, 2]], 2],
    ];

    $shapes = [];
    foreach ($raw as [$cells, $weight]) {
        $shapes[] = ['c' => $cells, 'w' => $weight];
    }
    return $shapes;
}

/** Zufälliger Formindex, gewichtet wie im Client. */
function bb_random_shape(int &$rng): int
{
    $shapes = bb_shapes();
    $total = 0;
    foreach ($shapes as $s) $total += $s['w'];

    $v = rng2048_next($rng) * $total;
    foreach ($shapes as $i => $s) {
        $v -= $s['w'];
        if ($v <= 0) return $i;
    }
    return 0;
}

/** Neuer Block (Form + Farbe). */
function bb_make_piece(int &$rng, ?int $shape = null): array
{
    return [
        'shape' => $shape ?? bb_random_shape($rng),
        'color' => (int)floor(rng2048_next($rng) * BB_COLORS),
        'used'  => false,
    ];
}

/** Passt die Form an (r0,c0) aufs Brett? */
function bb_can_place(array $board, array $cells, int $r0, int $c0): bool
{
    foreach ($cells as [$dr, $dc]) {
        $r = $r0 + $dr;
        $c = $c0 + $dc;
        if ($r < 0 || $c < 0 || $r >= BB_N || $c >= BB_N) return false;
        if ($board[$r * BB_N + $c] !== null) return false;
    }
    return true;
}

/** Alle Positionen, an denen die Form passt. */
function bb_placements(array $board, int $shapeIdx): array
{
    $cells = bb_shapes()[$shapeIdx]['c'];
    $out = [];
    for ($r = 0; $r < BB_N; $r++) {
        for ($c = 0; $c < BB_N; $c++) {
            if (bb_can_place($board, $cells, $r, $c)) $out[] = [$r, $c];
        }
    }
    return $out;
}

/** Form setzen und volle Reihen/Spalten räumen (auf einer Kopie). */
function bb_simulate(array $board, array $cells, int $r0, int $c0): array
{
    foreach ($cells as [$dr, $dc]) {
        $board[($r0 + $dr) * BB_N + ($c0 + $dc)] = 1;
    }
    [$rows, $cols] = bb_full_lines($board);
    foreach ($rows as $r) {
        for ($c = 0; $c < BB_N; $c++) $board[$r * BB_N + $c] = null;
    }
    foreach ($cols as $c) {
        for ($r = 0; $r < BB_N; $r++) $board[$r * BB_N + $c] = null;
    }
    return $board;
}

/** Volle Reihen und Spalten. */
function bb_full_lines(array $board): array
{
    $rows = [];
    $cols = [];

    for ($r = 0; $r < BB_N; $r++) {
        $full = true;
        for ($c = 0; $c < BB_N; $c++) {
            if ($board[$r * BB_N + $c] === null) { $full = false; break; }
        }
        if ($full) $rows[] = $r;
    }
    for ($c = 0; $c < BB_N; $c++) {
        $full = true;
        for ($r = 0; $r < BB_N; $r++) {
            if ($board[$r * BB_N + $c] === null) { $full = false; break; }
        }
        if ($full) $cols[] = $c;
    }
    return [$rows, $cols];
}

/**
 * Fairness: Gibt es eine Reihenfolge, in der alle drei Blöcke nacheinander
 * gelegt werden können (Räumungen eingerechnet)? Zufällige Zeugen-Suche wie
 * im Client – der erste gefundene Ablauf beweist die Lösbarkeit.
 */
function bb_tray_solvable(array $board, array $shapes, int &$rng): bool
{
    $trials = 40;

    for ($trial = 0; $trial < $trials; $trial++) {
        $work = $board;
        $remaining = [0, 1, 2];
        $ok = true;

        while ($remaining) {
            $bestPos = -1;
            $bestOptions = null;

            foreach ($remaining as $pos => $slot) {
                $options = bb_placements($work, $shapes[$slot]);
                if (!$options) { $ok = false; break 2; }
                if ($bestOptions === null || count($options) < count($bestOptions)) {
                    $bestOptions = $options;
                    $bestPos = $pos;
                }
            }

            $shapeIdx = $shapes[$remaining[$bestPos]];
            $pick = $bestOptions[(int)floor(rng2048_next($rng) * count($bestOptions))];
            $work = bb_simulate($work, bb_shapes()[$shapeIdx]['c'], $pick[0], $pick[1]);
            array_splice($remaining, $bestPos, 1);
        }

        if ($ok) return true;
    }

    return false;
}

/** Freie Felder. */
function bb_empty_count(array $board): int
{
    $n = 0;
    foreach ($board as $v) if ($v === null) $n++;
    return $n;
}

/** Neuen Tray erzeugen (möglichst lösbar). */
function bb_refill(array $board, int &$rng): array
{
    $tray = null;

    for ($attempt = 0; $attempt < 40 && $tray === null; $attempt++) {
        $candidate = [bb_make_piece($rng), bb_make_piece($rng), bb_make_piece($rng)];
        $shapes = [$candidate[0]['shape'], $candidate[1]['shape'], $candidate[2]['shape']];
        if (!bb_tray_solvable($board, $shapes, $rng)) continue;
        $tray = $candidate;
    }

    // Notfall: drei Einzelfelder passen, solange drei Felder frei sind.
    if ($tray === null && bb_empty_count($board) >= 3) {
        $tray = [bb_make_piece($rng, 0), bb_make_piece($rng, 0), bb_make_piece($rng, 0)];
    }

    return $tray ?? [bb_make_piece($rng, 0), bb_make_piece($rng, 0), bb_make_piece($rng, 0)];
}

/** Neuer Rundenstatus. */
function bb_initial_state(): array
{
    $rng = random_int(1, 4294967295);
    $board = array_fill(0, BB_N * BB_N, null);

    return [
        'board'     => $board,
        'tray'      => bb_refill($board, $rng),
        'score'     => 0,
        'lines'     => 0,
        'streak'    => 0,
        'max_clear' => 0,
        'pieces'    => 0,
        'rng'       => $rng,
        'status'    => 'active',
        'game_over' => false,
        'last_gain' => 0,
        'cleared'   => [],
    ];
}

/** Combo-Multiplikator (identisch zu comboMultiplier() im Client). */
function bb_combo_multiplier(int $streak): float
{
    return 1 + min(max(0, $streak - 1), 4) * 0.25;
}

/** Passt noch irgendein unbenutzter Block irgendwo? */
function bb_any_fits(array $state): bool
{
    foreach ($state['tray'] as $piece) {
        if (!empty($piece['used'])) continue;
        if (bb_placements($state['board'], (int)$piece['shape'])) return true;
    }
    return false;
}

/**
 * Platzierung anwenden (Punkte, Räumungen, Combo, Tray, Spielende).
 * @return bool false, wenn der Zug unzulässig ist
 */
function bb_apply_move(array &$state, int $slot, int $r0, int $c0): bool
{
    if (($state['status'] ?? '') !== 'active') return false;
    $piece = $state['tray'][$slot] ?? null;
    if (!$piece || !empty($piece['used'])) return false;

    $cells = bb_shapes()[(int)$piece['shape']]['c'];
    if (!bb_can_place($state['board'], $cells, $r0, $c0)) return false;

    $gain = count($cells) * 2;
    foreach ($cells as [$dr, $dc]) {
        $state['board'][($r0 + $dr) * BB_N + ($c0 + $dc)] = (int)$piece['color'];
    }
    $state['tray'][$slot]['used'] = true;
    $state['pieces']++;

    [$rows, $cols] = bb_full_lines($state['board']);
    $cleared = [];
    foreach ($rows as $r) for ($c = 0; $c < BB_N; $c++) $cleared[$r * BB_N + $c] = true;
    foreach ($cols as $c) for ($r = 0; $r < BB_N; $r++) $cleared[$r * BB_N + $c] = true;

    $lineCount = count($rows) + count($cols);
    if ($lineCount > 0) {
        $state['streak']++;
        $state['lines'] += $lineCount;
        $state['max_clear'] = max((int)$state['max_clear'], $lineCount);

        $mult = bb_combo_multiplier((int)$state['streak']);
        $gain += (int)round(
            $lineCount * 100 * $mult +
            max(0, $lineCount - 1) * 75 +
            count($cleared) * 5
        );

        foreach (array_keys($cleared) as $idx) $state['board'][$idx] = null;
    } else {
        $state['streak'] = 0;
    }

    $state['score']     = (int)$state['score'] + $gain;
    $state['last_gain'] = $gain;
    $state['cleared']   = array_keys($cleared);

    $unused = false;
    foreach ($state['tray'] as $p) if (empty($p['used'])) { $unused = true; break; }
    if (!$unused) {
        $rng = (int)$state['rng'];
        $state['tray'] = bb_refill($state['board'], $rng);
        $state['rng']  = $rng;
    }

    if (!bb_any_fits($state)) {
        $state['status']    = 'finished';
        $state['game_over'] = true;
    }

    return true;
}

/** Öffentlicher Zustand für den Client (ohne RNG). */
function bb_public_state(array $state): array
{
    return [
        'ok'        => true,
        'board'     => $state['board'],
        'tray'      => $state['tray'],
        'score'     => (int)$state['score'],
        'lines'     => (int)$state['lines'],
        'streak'    => (int)$state['streak'],
        'max_clear' => (int)$state['max_clear'],
        'pieces'    => (int)$state['pieces'],
        'status'    => $state['status'],
        'game_over' => (bool)$state['game_over'],
        'gained'    => (int)$state['last_gain'],
        'cleared'   => $state['cleared'],
    ];
}
