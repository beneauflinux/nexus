<?php
/**
 * Zentrale Betreiber- und Kontaktdaten.
 * Wird von Impressum, Nutzungsbedingungen, Datenschutz und den
 * Einwilligungstexten verwendet – Änderungen wirken überall.
 */

const LEGAL_NAME    = 'Arthur Ismaik';
const LEGAL_STREET  = 'Gera Str. 5';
const LEGAL_CITY    = '80993 München';
const LEGAL_COUNTRY = 'Deutschland';
const LEGAL_EMAIL   = 'info@duopen.de';

/** Name und Anschrift als HTML-Zeilen. */
function legal_operator_html(): string
{
    return e(LEGAL_NAME) . '<br>'
        . e(LEGAL_STREET) . '<br>'
        . e(LEGAL_CITY) . '<br>'
        . e(LEGAL_COUNTRY);
}

/** E-Mail-Adresse als mailto-Link. */
function legal_contact_link(): string
{
    return '<a href="mailto:' . e(LEGAL_EMAIL) . '">' . e(LEGAL_EMAIL) . '</a>';
}

/** URL des öffentlichen Kontaktformulars. */
function contact_page_url(): string
{
    return url('kontakt.php');
}

/** Link zum Kontaktformular für die Rechtstexte. */
function legal_contact_page_link(string $label = 'Kontaktformular'): string
{
    return '<a href="' . e(contact_page_url()) . '">' . e($label) . '</a>';
}

/** Name, Anschrift und E-Mail als Block für die AGB. */
function legal_contact_block_html(): string
{
    return legal_operator_html() . '<br>' . legal_contact_link()
        . '<br>' . legal_contact_page_link('Zum Kontaktformular');
}

/** Einwilligungstext für Registrierung und Bestandsnutzer-Popup. */
function legal_consent_label_html(): string
{
    return 'Ich akzeptiere die <a href="' . url('nutzungsbedingungen.php')
        . '" target="_blank" rel="noopener">Nutzungsbedingungen</a> und die <a href="'
        . url('datenschutz.php') . '" target="_blank" rel="noopener">Datenschutzerklärung</a>.';
}
