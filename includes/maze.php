<?php
/**
 * Labyrinth malen – serverseitige Level und Zugprüfung.
 *
 * Der Client bekommt beim Start eine deterministisch erzeugte Runde. Beim
 * Einreichen sendet er nur die Zugfolge je Level; der Server spielt sie auf
 * den gespeicherten Leveln nach und zählt bemalte Felder, Züge und Sterne
 * selbst. Gefälschte Level-, Stern- oder Zugangaben werden damit ignoriert.
 */

/** Größe (ungerade) und Par-Faktor je Schwierigkeitsgrad. */
function maze_config(string $difficulty): array
{
    return match ($difficulty) {
        'easy'   => ['n' => 7,  'level_count' => 15],
        'hard'   => ['n' => 11, 'level_count' => 15],
        default  => ['n' => 9,  'level_count' => 15],
    };
}

/** Ein Labyrinth-Level für eine ganze Runde erzeugen. */
function maze_generate_round(string $difficulty, int $seed): array
{
    $cfg = maze_config($difficulty);
    $state = $seed & 0x7fffffff;
    if ($state === 0) $state = 1;

    $levels = [];
    for ($i = 0; $i < $cfg['level_count']; $i++) {
        $levels[] = maze_generate_level((int)$cfg['n'], $state, $i);
    }

    return [
        'seed'       => $seed,
        'difficulty' => $difficulty,
        'levels'     => $levels,
    ];
}

/** Linearer Kongruenzgenerator – stabil und ohne externe Abhängigkeiten. */
function maze_rng_next(int &$state): int
{
    $state = (int)((($state * 1664525 + 1013904223) & 0xFFFFFFFF));
    return $state;
}

function maze_rng_int(int &$state, int $max): int
{
    if ($max <= 1) return 0;
    return maze_rng_next($state) % $max;
}

/**
 * Erzeugt ein perfektes Labyrinth (rekursiver Backtracker) auf einem
 * ungeraden Raster. Rückgabe enthält Wände als String aus 0/1.
 */
function maze_generate_level(int $n, int &$rng, int $index): array
{
    if ($n < 5 || $n % 2 === 0) $n = 7;
    $total = $n * $n;
    $wall = array_fill(0, $total, 1);

    $cellCount = intdiv($n - 1, 2); // erreichbare Zellen bei 1,3,5,…
    $sr = 1 + 2 * maze_rng_int($rng, $cellCount);
    $sc = 1 + 2 * maze_rng_int($rng, $cellCount);
    $start = $sr * $n + $sc;
    $wall[$start] = 0;

    $dirs = [[-2, 0], [2, 0], [0, -2], [0, 2]];
    $stack = [[$sr, $sc]];
    $visited = [$start => true];

    while ($stack) {
        [$r, $c] = $stack[count($stack) - 1];
        $candidates = [];
        foreach ($dirs as [$dr, $dc]) {
            $nr = $r + $dr;
            $nc = $c + $dc;
            if ($nr < 1 || $nc < 1 || $nr >= $n - 1 || $nc >= $n - 1) continue;
            $ni = $nr * $n + $nc;
            if (!isset($visited[$ni])) $candidates[] = [$nr, $nc, $dr, $dc];
        }

        if (!$candidates) {
            array_pop($stack);
            continue;
        }

        [$nr, $nc, $dr, $dc] = $candidates[maze_rng_int($rng, count($candidates))];
        $between = ($r + intdiv($dr, 2)) * $n + ($c + intdiv($dc, 2));
        $ni = $nr * $n + $nc;
        $wall[$between] = 0;
        $wall[$ni] = 0;
        $visited[$ni] = true;
        $stack[] = [$nr, $nc];
    }

    // Start auf einem zufälligen Bodenfeld, damit nicht immer dieselbe Ecke
    // benutzt wird. Alle Bodenfelder sind durch den Generator verbunden.
    $floors = [];
    foreach ($wall as $i => $w) {
        if ($w === 0) $floors[] = $i;
    }
    $start = $floors[maze_rng_int($rng, count($floors))];
    $floorCount = count($floors);

    return [
        'n'           => $n,
        'index'       => $index,
        'walls'       => implode('', $wall),
        'start'       => $start,
        'floor_count' => $floorCount,
        // Realistischer Richtwert: ein Rutschzug bemalt im Schnitt zwei Felder.
        'par'         => max(1, (int)ceil($floorCount / 2)),
    ];
}

/** Level aus dem Session-Zustand in ein prüfbares Brett umwandeln. */
function maze_level_array(array $level): ?array
{
    $n = (int)($level['n'] ?? 0);
    $walls = (string)($level['walls'] ?? '');
    if ($n < 5 || $n > 15 || $n % 2 === 0 || strlen($walls) !== $n * $n) return null;
    if (preg_match('/[^01]/', $walls)) return null;

    $start = (int)($level['start'] ?? -1);
    if ($start < 0 || $start >= $n * $n || $walls[$start] !== '0') return null;

    $floorCount = 0;
    for ($i = 0; $i < $n * $n; $i++) {
        if ($walls[$i] === '0') $floorCount++;
    }
    if ($floorCount < 2) return null;

    return [
        'n'           => $n,
        'walls'       => $walls,
        'start'       => $start,
        'floor_count' => $floorCount,
        'par'         => max(1, (int)($level['par'] ?? ceil($floorCount / 2))),
    ];
}

