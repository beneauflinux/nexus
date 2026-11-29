<?php
/** API: Einen Seitenaufruf erfassen – nur mit ausdrücklicher Einwilligung. */
require_once __DIR__ . '/../includes/init.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}

require_login();
$user = current_user();
if (!analytics_allowed($user)) {
    json_error('Analyse-Tracking ist nicht aktiviert.', 403);
}

csrf_check();

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) $input = [];

$stored = analytics_track_pageview($user, $input);
json_out(['ok' => true, 'stored' => $stored]);
