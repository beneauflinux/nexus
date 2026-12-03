<?php
/**
 * API: Sudoku-Rätsel der Spielsession.
 *
 * POST { token }  → { ok, difficulty, puzzle[81], givens }
 *
 * Das Rätsel wird beim ersten Aufruf serverseitig erzeugt (eindeutige Lösung)
 * und in game_sessions.state_json abgelegt. Die Lösung bleibt auf dem Server.
 */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/sudoku.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}

require_login();
csrf_check();

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$token = (string)($input['token'] ?? '');

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    json_error('Ungültiges Spielsitzungs-Token.');
}
if (!db_table_has_column('game_sessions', 'state_json')) {
    json_error('Serverseitige Spielstände fehlen – bitte database/migrate-server-authoritative.sql importieren.', 503);
}

$user = current_user();
$pdo  = db();
$pdo->beginTransaction();

try {
    $stmt = $pdo->prepare(
        'SELECT gs.*, g.game_key, g.is_premium
           FROM game_sessions gs JOIN games g ON g.id = gs.game_id
          WHERE gs.token = ? FOR UPDATE'
    );
    $stmt->execute([$token]);
    $session = $stmt->fetch();

    if (!$session || (int)$session['user_id'] !== (int)$user['id']) {
        $pdo->rollBack();
        json_error('Spielsitzung nicht gefunden.', 404);
    }
    if ($session['game_key'] !== 'sudoku') {
        $pdo->rollBack();
        json_error('Diese Spielsitzung gehört nicht zu Sudoku.', 400);
    }
    if (!store_game_access_allowed(
        (int)$user['id'],
        ['id' => (int)$session['game_id'], 'game_key' => (string)$session['game_key'], 'is_premium' => (int)$session['is_premium']],
        (string)$session['difficulty']
    )) {
        $pdo->rollBack();
        json_error('Dieses Premium-Spiel ist noch nicht freigeschaltet.', 403);
    }
    if ($session['status'] !== 'active') {
        $pdo->rollBack();
        json_error('Diese Spielsitzung ist bereits abgeschlossen.', 409);
    }

    $meta = [];
    if (!empty($session['state_json'])) {
        $decoded = json_decode((string)$session['state_json'], true);
        if (is_array($decoded)) $meta = $decoded;
    }
    $state = isset($meta['puzzle']) ? $meta : null;

    if ($state === null) {
        // Bei der Tages-Challenge gibt der Server den Seed vor – so bekommen
        // alle Spieler am selben Tag dasselbe Rätsel.
        $seed = isset($meta['seed']) && is_numeric($meta['seed']) ? (int)$meta['seed'] : null;
        $state = sudoku_generate((string)$session['difficulty'], $seed);
        // Tagesmarke (und alles andere aus dem Session-Zustand) erhalten,
        // damit die Wertung den Versuch erkennt.
        foreach ($meta as $metaKey => $metaValue) {
            if (!array_key_exists($metaKey, $state)) $state[$metaKey] = $metaValue;
        }
        $pdo->prepare('UPDATE game_sessions SET state_json = ? WHERE id = ?')
            ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$session['id']]);
    }

    $pdo->commit();
    json_out([
        'ok'         => true,
        'difficulty' => (string)$session['difficulty'],
        'puzzle'     => $state['puzzle'],
        'givens'     => (int)$state['givens'],
        'free_hints_used' => max(0, min(3, (int)($state['free_hints_used'] ?? 0))),
        'paid_hints' => max(0, (int)($state['paid_hints'] ?? 0)),
        'hints_left' => store_consumable_quantity((int)$user['id'], 'hint'),
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[GamingPlatform] sudoku-puzzle: ' . $e->getMessage());
    json_error('Interner Fehler beim Erzeugen des Rätsels.', 500);
}
