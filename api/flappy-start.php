<?php
/**
 * API: Flattervogel-Runde starten.
 *
 * POST {} oder { difficulty }
 * → { ok, token, seed, config }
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
if (!valid_difficulty($difficulty)) $difficulty = 'medium';

$seed = random_int(0, 4294967295);

// start_game_session() prüft Login, CSRF, Schwierigkeit und das Spiel selbst.
$token = start_game_session('flappy', $difficulty, ['seed' => $seed]);

json_out([
    'ok'     => true,
    'token'  => $token,
    'seed'   => $seed,
    'config' => flappy_config(),
]);
