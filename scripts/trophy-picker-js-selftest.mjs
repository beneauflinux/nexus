/**
 * NEXUS Arcade – Browserlogik-Test für die Trophäen-Auswahl
 * ============================================================================
 * Prüft ohne Browser und ohne Server die Regeln des Editors:
 *   - Hinzufügen füllt Platz 1 bis 3, ein vierter Erfolg wird abgelehnt,
 *   - doppelte Erfolge werden abgelehnt,
 *   - Entfernen schließt die Lücke, unbekannte IDs werden abgelehnt,
 *   - Tauschen verschiebt Nachbarn, Ränder und ungültige Aktionen bleiben klar,
 *   - die Suche filtert Groß-/Kleinschreibung unabhängig und ignoriert Leerraum,
 *   - die Eingabeliste wird nicht verändert.
 *
 * Die Regeln und Meldungen entsprechen trophy_showcase_apply_action() in PHP.
 *
 * Aufruf: bun scripts/trophy-picker-js-selftest.mjs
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

globalThis.window = globalThis;
globalThis.document = {
  readyState: 'loading',
  addEventListener() {},
  getElementById() { return null; },
};
await import(pathToFileURL(join(root, 'assets', 'js', 'trophy-picker.js')).href);
const picker = globalThis.NexusTrophyPicker;
check(!!picker && typeof picker.applyAction === 'function' && typeof picker.matches === 'function',
  'Skript stellt applyAction und matches bereit');

const apply = picker ? picker.applyAction : () => ({ ok: false, ids: [], error: 'fehlt' });

// ---------------------------------------------------------------- Hinzufügen
let res = apply([], 'pick:11');
check(res.ok && JSON.stringify(res.ids) === '[11]', 'Hinzufügen füllt Platz 1', JSON.stringify(res));
res = apply(res.ids, 'pick:12');
check(res.ok && JSON.stringify(res.ids) === '[11,12]', 'Hinzufügen füllt Platz 2', JSON.stringify(res));
res = apply(res.ids, 'pick:13');
check(res.ok && JSON.stringify(res.ids) === '[11,12,13]', 'Hinzufügen füllt Platz 3', JSON.stringify(res));
const fullInput = [11, 12, 13];
res = apply(fullInput, 'pick:14');
check(!res.ok && res.error === 'Die Vitrine ist voll. Entferne zuerst einen Erfolg.'
  && JSON.stringify(res.ids) === '[11,12,13]', 'Vierter Erfolg wird mit Hinweis abgelehnt', JSON.stringify(res));

res = apply([11, 12], 'pick:12');
check(!res.ok && res.error === 'Dieser Erfolg steht bereits in deiner Vitrine.'
  && JSON.stringify(res.ids) === '[11,12]', 'Doppelter Erfolg wird abgelehnt', JSON.stringify(res));

// ---------------------------------------------------------------- Entfernen
const beforeRemove = [11, 12, 13];
res = apply(beforeRemove, 'remove:12');
check(res.ok && JSON.stringify(res.ids) === '[11,13]', 'Entfernen schließt die Lücke', JSON.stringify(res));
check(JSON.stringify(beforeRemove) === '[11,12,13]', 'Eingabeliste bleibt unverändert', JSON.stringify(beforeRemove));
res = apply([11, 13], 'pick:12');
check(res.ok && JSON.stringify(res.ids) === '[11,13,12]', 'Neuer Erfolg landet auf dem freien Platz 3', JSON.stringify(res));
res = apply([11, 12], 'remove:99');
check(!res.ok && res.error === 'Dieser Erfolg steht nicht in deiner Vitrine.', 'Entfernen eines nicht gewählten Erfolgs wird abgelehnt', JSON.stringify(res));

// ---------------------------------------------------------------- Tauschen
res = apply([11, 12], 'move:2:left');
check(res.ok && JSON.stringify(res.ids) === '[12,11]', 'Nach links tauscht den linken Nachbarn', JSON.stringify(res));
res = apply([11, 12], 'move:1:right');
check(res.ok && JSON.stringify(res.ids) === '[12,11]', 'Nach rechts tauscht den rechten Nachbarn', JSON.stringify(res));
res = apply([11, 12, 13], 'move:3:left');
check(res.ok && JSON.stringify(res.ids) === '[11,13,12]', 'Platz 3 tauscht mit Platz 2', JSON.stringify(res));
res = apply([11, 12, 13], 'move:2:right');
check(res.ok && JSON.stringify(res.ids) === '[11,13,12]', 'Platz 2 tauscht mit Platz 3', JSON.stringify(res));
res = apply([11, 12], 'move:1:left');
check(res.ok && JSON.stringify(res.ids) === '[11,12]', 'Am linken Rand ändert sich nichts', JSON.stringify(res));
res = apply([11, 12], 'move:2:right');
check(res.ok && JSON.stringify(res.ids) === '[11,12]', 'Am rechten Rand ändert sich nichts', JSON.stringify(res));
res = apply([11], 'move:3:left');
check(res.ok && JSON.stringify(res.ids) === '[11]', 'Leerer Nachbarplatz ändert nichts', JSON.stringify(res));

// ---------------------------------------------------------------- Ungültiges
const invalidActions = ['', 'foo', 'pick', 'pick:0', 'pick:abc', 'pick:-1', 'pick:1:2', 'remove:0', 'remove:abc',
  'move', 'move:0:left', 'move:4:left', 'move:1:up', 'move:abc:left', 'move:1', 'move:1:left:x'];
let allInvalidRejected = true;
for (const action of invalidActions) {
  const r = apply([11, 12], action);
  if (r.ok || r.error !== 'Ungültige Aktion für die Trophäen-Vitrine.' || JSON.stringify(r.ids) !== '[11,12]') {
    allInvalidRejected = false;
    console.log('    ungültig durchgelassen: ' + JSON.stringify(action) + ' -> ' + JSON.stringify(r));
  }
}
check(allInvalidRejected, 'Ungültige Aktionen werden abgelehnt und ändern nichts');

// ---------------------------------------------------------------- Suche
const matches = picker ? picker.matches : () => false;
check(matches('Sudoku-Fan Löse 10 Sudokus. Sudoku', 'sudoku') === true, 'Suche findet unabhängig von Groß-/Kleinschreibung');
check(matches('Erste Runde Schließe dein erstes Spiel ab. Allgemein', '  ERSTES  ') === true, 'Suche ignoriert Leerraum am Rand');
check(matches('Boss: Stack Tower', 'sudoku') === false, 'Suche lehnt nicht passenden Text ab');
check(matches('irgendwas', '') === true && matches('', '   ') === true, 'Leere Suche zeigt alles');

console.log('');
if (failures === 0) {
  console.log(`Trophäen-Auswahl (JS): alle ${checks} Prüfungen bestanden.`);
  process.exit(0);
} else {
  console.log(`Trophäen-Auswahl (JS): ${failures} von ${checks} Prüfungen fehlgeschlagen.`);
  process.exit(1);
}
