/**
 * NEXUS Arcade – Browserlogik-Test für die Trophäen-Auswahl
 * ============================================================================
 * Prüft ohne Browser und ohne Server die Regeln des Editors:
 *   - Einsetzen füllt den gewählten Platz und ersetzt dort einen Erfolg,
 *   - doppelte Erfolge werden abgelehnt,
 *   - Leeren lässt eine Lücke; die anderen Plätze rücken nicht nach,
 *   - nicht gekaufte Plätze und eine fehlende Vitrine lehnen Aktionen ab,
 *   - ungültige Aktionen ändern nichts, die Eingabeliste bleibt unverändert,
 *   - die Suche filtert Groß-/Kleinschreibung unabhängig und ignoriert Leerraum.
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
  querySelector() { return null; },
};
await import(pathToFileURL(join(root, 'assets', 'js', 'trophy-picker.js')).href);
const picker = globalThis.NexusTrophyPicker;
check(!!picker && typeof picker.applyAction === 'function' && typeof picker.matches === 'function',
  'Skript stellt applyAction und matches bereit');

const apply = picker ? picker.applyAction : () => ({ ok: false, slots: [0, 0, 0], error: 'fehlt' });
const eq = (slots, expected) => JSON.stringify(slots) === JSON.stringify(expected);

// ---------------------------------------------------------------- Einsetzen
let res = apply([0, 0, 0], 'pick:1:11', 3);
check(res.ok && eq(res.slots, [11, 0, 0]), 'Einsetzen belegt Platz 1', JSON.stringify(res));
res = apply(res.slots, 'pick:2:12', 3);
check(res.ok && eq(res.slots, [11, 12, 0]), 'Einsetzen belegt Platz 2', JSON.stringify(res));
res = apply(res.slots, 'pick:3:13', 3);
check(res.ok && eq(res.slots, [11, 12, 13]), 'Einsetzen belegt Platz 3', JSON.stringify(res));

res = apply([11, 12, 13], 'pick:2:14', 3);
check(res.ok && eq(res.slots, [11, 14, 13]), 'Einsetzen ersetzt den Erfolg auf dem Platz', JSON.stringify(res));

res = apply([11, 12, 0], 'pick:1:11', 3);
check(!res.ok && res.error === 'Dieser Erfolg steht bereits auf Platz 1.'
  && eq(res.slots, [11, 12, 0]), 'Derselbe Erfolg auf demselben Platz wird abgelehnt', JSON.stringify(res));
res = apply([11, 12, 0], 'pick:3:11', 3);
check(!res.ok && res.error === 'Dieser Erfolg steht bereits in deiner Vitrine.'
  && eq(res.slots, [11, 12, 0]), 'Doppelter Erfolg auf einem anderen Platz wird abgelehnt', JSON.stringify(res));

// ---------------------------------------------------------------- Gekaufte Plätze
res = apply([0, 0, 0], 'pick:2:12', 1);
check(!res.ok && res.error === 'Platz 2 ist nicht freigeschaltet. Kaufe ihn im Shop.'
  && eq(res.slots, [0, 0, 0]), 'Nicht gekaufter Platz 2 wird abgelehnt', JSON.stringify(res));
res = apply([0, 0, 0], 'pick:1:11', 0);
check(!res.ok && res.error === 'Dafür brauchst du die Trophäen-Vitrine aus dem Shop.'
  && eq(res.slots, [0, 0, 0]), 'Ohne Vitrine wird Einsetzen abgelehnt', JSON.stringify(res));

// ---------------------------------------------------------------- Leeren ohne Nachrücken
const beforeRemove = [11, 12, 13];
res = apply(beforeRemove, 'remove:1', 3);
check(res.ok && eq(res.slots, [0, 12, 13]), 'Leeren von Platz 1 lässt Platz 2 und 3 stehen', JSON.stringify(res));
check(eq(beforeRemove, [11, 12, 13]), 'Eingabeliste bleibt unverändert', JSON.stringify(beforeRemove));
res = apply([11, 12, 13], 'remove:2', 3);
check(res.ok && eq(res.slots, [11, 0, 13]), 'Leeren von Platz 2 lässt eine Lücke', JSON.stringify(res));
res = apply([11, 0, 13], 'pick:2:12', 3);
check(res.ok && eq(res.slots, [11, 12, 13]), 'Neuer Erfolg füllt die Lücke auf Platz 2', JSON.stringify(res));
res = apply([11, 0, 13], 'remove:2', 3);
check(!res.ok && res.error === 'Auf Platz 2 steht kein Erfolg.' && eq(res.slots, [11, 0, 13]),
  'Leeren eines freien Platzes wird abgelehnt', JSON.stringify(res));
res = apply([11, 0, 0], 'remove:2', 1);
check(!res.ok && res.error === 'Platz 2 ist nicht freigeschaltet. Kaufe ihn im Shop.'
  && eq(res.slots, [11, 0, 0]), 'Leeren eines nicht gekauften Platzes wird abgelehnt', JSON.stringify(res));

// ---------------------------------------------------------------- Ungültiges
const invalidActions = ['', 'foo', 'pick', 'pick:0:5', 'pick:4:5', 'pick:1:0', 'pick:1:abc', 'pick:abc:5',
  'pick:1', 'pick:1:2:3', 'remove', 'remove:0', 'remove:4', 'remove:abc', 'remove:1:x',
  'move:2:left', 'move:1:right'];
let allInvalidRejected = true;
for (const action of invalidActions) {
  const r = apply([11, 12, 0], action, 3);
  if (r.ok || r.error !== 'Ungültige Aktion für die Trophäen-Vitrine.' || !eq(r.slots, [11, 12, 0])) {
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
