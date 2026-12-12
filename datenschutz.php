<?php
/**
 * Datenschutzerklärung.
 * Bei Änderungen an Diensten, Hosting oder Datenverarbeitung hier anpassen.
 */
require_once __DIR__ . '/includes/init.php';

page_header(['title' => 'Datenschutz – ' . APP_NAME]);
?>

<main>
<div class="container section legal-page">
    <div class="section-head">
        <h1>Datenschutzerklärung</h1>
        <p class="sub">Informationen zur Verarbeitung personenbezogener Daten (DSGVO) · Stand: 12.12.2026</p>
    </div>
    <div class="card legal-card">
        <h2>1. Verantwortlicher</h2>
        <p>
            <?= legal_operator_html() ?><br>
            E-Mail: <?= legal_contact_link() ?><br>
            <?= legal_contact_page_link('Zum Kontaktformular') ?>
        </p>

        <h2>2. Geltungsbereich und Mindestalter</h2>
        <p>
            Diese Datenschutzerklärung gilt für die Nutzung von <?= e(APP_NAME) ?> unter
            <a href="https://duopen.de">duopen.de</a>. Die Plattform richtet sich ausschließlich an
            Personen ab <b>18 Jahren</b>. Bei der Registrierung wird das Geburtsdatum erhoben und die
            Volljährigkeit bestätigt. Besteht der begründete Verdacht, dass ein Account von einer Person
            unter 18 Jahren genutzt wird, wird der Account gesperrt und anschließend gelöscht.
        </p>

        <h2>3. Welche Daten wir verarbeiten</h2>
        <p>Wir verarbeiten nur die Daten, die für den Betrieb der Gaming-Plattform erforderlich sind:</p>
        <ul>
            <li><b>Account-Daten:</b> Benutzername, E-Mail-Adresse, Passwort-Hash (das Passwort selbst wird nie gespeichert), Avatar-Auswahl, Geburtsdatum, Zeitpunkt der Zustimmung zu Nutzungsbedingungen und Datenschutz sowie deine freiwillige Statistik-Einwilligung samt Zeitpunkt.</li>
            <li><b>Spieldaten:</b> Spielstände, Ergebnisse, Punkte, XP, Level, Achievements, Ranglisten und Spielverläufe (z. B. 1v1-Partien).</li>
            <li><b>Soziale Daten:</b> Freundschaften, Spieleinladungen und Partien mit anderen Nutzern.</li>
            <li><b>Technische Daten:</b> Zeitpunkt der letzten Aktivität (Online-Anzeige). Zur Abwehr von Login-Angriffen speichern wir fehlgeschlagene Login-Versuche mit IP-Adresse und Zeitpunkt für maximal 24 Stunden. Server- und Fehlerprotokolle können technisch bedingt IP-Adressen enthalten und werden nur zur Sicherheit und Fehleranalyse verarbeitet.</li>
            <li><b>Newsletter:</b> Wenn du dich in den Einstellungen freiwillig für den Newsletter entscheidest: E-Mail-Adresse, Status (angefragt, aktiv oder abgemeldet), Zeitpunkt der Anmeldung, der letzten Bestätigungsmail, der Bestätigung und der Abmeldung, Status und Zeitpunkte der Willkommensmail einschließlich Fehlversuchen sowie die IP-Adresse, von der die Anmeldung ausgelöst wurde, zum Nachweis deiner Einwilligung. Der Versand erfolgt über das Postfach <code>newsletter@duopen.de</code>. Der Bestätigungslink ist 30 Tage gültig. Nach der Bestätigung senden wir einmalig eine Willkommensmail.</li>
            <li><b>Kontaktanfragen:</b> Wenn du das Kontaktformular nutzt: Name, E-Mail-Adresse, gewähltes Thema, Betreff, Nachricht, Zeitpunkt der Anfrage und ein pseudonymer Hash deiner IP-Adresse zur Abwehr von Missbrauch. Die Angaben nutzen wir ausschließlich zur Bearbeitung deiner Anfrage. Der IP-Hash wird nach 30 Tagen geleert; erledigte Anfragen werden spätestens nach 6 Monaten, nicht erledigte Anfragen spätestens nach 12 Monaten nach Eingang gelöscht, sofern keine gesetzlichen Aufbewahrungspflichten bestehen. Bei Löschung deines Kontos werden verknüpfte Kontaktanfragen ebenfalls gelöscht.</li>
            <li><b>Interne Admin-Notizen:</b> Wenn ein Admin eine Sperre oder eine Tageslimit-Aktion mit einem kurzen internen Vermerk versieht (zum Beispiel „Support-Fall“), speichern wir diesen Text ausschließlich für Administratoren. Der Notiztext wird nach 180 Tagen durch einen täglichen Cron-Befehl geleert; die Admin-Seiten prüfen den Stand zusätzlich höchstens einmal pro Sitzung. Der zugehörige Protokolleintrag bleibt ohne Notiz als Nachweis erhalten.</li>
            <li><b>Lokale Browserdaten:</b> Für Gäste werden Spielstände, Bestwerte und Einstellungen im <code>localStorage</code> deines Browsers gespeichert. Diese Daten verbleiben auf deinem Gerät und werden nicht an uns übertragen.</li>
        </ul>

        <h2>4. Freiwillige Nutzungsstatistik</h2>
        <p>
            Wir möchten die Plattform verbessern und erfassen deshalb – <b>nur wenn du ausdrücklich
            einwilligst</b> – anonyme Nutzungsdaten. Die Einwilligung ist freiwillig, jederzeit in den Einstellungen
            widerrufbar und keine Voraussetzung für die Nutzung. Gäste werden <b>nie</b> getrackt.
        </p>
        <p><b>Erfasst werden ausschließlich:</b></p>
        <ul>
            <li>aufgerufener Seitenpfad (ohne Suchparameter) und Host der verweisenden Seite,</li>
            <li>grobe Region, abgeleitet aus Zeitzone und Browsersprache (kein GPS, keine genaue Ortsbestimmung),</li>
            <li>Geräteart, Browser, Betriebssystem und Bildschirmgröße,</li>
            <li>Zeitpunkt des Aufrufs sowie ein pseudonymer Hash deiner Sitzung zur groben Reichweitenmessung.</li>
        </ul>
        <p>
            <b>Nicht erfasst werden:</b> IP-Adressen, vollständige Referrer-URLs, Werbe-IDs, Standortdaten,
            Inhalte deiner Eingaben oder Spieldaten. Es findet kein Cross-Site-Tracking, keine Werbung,
            kein Profiling und keine Weitergabe an Dritte statt. Die Statistik ist nur für Administratoren
            sichtbar.
        </p>
        <p>
            Rohdaten werden nach <b>90 Tagen</b> automatisch gelöscht. Vorher werden sie zu anonymen
            Tageswerten (Datum, Seite, Region, Gerät, Browser, Bildschirmgröße, Anzahl) verdichtet.
            Diese Aggregate enthalten keine Personenbezüge mehr und können nicht mehr einem Nutzer
            zugeordnet werden. Beim Widerruf deiner Einwilligung löschen wir deine noch nicht
            aggregierten Rohdaten sofort.
        </p>

        <h2>5. Cookies und lokale Speicherung</h2>
        <p>Wir verwenden folgende technisch notwendige Cookies:</p>
        <ul>
            <li><code>nexus_sid</code> – Session-Cookie für die Anmeldung; wird beim Schließen des Browsers gelöscht.</li>
            <li><code>nexus_remember</code> – nur wenn du „Angemeldet bleiben“ wählst; speichert einen zufälligen Schlüssel für die automatische Anmeldung (Gültigkeit: 30 Tage, jederzeit durch Logout löschbar).</li>
        </ul>
        <p>
            Zusätzlich speichern wir im <code>localStorage</code> deines Browsers deine Cookie-Hinweis-Auswahl
            (<code>nexus_cookie_notice_v2</code>), Gast-Spielstände, Bestwerte, Spieleinstellungen und – falls
            du den Installationshinweis wegklickst – einen Zeitstempel. Diese Daten bleiben lokal und
            können jederzeit über die Browsereinstellungen gelöscht werden.
        </p>
        <p>
            Für technisch notwendige Cookies ist nach § 25 Abs. 2 TDDDG keine Einwilligung erforderlich.
            Die freiwillige Nutzungsstatistik setzt keine Cookies und wird ausschließlich über die von dir
            erteilte Einwilligung gesteuert.
        </p>

        <h2>6. Rechtsgrundlagen</h2>
        <ul>
            <li><b>Art. 6 Abs. 1 lit. b DSGVO:</b> Account, Spielbetrieb, Spielstände, Punkte, Freundschaften, 1v1-Partien sowie Kontaktanfragen zu deinem Konto – erforderlich für die von dir genutzte Plattform.</li>
            <li><b>Art. 6 Abs. 1 lit. f DSGVO:</b> Login-Schutz, Fehlerprotokolle, Missbrauchsprävention und die Bearbeitung allgemeiner Kontaktanfragen – berechtigtes Interesse an einem sicheren Betrieb und an der Beantwortung von Anfragen.</li>
            <li><b>Art. 6 Abs. 1 lit. a DSGVO:</b> anonyme Nutzungsstatistik und Newsletter – ausschließlich auf Grundlage deiner ausdrücklichen Einwilligung. Diese kannst du jederzeit mit Wirkung für die Zukunft widerrufen.</li>
            <li><b>Art. 6 Abs. 1 lit. c DSGVO:</b> Aufbewahrung, soweit gesetzliche Pflichten bestehen.</li>
        </ul>
        <p>
            Eine erteilte Einwilligung kannst du jederzeit mit Wirkung für die Zukunft widerrufen
            (Einstellungen → „Newsletter“ bzw. „Daten &amp; Privatsphäre“). Die Rechtmäßigkeit der bis zum
            Widerruf erfolgten Verarbeitung bleibt davon unberührt.
        </p>

        <h2>7. Hosting</h2>
        <p>
            Die Plattform läuft bei einem externen Hosting-Anbieter:<br>
            Zap Hosting GmbH, Hafenweg 8, 48155 Münster.<br>
            Mit dem Anbieter besteht ein Vertragsverarbeitungsvertrag nach Art. 28 DSGVO. Der Anbieter
            verarbeitet die Daten ausschließlich zur Bereitstellung der Server-Infrastruktur.
        </p>

        <h2>8. Schriften</h2>
        <p>
            Die Schriften <strong>Inter</strong> und <strong>Manrope</strong> werden mit dieser Website
            ausgeliefert und direkt vom eigenen Server geladen. Beim Aufruf der Seite wird keine
            Verbindung zu Google Fonts oder einem anderen Schriftarten-Dienst hergestellt und es werden
            keine IP-Adressen an Dritte übermittelt. Beide Schriften stehen unter der
            SIL Open Font License.
        </p>

        <h2>9. Empfänger und Drittlandübermittlung</h2>
        <p>
            Wir geben personenbezogene Daten nicht zu Werbezwecken weiter. Empfänger sind ausschließlich
            der Hosting-Anbieter (Auftragsverarbeiter). Der Newsletter wird über das bei unserem Hosting-Anbieter eingerichtete Postfach
            <code>newsletter@duopen.de</code> versendet; eine Weitergabe an Werbenetzwerke findet nicht statt.
            Eine darüber hinausgehende Übermittlung erfolgt nur, wenn wir gesetzlich dazu
            verpflichtet sind oder du ausdrücklich eingewilligt hast.
        </p>

        <h2>10. Speicherdauer</h2>
        <ul>
            <li><b>Account- und Spieldaten:</b> solange dein Account besteht. Bei Löschung des Accounts werden die zugehörigen Daten entfernt.</li>
            <li><b>Geburtsdatum und Einwilligungszeitpunkte:</b> solange der Account besteht, um die Altersfreigabe und die Einwilligung nachweisen zu können.</li>
            <li><b>Newsletter:</b> E-Mail-Adresse und Einwilligungs-IP werden bis zur Abmeldung gespeichert. Bei einer Abmeldung werden beide gelöscht; Status und Abmeldezeitpunkt bleiben bis zur Löschung des Kontos, damit kein weiterer Versand erfolgt. Nicht bestätigte Anmeldungen werden nach 30 Tagen spätestens bei der nächsten Newsletter-Anmeldung oder beim nächsten Admin-Versand gelöscht. Mit der Löschung des Kontos wird auch der Newsletter-Datensatz entfernt.</li>
            <li><b>Kontaktanfragen:</b> bis zur Erledigung, höchstens 12 Monate nach Eingang. Erledigte Anfragen werden spätestens nach 6 Monaten gelöscht; der IP-Hash wird nach 30 Tagen geleert. Bei Löschung deines Kontos werden verknüpfte Anfragen sofort gelöscht.</li>
            <li><b>Statistik-Rohdaten:</b> maximal 90 Tage; danach anonyme Tages-Aggregate ohne Personenbezug.</li>
            <li><b>Login-Sperrversuche:</b> maximal 24 Stunden.</li>
            <li><b>Session-Cookie:</b> bis zum Schließen des Browsers. <b>Remember-Me-Cookie:</b> 30 Tage.</li>
            <li><b>Lokale Browserdaten:</b> bis du sie in deinem Browser löschst.</li>
        </ul>
        <p>
            Du kannst deinen Account jederzeit selbst in den Einstellungen unter
            „Konto löschen“ <b>sofort und endgültig</b> löschen – ohne Wartezeit und ohne Frist.
            Dafür genügen dein aktuelles Passwort und die Bestätigung mit dem Wort „LÖSCHEN“.
            Mit dem Account werden Punkte, Bestwerte, Erfolge, Freundschaften, Partien,
            Ranglisten-Einträge und Statistiken unverzüglich entfernt.
        </p>

        <h2>11. Deine Rechte</h2>
        <p>Du hast jederzeit das Recht auf:</p>
        <ul>
            <li>Auskunft (Art. 15 DSGVO)</li>
            <li>Berichtigung (Art. 16 DSGVO)</li>
            <li>Löschung (Art. 17 DSGVO)</li>
            <li>Einschränkung der Verarbeitung (Art. 18 DSGVO)</li>
            <li>Datenübertragbarkeit (Art. 20 DSGVO)</li>
            <li>Widerspruch gegen Verarbeitungen auf Grundlage berechtigter Interessen (Art. 21 DSGVO)</li>
            <li>Widerruf einer Einwilligung mit Wirkung für die Zukunft (Art. 7 Abs. 3 DSGVO)</li>
            <li>Beschwerde bei einer Aufsichtsbehörde (Art. 77 DSGVO)</li>
        </ul>
        <p>
            Für die Löschung kannst du direkt die Funktion in den Einstellungen nutzen (siehe Abschnitt 10).
            Wende dich für Auskunft, Berichtigung oder Löschung ansonsten einfach per E-Mail an
            <?= legal_contact_link() ?> oder nutze das <?= legal_contact_page_link() ?>.
            Zuständige Aufsichtsbehörde ist das Bayerische Landesamt für Datenschutzaufsicht
            (BayLDA), Promenade 18, 91522 Ansbach.
        </p>

        <h2>12. Keine automatisierte Entscheidungsfindung</h2>
        <p>
            Es findet keine automatisierte Entscheidungsfindung einschließlich Profiling im Sinne des
            Art. 22 DSGVO statt. Punkte, Level und Ranglisten dienen ausschließlich der Spielanreicherung.
        </p>

        <h2>13. Änderungen dieser Erklärung</h2>
        <p>
            Wir passen diese Datenschutzerklärung an, wenn sich die Datenverarbeitung oder die
            rechtlichen Rahmenbedingungen ändern. Es gilt die jeweils auf dieser Seite veröffentlichte
            Fassung. Bei wesentlichen Änderungen informieren wir dich vorab per E-Mail oder auf dieser Seite.
        </p>
    </div>
</div>
</main>

<?php page_footer(); ?>
