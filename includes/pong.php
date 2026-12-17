<?php
/**
 * Pong – deterministische Server-Simulation.
 * ============================================================================
 * Der Client sendet beim Abschluss nur seine Schlägerziele als {tick, y}.
 * Ball, Schläger, Kollisionen, Punkte, KI und Matchende entstehen
 * ausschließlich aus dem Seed der Session und diesen Eingaben. Der Server
 * spielt die Partie mit derselben Simulation wie games/pong/engine.js nach.
 *
 * Einheiten: 1/1000 logisches Pixel, 120 feste Ticks pro Sekunde.
 * Das Spielfeld ist 960 × 540 logische Pixel (16:9).
 *
 * Zwei-Spieler-Vorbereitung: pong_replay() nimmt Eingaben für beide Seiten
 * entgegen. mode='ai' steuert die rechte Seite per KI; mode='local' und
 * mode='online' nutzen rechte Eingaben. Die aktuelle Oberfläche und Wertung
 * verwenden ausschließlich mode='ai'.
 */

require_once __DIR__ . '/game2048.php'; // rng2048_next (mulberry32)

const PONG_TICK_RATE = 120;
const PONG_WIDTH = 960000;      // 960 px
const PONG_HEIGHT = 540000;     // 540 px
const PONG_SCALE = 1000;
const PONG_BALL_R = 7000;       // 7 px
const PONG_PADDLE_W = 14000;    // 14 px
const PONG_PADDLE_H = 96000;    // 96 px
const PONG_LEFT_X = 30000;      // 30 px
const PONG_RIGHT_X = 930000;    // 930 px
const PONG_LEFT_FACE = 37000;   // rechte Kante des linken Schlägers
const PONG_RIGHT_FACE = 923000; // linke Kante des rechten Schlägers
const PONG_PADDLE_MIN_Y = 48000;
const PONG_PADDLE_MAX_Y = 492000;
const PONG_PLAYER_SPEED = 7200;
const PONG_MAX_TICKS = 43200;   // 6 Minuten bei 120 Hz
const PONG_MAX_INPUTS = 50000;
const PONG_RALLY_FLAG = 15;     // 15 Schlägertreffer in einer Rallye

/** Vier Stufen inklusive Boss. */
function pong_difficulties(): array
{
    return [
        'easy' => [
            'label' => 'Leicht',
            'ai_speed' => 3600,
            'ai_reaction' => 24,
            'ai_error' => 160000,
            'ai_predict' => false,
            'base_speed' => 3600,
            'target_goals' => 7,
        ],
        'medium' => [
            'label' => 'Mittel',
            'ai_speed' => 4600,
            'ai_reaction' => 16,
            'ai_error' => 110000,
            'ai_predict' => true,
            'base_speed' => 4200,
            'target_goals' => 7,
        ],
        'hard' => [
            'label' => 'Schwer',
            'ai_speed' => 5600,
            'ai_reaction' => 10,
            'ai_error' => 85000,
            'ai_predict' => true,
            'base_speed' => 4800,
            'target_goals' => 7,
        ],
        'boss' => [
            'label' => 'Boss',
            'ai_speed' => 6600,
            'ai_reaction' => 6,
            'ai_error' => 65000,
            'ai_predict' => true,
            'base_speed' => 5400,
            'target_goals' => 11,
        ],
    ];
}

