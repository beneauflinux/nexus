<?php
/**
 * API: Kronendoku-Zug (Markierung, Krone, löschen).
 *
 * POST { token, level, cell, target, req }
 *   target: 'mark' | 'crown' | 'empty'
 *   req:    kurze eindeutige Kennung des Client-Zugs (Idempotenz bei Retry)
 *
 * Der Server prüft den Zug gegen die gespeicherte Lösung und die bereits
 * gesetzten Kronen. Herzen, Fehler und Reset entstehen ausschließlich hier;
 * der Client sendet keine Punkte und keine „Herzen übrig“.
 */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/meowdoku.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}

require_login();
csrf_check();

$input  = json_decode(file_get_contents('php://input'), true) ?? [];
$token  = (string)($input['token'] ?? '');
$levelNo = (int)($input['level'] ?? 0);
$cell   = (int)($input['cell'] ?? -1);
$target = (string)($input['target'] ?? '');
$req    = (string)($input['req'] ?? '');

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    json_error('Ungültiges Spielsitzungs-Token.');
}
if ($levelNo < 1 || $levelNo > MEOWDOKU_MAX_LEVELS) {
    json_error('Ungültige Levelnummer.');
}
if (!in_array($target, ['mark', 'crown', 'empty', 'reset'], true)) {
    json_error('Ungültige Aktion.');
}
if ($req !== '' && !preg_match('/^[a-zA-Z0-9_-]{8,40}$/', $req)) {
    json_error('Ungültige Zug-Kennung.');
}

$user = current_user();
$pdo  = db();
$pdo->beginTransaction();

try {
    $loaded = meowdoku_load_session($pdo, $token, (int)$user['id']);
    if (!$loaded['ok']) {
        $pdo->rollBack();
        json_error($loaded['error'], $loaded['status']);
    }
    $session = $loaded['session'];

    $state = meowdoku_state($session['state_json'] ?? null);
    if ($state === null) {
        $pdo->rollBack();
        json_error('Diese Runde wurde nicht serverseitig gestartet. Bitte starte eine neue Runde.', 409);
    }

    $isDaily = !empty($state['daily']);
    $dailyLevels = max(1, (int)($state['daily_levels'] ?? 3));
    if ($levelNo > count($state['levels'])) {
        $pdo->rollBack();
        json_error('Dieses Rätsel wurde noch nicht geladen.', 409);
    }
    if ($isDaily && $levelNo > $dailyLevels) {
        $pdo->rollBack();
        json_error('Die Tages-Challenge umfasst genau ' . $dailyLevels . ' Rätsel.', 409);
    }

    $index = $levelNo - 1;
    $level = $state['levels'][$index];

    // Idempotenz: Ein Retry mit derselben Zug-Kennung verändert nichts.
    if ($req !== '' && (string)($level['last_req'] ?? '') === $req) {
        $summary = meowdoku_summary($state);
        $elapsed = max(0, time() - strtotime((string)$session['started_at']));
        $pdo->commit();
        json_out([
            'ok'            => true,
            'replayed'      => true,
            'puzzle'        => meowdoku_public_level($level, $levelNo),
            'wrong'         => false,
            'reset'         => false,
            'solved'        => !empty($level['solved']),
            'stars'         => (int)($level['stars'] ?? 0),
            'award'         => null,
            'elapsed'       => $elapsed,
            'daily'         => $isDaily,
            'daily_levels'  => $isDaily ? $dailyLevels : null,
            'solved_levels' => (int)$summary['solved'],
            'stars_total'   => (int)$summary['stars'],
        ]);
    }

    $result = meowdoku_apply_target($level, $cell, $target);
    if (!$result['ok']) {
        $pdo->rollBack();
        json_error((string)($result['error'] ?? 'Zug nicht möglich.'), 422);
    }

    $state['levels'][$index] = $level;
    $state['levels'][$index]['last_req'] = $req;
    if (!empty($result['solved'])) {
        // Zeitstempel für die Plausibilitätsprüfung pro Level.
        $state['levels'][$index]['solved_at'] = time();
    }

    // Belohnung für das gerade gelöste Rätsel sofort gutschreiben. Die Runde
    // bleibt aktiv; die Endwertung zieht diese Beträge später wieder ab.
    $award = !empty($result['solved'])
        ? meowdoku_award_progress($pdo, $session, $state, (int)$user['id'])
        : null;

    $pdo->prepare('UPDATE game_sessions SET state_json = ? WHERE id = ?')
        ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$session['id']]);

    $summary = meowdoku_summary($state);
    $elapsed = max(0, time() - strtotime((string)$session['started_at']));
    $pdo->commit();

    json_out([
        'ok'            => true,
        'replayed'      => false,
        'puzzle'        => meowdoku_public_level($level, $levelNo),
        'wrong'         => (bool)$result['wrong'],
        'reset'         => (bool)$result['reset'],
        'solved'        => (bool)$result['solved'],
        'stars'         => (int)$result['stars'],
        'award'         => $award,
        'elapsed'       => $elapsed,
        'daily'         => $isDaily,
        'daily_levels'  => $isDaily ? $dailyLevels : null,
        'solved_levels' => (int)$summary['solved'],
        'stars_total'   => (int)$summary['stars'],
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[GamingPlatform] meowdoku-move: ' . $e->getMessage());
    json_error('Interner Fehler beim Zug.', 500);
}
