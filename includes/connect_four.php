<?php
/**
 * Vier gewinnt – serverseitige Spiellogik.
 * ============================================================================
 * Der Server führt das Brett selbst: Spielerzüge werden geprüft, die KI
 * antwortet hier (nicht im Browser) und das Ergebnis wird aus dem Server-
 * Zustand abgeleitet. Damit lassen sich Siege nicht per gefälschtem Submit
 * erzeugen.
 *
 * Brett: 7 Spalten × 6 Reihen, 42 Felder. Intern als Liste mit 42 Einträgen
 * ('' = leer) in Zeilen-Reihenfolge von oben nach unten: Index = row * 7 + col.
 * Nach außen als 42-Zeichen-String ('.', 'X', 'O').
 *
 * Der Zustand liegt als JSON in game_sessions.state_json:
 *   board       array<int,string>  42 Felder: '' | 'X' | 'O'
 *   player      'X'|'O'            Symbol des Menschen
 *   ai          'X'|'O'            Symbol der KI
 *   turn        'player'|'ai'|null
 *   status      'active'|'finished'
 *   winner      'X'|'O'|'draw'|null
 *   line        array<int,int>|null Gewinnlinie
 *   moves       int
 *   difficulty  'easy'|'medium'|'hard'
 *   ai_move     int|null           Spalte des letzten KI-Zugs (für die Animation)
 *   last        int|null           zuletzt gesetztes Feld
 */

const CF_COLS = 7;
const CF_ROWS = 6;
const CF_CELLS = 42;

/** Feldindex aus Reihe (0 = oben) und Spalte. */
function cf_index(int $row, int $col): int
{
    return $row * CF_COLS + $col;
}

function cf_row_of(int $idx): int
{
    return intdiv($idx, CF_COLS);
}

function cf_col_of(int $idx): int
{
    return $idx % CF_COLS;
}

function cf_empty_board(): array
{
    return array_fill(0, CF_CELLS, '');
}

/** Brett als 42-Zeichen-String für die API. */
function cf_board_string(array $board): string
{
    $out = '';
    for ($i = 0; $i < CF_CELLS; $i++) {
        $c = $board[$i] ?? '';
        $out .= ($c === '' || $c === null) ? '.' : $c;
    }
    return $out;
}

/** Alle 69 Viererfenster (waagerecht, senkrecht, beide Diagonalen). */
function cf_windows(): array
{
    static $windows = null;
    if ($windows !== null) return $windows;

    $windows = [];
    for ($r = 0; $r < CF_ROWS; $r++) {
        for ($c = 0; $c < CF_COLS; $c++) {
            foreach ([[0, 1], [1, 0], [1, 1], [1, -1]] as [$dr, $dc]) {
                $er = $r + 3 * $dr;
                $ec = $c + 3 * $dc;
                if ($er < 0 || $er >= CF_ROWS || $ec < 0 || $ec >= CF_COLS) continue;
                $line = [];
                for ($k = 0; $k < 4; $k++) {
                    $line[] = cf_index($r + $k * $dr, $c + $k * $dc);
                }
                $windows[] = $line;
            }
        }
    }
    return $windows;
}

/**
 * Gewinnlinie suchen.
 * @return array{symbol:string,line:int[]}|null
 */
function cf_winning_line(array $board): ?array
{
    foreach (cf_windows() as $line) {
        $first = $board[$line[0]] ?? '';
        if ($first === '') continue;
        if ($first === ($board[$line[1]] ?? '')
            && $first === ($board[$line[2]] ?? '')
            && $first === ($board[$line[3]] ?? '')) {
            return ['symbol' => $first, 'line' => $line];
        }
    }
    return null;
}

/** Stein in eine Spalte fallen lassen. @return int Feldindex oder -1 (Spalte voll) */
function cf_drop(array &$board, int $col, string $symbol): int
{
    if ($col < 0 || $col >= CF_COLS) return -1;
    for ($r = CF_ROWS - 1; $r >= 0; $r--) {
        $i = cf_index($r, $col);
        if (($board[$i] ?? '') === '') {
            $board[$i] = $symbol;
            return $i;
        }
    }
    return -1;
}

/** @return int[] Spalten mit freiem Platz */
function cf_free_columns(array $board): array
{
    $out = [];
    for ($c = 0; $c < CF_COLS; $c++) {
        if (($board[cf_index(0, $c)] ?? '') === '') $out[] = $c;
    }
    return $out;
}

function cf_can_drop(array $board, int $col): bool
{
    return $col >= 0 && $col < CF_COLS && ($board[cf_index(0, $col)] ?? '') === '';
}

