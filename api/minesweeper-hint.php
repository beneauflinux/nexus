<?php
/**
 * API: Minesweeper-Tipp aus dem Serverzustand.
 *
 * POST { token, action: "status" } →
 *   { ok, free_hints_used, paid_hints, free_left, hints_left }
 *
 * POST { token, action: "hint", revealed[], flags[], request_id? } →
 *   { ok, cell, row, col, number, paid, free_hints_used, free_left, paid_hints, hints_left }
 *
 * Die ersten drei Hinweise einer Runde sind kostenlos und werden im
 * serverseitigen Session-Zustand gezählt (free_hints_used). Erst danach wird
 * eine Tipp-Marke aus dem gemeinsamen Vorrat ('hint', auch für Sudoku)
 * abgezogen. Der Server wählt das erste verdeckte sichere Feld, das weder
 * aufgedeckt noch geflaggt ist.
 */
require_once __DIR__ . '/../includes/init.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}

require_login();
csrf_check();

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$token = (string)($input['token'] ?? '');
$action = (string)($input['action'] ?? 'hint');
$revealedInput = $input['revealed'] ?? null;
$flagsInput = $input['flags'] ?? [];
$requestId = (string)($input['request_id'] ?? '');

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    json_error('Ungültiges Spielsitzungs-Token.');
}
if (!in_array($action, ['status', 'hint'], true)) {
    json_error('Ungültige Tipp-Aktion.');
}
if ($requestId !== '' && !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $requestId)) {
    json_error('Ungültige Tipp-Anfrage.');
}
if ($action === 'hint' && !is_array($revealedInput)) {
    json_error('Aufdeckungen fehlen.', 422);
}
if ($action === 'hint' && !is_array($flagsInput)) {
    json_error('Fahnen sind ungültig.', 422);
}

$user = current_user();
$pdo = db();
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
    if ($session['game_key'] !== 'minesweeper') {
        $pdo->rollBack();
        json_error('Diese Spielsitzung gehört nicht zu Minesweeper.', 400);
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

    $state = minesweeper_full_state((string)($session['state_json'] ?? ''));
    if ($action === 'status') {
        $meta = minesweeper_hint_meta($state ?? []);
        $marksLeft = store_consumable_quantity((int)$user['id'], 'hint');
        $pdo->commit();
        json_out([
            'ok'              => true,
            'free_hints_used' => $meta['free_hints_used'],
            'paid_hints'      => $meta['paid_hints'],
            'free_left'       => $meta['free_left'],
            'hints_left'      => $marksLeft,
        ]);
    }

    if ($state === null) {
        $pdo->rollBack();
        json_error('Für diese Runde liegt noch kein serverseitiges Feld vor.', 409);
    }

    // Idempotente Wiederholung: Geht die Antwort nach einem Commit verloren,
    // liefert derselbe Request keine zweite Marke und keinen zweiten Hinweis.
    if ($requestId !== ''
        && (string)($state['last_hint_request'] ?? '') === $requestId
        && is_array($state['last_hint_result'] ?? null)) {
        $cached = $state['last_hint_result'];
        $pdo->commit();
        json_out(array_merge(['ok' => true], $cached));
    }

    $board = $state['board'];
    $pick = minesweeper_pick_hint_cell($board, $revealedInput, $flagsInput);
    if (empty($pick['ok'])) {
        $pdo->rollBack();
        json_error((string)($pick['error'] ?? 'Tipp nicht verfügbar.'), (int)($pick['status'] ?? 422));
    }

    $meta = minesweeper_hint_meta($state);
    $freeUsed = $meta['free_hints_used'];
    $freeLeft = $meta['free_left'];
    $paidHints = $meta['paid_hints'];
    $paid = false;
    $marksLeft = store_consumable_quantity((int)$user['id'], 'hint');

    if ($freeLeft > 0) {
        // Die drei kostenlosen Hinweise leben ausschließlich im Serverzustand.
        $freeUsed++;
        $freeLeft = max(0, MINESWEEPER_FREE_HINTS - $freeUsed);
        $state['free_hints_used'] = $freeUsed;
    } else {
        $taken = store_take_hint_mark($pdo, (int)$user['id']);
        if (!$taken['ok']) {
            $pdo->rollBack();
            json_error('Keine Tipp-Marken vorhanden. Kaufe Tipps im Punkte-Shop.', 409);
        }
        $paid = true;
        $marksLeft = $taken['quantity'];
        $paidHints++;
        $state['paid_hints'] = $paidHints;
    }

    $cell = (int)$pick['cell'];
    $cols = max(1, (int)($board['cols'] ?? 1));
    $result = [
        'cell'            => $cell,
        'row'             => intdiv($cell, $cols) + 1,
        'col'             => ($cell % $cols) + 1,
        'number'          => (int)($board['numbers'][$cell] ?? 0),
        'paid'            => $paid,
        'free_hints_used' => $freeUsed,
        'free_left'       => $freeLeft,
        'paid_hints'      => $paidHints,
        'hints_left'      => $marksLeft,
    ];
    if ($requestId !== '') {
        $state['last_hint_request'] = $requestId;
        $state['last_hint_result'] = $result;
    }

    $pdo->prepare('UPDATE game_sessions SET state_json = ? WHERE id = ?')
        ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$session['id']]);

    $pdo->commit();

    json_out(array_merge(['ok' => true], $result));
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[GamingPlatform] minesweeper-hint: ' . $e->getMessage());
    json_error('Interner Fehler beim Tipp.', 500);
}
