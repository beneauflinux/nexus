<?php
/**
 * Pong – deterministische Server-Simulation.
 * ============================================================================
 * Der Client sendet beim Abschluss seine Schlägerziele als {tick, y} und das
 * Rundenende als end_tick. Ball, Schläger, Kollisionen, Punkte, KI und
 * Siegmarken entstehen ausschließlich aus dem Seed der Session und diesen
 * Eingaben. Der Server spielt die Partie mit derselben Simulation wie
 * games/pong/engine.js nach.
 *
 * Einheiten: 1/1000 logisches Pixel, 120 feste Ticks pro Sekunde.
 * Das Spielfeld ist 960 × 540 logische Pixel (16:9).
 *
 * Endlos: Leicht, Mittel, Schwer und Boss enden nicht automatisch. Der Client
 * beendet die Runde (Knopf, Pause-Timeout oder Seite verlassen) und schickt
 * end_tick. Nur die Tages-Challenge (end_at_target) endet beim Erreichen des
 * Matchziels. Siegmarken werden beim Erreichen geprüft und bleiben erhalten.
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
const PONG_MAX_TICKS = 864000;  // Sicherheitsgrenze: 2 Stunden bei 120 Hz
const PONG_MAX_INPUTS = 300000;
const PONG_RALLY_FLAG = 15;     // 15 Schlägertreffer in einer Rallye
const PONG_NORMAL_TARGET = 7;   // Siegmarke auf Leicht/Mittel/Schwer
const PONG_BOSS_TARGET = 20;
const PONG_BOSS_MAX_AGAINST = 0;
const PONG_BOSS_ELITE = 100;
const PONG_BOSS_ELITE_MAX_AGAINST = 10;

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
            'target_goals' => PONG_NORMAL_TARGET,
            'boss_target' => 0,
            'boss_max_against' => 0,
            'boss_elite' => 0,
            'boss_elite_max_against' => 0,
        ],
        'medium' => [
            'label' => 'Mittel',
            'ai_speed' => 4600,
            'ai_reaction' => 16,
            'ai_error' => 110000,
            'ai_predict' => true,
            'base_speed' => 4200,
            'target_goals' => PONG_NORMAL_TARGET,
            'boss_target' => 0,
            'boss_max_against' => 0,
            'boss_elite' => 0,
            'boss_elite_max_against' => 0,
        ],
        'hard' => [
            'label' => 'Schwer',
            'ai_speed' => 5600,
            'ai_reaction' => 10,
            'ai_error' => 85000,
            'ai_predict' => true,
            'base_speed' => 4800,
            'target_goals' => PONG_NORMAL_TARGET,
            'boss_target' => 0,
            'boss_max_against' => 0,
            'boss_elite' => 0,
            'boss_elite_max_against' => 0,
        ],
        'boss' => [
            'label' => 'Boss',
            'ai_speed' => 6600,
            'ai_reaction' => 6,
            'ai_error' => 65000,
            'ai_predict' => true,
            'base_speed' => 5400,
            'target_goals' => PONG_BOSS_TARGET,
            'boss_target' => PONG_BOSS_TARGET,
            'boss_max_against' => PONG_BOSS_MAX_AGAINST,
            'boss_elite' => PONG_BOSS_ELITE,
            'boss_elite_max_against' => PONG_BOSS_ELITE_MAX_AGAINST,
        ],
    ];
}

/** Konfiguration für Client und Replay. */
function pong_config(?string $difficulty = null, string $mode = 'ai', bool $endAtTarget = false): array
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
        'end_at_target' => $endAtTarget && !$isBoss,
        'max_ticks' => PONG_MAX_TICKS,
        'max_inputs' => PONG_MAX_INPUTS,
        'boss' => $isBoss,
        'boss_target' => $isBoss ? (int)$g['boss_target'] : 0,
        'boss_max_against' => $isBoss ? (int)$g['boss_max_against'] : 0,
        'boss_elite' => $isBoss ? (int)$g['boss_elite'] : 0,
        'boss_elite_max_against' => $isBoss ? (int)$g['boss_elite_max_against'] : 0,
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

/**
 * Persönliche Bestwerte je Stufe aus serverseitig geprüften Runden (eigene Punkte).
 * Vor dem Endlosmodus war score_value die Belohnung; alte Zeilen tragen die
 * eigenen Punkte in detail.score_left, daher gilt dieser Wert vorrangig.
 */