/** Konfiguration für Client und Replay. */
function pong_config(?string $difficulty = null, string $mode = 'ai'): array
{
    $grades = pong_difficulties();
    $d = ($difficulty !== null && isset($grades[$difficulty])) ? $difficulty : 'medium';
    if (!in_array($mode, ['ai', 'local', 'online'], true)) $mode = 'ai';
    $g = $grades[$d];
    $isBoss = $d === 'boss';

    return [
        'difficulty' => $d,
        'mode' => $mode,
        'tick_rate' => PONG_TICK_RATE,
        'width' => 960,
        'height' => 540,
        'scale' => PONG_SCALE,
        'ball_r' => PONG_BALL_R,
        'paddle_w' => PONG_PADDLE_W,
        'paddle_h' => PONG_PADDLE_H,
        'left_x' => PONG_LEFT_X,
        'right_x' => PONG_RIGHT_X,
        'left_face' => PONG_LEFT_FACE,
        'right_face' => PONG_RIGHT_FACE,
        'player_speed' => PONG_PLAYER_SPEED,
        'ai_speed' => (int)$g['ai_speed'],
        'ai_reaction' => (int)$g['ai_reaction'],
        'ai_error' => (int)$g['ai_error'],
        'ai_predict' => (bool)$g['ai_predict'],
        'base_speed' => (int)$g['base_speed'],
        'speed_step' => 180,
        'point_step' => 120,
        'max_speed' => 9000,
        'target_goals' => (int)$g['target_goals'],
        'max_ticks' => PONG_MAX_TICKS,
        'max_inputs' => PONG_MAX_INPUTS,
        'boss' => $isBoss,
        'boss_target' => $isBoss ? (int)$g['target_goals'] : 0,
        'boss_elite' => $isBoss ? 1 : 0,
        'rally_flag' => PONG_RALLY_FLAG,
    ];
}

/** Punkte einer Partie (vor Daily-/Rekordboni). XP = Punkte. */
function pong_points(string $difficulty, bool $won): int
{
    $table = [
        'easy' => ['win' => 30, 'loss' => 5],
        'medium' => ['win' => 45, 'loss' => 8],
        'hard' => ['win' => 65, 'loss' => 12],
        'boss' => ['win' => 140, 'loss' => 10],
    ];
    return (int)($table[$difficulty][$won ? 'win' : 'loss'] ?? $table['medium'][$won ? 'win' : 'loss']);
}

/** Persönliche Bestwerte je Stufe aus serverseitig geprüften Runden. */
function pong_personal_bests(int $userId): array
{
    $bests = ['easy' => 0, 'medium' => 0, 'hard' => 0, 'boss' => 0];
    if ($userId <= 0) return $bests;

    $rows = dbq(
        "SELECT gs.difficulty, MAX(gs.score_value) AS best
           FROM game_scores gs
           JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ? AND g.game_key = 'pong'
          GROUP BY gs.difficulty",
        [$userId]
    )->fetchAll();
    foreach ($rows as $row) {
        $d = (string)($row['difficulty'] ?? '');
        if (isset($bests[$d])) $bests[$d] = max($bests[$d], (int)($row['best'] ?? 0));
    }
    return $bests;
}

/** Winkelzonen: [fx, fy, vy-Richtung] in Tausendsteln. */
function pong_angles(): array
{
    return [
        [866, 500, -1],
        [966, 259, -1],
        [1000, 0, 0],
        [966, 259, 1],
        [866, 500, 1],
    ];
}

/** Ganzzahl aus JSON prüfen (auch ganzzahlige Fließkommazahlen). */
function pong_int_value($value): ?int
{
    if (is_int($value)) return $value;
    if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) <= 9007199254740991) {
        return (int)$value;
    }
    if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) return (int)$value;
    return null;
}

/**
 * Eingaben prüfen und normalisieren.
 * @return array{ok:bool,error:string,inputs:array<int,array{tick:int,y:int}>}
 */
function pong_validate_inputs($raw, array $cfg): array
{
    if (!is_array($raw)) {
        return ['ok' => false, 'error' => 'Eingaben fehlen – Ergebnis nicht prüfbar.', 'inputs' => []];
    }
    if (count($raw) > (int)$cfg['max_inputs']) {
        return ['ok' => false, 'error' => 'Zu viele Eingaben.', 'inputs' => []];
    }
    $inputs = [];
    $prev = -1;
    $maxTick = (int)$cfg['max_ticks'];
    foreach ($raw as $item) {
        if (!is_array($item)) {
            return ['ok' => false, 'error' => 'Ungültige Eingaben.', 'inputs' => []];
        }
        $tick = pong_int_value($item['tick'] ?? null);
        $y = pong_int_value($item['y'] ?? null);
        if ($tick === null || $y === null) {
            return ['ok' => false, 'error' => 'Ungültige Eingaben.', 'inputs' => []];
        }
        if ($tick < 0 || $tick >= $maxTick) {
            return ['ok' => false, 'error' => 'Eingabe liegt außerhalb der Runde.', 'inputs' => []];
        }
        if ($tick <= $prev) {
            return ['ok' => false, 'error' => 'Eingaben sind nicht aufsteigend.', 'inputs' => []];
        }
        if ($y < 0 || $y > PONG_HEIGHT) {
            return ['ok' => false, 'error' => 'Schlägerposition liegt außerhalb des Feldes.', 'inputs' => []];
        }
        $inputs[] = ['tick' => $tick, 'y' => $y];
        $prev = $tick;
    }
    return ['ok' => true, 'error' => '', 'inputs' => $inputs];
}

