<?php
/**
 * API: Blockfill-Level der Spielsession.
 *
 * POST { token, level, path? }  → { ok, level, n, cells[], start, done[], hints{} }
 *
 * path ist die Linie des vorigen Levels (beim Fortsetzen nötig). Sie wird
 * serverseitig geprüft und in state_json als Fortschritt gemerkt: nur so kann
 * ein offener Tagesversuch ohne lokalen Spielstand weitergehen, ohne dass die
 * Wertung beim Abschluss etwas anderes prüft als vorher.
 *
 * Die Level werden aus dem Seed der Session serverseitig erzeugt und in
 * game_sessions.state_json abgelegt. Der Client bekommt sie einzeln und der
 * Reihe nach; beim Abschluss prüft der Server die gezeichneten Linien gegen
 * genau diese gespeicherten Level.
 *
 * Der Lösungsweg bleibt bewusst auf dem Server: Hinweise liefert nur
 * api/blockfill-hint.php und zählt sie dabei pro Level.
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

    // Die Tages-Challenge hat eine feste Levelzahl. Auch ein manipulierter
    // Client kann damit kein viertes Level anfordern.
    if (!empty($state['daily'])) {
        $dailyLevels = max(1, (int)($state['daily_levels'] ?? 3));
        if ($levelNo > $dailyLevels) {
            $pdo->rollBack();
            json_error('Die Tages-Challenge umfasst genau ' . $dailyLevels . ' Level.', 409);
        }
    }

    $levels = $state['levels'];
    $changed = false;

    // Fortschritt fürs Fortsetzen: die Linie des vorigen Levels einmalig prüfen
    // und merken. Ungültige Linien werden still ignoriert – die Wertung prüft
    // beim Abschluss ohnehin jede eingereichte Linie erneut.
    if ($levelNo > 1 && is_array($path) && isset($levels[$levelNo - 2])) {
        $done = is_array($state['done'] ?? null) ? $state['done'] : [];
        if (!isset($done[$levelNo - 2]) && blockfill_check_stroke($levels[$levelNo - 2], $path) === null) {
            $done[$levelNo - 2] = array_values(array_map('intval', $path));
            $state['done'] = $done;
            $changed = true;
        }
    }

    if ($levelNo > count($levels)) {
        if ($levelNo !== count($levels) + 1) {
            $pdo->rollBack();
            json_error('Level ' . $levelNo . ' ist noch nicht an der Reihe.', 409);
        }
        $levels[] = blockfill_generate((string)$session['difficulty'], blockfill_level_seed((int)$state['seed'], $levelNo));
        $state['levels'] = $levels;
        $changed = true;
    }

    if ($changed) {
        $pdo->prepare('UPDATE game_sessions SET state_json = ? WHERE id = ?')
            ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$session['id']]);
    }

    $level = $levels[$levelNo - 1];
    $pdo->commit();

    json_out([
        'ok'    => true,
        'level' => $levelNo,
        'n'     => (int)$level['n'],
        'cells' => $level['path'],
        'start' => (int)$level['start'],
        'done'  => array_values($state['done'] ?? []),
        'hints' => is_array($state['hints'] ?? null) ? $state['hints'] : [],
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[GamingPlatform] blockfill-level: ' . $e->getMessage());
    json_error('Interner Fehler beim Erzeugen des Levels.', 500);
}
