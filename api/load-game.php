<?php
/** API: Spielstand laden. */
require_once __DIR__ . '/../includes/init.php';

header('Content-Type: application/json; charset=utf-8');
require_login();

$gameKey = trim((string)($_GET['game_key'] ?? ''));
$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) json_error('Unbekanntes Spiel.');

$user = current_user();
if (!store_game_access_allowed((int)$user['id'], $game)) {
    json_error('Dieses Premium-Spiel ist noch nicht freigeschaltet.', 403);
}
$row = db_row(
    'SELECT state, updated_at FROM game_saves WHERE user_id = ? AND game_id = ? AND slot = "auto"',
    [$user['id'], $game['id']]
);

json_out([
    'ok'   => true,
    'state'=> $row ? json_decode($row['state'], true) : null,
    'updated_at' => $row['updated_at'] ?? null,
]);
