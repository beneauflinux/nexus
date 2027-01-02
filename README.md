# NEXUS Arcade

NEXUS Arcade ist eine Browsergaming-Plattform mit achtzehn Spielen, täglicher Challenge, Erfolgen, Ranglisten und Freundesystem. Sie läuft auf normalem PHP-Webhosting mit MySQL/MariaDB – ohne Composer, Node.js oder Build-Schritt.

## Funktionen

- **Achtzehn Spiele:** Sudoku, Tic-Tac-Toe (Bot und 1v1), Memory, 2048, Schach (Stockfish-Bot, Bot-Elo, Zeitkontrollen, 1v1 und Elo), Blockfill, Labyrinth malen, Block Blast, Flattervogel, Snake, Wörtle, Vier gewinnt, Reversi (Bot und 1v1), Stack Tower, Kronendoku, Gleiswerk, Minesweeper und Pong. Die Spiele-Bibliothek (`games.php`) sortiert nach Beliebteste oder Kategorie; angemeldete Konten sehen zusätzlich **Meine Spiele**: Das Lieblingsspiel aus dem ausgerüsteten Pin steht oben und trägt das Abzeichen „Lieblingsspiel“, danach folgen die Spiele nach eigenen Runden. Selten gespielte Spiele (weniger als zwei eigene Runden) sind ausgeblendet; das angeheftete Lieblingsspiel bleibt sichtbar, und die Kategorie-Zähler zeigen nur die sichtbaren Spiele.
- **Tägliche Challenge:** ein Versuch pro Tag und Spiel, serverseitiger Seed, drei feste Level bei Blockfill, drei Rätsel bei Kronendoku und Gleiswerk, automatische Wertung nach dem letzten Level, schnellste Serverzeit gewinnt, Tages- und Serienbonus sowie Tagesrangliste. Pong (festes Match bis 7 Punkte) und Vier gewinnt werten nach Ergebnis und schnellster Siegzeit. Ist eine bestehende Serie aus dem Vortag heute noch nicht durch eine abgeschlossene Tages-Challenge gesichert, warnt ein Hinweis unter der Navigation mit Restzeit, auf Spielseiten nur ein kompakter Pill in der festen Navigation. Beide führen zur Tages-Challenge oder zum Fortsetzen eines laufenden Versuchs und verschwinden nach dem Abschluss oder um Mitternacht. Nach einem verpassten Tag zählt die Serie als 0; die längste Serie bleibt erhalten. Ein kompakter Saison-Streifen zeigt die laufende Saison-Look-Sammlung mit Tages-Serie und Aktionen oder außerhalb der Saison die nächste Saison mit Startdatum und führt zu den Saison-Sets im Shop.
- **Erfolge:** 137 Achievements inklusive Daily-, Schach-, Boss-, Minispiel- und Vitrine-Erfolgen, XP-Belohnungen und Freischalt-Hinweisen. Gesperrte Erfolge zeigen ihren Fortschritt („7 von 10 Siegen“) und markieren Ziele ab 75 % als „Fast geschafft“. Pong hat neun eigene Erfolge: erste Runde, erster Sieg, 10 Siege, 50 Siege, Schwer-Sieg, Siege auf allen drei Stufen, lange Rallye, Boss-Sieg (20 Punkte ohne Gegentor) und Boss-Meister (100 Punkte mit höchstens 10 Gegentoren). Pong läuft wie Flattervogel und Stack Tower endlos: Der Spieler beendet die Runde selbst, nach 60 Sekunden Pause automatisch oder beim Verlassen der Seite. Die Steuerung (Tastatur, Mausrad oder Mausbewegung) wählt man im Einstellungsmenü. Flattervogel und Stack Tower laufen im Boss-Modus endlos: 20 Röhren/Blöcke bezwingen den Boss, 100 bringen den Meister-Erfolg. Der Minesweeper-Boss ist dagegen eine schwere Einzelrunde: 30×16 Felder mit 99 Minen, Sieg beim Räumen, Bestzeit zählt; unter 10 Minuten gibt es den Meister-Erfolg. Jeder Boss-Sieg schaltet eine eigene Kosmetik frei; jeder Meister-Erfolg zusätzlich einen Spiel-Look (z. B. 100 Blöcke im Stack-Tower-Boss). Wer alle vier klassischen Boss-Ziele schafft (Sudoku sowie 100 Röhren/Blöcke/Futter), erhält zusätzlich den Titel „Boss-Bezwinger“. Stack Tower hat einen fünften Modus **„Experte“** zwischen Schwer und Boss: Er wird ab 500 Blöcken auf Schwer freigeschaltet und hat als einzige Stufe ein Blocklimit von 10.000 statt 1.000. Neun weitere Stack-Erfolge decken 50 und 100 Blöcke, zehn Siege, zehn Siege auf Schwer, zehn Wachstumsrunden, Serien mit 12 und 15 perfekten Treffern sowie 100 und 1.000 Blöcke auf Experte ab; vier davon schalten zusätzliche Looks frei. Drei Vitrine-Erfolge belohnen das Einrichten der Trophäen-Vitrine: „Erste Trophäe“ (1 Platz), „Zweite Trophäe“ (2 Plätze) und „Volle Vitrine“ (3 Plätze); die drei Erfolge vergeben Punkte und XP.
- **Quests:** ein festes tägliches Login-Geschenk ohne Serie plus drei rotierende Tagesziele aus zehn; wöchentlich vier rotierende Ziele aus zwölf. Minesweeper hat zwei Tages- und zwei Wochenquests, ist aber nicht Teil der Täglichen Challenge. Fortschritt aus den gespielten Runden, Punkte- und XP-Belohnung zum Abholen im Profil.
- **Fortschritt:** Punkte, XP, Level, globale, spielbezogene, 7-Tage- und Freundes-Ranglisten sowie persönliche Bestwerte. Die 7-Tage-Rangliste zählt nur Punkte der letzten Woche, damit neue Spieler schneller oben mitspielen.
- **Shop & Premium:** Punkte-Shop für Kosmetik, Tipp-Marken und Premium-Spiele. Tipp-Marken gelten für Sudoku und Minesweeper gemeinsam: Jede Runde hat 3 kostenlose Hinweise, danach verbraucht jeder weitere Hinweis eine Marke. Bezahlte Hinweise kennzeichnen die Runde als Tipp-Hilfe und schließen sie von Bestzeit, Rangliste, Profil und Spieleübersicht aus. Themen-Sets bündeln passende Kosmetik zu einem günstigeren Preis; bereits gekaufte Teile werden beim Vervollständigen angerechnet. Der Tab **Spiel-Looks** bietet für jedes der 18 Spiele 4–12 kaufbare Looks (Farbvarianten und in sechs Spielen Effekte), ein bis vier Sets und für jeden Slot mindestens einen verdienten Look; verdiente Looks gibt es nur über Boss-Erfolge, Saison-Aktionen oder eine Tages-Serie. Sechs Spiele (Pong, Snake, 2048, Stack Tower, Block Blast, Blockfill) haben zusätzlich einen Slot **Effekt** mit je zwei kaufbaren Effekten und einem verdienten Effekt; Effekte sind rein sichtbar und stehen im Looks-Tab im eigenen Abschnitt „Effekte“ zwischen „Einzelne Looks“ und „Verdient“. Die Übersicht beginnt mit drei Saison-Karten (Winter, Halloween, Sommer) samt Zeitraum, Status, Look-Liste und Fortschritt; Saison-Looks werden über eine 7-Tage-Tages-Serie oder alle Saison-Aktionen verdient und bleiben dauerhaft. Für alle 18 Spiele gibt es im Looks-Tab eine Anprobe mit Canvas- oder Szenenvorschau, Status und Prüfwerte-Liste; sie warnt mit „Kontrast gering“, wenn eine Regel der Kombination nicht erfüllt ist. Effekte bleiben außen vor. Flattervogel schaltet ab Level 5 für 1.000 Punkte frei; ausgegebene Punkte senken nur das Shop-Guthaben, nicht Level oder Rang.
- **Community:** Spielersuche, Freundschaftsanfragen, Profile und Einladungen zu 1v1-Partien. Das Profil zeigt die Spielzeit aus abgeschlossenen Server-Runden, die Zeit pro Runde und die durchschnittlichen Punkte pro Minute sowie die Spiele mit der meisten Zeit.
- **Konto & Profil:** Profil mit Kosmetik-Editor für gekaufte Rahmen, Themes, Banner, Titel, Namenseffekte und Lieblingsspiel-Pin. Auf dem eigenen Profil stehen die vier Dashboard-Karten Tages-Challenge, Quests, Lieblingsspiele und Freunde in selbst gewählter Reihenfolge („Karten anordnen“). Die eigene Erfolgsseite (`achievements.php`) bündelt alle Erfolge mit Filtern, Fortschritt, seltensten Erfolgen und Vergleich mit Freunden; das Profil zeigt dazu nur eine kompakte Karte. Die öffentliche Trophäen-Vitrine im Profilkopf kauft man im Shop (250 Punkte ab Level 6, Platz 1 inklusive); Platz 2 ab Level 12 und Platz 3 ab Level 20 kommen einzeln dazu. Im Editor tippt man auf einen Platz und wählt aus der Erfolgsliste; Plätze bleiben fest, gelöschte Plätze rücken nicht nach. Die Erfolgskarten zeigen die Erfolgs-Icons als eigene Strichsymbole. Fremde Profile zeigen die ausgerüstete Kosmetik und das Inventar; unter „⚙️ Einstellungen“ legt jeder getrennt fest, ob Inventar und Vitrine **alle** Besucher (auch Gäste) oder **nur Freunde** sehen. Benutzername, E-Mail, Passwort, Darstellung, Newsletter und Privatsphäre liegen ebenfalls dort. E-Mail-Adresse nur mit aktuellem Passwort änderbar; ein bestehendes Newsletter-Abo wird dabei beendet und die alte Adresse aus Abo- und Kampagnendaten entfernt.
- **Passwort-Reset:** Link per E-Mail, 60 Minuten gültig, einmal verwendbar; in der Datenbank steht nur der Token-Hash.
- **Newsletter:** Double-Opt-in in den Einstellungen, dauerhaft eingereihte Willkommensmail mit Retry, Abbestelllink in jeder Mail, asynchroner Batch-Versand über einen Plesk-Cron-Worker.
- **Administration:** Nutzerverwaltung mit Kosmetik-Inventar (Artikel hinzufügen/entfernen, protokolliert), Newsletter, Nutzungsanalyse, Shop-Einstellungen (inklusive Spiel-Looks pro Spiel), Spiele-Einstellungen mit der Wörtle-Wortliste und System-Check (`check.php`, im Admin unter `/admin/check.php`).
- **PWA:** Manifest und Service Worker für die Installation auf Android und iOS.
- **Datenschutz:** optionale, widerrufbare Nutzungsanalyse nur mit Einwilligung.

## Technik

| Bereich | Verwendung |
|---|---|
| Backend | PHP 8.0+ (empfohlen: PHP 8.2/8.3), PDO |
| Datenbank | MySQL 5.7+ / MariaDB 10.3+ |
| Frontend | HTML5, CSS3, Vanilla JavaScript |
| Webserver | Apache 2.4 mit `.htaccess` oder Nginx |
| Abhängigkeiten | keine (kein Composer, kein npm) |

## Installation

### Voraussetzungen

- PHP 8.0 oder neuer mit den Erweiterungen `pdo_mysql`, `mbstring`, `json`, `session`, `filter` und `hash`
- MySQL 5.7+ oder MariaDB 10.3+
- HTTPS (für sichere Cookies und die PWA-Installation)
- Schreibrechte auf `storage/logs/` und `storage/uploads/`

### 1. Repository klonen

```bash
git clone https://github.com/beneauflinux/nexus.git
cd nexus
```

### 2. Konfiguration anlegen

```bash
cp includes/config.example.php includes/config.php
```

Danach `includes/config.php` bearbeiten:

- `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` auf die eigene Datenbank setzen
- `APP_URL` im Live-Betrieb auf die vollständige HTTPS-Adresse setzen (leer = automatische Erkennung)
- `APP_DEBUG` auf `false` und `APP_ENV` auf `production` lassen

`includes/config.php` wird von Git ignoriert und darf niemals eingecheckt werden.

Für Passwort-Reset und Newsletter zusätzlich die Mailvorlage kopieren und den SMTP-Zugang eintragen:

```bash
cp includes/mail-config.example.php includes/mail-config.php
```

