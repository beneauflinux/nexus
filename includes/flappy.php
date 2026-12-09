<?php
/**
 * Flattervogel – serverseitige, deterministische Spielsimulation.
 * ============================================================================
 * Der Client bekommt beim Start einen Seed und baut daraus dieselben Röhren.
 * Beim Abschluss sendet er NUR die Frames seiner Flügelschläge. Der Server
 * spielt die Runde damit komplett neu ab, zählt die passierten Röhren selbst
 * und erkennt den Absturz – Punkte lassen sich also nicht fälschen.
 *
 * Determinismus: 60 feste Schritte pro Sekunde und Ganzzahl-Physik in
 * 1/16 Pixeln (FLAPPY_SCALE). JS und PHP rechnen dadurch bit-identisch.
 * Röhren kommen aus rng2048_next() (mulberry32), das im Client identisch
 * nachgebaut ist.
 *
 * Einheiten: Längen in 1/16 px, Geschwindigkeiten in 1/16 px pro Frame,
 * Beschleunigung in 1/16 px pro Frame².
 */

require_once __DIR__ . '/game2048.php'; // rng2048_next (mulberry32)

/**
 * Schwierigkeitsgrade – nur die Werte, die vom Normalmaß abweichen.
 * Client (api/flappy-start.php liefert die Config) und Replay nutzen exakt
 * dieselben Zahlen, dadurch bleibt die Runde serverseitig nachspielbar.
 */
function flappy_difficulties(): array
{
    return [
        'easy'   => ['gap_h' => 175, 'scroll' => 30, 'interval' => 110],
        'medium' => [],
        'hard'   => ['gap_h' => 130, 'scroll' => 44, 'interval' => 84],
        // Boss: engere Lücken, schnellerer Scroll und ein Endlosziel. Die
        // Runde endet erst mit dem Absturz; 20 Röhren bezwingen den Boss,
        // 100 Röhren sind die Meistermarke. Das großzügigere Frame-Limit
        // verhindert, dass lange gültige Bossflüge abgelehnt werden.
        'boss'   => [
            'gap_h' => 120, 'scroll' => 50, 'interval' => 80,
            'max_frames' => 43200, 'boss_target' => 20, 'boss_elite' => 100,
        ],
    ];
}

/** Punkte-Faktor je Schwierigkeitsgrad – leichter fliegen bringt weniger. */
function flappy_points_factor(string $difficulty): float
{
    return ['easy' => 0.75, 'hard' => 1.25, 'boss' => 1.5][$difficulty] ?? 1.0;
}

/** Spielkonstanten – werden auch an den Client ausgeliefert. */
function flappy_config(?string $difficulty = null): array
{
    $grades = flappy_difficulties();
    $d = ($difficulty !== null && isset($grades[$difficulty])) ? $difficulty : 'medium';

    return array_merge([
        'fps'         => 60,
        'scale'       => 16,      // 1 px = 16 Einheiten

        'world_w'     => 360,     // logische Breite in px
        'world_h'     => 640,     // logische Höhe in px
        'ground_h'    => 80,      // Bodenbereich in px

        'bird_x'      => 96,      // feste x-Position des Vogels in px
        'bird_y'      => 300,     // Startposition in px
        'bird_r'      => 12,      // halbe Trefferbox in px

        'gravity'     => 8,       // +0,5 px/Frame²
        'flap'        => -120,    // Sprung auf -7,5 px/Frame
        'max_fall'    => 200,     // max. 12,5 px/Frame
        'scroll'      => 36,      // 2,25 px/Frame

        'pipe_w'      => 60,      // px
        'gap_h'       => 150,     // px
        'interval'    => 96,      // Frames zwischen zwei Röhren
        'margin'      => 64,      // Mindestabstand der Lücke zu Decke/Boden

        'max_frames'  => 21600,   // 6 Minuten – harte Obergrenze fürs Replay

        // Nur der Boss-Modus setzt eine Siegmarke; normale Runden enden mit
        // dem Absturz und werden wie bisher ab 10 Röhren als Sieg gewertet.
        // Boss-Runden laufen über die Marke hinaus endlos weiter.
        'boss_target' => 0,
        'boss_elite'  => 0,
    ], $grades[$d]);
}

/**
 * Persönliche Bestwerte je Schwierigkeitsstufe aus der Datenbank.
 *
 * Ein Bestwert darf nicht aus dem localStorage des Geräts stammen: Sonst
 * zeigt ein Gerät einen Rekord, der nie gespeichert wurde, während andere
 * Geräte desselben Kontos ihn nicht kennen. Quelle sind ausschließlich die
 * serverseitig geprüften Runden in game_scores.
 *
 * @return array{easy:int,medium:int,hard:int,boss:int}
 */
function flappy_personal_bests(int $userId): array
{
    $bests = ['easy' => 0, 'medium' => 0, 'hard' => 0, 'boss' => 0];
    $rows = dbq(
        "SELECT gs.difficulty, MAX(gs.score_value) AS best
           FROM game_scores gs
           JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ? AND g.game_key = 'flappy'
          GROUP BY gs.difficulty",
        [$userId]
    )->fetchAll();

    foreach ($rows as $row) {
        $difficulty = (string)($row['difficulty'] ?? '');
        if (isset($bests[$difficulty])) {
            $bests[$difficulty] = max($bests[$difficulty], (int)($row['best'] ?? 0));
        }
    }

    return $bests;
}

