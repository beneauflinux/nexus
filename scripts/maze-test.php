<?php
/**
 * Labyrinth malen – Serverprüfung und Replay.
 *
 * Prüft den Generator, die Zugfolgen-Prüfung und die Wertung ohne HTTP.
 * Ein kleiner BFS-Löser erzeugt eine echte Zugfolge für ein Serverlevel.
 *
 * Aufruf:
 *   php -d extension=pdo_mysql scripts/maze-test.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

require_once __DIR__ . '/../includes/init.php';

$checks = 0;
$failures = 0;

function maze_test_check(string $label, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failures++;
    echo "  ✗ {$label}" . ($detail !== '' ? ' – ' . $detail : '') . "\n";
}

/**
 * Findet eine Zugfolge, die alle Bodenfelder bemalt. Nur für kleine Testlevel
 * (n <= 7), damit der Zustandsraum überschaubar bleibt.
 *
 * @return list<int>|null
 */
function maze_test_solve(array $level): ?array
{
    $n = (int)$level['n'];
    $walls = (string)$level['walls'];
    $start = (int)$level['start'];
    $total = $n * $n;
    $floorMask = 0;
    for ($i = 0; $i < $total; $i++) {
        if ($walls[$i] === '0') $floorMask |= (1 << $i);
    }

    $dirs = [[-1, 0], [1, 0], [0, -1], [0, 1]];
    $startMask = 1 << $start;
    $states = [['player' => $start, 'mask' => $startMask, 'parent' => -1, 'action' => -1]];
    $seen = [$start . ':' . $startMask => true];

    for ($head = 0; $head < count($states); $head++) {
        $state = $states[$head];
        if ($state['mask'] === $floorMask) {
            $route = [];
            $idx = $head;
            while ($idx >= 0 && $states[$idx]['parent'] >= 0) {
                $route[] = $states[$idx]['action'];
                $idx = $states[$idx]['parent'];
            }
            return array_reverse($route);
        }
        if (count($states) > 300000) return null;

        $player = $state['player'];
        $mask = $state['mask'];

        for ($code = 0; $code < 8; $code++) {
            $nextPlayer = $player;
            $nextMask = $mask;

            if ($code >= 4) {
                $dir = $code - 4;
                $r = intdiv($player, $n) + $dirs[$dir][0];
                $c = ($player % $n) + $dirs[$dir][1];
                if ($r < 0 || $c < 0 || $r >= $n || $c >= $n) continue;
                $idx = $r * $n + $c;
                if ($walls[$idx] !== '0' || ($mask & (1 << $idx)) === 0) continue;
                $nextPlayer = $idx;
            } else {
                $dr = $dirs[$code][0];
                $dc = $dirs[$code][1];
                $r = intdiv($player, $n) + $dr;
                $c = ($player % $n) + $dc;
                $last = $player;
                while ($r >= 0 && $c >= 0 && $r < $n && $c < $n) {
                    $idx = $r * $n + $c;
                    if ($walls[$idx] !== '0') break;
                    $nextMask |= (1 << $idx);
                    $last = $idx;
                    $r += $dr;
                    $c += $dc;
                }
                if ($last === $player) continue;
                $nextPlayer = $last;
            }

            $key = $nextPlayer . ':' . $nextMask;
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $states[] = [
                'player' => $nextPlayer,
                'mask'   => $nextMask,
                'parent' => $head,
                'action' => $code,
            ];
        }
    }

    return null;
}

echo "NEXUS Labyrinth-Servertest\n\n";

$roundA = maze_generate_round('easy', 12345);
$roundB = maze_generate_round('easy', 12345);
maze_test_check('Runde enthält 15 Level', count($roundA['levels']) === 15, 'levels=' . count($roundA['levels']));
maze_test_check('Generator ist deterministisch', $roundA === $roundB);

$roundC = maze_generate_round('easy', 54321);
maze_test_check('Anderer Seed erzeugt andere Level', $roundC['levels'][0]['walls'] !== $roundA['levels'][0]['walls']);

$first = $roundA['levels'][0];
maze_test_check(
    'Level ist formal gültig',
    (int)$first['n'] === 7
        && strlen($first['walls']) === 49
        && $first['walls'][(int)$first['start']] === '0'
        && (int)$first['floor_count'] > 1
);

$route = maze_test_solve($first);
maze_test_check('Testlöser findet eine Route', is_array($route) && count($route) > 0, 'route=' . (is_array($route) ? count($route) : 'null'));

if (is_array($route)) {
    $replay = maze_replay_routes([$first], [$route]);
    maze_test_check('Gültige Route wird akzeptiert', ($replay['ok'] ?? false) === true, (string)($replay['error'] ?? ''));
    maze_test_check('Replay zählt Level und Züge selbst', ($replay['levels'] ?? 0) === 1 && ($replay['moves'] ?? 0) > 0);

    $fast = score_maze(
        ['state_json' => json_encode(['levels' => [$first]])],
        ['routes' => [$route], 'levels' => 15, 'stars' => 45, 'perfect_levels' => 15],
        30
    );
    maze_test_check('Client-Aggregate werden ignoriert', (int)($fast['detail']['levels'] ?? 0) === 1, 'levels=' . ($fast['detail']['levels'] ?? 'fehlt'));
    maze_test_check('Wertung ist serverseitig markiert', ($fast['detail']['verified'] ?? '') === 'server');
    maze_test_check('Punkte nur für geprüfte Level', (int)$fast['points'] > 0 && (int)$fast['points'] < 450, 'points=' . $fast['points']);

    $tooMany = maze_replay_routes([$first], [$route, $route]);
    maze_test_check('Zu viele Level werden abgelehnt', ($tooMany['ok'] ?? true) === false);

    $invalid = $route;
    $invalid[count($invalid) - 1] = 9;
    $badCode = maze_replay_routes([$first], [$invalid]);
    maze_test_check('Ungültiger Zugcode wird abgelehnt', ($badCode['ok'] ?? true) === false);
}

$empty = maze_replay_routes([$first], []);
maze_test_check('Leere Zugfolge wird abgelehnt', ($empty['ok'] ?? true) === false);

$stepFirst = maze_replay_routes([$first], [[4]]);
maze_test_check('Schritt auf unbemaltes Feld wird abgelehnt', ($stepFirst['ok'] ?? true) === false);

echo "\n{$checks} Prüfungen, {$failures} Fehler\n";
exit($failures === 0 ? 0 : 1);
