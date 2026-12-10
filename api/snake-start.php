<?php
/**
 * API: Snake-Runde starten.
 *
 * POST {}                 → normale Runde mit Zufalls-Seed
 * POST { difficulty }     → Leicht/Mittel/Schwer/Boss
 * POST { variant }        → original | extra
 * POST { daily: true }    → Tages-Challenge (ein Versuch pro Tag, Seed vom Server)
 *
 * → { ok, token, seed, config, difficulty, variant, daily, bests }
 *
 * Der Seed wird serverseitig erzeugt und in game_sessions.state_json
 * gespeichert. Der Client baut daraus dieselbe Schlange und dasselbe Futter;
 * beim Abschluss sendet er nur seine Richtungswechsel, der Server spielt nach.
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
$variant = $daily ? 'original' : snake_variant((string)($input['variant'] ?? 'original'));

if ($daily) {
    // Legt den Tagesversuch an (einmalig pro Tag) und nutzt den Tages-Seed.
    $token = daily_start('snake');
    $session = db_row('SELECT difficulty, state_json FROM game_sessions WHERE token = ?', [$token]);
    $state = json_decode((string)($session['state_json'] ?? ''), true) ?: [];
    $seed = (int)($state['seed'] ?? 0);
    $sessionDifficulty = (string)($session['difficulty'] ?? 'medium');
    $difficulty = ($sessionDifficulty === 'boss' || valid_difficulty($sessionDifficulty)) ? $sessionDifficulty : 'medium';
    // Die Tages-Challenge läuft für alle in der Original-Version.
    $variant = snake_variant((string)($state['variant'] ?? 'original'));
} else {
    $seed = random_int(0, 4294967295);
    // start_game_session() prüft Login, CSRF, Schwierigkeit und das Spiel selbst.
    $token = start_game_session('snake', $difficulty, ['seed' => $seed, 'variant' => $variant]);
}

$user = current_user();

json_out([
    'ok'         => true,
    'token'      => $token,
    'seed'       => $seed,
    'config'     => snake_config($difficulty, $variant),
    'difficulty' => $difficulty,
    'variant'    => $variant,
    'daily'      => $daily,
    'bests'      => $user ? snake_personal_bests_all((int)$user['id']) : [],
]);
