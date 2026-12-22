<?php
/**
 * Minesweeper – serverseitige Feld- und Prüflogik.
 * ============================================================================
 * Der Server erzeugt das Feld aus einem Seed und legt es in
 * game_sessions.state_json ab. Der Client bekommt die Minenlage nur zum
 * Zeichnen; beim Abschluss prüft der Server Aufdeckungen und Fahnen erneut
 * gegen genau dieses Feld.
 *
 * Zustand (state_json):
 *   seed     int
 *   board    array{rows:int,cols:int,mines:int,mine_map:int[],numbers:int[],opening:int[]}
 */

require_once __DIR__ . '/game2048.php'; // rng2048_next()

/** Kostenlose Hinweise pro Minesweeper-Runde; danach kostet jeder Hinweis eine Tipp-Marke. */
const MINESWEEPER_FREE_HINTS = 3;
/** Opening lässt mindestens so viele verdeckte sichere Felder für Hinweise übrig. */
const MINESWEEPER_MIN_HIDDEN_SAFE = 6;

/** Alle spielbaren Stufen. Boss ist die vierte Stufe, kein Endlosmodus. */
function minesweeper_configs(): array
{
    return [
        'easy' => [
            'label' => 'Leicht', 'rows' => 9, 'cols' => 9, 'mines' => 10,
            'base_points' => 60, 'target_time' => 60, 'loss_points' => 5,
            'loss_progress_max' => 10, 'min_duration' => 3, 'loss_min_duration' => 10,
        ],
        'medium' => [
            'label' => 'Mittel', 'rows' => 12, 'cols' => 12, 'mines' => 24,
            'base_points' => 100, 'target_time' => 180, 'loss_points' => 8,
            'loss_progress_max' => 12, 'min_duration' => 6, 'loss_min_duration' => 20,
        ],
        'hard' => [
            'label' => 'Schwer', 'rows' => 16, 'cols' => 16, 'mines' => 40,
            'base_points' => 160, 'target_time' => 360, 'loss_points' => 10,
            'loss_progress_max' => 15, 'min_duration' => 10, 'loss_min_duration' => 30,
        ],
        'boss' => [
            'label' => 'Boss', 'rows' => 16, 'cols' => 30, 'mines' => 99,
            'base_points' => 220, 'target_time' => 600, 'loss_points' => 10,
            'loss_progress_max' => 15, 'min_duration' => 30, 'loss_min_duration' => 30,
        ],
    ];
}

/** Konfiguration einer Stufe oder null. */
function minesweeper_config(string $difficulty): ?array
{
    return minesweeper_configs()[$difficulty] ?? null;
}

/** Mindestdauer einer gewerteten Runde in Sekunden. */
function minesweeper_min_duration(string $difficulty): int
{
    $cfg = minesweeper_config($difficulty);
    if ($cfg === null) {
        throw new InvalidArgumentException('Unbekannte Minesweeper-Stufe.');
    }
    return max(3, (int)$cfg['min_duration']);
}

/** Prüft, ob die Serverdauer für eine gewertete Runde ausreicht. */
function minesweeper_duration_allowed(string $difficulty, int $serverDuration): bool
{
    return $serverDuration >= minesweeper_min_duration($difficulty);
}

/** Mindestdauer einer Niederlage für Trostpunkte in Sekunden. */
function minesweeper_loss_min_duration(string $difficulty): int
{
    $cfg = minesweeper_config($difficulty);
    if ($cfg === null) {
        throw new InvalidArgumentException('Unbekannte Minesweeper-Stufe.');
    }
    return max(minesweeper_min_duration($difficulty), (int)($cfg['loss_min_duration'] ?? $cfg['min_duration']));
}

/** Prüft, ob die Serverdauer für Trostpunkte einer Niederlage ausreicht. */
function minesweeper_loss_duration_allowed(string $difficulty, int $serverDuration): bool
{
    return $serverDuration >= minesweeper_loss_min_duration($difficulty);
}

