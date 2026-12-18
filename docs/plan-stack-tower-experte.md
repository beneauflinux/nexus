# Plan: Stack Tower – 5. Modus „Experte“ mit 10.000-Block-Limit

Stand: 18.12.2026 · Umgesetzt am 18.12.2026: Name „Experte“, Werte wie vorgeschlagen, keine Extra-Chance, kein eigener Erfolg, Rangliste wie vorgeschlagen.

## Ziel

Stack Tower bekommt einen fünften Spielmodus **„Experte“** zwischen **Schwer** und **Boss**.
Er wird erst freigeschaltet, wenn man auf **Schwer mindestens 500 Blöcke** in einer gewerteten Runde erreicht.
Im Modus Experte liegt das Blocklimit bei **10.000** statt 1.000. Alle anderen Modi bleiben bei 1.000.
Die Freischaltung, das Limit und die Wertung prüft der Server.

## Ausgangslage im Code

- `includes/stack.php` – `stack_difficulties()` kennt heute `easy`, `medium`, `hard`, `boss`; `stack_config()` setzt `max_blocks = 1000` und `max_frames = 60000` als Basis.
- `includes/scoring.php` – `score_stack()` weist mehr als 2.000 Tipps ab (`count($rawDrops) > 2000`). `apply_record_rewards()` nimmt nur `easy`, `medium`, `hard`; Boss läuft getrennt. `start_game_session()` prüft die Freischaltung zentral (Boss über Shop).
- `api/stack-start.php` – nimmt `easy`/`medium`/`hard`/`boss`, Tages-Challenge ohne Boss.
- `games/stack/index.php` und `games/stack/game.js` – vier Stufen-Knöpfe; Boss gesperrt als Shop-Link; Bestwerte `easy/medium/hard/boss`; `max_blocks`/`max_frames` kommen aus der API.
- Datenbank – `game_scores.difficulty` und `game_sessions.difficulty` sind `ENUM('easy','medium','hard','boss')`; `daily_challenges.difficulty` bleibt `ENUM('easy','medium','hard')`.
- `includes/functions.php` – `valid_difficulty()` erlaubt nur `easy/medium/hard` (plus Boss nur mit Sonderflag). `difficulty_label()` kennt vier Stufen.
- `leaderboard.php` – Schwierigkeitsfilter und „Jetzt spielen“-Link über `valid_difficulty()`.
- `scripts/boss-test.php` – prüft, dass `stack_config()` weiter `max_blocks = 1000` und Boss `max_frames = 72000` hat und der Client-Fallback `max_blocks: 1000, max_frames: 60000` bleibt.
- `scripts/stack-boss-browser-test.php` – prüft Boss-Extra-Chancen, Rekordbonus auf Schwer und einen 1000-Block-Lauf, der im Client am Limit endet.

## Vorgeschlagene Regeln

| Stufe | Tempo | Starttempo / Schritt / Max (vor Faktor) | Todesschwelle | Blocklimit | Frame-Limit | Punktefaktor | Extra-Chance | Freischaltung |
|---|---|---|---|---|---|---|---|---|
| Leicht | 4/5 | 18 / 1 / 40 | 90 | 1.000 | 60.000 | 0,80 | nein | frei |
| Mittel | 1/1 | 18 / 1 / 40 | 90 | 1.000 | 60.000 | 1,00 | nein | frei |
| Schwer | 6/5 | 18 / 1 / 40 | 90 | 1.000 | 60.000 | 1,25 | nein | frei |
| **Experte** | **7/5** | **22 / 2 / 45** | **100** | **10.000** | **400.000** | **1,35** | nein | **500 Blöcke auf Schwer** |
| Boss | 8/5 | 25 / 3 / 50 | 110 | 1.000 | 72.000 | 1,50 | ja (ab 25 und 60) | Shop |

- **Experte** liegt bei Tempo, Todesschwelle und Punktefaktor genau zwischen Schwer und Boss (effektives Höchsttempo 63 statt 48 bzw. 80).
- **Rundenende:** Fehlwurf, zu schmaler Turm oder 10.000 Blöcke. Sieg ab 10 Blöcken wie in den normalen Stufen. Keine Extra-Chance (bleibt Boss).
- **Blocklimit:** Schwer, Mittel, Leicht und Boss bleiben bei 1.000. Nur Experte endet erst bei 10.000 Blöcken.
- **Frame-Limit 400.000 (≈ 111 Minuten):** ein perfekter 10.000-Block-Lauf braucht selbst bei voller Breite und Höchsttempo rund 281.000 Frames; die Reserve wird im Test gegen einen echten 10.000-Block-Lauf geprüft und notfalls angepasst.
- **Punkte:** Basisformel und Deckel `STACK_MAX_POINTS` (300) bleiben. Rekord- und Allzeit-Bonus laufen wie bei den normalen Stufen über `apply_record_rewards()`; Bestwerte werden je Stufe getrennt geführt.
- **Tages-Challenge:** bleibt bei Leicht/Mittel/Schwer; Experte und Boss sind ausgenommen.

