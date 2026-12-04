<?php
/**
 * API: Kronendoku-Rätsel der Spielsession.
 *
 * POST { token, level } → { ok, puzzle, elapsed, daily, daily_levels, solved_levels }
 *
 * Das Rätsel wird aus dem Seed der Session serverseitig erzeugt und mitsamt
 * Lösung in game_sessions.state_json abgelegt. Der Client bekommt nur
 * Regionen, Kronen und Markierungen – niemals die Lösung.
 *
 * Level werden der Reihe nach erzeugt; ein manipulierter Client kann weder
 * Level überspringen noch die Tages-Challenge verlängern.
 */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/meowdoku.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}

require_login();
csrf_check();

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$token   = (string)($input['token'] ?? '');
$levelNo = (int)($input['level'] ?? 0);

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    json_error('Ungültiges Spielsitzungs-Token.');
}
if ($levelNo < 1 || $levelNo > MEOWDOKU_MAX_LEVELS) {
    json_error('Ungültige Levelnummer.');
}

$user = current_user();
$pdo  = db();
$pdo->beginTransaction();

try {
    $loaded = meowdoku_load_session($pdo, $token, (int)$user['id']);
    if (!$loaded['ok']) {
        $pdo->rollBack();
        json_error($loaded['error'], $loaded['status']);
    }
    $session = $loaded['session'];

    $state = meowdoku_state($session['state_json'] ?? null);
    if ($state === null) {
        $pdo->rollBack();
        json_error('Diese Runde wurde nicht serverseitig gestartet. Bitte starte eine neue Runde.', 409);
    }

    $isDaily = !empty($state['daily']);
    $dailyLevels = max(1, (int)($state['daily_levels'] ?? 3));
    if ($isDaily && $levelNo > $dailyLevels) {
        $pdo->rollBack();
        json_error('Die Tages-Challenge umfasst genau ' . $dailyLevels . ' Rätsel.', 409);
    }

    $levels = $state['levels'];
    $changed = false;

    // Zeitstempel für die Plausibilitätsprüfung pro Level. Nur ungelöste
    // Rätsel starten die Messung beim nächsten Laden; bereits gelöste Level
    // (etwa beim Fortsetzen eines alten Spielstands) bleiben unberührt.
    if (isset($levels[$levelNo - 1])
        && empty($levels[$levelNo - 1]['solved'])
        && empty($levels[$levelNo - 1]['started_at'])) {
        $levels[$levelNo - 1]['started_at'] = time();
        $state['levels'] = $levels;
        $changed = true;
    }

    if ($levelNo > count($levels)) {
        if ($levelNo !== count($levels) + 1) {
            $pdo->rollBack();
            json_error('Rätsel ' . $levelNo . ' ist noch nicht an der Reihe.', 409);
        }
        // Nur das nächste Rätsel nach einem gelösten freischalten. Sonst könnte
        // ein Client beliebig viele Rätsel vorab erzeugen und den Server binden.
        if ($levels && empty($levels[count($levels) - 1]['solved'])) {
            $pdo->rollBack();
            json_error('Löse zuerst Rätsel ' . count($levels) . ', bevor das nächste beginnt.', 409);
        }

        try {
            $puzzle = meowdoku_generate(
                (string)$session['difficulty'],
                meowdoku_level_seed((int)$state['seed'], $levelNo)
            );
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('[GamingPlatform] meowdoku-generate: ' . $e->getMessage());
            json_error('Das Rätsel konnte nicht erzeugt werden. Bitte starte eine neue Runde.', 503);
        }

        $levels[] = [
            'n'        => (int)$puzzle['n'],
            'regions'  => $puzzle['regions'],
            'solution' => $puzzle['solution'],
            'crowns'   => [],
            'marks'    => [],
            'hearts'   => MEOWDOKU_HEARTS,
            'solved'   => false,
            'stars'    => 0,
            'resets'   => 0,
            'wrong'    => 0,
            'last_req' => '',
            'started_at' => time(),
            'solved_at' => null,
        ];
        $state['levels'] = $levels;
        $changed = true;
    }

    if ($changed) {
        $pdo->prepare('UPDATE game_sessions SET state_json = ? WHERE id = ?')
            ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$session['id']]);
    }

    $level = $levels[$levelNo - 1];
    $summary = meowdoku_summary($state);
    $elapsed = max(0, time() - strtotime((string)$session['started_at']));
    $pdo->commit();

    json_out([
        'ok'            => true,
        'puzzle'        => meowdoku_public_level($level, $levelNo),
        'elapsed'       => $elapsed,
        'daily'         => $isDaily,
        'daily_levels'  => $isDaily ? $dailyLevels : null,
        'solved_levels' => (int)$summary['solved'],
        'stars_total'   => (int)$summary['stars'],
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[GamingPlatform] meowdoku-level: ' . $e->getMessage());
    json_error('Interner Fehler beim Laden des Rätsels.', 500);
}
