<?php
/**
 * Blockfill – serverseitige Level und Zugprüfung.
 * ============================================================================
 * Der Server erzeugt die Level aus einem Seed der Spielsession und speichert
 * sie in game_sessions.state_json. Der Client bekommt nur das jeweilige Level
 * (Felder, Start, Lösung für Hinweise) und zeichnet die Linie.
 *
 * Beim Abschluss sendet er je Level die gezeichnete Linie. Der Server prüft,
 * dass die Linie am Start beginnt, alle Felder genau einmal berührt, nie
 * springt und in einer Sackgasse endet. Levelzahl und Züge stammen daraus.
 *
 * Hinweise laufen über api/blockfill-hint.php: jeder Hinweis wird pro Level
 * serverseitig gezählt. Die Sterne entstehen ausschließlich aus diesen Zählern
 * (3 ohne Hinweis, 2 bei höchstens zwei, 1 sonst) – der Lösungsweg wird dem
 * Client nicht mehr mitgeliefert.
 *
 * RNG: mulberry32 (rng2048_next) – deterministisch pro Seed und Level.
 */

require_once __DIR__ . '/game2048.php'; // rng2048_next (mulberry32)

if (!defined('BLOCKFILL_MAX_LEVELS')) define('BLOCKFILL_MAX_LEVELS', 200);

/** Feldgrößen und Pfadlängen je Schwierigkeit (wie im Client). */
function blockfill_config(string $difficulty): array
{
    return [
        'easy'   => ['n' => 6, 'min' => 16, 'max' => 22],
        'medium' => ['n' => 7, 'min' => 24, 'max' => 30],
        'hard'   => ['n' => 8, 'min' => 32, 'max' => 40],
    ][$difficulty] ?? ['n' => 7, 'min' => 24, 'max' => 30];
}

/** Nachbarfelder in fester Reihenfolge (oben, unten, links, rechts). */
function blockfill_neighbors(int $idx, int $n): array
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

function blockfill_adjacent(int $a, int $b, int $n): bool
{
    return abs(intdiv($a, $n) - intdiv($b, $n)) + abs(($a % $n) - ($b % $n)) === 1;
}

function blockfill_shape_degree(int $idx, array $set, int $n): int
{
    $d = 0;
    foreach (blockfill_neighbors($idx, $n) as $ni) {
        if (!empty($set[$ni])) $d++;
    }
    return $d;
}

function blockfill_used_neighbors(int $idx, array $used, int $n): int
{
    $d = 0;
    foreach (blockfill_neighbors($idx, $n) as $ni) {
        if (!empty($used[$ni])) $d++;
    }
    return $d;
}

/** Neues Feld, das im fertigen Shape nur an $idx grenzt (Sackgasse). */
function blockfill_terminal_step(int $idx, array $used, int $n): int
{
    foreach (blockfill_neighbors($idx, $n) as $t) {
        if (!empty($used[$t])) continue;
        $other = 0;
        foreach (blockfill_neighbors($t, $n) as $ni) {
            if ($ni !== $idx && !empty($used[$ni])) $other++;
        }
        if ($other === 0) return $t;
    }
    return -1;
}

/** Selbstvermeidender Zufallsweg – die besuchten Felder sind das Level. */
function blockfill_build_walk(array $conf, int &$rng): ?array
{
    $n = (int)$conf['n'];
    $total = $n * $n;
    $target = (int)$conf['min'] + (int)floor(rng2048_next($rng) * ((int)$conf['max'] - (int)$conf['min'] + 1));

    for ($restart = 0; $restart < 8; $restart++) {
        $used = array_fill(0, $total, 0);
        $cell = (int)floor(rng2048_next($rng) * $total);
        $path = [$cell];
        $used[$cell] = 1;

        for ($step = 0; $step < $total * 5; $step++) {
            $len = count($path);

            // Natürliches Ende: nur der Vorgänger grenzt noch an.
            if ($len >= $target && blockfill_used_neighbors($cell, $used, $n) === 1) {
                return $path;
            }

            // Gezielter Endschritt in eine neue Sackgasse.
            if ($len >= (int)$conf['min']) {
                $term = blockfill_terminal_step($cell, $used, $n);
                if ($term !== -1 && $len >= $target - 1) {
                    $path[] = $term;
                    return $path;
                }
            }

            if ($len >= (int)$conf['max'] + 8) break;

            $options = [];
            foreach (blockfill_neighbors($cell, $n) as $ni) {
                if (empty($used[$ni])) $options[] = $ni;
            }
            if (!$options) break;

            // Gewichtet: snaky Wege bevorzugen, enge 2×2-Knoten meiden.
            $weights = [];
            $totalWeight = 0.0;
            foreach ($options as $ni) {
                $around = blockfill_used_neighbors($ni, $used, $n);
                $w = 1.2;
                if ($around === 1)      $w = 1.4;
                elseif ($around === 2)  $w = 0.7;
                elseif ($around >= 3)   $w = 0.15;
                $totalWeight += $w;
                $weights[] = [$ni, $w];
            }

            $pick = rng2048_next($rng) * $totalWeight;
            $next = $weights[0][0];
            foreach ($weights as [$ni, $w]) {
                $pick -= $w;
                if ($pick <= 0) { $next = $ni; break; }
            }

            $cell = $next;
            $used[$cell] = 1;
            $path[] = $cell;
        }
    }
    return null;
}