function pong_personal_bests(int $userId): array
{
    $bests = ['easy' => 0, 'medium' => 0, 'hard' => 0, 'boss' => 0];
    if ($userId <= 0) return $bests;

    $rows = dbq(
        "SELECT gs.difficulty,
                MAX(CASE
                      WHEN JSON_VALID(gs.detail) AND JSON_EXTRACT(gs.detail, '$.score_left') IS NOT NULL
                      THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(gs.detail, '$.score_left')) AS UNSIGNED)
                      ELSE gs.score_value
                    END) AS best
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

/**
 * Eingaben kompakt für keepalive-Anfragen beim Verlassen der Seite kodieren.
 * Format: "p1:" + base64url ohne Padding über fortlaufende Varints
 * (Tick-Delta, Zickzack-Y-Delta), Begin bei Tick 0 und Y 0. Passt deutlich
 * mehr als die 64-KiB-Grenze des Browsers in eine Anfrage.
 *
 * @param array<int,array{tick:int,y:int}> $inputs
 */
function pong_pack_inputs(array $inputs): string
{
    $out = '';
    $prevTick = 0;
    $prevY = 0;
    foreach ($inputs as $item) {
        $tick = (int)($item['tick'] ?? 0);
        $y = (int)($item['y'] ?? 0);
        $dt = max(0, $tick - $prevTick);
        $dy = $y - $prevY;
        $zz = $dy >= 0 ? $dy * 2 : (-$dy) * 2 - 1;
        foreach ([$dt, $zz] as $value) {
            $v = $value;
            while ($v >= 0x80) {
                $out .= chr(($v & 0x7F) | 0x80);
                $v = intdiv($v, 128);
            }
            $out .= chr($v & 0x7F);
        }
        $prevTick = $tick;
        $prevY = $y;
    }
    return 'p1:' . rtrim(strtr(base64_encode($out), '+/', '-_'), '=');
}

/**
 * Kompakte Eingaben dekodieren; die eigentliche Prüfung folgt in
 * pong_validate_inputs().
 *
 * @return array{ok:bool,error:string,inputs:array<int,array{tick:int,y:int}>}
 */
function pong_unpack_inputs($pack, int $maxInputs = PONG_MAX_INPUTS): array
{
    $fail = ['ok' => false, 'error' => 'Ungültige Eingaben.', 'inputs' => []];
    if (!is_string($pack) || !str_starts_with($pack, 'p1:')) return $fail;
    $b64 = substr($pack, 3);
    if ($b64 === '') return ['ok' => true, 'error' => '', 'inputs' => []];
    if (preg_match('/^[A-Za-z0-9_-]+$/', $b64) !== 1) return $fail;
    $rem = strlen($b64) % 4;
    if ($rem === 1) return $fail;
    if ($rem > 0) $b64 .= str_repeat('=', 4 - $rem);
    $raw = base64_decode(strtr($b64, '-_', '+/'), true);
    if ($raw === false) return $fail;

    $len = strlen($raw);
    $pos = 0;
    $readVarint = static function () use ($raw, $len, &$pos): ?int {
        $value = 0;
        $shift = 0;
        for ($n = 0; $n < 5; $n++) {
            if ($pos >= $len) return null;
            $byte = ord($raw[$pos++]);
            $value |= ($byte & 0x7F) << $shift;
            if (($byte & 0x80) === 0) return $value;
            $shift += 7;
        }
        return null;
    };

    $inputs = [];
    $prevTick = 0;
    $prevY = 0;
    while ($pos < $len) {
        if (count($inputs) >= $maxInputs) return ['ok' => false, 'error' => 'Zu viele Eingaben.', 'inputs' => []];
        $dt = $readVarint();
        if ($dt === null) return $fail;
        $zz = $readVarint();
        if ($zz === null) return $fail;
        $dy = ($zz & 1) === 1 ? -intdiv($zz + 1, 2) : intdiv($zz, 2);
        $tick = $prevTick + $dt;
        $y = $prevY + $dy;
        $inputs[] = ['tick' => $tick, 'y' => $y];
        $prevTick = $tick;
        $prevY = $y;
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
        'win_achieved' => false,
        'elite_achieved' => false,
    ];
    pong_serve($s, $rng, $cfg);
    return $s;
}

