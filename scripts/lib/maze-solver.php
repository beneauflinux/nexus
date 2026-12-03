<?php
/**
 * Testhilfe: Findet eine Zugfolge, die alle Bodenfelder eines Labyrinths
 * bemalt. Nur für kleine Level (n <= 7), damit der Zustandsraum überschaubar
 * bleibt. Wird von scripts/maze-test.php und scripts/smoke.php genutzt.
 *
 * @return list<int>|null
 */
function maze_solve_route(array $level): ?array
{
    $n = (int)($level['n'] ?? 0);
    $walls = (string)($level['walls'] ?? '');
    $start = (int)($level['start'] ?? -1);
    $total = $n * $n;
    if ($n < 5 || $n > 7 || strlen($walls) !== $total || $start < 0 || $start >= $total) {
        return null;
    }

    $floorMask = 0;
    for ($i = 0; $i < $total; $i++) {
        if ($walls[$i] === '0') $floorMask |= (1 << $i);
    }
    if (($floorMask & (1 << $start)) === 0) return null;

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
