<?php
/**
 * Gleiswerk (Connect Tracks) – Regeln, vorberechnete Rätselbank und Zugprüfung.
 *
 * Ein Rätsel ist ein einzelner, offener Gleisweg von A nach B. Jedes Gleisfeld
 * hat genau zwei Anschlüsse (A/B: einen inneren Anschluss plus den Ausgang am
 * Rand). Die Zahlen an den Kanten zählen die Gleisfelder je Reihe/Spalte.
 *
 * Die Bank wird offline mit scripts/connect-tracks-bank-build.php erzeugt und
 * auf Eindeutigkeit geprüft. Im Betrieb wird nur noch nachgeschlagen und gegen
 * die gespeicherte Lösung validiert; der Browser bekommt die Lösung nie.
 */

if (!defined('CONNECT_TRACKS_N'))       define('CONNECT_TRACKS_N', 1);
if (!defined('CONNECT_TRACKS_E'))       define('CONNECT_TRACKS_E', 2);
if (!defined('CONNECT_TRACKS_S'))       define('CONNECT_TRACKS_S', 4);
if (!defined('CONNECT_TRACKS_W'))       define('CONNECT_TRACKS_W', 8);
if (!defined('CONNECT_TRACKS_HEARTS'))  define('CONNECT_TRACKS_HEARTS', 3);
if (!defined('CONNECT_TRACKS_CLEAR_LEVELS')) define('CONNECT_TRACKS_CLEAR_LEVELS', 10);
if (!defined('CONNECT_TRACKS_MAX_LEVELS'))   define('CONNECT_TRACKS_MAX_LEVELS', 60);
if (!defined('CONNECT_TRACKS_MAX_POINTS'))   define('CONNECT_TRACKS_MAX_POINTS', 450);

/** Alle vier Himmelsrichtungen: Bit => [Zeilen-Delta, Spalten-Delta, Gegenbit]. */
function connect_tracks_dirs(): array
{
    static $dirs = [
        CONNECT_TRACKS_N => [-1, 0, CONNECT_TRACKS_S],
        CONNECT_TRACKS_E => [0, 1, CONNECT_TRACKS_W],
        CONNECT_TRACKS_S => [1, 0, CONNECT_TRACKS_N],
        CONNECT_TRACKS_W => [0, -1, CONNECT_TRACKS_E],
    ];
    return $dirs;
}

/** Gegenrichtung eines Bits. */
function connect_tracks_opposite(int $bit): int
{
    $dirs = connect_tracks_dirs();
    return (int)($dirs[$bit][2] ?? 0);
}

/** Anzahl gesetzter Bits (0..4). */
function connect_tracks_popcount(int $mask): int
{
    $count = 0;
    foreach (connect_tracks_dirs() as $bit => $_) {
        if ($mask & $bit) $count++;
    }
    return $count;
}

/** Nachbarzelle in einer Richtung; -1, wenn außerhalb. */
function connect_tracks_neighbor(int $cell, int $bit, int $n): int
{
    $dirs = connect_tracks_dirs();
    if (!isset($dirs[$bit])) return -1;
    $r = intdiv($cell, $n) + $dirs[$bit][0];
    $c = ($cell % $n) + $dirs[$bit][1];
    if ($r < 0 || $r >= $n || $c < 0 || $c >= $n) return -1;
    return $r * $n + $c;
}

/** Öffnung(en) zum Spielfeldrand (0 im Inneren, ein oder zwei Bits in Ecken). */
function connect_tracks_outside_bit(int $cell, int $n): int
{
    $r = intdiv($cell, $n);
    $c = $cell % $n;
    $mask = 0;
    if ($r === 0) $mask |= CONNECT_TRACKS_N;
    if ($c === $n - 1) $mask |= CONNECT_TRACKS_E;
    if ($r === $n - 1) $mask |= CONNECT_TRACKS_S;
    if ($c === 0) $mask |= CONNECT_TRACKS_W;
    return $mask;
}

/** Ist die Zelle ein Randfeld? */
function connect_tracks_is_border(int $cell, int $n): bool
{
    $r = intdiv($cell, $n);
    $c = $cell % $n;
    return $r === 0 || $c === 0 || $r === $n - 1 || $c === $n - 1;
}

/** Ist die Zelle eine Ecke? */
function connect_tracks_is_corner(int $cell, int $n): bool
{
    $r = intdiv($cell, $n);
    $c = $cell % $n;
    return ($r === 0 || $r === $n - 1) && ($c === 0 || $c === $n - 1);
}

