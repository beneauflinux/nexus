<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Pong: gemeinsame Fixture-Vektoren erzeugen.
 * ============================================================================
 * Erzeugt scripts/fixtures/pong-vectors.json aus der PHP-Engine. Die
 * JS-Engine (games/pong/engine.js) muss jeden Fall bit-identisch nachspielen;
 * scripts/pong-selftest.php und scripts/pong-js-selftest.mjs prüfen das.
 *
 * Aufruf:
 *   php scripts/pong-fixtures-generate.php
 */

require_once __DIR__ . '/../includes/pong.php';

/**
 * @param array<int,array{name:string,seed:int,difficulty:string,mode:string,end_tick:int,end_at_target:bool,inputs:array,right_inputs:array,expected:array}> $cases
 * @param array<int,array{tick:int,y:int}>|null $inputs
 * @param array<int,array{tick:int,y:int}>|null $rightInputs
 * @param array<string,mixed> $options Autopilot-Optionen (stop_points, concede, end_tick)
 */
function pong_fixture_add(
    array &$cases,
    string $name,
    int $seed,
    string $difficulty,
    string $strategy = 'win',
    array $options = [],
    ?array $inputs = null,
    ?array $rightInputs = null,
    ?int $endTick = null,
    bool $endAtTarget = false,
    string $mode = 'ai'
): void {
    if ($inputs === null) {
        $options['end_at_target'] = $endAtTarget;
        $run = pong_autopilot_run($seed, $difficulty, $strategy, $options);
        $inputs = $run['inputs'];
        $endTick = (int)$run['end_tick'];
    }
    $rightInputs = $rightInputs ?? [];
    $endTick = (int)$endTick;
    $replay = pong_replay($seed, $inputs, $difficulty, $mode, $rightInputs, $endTick, $endAtTarget);
    if (empty($replay['ok'])) {
        fwrite(STDERR, "Fall {$name} fehlgeschlagen: " . (string)($replay['error'] ?? '') . "\n");
        exit(1);
    }
    $cases[] = [
        'name' => $name,
        'seed' => $seed,
        'difficulty' => $difficulty,
        'mode' => $mode,
        'end_tick' => $endTick,
        'end_at_target' => $endAtTarget,
        'inputs' => array_values($inputs),
        'right_inputs' => array_values($rightInputs),
        'expected' => [
            'ok' => true,
            'end_tick' => (int)$replay['end_tick'],
            'ticks' => (int)$replay['ticks'],
            'duration' => (int)$replay['duration'],
            'score_left' => (int)$replay['score_left'],
            'score_right' => (int)$replay['score_right'],
            'winner' => $replay['winner'],
            'won' => (bool)$replay['won'],
            'win_achieved' => (bool)$replay['win_achieved'],
            'elite_achieved' => (bool)$replay['elite_achieved'],
            'max_rally' => (int)$replay['max_rally'],
            'hits' => (int)$replay['hits'],
            'total_points' => (int)$replay['total_points'],
            'serve_count' => (int)$replay['serve_count'],
            'flags' => (int)$replay['flags'],
            'final' => $replay['final'],
        ],
    ];
}

$cases = [];

// Normale Stufen: endlos, Siegmarke bei 7 eigenen Punkten.
pong_fixture_add($cases, 'medium_autopilot_win', 42, 'medium');
pong_fixture_add($cases, 'easy_autopilot_win', 7, 'easy');
pong_fixture_add($cases, 'hard_autopilot_win', 123, 'hard');

// Boss: 20:0 = Boss-Sieg, aber noch kein Meister (Flag 2 fehlt).
pong_fixture_add($cases, 'boss_autopilot_win', 1, 'boss');
// Meister: 100:0 mit hoechstens 10 Gegentoren (Flag 2).
pong_fixture_add($cases, 'boss_autopilot_master', 1, 'boss', 'win', ['stop_points' => 100]);
// Gegenproben: 20:1 ist kein Boss-Sieg, 100:10 ist Meister, 100:11 nicht.
pong_fixture_add($cases, 'boss_concede_one', 5, 'boss', 'win', ['stop_points' => 20, 'concede' => 1]);
pong_fixture_add($cases, 'boss_master_ten_against', 1, 'boss', 'win', ['stop_points' => 100, 'concede' => 10]);
pong_fixture_add($cases, 'boss_master_eleven_against', 1, 'boss', 'win', ['stop_points' => 100, 'concede' => 11]);

// Niederlage: gegnerisches Ziel erreicht, Runde wird dort beendet.
pong_fixture_add($cases, 'easy_autopilot_lose', 1, 'easy', 'lose');

// Tages-Challenge: festes Match bis 7 (end_at_target).
pong_fixture_add($cases, 'daily_autopilot_win', 42, 'medium', 'win', [], null, null, null, true);

// Begrenzte Ziele ausserhalb des Schlägerbereichs.
pong_fixture_add(
    $cases,
    'clamped_inputs',
    99,
    'medium',
    'win',
    [],
    [
        ['tick' => 0, 'y' => 0],
        ['tick' => 5, 'y' => 540000],
        ['tick' => 10, 'y' => 123456],
        ['tick' => 20, 'y' => 48000],
        ['tick' => 30, 'y' => 492000],
        ['tick' => 45, 'y' => 270000],
    ],
    [],
    2400
);

// Zwei-Spieler-Vorbereitung (lokal) mit rechter Eingabeliste, endlos begrenzt.
pong_fixture_add(
    $cases,
    'local_two_player_prep',
    7,
    'medium',
    'win',
    [],
    [['tick' => 0, 'y' => 270000]],
    [['tick' => 0, 'y' => 48000]],
    1200,
    false,
    'local'
);

$payload = [
    'generated_by' => 'scripts/pong-fixtures-generate.php',
    'tick_rate' => PONG_TICK_RATE,
    'max_ticks' => PONG_MAX_TICKS,
    'max_inputs' => PONG_MAX_INPUTS,
    'cases' => $cases,
];
$out = __DIR__ . '/fixtures/pong-vectors.json';
$json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($json === false || file_put_contents($out, $json . "\n") === false) {
    fwrite(STDERR, "Fixture-Datei konnte nicht geschrieben werden.\n");
    exit(1);
}
echo 'Geschrieben: ' . $out . ' (' . count($cases) . " Fälle)\n";
foreach ($cases as $case) {
    echo '  ' . $case['name'] . ': ' . $case['expected']['score_left'] . ':' . $case['expected']['score_right']
        . ' won=' . ($case['expected']['won'] ? 'ja' : 'nein')
        . ' flags=' . $case['expected']['flags']
        . ' ticks=' . $case['expected']['ticks'] . "\n";
}
