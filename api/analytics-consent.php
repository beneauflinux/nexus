<?php
/** API: Einwilligung zur anonymen Nutzungsstatistik setzen/widerrufen. */
require_once __DIR__ . '/../includes/init.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST erlaubt.', 405);
}

require_login();
if (!consent_schema_ready()) {
    json_error('Die Datenbank-Migration für Einwilligungen fehlt.', 503);
}
csrf_check();

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) $input = [];

$enabled = !empty($input['consent']) ? 1 : 0;
$user = current_user();

dbq(
    'UPDATE users SET analytics_consent = ?, analytics_consent_at = CASE WHEN ? = 1 THEN NOW() ELSE NULL END
      WHERE id = ?',
    [$enabled, $enabled, $user['id']]
);

if (!$enabled && analytics_schema_ready()) {
    dbq('DELETE FROM analytics_pageviews WHERE user_id = ?', [$user['id']]);
}

json_out(['ok' => true, 'consent' => (bool)$enabled]);
