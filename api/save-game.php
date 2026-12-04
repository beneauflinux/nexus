<?php
/** API: Spielstand speichern (Login: MySQL, Guest: wird clientseitig geregelt). */
require_once __DIR__ . '/../includes/init.php';

header('Content-Type: application/json; charset=utf-8');
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}
csrf_check();

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$action = (string)($input['action'] ?? 'save');
$gameKey = trim((string)($input['game_key'] ?? ''));

$game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) json_error('Unbekanntes Spiel.');
$user = current_user();
if (!store_game_access_allowed((int)$user['id'], $game)) {
    json_error('Dieses Premium-Spiel ist noch nicht freigeschaltet.', 403);
}

if ($action === 'delete') {
    dbq('DELETE FROM game_saves WHERE user_id = ? AND game_id = ? AND slot = "auto"', [$user['id'], $game['id']]);
    json_out(['ok' => true, 'deleted' => true]);
}

$state = $input['state'] ?? null;
if (!is_array($state)) json_error('Ungültiger Spielstand.');
if (strlen(json_encode($state)) > 200000) json_error('Spielstand zu groß.');

// Upsert in Slot "auto"
dbq(
    'INSERT INTO game_saves (user_id, game_id, slot, state, updated_at)
     VALUES (?, ?, "auto", ?, NOW())
     ON DUPLICATE KEY UPDATE state = VALUES(state), updated_at = NOW()',
    [$user['id'], $game['id'], json_encode($state, JSON_UNESCAPED_UNICODE)]
);

json_out(['ok' => true]);