/** Sind zwei Zellen orthogonal benachbart? */
function connect_tracks_adjacent(int $a, int $b, int $n): bool
{
    if ($a === $b) return false;
    $ar = intdiv($a, $n); $ac = $a % $n;
    $br = intdiv($b, $n); $bc = $b % $n;
    return abs($ar - $br) + abs($ac - $bc) === 1;
}

/** Bit für die Richtung von $from nach $to (0, wenn nicht benachbart). */
function connect_tracks_bit_between(int $from, int $to, int $n): int
{
    if (!connect_tracks_adjacent($from, $to, $n)) return 0;
    $fr = intdiv($from, $n); $fc = $from % $n;
    $tr = intdiv($to, $n); $tc = $to % $n;
    if ($tr === $fr - 1) return CONNECT_TRACKS_N;
    if ($tc === $fc + 1) return CONNECT_TRACKS_E;
    if ($tr === $fr + 1) return CONNECT_TRACKS_S;
    return CONNECT_TRACKS_W;
}

/** Levelgröße je Schwierigkeit (4→8, 5→10, 6→12). */
function connect_tracks_size_for_level(string $difficulty, int $level): int
{
    $level = max(1, $level);
    if ($difficulty === 'easy') {
        return min(8, 4 + intdiv($level - 1, 4));
    }
    if ($difficulty === 'hard') {
        return min(12, 6 + intdiv($level - 1, 2));
    }
    return min(10, 5 + intdiv($level - 1, 3));
}

/** Deterministischer Seed je Level. */
function connect_tracks_level_seed(int $seed, int $level): int
{
    $x = ($seed & 0xFFFFFFFF) ^ ((($level + 1) * 0x9E3779B9) & 0xFFFFFFFF);
    $x ^= ($x >> 16);
    $x = ($x * 0x7FEB352D) & 0xFFFFFFFF;
    $x ^= ($x >> 15);
    return $x & 0xFFFFFFFF;
}

/**
 * Bank laden und nach Größe/ID indexieren. Wird erst beim ersten Zugriff
 * geladen, damit normale Seiten nicht die komplette Bank einlesen.
 *
 * @return array{all:array,by_size:array<int,array>,by_id:array<int,array>}
 */
function connect_tracks_bank(): array
{
    static $bank = null;
    if ($bank !== null) return $bank;

    $file = __DIR__ . '/connect_tracks_bank.php';
    $rows = is_file($file) ? require $file : [];
    if (!is_array($rows)) $rows = [];

    $bySize = [];
    $byId = [];
    foreach ($rows as $puzzle) {
        if (!is_array($puzzle) || empty($puzzle['size']) || !isset($puzzle['solution'])) continue;
        $size = (int)$puzzle['size'];
        $id = (int)($puzzle['id'] ?? 0);
        $bySize[$size][] = $puzzle;
        $byId[$id] = $puzzle;
    }
    ksort($bySize);
    $bank = ['all' => $rows, 'by_size' => $bySize, 'by_id' => $byId];
    return $bank;
}

/** Rätsel einer Größe (mit Fallback auf die nächstkleinere vorhandene Größe). */
function connect_tracks_pool(int $size): array
{
    $bank = connect_tracks_bank();
    if (!empty($bank['by_size'][$size])) return $bank['by_size'][$size];
    $best = null;
    foreach ($bank['by_size'] as $s => $pool) {
        if ($s <= $size) $best = $pool;
    }
    return $best ?? ($bank['all'] ?? []);
}

/** Rätsel für ein Level aus Seed + Schwierigkeit. */
function connect_tracks_puzzle_for_level(int $seed, string $difficulty, int $level): ?array
{
    $size = connect_tracks_size_for_level($difficulty, $level);
    $pool = connect_tracks_pool($size);
    if (!$pool) return null;
    $pick = connect_tracks_level_seed($seed, $level) % count($pool);
    $puzzle = $pool[$pick];
    $puzzle['size'] = (int)$puzzle['size'];
    return $puzzle;
}

/** Rätsel anhand der ID. */
function connect_tracks_puzzle_by_id(int $id): ?array
{
    $bank = connect_tracks_bank();
    return $bank['by_id'][$id] ?? null;
}

