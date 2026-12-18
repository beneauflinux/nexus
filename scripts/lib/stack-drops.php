<?php
/**
 * Gemeinsame Test-Hilfen für Stack Tower: Frames für perfekte Blöcke und für
 * einen Treffer, der den Turm zu schmal macht.
 *
 * Die Helfer spiegeln die Simulation aus includes/stack.php, damit Browser-
 * und Servertests dieselben Tipps erzeugen. Der Server prüft jede Runde
 * trotzdem vollständig selbst nach.
 */

require_once __DIR__ . '/../../includes/stack.php';

/**
 * Perfekte Tipps ab $fromLevel bis $toLevel.
 *
 * @return array{drops:int[],fp:array,side:int}
 */
function stack_test_perfect_drops(
    int $fromLevel,
    int $toLevel,
    array $fp,
    int $side,
    int $startFrame,
    string $difficulty = 'boss'
): array {
    $cfg = stack_config($difficulty);
    $drops = [];
    $frame = $startFrame;
    $streak = 0;

    for ($level = $fromLevel; $level <= $toLevel; $level++) {
        $s = stack_block_setup($level, $fp, $cfg, $side);
        $axis = (string)$s['axis'];
        $lo = (int)$fp[$axis . '0'];
        $hi = (int)$fp[$axis . '1'];
        $w = $hi - $lo;
        $drop = -1;
        for ($t = 0; $t < 20000; $t++) {
            $p = stack_position((int)$s['side'], (int)$s['speed'], $t, (int)$s['R']);
            $bLo = $p - intdiv($w, 2);
            $ov = min($hi, $bLo + $w) - max($lo, $bLo);
            if ($ov >= $w - (int)$s['tol']) { $drop = $frame + $t; break; }
        }
        if ($drop < 0) throw new RuntimeException('Kein perfekter Frame bei Block ' . $level);
        $drops[] = $drop;
        $streak++;
        if ($streak % max(1, (int)$cfg['grow_streak']) === 0) $fp = stack_grow_footprint($fp, $cfg);
        $side = -$side;
        $frame = $drop + 1;
    }

    return ['drops' => $drops, 'fp' => $fp, 'side' => $side];
}

/**
 * Perfekte Blöcke bis vor $target und ein Treffer auf $target, der den Turm
 * zu schmal macht.
 *
 * @return array{drops:int[],side:int}
 */
function stack_test_narrow_drops(int $seed, array $cfg, int $target = 25): array
{
    $fp = stack_base_footprint($cfg);
    $rng = $seed & 0xFFFFFFFF;
    $side = rng2048_next($rng) < 0.5 ? 1 : -1;
    $frame = 0;
    $streak = 0;
    $drops = [];

    for ($level = 1; $level < $target; $level++) {
        $s = stack_block_setup($level, $fp, $cfg, $side);
        $axis = (string)$s['axis'];
        $lo = (int)$fp[$axis . '0'];
        $hi = (int)$fp[$axis . '1'];
        $w = $hi - $lo;
        $drop = -1;
        for ($t = 0; $t < 20000; $t++) {
            $p = stack_position((int)$s['side'], (int)$s['speed'], $t, (int)$s['R']);
            $bLo = $p - intdiv($w, 2);
            $ov = min($hi, $bLo + $w) - max($lo, $bLo);
            if ($ov >= $w - (int)$s['tol']) { $drop = $frame + $t; break; }
        }
        if ($drop < 0) throw new RuntimeException('Kein perfekter Frame im schmalen Aufbau');
        $drops[] = $drop;
        $streak++;
        if ($streak % max(1, (int)$cfg['grow_streak']) === 0) $fp = stack_grow_footprint($fp, $cfg);
        $side = -$side;
        $frame = $drop + 1;
    }

    $s = stack_block_setup($target, $fp, $cfg, $side);
    $axis = (string)$s['axis'];
    $lo = (int)$fp[$axis . '0'];
    $hi = (int)$fp[$axis . '1'];
    $w = $hi - $lo;
    $narrowT = -1;
    for ($t = 0; $t < 20000; $t++) {
        $p = stack_position((int)$s['side'], (int)$s['speed'], $t, (int)$s['R']);
        $bLo = $p - intdiv($w, 2);
        $ov = min($hi, $bLo + $w) - max($lo, $bLo);
        if ($ov > 0 && $ov < (int)$cfg['min_width']) { $narrowT = $t; break; }
    }
    if ($narrowT < 0) throw new RuntimeException('Kein schmaler Treffer bei Block ' . $target);

    $drops[] = $frame + $narrowT;
    return ['drops' => $drops, 'side' => $side];
}
