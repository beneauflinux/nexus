<?php
/**
 * API: Block-Blast-Zug (serverseitig geführt).
 *
 * POST { token, slot, r, c }   slot = -1 → nur Zustand abrufen/initialisieren
 *                              slot 0..2 → Block setzen, Server antwortet
 *                              mit neuem Brett, Tray und Score
 *
 * Der Server führt Brett, Tray und Punkte selbst. api/submit-score.php
 * berechnet die Belohnung später aus genau diesem Zustand.
 */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/blockblast.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}

require_login();
csrf_check();

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$token = (string)($input['token'] ?? '');
$slot  = array_key_exists('slot', $input) ? (int)$input['slot'] : -1;
$row   = array_key_exists('r', $input) ? (int)$input['r'] : 0;
$col   = array_key_exists('c', $input) ? (int)$input['c'] : 0;

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    json_error('Ungültiges Spielsitzungs-Token.');
}
if ($slot < -1 || $slot > 2) {
    json_error('Ungültiger Block.');
}
if ($slot >= 0 && ($row < 0 || $row > 7 || $col < 0 || $col > 7)) {
    json_error('Ungültige Zielposition.');
}
if (!db_table_has_column('game_sessions', 'state_json')) {
    json_error('Serverseitige Spielstände fehlen – bitte database/migrate-server-authoritative.sql importieren.', 503);
}

$user = current_user();
$pdo  = db();
$pdo->beginTransaction();

try {
    $stmt = $pdo->prepare(
        'SELECT gs.*, g.game_key
           FROM game_sessions gs JOIN games g ON g.id = gs.game_id
          WHERE gs.token = ? FOR UPDATE'
    );
    $stmt->execute([$token]);
    $session = $stmt->fetch();

    if (!$session || (int)$session['user_id'] !== (int)$user['id']) {
        $pdo->rollBack();
        json_error('Spielsitzung nicht gefunden.', 404);
    }
    if ($session['game_key'] !== 'blockblast') {
        $pdo->rollBack();
        json_error('Diese Spielsitzung gehört nicht zu Block Blast.', 400);
    }
    if ($session['status'] !== 'active') {
        $pdo->rollBack();
        json_error('Diese Spielsitzung ist bereits abgeschlossen.', 409);
    }

    $state = null;
    if (!empty($session['state_json'])) {
        $decoded = json_decode((string)$session['state_json'], true);
        if (is_array($decoded) && isset($decoded['board'])) {
            $state = $decoded;
        }
    }
    if ($state === null) {
        $state = bb_initial_state();
    }

    if ($slot >= 0 && !bb_apply_move($state, $slot, $row, $col)) {
        $pdo->rollBack();
        json_error('Dieser Zug ist nicht möglich.', 409);
    }

    $pdo->prepare('UPDATE game_sessions SET state_json = ? WHERE id = ?')
        ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$session['id']]);

    $pdo->commit();
    json_out(bb_public_state($state));
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[GamingPlatform] blockblast-move: ' . $e->getMessage());
    json_error('Interner Fehler beim Zug.', 500);
}