/** Spalte, in der `symbol` sofort vier verbindet – sonst -1. */
function cf_completing_col(array $board, string $symbol): int
{
    foreach (cf_free_columns($board) as $col) {
        $b = $board;
        cf_drop($b, $col, $symbol);
        $win = cf_winning_line($b);
        if ($win !== null && $win['symbol'] === $symbol) return $col;
    }
    return -1;
}

/** Stellungsbewertung aus Sicht der KI. */
function cf_evaluate(array $board, string $ai, string $player): int
{
    $score = 0;
    foreach (cf_windows() as $line) {
        $mine = 0;
        $theirs = 0;
        foreach ($line as $i) {
            $c = $board[$i] ?? '';
            if ($c === $ai) $mine++;
            elseif ($c === $player) $theirs++;
        }
        if ($mine > 0 && $theirs > 0) continue; // blockiertes Fenster
        if ($mine === 4) $score += 100000;
        elseif ($mine === 3) $score += 60;
        elseif ($mine === 2) $score += 8;
        elseif ($mine === 1) $score += 1;
        if ($theirs === 4) $score -= 100000;
        elseif ($theirs === 3) $score -= 75;
        elseif ($theirs === 2) $score -= 10;
        elseif ($theirs === 1) $score -= 1;
    }
    // Mitte ist stärker: kleine Grundtendenz
    $center = intdiv(CF_COLS, 2);
    for ($r = 0; $r < CF_ROWS; $r++) {
        $c = $board[cf_index($r, $center)] ?? '';
        if ($c === $ai) $score += 4;
        elseif ($c === $player) $score -= 4;
    }
    return $score;
}

/**
 * Alpha-Beta-Suche. $remaining = verbleibende Suchtiefe.
 */
function cf_minimax(array $board, int $remaining, bool $maximizing, string $ai, string $player, int $alpha, int $beta): int
{
    $win = cf_winning_line($board);
    if ($win !== null) {
        // Schnellere Siege höher bewerten.
        return $win['symbol'] === $ai ? 1000000 + $remaining : -1000000 - $remaining;
    }
    if ($remaining <= 0) return cf_evaluate($board, $ai, $player);

    $cols = cf_free_columns($board);
    if (!$cols) return 0; // Brett voll → Remis

    $order = [3, 2, 4, 1, 5, 0, 6];
    $sorted = [];
    foreach ($order as $c) if (in_array($c, $cols, true)) $sorted[] = $c;

    if ($maximizing) {
        $best = PHP_INT_MIN;
        foreach ($sorted as $col) {
            $b = $board;
            cf_drop($b, $col, $ai);
            $best = max($best, cf_minimax($b, $remaining - 1, false, $ai, $player, $alpha, $beta));
            $alpha = max($alpha, $best);
            if ($beta <= $alpha) break;
        }
        return $best;
    }

    $best = PHP_INT_MAX;
    foreach ($sorted as $col) {
        $b = $board;
        cf_drop($b, $col, $player);
        $best = min($best, cf_minimax($b, $remaining - 1, true, $ai, $player, $alpha, $beta));
        $beta = min($beta, $best);
        if ($beta <= $alpha) break;
    }
    return $best;
}

/**
 * Spalte der KI wählen.
 * Leicht: nimmt Siege/Blockzüge oft wahr, patzt aber ~25 % der Zeit.
 * Mittel: Sieg/Block erkennen, sonst Mitte zuerst, ohne Vorausschau,
 *          dazu ~40 % Fehlgriffe (Einsteiger-Stufe).
 * Schwer: Alpha-Beta mit Tiefe 4 und ~25 % ungenauen Zügen – stark,
 *         aber nicht mehr unbesiegbar.
 */
function cf_ai_col(array $board, string $ai, string $player, string $difficulty): int
{
    $free = cf_free_columns($board);
    if (!$free) return -1;

    if ($difficulty === 'easy') {
        if (random_int(1, 4) === 1) return $free[random_int(0, count($free) - 1)];
        $win = cf_completing_col($board, $ai);
        if ($win >= 0) return $win;
        if (random_int(0, 1) === 0) {
            $block = cf_completing_col($board, $player);
            if ($block >= 0) return $block;
        }
        return $free[random_int(0, count($free) - 1)];
    }

    $win = cf_completing_col($board, $ai);
    if ($win >= 0) return $win;
    $block = cf_completing_col($board, $player);
    if ($block >= 0) return $block;

    // Mittel ist bewusst ein Einsteiger-Gegner: Sieg/Block erkennen, sonst
    // Mitte zuerst – ohne Vorausschau und mit gelegentlichem Fehlgriff.
    if ($difficulty === 'medium') {
        if (random_int(0, 99) < 40) return $free[random_int(0, count($free) - 1)];
        foreach ([3, 2, 4, 1, 5, 0, 6] as $col) {
            if (in_array($col, $free, true)) return $col;
        }
        return $free[0];
    }

    // Schwer: Tiefe 4 statt 7, dazu einzelne ungenaue Züge – stark, aber
    // nicht mehr unbesiegbar.
    $depth = 4;
    if (random_int(0, 99) < 25) return $free[random_int(0, count($free) - 1)];
    $order = [3, 2, 4, 1, 5, 0, 6];
    $bestCol = -1;
    $bestScore = PHP_INT_MIN;

    foreach ($order as $col) {
        if (!cf_can_drop($board, $col)) continue;
        $b = $board;
        cf_drop($b, $col, $ai);
        $score = cf_minimax($b, $depth - 1, false, $ai, $player, PHP_INT_MIN, PHP_INT_MAX);
        if ($score > $bestScore) {
            $bestScore = $score;
            $bestCol = $col;
        }
    }
    return $bestCol >= 0 ? $bestCol : $free[0];
}

