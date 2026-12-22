<?php
declare(strict_types=1);

/**
 * Testhilfen für Snake: ein kleiner, deterministischer Autopilot.
 *
 * Die Simulation spiegelt snake_replay() aus includes/snake.php. Sie wird nur
 * von den Tests benutzt, um gültige, serverseitig nachspielbare Züge zu
 * erzeugen (sicherer Weg zum Futter mit Raumprüfung).
 */

require_once __DIR__ . '/../../includes/snake.php';

/** Startzustand für den Autopiloten. */
function snake_test_initial(int $seed, string $difficulty = 'medium', string $variant = 'original'): array
{
    $variant = snake_variant($variant);
    $cfg = snake_config($difficulty, $variant);
    $obstacles = snake_obstacle_map($cfg);

    $body = [];
    for ($i = 0; $i < max(1, (int)$cfg['start_len']); $i++) {
        $body[] = [(int)$cfg['start_x'] - $i, (int)$cfg['start_y']];
    }

    $blocked = $obstacles;
    foreach ($body as $seg) $blocked[$seg[0] . ',' . $seg[1]] = true;

    $rng = $seed & 0xFFFFFFFF;
    $spawnIndex = 1;
    $food = snake_spawn_food($rng, (int)$cfg['cols'], (int)$cfg['rows'], $blocked);

    return [
        'cfg'         => $cfg,
        'variant'     => $variant,
        'cols'        => (int)$cfg['cols'],
        'rows'        => (int)$cfg['rows'],
        'obstacles'   => $obstacles,
        'body'        => $body,
        'dir'         => (string)$cfg['start_dir'],
        'food'        => $food,
        'food_type'   => snake_food_type($variant, $spawnIndex),
        'spawn_index' => $spawnIndex,
        'rng'         => $rng,
        'food_eaten'  => 0,
        'bonus'       => 0,
        'gold'        => 0,
        'rainbow'     => 0,
        'ticks'       => 0,
        'dead'        => false,
        'filled'      => false,
    ];
}

function snake_test_delta(string $dir): array
{
    return ['up' => [0, -1], 'down' => [0, 1], 'left' => [-1, 0], 'right' => [1, 0]][$dir];
}

/** Einen Tick simulieren; $turn wird vor der Bewegung angewendet. */
function snake_test_step(array &$st, ?string $turn = null): void
{
    if ($st['dead'] || $st['filled']) return;

    $st['ticks']++;
    if ($turn !== null) {
        if ($turn === $st['dir'] || $turn === snake_opposite($st['dir'])) {
            throw new RuntimeException('Autopilot wollte eine ungültige Wendung.');
        }
        $st['dir'] = $turn;
    }

    $d = snake_test_delta($st['dir']);
    $head = $st['body'][0];
    $nx = $head[0] + $d[0];
    $ny = $head[1] + $d[1];

    if ($nx < 0 || $nx >= $st['cols'] || $ny < 0 || $ny >= $st['rows']
        || isset($st['obstacles'][$nx . ',' . $ny])) {
        $st['dead'] = true;
        return;
    }

    $eat = $st['food'] !== null && $nx === $st['food'][0] && $ny === $st['food'][1];
    $check = $st['body'];
    if (!$eat) array_pop($check);
    foreach ($check as $seg) {
        if ($seg[0] === $nx && $seg[1] === $ny) {
            $st['dead'] = true;
            return;
        }
    }

    array_unshift($st['body'], [$nx, $ny]);
    if ($eat) {
        $type = (string)($st['food_type'] ?? 'apple');
        $st['food_eaten']++;
        $st['bonus'] += snake_food_bonus($type);
        if ($type === 'gold') $st['gold']++;
        if ($type === 'rainbow') {
            $st['rainbow']++;
            $removed = 0;
            while ($removed < 2 && count($st['body']) > 3) {
                array_pop($st['body']);
                $removed++;
            }
        }
        $st['spawn_index']++;
        $blocked = $st['obstacles'];
        foreach ($st['body'] as $seg) $blocked[$seg[0] . ',' . $seg[1]] = true;
        $st['food'] = snake_spawn_food($st['rng'], $st['cols'], $st['rows'], $blocked);
        $st['food_type'] = $st['food'] !== null
            ? snake_food_type((string)$st['variant'], (int)$st['spawn_index'])
            : 'apple';
        if ($st['food'] === null) $st['filled'] = true;
    } else {
        array_pop($st['body']);
    }
}

/** Blockierte Zellen für die Wegplanung (Schwanz bleibt konservativ blockiert). */
function snake_test_blocked(array $st): array
{
    $blocked = $st['obstacles'];
    foreach ($st['body'] as $seg) $blocked[$seg[0] . ',' . $seg[1]] = true;
    return $blocked;
}

