<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Pong: Simulation und Regeln
 * ============================================================================
 * Prüft ohne HTTP-Server:
 *   - Stufen-/Boss-Konfiguration, Endlosmodus und Punkte,
 *   - Determinismus und Eingabevalidierung (inkl. end_tick),
 *   - Wand- und Schlägerkollisionen, Fehlschlag beider Seiten,
 *   - Aufschlag, Geschwindigkeitsanstieg und Cap,
 *   - Siegmarken (7 normal, Boss 20:0, Meister 100:≤10) und Gegenproben,
 *   - Rallye-Flags, Tages-Challenge (end_at_target),
 *   - Autopilot-Siege auf allen Stufen, Zwei-Spieler-Vorbereitung,
 *   - gemeinsame Fixture-Vektoren.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/pong-selftest.php
 */

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/pong-selftest.php');

$checks = 0;
$failures = 0;

function pong_check(string $label, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failures++;
    echo "  ✗ {$label}" . ($detail !== '' ? ' – ' . $detail : '') . "\n";
}

/** Kontrollierter Zustand für Kollisions- und Meilensteintests. */
function pong_test_state(string $difficulty = 'medium', bool $endAtTarget = false): array
{
    $cfg = pong_config($difficulty, 'ai', $endAtTarget);
    $rng = 12345;
    $s = pong_init_state($rng, $cfg);
    $s['left_y'] = 270000;
    $s['left_target'] = 270000;
    $s['right_y'] = 270000;
    $s['right_target'] = 270000;
    $s['ai_timer'] = 10;
    $s['ball_x'] = 480000;
    $s['ball_y'] = 270000;
    $s['vx'] = 0;
    $s['vy'] = 0;
    $s['speed'] = 4200;
    return [$s, $rng, $cfg];
}

/** Zustand so vorbereiten, dass der nächste Tick links punktet. */
function pong_set_left_goal(array $s): array
{
    $s['ball_x'] = PONG_WIDTH;
    $s['ball_y'] = 270000;
    $s['vx'] = 8000;
    $s['right_y'] = 48000;
    $s['right_target'] = 48000;
    $s['ai_timer'] = 10;
    $s['serve_count'] = max(1, (int)$s['serve_count']);
    return $s;
}

