<?php
/**
 * 2048 – serverseitiges Replay.
 * ============================================================================
 * Der Client spielt wie gewohnt, sendet beim Abschluss aber Seed und
 * Zugfolge. Der Server spielt die Partie mit denselben Regeln nach und
 * berechnet Score und höchste Kachel selbst. Ein gefälschter Score fällt
 * dadurch auf (der nachgespielte Wert weicht ab).
 *
 * RNG: mulberry32 (bit-identisch zur Client-Implementierung in
 * games/2048/game.js). 32-Bit-Arithmetik ohne 64-Bit-Überlauf über mul32().
 */

/** 32-Bit-Multiplikation (mod 2^32) ohne Überlauf. */
function mul32(int $a, int $b): int
{
    $a &= 0xFFFFFFFF;
    $b &= 0xFFFFFFFF;
    $aL = $a & 0xFFFF;
    $aH = ($a >> 16) & 0xFFFF;
    $bL = $b & 0xFFFF;
    $bH = ($b >> 16) & 0xFFFF;

    $low  = $aL * $bL;
    $mid  = (($aH * $bL) + ($aL * $bH)) & 0xFFFF;
    return (($mid << 16) + $low) & 0xFFFFFFFF;
}

/**
 * Nächster mulberry32-Wert (0 ≤ x < 1); $state wird fortgeschrieben.
 * Muss exakt der JS-Version in games/2048/game.js entsprechen:
 *   a = (a + 0x6D2B79F5) | 0;
 *   t = imul(a ^ a >>> 15, 1 | a);
 *   t = (t + imul(t ^ t >>> 7, 61)) ^ t;
 *   return ((t ^ t >>> 14) >>> 0) / 4294967296;
 */
function rng2048_next(int &$state): float
{
    $state = ($state + 0x6D2B79F5) & 0xFFFFFFFF;
    $t = ($state ^ ($state >> 15)) & 0xFFFFFFFF;
    $t = mul32($t, $state | 1);
    $tOld = $t;
    $t = ($t + mul32(($tOld ^ ($tOld >> 7)) & 0xFFFFFFFF, $tOld | 61)) & 0xFFFFFFFF;
    $t = ($t ^ $tOld) & 0xFFFFFFFF;
    $t = ($t ^ ($t >> 14)) & 0xFFFFFFFF;
    return $t / 4294967296;
}

/** Indizes einer Linie in Bewegungsrichtung (0=oben, 1=rechts, 2=unten, 3=links). */
function line2048_indices(int $dir, int $n): array
{
    $line = [];
    for ($k = 0; $k < 4; $k++) {
        if ($dir === 3)      { $r = $n;     $c = $k; }
        elseif ($dir === 1)  { $r = $n;     $c = 3 - $k; }
        elseif ($dir === 0)  { $r = $k;     $c = $n; }
        else                 { $r = 3 - $k; $c = $n; }
        $line[] = $r * 4 + $c;
    }
    return $line;
}

/**
 * Einen Zug ausführen (Regeln wie im Client).
 * @param int[] $grid 16 Felder
 * @return bool true, wenn sich etwas bewegt hat
 */
function move2048(array &$grid, int $dir, int &$score): bool
{
    $moved = false;

    for ($n = 0; $n < 4; $n++) {
        $line = line2048_indices($dir, $n);

        $values = [];
        foreach ($line as $idx) {
            if ($grid[$idx] !== 0) $values[] = $grid[$idx];
        }

        // Komprimieren + einmaliges Verschmelzen gleicher Nachbarn
        $result = [];
        $count = count($values);
        for ($i = 0; $i < $count; $i++) {
            if ($i + 1 < $count && $values[$i] === $values[$i + 1]) {
                $merged = $values[$i] * 2;
                $score += $merged;
                $result[] = $merged;
                $i++;
                $moved = true;
            } else {
                $result[] = $values[$i];
            }
        }

        for ($k = 0; $k < 4; $k++) {
            $newValue = $result[$k] ?? 0;
            if ($grid[$line[$k]] !== $newValue) $moved = true;
            $grid[$line[$k]] = $newValue;
        }
    }

    return $moved;
}

/** Neue Kachel setzen (verbraucht RNG wie im Client). */
function spawn2048(array $grid, int &$state): array
{
    $empty = [];
    for ($i = 0; $i < 16; $i++) if ($grid[$i] === 0) $empty[] = $i;
    if (!$empty) return $grid; // wie im Client: kein RNG-Verbrauch

    $idx = $empty[(int)floor(rng2048_next($state) * count($empty))];
    $grid[$idx] = rng2048_next($state) < 0.9 ? 2 : 4;
    return $grid;
}

/**
 * Partie aus Seed + Zugfolge nachspielen.
 * @param int[] $moves Richtungen 0..3
 * @return array{0:int,1:int,2:int[]} [score, maxTile, grid]
 */
function replay2048(int $seed, array $moves): array
{
    $state = $seed & 0xFFFFFFFF;
    $grid  = array_fill(0, 16, 0);
    $score = 0;

    // Erste Kachel (Client: Zeile, Spalte, Wert)
    $r = (int)floor(rng2048_next($state) * 4);
    $c = (int)floor(rng2048_next($state) * 4);
    $grid[$r * 4 + $c] = rng2048_next($state) < 0.9 ? 2 : 4;

    // Zweite Kachel
    $grid = spawn2048($grid, $state);

    foreach ($moves as $dir) {
        if (!move2048($grid, (int)$dir, $score)) {
            json_error('Zugfolge ungültig – Ergebnis nicht nachvollziehbar.');
        }
        $grid = spawn2048($grid, $state);
    }

    return [$score, max($grid), $grid];
}