/** Erreichbarer freier Raum ab dem Kopf (Körper und Hindernisse blockiert). */
function snake_test_room(array $st): int
{
    $head = $st['body'][0];
    $blocked = snake_test_blocked($st);
    unset($blocked[$head[0] . ',' . $head[1]]);

    $queue = [[$head[0], $head[1]]];
    $seen = [$head[0] . ',' . $head[1] => true];
    $count = 0;
    for ($qi = 0; $qi < count($queue); $qi++) {
        [$x, $y] = $queue[$qi];
        $count++;
        foreach (['up', 'left', 'down', 'right'] as $dir) {
            $d = snake_test_delta($dir);
            $nx = $x + $d[0];
            $ny = $y + $d[1];
            $key = $nx . ',' . $ny;
            if ($nx < 0 || $nx >= $st['cols'] || $ny < 0 || $ny >= $st['rows']) continue;
            if (isset($blocked[$key]) || isset($seen[$key])) continue;
            $seen[$key] = true;
            $queue[] = [$nx, $ny];
        }
    }
    return $count;
}

/** Kürzeste Entfernung zum Futter oder null, wenn es nicht erreichbar ist. */
function snake_test_food_distance(array $st): ?int
{
    if ($st['food'] === null) return null;
    $head = $st['body'][0];
    $blocked = snake_test_blocked($st);
    unset($blocked[$head[0] . ',' . $head[1]]);

    $queue = [[$head[0], $head[1], 0]];
    $seen = [$head[0] . ',' . $head[1] => true];
    for ($qi = 0; $qi < count($queue); $qi++) {
        [$x, $y, $dist] = $queue[$qi];
        if ($x === $st['food'][0] && $y === $st['food'][1]) return $dist;
        foreach (['up', 'left', 'down', 'right'] as $dir) {
            $d = snake_test_delta($dir);
            $nx = $x + $d[0];
            $ny = $y + $d[1];
            $key = $nx . ',' . $ny;
            if ($nx < 0 || $nx >= $st['cols'] || $ny < 0 || $ny >= $st['rows']) continue;
            if (isset($blocked[$key]) || isset($seen[$key])) continue;
            $seen[$key] = true;
            $queue[] = [$nx, $ny, $dist + 1];
        }
    }
    return null;
}

/**
 * Nächste Richtung: bevorzugt einen sicheren Weg zum Futter, der genug
 * freien Raum für den Körper übrig lässt. Reine BFS-Züge können die Schlange
 * sonst in engen Gängen oder an Hindernissen einsperren.
 */
function snake_test_choose(array $st): string
{
    $reverse = snake_opposite($st['dir']);
    $best = $st['dir'];
    $bestRank = -1;
    $bestDist = PHP_INT_MAX;
    $bestRoom = -1;

    foreach (['up', 'left', 'down', 'right'] as $dir) {
        if ($dir === $reverse) continue;
        $next = $st;
        $turn = $dir !== $st['dir'] ? $dir : null;
        snake_test_step($next, $turn);
        if (!empty($next['dead'])) continue;

        $room = snake_test_room($next);
        $ate = (int)$next['food_eaten'] > (int)$st['food_eaten'];
        $dist = $ate ? 0 : snake_test_food_distance($next);
        $foodOk = $ate || $next['food'] === null || $dist !== null;
        $roomSafe = $room >= count($next['body']) + 1;
        $rank = $roomSafe ? ($foodOk ? 2 : 1) : 0;
        $rankDist = $rank === 2 ? ($dist === null ? PHP_INT_MAX : $dist) : 0;

        $better = $rank > $bestRank
            || ($rank === $bestRank && $rankDist < $bestDist)
            || ($rank === $bestRank && $rankDist === $bestDist && $room > $bestRoom);
        if ($better) {
            $bestRank = $rank;
            $bestDist = $rankDist;
            $bestRoom = $room;
            $best = $dir;
        }
    }

    return $best;
}

/**
 * Gültige Richtungswechsel bis zum Ziel erzeugen.
 *
 * @return list<array{tick:int,dir:string}>
 */
function snake_test_autopilot(int $seed, string $difficulty, int $targetFood, string $variant = 'original'): array
{
    $st = snake_test_initial($seed, $difficulty, $variant);
    $moves = [];
    $limit = (int)$st['cfg']['max_ticks'];

    while ($st['food_eaten'] < $targetFood && $st['ticks'] < $limit && !$st['dead'] && !$st['filled']) {
        $dir = snake_test_choose($st);
        $turn = $dir !== $st['dir'] ? $dir : null;
        if ($turn !== null) {
            $moves[] = ['tick' => $st['ticks'] + 1, 'dir' => $turn];
        }
        snake_test_step($st, $turn);
    }

    return $moves;
}
