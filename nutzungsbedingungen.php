<?php
/**
 * Nutzungsbedingungen der Plattform.
 */
require_once __DIR__ . '/includes/init.php';

page_header(['title' => 'Nutzungsbedingungen – ' . APP_NAME]);
?>

<main>
<div class="container section legal-page">
    <div class="section-head">
        <h1>Nutzungsbedingungen</h1>
        <p class="sub">Regeln für die Nutzung von <?= e(APP_NAME) ?> · Stand: 10.12.2026</p>
    </div>
    <div class="card legal-card">
        <h2>1. Geltungsbereich</h2>
        <p>
            Diese Nutzungsbedingungen gelten für die Nutzung der Browser-Gaming-Plattform
            <?= e(APP_NAME) ?> unter <a href="https://duopen.de">duopen.de</a> sowie aller zugehörigen
            Funktionen (Spiele, Ranglisten, Freundschaften, 1v1-Partien, Profil). Mit der Registrierung
            erkennst du diese Bedingungen und die
            <a href="<?= url('datenschutz.php') ?>">Datenschutzerklärung</a> an. Für die Nutzung ohne
            Konto gelten sie entsprechend; die jeweils geltende Fassung ist auf dieser Seite abrufbar.
        </p>

        <h2>2. Mindestalter und Registrierung</h2>
        <ul>
            <li>Die Nutzung ist ausschließlich Personen ab <b>18 Jahren</b> gestattet.</li>
            <li>Bei der Registrierung musst du dein Geburtsdatum angeben und deine Volljährigkeit bestätigen. Falsche Angaben können zur sofortigen Sperrung und Löschung des Accounts führen.</li>
            <li>Du darfst nur einen Account betreiben. Das Erstellen von Zweitaccounts zur Umgehung von Sperren oder zur Manipulation von Ranglisten ist untersagt.</li>
            <li>Du bist verpflichtet, deine Zugangsdaten geheim zu halten. Für Aktivitäten unter deinem Account bist du verantwortlich, soweit du sie zu vertreten hast.</li>
        </ul>

        <h2>3. Kostenlose Nutzung</h2>
        <p>
            Die Nutzung der Plattform ist grundsätzlich kostenlos. Es besteht kein Anspruch auf eine
            bestimmte Verfügbarkeit, Funktionalität oder dauerhafte Speicherung von Spielständen.
            Punkte, XP, Level, Achievements und Platzierungen sind virtuelle Werte ohne Geldwert und
            können nicht ausgezahlt oder übertragen werden.
        </p>

        <h2>4. Faire Nutzung und Verbotene Handlungen</h2>
        <p>Untersagt sind insbesondere:</p>
        <ul>
            <li>Cheats, Bots, Makros, automatisierte Skripte oder die Ausnutzung von Fehlern (Bugs) im Spiel,</li>
            <li>Manipulation von Ergebnissen, Ranglisten oder Spielständen sowie Angriffe auf die Server,</li>
            <li>Belästigung, Beleidigung, Diskriminierung oder Bedrohung anderer Nutzer,</li>
            <li>das Hochladen oder Verbreiten von Schadsoftware, Spam oder rechtswidrigen Inhalten,</li>
            <li>das Ausspähen von Zugangsdaten anderer Nutzer oder unbefugtes Eindringen in Accounts,</li>
            <li>die kommerzielle Nutzung der Plattform ohne vorherige Zustimmung des Betreibers.</li>
        </ul>
        <p>
            Bei Verstößen können wir Inhalte entfernen, Accounts vorübergehend sperren oder dauerhaft
            löschen. Bei schweren Verstößen behalten wir uns rechtliche Schritte vor.
        </p>

        <h2>5. Spielinhalte und geistiges Eigentum</h2>
        <p>
            Alle Inhalte der Plattform – insbesondere Design, Texte, Grafiken, Spielcode und das
            NEXUS-Arcade-Logo – sind urheberrechtlich geschützt. Du erhältst ein einfaches,
            nicht übertragbares Recht, die Plattform zu privaten Zwecken zu nutzen. Eine
            Vervielfältigung, Verbreitung oder öffentliche Zugänglichmachung der Inhalte außerhalb
            der Plattform bedarf unserer vorherigen Zustimmung, soweit nicht gesetzlich erlaubt.
        </p>

        <h2>6. Änderungen, Wartung und Weiterentwicklung</h2>
        <p>
            Wir entwickeln die Plattform ständig weiter. Spiele, Regeln, Punktesysteme und
            Ranglisten können angepasst oder zurückgesetzt werden, wenn dies aus technischen oder
            inhaltlichen Gründen erforderlich ist. Wir bemühen uns, Änderungen rechtzeitig
            anzukündigen. Ein Anspruch auf die Beibehaltung eines bestimmten Spielstands oder
            Features besteht nicht.
        </p>

        <h2>7. Verfügbarkeit und Haftung</h2>
        <p>
            Wir stellen die Plattform mit größtmöglicher Sorgfalt bereit, garantieren jedoch keine
            ununterbrochene oder fehlerfreie Verfügbarkeit. Die Haftung für leicht fahrlässige
            Pflichtverletzungen ist – außer bei Verletzung von Leben, Körper oder Gesundheit sowie
            bei Ansprüchen nach dem Produkthaftungsgesetz – auf den typischerweise vorhersehbaren
            Schaden begrenzt. Vorsatz und grobe Fahrlässigkeit bleiben unberührt. Gesetzliche
            Verbraucherrechte werden durch diese Regelung nicht eingeschränkt.
        </p>
        <p>
            Für Datenverluste haften wir nur, soweit der Verlust bei ordnungsgemäßer Datensicherung
            durch uns vermeidbar gewesen wäre. Für Inhalte externer verlinkter Seiten übernehmen wir
            keine Verantwortung; verantwortlich ist der jeweilige Anbieter.
        </p>

        <h2>8. Datenschutz</h2>
        <p>
            Informationen zu Cookies, Geburtsdatum, Altersprüfung und der freiwilligen anonymen
            Nutzungsstatistik findest du in der
            <a href="<?= url('datenschutz.php') ?>">Datenschutzerklärung</a>. Die Statistik-Einwilligung
            ist freiwillig und kann jederzeit in den Einstellungen widerrufen werden.
        </p>

        <h2>9. Kündigung und Löschung des Accounts</h2>
        <p>
            Du kannst die Löschung deines Accounts jederzeit per E-Mail an
            <?= legal_contact_link() ?> oder über das <?= legal_contact_page_link() ?> verlangen
            oder sie selbst in den Einstellungen unter „Konto löschen“ auslösen.
            Diese Selbstlöschung wirkt <b>sofort und endgültig</b> – ohne Wartezeit und ohne Frist:
            Nach Bestätigung mit Passwort und dem Wort „LÖSCHEN“ wird der Account samt Punkten,
            Bestwerten, Erfolgen, Freundschaften, Partien und Statistiken unverzüglich gelöscht.
            Wir löschen den Account und die zugehörigen personenbezogenen Daten, soweit keine
            gesetzlichen Aufbewahrungspflichten entgegenstehen. Wir können Accounts bei Verstößen
            gegen diese Bedingungen sperren oder löschen.
        </p>

        <h2>10. Änderungen der Nutzungsbedingungen</h2>
        <p>
            Wir können diese Nutzungsbedingungen ändern, wenn sich die Plattform, rechtliche
            Rahmenbedingungen oder Sicherheitsanforderungen ändern. Die jeweils geltende Fassung
            veröffentlichen wir auf dieser Seite mit Datum; wesentliche Änderungen kündigen wir
            vorab per E-Mail an. Soweit eine Änderung deine Zustimmung erfordert, gilt die bisherige
            Fassung bis zu deiner Zustimmung weiter. Die weitere Nutzung allein gilt nicht als
            Zustimmung. Stimmt du einer Änderung nicht zu, kannst du dein Konto jederzeit löschen
            und die Nutzung beenden.
        </p>

        <h2>11. Schlussbestimmungen</h2>
        <p>
            Es gilt deutsches Recht. Zwingende Verbraucherschutzvorschriften deines gewöhnlichen
            Aufenthaltsorts bleiben unberührt. Sollte eine Bestimmung dieser Bedingungen unwirksam
            sein, bleibt die Wirksamkeit der übrigen Bestimmungen bestehen; an die Stelle der
            unwirksamen Regelung tritt die gesetzlich zulässige Regelung, die dem Zweck am nächsten
            kommt.
        </p>
        <p>
            Kontakt:<br>
            <?= legal_contact_block_html() ?>
        </p>
    </div>
</div>
</main>

<?php page_footer(); ?>
