# Plan: Tipps für Minesweeper mit gemeinsamen Tipp-Marken

Stand: 19.12.2026 · Freigegeben und umgesetzt am 19.12.2026.

## Ziel

Tipp-Marken aus dem Punkte-Shop gelten künftig **für Sudoku und Minesweeper gemeinsam**.
Ein gekauftes Paket ist ein einziges, spielübergreifendes Verbrauchsgut (`hint`), kein spielspezifisches Item.
In **Sudoku** bleibt alles wie heute: 3 kostenlose Hinweise pro Rätsel, danach kostet jeder weitere Hinweis eine Marke.
In **Minesweeper** gilt dasselbe Modell: **3 kostenlose Hinweise pro Feld**, danach verbraucht jeder weitere Hinweis eine Tipp-Marke aus demselben gemeinsamen Vorrat.
Der Server zählt freie und bezahlte Hinweise, verbraucht die Marken atomar und markiert Runden mit bezahlten Hinweisen als `assisted` (wie bei Sudoku).

## Ausgangslage im Code

- `includes/store.php` – `store_consumable_catalog()` verkauft `hint_1`, `hint_3`, `hint_10`; alle drei zeigen auf dasselbe Verbrauchsgut `item => 'hint'`. Beschreibung von `hint_1` nennt nur Sudoku. `store_buy_consumable()` erhöht `user_consumables.quantity` für `hint`.
- `api/sudoku-hint.php` – zählt `free_hints_used` (max. 3) im Session-Zustand, zieht danach eine Marke `hint` per `SELECT ... FOR UPDATE` ab, erhöht `paid_hints`, unterstützt idempotente Wiederholung über `request_id` und speichert das Ergebnis in `state_json`.
- `api/sudoku-puzzle.php` – liefert `free_hints_used`, `paid_hints`, `hints_left` beim Laden/Neuladen.
- `games/sudoku/game.js` und `games/sudoku/index.php` – Hinweis-Knopf „Hinweis (N)“ / „Tipp (N)“ / „Tipp kaufen“, `request_id`, Fehlerbehandlung „Keine Tipp-Marken“ mit Link auf `shop.php?tab=hints`.
- `includes/scoring.php` – `score_sudoku()` setzt `assisted = paid_hints > 0`, `detail.paid_hints`; `score_minesweeper()` setzt `assisted` fest auf `0` und liest den Session-Zustand nur über `minesweeper_state_from_session()` (Board).
- `includes/minesweeper.php` – `minesweeper_generate()` speichert `seed` und `board` (`mine_map`, `numbers`, `opening`) in `game_sessions.state_json`; `minesweeper_personal_bests()` filtert bisher nicht nach `assisted`.
- `api/start-game.php` – erzeugt Minesweeper-Board und Session und liefert `minesweeper_public_view()` zurück.
- `games/minesweeper/index.php`, `game.js`, `style.css` – kein Hinweis-Knopf; Speichern/Fortsetzen über `localStorage` + Server-Token; Gäste spielen lokal ohne Wertung; Steuerungswahl im Einstellungs-Popover.
- Rangliste/Profil/Übersicht – `leaderboard.php`, `profile.php` und `games.php` schließen `assisted`-Läufe nur bei Sudoku aus. Badge „Tipp-Hilfe“ in Profil und Daily ist generisch über `game_scores.assisted`.
- Datenbank – `user_consumables` (Schlüssel `user_id` + `item_key`) und `game_scores.assisted` existieren bereits. Es ist **keine neue Tabelle, kein neues Item und keine Migration** nötig; bestehende Tipp-Marken gelten sofort für beide Spiele.
- Tages-Challenge – Minesweeper ist nicht Teil der Daily; Sudoku ebenfalls nicht. `daily.php` bleibt unverändert.
- Shop-Text – `shop.php` erklärt Tipps heute nur für Sudoku.

## Vorgeschlagene Regeln

