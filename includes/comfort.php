<?php
/**
 * Komfort-Optionen: Ruhiger Modus / Hoher Kontrast.
 * =================================================
 * Gilt pro Konto für die ganze Seite (nicht pro Spiel) und ist kostenlos:
 * ohne Hintergrundbilder und mit stärkeren Kontrasten. Die Darstellung regelt
 * `html.calm-mode` in assets/css/style.css und assets/css/cosmetics.css.
 */

/** Ist die Kontospalte für den ruhigen Modus vorhanden? */
function comfort_calm_mode_ready(): bool
{
    return db_table_has_column('users', 'calm_mode');
}

/** Hat das Konto den ruhigen Modus aktiv? Gäste: aus. */
function comfort_calm_mode_enabled(?array $user = null): bool
{
    $user = $user ?? current_user();
    return is_array($user)
        && array_key_exists('calm_mode', $user)
        && $user['calm_mode'] !== null
        && (bool)$user['calm_mode'];
}