/**
 * Runde nachspielen.
 *
 * @param int    $seed       Seed der Session
 * @param int[]  $flaps      Frames mit Flügelschlag (aufsteigend)
 * @param string $difficulty Schwierigkeitsgrad der Session
 * @param int[]  $revives    Frames, an denen eine Extra-Chance genutzt wurde
 * @return array{ok:bool,error?:string,pipes?:int,frames?:int,died?:bool}
 */
function flappy_replay(int $seed, array $flaps, string $difficulty = 'medium', array $revives = []): array
{
    $cfg = flappy_config($difficulty);

    $scale    = (int)$cfg['scale'];
    $maxFrames = (int)$cfg['max_frames'];
    $gravity  = (int)$cfg['gravity'];
    $flapV    = (int)$cfg['flap'];
    $maxFall  = (int)$cfg['max_fall'];
    $scroll   = (int)$cfg['scroll'];
    $interval = (int)$cfg['interval'];

    $birdX  = (int)$cfg['bird_x'] * $scale;
    $birdR  = (int)$cfg['bird_r'] * $scale;
    $pipeW  = (int)$cfg['pipe_w'] * $scale;
    $gapH   = (int)$cfg['gap_h'] * $scale;
    $margin = (int)$cfg['margin'] * $scale;
    $spawnX = (int)$cfg['world_w'] * $scale;
    $floorY = ((int)$cfg['world_h'] - (int)$cfg['ground_h']) * $scale;
    $span   = ($floorY - $gapH - $margin) - $margin + 1;

    // Flügelschläge als Set; Frames außerhalb der Runde sind ungültig.
    $flapSet = [];
    foreach ($flaps as $f) {
        $f = (int)$f;
        if ($f < 0 || $f >= $maxFrames) {
            return ['ok' => false, 'error' => 'Flügelschlag liegt außerhalb der Runde'];
        }
        $flapSet[$f] = true;
    }

    // Extra-Chancen als Set; höchstens zwei und nur an Todes-Frames.
    if (count($revives) > 2) {
        return ['ok' => false, 'error' => 'Zu viele Extra-Chancen'];
    }
    $reviveSet = [];
    $prevRevive = -1;
    foreach ($revives as $f) {
        $f = (int)$f;
        if ($f < 0 || $f >= $maxFrames) {
            return ['ok' => false, 'error' => 'Extra-Chance liegt außerhalb der Runde'];
        }
        if ($f <= $prevRevive) {
            return ['ok' => false, 'error' => 'Extra-Chancen sind nicht aufsteigend'];
        }
        $reviveSet[$f] = true;
        $prevRevive = $f;
    }

    $rng    = $seed & 0xFFFFFFFF;
    $y      = (int)$cfg['bird_y'] * $scale;
    $vy     = 0;
    $pipes  = [];   // ['x' => int, 'gap' => int, 'passed' => bool]
    $passed = 0;
    $frames = 0;
    $died   = false;
    $used25 = false;   // Extra-Chance ab 25 Röhren
    $used60 = false;   // Extra-Chance ab 60 Röhren

    for ($frame = 0; $frame < $maxFrames; $frame++) {
        $frames = $frame + 1;

        if (isset($flapSet[$frame])) $vy = $flapV;

        $vy += $gravity;
        if ($vy > $maxFall) $vy = $maxFall;
        $y += $vy;

        foreach ($pipes as $i => $p) {
            $pipes[$i]['x'] = $p['x'] - $scroll;
        }

        if ($frame % $interval === 0) {
            // rng2048_next() liefert [0,1) – die Lücke bleibt so im Bereich.
            $pipes[] = [
                'x'      => $spawnX,
                'gap'    => $margin + (int)floor(rng2048_next($rng) * $span),
                'passed' => false,
            ];
        }

        foreach ($pipes as $i => $p) {
            if (!$p['passed'] && $p['x'] + $pipeW <= $birdX - $birdR) {
                $pipes[$i]['passed'] = true;
                $passed++;
            }
        }

        $top    = $y - $birdR;
        $bottom = $y + $birdR;
        $left   = $birdX - $birdR;
        $right  = $birdX + $birdR;

        $hit = $bottom >= $floorY || $top <= 0;
        if (!$hit) {
            foreach ($pipes as $p) {
                if ($right > $p['x'] && $left < $p['x'] + $pipeW) {
                    if ($top < $p['gap'] || $bottom > $p['gap'] + $gapH) {
                        $hit = true;
                        break;
                    }
                }
            }
        }

        if ($hit) {
            // Extra-Chance: einmal ab 25 und einmal ab 60 Röhren. Der
            // Todes-Frame bleibt in der Aufzeichnung, damit der Client und
            // dieses Replay dieselbe Stelle fortsetzen.
            $revive = false;
            if (isset($reviveSet[$frame])) {
                if ($passed >= 25 && !$used25) {
                    $used25 = true;
                    $revive = true;
                } elseif ($passed >= 60 && !$used60) {
                    $used60 = true;
                    $revive = true;
                }
            }
            if ($revive) {
                // Zurück an den Start: neue Röhren, Punkte und Frame bleiben.
                $y = (int)$cfg['bird_y'] * $scale;
                $vy = 0;
                $pipes = [];
                continue;
            }
            $died = true;
            break;
        }
    }

    return ['ok' => true, 'pipes' => $passed, 'frames' => $frames, 'died' => $died];
}
