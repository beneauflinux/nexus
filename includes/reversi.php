<?php
/**
 * Reversi / Othello – serverseitige Spiellogik.
 * ============================================================================
 * Der Server führt das Brett selbst: Spielerzüge werden geprüft, die KI
 * antwortet hier (nicht im Browser) und das Ergebnis wird aus dem Server-
 * Zustand abgeleitet. Damit lassen sich Siege nicht per gefälschtem Submit
 * erzeugen.
 *
 * Brett: 8×8, 64 Felder. Intern als Liste mit 64 Einträgen ('' = leer) in
 * Zeilen-Reihenfolge von oben nach unten: Index = row * 8 + col.
 * Nach außen als 64-Zeichen-String ('.', 'X', 'O').
 *
 * Startstellung (X = Schwarz beginnt):
 *   d4 = O, e4 = X, d5 = X, e5 = O
 *
 * Der Zustand liegt als JSON in game_sessions.state_json:
 *   board       array<int,string>  64 Felder: '' | 'X' | 'O'
 *   player      'X'|'O'            Symbol des Menschen
 *   ai          'X'|'O'            Symbol der KI
 *   turn        'player'|'ai'|null
 *   status      'active'|'finished'
 *   winner      'X'|'O'|'draw'|null
 *   moves       int                Anzahl gesetzter Steine (ohne Startstellung)
 *   last        int|null           zuletzt gesetztes Feld
 *   flips       array<int,int>     zuletzt umgedrehte Felder
 *   ai_move     int|null           Feld des letzten KI-Zugs
 *   pass        'X'|'O'|null       Seite, die zuletzt aussetzen musste
 *   difficulty  'easy'|'medium'|'hard'
 */

const RV_SIZE  = 8;
const RV_CELLS = 64;

/** Feldindex aus Reihe (0 = oben) und Spalte (0 = links). */
function rv_index(int $row, int $col): int
{
    return $row * RV_SIZE + $col;
}

function rv_row_of(int $idx): int
{
    return intdiv($idx, RV_SIZE);
}

function rv_col_of(int $idx): int
{
    return $idx % RV_SIZE;
}

function rv_empty_board(): array
{
    return array_fill(0, RV_CELLS, '');
}

/** Startstellung: X beginnt, je zwei Steine in der Mitte. */
function rv_initial_board(): array
{
    $board = rv_empty_board();
    $board[rv_index(3, 3)] = 'O'; // d4
    $board[rv_index(3, 4)] = 'X'; // e4
    $board[rv_index(4, 3)] = 'X'; // d5
    $board[rv_index(4, 4)] = 'O'; // e5
    return $board;
}

function rv_opponent(string $symbol): string
{
    return $symbol === 'X' ? 'O' : 'X';
}

/** Brett als 64-Zeichen-String für die API. */
function rv_board_string(array $board): string
{
    $out = '';
    for ($i = 0; $i < RV_CELLS; $i++) {
        $c = $board[$i] ?? '';
        $out .= ($c === '' || $c === null) ? '.' : $c;
    }
    return $out;
}

/** Brett-String (64 Zeichen) wieder in eine Feldliste umwandeln. */
function rv_board_parse(string $str): array
{
    $out = [];
    for ($i = 0; $i < RV_CELLS; $i++) {
        $ch = $str[$i] ?? '.';
        $out[] = ($ch === '.' || $ch === '') ? '' : $ch;
    }
    return $out;
}

/** Alle acht Richtungen als [dRow, dCol]. */
function rv_directions(): array
{
    return [[-1, -1], [-1, 0], [-1, 1], [0, -1], [0, 1], [1, -1], [1, 0], [1, 1]];
}

/**
 * Felder, die ein Zug auf $idx umdreht.
 * Leeres Array bedeutet immer: Zug nicht erlaubt (besetzt, außerhalb oder
 * ohne eingeschlossene gegnerische Steine).
 *
 * @return int[]
 */