/**
 * Siegmarken nach einem eigenen Punkt prüfen. Im Endlosmodus gibt es kein
 * Matchende; die Marken werden in dem Moment geprüft, in dem sie erreicht
 * werden, und bleiben danach erhalten.
 */
function pong_update_milestones(array &$s, array $cfg): void
{
    if (!empty($cfg['end_at_target'])) return;
    if (!empty($cfg['boss'])) {
        $against = (int)$s['score_right'];
        if (empty($s['win_achieved'])
            && (int)$s['score_left'] >= (int)$cfg['boss_target']
            && $against <= (int)$cfg['boss_max_against']) {
            $s['win_achieved'] = true;
        }
        if (empty($s['elite_achieved'])
            && (int)$s['score_left'] >= (int)$cfg['boss_elite']
            && $against <= (int)$cfg['boss_elite_max_against']) {
            $s['elite_achieved'] = true;
        }
    } elseif (empty($s['win_achieved']) && (int)$s['score_left'] >= (int)$cfg['target_goals']) {
        $s['win_achieved'] = true;
    }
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

    $endAtTarget = !empty($cfg['end_at_target']);
    if ((int)$s['ball_x'] + PONG_BALL_R < 0) {
        $s['score_right'] = (int)$s['score_right'] + 1;
        $s['total_points'] = (int)$s['total_points'] + 1;
        if ($endAtTarget && (int)$s['score_right'] >= (int)$cfg['target_goals']) {
            $s['done'] = true;
            $s['winner'] = 'right';
        } else {
            pong_serve($s, $rng, $cfg);
        }
    } elseif ((int)$s['ball_x'] - PONG_BALL_R > PONG_WIDTH) {
        $s['score_left'] = (int)$s['score_left'] + 1;
        $s['total_points'] = (int)$s['total_points'] + 1;
        pong_update_milestones($s, $cfg);
        if ($endAtTarget && (int)$s['score_left'] >= (int)$cfg['target_goals']) {
            $s['done'] = true;
            $s['winner'] = 'left';
        } else {
            pong_serve($s, $rng, $cfg);
        }
    }
}

/**
 * Partie aus Seed und Eingaben bis end_tick nachspielen.
 *
 * @param array<int,array{tick:int,y:int}> $inputs linke Seite
 * @param array<int,array{tick:int,y:int}> $rightInputs rechte Seite (nur lokal/online)
 * @return array<string,mixed>
 */