try {
    echo "Config und Punkte\n";
    $grades = pong_difficulties();
    pong_check('Vier Stufen: Leicht, Mittel, Schwer, Boss',
        array_keys($grades) === ['easy', 'medium', 'hard', 'boss']);
    $easy = pong_config('easy');
    $medium = pong_config('medium');
    $hard = pong_config('hard');
    $boss = pong_config('boss');
    pong_check('Spielfeld ist 960 × 540 bei 120 Hz',
        (int)$medium['width'] === 960 && (int)$medium['height'] === 540
        && (int)$medium['tick_rate'] === 120 && (int)$medium['scale'] === 1000);
    pong_check('Matchziele: 7 auf Leicht/Mittel/Schwer, 20 im Boss',
        (int)$easy['target_goals'] === 7 && (int)$medium['target_goals'] === 7
        && (int)$hard['target_goals'] === 7 && (int)$boss['target_goals'] === 20);
    pong_check('Endlos ist Standard, Tages-Challenge endet am Ziel (nicht im Boss)',
        $medium['end_at_target'] === false && pong_config('medium', 'ai', true)['end_at_target'] === true
        && $boss['end_at_target'] === false && pong_config('boss', 'ai', true)['end_at_target'] === false);
    pong_check('Boss-Konfiguration: 20 Punkte ohne Gegentor, Meister 100 mit max. 10 Gegentoren',
        (int)$boss['boss_target'] === 20 && (int)$boss['boss_max_against'] === 0
        && (int)$boss['boss_elite'] === 100 && (int)$boss['boss_elite_max_against'] === 10
        && !empty($boss['boss'])
        && (int)$medium['boss_target'] === 0 && (int)$medium['boss_max_against'] === 0
        && (int)$medium['boss_elite'] === 0 && (int)$medium['boss_elite_max_against'] === 0
        && empty($medium['boss']));
    pong_check('Sicherheitsgrenzen: 2 Stunden (864000 Ticks) und 300000 Eingaben',
        (int)$medium['max_ticks'] === 864000 && (int)$boss['max_ticks'] === 864000
        && (int)$medium['max_inputs'] === 300000 && (int)$boss['max_inputs'] === 300000);
    pong_check('KI-Tempo und Reaktion steigen mit der Stufe',
        (int)$easy['ai_speed'] === 3600 && (int)$medium['ai_speed'] === 4600
        && (int)$hard['ai_speed'] === 5600 && (int)$boss['ai_speed'] === 6600
        && (int)$easy['ai_reaction'] === 24 && (int)$medium['ai_reaction'] === 16
        && (int)$hard['ai_reaction'] === 10 && (int)$boss['ai_reaction'] === 6);
    pong_check('KI-Fehler sinkt mit der Stufe',
        (int)$easy['ai_error'] === 160000 && (int)$medium['ai_error'] === 110000
        && (int)$hard['ai_error'] === 85000 && (int)$boss['ai_error'] === 65000);
    pong_check('Basisballtempo 3600/4200/4800/5400, Stufen 180/120, Cap 9000',
        (int)$easy['base_speed'] === 3600 && (int)$medium['base_speed'] === 4200
        && (int)$hard['base_speed'] === 4800 && (int)$boss['base_speed'] === 5400
        && (int)$medium['speed_step'] === 180 && (int)$medium['point_step'] === 120
        && (int)$medium['max_speed'] === 9000);
    pong_check('Unbekannte Stufe fällt auf Mittel zurück', pong_config('quatsch')['difficulty'] === 'medium');
    pong_check('Modus in der Konfiguration: ai/local/online, unbekannt fällt auf ai',
        pong_config('medium')['mode'] === 'ai'
        && pong_config('medium', 'local')['mode'] === 'local'
        && pong_config('medium', 'online')['mode'] === 'online'
        && pong_config('medium', 'quatsch')['mode'] === 'ai');
    pong_check('Punkte: Sieg 30/45/65/140, Niederlage 5/8/12/10',
        pong_points('easy', true) === 30 && pong_points('medium', true) === 45
        && pong_points('hard', true) === 65 && pong_points('boss', true) === 140
        && pong_points('easy', false) === 5 && pong_points('medium', false) === 8
        && pong_points('hard', false) === 12 && pong_points('boss', false) === 10);
    $bossWinPoints = pong_points('boss', true);
    $bossLossPoints = pong_points('boss', false);
    pong_check('Boss-Punkte liegen in den Korridoren 130–150 (Sieg) und 8–10 (Niederlage)',
        $bossWinPoints >= 130 && $bossWinPoints <= 150
        && $bossLossPoints >= 8 && $bossLossPoints <= 10,
        $bossWinPoints . '/' . $bossLossPoints);
    pong_check('Boss-Sieg bringt mindestens doppelt so viel wie Schwer, Boss-Niederlage höchstens ein Zehntel davon',
        $bossWinPoints >= 2 * pong_points('hard', true)
        && $bossWinPoints >= 10 * $bossLossPoints,
        $bossWinPoints . '/' . $bossLossPoints);
    pong_check('Schläger bleibt im Feld', pong_clamp_paddle(-500) === 48000
        && pong_clamp_paddle(270000) === 270000 && pong_clamp_paddle(999999) === 492000);
    pong_check('Ballvorhersage gerade und mit Wandreflexion',
        pong_predict_y(100000, 3000, 10, 7000, 540000) === 130000
        && pong_predict_y(10000, -3000, 5, 7000, 540000) === 19000);

    echo "\nDeterminismus, Eingaben und end_tick\n";
    $winRun = pong_autopilot_run(42, 'medium', 'win');
    $winInputs = $winRun['inputs'];
    $winEnd = (int)$winRun['end_tick'];
    $first = pong_replay(42, $winInputs, 'medium', 'ai', [], $winEnd);
    $second = pong_replay(42, $winInputs, 'medium', 'ai', [], $winEnd);
    pong_check('Autopilot erzeugt eine gültige Gewinnrunde auf Mittel (7:0)',
        !empty($first['ok']) && !empty($first['won']) && (int)$first['score_left'] === 7
        && (int)$first['score_right'] === 0 && (int)$first['end_tick'] === $winEnd
        && !empty($first['win_achieved']) && empty($first['elite_achieved']),
        json_encode($first));
    pong_check('Replay ist deterministisch', $first === $second);
    $other = pong_replay(43, $winInputs, 'medium', 'ai', [], $winEnd);
    pong_check('Anderer Seed verändert den Verlauf',
        !empty($other['ok']) && $other['final'] !== $first['final'],
        json_encode($other['final'] ?? null));
    pong_check('Autopilot-Eingaben sind aufsteigend und gültig',
        pong_validate_inputs($winInputs, $medium)['ok'] === true
        && (function () use ($winInputs): bool {
            $prev = -1;
            foreach ($winInputs as $in) {
                if ($in['tick'] <= $prev) return false;
                $prev = (int)$in['tick'];
            }
            return true;
        })());

    $invalidCases = [
        'kein Array' => 'quatsch',
        'Eintrag kein Objekt' => [5],
        'Tick fehlt' => [['y' => 1000]],
        'y fehlt' => [['tick' => 0]],
        'Tick nicht ganzzahlig' => [['tick' => 1.5, 'y' => 1000]],
        'y nicht ganzzahlig' => [['tick' => 0, 'y' => 'abc']],
        'Tick negativ' => [['tick' => -1, 'y' => 1000]],
        'Tick am Limit' => [['tick' => 864000, 'y' => 1000]],
        'Tick doppelt' => [['tick' => 2, 'y' => 1000], ['tick' => 2, 'y' => 2000]],
        'Tick fallend' => [['tick' => 3, 'y' => 1000], ['tick' => 2, 'y' => 2000]],
        'y negativ' => [['tick' => 0, 'y' => -1]],
        'y über Feld' => [['tick' => 0, 'y' => 540001]],
    ];
    $allRejected = true;
    foreach ($invalidCases as $label => $raw) {
        $res = pong_validate_inputs($raw, $medium);
        if (!empty($res['ok'])) {
            $allRejected = false;
            pong_check('Ungültige Eingabe wird abgelehnt: ' . $label, false, json_encode($raw));
        }
    }
    pong_check('Alle ungültigen Eingaben werden abgelehnt', $allRejected);
    pong_check('Ganzzahlige Strings und Fließkommazahlen werden akzeptiert',
        pong_validate_inputs([['tick' => '0', 'y' => '270000'], ['tick' => 2.0, 'y' => 1000.0]], $medium)['ok'] === true);
    $smallCfg = $medium;
    $smallCfg['max_inputs'] = 3;
    pong_check('Mehr als max_inputs Eingaben werden abgelehnt',
        pong_validate_inputs([['tick' => 0, 'y' => 1], ['tick' => 1, 'y' => 1], ['tick' => 2, 'y' => 1], ['tick' => 3, 'y' => 1]], $smallCfg)['ok'] === false);
    pong_check('Replay lehnt ungültige Eingaben ab',
        empty(pong_replay(42, [['tick' => 5, 'y' => 999999]], 'medium', 'ai', [], 1000)['ok']));

    $missingEnd = pong_replay(42, $winInputs, 'medium');
    pong_check('Replay ohne end_tick wird abgelehnt',
        empty($missingEnd['ok']) && str_contains((string)($missingEnd['error'] ?? ''), 'Rundenende'),
        json_encode($missingEnd));
    $zeroEnd = pong_replay(42, [], 'medium', 'ai', [], 0);
    pong_check('end_tick 0 wird abgelehnt', empty($zeroEnd['ok']));
    $tooLongEnd = pong_replay(42, [], 'medium', 'ai', [], 864001);
    pong_check('end_tick über der Sicherheitsgrenze wird abgelehnt', empty($tooLongEnd['ok']));
    $atEndInput = $winInputs;
    $atEndInput[] = ['tick' => $winEnd, 'y' => 270000];
    $late = pong_replay(42, $atEndInput, 'medium', 'ai', [], $winEnd);
    pong_check('Eingaben ab end_tick werden abgelehnt',
        empty($late['ok']) && str_contains((string)($late['error'] ?? ''), 'Rundenende'), json_encode($late));
    $earlyEnd = (int)$winInputs[count($winInputs) - 1]['tick'];
    $afterEnd = pong_replay(42, $winInputs, 'medium', 'ai', [], $earlyEnd);
    pong_check('Eingaben ab einem früheren Rundenende werden abgelehnt', empty($afterEnd['ok']), json_encode($afterEnd));
    $manualShort = pong_replay(42, [], 'medium', 'ai', [], 600);
    pong_check('Manuelles Ende vor der Siegmarke wird angenommen (Runde beendet, kein Sieg)',
        !empty($manualShort['ok']) && empty($manualShort['won']) && (int)$manualShort['end_tick'] === 600
        && (int)$manualShort['duration'] === 5 && $manualShort['winner'] === null,
        json_encode($manualShort));

    echo "\nKompakte keepalive-Eingaben\n";
    $packedWin = pong_pack_inputs($winInputs);
    $unpackedWin = pong_unpack_inputs($packedWin, (int)$medium['max_inputs']);
    pong_check('Packen und Entpacken stellt die Eingaben wieder her',
        !empty($unpackedWin['ok']) && $unpackedWin['inputs'] === $winInputs
        && str_starts_with($packedWin, 'p1:') && preg_match('/^p1:[A-Za-z0-9_-]+$/', $packedWin) === 1);
    pong_check('Leere Eingaben werden kompakt als p1: kodiert',
        pong_pack_inputs([]) === 'p1:' && pong_unpack_inputs('p1:')['ok'] === true
        && pong_unpack_inputs('p1:')['inputs'] === []);
    pong_check('Entpackte Eingaben liefern dasselbe Replay',
        pong_replay(42, $unpackedWin['inputs'], 'medium', 'ai', [], $winEnd) === $first);
    $bigInputs = [];
    for ($t = 0; $t < 3000; $t++) {
        $bigInputs[] = ['tick' => $t, 'y' => ($t % 2 === 0) ? 0 : 540000];
    }
    $bigRaw = (string)json_encode(['inputs' => $bigInputs, 'end_tick' => 3000]);
    $bigPacked = pong_pack_inputs($bigInputs);
    $bigUnpacked = pong_unpack_inputs($bigPacked, (int)$medium['max_inputs']);
    pong_check('Kompakte Kodierung drückt über 64 KiB JSON deutlich unter die keepalive-Grenze',
        strlen($bigRaw) > 65536 && strlen($bigPacked) < 30000
        && !empty($bigUnpacked['ok']) && $bigUnpacked['inputs'] === $bigInputs,
        strlen($bigRaw) . ' → ' . strlen($bigPacked));
    $badPacks = ['', 'p2:AAAA', 'p1:!!!', 'p1:A', 'p1:AAAAA', 'p1:AAAA', 123];
    $allBadPacks = true;
    foreach ($badPacks as $badPack) {
        if (!empty(pong_unpack_inputs($badPack, 10)['ok'])) $allBadPacks = false;
    }
    pong_check('Ungültige kompakte Eingaben werden abgelehnt', $allBadPacks);
    pong_check('Kompakte Eingaben über max_inputs werden abgelehnt',
        empty(pong_unpack_inputs($bigPacked, 10)['ok']));

    echo "\nWandkollisionen\n";
    [$s, $rng, $cfg] = pong_test_state();
    $s['ball_y'] = 9000;
    $s['vy'] = -3000;
    $s['speed'] = 3000;
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Ball prallt oben an der Wand ab',
        (int)$s['ball_y'] === 8000 && (int)$s['vy'] === 3000, json_encode([$s['ball_y'], $s['vy']]));
    [$s, $rng, $cfg] = pong_test_state();
    $s['ball_y'] = 533000;
    $s['vy'] = 3000;
    $s['speed'] = 3000;
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Ball prallt unten an der Wand ab',
        (int)$s['ball_y'] === 530000 && (int)$s['vy'] === -3000, json_encode([$s['ball_y'], $s['vy']]));

    echo "\nSchlägerkollisionen\n";
    [$s, $rng, $cfg] = pong_test_state();
    $s['ball_x'] = PONG_LEFT_FACE + PONG_BALL_R + 1000;
    $s['ball_y'] = 270000;
    $s['vx'] = -2000;
    $s['speed'] = 4200;
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Linker Schläger trifft und erhöht das Tempo',
        (int)$s['ball_x'] === PONG_LEFT_FACE + PONG_BALL_R
        && (int)$s['vx'] > 0 && (int)$s['speed'] === 4380
        && (int)$s['rally_hits'] === 1 && (int)$s['hits'] === 1 && (int)$s['max_rally'] === 1,
        json_encode([$s['ball_x'], $s['vx'], $s['speed'], $s['rally_hits']]));
    pong_check('Mittiger Treffer spielt den Ball gerade zurück',
        (int)$s['vy'] === 0, json_encode($s['vy']));

    [$s, $rng, $cfg] = pong_test_state();
    $s['ball_x'] = PONG_RIGHT_FACE - PONG_BALL_R - 1000;
    $s['ball_y'] = 270000;
    $s['vx'] = 2000;
    $s['speed'] = 4200;
    $s['right_y'] = 270000;
    $s['right_target'] = 270000;
    $s['ai_timer'] = 10;
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Rechter Schläger trifft und erhöht das Tempo',
        (int)$s['ball_x'] === PONG_RIGHT_FACE - PONG_BALL_R
        && (int)$s['vx'] < 0 && (int)$s['speed'] === 4380
        && (int)$s['rally_hits'] === 1 && (int)$s['hits'] === 1,
        json_encode([$s['ball_x'], $s['vx'], $s['speed'], $s['rally_hits']]));

    [$s, $rng, $cfg] = pong_test_state();
    $s['ball_x'] = PONG_LEFT_FACE + PONG_BALL_R + 1000;
    $s['ball_y'] = 270000 - 47000;
    $s['vx'] = -2000;
    $s['speed'] = 4200;
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Treffer am oberen Schlägerrand spielt steil nach oben',
        (int)$s['vx'] > 0 && (int)$s['vy'] < 0, json_encode([$s['vx'], $s['vy']]));
    [$s, $rng, $cfg] = pong_test_state();
    $s['ball_x'] = PONG_LEFT_FACE + PONG_BALL_R + 1000;
    $s['ball_y'] = 270000 + 47000;
    $s['vx'] = -2000;
    $s['speed'] = 4200;
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Treffer am unteren Schlägerrand spielt steil nach unten',
        (int)$s['vx'] > 0 && (int)$s['vy'] > 0, json_encode([$s['vx'], $s['vy']]));

    echo "\nFehlschlag, Aufschlag und Endlosverhalten\n";
    [$s, $rng, $cfg] = pong_test_state();
    $s['ball_x'] = 0;
    $s['ball_y'] = 270000;
    $s['vx'] = -8000;
    $s['left_y'] = 48000;
    $s['left_target'] = 48000;
    $s['serve_count'] = 1;
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Ball hinter dem linken Schläger gibt der KI einen Punkt',
        (int)$s['score_right'] === 1 && (int)$s['score_left'] === 0 && (int)$s['total_points'] === 1,
        json_encode([$s['score_left'], $s['score_right']]));
    pong_check('Nach dem Punkt folgt ein neuer Aufschlag mit höherem Tempo',
        (int)$s['ball_x'] === 480000 && (int)$s['ball_y'] === 270000
        && (int)$s['serve_count'] === 2 && (int)$s['rally_hits'] === 0
        && (int)$s['speed'] === 4320 && (int)$s['vx'] !== 0,
        json_encode([$s['ball_x'], $s['ball_y'], $s['serve_count'], $s['speed'], $s['vx']]));

    [$s, $rng, $cfg] = pong_test_state();
    $s['ball_x'] = PONG_WIDTH;
    $s['ball_y'] = 270000;
    $s['vx'] = 8000;
    $s['right_y'] = 48000;
    $s['right_target'] = 48000;
    $s['ai_timer'] = 10;
    $s['serve_count'] = 1;
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Ball hinter dem rechten Schläger gibt dem Spieler einen Punkt',
        (int)$s['score_left'] === 1 && (int)$s['score_right'] === 0 && (int)$s['total_points'] === 1,
        json_encode([$s['score_left'], $s['score_right']]));
    pong_check('Auch nach dem Punkt der KI steigt das Aufschlagtempo',
        (int)$s['serve_count'] === 2 && (int)$s['speed'] === 4320
        && (int)$s['ball_x'] === 480000 && (int)$s['ball_y'] === 270000,
        json_encode([$s['serve_count'], $s['speed']]));

    [$s, $rng, $cfg] = pong_test_state('medium', false);
    $s['score_left'] = 6;
    $s = pong_set_left_goal($s);
    $s['serve_count'] = 4;
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Siebter Punkt setzt die Siegmarke, beendet die Runde aber nicht',
        (int)$s['score_left'] === 7 && $s['done'] === false && $s['winner'] === null
        && $s['win_achieved'] === true && (int)$s['serve_count'] === 5,
        json_encode([$s['score_left'], $s['done'], $s['winner'], $s['win_achieved'], $s['serve_count']]));

    [$s, $rng, $cfg] = pong_test_state('medium', false);
    $s['score_right'] = 6;
    $s['ball_x'] = 0;
    $s['ball_y'] = 270000;
    $s['vx'] = -8000;
    $s['left_y'] = 48000;
    $s['left_target'] = 48000;
    $s['serve_count'] = 4;
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Siebter Punkt der KI beendet die endlose Runde nicht',
        (int)$s['score_right'] === 7 && $s['done'] === false && $s['winner'] === null
        && $s['win_achieved'] === false && (int)$s['serve_count'] === 5,
        json_encode([$s['score_right'], $s['done'], $s['winner'], $s['win_achieved'], $s['serve_count']]));

    // Tages-Challenge: end_at_target beendet das Match weiterhin automatisch.
    [$s, $rng, $cfg] = pong_test_state('medium', true);
    $s['score_left'] = 6;
    $s = pong_set_left_goal($s);
    $s['serve_count'] = 4;
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Tages-Challenge: Siebter Punkt beendet die Partie als Sieg',
        (int)$s['score_left'] === 7 && $s['done'] === true && $s['winner'] === 'left'
        && (int)$s['serve_count'] === 4,
        json_encode([$s['score_left'], $s['done'], $s['winner'], $s['serve_count']]));
    [$s, $rng, $cfg] = pong_test_state('medium', true);
    $s['score_right'] = 6;
    $s['ball_x'] = 0;
    $s['ball_y'] = 270000;
    $s['vx'] = -8000;
    $s['left_y'] = 48000;
    $s['left_target'] = 48000;
    $s['serve_count'] = 4;
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Tages-Challenge: Siebter Punkt der KI beendet die Partie als Niederlage',
        (int)$s['score_right'] === 7 && $s['done'] === true && $s['winner'] === 'right'
        && (int)$s['serve_count'] === 4,
        json_encode([$s['score_right'], $s['done'], $s['winner'], $s['serve_count']]));

    echo "\nBoss-Meilensteine\n";
    [$s, $rng, $cfg] = pong_test_state('boss', false);
    $s['score_left'] = 19;
    $s['score_right'] = 0;
    $s = pong_set_left_goal($s);
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Boss: 20:0 setzt Boss-Sieg, Meister fehlt noch, Runde läuft weiter',
        (int)$s['score_left'] === 20 && $s['done'] === false
        && $s['win_achieved'] === true && $s['elite_achieved'] === false,
        json_encode([$s['score_left'], $s['done'], $s['win_achieved'], $s['elite_achieved']]));
    // Spätere Gegentore nehmen die Marke nicht zurück.
    $s['ball_x'] = 0;
    $s['ball_y'] = 270000;
    $s['vx'] = -8000;
    $s['left_y'] = 48000;
    $s['left_target'] = 48000;
    $s['right_y'] = 270000;
    $s['right_target'] = 270000;
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Boss-Sieg bleibt nach einem späteren Gegentor erhalten',
        (int)$s['score_right'] === 1 && $s['win_achieved'] === true,
        json_encode([$s['score_right'], $s['win_achieved']]));

    [$s, $rng, $cfg] = pong_test_state('boss', false);
    $s['score_left'] = 19;
    $s['score_right'] = 1;
    $s = pong_set_left_goal($s);
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Boss: 20:1 ist kein Boss-Sieg',
        (int)$s['score_left'] === 20 && $s['win_achieved'] === false && $s['elite_achieved'] === false,
        json_encode([$s['score_left'], $s['win_achieved'], $s['elite_achieved']]));

    [$s, $rng, $cfg] = pong_test_state('boss', false);
    $s['score_left'] = 99;
    $s['score_right'] = 10;
    $s = pong_set_left_goal($s);
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Boss: 100:10 setzt den Meister-Meilenstein',
        (int)$s['score_left'] === 100 && $s['elite_achieved'] === true && $s['done'] === false,
        json_encode([$s['score_left'], $s['elite_achieved'], $s['win_achieved']]));

    [$s, $rng, $cfg] = pong_test_state('boss', false);
    $s['score_left'] = 99;
    $s['score_right'] = 11;
    $s = pong_set_left_goal($s);
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Boss: 100:11 verfehlt den Meister-Meilenstein',
        (int)$s['score_left'] === 100 && $s['elite_achieved'] === false,
        json_encode([$s['score_left'], $s['elite_achieved']]));

    echo "\nTempoanstieg und Cap\n";
    [$s, $rng, $cfg] = pong_test_state();
    $s['speed'] = 8900;
    pong_bounce($s, $rng, $cfg, 'left', 270000);
    pong_check('Tempo steigt pro Treffer um 180', (int)$s['speed'] === 9000);
    pong_bounce($s, $rng, $cfg, 'left', 270000);
    pong_check('Tempo bleibt am Cap von 9000', (int)$s['speed'] === 9000);
    pong_check('Rallye-Zähler steigt bei jedem Treffer', (int)$s['rally_hits'] === 2 && (int)$s['max_rally'] === 2);

    echo "\nBoss, Rallye und Autopilot\n";
    $bossRun = pong_autopilot_run(1, 'boss', 'win');
    $bossReplay = pong_replay(1, $bossRun['inputs'], 'boss', 'ai', [], (int)$bossRun['end_tick']);
    pong_check('Boss-Autopilot erreicht 20:0 (Boss-Sieg, noch kein Meister)',
        !empty($bossReplay['ok']) && !empty($bossReplay['won'])
        && (int)$bossReplay['score_left'] === 20 && (int)$bossReplay['score_right'] === 0
        && !empty($bossReplay['win_achieved']) && empty($bossReplay['elite_achieved']),
        json_encode($bossReplay));
    pong_check('Boss 20:0 setzt Rallye-Flag, aber noch nicht das Meister-Flag',
        ((int)$bossReplay['flags'] & 1) !== 0 && ((int)$bossReplay['flags'] & 2) === 0
        && (int)$bossReplay['max_rally'] >= 15,
        json_encode(['flags' => $bossReplay['flags'] ?? null, 'max_rally' => $bossReplay['max_rally'] ?? null]));

    $masterRun = pong_autopilot_run(1, 'boss', 'win', ['stop_points' => 100]);
    $masterReplay = pong_replay(1, $masterRun['inputs'], 'boss', 'ai', [], (int)$masterRun['end_tick']);
    pong_check('Boss-Meister: 100:0 setzt Boss-Sieg und Meister-Flag',
        !empty($masterReplay['ok']) && !empty($masterReplay['won'])
        && (int)$masterReplay['score_left'] === 100 && (int)$masterReplay['score_right'] === 0
        && !empty($masterReplay['win_achieved']) && !empty($masterReplay['elite_achieved'])
        && ((int)$masterReplay['flags'] & 2) === 2,
        json_encode(['score' => [$masterReplay['score_left'] ?? null, $masterReplay['score_right'] ?? null], 'flags' => $masterReplay['flags'] ?? null]));

    $concedeOne = pong_autopilot_run(5, 'boss', 'win', ['stop_points' => 20, 'concede' => 1]);
    $concedeOneReplay = pong_replay(5, $concedeOne['inputs'], 'boss', 'ai', [], (int)$concedeOne['end_tick']);
    pong_check('Boss-Gegenprobe: 20:1 ergibt keinen Boss-Sieg',
        !empty($concedeOneReplay['ok']) && empty($concedeOneReplay['won'])
        && (int)$concedeOneReplay['score_left'] === 20 && (int)$concedeOneReplay['score_right'] === 1
        && empty($concedeOneReplay['win_achieved'])
        && ((int)$concedeOneReplay['flags'] & 2) === 0,
        json_encode($concedeOneReplay));

    $masterTen = pong_autopilot_run(1, 'boss', 'win', ['stop_points' => 100, 'concede' => 10]);
    $masterTenReplay = pong_replay(1, $masterTen['inputs'], 'boss', 'ai', [], (int)$masterTen['end_tick']);
    pong_check('Boss-Gegenprobe: 100:10 ist Meister und damit Boss-Sieg',
        !empty($masterTenReplay['ok']) && !empty($masterTenReplay['won'])
        && (int)$masterTenReplay['score_left'] === 100 && (int)$masterTenReplay['score_right'] === 10
        && !empty($masterTenReplay['elite_achieved']) && ((int)$masterTenReplay['flags'] & 2) === 2,
        json_encode(['score' => [$masterTenReplay['score_left'] ?? null, $masterTenReplay['score_right'] ?? null], 'flags' => $masterTenReplay['flags'] ?? null]));

    $masterEleven = pong_autopilot_run(1, 'boss', 'win', ['stop_points' => 100, 'concede' => 11]);
    $masterElevenReplay = pong_replay(1, $masterEleven['inputs'], 'boss', 'ai', [], (int)$masterEleven['end_tick']);
    pong_check('Boss-Gegenprobe: 100:11 ist weder Boss-Sieg noch Meister',
        !empty($masterElevenReplay['ok']) && empty($masterElevenReplay['won'])
        && (int)$masterElevenReplay['score_left'] === 100 && (int)$masterElevenReplay['score_right'] === 11
        && empty($masterElevenReplay['elite_achieved'])
        && ((int)$masterElevenReplay['flags'] & 2) === 0,
        json_encode(['score' => [$masterElevenReplay['score_left'] ?? null, $masterElevenReplay['score_right'] ?? null], 'flags' => $masterElevenReplay['flags'] ?? null]));

    $normalRun = $first;
    pong_check('Normale Stufe setzt nie das Boss-Meister-Flag',
        !empty($normalRun['ok']) && ((int)$normalRun['flags'] & 2) === 0,
        json_encode($normalRun['flags'] ?? null));
    pong_check('Rallye-Flag entspricht der längsten Rallye',
        ((int)$normalRun['flags'] & 1) === ((int)$normalRun['max_rally'] >= 15 ? 1 : 0));

    $loseAuto = pong_autopilot_run(1, 'easy', 'lose');
    $loseRun = pong_replay(1, $loseAuto['inputs'], 'easy', 'ai', [], (int)$loseAuto['end_tick']);
    pong_check('Autopilot verliert auf Leicht, wenn er den Ball nicht verfolgt',
        !empty($loseRun['ok']) && empty($loseRun['won'])
        && (int)$loseRun['score_right'] === 7 && (int)$loseRun['score_left'] < 7,
        json_encode($loseRun));

    $dailyAuto = pong_autopilot_run(42, 'medium', 'win', ['end_at_target' => true]);
    $dailyReplay = pong_replay(42, $dailyAuto['inputs'], 'medium', 'ai', [], (int)$dailyAuto['end_tick'], true);
    pong_check('Daily-Replay endet automatisch bei 7 und wertet den Sieg',
        !empty($dailyReplay['ok']) && !empty($dailyReplay['won'])
        && (int)$dailyReplay['score_left'] === 7 && (int)$dailyReplay['end_tick'] === (int)$dailyAuto['end_tick'],
        json_encode($dailyReplay));
    $dailyPastEnd = pong_replay(42, $dailyAuto['inputs'], 'medium', 'ai', [], (int)$dailyAuto['end_tick'] + 10, true);
    pong_check('Daily-Replay nach dem Matchende wird abgelehnt', empty($dailyPastEnd['ok']), json_encode($dailyPastEnd));
    $dailyPartial = pong_replay(42, [], 'medium', 'ai', [], 600, true);
    pong_check('Daily: frühes Verlassen (Teilrunde) wird als Niederlage angenommen',
        !empty($dailyPartial['ok']) && empty($dailyPartial['won']) && (int)$dailyPartial['end_tick'] === 600,
        json_encode($dailyPartial));

    $allWins = true;
    foreach (['easy', 'medium', 'hard', 'boss'] as $diff) {
        $target = $diff === 'boss' ? 20 : 7;
        for ($seed = 1; $seed <= 3; $seed++) {
            $auto = pong_autopilot_run($seed, $diff, 'win');
            $run = pong_replay($seed, $auto['inputs'], $diff, 'ai', [], (int)$auto['end_tick']);
            if (empty($run['ok']) || empty($run['won']) || (int)$run['score_left'] !== $target
                || (int)$run['score_right'] !== 0) {
                $allWins = false;
                pong_check("Autopilot gewinnt {$diff} mit Seed {$seed}", false, json_encode($run));
            }
        }
    }
    pong_check('Autopilot gewinnt alle Stufen mit den Seeds 1–3 (Boss 20:0)', $allWins);

    echo "\nZwei-Spieler-Vorbereitung\n";
    $localLeft = [['tick' => 0, 'y' => 270000]];
    $localRight = [['tick' => 0, 'y' => 48000]];
    $local = pong_replay(7, $localLeft, 'medium', 'local', $localRight, 1200);
    pong_check('Replay akzeptiert den lokalen Modus mit rechter Eingabeliste',
        !empty($local['ok']) && ($local['mode'] ?? '') === 'local' && (int)$local['end_tick'] === 1200,
        json_encode($local));
    $online = pong_replay(7, $localLeft, 'medium', 'online', $localRight, 1200);
    pong_check('Replay akzeptiert den Online-Modus', !empty($online['ok']) && ($online['mode'] ?? '') === 'online');
    $badRight = pong_replay(7, $localLeft, 'medium', 'local', [['tick' => 5, 'y' => 999999]], 1200);
    pong_check('Ungültige rechte Eingaben werden im lokalen Modus abgelehnt', empty($badRight['ok']));
    $rightLate = pong_replay(7, $localLeft, 'medium', 'local', [['tick' => 1200, 'y' => 48000]], 1200);
    pong_check('Rechte Eingaben ab end_tick werden abgelehnt', empty($rightLate['ok']));
    $fallbackMode = pong_replay(7, $localLeft, 'medium', 'quatsch', [], 1200);
    pong_check('Unbekannter Modus fällt auf KI zurück', !empty($fallbackMode['ok']) && ($fallbackMode['mode'] ?? '') === 'ai');

    echo "\nGemeinsame Fixture-Vektoren\n";
    $fixtureRaw = @file_get_contents(__DIR__ . '/fixtures/pong-vectors.json');
    $fixture = is_string($fixtureRaw) ? json_decode($fixtureRaw, true) : null;
    pong_check('Fixture-Datei ist lesbar und enthält 12 Fälle',
        is_array($fixture) && is_array($fixture['cases'] ?? null) && count($fixture['cases']) === 12
        && ($fixture['generated_by'] ?? '') === 'scripts/pong-fixtures-generate.php');
    if (is_array($fixture) && !empty($fixture['cases'])) {
        $fixtureOk = true;
        foreach ($fixture['cases'] as $case) {
            $replay = pong_replay(
                (int)$case['seed'],
                (array)$case['inputs'],
                (string)$case['difficulty'],
                (string)($case['mode'] ?? 'ai'),
                (array)($case['right_inputs'] ?? []),
                (int)($case['end_tick'] ?? 0),
                !empty($case['end_at_target'])
            );
            $expected = (array)$case['expected'];
            $actual = [
                'ok' => !empty($replay['ok']),
                'end_tick' => $replay['end_tick'] ?? null,
                'ticks' => $replay['ticks'] ?? null,
                'duration' => $replay['duration'] ?? null,
                'score_left' => $replay['score_left'] ?? null,
                'score_right' => $replay['score_right'] ?? null,
                'winner' => $replay['winner'] ?? null,
                'won' => $replay['won'] ?? null,
                'win_achieved' => $replay['win_achieved'] ?? null,
                'elite_achieved' => $replay['elite_achieved'] ?? null,
                'max_rally' => $replay['max_rally'] ?? null,
                'hits' => $replay['hits'] ?? null,
                'total_points' => $replay['total_points'] ?? null,
                'serve_count' => $replay['serve_count'] ?? null,
                'flags' => $replay['flags'] ?? null,
                'final' => $replay['final'] ?? null,
            ];
            if ($actual !== $expected) {
                $fixtureOk = false;
                pong_check('Fixture stimmt mit PHP-Replay überein: ' . (string)$case['name'], false, json_encode($actual));
            }
        }
        pong_check('Alle Fixture-Fälle stimmen mit PHP-Replay überein', $fixtureOk);
    }
} catch (Throwable $e) {
    pong_check('Pong-Selbsttest ohne Ausnahme', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Pong-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Pong-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
