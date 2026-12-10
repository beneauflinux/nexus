<?php
/**
 * Snake – deterministische Server-Simulation.
 * ============================================================================
 * Der Client bekommt beim Start einen Seed. Bewegung, Futter, Wachstum und
 * Kollisionen entstehen ausschließlich aus diesem Seed und den aufgezeichneten
 * Richtungswechseln. Der Client sendet niemals eine Punktzahl, sondern nur
 * seine Richtungswechsel als Tick + Richtung.
 *
 * Zwei Versionen teilen sich dieselbe Simulation:
 *   - original: nur Äpfel.
 *   - extra:    Jeder 7. Gegenstand ist ein Goldapfel (+5 Bonuspunkte),
 *               jeder 20. eine Regenbogen-Frucht (+15 Bonuspunkte, kürzt die
 *               Schlange um zwei Felder). Beide zählen als ein Futter.
 *
 * Determinismus: feste Züge (Ticks), Ganzzahl-Gitter und dieselbe
 * mulberry32-Reihe wie der Client. Das Futter wird aus den freien Zellen in
 * Zeilen-Reihenfolge (y von 0 bis rows-1, x von 0 bis cols-1) gezogen.
 */

require_once __DIR__ . '/game2048.php'; // rng2048_next (mulberry32)

/** Spielversionen; die Schlüssel stehen in der Session. */
function snake_variants(): array
{
    return [
        'original' => [
            'label' => 'Original',
            'short' => 'Nur Äpfel · klassisch',
        ],
        'extra' => [
            'label' => 'Extra',
            'short' => 'Goldapfel & Regenbogen',
        ],
    ];
}

/** Unbekannte Versionen fallen auf Original zurück. */
function snake_variant(?string $variant): string
{
    return isset(snake_variants()[(string)$variant]) ? (string)$variant : 'original';
}

/** Anzeigename einer Version aus der zentralen Liste. */
function snake_variant_label(?string $variant): string
{
    $key = snake_variant($variant);
    return (string)(snake_variants()[$key]['label'] ?? 'Original');
}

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
                [6, 6], [7, 6], [6, 7], [7, 7],
                [14, 6], [15, 6], [14, 7], [15, 7],
                [6, 14], [7, 14], [6, 15], [7, 15],
                [14, 14], [15, 14], [14, 15], [15, 15],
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

/**
 * Persönliche Bestwerte je Stufe und Version aus den serverseitig geprüften
 * Runden. Eine Abfrage deckt beide Versionen ab; user_id 0 (Gastmodus)
 * liefert nur Nullen.
 */
function snake_personal_bests_all(int $userId): array
{
    $bests = [
        'original' => ['easy' => 0, 'medium' => 0, 'hard' => 0, 'boss' => 0],
        'extra'    => ['easy' => 0, 'medium' => 0, 'hard' => 0, 'boss' => 0],
    ];
    if ($userId <= 0) return $bests;

    $rows = dbq(
        "SELECT gs.variant, gs.difficulty, MAX(gs.score_value) AS best
           FROM game_scores gs
           JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ? AND g.game_key = 'snake'
          GROUP BY gs.variant, gs.difficulty",
        [$userId]
    )->fetchAll();

    foreach ($rows as $row) {
        $variant = snake_variant((string)($row['variant'] ?? 'original'));
        $difficulty = (string)($row['difficulty'] ?? '');
        if (isset($bests[$variant][$difficulty])) {
            $bests[$variant][$difficulty] = max($bests[$variant][$difficulty], (int)($row['best'] ?? 0));
        }
    }

    return $bests;
}

/**
 * Punktwert einer Runde.
 *
 * Der Stufenfaktor gilt nur für Futter und 20-Futter-Bonus. Die Superfood-
 * Bonuspunkte kommen danach flach dazu und bleiben so überall +5/+15.
 */
function snake_points(int $food, int $bonus, string $difficulty): int
{
    $base = $food * 10 + ($food >= 20 ? 20 : 0);
    // Nur die Basispunkte werden gedeckelt. Der Superfood-Bonus bleibt auch
    // über 300 Punkten als +5/+15 sichtbar.
    $basePoints = max(0, min(300, (int)round($base * snake_points_factor($difficulty))));
    return $basePoints + max(0, $bonus);
}

/** Spielkonstanten für Client und Replay. */
function snake_config(?string $difficulty = null, ?string $variant = null): array
{
    $grades = snake_difficulties();
    $d = ($difficulty !== null && isset($grades[$difficulty])) ? $difficulty : 'medium';
    $v = snake_variant($variant);

    $cfg = array_merge([
        'cols'        => 22,
        'rows'        => 22,
        'start_x'     => 11,
        'start_y'     => 11,
        'start_len'   => 3,
        'start_dir'   => 'right',
        'max_ticks'   => 18000,
        'max_moves'   => 5000,
        'obstacles'   => [],
        'boss_target' => 0,
        'boss_elite'  => 0,
    ], $grades[$d]);

    $cfg['variant'] = $v;
    $cfg['superfoods'] = $v === 'extra';

    return $cfg;
}

/**
 * Art des Gegenstands, der als nächstes erscheint.
 *
 * Der Zähler beginnt bei 1 (erstes Futter). Client und Server zählen identisch
 * und verbrauchen dafür keine Zufallszahl, damit die Futter-Reihe gleich bleibt.
 */
function snake_food_type(string $variant, int $spawnIndex): string
{
    if (snake_variant($variant) !== 'extra') return 'apple';
    if ($spawnIndex > 0 && $spawnIndex % 20 === 0) return 'rainbow';
    if ($spawnIndex > 0 && $spawnIndex % 7 === 0) return 'gold';
    return 'apple';
}

/** Zusätzliche Punkte eines Gegenstands (kommen nach dem Stufenfaktor flach dazu). */
function snake_food_bonus(string $type): int
{
    return ['gold' => 5, 'rainbow' => 15][$type] ?? 0;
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
 * @return array{ok:bool,error?:string,food?:int,length?:int,ticks?:int,died?:bool,filled?:bool,limit?:bool,bonus?:int,gold?:int,rainbow?:int,variant?:string}
 */
function snake_replay(int $seed, array $moves, string $difficulty = 'medium', string $variant = 'original'): array
{
    $variant = snake_variant($variant);
    $cfg = snake_config($difficulty, $variant);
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
    $spawnIndex = 1;
    $foodType = snake_food_type($variant, $spawnIndex);
    $food = snake_spawn_food($rng, $cols, $rows, $blocked);
    $foodEaten = 0;
    $bonus = 0;
    $gold = 0;
    $rainbow = 0;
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
            $bonus += snake_food_bonus($foodType);
            if ($foodType === 'gold') $gold++;
            if ($foodType === 'rainbow') $rainbow++;

            // Die Regenbogen-Frucht kürzt die Schlange um zwei Felder,
            // mindestens bis zur Startlänge.
            if ($foodType === 'rainbow') {
                $removed = 0;
                while ($removed < 2 && count($body) > 3) {
                    array_pop($body);
                    $removed++;
                }
            }

            $spawnIndex++;
            $blocked = $obstacles;
            foreach ($body as $seg) $blocked[$seg[0] . ',' . $seg[1]] = true;
            $food = snake_spawn_food($rng, $cols, $rows, $blocked);
            $foodType = $food !== null ? snake_food_type($variant, $spawnIndex) : 'apple';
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
        'bonus'   => $bonus,
        'gold'    => $gold,
        'rainbow' => $rainbow,
        'variant' => $variant,
    ];
}
