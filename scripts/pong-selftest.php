<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Pong: Simulation und Regeln
 * ============================================================================
 * Prüft ohne HTTP-Server:
 *   - Stufen-/Boss-Konfiguration und Punkte,
 *   - Determinismus und Eingabevalidierung,
 *   - Wand- und Schlägerkollisionen, Fehlschlag beider Seiten,
 *   - Aufschlag, Geschwindigkeitsanstieg und Cap,
 *   - Rallye-/Matchende, Boss-Flags und Zwei-Spieler-Vorbereitung,
 *   - Autopilot-Siege auf allen Stufen.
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

/** Kontrollierter Zustand für Kollisionstests. */
function pong_test_state(string $difficulty = 'medium'): array
{
    $cfg = pong_config($difficulty);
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
    pong_check('Matchziele: 7 auf Leicht/Mittel/Schwer, 11 im Boss',
        (int)$easy['target_goals'] === 7 && (int)$medium['target_goals'] === 7
        && (int)$hard['target_goals'] === 7 && (int)$boss['target_goals'] === 11);
    pong_check('Boss-Konfiguration: Ziel 11, Meister ohne Gegentor, kein Boss auf normalen Stufen',
        (int)$boss['boss_target'] === 11 && (int)$boss['boss_elite'] === 1 && !empty($boss['boss'])
        && (int)$medium['boss_target'] === 0 && (int)$medium['boss_elite'] === 0 && empty($medium['boss']));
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

    echo "\nDeterminismus und Eingaben\n";
    $winInputs = pong_autopilot_inputs(42, 'medium', 'win');
    $first = pong_replay(42, $winInputs, 'medium');
    $second = pong_replay(42, $winInputs, 'medium');
    pong_check('Autopilot erzeugt eine gültige Gewinnpartie auf Mittel',
        !empty($first['ok']) && !empty($first['won']) && (int)$first['score_left'] === 7,
        json_encode($first));
    pong_check('Replay ist deterministisch', $first === $second);
    $other = pong_replay(43, $winInputs, 'medium');
    pong_check('Anderer Seed verändert den Verlauf',
        !empty($other['ok']) && $other['final'] !== $first['final']);
    pong_check('Autopilot-Eingaben sind aufsteigend und gültig',
        pong_validate_inputs($winInputs, $medium)['ok'] === true
        && (function () use ($winInputs): bool {
            $prev = -1;
            foreach ($winInputs as $in) {
                if ($in['tick'] <= $prev) return false;
                $prev = $in['tick'];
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
        'Tick am Limit' => [['tick' => 43200, 'y' => 1000]],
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
    $tooMany = [];
    for ($i = 0; $i < 50001; $i++) $tooMany[] = ['tick' => $i, 'y' => 270000];
    pong_check('Mehr als 50.000 Eingaben werden abgelehnt',
        empty(pong_validate_inputs($tooMany, $medium)['ok']));
    pong_check('Replay lehnt ungültige Eingaben ab',
        empty(pong_replay(42, [['tick' => 5, 'y' => 999999]], 'medium')['ok']));
    $afterEnd = $winInputs;
    $afterEnd[] = ['tick' => (int)$first['ticks'], 'y' => 270000];
    $late = pong_replay(42, $afterEnd, 'medium');
    pong_check('Eingaben nach Matchende werden abgelehnt',
        empty($late['ok']) && str_contains((string)($late['error'] ?? ''), 'Matchende'), json_encode($late));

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

    echo "\nFehlschlag, Aufschlag und Matchende\n";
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

    [$s, $rng, $cfg] = pong_test_state();
    $s['score_left'] = 6;
    $s['ball_x'] = PONG_WIDTH;
    $s['ball_y'] = 270000;
    $s['vx'] = 8000;
    $s['right_y'] = 48000;
    $s['right_target'] = 48000;
    $s['ai_timer'] = 10;
    $s['serve_count'] = 4;
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Siebter Punkt beendet die Partie als Sieg',
        (int)$s['score_left'] === 7 && $s['done'] === true && $s['winner'] === 'left'
        && (int)$s['serve_count'] === 4,
        json_encode([$s['score_left'], $s['done'], $s['winner'], $s['serve_count']]));

    [$s, $rng, $cfg] = pong_test_state();
    $s['score_right'] = 6;
    $s['ball_x'] = 0;
    $s['ball_y'] = 270000;
    $s['vx'] = -8000;
    $s['left_y'] = 48000;
    $s['left_target'] = 48000;
    $s['serve_count'] = 4;
    pong_step($s, $rng, $cfg, 'ai');
    pong_check('Siebter Punkt der KI beendet die Partie als Niederlage',
        (int)$s['score_right'] === 7 && $s['done'] === true && $s['winner'] === 'right'
        && (int)$s['serve_count'] === 4,
        json_encode([$s['score_right'], $s['done'], $s['winner'], $s['serve_count']]));

    echo "\nTempoanstieg und Cap\n";
    [$s, $rng, $cfg] = pong_test_state();
    $s['speed'] = 8900;
    pong_bounce($s, $rng, $cfg, 'left', 270000);
    pong_check('Tempo steigt pro Treffer um 180', (int)$s['speed'] === 9000);
    pong_bounce($s, $rng, $cfg, 'left', 270000);
    pong_check('Tempo bleibt am Cap von 9000', (int)$s['speed'] === 9000);
    pong_check('Rallye-Zähler steigt bei jedem Treffer', (int)$s['rally_hits'] === 2 && (int)$s['max_rally'] === 2);

    echo "\nBoss, Rallye und Autopilot\n";
    $bossRun = pong_replay(1, pong_autopilot_inputs(1, 'boss', 'win'), 'boss');
    pong_check('Boss-Autopilot gewinnt 11:0',
        !empty($bossRun['ok']) && !empty($bossRun['won'])
        && (int)$bossRun['score_left'] === 11 && (int)$bossRun['score_right'] === 0,
        json_encode($bossRun));
    pong_check('Boss-Sieg ohne Gegentor setzt beide Flags (Rallye + Meister)',
        ((int)$bossRun['flags'] & 2) !== 0 && ((int)$bossRun['flags'] & 1) !== 0
        && (int)$bossRun['max_rally'] >= 15,
        json_encode(['flags' => $bossRun['flags'] ?? null, 'max_rally' => $bossRun['max_rally'] ?? null]));
    $normalRun = pong_replay(1, pong_autopilot_inputs(1, 'medium', 'win'), 'medium');
    pong_check('Normale Stufe setzt nie das Boss-Meister-Flag',
        !empty($normalRun['ok']) && ((int)$normalRun['flags'] & 2) === 0,
        json_encode($normalRun['flags'] ?? null));
    pong_check('Rallye-Flag entspricht der längsten Rallye',
        ((int)$normalRun['flags'] & 1) === ((int)$normalRun['max_rally'] >= 15 ? 1 : 0));

    $loseRun = pong_replay(1, pong_autopilot_inputs(1, 'easy', 'lose'), 'easy');
    pong_check('Autopilot verliert auf Leicht, wenn er den Ball nicht verfolgt',
        !empty($loseRun['ok']) && empty($loseRun['won'])
        && (int)$loseRun['score_right'] === 7 && (int)$loseRun['score_left'] < 7,
        json_encode($loseRun));

    $allWins = true;
    foreach (['easy', 'medium', 'hard', 'boss'] as $diff) {
        $target = $diff === 'boss' ? 11 : 7;
        for ($seed = 1; $seed <= 3; $seed++) {
            $inputs = pong_autopilot_inputs($seed, $diff, 'win');
            $run = pong_replay($seed, $inputs, $diff);
            if (empty($run['ok']) || empty($run['won']) || (int)$run['score_left'] !== $target
                || (int)$run['score_right'] >= $target) {
                $allWins = false;
                pong_check("Autopilot gewinnt {$diff} mit Seed {$seed}", false, json_encode($run));
            }
        }
    }
    pong_check('Autopilot gewinnt alle Stufen mit den Seeds 1–3', $allWins);

    echo "\nZwei-Spieler-Vorbereitung\n";
    $localLeft = [['tick' => 0, 'y' => 270000]];
    $localRight = [['tick' => 0, 'y' => 48000]];
    $local = pong_replay(7, $localLeft, 'medium', 'local', $localRight);
    pong_check('Replay akzeptiert den lokalen Modus mit rechter Eingabeliste',
        !empty($local['ok']) && ($local['mode'] ?? '') === 'local' && !empty($local['won']),
        json_encode($local));
    $online = pong_replay(7, $localLeft, 'medium', 'online', $localRight);
    pong_check('Replay akzeptiert den Online-Modus', !empty($online['ok']) && ($online['mode'] ?? '') === 'online');
    $badRight = pong_replay(7, $localLeft, 'medium', 'local', [['tick' => 5, 'y' => 999999]]);
    pong_check('Ungültige rechte Eingaben werden im lokalen Modus abgelehnt', empty($badRight['ok']));
    $fallbackMode = pong_replay(7, $localLeft, 'medium', 'quatsch', []);
    pong_check('Unbekannter Modus fällt auf KI zurück', !empty($fallbackMode['ok']) && ($fallbackMode['mode'] ?? '') === 'ai');

    echo "\nGemeinsame Fixture-Vektoren\n";
    $fixtureRaw = @file_get_contents(__DIR__ . '/fixtures/pong-vectors.json');
    $fixture = is_string($fixtureRaw) ? json_decode($fixtureRaw, true) : null;
    pong_check('Fixture-Datei ist lesbar', is_array($fixture) && !empty($fixture['cases']));
    if (is_array($fixture) && !empty($fixture['cases'])) {
        $fixtureOk = true;
        foreach ($fixture['cases'] as $case) {
            $replay = pong_replay(
                (int)$case['seed'],
                (array)$case['inputs'],
                (string)$case['difficulty'],
                (string)($case['mode'] ?? 'ai'),
                (array)($case['right_inputs'] ?? [])
            );
            $expected = (array)$case['expected'];
            $actual = [
                'ok' => !empty($replay['ok']),
                'ticks' => $replay['ticks'] ?? null,
                'duration' => $replay['duration'] ?? null,
                'score_left' => $replay['score_left'] ?? null,
                'score_right' => $replay['score_right'] ?? null,
                'winner' => $replay['winner'] ?? null,
                'won' => $replay['won'] ?? null,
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