/** Brett-String (42 Zeichen) wieder in eine Feldliste umwandeln. */
function cf_board_parse(string $str): array
{
    $out = [];
    for ($i = 0; $i < CF_CELLS; $i++) {
        $ch = $str[$i] ?? '.';
        $out[] = ($ch === '.' || $ch === '') ? '' : $ch;
    }
    return $out;
}

/**
 * Startzustand einer 1v1-Partie (Host = X und beginnt).
 * Das Brett liegt hier wie in multiplayer_matches üblich als String vor.
 */
function cf_pvp_initial_state(): array
{
    return [
        'board'      => str_repeat('.', CF_CELLS),
        'turn'       => 'X',
        'moves'      => 0,
        'last'       => null,
        'win_line'   => null,
        'awards'     => [],
        'updated_at' => time(),
    ];
}

/** Neuen Runden-Zustand anlegen. Der Mensch spielt X und beginnt. */
function cf_initial_state(string $difficulty): array
{
    return [
        'board'      => cf_empty_board(),
        'player'     => 'X',
        'ai'         => 'O',
        'turn'       => 'player',
        'status'     => 'active',
        'winner'     => null,
        'line'       => null,
        'moves'      => 0,
        'difficulty' => $difficulty,
        'ai_move'    => null,
        'last'       => null,
    ];
}

/** Spielerzug anwenden. false = Zug nicht erlaubt. */
function cf_apply_player_move(array &$state, int $col): bool
{
    if (($state['status'] ?? '') !== 'active' || ($state['turn'] ?? '') !== 'player') return false;
    if (!cf_can_drop($state['board'], $col)) return false;

    $idx = cf_drop($state['board'], $col, (string)$state['player']);
    if ($idx < 0) return false;
    $state['moves'] = (int)($state['moves'] ?? 0) + 1;
    $state['last'] = $idx;
    cf_settle($state);
    return true;
}

/** KI-Zug anwenden (nur wenn die KI am Zug ist). */
function cf_apply_ai_move(array &$state): void
{
    if (($state['status'] ?? '') !== 'active' || ($state['turn'] ?? '') !== 'ai') return;

    $col = cf_ai_col(
        $state['board'],
        (string)$state['ai'],
        (string)$state['player'],
        (string)($state['difficulty'] ?? 'medium')
    );
    if ($col < 0) return;

    $idx = cf_drop($state['board'], $col, (string)$state['ai']);
    if ($idx < 0) return;
    $state['moves'] = (int)($state['moves'] ?? 0) + 1;
    $state['ai_move'] = $col;
    $state['last'] = $idx;
    cf_settle($state);
}

/** Nach jedem Zug prüfen, ob die Runde vorbei ist, sonst Zugrecht wechseln. */
function cf_settle(array &$state): void
{
    $win = cf_winning_line($state['board']);
    if ($win !== null) {
        $state['status'] = 'finished';
        $state['winner'] = $win['symbol'];
        $state['line'] = $win['line'];
        $state['turn'] = null;
        return;
    }
    if (!cf_free_columns($state['board'])) {
        $state['status'] = 'finished';
        $state['winner'] = 'draw';
        $state['line'] = null;
        $state['turn'] = null;
        return;
    }
    $state['turn'] = $state['turn'] === 'player' ? 'ai' : 'player';
}

/** Zustand als öffentliche API-Antwort. */
function cf_public_state(array $state): array
{
    return [
        'ok'            => true,
        'board'         => cf_board_string($state['board']),
        'cols'          => CF_COLS,
        'rows'          => CF_ROWS,
        'player_symbol' => $state['player'],
        'ai_symbol'     => $state['ai'],
        'turn'          => $state['turn'],
        'status'        => $state['status'],
        'winner'        => $state['winner'],
        'line'          => $state['line'],
        'ai_move'       => $state['ai_move'],
        'last'          => $state['last'],
        'moves'         => (int)$state['moves'],
    ];
}