/**
 * Spielt die eingereichten Zugfolgen serverseitig nach.
 *
 * Codierung je Zug: 0..3 = Rutschen in Richtung (oben, unten, links, rechts),
 * 4..7 = Einzelschritt auf ein bereits bemaltes Nachbarfeld.
 *
 * @return array{ok:bool,error?:string,levels?:int,moves?:int,stars?:int,perfect?:int,details?:array}
 */
function maze_replay_routes(array $levels, array $routes): array
{
    if (!is_array($routes) || !$routes) {
        return ['ok' => false, 'error' => 'Zugfolge fehlt.'];
    }

    $dirs = [[-1, 0], [1, 0], [0, -1], [0, 1]];
    $totalMoves = 0;
    $totalStars = 0;
    $perfect = 0;
    $details = [];

    foreach (array_values($routes) as $li => $route) {
        if (!isset($levels[$li])) {
            return ['ok' => false, 'error' => 'Zu viele Level eingereicht.'];
        }
        $level = maze_level_array((array)$levels[$li]);
        if ($level === null) {
            return ['ok' => false, 'error' => 'Ungültiges Level.'];
        }
        if (!is_array($route) || !$route || count($route) > 5000) {
            return ['ok' => false, 'error' => 'Ungültige Zugfolge.'];
        }

        $n = $level['n'];
        $wall = $level['walls'];
        $start = $level['start'];
        $painted = array_fill(0, $n * $n, 0);
        $painted[$start] = 1;
        $paintedCount = 1;
        $player = $start;
        $moves = 0;
        $completed = false;

        foreach (array_values($route) as $step => $raw) {
            if (!is_numeric($raw)) {
                return ['ok' => false, 'error' => 'Ungültiger Zug.'];
            }
            $code = (int)$raw;
            if ($code < 0 || $code > 7) {
                return ['ok' => false, 'error' => 'Ungültiger Zug.'];
            }

            if ($code >= 4) {
                $dir = $code - 4;
                $dr = $dirs[$dir][0];
                $dc = $dirs[$dir][1];
                $r = intdiv($player, $n) + $dr;
                $c = ($player % $n) + $dc;
                if ($r < 0 || $c < 0 || $r >= $n || $c >= $n) {
                    return ['ok' => false, 'error' => 'Schritt führt aus dem Labyrinth.'];
                }
                $idx = $r * $n + $c;
                if ($wall[$idx] !== '0' || !$painted[$idx]) {
                    return ['ok' => false, 'error' => 'Schritt auf kein bemaltes Feld.'];
                }
                $player = $idx;
            } else {
                $dr = $dirs[$code][0];
                $dc = $dirs[$code][1];
                $r = intdiv($player, $n) + $dr;
                $c = ($player % $n) + $dc;
                $last = $player;
                while ($r >= 0 && $c >= 0 && $r < $n && $c < $n) {
                    $idx = $r * $n + $c;
                    if ($wall[$idx] !== '0') break;
                    if (!$painted[$idx]) {
                        $painted[$idx] = 1;
                        $paintedCount++;
                    }
                    $last = $idx;
                    $r += $dr;
                    $c += $dc;
                }
                if ($last === $player) {
                    return ['ok' => false, 'error' => 'Rutschzug bewegt sich nicht.'];
                }
                $player = $last;
                $moves++;
            }

            if ($paintedCount >= $level['floor_count']) {
                if ($step !== count($route) - 1) {
                    return ['ok' => false, 'error' => 'Züge nach dem letzten Feld.'];
                }
                $completed = true;
            }
        }

        if (!$completed || $paintedCount < $level['floor_count']) {
            return ['ok' => false, 'error' => 'Level nicht vollständig bemalt.'];
        }

        $stars = maze_stars_for($moves, $level['par']);
        $totalMoves += $moves;
        $totalStars += $stars;
        if ($stars === 3) $perfect++;
        $details[] = [
            'level' => $li + 1,
            'moves' => $moves,
            'par'   => $level['par'],
            'stars' => $stars,
            'floor' => $level['floor_count'],
        ];
    }

    return [
        'ok'      => true,
        'levels'  => count($details),
        'moves'   => $totalMoves,
        'stars'   => $totalStars,
        'perfect' => $perfect,
        'details' => $details,
    ];
}

/** Sterne wie im Client: 3 knapp am Par, 2 im erweiterten Fenster, sonst 1. */
function maze_stars_for(int $moves, int $par): int
{
    $three = (int)ceil($par * 1.1) + 2;
    $two = (int)ceil($par * 1.5) + 5;
    if ($moves <= $three) return 3;
    if ($moves <= $two) return 2;
    return 1;
}
