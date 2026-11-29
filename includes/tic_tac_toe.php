<?php
/**
 * Tic-Tac-Toe – serverseitige Spiellogik.
 * ============================================================================
 * Der Server führt das Brett selbst: Spielerzüge werden geprüft, die KI
 * antwortet hier (nicht im Browser) und das Ergebnis wird aus dem Server-
 * Zustand abgeleitet. Damit lassen sich Siege nicht mehr per gefälschtem
 * Submit erzeugen.
 *
 * Der Zustand liegt als JSON in game_sessions.state_json:
 *   board       array<int,string>  9 Felder: '' | 'X' | 'O'
 *   player      'X'|'O'            Symbol des Menschen
 *   ai          'X'|'O'            Symbol der KI
 *   turn        'player'|'ai'|null
 *   status      'active'|'finished'
 *   winner      'X'|'O'|'draw'|null
 *   line        array<int,int>|null Gewinnlinie
 *   moves       int
 *   difficulty  'easy'|'medium'|'hard'
 *   throw_round bool               Wurfrunde (KI spielt zufällig)
 *   ai_move     int|null           letzter KI-Zug (für die Animation)
 */

/** Alle 8 Gewinnlinien. */
function ttt_lines(): array
{
    return [[0, 1, 2], [3, 4, 5], [6, 7, 8], [0, 3, 6], [1, 4, 7], [2, 5, 8], [0, 4, 8], [2, 4, 6]];
}

/**
 * Spielstand auswerten.
 * @param array<int,string> $b
 * @return array{over:bool,winner:?string,line:?array}
 */
function ttt_evaluate(array $b): array
{
    foreach (ttt_lines() as $line) {
        [$a, $c, $d] = $line;
        if ($b[$a] !== '' && $b[$a] === $b[$c] && $b[$a] === $b[$d]) {
            return ['over' => true, 'winner' => $b[$a], 'line' => $line];
        }
    }
    if (!in_array('', $b, true)) {
        return ['over' => true, 'winner' => 'draw', 'line' => null];
    }
    return ['over' => false, 'winner' => null, 'line' => null];
}

/** Feld, das `symbol` eine Linie vervollständigt – sonst -1. */
function ttt_find_line_for(array $b, string $symbol): int
{
    foreach (ttt_lines() as $line) {
        $own = 0;
        $free = [];
        foreach ($line as $idx) {
            if ($b[$idx] === $symbol) $own++;
            elseif ($b[$idx] === '') $free[] = $idx;
        }
        if ($own === 2 && count($free) === 1) return $free[0];
    }
    return -1;
}

/** @return int[] */
function ttt_empty_cells(array $b): array
{
    $out = [];
    for ($i = 0; $i < 9; $i++) if ($b[$i] === '') $out[] = $i;
    return $out;
}

function ttt_random_of(array $arr): int
{
    return $arr[random_int(0, count($arr) - 1)];
}

/**
 * Minimax-Wertung (identisch zur bisherigen Client-KI):
 * Sieg = 10 - Tiefe, Niederlage = Tiefe - 10, Remis = 0.
 */
function ttt_minimax(array &$b, string $current, int $depth, string $ai, string $player): int
{
    $res = ttt_evaluate($b);
    if ($res['over']) {
        if ($res['winner'] === 'draw') return 0;
        return $res['winner'] === $ai ? 10 - $depth : $depth - 10;
    }

    $scores = [];
    for ($i = 0; $i < 9; $i++) {
        if ($b[$i] !== '') continue;
        $b[$i] = $current;
        $scores[] = ttt_minimax($b, $current === $ai ? $player : $ai, $depth + 1, $ai, $player);
        $b[$i] = '';
    }
    return $current === $ai ? max($scores) : min($scores);
}

/** @return int[] alle gleich guten besten Züge */
function ttt_best_moves(array $b, string $ai, string $player): array
{
    $moves = [];
    $best = PHP_INT_MIN;
    for ($i = 0; $i < 9; $i++) {
        if ($b[$i] !== '') continue;
        $b[$i] = $ai;
        $score = ttt_minimax($b, $player, 1, $ai, $player);
        $b[$i] = '';
        if ($score > $best) {
            $best = $score;
            $moves = [$i];
        } elseif ($score === $best) {
            $moves[] = $i;
        }
    }
    return $moves;
}

