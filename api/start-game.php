<?php
/** API: Spielsession starten → einmaliges Token für die Punktevergabe. */
require_once __DIR__ . '/../includes/init.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$gameKey = trim((string)($input['game_key'] ?? ''));
$difficulty = (string)($input['difficulty'] ?? 'easy');

if ($gameKey === '' || strlen($gameKey) > 40) {
    json_error('Ungültiger Spiel-Schlüssel.');
}

// Tägliche Challenge: ein Versuch pro Tag, Seed vom Server.
if (!empty($input['daily'])) {
    $token = daily_start($gameKey);
    json_out(['ok' => true, 'token' => $token, 'daily' => true]);
}

// Schach: Bot-Stärke und Zeitkontrolle gehören in die Session, damit die
// Bewertung später nicht mehr auf Client-Angaben angewiesen ist.
$meta = [];
if ($gameKey === 'chess') {
    $botElo = validate_int($input['bot_elo'] ?? null, 500, 2800, 'Bot-Elo');
    $tc = chess_time_from_input($input['time_control'] ?? null);
    if (!$tc) json_error('Zeitkontrolle fehlt oder ist ungültig.');
    $meta = [
        'mode'         => 'bot',
        'bot_elo'      => $botElo,
        'time_control' => $tc,
    ];
}

// Blockfill: Seed für die Level; die Level selbst entstehen beim Abruf.
if ($gameKey === 'blockfill') {
    $meta = [
        'seed'   => random_int(0, 4294967295),
        'levels' => [],
    ];
}

$token = start_game_session($gameKey, $difficulty, $meta);
json_out(['ok' => true, 'token' => $token]);
