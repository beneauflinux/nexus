<?php
/**
 * Memory – serverseitiges Replay.
 * ============================================================================
 * Der Client sendet Seed, Kartenset und die Reihenfolge der aufgedeckten
 * Karten. Der Server mischt das Deck mit demselben RNG, spielt die Aufdeck-
 * folge nach und zählt Züge sowie gefundene Paare selbst. Ein gefälschtes
 * Ergebnis (andere Züge, nicht gefundene Paare) fällt dadurch auf.
 *
 * RNG: mulberry32 (bit-identisch zu createRng() in games/memory/game.js).
 */

require_once __DIR__ . '/game2048.php'; // rng2048_next (mulberry32)

/** Kartensets – identisch zu SETS in games/memory/game.js. */
function memory_sets(): array
{
    static $sets = null;
    if ($sets !== null) return $sets;

    $sets = [
        'animals' => ['🐱', '🐶', '🦊', '🐼', '🦁', '🐸', '🐵', '🦉', '🐷', '🐨', '🦄', '🐢', '🐰', '🦋', '🐙', '🦖', '🐝', '🦜'],
        'space'   => ['🚀', '🪐', '⭐', '🌙', '☄️', '🛸', '🌍', '🔭', '🌠', '🌌', '☀️', '🛰️', '🌚', '🌝', '💫', '⚡', '🔮', '🌞'],
        'food'    => ['🍕', '🍔', '🌮', '🍩', '🍓', '🧁', '🍎', '🍇', '🥑', '🍟', '🍿', '🧀', '🌭', '🥨', '🍪', '🍫', '🍬', '🍉'],
    ];
    return $sets;
}

/** Paaranzahl je Schwierigkeitsgrad. */
function memory_pairs(string $difficulty): int
{
    return ['easy' => 8, 'medium' => 12, 'hard' => 18][$difficulty] ?? 8;
}

/** Fisher-Yates mit dem Seed-RNG. */
function memory_shuffle(array &$arr, int &$rng): void
{
    for ($i = count($arr) - 1; $i > 0; $i--) {
        $j = (int)floor(rng2048_next($rng) * ($i + 1));
        [$arr[$i], $arr[$j]] = [$arr[$j], $arr[$i]];
    }
}

/** Deck wie im Client: `pairs` Symbole ziehen, doppeln, mischen. */
function memory_deck(string $set, int $pairs, int $seed): array
{
    $rng = $seed & 0xFFFFFFFF;
    $symbols = memory_sets()[$set];
    memory_shuffle($symbols, $rng);

    $deck = [];
    foreach (array_slice($symbols, 0, $pairs) as $symbol) {
        $deck[] = $symbol;
        $deck[] = $symbol;
    }
    memory_shuffle($deck, $rng);
    return $deck;
}

/**
 * Aufdeck-Log nachspielen.
 * @param int[] $reveals Kartenindizes in Aufdeck-Reihenfolge
 * @return array{ok:bool,error?:string,moves?:int,found?:int}
 */
function memory_replay(string $set, int $pairs, int $seed, array $reveals): array
{
    $deck = memory_deck($set, $pairs, $seed);
    $size = count($deck);
    $count = count($reveals);

    if ($count === 0) return ['ok' => false, 'error' => 'Zugfolge fehlt'];
    if ($count % 2 !== 0) return ['ok' => false, 'error' => 'Zugfolge unvollständig'];
    if ($count > $pairs * 8) return ['ok' => false, 'error' => 'Zugfolge zu lang'];

    $matched = array_fill(0, $size, false);
    $moves = 0;
    $found = 0;

    for ($i = 0; $i < $count; $i += 2) {
        $a = $reveals[$i];
        $b = $reveals[$i + 1];

        if ($a < 0 || $a >= $size || $b < 0 || $b >= $size) {
            return ['ok' => false, 'error' => 'Ungültige Karte'];
        }
        if ($a === $b) return ['ok' => false, 'error' => 'Ungültiger Zug'];
        if ($matched[$a] || $matched[$b]) {
            return ['ok' => false, 'error' => 'Karte war bereits gefunden'];
        }

        $moves++;
        if ($deck[$a] === $deck[$b]) {
            $matched[$a] = true;
            $matched[$b] = true;
            $found++;
        }
    }

    if ($found !== $pairs) {
        return ['ok' => false, 'error' => 'Runde nicht abgeschlossen (' . $found . '/' . $pairs . ')'];
    }

    return ['ok' => true, 'moves' => $moves];
}