/** KI-Zug wählen (gleiche Schwierigkeitsstufen wie bisher). */
function ttt_ai_move(array $b, string $ai, string $player, string $difficulty, bool $throwRound): int
{
    $empty = ttt_empty_cells($b);
    if (!$empty) return -1;

    if ($difficulty === 'easy' || $throwRound) {
        return ttt_random_of($empty);
    }

    if ($difficulty === 'medium') {
        $win = ttt_find_line_for($b, $ai);
        if ($win >= 0) return $win;
        if (random_int(0, 1) === 0) return ttt_random_of($empty); // 50 %: kein Block-Check
        $block = ttt_find_line_for($b, $player);
        if ($block >= 0) return $block;
        return ttt_random_of($empty);
    }

    // Schwer: perfektes Minimax. Leeres Brett → Mitte (spart Rechenzeit).
    if (count($empty) === 9) return 4;
    $moves = ttt_best_moves($b, $ai, $player);
    return $moves ? ttt_random_of($moves) : $empty[0];
}

/**
 * Neuen Runden-Zustand anlegen.
 * @param bool $playerStarts true = Mensch beginnt mit X
 */
function ttt_initial_state(string $difficulty, bool $playerStarts): array
{
    $state = [
        'board'      => array_fill(0, 9, ''),
        'player'     => $playerStarts ? 'X' : 'O',
        'ai'         => $playerStarts ? 'O' : 'X',
        'turn'       => $playerStarts ? 'player' : 'ai',
        'status'     => 'active',
        'winner'     => null,
        'line'       => null,
        'moves'      => 0,
        'difficulty' => $difficulty,
        'throw_round'=> ($difficulty === 'hard' && random_int(1, 100) === 1),
        'ai_move'    => null,
    ];

    if (!$playerStarts) ttt_apply_ai_move($state);
    return $state;
}

/** Spielerzug anwenden. false = Zug nicht erlaubt. */
function ttt_apply_player_move(array &$state, int $cell): bool
{
    if (($state['status'] ?? '') !== 'active' || ($state['turn'] ?? '') !== 'player') return false;
    if ($cell < 0 || $cell > 8 || ($state['board'][$cell] ?? '') !== '') return false;

    $state['board'][$cell] = $state['player'];
    $state['moves']++;
    ttt_settle($state);
    return true;
}

/** KI-Zug anwenden (nur wenn die KI am Zug ist). */
function ttt_apply_ai_move(array &$state): void
{
    if (($state['status'] ?? '') !== 'active' || ($state['turn'] ?? '') !== 'ai') return;

    $idx = ttt_ai_move(
        $state['board'],
        (string)$state['ai'],
        (string)$state['player'],
        (string)($state['difficulty'] ?? 'medium'),
        !empty($state['throw_round'])
    );
    if ($idx < 0) return;

    $state['board'][$idx] = $state['ai'];
    $state['moves']++;
    $state['ai_move'] = $idx;
    ttt_settle($state);
}

/** Nach jedem Zug prüfen, ob die Runde vorbei ist, sonst Zugrecht wechseln. */
function ttt_settle(array &$state): void
{
    $res = ttt_evaluate($state['board']);
    if ($res['over']) {
        $state['status'] = 'finished';
        $state['winner'] = $res['winner'];
        $state['line'] = $res['line'];
        $state['turn'] = null;
        return;
    }
    $state['turn'] = $state['turn'] === 'player' ? 'ai' : 'player';
}

/** Zustand als öffentliche API-Antwort (Brett als 9-Zeichen-String). */
function ttt_public_state(array $state): array
{
    $board = '';
    foreach ($state['board'] as $c) $board .= ($c === '' ? '.' : $c);

    return [
        'ok'            => true,
        'board'         => $board,
        'player_symbol' => $state['player'],
        'ai_symbol'     => $state['ai'],
        'turn'          => $state['turn'],
        'status'        => $state['status'],
        'winner'        => $state['winner'],
        'line'          => $state['line'],
        'ai_move'       => $state['ai_move'],
        'moves'         => (int)$state['moves'],
    ];
}
