<?php
/** API: Spielergebnis einreichen → serverseitige Bewertung + Belohnungen. */
require_once __DIR__ . '/../includes/init.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$token  = (string)($input['token'] ?? '');
$result = is_array($input['result'] ?? null) ? $input['result'] : [];

if ($token === '') {
    json_error('Spielsitzungs-Token fehlt.');
}

$awarded = evaluate_and_award($token, $result);
json_out($awarded);
