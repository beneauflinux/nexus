<?php
/**
 * Stack Tower – serverseitige, deterministische Turm-Simulation.
 * ============================================================================
 * Der Client bekommt beim Start einen Seed und bewegt daraus dieselben Blöcke.
 * Beim Abschluss sendet er NUR die Frames seiner Tipps. Der Server spielt die
 * Runde damit komplett neu ab: Überlappung, abgeschnittene Kanten, perfekte
 * Treffer und das Rundenende entstehen ausschließlich hier – Punkte lassen
 * sich also nicht fälschen.
 *
 * Determinismus: 60 feste Schritte pro Sekunde und Ganzzahl-Rechnung in
 * 1/1000 Blockbreiten (scale). Die Dreiecksbewegung nutzt nur +, % und
 * intdiv, damit JS und PHP bit-identisch rechnen.
 *
 * Einheiten: Längen in 1/1000 Blockbreiten, Geschwindigkeit in Einheiten je
 * Frame. Der Turm-Fußabdruck liegt als Intervall je Achse vor (x0..x1,
 * z0..z1); geschnitten wird immer nur auf der Achse, auf der der Block läuft.
 */

/**
 * Obergrenze der Stack-Basisbelohnung pro Runde (Punkte vor Rekord- und
 * Daily-Bonus). Alle Stufen liegen damit auf dem Niveau der anderen
 * Arcade-Spiele; der Boss erreicht den Deckel durch seinen Faktor am
 * schnellsten.
 */
if (!defined('STACK_MAX_POINTS')) define('STACK_MAX_POINTS', 300);

/** Ab so vielen Blöcken in einer gewerteten Schwer-Runde ist Experte frei. */
if (!defined('STACK_EXPERT_UNLOCK_HARD')) define('STACK_EXPERT_UNLOCK_HARD', 500);
/** Blocklimit nur im Experten-Modus; alle anderen Stufen bleiben bei 1.000. */
if (!defined('STACK_EXPERT_MAX_BLOCKS')) define('STACK_EXPERT_MAX_BLOCKS', 10000);

require_once __DIR__ . '/game2048.php'; // rng2048_next (mulberry32)

/**
 * Schwierigkeitsgrade – nur die Werte, die vom Normalmaß abweichen.
 * Das Tempo wird als ganzzahliger Bruch angewendet, damit Client und Replay
 * exakt dieselbe Geschwindigkeit erhalten.
 */
function stack_difficulties(): array
{
    return [
        'easy'   => ['speed_num' => 4, 'speed_den' => 5],
        'medium' => ['speed_num' => 1, 'speed_den' => 1],
        'hard'   => ['speed_num' => 6, 'speed_den' => 5],
        // Experte: zwischen Schwer und Boss. Wird ab 500 Blöcken auf Schwer
        // freigeschaltet und hat als einzige Stufe ein Blocklimit von 10.000.
        // Das Frame-Limit deckt auch einen perfekten 10.000-Block-Lauf ab
        // (rund 281.000 Frames bei voller Breite und Höchsttempo).
        'expert' => [
            'speed_num' => 7, 'speed_den' => 5,
            'speed_base' => 22, 'speed_step' => 2, 'speed_max' => 45,
            'min_width' => 100,
            'max_blocks' => STACK_EXPERT_MAX_BLOCKS, 'max_frames' => 400000,
        ],
        // Boss: deutlich schnellerer Block, schmalere Todesschwelle und ein
        // Endlosziel. Die Runde endet erst mit Fehlwurf oder zu schmalem Turm;
        // 20 Blöcke bezwingen den Boss, 100 Blöcke sind die Meistermarke. Das
        // großzügigere Frame-Limit deckt auch lange Boss-Runden bis 1000 Blöcke
        // und langsame 100-Block-Runden ab.
        'boss'   => [
            'speed_num' => 8, 'speed_den' => 5,
            'speed_base' => 25, 'speed_step' => 3, 'speed_max' => 50,
            'min_width' => 110, 'max_frames' => 72000,
            'boss_target' => 20, 'boss_elite' => 100,
        ],
    ];
}

