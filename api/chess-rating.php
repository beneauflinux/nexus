<?php
/**
 * API: Start-Elo einmalig per Selbsteinschätzung festlegen (100–2000).
 *
 * Neue Spieler starten nicht mehr pauschal bei 1200 Elo. Die Einschätzung
 * gilt für alle drei Zeitmodi und lässt sich nur ändern, solange noch keine
 * gewertete Partie gespielt wurde.
 *
 *  POST { rating: 100–2000 } → { ok, ratings }
 */
require_once __DIR__ . '/../includes/init.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}

require_login();
csrf_check();

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$raw = $input['rating'] ?? null;

if (!is_numeric($raw) || (int)$raw != $raw) {
    json_error('Bitte gib deine Spielstärke in Elo an.');
}
$rating = (int)$raw;
if ($rating < CHESS_ELO_SELF_MIN || $rating > CHESS_ELO_SELF_MAX) {
    json_error(
        'Die Selbsteinschätzung muss zwischen ' . CHESS_ELO_SELF_MIN
        . ' und ' . CHESS_ELO_SELF_MAX . ' Elo liegen.'
    );
}

$user = current_user();

try {
    $ratings = chess_rating_set_initial((int)$user['id'], $rating);
} catch (InvalidArgumentException $e) {
    json_error($e->getMessage());
} catch (RuntimeException $e) {
    json_error($e->getMessage(), 409);
} catch (Throwable $e) {
    error_log('[GamingPlatform] chess-rating: ' . $e->getMessage());
    json_error('Spielstärke konnte nicht gespeichert werden.', 500);
}

json_out([
    'ok'      => true,
    'ratings' => $ratings,
    'message' => 'Spielstärke gespeichert: ' . $ratings['overall'] . ' Elo.',
]);