## Freischaltung

- Bedingung: höchster gewerteter Wert auf **Schwer** (`game_scores.difficulty = 'hard'`, `score_value >= 500`, `game_key = 'stack'`).
- Daraus folgt: bestehende Spieler mit 500+ Blöcken auf Schwer sind sofort freigeschaltet; die Freischaltung bleibt dauerhaft, weil Bestwerte nicht sinken. Keine neue Tabelle nötig.
- Gäste können Experte nicht spielen (wie Boss: eine wertbare Runde braucht Login und Serverprüfung).
- Serverseitig an zwei Stellen: `api/stack-start.php` (freundliche Meldung) und zentral in `start_game_session()` (damit auch `/api/start-game.php` mit `game_key=stack` und `difficulty=expert` ohne Freischaltung abgelehnt wird).
- Hinweis: `valid_difficulty()` wird **nicht** global um `experte` erweitert, sonst könnten auch andere Spiele diese Stufe starten. Stattdessen eine Stack-eigene Prüfung/Erlaubnis.

## Anzeige

- Stufen-Knöpfe in dieser Reihenfolge: Leicht · Mittel · Schwer · **Experte** · Boss.
- Gesperrt: `🔒 Experte` ohne `data-diff` (nicht auswählbar), dazu ein **sichtbarer** Hinweis in der Werkzeugleiste, der auch auf dem Handy erscheint (nicht nur `title`): „Experte ab 500 Blöcken auf Schwer (Bestwert: 312/500)“. Zusätzlich `title` und `aria-label` am Knopf. Für Gäste: „Anmelden und 500 Blöcke auf Schwer schaffen“.
- Freigeschaltet: normaler Knopf `data-diff="expert"`; der Hinweis verschwindet; `?difficulty=expert` aus der Rangliste wählt die Stufe.
- **Sperr-Vertrag im Client:** Der gesperrte Knopf trägt `data-locked="1"` und kein `data-diff`. `syncDiffButtons()` setzt `disabled` für alle Knöpfe und lässt die dauerhafte Sperre nie fallen (`b.disabled = locked || b.hasAttribute('data-locked')`), auch nicht im Zustand `idle`. Der Klick-Handler ignoriert Elemente mit `data-locked` (und `<a>`-Elemente wie bisher). So kann `syncDiffButtons()` den gesperrten Knopf nicht versehentlich wieder aktivieren.
- HUD: „Bestwert · Experte“; Ergebnis-Hub zeigt bei 10.000 Blöcken einen eigenen Titel (z. B. „10.000 Blöcke – Limit erreicht“), sonst den normalen Turm-Titel.
- Seitenleiste „So funktioniert's“: eine Regelzeile zu Experte und zur Freischaltung.
- Rangliste (Pro Spiel, Stack): Auswahl „Experte“; Badge „Experte“ in Rangliste, Profil und Admin-Nutzeransicht (eigene Badge-Farbe in `assets/css/style.css`).
- **Rangliste „Alle Schwierigkeiten“:** Experten-Runden zählen dort mit – wie Boss bisher auch (`MAX(score_value)` ohne Filter). Die Filter Leicht, Mittel, Schwer, Experte und Boss trennen die Stufen sauber. (Alternative wäre, Experte dort auszunehmen; dann müsste die Abfrage für Stack angepasst werden. Vorgabe: mitzählen.)
- Handy: Prüfen, dass fünf Knöpfe plus Hinweis in der Werkzeugleiste sauber umbrechen und der Ergebnis-Hub im Querformat weiter ohne Scrollen passt.

## Datenbank

- Neue Migration `database/migrate-store_103-stack-expert.sql`:
  - `ALTER TABLE game_scores MODIFY difficulty ENUM('easy','medium','hard','boss','expert') NOT NULL DEFAULT 'easy';`
  - `ALTER TABLE game_sessions MODIFY difficulty ENUM('easy','medium','hard','boss','expert') NOT NULL DEFAULT 'easy';`
  - Wiederholbar (`MODIFY` auf denselben Typ ist idempotent).
- `database/database.sql`: beide `CREATE TABLE`-Definitionen auf denselben ENUM-Stand bringen.
- `daily_challenges` bleibt unverändert (`easy`,`medium`,`hard`).

## Codeänderungen nach Datei

