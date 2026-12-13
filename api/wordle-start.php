<?php
/**
 * API: Wörtle-Runde starten.
 *
 * POST {}              → freie Runde, Lösung aus einem Zufalls-Seed
 * POST { daily: true } → Tages-Challenge (ein Versuch pro Tag)
 *
 * → { ok, token, daily, len, max }
 *
 * Die Lösung verlässt den Server nie: api/wordle-guess.php prüft jede
 * Vermutung und liefert nur das Muster zurück.
 */
require_once __DIR__ . '/../includes/init.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$daily = !empty($input['daily']);

if ($daily) {
    $token = daily_start('wordle');
} else {
    $token = start_game_session('wordle', 'medium', ['seed' => random_int(0, 4294967295)]);
}

// Versuchsliste anlegen und die Lösung festschreiben. Dadurch ändert eine
// spätere Admin-Bearbeitung der Wortliste keine laufende Runde.
$session = db_row('SELECT id, state_json FROM game_sessions WHERE token = ?', [$token]);
$state = json_decode((string)($session['state_json'] ?? ''), true) ?: [];
$changed = false;
if (!isset($state['guesses']) || !is_array($state['guesses'])) {
    $state['guesses'] = [];
    $changed = true;
}
if (!isset($state['answer']) || wordle_clean_word((string)$state['answer']) === null) {
    $seed = (int)($state['seed'] ?? 0);
    $state['answer'] = $daily
        ? wordle_daily_answer(daily_today(), $seed)
        : wordle_answer($seed);
    $changed = true;
}
if ($changed) {
    dbq('UPDATE game_sessions SET state_json = ? WHERE id = ?', [
        json_encode($state, JSON_UNESCAPED_UNICODE),
        (int)$session['id'],
    ]);
}

json_out([
    'ok'    => true,
    'token' => $token,
    'daily' => $daily,
    'len'   => WORDLE_LEN,
    'max'   => WORDLE_MAX_GUESSES,
]);