/** Öffentliche Rätseldaten ohne Lösung. */
function connect_tracks_public_puzzle(array $puzzle): array
{
    $n = (int)$puzzle['size'];
    $givens = [];
    foreach (($puzzle['givens'] ?? []) as $cell => $mask) {
        $givens[] = ['cell' => (int)$cell, 'mask' => (int)$mask];
    }
    return [
        'id'          => (int)$puzzle['id'],
        'size'        => $n,
        'a'           => (int)$puzzle['a'],
        'b'           => (int)$puzzle['b'],
        'a_out'       => connect_tracks_outside_bit((int)$puzzle['a'], $n),
        'b_out'       => connect_tracks_outside_bit((int)$puzzle['b'], $n),
        'rows'        => array_values(array_map('intval', $puzzle['rows'])),
        'cols'        => array_values(array_map('intval', $puzzle['cols'])),
        'givens'      => $givens,
        'given_count' => count($givens),
    ];
}

/** Neuen Rundenstatus aus dem Session-Meta bauen. */
function connect_tracks_init_state(array $meta, string $difficulty): array
{
    $seed = (int)($meta['seed'] ?? random_int(0, 4294967295));
    $daily = isset($meta['daily']) && is_string($meta['daily']) && $meta['daily'] !== ''
        ? $meta['daily'] : null;
    $dailyLevels = max(1, (int)($meta['daily_levels'] ?? 3));

    return [
        'seed'             => $seed & 0xFFFFFFFF,
        'difficulty'       => valid_difficulty($difficulty) ? $difficulty : 'medium',
        'level'            => 1,
        'board'            => [],
        'hearts'           => CONNECT_TRACKS_HEARTS,
        'level_mistakes'   => 0,
        'level_resets'     => 0,
        'total_mistakes'   => 0,
        'total_resets'     => 0,
        'solved'           => [],
        'puzzle_id'        => null,
        'last_move'        => null,
        'awarded_points'   => 0,
        'awarded_xp'       => 0,
        'daily'            => $daily,
        'daily_levels'     => $dailyLevels,
        'level_started_at' => time(),
    ];
}

/** State aus game_sessions.state_json; null, wenn es keine Gleiswerk-Runde ist. */
function connect_tracks_state(?string $stateJson): ?array
{
    if (!$stateJson) return null;
    $state = json_decode($stateJson, true);
    if (!is_array($state) || !isset($state['seed'], $state['level'], $state['solved'])
        || !is_array($state['solved'])) {
        return null;
    }
    return $state;
}

/**
 * Vollständigen Rundenstatus aus einer Session lesen. Eine frisch gestartete
 * Session enthält zunächst nur den Seed (und ggf. die Daily-Marke); daraus
 * wird der State beim ersten Levelabruf gebaut. Das hält den Start billig
 * und funktioniert für normale Runden und für Daily-Sessions gleich.
 */
function connect_tracks_session_state(array $session): ?array
{
    $state = connect_tracks_state($session['state_json'] ?? null);
    if ($state !== null) return $state;

    $meta = json_decode((string)($session['state_json'] ?? ''), true);
    if (!is_array($meta) || !isset($meta['seed'])) return null;
    return connect_tracks_init_state($meta, (string)($session['difficulty'] ?? 'medium'));
}

/**
 * Aktive Gleiswerk-Session zum Token laden (innerhalb der Transaktion).
 *
 * @return array{ok:bool,status?:int,error?:string,session?:array}
 */
function connect_tracks_load_session(PDO $pdo, string $token, int $userId, bool $allowFinished = false): array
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
    if ((string)$session['game_key'] !== 'connect-tracks') {
        return ['ok' => false, 'status' => 400, 'error' => 'Diese Spielsitzung gehört nicht zu Gleiswerk.'];
    }
    $status = (string)$session['status'];
    if ($status !== 'active' && !($allowFinished && $status === 'finished')) {
        return ['ok' => false, 'status' => 409, 'error' => 'Diese Spielsitzung ist bereits abgeschlossen.'];
    }
    return ['ok' => true, 'session' => $session];
}

/** Öffentliche Level-Ansicht inklusive Spielerbrett. */
function connect_tracks_level_payload(array $state, array $puzzle, array $session): array
{
    $solved = count($state['solved'] ?? []);
    $isDaily = !empty($state['daily']);
    $elapsed = max(0, time() - strtotime((string)($session['started_at'] ?? 'now')));
    return [
        'ok'            => true,
        'puzzle'        => connect_tracks_public_puzzle($puzzle),
        'board'         => (object)($state['board'] ?? []),
        'hearts'        => (int)($state['hearts'] ?? CONNECT_TRACKS_HEARTS),
        'level'         => (int)($state['level'] ?? 1),
        'solved_levels' => $solved,
        'mistakes'      => (int)($state['level_mistakes'] ?? 0),
        'resets'        => (int)($state['level_resets'] ?? 0),
        'elapsed'       => $elapsed,
        'daily'         => $isDaily,
        'daily_levels'  => $isDaily ? max(1, (int)($state['daily_levels'] ?? 3)) : null,
        'mistakes_total'=> (int)($state['total_mistakes'] ?? 0),
        'resets_total'  => (int)($state['total_resets'] ?? 0),
    ];
}