function pong_replay(
    int $seed,
    array $inputs,
    string $difficulty = 'medium',
    string $mode = 'ai',
    array $rightInputs = [],
    int $endTick = 0,
    bool $endAtTarget = false
): array {
    $grades = pong_difficulties();
    if (!isset($grades[$difficulty])) $difficulty = 'medium';
    if (!in_array($mode, ['ai', 'local', 'online'], true)) $mode = 'ai';
    $cfg = pong_config($difficulty, $mode, $endAtTarget);

    if ($endTick < 1 || $endTick > (int)$cfg['max_ticks']) {
        return ['ok' => false, 'error' => 'Rundenende fehlt oder liegt außerhalb der Runde.'];
    }

    $leftCheck = pong_validate_inputs($inputs, $cfg);
    if (!$leftCheck['ok']) return ['ok' => false, 'error' => $leftCheck['error']];
    $inputs = $leftCheck['inputs'];
    if ($inputs && (int)$inputs[count($inputs) - 1]['tick'] >= $endTick) {
        return ['ok' => false, 'error' => 'Eingaben nach Rundenende.'];
    }

    $rightInputsNorm = [];
    if ($mode !== 'ai') {
        $rightCheck = pong_validate_inputs($rightInputs, $cfg);
        if (!$rightCheck['ok']) return ['ok' => false, 'error' => $rightCheck['error']];
        $rightInputsNorm = $rightCheck['inputs'];
        if ($rightInputsNorm && (int)$rightInputsNorm[count($rightInputsNorm) - 1]['tick'] >= $endTick) {
            return ['ok' => false, 'error' => 'Eingaben nach Rundenende.'];
        }
    }

    $rng = $seed & 0xFFFFFFFF;
    $s = pong_init_state($rng, $cfg);
    $li = 0;
    $ri = 0;
    $leftCount = count($inputs);
    $rightCount = count($rightInputsNorm);
    $ticks = 0;

    while ($ticks < $endTick && empty($s['done'])) {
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

    if (!empty($cfg['end_at_target']) && !empty($s['done']) && $ticks !== $endTick) {
        return ['ok' => false, 'error' => 'Eingaben nach Matchende.'];
    }
    if ($li < $leftCount || $ri < $rightCount) {
        return ['ok' => false, 'error' => 'Eingaben nach Rundenende.'];
    }

    if (!empty($cfg['end_at_target'])) {
        $won = !empty($s['done']) && $s['winner'] === 'left';
    } elseif ($difficulty === 'boss') {
        $won = !empty($s['win_achieved']) || !empty($s['elite_achieved']);
    } else {
        $won = !empty($s['win_achieved']);
    }
    $winner = $won ? 'left' : (!empty($s['winner']) ? (string)$s['winner'] : null);

    $flags = 0;
    if ((int)$s['max_rally'] >= PONG_RALLY_FLAG) $flags |= 1;
    if ($difficulty === 'boss' && !empty($s['elite_achieved'])) $flags |= 2;

    return [
        'ok' => true,
        'error' => '',
        'seed' => $seed,
        'difficulty' => $difficulty,
        'mode' => $mode,
        'end_tick' => $ticks,
        'ticks' => $ticks,
        'duration' => (int)ceil($ticks / PONG_TICK_RATE),
        'score_left' => (int)$s['score_left'],
        'score_right' => (int)$s['score_right'],
        'winner' => $winner,
        'won' => $won,
        'win_achieved' => !empty($s['win_achieved']),
        'elite_achieved' => !empty($s['elite_achieved']),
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
 * Autopilot für Tests und Wertungsprüfungen: erzeugt gültige linke Eingaben
 * und das passende Rundenende.
 *
 * Optionen:
 *   end_at_target (bool)  Tages-Challenge bis zum natürlichen Matchende
 *   end_tick (int)        genau so viele Ticks spielen
 *   stop_points (int)     beenden, sobald links so viele Punkte hat
 *   concede (int)         zuerst so viele Gegentore zulassen, dann gewinnen
 *
 * Ohne Optionen endet 'win' an der Siegmarke, 'lose' am gegnerischen Ziel.
 *
 * @return array{inputs:array<int,array{tick:int,y:int}>,end_tick:int,difficulty:string}
 */
function pong_autopilot_run(int $seed, string $difficulty = 'medium', string $strategy = 'win', array $options = []): array
{
    $grades = pong_difficulties();
    if (!isset($grades[$difficulty])) $difficulty = 'medium';
    $endAtTarget = !empty($options['end_at_target']);
    $endTick = max(0, (int)($options['end_tick'] ?? 0));
    $stopPoints = max(0, (int)($options['stop_points'] ?? 0));
    $concede = max(0, (int)($options['concede'] ?? 0));
    $cfg = pong_config($difficulty, 'ai', $endAtTarget);
    $rng = $seed & 0xFFFFFFFF;
    $s = pong_init_state($rng, $cfg);
    $inputs = [];
    $lastTarget = intdiv(PONG_HEIGHT, 2);
    $ticks = 0;
    $maxTicks = (int)$cfg['max_ticks'];
    $stop = false;

    while (!$stop && $ticks < $maxTicks) {
        if ($strategy === 'lose' || ($concede > 0 && (int)$s['score_right'] < $concede)) {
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

        if (!empty($s['done'])) {
            $stop = true;
        } elseif ($endAtTarget) {
            continue;
        } elseif ($endTick > 0) {
            if ($ticks >= $endTick) $stop = true;
        } elseif ($stopPoints > 0) {
            if ((int)$s['score_left'] >= $stopPoints) $stop = true;
        } elseif ($strategy === 'lose') {
            if ((int)$s['score_right'] >= (int)$cfg['target_goals']) $stop = true;
        } elseif (!empty($s['win_achieved']) || !empty($s['elite_achieved'])) {
            $stop = true;
        }
    }

    return ['inputs' => $inputs, 'end_tick' => $ticks, 'difficulty' => $difficulty];
}