- **Gemeinsamer Vorrat:** Ein Konto hat genau einen Vorrat `user_consumables.item_key = 'hint'`. Sudoku und Minesweeper ziehen aus demselben Vorrat. Ein im Shop gekauftes „3 Tipps“-Paket sind drei Marken für beide Spiele zusammen.
- **Pro Runde:** Jede neue Runde (neues Sudoku-Rätsel bzw. neues Minesweeper-Feld, auch „Neues Feld“ oder Stufenwechsel) startet mit **3 kostenlosen Hinweisen**. Ein fortgesetztes Feld behält seine verbrauchten Hinweise.
- **Danach:** Ab dem 4. Hinweis derselben Runde kostet jeder Hinweis **eine Tipp-Marke**. Ohne Marke wird kein Hinweis ausgegeben (409 mit klarer Meldung; der Client führt wie bei Sudoku zum Shop-Tab „Tipps“).
- **Bedeutung des Minesweeper-Hinweises:** Ein Hinweis öffnet **ein verdecktes sicheres Feld** (kein Minenfeld). Hat das Feld den Wert 0, öffnet die bestehende Flutregel wie beim normalen Aufdecken die verbundene leere Fläche. Das Feld wird vom Server aus dem gespeicherten Board gewählt. So ist der Hinweis immer nützlich und nie ein Minentreffer.
- **Gäste:** Gäste haben wie bei Sudoku 3 lokale kostenlose Hinweise pro lokalem Feld; danach erscheint „Tipp kaufen“ (Shop/Anmeldung). Marken gibt es nur für angemeldete Konten.
- **Wertung:** Die 3 kostenlosen Hinweise ändern die Wertung nicht. Ab dem ersten **bezahlten** Hinweis gilt die Runde als `assisted` (wie Sudoku): Sie vergibt weiter Punkte, XP, Erfolge und Quest-Fortschritt, zählt aber **nicht** als unassisted Bestzeit in Bestenliste, Profil, Spieleübersicht und `minesweeper_personal_bests()`.
- **Tages-Challenge:** unverändert nicht für Sudoku/Minesweeper; die bestehende generische `assisted`-Behandlung in `daily.php` bleibt unberührt.

## Server-API für Minesweeper-Hinweise

Neue Datei `api/minesweeper-hint.php`, Muster `api/sudoku-hint.php`:

- `POST` mit Login und CSRF; Token muss eine eigene, aktive Minesweeper-Session sein (`user_id`, `game_key = 'minesweeper'`, Zugriff über `store_game_access_allowed()`), sonst 401/403/404/409.
- **Status (ohne Verbrauch):** `{ token, action: "status" }` liefert `{ ok, free_hints_used, paid_hints, free_left, hints_left }`. Wird nach dem Laden/Fortsetzen einer Runde benutzt, um die UI-Zähler mit dem Server abzugleichen.
- **Hinweis holen:** `{ token, action: "hint", revealed: int[], flags: int[], request_id? }`:
  - `revealed` und `flags` sind die aktuellen Client-Listen (nur zum Bestimmen eines noch verdeckten Ziels; Indexbereich, Duplikate und Überschneidung werden geprüft, analog `minesweeper_replay_validate()`).
  - Ziel ist das erste sichere Feld (`mine_map[index] == 0`), das weder in `revealed` noch in `flags` steht. Gibt es keins, 409 („Kein verdecktes sicheres Feld mehr.“).
  - Antwort: `{ ok, cell, row, col, number, paid, free_hints_used, free_left, paid_hints, hints_left }`. `row`/`col` zählen ab 1 für die Statusmeldung, `number` ist die Nachbar-Minenzahl (0–8).
  - Freie Hinweise: `state_json.free_hints_used` wird auf höchstens 3 begrenzt und erhöht, solange `free_left > 0`; keine Marke wird abgezogen.
  - Danach: gemeinsame Helferfunktion (z. B. `store_take_hint_mark(PDO $pdo, int $userId)` in `includes/store.php`) sperrt die Zeile `user_consumables` mit `item_key = 'hint'` per `FOR UPDATE`, prüft `quantity >= 1` und zieht genau eine Marke ab. Fehlt die Marke: 409 „Keine Tipp-Marken vorhanden. Kaufe Tipps im Punkte-Shop.“ Ohne Marke wird nichts an `state_json` geändert.
  - `state_json.paid_hints` wird erhöht; `last_hint_request` / `last_hint_result` sichern idempotente Wiederholungen mit derselben `request_id` ab (Antwort wie beim ersten Mal, keine zweite Marke, kein zweiter Hinweis).
  - Transaktion wie bei Sudoku: Sessionzeile und Markenzeile werden in derselben Transaktion aktualisiert; `state_json` behält `seed` und `board`.
