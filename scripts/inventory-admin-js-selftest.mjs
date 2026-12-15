/**
 * NEXUS Arcade – Browserlogik-Test für die Admin-Inventar-Suche
 * ============================================================================
 * Prüft ohne Browser und ohne Server das Filtern des Artikel-Auswahlfelds:
 *   - leere Suche zeigt alle Optionen und Gruppen,
 *   - Suche filtert Groß-/Kleinschreibung unabhängig,
 *   - leere Gruppen werden ausgeblendet,
 *   - „Keine Artikel passen zur Suche.“ erscheint und der Knopf wird gesperrt,
 *   - eine weggefilterte Auswahl wird zurückgesetzt.
 *
 * Aufruf: bun scripts/inventory-admin-js-selftest.mjs
 */
import { pathToFileURL, fileURLToPath } from 'node:url';
import { join, dirname } from 'node:path';

const root = dirname(dirname(fileURLToPath(import.meta.url)));
let failures = 0;
let checks = 0;

function check(ok, label, detail = '') {
  checks++;
  if (ok) {
    console.log('  ✓ ' + label);
    return;
  }
  failures++;
  console.log('  ✗ ' + label + (detail ? ' – ' + detail : ''));
}

function makeOption(value, text) {
  return { value, textContent: text, hidden: false, disabled: false };
}

function makeGroup(options) {
  return {
    hidden: false,
    disabled: false,
    querySelectorAll(selector) {
      return selector === 'option' ? options : [];
    },
  };
}

const profileEarned = makeOption('title_boss', 'Boss-Bezwinger – Titel (verdient)');
const profileGold = makeOption('frame_gold', 'Gold-Rahmen – Avatar-Rahmen (nicht im Verkauf)');
const sudokuTitle = makeOption('title_sudoku_boss', 'Sudoku-Meister – Titel (verdient)');
const placeholder = makeOption('', 'Bitte wählen …');
const groups = [
  makeGroup([profileEarned, profileGold]),
  makeGroup([sudokuTitle]),
];
const options = [placeholder, profileEarned, profileGold, sudokuTitle];

const handlers = {};
const search = {
  value: '',
  addEventListener(type, fn) { handlers[type] = fn; },
};
const submit = { disabled: false };
const form = {
  querySelector(selector) { return selector === 'button[type="submit"]' ? submit : null; },
};
const empty = { textContent: '' };
const queryInput = { value: '' };
const removeQueryInput = { value: '' }; // Hidden-Feld in einem Entfernen-Formular.
const section = {
  querySelectorAll(selector) {
    return selector === 'input[name="inventory_q"]' ? [queryInput, removeQueryInput] : [];
  },
};
const select = {
  options,
  selectedIndex: 0,
  value: '',
  form,
  closest(selector) { return selector === 'form' ? form : null; },
  querySelectorAll(selector) { return selector === 'optgroup' ? groups : []; },
};

globalThis.document = {
  readyState: 'complete',
  getElementById(id) {
    if (id === 'inventory-add-search') return search;
    if (id === 'inventory-add-item') return select;
    if (id === 'inventory-admin-empty') return empty;
    if (id === 'kosmetik') return section;
    return null;
  },
  addEventListener() {},
};

await import(pathToFileURL(join(root, 'assets', 'js', 'inventory-admin.js')).href);

// Initialzustand: alle Optionen sichtbar, Leerhinweis leer, Knopf aktiv.
check(!profileEarned.hidden && !profileGold.hidden && !sudokuTitle.hidden,
  'Leere Suche zeigt alle Optionen');
check(!groups[0].hidden && !groups[1].hidden, 'Leere Suche zeigt alle Gruppen');
check(empty.textContent === '', 'Leerhinweis ist anfangs leer');
check(queryInput.value === '' && removeQueryInput.value === '',
  'Versteckte Suchfelder sind anfangs leer');
check(submit.disabled === false, 'Hinzufügen-Knopf ist anfangs aktiv');

// Suche nach „gold“: nur das nicht im Verkauf befindliche Gold-Option bleibt.
search.value = 'gold';
handlers.input();
check(!profileGold.hidden && !profileGold.disabled, 'Suche findet Gold-Rahmen unabhängig von Groß-/Kleinschreibung');
check(profileEarned.hidden && profileEarned.disabled, 'Nicht passende Option wird ausgeblendet');
check(sudokuTitle.hidden && sudokuTitle.disabled, 'Option aus anderer Gruppe wird ausgeblendet');
check(!groups[0].hidden && groups[1].hidden && groups[1].disabled, 'Leere Gruppe wird ausgeblendet');
check(empty.textContent === '' && submit.disabled === false, 'Bei Treffern bleibt Hinzufügen möglich');

// Suche nach „verdient“ findet beide verdiente Artikel.
search.value = 'verdient';
handlers.input();
check(!profileEarned.hidden && !sudokuTitle.hidden && profileGold.hidden,
  'Suche nach „verdient“ findet beide verdienten Artikel');
check(!groups[0].hidden && !groups[1].hidden, 'Gruppen mit Treffern bleiben sichtbar');
check(queryInput.value === 'verdient', 'Verstecktes Suchfeld übernimmt den Suchbegriff');
check(removeQueryInput.value === 'verdient', 'Entfernen-Formular übernimmt den live getippten Suchbegriff');

// Suche ohne Treffer: Hinweis sichtbar, Knopf gesperrt, alte Auswahl wird geleert.
search.value = 'xyz-nichts';
select.value = 'title_boss';
select.selectedIndex = 1;
handlers.input();
check(empty.textContent === 'Keine Artikel passen zur Suche.', 'Leerer Treffer zeigt den Hinweis');
check(submit.disabled === true, 'Ohne Treffer ist der Hinzufügen-Knopf gesperrt');
check(groups[0].hidden && groups[1].hidden, 'Ohne Treffer sind alle Gruppen ausgeblendet');
check(select.value === '', 'Weggefilterte Auswahl wird zurückgesetzt');

// Zurücksetzen der Suche stellt alles wieder her.
search.value = '';
handlers.input();
check(!profileEarned.hidden && !profileGold.hidden && !sudokuTitle.hidden,
  'Leere Suche stellt alle Optionen wieder her');
check(!groups[0].hidden && !groups[1].hidden && !groups[0].disabled && !groups[1].disabled,
  'Leere Suche stellt alle Gruppen wieder her');
check(empty.textContent === '' && submit.disabled === false, 'Leere Suche aktiviert den Knopf wieder');
check(queryInput.value === '' && removeQueryInput.value === '',
  'Versteckte Suchfelder werden beim Zurücksetzen geleert');

console.log(failures === 0
  ? `\nAlle ${checks} Inventar-Admin-JS-Prüfungen bestanden.\n`
  : `\n${failures} von ${checks} Inventar-Admin-JS-Prüfungen fehlgeschlagen.\n`);
process.exit(failures === 0 ? 0 : 1);
