<?php
/**
 * API: Wörtle-Verlauf der letzten beendeten Runden.
 *
 * GET → { ok, rounds: [{ id, word, solved, attempts, daily, finished_at }] }
 *
 * Nur eigene, abgeschlossene Runden – auch solche, deren Wertung nicht
 * gespeichert wurde, deren Ergebnis dem Spieler aber schon angezeigt wurde.
 * Laufende Runden und fremde Konten bleiben außen vor; die Lösung erscheint
 * erst nach dem Rundenende.
 */
require_once __DIR__ . '/../includes/init.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('Nur GET erlaubt.', 405);
}

require_login();
$user = current_user();

$limit = 8;
$rounds = [];

try {
    // Abgeschlossene Runden sind entweder bereits abgerechnet oder in ihrem
    // Zustand sichtbar beendet (sechste Vermutung bzw. Lösung getroffen).
    // Letzteres hält auch einen angezeigten Verlust mit fehlgeschlagener
    // Wertung im Verlauf. Der JSON-Filter ist nur eine Vorfilterung; ob eine
    // Runde wirklich beendet ist, entscheidet wordle_history_round().
    $stmt = db()->prepare(
        'SELECT gs.id, gs.state_json,
                COALESCE(gs.finished_at, gs.started_at) AS finished_at
           FROM game_sessions gs
           JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ? AND g.game_key = "wordle" AND gs.state_json IS NOT NULL
            AND (
              gs.status = "finished"
              OR (
                JSON_VALID(gs.state_json)
                AND (
                  JSON_LENGTH(JSON_EXTRACT(gs.state_json, "$.guesses")) >= 6
                  OR JSON_CONTAINS(
                       JSON_EXTRACT(gs.state_json, "$.guesses"),
                       JSON_QUOTE(JSON_UNQUOTE(JSON_EXTRACT(gs.state_json, "$.answer")))
                     ) = 1
                )
              )
            )
          ORDER BY COALESCE(gs.finished_at, gs.started_at) DESC, gs.id DESC
          LIMIT 16'
    );
    $stmt->execute([(int)$user['id']]);
    foreach ($stmt->fetchAll() as $row) {
        $state = json_decode((string)($row['state_json'] ?? ''), true);
        if (!is_array($state)) continue;
        $entry = wordle_history_round($state);
        if ($entry === null) continue;

        $rounds[] = [
            'id'          => (int)$row['id'],
            'word'        => $entry['word'],
            'solved'      => $entry['solved'],
            'attempts'    => $entry['attempts'],
            'daily'       => $entry['daily'],
            'finished_at' => $row['finished_at'],
        ];
        if (count($rounds) >= $limit) break;
    }

    json_out(['ok' => true, 'rounds' => $rounds]);
} catch (Throwable $e) {
    error_log('[GamingPlatform] wordle-history: ' . $e->getMessage());
    json_error('Verlauf konnte nicht geladen werden.', 500);
}
