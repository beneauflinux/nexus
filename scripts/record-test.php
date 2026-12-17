<?php
/**
 * NEXUS Arcade – Rekord-Multiplier und Allzeit-Bonus
 * ============================================================================
 * Prüft den zentralen Helper am echten Schema:
 *   - persönlicher Multiplier (inkl. Rundung, Cap und Flattervogel),
 *   - Allzeit-Bonus nur gegen einen anderen Spieler,
 *   - personal_best ohne Punktzuwachs,
 *   - Daily/Boss außerhalb der Belohnung,
 *   - kanonisches record-DTO und detail.record.
 *
 * Der Test läuft in einer Transaktion und macht am Ende alles rückgängig.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/record-test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/record-test.php');

$checks = 0;
$failures = 0;
$testUserIds = [];
$pdo = db();
$pdo->beginTransaction();

function rt_check(string $label, bool $ok, string $detail = ''): void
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

function rt_user(): int
{
    $suffix = bin2hex(random_bytes(4));
    $name = 'rt_' . $suffix;
    dbq(
        'INSERT INTO users (username, email, password_hash, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "1990-01-01", NOW(), 1, "user", NOW())',
        [$name, $name . '@example.invalid', password_hash('RecordTest123!', PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    $GLOBALS['testUserIds'][] = $id;
    return $id;
}

/** Nur Testkonten aus dem aktuellen Lauf entfernen; echte Bestwerte bleiben. */
function rt_clear(int $gameId, string $difficulty): void
{
    global $testUserIds;
    if ($testUserIds === []) return;
    $placeholders = implode(',', array_fill(0, count($testUserIds), '?'));
    dbq(
        'DELETE FROM game_scores WHERE game_id = ? AND difficulty = ? AND user_id IN (' . $placeholders . ')',
        array_merge([$gameId, $difficulty], $testUserIds)
    );
}

function rt_score(int $userId, int $gameId, string $difficulty, int $score, int $assisted = 0): void
{
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, assisted, created_at)
         VALUES (?, ?, ?, ?, ?, NOW())',
        [$userId, $gameId, $difficulty, $score, $assisted]
    );
}

function rt_eval(int $score, int $basePoints): array
{
    return [
        'points' => $basePoints,
        'xp' => 82,
        'score_value' => $score,
        'aux_value' => 0,
        'won' => true,
        'reason' => 'Test: ' . $score,
        'detail' => ['verified' => 'server'],
        'outcome' => 'win',
    ];
}

function rt_session(int $userId, int $gameId, string $gameKey, string $difficulty): array
{
    return [
        'user_id' => $userId,
        'game_id' => $gameId,
        'game_key' => $gameKey,
        'difficulty' => $difficulty,
        'score_mode' => 'best',
        'score_direction' => 'desc',
        'state_json' => null,
    ];
}

function rt_apply(int $userId, int $gameId, string $gameKey, string $difficulty, int $score, int $basePoints, ?string $daily = null, int $assisted = 0): array
{
    $session = rt_session($userId, $gameId, $gameKey, $difficulty);
    if ($daily !== null) {
        $session['state_json'] = json_encode(['daily' => $daily], JSON_UNESCAPED_UNICODE);
    }
    $eval = rt_eval($score, $basePoints);
    $eval['assisted'] = $assisted;
    return apply_record_rewards(db(), $session, $eval);
}