1. **`includes/stack.php`**
   - Konstanten `STACK_EXPERT_UNLOCK_HARD = 500`, `STACK_EXPERT_MAX_BLOCKS = 10000`.
   - `stack_difficulties()['expert']` mit den Werten aus der Tabelle; `stack_points_factor('expert') = 1.35`.
   - `stack_expert_unlocked(int $userId): bool` (MAX `score_value` auf `hard` >= 500).
   - `stack_personal_bests()` um `expert` erweitern.
   - `stack_replay()` nutzt automatisch `stack_config('expert')` (10.000 Blöcke, 400.000 Frames).
   - **Einzige Quelle für erlaubte Stack-Stufen:** `stack_is_difficulty(string $d): bool` (gültige Schlüssel aus `stack_difficulties()`, also inklusive `expert` und `boss`) und `stack_playable_difficulty(int $userId, string $d): bool` bzw. die Freischaltprüfung. `stack-start.php`, `start_game_session()`, `score_stack()`, `apply_record_rewards()` und `leaderboard.php` nutzen diese Helfer statt eigener Listen. `valid_difficulty()` bleibt global unverändert (`easy/medium/hard` plus Boss-Flag), damit andere Spiele kein `expert` starten können. Tages-Challenge nutzt weiter nur `easy/medium/hard`.

2. **`includes/functions.php`**
   - `difficulty_label()`: `'expert' => 'Experte'`. `valid_difficulty()` bleibt unverändert.

3. **`includes/scoring.php`**
   - `start_game_session()`: `expert` nur für `stack` und nur mit `stack_expert_unlocked()`; sonst 403 („Der Experten-Modus ist noch nicht freigeschaltet.“).
   - `score_stack()`: `expert` als gültige Stack-Stufe zulassen (über `stack_is_difficulty()`); Tipp-Limit an `max_blocks` koppeln (`max(2000, max_blocks + 50)`), damit 10.000 Tipps möglich sind und das bisherige Verhalten für 1.000 bleibt.
   - `apply_record_rewards()`: `expert` für `stack` wie eine normale Stufe behandeln (persönlicher Rekord, Rekordbonus, Allzeit-Bonus).
   - Antwort liefert `bests` weiter über `stack_personal_bests()` (enthält dann auch `expert`).

4. **`api/stack-start.php`**
   - **Prüfreihenfolge:** `expert` explizit erkennen, bevor unbekannte Stufen auf `medium` fallen; ohne Login/Freischaltung **403** mit klarer Meldung (kein stiller Rückfall auf `medium`); `daily: true` zusammen mit `expert` ablehnen (422). Normale unbekannte Stufen fallen weiter auf `medium`. `bests` enthält `expert`.

5. **`games/stack/index.php`**
   - `$stackExpertUnlocked`, `$stackExpertRequirement = 500`; Datenattribute `data-expert-unlocked`, ggf. `data-expert-requirement`.
   - Bestwerte-Startarray um `expert` erweitern.
   - Knopf „Experte“ zwischen Schwer und Boss: freigeschaltet als Button, gesperrt als nicht klickbares Element mit Schloss, Titel und Fortschritt.
   - Regelzeile in der Seitenleiste.

6. **`games/stack/game.js`**
   - `DIFF_LABELS` und `applyBests` um `expert`; `difficultyFromUrl` um `expert` erweitern (nur wenn freigeschaltet).
   - Gesperrter Knopf löst nichts aus; Experte ohne Server-Token wird wie Boss mit Toast abgelehnt.
   - Limit-Titel im Ergebnis-Hub für `tall` bei Experte; FALLBACK bleibt unverändert (Gäste spielen nie Experte).

7. **`leaderboard.php`, `assets/css/style.css`**
   - Filteroption „Experte“ und Filter/„Jetzt spielen“-Link nur für Stack zulassen; `lb_flappy_bests()` bleibt unberührt.
   - `.badge-expert` (z. B. violett) und Styling für den gesperrten Stufen-Knopf.

8. **Doku**: `README.md` (Spielbeschreibung, Migration, Tests) aktualisieren.

## Tests

Neu: `scripts/stack-expert-browser-test.php` (Browser + Serverprüfung, in `scripts/test-all.php` als weitere Gruppe registriert):