/** Schlägerposition begrenzen. */
function pong_clamp_paddle(int $y): int
{
    return max(PONG_PADDLE_MIN_Y, min(PONG_PADDLE_MAX_Y, $y));
}

/** Schläger um höchstens $speed zum Ziel bewegen. */
function pong_move_paddle(int $y, int $target, int $speed): int
{
    if ($y < $target) return min($target, $y + $speed);
    if ($y > $target) return max($target, $y - $speed);
    return $y;
}

/** Ball-Y nach $ticks mit Wandreflexionen vorhersagen. */
function pong_predict_y(int $y, int $vy, int $ticks, int $r, int $h): int
{
    $minY = $r;
    $maxY = $h - $r;
    $span = $maxY - $minY;
    if ($span <= 0) return $minY;
    if ($vy === 0) return max($minY, min($maxY, $y));
    $position = $y + $vy * $ticks;
    $period = 2 * $span;
    $rel = $position - $minY;
    $mod = $rel % $period;
    if ($mod < 0) $mod += $period;
    if ($mod > $span) $mod = $period - $mod;
    return $minY + $mod;
}

/** Neuen Aufschlag setzen (RNG-Reihenfolge ist Teil des Vertrags). */
function pong_serve(array &$s, int &$rng, array $cfg): void
{
    $speed = min((int)$cfg['max_speed'], (int)$cfg['base_speed'] + (int)$cfg['point_step'] * (int)$s['total_points']);

    $r = rng2048_next($rng);
    $dirX = $r < 0.5 ? -1 : 1;
    $r = rng2048_next($rng);
    $zone = 1 + (int)floor($r * 3); // 1..3: leicht oben, gerade, leicht unten
    $r = rng2048_next($rng);
    $err = (int)$cfg['ai_error'];
    $s['ai_error'] = (int)floor($r * (2 * $err + 1)) - $err;

    $angles = pong_angles();
    [$fx, $fy, $sign] = $angles[$zone];
    $s['speed'] = $speed;
    $s['vx'] = $dirX * intdiv($speed * $fx, 1000);
    $s['vy'] = $sign * intdiv($speed * $fy, 1000);
    $s['ball_x'] = intdiv(PONG_WIDTH, 2);
    $s['ball_y'] = intdiv(PONG_HEIGHT, 2);
    $s['rally_hits'] = 0;
    $s['ai_timer'] = 0;
    $s['serve_count'] = (int)$s['serve_count'] + 1;
}

/** Schlägertreffer: Tempo erhöhen, Winkel aus dem Trefferpunkt wählen. */
function pong_bounce(array &$s, int &$rng, array $cfg, string $side, int $paddleY): void
{
    $s['speed'] = min((int)$cfg['max_speed'], (int)$s['speed'] + (int)$cfg['speed_step']);
    $half = intdiv(PONG_PADDLE_H, 2);
    $offset = (int)$s['ball_y'] - $paddleY;
    if ($offset < -$half) $offset = -$half;
    if ($offset > $half) $offset = $half;

    if ($offset < -intdiv($half * 3, 4)) $zone = 0;
    elseif ($offset < -intdiv($half, 4)) $zone = 1;
    elseif ($offset <= intdiv($half, 4)) $zone = 2;
    elseif ($offset <= intdiv($half * 3, 4)) $zone = 3;
    else $zone = 4;

    $angles = pong_angles();
    [$fx, $fy, $sign] = $angles[$zone];
    $dirX = $side === 'left' ? 1 : -1;
    $s['vx'] = $dirX * intdiv((int)$s['speed'] * $fx, 1000);
    $s['vy'] = $sign * intdiv((int)$s['speed'] * $fy, 1000);

    $s['rally_hits'] = (int)$s['rally_hits'] + 1;
    $s['hits'] = (int)$s['hits'] + 1;
    if ((int)$s['rally_hits'] > (int)$s['max_rally']) $s['max_rally'] = (int)$s['rally_hits'];

    $r = rng2048_next($rng);
    $err = (int)$cfg['ai_error'];
    $s['ai_error'] = (int)floor($r * (2 * $err + 1)) - $err;
    $s['ai_timer'] = (int)$cfg['ai_reaction'];
}