function rv_flips(array $board, int $idx, string $symbol): array
{
    if ($idx < 0 || $idx >= RV_CELLS) return [];
    if (($board[$idx] ?? '') !== '') return [];

    $other = rv_opponent($symbol);
    $row = rv_row_of($idx);
    $col = rv_col_of($idx);
    $flips = [];

    foreach (rv_directions() as [$dr, $dc]) {
        $r = $row + $dr;
        $c = $col + $dc;
        $line = [];

        while ($r >= 0 && $r < RV_SIZE && $c >= 0 && $c < RV_SIZE) {
            $cell = $board[rv_index($r, $c)] ?? '';
            if ($cell === $other) {
                $line[] = rv_index($r, $c);
                $r += $dr;
                $c += $dc;
                continue;
            }
            // Eigener Stein schließt die Reihe ab – nur dann wird gedreht.
            if ($cell === $symbol && $line) {
                foreach ($line as $i) $flips[] = $i;
            }
            break;
        }
    }

    return $flips;
}

function rv_is_legal_move(array $board, int $idx, string $symbol): bool
{
    return rv_flips($board, $idx, $symbol) !== [];
}

/**
 * Alle erlaubten Züge einer Seite, aufsteigend nach Feldindex.
 *
 * @return int[]
 */
function rv_legal_moves(array $board, string $symbol): array
{
    $moves = [];
    for ($i = 0; $i < RV_CELLS; $i++) {
        if (($board[$i] ?? '') !== '') continue;
        if (rv_flips($board, $i, $symbol)) $moves[] = $i;
    }
    return $moves;
}

/**
 * Zug ausführen: Stein setzen und alle eingeschlossenen Steine drehen.
 * Gibt die gedrehten Felder zurück; leeres Array = Zug war nicht erlaubt
 * und das Brett bleibt unverändert.
 *
 * @return int[]
 */
function rv_apply_move(array &$board, int $idx, string $symbol): array
{
    $flips = rv_flips($board, $idx, $symbol);
    if (!$flips) return [];

    $board[$idx] = $symbol;
    foreach ($flips as $i) $board[$i] = $symbol;
    return $flips;
}

/** @return array{X:int,O:int} */
function rv_counts(array $board): array
{
    $counts = ['X' => 0, 'O' => 0];
    for ($i = 0; $i < RV_CELLS; $i++) {
        $c = $board[$i] ?? '';
        if ($c === 'X' || $c === 'O') $counts[$c]++;
    }
    return $counts;
}

/** Sieger nach Steinen: 'X', 'O' oder 'draw'. */
function rv_winner(array $board): string
{
    $counts = rv_counts($board);
    if ($counts['X'] === $counts['O']) return 'draw';
    return $counts['X'] > $counts['O'] ? 'X' : 'O';
}

/** Partie vorbei, wenn keine Seite mehr ziehen kann. */
function rv_game_over(array $board): bool
{
    return !rv_legal_moves($board, 'X') && !rv_legal_moves($board, 'O');
}

// ------------------------------------------------------------------ KI

/**
 * Stellungsgewichte je Feld: Ecken sind stark, Felder direkt neben Ecken
 * (X-Felder) und Kantenfelder daneben schwach.
 *
 * @return int[]
 */
function rv_weights(): array
{
    static $weights = null;
    if ($weights !== null) return $weights;

    $weights = [
        120, -20,  20,   5,   5,  20, -20, 120,
        -20, -40,  -5,  -5,  -5,  -5, -40, -20,
         20,  -5,  15,   3,   3,  15,  -5,  20,
          5,  -5,   3,   3,   3,   3,  -5,   5,
          5,  -5,   3,   3,   3,   3,  -5,   5,
         20,  -5,  15,   3,   3,  15,  -5,  20,
        -20, -40,  -5,  -5,  -5,  -5, -40, -20,
        120, -20,  20,   5,   5,  20, -20, 120,
    ];
    return $weights;
}

/** Bewertung aus Sicht von $me: Stellung + Bewegungsfreiheit. */
function rv_evaluate(array $board, string $me): int
{
    $them = rv_opponent($me);
    $weights = rv_weights();

    $score = 0;
    for ($i = 0; $i < RV_CELLS; $i++) {
        $c = $board[$i] ?? '';
        if ($c === '') continue;
        $score += $c === $me ? $weights[$i] : -$weights[$i];
    }

    $mobility = count(rv_legal_moves($board, $me)) - count(rv_legal_moves($board, $them));
    return $score + $mobility * 8;
}

/** Endstellung: klarer Sieg/Niederlage vor jeder Stellungsbewertung. */
function rv_terminal_score(array $board, string $me): int
{
    $counts = rv_counts($board);
    $diff = $counts[$me] - $counts[rv_opponent($me)];
    return $diff * 10000;
}

