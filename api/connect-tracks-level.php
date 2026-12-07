<?php
/**
 * API: Gleiswerk-Rätsel der Spielsession.
 *
 * POST { token, level } → { ok, puzzle, board, hearts, level, ... }
 *
 * Die Lösung bleibt ausschließlich in der Serverbank. Der Client erhält nur
 * A/B, Randzahlen, blaue Vorgaben und sein eigenes Brett.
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

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    json_error('Ungültiges Spielsitzungs-Token.');
}
if ($levelNo < 0 || $levelNo > CONNECT_TRACKS_MAX_LEVELS) {
    json_error('Ungültige Levelnummer.');
}

$user = current_user();
$pdo = db();
$pdo->beginTransaction();

try {
    $loaded = connect_tracks_load_session($pdo, $token, (int)$user['id'], true);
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

    // level=0 bedeutet „aktuelles Rätsel“; das erleichtert das Fortsetzen
    // eines offenen Daily-Versuchs, ohne die Levelnummer zu kennen.
    if ($levelNo === 0) $levelNo = (int)$state['level'];

    $isDaily = !empty($state['daily']);
    $dailyLevels = max(1, (int)($state['daily_levels'] ?? 3));
    $solved = count($state['solved'] ?? []);

    // Eine abgeschlossene Runde liefert ihren Endstand statt eines Fehlers.
    // So kann die UI nach einem Reload oder einer verlorenen Antwort noch
    // zuverlässig abschließen, ohne den gelösten Zähler zu raten.
    $isComplete = (string)($session['status'] ?? '') === 'finished'
        || ($isDaily && $solved >= $dailyLevels)
        || (!$isDaily && (int)$state['level'] > CONNECT_TRACKS_MAX_LEVELS);
    if ($isComplete) {
        $summary = connect_tracks_summary($state);
        $pdo->commit();
        json_out([
            'ok'            => true,
            'finished'      => true,
            'solved_levels' => $solved,
            'level'         => (int)$state['level'],
            'daily'         => $isDaily,
            'daily_levels'  => $isDaily ? $dailyLevels : null,
            'summary'       => $summary,
            'elapsed'       => max(0, time() - strtotime((string)($session['started_at'] ?? 'now'))),
        ]);
    }

    if ($levelNo < 1 || $levelNo > CONNECT_TRACKS_MAX_LEVELS) {
        $pdo->rollBack();
        json_error('Die Runde ist bereits beendet.', 409);
    }

    if ($levelNo !== (int)$state['level']) {
        $pdo->rollBack();
        json_error('Dieses Rätsel ist nicht mehr aktuell. Bitte lade die Runde neu.', 409);
    }

    $puzzle = null;
    if (!empty($state['puzzle_id'])) {
        $puzzle = connect_tracks_puzzle_by_id((int)$state['puzzle_id']);
    }
    if ($puzzle === null) {
        $puzzle = connect_tracks_puzzle_for_level((int)$state['seed'], (string)$state['difficulty'], $levelNo);
        if ($puzzle === null) {
            $pdo->rollBack();
            json_error('Für diese Größe ist noch kein Rätsel in der Bank. Bitte die Bank neu erzeugen.', 503);
        }
        $state['puzzle_id'] = (int)$puzzle['id'];
        $state['board'] = [];
        $state['hearts'] = CONNECT_TRACKS_HEARTS;
        $state['level_mistakes'] = 0;
        $state['level_resets'] = 0;
        $state['level_started_at'] = time();
        $state['last_move'] = null;
        $pdo->prepare('UPDATE game_sessions SET state_json = ? WHERE id = ?')
            ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$session['id']]);
    }

    $payload = connect_tracks_level_payload($state, $puzzle, $session);
    $payload['replayed'] = false;
    $pdo->commit();
    json_out($payload);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[GamingPlatform] connect-tracks-level: ' . $e->getMessage());
    json_error('Interner Fehler beim Laden des Rätsels.', 500);
}