- `api/sudoku-hint.php` nutzt denselben Helfer für den Markenabzug; das Verhalten bleibt gleich (bestehende Sudoku-Tests bleiben grün).
- `api/start-game.php` ergänzt die Minesweeper-Antwort um `free_hints_used` (0), `paid_hints` (0), `hints_left` (aktueller `hint`-Vorrat), damit der erste Start keinen Extra-Request braucht.

## Codeänderungen nach Datei

1. **`includes/store.php`**
   - `store_consumable_catalog()`: Beschreibung von `hint_1` auf „Eine Tipp-Marke für Sudoku und Minesweeper.“ ändern; `hint_3`/`hint_10` bleiben generisch. Schlüssel, Preise, Level und `item => 'hint'` bleiben unverändert.
   - Gemeinsamer Transaktionshelfer für den Markenabzug (`hint`) für Sudoku und Minesweeper.

2. **`includes/minesweeper.php`**
   - Helfer für Hinweis-Metadaten aus `state_json` (`free_hints_used` 0–3, `paid_hints`) und für die Zielauswahl (erstes verdecktes sicheres Feld, nicht in `revealed`/`flags`).
   - `minesweeper_personal_bests()`: `AND gs.assisted = 0`, damit bezahlte Tipps keine Bestzeit in HUD/Seite setzen.
   - Optional: `minesweeper_hint_meta(int $userId, array $state): array` für einheitliche Antwortfelder.

3. **`api/minesweeper-hint.php`** (neu)
   - Wie oben beschrieben; Fehlerprotokoll mit Präfix `[GamingPlatform] minesweeper-hint:`.

4. **`api/start-game.php`**
   - Minesweeper-Antwort um die Hinweis-Zähler ergänzen.

5. **`includes/scoring.php`**
   - `score_minesweeper()`: Top-Level `state_json` dekodieren, `paid_hints` lesen, `assisted = $paidHints > 0 ? 1 : 0`, `detail.paid_hints` mitgeben. Punkte, XP, Erfolge und Quests bleiben inhaltlich unverändert.

6. **`games/minesweeper/index.php`**
   - Hinweis-Knopf `#ms-hint` in die Werkzeugleiste (neben „Neues Feld“), Startbeschriftung „Hinweis (3)“, `data-hint-marks` mit dem Markenvorrat (analog Sudoku).
   - Hilfezeile: 3 kostenlose Hinweise pro Feld, danach Tipp-Marken aus dem gemeinsamen Shop-Vorrat (Link `shop.php?tab=hints`); Hinweis, dass bezahlte Tipps die Bestzeit nicht verbessern.

7. **`games/minesweeper/game.js`**
   - Zustand `hintsUsed`, `paidHints`, `hintMarks`, `hintPending`; `applyHintMeta()` für Serverantworten (gleiche Feldnamen wie Sudoku).
   - `updateHintButton()`: `Hinweis (3 − hintsUsed)` solange frei; danach `Tipp (hintMarks)` oder `Tipp kaufen`. Deaktiviert bei `idle`/`starting`/`over`/`hintPending`; während eines Hinweises sind „Neues Feld“ und Stufenwechsel gesperrt (wie Sudoku, damit keine Antwort auf ein anderes Feld angewendet wird).
   - Klick auf „Hinweis/Tipp“: unique `request_id`, einmaliger Retry mit derselben ID, CSRF über `P.post('/minesweeper-hint.php', …)`. Bei „Keine Tipp-Marken“ Weiterleitung auf `shop.php?tab=hints` (wie Sudoku), sonst Toast.
   - Nach Antwort: Zähler übernehmen, Zielzelle mit der bestehenden `reveal(cell)`-Logik aufdecken (Flut bei 0, Gewinnprüfung/Sieg falls letzte sichere Fläche), Zelle kurz markieren (z. B. `is-hint`-Klasse mit CSS-Animation), Statusmeldung „Hinweis geöffnet (N übrig)“ bzw. „Tipp geöffnet · N Marken übrig“.
   - Gastmodus: 3 lokale Hinweise pro Feld über dieselbe Zielauswahl im Client (erstes verdecktes sicheres Feld), danach „Tipp kaufen“ mit Toast/Shop-Link; keine Marken, keine Serveraufrufe.
   - Start: Zähler aus der Startantwort übernehmen. Fortsetzen: falls Token vorhanden, `action: "status"` abrufen und Zähler anwenden, bevor der Knopf aktiv wird; ohne Token (lokal/ohne Wertung) lokale Zähler verwenden. Zähler nicht aus manipulierbarem `localStorage` als Wahrheit übernehmen.
   - `finish()` unverändert; der Server liest `paid_hints` aus der Session.

