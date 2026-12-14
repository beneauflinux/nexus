<?php
/**
 * Replay-Tests: Extra-Chancen bei Flattervogel und Stack Tower.
 *
 * Prüft die serverseitige Simulation ohne Datenbank und ohne HTTP:
 *  - eine Chance ab 25, eine zweite ab 60,
 *  - keine zweite Chance vor 60,
 *  - keine Chance unter 25,
 *  - höchstens zwei Marken,
 *  - die Punkte bleiben bei einer Fortsetzung erhalten.
 *
 * Aufruf: php scripts/revive-replay-selftest.php
 */

declare(strict_types=1);

require __DIR__ . '/../includes/game2048.php';
require __DIR__ . '/../includes/flappy.php';
require __DIR__ . '/../includes/stack.php';

$failed = false;

function revive_check(string $name, bool $ok, string $info = ''): void
{
    global $failed;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($info !== '' ? ' — ' . $info : '') . "\n";
    if (!$ok) $failed = true;
}

/**
 * Perfekte Tipps bis zu $targetBlocks Blöcken erzeugen.
 * Gleiche Rechnung wie stack_replay(), inklusive Plattform-Wachstum.
 */
function revive_perfect_drops(int $seed, int $targetBlocks): array
{
    $cfg  = stack_config('medium');
    $half = intdiv((int)$cfg['base_w'], 2);
    $fp   = ['x0' => -$half, 'x1' => $half, 'z0' => -$half, 'z1' => $half];
    $rng  = $seed & 0xFFFFFFFF;
    $side = rng2048_next($rng) < 0.5 ? 1 : -1;
    $level = 1;
    $frame = 0;
    $streak = 0;
    $drops = [];

    while ($level <= $targetBlocks) {
        $s = stack_block_setup($level, $fp, $cfg, $side);
        $axis = $s['axis'];
        $lo = (int)$fp[$axis . '0'];
        $hi = (int)$fp[$axis . '1'];
        $w  = $hi - $lo;
        $drop = -1;

        for ($t = 0; $t < 20000; $t++) {
            $p   = stack_position((int)$s['side'], (int)$s['speed'], $t, (int)$s['R']);
            $bLo = $p - intdiv($w, 2);
            $bHi = $bLo + $w;
            $ov  = min($hi, $bHi) - max($lo, $bLo);
            if ($ov >= $w - (int)$s['tol']) {
                $drop = $frame + $t;
                break;
            }
        }
        if ($drop < 0) throw new RuntimeException('Kein perfekter Frame gefunden');

        $drops[] = $drop;
        $streak++;
        $need = (int)$cfg['grow_streak'];
        if ($need > 0 && $streak % $need === 0) {
            $fp = stack_grow_footprint($fp, $cfg);
        }
        $level++;
        $side = -$side;
        $frame = $drop + 1;
    }

    return $drops;
}

// ---------------------------------------------------------------- Stack Tower

$stackSeed = 12345;
$drops30 = revive_perfect_drops($stackSeed, 30);
$base30 = stack_replay($stackSeed, $drops30, 'medium');
revive_check('Stack: 30 perfekte Blöcke', $base30['ok'] && $base30['blocks'] === 30, json_encode($base30));

// Bewusster Fehlwurf nach dem 30. Block.
$miss = end($drops30) + 7;
$dropsMiss = array_merge($drops30, [$miss]);
$baseMiss = stack_replay($stackSeed, $dropsMiss, 'medium');
revive_check('Stack: Fehlwurf beendet die Runde', $baseMiss['blocks'] === 30 && $baseMiss['died'] === true,
    'frames=' . $baseMiss['frames']);
$missFrame = (int)$baseMiss['frames'] - 1;
revive_check('Stack: Fehlwurf-Frame stimmt', $missFrame === $miss, "frame=$missFrame");

$revive = stack_replay($stackSeed, $dropsMiss, 'medium', [$missFrame]);
revive_check('Stack: Extra-Chance setzt die Runde fort',
    $revive['blocks'] === 30 && $revive['died'] === false
        && (int)$revive['frames'] === (int)$baseMiss['frames'] + 1,
    json_encode($revive));

