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
    csrf_check();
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

// Kronendoku: Seed für die Rätsel; die Rätsel entstehen beim Abruf.
if ($gameKey === 'meowdoku') {
    $meta = [
        'seed'   => random_int(0, 4294967295),
        'levels' => [],
    ];
}

// Gleiswerk: Seed für die Bankauswahl; die Rätsel selbst liegen vorbereitet.
if ($gameKey === 'connect-tracks') {
    $meta = [
        'seed'   => random_int(0, 4294967295),
        'levels' => [],
    ];
}

// Minesweeper: Das Feld entsteht serverseitig und bleibt in der Session. Der
// Client bekommt die Ansicht zum Zeichnen; die Wertung prüft Aufdeckungen und
// Fahnen später gegen genau dieses Feld.
$minesweeperResponse = null;
if ($gameKey === 'minesweeper') {
    if (!valid_difficulty($difficulty, true)) json_error('Ungültiger Schwierigkeitsgrad.');
    $seed = random_int(1, 2147483647);
    $board = minesweeper_generate($difficulty, $seed);
    $meta = [
        'seed'  => $seed,
        'board' => $board,
    ];
    $minesweeperResponse = minesweeper_public_view($board);
}

// Labyrinth malen: Die komplette Runde wird serverseitig aus dem Seed
// erzeugt und in der Session gespeichert. Der Client bekommt nur die Level
// zum Spielen; die Wertung prüft später seine Zugfolge gegen genau diese Level.
$mazeResponse = null;
if ($gameKey === 'maze') {
    if (!valid_difficulty($difficulty)) json_error('Ungültiger Schwierigkeitsgrad.');
    $seed = isset($input['seed'])
        ? validate_int($input['seed'], 1, 2147483647, 'Seed')
        : random_int(1, 2147483647);
    $round = maze_generate_round($difficulty, $seed);
    $meta = [
        'seed'       => $seed,
        'difficulty' => $difficulty,
        'levels'     => $round['levels'],
    ];
    $mazeResponse = [
        'seed'       => $seed,
        'difficulty' => $difficulty,
        'levels'     => $round['levels'],
    ];
}

$token = start_game_session($gameKey, $difficulty, $meta);
$response = ['ok' => true, 'token' => $token];
if ($mazeResponse !== null) $response['maze'] = $mazeResponse;
if ($minesweeperResponse !== null) {
    // Eine neue Runde startet mit freien Hinweisen; der Markenvorrat ist
    // derselbe gemeinsame Vorrat wie bei Sudoku.
    $minesweeperUser = current_user();
    $minesweeperResponse = array_merge($minesweeperResponse, minesweeper_hint_meta([]));
    $minesweeperResponse['hints_left'] = $minesweeperUser
        ? store_consumable_quantity((int)$minesweeperUser['id'], 'hint')
        : 0;
    $response['minesweeper'] = $minesweeperResponse;
}
json_out($response);
