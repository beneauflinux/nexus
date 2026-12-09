<?php
/**
 * Frühere eigene Übersicht – jetzt Teil des Profils.
 *
 * Die Seite leitet alle Aufrufe zu profile.php weiter, damit alte Links,
 * Lesezeichen und das Login-Ziel weiter funktionieren. Quest-Belohnungen
 * werden hier weiter verarbeitet: Die Formulare posten auf diese Adresse, und
 * ein Redirect würde die Buchung sonst verlieren.
 */
require_once __DIR__ . '/includes/init.php';
require_login();

$user = current_user();

// ---- Quests: Belohnung abholen (POST → Redirect, damit Neuladen nicht doppelt bucht) ----
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'claim_quest') {
    // Abgelaufenes Token nicht als rohe JSON-Antwort ausliefern, sondern mit
    // lesbarer Meldung zurück zur Quest-Karte schicken.
    if (!csrf_valid()) {
        redirect('profile.php?qerr=csrf#quests');
    }
    $questKey = (string)($_POST['quest'] ?? '');
    $claim    = quest_claim((int)$user['id'], $questKey);
    if (($claim['ok'] ?? false) === true) {
        // Mit Anker, damit die Seite nach dem Neuladen bei den Quests bleibt.
        redirect('profile.php?qdone=' . urlencode($questKey) . '#quests');
    }
    // Auch der Fehlerfall antwortet mit einer Weiterleitung: sonst bleibt die
    // POST-Seite stehen bzw. man landet oben und sieht die Meldung nicht.
    redirect('profile.php?qerr=' . urlencode((string)($claim['code'] ?? 'failed')) . '#quests');
}

// Alle anderen Aufrufe (GET, alte Links, ?welcome=1) zum Profil leiten.
$query = (string)($_SERVER['QUERY_STRING'] ?? '');
redirect('profile.php' . ($query !== '' ? '?' . $query : ''));
