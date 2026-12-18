<?php
/**
 * API: Stack-Tower-Runde starten.
 *
 * POST {}                 → normale Runde mit Zufalls-Seed
 * POST { difficulty }     → Leicht/Mittel/Schwer/Experte/Boss
 * POST { daily: true }    → Tages-Challenge (ein Versuch pro Tag, Seed vom Server)
 *
 * → { ok, token, seed, config, difficulty, daily }
 *
 * Der Seed wird serverseitig erzeugt und in game_sessions.state_json
 * gespeichert. Der Client baut daraus dieselben Blöcke; beim Abschluss sendet
 * er nur seine Tipp-Frames, der Server spielt die Runde nach.
 */
require_once __DIR__ . '/../includes/init.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$difficulty = (string)($input['difficulty'] ?? 'medium');
$wantDaily = !empty($input['daily']);

// Die Tages-Challenge bleibt bei Leicht/Mittel/Schwer; Experte und Boss sind
// eigene Modi und werden nicht in den Tagesversuch gemischt.
if ($wantDaily && $difficulty === 'expert') {
    json_error('Die Tages-Challenge gibt es nicht im Experten-Modus.', 422);
}
if (!stack_is_difficulty($difficulty)) $difficulty = 'medium';

$user = current_user();
if ($difficulty === 'expert') {
    if (!$user) json_error('Der Experten-Modus braucht ein angemeldetes Konto.', 401);
    if (!stack_difficulty_unlocked((int)$user['id'], 'expert')) {
        json_error('Der Experten-Modus ist noch nicht freigeschaltet. Baue zuerst 500 Blöcke auf Schwer.', 403);
    }
}

$daily = $wantDaily && $difficulty !== 'boss';

if ($daily) {
    // Legt den Tagesversuch an (einmalig pro Tag) und nutzt den Tages-Seed.
    $token = daily_start('stack');
    $session = db_row('SELECT difficulty, state_json FROM game_sessions WHERE token = ?', [$token]);
    $state = json_decode((string)($session['state_json'] ?? ''), true) ?: [];
    $seed = (int)($state['seed'] ?? 0);
    $sessionDifficulty = (string)($session['difficulty'] ?? 'medium');
    $difficulty = stack_is_difficulty($sessionDifficulty) ? $sessionDifficulty : 'medium';
} else {
    $seed = random_int(0, 4294967295);
    // start_game_session() prüft Login, CSRF, Schwierigkeit und das Spiel selbst.
    $token = start_game_session('stack', $difficulty, ['seed' => $seed]);
}

json_out([
    'ok'         => true,
    'token'      => $token,
    'seed'       => $seed,
    'config'     => stack_config($difficulty),
    'difficulty' => $difficulty,
    'daily'      => $daily,
    'bests'      => $user ? stack_personal_bests((int)$user['id']) : [],
]);
