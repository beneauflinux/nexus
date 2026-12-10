<?php
/**
 * Snake – deterministische Server-Simulation.
 * ============================================================================
 * Der Client bekommt beim Start einen Seed. Bewegung, Futter, Wachstum und
 * Kollisionen entstehen ausschließlich aus diesem Seed und den aufgezeichneten
 * Richtungswechseln. Der Client sendet niemals eine Punktzahl, sondern nur
 * seine Richtungswechsel als Tick + Richtung.
 *
 * Determinismus: feste Züge (Ticks), Ganzzahl-Gitter und dieselbe
 * mulberry32-Reihe wie der Client. Das Futter wird aus den freien Zellen in
 * Zeilen-Reihenfolge (y von 0 bis rows-1, x von 0 bis cols-1) gezogen.
 */

require_once __DIR__ . '/game2048.php'; // rng2048_next (mulberry32)

/** Schwierigkeitsgrade; nur Abweichungen vom Normalmaß stehen hier. */
function snake_difficulties(): array
{
    return [
        'easy'   => ['tps' => 6],
        'medium' => ['tps' => 8],
        'hard'   => ['tps' => 10],
        // Boss: schneller, feste Hindernisse, 20 Futter bezwingen ihn.
        // Die Runde läuft danach endlos weiter; 100 Futter sind die Meistermarke.
        'boss'   => [
            'tps' => 12,
            'obstacles' => [
                [4, 6], [5, 6], [4, 7], [5, 7],
                [12, 6], [13, 6], [12, 7], [13, 7],
                [4, 18], [5, 18], [4, 19], [5, 19],
                [12, 18], [13, 18], [12, 19], [13, 19],
            ],
            'boss_target' => 20,
            'boss_elite' => 100,
            'max_ticks' => 36000,
        ],
    ];
}

/** Punktefaktor je Stufe. */
function snake_points_factor(string $difficulty): float
{
    return ['easy' => 0.8, 'hard' => 1.25, 'boss' => 1.5][$difficulty] ?? 1.0;
}

/** Persönliche Bestwerte je Stufe aus den serverseitig geprüften Runden. */
function snake_personal_bests(int $userId): array
{
    $bests = ['easy' => 0, 'medium' => 0, 'hard' => 0, 'boss' => 0];
    $rows = dbq(
        "SELECT gs.difficulty, MAX(gs.score_value) AS best
           FROM game_scores gs
           JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ? AND g.game_key = 'snake'
          GROUP BY gs.difficulty",
        [$userId]
    )->fetchAll();

    foreach ($rows as $row) {
        $difficulty = (string)($row['difficulty'] ?? '');
        if (isset($bests[$difficulty])) {
            $bests[$difficulty] = max($bests[$difficulty], (int)($row['best'] ?? 0));
        }
    }

    return $bests;
}

/** Spielkonstanten für Client und Replay. */
function snake_config(?string $difficulty = null): array
{
    $grades = snake_difficulties();
    $d = ($difficulty !== null && isset($grades[$difficulty])) ? $difficulty : 'medium';

    return array_merge([
        'cols'        => 18,
        'rows'        => 26,
        'start_x'     => 9,
        'start_y'     => 13,
        'start_len'   => 3,
        'start_dir'   => 'right',
        'max_ticks'   => 18000,
        'max_moves'   => 5000,
        'obstacles'   => [],
        'boss_target' => 0,
        'boss_elite'  => 0,
    ], $grades[$d]);
}

/** Hindernisse als Nachschlagewerk "x,y" => true. */
function snake_obstacle_map(array $cfg): array
{
    $map = [];
    foreach ($cfg['obstacles'] as $cell) {
        if (!is_array($cell) || count($cell) < 2) continue;
        $map[(int)$cell[0] . ',' . (int)$cell[1]] = true;
    }
    return $map;
}

/**
 * Futter auf eine freie Zelle legen.
 *
 * Die freien Zellen werden zeilenweise gesammelt. Der Index kommt aus der
 * mulberry32-Reihe. Client und Server müssen diese Reihenfolge exakt teilen.
 *
 * @param int   $rng     RNG-Zustand (wird fortgeschrieben)
 * @param array $blocked "x,y" => true (Körper + Hindernisse)
 * @return array{0:int,1:int}|null
 */
function snake_spawn_food(int &$rng, int $cols, int $rows, array $blocked): ?array
{
    $free = [];
    for ($y = 0; $y < $rows; $y++) {
        for ($x = 0; $x < $cols; $x++) {
            $key = $x . ',' . $y;
            if (!isset($blocked[$key])) $free[] = [$x, $y];
        }
    }
    if (!$free) return null;

    $index = (int)floor(rng2048_next($rng) * count($free));
    if ($index < 0) $index = 0;
    if ($index >= count($free)) $index = count($free) - 1;
    return $free[$index];
}

