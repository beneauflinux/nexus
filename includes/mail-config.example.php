<?php
/**
 * Vorlage für die Mailkonfiguration
 * ============================================================================
 * Diese Datei nach  includes/mail-config.php  kopieren und das Postfach-
 * Passwort eintragen. includes/mail-config.php wird von Git ignoriert und
 * gehört nicht ins Repository.
 *
 *   cp includes/mail-config.example.php includes/mail-config.php
 *
 * Getestet mit Plesk: Port 465 mit SSL/TLS, IMAP läuft getrennt auf 993.
 * ============================================================================
 */

declare(strict_types=1);

return [
    'host'       => 'mail.duopen.de',
    'port'       => 465,
    'encryption' => 'ssl',            // 465 = SSL/TLS; 587 wäre 'tls' (STARTTLS)
    'username'   => 'noreply@duopen.de',
    'password'   => 'HIER_DAS_POSTFACH_PASSWORT',
    'from'       => 'noreply@duopen.de',
    'from_name'  => 'NEXUS Arcade',

    // Eigenes Postfach für den Newsletter. Fehlt dieser Block, wird bewusst
    // kein Newsletter versendet (kein versehentlicher Versand über noreply).
    'newsletter' => [
        'host'       => 'mail.duopen.de',
        'port'       => 465,
        'encryption' => 'ssl',
        'username'   => 'newsletter@duopen.de',
        'password'   => 'HIER_DAS_NEWSLETTER_PASSWORT',
        'from'       => 'newsletter@duopen.de',
        'from_name'  => 'NEXUS Arcade Newsletter',
    ],
];
