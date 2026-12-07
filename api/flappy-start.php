<?php
/**
 * API: Flattervogel-Runde starten.
 *
 * POST {}                 → normale Runde mit Zufalls-Seed
 * POST { difficulty }     → Leicht/Mittel/Schwer/Boss
 * POST { daily: true }    → Tages-Challenge (nur mit freigeschaltetem Spiel)
 *
 * → { ok, token, seed, config, difficulty, daily }
 *
 * Der Seed wird serverseitig erzeugt und in game_sessions.state_json
 * gespeichert. Der Client baut daraus dieselben Röhren; beim Abschluss sendet
 * er nur seine Flügelschlag-Frames, der Server spielt die Runde nach.
 */
require_once __DIR__ . '/../includes/init.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$difficulty = (string)($input['difficulty'] ?? 'medium');
if ($difficulty !== 'boss' && !valid_difficulty($difficulty)) $difficulty = 'medium';
$daily = !empty($input['daily']) && $difficulty !== 'boss';
$user = current_user();

if ($daily) {
    // Legt den Tagesversuch an (einmalig pro Tag) und nutzt den Tages-Seed.
    $token = daily_start('flappy');
    $session = db_row('SELECT difficulty, state_json FROM game_sessions WHERE token = ?', [$token]);
    $state = json_decode((string)($session['state_json'] ?? ''), true) ?: [];
    $seed = (int)($state['seed'] ?? 0);
    $sessionDifficulty = (string)($session['difficulty'] ?? 'medium');
    $difficulty = ($sessionDifficulty === 'boss' || valid_difficulty($sessionDifficulty)) ? $sessionDifficulty : 'medium';
} else {
    $seed = random_int(0, 4294967295);
    // start_game_session() prüft Login, CSRF, Schwierigkeit und das Spiel selbst.
    $token = start_game_session('flappy', $difficulty, ['seed' => $seed]);
}

json_out([
    'ok'         => true,
    'token'      => $token,
    'seed'       => $seed,
    'config'     => flappy_config($difficulty),
    'difficulty' => $difficulty,
    'daily'      => $daily,
    'bests'      => $user ? flappy_personal_bests((int)$user['id']) : [],
]);