- **Gemeinsamer Drop-Generator:** Die perfect-Drop-Berechnung aus `scripts/stack-boss-browser-test.php` (`sbb_perfect_drops`) wandert nach `scripts/lib/stack-drops.php` und wird vom Boss-Test, vom neuen Experten-Test und nach Möglichkeit von `smoke_stack_drops()` genutzt – keine dritte Kopie der Simulation.
- **Freischaltung:** Konto mit Bestwert 499 auf Schwer sieht „Experte“ gesperrt (ohne `data-diff`, Hinweis sichtbar); Start-API und `/api/start-game.php` lehnen mit 403 ab. Konto mit 500 auf Schwer sieht den Knopf aktiv; Start liefert Session mit `difficulty=expert` und `max_blocks=10000`, `max_frames=400000`.
- **Andere Stufen zählen nicht:** 600 auf Mittel oder Boss schalten nicht frei.
- **Gast:** kein Experte, kein Start.
- **Limit:** Server-Replay eines perfekten 10.000-Block-Laufs im Modus Experte endet mit `blocks=10000`, `frames < max_frames`; die Wertung speichert `difficulty='expert'`, `score_value=10000`, Punkte/XP und `verified='server'`. **Wichtig:** Vor dem Abschluss `game_sessions.started_at` passend zu den Frames zurückdatieren (Muster `scripts/stack-boss-browser-test.php`, 1000-Block-Lauf), sonst scheitert die Plausibilitätsprüfung `frames <= (serverDuration + 5) * fps`. Ein 1001-Block-Lauf auf Schwer endet weiter bei 1.000; Boss bleibt bei 1.000 und 72.000 Frames.
- **Punkte/Rekord:** `stack_points_factor('expert') === 1.35`; Rekordbonus auf Experte greift wie auf Schwer (persönlicher Rekord, Bestwert getrennt).
- **UI:** fünf Knöpfe in der Reihenfolge Leicht, Mittel, Schwer, Experte, Boss; gesperrter Hinweis sichtbar; gesperrter Knopf bleibt auch nach `syncDiffButtons()` und Klicks deaktiviert; `?difficulty=expert` wählt die Stufe nur bei Freischaltung; Knopf bleibt während der Runde gesperrt.
- **Rangliste/Profil:** Filter „Experte“ liefert nur Experten-Runden; „Alle Schwierigkeiten“ zeigt weiterhin den besten Wert über alle Stufen; Badge „Experte“ im Profil.
- **Migration:** `database/migrate-store_103-stack-expert.sql` läuft zweimal fehlerfrei; danach enthalten die ENUMs von `game_scores` und `game_sessions` den Wert `expert`, und `database/database.sql` hat denselben ENUM-Stand (Muster `scripts/store-test.php`, `scripts/minesweeper-test.php`).
- **Bestehende Tests:** `stack-boss-browser-test.php`, `boss-test.php`, `result-hub-browser-test.php`, `record-e2e-test.php`, `store-test.php`, `smoke.php` müssen weiter grün sein; `boss-test.php` prüft weiter `max_blocks = 1000` für die Basis und Boss `72000`.
- **Laufzeit:** Der 10.000-Block-Lauf wird serverseitig per Replay und echtem HTTP-Abschluss geprüft (schnell). Der Client-Limit-Test bleibt beim 1.000er-Lauf; der Browser-Test prüft zusätzlich, dass der Client `max_blocks=10000` und `max_frames=400000` aus der API übernimmt. Ein 10.000-Block-Lauf im Browser würde zu lange dauern und ist dafür nicht nötig.

## Umsetzungsreihenfolge

1. Migration + `database.sql` (ENUM).
2. Serverlogik: `stack.php`, `functions.php`, `scoring.php`, `stack-start.php`.
3. Oberfläche: `games/stack/index.php`, `game.js`, `style.css`, `leaderboard.php`.
4. Tests schreiben/erweitern, `test-all.php` registrieren, README pflegen.
5. Lokal prüfen: PHP-Lint, neuer Test, `stack-boss-browser-test.php`, `boss-test.php`, `result-hub-browser-test.php`, `record-e2e-test.php`, `store-test.php`, `smoke.php`, danach voller `test-all.php`; CI-Lauf nach Push.

## Offene Punkte zur Freigabe

1. **Name:** „Experte“ (Key `expert`) – oder lieber „Meister“, „Profi“ o. Ä.?
2. **Werte:** Tempo 7/5 (Start 22, Schritt 2, Max 45), Todesschwelle 100, Punktefaktor 1,35, Frame-Limit 400.000 – so übernehmen?
3. **Keine Extra-Chance** im Experten-Modus (bleibt Boss-exklusiv) – in Ordnung?
4. **Kein eigener Erfolg/keine Kosmetik** für Experte oder 10.000 Blöcke im ersten Wurf (kann später ergänzt werden) – in Ordnung?
5. **Rangliste:** Experten-Filter und -Einträge sind für alle sichtbar, spielbar nur für Freigeschaltete. In „Alle Schwierigkeiten“ zählen Experten-Runden wie Boss mit – in Ordnung?

## Nicht in diesem Plan enthalten

- Shop-Verkauf des Experten-Modus (er ist nur durch die 500-Block-Leistung freischaltbar).
- Eigene Erfolge, Quests, Kosmetik-Looks oder Tages-Challenge-Rotation für Experte.
- Änderungen an anderen Spielen oder am Boss-Modus von Stack Tower.