/** Nachbarindizes eines Feldes (ohne Randüberlauf). */
function minesweeper_neighbors(int $index, int $rows, int $cols): array
{
    $row = intdiv($index, $cols);
    $col = $index % $cols;
    $out = [];
    for ($dr = -1; $dr <= 1; $dr++) {
        for ($dc = -1; $dc <= 1; $dc++) {
            if ($dr === 0 && $dc === 0) continue;
            $r = $row + $dr;
            $c = $col + $dc;
            if ($r < 0 || $r >= $rows || $c < 0 || $c >= $cols) continue;
            $out[] = $r * $cols + $c;
        }
    }
    return $out;
}

/**
 * Öffnet das Startfeld und alle verbundenen Nullfelder samt Rand.
 * Das 3×3-Opening ist minenfrei, deshalb ist der Startwert immer 0.
 */
function minesweeper_flood_open(array $mineMap, array $numbers, int $rows, int $cols, int $start): array
{
    $seen = [$start => true];
    $queue = [$start];
    while ($queue) {
        $index = array_shift($queue);
        if ((int)($numbers[$index] ?? 0) !== 0) continue;
        foreach (minesweeper_neighbors($index, $rows, $cols) as $next) {
            if (isset($seen[$next]) || !empty($mineMap[$next])) continue;
            $seen[$next] = true;
            $queue[] = $next;
        }
    }
    return array_map('intval', array_keys($seen));
}

/**
 * Erzeugt ein deterministisches Feld. Das Startfeld und seine Nachbarn sind
 * immer minenfrei; das Opening räumt nicht das ganze Feld und lässt mindestens
 * sechs verdeckte sichere Felder für Hinweise und einen weiteren Versuch übrig.
 *
 * @return array{difficulty:string,seed:int,rows:int,cols:int,mines:int,mine_map:int[],numbers:int[],opening:int[]}
 */
function minesweeper_generate(string $difficulty, int $seed): array
{
    $cfg = minesweeper_config($difficulty);
    if ($cfg === null) {
        throw new InvalidArgumentException('Unbekannte Minesweeper-Stufe.');
    }

    $rows = (int)$cfg['rows'];
    $cols = (int)$cfg['cols'];
    $total = $rows * $cols;
    $mines = min((int)$cfg['mines'], max(1, $total - 1));
    $safeTotal = $total - $mines;
    $rng = $seed;
    $board = null;

    for ($attempt = 0; $attempt < 30; $attempt++) {
        $openingIndex = (int)floor(rng2048_next($rng) * $total);
        $openingIndex = max(0, min($total - 1, $openingIndex));
        $openingRow = intdiv($openingIndex, $cols);
        $openingCol = $openingIndex % $cols;

        $excluded = [];
        for ($dr = -1; $dr <= 1; $dr++) {
            for ($dc = -1; $dc <= 1; $dc++) {
                $r = $openingRow + $dr;
                $c = $openingCol + $dc;
                if ($r >= 0 && $r < $rows && $c >= 0 && $c < $cols) {
                    $excluded[$r * $cols + $c] = true;
                }
            }
        }
        if ($total - count($excluded) < $mines) {
            $excluded = [$openingIndex => true];
        }

        $candidates = [];
        for ($i = 0; $i < $total; $i++) {
            if (!isset($excluded[$i])) $candidates[] = $i;
        }
        for ($i = count($candidates) - 1; $i > 0; $i--) {
            $j = (int)floor(rng2048_next($rng) * ($i + 1));
            [$candidates[$i], $candidates[$j]] = [$candidates[$j], $candidates[$i]];
        }

        $mineMap = array_fill(0, $total, 0);
        for ($i = 0; $i < $mines; $i++) {
            $mineMap[$candidates[$i]] = 1;
        }

        $numbers = array_fill(0, $total, 0);
        for ($i = 0; $i < $total; $i++) {
            if ($mineMap[$i]) continue;
            $count = 0;
            foreach (minesweeper_neighbors($i, $rows, $cols) as $next) {
                if ($mineMap[$next]) $count++;
            }
            $numbers[$i] = $count;
        }

        $opening = minesweeper_flood_open($mineMap, $numbers, $rows, $cols, $openingIndex);
        $board = [
            'difficulty' => $difficulty,
            'seed' => $seed,
            'rows' => $rows,
            'cols' => $cols,
            'mines' => $mines,
            'mine_map' => $mineMap,
            'numbers' => $numbers,
            'opening' => $opening,
        ];

        // Das Opening muss genug verdeckte sichere Felder für die drei freien
        // und zwei bezahlten Hinweise sowie einen weiteren Hinweisversuch ohne
        // Marke übrig lassen (sonst wäre die Runde fast gelöst).
        if ($safeTotal - count($opening) >= MINESWEEPER_MIN_HIDDEN_SAFE) break;
    }

    return $board ?? [
        'difficulty' => $difficulty,
        'seed' => $seed,
        'rows' => $rows,
        'cols' => $cols,
        'mines' => $mines,
        'mine_map' => array_fill(0, $total, 0),
        'numbers' => array_fill(0, $total, 0),
        'opening' => [0],
    ];
}

