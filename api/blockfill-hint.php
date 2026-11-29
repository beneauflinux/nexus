<?php
/**
 * API: Blockfill-Hinweis.
 *
 * POST { token, level, path[] }  → { ok, cell, hints }
 *
 * Der Client schickt seine bisher gezeichnete Linie. Ist sie ein Präfix der
 * gespeicherten Lösung, liefert der Server den nächsten Schritt und zählt den
 * Hinweis für dieses Level in game_sessions.state_json hoch. Sterne und Punkte
 * entstehen später ausschließlich aus diesen serverseitigen Zählern.
 */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/blockfill.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}

require_login();
csrf_check();

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$token   = (string)($input['token'] ?? '');
$levelNo = (int)($input['level'] ?? 0);
$path    = $input['path'] ?? null;

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    json_error('Ungültiges Spielsitzungs-Token.');
}
if ($levelNo < 1 || $levelNo > BLOCKFILL_MAX_LEVELS) {
    json_error('Ungültige Levelnummer.');
}

$user = current_user();
$pdo  = db();
$pdo->beginTransaction();

try {
    $loaded = blockfill_load_session($pdo, $token, (int)$user['id']);
    if (!$loaded['ok']) {
        $pdo->rollBack();
        json_error($loaded['error'], $loaded['status']);
    }
    $session = $loaded['session'];

    $state = blockfill_state($session['state_json'] ?? null);
    if ($state === null) {
        $pdo->rollBack();
        json_error('Diese Runde wurde nicht serverseitig gestartet. Bitte starte eine neue Runde.', 409);
    }

    $level = $state['levels'][$levelNo - 1] ?? null;
    if (!is_array($level)) {
        $pdo->rollBack();
        json_error('Level ' . $levelNo . ' wurde noch nicht geliefert.', 409);
    }

    $step = blockfill_hint_step($level, $path);
    if (!$step['ok']) {
        $pdo->rollBack();
        json_error($step['error'], 422);
    }

    $hints = is_array($state['hints'] ?? null) ? $state['hints'] : [];
    $hints[$levelNo] = (int)($hints[$levelNo] ?? 0) + 1;
    $state['hints'] = $hints;
    $pdo->prepare('UPDATE game_sessions SET state_json = ? WHERE id = ?')
        ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$session['id']]);

    $cell = (int)$step['cell'];
    $pdo->commit();

    json_out([
        'ok'    => true,
        'cell'  => $cell,
        'hints' => $hints[$levelNo],
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[GamingPlatform] blockfill-hint: ' . $e->getMessage());
    json_error('Interner Fehler beim Hinweis.', 500);
}
