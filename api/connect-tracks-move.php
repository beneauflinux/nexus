<?php
/**
 * API: Gleiswerk-Zug (Gleisteile setzen, löschen, Rätsel neu starten).
 *
 * POST { token, level, action, cells:[{cell,mask}], req }
 *   action: set | clear | reset
 *
 * Der Server akzeptiert nur Teilmengen der gespeicherten Lösung. Dadurch darf
 * der Client beim Ziehen auch einzelne Anschlüsse setzen; falsche Felder oder
 * Richtungen kosten ein Herz und werden nicht übernommen. Die Lösung selbst
 * verlässt den Server nie.
 */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/connect_tracks.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}

require_login();
csrf_check();

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$token = (string)($input['token'] ?? '');
$levelNo = (int)($input['level'] ?? 0);
$action = (string)($input['action'] ?? 'set');
$req = (string)($input['req'] ?? '');
$rawCells = $input['cells'] ?? [];
if (!is_array($rawCells)) $rawCells = [];

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    json_error('Ungültiges Spielsitzungs-Token.');
}
if ($levelNo < 1 || $levelNo > CONNECT_TRACKS_MAX_LEVELS) {
    json_error('Ungültige Levelnummer.');
}
if (!in_array($action, ['set', 'clear', 'reset'], true)) {
    json_error('Ungültige Aktion.');
}
if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $req)) {
    json_error('Ungültige Zug-Kennung.');
}

$user = current_user();
$pdo = db();
$pdo->beginTransaction();

try {
    $loaded = connect_tracks_load_session($pdo, $token, (int)$user['id']);
    if (!$loaded['ok']) {
        $pdo->rollBack();
        json_error($loaded['error'], $loaded['status']);
    }
    $session = $loaded['session'];
    $state = connect_tracks_session_state($session);
    if ($state === null) {
        $pdo->rollBack();
        json_error('Diese Runde wurde nicht serverseitig gestartet. Bitte starte eine neue Runde.', 409);
    }

    // Idempotenter Retry: exakt dieselbe Antwort wie beim ersten Zug.
    if (is_array($state['last_move'] ?? null)
        && hash_equals((string)($state['last_move']['req'] ?? ''), $req)) {
        $cached = $state['last_move']['response'] ?? null;
        if (is_array($cached)) {
            $pdo->commit();
            json_out(['ok' => true, 'replayed' => true] + $cached);
        }
    }

    $isDaily = !empty($state['daily']);
    $dailyLevels = max(1, (int)($state['daily_levels'] ?? 3));
    $solvedCount = count($state['solved'] ?? []);
    if ($isDaily && $solvedCount >= $dailyLevels) {
        $pdo->rollBack();
        json_error('Die Tages-Challenge ist bereits abgeschlossen.', 409);
    }
    if ($levelNo !== (int)$state['level']) {
        $pdo->rollBack();
        json_error('Dieses Rätsel ist nicht mehr aktuell. Bitte lade die Runde neu.', 409);
    }

    $puzzle = !empty($state['puzzle_id'])
        ? connect_tracks_puzzle_by_id((int)$state['puzzle_id'])
        : null;
    if ($puzzle === null) {
        $pdo->rollBack();
        json_error('Das Rätsel wurde noch nicht geladen.', 409);
    }

    $cells = [];
    foreach ($rawCells as $item) {
        if (!is_array($item)) {
            $pdo->rollBack();
            json_error('Ungültige Zugdaten.', 422);
        }
        $cells[] = [
            'cell' => (int)($item['cell'] ?? -1),
            'mask' => (int)($item['mask'] ?? 0),
        ];
    }
    if ($action === 'set' && !$cells) {
        $pdo->rollBack();
        json_error('Keine Gleisteile übermittelt.', 422);
    }

    $result = connect_tracks_apply_cells($state, $puzzle, $cells, $action);
    if (empty($result['ok'])) {
        $pdo->rollBack();
        json_error((string)($result['error'] ?? 'Zug nicht möglich.'), 422);
    }

    $award = null;
    $complete = false;
    $summary = connect_tracks_summary($state);
    if (!empty($result['solved'])) {
        $final = connect_tracks_finalize_level($state, $puzzle, $session);
        $complete = (bool)$final['complete'];
        $summary = $final['summary'];
        $award = connect_tracks_award_progress($pdo, $session, $state, (int)$user['id']);
    }

    $elapsed = max(0, time() - strtotime((string)$session['started_at']));
    $response = [
        'wrong'        => (bool)$result['wrong'],
        'wrong_cell'   => $result['wrong_cell'] ?? null,
        'reset'        => (bool)$result['reset'],
        'solved'       => (bool)$result['solved'],
        'hearts'       => (int)$result['hearts'],
        'board'        => (object)$result['board'],
        'level'        => $levelNo,
        'next_level'   => (int)$state['level'],
        'solved_levels'=> (int)$summary['solved'],
        'points_total' => (int)$summary['points'],
        'perfect'      => !empty($summary['perfect']),
        'award'        => $award,
        'complete'     => $complete,
        'elapsed'      => $elapsed,
        'daily'        => $isDaily,
        'daily_levels' => $isDaily ? $dailyLevels : null,
        'summary'      => $summary,
    ];
    $state['last_move'] = ['req' => $req, 'response' => $response];

    $pdo->prepare('UPDATE game_sessions SET state_json = ? WHERE id = ?')
        ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$session['id']]);
    $pdo->commit();

    json_out(['ok' => true, 'replayed' => false] + $response);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[GamingPlatform] connect-tracks-move: ' . $e->getMessage());
    json_error('Interner Fehler beim Zug.', 500);
}