/** Brett enthält die vollständige Lösung? Nur Spielerfelder, Givens sind fix. */
function connect_tracks_board_solved(array $puzzle, array $board): bool
{
    $solution = $puzzle['solution'] ?? [];
    $givens = $puzzle['givens'] ?? [];
    foreach ($solution as $cell => $mask) {
        if (isset($givens[$cell])) continue;
        if (!isset($board[$cell]) || (int)$board[$cell] !== (int)$mask) return false;
    }
    foreach ($board as $cell => $mask) {
        if (!isset($solution[$cell])) return false;
    }
    return true;
}

/** Rundenpunkte, zentral auf CONNECT_TRACKS_MAX_POINTS (450) begrenzt. */
function connect_tracks_round_points(int $points): int
{
    return max(0, min(CONNECT_TRACKS_MAX_POINTS, $points));
}

/**
 * Mindestdauer pro Rätsel in Sekunden.
 *
 * Skaliert mit der Brettgröße (4×4: 2 s, 12×12: 12 s). Ein zu schnell
 * gelöstes Rätsel gilt als unplausibel und bringt keine Punkte; spätere
 * Rätsel bleiben weiterhin wertbar.
 */
function connect_tracks_min_level_seconds(int $size): int
{
    $size = max(4, min(12, $size));
    return max(2, intdiv($size * $size, 12));
}

/** Punkte für ein gelöstes Rätsel. */
function connect_tracks_level_points(int $size, int $mistakes): int
{
    $base = [
        4 => 8, 5 => 10, 6 => 12, 7 => 15, 8 => 18, 9 => 22,
        10 => 26, 11 => 30, 12 => 35,
    ];
    $points = (int)($base[$size] ?? 10);
    // Der Plan nennt den Fehler-Bonus, nicht den Reset: Ein Reset ohne
    // Fehler soll den +5-Bonus daher nicht entfernen.
    if ($mistakes === 0) $points += 5;
    return $points;
}

/**
 * Zugfolge anwenden. Reine Funktion auf dem State (ohne DB).
 *
 * @param array $cells Liste aus ['cell'=>int,'mask'=>int]
 * @return array{ok:bool,error?:string,wrong:bool,wrong_cell:?int,reset:bool,hearts:int,solved:bool,board:array}
 */
function connect_tracks_apply_cells(array &$state, array $puzzle, array $cells, string $action = 'set'): array
{
    $n = (int)$puzzle['size'];
    $givens = $puzzle['givens'] ?? [];
    $solution = $puzzle['solution'] ?? [];
    $board = is_array($state['board'] ?? null) ? $state['board'] : [];
    $hearts = (int)($state['hearts'] ?? CONNECT_TRACKS_HEARTS);

    $result = [
        'ok' => true, 'wrong' => false, 'wrong_cell' => null,
        'reset' => false, 'hearts' => $hearts, 'solved' => false, 'board' => $board,
    ];

    if ($action === 'reset') {
        $state['board'] = [];
        $state['hearts'] = CONNECT_TRACKS_HEARTS;
        $state['level_resets'] = (int)($state['level_resets'] ?? 0) + 1;
        $state['total_resets'] = (int)($state['total_resets'] ?? 0) + 1;
        $result['reset'] = true;
        $result['hearts'] = CONNECT_TRACKS_HEARTS;
        $result['board'] = [];
        return $result;
    }

    if ($action === 'clear') {
        foreach ($cells as $item) {
            $cell = (int)($item['cell'] ?? -1);
            if ($cell < 0 || $cell >= $n * $n || isset($givens[$cell])) continue;
            unset($board[$cell]);
        }
        $state['board'] = $board;
        $result['board'] = $board;
        return $result;
    }

    if (count($cells) > $n * $n) {
        return ['ok' => false, 'error' => 'Zu viele Felder auf einmal.'] + $result;
    }

    foreach ($cells as $item) {
        $cell = (int)($item['cell'] ?? -1);
        $mask = (int)($item['mask'] ?? 0);
        if ($cell < 0 || $cell >= $n * $n || $mask < 0 || $mask > 15 || connect_tracks_popcount($mask) > 2) {
            return ['ok' => false, 'error' => 'Ungültiges Feld.'] + $result;
        }
        if (isset($givens[$cell])) {
            // Vorgegebene Gleise sind fix; ein Tipp darauf ist kein Fehler.
            continue;
        }
        $solutionMask = (int)($solution[$cell] ?? 0);
        $isWrong = $solutionMask === 0 || ($mask & ~$solutionMask) !== 0;
        if ($isWrong) {
            $hearts--;
            $state['total_mistakes'] = (int)($state['total_mistakes'] ?? 0) + 1;
            $state['level_mistakes'] = (int)($state['level_mistakes'] ?? 0) + 1;
            $result['wrong'] = true;
            $result['wrong_cell'] = $cell;
            $result['hearts'] = max(0, $hearts);
            if ($hearts <= 0) {
                // Dritter Fehler: das aktuelle Rätsel beginnt von vorn.
                $state['board'] = [];
                $state['hearts'] = CONNECT_TRACKS_HEARTS;
                $state['level_resets'] = (int)($state['level_resets'] ?? 0) + 1;
                $state['total_resets'] = (int)($state['total_resets'] ?? 0) + 1;
                $result['reset'] = true;
                $result['hearts'] = CONNECT_TRACKS_HEARTS;
                $result['board'] = [];
                return $result;
            }
            $state['hearts'] = $hearts;
            $state['board'] = $board;
            $result['board'] = $board;
            return $result;
        }
        $board[$cell] = $mask;
    }

    $state['board'] = $board;
    $state['hearts'] = $hearts;
    $result['hearts'] = $hearts;
    $result['board'] = $board;
    $result['solved'] = connect_tracks_board_solved($puzzle, $board);
    return $result;
}