/** Notfall: gerade Linie ist immer lösbar. */
function blockfill_line_fallback(array $conf, int &$rng): array
{
    $n = (int)$conf['n'];
    $len = min((int)$conf['min'], $n);
    $row = (int)floor(rng2048_next($rng) * $n);
    $maxStart = $n - $len;
    $c0 = $maxStart > 0 ? (int)floor(rng2048_next($rng) * ($maxStart + 1)) : 0;

    $path = [];
    for ($i = 0; $i < $len; $i++) $path[] = $row * $n + $c0 + $i;
    return $path;
}

/** Sackgassen und Kreuzungen eines Shapes zählen. */
function blockfill_analyze(array $path, int $n): array
{
    $set = array_fill(0, $n * $n, false);
    foreach ($path as $idx) $set[$idx] = true;

    $deadEnds = 0;
    $branches = 0;
    foreach ($path as $idx) {
        $d = blockfill_shape_degree($idx, $set, $n);
        if ($d === 1) $deadEnds++;
        if ($d >= 3) $branches++;
    }
    return ['set' => $set, 'deadEnds' => $deadEnds, 'branches' => $branches];
}

/** Level aus Seed erzeugen (gleicher Seed + Schwierigkeit = gleiches Level). */
function blockfill_generate(string $difficulty, int $seed): array
{
    $conf = blockfill_config($difficulty);
    $n = (int)$conf['n'];
    $rng = $seed & 0xFFFFFFFF;

    $best = null;
    $bestScore = -1;

    for ($attempt = 0; $attempt < 60; $attempt++) {
        $path = blockfill_build_walk($conf, $rng);
        if (!$path) continue;
        if (count($path) < (int)$conf['min'] - 2) continue;

        $info = blockfill_analyze($path, $n);
        $end = $path[count($path) - 1];
        $start = $path[0];

        if (blockfill_shape_degree($end, $info['set'], $n) !== 1) {
            // Ende ist keine Sackgasse → Weg andersherum prüfen.
            if (blockfill_shape_degree($start, $info['set'], $n) !== 1) continue;
            $path = array_reverse($path);
        }

        $score = count($path) + $info['deadEnds'] * 4 + $info['branches'] * 2;
        if ($score > $bestScore) {
            $best = $path;
            $bestScore = $score;
        }
        if (count($path) >= (int)$conf['min'] && $info['deadEnds'] >= 3 && count($path) <= (int)$conf['max']) {
            break;
        }
    }

    $final = $best ?? blockfill_line_fallback($conf, $rng);
    $info = blockfill_analyze($final, $n);
    if (blockfill_shape_degree($final[count($final) - 1], $info['set'], $n) !== 1) {
        $reversed = array_reverse($final);
        $infoRev = blockfill_analyze($reversed, $n);
        if (blockfill_shape_degree($reversed[count($reversed) - 1], $infoRev['set'], $n) === 1) {
            $final = $reversed;
        } else {
            $final = blockfill_line_fallback($conf, $rng);
        }
    }

    return [
        'n'     => $n,
        'start' => $final[0],
        'path'  => array_values($final),
    ];
}

/** Seed für ein einzelnes Level aus dem Runden-Seed ableiten. */
function blockfill_level_seed(int $seed, int $level): int
{
    return ($seed + $level * 0x9E3779B9) & 0xFFFFFFFF;
}

/**
 * Linie prüfen: Start, lückenlos, jedes Feld genau einmal, Ende in Sackgasse.
 * @param array $level {n, start, path}
 * @return string|null Fehlermeldung oder null
 */
function blockfill_check_stroke(array $level, $stroke): ?string
{
    $n = (int)($level['n'] ?? 0);
    $cells = isset($level['path']) && is_array($level['path']) ? array_map('intval', $level['path']) : [];
    if ($n < 4 || $n > 10 || !$cells) return 'Leveldaten ungültig';

    $set = array_fill(0, $n * $n, false);
    foreach ($cells as $c) {
        if ($c < 0 || $c >= $n * $n) return 'Leveldaten ungültig';
        $set[$c] = true;
    }

    if (!is_array($stroke) || !$stroke) return 'Linie fehlt';
    if (count($stroke) !== count($cells)) return 'Linie deckt nicht alle Felder ab';

    $seen = [];
    $prev = -1;
    foreach (array_values($stroke) as $k => $raw) {
        if (!is_numeric($raw)) return 'Ungültige Linie';
        $idx = (int)$raw;
        if ($idx < 0 || $idx >= $n * $n || empty($set[$idx])) return 'Feld gehört nicht zum Level';
        if (isset($seen[$idx])) return 'Feld wurde doppelt gezeichnet';

        if ($k === 0) {
            if ($idx !== (int)$level['start']) return 'Linie beginnt nicht am Startfeld';
        } elseif (!blockfill_adjacent($prev, $idx, $n)) {
            return 'Linie ist unterbrochen';
        }

        $seen[$idx] = true;
        $prev = $idx;
    }

    if (blockfill_shape_degree($prev, $set, $n) !== 1) {
        return 'Linie endet nicht in einer Sackgasse';
    }
    return null;
}