/** Zustand initialisieren und ersten Aufschlag ausführen. */
function pong_init_state(int &$rng, array $cfg): array
{
    $s = [
        'left_y' => intdiv(PONG_HEIGHT, 2),
        'right_y' => intdiv(PONG_HEIGHT, 2),
        'left_target' => intdiv(PONG_HEIGHT, 2),
        'right_target' => intdiv(PONG_HEIGHT, 2),
        'ball_x' => intdiv(PONG_WIDTH, 2),
        'ball_y' => intdiv(PONG_HEIGHT, 2),
        'vx' => 0,
        'vy' => 0,
        'speed' => 0,
        'score_left' => 0,
        'score_right' => 0,
        'total_points' => 0,
        'rally_hits' => 0,
        'max_rally' => 0,
        'hits' => 0,
        'ai_error' => 0,
        'ai_timer' => 0,
        'serve_count' => 0,
        'done' => false,
        'winner' => null,
    ];
    pong_serve($s, $rng, $cfg);
    return $s;
}

/** Einen Tick simulieren. */
function pong_step(array &$s, int &$rng, array $cfg, string $mode): void
{
    // Linker Schläger
    $s['left_y'] = pong_move_paddle((int)$s['left_y'], (int)$s['left_target'], (int)$cfg['player_speed']);

    // Rechter Schläger: KI oder zweite Eingabeseite (lokal/online)
    if ($mode === 'ai') {
        if ((int)$s['ai_timer'] <= 0) {
            $target = intdiv(PONG_HEIGHT, 2);
            if ((int)$s['vx'] > 0) {
                if (!empty($cfg['ai_predict'])) {
                    $dist = PONG_RIGHT_FACE - PONG_BALL_R - (int)$s['ball_x'];
                    $ticks = $dist > 0 ? intdiv($dist, (int)$s['vx']) : 0;
                    $target = pong_predict_y((int)$s['ball_y'], (int)$s['vy'], $ticks, PONG_BALL_R, PONG_HEIGHT);
                } else {
                    $target = (int)$s['ball_y'];
                }
                $target += (int)$s['ai_error'];
            }
            $s['right_target'] = pong_clamp_paddle($target);
            $s['ai_timer'] = (int)$cfg['ai_reaction'];
        } else {
            $s['ai_timer'] = (int)$s['ai_timer'] - 1;
        }
        $s['right_y'] = pong_move_paddle((int)$s['right_y'], (int)$s['right_target'], (int)$cfg['ai_speed']);
    } else {
        $s['right_y'] = pong_move_paddle((int)$s['right_y'], (int)$s['right_target'], (int)$cfg['player_speed']);
    }

    // Ball horizontal bewegen und Schlägerkollision prüfen
    $oldX = (int)$s['ball_x'];
    $s['ball_x'] = $oldX + (int)$s['vx'];
    $half = intdiv(PONG_PADDLE_H, 2);
    if ((int)$s['vx'] < 0) {
        if ($oldX - PONG_BALL_R >= PONG_LEFT_FACE
            && (int)$s['ball_x'] - PONG_BALL_R <= PONG_LEFT_FACE
            && abs((int)$s['ball_y'] - (int)$s['left_y']) <= $half + PONG_BALL_R) {
            $s['ball_x'] = PONG_LEFT_FACE + PONG_BALL_R;
            pong_bounce($s, $rng, $cfg, 'left', (int)$s['left_y']);
        }
    } elseif ((int)$s['vx'] > 0) {
        if ($oldX + PONG_BALL_R <= PONG_RIGHT_FACE
            && (int)$s['ball_x'] + PONG_BALL_R >= PONG_RIGHT_FACE
            && abs((int)$s['ball_y'] - (int)$s['right_y']) <= $half + PONG_BALL_R) {
            $s['ball_x'] = PONG_RIGHT_FACE - PONG_BALL_R;
            pong_bounce($s, $rng, $cfg, 'right', (int)$s['right_y']);
        }
    }

    // Ball vertikal bewegen und an den Wänden reflektieren
    $s['ball_y'] = (int)$s['ball_y'] + (int)$s['vy'];
    if ((int)$s['ball_y'] - PONG_BALL_R < 0) {
        $s['ball_y'] = 2 * PONG_BALL_R - (int)$s['ball_y'];
        $s['vy'] = -(int)$s['vy'];
    }
    if ((int)$s['ball_y'] + PONG_BALL_R > PONG_HEIGHT) {
        $s['ball_y'] = 2 * (PONG_HEIGHT - PONG_BALL_R) - (int)$s['ball_y'];
        $s['vy'] = -(int)$s['vy'];
    }

    // Punkt oder Matchende
    if ((int)$s['ball_x'] + PONG_BALL_R < 0) {
        $s['score_right'] = (int)$s['score_right'] + 1;
        $s['total_points'] = (int)$s['total_points'] + 1;
        if ((int)$s['score_right'] >= (int)$cfg['target_goals']) {
            $s['done'] = true;
            $s['winner'] = 'right';
        } else {
            pong_serve($s, $rng, $cfg);
        }
    } elseif ((int)$s['ball_x'] - PONG_BALL_R > PONG_WIDTH) {
        $s['score_left'] = (int)$s['score_left'] + 1;
        $s['total_points'] = (int)$s['total_points'] + 1;
        if ((int)$s['score_left'] >= (int)$cfg['target_goals']) {
            $s['done'] = true;
            $s['winner'] = 'left';
        } else {
            pong_serve($s, $rng, $cfg);
        }
    }
}

