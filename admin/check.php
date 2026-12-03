<?php
/**
 * Admin-Bereich: System-Check mit Admin-Navigation.
 * Die eigentliche Prüflogik bleibt in check.php, damit die öffentliche
 * Installationsprüfung und der Admin-Aufruf dieselben Ergebnisse liefern.
 */
require_once __DIR__ . '/../includes/init.php';
require_login();
require_admin();

$adminCheck = true;
require __DIR__ . '/../check.php';