/**
 * Eingereichte Level gegen die gespeicherten Server-Level prüfen.
 *
 * Sterne entstehen nicht hier, sondern aus den serverseitig gezählten
 * Hinweisen (blockfill_stars()) – der Client kann sie nicht beeinflussen.
 *
 * @param array $stored levels aus game_sessions.state_json (Index 0 = Level 1)
 * @param array $entries [{level, path}]
 * @return array{ok:bool,error?:string,levels?:int,moves?:int}
 */
function blockfill_replay(array $stored, array $entries): array
{
    $count = count($entries);
    if ($count < 1) return ['ok' => false, 'error' => 'Keine Level eingereicht'];
    if ($count > count($stored)) {
        return ['ok' => false, 'error' => 'Es wurden Level eingereicht, die der Server nicht geliefert hat'];
    }

    $moves = 0;
    foreach (array_values($entries) as $i => $entry) {
        $levelNo = $i + 1;
        if (!is_array($entry)) return ['ok' => false, 'error' => 'Ungültige Leveldaten'];

        if ((int)($entry['level'] ?? 0) !== $levelNo) {
            return ['ok' => false, 'error' => 'Level ' . $levelNo . ' fehlt oder ist vertauscht'];
        }

        $level = $stored[$i] ?? null;
        if (!is_array($level)) {
            return ['ok' => false, 'error' => 'Level ' . $levelNo . ' wurde nicht vom Server geliefert'];
        }

        $err = blockfill_check_stroke($level, $entry['path'] ?? null);
        if ($err !== null) {
            return ['ok' => false, 'error' => 'Level ' . $levelNo . ': ' . $err];
        }

        $moves += max(0, count($level['path']) - 1);
    }

    return ['ok' => true, 'levels' => $count, 'moves' => $moves];
}

/** Sterne für ein Level aus den serverseitig gezählten Hinweisen. */
function blockfill_stars(int $hints): int
{
    return $hints <= 0 ? 3 : ($hints <= 2 ? 2 : 1);
}

/** Seed und Level aus game_sessions.state_json lesen (null = keine Server-Runde). */
function blockfill_state(?string $stateJson): ?array
{
    if (!$stateJson) return null;
    $decoded = json_decode($stateJson, true);
    if (!is_array($decoded) || !isset($decoded['seed']) || !is_array($decoded['levels'] ?? null)) return null;
    return $decoded;
}

/**
 * Aktive Blockfill-Session zum Token laden (innerhalb der Transaktion des Aufrufers).
 *
 * @return array{ok:bool,status?:int,error?:string,session?:array}
 */
function blockfill_load_session(PDO $pdo, string $token, int $userId): array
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
    if ($session['game_key'] !== 'blockfill') {
        return ['ok' => false, 'status' => 400, 'error' => 'Diese Spielsitzung gehört nicht zu Blockfill.'];
    }
    if ($session['status'] !== 'active') {
        return ['ok' => false, 'status' => 409, 'error' => 'Diese Spielsitzung ist bereits abgeschlossen.'];
    }
    return ['ok' => true, 'session' => $session];
}

/**
 * Nächsten Lösungsschritt für eine angefangene Linie bestimmen.
 *
 * @return array{ok:bool,error?:string,cell?:int}
 */
function blockfill_hint_step(array $level, $path): array
{
    $solution = isset($level['path']) && is_array($level['path']) ? array_map('intval', $level['path']) : [];
    if (!$solution) return ['ok' => false, 'error' => 'Leveldaten ungültig.'];
    if (!is_array($path) || !$path) return ['ok' => false, 'error' => 'Linie fehlt.'];

    $drawn = [];
    foreach ($path as $raw) {
        if (!is_numeric($raw)) return ['ok' => false, 'error' => 'Ungültige Linie.'];
        $drawn[] = (int)$raw;
    }
    if (count($drawn) >= count($solution)) {
        return ['ok' => false, 'error' => 'Das Level ist bereits vollständig.'];
    }
    foreach ($drawn as $k => $idx) {
        if ($solution[$k] !== $idx) {
            return ['ok' => false, 'error' => 'Keine Lösung von hier – nimm zuerst Züge zurück.'];
        }
    }
    return ['ok' => true, 'cell' => $solution[count($drawn)]];
}