8. **`games/minesweeper/style.css`**
   - Dezente Markierung `.ms-cell.is-hint` (klare Kontur/Animation für das vom Hinweis geöffnete Feld, WCAG-tauglich in allen Looks).

9. **`shop.php`**
   - Hinweis im Tab „Tipps“: „Jedes Sudoku und jedes Minesweeper-Feld hat 3 kostenlose Hinweise. Danach verbrauchst du eine gemeinsame Tipp-Marke; sie wird erst beim Abruf eines Tipps serverseitig abgezogen und gilt für beide Spiele.“
   - Hinweis auf die assisted-Regel (bezahlte Tipps verbessern keine Bestzeit).

10. **`leaderboard.php`, `profile.php`, `games.php`**
    - `assisted`-Filter (bzw. `assistFilter`) auf `sudoku` **und** `minesweeper` ausweiten.
    - Ranglisten-Hinweistext für Minesweeper ergänzen („Läufe mit gekauften Tipps …“ wie bei Sudoku, für beide Spiele formuliert).
    - Profil-Bestzeit und Spieleübersicht schließen assistierte Minesweeper-Runden aus; „Tipp-Hilfe“-Badge in letzten Partien/Daily bleibt automatisch.

11. **Doku:** `README.md` (Minesweeper-Abschnitt, Shop-Tipps, Bestenliste, Tests) aktualisieren.

## Tests

Neu: `scripts/minesweeper-hint-browser-test.php` (API + Browser, in `scripts/test-all.php` als Gruppe nach Minesweeper registrieren; Kopfkommentar/Anzahl der Gruppen aktualisieren):

- **API / gemeinsamer Vorrat:** Konto kauft `hint_3` (3 Marken). Start Minesweeper; Startantwort meldet `hints_left=3`. Drei Hinweise sind kostenlos (`paid=false`, `free_hints_used` 1–3, `hints_left` bleibt 3), Ziel ist jeweils ein sicheres, verdecktes Feld aus dem Serverboard. Der vierte Hinweis ist bezahlt (`paid=true`, `paid_hints=1`, `hints_left=2`).
- **Geteilter Vorrat mit Sudoku:** Dasselbe Konto startet Sudoku; `sudoku-puzzle.php` meldet `hints_left=2`; ein bezahlter Sudoku-Tipp (nach 3 freien) senkt den Vorrat auf 1; Minesweeper-Status meldet danach ebenfalls 1. Umgekehrt zieht ein Minesweeper-Tipp aus demselben Vorrat. Kein spielspezifischer Schlüssel, nur `user_consumables.item_key = 'hint'`.
- **Schutz/Fehler:** Ohne Marke 409 und keine Änderung an `paid_hints`; falsche Session/fremdes Token 404; Nicht-Minesweeper-Session 400; abgeschlossene Session 409; Gast 401; ungültige `revealed`-Listen 422; vollständig geräumtes Feld 409.
- **Idempotenz:** Zwei Anfragen mit derselben `request_id` liefern dasselbe Feld und verbrauchen höchstens eine Marke.
- **Status/Fortsetzen:** `action: "status"` liefert verbrauchte freie und bezahlte Hinweise ohne neue Marke; ein neues Feld startet wieder mit 3 freien Hinweisen.
- **Wertung:** Sieg mit bezahltem Hinweis: `game_scores.assisted = 1`, `detail.paid_hints >= 1`, Punkte/XP werden vergeben; `minesweeper_personal_bests()` liefert dafür keine Bestzeit; Bestenliste (`/leaderboard.php?board=game&game=minesweeper`), Profil-Bestzeit und `games.php`-Bestwert führen den Lauf nicht. Positivkontrolle: Sieg mit nur kostenlosen Hinweisen bleibt `assisted = 0` und zählt normal; Niederlage mit bezahltem Hinweis wird ebenfalls `assisted = 1`.
- **Browser (CDP, echte Seite):** Knopf zeigt „Hinweis (3)“, Klick öffnet ein sicheres Feld ohne Minentreffer und senkt den Zähler; nach 3 freien zeigt der Knopf „Tipp (N)“; vierter Klick verbraucht eine Marke und öffnet ein sicheres Feld; ohne Marke zeigt der Knopf „Tipp kaufen“ und führt zum Shop-Tab „Tipps“; Neuladen/Fortsetzen stellt die Serverzähler wieder her; Gast bekommt 3 lokale Hinweise und danach keine weiteren; schmales Querformat ohne waagerechten Überlauf.
- **JS-Selbsttest:** `scripts/minesweeper-js-selftest.mjs` um die neuen DOM-Elemente/Button-Zustände und die Gast-Zielauswahl ergänzen, damit der Test ohne Browser weiter läuft.
- **Bestehende Tests:** `minesweeper-test.php`, `store-test.php` (Sudoku-Tipps unverändert), `smoke.php`, `result-hub-browser-test.php`, `record-test.php` und der volle `test-all.php`-Lauf müssen grün bleiben.