/** Client-Ansicht ohne Server-Metadaten. Die Minenlage wird zum Spielen gebraucht. */
function minesweeper_public_view(array $board): array
{
    $rows = (int)($board['rows'] ?? 0);
    $cols = (int)($board['cols'] ?? 0);
    $mines = (int)($board['mines'] ?? 0);
    return [
        'difficulty' => (string)($board['difficulty'] ?? ''),
        'rows' => $rows,
        'cols' => $cols,
        'mines' => $mines,
        'safe_total' => max(0, $rows * $cols - $mines),
        'mine_map' => array_values(array_map('intval', (array)($board['mine_map'] ?? []))),
        'numbers' => array_values(array_map('intval', (array)($board['numbers'] ?? []))),
        'opening' => array_values(array_map('intval', (array)($board['opening'] ?? []))),
    ];
}

/**
 * Hinweis-Zähler aus dem Sessionzustand: freie Hinweise sind auf 3 begrenzt,
 * bezahlte Hinweise werden nur erhöht, wenn eine Marke abgezogen wurde.
 *
 * @return array{free_hints_used:int,paid_hints:int,free_left:int}
 */
function minesweeper_hint_meta(array $state): array
{
    $freeUsed = max(0, min(MINESWEEPER_FREE_HINTS, (int)($state['free_hints_used'] ?? 0)));
    $paid = max(0, (int)($state['paid_hints'] ?? 0));
    return [
        'free_hints_used' => $freeUsed,
        'paid_hints'      => $paid,
        'free_left'       => max(0, MINESWEEPER_FREE_HINTS - $freeUsed),
    ];
}

/**
 * Vollständiger Sessionzustand samt Board (Meta-Felder wie free_hints_used
 * bleiben erhalten). Akzeptiert auch ein direkt gespeichertes Board.
 */
function minesweeper_full_state(?string $stateJson): ?array
{
    if ($stateJson === null || trim($stateJson) === '') return null;
    $decoded = json_decode($stateJson, true);
    if (!is_array($decoded)) return null;
    $board = isset($decoded['board']) && is_array($decoded['board']) ? $decoded['board'] : $decoded;
    if (!isset($board['rows'], $board['cols'], $board['mines'], $board['mine_map'], $board['numbers'])) {
        return null;
    }
    if (!is_array($board['mine_map']) || !is_array($board['numbers'])) return null;
    $state = $decoded;
    $state['board'] = $board;
    return $state;
}

/**
 * Wählt das erste verdeckte sichere Feld, das weder aufgedeckt noch geflaggt
 * ist. Die Clientlisten werden nur auf Indexbereich, Duplikate und
 * Überschneidung geprüft; die vollständige Wertung läuft separat.
 *
 * @return array{ok:bool,status?:int,cell?:int,error?:string}
 */
