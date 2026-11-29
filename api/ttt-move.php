<?php
/**
 * API: Tic-Tac-Toe-Zug (serverseitig geführt).
 *
 * POST { token, cell }   cell = -1 → nur Zustand abrufen/initialisieren
 *                       cell 0..8 → Spielerzug, Server antwortet mit KI-Zug
 *
 * Der Server führt Brett und Ergebnis selbst. Punkte werden später in
 * api/submit-score.php aus genau diesem Zustand berechnet.
 */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/tic_tac_toe.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}

require_login();
csrf_check();

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$token = (string)($input['token'] ?? '');
$cell  = array_key_exists('cell', $input) ? (int)$input['cell'] : -1;

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    json_error('Ungültiges Spielsitzungs-Token.');
}
if ($cell < -1 || $cell > 8) {
    json_error('Ungültiges Feld.');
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
    if ($session['game_key'] !== 'tic-tac-toe') {
        $pdo->rollBack();
        json_error('Diese Spielsitzung gehört nicht zu Tic-Tac-Toe.', 400);
    }
    if ($session['status'] !== 'active') {
        $pdo->rollBack();
        json_error('Diese Spielsitzung ist bereits abgeschlossen.', 409);
    }

    // Zustand laden oder beim ersten Aufruf anlegen.
    $state = null;
    if (!empty($session['state_json'])) {
        $decoded = json_decode((string)$session['state_json'], true);
        if (is_array($decoded) && isset($decoded['board'])) {
            $state = $decoded;
        }
    }
    if ($state === null) {
        // Startrecht alterniert pro Runde (gerade Anzahl bisheriger Sessions = KI beginnt).
        $count = (int)db_val(
            'SELECT COUNT(*) FROM game_sessions WHERE user_id = ? AND game_id = ?',
            [$user['id'], $session['game_id']]
        );
        $state = ttt_initial_state((string)$session['difficulty'], ($count % 2) === 1);
    }

    // Spielerzug anwenden (cell = -1 überspringt das).
    if ($cell >= 0 && !ttt_apply_player_move($state, $cell)) {
        $pdo->rollBack();
        json_error('Dieser Zug ist nicht möglich.', 409);
    }

    // KI antwortet, wenn sie am Zug ist.
    if (($state['status'] ?? '') === 'active' && ($state['turn'] ?? '') === 'ai') {
        ttt_apply_ai_move($state);
    }

    $pdo->prepare('UPDATE game_sessions SET state_json = ? WHERE id = ?')
        ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$session['id']]);

    $pdo->commit();
    json_out(ttt_public_state($state));
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[GamingPlatform] ttt-move: ' . $e->getMessage());
    json_error('Interner Fehler beim Zug.', 500);
}