/**
 * Ein gelöstes Rätsel verbuchen und das nächste Level vorbereiten.
 *
 * @return array{complete:bool,summary:array}
 */
function connect_tracks_finalize_level(array &$state, array $puzzle, array $session): array
{
    $size = (int)$puzzle['size'];
    $level = (int)$state['level'];
    $startedAt = (int)($state['level_started_at'] ?? 0);
    if ($startedAt <= 0) {
        $startedAt = strtotime((string)($session['started_at'] ?? 'now')) ?: time();
    }
    $seconds = max(0, time() - $startedAt);
    $mistakes = (int)($state['level_mistakes'] ?? 0);
    $resets = (int)($state['level_resets'] ?? 0);
    // Zeitprüfung pro Rätsel: Zu schnelle Lösungen bringen keine Punkte,
    // blockieren aber keine späteren Rätsel.
    $minSeconds = connect_tracks_min_level_seconds($size);
    $plausible = $seconds >= $minSeconds;
    $points = $plausible ? connect_tracks_level_points($size, $mistakes) : 0;

    $entry = [
        'level'     => $level,
        'size'      => $size,
        'id'        => (int)$puzzle['id'],
        'seconds'   => $seconds,
        'mistakes'  => $mistakes,
        'resets'    => $resets,
        'points'    => $points,
        'plausible' => $plausible,
    ];
    $state['solved'][] = $entry;

    $state['level'] = $level + 1;
    $state['board'] = [];
    $state['hearts'] = CONNECT_TRACKS_HEARTS;
    $state['level_mistakes'] = 0;
    $state['level_resets'] = 0;
    $state['level_started_at'] = time();
    $state['puzzle_id'] = null;
    $state['last_move'] = null;

    $summary = connect_tracks_summary($state);
    $isDaily = !empty($state['daily']);
    $complete = $level >= CONNECT_TRACKS_MAX_LEVELS
        || ($isDaily && count($state['solved']) >= max(1, (int)($state['daily_levels'] ?? 3)));

    return ['complete' => $complete, 'summary' => $summary];
}

/** Zusammenfassung einer Runde. */
function connect_tracks_summary(array $state): array
{
    $solved = is_array($state['solved'] ?? null) ? $state['solved'] : [];
    $count = count($solved);
    $plausible = 0;
    $points = 0;
    foreach ($solved as $entry) {
        if (!empty($entry['plausible'])) {
            $plausible++;
            $points += (int)($entry['points'] ?? 0);
        }
    }
    $points = connect_tracks_round_points($points);
    $mistakes = (int)($state['total_mistakes'] ?? 0);
    $resets = (int)($state['total_resets'] ?? 0);
    return [
        'solved'     => $count,
        'plausible'  => $plausible,
        'points'     => $points,
        'mistakes'   => $mistakes,
        'resets'     => $resets,
        // „Perfect“ ist die Achievement-Bedingung: alle gelösten Rätsel
        // plausibel, kein Fehler und kein Reset.
        'perfect'    => $plausible > 0 && $plausible === $count
            && $mistakes === 0 && $resets === 0,
    ];
}