function minesweeper_pick_hint_cell(array $board, array $revealed, array $flags): array
{
    $rows = (int)($board['rows'] ?? 0);
    $cols = (int)($board['cols'] ?? 0);
    $total = $rows * $cols;
    $mineMap = array_values(array_map('intval', (array)($board['mine_map'] ?? [])));
    if ($rows <= 0 || $cols <= 0 || count($mineMap) !== $total) {
        return ['ok' => false, 'status' => 409, 'error' => 'Das Feld ist unvollständig.'];
    }

    $blocked = [];
    foreach (['Aufdeckung' => $revealed, 'Fahne' => $flags] as $word => $list) {
        if (count($list) > $total) {
            return ['ok' => false, 'status' => 422, 'error' => 'Zu viele ' . $word . 'en.'];
        }
        $own = [];
        foreach ($list as $raw) {
            if (!is_numeric($raw)) {
                return ['ok' => false, 'status' => 422, 'error' => 'Ungültige ' . $word . '.'];
            }
            $index = (int)$raw;
            if ($index < 0 || $index >= $total || isset($own[$index]) || isset($blocked[$index])) {
                return ['ok' => false, 'status' => 422, 'error' => 'Ungültige ' . $word . '.'];
            }
            $own[$index] = true;
        }
        $blocked += $own;
    }

    for ($i = 0; $i < $total; $i++) {
        if (empty($mineMap[$i]) && !isset($blocked[$i])) {
            return ['ok' => true, 'cell' => $i];
        }
    }
    return ['ok' => false, 'status' => 409, 'error' => 'Kein verdecktes sicheres Feld mehr.'];
}

/**
 * Prüft Aufdeckungen und Fahnen gegen das Serverboard.
 *
 * @return array{ok:bool,error?:string,won:bool,mine_hit:bool,revealed:int,safe_revealed:int,safe_total:int,
 *               flags:int,correct_flags:int,all_flags_correct:bool,no_flags:bool}
 */
