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
require_once __DIR__ . '/lib/maze-solver.php';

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

$route = maze_solve_route($first);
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