/**
 * Partie aus Seed und Eingaben nachspielen.
 *
 * @param array<int,array{tick:int,y:int}> $inputs linke Seite
 * @param array<int,array{tick:int,y:int}> $rightInputs rechte Seite (nur lokal/online)
 * @return array<string,mixed>
 */
function pong_replay(int $seed, array $inputs, string $difficulty = 'medium', string $mode = 'ai', array $rightInputs = []): array
{
    $grades = pong_difficulties();
    if (!isset($grades[$difficulty])) $difficulty = 'medium';
    if (!in_array($mode, ['ai', 'local', 'online'], true)) $mode = 'ai';
    $cfg = pong_config($difficulty);

    $leftCheck = pong_validate_inputs($inputs, $cfg);
    if (!$leftCheck['ok']) return ['ok' => false, 'error' => $leftCheck['error']];
    $inputs = $leftCheck['inputs'];

    $rightInputsNorm = [];
    if ($mode !== 'ai') {
        $rightCheck = pong_validate_inputs($rightInputs, $cfg);
        if (!$rightCheck['ok']) return ['ok' => false, 'error' => $rightCheck['error']];
        $rightInputsNorm = $rightCheck['inputs'];
    }

    $rng = $seed & 0xFFFFFFFF;
    $s = pong_init_state($rng, $cfg);
    $li = 0;
    $ri = 0;
    $leftCount = count($inputs);
    $rightCount = count($rightInputsNorm);
    $ticks = 0;
    $maxTicks = (int)$cfg['max_ticks'];

    while (empty($s['done']) && $ticks < $maxTicks) {
        while ($li < $leftCount && $inputs[$li]['tick'] === $ticks) {
            $s['left_target'] = pong_clamp_paddle((int)$inputs[$li]['y']);
            $li++;
        }
        if ($mode !== 'ai') {
            while ($ri < $rightCount && $rightInputsNorm[$ri]['tick'] === $ticks) {
                $s['right_target'] = pong_clamp_paddle((int)$rightInputsNorm[$ri]['y']);
                $ri++;
            }
        }
        pong_step($s, $rng, $cfg, $mode);
        $ticks++;
    }

    if (empty($s['done'])) {
        return ['ok' => false, 'error' => 'Rundenlimit erreicht – Partie nicht beendet.'];
    }
    if ($li < $leftCount || $ri < $rightCount) {
        return ['ok' => false, 'error' => 'Eingaben nach Matchende.'];
    }

    $won = $s['winner'] === 'left';
    $flags = 0;
    if ((int)$s['max_rally'] >= PONG_RALLY_FLAG) $flags |= 1;
    if ($difficulty === 'boss' && $won && (int)$s['score_right'] === 0) $flags |= 2;

    return [
        'ok' => true,
        'error' => '',
        'seed' => $seed,
        'difficulty' => $difficulty,
        'mode' => $mode,
        'ticks' => $ticks,
        'duration' => (int)ceil($ticks / PONG_TICK_RATE),
        'score_left' => (int)$s['score_left'],
        'score_right' => (int)$s['score_right'],
        'winner' => (string)$s['winner'],
        'won' => $won,
        'max_rally' => (int)$s['max_rally'],
        'rally_hits' => (int)$s['rally_hits'],
        'hits' => (int)$s['hits'],
        'total_points' => (int)$s['total_points'],
        'serve_count' => (int)$s['serve_count'],
        'flags' => $flags,
        'final' => [
            'left_y' => (int)$s['left_y'],
            'right_y' => (int)$s['right_y'],
            'ball_x' => (int)$s['ball_x'],
            'ball_y' => (int)$s['ball_y'],
            'vx' => (int)$s['vx'],
            'vy' => (int)$s['vy'],
            'speed' => (int)$s['speed'],
            'score_left' => (int)$s['score_left'],
            'score_right' => (int)$s['score_right'],
            'total_points' => (int)$s['total_points'],
            'max_rally' => (int)$s['max_rally'],
            'hits' => (int)$s['hits'],
            'serve_count' => (int)$s['serve_count'],
            'rng' => $rng & 0xFFFFFFFF,
        ],
    ];
}