function minesweeper_replay_validate(array $board, array $revealed, array $flags): array
{
    $rows = (int)($board['rows'] ?? 0);
    $cols = (int)($board['cols'] ?? 0);
    $mines = (int)($board['mines'] ?? 0);
    $total = $rows * $cols;
    $mineMap = array_values(array_map('intval', (array)($board['mine_map'] ?? [])));
    $safeTotal = max(0, $total - $mines);

    if ($rows <= 0 || $cols <= 0 || count($mineMap) !== $total) {
        return ['ok' => false, 'error' => 'Das Feld ist unvollständig.', 'won' => false, 'mine_hit' => false,
            'revealed' => 0, 'safe_total' => $safeTotal, 'flags' => 0, 'correct_flags' => 0,
            'all_flags_correct' => false, 'no_flags' => false];
    }
    if (count($revealed) > $total) {
        return ['ok' => false, 'error' => 'Zu viele Felder aufgedeckt.', 'won' => false, 'mine_hit' => false,
            'revealed' => 0, 'safe_total' => $safeTotal, 'flags' => 0, 'correct_flags' => 0,
            'all_flags_correct' => false, 'no_flags' => false];
    }
    if (count($flags) > $mines) {
        return ['ok' => false, 'error' => 'Zu viele Fahnen gesetzt.', 'won' => false, 'mine_hit' => false,
            'revealed' => 0, 'safe_total' => $safeTotal, 'flags' => 0, 'correct_flags' => 0,
            'all_flags_correct' => false, 'no_flags' => false];
    }

    $revealedSet = [];
    foreach ($revealed as $raw) {
        if (!is_numeric($raw)) {
            return ['ok' => false, 'error' => 'Ungültige Aufdeckung.', 'won' => false, 'mine_hit' => false,
                'revealed' => 0, 'safe_total' => $safeTotal, 'flags' => 0, 'correct_flags' => 0,
                'all_flags_correct' => false, 'no_flags' => false];
        }
        $index = (int)$raw;
        if ($index < 0 || $index >= $total || isset($revealedSet[$index])) {
            return ['ok' => false, 'error' => 'Ungültige Aufdeckung.', 'won' => false, 'mine_hit' => false,
                'revealed' => 0, 'safe_total' => $safeTotal, 'flags' => 0, 'correct_flags' => 0,
                'all_flags_correct' => false, 'no_flags' => false];
        }
        $revealedSet[$index] = true;
    }

    $flagSet = [];
    foreach ($flags as $raw) {
        if (!is_numeric($raw)) {
            return ['ok' => false, 'error' => 'Ungültige Fahne.', 'won' => false, 'mine_hit' => false,
                'revealed' => 0, 'safe_total' => $safeTotal, 'flags' => 0, 'correct_flags' => 0,
                'all_flags_correct' => false, 'no_flags' => false];
        }
        $index = (int)$raw;
        if ($index < 0 || $index >= $total || isset($flagSet[$index]) || isset($revealedSet[$index])) {
            return ['ok' => false, 'error' => 'Ungültige Fahne.', 'won' => false, 'mine_hit' => false,
                'revealed' => 0, 'safe_total' => $safeTotal, 'flags' => 0, 'correct_flags' => 0,
                'all_flags_correct' => false, 'no_flags' => false];
        }
        $flagSet[$index] = true;
    }

    $mineHit = false;
    $safeRevealed = 0;
    foreach (array_keys($revealedSet) as $index) {
        if (!empty($mineMap[$index])) {
            $mineHit = true;
        } else {
            $safeRevealed++;
        }
    }

    $correctFlags = 0;
    foreach (array_keys($flagSet) as $index) {
        if (!empty($mineMap[$index])) $correctFlags++;
    }
    $allFlagsCorrect = count($flagSet) === $mines && $correctFlags === $mines;
    $noFlags = count($flagSet) === 0;

    if ($mineHit) {
        return [
            'ok' => true, 'won' => false, 'mine_hit' => true,
            'revealed' => count($revealedSet), 'safe_revealed' => $safeRevealed, 'safe_total' => $safeTotal,
            'flags' => count($flagSet), 'correct_flags' => $correctFlags,
            'all_flags_correct' => $allFlagsCorrect, 'no_flags' => $noFlags,
        ];
    }
    if ($safeRevealed < $safeTotal) {
        return ['ok' => false, 'error' => 'Das Feld ist noch nicht geräumt.', 'won' => false, 'mine_hit' => false,
            'revealed' => count($revealedSet), 'safe_total' => $safeTotal,
            'flags' => count($flagSet), 'correct_flags' => $correctFlags,
            'all_flags_correct' => $allFlagsCorrect, 'no_flags' => $noFlags];
    }

    return [
        'ok' => true, 'won' => true, 'mine_hit' => false,
        'revealed' => count($revealedSet), 'safe_revealed' => $safeRevealed, 'safe_total' => $safeTotal,
        'flags' => count($flagSet), 'correct_flags' => $correctFlags,
        'all_flags_correct' => $allFlagsCorrect, 'no_flags' => $noFlags,
    ];
}

/** Schnellste Siege je Stufe; 0 = noch kein Sieg. */
function minesweeper_personal_bests(int $userId): array
{
    $out = ['easy' => 0, 'medium' => 0, 'hard' => 0, 'boss' => 0];
    if ($userId <= 0) return $out;
    $rows = dbq(
        'SELECT gs.difficulty, MIN(gs.score_value) AS best
           FROM game_scores gs JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ? AND g.game_key = "minesweeper" AND gs.won = 1 AND gs.assisted = 0
          GROUP BY gs.difficulty',
        [$userId]
    )->fetchAll();
    foreach ($rows as $row) {
        $key = (string)($row['difficulty'] ?? '');
        if (isset($out[$key])) $out[$key] = (int)($row['best'] ?? 0);
    }
    return $out;
}
