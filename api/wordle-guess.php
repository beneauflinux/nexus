<?php
/**
 * API: Wörtle-Vermutung prüfen (serverseitig geführt).
 *
 * POST { token }          → nur Zustand abrufen (Wiedereinstieg)
 * POST { token, guess }   → Vermutung eintragen, Antwort enthält das Muster
 *
 * Die Lösung bleibt auf dem Server; der Client erfährt sie erst, wenn die
 * Runde vorbei ist. Wertung später aus genau diesem Zustand (score_wordle).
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
$rawGuess = trim((string)($input['guess'] ?? ''));
// Normalisiert Groß-/Kleinschreibung und getrennte Umlaute, prüft die Länge.
$guess = $rawGuess === '' ? '' : wordle_clean_word($rawGuess);

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    json_error('Ungültiges Spielsitzungs-Token.', 400);
}
if ($rawGuess !== '' && $guess === null) {
    json_error('Bitte genau fünf Buchstaben eingeben.', 422);
}
$guess = (string)$guess;

$user = current_user();
$pdo  = db();

try {
    $pdo->beginTransaction();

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
    if ($session['game_key'] !== 'wordle') {
        $pdo->rollBack();
        json_error('Diese Spielsitzung gehört nicht zu Wörtle.', 400);
    }
    if ($session['status'] !== 'active') {
        $pdo->rollBack();
        json_error('Diese Spielsitzung ist bereits abgeschlossen.', 409);
    }

    $state = json_decode((string)($session['state_json'] ?? ''), true);
    if (!is_array($state) || !isset($state['seed'])) {
        $pdo->rollBack();
        json_error('Diese Runde wurde nicht serverseitig gestartet. Bitte starte neu.', 409);
    }
    if (!isset($state['guesses']) || !is_array($state['guesses'])) $state['guesses'] = [];

    if ($guess !== '') {
        if (wordle_status($state) !== 'active') {
            $pdo->rollBack();
            json_error('Die Runde ist schon beendet.', 409);
        }
        if (in_array($guess, wordle_guesses($state), true)) {
            $pdo->rollBack();
            json_error('Dieses Wort hast du schon versucht.', 409);
        }
        $state['guesses'][] = $guess;
        $pdo->prepare('UPDATE game_sessions SET state_json = ? WHERE id = ?')
            ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$session['id']]);
    }

    $pdo->commit();
    json_out(wordle_public_state($state));
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[GamingPlatform] wordle-guess: ' . $e->getMessage());
    json_error('Interner Fehler beim Zug.', 500);
}