/** Gegenrichtung eines Zuges. */
function snake_opposite(string $dir): string
{
    return ['up' => 'down', 'down' => 'up', 'left' => 'right', 'right' => 'left'][$dir] ?? '';
}

/**
 * Runde nachspielen.
 *
 * @param array $moves Liste aus ['tick' => int, 'dir' => 'up'|'down'|'left'|'right']
 * @return array{ok:bool,error?:string,food?:int,length?:int,ticks?:int,died?:bool,filled?:bool,limit?:bool}
 */
function snake_replay(int $seed, array $moves, string $difficulty = 'medium'): array
{
    $cfg = snake_config($difficulty);
    $maxTicks = (int)$cfg['max_ticks'];
    $cols = (int)$cfg['cols'];
    $rows = (int)$cfg['rows'];

    if (count($moves) > (int)$cfg['max_moves']) {
        return ['ok' => false, 'error' => 'Zu viele Richtungswechsel'];
    }

    $moveMap = [];
    $prevTick = 0;
    $validDirs = ['up', 'down', 'left', 'right'];
    foreach ($moves as $move) {
        if (!is_array($move)) {
            return ['ok' => false, 'error' => 'Ungültiger Richtungswechsel'];
        }
        if (!isset($move['tick']) || !is_numeric($move['tick'])) {
            return ['ok' => false, 'error' => 'Tick fehlt'];
        }
        $tick = (int)$move['tick'];
        $dir = (string)($move['dir'] ?? '');
        // Der letzte Tick gehört noch zur Runde: Der Client wendet eine Taste
        // genau dort an, bevor er das Limit prüft.
        if ($tick < 1 || $tick > $maxTicks) {
            return ['ok' => false, 'error' => 'Richtungswechsel liegt außerhalb der Runde'];
        }
        if ($tick <= $prevTick) {
            return ['ok' => false, 'error' => 'Ticks sind nicht aufsteigend'];
        }
        if (!in_array($dir, $validDirs, true)) {
            return ['ok' => false, 'error' => 'Unbekannte Richtung'];
        }
        $moveMap[$tick] = $dir;
        $prevTick = $tick;
    }

    $obstacles = snake_obstacle_map($cfg);
    $head = [(int)$cfg['start_x'], (int)$cfg['start_y']];
    $dir = (string)$cfg['start_dir'];

    $body = [];
    for ($i = 0; $i < max(1, (int)$cfg['start_len']); $i++) {
        $body[] = [$head[0] - $i, $head[1]];
    }

    $blocked = $obstacles;
    foreach ($body as $seg) $blocked[$seg[0] . ',' . $seg[1]] = true;

    $rng = $seed & 0xFFFFFFFF;
    $food = snake_spawn_food($rng, $cols, $rows, $blocked);
    $foodEaten = 0;
    $ticks = 0;
    $died = false;
    $filled = ($food === null);
    $limit = false;

    $delta = [
        'up'    => [0, -1],
        'down'  => [0, 1],
        'left'  => [-1, 0],
        'right' => [1, 0],
    ];

    for ($tick = 1; $tick <= $maxTicks; $tick++) {
        $ticks = $tick;

        if (isset($moveMap[$tick])) {
            $nextDir = $moveMap[$tick];
            if ($nextDir === $dir || $nextDir === snake_opposite($dir)) {
                return ['ok' => false, 'error' => 'Ungültige Wendung'];
            }
            $dir = $nextDir;
        }

        $nx = $head[0] + $delta[$dir][0];
        $ny = $head[1] + $delta[$dir][1];

        if ($nx < 0 || $nx >= $cols || $ny < 0 || $ny >= $rows
            || isset($obstacles[$nx . ',' . $ny])) {
            $died = true;
            break;
        }

        $eat = $food !== null && $nx === $food[0] && $ny === $food[1];

        // Beim normalen Zug wird die Schwanzzelle frei; sie zählt nicht als
        // Hindernis. Beim Fressen bleibt der Schwanz stehen.
        $checkBody = $body;
        if (!$eat) array_pop($checkBody);
        $hit = false;
        foreach ($checkBody as $seg) {
            if ($seg[0] === $nx && $seg[1] === $ny) {
                $hit = true;
                break;
            }
        }
        if ($hit) {
            $died = true;
            break;
        }

        array_unshift($body, [$nx, $ny]);
        $head = [$nx, $ny];

        if ($eat) {
            $foodEaten++;
            $blocked = $obstacles;
            foreach ($body as $seg) $blocked[$seg[0] . ',' . $seg[1]] = true;
            $food = snake_spawn_food($rng, $cols, $rows, $blocked);
            if ($food === null) {
                $filled = true;
                break;
            }
        } else {
            array_pop($body);
        }
    }

    if ($ticks >= $maxTicks && !$died && !$filled) $limit = true;

    return [
        'ok'      => true,
        'food'    => $foodEaten,
        'length'  => count($body),
        'ticks'   => $ticks,
        'died'    => $died,
        'filled'  => $filled,
        'limit'   => $limit,
    ];
}