/**
 * Autopilot für Tests und Wertungsprüfungen: erzeugt gültige linke Eingaben.
 * strategy='win' verfolgt den Ball perfekt, 'lose' bleibt oben stehen.
 *
 * @return array<int,array{tick:int,y:int}>
 */
function pong_autopilot_inputs(int $seed, string $difficulty = 'medium', string $strategy = 'win'): array
{
    $grades = pong_difficulties();
    if (!isset($grades[$difficulty])) $difficulty = 'medium';
    $cfg = pong_config($difficulty);
    $rng = $seed & 0xFFFFFFFF;
    $s = pong_init_state($rng, $cfg);
    $inputs = [];
    $lastTarget = intdiv(PONG_HEIGHT, 2);
    $ticks = 0;
    $maxTicks = (int)$cfg['max_ticks'];

    while (empty($s['done']) && $ticks < $maxTicks) {
        if ($strategy === 'lose') {
            $target = PONG_PADDLE_MIN_Y;
        } elseif ((int)$s['vx'] < 0) {
            $dist = ((int)$s['ball_x'] - PONG_BALL_R) - PONG_LEFT_FACE;
            $ticksToPaddle = $dist > 0 ? intdiv($dist, -(int)$s['vx']) : 0;
            $target = pong_predict_y((int)$s['ball_y'], (int)$s['vy'], $ticksToPaddle, PONG_BALL_R, PONG_HEIGHT);
            $target = pong_clamp_paddle($target);
        } else {
            $target = intdiv(PONG_HEIGHT, 2);
        }

        if ($target !== $lastTarget) {
            $inputs[] = ['tick' => $ticks, 'y' => $target];
            $lastTarget = $target;
        }
        $s['left_target'] = $target;
        pong_step($s, $rng, $cfg, 'ai');
        $ticks++;
    }

    return $inputs;
}