// Zweiter Fehlwurf bei 30: vor 60 gibt es keine zweite Chance.
$miss2 = $missFrame + 8;
$dropsMiss2 = array_merge($dropsMiss, [$miss2]);
$two = stack_replay($stackSeed, $dropsMiss2, 'medium', [$missFrame, $miss2]);
revive_check('Stack: nur eine Chance vor 60',
    $two['blocks'] === 30 && $two['died'] === true
        && (int)$two['frames'] === $miss2 + 1,
    json_encode($two));

// 61 Blöcke: beide Chancen (25 und 60) greifen nacheinander.
$drops61 = revive_perfect_drops($stackSeed, 61);
$missA = end($drops61) + 7;
$dropsA = array_merge($drops61, [$missA]);
$base61 = stack_replay($stackSeed, $dropsA, 'medium');
revive_check('Stack: 61 Blöcke', $base61['blocks'] === 61 && $base61['died'] === true, json_encode($base61));
$frameA = (int)$base61['frames'] - 1;
$first = stack_replay($stackSeed, $dropsA, 'medium', [$frameA]);
revive_check('Stack: erste Chance bei 61', $first['blocks'] === 61 && $first['died'] === false, json_encode($first));
$frameB = $frameA + 8;
$dropsB = array_merge($dropsA, [$frameB]);
$both = stack_replay($stackSeed, $dropsB, 'medium', [$frameA, $frameB]);
revive_check('Stack: zweite Chance bei 61 greift',
    $both['blocks'] === 61 && $both['died'] === false
        && (int)$both['frames'] > $frameB + 1,
    json_encode($both));

$below = stack_replay($stackSeed, [0], 'medium', [0]);
revive_check('Stack: unter 25 keine Chance', $below['died'] === true && (int)$below['frames'] === 1, json_encode($below));
$tooMany = stack_replay($stackSeed, $dropsMiss, 'medium', [1, 2, 3]);
revive_check('Stack: drei Chancen abgelehnt', $tooMany['ok'] === false, json_encode($tooMany));
$priority25 = false;
$priority60 = false;
stack_consume_revive(10, [10 => true], 60, $priority25, $priority60);
revive_check('Stack: ab 60 wird zuerst die 60er-Chance verbraucht',
    $priority60 === true && $priority25 === false);

/**
 * Treffer bauen, die den Turm schneiden: je Block der beste Frame, der knapp
 * neben „perfekt“ liegt. So wird die Plattform schmal wie im echten Spiel.
 *
 * @return array{drops:int[],level:int,side:int,fp:array{x0:int,x1:int,z0:int,z1:int}}
 */
function revive_cut_drops(int $seed, int $target, array $cfg): array
{
    $fp   = stack_base_footprint($cfg);
    $rng  = $seed & 0xFFFFFFFF;
    $side = rng2048_next($rng) < 0.5 ? 1 : -1;
    $level = 1;
    $frame = 0;
    $drops = [];

    while ($level <= $target) {
        $s    = stack_block_setup($level, $fp, $cfg, $side);
        $axis = $s['axis'];
        $lo   = (int)$fp[$axis . '0'];
        $hi   = (int)$fp[$axis . '1'];
        $w    = $hi - $lo;

        // Bester Frame unterhalb des Perfekt-Fensters: kleinster Schnitt.
        $bestT  = -1;
        $bestOv = 0;
        for ($t = 0; $t < 20000; $t++) {
            $p   = stack_position((int)$s['side'], (int)$s['speed'], $t, (int)$s['R']);
            $bLo = $p - intdiv($w, 2);
            $ov  = min($hi, $bLo + $w) - max($lo, $bLo);
            if ($ov > $bestOv && $ov < $w - (int)$s['tol']) {
                $bestOv = $ov;
                $bestT  = $t;
            }
        }
        if ($bestT < 0) {
            throw new RuntimeException('Kein knapper Treffer gefunden');
        }

        $p   = stack_position((int)$s['side'], (int)$s['speed'], $bestT, (int)$s['R']);
        $bLo = $p - intdiv($w, 2);
        $fp[$axis . '0'] = max($lo, $bLo);
        $fp[$axis . '1'] = min($hi, $bLo + $w);

        $drops[] = $frame + $bestT;
        $frame   = $frame + $bestT + 1;
        $level++;
        $side = -$side;

        if ((int)$fp[$axis . '1'] - (int)$fp[$axis . '0'] < (int)$cfg['min_width']) {
            throw new RuntimeException('Turm wird vor Block ' . $target . ' zu schmal');
        }
    }

    return ['drops' => $drops, 'level' => $level, 'side' => $side, 'fp' => $fp];
}

