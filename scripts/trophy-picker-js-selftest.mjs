/**
 * NEXUS Arcade – Browserlogik-Test für die Trophäen-Auswahl
 * ============================================================================
 * Prüft ohne Browser und ohne Server die Regeln des Editors:
 *   - Einsetzen füllt den gewählten Platz und ersetzt dort einen Erfolg,
 *   - doppelte Erfolge werden abgelehnt,
 *   - Leeren lässt eine Lücke; die anderen Plätze rücken nicht nach,
 *   - nicht gekaufte Plätze und eine fehlende Vitrine lehnen Aktionen ab,
 *   - ungültige Aktionen ändern nichts, die Eingabeliste bleibt unverändert,
 *   - die Suche filtert Groß-/Kleinschreibung unabhängig und ignoriert Leerraum,
 *   - Filter (Alle, Selten, Neueste, Spiel) lassen sich mit der Suche verbinden,
 *   - die Sortierung ordnet nach Seltenheit, Freischaltdatum oder Name und
 *     lässt die Eingabeliste unverändert.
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
check(!!picker && typeof picker.applyAction === 'function' && typeof picker.matches === 'function'
  && typeof picker.filterCards === 'function' && typeof picker.sortCards === 'function',
  'Skript stellt applyAction, matches, filterCards und sortCards bereit');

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
check(!res.ok && res.error === 'Platz 2 ist nicht freigeschaltet. Kaufe ihn im Profil-Editor.'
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
check(!res.ok && res.error === 'Platz 2 ist nicht freigeschaltet. Kaufe ihn im Profil-Editor.'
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

// ---------------------------------------------------------------- Filter
const filterCards = picker ? picker.filterCards : () => [];
const filterSamples = [
  { id: 1, name: 'Alpha', search: 'alpha erste runde allgemein', game: 'Allgemein', rare: false, recent: true, rarityPercent: 35, rarityCount: 13, unlockedTs: 2000, order: 0 },
  { id: 2, name: 'Beta', search: 'beta selten sudoku', game: 'Sudoku', rare: true, recent: false, rarityPercent: 3, rarityCount: 1, unlockedTs: 1000, order: 1 },
  { id: 3, name: 'Gamma', search: 'gamma selten sudoku', game: 'Sudoku', rare: true, recent: true, rarityPercent: 8, rarityCount: 3, unlockedTs: 3000, order: 2 },
  { id: 4, name: 'Delta', search: 'delta boss stack', game: 'Stack Tower', rare: false, recent: false, rarityPercent: 20, rarityCount: 7, unlockedTs: 500, order: 3 },
];
const ids = (list) => list.map((card) => card.id);
const filterSnap = JSON.stringify(filterSamples);
check(JSON.stringify(ids(filterCards(filterSamples, { query: '', filter: 'all', game: '' }))) === '[1,2,3,4]',
  'Filter Alle zeigt alle Karten in ursprünglicher Reihenfolge');
check(JSON.stringify(ids(filterCards(filterSamples, { filter: 'rare' }))) === '[2,3]',
  'Filter Selten zeigt nur seltene Erfolge');
check(JSON.stringify(ids(filterCards(filterSamples, { filter: 'recent' }))) === '[1,3]',
  'Filter Neueste zeigt nur in den letzten 30 Tagen freigeschaltete Erfolge');
check(JSON.stringify(ids(filterCards(filterSamples, { game: 'Sudoku' }))) === '[2,3]',
  'Spiel-Filter zeigt nur Erfolge des gewählten Spiels');
check(JSON.stringify(ids(filterCards(filterSamples, { game: 'Allgemein', filter: 'rare' }))) === '[]',
  'Spiel-Filter und Selten-Filter wirken zusammen');
check(JSON.stringify(ids(filterCards(filterSamples, { game: 'Sudoku', query: '  BETA ' }))) === '[2]',
  'Suche und Spiel-Filter wirken zusammen');
check(JSON.stringify(ids(filterCards(filterSamples, { filter: 'unbekannt', query: 'GAMMA' }))) === '[3]',
  'Unbekannter Filter fällt auf Alle zurück, Suche bleibt aktiv');
check(filterCards(filterSamples, { filter: 'rare' }) !== filterSamples
  && JSON.stringify(filterSamples) === filterSnap,
  'Filter verändert die Eingabeliste nicht');

// ---------------------------------------------------------------- Sortierung
const sortCards = picker ? picker.sortCards : () => [];
check(JSON.stringify(ids(sortCards(filterSamples, 'default'))) === '[1,2,3,4]',
  'Standardsortierung behält die Reihenfolge');
check(JSON.stringify(ids(sortCards(filterSamples, 'rarest'))) === '[2,3,4,1]',
  'Seltenste zuerst sortiert nach kleinstem Spieleranteil');
check(JSON.stringify(ids(sortCards(filterSamples, 'newest'))) === '[3,1,2,4]',
  'Neueste zuerst sortiert nach Freischaltdatum absteigend');
check(JSON.stringify(ids(sortCards(filterSamples, 'oldest'))) === '[4,2,1,3]',
  'Älteste zuerst sortiert nach Freischaltdatum aufsteigend');
check(JSON.stringify(ids(sortCards(filterSamples, 'name'))) === '[1,2,4,3]',
  'Name A–Z sortiert alphabetisch');
const tieSamples = [
  { id: 1, name: 'Zeta', rarityPercent: 5, rarityCount: 2, unlockedTs: 100, order: 0 },
  { id: 2, name: 'Alpha', rarityPercent: 5, rarityCount: 2, unlockedTs: 100, order: 1 },
  { id: 3, name: 'Beta', rarityPercent: 5, rarityCount: 1, unlockedTs: 100, order: 2 },
];
check(JSON.stringify(ids(sortCards(tieSamples, 'rarest'))) === '[3,2,1]',
  'Gleicher Anteil sortiert nach kleinerer Spielerzahl, dann nach Name');
check(JSON.stringify(ids(sortCards(tieSamples, 'newest'))) === '[1,2,3]',
  'Gleiches Freischaltdatum behält die ursprüngliche Reihenfolge');
const sortedCopy = sortCards(filterSamples, 'name');
check(sortedCopy !== filterSamples && JSON.stringify(filterSamples) === filterSnap,
  'Sortierung gibt eine Kopie zurück und verändert die Eingabeliste nicht');

console.log('');
if (failures === 0) {
  console.log(`Trophäen-Auswahl (JS): alle ${checks} Prüfungen bestanden.`);
  process.exit(0);
} else {
  console.log(`Trophäen-Auswahl (JS): ${failures} von ${checks} Prüfungen fehlgeschlagen.`);
  process.exit(1);
}
