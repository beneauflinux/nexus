<?php
require_once __DIR__ . '/includes/init.php';
logout_user();

// Zurück zur Startseite mit neuem Session-Handle
session_name(SESSION_NAME);
session_start();
session_regenerate_id(true);

redirect('index.php?loggedout=1');