/**
 * Alpha-Beta-Suche. $passed: die Seite am Zug musste im vorigen Halbzug
 * aussetzen – zwei Aussetzer hintereinander beenden die Partie.
 */
function rv_search(array $board, string $turn, string $me, int $depth, int $alpha, int $beta, bool $passed): int
{
    $moves = rv_legal_moves($board, $turn);
    if (!$moves) {
        if ($passed) return rv_terminal_score($board, $me);
        return rv_search($board, rv_opponent($turn), $me, $depth, $alpha, $beta, true);
    }
    if ($depth <= 0) return rv_evaluate($board, $me);

    // Starke Felder zuerst – verbessert die Alpha-Beta-Ausbeute deutlich.
    $weights = rv_weights();
    usort($moves, fn(int $a, int $b): int => $weights[$b] <=> $weights[$a]);

    if ($turn === $me) {
        $best = PHP_INT_MIN;
        foreach ($moves as $idx) {
            $b = $board;
            rv_apply_move($b, $idx, $turn);
            $best = max($best, rv_search($b, rv_opponent($turn), $me, $depth - 1, $alpha, $beta, false));
            $alpha = max($alpha, $best);
            if ($beta <= $alpha) break;
        }
        return $best;
    }

    $best = PHP_INT_MAX;
    foreach ($moves as $idx) {
        $b = $board;
        rv_apply_move($b, $idx, $turn);
        $best = min($best, rv_search($b, rv_opponent($turn), $me, $depth - 1, $alpha, $beta, false));
        $beta = min($beta, $best);
        if ($beta <= $alpha) break;
    }
    return $best;
}

/** Bester Zug nach reiner Stellungsbewertung (ohne Vorausschau). */
function rv_greedy_move(array $board, string $me, array $moves): int
{
    $weights = rv_weights();
    $best = $moves[0];
    $bestScore = PHP_INT_MIN;

    foreach ($moves as $idx) {
        $b = $board;
        $flips = rv_apply_move($b, $idx, $me);
        $score = $weights[$idx] + count($flips) * 2 + rv_evaluate($b, $me) / 10;
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = $idx;
        }
    }
    return $best;
}

/**
 * Feld der KI wählen. -1 = kein Zug möglich (aussitzen).
 *
 * Leicht: überwiegend zufällig, gelegentlich das stärkste Feld.
 * Mittel: Stellungsbewertung mit gelegentlichem Fehlgriff.
 * Schwer: Alpha-Beta mit Tiefe 4 und einzelnen ungenauen Zügen.
 */
function rv_ai_move(array $board, string $ai, string $player, string $difficulty): int
{
    $moves = rv_legal_moves($board, $ai);
    if (!$moves) return -1;
    if (count($moves) === 1) return $moves[0];

    if ($difficulty === 'easy') {
        if (random_int(0, 99) < 70) return $moves[random_int(0, count($moves) - 1)];
        return rv_greedy_move($board, $ai, $moves);
    }

    if ($difficulty === 'medium') {
        if (random_int(0, 99) < 25) return $moves[random_int(0, count($moves) - 1)];
        return rv_greedy_move($board, $ai, $moves);
    }

    // Schwer: stark, aber mit einzelnen ungenauen Zügen – nicht unbesiegbar.
    if (random_int(0, 99) < 15) return $moves[random_int(0, count($moves) - 1)];

    $depth = 4;
    $weights = rv_weights();
    $ordered = $moves;
    usort($ordered, fn(int $a, int $b): int => $weights[$b] <=> $weights[$a]);

    $best = $ordered[0];
    $bestScore = PHP_INT_MIN;
    foreach ($ordered as $idx) {
        $b = $board;
        rv_apply_move($b, $idx, $ai);
        $score = rv_search($b, rv_opponent($ai), $ai, $depth - 1, PHP_INT_MIN, PHP_INT_MAX, false);
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = $idx;
        }
    }
    return $best;
}

// ------------------------------------------------------------------ Zustand

