<?php
/**
 * API: Sudoku-Tipp aus dem Serverzustand.
 *
 * POST { token, board[81], cell?, request_id? } →
 *   { ok, cell, value, paid, free_hints_used, free_left, hints_left }
 *
 * Die ersten drei Hinweise einer Runde sind kostenlos und werden im
 * serverseitigen Session-Zustand gezählt (free_hints_used). Erst danach wird
 * eine Tipp-Marke abgezogen. Der Client kann weder den Preis noch den Wert
 * oder die Anzahl der freien Hinweise bestimmen.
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
$boardInput = $input['board'] ?? null;
$cellInput = $input['cell'] ?? null;
$requestId = (string)($input['request_id'] ?? '');

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    json_error('Ungültiges Spielsitzungs-Token.');
}
if (!is_array($boardInput) || count($boardInput) !== 81) {
    json_error('Das aktuelle Spielfeld fehlt.');
}
if ($requestId !== '' && !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $requestId)) {
    json_error('Ungültige Tipp-Anfrage.');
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

    $state = json_decode((string)($session['state_json'] ?? ''), true);
    if (!is_array($state) || !isset($state['puzzle'], $state['solution'])
        || !is_array($state['puzzle']) || !is_array($state['solution'])
        || count($state['puzzle']) !== 81 || count($state['solution']) !== 81) {
        $pdo->rollBack();
        json_error('Für diese Runde liegt noch kein serverseitiges Rätsel vor.', 409);
    }

    $puzzle = array_map('intval', $state['puzzle']);
    $solution = array_map('intval', $state['solution']);
    $board = [];
    foreach ($boardInput as $value) {
        if (!is_numeric($value)) {
            $pdo->rollBack();
            json_error('Ungültiges Spielfeld.');
        }
        $board[] = (int)$value;
    }

    // Vorgaben dürfen vom Client nicht verändert worden sein.
    for ($i = 0; $i < 81; $i++) {
        if ($puzzle[$i] !== 0 && $board[$i] !== $puzzle[$i]) {
            $pdo->rollBack();
            json_error('Das Spielfeld passt nicht zum Rätsel.', 422);
        }
    }

    // Idempotente Wiederholung: Geht die Antwort nach einem Commit verloren,
    // liefert derselbe Request keine zweite Marke und keinen zweiten Hinweis aus.
    if ($requestId !== ''
        && (string)($state['last_hint_request'] ?? '') === $requestId
        && is_array($state['last_hint_result'] ?? null)) {
        $cached = $state['last_hint_result'];
        $pdo->commit();
        json_out(array_merge(['ok' => true], $cached));
    }

    $target = -1;
    if ($cellInput !== null) {
        if (!is_numeric($cellInput)) {
            $pdo->rollBack();
            json_error('Ungültige Zelle.');
        }
        $requested = (int)$cellInput;
        if ($requested >= 0 && $requested < 81
            && $puzzle[$requested] === 0
            && $board[$requested] !== $solution[$requested]) {
            $target = $requested;
        }
    }

    if ($target < 0) {
        for ($i = 0; $i < 81; $i++) {
            if ($puzzle[$i] === 0 && $board[$i] !== $solution[$i]) {
                $target = $i;
                break;
            }
        }
    }

    if ($target < 0) {
        $pdo->rollBack();
        json_error('Das Rätsel ist bereits vollständig gelöst.', 409);
    }

    $freeUsed = max(0, min(3, (int)($state['free_hints_used'] ?? 0)));
    $freeLeft = max(0, 3 - $freeUsed);
    $paid = false;
    $marksLeft = store_consumable_quantity((int)$user['id'], 'hint');

    if ($freeLeft > 0) {
        // Die drei kostenlosen Hinweise leben ausschließlich im Serverzustand.
        $freeUsed++;
        $freeLeft = max(0, 3 - $freeUsed);
        $state['free_hints_used'] = $freeUsed;
    } else {
        $stmt = $pdo->prepare(
            'SELECT quantity FROM user_consumables
              WHERE user_id = ? AND item_key = "hint" FOR UPDATE'
        );
        $stmt->execute([(int)$user['id']]);
        $quantity = (int)($stmt->fetchColumn() ?: 0);
        if ($quantity < 1) {
            $pdo->rollBack();
            json_error('Keine Tipp-Marken vorhanden. Kaufe Tipps im Punkte-Shop.', 409);
        }

        $pdo->prepare(
            'UPDATE user_consumables SET quantity = quantity - 1
              WHERE user_id = ? AND item_key = "hint" AND quantity > 0'
        )->execute([(int)$user['id']]);

        $paid = true;
        $marksLeft = max(0, $quantity - 1);
        $state['paid_hints'] = max(0, (int)($state['paid_hints'] ?? 0)) + 1;
    }

    $result = [
        'cell'            => $target,
        'value'           => (int)$solution[$target],
        'paid'            => $paid,
        'free_hints_used' => $freeUsed,
        'free_left'       => $freeLeft,
        'paid_hints'      => max(0, (int)($state['paid_hints'] ?? 0)),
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
    error_log('[GamingPlatform] sudoku-hint: ' . $e->getMessage());
    json_error('Interner Fehler beim Tipp.', 500);
}
