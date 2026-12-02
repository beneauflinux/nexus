<?php
/**
 * Pflicht-Onboarding für Bestandsnutzer:
 * Geburtsdatum, 18+-Bestätigung und Zustimmung zu den Bedingungen.
 * Unter 18 → Account wird gesperrt und gelöscht.
 */
require_once __DIR__ . '/includes/init.php';

if (!is_logged_in()) {
    redirect('login.php');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('dashboard.php');
}

$user = current_user();
$redirect = consent_safe_redirect((string)($_POST['redirect'] ?? 'dashboard.php'));

// Abgelaufenes Token: zurück zur Seite mit dem Pflicht-Popup und lesbarer
// Meldung statt einer rohen JSON-Antwort.
if (!csrf_valid()) {
    consent_set_error('Deine Sitzung ist abgelaufen. Bitte bestätige erneut.');
    redirect($redirect);
}
$birthdate = trim((string)($_POST['birthdate'] ?? ''));
$age = age_from_birthdate($birthdate);
$ageConfirm = !empty($_POST['age_confirm']);
$terms = !empty($_POST['terms']);
$analyticsConsent = !empty($_POST['analytics_consent']) ? 1 : 0;

if (!consent_schema_ready()) {
    consent_set_error('Die Datenbank-Migration für Einwilligungen fehlt. Bitte den Administrator informieren.');
    redirect($redirect);
}

if ($age === null) {
    consent_set_error('Bitte gib ein gültiges Geburtsdatum an.');
    redirect($redirect);
}

if ($age < 18) {
    delete_account_minor((int)$user['id']);
    redirect('login.php?age=blocked');
}

if (!$ageConfirm) {
    consent_set_error('Bitte bestätige, dass du mindestens 18 Jahre alt bist.');
    redirect($redirect);
}

if (!$terms) {
    consent_set_error('Bitte akzeptiere die Nutzungsbedingungen und die Datenschutzerklärung.');
    redirect($redirect);
}

dbq(
    'UPDATE users
        SET birthdate = ?, terms_accepted_at = NOW(),
            analytics_consent = ?, analytics_consent_at = CASE WHEN ? = 1 THEN NOW() ELSE NULL END
      WHERE id = ?',
    [$birthdate, $analyticsConsent, $analyticsConsent, $user['id']]
);

unset($_SESSION['consent_error']);
redirect($redirect);