/** Neuen Runden-Zustand anlegen. Der Mensch spielt X und beginnt. */
function rv_initial_state(string $difficulty): array
{
    return [
        'board'      => rv_initial_board(),
        'player'     => 'X',
        'ai'         => 'O',
        'turn'       => 'player',
        'status'     => 'active',
        'winner'     => null,
        'moves'      => 0,
        'last'       => null,
        'flips'      => [],
        'ai_move'    => null,
        'pass'       => null,
        'difficulty' => $difficulty,
    ];
}

/**
 * Startzustand einer 1v1-Partie (Host = X und beginnt).
 * Das Brett liegt hier wie in multiplayer_matches üblich als String vor.
 */
function rv_pvp_initial_state(): array
{
    return [
        'board'      => rv_board_string(rv_initial_board()),
        'turn'       => 'X',
        'moves'      => 0,
        'last'       => null,
        'flips'      => [],
        'pass'       => null,
        'winner'     => null,
        'awards'     => [],
        'updated_at' => time(),
    ];
}

/**
 * Nach jedem Zug: Zugrecht weitergeben, Aussetzen behandeln oder beenden.
 * $state['turn'] ist dabei die Seite, die gerade gezogen hat.
 */
function rv_settle(array &$state): void
{
    $board = $state['board'];
    $moverSide = (string)$state['turn'];                       // 'player' | 'ai'
    $otherSide = $moverSide === 'ai' ? 'player' : 'ai';
    $mover = (string)$state[$moverSide];                       // 'X' | 'O'
    $other = (string)$state[$otherSide];
    $state['pass'] = null;

    if (rv_legal_moves($board, $other)) {
        $state['turn'] = $otherSide;
        return;
    }
    // Gegner muss aussetzen – die ziehende Seite ist weiterhin am Zug.
    if (rv_legal_moves($board, $mover)) {
        $state['turn'] = $moverSide;
        $state['pass'] = $other;
        return;
    }

    $state['status'] = 'finished';
    $state['winner'] = rv_winner($board);
    $state['turn'] = null;
}

/** Spielerzug anwenden. false = Zug nicht erlaubt. */
function rv_apply_player_move(array &$state, int $idx): bool
{
    if (($state['status'] ?? '') !== 'active' || ($state['turn'] ?? '') !== 'player') return false;

    $board = $state['board'];
    $flips = rv_apply_move($board, $idx, (string)$state['player']);
    if (!$flips) return false;

    $state['board'] = $board;
    $state['moves'] = (int)($state['moves'] ?? 0) + 1;
    $state['last'] = $idx;
    $state['flips'] = $flips;
    $state['ai_move'] = null;
    rv_settle($state);
    return true;
}

/** KI-Zug anwenden (nur wenn die KI am Zug ist). false = kein Zug möglich. */
function rv_apply_ai_move(array &$state): bool
{
    if (($state['status'] ?? '') !== 'active' || ($state['turn'] ?? '') !== 'ai') return false;

    $ai = (string)$state['ai'];
    $idx = rv_ai_move(
        $state['board'],
        $ai,
        (string)$state['player'],
        (string)($state['difficulty'] ?? 'medium')
    );

    // Kein Zug möglich: Die KI setzt aus, rv_settle übergibt das Zugrecht.
    if ($idx < 0) {
        rv_settle($state);
        return false;
    }

    $board = $state['board'];
    $flips = rv_apply_move($board, $idx, $ai);
    if (!$flips) return false;

    $state['board'] = $board;
    $state['moves'] = (int)($state['moves'] ?? 0) + 1;
    $state['last'] = $idx;
    $state['flips'] = $flips;
    $state['ai_move'] = $idx;
    rv_settle($state);
    return true;
}

/** Zustand als öffentliche API-Antwort. */
function rv_public_state(array $state): array
{
    $turn = $state['turn'] ?? null;
    $legal = ($turn === 'player')
        ? rv_legal_moves($state['board'], (string)$state['player'])
        : [];

    return [
        'ok'            => true,
        'board'         => rv_board_string($state['board']),
        'size'          => RV_SIZE,
        'player_symbol' => $state['player'],
        'ai_symbol'     => $state['ai'],
        'turn'          => $turn,
        'status'        => $state['status'],
        'winner'        => $state['winner'],
        'last'          => $state['last'],
        'flips'         => $state['flips'],
        'ai_move'       => $state['ai_move'],
        'pass'          => $state['pass'],
        'moves'         => (int)$state['moves'],
        'counts'        => rv_counts($state['board']),
        'legal'         => $legal,
    ];
}
