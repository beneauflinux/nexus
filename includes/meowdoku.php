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
    $r = intdiv($idx, $n);
    $c = $idx % $n;
    $out = [];
    if ($r > 0)     $out[] = $idx - $n;
    if ($r < $n - 1) $out[] = $idx + $n;
    if ($c > 0)     $out[] = $idx - 1;
    if ($c < $n - 1) $out[] = $idx + 1;
    return $out;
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
    $cap = max(3, (int)ceil(2.25 * $n));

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

/**
 * Rätsel erzeugen. Deterministisch für gleichen Seed und gleiche Schwierigkeit.
 * Es wird so lange neu partitioniert, bis die Lösung eindeutig ist.
 *
 * @return array{n:int,regions:int[],solution:int[]}
 */
function meowdoku_generate(string $difficulty, int $seed): array
{
    $conf = meowdoku_config($difficulty);
    $n = (int)$conf['n'];
    $rng = $seed & 0xFFFFFFFF;

    for ($layoutTry = 0; $layoutTry < 20; $layoutTry++) {
        $cols = meowdoku_star_layout($n, $rng);
        if ($cols === null) continue;

        $solution = [];
        foreach ($cols as $row => $col) $solution[] = $row * $n + $col;

        $regions = meowdoku_grow_regions($n, $cols, $rng);
        if ($regions === null) continue;
        if (meowdoku_count_solutions($n, $regions, 2) !== 1) continue;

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

/** Aktuelles Rätsel leeren; zählt als Reset und deckelt die Sterne auf 1. */
function meowdoku_reset_level(array &$level): void
{
    $level['hearts'] = MEOWDOKU_HEARTS;
    $level['crowns'] = [];
    $level['marks'] = [];
    $level['resets'] = (int)($level['resets'] ?? 0) + 1;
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
                    $level['resets'] = (int)($level['resets'] ?? 0) + 1;
                    $level['hearts'] = MEOWDOKU_HEARTS;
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