/** Punkte-Faktor je Schwierigkeitsgrad – schnelleres Spiel bringt mehr. */
function stack_points_factor(string $difficulty): float
{
    return ['easy' => 0.8, 'hard' => 1.25, 'expert' => 1.35, 'boss' => 1.5][$difficulty] ?? 1.0;
}

/**
 * Persönliche Bestwerte je Schwierigkeitsgrad.
 *
 * Ein Bestwert darf nicht aus dem localStorage des Geräts stammen: Sonst
 * zeigt ein Gerät einen Rekord, der nie gespeichert wurde, während andere
 * Geräte desselben Kontos ihn nicht kennen. Quelle sind ausschließlich die
 * serverseitig geprüften Runden in game_scores.
 *
 * @return array{easy:int,medium:int,hard:int,expert:int,boss:int}
 */
function stack_personal_bests(int $userId): array
{
    $bests = ['easy' => 0, 'medium' => 0, 'hard' => 0, 'expert' => 0, 'boss' => 0];
    $rows = dbq(
        "SELECT gs.difficulty, MAX(gs.score_value) AS best
           FROM game_scores gs
           JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ? AND g.game_key = 'stack'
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

/** Ist der Schlüssel eine gültige Stack-Tower-Stufe (inklusive Experte und Boss)? */
function stack_is_difficulty(string $difficulty): bool
{
    return isset(stack_difficulties()[$difficulty]);
}

/**
 * Experten-Modus frei? Bedingung ist der höchste gewertete Wert auf Schwer.
 * Bestwerte sinken nie, deshalb bleibt die Freischaltung dauerhaft bestehen.
 */
function stack_expert_unlocked(int $userId): bool
{
    if ($userId <= 0) return false;
    $best = (int)db_val(
        'SELECT COALESCE(MAX(gs.score_value), 0)
           FROM game_scores gs
           JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ? AND g.game_key = "stack" AND gs.difficulty = "hard"',
        [$userId]
    );
    return $best >= STACK_EXPERT_UNLOCK_HARD;
}

/**
 * Darf der Nutzer diese Stack-Stufe grundsätzlich starten?
 * Boss wird zusätzlich über store_game_access_allowed() geprüft.
 */
function stack_difficulty_unlocked(int $userId, string $difficulty): bool
{
    if (!stack_is_difficulty($difficulty)) return false;
    if ($difficulty === 'expert') return stack_expert_unlocked($userId);
    return true;
}

/** Spielkonstanten – werden auch an den Client ausgeliefert. */
function stack_config(?string $difficulty = null): array
{
    $grades = stack_difficulties();
    $d = ($difficulty !== null && isset($grades[$difficulty])) ? $difficulty : 'medium';

    return array_merge([
        'fps'           => 60,
        'scale'         => 1000,   // 1 Blockbreite = 1000 Einheiten
        'base_w'        => 1000,   // Startbreite des Grundblocks
        'block_h'       => 520,    // Höhe eines Blocks (nur Darstellung)
        'perfect_tol'   => 14,     // Versatz, ab dem ein Treffer "perfekt" ist
        'speed_base'    => 18,     // Einheiten je Frame auf Stufe 1
        'speed_step'    => 1,      // mehr Tempo je Block
        'speed_max'     => 40,     // Obergrenze des Tempos
        'travel_margin' => 420,    // Weg über die Turmkante hinaus
        'min_width'     => 90,     // darunter ist der Turm zu schmal
        'max_blocks'    => 1000,   // harte Obergrenze fürs Replay (Experte: 10.000)
        'max_frames'    => 60000,  // 16,7 Minuten (Experte: 400.000)
        'grow_streak'   => 3,      // so viele perfekte Treffer in Folge lassen die Plattform wachsen
        'grow_step'     => 60,     // Zuwachs je Wachstum (beide Achsen, je Seite die Hälfte)
        'grow_max'      => 1300,   // Obergrenze der Plattform (30 % über der Startbreite)

        // Nur der Boss-Modus setzt eine Siegmarke; normale Runden werden wie
        // bisher ab 10 Blöcken als Sieg gewertet. Boss-Runden laufen über die
        // Marke hinaus endlos weiter.
        'boss_target'   => 0,
        'boss_elite'    => 0,
    ], $grades[$d]);
}

/**
 * Fußabdruck des Grundblocks – die Startgröße der Plattform.
 *
 * @return array{x0:int,x1:int,z0:int,z1:int}
 */
function stack_base_footprint(array $cfg): array
{
    $half = intdiv((int)$cfg['base_w'], 2);

    return ['x0' => -$half, 'x1' => $half, 'z0' => -$half, 'z1' => $half];
}

/**
 * Bewegungsdaten des schwebenden Blocks.
 *
 * @param int   $level 1 = erster schwebender Block
 * @param array $fp    Turm-Fußabdruck (x0, x1, z0, z1) VOR dem Fall
 * @param int   $side  +1 = kommt von links, -1 = von rechts
 * @return array{axis:string,width:int,R:int,speed:int,side:int,tol:int}
 */
function stack_block_setup(int $level, array $fp, array $cfg, int $side): array
{
    // Abwechselnd auf x und z – ergibt den isometrischen Versatz.
    $axis  = ($level % 2 === 1) ? 'x' : 'z';
    $lo    = (int)$fp[$axis . '0'];
    $hi    = (int)$fp[$axis . '1'];
    $width = max(1, $hi - $lo);

    // Der Block startet vollständig neben dem Turm: von der Blockmitte bis
    // zum Umkehrpunkt braucht es die ganze Breite plus den Reisezuschlag.
    $R = $width + (int)$cfg['travel_margin'];

    $speed = (int)$cfg['speed_base'] + ($level - 1) * (int)$cfg['speed_step'];
    if ($speed > (int)$cfg['speed_max']) $speed = (int)$cfg['speed_max'];
    $speed = intdiv($speed * (int)$cfg['speed_num'], (int)$cfg['speed_den']);
    if ($speed < 1) $speed = 1;

    // Perfekt-Fenster in Einheiten. Es hängt am Tempo, damit es in Zeit
    // gemessen immer gleich breit ist (zwei Frames je Seite = ±33 ms) und
    // nicht bei hohem Tempo auf einen einzigen Frame zusammenschrumpft.
    $tol = max((int)$cfg['perfect_tol'], 2 * $speed);

    return [
        'axis'  => $axis,
        'width' => $width,
        'R'     => $R,
        'speed' => $speed,
        'side'  => $side > 0 ? 1 : -1,
        'tol'   => $tol,
    ];
}

/**
 * Plattform vergrößern: beide Achsen wachsen um grow_step, bis grow_max
 * erreicht ist. Die Grenze liegt bewusst über der Startbreite, sonst wäre
 * die Belohnung bei perfektem Spiel (Breite bleibt voll) unsichtbar.
 * Reine Ganzzahl-Rechnung – der Client rechnet dieselben Werte, sonst würde
 * das Replay abweichen.
 *
 * @param array{x0:int,x1:int,z0:int,z1:int} $fp
 * @return array{x0:int,x1:int,z0:int,z1:int}
 */
function stack_grow_footprint(array $fp, array $cfg): array
{
    $maxHalf = intdiv((int)($cfg['grow_max'] ?? 1300), 2);
    $step    = intdiv((int)$cfg['grow_step'], 2);

    foreach (['x', 'z'] as $ax) {
        $fp[$ax . '0'] = max(-$maxHalf, (int)$fp[$ax . '0'] - $step);
        $fp[$ax . '1'] = min($maxHalf, (int)$fp[$ax . '1'] + $step);
    }

    return $fp;
}

/**
 * Position des Blocks (Mitte auf der Bewegungsachse) im Frame $t.
 *
 * Dreieckswelle: Der Block startet an der einen Kante des Reisebereichs,
 * läuft zur anderen und zurück. Nur Addition, Modulo und Vorzeichenwechsel –
 * dadurch rechnet JS mit denselben Zahlen identisch.
 */
function stack_position(int $side, int $speed, int $t, int $R): int
{
    $p4  = 4 * $R;
    // Rechtsstart beginnt bei 2R (oberer Umkehrpunkt), Linksstart bei 0.
    $o   = ($side > 0) ? 0 : 2 * $R;
    $dir = ($side > 0) ? 1 : -1;

    $v = $o + $dir * $speed * $t;
    $u = (($v % $p4) + $p4) % $p4;
    if ($u > 2 * $R) $u = 4 * $R - $u;

    return $u - $R;
}

/**
 * Extra-Chance für einen Fehlwurf oder einen zu schmalen Turm verbrauchen.
 * Die erste Chance gilt ab 25, die zweite ab 60 Blöcken.
 *
 * @param array<int,bool> $reviveSet
 */
function stack_consume_revive(
    int $frame,
    array $reviveSet,
    int $blocks,
    bool &$used25,
    bool &$used60
): bool {
    if (!isset($reviveSet[$frame])) return false;
    // Ab 60 gilt zuerst die 60er-Marke, auch wenn die 25er-Chance noch
    // offen ist. So passt die verbrauchte Chance zur Anzeige im Client.
    // Der Client spiegelt diese Reihenfolge in showReviveOffer().
    if ($blocks >= 60 && !$used60) {
        $used60 = true;
        return true;
    }
    if ($blocks >= 25 && !$used25) {
        $used25 = true;
        return true;
    }
    return false;
}

/**
 * Runde nachspielen.
 *
 * @param int   $seed       Seed der Session
 * @param int[] $drops      Frames der Tipps (aufsteigend)
 * @param string $difficulty Schwierigkeitsgrad der Session
 * @param int[] $revives    Frames, an denen eine Extra-Chance genutzt wurde
 * @return array{ok:bool,error?:string,blocks?:int,perfect?:int,frames?:int,died?:bool,narrow?:bool,width?:int,used25?:bool,used60?:bool}
 */
function stack_replay(int $seed, array $drops, string $difficulty = 'medium', array $revives = []): array
{
    $cfg = stack_config($difficulty);

    $maxFrames = (int)$cfg['max_frames'];
    $maxBlocks = (int)$cfg['max_blocks'];
    $minWidth  = (int)$cfg['min_width'];

    // Tipps als Set; doppelte oder unsortierte Frames sind ungültig.
    $dropSet = [];
    $prev = -1;
    foreach ($drops as $f) {
        if (!is_numeric($f)) {
            return ['ok' => false, 'error' => 'Ungültiger Tipp'];
        }
        $f = (int)$f;
        if ($f < 0 || $f >= $maxFrames) {
            return ['ok' => false, 'error' => 'Tipp liegt außerhalb der Runde'];
        }
        if ($f <= $prev) {
            return ['ok' => false, 'error' => 'Tipps sind nicht aufsteigend'];
        }
        $dropSet[$f] = true;
        $prev = $f;
    }

    // Extra-Chancen als Set; höchstens zwei, nur an Fehlwurf- oder Schmal-Frames.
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

    // Der Seed bestimmt nur, von welcher Seite der erste Block kommt.
    $rng  = $seed & 0xFFFFFFFF;
    $side = rng2048_next($rng) < 0.5 ? 1 : -1;
    $lastDrop = $prev;

    $fp = stack_base_footprint($cfg);

    $level    = 1;
    $blocks   = 0;
    $perfect  = 0;
    $died     = false;
    $narrow   = false;
    $widthMin = (int)$cfg['base_w'];
    $streak   = 0;   // perfekte Treffer in Folge
    $maxStreak = 0;
    $grows    = 0;   // so oft wurde die Plattform vergrößert
    $frames   = 0;
    $t        = 0;
    $used25   = false;   // Extra-Chance ab 25 Blöcken
    $used60   = false;   // Extra-Chance ab 60 Blöcken

    $s = stack_block_setup($level, $fp, $cfg, $side);

    for ($frame = 0; $frame < $maxFrames; $frame++) {
        $frames = $frame + 1;

        if (isset($dropSet[$frame])) {
            $axis = $s['axis'];
            $lo   = (int)$fp[$axis . '0'];
            $hi   = (int)$fp[$axis . '1'];
            $w    = $hi - $lo;

            $p   = stack_position($s['side'], $s['speed'], $t, $s['R']);
            $bLo = $p - intdiv($w, 2);
            $bHi = $bLo + $w;

            $oLo = max($lo, $bLo);
            $oHi = min($hi, $bHi);
            $ov  = $oHi - $oLo;

            if ($ov <= 0) {
                // Extra-Chance: einmal ab 25 und einmal ab 60 Blöcken. Der
                // Fehlwurf bleibt in der Aufzeichnung, damit Client und
                // Replay dieselbe Stelle fortsetzen.
                if (stack_consume_revive($frame, $reviveSet, $blocks, $used25, $used60)) {
                    // Neuer, voller Block auf derselben Stufe: Die Plattform
                    // beginnt wieder in der Startgröße, die Serie bei null.
                    $streak = 0;
                    $fp = stack_base_footprint($cfg);
                    $s = stack_block_setup($level, $fp, $cfg, $side);
                    $t = 0;
                    continue;
                }
                // Turm komplett verfehlt – die Runde endet mit diesem Tipp.
                $died = true;
                break;
            }

            if ($ov >= $w - (int)$s['tol']) {
                // Perfekt: Breite bleibt vollständig erhalten und die Serie wächst.
                $perfect++;
                $streak++;
                if ($streak > $maxStreak) $maxStreak = $streak;

                $need = (int)$cfg['grow_streak'];
                if ($need > 0 && $streak % $need === 0) {
                    $before = $fp;
                    $fp = stack_grow_footprint($fp, $cfg);
                    if ($fp !== $before) $grows++;
                }
            } else {
                // Überstand wird abgeschnitten, der Turm wird schmaler.
                $fp[$axis . '0'] = $oLo;
                $fp[$axis . '1'] = $oHi;
                $streak = 0;
            }

            $blocks++;

            $wNow = (int)$fp[$axis . '1'] - (int)$fp[$axis . '0'];
            if ($wNow < $widthMin) $widthMin = $wNow;
            // Harte Obergrenze: auch eine Extra-Chance führt nicht über
            // max_blocks hinaus. Der Client prüft dieselbe Grenze zuerst.
            if ($blocks >= $maxBlocks) break;
            if ($wNow < $minWidth) {
                // Auch ein zu schmaler Turm ist ein Rundenende. Die
                // Extra-Chance setzt am nächsten Block mit voller
                // Startplattform fort; der schmale Block bleibt gezählt.
                if (stack_consume_revive($frame, $reviveSet, $blocks, $used25, $used60)) {
                    $streak = 0;
                    $fp = stack_base_footprint($cfg);
                    $level++;
                    $side = -$side;
                    $s = stack_block_setup($level, $fp, $cfg, $side);
                    // Der Continue überspringt das sonst übliche $t++ am
                    // Ende des Drop-Frames. Mit 0 startet der nächste Block
                    // bereits im nächsten Frame – wie im Client.
                    $t = 0;
                    continue;
                }
                $narrow = true;
                break;
            }
            $level++;
            $side = -$side;
            $s = stack_block_setup($level, $fp, $cfg, $side);
            $t = -1;
        }

        $t++;

        // Nach dem letzten Tipp endet die Aufzeichnung – mehr als den letzten
        // Fall kann eine Runde nicht enthalten.
        if ($frame >= $lastDrop) break;
    }

    return [
        'ok'      => true,
        'blocks'  => $blocks,
        'perfect' => $perfect,
        'frames'    => $frames,
        'died'      => $died,
        'narrow'    => $narrow,
        'width'     => $widthMin,
        'grows'     => $grows,
        'max_streak'=> $maxStreak,
        'used25'    => $used25,
        'used60'    => $used60,
    ];
}
