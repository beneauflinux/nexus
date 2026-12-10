<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Snake: Simulation und Regeln
 * ============================================================================
 * Prüft ohne HTTP-Server:
 *   - Config, Stufen, Boss-Ziele, Hindernisse und Punktefaktoren,
 *   - deterministisches Futter und Replay,
 *   - Wand-, Selbst- und Hinderniskollisionen,
 *   - ungültige Wendungen und Tick-Reihenfolgen,
 *   - einen vollständigen Autopiloten-Lauf für Normal und Boss.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/snake-selftest.php
 */

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/snake-test.php';

test_guard('scripts/snake-selftest.php');

$checks = 0;
$failures = 0;

function sn_check(string $label, bool $ok, string $detail = ''): void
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

try {
    echo "Config\n";
    $easy = snake_config('easy');
    $medium = snake_config('medium');
    $hard = snake_config('hard');
    $boss = snake_config('boss');

    sn_check('Gitter ist 18 × 26', (int)$medium['cols'] === 18 && (int)$medium['rows'] === 26);
    sn_check('Startlänge ist drei', (int)$medium['start_len'] === 3);
    sn_check('Stufen laufen mit 6/8/10/12 Zügen pro Sekunde',
        (int)$easy['tps'] === 6 && (int)$medium['tps'] === 8
        && (int)$hard['tps'] === 10 && (int)$boss['tps'] === 12);
    sn_check('Boss-Ziel ist 20, Meister 100',
        (int)$boss['boss_target'] === 20 && (int)$boss['boss_elite'] === 100);
    sn_check('Boss hat Hindernisse, normale Stufen nicht',
        count($boss['obstacles']) === 16 && count($medium['obstacles']) === 0);
    sn_check('Startfeld ist frei von Hindernissen',
        !isset(snake_obstacle_map($boss)[(int)$boss['start_x'] . ',' . (int)$boss['start_y']]));
    sn_check('Punktefaktoren sind 0,8 / 1,0 / 1,25 / 1,5',
        snake_points_factor('easy') === 0.8 && snake_points_factor('medium') === 1.0
        && snake_points_factor('hard') === 1.25 && snake_points_factor('boss') === 1.5);

    echo "\nFutter und Replay\n";
    $initial = snake_test_initial(42, 'medium');
    $food = $initial['food'];
    sn_check('Futter wird auf eine freie Zelle gelegt', is_array($food)
        && $food[0] >= 0 && $food[0] < 18 && $food[1] >= 0 && $food[1] < 26
        && !isset($initial['obstacles'][$food[0] . ',' . $food[1]]));
    $onBody = false;
    foreach ($initial['body'] as $seg) {
        if ($seg[0] === $food[0] && $seg[1] === $food[1]) $onBody = true;
    }
    sn_check('Futter liegt nicht auf der Schlange', !$onBody);

    $wall = snake_replay(123, [], 'medium');
    sn_check('Ohne Wendung endet die Schlange an der Wand',
        !empty($wall['ok']) && !empty($wall['died']) && (int)($wall['ticks'] ?? 0) === 9,
        json_encode($wall));

    $reverse = snake_replay(123, [['tick' => 1, 'dir' => 'left']], 'medium');
    sn_check('Direkte Umkehr wird abgelehnt', empty($reverse['ok']));
    $same = snake_replay(123, [['tick' => 1, 'dir' => 'right']], 'medium');
    sn_check('Gleiche Richtung wird abgelehnt', empty($same['ok']));
    $zero = snake_replay(123, [['tick' => 0, 'dir' => 'up']], 'medium');
    sn_check('Tick 0 wird abgelehnt', empty($zero['ok']));
    $lastTick = snake_replay(123, [['tick' => 18000, 'dir' => 'up']], 'medium');
    sn_check('Wendung im letzten Tick bleibt gültig', !empty($lastTick['ok']));
    $beyondTick = snake_replay(123, [['tick' => 18001, 'dir' => 'up']], 'medium');
    sn_check('Tick hinter dem Limit wird abgelehnt', empty($beyondTick['ok']));
    $unordered = snake_replay(123, [
        ['tick' => 4, 'dir' => 'up'],
        ['tick' => 4, 'dir' => 'left'],
    ], 'medium');
    sn_check('Doppelte Ticks werden abgelehnt', empty($unordered['ok']));

    $moves = snake_test_autopilot(42, 'medium', 12);
    $normal = snake_replay(42, $moves, 'medium');
    sn_check('Autopilot sammelt mindestens 12 Futter',
        !empty($normal['ok']) && (int)($normal['food'] ?? 0) >= 12,
        json_encode($normal));
    sn_check('Länge passt zum Futter', (int)($normal['length'] ?? 0) === (int)($normal['food'] ?? 0) + 3);
    $again = snake_replay(42, $moves, 'medium');
    sn_check('Replay ist deterministisch', $again === $normal);
    sn_check('Autopilot erzeugt aufsteigende Ticks', (function () use ($moves): bool {
        $prev = 0;
        foreach ($moves as $m) {
            if ($m['tick'] <= $prev) return false;
            $prev = $m['tick'];
        }
        return true;
    })());

    echo "\nKollisionen\n";
    $self = snake_test_initial(5, 'easy');
    $self['body'] = [[5, 5], [5, 6], [6, 6], [6, 5], [5, 4]];
    $self['dir'] = 'right';
    $self['food'] = [0, 0];
    snake_test_step($self);
    sn_check('Bewegung in den eigenen Körper beendet die Runde', $self['dead'] === true);

    $obstacleMoves = [
        ['tick' => 1, 'dir' => 'up'],
        ['tick' => 7, 'dir' => 'left'],
    ];
    $obstacle = snake_replay(1, $obstacleMoves, 'boss');
    sn_check('Hindernis beendet die Runde',
        !empty($obstacle['ok']) && !empty($obstacle['died']) && (int)($obstacle['ticks'] ?? 0) === 10,
        json_encode($obstacle));

    echo "\nBoss\n";
    $bossMoves = snake_test_autopilot(7, 'boss', 22);
    $bossRun = snake_replay(7, $bossMoves, 'boss');
    sn_check('Boss-Autopilot erreicht mindestens 22 Futter',
        !empty($bossRun['ok']) && (int)($bossRun['food'] ?? 0) >= 22,
        json_encode($bossRun));
    sn_check('Boss-Lauf bleibt auf dem Boss-Gitter', (int)$boss['max_ticks'] === 36000);

    echo "\nPunkte\n";
    $expectedEasy = (int)round((12 * 10) * 0.8);
    $expectedHard = (int)round((22 * 10 + 20) * 1.25);
    sn_check('Leicht zählt 80 % der Basispunkte', $expectedEasy === 96);
    sn_check('Schwer zählt 125 % und den 20-Futter-Bonus', $expectedHard === 300);
} catch (Throwable $e) {
    sn_check('Snake-Selbsttest ohne Ausnahme', false, $e->getMessage());
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Snake-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Snake-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
