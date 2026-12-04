<?php
/**
 * API: Tägliche Challenge – Status, Serie und Rangliste.
 *
 * GET ?game_key=blockfill  → Tages-Challenge-Übersicht
 *
 * Der Seed wird nicht herausgegeben, nur ein Hash zum Vergleich. Die Level
 * selbst liefert weiterhin api/blockfill-level.php aus der Session.
 */
require_once __DIR__ . '/../includes/init.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('Nur GET erlaubt.', 405);
}

require_login();

$user = current_user();
$gameKey = trim((string)($_GET['game_key'] ?? ''));
if ($gameKey !== '' && !daily_config($gameKey)) {
    json_error('Für dieses Spiel gibt es keine Tages-Challenge.', 400);
}

$date = daily_today();
$games = [];
$requested = null;

foreach (daily_games() as $key => $cfg) {
    if ($gameKey !== '' && $key !== $gameKey) continue;

    $challenge = daily_challenge($key);
    if (!$challenge) {
        json_error('Tages-Challenge konnte nicht geladen werden.', 503);
    }

    $attempt = daily_attempt((int)$user['id'], $key, $date);
    if ($attempt) $attempt = daily_attempt_view($attempt);
    $finished = $attempt && $attempt['finished_at'] !== null;

    $game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$key]);
    $premium = $game !== null && !empty($game['is_premium']);
    $unlocked = !$premium || store_game_unlocked((int)$user['id'], $game);

    $entry = [
        'game_key'     => $key,
        'label'        => $cfg['label'],
        'difficulty'   => (string)$challenge['difficulty'],
        'premium'      => $premium,
        'unlocked'     => $unlocked,
        'locked'       => !$unlocked,
        'unlock_price' => $premium ? (int)($game['unlock_price'] ?? 0) : 0,
        'unlock_url'   => game_path($key) . '?daily=1',
        'levels'       => isset($cfg['levels']) ? (int)$cfg['levels'] : null,
        'score_label'  => $cfg['score_label'] ?? 'Wert',
        'value_format' => $cfg['value_format'] ?? 'number',
        'seed_hash'    => substr(hash('sha256', (string)$challenge['seed']), 0, 16),
        'started'     => (bool)$attempt,
        'finished'    => $finished,
        'score_value' => $finished ? (int)$attempt['score_value'] : null,
        'points'      => $finished ? (int)$attempt['points'] : null,
        'assisted'    => $finished ? (bool)($attempt['assisted'] ?? false) : false,
        'rank'        => $finished ? daily_rank($key, $date, $attempt) : null,
    ];
    $games[] = $entry;
    if ($gameKey !== '') $requested = $entry;
}

$response = [
    'ok'      => true,
    'date'    => $date,
    'ends_in' => daily_ends_in(),
    'streak'  => daily_streak((int)$user['id']),
    'games'   => $games,
];

if ($requested !== null) {
    $response['leaderboard'] = daily_leaderboard($requested['game_key'], $date);
}

json_out($response);