/**
 * Perfekte Blöcke bis vor $target und ein Treffer auf $target, der den Turm
 * unter die Mindestbreite schneidet. So entsteht das Rundenende
 * „Turm zu schmal“.
 *
 * @return array{drops:int[],side:int}
 */
function revive_narrow_drops(int $seed, array $cfg, int $target = 25): array
{
    $fp = stack_base_footprint($cfg);
    $rng = $seed & 0xFFFFFFFF;
    $side = rng2048_next($rng) < 0.5 ? 1 : -1;
    $level = 1;
    $frame = 0;
    $streak = 0;
    $drops = [];

    for (; $level < $target; $level++) {
        $s = stack_block_setup($level, $fp, $cfg, $side);
        $axis = $s['axis'];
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
    $axis = $s['axis'];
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

/**
 * Erster Frame, in dem Block $level auf der vollen Startplattform perfekt
 * landet. -1 = kein Treffer.
 */
function revive_perfect_frame(array $cfg, int $level, int $side): int
{
    $fp = stack_base_footprint($cfg);
    $s = stack_block_setup($level, $fp, $cfg, $side);
    $axis = (string)$s['axis'];
    $half = intdiv((int)$s['width'], 2);
    for ($t = 0; $t < 20000; $t++) {
        $p = stack_position((int)$s['side'], (int)$s['speed'], $t, (int)$s['R']);
        $bLo = $p - $half;
        $ov = min((int)$fp[$axis . '1'], $bLo + (int)$s['width']) - max((int)$fp[$axis . '0'], $bLo);
        if ($ov >= (int)$s['width'] - (int)$s['tol']) return $t;
    }
    return -1;
}

$cfgStack = stack_config('medium');
$narrow = null;
try {
    $narrow = revive_narrow_drops($stackSeed, $cfgStack);
} catch (RuntimeException $e) {
    $narrow = null;
}
revive_check('Stack: 25. Treffer macht den Turm zu schmal', $narrow !== null,
    $narrow === null ? 'Aufbau fehlgeschlagen' : 'drops=25');

if ($narrow !== null) {
    $narrowFrame = (int)end($narrow['drops']);
    $narrowBase = stack_replay($stackSeed, $narrow['drops'], 'medium');
    revive_check('Stack: zu schmal beendet die Runde',
        $narrowBase['blocks'] === 25 && $narrowBase['narrow'] === true && $narrowBase['died'] === false,
        json_encode($narrowBase));
    $narrowRevive = stack_replay($stackSeed, $narrow['drops'], 'medium', [$narrowFrame]);
    revive_check('Stack: Extra-Chance nach zu schmalem Turm greift',
        $narrowRevive['blocks'] === 25 && $narrowRevive['narrow'] === false && $narrowRevive['died'] === false,
        json_encode($narrowRevive));

    // Der nächste Block startet nach dem Seitenwechsel mit voller Startbreite.
    $perfectT = revive_perfect_frame($cfgStack, 26, -$narrow['side']);
    revive_check('Stack: perfekter Block nach schmalem Ende gefunden', $perfectT >= 0);
    if ($perfectT >= 0) {
        $afterFrame = $narrowFrame + 1 + $perfectT;
        $narrowAfter = stack_replay($stackSeed, array_merge($narrow['drops'], [$afterFrame]), 'medium', [$narrowFrame]);
        revive_check('Stack: nach schmalem Ende geht es mit 26 perfekt weiter',
            $narrowAfter['ok'] && $narrowAfter['blocks'] === 26
                && (int)$narrowAfter['perfect'] === 25 && $narrowAfter['narrow'] === false,
            json_encode($narrowAfter));
    }
}

// Auch im Boss-Modus gilt „Turm zu schmal“ ab 60: Der Schmal-Treffer
// verbraucht die 60er-Chance (nicht die 25er), und Block 61 startet wieder
// auf der vollen Startplattform.
$cfgBossStack = stack_config('boss');
$narrow60 = null;
try {
    $narrow60 = revive_narrow_drops($stackSeed, $cfgBossStack, 60);
} catch (RuntimeException $e) {
    $narrow60 = null;
}
revive_check('Stack: 60. Treffer im Boss macht den Turm zu schmal', $narrow60 !== null,
    $narrow60 === null ? 'Aufbau fehlgeschlagen' : 'drops=60');

if ($narrow60 !== null) {
    $narrow60Frame = (int)end($narrow60['drops']);
    $narrow60Base = stack_replay($stackSeed, $narrow60['drops'], 'boss');
    revive_check('Stack: zu schmal bei 60 beendet die Boss-Runde',
        $narrow60Base['blocks'] === 60 && $narrow60Base['narrow'] === true && $narrow60Base['died'] === false,
        json_encode($narrow60Base));
    $narrow60Revive = stack_replay($stackSeed, $narrow60['drops'], 'boss', [$narrow60Frame]);
    revive_check('Stack: Narrow-Chance bei 60 greift und verbraucht die 60er-Marke',
        $narrow60Revive['blocks'] === 60 && $narrow60Revive['narrow'] === false
            && $narrow60Revive['died'] === false
            && ($narrow60Revive['used60'] ?? false) === true
            && ($narrow60Revive['used25'] ?? true) === false,
        json_encode($narrow60Revive));

    $perfect60T = revive_perfect_frame($cfgBossStack, 61, -$narrow60['side']);
    revive_check('Stack: perfekter Block 61 nach schmalem Ende bei 60 gefunden', $perfect60T >= 0);
    if ($perfect60T >= 0) {
        $after60Frame = $narrow60Frame + 1 + $perfect60T;
        $narrow60After = stack_replay($stackSeed, array_merge($narrow60['drops'], [$after60Frame]), 'boss', [$narrow60Frame]);
        revive_check('Stack: nach schmalem Ende bei 60 geht es mit perfektem Block 61 weiter',
            $narrow60After['ok'] && $narrow60After['blocks'] === 61
                && (int)$narrow60After['perfect'] === 60 && $narrow60After['narrow'] === false,
            json_encode($narrow60After));
    }
}

// Nach der Chance muss die Plattform wieder so groß wie am Anfang sein.
$cut = null;
try {
    $cut = revive_cut_drops($stackSeed, 25, $cfgStack);
} catch (RuntimeException $e) {
    $cut = null;
}
revive_check('Stack: schmaler 25er-Turm aufgebaut', $cut !== null,
    $cut === null ? 'Aufbau fehlgeschlagen' : 'Breite x=' . (int)$cut['fp']['x1'] - (int)$cut['fp']['x0']
        . ' z=' . (int)$cut['fp']['z1'] - (int)$cut['fp']['z0']);

if ($cut !== null) {
    $missCut = end($cut['drops']) + 7;
    $dropsCut = array_merge($cut['drops'], [$missCut]);
    $cutBase = stack_replay($stackSeed, $dropsCut, 'medium');
    revive_check('Stack: schmaler Turm endet bei 25 mit Fehlwurf',
        $cutBase['blocks'] === 25 && $cutBase['died'] === true
            && (int)$cutBase['frames'] === $missCut + 1,
        json_encode($cutBase));
    $missCutFrame = (int)$cutBase['frames'] - 1;

    // Perfekter Tipp für die volle Startplattform: Er ist nur dann perfekt,
    // wenn die Plattform nach der Chance wieder die Startbreite hat.
    $fresh  = stack_base_footprint($cfgStack);
    $next   = stack_block_setup($cut['level'], $fresh, $cfgStack, $cut['side']);
    $nLo    = (int)$fresh[$next['axis'] . '0'];
    $nHi    = (int)$fresh[$next['axis'] . '1'];
    $nHalf  = intdiv((int)$next['width'], 2);
    $perfectT = -1;
    for ($t = 0; $t < 4000; $t++) {
        $p   = stack_position((int)$next['side'], (int)$next['speed'], $t, (int)$next['R']);
        $bLo = $p - $nHalf;
        $ov  = min($nHi, $bLo + (int)$next['width']) - max($nLo, $bLo);
        if ($ov >= (int)$next['width'] - (int)$next['tol']) {
            $perfectT = $t;
            break;
        }
    }
    revive_check('Stack: perfekter Frame für die Startplattform gefunden', $perfectT >= 0);

    if ($perfectT >= 0) {
        $afterDrop = $missCutFrame + 1 + $perfectT;
        $after = stack_replay($stackSeed, array_merge($dropsCut, [$afterDrop]), 'medium', [$missCutFrame]);
        revive_check('Stack: Plattform nach der Chance wieder in Startgröße',
            $after['ok'] && $after['blocks'] === 26 && $after['died'] === false
                && (int)$after['perfect'] === (int)$cutBase['perfect'] + 1,
            json_encode($after));
    }
}

// ---------------------------------------------------------------- Flattervogel

/**
 * Autopilot aus scripts/boss-test.php, stoppt nach $target Röhren.
 * Danach fällt der Vogel, damit das Replay einen Todes-Frame hat.
 */
function revive_flappy_flaps(int $seed, int $target): array
{
    $cfg = flappy_config('medium');
    $scale = (int)$cfg['scale'];
    $maxFrames = (int)$cfg['max_frames'];
    $gravity = (int)$cfg['gravity'];
    $flapV = (int)$cfg['flap'];
    $maxFall = (int)$cfg['max_fall'];
    $scroll = (int)$cfg['scroll'];
    $interval = (int)$cfg['interval'];
    $birdX = (int)$cfg['bird_x'] * $scale;
    $birdR = (int)$cfg['bird_r'] * $scale;
    $pipeW = (int)$cfg['pipe_w'] * $scale;
    $gapH = (int)$cfg['gap_h'] * $scale;
    $margin = (int)$cfg['margin'] * $scale;
    $spawnX = (int)$cfg['world_w'] * $scale;
    $floorY = ((int)$cfg['world_h'] - (int)$cfg['ground_h']) * $scale;
    $span = ($floorY - $gapH - $margin) - $margin + 1;

    $rng = $seed & 0xFFFFFFFF;
    $y = (int)$cfg['bird_y'] * $scale;
    $vy = 0;
    $pipes = [];
    $flaps = [];
    $passed = 0;

    for ($frame = 0; $frame < $maxFrames; $frame++) {
        $targetY = (int)$cfg['bird_y'] * $scale;
        $bestX = PHP_INT_MAX;
        foreach ($pipes as $p) {
            if ($p['x'] + $pipeW <= $birdX - $birdR) continue;
            if ($p['x'] < $bestX) {
                $bestX = $p['x'];
                $targetY = $p['gap'] + intdiv($gapH, 2);
            }
        }
        if ($y + $vy + $gravity > $targetY + 24 * $scale) {
            $vy = $flapV;
            $flaps[] = $frame;
        }

        $vy += $gravity;
        if ($vy > $maxFall) $vy = $maxFall;
        $y += $vy;

        foreach ($pipes as $i => $p) $pipes[$i]['x'] = $p['x'] - $scroll;
        if ($frame % $interval === 0) {
            $pipes[] = [
                'x' => $spawnX,
                'gap' => $margin + (int)floor(rng2048_next($rng) * $span),
                'passed' => false,
            ];
        }
        foreach ($pipes as $i => $p) {
            if (!$p['passed'] && $p['x'] + $pipeW <= $birdX - $birdR) {
                $pipes[$i]['passed'] = true;
                $passed++;
            }
        }
        if ($passed >= $target) return $flaps;

        $top = $y - $birdR;
        $bottom = $y + $birdR;
        $left = $birdX - $birdR;
        $right = $birdX + $birdR;
        if ($bottom >= $floorY || $top <= 0) break;
        foreach ($pipes as $p) {
            if ($right > $p['x'] && $left < $p['x'] + $pipeW
                && ($top < $p['gap'] || $bottom > $p['gap'] + $gapH)) {
                break 2;
            }
        }
    }
    return $flaps;
}

$flappySeed30 = 0;
$flappyFlaps30 = [];
for ($seed = 1; $seed <= 80; $seed++) {
    $try = revive_flappy_flaps($seed, 30);
    $replay = flappy_replay($seed, $try, 'medium');
    if ($replay['ok'] && $replay['pipes'] >= 30 && $replay['died']) {
        $flappySeed30 = $seed;
        $flappyFlaps30 = $try;
        break;
    }
}
revive_check('Flappy: 30-Röhren-Lauf gefunden', $flappySeed30 > 0);
if ($flappySeed30 > 0) {
    $base = flappy_replay($flappySeed30, $flappyFlaps30, 'medium');
    $frameA = (int)$base['frames'] - 1;
    revive_check('Flappy: 30er-Lauf endet im Absturz', $base['died'] && $base['pipes'] >= 30, json_encode($base));

    $revived = flappy_replay($flappySeed30, $flappyFlaps30, 'medium', [$frameA]);
    revive_check('Flappy: Extra-Chance setzt den Flug fort',
        $revived['pipes'] === $base['pipes'] && (int)$revived['frames'] > $frameA + 1,
        json_encode($revived));
    $frameB = (int)$revived['frames'] - 1;
    $second = flappy_replay($flappySeed30, $flappyFlaps30, 'medium', [$frameA, $frameB]);
    revive_check('Flappy: nur eine Chance vor 60', (int)$second['frames'] === $frameB + 1, json_encode($second));

    $noFlaps = flappy_replay($flappySeed30, [], 'medium');
    $firstDeath = (int)$noFlaps['frames'] - 1;
    $low = flappy_replay($flappySeed30, [], 'medium', [$firstDeath]);
    revive_check('Flappy: unter 25 keine Chance',
        $low['died'] === true && (int)$low['frames'] === (int)$noFlaps['frames'],
        json_encode($low));
    $tooMany = flappy_replay($flappySeed30, $flappyFlaps30, 'medium', [1, 2, 3]);
    revive_check('Flappy: drei Chancen abgelehnt', $tooMany['ok'] === false, json_encode($tooMany));
}

$flappySeed61 = 0;
$flappyFlaps61 = [];
for ($seed = 1; $seed <= 40; $seed++) {
    $try = revive_flappy_flaps($seed, 61);
    $replay = flappy_replay($seed, $try, 'medium');
    if ($replay['ok'] && $replay['pipes'] >= 61 && $replay['died']) {
        $flappySeed61 = $seed;
        $flappyFlaps61 = $try;
        break;
    }
}
revive_check('Flappy: 61-Röhren-Lauf gefunden', $flappySeed61 > 0);
if ($flappySeed61 > 0) {
    $base = flappy_replay($flappySeed61, $flappyFlaps61, 'medium');
    $frameA = (int)$base['frames'] - 1;
    $revived = flappy_replay($flappySeed61, $flappyFlaps61, 'medium', [$frameA]);
    $frameB = (int)$revived['frames'] - 1;
    $both = flappy_replay($flappySeed61, $flappyFlaps61, 'medium', [$frameA, $frameB]);
    revive_check('Flappy: zweite Chance bei 61 greift',
        $both['pipes'] === $base['pipes'] && (int)$both['frames'] > $frameB + 1,
        json_encode($both));
}

echo $failed
    ? "\nMindestens eine Extra-Chancen-Replay-Prüfung ist fehlgeschlagen.\n"
    : "\nAlle Extra-Chancen-Replay-Prüfungen bestanden.\n";
exit($failed ? 1 : 0);