try {
    $games = [];
    foreach (['stack', 'flappy', 'g2048', 'blockblast'] as $key) {
        $games[$key] = (int)db_val('SELECT id FROM games WHERE game_key = ?', [$key]);
        rt_check('Spiel vorhanden: ' . $key, $games[$key] > 0);
    }

    echo "\nPersönlicher Rekord + Allzeit-Rekord\n";
    $a = rt_user();
    $b = rt_user();
    rt_clear($games['stack'], 'medium');
    rt_score($a, $games['stack'], 'medium', 12);
    rt_score($b, $games['stack'], 'medium', 21);
    $eval = rt_apply($a, $games['stack'], 'stack', 'medium', 24, 164);
    rt_check('nominal_points = 164 × 2,00 + 150', (int)$eval['points'] === 478, (string)$eval['points']);
    rt_check('personal_best ist true', ($eval['personal_best'] ?? false) === true);
    rt_check('record.personal ist true', ($eval['record']['personal'] ?? false) === true);
    rt_check('record.world ist true', ($eval['record']['world'] ?? false) === true);
    rt_check('Multiplier ist 2,0', (float)($eval['record']['multiplier'] ?? 0) === 2.0);
    rt_check('record_points ist 328', (int)($eval['record']['record_points'] ?? 0) === 328);
    rt_check('personal_bonus ist 164', (int)($eval['record']['personal_bonus'] ?? 0) === 164);
    rt_check('world_previous_best ist 21', (int)($eval['record']['world_previous_best'] ?? 0) === 21);
    rt_check('world_bonus ist 150', (int)($eval['record']['world_bonus'] ?? 0) === 150);
    rt_check('detail.record entspricht record', ($eval['detail']['record'] ?? null) === ($eval['record'] ?? null));
    rt_check('reason nennt Rekord und Allzeit-Rekord',
        str_contains((string)$eval['reason'], 'Rekord ×2,00')
        && str_contains((string)$eval['reason'], 'Allzeit-Rekord +150'));
    rt_check('DTO hat genau die kanonischen Felder',
        array_keys($eval['record'] ?? []) === [
            'game_key', 'difficulty', 'difficulty_label', 'unit_one', 'unit_many',
            'score', 'previous_best', 'ratio', 'multiplier', 'base_points',
            'personal', 'personal_bonus', 'record_points', 'world',
            'world_previous_best', 'world_bonus', 'nominal_points',
        ]);

    echo "\nWorld-only\n";
    $c = rt_user();
    rt_clear($games['stack'], 'medium');
    rt_score($b, $games['stack'], 'medium', 21);
    $eval = rt_apply($c, $games['stack'], 'stack', 'medium', 24, 164);
    rt_check('Weltbonus ohne persönlichen Bestwert', (int)$eval['points'] === 314, (string)$eval['points']);
    rt_check('personal_best ist false', ($eval['personal_best'] ?? true) === false);
    rt_check('record.personal ist false', ($eval['record']['personal'] ?? true) === false);
    rt_check('ratio ist null', array_key_exists('ratio', $eval['record'] ?? []) && $eval['record']['ratio'] === null);
    rt_check('record_points entspricht base_points', (int)($eval['record']['record_points'] ?? 0) === 164);

    echo "\nPersönlicher Rekord ohne Zuwachs\n";
    $d = rt_user();
    rt_clear($games['g2048'], 'easy');
    // Sentinel: ein sehr hoher Testwert verhindert, dass echte Bestwerte aus
    // der lokalen Datenbank hier einen Allzeit-Bonus auslösen.
    rt_score(rt_user(), $games['g2048'], 'easy', 2000000);
    rt_score($d, $games['g2048'], 'easy', 20);
    $eval = rt_apply($d, $games['g2048'], 'g2048', 'easy', 21, 1);
    rt_check('personal_best bleibt true', ($eval['personal_best'] ?? false) === true);
    rt_check('kein record-Objekt', !isset($eval['record']));
    rt_check('Punkte bleiben bei der Basis', (int)$eval['points'] === 1);
    rt_check('kein detail.record', !isset($eval['detail']['record']));

    echo "\nPersönlicher Rekord ohne Zuwachs + Allzeit-Rekord\n";
    $e = rt_user();
    $f = rt_user();
    rt_clear($games['stack'], 'medium');
    rt_score($e, $games['stack'], 'medium', 20);
    rt_score($f, $games['stack'], 'medium', 20);
    $eval = rt_apply($e, $games['stack'], 'stack', 'medium', 21, 1);
    rt_check('personal_bonus ist 0', (int)($eval['record']['personal_bonus'] ?? -1) === 0);
    rt_check('personal ist true', ($eval['record']['personal'] ?? false) === true);
    rt_check('world ist true', ($eval['record']['world'] ?? false) === true);
    rt_check('nominal_points = 1 + 150', (int)$eval['points'] === 151, (string)$eval['points']);
    rt_check('record_points bleibt die Basis', (int)($eval['record']['record_points'] ?? 0) === 1);

    echo "\nRundung, Cap und Flattervogel\n";
    $g = rt_user();
    rt_clear($games['stack'], 'medium');
    // Sentinel gegen echte Bestwerte aus der lokalen Datenbank.
    rt_score(rt_user(), $games['stack'], 'medium', 2000000);
    rt_score($g, $games['stack'], 'medium', 12);
    $eval = rt_apply($g, $games['stack'], 'stack', 'medium', 13, 164);
    rt_check('12 → 13 ergibt Multiplier 1,08', (float)($eval['record']['multiplier'] ?? 0) === 1.08);
    rt_check('12 → 13 ergibt 177 Punkte', (int)$eval['points'] === 177, (string)$eval['points']);
    rt_check('ratio hat vier Nachkommastellen', (float)($eval['record']['ratio'] ?? 0) === 1.0833);

    $h = rt_user();
    rt_clear($games['stack'], 'hard');
    rt_score(rt_user(), $games['stack'], 'hard', 2000000);
    rt_score($h, $games['stack'], 'hard', 10);
    $eval = rt_apply($h, $games['stack'], 'stack', 'hard', 30, 100);
    rt_check('Multiplier wird bei 2,00 gedeckelt', (float)($eval['record']['multiplier'] ?? 0) === 2.0);
    rt_check('Rekordpunkte folgen dem 2,00-Multiplier', (int)($eval['record']['record_points'] ?? 0) === 200);

    $i = rt_user();
    rt_clear($games['stack'], 'medium');
    rt_score(rt_user(), $games['stack'], 'medium', 2000000);
    rt_score($i, $games['stack'], 'medium', 12);
    $eval = rt_apply($i, $games['stack'], 'stack', 'medium', 24, 300);
    rt_check('Basis 300 × 2,00 ergibt 600', (int)$eval['record']['record_points'] === 600);
    rt_check('600er-Cap ohne Weltbonus', (int)$eval['points'] === 600);

    $i2 = rt_user();
    rt_clear($games['stack'], 'medium');
    rt_score($i2, $games['stack'], 'medium', 12);
    rt_score($b, $games['stack'], 'medium', 21);
    $eval = rt_apply($i2, $games['stack'], 'stack', 'medium', 24, 300);
    rt_check('Weltbonus kommt nach dem 600er-Cap obendrauf', (int)$eval['points'] === 750, (string)$eval['points']);
    rt_check('nominal_points bleibt 600 + 150', (int)$eval['record']['nominal_points'] === 750);

    $j = rt_user();
    rt_clear($games['flappy'], 'medium');
    // Ein absichtlich hoher Testwert verhindert, dass echte Bestwerte aus der
    // lokalen Datenbank den Allzeit-Bonus in diesem Fixture auslösen.
    rt_score(rt_user(), $games['flappy'], 'medium', 2000000);
    rt_score($j, $games['flappy'], 'medium', 12);
    $eval = rt_apply($j, $games['flappy'], 'flappy', 'medium', 18, 72);
    rt_check('Flattervogel 12 → 18 Röhren ergibt 108 Punkte', (int)$eval['points'] === 108, (string)$eval['points']);
    rt_check('Flattervogel-Multiplier ist 1,50', (float)($eval['record']['multiplier'] ?? 0) === 1.5);
    rt_check('Flattervogel-DTO nennt Röhren', ($eval['record']['unit_many'] ?? '') === 'Röhren');

    echo "\nKein Rekord und nur eigener Bestwert\n";
    $k = rt_user();
    rt_clear($games['stack'], 'medium');
    rt_score(rt_user(), $games['stack'], 'medium', 2000000);
    rt_score($k, $games['stack'], 'medium', 12);
    $eval = rt_apply($k, $games['stack'], 'stack', 'medium', 24, 164);
    rt_check('nur eigener Bestwert löst keinen Weltbonus aus', ($eval['record']['world'] ?? true) === false);
    rt_check('eigener Rekord bleibt persönlich', ($eval['record']['personal'] ?? false) === true);
    rt_check('eigener Rekord ergibt 328', (int)$eval['points'] === 328);

    $l = rt_user();
    rt_clear($games['stack'], 'medium');
    rt_score(rt_user(), $games['stack'], 'medium', 2000000);
    rt_score($l, $games['stack'], 'medium', 12);
    $eval = rt_apply($l, $games['stack'], 'stack', 'medium', 12, 164);
    rt_check('Gleichstand ist kein Rekord', ($eval['personal_best'] ?? true) === false && !isset($eval['record']));

    echo "\nGeteilter Allzeit-Rekord\n";
    $m = rt_user();
    rt_clear($games['stack'], 'medium');
    rt_score($m, $games['stack'], 'medium', 12);
    rt_score($b, $games['stack'], 'medium', 21);
    rt_score(rt_user(), $games['stack'], 'medium', 21);
    $eval = rt_apply($m, $games['stack'], 'stack', 'medium', 22, 164);
    rt_check('geteilter Rekord zahlt den Weltbonus', ($eval['record']['world'] ?? false) === true);
    rt_check('geteilter Rekord ergibt 300 + 150', (int)$eval['points'] === 450, (string)$eval['points']);

    echo "\nDaily und Boss\n";
    $n = rt_user();
    rt_clear($games['stack'], 'medium');
    rt_score($n, $games['stack'], 'medium', 12);
    rt_score($b, $games['stack'], 'medium', 21);
    $eval = rt_apply($n, $games['stack'], 'stack', 'medium', 24, 164, '2026-12-07');
    rt_check('Daily setzt personal_best', ($eval['personal_best'] ?? false) === true);
    rt_check('Daily erzeugt keinen record', !isset($eval['record']));
    rt_check('Daily verändert die Punkte nicht', (int)$eval['points'] === 164);

    $boss = rt_session($n, $games['stack'], 'stack', 'boss');
    $eval = apply_record_rewards(db(), $boss, rt_eval(24, 164));
    rt_check('Boss bleibt beim bisherigen Pfad', !isset($eval['record']) && !isset($eval['personal_best']));

    echo "\nEinheiten und Labels\n";
    $q = rt_user();
    rt_clear($games['stack'], 'medium');
    rt_score($q, $games['stack'], 'medium', 12);
    $eval = rt_apply($q, $games['stack'], 'stack', 'medium', 24, 164);
    rt_check('Stack-Label ist Mittel', ($eval['record']['difficulty_label'] ?? '') === 'Mittel');
    rt_check('Stack-Singular ist Block', ($eval['record']['unit_one'] ?? '') === 'Block');

    $o = rt_user();
    rt_clear($games['g2048'], 'easy');
    rt_score(rt_user(), $games['g2048'], 'easy', 20);
    $worldMax = (int)db_val(
        'SELECT COALESCE(MAX(score_value), 0) FROM game_scores WHERE game_id = ? AND difficulty = "easy"',
        [$games['g2048']]
    );
    $eval = rt_apply($o, $games['g2048'], 'g2048', 'easy', $worldMax + 1000, 1);
    rt_check('2048 hat kein Difficulty-Suffix',
        array_key_exists('record', $eval) && $eval['record']['difficulty_label'] === null);

    echo "\nAssisted bleibt außerhalb\n";
    $p = rt_user();
    rt_clear($games['stack'], 'medium');
    rt_score($p, $games['stack'], 'medium', 12);
    $eval = rt_apply($p, $games['stack'], 'stack', 'medium', 24, 164, null, 1);
    rt_check('Hilfsmittel setzen personal_best, aber keinen Multiplier',
        ($eval['personal_best'] ?? false) === true && !isset($eval['record']));
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Rekord-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Rekord-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