## Nicht enthalten

- Keine Änderung an Preisen, Mengen oder Mindestleveln der Tipp-Pakete und keine neue Shop-Kategorie.
- Keine neuen Erfolge, Quests, Kosmetik oder Ranglisten-Spalten.
- Keine Tipps für andere Spiele (nur Sudoku und Minesweeper).
- Keine Änderung an der Minesweeper-Steuerung, am Boss-Modus oder an der Tages-Challenge.

## Risiken und Hinweise

- **Client kennt die Minenlage:** Minesweeper liefert `mine_map` schon heute zum Zeichnen an den Client. Ein Hinweis ist deshalb kein Schutz gegen Manipulation im Browser; neu ist nur, dass der Server die Nutzung zählt, Marken abzieht und bezahlte Hilfe in der Wertung kennzeichnet. Die bestehende Prüfung von Aufdeckungen/Fahnen und die Serverzeit bleiben unverändert.
- **Doppelte Zählung vermeiden:** Ein Minesweeper-Hinweis öffnet das Feld über die normale `reveal()`-Logik; es gibt keinen zweiten Aufdeckungspfad. Der Server speichert den Hinweis nur in den Zählern, nicht als Sonderfeld in der Wertung.
- **Transaktionen:** Markenabzug und Session-Update müssen in derselben Transaktion mit Zeilensperre laufen, damit parallele Hinweise den Vorrat nicht überziehen.

## Umsetzungsreihenfolge

1. Serverlogik: `store.php`-Helfer, `minesweeper.php`, `api/minesweeper-hint.php`, `api/start-game.php`, `scoring.php`.
2. Oberfläche: `games/minesweeper/index.php`, `game.js`, `style.css`, `shop.php`, `leaderboard.php`, `profile.php`, `games.php`.
3. Tests: neuer Browser-/API-Test, `minesweeper-js-selftest.mjs`, `minesweeper-test.php`/`store-test.php` bei Bedarf, `test-all.php` registrieren, README.
4. Lokal prüfen: PHP-Lint, neuer Test, `store-test.php`, `minesweeper-test.php`, `bun scripts/minesweeper-js-selftest.mjs`, `smoke.php`, danach voller `test-all.php`; CI-Lauf nach Push.

## Offene Punkte zur Freigabe

1. **Modell:** 3 kostenlose Hinweise pro Minesweeper-Feld, danach je eine Tipp-Marke aus demselben Vorrat wie Sudoku – so gewünscht?
2. **Hinweiswirkung:** Ein Hinweis öffnet automatisch ein sicheres verdecktes Feld (bei 0 mit Flutfläche) – oder lieber nur markieren bzw. eine Mine flaggen?
3. **Gemeinsames Item:** Ein einziger Vorrat `hint` für beide Spiele, bestehende Marken und Pakete bleiben unverändert – bestätigen.
4. **Wertung:** Bezahlte Hinweise kennzeichnen die Runde als `assisted` und schließen sie wie bei Sudoku von Bestzeit/Rangliste/Profil aus; die 3 kostenlosen Hinweise ändern nichts. In Ordnung?
5. **Gäste:** 3 lokale kostenlose Hinweise pro Feld, danach Hinweis auf Shop/Anmeldung – in Ordnung?
