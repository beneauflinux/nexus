<?php
/** API: Spiele-Einstellungen pro Spiel speichern (Schnellstart, Animationen). */
require_once __DIR__ . '/../includes/init.php';

header('Content-Type: application/json; charset=utf-8');
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}
csrf_check();

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$gameKey = trim((string)($input['game_key'] ?? ''));
$game = db_row('SELECT game_key FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
if (!$game) json_error('Unbekanntes Spiel.');

if (!game_settings_ready()) {
    json_error('Die Datenbank-Migration für Spiele-Einstellungen fehlt. Bitte den Administrator informieren.', 503);
}

$fields = [];
foreach (['quick_start', 'reduce_motion'] as $key) {
    if (!array_key_exists($key, $input)) continue;
    $raw = $input[$key];
    if ($raw === null) {
        $fields[$key] = null;
    } elseif ($raw === true || $raw === false) {
        $fields[$key] = $raw ? 1 : 0;
    } elseif ($raw === 0 || $raw === 1) {
        $fields[$key] = (int)$raw;
    } else {
        json_error('Ungültiger Wert für ' . $key . '.');
    }
}
if ($fields === []) json_error('Keine Einstellung übermittelt.');

$user = current_user();
$userId = (int)$user['id'];
$existing = db_row(
    'SELECT quick_start, reduce_motion FROM user_game_settings WHERE user_id = ? AND game_key = ?',
    [$userId, $gameKey]
);
$quick = array_key_exists('quick_start', $fields)
    ? $fields['quick_start']
    : ($existing ? ($existing['quick_start'] === null ? null : (int)$existing['quick_start']) : null);
$motion = array_key_exists('reduce_motion', $fields)
    ? $fields['reduce_motion']
    : ($existing ? ($existing['reduce_motion'] === null ? null : (int)$existing['reduce_motion']) : null);

if ($quick === null && $motion === null) {
    dbq('DELETE FROM user_game_settings WHERE user_id = ? AND game_key = ?', [$userId, $gameKey]);
} else {
    dbq(
        'INSERT INTO user_game_settings (user_id, game_key, quick_start, reduce_motion)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE quick_start = VALUES(quick_start), reduce_motion = VALUES(reduce_motion)',
        [$userId, $gameKey, $quick, $motion]
    );
}

$defaults = game_settings_defaults($user);
$overrides = game_settings_overrides($user);
$own = $overrides[$gameKey] ?? [];
json_out([
    'ok'        => true,
    'defaults'  => $defaults,
    'overrides' => [
        'quick_start'   => $own['quick_start'] ?? null,
        'reduce_motion' => $own['reduce_motion'] ?? null,
    ],
    'effective' => [
        'quick_start'   => $own['quick_start'] ?? $defaults['quick_start'],
        'reduce_motion' => $own['reduce_motion'] ?? $defaults['reduce_motion'],
    ],
]);