In `includes/mail-config.php` stehen die obersten Werte für Systemmails (Passwort-Reset, `noreply@…`) und der Block `'newsletter'` für das eigene Postfach. Das Passwort aus Plesk wird **nur dort** eingetragen, nie im Git-Repo. Details unter [Newsletter](#newsletter).

Auch `includes/mail-config.php` ist in `.gitignore` und wird beim Deploy nicht angefasst.

### 3. Datenbank importieren

```bash
mysql -u BENUTZER -p -e "CREATE DATABASE nexus CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u BENUTZER -p nexus < database/database.sql
```

> **Wichtig:** `database/database.sql` löscht vorhandene Tabellen und legt die komplette Struktur samt Seed-Daten neu an. Nur für eine frische Datenbank verwenden – niemals ungeprüft über eine Live-Installation importieren.

Nach dem Import einmal den Migrationsstand registrieren, damit später nur echte Neuerungen nachlaufen:

```bash
php scripts/migrate.php --baseline
```

Für bestehende Installationen siehe [Update](#update-einer-bestehenden-installation).

### 4. Schreibrechte setzen

```bash
chmod 775 storage/logs storage/uploads
chmod 640 includes/config.php
```

Unter Windows sind diese Schritte in der Regel nicht nötig.

### 5. Webserver einrichten

**Apache:** Das Projektverzeichnis ist das `DocumentRoot`. `AllowOverride All` muss aktiv sein, damit die `.htaccess`-Regeln greifen.

**Nginx:** Die geschützten Verzeichnisse und Dateitypen zusätzlich sperren:

```nginx
location ~ ^/(includes|storage|database)/ { deny all; }
location ~* \.(sql|log|ini|md)$ { deny all; }
```

Die `.htaccess` blockiert den direkten Zugriff auf `includes/`, `storage/` und `database/`. Bei Nginx muss das oben entsprechend nachgebaut werden.

### 6. Installation prüfen

`https://deine-domain.tld/check.php` aufrufen. Die Seite prüft Datenbankverbindung, Tabellen, PHP-Erweiterungen, Schreibrechte, HTTPS und ausstehende Migrationen. Angemeldete Admins erreichen denselben Check mit Admin-Navigation unter `/admin/check.php`.

Solange noch kein Admin existiert, ist `check.php` erreichbar. Danach sehen sie nur noch Admins.

### 7. Erstes Konto zum Admin machen

Zuerst normal registrieren, dann in der Datenbank ausführen:

```sql
UPDATE users SET role = 'admin' WHERE username = 'DEIN_BENUTZERNAME';
```

Danach ist der Admin-Bereich unter `/admin/` erreichbar. Der System-Check ist dort unter `/admin/check.php` verlinkt; die Datei `check.php` bleibt dafür auf dem Server.

## Lokale Entwicklung

```bash
php -S 127.0.0.1:8080 -t .
```

Danach `http://127.0.0.1:8080` öffnen. Falls `pdo_mysql` unter Windows nicht standardmäßig geladen ist:

```bash
php -d extension=pdo_mysql -S 127.0.0.1:8080 -t .
```

Der PHP-Entwicklungsserver ignoriert `.htaccess` und ist nicht für den Produktivbetrieb gedacht.

### Lokale Datenbank (portables MariaDB)

Für eine Wegwerf-Datenbank ohne Installation und ohne Dienst: MariaDB als ZIP nach `C:\dev\mariadb` entpacken (oder `MARIADB_HOME` auf das Verzeichnis setzen), dann genügt

```bash
php scripts/dev-db.php init     # Datenverzeichnis, Datenbank, Benutzer, database.sql
php scripts/dev-db.php start    # starten (127.0.0.1:<Port aus DB_HOST>)
php scripts/dev-db.php status   # läuft sie?
php scripts/dev-db.php stop     # herunterfahren
php scripts/dev-db.php reset    # Datenverzeichnis löschen und neu aufsetzen
```

Die Binaries liegen außerhalb des Repos, die Daten unter `storage/devdb/` (steht in `.gitignore` und kann jederzeit gelöscht werden). Datenbankname, Benutzer und Passwort werden aus `includes/config.php` übernommen; an der Anwendung ist dafür nichts zu ändern.

### Antwortzeiten messen

Wenn sich die Seite träge anfühlt, misst `scripts/bench.php` TTFB und Gesamtzeit der wichtigsten Seiten und stellt sie einer statischen Datei gegenüber – lokal oder live:

```bash
php scripts/bench.php http://127.0.0.1:8080 --runs=3
php scripts/bench.php https://deine-domain.tld --runs=5
```

Bleibt auch die CSS-Datei langsam, bremst Server oder Leitung; ist nur PHP langsam, liegt es an der Anwendung oder der Datenbank. Die Messung läuft ohne Cache und ohne Kompression, damit die Werte vergleichbar sind.

Findet PHP unter Windows kein CA-Bündel (`curl.cainfo`/`openssl.cafile`), bricht die Messung gegen HTTPS mit „unable to get local issuer certificate" ab. Dann entweder in der `php.ini` auf ein `cacert.pem` zeigen oder mit `--insecure` nur messen (die Zeiten sind davon unberührt, die Zertifikatsprüfung ist dann aus).

Für eine belastbare Quote über längere Zeit schreibt `scripts/bench-watch.php` jede Anfrage sofort in eine CSV (Startseite mit Datenbank, `login.php` ohne Datenbank, CSS als statische Referenz) und legt eine Zusammenfassung daneben. Die Dateien liegen unter `storage/bench/` und sind nicht in git:

```bash
php scripts/bench-watch.php https://deine-domain.tld --seconds=3600
php scripts/bench-watch.php https://deine-domain.tld --analyze=storage/bench/watch-….csv
```

Ob parallele Anfragen sich blockieren, klärt `scripts/session-test.php`: gleiche Session, getrennte Sessions und eine statische Datei, jeweils gleichzeitig. Treppen nur beim gleichen Cookie bedeuten Session-Lock, Treppen in beiden Fällen einen zu kleinen PHP-FPM-Pool, einzelne lange Anfragen einen hängenden Worker.

```bash
php scripts/session-test.php https://deine-domain.tld --seconds=120
```

### Workflow-Dateien prüfen

Die GitHub-Workflows liegen in `.github/workflows/`. Ein eigener Workflow **Workflow-Lint** prüft sie bei Änderungen mit actionlint – unabhängig von `ci.yml`, damit auch eine defekte CI-Datei auffällt. Für die Prüfung vor dem Push einmalig den mitgelieferten Hook aktivieren:

```bash
git config core.hooksPath .githooks
```

Der Hook liest die Pre-Push-Refs und prüft die Workflow-Dateien der tatsächlich gepushten Commits, nicht nur den Arbeitsbaum. Fehlt actionlint lokal, lädt `scripts/check-workflows.php` einmalig die in `.github/actionlint.env` gepinnte Version samt SHA-256-Prüfung nach `.git/nexus-tools/` und prüft damit identisch zu CI. Ohne Netz oder mit `--no-download` wird nichts nachgeladen; ist dann kein actionlint vorhanden, läuft eine konservative YAML-Vorprüfung, die unquotierte Doppelpunkte in `name`-Werten erkennt. Manuell prüft `php scripts/check-workflows.php` den Arbeitsbaum:

```bash
php scripts/check-workflows.php
```

Actionlint gibt es als Binary unter <https://github.com/rhysd/actionlint/releases>. Version und Prüfsummen stehen zentral in `.github/actionlint.env`; CI und der lokale Checker lesen sie von dort. Die Prüfkette selbst testet `php scripts/check-workflows-selftest.php` mit Fixtures und einem simulierten Pre-Push-Lauf – derselbe Test läuft im Lint-Workflow.

## Deployment per Plesk Git (ohne SSH)

Statt Dateien per SFTP hochzuladen, kann Plesk den Stand direkt aus dem GitHub-Repo holen und in den Docroot legen. Voraussetzung: die Erweiterung **Git** ist in deinem Plesk vorhanden.

1. **Plesk → Websites & Domains → Git → Add Repository** („Remote Git hosting").
2. **Repository URL**
   - öffentliches Repo: `https://github.com/beneauflinux/nexus.git`
   - privates Repo: `git@github.com:beneauflinux/nexus.git` – Plesk zeigt dann einen **SSH public key**, der in GitHub unter *Repo → Settings → Deploy keys* eingetragen wird („Allow write access" ist nicht nötig).
3. **Repository name:** `nexus` – kurz, ohne `.git`. Plesk klont nach `/var/www/vhosts/<domain>/git/nexus` und kopiert von dort in den Docroot; im Webverzeichnis liegt also **kein `.git/`**.
4. **Deployment settings**
   - Branch: `main`
   - Deployment mode: `Manual` – nach jedem Push im Git-Kärtchen erst **Update**, dann **Deploy now**. `Automatic` würde jeden Push sofort live stellen.
   - Deployment path: `httpdocs` (Repo-Wurzel = App-Wurzel)
   - Additional deployment actions: `php scripts/post-deploy.php https://deine-domain.tld`, bei Bedarf mit vollem PHP-Pfad, z. B. `/opt/plesk/php/8.3/bin/php scripts/post-deploy.php https://deine-domain.tld`. Das Feld erwartet Shell-Befehle, eine Zeile pro Befehl (nicht „PHP Scripts/migrate.php"). Das Skript spielt erst die Migrationen ein und klopft dann echte Seiten ab (Startseite, Login, Dashboard-Weiterleitung, `check.php`, CSS, Manifest); bei einem Problem endet es mit Fehlercode und der Deploy gilt als fehlgeschlagen. Mit `--skip-migrate` prüft es nur.
5. **Ablauf pro Update**

```bash
git add -A && git commit -m "…" && git push
```

Danach in Plesk *Update* → *Deploy now*. `includes/config.php` und `includes/mail-config.php` sind nicht im Repo und werden beim Deploy nicht angefasst; `storage/logs/` und `storage/uploads/` bleiben ebenfalls liegen.

Wichtig: Auf dem Server ist `APP_URL` oft leer (Live-Betrieb direkt auf der Maschine), deshalb in der Deploy-Aktion **immer die Domain mitgeben**. Ohne URL bricht `post-deploy.php` mit Exit 2 ab und der Deploy gilt als fehlgeschlagen – genau so soll es sein.

Die Migrations-Aktion läuft bei jedem Deploy mit und meldet „Nichts zu tun", solange nichts aussteht. Beim allerersten Einsatz vorher **ein Datenbank-Backup ziehen** (siehe nächster Abschnitt) und `php scripts/migrate.php --dry-run` laufen lassen: Sind dort Dateien offen, die schon von Hand eingespielt wurden, erst die Baseline setzen – sonst bricht der Deploy an einem doppelten `ADD COLUMN` ab. Nach jedem Deploy einmal `check.php` aufrufen – oder die Deploy-Aktion gleich `php scripts/post-deploy.php <URL>` übernehmen lassen, das Migrationen, Datenbank und Seiten in einem Lauf prüft und den letzten Stand in `storage/logs/deploy-status.json` festhält. Das Admin-Panel zeigt ihn unter „Live-Abgleich“ mit Zeitpunkt, Version, offenen Migrationen und Fehlern – damit fällt auf, wenn live ein anderer Stand oder eine ungeprüfte Änderung läuft.

### Regelmäßige Prüfung als Plesk-Aufgabe

Datenqualität lässt sich ohne SSH wiederkehrend prüfen: *Websites & Domains → Geplante Aufgaben → Aufgabe hinzufügen*, Befehl z. B.

```bash
/opt/plesk/php/8.3/bin/php scripts/data-quality.php --fail-on-findings
```

Zeitplan nach Wunsch (wöchentlich reicht), Benachrichtigung bei Fehlern aktivieren. `--fail-on-findings` beendet das Skript mit Exit-Code 1, sobald eine Prüfung auffällig ist (Konten ohne Statistik, krumme Ranglisten-Werte, alte Login-Versuche, Fehler im PHP-Log); dann mailt Plesk. Ohne die Option endet es immer mit 0. Der vollständige Bericht steht zusätzlich in `storage/logs/data-quality.txt`.

## Update einer bestehenden Installation

1. Datenbank und Dateien sichern.
2. Neue Dateien hochladen bzw. das Repository aktualisieren.
3. Migrationen einspielen – der Runner merkt in `schema_migrations`, was schon gelaufen ist:

```bash
php scripts/migrate.php --dry-run   # zeigt, was aussteht (ändert nichts)
php scripts/migrate.php             # spielt es ein
php scripts/migrate.php --status    # Übersicht: eingespielt / offen
```

Einmalig, wenn der Runner zum ersten Mal auf einer bereits gepflegten Datenbank läuft (oder direkt nach einem Import von `database.sql`), die vorhandenen Dateien registrieren, **ohne** sie auszuführen:

```bash
php scripts/migrate.php --baseline
```

Soll dabei eine bestimmte Datei bewusst offen bleiben (weil sie noch fehlt), lässt sie sich ausnehmen:

```bash
php scripts/migrate.php --baseline --except=migrate-stack-grow.sql
php scripts/migrate.php
```

**Vor dem ersten Migrationslauf auf einer Live-Datenbank gehört ein Backup dazu.** Migrationen ändern Tabellen und können Daten umschreiben oder löschen; das lässt sich auf MySQL nicht zurückrollen (DDL committet sofort).

```bash
mysqldump -u BENUTZER -p --single-transaction --routines --triggers DATENBANK > backup-$(date +%F-%H%M).sql
```

Ohne Shell (z. B. Plesk) geht es genauso über **Datenbanken → Exportieren** bzw. phpMyAdmin → *Export*, als SQL-Datei auf den eigenen Rechner. Die Datei vor dem nächsten Deploy einmal öffnen und prüfen, dass sie nicht leer ist.

Danach genügt nach jedem Update `php scripts/migrate.php`. Ausstehende Migrationen erscheinen zusätzlich in `check.php` und im Adminbereich. Eine frische Installation braucht keine Migrationen – `database.sql` enthält den aktuellen Stand. Vor jedem Update ein Backup anlegen.

4. Cache-Leerung ist nicht nötig. Assets werden mit ihrer Änderungszeit ausgeliefert (`asset_url()` hängt `?v=<filemtime>` an), und der Service Worker registriert sich mit der jüngsten Asset-Änderung (`asset_version()`). Nach dem Upload holt der Browser geänderte Dateien neu und wirft den alten Offline-Cache weg – `APP_VERSION` muss nicht mehr hochgezählt werden.

## Passwort-Reset per E-Mail

Im Login führt „Passwort vergessen?“ zu `password-reset.php`. Die Mail enthält einen Link auf `password-reset-confirm.php`; er ist **60 Minuten** gültig und lässt sich **einmal** verwenden. In `password_resets` steht nur der SHA-256-Hash des Tokens, nie der Link selbst. Das neue Passwort muss sich vom bisherigen unterscheiden.

- **Drosselung:** max. 3 Anfragen pro E-Mail-Adresse und 10 pro IP je Stunde; danach wird keine weitere Mail verschickt. Die Seite antwortet bewusst immer gleich, um keine Konten zu verraten.
- **Einrichten:** `includes/mail-config.example.php` nach `includes/mail-config.php` kopieren und den SMTP-Zugang eintragen. Für Plesk: Host `mail.<domain>`, Port `465`, Verschlüsselung `ssl`, Benutzer und Absender `noreply@<domain>`. Die Datei ist gitignored und wird beim Deploy nicht angefasst.
- **APP_URL:** In `includes/config.php` muss die vollständige HTTPS-Adresse stehen, sonst enthält die Mail einen relativen Link.
- **Migration:** `php scripts/migrate.php` legt `password_resets` an. Bei Plesk erledigt das `post-deploy.php` automatisch.
- **Diagnose:** Bei Problemen steht der Grund in `storage/logs/mail.log` (ohne Token und ohne Passwort). Der Testlauf `NEXUS_TEST_DB=1 php scripts/test-all.php` prüft Token, Ablauf, Drosselung und Einmaligkeit, ersetzt aber den Mailtransport – es geht keine echte Mail raus.

## Newsletter

Der Newsletter ist **kein Bestandteil der Registrierung**. Wer ihn möchte, meldet sich nach dem Login in den Einstellungen unter „📬 Newsletter“ an. Die Anmeldung ist ein Double-Opt-in: Der Button schickt eine Bestätigungsmail, der Link öffnet eine Bestätigungsseite, und erst der Klick auf den dortigen Button aktiviert das Abo. Ein reiner Aufruf des Links (z. B. durch einen Link-Scanner) ändert nichts. Der Link ist **30 Tage** gültig; danach fordert man in den Einstellungen einfach eine neue Mail an. Eine erneute Bestätigungsmail lässt sich frühestens nach **60 Sekunden** auslösen, damit die Anmeldung nicht zum Mailversand an fremde Adressen missbraucht werden kann. Nach der erfolgreichen Bestätigung wird genau eine Willkommensmail dauerhaft in die Datenbank eingereiht und vom Worker versendet; der Bestätigungs-Request wartet nicht auf SMTP. Schlägt die Zustellung fehl, wiederholt der Worker sie automatisch und der Job bleibt im Admin-Bereich sichtbar. Wird in den Einstellungen die E-Mail-Adresse geändert, beendet das System ein bestehendes Newsletter-Abo und entfernt die alte Adresse auch aus den Empfänger-Snapshots der Kampagnen; eine erneute Anmeldung mit der neuen Adresse ist erforderlich. Auch eine normale Abmeldung über den Link oder die Einstellungen entfernt die Adresse aus allen Kampagnen-Snapshots. Jede Bestätigungs-, Willkommens- und Newsletter-Mail enthält unten einen Abbestelllink sowie Links zu Datenschutz und Impressum; zusätzlich tragen sie `List-Unsubscribe` und `List-Unsubscribe-Post` (One-Click-Abmeldung nach RFC 8058). Kampagnen tragen außerdem `Precedence: bulk`; Newsletter-Mails tragen `Reply-To` und `List-Id`, sofern der Absender in der Mailkonfiguration gesetzt ist.

### Postfach und Passwort eintragen

Das Postfach `newsletter@duopen.de` wird zuerst in Plesk angelegt (**Mail → E-Mail-Adressen → E-Mail-Adresse hinzufügen**). Das dort vergebene Passwort ist das Passwort, das in die Konfiguration gehört – nicht das Passwort des Plesk-Logins.

Danach auf dem Server `includes/mail-config.php` bearbeiten. Die Datei ist gitignored und wird beim Deploy nicht überschrieben. Der Newsletter nutzt einen eigenen Abschnitt, damit er nicht versehentlich über `noreply@…` läuft:

```php
'newsletter' => [
    'host'       => 'mail.duopen.de',
    'port'       => 465,
    'encryption' => 'ssl',
    'username'   => 'newsletter@duopen.de',
    'password'   => 'DAS_PASSWORT_AUS_PLESK',
    'from'       => 'newsletter@duopen.de',
    'from_name'  => 'NEXUS Arcade Newsletter',
],
```

Der Block steht bereits in `includes/mail-config.example.php`. Fehlt `includes/mail-config.php` noch, diese Datei kopieren und die echten Zugangsdaten eintragen. Die obersten Werte der Datei bleiben für Systemmails (Passwort-Reset) zuständig; der Block `'newsletter'` bringt eigene Zugangsdaten mit und erbt bewusst keine von `noreply`. Fehlt der Block oder sind Benutzername/Passwort leer, wird bewusst **keine** Newsletter-Mail versendet und der Admin-Bereich zeigt einen Hinweis.

In `includes/config.php` sollte `APP_URL` die vollständige HTTPS-Adresse sein (z. B. `https://duopen.de`). Fehlt sie, leitet der Newsletter den Host aus dem aktuellen Web-Request ab; für zuverlässige Links in allen Fällen ist `APP_URL` besser.

### Datenbank und Versand

- **Migration:** `php scripts/migrate.php` legt `newsletter_subscribers`, `newsletter_campaigns` und `newsletter_campaign_recipients` an und spielt Härtung sowie Warteschlange nach. Bei Plesk erledigt das `post-deploy.php` automatisch; ohne SSH können `database/migrate-newsletter.sql`, `database/migrate-newsletter_hardening.sql` und `database/migrate-newsletter_queue.sql` über phpMyAdmin eingespielt werden.
- **Admin:** Nach dem Login unter **Admin → 📧 Newsletter** Betreff und Text eingeben. „Testmail an mich senden“ geht nur an das eigene Admin-Konto. Erst das Häkchen stellt die Kampagne für alle **aktiven** Abonnenten in die Warteschlange; gesperrte Konten und nicht bestätigte Anmeldungen werden übersprungen. Der Versandtoken hängt an der Admin-Sitzung und wird erst nach dem Einreihen verbraucht: Doppelklick, zweiter Tab oder ein Retry legen keine zweite Kampagne an. Der eigentliche Versand läuft im Worker, nicht im Browser. Jede Kampagne bekommt einen Empfänger-Snapshot und wird in Batches von 25 Mails abgearbeitet; ein DB-Lock verhindert parallele Worker-Läufe. Nach jedem Batch bleibt die Kampagne bei offenen Empfängern auf „In Warteschlange“ und wird beim nächsten Cron-Lauf fortgesetzt. Bereits versendete Empfänger werden nie erneut angeschrieben. Bei einem Abbruch werden unklare Zustellungen als `uncertain` markiert und nicht blind wiederholt. Die Admin-Seite zeigt den Fortschritt, fehlgeschlagene Empfänger und einen Button „Fehlgeschlagene erneut“, der nur die `failed`-Zeilen erneut einreiht. Fehlt der Newsletter-Mailkanal, sind Test- und Massenversand gesperrt. Ist die Warteschlange nicht leer und die letzte Mailaktivität älter als 15 Minuten (oder fehlt ganz), erscheint zusätzlich eine rote Warnung mit dem Plesk-Cron-Befehl.
- **Willkommens-Retry:** Nach der Bestätigung steht der Job auf `pending`. Der Worker versucht die Mail bis zu drei Mal (jeweils nach fünf Minuten); danach bleibt er als `failed` sichtbar und kann im Admin-Bereich manuell erneut eingereiht werden. Ein fehlgeschlagener Willkommensversand macht das Abo nicht ungültig.
- **Protokoll:** Die Admin-Seite zeigt aktive, wartende und abgemeldete Abonnenten, offene Willkommensjobs sowie die letzten Kampagnen mit Empfänger-, Versand-, Fehler- und Übersprungen-Zahlen.
- **Abbestellen:** Der sichtbare Link öffnet eine Abmeldeseite mit Bestätigungsbutton; Mailprogramme mit `List-Unsubscribe-Post` melden per One-Click direkt ab. Alternativ geht es in den Einstellungen. Die Abmeldung löscht das Konto nicht; E-Mail und Einwilligungs-IP werden entfernt, Status und Abmeldezeitpunkt bleiben bis zur Kontolöschung. Nicht bestätigte Anmeldungen werden nach 30 Tagen spätestens bei der nächsten Anmeldung oder einem Admin-Versand entfernt. Einzelheiten stehen in der Datenschutzerklärung.
- **Diagnose:** Schlägt der Versand fehl, steht der Grund in `storage/logs/mail.log` (ohne Passwort und ohne Mailinhalt). Der Newsletter-Test `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/newsletter-test.php` prüft Double-Opt-in, Warteschlange, Willkommens-Retry, Abmeldung und Versand. Der Mailtransport ist dabei durch einen Sammler ersetzt; der HTTP-Testserver läuft mit `NEXUS_MAIL_DRY_RUN=1`, sodass auch dort keine echte Mail rausgeht. Für einen bereits laufenden Testserver muss diese Variable beim Start gesetzt sein.

### Worker per Plesk-Cron

Ohne Worker bleibt jede Kampagne und jede Willkommensmail in der Warteschlange. In Plesk unter **Websites & Domains → Geplante Aufgaben → Aufgabe hinzufügen** jede Minute ausführen:

```bash
/opt/plesk/php/8.3/bin/php scripts/newsletter-worker.php
```

Der Worker arbeitet pro Lauf die fälligen Willkommensjobs und einen Batch von 25 Kampagnen-Mails ab. Ein Datenbank-Lock (`GET_LOCK`) verhindert, dass zwei Cron-Läufe gleichzeitig dieselben Empfänger anschreiben. Die letzte Mailaktivität und die Zahl der wartenden Mails stehen im Admin-Bereich; liegt sie bei offener Warteschlange mehr als 15 Minuten zurück, erscheint dort eine Warnung. Mit `--batch=50` lässt sich die Batch-Größe erhöhen; `--campaign=ID` verarbeitet gezielt eine einzelne Kampagne (nur für Tests/Reparaturen).

Bei einem abgebrochenen Lauf bleiben die betroffenen Empfänger zehn Minuten als `sending` stehen; danach markiert der nächste Lauf sie als `uncertain` und setzt die Kampagne fort. `uncertain` wird bewusst nicht automatisch erneut versendet, weil unklar ist, ob die Mail beim Empfänger ankam. Solche Zeilen müssen im Mail-Log und in der Kampagnenliste geprüft werden.

### Zustellbarkeit

Für `duopen.de` sind DKIM (`default._domainkey`) und DMARC (`p=none`) vorhanden. Beim ersten echten Newsletter-Versand bestanden DKIM und DMARC, Google meldete aber `spf=softfail`: Der SPF-Eintrag autorisierte den Zap-Mailout nicht, über den Plesk die Mail verschickt. Deshalb muss der SPF-TXT-Eintrag **genau einmal** und mit diesem Wert existieren:

```text
v=spf1 a mx include:_spf.mailout.zap.cloud ~all
```

- `a` und `mx` decken den Plesk-Server ab.
- `include:_spf.mailout.zap.cloud` autorisiert die Zap-Mailout-IPs, über die Plesk versendet.
- Keine zweite SPF-TXT-Zeile anlegen, sondern eine vorhandene ersetzen. Mehrere SPF-Records führen zu einem Permerror.
- `~all` zunächst beibehalten. Erst nach stabiler Zustellung und wenn alle legitimen Sender bekannt sind, auf `-all` wechseln.

Die Änderung liegt in der DNS-Zone bei den Nameservern `dns1.registrar-servers.com` / `dns2.registrar-servers.com`, nicht zwingend in Plesk. Authoritativ und ohne DNS-Cache prüfen:

```bash
nslookup -type=TXT duopen.de dns1.registrar-servers.com
```

Dort darf **genau eine** Zeile mit `v=spf1` erscheinen, und zwar mit dem oben genannten Wert. Zusätzlich öffentlich prüfen:

```bash
nslookup -type=TXT duopen.de
```

Nach der DNS-Korrektur eine neue Testmail senden und in Gmail unter „Original anzeigen“ prüfen. Erwartet:

```text
spf=pass ... 185.150.25.112 ... permitted sender
dkim=pass ...
dmarc=pass ...
```

Ein frisch angelegtes Postfach wie `newsletter@duopen.de` hat trotzdem noch keine Reputation; die ersten Mails können deshalb weiterhin im Spam landen, obwohl `noreply@…` bereits normal zugestellt wird. Die Newsletter-Mails tragen `Reply-To`, `List-Id` und bei Kampagnen `Precedence: bulk`, damit Mailprogramme sie als Newsletter einordnen können. Vor dem ersten echten Versand eine Testmail an Gmail, Outlook, GMX und web.de senden, den Absender in den Kontakten speichern und – falls vorhanden – „Kein Spam“ markieren. DMARC erst nach einigen erfolgreichen Aussendungen von `p=none` auf Quarantäne stellen.

## Shop-Einstellungen

Unter **Admin → 🎛 Shop** lassen sich die Shop-Produkte ohne Codeänderung pflegen:

- **Spiele:** „Gesperrt“ (Premium-Kaufschranke), Preis und Mindestlevel.
- **Bosse:** Boss-Modus, Preis und Mindestlevel – nur für Spiele mit echtem Boss-Modus (Sudoku, Flattervogel, Stack Tower, Snake, Minesweeper und Pong).
- **Kosmetik und Tipp-Pakete:** Preis, Mindestlevel und „Im Verkauf“ jeweils pro Artikel.

Die Spiele- und Boss-Werte stehen in der `games`-Tabelle. Die Boss-Modi für Flattervogel und Stack Tower samt zugehörigen Erfolgen aktiviert `database/migrate-store_6-boss-games.sql`; die Endlosziele und 100er-Erfolge ergänzt `database/migrate-store_7-boss-endless.sql`; den Capstone-Erfolg „Boss-Bezwinger“ und den verdienten Titel `database/migrate-store_8-boss-title.sql`; die Spiel-Looks samt nachträglicher Vergabe `database/migrate-store_999999-game-cosmetics.sql`; die verdienten Looks für die Meister-Erfolge `database/migrate-store_9999999-meister-cosmetics.sql`; Minesweeper samt Boss, Erfolgen und verdienten Looks `database/migrate-store_100-minesweeper.sql`; Pong samt Boss, Erfolgen und verdienten Looks `database/migrate-store_101-pong.sql`; Endlosmodus, neue Boss-Ziele und die Umstellung alter Pong-Bestwerte auf eigene Punkte `database/migrate-store_102-pong-endless.sql`; den fünften Stack-Modus „Experte“ samt erweitertem Schwierigkeits-ENUM `database/migrate-store_103-stack-expert.sql`; neun weitere Stack-Erfolge samt vier verdienten Looks `database/migrate-store_104-stack-rewards.sql`; die verdienten Vitrinen-Stile samt Nachvergabe für alte Erfolge `database/migrate-store_105-vitrine-styles.sql`; die drei Vitrine-Erfolge samt historischer Triumph-Nachvergabe `database/migrate-store_106-vitrine-achievements.sql`; die Umstellung aller Erfolgs-Icons auf den festen eigenen Erfolgs-Symbolsatz mit 69 Strichsymbolen in `includes/ui.php` (alte Emojis werden weiter zugeordnet, unbekannte Werte nutzen die Trophäe) `database/migrate-store_107-achievement-icons.sql`; die verdienten Looks für alle bisher offenen Slots samt Nachvergabe `database/migrate-store_109-look-gaps.sql`; die sechs verdienten Effekt-Looks samt Nachvergabe `database/migrate-store_110-effect-looks.sql`. Für den statischen Katalog speichert `store_catalog_overrides` nur Abweichungen. Der Titel und die neuen Boss-Kosmetik-Rewards werden ausschließlich über Erfolge vergeben; `earned_only` verhindert den Verkauf auch bei einem alten Admin-Override. Eine fehlende Zeile oder `NULL` bei Preis/Level bedeutet Code-Standard, „Standard“ löscht die Anpassung. Dafür `php scripts/migrate.php` ausführen.

Änderungen gelten für neue Käufe; bestehende Freischaltungen und ausgerüstete Kosmetik bleiben erhalten. Ein deaktivierter Artikel verschwindet für Nicht-Besitzer aus dem Shop, bleibt aber für Besitzer sichtbar und nutzbar. Preissenkungen erstatten keine Punkte.

### Kosmetik-Sets

Sets stehen im Style-Tab über den einzelnen Slots. `store_set_catalog()` enthält die Zusammensetzung und den festen Rabatt; der Setpreis folgt den aktuellen Einzelpreisen. So kann eine Admin-Preisänderung ein Set nie teurer machen als seine Teile. Beim Kauf werden bereits besessene Teile mit ihrem Einzelpreis angerechnet, sodass auch das spätere Vervollständigen den Setrabatt behält. Alle fehlenden Teile werden in einer Transaktion freigeschaltet und direkt ausgerüstet. Sets sind reine Bündel und erzeugen keine eigene Berechtigung. Im Admin-Shop stehen die berechneten Setpreise und der Status schreibgeschützt daneben. Spiele-übergreifende Pakete stehen in der Looks-Übersicht: Sie listen ihre Spiele in `games` und dürfen Teile aus mehreren Spielen bündeln; gekauft und angelegt werden sie nur, wenn alle enthaltenen Spiele freigeschaltet sind. Das Winter-Paket (`set_winter`, 1.250 statt 1.550 P.) vereint fünf Eis-Looks für Schlange, Stack Tower, Sudoku, Schach und Reversi. Das Nacht-Paket (`set_night`, 950 statt 1.200 P., ab Level 9) bündelt Mitternachts-Gitter, Nacht-Feld, Mitternachtsbrett, Nacht-Kacheln und Nachttisch für Sudoku, Minesweeper, Schach, Wörtle und Memory. Das Papier-Paket (`set_paper`, 850 statt 1.100 P., ab Level 6) bündelt Papier-Gitter, Papier-Feld, Papier-Steine, Kreidezeichen und Creme-Tastatur für Sudoku, Minesweeper, Blockfill, Tic-Tac-Toe und Wörtle. Das Neon-Paket (`set_neon`, 1.100 statt 1.350 P., ab Level 8) bündelt Neon-Vogel, Neon-Schlange, Neon-Blöcke, Neon-Kacheln und Neon-Wände für Flattervogel, Schlange, Stack Tower, Minesweeper und Labyrinth. Das Glut-Paket (`set_glut`, 1.100 statt 1.350 P., ab Level 8) bündelt Sonnenuntergangs-Blöcke, Glut-Blöcke, Glut-Steine, Glut-Scheiben und Glut-Zeichen für Stack Tower, Block Blast, Vier gewinnt, Reversi und Tic-Tac-Toe. Pakete stehen in der Looks-Übersicht und auf den Spielseiten ihrer Spiele unter „Pakete mit <Spiel>“; jedes Paket-Teil verlinkt die Anprobe des jeweiligen Spiels, gesperrte Karten nennen fehlende Spiele mit Link, das nötige Level und fehlende Punkte, und ein vollständig gekauftes Paket zeigt, wie viele Teile gerade angelegt sind. Einzel-Look-Karten tragen die Plakette „Im <Paketname>“; Set-Karten nennen, wie viele ihrer Teile auch in einem Paket stecken. Paket-Aktionen von einer Spielseite kehren auf diese Spielseite zurück, und die Paket-Leiste heißt dort „Pakete“ statt „Sets“.

Ab drei Sets zeigt der Style-Tab eine Set-Leiste mit einer Zeile (`shop_set_shelf()`): Die Karten scrollen seitlich, die Teileliste einer Karte öffnet erst auf Klick. So wächst die Seite nicht mit jedem neuen Set; die Pfeile sind nur eine Zugabe, Scrollen und Tastatur funktionieren auch ohne JavaScript.

Artikel mit `set_only` gibt es nur im Set. Sie erscheinen nicht als Einzelkarte im Shop, `store_buy_entitlement()` lehnt den Einzelkauf ab, und ein Admin-Override kann den Einzelverkauf nicht aktivieren. Preis und Mindestlevel der Teile bleiben im Admin-Shop änderbar; sie bestimmen den Setpreis. Das Rosé-Set (`set_rose`) ist das erste solche Set: Rosé-Avatar (`c8`), Rosé-Rahmen, Rosé-Theme und Rosé-Schimmer. Das Rosen-Set (`set_roses`) ab Level 30 ist das Blumen-Set: Rosen-Avatar (`c11`), Rahmen mit Rosenblüte und Blatt, Rosengarten-Theme mit Blüten-Girlande und Rosenrot-Namenseffekt, ebenfalls nur komplett erhältlich. Wer ein Teil eines normalen Sets schon besitzt, zahlt beim Setkauf nur den Rest; sind alle Teile vorhanden, wird aus „Set kaufen“ der Knopf „Set anlegen“. Ein angelegtes Set zeigt „Angelegt“ und lässt sich über „Set entfernen“ in einem Schritt wieder ablegen.

### Hochstufige Profil-Kosmetik

Ab Level 32 kommen einzeln kaufbare 3D-Rahmen (`frame_compass` L32, `frame_coral` L38, `frame_crystal` L44), gemalte Themes (`theme_aurora` L34, `theme_lagoon` L40, `theme_autumn` L46), Profil-Deko (`decor_bonsai` L36, `decor_telescope` L42, `decor_gramophone` L48) und Namenseffekte (`effect_golddust` L33, `effect_oil` L39, `effect_embers` L47) dazu. Neun weitere gemalte Themes sind einzeln kaufbar: Vulkan (`theme_vulcan` L48, 4.200 P), Raumstation (`theme_station` L50, 4.600 P), Retro-Arcade (`theme_arcade` L52, 5.000 P), Winterhütte (`theme_winter` L54, 5.400 P), Wüstenschlucht (`theme_canyon` L56, 5.800 P), Bibliothek (`theme_library` L58, 6.200 P) sowie Sternwarte (`theme_observatory` L42, 3.400 P), Gewächshaus (`theme_greenhouse` L36, 2.800 P) und Plattenladen (`theme_recordshop` L48, 4.200 P). Sechs neue Profil-Dekos kosten: Vulkan (`decor_vulcan` L49, 4.400 P), Raumstation (`decor_station` L51, 4.800 P), Retro-Arcade (`decor_arcade` L53, 5.200 P), Winterhütte (`decor_winter` L55, 5.600 P), Wüstenschlucht (`decor_canyon` L57, 6.000 P) und Bibliothek (`decor_library` L59, 6.400 P). Drei Begleit-Sets bündeln je ein neues Theme mit dem passenden vorhandenen Einzelstück mit Rabatt: Sternwarte-Set mit Teleskop (5.900 statt 6.600 P, L42), Gewächshaus-Set mit Bonsai (4.800 statt 5.400 P, L36) und Plattenladen-Set mit Grammophon (7.300 statt 8.200 P, L48); Theme und Einzelstück bleiben auch einzeln kaufbar. Drei exklusive Sechs-Teile-Sets bündeln Avatarfarbe, Rahmen, Theme, Profil-Deko, Namenseffekt und einen eigenen Vitrinen-Stil mit Rabatt: Tiefsee ab Level 35 für 8.700 P, Uhrwerk ab Level 40 für 11.300 P und Märchenwald ab Level 50 für 14.400 P. Alle Teile dieser drei Sets tragen `set_only`.

Die Profil-Deko belegt den neuen Slot `profile_decor` („Profil-Deko“) und liegt als eigene, klickdurchlässige 3D-Ebene (`pointer-events: none`, `aria-hidden="true"`) hinter dem Profilkopf. `store_profile_slots()` in `includes/store.php` ist die zentrale Liste aller Profil-Slots für Shop-Gruppen, Profil-Editor, Inventar, Kontextlabels, Admin-Shop und `store_unequip_cosmetic()`; ein neuer Slot braucht keine DB-Migration, weil `user_cosmetic_equipment.slot` bereits 48 Zeichen fasst. Die Artworks sind lokale WebP-Dateien unter `assets/img/cosmetics/<name>/` mit SVG-Quellen in `src/` (siehe `assets/img/cosmetics/README.md`); `assets/css/cosmetics.css` wird nur auf Profil- und Shop-Seite geladen. Der Slot `profile_banner` („Profil-Banner“) zeigt einen breiten Bildstreifen (1280 × 360) direkt über der Profilkarte, getrennt vom Theme: `.profile-banner` bringt eine eigene Rahmenfarbe (`--pb-line`), einen dunklen Ersatzgrund und die animierte Bildfläche `.pb-art` mit; alle sieben Motive sind verdiente Boss-Banner. Deko, Themes und Banner beachten `prefers-reduced-motion` und `.reduce-motion`, sichern Text mit einem dunklen Verlauf und zeigen bei Bildausfall weiterhin Fläche und Verlauf. Die globalen Avatarfarben (`c12`–`c14`) und Rahmen stehen in `assets/css/style.css`. `scripts/cosmetics-assets-test.php` prüft die Assets (15 gemalte Themes, 12 Profil-Dekos, 7 Profil-Banner), `scripts/look-contrast-test.php` die Kontraste und `scripts/profile-cosmetics-browser-test.php` die Darstellung im echten Browser inklusive 320 px und reduzierter Bewegung. `scripts/store-test.php` prüft Katalog, Einzelkauf, Rabattberechnung und Ausrüsten der neuen Themes, Dekos und Begleit-Sets. Den Erfolgs-Symbolsatz prüfen `scripts/trophy-showcase-test.php`, `scripts/mini-showcase-test.php` und `scripts/mini-showcase-browser-test.php`.

### Spiel-Looks

`includes/game_cosmetics.php` enthält den Katalog für alle 18 Spiele: Jeder Slot hat mindestens zwei kaufbare Looks und einen verdienten Look; jedes Spiel hat zwei bis vier Sets mit 15–20 % Rabatt. Neu sind die Wüsten-, Neon-, Mitternachts-, Eis-, Rosé- und Dunkellila-Sets, das Wald- und Eis-Set für Stack Tower, das Nacht- und Papier-Set für Minesweeper, die Pong-Looks für Feld, Schläger und Ball samt Court- und Schiefer-Set sowie verdiente Stack-Looks für 50/100 Blöcke, die 15er-Serie und 1.000 Experten-Blöcke und Meister-Looks für die 100er-Bossziele (Stack Tower, Snake), „Reihenmeister“ und „Rochade-Meister“. Ein zweiter Look-Satz mit zweitem Set schließt die Lücken bei 2048, Block Blast, Blockfill, Labyrinth, Kronendoku, Gleiswerk, Schach, Vier gewinnt, Reversi, Memory, Tic-Tac-Toe und Wörtle; die Schlange hat mit Frost-Futter wieder zwei Futter-Looks und ein vollständiges Eis-Set, und zwölf verdiente Looks decken die bisher offenen Slots ab (Bretter, Fahnen, Wände, Kronen, Tastatur). Ein Artikel trägt `game_key` und einen Slot; der Ausrüstungs-Schlüssel lautet `<game_key>.<slot>` (z. B. `flappy.bird`). Ein Spiel-Set enthält nur Teile desselben Spiels; spieleübergreifende Pakete bündeln Looks aus mehreren Spielen (Winter-Paket mit fünf Eis-Looks, Nacht-Paket mit fünf dunklen Looks, Papier-Paket mit fünf Papier-Looks, Neon-Paket mit fünf Neon-Looks und Glut-Paket mit fünf warmen Looks) und stehen in der Looks-Übersicht sowie auf den Spielseiten der enthaltenen Spiele. `scripts/store-test.php` prüft neben den festen Paket-Spezifikationen allgemeine Regeln für jedes Paket im Katalog. Spiel-Looks bleiben aus dem Profil-Editor heraus und werden im Shop-Tab **Spiel-Looks** angelegt. Der Style-Tab listet verdiente Looks nur als Belohnung. Der Tab zeigt zuerst eine Kachel-Übersicht aller Spiele; `shop.php?tab=looks&game=<key>` öffnet nur ein Spiel, und die Links auf den Spielseiten nutzen diesen Filter.

Neun Saison-Looks ergänzen den Katalog (je drei für Winter, Halloween und Sommer, siehe **Saison-Looks**). Sie tragen `earned_only => true`, `is_active => false`, `season => '<key>'`, `reward_hint` und kein `unlock_achievement`; kaufbare Sets bleiben unverändert.

### Look-Effekte

Sechs Spiele haben einen rein sichtbaren Slot `effect` („Effekt“): Pong (`trail`, `comet`, `aurora`), Snake (`trail`, `sparkle`, `stars`), 2048 (`sparks`, `stars`, `gold`), Stack Tower (`dust`, `ember`, `gold`), Block Blast und Blockfill (je `dust`, `ember`, `gold`). Pro Spiel gibt es zwei kaufbare Effekte (250 P ab Level 6, 350 P ab Level 12) und einen verdienten Effekt an einem bestehenden Erfolg (`pong_10`, `snake_25`, `t2048_512`, `stack_perfect`, `blast_triple`, `blockfill_all`); `database/migrate-store_110-effect-looks.sql` trägt die verdienten Effekte wiederholbar nach und rüstet nichts aus. Effekte stehen in keinem Set und in keiner Anprobe. Stack Tower wirbelt Staub beim Aufsetzen und verstärkt bei perfekten Treffern; Block Blast und Blockfill wirbeln Staub, wenn Reihen, Spalten bzw. die Linie geräumt werden. Canvas-Effekte (Pong, Snake, Stack) nutzen `palette` (`effect_glow`, `effect_core`), DOM-Effekte (2048, Block Blast, Blockfill) `css` (`effect-color`, `effect-color-2`) und eigene Vorschau-Typen (`look-preview-effect`). Der gemeinsame Helfer `assets/js/game-effects.js` (`window.GameEffects`) prüft live `Platform.reduceMotion(gameKey)`, `html.calm-mode` und `prefers-reduced-motion`; ist ein Effekt aus, bleibt er aus. Effekte liegen außerhalb des gespeicherten Spielzustands und der Test-/E2E-Zustände; das Wurzelelement trägt `data-look-effect`; den Testmarker `data-effect-applied` setzen die Spiele, sobald der Effekt gezeichnet wurde (Pong und Snake entfernen ihn, sobald keine Spur sichtbar ist; Staub und Funken behalten ihn bis zum nächsten Auslösen ohne Effekt oder Neustart). `scripts/game-effects-js-selftest.mjs`, `scripts/look-effects-test.php` und `scripts/look-effects-browser-test.php` prüfen Helfer, Katalog, Zustand, Kauf, Migration, Shop und Browser.

Canvas-Spiele lesen die Palette aus `data-looks`; die DOM-Spiele erhalten `--look-*`-Variablen und werden über `assets/css/game-looks.css` eingefärbt. `game_cosmetic_attrs()` setzt die Attribute am Wurzelelement, `game_cosmetic_link()` den Looks-Link; der optionale zweite Parameter hängt weitere Knöpfe in dieselbe Leiste. Minesweeper nutzt das für eine Steuerungswahl: klassischer Fahnenmodus (Tippen deckt auf, lange drücken setzt Fahnen) oder „Tippen = Fahne“ (einmal tippen setzt eine Fahne, doppelt tippen deckt auf). Die Wahl liegt im Browser und gilt sofort, auch mitten in einer Runde. Gitter-Looks melden mit `tone` eine helle oder dunkle Fläche; Zahlen-Looks liefern dafür passende Farbvarianten. Ein Premium-Spiel muss freigeschaltet sein, bevor seine Looks gekauft oder ausgerüstet werden können. Verdiente Looks tragen `earned_only` und `unlock_achievement`; `database/migrate-store_999999-game-cosmetics.sql` erweitert den Slot auf 48 Zeichen und trägt Belohnungen für bereits freigeschaltete Erfolge nach; `database/migrate-store_109-look-gaps.sql` ergänzt die zwölf verdienten Slot-Looks für alte Erfolge. Die Migrationen sind wiederholbar. `scripts/look-contrast-test.php` prüft die Text- und Markierungsfarben der Looks gegen WCAG AA (4,5:1 für Text, 3:1 für Grafiken).

Im Looks-Tab gibt es für alle 18 Spiele eine Anprobe (`shop.php?tab=looks&game=<spiel>#anprobe`); Effekt-Slots bleiben außen vor. Canvas-Spiele (Flattervogel, Snake, Stack Tower, Pong) zeichnen die echte Spielszene mit den Formeln aus `games/<spiel>/game.js` (`assets/js/look-preview.js`); die 14 DOM-Spiele nutzen eigene Szenen unter `.lt-*` in `assets/css/look-try.css` mit denselben `--look-*`-Variablen wie `game-looks.css`, ohne fremde Spiel-Stylesheets zu laden. Die Anprobe zeigt Status, eine aufklappbare Prüfwerte-Liste mit Messwert, Schwelle und Regel sowie „Gut lesbar“ oder „Kontrast gering“ samt verletzter Regeln. Die Regeln und Schwellen je Spiel stehen in `game_look_try_defs()`, berechnet werden sie in `game_look_try_values()` in `includes/game_look_try.php` (z. B. Stack Tower: alle 46 Blockfarben ΔE ≥ 19 zum Himmel; Flappy und Snake 3:1; Schach 2,2:1 und ΔE ≥ 13; Reversi 3:1 heller und 2:1 dunkler Stein; Wörtle-Schrift 4,5:1; 2048 und Block Blast ΔE ≥ 19; Blockfill ΔE ≥ 10; Labyrinth und Kronendoku 1,3:1). Nach der Kalibrierung gegen den Katalog entfallen einige strengere Plan-Regeln bewusst, weil sie Standard- oder verkaufte Sets falsch warnt (2048-Kachelschrift, Brettfläche vor Zellfläche bei Vier gewinnt, Weg/Start/Ziel vor Steinen bei Blockfill, Brettlinien bei Kronendoku, Kachel-Linien bei Minesweeper). Ebenso prüft die Messung je Slot die Leitfarbe (Flappy `bird_body`/`pipe_body`, Snake `snake_mid`/`food_body`); bei Reversi gilt die 2:1-Regel für den dunklen Stein nur ohne gesetzten Stein-Rand, weil sonst der Rand die Erkennbarkeit trägt. Die Matrix aller Kombinationen inklusive Standard berechnet der Server und legt sie nach Katalogstand in `storage/cache/look-try-<spiel>.json` ab; Stack Tower prüft weiterhin alle 46 Blockfarben und nennt das im Hinweis. `try_<slot>` wählt die Anprobe auch ohne Skript; explizit leer heißt Standard, ungültige oder fremde Schlüssel bleiben beim angelegten Look. „Anprobe“-Links auf Karten übernehmen nur ihren Slot, Set-Links setzen das ganze Set, beide ohne Neuladen und mit Fokus in der Anprobe. Verdiente Looks lassen sich ebenfalls anproben; die Anprobe kauft und rüstet nichts aus. `scripts/look-preview-js-selftest.mjs` prüft Renderer, DOM-Anwendung, Prüfwerte und Links ohne Browser; `scripts/look-try-test.php` Katalog, Regeln, Matrix, HTML und HTTP; `scripts/look-try-browser-test.php` die Stack-Bedienung und `scripts/look-try-all-browser-test.php` alle 18 Spiele im Browser.

### Saison-Looks

`includes/game_seasons.php` definiert drei wiederkehrende Saisons mit je drei Looks: **Winter** (❄️, 1. Dezember – 28./29. Februar, im Schaltjahr bis 29. Februar: Memory „Frost-Karten“, Labyrinth „Schnee-Weg“, Minesweeper „Frost-Kacheln“), **Halloween** (🎃, 1.–31. Oktober: Tic-Tac-Toe „Kürbis-Zeichen“, Wörtle „Kürbis-Kacheln“, Gleiswerk „Geisterbrett“) und **Sommer** (☀️, 1. Juni – 31. August: 2048 „Strandbrett“, Vier gewinnt „Sonnenuntergangs-Brett“, Wörtle „Sonnen-Tastatur“). Die Looks stehen in `includes/game_cosmetics.php` mit `season`, `earned_only`, `is_active => false` und `reward_hint`; sie haben kein `unlock_achievement`, keine Migration und ändern die Erfolgszählung nicht.

Verdienst während der Saison – eine der beiden Bedingungen reicht und schaltet das komplette Set dauerhaft frei:

- **Tages-Serie:** aktive Daily-Serie von 7 Tagen (`user_daily_streaks`; der letzte Abschluss darf heute oder gestern liegen, wie bei `daily_streak()`).
- **Saison-Aktionen:** im Saisonfenster 10 gewertete Runden (`game_scores.created_at`), 3 abgeschlossene Tages-Challenges (`daily_attempts.finished_at IS NOT NULL`, `challenge_date` im Fenster) und 5 Siege (`won = 1`) – alle drei zusammen.

Die Tages-Serie ist spielübergreifend und nicht an die Saison gebunden: Eine aktive 7-Tage-Serie zählt daher auch am ersten Saisontag. Die drei Aktionsziele stehen auf jeder offenen Saison-Karte (laufend oder kommend) und im Saison-Streifen; freigeschaltete Karten zeigen stattdessen „Freigeschaltet“. `game_season_reward_hint()` nennt die Ziele ebenfalls im Belohnungshinweis.

`game_season_window()` liefert das Fenster eines Datums (Winter beginnt im Dezember des Vorjahres), `game_season_next_window()`/`game_season_next()` den nächsten Beginn, `game_season_progress_for_window()` den Fortschritt relativ zu einem Bezugsdatum. `game_season_award()` prüft nach jeder gewerteten Runde in `evaluate_and_award()` (gleiche Transaktion wie Punkte und Erfolge, nach `daily_finish`) und beim Öffnen von Shop und Tages-Challenge (`game_season_sync()`); für die gestern beendete Saison gilt ein Tag Kulanz. Neue Looks landen per `INSERT IGNORE` in `user_entitlements` (`kind = 'cosmetic'`, `price_paid = 0`), ohne automatisches Ausrüsten; bereits verdiente Sets bleiben für immer. Kaufen lassen sich Saison-Looks nicht (`store_buy_entitlement()` verweist auf Tages-Serie/Aktionen), anlegen schon (`store_equip_cosmetic()`). Die Score-Antwort enthält `season_unlocks` (auch bei Wörtle- und Gleiswerk-Wiederholungen), der Ergebnis-Hub zeigt „Saison-Look: …“.

Im Looks-Tab (`shop.php?tab=looks`) steht über der Spiel-Übersicht die Sektion **Saison-Sets** (`#shop-seasons`) mit drei Karten: laufende Saison mit „Läuft gerade“ und Fortschritt (Serienbalken plus drei Aktionszeilen), verdiente Saison mit „Freigeschaltet“ oder kommende mit „Startet am …“; jede Karte zeigt ihre drei Looks mit Mini-Vorschau und Besitzstand. Die Tages-Challenge zeigt den kompakten Streifen `#daily-season` mit demselben Fortschritt oder der nächsten Saison und verlinkt auf `shop.php?tab=looks#shop-seasons`. Der Style-Tab nimmt verdiente Saison-Looks automatisch unter „Verdiente Belohnungen“ auf. Shop und Tages-Challenge teilen sich das Ansichtsmodell aus `game_season_view_models()` (laufende Saison mit Fortschritt, kommende mit Startdatum, Besitz) und rendern es über `game_season_render_cards()` bzw. `game_season_render_strip()`; `scripts/season-looks-test.php` prüft dieses Markup mit festen Daten – auch außerhalb der Saison (Startdatum, Ziele, kein Fortschritt).

### Verdiente Belohnungen

Jeder Boss-Erfolg vergibt eine eigene Kosmetik: Sudoku-Titel, Flattervogel-Rahmen, Stack-Rahmen, Snake-Namenseffekt, Minesweeper-Boss-Kacheln und Pong-Boss-Schläger; der Pong-Boss-Meister schaltet den Titel „Pong-Boss“ frei. Zusätzlich vergibt jeder Meister-Erfolg einen eigenen Spiel-Look: Meister-Blöcke (100 Blöcke Stack Tower), Meister-Feld (100 Futter Snake), Meister-Zahlen (schweres Sudoku), Meister-Steine (Reihenmeister), Rochade-Brett (Rochade-Meister) und den Titel „Minen-Boss“ (Minesweeper-Boss unter 10 Minuten). Der Titel „Boss-Bezwinger“ bleibt die Belohnung für alle vier klassischen Ziele. Zusätzlich vergibt jeder klassische Boss-Erfolg ein eigenes Profil-Banner: Sudoku „Zahlenwächter“, Flattervogel „Röhrenwächter“, Stack Tower „Turmkoloss“, Snake „Schlangenthron“, Minesweeper „Minenwächter“, Pong „Arena-Herrscher“ und alle vier Ziele „Thron des Bezwingers“. Die Banner tragen `earned_only`, `is_active => false`, `slot => 'profile_banner'` und `unlock_achievement`; `database/migrate-store_108-profile-banners.sql` trägt sie für bereits freigeschaltete Erfolge nach. Stack Tower vergibt zusätzlich Aurora-Blöcke (50 Blöcke), Gewitterhimmel (100 Blöcke), Phönix-Blöcke (15 perfekte Treffer in Folge) und Tiefraum-Himmel (1.000 Blöcke auf Experte). Diese Artikel tragen `earned_only` und `is_active => false`; sie erscheinen im Style-Tab gesammelt unter „Verdiente Belohnungen“, aber ohne Kaufbutton. Saison-Looks erscheinen dort ebenfalls, sobald sie verdient sind; ihr Hinweis nennt Zeitraum und Verdienstweg. Jeder Spiel-Look verlinkt dort auf seine Looks-Seite. `database/migrate-store_99999-boss-cosmetics.sql` und `database/migrate-store_9999999-meister-cosmetics.sql` tragen die Belohnungen für bereits freigeschaltete Erfolge nach; `database/migrate-store_104-stack-rewards.sql` ergänzt die vier neuen Stack-Looks auch für alte Erfolge. `database/migrate-store_109-look-gaps.sql` vergibt die zwölf neuen verdienten Slot-Looks (Bretter, Fahnen, Wände, Kronen, Tastatur) rückwirkend an alte Erfolge. Die drei Vitrine-Erfolge vergeben nur Punkte und XP. Die früher als Erfolgsbelohnung vergebenen Vitrinen-Stile Kristall, Königs und Triumph sind jetzt käufliche Kosmetik; `database/migrate-store_105-vitrine-styles.sql` und `database/migrate-store_106-vitrine-achievements.sql` bleiben als historische Nachvergabe für damals freigeschaltete Erfolge erhalten, damit alter Besitz nicht verloren geht. Die Erfolgskarten auf der Erfolgsseite zeigen übrige Kosmetik-Belohnungen als verlinktes Abzeichen.

### Reiter im Profil-Editor

Der Profil-Editor (`profile.php?edit=1`) ist in drei Reiter geteilt: **Look** (Avatarfarbe, Kosmetik wie Rahmen, Themes, Banner, Deko, Titel und Namenseffekte, Lieblingsspiel-Pin), **Vitrine** (Trophäen-Vitrine und Vitrinen-Stil) und **Konto** (Links auf `settings.php`, `settings.php#inventar-sichtbarkeit` und `settings.php#vitrine-sichtbarkeit`). Die Reiter stehen unter dem Kopf und über der Vorschau; Kopf, Meldungen, „Schließen“ und „Zum Shop“ stehen außerhalb der Panels, nur die Vorschau bleibt beim Scrollen oben stehen. Die Reiterliste steht einmal in `$editorTabs` in `profile.php`; Reiter-Links, POST-Weißliste (`editor_tab`) und `data-pe-tab-keys` für das Skript kommen daraus. Ohne JavaScript sind die Reiter normale Links auf `profile.php?edit=1&tab=look|vitrine|konto`; mit `assets/js/profile-editor-tabs.js` wechseln sie den Reiter sofort ohne Neuladen, aktualisieren die URL per `history.replaceState` und scrollen den Dialog nach oben. Pfeiltasten links/rechts, Leertaste sowie Pos1 und Ende wechseln die Reiter und setzen den Fokus mit. Der Server wählt den Reiter über `$_GET['tab']` (Standard `look`, unbekannte Werte werden zu `look`); `trophy_slot=<n>` und Meldungen aus der Vitrine (`flashContext === 'trophy'`) öffnen immer **Vitrine**. „Vitrine bearbeiten“, der Schließen-Link der Erfolgsliste und die Kauf- und Speicher-Weiterleitungen der Vitrine führen auf `profile.php?edit=1&tab=vitrine` (mit `#trophy-vitrine`); die Formulare für den Vitrinen-Stil senden `editor_tab=vitrine`, damit die Seite nach dem Ausrüsten im Reiter **Vitrine** bleibt. Ein Sprungziel in einem anderen Reiter (z. B. `profile.php?edit=1#trophy-vitrine` oder `#showcase-game`) aktiviert beim Laden dessen Reiter und scrollt zum Ziel. Reiter-Markup: `data-pe-tabs`, `data-pe-tab`, `data-pe-panel` mit ARIA-Rollen `tablist`, `tab`, `tabpanel`; Styles als `.pe-tabs`, `.pe-tab` und `.pe-panel` in `assets/css/style.css`. Geprüft wird mit `bun scripts/profile-editor-tabs-js-selftest.mjs`, in `scripts/store-test.php`, `scripts/trophy-showcase-test.php` und im Browser in `scripts/profile-cosmetics-browser-test.php` (Tastatur, URL, Reload, Öffnen und Schließen, Sprungziele `#trophy-vitrine` und `#showcase-game`, 320 px).

### Vorschau des eigenen Profils im Editor

Oben im Profil-Editor (`profile.php?edit=1`) zeigt `section#profile-preview` eine kleine, nicht klickbare Nachbildung des Profilkopfs, wie andere ihn sehen: Rahmen, Theme, Banner, Deko, Titel, Namenseffekt, Lieblingsspiel-Pin und Trophäen-Vitrine samt Stil. Die Bildunterschrift besteht aus „Vorschau“ und „So sehen andere deinen Profilkopf“; der nachgebaute Kopf ist für Screenreader `aria-hidden`, damit er nicht doppelt vorgelesen wird. Bei `showcase_visibility = friends` steht zwischen Bildunterschrift und Vorschaukopf die Notiz „Vitrine nur für Freunde: Gäste und Nicht-Freunde sehen deine Trophäen-Vitrine nicht.“ (`[data-preview-visibility-note]`, sichtbar für Screenreader), damit die Vorschau nicht irreführt. Die Vorschau bleibt beim Scrollen oben stehen. `assets/js/profile-preview.js` aktualisiert sie sofort beim Auswählen, ohne Anfrage an den Server: Klicks auf Avatar- und Kosmetik-Kacheln (`data-preview-avatar`, `data-preview-equip`, `data-preview-clear`, `data-preview-pin`), Wechsel im Pin-Spiel-Select (`data-preview-pin-select`) und das Ereignis `nexus:trophy-change` aus `assets/js/trophy-picker.js` ändern Klassen, Banner (`data-preview-banner`), Namen, Rahmen, Pin und Vitrine direkt im DOM. Avatar- und Kosmetik-Kacheln speichern wie bisher sofort über ihr Formular und laden die Seite neu; die Vorschau zeigt die Auswahl schon beim Klick. Lieblingsspiel und Vitrine übernehmen erst „Speichern“ bzw. „Vitrine speichern“. Online-Punkt und „zuletzt online“ fehlen in der Vorschau, weil sie sich laufend ändern. Die Vorschau enthält keine Links oder Knöpfe und liegt außerhalb des Editors nach `</main>`, damit äußere Profilklassen sie nicht stören; die Regeln stehen als `.pe-preview-*` in `assets/css/style.css`. Ihr negativer Rand folgt der Innenabstand-Variable `--pe-pad` des Dialogs, damit sie bei jeder Breite bündig bleibt; unter 640 px ist sie kompakt und ohne XP-Zeile. Die Helfer `avatar_resolved_preset()` in `includes/functions.php` und `store_showcase_auto_game()` in `includes/store.php` liefern dieselben Werte wie Profil-Editor und Profilkopf. Fremde Profile und Gäste sehen keine Vorschau. Geprüft wird mit `bun scripts/profile-preview-js-selftest.mjs`, in `scripts/store-test.php`, `scripts/trophy-showcase-test.php` und im Browser in `scripts/profile-cosmetics-browser-test.php` (auch bei 700 und 320 px).

### Gespeicherte Looks und Zufalls-Look

Im Reiter **Look** speichert der Abschnitt „Meine Looks“ (`#look-slots`) den aktuellen Profilkopf in drei festen Plätzen: **Alltag**, **Abend** und **Event**. Ein Look umfasst Avatarfarbe, Avatar-Rahmen, Profil-Theme, Profil-Banner, Profil-Deko, Titel, Nameneffekt und den Lieblingsspiel-Pin samt gewähltem Spiel; Vitrinen-Stil, Trophäen-Vitrine und Spiel-Looks bleiben unberührt. Die Plätze stehen in der Tabelle `user_profile_looks` (`user_id`, `look_key`, `avatar`, `avatar_frame`, `profile_theme`, `profile_banner`, `profile_decor`, `title`, `name_effect`, `showcase`, `showcase_game_id`, `saved_at`; Schlüssel `alltag`, `abend`, `event`) und speichern nur Referenzschlüssel. Jede Karte zeigt Avatar und Teile als Chips; gespeicherte Plätze haben „Anwenden“ und „Überschreiben“, leere nur „Speichern“. Beim Anwenden prüft der Server Besitz, Katalog und Slot erneut und leert ungültige Teile; gespeicherte Looks ändern sich dadurch nicht, und das Speichern überschreibt nur den gewählten Platz.

Der Knopf **Zufalls-Look** im Kopf des Abschnitts mischt serverseitig nur freie und gekaufte Teile aus dem eigenen Besitz. Er wechselt jeden Slot möglichst (lässt die aktuelle Wahl also aus, wenn es eine Alternative gibt) und schaltet den Lieblingsspiel-Pin um; das gewählte Lieblingsspiel bleibt erhalten, auch wenn der Pin abgelegt wird. Gespeicherte Looks und Vitrine bleiben unverändert. Nach jeder Aktion leitet `profile.php` auf `profile.php?edit=1&tab=look` zurück; Meldungen laufen über das bestehende `profile_flash`. Die Logik steht in `includes/store.php` (`store_profile_looks()`, `store_profile_look_save()`, `store_profile_look_apply()`, `store_profile_look_random()`, `store_profile_look_choose()`). Die Styles `.pe-looks-*` und `.pe-look-*` stehen in `assets/css/style.css`; unter 640 px stapeln sich die drei Karten. Migrationen: `database/migrate-profile-looks.sql` und `database/migrate-profile-look-previous.sql` (wiederholbar, werden von `php scripts/migrate.php` angewandt) legen die Banner-Spalte bei neuen Tabellen gleich mit an; `database/migrate-profile-banner.sql` trägt `profile_banner` in bestehenden Look-Tabellen nach.

Auf dem eigenen Profil sitzt im Profilkopf der **Schnellwechsel** (`#profile-looks`): **Alltag**, **Abend** und **Event** wenden den gespeicherten Look direkt an, ohne den Editor zu öffnen. Der aktive Platz ist hervorgehoben, leere Plätze sind deaktiviert. Nach jedem Wechsel aus einem gespeicherten Look oder dem Zufalls-Look merkt sich der Server den vorherigen Stand in `user_profile_look_previous` (`store_profile_look_previous_get()`, `store_profile_look_previous_set()`, `store_profile_look_restore_previous()`). **Vorheriger Look** stellt ihn wieder her und merkt den verlassenen Stand erneut, sodass ein weiterer Klick zurückwechselt. Die Formulare posten `profile_look_quick_apply` bzw. `profile_look_previous`, prüfen CSRF und Besitz erneut und leiten auf `profile.php` mit Meldung oben zurück; fremde Profile und Gäste sehen den Schnellwechsel nicht. Die Styles `.profile-looks-*` und `.profile-quick-look` stehen in `assets/css/style.css`. Migration: `database/migrate-profile-look-previous.sql` (wiederholbar). Geprüft wird mit `scripts/profile-looks-test.php` und `scripts/profile-looks-browser-test.php`.

### Dashboard auf dem eigenen Profil

Das eigene Profil (`profile.php`) zeigt direkt unter dem Profilkopf vier Dashboard-Karten: **Tages-Challenge**, **Quests**, **Lieblingsspiele** und **Freunde**. Die Karten stehen in der selbst gewählten Reihenfolge; ohne Einstellung gilt `daily,quests,favorites,friends`. Über **Karten anordnen** (`details#dashboard-order`) öffnet sich die Liste der vier Karten mit Pfeilknöpfen für „nach oben“ und „nach unten“; an den Enden sind die Knöpfe deaktiviert. Jeder Klick postet `action=dashboard_order` mit `card` und `dir=up|down` an `profile.php`, prüft CSRF und verschiebt die Karte um eine Position. Danach leitet der Server auf `profile.php?anordnen=1#dashboard-order` um: Das Panel bleibt offen und zeigt die Meldung („Dashboard-Reihenfolge gespeichert.“ oder den Fehler) direkt über der Liste. Unbekannte Karten oder Richtungen ändern nichts. Die Reihenfolge steht in `user_dashboard_layout` (`user_id`, `card_order` als kommagetrennte Schlüsselliste; Migration `database/migrate-dashboard-layout.sql`, wiederholbar).

Die Karte **Lieblingsspiele** zeigt bis zu vier Spiele: Mit ausgerüstetem Lieblingsspiel-Pin steht das angeheftete Spiel (auch ohne eigene Runde) mit dem Abzeichen „Lieblingsspiel“ oben, danach folgen die übrigen Spiele nach eigenen gewerteten Runden; ohne ausgerüsteten Pin gibt es kein Abzeichen. Ohne Runden und ohne Pin steht dort ein Hinweis. Die Karte **Freunde** listet bis zu sechs bestätigte, aktive Freunde (Online zuerst) mit Avatar, Level, Punkten und Online-Status, nennt offene eingehende Anfragen und verlinkt auf `friends.php`; ohne Freunde steht dort ein Hinweis mit Link zur Freundessuche. Beide Karten erscheinen nur auf dem eigenen Profil; fremde Profile und Gäste sehen weder die vier Karten noch das Panel, und ein POST auf ein fremdes Profil ändert keine Reihenfolge. Die Helfer stehen in `includes/dashboard.php` (`dashboard_card_definitions()`, `dashboard_layout()`, `dashboard_layout_save()`, `dashboard_layout_move()`, `dashboard_favorite_games()`, `dashboard_friends_overview()`), die Styles `.dashboard-order-*`, `.dashboard-favorite*` und `.dashboard-friend*` in `assets/css/style.css`. Geprüft wird mit `scripts/dashboard-layout-test.php` (Helfer, HTTP, Fehlerfälle, fremde Profile) und `scripts/dashboard-layout-browser-test.php` (echter Chrome: Panel öffnen, Karten verschieben, Reload, 320 px).

### Eigene Erfolgsseite

Die vollständige Erfolgsliste steht auf der eigenen Seite `achievements.php`; das Profil zeigt nur noch eine kompakte Karte mit Fortschritt, drei Kennzahlen (freigeschaltet, fast geschafft, selten), den drei seltensten Erfolgen und dem Link „Erfolgsseite öffnen“ (bei fremden Profilen „Alle Erfolge ansehen“). Eingeloggte Spieler erreichen die Seite über „Erfolge“ in der Kopfzeile, im mobilen Menü, im Konto-Panel und im Footer. Ohne `u` zeigt sie die eigenen Erfolge; Gäste werden zum Login geleitet. Mit `?u=<name>` ist die Seite öffentlich, unbekannte Namen zeigen „Erfolge nicht gefunden“.

Oben stehen eine Fortschrittskarte mit Prozentbalken und die vier Kennzahlen, daneben ein Hinweis zur Vitrine (bei gekaufter Vitrine mit Link „Vitrine bearbeiten“) oder zu den Filtern. Darunter folgen **Seltenste eigene Erfolge** (die fünf seltensten freigeschalteten Erfolge nach Spieleranteil, mit Selten-Abzeichen und Link zur Karte) und der **Vergleich mit Freunden**: eine Rangliste aus der eigenen Zeile und allen bestätigten, aktiven Freunden (nicht angenommene oder inaktive Konten zählen nicht), mit Platz, Fortschritt, Abstand zur eigenen Zeile („+1 mehr als du“, „2 weniger als du“, „Gleichstand“) und einer Zusammenfassung („Du führst vor deinen Freunden.“ / „Du liegst gleichauf an der Spitze.“ / „Gleichauf mit deinen Freunden.“ / „1 Freund hat mehr Erfolge als du.“). Spieler mit gleich vielen Erfolgen teilen sich denselben Rang (Wettkampf-Rangliste: 1, 1, 3). Ohne Freunde steht dort ein Hinweis mit Link zur Freundessuche; fremde Erfolgsseiten zeigen stattdessen einen Anmelde-Hinweis.

Die Filter arbeiten ohne JavaScript per GET: **Suche** (`q`, Name und Beschreibung), **Status** (`status=all|unlocked|locked|near`), **Spiel** (`game=<groupKey>` oder `game=__all__` für Allgemein), **Seltenheit** (`rarity=all|rare|common`) und **Sortierung** (`sort=default|rarest|newest|name`, innerhalb der Gruppen). Gesetzte Filter öffnen die passenden Gruppen und zeigen Trefferzahlen; ohne Filter sind die Gruppen zu. Eine Sortierung allein öffnet keine Gruppen und gilt nicht als Filter. Über `?erfolg=<id>` (nur freigeschaltete Erfolge) öffnet sich genau die Zielgruppe, die Karte wird markiert und fokussiert. Ist das Ziel durch Filter ausgeblendet, nennt die Seite den Grund und bietet „Filter zurücksetzen“; gesperrte oder unbekannte IDs öffnen nichts. Alte Links `profile.php?erfolg=<id>` (auch mit `u=`) leiten per 302 auf die Erfolgsseite um.

Die direkten Vitrinen-Knöpfe „In die Vitrine“ / „Aus Vitrine entfernen“ (`trophy_pick`) stehen jetzt an den freigeschalteten Karten der eigenen Erfolgsseite (nur mit gekaufter Vitrine). Das Profil-Formular und der Editor-Picker bleiben unverändert. Nach der Aktion leitet `profile.php` auf `achievements.php?erfolg=<id>#erfolg-<id>` um; die Meldung steht direkt in der Zielkarte, Fehler erscheinen oben im Erfolgsbereich. Die Helfer `achievement_rarest_unlocked()`, `achievement_user_summary()` und `achievement_friend_comparison()` stehen in `includes/achievements.php`. Die Seite nutzt die vorhandenen Karten-Styles und ergänzt `.ach-*`-Regeln für Kopf, Fortschritt, Seltenste, Vergleich, Filter und Profilkarte in `assets/css/style.css`.

Geprüft wird mit `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/achievements-page-test.php [URL]` (Zugriff, fremde Seite, Fehlerseite, Fortschritt, seltenste Erfolge, Freundesvergleich mit bestätigten und aktiven Freunden, alle Filter und Sortierungen, Kombinationen, leere Treffer, Sprungziele, Weiterleitungen, direkte Vitrinen-Auswahl samt CSRF und Fehlermeldung sowie kompaktes Profil) und im Browser in `scripts/profile-cosmetics-browser-test.php` (Karten, Fortschritt, Sprung von der Vitrinen-Kachel, Entfernen und Aufnehmen).

### Trophäen-Vitrine

Die Trophäen-Vitrine kauft man im Shop wie den Lieblingsspiel-Pin: **Trophäen-Vitrine** kostet 250 Punkte und geht ab Level 6, Platz 1 ist dabei. **Vitrine: Platz 2** kostet 600 Punkte ab Level 12 und braucht die Vitrine, **Vitrine: Platz 3** kostet 1.100 Punkte ab Level 20 und braucht Platz 2. Die Artikel sind einmalige Freischaltungen (`no_equip`) und werden nicht ausgerüstet; im Shop zeigen sie „Freigeschaltet“, und fehlt die Voraussetzung, heißt der Knopf „Braucht …“. Ohne Vitrine zeigt der Profil-Editor nur einen Hinweis mit Shop-Link, und die Erfolgsseite bietet keine Direktauswahl. Gesperrte Plätze stehen im Editor auch ohne freigeschaltete Erfolge: Sie nennen Preis und Mindestlevel, zeigen was fehlt („Noch 2 Level · noch 150 Punkte“ oder „Braucht zuerst: Vitrine: Platz 2“, solange der Knopf „Gesperrt“ heißt) und lassen sich dort direkt kaufen (Knopf `trophy_buy_slot` im Vitrinen-Formular, Beschriftung „Kaufen“; sonst deaktiviert mit „Gesperrt“, „Zu wenig Punkte“ oder „Braucht …“). Beim Kauf speichert der Server die mitgesendete Auswahl zuerst, damit ungespeicherte Änderungen erhalten bleiben. Der Kauf nutzt dieselbe Prüfung wie im Shop (`store_buy_entitlement()`) und führt mit der Meldung im Vitrinen-Abschnitt zurück in den Editor.

Das Einrichten der Vitrine belohnen drei Erfolge (`condition_type = trophy_showcase`): **Erste Trophäe** (`showcase_first`) für einen belegten Platz (+60 Punkte, +60 XP), **Zweite Trophäe** (`showcase_second`) für zwei belegte Plätze (+120 Punkte, +120 XP) und **Volle Vitrine** (`showcase_full`) für drei belegte Plätze (+250 Punkte, +250 XP). Es zählen nur eigene, freigeschaltete Erfolge auf gekauften Plätzen (`trophy_showcase_count()`). `trophy_showcase_save()` prüft nach jedem erfolgreichen Speichern die Erfolge (`check_achievements()`) und gibt neu freigeschaltete Erfolge zurück; die Meldung im Profil nennt sie zusätzlich („Neuer Erfolg: Erste Trophäe.“). Erfolge bleiben erhalten, wenn ein Platz später geleert wird. Die Migration `database/migrate-store_106-vitrine-achievements.sql` legt die drei Erfolge wiederholbar an und trägt die frühere Triumph-Vitrine für bereits freigeschaltete „Volle Vitrine“ historisch nach. Bestehende Vitrinen erhalten fehlende Vitrine-Erfolge sofort beim Öffnen des eigenen Profils (`trophy_showcase_sync_achievements()`, nur die Erfolge der belegten Plätze, ohne erneutes Speichern); sonst trägt sie spätestens der nächste Erfolgscheck nach dem Speichern oder nach einer Spielrunde nach. Gesperrte Erfolgskarten zeigen ihren Fortschritt als „X von 3 Plätzen“.

Mit der Vitrine steht zunächst 1 Platz zur Verfügung, mit Platz 2 und 3 bis zu drei feste Plätze. Die Vitrine ist öffentlich sichtbar und unabhängig vom Lieblingsspiel-Pin. Platz 1 steht links; die Kacheln zeigen ein großes Icon, den Namen, das Spiel (oder „Allgemein“), das Freischaltdatum und bei seltenen Erfolgen ein Abzeichen „Selten“. Im Tooltip und für Screenreader stehen Beschreibung und Seltenheit. Ein gelöschter Erfolg hinterlässt eine Lücke: Platz 2 und 3 rücken nicht nach. Ohne Auswahl bleibt der Bereich im Profilkopf ausgeblendet. Auf schmalen Bildschirmen (bis 720 px) stapeln sich die Kacheln mittig untereinander, höchstens 360 px breit, mit dem Symbol über Name, Spiel und Selten-Abzeichen.

Die Vitrine lässt sich mit einem **Vitrinen-Stil** einrahmen. Der Slot `trophy_style` („Vitrinen-Stil“) steht in `store_profile_slots()` direkt nach der Vitrine und liegt im Profil-Editor im Reiter **Vitrine** (sein Formular sendet `editor_tab=vitrine`, damit die Seite dort bleibt); die Stile liegen im Kosmetik-Katalog in `includes/store.php`. Acht Stile gibt es einzeln im Shop, jeweils mit Voraussetzung Trophäen-Vitrine: **Glas-Vitrine** (`vitrine_glass`, 450 P, Level 8), **Gold-Vitrine** (`vitrine_gold`, 1.400 P, Level 22), **Kristall-Vitrine** (`vitrine_crystal`, 1.900 P, Level 27), **Blüten-Vitrine** (`vitrine_sakura`, 2.000 P, Level 29), **Neon-Vitrine** (`vitrine_neon`, 2.400 P, Level 32), **Nordlicht-Vitrine** (`vitrine_aurora`, 2.800 P, Level 34), **Königs-Vitrine** (`vitrine_royal`, 3.000 P, Level 36) und **Triumph-Vitrine** (`vitrine_triumph`, 4.200 P, Level 46). Fehlt die Vitrine, heißt der Kaufknopf „Braucht Trophäen-Vitrine“. Dazu kommen drei exklusive Set-Stile, die nur in ihrem Set stecken und nicht einzeln käuflich sind: **Tiefsee-Vitrine** (`vitrine_deepsea`) im Tiefsee-Set, **Uhrwerk-Vitrine** (`vitrine_clockwork`) im Uhrwerk-Set und **Märchenwald-Vitrine** (`vitrine_fable`) im Märchenwald-Set. Die Set-Teile tragen `set_only`; die acht Einzelstile tragen `requires => trophy_showcase`, die Set-Stile stecken exklusiv im jeweiligen Set. Die drei Vitrine-Erfolge vergeben keine Stile mehr; alte Besitzstände aus den historischen Migrationen `database/migrate-store_105-vitrine-styles.sql` und `database/migrate-store_106-vitrine-achievements.sql` bleiben erhalten. Ein gekaufter Stil oder Set-Stil wird im Slot `trophy_style` ausgerüstet; im Editor wechselt man ihn im Abschnitt „Vitrinen-Stil“ und legt ihn mit „Standard“ ab. Die Klassen `vitrine-glass`, `vitrine-gold`, `vitrine-crystal`, `vitrine-sakura`, `vitrine-neon`, `vitrine-aurora`, `vitrine-royal`, `vitrine-triumph`, `vitrine-deepsea`, `vitrine-clockwork` und `vitrine-fable` sitzen an `section.profile-trophies` im Profilkopf und an `.pe-pv-trophies` in der Editor-Vorschau; `assets/css/style.css` gestaltet damit Rahmen, Kacheln, Symbole und Kicker. Shop-Karten, Editor-Kacheln und Inventar zeigen eine kompakte Vorschau aus drei Mini-Kacheln (`.vitrine-preview`). Die Live-Vorschau im Editor wechselt den Stil sofort (`data-preview-equip="trophy_style"`, `data-preview-class`, `data-preview-clear="trophy_style"`, Helfer `trophyClasses()` in `assets/js/profile-preview.js`).

Ein Klick auf eine Kachel führt auf `achievements.php` zur passenden Erfolgskarte: Der Link enthält `?erfolg=<id>#erfolg-<id>` (bei fremden Profilen zusätzlich `u=<name>`), der Server öffnet die Spielgruppe, markiert die Karte und hebt sie hervor. Das funktioniert auch für Gäste und ohne JavaScript; alte Profil-Links mit `profile.php?erfolg=<id>` leiten auf die Erfolgsseite um.

Im Profil-Editor stehen drei kompakte Platz-Kacheln: belegte mit Icon, Name, Spiel und Datum, leere mit „+ Erfolg wählen“, nicht gekaufte mit Schloss, Preis, Mindestlevel, Fehlbetrag und Kaufknopf. Die Kaufknöpfe liegen im Vitrinen-Formular und senden `trophy_buy_slot=<platz>` mit der aktuellen Auswahl; es gibt keine verschachtelten Formulare. Wer auf eine Kachel tippt (Link `profile.php?edit=1&trophy_slot=<platz>#trophy-vitrine`), öffnet darunter die Liste aller freigeschalteten Erfolge mit Icon, Beschreibung, Spiel, Freischaltdatum, Seltenheit und Suchfeld. Dazu kommen Schnellfilter **Alle**, **Selten** (nur seltene Erfolge) und **Neueste (30 Tage)** (in den letzten 30 Tagen freigeschaltet), ein Spiel-Filter („Alle Spiele“ oder ein Spiel) sowie die Sortierung **Standard**, **Seltenste zuerst** (kleinster Spieleranteil), **Neueste zuerst**, **Älteste zuerst** und **Name A–Z**. Die Sortierung ordnet die Erfolge innerhalb jeder Spielgruppe; die Gruppenzähler zeigen die sichtbaren Treffer. Jede Karte hat genau einen Knopf: Im geöffneten Platz heißt er „Entfernen“, steht der Erfolg auf einem anderen Platz, ist er gesperrt („Belegt Platz N“), sonst heißt er „In Platz N legen“ und ersetzt den bisherigen Erfolg auf diesem Platz. Einsetzen schließt die Liste und setzt den Fokus zurück auf die Kachel, Entfernen lässt die Liste offen und den Platz leer. Escape oder „Schließen“ verwerfen nichts und setzen Suche, Filter und Sortierung zurück. Gespeichert wird mit „Vitrine speichern“. Das Skript `assets/js/trophy-picker.js` pflegt Kacheln, verborgene Felder, Zähler, Knöpfe, Filter, Sortierung und Meldungen sofort; ohne JavaScript senden die Kartenknöpfe `trophy_action` (`pick:<platz>:<id>`, `remove:<platz>`) an den Server, der die Aktion auf die gespeicherten Plätze anwendet und speichert.

Auf der eigenen Erfolgsseite (`achievements.php`) steht an jeder freigeschalteten Erfolgskarte direkt „In die Vitrine“ oder „Aus Vitrine entfernen“ (Aktion `trophy_pick` mit `op=add|remove`). Aufnehmen belegt den ersten freien gekauften Platz; Entfernen hinterlässt eine Lücke, die anderen Plätze rücken nicht nach. Bei voller Vitrine verweist die Meldung auf weitere Plätze im Shop, bei drei Plätzen auf das Entfernen eines Erfolgs. Nach dem Klick kehrt die Seite zur Zielkarte zurück und zeigt die Meldung direkt in dieser Erfolgskarte; bei Fehlern steht sie oben im Erfolgsbereich. Der Link „Vitrine bearbeiten“ öffnet den Editor am Vitrinen-Abschnitt. Die Erfolgs-Icons stehen auf jeder Erfolgskarte der Erfolgsseite (Emoji aus `achievements.icon`, sonst Pokal oder Schloss).

Die Seltenheit zeigt „X von Y Spielern“ auf den Erfolgskarten der Erfolgsseite und im Editor; die Vitrinen-Kachel im Profilkopf zeigt bei seltenen Erfolgen das Abzeichen „Selten“ und die Zahlen im Tooltip und Screenreader-Text. Grundlage sind aktive Spielkonten ohne Testkennzeichen (`users.is_active = 1 AND is_test = 0`); gezählt werden Konten mit Freischaltung. Als selten gilt ein Erfolg ab 20 Konten und höchstens 10 % ohne Aufrunden (`ACHIEVEMENT_RARITY_MIN_PLAYERS`, `ACHIEVEMENT_RARE_MAX_PERCENT`). Die Zahlen kommen aus einer Gruppenabfrage über `user_achievements` und werden einmal pro Seitenaufruf geladen.

Die Tabelle `user_trophy_showcase` speichert `user_id`, `achievement_id` und `position` (fester Platz 1–3, Lücken erlaubt). Primärschlüssel `(user_id, position)` und ein eindeutiger Schlüssel auf `(user_id, achievement_id)` verhindern Doppelbelegungen. Der zusammengesetzte Fremdschlüssel auf `user_achievements (user_id, achievement_id)` mit `ON DELETE CASCADE` sorgt dafür, dass nur freigeschaltete Erfolge in der Vitrine stehen und Einträge beim Entfernen einer Freischaltung, eines Erfolgs oder des Kontos automatisch verschwinden. Die Migration `database/migrate-trophy-showcase.sql` ist wiederholbar; `database/database.sql` und `check.php` enthalten die Tabelle. Die Helfer `trophy_showcase_owned_slots()` (0 = nicht gekauft, sonst 1–3), `trophy_showcase_slots()`, `trophy_showcase_ids()`, `trophy_showcase_count()`, `trophy_showcase_sync_achievements()`, `trophy_showcase_items()`, `trophy_showcase_save()`, `trophy_showcase_apply_action()`, `trophy_showcase_pick()`, `achievement_unlocked_notice()`, `achievement_rarity_stats()` und `achievement_rarity()` stehen in `includes/achievements.php`; gespeichert wird nur mit CSRF-Schutz und nach Prüfung auf gekaufte Plätze und eigene, freigeschaltete Erfolge. Fehlt die Tabelle, zeigt das Profil keine Vitrine und das Speichern meldet einen Hinweis.

Wer die Vitrine sehen darf, steht unabhängig vom Inventar in `users.showcase_visibility` (Migration `database/migrate-profile-showcase-visibility.sql`, wiederholbar; `database/database.sql` und `check.php` enthalten die Spalte): `all` zeigt Trophäen-Vitrine und Mini-Vitrine allen Besuchern einschließlich Gästen, `friends` nur bestätigten Freunden. Besitzer und Admins sehen die Vitrine immer. In den Einstellungen schaltet die eigene Karte **Vitrine-Sichtbarkeit** (`#vitrine-sichtbarkeit`) mit dem Schalter **Vitrine nur für Freunde** zwischen beiden Werten um; die POST-Aktion `showcase_visibility` prüft CSRF und erlaubt nur `''` (all) oder `friends`. Ist die Spalte nicht migriert, zeigt die Karte einen Hinweis. Das Profil blendet bei `friends` die Trophäen-Vitrine für Gäste und Nicht-Freunde aus (Erfolge und Inventar bleiben unverändert); im Reiter **Vitrine** und unter **Konto** steht die aktuelle Sichtbarkeit samt Link auf `settings.php#vitrine-sichtbarkeit`. Die Helfer `showcase_visibility_ready()`, `showcase_visibility()` und `showcase_visibility_allows()` stehen in `includes/achievements.php`; Profil und Mini-Vitrine nutzen dieselbe Regel.

Geprüft wird mit `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/trophy-showcase-test.php [URL]` (Migration, Schema, Kauf im Shop mit Level und Voraussetzung, Direktkauf im Editor samt Fehlbeträgen und Fehlerfällen, feste Plätze ohne Nachrücken, Aktionen, seltene Regeln, Kaskaden, HTTP, Editor mit Platz-Kacheln, Filtern, Sortierung und Erfolgsliste, Icons und Anzeige sowie Vitrinen-Stile im Profilkopf, in der Vorschau und im Editor, drei Vitrine-Erfolge samt Punkten, XP, Fortschritt, Meldung und Nachholen für bestehende Vitrinen beim Profilaufruf, ohne Kosmetik-Belohnung), mit `scripts/store-test.php` (Vitrinen-Stil-Slot, Katalog mit Einzel- und Set-Stilen, Kauf mit Voraussetzung, historische Nachvergabemigrationen und Erhalt alter Stile) und `bun scripts/profile-preview-js-selftest.mjs` (auch `trophyClasses()`), mit `bun scripts/trophy-picker-js-selftest.mjs` (Regeln, Suche, Filter und Sortierung des Editorskripts) und im Browser in `scripts/profile-cosmetics-browser-test.php` (Darstellung im Profilkopf, Ebene über der Deko, 320 px, Editor mit Platz-Kacheln, Erfolgsliste, Suche, Filtern, Sortierung, Direktkauf im Browser, Einsetzen/Entfernen ohne Nachrücken, Schließen, Sprung zur Erfolgskarte und Live-Wechsel des Vitrinen-Stils). Alle genannten Testwege laufen im Gesamttest `scripts/test-all.php` mit.

### Mini-Vitrine außerhalb des Profils

Die gewählten Erfolge aus der Trophäen-Vitrine erscheinen als **Mini-Vitrine** neben dem Namen – in der Rangliste (Global, 7 Tage, Pro Spiel und Freunde), auf der Startseite, in der Tagesrangliste, in der Freundesliste samt Spielersuche und Einladungen sowie im 1v1 (Lobby, Spielerleiste, Navbar-Banner der laufenden Partie, Spielwahl und Ergebnisdialog). Angezeigt werden höchstens drei Erfolgs-Icons in Platz-Reihenfolge und nur von gekauften Plätzen; Spieler ohne Vitrine oder ohne freigeschaltete Auswahl bekommen keine Icons. Jedes Icon ist ein Link auf die Erfolgsseite mit Sprungziel (`achievements.php?u=<name>&erfolg=<id>#erfolg-<id>`); Tooltip und `aria-label` nennen „Erfolg: Name – Beschreibung · Zur Erfolgsseite von @<name>“.

Die Helfer stehen in `includes/achievements.php`: `mini_showcase_for_users()` lädt die Auswahl mehrerer Spieler gebündelt (Vitrine, Sichtbarkeit sowie bei Bedarf Rolle und Freundschaft) und filtert Spieler mit `showcase_visibility = friends` heraus, wenn der Betrachter weder der Besitzer noch bestätigter Freund noch Admin ist (Gäste sehen nur `all`); alle Aufrufer übergeben dafür die Betrachter-ID (`null` für Gäste), `mini_showcase_payload()` baut Icon, Hinweistext und Link zur Erfolgsseite für die APIs, `mini_showcase_html()` liefert das Markup für die serverseitigen Seiten. `assets/js/platform.js` (`Platform.miniShowcaseHtml`) rendert dieselben Icons für Freundesliste, 1v1-Lobbys, Spielerleisten, Partie-Banner, Spielwahl und Ergebnisdialoge (dort über `subtitleHtml` und `valueHtml` in `assets/js/game-result.js`). Die Daten kommen in `api/friends.php` (`public_user`), `api/invites.php` (`inv_user`, Listen, Poll und Spielwahl `pick`) und `api/match.php` (`match_public_user`) als Feld `mini_showcase` mit; die Styles `.mini-vitrine`, `.mini-vitrine-item` und `.mini-vitrine-icon` stehen in `assets/css/style.css`. Bei schmalen Bildschirmen bleiben die Icons sichtbar und die Zeilen umbrechen ohne horizontalen Überlauf.

Geprüft wird mit `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/mini-showcase-test.php [URL]` (gebündeltes Laden, gekaufte Plätze, höchstens drei Einträge, Icon-Fallback, Escaping, Hinweistext, Link zur Erfolgsseite, Ranglisten, Startseite, Tagesrangliste, Freundes-API, Einladungen, Spielwahl-API, Partie-API und Poll-Banner sowie Schalter, CSRF, Freunde-/Admin-Sichtbarkeit in Profil, Vorschau-Hinweis, Ranglisten und APIs) und im Browser mit `scripts/mini-showcase-browser-test.php` (Rangliste, Link zur Erfolgsseite mit Klick, Navbar-Banner, Freundesliste, 1v1-Spielwahl, 1v1 Tic-Tac-Toe und Schach samt Ergebnisdialog, jeweils 320-px-Überlaufprüfung, dazu Schalter in den Einstellungen, Hinweis in der Editor-Vorschau samt 320-px-Prüfung und Gäste-Sicht bei Freunde-Vitrine). Beide laufen im Gesamttest `scripts/test-all.php` mit.

### Titel und Namenseffekt außerhalb des Profils

Der ausgerüstete **Titel** und der **Namenseffekt** erscheinen zusammen mit der Mini-Vitrine am Spielernamen – in der Rangliste (Global, 7 Tage, Pro Spiel und Freunde), auf der Startseite, in der Tagesrangliste, im Erfolgs-Freundesvergleich, in der Freundesliste samt Spielersuche und Einladungen, in der Freundeskarte des eigenen Profils sowie im 1v1 (Lobby, Spielerleiste, Statuszeile, Navbar-Banner der laufenden Partie, Spielwahl und Ergebnisdialog). Es ist kein neuer Shop-Artikel: Sichtbar wird nur, was als Kosmetik gekauft und ausgerüstet ist. Der Titel steht als Chip `.user-title` hinter dem Namen und vor der Mini-Vitrine, der Namenseffekt liegt als Klasse `name-effect-*` auf einem inneren `<span>` um den Namen. Spieler ohne Ausrüstung behalten die schlichte Darstellung.

Die Helfer stehen in `includes/store.php`: `store_name_cosmetics_for_users()` lädt Titel und Namenseffekt mehrerer Spieler gebündelt (nur Katalogwerte, deren Slot zu `title` bzw. `name_effect` passt, und nur gültige Effektklassen `name-effect-*`; Spieler ohne Ausrüstung fehlen im Ergebnis), `store_name_effect_class()`, `store_user_name_html()`, `store_user_title_html()` und `store_attach_name_cosmetics()` ergänzen die Felder `title` und `name_effect` an Zeilen (wahlweise über `user_id`). Die Daten kommen in `api/friends.php` (`public_user`), `api/invites.php` (`inv_user`, Listen, Poll, Spielwahl `pick` und `list_active_matches.opponent`) und `api/match.php` (`match_public_user`) mit; `assets/js/platform.js` (`Platform.nameEffectClass`, `Platform.userNameHtml`, `Platform.titleChipHtml`) rendert sie in Freundesliste, 1v1-Lobbys, Spielerleisten, Partie-Banner, Spielwahl und Ergebnisdialogen (auch in `games/chess/versus.js`). Die Titel- und Effekt-Regeln stehen global in `assets/css/style.css` (nicht in `assets/css/cosmetics.css`, das nur Profil und Shop laden), damit sie auf allen Seiten wirken; im ruhigen Modus werden die Verlaufs-Namenseffekte zu klarem Text, und `prefers-reduced-motion: reduce` sowie `.reduce-motion` stoppen alle Namenseffekt-Animationen global. Bei schmalen Bildschirmen bleiben Titel und Icons sichtbar und die Zeilen umbrechen ohne horizontalen Überlauf; im Ergebnisdialog werden Titel-Chip und Icons unter 560 px kompakter gesetzt, damit beides bei 320 px neben dem Namen bleibt.

Geprüft wird mit `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/name-cosmetics-test.php [URL]` (gebündeltes Laden, Slot- und Katalogprüfung, Teilausrüstung, Escaping, HTML-Helfer, globale Styles, Ruhiger Modus, reduzierte Bewegung, Ranglisten, Startseite, Tagesrangliste, Erfolgs-Freundesvergleich, Freundeskarte im eigenen Profil, Freundes- und 1v1-APIs) und im Browser mit `scripts/mini-showcase-browser-test.php` (Titel-Chip und Namenseffekt in Rangliste, Navbar-Banner, Freundesliste, 1v1-Spielwahl, Tic-Tac-Toe und Schach samt Ergebnisdialog, jeweils 320 px). Beide laufen im Gesamttest `scripts/test-all.php` mit.

### Erfolgsfortschritt

Gesperrte Erfolge zeigen auf der Erfolgsseite und in der Spielleiste auf Spielseiten ihren aktuellen Stand, sofern ein Zähler vorhanden ist: „7 von 10 Siegen“, „Level 22 von 25“, „Bestwert 18 von 25“, „Insgesamt 125 von 500“, „4 von 25 Runden“ oder „2 von 4 Boss-Zielen“ mit Balken. Ab 75 % des Ziels (3 von 4) markiert die Anzeige das Ziel mit „Fast geschafft“, einem gelben Balken und einem Amber-Rahmen an der Karte; im Tooltip steht dann „Fast geschafft · Level 22 von 25“ statt „Noch gesperrt“. Ziele mit 0 Fortschritt, Bedingungen ohne Zähler (z. B. `record_break`) und freigeschaltete Erfolge zeigen keinen Balken. Gäste sehen in der Spielleiste weiterhin nur den Anmeldehinweis.

Die Berechnung liegt in `includes/achievements.php`: `achievement_progress_raw()` zählt dieselben Werte wie `eval_achievement_condition()` (Statistiken, Spielsiege, Schwer-Siege, Runden, Flaggen, Bestwerte, 2048-Kachel, Boss-Siege, Boss-Bestwert, Varianten, Summen, Stufen, Daily-Erfolge, Boss-Ziele, belegte Vitrine-Plätze) und cached je Benutzer und Bedingung einmal pro Request; die Spielwerte kommen gesammelt in drei Abfragen je Benutzer (`achievement_progress_game_stats()`). `achievement_progress()` klemmt den Stand auf 0 bis Ziel, berechnet Prozent und `near` (ab 75 %) und baut den Text; `achievement_progress_html()` liefert die Anzeige. Die Erfolgskarten in `achievements.php`, die kompakte Profilkarte in `profile.php` und die Spielleiste (`achievement_strip()`) nutzen dieselben Helfer, daher gibt es keine neue Migration. `scripts/achievement-progress-test.php` prüft Texte, Schwellen, alle 137 Bedingungen gegen `eval_achievement_condition()`, die Erfolgskarten auf der Erfolgsseite und die Spielleiste (angemeldet und als Gast); der Profil-Browser-Test prüft zusätzlich Balken, Markierung, berechnete Farben und die Spielleiste auf einer Spielseite im Browser.

### Kosmetik-Inventar im Profil

Das eigene Profil zeigt die schreibgeschützte Karte **Mein Inventar** standardmäßig eingeklappt: In der Zusammenfassung stehen Artikelzahl, **Sichtbar für: Alle** oder **Sichtbar für: Nur Freunde** und „Anzeigen“. Aufgeklappt erscheinen der Hinweis zur Sichtbarkeit mit Link auf die Einstellungen und die gruppierte Artikelliste; das Auf- und Zuklappen braucht kein JavaScript. Fremde Profile zeigen unter **Kosmetik & Inventar** die ausgerüsteten Artikel und alle Kosmetik-Freischaltungen, gruppiert nach „Profil & Extras“ und Spiel. Die Sichtbarkeit steht in `users.inventory_visibility` (Migration `migrate-profile-inventory-visibility.sql`): `all` zeigt das Inventar allen Besuchern einschließlich Gästen, `friends` nur bestätigten Freunden. Admins sehen es immer und können auf dem fremden Profil Artikel hinzufügen oder entfernen; die Admin-Auswahl kennzeichnet verdiente Artikel mit „(verdient)“, nur im Set enthaltene mit „(nur im Set)“ und nicht im Verkauf befindliche mit „(nicht im Verkauf)“ und lässt sich per Suchfeld filtern. Nach einer Änderung bleibt der Verwaltungsbereich geöffnet und die aktive Suche erhalten. Die beiden Entfernen-Knöpfe eines ausgerüsteten Artikels haben unterschiedliche Screenreader-Beschriftungen für „Aktuell ausgerüstet“ und „Inventarliste“. Jede Änderung läuft über `admin_audit_action()` und steht als `inventory_add`/`inventory_remove`/`inventory_restore` im Admin-Protokoll. Das Hinzufügen rüstet nichts aus und bucht keine Punkte. Vor dem Entfernen fragt das Profil nach; das Protokoll hält Preis und Kaufdatum fest. Ein Undo-Knopf direkt nach dem Entfernen stellt den Artikel mit Preis, Kaufdatum und alter Ausrüstung wieder her und protokolliert das als `inventory_restore`. Beim Entfernen wird die Ausrüstung mitgelöscht; eine ausgerüstete Avatarfarbe fällt auf den Standard zurück. Das Inventar umfasst nur Kosmetik – Premium-Spiele, Boss-Modi und Tipp-Marken bleiben außen vor. Die Nutzerdetails im Admin zeigen die letzten 10 Änderungen in der Karte **Inventar-Verlauf**.

## Spiele-Einstellungen

Unter **Admin → 🎮 Spiele** wählst du ein Spiel aus. Bisher hat nur Wörtle Einstellungen: die Wortliste.

- **Hinzufügen:** genau fünf Zeichen, nur `a–z` sowie `ä`, `ö` und `ü`. Großbuchstaben werden klein gespeichert. Duplikate, falsche Längen, Ziffern und andere Sonderzeichen lehnt die Seite ab.
- **Übersicht:** Die Wortliste steht als kompakte, scrollbare Kachelansicht mit Suche auf der Seite. Jedes Wort hat einen kleinen Entfernen-Knopf; mindestens ein Wort muss bleiben. Die Suche bleibt beim Hinzufügen und Entfernen erhalten. Jede Änderung läuft mit CSRF und in einer Transaktion mit dem Admin-Protokoll. Die letzten fünf Wortänderungen stehen oben vor der Liste, alle im Reiter Nutzer unter „Letzte Admin-Aktionen“.
- **Reihenfolge:** Der Startbestand aus `includes/wordle.php` wird beim ersten Zugriff einmalig nach `wordle_words` übernommen und behält seine Reihenfolge. Neue Wörter kommen ans Ende. Danach ist die Tabelle maßgeblich; die Codeliste dient nur noch als Fallback ohne Migration.
- **Umlaute im Spiel:** Die Bildschirmtastatur folgt dem deutschen QWERTZ-Layout: `ü` rechts neben `p`, `ö` und `ä` rechts neben `l`. Auch die physische Tastatur und Großbuchstaben funktionieren. Muster und Längenprüfung arbeiten mit `mbstring`, Umlaute zählen als ein Zeichen.
- **Feste Lösung:** Beim Rundenstart wird die Lösung im Session-Zustand gespeichert. Eine Listenänderung beeinflusst laufende Runden nicht. Das Tagesrätsel schreibt sein Wort in `wordle_daily_words` fest, damit alle Spieler desselben Tages dasselbe Wort behalten.
- **Einrichtung:** `database/migrate-wordle-admin.sql` legt `wordle_words` und `wordle_daily_words` an (`php scripts/migrate.php`). Frische Installationen erhalten beide Tabellen über `database/database.sql`; die Wörter werden beim ersten Zugriff befüllt.
- **Wörtle-Belohnung:** Gelöst in 1–6 Versuchen gibt es 120/100/84/68/52/40 Punkte, nicht gelöst 10 Punkte. Die XP entsprechen der Hälfte der Punkte (aufgerundet): 60/50/42/34/26/20 bzw. 5 XP. Eine Mindestdauer gibt es nicht: Lösung und Vermutungen liegen auf dem Server, deshalb zählt auch ein Treffer im ersten Versuch nach wenigen Sekunden.

## Ruhiger Modus / Hoher Kontrast

Der **Ruhige Modus (Hoher Kontrast)** ist eine kostenlose Komfort-Option für alle, kein Shop-Artikel und nicht pro Spiel wählbar. Für angemeldete Konten schaltet die Karte **Darstellung** (`#darstellung`, Abzeichen „Komfort“) die Option mit der Checkbox `calm_mode` und der POST-Aktion `calm_mode` ein oder aus; die Spiele-Standard-Karte mit „Animationen kürzen“ bleibt unberührt. Gespeichert wird in `users.calm_mode` (`TINYINT(1)`, Standard 0; Migration `database/migrate-calm-mode.sql`, wiederholbar; `database/database.sql` und `check.php` enthalten die Spalte). Die Helfer `comfort_calm_mode_ready()` und `comfort_calm_mode_enabled()` stehen in `includes/comfort.php`. Gäste schalten denselben Modus über den Knopf **Ruhiger Modus** in der Fußzeile (`[data-calm-toggle]`) lokal im Browser; `assets/js/platform.js` setzt dort `html.calm-mode` beim Laden sofort aus `localStorage` (`nexus_calm_mode_v1`) und bietet dafür `Platform.calmMode()` und `Platform.setCalmMode(on)`.

Ist die Option aktiv, setzt `includes/header.php` für Konten serverseitig die Klasse `html.calm-mode` auf jeder Seite (auch auf Spielseiten zusammen mit `reduce-motion`) und ändert die Theme-Farbe auf `#0a0b0e`. `assets/css/style.css` erhöht die Kontraste: dunklere Flächen (`--bg: #0a0b0e`, `--surface: #15181e`, `--surface-3: #262b35`), hellere Texte (`--text: #ffffff`, `--text-dim: #dde1e8`, `--muted: #b9c0cc`), kräftigere Rahmen (`--border: #6c7787`, `--border-strong: #b6c0ce`), hellere Akzente, einen weißen 3-px-Fokusring mit 2 px Abstand und dunkler Außenkante (auch auf hellen Spielbrettern sichtbar), weiße Rahmen an Eingaben und kräftigere Alarm-Ränder. Namenseffekte mit Verlaufsschrift werden zu klarem, animierungsfreiem Text. `assets/css/cosmetics.css` blendet die Hintergrundbilder der gemalten Themes, die Deko-Ebene, den Profil-Banner, die Rosen-Dekoration und die Bildflächen der Theme-, Deko- und Banner-Vorschauen in Shop, Inventar und Profil-Editor aus (Deko- und Banner-Vorschauen zeigen „Ohne Bild“); Profilkarten werden zur ruhigen Fläche mit kräftigem Rahmen. Die Kontrastwerte erreichen mindestens 7:1 für Text und Akzente sowie 3:1 für Rahmen – auch auf der hellsten Fläche `--surface-3`.

Geprüft wird mit `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/calm-mode-test.php [URL]` (Migration, Helfer, Kontrastwerte und CSS-Vertrag, kein Shop-Artikel, Einstellungs-Karte, CSRF, Flash, Weiterleitung, Klassen auf Profil/Start/Shop/Spielseiten mit und ohne reduzierte Animationen, Gäste-Schalter, Aus- und Einschalten) und `scripts/calm-mode-browser-test.php [URL]` (echter Chrome: Gast-Schalter samt localStorage und Spielseite, Einschalten über die Karte, berechnete Farben, Rahmen, Fokusring und Namenseffekt, bildloses Profil samt Editor-Vorschau, 320 px ohne Überlauf, Ausschalten stellt Bild und Deko wieder her). Beide stehen in `scripts/test-all.php`.

## Zeitzone

Seit der Umstellung in `includes/init.php` läuft PHP auf `Europe/Berlin`; `includes/database.php` gibt den aktuellen Offset an MySQL weiter, damit `time()` und `NOW()` dieselbe Uhr benutzen. Vorher lief PHP in UTC, also eine Stunde (in der Sommerzeit zwei) hinter der Ortszeit.

Alle Zeitstempel, die **vor** dieser Umstellung geschrieben wurden, stehen deshalb in UTC, alle späteren in Ortszeit. Eine Angleichung der Altdaten ist nicht nötig: Die Auswertungen arbeiten mit Zeitfenstern und Differenzen, nicht mit Absolutwerten. Der Unterschied zeigt sich nur einmalig an Tagesgrenzen – Abschlüsse zwischen 00:00 und 01:00 Ortszeit (Sommerzeit: 02:00), die noch unter UTC gebucht wurden, zählen zum Vortag. Das kann eine Daily-Serie einmal abreißen lassen oder einen Quest-Zeitraum um einen Tag verschieben. Nachträglich „+1 Stunde“ wäre falsch, weil Zeilen aus der Sommerzeit +2 Stunden bräuchten.

## Projektstruktur

```text
.
├── admin/          Admin-Bereich (Übersicht, Nutzer, Analyse)
├── api/            JSON-Endpunkte für Spiele, Daily, Freunde und Einladungen
├── assets/         CSS, JavaScript, Icons und PWA-Grafiken
├── database/       Kompletter SQL-Dump und Migrationen
├── games/          Die achtzehn Spiele (PHP, JavaScript, CSS)
├── includes/       Bootstrap, Konfiguration, Auth, Scoring, Achievements
├── storage/        Logs und Uploads (nicht öffentlich)
├── index.php       Startseite
├── games.php       Spieleübersicht
├── dashboard.php   Persönliches Dashboard
├── daily.php       Tägliche Challenge
├── leaderboard.php Ranglisten
├── friends.php     Freundesystem
├── profile.php     Profile und Erfolge
├── settings.php    Konto-Einstellungen (Name, E-Mail, Passwort, Newsletter)
├── check.php       Installations- und Systemprüfung
└── sw.js           Service Worker
```

## Kontakt

- Das öffentliche Kontaktformular liegt unter `kontakt.php`. Gäste und angemeldete Nutzer können direkt eine Anfrage senden. Angemeldete Nutzer bekommen Name und E-Mail vorbefüllt.
- Anfragen werden in `contact_requests` gespeichert und im Admin-Bereich unter `admin/kontakt.php` angezeigt. Der Tab zeigt neue Anfragen mit Zähler; Öffnen markiert sie als gelesen, danach kann der Admin sie als erledigt markieren, wieder öffnen oder löschen. Antworten laufen über den `mailto:`-Link des Absenders.
- Das Formular prüft alle Angaben serverseitig, nutzt CSRF, einen Honeypot, eine Mindestzeit und ein Limit von drei Anfragen pro Stunde bzw. einer pro Minute pro IP-Hash. Die Best-Effort-Mail an `info@duopen.de` enthält nur die Anfrage-ID und den Admin-Link, keine Kontaktdaten oder Nachricht; die Anfrage bleibt auch bei einem Mailfehler gespeichert.
- Die IP wird nur als SHA-256-Hash gespeichert. Der Hash wird nach 30 Tagen geleert, erledigte Anfragen werden nach 180 Tagen gelöscht, nicht erledigte spätestens nach 365 Tagen. Das Aufräumen läuft zusätzlich über `php scripts/contact-cleanup.php` (z. B. täglich per Plesk-Cron).
- Nach dem Deploy `php scripts/migrate.php` ausführen. Der Ablauf wird mit `NEXUS_TEST_DB=1 php scripts/contact-test.php [URL]` geprüft und läuft im Gesamttest mit.

## Wartung

### Tägliches Aufräumen (Cron)

Interne Admin-Notizen werden 180 Tage nach der Aktion geleert. Ohne Cron passiert das nur, wenn in dieser Zeit ein Admin die Nutzerverwaltung öffnet. Richte deshalb eine tägliche Aufgabe ein.

**Plesk:** Websites & Domains → Geplante Aufgaben → Aufgabe hinzufügen. Ausführung „täglich“ um 03:15, Befehl:

```bash
/opt/plesk/php/8.3/bin/php scripts/admin-log-cleanup.php >> storage/logs/admin-log-cleanup.log 2>&1
```

**Linux mit cron.d:** Die Vorlage `deploy/cron/nexus-cleanup` anpassen (Pfad, Benutzer, PHP-Binary) und als root installieren:

```bash
sudo install -m 644 deploy/cron/nexus-cleanup /etc/cron.d/nexus-cleanup
```

Der Lauf leert nur den Notiztext; der Protokolleintrag bleibt als Nachweis erhalten. Jeder Lauf schreibt eine Zeile in `storage/logs/admin-log-cleanup.log`, auch wenn keine Notiz fällig war; Fehler stehen dort ebenfalls. Manuell prüfen:

```bash
php scripts/admin-log-cleanup.php
```

Die Admin-Seiten prüfen den Stand zusätzlich höchstens einmal pro Sitzung. Der Cron ist trotzdem nötig, damit die 180-Tage-Zusage ohne Admin-Aufrufe gilt.

## Sicherheit

- `includes/config.php` niemals committen oder weitergeben.
- Im Live-Betrieb ausschließlich HTTPS verwenden.
- Den ersten Admin-Account sofort mit einem starken Passwort sichern.
- Regelmäßig Datenbank und Dateien sichern.
- PHP und MySQL aktuell halten.
- Die Zugriffssperren für `includes/`, `storage/` und `database/` auch bei Nginx einrichten.
- Analyse-Daten werden nur nach ausdrücklicher Einwilligung erfasst.

## Drittanbieter

- **Stockfish** (Schach-Engine) liegt unter `games/chess/engine/` und steht unter der GNU General Public License v3. Der Lizenztext befindet sich in `games/chess/engine/COPYING.txt`.

## Status

- Aktuelle Version: 1.20.4
- Die Tägliche Challenge läuft für acht Spiele: Blockfill (drei Level, Wertung nach serverseitiger Zeit), Kronendoku und Gleiswerk (je drei Rätsel, schnellste Serverzeit), Flattervogel (meiste Röhren, Premium), Stack Tower (meiste Blöcke), Schlange (meistes Futter), Wörtle (wenigste Versuche) sowie Vier gewinnt (gleiche KI-Stufe, Sieg mit der schnellsten Zeit; die Tagesrangliste zeigt Ergebnis und Siegzeit statt Punkte). Sudoku ist nicht mehr Teil der Täglichen Challenge.
- Geprüft wird zweistufig: `check.php` prüft die Installation, und `NEXUS_TEST_DB=1 php scripts/smoke.php [URL]` spielt gegen einen laufenden Server die Kernabläufe durch (zwei Logins, Wörtle-Wertung, Daily-Runde, 1v1 in Tic-Tac-Toe, Vier gewinnt und Schach bis zum Sieg, Login-Aufräumen samt aktiver Sperre, Abbruch- und Mindestpunkt-Regel) und löscht seine Testkonten selbst wieder. Für Gleiswerk kommen echte CDP-Browserprüfungen hinzu: ein gebogenes Gäste-Rätsel wird per Maus-Drag und per schnellem Tippen gelöst, eine echte Drei-Rätsel-Daily-Runde startet über `?daily=1`, löst alle drei Rätsel per Pointer-Drag und vergleicht den doppelten Abschluss, und eine serverseitige Level-60-Runde wird zweimal abgeschlossen; der zweite Ergebnisdialog muss jeweils dem ersten entsprechen. Alles darüber hinaus wird manuell im Browser getestet.
- Der CI-Job importiert `database/database.sql` in eine leere MariaDB und prüft den Frischimport direkt danach mit `php scripts/check-store-schema.php` (Tabelle, Spalten, Primär- und Fremdschlüssel der Shop-Einstellungen).
- Die Workflow-Dateien prüft der separate Lint-Workflow `.github/workflows/lint.yml` mit actionlint. Lokal erledigt das `php scripts/check-workflows.php`; der Pre-Push-Hook `.githooks/pre-push` prüft die Workflow-Dateien der tatsächlich gepushten Commits, sobald `core.hooksPath` auf `.githooks` zeigt.
- Interne Sprungmarken prüft `php scripts/anchor-check.php` ohne Server und Datenbank: Er sammelt die `#...`-Ziele aus `href`-, `url()`-, `redirect()`- und Newsletter-Links und stellt sicher, dass die jeweilige Zieldatei die passende ID enthält. Der Test läuft im Gesamtlauf mit.
- Den Hinweis auf eine gefährdete Tages-Serie prüfen `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/daily-streak-warning-test.php [URL]` (Bedingungen, laufender Versuch, HTTP-Anzeige auf Profil, Spieleübersicht, Startseite und Rangliste, Navigations-Pill auf Spielseiten, Ausblenden auf der Daily-Seite, für Gäste und nach dem heutigen Abschluss sowie verfallene Serien: `daily_streak()` liefert 0, die längste Serie bleibt erhalten und Profil, Spieleübersicht, Daily-Seite, API sowie globale und Freundes-Rangliste zeigen die alte Serie nicht mehr als aktuell) und `scripts/daily-streak-warning-browser-test.php [URL]` (echter Chrome: Banner, Countdown auf Profil und Startseite, fester Pill beim Scrollen, Links, 320-px-Überlauf und Ablauf um Mitternacht). Beide stehen in `scripts/test-all.php`.
- Die Spiele-Bibliothek prüfen `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/games-library-test.php [URL]` (Umschalter „Meine Spiele“ und Hinweis nur für angemeldete Konten, eigene Runden je Kachel, Lieblingsspiel aus ausgerüstetem Pin mit Abzeichen, automatischer Pin als Lieblingsspiel, kein Lieblingsspiel ohne ausgerüsteten Pin, Kategorie-Zähler mit Katalogstand) und `scripts/games-library-browser-test.php [URL]` (echter Chrome: „Meine Spiele“ heftet das Lieblingsspiel oben an, sortiert nach eigenen Runden, blendet selten gespielte aus, Zähler, Kategorie-Filter und Suche, Rückkehr zu Kategorie und Beliebteste, 320 px ohne Überlauf und leerer Zustand). Beide stehen in `scripts/test-all.php`.
- Das eigene Dashboard prüfen `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/dashboard-layout-test.php [URL]` (wiederholbare Migration, Standard- und Normalisierungsreihenfolge, vier Karten in gespeicherter Reihenfolge, Anordnen-Panel mit Grenzknöpfen, Verschieben samt CSRF/Fehlern, Lieblingsspiele mit/ohne Pin, Freunde und offene Anfragen, leere Zustände, Gäste und fremde Profile) und `scripts/dashboard-layout-browser-test.php [URL]` (echter Chrome: Panel öffnen, „Freunde“ dreimal nach oben schieben, Meldung im Panel, Reload, 320 px ohne Überlauf). Beide stehen in `scripts/test-all.php`.
- Quest-Rotation und Login-Geschenk prüft `NEXUS_TEST_DB=1 php scripts/quests-test.php` ohne HTTP: feste und rotierende Ziele über mehrere Tage/Wochen, `points_earned`, Tages- und Wochenmetriken, feste Geschenk-Belohnung ohne Serie, Doppelabholung und das Ablehnen inaktiver Ziele. Der Test räumt seine Konten selbst ab.
- Den ruhigen Modus prüfen `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/calm-mode-test.php [URL]` (Migration, Helfer, Kontraste und CSS-Regeln, kein Shop-Artikel, Schalter mit CSRF und Flash, Klasse auf allen Seiten, Gäste) und `scripts/calm-mode-browser-test.php [URL]` (echter Chrome: Einschalten, berechnete Farben, bildloses Profil, 320 px, Ausschalten). Beide stehen in `scripts/test-all.php`.
- Alle Ablauftests in einem Lauf: `NEXUS_TEST_DB=1 php scripts/test-all.php` startet einen Dev-Server auf einem freien Port, führt Anker-, Block-Blast-Formen-, Quest-, Extra-Chancen-, Smoke- (inkl. Gleiswerk-Browser), Snake-, Ergebnis-Hub-Querformat-, Stack-Experten-, Stack-Tower-Boss- und Minesweeper-Tipp-Browser-, Reversi-, Admin-Login-, Passwort-Reset-, Shop-, Trophäen-Vitrine-, Mini-Vitrine- (Server/API und Browser), Titel-&-Nameneffekt-, Wörtle- (Tastatur und Admin-Suche im Browser), Spielzeit-, Look-Kontrast-, Newsletter-, Kronendoku- und Gleiswerk-Tests nacheinander aus, beendet den Server wieder und liefert nur bei komplett grünem Lauf Exit-Code 0. Der Lauf setzt `NEXUS_MAIL_DRY_RUN=1`, damit der HTTP-Testserver keine echten Mails über die lokale Mailkonfiguration auslöst. Ohne die Freigabe `NEXUS_TEST_DB=1` brechen alle Testskripte ab (Exit-Code 3) – auch dann, wenn `DB_HOST` auf localhost und `APP_URL` leer sind, wie es live direkt auf dem Server üblich ist. GitHub Actions (`.github/workflows/ci.yml`) setzt die Freigabe, lässt vorher `scripts/data-quality.php` lesend über das frische Schema laufen und fährt denselben Lauf gegen MariaDB; die JS-Selbsttests (Kronendoku, Gleiswerk, Minesweeper, Spiele-Einstellungen, Inventar-Admin-Suche und Rekordanzeige) laufen dort zusätzlich als eigene Bun-Schritte.
- Konten ohne `user_stats`-Zeile prüft `NEXUS_TEST_DB=1 php scripts/admin-login-test.php [URL]` gegen einen laufenden Server: Es legt einen Admin ohne Statistik-Zeile an (so entstehen von Hand eingetragene Konten), meldet sich per HTTP an und prüft Dashboard, Admin-Panel und die nachgezogene Statistik-Zeile – ein normaler Nutzer muss am Panel scheitern. Ein zweites Konto, das sich nie anmeldet, muss trotzdem in Profil, Freundesliste, Spielersuche und Spiel-Rangliste mit Startwerten erscheinen, und eine normale Registrierung muss die Statistik-Zeile sofort mit anlegen. Danach räumt der Test alle Konten ab. Damit kommen weder die Login-Schleife `login.php?redirect=%2Fdashboard.php` noch unsichtbare Konten zurück.
- Die Datenqualität zählt `php scripts/data-quality.php` durch (nur lesend, daher auch auf der Live-Installation aufrufbar): Konten ohne Statistik-Zeile, auffällige Ranglisten-Werte, Level/XP-Abweichungen, Abweichungen zwischen Punkte-Historie und `total_points - points_spent`, alte Login-Einträge und der PHP-Fehlerlog mit Tagesverteilung.
- Warum ein Konto pro Runde nur noch den Mindestpunkt bekommt (+1 Punkt, +1 XP), zeigt `php scripts/points-cap.php [Benutzername|ID]` (nur lesend, auch live): heutige Punkte im Tagesfenster, die Buchungen des Tages und positive Buchungen mit Zukunftsdatum. Solche Zukunftsbuchungen (falsche Serveruhr, manuelle Korrektur) hielten das Tageslimit früher dauerhaft „erreicht“; es zählt jetzt nur der aktuelle Kalendertag.
- Das Tageslimit (`POINTS_DAILY_CAP`, Standard 5.000) lässt sich im Admin-Bereich unter „Nutzer“ befristet erhöhen, statt es voll zurückzusetzen: **+500 heute** hebt nur die Obergrenze für den aktuellen Tag an (höchstens 5.000 Zusatz pro Tag), **Freipass** hebt das Limit bis Mitternacht auf. Beide Aktionen fragen nach, laufen über eine Transaktion und werden protokolliert; Punkte und Buchungen bleiben lückenlos erhalten (`user_stats.daily_cap_bonus`, `daily_cap_bonus_date`, `daily_cap_free_pass_date`, Migration `migrate-daily-cap-allowance.sql`). Ein neuer Tag lässt Zusatz und Freipass automatisch verfallen. Der Freipass ist nur für Testkonten gedacht (Kennzeichen `users.is_test`, im Admin unter „Nutzer“ per **Als Testkonto** gesetzt; Migration `migrate-test-accounts.sql`). Ein normaler Account erhält ihn auch bei einem alten Datumswert nicht; das Limit bleibt aktiv. Ein alter `daily_cap_reset_at`-Zeitstempel wird nur noch als Hinweis angezeigt und startet das Tageslimit nicht neu.
- Die Nutzerverwaltung filtert nach „Am Limit“ (individuelle Grenze inkl. Zusatz, ohne Freipass), „Gesperrt“, „Admins“ und „30 Tage inaktiv“ und sortiert nach „Neueste“, „Punkte“ oder „Zuletzt online“; Suche, Filter, Sortierung und Seitenzahlen bleiben beim Blättern erhalten.
- Sperren lassen sich im Admin unter „Nutzer“ mit Grund und optionalem Enddatum setzen (`users.blocked_reason`, `users.blocked_until`, Migration `migrate-user-block-details.sql`). Der Nutzer sieht beides beim Login erst nach der richtigen Passwortprüfung; ist das Enddatum vorbei, hebt der nächste erfolgreiche Login die Sperre automatisch auf.
- Rollenwechsel, Testkonto-Kennzeichen, Sperren/Entsperren, Tageszusätze, Freipässe sowie Inventar-Änderungen schreibt der Admin-Bereich in `admin_actions` (Migration `migrate-admin-actions.sql`). Die Nutzerverwaltung zeigt die letzten 20 Einträge mit Admin, Zielnutzer, Details und Zeitpunkt; die Nutzerdetails zeigen zusätzlich die letzten 10 Inventar-Änderungen.
- Sperren und Tageslimit-Aktionen lassen sich mit einer kurzen internen Notiz versehen („watch“, „Support-Fall“, „Event-Gewinner“). Die Notiz steht in `admin_actions.note` (Migration `migrate-admin-action-notes.sql`), wird nur im Admin-Bereich angezeigt und nie an Nutzer ausgeliefert. Nach 180 Tagen leert `admin_log_cleanup_notes()` den Notiztext; der Protokolleintrag bleibt. Das Aufräumen läuft täglich per Cron (Vorlage `deploy/cron/nexus-cleanup`, Einrichtung unter „Wartung“); die Admin-Seiten prüfen zusätzlich höchstens einmal pro Sitzung.
- Die Nutzerdetails (`admin/user.php?id=…`, erreichbar über den Namen in der Nutzerverwaltung) zeigen Punkte heute inkl. Zusatz oder Freipass, die letzten 15 Runden, die letzten 10 Tageslimit-Aktionen und die letzten 10 Sperr-Ereignisse.
- Kürzt das Tageslimit eine Runde, nennen Ergebnisdialog und Punkteverlauf den vollen und den gutgeschriebenen Wert samt kurzem Hinweis („Tageslimit: 700 → 500“). Ein Freipass wird dort ebenfalls ausgewiesen; die Punktehistorie bleibt als Nachweis vollständig.
- Der Punkteverlauf (`points.php`, Link im eigenen Profil) zeigt die letzten 20 Buchungen aus `point_transactions` mit Grund, Betrag und Zeitpunkt.
- Reversi hat einen eigenen Ablauftest: `NEXUS_TEST_DB=1 php scripts/reversi-vs-test.php http://127.0.0.1:8080` spielt mit zwei Wegwerfkonten eine komplette 1v1-Partie inklusive Aussetzen, prüft Sieger, Punkte und Datenbankstand, danach eine Aufgabe – und räumt alles wieder ab. Die Regel-Engine prüft `php scripts/reversi-selftest.php` ohne Server und Datenbank.
- Kronendoku prüft `php scripts/meowdoku-selftest.php` ohne Server und Datenbank: Generator, Lösungseindeutigkeit, Regionsgrenzen, Herzen, Reset, Sterne und Wertung. Schwere 8×8-Rätsel erzeugt ein echter, seeddeterministischer Generator mit inkrementeller Eindeutigkeitsprüfung und Backtracking; die 200-Level-Runde wird auf mindestens 190 verschiedene kanonische Formen, p95 unter 500 ms und Worst Case unter 2,5 s geprüft. Die 64 vorberechneten Grundlayouts bleiben nur der schnelle Fallback, falls die Suche ihr festes Versuchsbudget ausschöpft. Der Browser-Generator und die PHP-Parität werden zusätzlich mit `bun scripts/meowdoku-js-selftest.mjs` geprüft; der Test enthält auch den Regressionstest für Tipp-Queue und Herz-Reset. Die Sofortgutschrift pro gelöstem Rätsel und die Endwertung ohne Doppelzahlung prüft `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/meowdoku-reward-test.php [URL]`; mit URL spielt er den echten API-Pfad inklusive Levelwechsel durch. Die Fallback-Bank baut `php -d extension=pdo_mysql scripts/meowdoku-bank-build.php` reproduzierbar neu.
- Gleiswerk prüft `php scripts/connect-tracks-selftest.php` ohne Server und Datenbank: die vorberechnete Bank (180 Server-Rätsel, 20 je Größe 4–12), die Gäste-Bank (60 Rätsel, 12 je Größe 4–8), Lösungseindeutigkeit als Stichprobe, Levelgrößen, Teilmasken, Herzen, Reset und Wertung inklusive Zeitprüfung pro Rätsel und 450er-Rundendeckel. Die Belohnungen und den echten API-Pfad prüft `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/connect-tracks-reward-test.php [URL]` inklusive Serien-/Tageslimit-Kürzung, zu schnellem 4×4 ohne Punkte, Daily erst in der Endwertung ohne Sofortgutschrift, Ablehnung unplausibler Daily-Rätsel mit HTTP 422, Sofortgutschrift am Rundendeckel in normalen Runden, Idempotenz und identischer Wiederholung für Daily und Level 60; `user_stats` und `game_scores` müssen dabei unverändert bleiben. Den echten Pointer-/Tap-Pfad und den doppelten Abschluss im Browser deckt der Smoke-Test ab (siehe oben). Die Bank baut `php -d extension=pdo_mysql scripts/connect-tracks-bank-build.php` reproduzierbar neu; sie enthält die Lösungen nur serverseitig, die Gäste-Bank liegt separat unter `games/connect-tracks/bank.js`. Die reine Browserlogik (Gäste-Bank, Levelgrößen, Seed und Lösungsprüfung) prüft `bun scripts/connect-tracks-js-selftest.mjs`.
- Minesweeper prüft `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/minesweeper-test.php` ohne Browser: Feld und Opening, Replay-Prüfung, Wertung, Erfolge, Quests, Looks, Boss und Migration. Die Tipps prüft `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/minesweeper-hint-browser-test.php` gegen Server und Browser: 3 freie Hinweise pro Feld, danach eine Marke aus dem gemeinsamen Vorrat `hint` (auch für Sudoku), Idempotenz, Fehlerfälle, assisted-Wertung ohne Bestzeit/Rangliste und die Oberfläche samt Gastmodus und Fortsetzen. Die Steuerungswahl prüft `bun scripts/minesweeper-js-selftest.mjs` ohne Server und Datenbank: Einzel-Tipp setzt und entfernt Fahnen sofort, der zweite Tipp deckt auf, ein Tipp auf ein offenes Feld beendet die Doppeltipp-Folge, der Modus überlebt den Wechsel und wird in localStorage gespeichert; dazu kommen die Hinweis-Beschriftung und der Gast-Hinweis.
- Pong prüft `NEXUS_TEST_DB=1 php scripts/pong-selftest.php` ohne Server: Stufen- und Boss-Konfiguration (20 Punkte ohne Gegentor = Boss-Sieg, 100 mit höchstens 10 Gegentoren = Meister), Endlosverhalten, `end_tick`, Determinismus, Wand- und Schlägerkollisionen, Fehlschlag beider Seiten, Aufschlag, Tempoanstieg und Cap, Boss-Flags, ungültige Eingaben und Autopilot-Siege samt Gegenproben (20:1, 100:10, 100:11). Die kompakte keepalive-Kodierung der Eingaben prüft der PHP-Selbsttest zusätzlich. Die JS/PHP-Parität mit gemeinsamen Fixture-Vektoren (Generator `php scripts/pong-fixtures-generate.php`), Eingabe-Quantisierung, Pause ohne Tick-Einfluss, Endlosregeln und die kompakte Kodierung prüft `bun scripts/pong-js-selftest.mjs`. Belohnungen, `end_tick`-Pflicht, Bestwert = eigene Punkte (auch alte Bestwerte), Boss-Kauf, Daily (festes Match bis 7), neue Boss-Wertung, kompakte Eingaben über 64 KiB, Mindestspielzeit, Erfolge, Looks und Titel deckt `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/pong-reward-test.php [URL]` ab; `scripts/pong-browser-test.php` prüft im echten Chrome auf Desktop und Mobil: Modus-Tabs, Stufenwahl, Bühne links mit Erklärung rechts, Tastatur-, Mausrad-, Mausbewegungs- und Touch-Steuerung, Steuerungswahl im Einstellungsmenü samt Speicherung, manuelles Beenden über Toolbar und Pause, Pause-Timeout mit Auto-Einreichung, Auto-Einreichung beim Verlassen der Seite (auch mit kompakten Eingaben über 64 KiB und ohne Einreichung bei BFCache), Endlosspiel über die Siegmarke hinaus (9:0), Neustart, Vollbild, Ergebnisdialog, Daily-Banner und -Runde, Boss-Ergebnis (20:0, Meister 100:0) und Gastmodus.
- Die Look-Anprobe prüfen `bun scripts/look-preview-js-selftest.mjs` ohne Server (Stack-, Flappy-, Snake- und Pong-Renderer, DOM-Variablen, Prüfwerte, Set- und Karten-Links), `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/look-try-test.php [URL]` mit Testdatenbank (18 Spiele, Regeln und Warnmatrix, GET-Auswahl, Effekte ausgeschlossen, HTML und HTTP samt Links) sowie `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/look-try-browser-test.php [URL]` (Stack im echten Chrome mit Mobile-CSS, Warnung, Karten- und Set-Links) und `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/look-try-all-browser-test.php [URL]` (alle 18 Spiele im Browser: Bühne, Prüfwerte, Warnkombinationen, Auswahlwechsel, Links und 320 px). Die Schwellen und Farbpaare prüft `scripts/look-contrast-test.php`.
- Look-Effekte prüfen `bun scripts/game-effects-js-selftest.mjs` (Erlaubnis, Ringpuffer, Staub, DOM-Teilchen, Aufräumen), `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/look-effects-test.php [URL]` (Katalog, Zustand und Attribute, Kauf und Gates, Migration `_110`, Shop-HTML und Spielseiten) und `scripts/look-effects-browser-test.php [URL]` (echter Chrome: Vorschau, Pong-/Snake-/2048-/Stack-Effekt live, Staub-Ebenen von Block Blast und Blockfill, ruhiger Modus und reduzierte Bewegung).
- Saison-Looks prüft `NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/season-looks-test.php [URL]`: Katalog und Saison-Sets (je drei Looks, verdient, ohne Erfolg, nicht in kaufbaren Sets), Zeitfenster inklusive Jahreswechsel, Schaltjahr und nächster Start, Verdienst über Tages-Serie und über Aktionen (10 Runden, 3 Tages-Challenges, 5 Siege, nur im Fenster, teilweise erfüllt reicht nicht), Kulanz am Tag nach Saisonende, Idempotenz, kein Auto-Equip, Anlegen, Kaufabwehr, Ergebnis-Verdrahtung sowie Shop-Karten, Style-Tab und Tages-Streifen per HTTP. Mit laufender Saison prüft er zusätzlich, dass Shop und Tages-Challenge fällige Looks beim Öffnen nachtragen.
- Tic-Tac-Toe, Vier gewinnt und Reversi teilen sich die 1v1-Steuerung in `assets/js/versus.js` (Lobby, Einladungen, Polling, Aufgabe, Revanche, Ergebnis); ihre Dateien `games/<spiel>/versus.js` zeichnen nur noch das jeweilige Brett. Schach ist die Ausnahme und bringt mit `games/chess/versus.js` eine eigene 1v1-Datei mit, weil Zeitkontrolle, Spieluhr und Elo dazukommen – wer dort etwas an der Lobby ändert, ist hier richtig.
